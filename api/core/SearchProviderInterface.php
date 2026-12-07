<?php
/**
 * 搜索提供者契约（2026-12-07 搜索专项 A0）
 *
 * 面向"任意未来主题"的统一搜索抽象：框架只认接口与注册表，不认主题名。
 * 主题/插件通过 search.json 声明自己的 provider；未声明者自动回退到
 * PostSearchProvider（社区动态搜索），行为与重构前逐字等价。
 */

declare(strict_types=1);

namespace Hublog\Core;

interface SearchProviderInterface
{
    /**
     * 执行搜索。
     *
     * @param string $q       已归一化的关键词（调用方保证 trim/长度截断/控制字符过滤）
     * @param int    $page    页码，从 1 起
     * @param int    $limit   每页条数
     * @param array  $filters 额外上下文：
     *                        - uid:int 当前用户 id（游客 0）——可见性由 provider 自行派生，
     *                          【2026-12-07 修订】必须传入，否则 PostSearchProvider 做不到
     *                          "逐字等价"且会泄露越权内容；
     *                        - category_id/date_range/media_type/before_id: 动态搜索筛选；
     *                        - category_id/price/sort/facets: 目录类主题筛选（由各 provider 解释）。
     * @return array{items:array,total:int,facets:array,pagination:array}
     *               pagination 兼容 next_before_id / has_more（游标翻页）
     */
    public function search(string $q, int $page, int $limit, array $filters = []): array;

    /**
     * 搜索建议/补全。
     *
     * @return array<int,array{label:string,value:string,entity:string}>
     */
    public function suggest(string $q, int $limit): array;

    /**
     * 能力声明：facets / sorts / pinyin / suggest。
     *
     * @return array{facets:array,sorts:array,pinyin:bool,suggest:bool}
     */
    public function capabilities(): array;
}
