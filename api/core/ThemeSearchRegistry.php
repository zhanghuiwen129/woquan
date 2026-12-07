<?php
/**
 * 主题搜索注册表（2026-12-07 搜索专项 A0/T3）
 *
 * 面向"任意未来主题"的声明式搜索分派：主题/插件在各自目录放一个 search.json
 * 声明 provider / landing / capabilities，框架零改动即可接入。
 *
 * 【2026-12-07 修订 · 防串味】resolve() 的核心规则：
 *   - $scope 显式且合法 → 返回该 scope 对应的 provider
 *   - $scope 为空 → 直接返回 PostSearchProvider，**跳过主题/插件声明查找**
 *     理由：/api/search 是社区动态搜索的公开契约，5 套主题 modules/search.js 全部按
 *     posts 结构渲染。若因当前主题声明了 nav provider 就改吐站点结构，前端会崩。
 *     主题/插件声明仍用于 SSR 入口与 suggest/capabilities，不参与缺省搜索。
 *
 * 异常安全：坏 JSON / class 不存在 / 未实现接口 / 实例化抛错，一律 warning 后回退
 * PostSearchProvider，绝不 500。
 */

declare(strict_types=1);

namespace Hublog\Core;

final class ThemeSearchRegistry
{
    private const CACHE_KEY = 'theme_search_registry_v1';
    private const CACHE_TTL = 3600;

    /** @var array<string,array<string,mixed>>|null 单请求内缓存 */
    private static ?array $registry = null;

    /**
     * 解析给定主题/scope 的 provider 实例。
     *
     * @param string $theme 主题 id（Theme::current()）
     * @param string $scope 显式 scope（如 nav）；空串走 posts 兜底
     * @return SearchProviderInterface
     */
    public static function resolve(string $theme, string $scope = ''): SearchProviderInterface
    {
        // 【修订】空 scope 恒 posts，不让主题声明污染 /api/search 的 posts 契约
        if (trim($scope) === '') {
            return new PostSearchProvider();
        }
        $reg = self::all();
        // scope 命中：优先带 scope 键的声明，其次主题默认声明且 scope 与主题同名
        $entry = $reg[$scope] ?? null;
        if ($entry === null && isset($reg[$theme]) && ($reg[$theme]['scope'] ?? '') === $scope) {
            $entry = $reg[$theme];
        }
        if ($entry === null) {
            return new PostSearchProvider();
        }
        return self::instantiate($entry['provider'] ?? '', $entry['file'] ?? '');
    }

    /**
     * 取主题的 landing 路径（如导航主题 /search → /sites）。
     * 未声明返回空串。
     */
    public static function landing(string $theme): string
    {
        $entry = self::all()[$theme] ?? null;
        $landing = $entry['landing'] ?? '';
        return is_string($landing) && $landing !== '' ? $landing : '';
    }

    /** 取主题声明的能力（供前端/接口展示，不影响缺省搜索） */
    public static function capabilities(string $theme): array
    {
        $entry = self::all()[$theme] ?? null;
        $caps = $entry['capabilities'] ?? [];
        return is_array($caps) ? $caps : [];
    }

    /** provider 实例化：任何异常都回退 posts，绝不 500 */
    private static function instantiate(string $class, string $file = ''): SearchProviderInterface
    {
        // 插件类不在框架 AutoLoader 内：search.json 可用相对项目根的 file 显式引入
        if ($file !== '' && !class_exists($class, false)) {
            $path = dirname(__DIR__) . '/' . ltrim($file, '/');
            if (is_file($path)) {
                require_once $path;
            }
        }
        if ($class === '' || !class_exists($class)) {
            return new PostSearchProvider();
        }
        try {
            $obj = new $class();
            if ($obj instanceof SearchProviderInterface) {
                return $obj;
            }
            Logger::warning('[SearchRegistry] provider 未实现 SearchProviderInterface: ' . $class);
        } catch (\Throwable $e) {
            Logger::warning('[SearchRegistry] provider 实例化失败: ' . $class . ' - ' . $e->getMessage());
        }
        return new PostSearchProvider();
    }

    /**
     * 扫描 templates/{theme}/search.json 与 plugins/{plugin}/search.json。
     * 复用 Theme::discover() 的 glob 范式；惰性 + 缓存；坏文件 warning 跳过。
     *
     * @return array<string,array<string,mixed>> 键为主题 id 或显式 scope
     */
    private static function all(): array
    {
        if (self::$registry !== null) {
            return self::$registry;
        }
        $cached = Cache::remember(self::CACHE_KEY, static function () {
            $out = [];
            $roots = [
                'theme' => rtrim(Theme::rootPath(), '/\\'),
                'plugin' => dirname(__DIR__) . '/plugins',
            ];
            foreach ($roots as $kind => $root) {
                foreach (glob($root . '/*/search.json') ?: [] as $file) {
                    $id = basename(dirname($file));
                    $raw = @file_get_contents($file);
                    $meta = $raw === false ? null : json_decode($raw, true);
                    if (!is_array($meta) || empty($meta['provider']) || !is_string($meta['provider'])) {
                        if ($meta !== null) {
                            Logger::warning('[SearchRegistry] 忽略非法 search.json: ' . $file);
                        }
                        continue;
                    }
                    $entry = [
                        'provider' => $meta['provider'],
                        'file' => is_string($meta['file'] ?? null) ? $meta['file'] : '',
                        'landing' => is_string($meta['landing'] ?? null) ? $meta['landing'] : '',
                        'scope' => is_string($meta['scope'] ?? null) ? $meta['scope'] : '',
                        'capabilities' => is_array($meta['capabilities'] ?? null) ? $meta['capabilities'] : [],
                    ];
                    // 主题声明按主题 id 索引；插件声明用其 scope（无 scope 用插件 id）
                    $key = $kind === 'theme' ? $id : ($entry['scope'] !== '' ? $entry['scope'] : $id);
                    $out[$key] = $entry;
                }
            }
            return $out;
        }, self::CACHE_TTL);
        self::$registry = is_array($cached) ? $cached : [];
        return self::$registry;
    }

    /** 缓存失效点：切主题 / 插件启停 / 部署更新时调用 */
    public static function flush(): void
    {
        self::$registry = null;
        Cache::delete(self::CACHE_KEY);
    }
}
