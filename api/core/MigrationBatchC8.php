<?php
/**
 * Hublog 增量数据库迁移方法集合 (V113)
 *
 * V113 —— 内容付费二期后半段：退款子流程。
 *   - 新表 refunds：一订单一退款单（uk_refund_order），退款单号/幂等键双唯一；
 *     状态 apply → approved/rejected → refunded/failed，双入口（读者自助 / 站长人工）共用。
 *   - settings 四个默认策略：无理由退款开关 0 / 知悉勾选强制 0 / 退款手续费率 0% / 承担方 reader。
 *   - exp_rules 后补 content_purchase（默认 0 经验）：退款时按订单冲回「购买」经验；
 *     默认 0 保证不改变既有站点激励，部署者在后台规则页配了才生效。
 *
 * 设计要点：
 *   - 退款金额一律整数分（分→元只在展示层 number_format），与 V112 结算口径一致；
 *   - 资金幂等由 refunds.biz_key + order.status='refunded' 条件更新双保险；
 *   - DDL 先 information_schema 判存在，重复执行幂等；末尾统一自检。
 */

declare(strict_types=1);

namespace Hublog\Core;

trait MigrationBatchC8
{
    private static function migrate113(): void
    {
        self::log('开始 V113：内容付费退款子流程');

        $table = "CREATE TABLE IF NOT EXISTS `refunds` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `refund_no` varchar(40) NOT NULL COMMENT '退款单号',
  `order_no` varchar(40) NOT NULL COMMENT '来源内容付费订单号（一单一退款）',
  `user_id` int(10) unsigned NOT NULL COMMENT '申请退款的读者',
  `author_id` int(10) unsigned NOT NULL DEFAULT '0',
  `product_type` varchar(16) NOT NULL DEFAULT 'post' COMMENT 'post/column',
  `target_id` int(10) unsigned NOT NULL DEFAULT '0',
  `amount_cents` int(10) unsigned NOT NULL DEFAULT '0' COMMENT '订单实付（分）',
  `fee_cents` int(10) unsigned NOT NULL DEFAULT '0' COMMENT '退款手续费（分）',
  `fee_bearer` varchar(16) NOT NULL DEFAULT 'reader' COMMENT 'reader/author/platform',
  `type` enum('no_reason','manual') NOT NULL DEFAULT 'no_reason' COMMENT '无理由/有理由人工',
  `reason` varchar(500) NOT NULL DEFAULT '' COMMENT '申请原因（留痕）',
  `status` enum('apply','approved','rejected','refunded','failed') NOT NULL DEFAULT 'apply' COMMENT '待审核/已同意/已驳回/已退款/失败',
  `audit_reason` varchar(500) NOT NULL DEFAULT '' COMMENT '审核意见/驳回理由',
  `audited_by` int(10) unsigned NOT NULL DEFAULT '0' COMMENT '审核管理员ID，0=读者自助/系统自动',
  `audited_at` datetime DEFAULT NULL,
  `refunded_at` datetime DEFAULT NULL,
  `biz_key` varchar(64) NOT NULL COMMENT '资金幂等键 refund:<refundNo>',
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_refund_no` (`refund_no`),
  UNIQUE KEY `uk_refund_order` (`order_no`),
  UNIQUE KEY `uk_refund_biz` (`biz_key`),
  KEY `idx_refund_status` (`status`,`id`),
  KEY `idx_refund_user` (`user_id`,`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='内容付费退款单表'";

        $db = Database::getInstance();
        $db->exec($table);

        $exists = (int)Database::fetchColumn(
            "SELECT COUNT(*) FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'refunds'"
        );
        if ($exists === 0) {
            throw new \RuntimeException('V113 自检失败：表 refunds 不存在');
        }

        $now = self::now();
        $defaults = [
            'contentpay_allow_no_reason_refund'  => '0', // 虚拟内容默认不支持无理由退款，部署者可开启
            'contentpay_refund_notice_required'  => '0', // 是否强制「知悉不支持无理由退款」勾选
            'contentpay_refund_fee_rate'         => '0', // 退款手续费率百分比，0~100
            'contentpay_refund_fee_bearer'       => 'reader', // reader/author/platform
        ];
        foreach ($defaults as $key => $value) {
            if (!Database::fetchColumn("SELECT id FROM settings WHERE `key` = ? LIMIT 1", [$key])) {
                Database::insert('settings', [
                    'key' => $key, 'value' => $value,
                    'created_at' => $now, 'updated_at' => $now,
                ]);
            }
        }

        // 购买经验规则：默认 0（不改变既有激励），后台规则页可配置为 >0。
        // 退款时按 content_orders.id 冲回，避免「读完再退」套利。
        if (!Database::fetchColumn("SELECT id FROM exp_rules WHERE `event` = 'content_purchase' LIMIT 1")) {
            Database::insert('exp_rules', [
                'event' => 'content_purchase', 'name' => '购买付费内容', 'exp' => 0,
                'daily_limit' => 0, 'total_limit' => 0, 'status' => 1, 'sort' => 8,
                'created_at' => $now, 'updated_at' => $now,
            ]);
        }

        self::log('V113 完成：退款单表、默认退款策略与购买经验规则已就绪');
    }
}
