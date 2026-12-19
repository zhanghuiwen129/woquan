<?php
/**
 * FinanceExporter — 全站财务导出统一入口（四期 / 基线 5.6）
 *
 * 设计边界：
 *   - 一张表 = 一类资金往来，九类基线 + 会员订购单（补充第十类）全部可导；
 *   - 流式输出：PDO 逐行 fetch + fputcsv，不整表进内存；UTF-8 BOM 兼容 Excel；
 *   - 金额统一「整数分 → 元」输出，元列保留两位小数，避免浮点漂移；
 *   - 敏感字段（手机号 / 实名 / 身份证 / 收款账户 / 收货信息）默认脱敏；
 *     仅当部署者显式开启 finance_export_allow_full 且管理员显式传 sensitive=full 时导完整，
 *     收款账户明文 pay_account 永不导出（仅服务端打款读取）；
 *   - CSV 公式注入中和沿用 AdminChatController::csvSafe 同一套规则；
 *   - 每次导出写 admin_audit_logs（谁 / 何时 / 哪类 / 条数 / 筛选条件 / 脱敏级别）。
 *
 * 责任边界：报表规范、完整、可对账是源码能力；拿报表申报、代扣代缴由部署者负责，
 * 源码不内置税率、不预设申报逻辑。
 */

namespace Hublog\Core;

use PDO;

final class FinanceExporter
{
    /** 导出类型白名单 => 中文名（后台下拉直接取用） */
    public const TYPES = [
        'recharge'       => '在线充值',
        'vip_orders'     => '会员订购单',
        'wallet'         => '钱包余额流水',
        'points'         => '积分流水',
        'content_orders' => '内容付费订单',
        'shop_orders'    => '商城订单',
        'refunds'        => '内容付费退款',
        'withdrawals'    => '提现打款',
        'author_summary' => '作者收入汇总',
        'adjustments'    => '后台人工调整',
    ];

    /** 单次最大导出行数，防误操作把整库拉进内存 */
    public const MAX_ROWS = 100000;

    /** 默认导出天数 */
    public const DEFAULT_DAYS = 30;

    // ============================================================
    // 参数规整
    // ============================================================

    /**
     * 规整导出参数。返回 ['ok'=>bool, 'error'=>string, 'params'=>array]
     */
    public static function normalize(array $in): array
    {
        $type = (string)($in['type'] ?? 'recharge');
        if (!isset(self::TYPES[$type])) {
            return self::bad('不支持的导出类型');
        }

        $today = date('Y-m-d');
        $start = trim((string)($in['start_date'] ?? ''));
        $end = trim((string)($in['end_date'] ?? ''));
        if ($start === '') {
            $start = date('Y-m-d', strtotime('-' . self::DEFAULT_DAYS . ' days'));
        }
        if ($end === '') {
            $end = $today;
        }
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $start) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $end)) {
            return self::bad('日期格式须为 YYYY-MM-DD');
        }
        if (strtotime($start) === false || strtotime($end) === false || $start > $end) {
            return self::bad('日期区间无效');
        }
        // 右开区间：end 当日全天包含在内
        $endExclusive = date('Y-m-d', strtotime($end . ' +1 day'));

        $limit = (int)($in['limit'] ?? self::MAX_ROWS);
        if ($limit <= 0) {
            $limit = self::MAX_ROWS;
        }
        $limit = min($limit, self::MAX_ROWS);

        $sensitive = (string)($in['sensitive'] ?? 'masked') === 'full' ? 'full' : 'masked';
        $format = (string)($in['format'] ?? 'csv') === 'json' ? 'json' : 'csv';

        return [
            'ok' => true,
            'error' => '',
            'params' => [
                'type' => $type,
                'start' => $start,
                'end' => $end,
                'end_exclusive' => $endExclusive,
                'user_id' => max(0, (int)($in['user_id'] ?? 0)),
                'phone' => trim((string)($in['phone'] ?? '')),
                'status' => trim((string)($in['status'] ?? '')),
                'channel' => trim((string)($in['channel'] ?? '')),
                'biz_type' => trim((string)($in['biz_type'] ?? '')),
                'limit' => $limit,
                'sensitive' => $sensitive,
                'format' => $format,
            ],
        ];
    }

    private static function bad(string $msg): array
    {
        return ['ok' => false, 'error' => $msg, 'params' => []];
    }

    // ============================================================
    // 列定义：key => 中文表头（首行为表头，顺序即导出顺序）
    // ============================================================

    public static function columns(string $type): array
    {
        $common = [
            'user_id' => '用户ID',
            'username' => '用户名',
            'phone' => '手机号',
        ];
        switch ($type) {
            case 'recharge':
                return $common + [
                    'order_no' => '本站充值单号', 'trade_no' => '渠道交易号',
                    'amount' => '充值金额(元)', 'method' => '充值方式',
                    'status' => '状态', 'paid_at' => '到账时间', 'created_at' => '下单时间',
                ];
            case 'vip_orders':
                return $common + [
                    'order_no' => '订购单号', 'level' => '会员等级', 'days' => '购买天数',
                    'amount' => '实付金额(元)', 'status' => '状态',
                    'started_at' => '生效时间', 'expire_at' => '到期时间', 'created_at' => '下单时间',
                ];
            case 'wallet':
                return $common + [
                    'log_id' => '流水号', 'amount' => '变动额(元)', 'type' => '变动类型',
                    'biz_type' => '业务类型', 'biz_id' => '业务ID',
                    'balance_after' => '变动后余额(元)', 'remark' => '备注',
                    'biz_key' => '幂等键', 'created_at' => '时间',
                ];
            case 'points':
                return $common + [
                    'log_id' => '流水号', 'points' => '变动积分', 'type' => '变动类型',
                    'biz_type' => '业务类型', 'biz_id' => '业务ID',
                    'balance_after' => '变动后积分', 'remark' => '备注', 'created_at' => '时间',
                ];
            case 'content_orders':
                return $common + [
                    'order_no' => '订单号', 'product_type' => '商品类型', 'target_id' => '目标ID',
                    'amount' => '标价(元)', 'points_used' => '积分抵扣', 'discount' => '优惠(元)',
                    'pay_amount' => '实付(元)', 'status' => '状态', 'channel' => '支付渠道',
                    'trade_no' => '渠道单号', 'paid_at' => '支付时间', 'created_at' => '下单时间',
                ];
            case 'shop_orders':
                return $common + [
                    'order_no' => '订单号', 'product_id' => '商品ID', 'qty' => '数量',
                    'pay_currency' => '支付币种', 'amount' => '金额(元)', 'points' => '积分',
                    'status' => '状态', 'ship_status' => '发货状态',
                    'receiver_name' => '收货人', 'receiver_phone' => '收货电话',
                    'receiver_address' => '收货地址', 'created_at' => '下单时间', 'paid_at' => '支付时间',
                ];
            case 'refunds':
                return $common + [
                    'refund_no' => '退款单号', 'order_no' => '原内容订单号', 'author_id' => '作者ID',
                    'type' => '退款类型', 'reason' => '退款原因',
                    'amount' => '退款额(元)', 'fee' => '手续费(元)', 'fee_bearer' => '手续费承担',
                    'status' => '状态', 'audit_reason' => '审核意见', 'audited_by' => '审核人ID',
                    'audited_at' => '审核时间', 'refunded_at' => '退款到账时间', 'created_at' => '申请时间',
                ];
            case 'withdrawals':
                return $common + [
                    'request_no' => '提现单号', 'status' => '状态',
                    'amount' => '申请额(元)', 'fee' => '手续费(元)', 'actual' => '预计到账(元)',
                    'pay_channel' => '打款通道', 'out_bill_no' => '渠道打款单号',
                    'channel_status' => '通道状态',
                    'realname' => '作者实名', 'pay_account' => '收款账户',
                    'tax_gross' => '税前金额(元)', 'tax_withheld' => '代扣税(元)',
                    'tax_net' => '税后金额(元)', 'voucher_no' => '完税凭证号',
                    'tax_reported' => '是否已申报', 'audit_by' => '审核人ID',
                    'audit_at' => '审核时间', 'paid_at' => '打款时间', 'created_at' => '申请时间',
                ];
            case 'author_summary':
                return [
                    'user_id' => '作者ID', 'username' => '用户名', 'nickname' => '昵称',
                    'period' => '统计周期',
                    'gross' => '内容收入(元)', 'commission' => '平台抽成(元)',
                    'income' => '作者应得(元)', 'refund' => '退款冲减(元)',
                    'settled' => '已结算(元)', 'pending' => '待结算(元)',
                    'withdrawn' => '已提现(元)', 'withhold' => '代扣税(元)',
                    'available' => '可提现(元)', 'voucher_no' => '完税凭证号',
                ];
            case 'adjustments':
                return $common + [
                    'source' => '调整来源', 'log_id' => '流水号', 'biz_type' => '业务类型',
                    'biz_id' => '业务ID', 'amount' => '调整金额(元)', 'points' => '调整积分',
                    'reason' => '调整原因', 'operator_id' => '操作人ID', 'created_at' => '时间',
                ];
            default:
                return [];
        }
    }

    // ============================================================
    // 查询构造：所有筛选参数均绑定，type 走白名单固定 SQL
    // ============================================================

    /**
     * @return array{0:string,1:array} [SQL, 绑定参数]
     */
    private static function queryFor(string $type, array $p): array
    {
        $params = [
            ':start' => $p['start'],
            ':end' => $p['end_exclusive'],
        ];
        // 通用筛选绑定：各类型的分支只往 where 里加条件，绑定值在这里统一补
        if ($p['user_id'] > 0) $params[':uid'] = $p['user_id'];
        if ($p['phone'] !== '') $params[':phone'] = $p['phone'];

        switch ($type) {
            case 'recharge':
                $w = ['t.created_at >= :start', 't.created_at < :end'];
                if ($p['user_id'] > 0) $w[] = 't.user_id = :uid';
                if ($p['phone'] !== '') $w[] = 'u.phone = :phone';
                if ($p['status'] !== '') { $w[] = 't.status = :st'; $params[':st'] = $p['status']; }
                if ($p['channel'] !== '') { $w[] = 't.method = :ch'; $params[':ch'] = $p['channel']; }
                $sql = 'SELECT t.order_no, t.trade_no, t.amount, t.method, t.status, t.paid_at, t.created_at, t.user_id, u.username, u.phone FROM recharge_orders t LEFT JOIN users u ON u.id = t.user_id WHERE ' . implode(' AND ', $w) . ' ORDER BY t.id ASC LIMIT ' . (int)$p['limit'];
                return [$sql, $params];

            case 'vip_orders':
                $w = ['t.created_at >= :start', 't.created_at < :end'];
                if ($p['user_id'] > 0) $w[] = 't.user_id = :uid';
                if ($p['phone'] !== '') $w[] = 'u.phone = :phone';
                if ($p['status'] !== '') { $w[] = 't.status = :st'; $params[':st'] = $p['status']; }
                $sql = 'SELECT t.order_no, t.level, t.days, t.amount, t.status, t.started_at, t.expire_at, t.created_at, t.user_id, u.username, u.phone FROM vip_subscriptions t LEFT JOIN users u ON u.id = t.user_id WHERE ' . implode(' AND ', $w) . ' ORDER BY t.id ASC LIMIT ' . (int)$p['limit'];
                return [$sql, $params];

            case 'wallet':
                $w = ['t.created_at >= :start', 't.created_at < :end'];
                if ($p['user_id'] > 0) $w[] = 't.user_id = :uid';
                if ($p['phone'] !== '') $w[] = 'u.phone = :phone';
                if ($p['status'] !== '') { $w[] = 't.type = :st'; $params[':st'] = $p['status']; }
                if ($p['biz_type'] !== '') { $w[] = 't.biz_type = :bt'; $params[':bt'] = $p['biz_type']; }
                $sql = 'SELECT t.id AS log_id, t.amount, t.type, t.biz_type, t.biz_id, t.balance_after, t.remark, t.biz_key, t.created_at, t.user_id, u.username, u.phone FROM wallet_logs t LEFT JOIN users u ON u.id = t.user_id WHERE ' . implode(' AND ', $w) . ' ORDER BY t.id ASC LIMIT ' . (int)$p['limit'];
                return [$sql, $params];

            case 'points':
                $w = ['t.created_at >= :start', 't.created_at < :end'];
                if ($p['user_id'] > 0) $w[] = 't.user_id = :uid';
                if ($p['phone'] !== '') $w[] = 'u.phone = :phone';
                if ($p['status'] !== '') { $w[] = 't.type = :st'; $params[':st'] = $p['status']; }
                if ($p['biz_type'] !== '') { $w[] = 't.biz_type = :bt'; $params[':bt'] = $p['biz_type']; }
                $sql = 'SELECT t.id AS log_id, t.points, t.type, t.biz_type, t.biz_id, t.balance_after, t.remark, t.created_at, t.user_id, u.username, u.phone FROM points_logs t LEFT JOIN users u ON u.id = t.user_id WHERE ' . implode(' AND ', $w) . ' ORDER BY t.id ASC LIMIT ' . (int)$p['limit'];
                return [$sql, $params];

            case 'content_orders':
                $w = ['t.created_at >= :start', 't.created_at < :end'];
                if ($p['user_id'] > 0) $w[] = 't.user_id = :uid';
                if ($p['phone'] !== '') $w[] = 'u.phone = :phone';
                if ($p['status'] !== '') { $w[] = 't.status = :st'; $params[':st'] = $p['status']; }
                if ($p['channel'] !== '') { $w[] = 't.channel = :ch'; $params[':ch'] = $p['channel']; }
                $sql = 'SELECT t.order_no, t.product_type, t.target_id, t.amount, t.points_used, t.discount, t.pay_amount, t.status, t.channel, t.trade_no, t.paid_at, t.created_at, t.user_id, u.username, u.phone FROM content_orders t LEFT JOIN users u ON u.id = t.user_id WHERE ' . implode(' AND ', $w) . ' ORDER BY t.id ASC LIMIT ' . (int)$p['limit'];
                return [$sql, $params];

            case 'shop_orders':
                $w = ['t.created_at >= :start', 't.created_at < :end'];
                if ($p['user_id'] > 0) $w[] = 't.user_id = :uid';
                if ($p['phone'] !== '') $w[] = 'u.phone = :phone';
                if ($p['status'] !== '') { $w[] = 't.status = :st'; $params[':st'] = $p['status']; }
                if ($p['channel'] !== '') { $w[] = 't.pay_currency = :ch'; $params[':ch'] = $p['channel']; }
                $sql = 'SELECT t.order_no, t.product_id, t.qty, t.pay_currency, t.amount, t.points, t.status, t.ship_status, t.receiver_name, t.receiver_phone, t.receiver_address, t.created_at, t.paid_at, t.user_id, u.username, u.phone FROM shop_orders t LEFT JOIN users u ON u.id = t.user_id WHERE ' . implode(' AND ', $w) . ' ORDER BY t.id ASC LIMIT ' . (int)$p['limit'];
                return [$sql, $params];

            case 'refunds':
                $w = ['t.created_at >= :start', 't.created_at < :end'];
                if ($p['user_id'] > 0) $w[] = 't.user_id = :uid';
                if ($p['phone'] !== '') $w[] = 'u.phone = :phone';
                if ($p['status'] !== '') { $w[] = 't.status = :st'; $params[':st'] = $p['status']; }
                $sql = 'SELECT t.refund_no, t.order_no, t.author_id, t.type, t.reason, t.amount_cents, t.fee_cents, t.fee_bearer, t.status, t.audit_reason, t.audited_by, t.audited_at, t.refunded_at, t.created_at, t.user_id, u.username, u.phone FROM refunds t LEFT JOIN users u ON u.id = t.user_id WHERE ' . implode(' AND ', $w) . ' ORDER BY t.id ASC LIMIT ' . (int)$p['limit'];
                return [$sql, $params];

            case 'withdrawals':
                $w = ['t.created_at >= :start', 't.created_at < :end'];
                if ($p['user_id'] > 0) $w[] = 't.user_id = :uid';
                if ($p['phone'] !== '') $w[] = 'u.phone = :phone';
                if ($p['status'] !== '') { $w[] = 't.status = :st'; $params[':st'] = $p['status']; }
                if ($p['channel'] !== '') { $w[] = 't.pay_channel = :ch'; $params[':ch'] = $p['channel']; }
                $sql = 'SELECT t.request_no, t.amount_cents, t.fee_cents, t.actual_cents, t.status, t.pay_channel, t.out_bill_no, t.channel_status, t.pay_account_snapshot, t.realname_snapshot, t.tax_gross_cents, t.tax_withheld_cents, t.tax_net_cents, t.voucher_no, t.tax_reported, t.audit_by, t.audit_at, t.paid_at, t.created_at, t.user_id, u.username, u.phone FROM withdrawals t LEFT JOIN users u ON u.id = t.user_id WHERE ' . implode(' AND ', $w) . ' ORDER BY t.id ASC LIMIT ' . (int)$p['limit'];
                return [$sql, $params];

            case 'adjustments':
                $w = ['l.created_at >= :start', 'l.created_at < :end', "l.type = 'adjust'"];
                $params2 = $params;
                if ($p['user_id'] > 0) { $w[] = 'l.user_id = :uid'; }
                if ($p['phone'] !== '') { $w[] = 'u.phone = :phone'; }
                $select = "SELECT 'wallet' AS source, l.id AS log_id, l.biz_type, l.biz_id, l.amount AS amount, 0 AS points, l.remark AS reason, 0 AS operator_id, l.created_at, l.user_id, u.username, u.phone FROM wallet_logs l LEFT JOIN users u ON u.id = l.user_id WHERE " . implode(' AND ', $w)
                    . ' UNION ALL '
                    . "SELECT 'points' AS source, l.id AS log_id, l.biz_type, l.biz_id, 0 AS amount, l.points AS points, l.remark AS reason, 0 AS operator_id, l.created_at, l.user_id, u.username, u.phone FROM points_logs l LEFT JOIN users u ON u.id = l.user_id WHERE l.created_at >= :start AND l.created_at < :end AND l.type = 'adjust'"
                    . ($p['user_id'] > 0 ? ' AND l.user_id = :uid' : '')
                    . ($p['phone'] !== '' ? ' AND u.phone = :phone' : '')
                    . ' ORDER BY created_at ASC LIMIT ' . (int)$p['limit'];
                return [$select, $params2];

            case 'author_summary':
                $w = ['s.created_at >= :start', 's.created_at < :end'];
                $pp = $params;
                if ($p['user_id'] > 0) { $w[] = 's.user_id = :uid'; }
                if ($p['phone'] !== '') { $w[] = 'u.phone = :phone'; }
                $sql = 'SELECT s.user_id, u.username, u.nickname, '
                    . 'SUM(s.gross_cents) AS gross_cents, SUM(s.commission_cents) AS commission_cents, SUM(s.net_cents) AS net_cents, '
                    . 'SUM(CASE WHEN s.status = \'settled\' THEN s.net_cents ELSE 0 END) AS settled_cents, '
                    . 'SUM(CASE WHEN s.status != \'settled\' THEN s.net_cents ELSE 0 END) AS pending_cents, '
                    . 'SUM(s.owed_cents) AS owed_cents '
                    . 'FROM author_settlements s LEFT JOIN users u ON u.id = s.user_id WHERE ' . implode(' AND ', $w)
                    . ' GROUP BY s.user_id, u.username, u.nickname ORDER BY s.user_id ASC LIMIT ' . (int)$p['limit'];
                return [$sql, $pp];
        }
        return ['', []];
    }

    // ============================================================
    // 行产出（已格式化、已脱敏）
    // ============================================================

    /**
     * @return \Generator<int, array>
     */
    public static function rows(string $type, array $p, bool $full = false): \Generator
    {
        if (!isset(self::TYPES[$type])) {
            return;
        }
        [$sql, $bind] = self::queryFor($type, $p);
        if ($sql === '') {
            return;
        }
        $stmt = Database::getInstance()->prepare($sql);
        $stmt->execute($bind);
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            yield self::formatRow($type, $row, $p, $full);
        }
    }

    private static function formatRow(string $type, array $r, array $p, bool $full): array
    {
        $phone = self::maskPhone((string)($r['phone'] ?? ''), $full);
        $base = [
            'user_id' => (string)($r['user_id'] ?? ''),
            'username' => (string)($r['username'] ?? ''),
            'nickname' => (string)($r['nickname'] ?? ''),
            'phone' => $phone,
        ];
        switch ($type) {
            case 'recharge':
                return $base + [
                    'order_no' => (string)($r['order_no'] ?? ''), 'trade_no' => (string)($r['trade_no'] ?? ''),
                    'amount' => self::yuan($r['amount'] ?? 0), 'method' => (string)($r['method'] ?? ''),
                    'status' => (string)($r['status'] ?? ''), 'paid_at' => (string)($r['paid_at'] ?? ''),
                    'created_at' => (string)($r['created_at'] ?? ''),
                ];
            case 'vip_orders':
                return $base + [
                    'order_no' => (string)($r['order_no'] ?? ''), 'level' => (string)($r['level'] ?? ''),
                    'days' => (string)($r['days'] ?? ''), 'amount' => self::yuan($r['amount'] ?? 0),
                    'status' => (string)($r['status'] ?? ''), 'started_at' => (string)($r['started_at'] ?? ''),
                    'expire_at' => (string)($r['expire_at'] ?? ''), 'created_at' => (string)($r['created_at'] ?? ''),
                ];
            case 'wallet':
                return $base + [
                    'log_id' => (string)($r['log_id'] ?? ''), 'amount' => self::yuan($r['amount'] ?? 0),
                    'type' => (string)($r['type'] ?? ''), 'biz_type' => (string)($r['biz_type'] ?? ''),
                    'biz_id' => (string)($r['biz_id'] ?? ''), 'balance_after' => self::yuan($r['balance_after'] ?? 0),
                    'remark' => (string)($r['remark'] ?? ''), 'biz_key' => (string)($r['biz_key'] ?? ''),
                    'created_at' => (string)($r['created_at'] ?? ''),
                ];
            case 'points':
                return $base + [
                    'log_id' => (string)($r['log_id'] ?? ''), 'points' => (string)(int)($r['points'] ?? 0),
                    'type' => (string)($r['type'] ?? ''), 'biz_type' => (string)($r['biz_type'] ?? ''),
                    'biz_id' => (string)($r['biz_id'] ?? ''), 'balance_after' => (string)(int)($r['balance_after'] ?? 0),
                    'remark' => (string)($r['remark'] ?? ''), 'created_at' => (string)($r['created_at'] ?? ''),
                ];
            case 'content_orders':
                return $base + [
                    'order_no' => (string)($r['order_no'] ?? ''), 'product_type' => (string)($r['product_type'] ?? ''),
                    'target_id' => (string)($r['target_id'] ?? ''), 'amount' => self::yuan($r['amount'] ?? 0),
                    'points_used' => (string)(int)($r['points_used'] ?? 0), 'discount' => self::yuan($r['discount'] ?? 0),
                    'pay_amount' => self::yuan($r['pay_amount'] ?? 0), 'status' => (string)($r['status'] ?? ''),
                    'channel' => (string)($r['channel'] ?? ''), 'trade_no' => (string)($r['trade_no'] ?? ''),
                    'paid_at' => (string)($r['paid_at'] ?? ''), 'created_at' => (string)($r['created_at'] ?? ''),
                ];
            case 'shop_orders':
                return $base + [
                    'order_no' => (string)($r['order_no'] ?? ''), 'product_id' => (string)($r['product_id'] ?? ''),
                    'qty' => (string)($r['qty'] ?? ''), 'pay_currency' => (string)($r['pay_currency'] ?? ''),
                    'amount' => self::yuan($r['amount'] ?? 0), 'points' => (string)(int)($r['points'] ?? 0),
                    'status' => (string)($r['status'] ?? ''), 'ship_status' => (string)($r['ship_status'] ?? ''),
                    'receiver_name' => self::maskName((string)($r['receiver_name'] ?? ''), $full),
                    'receiver_phone' => self::maskPhone((string)($r['receiver_phone'] ?? ''), $full),
                    'receiver_address' => self::maskAddress((string)($r['receiver_address'] ?? ''), $full),
                    'created_at' => (string)($r['created_at'] ?? ''), 'paid_at' => (string)($r['paid_at'] ?? ''),
                ];
            case 'refunds':
                return $base + [
                    'refund_no' => (string)($r['refund_no'] ?? ''), 'order_no' => (string)($r['order_no'] ?? ''),
                    'author_id' => (string)($r['author_id'] ?? ''), 'type' => (string)($r['type'] ?? ''),
                    'reason' => (string)($r['reason'] ?? ''), 'amount' => self::cents($r['amount_cents'] ?? 0),
                    'fee' => self::cents($r['fee_cents'] ?? 0), 'fee_bearer' => (string)($r['fee_bearer'] ?? ''),
                    'status' => (string)($r['status'] ?? ''), 'audit_reason' => (string)($r['audit_reason'] ?? ''),
                    'audited_by' => (string)($r['audited_by'] ?? ''), 'audited_at' => (string)($r['audited_at'] ?? ''),
                    'refunded_at' => (string)($r['refunded_at'] ?? ''), 'created_at' => (string)($r['created_at'] ?? ''),
                ];
            case 'withdrawals':
                return $base + [
                    'request_no' => (string)($r['request_no'] ?? ''), 'status' => (string)($r['status'] ?? ''),
                    'amount' => self::cents($r['amount_cents'] ?? 0), 'fee' => self::cents($r['fee_cents'] ?? 0),
                    'actual' => self::cents($r['actual_cents'] ?? 0), 'pay_channel' => (string)($r['pay_channel'] ?? ''),
                    'out_bill_no' => (string)($r['out_bill_no'] ?? ''), 'channel_status' => (string)($r['channel_status'] ?? ''),
                    'realname' => self::snapshotText((string)($r['realname_snapshot'] ?? ''), $full),
                    'pay_account' => self::snapshotText((string)($r['pay_account_snapshot'] ?? ''), false),
                    'tax_gross' => self::cents($r['tax_gross_cents'] ?? 0),
                    'tax_withheld' => self::cents($r['tax_withheld_cents'] ?? 0),
                    'tax_net' => self::cents($r['tax_net_cents'] ?? 0),
                    'voucher_no' => (string)($r['voucher_no'] ?? ''),
                    'tax_reported' => ((int)($r['tax_reported'] ?? 0)) === 1 ? '是' : '否',
                    'audit_by' => (string)($r['audit_by'] ?? ''), 'audit_at' => (string)($r['audit_at'] ?? ''),
                    'paid_at' => (string)($r['paid_at'] ?? ''), 'created_at' => (string)($r['created_at'] ?? ''),
                ];
            case 'author_summary':
                $gross = (int)($r['gross_cents'] ?? 0);
                $commission = (int)($r['commission_cents'] ?? 0);
                $net = (int)($r['net_cents'] ?? 0);
                $settled = (int)($r['settled_cents'] ?? 0);
                $pending = (int)($r['pending_cents'] ?? 0);
                $owed = (int)($r['owed_cents'] ?? 0);
                $withdrawn = self::authorWithdrawn((int)($r['user_id'] ?? 0), $p);
                $withhold = self::authorWithheld((int)($r['user_id'] ?? 0), $p);
                $voucher = self::authorVoucher((int)($r['user_id'] ?? 0), $p);
                return $base + [
                    'period' => $p['start'] . ' ~ ' . $p['end'],
                    'gross' => self::cents($gross), 'commission' => self::cents($commission),
                    'income' => self::cents($net), 'refund' => self::cents($owed),
                    'settled' => self::cents($settled), 'pending' => self::cents($pending),
                    'withdrawn' => self::cents($withdrawn), 'withhold' => self::cents($withhold),
                    'available' => self::cents(max(0, $net - $settled - $owed - $withdrawn)),
                    'voucher_no' => $voucher,
                ];
            case 'adjustments':
                return $base + [
                    'source' => (string)($r['source'] ?? ''), 'log_id' => (string)($r['log_id'] ?? ''),
                    'biz_type' => (string)($r['biz_type'] ?? ''), 'biz_id' => (string)($r['biz_id'] ?? ''),
                    'amount' => self::yuan($r['amount'] ?? 0), 'points' => (string)(int)($r['points'] ?? 0),
                    'reason' => (string)($r['reason'] ?? ''), 'operator_id' => (string)($r['operator_id'] ?? ''),
                    'created_at' => (string)($r['created_at'] ?? ''),
                ];
        }
        return $base;
    }

    /** 作者周期已提现额（分）：按打款/审核中/申请中的提现单汇总 */
    private static function authorWithdrawn(int $userId, array $p): int
    {
        $v = Database::fetchColumn(
            'SELECT COALESCE(SUM(amount_cents),0) FROM withdrawals WHERE user_id = ? AND created_at >= ? AND created_at < ?',
            [$userId, $p['start'], $p['end_exclusive']]
        );
        return (int)$v;
    }

    /** 作者周期代扣税（分） */
    private static function authorWithheld(int $userId, array $p): int
    {
        $v = Database::fetchColumn(
            'SELECT COALESCE(SUM(tax_withheld_cents),0) FROM withdrawals WHERE user_id = ? AND created_at >= ? AND created_at < ?',
            [$userId, $p['start'], $p['end_exclusive']]
        );
        return (int)$v;
    }

    /** 作者完税凭证号（周期内有号取首个） */
    private static function authorVoucher(int $userId, array $p): string
    {
        $v = Database::fetchColumn(
            'SELECT voucher_no FROM withdrawals WHERE user_id = ? AND created_at >= ? AND created_at < ? AND voucher_no != \'\' ORDER BY id ASC LIMIT 1',
            [$userId, $p['start'], $p['end_exclusive']]
        );
        return $v === false ? '' : (string)$v;
    }

    // ============================================================
    // 脱敏 / 格式化工具
    // ============================================================

    private static function yuan($v): string
    {
        return number_format((float)$v, 2, '.', '');
    }

    private static function cents($v): string
    {
        return number_format(((int)$v) / 100, 2, '.', '');
    }

    public static function maskPhone(string $s, bool $full): string
    {
        if ($s === '' || $full) return $s;
        if (strlen($s) <= 7) return str_repeat('*', strlen($s));
        return substr($s, 0, 3) . '****' . substr($s, -4);
    }

    public static function maskName(string $s, bool $full): string
    {
        if ($s === '' || $full) return $s;
        $first = mb_substr($s, 0, 1, 'UTF-8');
        return $first . str_repeat('*', max(1, mb_strlen($s, 'UTF-8') - 1));
    }

    public static function maskAddress(string $s, bool $full): string
    {
        if ($s === '' || $full) return $s;
        if (mb_strlen($s, 'UTF-8') <= 6) return mb_substr($s, 0, 2, 'UTF-8') . '****';
        return mb_substr($s, 0, 6, 'UTF-8') . '****';
    }

    /** 把提现单上的 JSON 快照转为可读文本；实名按权限脱敏，收款账户恒用申请时脱敏快照 */
    private static function snapshotText(string $json, bool $full): string
    {
        if ($json === '') return '';
        $arr = json_decode($json, true);
        if (!is_array($arr)) return self::maskText($json, $full);
        $parts = [];
        foreach (['name' => '姓名', 'id_no' => '证件号', 'account_masked' => '账户', 'bank' => '银行', 'holder' => '户名', 'channel' => '通道'] as $k => $label) {
            if (!isset($arr[$k]) || $arr[$k] === '') continue;
            $v = (string)$arr[$k];
            if (!$full) {
                $v = $k === 'id_no' ? self::maskIdNo($v) : ($k === 'name' || $k === 'holder' ? self::maskName($v, false) : $v);
            }
            $parts[] = $label . ':' . $v;
        }
        return implode(' | ', $parts);
    }

    private static function maskIdNo(string $s): string
    {
        if (strlen($s) <= 8) return str_repeat('*', strlen($s));
        return substr($s, 0, 4) . '**********' . substr($s, -4);
    }

    private static function maskText(string $s, bool $full): string
    {
        return $full ? $s : mb_substr($s, 0, 2, 'UTF-8') . '****';
    }

    /** CSV 公式注入中和（与 AdminChatController::csvSafe 同规则） */
    public static function csvSafe($value): string
    {
        $s = (string)$value;
        if ($s !== '' && in_array($s[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            $s = "'" . $s;
        }
        return $s;
    }

    // ============================================================
    // 流式输出
    // ============================================================

    /**
     * 流式写 CSV。$out 为可写流（默认 php://output），便于测试。
     * @return int 写出的数据行数
     */
    public static function streamCsv(string $type, array $p, bool $full = false, $out = null): int
    {
        $own = false;
        if ($out === null) {
            $out = fopen('php://output', 'w');
            $own = true;
        }
        fwrite($out, chr(0xEF) . chr(0xBB) . chr(0xBF)); // UTF-8 BOM
        $cols = self::columns($type);
        fputcsv($out, array_values($cols));
        $n = 0;
        foreach (self::rows($type, $p, $full) as $row) {
            $line = [];
            foreach ($cols as $key => $_) {
                $line[] = self::csvSafe($row[$key] ?? '');
            }
            fputcsv($out, $line);
            $n++;
        }
        if ($own) fclose($out);
        return $n;
    }

    /** JSON 输出同样走生成器，不整表进内存 */
    public static function streamJson(string $type, array $p, bool $full = false, $out = null): int
    {
        $own = false;
        if ($out === null) {
            $out = fopen('php://output', 'w');
            $own = true;
        }
        fwrite($out, '[');
        $n = 0;
        foreach (self::rows($type, $p, $full) as $row) {
            fwrite($out, ($n > 0 ? ',' : '') . json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            $n++;
        }
        fwrite($out, ']');
        if ($own) fclose($out);
        return $n;
    }

    // ============================================================
    // 审计
    // ============================================================

    public static function audit(int $adminId, string $type, array $p, int $rows, bool $full, string $ip = ''): void
    {
        try {
            Database::insert('admin_audit_logs', [
                'admin_id' => $adminId,
                'action' => 'finance.export',
                'target_type' => 'finance',
                'target_id' => mb_substr($type, 0, 64),
                'detail' => (string)json_encode([
                    'type' => $type,
                    'format' => $p['format'] ?? 'csv',
                    'start' => $p['start'] ?? '',
                    'end' => $p['end'] ?? '',
                    'user_id' => $p['user_id'] ?? 0,
                    'phone' => $p['phone'] !== '' ? self::maskPhone($p['phone'], false) : '',
                    'status' => $p['status'] ?? '',
                    'channel' => $p['channel'] ?? '',
                    'sensitive' => $full ? 'full' : 'masked',
                    'rows' => $rows,
                ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'ip' => mb_substr($ip, 0, 45),
                'created_at' => date('Y-m-d H:i:s'),
            ]);
        } catch (\Throwable $e) {
            Logger::error('[Hublog finance export audit] ' . $e->getMessage());
        }
    }
}
