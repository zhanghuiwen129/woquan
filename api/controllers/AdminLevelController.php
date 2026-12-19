<?php
declare(strict_types=1);
/**
 * Hublog 后台成长等级 / 经验管理（V111）
 *
 * 策略全部后台可配；源码只保证能力齐全。
 *   GET    /api/admin/levels          等级配置列表
 *   POST   /api/admin/level-save      新增/修改等级（改阈值后需 rebuild）
 *   POST   /api/admin/level-delete    删除等级
 *   GET    /api/admin/exp-rules       经验规则列表
 *   POST   /api/admin/exp-rule-save   新增/修改经验规则
 *   POST   /api/admin/exp-rule-delete 删除经验规则
 *   GET    /api/admin/exp-logs        经验流水（筛选）
 *   GET    /api/admin/exp-users       用户等级一览
 *   POST   /api/admin/exp-level-set   后台调整用户等级
 *   POST   /api/admin/exp-lock        锁定/解锁用户等级
 *   POST   /api/admin/exp-rebuild     全量重算等级（配置变更后审计执行）
 */
namespace Hublog\Controllers;

use Hublog\Controllers\AdminController;
use Hublog\Core\Request;
use Hublog\Core\Response;
use Hublog\Core\ExpRepository;
use Hublog\Core\LevelService;
use Hublog\Core\LevelDefaults;
use Hublog\Core\Database;

class AdminLevelController extends AdminController
{
    public function levels(Request $request): Response
    {
        $this->requireAdmin($request);
        return Response::success(ExpRepository::allLevels(false), '获取成功');
    }

    public function levelSave(Request $request): Response
    {
        $this->requireAdmin($request);
        $id = $request->getInt('id');
        $level = max(1, min(100, $request->getInt('level')));
        $name = trim((string)$request->getString('name'));
        $expNeed = max(0, $request->getInt('exp_required'));
        $ptsNeed = max(0, $request->getInt('points_required'));
        $balNeed = max(0, (float)$request->getString('balance_required'));
        $badgeId = max(0, $request->getInt('reward_badge_id'));
        $protect = max(0, $request->getInt('protect_days'));
        $buffer = max(0, $request->getInt('degrade_buffer_days'));
        $floor = max(1, min(100, $request->getInt('no_degrade_below')));
        $publicBal = (int)$request->getString('public_balance') === 1 ? 1 : 0;
        $status = (int)$request->getString('status') === 1 ? 1 : 0;
        $perks = trim((string)$request->getString('perks_json'));

        if ($level < 1) {
            return Response::error('等级序号不合法', 400);
        }
        if ($perks !== '' && json_decode($perks, true) === null) {
            return Response::error('权益配置不是合法 JSON', 400);
        }
        // 等级唯一校验
        $dup = Database::fetchColumn("SELECT id FROM user_levels WHERE level = ?" . ($id > 0 ? " AND id <> ?" : "") . " LIMIT 1",
            $id > 0 ? [$level, $id] : [$level]);
        if ($dup) {
            return Response::error('该等级序号已存在', 400);
        }
        // 基线 4.2#8：阈值校验——Lv1 门槛必须为 0，经验阈值单调递增。
        if ($level === 1 && ($expNeed > 0 || $ptsNeed > 0 || $balNeed > 0)) {
            return Response::error('Lv1 的门槛必须全为 0（保证新用户有起步等级）', 400);
        }
        $allLevels = ExpRepository::allLevels(false);
        foreach ($allLevels as $lv) {
            if ((int)$lv['id'] === $id) continue;
            if ((int)$lv['level'] < $level && (int)$lv['exp_required'] >= $expNeed) {
                return Response::error('经验门槛必须随等级递增（低等级的经验门槛不能 ≥ 本级）', 400);
            }
            if ((int)$lv['level'] > $level && (int)$lv['exp_required'] <= $expNeed) {
                return Response::error('经验门槛必须随等级递增（高等级的经验门槛不能 ≤ 本级）', 400);
            }
        }

        $data = [
            'level' => $level, 'name' => $name,
            'exp_required' => $expNeed, 'points_required' => $ptsNeed, 'balance_required' => $balNeed,
            'reward_badge_id' => $badgeId, 'perks_json' => $perks,
            'protect_days' => $protect, 'degrade_buffer_days' => $buffer,
            'no_degrade_below' => $floor, 'public_balance' => $publicBal, 'status' => $status,
            // V114：默认模板一经人工改写即视为自定义，避免后台仍标「系统默认」误导后来者。
            'is_default' => 0,
        ];
        ExpRepository::saveLevel($data, $id);
        LevelService::clearCache();
        $this->afterConfigChange($request, 'level.save', '等级 #' . $level, '保存等级阈值/门槛');
        return Response::success(null, '已保存（已自动触发等级重算）');
    }

    public function levelDelete(Request $request): Response
    {
        $this->requireAdmin($request);
        $id = $request->getInt('id');
        if ($id <= 0) {
            return Response::error('参数错误', 400);
        }
        ExpRepository::deleteLevel($id);
        LevelService::clearCache();
        $this->afterConfigChange($request, 'level.delete', '等级 #' . $id, '删除等级');
        return Response::success(null, '已删除（已自动触发等级重算）');
    }

    /**
     * V114：源码内置默认六级模板，供后台查看/借鉴。
     * 同时下发当前配置，前端可标出「被改过的默认等级」。
     */
    public function levelsDefaults(Request $request): Response
    {
        $this->requireAdmin($request);
        return Response::success([
            'guide' => LevelDefaults::guide(),
            'levels' => LevelDefaults::rows(),
            'current' => ExpRepository::allLevels(false),
        ], '获取成功');
    }

    /** V114：一键恢复默认六级（覆盖 Lv1~Lv6，Lv7+ 不动），写审计并自动重算 */
    public function levelsDefaultsRestore(Request $request): Response
    {
        $this->requireAdmin($request);
        $written = LevelDefaults::restore();
        LevelService::clearCache();
        $this->afterConfigChange(
            $request,
            'level.defaults.restore',
            'Lv1~Lv' . LevelDefaults::MAX_LEVEL,
            "恢复源码默认等级模板，写入 {$written} 行"
        );
        return Response::success(['written' => $written], '已恢复默认六级（已自动触发等级重算）');
    }

    public function expRules(Request $request): Response
    {
        $this->requireAdmin($request);
        return Response::success(ExpRepository::allRules(), '获取成功');
    }

    public function expRuleSave(Request $request): Response
    {
        $this->requireAdmin($request);
        $id = $request->getInt('id');
        $event = strtolower(trim((string)$request->getString('event')));
        $name = trim((string)$request->getString('name'));
        $exp = (int)$request->getString('exp');
        $daily = max(0, $request->getInt('daily_limit'));
        $total = max(0, $request->getInt('total_limit'));
        $sort = max(0, $request->getInt('sort'));
        $status = (int)$request->getString('status') === 1 ? 1 : 0;

        if (!preg_match('/^[a-z0-9_]{1,50}$/', $event)) {
            return Response::error('行为标识只能含小写字母/数字/下划线', 400);
        }
        if ($name === '') {
            return Response::error('规则名称必填', 400);
        }
        if ($exp < -100000 || $exp > 100000) {
            return Response::error('经验值超出范围', 400);
        }
        $data = [
            'event' => $event, 'name' => $name, 'exp' => $exp,
            'daily_limit' => $daily, 'total_limit' => $total,
            'sort' => $sort, 'status' => $status,
        ];
        ExpRepository::saveRule($data, $id);
        return Response::success(null, '已保存');
    }

    public function expRuleDelete(Request $request): Response
    {
        $this->requireAdmin($request);
        $id = $request->getInt('id');
        if ($id <= 0) {
            return Response::error('参数错误', 400);
        }
        ExpRepository::deleteRule($id);
        return Response::success(null, '已删除');
    }

    public function expLogs(Request $request): Response
    {
        $this->requireAdmin($request);
        $page = max(1, $request->getInt('page', 1));
        $limit = min(100, max(1, $request->getInt('limit', 20)));
        $offset = ($page - 1) * $limit;
        $event = trim((string)$request->getString('event'));
        $userId = $request->getInt('user_id');
        $list = ExpRepository::adminExpLogs($event, $userId, $offset, $limit);
        $total = ExpRepository::countAdminExpLogs($event, $userId);
        return Response::success([
            'list' => $list,
            'pagination' => [
                'page' => $page, 'limit' => $limit, 'total' => $total,
                'pages' => max(1, (int)ceil($total / $limit)),
            ],
        ], '获取成功');
    }

    public function expUsers(Request $request): Response
    {
        $this->requireAdmin($request);
        $page = max(1, $request->getInt('page', 1));
        $limit = min(100, max(1, $request->getInt('limit', 20)));
        $offset = ($page - 1) * $limit;
        $keyword = trim((string)$request->getString('keyword'));
        $list = ExpRepository::adminUsersWithLevel($keyword, $offset, $limit);
        $total = ExpRepository::countAdminUsersWithLevel($keyword);
        return Response::success([
            'list' => $list,
            'pagination' => [
                'page' => $page, 'limit' => $limit, 'total' => $total,
                'pages' => max(1, (int)ceil($total / $limit)),
            ],
        ], '获取成功');
    }

    public function expLevelSet(Request $request): Response
    {
        $admin = $this->requireAdmin($request);
        $userId = $request->getInt('user_id');
        $level = max(1, min(100, $request->getInt('level')));
        $remark = trim((string)$request->getString('remark'));
        if ($userId <= 0) {
            return Response::error('用户 ID 必填', 400);
        }
        if (!LevelService::manualSet($userId, $level, (int)($admin['id'] ?? 0), $remark)) {
            return Response::error('用户不存在', 404);
        }
        return Response::success(null, '等级已调整');
    }

    public function expLock(Request $request): Response
    {
        $this->requireAdmin($request);
        $userId = $request->getInt('user_id');
        $locked = (int)$request->getString('locked') === 1 ? 1 : 0;
        if ($userId <= 0) {
            return Response::error('用户 ID 必填', 400);
        }
        \Hublog\Core\Database::update('users', ['level_locked' => $locked], 'id = ?', [$userId]);
        return Response::success(null, $locked ? '已锁定' : '已解锁');
    }

    /** 体验与运营配置键（与前端 levels.js 有一一对应） */
    private const OPS_KEYS = [
        'exp_gain_toast', 'exp_appeal_enabled', 'exp_appeal_contact',
        'exp_alert_enabled', 'exp_alert_threshold',
    ];

    /** GET/POST /api/admin/exp-settings —— 经验提示/申诉/告警配置 */
    public function expSettings(Request $request): Response
    {
        $this->requireAdmin($request);
        if ($request->getMethod() === 'GET') {
            $out = [];
            $rows = \Hublog\Core\SettingsRepository::fetchKeyValueRows();
            foreach ($rows as $row) {
                if (in_array($row['key'], self::OPS_KEYS, true)) {
                    $out[$row['key']] = $row['value'];
                }
            }
            return Response::success($out, '获取成功');
        }
        $data = $request->all();
        foreach (self::OPS_KEYS as $key) {
            if (!array_key_exists($key, $data)) continue;
            $val = $data[$key];
            if (in_array($key, ['exp_gain_toast', 'exp_appeal_enabled', 'exp_alert_enabled'], true)) {
                $val = (!empty($val) && $val !== '0' && $val !== 'false') ? '1' : '0';
            } elseif ($key === 'exp_alert_threshold') {
                $val = (string)max(0, (int)$val);
            } else {
                $val = mb_substr(trim((string)$val), 0, 200);
            }
            \Hublog\Core\SettingsRepository::upsert($key, $val, \Hublog\Core\Helper::now());
        }
        \Hublog\Core\Cache::delete('site_settings');
        return Response::success(null, '已保存');
    }

    public function expRebuild(Request $request): Response
    {
        $this->requireAdmin($request);
        $limit = max(0, $request->getInt('limit'));
        $result = LevelService::rebuildAll($limit);
        return Response::success($result, "重算完成：{$result['total']} 人，变更 {$result['changed']} 人");
    }

    /**
     * 配置变更收尾（基线 4.2#8）：写审计 + 自动触发全量重算。
     * 重算是激励层的附加动作，失败只记日志、不回滚配置保存。
     */
    private function afterConfigChange(Request $request, string $action, string $target, string $detail): void
    {
        $admin = $this->requireAdmin($request);
        try {
            Database::insert('admin_audit_logs', [
                'admin_id'    => (int)($admin['id'] ?? 0),
                'action'      => mb_substr($action, 0, 50),
                'target_type' => 'user_level',
                'target_id'   => mb_substr($target, 0, 64),
                'detail'      => mb_substr($detail, 0, 500),
                'ip'          => mb_substr($request->getIp(), 0, 45),
                'created_at'  => \Hublog\Core\Helper::now()
            ]);
        } catch (\Throwable $e) {
            \Hublog\Core\Logger::error('[Hublog level config audit] ' . $e->getMessage());
        }
        try {
            LevelService::rebuildAll(0);
        } catch (\Throwable $e) {
            \Hublog\Core\Logger::error('[Hublog level auto-rebuild] ' . $e->getMessage());
        }
    }
}
