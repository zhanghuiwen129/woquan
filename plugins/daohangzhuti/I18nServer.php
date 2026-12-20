<?php
/**
 * 导航主题 · 服务端英文版渲染器（/en/ 独立路径）
 *
 * 位于插件层，通过前台扩展点 front_html 介入，核心零语言硬编码。
 *
 * 设计要点：
 *  1. front_path_alias 剥离 /en/ 前缀后，路由/SSR 全部按中文路径正常执行；
 *     本类在最终 HTML 产出后做一次性后处理，零改 SeoInjector / FrontRouter / SsrRenderer。
 *  2. 字典复用 templates/daohangzhuti/assets/js/i18n-dict.json，与客户端 i18n.js 同源。
 *  3. 只翻译界面文案（字典精确命中 + PATTERNS 规则），站点名称/描述/分类名/用户名等
 *     用户数据不在字典中，天然保持原样。
 *  4. <script>/<style> 内容先占位隔离，避免误伤 JSON-LD / 内联 JS。
 *  5. 输出 hreflang 互指 + 各自 canonical，/en/ 与中文页互不争权。
 */

declare(strict_types=1);

namespace Hublog\Plugin\daohangzhuti;

use Hublog\Core\Database;

final class I18nServer
{
    /** @var array<string,string> 中文原文 => 英文 */
    private array $dict = [];

    /** @var array<int,array{re:string,flags:string,to:string}> 动态拼接规则 */
    private array $patterns = [];

    /** @var array<string,string> 中文可配文案 => themeOpts 英文键 */
    private array $themeTextMap = [];

    /** @var array<string,string> 后台自建分类名 => 英文名（数据库读取，覆盖静态字典） */
    private array $categoryMap = [];

    /** @var array<string,string> TDK 整段/短语映射（SEO 专用，优先级高于字典） */
    private const TDK_MAP = [
        'AI工具导航 - 精选AI工具与网站' => 'AI Tool Directory - Curated AI Tools & Websites',
        'AI工具导航' => 'AI Tool Directory',
        '精选AI工具与网站' => 'Curated AI Tools & Websites',
        'AI工具' => 'AI tools',
        'AI工具推荐' => 'AI Tool Recommendations',
        '全部AI工具' => 'All AI Tools',
        '人工智能工具' => 'AI Tools',
        'AI导航' => 'AI Directory',
        '按分类浏览' => 'Browse by Category',
        '相关AI工具' => 'Related AI Tools',
        '收录名称、简介、适用场景、价格与免费额度，持续更新。' => 'Browse names, descriptions, use cases, pricing and free tiers, updated regularly.',
        '查看功能介绍、价格与免费额度。' => 'See features, pricing and free tiers.',
        '查看功能介绍、价格与免费额度' => 'See features, pricing and free tiers',
        '提交的AI工具' => 'Submitted AI Tools',
        '查看' => 'View',
        '提交收录的AI工具与网站，含简介、适用场景与价格信息。' => 'submitted AI tools and websites, with descriptions, use cases and pricing.',
        'AI工具,AI导航,人工智能工具' => 'AI tools,AI directory,artificial intelligence tools',
        // 问答/社区页走全站默认 TDK，未命中导航专用模板时至少给出可读英文标题。
        '我圈 - 轻量级多用户社区博客系统' => 'Woquan - Community & Q&A',
        '轻量级多用户社区博客系统，分享生活点滴。' => 'Community discussions, Q&A and shared discoveries.',
        '我圈,博客,社区,朋友圈' => 'community,blog,Q&A,directory',
    ];

    public function __construct(private string $themeDir)
    {
        $this->loadDict();
        $this->loadCategoryNames();
    }

    /**
     * 读取后台分类的英文名，合并进翻译字典。
     * 覆盖静态字典里的预设分类名（后台填过英文的优先），这样自建分类也能直出英文。
     */
    private function loadCategoryNames(): void
    {
        try {
            $rows = Database::fetchAll(
                "SELECT name, name_en FROM plugin_nav_categories
                 WHERE name_en IS NOT NULL AND name_en <> ''"
            );
        } catch (\Throwable $e) {
            return;
        }
        foreach ($rows as $row) {
            $zh = trim((string)($row['name'] ?? ''));
            $en = trim((string)($row['name_en'] ?? ''));
            if ($zh === '' || $en === '') {
                continue;
            }
            $this->categoryMap[$zh] = $en;
            $this->dict[$zh] = $en;
        }
    }

    private function loadDict(): void
    {
        $dir = rtrim($this->themeDir, '/');
        $files = [$dir . '/assets/js/i18n-dict.json'];
        // navqa 首页/导航页与问答页是两套独立字典：问答页的静态文案更多，必须一起合并，
        // 否则 /en/questions 等页面只在客户端翻译少量节点，SSR 首屏仍是中文。
        if (basename($dir) === 'navqa') {
            $files[] = $dir . '/assets/qa/js/i18n-dict.json';
        }
        foreach ($files as $file) {
            if (!is_file($file)) {
                continue;
            }
            $raw = file_get_contents($file);
            if ($raw === false) {
                continue;
            }
            $data = json_decode($raw, true);
            if (!is_array($data)) {
                continue;
            }
            // 后加载的问答字典覆盖同名键，保证问答文案优先。
            $this->dict = array_merge($this->dict, is_array($data['dict'] ?? null) ? $data['dict'] : []);
            $this->patterns = array_merge($this->patterns, is_array($data['patterns'] ?? null) ? $data['patterns'] : []);
            $this->themeTextMap = array_merge(
                $this->themeTextMap,
                is_array($data['themeTextMap'] ?? null) ? $data['themeTextMap'] : []
            );
        }
    }

    /**
     * 对完整 HTML 做英文版后处理。
     *
     * @param string $html     已由 SeoInjector + SsrRenderer 处理完的最终 HTML
     * @param string $enPath   英文路径（如 /en/、/en/sites）
     * @param string $zhPath   对应中文路径（如 /、/sites）
     * @param string $base     部署前缀（子目录部署时非空）
     * @param array<string,mixed> $themeOpts 主题配置（用于 _en 文案替换）
     */
    public function render(string $html, string $enPath, string $zhPath, string $base, array $themeOpts = []): string
    {
        if ($html === '') {
            return $html;
        }

        // 1) lang 属性
        $html = preg_replace_callback('/<html\b([^>]*)>/i', function ($m) {
            $attrs = preg_replace('/\blang\s*=\s*["\'][^"\']*["\']/i', '', $m[1]) ?? $m[1];
            return '<html' . rtrim($attrs) . ' lang="en">';
        }, $html, 1) ?? $html;

        // 2) TDK：title / description / keywords
        $html = $this->translateHead($html);

        // 3) 注入 hreflang 互指 + 修正 canonical/og:url 指向英文版
        $html = $this->injectAlternate($html, $enPath, $zhPath, $base);

        // 3.5) 内链本地化：{{PAGE_BASE}} 已被 SeoInjector 替换为 /xxx，
        //      英文页需整体加 /en 前缀，否则点内链跳回中文版。
        $html = $this->localizeLinks($html);

        // 4) 隔离 script/style，翻译可见文本与属性后再还原
        $protected = [];
        $html = preg_replace_callback('/<(script|style)\b[^>]*>.*?<\/\1>/is', function ($m) use (&$protected) {
            $key = "\x00I18N" . count($protected) . "\x00";
            $protected[$key] = $m[0];
            return $key;
        }, $html) ?? $html;

        // 5) 正文文本节点（只翻含中文的整节点 / 或走 PATTERNS）
        $html = preg_replace_callback('/>([^<>]+)</', function ($m) {
            return '>' . $this->translateText($m[1]) . '<';
        }, $html) ?? $html;

        // 6) 常见属性（placeholder / title / aria-label / alt / value）
        $html = preg_replace_callback('/\b(placeholder|title|aria-label|alt|value)=["\']([^"\']*)["\']/i', function ($m) {
            return $m[1] . '="' . $this->translateText($m[2]) . '"';
        }, $html) ?? $html;

        // 7) 主题可配文案的英文版（管理员自定义值也能翻）
        //    先保护 href/src 属性值：品牌名替换不得污染 URL（如 woquan.com.cn → "Clean Directory.com.cn"）。
        $attrProtected = [];
        $html = preg_replace_callback('/\b(href|src)\s*=\s*(["\'])(.*?)\2/is', function ($m) use (&$attrProtected) {
            $key = "\x00ATTR" . count($attrProtected) . "\x00";
            $attrProtected[$key] = $m[0];
            return $key;
        }, $html) ?? $html;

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

        // 7.5) 还原 href/src 属性值
        foreach ($attrProtected as $key => $snippet) {
            $html = str_replace($key, $snippet, $html);
        }

        // 8) 还原 script/style
        foreach ($protected as $key => $snippet) {
            $html = str_replace($key, $snippet, $html);
        }

        // 9) 注入后台分类中英映射，供客户端 i18n.js 合并进字典
        //    （服务端已直出英文，这里保证前端动态渲染的分类名也能翻译）
        if ($this->categoryMap !== []) {
            $json = json_encode($this->categoryMap, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if ($json !== false) {
                $json = str_replace('</', '<\\/', $json); // 防止分类名含 </script> 破坏文档
                $script = '<script>window.NAV_CAT_I18N=' . $json . ';</script>';
                $pos = stripos($html, '</head>');
                if ($pos !== false) {
                    $html = substr($html, 0, $pos) . $script . substr($html, $pos);
                }
            }
        }

        return $html;
    }

    /** 翻译 head 三件套。title/description 走 TDK_MAP + 字典；keywords 保持站点数据原样仅翻固定词。 */
    private function translateHead(string $html): string
    {
        $html = preg_replace_callback('/<title>([^<]*)<\/title>/i', function ($m) {
            return '<title>' . $this->translateTdk($m[1]) . '</title>';
        }, $html) ?? $html;

        $html = preg_replace_callback('/<meta\s+name=["\']description["\']\s+content=["\']([^"\']*)["\']\s*\/?>/i', function ($m) {
            return '<meta name="description" content="' . htmlspecialchars($this->translateTdk($m[1]), ENT_QUOTES, 'UTF-8') . '">';
        }, $html) ?? $html;

        // keywords 里是逗号分隔词，逐词翻译（用户自定义词保留）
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

    /** TDK 翻译：先整段映射，再多短语长优先替换。 */
    private function translateTdk(string $text): string
    {
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        if (isset(self::TDK_MAP[$text])) {
            return self::TDK_MAP[$text];
        }
        // 长短语优先，避免「AI工具」先于「AI工具导航」被替换
        $pairs = self::TDK_MAP;
        uksort($pairs, static fn($a, $b) => mb_strlen($b) <=> mb_strlen($a));
        foreach ($pairs as $zh => $en) {
            if ($zh !== '' && str_contains($text, $zh)) {
                $text = str_replace($zh, $en, $text);
            }
        }
        // 再叠加通用字典（长句优先）
        $keys = array_keys($this->dict);
        usort($keys, static fn($a, $b) => mb_strlen($b) <=> mb_strlen($a));
        foreach ($keys as $zh) {
            if ($zh !== '' && mb_strlen($zh) >= 3 && str_contains($text, $zh)) {
                $text = str_replace($zh, $this->dict[$zh], $text);
            }
        }
        return $text;
    }

    /** 注入 hreflang 互指，并把 canonical / og:url 改为英文版 URL。 */
    private function injectAlternate(string $html, string $enPath, string $zhPath, string $base): string
    {
        $zhUrl = '';
        $enUrl = '';
        if (preg_match('/<link\s+rel=["\']canonical["\']\s+href=["\']([^"\']*)["\']/i', $html, $m)) {
            $zhUrl = $m[1];
            $enUrl = $this->toEnUrl($zhUrl, $base);
            $html = str_replace($zhUrl, $enUrl, $html);
        }
        // og:url 同步：直接复用 canonical 推导结果，避免对已改写的 URL 二次加 /en 前缀。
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
     * 跳过：外链、锚点、JS、mailto、API、静态资源（assets/api/uploads/templates 等）。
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
            // 已是 /en/ 版本或 API/静态资源，跳过
            if (preg_match('#^/?(?:en(?:/|$)|api/|admin/|uploads/|plugins/|assets/|templates/|index\.php/api)#i', $href)) {
                return $m[0];
            }
            // 全站 SEO 资源只有一份（同时收录中英 URL），不能加 /en 前缀，否则 404。
            if (preg_match('#^(?:/index\.php)?/(?:sitemap\.xml|robots\.txt|[0-9a-f]{8,128}\.txt)$#i', $href)) {
                return $m[0];
            }
            // PATH_INFO 模式：/index.php/sites -> /index.php/en/sites
            if (preg_match('#^(/index\.php)(/.*)$#', $href, $pm)) {
                return $m[1] . $pm[1] . '/en' . $pm[2] . $m[3];
            }
            $path = '/' . ltrim($href, '/');
            return $m[1] . '/en' . $path . $m[3];
        }, $html) ?? $html;
    }

    /**
     * 由中文规范 URL 推导英文版 URL。
     * 自动适配伪静态（/sites）与 PATH_INFO（/index.php/sites）两种模式：
     *   http://host/            -> http://host/en/
     *   http://host/sites?id=1  -> http://host/en/sites?id=1
     *   http://host/index.php/sites -> http://host/index.php/en/sites
     */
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
        if ($baseTrim !== '' && str_starts_with($rest, $baseTrim)) {
            $rest = substr($rest, strlen($baseTrim));
        } else {
            $baseTrim = '';
        }
        $phpPrefix = '';
        if (str_starts_with($rest, '/index.php')) {
            $phpPrefix = '/index.php';
            $rest = substr($rest, strlen('/index.php'));
        }
        $rest = '/' . ltrim($rest, '/');
        return $origin . $baseTrim . $phpPrefix . '/en' . ($rest === '/' ? '/' : $rest) . $query;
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
        // 与客户端 i18n.js 一致：# / · / • 前缀不计入字典键，保证「#对话助手」也能命中分类英文名。
        if (preg_match('/^([·•#]+\s*)/u', $key, $m)) {
            $prefix .= $m[1];
            $key = mb_substr($key, mb_strlen($m[1], 'UTF-8'));
        }
        if ($key !== '' && isset($this->dict[$key])) {
            return $prefix . $this->dict[$key] . $suffix;
        }
        $out = $raw;
        foreach ($this->patterns as $p) {
            // JS 正则 flags 里的 g 在 PHP 中非法（preg_replace 默认全局），须剔除。
            $flags = str_replace('g', '', $p['flags']);
            $re = '/' . $p['re'] . '/' . $flags;
            $out = @preg_replace($re, $p['to'], $out) ?? $out;
        }
        return $out;
    }
}
