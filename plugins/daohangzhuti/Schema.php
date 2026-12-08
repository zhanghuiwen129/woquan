<?php
/**
 * 导航插件自包含幂等迁移
 *
 * 背景：plugin_nav_* 表历史上由人工建表，未纳入核心 Migration 契约体系。
 * 因此插件在 init() 时自行检查并补齐结构，保证任何环境装上插件即可用。
 *
 * 设计约束：
 *   - 全程幂等：可重复执行，不丢数据
 *   - 异常安全：任一 DDL 失败只记录日志，不影响插件其余功能加载
 *   - 只在结构缺失时动手，已有数据零改动
 */

declare(strict_types=1);

namespace Hublog\Plugin\daohangzhuti;

use Hublog\Core\Database;
use Hublog\Core\Logger;

final class Schema
{
    private const VERSION_KEY = 'nav_schema_version';

    /** 站点表新增字段：列名 => DDL 定义 */
    private const SITE_COLUMNS = [
        'reject_reason'   => "VARCHAR(500) DEFAULT NULL COMMENT '驳回原因'",
        'is_pinned'       => "TINYINT(1) NOT NULL DEFAULT 0 COMMENT '是否置顶'",
        'pin_until'       => "DATETIME DEFAULT NULL COMMENT '置顶到期时间'",
        'pin_bid'         => "INT(11) NOT NULL DEFAULT 0 COMMENT '置顶竞价分'",
        'affiliate_url'   => "VARCHAR(500) DEFAULT NULL COMMENT 'CPS 推广链接'",
        'is_sponsored'    => "TINYINT(1) NOT NULL DEFAULT 0 COMMENT '赞助标记'",
        'is_paid_content' => "TINYINT(1) NOT NULL DEFAULT 0 COMMENT '付费内容标记'",
        'applicant_id'    => "INT(10) UNSIGNED DEFAULT NULL COMMENT '提交申请的用户ID'",
        'source'          => "VARCHAR(20) NOT NULL DEFAULT 'user' COMMENT '数据来源：preset预设导入 / user用户提交'",
    ];

    /** 分类表新增字段：英文名称（用于 /en/ 英文版直出，空则沿用中文名） */
    private const CATEGORY_COLUMNS = [
        'name_en' => "VARCHAR(50) DEFAULT NULL COMMENT '分类英文名称'",
    ];

    private const APPLY_TABLE_SQL = "CREATE TABLE IF NOT EXISTS plugin_nav_applications (
        `id` INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
        `user_id` INT(10) UNSIGNED DEFAULT NULL COMMENT '提交用户，游客为 NULL',
        `ip_hash` VARCHAR(64) DEFAULT NULL COMMENT 'IP 哈希，用于防滥用',
        `name` VARCHAR(100) NOT NULL,
        `url` VARCHAR(500) NOT NULL,
        `category_id` INT(10) UNSIGNED NOT NULL DEFAULT 0,
        `description` TEXT,
        `best_for` TEXT,
        `not_for` TEXT,
        `price` VARCHAR(100) DEFAULT NULL,
        `free_tier` VARCHAR(100) DEFAULT NULL,
        `status` TINYINT(4) NOT NULL DEFAULT 0 COMMENT '0待审核 1通过 2驳回',
        `reject_reason` VARCHAR(500) DEFAULT NULL,
        `reviewed_by` INT(10) UNSIGNED DEFAULT NULL,
        `reviewed_at` DATETIME DEFAULT NULL,
        `site_id` INT(10) UNSIGNED DEFAULT NULL COMMENT '通过后对应的站点ID',
        `created_at` DATETIME NOT NULL,
        `updated_at` DATETIME NOT NULL,
        PRIMARY KEY (`id`),
        KEY `idx_status_created` (`status`, `created_at`),
        KEY `idx_user` (`user_id`),
        KEY `idx_ip_hash` (`ip_hash`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";

    /** 付费推广位订单表（B 端：站长买置顶/推广，到期自动失效） */
    private const PROMOTION_TABLE_SQL = "CREATE TABLE IF NOT EXISTS plugin_nav_promotions (
        `id` INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
        `site_id` INT(10) UNSIGNED NOT NULL COMMENT '站点ID',
        `buyer_id` INT(10) UNSIGNED NOT NULL COMMENT '付款用户ID',
        `slot_type` ENUM('pinned','sponsored') NOT NULL COMMENT '位置：置顶/推广',
        `bid` INT(11) NOT NULL DEFAULT 0 COMMENT '置顶竞价分',
        `days` INT(11) NOT NULL DEFAULT 7 COMMENT '购买天数',
        `start_at` DATETIME NOT NULL COMMENT '生效时间',
        `expire_at` DATETIME NOT NULL COMMENT '到期时间',
        `order_no` VARCHAR(40) NOT NULL COMMENT '订单号',
        `amount` DECIMAL(10,2) NOT NULL DEFAULT '0.00' COMMENT '实付金额',
        `status` ENUM('active','expired','refunded') NOT NULL DEFAULT 'active',
        `created_at` DATETIME NOT NULL,
        `updated_at` DATETIME NOT NULL,
        PRIMARY KEY (`id`),
        UNIQUE KEY `uk_order_no` (`order_no`),
        KEY `idx_site_status` (`site_id`, `status`),
        KEY `idx_expire` (`status`, `expire_at`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";

    /** 当前结构版本；每次新增字段/表时 +1 */
    private const TARGET_VERSION = 4;

    public static function ensure(): void
    {
        try {
            if (self::currentVersion() >= self::TARGET_VERSION) {
                return;
            }
            self::ensureBaseTables();
            self::ensureSiteColumns();
            self::ensureCategoryColumns();
            self::ensureApplicationTable();
            self::ensurePromotionTable();
            self::setVersion(self::TARGET_VERSION);
        } catch (\Throwable $e) {
            Logger::error('[nav schema] 自升级失败: ' . $e->getMessage());
        }
    }

    private static function currentVersion(): int
    {
        try {
            $row = Database::fetchOne(
                "SELECT config_value FROM plugin_configs WHERE plugin_name = ? AND config_key = ? LIMIT 1",
                ['daohangzhuti', self::VERSION_KEY]
            );
            return $row ? (int)($row['config_value'] ?? 0) : 0;
        } catch (\Throwable $e) {
            return 0;
        }
    }

    private static function setVersion(int $version): void
    {
        $exists = Database::fetchOne(
            "SELECT id FROM plugin_configs WHERE plugin_name = ? AND config_key = ? LIMIT 1",
            ['daohangzhuti', self::VERSION_KEY]
        );
        if ($exists) {
            Database::query(
                "UPDATE plugin_configs SET config_value = ?, updated_at = NOW() WHERE plugin_name = ? AND config_key = ?",
                [(string)$version, 'daohangzhuti', self::VERSION_KEY]
            );
            return;
        }
        Database::insert('plugin_configs', [
            'plugin_name' => 'daohangzhuti',
            'config_key' => self::VERSION_KEY,
            'config_value' => (string)$version,
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
    }

    /** 旧环境补基础表（列定义与历史 CREATE TABLE 保持一致） */
    private static function ensureBaseTables(): void
    {
        Database::query("CREATE TABLE IF NOT EXISTS plugin_nav_categories (
            `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
            `name` varchar(50) NOT NULL,
            `name_en` varchar(50) DEFAULT NULL COMMENT '分类英文名称',
            `description` text,
            `icon` varchar(100) DEFAULT NULL,
            `sort_order` int(11) NOT NULL DEFAULT '0',
            `status` tinyint(4) NOT NULL DEFAULT '1',
            PRIMARY KEY (`id`),
            KEY `idx_status_sort` (`status`, `sort_order`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        Database::query("CREATE TABLE IF NOT EXISTS plugin_nav_sites (
            `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
            `category_id` int(10) unsigned NOT NULL DEFAULT '0',
            `name` varchar(100) NOT NULL,
            `url` varchar(500) NOT NULL,
            `category` varchar(50) DEFAULT NULL,
            `icon` varchar(500) DEFAULT NULL,
            `description` text,
            `best_for` text,
            `not_for` text,
            `price` varchar(100) DEFAULT NULL,
            `price_checked_at` datetime DEFAULT NULL,
            `last_verified_at` datetime DEFAULT NULL,
            `free_tier` varchar(100) DEFAULT NULL,
            `sort_order` int(11) NOT NULL DEFAULT '0',
            `status` tinyint(4) NOT NULL DEFAULT '1',
            `clicks` int(11) NOT NULL DEFAULT '0',
            `created_at` datetime NOT NULL,
            `updated_at` datetime NOT NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `uk_url` (`url`),
            KEY `idx_cat_status_sort` (`category_id`, `status`, `sort_order`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    }

    private static function ensureSiteColumns(): void
    {
        foreach (self::SITE_COLUMNS as $name => $definition) {
            if (self::columnExists('plugin_nav_sites', $name)) {
                continue;
            }
            try {
                Database::query("ALTER TABLE plugin_nav_sites ADD COLUMN `{$name}` {$definition}");
            } catch (\Throwable $e) {
                Logger::error("[nav schema] 加字段 {$name} 失败: " . $e->getMessage());
            }
        }
        self::tryAddIndex('plugin_nav_sites', 'idx_nav_pin', ['is_pinned', 'sort_order']);
    }

    private static function ensureCategoryColumns(): void
    {
        foreach (self::CATEGORY_COLUMNS as $name => $definition) {
            if (self::columnExists('plugin_nav_categories', $name)) {
                continue;
            }
            try {
                Database::query("ALTER TABLE plugin_nav_categories ADD COLUMN `{$name}` {$definition}");
            } catch (\Throwable $e) {
                Logger::error("[nav schema] 分类表加字段 {$name} 失败: " . $e->getMessage());
            }
        }
    }

    private static function ensureApplicationTable(): void
    {
        try {
            Database::query(self::APPLY_TABLE_SQL);
        } catch (\Throwable $e) {
            Logger::error('[nav schema] 建申请表失败: ' . $e->getMessage());
        }
    }

    private static function ensurePromotionTable(): void
    {
        try {
            Database::query(self::PROMOTION_TABLE_SQL);
        } catch (\Throwable $e) {
            Logger::error('[nav schema] 建付费位表失败: ' . $e->getMessage());
        }
    }

    private static function columnExists(string $table, string $column): bool
    {
        // SHOW COLUMNS 的 LIKE 子句不接受占位符，改为取全量列在 PHP 侧判断
        $rows = Database::fetchAll("SHOW COLUMNS FROM `{$table}`");
        foreach ($rows as $row) {
            if (($row['Field'] ?? '') === $column) {
                return true;
            }
        }
        return false;
    }

    private static function indexExists(string $table, string $index): bool
    {
        $rows = Database::fetchAll("SHOW INDEX FROM `{$table}`");
        foreach ($rows as $row) {
            if (($row['Key_name'] ?? '') === $index) {
                return true;
            }
        }
        return false;
    }

    private static function tryAddIndex(string $table, string $index, array $columns): void
    {
        if (self::indexExists($table, $index)) {
            return;
        }
        $cols = implode(', ', array_map(static fn($c) => "`{$c}`", $columns));
        try {
            Database::query("CREATE INDEX `{$index}` ON `{$table}` ({$cols})");
        } catch (\Throwable $e) {
            // 索引非必需，失败不影响功能
        }
    }
}
