<?php
/**
 * SeoPush 搜索引擎收录推送插件
 *
 * @name SeoPush 搜索引擎推送
 * @description 发帖后异步推送到百度、Bing/IndexNow、搜狗与 360（360 默认关闭）
 * @version 1.0.0
 * @author woquan
 * @link https://woquan.com.cn
 *
 * 发帖主流程只入队一条 jobs INSERT，零外部 HTTP；
 * 两道可见性闸门确保非 public / 待审帖对外 HTTP 调用数恒为 0。
 */
declare(strict_types=1);

namespace Hublog\Plugin\SeoPush;

use Hublog\Core\AsyncTask;
use Hublog\Core\Hook;
use Hublog\Core\Logger;
use Hublog\Core\Router;

// AutoLoader 只注册 Hublog\Core / Controllers / Middleware，插件子文件必须显式引入
require_once __DIR__ . '/Config.php';
require_once __DIR__ . '/UrlBuilder.php';
require_once __DIR__ . '/HttpClient.php';
require_once __DIR__ . '/EngineAdapter.php';
require_once __DIR__ . '/BaiduAdapter.php';
require_once __DIR__ . '/IndexNowAdapter.php';
require_once __DIR__ . '/SogouAdapter.php';
require_once __DIR__ . '/Qihoo360Adapter.php';
require_once __DIR__ . '/PushLogRepository.php';
require_once __DIR__ . '/PushService.php';
require_once __DIR__ . '/Controller.php';

class Plugin
{
    public function init(): void
    {
        Hook::addAction('post_created', [self::class, 'onPostCreated'], 30);
        Hook::addAction('routes_register', [self::class, 'registerRoutes'], 10);
    }

    /**
     * 闸①：发帖成功后只做一次 jobs INSERT，绝不在此发起外部 HTTP。
     * 任何异常都被吞掉，绝不影响发帖主流程。
     */
    public static function onPostCreated(int $postId, int $userId): void
    {
        try {
            if (!Config::flag(Config::all(), 'seo_push_enabled')) {
                return;
            }
            // 非 public / 待审帖连队列都不进
            if (PushService::fetchPublicPost($postId) === null) {
                return;
            }
            AsyncTask::defer(
                'seo_push',
                ['post_id' => $postId, 'attempt' => 1],
                'seo_push_post_' . $postId
            );
        } catch (\Throwable $e) {
            Logger::warning('[SeoPush] 入队失败（不影响发帖）: ' . $e->getMessage());
        }
    }

    /**
     * AsyncTask handlerMap() 白名单入口，签名固定 runFromPayload(array):bool。
     */
    public static function runFromPayload(array $payload): bool
    {
        $postId = (int)($payload['post_id'] ?? 0);
        $attempt = max(1, (int)($payload['attempt'] ?? 1));
        if ($postId <= 0) {
            return false;
        }
        try {
            $result = PushService::fromGlobals()->push($postId, $attempt);
            return (int)($result['failed'] ?? 0) === 0;
        } catch (\Throwable $e) {
            Logger::error('[SeoPush] 推送任务执行失败: ' . $e->getMessage());
            return false;
        }
    }

    /** 后台只读 / 运维路由；组内无 AuthMiddleware，Controller 内逐个校验管理员。 */
    public static function registerRoutes(Router $router): void
    {
        $router->get('/api/seo-push/admin/logs', [Controller::class, 'logs']);
        $router->get('/api/seo-push/admin/summary', [Controller::class, 'summary']);
        $router->post('/api/seo-push/admin/retry', [Controller::class, 'retry']);
        $router->post('/api/seo-push/admin/prune', [Controller::class, 'prune']);
    }
}
