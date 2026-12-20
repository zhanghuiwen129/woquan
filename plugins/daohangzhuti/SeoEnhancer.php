<?php
/**
 * 导航系主题 SEO 增强（daohangzhuti / navqa）
 *
 * 核心层保持零主题文案：所有主题专属补充都通过通用 front_html / sitemap_urls
 * 扩展点完成。只做增量补强，不覆盖核心已有的 canonical / OG / JSON-LD。
 */
declare(strict_types=1);

namespace Hublog\Plugin\daohangzhuti;

use Hublog\Core\Hook;
use Hublog\Core\PathResolver;

final class SeoEnhancer
{
    private const THEMES = ['daohangzhuti', 'navqa'];

    public static function register(): void
    {
        Hook::addFilter('front_html', [self::class, 'onFrontHtml'], 20);
        Hook::addFilter('sitemap_urls', [self::class, 'onSitemapUrls'], 5);
    }

    /**
     * 核心默认 TDK 面向博客社区，导航主题下替换成目录型文案。
     * 站点详情的 SoftwareApplication 结构化数据由核心 SSR 注入，这里不重复添加。
     */
    public static function onFrontHtml(string $html, array $context): string
    {
        if ($html === '' || !in_array((string)($context['theme'] ?? ''), self::THEMES, true)) {
            return $html;
        }

        $genericDesc = '轻量级多用户社区博客系统，分享生活点滴。';
        if (str_contains($html, $genericDesc)) {
            $html = str_replace(
                'content="' . $genericDesc . '"',
                'content="精选 AI 工具与网站导航，收录名称、功能简介、适用场景、价格与免费额度，持续更新。"',
                $html
            );
        }
        $genericKeys = '我圈,博客,社区,朋友圈';
        if (str_contains($html, $genericKeys)) {
            $html = str_replace(
                'content="' . $genericKeys . '"',
                'content="AI工具,AI导航,人工智能工具,网站收录"',
                $html
            );
        }
        // FAQPage 已下沉到核心 FaqSchema：站点级通用能力，所有主题自动生效。
        return $html;
    }

    /** navqa 的问答入口页也需要被收录，权重低于工具详情页。 */
    public static function onSitemapUrls(array $urls, array $settings, string $base): array
    {
        if (($settings['active_theme'] ?? '') !== 'navqa') {
            return $urls;
        }
        $existing = [];
        foreach ($urls as $url) {
            $existing[(string)($url['loc'] ?? '')] = true;
        }
        foreach (['/questions', '/ask', '/categories', '/tags', '/help', '/active-users'] as $path) {
            $loc = PathResolver::pageUrl($path, $settings, [], $base);
            if (isset($existing[$loc])) {
                continue;
            }
            $existing[$loc] = true;
            $urls[] = [
                'loc' => $loc,
                'changefreq' => 'weekly',
                'priority' => '0.5',
            ];
        }
        return $urls;
    }
}
