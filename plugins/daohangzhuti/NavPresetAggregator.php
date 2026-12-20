<?php
/**
 * 导航预设聚合器：从公开开放数据扩充工具条目
 *
 * 数据源 bestofai.io/index.json 为社区开放目录（无需登录/密钥），
 * 条目含 name / website / description / category / price / dead。
 * 本类只做「读取 → 归一 → 映射 → 去重 → 限量」，绝不写库。
 */
declare(strict_types=1);

namespace Hublog\Plugin\daohangzhuti;

final class NavPresetAggregator
{
    public const SOURCE = 'https://bestofai.io/index.json';

    /** 分类映射：按关键词顺序命中，未命中统一进「其他 AI 工具」。 */
    private const CATEGORY_RULES = [
        '视频生成' => ['video', 'animation'],
        '图像生成' => ['image', 'photo', 'graphic', 'design', '3d', 'art'],
        '音频与语音' => ['audio', 'music', 'speech', 'voice', 'transcription', 'podcast'],
        'AI 编程' => ['devtool', 'developer', 'code assistant', 'coding', 'app builder'],
        'AI Agent' => ['agent', 'automation', 'workflow'],
        '搜索与研究' => ['search', 'research', 'knowledge', 'academic'],
        '模型与平台' => ['model', 'llm', 'open source', 'infrastructure'],
        '资讯与研究' => ['news', 'learning', 'education', 'directory'],
        '效率与办公' => [
            'writing', 'productivity', 'document', 'meeting', 'email', 'presentation',
            'project', 'business', 'marketing', 'sales', 'seo', 'hr', 'finance',
            'legal', 'crm', 'support', 'social', 'commerce', 'job', 'travel',
            'tax', 'real estate', 'supply', 'manufactur', 'construct', 'compliance',
            'cyber', 'geospatial', 'health', 'medical', 'game',
        ],
    ];

    private const UA = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 '
                     . '(KHTML, like Gecko) Chrome/124.0 Safari/537.36';

    /**
     * @param array<string,true> $existingUrls 已归一化的现有网址（去重用）
     * @return array{items:array<int,array<string,string|int>>,stats:array<string,int>}
     */
    public static function collect(array $existingUrls, int $limit = 800, ?string $source = null): array
    {
        $source = $source ?: self::SOURCE;
        if (!preg_match('#^https?://#i', $source)) {
            throw new \RuntimeException('数据源地址必须以 http(s) 开头');
        }
        $ctx = stream_context_create(['http' => [
            'timeout' => 30,
            'header' => "User-Agent: " . self::UA . "\r\n",
            'follow_location' => 1,
            'max_redirects' => 5,
        ]]);
        $raw = @file_get_contents($source, false, $ctx);
        if (!is_string($raw) || strlen($raw) < 1000 || strlen($raw) > 12 * 1024 * 1024) {
            throw new \RuntimeException('开放数据源不可访问或内容异常');
        }
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            throw new \RuntimeException('开放数据源不是合法 JSON');
        }

        $items = [];
        $seen = $existingUrls;
        $scanned = 0;
        $skippedDead = 0;
        foreach ($data as $row) {
            if (!is_array($row) || ($row['type'] ?? '') !== 'tool' || !empty($row['dead'])) {
                if (is_array($row) && !empty($row['dead'])) {
                    $skippedDead++;
                }
                continue;
            }
            $scanned++;
            $url = trim((string)($row['website'] ?? ''));
            $name = trim((string)($row['name'] ?? ''));
            $desc = trim((string)($row['description'] ?? ''));
            if ($name === '' || $url === '' || filter_var($url, FILTER_VALIDATE_URL) === false
                || !in_array(strtolower((string)parse_url($url, PHP_URL_SCHEME)), ['http', 'https'], true)
                || mb_strlen($desc) < 30) {
                continue;
            }
            $key = NavPresetUpdater::normalizeUrl($url);
            if ($key === '' || isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $items[] = [
                'category' => self::mapCategory((string)($row['category'] ?? '')),
                'name' => mb_substr($name, 0, 100),
                'url' => $url,
                'description' => mb_substr($desc, 0, 500),
                'price' => self::price((string)($row['price'] ?? '')),
                'sort_order' => 100000 + count($items) * 10,
            ];
            if (count($items) >= $limit) {
                break;
            }
        }
        return [
            'items' => $items,
            'stats' => [
                'scanned' => $scanned,
                'added' => count($items),
                'skipped_dead' => $skippedDead,
            ],
        ];
    }

    private static function mapCategory(string $source): string
    {
        $s = strtolower($source);
        foreach (self::CATEGORY_RULES as $target => $needles) {
            foreach ($needles as $needle) {
                if (str_contains($s, $needle)) {
                    return $target;
                }
            }
        }
        return NavPresetUpdater::FALLBACK_CATEGORY;
    }

    private static function price(string $raw): string
    {
        $raw = trim($raw);
        if ($raw === '') {
            return '价格待核实';
        }
        return mb_substr($raw, 0, 100);
    }
}
