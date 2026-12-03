<?php
/**
 * 应用包下载响应验签单元测试。
 *
 * 覆盖：happy / 篡改 body / 篡改头 / 缺失签名 / 空 hash / 未知 keyId /
 *       时间戳偏移 / 密钥轮换 / 算法头错 / hash 格式错。
 * 密钥全部在系统临时内存生成，不写任何文件，不访问真实中心。
 */

declare(strict_types=1);

namespace Hublog\Tests;

use Hublog\Core\AppCenterClientException;
use Hublog\Core\PackageSignature;
use Hublog\Tests\Fixtures\PackageSignTestKeys;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/fixtures/PackageSignTestKeys.php';

final class PackageSignatureTest extends TestCase
{
    private const KEY_ID = PackageSignTestKeys::KEY_ID;
    private const ROTATED_KEY_ID = PackageSignTestKeys::ROTATED_KEY_ID;

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testModeDefaultsToRequiredWhenConstantUndefined(): void
    {
        $this->assertSame('required', PackageSignature::mode());
    }

    public function testHappyPathVerifiesAndExposesSignedMetadata(): void
    {
        $result = PackageSignature::validateHeaders($this->signedHeaders());
        $this->assertTrue($result['signed']);
        $this->assertTrue($result['verified']);
        $this->assertSame(self::KEY_ID, $result['key_id']);
        $this->assertSame('1.2.0', $result['fields']['version']);
        $this->assertSame(str_repeat('a', 64), $result['hash']);
    }

    public function testTamperedBodyHashFailsVerification(): void
    {
        $headers = $this->signedHeaders(['X-Package-Hash' => str_repeat('b', 64)]);
        $this->assertExceptionCode(PackageSignature::ERR_VERIFY_FAILED, static function () use ($headers): void {
            PackageSignature::validateHeaders($headers);
        });
    }

    public function testTamperedHeaderFailsVerification(): void
    {
        $headers = $this->signedHeaders(['X-Package-Version' => '9.9.9']);
        $this->assertExceptionCode(PackageSignature::ERR_VERIFY_FAILED, static function () use ($headers): void {
            PackageSignature::validateHeaders($headers);
        });
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testPermissiveModeAllowsEntirelyUnsignedResponse(): void
    {
        // 生产默认已是 required；本例显式回退到 permissive 验证兼容分支仍可用。
        define('APP_CENTER_SIGN_MODE', 'permissive');
        $result = PackageSignature::validateHeaders(['X-Package-Hash' => str_repeat('a', 64)]);
        $this->assertFalse($result['signed']);
        $this->assertFalse($result['verified']);
        $this->assertStringContainsString('兼容模式', $result['warning']);
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testRequiredModeRejectsMissingSignature(): void
    {
        define('APP_CENTER_SIGN_MODE', 'required');
        $this->assertExceptionCode(PackageSignature::ERR_SIGN_MISSING, static function (): void {
            PackageSignature::validateHeaders(['X-Package-Hash' => str_repeat('a', 64)]);
        });
    }

    public function testEmptyHashIsRejected(): void
    {
        $headers = $this->signedHeaders();
        $headers['X-Package-Hash'] = '';
        $this->assertExceptionCode(PackageSignature::ERR_HASH_MISMATCH, static function () use ($headers): void {
            PackageSignature::validateHeaders($headers);
        });
    }

    public function testMalformedHashIsRejected(): void
    {
        $headers = $this->signedHeaders();
        $headers['X-Package-Hash'] = 'not-a-sha256';
        $this->assertExceptionCode(PackageSignature::ERR_HASH_MISMATCH, static function () use ($headers): void {
            PackageSignature::validateHeaders($headers);
        });
    }

    public function testUnknownKeyIdIsRejected(): void
    {
        $headers = $this->signedHeaders(['X-Package-Key-Id' => 'not-pinned']);
        $this->assertExceptionCode(PackageSignature::ERR_UNKNOWN_KEY, static function () use ($headers): void {
            PackageSignature::validateHeaders($headers);
        });
    }

    public function testTimestampOutsideWindowIsRejected(): void
    {
        $headers = $this->signedHeaders(['X-Package-Timestamp' => (string)(time() - 3600)]);
        $this->assertExceptionCode(PackageSignature::ERR_EXPIRED, static function () use ($headers): void {
            PackageSignature::validateHeaders($headers);
        });
    }

    public function testRotationMakesOldSignatureFailAgainstNewKey(): void
    {
        // 用旧私钥签名，但声明轮换后的 keyId；位数相同，必须在验签阶段失败。
        $headers = $this->signedHeaders(['X-Package-Key-Id' => self::ROTATED_KEY_ID]);
        $this->assertExceptionCode(PackageSignature::ERR_VERIFY_FAILED, static function () use ($headers): void {
            PackageSignature::validateHeaders($headers);
        });
    }

    public function testWrongAlgorithmHeaderIsRejected(): void
    {
        $headers = $this->signedHeaders(['X-Package-Sign-Alg' => 'HMAC-SHA256']);
        $this->assertExceptionCode(PackageSignature::ERR_SIGN_MISSING, static function () use ($headers): void {
            PackageSignature::validateHeaders($headers);
        });
    }

    public function testPayloadIsByteIdenticalAndHasNoTrailingNewline(): void
    {
        $fields = [
            'body_sha256' => str_repeat('a', 64),
            'app_id' => '42',
            'version_id' => '108',
            'slug' => 'content-audit',
            'version' => '1.2.0',
            'timestamp' => '1700000000',
            'nonce' => '0123456789abcdef01234567',
            'key_id' => self::KEY_ID,
        ];
        $expected = implode("\n", [
            PackageSignature::DOMAIN,
            str_repeat('a', 64),
            '42',
            '108',
            'content-audit',
            '1.2.0',
            '1700000000',
            '0123456789abcdef01234567',
            self::KEY_ID,
        ]);
        $this->assertSame($expected, PackageSignature::buildPayload($fields));
        $this->assertStringEndsWith(self::KEY_ID, PackageSignature::buildPayload($fields));
    }

    /** @param array<string,string> $overrides */
    private function signedHeaders(array $overrides = []): array
    {
        $fields = array_merge([
            'X-Package-Hash' => str_repeat('a', 64),
            'X-Package-Sign-Alg' => PackageSignature::ALGORITHM,
            'X-Package-Key-Id' => self::KEY_ID,
            'X-Package-App-Id' => '42',
            'X-Package-Version-Id' => '108',
            'X-Package-Slug' => 'content-audit',
            'X-Package-Version' => '1.2.0',
            'X-Package-Timestamp' => (string)time(),
            'X-Package-Nonce' => '0123456789abcdef01234567',
        ], $overrides);

        // 故意不重签：覆盖字段后签名保持原值，便于测篡改检测。
        $payload = PackageSignature::buildPayload([
            'body_sha256' => str_repeat('a', 64),
            'app_id' => '42',
            'version_id' => '108',
            'slug' => 'content-audit',
            'version' => '1.2.0',
            'timestamp' => $fields['X-Package-Timestamp'],
            'nonce' => $fields['X-Package-Nonce'],
            'key_id' => $fields['X-Package-Key-Id'],
        ]);
        $signature = '';
        $privateKey = openssl_pkey_get_private(PackageSignTestKeys::privatePem(self::KEY_ID));
        openssl_sign($payload, $signature, $privateKey, OPENSSL_ALGO_SHA256);
        $fields['X-Package-Signature'] = base64_encode($signature);
        return $fields;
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
}
