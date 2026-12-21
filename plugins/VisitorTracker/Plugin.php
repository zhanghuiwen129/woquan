<?php
/**
 * VisitorTracker 访客记录与网站统计插件
 *
 * @name VisitorTracker 访客记录与网站统计
 * @description 站点访客统计与数据分析，详细数据展示在后台「概览与数据 → 数据统计」
 * @version 1.0.0
 * @author woquan
 * @link https://woquan.com.cn
 *
 * 前台经 front_html 钩子注入外链 tracker.js（主题零改动），后台统计页
 * 经 stats.js 动态加载插件自带 stats-panel.js 渲染（插件禁用即自动隐藏）。
 */
declare(strict_types=1);

namespace Hublog\Plugin\VisitorTracker;

use Hublog\Core\Hook;
use Hublog\Core\Router;

require_once __DIR__ . '/Config.php';
require_once __DIR__ . '/UaParser.php';
require_once __DIR__ . '/VisitorRepository.php';
require_once __DIR__ . '/Controller.php';

class Plugin
{
    public function init(): void
    {
        Hook::addFilter('front_html', [self::class, 'injectTracker'], 50);
        Hook::addAction('routes_register', [self::class, 'registerRoutes'], 10);
    }

    /** 前台最终 HTML 注入统计脚本；禁用或异常时原样返回 */
    public static function injectTracker(string $html, array $context = []): string
    {
        try {
            $cfg = Config::all();
            if (!Config::flag($cfg, 'visitor_tracker_enabled')) {
                return $html;
            }
            $base = isset($context['base']) && is_string($context['base']) ? rtrim($context['base'], '/') : '';
            $endpoint = $base . '/api/index.php/visitor-tracker/collect';
            $src = $base . '/plugins/VisitorTracker/tracker.js?v=1.0.0';
            $heartbeat = Config::positiveInt($cfg, 'visitor_tracker_heartbeat_sec', 60, 600);
            $tag = '<script src="' . htmlspecialchars($src, ENT_QUOTES, 'UTF-8') . '" defer'
                . ' data-endpoint="' . htmlspecialchars($endpoint, ENT_QUOTES, 'UTF-8') . '"'
                . ' data-heartbeat="' . $heartbeat . '"></script>';
            $pos = stripos($html, '</body>');
            if ($pos === false) {
                return $html . $tag;
            }
            return substr($html, 0, $pos) . $tag . substr($html, $pos);
        } catch (\Throwable $e) {
            return $html;
        }
    }

    /** routes_register 组：collect 匿名上报，admin/* 控制器内逐个 Auth::admin */
    public static function registerRoutes(Router $router): void
    {
        $router->get('/api/visitor-tracker/collect', [Controller::class, 'collect']);
        $router->get('/api/visitor-tracker/admin/enabled', [Controller::class, 'enabled']);
        $router->get('/api/visitor-tracker/admin/overview', [Controller::class, 'overview']);
        $router->get('/api/visitor-tracker/admin/logs', [Controller::class, 'logs']);
        $router->post('/api/visitor-tracker/admin/prune', [Controller::class, 'prune']);
        $router->post('/api/visitor-tracker/admin/clear', [Controller::class, 'clear']);
    }
}
