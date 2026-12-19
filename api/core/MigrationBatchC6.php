<?php
/**
 * Hublog 增量数据库迁移方法集合 (V111)
 *
 * V111 —— 成长经验系统：
 *   - 五张新表：user_levels（等级配置）/ exp_rules（经验规则）/ exp_logs（经验流水）
 *     / exp_quotas（日限原子计数）/ level_logs（升降级历史）
 *   - users 五字段：exp / level / level_at / below_since / level_locked
 *   - 默认 seed：6 个等级 + 6 条经验规则（策略后台可改，这里只给能跑起来的初值）
 *
 * 设计要点（与 docs/货币改名与成长经验系统方案.md 第三节一致）：
 *   - exp_logs 用 UNIQUE(user_id,event,biz_id) 挡「同一事件重复回调重复加经验」；
 *   - exp_quotas 用 UNIQUE(user_id,event,stat_date) 支撑原子日限扣减；
 *   - level_logs 记录每次升降级/手动调整，可追溯；
 *   - 所有 DDL 先 information_schema 判存在再执行，重复执行幂等；
 *   - 末尾统一自检，缺失即抛异常，绝不静默推进版本号。
 */

declare(strict_types=1);

namespace Hublog\Core;

trait MigrationBatchC6
{
    /**
     * V111 —— 成长经验系统表与字段。
     */
    private static function migrate111(): void
    {
        self::log('开始 V111：成长经验系统');

        // ---------- ① 五张新表 ----------
        $tables = [
            'user_levels' => "CREATE TABLE IF NOT EXISTS `user_levels` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `level` tinyint(3) unsigned NOT NULL COMMENT '等级序号，1 起，越大越高',
  `name` varchar(30) NOT NULL DEFAULT '' COMMENT '等级名（如：见习/骨干/元老）',
  `exp_required` int(10) unsigned NOT NULL DEFAULT '0' COMMENT '所需经验（0=不要求）',
  `points_required` int(10) unsigned NOT NULL DEFAULT '0' COMMENT '所需积分门槛（0=不要求；拥有即达标，不消耗）',
  `balance_required` decimal(10,2) NOT NULL DEFAULT '0.00' COMMENT '所需余额门槛（0=不要求；默认仅私有判定）',
  `reward_badge_id` int(10) unsigned NOT NULL DEFAULT '0' COMMENT '达标时颁发的徽章ID（0=不发）',
  `perks_json` text COMMENT '权益预留配置JSON（解锁圈子/折扣/专属标识等，一期只读）',
  `protect_days` int(10) unsigned NOT NULL DEFAULT '30' COMMENT '升级后保护天数，期内不降级（0=无保护）',
  `degrade_buffer_days` int(10) unsigned NOT NULL DEFAULT '7' COMMENT '连续低于阈值多少天才真正降级（0=立即）',
  `no_degrade_below` tinyint(3) unsigned NOT NULL DEFAULT '1' COMMENT '低于此等级不降级（前段纯正向激励）',
  `level_locked` tinyint(1) NOT NULL DEFAULT '0' COMMENT '该等级是否锁定（预留：锁定后暂停自动晋升到此级）',
  `is_default` tinyint(1) NOT NULL DEFAULT '0' COMMENT '是否源码内置默认等级（1默认 0自定义）',
  `public_balance` tinyint(1) NOT NULL DEFAULT '0' COMMENT '余额门槛是否公开展示（0=仅私有判定，防暴露余额区间）',
  `status` tinyint(1) NOT NULL DEFAULT '1' COMMENT '1启用 0停用',
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_level` (`level`),
  KEY `idx_status_level` (`status`, `level`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='成长等级配置表'",

            'exp_rules' => "CREATE TABLE IF NOT EXISTS `exp_rules` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `event` varchar(50) NOT NULL COMMENT '行为标识（独立字典，如 signin/post/comment/like_received）',
  `name` varchar(50) NOT NULL DEFAULT '' COMMENT '规则展示名',
  `exp` int(10) NOT NULL DEFAULT '0' COMMENT '单次经验值（可为负，用于惩罚）',
  `daily_limit` int(10) unsigned NOT NULL DEFAULT '0' COMMENT '每日次数上限（0=不限）',
  `total_limit` int(10) unsigned NOT NULL DEFAULT '0' COMMENT '总量次数上限（0=不限）',
  `status` tinyint(1) NOT NULL DEFAULT '1' COMMENT '1启用 0停用',
  `sort` int(10) NOT NULL DEFAULT '0',
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_exp_event` (`event`),
  KEY `idx_status_sort` (`status`, `sort`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='经验来源规则表'",

            'exp_logs' => "CREATE TABLE IF NOT EXISTS `exp_logs` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` int(10) unsigned NOT NULL,
  `delta` int(11) NOT NULL DEFAULT '0' COMMENT '经验变动（正=获得 负=回滚）',
  `event` varchar(50) NOT NULL DEFAULT '' COMMENT '行为标识',
  `biz_id` bigint(20) unsigned NOT NULL DEFAULT '0' COMMENT '关联业务ID（帖子/订单/设备等，0=无）',
  `balance_after` int(10) NOT NULL DEFAULT '0' COMMENT '变动后经验累计',
  `remark` varchar(255) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_exp_once` (`user_id`, `event`, `biz_id`),
  KEY `idx_user_created` (`user_id`, `created_at`),
  KEY `idx_event` (`event`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='经验流水表（幂等唯一键防重复发放）'",

            'exp_quotas' => "CREATE TABLE IF NOT EXISTS `exp_quotas` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` int(10) unsigned NOT NULL,
  `event` varchar(50) NOT NULL,
  `stat_date` date NOT NULL COMMENT '统计日期（站点时区）',
  `used` int(10) unsigned NOT NULL DEFAULT '0' COMMENT '当日已用次数',
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_exp_quota` (`user_id`, `event`, `stat_date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='经验日限原子计数表'",

            'level_logs' => "CREATE TABLE IF NOT EXISTS `level_logs` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` int(10) unsigned NOT NULL,
  `from_level` tinyint(3) unsigned NOT NULL DEFAULT '0',
  `to_level` tinyint(3) unsigned NOT NULL DEFAULT '0',
  `reason` varchar(50) NOT NULL DEFAULT '' COMMENT 'upgrade/degrade/manual/rebuild',
  `snapshot_json` text COMMENT '触发时快照（exp/points/balance/各门槛），可追溯',
  `operator_id` int(10) unsigned NOT NULL DEFAULT '0' COMMENT '后台人工操作人（0=系统）',
  `remark` varchar(255) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_user_created` (`user_id`, `created_at`),
  KEY `idx_reason` (`reason`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='等级升降级历史表'",
        ];
        foreach ($tables as $name => $ddl) {
            try {
                $exists = (int)Database::fetchColumn(
                    "SELECT COUNT(*) FROM information_schema.TABLES
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?",
                    [$name]
                );
                if ($exists === 0) {
                    Database::getInstance()->exec($ddl);
                    self::log('V111：表 ' . $name . ' 已创建');
                }
            } catch (\Throwable $e) {
                error_log('[Hublog Migration V111 table ' . $name . '] ' . $e->getMessage());
                throw $e;
            }
        }

        // ---------- ② users 五字段 ----------
        $columns = [
            'exp'           => "ALTER TABLE `users` ADD COLUMN `exp` int(10) unsigned NOT NULL DEFAULT '0' COMMENT '成长经验累计' AFTER `points`",
            'level'         => "ALTER TABLE `users` ADD COLUMN `level` tinyint(3) unsigned NOT NULL DEFAULT '1' COMMENT '成长等级（与付费 vip_level 并列）' AFTER `exp`",
            'level_at'      => "ALTER TABLE `users` ADD COLUMN `level_at` datetime DEFAULT NULL COMMENT '最近一次升降级时间' AFTER `level`",
            'below_since'   => "ALTER TABLE `users` ADD COLUMN `below_since` datetime DEFAULT NULL COMMENT '持续低于当前等级门槛的起始时间（降级缓冲用）' AFTER `level_at`",
            'level_locked'  => "ALTER TABLE `users` ADD COLUMN `level_locked` tinyint(1) NOT NULL DEFAULT '0' COMMENT '后台锁定等级后不参与自动升降' AFTER `below_since`",
        ];
        try {
            foreach ($columns as $name => $ddl) {
                $exists = (int)Database::fetchColumn(
                    "SELECT COUNT(*) FROM information_schema.COLUMNS
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = ?",
                    [$name]
                );
                if ($exists === 0) {
                    Database::getInstance()->exec($ddl);
                    self::log('V111：users.' . $name . ' 已添加');
                }
            }
        } catch (\Throwable $e) {
            error_log('[Hublog Migration V111 users columns] ' . $e->getMessage());
            throw $e;
        }

        // ---------- ③ 默认 seed（幂等：已有同 level / 同 event 不重复插） ----------
        // V114：六级默认模板收敛到 LevelDefaults 单一真相源，后台可查看/一键恢复。
        LevelDefaults::seedIfMissing();

        $now = self::now();
        $rules = [
            ['signin',        '每日签到',     10,  1,  0, 1],
            ['post',          '发布内容',      5, 10,  0, 2],
            ['comment',       '发表评论',      2, 20,  0, 3],
            ['like_received', '获得点赞',      1, 50,  0, 4],
            ['join_circle',   '加入圈子/关注', 3,  5,  0, 5],
            ['featured',      '内容被设精华', 50,  0,  0, 6],
            ['adopt',         '回答被采纳',   20,  0,  0, 7],
        ];
        foreach ($rules as $row) {
            [$event, $name, $exp, $daily, $total, $sort] = $row;
            $exists = Database::fetchColumn("SELECT id FROM exp_rules WHERE event = ? LIMIT 1", [$event]);
            if (!$exists) {
                Database::insert('exp_rules', [
                    'event' => $event, 'name' => $name, 'exp' => $exp,
                    'daily_limit' => $daily, 'total_limit' => $total,
                    'status' => 1, 'sort' => $sort,
                    'created_at' => $now, 'updated_at' => $now,
                ]);
            }
        }

        // ---------- ④ 自检：五表 + 五列必须真实存在 ----------
        foreach (array_keys($tables) as $name) {
            $ok = (int)Database::fetchColumn(
                "SELECT COUNT(*) FROM information_schema.TABLES
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?",
                [$name]
            );
            if ($ok === 0) {
                throw new \RuntimeException('V111 自检失败：表 ' . $name . ' 不存在');
            }
        }
        foreach (array_keys($columns) as $name) {
            $ok = (int)Database::fetchColumn(
                "SELECT COUNT(*) FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = ?",
                [$name]
            );
            if ($ok === 0) {
                throw new \RuntimeException('V111 自检失败：users.' . $name . ' 不存在');
            }
        }
        self::log('V111 完成：成长经验系统表、字段与默认配置已就绪');
    }
}
