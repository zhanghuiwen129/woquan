<?php

declare(strict_types=1);

namespace Hublog\Plugin\daohangzhuti;

use Hublog\Core\ContentPayService;

/**
 * 导航站点付费墙判定（与 ContentPayService 同一返回契约）。
 *
 * 约定：本轮按既定范围「只做标记 + 管理端开关 + 前台展示」，
 * 不接真实支付/权益扣款；因此 locked=true 时只返回购买卡所需字段，
 * 不伪造 product_type=post/column（避免与内容付表的 enum 冲突）。
 *
 * 管理员（id=1）与站点提交者本人可直接查看，便于自查与运营核对。
 */
final class NavPayService
{
    public const PRODUCT_TYPE = 'nav_site';

    /** 与 ContentPayService::resolve() 同形状：locked=false / locked=true + 购买卡字段 */
    public static function paywall(array $row, int $userId = 0): array
    {
        if ((int)($row['is_paid_content'] ?? 0) !== 1) {
            return ['locked' => false];
        }
        if ($userId > 0 && ($userId === 1 || $userId === (int)($row['applicant_id'] ?? 0))) {
            return ['locked' => false];
        }

        $priceLabel = trim((string)($row['price'] ?? ''));
        return [
            'locked' => true,
            'product_type' => self::PRODUCT_TYPE,
            'target_id' => (int)($row['id'] ?? 0),
            'price' => self::numericPrice($priceLabel),
            'price_label' => $priceLabel !== '' ? $priceLabel : '联系管理员',
            'preview_ratio' => 30,
            'reason' => 'paywall',
        ];
    }

    /**
     * 试读截断复用核心 ContentPayService，保证与站内其他付费内容口径一致。
     * 去掉服务追加的 markdown 提示后缀，这里由 nav 模板单独渲染购买卡。
     */
    public static function preview(string $text, int $ratio = 30): string
    {
        $out = ContentPayService::preview($text, $ratio);
        $parts = explode("\n\n> ", $out, 2);
        return trim($parts[0]);
    }

    /** 价格文案（Free / ¥99 / from $8/mo）里的第一个数字，取不到按 0 处理 */
    private static function numericPrice(string $raw): float
    {
        return preg_match('/\d+(?:\.\d+)?/u', $raw, $m) ? (float)$m[0] : 0.0;
    }
}
