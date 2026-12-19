<?php
/**
 * P0 回归验证：敏感配置空串保护 / 显式清空 / 授权合同 POST 路由 / API_BASE 子目录推导。
 *
 * 独立脚本，无需 PHPUnit 与真实 MySQL；用法：
 *   php scripts/verify-p0-settings-sensitive.php
 */

declare(strict_types=1);

require_once __DIR__ . '/../api/core/AutoLoader.php';
\Hublog\Core\AutoLoader::register();

use Hublog\Controllers\AdminSettingsController;
use Hublog\Core\Auth;
use Hublog\Core\Database;
use Hublog\Core\Request;

$pass = 0;
$fail = 0;

function ok(string $name, bool $cond, string $detail = ''): void
{
    global $pass, $fail;
    if ($cond) {
        $pass++;
        echo "  [OK]   {$name}\n";
    } else {
        $fail++;
        echo "  [FAIL] {$name}" . ($detail !== '' ? " — {$detail}" : '') . "\n";
    }
}

function src(string $path): string
{
    return (string)file_get_contents(__DIR__ . '/../' . $path);
}

echo "==== 1. 授权合同预览路由 ====\n";
$routes = src('api/routes.php');
ok('contract-preview 注册 POST 路由', strpos($routes, "\$router->post('/license/contract-preview'") !== false);
ok('contract-preview 保留 GET 兼容', strpos($routes, "\$router->get('/license/contract-preview'") !== false);

echo "\n==== 2. API_BASE 子目录推导 ====\n";
$coreJs = src('admin/js/core.js');
ok("改用 lastIndexOf('admin') 定位锚点", strpos($coreJs, "segments.lastIndexOf('admin')") !== false);
ok('移除「末段必须是 admin」的旧逻辑', strpos($coreJs, "segments[last] === 'admin'") === false);

echo "\n==== 3. 前端掩码回填接线 ====\n";
$financeJs = src('admin/js/finance.js');
$settingsJs = src('admin/js/settings.js');
ok('finance.js 引入 bindSensitiveField', strpos($financeJs, 'bindSensitiveField') !== false);
ok('finance.js 不再清空掩码输入框', strpos($financeJs, "startsWith('******HUBLOG_SENSITIVE_MASKED:') ? '' : v") === false);
ok('settings.js 不再清空高德掩码', strpos($settingsJs, "startsWith('******HUBLOG_SENSITIVE_MASKED:') ? '' : amapKey") === false);
ok('settings.js 短信字段不再跳过掩码', strpos($settingsJs, "!String(v).startsWith('******')") === false);
ok('settings.js 使用三态提交 helper', strpos($settingsJs, 'sensitiveSubmitValue') !== false);

echo "\n==== 4. 后端敏感键三态写入 ====\n";
$pdo = new PDO('sqlite::memory:', null, null, [
    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$pdo->exec('CREATE TABLE `settings` (
    `id` INTEGER PRIMARY KEY AUTOINCREMENT,
    `key` TEXT NOT NULL UNIQUE,
    `value` TEXT DEFAULT NULL,
    `created_at` TEXT DEFAULT NULL,
    `updated_at` TEXT DEFAULT NULL
)');
$dbProp = new ReflectionProperty(Database::class, 'instance');
$dbProp->setAccessible(true);
$dbProp->setValue(null, $pdo);

$controller = new class extends AdminSettingsController {
    protected function requireAdmin(Request $request): array
    {
        return ['id' => 1, 'role' => 'admin', 'username' => 'ops'];
    }
};

function callSettings(AdminSettingsController $controller, string $method, array $post = []): array
{
    $_SERVER['REQUEST_METHOD'] = $method;
    $_GET = [];
    $_POST = $post;
    Auth::clear();
    $decoded = json_decode($controller->settings(new Request())->toJson(), true);
    if (!is_array($decoded) || ($decoded['code'] ?? 0) !== 200) {
        throw new RuntimeException('settings() 返回异常: ' . json_encode($decoded, JSON_UNESCAPED_UNICODE));
    }
    return $decoded['data'] ?? [];
}

function storedValue(PDO $pdo, string $key): ?string
{
    $stmt = $pdo->prepare('SELECT `value` FROM settings WHERE `key` = ?');
    $stmt->execute([$key]);
    $raw = $stmt->fetchColumn();
    return $raw === false ? null : (string)$raw;
}

function seedSetting(PDO $pdo, string $key, string $value): void
{
    $stmt = $pdo->prepare('INSERT OR REPLACE INTO settings(`key`, `value`) VALUES(?, ?)');
    $stmt->execute([$key, $value]);
}

seedSetting($pdo, 'wxpay_private_key', 'CANARY_WXPAY_PRIVATE');
seedSetting($pdo, 'wxpay_api_v3_key', 'CANARY_WXPAY_V3');
seedSetting($pdo, 'alipay_private_key', 'CANARY_ALIPAY_PRIVATE');
seedSetting($pdo, 'amap_web_key', 'CANARY_AMAP');
seedSetting($pdo, 'sms_aliyun_access_key_secret', 'CANARY_SMS');

$get = callSettings($controller, 'GET');
ok('GET 下发敏感键名清单', is_array($get['_sensitive_keys'] ?? null) && in_array('wxpay_private_key', $get['_sensitive_keys'], true));
ok('GET 响应不含明文密钥', strpos(json_encode($get, JSON_UNESCAPED_UNICODE), 'CANARY_') === false);

callSettings($controller, 'PUT', [
    'wxpay_private_key'            => '',
    'wxpay_api_v3_key'             => '   ',
    'amap_web_key'                 => '',
    'sms_aliyun_access_key_secret' => '',
]);
ok('空串不清空 wxpay 私钥', storedValue($pdo, 'wxpay_private_key') === 'CANARY_WXPAY_PRIVATE');
ok('纯空白不清空 APIv3 密钥', storedValue($pdo, 'wxpay_api_v3_key') === 'CANARY_WXPAY_V3');
ok('空串不清空高德 Key', storedValue($pdo, 'amap_web_key') === 'CANARY_AMAP');
ok('空串不清空短信密钥', storedValue($pdo, 'sms_aliyun_access_key_secret') === 'CANARY_SMS');

callSettings($controller, 'PUT', [
    'wxpay_private_key' => AdminSettingsController::maskedValue('wxpay_private_key'),
]);
ok('掩码占位串不覆盖原值', storedValue($pdo, 'wxpay_private_key') === 'CANARY_WXPAY_PRIVATE');

callSettings($controller, 'PUT', [
    'wxpay_private_key' => AdminSettingsController::clearValue('wxpay_private_key'),
]);
ok('显式清空串真正写空', storedValue($pdo, 'wxpay_private_key') === '');
ok('清空单个键不波及其它密钥', storedValue($pdo, 'alipay_private_key') === 'CANARY_ALIPAY_PRIVATE');

echo "\n==== 结果：{$pass} 通过 / {$fail} 失败 ====\n";
exit($fail > 0 ? 1 : 0);
