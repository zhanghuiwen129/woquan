<?php
/**
 * 前台 SEO 文本工具与 head/元信息注入（架构评审 P1-5）
 *
 * plainText() / paragraphs() 由 index.php 原全局函数逐行搬移而来：
 * 输出被 SEO title/description、OG、JSON-LD 与 SSR 首屏共同消费，
 * 任何字节差异都会改变渲染结果，因此保留全部 null 守卫与默认参数。
 */

declare(strict_types=1);

namespace Hublog\Core;

final class SeoInjector
{
    /** 导航系主题：共用 /sites、/apps 搜索入口与 sitelinks searchbox 标记 */
    private const NAV_THEMES = ['daohangzhuti', 'navqa'];

    /**
     * @param array<string, mixed> $env 只读依赖袋（站点变量在入口已全部就绪）
     * @param HeadInjector $head 由入口构造并独占传入，保证 add()/apply() 顺序不被打乱
     */
    public function __construct(private array $env, private HeadInjector $head)
    {
    }

    /**
     * 把 Markdown 正文转成纯文本，供 SEO 的 title / description 使用
     *
     * 直接用原文会出现 ![](url)、## 、** 等标记，搜索结果摘要里很难看，
     * emoji 还会挤占标题长度。正文渲染仍走主题自己的 Markdown 管线，这里只服务 SEO。
     */
    public static function plainText(string $markdown, int $limit = 0): string
    {
        $text = strip_tags((string)$markdown);
        // 正文里可能混入非法 UTF-8 字节（历史上被截断的多字节字符）：
        // 带 /u 修饰符的正则遇到非法字节会直接返回 null，进而让整页 500。
        // 这里先丢弃非法字节，再做正则替换；后面的 null 判断是第二道保险。
        if (!mb_check_encoding($text, 'UTF-8')) {
            $clean = @iconv('UTF-8', 'UTF-8//IGNORE', $text);
            if (is_string($clean)) {
                $text = $clean;
            }
        }
        $patterns = [
            '/!\[[^\]]*\]\([^)]*\)/',   // 图片
            '/\[([^\]]*)\]\([^)]*\)/',   // 链接保留文字
            '/`{1,3}[^`]*`{1,3}/',        // 行内代码
            '/^#{1,6}\s*/m',              // 标题标记
            '/^\s*[-*+]\s+/m',            // 列表符号
            '/^\s*>\s?/m',                // 引用
            '/\*{1,2}|_{1,2}/',           // 强调
        ];
        foreach ($patterns as $re) {
            // preg_replace 遇到非法 UTF-8 会返回 null，必须保留原文而不是让后续调用崩掉
            $out = preg_replace($re, '', $text);
            if ($out !== null) {
                $text = $out;
            }
        }
        // emoji
        $out = preg_replace('/[\x{1F300}-\x{1FAFF}\x{2600}-\x{27BF}\x{2B00}-\x{2BFF}\x{FE0F}]/u', '', $text);
        if ($out !== null) {
            $text = $out;
        }
        $out = preg_replace('/\s+/u', ' ', $text);
        if ($out !== null) {
            $text = $out;
        }
        $text = trim($text);
        if ($limit > 0 && mb_strlen($text) > $limit) {
            $text = mb_substr($text, 0, $limit);
        }
        return $text;
    }

    /**
     * 把 Markdown 正文转成段落化纯文本 HTML（服务端首屏用）
     *
     * 段落之间以空行分隔，逐段折叠空白；图片/链接标记/emoji 会被清除。
     * 主题可在骨架里放 {{POST_CONTENT_TEXT}} 消费它，实现「不执行 JS 也能读到正文」。
     */
    public static function paragraphs(string $markdown, int $maxBlocks = 0): string
    {
        $blocks = preg_split('/\R{2,}/', (string)$markdown);
        $out = [];
        foreach ($blocks as $block) {
            $p = self::plainText($block);
            if ($p === '') {
                continue;
            }
            $out[] = '<p>' . htmlspecialchars($p, ENT_QUOTES, 'UTF-8') . '</p>';
            if ($maxBlocks > 0 && count($out) >= $maxBlocks) {
                break;
            }
        }
        return implode('', $out);
    }

    /**
     * 由路由路径推导 canonical 三要素：干净路径 / 白名单参数 / 绝对 URL。
     *
     * 【2026-12-07 修订】canonical 与 sitemap loc 必须字节一致。原实现从
     * REQUEST_URI 取 PATH，PATH_INFO 模式下会得到 /index.php/site，而 sitemap
     * 拼的是 /site，两者打架。此方法只吃入口已规范化的 $path（两种部署模式都
     * 是不含 /index.php 的干净路由路径），再交给 PathResolver::pageUrl() 按
     * url_rewrite 统一决定是否插 /index.php——canonical / og:url 共用此结果。
     *
     * query 白名单：/site 只留正整数 id；/sites 留 category_id + page(>=2)；
     * 其余（q/sort/utm/from/spm/before_id…）一律丢弃，避免无限 URL 空间。
     *
     * @return array{0:string, 1:array<string,int>, 2:string}
     */
    private function canonicalUrl(
        string $path,
        string $base,
        array $siteSettings,
        ?string $overridePath = null
    ): array {
        // 网址自定义：动态详情页由 FrontRouter 提供干净路径（UrlRule::postPath() 产物）。
        // 覆盖值直接作为 $clean，跳过路径推导，但仍必须走 pageUrl() 拼绝对地址。
        if ($overridePath !== null && $overridePath !== '') {
            $clean = '/' . ltrim($overridePath, '/');
            $clean = rtrim($clean, '/') ?: '/';
            return [$clean, [], \Hublog\Core\PathResolver::pageUrl($clean, $siteSettings, [], $base)];
        }
        $clean = $path;
        if ($base !== '' && str_starts_with($clean, $base)) {
            $clean = substr($clean, strlen($base));
        }
        // 防御性兜底：即便入口漏剥，也不让 /index.php 混进 canonical 路径
        if (str_starts_with($clean, '/index.php')) {
            $clean = substr($clean, strlen('/index.php'));
        }
        $clean = '/' . ltrim($clean, '/');
        $clean = rtrim($clean, '/') ?: '/';

        $params = [];
        if ($clean === '/site') {
            $id = (string)($_GET['id'] ?? '');
            if (ctype_digit($id) && (int)$id > 0) {
                $params['id'] = (int)$id;
            }
        } elseif ($clean === '/sites') {
            $cat = (string)($_GET['category_id'] ?? '');
            if (ctype_digit($cat) && (int)$cat > 0) {
                $params['category_id'] = (int)$cat;
            }
            $page = (string)($_GET['page'] ?? '');
            if (ctype_digit($page) && (int)$page >= 2) {
                $params['page'] = (int)$page;
            }
        }
        return [$clean, $params, \Hublog\Core\PathResolver::pageUrl($clean, $siteSettings, $params, $base)];
    }

    /**
     * 生成注入到公共 head 脚本块的网址自定义规则语句（不含 <script> 标签）。
     *
     * JSON_HEX_* 把 < > & ' " 全部转成 \uXXXX，杜绝 </script> 提前闭合；
     * JSON_UNESCAPED_SLASHES 保持模板可读（/p/{id}.html）。
     */
    private function buildUrlRuleScript(array $siteSettings): string
    {
        $json = json_encode(
            UrlRule::frontendPayload($siteSettings),
            JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
        );
        if (!is_string($json)) {
            $json = '{}';
        }
        return 'window.HUBLOG_URL_RULES=' . $json . ';';
    }

    /**
     * 导航主题四类页面 TDK 拼装（2026-12-07）。
     *
     * 默认模板常量内置（P0 不依赖后台 UI）。后台一旦配置 seo_nav_* 覆盖值即优先使用，
     * 未配置也不阻塞上线。description 用完整描述（不是心智默认的 300 字截断）。
     *
     * @return array{0:string,1:string,2:string} title / description / keywords
     */
    private function navTdk(array $meta, string $siteName, string $siteDesc, string $siteDescription, string $siteKeywords): array
    {
        $type = (string)($meta['type'] ?? '');
        $name = trim((string)($meta['name'] ?? ''));
        $category = trim((string)($meta['category'] ?? ''));
        $desc = trim((string)($meta['desc'] ?? ''));
        $bestFor = trim((string)($meta['best_for'] ?? ''));

        // 后台覆盖键（P1 接 UI；这里先读，未配置用内置默认）
        $settings = $this->env['siteSettings'] ?? [];
        $homeTitle = trim((string)($settings['seo_nav_home_title'] ?? ''));
        $homeDesc = trim((string)($settings['seo_nav_home_desc'] ?? ''));
        $titleTpl = trim((string)($settings['seo_nav_title_tpl'] ?? ''));
        $descTpl = trim((string)($settings['seo_nav_desc_tpl'] ?? ''));

        // 主题外观里的「首页浏览器标签标题」优先：值存在 theme_opts_{theme} 这一个
        // settings 行里，零额外查库。旧的全站 seo_nav_home_title 保留为二级回退。
        $theme = (string)($this->env['theme'] ?? '');
        $themeOptsRaw = isset($settings['theme_opts_' . $theme])
            ? json_decode((string)$settings['theme_opts_' . $theme], true)
            : null;
        $themeHomeTitle = is_array($themeOptsRaw)
            ? trim((string)($themeOptsRaw['seo_home_title'] ?? ''))
            : '';
        // 主题外观「浏览器标题品牌名」：统一替换导航类标题里的 AI工具导航，
        // 不配置时回退原品牌名，老站零改动。
        $themeBrand = is_array($themeOptsRaw)
            ? trim((string)($themeOptsRaw['seo_brand_name'] ?? ''))
            : '';
        $navBrand = $themeBrand !== '' ? $themeBrand : 'AI工具导航';

        if ($type === 'home') {
            $title = $themeHomeTitle !== '' ? $themeHomeTitle
                : ($homeTitle !== '' ? $homeTitle : ($navBrand . ' - 精选AI工具与网站 | ' . $siteName));
            $description = $homeDesc !== '' ? $homeDesc : $siteDescription;
            $keywords = $siteKeywords !== '' ? $siteKeywords : 'AI工具,AI导航,人工智能工具';
            return [$title, $description, $keywords];
        }
        if ($type === 'site' && $name !== '') {
            $title = $titleTpl !== '' ? $titleTpl : ('{name} - {category}AI工具推荐 | ' . $siteName);
            $title = str_replace(['{name}', '{category}', '{site}'], [$name, $category, $siteName], $title);
            // 无分类时去掉空的连接段，避免出现 " - AI工具推荐"
            if ($category === '') {
                $title = str_replace(' - {category}AI工具推荐', ' - AI工具推荐', $title);
            }
            $descTplUse = $descTpl !== '' ? $descTpl : '{name}：{desc}适合{best_for}。查看功能介绍、价格与免费额度。';
            // desc 已含 best_for 时避免"适合X。适合X。"重复
            $bestForPart = ($bestFor !== '' && mb_strpos($desc, $bestFor) === false) ? $bestFor : '';
            $description = str_replace(
                ['{name}', '{desc}', '{best_for}', '{category}'],
                [$name, $desc, $bestForPart, $category],
                $descTplUse
            );
            // best_for 为空时不留"适合。"病句
            if ($bestForPart === '') {
                $description = str_replace('适合。', '', $description);
            }
            $description = self::plainText($description, 300);
            $keywords = $name . ',' . ($category !== '' ? $category . 'AI工具,' : '') . $siteKeywords;
            return [$title, $description, $keywords];
        }
        if ($type === 'sites') {
            $label = $category !== '' ? $category : '全部AI工具';
            $title = $label . ' - ' . $navBrand . ' | ' . $siteName;
            $description = $category !== ''
                ? ('按分类浏览' . $category . '相关AI工具，收录名称、简介、适用场景、价格与免费额度，持续更新。')
                : $siteDescription;
            $keywords = $label . ',' . $siteKeywords;
            return [$title, $description, $keywords];
        }
        if ($type === 'user' && $name !== '') {
            $title = $name . ' 提交的AI工具 - ' . $siteName;
            $description = '查看 ' . $name . ' 提交收录的AI工具与网站，含简介、适用场景与价格信息。';
            return [$title, $description, $siteKeywords];
        }
        // 兜底：理论上不会到这里（navMeta 只在上述四类生成），仍给全站默认
        return [$siteName . ' - ' . $siteDesc, $siteDescription, $siteKeywords];
    }

    /**
     * 以只读依赖袋 + 路由结果完成全部 head/元信息注入。
     *
     * $env 键：base, path, theme, themeDir, siteSettings, siteName, siteDesc,
     * siteKeywords, siteDescription, siteIcp, statsCode, executionTime。
     * $route 键：postDetail, categoryDetail, isUnknownPath, searchQuery。
     *
     * @param array<string, mixed> $route
     * @return array{html: string, derived: array{pageBase: string, themeOpts: ?array}}
     */
    public function inject(string $html, array $route): array
    {
        $base = (string)$this->env['base'];
        $path = (string)$this->env['path'];
        $theme = (string)$this->env['theme'];
        $themeDir = (string)$this->env['themeDir'];
        $siteSettings = $this->env['siteSettings'];
        $siteName = $this->env['siteName'];
        $siteDesc = $this->env['siteDesc'];
        $siteKeywords = $this->env['siteKeywords'];
        $siteDescription = $this->env['siteDescription'];
        $siteIcp = $this->env['siteIcp'];
        $statsCode = $this->env['statsCode'];
        $executionTime = $this->env['executionTime'];
        $postDetail = $route['postDetail'] ?? null;
        $categoryDetail = $route['categoryDetail'] ?? null;
        $isUnknownPath = $route['isUnknownPath'] ?? null;
        $searchQuery = $route['searchQuery'] ?? null;
        $themeOpts = null;
        $headInjector = $this->head;

        // 注入 <base> 标签确保相对资源路径基于模板目录正确解析（避免重复注入）
        // $base 为空表示根目录部署，base href 必须以 / 开头才能正确指向站点根
        // $theme 决定相对资源（CSS/JS/图片）从哪个主题目录解析——切主题后全套资源随之切换
        $baseHref = $base === '' ? '/templates/' . $theme . '/' : $base . '/templates/' . $theme . '/';
        $baseTag = '<base href="' . $baseHref . '">';
        // 只在剥离 HTML 注释后检测真实的 <base> 标签，避免注释里出现 "<base" 字样时误判为已注入。
        // 历史缺陷：post.html 的注释里写了 <base>，令 strpos 命中并跳过注入，详情页 CSS/JS 相对路径全部解析失败。
        $htmlWithoutComments = preg_replace('/<!--.*?-->/s', '', $html);
        if (!preg_match('/<base\b/i', $htmlWithoutComments)) {
            $html = preg_replace('/(<head[^>]*>)/i', "$1\n    " . $baseTag, $html, 1);
        }

        // 给前端暴露部署路径，JS 优先读取该变量，避免从 script src 推导失败
        $baseJs = $base === '' ? '/' : $base;
        // 伪静态开关：控制前端页面 URL 格式
        //   开启：/search、/u/admin（需 Web 服务器重写规则）
        //   关闭：/index.php/search、/index.php/u/admin（PATH_INFO 模式，开箱即用）
        $urlRewrite = ($siteSettings['url_rewrite'] ?? '0') === '1';
        // HUBLOG_PAGE_BASE：页面前缀（不含末尾斜杠，根目录为空字符串）
        //   伪静态开启：根目录=''，子目录='/sub'
        //   伪静态关闭：根目录='/index.php'，子目录='/sub/index.php'
        if ($urlRewrite) {
            $pageBase = $base === '' ? '' : $base;
        } else {
            $pageBase = $base === '' ? '/index.php' : $base . '/index.php';
        }

        // P1-6：把原先散落的 7 处 </head> 字符串注入收敛为一次占位符替换。
        // 骨架里没有 </head> 时（异常模板）不写占位符，apply() 会原样返回文档。
        // HeadInjector 实例由入口构造并独占传入，入口无法再触碰 add()/apply() 顺序。
        if (strpos($html, '</head>') !== false) {
            $html = str_replace('</head>', \Hublog\Core\HeadInjector::PLACEHOLDER, $html);
        }
        $headInjector->add(
            "<script>window.HUBLOG_BASE_URL='" . htmlspecialchars($baseJs, ENT_QUOTES, 'UTF-8') . "';"
            . "window.HUBLOG_URL_REWRITE=" . ($urlRewrite ? 'true' : 'false') . ";"
            . "window.HUBLOG_PAGE_BASE='" . htmlspecialchars($pageBase, ENT_QUOTES, 'UTF-8') . "';"
            . $this->buildUrlRuleScript($siteSettings) . "</script>"
        );
        // 主题局部模板（<!-- @include partials/xxx.html -->）服务端展开。
        // 主题原本靠前端 includes.js 拉取展开 —— 但那样爬虫看到的首屏 HTML 里没有顶栏 / 频道栏 /
        // 底栏，站内导航链接全部缺失（只剩正文里的链接）。这里在服务端先展开，
        // 前端再跑 expandIncludes() 时找不到 @include 注释，不会重复插入。
        // 只认 partials/ 目录下的 [A-Za-z0-9_-]+\.html，路径固定在当前主题目录内，无穿越风险。
        $htmlExpanded = preg_replace_callback(
            '/<!--\s*@include\s+partials\/([A-Za-z0-9_-]+\.html)\s*-->/',
            static function ($m) use ($themeDir) {
                $file = $themeDir . 'partials/' . $m[1];
                if (!is_file($file)) {
                    return '';
                }
                $content = @file_get_contents($file);
                return is_string($content) ? $content : '';
            },
            $html
        );
        // preg_replace 失败（正则异常等）时保留原 HTML，绝不能把已注入的内容弄丢
        if (is_string($htmlExpanded)) {
            $html = $htmlExpanded;
        }

        // 页面前缀占位符：主题骨架里可用 {{PAGE_BASE}}/link 写站内绝对路径，
        // 伪静态开启时为空串（/xxx），关闭时为 /index.php（/index.php/xxx），两种部署都可用。
        $html = str_replace('{{PAGE_BASE}}', htmlspecialchars($pageBase, ENT_QUOTES, 'UTF-8'), $html);

        // 注入页面标题与 SEO 信息
        // 【2026-12-07 新增】导航主题 TDK 分支必须在 postDetail 之前：
        // 导航页面不写 posts，落不到 postDetail/categoryDetail，原本全落 else 用全站默认标题。
        // 仅 $navMeta 非空（FrontRouter 按主题守卫生成）时命中，其他主题零影响。
        $navMeta = $route['navMeta'] ?? null;
        if ($navMeta && !$postDetail && !$categoryDetail) {
            [$navTitle, $navDesc, $navKeywords] = $this->navTdk($navMeta, $siteName, $siteDesc, $siteDescription, $siteKeywords);
            $html = str_replace('{{PAGE_TITLE}}', htmlspecialchars($navTitle, ENT_QUOTES, 'UTF-8'), $html);
            $html = str_replace('{{PAGE_DESCRIPTION}}', htmlspecialchars($navDesc, ENT_QUOTES, 'UTF-8'), $html);
            $html = str_replace('{{PAGE_KEYWORDS}}', htmlspecialchars($navKeywords, ENT_QUOTES, 'UTF-8'), $html);
            $html = str_replace('{{POST_ID}}', '', $html);
        } elseif ($postDetail) {
            $plainContent = self::plainText((string)$postDetail['content']);
            if (!empty($postDetail['title'])) {
                $pageTitle = $postDetail['title'] . ' - ' . $siteName;
            } else {
                $pageTitle = self::plainText((string)$postDetail['content'], 30) . ' - ' . $siteName;
            }
            $pageDescription = self::plainText((string)$postDetail['content'], 300);
            $html = str_replace('{{PAGE_TITLE}}', htmlspecialchars($pageTitle, ENT_QUOTES, 'UTF-8'), $html);
            $html = str_replace('{{PAGE_DESCRIPTION}}', htmlspecialchars($pageDescription, ENT_QUOTES, 'UTF-8'), $html);
            $html = str_replace('{{PAGE_KEYWORDS}}', htmlspecialchars($siteKeywords, ENT_QUOTES, 'UTF-8'), $html);
            $html = str_replace('{{POST_ID}}', (string)$postDetail['id'], $html);
        } elseif ($categoryDetail) {
            $pageTitle = $categoryDetail['name'] . ' - ' . $siteName;
            $pageDescription = $siteDescription;
            $html = str_replace('{{PAGE_TITLE}}', htmlspecialchars($pageTitle, ENT_QUOTES, 'UTF-8'), $html);
            $html = str_replace('{{PAGE_DESCRIPTION}}', htmlspecialchars($pageDescription, ENT_QUOTES, 'UTF-8'), $html);
            $html = str_replace('{{PAGE_KEYWORDS}}', htmlspecialchars($siteKeywords, ENT_QUOTES, 'UTF-8'), $html);
            $html = str_replace('{{POST_ID}}', '', $html);
        } else {
            $indexTitle = $siteName . ' - ' . $siteDesc;
            $html = str_replace('{{PAGE_TITLE}}', htmlspecialchars($indexTitle, ENT_QUOTES, 'UTF-8'), $html);
            $html = str_replace('{{PAGE_DESCRIPTION}}', htmlspecialchars($siteDescription, ENT_QUOTES, 'UTF-8'), $html);
            $html = str_replace('{{PAGE_KEYWORDS}}', htmlspecialchars($siteKeywords, ENT_QUOTES, 'UTF-8'), $html);
            $html = str_replace('{{POST_ID}}', '', $html);
        }

        // V36 新增：注入 Open Graph 和 Twitter Card 元标签（社交分享优化）
        // canonical / og:url 必须是绝对地址：相对地址会被搜索引擎忽略，分享出去的链接也无法定位。
        // 【2026-12-07 修订】统一走 canonicalUrl() → PathResolver::pageUrl()，与 sitemap loc 同源。
        $siteOrigin = \Hublog\Core\PathResolver::origin($siteSettings);
        [$canonicalPath, , $currentUrlRaw] = $this->canonicalUrl(
            $path,
            $base,
            $siteSettings,
            $route['canonicalPath'] ?? null
        );
        $currentUrl = htmlspecialchars($currentUrlRaw, ENT_QUOTES, 'UTF-8');
        // 分享封面：文章页取首图，其余页面用站点 logo
        $postImages = [];
        $postImagesAbs = [];
        if ($postDetail && !empty($postDetail['images'])) {
            $decodedImages = json_decode((string)$postDetail['images'], true);
            if (is_array($decodedImages)) {
                foreach ($decodedImages as $im) {
                    $imgUrl = is_string($im) ? $im : (is_array($im) ? ($im['url'] ?? $im['src'] ?? '') : '');
                    $imgUrl = trim((string)$imgUrl);
                    if ($imgUrl === '') {
                        continue;
                    }
                    $postImages[] = $imgUrl;
                    $postImagesAbs[] = preg_match('#^https?://#i', $imgUrl)
                        ? $imgUrl
                        : $siteOrigin . '/' . ltrim($imgUrl, '/');
                }
            }
        }
        $ogImage = $siteSettings['site_logo'] ?? '';
        if ($postImagesAbs) {
            $ogImage = $postImagesAbs[0];
        } elseif ($ogImage !== '' && !preg_match('#^https?://#i', $ogImage) && str_starts_with($ogImage, '/')) {
            $ogImage = $siteOrigin . $ogImage;
        }
        // 未配置站点 logo 时用主题预览图兜底，保证社交分享始终有缩略图
        if ($ogImage === '') {
            $ogImage = ($base === '' ? '' : rtrim($base, '/')) . '/templates/' . $theme . '/preview.png';
        }
        $ogImage = htmlspecialchars((string)$ogImage, ENT_QUOTES, 'UTF-8');
        $ogTitle = isset($pageTitle) ? $pageTitle : ($indexTitle ?? $siteName);
        $ogDesc = isset($pageDescription) ? $pageDescription : ($siteDescription ?? '');
        $ogTags = "<meta property=\"og:site_name\" content=\"" . htmlspecialchars($siteName, ENT_QUOTES, 'UTF-8') . "\">"
            . "<meta property=\"og:title\" content=\"" . htmlspecialchars($ogTitle, ENT_QUOTES, 'UTF-8') . "\">"
            . "<meta property=\"og:description\" content=\"" . htmlspecialchars($ogDesc, ENT_QUOTES, 'UTF-8') . "\">"
            . "<meta property=\"og:url\" content=\"{$currentUrl}\">"
            . "<meta property=\"og:type\" content=\"" . ($postDetail ? 'article' : 'website') . "\">"
            . "<meta name=\"twitter:card\" content=\"summary_large_image\">"
            . "<meta name=\"twitter:title\" content=\"" . htmlspecialchars($ogTitle, ENT_QUOTES, 'UTF-8') . "\">"
            . "<meta name=\"twitter:description\" content=\"" . htmlspecialchars($ogDesc, ENT_QUOTES, 'UTF-8') . "\">";
        if ($ogImage) {
            $ogTags .= "<meta property=\"og:image\" content=\"" . htmlspecialchars($ogImage, ENT_QUOTES, 'UTF-8') . "\"><meta name=\"twitter:image\" content=\"" . htmlspecialchars($ogImage, ENT_QUOTES, 'UTF-8') . "\">";
        }
        $headInjector->add($ogTags);

        // V36 新增：注入 JSON-LD 结构化数据（SEO 优化）
        // 实体 @id 锚点：schema.org 靠 @id 把分散在文章页/列表页的同一实体关联起来。
        // 用站点配置地址（无配置则请求 origin）+ 固定锚点，禁止用当前页 URL 当实体 ID
        // （那样每篇文章都会生成一个新 Organization，等于没做实体消歧）。
        $entityBase = rtrim($siteOrigin . rtrim($base, '/'), '/');
        $orgId = $entityBase . '/#organization';
        $websiteId = $entityBase . '/#website';
        $siteUrlConfigured = trim((string)($siteSettings['site_url'] ?? ''));
        $org = ['@type' => 'Organization', '@id' => $orgId, 'name' => $siteName, 'url' => $entityBase];
        if ($siteUrlConfigured !== '' && preg_match('#^https?://#i', $siteUrlConfigured)) {
            $org['sameAs'] = $siteUrlConfigured;
        }
        $logoUrl = trim((string)($siteSettings['site_logo'] ?? ''));
        if ($logoUrl !== '') {
            if (!preg_match('#^https?://#i', $logoUrl) && str_starts_with($logoUrl, '/')) {
                $logoUrl = $siteOrigin . $logoUrl;
            }
            $org['logo'] = ['@type' => 'ImageObject', '@id' => $orgId . '#logo', 'url' => $logoUrl];
        }

        // 文章页必须用真实发布时间与作者：datePublished 若取服务器当前时间，会让全站文章
        // 时间雷同、都被判定为「刚发布」，是结构化数据的典型错误。
        if ($postDetail) {
            $authorName = trim((string)($postDetail['nickname'] ?? '')) ?: trim((string)($postDetail['username'] ?? ''));
            if ($authorName === '') {
                $authorName = $siteName;
            }
            // 作者主页 URL 与 FrontRouter / sitemap 同源：统一走 UrlRule 模板 + pageUrl，
            // 用户主页模板开启自定义后实体 @id 仍指向真实可访问地址。
            // 无 username（作者已注销等）时退化为站点组织，不编造 URL。
            $authorUsername = trim((string)($postDetail['username'] ?? ''));
            $authorUrl = $authorUsername !== '' && preg_match('/^[a-zA-Z0-9_-]+$/', $authorUsername)
                ? \Hublog\Core\PathResolver::pageUrl(
                    \Hublog\Core\UrlRule::render('user', ['username' => $authorUsername], $siteSettings),
                    $siteSettings,
                    [],
                    $base
                )
                : '';
            $author = $authorUrl !== ''
                ? ['@type' => 'Person', '@id' => $authorUrl . '#person', 'name' => $authorName, 'url' => $authorUrl]
                : $org;
            $publishedAt = !empty($postDetail['created_at']) ? strtotime((string)$postDetail['created_at']) : time();
            $modifiedAt = !empty($postDetail['updated_at']) ? strtotime((string)$postDetail['updated_at']) : $publishedAt;
            $jsonLd = [
                '@context' => 'https://schema.org',
                '@type' => 'BlogPosting',
                'mainEntityOfPage' => ['@type' => 'WebPage', '@id' => $currentUrlRaw],
                'headline' => $postDetail['title'] ?? mb_substr(strip_tags($postDetail['content']), 0, 60),
                'description' => mb_substr(strip_tags($postDetail['content']), 0, 300),
                'url' => $currentUrlRaw,
                'datePublished' => date('c', $publishedAt),
                'dateModified' => date('c', $modifiedAt),
                'author' => $author,
                'publisher' => ['@id' => $orgId],
            ];
            if ($postImagesAbs) {
                $jsonLd['image'] = $postImagesAbs;
            }
            $articleBody = self::plainText((string)$postDetail['content'], 3000);
            if ($articleBody !== '') {
                $jsonLd['articleBody'] = $articleBody;
            }
            // logo 已随上方 $org 定义（带 @id），publisher 用 @id 引用即可，避免重复实体。

            // 一期：付费墙合规结构化标记。首屏正文已由 FrontRouter 按 preview_ratio 服务端裁剪，
            // 这里声明 isAccessibleForFree + hasPart（扁平、不嵌套），让 Google 识别为合法付费墙而非 cloaking。
            // paywallHtml 非空即锁定（FrontRouter 在付费且未解锁时生成），无需重复查库。
            if (!empty($route['paywallHtml'])) {
                $jsonLd['isAccessibleForFree'] = false;
                $jsonLd['hasPart'] = [[
                    '@type' => 'WebPageElement',
                    'isAccessibleForFree' => false,
                    'cssSelector' => '.paywall-card',
                ]];
            }
        } else {
            $jsonLd = [
                '@context' => 'https://schema.org',
                '@type' => 'WebSite',
                '@id' => $websiteId,
                'name' => $siteName,
                'description' => $siteDesc,
                'url' => $currentUrlRaw,
                'publisher' => ['@id' => $orgId],
            ];
            // 【2026-12-07 P0-4】导航系主题首页加 SearchAction：让 Google 识别站内搜索框。
            // navqa 与 daohangzhuti 的首页搜索框同为 /sites?q=，二者共用同一 target 规则。
            // 仅首页（canonicalPath === '/'）加，避免每个详情页重复声明同一 Website 实体。
            if (in_array($theme, self::NAV_THEMES, true) && $canonicalPath === '/') {
                // schema.org 规范要求占位符原样出现，不经 urlencode，故按 pageUrl 的前缀规则手拼
                $searchRewrite = ($siteSettings['url_rewrite'] ?? '0') === '1';
                $searchPrefix = $searchRewrite ? '' : '/index.php';
                $searchActionTarget = $siteOrigin . rtrim($base, '/') . $searchPrefix . '/sites?q={search_term_string}';
                $jsonLd['potentialAction'] = [
                    '@type' => 'SearchAction',
                    'target' => $searchActionTarget,
                    'query-input' => 'required name=search_term_string',
                ];
            }
        }
        $ldFlags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG;
        // 先定义实体本体，再让 WebSite/BlogPosting 用 @id 引用：
        // 每页都带同一份 Organization，跨页才能消歧为同一个发布方。
        $headInjector->add('<script type="application/ld+json">' . json_encode($org, $ldFlags) . '</script>');
        $headInjector->add('<script type="application/ld+json">' . json_encode($jsonLd, $ldFlags) . '</script>');

        // 一期：Applebot 需在页面级 WebPage 上读到 isAccessibleForFree（它不完全消费 Article.hasPart）。
        // 独立节点，不嵌套进上面的 BlogPosting，避免与 Google 的 Article 标记互相干扰。
        if (!empty($route['paywallHtml'])) {
            $webPageLd = [
                '@context' => 'https://schema.org',
                '@type' => 'WebPage',
                'url' => $currentUrlRaw,
                'isAccessibleForFree' => false,
                'hasPart' => [[
                    '@type' => 'WebPageElement',
                    'isAccessibleForFree' => false,
                    'cssSelector' => '.paywall-card',
                ]],
            ];
            $headInjector->add('<script type="application/ld+json">' . json_encode($webPageLd, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . '</script>');
        }

        // V36 新增：canonical 标签
        $headInjector->add('<link rel="canonical" href="' . $currentUrl . '">');

        // 未知路径（软 404）输出 noindex：状态码与回退首页行为不变，
        // 但不让无限 URL 空间进入索引。canonical 仍指向自身，避免与首页争权重。
        // 搜索结果页（带关键词）同样 noindex：任意关键词组合都能生成一个页面，
        // 收录只会制造重复内容并稀释权重。
        // 【2026-12-07 修订】导航系主题的 /sites?q=与 /apps?q= 也是搜索结果页，同样 noindex；
        // navqa 与 daohangzhuti 共用搜索入口，二者都需防任意关键词组合制造重复内容。
        // 仅导航系主题生效（$theme 守卫），其他主题的扩展页不受影响。canonical 已按白名单
        // 丢掉 q，指向干净路径，不会因 noindex 页与筛选页争权重。
        $hasQuery = trim((string)($_GET['q'] ?? '')) !== '';
        $isSearchResult = $canonicalPath === '/search' && $hasQuery;
        $isNavSearch = in_array($theme, self::NAV_THEMES, true)
            && in_array($canonicalPath, ['/sites', '/apps'], true)
            && $hasQuery;
        if (!empty($isUnknownPath) || $isSearchResult || $isNavSearch) {
            $headInjector->add('<meta name="robots" content="noindex,follow">');
        }

        // 文章数据注入：供主题层做 SSR 首屏使用。这里只提供数据，不触碰任何主题 DOM，
        // 主题不消费 window.__HUBLOG_POST__ 时行为与此前完全一致。
        if ($postDetail) {
            $postJson = json_encode([
                'id' => (int)$postDetail['id'],
                'title' => $postDetail['title'],
                'content' => $postDetail['content'],
                'created_at' => $postDetail['created_at'],
                'updated_at' => $postDetail['updated_at'],
                'author' => [
                    'id' => (int)$postDetail['user_id'],
                    'nickname' => $postDetail['nickname'],
                    'username' => $postDetail['username'],
                    'avatar' => $postDetail['avatar'],
                ],
                'images' => $postImagesAbs,
                'canonical' => $currentUrlRaw,
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            // 正文可能含 </script>，必须转义，否则会提前闭合脚本块
            $postJson = str_replace('</', '<\/', $postJson);
            $headInjector->add('<script>window.__HUBLOG_POST__=' . $postJson . ';</script>');
        }

        // 搜索页变量
        $searchQuery = $searchQuery ?? '';
        $html = str_replace('{{SEARCH_QUERY}}', htmlspecialchars($searchQuery, ENT_QUOTES, 'UTF-8'), $html);
        $html = str_replace('{{SITE_NAME}}', htmlspecialchars($siteName, ENT_QUOTES, 'UTF-8'), $html);

        // 文章页：把标题/作者/时间/正文纯文本/首图注入通用占位符。
        // 主题自行决定是否消费（zixunfeed 用它做服务端首屏，让不执行 JS 的爬虫也能读到正文）；
        // 未使用这些占位符的主题行为不变。
        if ($postDetail) {
            $postTitleText = trim((string)($postDetail['title'] ?? ''));
            if ($postTitleText === '') {
                $postTitleText = self::plainText((string)$postDetail['content'], 40);
            }
            $postAuthorText = trim((string)($postDetail['nickname'] ?? '')) ?: trim((string)($postDetail['username'] ?? ''));
            $postTimeText = !empty($postDetail['created_at'])
                ? date('Y-m-d H:i', strtotime((string)$postDetail['created_at']))
                : '';
            $postContentHtml = self::paragraphs((string)$postDetail['content'], 20);
            $postImageText = $postImagesAbs[0] ?? '';
            $postCoverHtml = '';
            if ($postImageText !== '') {
                $postCoverHtml = '<figure class="cover"><img src="' . htmlspecialchars($postImageText, ENT_QUOTES, 'UTF-8')
                    . '" alt="' . htmlspecialchars($postTitleText, ENT_QUOTES, 'UTF-8') . '"></figure>';
            }

            $html = str_replace('{{POST_TITLE}}', htmlspecialchars($postTitleText, ENT_QUOTES, 'UTF-8'), $html);
            $html = str_replace('{{POST_AUTHOR}}', htmlspecialchars($postAuthorText, ENT_QUOTES, 'UTF-8'), $html);
            $html = str_replace('{{POST_TIME}}', htmlspecialchars($postTimeText, ENT_QUOTES, 'UTF-8'), $html);
            $html = str_replace('{{POST_CONTENT_TEXT}}', $postContentHtml, $html);
            $html = str_replace('{{POST_IMAGE}}', htmlspecialchars($postImageText, ENT_QUOTES, 'UTF-8'), $html);
            $html = str_replace('{{POST_COVER}}', $postCoverHtml, $html);

            // 面包屑标记已改由 BreadcrumbSchema 在最终 HTML 上现场解析可见面包屑生成。
            // 原硬编码「首页→正文」两级与多数主题页面不符（多数 post.html 根本没有可见面包屑），
            // 属于搜索引擎会忽略的假标记，故不再在此注入。
        }

        // 所有片段累积完成后一次性落盘：implode("\n", ...) + "\n</head>" 与原 7 次注入的字节序完全一致。
        $html = $headInjector->apply($html);

        // 注入页脚信息（版权、执行时间、备案号）
        $friendLinks = [];
        try {
            $friendLinks = \Hublog\Core\Cache::remember('friend_links_public', function () {
                return \Hublog\Core\Database::fetchAll(
                    "SELECT id, name, url, description FROM friend_links WHERE status = 1 ORDER BY sort_order ASC, id ASC LIMIT 50"
                );
            }, 3600);
        } catch (\Throwable $e) {
            $friendLinks = [];
        }
        $footerData = [
            'site_name' => $siteName,
            'site_icp' => $siteIcp,
            // 公安联网备案号（176号令第七条第（一）项）：与 ICP 分列展示
            'site_police_beian' => (string)($siteSettings['site_police_beian'] ?? ''),
            'execution_time' => $executionTime,
            'year' => date('Y'),
            'friend_links' => $friendLinks
        ];
        $html = str_replace('</body>', "<script>window.HUBLOG_FOOTER_DATA=" . json_encode($footerData, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . ";</script>\n</body>", $html);

        // 友情链接服务端直出：不依赖前端等待 /auth/me 后再调 renderFooter()，
        // 首屏即显示；JS 的 renderFooter() 会用同样内容重设 innerHTML，不会重复。
        if (!empty($friendLinks)) {
            $friendLinksHtml = '<span class="footer-label">友情链接：</span>' . implode('<span class="footer-dot"></span>', array_map(
                static function ($link) {
                    $name = htmlspecialchars((string)($link['name'] ?? ''), ENT_QUOTES, 'UTF-8');
                    $url = htmlspecialchars((string)($link['url'] ?? ''), ENT_QUOTES, 'UTF-8');
                    $title = htmlspecialchars((string)($link['description'] ?? ''), ENT_QUOTES, 'UTF-8');
                    return '<a href="' . $url . '" target="_blank" rel="noopener" title="' . $title . '">' . $name . '</a>';
                },
                $friendLinks
            ));
            $html = str_replace(
                '<div class="footer-friend-links" id="footer-friend-links"></div>',
                '<div class="footer-friend-links" id="footer-friend-links">' . $friendLinksHtml . '</div>',
                $html
            );
        }

        // 注入统计代码（放在 </body> 前）
        if ($statsCode) {
            $html = str_replace('</body>', $statsCode . "\n</body>", $html);
        }

        // 给 app.js 追加文件修改时间戳，避免前端代码更新后浏览器缓存旧版本
        // 版本号取 app.js 及所有模块文件的最新修改时间，确保任意模块更新都能刷新缓存
        $appJsPath = $themeDir . 'assets/js/app.js';
        $modulesDir = $themeDir . 'assets/js/modules';
        $appJsVersion = file_exists($appJsPath) ? filemtime($appJsPath) : time();
        if (is_dir($modulesDir)) {
            foreach (glob($modulesDir . '/*.js') as $moduleFile) {
                $mtime = filemtime($moduleFile);
                if ($mtime > $appJsVersion) {
                    $appJsVersion = $mtime;
                }
            }
        }
        // 使用正则替换，兼容模板中已有版本号的情况（如 ?v=20260802.7）
        // str_replace 只能匹配 'assets/js/app.js"'，无法匹配 'assets/js/app.js?v=xxx"'
        $html = preg_replace('#(assets/js/app\.js)(\?v=[^"]*)?"#', 'assets/js/app.js?v=' . $appJsVersion . '"', $html);

        // 同样给 style.css 追加时间戳，避免 CSS 更新后浏览器缓存旧样式
        $cssPath = $themeDir . 'assets/css/style.css';
        $cssVersion = file_exists($cssPath) ? filemtime($cssPath) : time();
        $html = preg_replace('#(assets/css/style\.css)(\?v=[^"]*)?"#', 'assets/css/style.css?v=' . $cssVersion . '"', $html);

        // 主题外观选项：影响首屏渲染的变量类选项（配色/栏宽）直接写进 <head>，
        // 同时把完整选项对象挂到 window.__THEME_OPTIONS__，供主题自己的 JS 首屏即可应用
        // （配色/暗黑/显隐/品牌名），消除「先默认再跳变」的闪变，且无需等异步 /site/config。
        // theme_opts_{theme} 本就是 settings 表一行，$siteSettings 里已带上，零额外查库。
        $themeSchema = \Hublog\Core\Theme::optionsSchema($theme);
        if (!empty($themeSchema)) {
            $themeOptsRaw = isset($siteSettings['theme_opts_' . $theme])
                ? json_decode((string)$siteSettings['theme_opts_' . $theme], true)
                : null;
            $themeOpts = \Hublog\Core\Theme::mergeOptions($themeSchema, is_array($themeOptsRaw) ? $themeOptsRaw : []);

            // 通用首屏内联：映射关系由各主题 settings.json 的每个字段自描述（cssVar/cssUnit/cssRule），
            // 这里只按 schema 遍历，新增主题只要在自己的 settings.json 声明即可，无需改动本文件。
            // 所有写入值都按字段类型做白名单校验，规则模板里的 %s 只接受净化后的值。
            $inlineVars = '';
            $inlineRules = '';
            foreach ($themeSchema as $f) {
                $optKey = $f['key'];
                $val = $themeOpts[$optKey] ?? null;
                $cssVar = $f['cssVar'] ?? '';
                $cssRule = $f['cssRule'] ?? '';
                $cssUnit = $f['cssUnit'] ?? '';

                // 1) :root 变量：color 走 hex 白名单；数字走整数白名单（可带 px 单位）
                if ($cssVar !== '' && preg_match('/^--[a-zA-Z0-9-]+$/', $cssVar) && $val !== null) {
                    if ($f['type'] === 'color' && is_string($val) && preg_match('/^#[0-9a-fA-F]{3,6}$/', $val)) {
                        $inlineVars .= $cssVar . ':' . $val . ';';
                    } elseif ($f['type'] !== 'color' && preg_match('/^[0-9]+$/', (string)$val)) {
                        $inlineVars .= $cssVar . ':' . (int)$val . ($cssUnit === 'px' ? 'px' : '') . ';';
                    }
                }

                // 2) 整段 CSS 规则模板：image 走 URL 白名单后替换 %s（渐变/背景图等复合规则）
                if ($cssRule !== '' && $f['type'] === 'image' && is_string($val)) {
                    $url = trim($val);
                    if ($url !== '' && preg_match('#^(https?://|/)[^\s"\'<>]+$#i', $url) && mb_strlen($url) <= 500) {
                        $inlineRules .= str_replace('%s', $url, $cssRule);
                    }
                }
            }
            $styleExtra = ($inlineVars !== '' ? ':root{' . $inlineVars . '}' : '') . $inlineRules;
            // 转义 </script> 防止选项文本（经 Security::purify 已脱敏）意外闭合脚本
            $optsJson = str_replace('<', '\u003c', json_encode($themeOpts, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            $headInject = ($styleExtra !== '' ? '<style>' . $styleExtra . '</style>' : '')
                . '<script>window.__THEME_OPTIONS__=' . $optsJson . ';</script>';
            $html = str_ireplace('<head>', '<head>' . $headInject, $html);

            // 通用文本占位符 {{THEME_OPT_<KEY>}}：让主题把后台可改的文案/数字/开关
            // 直接写进模板首屏，管理员改设置后服务端直出即生效，无需改模板代码。
            // 必须在 SSR 渲染前完成（index.php 中 inject() 先于 SsrRenderer::render()），
            // 且只识别 THEME_OPT_ 一类，绝不碰 {{SSR_*}} / {{POST_*}}。
            $optIndex = [];
            foreach ($themeSchema as $f) {
                $optIndex[strtoupper($f['key'])] = $f;
            }
            $html = preg_replace_callback('/\{\{THEME_OPT_([A-Z0-9_]+)\}\}/',
                static function (array $m) use ($optIndex, $themeOpts): string {
                    $token = $m[1];
                    // _ATTR 后缀专供 switch：输出 HTML 属性片段（如 ' hidden'），
                    // 用于 <section{{THEME_OPT_SHOW_QA_ATTR}}> 这类服务端显隐，不靠 JS。
                    $isAttr = str_ends_with($token, '_ATTR');
                    $key = $isAttr ? substr($token, 0, -5) : $token;
                    $field = $optIndex[$key] ?? null;
                    if ($field === null) {
                        return ''; // 未在 settings.json 声明的 key 一律清空，绝不裸露占位符
                    }
                    $val = $themeOpts[$field['key']] ?? $field['default'];
                    if ($field['type'] === 'switch') {
                        return ($isAttr && !$val) ? ' hidden' : '';
                    }
                    if ($field['type'] === 'color') {
                        $s = (string)$val;
                        return preg_match('/^#[0-9a-fA-F]{3,6}$/', $s) ? $s : (string)$field['default'];
                    }
                    if ($field['type'] === 'number') {
                        return (string)(int)$val;
                    }
                    if ($field['type'] === 'image') {
                        $s = trim((string)$val);
                        if ($s !== '' && preg_match('#^(https?://|/)[^\s"\'<>]+$#i', $s) && mb_strlen($s) <= 500) {
                            return htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
                        }
                        return '';
                    }
                    if ($field['type'] === 'select') {
                        $allowed = array_column($field['options'], 'value');
                        $s = (string)$val;
                        return in_array($s, $allowed, true)
                            ? htmlspecialchars($s, ENT_QUOTES, 'UTF-8')
                            : (string)$field['default'];
                    }
                    // text / textarea：存库时 normalizeOptionValue 已 purify 一次（& → &amp; 等实体），
                    // 这里若直接 htmlspecialchars 会把 &amp; 再转成 &amp;amp;，浏览器显示成字面 "&amp;"。
                    // 先 purify 兜底（防御绕过后台直接写库的脏值），再 html_entity_decode 还原为原始字符，
                    // 最后统一 htmlspecialchars —— 实体只被编码一次，文本节点/属性值都安全。
                    $s = Security::purify((string)$val);
                    $limit = $field['type'] === 'textarea' ? 2000 : 200;
                    $s = mb_substr($s, 0, $limit);
                    $s = html_entity_decode($s, ENT_QUOTES | ENT_HTML5, 'UTF-8');
                    return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
                }, $html) ?? $html;
        }

        return [
            'html' => $html,
            'derived' => [
                'pageBase' => $pageBase,
                'themeOpts' => $themeOpts,
            ],
        ];
    }
}
