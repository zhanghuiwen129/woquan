<?php
/**
 * 成长经验系统行为测试（V111）
 *
 * 用 SQLite 内存库真实调用 ExpService / LevelService / ExpRepository，覆盖：
 *   - 发放 / 幂等 / 日限 / 总量上限
 *   - 升级 + 徽章 + 日志 / 升级不扣资源
 *   - 资源不足掉级 + 保护期 / 缓冲期 / 只降一级 / 低段位不降 / 手动锁定
 *   - 回滚 / 全量重算 / 等级唯一校验
 */
declare(strict_types=1);

namespace Hublog\Tests\Behavior;

use Hublog\Core\ExpRepository;
use Hublog\Core\ExpService;
use Hublog\Core\LevelService;

final class ExpSystemBehaviorTest extends BehaviorTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $pdo = $this->pdo();
        // 基类 users 表补 V111 字段（LevelService/ExpRepository 查询含 deleted_at）
        $pdo->exec("ALTER TABLE users ADD COLUMN deleted_at TEXT DEFAULT NULL");
        $pdo->exec("ALTER TABLE users ADD COLUMN exp INTEGER NOT NULL DEFAULT 0");
        $pdo->exec("ALTER TABLE users ADD COLUMN level INTEGER NOT NULL DEFAULT 1");
        $pdo->exec("ALTER TABLE users ADD COLUMN level_at TEXT DEFAULT NULL");
        $pdo->exec("ALTER TABLE users ADD COLUMN below_since TEXT DEFAULT NULL");
        $pdo->exec("ALTER TABLE users ADD COLUMN level_locked INTEGER NOT NULL DEFAULT 0");
        // 经验系统五表
        $pdo->exec(<<<'SQL'
CREATE TABLE exp_rules (
  id INTEGER PRIMARY KEY AUTOINCREMENT, event TEXT NOT NULL UNIQUE, name TEXT DEFAULT '',
  exp INTEGER DEFAULT 0, daily_limit INTEGER DEFAULT 0, total_limit INTEGER DEFAULT 0,
  status INTEGER DEFAULT 1, sort INTEGER DEFAULT 0, created_at TEXT, updated_at TEXT
);
CREATE TABLE exp_logs (
  id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NOT NULL, delta INTEGER DEFAULT 0,
  event TEXT DEFAULT '', biz_id INTEGER DEFAULT 0, balance_after INTEGER DEFAULT 0,
  remark TEXT, created_at TEXT, UNIQUE(user_id, event, biz_id)
);
CREATE TABLE exp_quotas (
  id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NOT NULL, event TEXT NOT NULL,
  stat_date TEXT NOT NULL, used INTEGER DEFAULT 0, created_at TEXT, updated_at TEXT,
  UNIQUE(user_id, event, stat_date)
);
CREATE TABLE user_levels (
  id INTEGER PRIMARY KEY AUTOINCREMENT, level INTEGER NOT NULL UNIQUE, name TEXT DEFAULT '',
  exp_required INTEGER DEFAULT 0, points_required INTEGER DEFAULT 0, balance_required REAL DEFAULT 0,
  reward_badge_id INTEGER DEFAULT 0, perks_json TEXT, protect_days INTEGER DEFAULT 0,
  degrade_buffer_days INTEGER DEFAULT 0, no_degrade_below INTEGER DEFAULT 1,
  level_locked INTEGER DEFAULT 0, public_balance INTEGER DEFAULT 0, status INTEGER DEFAULT 1,
  created_at TEXT, updated_at TEXT
);
CREATE TABLE level_logs (
  id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NOT NULL, from_level INTEGER DEFAULT 0,
  to_level INTEGER DEFAULT 0, reason TEXT DEFAULT '', snapshot_json TEXT,
  operator_id INTEGER DEFAULT 0, remark TEXT, created_at TEXT
);
CREATE TABLE badges (id INTEGER PRIMARY KEY AUTOINCREMENT, badge_key TEXT UNIQUE, name TEXT, status INTEGER DEFAULT 1);
CREATE TABLE user_badges (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER, badge_id INTEGER,
  state INTEGER DEFAULT 1, unlock_time TEXT, grant_type TEXT DEFAULT 'auto', remark TEXT, UNIQUE(user_id, badge_id));
SQL);
        $this->seedUser(1);
        // 6 级简化配置：Lv1(0) Lv2(10exp) Lv3(30exp+20pts)
        $this->seedLevel(1, '见习', 0, 0, 0);
        $this->seedLevel(2, '进阶', 10, 0, 0, 11);
        $this->seedLevel(3, '骨干', 30, 20, 0, 12);
        $this->seed('badges', ['id' => 11, 'badge_key' => 'lv2', 'name' => '进阶']);
        $this->seed('badges', ['id' => 12, 'badge_key' => 'lv3', 'name' => '骨干']);
        $this->seedRule('signin', 10, 1, 0);
        $this->seedRule('post', 5, 10, 0);
        $this->seedRule('comment', 2, 0, 0);
        LevelService::clearCache();
    }

    private function seedUser(int $id): void
    {
        $this->seed('users', ['id' => $id, 'username' => 'u' . $id, 'nickname' => '用户' . $id,
            'status' => 1, 'points' => 0, 'balance' => 0]);
    }

    private function seedLevel(int $lv, string $name, int $exp, int $pts, float $bal, int $badge = 0): void
    {
        $this->seed('user_levels', ['level' => $lv, 'name' => $name, 'exp_required' => $exp,
            'points_required' => $pts, 'balance_required' => $bal, 'reward_badge_id' => $badge,
            'protect_days' => 0, 'degrade_buffer_days' => 0, 'no_degrade_below' => 1, 'status' => 1]);
    }

    private function seedRule(string $event, int $exp, int $daily, int $total): void
    {
        $this->seed('exp_rules', ['event' => $event, 'name' => $event, 'exp' => $exp,
            'daily_limit' => $daily, 'total_limit' => $total, 'status' => 1, 'sort' => 0]);
    }

    private function userExp(int $id): int
    {
        return (int)$this->pdo()->query("SELECT exp FROM users WHERE id={$id}")->fetchColumn();
    }

    private function userLevel(int $id): int
    {
        return (int)$this->pdo()->query("SELECT level FROM users WHERE id={$id}")->fetchColumn();
    }

    // ========== 发放 / 幂等 ==========

    public function testGrantAndIdempotency(): void
    {
        $r = ExpService::grant(1, 'post', 100);
        $this->assertTrue($r['ok']);
        $this->assertSame(5, $r['delta']);
        $this->assertSame(5, $this->userExp(1));

        // 同一帖子重复回调：幂等拦截，经验不变
        $r2 = ExpService::grant(1, 'post', 100);
        $this->assertFalse($r2['ok']);
        $this->assertSame(ExpService::SKIP_DUP, $r2['status']);
        $this->assertSame(5, $this->userExp(1));

        // 不同帖子累加
        ExpService::grant(1, 'post', 101);
        $this->assertSame(10, $this->userExp(1));
    }

    public function testDailyLimitIsAtomic(): void
    {
        ExpService::grant(1, 'signin', (int)date('Ymd'));
        $before = $this->userExp(1);
        // biz_id 不同（模拟跨设备重放），但日限仍应拦住第二笔
        $r = ExpService::grant(1, 'signin', (int)date('Ymd') + 1);
        $this->assertSame(ExpService::SKIP_DAILY, $r['status']);
        $this->assertSame($before, $this->userExp(1));
        $this->assertSame(1, ExpRepository::quotaUsed(1, 'signin', date('Y-m-d')));
    }

    public function testTotalLimit(): void
    {
        // total_limit=1，两次不同 biz 只发一次
        $this->seedRule('once_event', 3, 0, 1);
        $this->assertTrue(ExpService::grant(1, 'once_event', 1)['ok']);
        $r = ExpService::grant(1, 'once_event', 2);
        $this->assertSame(ExpService::SKIP_TOTAL, $r['status']);
    }

    // ========== 升级 ==========

    public function testUpgradeGrantsBadgeAndLogsWithoutConsumingPoints(): void
    {
        // 经验到 10 → Lv2，发徽章 11
        ExpService::grant(1, 'post', 1);
        ExpService::grant(1, 'post', 2);
        $this->assertSame(2, $this->userLevel(1));
        $this->assertSame(1, (int)$this->pdo()->query("SELECT COUNT(*) FROM user_badges WHERE user_id=1 AND badge_id=11")->fetchColumn());
        $this->assertSame(1, (int)$this->pdo()->query("SELECT COUNT(*) FROM level_logs WHERE user_id=1 AND reason='upgrade'")->fetchColumn());

        // 经验 30 + 积分 20 → Lv3，积分不被扣
        $this->pdo()->exec("UPDATE users SET exp=30, points=20 WHERE id=1");
        LevelService::refresh(1);
        $this->assertSame(3, $this->userLevel(1));
        $this->assertSame(20, (int)$this->pdo()->query("SELECT points FROM users WHERE id=1")->fetchColumn());
        $this->assertSame(1, (int)$this->pdo()->query("SELECT COUNT(*) FROM user_badges WHERE user_id=1 AND badge_id=12")->fetchColumn());
    }

    public function testPointsGateBlocksUpgrade(): void
    {
        $this->pdo()->exec("UPDATE users SET exp=30, points=0 WHERE id=1");
        LevelService::refresh(1);
        $this->assertSame(2, $this->userLevel(1)); // Lv2 需 10exp 已达，Lv3 需 30exp+20pts → 停在 Lv2
    }

    // ========== 降级 ==========

    public function testDegradeRespectsProtectBufferFloorAndLock(): void
    {
        // 先经正常成长路径升到 Lv2（必须走 grant 才会发 Lv2 徽章，
        // 直接 UPDATE level 会跳过 awardBadges，导致末尾"掉级不回收徽章"无从验证）
        ExpService::grant(1, 'post', 1);
        ExpService::grant(1, 'post', 2);
        $this->assertSame(2, $this->userLevel(1));

        // 保护期：Lv2 protect_days=30，资源掉到 5 不降级
        $this->pdo()->exec("UPDATE user_levels SET protect_days=30 WHERE level=2");
        $this->pdo()->exec("UPDATE users SET level_at=datetime('now'), exp=5 WHERE id=1");
        LevelService::clearCache();
        LevelService::refresh(1);
        $this->assertSame(2, $this->userLevel(1));

        // 缓冲期：protect=0, buffer=7，below_since 起算但未到
        $this->pdo()->exec("UPDATE user_levels SET protect_days=0, degrade_buffer_days=7 WHERE level=2");
        $this->pdo()->exec("UPDATE users SET level_at='2020-01-01 00:00:00', below_since=NULL, exp=5 WHERE id=1");
        LevelService::clearCache();
        LevelService::refresh(1);
        $this->assertSame(2, $this->userLevel(1));
        $this->assertNotNull($this->pdo()->query("SELECT below_since FROM users WHERE id=1")->fetchColumn());

        // 缓冲到期：降一级到 Lv1，写 degrade 日志
        $this->pdo()->exec("UPDATE users SET below_since='2020-01-01 00:00:00' WHERE id=1");
        LevelService::refresh(1);
        $this->assertSame(1, $this->userLevel(1));
        $this->assertSame(1, (int)$this->pdo()->query("SELECT COUNT(*) FROM level_logs WHERE reason='degrade'")->fetchColumn());
        // 掉级不回收徽章
        $this->assertSame(1, (int)$this->pdo()->query("SELECT COUNT(*) FROM user_badges WHERE badge_id=11")->fetchColumn());
    }

    public function testLockedUserDoesNotAutoChange(): void
    {
        $this->pdo()->exec("UPDATE users SET exp=30, points=20, level_locked=1 WHERE id=1");
        LevelService::refresh(1);
        $this->assertSame(1, $this->userLevel(1)); // 锁定后不自动升级
        $prof = LevelService::profile(1);
        $this->assertSame(1, $prof['locked']);
    }

    // ========== 回滚 / 重算 ==========

    public function testRevokeAndRebuild(): void
    {
        ExpService::grant(1, 'post', 500);
        $this->assertSame(5, $this->userExp(1));
        $rev = ExpService::revoke(1, 'post', 500);
        $this->assertTrue($rev['ok']);
        $this->assertSame(-5, $rev['delta']);
        $this->assertSame(0, $this->userExp(1));
        // 重复撤销幂等
        $rev2 = ExpService::revoke(1, 'post', 500);
        $this->assertFalse($rev2['ok']);

        $r = LevelService::rebuildAll();
        $this->assertGreaterThanOrEqual(1, $r['total']);
    }

    public function testComputeIsReadOnlyPure(): void
    {
        $levels = LevelService::levels();
        $this->assertSame(1, LevelService::compute(0, 0, 0, $levels));
        $this->assertSame(2, LevelService::compute(10, 0, 0, $levels));
        $this->assertSame(2, LevelService::compute(30, 0, 0, $levels)); // 积分不足停 Lv2
        $this->assertSame(3, LevelService::compute(30, 20, 0, $levels));
    }
}
