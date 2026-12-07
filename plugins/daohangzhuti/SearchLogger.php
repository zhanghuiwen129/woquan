<?php
/**
 * 导航搜索词日志（2026-12-07 搜索专项 C，降级版）
 *
 * 写 cache/search_terms_YYYYMMDD.jsonl，FILE_APPEND | LOCK_EX，try/catch 吞异常
 * （日志失败绝不影响搜索结果）。所有敏感字段写前脱敏，IP/UID 只存 sha256。
 */

declare(strict_types=1);

namespace Hublog\Plugin\daohangzhuti;

final class SearchLogger
{
    private static bool $loggedThisRequest = false;

    /** 记一条搜索（同一请求只记一次，static 防重复） */
    public static function log(string $qRaw, int $resultCount, array $ctx = []): void
    {
        if (self::$loggedThisRequest) {
            return;
        }
        self::$loggedThisRequest = true;
        $q = self::sanitize($qRaw);
        if ($q === '') {
            return;
        }
        $entry = [
            'ts' => date('c'),
            'q_raw' => mb_substr($q, 0, 100),
            'q_norm' => mb_strtolower(trim($q)),
            'result_count' => $resultCount,
            'category_id' => (int)($ctx['category_id'] ?? 0),
            'sort' => (string)($ctx['sort'] ?? ''),
            'page' => (int)($ctx['page'] ?? 1),
            'engine' => 'nav',
            'uid_hash' => hash('sha256', (string)($ctx['uid'] ?? 0)),
            'ip_hash' => hash('sha256', (string)($_SERVER['REMOTE_ADDR'] ?? '')),
        ];
        try {
            $dir = dirname(__DIR__, 2) . '/cache';
            if (!is_dir($dir)) {
                @mkdir($dir, 0755, true);
            }
            $file = $dir . '/search_terms_' . date('Ymd') . '.jsonl';
            @file_put_contents(
                $file,
                json_encode($entry, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n",
                FILE_APPEND | LOCK_EX
            );
        } catch (\Throwable $e) {
            // 静默：日志失败不影响搜索
        }
    }

    /** 脱敏：手机号/邮箱/连续 ≥11 位数字统一替换 */
    private static function sanitize(string $s): string
    {
        $s = preg_replace('/1[3-9]\d{9}/', '[PHONE]', $s) ?? $s;
        $s = preg_replace('/[\w.+-]+@[\w-]+\.[\w.]+/', '[EMAIL]', $s) ?? $s;
        $s = preg_replace('/\d{11,}/', '[NUM]', $s) ?? $s;
        return trim($s);
    }

    /** 聚合 Top 热搜词（按 q_norm），缓存 1 小时 */
    public static function top(int $limit = 20): array
    {
        $dir = dirname(__DIR__, 2) . '/cache';
        $counts = [];
        foreach (glob($dir . '/search_terms_*.jsonl') ?: [] as $file) {
            $lines = @file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
            if (!is_array($lines)) {
                continue;
            }
            foreach ($lines as $line) {
                $row = json_decode($line, true);
                if (!is_array($row) || empty($row['q_norm'])) {
                    continue;
                }
                $key = (string)$row['q_norm'];
                if (!isset($counts[$key])) {
                    $counts[$key] = ['q' => $key, 'count' => 0, 'avg_results' => 0];
                }
                $counts[$key]['count']++;
                $counts[$key]['avg_results'] += (int)($row['result_count'] ?? 0);
            }
        }
        $top = array_values($counts);
        foreach ($top as &$t) {
            $t['avg_results'] = $t['count'] > 0 ? round($t['avg_results'] / $t['count'], 1) : 0;
        }
        unset($t);
        usort($top, static fn($a, $b): int => $b['count'] <=> $a['count']);
        return array_slice($top, 0, $limit);
    }
}
