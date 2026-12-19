<?php
declare(strict_types=1);
/**
 * Hublog 经验埋点门面（V111）
 *
 * 给各控制器一行式调用，集中处理「行为 → 经验」的映射与幂等 biz_id 约定。
 * 所有方法内部吞异常 —— 经验是激励机制，绝不能阻断发帖/评论/点赞等主业务。
 *
 * 幂等 biz_id 约定：
 *   - 内容类（发帖/评论）：biz_id = 内容 ID，天然一人一内容只计一次；
 *   - 获赞类：biz_id = 被赞内容 ID（获赞者维度，同一内容只给作者计一次）；
 *   - 签到：biz_id = 当日 YYYYMMDD，跨天可再发，日限另挡；
 *   - 关注：biz_id = 被关注者 ID（关注同一个人只计一次）。
 */
namespace Hublog\Core;

class ExpHooks
{
    /** 发帖成功后调用 */
    public static function onPostCreated(int $userId, int $postId): void
    {
        self::safeGrant($userId, 'post', $postId);
    }

    /** 发表评论成功后调用 */
    public static function onCommentCreated(int $userId, int $commentId): void
    {
        self::safeGrant($userId, 'comment', $commentId);
    }

    /** 帖子被点赞：给作者加经验（不是给点赞者） */
    public static function onPostLiked(int $authorId, int $postId, int $likerId): void
    {
        if ($authorId > 0 && $authorId !== $likerId) {
            self::safeGrant($authorId, 'like_received', $postId);
        }
    }

    /** 关注成功：给关注者加经验 */
    public static function onFollow(int $userId, int $targetId): void
    {
        self::safeGrant($userId, 'join_circle', $targetId); // 复用「加入圈子/关注」规则
    }

    /** 签到成功后调用 */
    public static function onSignin(int $userId, string $date): void
    {
        self::safeGrant($userId, 'signin', (int)date('Ymd', strtotime($date)));
    }

    /** 内容被设精华：给作者加经验（biz_id=内容ID，取消再设不重复计） */
    public static function onPostFeatured(int $authorId, int $postId): void
    {
        if ($authorId > 0) {
            self::safeGrant($authorId, 'featured', $postId);
        }
    }

    /** 问答回答被采纳：给答主加经验（biz_id=回答ID） */
    public static function onAnswerAdopted(int $answerUserId, int $answerId): void
    {
        if ($answerUserId > 0) {
            self::safeGrant($answerUserId, 'adopt', $answerId);
        }
    }

    /** 购买付费内容：给读者加经验（biz_id=内容订单ID，退款时按同一 biz_id 冲回） */
    public static function onContentPurchased(int $userId, int $orderId): void
    {
        self::safeGrant($userId, 'content_purchase', $orderId);
    }

    /** 积分变动后刷新等级（写时刷新的补充入口，读时现算为准） */
    public static function onPointsChanged(int $userId): void
    {
        self::refreshLevelSafe($userId);
    }

    /** 余额变动后刷新等级（分散扣减点的写时刷新补充入口） */
    public static function onBalanceChanged(int $userId): void
    {
        self::refreshLevelSafe($userId);
    }

    private static function refreshLevelSafe(int $userId): void
    {
        try {
            if (class_exists(LevelService::class)) {
                LevelService::refresh($userId);
            }
        } catch (\Throwable $e) {
            // 等级刷新是激励层的附加动作，绝不影响积分/余额入账
        }
    }

    private static function safeGrant(int $userId, string $event, int $bizId): void
    {
        try {
            ExpService::grant($userId, $event, $bizId);
        } catch (\Throwable $e) {
            // 经验发放失败不影响主业务
        }
    }
}
