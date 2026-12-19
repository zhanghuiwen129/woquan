<?php

declare(strict_types=1);

namespace Hublog\Tests\Behavior;

use Hublog\Core\ContentPayDirectService as Direct;
use Hublog\Core\ContentPayRefundService as Refund;
use Hublog\Core\ContentPaySettlementService as Settlement;
use PDO;

/**
 * 内容付费资金链路行为测试：退款三路径、结算逆向、直接支付回调金额校验。
 *
 * 对应回归清单 RG-001 ~ RG-008；全部在 SQLite 内存库上真实调用业务类，
 * 验证「资金动作」与「单据状态」一致，防止「钱已退、单未结」类缺陷回流。
 */
final class ContentPayRefundBehaviorTest extends BehaviorTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // 生产 SQL 使用 MySQL NOW()，SQLite 下注册等价函数
        $this->pdo()->sqliteCreateFunction('NOW', static fn(): string => date('Y-m-d H:i:s'));

        $this->pdo()->exec(<<<'SQL'
CREATE TABLE `wallet_logs` (
    `id` INTEGER PRIMARY KEY AUTOINCREMENT, `user_id` INTEGER NOT NULL, `amount` REAL NOT NULL,
    `type` TEXT NOT NULL, `biz_type` TEXT, `biz_id` INTEGER, `biz_key` TEXT,
    `balance_after` REAL, `remark` TEXT, `created_at` TEXT
);
CREATE UNIQUE INDEX `uk_wallet_biz_key` ON `wallet_logs` (`biz_key`);
CREATE TABLE `content_orders` (
    `id` INTEGER PRIMARY KEY AUTOINCREMENT, `order_no` TEXT NOT NULL, `user_id` INTEGER NOT NULL,
    `product_type` TEXT NOT NULL, `target_id` INTEGER NOT NULL, `post_type` TEXT DEFAULT '',
    `amount` REAL NOT NULL, `points_used` INTEGER DEFAULT 0, `discount` REAL DEFAULT 0,
    `pay_amount` REAL DEFAULT 0, `status` TEXT DEFAULT 'paid', `channel` TEXT DEFAULT 'wxpay',
    `trade_no` TEXT, `paid_at` TEXT, `expire_at` TEXT, `created_at` TEXT
);
CREATE UNIQUE INDEX `uk_order_no` ON `content_orders` (`order_no`);
CREATE TABLE `content_entitlements` (
    `id` INTEGER PRIMARY KEY AUTOINCREMENT, `user_id` INTEGER NOT NULL, `product_type` TEXT NOT NULL,
    `target_id` INTEGER NOT NULL, `post_type` TEXT DEFAULT 'normal', `source` TEXT DEFAULT 'purchase',
    `order_no` TEXT DEFAULT '', `expire_at` TEXT, `created_at` TEXT, `updated_at` TEXT
);
CREATE UNIQUE INDEX `uk_entitlement` ON `content_entitlements` (`user_id`,`product_type`,`target_id`);
CREATE TABLE `author_settlements` (
    `id` INTEGER PRIMARY KEY AUTOINCREMENT, `user_id` INTEGER NOT NULL, `order_no` TEXT NOT NULL,
    `product_type` TEXT NOT NULL DEFAULT 'post', `target_id` INTEGER NOT NULL DEFAULT 0,
    `gross_cents` INTEGER NOT NULL DEFAULT 0, `commission_cents` INTEGER NOT NULL DEFAULT 0,
    `net_cents` INTEGER NOT NULL DEFAULT 0, `reserve_cents` INTEGER NOT NULL DEFAULT 0,
    `status` TEXT NOT NULL DEFAULT 'pending', `available_at` TEXT NOT NULL,
    `reserve_available_at` TEXT, `owed_cents` INTEGER NOT NULL DEFAULT 0,
    `settled_at` TEXT, `biz_key` TEXT NOT NULL,
    `created_at` TEXT, `updated_at` TEXT
);
CREATE UNIQUE INDEX `uk_settle_order` ON `author_settlements` (`order_no`);
CREATE UNIQUE INDEX `uk_settle_biz` ON `author_settlements` (`biz_key`);
CREATE TABLE `refunds` (
    `id` INTEGER PRIMARY KEY AUTOINCREMENT, `refund_no` TEXT NOT NULL, `order_no` TEXT NOT NULL,
    `user_id` INTEGER NOT NULL, `author_id` INTEGER NOT NULL DEFAULT 0,
    `product_type` TEXT NOT NULL DEFAULT 'post', `target_id` INTEGER NOT NULL DEFAULT 0,
    `amount_cents` INTEGER NOT NULL DEFAULT 0, `fee_cents` INTEGER NOT NULL DEFAULT 0,
    `fee_bearer` TEXT NOT NULL DEFAULT 'reader', `type` TEXT NOT NULL DEFAULT 'no_reason',
    `reason` TEXT NOT NULL DEFAULT '', `status` TEXT NOT NULL DEFAULT 'apply',
    `audit_reason` TEXT NOT NULL DEFAULT '', `audited_by` INTEGER NOT NULL DEFAULT 0,
    `audited_at` TEXT, `refunded_at` TEXT, `biz_key` TEXT NOT NULL,
    `created_at` TEXT, `updated_at` TEXT
);
CREATE UNIQUE INDEX `uk_refund_no` ON `refunds` (`refund_no`);
CREATE UNIQUE INDEX `uk_refund_order` ON `refunds` (`order_no`);
CREATE UNIQUE INDEX `uk_refund_biz` ON `refunds` (`biz_key`);
CREATE TABLE `admin_audit_logs` (
    `id` INTEGER PRIMARY KEY AUTOINCREMENT, `admin_id` INTEGER NOT NULL DEFAULT 0,
    `action` TEXT NOT NULL DEFAULT '', `target_type` TEXT NOT NULL DEFAULT '',
    `target_id` TEXT NOT NULL DEFAULT '', `detail` TEXT, `ip` TEXT NOT NULL DEFAULT '',
    `created_at` TEXT
);
CREATE TABLE `content_pay_notices` (
    `id` INTEGER PRIMARY KEY AUTOINCREMENT, `channel` TEXT NOT NULL, `trade_no` TEXT NOT NULL,
    `order_no` TEXT NOT NULL, `amount_fen` INTEGER NOT NULL DEFAULT 0,
    `result` TEXT NOT NULL DEFAULT 'ignored', `payload_hash` TEXT NOT NULL DEFAULT '',
    `created_at` TEXT
);
CREATE UNIQUE INDEX `uk_cp_notice` ON `content_pay_notices` (`channel`,`trade_no`);
SQL);
        $this->seed('settings', ['key' => 'contentpay_allow_no_reason_refund', 'value' => '1']);
    }

    /** 准备一笔已支付订单：读者余额100、权益1条、作者待结算18元 */
    private function seedPaidOrder(string $orderNo, int $readerId = 10, int $authorId = 20, int $cents = 2000): void
    {
        $now = date('Y-m-d H:i:s');
        $this->seed('users', ['id' => $readerId, 'balance' => 100.0, 'points' => 0]);
        $this->seed('users', ['id' => $authorId, 'balance' => 0.0, 'points' => 0]);
        $this->seed('content_orders', [
            'order_no' => $orderNo, 'user_id' => $readerId, 'product_type' => 'post',
            'target_id' => 100, 'post_type' => 'normal', 'amount' => $cents / 100,
            'pay_amount' => $cents / 100, 'status' => 'paid', 'channel' => 'wxpay',
            'paid_at' => $now, 'created_at' => $now,
        ]);
        $this->seed('content_entitlements', [
            'user_id' => $readerId, 'product_type' => 'post', 'target_id' => 100,
            'post_type' => 'normal', 'source' => 'purchase', 'order_no' => $orderNo,
            'expire_at' => null, 'created_at' => $now,
        ]);
        $this->seed('author_settlements', [
            'user_id' => $authorId, 'order_no' => $orderNo, 'product_type' => 'post',
            'target_id' => 100, 'gross_cents' => $cents, 'commission_cents' => (int)round($cents * 0.1),
            'net_cents' => (int)round($cents * 0.9), 'reserve_cents' => 0, 'status' => 'pending',
            'available_at' => $now, 'owed_cents' => 0,
            'biz_key' => 'settle:' . $orderNo, 'created_at' => $now,
        ]);
    }

    private function refundRow(string $orderNo): array
    {
        $row = $this->pdo()->query(
            'SELECT * FROM refunds WHERE order_no = ' . $this->pdo()->quote($orderNo)
        )->fetch(PDO::FETCH_ASSOC);
        $this->assertIsArray($row, '退款单应存在');
        return $row;
    }

    private function balanceOf(int $userId): float
    {
        return (float)$this->pdo()->query('SELECT balance FROM users WHERE id = ' . $userId)->fetchColumn();
    }

    /** RG-001：自动退款成功后退款单必须落库为 refunded（BUG-001 回归） */
    public function testAutoRefundPersistsFinalStatusAndFunds(): void
    {
        $orderNo = 'CT-REFUND-AUTO-1';
        $this->seedPaidOrder($orderNo);

        $res = Refund::apply(10, $orderNo, Refund::TYPE_NO_REASON, '', 0);
        $this->assertTrue($res['ok'], '自动退款应成功：' . $res['error']);
        $this->assertTrue($res['auto']);
        $this->assertSame(Refund::STATUS_REFUNDED, $res['status']);

        $row = $this->refundRow($orderNo);
        $this->assertSame(Refund::STATUS_REFUNDED, $row['status'], '退款单状态须与接口返回一致');
        $this->assertNotNull($row['refunded_at'], '已退款时间须落库');
        $this->assertSame(0, (int)$row['fee_cents'], '默认费率0');
        $this->assertSame('可退期内无理由退款（自动通过）', $row['audit_reason'], '审核意见须落库');
        $this->assertSame(120.0, $this->balanceOf(10), '读者余额 +20');
        $this->assertSame(0, (int)$this->pdo()->query('SELECT COUNT(*) FROM content_entitlements WHERE user_id = 10')->fetchColumn(), '权益已撤销');
        $this->assertSame('refunded', $this->pdo()->query("SELECT status FROM content_orders WHERE order_no = '{$orderNo}'")->fetchColumn());
        $this->assertSame('reversed', $this->pdo()->query("SELECT status FROM author_settlements WHERE order_no = '{$orderNo}'")->fetchColumn());
        $this->assertSame(0, (int)$this->pdo()->query("SELECT net_cents FROM author_settlements WHERE order_no = '{$orderNo}'")->fetchColumn());
    }

    /** RG-002：后台审核退款（未改动路径）仍正确落库 */
    public function testAuditApproveStillPersistsStatus(): void
    {
        $this->pdo()->prepare('UPDATE settings SET value = ? WHERE `key` = ?')
            ->execute(['0', 'contentpay_allow_no_reason_refund']);
        $orderNo = 'CT-REFUND-AUDIT-1';
        $this->seedPaidOrder($orderNo);

        $apply = Refund::apply(10, $orderNo, Refund::TYPE_NO_REASON, '内容不符', 0);
        $this->assertTrue($apply['ok']);
        $this->assertFalse($apply['auto']);
        $this->assertSame(Refund::STATUS_APPLY, $apply['status']);
        $rid = (int)$this->refundRow($orderNo)['id'];

        $audit = Refund::audit($rid, 'approve', 99, '核实同意');
        $this->assertTrue($audit['ok'], '审核退款应成功：' . ($audit['error'] ?? ''));
        $this->assertSame(Refund::STATUS_REFUNDED, $audit['status']);
        $row = $this->refundRow($orderNo);
        $this->assertSame(Refund::STATUS_REFUNDED, $row['status']);
        $this->assertNotNull($row['refunded_at']);
        $this->assertSame(99, (int)$row['audited_by']);
        $this->assertSame(120.0, $this->balanceOf(10));
    }

    /** RG-003：人工直退（未改动路径）仍正确落库 */
    public function testManualRefundStillPersistsStatus(): void
    {
        $orderNo = 'CT-REFUND-MANUAL-1';
        $this->seedPaidOrder($orderNo);

        $res = Refund::manual(99, $orderNo, '内容违规下架退款');
        $this->assertTrue($res['ok'], '人工直退应成功：' . ($res['error'] ?? ''));
        $this->assertSame(Refund::STATUS_REFUNDED, $res['status']);
        $row = $this->refundRow($orderNo);
        $this->assertSame(Refund::STATUS_REFUNDED, $row['status']);
        $this->assertSame('内容违规下架退款', $row['audit_reason']);
        $this->assertSame(99, (int)$row['audited_by']);
        $this->assertNotNull($row['refunded_at']);
        $this->assertSame(120.0, $this->balanceOf(10));
    }

    /** RG-006：退款幂等——同一订单重复申请/人工直退只退一次 */
    public function testDuplicateRefundIsBlocked(): void
    {
        $orderNo = 'CT-REFUND-IDEM-1';
        $this->seedPaidOrder($orderNo);

        $first = Refund::apply(10, $orderNo, Refund::TYPE_NO_REASON, '', 0);
        $this->assertTrue($first['ok']);
        $again = Refund::apply(10, $orderNo, Refund::TYPE_NO_REASON, '', 0);
        $this->assertFalse($again['ok'], '重复自助申请须拒绝');
        $manual = Refund::manual(99, $orderNo, '重复人工退款');
        $this->assertFalse($manual['ok'], '重复人工退款须拒绝');

        $this->assertSame(1, (int)$this->pdo()->query('SELECT COUNT(*) FROM refunds')->fetchColumn(), '仅一条退款单');
        $this->assertSame(120.0, $this->balanceOf(10), '读者余额只加一次');
    }

    /** RG-007：结算逆向——待结算冲减、已放款从余额扣回且不足挂账 */
    public function testReverseForRefundPendingAndSettled(): void
    {
        $orderNo = 'CT-SETTLE-PENDING';
        $this->seedPaidOrder($orderNo, 11, 21, 1000);
        $r1 = Settlement::reverseForRefund($orderNo, 900, false);
        $this->assertSame(['from_pending' => 900, 'from_balance' => 0, 'owed' => 0], $r1);
        $this->assertSame('reversed', $this->pdo()->query("SELECT status FROM author_settlements WHERE order_no = '{$orderNo}'")->fetchColumn());

        $orderNo2 = 'CT-SETTLE-PAID';
        $this->seedPaidOrder($orderNo2, 12, 22, 1000);
        $this->pdo()->prepare('UPDATE author_settlements SET status = ? WHERE order_no = ?')
            ->execute(['settled', $orderNo2]);
        $this->pdo()->prepare('UPDATE users SET balance = ? WHERE id = ?')->execute([5.0, 22]);
        // 作者余额5元，追回9元 → 扣5元、挂账4元
        $r2 = Settlement::reverseForRefund($orderNo2, 900, false);
        $this->assertSame(['from_pending' => 0, 'from_balance' => 500, 'owed' => 400], $r2);
        $this->assertSame(0.0, $this->balanceOf(22));
        $this->assertSame(400, (int)$this->pdo()->query("SELECT owed_cents FROM author_settlements WHERE order_no = '{$orderNo2}'")->fetchColumn());
    }

    /** RG-008：直接支付回调金额强校验，不匹配拒绝且不发货 */
    public function testMarkPaidRejectsAmountMismatch(): void
    {
        $orderNo = 'CT-DIRECT-AMOUNT-1';
        $this->seed('content_orders', [
            'order_no' => $orderNo, 'user_id' => 13, 'product_type' => 'post',
            'target_id' => 100, 'post_type' => 'normal', 'amount' => 20.0,
            'pay_amount' => 20.0, 'status' => 'pending', 'channel' => Direct::CH_WXPAY,
            'created_at' => date('Y-m-d H:i:s'),
        ]);

        $res = Direct::markPaid(Direct::CH_WXPAY, $orderNo, 'WX-TR-1', 1);
        $this->assertFalse($res['ok']);
        $this->assertSame('金额不一致', $res['reason'] ?? '');
        $this->assertSame('pending', $this->pdo()->query("SELECT status FROM content_orders WHERE order_no = '{$orderNo}'")->fetchColumn());
        $this->assertSame(0, (int)$this->pdo()->query('SELECT COUNT(*) FROM content_entitlements WHERE user_id = 13')->fetchColumn(), '不得发货');
        $this->assertSame('rejected', $this->pdo()->query("SELECT result FROM content_pay_notices WHERE trade_no = 'WX-TR-1'")->fetchColumn());
    }
}
