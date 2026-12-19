<?php
/**
 * 微信支付「商家转账到零钱」通道（API v3）。
 *
 * 复用站点既有收款凭证 wxpay_*（收款与转账共用一套商户号/私钥），
 * 额外要求部署者在后台填写转账场景ID（商户平台申请，源码不内置场景值）。
 * 收款标识取作者申请时提交的 openid；不传收款人姓名，避免平台证书加密链路。
 *
 * 接口：
 *   发起 POST /v3/fund-app/mch-transfer/transfer-bills
 *   查单 GET  /v3/fund-app/mch-transfer/transfer-bills/out-bill-no/{out_bill_no}
 *
 * 幂等：out_bill_no 直接用提现单号 WD...，同一单重复发起由微信侧去重。
 */
declare(strict_types=1);

namespace Hublog\Core;

final class WithdrawChannelWxpay implements WithdrawChannelInterface
{
    private const BASE = 'https://api.mch.weixin.qq.com';

    public function name(): string { return 'wxpay'; }
    public function label(): string { return '微信转账到零钱'; }

    public function readiness(array $settings): array
    {
        $missing = [];
        if ((string)($settings['contentpay_withdraw_wxpay_enabled'] ?? '0') !== '1') {
            $missing[] = '微信转账开关未开启';
        }
        $cred = self::credentials($settings);
        foreach (['appid' => '微信 AppID', 'mchid' => '商户号', 'serial_no' => '证书序列号',
                  'private_key' => '商户私钥', 'api_v3_key' => 'API v3 密钥'] as $k => $label) {
            if (trim((string)($cred[$k] ?? '')) === '') {
                $missing[] = '缺少' . $label;
            }
        }
        if (strlen(trim((string)($cred['api_v3_key'] ?? ''))) !== 32) {
            $missing[] = 'API v3 密钥需为 32 位';
        }
        if (trim((string)($settings['contentpay_withdraw_wxpay_scene_id'] ?? '')) === '') {
            $missing[] = '缺少微信转账场景ID';
        }
        return ['ready' => count($missing) === 0, 'missing' => $missing];
    }

    public function transfer(array $ctx): array
    {
        $settings = (array)($ctx['settings'] ?? []);
        $ready = $this->readiness($settings);
        if (!$ready['ready']) {
            return self::fail('微信转账未就绪：' . implode('、', $ready['missing']));
        }
        $requestNo = trim((string)($ctx['request_no'] ?? ''));
        if ($requestNo === '' || strlen($requestNo) > 32) {
            return self::fail('提现单号不符合微信转账要求（1-32 字符）');
        }
        $payCents = (int)($ctx['pay_cents'] ?? 0);
        if ($payCents <= 0) {
            return self::fail('实际打款金额无效');
        }
        $account = (array)($ctx['pay_account'] ?? []);
        $openid = trim((string)($account['openid'] ?? $account['account'] ?? ''));
        if ($openid === '') {
            return self::fail('缺少收款人微信 openid，无法发起转账');
        }

        $cred = self::credentials($settings);
        $path = '/v3/fund-app/mch-transfer/transfer-bills';
        $body = json_encode([
            'appid' => $cred['appid'],
            'out_bill_no' => $requestNo,
            'transfer_scene_id' => trim((string)$settings['contentpay_withdraw_wxpay_scene_id']),
            'openid' => $openid,
            'amount' => $payCents,
            'transfer_remark' => mb_substr(trim((string)($ctx['remark'] ?? '内容付费提现')) ?: '内容付费提现', 0, 32),
            'notify_url' => (string)($cred['notify_url'] ?? ''),
        ], JSON_UNESCAPED_UNICODE);

        $signed = self::request('POST', $path, $body, $cred);
        if (!$signed['ok']) {
            return self::fail($signed['error'], $signed['response']);
        }
        $data = $signed['response'];
        $state = strtoupper(trim((string)($data['state'] ?? '')));
        return [
            'ok' => true,
            'error' => '',
            'out_bill_no' => trim((string)($data['out_bill_no'] ?? $requestNo)),
            'status' => self::mapState($state),
            'response' => self::sanitize($data),
        ];
    }

    public function query(array $ctx): array
    {
        $settings = (array)($ctx['settings'] ?? []);
        $ready = $this->readiness($settings);
        if (!$ready['ready']) {
            return self::fail('微信转账未就绪：' . implode('、', $ready['missing']));
        }
        $billNo = trim((string)($ctx['out_bill_no'] ?? ''));
        if ($billNo === '') {
            return self::fail('缺少通道单号');
        }
        $cred = self::credentials($settings);
        $path = '/v3/fund-app/mch-transfer/transfer-bills/out-bill-no/'
            . rawurlencode($billNo) . '?appid=' . rawurlencode($cred['appid']);
        $res = self::request('GET', $path, '', $cred);
        if (!$res['ok']) {
            return self::fail($res['error'], $res['response']);
        }
        return [
            'ok' => true, 'error' => '',
            'status' => self::mapState(strtoupper(trim((string)($res['response']['state'] ?? '')))),
            'response' => self::sanitize($res['response']),
        ];
    }

    /** @return array<string,string> */
    private static function credentials(array $settings): array
    {
        $base = defined('SITE_URL') ? rtrim((string)SITE_URL, '/') : '';
        if ($base === '') {
            $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
            $base = $scheme . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost');
        }
        return [
            'appid' => trim((string)($settings['wxpay_appid'] ?? '')),
            'mchid' => trim((string)($settings['wxpay_mchid'] ?? '')),
            'serial_no' => trim((string)($settings['wxpay_serial_no'] ?? '')),
            'private_key' => (string)($settings['wxpay_private_key'] ?? ''),
            'api_v3_key' => trim((string)($settings['wxpay_api_v3_key'] ?? '')),
            'notify_url' => $base === '' ? '' : $base . '/api/pay/withdraw-notify/wxpay',
        ];
    }

    /** @return array{ok:bool,error:string,response:array<string,mixed>} */
    private static function request(string $method, string $path, string $body, array $cred): array
    {
        try {
            if (!PaymentGateway::available()['ok']) {
                throw new \RuntimeException('PHP 缺少 openssl/curl 扩展');
            }
            $ts = (string)time();
            $nonce = PaymentGateway::nonce();
            $message = $method . "\n" . $path . "\n" . $ts . "\n" . $nonce . "\n" . $body . "\n";
            $signature = PaymentGateway::rsaSign($message, $cred['private_key']);
            $auth = sprintf(
                'WECHATPAY2-SHA256-RSA2048 mchid="%s",nonce_str="%s",timestamp="%s",serial_no="%s",signature="%s"',
                $cred['mchid'], $nonce, $ts, $cred['serial_no'], $signature
            );
            $res = PaymentGateway::http($method, self::BASE . $path, $body, [
                'Authorization: ' . $auth,
                'Accept: application/json',
                'Content-Type: application/json',
                'User-Agent: Hublog-Withdraw/1.0',
            ]);
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => '微信转账签名/请求失败：' . $e->getMessage(), 'response' => []];
        }
        if (!$res['ok']) {
            return [
                'ok' => false,
                'error' => '微信转账请求失败（HTTP ' . $res['code'] . '）：' . PaymentGateway::errText($res),
                'response' => self::sanitize((array)$res['data']),
            ];
        }
        return ['ok' => true, 'error' => '', 'response' => (array)($res['data'] ?? [])];
    }

    private static function mapState(string $state): string
    {
        if (in_array($state, ['TRANSFER_SUCCESS', 'SUCCESS'], true)) return 'success';
        if ($state === 'TRANSFER_FAIL' || $state === 'FAIL' || $state === 'CLOSED') return 'fail';
        if ($state === 'ACCEPTED' || $state === 'PROCESSING' || $state === 'WAIT_PAY') return 'processing';
        return $state !== '' ? strtolower($state) : 'unknown';
    }

    /** 响应留痕脱敏：只留状态与单号，不回显 openid/姓名/密钥 */
    private static function sanitize(array $data): array
    {
        $out = [];
        foreach (['out_bill_no', 'transfer_bill_no', 'state', 'code', 'message'] as $k) {
            if (isset($data[$k])) {
                $out[$k] = mb_substr((string)$data[$k], 0, 128);
            }
        }
        return $out;
    }

    private static function fail(string $error, array $response = []): array
    {
        return [
            'ok' => false, 'error' => $error, 'out_bill_no' => '',
            'status' => 'fail', 'response' => self::sanitize($response),
        ];
    }
}
