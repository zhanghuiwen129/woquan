<?php
declare(strict_types=1);
/**
 * Hublog 成长经验发放服务（V111）
 *
 * 职责：把「用户做了某行为」转成「加经验 + 写流水 + 刷新等级」，并保证：
 *   1. 幂等：同一 (user,event,biz_id) 只发一次（唯一键 + 先查后写双保险）；
 *   2. 日限原子：exp_quotas 原子扣减，超限即拒，并发不超发；
 *   3. 总量上限：按累计流水次数校验 total_limit；
 *   4. 回滚：revoke 记负流水，经验只增不减的语义被「正常只增、撤销可负」替代；
 *   5. 发完触发等级刷新（读时现算为准，这里写时刷新是性能优化）。
 *
 * 调用约定：
 *   ExpService::grant($userId, 'post', $postId)          // 内容类：biz_id=内容ID，天然幂等
 *   ExpService::grant($userId, 'signin', (int)date('Ymd')) // 签到类：biz_id=当日，跨天可再发，日限另挡
 *   ExpService::grant($userId, 'like_received', $postId)   // 获赞：biz_id=被赞内容ID（一人一帖只计一次）
 */
namespace Hublog\Core;

class ExpService
{
    /** grant 结果 */
    public const SKIP_DISABLED = 'disabled';
    public const SKIP_DUP = 'duplicate';
    public const SKIP_DAILY = 'daily_limit';
    public const SKIP_TOTAL = 'total_limit';
    public const OK = 'granted';

    /** 站点时区下的统计日期（Y-m-d） */
    private static function statDate(): string
    {
        return date('Y-m-d');
    }

    /**
     * 发放经验。返回 ['ok'=>bool, 'status'=>string, 'exp'=>int, 'delta'=>int]
     * 任何异常都吞掉并记日志 —— 经验是激励机制，绝不能因为发经验失败阻断主业务（发帖/签到）。
     */
    public static function grant(int $userId, string $event, int $bizId = 0, string $remark = ''): array
    {
        $result = ['ok' => false, 'status' => self::SKIP_DISABLED, 'exp' => 0, 'delta' => 0];
        if ($userId <= 0 || $event === '') {
            return $result;
        }
        try {
            $rule = ExpRepository::findRuleByEvent($event);
            if (!$rule || (int)$rule['status'] !== 1) {
                return $result;
            }
            $delta = (int)$rule['exp'];
            if ($delta === 0) {
                $result['status'] = self::SKIP_DISABLED;
                return $result;
            }

            // ① 幂等：同一 (user,event,biz) 只发一次
            if (ExpRepository::hasExpLog($userId, $event, $bizId)) {
                $result['status'] = self::SKIP_DUP;
                $result['exp'] = self::currentExp($userId);
                return $result;
            }

            $daily = (int)$rule['daily_limit'];
            $total = (int)$rule['total_limit'];

            // ② 日限原子扣减（delta>0 才占额度；负数回滚不占）
            if ($delta > 0 && $daily > 0) {
                if (!ExpRepository::consumeQuota($userId, $event, self::statDate(), 1, $daily)) {
                    $result['status'] = self::SKIP_DAILY;
                    $result['exp'] = self::currentExp($userId);
                    return $result;
                }
            }

            // ③ 总量上限
            if ($delta > 0 && $total > 0) {
                if (ExpRepository::countEventUsed($userId, $event) >= $total) {
                    $result['status'] = self::SKIP_TOTAL;
                    $result['exp'] = self::currentExp($userId);
                    return $result;
                }
            }

            // ④ 加经验 + 写流水
            $after = ExpRepository::addExp($userId, $delta);
            $logId = ExpRepository::insertExpLog(
                $userId, $delta, $event, $bizId, $after,
                $remark !== '' ? $remark : ((string)($rule['name'] ?? $event))
            );
            if ($logId === 0) {
                // 并发撞唯一键：撤销刚才加的经验，回退到发前值，避免重复发
                $before = $after - $delta;
                $after = ExpRepository::addExp($userId, -$delta);
                $result['status'] = self::SKIP_DUP;
                $result['exp'] = $after;
                return $result;
            }

            // ⑤ 写时刷新等级（异步/同步由调用方决定，这里同步做，成本很低）
            LevelService::refresh($userId);

            // ⑥ 异常增速告警（基线 4.2#11）：单次经验超阈值写服务端日志，供运营看板接入
            self::alertIfAbnormal($userId, $event, $delta);

            $result['ok'] = true;
            $result['status'] = self::OK;
            $result['delta'] = $delta;
            $result['exp'] = $after;
            return $result;
        } catch (\Throwable $e) {
            Logger::error('[Hublog ExpService] grant 失败 user=' . $userId . ' event=' . $event . ': ' . $e->getMessage());
            return $result;
        }
    }

    /**
     * 撤销经验（删帖/违规/退款回滚）。记一条负流水；用 biz_id 负数区分区分于正向。
     * 幂等：同一 (user, revoke_event, biz_id) 只撤一次。
     */
    public static function revoke(int $userId, string $event, int $bizId, string $reason = ''): array
    {
        $result = ['ok' => false, 'status' => self::SKIP_DUP, 'exp' => 0, 'delta' => 0];
        if ($userId <= 0 || $event === '') {
            return $result;
        }
        try {
            $rule = ExpRepository::findRuleByEvent($event);
            $amount = $rule ? (int)$rule['exp'] : 0;
            if ($amount <= 0) {
                return $result;
            }
            $revokeEvent = 'revoke_' . $event;
            $after = ExpRepository::addExp($userId, -$amount);
            $logId = ExpRepository::insertExpLog(
                $userId, -$amount, $revokeEvent, $bizId, $after,
                $reason !== '' ? $reason : '经验回滚：' . $event
            );
            if ($logId === 0) {
                ExpRepository::addExp($userId, $amount); // 回退
                return $result;
            }
            LevelService::refresh($userId);
            $result['ok'] = true;
            $result['status'] = self::OK;
            $result['delta'] = -$amount;
            $result['exp'] = $after;
            return $result;
        } catch (\Throwable $e) {
            Logger::error('[Hublog ExpService] revoke 失败 user=' . $userId . ' event=' . $event . ': ' . $e->getMessage());
            return $result;
        }
    }

    /**
     * 异常增速告警：单次经验超过后台阈值时写 Logger。
     * 配置读一次缓存 5 分钟，零配置默认关闭，不影响正常发放路径。
     */
    private static function alertIfAbnormal(int $userId, string $event, int $delta): void
    {
        if ($delta <= 0) return;
        try {
            $cfg = Cache::remember('exp_alert_config', function () {
                $rows = SettingsRepository::fetchKeyValueRows();
                $kv = [];
                foreach ($rows as $r) $kv[$r['key']] = $r['value'];
                return [
                    'enabled'   => (($kv['exp_alert_enabled'] ?? '0') === '1'),
                    'threshold' => max(0, (int)($kv['exp_alert_threshold'] ?? 0)),
                ];
            }, 300);
            if (!empty($cfg['enabled']) && $cfg['threshold'] > 0 && $delta >= $cfg['threshold']) {
                Logger::warning(sprintf(
                    '[Hublog exp alert] user=%d event=%s delta=%d threshold=%d',
                    $userId, $event, $delta, $cfg['threshold']
                ));
            }
        } catch (\Throwable $e) {
            // 告警失败不影响经验发放
        }
    }

    private static function currentExp(int $userId): int
    {
        $row = ExpRepository::userState($userId);
        return $row ? (int)$row['exp'] : 0;
    }
}
