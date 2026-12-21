<?php
/**
 * 生成「全新安装集中种子」api/core/FreshInstallSeed.php
 *
 * 数据源：一个纯净的、走 runFreshInstall() 全新安装出来的数据库（无任何用户数据）。
 * 默认读 config.php；也可用命令行覆盖连接参数指向参考库：
 *
 *   php scripts/build_fresh_seed.php --db=woquan_seedref   # 指向纯净参考库
 *   php scripts/build_fresh_seed.php --db=xxx --user=xxx --pass=xxx --host=127.0.0.1 --port=3306
 *
 * ⚠ 不要在正在使用的终态库上直接跑（它有用户操作污染数据）：先建空库、
 *   用 runFreshInstall() 装出纯净参考库，再用 --db= 指向它导出。
 *
 * 为什么不能直接从「正在用的终态库」导出：
 *   终态库有用户操作产生的污染数据（后台改过的 settings、安装的主题/插件、
 *   用户问答等），那些不是全新安装该有的默认值。参考库才是纯净种子源。
 *
 * 生成规则：
 *   1. 静态种子（settings/badges/exp_rules/user_levels/wheel_prizes）原样导出值；
 *   2. 时间戳字段（created_at/updated_at）导出为占位符 __NOW__，apply() 时替换；
 *   3. 系统用户（ai_assistant/system_notice）只导出业务字段，密码哈希在 apply() 时生成；
 *   4. 动态数据（plugin_states 状态行、schema_versions 版本号）不导出，由代码按规则生成；
 *   5. 不导出任何用户产生的数据。
 *
 * 维护约定：迁移种子有变更时，在参考库重跑 runFreshInstall() 后执行本脚本重新生成。
 */
declare(strict_types=1);

$root = dirname(__DIR__);
$opt = getopt('', ['db::', 'user::', 'pass::', 'host::', 'port::', 'out::']);

require $root . '/config.php';
$dbName = isset($opt['db']) ? (string)$opt['db'] : DB_NAME;
$dbUser = isset($opt['user']) ? (string)$opt['user'] : DB_USER;
$dbPass = isset($opt['pass']) ? (string)$opt['pass'] : DB_PASS;
$dbHost = isset($opt['host']) ? (string)$opt['host'] : DB_HOST;
$dbPort = isset($opt['port']) ? (string)$opt['port'] : DB_PORT;
$outFile = isset($opt['out']) ? (string)$opt['out'] : $root . '/api/core/FreshInstallSeed.php';

try {
    $pdo = new PDO(
        sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $dbHost, $dbPort, $dbName),
        $dbUser, $dbPass,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );
} catch (Throwable $e) {
    fwrite(STDERR, '数据库连接失败: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}

/** 时间戳字段名 → 导出为 __NOW__ 占位符 */
function exportRow(array $row): array
{
    $out = [];
    foreach ($row as $k => $v) {
        if (in_array($k, ['created_at', 'updated_at'], true) && $v !== null) {
            $out[$k] = '__NOW__';
        } elseif ($k === 'password') {
            $out[$k] = '__RANDOM_BCRYPT__'; // 密码哈希动态生成
        } else {
            $out[$k] = $v;
        }
    }
    return $out;
}

$seedTables = ['settings', 'badges', 'exp_rules', 'user_levels', 'wheel_prizes', 'users'];
$data = [];
foreach ($seedTables as $t) {
    $rows = $pdo->query("SELECT * FROM `$t` ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
    $data[$t] = array_map('exportRow', $rows);
}

// 版本从参考库 schema_versions 实读
$schemaVersion = (int)$pdo->query('SELECT MAX(version) FROM schema_versions')->fetchColumn();
if ($schemaVersion <= 0) {
    fwrite(STDERR, "参考库无 schema_versions 记录\n");
    exit(1);
}

// 只保留系统用户（ai_assistant / system_notice），排除管理员等
$data['users'] = array_values(array_filter($data['users'], static function (array $u): bool {
    return in_array($u['username'] ?? '', ['ai_assistant', 'system_notice'], true);
}));

// 授权中心默认站点地址：参考库里该项通常为空，全新安装必须带上内置默认值，
// 否则合同归档(syncOne)/吊销清单同步在管理员从未配置远程地址时会永久失败。
// 域名与 License::DEFAULT_REMOTE_URL 保持一致；改域名时两处同步改。
foreach ($data['settings'] as &$sRow) {
    if (($sRow['key'] ?? '') === 'license_remote_url') {
        $sRow['value'] = 'https://woquan.com.cn';
    }
}
unset($sRow);

$php = [];
$php[] = '<?php';
$php[] = '/**';
$php[] = ' * 全新安装集中种子 —— 由 scripts/build_fresh_seed.php 从纯净参考库生成，勿手工编辑。';
$php[] = ' *';
$php[] = ' * 用途：install.php 全新安装时一次性写入全部默认数据，不再循环跑 migrate36~118 拿种子。';
$php[] = ' * 历史迁移文件保留，仅供老库升级使用（老库仍按版本号逐个补表补列补种子）。';
$php[] = ' *';
$php[] = ' * 动态字段在 apply() 时生成：时间戳用 NOW()，系统用户密码用随机 bcrypt，';
$php[] = ' * plugin_states 状态行、schema_versions 版本号按规则写入。';
$php[] = ' */';
$php[] = 'declare(strict_types=1);';
$php[] = '';
$php[] = 'namespace Hublog\Core;';
$php[] = '';
$php[] = 'final class FreshInstallSeed';
$php[] = '{';
$php[] = '    public const SCHEMA_VERSION = ' . $schemaVersion . ';';
$php[] = '';
$php[] = '    /** @var array<string,list<array<string,mixed>>> */';
$php[] = '    private const SEEDS = ' . exportArray($data) . ';';
$php[] = '';
$php[] = <<<'PHPBODY'
    /**
     * 写入全部种子。所有写入幂等：表非空时跳过，避免重装/重放污染。
     * 调用方需保证处于终态 DDL 已建好的库（runFreshInstall 的 ① 步之后）。
     */
    public static function apply(): void
    {
        $pdo = Database::getInstance();
        $now = date('Y-m-d H:i:s');

        foreach (self::SEEDS as $table => $rows) {
            if ($rows === []) {
                continue;
            }
            // 已有数据则跳过（幂等）；settings 特殊：按 key 逐条补，保证后续新增的默认值能补进老库
            if ($table === 'settings') {
                self::applySettings($pdo, $rows, $now);
                continue;
            }
            if ((int)$pdo->query("SELECT COUNT(*) FROM `{$table}`")->fetchColumn() > 0) {
                continue;
            }
            self::insertRows($pdo, $table, $rows, $now);
        }

        // 插件状态种子：5 个默认启用的内置插件，installed_at 用当前时间
        self::applyPluginStates($pdo, $now);

        // schema_versions 版本号由 Migration::saveVersion() 统一写入，这里不重复
    }

    /** settings 按 key 逐条补（幂等），不覆盖用户改过的值 */
    private static function applySettings(\PDO $pdo, array $rows, string $now): void
    {
        $stmt = $pdo->prepare('SELECT id FROM settings WHERE `key` = ? LIMIT 1');
        $ins = $pdo->prepare('INSERT INTO settings (`key`, `value`, `created_at`, `updated_at`) VALUES (?, ?, ?, ?)');
        foreach ($rows as $row) {
            $stmt->execute([$row['key']]);
            if ($stmt->fetchColumn() === false) {
                $ins->execute([$row['key'], $row['value'], $now, $now]);
            }
        }
    }

    /** 通用批量插入；__NOW__ 占位符替换为传入时间 */
    private static function insertRows(\PDO $pdo, string $table, array $rows, string $now): void
    {
        foreach ($rows as $row) {
            $cols = array_keys($row);
            $quotedCols = '`' . implode('`, `', $cols) . '`';
            $marks = implode(',', array_fill(0, count($cols), '?'));
            $stmt = $pdo->prepare("INSERT INTO `{$table}` ({$quotedCols}) VALUES ({$marks})");
            $vals = [];
            foreach ($row as $v) {
                if ($v === '__NOW__') {
                    $vals[] = $now;
                } elseif ($v === '__RANDOM_BCRYPT__') {
                    // 机器人账号无人登录，最低 cost 保留合法 bcrypt 格式即可
                    $vals[] = password_hash(bin2hex(random_bytes(16)), PASSWORD_BCRYPT, ['cost' => 4]);
                } else {
                    $vals[] = $v;
                }
            }
            $stmt->execute($vals);
        }
    }

    /** 内置插件状态：默认启用，幂等 */
    private static function applyPluginStates(\PDO $pdo, string $now): void
    {
        $plugins = ['AiComment', 'ContentAudit', 'SmartRecommend', 'SmartSearch', 'SmartSummary'];
        $stmt = $pdo->prepare('SELECT plugin_name FROM plugin_states WHERE plugin_name = ? LIMIT 1');
        $ins = $pdo->prepare(
            'INSERT INTO plugin_states (`plugin_name`, `enabled`, `install_status`, `installed_version`, `last_error`, `installed_at`, `updated_at`) '
            . 'VALUES (?, 1, "installed", "1.0.0", "", ?, ?)'
        );
        foreach ($plugins as $name) {
            $stmt->execute([$name]);
            if ($stmt->fetchColumn() === false) {
                $ins->execute([$name, $now, $now]);
            }
        }
    }
PHPBODY;
$php[] = '}';

file_put_contents($outFile, implode("\n", $php) . "\n", LOCK_EX);
echo '已生成 ' . $outFile . "\n";
echo 'settings ' . count($data['settings']) . ' 条 / badges ' . count($data['badges'])
    . ' 枚 / exp_rules ' . count($data['exp_rules']) . ' 条 / user_levels ' . count($data['user_levels'])
    . ' 级 / wheel_prizes ' . count($data['wheel_prizes']) . ' 项 / 系统用户 ' . count($data['users']) . " 个\n";

/** 把数组导出为 PHP var_export 风格（短数组语法） */
function exportArray(array $data): string
{
    $lines = ['['];
    foreach ($data as $table => $rows) {
        $lines[] = "        '{$table}' => [";
        foreach ($rows as $row) {
            $parts = [];
            foreach ($row as $k => $v) {
                $parts[] = var_export((string)$k, true) . ' => ' . var_export($v, true);
            }
            $lines[] = '            [' . implode(', ', $parts) . '],';
        }
        $lines[] = '        ],';
    }
    $lines[] = '    ]';
    return implode("\n", $lines);
}
