<?php
/**
 * 货币命名（术语覆盖层）单元测试
 *
 * 覆盖：默认值回落、扁平配置覆盖、per-locale 优先级、金额格式化、
 *      服务端受控替换（只替换默认词、不动金额字段）、i18n JSON 校验。
 */
declare(strict_types=1);

namespace Hublog\Tests;

use PHPUnit\Framework\TestCase;
use Hublog\Core\CurrencyNames;
use Hublog\Core\Mailer;

final class CurrencyNamesTest extends TestCase
{
    public function testDefaultsWhenNoConfig(): void
    {
        $r = CurrencyNames::resolve([]);
        self::assertSame('钱包余额', $r['balance']['name']);
        self::assertSame('积分', $r['points']['name']);
        self::assertSame('¥', $r['balance']['symbol']);
        self::assertSame(2, $r['balance']['decimals']);
    }

    public function testFlatConfigOverridesDefault(): void
    {
        $r = CurrencyNames::resolve([
            'currency_balance_name' => '元宝',
            'currency_points_name'  => '成长值',
        ]);
        self::assertSame('元宝', $r['balance']['name']);
        self::assertSame('成长值', $r['points']['name']);
        // 未配的字段仍回落默认
        self::assertSame('¥', $r['balance']['symbol']);
    }

    public function testEmptyValueFallsBackToDefault(): void
    {
        $r = CurrencyNames::resolve(['currency_balance_name' => '   ']);
        self::assertSame('钱包余额', $r['balance']['name']);
    }

    public function testPerLocaleOverridesFlatConfig(): void
    {
        $r = CurrencyNames::resolve([
            'currency_balance_name' => '元宝',
            'currency_i18n' => '{"en":{"balance":{"name":"Gold"},"points":{"name":"Points"}}}',
        ], 'en');
        self::assertSame('Gold', $r['balance']['name']);
        self::assertSame('Points', $r['points']['name']);
        // 中文 locale 不受英文覆盖影响
        $zh = CurrencyNames::resolve([
            'currency_balance_name' => '元宝',
            'currency_i18n' => '{"en":{"balance":{"name":"Gold"}}}',
        ], 'zh-CN');
        self::assertSame('元宝', $zh['balance']['name']);
    }

    public function testFormat(): void
    {
        $cfg = CurrencyNames::DEFAULTS['balance'];
        self::assertSame('¥9.90', CurrencyNames::format($cfg, 9.9));
        self::assertSame('¥100.00', CurrencyNames::format($cfg, 100));

        $custom = ['symbol' => '◎', 'n' => '', 'unit' => '元宝', 'decimals' => 0, 'format' => '{n}{unit}'];
        self::assertSame('42元宝', CurrencyNames::format($custom, 42));
    }

    public function testApplyToHtmlOnlyWhenRenamed(): void
    {
        $body = '<p>用户正文提到积分和钱包余额，金额 ¥9.9</p>';
        $html = '<span>钱包余额</span><div>积分中心</div><article class="post-content">' . $body . '</article>';

        // 未改名：原样返回（RG-005）
        $default = CurrencyNames::resolve([]);
        self::assertSame($html, CurrencyNames::applyToHtml($html, $default));

        // 改名：UI 文案替换，正文与金额不动（RG-004）
        $renamed = CurrencyNames::resolve([
            'currency_balance_name' => '元宝',
            'currency_points_name'  => '成长值',
        ]);
        $out = CurrencyNames::applyToHtml($html, $renamed);
        self::assertStringContainsString('<span>元宝</span>', $out);
        self::assertStringContainsString('<div>成长值中心</div>', $out);
        self::assertStringContainsString('<article class="post-content">' . $body . '</article>', $out, '正文容器原样保留');
        self::assertStringContainsString('¥9.9', $out); // 金额未被破坏
    }

    public function testApplyToHtmlSkipsExemptContainersAndInlineScripts(): void
    {
        $html = '<head><script>var ui="钱包余额";</script><style>.x::after{content:"积分"}</style></head>'
            . '<body><span>钱包余额</span><span>积分</span><span>100积分</span>'
            . '<div class="markdown-body"><p>我的钱包余额有100积分，钱包余额不足了</p><pre>钱包余额</pre></div>'
            . '<div class="comment-content"><span>评论提到积分</span></div>'
            . '<footer>积分中心</footer></body>';
        $renamed = CurrencyNames::resolve([
            'currency_balance_name' => '元宝',
            'currency_points_name'  => '成长值',
        ]);

        $out = CurrencyNames::applyToHtml($html, $renamed);
        self::assertStringContainsString('<script>var ui="钱包余额";</script>', $out, '脚本不替换');
        self::assertStringContainsString('<style>.x::after{content:"积分"}</style>', $out, '样式不替换');
        self::assertStringContainsString('<div class="markdown-body"><p>我的钱包余额有100积分，钱包余额不足了</p><pre>钱包余额</pre></div>', $out, '正文容器含嵌套原样保留');
        self::assertStringContainsString('<div class="comment-content"><span>评论提到积分</span></div>', $out, '评论正文不替换');
        self::assertStringContainsString('<span>元宝</span>', $out);
        self::assertStringContainsString('<span>成长值</span>', $out);
        self::assertStringContainsString('<span>100 成长值</span>', $out);
        self::assertStringContainsString('<footer>成长值中心</footer>', $out);
    }

    public function testApplyToTextForAgreementAndTemplateBoundaries(): void
    {
        $text = '钱包余额、账户余额、可用余额、我的积分、积分中心、积分任务、获得积分、¥9.90、积分';

        // 未改名：协议缺省正文逐字不变
        self::assertSame($text, CurrencyNames::applyToText($text, CurrencyNames::resolve([])));

        $renamed = CurrencyNames::resolve([
            'currency_balance_name' => '元宝',
            'currency_points_name'  => '成长值',
        ]);
        $out = CurrencyNames::applyToText($text, $renamed);
        self::assertStringContainsString('元宝、账户元宝、可用元宝', $out);
        self::assertStringContainsString('我的成长值、成长值中心、成长值任务、获得成长值', $out);
        self::assertStringContainsString('¥9.90', $out);
        self::assertStringNotContainsString('积分', $out);
    }

    public function testMailerTemplateLocalization(): void
    {
        $text = '积分中心、钱包余额、账户余额、¥9.9';
        $settings = [
            'currency_balance_name' => '元宝',
            'currency_points_name'  => '成长值',
        ];
        self::assertSame('成长值中心、元宝、账户元宝、¥9.9', Mailer::localize($text, $settings));
        self::assertSame($text, Mailer::localize($text, []));
    }

    public function testSanitizeI18nJsonRejectsGarbage(): void
    {
        self::assertSame('', CurrencyNames::sanitizeI18nJson('not json'));
        self::assertSame('', CurrencyNames::sanitizeI18nJson('[]'));

        $clean = CurrencyNames::sanitizeI18nJson('{"en":{"balance":{"name":"Gold","bogus":"x"}},"evil<script>":{"balance":{"name":"x"}}}');
        self::assertStringContainsString('Gold', $clean);
        self::assertStringNotContainsString('bogus', $clean);
        self::assertStringNotContainsString('evil', $clean);
    }

    public function testInjectIntoHtmlAddsGlobals(): void
    {
        $html = '<html><head><title>t</title></head><body>hi</body></html>';
        $out = CurrencyNames::injectIntoHtml($html, ['currency_balance_name' => '元宝'], 'zh');
        self::assertStringContainsString('window.HUBLOG_CURRENCY', $out);
        self::assertStringContainsString('window.tCurrency', $out);
        self::assertStringContainsString('window.tMoney', $out);
        self::assertStringContainsString('元宝', $out);
        self::assertStringContainsString('</head>', $out); // 结构未破坏
    }

    public function testConfigKeysCoverAllFields(): void
    {
        $keys = CurrencyNames::configKeys();
        self::assertContains('currency_balance_name', $keys);
        self::assertContains('currency_points_name', $keys);
        self::assertContains('currency_i18n', $keys);
        self::assertCount(11, $keys);
    }

    /** 工程护栏：确认"一处注入"链路的四个关键锚点都在，防误删导致全站改名失效 */
    public function testInjectionChainAnchorsExist(): void
    {
        $root = dirname(__DIR__, 2);

        // 入口调用注入
        $index = (string)file_get_contents($root . '/index.php');
        self::assertStringContainsString('CurrencyNames::injectIntoHtml', $index);

        // 后台白名单
        $ctrl = (string)file_get_contents($root . '/api/controllers/AdminSettingsController.php');
        self::assertStringContainsString("'currency_balance_name'", $ctrl);
        self::assertStringContainsString('CurrencyNames::payload', $ctrl);

        // 下发到前端的两条链路
        $app = (string)file_get_contents($root . '/api/controllers/AppController.php');
        self::assertStringContainsString('CurrencyNames::payload', $app);
        // App / 协议正文边界：协议出参走纯文本改名覆盖层
        self::assertStringContainsString('CurrencyNames::applyToText', $app);

        // 知识付费主题协议页 SSR 首屏同源改名
        $ssr = (string)file_get_contents($root . '/templates/zhishifufei/ssr.php');
        self::assertStringContainsString('CurrencyNames::applyToText', $ssr);

        // 邮件 / 短信边界：两个发送门面统一接入改名覆盖层
        $mailer = (string)file_get_contents($root . '/api/core/Mailer.php');
        self::assertStringContainsString('CurrencyNames::applyToText', $mailer);
        $sms = (string)file_get_contents($root . '/api/core/Sms.php');
        self::assertStringContainsString('CurrencyNames::applyToText', $sms);
        $phoneCode = (string)file_get_contents($root . '/api/core/PhoneCodeService.php');
        self::assertStringContainsString('Sms::localizeText', $phoneCode);

        // 后台设置页配置区
        $page = (string)file_get_contents($root . '/admin/pages/settings.html');
        self::assertStringContainsString('setting-currency_balance_name', $page);
        self::assertStringContainsString('setting-currency_points_name', $page);
    }

    /** 基线 4.1#6：货币改名必须写审计日志 */
    public function testCurrencyRenameAuditAnchorExists(): void
    {
        $root = dirname(__DIR__, 2);
        $ctrl = (string)file_get_contents($root . '/api/controllers/AdminSettingsController.php');
        self::assertStringContainsString('admin.currency.rename', $ctrl);
        self::assertStringContainsString("'admin_audit_logs'", $ctrl);
        self::assertStringContainsString('CurrencyNames::configKeys', $ctrl);
    }

    /** 基线 4.1#2：必须有独立的启动期公共配置下发接口 + 路由 + 授权登记 */
    public function testPublicConfigEndpointAnchorsExist(): void
    {
        $root = dirname(__DIR__, 2);
        $ctrl = (string)file_get_contents($root . '/api/controllers/AdminSettingsController.php');
        self::assertStringContainsString('function publicConfig', $ctrl);
        $routes = (string)file_get_contents($root . '/api/routes.php');
        self::assertStringContainsString("'/config/public'", $routes);
        $license = (string)file_get_contents($root . '/api/tests/LicenseRouteCoverageTest.php');
        self::assertStringContainsString("'/api/config'", $license);
    }

    /**
     * 硬编码文案扫描防回流（基线 4.1#4 / 工程约束#7）。
     * 默认展示词只允许在 CurrencyNames::DEFAULTS 一处定义；业务代码不得新建
     * 「默认词 => 改名」的映射表（否则改名规则散落，改一处漏一处）。
     */
    public function testDefaultWordsOnlyDefinedInOnePlace(): void
    {
        $root = dirname(__DIR__, 2);
        $scanDirs = [
            $root . '/api/core',
            $root . '/api/controllers',
        ];
        $suspects = [];
        foreach ($scanDirs as $dir) {
            foreach (glob($dir . '/*.php') ?: [] as $file) {
                if (basename($file) === 'CurrencyNames.php') continue;
                $src = (string)file_get_contents($file);
                // 检测形如 '积分' => ... / '钱包余额' => ... 的展示映射（允许协议正文里作为普通文本出现）
                if (preg_match("/'(钱包余额|积分)'\s*=>/", $src)) {
                    $suspects[] = basename($file);
                }
            }
        }
        self::assertSame([], $suspects, '默认货币词不得在业务代码里建立展示映射表，应统一走 CurrencyNames');
    }
}
