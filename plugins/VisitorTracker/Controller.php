<?php
/**
 * VisitorTracker 接口控制器
 *
 * 路由挂在 api/index.php 的 routes_register 组（公开组基线中间件，无 AuthMiddleware）：
 *   - collect：公开匿名采集，仅接受同源 GET，不写任何会话/认证状态；
 *   - admin/*：每个方法首行 Auth::admin($request) 自行校验管理员身份。
 */
declare(strict_types=1);

namespace Hublog\Plugin\VisitorTracker;

use Hublog\Core\Auth;
use Hublog\Core\Request;
use Hublog\Core\Response;

final class Controller
{
    /** GET /api/visitor-tracker/collect —— 前台统计脚本上报 PV / 停留心跳 */
    public static function collect(Request $request): Response
    {
        $cfg = Config::all();
        if (!Config::flag($cfg, 'visitor_tracker_enabled')) {
            return self::emptyOk();
        }
        if ((string)$request->get('v') !== '1') {
            return self::emptyOk();
        }

        // 同源校验：只接受本站前台页面发出的统计请求，拒绝外部刷量
        $siteHost = self::siteHost();
        $reqReferer = (string)($_SERVER['HTTP_REFERER'] ?? '');
        if ($reqReferer !== '') {
            $parts = parse_url($reqReferer);
            $fromHost = is_array($parts) && isset($parts['host']) ? strtolower((string)$parts['host']) : '';
            if ($fromHost === '' || ($siteHost !== '' && $fromHost !== $siteHost)) {
                return self::emptyOk();
            }
        }

        $ua = (string)($request->getHeader('user-agent') ?? '');
        $isBot = UaParser::isBot($ua);
        if ($isBot && !Config::flag($cfg, 'visitor_tracker_count_bots')) {
            return self::emptyOk();
        }

        $ip = $request->getIp();
        $rawUid = (string)($_COOKIE['vt_uid'] ?? '');
        if (preg_match('/^[a-zA-Z0-9_-]{8,64}$/', $rawUid) !== 1) {
            $rawUid = 'anon:' . $ip . ':' . $ua;
        }
        $visitorId = VisitorRepository::digest('uid', $rawUid);
        $ipHash = VisitorRepository::digest('ip', $ip);
        $parsed = UaParser::parse($ua);
        $pagePath = UaParser::cleanPagePath((string)$request->get('p'));
        $refererInfo = UaParser::classifyReferer((string)$request->get('r'), $siteHost);
        $screen = mb_substr((string)$request->get('s'), 0, 32);
        if (preg_match('/^\d{2,5}x\d{2,5}$/', $screen) !== 1) {
            $screen = '';
        }
        $language = mb_substr((string)$request->get('l'), 0, 16);
        $event = (string)$request->get('ev') === 'hb' ? 'hb' : 'pv';

        $userId = 0;
        try {
            $user = Auth::user($request);
            if (is_array($user) && (int)($user['id'] ?? 0) > 0) {
                $userId = (int)$user['id'];
            }
        } catch (\Throwable $e) {
            // 游客态无需关联会员
        }

        try {
            VisitorRepository::record([
                'visitor_id'  => $visitorId,
                'ip'          => $ip,
                'ip_hash'     => $ipHash,
                'page_path'   => $pagePath,
                'page_url'    => $pagePath,
                'page_title'  => mb_substr((string)$request->get('t'), 0, 255),
                'referer'     => $refererInfo['referer'],
                'referer_host'=> $refererInfo['referer_host'],
                'source_type' => $refererInfo['source_type'],
                'search_engine' => $refererInfo['search_engine'],
                'device_type' => $parsed['device'],
                'os'          => $parsed['os'],
                'browser'     => $parsed['browser'],
                'user_agent'  => mb_substr($ua, 0, 512),
                'screen'      => $screen,
                'language'    => $language,
                'user_id'     => $userId,
                'event'       => $event,
                'duration'    => $request->getInt('d', 0),
                'dedupe_sec'  => Config::positiveInt($cfg, 'visitor_tracker_dedupe_sec', 30, 600),
            ]);
        } catch (\Throwable $e) {
            // 统计失败绝不影响前台页面
        }
        return self::emptyOk();
    }

    /** GET /api/visitor-tracker/admin/enabled —— 供后台数据统计页探测插件是否启用 */
    public static function enabled(Request $request): Response
    {
        Auth::admin($request);
        $cfg = Config::all();
        return Response::success([
            'enabled' => Config::flag($cfg, 'visitor_tracker_enabled'),
        ]);
    }

    /** GET /api/visitor-tracker/admin/overview —— 数据统计页主面板数据 */
    public static function overview(Request $request): Response
    {
        Auth::admin($request);
        $cfg = Config::all();
        [$start, $end] = VisitorRepository::normalizeRange(
            (string)$request->get('start_date'),
            (string)$request->get('end_date')
        );
        return Response::success(VisitorRepository::overview($start, $end, $cfg) + [
            'mask_ip' => Config::flag($cfg, 'visitor_tracker_mask_ip'),
        ]);
    }

    /** GET /api/visitor-tracker/admin/logs —— 访客明细分页 */
    public static function logs(Request $request): Response
    {
        Auth::admin($request);
        $cfg = Config::all();
        $page = $request->pagination(20, 100);
        $filters = [
            'start_date'  => (string)$request->get('start_date'),
            'end_date'    => (string)$request->get('end_date'),
            'source_type' => (string)$request->get('source_type'),
            'device_type' => (string)$request->get('device_type'),
            'browser'     => (string)$request->get('browser'),
            'os'          => (string)$request->get('os'),
            'keyword'     => (string)$request->get('keyword'),
        ];
        $result = VisitorRepository::logs($filters, (int)$page['limit'], (int)$page['offset'], $cfg);
        return Response::success($result + [
            'page' => (int)$page['page'],
            'limit' => (int)$page['limit'],
        ]);
    }

    /** POST /api/visitor-tracker/admin/prune —— 按保留天数清理旧记录 */
    public static function prune(Request $request): Response
    {
        Auth::admin($request);
        $cfg = Config::all();
        $defaultDays = Config::positiveInt($cfg, 'visitor_tracker_retention_days', 90);
        $days = $request->getInt('days', $defaultDays);
        if ($days <= 0) {
            $days = $defaultDays;
        }
        $deleted = VisitorRepository::prune($days);
        return Response::success(['deleted' => $deleted], '已清理 ' . $deleted . ' 条旧访客记录');
    }

    /** POST /api/visitor-tracker/admin/clear —— 清空全部访客记录 */
    public static function clear(Request $request): Response
    {
        Auth::admin($request);
        $deleted = VisitorRepository::clear();
        return Response::success(['deleted' => $deleted], '访客记录已清空');
    }

    private static function emptyOk(): Response
    {
        header('Cache-Control: no-store, no-cache, must-revalidate');
        return Response::success(['ok' => true]);
    }

    private static function siteHost(): string
    {
        $raw = (string)($_SERVER['HTTP_HOST'] ?? '');
        if ($raw === '') {
            return '';
        }
        $parts = parse_url('http://' . $raw);
        return is_array($parts) && isset($parts['host']) ? strtolower((string)$parts['host']) : strtolower($raw);
    }
}
