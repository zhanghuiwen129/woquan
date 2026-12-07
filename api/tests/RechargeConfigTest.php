<?php

declare(strict_types=1);

namespace Hublog\Tests;

use Hublog\Controllers\PaymentController;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

/**
 * 在线充值「配一次 key，网页版 + App 版通用」护栏测试。
 *
 * 背景：网页扫码(wxpay_qr/alipay_qr)与 App 支付(wxpay/alipay)共用同一套后台密钥，
 * 只是交易类型不同。methodReady() 是两端入口显示的唯一判定源，
 * 它必须同时满足两件事：
 *   1) 校验「回调能否入账」的全部字段——漏掉 api_v3_key / alipay_public_key 会出现
 *      「前端显示入口 → 用户付款 → 回调解密/验签失败 → 余额不到账」；
 *   2) 扫码与 App 走同一套判定（_qr 后缀去掉后结果一致）——否则会出现一端能付一端不能付。
 *
 * 全部用反射调私有方法，不连数据库，随 unit 套件跑。
 */
final class RechargeConfigTest extends TestCase
{
    private ReflectionMethod $methodReady;

    protected function setUp(): void
    {
        $ref = new ReflectionClass(PaymentController::class);
        $m = $ref->getMethod('methodReady');
        $m->setAccessible(true);
        $this->methodReady = $m;
    }

    /** 一套「全部配齐」的 paySettings 结构 */
    private function fullSettings(): array
    {
        return [
            'enabled' => true,
            'wxpay_enabled' => true,
            'alipay_enabled' => true,
            'wxpay' => [
                'appid' => 'wx123',
                'mchid' => '1900000001',
                'serial_no' => 'ABCDEF',
                'private_key' => "-----BEGIN PRIVATE KEY-----\nfake\n-----END PRIVATE KEY-----",
                'api_v3_key' => str_repeat('a', 32), // 微信要求恰好 32 字节
                'notify_url' => 'https://x/api/pay/notify/wxpay',
            ],
            'alipay' => [
                'appid' => '2021000000',
                'private_key' => "-----BEGIN PRIVATE KEY-----\nfake\n-----END PRIVATE KEY-----",
                'public_key' => "-----BEGIN PUBLIC KEY-----\nfake\n-----END PUBLIC KEY-----",
                'notify_url' => 'https://x/api/pay/notify/alipay',
            ],
        ];
    }

    private function ready(array $s, string $method): bool
    {
        return (bool)$this->methodReady->invoke(new PaymentController(), $s, $method);
    }

    // ========== 微信：回调解密所需 api_v3_key 不可省 ==========

    public function testWxpayReadyWhenAllSet(): void
    {
        $this->assertTrue($this->ready($this->fullSettings(), 'wxpay'));
    }

    public function testWxpayNotReadyWithoutApiV3Key(): void
    {
        $s = $this->fullSettings();
        $s['wxpay']['api_v3_key'] = '';
        $this->assertFalse($this->ready($s, 'wxpay'), '缺 APIv3 密钥，回调无法解密，前端不应显示入口');
    }

    public function testWxpayNotReadyWithWrongApiV3KeyLength(): void
    {
        $s = $this->fullSettings();
        $s['wxpay']['api_v3_key'] = str_repeat('a', 16); // 非 32 位
        $this->assertFalse($this->ready($s, 'wxpay'), 'APIv3 密钥非 32 位，wxpayDecryptResource 必失败');
    }

    public function testWxpayNotReadyWithoutPrivateKey(): void
    {
        $s = $this->fullSettings();
        $s['wxpay']['private_key'] = '   ';
        $this->assertFalse($this->ready($s, 'wxpay'));
    }

    // ========== 支付宝：回调验签所需 public_key 不可省 ==========

    public function testAlipayReadyWhenAllSet(): void
    {
        $this->assertTrue($this->ready($this->fullSettings(), 'alipay'));
    }

    public function testAlipayNotReadyWithoutPublicKey(): void
    {
        $s = $this->fullSettings();
        $s['alipay']['public_key'] = '';
        $this->assertFalse($this->ready($s, 'alipay'), '缺支付宝公钥，回调无法验签，前端不应显示入口');
    }

    // ========== 扫码与 App 判定同步：配一次 key 两端通用 ==========

    public function testQrAndAppShareSameReadiness(): void
    {
        $s = $this->fullSettings();
        $this->assertSame($this->ready($s, 'wxpay'), $this->ready($s, 'wxpay_qr'), '微信：App 与扫码就绪状态必须一致');
        $this->assertSame($this->ready($s, 'alipay'), $this->ready($s, 'alipay_qr'), '支付宝：App 与扫码就绪状态必须一致');
    }

    public function testQrAndAppBothOffWhenKeyMissing(): void
    {
        $s = $this->fullSettings();
        $s['wxpay']['api_v3_key'] = '';
        $s['alipay']['public_key'] = '';
        $this->assertFalse($this->ready($s, 'wxpay'));
        $this->assertFalse($this->ready($s, 'wxpay_qr'));
        $this->assertFalse($this->ready($s, 'alipay'));
        $this->assertFalse($this->ready($s, 'alipay_qr'));
    }

    public function testChannelSwitchGatesBothScenes(): void
    {
        $s = $this->fullSettings();
        $s['wxpay_enabled'] = false;
        $this->assertFalse($this->ready($s, 'wxpay'));
        $this->assertFalse($this->ready($s, 'wxpay_qr'));
        $s['alipay_enabled'] = false;
        $this->assertFalse($this->ready($s, 'alipay'));
        $this->assertFalse($this->ready($s, 'alipay_qr'));
    }
}
