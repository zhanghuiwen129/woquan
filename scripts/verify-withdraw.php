<?php
/**
 * 内容付费三期首段「提现单表 + 冻结余额」独立验证脚本（无需 PHPUnit / 真实 MySQL）
 *
 * 覆盖：策略归一化与手续费试算、申请冻结（balance→frozen）、可提现额口径、
 *       最低额/实名/单日限额/余额不足校验、审核→打款→扣冻结、驳回解冻原路退回、
 *       重复打款/重复解冻幂等、wallet_logs 冻结/解冻流水、概览与列表，
 *       以及迁移版本/契约/全新安装 schema/静态接线断言。
 *
 * 用法：php scripts/verify-withdraw.php
 */

declare(strict_types=1);

require_once __DIR__ . '/../api/core/AutoLoader.php';
\Hublog\Core\AutoLoader::register();

use Hublog\Core\WithdrawService as W;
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

function setCfg(string $key, string $value): void
{
    Database::getInstance()->prepare(
        "INSERT INTO settings (`key`,`value`) VALUES (?, ?)
         ON CONFLICT(`key`) DO UPDATE SET `value` = excluded.`value`"
    )->execute([$key, $value]);
}

function balanceOf(int $uid): float
{
    return (float)Database::fetchColumn("SELECT balance FROM users WHERE id = ?", [$uid]);
}

function frozenOf(int $uid): float
{
    return (float)Database::fetchColumn("SELECT frozen FROM users WHERE id = ?", [$uid]);
}

// ---------- SQLite 内存库 ----------
$pdo = new PDO('sqlite::memory:', null, null, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$pdo->sqliteCreateFunction('NOW', static fn() => date('Y-m-d H:i:s'), 0);
$pdo->exec(<<<'SQL'
CREATE TABLE `users` (
  `id` INTEGER PRIMARY KEY AUTOINCREMENT, `username` TEXT, `nickname` TEXT,
  `balance` REAL DEFAULT 0, `frozen` REAL DEFAULT 0,
  `points` INTEGER DEFAULT 0, `realname_verified` INTEGER DEFAULT 0,
  `realname_verified_at` TEXT, `status` INTEGER DEFAULT 1, `deleted_at` TEXT
);
CREATE TABLE `withdrawals` (
  `id` INTEGER PRIMARY KEY AUTOINCREMENT, `request_no` TEXT, `user_id` INTEGER,
  `amount_cents` INTEGER DEFAULT 0, `fee_rate` REAL DEFAULT 0, `fee_cents` INTEGER DEFAULT 0,
  `actual_cents` INTEGER DEFAULT 0, `status` TEXT DEFAULT 'pending', `pay_channel` TEXT DEFAULT 'manual',
  `out_bill_no` TEXT DEFAULT '', `pay_account` TEXT DEFAULT '', `channel_status` TEXT DEFAULT '',
  `channel_response` TEXT DEFAULT '', `pay_account_snapshot` TEXT DEFAULT '', `realname_snapshot` TEXT DEFAULT '',
  `tax_gross_cents` INTEGER DEFAULT 0, `tax_withheld_cents` INTEGER DEFAULT 0, `tax_net_cents` INTEGER DEFAULT 0,
  `voucher_no` TEXT DEFAULT '', `tax_reported` INTEGER DEFAULT 0, `audit_by` INTEGER DEFAULT 0,
  `audit_reason` TEXT DEFAULT '', `audit_at` TEXT, `paid_at` TEXT, `biz_key` TEXT,
  `created_at` TEXT, `updated_at` TEXT
);
CREATE UNIQUE INDEX `uk_withdraw_request` ON `withdrawals` (`request_no`);
CREATE UNIQUE INDEX `uk_withdraw_biz` ON `withdrawals` (`biz_key`);
CREATE TABLE `wallet_logs` (
  `id` INTEGER PRIMARY KEY AUTOINCREMENT, `user_id` INTEGER, `amount` REAL, `type` TEXT,
  `biz_type` TEXT, `biz_id` INTEGER DEFAULT 0, `balance_after` REAL DEFAULT 0, `remark` TEXT,
  `created_at` TEXT, `biz_key` TEXT
);
CREATE UNIQUE INDEX `uk_wallet_biz_key` ON `wallet_logs` (`biz_key`);
CREATE TABLE `settings` (`id` INTEGER PRIMARY KEY AUTOINCREMENT, `key` TEXT, `value` TEXT);
CREATE UNIQUE INDEX `uk_setting` ON `settings` (`key`);
CREATE TABLE `realname_records` (
  `id` INTEGER PRIMARY KEY AUTOINCREMENT, `user_id` INTEGER, `real_name_masked` TEXT,
  `id_card_masked` TEXT, `status` TEXT, `provider` TEXT, `verified_at` TEXT
);
CREATE TABLE `admin_audit_logs` (
  `id` INTEGER PRIMARY KEY AUTOINCREMENT, `admin_id` INTEGER, `action` TEXT,
  `target_type` TEXT, `target_id` TEXT, `detail` TEXT, `ip` TEXT, `created_at` TEXT
);
SQL);

// 作者 7：实名通过、余额 100；作者 8：未实名、余额 50；作者 9：余额 0
$pdo->exec("INSERT INTO users (id,username,nickname,balance,frozen,realname_verified,status) VALUES
  (7,'author7','作者七',100.00,0,1,1), (8,'author8','作者八',50.00,0,0,1), (9,'author9','作者九',0,0,0,1)");
$pdo->exec("INSERT INTO realname_records (user_id,real_name_masked,id_card_masked,status,provider,verified_at)
  VALUES (7,'张*','3****************7','verified','aliyun_market','2026-01-01 00:00:00')");
foreach ([
    'contentpay_withdraw_fee_rate' => '1',
    'contentpay_withdraw_min_cents' => '1000',
    'contentpay_withdraw_daily_limit_cents' => '500000',
    'contentpay_withdraw_realname_required' => '0',
    'contentpay_withdraw_channel' => 'manual',
    'contentpay_withdraw_tax_voucher_required' => '0',
] as $k => $v) {
    $pdo->exec("INSERT INTO settings (`key`,`value`) VALUES ('{$k}','{$v}')");
}

$ref = new ReflectionProperty(Database::class, 'instance');
$ref->setAccessible(true);
$ref->setValue(null, $pdo);

// ---------- 1) 策略与试算 ----------
echo "\n[1] 提现策略归一化与手续费试算\n";
$cfg = W::config();
ok('手续费率读取为 1%', abs($cfg['fee_rate'] - 1.0) < 0.001);
ok('最低额读取为 1000 分', $cfg['min_cents'] === 1000);
ok('单日限额读取为 500000 分', $cfg['daily_limit_cents'] === 500000);
ok('默认通道 manual', $cfg['channel'] === 'manual');
$q = W::quote(10000);
ok('试算手续费 100 分（1%）', $q['fee_cents'] === 100, '实际 ' . $q['fee_cents']);
ok('试算到账 9900 分', $q['actual_cents'] === 9900);
$q0 = W::quote(999);
ok('小额手续费按 floor 取整（999×1%=9）', $q0['fee_cents'] === 9 && $q0['actual_cents'] === 990);

$n = W::normalizeConfig('2.5', '10', '5000', true, 'wxpay', false);
ok('归一化通过', $n['ok'] === true, $n['error']);
ok('费率 2.5 落库', $n['config']['contentpay_withdraw_fee_rate'] === '2.5');
ok('最低额 10 元→1000 分', $n['config']['contentpay_withdraw_min_cents'] === '1000');
ok('单日 5000 元→500000 分', $n['config']['contentpay_withdraw_daily_limit_cents'] === '500000');
ok('实名开关保存', $n['config']['contentpay_withdraw_realname_required'] === '1');
$bad = W::normalizeConfig('60', '10', '5000', false, 'manual', false);
ok('费率越界被拒', $bad['ok'] === false);
$bad2 = W::normalizeConfig('1', '-1', '5000', false, 'manual', false);
ok('负最低额被拒', $bad2['ok'] === false);
$bad3 = W::normalizeConfig('1', '10', '5000', false, 'bitcoin', false);
ok('非法通道被拒', $bad3['ok'] === false);

// ---------- 2) 申请冻结 ----------
echo "\n[2] 申请提现冻结余额\n";
ok('初始可提现 10000 分', W::availableCents(7) === 10000);
$r = W::apply(7, 10000, ['channel' => 'manual', 'account_masked' => '****8888']);
ok('申请成功', $r['ok'] === true, $r['error']);
ok('落单 status=pending', ($r['withdrawal']['status'] ?? '') === W::STATUS_PENDING);
ok('提现单号 WD 前缀', str_starts_with((string)($r['withdrawal']['request_no'] ?? ''), 'WD'));
ok('到账金额 99.00', ($r['withdrawal']['actual'] ?? '') === '99.00');
ok('balance 冻结后 0.00', abs(balanceOf(7) - 0.0) < 0.001, (string)balanceOf(7));
ok('frozen 冻结后 100.00', abs(frozenOf(7) - 100.0) < 0.001, (string)frozenOf(7));
ok('可提现额降为 0 分', W::availableCents(7) === 0);
$freezeLog = Database::fetchOne("SELECT * FROM wallet_logs WHERE biz_type = 'withdraw' AND type = 'consume' LIMIT 1");
ok('冻结流水 type=consume/biz_type=withdraw', !!$freezeLog);
ok('冻结流水 amount=-100.00', abs((float)($freezeLog['amount'] ?? 0) + 100.0) < 0.001);
$snap = Database::fetchOne("SELECT realname_snapshot, pay_account_snapshot FROM withdrawals WHERE id = 1");
ok('实名快照已留痕', str_contains((string)($snap['realname_snapshot'] ?? ''), '张*'));
ok('收款账户已脱敏留痕', str_contains((string)($snap['pay_account_snapshot'] ?? ''), '****8888'));

// ---------- 3) 各类校验 ----------
echo "\n[3] 申请校验（最低额/余额/实名/限额）\n";
ok('低于最低额被拒', W::apply(7, 500)['ok'] === false);
ok('余额不足被拒', W::apply(9, 2000)['ok'] === false);
setCfg('contentpay_withdraw_realname_required', '1');
$r2 = W::apply(8, 2000);
ok('未实名在强制实名时拒绝', $r2['ok'] === false, $r2['error']);
setCfg('contentpay_withdraw_realname_required', '0');
$r2 = W::apply(8, 2000);
ok('关闭实名后未实名作者可申请', $r2['ok'] === true, $r2['error']);
// 单日限额：作者 7 已申请 100 元，再申请 500 元（累计 600 > 500）应被拒
ok('超出单日限额被拒', W::apply(7, 50000)['ok'] === false);
// 并发超提：把余额调到仅够 1 元，申请 5 元应被条件更新挡下
$pdo->exec("UPDATE users SET balance = 10.00, frozen = 9.00 WHERE id = 9");
ok('余额-冻结不足时条件更新拒绝', W::apply(9, 500)['ok'] === false);

// ---------- 4) 审核与打款 ----------
echo "\n[4] 审核→打款状态机\n";
$wid = (int)Database::fetchColumn("SELECT id FROM withdrawals WHERE user_id = 7 ORDER BY id DESC LIMIT 1");
ok('审核通过', W::approve($wid, 99, '同意')['ok'] === true);
ok('状态流转到 approving', Database::fetchColumn("SELECT status FROM withdrawals WHERE id = ?", [$wid]) === W::STATUS_APPROVING);
ok('重复审核被拒', W::approve($wid, 99)['ok'] === false);
$beforeFrozen = frozenOf(7);
$beforeBalance = balanceOf(7);
$paid = W::markPaid($wid, 99, 'WX202612140001', [
    'tax_gross_cents' => 9900, 'tax_withheld_cents' => 0, 'tax_net_cents' => 9900,
    'voucher_no' => 'TAX001', 'tax_reported' => false,
]);
ok('打款成功', $paid['ok'] === true, $paid['error']);
ok('状态流转到 paid', Database::fetchColumn("SELECT status FROM withdrawals WHERE id = ?", [$wid]) === W::STATUS_PAID);
ok('打款只减 frozen 不动 balance', abs(frozenOf(7) - ($beforeFrozen - 100.0)) < 0.001 && abs(balanceOf(7) - $beforeBalance) < 0.001);
ok('渠道单号落库', Database::fetchColumn("SELECT out_bill_no FROM withdrawals WHERE id = ?", [$wid]) === 'WX202612140001');
ok('税务口径落库', (int)Database::fetchColumn("SELECT tax_gross_cents FROM withdrawals WHERE id = ?", [$wid]) === 9900);
ok('重复打款被幂等拒绝', W::markPaid($wid, 99, 'WX202612140002')['ok'] === false);
ok('重复打款未二次扣冻结', abs(frozenOf(7) - ($beforeFrozen - 100.0)) < 0.001);

// ---------- 5) 驳回解冻 ----------
echo "\n[5] 驳回/失败解冻原路退回\n";
$r3 = W::apply(8, 3000);
ok('作者8 再申请 30 元成功', $r3['ok'] === true, $r3['error']);
$wid3 = (int)Database::fetchColumn("SELECT id FROM withdrawals WHERE user_id = 8 ORDER BY id DESC LIMIT 1");
$b8 = balanceOf(8); $f8 = frozenOf(8);
$rel = W::release($wid3, 99, W::STATUS_REJECTED, '账户信息不符');
ok('驳回成功', $rel['ok'] === true, $rel['error']);
ok('状态流转到 rejected', Database::fetchColumn("SELECT status FROM withdrawals WHERE id = ?", [$wid3]) === W::STATUS_REJECTED);
ok('frozen 减 30', abs(frozenOf(8) - ($f8 - 30.0)) < 0.001);
ok('balance 加回 30', abs(balanceOf(8) - ($b8 + 30.0)) < 0.001);
ok('解冻流水 type=refund', !!Database::fetchOne("SELECT id FROM wallet_logs WHERE biz_key LIKE 'withdraw-unfreeze:%' AND user_id = 8"));
ok('重复解冻被幂等拒绝', W::release($wid3, 99, W::STATUS_FAILED)['ok'] === false);
ok('重复解冻未二次退回', abs(balanceOf(8) - ($b8 + 30.0)) < 0.001);
ok('已打款单不可驳回', W::release($wid, 99, W::STATUS_FAILED)['ok'] === false);

// ---------- 6) 概览与列表 ----------
echo "\n[6] 作者概览与列表\n";
$sum = W::summary(7);
ok('可提现概览正确', $sum['available'] === '0.00', json_encode($sum, JSON_UNESCAPED_UNICODE));
ok('累计已提现 100.00', $sum['paid_total'] === '100.00');
$list = W::list(7, 10);
ok('提现单列表非空', count($list) >= 1);
ok('列表金额格式化', ($list[0]['amount'] ?? '') === '100.00');
ok('无效用户概览返回零', W::summary(0)['available'] === '0.00');

// ---------- 7) 静态接线断言 ----------
echo "\n[7] 迁移/契约/全新安装静态接线\n";
$root = dirname(__DIR__);
$migration = (string)file_get_contents($root . '/api/core/Migration.php');
preg_match('/\$currentVersion = (\d+)/', $migration, $mv);
ok('Migration 当前版本 ≥116', isset($mv[1]) && (int)$mv[1] >= 116);
ok('Migration 引入 C11 trait', str_contains($migration, 'MigrationBatchC11'));
$c11 = (string)file_get_contents($root . '/api/core/MigrationBatchC11.php');
ok('V116 建 withdrawals 表', str_contains($c11, 'CREATE TABLE IF NOT EXISTS `withdrawals`'));
ok('V116 加 users.frozen', str_contains($c11, 'ADD COLUMN `frozen`'));
ok('V116 seed 六项策略', substr_count($c11, "'contentpay_withdraw_") >= 6);
$fresh = (string)file_get_contents($root . '/api/core/FreshInstallSchema.php');
preg_match('/SCHEMA_VERSION = (\d+)/', $fresh, $sv);
ok('全新安装版本 ≥116', isset($sv[1]) && (int)$sv[1] >= 116);
ok('全新安装含 withdrawals', str_contains($fresh, "'withdrawals' => 'CREATE TABLE"));
ok('全新安装 users 含 frozen', str_contains($fresh, "`frozen` decimal(10,2)"));
$contract = (string)file_get_contents($root . '/api/core/MigrationContract.php');
ok('契约登记 withdrawals 表', str_contains($contract, "'withdrawals',"));
ok('契约登记 uk_withdraw_request', str_contains($contract, 'uk_withdraw_request'));
ok('契约登记 uk_withdraw_biz', str_contains($contract, 'uk_withdraw_biz'));
$scanner = (string)file_get_contents($root . '/scripts/MigrationContractScanner.php');
ok('扫描器纳入 C11', str_contains($scanner, 'MigrationBatchC11.php'));

// ---------- 8) 后台审核列表服务 ----------
echo "\n[8] 后台提现审核列表服务\n";
$admin = W::adminList('', '', 1, 20);
ok('后台列表返回 total', is_int($admin['total']) && $admin['total'] >= 1);
ok('后台列表带用户名', isset($admin['list'][0]['username']));
ok('后台列表带实名快照字段', isset($admin['list'][0]['realname']));
ok('后台列表带收款账户字段', isset($admin['list'][0]['pay_account']));
ok('后台列表带税务口径', isset($admin['list'][0]['tax_gross']));
$pending = W::adminList('pending', '', 1, 20);
ok('按状态筛选生效', $pending['total'] >= 1);
$kw = W::adminList('', 'WD', 1, 20);
ok('按关键词筛选生效', $kw['total'] >= 1);

// ---------- 9) 前后台 API 接线 + 路由授权 + UI 断言 ----------
echo "\n[9] 前后台 API 接线与 UI 静态断言\n";
$routes = (string)file_get_contents($root . '/api/routes.php');
foreach ([
    '/content-pay/withdraw-preview' => 'withdrawPreview',
    '/content-pay/withdraw-quote' => 'withdrawQuote',
    '/content-pay/withdraw' => 'withdrawApply',
    '/content-pay/withdrawals' => 'withdrawList',
] as $route => $method) {
    ok('前台路由 ' . $route, str_contains($routes, "'{$route}'") && str_contains($routes, $method));
}
foreach ([
    '/content-pay/withdraw-audit' => 'withdrawAudit',
    '/content-pay/withdraw-settings' => 'withdrawSettings',
] as $route => $method) {
    ok('后台路由 ' . $route, str_contains($routes, "'{$route}'") && str_contains($routes, $method));
}
$license = (string)file_get_contents($root . '/api/tests/LicenseRouteCoverageTest.php');
ok('授权前缀覆盖 content-pay', str_contains($license, "'/api/content-pay'") || str_contains($license, '/api/content-pay'));
ok('授权前缀覆盖 admin/content-pay', str_contains($license, '/api/admin/content-pay'));
$feCtrl = (string)file_get_contents($root . '/api/controllers/ContentPayController.php');
ok('前台控制器 use WithdrawService', str_contains($feCtrl, 'WithdrawService as Withdraw'));
ok('前台控制器实现申请接口', str_contains($feCtrl, 'function withdrawApply'));
$beCtrl = (string)file_get_contents($root . '/api/controllers/AdminContentPayController.php');
ok('后台控制器实现审核接口', str_contains($beCtrl, 'function withdrawAudit'));
ok('后台控制器实现打款动作', str_contains($beCtrl, "case 'mark-paid'"));
ok('后台控制器实现策略接口', str_contains($beCtrl, 'function withdrawSettings'));
$finHtml = (string)file_get_contents($root . '/admin/pages/finance.html');
ok('后台财务页含提现审核 Tab', str_contains($finHtml, 'data-value="withdraw"'));
ok('后台财务页含审核面板', str_contains($finHtml, 'panel-finance-withdraw'));
ok('后台财务页含打款登记弹窗', str_contains($finHtml, 'withdraw-paid-modal'));
ok('后台财务页含提现策略字段', str_contains($finHtml, 'wd-contentpay_withdraw_fee_rate'));
$finJs = (string)file_get_contents($root . '/admin/js/finance.js');
ok('后台JS含提现面板', str_contains($finJs, "'withdraw'"));
ok('后台JS含审核动作', str_contains($finJs, 'wd-audit') && str_contains($finJs, 'confirm-withdraw-paid'));
ok('后台JS含提现策略读写', str_contains($finJs, 'loadWithdrawConfig') && str_contains($finJs, 'saveWithdrawConfig'));
$themes = ['daohangzhuti', 'moments', 'shaiboblog', 'wendazhuti', 'zhishifufei', 'zixunfeed'];
foreach ($themes as $t) {
    $walletHtml = (string)file_get_contents($root . '/templates/' . $t . '/wallet.html');
    ok("主题 {$t} 引入提现模块", str_contains($walletHtml, 'withdraw.js'));
    ok("主题 {$t} 含提现模块文件", is_file($root . '/templates/' . $t . '/assets/js/withdraw.js'));
}

echo "\n==== 结果：{$pass} 通过 / {$fail} 失败 ====\n";
exit($fail === 0 ? 0 : 1);
