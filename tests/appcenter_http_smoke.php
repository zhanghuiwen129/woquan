<?php
/**
 * 应用中心 agent · 路由/鉴权/控制器 全链路 CLI 冒烟
 *
 * 用真实 MySQL + 真实 admin JWT，经 Router::dispatch 调用应用中心只读端点，
 * 验证：路由注册正确、admin 鉴权链通过、控制器可调用、响应包络正常。
 * 不写数据库、不安装扩展（安装逻辑已在 appcenter_agent_probe.php 覆盖）。
 *
 * 运行：php tests/appcenter_http_smoke.php
 */

declare(strict_types=1);

$root = dirname(__DIR__);
require $root . '/api/core/AutoLoader.php';
\Hublog\Core\AutoLoader::register();
require $root . '/config.php';

use Hublog\Core\Auth;
use Hublog\Core\Database;
use Hublog\Core\Request;
use Hublog\Core\Response;
use Hublog\Core\Router;

$pass = 0;
$fail = 0;
function ok(string $name, bool $cond, string $detail = ''): void
{
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  {$name}\n"; }
    else { $fail++; echo "  FAIL  {$name}" . ($detail ? "  [{$detail}]" : '') . "\n"; }
}

// 真实 admin
$admin = Database::fetchOne("SELECT id, username, nickname, role, status, token_version FROM users WHERE role = 'admin' AND status = 1 LIMIT 1");
if (!$admin) {
    echo "SKIP: 无可用管理员账号\n";
    exit(0);
}
$token = Auth::generateToken($admin);

/** 模拟一次 dispatch：woquan 的 Request 从全局读，故注入 $_SERVER/$_GET 后新建。 */
function dispatch(string $method, string $path, array $params = [], string $token = ''): Response
{
    $_SERVER['REQUEST_METHOD'] = $method;
    $_SERVER['REQUEST_URI'] = $path;
    $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
    if ($token !== '') {
        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $token;
    } else {
        unset($_SERVER['HTTP_AUTHORIZATION']);
    }
    $_GET = $method === 'GET' ? $params : [];
    $_POST = $method === 'GET' ? [] : $params;

    $router = new Router();
    require dirname(__DIR__) . '/api/routes.php';
    try {
        return $router->dispatch();
    } catch (\Hublog\Core\Exception\HublogException $e) {
        // 真实环境中由 api/index.php 统一转成错误响应，这里等价模拟
        return Response::error($e->getMessage(), $e->getCode() ?: 400);
    }
}

echo "\n=== 应用中心 agent HTTP 全链路冒烟 ===\n";

// 只读端点
$r = dispatch('GET', '/api/admin/appcenter/config', [], $token);
ok('config 200', $r->getCode() === 200, 'code=' . $r->getCode() . ' ' . substr($r->toJson(), 0, 160));

$r = dispatch('GET', '/api/admin/appcenter/installed', [], $token);
ok('installed 200', $r->getCode() === 200, 'code=' . $r->getCode() . ' ' . substr($r->toJson(), 0, 160));

$r = dispatch('GET', '/api/admin/appcenter/baselines', [], $token);
ok('baselines 200', $r->getCode() === 200, 'code=' . $r->getCode() . ' ' . substr($r->toJson(), 0, 160));

$r = dispatch('GET', '/api/admin/appcenter/apps', [], $token);
// apps 会连中心；未配置/连不上时应是业务错误(502)而非路由 404/401
ok('apps 路由可达（非404非401）', !in_array($r->getCode(), [404, 401], true), 'code=' . $r->getCode() . ' ' . substr($r->toJson(), 0, 160));

// 未带 token 应被鉴权拦截
$r = dispatch('GET', '/api/admin/appcenter/config', [], '');
ok('未登录被拦截', in_array($r->getCode(), [401, 403], true), 'code=' . $r->getCode());

echo "\n结果：PASS {$pass} / FAIL {$fail}\n";
exit($fail === 0 ? 0 : 1);
