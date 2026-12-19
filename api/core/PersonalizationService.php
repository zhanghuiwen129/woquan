<?php
/**
 * 个性化推荐开关的唯一权威（公安部令176号第七条第（九）项 / 《算法推荐管理规定》第十七条）
 *
 * 两级开关，任一关闭即停止个性化：
 *   1. 站点总开关 settings.personalized_recommend_enabled（默认 1，保持既有体验）；
 *   2. 用户开关 users.personalized_recommend（默认 1，用户可随时关闭）。
 *
 * 关闭后 PostFeedTrait 的 sort=recommend 退化为普通时间序，且不再计算兴趣标签 /
 * 相似用户，即"立即停止提供相关服务"，而不是只换一个排序展示。
 */
declare(strict_types=1);

namespace Hublog\Core;

final class PersonalizationService
{
    public const SETTING_KEY = 'personalized_recommend_enabled';

    /** 站点总开关：缺省开启；只有显式 '0' 才关闭，避免历史站点被误伤 */
    public static function globallyEnabled(): bool
    {
        $raw = SettingsRepository::get(self::SETTING_KEY, '1');
        return (string)$raw !== '0';
    }

    /**
     * 用户是否有效开启个性化。
     *
     * 传入的 $user 来自 Auth::user()（已含 personalized_recommend 列），优先直接读，
     * 避免热路径多一次查询；调用方手造的数组没有该列时回落到数据库。
     */
    public static function enabledFor(?array $user): bool
    {
        if (!self::globallyEnabled()) {
            return false;
        }
        if (!is_array($user) || (int)($user['id'] ?? 0) <= 0) {
            return false;
        }
        if (array_key_exists('personalized_recommend', $user)) {
            return (int)$user['personalized_recommend'] === 1;
        }
        try {
            $raw = Database::fetchColumn(
                'SELECT personalized_recommend FROM users WHERE id = ? LIMIT 1',
                [(int)$user['id']]
            );
        } catch (\Throwable $e) {
            // 极端环境（表未迁移）保守关闭个性化，fail-safe 而不是 fail-open
            return false;
        }
        return $raw !== false && $raw !== null && (int)$raw === 1;
    }
}
