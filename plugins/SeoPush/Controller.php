<?php
/**
 * SeoPush 后台只读取证 / 运维操作接口
 *
 * 插件路由挂在 api/index.php 的 routes_register 组里，该组刻意不含 AuthMiddleware，
 * 因此每个方法都必须自行 Auth::admin($request) 校验管理员身份。
 * 配置读写复用核心 /api/admin/plugin-config，本控制器不提供配置保存接口。
 */
declare(strict_types=1);

namespace Hublog\Plugin\SeoPush;

use Hublog\Core\AsyncTask;
use Hublog\Core\Auth;
use Hublog\Core\Request;
use Hublog\Core\Response;

final class Controller
{
    /** GET /api/seo-push/admin/logs —— 推送日志只读列表 */
    public static function logs(Request $request): Response
    {
        Auth::admin($request);
        $page = $request->pagination(20, 100);
        $filters = [
            'post_id' => $request->getInt('post_id'),
            'engine' => $request->getString('engine'),
            'status' => $request->getString('status'),
            'days' => $request->getInt('days', 7),
        ];
        $repo = new PushLogRepository();
        return Response::success([
            'list' => $repo->list($filters, (int)$page['limit'], (int)$page['offset']),
            'total' => $repo->count($filters),
            'page' => (int)$page['page'],
            'limit' => (int)$page['limit'],
        ]);
    }

    /** GET /api/seo-push/admin/summary —— 近 7 日按引擎 / 状态聚合 */
    public static function summary(Request $request): Response
    {
        Auth::admin($request);
        return Response::success([
            'stats' => (new PushLogRepository())->stats(),
            'enabled' => Config::flag(Config::all(), 'seo_push_enabled'),
        ]);
    }

    /**
     * POST /api/seo-push/admin/retry —— 管理员手动重推（仍需通过公共可见性闸①）
     */
    public static function retry(Request $request): Response
    {
        Auth::admin($request);
        $postId = $request->getInt('post_id');
        if ($postId <= 0) {
            return Response::error('post_id 必须是正整数', 400);
        }
        if (PushService::fetchPublicPost($postId) === null) {
            return Response::error('帖子不存在、待审或非公开，不允许推送', 403);
        }
        $dedupeKey = 'seo_push_post_' . $postId . '_manual_' . time();
        AsyncTask::defer(
            'seo_push',
            ['post_id' => $postId, 'attempt' => 1, 'manual' => 1],
            $dedupeKey
        );
        return Response::success(['ok' => true], '已加入推送队列');
    }

    /** POST /api/seo-push/admin/prune —— 按保留天数清理旧日志 */
    public static function prune(Request $request): Response
    {
        Auth::admin($request);
        $cfg = Config::all();
        $defaultDays = Config::positiveInt($cfg, 'seo_push_log_retention_days', 30);
        $days = $request->getInt('days', $defaultDays);
        if ($days <= 0) {
            $days = $defaultDays;
        }
        $deleted = (new PushLogRepository())->prune(min(3650, $days));
        return Response::success(['deleted' => $deleted], '旧日志已清理');
    }
}
