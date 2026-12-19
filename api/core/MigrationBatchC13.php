<?php
/**
 * Hublog 增量数据库迁移方法集合 (V118)
 *
 * V118 —— 网络空间安全监督检查（公安部令第176号第七条）技术能力补齐：
 *   - users 加 personalized_recommend：用户级「关闭个性化推荐」开关，默认开启，
 *     保持既有推荐体验不变；用户关闭后推荐流退化为时间序且不再计算兴趣画像。
 *   - 新表 user_agreement_consents：注册/登录后对《用户协议》《隐私政策》的同意留痕
 *     （协议版本、时间、IP、UA），补齐《个人信息保护法》告知同意的证据链。
 *   - settings 增三项默认配置：日志留存天数（法定下限 180）、推荐总开关、公安联网备案号。
 *
 * 设计要点：
 *   - 三项默认全部「不阻挡既有行为」：推荐开、备案号空、日志留存 180 天
 *     （原实现 14 天不满足《网络安全法》二十一条，属于修正而非限制）；
 *   - DDL 先 information_schema 判存在，重复执行幂等；末尾统一自检。
 */
declare(strict_types=1);

namespace Hublog\Core;

trait MigrationBatchC13
{
    private static function migrate118(): void
    {
        self::log('开始 V118：合规技术能力（推荐开关 / 协议留痕 / 日志留存配置）');

        $db = Database::getInstance();

        // ---------- ① 用户级个性化推荐开关 ----------
        $has = (int)Database::fetchColumn(
            "SELECT COUNT(*) FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'personalized_recommend'"
        );
        if ($has === 0) {
            try {
                $db->exec("ALTER TABLE `users` ADD COLUMN `personalized_recommend` tinyint(1) NOT NULL DEFAULT '1' COMMENT '是否启用个性化推荐 0=关闭 1=开启（默认开，用户可关）'");
            } catch (\Throwable $e) {
                self::log('V118 users.personalized_recommend 跳过：' . $e->getMessage());
            }
        }
        $has = (int)Database::fetchColumn(
            "SELECT COUNT(*) FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'personalized_recommend'"
        );
        if ($has === 0) {
            throw new \RuntimeException('V118 自检失败：users.personalized_recommend 不存在');
        }

        // ---------- ② 协议同意留痕表 ----------
        $db->exec("CREATE TABLE IF NOT EXISTS `user_agreement_consents` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` int(10) unsigned NOT NULL COMMENT '用户ID',
  `scene` varchar(32) NOT NULL DEFAULT 'register' COMMENT '同意场景 register/login/phone',
  `agreement_type` varchar(32) NOT NULL COMMENT '协议类型 user/privacy/realname',
  `version` varchar(64) NOT NULL DEFAULT '' COMMENT '协议版本标识（发布单页 id 或文本哈希）',
  `ip` varchar(45) NOT NULL DEFAULT '' COMMENT '同意时客户端IP',
  `ua` varchar(255) NOT NULL DEFAULT '' COMMENT '同意时UA（截断存储）',
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_uac_user` (`user_id`,`created_at`),
  KEY `idx_uac_type` (`agreement_type`,`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='用户协议同意留痕表'");

        $exists = (int)Database::fetchColumn(
            "SELECT COUNT(*) FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'user_agreement_consents'"
        );
        if ($exists === 0) {
            throw new \RuntimeException('V118 自检失败：表 user_agreement_consents 不存在');
        }

        // ---------- ③ 默认配置 ----------
        $now = self::now();
        $defaults = [
            // 《网络安全法》二十一条：网络日志留存不少于六个月。Logger 侧还有 180 天硬下限。
            'log_retention_days'             => '180',
            'personalized_recommend_enabled' => '1', // 保持既有推荐体验，用户可全局关
            'site_police_beian'              => '',  // 公安联网备案号由部署者补录
        ];
        foreach ($defaults as $key => $value) {
            if (!Database::fetchColumn("SELECT id FROM settings WHERE `key` = ? LIMIT 1", [$key])) {
                Database::insert('settings', [
                    'key' => $key, 'value' => $value,
                    'created_at' => $now, 'updated_at' => $now,
                ]);
            }
        }

        self::log('V118 完成：推荐开关、协议留痕表与合规默认配置已就绪');
    }
}
