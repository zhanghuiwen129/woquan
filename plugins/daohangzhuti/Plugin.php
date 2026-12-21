<?php
/**
 * @name 导航站
 * @description 导航数据与管理接口
 * @version 1.1.0
 * @author woquan
 */
namespace Hublog\Plugin\daohangzhuti;

use Hublog\Core\Hook;
use Hublog\Core\Router;
use Hublog\Core\Request;
use Hublog\Core\Response;
use Hublog\Core\Auth;
use Hublog\Core\Database;
use Hublog\Core\Helper;
use Hublog\Core\PluginConfigRepository;

// 插件命名空间不在框架 AutoLoader 映射内，额外类需显式引入
require_once __DIR__ . '/Schema.php';
require_once __DIR__ . '/ApplicationService.php';
require_once __DIR__ . '/NavPayService.php';
require_once __DIR__ . '/NavPresetUpdater.php';
require_once __DIR__ . '/PromotionService.php';
require_once __DIR__ . '/NavSiteSearchProvider.php';
require_once __DIR__ . '/SearchLogger.php';
require_once __DIR__ . '/I18nServer.php';
require_once __DIR__ . '/I18nHooks.php';
require_once __DIR__ . '/SeoEnhancer.php';
require_once __DIR__ . '/NavPresetAggregator.php';

class Plugin
{
    public function init(): void
    {
        // 自包含幂等迁移：补齐 plugin_nav_* 表结构（历史上由人工建表，未纳入核心 Migration）
        Schema::ensure();
        self::backfillPresetCategoryEn();
        Hook::addAction('routes_register', [self::class, 'registerRoutes']);
        // 双语前台扩展点：路径别名 / HTML 后处理 / sitemap 英文版
        I18nHooks::register();
        SeoEnhancer::register();
    }

    public static function registerRoutes(Router $router): void
    {
        // 前台只读：继承 RateLimit / Csrf / License / FeatureGuard 四条基线。
        $router->get('/api/nav/sites', [self::class, 'sites']);
        $router->get('/api/nav/categories', [self::class, 'categories']);
        // 【2026-12-07 搜索专项】补全建议（公开，debounce 调用，不影响 SSR 表单兜底）
        $router->get('/api/nav/search-suggest', [self::class, 'searchSuggest']);
        $router->get('/api/nav/site', [self::class, 'site']);
        $router->post('/api/nav/hit', [self::class, 'hit']);
        $router->post('/api/nav/submit', [self::class, 'submit']);
        $router->get('/api/nav/apply-status', [self::class, 'applyStatus']);

        // 付费推广位（B 端：站长买曝光）
        $router->get('/api/nav/promotion/price', [self::class, 'promotionPrice']);
        $router->get('/api/nav/promotion/mine', [self::class, 'myPromotions']);
        $router->post('/api/nav/promotion/buy', [self::class, 'buyPromotion']);
        // 到期自动下架（CronAuth 鉴权，与核心 cron 同一套 secret）
        $router->post('/api/cron/nav-promo-expire', [self::class, 'cronPromotionExpire']);

        // 插件路由不自带 Admin 中间件，所有管理回调都在内部显式鉴权。
        $router->get('/api/nav/admin/applications', [self::class, 'adminApplications']);
        $router->post('/api/nav/admin/application/review', [self::class, 'reviewApplication']);
        $router->get('/api/nav/admin/sites', [self::class, 'adminSites']);
        $router->post('/api/nav/admin/sites/reorder', [self::class, 'reorderSites']);
        $router->get('/api/nav/admin/categories', [self::class, 'adminCategories']);
        $router->post('/api/nav/admin/site', [self::class, 'saveSite']);
        $router->delete('/api/nav/admin/site', [self::class, 'deleteSite']);
        $router->post('/api/nav/admin/category', [self::class, 'saveCategory']);
        $router->delete('/api/nav/admin/category', [self::class, 'deleteCategory']);
        $router->post('/api/nav/admin/import-presets', [self::class, 'importPresets']);
        $router->post('/api/nav/admin/update-presets', [self::class, 'updatePresets']);
        $router->post('/api/nav/admin/expand-presets', [self::class, 'expandPresets']);
        $router->get('/api/nav/admin/promotion-price', [self::class, 'adminPromotionPrice']);
        $router->post('/api/nav/admin/promotion-price', [self::class, 'adminPromotionPriceSave']);
    }

    public static function sites(Request $request): Response
    {
        ['page' => $page, 'limit' => $limit, 'offset' => $offset] = $request->pagination(20, 50);
        $cat = $request->getInt('category_id');
        $q = trim($request->getString('q'));
        $where = ['status = 1'];
        $args = [];
        if ($cat > 0) {
            $where[] = 'category_id = ?';
            $args[] = $cat;
        }
        if ($q !== '') {
            // ESCAPE '!' 是 MySQL / SQLite 通用写法（反斜杠在 MySQL 字符串里会转义引号，不能跨库用）。
            // 参数侧先转义 ! 再转义 %/_，配对生成 !! / !% / !_，确保通配符按字面匹配。
            $where[] = "(name LIKE ? ESCAPE '!' OR description LIKE ? ESCAPE '!')";
            $like = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $q) . '%';
            $args[] = $like;
            $args[] = $like;
        }
        $sqlWhere = implode(' AND ', $where);
        $total = (int)Database::fetchColumn(
            "SELECT COUNT(*) FROM plugin_nav_sites WHERE {$sqlWhere}",
            $args
        );
        $rows = Database::fetchAll(
            "SELECT * FROM plugin_nav_sites WHERE {$sqlWhere}
             ORDER BY (is_pinned = 1 AND (pin_until IS NULL OR pin_until > NOW())) DESC,
                      pin_bid DESC, (is_sponsored = 1) DESC, sort_order ASC, id DESC LIMIT ?, ?",
            array_merge($args, [$offset, $limit])
        );
        // 【2026-12-07 决策1】导航主题列表对游客完全公开：移除 paywall 字段，
        // 前端不再显示"付费"标记。NavPayService 类与其他主题不受影响。
        return Response::success(Helper::paginatedResponse($rows, $page, $limit, $total));
    }

    public static function categories(Request $request): Response
    {
        $rows = Database::fetchAll(
            'SELECT * FROM plugin_nav_categories WHERE status = 1 ORDER BY sort_order ASC, id ASC'
        );
        return Response::success($rows);
    }

    /** 搜索补全建议（2026-12-07）：q 为空返回空数组；异常降级空，绝不影响主搜索。 */
    public static function searchSuggest(Request $request): Response
    {
        $q = trim($request->getString('q'));
        if ($q === '' || mb_strlen($q) > 50) {
            return Response::success([]);
        }
        try {
            $limit = max(1, min(10, $request->getInt('limit', 8)));
            $items = (new NavSiteSearchProvider())->suggest($q, $limit);
            return Response::success($items);
        } catch (\Throwable $e) {
            return Response::success([]);
        }
    }

    public static function site(Request $request): Response
    {
        $id = $request->getInt('id');
        $row = Database::fetchOne(
            'SELECT s.*, c.name AS category_name FROM plugin_nav_sites s
             LEFT JOIN plugin_nav_categories c ON c.id = s.category_id
             WHERE s.id = ? AND s.status = 1 LIMIT 1',
            [$id]
        );
        if (!$row) {
            return Response::error('站点不存在', 404);
        }
        // 【2026-12-07 决策1】详情对游客完全公开，移除 paywall 字段。
        return Response::success($row);
    }

    /** 仅在 /go 页确认跳转时调用，列表与详情读取绝不累加。返回 CPS 推广链接（若有）。 */
    public static function hit(Request $request): Response
    {
        $id = $request->getInt('id');
        if ($id <= 0) {
            return Response::error('参数错误');
        }
        $row = Database::fetchOne(
            'SELECT id, url, affiliate_url, status, is_sponsored, is_paid_content, applicant_id, price
             FROM plugin_nav_sites WHERE id = ? LIMIT 1',
            [$id]
        );
        if (!$row || (int)$row['status'] !== 1) {
            return Response::error('站点不存在', 404);
        }
        // 【2026-12-07 决策1】导航主题游客可直接跳转，无付费墙拦截。
        // 点击计数与 CPS 推广链接逻辑保留不变（推广位是独立变现手段）。
        Database::query('UPDATE plugin_nav_sites SET clicks = clicks + 1 WHERE id = ? AND status = 1', [$id]);
        // 有推广链接则优先用它，否则回落到原始网址
        $target = trim((string)($row['affiliate_url'] ?? '')) !== '' ? $row['affiliate_url'] : $row['url'];
        return Response::success(['ok' => true, 'target' => $target, 'sponsored' => (int)($row['is_sponsored'] ?? 0) === 1]);
    }

    /** 收录申请：写入独立申请表，含防滥用与字段补齐 */
    public static function submit(Request $request): Response
    {
        if ((string)(PluginConfigRepository::get('daohangzhuti', 'submit_enabled') ?? '1') === '0') {
            return Response::error('当前未开放收录申请', 403);
        }
        try {
            $result = ApplicationService::submit($request);
        } catch (\RuntimeException $e) {
            return Response::error($e->getMessage());
        }
        return Response::success(['id' => $result['id']], $result['message']);
    }

    /** 申请状态查询：游客凭编号+网址，登录用户按账号查 */
    public static function applyStatus(Request $request): Response
    {
        try {
            return Response::success(ApplicationService::status($request));
        } catch (\RuntimeException $e) {
            return Response::error($e->getMessage());
        }
    }

    /** 付费位定价档位（公开，前台展示用） */
    public static function promotionPrice(Request $request): Response
    {
        return Response::success([
            'plans' => array_values(PromotionService::priceList()),
            'point_rate' => 10,
        ]);
    }

    /** 我买过的推广位（需登录） */
    public static function myPromotions(Request $request): Response
    {
        $user = Auth::user($request);
        if (!$user) {
            return Response::error('请先登录', 401);
        }
        return Response::success(PromotionService::myPromotions((int)($user['id'] ?? 0)));
    }

    /** 购买推广位（需登录，仅站点提交者本人） */
    public static function buyPromotion(Request $request): Response
    {
        $user = Auth::user($request);
        if (!$user) {
            return Response::error('请先登录', 401);
        }
        $siteId = $request->getInt('site_id');
        $slot = trim((string)$request->getString('slot_type'));
        $days = $request->getInt('days', 7);
        $bid = $request->getInt('bid', 0);
        $usePoints = max(0, $request->getInt('use_points', 0));
        $requestId = trim((string)$request->getString('request_id'));
        if ($siteId <= 0 || $requestId === '') {
            return Response::error('参数错误', 400);
        }
        try {
            $result = PromotionService::buy(
                (int)($user['id'] ?? 0), $siteId, $slot, $days, $bid, $usePoints, $requestId
            );
            return Response::success($result, !empty($result['duplicate']) ? '订单已存在' : '购买成功');
        } catch (\RuntimeException $e) {
            return Response::error($e->getMessage(), 400);
        } catch (\Throwable $e) {
            \Hublog\Core\Logger::error('[nav promotion buy] ' . $e->getMessage());
            return Response::error('下单失败，请重试', 500);
        }
    }

    /** 管理员：付费位定价读取 */
    public static function adminPromotionPrice(Request $request): Response
    {
        \Hublog\Core\Auth::admin($request);
        return Response::success(['plans' => array_values(PromotionService::priceList())]);
    }

    /** 管理员：付费位定价保存 */
    public static function adminPromotionPriceSave(Request $request): Response
    {
        \Hublog\Core\Auth::admin($request);
        $saved = 0;
        foreach (PromotionService::priceList() as $key => $plan) {
            $raw = $request->getString('price_' . $key, null);
            if ($raw === null || trim((string)$raw) === '') {
                continue;
            }
            if (!is_numeric($raw) || (float)$raw < 0 || (float)$raw > 99999) {
                return Response::error('价格必须是 0-99999 的数字', 400);
            }
            PluginConfigRepository::set('daohangzhuti', 'promo_price_' . $key, number_format((float)$raw, 2, '.', ''));
            $saved++;
        }
        return Response::success(['saved' => $saved], '保存成功');
    }

    /** cron：付费位到期自动下架（鉴权同核心 cron） */
    public static function cronPromotionExpire(Request $request): Response
    {
        $secret = (string)$request->getString('secret');
        if ($secret === '') {
            $secret = (string)($request->getHeader('X-Cron-Token') ?? '');
        }
        if (!\Hublog\Core\CronAuth::verify($secret)) {
            return Response::error('cron token 无效或未配置', 403);
        }
        $limit = max(1, min(1000, $request->getInt('limit', 200)));
        try {
            $result = PromotionService::sweepExpired($limit);
            \Hublog\Core\Logger::info('[nav cronPromoExpire] ' . json_encode($result, JSON_UNESCAPED_UNICODE));
            return Response::success($result);
        } catch (\Throwable $e) {
            \Hublog\Core\Logger::error('[nav cronPromoExpire] ' . $e->getMessage());
            return Response::error('任务执行失败', 500);
        }
    }

    /** 管理员：申请列表 */
    public static function adminApplications(Request $request): Response
    {
        Auth::admin($request);
        try {
            return Response::success(ApplicationService::adminList($request));
        } catch (\RuntimeException $e) {
            return Response::error($e->getMessage());
        }
    }

    /** 管理员：审核通过/驳回 */
    public static function reviewApplication(Request $request): Response
    {
        Auth::admin($request);
        try {
            return Response::success(ApplicationService::review($request));
        } catch (\RuntimeException $e) {
            return Response::error($e->getMessage());
        }
    }

    public static function adminSites(Request $request): Response
    {
        Auth::admin($request);
        ['page' => $page, 'limit' => $limit, 'offset' => $offset] = $request->pagination(50, 200);
        $where = ['1 = 1'];
        $args = [];
        $cat = $request->getInt('category_id');
        $status = $request->getInt('status', -1);
        $q = trim($request->getString('q'));
        if ($cat > 0) {
            $where[] = 's.category_id = ?';
            $args[] = $cat;
        }
        if (in_array($status, [0, 1], true)) {
            $where[] = 's.status = ?';
            $args[] = $status;
        }
        if ($q !== '') {
            // 同 sites()：ESCAPE '!' 跨 MySQL/SQLite 通用，参数侧按 ! → % → _ 顺序转义。
            $where[] = "(s.name LIKE ? ESCAPE '!' OR s.url LIKE ? ESCAPE '!')";
            $like = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $q) . '%';
            $args[] = $like;
            $args[] = $like;
        }
        $sqlWhere = implode(' AND ', $where);
        $total = (int)Database::fetchColumn(
            "SELECT COUNT(*) FROM plugin_nav_sites s WHERE {$sqlWhere}",
            $args
        );
        $rows = Database::fetchAll(
            "SELECT s.*, c.name AS category_name FROM plugin_nav_sites s
             LEFT JOIN plugin_nav_categories c ON c.id = s.category_id
             WHERE {$sqlWhere}
             ORDER BY (s.is_pinned = 1 AND (s.pin_until IS NULL OR s.pin_until > NOW())) DESC,
                      (s.is_sponsored = 1) DESC,
                      s.sort_order ASC, s.id DESC LIMIT ?, ?",
            array_merge($args, [$offset, $limit])
        );
        return Response::success(Helper::paginatedResponse($rows, $page, $limit, $total));
    }

    /**
     * 重排计划（纯函数，便于行为测试）：付费/推广站点永不参与，其余按 mode 给出新顺序。
     * 生效中的置顶（pin_until 为空或未来）、推广标记、付费内容均视为受保护站点。
     *
     * @return array{ids:int[],skipped:int}
     */
    public static function planReorder(array $rows, string $mode, ?int $now = null): array
    {
        $now ??= time();
        $normal = [];
        $skipped = 0;
        foreach ($rows as $row) {
            $pinActive = (int)($row['is_pinned'] ?? 0) === 1
                && (empty($row['pin_until']) || strtotime((string)$row['pin_until']) > $now);
            if ($pinActive || (int)($row['is_sponsored'] ?? 0) === 1 || (int)($row['is_paid_content'] ?? 0) === 1) {
                $skipped++;
                continue;
            }
            $normal[] = (int)$row['id'];
        }
        if ($mode === 'random' && count($normal) > 1) {
            // Fisher-Yates：用 CSPRNG 保证每次结果都不同，而非时间戳伪随机。
            for ($i = count($normal) - 1; $i > 0; $i--) {
                $j = random_int(0, $i);
                [$normal[$i], $normal[$j]] = [$normal[$j], $normal[$i]];
            }
        }
        return ['ids' => $normal, 'skipped' => $skipped];
    }

    /**
     * 批量重排站点序号（管理员）。
     * sequential：普通站点按当前顺序重编为 1..N 连续数字；
     * random：普通站点洗牌后重编 1..N，让原本沉在尾部的站点有机会排到前面。
     * 付费/推广站点（未过期置顶、推广标记、付费内容）完全不动，始终排在前面。
     */
    public static function reorderSites(Request $request): Response
    {
        Auth::admin($request);
        $mode = $request->getString('mode');
        if (!in_array($mode, ['sequential', 'random'], true)) {
            return Response::error('排序方式无效');
        }
        $rows = Database::fetchAll(
            'SELECT id, is_pinned, pin_until, is_sponsored, is_paid_content
             FROM plugin_nav_sites ORDER BY sort_order ASC, id ASC'
        );
        $plan = self::planReorder($rows, $mode);
        $normal = $plan['ids'];
        $skipped = $plan['skipped'];
        if (!$normal) {
            return Response::success(['ok' => true, 'updated' => 0, 'skipped' => $skipped, 'mode' => $mode]);
        }
        Database::beginTransaction();
        try {
            foreach ($normal as $index => $id) {
                Database::update('plugin_nav_sites', ['sort_order' => $index + 1], 'id = ?', [$id]);
            }
            Database::commit();
        } catch (\Throwable $e) {
            Database::rollBack();
            throw $e;
        }
        return Response::success([
            'ok' => true,
            'updated' => count($normal),
            'skipped' => $skipped,
            'mode' => $mode,
        ]);
    }

    public static function adminCategories(Request $request): Response
    {
        Auth::admin($request);
        $rows = Database::fetchAll(
            'SELECT c.*, COUNT(s.id) AS site_count FROM plugin_nav_categories c
             LEFT JOIN plugin_nav_sites s ON s.category_id = c.id
             GROUP BY c.id ORDER BY c.sort_order ASC, c.id ASC'
        );
        return Response::success($rows);
    }

    public static function saveSite(Request $request): Response
    {
        Auth::admin($request);
        $id = $request->getInt('id');
        $name = trim($request->getString('name'));
        $url = trim($request->getString('url'));
        if (!self::validSite($name, $url)) {
            return Response::error('名称或网址不合法');
        }
        $duplicate = Database::fetchOne('SELECT id FROM plugin_nav_sites WHERE url = ? AND id <> ? LIMIT 1', [$url, $id]);
        if ($duplicate) {
            return Response::error('该网址已存在');
        }
        $now = date('Y-m-d H:i:s');
        $data = [
            'name' => mb_substr($name, 0, 100),
            'url' => $url,
            'category_id' => $request->getInt('category_id'),
            'icon' => mb_substr(trim($request->getString('icon')), 0, 500),
            'description' => $request->getString('description'),
            'best_for' => $request->getString('best_for'),
            'not_for' => $request->getString('not_for'),
            'price' => mb_substr(trim($request->getString('price')), 0, 100),
            'free_tier' => mb_substr(trim($request->getString('free_tier')), 0, 100),
            'sort_order' => $request->getInt('sort_order'),
            'status' => $request->getInt('status', 1) ? 1 : 0,
            // 盈利相关字段
            'is_pinned' => $request->getInt('is_pinned') ? 1 : 0,
            'pin_bid' => max(0, $request->getInt('pin_bid')),
            'affiliate_url' => mb_substr(trim($request->getString('affiliate_url')), 0, 500) ?: null,
            'is_sponsored' => $request->getInt('is_sponsored') ? 1 : 0,
            'is_paid_content' => $request->getInt('is_paid_content') ? 1 : 0,
            'updated_at' => $now,
        ];
        foreach (['price_checked_at', 'last_verified_at', 'pin_until'] as $field) {
            $value = trim($request->getString($field));
            $data[$field] = $value !== '' ? $value : null;
        }
        if ($id > 0) {
            Database::update('plugin_nav_sites', $data, 'id = ?', [$id]);
        } else {
            $data['created_at'] = $now;
            $id = Database::insert('plugin_nav_sites', $data);
        }
        return Response::success(['ok' => true, 'id' => $id]);
    }

    public static function deleteSite(Request $request): Response
    {
        Auth::admin($request);
        $id = $request->getInt('id');
        if ($id <= 0) {
            return Response::error('参数错误');
        }
        Database::delete('plugin_nav_sites', 'id = ?', [$id]);
        return Response::success(['ok' => true]);
    }

    public static function saveCategory(Request $request): Response
    {
        Auth::admin($request);
        $name = trim($request->getString('name'));
        if ($name === '') {
            return Response::error('分类名不能为空');
        }
        $data = [
            'name' => mb_substr($name, 0, 50),
            'name_en' => mb_substr(trim($request->getString('name_en')), 0, 50) ?: null,
            'description' => $request->getString('description'),
            'icon' => mb_substr(trim($request->getString('icon')), 0, 100),
            'sort_order' => $request->getInt('sort_order'),
            'status' => $request->getInt('status', 1) ? 1 : 0,
        ];
        $id = $request->getInt('id');
        if ($id > 0) {
            Database::update('plugin_nav_categories', $data, 'id = ?', [$id]);
        } else {
            $id = Database::insert('plugin_nav_categories', $data);
        }
        return Response::success(['ok' => true, 'id' => $id]);
    }

    public static function deleteCategory(Request $request): Response
    {
        Auth::admin($request);
        $id = $request->getInt('id');
        if ($id <= 0) {
            return Response::error('参数错误');
        }
        $count = (int)Database::fetchColumn('SELECT COUNT(*) FROM plugin_nav_sites WHERE category_id = ?', [$id]);
        if ($count > 0) {
            return Response::error('分类下仍有站点，请先移动或删除这些站点');
        }
        Database::delete('plugin_nav_categories', 'id = ?', [$id]);
        return Response::success(['ok' => true]);
    }

    /** 预设分类英文名：导入时自动填充，后台可再改（远程预设数据无此字段时兜底） */
    private const PRESET_CATEGORY_EN = [
        '对话助手' => 'Chat Assistant',
        'AI 编程' => 'AI Coding',
        '图像生成' => 'Image Generation',
        '视频生成' => 'Video Generation',
        '搜索与研究' => 'Search & Research',
        '效率与办公' => 'Productivity',
        'AI Agent' => 'AI Agent',
        '模型与平台' => 'Models & Platforms',
        '音频与语音' => 'Audio & Voice',
        '资讯与研究' => 'News & Research',
        '其他 AI 工具' => 'Other AI Tools',
    ];

    /**
     * 回填预设分类的英文名（一次性、幂等）。
     * 只填 name_en 为空且中文名命中预设映射的记录；后台改过的不覆盖。
     */
    private static function backfillPresetCategoryEn(): void
    {
        try {
            $rows = Database::fetchAll(
                "SELECT id, name FROM plugin_nav_categories WHERE name_en IS NULL OR name_en = ''"
            );
        } catch (\Throwable $e) {
            return;
        }
        foreach ($rows as $row) {
            $en = self::PRESET_CATEGORY_EN[(string)($row['name'] ?? '')] ?? null;
            if ($en === null) {
                continue;
            }
            try {
                Database::update('plugin_nav_categories', ['name_en' => $en], 'id = ?', [(int)$row['id']]);
            } catch (\Throwable $e) {
                // 单条失败不影响其余，忽略
            }
        }
    }

    /** 预设数据源默认地址（Gitee 公开库 raw，国内稳定） */
    private const DEFAULT_PRESET_URL =
        'https://gitee.com/aiwoquan/woquan/raw/master/data/nav-presets.json';

    /**
     * 读取预设：远程 Gitee 源与本地文件双源取优，返回 [preset, 版本]。
     *
     * 新装用户可能本地 presets.json 过时（如旧的 42 条），因此优先尝试公开的
     * Gitee 预设源；远程不可达或格式非法时回退本地。两份都有效时取站点数更多的
     * 一份，保证「更新→导入」后拿到最全数据。远程超时不影响导入（本地兜底）。
     */
    private static function loadPreset(): array
    {
        $local = self::readPresetFile(__DIR__ . '/presets.json');
        $remote = null;
        try {
            $ctx = stream_context_create(['http' => [
                'timeout' => 12,
                'header' => "User-Agent: Mozilla/5.0\r\n",
                'follow_location' => 1,
                'max_redirects' => 5,
            ]]);
            $raw = @file_get_contents(self::DEFAULT_PRESET_URL, false, $ctx);
            if (is_string($raw) && strlen($raw) > 100 && strlen($raw) < 3 * 1024 * 1024) {
                $decoded = json_decode($raw, true);
                if (self::validPreset($decoded)) {
                    $remote = $decoded;
                }
            }
        } catch (\Throwable $e) {
            // 远程不可达：静默回退本地
        }

        $best = $local;
        if ($remote !== null
            && ($best === null || count($remote['sites']) > count($best['sites']))) {
            $best = $remote;
        }
        return $best === null
            ? [null, '']
            : [$best, (string)($best['version'] ?? '')];
    }

    /** 读取并校验单个本地预设文件 */
    private static function readPresetFile(string $file): ?array
    {
        if (!is_file($file)) {
            return null;
        }
        $preset = json_decode((string)file_get_contents($file), true);
        return self::validPreset($preset) ? $preset : null;
    }

    /** 校验预设数据格式，防止远程源返回错误内容。 */
    private static function validPreset($preset): bool
    {
        if (!is_array($preset) || empty($preset['categories']) || empty($preset['sites'])
            || !is_array($preset['categories']) || !is_array($preset['sites'])) {
            return false;
        }
        if (count($preset['sites']) > 2000 || count($preset['categories']) > 200) {
            return false;
        }
        foreach ($preset['sites'] as $s) {
            if (!is_array($s)) {
                return false;
            }
            $url = trim((string)($s['url'] ?? ''));
            if ($url === '' || !preg_match('#^https?://#i', $url)) {
                return false;
            }
        }
        return true;
    }

    /**
     * 一键更新：采集新站点 + 清理失效站点，已有站点一律不动（SEO/收录友好）。
     * 直接对数据库做增量：只 INSERT 新站点、只 DELETE 明确失效的站点，
     * 绝不 UPDATE 任何已有站点的名称/网址/描述。
     * 采集源默认为社区维护的 AI 工具列表（走国内镜像），可由 url 参数覆盖。
     */
    public static function updatePresets(Request $request): Response
    {
        Auth::admin($request);

        $url = trim((string)$request->getString('url'));
        if ($url === '') {
            $url = trim((string)PluginConfigRepository::get('daohangzhuti', 'preset_source_url'));
        }
        if ($url === '') {
            $url = NavPresetUpdater::DEFAULT_SOURCE;
        }
        if (!preg_match('#^https?://#i', $url)) {
            return Response::error('采集源地址必须以 http:// 或 https:// 开头');
        }

        // 现有站点 + 分类（用于新增时归类）
        $existingSites = Database::fetchAll('SELECT id, name, url, source FROM plugin_nav_sites');
        $catMap = [];
        foreach (Database::fetchAll('SELECT id, name FROM plugin_nav_categories') as $c) {
            $catMap[(string)$c['name']] = (int)$c['id'];
        }
        // 兜底分类：数据源里未能映射到 6 大类的条目统一归这里，排在最后
        $fallback = NavPresetUpdater::FALLBACK_CATEGORY;
        if (!isset($catMap[$fallback])) {
            $maxCatSort = (int)Database::fetchColumn('SELECT COALESCE(MAX(sort_order),0) FROM plugin_nav_categories');
            $catMap[$fallback] = (int)Database::insert('plugin_nav_categories', [
                'name' => $fallback,
                'name_en' => self::PRESET_CATEGORY_EN[$fallback] ?? null,
                'description' => '自动采集的其他 AI 工具',
                'icon' => 'tool',
                'sort_order' => $maxCatSort + 10,
                'status' => 1,
            ]);
        }

        try {
            $plan = NavPresetUpdater::analyze($url, $existingSites);
        } catch (\Throwable $e) {
            return Response::error('更新失败：' . $e->getMessage());
        }

        $now = date('Y-m-d H:i:s');
        $maxSort = (int)Database::fetchColumn('SELECT COALESCE(MAX(sort_order),0) FROM plugin_nav_sites');
        $inserted = 0;
        $skippedCat = 0;
        foreach ($plan['toAdd'] as $tool) {
            $catId = $catMap[$tool['category']] ?? 0;
            if ($catId <= 0) {
                $skippedCat++;
                continue;
            }
            $maxSort += 10;
            Database::insert('plugin_nav_sites', [
                'name'        => $tool['name'],
                'url'         => $tool['url'],
                'category_id' => $catId,
                'description' => $tool['description'],
                'price'       => $tool['price'],
                'sort_order'  => $maxSort,
                'status'      => 1,
                'source'      => 'preset',
                'created_at'  => $now,
                'updated_at'  => $now,
            ]);
            $inserted++;
        }

        // 只删除明确失效（HEAD+GET 双次 404/410）的站点
        $deleted = 0;
        foreach ($plan['toRemove'] as $site) {
            Database::delete('plugin_nav_sites', 'id = ?', [(int)$site['id']]);
            $deleted++;
        }

        PluginConfigRepository::set('daohangzhuti', 'preset_source_url', $url);
        PluginConfigRepository::set('daohangzhuti', 'preset_updated_at', $now);

        $stats = $plan['stats'];
        return Response::success([
            'ok'          => true,
            'added'       => $inserted,
            'removed'     => $deleted,
            'skipped_cat' => $skippedCat,
            'total'       => count($existingSites) + $inserted - $deleted,
            'probed'      => $stats['probed'],
            'unreachable' => $stats['unreachable'],
            'crawled'     => $stats['crawled'],
            'crawl_error' => $stats['crawl_error'],
        ]);
    }

    /**
     * 从开放目录批量扩充站点（只新增，绝不修改/删除已有数据）。
     *
     * 数据源固定为 bestofai.io 开放索引，避免任意 URL 造成服务端请求伪造；
     * 新条目 source=expanded，后续「同步预设数据」不会把它们当旧预设删掉。
     */
    public static function expandPresets(Request $request): Response
    {
        Auth::admin($request);
        $limit = max(1, min(2000, $request->getInt('limit', 800)));
        $source = trim((string)$request->getString('source'));
        if ($source !== '' && parse_url($source, PHP_URL_HOST) !== 'bestofai.io') {
            return Response::error('数据源仅支持 bestofai.io', 400);
        }

        $existing = [];
        foreach (Database::fetchAll('SELECT url FROM plugin_nav_sites') as $row) {
            $key = NavPresetUpdater::normalizeUrl((string)$row['url']);
            if ($key !== '') {
                $existing[$key] = true;
            }
        }
        try {
            $result = NavPresetAggregator::collect($existing, $limit, $source !== '' ? $source : null);
        } catch (\RuntimeException $e) {
            return Response::error('扩充失败：' . $e->getMessage(), 400);
        } catch (\Throwable $e) {
            \Hublog\Core\Logger::error('[nav expandPresets] ' . $e->getMessage());
            return Response::error('扩充失败，请稍后重试', 500);
        }

        $catMap = [];
        foreach (Database::fetchAll('SELECT id, name FROM plugin_nav_categories') as $c) {
            $catMap[(string)$c['name']] = (int)$c['id'];
        }
        $fallback = NavPresetUpdater::FALLBACK_CATEGORY;
        if (!isset($catMap[$fallback])) {
            $catMap[$fallback] = (int)Database::insert('plugin_nav_categories', [
                'name' => $fallback,
                'description' => '开放目录补充收录',
                'icon' => 'sparkles',
                'sort_order' => 110,
                'status' => 1,
            ]);
        }

        $now = date('Y-m-d H:i:s');
        $inserted = 0;
        $maxSort = (int)Database::fetchColumn('SELECT COALESCE(MAX(sort_order),0) FROM plugin_nav_sites');
        foreach ($result['items'] as $item) {
            $catId = $catMap[(string)$item['category']] ?? $catMap[$fallback];
            $maxSort += 10;
            try {
                Database::insert('plugin_nav_sites', [
                    'name' => $item['name'],
                    'url' => $item['url'],
                    'category_id' => $catId,
                    'description' => $item['description'],
                    'price' => $item['price'],
                    'sort_order' => $maxSort,
                    'status' => 1,
                    'source' => 'expanded',
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
                $inserted++;
            } catch (\Throwable $e) {
                // 网址唯一键冲突或单条异常不影响其余条目
                continue;
            }
        }
        PluginConfigRepository::set('daohangzhuti', 'preset_expanded_at', $now);
        return Response::success([
            'ok' => true,
            'added' => $inserted,
            'scanned' => $result['stats']['scanned'],
            'total' => (int)Database::fetchColumn('SELECT COUNT(*) FROM plugin_nav_sites'),
        ], '扩充完成');
    }

    /**
     * 一键同步预设数据：新增站点、更新已有预设站点信息、删除已下线的预设站点。
     * 管理员鉴权；用户提交的站点（source=user）绝不删除。
     */
    public static function importPresets(Request $request): Response
    {
        Auth::admin($request);
        [$preset] = self::loadPreset();
        if ($preset === null) {
            return Response::error('预设数据不存在或格式错误，请先点「更新预设数据」');
        }

        // 已有分类/网址与来源，保证幂等且能区分预设/用户数据
        $catMap = [];
        foreach (Database::fetchAll('SELECT id, name FROM plugin_nav_categories') as $row) {
            $catMap[(string)$row['name']] = (int)$row['id'];
        }
        $existing = [];
        foreach (Database::fetchAll('SELECT id, url, source FROM plugin_nav_sites') as $row) {
            $existing[(string)$row['url']] = [
                'id' => (int)$row['id'],
                'source' => (string)($row['source'] ?? 'user'),
            ];
        }

        $createdCats = 0;
        foreach ($preset['categories'] as $c) {
            $name = trim((string)($c['name'] ?? ''));
            if ($name === '' || isset($catMap[$name])) {
                continue;
            }
            $catMap[$name] = (int)Database::insert('plugin_nav_categories', [
                'name' => mb_substr($name, 0, 50),
                'name_en' => self::PRESET_CATEGORY_EN[$name] ?? null,
                'description' => (string)($c['description'] ?? ''),
                'icon' => mb_substr((string)($c['icon'] ?? ''), 0, 100),
                'sort_order' => (int)($c['sort_order'] ?? 0),
                'status' => 1,
            ]);
            $createdCats++;
        }

        $createdSites = 0;
        $updatedSites = 0;
        $skipped = 0;
        $now = date('Y-m-d H:i:s');
        $version = (string)($preset['version'] ?? '');
        // version 用于 datetime 字段（核对日期）：从形如 2026-12-06-bulk 的版本号中提取日期部分，
        // 完全非日期格式时回落到今天，避免把整串写进 datetime 列导致 SQLSTATE[22007]。
        $checkDate = preg_match('/^(\d{4}-\d{2}-\d{2})/', $version, $dm) ? $dm[1] : date('Y-m-d');
        $presetUrls = [];

        foreach ($preset['sites'] as $s) {
            $name = trim((string)($s['name'] ?? ''));
            $url = trim((string)($s['url'] ?? ''));
            if ($name === '' || $url === '') {
                $skipped++;
                continue;
            }
            $catName = (string)($s['category'] ?? '');
            $categoryId = $catMap[$catName] ?? 0;
            if ($categoryId <= 0) {
                $skipped++;
                continue;
            }
            $presetUrls[$url] = true;
            $fields = [
                'name' => mb_substr($name, 0, 100),
                'category_id' => $categoryId,
                'description' => (string)($s['description'] ?? ''),
                'best_for' => (string)($s['best_for'] ?? ''),
                'not_for' => (string)($s['not_for'] ?? ''),
                'price' => mb_substr((string)($s['price'] ?? ''), 0, 100),
                'free_tier' => mb_substr((string)($s['free_tier'] ?? ''), 0, 100),
                'sort_order' => (int)($s['sort_order'] ?? 0),
                'price_checked_at' => $checkDate,
                'last_verified_at' => $checkDate,
                'updated_at' => $now,
            ];

            if (isset($existing[$url])) {
                // 用户提交的站点只跳过，绝不覆盖；预设来源的同步最新字段
                if ($existing[$url]['source'] !== 'preset') {
                    $skipped++;
                    continue;
                }
                Database::update('plugin_nav_sites', $fields, 'id = ?', [$existing[$url]['id']]);
                $updatedSites++;
                continue;
            }

            Database::insert('plugin_nav_sites', array_merge($fields, [
                'url' => $url,
                'status' => 1,
                'source' => 'preset',
                'created_at' => $now,
            ]));
            $existing[$url] = ['id' => 0, 'source' => 'preset'];
            $createdSites++;
        }

        // 删除已下线的预设站点：只删 source=preset 且不在本轮数据里的，用户数据一律保留
        $removedSites = 0;
        foreach (Database::fetchAll("SELECT id, url FROM plugin_nav_sites WHERE source = 'preset'") as $row) {
            if (!isset($presetUrls[(string)$row['url']])) {
                Database::delete('plugin_nav_sites', 'id = ?', [(int)$row['id']]);
                $removedSites++;
            }
        }

        return Response::success([
            'ok' => true,
            'version' => $version,
            'categories' => $createdCats,
            'sites' => $createdSites,
            'updated' => $updatedSites,
            'removed' => $removedSites,
            'skipped' => $skipped,
            'total_categories' => count($catMap),
            'total_sites' => count($presetUrls),
        ]);
    }

    private static function validSite(string $name, string $url): bool
    {
        if ($name === '' || filter_var($url, FILTER_VALIDATE_URL) === false) {
            return false;
        }
        return in_array(strtolower((string)parse_url($url, PHP_URL_SCHEME)), ['http', 'https'], true);
    }
}
