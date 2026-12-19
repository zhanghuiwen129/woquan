<?php
/**
 * 手动打款通道（默认、恒可用）。
 *
 * 源码只登记「已线下打款」事实，真实出款由站长在通道侧完成——这是本项目一贯的责任边界。
 * 适配层统一接口后，手动通道与在线通道走同一条审核/留痕链路。
 */
declare(strict_types=1);

namespace Hublog\Core;

final class WithdrawChannelManual implements WithdrawChannelInterface
{
    public function name(): string { return 'manual'; }
    public function label(): string { return '手动打款（站长线下转账）'; }

    public function readiness(array $settings): array
    {
        return ['ready' => true, 'missing' => []];
    }

    public function transfer(array $ctx): array
    {
        // 单号由审核员在后台登记，适配层不代填，避免伪造通道流水
        return [
            'ok' => true,
            'error' => '',
            'out_bill_no' => trim((string)($ctx['manual_bill_no'] ?? '')),
            'status' => 'manual',
            'response' => ['mode' => 'offline', 'request_no' => (string)($ctx['request_no'] ?? '')],
        ];
    }

    public function query(array $ctx): array
    {
        return ['ok' => true, 'error' => '', 'status' => 'manual', 'response' => ['mode' => 'offline']];
    }
}
