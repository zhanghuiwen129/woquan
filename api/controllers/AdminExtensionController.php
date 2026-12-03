<?php
/**
 * 后台「主题插件」统一接口（V108）
 *
 * 4 个 action 全部先 requireAdmin() 二次确认（组中间件已完成 Auth/CSRF/Admin）；
 * 参数白名单校验后委托 ExtensionInstallService，失败按 HTTP 语义分类返回。
 *
 * 本控制器只做入参校验与错误映射，装/卸/删的领域规则只有 ExtensionInstallService 一份。
 */

declare(strict_types=1);

namespace Hublog\Controllers;

use Hublog\Core\ExtensionInstallService;
use Hublog\Core\Request;
use Hublog\Core\Response;

class AdminExtensionController extends AdminController
{
    /** GET /api/admin/extensions：type 可选 theme / plugin，不传返回两类。 */
    public function list(Request $request): Response
    {
        $this->requireAdmin($request);
        $type = trim($request->getString('type'));
        if ($type !== '' && !in_array($type, ['theme', 'plugin'], true)) {
            return Response::error('扩展类型不合法，仅支持 theme / plugin', 400);
        }
        try {
            return Response::success(['items' => ExtensionInstallService::list($type)]);
        } catch (\Throwable $e) {
            return $this->failure($e);
        }
    }

    /** POST /api/admin/extensions/install：安装（不改变当前 active 主题）。 */
    public function install(Request $request): Response
    {
        $this->requireAdmin($request);
        $type = trim($request->getString('type'));
        $slug = trim($request->getString('slug'));
        $error = $this->validate($type, $slug);
        if ($error !== null) {
            return $error;
        }
        try {
            $result = ExtensionInstallService::install($type, $slug);
            return Response::success($result, '安装完成');
        } catch (\Throwable $e) {
            return $this->failure($e);
        }
    }

    /** POST /api/admin/extensions/uninstall：留文件、留数据，可重装。 */
    public function uninstall(Request $request): Response
    {
        $this->requireAdmin($request);
        $type = trim($request->getString('type'));
        $slug = trim($request->getString('slug'));
        $error = $this->validate($type, $slug);
        if ($error !== null) {
            return $error;
        }
        try {
            $result = ExtensionInstallService::uninstall($type, $slug);
            return Response::success($result, '已卸载，文件已保留，可随时重装');
        } catch (\Throwable $e) {
            return $this->failure($e);
        }
    }

    /** POST /api/admin/extensions/delete：仅应用中心扩展，需输入 slug 强确认。 */
    public function delete(Request $request): Response
    {
        $this->requireAdmin($request);
        $type = trim($request->getString('type'));
        $slug = trim($request->getString('slug'));
        $confirmText = $request->getString('confirm_text');
        $error = $this->validate($type, $slug);
        if ($error !== null) {
            return $error;
        }
        if ($confirmText === '') {
            return Response::error('请输入确认文本', 400);
        }
        try {
            $result = ExtensionInstallService::delete($type, $slug, $confirmText);
            return Response::success($result, '已删除，备份路径见 data.backup');
        } catch (\Throwable $e) {
            return $this->failure($e);
        }
    }

    /** type + slug 白名单，返回已经构造好的错误响应或 null。 */
    private function validate(string $type, string $slug): ?Response
    {
        if (!in_array($type, ['theme', 'plugin'], true)) {
            return Response::error('扩展类型不合法，仅支持 theme / plugin', 400);
        }
        if (preg_match('/^[A-Za-z0-9_-]{1,64}$/', $slug) !== 1) {
            return Response::error('扩展标识不合法', 400);
        }
        return null;
    }

    /**
     * 统一错误映射：业务异常用自身 code（400/403/404/409/422/500），
     * 未知异常一律 500；reason 保留给前端展示 last_error。
     */
    private function failure(\Throwable $e): Response
    {
        $code = (int)$e->getCode();
        if (!in_array($code, [400, 403, 404, 409, 422, 500], true)) {
            $code = $e instanceof \InvalidArgumentException ? 400 : 500;
        }
        $message = $code === 500 ? '扩展操作失败：' . $e->getMessage() : $e->getMessage();
        return Response::error($message, $code, ['reason' => $e->getMessage()]);
    }
}
