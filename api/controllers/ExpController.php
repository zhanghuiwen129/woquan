<?php
declare(strict_types=1);
/**
 * Hublog 用户侧成长等级 / 经验接口（V111）
 *
 *   GET /api/exp/profile  —— 我的等级全景（等级/经验/进度/下一级）
 *   GET /api/exp/logs     —— 我的经验流水（分页）
 *   GET /api/exp/level-logs —— 我的升降级历史
 */
namespace Hublog\Controllers;

use Hublog\Core\BaseController;
use Hublog\Core\Request;
use Hublog\Core\Response;
use Hublog\Core\ExpRepository;
use Hublog\Core\LevelService;

class ExpController extends BaseController
{
    /** 我的等级全景 */
    public function profile(Request $request): Response
    {
        $user = $this->requireUser($request);
        return Response::success(LevelService::profile((int)$user['id']), '获取成功');
    }

    /** 我的经验流水 */
    public function logs(Request $request): Response
    {
        $user = $this->requireUser($request);
        $page = max(1, $request->getInt('page', 1));
        $limit = min(50, max(1, $request->getInt('limit', 20)));
        $offset = ($page - 1) * $limit;
        $userId = (int)$user['id'];
        $list = ExpRepository::expLogs($userId, $offset, $limit);
        $total = ExpRepository::countExpLogs($userId);
        return Response::success([
            'list' => $list,
            'pagination' => [
                'page' => $page, 'limit' => $limit, 'total' => $total,
                'pages' => max(1, (int)ceil($total / $limit)),
            ],
        ], '获取成功');
    }

    /** 我的升降级历史 */
    public function levelLogs(Request $request): Response
    {
        $user = $this->requireUser($request);
        $list = ExpRepository::levelLogs((int)$user['id'], 50);
        return Response::success(['list' => $list], '获取成功');
    }

    /** 全部等级配置（公开展示用：仅必要的展示字段，隐藏私有门槛） */
    public function levels(Request $request): Response
    {
        $levels = LevelService::levels();
        $out = [];
        foreach ($levels as $lv) {
            $row = [
                'level' => (int)$lv['level'],
                'name' => $lv['name'],
                'exp_required' => (int)$lv['exp_required'],
                'points_required' => (int)$lv['points_required'],
            ];
            if (!empty($lv['public_balance'])) {
                $row['balance_required'] = (float)$lv['balance_required'];
            }
            $out[] = $row;
        }
        return Response::success(['list' => $out], '获取成功');
    }
}
