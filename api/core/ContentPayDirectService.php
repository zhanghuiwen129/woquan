<?php
declare(strict_types=1);
/**
 * Hublog 内容付费 · 直接支付渠道适配层（V115）
 *
 * 目标：读者不必先充值余额，可直接用微信 / 支付宝 / iOS IAP 购买付费内容。
 *   - 可插拔渠道：balance / wxpay / alipay / iap，按端与后台配置决定可见入口；
 *   - 订单状态机：pending → paid（渠道回调条件抢占）→ refunded；超时 pending → closed；
 *   - 回调地址沿用 /api/pay/notify/{wxpay,alipay}，按订单号 CT 前缀分发，部署者不重配；
 *   - 资金幂等：content_pay_notices(channel,trade_no) 唯一键 + order.status 条件更新双保险；
 *   - 发货复用 ContentPayRepository::fulfillPaidOrder()，与余额购买同一条权益/结算/经验链路。
 *
 * 源码只提供通道能力；凭证、开关、IAP 共享密钥由部署者配置（资质/税务/通道责任不在源码）。
 */
namespace Hublog\Core;

final class ContentPayDirectService
{
    public const CH_BALANCE = 'balance';
    public const CH_WXPAY = 'wxpay';
    public const CH_ALIPAY = 'alipay';
    public const CH_IAP = 'iap';

    /** 订单号前缀：充值回调据此把内容订单分发到本服务 */
    public const ORDER_PREFIX = 'CT';

    /** 可用渠道（前端购买弹窗直接渲染） */
    public static function channels(string $platform = 'web'): array
    {
        $cfg = self::config();
        $out = [[
            'key' => self::CH_BALANCE, 'label' => '余额支付', 'available' => true,
            'hint' => '使用站内钱包余额，立即解锁',
        ]];

        $online = (string)($cfg['contentpay_direct_enabled'] ?? '0') === '1';
        $payReady = self::paymentReady();
        if ($online && $payReady['wxpay']) {
            $out[] = ['key' => self::CH_WXPAY, 'label' => '微信支付', 'available' => true,
                'hint' => $platform === 'ios-app' ? 'App 内唤起微信支付' : '扫码支付，支付后自动解锁'];
        }
        if ($online && $payReady['alipay']) {
            $out[] = ['key' => self::CH_ALIPAY, 'label' => '支付宝', 'available' => true,
                'hint' => $platform === 'ios-app' ? 'App 内唤起支付宝' : '扫码支付，支付后自动解锁'];
        }
        // iOS 数字内容必须走 IAP，不放开第三方支付；非 iOS 端不返回该渠道。
        if ($platform === 'ios-app' && (string)($cfg['contentpay_iap_enabled'] ?? '0') === '1'
            && (string)($cfg['contentpay_iap_shared_secret'] ?? '') !== '') {
            $out[] = ['key' => self::CH_IAP, 'label' => 'Apple 内购', 'available' => true,
                'hint' => 'iOS 数字内容仅支持 App Store 内购'];
        }
        return $out;
    }

    /** 某渠道当前是否可下单（服务端权威校验，前端隐藏不算数） */
    public static function channelAvailable(string $channel, string $platform = 'web'): bool
    {
        foreach (self::channels($platform) as $c) {
            if ($c['key'] === $channel && $c['available']) return true;
        }
        return false;
    }

    /** 后台直接支付配置（与充值页共用微信/支付宝凭证） */
    public static function config(): array
    {
        $out = [];
        foreach (SettingsRepository::fetchKeyValueRows() as $row) {
            $out[(string)$row['key']] = (string)$row['value'];
        }
        return $out;
    }

    /** 复用充值的渠道就绪判定：缺任何回调必需凭证就不开放入口，防"付了钱掉单" */
    private static function paymentReady(): array
    {
        $c = self::config();
        $wx = (string)($c['pay_wxpay_enabled'] ?? '0') === '1'
            && trim((string)($c['wxpay_appid'] ?? '')) !== ''
            && trim((string)($c['wxpay_mchid'] ?? '')) !== ''
            && trim((string)($c['wxpay_serial_no'] ?? '')) !== ''
            && trim((string)($c['wxpay_private_key'] ?? '')) !== ''
            && strlen(trim((string)($c['wxpay_api_v3_key'] ?? ''))) === 32;
        $ali = (string)($c['pay_alipay_enabled'] ?? '0') === '1'
            && trim((string)($c['alipay_appid'] ?? '')) !== ''
            && trim((string)($c['alipay_private_key'] ?? '')) !== ''
            && trim((string)($c['alipay_public_key'] ?? '')) !== '';
        return ['wxpay' => $wx, 'alipay' => $ali];
    }

    /** 下单参数：由控制器在鉴权/商品/权益校验后调用 */
    public static function gatewayConfig(string $channel): array
    {
        $c = self::config();
        $base = defined('SITE_URL') ? rtrim((string)SITE_URL, '/') : '';
        if ($base === '') {
            $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
            $base = $scheme . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost');
        }
        if ($channel === self::CH_WXPAY) {
            return [
                'appid' => trim((string)($c['wxpay_appid'] ?? '')),
                'mchid' => trim((string)($c['wxpay_mchid'] ?? '')),
                'serial_no' => trim((string)($c['wxpay_serial_no'] ?? '')),
                'private_key' => (string)($c['wxpay_private_key'] ?? ''),
                'api_v3_key' => trim((string)($c['wxpay_api_v3_key'] ?? '')),
                'notify_url' => $base . '/api/pay/notify/wxpay',
            ];
        }
        return [
            'appid' => trim((string)($c['alipay_appid'] ?? '')),
            'private_key' => (string)($c['alipay_private_key'] ?? ''),
            'public_key' => (string)($c['alipay_public_key'] ?? ''),
            'notify_url' => $base . '/api/pay/notify/alipay',
        ];
    }

    /** 未支付关单分钟数（后台可配，1~1440） */
    public static function timeoutMinutes(): int
    {
        $c = self::config();
        return max(1, min(1440, (int)($c['contentpay_order_timeout_min'] ?? 30)));
    }

    /**
     * 渠道回调发货：幂等 + 金额强校验 + 条件抢占 + 同事务发货。
     *
     * @return array{ok:bool,reason?:string,duplicated?:bool,order_no?:string,paid?:bool}
     */
    public static function markPaid(
        string $channel, string $orderNo, string $tradeNo, int $amountFen,
        string $payloadRaw = ''
    ): array {
        if ($orderNo === '' || !str_starts_with($orderNo, self::ORDER_PREFIX)) {
            return ['ok' => false, 'reason' => '非内容付费订单'];
        }
        if (!in_array($channel, [self::CH_WXPAY, self::CH_ALIPAY, self::CH_IAP], true)) {
            return ['ok' => false, 'reason' => '渠道不合法'];
        }
        $hash = hash('sha256', $payloadRaw !== '' ? $payloadRaw : $orderNo . '|' . $tradeNo);

        // 第一层幂等：渠道交易号唯一。重复回调直接返回 duplicated，不再走发货。
        if (!self::recordNotice($channel, $tradeNo, $orderNo, $amountFen, 'pending', $hash)) {
            return ['ok' => true, 'duplicated' => true, 'order_no' => $orderNo];
        }

        try {
            $order = ContentPayRepository::findOrder($orderNo);
            if (!$order) {
                self::finishNotice($channel, $tradeNo, 'rejected');
                return ['ok' => false, 'reason' => '订单不存在'];
            }
            if ((string)($order['channel'] ?? '') !== $channel) {
                self::finishNotice($channel, $tradeNo, 'rejected');
                return ['ok' => false, 'reason' => '支付渠道不符'];
            }
            if (in_array((string)$order['status'], ['paid', 'refunded'], true)) {
                self::finishNotice($channel, $tradeNo, 'duplicated');
                return ['ok' => true, 'duplicated' => true, 'order_no' => $orderNo];
            }
            if ((string)$order['status'] !== 'pending') {
                self::finishNotice($channel, $tradeNo, 'rejected');
                return ['ok' => false, 'reason' => '订单已关闭'];
            }

            // 金额强校验：回调金额必须与订单应付一致（整数分，避免浮点漂移）。
            $expect = (int)round((float)($order['pay_amount'] ?? 0) * 100);
            if ($amountFen <= 0 || $amountFen !== $expect) {
                self::finishNotice($channel, $tradeNo, 'rejected');
                Logger::error('[Hublog contentPay notify] 金额不符 ' . $orderNo
                    . ' 渠道=' . $amountFen . ' 本地=' . $expect);
                return ['ok' => false, 'reason' => '金额不一致'];
            }

            Database::beginTransaction();
            try {
                if (!ContentPayRepository::claimOrderPaid($orderNo, $tradeNo)) {
                    // 并发下已被另一路回调抢占：回滚本事务，按幂等成功返回。
                    Database::rollBack();
                    self::finishNotice($channel, $tradeNo, 'duplicated');
                    return ['ok' => true, 'duplicated' => true, 'order_no' => $orderNo];
                }
                $validDays = self::validDaysFor(
                    (string)$order['product_type'], (int)$order['target_id']
                );
                ContentPayRepository::fulfillPaidOrder($order, $validDays);
                Database::commit();
            } catch (\Throwable $e) {
                Database::rollBack();
                throw $e;
            }

            Cache::bumpNsVersion('contentpay');
            self::finishNotice($channel, $tradeNo, 'paid');
            return ['ok' => true, 'paid' => true, 'order_no' => $orderNo];
        } catch (\Throwable $e) {
            self::finishNotice($channel, $tradeNo, 'rejected');
            Logger::error('[Hublog contentPay markPaid] ' . $orderNo . ' ' . $e->getMessage());
            return ['ok' => false, 'reason' => $e->getMessage()];
        }
    }

    /** 专栏有效期：商品级 valid_days 优先，否则跟随专栏；单篇=0（永久） */
    public static function validDaysFor(string $productType, int $targetId): int
    {
        if ($productType !== ContentPayRepository::PRODUCT_COLUMN) return 0;
        $product = ContentPayRepository::findProduct($productType, $targetId);
        $days = (int)($product['valid_days'] ?? 0);
        if ($days > 0) return $days;
        $col = ContentPayRepository::findColumn($targetId);
        return $col ? (int)($col['valid_days'] ?? 365) : 365;
    }

    /** 记录回调流水；唯一键冲突返回 false（表示已处理过） */
    private static function recordNotice(
        string $channel, string $tradeNo, string $orderNo, int $amountFen,
        string $result, string $hash
    ): bool {
        try {
            $id = Database::insert('content_pay_notices', [
                'channel' => $channel, 'trade_no' => $tradeNo, 'order_no' => $orderNo,
                'amount_fen' => $amountFen, 'result' => $result, 'payload_hash' => $hash,
                'created_at' => date('Y-m-d H:i:s'),
            ]);
            return $id > 0;
        } catch (\Throwable $e) {
            return false; // uk_cp_notice 撞键 = 重放
        }
    }

    private static function finishNotice(string $channel, string $tradeNo, string $result): void
    {
        try {
            Database::update('content_pay_notices', ['result' => $result],
                'channel = ? AND trade_no = ?', [$channel, $tradeNo]);
        } catch (\Throwable $e) {
            Logger::error('[Hublog contentPay notice] ' . $e->getMessage());
        }
    }

    /** 超时关单（cron 调用） */
    public static function closeExpired(int $limit = 200): array
    {
        $result = ContentPayRepository::closeExpiredOrders($limit);
        if ($result['closed'] > 0) {
            Cache::bumpNsVersion('contentpay');
        }
        return $result;
    }

    /**
     * IAP 凭证校验（App 端把 receipt 交给服务端，服务端向 Apple 复核后再发货）。
     * 源码提供完整调用位；shared secret / 沙箱开关由部署者配。
     * @return array{ok:bool,reason?:string,transaction_id?:string,product_id?:string}
     */
    public static function verifyIapReceipt(string $receipt, string $expectedProduct): array
    {
        $cfg = self::config();
        if ($receipt === '') return ['ok' => false, 'reason' => '缺少购买凭证'];
        if (!function_exists('curl_init')) return ['ok' => false, 'reason' => '服务器未启用 cURL，无法校验内购'];

        $url = (string)($cfg['contentpay_iap_sandbox'] ?? '0') === '1'
            ? 'https://sandbox.itunes.apple.com/verifyReceipt'
            : 'https://buy.itunes.apple.com/verifyReceipt';
        $payload = json_encode([
            'receipt-data' => $receipt,
            'password' => (string)($cfg['contentpay_iap_shared_secret'] ?? ''),
            'exclude-old-transactions' => true,
        ], JSON_UNESCAPED_UNICODE);

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $payload,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_TIMEOUT => 15,
        ]);
        $raw = curl_exec($ch);
        $err = curl_error($ch);
        curl_close($ch);
        if ($raw === false) return ['ok' => false, 'reason' => 'Apple 校验请求失败：' . $err];

        $data = json_decode((string)$raw, true);
        if (!is_array($data)) return ['ok' => false, 'reason' => 'Apple 返回格式异常'];
        $status = (int)($data['status'] ?? -1);
        if ($status !== 0) {
            // 21007=沙箱凭证发到生产：自动重试沙箱，避免误拒真实购买
            if ($status === 21007 && (string)($cfg['contentpay_iap_sandbox'] ?? '0') !== '1') {
                $sandbox = self::verifyIapSandbox($receipt, (string)($cfg['contentpay_iap_shared_secret'] ?? ''), $expectedProduct);
                return $sandbox;
            }
            return ['ok' => false, 'reason' => '内购凭证校验失败（status=' . $status . '）'];
        }
        $tx = self::findLatestTransaction($data, $expectedProduct);
        return $tx ?? ['ok' => false, 'reason' => '凭证中未找到对应商品'];
    }

    private static function verifyIapSandbox(string $receipt, string $secret, string $expectedProduct): array
    {
        $ch = curl_init('https://sandbox.itunes.apple.com/verifyReceipt');
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode([
                'receipt-data' => $receipt, 'password' => $secret, 'exclude-old-transactions' => true,
            ]),
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'], CURLOPT_TIMEOUT => 15,
        ]);
        $raw = curl_exec($ch);
        curl_close($ch);
        $data = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($data) || (int)($data['status'] ?? -1) !== 0) {
            return ['ok' => false, 'reason' => '内购凭证校验失败（沙箱重试）'];
        }
        return self::findLatestTransaction($data, $expectedProduct)
            ?? ['ok' => false, 'reason' => '凭证中未找到对应商品'];
    }

    private static function findLatestTransaction(array $data, string $expectedProduct): ?array
    {
        $receipt = is_array($data['receipt'] ?? null) ? $data['receipt'] : $data;
        $items = $receipt['in_app'] ?? [];
        if (!is_array($items)) return null;
        $latest = null;
        foreach ($items as $item) {
            if (!is_array($item)) continue;
            if ($expectedProduct !== '' && (string)($item['product_id'] ?? '') !== $expectedProduct) continue;
            if ($latest === null || (int)($item['purchase_date_ms'] ?? 0) > (int)($latest['purchase_date_ms'] ?? 0)) {
                $latest = $item;
            }
        }
        if (!$latest) return null;
        return [
            'ok' => true,
            'transaction_id' => (string)($latest['transaction_id'] ?? ''),
            'product_id' => (string)($latest['product_id'] ?? ''),
        ];
    }
}
