<?php

declare(strict_types=1);

namespace Hublog\Core;

/**
 * 内容付费三期 · 提现冻结余额服务（数据层闭环）。
 *
 * 资金模型（与《内容付费-发布端自主定价与作者提现方案》第三期、评审基线裁决 1 一致）：
 *   - 真钱始终在平台账户，作者只有「余额 / 冻结 / 已提现」数字账目，系统只记账不自动出款；
 *   - 账户口径：balance = 当前可提现余额，frozen = 已划入冻结区待打款/待退回的金额，
 *     总余额 = balance + frozen。申请提现把钱从可用余额「转移」到冻结区：
 *     balance -= amount 且 frozen += amount（钱仍在作者账上，只是锁定未付出系统）；
 *     打款只减 frozen（真钱离账），驳回/失败则 frozen -= amount 且 balance += amount 原路退回；
 *   - 冻结而非直付 + 事务内条件重读（balance >= 本次额），防并发超提；
 *   - 申请时落实名/收款账户快照，打款按快照核对，堵「申请时未实名→中途实名绕过校验」漏洞。
 *
 * 幂等与一致性：
 *   - 提现单号 WD + biz_key=withdraw:<requestNo> 双唯一，重复申请直接返回原单，不重复冻结；
 *   - 状态条件更新（WHERE status IN (...)）作并发守卫，重复打款/驳回不重复动账；
 *   - 钱包流水 freeze / unfreeze 用独立 biz_key，与资金幂等键分域，互不干扰。
 *
 * 金额一律整数分；写 users.balance / users.frozen 时才 number_format 转元（与结算/退款同口径）。
 * 税务字段只留痕、不内置税率与计算规则（2025-16 累计预扣法规则由部署者/财务在后台填）。
 */
final class WithdrawService
{
    private const PREFIX = 'WD';

    public const STATUS_PENDING   = 'pending';
    public const STATUS_APPROVING = 'approving';
    public const STATUS_PAYING    = 'paying';
    public const STATUS_PAID      = 'paid';
    public const STATUS_FAILED    = 'failed';
    public const STATUS_CANCELLED = 'cancelled';
    public const STATUS_REJECTED  = 'rejected';

    /** 可推进到「打款」的前置状态 */
    private const PRE_PAY_STATES = [self::STATUS_PENDING, self::STATUS_APPROVING, self::STATUS_PAYING];
    /** 可驳回/撤销的前置状态（未出款） */
    private const PRE_CANCEL_STATES = [self::STATUS_PENDING, self::STATUS_APPROVING];

    /** 防御后台误填：手续费率上限 50%，单笔/单日限额上限 1000 万元 */
    private const MAX_FEE_RATE = 50.0;
    private const MAX_AMOUNT_CENTS = 1000000000;

    public const DEFAULT_FEE_RATE = 0.0;
    public const DEFAULT_MIN_CENTS = 1000;
    public const DEFAULT_DAILY_LIMIT_CENTS = 500000;

    /**
     * 读取并钳制后台策略（settings 无缓存直读：提现金额敏感，必须拿最新值）。
     *
     * @return array{fee_rate:float,min_cents:int,daily_limit_cents:int,realname_required:bool,channel:string,tax_voucher_required:bool}
     */
    public static function config(): array
    {
        $rate = self::numeric(SettingsRepository::fetchValueByKey('contentpay_withdraw_fee_rate'));
        $min = self::numeric(SettingsRepository::fetchValueByKey('contentpay_withdraw_min_cents'));
        $daily = self::numeric(SettingsRepository::fetchValueByKey('contentpay_withdraw_daily_limit_cents'));
        $channel = trim((string)(SettingsRepository::fetchValueByKey('contentpay_withdraw_channel') ?? ''));
        return [
            'fee_rate' => $rate === null ? self::DEFAULT_FEE_RATE : max(0.0, min(self::MAX_FEE_RATE, $rate)),
            'min_cents' => $min === null ? self::DEFAULT_MIN_CENTS : max(0, min(self::MAX_AMOUNT_CENTS, (int)$min)),
            'daily_limit_cents' => $daily === null ? self::DEFAULT_DAILY_LIMIT_CENTS : max(0, min(self::MAX_AMOUNT_CENTS, (int)$daily)),
            'realname_required' => self::flag(SettingsRepository::fetchValueByKey('contentpay_withdraw_realname_required')),
            'channel' => $channel !== '' ? $channel : 'manual',
            'tax_voucher_required' => self::flag(SettingsRepository::fetchValueByKey('contentpay_withdraw_tax_voucher_required')),
        ];
    }

    /**
     * 后台保存策略的白名单归一化。金额界面按「元」填，这里换算成「分」落库。
     *
     * @return array{ok:bool,error:string,config:array<string,string>|null}
     */
    public static function normalizeConfig($feeRate, $minYuan, $dailyLimitYuan, $realnameRequired, $channel, $taxVoucherRequired): array
    {
        $rate = self::numeric($feeRate);
        $min = self::numeric($minYuan);
        $daily = self::numeric($dailyLimitYuan);
        if ($rate === null || $rate < 0 || $rate > self::MAX_FEE_RATE) {
            return self::normErr('提现手续费率需在 0 至 50 之间');
        }
        if ($min === null || $min < 0 || $min > self::MAX_AMOUNT_CENTS / 100) {
            return self::normErr('最低提现额需在 0 至 1000 万元之间');
        }
        if ($daily === null || $daily < 0 || $daily > self::MAX_AMOUNT_CENTS / 100) {
            return self::normErr('单日提现限额需在 0 至 1000 万元之间');
        }
        $ch = strtolower(trim((string)$channel));
        if (!in_array($ch, ['manual', 'wxpay', 'alipay'], true)) {
            return self::normErr('打款通道需为 manual/wxpay/alipay');
        }
        return [
            'ok' => true, 'error' => '',
            'config' => [
                'contentpay_withdraw_fee_rate' => (string)round($rate, 2),
                'contentpay_withdraw_min_cents' => (string)((int)round($min * 100)),
                'contentpay_withdraw_daily_limit_cents' => (string)((int)round($daily * 100)),
                'contentpay_withdraw_realname_required' => $realnameRequired ? '1' : '0',
                'contentpay_withdraw_channel' => $ch,
                'contentpay_withdraw_tax_voucher_required' => $taxVoucherRequired ? '1' : '0',
            ],
        ];
    }

    private static function normErr(string $error): array
    {
        return ['ok' => false, 'error' => $error, 'config' => null];
    }

    /**
     * 手续费试算：到账 = 申请额 - floor(申请额 × 费率%)。
     *
     * @return array{amount_cents:int,fee_rate:float,fee_cents:int,actual_cents:int}
     */
    public static function quote(int $amountCents): array
    {
        $cfg = self::config();
        $fee = $amountCents > 0 ? (int)floor($amountCents * $cfg['fee_rate'] / 100) : 0;
        return [
            'amount_cents' => $amountCents,
            'fee_rate' => $cfg['fee_rate'],
            'fee_cents' => $fee,
            'actual_cents' => max(0, $amountCents - $fee),
        ];
    }

    /** 作者可提现额（分）= balance（冻结额已在申请时从 balance 划出），事务内调用会重读最新值 */
    public static function availableCents(int $userId): int
    {
        if ($userId <= 0) {
            return 0;
        }
        $row = Database::fetchOne("SELECT balance FROM users WHERE id = ? LIMIT 1", [$userId]);
        if (!$row) {
            return 0;
        }
        return max(0, (int)round(((float)($row['balance'] ?? 0)) * 100));
    }

    /**
     * 申请提现（含冻结）。校验最低额、可提现余额、单日限额、实名开关；
     * 事务内条件更新余额实现「冻结转移」，写提现单与冻结流水。
     *
     * @param int    $userId      作者用户ID
     * @param int    $amountCents 申请提现额（分）
     * @param array  $payAccount  收款账户快照（脱敏后数组，如 channel/account_masked/bank）
     * @return array{ok:bool,error:string,withdrawal:array<string,mixed>|null}
     */
    public static function apply(int $userId, int $amountCents, array $payAccount = []): array
    {
        if ($userId <= 0 || $amountCents <= 0) {
            return ['ok' => false, 'error' => '提现金额无效', 'withdrawal' => null];
        }
        $cfg = self::config();
        if ($amountCents < $cfg['min_cents']) {
            return ['ok' => false, 'error' => '低于最低提现额', 'withdrawal' => null];
        }
        if ($amountCents > self::MAX_AMOUNT_CENTS) {
            return ['ok' => false, 'error' => '提现金额超出上限', 'withdrawal' => null];
        }

        Database::beginTransaction();
        try {
            // 事务内重读用户 + 实名状态，防止申请过程中账号被注销/实名被撤销
            $user = Database::fetchOne(
                "SELECT id, balance, frozen, realname_verified, status, deleted_at FROM users WHERE id = ? LIMIT 1",
                [$userId]
            );
            if (!$user || (int)($user['status'] ?? 0) !== 1 || !empty($user['deleted_at'])) {
                throw new \RuntimeException('账号状态异常，无法提现');
            }
            if ($cfg['realname_required'] && (int)($user['realname_verified'] ?? 0) !== 1) {
                throw new \RuntimeException('需先完成实名认证');
            }
            $available = max(0, (int)round(((float)($user['balance'] ?? 0)) * 100));
            if ($available < $amountCents) {
                throw new \RuntimeException('可提现余额不足');
            }

            // 单日限额：当日进行中 + 已打款的合计额（不含驳回/失败/撤销）
            $todayFrom = date('Y-m-d 00:00:00');
            $todaySum = (int)Database::fetchColumn(
                "SELECT COALESCE(SUM(amount_cents), 0) FROM withdrawals
                 WHERE user_id = ? AND created_at >= ? AND status IN ('pending','approving','paying','paid')",
                [$userId, $todayFrom]
            );
            if ($cfg['daily_limit_cents'] > 0 && $todaySum + $amountCents > $cfg['daily_limit_cents']) {
                throw new \RuntimeException('超出单日提现限额');
            }

            $requestNo = OrderNo::generate(self::PREFIX);
            $q = self::quote($amountCents);
            $amount = number_format($amountCents / 100, 2, '.', '');
            $channel = strtolower(trim((string)($payAccount['channel'] ?? $cfg['channel'])));

            // 通道就绪校验：在线通道必须已开通且凭证齐全，且作者提交了可打款的收款标识，
            // 否则冻结后无人能打款。手动通道允许只留备注（由站长线下收款）。
            $gateway = WithdrawChannelRegistry::get($channel);
            if (!$gateway) {
                throw new \RuntimeException('不支持的打款通道');
            }
            $settings = WithdrawChannelRegistry::settings();
            $readiness = $gateway->readiness($settings);
            if (!$readiness['ready']) {
                throw new \RuntimeException('打款通道未开放：' . implode('、', $readiness['missing']));
            }
            $rawAccount = (array)($payAccount['pay_account'] ?? []);
            if (!$rawAccount) {
                // 兼容旧版只提交备注的调用：从中提取可用收款标识
                foreach (['openid', 'alipay', 'account'] as $k) {
                    if (isset($payAccount[$k])) {
                        $rawAccount[$k] = $payAccount[$k];
                    }
                }
            }
            if ($channel !== WithdrawChannelRegistry::MANUAL) {
                $hasPayee = false;
                foreach (($channel === WithdrawChannelRegistry::WXPAY ? ['openid', 'account'] : ['account', 'alipay']) as $k) {
                    if (trim((string)($rawAccount[$k] ?? '')) !== '') {
                        $hasPayee = true;
                        break;
                    }
                }
                if (!$hasPayee) {
                    throw new \RuntimeException('请填写有效的收款账号，否则无法打款');
                }
            }

            // 条件更新 = 并发守卫：只有 balance 仍充足才冻结成功。
            // CAST(? AS REAL) 显式定参：SQLite 下「列运算 >= 裸参数」绑定会失效（项目既有同类坑），
            // MySQL 同样支持该写法，两端语义一致。
            $freeze = Database::getInstance()->prepare(
                "UPDATE users SET balance = balance - ?, frozen = frozen + ?
                 WHERE id = ? AND balance >= CAST(? AS REAL)"
            );
            $freeze->execute([$amount, $amount, $userId, $amount]);
            if ($freeze->rowCount() === 0) {
                throw new \RuntimeException('余额已被其他提现占用，请重试');
            }

            Database::insert('withdrawals', [
                'request_no' => $requestNo,
                'user_id' => $userId,
                'amount_cents' => $amountCents,
                'fee_rate' => number_format($q['fee_rate'], 2, '.', ''),
                'fee_cents' => $q['fee_cents'],
                'actual_cents' => $q['actual_cents'],
                'status' => self::STATUS_PENDING,
                'pay_channel' => $channel,
                'out_bill_no' => '',
                'pay_account' => $rawAccount ? self::jsonSnap(self::sanitizeRawAccount($rawAccount)) : '',
                'channel_status' => '',
                'channel_response' => '',
                'pay_account_snapshot' => self::jsonSnap(self::sanitizeAccount($payAccount)),
                'realname_snapshot' => self::buildRealnameSnapshot($userId, $user),
                'tax_gross_cents' => 0,
                'tax_withheld_cents' => 0,
                'tax_net_cents' => 0,
                'voucher_no' => '',
                'tax_reported' => 0,
                'audit_by' => 0,
                'audit_reason' => '',
                'biz_key' => 'withdraw:' . $requestNo,
                'created_at' => date('Y-m-d H:i:s'),
                'updated_at' => date('Y-m-d H:i:s'),
            ]);

            $fresh = Database::fetchOne("SELECT balance FROM users WHERE id = ? LIMIT 1", [$userId]);
            Database::insert('wallet_logs', [
                'user_id' => $userId,
                'amount' => '-' . $amount,
                'type' => 'consume',
                'biz_type' => 'withdraw',
                'biz_id' => 0,
                'biz_key' => 'withdraw-freeze:' . $requestNo,
                'balance_after' => (float)($fresh['balance'] ?? 0),
                'remark' => '申请提现冻结（提现单 ' . $requestNo . '）',
            ]);

            Database::commit();
            $row = Database::fetchOne("SELECT * FROM withdrawals WHERE request_no = ? LIMIT 1", [$requestNo]);
            return ['ok' => true, 'error' => '', 'withdrawal' => self::format($row ?: [])];
        } catch (\Throwable $e) {
            Database::rollBack();
            Logger::error('[Hublog withdraw apply] ' . $e->getMessage());
            return ['ok' => false, 'error' => $e->getMessage(), 'withdrawal' => null];
        }
    }

    /**
     * 审核通过：pending → approving（未打款，仍冻结）。重复审核幂等。
     */
    public static function approve(int $withdrawId, int $adminId, string $reason = ''): array
    {
        if ($withdrawId <= 0 || $adminId <= 0) {
            return self::opErr('参数无效');
        }
        $row = self::find($withdrawId);
        if (!$row) {
            return self::opErr('提现单不存在');
        }
        if ((string)$row['status'] !== self::STATUS_PENDING) {
            return self::opErr('仅待审核提现单可通过');
        }
        $guard = Database::getInstance()->prepare(
            "UPDATE withdrawals SET status = ?, audit_by = ?, audit_reason = ?, audit_at = NOW(), updated_at = NOW()
             WHERE id = ? AND status = ?"
        );
        $guard->execute([self::STATUS_APPROVING, $adminId, mb_substr($reason, 0, 500), $withdrawId, self::STATUS_PENDING]);
        if ($guard->rowCount() === 0) {
            return self::opErr('提现单状态已变更');
        }
        self::adminAudit($adminId, 'withdraw.approve', (string)$row['request_no'], ['status' => self::STATUS_APPROVING]);
        return ['ok' => true, 'error' => '', 'withdrawal' => self::format(self::find($withdrawId) ?: [])];
    }

    /**
     * 打款完成：approving/pending/paying → paid，扣冻结余额（balance 已在申请时扣）。
     * 打款金额按提现单快照（amount_cents），手续费/税务口径随单落库留痕。
     *
     * @param array{tax_gross_cents?:int,tax_withheld_cents?:int,tax_net_cents?:int,voucher_no?:string,tax_reported?:bool} $tax
     */
    public static function markPaid(
        int $withdrawId,
        int $adminId,
        string $outBillNo = '',
        array $tax = []
    ): array {
        if ($withdrawId <= 0 || $adminId <= 0) {
            return self::opErr('参数无效');
        }
        Database::beginTransaction();
        try {
            $row = self::find($withdrawId);
            if (!$row || !in_array((string)$row['status'], self::PRE_PAY_STATES, true)) {
                throw new \RuntimeException('提现单不可打款');
            }
            // 快照核对：收款账户/实名留痕不得为空（申请时应已写入）
            if (trim((string)$row['realname_snapshot']) === '') {
                throw new \RuntimeException('提现单缺少实名快照，禁止打款');
            }
            $userId = (int)$row['user_id'];
            $amountCents = (int)$row['amount_cents'];
            $amount = number_format($amountCents / 100, 2, '.', '');

            // 条件更新：frozen 需足够，防重复打款二次扣减
            $thaw = Database::getInstance()->prepare(
                "UPDATE users SET frozen = frozen - ? WHERE id = ? AND frozen >= ?"
            );
            $thaw->execute([$amount, $userId, $amount]);
            if ($thaw->rowCount() === 0) {
                throw new \RuntimeException('冻结余额异常，打款中止');
            }

            $taxGross = isset($tax['tax_gross_cents']) ? max(0, (int)$tax['tax_gross_cents']) : 0;
            $taxWithheld = isset($tax['tax_withheld_cents']) ? max(0, (int)$tax['tax_withheld_cents']) : 0;
            $taxNet = isset($tax['tax_net_cents']) ? max(0, (int)$tax['tax_net_cents']) : 0;
            $guard = Database::getInstance()->prepare(
                "UPDATE withdrawals
                 SET status = ?, out_bill_no = ?, audit_by = ?, paid_at = NOW(), updated_at = NOW(),
                     tax_gross_cents = ?, tax_withheld_cents = ?, tax_net_cents = ?,
                     voucher_no = ?, tax_reported = ?
                 WHERE id = ? AND status = ?"
            );
            $guard->execute([
                self::STATUS_PAID,
                mb_substr($outBillNo, 0, 64),
                $adminId,
                $taxGross, $taxWithheld, $taxNet,
                mb_substr((string)($tax['voucher_no'] ?? ''), 0, 64),
                !empty($tax['tax_reported']) ? 1 : 0,
                $withdrawId, (string)$row['status'],
            ]);
            if ($guard->rowCount() === 0) {
                throw new \RuntimeException('提现单状态已变更');
            }
            Database::commit();
        } catch (\Throwable $e) {
            Database::rollBack();
            return self::opErr($e->getMessage());
        }
        self::adminAudit($adminId, 'withdraw.paid', (string)$row['request_no'], [
            'amount_cents' => $amountCents, 'out_bill_no' => $outBillNo,
        ]);
        return ['ok' => true, 'error' => '', 'withdrawal' => self::format(self::find($withdrawId) ?: [])];
    }

    /**
     * 按提现单所选通道发起真实打款（在线通道），成功后落通道流水并推进到 paid。
     *
     * 状态机：
     *   - 通道返回 success → 直接 markPaid（扣冻结、单号落库、审计）
     *   - 通道返回 processing → 提现单置 paying，等后台「同步通道状态」确认后再 markPaid
     *   - 通道返回 fail → 只记通道状态与响应，不动冻结、不改审核状态，由站长决定重试或驳回
     *   - 已有在飞/成功请求 → 先查单，避免重复发起（通道侧按 out_bill_no 去重）
     *
     * @param array{out_bill_no?:string,tax_gross_cents?:int,tax_withheld_cents?:int,tax_net_cents?:int,voucher_no?:string,tax_reported?:bool} $opts
     */
    public static function payViaChannel(int $withdrawId, int $adminId, array $opts = []): array
    {
        if ($withdrawId <= 0 || $adminId <= 0) {
            return self::opErr('参数无效');
        }
        $row = self::find($withdrawId);
        if (!$row || !in_array((string)$row['status'], self::PRE_PAY_STATES, true)) {
            return self::opErr('提现单不可打款');
        }
        $channel = strtolower(trim((string)($row['pay_channel'] ?? 'manual')));
        $gateway = WithdrawChannelRegistry::get($channel);
        if (!$gateway) {
            return self::opErr('不支持的打款通道：' . $channel);
        }
        $settings = WithdrawChannelRegistry::settings();
        $readiness = $gateway->readiness($settings);
        if (!$readiness['ready']) {
            return self::opErr('通道未就绪：' . implode('、', $readiness['missing']));
        }

        $billNo = trim((string)($row['out_bill_no'] ?? ''));
        $channelState = strtolower(trim((string)($row['channel_status'] ?? '')));
        if ($billNo !== '' && in_array($channelState, ['success', 'processing', 'accepted'], true)) {
            $check = $gateway->query(['out_bill_no' => $billNo, 'settings' => $settings]);
            if ($check['ok'] && $check['status'] === 'success') {
                self::updateChannelMeta($withdrawId, 'success', $check['response'], $billNo);
                return self::markPaid($withdrawId, $adminId, $billNo, self::taxFromOpts($opts));
            }
            if ($check['ok'] && $check['status'] === 'processing') {
                return self::opErr('通道已有在飞打款，请稍后点「同步通道状态」');
            }
            // 查单确认失败 → 允许重新发起（管理员已修正收款账户时）
        }

        $rawAccount = json_decode((string)($row['pay_account'] ?? ''), true);
        $rawAccount = is_array($rawAccount) ? $rawAccount : [];
        if ($channel !== WithdrawChannelRegistry::MANUAL && !$rawAccount) {
            return self::opErr('提现单缺少收款账户，无法发起通道打款');
        }

        $tax = self::taxFromOpts($opts);
        $payCents = WithdrawChannelRegistry::payCents($row, $tax);
        $ctx = [
            'request_no' => (string)$row['request_no'],
            'pay_cents' => $payCents,
            'pay_account' => $rawAccount,
            'remark' => '内容付费提现 ' . $row['request_no'],
            'settings' => $settings,
            'manual_bill_no' => trim((string)($opts['out_bill_no'] ?? '')),
        ];
        try {
            $res = $gateway->transfer($ctx);
        } catch (\Throwable $e) {
            $res = ['ok' => false, 'error' => '通道调用异常：' . $e->getMessage(),
                    'out_bill_no' => '', 'status' => 'fail', 'response' => []];
        }
        if (!$res['ok']) {
            self::updateChannelMeta($withdrawId, 'fail', $res['response'] ?? []);
            self::adminAudit($adminId, 'withdraw.channel.fail', (string)$row['request_no'], [
                'channel' => $channel, 'error' => mb_substr($res['error'], 0, 200),
            ]);
            return self::opErr($res['error']);
        }

        $status = strtolower((string)($res['status'] ?? 'unknown'));
        self::updateChannelMeta($withdrawId, $status, $res['response'] ?? [], (string)($res['out_bill_no'] ?? ''));
        self::adminAudit($adminId, 'withdraw.channel.transfer', (string)$row['request_no'], [
            'channel' => $channel, 'status' => $status,
            'out_bill_no' => (string)($res['out_bill_no'] ?? ''), 'pay_cents' => $payCents,
        ]);

        if ($status === 'success') {
            return self::markPaid($withdrawId, $adminId, (string)($res['out_bill_no'] ?? ''), $tax);
        }
        if ($status === 'processing' || $status === 'accepted' || $status === 'manual') {
            if ($status === 'manual') {
                return self::markPaid($withdrawId, $adminId, (string)($res['out_bill_no'] ?? ''), $tax);
            }
            Database::getInstance()->prepare(
                "UPDATE withdrawals SET status = ?, updated_at = CURRENT_TIMESTAMP
                 WHERE id = ? AND status IN ('pending','approving','paying')"
            )->execute([self::STATUS_PAYING, $withdrawId]);
            return [
                'ok' => true, 'error' => '', 'pending' => true,
                'withdrawal' => self::format(self::find($withdrawId) ?: []),
            ];
        }
        return self::opErr('通道返回未知状态：' . $status);
    }

    /** 后台「同步通道状态」：查单确认后再推进资金，避免「受理中」被误判为到账 */
    public static function syncChannelStatus(int $withdrawId, int $adminId): array
    {
        if ($withdrawId <= 0 || $adminId <= 0) {
            return self::opErr('参数无效');
        }
        $row = self::find($withdrawId);
        if (!$row) {
            return self::opErr('提现单不存在');
        }
        if ((string)$row['status'] === self::STATUS_PAID) {
            return ['ok' => true, 'error' => '', 'synced' => false,
                    'withdrawal' => self::format($row)];
        }
        $billNo = trim((string)($row['out_bill_no'] ?? ''));
        if ($billNo === '') {
            return self::opErr('提现单尚无通道流水号，无法查询');
        }
        $gateway = WithdrawChannelRegistry::get((string)($row['pay_channel'] ?? ''));
        if (!$gateway) {
            return self::opErr('不支持的打款通道');
        }
        $settings = WithdrawChannelRegistry::settings();
        $res = $gateway->query(['out_bill_no' => $billNo, 'settings' => $settings]);
        if (!$res['ok']) {
            return self::opErr($res['error']);
        }
        $status = strtolower((string)($res['status'] ?? 'unknown'));
        self::updateChannelMeta($withdrawId, $status, $res['response'] ?? [], $billNo);
        self::adminAudit($adminId, 'withdraw.channel.sync', (string)$row['request_no'], [
            'channel' => (string)$row['pay_channel'], 'status' => $status,
        ]);
        if ($status === 'success') {
            $paid = self::markPaid($withdrawId, $adminId, $billNo, self::taxFromOpts([]));
            if (!$paid['ok']) {
                return $paid;
            }
            return ['ok' => true, 'error' => '', 'synced' => true, 'withdrawal' => $paid['withdrawal']];
        }
        return ['ok' => true, 'error' => '', 'synced' => false, 'withdrawal' => self::format(self::find($withdrawId) ?: [])];
    }

    /** @return array{tax_gross_cents:int,tax_withheld_cents:int,tax_net_cents:int,voucher_no:string,tax_reported:bool} */
    private static function taxFromOpts(array $opts): array
    {
        return [
            'tax_gross_cents' => (int)($opts['tax_gross_cents'] ?? 0),
            'tax_withheld_cents' => (int)($opts['tax_withheld_cents'] ?? 0),
            'tax_net_cents' => (int)($opts['tax_net_cents'] ?? 0),
            'voucher_no' => trim((string)($opts['voucher_no'] ?? '')),
            'tax_reported' => !empty($opts['tax_reported']),
        ];
    }

    private static function updateChannelMeta(int $withdrawId, string $status, array $response, ?string $billNo = null): void
    {
        $sets = "channel_status = ?, channel_response = ?, updated_at = CURRENT_TIMESTAMP";
        $params = [mb_substr($status, 0, 32), self::jsonSnap($response)];
        if ($billNo !== null) {
            $sets .= ', out_bill_no = ?';
            $params[] = mb_substr($billNo, 0, 64);
        }
        $params[] = $withdrawId;
        Database::getInstance()->prepare("UPDATE withdrawals SET {$sets} WHERE id = ?")->execute($params);
    }

    /**
     * 驳回 / 失败 / 撤销：未出款的提现单原路解冻（frozen -= amount 且 balance += amount）。
     * 通道侧若有在飞请求，由适配层在调用本方法前/后强制作废（本期为手动通道，无在飞请求）。
     */
    public static function release(int $withdrawId, int $adminId, string $targetStatus, string $reason = ''): array
    {
        if (!in_array($targetStatus, [self::STATUS_REJECTED, self::STATUS_FAILED, self::STATUS_CANCELLED], true)) {
            return self::opErr('目标状态无效');
        }
        Database::beginTransaction();
        try {
            $row = self::find($withdrawId);
            if (!$row || !in_array((string)$row['status'], self::PRE_CANCEL_STATES, true)) {
                throw new \RuntimeException('提现单不可解冻');
            }
            $userId = (int)$row['user_id'];
            $amountCents = (int)$row['amount_cents'];
            $amount = number_format($amountCents / 100, 2, '.', '');

            $unfreeze = Database::getInstance()->prepare(
                "UPDATE users SET frozen = frozen - ?, balance = balance + ? WHERE id = ? AND frozen >= ?"
            );
            $unfreeze->execute([$amount, $amount, $userId, $amount]);
            if ($unfreeze->rowCount() === 0) {
                throw new \RuntimeException('冻结余额异常，解冻中止');
            }

            $guard = Database::getInstance()->prepare(
                "UPDATE withdrawals SET status = ?, audit_by = ?, audit_reason = ?, audit_at = NOW(), updated_at = NOW()
                 WHERE id = ? AND status = ?"
            );
            $guard->execute([$targetStatus, $adminId, mb_substr($reason, 0, 500), $withdrawId, (string)$row['status']]);
            if ($guard->rowCount() === 0) {
                throw new \RuntimeException('提现单状态已变更');
            }

            $fresh = Database::fetchOne("SELECT balance FROM users WHERE id = ? LIMIT 1", [$userId]);
            Database::insert('wallet_logs', [
                'user_id' => $userId,
                'amount' => $amount,
                'type' => 'refund',
                'biz_type' => 'withdraw',
                'biz_id' => 0,
                'biz_key' => 'withdraw-unfreeze:' . $row['request_no'],
                'balance_after' => (float)($fresh['balance'] ?? 0),
                'remark' => '提现解冻退回（提现单 ' . $row['request_no'] . '）',
            ]);
            Database::commit();
        } catch (\Throwable $e) {
            Database::rollBack();
            return self::opErr($e->getMessage());
        }
        if ($adminId > 0) {
            self::adminAudit($adminId, 'withdraw.' . $targetStatus, (string)$row['request_no'], ['reason' => $reason]);
        }
        return ['ok' => true, 'error' => '', 'withdrawal' => self::format(self::find($withdrawId) ?: [])];
    }

    private static function find(int $id): ?array
    {
        $row = Database::fetchOne("SELECT * FROM withdrawals WHERE id = ? LIMIT 1", [$id]);
        return $row ?: null;
    }

    private static function opErr(string $error): array
    {
        return ['ok' => false, 'error' => $error, 'withdrawal' => null];
    }

    /** 申请时落实名快照：复用 users.realname_verified + realname_records（脱敏字段），不新建实名模块 */
    private static function buildRealnameSnapshot(int $userId, array $user): string
    {
        $snap = [
            'verified' => (int)($user['realname_verified'] ?? 0) === 1,
            'verified_at' => $user['realname_verified_at'] ?? null,
            'record' => null,
        ];
        try {
            $rec = Database::fetchOne(
                "SELECT real_name_masked, id_card_masked, status, provider, verified_at
                 FROM realname_records WHERE user_id = ? AND status = 'verified'
                 ORDER BY verified_at DESC, id DESC LIMIT 1",
                [$userId]
            );
            if ($rec) {
                $snap['record'] = [
                    'name' => (string)($rec['real_name_masked'] ?? ''),
                    'id_card' => (string)($rec['id_card_masked'] ?? ''),
                    'provider' => (string)($rec['provider'] ?? ''),
                    'verified_at' => $rec['verified_at'] ?? null,
                ];
            }
        } catch (\Throwable $e) {
            // 老库无 realname_records 时不阻塞提现，只留 verified 标记
        }
        return self::jsonSnap($snap);
    }

    /** 收款账户只留脱敏字段，禁止明文卡号/账号入库快照 */
    private static function sanitizeAccount(array $payAccount): array
    {
        $out = [];
        foreach (['channel', 'bank', 'account_masked', 'holder', 'type'] as $k) {
            if (isset($payAccount[$k])) {
                $out[$k] = mb_substr((string)$payAccount[$k], 0, 64);
            }
        }
        return $out;
    }

    /** 收款标识明文只保留转账必需字段并限长；该字段绝不进入任何 API 输出与审计日志 */
    private static function sanitizeRawAccount(array $raw): array
    {
        $out = [];
        foreach (['openid', 'alipay', 'account', 'identity_type', 'holder'] as $k) {
            if (isset($raw[$k])) {
                $out[$k] = mb_substr(trim((string)$raw[$k]), 0, 128);
            }
        }
        return $out;
    }

    private static function jsonSnap(array $data): string
    {
        return (string)json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    private static function adminAudit(int $adminId, string $action, string $targetId, array $detail): void
    {
        try {
            Database::insert('admin_audit_logs', [
                'admin_id' => $adminId,
                'action' => $action,
                'target_type' => 'withdrawal',
                'target_id' => mb_substr($targetId, 0, 64),
                'detail' => self::jsonSnap($detail),
                'ip' => '',
                'created_at' => date('Y-m-d H:i:s'),
            ]);
        } catch (\Throwable $e) {
            Logger::error('[Hublog withdraw audit] ' . $e->getMessage());
        }
    }

    /** 作者提现概览：可提现 / 冻结 / 累计已提现（分→元展示） */
    public static function summary(int $userId): array
    {
        $empty = ['available' => '0.00', 'frozen' => '0.00', 'paid_total' => '0.00', 'pending_total' => '0.00'];
        if ($userId <= 0) {
            return $empty;
        }
        $row = Database::fetchOne("SELECT balance, frozen FROM users WHERE id = ? LIMIT 1", [$userId]);
        $balance = (float)($row['balance'] ?? 0);
        $frozen = (float)($row['frozen'] ?? 0);
        $agg = Database::fetchOne(
            "SELECT
               COALESCE(SUM(CASE WHEN status = 'paid' THEN amount_cents ELSE 0 END), 0) AS paid,
               COALESCE(SUM(CASE WHEN status IN ('pending','approving','paying') THEN amount_cents ELSE 0 END), 0) AS pending
             FROM withdrawals WHERE user_id = ?",
            [$userId]
        ) ?: [];
        return [
            'available' => number_format(max(0, $balance), 2, '.', ''),
            'frozen' => number_format($frozen, 2, '.', ''),
            'paid_total' => number_format(((int)($agg['paid'] ?? 0)) / 100, 2, '.', ''),
            'pending_total' => number_format(((int)($agg['pending'] ?? 0)) / 100, 2, '.', ''),
        ];
    }

    /** 提现单列表（前台/后台共用，字段收窄） */
    public static function list(int $userId, int $limit = 20): array
    {
        if ($userId <= 0) {
            return [];
        }
        $limit = max(1, min(50, $limit));
        $rows = Database::fetchAll(
            "SELECT id, request_no, amount_cents, fee_cents, actual_cents, status, pay_channel,
                    out_bill_no, channel_status, audit_reason, created_at, audit_at, paid_at
             FROM withdrawals WHERE user_id = ? ORDER BY id DESC LIMIT {$limit}",
            [$userId]
        );
        return array_map(static function ($r): array {
            return self::format($r);
        }, $rows);
    }

    /**
     * 后台提现审核列表（带用户名/实名快照，供审核核对）。
     *
     * @return array{total:int,list:list<array<string,mixed>>}
     */
    public static function adminList(string $status, string $keyword, int $page, int $limit): array
    {
        $limit = max(1, min(100, $limit));
        $offset = max(0, ($page - 1) * $limit);
        $where = '1 = 1';
        $params = [];
        $allowed = [self::STATUS_PENDING, self::STATUS_APPROVING, self::STATUS_PAYING,
            self::STATUS_PAID, self::STATUS_FAILED, self::STATUS_CANCELLED, self::STATUS_REJECTED];
        if ($status !== '' && in_array($status, $allowed, true)) {
            $where .= ' AND w.status = ?';
            $params[] = $status;
        }
        if ($keyword !== '') {
            $where .= ' AND (w.request_no LIKE ? OR u.username LIKE ? OR u.nickname LIKE ?)';
            $like = '%' . $keyword . '%';
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
        }
        $total = (int)Database::fetchColumn(
            "SELECT COUNT(*) FROM withdrawals w LEFT JOIN users u ON u.id = w.user_id WHERE {$where}",
            $params
        );
        // 显式列：pay_account（收款标识明文）与 channel_response 绝不进入后台列表查询
        $rows = Database::fetchAll(
            "SELECT w.id, w.user_id, w.request_no, w.amount_cents, w.fee_cents, w.actual_cents,
                    w.status, w.pay_channel, w.out_bill_no, w.channel_status,
                    w.pay_account_snapshot, w.realname_snapshot, w.tax_gross_cents,
                    w.tax_withheld_cents, w.tax_net_cents, w.voucher_no, w.tax_reported,
                    w.audit_reason, w.audit_at, w.paid_at, w.created_at,
                    u.username, u.nickname
             FROM withdrawals w
             LEFT JOIN users u ON u.id = w.user_id
             WHERE {$where} ORDER BY w.id DESC LIMIT {$offset}, {$limit}",
            $params
        );
        $list = array_map(static function ($r): array {
            $item = self::format($r);
            $item['user_id'] = (int)($r['user_id'] ?? 0);
            $item['username'] = (string)($r['username'] ?? '');
            $item['nickname'] = (string)($r['nickname'] ?? '');
            $item['fee_rate'] = (string)($r['fee_rate'] ?? '0.00');
            $item['tax_gross'] = number_format(((int)($r['tax_gross_cents'] ?? 0)) / 100, 2, '.', '');
            $item['tax_withheld'] = number_format(((int)($r['tax_withheld_cents'] ?? 0)) / 100, 2, '.', '');
            $item['tax_net'] = number_format(((int)($r['tax_net_cents'] ?? 0)) / 100, 2, '.', '');
            $item['tax_reported'] = (int)($r['tax_reported'] ?? 0);
            $snap = json_decode((string)($r['realname_snapshot'] ?? ''), true);
            $item['realname'] = is_array($snap) ? [
                'verified' => !empty($snap['verified']),
                'name' => (string)($snap['record']['name'] ?? ''),
                'id_card' => (string)($snap['record']['id_card'] ?? ''),
            ] : ['verified' => false, 'name' => '', 'id_card' => ''];
            $account = json_decode((string)($r['pay_account_snapshot'] ?? ''), true);
            $item['pay_account'] = is_array($account) ? $account : [];
            return $item;
        }, $rows);
        return ['total' => $total, 'list' => $list];
    }

    private static function format(array $r): array
    {
        return [
            'id' => (int)($r['id'] ?? 0),
            'request_no' => (string)($r['request_no'] ?? ''),
            'amount' => number_format(((int)($r['amount_cents'] ?? 0)) / 100, 2, '.', ''),
            'fee' => number_format(((int)($r['fee_cents'] ?? 0)) / 100, 2, '.', ''),
            'actual' => number_format(((int)($r['actual_cents'] ?? 0)) / 100, 2, '.', ''),
            'status' => (string)($r['status'] ?? ''),
            'pay_channel' => (string)($r['pay_channel'] ?? ''),
            'out_bill_no' => (string)($r['out_bill_no'] ?? ''),
            'channel_status' => (string)($r['channel_status'] ?? ''),
            'audit_reason' => (string)($r['audit_reason'] ?? ''),
            'voucher_no' => (string)($r['voucher_no'] ?? ''),
            'created_at' => $r['created_at'] ?? null,
            'audit_at' => $r['audit_at'] ?? null,
            'paid_at' => $r['paid_at'] ?? null,
        ];
    }

    private static function numeric($v): ?float
    {
        if ($v === null || $v === '' || !is_numeric($v)) {
            return null;
        }
        return (float)$v;
    }

    private static function flag($v): bool
    {
        return in_array((string)$v, ['1', 'true', 'on'], true);
    }
}
