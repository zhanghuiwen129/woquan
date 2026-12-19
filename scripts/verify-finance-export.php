<?php
/**
 * 内容付费四期「全站财务导出中心」独立验证脚本（无需 PHPUnit / 真实 MySQL）
 *
 * 覆盖：十类导出类型白名单、参数规整、十类数据源实查与金额口径（分→元）、
 *       脱敏（手机号/实名/收款账户/收货信息）、CSV 公式注入中和、流式输出、审计留痕、
 *       完整敏感字段权限门槛，以及路由/授权/后台 UI 的静态接线断言。
 *
 * 用法：php scripts/verify-finance-export.php
 */
declare(strict_types=1);

require_once __DIR__ . '/../api/core/AutoLoader.php';
\Hublog\Core\AutoLoader::register();

use Hublog\Core\FinanceExporter as E;
use Hublog\Core\Database;

$pass = 0;
$fail = 0;

function ok(string $name, bool $cond, string $detail = ''): void
{
    global $pass, $fail;
    if ($cond) {
        $pass++;
        echo "  [PASS] {$name}\n";
    } else {
        $fail++;
        echo "  [FAIL] {$name}" . ($detail !== '' ? " — {$detail}" : '') . "\n";
    }
}

// ---------- SQLite 内存库（覆盖十类数据源所需表） ----------
$pdo = new PDO('sqlite::memory:', null, null, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$pdo->exec(<<<'SQL'
CREATE TABLE `users` (
  `id` INTEGER PRIMARY KEY AUTOINCREMENT, `username` TEXT, `nickname` TEXT, `phone` TEXT, `email` TEXT
);
CREATE TABLE `recharge_orders` (
  `id` INTEGER PRIMARY KEY AUTOINCREMENT, `order_no` TEXT, `user_id` INTEGER, `amount` REAL,
  `method` TEXT, `status` TEXT, `trade_no` TEXT, `paid_at` TEXT, `created_at` TEXT
);
CREATE TABLE `vip_subscriptions` (
  `id` INTEGER PRIMARY KEY AUTOINCREMENT, `order_no` TEXT, `user_id` INTEGER, `level` INTEGER,
  `days` INTEGER, `amount` REAL, `status` INTEGER, `started_at` TEXT, `expire_at` TEXT, `created_at` TEXT
);
CREATE TABLE `wallet_logs` (
  `id` INTEGER PRIMARY KEY AUTOINCREMENT, `user_id` INTEGER, `amount` REAL, `type` TEXT,
  `biz_type` TEXT, `biz_id` INTEGER DEFAULT 0, `balance_after` REAL DEFAULT 0, `remark` TEXT,
  `created_at` TEXT, `biz_key` TEXT
);
CREATE TABLE `points_logs` (
  `id` INTEGER PRIMARY KEY AUTOINCREMENT, `user_id` INTEGER, `points` INTEGER, `type` TEXT,
  `biz_type` TEXT, `biz_id` INTEGER DEFAULT 0, `balance_after` INTEGER DEFAULT 0, `remark` TEXT, `created_at` TEXT
);
CREATE TABLE `content_orders` (
  `id` INTEGER PRIMARY KEY AUTOINCREMENT, `order_no` TEXT, `user_id` INTEGER, `product_type` TEXT,
  `target_id` INTEGER, `amount` REAL, `points_used` INTEGER DEFAULT 0, `discount` REAL DEFAULT 0,
  `pay_amount` REAL, `status` TEXT, `channel` TEXT, `trade_no` TEXT, `paid_at` TEXT, `created_at` TEXT
);
CREATE TABLE `shop_orders` (
  `id` INTEGER PRIMARY KEY AUTOINCREMENT, `order_no` TEXT, `user_id` INTEGER, `product_id` INTEGER,
  `qty` INTEGER, `pay_currency` TEXT, `amount` REAL, `points` INTEGER, `status` TEXT, `ship_status` TEXT,
  `receiver_name` TEXT, `receiver_phone` TEXT, `receiver_address` TEXT, `created_at` TEXT, `paid_at` TEXT
);
CREATE TABLE `refunds` (
  `id` INTEGER PRIMARY KEY AUTOINCREMENT, `refund_no` TEXT, `order_no` TEXT, `user_id` INTEGER,
  `author_id` INTEGER, `type` TEXT, `reason` TEXT, `amount_cents` INTEGER, `fee_cents` INTEGER,
  `fee_bearer` TEXT, `status` TEXT, `audit_reason` TEXT, `audited_by` INTEGER, `audited_at` TEXT,
  `refunded_at` TEXT, `created_at` TEXT
);
CREATE TABLE `withdrawals` (
  `id` INTEGER PRIMARY KEY AUTOINCREMENT, `request_no` TEXT, `user_id` INTEGER,
  `amount_cents` INTEGER, `fee_cents` INTEGER, `actual_cents` INTEGER, `status` TEXT,
  `pay_channel` TEXT, `out_bill_no` TEXT, `channel_status` TEXT, `pay_account_snapshot` TEXT,
  `realname_snapshot` TEXT, `tax_gross_cents` INTEGER, `tax_withheld_cents` INTEGER,
  `tax_net_cents` INTEGER, `voucher_no` TEXT, `tax_reported` INTEGER, `audit_by` INTEGER,
  `audit_at` TEXT, `paid_at` TEXT, `created_at` TEXT
);
CREATE TABLE `author_settlements` (
  `id` INTEGER PRIMARY KEY AUTOINCREMENT, `user_id` INTEGER, `order_no` TEXT, `gross_cents` INTEGER,
  `commission_cents` INTEGER, `net_cents` INTEGER, `reserve_cents` INTEGER, `status` TEXT,
  `owed_cents` INTEGER DEFAULT 0, `created_at` TEXT
);
CREATE TABLE `admin_audit_logs` (
  `id` INTEGER PRIMARY KEY AUTOINCREMENT, `admin_id` INTEGER, `action` TEXT, `target_type` TEXT,
  `target_id` TEXT, `detail` TEXT, `ip` TEXT, `created_at` TEXT
);
CREATE TABLE `settings` (`id` INTEGER PRIMARY KEY AUTOINCREMENT, `key` TEXT, `value` TEXT);
CREATE UNIQUE INDEX `uk_setting` ON `settings` (`key`);
SQL);

// 固定测试数据：时间统一落在 2026-12-10（在默认近 30 天窗口内）
$pdo->exec("INSERT INTO users (id,username,nickname,phone) VALUES
  (7,'author7','作者七','13812345678'), (8,'buyer8','买家八','13900001111')");
$pdo->exec("INSERT INTO recharge_orders (order_no,user_id,amount,method,status,trade_no,paid_at,created_at) VALUES
  ('RC20261210001',7,100.00,'wxpay','paid','wx-trade-001','2026-12-10 10:00:00','2026-12-10 09:59:00')");
$pdo->exec("INSERT INTO vip_subscriptions (order_no,user_id,level,days,amount,status,created_at) VALUES
  ('VIP001',8,1,30,20.00,1,'2026-12-10 11:00:00')");
$pdo->exec("INSERT INTO wallet_logs (user_id,amount,type,biz_type,biz_id,balance_after,remark,biz_key,created_at) VALUES
  (7,99.50,'income','contentpay',101,199.50,'内容收入','income:101','2026-12-10 12:00:00'),
  (8,50.00,'adjust','admin',0,50.00,'=1+1 公式注入','adjust:8','2026-12-10 12:05:00')");
$pdo->exec("INSERT INTO points_logs (user_id,points,type,biz_type,biz_id,balance_after,remark,created_at) VALUES
  (8,-100,'adjust','admin',0,900,'后台扣减','2026-12-10 12:10:00')");
$pdo->exec("INSERT INTO content_orders (order_no,user_id,product_type,target_id,amount,points_used,discount,pay_amount,status,channel,trade_no,paid_at,created_at) VALUES
  ('CT20261210001',8,'post',101,99.00,0,0,99.00,'paid','balance','','2026-12-10 13:00:00','2026-12-10 12:55:00')");
$pdo->exec("INSERT INTO shop_orders (order_no,user_id,product_id,qty,pay_currency,amount,points,status,ship_status,receiver_name,receiver_phone,receiver_address,created_at,paid_at) VALUES
  ('SHOP001',8,5,1,'balance',30.00,0,'paid','shipped','张三','13900001111','北京市朝阳区某路1号','2026-12-10 14:00:00','2026-12-10 14:00:00')");
$pdo->exec("INSERT INTO refunds (refund_no,order_no,user_id,author_id,type,reason,amount_cents,fee_cents,fee_bearer,status,audit_reason,audited_by,created_at) VALUES
  ('RF001','CT20261210001',8,7,'no_reason','不想要了',9900,0,'reader','refunded','同意',1,'2026-12-10 15:00:00')");
$pdo->exec("INSERT INTO withdrawals (request_no,user_id,amount_cents,fee_cents,actual_cents,status,pay_channel,out_bill_no,channel_status,pay_account_snapshot,realname_snapshot,tax_gross_cents,tax_withheld_cents,tax_net_cents,voucher_no,tax_reported,audit_by,created_at) VALUES
  ('WD001',7,10000,0,10000,'paid','manual','bank-001','success','{\"account_masked\":\"****8888\",\"bank\":\"招行\"}','{\"name\":\"张三\",\"id_no\":\"110101199001011234\"}',10000,200,9800,'VOUCHER-001',1,1,'2026-12-10 16:00:00')");
$pdo->exec("INSERT INTO author_settlements (user_id,order_no,gross_cents,commission_cents,net_cents,reserve_cents,status,owed_cents,created_at) VALUES
  (7,'CT20261210001',9900,990,8910,0,'settled',0,'2026-12-10 12:00:00')");

$ref = new ReflectionProperty(Database::class, 'instance');
$ref->setAccessible(true);
$ref->setValue(null, $pdo);

// 通用参数：覆盖全部数据（时间窗口放宽到 2026-12-01 ~ 2026-12-31）
function P(string $type, array $extra = []): array
{
    $norm = E::normalize(array_merge([
        'type' => $type,
        'start_date' => '2026-12-01',
        'end_date' => '2026-12-31',
        'format' => 'csv',
        'sensitive' => 'masked',
    ], $extra));
    if (!$norm['ok']) throw new RuntimeException($norm['error']);
    return $norm['params'];
}

function collect(string $type, array $extra = [], bool $full = false): array
{
    return iterator_to_array(E::rows($type, P($type, $extra), $full));
}

echo "\n==== 1. 类型白名单与参数规整 ====\n";
ok('登记十类资金往来', count(E::TYPES) === 10, (string)count(E::TYPES));
$baseline = ['recharge','wallet','points','content_orders','shop_orders','refunds','withdrawals','author_summary','adjustments'];
ok('九类基线齐全', count(array_diff($baseline, array_keys(E::TYPES))) === 0);
ok('含会员订购单补充类', isset(E::TYPES['vip_orders']));
ok('非法类型被拒', E::normalize(['type' => 'hack'])['ok'] === false);
ok('非法日期被拒', E::normalize(['type' => 'wallet', 'start_date' => 'bad'])['ok'] === false);
ok('起止倒置被拒', E::normalize(['type' => 'wallet', 'start_date' => '2026-12-31', 'end_date' => '2026-12-01'])['ok'] === false);
ok('limit 钳制到上限', E::normalize(['type' => 'wallet', 'limit' => 99999999])['params']['limit'] === E::MAX_ROWS);
ok('结束日期转右开区间', E::normalize(['type' => 'wallet', 'start_date' => '2026-12-01', 'end_date' => '2026-12-10'])['params']['end_exclusive'] === '2026-12-11');
ok('默认脱敏', E::normalize(['type' => 'wallet'])['params']['sensitive'] === 'masked');

echo "\n==== 2. 十类数据源实查 ====\n";
$recharge = collect('recharge');
ok('在线充值 1 行', count($recharge) === 1, (string)count($recharge));
ok('充值金额格式 100.00', ($recharge[0]['amount'] ?? '') === '100.00');
ok('充值带渠道交易号', ($recharge[0]['trade_no'] ?? '') === 'wx-trade-001');
$vip = collect('vip_orders');
ok('会员订购单 1 行', count($vip) === 1);
ok('VIP 金额格式 20.00', ($vip[0]['amount'] ?? '') === '20.00');
$wallet = collect('wallet');
ok('钱包流水 2 行', count($wallet) === 2, (string)count($wallet));
ok('钱包金额保留两位', ($wallet[0]['amount'] ?? '') === '99.50');
ok('钱包带幂等键', ($wallet[0]['biz_key'] ?? '') === 'income:101');
$points = collect('points');
ok('积分流水 1 行', count($points) === 1);
ok('积分为整数', ($points[0]['points'] ?? '') === '-100');
$co = collect('content_orders');
ok('内容订单 1 行', count($co) === 1);
ok('内容订单实付 99.00', ($co[0]['pay_amount'] ?? '') === '99.00');
ok('内容订单带渠道', ($co[0]['channel'] ?? '') === 'balance');
$shop = collect('shop_orders');
ok('商城订单 1 行', count($shop) === 1);
ok('商城金额 30.00', ($shop[0]['amount'] ?? '') === '30.00');
$refunds = collect('refunds');
ok('退款 1 行', count($refunds) === 1);
ok('退款额分转元 99.00', ($refunds[0]['amount'] ?? '') === '99.00');
ok('退款带手续费承担方', ($refunds[0]['fee_bearer'] ?? '') === 'reader');
$wd = collect('withdrawals');
ok('提现 1 行', count($wd) === 1);
ok('提现额分转元 100.00', ($wd[0]['amount'] ?? '') === '100.00');
ok('提现代扣税 2.00', ($wd[0]['tax_withheld'] ?? '') === '2.00');
ok('提现带完税凭证号', ($wd[0]['voucher_no'] ?? '') === 'VOUCHER-001');
ok('提现带渠道单号', ($wd[0]['out_bill_no'] ?? '') === 'bank-001');
$summary = collect('author_summary');
ok('作者汇总 1 行', count($summary) === 1, (string)count($summary));
ok('汇总收入 89.10', ($summary[0]['income'] ?? '') === '89.10');
ok('汇总抽成 9.90', ($summary[0]['commission'] ?? '') === '9.90');
ok('汇总已提现 100.00', ($summary[0]['withdrawn'] ?? '') === '100.00');
ok('汇总带周期', ($summary[0]['period'] ?? '') === '2026-12-01 ~ 2026-12-31');
$adj = collect('adjustments');
ok('人工调整 2 行（钱包+积分）', count($adj) === 2, (string)count($adj));

echo "\n==== 3. 筛选 ====\n";
ok('按用户ID筛选', count(collect('wallet', ['user_id' => 8])) === 1);
ok('按手机号筛选', count(collect('recharge', ['phone' => '13900001111'])) === 0);
ok('手机号精确命中', count(collect('wallet', ['phone' => '13900001111'])) === 1);
ok('按状态筛选', count(collect('content_orders', ['status' => 'paid'])) === 1);
ok('状态无命中', count(collect('content_orders', ['status' => 'closed'])) === 0);
ok('按业务类型筛选', count(collect('wallet', ['biz_type' => 'admin'])) === 1);
ok('时间窗口外无数据', count(collect('recharge', ['start_date' => '2026-11-01', 'end_date' => '2026-11-30'])) === 0);

echo "\n==== 4. 脱敏与权限 ====\n";
ok('手机号默认脱敏', ($wallet[0]['phone'] ?? '') === '138****5678', (string)($wallet[0]['phone'] ?? ''));
ok('收货人默认脱敏', ($shop[0]['receiver_name'] ?? '') === '张*');
ok('收货电话默认脱敏', ($shop[0]['receiver_phone'] ?? '') === '139****1111');
ok('收货地址默认脱敏', mb_strpos((string)($shop[0]['receiver_address'] ?? ''), '****') !== false);
ok('提现实名默认脱敏', mb_strpos((string)($wd[0]['realname'] ?? ''), '张*') !== false);
ok('提现证件号默认脱敏', mb_strpos((string)($wd[0]['realname'] ?? ''), '**********') !== false);
ok('收款账户恒脱敏', mb_strpos((string)($wd[0]['pay_account'] ?? ''), '8888') !== false);
$walletFull = collect('wallet', [], true);
ok('完整模式手机号不脱敏', ($walletFull[0]['phone'] ?? '') === '13812345678');
$wdFull = collect('withdrawals', [], true);
ok('完整模式实名不脱敏', mb_strpos((string)($wdFull[0]['realname'] ?? ''), '张三') !== false);
ok('完整模式收款账户仍脱敏', mb_strpos((string)($wdFull[0]['pay_account'] ?? ''), '****8888') !== false);
ok('掩码手机号工具', E::maskPhone('13812345678', false) === '138****5678');
ok('完整模式掩码工具直达', E::maskPhone('13812345678', true) === '13812345678');
ok('短手机号全掩码', E::maskPhone('123', false) === '***');

echo "\n==== 5. CSV 输出与公式注入 ====\n";
$h = fopen('php://memory', 'w+');
$n = E::streamCsv('wallet', P('wallet'), false, $h);
rewind($h);
$csv = stream_get_contents($h);
fclose($h);
ok('CSV 行数正确', $n === 2, (string)$n);
ok('CSV 带 UTF-8 BOM', substr($csv, 0, 3) === chr(0xEF) . chr(0xBB) . chr(0xBF));
ok('CSV 含中文表头', mb_strpos($csv, '变动额(元)') !== false);
ok('CSV 含脱敏手机号', mb_strpos($csv, '138****5678') !== false);
ok('CSV 公式注入被中和', mb_strpos($csv, "'=1+1") !== false);
ok('csvSafe 等号中和', E::csvSafe('=SUM(A1)') === "'=SUM(A1)");
ok('csvSafe 加号中和', E::csvSafe('+cmd') === "'+cmd");
ok('csvSafe 商业符中和', E::csvSafe('@evil') === "'@evil");
ok('csvSafe 普通文本不动', E::csvSafe('hello') === 'hello');
$h2 = fopen('php://memory', 'w+');
$n2 = E::streamJson('recharge', P('recharge'), false, $h2);
rewind($h2);
$json = stream_get_contents($h2);
fclose($h2);
ok('JSON 行数正确', $n2 === 1);
ok('JSON 合法', is_array(json_decode($json, true)) && json_last_error() === JSON_ERROR_NONE);

echo "\n==== 6. 审计 ====\n";
$pdo->exec("DELETE FROM admin_audit_logs");
E::audit(1, 'wallet', P('wallet'), 2, false, '127.0.0.1');
$log = $pdo->query("SELECT * FROM admin_audit_logs ORDER BY id DESC LIMIT 1")->fetch();
ok('审计写入一行', ($log['action'] ?? '') === 'finance.export');
ok('审计记录操作人', (int)($log['admin_id'] ?? 0) === 1);
$detail = json_decode((string)($log['detail'] ?? ''), true);
ok('审计记录类型', ($detail['type'] ?? '') === 'wallet');
ok('审计记录条数', ($detail['rows'] ?? 0) === 2);
ok('审计记录脱敏级别', ($detail['sensitive'] ?? '') === 'masked');
ok('审计记录筛选条件', ($detail['start'] ?? '') === '2026-12-01');

echo "\n==== 7. 静态接线（路由 / 授权 / 后台 UI） ====\n";
$root = dirname(__DIR__);
$routes = (string)file_get_contents($root . '/api/routes.php');
$ctrl = (string)file_get_contents($root . '/api/controllers/AdminContentPayController.php');
$html = (string)file_get_contents($root . '/admin/pages/finance.html');
$js = (string)file_get_contents($root . '/admin/js/finance.js');
$settings = (string)file_get_contents($root . '/api/controllers/AdminSettingsController.php');
ok('导出 meta 路由已登记', str_contains($routes, '/content-pay/finance-export-meta'));
ok('导出路由已登记', str_contains($routes, '/content-pay/finance-export'));
ok('沿用已授权 content-pay 前缀', str_contains($routes, "get('/content-pay/finance-export'"));
ok('控制器已接线导出方法', str_contains($ctrl, 'function financeExport'));
ok('权限开关由服务端校验', str_contains($ctrl, 'finance_export_allow_full'));
ok('完整导出未授权返回403', str_contains($ctrl, "'finance_export_allow_full') !== '1'"));
ok('设置白名单含导出开关', str_contains($settings, "'finance_export_allow_full'"));
ok('后台新增财务导出标签', str_contains($html, 'data-value="export"'));
ok('后台新增导出面板', str_contains($html, 'id="panel-finance-export"'));
ok('导出按钮已委托', str_contains($js, "'do-finance-export'"));
ok('导出走 window.open 流式下载', str_contains($js, 'window.open(API_BASE + \'/admin/content-pay/finance-export'));
ok('支付配置含权限开关', str_contains($html, 'id="setting-finance_export_allow_full"'));
ok('十类映射进入前端meta', str_contains($ctrl, 'Exporter::TYPES'));

echo "\n==== 结果：{$pass} 通过 / {$fail} 失败 ====\n";
exit($fail > 0 ? 1 : 0);
