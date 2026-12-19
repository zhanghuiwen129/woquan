<?php
/**
 * 支付宝「单笔转账到支付宝账户」通道（alipay.fund.trans.uni.transfer）。
 *
 * 复用站点既有收款凭证 alipay_*，收款人身份类型（登录号/用户ID）由部署者后台配置。
 * 收款标识取作者申请时提交的支付宝账号；不传收款人姓名，避免敏感信息留痕。
 *
 * 接口：
 *   发起 alipay.fund.trans.uni.transfer
 *   查单 alipay.fund.trans.uni.transfer.query
 *
 * 幂等：out_bill_no 用提现单号 WD...，同一单支付宝侧按外部单号去重。
 */
declare(strict_types=1);

namespace Hublog\Core;

final class WithdrawChannelAlipay implements WithdrawChannelInterface
{
    private const GATEWAY = 'https://openapi.alipay.com/gateway.do';

    public function name(): string { return 'alipay'; }
    public function label(): string { return '支付宝转账到账户'; }

    public function readiness(array $settings): array
    {
        $missing = [];
        if ((string)($settings['contentpay_withdraw_alipay_enabled'] ?? '0') !== '1') {
            $missing[] = '支付宝转账开关未开启';
        }
        foreach (['appid' => '支付宝 AppID', 'private_key' => '应用私钥',
                  'public_key' => '支付宝公钥'] as $k => $label) {
            if (trim((string)($settings['alipay_' . $k] ?? '')) === '') {
                $missing[] = '缺少' . $label;
            }
        }
        $identity = strtoupper(trim((string)($settings['contentpay_withdraw_alipay_identity_type'] ?? 'ALIPAY_LOGON_ID')));
        if (!in_array($identity, ['ALIPAY_LOGON_ID', 'USER_ID'], true)) {
            $missing[] = '收款人身份类型非法';
        }
        return ['ready' => count($missing) === 0, 'missing' => $missing];
    }

    public function transfer(array $ctx): array
    {
        $settings = (array)($ctx['settings'] ?? []);
        $ready = $this->readiness($settings);
        if (!$ready['ready']) {
            return self::fail('支付宝转账未就绪：' . implode('、', $ready['missing']));
        }
        $requestNo = trim((string)($ctx['request_no'] ?? ''));
        if ($requestNo === '') {
            return self::fail('提现单号无效');
        }
        $payCents = (int)($ctx['pay_cents'] ?? 0);
        if ($payCents <= 0) {
            return self::fail('实际打款金额无效');
        }
        $account = (array)($ctx['pay_account'] ?? []);
        $identity = trim((string)($account['account'] ?? $account['alipay'] ?? ''));
        if ($identity === '') {
            return self::fail('缺少收款人支付宝账号，无法发起转账');
        }
        $identityType = strtoupper(trim((string)($settings['contentpay_withdraw_alipay_identity_type'] ?? 'ALIPAY_LOGON_ID')));

        $biz = [
            'out_bill_no' => $requestNo,
            'trans_amount' => number_format($payCents / 100, 2, '.', ''),
            'product_code' => 'TRANS_ACCOUNT_NO_PWD',
            'biz_scene' => 'DIRECT_TRANSFER',
            'payee_info' => ['identity' => $identity, 'identity_type' => $identityType],
            'remark' => mb_substr(trim((string)($ctx['remark'] ?? '内容付费提现')) ?: '内容付费提现', 0, 32),
        ];
        $res = self::call('alipay.fund.trans.uni.transfer', $biz, $settings);
        if (!$res['ok']) {
            return self::fail($res['error'], $res['response']);
        }
        $data = (array)($res['response']['alipay_fund_trans_uni_transfer_response'] ?? $res['response']);
        return [
            'ok' => true,
            'error' => '',
            'out_bill_no' => trim((string)($data['transfer_order_no'] ?? $requestNo)),
            'status' => self::mapState(strtoupper(trim((string)($data['order_status'] ?? '')))),
            'response' => self::sanitize($data),
        ];
    }

    public function query(array $ctx): array
    {
        $settings = (array)($ctx['settings'] ?? []);
        $ready = $this->readiness($settings);
        if (!$ready['ready']) {
            return self::fail('支付宝转账未就绪：' . implode('、', $ready['missing']));
        }
        $billNo = trim((string)($ctx['out_bill_no'] ?? ''));
        if ($billNo === '') {
            return self::fail('缺少通道单号');
        }
        $res = self::call('alipay.fund.trans.uni.transfer.query', ['out_bill_no' => $billNo], $settings);
        if (!$res['ok']) {
            return self::fail($res['error'], $res['response']);
        }
        $data = (array)($res['response']['alipay_fund_trans_uni_transfer_query_response'] ?? $res['response']);
        return [
            'ok' => true, 'error' => '',
            'status' => self::mapState(strtoupper(trim((string)($data['order_status'] ?? '')))),
            'response' => self::sanitize($data),
        ];
    }

    /** @return array{ok:bool,error:string,response:array<string,mixed>} */
    private static function call(string $method, array $biz, array $settings): array
    {
        try {
            if (!PaymentGateway::available()['ok']) {
                throw new \RuntimeException('PHP 缺少 openssl/curl 扩展');
            }
            $params = [
                'app_id' => trim((string)($settings['alipay_appid'] ?? '')),
                'method' => $method,
                'format' => 'JSON',
                'charset' => 'utf-8',
                'sign_type' => 'RSA2',
                'timestamp' => date('Y-m-d H:i:s'),
                'version' => '1.0',
                'biz_content' => json_encode($biz, JSON_UNESCAPED_UNICODE),
            ];
            ksort($params);
            $plain = PaymentGateway::buildPlainQuery($params);
            $sign = PaymentGateway::rsaSign($plain, (string)($settings['alipay_private_key'] ?? ''));
            $parts = [];
            foreach ($params as $k => $v) {
                $parts[] = $k . '=' . rawurlencode((string)$v);
            }
            $parts[] = 'sign=' . rawurlencode($sign);
            $res = PaymentGateway::http('POST', self::GATEWAY, implode('&', $parts), [
                'Content-Type: application/x-www-form-urlencoded',
                'User-Agent: Hublog-Withdraw/1.0',
            ]);
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => '支付宝转账签名/请求失败：' . $e->getMessage(), 'response' => []];
        }
        if (!$res['ok'] && $res['code'] === 0) {
            return ['ok' => false, 'error' => '支付宝转账请求失败：' . PaymentGateway::errText($res), 'response' => []];
        }
        $data = (array)($res['data'] ?? []);
        $node = (array)($data[str_replace('.', '_', $method) . '_response'] ?? $data);
        if (strtoupper(trim((string)($node['code'] ?? ''))) !== '10000') {
            return [
                'ok' => false,
                'error' => '支付宝转账失败：' . (string)($node['sub_msg'] ?? $node['msg'] ?? '未知错误'),
                'response' => self::sanitize($node),
            ];
        }
        return ['ok' => true, 'error' => '', 'response' => $data];
    }

    private static function mapState(string $state): string
    {
        if (in_array($state, ['SUCCESS', 'TRANSFER_SUCCESS', 'FINISH'], true)) return 'success';
        if (in_array($state, ['FAIL', 'CLOSED', 'REVOKED'], true)) return 'fail';
        if (in_array($state, ['WAIT_PAY', 'PROCESSING', 'ACCEPTED'], true)) return 'processing';
        return $state !== '' ? strtolower($state) : 'unknown';
    }

    private static function sanitize(array $data): array
    {
        $out = [];
        foreach (['transfer_order_no', 'out_bill_no', 'order_status', 'code', 'msg', 'sub_msg'] as $k) {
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
