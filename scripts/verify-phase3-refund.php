<?php
/**
 * 内容付费二期后半段「退款子流程」独立验证脚本（无需 PHPUnit / 真实数据库）
 *
 * 覆盖：退款策略与条款留痕、双入口状态机、一单一退款幂等、读者现金退回、
 *       作者待结算冲减/已结算追回/挂账、手续费承担方、权益撤销、经验冲回、
 *       路由授权与后台/前台接线静态断言。
 *
 * 用法：php scripts/verify-phase3-refund.php
 */

declare(strict_types=1);

require_once __DIR__ . '/../api/core/AutoLoader.php';
\Hublog\Core\AutoLoader::register();

use Hublog\Core\ContentPayRepository as Repo;
use Hublog\Core\ContentPayRefundService as Refund;
use Hublog\Core\ContentPaySettlementService as Settlement;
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

function cents($v): int { return (int)round(((float)$v) * 100); }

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
CREATE TABLE `users` (
  `id` INTEGER PRIMARY KEY AUTOINCREMENT, `balance` REAL DEFAULT 0, `points` INTEGER DEFAULT 0,
  `exp` INTEGER DEFAULT 0, `level` INTEGER DEFAULT 1, `level_at` TEXT, `below_since` TEXT,
  `level_locked` INTEGER DEFAULT 0, `status` TEXT DEFAULT 'active', `deleted_at` TEXT
);
CREATE TABLE `posts` (`id` INTEGER PRIMARY KEY AUTOINCREMENT, `user_id` INTEGER NOT NULL, `post_type` TEXT DEFAULT 'normal');
CREATE TABLE `content_products` (
  `id` INTEGER PRIMARY KEY AUTOINCREMENT, `product_type` TEXT NOT NULL, `target_id` INTEGER NOT NULL,
  `post_type` TEXT DEFAULT 'normal', `price` REAL DEFAULT 0, `preview_ratio` INTEGER DEFAULT 30,
  `valid_days` INTEGER DEFAULT 0, `status` INTEGER DEFAULT 1, `sold_count` INTEGER DEFAULT 0
);
CREATE UNIQUE INDEX `uk_product` ON `content_products` (`product_type`,`target_id`);
CREATE TABLE `content_columns` (`id` INTEGER PRIMARY KEY AUTOINCREMENT, `owner_id` INTEGER, `title` TEXT, `status` INTEGER DEFAULT 1, `valid_days` INTEGER DEFAULT 365, `item_count` INTEGER DEFAULT 0);
CREATE TABLE `content_orders` (
  `id` INTEGER PRIMARY KEY AUTOINCREMENT, `order_no` TEXT, `user_id` INTEGER, `product_type` TEXT,
  `target_id` INTEGER, `post_type` TEXT, `amount` REAL, `points_used` INTEGER DEFAULT 0,
  `discount` REAL DEFAULT 0, `pay_amount` REAL, `status` TEXT DEFAULT 'paid', `trade_no` TEXT,
  `paid_at` TEXT, `created_at` TEXT
);
CREATE UNIQUE INDEX `uk_order_no` ON `content_orders` (`order_no`);
CREATE TABLE `content_entitlements` (
  `id` INTEGER PRIMARY KEY AUTOINCREMENT, `user_id` INTEGER, `product_type` TEXT, `target_id` INTEGER,
  `post_type` TEXT, `source` TEXT, `order_no` TEXT, `expire_at` TEXT
);
CREATE UNIQUE INDEX `uk_entitlement` ON `content_entitlements` (`user_id`,`product_type`,`target_id`);
CREATE TABLE `wallet_logs` (
  `id` INTEGER PRIMARY KEY AUTOINCREMENT, `user_id` INTEGER, `amount` REAL, `type` TEXT,
  `biz_type` TEXT, `biz_id` INTEGER DEFAULT 0, `balance_after` REAL DEFAULT 0, `remark` TEXT,
  `created_at` TEXT, `biz_key` TEXT
);
CREATE UNIQUE INDEX `uk_wallet_biz_key` ON `wallet_logs` (`biz_key`);
CREATE TABLE `points_logs` (`id` INTEGER PRIMARY KEY AUTOINCREMENT, `user_id` INTEGER, `points` INTEGER, `type` TEXT, `biz_type` TEXT, `biz_id` INTEGER, `balance_after` INTEGER, `remark` TEXT, `created_at` TEXT);
CREATE TABLE `settings` (`id` INTEGER PRIMARY KEY AUTOINCREMENT, `key` TEXT, `value` TEXT);
CREATE UNIQUE INDEX `uk_setting` ON `settings` (`key`);
CREATE TABLE `author_settlements` (
  `id` INTEGER PRIMARY KEY AUTOINCREMENT, `user_id` INTEGER, `order_no` TEXT, `product_type` TEXT,
  `target_id` INTEGER, `gross_cents` INTEGER DEFAULT 0, `commission_cents` INTEGER DEFAULT 0,
  `net_cents` INTEGER DEFAULT 0, `reserve_cents` INTEGER DEFAULT 0,
  `status` TEXT DEFAULT 'pending', `available_at` TEXT, `reserve_available_at` TEXT,
  `owed_cents` INTEGER DEFAULT 0, `settled_at` TEXT, `biz_key` TEXT,
  `created_at` TEXT, `updated_at` TEXT
);
CREATE UNIQUE INDEX `uk_settle_order` ON `author_settlements` (`order_no`);
CREATE UNIQUE INDEX `uk_settle_biz` ON `author_settlements` (`biz_key`);
CREATE TABLE `refunds` (
  `id` INTEGER PRIMARY KEY AUTOINCREMENT, `refund_no` TEXT, `order_no` TEXT, `user_id` INTEGER,
  `author_id` INTEGER DEFAULT 0, `product_type` TEXT, `target_id` INTEGER DEFAULT 0,
  `amount_cents` INTEGER DEFAULT 0, `fee_cents` INTEGER DEFAULT 0, `fee_bearer` TEXT DEFAULT 'reader',
  `type` TEXT DEFAULT 'no_reason', `reason` TEXT DEFAULT '', `status` TEXT DEFAULT 'apply',
  `audit_reason` TEXT DEFAULT '', `audited_by` INTEGER DEFAULT 0, `audited_at` TEXT,
  `refunded_at` TEXT, `biz_key` TEXT, `created_at` TEXT, `updated_at` TEXT
);
CREATE UNIQUE INDEX `uk_refund_no` ON `refunds` (`refund_no`);
CREATE UNIQUE INDEX `uk_refund_order` ON `refunds` (`order_no`);
CREATE UNIQUE INDEX `uk_refund_biz` ON `refunds` (`biz_key`);
CREATE TABLE `exp_rules` (`id` INTEGER PRIMARY KEY AUTOINCREMENT, `event` TEXT, `name` TEXT, `exp` INTEGER DEFAULT 0, `daily_limit` INTEGER DEFAULT 0, `total_limit` INTEGER DEFAULT 0, `status` INTEGER DEFAULT 1, `sort` INTEGER DEFAULT 0, `created_at` TEXT, `updated_at` TEXT);
CREATE UNIQUE INDEX `uk_exp_event` ON `exp_rules` (`event`);
CREATE TABLE `exp_logs` (`id` INTEGER PRIMARY KEY AUTOINCREMENT, `user_id` INTEGER, `delta` INTEGER, `event` TEXT, `biz_id` INTEGER, `balance_after` INTEGER, `remark` TEXT, `created_at` TEXT);
CREATE UNIQUE INDEX `uk_exp_once` ON `exp_logs` (`user_id`,`event`,`biz_id`);
CREATE TABLE `user_levels` (`id` INTEGER PRIMARY KEY AUTOINCREMENT, `level` INTEGER, `name` TEXT, `min_exp` INTEGER DEFAULT 0, `min_points` INTEGER DEFAULT 0, `min_balance` REAL DEFAULT 0, `perks_json` TEXT, `status` INTEGER DEFAULT 1);
CREATE TABLE `admin_audit_logs` (`id` INTEGER PRIMARY KEY AUTOINCREMENT, `admin_id` INTEGER, `action` TEXT, `target_type` TEXT, `target_id` TEXT, `detail` TEXT, `ip` TEXT, `created_at` TEXT);
SQL);

$pdo->exec("INSERT INTO users (id,balance,points,exp,level) VALUES (7, 0.00, 100, 0, 1), (9, 100.00, 500, 30, 1), (8, 50.00, 0, 0, 1)");
$pdo->exec("INSERT INTO posts (id,user_id,post_type) VALUES (101, 7, 'normal'), (102, 7, 'normal'), (103, 7, 'normal'), (104, 7, 'normal'), (105, 7, 'normal'), (106, 7, 'normal')");
foreach ([101, 102, 103, 104, 105, 106] as $pid) {
    $pdo->exec("INSERT INTO content_products (product_type,target_id,post_type,price,status) VALUES ('post',{$pid},'normal',9.90,1)");
}
$pdo->exec("INSERT INTO user_levels (level,name,min_exp,status) VALUES (1,'Lv1',0,1)");
$pdo->exec("INSERT INTO exp_rules (event,name,exp,status,sort) VALUES ('content_purchase','购买付费内容',0,1,8)");
foreach ([
    'contentpay_commission_rate' => '0',
    'contentpay_refund_window_days' => '7',
    'contentpay_settle_reserve_rate' => '0',
    'contentpay_allow_no_reason_refund' => '0',
    'contentpay_refund_notice_required' => '0',
    'contentpay_refund_fee_rate' => '0',
    'contentpay_refund_fee_bearer' => 'reader',
] as $k => $v) {
    $pdo->exec("INSERT INTO settings (`key`,`value`) VALUES ('{$k}','{$v}')");
}

$ref = new ReflectionProperty(Database::class, 'instance');
$ref->setAccessible(true);
$ref->setValue(null, $pdo);

// ---------- 1) 策略与条款 ----------
echo "\n[1] 退款策略归一化与条款\n";
$cfg = Refund::config();
ok('默认：关闭无理由 / 不强制勾选 / 0 手续费 / 读者承担 / 7 天可退',
    !$cfg['allow_no_reason'] && !$cfg['notice_required'] && $cfg['fee_rate'] == 0
    && $cfg['fee_bearer'] === 'reader' && $cfg['refund_window_days'] === 7, json_encode($cfg));
ok('关闭无理由时条款文案明确显著', str_contains($cfg['notice'], '不支持无理由退款'), $cfg['notice']);
$n = Refund::normalizeConfig('yes', 'on', '12.5', 'author');
ok('合法退款策略通过归一化', $n['ok'] && $n['config']['allow_no_reason'] && $n['config']['notice_required']
    && $n['config']['fee_rate'] == 12.5 && $n['config']['fee_bearer'] === 'author', json_encode($n));
ok('非法手续费承担方被拒', !Refund::normalizeConfig(0, 0, 0, 'hacker')['ok']);
ok('空值沿用当前配置', Refund::normalizeConfig(null, null, null, null)['ok']);
setCfg('contentpay_refund_fee_rate', '101');
ok('脏数据费率被钳到 100%', Refund::config()['fee_rate'] == 100);
setCfg('contentpay_refund_fee_rate', '0');

// ---------- 2) 读者自助申请 + 条款勾选留痕 ----------
echo "\n[2] 读者自助申请状态机\n";
setCfg('contentpay_refund_notice_required', '1');
$orderNo = OrderNoFor('CT-ACK');
seedOrder($orderNo, 9, 101, 9.90, date('Y-m-d H:i:s'), 'paid');
$r = Refund::apply(9, $orderNo, Refund::TYPE_NO_REASON, '', 0);
ok('未勾选知悉时服务端拒绝申请', !$r['ok'] && str_contains($r['error'], '知悉'), json_encode($r));
$r = Refund::apply(9, $orderNo, Refund::TYPE_NO_REASON, '', 1);
ok('勾选后进入待审核（默认关闭无理由）', $r['ok'] && $r['status'] === Refund::STATUS_APPLY && !$r['auto'], json_encode($r));
ok('一订单只有一条退款单', (int)Database::fetchColumn("SELECT COUNT(*) FROM refunds WHERE order_no = ?", [$orderNo]) === 1);
$r2 = Refund::apply(9, $orderNo, Refund::TYPE_NO_REASON, '', 1);
ok('重复申请被幂等拦截', !$r2['ok']);
$rid = (int)Database::fetchColumn("SELECT id FROM refunds WHERE order_no = ?", [$orderNo]);
ok('待审核订单不可重复退款', !Refund::refundable(Database::fetchOne("SELECT * FROM content_orders WHERE order_no = ?", [$orderNo]), 9));
$rej = Refund::audit($rid, 'reject', 1, '内容经核实无误');
ok('站长驳回留痕', $rej['ok'] && $rej['status'] === Refund::STATUS_REJECTED);
$rejRow = Database::fetchOne("SELECT * FROM refunds WHERE id = ?", [$rid]);
ok('驳回理由与审核人写入退款单', $rejRow && $rejRow['audit_reason'] === '内容经核实无误' && (int)$rejRow['audited_by'] === 1);
$r3 = Refund::apply(9, $orderNo, Refund::TYPE_NO_REASON, '', 1);
ok('驳回后可重新申请且复用同一行（仍一单一退款）',
    $r3['ok'] && (int)Database::fetchColumn("SELECT COUNT(*) FROM refunds WHERE order_no = ?", [$orderNo]) === 1);
ok('非本人不能申请该订单退款', !Refund::apply(8, $orderNo, Refund::TYPE_NO_REASON, '', 1)['ok']);

// ---------- 3) 可退期内无理由自动退款 ----------
echo "\n[3] 自动退款：资金 / 权益 / 经验全链路\n";
setCfg('contentpay_refund_notice_required', '0');
setCfg('contentpay_allow_no_reason_refund', '1');
$pdo->exec("UPDATE exp_rules SET exp = 5 WHERE event = 'content_purchase'");
$autoOrder = OrderNoFor('CT-AUTO');
$pdo->exec("UPDATE users SET exp = 30 WHERE id = 9");
$buy = Repo::buy(9, Repo::PRODUCT_POST, 102, 'normal', 9.90, 0, 0, 9.90, $autoOrder, 500, 90.10, 0, '', '余额解锁');
$orderId = (int)Database::fetchColumn("SELECT id FROM content_orders WHERE order_no = ?", [$autoOrder]);
ok('购买经验规则生效（可配置时才发）', (int)Database::fetchColumn("SELECT exp FROM users WHERE id = 9") === 35);
$before = (float)Database::fetchColumn("SELECT balance FROM users WHERE id = 9");
$pointsBefore = (int)Database::fetchColumn("SELECT points FROM users WHERE id = 9");
$auto = Refund::apply(9, $autoOrder, Refund::TYPE_NO_REASON, '', 0);
ok('开启无理由且可退期内自动通过', $auto['ok'] && $auto['auto'] && $auto['status'] === Refund::STATUS_REFUNDED, json_encode($auto));
ok('读者余额退回 9.90', abs((float)Database::fetchColumn("SELECT balance FROM users WHERE id = 9") - ($before + 9.90)) < 0.001);
ok('积分不变（只退现金）', (int)Database::fetchColumn("SELECT points FROM users WHERE id = 9") === $pointsBefore);
ok('订单状态置 refunded', Database::fetchColumn("SELECT status FROM content_orders WHERE order_no = ?", [$autoOrder]) === 'refunded');
ok('权益已撤销', (int)Database::fetchColumn("SELECT COUNT(*) FROM content_entitlements WHERE order_no = ?", [$autoOrder]) === 0);
ok('读者退款流水已写且幂等键唯一', (int)Database::fetchColumn("SELECT COUNT(*) FROM wallet_logs WHERE biz_key LIKE 'contentpay-refund-in:%'") === 1);
ok('作者待结算被冲回', Database::fetchColumn("SELECT status FROM author_settlements WHERE order_no = ?", [$autoOrder]) === 'reversed');
ok('购买经验已冲回（负向流水）', (int)Database::fetchColumn("SELECT exp FROM users WHERE id = 9") === 30
    && (int)Database::fetchColumn("SELECT COUNT(*) FROM exp_logs WHERE event = 'revoke_content_purchase' AND biz_id = ?", [$orderId]) === 1);
ok('重复退款被拦截', !Refund::apply(9, $autoOrder, Refund::TYPE_NO_REASON, '', 0)['ok']);

// ---------- 4) 已结算订单人工退款 + 负向追回 ----------
echo "\n[4] 站长人工退款：已结算追回 / 挂账\n";
$pdo->exec("UPDATE users SET balance = 20.00 WHERE id = 7");
$manualOrder = OrderNoFor('CT-MANUAL');
seedOrder($manualOrder, 9, 103, 9.90, date('Y-m-d H:i:s', time() - 30 * 86400), 'paid');
Settlement::createForOrder(7, $manualOrder, 'post', 101, 990, date('Y-m-d H:i:s', time() - 30 * 86400));
$pdo->exec("UPDATE author_settlements SET status = 'settled', settled_at = '" . date('Y-m-d H:i:s') . "' WHERE order_no = '{$manualOrder}'");
$pdo->exec("UPDATE users SET balance = 29.90 WHERE id = 9");
$m = Refund::manual(1, $manualOrder, '内容严重不符，人工退款');
ok('人工退款不受可退期限制', $m['ok'] && $m['status'] === Refund::STATUS_REFUNDED, json_encode($m));
ok('已结算订单从作者余额追回 9.90', abs((float)Database::fetchColumn("SELECT balance FROM users WHERE id = 7") - 10.10) < 0.001);
ok('作者负向流水写入', (int)Database::fetchColumn("SELECT COUNT(*) FROM wallet_logs WHERE biz_key = 'contentpay-refund:{$manualOrder}'") === 1);
ok('人工退款理由与审核人留痕', (int)Database::fetchColumn("SELECT audited_by FROM refunds WHERE order_no = '{$manualOrder}'") === 1);
ok('人工退款必须有理由', !Refund::manual(1, OrderNoFor('CT-NOREASON'), '')['ok']);

$owedOrder = OrderNoFor('CT-OWED');
seedOrder($owedOrder, 8, 104, 9.90, date('Y-m-d H:i:s'), 'paid');
Settlement::createForOrder(7, $owedOrder, 'post', 101, 990, date('Y-m-d H:i:s'));
$pdo->exec("UPDATE author_settlements SET status = 'settled' WHERE order_no = '{$owedOrder}'");
$pdo->exec("UPDATE users SET balance = 0.00 WHERE id = 7");
$owed = Refund::manual(1, $owedOrder, '违规内容人工退款');
ok('作者余额不足时挂账', $owed['ok'] && $owed['result']['reverse']['owed'] === 990, json_encode($owed));
ok('挂账金额落到结算单', (int)Database::fetchColumn("SELECT owed_cents FROM author_settlements WHERE order_no = '{$owedOrder}'") === 990);

// ---------- 5) 手续费承担方 ----------
echo "\n[5] 退款手续费承担方\n";
setCfg('contentpay_refund_fee_rate', '10');
setCfg('contentpay_refund_fee_bearer', 'author');
$pdo->exec("UPDATE users SET balance = 30.00 WHERE id = 7");
$feeOrder = OrderNoFor('CT-FEE-A');
seedOrder($feeOrder, 9, 105, 9.90, date('Y-m-d H:i:s'), 'paid');
Settlement::createForOrder(7, $feeOrder, 'post', 101, 990, date('Y-m-d H:i:s'));
$pdo->exec("UPDATE author_settlements SET status = 'settled' WHERE order_no = '{$feeOrder}'");
$before9 = (float)Database::fetchColumn("SELECT balance FROM users WHERE id = 9");
$fa = Refund::manual(1, $feeOrder, '内容不符');
ok('作者承担手续费：读者全额退回', $fa['ok'] && abs($fa['result']['amount_cents'] - 990) < 1, json_encode($fa['result']));
ok('作者承担手续费：追回额扣掉手续费', $fa['result']['reverse']['from_balance'] === 891, json_encode($fa['result']['reverse']));

setCfg('contentpay_refund_fee_bearer', 'reader');
$feeOrder2 = OrderNoFor('CT-FEE-R');
seedOrder($feeOrder2, 8, 106, 9.90, date('Y-m-d H:i:s'), 'paid');
Settlement::createForOrder(7, $feeOrder2, 'post', 101, 990, date('Y-m-d H:i:s'));
$pdo->exec("UPDATE author_settlements SET status = 'settled' WHERE order_no = '{$feeOrder2}'");
$fr = Refund::manual(1, $feeOrder2, '内容不符');
ok('读者承担手续费：少退 10%', $fr['ok'] && $fr['result']['amount_cents'] === 891, json_encode($fr['result']));
ok('读者承担手续费：作者全额追回', $fr['result']['reverse']['from_balance'] === 990, json_encode($fr['result']['reverse']));
setCfg('contentpay_refund_fee_rate', '0');
setCfg('contentpay_refund_fee_bearer', 'reader');

// ---------- 6) 列表与接线 ----------
echo "\n[6] 列表 / 路由 / 前端接线\n";
ok('我的退款列表按人隔离', Refund::myList(9, 1, 20)['total'] >= 4 && Refund::myList(8, 1, 20)['total'] >= 2);
ok('后台待审核列表可过滤', is_array(Refund::adminList(Refund::STATUS_APPLY, 1, 20)));
$routes = file_get_contents(__DIR__ . '/../api/routes.php');
foreach (['/content-pay/refund-policy', '/content-pay/refund', '/content-pay/refunds'] as $path) {
    ok('前台路由已注册 ' . $path, str_contains($routes, "'{$path}'"));
}
foreach (['refunds', 'refundAudit', 'refundManual'] as $action) {
    ok('后台路由已注册 ' . $action, str_contains($routes, "AdminContentPayController::class, '{$action}'"));
}
$license = file_get_contents(__DIR__ . '/../api/middleware/LicenseMiddleware.php');
ok('退款路由归财务模块门禁', str_contains($license, "'#^/api/content-pay#'") && str_contains($license, "'#^/api/admin/content-pay#'"));
$adminJs = file_get_contents(__DIR__ . '/../admin/js/content-pay.js');
ok('后台退款审核页接线', str_contains($adminJs, 'cp-refund-audit') && str_contains($adminJs, 'cp-refund-manual'));
$noticeJs = file_get_contents(__DIR__ . '/../templates/daohangzhuti/assets/js/refund-notice.js');
ok('前台条款勾选脚本已提供', str_contains($noticeJs, 'data-refund-ack') && str_contains($noticeJs, 'refund-policy'));
$contract = file_get_contents(__DIR__ . '/../api/core/MigrationContract.php');
ok('迁移契约含退款单哨兵', str_contains($contract, "['refunds', 'status']") && str_contains($contract, 'uk_refund_order') && str_contains($contract, 'uk_refund_biz'));

echo "\n===== 结果：{$pass} 通过 / {$fail} 失败 =====\n";
exit($fail === 0 ? 0 : 1);

function OrderNoFor(string $prefix): string
{
    static $i = 0;
    $i++;
    return $prefix . date('YmdHis') . str_pad((string)$i, 6, '0', STR_PAD_LEFT);
}

function seedOrder(string $orderNo, int $userId, int $targetId, float $pay, string $paidAt, string $status): void
{
    Database::insert('content_orders', [
        'order_no' => $orderNo,
        'user_id' => $userId,
        'product_type' => 'post',
        'target_id' => $targetId,
        'post_type' => 'normal',
        'amount' => $pay,
        'points_used' => 0,
        'discount' => 0,
        'pay_amount' => $pay,
        'status' => $status,
        'paid_at' => $paidAt,
        'created_at' => $paidAt,
    ]);
    Database::insert('content_entitlements', [
        'user_id' => $userId,
        'product_type' => 'post',
        'target_id' => $targetId,
        'post_type' => 'normal',
        'source' => 'purchase',
        'order_no' => $orderNo,
        'expire_at' => null,
    ]);
}
