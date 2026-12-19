<?php
/**
 * 提现打款通道注册表。
 *
 * 单一入口决定「哪些通道可见/可用」，避免控制器与前端各自判断凭证导致口径漂移。
 * 设置直读数据库（不经 300s 缓存）：通道开关与提现金额同属敏感操作，必须拿最新值。
 */
declare(strict_types=1);

namespace Hublog\Core;

final class WithdrawChannelRegistry
{
    public const MANUAL = 'manual';
    public const WXPAY  = 'wxpay';
    public const ALIPAY = 'alipay';

    /** @return array<string,WithdrawChannelInterface> */
    public static function all(): array
    {
        return [
            self::MANUAL => new WithdrawChannelManual(),
            self::WXPAY  => new WithdrawChannelWxpay(),
            self::ALIPAY => new WithdrawChannelAlipay(),
        ];
    }

    public static function get(string $name): ?WithdrawChannelInterface
    {
        $name = strtolower(trim($name));
        $all = self::all();
        return $all[$name] ?? null;
    }

    /** 无缓存直读全量设置，供通道就绪判定与转账签名共用 */
    public static function settings(): array
    {
        $rows = Database::fetchAll("SELECT `key`, `value` FROM settings");
        $out = [];
        foreach ($rows as $row) {
            $out[(string)$row['key']] = (string)$row['value'];
        }
        return $out;
    }

    /**
     * 后台配置页/前台申请页展示用：每个通道的就绪状态与缺失项。
     * @return array<int,array{name:string,label:string,ready:bool,missing:string[]}>
     */
    public static function status(?array $settings = null): array
    {
        $settings = $settings ?? self::settings();
        $out = [];
        foreach (self::all() as $name => $channel) {
            $r = $channel->readiness($settings);
            $out[] = [
                'name' => $name,
                'label' => $channel->label(),
                'ready' => (bool)$r['ready'],
                'missing' => array_values((array)$r['missing']),
            ];
        }
        return $out;
    }

    /** 首选通道不可用时回落到手动，避免作者提交后无人可打款 */
    public static function resolve(string $preferred, ?array $settings = null): string
    {
        $settings = $settings ?? self::settings();
        $channel = self::get($preferred);
        if ($channel && $channel->readiness($settings)['ready']) {
            return strtolower(trim($preferred));
        }
        return self::MANUAL;
    }

    /**
     * 实际打款额（分）：优先按税务口径的税后金额，否则按扣除手续费后的到账额。
     * 注意：提现单 amount_cents 在申请时已从作者可用余额扣除，手续费留存在平台，
     * 因此通道实际转账额必须小于或等于 amount_cents，不能按申请额原样打款。
     */
    public static function payCents(array $withdraw, array $tax = []): int
    {
        $net = isset($tax['tax_net_cents']) ? (int)$tax['tax_net_cents'] : 0;
        if ($net > 0) {
            return min((int)$withdraw['amount_cents'], $net);
        }
        $actual = (int)($withdraw['actual_cents'] ?? 0);
        return $actual > 0 ? min((int)$withdraw['amount_cents'], $actual) : (int)$withdraw['amount_cents'];
    }
}
