<?php

declare(strict_types=1);

/**
 * zhishifufei 知识付费主题 · 全站服务端渲染器（SSR）
 *
 * 背景：页面卡片的真实数据原本依赖 assets/js 在浏览器端请求接口后填充，
 *       HTML 骨架里写死的示例数据在接口返回前会先显示出来，刷新时就是
 *       「先假数据/空壳、后有内容」的跳变。
 *
 * 方案：本渲染器在服务端查出同一批数据，渲染成文本或 HTML 片段，通过 {{SSR_*}}
 *       占位符写进首屏 HTML。JS 接管后用同样的接口数据覆盖同值，视觉零跳变。
 *       DOM 结构与 class 全部保留，JS 的 querySelector / 事件绑定不受影响。
 *
 * 约定（与框架 api/core/SsrRenderer.php 一致）：
 *   - 渲染器接收 ['path','query','pageBase','origin','baseUrl','themeOpts']，返回数组；
 *   - 键名 foo_bar 自动映射为占位符 {{SSR_FOO_BAR}}；
 *   - pending_class：SSR 成功为空串（首屏直接显示真实内容），失败为 'zf-home-pending'
 *     （退回遮罩 + JS 填充，绝不把假数据露给用户）。
 *   - 只输出公开动态（p.status = 1 AND p.visibility = 'public'，游客视角）。
 */

namespace Hublog\Themes\Zhishifufei;

use Hublog\Core\AgreementTexts;
use Hublog\Core\Cache;
use Hublog\Core\ContentPayService;
use Hublog\Core\Database;
use Hublog\Core\Helper;
use Hublog\Core\PostFormatter;
use Hublog\Core\PageRepository;
use Hublog\Core\PostRepository;
use Hublog\Core\AdminRepository;
use Hublog\Core\AppRepository;
use Hublog\Core\FollowRepository;
use Hublog\Core\SearchRepository;
use Hublog\Core\SettingsRepository;
use Hublog\Core\UserRepository;
use Hublog\Core\VisibilityPolicy;

if (!class_exists(SsrRenderer::class, false)) {

    class SsrRenderer
    {
        /** 渲染逻辑变更时 +1，旧缓存自然过期（否则改了版式首屏仍是旧内容） */
        private const VERSION = '20261129.14';

        /** 页面前缀（伪静态关闭时为 /index.php，首页为空串） */
        private string $pageBase = '';

        /** 当前主题外观选项（由框架 SeoInjector 合并默认值后传入） */
        private array $themeOpts = [];

        public function __invoke(array $ctx = []): array
        {
            $this->pageBase = rtrim((string)($ctx['pageBase'] ?? ''), '/');
            $this->themeOpts = is_array($ctx['themeOpts'] ?? null) ? $ctx['themeOpts'] : [];
            $path = '/' . trim((string)($ctx['path'] ?? '/'), '/');
            $query = is_array($ctx['query'] ?? null) ? $ctx['query'] : [];
            $route = $this->routeOf($path);
            if ($route === '') {
                return ['pending_class' => 'zf-home-pending'];
            }

            try {
                // 外观选项（如价格符号）会影响首屏文案，必须进缓存指纹：
                // 管理员在后台改设置后立刻生效，不因 SSR 缓存吃到旧值。
                $cacheKey = 'ssr_zhishifufei_' . $route . '_v' . self::VERSION
                    . '_' . md5($path . '?' . http_build_query($query))
                    . '_o' . md5(json_encode($this->themeOpts, JSON_UNESCAPED_UNICODE))
                    . '_t' . Cache::nsVersion('timeline')
                    . '_p' . Cache::nsVersion('popular');
                $result = Cache::remember($cacheKey, function () use ($route, $path, $query) {
                    return match ($route) {
                        'home'       => $this->renderHome(),
                        'category'   => $this->renderCategory(
                            preg_match('#^/c/(\d+)$#', $path, $cm) ? (int)$cm[1] : 0
                        ),
                        'topic'      => $this->renderTopic(),
                        'question'   => $this->renderQuestion((string)($query['id'] ?? '')),
                        'column'     => $this->renderColumn(),
                        'consult'    => $this->renderConsult(),
                        'wallet'     => $this->renderWallet(),
                        'write'      => $this->renderWrite(),
                        'search'     => $this->renderSearch((string)($query['q'] ?? '')),
                        'author'     => $this->renderAuthor((string)($query['username'] ?? $query['u'] ?? '')),
                        'login'      => $this->renderLogin(),
                        'agreement'  => $this->renderAgreement((string)($query['type'] ?? 'user')),
                        'user'       => $this->renderUserCenter(),
                        'shell'      => $this->renderShell(),
                        'post'       => (preg_match('#^/p/(\d+)$#', $path, $m) ? $this->renderPost((int)$m[1]) : $this->renderPostEmpty()),
                        default      => $this->failResult(),
                    };
                }, 60);
                return is_array($result) ? $result : $this->failResult();
            } catch (\Throwable $e) {
                error_log('[zhishifufei ssr] 渲染失败: ' . $e->getMessage()); // @allow-error-log
                return $this->failResult();
            }
        }

        /** 降级：首屏不填真实文本，保留遮罩交给 JS，绝不让写死的假数据露出 */
        private function failResult(): array
        {
            return ['pending_class' => 'zf-home-pending'];
        }

        /** 路由 → 渲染器标识；与 FrontRouter 的模板映射保持一一对应 */
        private function routeOf(string $path): string
        {
            if ($path === '/' || $path === '/index.php') return 'home';
            if ($path === '/category' || preg_match('#^/c/\d+$#', $path)) return 'category';
            if ($path === '/topic' || str_starts_with($path, '/topic/')) return 'topic';
            if ($path === '/question') return 'question';
            if ($path === '/column') return 'column';
            if ($path === '/consult') return 'consult';
            if ($path === '/wallet') return 'wallet';
            if ($path === '/write') return 'write';
            if ($path === '/search') return 'search';
            if ($path === '/author') return 'author';
            if ($path === '/login') return 'login';
            if ($path === '/agreement') return 'agreement';
            if ($path === '/post' || preg_match('#^/p/\d+$#', $path)) return 'post';
            if (preg_match('#^/u/[a-z0-9_-]+$#i', $path)) return 'user';
            if (in_array($path, ['/favorites', '/followers', '/following', '/pinned', '/messages', '/points'], true)) {
                return 'shell';
            }
            return '';
        }

        private function renderHome(): array
        {
            $out = ['pending_class' => '', 'route' => 'home', 'key' => ''];

            /* ---------- 首屏统计 / 信任背书：/site/stats ---------- */
            try {
                $totalPosts = (int)AdminRepository::countActivePosts();
                $totalUsers = (int)AdminRepository::countActiveUsers();
                $totalLikes = (int)AdminRepository::countAllLikes();
                $out['hero_stat_0'] = $this->num($totalPosts);
                $out['hero_stat_1'] = $this->num($totalUsers);
                $out['hero_stat_2'] = $this->num($totalLikes);
                $out['trust_num_0'] = $this->num($totalUsers);
                $out['trust_num_1'] = $this->num($totalPosts);
            } catch (\Throwable $e) {
                error_log('[zhishifufei ssr] stats 失败: ' . $e->getMessage()); // @allow-error-log
            }

            /* ---------- 热门榜：/posts/popular?type=comments ---------- */
            $popular = $this->popularPosts(20);
            $heroPost = $popular[0] ?? null;
            if ($heroPost) {
                $name = $this->displayName($heroPost['user'] ?? null);
                $out['hc_badge'] = '热门内容';
                $out['hc_title'] = $this->esc($this->titleOf($heroPost));
                $out['hc_sub'] = '沉淀思考，与世界分享';
                $out['hc_avatar'] = $this->esc($this->firstChar($name));
                $out['hc_author_name'] = $this->esc($name);
                $out['hc_author_role'] = '社区作者';
                $out['hc_desc'] = $this->esc(mb_substr($this->plainText((string)($heroPost['summary'] ?? $heroPost['content'] ?? '')), 0, 60, 'UTF-8') ?: '暂无简介');
                $out['hc_meta'] = '<span class="star">★</span> ' . $this->num($heroPost['like_count'] ?? 0) . ' 赞 · ' . $this->num($heroPost['comment_count'] ?? 0) . ' 评论';
                $ago = trim((string)($heroPost['time_ago'] ?? ''));
                $out['hc_count'] = $ago !== '' ? '发布于 ' . $this->esc($ago) : '最新发布';
                $out['hc_btn'] = '订阅专栏';
            }
            for ($i = 0; $i < 3; $i++) {
                $p = $popular[$i] ?? null;
                if ($p) {
                    $out['rank_title_' . $i] = $this->esc($this->titleOf($p));
                    $meta = $this->displayName($p['user'] ?? null) . ' · ' . $this->num($p['like_count'] ?? 0) . ' 赞';
                    $ago = trim((string)($p['time_ago'] ?? ''));
                    if ($ago !== '') {
                        $meta .= ' · ' . $ago;
                    }
                    $out['rank_meta_' . $i] = $this->esc($meta);
                    $out['rank_price_' . $i] = $this->esc($this->priceLabel($p));
                } else {
                    $out['rank_title_' . $i] = $i === 0 ? '暂无榜单内容' : '';
                    $out['rank_meta_' . $i] = $i === 0 ? '稍后再来看看' : '';
                    $out['rank_price_' . $i] = $i === 0 ? '—' : '';
                }
            }

            /* ---------- 精选专栏：/posts/timeline?limit=3 ---------- */
            $columns = $this->timelinePosts(3);
            $tags = ['荐', '新', '会员'];
            for ($i = 0; $i < 3; $i++) {
                $p = $columns[$i] ?? null;
                if ($p) {
                    $name = $this->displayName($p['user'] ?? null);
                    $title = $this->titleOf($p);
                    $ago = trim((string)($p['time_ago'] ?? ''));
                    $out['col_cover_' . $i] = $this->esc($title);
                    $out['col_title_' . $i] = $this->esc($title);
                    $out['col_avatar_' . $i] = $this->esc($this->firstChar($name));
                    $out['col_meta_' . $i] = $this->esc($name . ' · ' . ($ago !== '' ? $ago : '最新'));
                    $out['col_score_' . $i] = '★ ' . $this->num($p['like_count'] ?? 0) . ' 赞 · ' . $this->num($p['comment_count'] ?? 0) . ' 评论';
                    $out['col_price_' . $i] = $this->esc($this->priceLabel($p));
                    $out['col_oldprice_' . $i] = ''; // 设计稿原价无真实字段，SSR 起就不显示
                    $out['col_buy_' . $i] = !empty($p['paywall']['locked']) ? '解锁' : '阅读';
                } else {
                    $out['col_cover_' . $i] = $i === 0 ? '暂无内容' : '';
                    $out['col_title_' . $i] = $i === 0 ? '暂无内容' : '';
                    $out['col_avatar_' . $i] = $i === 0 ? '叶' : '';
                    $out['col_meta_' . $i] = $i === 0 ? '暂无可展示的精选内容' : '';
                    $out['col_score_' . $i] = '';
                    $out['col_price_' . $i] = $i === 0 ? '—' : '';
                    $out['col_oldprice_' . $i] = '';
                    $out['col_buy_' . $i] = $i === 0 ? '去逛逛 ›' : '';
                }
            }

            /* ---------- 热门问答：popular 里的 question 类型帖 ---------- */
            $questions = [];
            foreach ($popular as $p) {
                if (($p['post_type'] ?? 'normal') === 'question') {
                    $questions[] = $p;
                }
            }
            for ($i = 0; $i < 3; $i++) {
                $q = $questions[$i] ?? null;
                if ($q) {
                    $title = trim((string)($q['title'] ?? ''));
                    if ($title === '' && is_array($q['question'] ?? null)) {
                        $title = (string)($q['question']['title'] ?? '');
                    }
                    $out['qa_title_' . $i] = $this->esc($title !== '' ? $title : '查看问题详情');
                    $out['qa_tags_' . $i] = ''; // 标签按真实数据由 JS 接管，SSR 起不写死
                    $out['qa_answers_' . $i] = $this->num($q['comment_count'] ?? 0) . ' 回答';
                    $out['qa_reward_' . $i] = '查看详情 ›';
                } else {
                    $out['qa_title_' . $i] = $i === 0 ? '暂无问答内容，去图文专栏看看真实讨论' : '';
                    $out['qa_tags_' . $i] = '';
                    $out['qa_answers_' . $i] = $i === 0 ? '—' : '';
                    $out['qa_reward_' . $i] = $i === 0 ? '浏览专栏 ›' : '';
                }
            }

            /* ---------- 名师专区：/site/ranking?type=user&period=all&limit=4 ---------- */
            try {
                $experts = AdminRepository::fetchRankingUsers('all', 4);
            } catch (\Throwable $e) {
                error_log('[zhishifufei ssr] experts 失败: ' . $e->getMessage()); // @allow-error-log
                $experts = [];
            }
            for ($i = 0; $i < 4; $i++) {
                $u = $experts[$i] ?? null;
                if ($u) {
                    $name = $this->displayName($u);
                    $out['expert_avatar_' . $i] = $this->esc($this->firstChar($name));
                    $out['expert_name_' . $i] = $this->esc($name);
                    $out['expert_role_' . $i] = $this->esc(trim((string)($u['bio'] ?? '')) ?: '社区作者');
                    $out['expert_score_' . $i] = '★ ' . $this->num($u['score'] ?? 0) . ' 积分';
                    $out['expert_count_' . $i] = $this->num($u['post_count'] ?? 0) . ' 篇内容 · ' . $this->num($u['follower_count'] ?? 0) . ' 人关注';
                } else {
                    $out['expert_avatar_' . $i] = $i === 0 ? '林' : '';
                    $out['expert_name_' . $i] = $i === 0 ? '暂无作者' : '';
                    $out['expert_role_' . $i] = $i === 0 ? '稍后再来看看' : '';
                    $out['expert_score_' . $i] = $i === 0 ? '—' : '';
                    $out['expert_count_' . $i] = $i === 0 ? '—' : '';
                }
            }

            /* ---------- 推荐作者：/follow/suggest?limit=3 ---------- */
            try {
                $authors = FollowRepository::suggestUsers([], 3);
            } catch (\Throwable $e) {
                error_log('[zhishifufei ssr] authors 失败: ' . $e->getMessage()); // @allow-error-log
                $authors = [];
            }
            for ($i = 0; $i < 3; $i++) {
                $u = $authors[$i] ?? null;
                if ($u) {
                    $name = $this->displayName($u);
                    $out['author_avatar_' . $i] = $this->esc($this->firstChar($name));
                    $out['author_name_' . $i] = $this->esc($name);
                    $out['author_score_' . $i] = $this->num($u['follower_count'] ?? 0) . ' 粉丝';
                } else {
                    $out['author_avatar_' . $i] = $i === 0 ? '林' : '';
                    $out['author_name_' . $i] = $i === 0 ? '暂无推荐作者' : '';
                    $out['author_score_' . $i] = $i === 0 ? '—' : '';
                }
            }

            /* ---------- 营销条：JS neutralizePromo 的中性文案，SSR 起就直接写对 ---------- */
            $out['promo_tag'] = '会员专享';
            $out['promo_title'] = '开通会员，解锁全站专栏';
            $out['promo_desc'] = '会员有效期内畅读专栏与专属内容';
            $out['promo_timer'] = '会员权益 详情见会员页';

            return $out;
        }

        /**
         * 图文专栏页（/category）首屏渲染。
         * 与 site.js initCategoryPage 的口径一致：
         *   - 分类 chips：/app/categories → AppRepository::fetchActiveCategories
         *   - 6 张卡片：/posts/timeline?page=1&limit=6（游客、置顶优先、最新）
         *   - 侧栏推荐作者：/follow/suggest?limit=3
         *   - 分页：timeline 的 pagination.pages
         * 输出细粒度文本占位符，DOM 结构不动，JS 接管后 setText 同值覆盖，视觉零跳变。
         */
        private function renderCategory(int $categoryId = 0): array
        {
            $out = ['pending_class' => '', 'route' => 'category', 'key' => ''];

            /* ---------- 分类 chips（第一个 .chips，JS 会清空重建，SSR 起就填真实分类） ---------- */
            try {
                $cats = \Hublog\Core\AppRepository::fetchActiveCategories();
            } catch (\Throwable $e) {
                error_log('[zhishifufei ssr] category chips 失败: ' . $e->getMessage()); // @allow-error-log
                $cats = [];
            }
            $chips = '<span class="chip active">全部</span>';
            foreach (array_slice($cats, 0, 20) as $c) {
                $cid = (int)($c['id'] ?? 0);
                if ($cid <= 0) {
                    continue;
                }
                $chips .= '<span class="chip" data-cat-id="' . $cid . '">' . $this->esc((string)($c['name'] ?? '')) . '</span>';
            }
            $out['cat_chips'] = $chips;

            /* ---------- 6 张卡片：/category 首屏 timeline；/c/{id} 走分类口径 ---------- */
            $posts = $categoryId > 0 ? $this->categoryPosts($categoryId, 6) : $this->timelinePosts(6);
            $emojis = ['✍️', '📐', '🚀', '🌱', '🎯', '📊'];
            for ($i = 0; $i < 6; $i++) {
                $p = $posts[$i] ?? null;
                if ($p) {
                    $out['cat_title_' . $i] = $this->esc($this->titleOf($p));
                    $out['cat_avatar_' . $i] = $this->esc($this->firstChar($this->displayName($p['user'] ?? null)));
                    $out['cat_meta_' . $i] = $this->esc(
                        $this->displayName($p['user'] ?? null) . ' · ' .
                        (trim((string)($p['time_ago'] ?? '')) ?: '最新')
                    );
                    $out['cat_price_' . $i] = $this->esc($this->priceLabel($p));
                    $out['cat_link_' . $i] = !empty($p['paywall']['locked']) ? '解锁' : '阅读';
                    $cover = $this->coverOf($p);
                    $out['cat_cover_' . $i] = $cover !== ''
                        ? '<img src="' . $this->esc($cover) . '" alt="" loading="lazy">'
                        : ($emojis[$i] ?? '✍️');
                } else {
                    // 无真实内容：首卡给中性空态，其余留空由 JS 隐藏
                    $out['cat_title_' . $i] = $i === 0 ? '暂无内容' : '';
                    $out['cat_avatar_' . $i] = $i === 0 ? '?' : '';
                    $out['cat_meta_' . $i] = $i === 0 ? '暂时没有可展示的内容' : '';
                    $out['cat_price_' . $i] = $i === 0 ? '—' : '';
                    $out['cat_link_' . $i] = $i === 0 ? '返回首页' : '';
                    $out['cat_cover_' . $i] = $emojis[$i] ?? '✍️';
                }
            }

            /* ---------- 侧栏推荐作者：/follow/suggest?limit=3 ---------- */
            try {
                $authors = FollowRepository::suggestUsers([], 3);
            } catch (\Throwable $e) {
                error_log('[zhishifufei ssr] category authors 失败: ' . $e->getMessage()); // @allow-error-log
                $authors = [];
            }
            for ($i = 0; $i < 3; $i++) {
                $u = $authors[$i] ?? null;
                if ($u) {
                    $name = $this->displayName($u);
                    $out['cat_author_avatar_' . $i] = $this->esc($this->firstChar($name));
                    $out['cat_author_name_' . $i] = $this->esc($name);
                    $out['cat_author_desc_' . $i] = $this->esc(trim((string)($u['bio'] ?? '')) ?: '社区作者');
                    $out['cat_author_score_' . $i] = $this->num($u['follower_count'] ?? 0) . ' 粉丝';
                } else {
                    $out['cat_author_avatar_' . $i] = $i === 0 ? '?' : '';
                    $out['cat_author_name_' . $i] = $i === 0 ? '暂无推荐作者' : '';
                    $out['cat_author_desc_' . $i] = $i === 0 ? '稍后再来看看' : '';
                    $out['cat_author_score_' . $i] = '';
                }
            }

            return $out;
        }

        /* ==================== 其他页面首屏 ==================== */

        /** 付费问答列表：/site.js::initTopicPage 的同口径首屏 */
        private function renderTopic(): array
        {
            $out = ['pending_class' => '', 'route' => 'topic', 'key' => ''];
            $tabs = ['全部内容', '最新发布', '最多讨论', '最多浏览'];
            $html = '';
            foreach ($tabs as $i => $label) {
                $html .= '<div class="tab' . ($i === 0 ? ' active' : '') . '">' . $this->esc($label) . '</div>';
            }
            $out['topic_tabs'] = $html;

            $posts = $this->timelinePosts(12);
            $items = '';
            if (!$posts) {
                $items = '<div class="qa-item"><div class="qa-top"><div class="q-avatar">知</div><div class="q-main">'
                    . '<div class="q-title">暂无问答内容</div><div class="q-tags"></div></div></div>'
                    . '<div class="q-foot"><span>动态</span><span>—</span><span class="reward">—</span></div></div>';
            } else {
                foreach ($posts as $p) {
                    $name = $this->displayName($p['user'] ?? null);
                    $summary = mb_substr($this->plainText((string)($p['summary'] ?? $p['content'] ?? '')), 0, 30, 'UTF-8');
                    $items .= '<div class="qa-item"><div class="qa-top">'
                        . '<div class="q-avatar">' . $this->esc($this->firstChar($name)) . '</div>'
                        . '<div class="q-main"><div class="q-title">' . $this->esc($this->titleOf($p)) . '</div>'
                        . '<div class="q-tags">' . ($summary !== '' ? '<span class="tag">' . $this->esc($summary) . '</span>' : '') . '</div>'
                        . '</div></div><div class="q-foot">'
                        . '<span>' . (int)($p['comment_count'] ?? 0) . ' 条讨论</span>'
                        . '<span>' . $this->esc($this->jsTimeAgo($p['created_at'] ?? '') ?: '最新') . '</span>'
                        . '<span class="reward">' . (int)($p['view_count'] ?? 0) . ' 次浏览</span>'
                        . '</div></div>';
                }
            }
            $out['topic_items'] = $items;

            $hot = '';
            foreach ($this->popularPosts(3) as $p) {
                $hot .= '<div class="hot-q"><div class="hot-title">' . $this->esc($this->titleOf($p)) . '</div>'
                    . '<div class="hot-meta">' . $this->num($p['comment_count'] ?? 0) . ' 回答 · 热门</div></div>';
            }
            $out['topic_hot'] = $hot !== '' ? $hot : '<div class="hot-q"><div class="hot-title">暂无热门问题</div><div class="hot-meta">稍后再来看看</div></div>';
            return $out;
        }

        /** 付费问答详情：无悬赏实体，首屏直接给中性答案区，不用示例人名和价格闪一下 */
        private function renderQuestion(string $id): array
        {
            $out = ['pending_class' => '', 'route' => 'question', 'key' => ''];
            $post = null;
            $ids = preg_match('/^\d+$/', $id) ? [(int)$id] : [];
            $found = $ids ? $this->loadFormatted($ids) : [];
            $post = $found[0] ?? null;
            if (!$post) {
                $latest = $this->timelinePosts(1);
                $post = $latest[0] ?? null;
            }
            if ($post) {
                $name = $this->displayName($post['user'] ?? null);
                $body = mb_substr(preg_replace('/\s+/u', ' ', (string)($post['content'] ?? '')) ?? '', 0, 300, 'UTF-8');
                $out['q_card'] = '<div class="crumb">图文专栏 / 问答详情</div>'
                    . '<h1 class="q-title">' . $this->esc($this->titleOf($post)) . '</h1>'
                    . '<div class="q-tags"><span class="tag"></span><span class="tag"></span></div>'
                    . '<p class="q-body">' . $this->esc($body) . '</p>'
                    . '<div class="q-footer"><div class="q-author"><span class="avatar-sm">' . $this->esc($this->firstChar($name)) . '</span>'
                    . '<span>' . $this->esc($name) . '</span></div>'
                    . '<span>' . $this->esc($this->jsTimeAgo($post['created_at'] ?? '') ?: '最新') . '</span>'
                    . '<span>' . $this->num($post['comment_count'] ?? 0) . ' 条讨论</span>'
                    . '<span class="reward-pill">' . $this->num($post['view_count'] ?? 0) . ' 次浏览</span></div>';
            } else {
                $out['q_card'] = '<div class="crumb">图文专栏 / 问答详情</div>'
                    . '<h1 class="q-title">暂无问答内容</h1>'
                    . '<div class="q-tags"><span class="tag"></span><span class="tag"></span></div>'
                    . '<p class="q-body">当前没有可展示的问题，可到图文专栏浏览真实内容。</p>'
                    . '<div class="q-footer"><div class="q-author"><span class="avatar-sm">知</span><span>—</span></div>'
                    . '<span>—</span><span>—</span><span class="reward-pill">—</span></div>';
            }
            $out['q_answer'] = '<div class="section-title">回答（该问答业务暂未开放）</div>'
                . '<div class="answer accepted" style="display:none"><div class="accept-badge">✓ 已被提问者采纳</div>'
                . '<div class="a-head"><div class="avatar-lg"></div><div class="a-author"><div class="a-name"></div><div class="a-desc"></div></div>'
                . '<div class="a-score"></div></div><div class="a-body"></div><div class="a-foot"></div></div>';
            $out['q_follow'] = '<h3>还有没讲透的？可以继续付费追问</h3>'
                . '<p>围绕本回答继续提问，答主会针对你的具体情况补充建议；追问内容仅提问者与答主可见。</p>'
                . '<div class="follow-row"><button class="btn-follow">发起付费追问</button>'
                . '<span class="follow-price">付费追问暂未开放</span></div>';
            $out['q_related'] = '<div class="side-title">相关问题</div>'
                . '<div class="related-q"><div class="rq-title">暂无相关问题</div><div class="rq-meta">稍后再来看看</div></div>'
                . '<div class="related-q" style="display:none"><div class="rq-title"></div><div class="rq-meta"></div></div>'
                . '<div class="related-q" style="display:none"><div class="rq-title"></div><div class="rq-meta"></div></div>';
            return $out;
        }

        /** 专栏详情：公开接口无法取到真实专栏，首屏直接给 JS 最终的中性态 */
        private function renderColumn(): array
        {
            return [
                'pending_class' => '', 'route' => 'column', 'key' => '',
                'col_head' => '<div class="intro-head"><div class="cover-big">✍️</div><div class="intro-info">'
                    . '<div class="intro-tags"></div><h1 class="intro-title">专栏详情</h1>'
                    . '<p class="intro-desc">当前为演示专栏，暂未开放订阅。可前往图文专栏浏览真实内容。</p>'
                    . '<div class="intro-stats"><div class="stat"><div class="stat-num">—</div><div class="stat-label">连载章节</div></div>'
                    . '<div class="stat"><div class="stat-num">—</div><div class="stat-label">付费学员</div></div>'
                    . '<div class="stat"><div class="stat-num">—</div><div class="stat-label">学员评分</div></div>'
                    . '<div class="stat"><div class="stat-num">—</div><div class="stat-label">更新频率</div></div></div>'
                    . '</div></div>',
                'col_outline' => '<div class="outline-item"><div class="chapter-main">'
                    . '<div class="chapter-name">暂无公开目录</div><div class="chapter-meta">前往图文专栏查看真实内容</div>'
                    . '</div></div>',
                'col_author' => '<div class="author-box"><div class="avatar-lg"></div><div class="author-meta">'
                    . '<div class="author-name">—</div><div class="author-desc">暂无专栏作者信息</div></div>'
                    . '<button class="btn-follow">关注作者</button></div>',
                'col_reviews' => '<div class="block-title">学员评价（0）</div><div class="review" style="display:none"></div><div class="review" style="display:none"></div>',
                'col_buy' => '<div class="price-row"><span class="price-now">—</span><span class="price-old" style="display:none">¥59</span></div>'
                    . '<div class="price-note">订阅功能需站点开通付费专栏后可用</div><div class="buy-benefits">'
                    . '<div class="b-buy" style="display:none"></div><div class="b-buy" style="display:none"></div>'
                    . '<div class="b-buy" style="display:none"></div><div class="b-buy" style="display:none"></div></div>'
                    . '<button class="buy-btn">浏览真实内容</button><button class="ghost-btn">先试读免费章节</button>',
            ];
        }

        /** 专家咨询页：套餐是静态营销信息，相关阅读直出真实帖子 */
        private function renderConsult(): array
        {
            $feed = '';
            foreach ($this->timelinePosts(6) as $p) {
                $cover = $this->coverOf($p);
                $title = $this->esc($this->titleOf($p));
                $feed .= '<div class="feed-card"><div class="feed-cover">'
                    . ($cover !== '' ? '<img src="' . $this->esc($cover) . '" alt="" loading="lazy">' : '<span>✦</span>')
                    . '</div><div class="feed-body"><div class="feed-title">' . $title . '</div>'
                    . '<div class="feed-meta">' . $this->esc($this->displayName($p['user'] ?? null))
                    . ' · ' . $this->num($p['view_count'] ?? 0) . ' 浏览</div></div></div>';
            }
            return [
                'pending_class' => '', 'route' => 'consult', 'key' => '',
                'consult_feed' => $feed !== '' ? $feed : '<div class="feed-empty">暂无可展示的内容</div>',
            ];
        }

        /** 会员套餐页：价格是公开营销信息，与 /site/config 同源 */
        private function renderWallet(): array
        {
            $out = ['pending_class' => '', 'route' => 'wallet', 'key' => ''];
            try {
                $settings = Cache::remember('site_settings', function () {
                    $rows = SettingsRepository::fetchKeyValueRows();
                    $map = [];
                    foreach ($rows as $row) { $map[$row['key']] = $row['value']; }
                    return $map;
                }, 300);
                $plans = [
                    ['days' => 30, 'price' => (float)($settings['vip_price_1'] ?? 20)],
                    ['days' => 90, 'price' => (float)($settings['vip_price_2'] ?? 50)],
                    ['days' => 365, 'price' => (float)($settings['vip_price_3'] ?? 180)],
                ];
                // 价格金额来自后台真实配置（权威），价格符号来自主题外观设置：
                // 只换展示符号，不动金额，杜绝「展示价≠扣费价」。
                $symbol = trim((string)($this->themeOpts['price_symbol'] ?? '¥'));
                if ($symbol === '' || mb_strlen($symbol) > 4) $symbol = '¥';
                foreach ($plans as $i => $sp) {
                    $out['wallet_name_' . $i] = $sp['days'] >= 365 ? '年度会员' : ($sp['days'] >= 90 ? '季度会员' : '月度会员');
                    $out['wallet_cycle_' . $i] = $sp['days'] . ' 天有效期';
                    $out['wallet_price_' . $i] = $symbol . number_format($sp['price'], 0, '.', '');
                }
            } catch (\Throwable $e) {
                error_log('[zhishifufei ssr] 会员价格失败: ' . $e->getMessage()); // @allow-error-log
            }
            return $out;
        }

        /** 发布页：分类下拉与标签直出真实分类，不再先显示设计稿示例名 */
        private function renderWrite(): array
        {
            $out = ['pending_class' => '', 'route' => 'write', 'key' => '', 'write_options' => '<option>暂无分类</option>', 'write_pills' => ''];
            try {
                $cats = AppRepository::fetchActiveCategories();
            } catch (\Throwable $e) { $cats = []; }
            if ($cats) {
                $opts = '';
                $pills = '';
                foreach (array_slice($cats, 0, 8) as $i => $c) {
                    $name = $this->esc((string)($c['name'] ?? ''));
                    $opts .= '<option value="' . (int)($c['id'] ?? 0) . '">' . $name . '</option>';
                    $pills .= '<span class="pill' . ($i === 0 ? ' active' : '') . '">' . $name . '</span>';
                }
                $out['write_options'] = $opts;
                $out['write_pills'] = $pills;
            }
            return $out;
        }

        /** 搜索页：与 /api/search 同查询、与 site.js 同渲染，首帧即真实结果 */
        private function renderSearch(string $q): array
        {
            $out = ['pending_class' => '', 'route' => 'search', 'key' => ''];
            $q = trim($q);
            if (mb_strlen($q) > 100) $q = mb_substr($q, 0, 100, 'UTF-8');
            $q = preg_replace('/[\x00-\x1F\x7F]/u', '', $q) ?? '';
            $out['search_query'] = $this->esc($q);
            if ($q === '') {
                $out['search_summary'] = '请输入关键词，搜索专栏、文章或作者';
                $out['search_results'] = '';
                $out['search_count_0'] = '0';
                return $out;
            }
            try {
                [$visWhere, $visParams] = VisibilityPolicy::where(0);
                $useFulltext = mb_strlen($q) >= 2 && SearchRepository::countFulltextIndexes() > 0;
                $ids = SearchRepository::fetchPostIds($q, 0, 'all', 'all', 0, 0, 20, $useFulltext, $visWhere, $visParams);
                $postIds = array_values(array_column($ids, 'id'));
                $list = [];
                if ($postIds) {
                    $rows = SearchRepository::fetchPostsByIds($postIds, $visWhere, $visParams);
                    [$likesMap, $commentsMap, $blockedSet] = PostRepository::fetchBatchMeta($postIds, 0);
                    foreach ($rows as $row) {
                        $id = (int)$row['id'];
                        $list[] = PostFormatter::formatPostBatch($row, 0, $likesMap[$id] ?? [], $commentsMap[$id] ?? [], $blockedSet);
                    }
                }
            } catch (\Throwable $e) {
                error_log('[zhishifufei ssr] 搜索失败: ' . $e->getMessage()); // @allow-error-log
                $list = [];
            }
            if (!$list) {
                $out['search_summary'] = '未找到与「' . $this->esc($q) . '」相关的内容';
                $out['search_results'] = '';
                $out['search_count_0'] = '0';
                return $out;
            }
            $out['search_summary'] = '找到与 “<b>' . $this->esc($q) . '</b>” 相关的内容共 <b class="zf-sum-count">' . count($list) . '</b> 条';
            $out['search_count_0'] = (string)count($list);
            $covers = ['rc1' => '✍️', 'rc2' => '💬', 'rc3' => '🚀'];
            $classes = ['rc1', 'rc2', 'rc3'];
            $html = '';
            foreach ($list as $i => $p) {
                $title = $this->highlight($this->searchTitleOf($p), $q);
                $desc = mb_substr($this->plainText((string)($p['summary'] ?? $p['content'] ?? '')), 0, 90, 'UTF-8');
                $cls = $classes[$i % 3];
                $html .= '<div class="result"><div class="r-cover ' . $cls . '">' . $covers[$cls] . '</div>'
                    . '<div class="r-body"><span class="r-type">内容</span>'
                    . '<div class="r-title">' . $title . '</div><div class="r-desc">' . $this->esc($desc) . '</div>'
                    . '<div class="r-meta"><span>' . $this->esc($this->displayName($p['user'] ?? null)) . '</span>'
                    . '<span>' . $this->esc($this->jsTimeAgo($p['created_at'] ?? '') ?: '最新') . '</span></div>'
                    . '<div class="r-price" style="display:none"></div><div class="r-author" style="display:none"></div>'
                    . '</div></div>';
            }
            $out['search_results'] = $html;
            return $out;
        }

        /** 作者主页：与 /user/profile、/posts/timeline?username、/user/comments 同源 */
        private function renderAuthor(string $username): array
        {
            $out = ['pending_class' => '', 'route' => 'author', 'key' => ''];
            $isSystem = static function (array $u): bool {
                return (bool)preg_match('/系统|通知|管理员|admin/i', (string)($u['nickname'] ?? '') . ' ' . (string)($u['username'] ?? ''));
            };
            if ($username === '') {
                try {
                    foreach (FollowRepository::suggestUsers([], 10) as $u) {
                        if (!$isSystem($u) && !empty($u['username'])) { $username = (string)$u['username']; break; }
                    }
                } catch (\Throwable $e) {}
                if ($username === '') {
                    try {
                        foreach (AdminRepository::fetchRankingUsers('all', 10) as $u) {
                            if (!$isSystem($u) && !empty($u['username'])) { $username = (string)$u['username']; break; }
                        }
                    } catch (\Throwable $e) {}
                }
            }
            $user = null;
            $stats = [];
            if ($username !== '') {
                try {
                    $profile = UserRepository::findProfileByUsername($username);
                    if ($profile) {
                        $user = $profile;
                        $uid = (int)$profile['id'];
                        $stats = [
                            'posts' => UserRepository::countUserPosts($uid),
                            'comments' => UserRepository::countCommentsByUser($uid),
                            'comments_received' => UserRepository::countCommentsReceived($uid),
                            'followers' => UserRepository::countFollowers($uid),
                            'likes_received' => UserRepository::countLikesReceived($uid),
                        ];
                    }
                } catch (\Throwable $e) {
                    error_log('[zhishifufei ssr] 作者资料失败: ' . $e->getMessage()); // @allow-error-log
                }
            }
            if (!$user) {
                $out['author_avatar'] = '知';
                $out['author_name'] = '暂无作者信息';
                $out['author_badge'] = '';
                $out['author_desc'] = '当前没有可展示的作者，请稍后再来。';
                for ($i = 0; $i < 4; $i++) { $out['author_stat_num_' . $i] = '—'; $out['author_stat_label_' . $i] = ['内容', '获评', '粉丝', '获赞'][$i]; }
                $out['author_tab_1'] = '回答';
                $out['author_actions'] = '<button class="btn-follow" style="display:none">＋ 关注</button>'
                    . '<button class="btn-consult" style="display:none">预约咨询</button>';
                $out['author_cards'] = '<div class="card"><div class="cover c1">✍️</div><div class="body">'
                    . '<div class="title">暂无内容</div><div class="meta"><span>该作者还没有发布内容</span></div>'
                    . '<div class="footer"><span class="price">—</span><span>—</span></div></div></div>'
                    . '<div class="card" style="display:none"></div><div class="card" style="display:none"></div>';
                $out['author_answers'] = '<div class="a-item"><div class="a-q">暂无回答</div>'
                    . '<div class="a-text">该作者还没有公开回答</div><div class="a-meta">—</div></div>'
                    . '<div class="a-item" style="display:none"></div>';
                return $out;
            }
            $name = $this->displayName($user);
            $out['author_avatar'] = $this->esc($this->firstChar($name));
            $out['author_name'] = $this->esc($name);
            $out['author_badge'] = $this->esc(!empty($user['realname_verified']) ? '认证作者' : ((int)($user['vip_level'] ?? 0) > 0 ? 'VIP ' . (int)$user['vip_level'] : '社区作者'));
            $out['author_desc'] = $this->esc(trim((string)($user['bio'] ?? '')) ?: '这位作者还没有填写简介');
            $real = [
                [$stats['posts'] ?? 0, '内容'],
                [$stats['comments_received'] ?? $stats['comments'] ?? 0, '获评'],
                [$stats['followers'] ?? 0, '粉丝'],
                [$stats['likes_received'] ?? 0, '获赞'],
            ];
            foreach ($real as $i => [$v, $label]) {
                $out['author_stat_num_' . $i] = $this->esc($this->num($v));
                $out['author_stat_label_' . $i] = $label;
            }
            $out['author_tab_1'] = '回答（' . (int)($stats['comments'] ?? 0) . '）';
            $out['author_actions'] = '<button class="btn-follow">＋ 关注</button><button class="btn-consult" style="display:none">预约咨询</button>';

            $ids = $this->queryIds(
                "SELECT p.id FROM posts p WHERE p.status = 1 AND p.user_id = ? AND " . VisibilityPolicy::where(0)[0]
                    . " ORDER BY p.is_pinned DESC, p.pinned_at DESC, p.created_at DESC LIMIT 3",
                array_merge([(int)$user['id']], VisibilityPolicy::where(0)[1])
            );
            $posts = $this->loadFormatted($ids);
            $covers = ['c1' => '✍️', 'c2' => '📮', 'c3' => '🗂️'];
            $classes = ['c1', 'c2', 'c3'];
            $cards = '';
            if (!$posts) {
                $cards = '<div class="card"><div class="cover c1">✍️</div><div class="body">'
                    . '<div class="title">暂无内容</div><div class="meta"><span>该作者还没有发布内容</span></div>'
                    . '<div class="footer"><span class="price">—</span><span>—</span></div></div></div>'
                    . '<div class="card" style="display:none"></div><div class="card" style="display:none"></div>';
            } else {
                foreach ($posts as $i => $p) {
                    $cls = $classes[$i % 3];
                    $cards .= '<div class="card" data-href="' . $this->esc($this->pageHref('/p/' . (int)($p['id'] ?? 0))) . '">'
                        . '<div class="cover ' . $cls . '">' . $covers[$cls] . '</div><div class="body">'
                        . '<div class="title">' . $this->esc(trim((string)($p['title'] ?? '')) ?: '（无标题）') . '</div>'
                        . '<div class="meta"><span>' . $this->esc((trim((string)($p['category_name'] ?? '')) ?: '内容') . ' · ' . ($this->jsTimeAgo($p['created_at'] ?? '') ?: '最新')) . '</span></div>'
                        . '<div class="footer"><span class="price">' . $this->esc($this->priceLabel($p)) . '</span>'
                        . '<span>' . $this->num($p['view_count'] ?? 0) . ' 浏览</span></div></div></div>';
                }
                for ($i = count($posts); $i < 3; $i++) { $cards .= '<div class="card" style="display:none"></div>'; }
            }
            $out['author_cards'] = $cards;

            $comments = [];
            try {
                $rows = UserRepository::fetchUserComments((int)$user['id'], 2, 0);
                $postIds = array_values(array_unique(array_map(static fn($r) => (int)$r['post_id'], $rows)));
                $titles = [];
                if ($postIds) {
                    foreach (PostRepository::fetchByIds($postIds, 0) as $p) { $titles[(int)$p['id']] = (string)($p['title'] ?? ''); }
                }
                foreach ($rows as $r) {
                    $comments[] = [
                        'content' => (string)($r['content'] ?? ''),
                        'created_at' => (string)($r['created_at'] ?? ''),
                        'post_id' => (int)($r['post_id'] ?? 0),
                        'post_title' => $titles[(int)($r['post_id'] ?? 0)] ?? '',
                    ];
                }
            } catch (\Throwable $e) {}
            $answers = '';
            if (!$comments) {
                $answers = '<div class="a-item"><div class="a-q">暂无回答</div><div class="a-text">该作者还没有公开回答</div><div class="a-meta">—</div></div>'
                    . '<div class="a-item" style="display:none"></div>';
            } else {
                foreach ($comments as $c) {
                    $answers .= '<div class="a-item"' . (!empty($c['post_id']) ? ' data-href="' . $this->esc($this->pageHref('/p/' . $c['post_id'])) . '"' : '') . '>'
                        . '<div class="a-q">' . $this->esc($c['post_title'] !== '' ? ('回复：' . $c['post_title']) : '回答') . '</div>'
                        . '<div class="a-text">' . $this->esc(mb_substr(preg_replace('/\s+/', ' ', $c['content']) ?? '', 0, 160, 'UTF-8')) . '</div>'
                        . '<div class="a-meta">' . $this->esc($this->jsTimeAgo($c['created_at']) ?: '最新') . '</div></div>';
                }
                for ($i = count($comments); $i < 2; $i++) { $answers .= '<div class="a-item" style="display:none"></div>'; }
            }
            $out['author_answers'] = $answers;
            return $out;
        }

        /** 登录页品牌数据：/site/stats 同源，JS 接管后同值覆盖 */
        private function renderLogin(): array
        {
            $out = ['pending_class' => '', 'route' => 'login', 'key' => '', 'login_stats' => '<span><b>0</b>篇内容</span><span><b>0</b>位作者</span><span><b>0</b>条讨论</span>'];
            try {
                $out['login_stats'] = '<span><b>' . $this->jsFmt(AdminRepository::countActivePosts()) . '</b>篇内容</span>'
                    . '<span><b>' . $this->jsFmt(AdminRepository::countActiveUsers()) . '</b>位作者</span>'
                    . '<span><b>' . $this->jsFmt(AdminRepository::countAllComments()) . '</b>条讨论</span>';
            } catch (\Throwable $e) {
                error_log('[zhishifufei ssr] 登录页统计失败: ' . $e->getMessage()); // @allow-error-log
            }
            return $out;
        }

        /** 协议页：/app/agreements 同源三级回退，首屏不再显示「加载中…」 */
        private function renderAgreement(string $type): array
        {
            $types = ['user' => '用户协议', 'privacy' => '隐私政策', 'realname' => '实名认证服务协议'];
            $type = isset($types[$type]) ? $type : 'user';
            $out = ['pending_class' => '', 'route' => 'agreement', 'key' => '', 'agreement_title' => $types[$type], 'agreement_meta' => '', 'agreement_body' => ''];
            try {
                $settings = Cache::remember('site_settings', function () {
                    $rows = SettingsRepository::fetchKeyValueRows();
                    $map = [];
                    foreach ($rows as $row) { $map[$row['key']] = $row['value']; }
                    return $map;
                }, 300);
                $key = 'agreement_' . $type . '_text';
                $text = (string)($settings[$key] ?? '');
                if ($text === '') $text = AgreementTexts::get($type);
                PageRepository::seedAgreements([$type => $text]);
                $resolved = PageRepository::resolveAgreement($type, $settings);
                $out['agreement_body'] = $this->renderAgreementContent((string)($resolved['content'] ?? ''));
                $at = (string)($resolved['updated_at'] ?? '');
                $out['agreement_meta'] = $at !== '' ? '更新日期：' . substr($at, 0, 10) : '';
            } catch (\Throwable $e) {
                error_log('[zhishifufei ssr] 协议正文失败: ' . $e->getMessage()); // @allow-error-log
                $out['agreement_body'] = '<p>协议内容加载失败，请稍后重试。</p>';
            }
            $tabs = '';
            foreach ($types as $k => $label) {
                $tabs .= '<a class="ag-tab' . ($k === $type ? ' active' : '') . '" href="'
                    . $this->esc($this->pageHref('/agreement?type=' . $k)) . '">' . $this->esc($label) . '</a>';
            }
            $out['agreement_tabs'] = $tabs;
            return $out;
        }

        /** 与 agreement.js::renderContent 同分段规则 */
        private function renderAgreementContent(string $text): string
        {
            $lines = preg_split('/\r\n?/', $text) ?: [];
            $out = '';
            $paras = [];
            $flush = function () use (&$paras, &$out): void {
                if (!$paras) return;
                $block = trim(implode("\n", $paras));
                $paras = [];
                if ($block !== '') $out .= '<p>' . $this->esc($block) . '</p>';
            };
            foreach ($lines as $i => $line) {
                $t = trim($line);
                if ($i < 4 && ($i === 0 || preg_match('/^生效日期|^最近更新/u', $t))) {
                    $flush();
                    $cls = $i === 0 ? 'ag-lead' : 'ag-meta-line';
                    $out .= '<p class="' . $cls . '">' . $this->esc($t) . '</p>';
                    continue;
                }
                if ($t === '') { $flush(); continue; }
                if (preg_match('/^[一二三四五六七八九十]+、/u', $t)) {
                    $flush();
                    $out .= '<p class="ag-section">' . $this->esc($t) . '</p>';
                    continue;
                }
                $paras[] = $line;
            }
            $flush();
            return $out;
        }

        /** 与 login.js::fmt 同口径 */
        private function jsFmt($v): string
        {
            $n = (float)($v ?: 0);
            if ($n < 10000) return (string)(int)$n;
            $s = number_format($n / 10000, 1, '.', '');
            return (preg_replace('/\.0$/', '', $s) ?? $s) . '万';
        }

        /** /u/{username} 复用个人中心模板：游客首屏即中性态，不等 /auth/me */
        private function renderUserCenter(): array
        {
            return [
                'pending_class' => '', 'route' => 'user', 'key' => '',
                'user_card' => '<div class="u-avatar">我</div><div><div class="u-name">我的账户</div><div class="u-level">普通会员</div></div>',
                'user_badge_0' => '<span class="menu-badge" style="display:none"></span>',
                'user_badge_1' => '<span class="menu-badge" style="display:none"></span>',
                'user_mp_name' => '登录后可查看会员权益',
                'user_stats' => '<div class="stat-card"><div class="stat-num">—</div><div class="stat-label">已购专栏</div></div>'
                    . '<div class="stat-card"><div class="stat-num">—</div><div class="stat-label">进行中咨询</div></div>'
                    . '<div class="stat-card"><div class="stat-num">—</div><div class="stat-label">收藏内容</div></div>'
                    . '<div class="stat-card"><div class="stat-num">—</div><div class="stat-label">我的笔记</div></div>',
                'user_bought' => '<div class="bought"><div class="b-cover">✍️</div><div class="b-info">'
                    . '<div class="b-title">暂无已购内容</div><div class="b-meta">登录后查看你的订阅与解锁记录</div></div>'
                    . '<div class="b-status">去逛逛</div></div><div class="bought" style="display:none"></div>',
                'user_orders' => '<tr><td colspan="5">暂无订单记录</td></tr>',
            ];
        }

        /** 收藏/粉丝/关注/置顶/消息/积分等壳页：游客首屏直接是登录引导 */
        private function renderShell(): array
        {
            return [
                'pending_class' => '', 'route' => 'shell', 'key' => '',
                'shell_content' => '<div class="shell-card"><div class="shell-badge">知行专栏</div>'
                    . '<div class="shell-title">请先登录</div><div class="shell-desc">登录后即可查看该列表。</div>'
                    . '<a class="shell-link" href="' . $this->esc($this->pageHref('/login')) . '">去登录 ›</a></div>',
            ];
        }

        /** 文章详情：标题、正文、目录、付费墙、评论、相关推荐全部首屏直出 */
        private function renderPost(int $postId): array
        {
            $out = ['pending_class' => '', 'route' => 'post', 'key' => ''];
            try {
                [$visWhere, $visParams] = VisibilityPolicy::where(0);
                $sql = "SELECT p.*, u.nickname, u.username, u.avatar FROM posts p LEFT JOIN users u ON u.id = p.user_id"
                    . " WHERE p.id = ? AND p.status = 1 AND {$visWhere} LIMIT 1";
                $row = Database::fetchOne($sql, array_merge([$postId], $visParams));
                if (!$row || !VisibilityPolicy::canView($row, 0)) return $this->renderPostEmpty();
                $paywall = ContentPayService::paywallForSeo($row);
                if (!empty($paywall['locked'])) {
                    $row['content'] = ContentPayService::preview((string)($row['content'] ?? ''), (int)($paywall['preview_ratio'] ?? 30));
                    $row['images'] = '';
                }
                $post = PostFormatter::formatPostSingle($row, 0);
            } catch (\Throwable $e) {
                error_log('[zhishifufei ssr] 文章详情失败: ' . $e->getMessage()); // @allow-error-log
                return $this->renderPostEmpty();
            }
            $name = $this->displayName($post['user'] ?? null);
            $out['post_crumb'] = '图文专栏 / 文章详情';
            $out['post_title'] = $this->esc($this->titleOf($post));
            $out['post_meta'] = '<span class="avatar-sm">' . $this->esc($this->firstChar($name)) . '</span>'
                . '<span>' . $this->esc($name) . '</span><span>·</span>'
                . '<span>' . $this->esc($this->jsTimeAgo($post['created_at'] ?? '') ?: '最新') . '</span>';
            $body = $this->renderMarkdown((string)($post['content'] ?? ''));
            $out['post_body'] = $body;
            $out['post_toc_hidden'] = '';
            $out['post_toc'] = '';
            if (preg_match_all('/<h[34][^>]*>(.*?)<\/h[34]>/us', $body, $mm)) {
                $items = '';
                foreach ($mm[1] as $i => $inner) {
                    $label = trim(html_entity_decode(strip_tags($inner), ENT_QUOTES, 'UTF-8'));
                    $label = preg_replace('/^\d+[.、·\s]+/u', '', $label) ?? $label;
                    $short = mb_strlen($label, 'UTF-8') > 16 ? mb_substr($label, 0, 15, 'UTF-8') . '…' : $label;
                    $items .= '<div class="toc-item' . ($i === 0 ? ' current' : '') . '" data-target="toc-sec-' . $i . '">'
                        . $this->esc(str_pad((string)($i + 1), 2, '0', STR_PAD_LEFT) . ' · ' . $short) . '</div>';
                }
                if (!empty($paywall['locked'])) {
                    $items .= '<div class="toc-item locked">' . $this->esc(str_pad((string)(count($mm[1]) + 1), 2, '0', STR_PAD_LEFT) . ' · 订阅后解锁完整内容') . '</div>';
                }
                $out['post_toc'] = $items;
            } else {
                $out['post_toc_hidden'] = ' style="display:none"';
            }
            if (!empty($paywall['locked'])) {
                $price = (string)($paywall['price'] ?? 0);
                $out['post_mask_hidden'] = '';
                $out['post_mask'] = '<h2>后续内容已付费解锁</h2><p>本章剩余部分及专栏全部章节，订阅后即可完整阅读；已订阅会员可直接查看。</p>'
                    . '<div class="pay-row"><span class="pay-price">¥' . $this->esc($price) . '</span>'
                    . '<button class="btn-pay">解锁全文 ¥' . $this->esc($price) . '</button>'
                    . '<button class="btn-outline" style="display:none">单篇解锁</button></div>'
                    . '<div class="mask-hint">订阅后含后续更新 · 已购内容永久可见</div>';
            } else {
                $out['post_mask_hidden'] = ' style="display:none"';
                $out['post_mask'] = '';
            }
            $comments = is_array($post['comments'] ?? null) ? $post['comments'] : [];
            $commentHtml = '';
            foreach ($comments as $c) {
                $cn = $this->displayName($c['user'] ?? null);
                $commentHtml .= '<div class="comment"><div class="c-avatar">' . $this->esc($this->firstChar($cn)) . '</div>'
                    . '<div class="c-body"><div class="c-head"><span class="c-name">' . $this->esc($cn) . '</span>'
                    . '<span class="c-time">' . $this->esc($this->jsTimeAgo($c['created_at'] ?? '') ?: '最新') . '</span></div>'
                    . '<div class="c-text">' . $this->esc((string)($c['content'] ?? '')) . '</div></div></div>';
            }
            $out['post_comments'] = '<div class="comment-title">评论与答疑（' . count($comments) . '）</div>'
                . '<form class="comment-compose" id="commentCompose"><textarea class="comment-input" maxlength="1000" placeholder="写下你的看法或提问…" aria-label="发表评论"></textarea>'
                . '<div class="comment-compose-bar"><span class="comment-hint">支持提问与讨论，请勿发布违规内容</span>'
                . '<button type="submit" class="comment-submit">发表评论</button></div></form>' . $commentHtml;
            $out['post_related'] = $this->renderPostRelated($postId, $post);
            return $out;
        }

        private function renderPostEmpty(): array
        {
            return [
                'pending_class' => '', 'route' => 'post', 'key' => '',
                'post_crumb' => '图文专栏 / 文章详情', 'post_title' => '暂无文章内容',
                'post_meta' => '', 'post_body' => '<p>当前没有可展示的文章，请从图文专栏选择内容阅读。</p>',
                'post_toc_hidden' => ' style="display:none"', 'post_toc' => '',
                'post_mask_hidden' => ' style="display:none"', 'post_mask' => '',
                'post_comments' => '<div class="comment-title">评论与答疑（0）</div>'
                    . '<form class="comment-compose" id="commentCompose"><textarea class="comment-input" maxlength="1000" placeholder="写下你的看法或提问…" aria-label="发表评论"></textarea>'
                    . '<div class="comment-compose-bar"><span class="comment-hint">支持提问与讨论，请勿发布违规内容</span>'
                    . '<button type="submit" class="comment-submit">发表评论</button></div></form>',
                'post_related' => '<div class="side-card"><div class="side-title">相关阅读</div><div class="related">'
                    . '<div class="rel-item"><div class="rel-cover">✍️</div><div class="rel-info"><div class="rel-title">暂无相关推荐</div><div class="rel-meta">—</div></div></div>'
                    . '</div></div><div class="side-card"><div class="side-title">作者其他内容</div><div class="related">'
                    . '<div class="rel-item"><div class="rel-cover">✍️</div><div class="rel-info"><div class="rel-title">暂无相关推荐</div><div class="rel-meta">—</div></div></div></div></div>',
            ];
        }

        /** 详情页右栏：同分类优先 + 同作者，DOM 与 site.js::bindRelated 一致 */
        private function renderPostRelated(int $postId, array $post): string
        {
            $pool = array_values(array_filter($this->timelinePosts(12), static fn($p) => (int)($p['id'] ?? 0) !== $postId));
            if (!$pool) return $this->renderPostEmpty()['post_related'];
            $catId = (int)($post['category_id'] ?? 0);
            $sameCat = $catId > 0 ? array_values(array_filter($pool, static fn($p) => (int)($p['category_id'] ?? 0) === $catId)) : [];
            $rel = array_slice(array_merge($sameCat, array_values(array_filter($pool, static fn($p) => !in_array($p['id'], array_column($sameCat, 'id'), true)))), 0, 3);
            $author = $this->displayName($post['user'] ?? null);
            $sameAuthor = array_values(array_filter($pool, fn($p) => $this->displayName($p['user'] ?? null) === $author));
            $second = $sameAuthor ? array_slice($sameAuthor, 0, 3) : array_slice($pool, 0, 2);
            $render = function (array $list, array $covers) use (&$render): string {
                $html = '';
                foreach ($list as $i => $p) {
                    $cover = $this->coverOf($p);
                    $html .= '<div class="rel-item" data-href="' . $this->esc($this->pageHref('/p/' . (int)($p['id'] ?? 0))) . '">'
                        . '<div class="rel-cover">' . ($cover !== '' ? '<img src="' . $this->esc($cover) . '" alt="" loading="lazy">' : $this->esc($covers[$i % count($covers)])) . '</div>'
                        . '<div class="rel-info"><div class="rel-title">' . $this->esc($this->titleOf($p)) . '</div>'
                        . '<div class="rel-meta">' . $this->esc($this->displayName($p['user'] ?? null)) . ' · ' . $this->num($p['view_count'] ?? 0) . ' 浏览</div>'
                        . '</div></div>';
                }
                return $html;
            };
            return '<div class="side-card"><div class="side-title">相关阅读</div><div class="related">'
                . $render($rel, ['📐', '🎯', '🚀']) . '</div></div>'
                . '<div class="side-card"><div class="side-title">作者其他内容</div><div class="related">'
                . $render($second, ['✍️', '📚', '💡']) . '</div></div>';
        }

        /* ==================== 渲染辅助 ==================== */

        /** 与 site.js::timeAgo 同口径（超过 30 天回退日期串） */
        private function jsTimeAgo($value): string
        {
            $raw = trim((string)($value ?? ''));
            if ($raw === '') return '';
            $ts = strtotime(str_replace('-', '/', $raw));
            if (!$ts) return '';
            $d = time() - $ts;
            if ($d < 60) return '刚刚';
            if ($d < 3600) return floor($d / 60) . ' 分钟前';
            if ($d < 86400) return floor($d / 3600) . ' 小时前';
            if ($d < 86400 * 30) return floor($d / 86400) . ' 天前';
            return substr($raw, 0, 10);
        }

        private function safeUrl(string $raw): string
        {
            $raw = trim(str_replace('&amp;', '&', $raw));
            if ($raw === '') return '';
            return preg_match('#^(/|\./|\.\./|//|https?://)#i', $raw) ? $raw : '';
        }

        /** 与 site.js::renderSafeMarkdown 同白名单，首屏就是 JS 接管后的正文 */
        private function renderMarkdown(string $src): string
        {
            $lines = preg_split('/\r\n?/', $src) ?: [];
            $images = [];
            $stash = function (string $alt, string $url) use (&$images): string {
                $safe = $this->safeUrl($url);
                if ($safe === '') return '';
                $images[] = ['alt' => $alt, 'url' => $safe];
                return "\0IMG" . (count($images) - 1) . "\0";
            };
            $extract = static function (string $line) use ($stash): string {
                $line = preg_replace_callback('/!\[([^\]]*)\]\(\s*<?([^)\s>]+)>?[^)]*\)/u',
                    static fn($m) => $stash((string)$m[1], (string)$m[2]), $line) ?? $line;
                return preg_replace_callback('/<img\b[^>]*?\bsrc\s*=\s*["\']([^"\']+)["\'][^>]*>/iu',
                    static fn($m) => $stash('', (string)$m[1]), $line) ?? $line;
            };
            $inline = function (string $s): string {
                $s = $this->esc($s);
                $s = preg_replace('/\*\*([^*]+)\*\*/u', '<strong>$1</strong>', $s) ?? $s;
                $s = preg_replace('/(^|[^*])\*([^*]+)\*/u', '$1<em>$2</em>', $s) ?? $s;
                return preg_replace('/`([^`]+)`/u', '<code>$1</code>', $s) ?? $s;
            };
            $out = [];
            $inList = false;
            foreach ($lines as $raw) {
                $line = $extract(rtrim($raw, " \t"));
                if (preg_match('/^\s*(\0IMG\d+\0\s*)+$/', $line)) {
                    if ($inList) { $out[] = '</ul>'; $inList = false; }
                    $figures = '';
                    foreach (explode("\0", $line) as $tok) {
                        if (!preg_match('/^IMG(\d+)$/', $tok, $m)) continue;
                        $im = $images[(int)$m[1]];
                        $figures .= '<figure><img src="' . $this->esc($im['url']) . '" alt="' . $this->esc($im['alt']) . '" loading="lazy"></figure>';
                    }
                    $out[] = $figures;
                    continue;
                }
                if (preg_match('/^(#{1,6})\s+(.*)$/u', $line, $m)) {
                    if ($inList) { $out[] = '</ul>'; $inList = false; }
                    $lv = min(strlen($m[1]) + 1, 6);
                    $out[] = '<h' . $lv . '>' . $inline($m[2]) . '</h' . $lv . '>';
                } elseif (preg_match('/^\s*[-*+]\s+(.*)$/u', $line, $m)) {
                    if (!$inList) { $out[] = '<ul>'; $inList = true; }
                    $out[] = '<li>' . $inline($m[1]) . '</li>';
                } elseif (preg_match('/^>\s?(.*)$/u', $line, $m)) {
                    if ($inList) { $out[] = '</ul>'; $inList = false; }
                    $out[] = '<blockquote>' . $inline($m[1]) . '</blockquote>';
                } elseif (trim($line) === '') {
                    if ($inList) { $out[] = '</ul>'; $inList = false; }
                } else {
                    if ($inList) { $out[] = '</ul>'; $inList = false; }
                    $out[] = '<p>' . $inline($line) . '</p>';
                }
            }
            if ($inList) $out[] = '</ul>';
            $html = implode('', $out);
            return preg_replace_callback('/\0IMG(\d+)\0/', static function ($m) use ($images) {
                $im = $images[(int)$m[1]];
                return '<img src="' . htmlspecialchars($im['url'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '" alt="'
                    . htmlspecialchars($im['alt'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '" loading="lazy">';
            }, $html) ?? $html;
        }

        /** 搜索关键词高亮，与 site.js::initSearchPage 的 <mark> 行为一致 */
        private function highlight(string $text, string $q): string
        {
            if ($q === '') return $this->esc($text);
            $html = $this->esc($text);
            $quoted = preg_quote($q, '/');
            return preg_replace('/(' . $quoted . ')/iu', '<mark>$1</mark>', $html) ?? $html;
        }

        private function pageHref(string $path): string
        {
            return $this->pageBase . $path;
        }

        /* ==================== 数据查询 ==================== */

        /** 热门帖（游客视角，按评论数） */
        private function popularPosts(int $limit): array
        {
            $rows = PostRepository::fetchPopularPostIds('comments', "p.visibility = 'public'", [], $limit);
            // fetchPopularPostIds 返回 [['id'=>, 'post_type'=>…], …]，必须取 id 列，
            // 直接把行数组交给 loadFormatted 会 (int) 转成 1 导致查不到帖子。
            $ids = array_map(static fn($r) => (int)($r['id'] ?? 0), $rows);
            return $this->loadFormatted(array_values(array_filter($ids)));
        }

        /** 最新公开帖（精选专栏数据源，与 /posts/timeline 首屏一致） */
        private function timelinePosts(int $limit): array
        {
            $ids = $this->queryIds(
                "SELECT p.id FROM posts p
                 WHERE p.status = 1 AND p.visibility = 'public'
                 ORDER BY p.is_pinned DESC, p.pinned_at DESC, p.created_at DESC
                 LIMIT ?",
                [$limit]
            );
            return $this->loadFormatted($ids);
        }

        /** /posts/category?id= 同源：父分类带子分类，游客可见，按 id 倒序 */
        private function categoryPosts(int $categoryId, int $limit): array
        {
            try {
                $cat = PostRepository::findCategoryForFeed($categoryId);
                if (!$cat) return [];
                $ids = [(int)$cat['id']];
                if (($cat['parent_id'] ?? null) === null) {
                    foreach (PostRepository::fetchActiveChildCategories($categoryId) as $child) {
                        $ids[] = (int)$child['id'];
                    }
                }
                [$visWhere, $visParams] = VisibilityPolicy::where(0);
                $placeholders = implode(',', array_fill(0, count($ids), '?'));
                $rows = Database::fetchAll(
                    "SELECT p.id FROM posts p WHERE p.status = 1 AND p.category_id IN ({$placeholders}) AND {$visWhere}
                     ORDER BY p.id DESC LIMIT ?",
                    array_merge($ids, $visParams, [$limit])
                );
                return $this->loadFormatted(array_map(static fn($r) => (int)$r['id'], $rows));
            } catch (\Throwable $e) {
                error_log('[zhishifufei ssr] 分类帖查询失败: ' . $e->getMessage()); // @allow-error-log
                return [];
            }
        }

        private function queryIds(string $sql, array $params): array
        {
            try {
                $rows = Database::fetchAll($sql, $params);
            } catch (\Throwable $e) {
                error_log('[zhishifufei ssr] 查询失败: ' . $e->getMessage()); // @allow-error-log
                return [];
            }
            return array_map(static fn($r) => (int)$r['id'], $rows);
        }

        /** 按 id 顺序取帖子并格式化（游客视角，与前端接口同源） */
        private function loadFormatted(array $ids): array
        {
            if (!$ids) {
                return [];
            }
            try {
                $rows = PostRepository::fetchByIds($ids, 0);
            } catch (\Throwable $e) {
                error_log('[zhishifufei ssr] 帖子读取失败: ' . $e->getMessage()); // @allow-error-log
                return [];
            }
            $map = [];
            foreach ($rows as $row) {
                $map[(int)$row['id']] = $row;
            }
            $list = [];
            foreach ($ids as $id) {
                $id = (int)$id;
                if (!isset($map[$id])) {
                    continue;
                }
                try {
                    $list[] = PostFormatter::formatPostBatch($map[$id], 0, [], [], []);
                } catch (\Throwable $e) {
                    error_log('[zhishifufei ssr] 格式化失败: ' . $e->getMessage()); // @allow-error-log
                }
            }
            return $list;
        }

        /* ==================== 字段派生（与 home-data.js 保持一致） ==================== */

        private function titleOf(array $post): string
        {
            $title = trim((string)($post['title'] ?? ''));
            if ($title !== '') {
                return $title;
            }
            $plain = $this->plainText((string)($post['content'] ?? ''));
            return $plain !== '' ? mb_substr($plain, 0, 40, 'UTF-8') : '动态';
        }

        /** site.js 搜索结果标题：标题为空时取正文前 60 字 */
        private function searchTitleOf(array $post): string
        {
            $title = trim((string)($post['title'] ?? ''));
            if ($title !== '') return $title;
            $plain = mb_substr($this->plainText((string)($post['content'] ?? '')), 0, 60, 'UTF-8');
            return $plain !== '' ? $plain : '动态';
        }

        private function plainText(string $content): string
        {
            $text = preg_replace('/!\[[^\]]*\]\([^)]*\)/', '', $content) ?? $content;
            $text = preg_replace('/\[([^\]]+)\]\([^)]*\)/', '$1', $text) ?? $text;
            $text = strip_tags($text);
            $text = preg_replace('/^\s{0,3}#{1,6}\s+/m', '', $text) ?? $text;
            $text = preg_replace('/[*_`~>]/', '', $text) ?? $text;
            $text = preg_replace('/\s+/', ' ', $text) ?? $text;
            return trim($text);
        }

        /** 与 site.js coverOf + utils.safeUrl 同逻辑：图片优先，其次视频封面，只放行安全协议 */
        private function coverOf(array $post): string
        {
            $imgs = $post['images'] ?? null;
            $vids = $post['videos'] ?? null;
            $raw = '';
            if (is_array($imgs) && isset($imgs[0])) {
                $raw = (string)$imgs[0];
            } elseif (is_array($vids) && isset($vids[0]['cover'])) {
                $raw = (string)$vids[0]['cover'];
            }
            $raw = trim($raw);
            if ($raw === '') {
                return '';
            }
            if (preg_match('#^(/|\./|\.\./|//|https?://)#i', $raw)) {
                return $raw;
            }
            return '';
        }

        /** 与 site.js priceLabel 同逻辑 */
        private function priceLabel(array $post): string
        {
            $pw = $post['paywall'] ?? null;
            if (is_array($pw) && !empty($pw['locked']) && isset($pw['price']) && $pw['price'] !== null) {
                $n = number_format((float)$pw['price'], 2, '.', '');
                $n = rtrim(rtrim($n, '0'), '.');
                return '¥' . $n;
            }
            return '免费';
        }

        private function num($v): string
        {
            $n = (int)($v ?: 0);
            return $n >= 10000 ? number_format($n / 10000, 1, '.', '') . ' 万' : (string)$n;
        }

        private function displayName($u): string
        {
            if (is_array($u)) {
                $name = trim((string)($u['nickname'] ?? '')) ?: trim((string)($u['username'] ?? ''));
                return $name !== '' ? $name : '匿名';
            }
            return '匿名';
        }

        private function firstChar(string $name): string
        {
            $name = trim($name);
            return $name !== '' ? mb_substr($name, 0, 1, 'UTF-8') : '?';
        }

        private function esc(string $text): string
        {
            if (!mb_check_encoding($text, 'UTF-8')) {
                $clean = @iconv('UTF-8', 'UTF-8//IGNORE', $text);
                $text = is_string($clean) ? $clean : '';
            }
            return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        }
    }
}

return new SsrRenderer();
