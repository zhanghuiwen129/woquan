<?php

declare(strict_types=1);

namespace Hublog\Controllers;

use Hublog\Core\BaseController;
use Hublog\Core\Cache;
use Hublog\Core\ContentPayRepository as Repo;
use Hublog\Core\ContentPaySettlementService as Settlement;
use Hublog\Core\ContentPayRefundService as Refund;
use Hublog\Core\ContentPayDirectService as Direct;
use Hublog\Core\WithdrawService as Withdraw;
use Hublog\Core\WithdrawChannelRegistry as Channels;
use Hublog\Core\Database;
use Hublog\Core\PaymentGateway;
use Hublog\Core\Logger;
use Hublog\Core\OrderNo;
use Hublog\Core\Request;
use Hublog\Core\Response;

/**
 * V97 内容付费墙用户侧控制器（全部需登录）。
 *
 * 商业模型与 circleSubscribe 一致：站内钱包记账消费 + 积分抵扣（≤50%），
 * 不新增资金通道。价格只从 content_products 读，接口不接受前端 price。
 */
class ContentPayController extends BaseController
{
    /** 商品信息 + 我的解锁状态 */
    public function product(Request $request): Response
    {
        $user = $this->requireUser($request);
        $userId = (int)$user['id'];
        $postId = $request->getInt('post_id');
        $columnId = $request->getInt('column_id');

        if ($postId > 0) {
            $product = Repo::findActivePostProduct($postId);
            $type = Repo::PRODUCT_POST;
            $targetId = $postId;
        } elseif ($columnId > 0) {
            $p = Repo::findProduct(Repo::PRODUCT_COLUMN, $columnId);
            $product = ($p && (int)$p['status'] === 1) ? $p : null;
            $type = Repo::PRODUCT_COLUMN;
            $targetId = $columnId;
        } else {
            return Response::error('参数错误', 400);
        }
        if (!$product) {
            return Response::error('该内容未开通付费', 404);
        }

        $ent = Repo::findEntitlement($userId, $type, $targetId);
        $unlocked = Repo::entitlementActive($ent);
        // 单篇商品对应帖子的作者本人，或专栏作者本人 → 免购
        $authorExempt = false;
        if ($type === Repo::PRODUCT_POST) {
            $authorExempt = Repo::findPostAuthorId($targetId) === $userId;
        } else {
            $col = Repo::findColumn($targetId);
            $authorExempt = $col && (int)$col['owner_id'] === $userId;
        }
        if ($authorExempt) {
            $unlocked = true;
        }

        return Response::success([
            'product_type' => $type,
            'target_id' => $targetId,
            'post_type' => (string)($product['post_type'] ?? 'normal'),
            'price' => number_format((float)$product['price'], 2, '.', ''),
            'preview_ratio' => (int)$product['preview_ratio'],
            'valid_days' => (int)($product['valid_days'] ?? 0),
            'unlocked' => $unlocked,
            'expire_at' => $unlocked && $ent ? ($ent['expire_at'] ?? null) : null,
            'reason' => $unlocked ? 'unlocked' : 'paywall',
            // V112：内容付费禁用积分抵扣（安全底线，非开关）。前端不再展示积分输入框。
            'point_rate' => 0,
            'points_allowed' => false,
            'pay_notice' => '仅支持余额支付，积分不可用于购买付费内容',
            // V113：退款条款随商品接口下发，购买页据此渲染说明与「知悉」勾选位
            'refund' => Refund::policy(),
        ]);
    }

    /** 专栏信息 + 条目 + 解锁状态 */
    public function column(Request $request): Response
    {
        $user = $this->requireUser($request);
        $userId = (int)$user['id'];
        $columnId = $request->getInt('id');
        $col = Repo::findColumn($columnId);
        if (!$col || (int)$col['status'] !== 1) {
            return Response::error('专栏不存在', 404);
        }
        $items = Repo::columnItems($columnId);
        $ent = Repo::findEntitlement($userId, Repo::PRODUCT_COLUMN, $columnId);
        return Response::success([
            'id' => $columnId,
            'owner_id' => (int)$col['owner_id'],
            'title' => (string)$col['title'],
            'summary' => (string)$col['summary'],
            'cover' => (string)$col['cover'],
            'valid_days' => (int)$col['valid_days'],
            'item_count' => (int)$col['item_count'],
            'unlocked' => Repo::entitlementActive($ent),
            'expire_at' => $ent ? ($ent['expire_at'] ?? null) : null,
            'items' => $items,
        ]);
    }

    /** 购买解锁（单篇买断 / 专栏订阅） */
    public function buy(Request $request): Response
    {
        $user = $this->requireUser($request);
        $userId = (int)$user['id'];
        $productType = (string)$request->getString('product_type');
        $targetId = $request->getInt('target_id');
        $usePoints = max(0, $request->getInt('use_points', 0));
        $refundAck = $request->getInt('refund_ack', 0);

        // V113：部署者要求「知悉不支持无理由退款」时，服务端强校验勾选留痕，
        // 前端隐藏/伪造字段都过不了这一关。
        $policy = Refund::policy();
        if (!empty($policy['notice_required']) && $refundAck !== 1) {
            return Response::error('请先勾选知悉退款规则后再购买', 400);
        }

        // V112 安全底线：拒收积分，不接受静默清零（否则用户误以为抵扣生效）
        if ($usePoints > 0) {
            return Response::error('内容付费仅支持余额支付，不支持积分抵扣', 400);
        }

        if (!in_array($productType, [Repo::PRODUCT_POST, Repo::PRODUCT_COLUMN], true) || $targetId <= 0) {
            return Response::error('参数错误', 400);
        }

        // 价格只从服务端读；下架/不存在的商品不卖
        $product = Repo::findProduct($productType, $targetId);
        if (!$product || (int)$product['status'] !== 1) {
            return Response::error('该内容暂不可购买', 404);
        }

        // 作者本人免购
        if ($productType === Repo::PRODUCT_POST) {
            if (Repo::findPostAuthorId($targetId) === $userId) {
                return Response::success(['already_unlocked' => true, 'reason' => 'author'], '作者本人无需购买');
            }
        } else {
            $col = Repo::findColumn($targetId);
            if ($col && (int)$col['owner_id'] === $userId) {
                return Response::success(['already_unlocked' => true, 'reason' => 'author'], '作者本人无需购买');
            }
        }

        // 已解锁：不重复扣款（专栏已过期则允许续费）
        $ent = Repo::findEntitlement($userId, $productType, $targetId);
        if (Repo::entitlementActive($ent)) {
            return Response::success([
                'already_unlocked' => true,
                'expire_at' => $ent['expire_at'] ?? null,
            ], '已解锁，无需重复购买');
        }

        $price = (float)$product['price'];
        $current = Repo::findUserBalancePoints($userId);
        $discount = 0;   // V112：禁用积分，永久为 0
        $pay = max(0, round($price, 2));
        $pointsLeft = (int)$current['points']; // 购买不动积分
        $balanceAfter = (float)$current['balance'] - $pay;

        $orderNo = OrderNo::generate('CT');
        // 专栏有效期：商品 valid_days>0 用商品值，否则跟随专栏；单篇=0（永久）
        $validDays = 0;
        if ($productType === Repo::PRODUCT_COLUMN) {
            $validDays = (int)($product['valid_days'] ?? 0);
            if ($validDays <= 0) {
                $col = Repo::findColumn($targetId);
                $validDays = $col ? (int)$col['valid_days'] : 365;
            }
        }

        try {
            $result = Repo::buy(
                $userId,
                $productType,
                $targetId,
                (string)($product['post_type'] ?? 'normal'),
                $price,
                $usePoints,
                $discount,
                $pay,
                $orderNo,
                $pointsLeft,
                $balanceAfter,
                $validDays,
                '',
                "解锁内容《" . ($productType === Repo::PRODUCT_COLUMN ? '专栏' : '单篇') . "#{$targetId}》（余额支付）"
            );
            // 独立命名空间失效，不碰 timeline/popular
            Cache::bumpNsVersion('contentpay');

            return Response::success([
                'order_no' => $orderNo,
                'product_type' => $productType,
                'target_id' => $targetId,
                'pay_amount' => number_format($pay, 2, '.', ''),
                'discount' => $discount,
                'expire_at' => $result['expire_at'],
                'balance' => number_format($balanceAfter, 2, '.', ''),
                'points' => $pointsLeft,
            ], '解锁成功');
        } catch (\Throwable $e) {
            Logger::error('[Hublog contentPay buy] ' . $e->getMessage());
            return Response::error('购买失败，请重试', 500);
        }
    }

    // ==================== V115：直接支付 ====================

    /** GET /api/content-pay/channels —— 当前端/配置下可用的支付渠道 */
    public function channels(Request $request): Response
    {
        $this->requireUser($request);
        $platform = strtolower(trim((string)$request->getString('platform')));
        return Response::success([
            'channels' => Direct::channels($platform),
            'hint' => '余额支付即时解锁；在线支付完成回调后自动解锁，未支付订单 '
                . Direct::timeoutMinutes() . ' 分钟后自动关闭。',
        ]);
    }

    /**
     * POST /api/content-pay/direct-create —— 直接支付下单
     * body: { product_type, target_id, channel, platform, qr(bool), refund_ack }
     * 价格只从服务端商品读；返回 qr_code（网页扫码）或 orderInfo（App 唤起支付）。
     */
    public function directCreate(Request $request): Response
    {
        $user = $this->requireUser($request);
        $userId = (int)$user['id'];
        $productType = (string)$request->getString('product_type');
        $targetId = $request->getInt('target_id');
        $channel = strtolower(trim((string)$request->getString('channel')));
        $platform = strtolower(trim((string)$request->getString('platform')));
        $qr = (int)$request->getInt('qr') === 1;
        $refundAck = $request->getInt('refund_ack', 0);

        if (!in_array($productType, [Repo::PRODUCT_POST, Repo::PRODUCT_COLUMN], true) || $targetId <= 0) {
            return Response::error('参数错误', 400);
        }
        if (!in_array($channel, [Direct::CH_WXPAY, Direct::CH_ALIPAY, Direct::CH_IAP], true)) {
            return Response::error('请选择在线支付方式', 400);
        }
        if (!Direct::channelAvailable($channel, $platform)) {
            return Response::error('该支付方式当前不可用，请使用余额支付', 403);
        }
        $policy = Refund::policy();
        if (!empty($policy['notice_required']) && $refundAck !== 1) {
            return Response::error('请先勾选知悉退款规则后再购买', 400);
        }

        $product = Repo::findProduct($productType, $targetId);
        if (!$product || (int)$product['status'] !== 1) {
            return Response::error('该内容暂不可购买', 404);
        }
        // 作者本人免购
        $authorId = $productType === Repo::PRODUCT_POST
            ? Repo::findPostAuthorId($targetId)
            : (int)(Repo::findColumn($targetId)['owner_id'] ?? 0);
        if ($authorId !== null && $authorId > 0 && $authorId === $userId) {
            return Response::success(['already_unlocked' => true, 'reason' => 'author'], '作者本人无需购买');
        }
        // 已解锁不重复卖
        $ent = Repo::findEntitlement($userId, $productType, $targetId);
        if (Repo::entitlementActive($ent)) {
            return Response::success([
                'already_unlocked' => true, 'expire_at' => $ent['expire_at'] ?? null,
            ], '已解锁，无需重复购买');
        }
        // 断点续付：已有 pending 单直接复用，不重复建单
        $pending = Repo::findPendingOrder($userId, $productType, $targetId);
        if ($pending && (string)$pending['channel'] === $channel) {
            return Response::success([
                'order_no' => $pending['order_no'], 'amount' => number_format((float)$pending['pay_amount'], 2, '.', ''),
                'channel' => $channel, 'expire_at' => $pending['expire_at'], 'reused' => true,
            ], '待支付订单已存在，请继续支付');
        }
        if ($pending) {
            Database::update('content_orders', ['status' => 'closed'], 'id = ?', [(int)$pending['id']]);
        }

        $price = max(0, round((float)$product['price'], 2));
        if ($price <= 0) return Response::error('该内容未设置价格', 400);

        // IAP：商品 ID 由服务端按商品生成，App 端拿它去 App Store 下单
        if ($channel === Direct::CH_IAP) {
            $order = Repo::createPendingOrder(
                $userId, $productType, $targetId, (string)($product['post_type'] ?? 'normal'),
                $price, $channel, Direct::timeoutMinutes()
            );
            return Response::success([
                'order_no' => $order['order_no'], 'amount' => number_format($price, 2, '.', ''),
                'channel' => $channel, 'expire_at' => $order['expire_at'],
                'product_id' => 'hublog_' . $productType . '_' . $targetId,
                'hint' => 'iOS 数字内容请通过 App Store 内购完成支付，支付后在订单页确认。',
            ], '内购订单已创建');
        }

        $order = Repo::createPendingOrder(
            $userId, $productType, $targetId, (string)($product['post_type'] ?? 'normal'),
            $price, $channel, Direct::timeoutMinutes()
        );
        $desc = '解锁内容 #' . $targetId . ' ' . number_format($price, 2, '.', '') . ' 元';
        $cfg = Direct::gatewayConfig($channel);
        if ($channel === Direct::CH_WXPAY) {
            $res = $qr
                ? PaymentGateway::wxpayNativeOrder($order['order_no'], $price, $desc, $cfg)
                : PaymentGateway::wxpayAppOrder($order['order_no'], $price, $desc, $cfg);
        } else {
            $res = $qr
                ? PaymentGateway::alipayQrOrder($order['order_no'], $price, $desc, $cfg)
                : PaymentGateway::alipayAppOrder($order['order_no'], $price, $desc, $cfg);
        }
        if (!$res['ok']) {
            Database::update('content_orders', ['status' => 'closed'], 'id = ?', [$order['order_id']]);
            Logger::error('[Hublog contentPay directCreate] ' . ($res['reason'] ?? '下单失败'));
            return Response::error((string)($res['reason'] ?? '下单失败'), 500);
        }

        $payload = [
            'order_no' => $order['order_no'], 'amount' => number_format($price, 2, '.', ''),
            'channel' => $channel, 'expire_at' => $order['expire_at'],
        ];
        if ($qr) {
            $payload['pay_scene'] = 'qr';
            $payload['qr_code'] = (string)($res['code_url'] ?? $res['qr_code'] ?? '');
        } elseif ($channel === Direct::CH_WXPAY) {
            $payload['orderInfo'] = $res['params'];
        } else {
            $payload['orderInfo'] = $res['orderInfo'];
        }
        return Response::success($payload, '下单成功');
    }

    /** GET /api/content-pay/order?order_no=... —— 前端扫码/App 支付后轮询解锁状态 */
    public function orderStatus(Request $request): Response
    {
        $user = $this->requireUser($request);
        $orderNo = trim((string)$request->getString('order_no'));
        $order = $orderNo !== '' ? Repo::findOrder($orderNo) : null;
        if (!$order || (int)$order['user_id'] !== (int)$user['id']) {
            return Response::error('订单不存在', 404);
        }
        return Response::success([
            'order_no' => $order['order_no'],
            'status' => $order['status'],
            'channel' => $order['channel'] ?? 'balance',
            'amount' => number_format((float)$order['pay_amount'], 2, '.', ''),
            'paid_at' => $order['paid_at'],
            'expire_at' => $order['expire_at'],
        ]);
    }

    /**
     * POST /api/content-pay/iap-confirm —— App 支付成功后提交 receipt 由服务端复核并发货。
     * 只有 userId/订单/凭证/商品号全部匹配才发货；重复 transaction_id 由回调流水唯一键拦截。
     */
    public function iapConfirm(Request $request): Response
    {
        $user = $this->requireUser($request);
        $orderNo = trim((string)$request->getString('order_no'));
        $receipt = (string)$request->getString('receipt');
        $order = $orderNo !== '' ? Repo::findOrder($orderNo) : null;
        if (!$order || (int)$order['user_id'] !== (int)$user['id']) {
            return Response::error('订单不存在', 404);
        }
        if ((string)($order['channel'] ?? '') !== Direct::CH_IAP) {
            return Response::error('该订单不是内购订单', 400);
        }
        if ((string)$order['status'] === 'paid') {
            return Response::success(['already_unlocked' => true, 'order_no' => $orderNo], '已解锁');
        }
        $expectedProduct = 'hublog_' . $order['product_type'] . '_' . $order['target_id'];
        $verify = Direct::verifyIapReceipt($receipt, $expectedProduct);
        if (!$verify['ok']) {
            return Response::error($verify['reason'] ?? '内购凭证无效', 400);
        }
        $amountFen = (int)round((float)$order['pay_amount'] * 100);
        $result = Direct::markPaid(
            Direct::CH_IAP, $orderNo, (string)$verify['transaction_id'], $amountFen, $receipt
        );
        if (!$result['ok']) {
            return Response::error($result['reason'] ?? '确认失败', 400);
        }
        return Response::success(['order_no' => $orderNo, 'status' => 'paid'], '解锁成功');
    }

    /** 我的订单分页 */
    public function orders(Request $request): Response
    {
        $user = $this->requireUser($request);
        $userId = (int)$user['id'];
        $page = max(1, $request->getInt('page', 1));
        $limit = min(50, max(1, $request->getInt('limit', 20)));
        $data = Repo::myOrders($userId, $page, $limit);
        $refundMap = Refund::mapByOrderNos(array_column($data['list'], 'order_no'));
        foreach ($data['list'] as &$order) {
            $no = (string)$order['order_no'];
            $refund = $refundMap[$no] ?? null;
            $order['refund_status'] = $refund['status'] ?? '';
            $order['refund_no'] = $refund['refund_no'] ?? '';
            $order['refundable'] = Refund::refundable($order, $userId);
        }
        unset($order);
        $data['refund_policy'] = Refund::policy();
        return Response::success($data);
    }

    /** V113：公开退款政策（购买页条款展示，不需登录） */
    public function refundPolicy(Request $request): Response
    {
        return Response::success(Refund::policy());
    }

    /** V113：读者申请退款（订单号 + 类型 + 理由 + 知悉勾选） */
    public function refundApply(Request $request): Response
    {
        $user = $this->requireUser($request);
        $result = Refund::apply(
            (int)$user['id'],
            trim((string)$request->getString('order_no')),
            trim((string)$request->getString('type', Refund::TYPE_NO_REASON)),
            (string)$request->getString('reason'),
            $request->getInt('refund_ack', 0)
        );
        if (!$result['ok']) {
            return Response::error($result['error'], 400);
        }
        return Response::success($result, $result['auto'] ? '退款成功，已退回现金余额' : '退款申请已提交，等待站长审核');
    }

    /** V113：我的退款单 */
    public function refunds(Request $request): Response
    {
        $user = $this->requireUser($request);
        $page = max(1, $request->getInt('page', 1));
        $limit = min(50, max(1, $request->getInt('limit', 20)));
        return Response::success(Refund::myList((int)$user['id'], $page, $limit));
    }

    /** 我的已解锁权益 */
    public function entitlements(Request $request): Response
    {
        $user = $this->requireUser($request);
        $userId = (int)$user['id'];
        return Response::success(['list' => Repo::myEntitlements($userId)]);
    }

    /**
     * V112：我的内容收益（作者视角）。
     * 读时先跑一次懒结算，把已过可退期的收入转成真实余额，
     * 这样作者看到的「可结算」与钱包余额始终一致。
     */
    public function settlements(Request $request): Response
    {
        $user = $this->requireUser($request);
        $userId = (int)$user['id'];
        $settled = Settlement::settleDue($userId);
        return Response::success([
            'summary' => Settlement::summary($userId),
            'list' => Settlement::list($userId, min(50, max(1, $request->getInt('limit', 20)))),
            'just_settled' => [
                'count' => $settled['count'],
                'amount' => number_format($settled['amount_cents'] / 100, 2, '.', ''),
            ],
        ]);
    }

    /** V112：手动触发到期收入结算（幂等，重复调用不会重复入账） */
    public function settle(Request $request): Response
    {
        $user = $this->requireUser($request);
        $userId = (int)$user['id'];
        $settled = Settlement::settleDue($userId);
        return Response::success([
            'count' => $settled['count'],
            'amount' => number_format($settled['amount_cents'] / 100, 2, '.', ''),
            'summary' => Settlement::summary($userId),
        ], $settled['count'] > 0 ? '已结算 ' . $settled['count'] . ' 笔收入' : '暂无到期收入');
    }

    // ==================== V116 作者提现（申请 / 试算 / 记录） ====================

    /** 提现预览：可提现额、冻结额、默认手续费率与最低额（作者钱包页初始化） */
    public function withdrawPreview(Request $request): Response
    {
        $user = $this->requireUser($request);
        $userId = (int)$user['id'];
        Settlement::settleDue($userId); // 先把到期收入转成余额，保证可提现额最新
        return Response::success([
            'summary' => Withdraw::summary($userId),
            'config' => Withdraw::config(),
            // 只下发通道名称/展示名/是否就绪，不下发任何凭证；缺凭证的通道前端不展示
            'channels' => Channels::status(),
        ]);
    }

    /** 提现试算：按金额算出手续费与到账（不落库） */
    public function withdrawQuote(Request $request): Response
    {
        $this->requireUser($request);
        $amountYuan = (float)$request->getString('amount', '0');
        $amountCents = (int)round($amountYuan * 100);
        return Response::success(Withdraw::quote($amountCents));
    }

    /** 申请提现：金额（元）转分，收款账户只收白名单脱敏字段 */
    public function withdrawApply(Request $request): Response
    {
        $user = $this->requireUser($request);
        $amountYuan = (float)$request->getString('amount', '0');
        $amountCents = (int)round($amountYuan * 100);
        $account = [
            'channel' => trim((string)$request->getString('channel', 'manual')),
            'account_masked' => trim((string)$request->getString('account_masked')),
            'bank' => trim((string)$request->getString('bank')),
            'holder' => trim((string)$request->getString('holder')),
            // 收款标识明文：只在服务端落库供转账读取，绝不回显到前端
            'pay_account' => $request->getArray('pay_account'),
        ];
        $result = Withdraw::apply((int)$user['id'], $amountCents, $account);
        if (!$result['ok']) {
            return Response::error($result['error'], 400);
        }
        return Response::success($result['withdrawal'], '提现申请已提交，等待站长审核');
    }

    /** 我的提现单列表 */
    public function withdrawList(Request $request): Response
    {
        $user = $this->requireUser($request);
        $userId = (int)$user['id'];
        return Response::success([
            'summary' => Withdraw::summary($userId),
            'list' => Withdraw::list($userId, min(50, max(1, $request->getInt('limit', 20)))),
        ]);
    }
}
