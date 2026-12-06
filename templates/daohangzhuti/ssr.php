<?php
declare(strict_types=1);

namespace Hublog\Themes\Daohangzhuti;

use Hublog\Core\Database;
use Hublog\Core\PluginConfigRepository;
use Hublog\Plugin\daohangzhuti\NavPayService;

// 插件类不在框架 AutoLoader 映射内；SSR 可能在插件 init 之前执行，按需引入。
if (!class_exists(NavPayService::class, false)) {
    $navPayServiceFile = dirname(__DIR__, 2) . '/plugins/daohangzhuti/NavPayService.php';
    if (is_file($navPayServiceFile)) {
        require_once $navPayServiceFile;
    }
}

if (!class_exists(SsrRenderer::class, false)) {

    class SsrRenderer
    {
        private const VERSION = '20261206.16';

        private string $pageBase = '';
        private array $opts = [];

        public function __invoke(array $ctx = []): array
        {
            $this->pageBase = rtrim((string)($ctx['pageBase'] ?? ''), '/');
            $this->opts = is_array($ctx['themeOpts'] ?? null) ? $ctx['themeOpts'] : [];
            $path = '/' . trim((string)($ctx['path'] ?? '/'), '/');
            $query = is_array($ctx['query'] ?? null) ? $ctx['query'] : [];

            // 首页兼容：/ 、/index、/index.php（含尾部斜杠）均为首页入口
            if ($path === '/' || $path === '/index' || $path === '/index.php') {
                return $this->renderHome($query);
            }
            if ($path === '/sites') {
                return $this->renderSites($query);
            }
            if ($path === '/site') {
                return $this->renderSite($query);
            }
            if ($path === '/submit') {
                return $this->renderSubmit();
            }
            if (preg_match('#^/u/([a-zA-Z0-9_-]+)$#', $path, $matches)) {
                return $this->renderUser($matches[1]);
            }
            return ['route' => '', 'key' => '', 'pending_class' => '', 'stat' => '', 'cats' => '', 'feed' => '', 'items' => []];
        }

        private function renderHome(array $query): array
        {
            $limit = (int)$this->config('home_limit', (string)($this->opts['home_limit'] ?? 60));
            if ($limit < 10 || $limit > 100) {
                $limit = 60;
            }
            // 卡片列表用首页新排序（置顶→推广/付费→浏览量）；动态星空维持原口径，不受影响。
            $rows = $this->sites($query, $limit, true);
            $dynRows = $this->sites($query, $limit, false);
            return [
                'route' => 'home',
                'key' => $this->sort($query),
                'pending_class' => '',
                'stat' => $this->stat(),
                'stat_line' => $this->statLine(),
                'cats' => $this->cats(),
                'new_strip' => $this->newStrip(),
                'feed' => $this->rows($rows, true, true),
                'tabs' => $this->tabs($query, '/'),
                'engines' => $this->engines(),
                'q' => htmlspecialchars(trim((string)($query['q'] ?? '')), ENT_QUOTES, 'UTF-8'),
                'dyn_orbit' => $this->dynOrbit($dynRows),
                'dyn_stats' => $this->dynStats(),
                'items' => $this->itemList($rows),
            ];
        }

        /**
         * 常见 AI 工具的品牌配色（主色, 辅色, 缩写）。icon 字段为空时用配色+缩写渲染彩色图标，
         * 视觉贴近参考站的彩色品牌 logo 阵列；未收录的工具走兜底哈希配色。
         */
        private function brandStyle(string $name): array
        {
            $map = [
                'chatgpt' => ['#10a37f', '#0d8f6d', 'AI'], 'claude' => ['#d97757', '#b85f42', 'C'],
                'gemini' => ['#4285f4', '#9b72cb', 'G'], 'grok' => ['#1a1a1a', '#4a4a4a', 'X'],
                'deepseek' => ['#4d6bfe', '#2b4ad8', 'DS'], '豆包' => ['#6d5efc', '#4a3ce0', '豆'],
                '通义千问' => ['#6e56cf', '#4f3aa8', '问'], 'kimi' => ['#1f2937', '#0f141d', 'K'],
                '智谱清言' => ['#3b82f6', '#2563eb', '智'], 'cursor' => ['#8b5cf6', '#6366f1', 'Cur'],
                'claude code' => ['#d97757', '#a85a3c', 'CC'], 'github copilot' => ['#6e40c9', '#4c2c96', 'GH'],
                'openai codex' => ['#10a37f', '#0a7a5f', 'CX'], 'windsurf' => ['#22d3ee', '#0891b2', 'W'],
                'bolt.new' => ['#f59e0b', '#d97706', 'B'], 'midjourney' => ['#a8a8b3', '#6b6b78', 'MJ'],
                '可灵 ai' => ['#7c3aed', '#5b21b6', '可'], 'perplexity' => ['#20b2aa', '#159895', 'P'],
                'notion ai' => ['#374151', '#111827', 'N'], 'flux' => ['#ec4899', '#be185d', 'F'],
                'runway' => ['#a78bfa', '#7c3aed', 'R'], '秘塔 ai 搜索' => ['#2563eb', '#1d4ed8', '秘'],
                'grammarly' => ['#15c39a', '#0f9e7d', 'G'], 'sora' => ['#111827', '#000000', 'S'],
                'ideogram' => ['#f97316', '#ea580c', 'I'], 'adobe firefly' => ['#ff0f7b', '#d9006c', 'F'],
                '海螺 ai' => ['#06b6d4', '#0891b2', '海'], 'google deep research' => ['#4285f4', '#34a853', 'DR'],
                'gamma' => ['#8b5cf6', '#6d28d9', 'Γ'], 'elicit' => ['#0f766e', '#115e59', 'E'],
                '秘塔写作猫' => ['#db2777', '#be185d', '猫'],
            ];
            $key = mb_strtolower(trim($name));
            if (isset($map[$key])) return $map[$key];
            // 兜底：按名称哈希取一组柔和品牌色，保证每个节点颜色不同
            $palette = [
                ['#6366f1', '#4338ca', 'AI'], ['#ec4899', '#be185d', 'AI'], ['#14b8a6', '#0f766e', 'AI'],
                ['#f59e0b', '#d97706', 'AI'], ['#8b5cf6', '#6d28d9', 'AI'], ['#3b82f6', '#2563eb', 'AI'],
            ];
            return $palette[abs(crc32($name)) % count($palette)];
        }

        /**
         * 动态星空主页：把站点数据排布在椭圆轨道上，服务端直出（爬虫可读、无首屏闪变）。
         * 参考站是左右两侧的弧形星群 + 少数高亮焦点卡片，底部中央留空给标题/统计。
         */
        private function dynOrbit(array $rows): string
        {
            if (!$rows) {
                return '';
            }
            // 参考站是一圈图标围成正圆、顺时针匀速旋转：节点均匀分布在整圈（不留白），
            // 每个节点用 --a 角度定位到圆周，内层反向旋转抵消，保证图标文字始终水平。
            $items = array_slice($rows, 0, 36);
            $total = count($items);
            $html = '';
            foreach ($items as $i => $row) {
                $angle = round(($i / $total) * 360, 3);
                $name = (string)$row['name'];
                $nameEsc = htmlspecialchars($name, ENT_QUOTES, 'UTF-8');
                $detail = $this->pageBase . '/site?id=' . (int)$row['id'];
                $delay = round(($i % 9) * 0.28, 2);
                [$c1, $c2, $abbr] = $this->brandStyle($name);
                $icon = trim((string)($row['icon'] ?? ''));
                $iconSrc = $icon !== '' && preg_match('#^(?:https?://|/)[^\s\"\'<>]+$#i', $icon)
                    ? $icon
                    : $this->faviconUrl($row);
                $abbrEsc = htmlspecialchars($abbr, ENT_QUOTES, 'UTF-8');
                if ($iconSrc !== '') {
                    $sources = $this->faviconSources($row);
                    $sourcesAttr = $sources
                        ? ' data-favicon-sources="' . htmlspecialchars(implode('|', $sources), ENT_QUOTES, 'UTF-8') . '"'
                        : '';
                    $iconHtml = '<img class="nav-row__icon" src="' . htmlspecialchars($iconSrc, ENT_QUOTES, 'UTF-8') . '"'
                        . ' data-icon-fallback="' . $abbrEsc . '" data-fallback-variant="abbr"' . $sourcesAttr
                        . ' alt="" loading="lazy">';
                } else {
                    $iconHtml = '<span class="dyn-node-abbr">' . $abbrEsc . '</span>';
                }

                // 悬停简介：与详情页同一套付费口径，付费站点只给试读，不泄漏完整介绍。
                $locked = !empty(NavPayService::paywall($row, 0)['locked']);
                $desc = trim((string)($row['description'] ?? ''));
                if ($locked) {
                    $desc = NavPayService::preview($desc, 30);
                } elseif (mb_strlen($desc) > 84) {
                    $desc = mb_substr($desc, 0, 84) . '…';
                }
                $descHtml = $desc !== ''
                    ? '<span class="dyn-tip__desc">' . htmlspecialchars($desc, ENT_QUOTES, 'UTF-8') . '</span>'
                    : '<span class="dyn-tip__desc dyn-tip__desc--empty">这个人还没有填写简介，点击查看详情。</span>';
                $category = trim((string)($row['category_name'] ?? ''));
                $catHtml = $category !== ''
                    ? '<span class="dyn-tip__cat">#' . htmlspecialchars($category, ENT_QUOTES, 'UTF-8') . '</span>' : '';
                $bestFor = trim((string)($row['best_for'] ?? ''));
                $bestHtml = (!$locked && $bestFor !== '')
                    ? '<span class="dyn-tip__best">适合：' . htmlspecialchars(mb_strlen($bestFor) > 40 ? mb_substr($bestFor, 0, 40) . '…' : $bestFor, ENT_QUOTES, 'UTF-8') . '</span>'
                    : '';
                // 底部是可点击链接：弹窗移上去后仍能点进详情页（付费站点进入后看购买卡）。
                $footHtml = $locked
                    ? '<a class="dyn-tip__foot dyn-tip__foot--locked dyn-tip__link" href="' . $detail . '">🔒 付费资料 · 查看解锁说明 →</a>'
                    : '<a class="dyn-tip__foot dyn-tip__link" href="' . $detail . '">点击查看完整资料 →</a>';
                $tipId = 'dyn-tip-' . (int)$row['id'];
                $tipHtml = '<span class="dyn-node-tip" id="' . $tipId . '" role="tooltip">'
                    . '<span class="dyn-tip__head"><span class="dyn-tip__icon">' . $iconHtml . '</span>'
                    . '<span class="dyn-tip__name">' . $nameEsc . '</span>' . $catHtml . '</span>'
                    . $descHtml . $bestHtml . $footHtml . '</span>';

                $html .= '<div class="dyn-orbit-slot" style="--a:' . $angle . 'deg">'
                    . '<div class="dyn-node-inner" style="--dyn-delay:' . $delay . 's">'
                    . '<a class="dyn-orbit-node" href="' . $detail . '" title="' . $nameEsc . '" aria-describedby="' . $tipId . '" style="--dyn-c1:' . $c1 . ';--dyn-c2:' . $c2 . '">'
                    . '<span class="dyn-node-icon">' . $iconHtml . '</span>'
                    . '<span class="dyn-node-label">' . $nameEsc . '</span>'
                    . '</a>'
                    . $tipHtml
                    . '</div></div>';
            }
            return $html;
        }

        /** 动态星空主页：底部统计条，取自导航库的真实数量。 */
        private function dynStats(): string
        {
            try {
                $sites = (int)Database::fetchColumn('SELECT COUNT(*) FROM plugin_nav_sites WHERE status = 1');
                $cats = (int)Database::fetchColumn('SELECT COUNT(*) FROM plugin_nav_categories WHERE status = 1');
                $clicks = (int)Database::fetchColumn('SELECT COALESCE(SUM(clicks),0) FROM plugin_nav_sites WHERE status = 1');
            } catch (\Throwable $e) {
                $sites = $cats = $clicks = 0;
            }
            $visits = $clicks >= 1000 ? round($clicks / 1000, 1) . 'k' : (string)$clicks;
            return '<div class="dyn-stat"><strong>' . $sites . '</strong><span>精选工具</span></div>'
                . '<div class="dyn-stat"><strong>' . $cats . '</strong><span>分类目录</span></div>'
                . '<div class="dyn-stat"><strong>' . $visits . '</strong><span>累计访问</span></div>';
        }

        private function renderSites(array $query): array
        {
            $rows = $this->sites($query, 200);
            return [
                'route' => 'sites',
                'key' => (string)($query['category_id'] ?? ''),
                'pending_class' => '',
                'count' => (string)$this->siteCount($query),
                'stat' => $this->stat(),
                'cats' => $this->cats(),
                'feed' => $this->rows($rows),
                'tabs' => $this->tabs($query, '/sites'),
                'engines' => $this->engines(),
                'q' => htmlspecialchars(trim((string)($query['q'] ?? '')), ENT_QUOTES, 'UTF-8'),
                'query_inputs' => $this->queryInputs($query),
                'items' => $this->itemList($rows),
            ];
        }

        private function renderSite(array $query): array
        {
            $id = (int)($query['id'] ?? 0);
            $row = null;
            if ($id > 0) {
                try {
                    $row = Database::fetchOne(
                        'SELECT s.*, c.name AS category_name FROM plugin_nav_sites s
                         LEFT JOIN plugin_nav_categories c ON c.id = s.category_id
                         WHERE s.id = ? AND s.status = 1 LIMIT 1',
                        [$id]
                    );
                } catch (\Throwable $e) {
                    $row = null;
                }
            }
            if (!$row) {
                return [
                    'route' => 'site',
                    'key' => (string)$id,
                    'detail' => '<div class="nav-empty"><strong>站点不存在或尚未通过审核</strong><a href="'
                        . $this->pageBase . '/sites">返回全部工具</a></div>',
                    'structured' => '',
                    'items' => [],
                ];
            }

            $name = (string)$row['name'];
            $e = static fn($value): string => htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
            $paywall = NavPayService::paywall($row, 0); // SSR 一律按游客视角，登录态由接口层判定
            $locked = !empty($paywall['locked']);
            $go = $this->pageBase . '/go?url=' . rawurlencode((string)$row['url']) . '&id=' . $id
                . ($locked ? '&paid=1' : '');
            $icon = $this->icon($row);
            $verified = !empty($row['last_verified_at']) ? mb_substr((string)$row['last_verified_at'], 0, 10) : '未记录';
            $priceChecked = !empty($row['price_checked_at']) ? mb_substr((string)$row['price_checked_at'], 0, 10) : $verified;
            $category = trim((string)($row['category_name'] ?? ''));
            $freeTier = trim((string)($row['free_tier'] ?? ''));
            $price = trim((string)($row['price'] ?? ''));

            if ($locked) {
                // 付费墙：试读简介复用核心 ContentPayService 截断口径，完整资料与外链暂不展示。
                $preview = NavPayService::preview((string)($row['description'] ?? ''), 30);
                $facts = '<section class="nav-paywall" data-site-id="' . $id . '" data-paywall="locked">'
                    . '<div class="nav-paywall__lock" aria-hidden="true">🔒</div>'
                    . '<h2>该站点资料需解锁后查看</h2>'
                    . '<p class="nav-paywall__preview">'
                    . $e($preview !== '' ? $preview : '这是一条付费收录的优质站点资料。') . '</p>'
                    . '<p class="nav-paywall__price">'
                    . $e((string)($paywall['price_label'] ?? '联系管理员')) . '</p>'
                    . '<button type="button" class="btn btn-primary nav-paywall__unlock" disabled>暂未开放在线购买</button>'
                    . '<p class="nav-paywall__hint">适用人群、价格明细与官网链接解锁后可见；如需查看请联系站点管理员。</p>'
                    . '</section>';
                $cta = '<span class="btn btn-locked" aria-disabled="true">🔒 付费资料</span>';
            } else {
                $facts = $this->fact('网站简介', (string)($row['description'] ?? ''), '暂未填写简介', true)
                    . $this->fact('适合谁', (string)($row['best_for'] ?? ''), '暂未填写适用人群')
                    . $this->fact('何时别用', (string)($row['not_for'] ?? ''), '暂未填写不适用场景')
                    . '<section class="nav-fact"><h2>价格</h2><p>' . $e($price !== '' ? $price : '暂未记录价格')
                    . '<small>价格核对：' . $e($priceChecked) . ' · 信息核实：' . $e($verified) . '</small></p></section>'
                    . $this->fact('免费额度', $freeTier, $price !== '' && stripos($price, 'free') === 0 ? '提供免费方案，具体额度以官网为准' : '暂未记录免费额度');
                $cta = '<a class="btn btn-primary nav-detail__cta" href="' . $e($go) . '" target="_blank" rel="noopener nofollow">访问官网 <span aria-hidden="true">↗</span></a>';
            }

            $host = (string)parse_url((string)$row['url'], PHP_URL_HOST);
            $detail = '<article class="nav-detail">'
                . '<header class="nav-detail__header">' . $icon
                . '<div class="nav-detail__intro">'
                . '<div class="nav-detail__eyebrow">工具详情'
                . ($category !== '' ? '<span class="nav-detail__sep">·</span><a href="' . $this->pageBase . '/sites?category_id=' . (int)$row['category_id'] . '">' . $e($category) . '</a>' : '')
                . '</div>'
                . '<h1>' . $e($name) . '</h1>'
                . '<p class="nav-detail__url">' . $e($host) . '</p>'
                . '</div>'
                . $cta . '</header>'
                . '<div class="nav-detail__facts">' . $facts . '</div>'
                . '<div id="nav-promotion-slot" data-site-id="' . $id . '"'
                . ' data-applicant-id="' . (int)($row['applicant_id'] ?? 0) . '"></div>'
                . '<footer class="nav-detail__footer"><span>' . (int)$row['clicks'] . ' 次访问</span>'
                . '<a href="' . $this->pageBase . '/sites">← 浏览全部工具</a></footer></article>';

            $ld = [
                '@context' => 'https://schema.org',
                '@type' => 'WebSite',
                'name' => $name,
                'url' => (string)$row['url'],
                'description' => $locked
                    ? NavPayService::preview((string)($row['description'] ?? ''), 30)
                    : (string)($row['description'] ?? ''),
            ];
            $ld['isAccessibleForFree'] = !$locked && ($freeTier !== '' || ($price !== '' && stripos($price, 'free') === 0));
            $json = json_encode($ld, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP);
            return [
                'route' => 'site',
                'key' => (string)$id,
                'detail' => $detail,
                'structured' => is_string($json) ? '<script type="application/ld+json">' . $json . '</script>' : '',
                'items' => [],
            ];
        }

        /**
         * 导航风格用户页：只展示身份摘要与该用户提交的导航站点，
         * 不再输出社交动态/关注粉丝时间线，保持与导航站一致的简洁感。
         */
        private function renderUser(string $username): array
        {
            $e = static fn($value): string => htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
            $user = null;
            try {
                $user = Database::fetchOne(
                    'SELECT id, username, nickname, avatar, bio, cover, vip_level, role, created_at, status
                     FROM users WHERE username = ? LIMIT 1',
                    [$username]
                );
            } catch (\Throwable $e2) {
                $user = null;
            }
            if (!$user || (int)($user['status'] ?? 1) !== 1) {
                return [
                    'route' => 'user',
                    'key' => $username,
                    'nav_profile' => '<div class="nav-empty"><strong>用户不存在或尚未公开</strong><a href="'
                        . $this->pageBase . '/sites">返回全部工具</a></div>',
                    'nav_user_sites' => '',
                    'structured' => '',
                    'items' => [],
                ];
            }

            $userId = (int)$user['id'];
            $display = trim((string)($user['nickname'] ?? '')) ?: (string)$user['username'];
            $initial = mb_substr($display, 0, 1);
            $avatar = trim((string)($user['avatar'] ?? ''));
            $avatarHtml = $avatar !== '' && preg_match('#^(?:https?://|/)[^\s"\'<>]+$#i', $avatar)
                ? '<img class="nav-profile__avatar" src="' . $e($avatar) . '" alt="" loading="lazy">'
                : '<span class="nav-profile__avatar nav-profile__avatar--fallback">' . $e($initial) . '</span>';

            $siteCount = 0;
            $postCount = 0;
            $rows = [];
            try {
                $siteCount = (int)Database::fetchColumn(
                    'SELECT COUNT(*) FROM plugin_nav_sites WHERE applicant_id = ? AND status = 1',
                    [$userId]
                );
                $rows = Database::fetchAll(
                    'SELECT s.*, c.name AS category_name FROM plugin_nav_sites s
                     LEFT JOIN plugin_nav_categories c ON c.id = s.category_id
                     WHERE s.applicant_id = ? AND s.status = 1
                     ORDER BY (s.is_pinned = 1 AND (s.pin_until IS NULL OR s.pin_until > NOW())) DESC,
                              s.pin_bid DESC, s.sort_order ASC, s.id DESC LIMIT 12',
                    [$userId]
                );
            } catch (\Throwable $e2) {
                $siteCount = 0;
                $rows = [];
            }
            try {
                $postCount = (int)Database::fetchColumn(
                    "SELECT COUNT(*) FROM posts WHERE user_id = ? AND status = 1 AND visibility = 'public'",
                    [$userId]
                );
            } catch (\Throwable $e2) {
                $postCount = 0;
            }

            $joined = !empty($user['created_at']) ? mb_substr((string)$user['created_at'], 0, 7) : '—';
            $bio = trim((string)($user['bio'] ?? ''));
            $profile = '<section class="nav-profile">'
                . '<div class="nav-profile__head">'
                . $avatarHtml
                . '<div class="nav-profile__identity">'
                . '<p class="nav-profile__eyebrow">导航用户</p>'
                . '<h1>' . $e($display) . '</h1>'
                . '<p class="nav-profile__handle">@' . $e((string)$user['username']) . ' · ' . $e($joined) . ' 加入</p>'
                . ($bio !== '' ? '<p class="nav-profile__bio">' . $e($bio) . '</p>' : '')
                . '</div></div>'
                . '<div class="nav-profile__stats">'
                . '<div class="nav-profile__stat"><strong>' . $siteCount . '</strong><span>收录站点</span></div>'
                . '<div class="nav-profile__stat"><strong>' . $postCount . '</strong><span>公开动态</span></div>'
                . '<div class="nav-profile__stat"><strong>' . $e($joined) . '</strong><span>加入时间</span></div>'
                . '</div>'
                . '<div class="nav-profile__actions" data-username="' . $e((string)$user['username']) . '" data-user-id="' . $userId . '">'
                . '<a class="btn btn-primary" href="' . $this->pageBase . '/submit">提交收录</a>'
                . '<a class="btn btn-default" href="' . $this->pageBase . '/sites">浏览全部工具</a>'
                . '<button type="button" class="btn btn-default" id="nav-profile-edit" hidden onclick="app.openProfileModal()">编辑资料</button>'
                . '<button type="button" class="btn btn-default" id="nav-profile-admin" hidden onclick="app.goAdmin()">管理后台</button>'
                . '<button type="button" class="btn btn-default" id="nav-profile-logout" hidden onclick="app.logout()">退出登录</button>'
                . '<button type="button" class="btn btn-primary" id="btn-follow" hidden>关注</button>'
                . '</div></section>';

            $sitesHtml = $rows
                ? '<div class="nav-user-sites">' . $this->rows($rows) . '</div>'
                : '<div class="nav-empty"><strong>还没有收录站点</strong><span>提交一个好工具，让更多人发现它。</span><a href="'
                    . $this->pageBase . '/submit">提交收录</a></div>';
            $sitesHtml = '<section class="nav-page-section"><div class="nav-section-head"><h2>'
                . $e($display) . ' 收录的站点</h2><span>' . $siteCount . ' 个</span></div>' . $sitesHtml . '</section>';

            $ld = [
                '@context' => 'https://schema.org',
                '@type' => 'ProfilePage',
                'name' => $display,
                'url' => $this->pageBase . '/u/' . $user['username'],
                'description' => $bio !== '' ? $bio : ($display . ' 的导航收录主页'),
            ];
            $json = json_encode($ld, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP);

            return [
                'route' => 'user',
                'key' => $username,
                'nav_profile' => $profile,
                'nav_user_sites' => $sitesHtml,
                'structured' => is_string($json) ? '<script type="application/ld+json">' . $json . '</script>' : '',
                'items' => [],
            ];
        }

        private function renderSubmit(): array
        {
            $enabled = $this->config('submit_enabled', '1') !== '0';
            return [
                'route' => 'submit',
                'key' => '',
                'submit_notice' => $enabled ? '提交后进入待审核列表，审核通过后公开展示。' : '当前未开放收录申请。',
                'submit_form_attr' => $enabled ? '' : 'hidden',
                'items' => [],
            ];
        }

        /**
         * $markNew=true 仅首页调用：给 30 天内新建的条目标「新」，不污染 /sites 等共享页。
         * $simpleCard=true 仅首页调用：隐藏 Open 按钮，整卡点击进详情页（官网入口留在详情页内）。
         */
        private function rows(array $rows, bool $markNew = false, bool $simpleCard = false): string
        {
            $showDesc = ($this->opts['show_desc'] ?? true) !== false;
            $showPrice = ($this->opts['show_price'] ?? true) !== false;
            $showBest = ($this->opts['show_best_for'] ?? true) !== false;
            $showHeat = ($this->opts['show_heat'] ?? true) !== false;
            if (!$rows) {
                return '<div class="nav-empty"><strong>暂无符合条件的工具</strong><span>可以调整筛选条件，或提交一个新网站。</span><a href="'
                    . $this->pageBase . '/submit">提交收录</a></div>';
            }

            $html = '';
            foreach ($rows as $row) {
                $name = htmlspecialchars((string)$row['name'], ENT_QUOTES, 'UTF-8');
                $desc = htmlspecialchars((string)($row['description'] ?? ''), ENT_QUOTES, 'UTF-8');
                $best = htmlspecialchars((string)($row['best_for'] ?? ''), ENT_QUOTES, 'UTF-8');
                $price = htmlspecialchars((string)($row['price'] ?? ''), ENT_QUOTES, 'UTF-8');
                $tag = htmlspecialchars((string)($row['category_name'] ?? ''), ENT_QUOTES, 'UTF-8');
                $verified = !empty($row['last_verified_at']) ? mb_substr((string)$row['last_verified_at'], 0, 10) : '';
                $clicks = (int)($row['clicks'] ?? 0);
                $heat = $clicks >= 1000 ? round($clicks / 1000, 1) . 'k' : (string)$clicks;
                $locked = !empty(NavPayService::paywall($row, 0)['locked']);
                $go = $this->pageBase . '/go?url=' . rawurlencode((string)$row['url']) . '&id=' . (int)$row['id']
                    . ($locked ? '&paid=1' : '');
                $detail = $this->pageBase . '/site?id=' . (int)$row['id'];
                $open = $locked
                    ? '<span class="nav-row__open nav-row__open--locked" aria-disabled="true">🔒 付费</span>'
                    : '<a class="nav-row__open" href="' . htmlspecialchars($go, ENT_QUOTES, 'UTF-8') . '" target="_blank" rel="noopener nofollow">Open</a>';
                $created = (string)($row['created_at'] ?? '');
                $isNew = $markNew && $created !== '' && strtotime($created) > strtotime('-30 days');
                $newBadge = $isNew ? '<span class="nav-row__new">新</span>' : '';
                // 首页卡片：价格独占一行、跟卡片内容左边缘对齐，超长省略；其他页面保持原样。
                // 首页网格中价格为空也要输出占位元素，避免 Grid 第 2 行塌陷导致卡片矮一截。
                if ($showPrice && $price !== '') {
                    $priceHtml = '<span class="nav-row__price' . ($simpleCard ? ' nav-row__price--block' : '') . '">' . $price . '</span>';
                } elseif ($showPrice && $simpleCard) {
                    $priceHtml = '<span class="nav-row__price nav-row__price--block nav-row__price--empty">价格待核实</span>';
                } else {
                    $priceHtml = '';
                }

                // 首页卡片：整卡可点进详情，移除独立 Open 按钮（官网入口在详情页内）。
                // /sites、/apps、用户主页仍走原结构，保留 Open。
                $cardOpen = $simpleCard ? '' : $open;
                $html .= '<article class="nav-row' . ($simpleCard ? ' nav-row--card' : '') . '">'
                    . '<a class="nav-row__main" href="' . $detail . '">'
                    . $this->icon($row)
                    . '<span class="nav-row__body"><span class="nav-row__title">'
                    . '<strong class="nav-row__name">' . $name . '</strong>'
                    . $newBadge
                    . ($locked ? '<span class="nav-row__paid">付费</span>' : '')
                    . ($simpleCard ? '' : $priceHtml)
                    . '</span>'
                    . ($simpleCard ? $priceHtml : '')
                    . ($showDesc && $desc !== '' ? '<span class="nav-row__desc">' . $desc . '</span>' : '')
                    . '<span class="nav-row__meta">'
                    . ($showBest && $best !== '' && !$simpleCard ? '<em>适合：' . $best . '</em>' : '')
                    . (!$simpleCard && $verified !== '' ? '<time>核实 ' . $verified . '</time>' : '')
                    . ($tag !== '' ? '<span class="nav-row__tag">#' . $tag . '</span>' : '')
                    . ($showHeat ? '<span class="nav-row__heat">' . $heat . ' 次访问</span>' : '')
                    . '</span></span></a>'
                    . $cardOpen
                    . '</article>';
            }
            return $html;
        }

        private function icon(array $row): string
        {
            $name = (string)($row['name'] ?? '');
            $icon = trim((string)($row['icon'] ?? ''));
            $src = $icon !== '' && preg_match('#^(?:https?://|/)[^\s"\'<>]+$#i', $icon)
                ? $icon
                : $this->faviconUrl($row);
            $abbr = htmlspecialchars(mb_substr($name, 0, 1), ENT_QUOTES, 'UTF-8');
            if ($src !== '') {
                // 多源候选：主源加载失败时前端按顺序换源，全部失败才回退首字母（不占用本地存储）。
                $sources = $this->faviconSources($row);
                $sourcesAttr = $sources
                    ? ' data-favicon-sources="' . htmlspecialchars(implode('|', $sources), ENT_QUOTES, 'UTF-8') . '"'
                    : '';
                return '<img class="nav-row__icon" src="' . htmlspecialchars($src, ENT_QUOTES, 'UTF-8') . '"'
                    . ' data-icon-fallback="' . $abbr . '" data-fallback-variant="avatar"' . $sourcesAttr
                    . ' alt="" loading="lazy">';
            }
            return '<span class="nav-row__avatar">' . $abbr . '</span>';
        }

        /** 未填图标时按域名引用远程 favicon，不占用本地存储；失败由前端回退首字母。 */
        private function faviconUrl(array $row): string
        {
            $sources = $this->faviconSources($row);
            return $sources[0] ?? '';
        }

        /**
         * 远程 favicon 候选源（按优先级）：favicon.im 主源 → Google → DuckDuckGo → 官网 /favicon.ico。
         * 全部不落本地；主源在部分网络下会失败，前端依次换源，提高「网络好就显示官方图标」的概率。
         * @return string[]
         */
        private function faviconSources(array $row): array
        {
            $url = trim((string)($row['url'] ?? ''));
            if ($url === '') {
                return [];
            }
            $parts = parse_url($url);
            if (!is_array($parts) || !in_array(strtolower((string)($parts['scheme'] ?? '')), ['http', 'https'], true)) {
                return [];
            }
            $host = strtolower((string)($parts['host'] ?? ''));
            if ($host === '' || preg_match('/^[a-z0-9](?:[a-z0-9.-]*[a-z0-9])?$/i', $host) !== 1) {
                return [];
            }
            return [
                'https://favicon.im/' . $host . '?larger=true',
                'https://www.google.com/s2/favicons?domain=' . $host . '&sz=64',
                'https://icons.duckduckgo.com/ip3/' . $host . '.ico',
                'https://' . $host . '/favicon.ico',
            ];
        }

        private function fact(string $title, string $content, string $fallback, bool $wide = false): string
        {
            $content = trim($content) !== '' ? $content : $fallback;
            return '<section class="nav-fact' . ($wide ? ' nav-fact--wide' : '') . '"><h2>' . htmlspecialchars($title, ENT_QUOTES, 'UTF-8') . '</h2><p>'
                . nl2br(htmlspecialchars($content, ENT_QUOTES, 'UTF-8')) . '</p></section>';
        }

        private function stat(): string
        {
            try {
                $n = (int)Database::fetchColumn('SELECT COUNT(*) FROM plugin_nav_sites WHERE status = 1');
                $m = (int)Database::fetchColumn('SELECT COUNT(*) FROM plugin_nav_categories WHERE status = 1');
                return $n . ' tools · ' . $m . ' categories · updated weekly';
            } catch (\Throwable $e) {
                return htmlspecialchars((string)($this->opts['hero_subtitle'] ?? '精选收录，持续更新'), ENT_QUOTES, 'UTF-8');
            }
        }

        /**
         * 简洁主页「最新收录」横条：按创建时间倒序取最近 10 条。
         * 数据来自 plugin_nav_sites.created_at，不新增表；与动态星空的 dynOrbit() 完全独立。
         */
        private function newStrip(): string
        {
            try {
                $rows = Database::fetchAll(
                    'SELECT s.id, s.name, s.icon, s.url, c.name AS category_name
                     FROM plugin_nav_sites s
                     LEFT JOIN plugin_nav_categories c ON c.id = s.category_id
                     WHERE s.status = 1 ORDER BY s.created_at DESC, s.id DESC LIMIT 10'
                );
            } catch (\Throwable $e) {
                return '';
            }
            if (!$rows) {
                return '';
            }
            $html = '';
            foreach ($rows as $row) {
                $id = (int)$row['id'];
                $name = htmlspecialchars((string)$row['name'], ENT_QUOTES, 'UTF-8');
                $detail = $this->pageBase . '/site?id=' . $id;
                $icon = trim((string)($row['icon'] ?? ''));
                $src = $icon !== '' && preg_match('#^(?:https?://|/)[^\s\"\'<>]+$#i', $icon)
                    ? $icon : $this->faviconUrl($row);
                $letter = htmlspecialchars(mb_substr($name, 0, 1), ENT_QUOTES, 'UTF-8');
                $badge = $src !== ''
                    ? '<img class="nav-new-item__icon" src="' . htmlspecialchars($src, ENT_QUOTES, 'UTF-8') . '" alt="" loading="lazy">'
                    : '<span class="nav-new-item__icon nav-new-item__icon--fallback">' . $letter . '</span>';
                $cat = trim((string)($row['category_name'] ?? ''));
                $catHtml = $cat !== ''
                    ? '<em class="nav-new-item__cat">' . htmlspecialchars($cat, ENT_QUOTES, 'UTF-8') . '</em>' : '';
                $html .= '<a class="nav-new-item" href="' . $detail . '" title="' . $name . '">'
                    . $badge . '<span class="nav-new-item__name">' . $name . '</span>' . $catHtml . '</a>';
            }
            return $html;
        }

        /**
         * 简洁主页 Hero 数据角标：三个真实数字并排，给访客规模感。
         * 与 dynStats() 各自独立——后者只服务动态星空，改动互不影响。
         */
        private function statLine(): string
        {
            try {
                $sites = (int)Database::fetchColumn('SELECT COUNT(*) FROM plugin_nav_sites WHERE status = 1');
                $cats = (int)Database::fetchColumn('SELECT COUNT(*) FROM plugin_nav_categories WHERE status = 1');
                $clicks = (int)Database::fetchColumn('SELECT COALESCE(SUM(clicks),0) FROM plugin_nav_sites WHERE status = 1');
            } catch (\Throwable $e) {
                return '';
            }
            $visits = $clicks >= 1000 ? round($clicks / 1000, 1) . 'k' : (string)$clicks;
            return '<span class="nav-stat"><strong>' . $sites . '</strong><em>精选工具</em></span>'
                . '<span class="nav-stat"><strong>' . $cats . '</strong><em>分类目录</em></span>'
                . '<span class="nav-stat"><strong>' . $visits . '</strong><em>累计访问</em></span>';
        }

        private function cats(): string
        {
            try {
                $rows = Database::fetchAll(
                    'SELECT c.id, c.name, c.icon, COUNT(s.id) AS cnt
                     FROM plugin_nav_categories c
                     LEFT JOIN plugin_nav_sites s ON s.category_id = c.id AND s.status = 1
                     WHERE c.status = 1 GROUP BY c.id ORDER BY c.sort_order ASC, c.id ASC'
                );
            } catch (\Throwable $e) {
                return '';
            }
            $html = '';
            foreach ($rows as $c) {
                $name = htmlspecialchars((string)$c['name'], ENT_QUOTES, 'UTF-8');
                $icon = trim((string)($c['icon'] ?? ''));
                $glyph = htmlspecialchars($icon !== '' ? $icon : '📁', ENT_QUOTES, 'UTF-8');
                // 图标/名称/数量各包一层，供侧栏收起态只留图标（不影响胶囊样式）
                $label = '<span class="nav-cat__ico">' . $glyph . '</span>'
                    . '<span class="nav-cat__name">' . $name . '</span>';
                $html .= '<a class="nav-cat" href="' . $this->pageBase . '/sites?category_id=' . (int)$c['id'] . '">'
                    . $label . ' <span class="nav-cat__cnt">' . (int)$c['cnt'] . '</span></a>';
            }
            return $html;
        }

        private function tabs(array $query, string $path): string
        {
            $current = $this->sort($query);
            $html = '';
            foreach (['' => '全部', 'new' => '最新', 'hot' => '最热', 'free' => '免费'] as $sort => $label) {
                $params = [];
                $q = trim((string)($query['q'] ?? ''));
                $cat = (int)($query['category_id'] ?? 0);
                if ($q !== '') {
                    $params['q'] = $q;
                }
                if ($cat > 0) {
                    $params['category_id'] = $cat;
                }
                if ($sort !== '') {
                    $params['sort'] = $sort;
                }
                $url = $this->pageBase . $path . ($params ? '?' . http_build_query($params) : '');
                $html .= '<a class="nav-filter__tab' . ($current === $sort ? ' active' : '') . '" href="'
                    . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . '"' . ($current === $sort ? ' aria-current="page"' : '') . '>' . $label . '</a>';
            }
            return $html;
        }

        private function engines(): string
        {
            $fallback = (string)($this->opts['engines'] ?? "Google|https://www.google.com/search?q=\nBing|https://www.bing.com/search?q=\n百度|https://www.baidu.com/s?wd=");
            $raw = (string)$this->config('engines', $fallback);
            $options = '<button type="button" class="nav-engine-picker__option is-active" role="option" aria-selected="true"'
                . ' data-engine="site" data-label="站内"><span>站内</span><span class="nav-engine-picker__hint">默认</span></button>';
            foreach (preg_split('/\r\n|\r|\n/', $raw) ?: [] as $line) {
                $parts = explode('|', trim($line), 2);
                if (count($parts) !== 2) {
                    continue;
                }
                $name = trim($parts[0]);
                $prefix = trim($parts[1]);
                $checkUrl = str_replace('{q}', 'test', $prefix);
                if ($name === '' || filter_var($checkUrl, FILTER_VALIDATE_URL) === false
                    || !in_array(strtolower((string)parse_url($checkUrl, PHP_URL_SCHEME)), ['http', 'https'], true)) {
                    continue;
                }
                $options .= '<button type="button" class="nav-engine-picker__option" role="option" aria-selected="false"'
                    . ' data-engine="external" data-prefix="' . htmlspecialchars($prefix, ENT_QUOTES, 'UTF-8') . '"'
                    . ' data-label="' . htmlspecialchars($name, ENT_QUOTES, 'UTF-8') . '">'
                    . htmlspecialchars($name, ENT_QUOTES, 'UTF-8') . '</button>';
            }
            return '<div class="nav-engine-picker" data-engine-picker>'
                . '<button type="button" class="nav-engine-picker__trigger" aria-haspopup="listbox" aria-expanded="false" aria-label="选择搜索引擎，当前：站内">'
                . '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="m20 20-4-4"/></svg>'
                . '<span class="nav-engine-picker__caret" aria-hidden="true"></span>'
                . '</button>'
                . '<div class="nav-engine-picker__menu" role="listbox" aria-label="搜索引擎" hidden>' . $options . '</div>'
                . '</div>';
        }

        private function queryInputs(array $query): string
        {
            $html = '';
            $cat = (int)($query['category_id'] ?? 0);
            $sort = $this->sort($query);
            if ($cat > 0) {
                $html .= '<input type="hidden" name="category_id" value="' . $cat . '">';
            }
            if ($sort !== '') {
                $html .= '<input type="hidden" name="sort" value="' . htmlspecialchars($sort, ENT_QUOTES, 'UTF-8') . '">';
            }
            return $html;
        }

        private function itemList(array $rows): array
        {
            $items = [];
            foreach ($rows as $row) {
                $items[] = [
                    'title' => $row['name'],
                    'url' => $row['url'],
                    'best_for' => $row['best_for'] ?? '',
                    'price' => $row['price'] ?? '',
                    'last_verified_at' => $row['last_verified_at'] ?? '',
                    'paywall' => NavPayService::paywall($row, 0),
                ];
            }
            return $items;
        }

        /** $homeMode=true 仅首页：置顶 → 推广/付费 → 浏览量，超出 limit 的自动不显示；其他页面口径不变。 */
        private function sites(array $query, int $limit, bool $homeMode = false): array
        {
            [$where, $args] = $this->filters($query);
            // 置顶优先（且未过期），其余按所选排序；与 API 列表口径一致
            $pinned = '(s.is_pinned = 1 AND (s.pin_until IS NULL OR s.pin_until > NOW())) DESC, s.pin_bid DESC';
            $sort = $this->sort($query);
            if ($homeMode) {
                // 首页：置顶 → 推广 → 付费（三档各自独立）→ 其余按浏览量；超出 limit 直接不显示
                $sort = $sort === '' ? 'hot' : $sort;
                $order = $pinned
                    . ', (s.is_sponsored = 1) DESC'
                    . ', (s.is_paid_content = 1) DESC'
                    . ', ' . match ($sort) {
                        'new' => 's.created_at DESC, s.id DESC',
                        'hot' => 's.clicks DESC, s.id DESC',
                        'free' => "(s.price LIKE 'Free%') DESC, s.sort_order ASC, s.id DESC",
                        default => 's.clicks DESC, s.id DESC',
                    };
            } else {
                $order = $pinned . ', ' . match ($sort) {
                    'new' => 's.created_at DESC, s.id DESC',
                    'hot' => 's.clicks DESC, s.id DESC',
                    'free' => "(s.price LIKE 'Free%') DESC, s.sort_order ASC, s.id DESC",
                    default => 's.sort_order ASC, s.id DESC',
                };
            }
            $args[] = $limit;
            try {
                return Database::fetchAll(
                    'SELECT s.*, c.name AS category_name FROM plugin_nav_sites s '
                    . 'LEFT JOIN plugin_nav_categories c ON c.id = s.category_id '
                    . "WHERE {$where} ORDER BY {$order} LIMIT ?",
                    $args
                );
            } catch (\Throwable $e) {
                return [];
            }
        }

        private function siteCount(array $query): int
        {
            [$where, $args] = $this->filters($query);
            try {
                return (int)Database::fetchColumn("SELECT COUNT(*) FROM plugin_nav_sites s WHERE {$where}", $args);
            } catch (\Throwable $e) {
                return 0;
            }
        }

        private function filters(array $query): array
        {
            $where = 's.status = 1';
            $args = [];
            $cat = (int)($query['category_id'] ?? 0);
            $q = trim((string)($query['q'] ?? ''));
            if ($cat > 0) {
                $where .= ' AND s.category_id = ?';
                $args[] = $cat;
            }
            if ($q !== '') {
                // ESCAPE '!' 是 MySQL / SQLite 通用写法；参数侧先 ! 后 %/_，配对 !! / !% / !_。
                $where .= " AND (s.name LIKE ? ESCAPE '!' OR s.description LIKE ? ESCAPE '!' OR s.best_for LIKE ? ESCAPE '!')";
                $like = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $q) . '%';
                array_push($args, $like, $like, $like);
            }
            return [$where, $args];
        }

        private function sort(array $query): string
        {
            $sort = (string)($query['sort'] ?? '');
            if ($sort === '') {
                $sort = (string)$this->config('default_sort', '');
            }
            return in_array($sort, ['new', 'hot', 'free'], true) ? $sort : '';
        }

        private function config(string $key, ?string $fallback = null): ?string
        {
            try {
                $value = PluginConfigRepository::get('daohangzhuti', $key);
                return $value === null || trim($value) === '' ? $fallback : $value;
            } catch (\Throwable $e) {
                return $fallback;
            }
        }
    }
}

return new SsrRenderer();
