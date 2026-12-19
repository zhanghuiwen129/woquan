<?php
/**
 * 货币改名护栏（Phase0 级，自包含环境可跑）
 *
 * 只做静态文件扫描，不依赖 autoloader / 数据库，纳入 run_tests.php 的 Phase0* glob。
 * 守护三件事：默认词单点定义、改名审计、公共配置下发接口。
 */
declare(strict_types=1);

namespace Hublog\Tests;

use PHPUnit\Framework\TestCase;

final class Phase0CurrencyGuardTest extends TestCase
{
    private static function root(): string
    {
        return dirname(__DIR__, 2);
    }

    private static function src(string $rel): string
    {
        $f = self::root() . '/' . $rel;
        return is_file($f) ? (string)file_get_contents($f) : '';
    }

    /** 默认货币词只允许在 CurrencyNames::DEFAULTS 一处作为展示映射定义 */
    public function testDefaultWordsDefinedOnlyInCore(): void
    {
        $suspects = [];
        foreach (['api/core', 'api/controllers'] as $dir) {
            foreach (glob(self::root() . '/' . $dir . '/*.php') ?: [] as $file) {
                if (basename($file) === 'CurrencyNames.php') continue;
                $src = (string)file_get_contents($file);
                if (preg_match("/'(钱包余额|积分)'\s*=>/", $src)) {
                    $suspects[] = basename($file);
                }
            }
        }
        self::assertSame([], $suspects, '默认货币词不得在业务代码里新建展示映射表，统一走 CurrencyNames');
    }

    /** 改名审计锚点 */
    public function testRenameAuditAnchorExists(): void
    {
        $ctrl = self::src('api/controllers/AdminSettingsController.php');
        self::assertStringContainsString('admin.currency.rename', $ctrl);
        self::assertStringContainsString('CurrencyNames::configKeys', $ctrl);
        self::assertStringContainsString("'admin_audit_logs'", $ctrl);
    }

    /** 公共配置下发接口 + 路由 + 授权登记 */
    public function testPublicConfigEndpointExists(): void
    {
        $ctrl = self::src('api/controllers/AdminSettingsController.php');
        self::assertStringContainsString('function publicConfig', $ctrl);
        $routes = self::src('api/routes.php');
        self::assertStringContainsString("'/config/public'", $routes);
        $license = self::src('api/tests/LicenseRouteCoverageTest.php');
        self::assertStringContainsString("'/api/config'", $license);
    }

    /** 货币命名已移到独立「会员与货币」tab，不再混在站点与界面 */
    public function testCurrencyConfigMovedToMemberTab(): void
    {
        $page = self::src('admin/pages/settings.html');
        self::assertStringContainsString('setting-tab-member', $page);
        self::assertStringContainsString('会员与货币', $page);
        self::assertStringContainsString('setting-currency_balance_name', $page);
        // 会员 tab 按钮存在
        self::assertStringContainsString('data-tab="member"', $page);
        $js = self::src('admin/js/settings.js');
        self::assertStringContainsString("member:   ['member']", $js);
    }
}
