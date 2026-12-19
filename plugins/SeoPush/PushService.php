<?php
/**
 * SeoPush 推送编排服务
 *
 * 调度四个引擎适配器；写日志；24h 内 success 去重；失败按 attempt 退避重入队。
 *
 * 两道可见性闸门：
 *   闸① 发帖回调 onPostCreated：入队前查 posts（本类 fetchPublicPost）；
 *   闸② worker runFromPayload：真正发 HTTP 前再查一次 + canView 兜底。
 * 非 public / 待审帖对外 HTTP 调用数必须为 0。
 *
 * 所有外部依赖（HTTP transport / 日志仓储 / 帖子读取 / 入队 / 节流）均可注入，便于单测。
 */
declare(strict_types=1);

namespace Hublog\Plugin\SeoPush;

use Hublog\Core\AsyncTask;
use Hublog\Core\Cache;
use Hublog\Core\Database;
use Hublog\Core\JobQueue;
use Hublog\Core\VisibilityPolicy;

final class PushService
{
    private HttpClient $http;
    private PushLogRepository $logs;

    /** @var callable(int):?array|null */
    private $fetchPost;
    /** @var callable(string,array):void|null */
    private $enqueue;
    /** @var callable(string):void|null */
    private $throttle;
    private ?string $forcedUrl;

    public function __construct(
        private array $cfg,
        ?HttpClient $http = null,
        ?PushLogRepository $logs = null,
        ?callable $fetchPost = null,
        ?callable $enqueue = null,
        ?callable $throttle = null,
        ?string $forcedUrl = null
    ) {
        $this->http = $http ?? new HttpClient($cfg);
        $this->logs = $logs ?? new PushLogRepository();
        $this->fetchPost = $fetchPost;
        $this->enqueue = $enqueue;
        $this->throttle = $throttle;
        $this->forcedUrl = $forcedUrl;
    }

    /** 生产入口：从 plugin_configs 读全量配置 */
    public static function fromGlobals(): self
    {
        return new self(Config::all());
    }

    /**
     * 可见性闸①的权威查询：status=1、非待审、且游客口径 public。
     * 与闸②共用同一段 SQL，两份代码不会漂移。
     */
    public static function fetchPublicPost(int $postId): ?array
    {
        if ($postId <= 0) {
            return null;
        }
        [$visWhere, $visParams] = VisibilityPolicy::where(0);
        $sql = 'SELECT p.* FROM `posts` p
                WHERE p.id = ? AND p.status = 1
                  AND (p.audit_state IS NULL OR p.audit_state <> 1)
                  AND ' . $visWhere . ' LIMIT 1';
        return Database::fetchOne($sql, array_merge([$postId], $visParams));
    }

    /** canView 兜底：默认拒绝，待审拒绝，非 public 拒绝 */
    public static function passesVisibility(array $post): bool
    {
        if ((int)($post['status'] ?? 0) !== 1) {
            return false;
        }
        $audit = $post['audit_state'] ?? null;
        if ($audit !== null && (int)$audit === 1) {
            return false;
        }
        return VisibilityPolicy::canView($post, 0);
    }

    /**
     * 执行一次推送编排。
     *
     * @return array{sent:int,failed:int,skipped?:string}
     */
    public function push(int $postId, int $attempt = 1): array
    {
        $post = $this->getPost($postId);
        if (!is_array($post) || !self::passesVisibility($post)) {
            $this->safeLog([
                'post_id' => $postId, 'url' => '', 'engine' => 'all',
                'status' => 'skip_visibility', 'http_code' => null, 'remain' => null,
                'error' => '帖子非 public 或处于待审状态', 'attempt' => $attempt,
            ]);
            return ['sent' => 0, 'failed' => 0, 'skipped' => 'visibility'];
        }

        $url = $this->forcedUrl ?? UrlBuilder::postUrl($postId);
        if ($url === '' || preg_match('#^https?://#i', $url) !== 1) {
            $this->safeLog([
                'post_id' => $postId, 'url' => $url, 'engine' => 'all',
                'status' => 'fail', 'http_code' => null, 'remain' => null,
                'error' => '无法生成绝对 URL，已跳过推送', 'attempt' => $attempt,
            ]);
            return ['sent' => 0, 'failed' => 1, 'skipped' => 'url'];
        }

        $batchId = date('YmdHis') . '-' . substr(md5($postId . '|' . microtime(true) . '|' . random_int(1, 999999)), 0, 24);
        $adapters = [new BaiduAdapter(), new IndexNowAdapter(), new SogouAdapter(), new Qihoo360Adapter()];
        $sent = 0;
        $failed = 0;
        $retriable = false;

        foreach ($adapters as $adapter) {
            $engine = $adapter->name();

            // 总开关已由 onPostCreated 校验；worker 侧再校验一次，防止配置中途被关
            if (!Config::flag($this->cfg, 'seo_push_enabled') || !$adapter->isConfigured($this->cfg)) {
                $this->safeLog([
                    'post_id' => $postId, 'url' => $url, 'engine' => $engine,
                    'status' => 'skip_not_configured', 'http_code' => null, 'remain' => null,
                    'error' => '', 'attempt' => $attempt, 'batch_id' => $batchId,
                ]);
                continue;
            }

            // 24h success 去重 + dedupeKey（JobQueue）构成双层去重
            if ($this->logs->hasRecentSuccess($postId, $engine)) {
                continue;
            }

            $cap = $adapter->dailyCap($this->cfg);
            if ($cap !== null && $this->logs->countEngineToday($engine) >= $cap) {
                $this->safeLog([
                    'post_id' => $postId, 'url' => $url, 'engine' => $engine,
                    'status' => 'skip_quota', 'http_code' => null, 'remain' => null,
                    'error' => '已达本地日配额', 'attempt' => $attempt, 'batch_id' => $batchId,
                ]);
                continue;
            }
            if ($engine === 'baidu' && $this->logs->lastRemain('baidu') === 0) {
                $this->safeLog([
                    'post_id' => $postId, 'url' => $url, 'engine' => $engine,
                    'status' => 'skip_quota', 'http_code' => null, 'remain' => 0,
                    'error' => '百度当日额度已用完', 'attempt' => $attempt, 'batch_id' => $batchId,
                ]);
                continue;
            }

            try {
                $request = $adapter->buildRequest([$url], $this->cfg);
            } catch (\Throwable $e) {
                $this->safeLog([
                    'post_id' => $postId, 'url' => $url, 'engine' => $engine,
                    'status' => 'fail', 'http_code' => null, 'remain' => null,
                    'error' => $e->getMessage(), 'attempt' => $attempt, 'batch_id' => $batchId,
                ]);
                $failed++;
                $retriable = true;
                continue;
            }

            $this->applyThrottle($engine);
            try {
                $response = $this->http->post($request['url'], $request['content_type'], $request['body']);
            } catch (\Throwable $e) {
                $response = ['ok' => false, 'http_code' => 0, 'body' => '', 'error' => $e->getMessage()];
            }

            if (empty($response['ok'])) {
                $this->safeLog([
                    'post_id' => $postId, 'url' => $url, 'engine' => $engine,
                    'status' => 'fail', 'http_code' => (int)($response['http_code'] ?? 0), 'remain' => null,
                    'error' => (string)($response['error'] ?? '请求失败'), 'attempt' => $attempt, 'batch_id' => $batchId,
                ]);
                $failed++;
                $retriable = true;
                continue;
            }

            $parsed = $adapter->parseResponse((int)($response['http_code'] ?? 0), (string)($response['body'] ?? ''));
            $remain = $parsed['remain'] ?? null;
            if (!empty($parsed['ok'])) {
                $this->safeLog([
                    'post_id' => $postId, 'url' => $url, 'engine' => $engine,
                    'status' => 'success', 'http_code' => (int)($response['http_code'] ?? 0), 'remain' => $remain,
                    'error' => '', 'attempt' => $attempt, 'batch_id' => $batchId,
                ]);
                $sent++;
            } else {
                $this->safeLog([
                    'post_id' => $postId, 'url' => $url, 'engine' => $engine,
                    'status' => 'fail', 'http_code' => (int)($response['http_code'] ?? 0), 'remain' => $remain,
                    'error' => (string)($parsed['error'] ?? '推送失败'), 'attempt' => $attempt, 'batch_id' => $batchId,
                ]);
                $failed++;
                // 服务端额度耗尽（remain=0）不重试，重推只会再次被拒
                if ($remain !== 0) {
                    $retriable = true;
                }
            }
        }

        if ($retriable) {
            $this->retry($postId, $attempt);
        }
        return ['sent' => $sent, 'failed' => $failed];
    }

    private function getPost(int $postId): ?array
    {
        if ($this->fetchPost !== null) {
            $post = call_user_func($this->fetchPost, $postId);
            return is_array($post) ? $post : null;
        }
        return self::fetchPublicPost($postId);
    }

    /** 搜狗强制间隔：默认 ≥10 秒，配置可覆盖；注入 throttle 时完全交给调用方 */
    private function applyThrottle(string $engine): void
    {
        if ($engine !== 'sogou') {
            return;
        }
        if ($this->throttle !== null) {
            call_user_func($this->throttle, $engine);
            return;
        }
        $interval = Config::positiveInt($this->cfg, 'seo_push_sogou_min_interval_sec', 10);
        if ($interval <= 0) {
            return;
        }
        try {
            $last = (int)(Cache::get('seo_push_sogou_last_request') ?? 0);
            $wait = $last > 0 ? $interval - (time() - $last) : 0;
            if ($wait > 0) {
                usleep(min($wait, $interval) * 1000000);
            }
            Cache::set('seo_push_sogou_last_request', (string)time(), $interval + 60);
        } catch (\Throwable $e) {
            // 节流状态读写失败不能中断推送
        }
    }

    /** 失败退避：attempt 递增 + dedupeKey 带后缀，delay 随次数增长 */
    private function retry(int $postId, int $attempt): void
    {
        $max = Config::positiveInt($this->cfg, 'seo_push_retry_max', 2);
        if ($attempt >= $max) {
            return;
        }
        $next = $attempt + 1;
        $payload = ['post_id' => $postId, 'attempt' => $next];
        $dedupeKey = 'seo_push_post_' . $postId . '_a' . $next;

        if ($this->enqueue !== null) {
            call_user_func($this->enqueue, $dedupeKey, $payload);
            return;
        }
        try {
            JobQueue::enqueue(
                AsyncTask::TYPE_PLUGIN_TASK,
                array_merge(['handler' => 'seo_push'], $payload),
                $dedupeKey,
                min(300, 30 * $attempt)
            );
        } catch (\Throwable $e) {
            try {
                AsyncTask::defer('seo_push', $payload, $dedupeKey);
            } catch (\Throwable $e2) {
                // 入队与兜底同时失败只能放弃重试，绝不影响已完成的业务主流程
            }
        }
    }

    /** 写日志：token/key 一律脱敏，单条日志失败不影响推送 */
    private function safeLog(array $row): void
    {
        // 调用方统一传 'error'，这里归一到表字段 error_msg 并脱敏
        $rawError = $row['error_msg'] ?? ($row['error'] ?? '');
        $row['error_msg'] = $this->sanitizeError((string)$rawError);
        $row['url'] = substr((string)($row['url'] ?? ''), 0, 512);
        $row['batch_id'] = substr((string)($row['batch_id'] ?? ''), 0, 64);
        try {
            $this->logs->log($row);
        } catch (\Throwable $e) {
            // 日志表不可用时静默降级
        }
    }

    /** 把配置里的 token/key/secret 值从错误信息中抹掉，再截断到 255 字符 */
    private function sanitizeError(string $message): string
    {
        $secrets = [];
        foreach ($this->cfg as $key => $value) {
            if (preg_match('/(^|_)(token|key|secret|password)$/i', (string)$key) !== 1 || !is_scalar($value)) {
                continue;
            }
            $secret = (string)$value;
            if (strlen($secret) >= 4) {
                $secrets[] = $secret;
            }
        }
        if ($secrets !== []) {
            $message = str_replace($secrets, '***', $message);
        }
        $message = preg_replace('/[\r\n\t]+/', ' ', $message) ?? $message;
        return function_exists('mb_substr') ? mb_substr($message, 0, 255) : substr($message, 0, 255);
    }
}
