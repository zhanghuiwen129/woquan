<?php
/**
 * woquan 站点地图与爬虫策略
 *
 * 统一生成 sitemap.xml 与 robots.txt，供前台入口（根路径 /sitemap.xml、/robots.txt）
 * 与后台工具接口共用，避免两处实现产生不一致的 loc 格式。
 *
 * 关键约束：sitemap 的 <loc> 必须是绝对 URL（https://host/path），
 * 相对路径会被搜索引擎直接忽略，因此统一用 PathResolver::origin() 拼绝对地址。
 */

namespace Hublog\Core;

class Sitemap
{
    /** 单类目最大条数，避免单文件过大触发搜索引擎截断 */
    private const MAX_POSTS = 1000;
    private const MAX_USERS = 500;
    private const MAX_TOPICS = 500;

    /**
     * 站点地图 URL 列表
     *
     * @param array  $settings 站点设置（取 site_url）
     * @param string $base     子目录部署路径（根部署传空串）
     * @return array<int,array{loc:string,lastmod?:string,changefreq:string,priority:string}>
     */
    public static function urls(array $settings = [], string $base = ''): array
    {
        $origin = PathResolver::origin($settings);
        if ($origin === '') {
            return [];
        }
        $root = $origin . rtrim($base, '/');
        $urls = [];

        // 首页
        $urls[] = ['loc' => $root . '/', 'changefreq' => 'always', 'priority' => '1.0'];

        // 文章详情页：复用可见性唯一权威的游客口径，只收录 public 帖，
        // 防止 private/circle/friend 帖的存在性与 /p/{id} 被 sitemap 枚举。
        try {
            [$visWhere, $visParams] = VisibilityPolicy::where(0);
            $posts = Database::fetchAll(
                "SELECT p.id, p.created_at, p.updated_at FROM posts p
                 WHERE p.status = 1 AND {$visWhere}
                 ORDER BY p.created_at DESC LIMIT " . self::MAX_POSTS,
                $visParams
            );
            foreach ($posts as $post) {
                $lastmod = !empty($post['updated_at']) ? $post['updated_at'] : $post['created_at'];
                $urls[] = [
                    // 网址自定义：动态详情 loc 与 canonical / og:url 同源——
                    // UrlRule::postPath() 只产干净路径，/index.php 前缀由 pageUrl() 统一决定
                    'loc' => PathResolver::pageUrl(
                        UrlRule::postPath((int)$post['id'], $settings),
                        $settings,
                        [],
                        $base
                    ),
                    'lastmod' => date('Y-m-d', strtotime((string)$lastmod)),
                    'changefreq' => 'daily',
                    'priority' => '0.8',
                ];
            }
        } catch (\Throwable $e) {
            error_log('[Hublog Sitemap] posts 查询失败: ' . $e->getMessage()); // @allow-error-log
        }

        // 用户主页：只收录公开主页且允许被搜索的用户
        try {
            $users = Database::fetchAll(
                "SELECT username FROM users
                 WHERE status = 1 AND privacy_home = 'public' AND allow_search = 1
                 LIMIT " . self::MAX_USERS
            );
            foreach ($users as $user) {
                // 网址自定义：用户主页 loc 与 canonical 同源，模板由 UrlRule 权威渲染
                $urls[] = [
                    'loc' => PathResolver::pageUrl(
                        UrlRule::render('user', ['username' => (string)$user['username']], $settings),
                        $settings,
                        [],
                        $base
                    ),
                    'changefreq' => 'weekly',
                    'priority' => '0.6',
                ];
            }
        } catch (\Throwable $e) {
            error_log('[Hublog Sitemap] users 查询失败: ' . $e->getMessage()); // @allow-error-log
        }

        // 分类页
        try {
            $categories = Database::fetchAll("SELECT id FROM categories WHERE status = 1");
            foreach ($categories as $cat) {
                // 网址自定义：分类聚合 loc 与 canonical 同源，模板由 UrlRule 权威渲染
                $urls[] = [
                    'loc' => PathResolver::pageUrl(
                        UrlRule::render('category', ['id' => (int)$cat['id']], $settings),
                        $settings,
                        [],
                        $base
                    ),
                    'changefreq' => 'weekly',
                    'priority' => '0.5',
                ];
            }
        } catch (\Throwable $e) {
            error_log('[Hublog Sitemap] categories 查询失败: ' . $e->getMessage()); // @allow-error-log
        }

        // 话题聚合页 /topic/{name}
        // 前台没有独立标签页：后台话题与 post_tags 标签共用这一个聚合页（/topics 接口
        // 在后台没维护话题时也回退到 post_tags），所以两处入口都要收录。
        // 链接编码与主题的 encodeURIComponent 对齐，用 rawurlencode（空格转 %20，不用 +）。
        $seenTopics = [];
        $addTopic = static function (string $name, string $lastmod = '') use (&$urls, &$seenTopics, $root): void {
            $name = trim($name);
            if ($name === '') return;
            $key = strtolower($name);
            if (isset($seenTopics[$key])) return;
            $seenTopics[$key] = true;
            $item = [
                'loc' => $root . '/topic/' . rawurlencode($name),
                'changefreq' => 'weekly',
                'priority' => '0.5',
            ];
            if ($lastmod !== '') {
                $item['lastmod'] = date('Y-m-d', strtotime($lastmod) ?: time());
            }
            $urls[] = $item;
        };

        try {
            $topics = Database::fetchAll(
                "SELECT name, updated_at FROM topics
                 WHERE status = 1 ORDER BY post_count DESC, id ASC LIMIT " . self::MAX_TOPICS
            );
            foreach ($topics as $topic) {
                $addTopic((string)$topic['name'], (string)($topic['updated_at'] ?? ''));
            }
        } catch (\Throwable $e) {
            Logger::warning('[Hublog Sitemap] topics 查询失败', ['err' => $e->getMessage()]);
        }

        // ===== 导航主题站点（2026-12-07 新增）=====
        // 与 canonical 共用 PathResolver::pageUrl()：url_rewrite=0 时 loc 带 /index.php，
        // 与 SeoInjector 输出字节一致，杜绝"canonical 与 sitemap 打架"。
        // 独立 try/catch：老测试库的 SQLite 内存库没有 plugin_nav_* 表，查询失败只跳过本段，
        // 绝不让整个 sitemap.xml 500，也不影响上面的 posts/users/categories/topics。
        // 无付费例外：全部 status=1 站点同一标准纳入（决策1：导航主题游客免费查看）。
        try {
            $navSites = Database::fetchAll(
                "SELECT id, name, description, best_for, not_for, price, updated_at, created_at
                 FROM plugin_nav_sites WHERE status = 1 ORDER BY id ASC"
            );
            foreach ($navSites as $site) {
                // 质量闸门：描述 >= 60 字，且 best_for / not_for / price 至少一个非空。
                // 不满足者不进 sitemap——避免薄页稀释全站质量，运营补齐后再自动纳入。
                $desc = trim((string)($site['description'] ?? ''));
                $hasExtra = trim((string)($site['best_for'] ?? '')) !== ''
                    || trim((string)($site['not_for'] ?? '')) !== ''
                    || trim((string)($site['price'] ?? '')) !== '';
                if (mb_strlen($desc) < 60 || !$hasExtra) {
                    continue;
                }
                $lastmod = !empty($site['updated_at']) ? $site['updated_at'] : $site['created_at'];
                // 网址自定义：与 canonical / 301 目标同源——用 UrlRule::render('site') 产出
                // 当前规范路径（NEUTRAL 为 /site/{id}，ACTIVE 为用户自定义模板），
                // 绝不再用 pageUrl('/site', ['id'=>...]) 产出会被 301 的 /site?id=N 旧链接。
                $item = [
                    'loc' => PathResolver::pageUrl(
                        UrlRule::render('site', ['id' => (int)$site['id']], $settings),
                        $settings,
                        [],
                        $base
                    ),
                    'changefreq' => 'weekly',
                    'priority' => '0.7',
                ];
                if (!empty($lastmod)) {
                    $item['lastmod'] = date('Y-m-d', strtotime((string)$lastmod) ?: time());
                }
                $urls[] = $item;
            }
        } catch (\Throwable $e) {
            Logger::warning('[Hublog Sitemap] 导航站点查询跳过（表不存在或无插件）', ['err' => $e->getMessage()]);
        }

        // 导航分类页 /sites?category_id=N（11 个）与列表总入口 /sites。
        try {
            $navCats = Database::fetchAll(
                'SELECT id FROM plugin_nav_categories WHERE status = 1 ORDER BY sort_order ASC, id ASC'
            );
            $urls[] = [
                'loc' => PathResolver::pageUrl('/sites', $settings, [], $base),
                'changefreq' => 'daily',
                'priority' => '0.8',
            ];
            foreach ($navCats as $cat) {
                $urls[] = [
                    'loc' => PathResolver::pageUrl('/sites', $settings, ['category_id' => (int)$cat['id']], $base),
                    'changefreq' => 'weekly',
                    'priority' => '0.6',
                ];
            }
        } catch (\Throwable $e) {
            Logger::warning('[Hublog Sitemap] 导航分类查询跳过（表不存在或无插件）', ['err' => $e->getMessage()]);
        }

        if (count($seenTopics) < self::MAX_TOPICS) {
            try {
                // 至少 2 篇才收录，避免把只有一篇的薄页面塞进 sitemap。
                // 与详情页同一游客可见性口径：这里独立取一次片段（前面的 try 可能未定义
                // $visWhere），让 HAVING 只累计 public 帖，防止两篇 private/circle/friend
                // 帖共用标签时 /topic/{tag} 被枚举进 sitemap。
                [$tagVisWhere, $tagVisParams] = VisibilityPolicy::where(0);
                $tags = Database::fetchAll(
                    "SELECT pt.tag AS name, COUNT(*) AS post_count, MAX(p.updated_at) AS updated_at
                     FROM post_tags pt
                     INNER JOIN posts p ON p.id = pt.post_id AND p.status = 1 AND {$tagVisWhere}
                     GROUP BY pt.tag
                     HAVING COUNT(*) >= 2
                     ORDER BY post_count DESC, pt.tag ASC LIMIT " . (self::MAX_TOPICS - count($seenTopics)),
                    $tagVisParams
                );
                foreach ($tags as $tag) {
                    $addTopic((string)$tag['name'], (string)($tag['updated_at'] ?? ''));
                }
            } catch (\Throwable $e) {
                Logger::warning('[Hublog Sitemap] post_tags 查询失败', ['err' => $e->getMessage()]);
            }
        }

        return $urls;
    }

    /**
     * 生成 sitemap.xml 文本
     */
    public static function xml(array $settings = [], string $base = ''): string
    {
        $xml = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n";
        $xml .= "<urlset xmlns=\"http://www.sitemaps.org/schemas/sitemap/0.9\">\n";
        $urls = self::urls($settings, $base);

        // 通用扩展点：主题/插件可通过 sitemap_urls 追加或改写 URL（多语言版本、
        // 自定义聚合页等）。无注册时原样返回，历史行为不变。
        $urls = Hook::applyFilter('sitemap_urls', $urls, $settings, $base);
        if (!is_array($urls)) {
            $urls = self::urls($settings, $base);
        }

        foreach ($urls as $url) {
            $xml .= "  <url>\n";
            $xml .= "    <loc>" . htmlspecialchars($url['loc'], ENT_XML1 | ENT_QUOTES, 'UTF-8') . "</loc>\n";
            if (!empty($url['lastmod'])) {
                $xml .= "    <lastmod>" . $url['lastmod'] . "</lastmod>\n";
            }
            $xml .= "    <changefreq>" . $url['changefreq'] . "</changefreq>\n";
            $xml .= "    <priority>" . $url['priority'] . "</priority>\n";
            $xml .= "  </url>\n";
        }
        $xml .= "</urlset>\n";
        return $xml;
    }

    // ===== 静态 sitemap 快照（后台手动生成，2026-12-21）=====
    // 前台 /sitemap.xml 优先读快照；快照不存在时动态生成，保证老部署零行为变化。
    // 快照落在 data/ 下（非公开目录），由路由读文件后输出，不依赖 web 服务器重写规则。

    /** 快照文件绝对路径 */
    public static function snapshotPath(): string
    {
        return dirname(__DIR__, 2) . '/data/sitemap.xml';
    }

    /**
     * 快照状态：是否存在、生成时间、URL 数、字节数
     *
     * @return array{exists:bool,generated_at:string,urls:int,bytes:int}
     */
    public static function snapshotStatus(): array
    {
        $path = self::snapshotPath();
        if (!is_file($path)) {
            return ['exists' => false, 'generated_at' => '', 'urls' => 0, 'bytes' => 0];
        }
        $xml = @file_get_contents($path);
        return [
            'exists' => true,
            'generated_at' => date('Y-m-d H:i:s', (int)@filemtime($path)),
            'urls' => is_string($xml) ? substr_count($xml, '<url>') : 0,
            'bytes' => (int)@filesize($path),
        ];
    }

    /**
     * 读取已生成的快照；不存在或不可读返回 null（调用方回退动态生成）
     */
    public static function readSnapshot(): ?string
    {
        $path = self::snapshotPath();
        if (!is_file($path) || !is_readable($path)) {
            return null;
        }
        $xml = @file_get_contents($path);
        return is_string($xml) && $xml !== '' ? $xml : null;
    }

    /**
     * 生成静态快照：原子写入（临时文件 + rename），避免半截文件被前台读到。
     *
     * @return array{urls:int,bytes:int,generated_at:string}
     * @throws \RuntimeException 目录不可写或写入失败
     */
    public static function generateSnapshot(array $settings = [], string $base = ''): array
    {
        $xml = self::xml($settings, $base);
        $path = self::snapshotPath();
        $dir = dirname($path);
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new \RuntimeException('快照目录不可创建：' . $dir);
        }
        $tmp = $path . '.tmp.' . getmypid();
        if (@file_put_contents($tmp, $xml, LOCK_EX) === false) {
            @unlink($tmp);
            throw new \RuntimeException('快照写入失败，请检查 data/ 目录写权限');
        }
        // Windows 下 rename 到已存在文件会失败，先移除旧文件
        if (is_file($path)) {
            @unlink($path);
        }
        if (!@rename($tmp, $path)) {
            @unlink($tmp);
            throw new \RuntimeException('快照替换失败，请检查 data/ 目录写权限');
        }
        return [
            'urls' => substr_count($xml, '<url>'),
            'bytes' => strlen($xml),
            'generated_at' => date('Y-m-d H:i:s'),
        ];
    }

    /** 删除快照，恢复动态生成 */
    public static function deleteSnapshot(): bool
    {
        $path = self::snapshotPath();
        return is_file($path) ? @unlink($path) : true;
    }

    /**
     * 生成 llms.txt（AI 引擎站点说明，2026-12-20）
     *
     * 与 robots/sitemap 同源：根目录 /llms.txt 直出，absolute URL 由 PathResolver::origin 拼。
     * 只暴露公开入口（首页/工具目录/帮助/sitemap），绝不列用户主页、私信、后台或任何隐私页。
     * 纯文本 Markdown，不依赖 JS，生成的每行都能脱离上下文独立读懂——这是 RAG 分块能被
     * 直接引用的前提。active_theme=navqa 时额外给出问答社区入口。
     */
    public static function llms(array $settings = [], string $base = ''): string
    {
        $origin = PathResolver::origin($settings);
        if ($origin === '') {
            return "# AI 站点说明\n\n未配置站点地址（site_url），暂不生成入口链接。\n";
        }
        $root = $origin . rtrim($base, '/');
        $name = trim((string)($settings['site_name'] ?? ''));
        $name = $name !== '' ? $name : '站点';
        $desc = trim((string)($settings['site_description'] ?? ''));
        if ($desc === '') {
            $desc = trim((string)($settings['site_desc'] ?? ''));
        }
        if ($desc === '') {
            $desc = '精选 AI 工具与网站导航，收录名称、功能简介、适用场景、价格与免费额度，持续更新。';
        }
        // 链接标题/说明里的方括号会破坏 Markdown 链接语法，统一去掉；换行折叠为空格
        $clean = static fn(string $s): string => trim(preg_replace('/\s+/u', ' ', str_replace(['[', ']'], '', $s)) ?? $s);
        $desc = $clean($desc);
        $theme = (string)($settings['active_theme'] ?? '');

        $lines = [
            '# ' . $clean($name),
            '',
            '> ' . $desc,
            '',
            '本站是公开可访问的 AI 工具导航与社区站点。下列入口均为服务端直出页面，',
            '无需执行 JavaScript 即可读取正文；每页有唯一 canonical，与 sitemap.xml 中的地址一致。',
            '引用本站内容时请注明来源页面，并保持事实（名称、价格、适用场景）与原文一致。',
            '',
            '## 核心入口',
            '',
            '- [' . $clean($name) . ' 首页](' . $root . '/): 按分类浏览精选 AI 工具与网站。',
            '- [全部工具](' . $root . '/sites): 完整工具目录，支持分类、关键词与免费筛选。',
            '- [帮助中心](' . $root . '/help): 提问、回答、采纳、积分与账号使用的常见问题解答。',
        ];
        if ($theme === 'navqa') {
            $lines[] = '- [问答社区](' . $root . '/questions): 用户提问与社区回答，含悬赏采纳。';
        }
        $lines = array_merge($lines, [
            '- [站点地图](' . $root . '/sitemap.xml): 全部公开页面的 URL 索引与最后更新时间。',
            '- [爬虫协议](' . $root . '/robots.txt): 抓取规则声明。',
            '',
            '## 内容说明',
            '',
            '工具详情页包含名称、功能简介、适用场景、不适用场景、价格与免费额度、信息核实日期。',
            '价格为收录时核对结果，可能随官方调整变化，引用时请同时标注核对日期。',
            '用户生成内容（提问、回答、评论）保留原作者语言，本站不代为翻译。',
            '',
        ]);
        return implode("\n", $lines);
    }

    /**
     * 生成 robots.txt 文本
     *
     * 后台可用 seo_robots_txt 自定义正文（未配置则用全站放行策略）。
     */
    public static function robots(array $settings = [], string $base = ''): string
    {
        $custom = trim((string)($settings['seo_robots_txt'] ?? ''));
        if ($custom === '') {
            $custom = "User-agent: *\nAllow: /";
        }
        $origin = PathResolver::origin($settings);
        $sitemapUrl = ($origin !== '' ? $origin . rtrim($base, '/') : '') . '/sitemap.xml';
        return $custom . "\n\nSitemap: " . $sitemapUrl . "\n";
    }
}
