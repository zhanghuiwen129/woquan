<?php
declare(strict_types=1);
/**
 * 站点模式 · 运行层功能守卫（二期，缺省 log 仅记录不拦截）
 *
 * fail-open 三原则：
 *  1. feature_guard_mode 缺省 log → 只写观察日志、不阻断，零行为变化；
 *  2. 只拦「明确关闭 + 明确前缀」，映射表未覆盖的路径一律放行；
 *  3. 基础路径（鉴权 / 配置 / 后台管理 / 支付回调 / cron / 健康检查）永不拦截。
 *
 * 中断方式：返回 Response::error(4230)，由 Router::dispatch 的「中间件短路」统一输出，
 * 与项目其余 Response::error 一致（HTTP 200 + body.code = 4230）。
 * 绝不能抛 HublogException(4230)：api/index.php 会把异常 code 当 HTTP 状态码。
 */

namespace Hublog\Middleware;

use Hublog\Core\Request;
use Hublog\Core\Response;
use Hublog\Core\FeatureFlags;
use Hublog\Core\ModuleCatalog;

class FeatureGuardMiddleware
{
    /**
     * 永不禁拦前缀：拦了会锁死管理/登录/配置，或造成支付掉单。
     *
     * 不再整段豁免 /api/admin/：后台中归属可关模块的路由（如 /api/admin/content-pay/*）
     * 必须随模块一起被拦，否则「关闭模块」只是藏了菜单、后台 API 仍可直接调用。
     * 后台骨架路径未命中 ModuleCatalog::routePrefixes()，$module === null 自动放行；
     * 这里额外把 settings 显式保底，防止将来误配前缀把「改回开关」的入口锁死。
     */
    private const NEVER_BLOCK = [
        '/api/admin/settings', '/api/auth/', '/api/app/config', '/api/site/config',
        '/api/pay/notify/', '/api/cron/', '/api/csrf',
        '/health', '/sitemap.xml', '/robots.txt', '/llms.txt',
    ];

    public function handle(Request $request): ?Response
    {
        $mode = FeatureFlags::guardMode();
        if ($mode === 'off') return null;

        // Router::dispatch() 已把解析后的规范路径回写给 Request（见 Router.php L79）
        $path = $request->getPath();
        foreach (self::NEVER_BLOCK as $prefix) {
            if (str_starts_with($path, $prefix)) return null;
        }

        $module = null;
        foreach (ModuleCatalog::routePrefixes() as $prefix => $key) {
            if (str_starts_with($path, $prefix)) {
                $module = $key;
                break;
            }
        }
        if ($module === null) return null;

        $flags = FeatureFlags::all();
        if (($flags[$module] ?? 1) === 1) return null;

        if ($mode === 'log') {
            error_log('[FeatureGuard] would block ' . $path . ' (module=' . $module . ')');
            return null;
        }

        return Response::error('该功能未开启', 4230);
    }
}
