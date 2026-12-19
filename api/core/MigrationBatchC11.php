<?php
/**
 * Hublog 增量数据库迁移方法集合 (V116)
 *
 * V116 —— 内容付费三期首段：提现单表 + 冻结余额。
 *   - 新表 withdrawals：提现单（申请→审核→打款→关闭），WD 单号 + 资金幂等键双唯一，
 *     申请时实名/收款账户快照留痕，税务口径字段预留（源码不内置税率与计算规则）。
 *   - users 加 frozen：提现冻结余额（与 balance 同口径，元）；申请冻结、驳回/失败解冻，
 *     防并发超提（事务内重读 + balance-frozen 参与可用额计算）。
 *   - settings 默认策略：手续费率 / 最低额 / 单日限额 / 强制实名开关 / 通道 / 税务凭证开关。
 *
 * 设计要点：
 *   - 金额一律整数分（*_cents），与 V112 结算 / V113 退款口径一致，写 users.balance/frozen
 *     时才 number_format 转元；
 *   - 默认策略取「不阻挡既有行为」的安全值（实名/税务凭证默认关、手续费 0%），
 *     具体门槛由部署者在后台按当地法规自定；
 *   - DDL 先 information_schema 判存在，重复执行幂等；末尾统一自检。
 */
declare(strict_types=1);

namespace Hublog\Core;

trait MigrationBatchC11
{
    private static function migrate116(): void
    {
        self::log('开始 V116：内容付费提现单表与冻结余额');

        $db = Database::getInstance();

        // ---------- ① 提现单表 ----------
        $db->exec("CREATE TABLE IF NOT EXISTS `withdrawals` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `request_no` varchar(40) NOT NULL COMMENT '提现单号 WD...（对外幂等键）',
  `user_id` int(10) unsigned NOT NULL COMMENT '申请提现的作者用户ID',
  `amount_cents` int(10) unsigned NOT NULL DEFAULT '0' COMMENT '申请提现金额（分）',
  `fee_rate` decimal(5,2) NOT NULL DEFAULT '0.00' COMMENT '手续费率快照（百分比，如 1.00=1%）',
  `fee_cents` int(10) unsigned NOT NULL DEFAULT '0' COMMENT '手续费（分），申请时按费率快照算定',
  `actual_cents` int(10) unsigned NOT NULL DEFAULT '0' COMMENT '预计到账（分）=amount-fee',
  `status` enum('pending','approving','paying','paid','failed','cancelled','rejected') NOT NULL DEFAULT 'pending' COMMENT '待审核/审核通过待打款/打款中/已打款/失败/已撤销/已驳回',
  `pay_channel` varchar(16) NOT NULL DEFAULT 'manual' COMMENT '打款通道 manual/wxpay/alipay',
  `out_bill_no` varchar(64) NOT NULL DEFAULT '' COMMENT '通道侧打款单号（对账用）',
  `pay_account_snapshot` varchar(500) NOT NULL DEFAULT '' COMMENT '收款账户快照（脱敏JSON，申请时留痕）',
  `realname_snapshot` varchar(500) NOT NULL DEFAULT '' COMMENT '实名快照（脱敏JSON，申请时留痕）',
  `tax_gross_cents` int(10) unsigned NOT NULL DEFAULT '0' COMMENT '税前金额（分）',
  `tax_withheld_cents` int(10) unsigned NOT NULL DEFAULT '0' COMMENT '代扣税（分）',
  `tax_net_cents` int(10) unsigned NOT NULL DEFAULT '0' COMMENT '税后金额（分）',
  `voucher_no` varchar(64) NOT NULL DEFAULT '' COMMENT '完税凭证号',
  `tax_reported` tinyint(1) NOT NULL DEFAULT '0' COMMENT '是否已申报 0/1',
  `audit_by` int(10) unsigned NOT NULL DEFAULT '0' COMMENT '审核管理员ID，0=系统',
  `audit_reason` varchar(500) NOT NULL DEFAULT '' COMMENT '审核意见/驳回理由',
  `audit_at` datetime DEFAULT NULL,
  `paid_at` datetime DEFAULT NULL,
  `biz_key` varchar(64) NOT NULL COMMENT '资金幂等键 withdraw:<request_no>',
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_withdraw_request` (`request_no`),
  UNIQUE KEY `uk_withdraw_biz` (`biz_key`),
  KEY `idx_withdraw_user` (`user_id`,`status`,`id`),
  KEY `idx_withdraw_status` (`status`,`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='作者提现单表'");

        $exists = (int)Database::fetchColumn(
            "SELECT COUNT(*) FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'withdrawals'"
        );
        if ($exists === 0) {
            throw new \RuntimeException('V116 自检失败：表 withdrawals 不存在');
        }

        // ---------- ② users 加冻结余额列（幂等） ----------
        $has = (int)Database::fetchColumn(
            "SELECT COUNT(*) FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'frozen'"
        );
        if ($has === 0) {
            try {
                $db->exec("ALTER TABLE `users` ADD COLUMN `frozen` decimal(10,2) NOT NULL DEFAULT '0.00' COMMENT '提现冻结余额（元，与balance同口径；申请提现冻结、驳回/失败解冻）'");
            } catch (\Throwable $e) {
                self::log('V116 users.frozen 跳过：' . $e->getMessage());
            }
        }
        $has = (int)Database::fetchColumn(
            "SELECT COUNT(*) FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'frozen'"
        );
        if ($has === 0) {
            throw new \RuntimeException('V116 自检失败：users.frozen 不存在');
        }

        // ---------- ③ 默认策略（不阻挡既有行为的安全值，部署者后台自定） ----------
        $now = self::now();
        $defaults = [
            'contentpay_withdraw_fee_rate'            => '0',      // 手续费率%，0=不收
            'contentpay_withdraw_min_cents'           => '1000',  // 最低提现额 10 元（分）
            'contentpay_withdraw_daily_limit_cents'   => '500000',// 单日限额 5000 元（分）
            'contentpay_withdraw_realname_required'   => '0',     // 强制实名开关（部署者按合规自定）
            'contentpay_withdraw_channel'             => 'manual', // 默认手动打款通道兜底
            'contentpay_withdraw_tax_voucher_required'=> '0',     // 是否需要税务凭证
        ];
        foreach ($defaults as $key => $value) {
            if (!Database::fetchColumn("SELECT id FROM settings WHERE `key` = ? LIMIT 1", [$key])) {
                Database::insert('settings', [
                    'key' => $key, 'value' => $value,
                    'created_at' => $now, 'updated_at' => $now,
                ]);
            }
        }

        self::log('V116 完成：提现单表、冻结余额与默认策略已就绪');
    }
}
