<?php
/**
 * 问答主题 · 服务端英文版渲染器（/en/ 独立路径）
 *
 * 通过前台扩展点 front_html 在最终 HTML 产出后做一次性后处理，核心零语言硬编码。
 * 字典与客户端 i18n.js 同源：templates/wendazhuti/assets/js/i18n-dict.json
 *
 * 只翻译界面文案；站点名、用户名、分类名、问题正文等用户数据不进字典，天然保持原样。
 * script/style 先占位隔离，避免误伤 JSON-LD / 内联脚本。
 */

declare(strict_types=1);

namespace Hublog\Plugin\wendazhuti;

final class I18nServer
{
    /** @var array<string,string> 中文原文 => 英文 */
    private array $dict = [];

    /** @var array<int,array{re:string,flags:string,to:string}> 动态拼接规则 */
    private array $patterns = [];

    /** @var array<string,string> 中文可配文案 => themeOpts 英文键 */
    private array $themeTextMap = [];

    /** @var array<string,string> 运行时 TDK 映射，站点品牌名由后台配置注入 */
    private array $tdkMap = [];

    /** @var string 英文站点品牌名，来自后台 brand_name_en */
    private string $brandEn = 'Zhida';

    /** @var array<string,string> UGC 长文本原文 => 英文译文 */
    private array $ugcTranslations = [];

    /** @var array<string,string> TDK 整段/短语映射（SEO 专用，优先级高于字典） */
    private const TDK_MAP = [
        '我圈 - 轻量级多用户社区博客系统' => 'Zhida - Q&A Community',
        '我圈' => 'Zhida',
        '轻量级多用户社区博客系统' => 'Lightweight Multi-user Community Platform',
        '问答社区' => 'Q&A Community',
        '知答社区' => 'Zhida Community',
        '知答' => 'Zhida',
        '欢迎来到知答社区' => 'Welcome to Zhida Community',
        '知答社区是一个专注于知识问答的社区，让好问题遇见好答案。' => 'Zhida Community is a Q&A community where good questions meet great answers.',
        '搜索问题、标签、内容...' => 'Search questions, tags, content...',
        '搜索' => 'Search',
        '话题' => 'Topic',
        '输入关键词，查找站内的真实问题与用户' => 'Enter keywords to find real questions and members',
        '问题详情' => 'Question Details',
        '问题库' => 'Question Library',
        '帮助中心' => 'Help Center',
        '社区问答' => 'Community Q&A',
        '站点统计' => 'Site Stats',
        '问题分类' => 'Categories',
        '热门标签' => 'Trending Tags',
        '话题标签' => 'Topics & Tags',
        '标签' => 'Tags',
        '活跃用户' => 'Active Members',
        '我的提问' => 'My Questions',
        '我的收藏' => 'Favorites',
        '我的钱包' => 'My Wallet',
        '积分中心' => 'Points Center',
        '消息中心' => 'Message Center',
        '系统通知' => 'System Notifications',
        '登录' => 'Log In',
        '注册' => 'Sign Up',
        '问题,标签,内容' => 'questions,tags,content',
    ];

    /** @var string 主题目录 */
    private string $themeDir;

    public function __construct(string $themeDir)
    {
        $this->themeDir = $themeDir;
        $this->loadDict();
        $this->tdkMap = self::TDK_MAP;
    }

    /**
     * 用后台「外观设置」里的英文品牌名覆盖写死的默认值。
     * 同时把站长自定义的中文品牌名加入映射，保证改过名后英文页仍正确。
     */
    private function applyBrandOptions(array $themeOpts): void
    {
        $brandEn = trim((string)($themeOpts['brand_name_en'] ?? ''));
        $this->brandEn = $brandEn !== '' ? $brandEn : 'Zhida';

        foreach (self::TDK_MAP as $zh => $en) {
            $this->tdkMap[$zh] = str_replace('Zhida', $this->brandEn, $en);
        }

        $zhBrand = trim((string)($themeOpts['brand_name'] ?? 'woquan'));
        if ($zhBrand !== '' && $zhBrand !== $this->brandEn) {
            $this->themeTextMap[$zhBrand] = 'brand_name_en';
        }
    }

    private function loadDict(): void
    {
        $file = rtrim($this->themeDir, '/') . '/assets/js/i18n-dict.json';
        if (!is_file($file)) {
            return;
        }
        $raw = file_get_contents($file);
        if ($raw === false) {
            return;
        }
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            return;
        }
        $this->dict = is_array($data['dict'] ?? null) ? $data['dict'] : [];
        $this->patterns = is_array($data['patterns'] ?? null) ? $data['patterns'] : [];
        $this->themeTextMap = is_array($data['themeTextMap'] ?? null) ? $data['themeTextMap'] : [];
    }

    /**
     * 对完整 HTML 做英文版后处理。
     *
     * @param string $html 已经 SeoInjector + SsrRenderer 处理完的最终 HTML
     * @param string $enPath 英文路径（如 /en/、/en/search）
     * @param string $zhPath 对应中文路径
     * @param string $base 子目录部署前缀
     * @param array<string,mixed> $themeOpts 主题配置（用于 _en 文案替换）
     */
    public function render(string $html, string $enPath, string $zhPath, string $base, array $themeOpts = []): string
    {
        if ($html === '') {
            return $html;
        }

        $this->applyBrandOptions($themeOpts);

        // 1) lang 属性
        $html = preg_replace_callback('/<html\b([^>]*)>/i', function ($m) {
            $attrs = preg_replace('/\blang\s*=\s*["\'][^"\']*["\']/i', '', $m[1]) ?? $m[1];
            return '<html' . rtrim($attrs) . ' lang="en">';
        }, $html, 1) ?? $html;

        // 2) TDK
        $html = $this->translateHead($html);

        // 3) hreflang 互指 + canonical / og:url 指向英文版
        $html = $this->injectAlternate($html, $enPath, $zhPath, $base);

        // 4) 内链本地化：英文页内链保持 /en 前缀
        $html = $this->localizeLinks($html);

        // 4.5) 结构化数据内联脚本里的站点描述同步英文化（脚本整体隔离前处理）
        $html = str_replace(
            ['"name":"我圈"', '"description":"轻量级多用户社区博客系统"', '"site_name":"我圈"'],
            ['"name":"' . $this->brandEn . '"', '"description":"Q&A community"', '"site_name":"' . $this->brandEn . '"'],
            $html
        );

        // 5) 隔离 script/style
        $protected = [];
        $html = preg_replace_callback('/<(script|style)\b[^>]*>.*?<\/\1>/is', function ($m) use (&$protected) {
            $key = "\x00QAI18N" . count($protected) . "\x00";
            $protected[$key] = $m[0];
            return $key;
        }, $html) ?? $html;

        // 5.5) 预翻译 UGC 长文本（问题正文/回答/评论），批量调用 AI 并缓存
        $this->prepareUgcTranslations($html);

        // 6) 可见文本节点
        $html = preg_replace_callback('/>([^<>]+)</', function ($m) {
            return '>' . $this->translateText($m[1]) . '<';
        }, $html) ?? $html;

        // 7) 常见属性
        $html = preg_replace_callback('/\b(placeholder|title|aria-label|alt|value)=["\']([^"\']*)["\']/i', function ($m) {
            return $m[1] . '="' . $this->translateText($m[2]) . '"';
        }, $html) ?? $html;

        // 8) 主题可配文案的英文版（管理员改过中文值也能翻）
        foreach ($this->themeTextMap as $zh => $enKey) {
            if ($zh === '' || !isset($themeOpts[$enKey])) {
                continue;
            }
            $en = (string)$themeOpts[$enKey];
            if ($en === '') {
                continue;
            }
            $html = str_replace($zh, $en, $html);
        }

        foreach ($protected as $key => $snippet) {
            $html = str_replace($key, $snippet, $html);
        }

        return $html;
    }

    private function translateHead(string $html): string
    {
        $html = preg_replace_callback('/<title>([^<]*)<\/title>/i', function ($m) {
            return '<title>' . $this->translateTdk($m[1]) . '</title>';
        }, $html) ?? $html;

        $html = preg_replace_callback('/<meta\s+name=["\']description["\']\s+content=["\']([^"\']*)["\']\s*\/?>/i', function ($m) {
            return '<meta name="description" content="' . htmlspecialchars($this->translateTdk($m[1]), ENT_QUOTES, 'UTF-8') . '">';
        }, $html) ?? $html;

        $html = preg_replace_callback('/<meta\s+name=["\']keywords["\']\s+content=["\']([^"\']*)["\']\s*\/?>/i', function ($m) {
            $words = explode(',', $m[1]);
            $out = [];
            foreach ($words as $w) {
                $t = trim($w);
                $out[] = $t === '' ? '' : $this->translateTdk($t);
            }
            return '<meta name="keywords" content="' . htmlspecialchars(implode(',', $out), ENT_QUOTES, 'UTF-8') . '">';
        }, $html) ?? $html;

        return $html;
    }

    private function translateTdk(string $text): string
    {
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        if (isset($this->tdkMap[$text])) {
            return $this->tdkMap[$text];
        }
        $pairs = $this->tdkMap;
        uksort($pairs, static fn($a, $b) => mb_strlen($b) <=> mb_strlen($a));
        foreach ($pairs as $zh => $en) {
            if ($zh !== '' && str_contains($text, $zh)) {
                $text = str_replace($zh, $en, $text);
            }
        }
        $keys = array_keys($this->dict);
        usort($keys, static fn($a, $b) => mb_strlen($b) <=> mb_strlen($a));
        foreach ($keys as $zh) {
            if ($zh !== '' && mb_strlen($zh) >= 3 && str_contains($text, $zh)) {
                $text = str_replace($zh, $this->dict[$zh], $text);
            }
        }
        return $text;
    }

    private function injectAlternate(string $html, string $enPath, string $zhPath, string $base): string
    {
        $zhUrl = '';
        $enUrl = '';
        if (preg_match('/<link\s+rel=["\']canonical["\']\s+href=["\']([^"\']*)["\']/i', $html, $m)) {
            $zhUrl = $m[1];
            $enUrl = $this->toEnUrl($zhUrl, $base);
            $html = str_replace($zhUrl, $enUrl, $html);
        }
        if ($enUrl !== '') {
            $html = preg_replace_callback('/<meta\s+property=["\']og:url["\']\s+content=["\'][^"\']*["\']\s*\/?>/i', function ($m) use ($enUrl) {
                return '<meta property="og:url" content="' . htmlspecialchars($enUrl, ENT_QUOTES, 'UTF-8') . '">';
            }, $html) ?? $html;
        }
        if ($zhUrl === '') {
            return $html;
        }
        $links = '<link rel="alternate" hreflang="en" href="' . htmlspecialchars($enUrl, ENT_QUOTES, 'UTF-8') . '">' . "\n"
            . '    <link rel="alternate" hreflang="zh-CN" href="' . htmlspecialchars($zhUrl, ENT_QUOTES, 'UTF-8') . '">' . "\n"
            . '    <link rel="alternate" hreflang="x-default" href="' . htmlspecialchars($zhUrl, ENT_QUOTES, 'UTF-8') . '">';
        if (str_contains($html, '</head>')) {
            $html = str_replace('</head>', '    ' . $links . "\n</head>", $html);
        }
        return $html;
    }

    /**
     * 站内链接加 /en 前缀，保证英文页内链不跳回中文版。
     * 跳过：外链、锚点、JS、mailto、API、静态资源。
     */
    private function localizeLinks(string $html): string
    {
        return preg_replace_callback('/(<a\b[^>]*\bhref=["\'])([^"\']*)(["\'])/i', function ($m) {
            $href = $m[2];
            if ($href === '' || $href[0] === '#') {
                return $m[0];
            }
            if (preg_match('#^(?:https?:|//|mailto:|tel:|javascript:|data:)#i', $href)) {
                return $m[0];
            }
            if (preg_match('#^/?(?:en(?:/|$)|api/|admin/|uploads/|plugins/|assets/|templates/|index\.php/api)#i', $href)) {
                return $m[0];
            }
            if (preg_match('#^(/index\.php)(/.*)$#', $href, $pm)) {
                return $m[1] . $pm[1] . '/en' . $pm[2] . $m[3];
            }
            $path = '/' . ltrim($href, '/');
            return $m[1] . '/en' . $path . $m[3];
        }, $html) ?? $html;
    }

    private function toEnUrl(string $zhUrl, string $base): string
    {
        if (!preg_match('#^(https?://[^/]+)(.*)$#', $zhUrl, $m)) {
            return $zhUrl;
        }
        $origin = $m[1];
        $rest = $m[2];
        $query = '';
        $q = strpos($rest, '?');
        if ($q !== false) {
            $query = substr($rest, $q);
            $rest = substr($rest, 0, $q);
        }
        $baseTrim = rtrim($base, '/');
        if ($baseTrim !== '' && strpos($rest, $baseTrim) === 0) {
            $rest = substr($rest, strlen($baseTrim));
        } else {
            $baseTrim = '';
        }
        $phpPrefix = '';
        if (strpos($rest, '/index.php') === 0) {
            $phpPrefix = '/index.php';
            $rest = substr($rest, strlen('/index.php'));
        }
        $rest = '/' . ltrim($rest, '/');
        return $origin . $baseTrim . $phpPrefix . '/en' . ($rest === '/' ? '/' : $rest) . $query;
    }

    /**
     * 收集页面中的长中文文本节点，批量翻译后写入 ugcTranslations。
     * 短文本（<=8 字）由词典/拼音层处理，不消耗翻译额度。
     */
    private function prepareUgcTranslations(string $html): void
    {
        $candidates = [];
        if (preg_match_all('/>([^<>]+)</u', $html, $matches)) {
            foreach ($matches[1] as $text) {
                $t = trim($text);
                if (mb_strlen($t, 'UTF-8') <= 8) continue;
                if (!preg_match('/[\x{4e00}-\x{9fff}]/u', $t)) continue;
                if (isset($this->dict[$t]) || isset($this->themeTextMap[$t])) continue;
                $candidates[$t] = $t;
            }
        }
        if ($candidates === []) return;

        try {
            $result = TranslationService::translate(array_values($candidates), 'en');
            foreach ($candidates as $key => $zh) {
                if (isset($result[$key]) && $result[$key] !== $zh) {
                    $this->ugcTranslations[$zh] = (string)$result[$key];
                }
            }
        } catch (\Throwable $e) {
            // 翻译服务异常时保留原文
        }
    }

    /** 单段可见文本翻译：整节点字典命中优先，否则走 PATTERNS 子串替换。 */
    private function translateText(string $raw): string
    {
        if ($raw === '' || !preg_match('/[\x{4e00}-\x{9fff}]/u', $raw)) {
            return $raw;
        }
        $trimmed = trim($raw);
        $prefix = '';
        $suffix = '';
        if (preg_match('/^(\s*)/u', $raw, $m)) {
            $prefix = $m[1];
        }
        if (preg_match('/(\s*)$/u', $raw, $m)) {
            $suffix = $m[1];
        }
        $key = $trimmed;
        // 优先整节点命中（词典里有些条目本身带「· 」前缀）
        if ($key !== '' && isset($this->dict[$key])) {
            return $prefix . $this->dict[$key] . $suffix;
        }
        if ($key !== '' && isset($this->ugcTranslations[$key])) {
            return $prefix . $this->ugcTranslations[$key] . $suffix;
        }
        if (preg_match('/^([·•#＋]+[\s\x{3000}]*)/u', $key, $m)) {
            $prefix .= $m[1];
            $key = mb_substr($key, mb_strlen($m[1], 'UTF-8'));
        }
        if ($key !== '' && isset($this->dict[$key])) {
            return $prefix . $this->dict[$key] . $suffix;
        }
        $out = $raw;
        foreach ($this->patterns as $p) {
            $flags = str_replace('g', '', $p['flags']);
            $re = '/' . $p['re'] . '/' . $flags;
            $out = @preg_replace($re, $p['to'], $out) ?? $out;
        }
        // 词典未命中的短中文串按人名处理（用户名、昵称、作者名）。
        // 长文本（正文/回答）交给机器翻译层，不在这里转拼音。
        if (preg_match('/^[\x{4e00}-\x{9fff}·]{2,8}$/u', trim($out))) {
            return $prefix . Pinyin::toLatin(trim($out)) . $suffix;
        }
        return $out;
    }
}
