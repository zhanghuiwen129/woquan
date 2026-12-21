<?php
/**
 * Hublog 授权电子合同后台接口（V107）
 *
 * 从 AdminLicenseController 拆出合同相关 4 个 handler，避免继续撑大已有大文件。
 * 继承 AdminLicenseController 复用 requireAdmin / Response 等基础设施。
 */

namespace Hublog\Controllers;

use Hublog\Core\Request;
use Hublog\Core\Response;

class AdminLicenseContractController extends AdminLicenseController
{
    // ==================== V107：授权电子合同 ====================

    /**
     * 合同预览：解码授权码 payload，生成合同正文快照（不落库）。
     */
    public function licenseContractPreview(Request $request): Response
    {
        $this->requireAdmin($request);
        $licenseKey = $request->getString('license_key');
        if ($licenseKey === '') {
            return Response::error('授权码不能为空', 400);
        }
        try {
            $payload = \Hublog\Core\ContractService::resolvePayload($licenseKey);
            if ($payload === null) {
                return Response::error('授权码无效或无法解析，请检查授权码与公钥配置', 400);
            }
            $body = \Hublog\Core\ContractService::buildBody($payload);
            return Response::success([
                'payload'         => $payload,
                'body'            => $body,
                'body_hash'       => \Hublog\Core\ContractService::computeHash($body),
                'contract_no'     => 'CTR-' . $payload['jti'],
                'template_version'=> \Hublog\Core\ContractService::TEMPLATE_VERSION,
            ]);
        } catch (\Throwable $e) {
            return Response::error('合同预览失败: ' . $e->getMessage(), 500);
        }
    }

    /**
     * 合同确认：校验手写签名 → 固化 body_json → 落 draft → 签发一次性 token。
     */
    public function licenseContractConfirm(Request $request): Response
    {
        $admin = $this->requireAdmin($request);
        $licenseKey = $request->getString('license_key');
        $signatureDataUrl = (string)$request->get('signature_data_url', '');
        $inputType = $request->getString('signature_input_type');

        if ($licenseKey === '') {
            return Response::error('授权码不能为空', 400);
        }
        if ($signatureDataUrl === '') {
            return Response::error('请先手写签名', 400);
        }

        try {
            $payload = \Hublog\Core\ContractService::resolvePayload($licenseKey);
            if ($payload === null) {
                return Response::error('授权码无效或无法解析', 400);
            }
            $jti = (string)$payload['jti'];
            $contractNo = 'CTR-' . $jti;

            // 幂等：同码已有合同 → 校验乙方/域名一致后直接复用，不重复签署。
            // 合同身份以 jti 为准（license_id 在首次签署时可能为 0），按合同号查。
            $existing = \Hublog\Core\ContractRepository::findByContractNo($contractNo);
            if ($existing !== null) {
                $existingBody = json_decode((string)($existing['body_json'] ?? '{}'), true);
                if (is_array($existingBody)) {
                    $check = \Hublog\Core\ContractService::checkTransfer($existingBody, $payload);
                    if (!$check['ok']) {
                        return Response::error($check['error'], 400);
                    }
                }
                if (($existing['status'] ?? '') === 'draft') {
                    // 未激活的草稿：重签，覆盖签名
                } else {
                    // 已生效合同：幂等返回既有 token（同码重复激活）
                    $token = \Hublog\Core\ContractService::issueToken(
                        (string)($admin['id'] ?? ''), $jti, $contractNo
                    );
                    return Response::success([
                        'contract_no' => $contractNo,
                        'body_hash'   => $existing['body_hash'],
                        'token'       => $token['token'],
                        'expires_at'  => $token['expires_at'],
                        'reused'      => true,
                    ], '已签署，无需重复签署');
                }
            }

            $body = \Hublog\Core\ContractService::buildBody($payload, [
                'customer_name'  => $request->getString('customer_name'),
                'customer_email' => $request->getString('customer_email'),
                'paid_amount'    => $request->getString('paid_amount'),
                'pay_method'     => $request->getString('pay_method'),
                'pay_voucher'    => $request->getString('pay_voucher'),
                'signer_name'    => $request->getString('signer_name'),
                'viewed_notices' => $request->getArray('viewed_notices'),
                'notice_expanded'=> $request->getArray('notice_expanded'),
            ]);
            if (trim((string)($body['signer_name'] ?? '')) === '') {
                return Response::error('请填写签署人姓名', 400);
            }

            $sig = \Hublog\Core\ContractService::applySignature($body, $signatureDataUrl, $contractNo, $inputType);
            if (!$sig['ok']) {
                return Response::error($sig['error'], 400);
            }
            $bodyHash = \Hublog\Core\ContractService::computeHash($body);

            // license_id：授权码尚未激活时 licenses 表可能无记录，用 0 占位（合同身份以 jti 为准）
            $licenseId = 0;
            if ($existing !== null) {
                $licenseId = (int)($existing['license_id'] ?? 0);
            }

            $result = \Hublog\Core\ContractRepository::insertDraft([
                'license_id'      => $licenseId,
                'jti'             => $jti,
                'contract_no'     => $contractNo,
                'template_version'=> \Hublog\Core\ContractService::TEMPLATE_VERSION,
                'body_json'       => json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'body_hash'       => $bodyHash,
                'signer_name'     => $body['signer_name'],
                'signer_email'    => $body['customer_email'] !== '' ? $body['customer_email'] : null,
                'signer_ip'       => $request->getIp(),
                'signer_ua'       => (string)($_SERVER['HTTP_USER_AGENT'] ?? ''),
            ]);
            if (!$result['ok']) {
                return Response::error('合同保存失败: ' . $result['error'], 500);
            }

            $token = \Hublog\Core\ContractService::issueToken(
                (string)($admin['id'] ?? ''), $jti, $contractNo
            );
            return Response::success([
                'contract_no' => $contractNo,
                'body_hash'   => $bodyHash,
                'token'       => $token['token'],
                'expires_at'  => $token['expires_at'],
                'reused'      => false,
            ], '合同已签署，请在 5 分钟内完成激活');
        } catch (\Throwable $e) {
            return Response::error('合同签署失败: ' . $e->getMessage(), 500);
        }
    }

    /**
     * 历史合同列表。
     */
    public function licenseContracts(Request $request): Response
    {
        $this->requireAdmin($request);
        $licenseKey = $request->getString('license_key');
        $jti = '';
        if ($licenseKey !== '') {
            $payload = \Hublog\Core\ContractService::resolvePayload($licenseKey);
            $jti = $payload['jti'] ?? '';
        }
        try {
            // 合同身份以 jti 为准（license_id 在首次签署时可能为 0），
            // 按 jti 精查当前码合同；无授权码时列出全部（供商家/管理员排查）。
            $rows = [];
            if ($jti !== '') {
                $one = \Hublog\Core\ContractRepository::findByContractNo('CTR-' . $jti);
                if ($one !== null) {
                    $rows[] = $one;
                }
            } else {
                $rows = \Hublog\Core\ContractRepository::listByLicense(0);
            }
            $filtered = [];
            foreach ($rows as $row) {
                $body = json_decode((string)($row['body_json'] ?? '{}'), true);
                $filtered[] = [
                    'contract_no'   => $row['contract_no'],
                    'status'        => $row['status'],
                    'sync_status'   => $row['sync_status'],
                    'signer_name'   => $row['signer_name'],
                    'signed_at'     => $row['signed_at'],
                    'body_hash'     => $row['body_hash'],
                    'customer_name' => $body['customer_name'] ?? '',
                    'signature_input_type' => $body['signature_input_type'] ?? '',
                ];
            }
            return Response::success(['list' => $filtered]);
        } catch (\Throwable $e) {
            return Response::error('合同列表读取失败: ' . $e->getMessage(), 500);
        }
    }

    /**
     * 手动重新同步单个合同到授权中心（后台「待同步」按钮触发）。
     *
     * 复用激活时那条同步链路（ContractSyncService::syncOne），幂等：
     * B 端按 contract_no 更新，重复点击不会产生重复合同。成功后返回最新 sync_status。
     */
    public function licenseContractSync(Request $request): Response
    {
        $this->requireAdmin($request);
        $contractNo = $request->getString('contract_no');
        if ($contractNo === '') {
            return Response::error('合同编号不能为空', 400);
        }
        $contract = \Hublog\Core\ContractRepository::findByContractNo($contractNo);
        if ($contract === null) {
            return Response::error('合同不存在', 404);
        }
        try {
            // 预检：把 syncOne 内部的 early-return 原因显式化，便于后台定位（避免只报笼统的"检查连通性"）
            $precheck = [];
            $bodyHash = (string)($contract['body_hash'] ?? '');
            $body = json_decode((string)($contract['body_json'] ?? '{}'), true);
            $licenseKey = trim((string)\Hublog\Core\License::getSetting('license_key', ''));
            $remoteUrl = trim((string)\Hublog\Core\License::getSetting('license_remote_url', ''));
            $pubPem = trim((string)\Hublog\Core\License::getSetting('license_remote_pubkey', ''));
            if ($bodyHash === '') $precheck[] = '合同 body_hash 为空（数据异常）';
            if (!is_array($body)) $precheck[] = '合同正文 JSON 解析失败';
            if ($licenseKey === '') $precheck[] = '未配置授权码 license_key';
            if ($remoteUrl === '') $precheck[] = '未配置远程地址 license_remote_url';
            if ($pubPem === '') $precheck[] = '未配置验签公钥 license_remote_pubkey';
            if ($remoteUrl !== '') {
                $chk = \Hublog\Core\Security::validateOutboundUrl(
                    rtrim($remoteUrl, '/') . '/remote_verify.php',
                    ['allowHttp' => true]
                );
                if (empty($chk['ok'])) {
                    $precheck[] = '远程地址校验未通过：' . (string)($chk['reason'] ?? '未知原因');
                }
            }
            if (!empty($precheck)) {
                return Response::error(
                    '同步预检未通过：' . implode('；', $precheck),
                    500,
                    ['contract_no' => $contractNo, 'problems' => $precheck]
                );
            }

            $ok = \Hublog\Core\ContractSyncService::syncOne($contract);
            $fresh = \Hublog\Core\ContractRepository::findByContractNo($contractNo) ?: $contract;
            $syncStatus = (string)($fresh['sync_status'] ?? 'pending');
            if (!$ok) {
                return Response::error(
                    '同步未成功（预检通过，通常是远程端验签失败或网络不通）。远程地址：' . $remoteUrl,
                    500,
                    ['contract_no' => $contractNo, 'sync_status' => $syncStatus]
                );
            }
            return Response::success([
                'contract_no'  => $contractNo,
                'sync_status'  => $syncStatus,
                'message'      => '同步成功，合同已归档',
            ]);
        } catch (\Throwable $e) {
            return Response::error('同步失败: ' . $e->getMessage(), 500);
        }
    }

    /**
     * 签名图像（需管理员，校验路径白名单 + hash 一致）。
     */
    public function licenseContractSignature(Request $request): Response
    {
        $this->requireAdmin($request);
        $contractNo = $request->getString('contract_no');
        if ($contractNo === '') {
            return Response::error('合同编号不能为空', 400);
        }
        $contract = \Hublog\Core\ContractRepository::findByContractNo($contractNo);
        if ($contract === null) {
            return Response::error('合同不存在', 404);
        }
        $body = json_decode((string)($contract['body_json'] ?? '{}'), true);
        $path = (string)($body['signature_image_path'] ?? '');
        $hash = (string)($body['signature_image_hash'] ?? '');
        $file = \Hublog\Core\ContractService::signatureFile($path, $hash);
        if ($file === null) {
            return Response::error('签名图像不存在或校验失败', 404);
        }
        // 直接输出 PNG 二进制（绕过 Response::toJson）
        header('Content-Type: image/png');
        header('Cache-Control: private, max-age=3600');
        readfile($file);
        exit;
    }
}
