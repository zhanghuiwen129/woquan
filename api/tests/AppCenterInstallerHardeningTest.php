<?php
/**
 * 应用中心安装器 5 项加固行为测试。
 *
 * 全部写操作在系统临时目录 + setTestRoot()/setTestCacheDir() 内完成，
 * 绝不触碰真实 D:/woquan/plugins、templates、cache。
 *
 * 覆盖：20MB+1 下载拒绝与 .part 清理、5001 条目拒绝、manifest 不一致不触碰 target、
 *       非入口 PHP lint 失败回滚、routes_register 允许/未知钩子拒绝、
 *       安装中途失败回滚、Zip Slip 回归。
 */

declare(strict_types=1);

namespace Hublog\Tests;

use Hublog\Core\AppCenterClient;
use Hublog\Core\AppCenterClientException;
use Hublog\Core\AppCenterInstaller;
use Hublog\Core\AppCenterStore;
use Hublog\Core\PackageSignature;
use Hublog\Tests\Fixtures\PackageSignTestKeys;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/fixtures/PackageSignTestKeys.php';

final class AppCenterInstallerHardeningTest extends TestCase
{
    private string $tmp = '';

    protected function setUp(): void
    {
        parent::setUp();
        class_exists(AppCenterClient::class, true);
        $this->tmp = sys_get_temp_dir() . '/ac_harden_' . bin2hex(random_bytes(6));
        foreach (['cache', 'plugins', 'templates', 'docroot'] as $dir) {
            mkdir($this->tmp . '/' . $dir, 0775, true);
        }
        AppCenterInstaller::setTestRoot($this->tmp);
        AppCenterStore::setTestCacheDir($this->tmp . '/cache/');
    }

    protected function tearDown(): void
    {
        AppCenterInstaller::setTestRoot(null);
        AppCenterStore::setTestCacheDir(null);
        self::removeTree($this->tmp);
        parent::tearDown();
    }

    public function testOversizedDownloadAbortsAndCleansPartFile(): void
    {
        if (!function_exists('proc_open') || !function_exists('curl_init')) {
            self::markTestSkipped('需要 proc_open 与 curl 扩展');
        }
        $bigFile = $this->tmp . '/docroot/big.zip';
        $handle = fopen($bigFile, 'wb');
        $this->assertNotFalse($handle);
        $chunk = str_repeat('x', 1048576);
        for ($i = 0; $i < 21; $i++) {
            fwrite($handle, $chunk);
        }
        fwrite($handle, str_repeat('x', 1)); // 20MB + 1
        fclose($handle);

        $router = $this->tmp . '/docroot/router.php';
        file_put_contents($router, '<?php '
            . 'header("Content-Type: application/zip"); '
            . 'header("Content-Length: " . filesize(' . var_export($bigFile, true) . ')); '
            . 'readfile(' . var_export($bigFile, true) . ');');
        $port = 31000 + random_int(0, 20000);
        $command = escapeshellarg(PHP_BINARY) . ' -S 127.0.0.1:' . $port
            . ' -t ' . escapeshellarg($this->tmp . '/docroot') . ' ' . escapeshellarg($router);
        $pipes = [];
        $process = proc_open($command, [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ], $pipes);
        if (!is_resource($process)) {
            self::markTestSkipped('无法启动本地测试 HTTP 服务');
        }
        $ready = false;
        for ($i = 0; $i < 100; $i++) {
            $socket = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.1);
            if (is_resource($socket)) {
                fclose($socket);
                $ready = true;
                break;
            }
            usleep(20000);
        }

        try {
            if (!$ready) {
                stream_set_blocking($pipes[1], false);
                stream_set_blocking($pipes[2], false);
                $stdout = (string)stream_get_contents($pipes[1]);
                $stderr = (string)stream_get_contents($pipes[2]);
                self::markTestSkipped('本地测试 HTTP 服务未就绪：' . $stdout . $stderr);
            }
            $client = new AppCenterClient('http://127.0.0.1:' . $port . '/api.php', 'sk_test', 'ss_test');
            $code = null;
            try {
                $client->downloadToTemp(42);
                $this->fail('超过 20MB 的下载应被拒绝');
            } catch (AppCenterClientException $e) {
                $code = $e->getCode();
            }
            $this->assertSame(426, $code);
            $parts = glob($this->tmp . '/cache/app-center-tmp/*.part') ?: [];
            $this->assertSame([], $parts, '超限后不得残留 .part 文件');
        } finally {
            foreach ($pipes as $pipe) {
                if (is_resource($pipe)) {
                    fclose($pipe);
                }
            }
            proc_terminate($process);
            proc_close($process);
        }
    }

    public function testTooManyEntriesRejectedBeforeTargetTouched(): void
    {
        $target = $this->tmp . '/plugins/ContentAudit';
        mkdir($target, 0775, true);
        file_put_contents($target . '/sentinel.txt', 'keep-me');

        $entries = ['content-audit/plugin.json' => json_encode($this->manifest())];
        for ($i = 0; $i <= 5000; $i++) {
            $entries['content-audit/f' . $i . '.txt'] = 'x';
        }
        $zip = $this->makeZip($entries);
        $this->assertExceptionCode(426, function () use ($zip): void {
            AppCenterInstaller::install($this->app(), $zip, $this->headers($zip));
        });
        $this->assertSame('keep-me', (string)@file_get_contents($target . '/sentinel.txt'));
        $this->assertSame([], glob($this->tmp . '/plugins/.ac-stage_*') ?: []);
    }

    public function testManifestMismatchDoesNotTouchTarget(): void
    {
        $target = $this->tmp . '/plugins/ContentAudit';
        mkdir($target, 0775, true);
        file_put_contents($target . '/sentinel.txt', 'keep-me');

        $manifest = $this->manifest(['name' => 'other-app']);
        $zip = $this->makeZip([
            'content-audit/plugin.json' => json_encode($manifest),
            'content-audit/Plugin.php' => $this->pluginPhp(),
        ]);
        $this->assertExceptionCode(427, function () use ($zip): void {
            AppCenterInstaller::install($this->app(), $zip, $this->headers($zip));
        });
        $this->assertSame('keep-me', (string)@file_get_contents($target . '/sentinel.txt'));
        $this->assertSame([], glob($this->tmp . '/plugins/.ac-stage_*') ?: []);
    }

    public function testBadNonEntryPhpFailsFullLintAndRollsBack(): void
    {
        $target = $this->tmp . '/plugins/ContentAudit';
        mkdir($target, 0775, true);
        file_put_contents($target . '/sentinel.txt', 'keep-me');

        $zip = $this->makeZip([
            'content-audit/plugin.json' => json_encode($this->manifest()),
            'content-audit/Plugin.php' => $this->pluginPhp(),
            'content-audit/bad.php' => "<?php\nfunction broken( {\n",
        ]);
        $this->assertExceptionCode(428, function () use ($zip): void {
            AppCenterInstaller::install($this->app(), $zip, $this->headers($zip));
        });
        $this->assertSame('keep-me', (string)@file_get_contents($target . '/sentinel.txt'));
        $this->assertSame([], glob($this->tmp . '/plugins/.ac-stage_*') ?: []);
    }

    public function testRoutesRegisterAllowedAndUnknownHookRejected(): void
    {
        $allowed = $this->makeZip([
            'content-audit/plugin.json' => json_encode($this->manifest(['hooks' => ['routes_register']])),
            'content-audit/Plugin.php' => $this->pluginPhp(),
        ]);
        $result = AppCenterInstaller::install($this->app(), $allowed, $this->headers($allowed));
        $this->assertSame('ContentAudit', $result['slug']);
        $this->assertFileExists($this->tmp . '/plugins/ContentAudit/Plugin.php');

        $marker = $this->tmp . '/plugins/ContentAudit/marker.txt';
        file_put_contents($marker, 'still-here');

        $blocked = $this->makeZip([
            'content-audit/plugin.json' => json_encode($this->manifest(['hooks' => ['evil_hook']])),
            'content-audit/Plugin.php' => $this->pluginPhp(),
        ]);
        $this->assertExceptionCode(428, function () use ($blocked): void {
            AppCenterInstaller::install($this->app(), $blocked, $this->headers($blocked));
        });
        $this->assertSame('still-here', (string)@file_get_contents($marker));
        $this->assertSame([], glob($this->tmp . '/plugins/.ac-stage_*') ?: []);
    }

    public function testFailureAfterSwitchRollsBackOldPackage(): void
    {
        $target = $this->tmp . '/plugins/ContentAudit';
        mkdir($target, 0775, true);
        file_put_contents($target . '/sentinel.txt', 'keep-me');

        $zip = $this->makeZip([
            'content-audit/plugin.json' => json_encode($this->manifest()),
            'content-audit/Plugin.php' => $this->pluginPhp(),
        ]);
        $blockedCache = $this->tmp . '/cache-is-a-file';
        file_put_contents($blockedCache, 'not a directory');
        AppCenterStore::setTestCacheDir($blockedCache);

        $this->assertExceptionCode(429, function () use ($zip): void {
            AppCenterInstaller::install($this->app(), $zip, $this->headers($zip));
        });
        $this->assertSame('keep-me', (string)@file_get_contents($target . '/sentinel.txt'));
        $this->assertSame([], glob($this->tmp . '/plugins/.ac-old-*') ?: []);
        $this->assertSame([], glob($this->tmp . '/plugins/.ac-stage_*') ?: []);
    }

    public function testZipSlipRegressionStillRejected(): void
    {
        $zip = $this->makeZip([
            'content-audit/plugin.json' => json_encode($this->manifest()),
            'content-audit/Plugin.php' => $this->pluginPhp(),
            'content-audit/../evil.php' => '<?php // evil',
        ]);
        $thrown = false;
        try {
            AppCenterInstaller::install($this->app(), $zip, $this->headers($zip));
        } catch (\Throwable $e) {
            $thrown = true;
            $this->assertStringContainsString('不安全路径', $e->getMessage());
        }
        $this->assertTrue($thrown, 'Zip Slip 必须被拒绝');
        $this->assertFileDoesNotExist($this->tmp . '/plugins/evil.php');
        $this->assertDirectoryDoesNotExist($this->tmp . '/plugins/ContentAudit');
    }

    /** @return array<string,mixed> */
    private function app(): array
    {
        return [
            'id' => 42,
            'slug' => 'content-audit',
            'type' => 'plugin',
            'title' => '内容审核',
            'latest_version' => '1.2.0',
        ];
    }

    /** @param array<string,mixed> $overrides */
    private function manifest(array $overrides = []): array
    {
        return array_merge([
            'name' => 'content-audit',
            'title' => '内容审核',
            'type' => 'plugin',
            'version' => '1.2.0',
            'description' => 'AI 内容审核插件',
            'author' => 'appcenter',
            'entry' => 'Plugin.php',
        ], $overrides);
    }

    private function pluginPhp(): string
    {
        return "<?php\nnamespace AppCenter\\Extension\\Plugin\\ContentAudit;\n\n"
            . "class Plugin\n{\n    public function boot(): void {}\n}\n";
    }

    /** @param array<string,string> $entries 相对路径 => 内容 */
    private function makeZip(array $entries): string
    {
        $path = $this->tmp . '/pkg_' . bin2hex(random_bytes(4)) . '.zip';
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) === true);
        foreach ($entries as $name => $content) {
            $zip->addFromString($name, $content);
        }
        $zip->close();
        return $path;
    }

    /**
     * 按真实协议签名响应头，使加固用例在 required 默认模式下仍走完整验签路径。
     *
     * @return array<string,string>
     */
    private function headers(string $zipPath): array
    {
        $hash = (string)hash_file('sha256', $zipPath);
        $timestamp = (string)time();
        $nonce = bin2hex(random_bytes(12));
        $fields = [
            'body_sha256' => $hash,
            'app_id' => '42',
            'version_id' => '108',
            'slug' => 'content-audit',
            'version' => '1.2.0',
            'timestamp' => $timestamp,
            'nonce' => $nonce,
            'key_id' => PackageSignTestKeys::KEY_ID,
        ];
        $payload = PackageSignature::buildPayload($fields);
        $signature = '';
        $privateKey = openssl_pkey_get_private(PackageSignTestKeys::privatePem(PackageSignTestKeys::KEY_ID));
        openssl_sign($payload, $signature, $privateKey, OPENSSL_ALGO_SHA256);
        return [
            'X-Package-Hash' => $hash,
            'X-Package-Sign-Alg' => PackageSignature::ALGORITHM,
            'X-Package-Key-Id' => PackageSignTestKeys::KEY_ID,
            'X-Package-App-Id' => '42',
            'X-Package-Version-Id' => '108',
            'X-Package-Slug' => 'content-audit',
            'X-Package-Version' => '1.2.0',
            'X-Package-Timestamp' => $timestamp,
            'X-Package-Nonce' => $nonce,
            'X-Package-Signature' => base64_encode($signature),
        ];
    }

    private function assertExceptionCode(int $expected, callable $callback): void
    {
        try {
            $callback();
        } catch (AppCenterClientException $e) {
            $this->assertSame($expected, $e->getCode(), $e->getMessage());
            return;
        }
        $this->fail('期望抛出 AppCenterClientException(' . $expected . ')');
    }

    private static function removeTree(string $target): void
    {
        if (is_file($target) || is_link($target)) {
            @unlink($target);
            return;
        }
        if (!is_dir($target)) {
            return;
        }
        foreach (scandir($target, SCANDIR_SORT_ASCENDING) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            self::removeTree($target . '/' . $entry);
        }
        @rmdir($target);
    }
}
