<?php
/**
 * 应用中心 · 站点端下载响应验签（RSA-4096 / SHA-256）
 *
 * 与 AppCenterClient::sign() 的 /api/client/* 请求 HMAC 签名完全独立：
 * 请求签名用 site_secret（中心与站点都持有），响应签名用中心 RSA 私钥（站点只内置公钥）。
 *
 * 安全策略（fail-closed）：默认是 required，未配置或未知值也一律 required。
 *  - required 下签名字段缺失、格式错、验签失败、公钥未内置，一律拒绝。
 *  - permissive（仅显式配置时生效）只容忍「整个签名机制未启用」——即响应里完全没有签名字段；
 *    只要带任何签名字段但验不过，一律拒绝。
 */

declare(strict_types=1);

namespace Hublog\Core;

class PackageSignature
{
    public const ERR_SIGN_MISSING = 421;
    public const ERR_HASH_MISMATCH = 422;
    public const ERR_VERIFY_FAILED = 423;
    public const ERR_UNKNOWN_KEY = 424;
    public const ERR_EXPIRED = 425;
    public const ERR_TOO_LARGE = 426;
    public const ERR_MANIFEST_MISMATCH = 427;
    public const ERR_CONTENT_REJECTED = 428;
    public const ERR_ROLLBACK_FAILED = 429;

    public const ALGORITHM = 'RSA-SHA256';
    public const DOMAIN = 'appcenter-package-download-v1';
    public const MAX_SKEW = 300;

    /** 参与「是否已启用签名」判定的字段。 */
    private const SIGN_FIELDS = [
        'x-package-sign-alg',
        'x-package-key-id',
        'x-package-app-id',
        'x-package-version-id',
        'x-package-slug',
        'x-package-version',
        'x-package-timestamp',
        'x-package-nonce',
        'x-package-signature',
    ];

    /** 站点验签模式：permissive / required；未配置或未知值一律 required 失败关闭。 */
    public static function mode(): string
    {
        $mode = defined('APP_CENTER_SIGN_MODE') ? strtolower(trim((string)APP_CENTER_SIGN_MODE)) : 'required';
        if ($mode === '') {
            $mode = 'required';
        }
        return in_array($mode, ['permissive', 'required'], true) ? $mode : 'required';
    }

    /** 发行版内置公钥（keyId => PEM），绝不从注册接口读取。 */
    public static function pinnedKeys(): array
    {
        if (!defined('APP_CENTER_PUBLIC_KEYS') || !is_array(APP_CENTER_PUBLIC_KEYS)) {
            return [];
        }
        $keys = [];
        foreach (APP_CENTER_PUBLIC_KEYS as $keyId => $pem) {
            if (is_string($keyId) && preg_match('/^[a-zA-Z0-9_-]{1,64}$/D', $keyId) === 1 && is_string($pem) && $pem !== '') {
                $keys[$keyId] = $pem;
            }
        }
        return $keys;
    }

    /**
     * 校验响应头并完成验签。
     *
     * @param array<string,string> $headers curl 原始头（大小写不敏感）
     * @return array<string,mixed> hash / signed / verified / key_id / signed_at / fields / warning
     */
    public static function validateHeaders(array $headers): array
    {
        // 异常类与 AppCenterClient 同文件定义，确保单独调用本类时也能自动加载。
        class_exists(AppCenterClient::class, true);
        $normalized = [];
        foreach ($headers as $name => $value) {
            if (!is_string($name) && !is_int($name)) {
                continue;
            }
            $key = strtolower(trim((string)$name));
            $text = trim((string)$value);
            if (strpbrk($text, "\r\n") !== false) {
                throw new AppCenterClientException('响应头包含非法换行', self::ERR_SIGN_MISSING);
            }
            $normalized[$key] = $text;
        }

        $hash = (string)($normalized['x-package-hash'] ?? '');
        if ($hash === '' || preg_match('/^[a-f0-9]{64}$/D', $hash) !== 1) {
            throw new AppCenterClientException('应用包 X-Package-Hash 缺失或格式错误', self::ERR_HASH_MISMATCH);
        }

        $hasSignature = false;
        foreach (self::SIGN_FIELDS as $field) {
            if (array_key_exists($field, $normalized) && $normalized[$field] !== '') {
                $hasSignature = true;
                break;
            }
        }

        if (!$hasSignature) {
            if (self::mode() === 'required') {
                throw new AppCenterClientException('应用包缺少下载签名（站点要求强制验签）', self::ERR_SIGN_MISSING);
            }
            return [
                'hash' => $hash,
                'signed' => false,
                'verified' => false,
                'key_id' => '',
                'signed_at' => 0,
                'fields' => [],
                'warning' => '中心未返回下载签名字段；当前为兼容模式，仅校验 sha256',
            ];
        }

        // 模式为 required 时同样走下面完整校验；permissive 对「有签名但验不过」也必须拒绝。
        $alg = (string)($normalized['x-package-sign-alg'] ?? '');
        if ($alg !== self::ALGORITHM) {
            throw new AppCenterClientException('不支持的应用包签名算法：' . $alg, self::ERR_SIGN_MISSING);
        }

        $required = [
            'x-package-key-id' => '/^[a-zA-Z0-9_-]{1,64}$/D',
            'x-package-app-id' => '/^[1-9][0-9]{0,18}$/D',
            'x-package-version-id' => '/^[1-9][0-9]{0,18}$/D',
            'x-package-slug' => '/^[a-z0-9][a-z0-9-]{0,63}$/D',
            'x-package-version' => '/^\d+\.\d+\.\d+(?:[-+][0-9A-Za-z.-]+)?$/D',
            'x-package-timestamp' => '/^[1-9][0-9]{9}$/D',
            'x-package-nonce' => '/^[a-f0-9]{24}$/D',
            'x-package-signature' => '/^[A-Za-z0-9+\/]+={0,2}$/D',
        ];
        $fields = [];
        foreach ($required as $name => $pattern) {
            $value = (string)($normalized[$name] ?? '');
            if ($value === '' || preg_match($pattern, $value) !== 1) {
                throw new AppCenterClientException('应用包签名头缺失或格式错误：' . $name, self::ERR_SIGN_MISSING);
            }
            $fields[$name] = $value;
        }

        $timestamp = (int)$fields['x-package-timestamp'];
        if (abs(time() - $timestamp) > self::MAX_SKEW) {
            throw new AppCenterClientException('应用包签名已过期（时间戳超出 300 秒窗口）', self::ERR_EXPIRED);
        }

        if (!extension_loaded('openssl')) {
            throw new AppCenterClientException('服务端缺少 openssl 扩展，无法校验应用包签名', self::ERR_VERIFY_FAILED);
        }
        $keyId = $fields['x-package-key-id'];
        $keys = self::pinnedKeys();
        if (!isset($keys[$keyId])) {
            throw new AppCenterClientException('未知的签名公钥 keyId：' . $keyId, self::ERR_UNKNOWN_KEY);
        }

        $signatureBytes = base64_decode($fields['x-package-signature'], true);
        if ($signatureBytes === false || $signatureBytes === '') {
            throw new AppCenterClientException('应用包签名 base64 格式错误', self::ERR_SIGN_MISSING);
        }
        $publicKey = openssl_pkey_get_public($keys[$keyId]);
        if ($publicKey === false) {
            throw new AppCenterClientException('内置签名公钥不可用：' . $keyId, self::ERR_UNKNOWN_KEY);
        }
        $details = openssl_pkey_get_details($publicKey);
        $bits = is_array($details) ? (int)($details['bits'] ?? 0) : 0;
        if ($bits <= 0 || strlen($signatureBytes) !== intdiv($bits, 8)) {
            throw new AppCenterClientException('应用包签名长度与公钥位数不符', self::ERR_SIGN_MISSING);
        }

        $payload = self::buildPayload([
            'body_sha256' => $hash,
            'app_id' => $fields['x-package-app-id'],
            'version_id' => $fields['x-package-version-id'],
            'slug' => $fields['x-package-slug'],
            'version' => $fields['x-package-version'],
            'timestamp' => $fields['x-package-timestamp'],
            'nonce' => $fields['x-package-nonce'],
            'key_id' => $keyId,
        ]);
        if (!self::verify($payload, $fields['x-package-signature'], $keys[$keyId])) {
            throw new AppCenterClientException('应用包签名验签失败，已拒绝安装', self::ERR_VERIFY_FAILED);
        }

        return [
            'hash' => $hash,
            'signed' => true,
            'verified' => true,
            'key_id' => $keyId,
            'signed_at' => $timestamp,
            'fields' => [
                'app_id' => $fields['x-package-app-id'],
                'version_id' => $fields['x-package-version-id'],
                'slug' => $fields['x-package-slug'],
                'version' => $fields['x-package-version'],
                'timestamp' => $fields['x-package-timestamp'],
                'nonce' => $fields['x-package-nonce'],
            ],
            'warning' => '',
        ];
    }

    /** 签名载荷：DOMAIN 打头、9 段、无结尾换行。 */
    public static function buildPayload(array $fields): string
    {
        return implode("\n", [
            self::DOMAIN,
            (string)($fields['body_sha256'] ?? $fields['hash'] ?? ''),
            (string)($fields['app_id'] ?? ''),
            (string)($fields['version_id'] ?? ''),
            (string)($fields['slug'] ?? ''),
            (string)($fields['version'] ?? ''),
            (string)($fields['timestamp'] ?? ''),
            (string)($fields['nonce'] ?? ''),
            (string)($fields['key_id'] ?? ''),
        ]);
    }

    /** RSA-SHA256 验签。 */
    public static function verify(string $payload, string $signatureBase64, string $publicPem): bool
    {
        if (!extension_loaded('openssl')) {
            return false;
        }
        if ($publicPem === '' || $signatureBase64 === '') {
            return false;
        }
        $signature = base64_decode($signatureBase64, true);
        if ($signature === false) {
            return false;
        }
        $key = openssl_pkey_get_public($publicPem);
        if ($key === false) {
            return false;
        }
        return openssl_verify($payload, $signature, $key, OPENSSL_ALGO_SHA256) === 1;
    }
}
