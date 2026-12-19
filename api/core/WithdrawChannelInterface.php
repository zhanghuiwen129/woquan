<?php
/**
 * 提现打款通道接口（三期适配层）。
 *
 * 责任边界：
 *   - 适配层只按已审核的提现单向通道发起真实转账，并记录通道侧流水号与状态；
 *   - 是否开放某通道、凭证是否齐全、收款人实名核验，全部由部署者在后台配置；
 *   - 源码不内置任何资质判断、税率计算或资金归集规则。
 */
declare(strict_types=1);

namespace Hublog\Core;

interface WithdrawChannelInterface
{
    /** 通道标识：manual / wxpay / alipay */
    public function name(): string;

    /** 后台展示名 */
    public function label(): string;

    /**
     * 通道是否就绪（开关开 + 凭证齐全 + 必要参数已配置）。
     * @param array<string,string> $settings 站点设置（settings 表键值）
     * @return array{ready:bool,missing:string[]}
     */
    public function readiness(array $settings): array;

    /**
     * 发起打款。
     *
     * @param array{
     *   request_no:string, pay_cents:int, pay_account:array,
     *   remark:string, settings:array<string,string>
     * } $ctx
     * @return array{
     *   ok:bool, error:string, out_bill_no:string, status:string,
     *   response:array<string,mixed>
     * }
     */
    public function transfer(array $ctx): array;

    /**
     * 查询通道侧打款状态（对账/重试前置检查）。
     *
     * @param array{out_bill_no:string, settings:array<string,string>} $ctx
     * @return array{ok:bool,error:string,status:string,response:array<string,mixed>}
     */
    public function query(array $ctx): array;
}
