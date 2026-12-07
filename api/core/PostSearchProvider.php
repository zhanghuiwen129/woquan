<?php
/**
 * 社区动态搜索提供者（core 内置兜底，2026-12-07）
 *
 * 从 SearchController::search() L27-110 逐字搬运：FULLTEXT 降级、可见性、60s 缓存、
 * 游标分页、批量格式化。行为必须与重构前完全一致（golden 测试的基准）。
 *
 * 【2026-12-07 修订】uid 必须经 filters 传入（游客 0）。原控制器从 Auth::user() 取
 * userId 并用于缓存键与 VisibilityPolicy::where()；provider 化时若丢失 uid，会既破坏
 * "逐字等价"又泄露越权内容。这里由调用方（SearchController）显式注入 uid。
 */

declare(strict_types=1);

namespace Hublog\Core;

final class PostSearchProvider implements SearchProviderInterface
{
    public function search(string $q, int $page, int $limit, array $filters = []): array
    {
        $uid = (int)($filters['uid'] ?? 0);
        $categoryId = (int)($filters['category_id'] ?? 0);
        $dateRange = (string)($filters['date_range'] ?? '');
        $mediaType = (string)($filters['media_type'] ?? '');
        $beforeId = (int)($filters['before_id'] ?? 0);

        $offset = ($page - 1) * $limit;
        // 缓存键必须保留 uid 维度（v2 原文）：provider 化不得删，否则登录/游客串味
        $cacheKey = 'search_v2_' . md5($q) . "_{$page}_{$limit}_{$uid}_{$categoryId}_{$dateRange}_{$mediaType}_{$beforeId}";
        [$searchVisWhere, $searchVisParams] = VisibilityPolicy::where($uid);

        $result = Cache::remember($cacheKey, function () use (
            $q, $page, $limit, $offset, $uid, $categoryId, $dateRange, $mediaType, $beforeId,
            $searchVisWhere, $searchVisParams
        ) {
            // FULLTEXT 索引不可用时直接走 LIKE；异常降级逻辑与原文一致
            $useFulltext = mb_strlen($q) >= 2 && self::fulltextIndexAvailable();
            try {
                $ids = SearchRepository::fetchPostIds(
                    $q, $categoryId, $dateRange, $mediaType, $beforeId, $offset, $limit,
                    $useFulltext, $searchVisWhere, $searchVisParams
                );
            } catch (\Throwable $e) {
                error_log('[Hublog Search] FULLTEXT 查询失败，降级到 LIKE: ' . $e->getMessage()); // @allow-error-log
                $useFulltext = false;
                $ids = SearchRepository::fetchPostIds(
                    $q, $categoryId, $dateRange, $mediaType, $beforeId, $offset, $limit,
                    false, $searchVisWhere, $searchVisParams
                );
            }
            $total = SearchRepository::countPosts(
                $q, $categoryId, $dateRange, $mediaType, $beforeId, $useFulltext,
                $searchVisWhere, $searchVisParams
            );
            if (empty($ids)) {
                return Helper::paginatedResponse([], $page, $limit, $total);
            }
            $postIds = array_column($ids, 'id');
            $list = $this->loadPostsBatch($postIds, $uid, $searchVisWhere, $searchVisParams);
            $nextBeforeId = (int)$postIds[count($postIds) - 1];
            $result = Helper::paginatedResponse($list, $page, $limit, $total);
            $result['pagination']['next_before_id'] = $nextBeforeId;
            $result['pagination']['has_more'] = count($postIds) >= $limit;
            return $result;
        }, 60);

        // 统一契约外壳：items / total / facets / pagination
        // Helper::paginatedResponse 把 total 放在 pagination.total，需从那里取以保契约正确
        return [
            'items' => $result['list'] ?? $result['items'] ?? [],
            'total' => (int)($result['pagination']['total'] ?? 0),
            'facets' => [],
            'pagination' => $result['pagination'] ?? [],
        ];
    }

    public function suggest(string $q, int $limit): array
    {
        // 社区动态搜索暂无补全词库：返回空，前端不显示下拉，行为与重构前一致
        return [];
    }

    public function capabilities(): array
    {
        return [
            'facets' => [],
            'sorts' => [],
            'pinyin' => false,
            'suggest' => false,
        ];
    }

    /** 批量加载动态详情、点赞、评论并格式化（搬运 SearchController 私有方法） */
    private function loadPostsBatch(array $postIds, int $currentUserId, string $visWhere, array $visParams): array
    {
        $posts = SearchRepository::fetchPostsByIds($postIds, $visWhere, $visParams);
        $likesRaw = SearchRepository::fetchLikesByPostIds($postIds);
        $likesMap = [];
        foreach ($likesRaw as $l) {
            $likesMap[$l['post_id']][] = ['id' => $l['id'], 'username' => $l['username'], 'nickname' => $l['nickname']];
        }
        $commentsRaw = SearchRepository::fetchCommentsByPostIds($postIds);
        $commentsMap = [];
        foreach ($commentsRaw as $c) {
            // 与原控制器逐字等价：直接传仓储返回的原始行，不重排字段
            $commentsMap[$c['post_id']][] = $c;
        }
        $blockedUrls = SearchRepository::fetchBlockedUploadUrls($postIds);
        $blockedSet = array_flip(array_column($blockedUrls, 'url'));

        $list = [];
        foreach ($posts as $post) {
            $list[] = PostFormatter::formatPostBatch(
                $post, $currentUserId, $likesMap[$post['id']] ?? [],
                $commentsMap[$post['id']] ?? [], $blockedSet
            );
        }
        return $list;
    }

    /** FULLTEXT 是否可用（缓存 10 分钟，与原文一致） */
    private static function fulltextIndexAvailable(): bool
    {
        static $cached = null;
        static $cachedAt = 0;
        if ($cached !== null && (time() - $cachedAt) < 600) {
            return $cached;
        }
        try {
            $cached = SearchRepository::countFulltextIndexes() > 0;
        } catch (\Throwable $e) {
            $cached = false;
        }
        $cachedAt = time();
        return $cached;
    }
}
