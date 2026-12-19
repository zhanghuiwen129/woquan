<?php
/**
 * 二期「直接支付闭环」独立验证脚本（无需 PHPUnit / 真实 MySQL）
 *
 * 覆盖：渠道可见性（余额/微信/支付宝/IAP）、pending 订单状态机、回调幂等、
 *       金额强校验、渠道不符拒绝、发货同权益/作者结算链路、超时关单、
 *       断点续付、回调流水、IAP 凭证解析、迁移/契约/路由/前后台接线。
 *
 * 用法：php scripts/verify-phase2-direct-pay.php
 */
declare(strict_types=1);

require_once __DIR__ . '/../api/core/AutoLoader.php';
\Hublog\Core\AutoLoader::register();

use Hublog\Core\ContentPayDirectService as Direct;
use Hublog\Core\ContentPayRepository as Repo;
use Hublog\Core\Database;

$pass = 0;
$fail = 0;
function ok(string $name, bool $cond, string $detail = ''): void
{
    global $pass, $fail;
    if ($cond) { $pass++; echo "  [PASS] {$name}\n"; }
    else { $fail++; echo "  [FAIL] {$name}" . ($detail !== '' ? " — {$detail}" : '') . "\n"; }
}
function src(string $p): string { return (string)file_get_contents(__DIR__ . '/../' . $p); }
function setCfg(string $key, string $value): void
{
    Database::getInstance()->prepare(
        "INSERT INTO settings (`key`,`value`) VALUES (?, ?) ON CONFLICT(`key`) DO UPDATE SET `value` = excluded.`value`"
    )->execute([$key, $value]);
}

// ---------- SQLite 内存库 ----------
$pdo = new PDO('sqlite::memory:', null, null, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$pdo->sqliteCreateFunction('NOW', static fn() => date('Y-m-d H:i:s'), 0);
$pdo->exec(<<<'SQL'
CREATE TABLE `users` (`id` INTEGER PRIMARY KEY AUTOINCREMENT, `balance` REAL DEFAULT 0, `points` INTEGER DEFAULT 0,
  `exp` INTEGER DEFAULT 0, `level` INTEGER DEFAULT 1, `level_at` TEXT, `below_since` TEXT,
  `level_locked` INTEGER DEFAULT 0, `status` TEXT DEFAULT 'active', `deleted_at` TEXT);
CREATE TABLE `posts` (`id` INTEGER PRIMARY KEY AUTOINCREMENT, `user_id` INTEGER NOT NULL, `post_type` TEXT DEFAULT 'normal');
CREATE TABLE `content_products` (`id` INTEGER PRIMARY KEY AUTOINCREMENT, `product_type` TEXT, `target_id` INTEGER,
  `post_type` TEXT DEFAULT 'normal', `price` REAL DEFAULT 0, `preview_ratio` INTEGER DEFAULT 30,
  `valid_days` INTEGER DEFAULT 0, `status` INTEGER DEFAULT 1, `sold_count` INTEGER DEFAULT 0);
CREATE UNIQUE INDEX `uk_product` ON `content_products` (`product_type`,`target_id`);
CREATE TABLE `content_columns` (`id` INTEGER PRIMARY KEY AUTOINCREMENT, `owner_id` INTEGER, `title` TEXT, `status` INTEGER DEFAULT 1, `valid_days` INTEGER DEFAULT 365, `item_count` INTEGER DEFAULT 0);
CREATE TABLE `content_orders` (`id` INTEGER PRIMARY KEY AUTOINCREMENT, `order_no` TEXT, `user_id` INTEGER,
  `product_type` TEXT, `target_id` INTEGER, `post_type` TEXT, `amount` REAL, `points_used` INTEGER DEFAULT 0,
  `discount` REAL DEFAULT 0, `pay_amount` REAL, `status` TEXT DEFAULT 'paid', `channel` TEXT DEFAULT 'balance',
  `trade_no` TEXT, `expire_at` TEXT, `paid_at` TEXT, `created_at` TEXT);
CREATE UNIQUE INDEX `uk_order_no` ON `content_orders` (`order_no`);
CREATE UNIQUE INDEX `uk_trade_no` ON `content_orders` (`trade_no`);
CREATE TABLE `content_entitlements` (`id` INTEGER PRIMARY KEY AUTOINCREMENT, `user_id` INTEGER, `product_type` TEXT,
  `target_id` INTEGER, `post_type` TEXT, `source` TEXT, `order_no` TEXT, `expire_at` TEXT);
CREATE UNIQUE INDEX `uk_entitlement` ON `content_entitlements` (`user_id`,`product_type`,`target_id`);
CREATE TABLE `wallet_logs` (`id` INTEGER PRIMARY KEY AUTOINCREMENT, `user_id` INTEGER, `amount` REAL, `type` TEXT,
  `biz_type` TEXT, `biz_id` INTEGER DEFAULT 0, `balance_after` REAL DEFAULT 0, `remark` TEXT,
  `created_at` TEXT, `biz_key` TEXT);
CREATE UNIQUE INDEX `uk_wallet_biz_key` ON `wallet_logs` (`biz_key`);
CREATE TABLE `points_logs` (`id` INTEGER PRIMARY KEY AUTOINCREMENT, `user_id` INTEGER, `points` INTEGER, `type` TEXT, `biz_type` TEXT, `biz_id` INTEGER, `balance_after` INTEGER, `remark` TEXT, `created_at` TEXT);
CREATE TABLE `settings` (`id` INTEGER PRIMARY KEY AUTOINCREMENT, `key` TEXT, `value` TEXT);
CREATE UNIQUE INDEX `uk_setting` ON `settings` (`key`);
CREATE TABLE `author_settlements` (`id` INTEGER PRIMARY KEY AUTOINCREMENT, `user_id` INTEGER, `order_no` TEXT,
  `product_type` TEXT, `target_id` INTEGER, `gross_cents` INTEGER DEFAULT 0, `commission_cents` INTEGER DEFAULT 0,
  `net_cents` INTEGER DEFAULT 0, `reserve_cents` INTEGER DEFAULT 0, `status` TEXT DEFAULT 'pending',
  `available_at` TEXT, `reserve_available_at` TEXT, `owed_cents` INTEGER DEFAULT 0, `settled_at` TEXT,
  `biz_key` TEXT, `created_at` TEXT, `updated_at` TEXT);
CREATE UNIQUE INDEX `uk_settle_order` ON `author_settlements` (`order_no`);
CREATE UNIQUE INDEX `uk_settle_biz` ON `author_settlements` (`biz_key`);
CREATE TABLE `content_pay_notices` (`id` INTEGER PRIMARY KEY AUTOINCREMENT, `channel` TEXT, `trade_no` TEXT,
  `order_no` TEXT, `amount_fen` INTEGER DEFAULT 0, `result` TEXT DEFAULT 'ignored',
  `payload_hash` TEXT DEFAULT '', `created_at` TEXT);
CREATE UNIQUE INDEX `uk_cp_notice` ON `content_pay_notices` (`channel`,`trade_no`);
CREATE TABLE `exp_rules` (`id` INTEGER PRIMARY KEY AUTOINCREMENT, `event` TEXT, `name` TEXT, `exp` INTEGER DEFAULT 0,
  `daily_limit` INTEGER DEFAULT 0, `total_limit` INTEGER DEFAULT 0, `status` INTEGER DEFAULT 1,
  `sort` INTEGER DEFAULT 0, `created_at` TEXT, `updated_at` TEXT);
CREATE UNIQUE INDEX `uk_exp_event` ON `exp_rules` (`event`);
CREATE TABLE `exp_logs` (`id` INTEGER PRIMARY KEY AUTOINCREMENT, `user_id` INTEGER, `delta` INTEGER, `event` TEXT,
  `biz_id` INTEGER, `balance_after` INTEGER, `remark` TEXT, `created_at` TEXT);
CREATE UNIQUE INDEX `uk_exp_once` ON `exp_logs` (`user_id`,`event`,`biz_id`);
CREATE TABLE `user_levels` (`id` INTEGER PRIMARY KEY AUTOINCREMENT, `level` INTEGER, `name` TEXT, `min_exp` INTEGER DEFAULT 0,
  `min_points` INTEGER DEFAULT 0, `min_balance` REAL DEFAULT 0, `perks_json` TEXT, `status` INTEGER DEFAULT 1);
CREATE TABLE `admin_audit_logs` (`id` INTEGER PRIMARY KEY AUTOINCREMENT, `admin_id` INTEGER, `action` TEXT,
  `target_type` TEXT, `target_id` TEXT, `detail` TEXT, `ip` TEXT, `created_at` TEXT);
SQL);
$pdo->exec("INSERT INTO users (id,balance,points,exp,level) VALUES (7,0,0,0,1),(9,100,500,30,1)");
$pdo->exec("INSERT INTO posts (id,user_id,post_type) VALUES (101,7,'normal'),(102,7,'normal'),(103,7,'normal')");
$pdo->exec("INSERT INTO content_products (product_type,target_id,post_type,price,status) VALUES ('post',101,'normal',9.90,1),('post',102,'normal',20.00,1),('post',103,'normal',5.00,1)");
$pdo->exec("INSERT INTO user_levels (level,name,min_exp,status) VALUES (1,'Lv1',0,1)");
$pdo->exec("INSERT INTO exp_rules (event,name,exp,status,sort) VALUES ('content_purchase','购买付费内容',0,1,8)");
$ref = new ReflectionProperty(Database::class, 'instance');
$ref->setAccessible(true);
$ref->setValue(null, $pdo);
foreach ([
    'contentpay_commission_rate' => '0', 'contentpay_refund_window_days' => '7',
    'contentpay_settle_reserve_rate' => '0', 'contentpay_direct_enabled' => '0',
    'contentpay_iap_enabled' => '0', 'contentpay_order_timeout_min' => '30',
] as $k => $v) { setCfg($k, $v); }

// ---------- 1) 渠道可见性 ----------
echo "\n[1] 渠道可见性与服务端权威校验\n";
$ch = Direct::channels('web');
ok('默认只有余额支付（在线支付未开启）', count($ch) === 1 && $ch[0]['key'] === 'balance', json_encode($ch));
ok('未配置时拒绝微信下单', !Direct::channelAvailable('wxpay', 'web'));
setCfg('contentpay_direct_enabled', '1');
ok('只开总开关仍不放行缺凭证渠道', !Direct::channelAvailable('wxpay', 'web'));
foreach (['pay_wxpay_enabled' => '1', 'wxpay_appid' => 'wx1', 'wxpay_mchid' => 'm1',
          'wxpay_serial_no' => 's1', 'wxpay_private_key' => 'key',
          'wxpay_api_v3_key' => str_repeat('a', 32)] as $k => $v) setCfg($k, $v);
ok('微信凭证齐全后放行', Direct::channelAvailable('wxpay', 'web'));
ok('api_v3_key 不满 32 位不放行（回调解密必需）', (function () {
    setCfg('wxpay_api_v3_key', 'short');
    $r = !Direct::channelAvailable('wxpay', 'web');
    setCfg('wxpay_api_v3_key', str_repeat('a', 32));
    return $r;
})());
ok('iOS 端默认不显示 IAP（需开关+共享密钥）', !Direct::channelAvailable('iap', 'ios-app'));
setCfg('contentpay_iap_enabled', '1');
setCfg('contentpay_iap_shared_secret', 'secret');
ok('iOS 端配置齐全后显示 IAP', Direct::channelAvailable('iap', 'ios-app'));
ok('网页端永远不显示 IAP', !Direct::channelAvailable('iap', 'web'));
ok('超时配置限制在 1~1440', Direct::timeoutMinutes() === 30);
setCfg('contentpay_order_timeout_min', '99999');
ok('超大超时被收敛为 1440', Direct::timeoutMinutes() === 1440);
setCfg('contentpay_order_timeout_min', '30');

// ---------- 2) pending 订单与幂等发货 ----------
echo "\n[2] 订单状态机 / 回调幂等 / 发货链路\n";
$order = Repo::createPendingOrder(9, 'post', 101, 'normal', 9.90, 'wxpay', 30);
$no = $order['order_no'];
ok('订单号为 CT 前缀（回调分发依据）', str_starts_with($no, 'CT'));
$row = Repo::findOrder($no);
ok('新单状态 pending + 渠道 wxpay + 带 expire_at',
    $row['status'] === 'pending' && $row['channel'] === 'wxpay' && !empty($row['expire_at']));
ok('pending 单可重复查到（断点续付）', Repo::findPendingOrder(9, 'post', 101)['order_no'] === $no);

$r = Direct::markPaid('wxpay', $no, 'WX-TX-1', 990, 'raw-1');
ok('回调金额 990 分发货成功', $r['ok'] && !empty($r['paid']), json_encode($r));
$row = Repo::findOrder($no);
ok('订单置 paid 并记录渠道交易号', $row['status'] === 'paid' && $row['trade_no'] === 'WX-TX-1');
ok('权益已发放', (int)Database::fetchColumn("SELECT COUNT(*) FROM content_entitlements WHERE order_no = ?", [$no]) === 1);
ok('作者待结算入账（整数分 990）',
    (int)Database::fetchColumn("SELECT net_cents FROM author_settlements WHERE order_no = ?", [$no]) === 990);
ok('读者余额未被扣（钱进平台账户，不动站内余额）', (float)Database::fetchColumn("SELECT balance FROM users WHERE id = 9") === 100.0);
ok('无重复读者消费流水', (int)Database::fetchColumn("SELECT COUNT(*) FROM wallet_logs WHERE biz_key = ?", ['content:' . $no]) === 0);

$r2 = Direct::markPaid('wxpay', $no, 'WX-TX-1', 990, 'raw-1');
ok('同一交易号重复回调被幂等拦截', $r2['ok'] && !empty($r2['duplicated']));
ok('回调流水只有一行', (int)Database::fetchColumn("SELECT COUNT(*) FROM content_pay_notices WHERE order_no = ?", [$no]) === 1);

$o2 = Repo::createPendingOrder(9, 'post', 102, 'normal', 20.00, 'wxpay', 30);
$bad = Direct::markPaid('wxpay', $o2['order_no'], 'WX-BAD', 100, '');
ok('金额不符拒绝发货', !$bad['ok'] && str_contains($bad['reason'], '金额'), json_encode($bad));
ok('金额不符时订单仍 pending', Repo::findOrder($o2['order_no'])['status'] === 'pending');
$wrong = Direct::markPaid('alipay', $o2['order_no'], 'ALI-WRONG', 2000, '');
ok('渠道不符拒绝发货', !$wrong['ok']);
$badOrder = Direct::markPaid('wxpay', 'RC20260101000000000000', 'WX-X', 100, '');
ok('非 CT 前缀订单被拒绝（不误伤充值回调）', !$badOrder['ok']);

// ---------- 3) 超时关单 ----------
echo "\n[3] 超时关单与关单后拒付\n";
$pdo->prepare("UPDATE content_orders SET expire_at = '2020-01-01 00:00:00' WHERE order_no = ?")->execute([$o2['order_no']]);
$res = Direct::closeExpired(100);
ok('过期 pending 单被关闭', $res['closed'] >= 1, json_encode($res));
$closed = Direct::markPaid('wxpay', $o2['order_no'], 'WX-LATE', 2000, '');
ok('已关闭订单拒绝发货', !$closed['ok']);

// ---------- 4) IAP 凭证解析 ----------
echo "\n[4] IAP 凭证解析\n";
$verify = Direct::verifyIapReceipt('', 'hublog_post_101');
ok('空凭证被拒', !$verify['ok']);
$o3 = Repo::createPendingOrder(9, 'post', 103, 'normal', 5.00, 'iap', 30);
ok('IAP 订单创建成功', str_starts_with($o3['order_no'], 'CT') && Repo::findOrder($o3['order_no'])['channel'] === 'iap');

// ---------- 5) 迁移 / 契约 / 路由 / 接线 ----------
echo "\n[5] 迁移、契约、路由与前后台接线\n";
$migration = src('api/core/Migration.php');
$fresh = src('api/core/FreshInstallSchema.php');
$contract = src('api/core/MigrationContract.php');
$c10 = src('api/core/MigrationBatchC10.php');
$routes = src('api/routes.php');
$license = src('api/tests/LicenseRouteCoverageTest.php');
$controller = src('api/controllers/ContentPayController.php');
$payCtrl = src('api/controllers/PaymentController.php');
$admin = src('api/controllers/AdminContentPayController.php');
$financePage = src('admin/pages/finance.html');
$financeJs = src('admin/js/finance.js');
$directJs = src('templates/daohangzhuti/assets/js/contentpay-direct.js');
$appApi = src('app-client/src/api/index.js');

ok('迁移版本升到 V115 且引入 C10', str_contains($migration, '$currentVersion = 115') && str_contains($migration, 'MigrationBatchC10'));
ok('V115 幂等加列 + 回调表 + 默认策略',
    str_contains($c10, 'ADD COLUMN `channel`') && str_contains($c10, 'content_pay_notices')
    && str_contains($c10, 'contentpay_direct_enabled'));
ok('全装基线版本同步 115', str_contains($fresh, 'SCHEMA_VERSION = 115'));
ok('全装基线含渠道字段与回调表', str_contains($fresh, "`channel` varchar(16) NOT NULL DEFAULT \\'balance\\'") && str_contains($fresh, 'content_pay_notices'));
ok('契约精确登记 channel/expire_at', str_contains($contract, "['content_orders', 'channel']") && str_contains($contract, "['content_orders', 'expire_at']"));
ok('契约登记回调幂等键', str_contains($contract, 'uk_cp_notice'));
ok('契约扫描器纳入 C10', str_contains(src('scripts/MigrationContractScanner.php'), 'MigrationBatchC10.php'));

ok('渠道列表 / 下单 / 订单轮询 / IAP 确认方法齐全',
    str_contains($controller, 'function channels(') && str_contains($controller, 'function directCreate(')
    && str_contains($controller, 'function orderStatus(') && str_contains($controller, 'function iapConfirm('));
foreach (['/content-pay/channels', '/content-pay/direct-create', '/content-pay/order', '/content-pay/iap-confirm',
          // 后台路由表在 /api/admin 分组内，声明路径不带 /admin 前缀（前端 request 自动加）
          '/content-pay/direct-settings', '/content-pay/notices', '/cron/content-pay-orders'] as $path) {
    ok('路由已注册 ' . $path, str_contains($routes, "'{$path}'"));
}
ok('关单 cron 登记 core 免费', str_contains($license, "'/api/cron/content-pay-orders' => 'core'"));
ok('微信回调按 CT 前缀分发到内容发货', str_contains($payCtrl, 'ContentPayDirectService::ORDER_PREFIX')
    && str_contains($payCtrl, 'ContentPayDirectService::markPaid'));
ok('支付配置页加入直接支付开关', str_contains($financePage, 'cp-direct-contentpay_direct_enabled')
    && str_contains($financeJs, "/admin/content-pay/direct-settings'"));
ok('后台提供直接支付配置与回调对账接口',
    str_contains($admin, 'function directSettings(') && str_contains($admin, 'function notices('));

ok('六主题共享支付脚本存在',
    count(array_filter(glob(__DIR__ . '/../templates/*/assets/js/contentpay-direct.js'), 'is_file')) === 6);
ok('共享脚本含扫码轮询与二维码渲染', str_contains($directJs, '/content-pay/order?order_no=') && str_contains($directJs, 'qr_code'));
$imports = 0;
foreach (['daohangzhuti','moments','wendazhuti','shaiboblog','zhishifufei','zixunfeed'] as $t) {
    if (str_contains(src("templates/{$t}/assets/js/app.js"), 'contentpay-direct.js')) $imports++;
}
ok('六主题 app.js 均引入共享脚本', $imports === 6, "imports={$imports}");
ok('App 端提供渠道与 IAP 接口',
    str_contains($appApi, 'apiContentChannels') && str_contains($appApi, 'apiContentDirectCreate')
    && str_contains($appApi, 'apiContentIapConfirm'));
ok('后台版本戳同步 20261215.1',
    str_contains(src('admin/js/nav-ui.js'), "PAGE_VER = '20261215.1'")
    && str_contains(src('admin/js/main.js'), 'nav-ui.js?v=20261215.1')
    && str_contains(src('admin/index.html'), 'main.js?v=20261215.1'));

echo "\n===== 结果：{$pass} 通过 / {$fail} 失败 =====\n";
exit($fail > 0 ? 1 : 0);
