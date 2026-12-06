<?php
/**
 * 应用中心 · 站点端 agent 端到端探针
 *
 * 无 MySQL 依赖（SQLite 内存库 + 临时目录），覆盖：
 *  1. 签名算法与应用中心字节级一致
 *  2. 配置读写（settings 表）
 *  3. 安装器：造 AppCenter 格式插件包 → 部署 → 验证 Hublog 适配（命名空间/init/docblock）
 *  4. 安装记录 + 完整性基线 + 篡改检测 + 卸载
 *
 * 运行：php tests/appcenter_agent_probe.php
 */

declare(strict_types=1);

$root = dirname(__DIR__);
require $root . '/api/core/AutoLoader.php';
\Hublog\Core\AutoLoader::register();

use Hublog\Core\AppCenterClient;
use Hublog\Core\AppCenterInstaller;
use Hublog\Core\AppCenterStore;
use Hublog\Core\Database;

// 本探针回归「老请求 HMAC + 旧安装调用」，显式走 permissive 兼容分支；
// 生产默认已是 required，未定义此常量时无签名包会被拒绝。
if (!defined('APP_CENTER_SIGN_MODE')) {
    define('APP_CENTER_SIGN_MODE', 'permissive');
}

// ---------- 极简断言 ----------
$pass = 0;
$fail = 0;
function ok(string $name, bool $cond, string $detail = ''): void
{
    global $pass, $fail;
    if ($cond) {
        $pass++;
        echo "  PASS  {$name}\n";
    } else {
        $fail++;
        echo "  FAIL  {$name}" . ($detail !== '' ? "  [{$detail}]" : '') . "\n";
    }
}

/** 反射注入测试状态。 */
function setStatic(string $class, string $prop, mixed $value): void
{
    $r = new ReflectionProperty($class, $prop);
    $r->setAccessible(true);
    $r->setValue($value);
}

// ---------- 0. 准备隔离环境 ----------
$tmp = sys_get_temp_dir() . '/ac_agent_probe_' . bin2hex(random_bytes(5));
@mkdir($tmp . '/cache', 0775, true);
@mkdir($tmp . '/plugins', 0775, true);
@mkdir($tmp . '/templates', 0775, true);
AppCenterInstaller::setTestRoot($tmp);
AppCenterStore::setTestCacheDir($tmp . '/cache/');

// SQLite 内存库注入 Database::$instance
$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec('CREATE TABLE settings (id INTEGER PRIMARY KEY AUTOINCREMENT, `key` TEXT, `value` TEXT, created_at TEXT, updated_at TEXT)');
setStatic(Database::class, 'instance', $pdo);

// 清 settings 缓存
\Hublog\Core\Cache::delete('site_settings');

echo "\n=== 1. 签名算法一致性 ===\n";
function centerSign(string $secret, string $method, string $path, string $ts, string $nonce, array $params): string
{
    $norm = [];
    foreach ($params as $k => $v) {
        $norm[(string)$k] = is_scalar($v) ? (string)$v : (string)json_encode($v);
    }
    ksort($norm, SORT_STRING);
    $canonical = json_encode($norm, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}';
    $s = strtoupper($method) . "\n" . $path . "\n" . $ts . "\n" . $nonce . "\n" . hash('sha256', $canonical);
    return rtrim(strtr(base64_encode(hash_hmac('sha256', $s, $secret, true)), '+/', '-_'), '=');
}
$sigCases = [
    ['ss_abc123', 'GET', '/api/client/apps', '1700000000', 'nonce123456', []],
    ['ss_中文密钥', 'POST', '/api/client/check-updates', '1700000123', 'nonceabcdef', ['installed' => [['app_id' => 2, 'version' => '0.0.1']], 'z' => 1, 'a' => 'x']],
];
foreach ($sigCases as $i => $c) {
    [$sec, $m, $p, $ts, $n, $pr] = $c;
    ok("签名一致 case{$i}", centerSign($sec, $m, $p, $ts, $n, $pr) === AppCenterClient::sign($sec, $m, $p, $ts, $n, $pr));
}
// base64url 无 +/= 字符
$s = AppCenterClient::sign('sec', 'GET', '/p', '1', 'nonce12345678', []);
ok('签名为 base64url', preg_match('/^[A-Za-z0-9_-]+$/', $s) === 1, $s);

echo "\n=== 2. 配置读写 ===\n";
AppCenterStore::setApi('http://127.0.0.1:8080/api.php');
ok('保存 API 地址', AppCenterStore::config()['api'] === 'http://127.0.0.1:8080/api.php');
AppCenterStore::saveRegistration('sk_test123', 'ss_testsecret_abcdef', '测试站点');
$cfg = AppCenterStore::config();
ok('注册状态 registered', $cfg['registered'] === true);
ok('site_key 明文返回', $cfg['site_key'] === 'sk_test123');
ok('site_secret 掩码', strpos($cfg['site_secret_masked'], '****') !== false && strpos($cfg['site_secret_masked'], 'abcdef') === false, $cfg['site_secret_masked']);
$client = AppCenterStore::client();
ok('构造请求器', $client instanceof AppCenterClient);

echo "\n=== 3. 安装器：AppCenter 包 → Hublog 插件 ===\n";
// 造一个 AppCenter 格式插件包（zip）
$pkgDir = $tmp . '/pkg_src';
@mkdir($pkgDir . '/content-audit', 0775, true);
$manifest = [
    'name' => 'content-audit',
    'title' => '内容审核',
    'type' => 'plugin',
    'version' => '1.2.0',
    'description' => 'AI 内容审核插件',
    'author' => 'appcenter',
    'entry' => 'Plugin.php',
];
file_put_contents($pkgDir . '/content-audit/plugin.json', json_encode($manifest, JSON_UNESCAPED_UNICODE));
$pluginSrc = <<<'PHP'
<?php
namespace AppCenter\Extension\Plugin\ContentAudit;

use AppCenter\Services\HookEngine;

class Plugin
{
    public function boot(HookEngine $hooks): void
    {
        $hooks->on('post_created', [$this, 'onPost']);
    }

    public function onPost($post): void {}
}
PHP;
file_put_contents($pkgDir . '/content-audit/Plugin.php', $pluginSrc);
$zipPath = $tmp . '/content-audit.zip';
$zip = new ZipArchive();
$zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE);
$zip->addFile($pkgDir . '/content-audit/plugin.json', 'content-audit/plugin.json');
$zip->addFile($pkgDir . '/content-audit/Plugin.php', 'content-audit/Plugin.php');
$zip->close();
$zipBinary = file_get_contents($zipPath);
$declaredHash = hash('sha256', $zipBinary);

$app = ['id' => 42, 'slug' => 'content-audit', 'type' => 'plugin', 'title' => '内容审核', 'latest_version' => '1.2.0'];
try {
    $res = AppCenterInstaller::install($app, $zipBinary, $declaredHash);
    ok('安装成功返回', $res['slug'] === 'ContentAudit', json_encode($res, JSON_UNESCAPED_UNICODE));
    ok('部署目录正确', is_dir($tmp . '/plugins/ContentAudit'));
    $entry = $tmp . '/plugins/ContentAudit/Plugin.php';
    ok('入口文件存在', is_file($entry));
    $deployed = file_get_contents($entry);
    ok('命名空间已适配', strpos($deployed, 'namespace Hublog\\Plugin\\ContentAudit;') !== false);
    ok('无残留 AppCenter 命名空间', strpos($deployed, 'AppCenter\\Extension') === false);
    ok('boot 已转 init', preg_match('/function\s+init\s*\(/', $deployed) === 1 && strpos($deployed, 'function boot(') === false);
    ok('docblock @name 已注入', strpos($deployed, '@name 内容审核') !== false);
    ok('docblock @version 已注入', strpos($deployed, '@version 1.2.0') !== false);
    ok('HookEngine 已转 Hook', strpos($deployed, 'use Hublog\\Core\\Hook;') !== false && strpos($deployed, 'Hook::on(') !== false);
    ok('适配有 warnings 记录', is_array($res['warnings']) && count($res['warnings']) > 0);
    ok('基线已建立', ($res['baseline']['files'] ?? 0) >= 2, json_encode($res['baseline']));
    ok('安装记录已写', AppCenterStore::install('plugin', 'ContentAudit') !== null);
} catch (Throwable $e) {
    ok('安装成功返回', false, 'EXCEPTION: ' . $e->getMessage());
}

// sha256 不匹配应拒装
try {
    AppCenterInstaller::install($app, $zipBinary, str_repeat('0', 64));
    ok('sha256 不匹配拒装', false, '未抛异常');
} catch (\Hublog\Core\AppCenterClientException $e) {
    ok('sha256 不匹配拒装', strpos($e->getMessage(), 'sha256') !== false, $e->getMessage());
}

echo "\n=== 4. 完整性校验 ===\n";
$v = AppCenterStore::verifyBaseline('plugin', 'ContentAudit');
ok('未篡改状态 ok', $v['status'] === 'ok', json_encode($v, JSON_UNESCAPED_UNICODE));
// 篡改入口文件
file_put_contents($tmp . '/plugins/ContentAudit/Plugin.php', '<?php // tampered');
$v2 = AppCenterStore::verifyBaseline('plugin', 'ContentAudit');
ok('篡改后状态 tampered', $v2['status'] === 'tampered', json_encode($v2, JSON_UNESCAPED_UNICODE));
ok('检测到 modified', in_array('Plugin.php', $v2['modified'], true), json_encode($v2['modified']));
// 新增文件
file_put_contents($tmp . '/plugins/ContentAudit/evil.php', '<?php // evil');
$v3 = AppCenterStore::verifyBaseline('plugin', 'ContentAudit');
ok('检测到 added', in_array('evil.php', $v3['added'], true), json_encode($v3['added']));

echo "\n=== 5. 卸载 ===\n";
try {
    $u = AppCenterInstaller::uninstall('plugin', 'ContentAudit');
    ok('卸载返回 removed', $u['removed'] === true);
    ok('目录已删除', !is_dir($tmp . '/plugins/ContentAudit'));
    ok('安装记录已清', AppCenterStore::install('plugin', 'ContentAudit') === null);
    ok('基线已清', AppCenterStore::verifyBaseline('plugin', 'ContentAudit')['status'] === 'no_baseline');
    ok('卸载前有备份', !empty($u['backup']) && is_dir($u['backup']));
} catch (Throwable $e) {
    ok('卸载返回 removed', false, 'EXCEPTION: ' . $e->getMessage());
}

// ---------- 清理 ----------
AppCenterInstaller::removeTree($tmp);

echo "\n结果：PASS {$pass} / FAIL {$fail}\n";
exit($fail === 0 ? 0 : 1);
