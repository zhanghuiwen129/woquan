<?php
/**
 * SeoPush 推送日志仓储
 *
 * 默认复用核心 Database::getInstance() 的 PDO；可注入 PDO 便于单元测试（SQLite 内存库）。
 * 表结构由 plugin.json 的 required_tables 声明式创建，插件不手写 DDL。
 */
declare(strict_types=1);

namespace Hublog\Plugin\SeoPush;

use Hublog\Core\Database;

final class PushLogRepository
{
    private ?\PDO $pdo;

    public function __construct(?\PDO $pdo = null)
    {
        $this->pdo = $pdo;
    }

    private function db(): \PDO
    {
        return $this->pdo ?? Database::getInstance();
    }

    /**
     * 写一条推送记录。
     *
     * @param array{post_id:int,url:string,engine:string,status:string,http_code:?int,remain:?int,error:string,attempt:int,batch_id:string} $row
     */
    public function log(array $row): void
    {
        $now = date('Y-m-d H:i:s');
        $stmt = $this->db()->prepare(
            'INSERT INTO `plugin_seo_push_logs`
             (`post_id`,`url`,`engine`,`status`,`http_code`,`remain`,`error_msg`,`attempt`,`batch_id`,`created_at`,`updated_at`,`deleted_at`)
             VALUES (?,?,?,?,?,?,?,?,?,?,?,NULL)'
        );
        $stmt->execute([
            (int)($row['post_id'] ?? 0),
            (string)($row['url'] ?? ''),
            (string)($row['engine'] ?? ''),
            (string)($row['status'] ?? 'pending'),
            isset($row['http_code']) ? (int)$row['http_code'] : null,
            isset($row['remain']) ? (int)$row['remain'] : null,
            (string)($row['error_msg'] ?? ''),
            max(1, (int)($row['attempt'] ?? 1)),
            (string)($row['batch_id'] ?? ''),
            $now,
            $now,
        ]);
    }

    /** 24 小时内同帖同引擎已有 success → 不再重复推送 */
    public function hasRecentSuccess(int $postId, string $engine, int $windowSec = 86400): bool
    {
        $since = date('Y-m-d H:i:s', time() - max(1, $windowSec));
        $stmt = $this->db()->prepare(
            'SELECT 1 FROM `plugin_seo_push_logs`
             WHERE `post_id` = ? AND `engine` = ? AND `status` = ?
               AND `created_at` >= ? AND `deleted_at` IS NULL LIMIT 1'
        );
        $stmt->execute([$postId, $engine, 'success', $since]);
        return $stmt->fetchColumn() !== false;
    }

    /** 本机当日成功条数，用于搜狗 / 360 的本地日配额 */
    public function countEngineToday(string $engine): int
    {
        $stmt = $this->db()->prepare(
            'SELECT COUNT(*) FROM `plugin_seo_push_logs`
             WHERE `engine` = ? AND `status` = ? AND `created_at` >= ? AND `deleted_at` IS NULL'
        );
        $stmt->execute([$engine, 'success', date('Y-m-d 00:00:00')]);
        return (int)$stmt->fetchColumn();
    }

    /** 当日最后一次上报的 remain，0 表示服务端额度已耗尽 */
    public function lastRemain(string $engine): ?int
    {
        $stmt = $this->db()->prepare(
            'SELECT `remain` FROM `plugin_seo_push_logs`
             WHERE `engine` = ? AND `remain` IS NOT NULL AND `created_at` >= ? AND `deleted_at` IS NULL
             ORDER BY `id` DESC LIMIT 1'
        );
        $stmt->execute([$engine, date('Y-m-d 00:00:00')]);
        $value = $stmt->fetchColumn();
        return $value === false || $value === null ? null : (int)$value;
    }

    /** 按保留天数物理清理旧日志（deleted_at 字段保留给将来可能的软删语义） */
    public function prune(int $retentionDays): int
    {
        $days = max(1, $retentionDays);
        $before = date('Y-m-d H:i:s', time() - $days * 86400);
        $stmt = $this->db()->prepare('DELETE FROM `plugin_seo_push_logs` WHERE `created_at` < ?');
        $stmt->execute([$before]);
        return $stmt->rowCount();
    }

    /**
     * 后台只读列表。过滤项均白名单化，杜绝 SQL 注入。
     *
     * @param array<string,mixed> $filters
     * @return list<array<string,mixed>>
     */
    public function list(array $filters, int $limit, int $offset): array
    {
        [$where, $params] = self::buildWhere($filters);
        $limit = max(1, min(200, $limit));
        $offset = max(0, $offset);
        $stmt = $this->db()->prepare(
            'SELECT `id`,`post_id`,`url`,`engine`,`status`,`http_code`,`remain`,`error_msg`,`attempt`,`batch_id`,`created_at`
             FROM `plugin_seo_push_logs` ' . $where . '
             ORDER BY `id` DESC LIMIT ' . $limit . ' OFFSET ' . $offset
        );
        $stmt->execute($params);
        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);
        return is_array($rows) ? $rows : [];
    }

    public function count(array $filters): int
    {
        [$where, $params] = self::buildWhere($filters);
        $stmt = $this->db()->prepare('SELECT COUNT(*) FROM `plugin_seo_push_logs` ' . $where);
        $stmt->execute($params);
        return (int)$stmt->fetchColumn();
    }

    /** 近 7 日按引擎 / 状态聚合的只读统计 */
    public function stats(): array
    {
        $since = date('Y-m-d H:i:s', time() - 7 * 86400);
        $stmt = $this->db()->prepare(
            'SELECT `engine`,`status`,COUNT(*) AS `cnt` FROM `plugin_seo_push_logs`
             WHERE `created_at` >= ? AND `deleted_at` IS NULL
             GROUP BY `engine`,`status`'
        );
        $stmt->execute([$since]);
        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);
        return is_array($rows) ? $rows : [];
    }

    /** @return array{0:string,1:list<mixed>} */
    private static function buildWhere(array $filters): array
    {
        $clauses = ['`deleted_at` IS NULL'];
        $params = [];
        $postId = (int)($filters['post_id'] ?? 0);
        if ($postId > 0) {
            $clauses[] = '`post_id` = ?';
            $params[] = $postId;
        }
        foreach (['engine', 'status'] as $key) {
            $value = trim((string)($filters[$key] ?? ''));
            if ($value !== '' && preg_match('/^[a-zA-Z0-9_]{1,32}$/', $value) === 1) {
                $clauses[] = '`' . $key . '` = ?';
                $params[] = $value;
            }
        }
        $days = (int)($filters['days'] ?? 0);
        if ($days > 0) {
            $clauses[] = '`created_at` >= ?';
            $params[] = date('Y-m-d H:i:s', time() - min(3650, $days) * 86400);
        }
        return ['WHERE ' . implode(' AND ', $clauses), $params];
    }
}
