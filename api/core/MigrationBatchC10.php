<?php
/**
 * Hublog 增量数据库迁移方法集合 (V115)
 *
 * V115 —— 内容付费直接支付 / 订单状态机 / 渠道回调。
 *   - content_orders 增加 channel（余额/微信/支付宝/IAP）与 expire_at（未支付关单时间）；
 *     原 status(pending/paid/closed/refunded) 与 trade_no 唯一键已具备状态机所需字段，不重建表。
 *   - 新表 content_pay_notices：渠道回调流水，uk(channel,trade_no) 保证同一渠道交易只处理一次。
 *   - settings 默认策略：直接支付开关 / IAP 开关 / 未支付超时分钟 / IAP 共享密钥（凭证由部署者填）。
 *
 * 设计要点：微信/支付宝回调地址沿用 /api/pay/notify/{wxpay,alipay}，
 * 在回调里按订单号前缀（CT=内容付费，RC=充值）分发，部署者无需重配 notify_url。
 */
declare(strict_types=1);

namespace Hublog\Core;

trait MigrationBatchC10
{
    private static function migrate115(): void
    {
        self::log('开始 V115：内容付费直接支付闭环');

        $db = Database::getInstance();

        // ---------- ① content_orders 加列（幂等） ----------
        $cols = [
            'channel' => "ADD COLUMN `channel` varchar(16) NOT NULL DEFAULT 'balance' COMMENT '支付渠道 balance/wxpay/alipay/iap'",
            'expire_at' => "ADD COLUMN `expire_at` datetime DEFAULT NULL COMMENT '未支付订单关单时间'",
        ];
        foreach ($cols as $name => $ddl) {
            $has = (int)Database::fetchColumn(
                "SELECT COUNT(*) FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'content_orders' AND COLUMN_NAME = ?",
                [$name]
            );
            if ($has === 0) {
                try {
                    $db->exec("ALTER TABLE `content_orders` {$ddl}");
                } catch (\Throwable $e) {
                    self::log('V115 content_orders.' . $name . ' 跳过：' . $e->getMessage());
                }
            }
        }

        $hasChannel = (int)Database::fetchColumn(
            "SELECT COUNT(*) FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'content_orders' AND COLUMN_NAME = 'channel'"
        );
        if ($hasChannel === 0) {
            throw new \RuntimeException('V115 自检失败：content_orders.channel 不存在');
        }

        // ---------- ② 渠道回调流水表 ----------
        $db->exec("CREATE TABLE IF NOT EXISTS `content_pay_notices` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `channel` varchar(16) NOT NULL COMMENT 'wxpay/alipay/iap',
  `trade_no` varchar(64) NOT NULL COMMENT '渠道交易号（幂等键的一部分）',
  `order_no` varchar(40) NOT NULL COMMENT '内容付费订单号',
  `amount_fen` int(10) unsigned NOT NULL DEFAULT '0' COMMENT '渠道回传金额（分）',
  `result` varchar(16) NOT NULL DEFAULT 'ignored' COMMENT 'paid/duplicated/rejected/ignored',
  `payload_hash` varchar(64) NOT NULL DEFAULT '' COMMENT '回调原文摘要，便于对账追溯',
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_cp_notice` (`channel`, `trade_no`),
  KEY `idx_cpn_order` (`order_no`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='内容付费渠道回调流水表'");

        $exists = (int)Database::fetchColumn(
            "SELECT COUNT(*) FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'content_pay_notices'"
        );
        if ($exists === 0) {
            throw new \RuntimeException('V115 自检失败：content_pay_notices 不存在');
        }

        // ---------- ③ 默认策略 ----------
        $now = self::now();
        $defaults = [
            'contentpay_direct_enabled'      => '0', // 直接支付默认关：部署者配好渠道凭证再开
            'contentpay_iap_enabled'         => '0', // iOS 内购默认关，需配 App Store 共享密钥
            'contentpay_order_timeout_min'   => '30', // 未支付订单保留 30 分钟
            'contentpay_iap_shared_secret'   => '', // App Store Connect 共享密钥
            'contentpay_iap_sandbox'         => '0', // 沙箱校验开关
        ];
        foreach ($defaults as $key => $value) {
            if (!Database::fetchColumn("SELECT id FROM settings WHERE `key` = ? LIMIT 1", [$key])) {
                Database::insert('settings', [
                    'key' => $key, 'value' => $value,
                    'created_at' => $now, 'updated_at' => $now,
                ]);
            }
        }

        self::log('V115 完成：直接支付状态机、回调幂等表与默认策略已就绪');
    }
}
