<?php
/**
 * 百度普通收录（官方稳定接口）
 * POST https://data.zz.baidu.com/urls?site={site}&token={token}
 * Content-Type: text/plain，每行一个绝对 URL，单次 ≤ 2000。
 * 注意：site 参数绝不 urlencode —— 编码后百度返回 400 site init fail。
 */
declare(strict_types=1);

namespace Hublog\Plugin\SeoPush;

final class BaiduAdapter implements EngineAdapter
{
    public function name(): string
    {
        return 'baidu';
    }

    public function isConfigured(array $cfg): bool
    {
        return Config::flag($cfg, 'seo_push_baidu_enabled')
            && self::validSite(Config::get($cfg, 'seo_push_baidu_site'))
            && Config::get($cfg, 'seo_push_baidu_token') !== ''
            && Config::get($cfg, 'seo_push_baidu_endpoint') !== '';
    }

    public function batchSize(array $cfg): int
    {
        return min(2000, Config::positiveInt($cfg, 'seo_push_baidu_batch', 2000));
    }

    public function dailyCap(array $cfg): ?int
    {
        // 百度额度以接口返回的 remain 为准，不设本地硬配额
        return null;
    }

    public function buildRequest(array $urls, array $cfg): array
    {
        $urls = array_values($urls);
        if (count($urls) > 2000) {
            throw new \InvalidArgumentException('百度单次最多推送 2000 条 URL');
        }
        $site = Config::get($cfg, 'seo_push_baidu_site');
        if (!self::validSite($site)) {
            throw new \InvalidArgumentException('百度 site 参数非法');
        }
        $endpoint = rtrim(Config::get($cfg, 'seo_push_baidu_endpoint', 'https://data.zz.baidu.com/urls'), '/');
        // site 原样拼接：这是百度接口的历史坑，编码即 400
        $url = $endpoint . '?site=' . $site . '&token=' . rawurlencode(Config::get($cfg, 'seo_push_baidu_token'));
        return [
            'url' => $url,
            'content_type' => 'text/plain',
            'body' => implode("\n", $urls),
        ];
    }

    public function parseResponse(int $httpCode, string $body): array
    {
        if ($httpCode !== 200) {
            // 400 site init fail 是高频坑：必须读错误体给出可操作提示，不能只报 HTTP 码
            $errorData = json_decode($body, true);
            $message = is_array($errorData)
                ? (string)($errorData['message'] ?? ($errorData['error'] ?? '')) : '';
            if (stripos($message, 'site init fail') !== false) {
                $message = 'site 参数错误（百度要求 site 原样，不做 URL 编码）';
            }
            return [
                'ok' => false,
                'remain' => null,
                'error' => '百度返回 HTTP ' . $httpCode . ($message !== '' ? '：' . $message : ''),
            ];
        }
        $data = json_decode($body, true);
        if (!is_array($data)) {
            return ['ok' => false, 'remain' => null, 'error' => '百度响应不是合法 JSON'];
        }
        $remain = array_key_exists('remain', $data) && is_numeric($data['remain'])
            ? (int)$data['remain'] : null;
        if ($remain === 0) {
            return ['ok' => false, 'remain' => 0, 'error' => '百度当日推送额度已用完'];
        }
        $success = (int)($data['success'] ?? 0);
        if ($success <= 0) {
            $message = (string)($data['message'] ?? ($data['error'] ?? '推送失败'));
            if (stripos($message, 'site init fail') !== false) {
                $message = '百度 site 参数错误（请检查是否需要 URL 编码）';
            }
            return ['ok' => false, 'remain' => $remain, 'error' => $message];
        }
        return ['ok' => true, 'remain' => $remain, 'error' => ''];
    }

    /** site 必须是可原样放入 query 的域名/URL，禁止空白与 query 控制字符 */
    private static function validSite(string $site): bool
    {
        $site = trim($site);
        return $site !== '' && preg_match('/[?&#%\s\x00-\x1F]/', $site) !== 1;
    }
}
