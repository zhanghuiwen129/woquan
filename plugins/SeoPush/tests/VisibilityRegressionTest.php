<?php
/**
 * SeoPush 可见性回归测试
 *
 * 覆盖「非 public / 待审帖对外 HTTP 调用数 = 0」的前置判定逻辑：
 * 闸①（入队前）与闸②（发 HTTP 前）共用 PushService::passesVisibility。
 */
declare(strict_types=1);

namespace Hublog\Tests\SeoPush;

use Hublog\Core\VisibilityPolicy;
use Hublog\Plugin\SeoPush\PushService;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../Plugin.php';

final class VisibilityRegressionTest extends TestCase
{
    public function testPublicApprovedPostPasses(): void
    {
        $post = [
            'id' => 1,
            'status' => 1,
            'audit_state' => null,
            'visibility' => 'public',
            'user_id' => 7,
            'circle_id' => 0,
        ];
        $this->assertTrue(PushService::passesVisibility($post));
    }

    public function testCircleFriendPrivateAndPendingAreAllBlocked(): void
    {
        $base = ['id' => 2, 'status' => 1, 'audit_state' => null, 'user_id' => 7, 'circle_id' => 9];

        foreach (['circle', 'friend', 'private'] as $visibility) {
            $post = $base;
            $post['visibility'] = $visibility;
            $this->assertFalse(
                PushService::passesVisibility($post),
                '游客口径下 ' . $visibility . ' 必须不可推送'
            );
        }

        $pending = $base;
        $pending['visibility'] = 'public';
        $pending['audit_state'] = 1;
        $this->assertFalse(PushService::passesVisibility($pending), '待审帖必须不可推送');

        $offline = $base;
        $offline['visibility'] = 'public';
        $offline['status'] = 0;
        $offline['audit_state'] = 0;
        $this->assertFalse(PushService::passesVisibility($offline), '已下架帖必须不可推送');
    }

    public function testGuestVisibilityPolicyIsPublicOnly(): void
    {
        [$sql, $params] = VisibilityPolicy::where(0);
        $this->assertSame("(p.visibility = 'public')", $sql);
        $this->assertSame([], $params);
    }

    public function testGateSqlContainsStatusAuditAndGuestPolicy(): void
    {
        $source = (string)file_get_contents(__DIR__ . '/../PushService.php');
        $this->assertStringContainsString('p.status = 1', $source);
        $this->assertStringContainsString('p.audit_state IS NULL OR p.audit_state <> 1', $source);
        $this->assertStringContainsString('VisibilityPolicy::where(0)', $source);
        $this->assertStringContainsString('VisibilityPolicy::canView($post, 0)', $source);
    }

    public function testEnqueueHappensAfterVisibilityGateInHook(): void
    {
        $source = (string)file_get_contents(__DIR__ . '/../Plugin.php');
        $gateAt = strpos($source, 'PushService::fetchPublicPost($postId) === null');
        $enqueueAt = strpos($source, 'AsyncTask::defer(');
        $this->assertNotFalse($gateAt);
        $this->assertNotFalse($enqueueAt);
        $this->assertTrue($gateAt < $enqueueAt, '闸①必须位于入队之前');
    }

    public function testFetchPublicPostRejectsInvalidIdWithoutTouchingDatabase(): void
    {
        $this->assertNull(PushService::fetchPublicPost(0));
        $this->assertNull(PushService::fetchPublicPost(-1));
    }
}
