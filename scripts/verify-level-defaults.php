<?php
/**
 * V114「默认六级成长等级」独立验证脚本（无需 PHPUnit / 真实 MySQL）
 *
 * 覆盖：
 *   1) 模板内容：Lv1~Lv6、Lv1 门槛全 0、门槛单调递增、与 V111 旧 seed 数值一致
 *   2) 幂等 seed：空库插 6 行，重复执行不新增；已自定义的同级不覆盖
 *   3) 老库补标记：同名同序号的等级打 is_default=1，改名的视为自定义
 *   4) 恢复默认：覆盖被改写的 Lv1~Lv6，保留行 id，Lv7+ 自定义不动
 *   5) 迁移 / 全装基线 / 契约 / 后台接口 / 路由授权 / 前端接线静态断言
 *
 * 用法：php scripts/verify-level-defaults.php
 */

declare(strict_types=1);

require_once __DIR__ . '/../api/core/AutoLoader.php';
\Hublog\Core\AutoLoader::register();

use Hublog\Core\Database;
use Hublog\Core\LevelDefaults;

$pass = 0;
$fail = 0;

function ok(string $name, bool $cond, string $detail = ''): void
{
    global $pass, $fail;
    if ($cond) {
        $pass++;
        echo "  [PASS] {$name}\n";
    } else {
        $fail++;
        echo "  [FAIL] {$name}" . ($detail !== '' ? " — {$detail}" : '') . "\n";
    }
}

function src(string $path): string
{
    return (string)file_get_contents(__DIR__ . '/../' . $path);
}

// ---------- SQLite 内存库注入 ----------
$pdo = new PDO('sqlite::memory:', null, null, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$pdo->exec(<<<'SQL'
CREATE TABLE `users` (
  `id` INTEGER PRIMARY KEY AUTOINCREMENT,
  `level` INTEGER DEFAULT 1
);
CREATE TABLE `user_levels` (
  `id` INTEGER PRIMARY KEY AUTOINCREMENT,
  `level` INTEGER NOT NULL,
  `name` TEXT NOT NULL,
  `exp_required` INTEGER DEFAULT 0,
  `points_required` INTEGER DEFAULT 0,
  `balance_required` REAL DEFAULT 0,
  `reward_badge_id` INTEGER DEFAULT 0,
  `perks_json` TEXT,
  `protect_days` INTEGER DEFAULT 30,
  `degrade_buffer_days` INTEGER DEFAULT 7,
  `no_degrade_below` INTEGER DEFAULT 1,
  `level_locked` INTEGER DEFAULT 0,
  `is_default` INTEGER DEFAULT 0,
  `public_balance` INTEGER DEFAULT 0,
  `status` INTEGER DEFAULT 1,
  `created_at` TEXT,
  `updated_at` TEXT
);
CREATE UNIQUE INDEX `uk_level` ON `user_levels` (`level`);
SQL);
$ref = new ReflectionProperty(Database::class, 'instance');
$ref->setAccessible(true);
$ref->setValue(null, $pdo);

// ---------- 1) 模板内容 ----------
echo "\n[1] 源码默认六级模板内容\n";
$rows = LevelDefaults::rows();
ok('默认恰好六级', count($rows) === 6 && LevelDefaults::MAX_LEVEL === 6, json_encode(array_column($rows, 'level')));
ok('等级名依次为 见习/进阶/骨干/精英/领袖/元老',
    array_column($rows, 'name') === ['见习', '进阶', '骨干', '精英', '领袖', '元老']);
$lv1 = $rows[0];
ok('Lv1 的经验/积分/余额门槛全为 0（新用户必有起步等级）',
    (int)$lv1['exp_required'] === 0 && (int)$lv1['points_required'] === 0 && (float)$lv1['balance_required'] === 0.0);
$exps = array_column($rows, 'exp_required');
$sorted = $exps;
sort($sorted);
ok('经验门槛逐级严格递增', $sorted === $exps && count(array_unique($exps)) === 6, json_encode($exps));
ok('余额门槛不递减', (float)$rows[1]['balance_required'] <= (float)$rows[2]['balance_required']
    && (float)$rows[2]['balance_required'] <= (float)$rows[3]['balance_required']);
ok('每级都有合法权益 JSON 且含降级徽章策略',
    count(array_filter($rows, fn($r) => is_array(json_decode($r['perks_json'], true))
        && array_key_exists('demote_badge_policy', json_decode($r['perks_json'], true)))) === 6);
ok('默认不引用虚构徽章 ID', count(array_filter($rows, fn($r) => (int)$r['reward_badge_id'] === 0)) === 6);

// V111 旧 seed 的门槛数值（老站升级不应因为模板化而被改门槛）
$legacy = [
    1 => [0, 0, 0], 2 => [100, 0, 0], 3 => [300, 500, 0],
    4 => [600, 1000, 100], 5 => [1200, 2500, 300], 6 => [2500, 5000, 800],
];
$same = true;
foreach ($rows as $r) {
    $t = $legacy[$r['level']];
    if ((int)$r['exp_required'] !== $t[0] || (int)$r['points_required'] !== $t[1] || (float)$r['balance_required'] !== (float)$t[2]) {
        $same = false;
    }
}
ok('六级门槛与 V111 旧 seed 完全一致（老站无感升级）', $same);
ok('模板说明标注六级与 Lv7+ 自定义不动',
    str_contains(LevelDefaults::guide()['note'], '六级') && str_contains(LevelDefaults::guide()['note'], 'Lv7+'));

// ---------- 2) 幂等 seed ----------
echo "\n[2] 幂等 seed（新装 / 老库补缺）\n";
$n1 = LevelDefaults::seedIfMissing();
ok('空库一次补齐六级', $n1 === 6 && (int)Database::fetchColumn("SELECT COUNT(*) FROM user_levels") === 6, "inserted={$n1}");
$n2 = LevelDefaults::seedIfMissing();
ok('重复执行不新增、不覆盖', $n2 === 0 && (int)Database::fetchColumn("SELECT COUNT(*) FROM user_levels") === 6);
ok('新插入的六级均带默认标记',
    (int)Database::fetchColumn("SELECT COUNT(*) FROM user_levels WHERE is_default = 1") === 6);
$pdo->exec("UPDATE user_levels SET exp_required = 999, is_default = 0 WHERE level = 3");
$n3 = LevelDefaults::seedIfMissing();
ok('站点已改写的等级不被 seed 覆盖',
    $n3 === 0 && (int)Database::fetchColumn("SELECT exp_required FROM user_levels WHERE level = 3") === 999);
$pdo->exec("DELETE FROM user_levels WHERE level = 5");
ok('缺失等级会被补回', LevelDefaults::seedIfMissing() === 1
    && (int)Database::fetchColumn("SELECT COUNT(*) FROM user_levels WHERE level = 5") === 1);

// ---------- 3) 老库补标记 ----------
echo "\n[3] 老库默认标记（V111 旧种子无 is_default）\n";
$pdo->exec("UPDATE user_levels SET is_default = 0");
$pdo->exec("UPDATE user_levels SET name = '社区元老' WHERE level = 6");
$marked = LevelDefaults::markSeededDefaults();
ok('同名同序号的五级被补默认标记', $marked === 5, "marked={$marked}");
ok('改过名的 Lv6 不冒充默认',
    (int)Database::fetchColumn("SELECT is_default FROM user_levels WHERE level = 6") === 0);
ok('补标记不重复', LevelDefaults::markSeededDefaults() === 0);

// ---------- 4) 恢复默认 ----------
echo "\n[4] 一键恢复默认六级\n";
$pdo->exec("INSERT INTO user_levels (level,name,exp_required,no_degrade_below,is_default,status) VALUES (7,'王者',5000,3,0,1)");
$id3 = (int)Database::fetchColumn("SELECT id FROM user_levels WHERE level = 3");
$id5 = (int)Database::fetchColumn("SELECT id FROM user_levels WHERE level = 5");
$written = LevelDefaults::restore();
ok('恢复写入六级', $written === 6, "written={$written}");
ok('被改写的 Lv3 恢复为模板值 300',
    (int)Database::fetchColumn("SELECT exp_required FROM user_levels WHERE level = 3") === 300);
ok('恢复保留原行 id（不破坏外键/关联）',
    (int)Database::fetchColumn("SELECT id FROM user_levels WHERE level = 3") === $id3
    && (int)Database::fetchColumn("SELECT id FROM user_levels WHERE level = 5") === $id5);
ok('六级全部重新打上默认标记',
    (int)Database::fetchColumn("SELECT COUNT(*) FROM user_levels WHERE level <= 6 AND is_default = 1") === 6);
ok('Lv7+ 自定义等级保持原样',
    (int)Database::fetchColumn("SELECT COUNT(*) FROM user_levels WHERE level = 7 AND name = '王者'") === 1);
ok('恢复幂等', LevelDefaults::restore() === 6
    && (int)Database::fetchColumn("SELECT COUNT(*) FROM user_levels") === 7);

// ---------- 5) 迁移 / 契约 / 后台接线 ----------
echo "\n[5] 迁移、全装基线、契约与接线\n";
$migration = src('api/core/Migration.php');
$fresh = src('api/core/FreshInstallSchema.php');
$contract = src('api/core/MigrationContract.php');
$c6 = src('api/core/MigrationBatchC6.php');
$c9 = src('api/core/MigrationBatchC9.php');
$controller = src('api/controllers/AdminLevelController.php');
$routes = src('api/routes.php');
$license = src('api/tests/LicenseRouteCoverageTest.php');
$page = src('admin/pages/levels.html');
$js = src('admin/js/levels.js');
$nav = src('admin/js/nav-ui.js');
$main = src('admin/js/main.js');
$index = src('admin/index.html');

ok('迁移已包含 V114 且引入 C9',
    (int)preg_match('/\$currentVersion\s*=\s*(\d+)/', $migration, $m) >= 1 && (int)$m[1] >= 114
    && str_contains($migration, 'MigrationBatchC9'));
ok('V114 迁移幂等加列并调用模板 seed/标记',
    str_contains($c9, 'ADD COLUMN `is_default`') && str_contains($c9, 'LevelDefaults::seedIfMissing()')
    && str_contains($c9, 'LevelDefaults::markSeededDefaults()'));
ok('C6 初始 seed 改用统一模板', str_contains($c6, 'LevelDefaults::seedIfMissing()'));
ok('C6 DDL 含 is_default 列', str_contains($c6, '`is_default` tinyint(1)'));
ok('全装基线版本不低于 114',
    (int)preg_match('/SCHEMA_VERSION\s*=\s*(\d+)/', $fresh, $fm) >= 1 && (int)$fm[1] >= 114);
ok('全装基线 user_levels 含 is_default 列', str_contains($fresh, '`is_default` tinyint(1)'));
ok('迁移契约精确登记 user_levels.is_default', str_contains($contract, "['user_levels', 'is_default']"));
ok('契约扫描器纳入 C9', str_contains(src('scripts/MigrationContractScanner.php'), 'MigrationBatchC9.php'));

ok('后台接口提供模板查看与恢复',
    str_contains($controller, 'function levelsDefaults(') && str_contains($controller, 'function levelsDefaultsRestore(')
    && str_contains($controller, 'LevelDefaults::restore()'));
ok('恢复接口写审计并自动重算', str_contains($controller, "'level.defaults.restore'") && str_contains($controller, 'afterConfigChange('));
ok('人工编辑默认等级后自动摘掉默认标记', str_contains($controller, "'is_default' => 0"));
foreach (['/levels-defaults', '/levels-defaults-restore'] as $path) {
    ok('后台路由已注册 ' . $path, str_contains($routes, "'{$path}'"));
}
ok('新路由登记 core 免费门禁', str_contains($license, "'/api/admin/levels-defaults' => 'core'"));

ok('等级页提供默认模板与恢复按钮',
    str_contains($page, 'lv-defaults-view') && str_contains($page, 'lv-defaults-restore')
    && str_contains($page, '<th>来源</th>'));
ok('等级列表展示系统默认标记', str_contains($js, 'r.is_default == 1') && str_contains($js, '系统默认'));
ok('前端绑定两个动作', str_contains($js, "'lv-defaults-view':") && str_contains($js, "'lv-defaults-restore':"));
ok('前端调用后端接口', str_contains($js, "/admin/levels-defaults'") && str_contains($js, "/admin/levels-defaults-restore'"));
ok('后台资源版本戳三处一致',
    preg_match("/PAGE_VER\s*=\s*'([^']+)'/", $nav, $vm) >= 1
    && str_contains($main, 'nav-ui.js?v=' . $vm[1]) && str_contains($index, 'main.js?v=' . $vm[1]));

echo "\n===== 结果：{$pass} 通过 / {$fail} 失败 =====\n";
exit($fail > 0 ? 1 : 0);
