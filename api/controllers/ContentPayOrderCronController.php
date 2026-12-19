<?php
/**
 * Hublog 内容付费未支付订单关单 cron（V115）
 *
 * POST /api/cron/content-pay-orders
 * 鉴权复用 CronAuth::verify()（body secret 或 X-Cron-Token），与其余 cron 同一套 token。
 * 即使不跑，前端下单也会带 expire_at，支付回调仍会拒绝对已关闭订单发货；
 * 本任务只负责把过期 pending 单落为 closed，保持运营报表干净。
 */
declare(strict_types=1);

namespace Hublog\Controllers;

use Hublog\Core\BaseController;
use Hublog\Core\ContentPayDirectService;
use Hublog\Core\CronAuth;
use Hublog\Core\Database;
use Hublog\Core\Request;
use Hublog\Core\Response;

class ContentPayOrderCronController extends BaseController
{
    public function sweep(Request $request): Response
    {
        $secret = (string)$request->getString('secret');
        if ($secret === '') {
            $secret = (string)($request->getHeader('X-Cron-Token') ?? '');
        }
        if (!CronAuth::verify($secret)) {
            return Response::error('cron token 无效或未配置', 403);
        }
        $limit = max(1, min(1000, $request->getInt('limit', 200)));
        try {
            $result = ContentPayDirectService::closeExpired($limit);
            error_log('[Hublog cronContentPayOrders] ' . json_encode($result, JSON_UNESCAPED_UNICODE)); // @allow-error-log
            return Response::success($result);
        } catch (\Throwable $e) {
            error_log('[Hublog cronContentPayOrders] 执行失败: ' . $e->getMessage()); // @allow-error-log
            return Response::error('关单失败', 500);
        }
    }
}
