<?php
declare(strict_types=1);

namespace Hublog\Themes\Daohangzhuti;

use Hublog\Core\Database;
use Hublog\Core\PluginConfigRepository;
use Hublog\Plugin\daohangzhuti\NavSiteSearchProvider;
use Hublog\Plugin\daohangzhuti\SearchLogger;

// 【2026-12-07 决策1】导航主题不再使用 NavPayService：游客免费查看全部站点资料。
// NavPayService 类本身保留（其他主题/后台逻辑仍可能用到），此处不再引入。
// 【2026-12-07 搜索专项】provider 类不在框架 AutoLoader 内，按需引入（SSR 可能早于插件 init）。
if (!class_exists(NavSiteSearchProvider::class, false)) {
    $navSearchFile = dirname(__DIR__, 2) . '/plugins/daohangzhuti/NavSiteSearchProvider.php';
    if (is_file($navSearchFile)) {
        require_once $navSearchFile;
    }
}
if (!class_exists(SearchLogger::class, false)) {
    $navLoggerFile = dirname(__DIR__, 2) . '/plugins/daohangzhuti/SearchLogger.php';
    if (is_file($navLoggerFile)) {
        require_once $navLoggerFile;
    }
}

if (!class_exists(SsrRenderer::class, false)) {

    class SsrRenderer
    {
        private const VERSION = '20261206.16';

        /** 分类 icon 字段存的是 slug，映射为统一线性图标（24x24 stroke） */
        private const CAT_ICON_PATHS = [
            'chat'     => '<path d="M21 11.5a8.38 8.38 0 0 1-.9 3.8 8.5 8.5 0 0 1-7.6 4.7 8.38 8.38 0 0 1-3.8-.9L3 21l1.9-5.7a8.38 8.38 0 0 1-.9-3.8 8.5 8.5 0 0 1 4.7-7.6 8.38 8.38 0 0 1 3.8-.9h.5a8.48 8.48 0 0 1 8 8v.5z"/>',
            'code'     => '<polyline points="16 18 22 12 16 6"/><polyline points="8 6 2 12 8 18"/>',
            'image'    => '<rect x="3" y="3" width="18" height="18" rx="2"/><circle cx="8.5" cy="8.5" r="1.5"/><polyline points="21 15 16 10 5 21"/>',
            'video'    => '<path d="m22 8-6 4 6 4V8Z"/><rect x="2" y="6" width="14" height="12" rx="2"/>',
            'search'   => '<circle cx="11" cy="11" r="8"/><path d="m21 21-4.3-4.3"/>',
            'tool'     => '<path d="M14.7 6.3a1 1 0 0 0 0 1.4l1.6 1.6a1 1 0 0 0 1.4 0l3.77-3.77a6 6 0 0 1-7.94 7.94l-6.91 6.91a2.12 2.12 0 0 1-3-3l6.91-6.91a6 6 0 0 1 7.94-7.94l-3.76 3.76z"/>',
            'bot'      => '<rect x="3" y="8" width="18" height="12" rx="2"/><path d="M12 8V5"/><circle cx="12" cy="3" r="1.2"/><path d="M8 13h.01M16 13h.01"/>',
            'cube'     => '<path d="M21 16V8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16z"/><path d="m3.3 7 8.7 5 8.7-5"/><path d="M12 22V12"/>',
            'audio'    => '<path d="M12 2a3 3 0 0 0-3 3v7a3 3 0 0 0 6 0V5a3 3 0 0 0-3-3z"/><path d="M19 10v2a7 7 0 0 1-14 0v-2"/><path d="M12 19v3"/>',
            'news'     => '<path d="M4 22h16a2 2 0 0 0 2-2V4a2 2 0 0 0-2-2H8a2 2 0 0 0-2 2v16a2 2 0 0 1-2 2Zm0 0a2 2 0 0 1-2-2v-9h4"/><path d="M10 6h8M10 10h8M10 14h4"/>',
            'sparkles' => '<path d="m12 3-1.9 5.8a2 2 0 0 1-1.3 1.3L3 12l5.8 1.9a2 2 0 0 1 1.3 1.3L12 21l1.9-5.8a2 2 0 0 1 1.3-1.3L21 12l-5.8-1.9a2 2 0 0 1-1.3-1.3L12 3z"/>',
            'folder'   => '<path d="M20 20a2 2 0 0 0 2-2V8a2 2 0 0 0-2-2h-7.9a2 2 0 0 1-1.69-.9L9.6 3.7A2 2 0 0 0 7.93 3H4a2 2 0 0 0-2 2v13a2 2 0 0 0 2 2z"/>',
        ];

        private string $pageBase = '';
        private string $origin = '';
        private array $opts = [];

        public function __invoke(array $ctx = []): array
        {
            $this->pageBase = rtrim((string)($ctx['pageBase'] ?? ''), '/');
            // 【2026-12-07 P0-4】结构化数据用站内绝对 URL：origin 由框架 SSR 上下文传入，
            // 与 canonical 的 site_url 可能不同（反向代理场景），但同为本站域名，足够做 url 字段。
            $this->origin = rtrim((string)($ctx['origin'] ?? ''), '/');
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
            if ($path === '/promotion') {
                // 推广中心：交互与数据全部由 nav.js 调用公开接口渲染，SSR 只给出路由标识。
                return ['route' => 'promotion', 'key' => '', 'items' => []];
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

                // 【2026-12-07 决策1】导航主题无付费墙：简介对游客完整展示，仅做长度截断。
                $desc = trim((string)($row['description'] ?? ''));
                if (mb_strlen($desc) > 84) {
                    $desc = mb_substr($desc, 0, 84) . '…';
                }
                $descHtml = $desc !== ''
                    ? '<span class="dyn-tip__desc">' . htmlspecialchars($desc, ENT_QUOTES, 'UTF-8') . '</span>'
                    : '<span class="dyn-tip__desc dyn-tip__desc--empty">这个人还没有填写简介，点击查看详情。</span>';
                $category = trim((string)($row['category_name'] ?? ''));
                $catHtml = $category !== ''
                    ? '<span class="dyn-tip__cat">#' . htmlspecialchars($category, ENT_QUOTES, 'UTF-8') . '</span>' : '';
                $bestFor = trim((string)($row['best_for'] ?? ''));
                $bestHtml = $bestFor !== ''
                    ? '<span class="dyn-tip__best">适合：' . htmlspecialchars(mb_strlen($bestFor) > 40 ? mb_substr($bestFor, 0, 40) . '…' : $bestFor, ENT_QUOTES, 'UTF-8') . '</span>'
                    : '';
                // 底部是可点击链接：弹窗移上去后仍能点进详情页。
                $footHtml = '<a class="dyn-tip__foot dyn-tip__link" href="' . $detail . '">点击查看完整资料 →</a>';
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
            // 【2026-12-07 P0-5】去写死的 LIMIT 200（302 条中约 100 条永远不可达），
            // 改为 perPage=24 分页。URL 用 page 参数；category_id/q/sort 由 hidden 字段保持。
            $perPage = 24;
            $page = max(1, (int)($query['page'] ?? 1));
            $offset = ($page - 1) * $perPage;
            $rows = $this->sites($query, $perPage, false, $offset);
            $total = $this->siteCount($query);
            $totalPages = $total > 0 ? (int)ceil($total / $perPage) : 1;
            if ($page > $totalPages) {
                $page = $totalPages;
                $offset = ($page - 1) * $perPage;
                $rows = $this->sites($query, $perPage, false, $offset);
            }
            $catId = (int)($query['category_id'] ?? 0);
            $catName = '';
            if ($catId > 0) {
                try {
                    $cat = Database::fetchOne('SELECT name FROM plugin_nav_categories WHERE id = ? AND status = 1 LIMIT 1', [$catId]);
                    $catName = $cat ? (string)$cat['name'] : '';
                } catch (\Throwable $e) {
                    $catName = '';
                }
            }
            return [
                'route' => 'sites',
                'key' => (string)$catId,
                'pending_class' => '',
                'count' => (string)$total,
                'stat' => $this->stat(),
                'stat_line' => $this->statLine(),
                'cats' => $this->cats(),
                'cat_head' => '<h1>' . ($catName !== ''
                    ? htmlspecialchars($catName, ENT_QUOTES, 'UTF-8') . ' - AI工具导航'
                    : '全部工具与网站') . '</h1>',
                'feed' => $this->rows($rows),
                'pagination' => $this->pagination($query, $page, $totalPages),
                'tabs' => $this->tabs($query, '/sites'),
                'engines' => $this->engines(),
                'q' => htmlspecialchars(trim((string)($query['q'] ?? '')), ENT_QUOTES, 'UTF-8'),
                'query_inputs' => $this->queryInputs($query),
                'items' => $this->itemList($rows),
            ];
        }

        /** 【P0-5】分页控件：保留 q / category_id / sort，page 走链接参数，爬虫可抓。 */
        private function pagination(array $query, int $page, int $totalPages): string
        {
            if ($totalPages <= 1) {
                return '';
            }
            $pageBase = $this->pageBase;
            $link = static function (int $p) use ($query, $pageBase): string {
                $params = array_intersect_key($query, array_flip(['q', 'category_id', 'sort']));
                $params['page'] = $p;
                return $pageBase . '/sites?' . http_build_query($params);
            };
            $html = '<nav class="nav-pagination" aria-label="分页">';
            if ($page > 1) {
                $html .= '<a rel="prev" href="' . htmlspecialchars($link($page - 1), ENT_QUOTES, 'UTF-8') . '">上一页</a>';
            }
            for ($p = max(1, $page - 2); $p <= min($totalPages, $page + 2); $p++) {
                $html .= $p === $page
                    ? '<span aria-current="page">' . $p . '</span>'
                    : '<a href="' . htmlspecialchars($link($p), ENT_QUOTES, 'UTF-8') . '">' . $p . '</a>';
            }
            if ($page < $totalPages) {
                $html .= '<a rel="next" href="' . htmlspecialchars($link($page + 1), ENT_QUOTES, 'UTF-8') . '">下一页</a>';
            }
            return $html . '</nav>';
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
            // 【2026-12-07 决策1】导航主题游客免费查看站点资料，无付费墙。
            // 付费标记/试读截断全部移除；NavPayService 类与其他主题逻辑不动。
            $go = $this->pageBase . '/go?url=' . rawurlencode((string)$row['url']) . '&id=' . $id;
            $icon = $this->icon($row);
            $verified = !empty($row['last_verified_at']) ? mb_substr((string)$row['last_verified_at'], 0, 10) : '未记录';
            $priceChecked = !empty($row['price_checked_at']) ? mb_substr((string)$row['price_checked_at'], 0, 10) : $verified;
            $category = trim((string)($row['category_name'] ?? ''));
            $freeTier = trim((string)($row['free_tier'] ?? ''));
            $price = trim((string)($row['price'] ?? ''));

            // 【2026-12-07 决策1】完整资料对游客公开：简介/适合谁/何时别用/价格/免费额度全部直出。
            $facts = $this->fact('网站简介', (string)($row['description'] ?? ''), '暂未填写简介', true)
                . $this->fact('适合谁', (string)($row['best_for'] ?? ''), '暂未填写适用人群')
                . $this->fact('何时别用', (string)($row['not_for'] ?? ''), '暂未填写不适用场景')
                . '<section class="nav-fact"><h2>价格</h2><p>' . $e($price !== '' ? $price : '暂未记录价格')
                . '<small>价格核对：' . $e($priceChecked) . ' · 信息核实：' . $e($verified) . '</small></p></section>'
                . $this->fact('免费额度', $freeTier, $price !== '' && stripos($price, 'free') === 0 ? '提供免费方案，具体额度以官网为准' : '暂未记录免费额度');
            $cta = '<a class="btn btn-primary nav-detail__cta" href="' . $e($go) . '" target="_blank" rel="noopener nofollow">访问官网 <span aria-hidden="true">↗</span></a>';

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
                // 【2026-12-07】详情页不展示推广购买卡片：推广功能统一由 /promotion 推广中心页承担，
                // 避免推广内容与站点详情混杂影响 SEO。研究/购买推广请前往独立的推广中心。
                . '<footer class="nav-detail__footer"><span>' . (int)$row['clicks'] . ' 次访问</span>'
                . '<a href="' . $this->pageBase . '/sites">← 浏览全部工具</a></footer></article>';

            // 【2026-12-07 P0-4】结构化数据实体修正：
            //  - url 用站内详情页绝对地址（不再把权重导向官网）
            //  - 官网放 sameAs；软件/编程/AI 生成类用 SoftwareApplication，其余 WebSite
            //  - offers.price 只在能解析出数字时出现，解析失败省略（不填 "0" 报错价）
            $isSoftware = (bool)preg_match(
                '/编程|代码|开发|IDE|模型|生成|绘画|写作|翻译|AI|GPT|chat|code|design|image/i',
                $category . ' ' . $name
            );
            $ld = [
                '@context' => 'https://schema.org',
                '@type' => $isSoftware ? 'SoftwareApplication' : 'WebSite',
                'name' => $name,
                'url' => $this->origin . $this->pageBase . '/site?id=' . $id,
                'sameAs' => (string)$row['url'],
                'description' => (string)($row['description'] ?? ''),
                // 决策1：导航主题游客免费查看，完整公开
                'isAccessibleForFree' => true,
            ];
            // 价格：仅当能提取出非负数字时输出 offers；"Free/免费"统一 price=0 + 明确文案
            $priceRaw = trim((string)($row['price'] ?? ''));
            if ($priceRaw !== '') {
                if (stripos($priceRaw, 'free') === 0 || mb_strpos($priceRaw, '免费') !== false) {
                    $ld['offers'] = ['@type' => 'Offer', 'price' => '0', 'priceCurrency' => 'CNY',
                        'description' => '提供免费方案'];
                } elseif (preg_match('/\d+(?:\.\d+)?/', $priceRaw, $pm)) {
                    $ld['offers'] = ['@type' => 'Offer', 'price' => $pm[0], 'priceCurrency' => 'CNY'];
                }
                // 解析失败：不输出 offers，避免报错价被 GSC 判定结构化数据错误
            }
            $json = json_encode($ld, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP);
            // 【2026-12-07 P0-5】内链：动态面包屑（首页→全部工具→分类→站点）
            $breadcrumb = '<nav class="nav-breadcrumb" aria-label="面包屑">'
                . '<a href="' . $this->pageBase . '/">首页</a><span>/</span>'
                . '<a href="' . $this->pageBase . '/sites">全部工具</a><span>/</span>'
                . ($category !== ''
                    ? '<a href="' . $this->pageBase . '/sites?category_id=' . (int)$row['category_id'] . '">' . $e($category) . '</a><span>/</span>'
                    : '')
                . '<span>' . $e($name) . '</span></nav>';

            return [
                'route' => 'site',
                'key' => (string)$id,
                'breadcrumb' => $breadcrumb,
                'detail' => $detail,
                'related' => $this->relatedSites((int)$row['category_id'], $id),
                'structured' => is_string($json) ? '<script type="application/ld+json">' . $json . '</script>' : '',
                'items' => [],
            ];
        }

        /** 【搜索专项 A6】无结果时展示 Top 热搜词链接（读 jsonl 聚合，失败降级空串）。 */
        private function hotTermLinks(): string
        {
            if (!class_exists(SearchLogger::class, false)) {
                return '';
            }
            try {
                $top = SearchLogger::top(5);
            } catch (\Throwable $e) {
                return '';
            }
            $html = '';
            foreach ($top as $t) {
                $q = (string)($t['q'] ?? '');
                if ($q === '') {
                    continue;
                }
                $url = $this->pageBase . '/sites?q=' . rawurlencode($q);
                $html .= '<a href="' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . '">'
                    . htmlspecialchars($q, ENT_QUOTES, 'UTF-8') . '</a>';
            }
            return $html;
        }

        /**
         * 【2026-12-07 P0-5】同分类相关推荐 6 条（内链，爬虫可抓、用户可点）。
         * 与 itemList 同源：整卡链到站内详情页，不直接外跳；失败降级为空串不影响详情。
         */
        private function relatedSites(int $categoryId, int $excludeId): string
        {
            if ($categoryId <= 0) {
                return '';
            }
            try {
                $rows = Database::fetchAll(
                    'SELECT id, name, icon, url FROM plugin_nav_sites
                     WHERE status = 1 AND category_id = ? AND id <> ?
                     ORDER BY clicks DESC, id ASC LIMIT 6',
                    [$categoryId, $excludeId]
                );
            } catch (\Throwable $e) {
                return '';
            }
            if (!$rows) {
                return '';
            }
            $esc = static fn($value): string => htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
            $html = '<section class="nav-related">'
                . '<div class="nav-related__head"><h2>同分类的其他工具</h2>'
                . '<span class="nav-related__count">' . count($rows) . '</span></div><ul>';
            foreach ($rows as $row) {
                $rawName = (string)$row['name'];
                $name = $esc($rawName);
                [, , $abbr] = $this->brandStyle($rawName);
                $icon = trim((string)($row['icon'] ?? ''));
                $iconSrc = $icon !== '' && preg_match('#^(?:https?://|/)[^\s\"\'<>]+$#i', $icon)
                    ? $icon
                    : $this->faviconUrl($row);
                if ($iconSrc !== '') {
                    $sources = $this->faviconSources($row);
                    $sourcesAttr = $sources
                        ? ' data-favicon-sources="' . $esc(implode('|', $sources)) . '"'
                        : '';
                    $iconHtml = '<img class="nav-related__icon" src="' . $esc($iconSrc) . '"'
                        . ' data-icon-fallback="' . $esc($abbr) . '"' . $sourcesAttr
                        . ' alt="" loading="lazy">';
                } else {
                    $iconHtml = '<span class="nav-row__avatar">' . $esc($abbr) . '</span>';
                }
                $url = $this->pageBase . '/site?id=' . (int)$row['id'];
                $html .= '<li><a href="' . $url . '" title="' . $name . '">'
                    . $iconHtml
                    . '<span class="nav-related__name">' . $name . '</span>'
                    . '</a></li>';
            }
            return $html . '</ul></section>';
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
                . '<button type="button" class="btn btn-default" id="nav-profile-logout" hidden onclick="app.logout()">退出登录</button>'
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
                // 【2026-12-07 搜索专项 A6】无结果引导：热搜词 + 清除筛选 + 提交收录 CTA。
                $hotHtml = $this->hotTermLinks();
                return '<div class="nav-empty"><strong>暂无符合条件的工具</strong>'
                    . '<span>换个关键词试试，或清除筛选条件。</span>'
                    . ($hotHtml !== '' ? '<span class="nav-empty__hot">大家都在搜：' . $hotHtml . '</span>' : '')
                    . '<a href="' . $this->pageBase . '/sites">清除筛选</a>'
                    . '<a href="' . $this->pageBase . '/submit">提交收录</a></div>';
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
                // 【2026-12-07 决策1】无付费墙：Open 正常输出，不再有付费锁定态。
                $go = $this->pageBase . '/go?url=' . rawurlencode((string)$row['url']) . '&id=' . (int)$row['id'];
                $detail = $this->pageBase . '/site?id=' . (int)$row['id'];
                $open = '<a class="nav-row__open" href="' . htmlspecialchars($go, ENT_QUOTES, 'UTF-8') . '" target="_blank" rel="noopener nofollow">Open</a>';
                $created = (string)($row['created_at'] ?? '');
                $isNew = $markNew && $created !== '' && strtotime($created) > strtotime('-30 days');
                $newBadge = $isNew ? '<span class="nav-row__new">新</span>' : '';
                // 【2026-12-07】置顶/推广徽章：让付费位在首页卡片上可见，作为示范引导其他站长购买。
                // 置顶需未过期（pin_until 为空视为长期有效）；推广标记直接展示。
                $pinActive = !empty($row['is_pinned'])
                    && (empty($row['pin_until']) || strtotime((string)$row['pin_until']) > time());
                $pinBadge = $pinActive ? '<span class="nav-row__pin" title="付费置顶">置顶</span>' : '';
                $sponsorBadge = !empty($row['is_sponsored'])
                    ? '<span class="nav-row__sponsor" title="推广标记">推广</span>' : '';
                $stateBadges = $pinBadge . $sponsorBadge;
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
                    . $newBadge . $stateBadges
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
            $usedIcons = [];
            foreach ($rows as $c) {
                $name = htmlspecialchars((string)$c['name'], ENT_QUOTES, 'UTF-8');
                $icon = trim((string)($c['icon'] ?? ''));
                $key = strtolower($icon);
                $known = isset(self::CAT_ICON_PATHS[$key]);
                if ($known) {
                    // 多个分类共用同一 icon 时，换一个尚未使用的图标，避免视觉重复
                    if (isset($usedIcons[$key])) {
                        // 备用池独立于常规图标，避免「第二个 tool 抢走 bot」导致新的重复
                        foreach (['sparkles', 'folder'] as $alt) {
                            if (!isset($usedIcons[$alt])) { $key = $alt; break; }
                        }
                    }
                    $usedIcons[$key] = true;
                }
                // 图标/名称/数量各包一层，供侧栏收起态只留图标（不影响胶囊样式）
                $label = '<span class="nav-cat__ico' . ($known ? ' nav-cat__ico--' . $key : '') . '">'
                    . ($known ? self::catIconSvg($key)
                        : htmlspecialchars($icon !== '' ? $icon : '📁', ENT_QUOTES, 'UTF-8')) . '</span>'
                    . '<span class="nav-cat__name">' . $name . '</span>';
                $html .= '<a class="nav-cat" href="' . $this->pageBase . '/sites?category_id=' . (int)$c['id'] . '">'
                    . $label . ' <span class="nav-cat__cnt">' . (int)$c['cnt'] . '</span></a>';
            }
            return $html;
        }

        /** 按映射键输出线性 SVG 图标 */
        private function catIconSvg(string $key): string
        {
            return '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" '
                . 'stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'
                . self::CAT_ICON_PATHS[$key] . '</svg>';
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
                    // 【2026-12-07 P0-4】ItemList 的 url 改为站内详情页绝对地址，
                    // 不再把权重导向第三方官网；官网链接放在详情页的 sameAs。
                    'url' => $this->origin . $this->pageBase . '/site?id=' . (int)$row['id'],
                    // 【2026-12-07 决策1】paywall 字段移除，全部条目一视同仁。
                    'best_for' => $row['best_for'] ?? '',
                    'price' => $row['price'] ?? '',
                    'last_verified_at' => $row['last_verified_at'] ?? '',
                ];
            }
            return $items;
        }

        /** $homeMode=true 仅首页：置顶 → 推广 → 手动排序，超出 limit 的自动不显示；其他页面口径不变。 */
        private function sites(array $query, int $limit, bool $homeMode = false, int $offset = 0): array
        {
            [$where, $args] = $this->filters($query);
            // 置顶优先（且未过期），其余按所选排序；与 API 列表口径一致
            $pinned = '(s.is_pinned = 1 AND (s.pin_until IS NULL OR s.pin_until > NOW())) DESC, s.pin_bid DESC';
            $sort = $this->sort($query);
            if ($homeMode) {
                // 【2026-12-07 修订】首页「全部」默认按管理员手动排序值 sort_order 升序，
                // 作为"手动置顶"示范位：后台改小数字，首页立即靠前，引导站点主付费购买真置顶。
                // 优先级：付费置顶(is_pinned) → 推广标记(is_sponsored) → 手动排序(sort_order) → 浏览量(clicks)。
                // 真置顶/推广标记始终压在手动排序之前，付费激励不被破坏。
                // 显式点「最新/最热/免费」tab 时仍按各自口径，不受影响。
                $order = $pinned
                    . ', (s.is_sponsored = 1) DESC'
                    . ', ' . match ($sort) {
                        'new' => 's.created_at DESC, s.id DESC',
                        'hot' => 's.clicks DESC, s.id DESC',
                        'free' => "(s.price LIKE 'Free%') DESC, s.sort_order ASC, s.id DESC",
                        default => 's.sort_order ASC, s.clicks DESC, s.id DESC',
                    };
            } else {
                // 【2026-12-07 修订】/sites 列表页与首页口径一致：置顶(未过期) → 推广标记 → 所选排序。
                // 此前此处漏了 is_sponsored，导致带推广标记的站点（如 ChatGPT id=1）按 sort_order 沉到列表尾部。
                $order = $pinned
                    . ', (s.is_sponsored = 1) DESC'
                    . ', ' . match ($sort) {
                        'new' => 's.created_at DESC, s.id DESC',
                        'hot' => 's.clicks DESC, s.id DESC',
                        'free' => "(s.price LIKE 'Free%') DESC, s.sort_order ASC, s.id DESC",
                        default => 's.sort_order ASC, s.id DESC',
                    };
            }
            try {
                // MySQL/SQLite 通用：offset 为 0 时走 LIMIT ?，>0 时走 LIMIT ?, ?
                $sql = 'SELECT s.*, c.name AS category_name FROM plugin_nav_sites s '
                    . 'LEFT JOIN plugin_nav_categories c ON c.id = s.category_id '
                    . "WHERE {$where} ORDER BY {$order} ";

                // 【2026-12-07 搜索专项】q 非空时按相关性打分排序：
                // 先取全候选（最多 1000）打分，再按 _score DESC 切片，避免分页后再排序错位。
                $q = trim((string)($query['q'] ?? ''));
                if ($q !== '' && !$homeMode && class_exists(NavSiteSearchProvider::class, false)) {
                    $all = Database::fetchAll($sql . 'LIMIT 1000', $args);
                    $terms = NavSiteSearchProvider::ssrWhere($q, (int)($query['category_id'] ?? 0))[2];
                    $scored = [];
                    foreach ($all as $row) {
                        $sc = NavSiteSearchProvider::ssrScore($row, $q, $terms);
                        if ($sc > 0) {
                            $row['_score'] = $sc;
                            $scored[] = $row;
                        }
                    }
                    usort($scored, static fn($a, $b): int => ($b['_score'] ?? 0) <=> ($a['_score'] ?? 0)
                        ?: ((int)($b['clicks'] ?? 0)) <=> ((int)($a['clicks'] ?? 0)));
                    return array_slice($scored, $offset, $limit);
                }

                if ($offset > 0) {
                    $sql .= 'LIMIT ?, ?';
                    $args[] = $offset;
                    $args[] = $limit;
                } else {
                    $sql .= 'LIMIT ?';
                    $args[] = $limit;
                }
                return Database::fetchAll($sql, $args);
            } catch (\Throwable $e) {
                return [];
            }
        }

        private function siteCount(array $query): int
        {
            [$where, $args] = $this->filters($query);
            try {
                // 【2026-12-07】JOIN 分类表：搜索口径的 where 含 c.name LIKE，COUNT 必须与列表同源
                return (int)Database::fetchColumn(
                    'SELECT COUNT(*) FROM plugin_nav_sites s '
                    . 'LEFT JOIN plugin_nav_categories c ON c.id = s.category_id '
                    . "WHERE {$where}",
                    $args
                );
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
                // 【2026-12-07 搜索专项】与 API 同一口径：同义词/拼音展开 + 5 字段匹配。
                // provider 不可用时降级为原 3 字段 LIKE，绝不因搜索增强让列表 500。
                if (class_exists(NavSiteSearchProvider::class, false)) {
                    try {
                        [$navWhere, $navArgs] = NavSiteSearchProvider::ssrWhere($q, $cat);
                        // ssrWhere 已含 s.status=1 与 category_id 条件，整体替换当前 where/args
                        return [$navWhere, $navArgs];
                    } catch (\Throwable $e) {
                        // 落到下面的原口径
                    }
                }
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
