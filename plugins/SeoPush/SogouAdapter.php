<?php
/**
 * 搜狗站长推送（二手资料，端点做成后台可配置）
 * POST {endpoint}?site={site}&token={token}&type=n&app=web
 * Content-Type: text/plain，每行一个 URL，单次 ≤ 2000（软上限），日 1-10000。
 * 强制节流：两次请求间隔 ≥ seo_push_sogou_min_interval_sec（默认 10 秒），
 * 由 PushService 在发请求前统一执行。
 * 设置页注明"以你搜狗站长后台显示为准"。
 */
declare(strict_types=1);

namespace Hublog\Plugin\SeoPush;

final class SogouAdapter implements EngineAdapter
{
    public function name(): string
    {
        return 'sogou';
    }

    public function isConfigured(array $cfg): bool
    {
        return Config::flag($cfg, 'seo_push_sogou_enabled')
            && trim(Config::get($cfg, 'seo_push_sogou_site')) !== ''
            && Config::get($cfg, 'seo_push_sogou_token') !== ''
            && Config::get($cfg, 'seo_push_sogou_endpoint') !== '';
    }

    public function batchSize(array $cfg): int
    {
        return min(2000, Config::positiveInt($cfg, 'seo_push_sogou_batch', 2000));
    }

    public function dailyCap(array $cfg): ?int
    {
        return Config::positiveInt($cfg, 'seo_push_sogou_daily_cap', 10000);
    }

    public function buildRequest(array $urls, array $cfg): array
    {
        $urls = array_values($urls);
        if (count($urls) > 2000) {
            throw new \InvalidArgumentException('搜狗单次最多推送 2000 条 URL');
        }
        $endpoint = rtrim(Config::get($cfg, 'seo_push_sogou_endpoint', 'https://zhanzhang.sogou.com/push'), '/');
        $site = trim(Config::get($cfg, 'seo_push_sogou_site'));
        if ($site === '' || preg_match('/[?&#%\s\x00-\x1F]/', $site) === 1) {
            throw new \InvalidArgumentException('搜狗 site 参数非法');
        }
        $type = Config::get($cfg, 'seo_push_sogou_type', 'n');
        if ($type === '') {
            $type = 'n';
        }
        $query = http_build_query([
            'site' => $site,
            'token' => Config::get($cfg, 'seo_push_sogou_token'),
            'type' => $type,
            'app' => 'web',
        ], '', '&', PHP_QUERY_RFC3986);
        return [
            'url' => $endpoint . '?' . $query,
            'content_type' => 'text/plain',
            'body' => implode("\n", $urls),
        ];
    }

    public function parseResponse(int $httpCode, string $body): array
    {
        if ($httpCode !== 200) {
            return ['ok' => false, 'remain' => null, 'error' => '搜狗返回 HTTP ' . $httpCode];
        }
        $data = json_decode($body, true);
        if (is_array($data)) {
            if (isset($data['success']) && (int)$data['success'] <= 0) {
                return [
                    'ok' => false,
                    'remain' => isset($data['remain']) ? (int)$data['remain'] : null,
                    'error' => (string)($data['message'] ?? '搜狗推送失败'),
                ];
            }
            $remain = isset($data['remain']) && is_numeric($data['remain']) ? (int)$data['remain'] : null;
            return ['ok' => true, 'remain' => $remain, 'error' => ''];
        }
        // 少数部署返回纯文本成功提示：只要 200 且非空即按成功处理
        return ['ok' => trim($body) !== '', 'remain' => null, 'error' => ''];
    }
}
