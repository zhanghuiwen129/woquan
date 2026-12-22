<?php
/**
 * 导航主题 · 双语前台钩子（通用扩展点的消费者）
 *
 * 注册三个前台 filter：
 *   - front_path_alias：/en/xxx -> /xxx，标记 lang=en
 *   - front_html      ：最终 HTML 直出英文（TDK / hreflang / 正文 / 可配文案）
 *   - sitemap_urls    ：追加 /en/ 英文版 URL
 *
 * 核心层只提供扩展点，本文件不含任何核心修改。禁用本插件后双语功能整体失效，
 * 站点回到纯中文，符合插件化预期。
 */

declare(strict_types=1);

namespace Hublog\Plugin\daohangzhuti;

use Hublog\Core\Hook;

final class I18nHooks
{
    /** 在 Plugin::init() 里调用，注册全部前台钩子。 */
    public static function register(): void
    {
        Hook::addFilter('front_path_alias', [self::class, 'onPathAlias'], 10);
        Hook::addFilter('front_html', [self::class, 'onFrontHtml'], 10);
        Hook::addFilter('sitemap_urls', [self::class, 'onSitemapUrls'], 10);
    }

    /**
     * 路径别名：把 /en/ 前缀剥离为内部中文路径。
     *
     * @param array{path:string,lang:string,prefix:string} $ctx
     * @param string $base 子目录部署前缀
     * @param array<string,mixed> $settings
     * @return array{path:string,lang:string,prefix:string}
     */
    public static function onPathAlias(array $ctx, string $base, array $settings): array
    {
        // 导航系主题共用本双语方案：daohangzhuti 与融合主题 navqa。
        // 其他主题（如 wendazhuti）有各自的 /en/ 实现，避免重复处理。
        if (!in_array(($settings['active_theme'] ?? ''), ['daohangzhuti', 'navqa'], true)) {
            return $ctx;
        }
        $path = (string)($ctx['path'] ?? '');
        $enPrefix = $base === '' ? '/en' : $base . '/en';
        if ($path === $enPrefix || str_starts_with($path, $enPrefix . '/')) {
            $enTail = substr($path, strlen($enPrefix));
            $ctx['path'] = $base . ($enTail === '' ? '/' : $enTail);
            $ctx['lang'] = 'en';
            $ctx['prefix'] = $enPrefix;
        }
        return $ctx;
    }

    /**
     * 最终 HTML 后处理：仅英文路径翻译，中文路径原样返回。
     *
     * @param string $html
     * @param array{theme:string,themeDir:string,path:string,base:string,lang:string,settings:array,themeOpts:array} $context
     */
    public static function onFrontHtml(string $html, array $context): string
    {
        if ($html === '') {
            return $html;
        }
        if (!in_array(($context['theme'] ?? ''), ['daohangzhuti', 'navqa'], true)) {
            return $html;
        }
        $base = (string)($context['base'] ?? '');
        $zhPath = (string)($context['path'] ?? '/');
        $isRoot = $zhPath === '/' || $zhPath === $base . '/';
        $zhUrl = $base . ($isRoot ? '/' : $zhPath);
        $enUrl = $base . '/en' . ($isRoot ? '/' : $zhPath);

        // 中文页补 hreflang 互指：英文页由 I18nServer 输出，中文页此前没有，导致互指不闭环
        if (($context['lang'] ?? 'zh') !== 'en') {
            if (strpos($html, 'hreflang="zh-CN"') !== false) {
                return $html;
            }
            $esc = static fn(string $u): string => htmlspecialchars($u, ENT_QUOTES, 'UTF-8');
            $links = '<link rel="alternate" hreflang="zh-CN" href="' . $esc($zhUrl) . '">'
                . '<link rel="alternate" hreflang="en" href="' . $esc($enUrl) . '">'
                . '<link rel="alternate" hreflang="x-default" href="' . $esc($zhUrl) . '">';
            return strpos($html, '</head>') !== false
                ? str_replace('</head>', $links . '</head>', $html)
                : $links . $html;
        }

        $themeDir = (string)($context['themeDir'] ?? '');
        if ($themeDir === '') {
            return $html;
        }
        $enPath = $base . '/en' . ($isRoot ? '/' : $zhPath);

        return (new I18nServer($themeDir))->render(
            $html,
            $enPath,
            $zhPath,
            $base,
            is_array($context['themeOpts'] ?? null) ? $context['themeOpts'] : []
        );
    }

    /**
     * sitemap 追加英文版 URL：对每条中文 loc 插入 /en，规则与 I18nServer::toEnUrl 一致。
     *
     * @param array<int,array{loc:string,lastmod?:string,changefreq:string,priority:string}> $urls
     * @param array<string,mixed> $settings
     * @return array<int,array{loc:string,lastmod?:string,changefreq:string,priority:string}>
     */
    public static function onSitemapUrls(array $urls, array $settings, string $base): array
    {
        if (!in_array(($settings['active_theme'] ?? ''), ['daohangzhuti', 'navqa'], true)) {
            return $urls;
        }
        // /en/ 页加入 sitemap 由独立开关 sitemap_include_en 控制，默认关闭。
        // 翻译未真实生效时 /en/ 正文仍是中文但 canonical 指向自身，属重复内容，
        // 会稀释抓取预算与站点质量评分。确认翻译生效并主动开启后才收录。
        if (($settings['sitemap_include_en'] ?? '0') !== '1') {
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

    /**
     * 由中文规范 URL 推导英文版 URL（伪静态 / PATH_INFO / 子目录部署均兼容）。
     */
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
        if ($baseTrim !== '' && str_starts_with($rest, $baseTrim)) {
            $rest = substr($rest, strlen($baseTrim));
        } else {
            $baseTrim = '';
        }
        $phpPrefix = '';
        if (str_starts_with($rest, '/index.php')) {
            $phpPrefix = '/index.php';
            $rest = substr($rest, strlen('/index.php'));
        }
        $rest = '/' . ltrim($rest, '/');
        // 已是英文版则不重复加前缀
        if (str_starts_with($rest, '/en/') || $rest === '/en') {
            return '';
        }
        return $origin . $baseTrim . $phpPrefix . '/en' . ($rest === '/' ? '/' : $rest) . $query;
    }
}
