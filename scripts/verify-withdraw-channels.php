<?php
/**
 * 内容付费三期「打款通道适配层」独立验证脚本（无需 PHPUnit / 真实 MySQL / 真实通道请求）
 *
 * 覆盖：三通道注册表与接口、凭证就绪门禁与回退、实际打款额口径、签名链路可验证性、
 *       在线通道前置校验（不发真实请求）、手动通道打款状态机、收款账户明文的落库与输出隔离、
 *       通道调用审计，以及迁移/契约/路由/前后台 UI 的静态接线断言。
 *
 * 用法：php scripts/verify-withdraw-channels.php
 */
declare(strict_types=1);

require_once __DIR__ . '/../api/core/AutoLoader.php';
\Hublog\Core\AutoLoader::register();

use Hublog\Core\WithdrawService as W;
use Hublog\Core\WithdrawChannelRegistry as R;
use Hublog\Core\WithdrawChannelInterface;
use Hublog\Core\PaymentGateway;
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

function frozenOf(int $uid): float
{
    return (float)Database::fetchColumn("SELECT frozen FROM users WHERE id = ?", [$uid]);
}

// ---------- SQLite 内存库（含 V117 新增列） ----------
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

$pdo->exec("INSERT INTO users (id,username,nickname,balance,frozen,realname_verified,status) VALUES
  (7,'author7','作者七',100.00,0,1,1), (8,'author8','作者八',50.00,0,0,1)");
$pdo->exec("INSERT INTO realname_records (user_id,real_name_masked,id_card_masked,status,provider,verified_at)
  VALUES (7,'张*','3****************7','verified','aliyun_market','2026-01-01 00:00:00')");
foreach ([
    'contentpay_withdraw_fee_rate' => '1',
    'contentpay_withdraw_min_cents' => '1000',
    'contentpay_withdraw_daily_limit_cents' => '500000',
    'contentpay_withdraw_realname_required' => '0',
    'contentpay_withdraw_channel' => 'manual',
    'contentpay_withdraw_tax_voucher_required' => '0',
    'contentpay_withdraw_wxpay_enabled' => '0',
    'contentpay_withdraw_alipay_enabled' => '0',
    'contentpay_withdraw_wxpay_scene_id' => '',
    'contentpay_withdraw_alipay_identity_type' => 'ALIPAY_LOGON_ID',
] as $k => $v) {
    $pdo->exec("INSERT INTO settings (`key`,`value`) VALUES ('{$k}','{$v}')");
}

$ref = new ReflectionProperty(Database::class, 'instance');
$ref->setAccessible(true);
$ref->setValue(null, $pdo);

echo "\n==== 1. 注册表与接口 ====\n";
$all = R::all();
ok('注册三个通道', array_keys($all) === ['manual', 'wxpay', 'alipay']);
ok('三通道均实现接口', count(array_filter($all, static fn($c) => $c instanceof WithdrawChannelInterface)) === 3);
ok('manual 展示名正确', str_contains($all['manual']->label(), '手动'));
ok('get 返回指定通道', R::get('wxpay')?->name() === 'wxpay');
ok('未知通道返回 null', R::get('unknown') === null);

echo "\n==== 2. 凭证就绪门禁与回退 ====\n";
$empty = R::settings();
ok('手动通道恒就绪', $all['manual']->readiness($empty)['ready'] === true);
$wx = $all['wxpay']->readiness($empty);
ok('缺凭证时微信转账未就绪', $wx['ready'] === false && count($wx['missing']) >= 2);
$ali = $all['alipay']->readiness($empty);
ok('缺凭证时支付宝转账未就绪', $ali['ready'] === false && count($ali['missing']) >= 2);
ok('未就绪通道回退手动', R::resolve('wxpay', $empty) === 'manual');
ok('手动通道解析为手动', R::resolve('manual', $empty) === 'manual');
$status = R::status($empty);
ok('状态列表含三通道且带缺失项', count($status) === 3 && $status[1]['missing'] !== []);

// 测试专用 RSA 私钥（仅本地验证签名链路，不向真实通道发请求，不涉及任何真实资金）
$testPrivate = <<<'PEM'
-----BEGIN PRIVATE KEY-----
MIIEvQIBADANBgkqhkiG9w0BAQEFAASCBKcwggSjAgEAAoIBAQDlPcBwTZV+7nwB
H/e59CbW97jtHT8Zc18NrqjnIojn92ULqAuLIk3LT3Iv3AE+48dPj2eFsOHAwVer
3iVEF/DyotgZHjueJFYOGP1qVm92yDjP3P6mrAyMtaneDs85vOOcyxkeB2dhmFTW
RSlyDGzkKP/kg0QtINtZoC2WvDPjokt5sNiiGEUqIXn/vyec530QeimC9WWJ2cLi
qYYVd8dRBcBZsc3xVxMe+e4AZVVJSRyB8cuUW4Neu9WKN4eVr1ByqTga6q7AuBuM
IQfgn+LvO1nNGNbbeA76g6OTxDypdWD01l26FRUWKPotS8qRw3e9eFx3k+xMErw9
ijjXg0gjAgMBAAECggEAK5yX48Wez0snpD8krefZC8SNFe8edgUQ7FVyJKbZTOgv
/Qu3Rnz8N9Whb6F3SzOiU2yA0VpZWIZv226jwFSdrkt0uTKbPPbEuGHgtD5Fbl+h
D0qH18WbjZlx+6Dto5pf4xBwctoNvO9yFGGMBPqALNfv9tVSPxOlJ2PlyGt9o6x8
aYTZbLp+SMpdcdkrG+jdrFj15r+GsKLtJOGAX4ZmCMALEQYZ0ZuRJ351QkwTl7vx
19ucDao/ZlHVPpF1nw2eFvh+pJSCB1lr1drztQ0fSSn1QRoP9qzR0BgCk3m6rGaP
uzEgvxRVsS6/KIQj7QSSaammCq/cP3PCF0Ztd+WCYQKBgQD0lAV0ZdusDtpYvI83
dRXhJsGo5MZUFAfCKMF+NKXriR5TZUV6XHNmjzou48qUddzfsWq2NjQwVyFwTd7z
vRTennE73mwBydxSqdvTpi18Aian3jExeohoy235q9JEao7K56ijp1c/eJoUCt27
al8bob/RuhxQuFZzoC9mzqwaNQKBgQDv8l+wa3aaMF869v+1PvrjV2SE5Qhv/SNG
dXADQgFMPBNeelqHKlaEgFEE/TQNNf0VO1lrvh3bhL6KrctkSDvjpkE7nmlZr+jH
LIp9aAMbz+Yo4IvNcW2gf4jrdN/bX89CKRXUBakfLEqkR/pUHpgICwwTEcajjs67
NMrUsnXj9wKBgD60HFnlK1aHUE9juEv9hqh8qTXFwVsY74xFqqXSlZ83PkEfO5rN
TQDEQ6R13iAFv6TR9YvVhbfG/tmt/TT8CvewI1O4CHTE7el7htJSTmL2ojZzbqVC
xuonDYDvHi9QKl+22LNsWZ/6KXZt+r7r3IpXA7ifQFcpi3CFZuGypsjpAoGBAJr5
GASB4+BCTb9vuEf/nVsoHqwWoRRzkkz3nJj+EIiEZJ4ouD+EgMyjc7CdOPkvXX5R
Drgf2njli4tWJH9oiAXIY2l2LuTWUKoTgn7sptVXuXe9T44pLHz04iHxIoQ1pU89
6fM+lLSljq/8LRoXiGnpeKr4WCtbGPqgZkBp4uqRAoGAJX3nsFnqqmarELDoLhkE
cj1gsbgAJu9D3xuBq60YKZ1J+b2jRmnsKuw+lIiXJAs6u2MtiyKc6Ml86kQyYDuH
rHFKZUlZ2LtKTDxQUh9CJ/6llMkaQv7i+oMp0AHYIEFuSubXMDo/cCbSfUge7RxC
68FLvP2AmxqOklBl101Nkac=
-----END PRIVATE KEY-----
PEM;
foreach ([
    'pay_wxpay_enabled' => '1', 'wxpay_appid' => 'wxtest', 'wxpay_mchid' => '1234567890',
    'wxpay_serial_no' => 'SERIAL001', 'wxpay_private_key' => $testPrivate,
    'wxpay_api_v3_key' => '0123456789abcdef0123456789abcdef',
    'contentpay_withdraw_wxpay_enabled' => '1', 'contentpay_withdraw_wxpay_scene_id' => '1005',
    'pay_alipay_enabled' => '1', 'alipay_appid' => '2021000000000000',
    'alipay_private_key' => $testPrivate, 'alipay_public_key' => 'PUBKEY',
    'contentpay_withdraw_alipay_enabled' => '1',
] as $k => $v) {
    setCfg($k, $v);
}
$withCred = R::settings();
ok('凭证齐全后微信转账就绪', $all['wxpay']->readiness($withCred)['ready'] === true,
    json_encode($all['wxpay']->readiness($withCred), JSON_UNESCAPED_UNICODE));
ok('凭证齐全后支付宝转账就绪', $all['alipay']->readiness($withCred)['ready'] === true);
ok('就绪通道不再回退', R::resolve('wxpay', $withCred) === 'wxpay');

echo "\n==== 3. 实际打款额口径 ====\n";
$row = ['amount_cents' => 10000, 'actual_cents' => 9900];
ok('无税务口径时按到账额', R::payCents($row, []) === 9900);
ok('有税后额时按税后额', R::payCents($row, ['tax_net_cents' => 9800]) === 9800);
ok('打款额不超申请额', R::payCents($row, ['tax_net_cents' => 20000]) === 10000);

echo "\n==== 4. 签名链路（不发起真实请求） ====\n";
$msg = "POST\n/v3/fund-app/mch-transfer/transfer-bills\n1700000000\nnonce\n{}\n";
$sig = PaymentGateway::rsaSign($msg, $testPrivate);
$details = openssl_pkey_get_details(openssl_pkey_get_private($testPrivate));
ok('RSA-SHA256 签名可被公钥验证', openssl_verify($msg, base64_decode($sig), $details['key'], OPENSSL_ALGO_SHA256) === 1);
ok('签名为 base64 文本', base64_decode($sig, true) !== false);
$plain = PaymentGateway::buildPlainQuery(['b' => '2', 'a' => '1', 'c' => '']);
ok('支付宝待签串按字典序且跳过空值', $plain === 'a=1&b=2', $plain);
ok('nonce 为随机十六进制', preg_match('/^[0-9a-f]{32}$/', PaymentGateway::nonce()) === 1);

echo "\n==== 5. 在线通道前置校验（缺收款标识即失败，不触网） ====\n";
$wctx = ['request_no' => 'WD00000001', 'pay_cents' => 1000, 'pay_account' => [],
         'remark' => 'test', 'settings' => $withCred];
$wr = $all['wxpay']->transfer($wctx);
ok('微信转账缺 openid 被拒', $wr['ok'] === false && str_contains($wr['error'], 'openid'));
$actx = ['request_no' => 'WD00000001', 'pay_cents' => 1000, 'pay_account' => [],
         'remark' => 'test', 'settings' => $withCred];
$ar = $all['alipay']->transfer($actx);
ok('支付宝转账缺账号被拒', $ar['ok'] === false && str_contains($ar['error'], '支付宝账号'));
$wnoready = $all['wxpay']->transfer(['request_no' => 'WD1', 'pay_cents' => 100,
    'pay_account' => ['openid' => 'oTEST'], 'settings' => $empty]);
ok('微信未就绪时拒绝发起', $wnoready['ok'] === false && str_contains($wnoready['error'], '未就绪'));
$badNo = $all['wxpay']->transfer(['request_no' => str_repeat('X', 40), 'pay_cents' => 100,
    'pay_account' => ['openid' => 'oTEST'], 'settings' => $withCred]);
ok('超长单号被拒', $badNo['ok'] === false && str_contains($badNo['error'], '单号'));

echo "\n==== 6. 收款账户落库与申请校验 ====\n";
// 开微信通道后申请：必须提供 openid
$ap = W::apply(7, 5000, ['channel' => 'wxpay', 'account_masked' => 'o***TEST', 'pay_account' => ['openid' => 'oTEST123456']]);
ok('在线通道申请成功', $ap['ok'] === true, $ap['error']);
$stored = Database::fetchOne("SELECT pay_account, channel_status, pay_channel FROM withdrawals WHERE request_no = ?",
    [$ap['withdrawal']['request_no'] ?? '']);
ok('收款标识明文已落库', str_contains((string)($stored['pay_account'] ?? ''), 'oTEST123456'));
ok('通道状态字段可写', array_key_exists('channel_status', $stored ?? []));
ok('申请返回不含明文收款标识', !str_contains(json_encode($ap, JSON_UNESCAPED_UNICODE), 'oTEST123456'));
$list = W::list(7, 10);
ok('前台列表不泄露明文', !str_contains(json_encode($list, JSON_UNESCAPED_UNICODE), 'oTEST123456'));
$admin = W::adminList('', '', 1, 20);
ok('后台列表不泄露明文', !str_contains(json_encode($admin, JSON_UNESCAPED_UNICODE), 'oTEST123456'));
ok('后台列表带通道状态字段', array_key_exists('channel_status', $admin['list'][0] ?? []));
$noPayee = W::apply(7, 5000, ['channel' => 'wxpay', 'account_masked' => '备注']);
ok('在线通道缺收款标识时申请被拒', $noPayee['ok'] === false && str_contains($noPayee['error'], '收款账号'));

echo "\n==== 7. 手动通道打款状态机 ====\n";
$mp = W::apply(8, 2000, ['channel' => 'manual', 'account_masked' => '银行 / 尾号8888']);
ok('手动通道申请成功', $mp['ok'] === true, $mp['error']);
$mid = (int)($mp['withdrawal']['id'] ?? 0);
$beforeFrozen = frozenOf(8);
ok('申请后冻结 20 元', abs($beforeFrozen - 20.0) < 0.001, (string)$beforeFrozen);
$appr = W::approve($mid, 1, '同意');
ok('审核通过', $appr['ok'] === true, $appr['error']);
$paid = W::payViaChannel($mid, 1, ['out_bill_no' => 'BANK20260001']);
ok('通道打款完成（手动通道）', $paid['ok'] === true, $paid['error']);
ok('打款后状态为 paid', ($paid['withdrawal']['status'] ?? '') === 'paid');
ok('打款只减 frozen 不动 balance', abs(frozenOf(8) - ($beforeFrozen - 20.0)) < 0.001);
ok('通道单号已落库', (string)Database::fetchColumn("SELECT out_bill_no FROM withdrawals WHERE id = ?", [$mid]) === 'BANK20260001');
ok('通道状态记为 manual', (string)Database::fetchColumn("SELECT channel_status FROM withdrawals WHERE id = ?", [$mid]) === 'manual');
$dbl = W::payViaChannel($mid, 1, []);
ok('重复打款被状态守卫拒绝', $dbl['ok'] === false);
$audits = (int)Database::fetchColumn("SELECT COUNT(*) FROM admin_audit_logs WHERE action = 'withdraw.channel.transfer'");
ok('通道调用已审计', $audits >= 1);
$sync = W::syncChannelStatus($mid, 1);
ok('已打款单同步状态幂等', $sync['ok'] === true && $sync['synced'] === false);

echo "\n==== 8. 迁移 / 契约 / 接线静态断言 ====\n";
$root = dirname(__DIR__);
$migration = (string)file_get_contents($root . '/api/core/Migration.php');
ok('迁移版本升至 117', str_contains($migration, '$currentVersion = 117'));
ok('注册 C12 批次', str_contains($migration, 'MigrationBatchC12'));
$c12 = (string)file_get_contents($root . '/api/core/MigrationBatchC12.php');
ok('C12 含三个新列', str_contains($c12, 'channel_status') && str_contains($c12, 'pay_account') && str_contains($c12, 'channel_response'));
$schema = (string)file_get_contents($root . '/api/core/FreshInstallSchema.php');
ok('全新安装版本 117', str_contains($schema, 'SCHEMA_VERSION = 117'));
ok('全新安装含通道字段', str_contains($schema, '`channel_status`') && str_contains($schema, '`pay_account`'));
$contract = (string)file_get_contents($root . '/api/core/MigrationContract.php');
ok('契约哨兵含新列', str_contains($contract, "['withdrawals', 'channel_status']"));
$scanner = (string)file_get_contents($root . '/scripts/MigrationContractScanner.php');
ok('扫描器纳入 C12', str_contains($scanner, 'MigrationBatchC12.php'));
$routes = (string)file_get_contents($root . '/api/routes.php');
ok('后台通道审核动作沿用已授权前缀', str_contains($routes, "'/content-pay/withdraw-audit'")
    && str_contains($routes, 'AdminContentPayController::class, \'withdrawAudit\''));
$adminJs = (string)file_get_contents($root . '/admin/js/finance.js');
ok('后台有通道打款动作', str_contains($adminJs, 'wd-channel-pay') && str_contains($adminJs, 'channel-pay'));
ok('后台有同步状态动作', str_contains($adminJs, 'wd-channel-sync'));
$adminHtml = (string)file_get_contents($root . '/admin/pages/finance.html');
ok('后台有通道配置卡片', str_contains($adminHtml, 'contentpay_withdraw_wxpay_scene_id')
    && str_contains($adminHtml, 'withdraw-channel-status'));
$front = (string)file_get_contents($root . '/templates/moments/assets/js/withdraw.js');
ok('前台提交收款标识', str_contains($front, 'pay_account') && str_contains($front, 'wd-channel'));
$themes = ['daohangzhuti', 'moments', 'shaiboblog', 'wendazhuti', 'zhishifufei', 'zixunfeed'];
$allLinked = true;
foreach ($themes as $t) {
    $html = (string)file_get_contents($root . '/templates/' . $t . '/wallet.html');
    $js = (string)file_get_contents($root . '/templates/' . $t . '/assets/js/withdraw.js');
    if (!str_contains($html, 'withdraw.js') || !str_contains($js, 'pay_account')) {
        $allLinked = false;
    }
}
ok('六主题均接入新版提现模块', $allLinked);

echo "\n==== 结果：{$pass} 通过 / {$fail} 失败 ====\n";
exit($fail === 0 ? 0 : 1);
