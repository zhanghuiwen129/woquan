<?php
/**
 * 问答主题 · 双语前台钩子
 *
 * front_path_alias：/en/xxx -> /xxx，标记 lang=en
 * front_html      ：仅问答主题 + 英文路径时直出英文 HTML
 * sitemap_urls    ：追加 /en/ 英文版 URL
 */

declare(strict_types=1);

namespace Hublog\Plugin\wendazhuti;

use Hublog\Core\Hook;

final class I18nHooks
{
    private const THEME = 'wendazhuti';

    public static function register(): void
    {
        Hook::addFilter('front_path_alias', [self::class, 'onPathAlias'], 20);
        Hook::addFilter('front_html', [self::class, 'onFrontHtml'], 20);
        Hook::addFilter('sitemap_urls', [self::class, 'onSitemapUrls'], 20);
    }

    /**
     * @param array{path:string,lang:string,prefix:string} $ctx
     * @return array{path:string,lang:string,prefix:string}
     */
    public static function onPathAlias(array $ctx, string $base, array $settings): array
    {
        if (($settings['active_theme'] ?? '') !== self::THEME) {
            return $ctx;
        }
        // 已被其他插件（如 /en/ 通用别名）剥离前缀时只补语言标记，避免二次改写路径
        if (($ctx['lang'] ?? 'zh') === 'en') {
            return $ctx;
        }
        $path = (string)($ctx['path'] ?? '');
        $enPrefix = $base === '' ? '/en' : $base . '/en';
        if ($path === $enPrefix || strpos($path, $enPrefix . '/') === 0) {
            $enTail = substr($path, strlen($enPrefix));
            $ctx['path'] = $base . ($enTail === '' ? '/' : $enTail);
            $ctx['lang'] = 'en';
            $ctx['prefix'] = $enPrefix;
        }
        return $ctx;
    }

    /**
     * @param array{theme:string,themeDir:string,path:string,base:string,lang:string,settings:array,themeOpts:array} $context
     */
    public static function onFrontHtml(string $html, array $context): string
    {
        if ($html === '' || ($context['theme'] ?? '') !== self::THEME) {
            return $html;
        }
        if (($context['lang'] ?? 'zh') !== 'en') {
            return $html;
        }
        $themeDir = (string)($context['themeDir'] ?? '');
        if ($themeDir === '') {
            return $html;
        }
        $base = (string)($context['base'] ?? '');
        $zhPath = (string)($context['path'] ?? '/');
        $enPath = $base . '/en' . ($zhPath === '/' || $zhPath === $base . '/' ? '/' : $zhPath);

        return (new I18nServer($themeDir))->render(
            $html,
            $enPath,
            $zhPath,
            $base,
            is_array($context['themeOpts'] ?? null) ? $context['themeOpts'] : []
        );
    }

    /** sitemap 追加英文版 URL */
    public static function onSitemapUrls(array $urls, array $settings, string $base): array
    {
        if (($settings['active_theme'] ?? '') !== self::THEME) {
            return $urls;
        }
        $extra = [];
        foreach ($urls as $url) {
            $loc = (string)($url['loc'] ?? '');
            $en = self::toEnUrl($loc, $base);
            if ($en === '' || $en === $loc) {
                continue;
            }
            $url['loc'] = $en;
            $url['priority'] = (string)max(0.1, (float)($url['priority'] ?? 0.5) - 0.1);
            $extra[] = $url;
        }
        return array_merge($urls, $extra);
    }

    private static function toEnUrl(string $zhUrl, string $base): string
    {
        if (!preg_match('#^(https?://[^/]+)(.*)$#', $zhUrl, $m)) {
            return '';
        }
        $origin = $m[1];
        $rest = $m[2];
        $query = '';
        $q = strpos($rest, '?');
        if ($q !== false) {
            $query = substr($rest, $q);
            $rest = substr($rest, 0, $q);
        }
        $baseTrim = rtrim($base, '/');
        if ($baseTrim !== '' && strpos($rest, $baseTrim) === 0) {
            $rest = substr($rest, strlen($baseTrim));
        } else {
            $baseTrim = '';
        }
        $phpPrefix = '';
        if (strpos($rest, '/index.php') === 0) {
            $phpPrefix = '/index.php';
            $rest = substr($rest, strlen('/index.php'));
        }
        $rest = '/' . ltrim($rest, '/');
        if (strpos($rest, '/en/') === 0 || $rest === '/en') {
            return '';
        }
        return $origin . $baseTrim . $phpPrefix . '/en' . ($rest === '/' ? '/' : $rest) . $query;
    }
}
