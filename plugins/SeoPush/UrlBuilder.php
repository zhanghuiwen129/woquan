<?php
/**
 * SeoPush URL 构造
 *
 * 关键约束（已核对源码）：
 *  - UrlRule::postPath() 只产出"干净路径"，不含 base / index.php；
 *  - PathResolver::pageUrl() 内部已拼 origin，返回的就是绝对 URL，禁止再拼 origin；
 *  - PathResolver::origin() 仅用于 IndexNow 请求体里的 host 字段。
 */
declare(strict_types=1);

namespace Hublog\Plugin\SeoPush;

use Hublog\Core\Cache;
use Hublog\Core\Database;
use Hublog\Core\PathResolver;
use Hublog\Core\UrlRule;

final class UrlBuilder
{
    /** 站点设置：与前台 index.php 同源（settings 表 + site_settings 缓存） */
    public static function siteSettings(): array
    {
        try {
            $cached = Cache::remember('site_settings', static function (): array {
                return self::querySettings();
            }, 3600);
            return is_array($cached) ? $cached : [];
        } catch (\Throwable $e) {
            Cache::delete('site_settings');
            return self::querySettings();
        }
    }

    /** @return array<string,string> */
    private static function querySettings(): array
    {
        $rows = Database::fetchAll('SELECT `key`, `value` FROM settings');
        $out = [];
        foreach ($rows as $row) {
            $out[(string)($row['key'] ?? '')] = (string)($row['value'] ?? '');
        }
        return $out;
    }

    /** 动态详情页绝对 URL（已含 origin、base 与 index.php 前缀决策） */
    public static function postUrl(int $postId): string
    {
        if ($postId <= 0) {
            return '';
        }
        $settings = self::siteSettings();
        $path = UrlRule::postPath($postId, $settings);
        return PathResolver::pageUrl($path, $settings, [], PathResolver::baseUrl());
    }

    /**
     * IndexNow 的 host 字段（不带协议、不带路径）。
     * 优先用后台配置；未配置时从站点 origin 推导。
     */
    public static function indexNowHost(array $cfg): string
    {
        $host = trim(Config::get($cfg, 'seo_push_indexnow_host'));
        if ($host === '') {
            $origin = PathResolver::origin(self::siteSettings());
            $parts = parse_url($origin);
            $host = (string)($parts['host'] ?? '');
            if (isset($parts['port'])) {
                $host .= ':' . (int)$parts['port'];
            }
        }
        $host = preg_replace('#^[a-z][a-z0-9+.\-]*://#i', '', trim($host)) ?? '';
        $host = trim(explode('/', $host)[0]);
        return str_contains($host, '@') ? '' : $host;
    }
}
