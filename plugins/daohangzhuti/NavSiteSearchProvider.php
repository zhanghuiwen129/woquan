<?php
/**
 * 导航站点搜索提供者（2026-12-07 搜索专项 A1-A7）
 *
 * 实现 SearchProviderInterface，供 /api/search?scope=nav 与导航 SSR /sites?q= 共用。
 * 算法：LIKE 放宽召回 + PHP 加权打分（名称/同义词/拼音/分类/描述）+ 拼音同义词 + suggest。
 * 纯 PHP 零依赖，302 条数据全表 < 10ms。
 *
 * 【决策1】导航主题游客免费：全字段公开，无 paywall 分支。
 */

declare(strict_types=1);

namespace Hublog\Plugin\daohangzhuti;

use Hublog\Core\Database;
use Hublog\Core\SearchProviderInterface;
use Hublog\Core\Logger;
use Hublog\Core\SettingsRepository;
use Hublog\Core\UrlRule;

final class NavSiteSearchProvider implements SearchProviderInterface
{
    /** 词典延迟加载 */
    private static ?array $dict = null;

    public function search(string $q, int $page, int $limit, array $filters = []): array
    {
        $q = trim($q);
        if ($q === '') {
            return ['items' => [], 'total' => 0, 'facets' => [], 'pagination' => []];
        }
        $catId = (int)($filters['category_id'] ?? 0);
        $sort = (string)($filters['sort'] ?? '');
        $page = max(1, $page);
        $limit = max(1, min(100, $limit));

        // 1) 放宽召回：把查询词 + 同义词 + 拼音展开成多个候选词，用 LIKE OR 拉回候选集
        $terms = $this->expandTerms($q);
        [$where, $args] = $this->buildWhere($terms, $catId);
        try {
            $rows = Database::fetchAll(
                'SELECT s.*, c.name AS category_name FROM plugin_nav_sites s '
                . 'LEFT JOIN plugin_nav_categories c ON c.id = s.category_id '
                . "WHERE {$where} ORDER BY s.id ASC LIMIT 1000",
                $args
            );
        } catch (\Throwable $e) {
            Logger::warning('[NavSearch] 查询失败: ' . $e->getMessage());
            return ['items' => [], 'total' => 0, 'facets' => [], 'pagination' => []];
        }

        // 2) 加权打分（仅 q 非空时），过滤 0 分词，排序
        $scored = [];
        foreach ($rows as $row) {
            $score = $this->score($row, $q, $terms);
            if ($score > 0) {
                $row['_score'] = $score;
                $scored[] = $row;
            }
        }
        usort($scored, static function ($a, $b) use ($sort): int {
            if ($a['_score'] !== $b['_score']) {
                return $b['_score'] <=> $a['_score'];
            }
            // 同分按 sort 或热度兜底
            if ($sort === 'new') {
                return strcmp((string)($b['created_at'] ?? ''), (string)($a['created_at'] ?? ''));
            }
            if ($sort === 'free') {
                $af = stripos((string)($a['price'] ?? ''), 'free') === 0 ? 1 : 0;
                $bf = stripos((string)($b['price'] ?? ''), 'free') === 0 ? 1 : 0;
                if ($af !== $bf) {
                    return $bf <=> $af;
                }
            }
            return ((int)($b['clicks'] ?? 0)) <=> ((int)($a['clicks'] ?? 0));
        });

        $total = count($scored);
        $offset = ($page - 1) * $limit;
        $slice = array_slice($scored, $offset, $limit);
        // 转成统一 items 结构（含站内详情链接所需 id）；详情路径与后台网址自定义规则同源
        $navSettings = SettingsRepository::all();
        $items = [];
        foreach ($slice as $row) {
            $items[] = [
                'id' => (int)$row['id'],
                'title' => (string)$row['name'],
                'name' => (string)$row['name'],
                'description' => (string)($row['description'] ?? ''),
                'best_for' => (string)($row['best_for'] ?? ''),
                'price' => (string)($row['price'] ?? ''),
                'category_id' => (int)($row['category_id'] ?? 0),
                'category_name' => (string)($row['category_name'] ?? ''),
                'clicks' => (int)($row['clicks'] ?? 0),
                'url' => UrlRule::render('site', ['id' => (int)$row['id']], $navSettings),
                'score' => (int)$row['_score'],
            ];
        }
        // 搜索词日志（降级版，try/catch 内部吞异常，绝不影响结果）
        try {
            SearchLogger::log($q, $total, [
                'category_id' => $catId, 'sort' => $sort, 'page' => $page,
                'uid' => (int)($filters['uid'] ?? 0),
            ]);
        } catch (\Throwable $e) {
            // 静默
        }
        return [
            'items' => $items,
            'total' => $total,
            'facets' => $this->facets($scored),
            'pagination' => [
                'page' => $page, 'limit' => $limit, 'total' => $total,
                'pages' => (int)ceil($total / $limit), 'has_more' => ($offset + $limit) < $total,
            ],
        ];
    }

    public function suggest(string $q, int $limit): array
    {
        $q = mb_strtolower(trim($q));
        if ($q === '') {
            return [];
        }
        $dict = self::dict();
        $out = [];
        // 1) 站点名前缀/包含
        try {
            $like = '%' . str_replace(['%', '_'], ['\\%', '\\_'], $q) . '%';
            $rows = Database::fetchAll(
                'SELECT id, name FROM plugin_nav_sites WHERE status = 1 AND name LIKE ? ORDER BY clicks DESC LIMIT ?',
                [$like, $limit]
            );
            foreach ($rows as $r) {
                $out[] = ['label' => (string)$r['name'], 'value' => (string)$r['name'], 'entity' => 'site'];
            }
        } catch (\Throwable $e) {
            // 降级：继续走词典建议
        }
        // 2) 分类/词典词补充
        foreach ($dict['pinyin'] ?? [] as $word => $py) {
            if (count($out) >= $limit) {
                break;
            }
            $pyText = is_array($py) ? implode(' ', $py) : (string)$py;
            if (mb_stripos((string)$word, $q) !== false || mb_stripos($pyText, $q) !== false) {
                $out[] = ['label' => (string)$word, 'value' => (string)$word, 'entity' => 'category'];
            }
        }
        // 去重
        $seen = [];
        return array_values(array_filter($out, static function ($x) use (&$seen) {
            $k = $x['entity'] . '|' . $x['value'];
            if (isset($seen[$k])) {
                return false;
            }
            $seen[$k] = true;
            return true;
        }));
    }

    public function capabilities(): array
    {
        return ['facets' => ['category_id', 'price'], 'sorts' => ['new', 'hot', 'free'], 'pinyin' => true, 'suggest' => true];
    }

    /**
     * 供 SSR /sites?q= 复用的统一口径（A1：SSR 与 API 同一展开规则）。
     * 返回 [放宽后的 WHERE 片段, 绑定参数, 展开词列表]，SSR 可据此取数后自行渲染卡片。
     *
     * @return array{0:string,1:array,2:array<string>}
     */
    public static function ssrWhere(string $q, int $catId): array
    {
        $self = new self();
        $terms = $self->expandTerms(trim(mb_strtolower($q)));
        [$where, $args] = $self->buildWhere($terms, $catId);
        // buildWhere 用了 s. 前缀，SSR 的 sites() 也是 s. 前缀，可直接复用
        return [$where, $args, $terms];
    }

    /** 供 SSR 对单行打分（与 API 同一权重），q 为空返回 0。 */
    public static function ssrScore(array $row, string $q, array $terms): int
    {
        return (new self())->score($row, $q, $terms);
    }

    // ── 内部实现 ─────────────────────────────────────────────────────────

    /** 加载词典（只加载一次） */
    private static function dict(): array
    {
        if (self::$dict === null) {
            $file = __DIR__ . '/search_dict.php';
            $data = is_file($file) ? require $file : [];
            self::$dict = is_array($data) ? $data : ['pinyin' => [], 'synonyms' => []];
        }
        return self::$dict;
    }

    /** 把查询词扩展成同义词/拼音候选（用于放宽 LIKE 召回） */
    private function expandTerms(string $q): array
    {
        $q = mb_strtolower(trim($q));
        $terms = [$q];
        $dict = self::dict();
        // 同义词：查询词本身或某规范词的别名命中时，加入该规范词及其全部别名
        foreach ($dict['synonyms'] ?? [] as $canonical => $aliases) {
            if ($canonical === $q || in_array($q, array_map('mb_strtolower', $aliases), true)) {
                $terms[] = mb_strtolower((string)$canonical);
                foreach ($aliases as $a) {
                    $terms[] = mb_strtolower((string)$a);
                }
            }
        }
        // 拼音：查询词命中某中文词的拼音时，加入该中文词
        foreach ($dict['pinyin'] ?? [] as $word => $py) {
            $pyList = preg_split('/\s+/', mb_strtolower($py)) ?: [];
            if (in_array($q, $pyList, true)) {
                $terms[] = (string)$word;
            }
        }
        return array_values(array_unique(array_filter($terms)));
    }

    /**
     * 构建放宽 WHERE：多候选词 AND 分组 + 字段 OR（跨 MySQL/SQLite 的 ESCAPE '!'）。
     * 字段覆盖 name / description / best_for / url / 分类名（LEFT JOIN）。
     */
    private function buildWhere(array $terms, int $catId): array
    {
        $where = ['s.status = 1'];
        $args = [];
        if ($catId > 0) {
            $where[] = 's.category_id = ?';
            $args[] = $catId;
        }
        $orParts = [];
        foreach ($terms as $term) {
            $like = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $term) . '%';
            $orParts[] = '(s.name LIKE ? ESCAPE \'!\' OR s.description LIKE ? ESCAPE \'!\' OR s.best_for LIKE ? ESCAPE \'!\' OR s.url LIKE ? ESCAPE \'!\' OR c.name LIKE ? ESCAPE \'!\')';
            array_push($args, $like, $like, $like, $like, $like);
        }
        if ($orParts) {
            $where[] = '(' . implode(' OR ', $orParts) . ')';
        }
        return [implode(' AND ', $where), $args];
    }

    /** 加权打分：名称全等+100 / 前缀+40 / 含+20；同义词+15；拼音+10；best_for+8；分类+6；描述+3 */
    private function score(array $row, string $q, array $terms): int
    {
        $q = mb_strtolower(trim($q));
        $name = mb_strtolower((string)($row['name'] ?? ''));
        $desc = mb_strtolower((string)($row['description'] ?? ''));
        $best = mb_strtolower((string)($row['best_for'] ?? ''));
        $cat = mb_strtolower((string)($row['category_name'] ?? ''));
        $score = 0;
        if ($name === $q) {
            $score += 100;
        } elseif ($name !== '' && mb_strpos($name, $q) === 0) {
            $score += 40;
        } elseif (mb_strpos($name, $q) !== false) {
            $score += 20;
        }
        // 同义词命中
        $dict = self::dict();
        foreach ($dict['synonyms'] ?? [] as $canonical => $aliases) {
            if (mb_strpos($name, mb_strtolower((string)$canonical)) !== false
                || in_array($q, array_map('mb_strtolower', $aliases), true)) {
                $score += 15;
                break;
            }
        }
        // 拼音命中（词的拼音列表包含查询词，且该词出现在 name/cat）
        foreach ($dict['pinyin'] ?? [] as $word => $py) {
            $pyList = preg_split('/\s+/', mb_strtolower($py)) ?: [];
            if (in_array($q, $pyList, true)
                && (mb_strpos($name, (string)$word) !== false || mb_strpos($cat, (string)$word) !== false)) {
                $score += 10;
                break;
            }
        }
        if ($best !== '' && mb_strpos($best, $q) !== false) {
            $score += 8;
        }
        if ($cat !== '' && mb_strpos($cat, $q) !== false) {
            $score += 6;
        }
        if ($desc !== '' && mb_strpos($desc, $q) !== false) {
            $score += 3;
        }
        // 多候选词命中但主 q 未直接命中时，给一个基础分（保证同义词/拼音召回的结果不被 0 分过滤）
        if ($score === 0 && count($terms) > 1) {
            $score = 1;
        }
        return $score;
    }

    /** 分类 facet 统计 */
    private function facets(array $rows): array
    {
        $counts = [];
        foreach ($rows as $r) {
            $c = (string)($r['category_name'] ?? '');
            if ($c !== '') {
                $counts[$c] = ($counts[$c] ?? 0) + 1;
            }
        }
        return ['category' => $counts];
    }
}
