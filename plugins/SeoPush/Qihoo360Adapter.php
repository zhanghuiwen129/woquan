<?php
/**
 * 360 搜索推送适配器（默认关闭！）
 *
 * 事实：360 官方自动收录 API 已于 2021-05-10 下线，目前没有可靠的公开推送 API。
 * 本适配器只在站长于后台显式填写 seo_push_360_endpoint（其 360 站长后台若有专属地址）
 * 且打开 seo_push_360_enabled 时才会发起请求；端点默认为空，绝不硬编码
 * data.360.cn / api.so.com 等相互矛盾的二手资料地址。
 *
 * POST {endpoint}?site={site}&token={token}，text/plain 每行一 URL，单次 ≤ 50，本地日配额 500。
 */
declare(strict_types=1);

namespace Hublog\Plugin\SeoPush;

final class Qihoo360Adapter implements EngineAdapter
{
    public function name(): string
    {
        return '360';
    }

    public function isConfigured(array $cfg): bool
    {
        $endpoint = trim(Config::get($cfg, 'seo_push_360_endpoint'));
        return Config::flag($cfg, 'seo_push_360_enabled')
            && $endpoint !== ''
            && trim(Config::get($cfg, 'seo_push_360_site')) !== ''
            && Config::get($cfg, 'seo_push_360_token') !== '';
    }

    public function batchSize(array $cfg): int
    {
        return min(50, Config::positiveInt($cfg, 'seo_push_360_batch', 50));
    }

    public function dailyCap(array $cfg): ?int
    {
        return Config::positiveInt($cfg, 'seo_push_360_daily_cap', 500);
    }

    public function buildRequest(array $urls, array $cfg): array
    {
        $urls = array_values($urls);
        if (count($urls) > 50) {
            throw new \InvalidArgumentException('360 单次最多推送 50 条 URL');
        }
        $endpoint = rtrim(Config::get($cfg, 'seo_push_360_endpoint'), '/');
        if ($endpoint === '') {
            throw new \InvalidArgumentException('360 推送端点未配置（官方 API 已下线）');
        }
        $site = trim(Config::get($cfg, 'seo_push_360_site'));
        if ($site === '' || preg_match('/[?&#%\s\x00-\x1F]/', $site) === 1) {
            throw new \InvalidArgumentException('360 site 参数非法');
        }
        $url = $endpoint . '?site=' . $site . '&token=' . rawurlencode(Config::get($cfg, 'seo_push_360_token'));
        return [
            'url' => $url,
            'content_type' => 'text/plain',
            'body' => implode("\n", $urls),
        ];
    }

    public function parseResponse(int $httpCode, string $body): array
    {
        if ($httpCode !== 200) {
            return ['ok' => false, 'remain' => null, 'error' => '360 返回 HTTP ' . $httpCode];
        }
        $data = json_decode($body, true);
        if (is_array($data) && isset($data['success']) && (int)$data['success'] <= 0) {
            return [
                'ok' => false,
                'remain' => isset($data['remain']) ? (int)$data['remain'] : null,
                'error' => (string)($data['message'] ?? '360 推送失败'),
            ];
        }
        return ['ok' => trim($body) !== '', 'remain' => null, 'error' => ''];
    }
}
