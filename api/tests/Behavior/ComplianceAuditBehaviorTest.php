<?php
/**
 * 合规处置留痕护栏（176号令第七条第（八）（十一）项）。
 *
 * 锁死两类法定留痕都能写进 admin_audit_logs，且 detail 含完整要素：
 *   1. 违法信息处置：来源/对象/动作/依据/上报阶段；
 *   2. 协查导出：协查编号/法律依据/审批人/范围/条数/交付时间。
 */
declare(strict_types=1);

namespace Hublog\Tests\Behavior;

use Hublog\Core\ComplianceAudit;

final class ComplianceAuditBehaviorTest extends BehaviorTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->pdo()->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS `admin_audit_logs` (
    `id`         INTEGER PRIMARY KEY AUTOINCREMENT,
    `admin_id`   INTEGER NOT NULL DEFAULT 0,
    `action`     TEXT    NOT NULL DEFAULT '',
    `target_type` TEXT   NOT NULL DEFAULT '',
    `target_id`  TEXT    NOT NULL DEFAULT '',
    `detail`     TEXT    DEFAULT NULL,
    `ip`         TEXT    NOT NULL DEFAULT '',
    `created_at` TEXT    NOT NULL DEFAULT (datetime('now','localtime'))
);
DELETE FROM `admin_audit_logs`;
SQL);
    }

    public function testIllegalInfoRecordHasFullChain(): void
    {
        ComplianceAudit::recordIllegalInfo(
            5, 'report', 'post', 1234, 'offline', '举报原因:porn', '上级网信办', '203.0.113.1'
        );
        $rows = $this->rows('admin_audit_logs');
        $this->assertCount(1, $rows);
        $this->assertSame(ComplianceAudit::ACTION_ILLEGAL, $rows[0]['action']);
        $this->assertSame(5, (int)$rows[0]['admin_id']);
        $this->assertSame('post', $rows[0]['target_type']);
        $this->assertSame('1234', $rows[0]['target_id']);
        $this->assertSame('203.0.113.1', $rows[0]['ip']);

        $detail = json_decode((string)$rows[0]['detail'], true);
        $this->assertSame('report', $detail['source']);
        $this->assertSame('offline', $detail['action']);
        $this->assertSame('reported', $detail['stage']); // 有上报去向 → reported
        $this->assertSame('上级网信办', $detail['report_to']);
    }

    public function testIllegalInfoDismissWithoutReportIsDisposed(): void
    {
        ComplianceAudit::recordIllegalInfo(5, 'patrol', 'comment', 9, 'dismiss');
        $rows = $this->rows('admin_audit_logs');
        $detail = json_decode((string)$rows[0]['detail'], true);
        $this->assertSame('disposed', $detail['stage']);
        $this->assertSame('patrol', $detail['source']);
    }

    public function testAssistExportRecordHasFourElements(): void
    {
        ComplianceAudit::recordAssistExport(
            8, 'XH-2026-0012', '《刑事诉讼法》第54条', 3, 'users', 150, '邮寄至XX公安局', '10.0.0.8'
        );
        $rows = $this->rows('admin_audit_logs');
        $this->assertCount(1, $rows);
        $this->assertSame(ComplianceAudit::ACTION_ASSIST, $rows[0]['action']);
        $this->assertSame('assist', $rows[0]['target_type']);

        $detail = json_decode((string)$rows[0]['detail'], true);
        $this->assertSame('XH-2026-0012', $detail['case_no']);
        $this->assertSame('《刑事诉讼法》第54条', $detail['legal_basis']);
        $this->assertSame(3, $detail['approver_id']);
        $this->assertSame('users', $detail['scope']);
        $this->assertSame(150, $detail['rows']);
        $this->assertSame('delivered', $detail['stage']);
        $this->assertNotEmpty($detail['delivered_at']);
    }

    public function testInvalidEnumFallsBackSafely(): void
    {
        ComplianceAudit::recordIllegalInfo(1, 'hacker_input', 'post', 1, 'evil_action');
        $rows = $this->rows('admin_audit_logs');
        $detail = json_decode((string)$rows[0]['detail'], true);
        $this->assertSame('other', $detail['source']);
        $this->assertSame('offline', $detail['action']);
    }
}
