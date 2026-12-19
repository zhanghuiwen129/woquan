<?php
/**
 * SeoPush 配置读取（plugin_configs，plugin_name = SeoPush）
 *
 * 后台设置页复用核心 /api/admin/plugin-config，插件本身不写保存接口；
 * 读取统一走 Cache::remember('seo_push_settings', ..., 60)，与团队约定一致。
 */
declare(strict_types=1);

namespace Hublog\Plugin\SeoPush;

use Hublog\Core\Cache;
use Hublog\Core\PluginConfigRepository;

final class Config
{
    public const PLUGIN = 'SeoPush';
    public const CACHE_KEY = 'seo_push_settings';

    /** 全部配置键的默认值；键名一律 snake_case */
    public const DEFAULTS = [
        'seo_push_enabled'              => '0',

        'seo_push_baidu_enabled'        => '0',
        'seo_push_baidu_site'           => '',
        'seo_push_baidu_token'          => '',
        'seo_push_baidu_endpoint'       => 'https://data.zz.baidu.com/urls',
        'seo_push_baidu_batch'          => '2000',

        'seo_push_indexnow_enabled'     => '0',
        'seo_push_indexnow_host'        => '',
        'seo_push_indexnow_key'         => '',
        'seo_push_indexnow_key_location'=> '',
        'seo_push_indexnow_endpoint'    => 'https://api.indexnow.org/indexnow',
        'seo_push_indexnow_batch'       => '10000',

        'seo_push_sogou_enabled'        => '0',
        'seo_push_sogou_site'           => '',
        'seo_push_sogou_token'          => '',
        'seo_push_sogou_endpoint'       => 'https://zhanzhang.sogou.com/push',
        'seo_push_sogou_type'           => 'n',
        'seo_push_sogou_batch'          => '2000',
        'seo_push_sogou_min_interval_sec' => '10',
        'seo_push_sogou_daily_cap'      => '10000',

        'seo_push_360_enabled'          => '0',
        'seo_push_360_site'             => '',
        'seo_push_360_token'            => '',
        'seo_push_360_endpoint'         => '',
        'seo_push_360_batch'            => '50',
        'seo_push_360_daily_cap'        => '500',

        'seo_push_retry_max'            => '2',
        'seo_push_http_timeout'         => '5',
        'seo_push_log_retention_days'   => '30',
        'seo_push_icp_filing'           => 'unknown',
    ];

    /**
     * 读取全量配置（默认值 + 已保存值）。缓存读取失败只降级回库，不影响功能。
     *
     * @return array<string,string>
     */
    public static function all(): array
    {
        try {
            $cached = Cache::remember(self::CACHE_KEY, static function (): array {
                return PluginConfigRepository::all(self::PLUGIN);
            }, 60);
            $raw = is_array($cached) ? $cached : [];
        } catch (\Throwable $e) {
            Cache::delete(self::CACHE_KEY);
            $raw = [];
        }
        $out = self::DEFAULTS;
        foreach ($raw as $key => $value) {
            if (is_string($key) && array_key_exists($key, $out)) {
                $out[$key] = (string)$value;
            }
        }
        return $out;
    }

    public static function get(array $cfg, string $key, string $fallback = ''): string
    {
        $value = $cfg[$key] ?? $fallback;
        return is_scalar($value) ? (string)$value : $fallback;
    }

    /** '1' / 1 / true 均视为开启，对保存值与测试传值都宽容 */
    public static function isFlag(mixed $value): bool
    {
        return $value === true || $value === 1 || $value === '1';
    }

    public static function flag(array $cfg, string $key): bool
    {
        return self::isFlag($cfg[$key] ?? '0');
    }

    /** 正整数读取，非法值回落到默认值 */
    public static function positiveInt(array $cfg, string $key, int $default): int
    {
        $value = (int)self::get($cfg, $key, (string)$default);
        return $value > 0 ? $value : $default;
    }
}
