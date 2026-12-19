<?php
/**
 * Hublog 增量数据库迁移方法集合 (V114)
 *
 * V114 —— 成长等级默认模板显式化。
 *   - user_levels 新增 is_default：区分「源码默认等级」与「部署者自定义等级」，
 *     后台据此展示默认标记，并提供「查看默认模板 / 一键恢复默认六级」。
 *   - 六级默认配置统一由 LevelDefaults 提供：V111 的旧 seed 已是六级，
 *     本次只是把模板抽成单一真相源并补默认标记，不改动任何已有等级门槛。
 *
 * 幂等性：ADD COLUMN 先查 information_schema；seed / 标记均按条件执行，重复跑不产生副作用。
 */

declare(strict_types=1);

namespace Hublog\Core;

trait MigrationBatchC9
{
    private static function migrate114(): void
    {
        self::log('开始 V114：成长等级默认模板');

        $db = Database::getInstance();
        $hasColumn = (int)Database::fetchColumn(
            "SELECT COUNT(*) FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'user_levels' AND COLUMN_NAME = 'is_default'"
        );
        if ($hasColumn === 0) {
            try {
                $db->exec("ALTER TABLE `user_levels`
                    ADD COLUMN `is_default` tinyint(1) NOT NULL DEFAULT '0'
                    COMMENT '是否源码内置默认等级（1默认 0自定义）' AFTER `level_locked`");
            } catch (\Throwable $e) {
                // 并发下其他进程已经加过：以自检为准，不吞掉真正的失败
                self::log('V114 is_default 加列跳过：' . $e->getMessage());
            }
        }

        $check = (int)Database::fetchColumn(
            "SELECT COUNT(*) FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'user_levels' AND COLUMN_NAME = 'is_default'"
        );
        if ($check === 0) {
            throw new \RuntimeException('V114 自检失败：user_levels.is_default 不存在');
        }

        // 只补缺失等级，不覆盖站点已有配置；老库的默认六级按名字补标记。
        LevelDefaults::seedIfMissing();
        LevelDefaults::markSeededDefaults();

        self::log('V114 完成：默认六级模板已就绪（Lv1~Lv6）');
    }
}
