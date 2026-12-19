<?php
/**
 * 合规护栏：协议同意留痕（个保法告知同意证据链 / 176号令第七条第（十）项）。
 *
 * 锁死三件事：
 *   1. 注册写 user + privacy 两条，含 IP / UA / 协议版本 / 场景；
 *   2. 登录按"每人每天每协议一条"去重，重复登录只更新不膨胀；
 *   3. 版本随协议正文变化（后台覆盖文本 → 哈希变），且留痕异常不污染主流程。
 */
declare(strict_types=1);

namespace Hublog\Tests\Behavior;

use Hublog\Core\AgreementConsentService;
use Hublog\Core\SettingsRepository;
use Hublog\Core\Cache;

final class AgreementConsentBehaviorTest extends BehaviorTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->pdo()->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS `user_agreement_consents` (
    `id`             INTEGER PRIMARY KEY AUTOINCREMENT,
    `user_id`        INTEGER NOT NULL,
    `scene`          TEXT    NOT NULL,
    `agreement_type` TEXT    NOT NULL,
    `version`        TEXT    NOT NULL DEFAULT '',
    `ip`             TEXT    NOT NULL DEFAULT '',
    `ua`             TEXT    NOT NULL DEFAULT '',
    `created_at`     TEXT    NOT NULL DEFAULT (datetime('now','localtime'))
);
DELETE FROM `user_agreement_consents`;
DELETE FROM `settings`;
SQL);
    }

    public function testRegistrationWritesUserAndPrivacyConsent(): void
    {
        AgreementConsentService::recordRegistration(42, '203.0.113.9', 'Mozilla/5.0 TestAgent');

        $rows = $this->rows('user_agreement_consents');
        $this->assertCount(2, $rows, '注册应写 user + privacy 两条同意留痕');

        $types = array_column($rows, 'agreement_type');
        sort($types);
        $this->assertSame(['privacy', 'user'], $types);

        foreach ($rows as $row) {
            $this->assertSame(42, (int)$row['user_id']);
            $this->assertSame('register', $row['scene']);
            $this->assertSame('203.0.113.9', $row['ip']);
            $this->assertSame('Mozilla/5.0 TestAgent', $row['ua']);
            $this->assertNotEmpty($row['version'], '协议版本不得为空');
            $this->assertStringStartsWith('v1:', $row['version']);
        }
    }

    public function testConsentsCarryDistinctVersionPerAgreement(): void
    {
        AgreementConsentService::recordRegistration(7, '10.0.0.1', 'UA');
        $rows = $this->rows('user_agreement_consents');

        $versions = [];
        foreach ($rows as $row) {
            $versions[$row['agreement_type']] = $row['version'];
        }
        $this->assertArrayHasKey('user', $versions);
        $this->assertArrayHasKey('privacy', $versions);
        $this->assertNotSame($versions['user'], $versions['privacy'], '两份协议正文不同，版本哈希应不同');
    }

    public function testVersionChangesWhenAgreementTextOverrides(): void
    {
        $before = AgreementConsentService::versionOf('user');
        // 直接 seed：BehaviorTestCase 的 settings fixture 只有 key/value 两列，无 upsert 所需的 id；
        // 写库后清 site_settings 缓存，让 SettingsRepository::get 读到新正文
        $this->seed('settings', ['key' => 'agreement_user_text', 'value' => '全新协议正文 v2 ' . uniqid()]);
        Cache::delete('site_settings');
        $after = AgreementConsentService::versionOf('user');

        $this->assertNotSame($before, $after, '后台覆盖协议正文后版本哈希必须变化');
    }

    public function testLoginIsDeduplicatedPerDay(): void
    {
        AgreementConsentService::recordLogin(11, '1.1.1.1', 'UA-first');
        AgreementConsentService::recordLogin(11, '2.2.2.2', 'UA-second');
        AgreementConsentService::recordLogin(11, '3.3.3.3', 'UA-third');

        $rows = $this->rows('user_agreement_consents');
        $this->assertCount(2, $rows, '同一天三次登录 + 两种协议，仍只应有两条');
        foreach ($rows as $row) {
            $this->assertSame('login', $row['scene']);
            // 保留当日最新一次登录的 IP/UA
            $this->assertSame('3.3.3.3', $row['ip']);
            $this->assertSame('UA-third', $row['ua']);
        }
    }

    public function testRealnameConsentUsesScenePhone(): void
    {
        AgreementConsentService::record(99, 'phone', AgreementConsentService::TYPE_REALNAME, '9.9.9.9', 'UA');
        $rows = $this->rows('user_agreement_consents');
        $this->assertCount(1, $rows);
        $this->assertSame('realname', $rows[0]['agreement_type']);
        $this->assertSame('phone', $rows[0]['scene']);
    }

    public function testInvalidTypeIsIgnored(): void
    {
        AgreementConsentService::record(1, 'register', 'unknown_type', '1.1.1.1', 'UA');
        $this->assertCount(0, $this->rows('user_agreement_consents'), '非法协议类型不得写库');
    }
}
