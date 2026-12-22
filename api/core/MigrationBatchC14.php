<?php
/**
 * Hublog 增量数据库迁移方法集合 (V119)
 *
 * V119 —— AI 问答内容规模化基础设施（标识审计 + 相似度去重 + 违规词规则）：
 *   - ai_content_audit：AI 生成内容隐式标识与溯源（post_id/batch_id/model/prompt_hash/
 *     content_hash/seed_topic/decl_type/risk_level/generated_at），满足《人工智能生成合成内容
 *     标识办法》2025-09-01 的隐式标识要求，投诉可秒级定位；
 *   - content_simhash：答案 SimHash 指纹，入库前去重比对，规避内容农场化与自我重复；
 *   - ai_audit_keywords：违规词/高风险领域初审规则，可后台维护。
 *
 * 设计要点：
 *   - 全部 CREATE TABLE IF NOT EXISTS，重复执行幂等；
 *   - 末尾统一自检三表存在，缺任一抛异常（不静默吞错）；
 *   - 不改动既有 posts/questions/question_answers 表，纯新增，零存量数据风险。
 */
declare(strict_types=1);

namespace Hublog\Core;

trait MigrationBatchC14
{
    private static function migrate119(): void
    {
        self::log('开始 V119：AI问答内容规模化基础设施（标识审计/去重指纹/违规词）');

        $db = Database::getInstance();

        // ---------- ① AI 内容标识审计表（隐式标识 + 溯源） ----------
        $db->exec("CREATE TABLE IF NOT EXISTS `ai_content_audit` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `post_id` int(10) unsigned NOT NULL COMMENT '关联 posts.id',
  `batch_id` varchar(64) NOT NULL COMMENT '生成批次号',
  `model` varchar(128) NOT NULL DEFAULT '' COMMENT '生成模型标识',
  `prompt_hash` char(64) NOT NULL DEFAULT '' COMMENT 'prompt SHA256，自证独立创作',
  `content_hash` char(64) NOT NULL DEFAULT '' COMMENT '答案正文 SHA256',
  `seed_topic` varchar(255) NOT NULL DEFAULT '' COMMENT '知识点种子',
  `decl_type` tinyint(1) NOT NULL DEFAULT '1' COMMENT '显式标识类型：1=AI辅助创作',
  `risk_level` tinyint(1) NOT NULL DEFAULT '0' COMMENT '0=普通 1=高风险待复核 2=已复核',
  `generated_at` datetime NOT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_audit_post` (`post_id`),
  KEY `idx_audit_batch` (`batch_id`),
  KEY `idx_audit_hash` (`content_hash`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='AI生成内容标识审计（隐式标识+溯源）'");

        // ---------- ② SimHash 指纹表（入库前去重） ----------
        $db->exec("CREATE TABLE IF NOT EXISTS `content_simhash` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `post_id` int(10) unsigned NOT NULL,
  `simhash` bigint(20) NOT NULL COMMENT '64位SimHash（有符号存储）',
  `normalized_len` int(10) unsigned NOT NULL DEFAULT '0' COMMENT '归一化后文本长度',
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_sim_post` (`post_id`),
  KEY `idx_sim_hash` (`simhash`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='答案SimHash指纹（去重比对）'");

        // ---------- ③ 违规词初审规则表 ----------
        $db->exec("CREATE TABLE IF NOT EXISTS `ai_audit_keywords` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `keyword` varchar(128) NOT NULL,
  `category` varchar(32) NOT NULL DEFAULT 'illegal' COMMENT 'political/porn/gambling/illegal/medical/legal/finance',
  `action` tinyint(1) NOT NULL DEFAULT '1' COMMENT '1=拦截 2=加免责声明待复核',
  `enabled` tinyint(1) NOT NULL DEFAULT '1',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_kw` (`keyword`, `category`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='AI内容初审违规词表'");

        // ---------- 末尾自检 ----------
        $exists = (int)Database::fetchColumn(
            "SELECT COUNT(*) FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = DATABASE()
               AND TABLE_NAME IN ('ai_content_audit','content_simhash','ai_audit_keywords')"
        );
        if ($exists !== 3) {
            throw new \RuntimeException('V119 自检失败：AI审计基础设施三表未全部建立，实际=' . $exists);
        }

        self::log('V119 完成：AI审计三表已建立');
    }
}
