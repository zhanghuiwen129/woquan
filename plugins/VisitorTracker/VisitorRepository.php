<?php
/**
 * VisitorTracker 数据仓储
 *
 * 表结构由 plugin.json 的 required_tables 声明，经核心 PluginSchemaMigrator 生成；
 * 本类不执行裸 DDL。为兼容「插件目录直接放入即启用、尚未点击安装」的场景，
 * 首次访问时做一次幂等自愈建表（24h 文件标记抑制热路径重复开销）。
 */
declare(strict_types=1);

namespace Hublog\Plugin\VisitorTracker;

use Hublog\Core\Database;
use Hublog\Core\Logger;
use Hublog\Core\PluginManifest;
use Hublog\Core\PluginSchemaMigrator;

final class VisitorRepository
{
    public const TABLE = 'plugin_visitor_logs';

    private static bool $ensured = false;

    /** 首次请求幂等建表；任何异常都被吞掉，绝不影响前台页面 */
    public static function ensureTable(): void
    {
        if (self::$ensured) {
            return;
        }
        self::$ensured = true;
        $marker = dirname(__DIR__, 2) . '/cache/.visitor_tracker_schema_ok';
        if (is_file($marker) && time() - (int)@file_get_contents($marker) < 86400) {
            return;
        }
        try {
            PluginSchemaMigrator::apply(PluginManifest::fromDir(__DIR__));
            @file_put_contents($marker, (string)time(), LOCK_EX);
        } catch (\Throwable $e) {
            @unlink($marker);
            Logger::warning('[VisitorTracker] 建表自愈失败: ' . $e->getMessage());
        }
    }

    /** HMAC 域分离摘要，避免前端 cookie 值或明文 IP 直接落库 */
    public static function digest(string $scope, string $value): string
    {
        $secret = defined('JWT_SECRET') ? (string)JWT_SECRET : 'visitor-tracker-local';
        return substr(hash_hmac('sha256', $scope . ':' . $value, $secret), 0, 32);
    }

    /**
     * 记录一次页面访问或停留心跳
     *
     * @param array<string,mixed> $row
     * @return array{recorded:bool,reason:string}
     */
    public static function record(array $row): array
    {
        self::ensureTable();
        $now = date('Y-m-d H:i:s');
        $visitorId = (string)($row['visitor_id'] ?? '');
        $pagePath = (string)($row['page_path'] ?? '/');
        $dedupe = max(1, min(600, (int)($row['dedupe_sec'] ?? 30)));

        // 心跳/离开上报：只累加最近一条访问记录的停留时长，不新增 PV
        if (($row['event'] ?? 'pv') === 'hb') {
            $add = max(0, min(600, (int)($row['duration'] ?? 0)));
            $lastId = Database::fetchColumn(
                'SELECT `id` FROM `' . self::TABLE . '` WHERE `visitor_id` = ? ORDER BY `id` DESC LIMIT 1',
                [$visitorId]
            );
            if ($lastId === false || $lastId === null) {
                return ['recorded' => false, 'reason' => 'no_session'];
            }
            Database::query(
                'UPDATE `' . self::TABLE . '` SET `duration_sec` = `duration_sec` + ?, `updated_at` = ? WHERE `id` = ?',
                [$add, $now, (int)$lastId]
            );
            return ['recorded' => true, 'reason' => 'heartbeat'];
        }

        // PV 去重：同一访客同一页面 dedupe 秒内不重复计数
        $recent = Database::fetchOne(
            'SELECT `id`, `created_at` FROM `' . self::TABLE . '`'
            . ' WHERE `visitor_id` = ? AND `page_path` = ? AND `is_heartbeat` = 0'
            . ' ORDER BY `id` DESC LIMIT 1',
            [$visitorId, $pagePath]
        );
        if (is_array($recent) && strtotime($now) - strtotime((string)$recent['created_at']) < $dedupe) {
            $add = max(0, min(600, (int)($row['duration'] ?? 0)));
            if ($add > 0) {
                Database::query(
                    'UPDATE `' . self::TABLE . '` SET `duration_sec` = `duration_sec` + ?, `updated_at` = ? WHERE `id` = ?',
                    [$add, $now, (int)$recent['id']]
                );
            }
            return ['recorded' => false, 'reason' => 'deduped'];
        }

        // 当日新访客判定：今天零点前从未出现过的访客
        $todayStart = date('Y-m-d') . ' 00:00:00';
        $seenBefore = Database::fetchColumn(
            'SELECT 1 FROM `' . self::TABLE . '` WHERE `visitor_id` = ? AND `created_at` < ? LIMIT 1',
            [$visitorId, $todayStart]
        );
        $isNew = ($seenBefore === false || $seenBefore === null) ? 1 : 0;

        Database::insert(self::TABLE, [
            'visitor_id'    => mb_substr($visitorId, 0, 64),
            'ip'            => mb_substr((string)($row['ip'] ?? ''), 0, 45),
            'ip_hash'       => mb_substr((string)($row['ip_hash'] ?? ''), 0, 64),
            'page_path'     => mb_substr($pagePath, 0, 191),
            'page_url'      => mb_substr((string)($row['page_url'] ?? $pagePath), 0, 512),
            'page_title'    => mb_substr((string)($row['page_title'] ?? ''), 0, 255),
            'referer'       => mb_substr((string)($row['referer'] ?? ''), 0, 512),
            'referer_host'  => mb_substr((string)($row['referer_host'] ?? ''), 0, 191),
            'source_type'   => mb_substr((string)($row['source_type'] ?? 'direct'), 0, 16),
            'search_engine' => mb_substr((string)($row['search_engine'] ?? ''), 0, 32),
            'device_type'   => mb_substr((string)($row['device_type'] ?? 'desktop'), 0, 16),
            'os'            => mb_substr((string)($row['os'] ?? '未知'), 0, 32),
            'browser'       => mb_substr((string)($row['browser'] ?? '未知'), 0, 32),
            'user_agent'    => mb_substr((string)($row['user_agent'] ?? ''), 0, 512),
            'screen'        => mb_substr((string)($row['screen'] ?? ''), 0, 32),
            'language'      => mb_substr((string)($row['language'] ?? ''), 0, 16),
            'region'        => mb_substr((string)($row['region'] ?? ''), 0, 64),
            'user_id'       => max(0, (int)($row['user_id'] ?? 0)),
            'is_new'        => $isNew,
            'is_heartbeat'  => 0,
            'duration_sec'  => 0,
            'created_at'    => $now,
            'updated_at'    => $now,
        ]);
        return ['recorded' => true, 'reason' => 'inserted'];
    }

    /** 归一化日期区间，最长 366 天 */
    public static function normalizeRange(string $startDate, string $endDate): array
    {
        $today = date('Y-m-d');
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $startDate) !== 1) {
            $startDate = date('Y-m-d', strtotime('-29 days'));
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $endDate) !== 1) {
            $endDate = $today;
        }
        if ($startDate > $endDate) {
            [$startDate, $endDate] = [$endDate, $startDate];
        }
        if (strtotime($endDate) - strtotime($startDate) > 366 * 86400) {
            $startDate = date('Y-m-d', strtotime($endDate . ' -366 days'));
        }
        return [$startDate, $endDate];
    }

    /**
     * 数据统计总览（全部在单表上做聚合，跨 MySQL / SQLite）
     *
     * @return array<string,mixed>
     */
    public static function overview(string $startDate, string $endDate, array $cfg): array
    {
        self::ensureTable();
        [$startDate, $endDate] = self::normalizeRange($startDate, $endDate);
        $from = $startDate . ' 00:00:00';
        $to = $endDate . ' 23:59:59';
        $today = date('Y-m-d');
        $onlineSince = date('Y-m-d H:i:s', time() - 60 * Config::positiveInt($cfg, 'visitor_tracker_online_min', 5, 60));

        $period = Database::fetchOne(
            'SELECT COUNT(*) AS pv, COUNT(DISTINCT `visitor_id`) AS uv,'
            . ' COUNT(DISTINCT `ip_hash`) AS ip,'
            . ' COUNT(DISTINCT CASE WHEN `is_new` = 1 THEN `visitor_id` END) AS new_uv,'
            . ' SUM(`duration_sec`) AS duration_sum'
            . ' FROM `' . self::TABLE . '` WHERE `created_at` BETWEEN ? AND ?',
            [$from, $to]
        ) ?: [];
        $todayRow = Database::fetchOne(
            'SELECT COUNT(*) AS pv, COUNT(DISTINCT `visitor_id`) AS uv,'
            . ' COUNT(DISTINCT `ip_hash`) AS ip,'
            . ' COUNT(DISTINCT CASE WHEN `is_new` = 1 THEN `visitor_id` END) AS new_uv'
            . ' FROM `' . self::TABLE . '` WHERE `created_at` BETWEEN ? AND ?',
            [$today . ' 00:00:00', $today . ' 23:59:59']
        ) ?: [];
        $online = (int)(Database::fetchColumn(
            'SELECT COUNT(DISTINCT `visitor_id`) FROM `' . self::TABLE . '` WHERE `updated_at` >= ?',
            [$onlineSince]
        ) ?: 0);
        $totalPv = (int)(Database::fetchColumn('SELECT COUNT(*) FROM `' . self::TABLE . '`') ?: 0);

        $trend = Database::fetchAll(
            'SELECT SUBSTR(`created_at`, 1, 10) AS `date`, COUNT(*) AS pv,'
            . ' COUNT(DISTINCT `visitor_id`) AS uv, COUNT(DISTINCT `ip_hash`) AS ip'
            . ' FROM `' . self::TABLE . '` WHERE `created_at` BETWEEN ? AND ?'
            . ' GROUP BY SUBSTR(`created_at`, 1, 10) ORDER BY `date` ASC',
            [$from, $to]
        );

        $hours = Database::fetchAll(
            'SELECT SUBSTR(`created_at`, 12, 2) AS `hour`, COUNT(*) AS pv,'
            . ' COUNT(DISTINCT `visitor_id`) AS uv'
            . ' FROM `' . self::TABLE . '` WHERE `created_at` BETWEEN ? AND ?'
            . ' GROUP BY SUBSTR(`created_at`, 12, 2) ORDER BY `hour` ASC',
            [$from, $to]
        );
        $hourMap = [];
        foreach ($hours as $h) {
            $hourMap[(int)($h['hour'] ?? 0)] = [
                'hour' => (int)($h['hour'] ?? 0),
                'pv' => (int)($h['pv'] ?? 0),
                'uv' => (int)($h['uv'] ?? 0),
            ];
        }
        $hourly = [];
        for ($i = 0; $i < 24; $i++) {
            $hourly[] = $hourMap[$i] ?? ['hour' => $i, 'pv' => 0, 'uv' => 0];
        }

        $sources = Database::fetchAll(
            'SELECT `source_type`, COUNT(*) AS pv, COUNT(DISTINCT `visitor_id`) AS uv'
            . ' FROM `' . self::TABLE . '` WHERE `created_at` BETWEEN ? AND ?'
            . ' GROUP BY `source_type` ORDER BY pv DESC',
            [$from, $to]
        );
        $engines = Database::fetchAll(
            'SELECT `search_engine`, COUNT(*) AS pv, COUNT(DISTINCT `visitor_id`) AS uv'
            . ' FROM `' . self::TABLE . '` WHERE `created_at` BETWEEN ? AND ?'
            . " AND `source_type` = 'search' AND `search_engine` <> ''"
            . ' GROUP BY `search_engine` ORDER BY pv DESC LIMIT 10',
            [$from, $to]
        );
        $referers = Database::fetchAll(
            'SELECT `referer_host`, COUNT(*) AS pv, COUNT(DISTINCT `visitor_id`) AS uv'
            . ' FROM `' . self::TABLE . '` WHERE `created_at` BETWEEN ? AND ?'
            . " AND `source_type` = 'external' AND `referer_host` <> ''"
            . ' GROUP BY `referer_host` ORDER BY pv DESC LIMIT 10',
            [$from, $to]
        );
        $pages = Database::fetchAll(
            'SELECT `page_path`, MAX(`page_title`) AS `title`, COUNT(*) AS pv,'
            . ' COUNT(DISTINCT `visitor_id`) AS uv, ROUND(AVG(`duration_sec`)) AS avg_duration'
            . ' FROM `' . self::TABLE . '` WHERE `created_at` BETWEEN ? AND ?'
            . ' GROUP BY `page_path` ORDER BY pv DESC LIMIT 20',
            [$from, $to]
        );
        $devices = Database::fetchAll(
            'SELECT `device_type`, COUNT(*) AS pv, COUNT(DISTINCT `visitor_id`) AS uv'
            . ' FROM `' . self::TABLE . '` WHERE `created_at` BETWEEN ? AND ?'
            . ' GROUP BY `device_type` ORDER BY pv DESC',
            [$from, $to]
        );
        $oses = Database::fetchAll(
            'SELECT `os`, COUNT(*) AS pv, COUNT(DISTINCT `visitor_id`) AS uv'
            . ' FROM `' . self::TABLE . '` WHERE `created_at` BETWEEN ? AND ?'
            . ' GROUP BY `os` ORDER BY pv DESC LIMIT 12',
            [$from, $to]
        );
        $browsers = Database::fetchAll(
            'SELECT `browser`, COUNT(*) AS pv, COUNT(DISTINCT `visitor_id`) AS uv'
            . ' FROM `' . self::TABLE . '` WHERE `created_at` BETWEEN ? AND ?'
            . ' GROUP BY `browser` ORDER BY pv DESC LIMIT 12',
            [$from, $to]
        );
        $regions = Database::fetchAll(
            'SELECT `region`, COUNT(*) AS pv, COUNT(DISTINCT `visitor_id`) AS uv'
            . ' FROM `' . self::TABLE . '` WHERE `created_at` BETWEEN ? AND ?'
            . " AND `region` <> '' GROUP BY `region` ORDER BY pv DESC LIMIT 15",
            [$from, $to]
        );

        $pv = (int)($period['pv'] ?? 0);
        $uv = (int)($period['uv'] ?? 0);
        return [
            'start_date' => $startDate,
            'end_date' => $endDate,
            'summary' => [
                'today_pv' => (int)($todayRow['pv'] ?? 0),
                'today_uv' => (int)($todayRow['uv'] ?? 0),
                'today_ip' => (int)($todayRow['ip'] ?? 0),
                'today_new_uv' => (int)($todayRow['new_uv'] ?? 0),
                'online' => $online,
                'period_pv' => $pv,
                'period_uv' => $uv,
                'period_ip' => (int)($period['ip'] ?? 0),
                'period_new_uv' => (int)($period['new_uv'] ?? 0),
                'avg_duration' => $uv > 0 ? (int)round((int)($period['duration_sum'] ?? 0) / $pv) : 0,
                'total_pv' => $totalPv,
            ],
            'trend' => $trend,
            'hourly' => $hourly,
            'sources' => $sources,
            'engines' => $engines,
            'referers' => $referers,
            'pages' => $pages,
            'devices' => $devices,
            'oses' => $oses,
            'browsers' => $browsers,
            'regions' => $regions,
            'recent' => self::formatRows(self::recent(8, $cfg)),
        ];
    }

    /** @return list<array<string,mixed>> */
    public static function recent(int $limit, array $cfg): array
    {
        self::ensureTable();
        $rows = Database::fetchAll(
            'SELECT * FROM `' . self::TABLE . '` ORDER BY `id` DESC LIMIT ' . max(1, min(50, $limit))
        );
        return self::formatRows($rows, $cfg);
    }

    /** 访客明细分页查询 */
    public static function logs(array $filters, int $limit, int $offset, array $cfg): array
    {
        self::ensureTable();
        $where = ['1=1'];
        $params = [];
        if (!empty($filters['start_date'])) {
            $where[] = '`created_at` >= ?';
            $params[] = $filters['start_date'] . ' 00:00:00';
        }
        if (!empty($filters['end_date'])) {
            $where[] = '`created_at` <= ?';
            $params[] = $filters['end_date'] . ' 23:59:59';
        }
        foreach (['source_type', 'device_type', 'browser', 'os'] as $field) {
            $val = trim((string)($filters[$field] ?? ''));
            if ($val !== '') {
                $where[] = '`' . $field . '` = ?';
                $params[] = mb_substr($val, 0, 32);
            }
        }
        $keyword = trim((string)($filters['keyword'] ?? ''));
        if ($keyword !== '') {
            $where[] = '(`page_path` LIKE ? OR `page_title` LIKE ? OR `referer_host` LIKE ? OR `ip` LIKE ?)';
            $like = '%' . $keyword . '%';
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
        }
        $clause = implode(' AND ', $where);
        $total = (int)(Database::fetchColumn(
            'SELECT COUNT(*) FROM `' . self::TABLE . '` WHERE ' . $clause,
            $params
        ) ?: 0);
        $rows = Database::fetchAll(
            'SELECT * FROM `' . self::TABLE . '` WHERE ' . $clause
            . ' ORDER BY `id` DESC LIMIT ' . max(1, min(100, $limit)) . ' OFFSET ' . max(0, $offset),
            $params
        );
        return ['total' => $total, 'list' => self::formatRows($rows, $cfg)];
    }

    /** 按保留天数清理旧记录，返回删除条数 */
    public static function prune(int $days): int
    {
        self::ensureTable();
        $days = max(1, min(3650, $days));
        $before = date('Y-m-d H:i:s', time() - $days * 86400);
        return Database::delete(self::TABLE, '`created_at` < ?', [$before]);
    }

    /** 清空全部访客记录 */
    public static function clear(): int
    {
        self::ensureTable();
        return Database::delete(self::TABLE, '`id` > 0');
    }

    /** 后台输出脱敏：IP 默认打码，并裁掉完整 UA（只保留解析结果） */
    private static function formatRows(array $rows, ?array $cfg = null): array
    {
        $mask = $cfg === null ? true : Config::flag($cfg, 'visitor_tracker_mask_ip');
        $out = [];
        foreach ($rows as $r) {
            if (!is_array($r)) {
                continue;
            }
            $ip = (string)($r['ip'] ?? '');
            $out[] = [
                'id' => (int)($r['id'] ?? 0),
                'visitor_id' => substr((string)($r['visitor_id'] ?? ''), 0, 8),
                'ip' => $mask ? UaParser::maskIp($ip) : $ip,
                'page_path' => (string)($r['page_path'] ?? ''),
                'page_title' => (string)($r['page_title'] ?? ''),
                'referer_host' => (string)($r['referer_host'] ?? ''),
                'source_type' => (string)($r['source_type'] ?? 'direct'),
                'search_engine' => (string)($r['search_engine'] ?? ''),
                'device_type' => (string)($r['device_type'] ?? 'desktop'),
                'os' => (string)($r['os'] ?? '未知'),
                'browser' => (string)($r['browser'] ?? '未知'),
                'screen' => (string)($r['screen'] ?? ''),
                'language' => (string)($r['language'] ?? ''),
                'region' => (string)($r['region'] ?? ''),
                'user_id' => (int)($r['user_id'] ?? 0),
                'is_new' => (int)($r['is_new'] ?? 0),
                'duration_sec' => (int)($r['duration_sec'] ?? 0),
                'created_at' => (string)($r['created_at'] ?? ''),
                'updated_at' => (string)($r['updated_at'] ?? ''),
            ];
        }
        return $out;
    }
}
