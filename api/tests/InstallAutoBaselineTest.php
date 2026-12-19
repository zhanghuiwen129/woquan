<?php
/**
 * 安装时自动建基线（unit）
 *
 * 覆盖后台「主题插件」页点「安装」这条本地登记路径：
 *   1. ExtensionInstallService::install() 成功后必须调用自动建基线；
 *   2. 建基线幂等：已有基线不重建（避免重复安装洗白篡改证据）；
 *   3. 建基线失败降级：不影响安装结果；
 *   4. AppCenterStore::hasBaseline / buildBaseline / verifyBaseline 真实行为（临时目录）。
 *
 * 全部写操作在系统临时目录内，经 setTestCacheDir() 隔离，绝不触碰真实 cache/。
 */

declare(strict_types=1);

namespace Hublog\Tests;

use Hublog\Core\AppCenterStore;
use Hublog\Core\ExtensionInstallService;
use PHPUnit\Framework\TestCase;

final class InstallAutoBaselineTest extends TestCase
{
    private string $tmp = '';
    private string $source = '';

    protected function setUp(): void
    {
        parent::setUp();
        class_exists(AppCenterStore::class, true);
        $this->tmp = sys_get_temp_dir() . '/install_baseline_' . bin2hex(random_bytes(6));
        mkdir($this->tmp . '/cache', 0775, true);
        mkdir($this->tmp . '/src', 0775, true);
        file_put_contents($this->tmp . '/src/Plugin.php', "<?php\n// demo\n");
        file_put_contents($this->tmp . '/src/plugin.json', '{"name":"demo"}');
        AppCenterStore::setTestCacheDir($this->tmp . '/cache/');
        $this->source = (string)@file_get_contents(__DIR__ . '/../core/ExtensionInstallService.php');
    }

    protected function tearDown(): void
    {
        AppCenterStore::setTestCacheDir(null);
        self::removeTree($this->tmp);
        parent::tearDown();
    }

    public function testInstallInvokesAutoBaselineAfterSuccess(): void
    {
        self::assertStringContainsString('self::tryBuildBaseline($type, $slug)', $this->source,
            'install() 成功后必须调用自动建基线');
        // 必须放在安装调用之后，避免建基线先于安装执行。
        $installPos = strpos($this->source, 'self::installPlugin($slug)');
        $baselinePos = strpos($this->source, 'self::tryBuildBaseline($type, $slug)');
        self::assertNotFalse($installPos);
        self::assertNotFalse($baselinePos);
        self::assertGreaterThan($installPos, $baselinePos, '建基线必须在安装调用之后');
    }

    public function testAutoBaselineIsIdempotentWhenBaselineExists(): void
    {
        self::assertStringContainsString('AppCenterStore::hasBaseline($type, $slug)', $this->source,
            '建基线前必须先判断是否已有基线（幂等，防止洗白篡改证据）');
    }

    public function testBaselineFailureIsDowngradedNotThrown(): void
    {
        self::assertStringContainsString('try {', substr($this->source, strpos($this->source, 'tryBuildBaseline') ?: 0));
        self::assertStringContainsString('catch (\\Throwable $e)', substr($this->source, strpos($this->source, 'tryBuildBaseline') ?: 0),
            '建基线异常必须被捕获降级，不能影响安装结果');
    }

    public function testHasBaselineAndVerifyRealBehavior(): void
    {
        self::assertFalse(AppCenterStore::hasBaseline('plugin', 'demo'));
        self::assertSame('no_baseline', AppCenterStore::verifyBaseline('plugin', 'demo')['status']);

        $built = AppCenterStore::buildBaseline('plugin', 'demo', $this->tmp . '/src');
        self::assertSame(2, $built['files'], '应记录 src 下 2 个文件的哈希');
        self::assertTrue(AppCenterStore::hasBaseline('plugin', 'demo'));
        self::assertSame('ok', AppCenterStore::verifyBaseline('plugin', 'demo')['status']);

        // 篡改一个文件：校验必须报 modified。
        file_put_contents($this->tmp . '/src/Plugin.php', "<?php\n// tampered\n");
        $verified = AppCenterStore::verifyBaseline('plugin', 'demo');
        self::assertSame('tampered', $verified['status']);
        self::assertContains('Plugin.php', $verified['modified']);

        // 幂等：已有基线时 hasBaseline 仍为 true，重复建基线调用方会自动跳过。
        self::assertTrue(AppCenterStore::hasBaseline('plugin', 'demo'));
    }

    private static function removeTree(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $entry) {
            $entry->isDir() ? @rmdir($entry->getPathname()) : @unlink($entry->getPathname());
        }
        @rmdir($dir);
    }
}
