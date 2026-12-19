<?php
declare(strict_types=1);
/**
 * Hublog 成长等级服务（V111）
 *
 * 核心机制：等级是「实时派生」的，不是一次性永久授予。
 *   判定公式（读时现算）：当前等级 = 满足以下全部条件的最高 level
 *     exp >= exp_required && points >= points_required && balance >= balance_required（0=不要求）
 *   升级不扣资源；资源被花掉导致不达标 → 经缓冲后掉级。
 *
 * 双保险：
 *   1. 读时现算 compute()：展示层按当前资源现算，绕过「余额扣减分散」的问题；
 *   2. 写时刷新 refresh()：exp 变动 / 积分 / 余额变动后回写 users.level（纯性能优化）。
 *
 * 降级三道缓冲（全部后台可配，防「深夜突然掉级」与阈值横跳）：
 *   - protect_days：升级后 N 天内不降级；
 *   - degrade_buffer_days：连续 M 天低于阈值才真降（users.below_since 记起点）；
 *   - 单次只降一级 + no_degrade_below 以下永不降级；
 *   - level_locked：后台锁定后完全不参与自动升降。
 *
 * 不回收原则：掉级只改显示等级，已发积分/权益/徽章一律不回收。
 * VIP 并列轴：vip_level 与本 level 互不影响，分别展示。
 */
namespace Hublog\Core;

class LevelService
{
    /** 等级配置的静态缓存（单次请求内复用，配置变更由 AdminLevelController 清缓存） */
    private static ?array $levelsCache = null;
    public const LEVELS_CACHE_KEY = 'exp_levels_active';

    /** 配置变更时调用，清进程内与持久缓存 */
    public static function clearCache(): void
    {
        self::$levelsCache = null;
        try {
            Cache::delete(self::LEVELS_CACHE_KEY);
        } catch (\Throwable $e) {
            // 忽略
        }
    }

    /** 启用的等级配置（升序） */
    public static function levels(): array
    {
        if (self::$levelsCache !== null) {
            return self::$levelsCache;
        }
        $levels = Cache::remember(self::LEVELS_CACHE_KEY, function () {
            return ExpRepository::allLevels(true);
        }, 3600);
        self::$levelsCache = $levels;
        return $levels;
    }

    /**
     * 读时现算：按当前 exp/points/balance 算出满足全部门槛的最高等级。
     * @param array $levels 等级配置（升序）
     * @param int $points 拥有积分
     * @param float $balance 拥有余额
     * @return int 等级号；无任何配置时返回 1（保底，避免界面崩）
     */
    public static function compute(int $exp, int $points, float $balance, array $levels): int
    {
        if ($levels === []) {
            return 1;
        }
        $best = 0;
        foreach ($levels as $lv) {
            $needExp = (int)($lv['exp_required'] ?? 0);
            $needPts = (int)($lv['points_required'] ?? 0);
            $needBal = (float)($lv['balance_required'] ?? 0);
            if ($exp >= $needExp && $points >= $needPts && $balance >= $needBal) {
                $best = (int)$lv['level'];
            }
        }
        return $best > 0 ? $best : (int)($levels[0]['level'] ?? 1);
    }

    /**
     * 读时现算展示等级（含降级缓冲）。
     *
     * 关键：达标/升级方向直接返回现算值，零写库（覆盖高频列表/序列化场景）；
     * 仅当「当前资源不达标」时惰性触发一次 refresh —— 因为余额扣减数处分散、
     * 无法全部挂钩子，靠这里让 below_since 起算、缓冲到期真正降级并写 level_logs，
     * 从而闭环「花掉资源经缓冲后掉级」。保护期/缓冲期未到时 refresh 返回 noop，
     * 仍显示已保存等级，不会突然掉级。
     */
    public static function displayLevel(array $state): int
    {
        $saved = (int)($state['level'] ?? 1);
        if (!empty($state['level_locked'])) {
            return $saved;
        }
        $levels = self::levels();
        $target = self::compute(
            (int)($state['exp'] ?? 0),
            (int)($state['points'] ?? 0),
            (float)($state['balance'] ?? 0),
            $levels
        );
        if ($target >= $saved) {
            return $target;
        }
        $uid = (int)($state['id'] ?? 0);
        if ($uid > 0) {
            self::refresh($uid);
            $fresh = ExpRepository::userState($uid);
            if ($fresh) {
                return (int)($fresh['level'] ?? $saved);
            }
        }
        return $saved;
    }

    /**
     * 写时刷新：按当前资源重算等级，处理升降级 + 缓冲 + 徽章 + 历史日志。
     * 返回 ['from'=>int,'to'=>int,'changed'=>bool,'reason'=>string]
     */
    public static function refresh(int $userId): array
    {
        $noop = ['from' => 0, 'to' => 0, 'changed' => false, 'reason' => 'none'];
        if ($userId <= 0) {
            return $noop;
        }
        try {
            $state = ExpRepository::userState($userId);
            if (!$state) {
                return $noop;
            }
            $from = (int)($state['level'] ?? 1);
            if (!empty($state['level_locked'])) {
                return $noop;
            }
            $levels = self::levels();
            $target = self::compute(
                (int)($state['exp'] ?? 0),
                (int)($state['points'] ?? 0),
                (float)($state['balance'] ?? 0),
                $levels
            );
            $now = date('Y-m-d H:i:s');

            if ($target > $from) {
                // 升级：直达目标级（可跨级），重置缓冲起点，发沿途徽章
                ExpRepository::writeLevel($userId, $target, $now, null);
                self::awardBadges($userId, $from, $target, $levels);
                ExpRepository::insertLevelLog(
                    $userId, $from, $target, 'upgrade',
                    self::snapshot($state, $target), 0, ''
                );
                return ['from' => $from, 'to' => $target, 'changed' => true, 'reason' => 'upgrade'];
            }

            if ($target < $from) {
                $decision = self::applyDegradeBuffer($state, $target, $levels, true);
                if ($decision['changed']) {
                    $to = (int)$decision['level'];
                    ExpRepository::writeLevel($userId, $to, $now, $decision['below_since']);
                    // 基线 4.2#12：掉级徽章策略（0=保留 / 1=冻结 / 2=撤销），配置在等级 perks_json.demote_badge_policy
                    self::applyDemoteBadgePolicy($userId, $from, $to, $levels);
                    ExpRepository::insertLevelLog(
                        $userId, $from, $to, 'degrade',
                        self::snapshot($state, $to), 0, ''
                    );
                    return ['from' => $from, 'to' => $to, 'changed' => true, 'reason' => 'degrade'];
                }
                // 仅更新 below_since 缓冲起点（未真正降级）
                if ($decision['below_since_changed']) {
                    ExpRepository::writeLevel($userId, $from, $state['level_at'] ?? null, $decision['below_since']);
                }
                return $noop;
            }

            // target == from：资源恢复达标，清掉此前的缓冲起点
            if (!empty($state['below_since'])) {
                ExpRepository::writeLevel($userId, $from, $state['level_at'] ?? null, null);
            }
            return $noop;
        } catch (\Throwable $e) {
            Logger::error('[Hublog LevelService] refresh 失败 user=' . $userId . ': ' . $e->getMessage());
            return $noop;
        }
    }

    /**
     * 降级缓冲判定。
     * @param bool $write 为 true 时允许返回「只降一级」的结果；false 仅供展示（同样套缓冲）
     * @return array{level:int,changed:bool,below_since:?string,below_since_changed:bool}
     */
    private static function applyDegradeBuffer(
        array $state,
        int $target,
        array $levels,
        bool $write
    ): array {
        $from = (int)($state['level'] ?? 1);
        $cfg = self::levelConfig($from, $levels);
        $result = [
            'level' => $from, 'changed' => false,
            'below_since' => $state['below_since'] ?? null,
            'below_since_changed' => false,
        ];

        // 低段位不降级
        $floor = $cfg ? (int)($cfg['no_degrade_below'] ?? 1) : 1;
        if ($from <= $floor) {
            return $result;
        }

        // 等级保护期：升级/降级后 N 天内不降级
        $protect = $cfg ? (int)($cfg['protect_days'] ?? 0) : 0;
        $levelAt = $state['level_at'] ?? null;
        if ($protect > 0 && $levelAt) {
            $until = strtotime($levelAt) + $protect * 86400;
            if (time() < $until) {
                return $result;
            }
        }

        // 降级缓冲：连续 M 天低于阈值才真降
        $buffer = $cfg ? (int)($cfg['degrade_buffer_days'] ?? 0) : 0;
        $belowSince = $state['below_since'] ?? null;
        if ($buffer > 0) {
            if (!$belowSince) {
                if ($write) {
                    $result['below_since'] = date('Y-m-d H:i:s');
                    $result['below_since_changed'] = true;
                }
                return $result;
            }
            if (time() < strtotime($belowSince) + $buffer * 86400) {
                return $result;
            }
        }

        // 缓冲到期：只降一级（不低于 floor，也不高于 target+1 的合理跨度）
        $to = max($from - 1, $floor, $target);
        if ($to >= $from) {
            return $result;
        }
        if ($write) {
            $result['level'] = $to;
            $result['changed'] = true;
            $result['below_since'] = null; // 降级后重置缓冲起点
        } else {
            // 展示层：只反映一级下降，不写库
            $result['level'] = $to;
        }
        return $result;
    }

    /**
     * 掉级徽章策略（基线 4.2#12）：
     * perks_json 里 demote_badge_policy = 0 保留（默认）/ 1 冻结 / 2 撤销。
     * 只处理本次跨过的等级段 (to, from] 上绑定的徽章，不碰其它来源发的徽章。
     */
    private static function applyDemoteBadgePolicy(int $userId, int $from, int $to, array $levels): void
    {
        $cfg = self::levelConfig($from, $levels);
        $perks = [];
        if ($cfg && !empty($cfg['perks_json'])) {
            $decoded = json_decode((string)$cfg['perks_json'], true);
            if (is_array($decoded)) $perks = $decoded;
        }
        $policy = (int)($perks['demote_badge_policy'] ?? 0);
        if ($policy !== 1 && $policy !== 2) {
            return; // 0=保留，不动徽章
        }
        $state = $policy === 1 ? BadgeService::STATE_FREEZE : BadgeService::STATE_REVOKE;
        foreach ($levels as $lv) {
            $lvNum = (int)$lv['level'];
            if ($lvNum <= $to || $lvNum > $from) continue;
            $badgeId = (int)($lv['reward_badge_id'] ?? 0);
            if ($badgeId <= 0) continue;
            try {
                Database::query(
                    "UPDATE user_badges SET state = ? WHERE user_id = ? AND badge_id = ? AND grant_type = 'auto'",
                    [$state, $userId, $badgeId]
                );
            } catch (\Throwable $e) {
                // 徽章策略失败不影响降级结果
            }
        }
    }

    /** 取某等级的配置行 */
    private static function levelConfig(int $level, array $levels): ?array
    {
        foreach ($levels as $lv) {
            if ((int)$lv['level'] === $level) {
                return $lv;
            }
        }
        return null;
    }

    /** 触发时资源快照（审计用） */
    private static function snapshot(array $state, int $target): array
    {
        return [
            'exp' => (int)($state['exp'] ?? 0),
            'points' => (int)($state['points'] ?? 0),
            'balance' => (float)($state['balance'] ?? 0),
            'to_level' => $target,
        ];
    }

    /**
     * 升级发徽章：为 (from, to] 每一级绑定 reward_badge_id 发徽章。
     * 用 user_badges 的 uk_user_badge 去重；徽章不存在（badge_id=0 或脏数据）跳过。
     */
    private static function awardBadges(int $userId, int $from, int $to, array $levels): void
    {
        foreach ($levels as $lv) {
            $lvNum = (int)$lv['level'];
            if ($lvNum <= $from || $lvNum > $to) {
                continue;
            }
            $badgeId = (int)($lv['reward_badge_id'] ?? 0);
            if ($badgeId <= 0) {
                continue;
            }
            $exists = Database::fetchColumn(
                "SELECT id FROM user_badges WHERE user_id = ? AND badge_id = ? LIMIT 1",
                [$userId, $badgeId]
            );
            if ($exists) {
                continue;
            }
            try {
                Database::insert('user_badges', [
                    'user_id' => $userId,
                    'badge_id' => $badgeId,
                    'state' => BadgeService::STATE_UNLOCK,
                    'unlock_time' => date('Y-m-d H:i:s'),
                    'grant_type' => 'auto',
                    'remark' => '成长等级 Lv.' . $lvNum . ' 达成',
                ]);
            } catch (\Throwable $e) {
                // 并发撞唯一键忽略
            }
        }
    }

    /**
     * 用户等级全景（用户中心 / 序列化器统一入口）。
     * 返回：level / level_name / title / exp / current_level_exp / next_level_exp / progress / points / balance / locked
     */
    public static function profile(int $userId): array
    {
        $state = ExpRepository::userState($userId);
        if (!$state) {
            return self::emptyProfile();
        }
        $levels = self::levels();
        $exp = (int)($state['exp'] ?? 0);
        $points = (int)($state['points'] ?? 0);
        $balance = (float)($state['balance'] ?? 0);
        $level = self::displayLevel($state);
        $cfg = self::levelConfig($level, $levels);

        // 下一级：找 level > 当前且启用的最小级
        $next = null;
        foreach ($levels as $lv) {
            if ((int)$lv['level'] > $level) {
                $next = $lv;
                break;
            }
        }
        $curNeed = $cfg ? (int)($cfg['exp_required'] ?? 0) : 0;
        $nextNeed = $next ? (int)($next['exp_required'] ?? 0) : 0;
        $progress = 0;
        if ($next && $nextNeed > $curNeed) {
            $progress = (int)round(($exp - $curNeed) * 100 / ($nextNeed - $curNeed));
            $progress = max(0, min(100, $progress));
        }

        return [
            'level' => $level,
            'level_name' => $cfg['name'] ?? ('Lv.' . $level),
            'title' => $cfg['name'] ?? ('Lv.' . $level),
            'exp' => $exp,
            'current_level_exp' => $curNeed,
            'next_level_exp' => $nextNeed,
            'next_level' => $next ? (int)$next['level'] : null,
            'progress' => $progress,
            'points' => $points,
            'balance' => $balance,
            'locked' => !empty($state['level_locked']) ? 1 : 0,
            // 方案 3.4：权益读取接口。只暴露权益项，不暴露内部降级策略键。
            'perks' => self::publicPerks($cfg),
        ];
    }

    /** 解析并净化等级权益，供前端展示；过滤掉内部策略字段 */
    private static function publicPerks(?array $cfg): array
    {
        if (!$cfg || empty($cfg['perks_json'])) return [];
        $decoded = json_decode((string)$cfg['perks_json'], true);
        if (!is_array($decoded)) return [];
        unset($decoded['demote_badge_policy']); // 内部策略，不对用户暴露
        return $decoded;
    }

    private static function emptyProfile(): array
    {
        return [
            'level' => 1, 'level_name' => 'Lv.1', 'title' => 'Lv.1',
            'exp' => 0, 'current_level_exp' => 0, 'next_level_exp' => 0,
            'next_level' => null, 'progress' => 0, 'points' => 0,
            'balance' => 0, 'locked' => 0, 'perks' => [],
        ];
    }

    /**
     * 手动调整等级（后台）：写 users.level + 日志，解锁与否由调用方决定。
     */
    public static function manualSet(int $userId, int $level, int $operatorId, string $remark): bool
    {
        $state = ExpRepository::userState($userId);
        if (!$state) {
            return false;
        }
        $from = (int)($state['level'] ?? 1);
        ExpRepository::writeLevel($userId, $level, date('Y-m-d H:i:s'), null);
        ExpRepository::insertLevelLog(
            $userId, $from, $level, 'manual',
            self::snapshot($state, $level), $operatorId, $remark
        );
        self::awardBadges($userId, $from, $level, self::levels());
        return true;
    }

    /**
     * 全量重算（配置变更 / 运维触发）。逐用户刷新，返回统计。
     * 大站应由 JobQueue 分批调用 rebuildChunk，避免单次请求超时。
     */
    public static function rebuildAll(int $limit = 0): array
    {
        self::clearCache();
        $sql = "SELECT id FROM users WHERE deleted_at IS NULL";
        if ($limit > 0) {
            $sql .= " LIMIT " . (int)$limit;
        }
        $ids = array_column(Database::fetchAll($sql), 'id');
        $changed = 0;
        foreach ($ids as $id) {
            $r = self::refresh((int)$id);
            if ($r['changed']) {
                $changed++;
            }
        }
        return ['total' => count($ids), 'changed' => $changed];
    }
}
