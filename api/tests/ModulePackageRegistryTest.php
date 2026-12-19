<?php
/**
 * 模块注册表 · 包化元数据一致性护栏
 *
 * ModuleCatalog 既是运行期开关真源，也是后续「按模块选装 / 拆包」的装配清单真源。
 * 本测试把最容易漂移的四条边锁死：
 *   1. 专属表必须真实存在于 FreshInstallSchema，且一张表只归属一个模块；
 *   2. license_module 必须与 License::KNOWN_MODULES 精确闭合，无孤儿/无重复登记；
 *   3. depends 指向已注册模块且无环，预设不违反依赖；
 *   4. routePrefixes() 无重复声明，catalog()/packagePlan() 与 MODULES 同步。
 *
 * 运行：php -d disable_functions="" vendor/bin/phpunit --bootstrap api/tests/bootstrap.php api/tests/ModulePackageRegistryTest.php
 */

declare(strict_types=1);

namespace Hublog\Tests;

require_once dirname(__DIR__, 2) . '/bootstrap.php';
require_once dirname(__DIR__) . '/core/FreshInstallSchema.php';
require_once dirname(__DIR__) . '/core/ModuleCatalog.php';

use Hublog\Core\FreshInstallSchema;
use Hublog\Core\License;
use Hublog\Core\ModuleCatalog as M;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

final class ModulePackageRegistryTest extends TestCase
{
    /** @return array<string,int> */
    private function knownLicenseModules(): array
    {
        $const = (new ReflectionClass(License::class))->getReflectionConstant('KNOWN_MODULES');
        $this->assertNotFalse($const, 'License::KNOWN_MODULES 不存在');
        return $const->getValue();
    }

    /** @return array<string,true> */
    private function freshTables(): array
    {
        $tables = [];
        foreach (FreshInstallSchema::STATEMENTS as $sql) {
            if (preg_match('/CREATE TABLE (?:IF NOT EXISTS )?`?([a-zA-Z0-9_]+)`?/i', $sql, $m)) {
                $tables[$m[1]] = true;
            }
        }
        $this->assertNotEmpty($tables, 'FreshInstallSchema 未解析出建表语句');
        return $tables;
    }

    public function testPackageMetadataShapeAndUniqueTableOwnership(): void
    {
        $allTables = [];
        foreach (M::MODULES as $key => $def) {
            $this->assertArrayHasKey('license_module', $def, "模块 {$key} 缺少 license_module 声明");
            $this->assertArrayHasKey('tables', $def, "模块 {$key} 缺少 tables 声明");
            $this->assertTrue(
                $def['license_module'] === null || is_string($def['license_module']),
                "模块 {$key} 的 license_module 必须是 ?string"
            );
            $this->assertIsArray($def['tables'], "模块 {$key} 的 tables 必须是数组");
            foreach ($def['tables'] as $table) {
                $this->assertIsString($table);
                $this->assertNotSame('', $table);
                $this->assertArrayNotHasKey(
                    $table,
                    $allTables,
                    '表 ' . $table . ' 同时归属 ' . ($allTables[$table] ?? '?') . ' 与 ' . $key . '，拆包会产生歧义'
                );
                $allTables[$table] = $key;
            }
        }
        $this->assertSame($allTables, M::tableOwners(), 'tableOwners() 与 MODULES 声明不一致');
        $this->assertGreaterThan(40, count($allTables), '专属表映射数量异常偏少');
    }

    public function testAllDeclaredTablesExistInFreshSchema(): void
    {
        $fresh = $this->freshTables();
        $unknown = [];
        foreach (M::MODULES as $key => $def) {
            foreach ($def['tables'] as $table) {
                if (!isset($fresh[$table])) {
                    $unknown[] = "{$key} => {$table}";
                }
            }
        }
        $this->assertSame([], $unknown, "以下专属表不在 FreshInstallSchema 中：\n" . implode("\n", $unknown));
    }

    public function testLicenseMappingIsClosedWithKnownModules(): void
    {
        $known = $this->knownLicenseModules();
        $mapped = [];

        foreach (M::MODULES as $key => $def) {
            $lm = $def['license_module'];
            if ($lm === null) {
                continue;
            }
            $this->assertArrayHasKey($lm, $known, "模块 {$key} 指向未知授权模块 {$lm}");
            $mapped[$lm] = true;
        }

        $only = M::LICENSE_ONLY_MODULES;
        $this->assertSame(count($only), count(array_unique($only)), 'LICENSE_ONLY_MODULES 存在重复项');
        foreach ($only as $lm) {
            $this->assertArrayHasKey($lm, $known, "LICENSE_ONLY_MODULES 含未知授权模块 {$lm}");
            $this->assertArrayNotHasKey($lm, $mapped, "授权模块 {$lm} 同时出现在可关模块与 LICENSE_ONLY_MODULES");
        }

        $this->assertSame(
            [],
            array_diff(array_keys($known), array_keys($mapped), $only),
            '存在既未被站点模式模块映射、也未登记为 LICENSE_ONLY_MODULES 的授权模块'
        );
    }

    public function testDependenciesAreClosedAndAcyclic(): void
    {
        foreach (M::MODULES as $key => $def) {
            foreach ($def['depends'] as $dep) {
                $this->assertArrayHasKey($dep, M::MODULES, "模块 {$key} 依赖未注册模块 {$dep}");
                $this->assertNotSame($key, $dep, "模块 {$key} 不能依赖自身");
            }
        }

        // DFS 检测环
        $state = [];
        $visit = function (string $node) use (&$visit, &$state): void {
            if (($state[$node] ?? 0) === 1) {
                throw new \RuntimeException("模块依赖存在环，经过 {$node}");
            }
            if (($state[$node] ?? 0) === 2) {
                return;
            }
            $state[$node] = 1;
            foreach (M::MODULES[$node]['depends'] as $dep) {
                $visit($dep);
            }
            $state[$node] = 2;
        };
        foreach (array_keys(M::MODULES) as $key) {
            $visit($key);
        }
        $this->assertTrue(true, '依赖图无环');

        foreach (array_keys(M::PRESETS) as $mode) {
            $this->assertNull(M::validate(M::presetFlags($mode)), "预设 {$mode} 违反依赖");
        }
    }

    public function testRoutePrefixesAreUnique(): void
    {
        $seen = [];
        foreach (M::MODULES as $key => $def) {
            foreach ($def['routes'] as $prefix) {
                $this->assertArrayNotHasKey(
                    $prefix,
                    $seen,
                    '路由前缀 ' . $prefix . ' 同时归属 ' . ($seen[$prefix] ?? '?') . ' 与 ' . $key
                );
                $seen[$prefix] = $key;
            }
        }
        $prefixes = M::routePrefixes();
        $this->assertCount(count($seen), $prefixes);
        foreach ($seen as $prefix => $key) {
            $this->assertSame($key, $prefixes[$prefix], "routePrefixes() 中 {$prefix} 的归属漂移");
        }
        $lengths = array_map('strlen', array_keys($prefixes));
        $sorted = $lengths;
        rsort($sorted);
        $this->assertSame($sorted, $lengths, 'routePrefixes() 必须按长度降序（长前缀优先）');
    }

    public function testCatalogAndPackagePlanStayInSync(): void
    {
        $catalog = M::catalog();
        $plan = M::packagePlan();
        $this->assertCount(count(M::MODULES), $catalog['modules']);
        $this->assertSame(array_keys(M::MODULES), array_keys($plan));
        $this->assertSame(M::LICENSE_ONLY_MODULES, $catalog['license_only_modules']);

        foreach ($catalog['modules'] as $row) {
            $key = $row['key'];
            $def = M::MODULES[$key];
            $this->assertSame($def['license_module'], $row['license_module'], "catalog 中 {$key} 的 license_module 漂移");
            $this->assertSame($def['tables'], $row['tables'], "catalog 中 {$key} 的 tables 漂移");
            $this->assertSame($def['depends'], $plan[$key]['depends']);
            $this->assertSame($def['routes'], $plan[$key]['routes']);
            $this->assertSame($def['pages'], $plan[$key]['pages']);
            $this->assertSame($def['tables'], $plan[$key]['tables']);
            $this->assertSame($def['license_module'], $plan[$key]['license_module']);
        }
    }
}
