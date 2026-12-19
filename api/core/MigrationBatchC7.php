<?php
/**
 * Hublog 增量数据库迁移方法集合 (V112)
 *
 * V112 —— 内容付费二期：作者收益结算账户。
 *   - 新表 author_settlements：作者收入先进「待结算」，过可退期转「可结算」，
 *     结算入余额时写 wallet_logs(type=income, biz_key=contentpay-settle:<orderNo>)。
 *   - settings 三个默认策略：抽成比例 0% / 可退期 7 天 / 结算留存 0%，
 *     全部后台可配，源码只给能跑起来的安全初值。
 *
 * 设计要点：
 *   - 一订单一结算行：uk_settle_order(order_no) + uk_settle_biz(biz_key) 双唯一键挡重复入账；
 *   - 金额一律整数分（gross/commission/net），避开 decimal+float 精度漂移；
 *   - DDL 先 information_schema 判存在，重复执行幂等；末尾统一自检。
 */

declare(strict_types=1);

namespace Hublog\Core;

trait MigrationBatchC7
{
    private static function migrate112(): void
    {
        self::log('开始 V112：作者收益结算账户');

        $table = "CREATE TABLE IF NOT EXISTS `author_settlements` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` int(10) unsigned NOT NULL COMMENT '作者用户ID',
  `order_no` varchar(40) NOT NULL COMMENT '来源内容付费订单号',
  `product_type` varchar(16) NOT NULL DEFAULT 'post' COMMENT 'post/column',
  `target_id` int(10) unsigned NOT NULL DEFAULT '0',
  `gross_cents` int(10) unsigned NOT NULL DEFAULT '0' COMMENT '订单现金实付（分）',
  `commission_cents` int(10) unsigned NOT NULL DEFAULT '0' COMMENT '平台抽成（分）',
  `net_cents` int(10) unsigned NOT NULL DEFAULT '0' COMMENT '作者应得（分）',
  `reserve_cents` int(10) unsigned NOT NULL DEFAULT '0' COMMENT '结算留存（分，延长一个可退期后放款）',
  `status` enum('pending','partial','settled','reversed') NOT NULL DEFAULT 'pending' COMMENT '待结算/部分放款/已结算/已冲回',
  `available_at` datetime NOT NULL COMMENT '可结算时间（下单时间+可退期）',
  `reserve_available_at` datetime DEFAULT NULL COMMENT '留存部分放款时间（可退期×2）',
  `owed_cents` int(10) unsigned NOT NULL DEFAULT '0' COMMENT '负向追回挂账（分，从后续收入抵扣）',
  `settled_at` datetime DEFAULT NULL,
  `biz_key` varchar(64) NOT NULL COMMENT '入账幂等键 settle:<orderNo>',
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_settle_order` (`order_no`),
  UNIQUE KEY `uk_settle_biz` (`biz_key`),
  KEY `idx_as_author` (`user_id`,`status`,`available_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='作者内容收益结算表'";

        $db = Database::getInstance();
        $db->exec($table);

        $exists = (int)Database::fetchColumn(
            "SELECT COUNT(*) FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'author_settlements'"
        );
        if ($exists === 0) {
            throw new \RuntimeException('V112 自检失败：表 author_settlements 不存在');
        }

        $now = self::now();
        $defaults = [
            'contentpay_commission_rate'    => '0', // 平台抽成百分比，0~50
            'contentpay_refund_window_days' => '7', // 可退期（天）
            'contentpay_settle_reserve_rate'=> '0', // 结算留存百分比，0~90（预留给退款风控）
        ];
        foreach ($defaults as $key => $value) {
            if (!Database::fetchColumn("SELECT id FROM settings WHERE `key` = ? LIMIT 1", [$key])) {
                Database::insert('settings', [
                    'key' => $key, 'value' => $value,
                    'created_at' => $now, 'updated_at' => $now,
                ]);
            }
        }

        self::log('V112 完成：作者收益结算表与默认策略已就绪');
    }
}
