<?php
/**
 * VisitorTracker UA / 来源 / URL 纯函数解析器
 *
 * 全部为无状态纯函数，不触库、不触缓存，可在采集热路径安全调用。
 */
declare(strict_types=1);

namespace Hublog\Plugin\VisitorTracker;

final class UaParser
{
    private const SEARCH_ENGINES = [
        'baidu.com'      => '百度',
        'baidu.com.cn'   => '百度',
        'google.com'     => 'Google',
        'google.com.hk'  => 'Google',
        'google.cn'      => 'Google',
        'bing.com'       => '必应',
        'cn.bing.com'    => '必应',
        'sogou.com'      => '搜狗',
        'so.com'         => '360搜索',
        '360.cn'         => '360搜索',
        'haosou.com'     => '360搜索',
        'sm.cn'          => '神马搜索',
        'shenma.com'     => '神马搜索',
        'yandex.com'     => 'Yandex',
        'yandex.ru'      => 'Yandex',
        'duckduckgo.com' => 'DuckDuckGo',
        'toutiao.com'    => '头条搜索',
        'quark.cn'       => '夸克',
        'ecosia.org'     => 'Ecosia',
        'ask.com'        => 'Ask',
    ];

    private const BOT_PATTERN = '/(?:bot|spider|crawler|slurp|wget|curl|python-requests|go-http-client|'
        . 'java\/|headless|phantomjs|lighthouse|semrush|ahrefs|mj12|dotbot|petalbot|bytespider|'
        . 'gptbot|claudebot|ccbot|applebot|amazonbot|facebookexternalhit|yisou|sogou spider|'
        . '360spider|bingpreview|baiduspider|feedfetcher|monitoring|uptime)/i';

    public static function isBot(string $ua): bool
    {
        return $ua !== '' && preg_match(self::BOT_PATTERN, $ua) === 1;
    }

    /** @return array{device:string,os:string,browser:string} */
    public static function parse(string $ua): array
    {
        $ua = trim($ua);
        if ($ua === '') {
            return ['device' => 'desktop', 'os' => '未知', 'browser' => '未知'];
        }
        $lower = strtolower($ua);

        // 设备类型
        $device = 'desktop';
        if (self::isBot($ua)) {
            $device = 'bot';
        } elseif (preg_match('/(?:ipad|tablet|playbook|silk|kindle|pad\b|touchpad)/i', $ua) === 1
            || (str_contains($lower, 'android') && !str_contains($lower, 'mobile'))) {
            $device = 'tablet';
        } elseif (preg_match('/(?:iphone|ipod|mobile|android.*mobile|windows phone|blackberry|harmonyos.*mobile)/i', $ua) === 1) {
            $device = 'mobile';
        }

        // 操作系统（先判特征更强的，避免 Android 被 Linux 覆盖）
        $os = '未知';
        if (str_contains($lower, 'harmonyos') || str_contains($lower, 'openharmony')) {
            $os = 'HarmonyOS';
        } elseif (str_contains($lower, 'iphone') || str_contains($lower, 'ipad') || str_contains($lower, 'ipod')) {
            $os = preg_match('/OS (\d+[._]\d+)/i', $ua, $m) ? 'iOS ' . str_replace('_', '.', $m[1]) : 'iOS';
        } elseif (str_contains($lower, 'android')) {
            $os = preg_match('/Android (\d+(?:\.\d+)?)/i', $ua, $m) ? 'Android ' . $m[1] : 'Android';
        } elseif (str_contains($lower, 'windows nt 10.0')) {
            $os = 'Windows 10/11';
        } elseif (str_contains($lower, 'windows nt 6.3')) {
            $os = 'Windows 8.1';
        } elseif (str_contains($lower, 'windows nt 6.2')) {
            $os = 'Windows 8';
        } elseif (str_contains($lower, 'windows nt 6.1')) {
            $os = 'Windows 7';
        } elseif (str_contains($lower, 'windows')) {
            $os = 'Windows';
        } elseif (str_contains($lower, 'mac os x') || str_contains($lower, 'macintosh')) {
            $os = 'macOS';
        } elseif (str_contains($lower, 'linux')) {
            $os = 'Linux';
        } elseif (str_contains($lower, 'crios')) {
            $os = 'iOS';
        }

        // 浏览器（微信/QQ/UC 等内嵌浏览器优先，其次主流内核）
        $browser = '未知';
        if (self::isBot($ua)) {
            $browser = '爬虫/机器人';
        } elseif (str_contains($lower, 'micromessenger')) {
            $browser = '微信';
        } elseif (preg_match('/(?:qqbrowser|mqqbrowser)/i', $ua) === 1 || str_contains($lower, ' qq/')) {
            $browser = 'QQ浏览器';
        } elseif (str_contains($lower, 'weibo')) {
            $browser = '微博';
        } elseif (str_contains($lower, 'ucbrowser') || str_contains($lower, 'ucweb')) {
            $browser = 'UC浏览器';
        } elseif (str_contains($lower, 'quark')) {
            $browser = '夸克';
        } elseif (str_contains($lower, 'baiduboxapp') || str_contains($lower, 'baidubrowser')) {
            $browser = '百度APP';
        } elseif (str_contains($lower, 'edg/') || str_contains($lower, 'edge/')) {
            $browser = 'Edge';
        } elseif (str_contains($lower, 'opr/') || str_contains($lower, 'opera')) {
            $browser = 'Opera';
        } elseif (str_contains($lower, 'firefox/') || str_contains($lower, 'fxios/')) {
            $browser = 'Firefox';
        } elseif (str_contains($lower, 'chrome/') || str_contains($lower, 'crios/')) {
            $browser = 'Chrome';
        } elseif (str_contains($lower, 'safari/')) {
            $browser = 'Safari';
        } elseif (str_contains($lower, 'msie') || str_contains($lower, 'trident/')) {
            $browser = 'IE';
        }

        return ['device' => $device, 'os' => $os, 'browser' => $browser];
    }

    /**
     * 来源分类与搜索引擎识别
     *
     * @return array{source_type:string,search_engine:string,referer_host:string,referer:string}
     */
    public static function classifyReferer(string $referer, string $siteHost): array
    {
        $empty = ['source_type' => 'direct', 'search_engine' => '', 'referer_host' => '', 'referer' => ''];
        $referer = trim($referer);
        if ($referer === '') {
            return $empty;
        }
        $parts = parse_url($referer);
        if (!is_array($parts) || empty($parts['host'])) {
            return $empty;
        }
        $host = strtolower((string)$parts['host']);
        // 丢弃查询串与片段，避免把 token / 会话参数写入统计表
        $path = isset($parts['path']) && is_string($parts['path']) ? $parts['path'] : '/';
        $scheme = isset($parts['scheme']) && in_array(strtolower((string)$parts['scheme']), ['http', 'https'], true)
            ? strtolower((string)$parts['scheme']) : 'https';
        $clean = mb_substr($scheme . '://' . $host . $path, 0, 512);

        if ($host === strtolower($siteHost)) {
            return ['source_type' => 'internal', 'search_engine' => '', 'referer_host' => $host, 'referer' => $clean];
        }
        $engine = '';
        foreach (self::SEARCH_ENGINES as $domain => $label) {
            if ($host === $domain || str_ends_with($host, '.' . $domain)) {
                $engine = $label;
                break;
            }
        }
        if ($engine !== '') {
            return ['source_type' => 'search', 'search_engine' => $engine, 'referer_host' => $host, 'referer' => $clean];
        }
        return ['source_type' => 'external', 'search_engine' => '', 'referer_host' => $host, 'referer' => $clean];
    }

    /** 规范化页面路径：只保留 path，移除查询串与片段，防敏感参数落库 */
    public static function cleanPagePath(string $raw): string
    {
        $raw = trim($raw);
        if ($raw === '') {
            return '/';
        }
        if (!str_starts_with($raw, '/')) {
            $parts = parse_url($raw);
            $raw = is_array($parts) && isset($parts['path']) ? (string)$parts['path'] : '/';
        } else {
            $question = strpos($raw, '?');
            if ($question !== false) {
                $raw = substr($raw, 0, $question);
            }
            $hash = strpos($raw, '#');
            if ($hash !== false) {
                $raw = substr($raw, 0, $hash);
            }
        }
        if ($raw === '') {
            $raw = '/';
        }
        return mb_substr($raw, 0, 191);
    }

    /** IP 脱敏展示（IPv4 保留前两段；IPv6 保留前 32 位） */
    public static function maskIp(string $ip): string
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            $seg = explode('.', $ip);
            return ($seg[0] ?? '*') . '.' . ($seg[1] ?? '*') . '.*.*';
        }
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
            $parts = explode(':', $ip);
            return ($parts[0] ?? '') . ':' . ($parts[1] ?? '') . '::*';
        }
        return '*';
    }
}
