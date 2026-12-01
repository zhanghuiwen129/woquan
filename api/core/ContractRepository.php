<?php
/**
 * Hublog 授权电子合同仓储（V107）
 *
 * 唯一数据源：license_contracts 表。所有读写集中在此，
 * 避免继续撑大 License/AdminLicenseController 等已有大文件。
 *
 * 幂等：uk_license_jti 保证同一授权实例同一 jti 至多一份合同；
 *       uk_contract_no 保证合同号全局唯一。
 */

declare(strict_types=1);

namespace Hublog\Core;

final class ContractRepository
{
    /** 按 license_id + jti 查合同（幂等判定用） */
    public static function findByLicenseAndJti(int $licenseId, string $jti): ?array
    {
        $rows = Database::fetchAll(
            'SELECT * FROM `license_contracts` WHERE `license_id` = ? AND `jti` = ? AND `deleted_at` IS NULL LIMIT 1',
            [$licenseId, $jti]
        );
        return $rows[0] ?? null;
    }

    /** 按合同号查 */
    public static function findByContractNo(string $contractNo): ?array
    {
        $rows = Database::fetchAll(
            'SELECT * FROM `license_contracts` WHERE `contract_no` = ? AND `deleted_at` IS NULL LIMIT 1',
            [$contractNo]
        );
        return $rows[0] ?? null;
    }

    /** 按 id 查 */
    public static function findById(int $id): ?array
    {
        $rows = Database::fetchAll(
            'SELECT * FROM `license_contracts` WHERE `id` = ? AND `deleted_at` IS NULL LIMIT 1',
            [$id]
        );
        return $rows[0] ?? null;
    }

    /**
     * 插入草稿合同。唯一键冲突时返回既有记录（幂等）。
     *
     * @param array<string,mixed> $data
     * @return array{ok:bool,id:int,existing:?array,error:string}
     */
    public static function insertDraft(array $data): array
    {
        try {
            $id = Database::insert('license_contracts', [
                'license_id'      => (int)($data['license_id'] ?? 0),
                'jti'             => (string)($data['jti'] ?? ''),
                'contract_no'     => (string)($data['contract_no'] ?? ''),
                'template_version'=> (string)($data['template_version'] ?? ContractService::TEMPLATE_VERSION),
                'status'          => 'draft',
                'sync_status'     => 'pending',
                'body_json'       => (string)($data['body_json'] ?? '{}'),
                'body_hash'       => (string)($data['body_hash'] ?? ''),
                'signer_name'     => (string)($data['signer_name'] ?? ''),
                'signer_email'    => $data['signer_email'] ?? null,
                'signer_ip'       => $data['signer_ip'] ?? null,
                'signer_ua'       => $data['signer_ua'] ?? null,
                'signed_at'       => (string)($data['signed_at'] ?? date('Y-m-d H:i:s')),
            ]);
            return ['ok' => true, 'id' => $id, 'existing' => null, 'error' => ''];
        } catch (\Throwable $e) {
            // 唯一键冲突 → 视为幂等，返回既有记录
            if (stripos($e->getMessage(), 'Duplicate') !== false
                || stripos($e->getMessage(), '1062') !== false) {
                $existing = self::findByLicenseAndJti(
                    (int)($data['license_id'] ?? 0),
                    (string)($data['jti'] ?? '')
                );
                if ($existing !== null) {
                    return ['ok' => true, 'id' => (int)$existing['id'], 'existing' => $existing, 'error' => ''];
                }
            }
            return ['ok' => false, 'id' => 0, 'existing' => null, 'error' => $e->getMessage()];
        }
    }

    /** 标记生效 */
    public static function markEffective(int $id): void
    {
        Database::update('license_contracts', ['status' => 'effective'], '`id` = ?', [$id]);
    }

    /** 标记已归档（含 RSA 回执） */
    public static function markArchived(int $id, string $receipt): void
    {
        Database::update('license_contracts', [
            'sync_status'  => 'archived',
            'receipt'      => $receipt,
            'last_sync_at' => date('Y-m-d H:i:s'),
        ], '`id` = ?', [$id]);
    }

    /** 标记同步失败（累计重试次数，供告警用） */
    public static function markSyncFailed(int $id): void
    {
        Database::update('license_contracts', [
            'last_sync_at'     => date('Y-m-d H:i:s'),
            'sync_retry_count' => (int)(Database::fetchColumn(
                'SELECT `sync_retry_count` FROM `license_contracts` WHERE `id` = ?',
                [$id]
            ) ?: 0) + 1,
        ], '`id` = ?', [$id]);
    }

    /** 作废合同（软删标记由 status 表达，不物理删） */
    public static function markVoid(int $id): void
    {
        Database::update('license_contracts', ['status' => 'void'], '`id` = ?', [$id]);
    }

    /** 列出待归档合同（心跳补偿用） */
    public static function listPending(): array
    {
        return Database::fetchAll(
            'SELECT * FROM `license_contracts`
             WHERE `status` = \'effective\' AND `sync_status` = \'pending\' AND `deleted_at` IS NULL
             ORDER BY `signed_at` ASC LIMIT 50'
        );
    }

    /** 列出某授权的合同历史（后台展示用） */
    public static function listByLicense(int $licenseId): array
    {
        return Database::fetchAll(
            'SELECT `id`,`jti`,`contract_no`,`template_version`,`status`,`sync_status`,
                    `signer_name`,`signed_at`,`body_hash`,`body_json`,`sync_retry_count`
             FROM `license_contracts` WHERE `license_id` = ? AND `deleted_at` IS NULL
             ORDER BY `signed_at` DESC LIMIT 50',
            [$licenseId]
        );
    }
}
