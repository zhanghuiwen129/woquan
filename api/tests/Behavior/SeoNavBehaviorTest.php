<?php
/**
 * 导航主题 SEO 行为测试（2026-12-07 P0）
 *
 * 覆盖：canonical 参数白名单 + PATH_INFO 一致性、导航 TDK、noindex、sitemap 导航收录。
 * 用 SQLite 内存库真实调用，老库无 plugin_nav_* 表时 sitemap 必须优雅跳过。
 */

declare(strict_types=1);

namespace Hublog\Tests\Behavior;

use Hublog\Core\HeadInjector;
use Hublog\Core\PathResolver;
use Hublog\Core\SeoInjector;
use Hublog\Core\Sitemap;

final class SeoNavBehaviorTest extends BehaviorTestCase
{
    private function injector(string $path, string $theme): SeoInjector
    {
        $env = [
            'base' => '', 'path' => $path, 'theme' => $theme,
            'themeDir' => dirname(__DIR__, 2) . '/templates/' . $theme . '/',
            'siteSettings' => ['site_url' => 'https://woquan.top', 'url_rewrite' => '0'],
            'siteName' => '我圈', 'siteDesc' => 'AI导航', 'siteKeywords' => 'AI工具',
            'siteDescription' => '全站描述', 'siteIcp' => '', 'statsCode' => '', 'executionTime' => '1',
        ];
        return new SeoInjector($env, new HeadInjector());
    }

    public function testPageUrlConsistentAcrossRewriteModes(): void
    {
        $settings = ['site_url' => 'https://woquan.top'];
        $plain = PathResolver::pageUrl('/site', $settings + ['url_rewrite' => '1'], ['id' => 6], '');
        $pathInfo = PathResolver::pageUrl('/site', $settings + ['url_rewrite' => '0'], ['id' => 6], '');
        $this->assertSame('https://woquan.top/site?id=6', $plain);
        $this->assertSame('https://woquan.top/index.php/site?id=6', $pathInfo);
    }

    public function testNavTdkAndCanonicalWhitelist(): void
    {
        $_GET = ['id' => '6', 'utm_source' => 'spam', 'q' => 'x'];
        $route = [
            'navMeta' => ['type' => 'site', 'name' => 'Midjourney', 'category' => '图像生成',
                'desc' => 'AI绘画工具', 'best_for' => '设计师', 'price' => 'Free'],
            'postDetail' => null, 'categoryDetail' => null, 'isUnknownPath' => null,
        ];
        $html = '<html><head></head><body>{{PAGE_TITLE}}|{{PAGE_DESCRIPTION}}</body></html>';
        $out = $this->injector('/site', 'daohangzhuti')->inject($html, $route)['html'];
        $this->assertStringContainsString('Midjourney - 图像生成AI工具推荐', $out);
        // canonical 只留 id，丢弃 utm/q；PATH_INFO 模式带 /index.php
        $this->assertStringContainsString('rel="canonical" href="https://woquan.top/index.php/site?id=6"', $out);
        $this->assertStringNotContainsString('utm_source', $out);
        $_GET = [];
    }

    public function testThemeBrandNameOverridesNavTdk(): void
    {
        $env = [
            'base' => '', 'path' => '/', 'theme' => 'daohangzhuti',
            'themeDir' => dirname(__DIR__, 2) . '/templates/daohangzhuti/',
            'siteSettings' => [
                'site_url' => 'https://woquan.top', 'url_rewrite' => '0',
                'theme_opts_daohangzhuti' => json_encode([
                    'seo_brand_name' => '小智AI导航', 'seo_home_title' => '',
                ], JSON_UNESCAPED_UNICODE),
            ],
            'siteName' => '我圈', 'siteDesc' => 'AI导航', 'siteKeywords' => 'AI工具',
            'siteDescription' => '全站描述', 'siteIcp' => '', 'statsCode' => '', 'executionTime' => '1',
        ];
        $injector = new SeoInjector($env, new HeadInjector());
        $html = '<html><head></head><body>{{PAGE_TITLE}}</body></html>';
        $baseRoute = ['postDetail' => null, 'categoryDetail' => null, 'isUnknownPath' => null];

        $home = $injector->inject($html, $baseRoute + ['navMeta' => ['type' => 'home']])['html'];
        $sites = $injector->inject($html, $baseRoute + ['navMeta' => ['type' => 'sites']])['html'];
        $this->assertStringContainsString('小智AI导航 - 精选AI工具与网站 | 我圈', $home);
        $this->assertStringContainsString('全部AI工具 - 小智AI导航 | 我圈', $sites);
        $this->assertStringNotContainsString('AI工具导航 - 精选AI工具与网站', $home);
    }

    public function testNavSearchResultNoindex(): void
    {
        $_GET = ['q' => 'AI'];
        $route = ['navMeta' => ['type' => 'sites'], 'postDetail' => null, 'categoryDetail' => null, 'isUnknownPath' => null];
        $out = $this->injector('/sites', 'daohangzhuti')->inject('<html><head></head></html>', $route)['html'];
        $this->assertStringContainsString('noindex,follow', $out);
        // 其他主题的 /sites 不受影响
        $out2 = $this->injector('/sites', 'moments')->inject('<html><head></head></html>', $route)['html'];
        $this->assertStringNotContainsString('noindex,follow', $out2);
        $_GET = [];
    }

    public function testFooterCarriesPoliceBeian(): void
    {
        $env = [
            'base' => '', 'path' => '/', 'theme' => 'moments',
            'themeDir' => dirname(__DIR__, 2) . '/templates/moments/',
            'siteSettings' => [
                'site_url' => 'https://woquan.top', 'url_rewrite' => '0',
                'site_police_beian' => '粤公网安备 44000000000000号',
            ],
            'siteName' => '我圈', 'siteDesc' => '社区', 'siteKeywords' => '',
            'siteDescription' => '', 'siteIcp' => '粤ICP备00000000号',
            'statsCode' => '', 'executionTime' => '1',
        ];
        $out = (new SeoInjector($env, new HeadInjector()))
            ->inject('<html><head></head><body></body></html>', [
                'postDetail' => null, 'categoryDetail' => null, 'isUnknownPath' => null,
            ])['html'];

        $this->assertStringContainsString('window.HUBLOG_FOOTER_DATA=', $out);
        $this->assertStringContainsString('site_police_beian', $out);
        $this->assertStringContainsString('粤公网安备 44000000000000号', $out);
    }

    public function testSitemapSkipsNavTablesWhenMissing(): void
    {
        $urls = Sitemap::urls(['site_url' => 'https://woquan.top', 'url_rewrite' => '1'], '');
        // 老测试库无 plugin_nav_* 表：sitemap 仍能产出首页，不抛异常
        $this->assertNotEmpty($urls);
        $this->assertSame('https://woquan.top/', $urls[0]['loc']);
    }
}
