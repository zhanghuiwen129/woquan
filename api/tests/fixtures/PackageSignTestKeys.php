<?php
/**
 * PHPUnit 专用签名密钥（与生产内置公钥完全无关）。
 *
 * 运行时生成两对 RSA-4096 测试密钥并注入 APP_CENTER_PUBLIC_KEYS，
 * 使所有安装器测试在 required 默认模式下也走真实验签路径，
 * 不把任何测试私钥写入生产 bootstrap.php 或 config.php。
 */

declare(strict_types=1);

namespace Hublog\Tests\Fixtures;

final class PackageSignTestKeys
{
    public const KEY_ID = 'phpunit-primary-key';
    public const ROTATED_KEY_ID = 'phpunit-rotated-key';

    /** @var array<string,array{public:string,private:string}>|null */
    private static ?array $keys = null;

    /** 生成并（仅在未定义时）注入测试公钥。 */
    public static function ensure(): void
    {
        if (self::$keys !== null) {
            return;
        }
        if (!extension_loaded('openssl')) {
            throw new \RuntimeException('PHPUnit 签名测试需要 openssl 扩展');
        }
        self::$keys = [
            self::KEY_ID => self::generate(),
            self::ROTATED_KEY_ID => self::generate(),
        ];
        if (!defined('APP_CENTER_PUBLIC_KEYS')) {
            define('APP_CENTER_PUBLIC_KEYS', [
                self::KEY_ID => self::$keys[self::KEY_ID]['public'],
                self::ROTATED_KEY_ID => self::$keys[self::ROTATED_KEY_ID]['public'],
            ]);
        }
    }

    public static function privatePem(string $keyId): string
    {
        self::ensure();
        return self::$keys[$keyId]['private'] ?? '';
    }

    public static function publicPem(string $keyId): string
    {
        self::ensure();
        return self::$keys[$keyId]['public'] ?? '';
    }

    /** @return array{public:string,private:string} */
    private static function generate(): array
    {
        $config = [
            'private_key_bits' => 4096,
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
        ];
        $resource = @openssl_pkey_new($config);
        $configFile = '';
        if ($resource === false) {
            $configFile = self::findOpenSslConfig();
            if ($configFile !== '') {
                // 首选：作为本次调用的 config 选项传入，避免依赖进程启动时的 OPENSSL_CONF。
                $resource = @openssl_pkey_new($config + ['config' => $configFile]);
            }
            if ($resource === false && $configFile !== '' && self::applyOpenSslConfig($configFile)) {
                // 兜底：部分旧版本不识别 config 选项，再尝试 putenv 后重试一次。
                $resource = @openssl_pkey_new($config);
            }
        }
        if ($resource === false) {
            throw new \RuntimeException('无法生成 RSA-4096 测试密钥，请检查 OPENSSL_CONF');
        }

        $details = openssl_pkey_get_details($resource);
        $public = is_array($details) ? (string)($details['key'] ?? '') : '';
        $private = '';
        if ($configFile !== '') {
            // openssl_pkey_export 也需要同一份配置，否则导出会因默认配置缺失而失败。
            $exported = @openssl_pkey_export($resource, $private, null, ['config' => $configFile]);
        } else {
            $exported = @openssl_pkey_export($resource, $private);
        }
        if (!$exported || $public === '' || $private === '') {
            throw new \RuntimeException('导出测试密钥失败');
        }
        return ['public' => $public, 'private' => $private];
    }

    /**
     * 仅当 OPENSSL_CONF 为空时，从 PHP 安装目录 / 系统标准路径探测 openssl.cnf。
     *
     * 可移植：全部基于 PHP_BINARY 推导，版本库内不写入任何本机绝对路径。
     * 显式设置了 OPENSSL_CONF 时不覆盖用户配置（此时失败应保持原始异常）。
     */
    private static function findOpenSslConfig(): string
    {
        $current = getenv('OPENSSL_CONF');
        if ($current !== false && (string)$current !== '') {
            return '';
        }
        if (!defined('PHP_BINARY')) {
            return '';
        }

        $binDir = dirname(PHP_BINARY);
        $parentDir = dirname($binDir);
        $candidates = [
            $binDir . '/extras/ssl/openssl.cnf',
            $binDir . '/openssl.cnf',
            $parentDir . '/extras/ssl/openssl.cnf',
            $parentDir . '/openssl.cnf',
            '/etc/ssl/openssl.cnf',
            '/usr/lib/ssl/openssl.cnf',
        ];
        foreach ($candidates as $candidate) {
            if (is_file($candidate) && is_readable($candidate)) {
                return $candidate;
            }
        }
        return '';
    }

    /** putenv 兜底；被 disable_functions 屏蔽时返回 false，交由上层抛原始异常。 */
    private static function applyOpenSslConfig(string $path): bool
    {
        if (!function_exists('putenv')) {
            return false;
        }
        // Windows 下 OpenSSL 把 "D:/..." 当成 URI，需统一为反斜杠。
        $value = defined('PHP_OS_FAMILY') && PHP_OS_FAMILY === 'Windows'
            ? str_replace('/', '\\', $path)
            : $path;
        return @putenv('OPENSSL_CONF=' . $value);
    }
}

PackageSignTestKeys::ensure();
