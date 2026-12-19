<?php
/**
 * Hublog 增量数据库迁移方法集合 (V117)
 *
 * V117 —— 内容付费三期：打款通道适配层。
 *   - withdrawals 增 pay_account / channel_status / channel_response：
 *     pay_account 存作者申请时提交的收款标识明文（只服务端转账读取，任何 API/日志输出都剔除）；
 *     channel_status 记通道侧状态（ACCEPTED/PROCESSING/SUCCESS/FAIL 等，便于对账与防重复打款）；
 *     channel_response 记脱敏后的通道响应原文（排错用，不含密钥/姓名等敏感信息）。
 *   - settings 增微信/支付宝转账开关与微信转账场景ID（默认关，凭证不齐也不开放）。
 *
 * 责任边界：
 *   - 微信/支付宝转账使用站点既有收款凭证（wxpay_* / alipay_*），不再新增一套密钥；
 *   - 是否允许自动打款、通道场景ID、收款人实名核验均由部署者在后台按资质配置；
 *   - 源码只负责按审核结果调用通道 API 并留痕，资金合规与税务由部署者承担。
 *
 * DDL 先 information_schema 判存在，重复执行幂等；末尾统一自检。
 */
declare(strict_types=1);

namespace Hublog\Core;

trait MigrationBatchC12
{
    private static function migrate117(): void
    {
        self::log('开始 V117：打款通道适配层字段与配置');

        $db = Database::getInstance();
        $columns = [
            'pay_account' => "ALTER TABLE `withdrawals` ADD COLUMN `pay_account` text COMMENT '收款账户明文JSON（仅服务端转账读取，API/日志一律剔除）'",
            'channel_status' => "ALTER TABLE `withdrawals` ADD COLUMN `channel_status` varchar(32) NOT NULL DEFAULT '' COMMENT '通道侧状态 accepted/processing/success/fail（防重复打款）'",
            'channel_response' => "ALTER TABLE `withdrawals` ADD COLUMN `channel_response` text COMMENT '通道响应脱敏留痕（排错用）'",
        ];
        foreach ($columns as $name => $ddl) {
            $has = (int)Database::fetchColumn(
                "SELECT COUNT(*) FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'withdrawals' AND COLUMN_NAME = ?",
                [$name]
            );
            if ($has === 0) {
                try {
                    $db->exec($ddl);
                } catch (\Throwable $e) {
                    self::log('V117 withdrawals.' . $name . ' 跳过：' . $e->getMessage());
                }
            }
        }
        foreach (array_keys($columns) as $name) {
            $has = (int)Database::fetchColumn(
                "SELECT COUNT(*) FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'withdrawals' AND COLUMN_NAME = ?",
                [$name]
            );
            if ($has === 0) {
                throw new \RuntimeException('V117 自检失败：withdrawals.' . $name . ' 不存在');
            }
        }

        // 通道开关与微信转账场景ID：默认全关，凭证/场景ID由部署者后台补齐后才开放
        $now = self::now();
        $defaults = [
            'contentpay_withdraw_wxpay_enabled'  => '0',
            'contentpay_withdraw_alipay_enabled' => '0',
            'contentpay_withdraw_wxpay_scene_id' => '',
            'contentpay_withdraw_alipay_identity_type' => 'ALIPAY_LOGON_ID',
        ];
        foreach ($defaults as $key => $value) {
            if (!Database::fetchColumn("SELECT id FROM settings WHERE `key` = ? LIMIT 1", [$key])) {
                Database::insert('settings', [
                    'key' => $key, 'value' => $value,
                    'created_at' => $now, 'updated_at' => $now,
                ]);
            }
        }

        self::log('V117 完成：打款通道字段与配置已就绪');
    }
}
