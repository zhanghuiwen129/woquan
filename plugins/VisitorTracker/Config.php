<?php
/**
 * VisitorTracker 插件配置读取（plugin_configs，plugin_name = VisitorTracker）
 *
 * 后台设置页复用核心 /api/admin/plugin-config，插件本身不写保存接口；
 * 读取走 Cache::remember('visitor_tracker_settings', ..., 60)，与 SeoPush 同范式。
 */
declare(strict_types=1);

namespace Hublog\Plugin\VisitorTracker;

use Hublog\Core\Cache;
use Hublog\Core\PluginConfigRepository;

final class Config
{
    public const PLUGIN = 'VisitorTracker';
    public const CACHE_KEY = 'visitor_tracker_settings';

    public const DEFAULTS = [
        'visitor_tracker_enabled'       => '1',
        'visitor_tracker_dedupe_sec'    => '30',
        'visitor_tracker_online_min'    => '5',
        'visitor_tracker_retention_days'=> '90',
        'visitor_tracker_heartbeat_sec' => '60',
        'visitor_tracker_count_bots'    => '0',
        'visitor_tracker_mask_ip'       => '1',
    ];

    /** @return array<string,string> */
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

    public static function flag(array $cfg, string $key): bool
    {
        $v = $cfg[$key] ?? '0';
        return $v === true || $v === 1 || $v === '1';
    }

    public static function positiveInt(array $cfg, string $key, int $default, int $max = 3650): int
    {
        $v = (int)($cfg[$key] ?? $default);
        return $v > 0 ? min($v, $max) : $default;
    }
}
