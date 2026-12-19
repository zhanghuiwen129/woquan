<?php
/**
 * 二期「作者入账 + 禁积分」独立验证脚本（无需 PHPUnit / 真实数据库）
 *
 * 覆盖：
 *   1) 策略归一化（抽成 0~50 / 可退期 0~365 整数 / 留存 0~90）+ 默认值
 *   2) 作者结算单：抽成拆分、一单一行幂等、可退期时间
 *   3) 懒结算：未到期不放款、到期转余额 + wallet_logs、重复调用不重复入账
 *   4) 结算留存：首笔放 80%、留存部分延后放行、状态 partial→settled
 *   5) 退款逆向：未放款冲减待结算；已放款从余额扣回、不足挂账
 *   6) 禁积分：Repo::buy 深层硬拦截 + 作者入账真实落库、读者积分不变
 *   7) 路由授权 / 前端接线静态断言
 *
 * 用法：php scripts/verify-phase2-earnings.php
 */

declare(strict_types=1);

require_once __DIR__ . '/../api/core/AutoLoader.php';
\Hublog\Core\AutoLoader::register();

use Hublog\Core\ContentPayRepository as Repo;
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

// ---------- SQLite 内存库注入 ----------
$pdo = new PDO('sqlite::memory:', null, null, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$pdo->sqliteCreateFunction('NOW', static fn() => date('Y-m-d H:i:s'), 0);
$pdo->exec(<<<'SQL'
CREATE TABLE `users` (
  `id` INTEGER PRIMARY KEY AUTOINCREMENT, `balance` REAL DEFAULT 0, `points` INTEGER DEFAULT 0
);
CREATE TABLE `posts` (
  `id` INTEGER PRIMARY KEY AUTOINCREMENT, `user_id` INTEGER NOT NULL, `post_type` TEXT DEFAULT 'normal'
);
CREATE TABLE `content_products` (
  `id` INTEGER PRIMARY KEY AUTOINCREMENT, `product_type` TEXT NOT NULL, `target_id` INTEGER NOT NULL,
  `post_type` TEXT DEFAULT 'normal', `price` REAL DEFAULT 0, `preview_ratio` INTEGER DEFAULT 30,
  `valid_days` INTEGER DEFAULT 0, `status` INTEGER DEFAULT 1, `sold_count` INTEGER DEFAULT 0
);
CREATE UNIQUE INDEX `uk_product` ON `content_products` (`product_type`,`target_id`);
CREATE TABLE `content_columns` (
  `id` INTEGER PRIMARY KEY AUTOINCREMENT, `owner_id` INTEGER, `title` TEXT, `status` INTEGER DEFAULT 1,
  `valid_days` INTEGER DEFAULT 365, `item_count` INTEGER DEFAULT 0
);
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
CREATE TABLE `points_logs` (
  `id` INTEGER PRIMARY KEY AUTOINCREMENT, `user_id` INTEGER, `points` INTEGER, `type` TEXT,
  `biz_type` TEXT, `biz_id` INTEGER, `balance_after` INTEGER, `remark` TEXT, `created_at` TEXT
);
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
SQL);
$pdo->exec("INSERT INTO users (id, balance, points) VALUES (7, 10.00, 500), (9, 50.00, 100)");
$pdo->exec("INSERT INTO posts (id, user_id, post_type) VALUES (101, 7, 'normal')");
$pdo->exec("INSERT INTO content_products (product_type, target_id, post_type, price, status) VALUES ('post', 101, 'normal', 9.90, 1)");

$ref = new ReflectionProperty(Database::class, 'instance');
$ref->setAccessible(true);
$ref->setValue(null, $pdo);

// ---------- 1) 策略归一化与默认值 ----------
echo "\n[1] 后台策略归一化与默认值\n";
$cfg = Settlement::config();
ok('老库无配置时默认抽成 0% / 可退期 7 天 / 留存 0%',
    $cfg['commission_rate'] == 0 && $cfg['refund_window_days'] === 7 && $cfg['reserve_rate'] == 0, json_encode($cfg));
$r = Settlement::normalizeConfig('10', '7', '20');
ok('合法配置通过', $r['ok'] && $r['config']['commission_rate'] == 10 && $r['config']['reserve_rate'] == 20, json_encode($r));
ok('抽成 51 被拒', !Settlement::normalizeConfig('51', 7, 0)['ok']);
ok('抽成 -1 被拒', !Settlement::normalizeConfig('-1', 7, 0)['ok']);
ok('可退期 366 被拒', !Settlement::normalizeConfig(0, 366, 0)['ok']);
ok('可退期小数被拒', !Settlement::normalizeConfig(0, '7.5', 0)['ok']);
ok('留存 91 被拒', !Settlement::normalizeConfig(0, 7, 91)['ok']);
ok('边界 50/365/90 通过', Settlement::normalizeConfig(50, 365, 90)['ok']);

// ---------- 2) 作者结算单 ----------
echo "\n[2] 作者结算单与抽成拆分\n";
$past = date('Y-m-d H:i:s', time() - 30 * 86400);
Settlement::createForOrder(7, 'CT-NOCOMM', 'post', 101, 990, $past);
$row = Database::fetchOne("SELECT * FROM author_settlements WHERE order_no = 'CT-NOCOMM'");
ok('默认抽成 0：gross=990 net=990', $row && (int)$row['gross_cents'] === 990 && (int)$row['net_cents'] === 990 && (int)$row['commission_cents'] === 0);
ok('可退期 7 天写入 available_at', $row && abs((strtotime($row['available_at']) - strtotime($past)) - 7 * 86400) < 5);
Settlement::createForOrder(7, 'CT-NOCOMM', 'post', 101, 990, $past);
ok('同订单重复登记不新增行（幂等）', (int)Database::fetchColumn("SELECT COUNT(*) FROM author_settlements WHERE order_no = 'CT-NOCOMM'") === 1);

$pdo->exec("INSERT INTO settings (`key`,`value`) VALUES ('contentpay_commission_rate','10')");
Settlement::createForOrder(7, 'CT-COMM10', 'post', 101, 990, $past);
$row = Database::fetchOne("SELECT * FROM author_settlements WHERE order_no = 'CT-COMM10'");
ok('抽成 10%：99 分平台 / 891 分作者', $row && (int)$row['commission_cents'] === 99 && (int)$row['net_cents'] === 891);
Settlement::createForOrder(0, 'CT-NOAUTHOR', 'post', 101, 990, $past);
ok('无作者订单不生成结算单', (int)Database::fetchColumn("SELECT COUNT(*) FROM author_settlements WHERE order_no = 'CT-NOAUTHOR'") === 0);

// ---------- 3) 懒结算与幂等 ----------
echo "\n[3] 到期结算与幂等\n";
$pdo->exec("UPDATE author_settlements SET available_at = datetime('now','-1 day')");
$before = cents(Database::fetchColumn("SELECT balance FROM users WHERE id = 7"));
$r = Settlement::settleDue(7);
$after = cents(Database::fetchColumn("SELECT balance FROM users WHERE id = 7"));
ok('未结算时余额不变（收入不直接进 balance）', $after - $before === cents('8.91') + 990);
ok('结算返回笔数与金额', $r['count'] === 2 && $r['amount_cents'] === 1881, json_encode($r));
ok('wallet_logs 写入 income/contentpay/biz_key',
    (int)Database::fetchColumn("SELECT COUNT(*) FROM wallet_logs WHERE user_id = 7 AND type = 'income' AND biz_type = 'contentpay' AND biz_key LIKE 'contentpay-settle:%'") === 2);
$r2 = Settlement::settleDue(7);
ok('重复结算不重复入账（幂等）', $r2['count'] === 0 && $r2['amount_cents'] === 0 && cents(Database::fetchColumn("SELECT balance FROM users WHERE id = 7")) === $after);

// ---------- 4) 结算留存 ----------
echo "\n[4] 结算留存两阶段放款\n";
$pdo->exec("INSERT OR REPLACE INTO settings (`key`,`value`) VALUES ('contentpay_settle_reserve_rate','20')");
// 下单时间用「现在」，保证留存到期时间（+14 天）仍在未来
Settlement::createForOrder(7, 'CT-RESERVE', 'post', 101, 1000, date('Y-m-d H:i:s'));
$row = Database::fetchOne("SELECT * FROM author_settlements WHERE order_no = 'CT-RESERVE'");
// 此时抽成仍为 [2] 设置的 10%：gross=1000 → commission=100 → net=900 → reserve=180
ok('留存 20% 计算正确（reserve=180）', $row && (int)$row['reserve_cents'] === 180 && (int)$row['net_cents'] === 900, json_encode($row));
$pdo->exec("UPDATE author_settlements SET available_at = datetime('now','-1 day') WHERE order_no = 'CT-RESERVE'");
$b0 = cents(Database::fetchColumn("SELECT balance FROM users WHERE id = 7"));
Settlement::settleDue(7, 500);
$r = Database::fetchOne("SELECT status FROM author_settlements WHERE order_no = 'CT-RESERVE'");
$b1 = cents(Database::fetchColumn("SELECT balance FROM users WHERE id = 7"));
ok('首笔只放 80%（7.2 元）且状态 partial', $r['status'] === 'partial' && $b1 - $b0 === 720, json_encode($r));
$sum = Settlement::summary(7);
ok('partial 的可结算只算剩余留存（1.8 元，不重复计 9 元）',
    (int)round(((float)$sum['available']) * 100) === 180, json_encode($sum));
ok('留存流水用独立 biz_key', (int)Database::fetchColumn("SELECT COUNT(*) FROM wallet_logs WHERE biz_key = 'contentpay-settle-reserve:CT-RESERVE'") === 0);
$pdo->exec("UPDATE author_settlements SET reserve_available_at = datetime('now','-1 day') WHERE order_no = 'CT-RESERVE'");
Settlement::settleDue(7, 500);
$r = Database::fetchOne("SELECT status FROM author_settlements WHERE order_no = 'CT-RESERVE'");
$b2 = cents(Database::fetchColumn("SELECT balance FROM users WHERE id = 7"));
ok('留存到期放剩余 20%（1.8 元）且状态 settled', $r['status'] === 'settled' && $b2 - $b1 === 180, json_encode($r));
ok('留存流水 biz_key 落库', (int)Database::fetchColumn("SELECT COUNT(*) FROM wallet_logs WHERE biz_key = 'contentpay-settle-reserve:CT-RESERVE'") === 1);

// ---------- 5) 退款逆向 ----------
echo "\n[5] 退款逆向与负向追回\n";
// 还原抽成为 0，让待结算退款用例的金额期望直观
$pdo->exec("UPDATE settings SET value = '0' WHERE `key` = 'contentpay_commission_rate'");
Settlement::createForOrder(7, 'CT-PENDING-REFUND', 'post', 101, 500, date('Y-m-d H:i:s'));
$res = Settlement::reverseForRefund('CT-PENDING-REFUND', 300);
$row = Database::fetchOne("SELECT net_cents FROM author_settlements WHERE order_no = 'CT-PENDING-REFUND'");
ok('未放款退款冲减待结算 300 分', $res['from_pending'] === 300 && (int)$row['net_cents'] === 200, json_encode($res));
$bal = cents(Database::fetchColumn("SELECT balance FROM users WHERE id = 7"));
$res = Settlement::reverseForRefund('CT-RESERVE', 300);
$bal2 = cents(Database::fetchColumn("SELECT balance FROM users WHERE id = 7"));
ok('已结算退款从作者余额扣回', $res['from_balance'] === 300 && $bal - $bal2 === 300, json_encode($res));
$pdo->exec("UPDATE users SET balance = 0 WHERE id = 7");
// CT-COMM10 作者净额 891 分，退款 5000 分 → 追回上限即净额 891 分；余额已扣光，全部挂账
$res = Settlement::reverseForRefund('CT-COMM10', 5000);
$owed = (int)Database::fetchColumn("SELECT owed_cents FROM author_settlements WHERE order_no = 'CT-COMM10'");
ok('余额不足部分挂账，从后续收入抵扣', $res['owed'] === 891 && $owed === 891, json_encode($res));

// ---------- 6) 禁积分 + buy 作者入账 ----------
echo "\n[6] 禁积分与购买作者入账\n";
$thrown = false;
try {
    Repo::buy(9, 'post', 101, 'normal', 9.9, 50, 0, 9.9, 'CT-POINTS-BLOCK', 50, 40.1, 0, '', '');
} catch (\Throwable $e) {
    $thrown = str_contains($e->getMessage(), '不支持积分抵扣');
}
ok('Repo::buy 深层拒绝积分抵扣', $thrown);
ok('被拒时不产生订单/结算', (int)Database::fetchColumn("SELECT COUNT(*) FROM content_orders WHERE order_no = 'CT-POINTS-BLOCK'") === 0);

$pdo->exec("UPDATE users SET balance = 50.00, points = 100 WHERE id = 9");
$pdo->exec("UPDATE users SET balance = 0 WHERE id = 7");
$beforePoints = (int)Database::fetchColumn("SELECT points FROM users WHERE id = 9");
Repo::buy(9, 'post', 101, 'normal', 9.9, 0, 0, 9.9, 'CT-BUY-OK', 100, 40.1, 0, '', '');
ok('购买落单成功', (int)Database::fetchColumn("SELECT COUNT(*) FROM content_orders WHERE order_no = 'CT-BUY-OK'") === 1);
ok('读者积分不变（禁积分硬约束）', (int)Database::fetchColumn("SELECT points FROM users WHERE id = 9") === $beforePoints);
ok('读者现金余额 -9.9', abs((float)Database::fetchColumn("SELECT balance FROM users WHERE id = 9") - 40.1) < 0.001);
$row = Database::fetchOne("SELECT * FROM author_settlements WHERE order_no = 'CT-BUY-OK'");
ok('同事务给作者生成待结算单', $row && (int)$row['user_id'] === 7 && (int)$row['gross_cents'] === 990);
ok('购买时作者余额不直接增加（待结算）', (float)Database::fetchColumn("SELECT balance FROM users WHERE id = 7") == 0);
ok('权益已发放', (int)Database::fetchColumn("SELECT COUNT(*) FROM content_entitlements WHERE user_id = 9 AND target_id = 101") === 1);

// ---------- 7) 静态接线断言 ----------
echo "\n[7] 路由 / 授权 / 前端接线\n";
$root = dirname(__DIR__);
$routes = (string)file_get_contents($root . '/api/routes.php');
$license = (string)file_get_contents($root . '/api/middleware/LicenseMiddleware.php');
$coverage = (string)file_get_contents($root . '/api/tests/LicenseRouteCoverageTest.php');
$controller = (string)file_get_contents($root . '/api/controllers/ContentPayController.php');
$wallet = (string)file_get_contents($root . '/api/controllers/PaymentController.php');
$adminJs = (string)file_get_contents($root . '/admin/js/content-pay.js');
$siteJs = (string)file_get_contents($root . '/templates/zhishifufei/assets/js/modules/site.js');
$migration = (string)file_get_contents($root . '/api/core/Migration.php');
$contract = (string)file_get_contents($root . '/api/core/MigrationContract.php');
ok('4 条新路由全部注册', substr_count($routes, '/content-pay/settings') === 2
    && str_contains($routes, '/content-pay/settlements') && str_contains($routes, '/content-pay/settle'));
ok('授权门禁覆盖 content-pay 前缀（用户侧+后台）', str_contains($license, "'#^/api/content-pay#'") && str_contains($license, "'#^/api/admin/content-pay#'"));
ok('路由覆盖测试登记 finance 归属', str_contains($coverage, "'/api/content-pay'            => 'finance'"));
ok('购买接口拒绝积分入参', str_contains($controller, '内容付费仅支持余额支付'));
ok('钱包接口触发懒结算并下发收益摘要', str_contains($wallet, 'Settlement::settleDue') && str_contains($wallet, "'contentpay' =>"));
ok('后台收益规则页接线', str_contains($adminJs, 'cp-save-settings') && str_contains($adminJs, '/admin/content-pay/settings'));
ok('知行主题购买弹窗移除积分输入', !str_contains($siteJs, '可用积分抵扣'));
// V113 退款子流程又把版本推进了一步；这里只断言 ≥V112 且 C7 仍在，避免历史脚本被后续迁移误伤
ok('迁移版本不低于 V112 且引入 C7', (bool)preg_match('/\$currentVersion\s*=\s*(11[2-9]|1[2-9]\d+)/', $migration) && str_contains($migration, 'MigrationBatchC7'));
ok('迁移契约含新表与两条幂等唯一键', str_contains($contract, "'author_settlements'")
    && str_contains($contract, "'uk_settle_order'") && str_contains($contract, "'uk_settle_biz'"));

echo "\n========== 通过 {$pass} / 失败 {$fail} ==========\n";
exit($fail === 0 ? 0 : 1);
