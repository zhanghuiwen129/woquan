<?php
/**
 * Hublog 授权合同归档同步器（V107）
 *
 * 与心跳（HeartbeatReporter）并行但完全独立：
 *   - 不碰心跳 9 字段签名串（有逐字节锁定测试）；
 *   - 用独立的 contract_sign 签名串（contract_no/body_hash/signer/signed_at/nonce/timestamp）；
 *   - 断网 fail-open：归档失败不改激活结果，留 pending 由后续心跳周期补偿；
 *   - 签名图 PNG 以 base64 随请求回传，B 端落盘（≤256KB）。
 */

declare(strict_types=1);

namespace Hublog\Core;

final class ContractSyncService
{
    /** 单次同步的合同数上限 */
    private const BATCH_LIMIT = 5;

    /** 请求头选择器：与 B 端 remote_verify 的 contract_sign 分支一致 */
    public const REPORT_HEADER = 'contract_sign';

    /** 网络超时（秒） */
    private const CURL_TIMEOUT = 3;
    private const CURL_CONNECT_TIMEOUT = 1;

    /** 最大重试次数（超过则仅告警，不再指数退避轰炸） */
    private const MAX_RETRY = 20;

    /** 前台/心跳自动补偿的限频键与间隔（秒）：5 分钟最多查一次 pending */
    private const AUTO_GATE_KEY = 'license_contract_sync_gate';
    private const AUTO_GATE_TTL = 300;

    /**
     * 尽力而为的自动补偿（由心跳 / 前台 shutdown 钩子调用）。
     *
     * 与手动 syncPending() 的区别：
     *   - 独立低频门控，避免 each request 都查库；
     *   - 全吞异常，绝不影响页面渲染与心跳主流程；
     *   - 仅在没有可同步合同时静默返回，不写失败日志噪声。
     *
     * 修复背景：原实现只在「激活」那一刻同步一次，一旦当时网络/配置未就绪，
     * 合同永久停留 pending；注释声称「由心跳补偿」但心跳从未调用，链路断裂。
     */
    public static function syncPendingBestEffort(): void
    {
        try {
            // 限频：门控未过期直接跳过，避免前台热路径反复查库
            if (\Hublog\Core\Cache::get(self::AUTO_GATE_KEY) !== null) {
                return;
            }
            \Hublog\Core\Cache::set(self::AUTO_GATE_KEY, 1, self::AUTO_GATE_TTL);
            self::syncPending();
        } catch (\Throwable $e) {
            // 静默：补偿失败不影响任何业务流程，留待下次门控到期重试
            try {
                Logger::error('[ContractSync] best-effort skipped: ' . $e->getMessage());
            } catch (\Throwable $ignored) {
            }
        }
    }

    /**
     * 同步所有 pending 合同（供后台手动/定时调用）。
     *
     * @return array{total:int,ok:int,failed:int}
     */
    public static function syncPending(): array
    {
        $result = ['total' => 0, 'ok' => 0, 'failed' => 0];
        try {
            $rows = ContractRepository::listPending();
        } catch (\Throwable $e) {
            Logger::error('[ContractSync] listPending failed: ' . $e->getMessage());
            return $result;
        }

        foreach (array_slice($rows, 0, self::BATCH_LIMIT) as $row) {
            $result['total']++;
            if ((int)($row['sync_retry_count'] ?? 0) >= self::MAX_RETRY) {
                // 超过上限只告警，不再重试
                continue;
            }
            if (self::syncOne($row)) {
                $result['ok']++;
            } else {
                $result['failed']++;
            }
        }
        return $result;
    }

    /**
     * 同步单个合同到 B 端。成功置 archived，失败记 retry（fail-open，不抛异常）。
     *
     * @param array<string,mixed> $row
     */
    public static function syncOne(array $row): bool
    {
        try {
            $contractNo = (string)($row['contract_no'] ?? '');
            $bodyHash = (string)($row['body_hash'] ?? '');
            if ($contractNo === '' || $bodyHash === '') {
                return false;
            }
            $body = json_decode((string)($row['body_json'] ?? '{}'), true);
            if (!is_array($body)) {
                return false;
            }

            // 旧版本（v1.0）签署的合同快照无 contract_chapters，重推时按当前模板现场补全，
            // 让历史合同也能在授权中心查看/导出完整正文。B 端验真用落盘时自算的 stored_hash，
            // 不校验 A 端 body_hash，故补章节不影响验签；只在缺失时补，不覆盖已有正文。
            if (empty($body['contract_chapters']) || !is_array($body['contract_chapters'])) {
                $payloadForText = is_array($body['payload'] ?? null) ? $body['payload'] : [];
                $extraForText = [
                    'customer_name'  => (string)($body['customer_name'] ?? ''),
                    'customer_email' => (string)($body['customer_email'] ?? ''),
                ];
                $chapters = ContractText::chapters($payloadForText, $extraForText);
                if (!empty($chapters)) {
                    $body['contract_chapters'] = $chapters;
                    if (empty($body['template_version'])) {
                        $body['template_version'] = ContractService::TEMPLATE_VERSION;
                    }
                }
            }
            $bodyJson = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

            $licenseKey = trim((string)(License::getSetting('license_key', '')));
            $fingerprint = InstallationIdentity::getFingerprint();
            $remoteUrl = trim((string)(License::getSetting('license_remote_url', '')));
            if ($licenseKey === '' || $remoteUrl === '') {
                return false; // 未配置远程端点，保持 pending
            }

            $timestamp = time();
            $nonce = bin2hex(random_bytes(16));
            $signedFields = [
                'contract_no' => $contractNo,
                'body_hash'   => $bodyHash,
                'signer'      => (string)($row['signer_name'] ?? ''),
                'signed_at'   => (string)($row['signed_at'] ?? ''),
                'timestamp'   => $timestamp,
                'nonce'       => $nonce,
            ];
            $signature = PayloadSigner::signContract($signedFields, $licenseKey, $fingerprint);

            // 签名图 PNG（base64），校验 hash 后才回传
            $sigBase64 = '';
            $sigPath = (string)($body['signature_image_path'] ?? '');
            $sigHash = (string)($body['signature_image_hash'] ?? '');
            $file = ContractService::signatureFile($sigPath, $sigHash);
            if ($file !== null) {
                $png = (string)file_get_contents($file);
                if (strlen($png) <= ContractSignatureStore::MAX_BYTES) {
                    $sigBase64 = base64_encode($png);
                }
            }

            $payload = $signedFields + [
                // 派生密钥材料（不参与签名，边界同心跳：仅完整性痕迹，非身份认证）
                'license_code'         => $licenseKey,
                'fingerprint'          => $fingerprint,
                'signature'            => $signature,
                'signature_image_b64'  => $sigBase64,
                'signature_image_hash' => $sigHash,
                'signature_input_type' => (string)($body['signature_input_type'] ?? ''),
                'json_body'            => $bodyJson,
            ];

            $url = rtrim($remoteUrl, '/') . '/remote_verify.php';
            $chk = Security::validateOutboundUrl($url, ['allowHttp' => true]);
            if (!$chk['ok']) {
                return false;
            }
            $ch = curl_init($url);
            Security::applyCurlSsrfOptions($ch, true);
            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                CURLOPT_HTTPHEADER => [
                    'Content-Type: application/json',
                    'X-Site-Report: ' . self::REPORT_HEADER,
                    'X-Site-Signature: ' . $signature,
                ],
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => self::CURL_TIMEOUT,
                CURLOPT_CONNECTTIMEOUT => self::CURL_CONNECT_TIMEOUT,
            ]);
            $resp = curl_exec($ch);
            $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            if ($resp === false || $httpCode !== 200) {
                ContractRepository::markSyncFailed((int)$row['id']);
                return false;
            }
            $json = json_decode((string)$resp, true);
            if (!is_array($json) || (int)($json['code'] ?? 0) !== 200) {
                ContractRepository::markSyncFailed((int)$row['id']);
                return false;
            }
            // A 端验 B 端 RSA 回执：data.signature 对 data 本体验签
            $data = is_array($json['data'] ?? null) ? $json['data'] : [];
            $receiptSig = (string)($json['signature'] ?? '');
            $pubPem = trim((string)(\Hublog\Core\License::getSetting('license_remote_pubkey', '')));
            $verified = false;
            if ($pubPem !== '' && $receiptSig !== '') {
                try {
                    $pubKey = openssl_pkey_get_public($pubPem);
                    $sigBin = hex2bin($receiptSig);
                    if ($pubKey !== false && $sigBin !== false) {
                        $verified = openssl_verify(
                            License::canonicalJson($data),
                            $sigBin,
                            $pubKey,
                            OPENSSL_ALGO_SHA256
                        ) === 1;
                    }
                } catch (\Throwable $e) {
                    $verified = false;
                }
            }
            if (!$verified) {
                // 回执验签失败：保守地保持 pending（不误标 archived）
                ContractRepository::markSyncFailed((int)$row['id']);
                return false;
            }
            ContractRepository::markArchived((int)$row['id'], (string)json_encode($json, JSON_UNESCAPED_UNICODE));
            return true;
        } catch (\Throwable $e) {
            Logger::error('[ContractSync] syncOne failed: ' . $e->getMessage());
            try {
                if (!empty($row['id'])) {
                    ContractRepository::markSyncFailed((int)$row['id']);
                }
            } catch (\Throwable $ignored) {
            }
            return false;
        }
    }

    /**
     * 回显自检：B 端需验的签名字段清单（供契约测试与 B 端实现对齐）。
     */
    public static function signedFieldNames(): array
    {
        return ['contract_no', 'body_hash', 'signer', 'signed_at', 'timestamp', 'nonce'];
    }
}
