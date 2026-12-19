<?php
/**
 * 日志留存与合规事件日志行为测试（公安部令176号第七条第（三）项）
 *
 * 验证两件事：
 *   1. 日志保留期满足《网络安全法》二十一条「不少于六个月」的法定下限，
 *      后台误配低于下限的值必须被钳制，而不是真的把日志删短；
 *   2. Logger::event() 真的把注册/登录等事件写成结构化日志，并对 URI 类字段脱敏。
 */
declare(strict_types=1);

namespace Hublog\Tests\Behavior;

use Hublog\Core\Logger;
use ReflectionProperty;

final class LoggerRetentionBehaviorTest extends BehaviorTestCase
{
    protected function tearDown(): void
    {
        Logger::resetRetentionDays();
        $this->restoreLogDir();
        parent::tearDown();
    }

    private function restoreLogDir(): void
    {
        $prop = new ReflectionProperty(Logger::class, 'logDir');
        $prop->setAccessible(true);
        $prop->setValue(null, '');
    }

    private function useTempLogDir(): string
    {
        $dir = sys_get_temp_dir() . '/hublog_eventlog_' . bin2hex(random_bytes(6));
        mkdir($dir, 0777, true);
        $prop = new ReflectionProperty(Logger::class, 'logDir');
        $prop->setAccessible(true);
        $prop->setValue(null, $dir);
        return $dir;
    }

    public function testDefaultRetentionMeetsSixMonthLegalMinimum(): void
    {
        $this->assertGreaterThanOrEqual(180, Logger::DEFAULT_RETENTION_DAYS);
        $this->assertGreaterThanOrEqual(180, Logger::MIN_RETENTION_DAYS);
    }

    public function testConfiguredRetentionBelowMinimumIsClamped(): void
    {
        $this->seed('settings', ['key' => 'log_retention_days', 'value' => '7']);
        Logger::resetRetentionDays();
        $this->assertSame(180, Logger::retentionDays(), '低于法定下限的配置必须钳到 180 天');
    }

    public function testConfiguredRetentionAboveMinimumIsHonored(): void
    {
        $this->seed('settings', ['key' => 'log_retention_days', 'value' => '365']);
        Logger::resetRetentionDays();
        $this->assertSame(365, Logger::retentionDays(), '高于下限的合规配置应生效');
    }

    public function testEventWritesStructuredLogWithSanitizedUri(): void
    {
        $dir = $this->useTempLogDir();
        $probe = 'auth.register';
        Logger::event($probe, [
            'user_id' => 42,
            'ip'      => '203.0.113.7',
            'uri'     => '/api/auth/login?token=SECRET_TOKEN_VALUE&page=1',
        ]);

        $file = $dir . '/events-' . date('Y-m-d') . '.log';
        $this->assertFileExists($file);
        $line = trim((string)file_get_contents($file));
        $row = json_decode($line, true);
        $this->assertIsArray($row);
        $this->assertSame($probe, $row['event']);
        $this->assertSame(42, $row['user_id']);
        $this->assertSame('203.0.113.7', $row['ip']);
        $this->assertStringNotContainsString('SECRET_TOKEN_VALUE', $line, '事件日志不得落盘令牌原文');
        $this->assertStringContainsString('token=***', $line);

        // 清理
        @unlink($file);
        @rmdir($dir);
    }

    public function testEventIgnoresNonScalarContext(): void
    {
        $dir = $this->useTempLogDir();
        Logger::event('auth.login', ['user_id' => 7, 'nested' => ['secret' => 'x']]);

        $file = $dir . '/events-' . date('Y-m-d') . '.log';
        $row = json_decode(trim((string)file_get_contents($file)), true);
        $this->assertSame(7, $row['user_id']);
        $this->assertArrayNotHasKey('nested', $row, '禁止把数组/对象塞进事件日志');

        @unlink($file);
        @rmdir($dir);
    }
}
