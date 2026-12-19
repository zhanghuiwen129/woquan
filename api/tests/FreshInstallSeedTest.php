<?php
/**
 * 全新安装集中种子护栏。
 *
 * 新装零迁移循环，全部默认数据来自 FreshInstallSeed（由 scripts/build_fresh_seed.php
 * 从纯净参考库导出）。若种子漏表 / 漏关键项 / 版本落后，新装站点会静默残缺。
 * 本测试不连数据库，纯静态守住最关键不变量，防止改迁移种子后忘记重新生成。
 */
declare(strict_types=1);

namespace Hublog\Tests;

use Hublog\Core\FreshInstallSeed;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__) . '/core/FreshInstallSeed.php';

final class FreshInstallSeedTest extends TestCase
{
    /** 种子版本必须等于 Migration::$currentVersion（从源码读） */
    public function testSeedVersionMatchesMigration(): void
    {
        $src = (string)file_get_contents(dirname(__DIR__) . '/core/Migration.php');
        $this->assertSame(
            1,
            preg_match('/private static int \$currentVersion = (\d+);/', $src, $m),
            '无法从 Migration.php 读取 $currentVersion'
        );
        $this->assertSame(
            (int)$m[1],
            FreshInstallSeed::SCHEMA_VERSION,
            '集中种子版本落后于迁移版本，请在参考库重跑 scripts/build_fresh_seed.php'
        );
    }

    /** 必备种子表必须齐全 */
    public function testRequiredSeedTablesPresent(): void
    {
        $seeds = (new \ReflectionClass(FreshInstallSeed::class))
            ->getReflectionConstant('SEEDS')->getValue();

        foreach (['settings', 'badges', 'exp_rules', 'user_levels', 'wheel_prizes', 'users'] as $table) {
            $this->assertArrayHasKey($table, $seeds, "集中种子缺少 {$table} 表");
            $this->assertNotEmpty($seeds[$table], "集中种子 {$table} 表为空");
        }
    }

    /** settings 必须含合规新增项与站点基础项（防止改迁移种子后忘重新生成） */
    public function testSettingsContainKeyDefaults(): void
    {
        $seeds = (new \ReflectionClass(FreshInstallSeed::class))
            ->getReflectionConstant('SEEDS')->getValue();

        $keys = array_column($seeds['settings'], 'value', 'key');
        foreach (['site_name', 'site_desc', 'allow_register', 'log_retention_days',
                  'personalized_recommend_enabled', 'site_police_beian'] as $key) {
            $this->assertArrayHasKey($key, $keys, "settings 种子缺少 {$key}");
        }
        $this->assertSame('180', (string)$keys['log_retention_days'], '日志留存默认应为 180 天');
    }

    /** AI 评论家签名必须用 {site_name} 占位符（动态站点名，不能写死「我圈」） */
    public function testAiAssistantBioUsesSiteNamePlaceholder(): void
    {
        $seeds = (new \ReflectionClass(FreshInstallSeed::class))
            ->getReflectionConstant('SEEDS')->getValue();

        $bio = null;
        foreach ($seeds['users'] as $u) {
            if (($u['username'] ?? '') === 'ai_assistant') {
                $bio = (string)($u['bio'] ?? '');
                break;
            }
        }
        $this->assertNotNull($bio, '集中种子缺少 ai_assistant 用户');
        $this->assertStringContainsString('{site_name}', $bio, 'AI 签名必须用 {site_name} 占位符，不能写死站点名');
        $this->assertStringNotContainsString('我是我圈内置', $bio, 'AI 签名不得写死「我圈」');
    }

    /** 种子不得夹带用户产生的数据表（settings 里不应有 license_installation_pending 等运行时键） */
    public function testSeedsDoNotContainRuntimeKeys(): void
    {
        $seeds = (new \ReflectionClass(FreshInstallSeed::class))
            ->getReflectionConstant('SEEDS')->getValue();

        $keys = array_column($seeds['settings'], 'key');
        $this->assertNotContains('license_installation_id', $keys, '种子不得夹带运行时生成的授权 ID');
        $this->assertNotContains('license_installation_pending', $keys, '种子不得夹带运行时生成的授权标记');
    }
}
