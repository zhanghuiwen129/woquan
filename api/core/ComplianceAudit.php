<?php
/**
 * 合规处置留痕（唯一权威）——公安部令第176号第七条第（八）（十一）项
 *
 * 复用后台统一审计表 admin_audit_logs，用 action 前缀区分两类法定场景：
 *   - compliance.illegal_info  ：违法信息「发现—处置—上报」闭环留痕（对应第（八）项）；
 *   - compliance.assist_export ：公安机关协查数据导出的受理/审批/执行/交付留痕（对应第（十一）项）。
 *
 * 设计要点：
 *   - 不新增表、不新增迁移：admin_audit_logs 已是现成且被检查认可的审计载体；
 *   - detail 用 JSON 记录法定要素（来源/依据/经办/范围/条数/交付时间），便于检查时逐项出示；
 *   - 全部写操作包 try/catch：留痕失败不阻断处置/导出主流程。
 */
declare(strict_types=1);

namespace Hublog\Core;

final class ComplianceAudit
{
    public const ACTION_ILLEGAL = 'compliance.illegal_info';
    public const ACTION_ASSIST  = 'compliance.assist_export';

    /**
     * 违法信息处置留痕。
     *
     * @param int    $adminId   处置经办管理员ID
     * @param string $source    发现来源：report(user举报)/patrol(巡检)/superior(上级通报)/other
     * @param string $targetType 对象类型 post/comment/user/circle
     * @param int    $targetId  对象ID
     * @param string $action    处置动作 delete(删除)/offline(下架)/mute(禁言)/ban(封禁)/dismiss(驳回)
     * @param string $basis     处置依据（举报原因/敏感词命中/法规条款）
     * @param string $reportTo  上报去向（空=无需上报）
     */
    public static function recordIllegalInfo(
        int $adminId,
        string $source,
        string $targetType,
        int $targetId,
        string $action,
        string $basis = '',
        string $reportTo = '',
        string $ip = ''
    ): void {
        self::write(self::ACTION_ILLEGAL, $adminId, $targetType, (string)$targetId, [
            'source'    => self::enum($source, ['report', 'patrol', 'superior', 'other'], 'other'),
            'action'    => self::enum($action, ['delete', 'offline', 'mute', 'ban', 'dismiss', 'restore'], 'offline'),
            'basis'     => mb_substr($basis, 0, 255),
            'report_to' => mb_substr($reportTo, 0, 128),
            'stage'     => $reportTo !== '' ? 'reported' : 'disposed',
        ], $ip);
    }

    /**
     * 协查数据导出留痕：受理→审批→执行→交付四要素一次记全。
     *
     * @param string $caseNo     协查编号/请求来源
     * @param string $legalBasis 法律依据
     * @param int    $approverId 审批人管理员ID
     * @param string $scope      导出范围 users/posts/comments/all/chat
     * @param int    $rows       导出条数
     * @param string $deliverTo  交付对象/方式
     */
    public static function recordAssistExport(
        int $adminId,
        string $caseNo,
        string $legalBasis,
        int $approverId,
        string $scope,
        int $rows,
        string $deliverTo = '',
        string $ip = ''
    ): void {
        self::write(self::ACTION_ASSIST, $adminId, 'assist', mb_substr($caseNo, 0, 64), [
            'case_no'      => mb_substr($caseNo, 0, 64),
            'legal_basis'  => mb_substr($legalBasis, 0, 255),
            'approver_id'  => $approverId,
            'scope'        => mb_substr($scope, 0, 32),
            'rows'         => $rows,
            'deliver_to'   => mb_substr($deliverTo, 0, 128),
            'stage'        => 'delivered',
            'delivered_at' => date('Y-m-d H:i:s'),
        ], $ip);
    }

    private static function write(string $action, int $adminId, string $targetType, string $targetId, array $detail, string $ip): void
    {
        try {
            Database::insert('admin_audit_logs', [
                'admin_id'    => $adminId,
                'action'      => $action,
                'target_type' => mb_substr($targetType, 0, 30),
                'target_id'   => mb_substr($targetId, 0, 64),
                'detail'      => (string)json_encode($detail, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'ip'          => mb_substr($ip, 0, 45),
                'created_at'  => date('Y-m-d H:i:s'),
            ]);
        } catch (\Throwable $e) {
            // 合规留痕失败不阻断主流程
        }
    }

    private static function enum(string $val, array $allowed, string $default): string
    {
        return in_array($val, $allowed, true) ? $val : $default;
    }
}
