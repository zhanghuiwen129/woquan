<?php
/**
 * 导航收录申请服务
 *
 * 职责：提交、状态查询、审核（通过/驳回）、防滥用、站内通知。
 * 申请数据存独立表 plugin_nav_applications，通过后同步到站点表。
 */

declare(strict_types=1);

namespace Hublog\Plugin\daohangzhuti;

use Hublog\Core\Database;
use Hublog\Core\Helper;
use Hublog\Core\Request;

final class ApplicationService
{
    private const MAX_PER_IP_PER_HOUR = 5;
    private const MAX_PER_USER_PER_DAY = 10;

    /** 提交申请（游客可提交） */
    public static function submit(Request $request): array
    {
        $name = trim($request->getString('name'));
        $url = trim($request->getString('url'));
        if ($name === '' || mb_strlen($name) > 100 || !self::validUrl($url)) {
            throw new \RuntimeException('名称或网址不合法');
        }

        $user = \Hublog\Core\Auth::user($request);
        $userId = $user ? (int)$user['id'] : null;
        $ipHash = hash('sha256', $request->getIp() . '|' . date('Y-m-d H'));

        // 防滥用：先查同 IP 最近 1 小时提交数
        $ipCount = (int)Database::fetchColumn(
            'SELECT COUNT(*) FROM plugin_nav_applications WHERE ip_hash = ? AND created_at >= ?',
            [$ipHash, date('Y-m-d H:i:s', strtotime('-1 hour'))]
        );
        if ($ipCount >= self::MAX_PER_IP_PER_HOUR) {
            throw new \RuntimeException('提交过于频繁，请稍后再试');
        }
        if ($userId) {
            $userCount = (int)Database::fetchColumn(
                'SELECT COUNT(*) FROM plugin_nav_applications WHERE user_id = ? AND created_at >= ?',
                [$userId, date('Y-m-d H:i:s', strtotime('-1 day'))]
            );
            if ($userCount >= self::MAX_PER_USER_PER_DAY) {
                throw new \RuntimeException('今日提交申请已达上限');
            }
        }

        // 去重：站点表已收录，或申请表已有待审/通过的同网址
        $exists = Database::fetchOne('SELECT id FROM plugin_nav_sites WHERE url = ? LIMIT 1', [$url]);
        if ($exists) {
            throw new \RuntimeException('该网址已收录或正在等待审核');
        }
        $pending = Database::fetchOne(
            'SELECT id FROM plugin_nav_applications WHERE url = ? AND status IN (0,1) LIMIT 1',
            [$url]
        );
        if ($pending) {
            throw new \RuntimeException('该网址已提交过申请，请勿重复提交');
        }

        $now = Helper::now();
        $id = Database::insert('plugin_nav_applications', [
            'user_id' => $userId,
            'ip_hash' => $ipHash,
            'name' => mb_substr($name, 0, 100),
            'url' => $url,
            'category_id' => $request->getInt('category_id'),
            'description' => mb_substr(trim($request->getString('description')), 0, 2000),
            'best_for' => mb_substr(trim($request->getString('best_for')), 0, 2000),
            'not_for' => mb_substr(trim($request->getString('not_for')), 0, 2000),
            'price' => mb_substr(trim($request->getString('price')), 0, 100) ?: null,
            'free_tier' => mb_substr(trim($request->getString('free_tier')), 0, 100) ?: null,
            'status' => 0,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        return ['id' => (int)$id, 'message' => '提交成功，审核通过后展示'];
    }

    /** 状态查询：凭证 = 申请编号 + 提交网址；登录用户不传凭证时可列出自己的申请 */
    public static function status(Request $request): array
    {
        $user = \Hublog\Core\Auth::user($request);
        $id = $request->getInt('id');
        $url = trim($request->getString('url'));

        // 精确查询：编号 + 网址双凭证，天然防止遍历他人申请（两者都需知道）
        if ($id > 0 && $url !== '') {
            $row = Database::fetchOne(
                'SELECT id, name, url, status, reject_reason, created_at, reviewed_at FROM plugin_nav_applications WHERE id = ? AND url = ? LIMIT 1',
                [$id, $url]
            );
            if (!$row) {
                throw new \RuntimeException('编号或网址不匹配');
            }
            return ['list' => [self::formatRow($row)]];
        }

        // 登录用户不带凭证：列出自己名下的申请
        if ($user) {
            $rows = Database::fetchAll(
                'SELECT id, name, url, status, reject_reason, created_at, reviewed_at FROM plugin_nav_applications WHERE user_id = ? ORDER BY id DESC LIMIT 50',
                [(int)$user['id']]
            );
            return ['list' => array_map([self::class, 'formatRow'], $rows)];
        }

        throw new \RuntimeException('请提供申请编号与提交网址');
    }

    /** 管理员列出申请，可按 status 过滤 */
    public static function adminList(Request $request): array
    {
        ['page' => $page, 'limit' => $limit, 'offset' => $offset] = $request->pagination(20, 100);
        $where = ['1 = 1'];
        $args = [];
        $status = $request->getInt('status', -1);
        if (in_array($status, [0, 1, 2], true)) {
            $where[] = 'status = ?';
            $args[] = $status;
        }
        $q = trim($request->getString('q'));
        if ($q !== '') {
            $where[] = "(name LIKE ? OR url LIKE ?)";
            $like = '%' . $q . '%';
            $args[] = $like;
            $args[] = $like;
        }
        $sqlWhere = implode(' AND ', $where);
        $total = (int)Database::fetchColumn(
            "SELECT COUNT(*) FROM plugin_nav_applications WHERE {$sqlWhere}",
            $args
        );
        $rows = Database::fetchAll(
            "SELECT * FROM plugin_nav_applications WHERE {$sqlWhere} ORDER BY id DESC LIMIT {$limit} OFFSET {$offset}",
            $args
        );
        return [
            'list' => array_map([self::class, 'formatRow'], $rows),
            'pagination' => ['page' => $page, 'limit' => $limit, 'total' => $total],
        ];
    }

    /** 审核：通过或驳回 */
    public static function review(Request $request): array
    {
        $id = $request->getInt('id');
        $action = $request->getString('action'); // approve | reject
        $reason = mb_substr(trim($request->getString('reason')), 0, 500);
        if ($id <= 0 || !in_array($action, ['approve', 'reject'], true)) {
            throw new \RuntimeException('参数错误');
        }
        if ($action === 'reject' && $reason === '') {
            throw new \RuntimeException('请填写驳回原因');
        }

        $app = Database::fetchOne('SELECT * FROM plugin_nav_applications WHERE id = ? LIMIT 1', [$id]);
        if (!$app) {
            throw new \RuntimeException('申请不存在');
        }
        if ((int)$app['status'] !== 0) {
            throw new \RuntimeException('该申请已处理');
        }

        $admin = \Hublog\Core\Auth::user($request);
        $adminId = $admin ? (int)$admin['id'] : null;
        $now = Helper::now();

        if ($action === 'reject') {
            Database::update('plugin_nav_applications', [
                'status' => 2,
                'reject_reason' => $reason,
                'reviewed_by' => $adminId,
                'reviewed_at' => $now,
                'updated_at' => $now,
            ], 'id = ?', [$id]);
            self::notify($app, 'rejected', $reason, $adminId);
            return ['id' => $id, 'status' => 2, 'message' => '已驳回'];
        }

        // 通过：同步到站点表；若网址已被占用则给出明确提示
        $existing = Database::fetchOne('SELECT id FROM plugin_nav_sites WHERE url = ? LIMIT 1', [$app['url']]);
        if ($existing) {
            throw new \RuntimeException('该网址已存在于站点库，无法重复上架');
        }
        $siteId = Database::insert('plugin_nav_sites', [
            'category_id' => (int)$app['category_id'],
            'name' => $app['name'],
            'url' => $app['url'],
            'description' => $app['description'],
            'best_for' => $app['best_for'],
            'not_for' => $app['not_for'],
            'price' => $app['price'],
            'free_tier' => $app['free_tier'],
            'sort_order' => 0,
            'status' => 1,
            'clicks' => 0,
            'applicant_id' => $app['user_id'],
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        Database::update('plugin_nav_applications', [
            'status' => 1,
            'reviewed_by' => $adminId,
            'reviewed_at' => $now,
            'site_id' => $siteId,
            'updated_at' => $now,
        ], 'id = ?', [$id]);
        self::notify($app, 'approved', '', $adminId);
        return ['id' => $id, 'status' => 1, 'site_id' => $siteId, 'message' => '已通过并上架'];
    }

    /** 站内通知：仅登录用户可收；游客提交时无账号，跳过 */
    private static function notify(array $app, string $result, string $reason, ?int $adminId): void
    {
        $userId = (int)($app['user_id'] ?? 0);
        if ($userId <= 0) {
            return;
        }
        $content = $result === 'approved'
            ? '您提交的导航收录申请「' . mb_substr($app['name'], 0, 30) . '」已通过并上架。'
            : '您提交的导航收录申请「' . mb_substr($app['name'], 0, 30) . '」未通过：' . mb_substr($reason, 0, 100);
        // sender_id 有外键约束指向 users.id，用审核人ID；无审核人时回退给收件人本人
        $senderId = $adminId && $adminId > 0 ? $adminId : $userId;
        Database::insert('notifications', [
            'user_id' => $userId,
            'sender_id' => $senderId,
            'type' => 'system',
            'content' => $content,
            'is_read' => 0,
            'created_at' => Helper::now(),
        ]);
    }

    private static function formatRow(array $row): array
    {
        $status = (int)($row['status'] ?? 0);
        return [
            'id' => (int)$row['id'],
            'name' => $row['name'],
            'url' => $row['url'],
            'category_id' => (int)($row['category_id'] ?? 0),
            'status' => $status,
            'status_text' => ['待审核', '已通过', '已驳回'][$status] ?? '未知',
            'reject_reason' => $row['reject_reason'] ?? null,
            'created_at' => $row['created_at'] ?? null,
            'reviewed_at' => $row['reviewed_at'] ?? null,
        ];
    }

    private static function validUrl(string $url): bool
    {
        if ($url === '' || mb_strlen($url) > 500) {
            return false;
        }
        $parts = parse_url($url);
        return $parts !== false
            && in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)
            && !empty($parts['host']);
    }
}
