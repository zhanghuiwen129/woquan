<?php
/**
 * 授权电子合同护栏（V107）
 *
 * 把设计文档中的安全红线锚成自动断言：
 *   A. 激活门禁不可绕过（contract_token 在 Controller 入口校验）；
 *   B. 签名服务端派生（不信任前端 drawn/hash，PNG 落盘不入 body_json）；
 *   C. 心跳 9 字段签名串逐字节不变（合同用独立签名串）；
 *   D. 幂等 / 双状态 / 转让拒绝 / 签名拒绝的纯函数行为。
 *
 * 运行：
 *   D:/BtSoft/php/81/php.exe vendor/bin/phpunit -c api/phpunit.xml --filter ContractActivationGuardTest
 */

declare(strict_types=1);

namespace Hublog\Tests;

use Hublog\Core\ContractService;
use Hublog\Core\PayloadSigner;
use PHPUnit\Framework\TestCase;

final class ContractActivationGuardTest extends TestCase
{
    private static function root(): string
    {
        return dirname(__DIR__, 2);
    }

    private static function src(string $rel): string
    {
        $path = self::root() . '/' . $rel;
        return is_file($path) ? (string)file_get_contents($path) : '';
    }

    // ==================== A. 激活门禁不可绕过 ====================

    public function testActivateRequiresContractTokenAtControllerEntry(): void
    {
        $ctrl = self::src('api/controllers/AdminLicenseController.php');
        $svc = self::src('api/core/ContractService.php');
        self::assertStringContainsString('guardActivation', $ctrl,
            'licenseActivate 必须调用合同门禁封装');
        self::assertStringContainsString('verifyAndConsumeToken', $svc,
            '门禁必须校验一次性合同 token');
        self::assertStringContainsString('findByContractNo', $svc,
            '必须确认合同已签署（draft）才能激活');
        // 门禁调用必须出现在 License::activateLicense 之前
        $guardPos = strpos($ctrl, 'guardActivation');
        $activatePos = strpos($ctrl, 'License::activateLicense');
        self::assertNotFalse($guardPos);
        self::assertNotFalse($activatePos);
        self::assertLessThan($activatePos, $guardPos, '合同门禁必须在激活之前');
    }

    public function testTokenIsSingleUseAndBound(): void
    {
        $src = self::src('api/core/ContractService.php');
        self::assertStringContainsString('Cache::delete($key)', $src, 'token 必须消费后即焚');
        self::assertStringContainsString("'admin_id'", $src, 'token 必须绑定管理员');
        self::assertStringContainsString("'jti'", $src, 'token 必须绑定 jti');
        self::assertStringContainsString("'contract_no'", $src, 'token 必须绑定合同号');
        self::assertStringContainsString('TOKEN_TTL = 300', $src, 'token TTL 必须为 5 分钟');
    }

    // ==================== B. 签名服务端派生 ====================

    public function testSignatureValidatedServerSideNotTrustingClient(): void
    {
        $src = self::src('api/core/ContractSignatureStore.php');
        self::assertStringContainsString('imagecreatefromstring', $src, '服务端必须解析 PNG 判定笔画非空');
        self::assertStringContainsString('hash(\'sha256\', $png)', $src, 'hash 必须从 PNG 二进制派生');
        self::assertStringContainsString('MAX_BYTES', $src, '必须有体积上限');
        self::assertStringContainsString('PNG 魔数校验', $src, '必须校验 PNG 魔数');
        self::assertStringContainsString('substr($png, 0, 8)', $src, '必须比对 PNG 文件头前 8 字节');
        self::assertStringNotContainsString('$body[\'signature_drawn\'] = (bool)($extra', $src,
            '不得从前端入参直接采信 signature_drawn');
    }

    public function testSignaturePngNotInBodyJson(): void
    {
        $src = self::src('api/core/ContractService.php') . self::src('api/core/ContractSignatureStore.php');
        self::assertStringContainsString('signature_image_path', $src, '快照只存路径');
        self::assertStringContainsString('signature_image_hash', $src, '快照只存哈希');
        // body_json 不得直接写入 base64 图像
        self::assertStringNotContainsString("\$body['signature_png']", $src);
        self::assertStringNotContainsString("\$body['signature_data_url']", $src);
    }

    public function testApplySignatureRejectsInvalidInput(): void
    {
        $body = ContractService::buildBody([
            'jti' => 'abc', 'type' => 'personal', 'customer_name' => '测试客户',
        ]);
        // 非 PNG dataURL → 拒绝
        $r = ContractService::applySignature($body, 'data:image/jpeg;base64,AAAA', 'CTR-abc', 'mouse');
        self::assertFalse($r['ok']);
        // 空白/极短 PNG → 拒绝
        $r = ContractService::applySignature($body, 'data:image/png;base64,AAAA', 'CTR-abc', 'mouse');
        self::assertFalse($r['ok']);
        // 非法 input_type → 拒绝（用最小 PNG 头测试前置校验顺序）
        $png = base64_encode("\x89PNG\r\n\x1a\n" . str_repeat('x', 200));
        $r = ContractService::applySignature($body, 'data:image/png;base64,' . $png, 'CTR-abc', 'keyboard');
        self::assertFalse($r['ok']);
        // 路径穿越合同号 → 拒绝
        $r = ContractService::applySignature($body, 'data:image/png;base64,' . $png, '../evil', 'mouse');
        self::assertFalse($r['ok']);
    }

    // ==================== C. 心跳签名串不变 ====================

    public function testHeartbeatSignFormulaUntouched(): void
    {
        $src = self::src('api/core/PayloadSigner.php');
        self::assertStringContainsString("'installation_id'", $src);
        self::assertStringContainsString("'fingerprint'", $src);
        self::assertStringContainsString("'license_code'", $src);
        self::assertStringContainsString("'site_host'", $src);
        self::assertStringContainsString("'version'", $src);
        self::assertStringContainsString("'users'", $src);
        self::assertStringContainsString("'posts'", $src);
        self::assertStringContainsString("'timestamp'", $src);
        self::assertStringContainsString("'nonce'", $src);
        // 合同签名必须是独立方法，不复用 sign()
        self::assertStringContainsString('function signContract', $src);
        self::assertStringContainsString("'contract_sign'", $src);
    }

    public function testContractSignatureIsIndependentFromHeartbeat(): void
    {
        $fields = [
            'contract_no' => 'CTR-abc123',
            'body_hash'   => str_repeat('a', 64),
            'signer'      => '张三',
            'signed_at'   => '2026-12-01 19:00:00',
            'timestamp'   => 1764590000,
            'nonce'       => 'deadbeef',
        ];
        $code = 'LICENSE_CODE_X';
        $fp = 'FP_X';
        $contractSig = PayloadSigner::signContract($fields, $code, $fp);
        // 心跳签名用同一组字段（名字不匹配）会得到完全不同的结果
        $heartbeatSig = PayloadSigner::sign($fields, $code, $fp);
        self::assertNotSame($contractSig, $heartbeatSig, '合同签名串必须与心跳隔离');
        self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $contractSig);
    }

    // ==================== D. 纯函数行为 ====================

    public function testCanonicalIsDeterministic(): void
    {
        $a = ['b' => 2, 'a' => ['z' => 1, 'y' => 3]];
        $b = ['a' => ['y' => 3, 'z' => 1], 'b' => 2];
        self::assertSame(ContractService::canonical($a), ContractService::canonical($b),
            '规范化必须与键顺序无关（两端 hash 一致的前提）');
    }

    public function testBuildBodyPurchasedTier(): void
    {
        $payload = ['jti' => 'abc', 'type' => 'business', 'customer_name' => '客户'];
        $body = ContractService::buildBody($payload);
        self::assertSame('business', $body['purchased_tier']);
        self::assertSame('¥1999 / 年', $body['tier_price']);
        self::assertSame('v1.0', $body['template_version']);
        self::assertFalse($body['signature_drawn']);
    }

    public function testTransferDetection(): void
    {
        $existing = ['customer_name' => '甲方公司', 'domain' => 'a.example.com'];
        self::assertTrue(ContractService::checkTransfer($existing, [
            'customer_name' => '甲方公司', 'domain' => 'a.example.com',
        ])['ok']);
        self::assertFalse(ContractService::checkTransfer($existing, [
            'customer_name' => '另一家公司', 'domain' => 'a.example.com',
        ])['ok'], '同码换乙方必须拒绝');
        self::assertFalse(ContractService::checkTransfer($existing, [
            'customer_name' => '甲方公司', 'domain' => 'b.example.com',
        ])['ok'], '同码换域名必须拒绝');
    }

    public function testMigrationDeclaresContractTableAndIndexes(): void
    {
        $migration = self::src('api/core/MigrationBatchC5.php');
        self::assertStringContainsString('function migrate107', $migration,
            '合同表迁移必须写进同一个 MigrationBatchC5.php');
        self::assertStringContainsString('license_contracts', $migration);
        self::assertStringContainsString('uk_contract_no', $migration);
        self::assertStringContainsString('uk_license_jti', $migration);
        self::assertStringContainsString('information_schema.TABLES', $migration, '必须有硬自检');
        // 不新建 BatchD（用户要求写进同一个文件）
        self::assertFileDoesNotExist(self::root() . '/api/core/MigrationBatchD.php');
    }

    public function testDualStatusColumns(): void
    {
        $ddl = self::src('api/core/MigrationBatchC5.php');
        self::assertStringContainsString("`status` enum('draft','effective','void')", $ddl);
        self::assertStringContainsString("`sync_status` enum('pending','archived')", $ddl);
    }
}
