<?php

declare(strict_types=1);

namespace Hublog\Core;

/**
 * 内容付费二期 · 作者收益结算服务。
 *
 * 资金模型（与《内容付费-发布端自主定价与作者提现方案》第五节一致）：
 *   - 读者付现金 → 平台代收；作者只记「待结算」账目，不直接进钱包余额。
 *   - 过可退期（后台可配）后转「可结算」，结算时才 UPDATE users.balance +
 *     写 wallet_logs(type=income, biz_type=contentpay, biz_key=contentpay-settle:<orderNo>)。
 *   - 抽成/留存策略全部后台可配，源码只给安全默认（0% / 7 天 / 0%）。
 *
 * 金额一律整数分，杜绝 decimal + float 精度漂移；小数只出现在展示层。
 */
final class ContentPaySettlementService
{
    /** 抽成上限 50%，留存上限 90%，可退期上限 365 天（防御后台误填/脏数据） */
    private const MAX_COMMISSION_RATE = 50.0;
    private const MAX_RESERVE_RATE = 90.0;
    private const MAX_REFUND_DAYS = 365;

    /** 默认策略（迁移也会 seed 一份，这里兜底老库/测试库） */
    public const DEFAULT_COMMISSION_RATE = 0.0;
    public const DEFAULT_REFUND_DAYS = 7;
    public const DEFAULT_RESERVE_RATE = 0.0;

    /**
     * 读取并钳制后台策略。settings 无缓存直读：调用点只在购买/结算，频率极低，
     * 且购买必须拿最新抽成值（缓存反而导致改配置后旧值继续生效）。
     *
     * @return array{commission_rate:float,refund_window_days:int,reserve_rate:float}
     */
    public static function config(): array
    {
        return [
            'commission_rate' => self::rate(SettingsRepository::fetchValueByKey('contentpay_commission_rate'), self::MAX_COMMISSION_RATE, self::DEFAULT_COMMISSION_RATE),
            'refund_window_days' => self::days(SettingsRepository::fetchValueByKey('contentpay_refund_window_days')),
            'reserve_rate' => self::rate(SettingsRepository::fetchValueByKey('contentpay_settle_reserve_rate'), self::MAX_RESERVE_RATE, self::DEFAULT_RESERVE_RATE),
        ];
    }

    /** 后台保存策略时的白名单归一化（返回 null 错误串表示通过） */
    public static function normalizeConfig($commissionRate, $refundDays, $reserveRate): array
    {
        $rate = self::numeric($commissionRate);
        $reserve = self::numeric($reserveRate);
        $days = self::numeric($refundDays);
        if ($rate === null || $rate < 0 || $rate > self::MAX_COMMISSION_RATE) {
            return ['ok' => false, 'error' => '平台抽成比例需在 0 至 50 之间', 'config' => null];
        }
        if ($reserve === null || $reserve < 0 || $reserve > self::MAX_RESERVE_RATE) {
            return ['ok' => false, 'error' => '结算留存比例需在 0 至 90 之间', 'config' => null];
        }
        if ($days === null || $days < 0 || $days > self::MAX_REFUND_DAYS || floor($days) != $days) {
            return ['ok' => false, 'error' => '可退期需为 0 至 365 的整数天', 'config' => null];
        }
        return [
            'ok' => true, 'error' => '',
            'config' => [
                'commission_rate' => round($rate, 2),
                'refund_window_days' => (int)$days,
                'reserve_rate' => round($reserve, 2),
            ],
        ];
    }

    /**
     * 购买事务内为作者登记待结算收入（调用方必须已开启事务）。
     *
     * @param int    $authorId    商品作者；0 表示平台自营/无作者，跳过
     * @param string $orderNo     内容订单号（唯一键来源）
     * @param int    $payCents    读者现金实付（分）
     * @param string $paidAt      支付时间
     */
    public static function createForOrder(
        int $authorId,
        string $orderNo,
        string $productType,
        int $targetId,
        int $payCents,
        string $paidAt
    ): void {
        if ($authorId <= 0 || $payCents <= 0 || $orderNo === '') {
            return;
        }
        // 重复回调/重复购买：唯一键兜底，绝不重复生成结算单
        if (Database::fetchColumn(
            "SELECT id FROM author_settlements WHERE order_no = ? LIMIT 1",
            [$orderNo]
        )) {
            return;
        }

        $cfg = self::config();
        $commission = (int)floor($payCents * $cfg['commission_rate'] / 100);
        $net = $payCents - $commission;
        $reserve = $net > 0 ? (int)floor($net * $cfg['reserve_rate'] / 100) : 0;
        if ($reserve >= $net) {
            $reserve = 0; // 留存不能吃掉全部收入，否则作者永远拿不到第一笔
        }

        $ts = strtotime($paidAt) ?: time();
        $days = $cfg['refund_window_days'];
        $now = date('Y-m-d H:i:s');

        Database::insert('author_settlements', [
            'user_id' => $authorId,
            'order_no' => $orderNo,
            'product_type' => $productType,
            'target_id' => $targetId,
            'gross_cents' => $payCents,
            'commission_cents' => $commission,
            'net_cents' => $net,
            'reserve_cents' => $reserve,
            'status' => 'pending',
            'available_at' => date('Y-m-d H:i:s', $ts + $days * 86400),
            'reserve_available_at' => $reserve > 0 ? date('Y-m-d H:i:s', $ts + $days * 86400 * 2) : null,
            'owed_cents' => 0,
            'biz_key' => 'settle:' . $orderNo,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    /**
     * 把该作者已过可退期的待结算收入转成真实余额（懒结算，钱包页/结算接口触发）。
     * 每次最多处理 $limit 条，避免大作者一次请求跑太久；下次请求继续。
     *
     * @return array{count:int,amount_cents:int}
     */
    public static function settleDue(int $userId, int $limit = 100): array
    {
        if ($userId <= 0) {
            return ['count' => 0, 'amount_cents' => 0];
        }
        $limit = max(1, min(500, $limit));
        $rows = Database::fetchAll(
            "SELECT * FROM author_settlements
             WHERE user_id = ? AND status IN ('pending','partial') AND available_at <= NOW()
             ORDER BY available_at ASC, id ASC LIMIT {$limit}",
            [$userId]
        );
        $count = 0;
        $total = 0;
        Database::beginTransaction();
        try {
            foreach ($rows as $row) {
                $id = (int)$row['id'];
                $net = (int)$row['net_cents'];
                $reserve = (int)$row['reserve_cents'];
                $status = (string)$row['status'];
                $owed = (int)$row['owed_cents'];

                // partial = 首笔已放款，这次放留存；首笔则判断要不要留一部分
                if ($status === 'partial') {
                    $release = $reserve;
                    $nextStatus = 'settled';
                    $bizKey = 'contentpay-settle-reserve:' . $row['order_no'];
                } else {
                    $release = ($reserve > 0 && !empty($row['reserve_available_at'])
                        && strtotime((string)$row['reserve_available_at']) > time())
                        ? $net - $reserve
                        : $net;
                    $nextStatus = ($release < $net) ? 'partial' : 'settled';
                    $bizKey = 'contentpay-settle:' . $row['order_no'];
                }
                if ($release <= 0 && $nextStatus !== 'settled') {
                    continue;
                }

                // 负向追回挂账：从本次放款里先扣回，剩余才进余额
                if ($owed > 0) {
                    $offset = min($owed, $release);
                    $release -= $offset;
                    $owed -= $offset;
                }

                // 状态条件更新 = 并发守卫：只有一个请求能抢到这次放款
                // 用标准 CASE 而非 MySQL IF()，保证 SQLite 行为测试与线上 MySQL 同一语义
                $guard = Database::getInstance()->prepare(
                    "UPDATE author_settlements
                     SET status = ?, settled_at = CASE WHEN ? = 'settled' THEN NOW() ELSE settled_at END,
                         owed_cents = ?, updated_at = NOW()
                     WHERE id = ? AND status = ?"
                );
                $guard->execute([$nextStatus, $nextStatus, $owed, $id, $status]);
                if ($guard->rowCount() === 0) {
                    continue;
                }

                if ($release > 0) {
                    $amount = number_format($release / 100, 2, '.', '');
                    Database::getInstance()->prepare(
                        "UPDATE users SET balance = balance + ? WHERE id = ?"
                    )->execute([$amount, $userId]);
                    $fresh = Database::fetchOne("SELECT balance FROM users WHERE id = ? LIMIT 1", [$userId]);
                    Database::insert('wallet_logs', [
                        'user_id' => $userId,
                        'amount' => $amount,
                        'type' => 'income',
                        'biz_type' => 'contentpay',
                        'biz_id' => (int)$row['target_id'],
                        'biz_key' => $bizKey,
                        'balance_after' => (float)($fresh['balance'] ?? 0),
                        'remark' => '内容付费收入结算（订单 ' . $row['order_no'] . '）',
                    ]);
                    $total += $release;
                }
                $count++;
            }
            Database::commit();
        } catch (\Throwable $e) {
            Database::rollBack();
            throw $e;
        }
        return ['count' => $count, 'amount_cents' => $total];
    }

    /** 作者收益概览（待结算 / 可结算 / 已结算 / 挂账） */
    public static function summary(int $userId): array
    {
        if ($userId <= 0) {
            return self::emptySummary();
        }
        $row = Database::fetchOne(
            "SELECT
               COALESCE(SUM(CASE WHEN status = 'pending' AND available_at > NOW() THEN net_cents ELSE 0 END), 0) AS pending,
               COALESCE(SUM(CASE
                 WHEN status = 'pending' AND available_at <= NOW() THEN net_cents
                 WHEN status = 'partial' THEN reserve_cents
                 ELSE 0 END), 0) AS available,
               COALESCE(SUM(CASE WHEN status = 'settled' THEN net_cents ELSE 0 END), 0) AS settled,
               COALESCE(SUM(owed_cents), 0) AS owed,
               COALESCE(SUM(CASE WHEN status = 'reversed' THEN 1 ELSE 0 END), 0) AS reversed_count
             FROM author_settlements WHERE user_id = ?",
            [$userId]
        ) ?: [];
        return [
            'pending' => number_format(((int)($row['pending'] ?? 0)) / 100, 2, '.', ''),
            'available' => number_format(((int)($row['available'] ?? 0)) / 100, 2, '.', ''),
            'settled' => number_format(((int)($row['settled'] ?? 0)) / 100, 2, '.', ''),
            'owed' => number_format(((int)($row['owed'] ?? 0)) / 100, 2, '.', ''),
            'reversed_count' => (int)($row['reversed_count'] ?? 0),
        ];
    }

    private static function emptySummary(): array
    {
        return ['pending' => '0.00', 'available' => '0.00', 'settled' => '0.00', 'owed' => '0.00', 'reversed_count' => 0];
    }

    /** 作者收益明细（前台展示，字段收窄，不暴露内部 biz_key） */
    public static function list(int $userId, int $limit = 20): array
    {
        if ($userId <= 0) {
            return [];
        }
        $limit = max(1, min(50, $limit));
        $rows = Database::fetchAll(
            "SELECT id, order_no, product_type, target_id, gross_cents, commission_cents, net_cents,
                    status, available_at, reserve_available_at, created_at, settled_at
             FROM author_settlements WHERE user_id = ? ORDER BY id DESC LIMIT {$limit}",
            [$userId]
        );
        return array_map(static function ($r): array {
            return [
                'id' => (int)$r['id'],
                'order_no' => (string)$r['order_no'],
                'product_type' => (string)$r['product_type'],
                'target_id' => (int)$r['target_id'],
                'gross' => number_format((int)$r['gross_cents'] / 100, 2, '.', ''),
                'commission' => number_format((int)$r['commission_cents'] / 100, 2, '.', ''),
                'net' => number_format((int)$r['net_cents'] / 100, 2, '.', ''),
                'status' => (string)$r['status'],
                'available_at' => $r['available_at'],
                'reserve_available_at' => $r['reserve_available_at'],
                'created_at' => $r['created_at'],
                'settled_at' => $r['settled_at'],
            ];
        }, $rows);
    }

    /**
     * 退款逆向：冲减作者待结算收入；已放款的从余额扣回，不足挂账从后续收入抵扣。
     * 供退款子流程调用（退款单 biz_key = contentpay-refund:<orderNo> 由调用方写入流水）。
     *
     * @return array{from_pending:int,from_balance:int,owed:int}
     */
    public static function reverseForRefund(string $orderNo, int $refundCents, bool $inTransaction = false): array
    {
        $result = ['from_pending' => 0, 'from_balance' => 0, 'owed' => 0];
        // 退款主流程已经开启事务：这里复用同一个事务，避免 PDO 嵌套 beginTransaction
        // 抛 "There is no active transaction" 把整笔退款打断。
        $ownTransaction = !$inTransaction;
        if ($orderNo === '' || $refundCents <= 0) {
            return $result;
        }
        $row = Database::fetchOne(
            "SELECT * FROM author_settlements WHERE order_no = ? LIMIT 1",
            [$orderNo]
        );
        if (!$row) {
            return $result;
        }
        $id = (int)$row['id'];
        $authorId = (int)$row['user_id'];
        $net = (int)$row['net_cents'];
        $recover = min($refundCents, $net);
        if ($recover <= 0) {
            return $result;
        }

        if ($ownTransaction) {
            Database::beginTransaction();
        }
        try {
            if (in_array((string)$row['status'], ['pending', 'partial'], true)) {
                // 未放款：直接冲减待结算金额，不动余额
                $newNet = max(0, $net - $recover);
                $newStatus = $newNet === 0 ? 'reversed' : (string)$row['status'];
                Database::getInstance()->prepare(
                    "UPDATE author_settlements SET net_cents = ?,
                     reserve_cents = CASE WHEN reserve_cents > ? THEN ? ELSE reserve_cents END,
                     status = ?, updated_at = NOW() WHERE id = ?"
                )->execute([$newNet, $newNet, $newNet, $newStatus, $id]);
                $result['from_pending'] = $recover;
            } else {
                // 已放款：从余额扣回，不足挂账
                $fresh = Database::fetchOne("SELECT balance FROM users WHERE id = ? LIMIT 1", [$authorId]);
                $balanceCents = (int)round(((float)($fresh['balance'] ?? 0)) * 100);
                $fromBalance = min($balanceCents, $recover);
                $owed = $recover - $fromBalance;
                if ($fromBalance > 0) {
                    $amount = number_format($fromBalance / 100, 2, '.', '');
                    Database::getInstance()->prepare(
                        "UPDATE users SET balance = balance - ? WHERE id = ? AND balance >= ?"
                    )->execute([$amount, $authorId, $amount]);
                    $after = Database::fetchOne("SELECT balance FROM users WHERE id = ? LIMIT 1", [$authorId]);
                    Database::insert('wallet_logs', [
                        'user_id' => $authorId,
                        'amount' => '-' . $amount,
                        'type' => 'consume',
                        'biz_type' => 'contentpay_refund',
                        'biz_id' => (int)$row['target_id'],
                        'biz_key' => 'contentpay-refund:' . $orderNo,
                        'balance_after' => (float)($after['balance'] ?? 0),
                        'remark' => '内容付费退款负向追回（订单 ' . $orderNo . '）',
                    ]);
                    $result['from_balance'] = $fromBalance;
                }
                if ($owed > 0) {
                    Database::getInstance()->prepare(
                        "UPDATE author_settlements SET owed_cents = owed_cents + ?, updated_at = NOW() WHERE id = ?"
                    )->execute([$owed, $id]);
                    $result['owed'] = $owed;
                }
            }
            if ($ownTransaction) {
                Database::commit();
            }
        } catch (\Throwable $e) {
            if ($ownTransaction) {
                Database::rollBack();
            }
            throw $e;
        }
        return $result;
    }

    private static function numeric($v): ?float
    {
        if ($v === null || $v === '' || !is_numeric($v)) {
            return null;
        }
        return (float)$v;
    }

    private static function rate($v, float $max, float $default): float
    {
        $n = self::numeric($v);
        return $n === null ? $default : max(0.0, min($max, $n));
    }

    private static function days($v): int
    {
        $n = self::numeric($v);
        return $n === null ? self::DEFAULT_REFUND_DAYS : max(0, min(self::MAX_REFUND_DAYS, (int)$n));
    }
}
