<?php
/**
 * 导航付费位服务（B 端：站长买置顶 / 推广曝光位）
 *
 * 设计约束：
 *   - 预设站点（applicant_id 为空/0）：任何登录用户都可付费推广（开放式 B 端曝光）
 *   - 用户申请收录的站点（applicant_id > 0）：仅提交者本人可买，防越权替别人买位
 *   - 价格永远服务端读定价配置，接口不接受前端 price / amount
 *   - 扣款复用钱包余额 + 积分，单事务；幂等键 request_id 防重复扣款
 *   - 购买成功同步写站点标记（is_pinned / is_sponsored + pin_until），排序立即生效
 *   - 不碰 content_* 三表、不碰访客付费墙（is_paid_content）
 */

declare(strict_types=1);

namespace Hublog\Plugin\daohangzhuti;

use Hublog\Core\Database;
use Hublog\Core\PluginConfigRepository;

final class PromotionService
{
    /** 位置类型白名单 */
    public const SLOTS = ['pinned', 'sponsored'];

    /** 允许的天数档位（未在配置里的走默认值） */
    private const DAY_OPTIONS = [7, 30];

    /** 默认定价（元）：config_key => 金额。后台可覆盖。 */
    private const DEFAULT_PRICES = [
        'pinned_7'      => 50.0,
        'pinned_30'     => 90.0,
        'sponsored_7'   => 20.0,
        'sponsored_30'  => 50.0,
    ];

    /** 每元需要多少积分，默认 10 积分 = ¥1（与 PaymentController 口径一致） */
    private const DEFAULT_POINT_RATE = 10;

    /** 积分抵扣上限 = 订单金额 × 50% */
    private const POINT_MAX_RATIO = 0.5;

    /**
     * 定价表：给前台展示 + 下单校验共用同一份口径。
     *
     * @return array<string,array{slot:string,days:int,price:float}>
     */
    public static function priceList(): array
    {
        $list = [];
        foreach (self::DEFAULT_PRICES as $key => $default) {
            $raw = PluginConfigRepository::get('daohangzhuti', 'promo_price_' . $key);
            $price = $raw !== null && is_numeric($raw) ? (float)$raw : $default;
            [$slot, $days] = explode('_', $key, 2);
            $list[$key] = [
                'slot'  => $slot,
                'days'  => (int)$days,
                'price' => round(max(0, $price), 2),
            ];
        }
        return $list;
    }

    /**
     * 购买付费位（单事务）。
     *
     * @return array{order_no:string, expire_at:string, amount:float, pay_amount:float}
     */
    public static function buy(
        int $userId,
        int $siteId,
        string $slotType,
        int $days,
        int $bid,
        int $usePoints,
        string $requestId
    ): array {
        if ($userId <= 0) {
            throw new \RuntimeException('请先登录');
        }
        if (!in_array($slotType, self::SLOTS, true)) {
            throw new \RuntimeException('推广位置无效');
        }
        if (!in_array($days, self::DAY_OPTIONS, true)) {
            throw new \RuntimeException('购买天数无效');
        }
        $bid = max(0, min(999999, $bid));
        $usePoints = max(0, $usePoints);
        // 幂等键最终写入 order_no varchar(40)：'navpromo:' 前缀 9 字符，request_id 限 30 字符。
        if ($requestId === '' || strlen($requestId) > 30) {
            throw new \RuntimeException('请求标识无效');
        }

        // 站点校验：
        //   - 预设站点（applicant_id 为空/0）：无归属人，任何登录用户都可买曝光位
        //   - 用户申请收录的站点（applicant_id > 0）：仅提交者本人可买
        $site = Database::fetchOne(
            'SELECT id, applicant_id, status FROM plugin_nav_sites WHERE id = ? LIMIT 1',
            [$siteId]
        );
        if (!$site || (int)($site['status'] ?? 0) !== 1) {
            throw new \RuntimeException('站点不存在或未公开');
        }
        $applicantId = (int)($site['applicant_id'] ?? 0);
        if ($applicantId > 0 && $applicantId !== $userId) {
            throw new \RuntimeException('只能为自己的站点购买推广位');
        }

        // 幂等：同一 request_id 直接返回已有订单，不重复扣款
        $idemKey = 'navpromo:' . $requestId;
        $existing = Database::fetchOne(
            'SELECT order_no, expire_at, amount FROM plugin_nav_promotions WHERE order_no = ? LIMIT 1',
            [$idemKey]
        );
        if ($existing) {
            return [
                'order_no'   => (string)$existing['order_no'],
                'expire_at'  => (string)$existing['expire_at'],
                'amount'     => (float)$existing['amount'],
                'pay_amount' => 0.0,
                'duplicate'  => true,
            ];
        }

        // 服务端定价：不信任前端任何金额
        $priceKey = $slotType . '_' . $days;
        $price = self::priceList()[$priceKey]['price'] ?? self::DEFAULT_PRICES[$priceKey];
        $price = round(max(0, $price), 2);

        // 积分抵扣（与 PaymentController 同口径）
        $discount = 0;
        if ($usePoints > 0 && $price > 0) {
            $rate = self::pointRate();
            $discount = min(intdiv($usePoints, $rate), (int)floor($price * self::POINT_MAX_RATIO));
        }
        $pay = max(0, round($price - $discount, 2));

        $now = date('Y-m-d H:i:s');
        $expireAt = date('Y-m-d H:i:s', time() + $days * 86400);

        Database::beginTransaction();
        try {
            if ($usePoints > 0) {
                $stmt = Database::getInstance()->prepare(
                    'UPDATE users SET points = points - ? WHERE id = ? AND points >= ?'
                );
                $stmt->execute([$usePoints, $userId, $usePoints]);
                if ($stmt->rowCount() === 0) {
                    throw new \RuntimeException('积分不足');
                }
            }
            if ($pay > 0) {
                $stmt = Database::getInstance()->prepare(
                    'UPDATE users SET balance = balance - ? WHERE id = ? AND balance >= ?'
                );
                $stmt->execute([$pay, $userId, $pay]);
                if ($stmt->rowCount() === 0) {
                    throw new \RuntimeException('余额不足，请先充值');
                }
            }

            $fresh = Database::fetchOne('SELECT balance, points FROM users WHERE id = ? LIMIT 1', [$userId]);
            $pointsLeft = (int)($fresh['points'] ?? 0);
            $balanceAfter = round((float)($fresh['balance'] ?? 0), 2);

            if ($usePoints > 0) {
                Database::insert('points_logs', [
                    'user_id'       => $userId,
                    'points'        => -$usePoints,
                    'type'          => 'spend',
                    'biz_type'      => 'navpromo',
                    'biz_id'        => $siteId,
                    'balance_after' => $pointsLeft,
                    'remark'        => '导航推广位 ' . $slotType . ' ' . $days . '天',
                ]);
            }

            // 推广位订单：order_no 用幂等键（uk_order_no 兜底并发重复）
            Database::insert('plugin_nav_promotions', [
                'site_id'    => $siteId,
                'buyer_id'   => $userId,
                'slot_type'  => $slotType,
                'bid'        => $bid,
                'days'       => $days,
                'start_at'   => $now,
                'expire_at'  => $expireAt,
                'order_no'   => $idemKey,
                'amount'     => $price,
                'status'     => 'active',
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            Database::insert('wallet_logs', [
                'user_id'       => $userId,
                'amount'        => -$pay,
                'type'          => 'consume',
                'biz_type'      => 'navpromo',
                'biz_id'        => $siteId,
                'biz_key'       => 'navpromo:' . $idemKey,
                'balance_after' => $balanceAfter,
                'remark'        => '导航推广位 ' . $slotType . ' ' . $days . '天（¥' . number_format($price, 2) . '）',
            ]);

            // 同步站点标记：与现有排序口径一致，无需改 ssr.php 的 ORDER BY
            if ($slotType === 'pinned') {
                Database::query(
                    'UPDATE plugin_nav_sites SET is_pinned = 1, pin_bid = ?, pin_until = ? WHERE id = ?',
                    [$bid, $expireAt, $siteId]
                );
            } else {
                Database::query(
                    'UPDATE plugin_nav_sites SET is_sponsored = 1 WHERE id = ?',
                    [$siteId]
                );
            }

            Database::commit();
            return [
                'order_no'   => $idemKey,
                'expire_at'  => $expireAt,
                'amount'     => $price,
                'pay_amount' => $pay,
                'points_used' => $usePoints,
                'discount'   => $discount,
            ];
        } catch (\Throwable $e) {
            Database::rollBack();
            throw $e;
        }
    }

    /**
     * 到期扫描：过期推广位标记失效 + 清站点标记（cron 调用）。
     *
     * 口径与读时兜底一致：expire_at <= NOW() 即失效（用 <= 避免临界抖动）。
     * 同一站点可能有多条订单（续费/多位置），只有全部过期才清标记——
     * 这里逐条失效后，检查该站点是否还有 active 订单，没有才清。
     *
     * @return array{scanned:int,expired:int,failed:int}
     */
    public static function sweepExpired(int $limit = 200): array
    {
        $limit = max(1, min(1000, $limit));
        $result = ['scanned' => 0, 'expired' => 0, 'failed' => 0];

        $rows = Database::fetchAll(
            "SELECT id, site_id, slot_type FROM plugin_nav_promotions
             WHERE status = 'active' AND expire_at <= NOW() ORDER BY id ASC LIMIT {$limit}"
        );
        $result['scanned'] = count($rows);

        foreach ($rows as $row) {
            $id = (int)$row['id'];
            $siteId = (int)$row['site_id'];
            try {
                $stmt = Database::query(
                    "UPDATE plugin_nav_promotions SET status='expired', updated_at=NOW()
                     WHERE id=? AND status='active' AND expire_at <= NOW()",
                    [$id]
                );
                if ($stmt->rowCount() === 0) {
                    continue;
                }
                $result['expired']++;

                // 该站点该位置还有其它 active 订单则不清标记
                $still = (int)Database::fetchColumn(
                    "SELECT COUNT(*) FROM plugin_nav_promotions
                     WHERE site_id=? AND slot_type=? AND status='active' AND expire_at > NOW()",
                    [$siteId, $row['slot_type']]
                );
                if ($still > 0) {
                    continue;
                }
                if ($row['slot_type'] === 'pinned') {
                    Database::query(
                        'UPDATE plugin_nav_sites SET is_pinned=0, pin_bid=0, pin_until=NULL WHERE id=?',
                        [$siteId]
                    );
                } else {
                    Database::query('UPDATE plugin_nav_sites SET is_sponsored=0 WHERE id=?', [$siteId]);
                }
            } catch (\Throwable $e) {
                $result['failed']++;
                \Hublog\Core\Logger::error('[nav promotion expire] id=' . $id . ' ' . $e->getMessage());
            }
        }
        return $result;
    }

    /** 我买过的推广位（仅本人） */
    public static function myPromotions(int $userId): array
    {
        return Database::fetchAll(
            'SELECT p.id, p.site_id, s.name AS site_name, p.slot_type, p.bid, p.days,
                    p.expire_at, p.amount, p.status, p.created_at
             FROM plugin_nav_promotions p
             LEFT JOIN plugin_nav_sites s ON s.id = p.site_id
             WHERE p.buyer_id = ? ORDER BY p.id DESC LIMIT 50',
            [$userId]
        );
    }

    private static function pointRate(): int
    {
        $raw = Database::fetchColumn("SELECT `value` FROM settings WHERE `key` = 'point_rate' LIMIT 1");
        $rate = (int)$raw;
        return $rate > 0 ? $rate : self::DEFAULT_POINT_RATE;
    }
}
