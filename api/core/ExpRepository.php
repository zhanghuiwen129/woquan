<?php
declare(strict_types=1);
/**
 * Hublog 成长经验域数据仓储（V111）
 *
 * 承载经验系统的全部 SQL：规则读取、流水、日限原子计数、等级配置、用户等级字段。
 * 控制器与服务不直接拼 SQL，全部走这里，便于审计与测试。
 *
 * 并发要点：
 *   - 日限原子扣减用 `UPDATE exp_quotas SET used = used + ? WHERE ... AND used + ? <= ?`，
 *     首次插入用 INSERT ... ON DUPLICATE KEY UPDATE 是 MySQL 方言，这里改成
 *     「先 INSERT IGNORE 占位行（靠 uk_exp_quota 去重），再原子 UPDATE」两步，
 *     兼容 SQLite 测试库；rowCount=0 即超限。
 *   - 经验流水靠 uk_exp_once(user_id,event,biz_id) 去重；grant 先用 SELECT 判重，
 *     撞唯一键（1062）视为已发过，平滑返回。
 */
namespace Hublog\Core;

class ExpRepository
{
    /**
     * 后补的内置规则（老站升级到 V111 时 seed 里没有的）。
     * findRuleByEvent 查不到时按此幂等补齐，使新增埋点无需再发迁移即可生效。
     * 规则名与默认经验值对齐方案 3.3；后台可在规则页改写。
     */
    private const FALLBACK_RULES = [
        'featured' => ['name' => '内容被设精华', 'exp' => 50, 'daily_limit' => 0, 'total_limit' => 0, 'sort' => 6],
        'adopt'    => ['name' => '回答被采纳',   'exp' => 20, 'daily_limit' => 0, 'total_limit' => 0, 'sort' => 7],
        // V113：购买付费内容。默认 0=不改变既有激励；后台规则页配了经验才发放，退款时按订单冲回。
        'content_purchase' => ['name' => '购买付费内容', 'exp' => 0, 'daily_limit' => 0, 'total_limit' => 0, 'sort' => 8],
    ];

    /** 幂等补齐后补规则：已存在则不动，仅插入缺失的 */
    public static function ensureFallbackRules(): void
    {
        $now = date('Y-m-d H:i:s');
        foreach (self::FALLBACK_RULES as $event => $r) {
            try {
                if (Database::fetchColumn("SELECT id FROM exp_rules WHERE event = ? LIMIT 1", [$event])) {
                    continue;
                }
                Database::insert('exp_rules', [
                    'event' => $event, 'name' => $r['name'], 'exp' => $r['exp'],
                    'daily_limit' => $r['daily_limit'], 'total_limit' => $r['total_limit'],
                    'sort' => $r['sort'], 'status' => 1,
                    'created_at' => $now, 'updated_at' => $now,
                ]);
            } catch (\Throwable $e) {
                // 并发撞唯一键 / 表未就绪：忽略，下次再补
            }
        }
    }

    // ==================== 规则 / 等级配置 ====================

    /** 全部启用的经验规则，按 sort 升序 */
    public static function activeRules(): array
    {
        return Database::fetchAll(
            "SELECT id, event, name, exp, daily_limit, total_limit, status, sort
             FROM exp_rules WHERE status = 1 ORDER BY sort ASC, id ASC"
        );
    }

    /** 全部规则（含停用，后台管理用） */
    public static function allRules(): array
    {
        return Database::fetchAll(
            "SELECT * FROM exp_rules ORDER BY sort ASC, id ASC"
        );
    }

    /** 单条规则（含停用，后台编辑用） */
    public static function findRule(int $id): ?array
    {
        return Database::fetchOne("SELECT * FROM exp_rules WHERE id = ? LIMIT 1", [$id]);
    }

    public static function findRuleByEvent(string $event): ?array
    {
        // 新增埋点（featured/adopt）在老站可能无规则行，按需幂等补齐
        if (isset(self::FALLBACK_RULES[$event])) {
            self::ensureFallbackRules();
        }
        return Database::fetchOne("SELECT * FROM exp_rules WHERE event = ? LIMIT 1", [$event]);
    }

    /** 全部等级配置（含停用），按 level 升序 */
    public static function allLevels(bool $activeOnly = false): array
    {
        $where = $activeOnly ? 'WHERE status = 1 ' : '';
        return Database::fetchAll(
            "SELECT * FROM user_levels {$where}ORDER BY level ASC"
        );
    }

    /** 用户当前的 points / balance / exp / level / level_at / below_since / level_locked */
    public static function userState(int $userId): ?array
    {
        return Database::fetchOne(
            "SELECT id, exp, level, level_at, below_since, level_locked, points, balance, status, deleted_at
             FROM users WHERE id = ? LIMIT 1",
            [$userId]
        );
    }

    /** 批量取用户资源（列表/排行榜一次 JOIN 用，避免 N+1） */
    public static function usersState(array $userIds): array
    {
        $ids = array_values(array_filter(array_map('intval', $userIds)));
        if ($ids === []) {
            return [];
        }
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $rows = Database::fetchAll(
            "SELECT id, exp, level, points, balance FROM users WHERE id IN ({$ph})",
            $ids
        );
        $map = [];
        foreach ($rows as $row) {
            $map[(int)$row['id']] = $row;
        }
        return $map;
    }

    // ==================== 经验流水 ====================

    /** 该事件是否已为该业务发过经验（幂等判定） */
    public static function hasExpLog(int $userId, string $event, int $bizId): bool
    {
        // fetchColumn 无结果返回 false（不是 null），id 从 1 起，布尔化即可正确判空
        return (bool)Database::fetchColumn(
            "SELECT id FROM exp_logs WHERE user_id = ? AND event = ? AND biz_id = ? LIMIT 1",
            [$userId, $event, $bizId]
        );
    }

    /**
     * 写经验流水（幂等：uk_exp_once 去重）。
     * @return int 新流水 id；0=重复已存在（未写入）
     */
    public static function insertExpLog(
        int $userId,
        int $delta,
        string $event,
        int $bizId,
        int $balanceAfter,
        string $remark
    ): int {
        // 先判重（正常路径零异常）
        if (self::hasExpLog($userId, $event, $bizId)) {
            return 0;
        }
        try {
            return Database::insert('exp_logs', [
                'user_id' => $userId,
                'delta' => $delta,
                'event' => $event,
                'biz_id' => $bizId,
                'balance_after' => $balanceAfter,
                'remark' => $remark,
            ]);
        } catch (\Throwable $e) {
            // 并发下撞唯一键 = 另一请求已发过，视为幂等成功
            if (self::hasExpLog($userId, $event, $bizId)) {
                return 0;
            }
            throw $e;
        }
    }

    /** 用户经验流水（分页） */
    public static function expLogs(int $userId, int $offset, int $limit): array
    {
        return Database::fetchAll(
            "SELECT id, delta, event, biz_id, balance_after, remark, created_at
             FROM exp_logs WHERE user_id = ? ORDER BY id DESC LIMIT {$limit} OFFSET {$offset}",
            [$userId]
        );
    }

    public static function countExpLogs(int $userId): int
    {
        return (int)Database::fetchColumn(
            "SELECT COUNT(*) FROM exp_logs WHERE user_id = ?",
            [$userId]
        );
    }

    /** 事件累计发放次数（total_limit 用，按流水条数计） */
    public static function countEventUsed(int $userId, string $event): int
    {
        return (int)Database::fetchColumn(
            "SELECT COUNT(*) FROM exp_logs WHERE user_id = ? AND event = ? AND delta > 0",
            [$userId, $event]
        );
    }

    // ==================== 日限原子计数 ====================

    /** 当日已用次数 */
    public static function quotaUsed(int $userId, string $event, string $statDate): int
    {
        $row = Database::fetchOne(
            "SELECT used FROM exp_quotas WHERE user_id = ? AND event = ? AND stat_date = ? LIMIT 1",
            [$userId, $event, $statDate]
        );
        return $row ? (int)$row['used'] : 0;
    }

    /**
     * 占位当日计数行（幂等）。唯一键 uk_exp_quota 保证并发只有一个成功。
     */
    public static function ensureQuotaRow(int $userId, string $event, string $statDate): void
    {
        $exists = Database::fetchColumn(
            "SELECT id FROM exp_quotas WHERE user_id = ? AND event = ? AND stat_date = ? LIMIT 1",
            [$userId, $event, $statDate]
        );
        if ($exists) {
            return;
        }
        try {
            Database::insert('exp_quotas', [
                'user_id' => $userId,
                'event' => $event,
                'stat_date' => $statDate,
                'used' => 0,
            ]);
        } catch (\Throwable $e) {
            // 并发插入撞唯一键，忽略
        }
    }

    /**
     * 原子扣减日限额：used + n <= limit 才更新成功。
     * @return bool true=扣减成功（可发经验），false=超限
     */
    public static function consumeQuota(int $userId, string $event, string $statDate, int $n, int $limit): bool
    {
        self::ensureQuotaRow($userId, $event, $statDate);
        // 条件写 `used < 上限` 而非 `used + n <= 上限`：
        // ① 语义等价（本次发放固定占 1 个名额，n 目前恒为 1）；
        // ② 避免在 `used + ?` 中绑定参数——SQLite 会因类型亲和把 ? 当字符串导致比较失真，
        //    MySQL 生产库无此问题，但保持跨库一致更稳妥。
        $stmt = Database::query(
            "UPDATE exp_quotas SET used = used + ?
             WHERE user_id = ? AND event = ? AND stat_date = ? AND used < ?",
            [$n, $userId, $event, $statDate, $limit]
        );
        return $stmt->rowCount() > 0;
    }

    // ==================== 经验累计 / 等级字段 ====================

    /** 原子增加经验（支持负数回滚），返回变动后累计 */
    public static function addExp(int $userId, int $delta): int
    {
        Database::query(
            "UPDATE users SET exp = exp + ? WHERE id = ?",
            [$delta, $userId]
        );
        return (int)Database::fetchColumn("SELECT exp FROM users WHERE id = ? LIMIT 1", [$userId]);
    }

    /** 回写等级字段（写时刷新，纯性能优化） */
    public static function writeLevel(int $userId, int $level, ?string $levelAt, ?string $belowSince): void
    {
        $data = ['level' => $level];
        if ($levelAt !== null) {
            $data['level_at'] = $levelAt;
        }
        $data['below_since'] = $belowSince; // null 也写，清掉缓冲起点
        Database::update('users', $data, 'id = ?', [$userId]);
    }

    // ==================== 升降级历史 ====================

    public static function insertLevelLog(
        int $userId,
        int $from,
        int $to,
        string $reason,
        array $snapshot,
        int $operatorId,
        string $remark
    ): void {
        Database::insert('level_logs', [
            'user_id' => $userId,
            'from_level' => $from,
            'to_level' => $to,
            'reason' => $reason,
            'snapshot_json' => json_encode($snapshot, JSON_UNESCAPED_UNICODE),
            'operator_id' => $operatorId,
            'remark' => $remark,
        ]);
    }

    public static function levelLogs(int $userId, int $limit = 50): array
    {
        $limit = max(1, min(200, $limit));
        return Database::fetchAll(
            "SELECT id, from_level, to_level, reason, snapshot_json, operator_id, remark, created_at
             FROM level_logs WHERE user_id = ? ORDER BY id DESC LIMIT {$limit}",
            [$userId]
        );
    }

    // ==================== 后台管理 ====================

    /** 保存等级配置（新增 or 更新） */
    public static function saveLevel(array $data, int $id): int
    {
        if ($id > 0) {
            Database::update('user_levels', $data, 'id = ?', [$id]);
            return $id;
        }
        return Database::insert('user_levels', $data);
    }

    public static function deleteLevel(int $id): void
    {
        Database::delete('user_levels', 'id = ?', [$id]);
    }

    /** 保存经验规则（按 event upsert，靠 uk_exp_event） */
    public static function saveRule(array $data, int $id): int
    {
        if ($id > 0) {
            Database::update('exp_rules', $data, 'id = ?', [$id]);
            return $id;
        }
        $exists = self::findRuleByEvent((string)($data['event'] ?? ''));
        if ($exists) {
            Database::update('exp_rules', $data, 'id = ?', [(int)$exists['id']]);
            return (int)$exists['id'];
        }
        return Database::insert('exp_rules', $data);
    }

    public static function deleteRule(int $id): void
    {
        Database::delete('exp_rules', 'id = ?', [$id]);
    }

    /** 后台经验流水（可按用户/事件筛选） */
    public static function adminExpLogs(string $event, int $userId, int $offset, int $limit): array
    {
        $where = ['1 = 1'];
        $params = [];
        if ($event !== '') {
            $where[] = 'event = ?';
            $params[] = $event;
        }
        if ($userId > 0) {
            $where[] = 'user_id = ?';
            $params[] = $userId;
        }
        $w = implode(' AND ', $where);
        $limit = max(1, min(200, $limit));
        return Database::fetchAll(
            "SELECT l.*, u.username, u.nickname FROM exp_logs l
             LEFT JOIN users u ON u.id = l.user_id
             WHERE {$w} ORDER BY l.id DESC LIMIT {$limit} OFFSET {$offset}",
            $params
        );
    }

    public static function countAdminExpLogs(string $event, int $userId): int
    {
        $where = ['1 = 1'];
        $params = [];
        if ($event !== '') {
            $where[] = 'event = ?';
            $params[] = $event;
        }
        if ($userId > 0) {
            $where[] = 'user_id = ?';
            $params[] = $userId;
        }
        $w = implode(' AND ', $where);
        return (int)Database::fetchColumn("SELECT COUNT(*) FROM exp_logs WHERE {$w}", $params);
    }

    /** 用户等级一览（后台用户列表增强） */
    public static function adminUsersWithLevel(string $keyword, int $offset, int $limit): array
    {
        $where = ['u.deleted_at IS NULL'];
        $params = [];
        if ($keyword !== '') {
            $where[] = '(u.username LIKE ? OR u.nickname LIKE ?)';
            $like = '%' . $keyword . '%';
            $params[] = $like;
            $params[] = $like;
        }
        $w = implode(' AND ', $where);
        $limit = max(1, min(100, $limit));
        return Database::fetchAll(
            "SELECT u.id, u.username, u.nickname, u.exp, u.level, u.level_at, u.level_locked,
                    u.points, u.balance, u.vip_level
             FROM users u WHERE {$w} ORDER BY u.level DESC, u.exp DESC LIMIT {$limit} OFFSET {$offset}",
            $params
        );
    }

    public static function countAdminUsersWithLevel(string $keyword): int
    {
        $where = ['deleted_at IS NULL'];
        $params = [];
        if ($keyword !== '') {
            $where[] = '(username LIKE ? OR nickname LIKE ?)';
            $like = '%' . $keyword . '%';
            $params[] = $like;
            $params[] = $like;
        }
        $w = implode(' AND ', $where);
        return (int)Database::fetchColumn("SELECT COUNT(*) FROM users WHERE {$w}", $params);
    }
}
