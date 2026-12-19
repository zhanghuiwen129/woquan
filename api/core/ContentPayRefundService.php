<?php

declare(strict_types=1);

namespace Hublog\Core;

use Hublog\Core\ContentPaySettlementService as Settlement;

/**
 * 内容付费二期后半段 · 退款子流程服务。
 *
 * 规则（与《内容付费-发布端自主定价与作者提现方案》第六节一致）：
 *   - 双入口：读者订单页自助申请（规则允许时可自动通过）；站长后台人工有理由退款（不受可退期限制）。
 *   - 一订单一退款单（uk_refund_order），退款单号即资金幂等键来源。
 *   - 只退现金，不退积分（内容付费本身禁积分，退款侧不留套利口）。
 *   - 退款成功：订单置 refunded、撤销该订单权益、冲回该订单经验、作者待结算/余额逆向追回。
 *
 * 所有金额一律整数分；小数只在展示层出现。
 */
final class ContentPayRefundService
{
    public const STATUS_APPLY = 'apply';
    public const STATUS_APPROVED = 'approved';
    public const STATUS_REJECTED = 'rejected';
    public const STATUS_REFUNDED = 'refunded';
    public const STATUS_FAILED = 'failed';

    public const TYPE_NO_REASON = 'no_reason';
    public const TYPE_MANUAL = 'manual';

    private const BEARERS = ['reader', 'author', 'platform'];
    private const MAX_FEE_RATE = 100.0;
    private const MAX_REASON_LEN = 500;

    /**
     * 退回给读者的规则（公开可见，购买页/订单页据此渲染条款）。
     *
     * @return array{refund_window_days:int,allow_no_reason:bool,notice_required:bool,fee_rate:float,fee_bearer:string,notice:string}
     */
    public static function config(): array
    {
        $days = Settlement::config()['refund_window_days'];
        $allow = self::flag(SettingsRepository::fetchValueByKey('contentpay_allow_no_reason_refund'), false);
        $notice = self::flag(SettingsRepository::fetchValueByKey('contentpay_refund_notice_required'), false);
        $rate = self::rate(SettingsRepository::fetchValueByKey('contentpay_refund_fee_rate'));
        $bearer = strtolower(trim((string)SettingsRepository::fetchValueByKey('contentpay_refund_fee_bearer')));
        if (!in_array($bearer, self::BEARERS, true)) {
            $bearer = 'reader';
        }
        return [
            'refund_window_days' => $days,
            'allow_no_reason' => $allow,
            'notice_required' => $notice,
            'fee_rate' => $rate,
            'fee_bearer' => $bearer,
            'notice' => self::noticeText($allow, $days, $rate, $bearer),
        ];
    }

    /** 后台保存退款策略的白名单归一化；保留未提交的字段为当前值 */
    public static function normalizeConfig($allowNoReason, $noticeRequired, $feeRate, $feeBearer): array
    {
        $current = self::config();
        $allow = $allowNoReason === null ? $current['allow_no_reason'] : self::flag($allowNoReason, $current['allow_no_reason']);
        $notice = $noticeRequired === null ? $current['notice_required'] : self::flag($noticeRequired, $current['notice_required']);
        $rate = self::rate($feeRate, $current['fee_rate']);
        $bearer = $feeBearer === null ? $current['fee_bearer'] : strtolower(trim((string)$feeBearer));
        if (!in_array($bearer, self::BEARERS, true)) {
            return ['ok' => false, 'error' => '退款手续费承担方只能是 reader / author / platform', 'config' => null];
        }
        return [
            'ok' => true,
            'error' => '',
            'config' => [
                'allow_no_reason' => $allow,
                'notice_required' => $notice,
                'fee_rate' => $rate,
                'fee_bearer' => $bearer,
            ],
        ];
    }

    /** 公开退款政策（不需登录，购买页渲染条款用） */
    public static function policy(): array
    {
        return self::config();
    }

    /**
     * 读者自助申请退款。
     * 规则允许（开启无理由 + 可退期内 + 已确认条款）时直接退款；否则进入待审核。
     *
     * @return array{ok:bool,error:string,refund_no:string,status:string,auto:bool,result:array}
     */
    public static function apply(int $userId, string $orderNo, string $type, string $reason, int $ack): array
    {
        $fail = static function (string $error): array {
            return ['ok' => false, 'error' => $error, 'refund_no' => '', 'status' => '', 'auto' => false, 'result' => []];
        };
        if ($userId <= 0 || $orderNo === '') {
            return $fail('参数错误');
        }
        $type = $type === self::TYPE_MANUAL ? self::TYPE_MANUAL : self::TYPE_NO_REASON;
        $reason = mb_substr(trim($reason), 0, self::MAX_REASON_LEN);
        $cfg = self::config();
        if ($type === self::TYPE_MANUAL && $reason === '') {
            return $fail('请填写退款理由');
        }
        if ($cfg['notice_required'] && $ack !== 1) {
            return $fail('请先确认已阅读并知悉退款规则');
        }

        $order = Database::fetchOne("SELECT * FROM content_orders WHERE order_no = ? LIMIT 1", [$orderNo]);
        if (!$order || (int)$order['user_id'] !== $userId) {
            return $fail('订单不存在');
        }
        if ((string)$order['status'] !== 'paid') {
            return $fail('该订单当前状态不支持退款');
        }

        $existing = self::findByOrder($orderNo);
        if ($existing && !in_array((string)$existing['status'], [self::STATUS_REJECTED, self::STATUS_FAILED], true)) {
            return $fail('该订单已有退款申请，请勿重复提交');
        }

        $withinWindow = self::withinWindow((string)($order['paid_at'] ?? ''), $cfg['refund_window_days']);
        $auto = $type === self::TYPE_NO_REASON && $cfg['allow_no_reason'] && $withinWindow;

        Database::beginTransaction();
        try {
            $refundNo = OrderNo::generate('RF');
            $now = date('Y-m-d H:i:s');
            $data = [
                'refund_no' => $refundNo,
                'order_no' => $orderNo,
                'user_id' => $userId,
                'author_id' => self::authorIdOfOrder($order),
                'product_type' => (string)$order['product_type'],
                'target_id' => (int)$order['target_id'],
                'amount_cents' => (int)round(((float)$order['pay_amount']) * 100),
                'fee_cents' => 0,
                'fee_bearer' => $cfg['fee_bearer'],
                'type' => $type,
                'reason' => $reason,
                'status' => $auto ? self::STATUS_APPROVED : self::STATUS_APPLY,
                'audit_reason' => '',
                'audited_by' => 0,
                'audited_at' => $auto ? $now : null,
                'refunded_at' => null,
                'biz_key' => 'refund:' . $refundNo,
                'created_at' => $now,
                'updated_at' => $now,
            ];
            if ($existing) {
                // 驳回/失败后重新申请：复用同一行与同一 biz_key，仍满足"一订单一退款单"
                $rid = (int)$existing['id'];
                $data['refund_no'] = (string)$existing['refund_no'];
                $data['biz_key'] = (string)$existing['biz_key'];
                $data['created_at'] = (string)$existing['created_at'];
                Database::update('refunds', $data, 'id = ? AND status IN (?, ?)', [$rid, self::STATUS_REJECTED, self::STATUS_FAILED]);
            } else {
                $rid = Database::insert('refunds', $data);
            }
            if ($rid <= 0) {
                throw new \RuntimeException('退款申请未写入');
            }
            // execute() 依赖 $data['id'] 回写最终退款状态；漏传会导致「钱已退、单未结」
            $data['id'] = $rid;
            Database::commit();
        } catch (\Throwable $e) {
            Database::rollBack();
            Logger::error('[Hublog refund apply] ' . $e->getMessage());
            return $fail('退款申请失败，请重试');
        }

        if (!$auto) {
            return [
                'ok' => true, 'error' => '', 'refund_no' => $data['refund_no'],
                'status' => self::STATUS_APPLY, 'auto' => false, 'result' => [],
            ];
        }

        try {
            $result = self::execute($data, $order, 0, $auto ? '可退期内无理由退款（自动通过）' : '');
            return [
                'ok' => true, 'error' => '', 'refund_no' => $data['refund_no'],
                'status' => self::STATUS_REFUNDED, 'auto' => true, 'result' => $result,
            ];
        } catch (\Throwable $e) {
            self::markFailed($rid);
            Logger::error('[Hublog refund auto-execute] ' . $e->getMessage());
            return ['ok' => false, 'error' => '退款执行失败，已转人工处理', 'refund_no' => $data['refund_no'], 'status' => self::STATUS_APPLY, 'auto' => false, 'result' => []];
        }
    }

    /** 后台审核：同意即执行退款；驳回只改状态并留痕 */
    public static function audit(int $refundId, string $action, int $adminId, string $reason): array
    {
        if ($refundId <= 0 || $adminId <= 0 || !in_array($action, ['approve', 'reject'], true)) {
            return ['ok' => false, 'error' => '参数错误'];
        }
        $row = Database::fetchOne("SELECT * FROM refunds WHERE id = ? LIMIT 1", [$refundId]);
        if (!$row || (string)$row['status'] !== self::STATUS_APPLY) {
            return ['ok' => false, 'error' => '该退款申请已处理'];
        }
        $reason = mb_substr(trim($reason), 0, self::MAX_REASON_LEN);
        if ($action === 'reject') {
            $now = date('Y-m-d H:i:s');
            Database::update('refunds', [
                'status' => self::STATUS_REJECTED, 'audit_reason' => $reason,
                'audited_by' => $adminId, 'audited_at' => $now, 'updated_at' => $now,
            ], 'id = ? AND status = ?', [$refundId, self::STATUS_APPLY]);
            self::adminAudit($adminId, 'admin.contentpay.refund.reject', (string)$row['refund_no'], ['reason' => $reason]);
            return ['ok' => true, 'error' => '', 'status' => self::STATUS_REJECTED];
        }

        $order = Database::fetchOne("SELECT * FROM content_orders WHERE order_no = ? LIMIT 1", [$row['order_no']]);
        if (!$order) {
            return ['ok' => false, 'error' => '原订单不存在'];
        }
        try {
            $result = self::execute($row, $order, $adminId, $reason);
            self::adminAudit($adminId, 'admin.contentpay.refund.approve', (string)$row['refund_no'], [
                'order_no' => (string)$row['order_no'], 'amount_cents' => (int)$row['amount_cents'], 'reason' => $reason,
            ]);
            return ['ok' => true, 'error' => '', 'status' => self::STATUS_REFUNDED, 'result' => $result];
        } catch (\Throwable $e) {
            self::markFailed($refundId);
            Logger::error('[Hublog refund audit] ' . $e->getMessage());
            return ['ok' => false, 'error' => '退款执行失败：' . $e->getMessage()];
        }
    }

    /**
     * 站长人工发起（有理由退款，不受可退期/无理由开关限制）。
     * 直接创建并退款，留审核人与理由；重复订单由 uk_refund_order 与订单状态守卫拦截。
     */
    public static function manual(int $adminId, string $orderNo, string $reason): array
    {
        if ($adminId <= 0 || $orderNo === '') {
            return ['ok' => false, 'error' => '参数错误'];
        }
        $reason = mb_substr(trim($reason), 0, self::MAX_REASON_LEN);
        if ($reason === '') {
            return ['ok' => false, 'error' => '人工退款必须填写理由'];
        }
        $order = Database::fetchOne("SELECT * FROM content_orders WHERE order_no = ? LIMIT 1", [$orderNo]);
        if (!$order) {
            return ['ok' => false, 'error' => '订单不存在'];
        }
        if ((string)$order['status'] !== 'paid') {
            return ['ok' => false, 'error' => '该订单当前状态不支持退款'];
        }
        $existing = self::findByOrder($orderNo);
        if ($existing && !in_array((string)$existing['status'], [self::STATUS_REJECTED, self::STATUS_FAILED], true)) {
            return ['ok' => false, 'error' => '该订单已有退款申请'];
        }

        $cfg = self::config();
        $refundNo = (string)($existing['refund_no'] ?? OrderNo::generate('RF'));
        $bizKey = (string)($existing['biz_key'] ?? ('refund:' . $refundNo));
        $now = date('Y-m-d H:i:s');
        $row = [
            'id' => (int)($existing['id'] ?? 0),
            'refund_no' => $refundNo,
            'order_no' => $orderNo,
            'user_id' => (int)$order['user_id'],
            'author_id' => self::authorIdOfOrder($order),
            'product_type' => (string)$order['product_type'],
            'target_id' => (int)$order['target_id'],
            'amount_cents' => (int)round(((float)$order['pay_amount']) * 100),
            'fee_cents' => 0,
            'fee_bearer' => $cfg['fee_bearer'],
            'type' => self::TYPE_MANUAL,
            'reason' => $reason,
            'status' => self::STATUS_APPROVED,
            'audit_reason' => $reason,
            'audited_by' => $adminId,
            'audited_at' => $now,
            'refunded_at' => null,
            'biz_key' => $bizKey,
            'created_at' => $now,
            'updated_at' => $now,
        ];
        // 先落退款单（复用驳回/失败行时把状态重置为 approved），再进执行事务
        $payload = $row;
        unset($payload['id']);
        Database::beginTransaction();
        try {
            if ($row['id'] > 0) {
                Database::update('refunds', $payload, 'id = ?', [$row['id']]);
            } else {
                $row['id'] = Database::insert('refunds', $payload);
            }
            Database::commit();
        } catch (\Throwable $e) {
            Database::rollBack();
            Logger::error('[Hublog refund manual upsert] ' . $e->getMessage());
            return ['ok' => false, 'error' => '退款单创建失败，请重试'];
        }

        try {
            $result = self::execute($row, $order, $adminId, $reason);
            self::adminAudit($adminId, 'admin.contentpay.refund.manual', $refundNo, [
                'order_no' => $orderNo, 'amount_cents' => $row['amount_cents'], 'reason' => $reason,
            ]);
            return ['ok' => true, 'error' => '', 'refund_no' => $refundNo, 'status' => self::STATUS_REFUNDED, 'result' => $result];
        } catch (\Throwable $e) {
            if ($row['id'] > 0) {
                self::markFailed($row['id']);
            }
            Logger::error('[Hublog refund manual] ' . $e->getMessage());
            return ['ok' => false, 'error' => '退款执行失败：' . $e->getMessage()];
        }
    }

    /** 退款执行：读者退现金 + 作者逆向 + 权益撤销 + 经验冲回，同一事务 */
    private static function execute(array $refund, array $order, int $adminId, string $auditReason): array
    {
        $orderNo = (string)$refund['order_no'];
        $refundNo = (string)$refund['refund_no'];
        $userId = (int)$refund['user_id'];
        $payCents = max(0, (int)round(((float)$order['pay_amount']) * 100));
        if ($payCents <= 0) {
            throw new \RuntimeException('订单实付金额为 0，无需退款');
        }

        $cfg = self::config();
        $feeCents = (int)floor($payCents * $cfg['fee_rate'] / 100);
        $feeCents = max(0, min($payCents, $feeCents));
        $readerCents = $payCents - ($cfg['fee_bearer'] === 'reader' ? $feeCents : 0);

        Database::beginTransaction();
        try {
            // 订单状态条件更新 = 并发守卫：只有一个请求能真正退款
            $guard = Database::getInstance()->prepare(
                "UPDATE content_orders SET status = 'refunded' WHERE order_no = ? AND status = 'paid'"
            );
            $guard->execute([$orderNo]);
            if ($guard->rowCount() === 0) {
                throw new \RuntimeException('订单状态已变更');
            }

            $rid = (int)($refund['id'] ?? 0);
            if ($rid <= 0 && $refundNo !== '') {
                // 兜底：以唯一键 refund_no 定位，避免调用方漏传 id 时最终状态无法落库
                $found = Database::fetchOne("SELECT id, status FROM refunds WHERE refund_no = ? LIMIT 1", [$refundNo]);
                if ($found) {
                    $rid = (int)$found['id'];
                    $refund['status'] = (string)$found['status'];
                }
            }
            // 已经是 approved（自动通过 / 人工直退）时无需再改状态；
            // SQLite 对「值未变化」的 UPDATE 返回 rowCount=0，会被误判成并发冲突。
            if ($rid > 0 && (string)($refund['status'] ?? '') !== self::STATUS_APPROVED) {
                $rguard = Database::getInstance()->prepare(
                    "UPDATE refunds SET status = ?, audited_by = ?, audited_at = ?, audit_reason = ?
                     WHERE id = ? AND status IN (?, ?)"
                );
                $now = date('Y-m-d H:i:s');
                $rguard->execute([
                    self::STATUS_APPROVED, $adminId, $now, $auditReason,
                    $rid, self::STATUS_APPLY, self::STATUS_APPROVED,
                ]);
                if ($rguard->rowCount() === 0) {
                    throw new \RuntimeException('退款单状态已变更');
                }
            }

            // 读者侧：只退现金余额，绝不退还积分（内容付费禁积分）
            if ($readerCents > 0) {
                $amount = number_format($readerCents / 100, 2, '.', '');
                Database::getInstance()->prepare(
                    "UPDATE users SET balance = balance + ? WHERE id = ?"
                )->execute([$amount, $userId]);
                $fresh = Database::fetchOne("SELECT balance FROM users WHERE id = ? LIMIT 1", [$userId]);
                Database::insert('wallet_logs', [
                    'user_id' => $userId,
                    'amount' => $amount,
                    'type' => 'refund',
                    'biz_type' => 'contentpay',
                    'biz_id' => (int)$refund['target_id'],
                    'biz_key' => 'contentpay-refund-in:' . $refundNo,
                    'balance_after' => (float)($fresh['balance'] ?? 0),
                    'remark' => '内容付费退款（订单 ' . $orderNo . '）',
                ]);
            }

            // 作者侧：承担方为 author 时从作者应得里再扣手续费，其余按净额逆向追回
            $authorRecover = 0;
            $settle = Database::fetchOne(
                "SELECT net_cents FROM author_settlements WHERE order_no = ? LIMIT 1", [$orderNo]
            );
            if ($settle) {
                $authorRecover = (int)$settle['net_cents'];
                if ($cfg['fee_bearer'] === 'author') {
                    $authorRecover = max(0, $authorRecover - $feeCents);
                }
            }
            $reverse = Settlement::reverseForRefund($orderNo, $authorRecover, true);

            // 权益撤销：只撤"由本订单开通"的权益，避免误伤专栏覆盖/续费后的当前权益
            Database::delete(
                'content_entitlements',
                'user_id = ? AND order_no = ?',
                [$userId, $orderNo]
            );

            // 经验冲回：购买经验规则默认 0（不改变既有激励），后台配了才产生负向流水
            try {
                if (class_exists(ExpService::class)) {
                    ExpService::revoke($userId, 'content_purchase', (int)$order['id'], '内容付费退款冲回（' . $refundNo . '）');
                }
            } catch (\Throwable $e) {
                // 经验是激励层，失败不影响退款资金闭环
                Logger::error('[Hublog refund exp revoke] ' . $e->getMessage());
            }

            $final = [
                'status' => self::STATUS_REFUNDED,
                'amount_cents' => $payCents,
                'fee_cents' => $feeCents,
                'fee_bearer' => $cfg['fee_bearer'],
                'refunded_at' => date('Y-m-d H:i:s'),
                'audit_reason' => mb_substr($auditReason, 0, self::MAX_REASON_LEN),
                'audited_by' => $adminId,
                'audited_at' => $adminId > 0 ? date('Y-m-d H:i:s') : null,
                'updated_at' => date('Y-m-d H:i:s'),
            ];
            if ($rid > 0) {
                Database::update('refunds', $final, 'id = ?', [$rid]);
            }

            Database::commit();
        } catch (\Throwable $e) {
            Database::rollBack();
            throw $e;
        }

        Cache::bumpNsVersion('contentpay');
        try {
            ExpHooks::onBalanceChanged($userId);
            if ((int)($refund['author_id'] ?? 0) > 0) {
                ExpHooks::onBalanceChanged((int)$refund['author_id']);
            }
        } catch (\Throwable $e) {
            // 等级刷新失败不影响退款
        }

        return [
            'refund_no' => $refundNo,
            'amount' => number_format($readerCents / 100, 2, '.', ''),
            'amount_cents' => $readerCents,
            'fee_cents' => $feeCents,
            'reverse' => $reverse,
        ];
    }

    /** 我申请的退款列表 */
    public static function myList(int $userId, int $page, int $limit): array
    {
        if ($userId <= 0) {
            return ['total' => 0, 'list' => []];
        }
        $limit = max(1, min(50, $limit));
        $offset = max(0, ($page - 1) * $limit);
        $total = (int)Database::fetchColumn("SELECT COUNT(*) FROM refunds WHERE user_id = ?", [$userId]);
        $list = Database::fetchAll(
            "SELECT refund_no, order_no, product_type, target_id, amount_cents, fee_cents, fee_bearer,
                    type, reason, status, audit_reason, created_at, audited_at, refunded_at
             FROM refunds WHERE user_id = ? ORDER BY id DESC LIMIT {$offset}, {$limit}",
            [$userId]
        );
        return ['total' => $total, 'list' => array_map([self::class, 'format'], $list)];
    }

    /** 后台退款审核列表 */
    public static function adminList(string $status, int $page, int $limit): array
    {
        $limit = max(1, min(100, $limit));
        $offset = max(0, ($page - 1) * $limit);
        $where = '1 = 1';
        $params = [];
        if ($status !== '' && in_array($status, [
            self::STATUS_APPLY, self::STATUS_APPROVED, self::STATUS_REJECTED,
            self::STATUS_REFUNDED, self::STATUS_FAILED,
        ], true)) {
            $where .= ' AND status = ?';
            $params[] = $status;
        }
        $total = (int)Database::fetchColumn("SELECT COUNT(*) FROM refunds WHERE {$where}", $params);
        $list = Database::fetchAll(
            "SELECT * FROM refunds WHERE {$where} ORDER BY id DESC LIMIT {$offset}, {$limit}", $params
        );
        return ['total' => $total, 'list' => array_map([self::class, 'format'], $list)];
    }

    /**
     * 批量取订单的退款状态，供订单页显示「申请退款 / 审核中 / 已退款」。
     *
     * @param list<string> $orderNos
     * @return array<string,array> 键=order_no
     */
    public static function mapByOrderNos(array $orderNos): array
    {
        $orderNos = array_values(array_unique(array_filter($orderNos, static fn($v) => is_string($v) && $v !== '')));
        if ($orderNos === []) {
            return [];
        }
        $ph = implode(',', array_fill(0, count($orderNos), '?'));
        $rows = Database::fetchAll(
            "SELECT order_no, refund_no, status, type, reason, audit_reason, created_at, refunded_at
             FROM refunds WHERE order_no IN ({$ph})",
            $orderNos
        );
        $map = [];
        foreach ($rows as $r) {
            $map[(string)$r['order_no']] = $r;
        }
        return $map;
    }

    /** 单笔订单当前是否可申请退款（前台订单页用） */
    public static function refundable(array $order, int $userId): bool
    {
        if (!$order || (int)($order['user_id'] ?? 0) !== $userId || (string)($order['status'] ?? '') !== 'paid') {
            return false;
        }
        $existing = self::findByOrder((string)$order['order_no']);
        if ($existing && !in_array((string)$existing['status'], [self::STATUS_REJECTED, self::STATUS_FAILED], true)) {
            return false;
        }
        return self::withinWindow((string)($order['paid_at'] ?? ''), self::config()['refund_window_days']);
    }

    private static function findByOrder(string $orderNo): ?array
    {
        return Database::fetchOne("SELECT * FROM refunds WHERE order_no = ? LIMIT 1", [$orderNo]) ?: null;
    }

    private static function authorIdOfOrder(array $order): int
    {
        $row = Database::fetchOne(
            "SELECT user_id FROM author_settlements WHERE order_no = ? LIMIT 1",
            [$order['order_no']]
        );
        return $row ? (int)$row['user_id'] : 0;
    }

    private static function withinWindow(string $paidAt, int $days): bool
    {
        $ts = strtotime($paidAt);
        if ($ts === false) {
            return false;
        }
        return $ts + $days * 86400 >= time();
    }

    private static function markFailed(int $refundId): void
    {
        try {
            Database::update('refunds', [
                'status' => self::STATUS_FAILED,
                'audit_reason' => '系统执行失败，转人工处理',
                'updated_at' => date('Y-m-d H:i:s'),
            ], 'id = ? AND status = ?', [$refundId, self::STATUS_APPROVED]);
        } catch (\Throwable $e) {
            Logger::error('[Hublog refund markFailed] ' . $e->getMessage());
        }
    }

    private static function adminAudit(int $adminId, string $action, string $targetId, array $detail): void
    {
        try {
            Database::insert('admin_audit_logs', [
                'admin_id' => $adminId,
                'action' => $action,
                'target_type' => 'refund',
                'target_id' => mb_substr($targetId, 0, 64),
                'detail' => json_encode($detail, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'ip' => '',
                'created_at' => date('Y-m-d H:i:s'),
            ]);
        } catch (\Throwable $e) {
            Logger::error('[Hublog refund audit] ' . $e->getMessage());
        }
    }

    private static function format(array $r): array
    {
        return [
            'id' => (int)($r['id'] ?? 0),
            'refund_no' => (string)($r['refund_no'] ?? ''),
            'order_no' => (string)($r['order_no'] ?? ''),
            'user_id' => (int)($r['user_id'] ?? 0),
            'author_id' => (int)($r['author_id'] ?? 0),
            'product_type' => (string)($r['product_type'] ?? ''),
            'target_id' => (int)($r['target_id'] ?? 0),
            'amount' => number_format(((int)($r['amount_cents'] ?? 0)) / 100, 2, '.', ''),
            'fee' => number_format(((int)($r['fee_cents'] ?? 0)) / 100, 2, '.', ''),
            'fee_bearer' => (string)($r['fee_bearer'] ?? 'reader'),
            'type' => (string)($r['type'] ?? ''),
            'reason' => (string)($r['reason'] ?? ''),
            'status' => (string)($r['status'] ?? ''),
            'audit_reason' => (string)($r['audit_reason'] ?? ''),
            'audited_by' => (int)($r['audited_by'] ?? 0),
            'created_at' => $r['created_at'] ?? null,
            'audited_at' => $r['audited_at'] ?? null,
            'refunded_at' => $r['refunded_at'] ?? null,
        ];
    }

    private static function noticeText(bool $allow, int $days, float $rate, string $bearer): string
    {
        $base = $allow
            ? "购买后 {$days} 天内可申请无理由退款，仅退回现金余额。"
            : "虚拟内容一经解锁不支持无理由退款；如内容不符或存在违规，可提交有理由申请由站长审核。";
        if ($rate > 0) {
            $who = ['reader' => '读者', 'author' => '作者', 'platform' => '平台'][$bearer] ?? '读者';
            $base .= " 退款手续费 {$rate}%，由{$who}承担。";
        }
        return $base;
    }

    private static function flag($v, bool $default): bool
    {
        if ($v === null || $v === '') {
            return $default;
        }
        if (is_bool($v)) {
            return $v;
        }
        if (is_numeric($v)) {
            return (float)$v > 0;
        }
        return in_array(strtolower(trim((string)$v)), ['1', 'true', 'yes', 'on', 'open'], true);
    }

    private static function rate($v, float $default = 0.0): float
    {
        if ($v === null || $v === '' || !is_numeric($v)) {
            return $default;
        }
        return round(max(0.0, min(self::MAX_FEE_RATE, (float)$v)), 2);
    }
}
