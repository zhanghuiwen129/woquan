<?php
/**
 * 主题安装状态仓储（V108）
 *
 * theme_states 是主题安装状态的唯一可信源；Cache('theme_states', 300s) 只是读缓存，
 * 任何写操作都删除缓存键，下一次读取从 DB 重建。
 *
 * 读路径 fail-close：迁移未执行或 DB 临时不可用时 allStates() 返回空表，
 * 上层一律把主题视为「未安装」，不会把读降级误判成已安装。
 * 写路径失败抛异常，由控制器给出明确错误，绝不假装写入成功。
 *
 * 注意：主题的「启用」唯一真源是 settings.active_theme（Theme::current()），
 * 表里的 enabled 字段仅为与 plugin_states 结构对称而保留。
 */

declare(strict_types=1);

namespace Hublog\Core;

class ThemeStateRepository
{
    public const CACHE_KEY = 'theme_states';

    private const CACHE_TTL = 300;

    /** 允许写入 theme_states 的字段白名单，防止调用方拼出任意列 */
    private const WRITABLE_FIELDS = [
        'enabled', 'install_status', 'installed_version', 'last_error', 'installed_at',
    ];

    /**
     * 全量状态表；读取失败时返回空表（fail-close = 未安装）。
     *
     * @return array<string,array<string,mixed>> 键为小写主题 id
     */
    public static function allStates(): array
    {
        try {
            /** @var array<string,array<string,mixed>> $states */
            $states = Cache::remember(self::CACHE_KEY, static function (): array {
                $result = [];
                foreach (Database::fetchAll('SELECT * FROM `theme_states`') as $row) {
                    $id = strtolower((string)($row['theme_id'] ?? ''));
                    if ($id !== '') {
                        $result[$id] = $row;
                    }
                }
                return $result;
            }, self::CACHE_TTL);
            if (!is_array($states)) {
                error_log('[Hublog ThemeState] 缓存状态格式异常，按未安装处理'); // @allow-error-log
                return [];
            }
            return $states;
        } catch (\Throwable $e) {
            // 读降级必须留痕，Logger 自身在 DB 异常时可能不可用。
            error_log('[Hublog ThemeState] 读取状态失败，按未安装处理: ' . $e->getMessage()); // @allow-error-log
            return [];
        }
    }

    /** 读取单个主题状态；无状态行或读失败均返回 null（上层视为未安装）。 */
    public static function get(string $id): ?array
    {
        $states = self::allStates();
        return $states[strtolower(trim($id))] ?? null;
    }

    /**
     * 主题是否处于激活态：只认 Theme::current()，不读 enabled 列（避免双真源）。
     */
    public static function isEnabled(string $id): bool
    {
        return trim($id) === Theme::current();
    }

    /**
     * 增量更新状态行（白名单字段）；首次出现时用默认行补齐后再更新。
     *
     * @param array<string,mixed> $fields
     */
    public static function upsert(string $id, array $fields): void
    {
        $id = self::assertValidId($id);
        $patch = [];
        foreach ($fields as $key => $value) {
            $field = (string)$key;
            if (!in_array($field, self::WRITABLE_FIELDS, true)) {
                throw new \InvalidArgumentException('非法状态字段: ' . $field);
            }
            $patch[$field] = $value;
        }
        if ($patch === []) {
            return;
        }

        try {
            $exists = (int)Database::fetchColumn(
                'SELECT COUNT(*) FROM `theme_states` WHERE `theme_id` = ?',
                [$id]
            );
            if ($exists === 0) {
                Database::insert('theme_states', array_merge([
                    'theme_id' => $id,
                    'enabled' => 1,
                    'install_status' => 'not_installed',
                    'installed_version' => '',
                    'last_error' => '',
                    'installed_at' => null,
                ], $patch));
            } else {
                Database::update('theme_states', $patch, '`theme_id` = ?', [$id]);
            }
            self::invalidateCache();
        } catch (\Throwable $e) {
            Logger::error('[Hublog ThemeState] 写入状态失败 ' . $id . ': ' . $e->getMessage());
            throw $e;
        }
    }

    /** 删除状态行（仅「删除扩展」流程调用；卸载必须保留状态行）。 */
    public static function remove(string $id): void
    {
        $id = self::assertValidId($id);
        try {
            Database::delete('theme_states', '`theme_id` = ?', [$id]);
            self::invalidateCache();
        } catch (\Throwable $e) {
            Logger::error('[Hublog ThemeState] 删除状态失败 ' . $id . ': ' . $e->getMessage());
            throw $e;
        }
    }

    /** 主题 id 白名单：目录名，支持连字符/下划线，最长 64。 */
    private static function assertValidId(string $id): string
    {
        $id = trim($id);
        if (preg_match('/^[A-Za-z0-9_-]{1,64}$/', $id) !== 1) {
            throw new \InvalidArgumentException('无效的主题 ID: ' . $id);
        }
        return $id;
    }

    private static function invalidateCache(): void
    {
        Cache::delete(self::CACHE_KEY);
    }
}
