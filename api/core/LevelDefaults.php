<?php
declare(strict_types=1);
/**
 * Hublog 成长等级 · 官方默认六级模板（V114）
 *
 * 用途：给站点部署者一套「开箱即用、可照抄」的等级样例。
 *   - 源码只提供默认策略，不代表推荐商业模式；部署者可在后台任意改写。
 *   - 等级与 VIP 是两条独立轴；这里只定义成长等级（users.level）。
 *   - perks_json 里的键是一期「权益预留」示例，当前只读展示，不产生实际权益。
 *     demote_badge_policy 例外：0 保留 / 1 冻结 / 2 撤销，降级时会被 LevelService 读取。
 *
 * 本类是五级默认配置的唯一真相源：
 *   - MigrationBatchC6 的初始 seed 调用 seedIfMissing()；
 *   - MigrationBatchC9（V114）升级老库时同样调用它，并收敛历史第 6 级；
 *   - 后台「查看默认模板 / 恢复默认六级」直接读取 rows() 与 restore()。
 */
namespace Hublog\Core;

final class LevelDefaults
{
    /** 默认最高等级。需要更多等级时由部署者在后台自行新增。 */
    public const MAX_LEVEL = 6;

    /**
     * 默认六级。门槛递增、Lv1 全 0，保证新用户一定能落在起步等级。
     * 每项字段名与 user_levels 列一一对应，便于后台表单直接照抄。
     */
    private const TEMPLATE = [
        1 => [
            'level' => 1, 'name' => '见习',
            'exp_required' => 0, 'points_required' => 0, 'balance_required' => 0,
            'reward_badge_id' => 0, 'protect_days' => 30, 'degrade_buffer_days' => 7,
            'no_degrade_below' => 1,
            'perks_json' => '{"demote_badge_policy":0,"unlock_circle":0,"discount_percent":0}',
        ],
        2 => [
            'level' => 2, 'name' => '进阶',
            'exp_required' => 100, 'points_required' => 0, 'balance_required' => 0,
            'reward_badge_id' => 0, 'protect_days' => 30, 'degrade_buffer_days' => 7,
            'no_degrade_below' => 1,
            'perks_json' => '{"demote_badge_policy":0,"unlock_circle":0,"discount_percent":0}',
        ],
        3 => [
            'level' => 3, 'name' => '骨干',
            'exp_required' => 300, 'points_required' => 500, 'balance_required' => 0,
            'reward_badge_id' => 0, 'protect_days' => 30, 'degrade_buffer_days' => 7,
            'no_degrade_below' => 1,
            'perks_json' => '{"demote_badge_policy":0,"unlock_circle":1,"discount_percent":0}',
        ],
        4 => [
            'level' => 4, 'name' => '精英',
            'exp_required' => 600, 'points_required' => 1000, 'balance_required' => 100,
            'reward_badge_id' => 0, 'protect_days' => 30, 'degrade_buffer_days' => 7,
            'no_degrade_below' => 2,
            'perks_json' => '{"demote_badge_policy":0,"unlock_circle":1,"discount_percent":5}',
        ],
        5 => [
            'level' => 5, 'name' => '领袖',
            'exp_required' => 1200, 'points_required' => 2500, 'balance_required' => 300,
            'reward_badge_id' => 0, 'protect_days' => 30, 'degrade_buffer_days' => 7,
            'no_degrade_below' => 2,
            'perks_json' => '{"demote_badge_policy":1,"unlock_circle":1,"discount_percent":10}',
        ],
        6 => [
            'level' => 6, 'name' => '元老',
            'exp_required' => 2500, 'points_required' => 5000, 'balance_required' => 800,
            'reward_badge_id' => 0, 'protect_days' => 30, 'degrade_buffer_days' => 7,
            'no_degrade_below' => 3,
            'perks_json' => '{"demote_badge_policy":2,"unlock_circle":1,"discount_percent":15}',
        ],
    ];

    /** 模板列表（按等级升序，返回副本，调用方改不脏常量） */
    public static function rows(): array
    {
        return array_values(self::TEMPLATE);
    }

    /**
     * 幂等补齐缺失的默认等级；已存在的等级一律不覆盖（尊重站点自定义）。
     * 新插入的行打 is_default=1，后台据此展示「系统默认」标记。
     * @return int 本次新插入的条数
     */
    public static function seedIfMissing(): int
    {
        $now = self::now();
        $inserted = 0;
        foreach (self::TEMPLATE as $row) {
            if (Database::fetchColumn("SELECT id FROM user_levels WHERE level = ? LIMIT 1", [$row['level']])) {
                continue;
            }
            $data = $row + [
                'level_locked' => 0, 'public_balance' => 0, 'status' => 1,
                'is_default' => 1, 'created_at' => $now, 'updated_at' => $now,
            ];
            try {
                Database::insert('user_levels', $data);
            } catch (\Throwable $e) {
                // 落后库可能在 V114 补列前跑到这段：退化为旧列集合，默认标记由 V114 补。
                unset($data['is_default']);
                Database::insert('user_levels', $data);
            }
            $inserted++;
        }
        return $inserted;
    }

    /**
     * 给老库已有的「同名同序号」等级补默认标记（V111 的旧 seed 没带 is_default）。
     * 只认名字完全一致的默认行；部署者改过名的等级视为自定义，不覆盖。
     * @return int 补标记的行数
     */
    public static function markSeededDefaults(): int
    {
        $marked = 0;
        foreach (self::TEMPLATE as $row) {
            $id = Database::fetchColumn(
                "SELECT id FROM user_levels WHERE level = ? AND name = ? LIMIT 1",
                [$row['level'], $row['name']]
            );
            if ($id && !Database::fetchColumn("SELECT is_default FROM user_levels WHERE id = ? LIMIT 1", [$id])) {
                Database::update('user_levels', ['is_default' => 1], 'id = ?', [$id]);
                $marked++;
            }
        }
        return $marked;
    }

    /**
     * 恢复默认六级：按等级覆盖 Lv1~Lv6 的配置（保留原行 id 与创建时间），
     * Lv7+ 自定义等级不动。覆盖后由调用方负责清缓存、审计与全量重算。
     * @return int 被写入（更新或新增）的行数
     */
    public static function restore(): int
    {
        $now = self::now();
        $written = 0;
        foreach (self::TEMPLATE as $row) {
            $id = Database::fetchColumn("SELECT id FROM user_levels WHERE level = ? LIMIT 1", [$row['level']]);
            $data = $row + [
                'level_locked' => 0, 'public_balance' => 0, 'status' => 1,
                'is_default' => 1, 'updated_at' => $now,
            ];
            if ($id) {
                try {
                    Database::update('user_levels', $data, 'id = ?', [$id]);
                } catch (\Throwable $e) {
                    $legacy = $data;
                    unset($legacy['is_default']);
                    Database::update('user_levels', $legacy, 'id = ?', [$id]);
                }
            } else {
                try {
                    Database::insert('user_levels', $data + ['created_at' => $now]);
                } catch (\Throwable $e) {
                    $legacy = $data;
                    unset($legacy['is_default']);
                    Database::insert('user_levels', $legacy + ['created_at' => $now]);
                }
            }
            $written++;
        }
        return $written;
    }

    /** 模板字段说明，供后台「查看默认模板」直接展示给部署者借鉴 */
    public static function guide(): array
    {
        return [
            'max_level' => self::MAX_LEVEL,
            'note' => '这是源码内置的六级样例：Lv1 门槛全 0 保证新用户有起步等级；经验门槛逐级递增；'
                . '积分/余额是「拥有即达标」，升级不扣除。perks_json 中除 demote_badge_policy 外均为一期只读预留键，'
                . '仅示范后续可接的权益位，当前不产生实际权益。恢复默认会覆盖 Lv1~Lv6 的自定义配置，Lv7+ 不动。',
            'columns' => [
                'exp_required' => '经验门槛（升级不扣）',
                'points_required' => '积分门槛（拥有即达标，不消耗）',
                'balance_required' => '余额门槛（默认仅私有判定）',
                'protect_days' => '升级保护天数，期内不降级',
                'degrade_buffer_days' => '连续低于阈值多少天才降级',
                'no_degrade_below' => '低于该等级不降级',
                'perks_json' => '权益预留配置（demote_badge_policy: 0保留/1冻结/2撤销）',
            ],
        ];
    }

    private static function now(): string
    {
        return class_exists(Helper::class) ? Helper::now() : date('Y-m-d H:i:s');
    }
}
