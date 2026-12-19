<?php

declare(strict_types=1);

namespace Hublog\Controllers;

use Hublog\Core\Cache;
use Hublog\Core\ContentPayRepository as Repo;
use Hublog\Core\ContentPaySettlementService as Settlement;
use Hublog\Core\ContentPayRefundService as Refund;
use Hublog\Core\ContentPayDirectService as Direct;
use Hublog\Core\WithdrawService as Withdraw;
use Hublog\Core\WithdrawChannelRegistry as Channels;
use Hublog\Core\FinanceExporter as Exporter;
use Hublog\Core\SettingsRepository;
use Hublog\Core\Database;
use Hublog\Core\Request;
use Hublog\Core\Response;

/**
 * V97 后台「内容付费」子域控制器。
 * 定价 / 专栏 / 条目 / 订单查询 / 免费赠送权益。全部需管理员。
 */
class AdminContentPayController extends AdminController
{
    public function orders(Request $request): Response
    {
        $this->requireAdmin($request);
        $status = trim((string)$request->getString('status'));
        $page = max(1, $request->getInt('page', 1));
        $limit = min(100, max(1, $request->getInt('limit', 20)));
        return Response::success(Repo::adminOrders($status, $page, $limit));
    }

    /** 定价 upsert：product_type=post|column, target_id, price, preview_ratio, status */
    public function saveProduct(Request $request): Response
    {
        $this->requireAdmin($request);
        $productType = (string)$request->getString('product_type');
        $targetId = $request->getInt('target_id');
        if (!in_array($productType, [Repo::PRODUCT_POST, Repo::PRODUCT_COLUMN], true) || $targetId <= 0) {
            return Response::error('参数错误', 400);
        }
        $price = round(max(0, (float)$request->getFloat('price', 0)), 2);
        $ratio = max(0, min(100, $request->getInt('preview_ratio', 30)));
        $validDays = max(0, $request->getInt('valid_days', 0));
        $status = in_array($request->getInt('status', 1), [0, 1], true) ? $request->getInt('status', 1) : 1;
        $postType = trim((string)$request->getString('post_type', 'normal')) ?: 'normal';

        Repo::upsertProduct($productType, $targetId, $postType, $price, $ratio, $validDays, $status);
        Cache::bumpNsVersion('contentpay');
        return Response::success(null, '保存成功');
    }

    /** 专栏 upsert：id>0 更新，否则新建；owner_id 默认取当前管理员 */
    public function saveColumn(Request $request): Response
    {
        $admin = $this->requireAdmin($request);
        $columnId = $request->getInt('id');
        $ownerId = $request->getInt('owner_id') > 0 ? $request->getInt('owner_id') : (int)($admin['id'] ?? 0);
        $title = trim((string)$request->getString('title'));
        if ($title === '') {
            return Response::error('专栏标题不能为空', 400);
        }
        $summary = trim((string)$request->getString('summary'));
        $cover = trim((string)$request->getString('cover'));
        $validDays = max(0, $request->getInt('valid_days', 365));
        $status = in_array($request->getInt('status', 1), [0, 1], true) ? $request->getInt('status', 1) : 1;

        $id = Repo::upsertColumn($columnId, $ownerId, $title, $summary, $cover, $validDays, $status);
        Cache::bumpNsVersion('contentpay');
        return Response::success(['id' => $id], '保存成功');
    }

    /** 专栏条目 upsert */
    public function saveItem(Request $request): Response
    {
        $this->requireAdmin($request);
        $columnId = $request->getInt('column_id');
        $postId = $request->getInt('post_id');
        if ($columnId <= 0 || $postId <= 0) {
            return Response::error('参数错误', 400);
        }
        $postType = trim((string)$request->getString('post_type', 'normal')) ?: 'normal';
        $sortOrder = $request->getInt('sort_order', 0);
        Repo::upsertItem($columnId, $postId, $postType, $sortOrder);
        Cache::bumpNsVersion('contentpay');
        return Response::success(null, '保存成功');
    }

    /** 删除专栏条目 */
    public function deleteItem(Request $request): Response
    {
        $this->requireAdmin($request);
        $columnId = $request->getInt('column_id');
        $itemId = $request->getInt('item_id');
        if ($columnId <= 0 || $itemId <= 0) {
            return Response::error('参数错误', 400);
        }
        Repo::deleteItem($columnId, $itemId);
        Cache::bumpNsVersion('contentpay');
        return Response::success(null, '删除成功');
    }

    /** 商品列表（定价页回显/编辑） */
    public function products(Request $request): Response
    {
        $this->requireAdmin($request);
        return Response::success(['list' => Repo::adminProducts()]);
    }

    /** 专栏列表（后台下拉用） */
    public function columns(Request $request): Response
    {
        $this->requireAdmin($request);
        return Response::success(['list' => Repo::adminColumns()]);
    }

    /** 免费赠送权益：user_id, product_type, target_id, days(0=永久) */
    public function grant(Request $request): Response
    {
        $this->requireAdmin($request);
        $userId = $request->getInt('user_id');
        $productType = (string)$request->getString('product_type');
        $targetId = $request->getInt('target_id');
        if ($userId <= 0 || $targetId <= 0 || !in_array($productType, [Repo::PRODUCT_POST, Repo::PRODUCT_COLUMN], true)) {
            return Response::error('参数错误', 400);
        }
        $days = max(0, $request->getInt('days', 0));
        $postType = trim((string)$request->getString('post_type', 'normal')) ?: 'normal';
        Repo::grantEntitlement($userId, $productType, $targetId, $postType, $days);
        Cache::bumpNsVersion('contentpay');
        return Response::success(null, '赠送成功');
    }

    /** V112：内容收益策略读取（抽成/可退期/结算留存） */
    public function settings(Request $request): Response
    {
        $this->requireAdmin($request);
        $cfg = Settlement::config();
        return Response::success([
            'commission_rate' => $cfg['commission_rate'],
            'refund_window_days' => $cfg['refund_window_days'],
            'reserve_rate' => $cfg['reserve_rate'],
            'refund' => Refund::config(),
            'notice' => '抽成与留存比例、可退期、退款规则均为平台策略，由部署者按自身业务与合规要求设置；源码只提供能力与默认值。',
        ]);
    }

    /** V112：内容收益策略保存（白名单 + 上下限 + 审计留痕） */
    public function saveSettings(Request $request): Response
    {
        $admin = $this->requireAdmin($request);
        $check = Settlement::normalizeConfig(
            $request->get('commission_rate'),
            $request->get('refund_window_days'),
            $request->get('reserve_rate')
        );
        if (!$check['ok']) {
            return Response::error($check['error'], 400);
        }
        $cfg = $check['config'];
        $refundCheck = Refund::normalizeConfig(
            $request->has('allow_no_reason_refund') ? $request->get('allow_no_reason_refund') : null,
            $request->has('refund_notice_required') ? $request->get('refund_notice_required') : null,
            $request->has('refund_fee_rate') ? $request->get('refund_fee_rate') : null,
            $request->has('refund_fee_bearer') ? $request->get('refund_fee_bearer') : null
        );
        if (!$refundCheck['ok']) {
            return Response::error($refundCheck['error'], 400);
        }
        $refundCfg = $refundCheck['config'];
        $now = \Hublog\Core\Helper::now();
        $before = Settlement::config();
        $rows = [
            'contentpay_commission_rate' => (string)$cfg['commission_rate'],
            'contentpay_refund_window_days' => (string)$cfg['refund_window_days'],
            'contentpay_settle_reserve_rate' => (string)$cfg['reserve_rate'],
            'contentpay_allow_no_reason_refund' => $refundCfg['allow_no_reason'] ? '1' : '0',
            'contentpay_refund_notice_required' => $refundCfg['notice_required'] ? '1' : '0',
            'contentpay_refund_fee_rate' => (string)$refundCfg['fee_rate'],
            'contentpay_refund_fee_bearer' => $refundCfg['fee_bearer'],
        ];
        foreach ($rows as $key => $value) {
            SettingsRepository::upsert($key, $value, $now);
        }
        Cache::delete('site_settings');
        Cache::bumpNsVersion('contentpay');

        $changed = [];
        foreach (['commission_rate', 'refund_window_days', 'reserve_rate'] as $k) {
            if ((float)$before[$k] !== (float)$cfg[$k]) {
                $changed[$k] = $before[$k] . ' → ' . $cfg[$k];
            }
        }
        if ($changed !== []) {
            try {
                \Hublog\Core\Database::insert('admin_audit_logs', [
                    'admin_id' => (int)($admin['id'] ?? 0),
                    'action' => 'admin.contentpay.settings',
                    'target_type' => 'settings',
                    'target_id' => 'contentpay_settlement',
                    'detail' => json_encode($changed, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    'ip' => mb_substr($request->getIp(), 0, 45),
                    'created_at' => $now,
                ]);
            } catch (\Throwable $e) {
                \Hublog\Core\Logger::error('[Hublog contentpay settings audit] ' . $e->getMessage());
            }
        }
        return Response::success($cfg, '收益规则已保存');
    }

    /** V113：后台退款审核列表 */
    public function refunds(Request $request): Response
    {
        $this->requireAdmin($request);
        return Response::success(Refund::adminList(
            trim((string)$request->getString('status')),
            max(1, $request->getInt('page', 1)),
            min(100, max(1, $request->getInt('limit', 20)))
        ));
    }

    /** V113：审核读者退款申请（approve 立即执行退款 / reject 驳回留痕） */
    public function refundAudit(Request $request): Response
    {
        $admin = $this->requireAdmin($request);
        $result = Refund::audit(
            $request->getInt('id'),
            trim((string)$request->getString('action')),
            (int)($admin['id'] ?? 0),
            (string)$request->getString('reason')
        );
        if (!$result['ok']) {
            return Response::error($result['error'], 400);
        }
        Cache::bumpNsVersion('contentpay');
        return Response::success($result, '已处理');
    }

    /** V115：直接支付策略（开关 / 超时 / IAP），与充值凭证共用后台支付配置 */
    private const DIRECT_KEYS = [
        'contentpay_direct_enabled', 'contentpay_iap_enabled',
        'contentpay_order_timeout_min', 'contentpay_iap_shared_secret', 'contentpay_iap_sandbox',
    ];

    public function directSettings(Request $request): Response
    {
        $this->requireAdmin($request);
        if ($request->getMethod() === 'GET') {
            $cfg = Direct::config();
            $out = [];
            foreach (self::DIRECT_KEYS as $key) {
                $out[$key] = $cfg[$key] ?? '';
            }
            return Response::success($out);
        }

        $data = $request->all();
        $now = \Hublog\Core\Helper::now();
        foreach (self::DIRECT_KEYS as $key) {
            if (!array_key_exists($key, $data)) continue;
            $val = trim((string)$data[$key]);
            if ($key === 'contentpay_order_timeout_min') {
                $val = (string)max(1, min(1440, (int)$val));
            } elseif ($key === 'contentpay_iap_shared_secret') {
                $val = mb_substr($val, 0, 500);
            } else {
                $val = $val === '1' ? '1' : '0';
            }
            SettingsRepository::upsert($key, $val, $now);
        }
        Cache::delete('site_settings');
        $this->afterSettingsAudit($request, '内容付费直接支付策略');
        return Response::success(null, '直接支付配置已保存');
    }

    /** V115：渠道回调流水对账（按订单号） */
    public function notices(Request $request): Response
    {
        $this->requireAdmin($request);
        $orderNo = trim((string)$request->getString('order_no'));
        $limit = min(100, max(1, $request->getInt('limit', 20)));
        if ($orderNo === '') {
            return Response::error('订单号必填', 400);
        }
        $list = \Hublog\Core\Database::fetchAll(
            "SELECT channel, trade_no, amount_fen, result, payload_hash, created_at
             FROM content_pay_notices WHERE order_no = ? ORDER BY id DESC LIMIT {$limit}",
            [$orderNo]
        );
        return Response::success(['list' => $list]);
    }

    private function afterSettingsAudit(Request $request, string $what): void
    {
        try {
            $admin = $this->requireAdmin($request);
            \Hublog\Core\Database::insert('admin_audit_logs', [
                'admin_id' => (int)($admin['id'] ?? 0),
                'action' => 'admin.contentpay.direct_settings',
                'target_type' => 'settings',
                'target_id' => $what,
                'detail' => $what,
                'ip' => mb_substr($request->getIp(), 0, 45),
                'created_at' => \Hublog\Core\Helper::now(),
            ]);
        } catch (\Throwable $e) {
            \Hublog\Core\Logger::error('[Hublog directPay audit] ' . $e->getMessage());
        }
    }

    /** V113：站长人工有理由退款（不受可退期限制） */
    public function refundManual(Request $request): Response
    {
        $admin = $this->requireAdmin($request);
        $result = Refund::manual(
            (int)($admin['id'] ?? 0),
            trim((string)$request->getString('order_no')),
            (string)$request->getString('reason')
        );
        if (!$result['ok']) {
            return Response::error($result['error'], 400);
        }
        Cache::bumpNsVersion('contentpay');
        return Response::success($result, '退款成功，已退回读者余额');
    }

    // ==================== V116 作者提现审核 ====================

    /** 提现审核列表（按状态/关键词筛选） */
    public function withdrawList(Request $request): Response
    {
        $this->requireAdmin($request);
        return Response::success(Withdraw::adminList(
            trim((string)$request->getString('status')),
            trim((string)$request->getString('keyword')),
            max(1, $request->getInt('page', 1)),
            min(100, max(1, $request->getInt('limit', 20)))
        ));
    }

    /**
     * 提现审核动作：approve（通过→待打款）/ mark-paid（登记已打款）/ reject（驳回）/ fail（失败）。
     * 打款动作只登记「已线下打款」这一事实并扣冻结余额，真实出款由站长在通道侧完成（责任边界：部署者）。
     */
    public function withdrawAudit(Request $request): Response
    {
        $admin = $this->requireAdmin($request);
        $adminId = (int)($admin['id'] ?? 0);
        $id = $request->getInt('id');
        $action = trim((string)$request->getString('action'));
        $reason = (string)$request->getString('reason');
        $result = null;
        switch ($action) {
            case 'approve':
                $result = Withdraw::approve($id, $adminId, $reason);
                break;
            case 'channel-pay':
                // 按提现单所选通道发起真实打款；失败只留痕不动冻结，由站长决定重试/驳回
                $result = Withdraw::payViaChannel($id, $adminId, [
                    'out_bill_no' => trim((string)$request->getString('out_bill_no')),
                    'tax_gross_cents' => $request->getInt('tax_gross_cents', 0),
                    'tax_withheld_cents' => $request->getInt('tax_withheld_cents', 0),
                    'tax_net_cents' => $request->getInt('tax_net_cents', 0),
                    'voucher_no' => trim((string)$request->getString('voucher_no')),
                    'tax_reported' => $request->getInt('tax_reported', 0),
                ]);
                break;
            case 'channel-sync':
                // 查单确认通道侧状态，成功才推进资金（避免「受理中」误判为到账）
                $result = Withdraw::syncChannelStatus($id, $adminId);
                break;
            case 'mark-paid':
                $tax = [
                    'tax_gross_cents' => $request->getInt('tax_gross_cents', 0),
                    'tax_withheld_cents' => $request->getInt('tax_withheld_cents', 0),
                    'tax_net_cents' => $request->getInt('tax_net_cents', 0),
                    'voucher_no' => trim((string)$request->getString('voucher_no')),
                    'tax_reported' => $request->getInt('tax_reported', 0),
                ];
                $result = Withdraw::markPaid($id, $adminId, trim((string)$request->getString('out_bill_no')), $tax);
                break;
            case 'reject':
                $result = Withdraw::release($id, $adminId, Withdraw::STATUS_REJECTED, $reason);
                break;
            case 'fail':
                $result = Withdraw::release($id, $adminId, Withdraw::STATUS_FAILED, $reason);
                break;
            default:
                return Response::error('未知审核动作', 400);
        }
        if (!$result['ok']) {
            return Response::error($result['error'], 400);
        }
        Cache::bumpNsVersion('contentpay');
        return Response::success($result, '已处理');
    }

    /** 提现策略（手续费率/最低额/单日限额/实名开关/通道/税务凭证），与充值凭证同页 */
    private const WITHDRAW_KEYS = [
        'contentpay_withdraw_fee_rate', 'contentpay_withdraw_min_cents',
        'contentpay_withdraw_daily_limit_cents', 'contentpay_withdraw_realname_required',
        'contentpay_withdraw_channel', 'contentpay_withdraw_tax_voucher_required',
        // V117 打款通道配置
        'contentpay_withdraw_wxpay_enabled', 'contentpay_withdraw_alipay_enabled',
        'contentpay_withdraw_wxpay_scene_id', 'contentpay_withdraw_alipay_identity_type',
    ];

    public function withdrawSettings(Request $request): Response
    {
        $this->requireAdmin($request);
        if ($request->getMethod() === 'GET') {
            $out = [];
            foreach (self::WITHDRAW_KEYS as $k) {
                $out[$k] = SettingsRepository::fetchValueByKey($k);
            }
            $out['channels'] = Channels::status();
            return Response::success($out);
        }
        $body = [
            'fee_rate' => $request->getString('contentpay_withdraw_fee_rate'),
            'min_yuan' => $request->getString('contentpay_withdraw_min_cents'),
            'daily_yuan' => $request->getString('contentpay_withdraw_daily_limit_cents'),
            'realname' => $request->getString('contentpay_withdraw_realname_required'),
            'channel' => $request->getString('contentpay_withdraw_channel'),
            'tax_voucher' => $request->getString('contentpay_withdraw_tax_voucher_required'),
        ];
        $norm = Withdraw::normalizeConfig(
            $body['fee_rate'], $body['min_yuan'], $body['daily_yuan'],
            in_array((string)$body['realname'], ['1', 'on', 'true'], true),
            $body['channel'],
            in_array((string)$body['tax_voucher'], ['1', 'on', 'true'], true)
        );
        if (!$norm['ok']) {
            return Response::error($norm['error'], 400);
        }
        // 通道开关与参数白名单归一化：身份类型只允许两种，场景ID 限长，开关只允许 0/1
        $on = static fn(string $k): string => in_array($request->getString($k), ['1', 'on', 'true'], true) ? '1' : '0';
        $identity = strtoupper(trim((string)$request->getString('contentpay_withdraw_alipay_identity_type')));
        $norm['config']['contentpay_withdraw_wxpay_enabled'] = $on('contentpay_withdraw_wxpay_enabled');
        $norm['config']['contentpay_withdraw_alipay_enabled'] = $on('contentpay_withdraw_alipay_enabled');
        $norm['config']['contentpay_withdraw_wxpay_scene_id'] = mb_substr(
            trim((string)$request->getString('contentpay_withdraw_wxpay_scene_id')), 0, 64
        );
        $norm['config']['contentpay_withdraw_alipay_identity_type'] =
            in_array($identity, ['ALIPAY_LOGON_ID', 'USER_ID'], true) ? $identity : 'ALIPAY_LOGON_ID';
        $now = date('Y-m-d H:i:s');
        foreach ($norm['config'] as $k => $v) {
            Database::getInstance()->prepare(
                "INSERT INTO settings (`key`,`value`,`created_at`,`updated_at`) VALUES (?,?,?,?)
                 ON CONFLICT(`key`) DO UPDATE SET `value` = excluded.`value`, `updated_at` = excluded.`updated_at`"
            )->execute([$k, $v, $now, $now]);
        }
        $this->afterSettingsAudit($request, '提现策略');
        return Response::success($norm['config'] + ['channels' => Channels::status()], '提现策略已保存');
    }

    // ==================== V118 全站财务导出中心（基线 5.6） ====================

    /**
     * GET /admin/content-pay/finance-export-meta — 导出类型清单与权限开关
     */
    public function financeExportMeta(Request $request): Response
    {
        $this->requireAdmin($request);
        return Response::success([
            'types' => Exporter::TYPES,
            'max_rows' => Exporter::MAX_ROWS,
            'allow_full' => (string)SettingsRepository::fetchValueByKey('finance_export_allow_full') === '1',
            'sensitive_default' => 'masked',
        ]);
    }

    /**
     * GET /admin/content-pay/finance-export — 流式导出 CSV / JSON（十类资金往来）
     * 完整敏感字段需后台显式开启 finance_export_allow_full 且传 sensitive=full。
     */
    public function financeExport(Request $request): Response
    {
        $admin = $this->requireAdmin($request);
        $norm = Exporter::normalize([
            'type' => $request->getString('type', 'recharge'),
            'start_date' => $request->getString('start_date', ''),
            'end_date' => $request->getString('end_date', ''),
            'user_id' => $request->getInt('user_id', 0),
            'phone' => $request->getString('phone', ''),
            'status' => $request->getString('status', ''),
            'channel' => $request->getString('channel', ''),
            'biz_type' => $request->getString('biz_type', ''),
            'sensitive' => $request->getString('sensitive', 'masked'),
            'format' => $request->getString('format', 'csv'),
        ]);
        if (!$norm['ok']) {
            return Response::error($norm['error'], 400);
        }
        $p = $norm['params'];
        $full = $p['sensitive'] === 'full';
        if ($full && (string)SettingsRepository::fetchValueByKey('finance_export_allow_full') !== '1') {
            return Response::error('本站未开启完整敏感字段导出权限，请联系站长', 403);
        }

        $filename = 'hublog_finance_' . $p['type'] . '_' . date('Y-m-d') . ($p['format'] === 'json' ? '.json' : '.csv');
        if ($p['format'] === 'json') {
            header('Content-Type: application/json; charset=utf-8');
        } else {
            header('Content-Type: text/csv; charset=utf-8');
        }
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Cache-Control: no-store, no-cache, must-revalidate');

        $n = $p['format'] === 'json'
            ? Exporter::streamJson($p['type'], $p, $full)
            : Exporter::streamCsv($p['type'], $p, $full);
        Exporter::audit((int)($admin['id'] ?? 0), $p['type'], $p, $n, $full, $request->getIp());
        exit;
    }
}
