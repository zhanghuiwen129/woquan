<?php
/**
 * 引擎适配器统一契约
 *
 * 适配器只负责「组包 + 解包」，不碰网络、不碰数据库、不写日志，便于纯单测。
 */
declare(strict_types=1);

namespace Hublog\Plugin\SeoPush;

interface EngineAdapter
{
    /** 日志与去重使用的引擎标识（≤16 字符） */
    public function name(): string;

    /** 已启用、凭证齐全、端点可用才返回 true */
    public function isConfigured(array $cfg): bool;

    /** 单次请求最多携带的 URL 数 */
    public function batchSize(array $cfg): int;

    /** 本地日配额；null 表示不按本地配额限制（如百度读 remain、IndexNow 无限额） */
    public function dailyCap(array $cfg): ?int;

    /**
     * 组包。
     *
     * @param list<string> $urls 绝对 URL
     * @return array{url:string,content_type:string,body:string}
     */
    public function buildRequest(array $urls, array $cfg): array;

    /**
     * 解包。
     *
     * @return array{ok:bool,remain:?int,error:string}
     */
    public function parseResponse(int $httpCode, string $body): array;
}
