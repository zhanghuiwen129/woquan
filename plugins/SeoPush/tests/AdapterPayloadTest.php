<?php
/**
 * SeoPush 适配器组包/解包单测：不发起任何真实网络请求，只验证四引擎请求体形状。
 * 运行方式（安装 phpunit 后）：vendor/bin/phpunit --filter AdapterPayloadTest
 */
declare(strict_types=1);

namespace Hublog\Tests\SeoPush;

use Hublog\Plugin\SeoPush\BaiduAdapter;
use Hublog\Plugin\SeoPush\Config;
use Hublog\Plugin\SeoPush\HttpClient;
use Hublog\Plugin\SeoPush\IndexNowAdapter;
use Hublog\Plugin\SeoPush\Qihoo360Adapter;
use Hublog\Plugin\SeoPush\SogouAdapter;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../Plugin.php';

final class AdapterPayloadTest extends TestCase
{
    private function cfg(array $override = []): array
    {
        return array_merge(Config::DEFAULTS, $override);
    }

    public function testBaiduKeepsSiteRawAndUsesPlainTextBody(): void
    {
        $cfg = $this->cfg([
            'seo_push_baidu_enabled' => '1',
            'seo_push_baidu_site' => 'www.example.com',
            'seo_push_baidu_token' => 'abc123token',
        ]);
        $request = (new BaiduAdapter())->buildRequest(
            ['https://www.example.com/p/1', 'https://www.example.com/p/2'],
            $cfg
        );

        $this->assertStringContainsString('site=www.example.com&token=abc123token', $request['url']);
        $this->assertStringContainsString('https://data.zz.baidu.com/urls?', $request['url']);
        $this->assertSame('text/plain', $request['content_type']);
        $this->assertSame("https://www.example.com/p/1\nhttps://www.example.com/p/2", $request['body']);
    }

    public function testBaiduParseRemainAndSiteInitError(): void
    {
        $adapter = new BaiduAdapter();
        $ok = $adapter->parseResponse(200, '{"success":1,"remain":42}');
        $this->assertTrue($ok['ok']);
        $this->assertSame(42, $ok['remain']);

        $exhausted = $adapter->parseResponse(200, '{"success":0,"remain":0}');
        $this->assertFalse($exhausted['ok']);
        $this->assertSame(0, $exhausted['remain']);

        $badSite = $adapter->parseResponse(400, '{"error":400,"message":"site init fail"}');
        $this->assertFalse($badSite['ok']);
        $this->assertStringContainsString('site 参数错误', $badSite['error']);
    }

    public function testIndexNowPayloadShape(): void
    {
        $cfg = $this->cfg([
            'seo_push_indexnow_enabled' => '1',
            'seo_push_indexnow_host' => 'www.example.com',
            'seo_push_indexnow_key' => 'abcdef12-1234',
            'seo_push_indexnow_key_location' => 'https://www.example.com/abcdef12-1234.txt',
        ]);
        $request = (new IndexNowAdapter())->buildRequest(['https://www.example.com/p/1'], $cfg);
        $data = json_decode($request['body'], true);

        $this->assertSame('https://api.indexnow.org/indexnow', $request['url']);
        $this->assertSame('application/json; charset=utf-8', $request['content_type']);
        $this->assertSame('www.example.com', $data['host']);
        $this->assertSame('abcdef12-1234', $data['key']);
        $this->assertSame('https://www.example.com/abcdef12-1234.txt', $data['keyLocation']);
        $this->assertSame(['https://www.example.com/p/1'], $data['urlList']);
    }

    public function testIndexNowRejectsBadKeyAndProtocolInHost(): void
    {
        $adapter = new IndexNowAdapter();
        $badKey = $this->cfg([
            'seo_push_indexnow_host' => 'www.example.com',
            'seo_push_indexnow_key' => 'short',
        ]);
        try {
            $adapter->buildRequest(['https://www.example.com/p/1'], $badKey);
            $this->fail('非法 key 应当抛出异常');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('key', $e->getMessage());
        }

        // UrlBuilder 对站长手填的带协议 host 做容错归一化，最终 host 字段必须不带协议
        $badHost = $this->cfg([
            'seo_push_indexnow_host' => 'https://www.example.com',
            'seo_push_indexnow_key' => 'abcdef12-1234',
        ]);
        $request = $adapter->buildRequest(['https://www.example.com/p/1'], $badHost);
        $data = json_decode($request['body'], true);
        $this->assertSame('www.example.com', $data['host']);
        $this->assertFalse(strpos($data['host'], '://') !== false);
    }

    public function testIndexNowResponseStatusMapping(): void
    {
        $adapter = new IndexNowAdapter();
        $this->assertTrue($adapter->parseResponse(202, '')['ok']);
        $this->assertFalse($adapter->parseResponse(403, '')['ok']);
        $this->assertFalse($adapter->parseResponse(500, '')['ok']);
    }

    public function testSogouRequestIncludesRequiredQueryParams(): void
    {
        $cfg = $this->cfg([
            'seo_push_sogou_enabled' => '1',
            'seo_push_sogou_site' => 'www.example.com',
            'seo_push_sogou_token' => 'sogou-token',
        ]);
        $request = (new SogouAdapter())->buildRequest(['https://www.example.com/p/1'], $cfg);

        $this->assertStringContainsString('https://zhanzhang.sogou.com/push?', $request['url']);
        $this->assertStringContainsString('site=www.example.com', $request['url']);
        $this->assertStringContainsString('token=sogou-token', $request['url']);
        $this->assertStringContainsString('type=n', $request['url']);
        $this->assertStringContainsString('app=web', $request['url']);
        $this->assertSame('text/plain', $request['content_type']);
        $this->assertSame(10000, (new SogouAdapter())->dailyCap($cfg));
        $this->assertSame(10, (int)Config::get($cfg, 'seo_push_sogou_min_interval_sec'));
    }

    public function testQihoo360IsDisabledByDefaultAndCapsAt50(): void
    {
        $adapter = new Qihoo360Adapter();
        $this->assertFalse($adapter->isConfigured($this->cfg()));
        $this->assertSame('', Config::get($this->cfg(), 'seo_push_360_endpoint'));

        $cfg = $this->cfg([
            'seo_push_360_enabled' => '1',
            'seo_push_360_site' => 'www.example.com',
            'seo_push_360_token' => 'so-token',
            'seo_push_360_endpoint' => 'https://zhanzhang.example.com/push',
        ]);
        $this->assertTrue($adapter->isConfigured($cfg));

        $urls = [];
        for ($i = 0; $i < 51; $i++) {
            $urls[] = 'https://www.example.com/p/' . $i;
        }
        try {
            $adapter->buildRequest($urls, $cfg);
            $this->fail('360 超过 50 条应当抛出异常');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('50', $e->getMessage());
        }
    }

    public function testHttpClientUsesInjectedTransportAndConfiguredTimeout(): void
    {
        $captured = [];
        $http = new HttpClient(['seo_push_http_timeout' => '7'], function (
            string $url,
            string $contentType,
            string $body,
            int $timeout
        ) use (&$captured): array {
            $captured = [$url, $contentType, $body, $timeout];
            return ['ok' => true, 'http_code' => 200, 'body' => 'ok', 'error' => ''];
        });

        $result = $http->post('https://example.com/push', 'text/plain', 'hello');
        $this->assertSame('https://example.com/push', $captured[0]);
        $this->assertSame('text/plain', $captured[1]);
        $this->assertSame('hello', $captured[2]);
        $this->assertSame(7, $captured[3]);
        $this->assertTrue($result['ok']);
        $this->assertSame(200, $result['http_code']);

        // 非 http(s) 协议必须在 transport 之前就被拒绝
        $result2 = $http->post('file:///etc/passwd', 'text/plain', 'x');
        $this->assertFalse($result2['ok']);
        $this->assertCount(4, $captured);
    }
}
