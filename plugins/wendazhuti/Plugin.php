<?php
/**
 * @name 问答主题双语
 * @description 为 wendazhuti 主题提供 /en/ 独立英文路径与中英切换
 * @version 1.0.0
 * @author woquan
 */
namespace Hublog\Plugin\wendazhuti;

use Hublog\Core\Hook;
use Hublog\Core\Router;

require_once __DIR__ . '/Pinyin.php';
require_once __DIR__ . '/TranslationService.php';
require_once __DIR__ . '/I18nServer.php';
require_once __DIR__ . '/I18nHooks.php';
require_once __DIR__ . '/TranslationController.php';

class Plugin
{
    public function init(): void
    {
        TranslationService::ensureTable();
        I18nHooks::register();
        Hook::addAction('routes_register', [self::class, 'registerRoutes']);
    }

    public static function registerRoutes(Router $router): void
    {
        $router->post('/api/i18n/translate', [TranslationController::class, 'translate']);
    }
}
