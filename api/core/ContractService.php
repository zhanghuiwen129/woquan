<?php
/**
 * Hublog 授权电子合同服务（V107）
 *
 * 职责：
 *   ① 从授权码 payload 派生合同正文快照（local/remote 双路，拿不到则 fail-closed）；
 *   ② canonical JSON + SHA-256 验真码；
 *   ③ 手写签名 PNG 落盘与服务端校验（不信任前端 drawn/hash）；
 *   ④ 一次性 contract_token 签发/校验消费（防绕过激活门禁）；
 *   ⑤ 转让检测（同码换乙方/换域名拒绝）。
 *
 * 安全红线：
 *   - 签名有效性一律从 PNG 二进制派生，禁止直接用前端上报的 signature_drawn/hash；
 *   - 合同快照签署时固化，展示只读快照，禁止渲染时回查配置；
 *   - contract_token 绑定管理员会话 + jti + contract_no，5 分钟 TTL，用后即焚。
 */

declare(strict_types=1);

namespace Hublog\Core;

final class ContractService
{
    /** 合同模板版本：条款与档位价表随之固化（v1.1 起含完整合同正文章节） */
    public const TEMPLATE_VERSION = 'v1.1';

    /** 档位标准价表（与合同条款文本 4.5 款一致，随 template_version 固化） */
    public const TIER_PRICES = [
        'trial'      => ['name' => '试用版', 'price' => '免费'],
        'personal'   => ['name' => '个人版', 'price' => '¥299 / 永久'],
        'business'   => ['name' => '商业版', 'price' => '¥1999 / 年'],
        'enterprise' => ['name' => '企业版', 'price' => '面议'],
    ];

    /** token 存储 key 前缀 */
    private const TOKEN_PREFIX = 'contract_token:';
    private const TOKEN_TTL = 300; // 5 分钟

    /**
     * 从授权码派生 payload 快照。
     *
     * local 模式用 License::verifyLocal()；remote 模式优先从 getStatus(true) 的
     * license_data 取。两路都拿不到 → 返回 null（fail-closed，不允许签约）。
     *
     * @return array<string,mixed>|null
     */
    public static function resolvePayload(string $licenseKey): ?array
    {
        $licenseKey = trim($licenseKey);
        if ($licenseKey === '') {
            return null;
        }

        $payload = null;
        try {
            $local = License::verifyLocal($licenseKey);
            if (is_array($local) && !empty($local['jti'])) {
                $payload = $local;
            }
        } catch (\Throwable $e) {
            // 继续尝试远端，不在此处 fail
        }

        if ($payload === null) {
            try {
                $status = License::getStatus(true);
                if (is_array($status) && ($status['authorized'] ?? false) !== false) {
                    // 远端验签模式下 verifyLocal 可能因公钥未配失败，
                    // 此时从状态里取已解析出的 license_data（若存在）
                    $data = $status['license_data'] ?? null;
                    if (is_array($data) && !empty($data['jti'])) {
                        $payload = $data;
                    }
                }
            } catch (\Throwable $e) {
                // fail-closed
            }
        }

        if ($payload === null || empty($payload['jti'])) {
            return null;
        }

        return [
            'jti'            => (string)$payload['jti'],
            'type'           => (string)($payload['type'] ?? 'personal'),
            'expires_at'     => $payload['expires_at'] ?? null,
            'domain'         => $payload['domain'] ?? null,
            'max_users'      => $payload['max_users'] ?? null,
            'max_posts'      => $payload['max_posts'] ?? null,
            'modules'        => $payload['modules'] ?? [],
            'features'       => $payload['features'] ?? [],
            'customer_name'  => $payload['customer_name'] ?? null,
            'customer_email' => $payload['customer_email'] ?? null,
        ];
    }

    /**
     * 规范化 JSON：递归 ksort，保证两端（A/B）对同一 body 算出同一 hash。
     */
    public static function canonical(array $body): string
    {
        // array_is_list() 是 PHP 8.1 才引入的函数；线上站点为 PHP 8.0，
        // 直接调用会抛 "Call to undefined function"，导致合同预览/签署失败。
        // 低版本用等价实现回退（空数组视为 list），保证两端规范化结果一致。
        $isListFn = function (array $arr): bool {
            if (function_exists('array_is_list')) {
                return array_is_list($arr);
            }
            return $arr === [] || array_keys($arr) === range(0, count($arr) - 1);
        };
        $normalize = function ($value) use (&$normalize, $isListFn) {
            if (is_array($value)) {
                $isList = $isListFn($value);
                $out = [];
                foreach ($value as $k => $v) {
                    $out[$k] = $normalize($v);
                }
                if (!$isList) {
                    ksort($out, SORT_STRING);
                }
                return $out;
            }
            return $value;
        };

        $sorted = $normalize($body);
        return json_encode($sorted, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    /** 计算验真码 */
    public static function computeHash(array $body): string
    {
        return hash('sha256', self::canonical($body));
    }

    /**
     * 构建合同正文快照（预览与确认共用同一份逻辑）。
     *
     * @param array<string,mixed> $payload resolvePayload() 的返回值
     * @param array<string,mixed> $extra   用户确认字段（乙方名称/邮箱/实付金额等）
     */
    public static function buildBody(array $payload, array $extra = []): array
    {
        $type = (string)($payload['type'] ?? 'personal');
        $tier = self::TIER_PRICES[$type] ?? self::TIER_PRICES['personal'];

        return [
            'template_version' => self::TEMPLATE_VERSION,
            'payload'          => $payload,
            'purchased_tier'   => $type,
            'tier_name'        => $tier['name'],
            'tier_price'       => $tier['price'],
            'customer_name'    => (string)($extra['customer_name'] ?? $payload['customer_name'] ?? ''),
            'customer_email'   => (string)($extra['customer_email'] ?? $payload['customer_email'] ?? ''),
            'paid_amount'      => (string)($extra['paid_amount'] ?? ''),
            'pay_method'       => (string)($extra['pay_method'] ?? ''),
            'pay_voucher'      => (string)($extra['pay_voucher'] ?? ''),
            'signer_name'      => (string)($extra['signer_name'] ?? ''),
            'viewed_notices'   => is_array($extra['viewed_notices'] ?? null) ? $extra['viewed_notices'] : [],
            'notice_expanded'  => is_array($extra['notice_expanded'] ?? null) ? $extra['notice_expanded'] : [],
            // v1.1：完整合同正文（结构化章节），随快照固化并参与验真 hash。
            // 乙方名称/邮箱在 preview（payload）与 confirm（extra）口径下可能不同，
            // 统一以 extra 优先，保证签署快照与用户填写一致。
            'contract_chapters'=> ContractText::chapters($payload, $extra),
            // 签名字段由 applySignature() 填充，预览时为空
            'signature_image_hash' => '',
            'signature_image_path' => '',
            'signature_input_type' => '',
            'signature_drawn'      => false,
        ];
    }

    /**
     * 校验并落盘手写签名 PNG（委托 ContractSignatureStore）。
     *
     * @param array<string,mixed> $body 合同正文（引用修改）
     * @return array{ok:bool,error:string}
     */
    public static function applySignature(array &$body, string $dataUrl, string $contractNo, string $inputType): array
    {
        return ContractSignatureStore::apply($body, $dataUrl, $contractNo, $inputType);
    }

    /** 读取签名文件绝对路径（委托 ContractSignatureStore） */
    public static function signatureFile(string $relativePath, string $expectedHash): ?string
    {
        return ContractSignatureStore::file($relativePath, $expectedHash);
    }

    /**
     * 激活门禁：校验一次性 token + 合同已签署（draft），返回合同或错误。
     *
     * @return array{ok:bool,contract:?array,error:string}
     */
    public static function guardActivation(
        string $licenseKey,
        string $contractToken,
        string $contractNo,
        string $adminId
    ): array {
        try {
            $payload = self::resolvePayload($licenseKey);
            if ($payload === null) {
                return ['ok' => false, 'contract' => null, 'error' => '授权码无法解析，请先完成合同签署'];
            }
            $check = self::verifyAndConsumeToken(
                $contractToken, $adminId, (string)($payload['jti'] ?? ''), $contractNo
            );
            if (!$check['ok']) {
                return ['ok' => false, 'contract' => null, 'error' => $check['error']];
            }
            $contract = ContractRepository::findByContractNo($contractNo);
            if ($contract === null || ($contract['status'] ?? '') !== 'draft') {
                return ['ok' => false, 'contract' => null, 'error' => '未找到已签署的合同，请先完成签署'];
            }
            return ['ok' => true, 'contract' => $contract, 'error' => ''];
        } catch (\Throwable $e) {
            return ['ok' => false, 'contract' => null, 'error' => '合同校验失败: ' . $e->getMessage()];
        }
    }

    /**
     * 签发一次性合同 token：绑定管理员会话 + jti + contract_no。
     *
     * @return array{token:string,expires_at:int}
     */
    public static function issueToken(string $adminId, string $jti, string $contractNo): array
    {
        $token = bin2hex(random_bytes(24));
        $key = self::TOKEN_PREFIX . $token;
        Cache::set($key, [
            'admin_id'    => $adminId,
            'jti'         => $jti,
            'contract_no' => $contractNo,
            'issued_at'   => time(),
        ], self::TOKEN_TTL);
        return ['token' => $token, 'expires_at' => time() + self::TOKEN_TTL];
    }

    /**
     * 校验并消费 token（用后即焚）。
     *
     * @return array{ok:bool,error:string}
     */
    public static function verifyAndConsumeToken(string $token, string $adminId, string $jti, string $contractNo): array
    {
        if ($token === '' || !preg_match('/^[a-f0-9]{48}$/', $token)) {
            return ['ok' => false, 'error' => '签署令牌不合法'];
        }
        $key = self::TOKEN_PREFIX . $token;
        $data = Cache::get($key);
        if (!is_array($data)) {
            return ['ok' => false, 'error' => '签署令牌无效或已过期，请重新签署'];
        }
        Cache::delete($key); // 无论后续结果如何都消费，防重放
        if (($data['admin_id'] ?? '') !== $adminId
            || ($data['jti'] ?? '') !== $jti
            || ($data['contract_no'] ?? '') !== $contractNo) {
            return ['ok' => false, 'error' => '签署令牌与当前授权不匹配'];
        }
        if (time() - (int)($data['issued_at'] ?? 0) > self::TOKEN_TTL) {
            return ['ok' => false, 'error' => '签署令牌已过期，请重新签署'];
        }
        return ['ok' => true, 'error' => ''];
    }

    /**
     * 转让检测：同码换乙方 / 换域名 → 拒绝。
     *
     * @return array{ok:bool,error:string}
     */
    public static function checkTransfer(array $existing, array $payload): array
    {
        $oldName = strtolower(trim((string)($existing['customer_name'] ?? '')));
        $newName = strtolower(trim((string)($payload['customer_name'] ?? '')));
        $oldDomain = strtolower(trim((string)($existing['domain'] ?? '')));
        $newDomain = strtolower(trim((string)($payload['domain'] ?? '')));
        if ($oldName !== '' && $newName !== '' && $oldName !== $newName) {
            return ['ok' => false, 'error' => '授权码绑定的乙方已变更，请联系授权方重新签发'];
        }
        if ($oldDomain !== '' && $newDomain !== '' && $oldDomain !== $newDomain) {
            return ['ok' => false, 'error' => '授权码绑定的域名已变更，请联系授权方重新签发'];
        }
        return ['ok' => true, 'error' => ''];
    }
}
