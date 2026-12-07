<?php
/**
 * 导航预设增量更新服务
 *
 * 一键更新时只做两件事（严格保护已有站点，SEO/收录友好）：
 *   1. 新增：从社区维护的 AI 工具列表采集，URL 归一化后只入库本地没有的
 *   2. 删除：对已有站点做保守失效探测，明确 404/410（HEAD + GET 双次复核）才删
 *
 * 硬性约束：
 *   - 已存在站点的名称/网址/描述/价格一律不 UPDATE、不覆盖
 *   - 超时 / DNS 失败 / 连接拒绝 / 403 / 405 / 429 / 5xx 一律视为存活，绝不误删
 *   - 数据缺失不影响已有站点（数据源没有的站点保留，不按"未收录"删除）
 */
declare(strict_types=1);

namespace Hublog\Plugin\daohangzhuti;

final class NavPresetUpdater
{
    /** 默认采集源：社区维护的 AI 工具列表（gh-proxy 已不通，改用可达的 gcore.jsdelivr CDN） */
    public const DEFAULT_SOURCE =
        'https://gcore.jsdelivr.net/gh/ikaijua/Awesome-AITools@master/README.md';

    /**
     * 数据源英文分类 → 本站分类。
     * 目标是把数据尽量全地收进来（搜索结果越丰富越好），因此映射面放宽。
     * 未命中的分类不丢弃，统一归入「其他 AI 工具」兜底分类（由调用方确保存在）。
     */
    private const CATEGORY_MAP = [
        // 对话助手
        'ai assistants'            => '对话助手',
        'general llm applications' => '对话助手',
        'decision models'          => '对话助手',
        // AI 编程
        'coding agents'            => 'AI 编程',
        'code review'              => 'AI 编程',
        // AI Agent（独立大类）
        'ai agent'                 => 'AI Agent',
        'agent workspaces'         => 'AI Agent',
        'agent frameworks'         => 'AI Agent',
        'agent memory'             => 'AI Agent',
        'agent skills'             => 'AI Agent',
        'browser & computer'       => 'AI Agent',
        'ai security'              => 'AI Agent',
        // 图像生成
        'image creation'           => '图像生成',
        'ui design'                => '图像生成',
        // 视频生成
        'video creation'           => '视频生成',
        'video content summary'    => '视频生成',
        // 音频与语音
        'speech recognition'       => '音频与语音',
        'text to speech'           => '音频与语音',
        'voice cloning'            => '音频与语音',
        'speech processing'        => '音频与语音',
        'ai music'                 => '音频与语音',
        'music'                    => '音频与语音',
        'speech'                   => '音频与语音',
        'voice'                    => '音频与语音',
        // 资讯与研究
        'academic research'        => '资讯与研究',
        'ai news'                  => '资讯与研究',
        'ai detection'             => '资讯与研究',
        'research'                 => '资讯与研究',
        // 模型与平台
        'open source llms'         => '模型与平台',
        'llm leaderboard'          => '模型与平台',
        'ai infrastructure'        => '模型与平台',
        'gpu programming'          => '模型与平台',
        'llm prompts'              => '模型与平台',
        'llm training'             => '模型与平台',
        'llm inference'            => '模型与平台',
        // 效率与办公
        'office collaboration'     => '效率与办公',
        'ai finance'               => '效率与办公',
        'writing'                  => '效率与办公',
        'translation'              => '效率与办公',
        'ocr'                      => '效率与办公',
        // 其他
        'humanoid robots'          => '其他 AI 工具',
        'embodied ai'              => '其他 AI 工具',
    ];

    /** 未匹配到上述分类时的兜底分类名 */
    public const FALLBACK_CATEGORY = '其他 AI 工具';

    private const UA = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 '
                     . '(KHTML, like Gecko) Chrome/124.0 Safari/537.36';

    /** URL 归一化：去协议、去 www、去尾斜杠、小写，用于去重比对 */
    public static function normalizeUrl(string $url): string
    {
        $u = strtolower(trim($url));
        $u = preg_replace('#^https?://#', '', $u) ?? $u;
        $u = preg_replace('#^www\.#', '', $u) ?? $u;
        return rtrim($u, '/');
    }

    /**
     * 分析：采集数据源 + 失效探测，产出「要新增」与「要删除」清单。不做任何写操作。
     * @param string $sourceUrl 采集源
     * @param array $existingSites 数据库现有站点，每项含 id/url/source/name
     * @return array{toAdd:array, toRemove:array, stats:array}
     */
    public static function analyze(string $sourceUrl, array $existingSites): array
    {
        @set_time_limit(300);

        // 现有站点索引（归一化 URL）
        $existing = [];
        foreach ($existingSites as $s) {
            $key = self::normalizeUrl((string)($s['url'] ?? ''));
            if ($key !== '') {
                $existing[$key] = true;
            }
        }

        // 1. 采集数据源 → 只取本地没有的
        $crawlError = null;
        $fresh = [];
        $toAdd = [];
        try {
            $fresh = self::crawl($sourceUrl);
            foreach ($fresh as $tool) {
                $key = self::normalizeUrl($tool['url']);
                if ($key === '' || isset($existing[$key])) {
                    continue; // 已存在：名称/网址/描述一律不动
                }
                $existing[$key] = true; // 防止数据源内自身重复
                $toAdd[] = $tool;
            }
        } catch (\Throwable $e) {
            $crawlError = $e->getMessage();
        }

        // 2. 失效探测：HEAD 判 404/410 的，再 GET 复核一次，双次确认才删
        $probeUrls = [];
        foreach ($existingSites as $s) {
            $url = (string)($s['url'] ?? '');
            if (preg_match('#^https?://#i', $url)) {
                $probeUrls[] = $url;
            }
        }
        $headCodes = self::probeUrls($probeUrls, false);
        $suspect = [];
        foreach ($headCodes as $url => $code) {
            if (in_array((int)$code, [404, 410], true)) {
                $suspect[] = $url;
            }
        }
        $suspect = array_slice($suspect, 0, 30); // 单次最多复核 30 个，防误判规模过大

        $getCodes = self::probeUrls($suspect, true);
        $deadUrls = [];
        foreach ($getCodes as $url => $code) {
            if (in_array((int)$code, [404, 410], true)) {
                $deadUrls[$url] = true;
            }
        }

        $toRemove = [];
        foreach ($existingSites as $s) {
            $url = (string)($s['url'] ?? '');
            if (isset($deadUrls[$url])) {
                $toRemove[] = $s;
            }
        }

        // 安全闸：单次删除超过现有 30% 时，只保留前 30% 候选，避免异常批量误删
        $maxRemove = (int)floor(count($existingSites) * 0.3);
        if (count($toRemove) > $maxRemove) {
            $toRemove = array_slice($toRemove, 0, max(1, $maxRemove));
        }

        $unknown = 0;
        foreach ($headCodes as $code) {
            if ($code === null) {
                $unknown++;
            }
        }

        return [
            'toAdd' => $toAdd,
            'toRemove' => $toRemove,
            'stats' => [
                'crawled'     => count($fresh),
                'added'       => count($toAdd),
                'removed'     => count($toRemove),
                'probed'      => count($probeUrls),
                'unreachable' => $unknown,
                'crawl_error' => $crawlError,
            ],
        ];
    }

    /** 爬取社区列表，返回标准化工具数组 */
    private static function crawl(string $sourceUrl): array
    {
        if (!preg_match('#^https?://#i', $sourceUrl)) {
            throw new \RuntimeException('采集源地址必须以 http(s) 开头');
        }
        $ctx = stream_context_create([
            'http' => [
                'timeout' => 25,
                'header' => "User-Agent: " . self::UA . "\r\n",
                'follow_location' => 1,
                'max_redirects' => 5,
            ],
        ]);
        $raw = @file_get_contents($sourceUrl, false, $ctx);
        if ($raw === false || strlen($raw) < 1000 || strlen($raw) > 3 * 1024 * 1024) {
            throw new \RuntimeException('采集源不可访问或内容异常');
        }

        $tools = [];
        $seen = [];
        $sourceCategory = null;
        foreach (preg_split('/\r\n|\r|\n/', $raw) ?: [] as $line) {
            $line = trim($line);
            if (str_starts_with($line, '### ')) {
                $sourceCategory = self::mapCategory(substr($line, 4));
                continue;
            }
            if ($sourceCategory === null || !str_starts_with($line, '|')) {
                continue;
            }
            $cells = array_map('trim', explode('|', trim($line, "| \t")));
            if (count($cells) < 3) {
                continue;
            }
            $name = self::cleanText($cells[0]);
            $desc = self::cleanText($cells[1] ?? '');
            if ($name === '' || strcasecmp($name, 'Name') === 0 || str_starts_with($name, '---')) {
                continue;
            }
            $url = self::pickUrl($cells[2]);
            if ($url === null) {
                continue;
            }
            if (filter_var($url, FILTER_VALIDATE_URL) === false) {
                continue;
            }
            $key = self::normalizeUrl($url);
            if ($key === '' || isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $fee = $cells[3] ?? '';
            $price = '';
            if (stripos($fee, 'free/paid') !== false) {
                $price = '免费 / 付费';
            } elseif (stripos($fee, 'free') === 0) {
                $price = '免费';
            }
            $tools[] = [
                'category'    => $sourceCategory,
                'name'        => mb_substr($name, 0, 100),
                'url'         => $url,
                'description' => mb_substr($desc, 0, 300),
                'price'       => $price,
            ];
        }
        return $tools;
    }

    /**
     * 从 Links 列挑出最能代表产品官网的链接。
     * 数据源标记多样（URL/Website/Official/GitHub/API...），只看 [URL] 会漏掉大量开源工具。
     * 优先级：明确官网标记 → 非代码托管的品牌域名 → GitHub/HuggingFace 兜底（开源项目本身即官网）。
     */
    private static function pickUrl(string $links): ?string
    {
        $found = [];
        if (preg_match_all('#\[([^\]]{1,30})\]\((https?://[^)\s]+)\)#i', $links, $ms, PREG_SET_ORDER)) {
            foreach ($ms as $m) {
                $tag = $m[1];
                $url = rtrim($m[2], '/');
                if (stripos($url, 'img.shields.io') !== false
                    || stripos($url, 'github.com/ikaijua') !== false) {
                    continue; // 徽章与仓库自身讨论链接，不是产品
                }
                $prio = 6;
                if (preg_match('#^(url|website|official site|official overview)$#i', $tag)) {
                    $prio = 0;
                } elseif (preg_match('#^(kimi|moonshot ai|foundry|workers ai)$#i', $tag)) {
                    $prio = 1;
                } elseif (strcasecmp($tag, 'site/demo') === 0) {
                    $prio = 2;
                } elseif (stripos($tag, 'api') === 0) {
                    $prio = 3;
                } elseif (strcasecmp($tag, 'github') === 0) {
                    $prio = 8;
                } elseif (stripos($tag, 'hugging') !== false) {
                    $prio = 9;
                }
                $found[] = ['prio' => $prio, 'url' => $url];
            }
        }
        if ($found === []) {
            return null;
        }
        usort($found, static fn(array $a, array $b): int => $a['prio'] <=> $b['prio']);
        // 官网标记直接采用
        if ($found[0]['prio'] === 0) {
            return $found[0]['url'];
        }
        // 品牌域名（排除代码托管/文档/论文站）
        foreach ($found as $item) {
            $host = self::normalizeUrl($item['url']);
            $host = explode('/', $host)[0];
            $bad = false;
            foreach (['github.com', 'huggingface.co', 'github.io', 'arxiv.org', 'readthedocs'] as $b) {
                if (stripos($host, $b) !== false) {
                    $bad = true;
                    break;
                }
            }
            if (!$bad) {
                return $item['url'];
            }
        }
        return $found[0]['url']; // 兜底：GitHub 项目页
    }

    /** 清理 Markdown 标记 */
    private static function cleanText(string $s): string
    {
        $s = preg_replace('#\[([^\]]+)\]\([^)]+\)#', '$1', $s) ?? $s;
        $s = preg_replace('#<br\s*/?>#i', ' ', $s) ?? $s;
        $s = strip_tags($s);
        $s = str_replace(['**', '`', '🌟', '🌱', '|'], '', $s);
        $s = preg_replace('/\s+/u', ' ', $s) ?? $s;
        return trim($s);
    }

    /** 数据源分类 → 本站分类；未命中统一归入兜底分类（保证数据全收） */
    private static function mapCategory(string $src): string
    {
        $s = strtolower($src);
        foreach (self::CATEGORY_MAP as $needle => $target) {
            if (strpos($s, $needle) !== false) {
                return $target;
            }
        }
        return self::FALLBACK_CATEGORY;
    }

    /**
     * 并发探测 URL 状态码。只返回明确拿到的 HTTP 码；超时/连接失败返回 null。
     * @param bool $withBody true=GET 复核（读少量字节），false=HEAD
     * @return array<string,int|null>
     */
    private static function probeUrls(array $urls, bool $withBody): array
    {
        $result = [];
        if (function_exists('curl_init')) {
            $multi = curl_multi_init();
            $handles = [];
            foreach ($urls as $u) {
                $ch = curl_init($u);
                curl_setopt_array($ch, [
                    CURLOPT_NOBODY => !$withBody,
                    CURLOPT_RANGE => $withBody ? '0-1023' : null,
                    CURLOPT_FOLLOWLOCATION => true,
                    CURLOPT_MAXREDIRS => 3,
                    CURLOPT_TIMEOUT => 8,
                    CURLOPT_CONNECTTIMEOUT => 4,
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_USERAGENT => self::UA,
                    CURLOPT_SSL_VERIFYPEER => false,
                    CURLOPT_SSL_VERIFYHOST => false,
                ]);
                curl_multi_add_handle($multi, $ch);
                $handles[$u] = $ch;
            }
            $running = null;
            do {
                curl_multi_exec($multi, $running);
                if ($running) {
                    curl_multi_select($multi, 0.2);
                }
            } while ($running > 0);
            foreach ($handles as $u => $ch) {
                $errno = curl_errno($ch);
                $result[$u] = $errno ? null : (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
                curl_multi_remove_handle($multi, $ch);
                curl_close($ch);
            }
            curl_multi_close($multi);
            return $result;
        }

        foreach (array_slice($urls, 0, 40) as $u) {
            $ctx = stream_context_create(['http' => [
                'method' => $withBody ? 'GET' : 'HEAD',
                'timeout' => 5,
                'header' => "User-Agent: " . self::UA . "\r\n",
                'ignore_errors' => true,
            ]]);
            $fp = @fopen($u, 'rb', false, $ctx);
            if ($fp === false) {
                $result[$u] = null;
                continue;
            }
            $meta = stream_get_meta_data($fp);
            $code = 0;
            foreach (($meta['wrapper_data'] ?? []) as $h) {
                if (preg_match('#^HTTP/\S+\s+(\d{3})#', $h, $m)) {
                    $code = (int)$m[1];
                }
            }
            fclose($fp);
            $result[$u] = $code > 0 ? $code : null;
        }
        return $result;
    }
}
