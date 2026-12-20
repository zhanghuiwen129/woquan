<?php
/**
 * 网址自定义 P1：分类聚合 / 用户主页模板的真实行为回归。
 *
 * 覆盖三件事：
 *   1. UrlRule 的 category/user 三态（ACTIVE 直达 + 旧路径 301、REVERTING 新路径 301 回默认）；
 *   2. FrontRouter 能把自定义形状解析到 category.html / user.html，并产出同源 canonicalPath；
 *   3. Sitemap 的 loc 与前台 canonical 使用同一模板（不再硬编码 /c/、/u/）。
 */

declare(strict_types=1);

namespace Hublog\Tests\Behavior;

use Hublog\Core\FrontRouter;
use Hublog\Core\Sitemap;
use Hublog\Core\UrlRule;

final class CustomUrlCategoryUserBehaviorTest extends BehaviorTestCase
{
    /** @return array<string,string> */
    private function settings(string $enabled = '1'): array
    {
        return [
            'site_url' => 'https://example.com',
            'url_rewrite' => '1',
            'url_rule_enabled' => $enabled,
            'url_rule_post' => '/p/{id}',
            'url_rule_category' => '/browse/{id}',
            'url_rule_user' => '/member/{username}',
        ];
    }

    private function setSettings(array $settings): void
    {
        $stmt = $this->pdo()->prepare('INSERT INTO `settings` (`key`, `value`) VALUES (?, ?)');
        foreach ($settings as $key => $value) {
            $stmt->execute([$key, $value]);
        }
    }

    /** 测试底座未建 categories 与用户隐私列，按需补齐，避免测到「查询失败降级」而不是模板行为 */
    private function prepareTables(): void
    {
        $this->pdo()->exec(
            'CREATE TABLE IF NOT EXISTS `categories` ('
            . '`id` INTEGER PRIMARY KEY, `name` TEXT, `status` INTEGER NOT NULL DEFAULT 1)'
        );
        $cols = $this->pdo()->query('PRAGMA table_info(users)')->fetchAll(\PDO::FETCH_COLUMN, 1);
        if (!in_array('privacy_home', $cols, true)) {
            $this->pdo()->exec("ALTER TABLE `users` ADD COLUMN `privacy_home` TEXT DEFAULT 'public'");
        }
        if (!in_array('allow_search', $cols, true)) {
            $this->pdo()->exec('ALTER TABLE `users` ADD COLUMN `allow_search` INTEGER DEFAULT 1');
        }
    }

    /** @return array{0:string,1:callable} 临时主题目录 + 清理器 */
    private function themeDir(): array
    {
        $dir = sys_get_temp_dir() . '/hublog_urlrule_' . bin2hex(random_bytes(6));
        mkdir($dir, 0777, true);
        file_put_contents($dir . '/category.html', '<html></html>');
        file_put_contents($dir . '/user.html', '<html></html>');
        file_put_contents($dir . '/index.html', '<html></html>');
        return [$dir . '/', static function () use ($dir): void {
            foreach (glob($dir . '/*') ?: [] as $f) {
                @unlink($f);
            }
            @rmdir($dir);
        }];
    }

    public function testCategoryTemplateThreeStates(): void
    {
        $active = $this->settings();
        self::assertTrue(UrlRule::isActive('category', $active));
        self::assertSame('/browse/7', UrlRule::render('category', ['id' => 7], $active));
        self::assertSame(['id' => 7], UrlRule::match('category', '/browse/7', $active));
        self::assertSame('/browse/7', UrlRule::legacyToCustom('category', '/c/7', $active));
        self::assertNull(UrlRule::legacyToCustom('category', '/browse/7', $active));

        $reverting = $this->settings('0');
        self::assertSame('REVERTING', UrlRule::mode($reverting, 'category'));
        self::assertSame('/c/7', UrlRule::render('category', ['id' => 7], $reverting));
        self::assertSame('/c/7', UrlRule::customToLegacy('category', '/browse/7', $reverting));
        self::assertNull(UrlRule::customToLegacy('category', '/c/7', $reverting));
    }

    public function testUserTemplateThreeStates(): void
    {
        $active = $this->settings();
        self::assertTrue(UrlRule::isActive('user', $active));
        self::assertSame('/member/alice', UrlRule::render('user', ['username' => 'alice'], $active));
        self::assertSame(['username' => 'alice'], UrlRule::match('user', '/member/alice', $active));
        self::assertSame('/member/alice', UrlRule::legacyToCustom('user', '/u/alice', $active));

        $reverting = $this->settings('0');
        self::assertSame('/u/alice', UrlRule::render('user', ['username' => 'alice'], $reverting));
        self::assertSame('/u/alice', UrlRule::customToLegacy('user', '/member/alice', $reverting));
    }

    public function testFrontRouterResolvesCustomCategoryAndUserPaths(): void
    {
        $settings = $this->settings();
        $this->setSettings($settings);
        $this->prepareTables();
        $this->pdo()->exec("INSERT INTO categories (id, name, status) VALUES (7, '测试分类', 1)");
        [$themeDir, $cleanup] = $this->themeDir();
        try {
            $cat = (new FrontRouter('', '/browse/7', $themeDir, $settings))->resolve();
            self::assertStringEndsWith('/category.html', $cat['templatePath']);
            self::assertSame(7, (int)($cat['categoryDetail']['id'] ?? 0));
            self::assertSame('/browse/7', $cat['canonicalPath']);

            $user = (new FrontRouter('', '/member/alice', $themeDir, $settings))->resolve();
            self::assertStringEndsWith('/user.html', $user['templatePath']);
            self::assertSame('/member/alice', $user['canonicalPath']);

            $legacy = (new FrontRouter('', '/c/7', $themeDir, $settings))->resolve();
            self::assertSame(301, $legacy['earlyExit']['status'] ?? null);
            self::assertStringContainsString('/browse/7', (string)($legacy['earlyExit']['location'] ?? ''));

            $userLegacy = (new FrontRouter('', '/u/alice', $themeDir, $settings))->resolve();
            self::assertSame(301, $userLegacy['earlyExit']['status'] ?? null);
            self::assertStringContainsString('/member/alice', (string)($userLegacy['earlyExit']['location'] ?? ''));
        } finally {
            $cleanup();
        }
    }

    public function testFrontRouterRevertsCustomPathsWhenFeatureOff(): void
    {
        $settings = $this->settings('0');
        $this->setSettings($settings);
        [$themeDir, $cleanup] = $this->themeDir();
        try {
            $cat = (new FrontRouter('', '/browse/7', $themeDir, $settings))->resolve();
            self::assertSame(301, $cat['earlyExit']['status'] ?? null);
            self::assertStringContainsString('/c/7', (string)($cat['earlyExit']['location'] ?? ''));

            $user = (new FrontRouter('', '/member/alice', $themeDir, $settings))->resolve();
            self::assertSame(301, $user['earlyExit']['status'] ?? null);
            self::assertStringContainsString('/u/alice', (string)($user['earlyExit']['location'] ?? ''));
        } finally {
            $cleanup();
        }
    }

    public function testSitemapUsesSameCustomTemplates(): void
    {
        $settings = $this->settings();
        $this->setSettings($settings);
        $this->prepareTables();
        $this->pdo()->exec("INSERT INTO categories (id, name, status) VALUES (7, '测试分类', 1)");
        $this->pdo()->exec("INSERT INTO users (id, username, status, privacy_home, allow_search) VALUES (11, 'alice', 1, 'public', 1)");

        $locs = array_column(Sitemap::urls($settings, ''), 'loc');
        self::assertContains('https://example.com/browse/7', $locs);
        self::assertContains('https://example.com/member/alice', $locs);
    }
}
