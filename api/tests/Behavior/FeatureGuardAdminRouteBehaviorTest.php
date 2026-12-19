<?php
/**
 * 运行期功能守卫 · 后台模块路由覆盖行为测试
 *
 * 根因：FeatureGuardMiddleware 原先整段豁免 /api/admin/，导致归属可关模块的
 * 后台接口（22 条 /api/admin/content-pay/*）在模块关闭时仍可直接调用，
 * 「关闭模块」只隐藏了菜单而没关住接口。
 *
 * 本测试从真实 routes.php 动态取全部后台模块路由逐条断言零遗漏，同时锁死
 * 两类必要的保底豁免：
 *   1. 支付异步回调 /api/pay/notify/*（不打断已付款订单结算，防掉单）；
 *   2. 后台骨架与设置入口（可改回模块开关，绝不能自锁）。
 */

declare(strict_types=1);

namespace Hublog\Tests\Behavior;

use Hublog\Core\Cache;
use Hublog\Core\FeatureFlags;
use Hublog\Core\Request;
use Hublog\Middleware\FeatureGuardMiddleware;

final class FeatureGuardAdminRouteBehaviorTest extends BehaviorTestCase
{
    private function setGuard(string $mode, int $contentpay): void
    {
        $pdo = $this->pdo();
        $pdo->prepare('DELETE FROM `settings` WHERE `key` IN (?, ?)')
            ->execute(['feature_guard_mode', 'module_flags']);
        $stmt = $pdo->prepare('INSERT INTO `settings` (`key`, `value`) VALUES (?, ?)');
        $stmt->execute(['feature_guard_mode', $mode]);
        $stmt->execute(['module_flags', json_encode(['contentpay' => $contentpay, 'finance' => 1], JSON_THROW_ON_ERROR)]);
        Cache::flush();
    }

    private function guard(string $path): ?int
    {
        $request = new Request();
        $request->setPath($path);
        $res = (new FeatureGuardMiddleware())->handle($request);
        if ($res === null) {
            return null;
        }
        return (int)(json_decode($res->toJson(), true)['code'] ?? 0);
    }

    /** @return list<string> */
    private function parseAdminModuleRoutes(): array
    {
        $lines = file(self::root() . '/api/routes.php');
        $this->assertIsArray($lines);
        $stack = [];
        $depth = 0;
        $out = [];
        foreach ($lines as $line) {
            if (preg_match('/\$router->group\(\s*\'([^\']+)\'/', $line, $m)) {
                $stack[] = rtrim($m[1], '/');
                $depth += substr_count($line, '{') - substr_count($line, '}');
                continue;
            }
            if (preg_match('/\$router->(get|post|put|delete|patch)\(\s*\'([^\']+)\'/', $line, $m)) {
                $path = ($stack ? (string)end($stack) : '') . $m[2];
                if (str_starts_with($path, '/api/admin/content-pay/')) {
                    $out[] = $path;
                }
            }
            $depth += substr_count($line, '{') - substr_count($line, '}');
            while ($stack && $depth < count($stack)) {
                array_pop($stack);
            }
        }
        return $out;
    }

    public function testEveryAdminContentPayRouteIsGuardedWhenModuleOff(): void
    {
        $routes = $this->parseAdminModuleRoutes();
        $this->assertGreaterThanOrEqual(20, count($routes), 'routes.php 解析异常：后台内容付费路由过少');

        $this->setGuard('on', 0);
        foreach ($routes as $path) {
            $this->assertSame(4230, $this->guard($path), "模块关闭时后台接口未被拦: {$path}");
        }

        $this->setGuard('on', 1);
        foreach ($routes as $path) {
            $this->assertNull($this->guard($path), "模块开启时后台接口被误拦: {$path}");
        }
    }

    public function testGuardOffAndLogNeverBlock(): void
    {
        $paths = ['/api/admin/content-pay/orders', '/api/admin/content-pay/refunds'];
        foreach (['off', 'log'] as $mode) {
            $this->setGuard($mode, 0);
            foreach ($paths as $path) {
                $this->assertNull($this->guard($path), "guard={$mode} 不应阻断 {$path}");
            }
        }
    }

    public function testPaymentCallbacksAndSkeletonAdminStayExempt(): void
    {
        $this->setGuard('on', 0);
        $exempt = [
            '/api/pay/notify/wxpay',
            '/api/pay/notify/alipay',
            '/api/admin/settings',
            '/api/admin/settings/site',
            '/api/admin/dashboard',
            '/api/admin/users',
            '/api/admin/plugins',
            '/api/admin/license',
            '/api/auth/login',
            '/api/cron/jobs',
            '/health',
        ];
        foreach ($exempt as $path) {
            $this->assertNull($this->guard($path), "基础保底路径被误拦: {$path}");
        }
    }

    public function testDefaultGuardModeIsLogAndNeverBlocks(): void
    {
        $pdo = $this->pdo();
        $pdo->prepare('DELETE FROM `settings` WHERE `key` IN (?, ?)')
            ->execute(['feature_guard_mode', 'module_flags']);
        $pdo->prepare('INSERT INTO `settings` (`key`, `value`) VALUES (?, ?)')
            ->execute(['module_flags', json_encode(['contentpay' => 0], JSON_THROW_ON_ERROR)]);
        Cache::flush();

        $this->assertSame('log', FeatureFlags::guardMode());
        $this->assertNull($this->guard('/api/admin/content-pay/orders'));
        $this->assertNull($this->guard('/api/content-pay/products'));
    }

    public function testFrontendModuleRoutesStillGuarded(): void
    {
        $this->setGuard('on', 0);
        foreach (['/api/content-pay/products', '/api/content-pay/orders'] as $path) {
            $this->assertSame(4230, $this->guard($path), "用户侧模块接口未被拦: {$path}");
        }
    }
}
