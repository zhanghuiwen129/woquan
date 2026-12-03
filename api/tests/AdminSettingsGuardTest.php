<?php
/**
 * 后台设置保存守卫（V108 / T03）：active_theme 只能设为「已安装且契约完整」的主题。
 *
 * 背景：settings() 是后台批量保存入口，active_theme 在其中有白名单。V108 前，
 * 管理员可把任意主题目录名直接写进 active_theme，即使该主题尚未安装或
 * theme.json 契约不完整，导致前台切到一个不可用主题。补闸后写入前复用
 * ExtensionInstallService::list('theme') 做双条件校验，不满足返回 422。
 *
 * 与仓库其它 Guard 测试同风格：纯源码文本断言，不依赖数据库。
 */

declare(strict_types=1);

namespace Hublog\Tests;

class AdminSettingsGuardTest extends \PHPUnit\Framework\TestCase
{
    private static function root(): string
    {
        return dirname(__DIR__, 2);
    }

    private static function src(string $rel): string
    {
        return (string)file_get_contents(self::root() . '/' . $rel);
    }

    /** 补闸必须复用统一门面，不得各自直查状态表。 */
    public function testSettingsReusesExtensionInstallService(): void
    {
        $src = self::src('api/controllers/AdminSettingsController.php');
        $this->assertStringContainsString('use Hublog\\Core\\ExtensionInstallService;', $src,
            'AdminSettingsController 必须引入 ExtensionInstallService');
        $this->assertStringContainsString("ExtensionInstallService::list('theme')", $src,
            'active_theme 校验必须复用统一门面以保持前后端口径一致');
    }

    /** 仅在请求显式携带 active_theme 时校验，避免误伤批量保存其它设置。 */
    public function testGuardOnlyRunsWhenKeyIsPresent(): void
    {
        $src = self::src('api/controllers/AdminSettingsController.php');
        $this->assertStringContainsString("array_key_exists('active_theme', \$data)", $src,
            '补闸必须使用 array_key_exists 判键，不能按值 truthy 判断');
    }

    /** 双条件：install_status === installed 且 valid === true，拒绝时 422。 */
    public function testGuardRequiresInstalledAndValidTheme(): void
    {
        $src = self::src('api/controllers/AdminSettingsController.php');
        $this->assertStringContainsString("['install_status'] ?? '') === 'installed'", $src,
            '必须校验目标主题安装状态为 installed');
        $this->assertStringContainsString("['valid'] ?? false) === true", $src,
            '必须校验目标主题契约完整（valid === true）');
        $this->assertStringContainsString("无法启用', 422)", $src,
            '校验失败必须返回 422，而不是静默忽略或 500');
    }

    /** active_theme 仍须在白名单内，否则补闸会让合法主题也无法保存。 */
    public function testActiveThemeRemainsAllowlisted(): void
    {
        $src = self::src('api/controllers/AdminSettingsController.php');
        $this->assertStringContainsString("'active_theme'", $src,
            'active_theme 必须仍在 settings 保存白名单内');
    }
}
