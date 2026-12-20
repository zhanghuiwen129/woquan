<?php
/**
 * 前台路由解析（架构评审 P1-5）
 *
 * 从 index.php 原 213-364 行逐行搬移：正则、顺序、兜底全部保持不变。
 * 类内不写 exit()/header()：原「动态不存在」404 以 earlyExit 描述符返回，
 * 由入口按原样执行，保证状态码与响应体逐字节不变。
 */

declare(strict_types=1);

namespace Hublog\Core;

final class FrontRouter
{
    /**
     * @param string $base        站点部署前缀（根目录为空串）
     * @param string $path        当前请求路径
     * @param string $themeDir    当前主题模板目录（含末尾斜杠）
     * @param array  $siteSettings 站点设置（网址自定义规则来源；默认值兼容旧调用）
     */
    public function __construct(
        private string $base,
        private string $path,
        private string $themeDir,
        private array $siteSettings = []
    ) {
    }

    /**
     * 解析当前请求对应的模板与路由派生数据。
     *
     * 未命中的可选值以 null 初始化，模拟原入口中「变量未定义」的语义；
     * 下游保留 ?? '' / !empty() 兜底，行为与拆分前一致。
     *
     * @return array{
     *     templatePath: string,
     *     postDetail: ?array,
     *     categoryDetail: ?array,
     *     paywallHtml: ?string,
     *     searchQuery: ?string,
     *     isUnknownPath: ?bool,
     *     ssrVisWhere: string,
     *     ssrVisParams: array,
     *     canonicalPath: ?string,
     *     earlyExit: ?array{status: int, body: string, location?: string}
     * }
     */
    public function resolve(): array
    {
        // 动态详情页 /p/{id}
        $postDetail = null;
        $categoryDetail = null;
        $paywallHtml = null;
        $searchQuery = null;
        $isUnknownPath = null;
        $earlyExit = null;
        // 网址自定义：命中的页面产出干净路径，供 SeoInjector 单点覆盖 canonical/og/JSON-LD/面包屑
        $canonicalPath = null;
        // 301/404 提前返回统一走这里；此时 navMeta 尚未生成，earlyExit 分支不需要它。
        $earlyReturn = function () use (
            &$templatePath, &$postDetail, &$categoryDetail, &$paywallHtml, &$searchQuery,
            &$isUnknownPath, &$canonicalPath, &$earlyExit, &$ssrVisWhere, &$ssrVisParams
        ) {
            return [
                'templatePath' => $templatePath,
                'postDetail' => $postDetail,
                'categoryDetail' => $categoryDetail,
                'paywallHtml' => $paywallHtml,
                'searchQuery' => $searchQuery,
                'isUnknownPath' => $isUnknownPath,
                'ssrVisWhere' => $ssrVisWhere,
                'ssrVisParams' => $ssrVisParams,
                'canonicalPath' => $canonicalPath,
                'earlyExit' => $earlyExit,
            ];
        };
        $userHint = '';
        // 导航主题 TDK 元数据（2026-12-07）：仅 daohangzhuti 生成，其他主题恒 null。
        // 只携带"原始素材"（名称/描述/分类），模板拼装在 SeoInjector 完成，
        // 这样 FrontRouter 不必依赖 siteName/siteSettings，也不改 index.php 注入顺序。
        $navMeta = null;
        $templatePath = $this->themeDir . 'index.html';
        // SSR 固定游客视角：首屏/Meta/JSON-LD 全部按游客口径渲染，不引入登录态。
        // 片段在主查询与下面的首屏辅助查询中共用。
        [$ssrVisWhere, $ssrVisParams] = VisibilityPolicy::where(0);

        // ===== 网址自定义分支：优先级高于固定路由链与主题扩展页自动发现（R12）=====
        // 仅在「状态 + 模板正则命中」时接管；其余路径原样落到下面的固定路由链。
        // 类内不写 header()/exit()，301 与 404 一样以 earlyExit 描述符交给入口执行。
        $postRuleHandled = false;
        if (array_key_exists('post', UrlRule::TYPES)) {
            $cleanPath = $this->normalizeCleanPath($this->path);
            if (UrlRule::isActive('post', $this->siteSettings)) {
                $customParams = UrlRule::match('post', $cleanPath, $this->siteSettings);
                if ($customParams !== null && isset($customParams['id'])) {
                    // 自定义形状命中：与默认路径共用同一段详情查询/可见性/付费墙逻辑
                    $templatePath = $this->themeDir . 'post.html';
                    $detailOut = [
                        'postDetail' => &$postDetail,
                        'paywallHtml' => &$paywallHtml,
                        'earlyExit' => &$earlyExit,
                    ];
                    if ($this->loadPostDetail((int)$customParams['id'], $ssrVisWhere, $ssrVisParams, $detailOut)) {
                        $canonicalPath = UrlRule::postPath((int)$customParams['id'], $this->siteSettings);
                        $postRuleHandled = true;
                    } else {
                        return [
                            'templatePath' => $templatePath,
                            'postDetail' => $postDetail,
                            'categoryDetail' => $categoryDetail,
                            'paywallHtml' => $paywallHtml,
                            'searchQuery' => $searchQuery,
                            'isUnknownPath' => $isUnknownPath,
                            'ssrVisWhere' => $ssrVisWhere,
                            'ssrVisParams' => $ssrVisParams,
                            'canonicalPath' => $canonicalPath,
                            'earlyExit' => $earlyExit,
                        ];
                    }
                } else {
                    // ACTIVE：旧默认路径 /p/4 → 301 到当前模板地址
                    $customPath = UrlRule::legacyToCustom('post', $cleanPath, $this->siteSettings);
                    if ($customPath !== null) {
                        $location = PathResolver::pageUrl($customPath, $this->siteSettings, [], $this->base);
                        if ($location !== '') {
                            $earlyExit = ['status' => 301, 'location' => $location, 'body' => ''];
                            return [
                                'templatePath' => $templatePath,
                                'postDetail' => $postDetail,
                                'categoryDetail' => $categoryDetail,
                                'paywallHtml' => $paywallHtml,
                                'searchQuery' => $searchQuery,
                                'isUnknownPath' => $isUnknownPath,
                                'ssrVisWhere' => $ssrVisWhere,
                                'ssrVisParams' => $ssrVisParams,
                                'canonicalPath' => $canonicalPath,
                                'earlyExit' => $earlyExit,
                            ];
                        }
                    }
                }
            } else {
                // REVERTING / NEUTRAL：已保存的自定义形状 → 301 回默认路径（NEUTRAL 下模板即默认，不会命中）
                $legacyPath = UrlRule::customToLegacy('post', $cleanPath, $this->siteSettings);
                if ($legacyPath !== null) {
                    $location = PathResolver::pageUrl($legacyPath, $this->siteSettings, [], $this->base);
                    if ($location !== '') {
                        $earlyExit = ['status' => 301, 'location' => $location, 'body' => ''];
                        return [
                            'templatePath' => $templatePath,
                            'postDetail' => $postDetail,
                            'categoryDetail' => $categoryDetail,
                            'paywallHtml' => $paywallHtml,
                            'searchQuery' => $searchQuery,
                            'isUnknownPath' => $isUnknownPath,
                            'ssrVisWhere' => $ssrVisWhere,
                            'ssrVisParams' => $ssrVisParams,
                            'canonicalPath' => $canonicalPath,
                            'earlyExit' => $earlyExit,
                        ];
                    }
                }
            }
        }

        // 导航站点旧 query 地址 /site?id=12：ACTIVE 下 301 到当前规范路径
        $cleanPath = $this->normalizeCleanPath($this->path);
        if (UrlRule::isActive('site', $this->siteSettings)
            && $cleanPath === '/site' && (int)($_GET['id'] ?? 0) > 0) {
            $canonical = UrlRule::render('site', ['id' => (int)$_GET['id']], $this->siteSettings);
            $location = PathResolver::pageUrl($canonical, $this->siteSettings, [], $this->base);
            if ($location !== '') {
                $earlyExit = ['status' => 301, 'location' => $location, 'body' => ''];
                return $earlyReturn();
            }
        }

        // ===== 网址自定义（P1）：分类聚合 / 用户主页 / 导航站点详情 =====
        // 与详情页同构：ACTIVE 下新形状直达、旧默认路径 301；REVERTING 下已保存形状 301 回默认路径。
        // 只接管精确命中的路径，/u/{username}/followers 等子页仍走原固定路由链。
        $customRuleHandled = false;
        $siteId = 0;
        foreach (['category', 'user', 'site'] as $type) {
            if (!UrlRule::isActive($type, $this->siteSettings)) {
                $legacyPath = UrlRule::customToLegacy($type, $cleanPath, $this->siteSettings);
                if ($legacyPath !== null) {
                    $location = PathResolver::pageUrl($legacyPath, $this->siteSettings, [], $this->base);
                    if ($location !== '') {
                        $earlyExit = ['status' => 301, 'location' => $location, 'body' => ''];
                        return $earlyReturn();
                    }
                }
                continue;
            }
            $customParams = UrlRule::match($type, $cleanPath, $this->siteSettings);
            if ($customParams !== null) {
                if ($type === 'category') {
                    $templatePath = $this->themeDir . 'category.html';
                    try {
                        $stmt = Database::getInstance()->prepare(
                            "SELECT id, name FROM categories WHERE id = ? LIMIT 1"
                        );
                        $stmt->execute([(int)($customParams['id'] ?? 0)]);
                        $categoryDetail = $stmt->fetch(\PDO::FETCH_ASSOC) ?: null;
                    } catch (\Throwable $e) {
                        $categoryDetail = null;
                    }
                } elseif ($type === 'site') {
                    $templatePath = $this->themeDir . 'site.html';
                    $siteId = (int)($customParams['id'] ?? 0);
                    $_GET['id'] = $siteId;
                } else {
                    $templatePath = $this->themeDir . 'user.html';
                    $userHint = (string)($customParams['username'] ?? '');
                }
                $canonicalPath = UrlRule::render($type, $customParams, $this->siteSettings);
                $customRuleHandled = true;
                break;
            }
            $customPath = UrlRule::legacyToCustom($type, $cleanPath, $this->siteSettings);
            if ($customPath !== null) {
                $location = PathResolver::pageUrl($customPath, $this->siteSettings, [], $this->base);
                if ($location !== '') {
                    $earlyExit = ['status' => 301, 'location' => $location, 'body' => ''];
                    return $earlyReturn();
                }
            }
        }

        if ($postRuleHandled || $customRuleHandled) {
            // 自定义模板已命中：模板与详情数据均已在上支路就绪，跳过固定路由链
        } elseif (preg_match('#^' . preg_quote($this->base, '#') . '/p/(\d+)/?$#', $this->path, $matches)) {
            $templatePath = $this->themeDir . 'post.html';
            $detailOut = [
                'postDetail' => &$postDetail,
                'paywallHtml' => &$paywallHtml,
                'earlyExit' => &$earlyExit,
            ];
            if (!$this->loadPostDetail((int)$matches[1], $ssrVisWhere, $ssrVisParams, $detailOut)) {
                return [
                    'templatePath' => $templatePath,
                    'postDetail' => $postDetail,
                    'categoryDetail' => $categoryDetail,
                    'paywallHtml' => $paywallHtml,
                    'searchQuery' => $searchQuery,
                    'isUnknownPath' => $isUnknownPath,
                    'ssrVisWhere' => $ssrVisWhere,
                    'ssrVisParams' => $ssrVisParams,
                    'canonicalPath' => $canonicalPath,
                    'earlyExit' => $earlyExit,
                ];
            }
        } elseif (preg_match('#^' . preg_quote($this->base, '#') . '/u/([a-zA-Z0-9_-]+)/followers/?$#', $this->path, $matches)) {
            // 用户粉丝列表页 /u/{username}/followers
            $templatePath = $this->themeDir . 'followers.html';
        } elseif (preg_match('#^' . preg_quote($this->base, '#') . '/u/([a-zA-Z0-9_-]+)/following/?$#', $this->path, $matches)) {
            // 用户关注列表页 /u/{username}/following
            $templatePath = $this->themeDir . 'following.html';
        } elseif (preg_match('#^' . preg_quote($this->base, '#') . '/u/([a-zA-Z0-9_-]+)/?$#', $this->path, $matches)) {
            // 用户主页 /u/{username}
            $templatePath = $this->themeDir . 'user.html';
        } elseif (preg_match('#^' . preg_quote($this->base, '#') . '/followers/?$#', $this->path)) {
            // 我的粉丝列表页 /followers
            $templatePath = $this->themeDir . 'followers.html';
        } elseif (preg_match('#^' . preg_quote($this->base, '#') . '/following/?$#', $this->path)) {
            // 我的关注列表页 /following
            $templatePath = $this->themeDir . 'following.html';
        } elseif (preg_match('#^' . preg_quote($this->base, '#') . '/pinned/?$#', $this->path)) {
            // 置顶动态列表页 /pinned
            $templatePath = $this->themeDir . 'pinned.html';
        } elseif (preg_match('#^' . preg_quote($this->base, '#') . '/favorites/?$#', $this->path)) {
            // 我的收藏列表页 /favorites
            $templatePath = $this->themeDir . 'favorites.html';
        } elseif (preg_match('#^' . preg_quote($this->base, '#') . '/go/?$#', $this->path)) {
            // 外站跳转提示页 /go
            $templatePath = $this->themeDir . 'go.html';
        } elseif (preg_match('#^' . preg_quote($this->base, '#') . '/c/(\d+)/?$#', $this->path, $matches)) {
            // 分类聚合页 /c/{id}
            $templatePath = $this->themeDir . 'category.html';
            try {
                $stmt = Database::getInstance()->prepare(
                    "SELECT id, name FROM categories WHERE id = ? LIMIT 1"
                );
                $stmt->execute([(int)$matches[1]]);
                $categoryDetail = $stmt->fetch(\PDO::FETCH_ASSOC) ?: null;
            } catch (\Throwable $e) {
                $categoryDetail = null;
            }
        } elseif (preg_match('#^' . preg_quote($this->base, '#') . '/topic/(.+?)/?$#', $this->path, $matches)) {
            // 话题聚合页 /topic/{name}
            $templatePath = $this->themeDir . 'topic.html';
        } elseif (preg_match('#^' . preg_quote($this->base, '#') . '/circles/?$#', $this->path)) {
            // V49：圈子列表页 /circles
            $templatePath = $this->themeDir . 'circles.html';
        } elseif (preg_match('#^' . preg_quote($this->base, '#') . '/circle/(\d+)/?$#', $this->path, $matches)) {
            // V49：圈子详情页 /circle/{id}
            $templatePath = $this->themeDir . 'circle.html';
        } elseif (preg_match('#^' . preg_quote($this->base, '#') . '/search/?$#', $this->path)) {
            // 搜索页 /search
            $templatePath = $this->themeDir . 'search.html';
            $searchQuery = $_GET['q'] ?? '';
        } elseif (preg_match('#^' . preg_quote($this->base, '#') . '/chat/?$#', $this->path)) {
            // 聊天页 /chat
            $templatePath = $this->themeDir . 'chat.html';
        } elseif (preg_match('#^' . preg_quote($this->base, '#') . '/messages/?$#', $this->path)) {
            // 消息中心页 /messages
            $templatePath = $this->themeDir . 'messages.html';
        } elseif (preg_match('#^' . preg_quote($this->base, '#') . '/reset-password/?$#', $this->path)) {
            // V36 新增：密码重置页 /reset-password
            $templatePath = $this->themeDir . 'reset-password.html';
        } elseif (preg_match('#^' . preg_quote($this->base, '#') . '/wallet/?$#', $this->path)) {
            // V67：会员中心 / 钱包（余额 / 会员档位 / 积分抵扣 / 订单）
            $templatePath = $this->themeDir . 'wallet.html';
        } elseif (preg_match('#^' . preg_quote($this->base, '#') . '/points/?$#', $this->path)) {
            // V68：积分中心（月签到 / 积分任务 / 积分流水）
            $templatePath = $this->themeDir . 'points.html';
        } elseif ($cleanPath === '/site' && (int)($_GET['id'] ?? 0) > 0) {
            // NEUTRAL 态旧 query 地址 /site?id=12 → 301 到默认路径式 /site/12（ACTIVE 态已在上方跳转）
            $canonical = UrlRule::render('site', ['id' => (int)$_GET['id']], $this->siteSettings);
            $location = PathResolver::pageUrl($canonical, $this->siteSettings, [], $this->base);
            if ($location !== '') {
                $earlyExit = ['status' => 301, 'location' => $location, 'body' => ''];
                return $earlyReturn();
            }
            $templatePath = $this->themeDir . 'site.html';
        } elseif (preg_match('#^' . preg_quote($this->base, '#') . '/site/([0-9]+)/?$#', $this->path, $matches)) {
            // 导航站点详情默认路径 /site/{id}（NEUTRAL 态；ACTIVE 态由自定义规则分支接管）
            $templatePath = $this->themeDir . 'site.html';
            $siteId = (int)$matches[1];
            $_GET['id'] = $siteId;
        } elseif (preg_match('#^' . preg_quote($this->base, '#') . '/([a-z0-9_-]+)/?$#', $this->path, $matches)
            && !in_array($matches[1], ['index', 'install', 'health', 'api', 'admin', 'cron'], true)
            && file_exists($this->themeDir . $matches[1] . '.html')) {
            // 主题扩展页：由主题目录自动发现。主题作者只需在 templates/{主题}/ 下放一个同名 .html，
            // 即可获得 /{name} 路由，无需改动本文件（框架侧零改动）。
            // URL 段限 [a-z0-9_-] + 排除保留字，且拼接后必须落在当前主题目录内，天然防路径穿越；
            // 主题未提供该页时自动回退首页，行为不变。
            $templatePath = $this->themeDir . $matches[1] . '.html';
        } else {
            $templatePath = $this->themeDir . 'index.html';
            // 未命中任何路由：可能是首页，也可能是未知路径（软 404）。
            // 未知路径统一输出 noindex，避免无限 URL 空间被索引；
            // 状态码与「回退首页」行为保持不变，不影响主题扩展页自动发现。
            $normalizePath = static function ($p) {
                $p = rtrim((string)$p, '/');
                return $p === '' ? '/' : $p;
            };
            $homeCandidates = [
                $this->base === '' ? '/' : $this->base . '/',
                $this->base === '' ? '' : $this->base,
                $this->base === '' ? '/index.php' : $this->base . '/index.php',
                $this->base === '' ? '/index.php/' : $this->base . '/index.php/',
            ];
            $isUnknownPath = !in_array($normalizePath($this->path), array_map($normalizePath, $homeCandidates), true);
        }

        // 路由已定，生成导航主题 TDK 元数据（首页/分类/详情/用户页）
        // 自定义用户模板路径未必含 /u/，把解析出的用户名显式传给 TDK 构造。
        $navMeta = $this->buildNavMeta($templatePath, $userHint);

        return [
            'templatePath' => $templatePath,
            'postDetail' => $postDetail,
            'categoryDetail' => $categoryDetail,
            'paywallHtml' => $paywallHtml,
            'searchQuery' => $searchQuery,
            'isUnknownPath' => $isUnknownPath,
            'navMeta' => $navMeta,
            'ssrVisWhere' => $ssrVisWhere,
            'ssrVisParams' => $ssrVisParams,
            'canonicalPath' => $canonicalPath,
            'userHint' => $userHint,
            'siteId' => $siteId,
            'earlyExit' => $earlyExit,
        ];
    }

    /**
     * 动态详情统一加载：SQL + VisibilityPolicy 可见性 + 付费墙 SEO 截断。
     *
     * 默认路径 /p/{id} 与自定义模板路径共用本方法，确保两条分支页面内容
     * （含付费墙与 SEO 元信息）逐字节一致；404 语义也保持原样。
     *
     * @param string $ssrVisWhere  VisibilityPolicy::where(0) 的 SQL 片段（字符串）
     * @param array  $ssrVisParams 对应绑定参数
     * @param array  $out          引用容器：postDetail / paywallHtml / earlyExit
     * @return bool true=详情可用；false=已写入 404 earlyExit
     */
    private function loadPostDetail(
        int $postId,
        string $ssrVisWhere,
        array $ssrVisParams,
        array &$out
    ): bool {
        $out['postDetail'] = null;
        $out['paywallHtml'] = null;
        $out['earlyExit'] = null;
        try {
            $stmt = Database::getInstance()->prepare(
                "SELECT p.id, p.title, p.content, p.images, p.created_at, p.updated_at, p.user_id, p.post_type,"
                . " p.visibility, p.circle_id,"
                . " u.nickname, u.username, u.avatar"
                . " FROM posts p LEFT JOIN users u ON u.id = p.user_id"
                . " WHERE p.id = ? AND p.status = 1 AND {$ssrVisWhere} LIMIT 1"
            );
            $stmt->execute(array_merge([$postId], $ssrVisParams));
            $out['postDetail'] = $stmt->fetch(\PDO::FETCH_ASSOC) ?: null;
        } catch (\Throwable $e) {
            $out['postDetail'] = null;
        }
        // 二次内存判定：SQL 片段与权威策略同口径，防止未来 SELECT/WHERE 漂移造成绕过。
        if ($out['postDetail'] && !VisibilityPolicy::canView($out['postDetail'], 0)) {
            $out['postDetail'] = null;
        }
        if (!$out['postDetail']) {
            $out['earlyExit'] = ['status' => 404, 'body' => '动态不存在'];
            return false;
        }

        $postDetail = &$out['postDetail'];
        // V97：内容付费墙 —— 首屏是游客视角，付费内容只输出试读。
        // 在源头截断 $postDetail['content']，下游 seo_paragraphs / og / JSON-LD / POST_CONTENT_TEXT
        // 全部派生自它，一处裁剪全覆盖，杜绝付费全文从 SEO 元信息泄露。
        $paywallInfo = ['locked' => false];
        $out['paywallHtml'] = '';
        try {
            $paywallInfo = ContentPayService::paywallForSeo($postDetail);
            if (!empty($paywallInfo['locked'])) {
                $postDetail['content'] = ContentPayService::preview(
                    (string)$postDetail['content'],
                    (int)($paywallInfo['preview_ratio'] ?? 30)
                );
                $postDetail['images'] = ''; // 首屏只输出试读，不暴露媒体原 URL
                $pLabel = ($paywallInfo['product_type'] ?? 'post') === 'column' ? '专栏' : '单篇';
                $pPrice = number_format((float)($paywallInfo['price'] ?? 0), 2);
                $postPathBase = $this->base === '' ? '' : $this->base;
                $pUrl = $postPathBase . '/p/' . (int)$postDetail['id'];
                $out['paywallHtml'] = '<div class="paywall-card" data-paywall="1"'
                    . ' data-product-type="' . htmlspecialchars((string)($paywallInfo['product_type'] ?? 'post'), ENT_QUOTES, 'UTF-8') . '"'
                    . ' data-target-id="' . (int)($paywallInfo['target_id'] ?? 0) . '"'
                    . ' data-price="' . htmlspecialchars($pPrice, ENT_QUOTES, 'UTF-8') . '"'
                    . ' data-post-id="' . (int)$postDetail['id'] . '"'
                    . ' data-login-url="' . htmlspecialchars($postPathBase . '/login', ENT_QUOTES, 'UTF-8') . '"'
                    . ' data-post-url="' . htmlspecialchars($pUrl, ENT_QUOTES, 'UTF-8') . '">'
                    . '<p class="paywall-title">剩余内容需付费解锁</p>'
                    . '<p class="paywall-price">¥' . htmlspecialchars($pPrice, ENT_QUOTES, 'UTF-8') . '</p>'
                    . '<button type="button" class="paywall-unlock" data-action="content-unlock">解锁' . $pLabel . '全文</button>'
                    . '</div>';
            }
        } catch (\Throwable $e) {
            // 付费判定失败一律按「未锁」降级，绝不因付费链路让详情页 500
            $paywallInfo = ['locked' => false];
            $out['paywallHtml'] = '';
        }
        return true;
    }

    /**
     * 把入口传来的请求路径归一化为干净路径：剥 base、剥 /index.php、保证单前导 /。
     *
     * 与 PathResolver::pageUrl() 的 $path 契约一致；返回路径不含 $base、不含 /index.php。
     */
    private function normalizeCleanPath(string $path): string
    {
        $clean = $path;
        // 必须有路径边界：base=/blog 时 /blogger/p/4 不能被误剥成 ger/p/4
        if ($this->base !== '' && ($clean === $this->base || str_starts_with($clean, $this->base . '/'))) {
            $clean = substr($clean, strlen($this->base));
        }
        if (str_starts_with($clean, '/index.php')) {
            $clean = substr($clean, strlen('/index.php'));
        }
        $clean = '/' . ltrim($clean, '/');
        return $clean === '/' ? '/' : rtrim($clean, '/');
    }

    /**
     * 导航主题四类页面的 TDK 原始素材（2026-12-07）。
     *
     * @return array{type:string,name:string,category:string,desc:string,best_for:string,price:string}|null
     */
    private function buildNavMeta(string $templatePath, string $userHint = ''): ?array
    {
        // 主题守卫：只有导航系主题生成；用 themeDir 末段判定，零额外查库。
        $theme = basename(rtrim($this->themeDir, '/\\'));
        if (!in_array($theme, ['daohangzhuti', 'navqa'], true)) {
            return null;
        }
        $baseName = basename($templatePath, '.html');
        $q = $_GET;
        try {
            if ($baseName === 'index') {
                return ['type' => 'home', 'name' => '', 'category' => '', 'desc' => '', 'best_for' => '', 'price' => ''];
            }
            if ($baseName === 'site') {
                $id = (int)($q['id'] ?? 0);
                if ($id <= 0) {
                    return null;
                }
                $row = Database::fetchOne(
                    'SELECT s.name, s.description, s.best_for, s.price, c.name AS category_name
                     FROM plugin_nav_sites s LEFT JOIN plugin_nav_categories c ON c.id = s.category_id
                     WHERE s.id = ? AND s.status = 1 LIMIT 1',
                    [$id]
                );
                if (!$row) {
                    return null;
                }
                return [
                    'type' => 'site',
                    'name' => (string)$row['name'],
                    'category' => (string)($row['category_name'] ?? ''),
                    'desc' => (string)($row['description'] ?? ''),
                    'best_for' => (string)($row['best_for'] ?? ''),
                    'price' => (string)($row['price'] ?? ''),
                ];
            }
            if ($baseName === 'sites') {
                $catId = (int)($q['category_id'] ?? 0);
                $catName = '';
                if ($catId > 0) {
                    $cat = Database::fetchOne('SELECT name FROM plugin_nav_categories WHERE id = ? AND status = 1 LIMIT 1', [$catId]);
                    $catName = $cat ? (string)$cat['name'] : '';
                }
                return ['type' => 'sites', 'name' => '', 'category' => $catName, 'desc' => '', 'best_for' => '', 'price' => ''];
            }
            if ($baseName === 'user') {
                $username = $userHint;
                if ($username === '' && preg_match('#/u/([a-zA-Z0-9_-]+)#', $this->path, $m)) {
                    $username = $m[1];
                }
                if ($username !== '') {
                    return ['type' => 'user', 'name' => $username, 'category' => '', 'desc' => '', 'best_for' => '', 'price' => ''];
                }
            }
        } catch (\Throwable $e) {
            // TDK 取数失败一律降级：返回 null，SeoInjector 走全站默认，绝不 500
            return null;
        }
        return null;
    }
}
