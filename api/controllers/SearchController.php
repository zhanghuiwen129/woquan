<?php
/**
 * Hublog 内容搜索控制器
 * 基于 FULLTEXT 索引（ngram 分词）进行动态搜索，自动降级到 LIKE 匹配
 */

namespace Hublog\Controllers;

use Hublog\Core\BaseController;
use Hublog\Core\Request;
use Hublog\Core\Response;
use Hublog\Core\Auth;
use Hublog\Core\Helper;
use Hublog\Core\ThemeSearchRegistry;
use Hublog\Core\Theme;

class SearchController extends BaseController
{
    /**
     * 全文搜索动态
     * GET /api/search
     * 参数：q 关键词、page、limit、category_id、date_range(7d/30d/all)、media_type(all/image/video/text)
     * 仅检索 status=1 的动态，结果缓存 60 秒
     */
    public function search(Request $request): Response
    {
        $currentUser = Auth::user($request);
        $userId = $currentUser['id'] ?? 0;

        $q = trim($request->getString('q'));
        if ($q === '') {
            return Response::success(Helper::paginatedResponse([], 1, 20, 0));
        }

        // P2-10 修复：关键词长度上限（100 字符 / 200 字节的保守限制）
        // FULLTEXT ngram 解析器对超长字符串会先 tokenize 再排序，超长文本（如整段正文被贴进搜索框）
        // 会造成 mysqld CPU 尖峰 + 临时表膨胀；另外对 mb_strlen < 2 的降级 LIKE 来说，
        // 200 字符的 LIKE '%...%' 也会造成全表扫描压力 → 统一入口截断。
        $maxLen = 100;
        if (mb_strlen($q) > $maxLen) {
            $q = mb_substr($q, 0, $maxLen);
        }
        // 过滤 ASCII 控制字符（\x00-\x1f 及 DEL）：部分客户端会在拷贝内容时带入零宽字符或控制符，
        // 导致 MATCH AGAINST 出现「不合法的 BOOLEAN 模式语法」错误
        $q = preg_replace('/[\x00-\x1F\x7F]/u', '', $q) ?? '';
        if ($q === '') {
            return Response::success(Helper::paginatedResponse([], 1, 20, 0));
        }

        ['page' => $page, 'limit' => $limit] = $request->pagination(10, 20);
        // P1-4：向后兼容游标——传 before_id 时按 id 游标翻页（替代 OFFSET，避免深翻页性能问题）；
        // 不传则走原 offset 分页，老客户端无感。
        $beforeId = $request->getInt('before_id', 0);
        $categoryId = $request->getInt('category_id');
        $dateRange = $request->getString('date_range'); // 7d, 30d, all
        $mediaType = $request->getString('media_type'); // all, image, video, text

        // 【2026-12-07 搜索专项】委托 provider。
        // 【修订3·防串味】空 scope 恒走 PostSearchProvider（posts 结构），
        // 不因当前主题声明了 nav provider 就改吐站点结构——5 套主题前端按 posts 渲染。
        $scope = trim($request->getString('scope'));
        $provider = ThemeSearchRegistry::resolve(Theme::current(), $scope);
        $out = $provider->search($q, $page, $limit, [
            'uid' => $userId, // 【修订2】必须传 uid，否则可见性/缓存键失真
            'category_id' => $categoryId,
            'date_range' => $dateRange,
            'media_type' => $mediaType,
            'before_id' => $beforeId,
        ]);

        // 响应契约不变：顶层 list + pagination（provider 返回的是 items）
        $result = [
            'list' => $out['items'] ?? [],
            'pagination' => $out['pagination'] ?? [],
        ];
        if (($out['total'] ?? 0) > 0 && empty($result['pagination']['total'])) {
            $result['pagination']['total'] = (int)$out['total'];
        }
        return Response::success($result);
    }

}
