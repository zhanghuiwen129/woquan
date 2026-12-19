<?php
/**
 * Bing / IndexNow（官方稳定接口）
 * POST https://api.indexnow.org/indexnow
 * Content-Type: application/json; charset=utf-8
 * body: {host, key, keyLocation?, urlList}，host 不带协议，key 8-128 位 [a-zA-Z0-9-]
 * 200/202 成功，403 key 无效；单次 ≤ 10000。
 * key 校验文件由前台 index.php 的 {key}.txt 早退分支提供（hex 8-128 位）。
 */
declare(strict_types=1);

namespace Hublog\Plugin\SeoPush;

final class IndexNowAdapter implements EngineAdapter
{
    public function name(): string
    {
        return 'indexnow';
    }

    public function isConfigured(array $cfg): bool
    {
        return Config::flag($cfg, 'seo_push_indexnow_enabled')
            && Config::get($cfg, 'seo_push_indexnow_endpoint') !== ''
            && preg_match('/^[A-Za-z0-9-]{8,128}$/', Config::get($cfg, 'seo_push_indexnow_key')) === 1
            && UrlBuilder::indexNowHost($cfg) !== '';
    }

    public function batchSize(array $cfg): int
    {
        return min(10000, Config::positiveInt($cfg, 'seo_push_indexnow_batch', 10000));
    }

    public function dailyCap(array $cfg): ?int
    {
        return null;
    }

    public function buildRequest(array $urls, array $cfg): array
    {
        $urls = array_values($urls);
        if (count($urls) > 10000) {
            throw new \InvalidArgumentException('IndexNow 单次最多推送 10000 条 URL');
        }
        $key = Config::get($cfg, 'seo_push_indexnow_key');
        if (preg_match('/^[A-Za-z0-9-]{8,128}$/', $key) !== 1) {
            throw new \InvalidArgumentException('IndexNow key 必须是 8-128 位字母数字或连字符');
        }
        $host = UrlBuilder::indexNowHost($cfg);
        if ($host === '' || preg_match('~[/?&#\s]~', $host) === 1) {
            throw new \InvalidArgumentException('IndexNow host 参数非法（不要带协议）');
        }
        $payload = [
            'host' => $host,
            'key' => $key,
            'urlList' => $urls,
        ];
        $keyLocation = trim(Config::get($cfg, 'seo_push_indexnow_key_location'));
        if ($keyLocation !== '') {
            $payload['keyLocation'] = $keyLocation;
        }
        $json = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($json === false) {
            throw new \InvalidArgumentException('IndexNow 请求体编码失败');
        }
        return [
            'url' => rtrim(Config::get($cfg, 'seo_push_indexnow_endpoint', 'https://api.indexnow.org/indexnow'), '/'),
            'content_type' => 'application/json; charset=utf-8',
            'body' => $json,
        ];
    }

    public function parseResponse(int $httpCode, string $body): array
    {
        if ($httpCode === 200 || $httpCode === 202) {
            return ['ok' => true, 'remain' => null, 'error' => ''];
        }
        if ($httpCode === 403) {
            return ['ok' => false, 'remain' => null, 'error' => 'IndexNow key 无效或 keyLocation 校验失败'];
        }
        return ['ok' => false, 'remain' => null, 'error' => 'IndexNow 返回 HTTP ' . $httpCode];
    }
}
