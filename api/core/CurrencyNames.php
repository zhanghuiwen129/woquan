<?php
/**
 * 货币命名（术语覆盖层）
 *
 * 定位：只改「显示文案」，绝不改 balance / points 数据库字段，也不参与任何金额计算 / 对账。
 * 数据库字段、金额精度、支付结算保持原样（balance 恒为人民币元、points 恒为积分）。
 * 改名是在 i18n 翻译「之后」执行的展示层覆盖：默认词 → 部署者配置的显示名。
 *
 * 覆盖优先级（高 → 低）：per-locale 配置 > 站点扁平配置 > 系统默认值。
 * 多站点部署时各站读自己的 settings，不会串站。
 */
declare(strict_types=1);

namespace Hublog\Core;

final class CurrencyNames
{
    /** 系统默认术语（也是「默认词」替换的识别基准） */
    public const DEFAULTS = [
        'balance' => [
            'name'     => '钱包余额',
            'unit'     => '元',
            'symbol'   => '¥',
            'decimals' => 2,
            'format'   => '{symbol}{n}',
        ],
        'points' => [
            'name'     => '积分',
            'unit'     => '分',
            'symbol'   => '',
            'decimals' => 0,
            'format'   => '{n} {unit}',
        ],
    ];

    /** 扁平配置键白名单 => [货币, 字段] */
    private const FLAT_KEYS = [
        'currency_balance_name'     => ['balance', 'name'],
        'currency_balance_unit'     => ['balance', 'unit'],
        'currency_balance_symbol'   => ['balance', 'symbol'],
        'currency_balance_decimals' => ['balance', 'decimals'],
        'currency_balance_format'   => ['balance', 'format'],
        'currency_points_name'      => ['points', 'name'],
        'currency_points_unit'      => ['points', 'unit'],
        'currency_points_symbol'    => ['points', 'symbol'],
        'currency_points_decimals'  => ['points', 'decimals'],
        'currency_points_format'    => ['points', 'format'],
    ];

    /**
     * 解析最终生效的两个货币术语配置。
     *
     * @param array  $settings  settings 全量 key=>value
     * @param string $locale    当前语言（zh-CN / en）
     * @return array{balance:array, points:array, locale:string}
     */
    public static function resolve(array $settings, string $locale = 'zh-CN'): array
    {
        $out = self::DEFAULTS;

        // ① 站点扁平配置覆盖默认
        foreach (self::FLAT_KEYS as $key => [$coin, $field]) {
            if (!array_key_exists($key, $settings)) {
                continue;
            }
            $raw = (string)$settings[$key];
            if ($raw === '') {
                continue; // 留空=沿用默认，避免误清空
            }
            $out[$coin][$field] = self::cast($field, $raw, self::DEFAULTS[$coin][$field]);
        }

        // ② per-locale JSON 再覆盖（最高优先级）：{"en":{"balance":{"name":"Balance"},"points":{"name":"Points"}}}
        $i18n = json_decode((string)($settings['currency_i18n'] ?? ''), true);
        if (is_array($i18n)) {
            $bucket = $i18n[$locale] ?? null;
            if (is_array($bucket)) {
                foreach (['balance', 'points'] as $coin) {
                    if (!isset($bucket[$coin]) || !is_array($bucket[$coin])) {
                        continue;
                    }
                    foreach ($bucket[$coin] as $field => $val) {
                        if (!array_key_exists($field, $out[$coin])) {
                            continue;
                        }
                        $out[$coin][$field] = self::cast($field, (string)$val, $out[$coin][$field]);
                    }
                }
            }
        }

        // ③ 兜底：name/unit 不允许为空，防止页面出现空白标签
        foreach (['balance', 'points'] as $coin) {
            if (trim((string)$out[$coin]['name']) === '') {
                $out[$coin]['name'] = self::DEFAULTS[$coin]['name'];
            }
            if (trim((string)$out[$coin]['unit']) === '') {
                $out[$coin]['unit'] = self::DEFAULTS[$coin]['unit'];
            }
        }

        return [
            'balance' => $out['balance'],
            'points'  => $out['points'],
            'locale'  => $locale,
        ];
    }

    /**
     * 下发给前端的载荷（供 window.HUBLOG_CURRENCY / tCurrency 使用）。
     */
    public static function payload(array $settings, string $locale = 'zh-CN'): array
    {
        $resolved = self::resolve($settings, $locale);
        return [
            'balance' => $resolved['balance'],
            'points'  => $resolved['points'],
            'locale'  => $resolved['locale'],
        ];
    }

    /**
     * 按 format 模板格式化金额（展示层，不改动真实金额）。
     *
     * 占位符：{symbol} 符号、{n} 数值、{unit} 量词。
     */
    public static function format(array $cfg, $amount): string
    {
        $decimals = max(0, min(6, (int)($cfg['decimals'] ?? 2)));
        $n = number_format((float)$amount, $decimals, '.', '');
        $format = (string)($cfg['format'] ?? '{symbol}{n}');
        $result = str_replace(
            ['{symbol}', '{n}', '{unit}'],
            [(string)($cfg['symbol'] ?? ''), $n, (string)($cfg['unit'] ?? '')],
            $format
        );
        return trim($result);
    }

    /**
     * 服务端 SSR 受控文本替换：把模板/SSR 输出里写死的「默认词」替换为当前显示名。
     *
     * 只在「用户确实改过名」时执行；未知词不替换。使用带边界的短语匹配，尽量只命中 UI 文案。
     * 前端口径以此为准首屏即正确（无闪烁、SEO 友好），JS 动态文案再由 tCurrency 兜底。
     */
    public static function applyToHtml(string $html, array $resolved): string
    {
        $b = $resolved['balance']['name'];
        $p = $resolved['points']['name'];
        $repl = [];

        // 钱包余额：默认词只在 UI 标签出现，误伤概率极低
        if ($b !== self::DEFAULTS['balance']['name']) {
            $repl['我的钱包余额'] = '我的' . $b;
            $repl['钱包余额']     = $b;
        }
        // 积分：使用明确的 UI 复合词 + 独立标签文本，避免替换用户正文里的泛词
        $renamePoints = $p !== self::DEFAULTS['points']['name'];
        if ($renamePoints) {
            foreach (['积分中心', '积分悬赏', '积分记录', '积分任务', '积分余额', '积分奖励', '积分商城'] as $phrase) {
                $repl[$phrase] = $p . mb_substr($phrase, 2);
            }
        }

        if ($repl === [] && !$renamePoints) {
            return $html;
        }

        $replace = static function (string $segment) use ($repl, $renamePoints, $p): string {
            if ($renamePoints) {
                // 独立的标签文本：<...>积分</...> / 当前余额 N 积分
                $segment = preg_replace('/>(积分)(?=<\/)/u', '>' . $p, $segment) ?? $segment;
                $segment = preg_replace('/([\d]+)\s*积分(?=[\s·<，。])/u', '$1 ' . $p, $segment) ?? $segment;
            }
            return $repl === [] ? $segment : strtr($segment, $repl);
        };

        // 与客户端 tCurrency 的 SKIP / SKIPCLS 口径对齐：正文容器与脚本/样式原样保留
        return self::replaceUiHtml($html, $replace);
    }

    /** 与客户端 SKIP 一致的标签名（不替换其内部文本） */
    private const HTML_SKIP_TAGS = [
        'SCRIPT' => true, 'STYLE' => true, 'TEXTAREA' => true,
        'INPUT' => true, 'OPTION' => true, 'PRE' => true, 'CODE' => true,
    ];

    /** 与客户端 SKIPCLS 一致的正文容器 class 集合 */
    private const HTML_SKIP_CLS = '/(?:^|\s)(?:post-content|article-body|content-body|user-content|markdown-body|comment-content|rich-text)(?:\s|$)/';

    /**
     * 把 HTML 切成「可替换段」与「豁免段」，仅对可替换段执行 $replace。
     * 栈式配对支持豁免容器内的任意嵌套标签，避免正则非贪婪提前闭合。
     */
    private static function replaceUiHtml(string $html, callable $replace): string
    {
        if (!preg_match_all('~<(?P<close>/?)(?P<tag>[a-zA-Z][a-zA-Z0-9:-]*)(?P<attrs>[^>]*?)>~s', $html, $tokens, PREG_OFFSET_CAPTURE | PREG_SET_ORDER)) {
            return $replace($html);
        }

        $stack = [];
        $ranges = [];
        $start = null;
        foreach ($tokens as $tok) {
            $tag = strtoupper($tok['tag'][0]);
            $attrs = $tok['attrs'][0];
            $offset = $tok[0][1];
            $end = $offset + strlen($tok[0][0]);
            if ($tok['close'][0] === '/') {
                if ($stack !== [] && end($stack) === $tag) {
                    array_pop($stack);
                    if ($stack === [] && $start !== null) {
                        $ranges[] = [$start, $end];
                        $start = null;
                    }
                }
                continue;
            }
            if (str_ends_with(rtrim($attrs), '/')) {
                continue;
            }
            $exempt = isset(self::HTML_SKIP_TAGS[$tag]);
            if (!$exempt && preg_match('/\bclass\s*=\s*(["\'])(.*?)\1/si', $attrs, $cm)
                && preg_match(self::HTML_SKIP_CLS, $cm[2])) {
                $exempt = true;
            }
            if ($exempt) {
                if ($stack === []) {
                    $start = $offset;
                }
                $stack[] = $tag;
            }
        }
        if ($ranges === []) {
            return $replace($html);
        }

        $out = '';
        $cursor = 0;
        foreach ($ranges as [$s, $e]) {
            if ($s > $cursor) {
                $out .= $replace(substr($html, $cursor, $s - $cursor));
            }
            $out .= substr($html, $s, $e - $s);
            $cursor = $e;
        }
        if ($cursor < strlen($html)) {
            $out .= $replace(substr($html, $cursor));
        }
        return $out;
    }

    /**
     * 协议 / 短信 / 邮件等「纯文本」边界的受控替换。
     *
     * 与 applyToHtml() 的差别：这里没有标签上下文，直接按「默认词 → 当前显示名」
     * 做整词/短语替换；只在用户确实改过名时执行，未改名原样返回（协议缺省正文逐字不变）。
     * 不写回数据库、不参与金额计算，仅用于接口出参 / 渲染前的展示层覆盖。
     */
    public static function applyToText(string $text, array $resolved): string
    {
        $b = $resolved['balance']['name'];
        $p = $resolved['points']['name'];
        $repl = [];

        if ($b !== self::DEFAULTS['balance']['name']) {
            // 余额类只替换复合词，不动裸「余额」，避免误伤其他账户语义
            $repl['我的钱包余额'] = '我的' . $b;
            $repl['账户余额']     = '账户' . $b;
            $repl['可用余额']     = '可用' . $b;
            $repl['钱包余额']     = $b;
        }

        if ($p !== self::DEFAULTS['points']['name']) {
            // 复合词先登记（strtr 内部按最长键匹配，不会二次替换新词）
            foreach ([
                '我的积分', '积分中心', '积分悬赏', '积分记录', '积分任务',
                '积分余额', '积分奖励', '积分商城', '积分兑换', '积分抵扣',
                '积分支付', '积分不足', '获得积分', '奖励积分', '扣除积分', '消耗积分',
            ] as $phrase) {
                $repl[$phrase] = str_replace('积分', $p, $phrase);
            }
            // 独立出现的默认词最后兜底（协议正文里就是要全量改名）
            $repl['积分'] = $p;
        }

        return $repl === [] ? $text : strtr($text, $repl);
    }

    /** 后台保存 per-locale JSON 的校验（结构合法才允许落库） */
    public static function sanitizeI18nJson(string $json): string
    {
        $json = trim($json);
        if ($json === '') {
            return '';
        }
        $data = json_decode($json, true);
        if (!is_array($data)) {
            return '';
        }
        $clean = [];
        foreach ($data as $locale => $bucket) {
            if (!is_string($locale) || !preg_match('/^[a-zA-Z-]{2,10}$/', $locale) || !is_array($bucket)) {
                continue;
            }
            foreach (['balance', 'points'] as $coin) {
                if (!isset($bucket[$coin]) || !is_array($bucket[$coin])) {
                    continue;
                }
                foreach ($bucket[$coin] as $field => $val) {
                    if (array_key_exists($field, self::DEFAULTS[$coin]) && is_scalar($val)) {
                        $clean[$locale][$coin][$field] = self::cast($field, (string)$val, self::DEFAULTS[$coin][$field]);
                    }
                }
            }
        }
        return $clean === [] ? '' : json_encode($clean, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** 规范化单个字段值 */
    private static function cast(string $field, string $raw, $default)
    {
        return match ($field) {
            'decimals' => max(0, min(6, (int)$raw)),
            default    => mb_substr(trim($raw), 0, 24), // 名称/符号限长，防页面被撑坏
        };
    }

    /** 供后台控制器判断哪些 key 属于货币命名域 */
    public static function configKeys(): array
    {
        return array_merge(array_keys(self::FLAT_KEYS), ['currency_i18n']);
    }

    /**
     * SSR 一处注入：服务端受控替换 + 注入前端全局配置与 tCurrency()。
     *
     * 在 index.php 的 front_html 之后调用一次，全站 6 套主题无需逐文件改。
     * @param string $frontLang 入口语言标记（zh / en）
     */
    public static function injectIntoHtml(string $html, array $settings, string $frontLang = 'zh'): string
    {
        $locale = $frontLang === 'en' ? 'en' : 'zh-CN';
        $resolved = self::resolve($settings, $locale);

        // ① 服务端文本替换（首屏即正确，SEO 友好，无闪烁）
        $html = self::applyToHtml($html, $resolved);

        // ② 注入前端全局配置 + tCurrency()（供 JS 动态文案兜底）
        $payload = json_encode(self::payload($settings, $locale), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $defaults = json_encode(self::DEFAULTS, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $script = '<script>window.HUBLOG_CURRENCY=' . $payload . ';'
            . 'window.tCurrency=function(key,opts){opts=opts||{};var c=(window.HUBLOG_CURRENCY||{})[key]||{};'
            . 'var name=c.name||key;if(opts.unit&&c.unit){name=name+" · "+c.unit;}return name;};'
            . 'window.tMoney=function(key,n){var c=(window.HUBLOG_CURRENCY||{})[key]||{};'
            . 'var d=c.decimals==null?2:parseInt(c.decimals,10);var v=Number(n||0).toFixed(d);'
            . 'var f=c.format||"{symbol}{n}";return f.replace("{symbol}",c.symbol||"").replace("{n}",v).replace("{unit}",c.unit||"").trim();};'
            // 动态文案兜底：只替换 UI 文本节点，跳过正文/脚本/输入框，防误伤用户内容
            . '(function(){var D=' . $defaults . ',C=window.HUBLOG_CURRENCY||{};'
            . 'var map={};["balance","points"].forEach(function(k){var d=D[k]&&D[k].name,c=C[k]&&C[k].name;if(d&&c&&d!==c)map[d]=c;});'
            . 'var compounds={"我的钱包余额":"balance","积分中心":"points","我的积分":"points","积分中心":"points"};'
            . 'var keys=Object.keys(map);if(!keys.length)return;'
            . 'var SKIP={SCRIPT:1,STYLE:1,TEXTAREA:1,INPUT:1,OPTION:1,PRE:1,CODE:1};'
            . 'var SKIPCLS=/(^|\\s)(post-content|article-body|content-body|user-content|markdown-body|comment-content|rich-text)(\\s|$)/;'
            . 'function conv(t){var out=t;keys.forEach(function(k){out=out.split(k).join(map[k]);});'
            . 'Object.keys(compounds).forEach(function(ph){var coin=compounds[ph];var d=D[coin]&&D[coin].name,c=C[coin]&&C[coin].name;if(d&&c&&d!==c&&out.indexOf(ph)!==-1)out=out.split(ph).join(ph.replace(d,c));});'
            . 'return out;}'
            . 'function walk(root){if(!root||!root.querySelectorAll)return;var w=document.createTreeWalker(root,NodeFilter.SHOW_TEXT,null,false);var n;'
            . 'while((n=w.nextNode())){var p=n.parentElement;if(!p||SKIP[p.tagName])continue;var q=p.closest?p.closest("[class]"):null;if(q&&SKIPCLS.test(q.className||""))continue;'
            . 'var v=n.nodeValue;if(!v||v.indexOf("钱包")<0&&v.indexOf("积分")<0&&keys.every(function(k){return v.indexOf(k)<0;}))continue;var nv=conv(v);if(nv!==v)n.nodeValue=nv;}}'
            . 'function boot(){walk(document.body);if(window.MutationObserver){var mo=new MutationObserver(function(ms){ms.forEach(function(m){m.addedNodes&&m.addedNodes.forEach(function(nd){if(nd.nodeType===1)walk(nd);});});});mo.observe(document.body,{childList:true,subtree:true});}}'
            . 'if(document.readyState==="loading")document.addEventListener("DOMContentLoaded",boot);else boot();'
            . '})();'
            . '</script>';

        // 插到 </head> 前；若模板无 head（异常/片段），退到开头。
        $pos = stripos($html, '</head>');
        return $pos === false ? ($script . $html) : (substr($html, 0, $pos) . $script . substr($html, $pos));
    }
}
