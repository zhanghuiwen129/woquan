<?php
/**
 * 导航批量排序行为测试：一键顺序 / 随机排序必须保护付费与推广站点。
 *
 * 用 SQLite 内存库真实写入并回读 sort_order，验证 1..N 连续序号；
 * 置顶未过期 / 推广标记 / 付费内容站点在任何模式下都不参与重排。
 */

declare(strict_types=1);

namespace Hublog\Tests\Behavior;

use Hublog\Core\Database;
use Hublog\Plugin\daohangzhuti\Plugin;

final class NavReorderBehaviorTest extends BehaviorTestCase
{
    private const NOW = 1766400000; // 2026-12-22 左右，固定时间避免用例不稳定

    protected function setUp(): void
    {
        parent::setUp();
        $this->pdo()->exec(<<<'SQL'
CREATE TABLE `plugin_nav_sites` (
  `id` INTEGER PRIMARY KEY,
  `name` TEXT NOT NULL,
  `sort_order` INTEGER NOT NULL DEFAULT 0,
  `status` INTEGER NOT NULL DEFAULT 1,
  `is_pinned` INTEGER NOT NULL DEFAULT 0,
  `pin_until` TEXT NULL,
  `pin_bid` INTEGER NOT NULL DEFAULT 0,
  `is_sponsored` INTEGER NOT NULL DEFAULT 0,
  `is_paid_content` INTEGER NOT NULL DEFAULT 0
)
SQL);
        $rows = [
            // id, name, sort_order, is_pinned, pin_until, is_sponsored, is_paid_content
            [1, 'normal-a', 50, 0, null, 0, 0],
            [2, 'pinned-active', 10, 1, '2099-01-01 00:00:00', 0, 0],
            [3, 'normal-b', 40, 0, null, 0, 0],
            [4, 'sponsored', 20, 0, null, 1, 0],
            [5, 'normal-c', 30, 0, null, 0, 0],
            [6, 'pinned-expired', 15, 1, '2000-01-01 00:00:00', 0, 0],
            [7, 'paid-content', 25, 0, null, 0, 1],
            [8, 'normal-d', 60, 0, null, 0, 0],
        ];
        $stmt = $this->pdo()->prepare(
            'INSERT INTO plugin_nav_sites (id, name, sort_order, is_pinned, pin_until, is_sponsored, is_paid_content)
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        );
        foreach ($rows as $row) {
            $stmt->execute($row);
        }
        if (!class_exists(Plugin::class, false)) {
            require_once self::root() . '/plugins/daohangzhuti/Plugin.php';
        }
    }

    private function navRows(): array
    {
        return Database::fetchAll(
            'SELECT id, is_pinned, pin_until, is_sponsored, is_paid_content
             FROM plugin_nav_sites ORDER BY sort_order ASC, id ASC'
        );
    }

    public function testSequentialPlanKeepsCurrentOrderAndSkipsPaidAndPromoted(): void
    {
        $plan = Plugin::planReorder($this->navRows(), 'sequential', self::NOW);
        // 普通站点按当前 sort_order 排列：过期置顶(6) 已失效，应当参与重排
        $this->assertSame([6, 5, 3, 1, 8], $plan['ids']);
        // 生效置顶(2)、推广(4)、付费内容(7) 受保护，完全不参与
        $this->assertNotContains(2, $plan['ids']);
        $this->assertNotContains(4, $plan['ids']);
        $this->assertNotContains(7, $plan['ids']);
        $this->assertSame(3, $plan['skipped']);
    }

    public function testRandomPlanNeverTouchesPaidAndPromoted(): void
    {
        $protected = [2, 4, 7];
        $expectedSet = [1, 3, 5, 6, 8]; // 普通站点集合（含过期置顶 6），洗牌不丢不重
        $sequential = Plugin::planReorder($this->navRows(), 'sequential', self::NOW)['ids'];
        $changed = false;
        for ($i = 0; $i < 30; $i++) {
            $plan = Plugin::planReorder($this->navRows(), 'random', self::NOW);
            foreach ($protected as $id) {
                $this->assertNotContains($id, $plan['ids']);
            }
            $sorted = $plan['ids'];
            sort($sorted, SORT_NUMERIC);
            $this->assertSame($expectedSet, $sorted);
            if ($plan['ids'] !== $sequential) {
                $changed = true;
            }
        }
        $this->assertTrue($changed, '随机排序 30 次应至少产生一次不同顺序');
    }

    public function testWriteBackProducesContinuousOneBasedSortOrders(): void
    {
        $plan = Plugin::planReorder($this->navRows(), 'sequential', self::NOW);
        Database::beginTransaction();
        foreach ($plan['ids'] as $index => $id) {
            Database::update('plugin_nav_sites', ['sort_order' => $index + 1], 'id = ?', [$id]);
        }
        Database::commit();

        // 受保护站点仍在表里，且 sort_order 完全没被改写
        foreach ([2 => 10, 4 => 20, 7 => 25] as $id => $expectedOrder) {
            $this->assertSame(
                $expectedOrder,
                (int) Database::fetchColumn('SELECT sort_order FROM plugin_nav_sites WHERE id = ?', [$id])
            );
        }
        // 普通站点拿到 1..N 连续序号
        foreach ([6 => 1, 5 => 2, 3 => 3, 1 => 4, 8 => 5] as $id => $expectedOrder) {
            $this->assertSame(
                $expectedOrder,
                (int) Database::fetchColumn('SELECT sort_order FROM plugin_nav_sites WHERE id = ?', [$id])
            );
        }
    }

    public function testInvalidModeIsRejectedByEndpointContract(): void
    {
        // 接口层白名单由 reorderSites 校验；这里锁死纯函数对未知模式不做随机洗牌
        $rows = $this->navRows();
        $a = Plugin::planReorder($rows, 'unknown', self::NOW);
        $b = Plugin::planReorder($rows, 'sequential', self::NOW);
        $this->assertSame($b['ids'], $a['ids']);
    }
}
