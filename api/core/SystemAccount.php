<?php
/**
 * 系统账号统一判定。
 *
 * 内置三个账号只干系统事情，不与普通用户争夺任何榜单位置：
 *   - 管理员（role=admin，用户名由安装时决定）
 *   - AI 评论家（ai_assistant / AI评论家）
 *   - 系统通知（system_notice / 系统通知）
 *
 * 判定只依赖账号的 role/username/nickname，不依赖 id：历史库的默认 id 可能不是 1/2/3，
 * 且行为测试会用 1/2/3 造普通用户，按 id 排除会误伤。
 */
declare(strict_types=1);

namespace Hublog\Core;

final class SystemAccount
{
    public const USERNAMES = ['ai_assistant', 'system_notice'];
    public const NICKNAMES = ['AI评论家', '系统通知'];

    /** 直接查询 users 表时使用的 WHERE 片段；别名由调用方传入。 */
    public static function where(string $alias = 'u'): string
    {
        $a = preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $alias) ? $alias : 'u';
        $usernames = implode(', ', array_map(static fn(string $v): string => "'" . $v . "'", self::USERNAMES));
        $nicknames = implode(', ', array_map(static fn(string $v): string => "'" . $v . "'", self::NICKNAMES));
        return "(({$a}.role IS NULL OR {$a}.role <> 'admin')"
            . " AND ({$a}.username IS NULL OR {$a}.username NOT IN ({$usernames}))"
            . " AND ({$a}.nickname IS NULL OR {$a}.nickname NOT IN ({$nicknames})))";
    }

    /**
     * 只持有 posts.user_id 等外键列、当前查询未 JOIN users 时使用。
     * 用户行缺失时返回真（不误伤历史孤立数据），命中系统账号才排除。
     */
    public static function notExists(string $userColumn): string
    {
        $col = preg_match('/^[A-Za-z_][A-Za-z0-9_.]*$/', $userColumn) ? $userColumn : 'p.user_id';
        $usernames = implode(', ', array_map(static fn(string $v): string => "'" . $v . "'", self::USERNAMES));
        $nicknames = implode(', ', array_map(static fn(string $v): string => "'" . $v . "'", self::NICKNAMES));
        return "NOT EXISTS (SELECT 1 FROM users sa WHERE sa.id = {$col}"
            . " AND (sa.role = 'admin' OR sa.username IN ({$usernames})"
            . " OR sa.nickname IN ({$nicknames})))";
    }

    /** 内存数组判定，供后处理/守卫复用。 */
    public static function is(array $user): bool
    {
        if (($user['role'] ?? '') === 'admin') {
            return true;
        }
        return in_array((string)($user['username'] ?? ''), self::USERNAMES, true)
            || in_array((string)($user['nickname'] ?? ''), self::NICKNAMES, true);
    }
}
