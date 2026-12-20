<?php
/**
 * BreadcrumbList 结构化数据注入（从最终 HTML 现场解析可见面包屑）
 *
 * 与 FaqSchema 同一原则：JSON-LD 必须与用户实际看到的面包屑逐条一致，
 * 否则搜索引擎会忽略标记。核心层不再硬编码「首页→正文」——多数主题
 * 的文章页根本没有可见面包屑，那种标记是假数据。
 *
 * 覆盖两种可见写法：
 *   - 导航系：<nav class="nav-breadcrumb" aria-label="面包屑">
 *   - 博客系：<nav class="breadcrumb" aria-label="面包屑">
 * 最后一级常为无 href 的 <span>（当前页），用 canonical 作为其 item。
 */
declare(strict_types=1);

namespace Hublog\Core;

final class BreadcrumbSchema
{
    /**
     * @param string $origin 站点 origin（PathResolver::origin 的结果），用于相对链接绝对化
     */
    public static function inject(string $html, string $origin): string
    {
        if ($html === '' || strpos($html, '</head>') === false) {
            return $html;
        }
        // 幂等：已有 BreadcrumbList 标记时跳过
        if (preg_match('#<script type="application/ld\+json">[^<]*"BreadcrumbList"#i', $html)) {
            return $html;
        }
        $navPattern = '/<nav\b[^>]*\bclass="[^"]*\b(?:nav-)?breadcrumb\b[^"]*"[^>]*>(.*?)<\/nav>/si';
        if (!preg_match($navPattern, $html, $navMatch)) {
            return $html;
        }

        // 当前页 URL：从 canonical 取（不存在则退回可见 a 的最后一个 href）
        $currentUrl = '';
        if (preg_match('#<link\b[^>]*\brel="canonical"[^>]*\bhref="([^"]+)"#i', $html, $cm)) {
            $currentUrl = html_entity_decode($cm[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }

        $clean = static function (string $raw): string {
            $text = html_entity_decode(strip_tags($raw), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $text = preg_replace('/\s+/u', ' ', $text);
            return trim(is_string($text) ? $text : $raw);
        };
        // 分隔符（/、›、· 等）不是面包屑项
        $isSeparator = static function (string $text): bool {
            return $text === '' || preg_match('/^[\/\>»·›‹|]+$/u', $text) === 1;
        };

        $inner = $navMatch[1];
        preg_match_all(
            '/<a\b[^>]*\bhref="([^"]*)"[^>]*>(.*?)<\/a>|<span\b[^>]*>(.*?)<\/span>/si',
            $inner,
            $parts,
            PREG_SET_ORDER
        );
        // 至少有一级带真实 href 才打标：纯 <span> 面包屑没有任何可导航层级，
        // 强行用 canonical 填充会让多级的 item 全指向同一 URL，属于假标记。
        $hasRealLink = false;
        foreach ($parts as $p) {
            if (isset($p[1]) && $p[1] !== '') {
                $hasRealLink = true;
                break;
            }
        }
        if (!$hasRealLink) {
            return $html;
        }

        $elements = [];
        foreach ($parts as $p) {
            $href = isset($p[1]) && $p[1] !== '' ? html_entity_decode($p[1], ENT_QUOTES | ENT_HTML5, 'UTF-8') : '';
            $name = $clean(isset($p[1]) && $p[1] !== '' ? ($p[2] ?? '') : ($p[3] ?? ''));
            if ($isSeparator($name)) {
                continue;
            }
            if ($href === '') {
                $href = $currentUrl; // 最后一级当前页
            } elseif (str_starts_with($href, '//')) {
                $href = (str_starts_with($origin, 'https:') ? 'https:' : 'http:') . $href;
            } elseif (!preg_match('#^https?://#i', $href)) {
                $href = str_starts_with($href, '/') ? rtrim($origin, '/') . $href : rtrim($origin, '/') . '/' . $href;
            }
            if ($href === '') {
                continue;
            }
            $element = [
                '@type' => 'ListItem',
                'position' => count($elements) + 1,
                'name' => $name,
                'item' => $href,
            ];
            $elements[] = $element;
        }
        if (count($elements) < 2) {
            return $html;
        }

        $json = json_encode(
            [
                '@context' => 'https://schema.org',
                '@type' => 'BreadcrumbList',
                'itemListElement' => $elements,
            ],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP
        );
        if (!is_string($json)) {
            return $html;
        }
        return str_replace('</head>', '<script type="application/ld+json">' . $json . '</script>' . "\n</head>", $html);
    }
}
