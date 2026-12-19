<?php
/**
 * SeoPush 推送编排行为测试（纯内存 PDO + 注入 transport，零真实网络）
 *
 * 关键断言：
 *  - 非 public / 待审帖：对外 HTTP 调用数恒为 0；
 *  - 公开帖：四个引擎按开关调度、写 success 日志；
 *  - 24h success 日志阻止同帖同引擎重复推送；
 *  - 失败以 attempt 后缀 dedupeKey 重入队；
 *  - 本地日配额生效；token 不进 error_msg。
 */
declare(strict_types=1);

namespace Hublog\Tests\SeoPush;

use Hublog\Plugin\SeoPush\Config;
use Hublog\Plugin\SeoPush\HttpClient;
use Hublog\Plugin\SeoPush\PushLogRepository;
use Hublog\Plugin\SeoPush\PushService;
use PDO;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../Plugin.php';

final class PushFlowBehaviorTest extends TestCase
{
    private function repo(): PushLogRepository
    {
        $pdo = new PDO('sqlite::memory:', null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $pdo->exec(<<<'SQL'
        CREATE TABLE `plugin_seo_push_logs` (
            `id`         INTEGER PRIMARY KEY AUTOINCREMENT,
            `post_id`    INTEGER NOT NULL DEFAULT 0,
            `url`        TEXT    NOT NULL,
            `engine`     TEXT    NOT NULL,
            `status`     TEXT    NOT NULL DEFAULT 'pending',
            `http_code`  INTEGER DEFAULT NULL,
            `remain`     INTEGER DEFAULT NULL,
            `error_msg`  TEXT    NOT NULL DEFAULT '',
            `attempt`    INTEGER NOT NULL DEFAULT 1,
            `batch_id`   TEXT    NOT NULL DEFAULT '',
            `created_at` TEXT    NOT NULL,
            `updated_at` TEXT    NOT NULL,
            `deleted_at` TEXT    DEFAULT NULL
        )
        SQL);
        return new PushLogRepository($pdo);
    }

    private function cfg(array $override = []): array
    {
        return array_merge(Config::DEFAULTS, [
            'seo_push_enabled' => '1',
            'seo_push_baidu_enabled' => '1',
            'seo_push_baidu_site' => 'www.example.com',
            'seo_push_baidu_token' => 'secret-token-123456',
        ], $override);
    }

    private function http(int &$calls, array $response): HttpClient
    {
        return new HttpClient([], function (
            string $url,
            string $contentType,
            string $body,
            int $timeout
        ) use (&$calls, $response): array {
            $calls++;
            return $response;
        });
    }

    private function post(string $visibility = 'public', ?int $auditState = null, int $status = 1): array
    {
        return [
            'id' => 1,
            'status' => $status,
            'audit_state' => $auditState,
            'visibility' => $visibility,
            'user_id' => 7,
            'circle_id' => 9,
        ];
    }

    public function testNonPublicAndPendingPostsMakeZeroHttpCalls(): void
    {
        $repo = $this->repo();
        $calls = 0;
        $http = $this->http($calls, ['ok' => true, 'http_code' => 200, 'body' => '{"success":1,"remain":9}', 'error' => '']);

        $cases = [
            $this->post('circle'),
            $this->post('friend'),
            $this->post('private'),
            $this->post('public', 1),
            $this->post('public', 0, 0),
        ];
        foreach ($cases as $post) {
            $service = new PushService(
                $this->cfg(),
                $http,
                $repo,
                static fn(int $id): array => $post,
                null,
                null,
                'https://www.example.com/p/1'
            );
            $result = $service->push(1);
            $this->assertSame(0, $result['sent']);
            $this->assertSame('visibility', $result['skipped'] ?? '');
        }
        $this->assertSame(0, $calls, '非 public / 待审帖对外 HTTP 调用数必须为 0');
    }

    public function testPublicPostPushesBaiduAndWritesSuccessLog(): void
    {
        $repo = $this->repo();
        $calls = 0;
        $http = $this->http($calls, ['ok' => true, 'http_code' => 200, 'body' => '{"success":1,"remain":9}', 'error' => '']);
        $service = new PushService(
            $this->cfg(),
            $http,
            $repo,
            fn(int $id): array => $this->post(),
            null,
            null,
            'https://www.example.com/p/1'
        );
        $result = $service->push(1);

        $this->assertSame(1, $calls);
        $this->assertSame(1, $result['sent']);
        $this->assertSame(0, $result['failed']);
        $rows = $repo->list(['engine' => 'baidu', 'status' => 'success'], 10, 0);
        $this->assertCount(1, $rows);
        $this->assertSame('https://www.example.com/p/1', $rows[0]['url']);
        $this->assertSame(9, (int)$rows[0]['remain']);
        $this->assertSame(200, (int)$rows[0]['http_code']);
    }

    public function testTwentyFourHourDedupeSkipsSecondPush(): void
    {
        $repo = $this->repo();
        $calls = 0;
        $http = $this->http($calls, ['ok' => true, 'http_code' => 200, 'body' => '{"success":1,"remain":9}', 'error' => '']);
        $service = new PushService(
            $this->cfg(),
            $http,
            $repo,
            fn(int $id): array => $this->post(),
            null,
            null,
            'https://www.example.com/p/1'
        );

        $service->push(1);
        $service->push(1);
        $this->assertSame(1, $calls, '24h 内同帖同引擎只推送一次');
    }

    public function testFailureRequeuesWithAttemptSuffix(): void
    {
        $repo = $this->repo();
        $calls = 0;
        $http = $this->http($calls, ['ok' => false, 'http_code' => 500, 'body' => '', 'error' => '远端 500']);
        $queued = [];
        $service = new PushService(
            $this->cfg(),
            $http,
            $repo,
            fn(int $id): array => $this->post(),
            static function (string $key, array $payload) use (&$queued): void {
                $queued[] = $key;
            },
            null,
            'https://www.example.com/p/1'
        );

        $result = $service->push(1, 1);
        $this->assertSame(1, $result['failed']);
        $this->assertSame(['seo_push_post_1_a2'], $queued);
        $failures = $repo->list(['engine' => 'baidu', 'status' => 'fail'], 10, 0);
        $this->assertCount(1, $failures);
    }

    public function testLocalDailyCapStopsEngineBeforeHttp(): void
    {
        $repo = $this->repo();
        $repo->log([
            'post_id' => 99,
            'url' => 'https://www.example.com/p/99',
            'engine' => 'sogou',
            'status' => 'success',
            'http_code' => 200,
            'remain' => null,
            'error_msg' => '',
            'attempt' => 1,
            'batch_id' => 'seed',
        ]);
        $cfg = $this->cfg([
            'seo_push_baidu_enabled' => '0',
            'seo_push_sogou_enabled' => '1',
            'seo_push_sogou_site' => 'www.example.com',
            'seo_push_sogou_token' => 'sogou-token',
            'seo_push_sogou_daily_cap' => '1',
        ]);
        $calls = 0;
        $http = $this->http($calls, ['ok' => true, 'http_code' => 200, 'body' => 'ok', 'error' => '']);
        $service = new PushService(
            $cfg,
            $http,
            $repo,
            fn(int $id): array => $this->post(),
            null,
            static function (string $engine): void {},
            'https://www.example.com/p/1'
        );
        $service->push(1);

        $this->assertSame(0, $calls, '日配额已满的引擎不得发起请求');
        $skipped = $repo->list(['engine' => 'sogou', 'status' => 'skip_quota'], 10, 0);
        $this->assertCount(1, $skipped);
    }

    public function testTokenNeverLeaksIntoErrorLog(): void
    {
        $repo = $this->repo();
        $calls = 0;
        $http = $this->http($calls, [
            'ok' => false,
            'http_code' => 0,
            'body' => '',
            'error' => '连接失败 token=secret-token-123456',
        ]);
        $service = new PushService(
            $this->cfg(),
            $http,
            $repo,
            fn(int $id): array => $this->post(),
            static function (string $key, array $payload): void {},
            null,
            'https://www.example.com/p/1'
        );
        $service->push(1);

        $failures = $repo->list(['engine' => 'baidu', 'status' => 'fail'], 10, 0);
        $this->assertCount(1, $failures);
        $this->assertFalse(
            str_contains((string)$failures[0]['error_msg'], 'secret-token-123456'),
            'token 绝不能写入日志'
        );
        $this->assertStringContainsString('***', (string)$failures[0]['error_msg']);
    }
}
