<?php
/**
 * 主题 / 插件 安装·卸载·删除统一门面（V108）
 *
 * 状态取值全项目一致：installed / not_installed / failed。
 *   - install  ：写 installed + installed_version + installed_at；
 *   - uninstall：写 not_installed，保留 installed_version，不删文件、不删表；
 *   - delete   ：先卸载归状态 → AppCenterInstaller 备份并删目录/记录/基线 → 删状态行。
 *
 * 删除是 fail-closed 双闸：只有应用中心下载过的扩展（AppCenterStore 有记录）
 * 且 confirm_text === slug 才允许删除；随包/内置扩展一律 403。
 * 当前 active 主题禁止卸载/删除（409），因此 active_theme 永不指向未安装主题。
 *
 * 本服务只做语义归一化，不修改 Plugin::scanAll() / Theme::discover() 的输出结构。
 */

declare(strict_types=1);

namespace Hublog\Core;

class ExtensionInstallService
{
    /** @return array<int,array<string,mixed>> 主题 + 插件统一列表（type 为空返回两类） */
    public static function list(string $type = ''): array
    {
        $normalized = self::normalizeType($type, true);
        $items = [];
        if ($normalized === '' || $normalized === 'theme') {
            $items = array_merge($items, self::listThemes());
        }
        if ($normalized === '' || $normalized === 'plugin') {
            $items = array_merge($items, self::listPlugins());
        }
        return $items;
    }

    /** 安装：插件走 PluginLifecycle，主题写 theme_states；成功后自动建完整性基线。 */
    public static function install(string $type, string $slug): array
    {
        $type = self::normalizeType($type);
        self::assertValidSlug($slug);
        self::assertDirExists($type, $slug);
        $result = $type === 'plugin' ? self::installPlugin($slug) : self::installTheme($slug);
        self::tryBuildBaseline($type, $slug);
        return $result;
    }

    /**
     * 安装成功后自动拍一份文件基线，让「校验」开箱可用。
     *
     * - 应用中心在线安装已在 AppCenterInstaller 内建基线；这里覆盖「本机已有源码的登记安装」路径。
     * - 幂等：已有基线不重建，避免重复安装把已篡改文件的证据洗白。
     * - 降级：基线是完整性辅助能力，失败只记日志，绝不影响安装结果（安装本身已经成功）。
     */
    private static function tryBuildBaseline(string $type, string $slug): void
    {
        try {
            if (AppCenterStore::hasBaseline($type, $slug)) {
                return;
            }
            $root = $type === 'theme'
                ? Theme::rootPath() . $slug
                : dirname(__DIR__, 2) . '/plugins/' . $slug;
            AppCenterStore::buildBaseline($type, $slug, $root);
        } catch (\Throwable $e) {
            error_log('[ExtensionInstallService] 自动建基线失败（不影响安装）' . $type . '/' . $slug . ': ' . $e->getMessage());
        }
    }

    /** 卸载：留文件、留表、保留 installed_version；active 主题 409。 */
    public static function uninstall(string $type, string $slug): array
    {
        $type = self::normalizeType($type);
        self::assertValidSlug($slug);
        self::assertDirExists($type, $slug);
        if ($type === 'theme') {
            self::assertNotActiveTheme($slug);
        }
        if ($type === 'plugin') {
            $result = PluginLifecycle::uninstall($slug, false, '');
            if (($result['install_status'] ?? '') !== 'not_installed') {
                throw new \RuntimeException((string)($result['reason'] ?? '插件卸载失败'), 500);
            }
        } else {
            ThemeStateRepository::upsert($slug, [
                'install_status' => 'not_installed',
                'last_error' => '',
            ]);
        }
        return [
            'type' => $type,
            'slug' => $slug,
            'install_status' => 'not_installed',
            'enabled' => false,
            'data_kept' => true,
        ];
    }

    /** 删除：仅应用中心扩展可删，confirm_text 必须与 slug 完全一致。 */
    public static function delete(string $type, string $slug, string $confirmText): array
    {
        $type = self::normalizeType($type);
        self::assertValidSlug($slug);
        if (!hash_equals($slug, $confirmText)) {
            throw new \RuntimeException('确认文本与扩展标识不一致，已拒绝删除', 400);
        }
        self::assertDeletable($type, $slug);
        if ($type === 'theme') {
            self::assertNotActiveTheme($slug);
        }
        self::uninstall($type, $slug);
        try {
            $removed = AppCenterInstaller::uninstall($type, $slug);
        } catch (\Throwable $e) {
            throw new \RuntimeException('删除扩展失败：' . $e->getMessage(), 500);
        }
        self::removeState($type, $slug);
        return [
            'type' => $type,
            'slug' => $slug,
            'removed' => true,
            'backup' => $removed['backup'] ?? null,
        ];
    }

    /** 按 type 返回对应仓储类名（静态调用，避免实例化）。 */
    private static function repositoryFor(string $type): string
    {
        return $type === 'theme' ? ThemeStateRepository::class : PluginStateRepository::class;
    }

    /** @return array<int,array<string,mixed>> */
    private static function listThemes(): array
    {
        $states = ThemeStateRepository::allStates();
        $current = Theme::current();
        $items = [];
        foreach (Theme::discover() as $theme) {
            $slug = (string)$theme['id'];
            $state = $states[strtolower($slug)] ?? [];
            $items[] = self::row('theme', $theme, $slug, $state, $slug === $current);
        }
        return $items;
    }

    /** @return array<int,array<string,mixed>> */
    private static function listPlugins(): array
    {
        $states = PluginStateRepository::allStates();
        $items = [];
        foreach (Plugin::scanAll() as $plugin) {
            $slug = (string)$plugin['name'];
            $state = $states[strtolower($slug)] ?? [];
            $items[] = self::row('plugin', $plugin, $slug, $state, false);
        }
        return $items;
    }

    /** @param array<string,mixed> $source @param array<string,mixed> $state @return array<string,mixed> */
    private static function row(
        string $type,
        array $source,
        string $slug,
        array $state,
        bool $active
    ): array {
        $managed = AppCenterStore::install($type, $slug) !== null;
        return [
            'type' => $type,
            'slug' => $slug,
            'title' => (string)($type === 'theme' ? ($source['name'] ?? $slug) : ($source['title'] ?? $slug)),
            'version' => (string)($source['version'] ?? ''),
            'description' => (string)($source['description'] ?? ''),
            'preview' => (string)($source['preview'] ?? ''),
            'install_status' => (string)($state['install_status'] ?? 'not_installed'),
            'installed_version' => (string)($state['installed_version'] ?? ''),
            'enabled' => $active ? true : (bool)($source['enabled'] ?? false),
            'active' => $active,
            'valid' => (bool)($source['valid'] ?? true),
            'managed' => $managed,
            'deletable' => $managed,
            // 插件是否声明了后台设置页：列表据此显示「设置」入口（主题恒为 false）
            'has_settings' => $type === 'plugin' && !empty($source['has_settings']),
            'issues' => array_values($source['issues'] ?? []),
            'last_error' => (string)($state['last_error'] ?? ''),
        ];
    }

    /** @return array<string,mixed> */
    private static function installTheme(string $slug): array
    {
        $themes = [];
        foreach (Theme::discover() as $theme) {
            $themes[(string)$theme['id']] = $theme;
        }
        $theme = $themes[$slug] ?? [];
        if (($theme['valid'] ?? false) !== true) {
            throw new \RuntimeException(
                '主题清单或契约不完整，拒绝安装：' . implode('；', array_slice($theme['issues'] ?? [], 0, 3)),
                422
            );
        }
        $version = (string)($theme['version'] ?? '');
        $repo = self::repositoryFor('theme');
        $repo::upsert($slug, [
            'enabled' => 1,
            'install_status' => 'installed',
            'installed_version' => $version,
            'last_error' => '',
            'installed_at' => date('Y-m-d H:i:s'),
        ]);
        return [
            'type' => 'theme',
            'slug' => $slug,
            'install_status' => 'installed',
            'installed_version' => $version,
        ];
    }

    /** @return array<string,mixed> */
    private static function installPlugin(string $slug): array
    {
        $result = PluginLifecycle::install($slug);
        if (($result['install_status'] ?? '') !== 'installed') {
            throw new \RuntimeException((string)($result['reason'] ?? '插件安装失败'), 500);
        }
        return [
            'type' => 'plugin',
            'slug' => $slug,
            'install_status' => 'installed',
            'installed_version' => (string)($result['installed_version'] ?? ''),
            'applied' => $result['applied'] ?? [],
        ];
    }

    /** fail-closed：只有应用中心下载记录存在的扩展可删。 */
    private static function assertDeletable(string $type, string $slug): void
    {
        if (AppCenterStore::install($type, $slug) === null) {
            throw new \RuntimeException('内置扩展不可删除，仅应用中心下载的扩展支持删除', 403);
        }
    }

    /** 当前 active 主题禁止卸载 / 删除，避免 active_theme 指向未安装主题。 */
    private static function assertNotActiveTheme(string $slug): void
    {
        if ($slug === Theme::current()) {
            throw new \RuntimeException('该主题正在使用中，请先切换主题后再操作', 409);
        }
    }

    /** 删除后清理状态行；plugin_states 没有 remove()，按同口径直接删行并失效缓存。 */
    private static function removeState(string $type, string $slug): void
    {
        $repo = self::repositoryFor($type);
        if ($type === 'theme') {
            $repo::remove($slug);
            return;
        }
        Database::delete('plugin_states', '`plugin_name` = ?', [$slug]);
        Cache::delete($repo::CACHE_KEY);
    }

    /** 目录不存在时 404，避免对非法路径写状态。 */
    private static function assertDirExists(string $type, string $slug): void
    {
        if ($type === 'theme') {
            foreach (Theme::discover() as $theme) {
                if ((string)$theme['id'] === $slug) {
                    return;
                }
            }
        } else {
            foreach (Plugin::scanAll() as $plugin) {
                if ((string)$plugin['name'] === $slug) {
                    return;
                }
            }
        }
        throw new \RuntimeException('扩展目录不存在: ' . $slug, 404);
    }

    /** type 白名单；allowEmpty 仅供 list() 使用。 */
    private static function normalizeType(string $type, bool $allowEmpty = false): string
    {
        $type = strtolower(trim($type));
        if ($type === '' && $allowEmpty) {
            return '';
        }
        if (!in_array($type, ['theme', 'plugin'], true)) {
            throw new \InvalidArgumentException('扩展类型不合法，仅支持 theme / plugin');
        }
        return $type;
    }

    /** slug 即主题 id / 插件目录名，拒绝路径穿越。 */
    private static function assertValidSlug(string $slug): void
    {
        if (preg_match('/^[A-Za-z0-9_-]{1,64}$/', $slug) !== 1) {
            throw new \InvalidArgumentException('扩展标识不合法: ' . $slug);
        }
    }
}
