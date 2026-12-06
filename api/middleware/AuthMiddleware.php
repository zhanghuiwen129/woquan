<?php
/**
 * Hublog 登录认证中间件
 */

namespace Hublog\Middleware;

use Hublog\Core\Request;
use Hublog\Core\Auth;
use Hublog\Core\Exception\HublogException;

class AuthMiddleware
{
    public function handle(Request $request): void
    {
        // /auth/me 是登录态「探测」接口：游客访问是预期状态，不是故障。
        // 不在中间件层拦截，交给控制器 AuthController::me() 自己 check ——
        // 控制器把未登录转成 HTTP 200 + 业务码 401，前端按业务码清理登录态，
        // 但浏览器控制台不再出现红色 401 网络错误。
        // 其余接口仍由本中间件强制鉴权，纵深防御不削弱。
        if ($request->getPath() === '/api/auth/me') {
            return;
        }
        Auth::check($request);
    }
}
