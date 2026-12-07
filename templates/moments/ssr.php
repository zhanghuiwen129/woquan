<?php

declare(strict_types=1);

/**
 * moments 朋友圈首页服务端渲染器（SSR）
 *
 * 首屏直接输出时间线卡片（与 assets/js/modules/timeline.js 的 createPostElement /
 * renderPinnedSection 同构），JS 接管时清空重建在同一同步任务内完成，
 * 浏览器不会渲染中间空白帧 —— 从根上消除「刷新先看到空列表 + 加载中」的闪烁。
 *
 * 约定（与 zhishifufei / shaiboblog / zixunfeed 一致）：
 *   - 主题目录放 ssr.php，返回 callable；返回数组键 foo_bar 映射 {{SSR_FOO_BAR}}
 *   - 只渲染游客视角：p.status = 1 AND p.visibility = 'public'
 *   - 仅首页（path='/'）渲染，其余页面返回空结果
 */

namespace Hublog\Themes\Moments;

use Hublog\Core\Cache;
use Hublog\Core\ContentPayService;
use Hublog\Core\Database;
use Hublog\Core\PostFormatter;
use Hublog\Core\PostRepository;

if (!class_exists(SsrRenderer::class, false)) {

    class SsrRenderer
    {
        /** 渲染逻辑变更时 +1，旧缓存自然过期 */
        private const VERSION = '20261129.15';
        private const LIMIT = 10;

        private string $pageBase = '';
        private array $catNames = [];

        /** 当前主题外观选项（框架 SeoInjector 已按 settings.json 合并默认值并净化） */
        private array $opts = [];

        public function __invoke(array $ctx = []): array
        {
            $this->pageBase = rtrim((string)($ctx['pageBase'] ?? ''), '/');
            $this->opts = is_array($ctx['themeOpts'] ?? null) ? $ctx['themeOpts'] : [];
            $path = '/' . trim((string)($ctx['path'] ?? '/'), '/');
            if ($path !== '/') {
                return $this->blank();
            }

            $cacheKey = 'ssr_moments_v' . self::VERSION
                . '_o' . md5(json_encode($this->opts, JSON_UNESCAPED_UNICODE))
                . '_t' . Cache::nsVersion('timeline');
            try {
                $result = Cache::remember($cacheKey, function () {
                    return $this->renderHome();
                }, 60);
            } catch (\Throwable $e) {
                error_log('[moments ssr] 渲染失败: ' . $e->getMessage());
                return $this->blank();
            }
            return is_array($result) ? $result : $this->blank();
        }

        private function blank(): array
        {
            return ['feed' => '', 'loadmore' => $this->e($this->optText('loading', '加载中...'))];
        }

        /** 与 JS /posts/timeline?page=1&limit=10 同口径（游客） */
        private function renderHome(): array
        {
            $where = "WHERE p.status = 1 AND p.visibility = 'public'";
            $ids = PostRepository::fetchTimelinePostIds($where, [], 0, self::LIMIT);
            $list = $this->hydrate(array_column($ids, 'id'));

            // JS loadTimeline：置顶 >= 2 篇时先插置顶轮播，并把置顶帖按 created_at 重排、
            // 隐藏卡片内的「置顶」徽章（__hidePinned）。此处必须同口径，否则首屏与接管后顺序跳变。
            $pinned = [];
            foreach ($list as $post) {
                if (!empty($post['is_pinned'])) {
                    $pinned[] = $post;
                }
            }
            $showPinned = count($pinned) >= 2;
            $feed = '';
            if ($showPinned) {
                $feed .= $this->pinnedSection($pinned);
                usort($list, function ($a, $b) {
                    return strcmp((string)($b['created_at'] ?? ''), (string)($a['created_at'] ?? ''));
                });
            }
            foreach ($list as $post) {
                $feed .= $this->card($post, $showPinned);
            }

            $loadMore = count($list) >= self::LIMIT
                ? $this->optText('load_more', '加载更多')
                : $this->optText('no_more', '没有更多动态了');
            return ['feed' => $feed, 'loadmore' => $this->e($loadMore)];
        }

        /** 复刻 PostFeedTrait::hydratePosts（游客视角） */
        private function hydrate(array $ids): array
        {
            if (!$ids) {
                return [];
            }
            try {
                $posts = PostRepository::fetchByIds($ids, 0);
                [$likesMap, $commentsMap, $blockedSet] = PostRepository::fetchBatchMeta($ids, 0);
            } catch (\Throwable $e) {
                error_log('[moments ssr] 帖子读取失败: ' . $e->getMessage());
                return [];
            }
            $map = [];
            foreach ($posts as $post) {
                $map[(int)$post['id']] = $post;
            }
            $list = [];
            $raw = [];
            foreach ($ids as $id) {
                $id = (int)$id;
                if (!isset($map[$id])) {
                    continue;
                }
                $list[] = PostFormatter::formatPostBatch(
                    $map[$id], 0,
                    $likesMap[$id] ?? [], $commentsMap[$id] ?? [], $blockedSet
                );
                $raw[] = $map[$id];
            }
            $list = PostFormatter::attachFavorited($list, 0);
            return ContentPayService::scrubBatch($list, $raw, 0);
        }

        /* ==================== 卡片渲染（对齐 createPostElement） ==================== */

        private function card(array $p, bool $hidePinned): string
        {
            $id = (int)($p['id'] ?? 0);
            $user = is_array($p['user'] ?? null) ? $p['user'] : [];
            $username = (string)($user['username'] ?? '');
            $nickname = (string)($user['nickname'] ?? $username);
            $avatar = $this->avatar((string)($user['avatar'] ?? ''));
            $showPinned = !empty($p['is_pinned']) && !$hidePinned;

            $images = is_array($p['images'] ?? null) ? array_values($p['images']) : [];
            $videos = is_array($p['videos'] ?? null) ? array_values($p['videos']) : [];
            $attachments = is_array($p['attachments'] ?? null) ? array_values($p['attachments']) : [];
            $typeClass = ' text-only';
            if (($images || $videos) && $attachments) {
                $typeClass = ' mixed';
            } elseif ($images) {
                $typeClass = ' has-images';
            } elseif ($videos) {
                $typeClass = ' has-videos';
            } elseif ($attachments) {
                $typeClass = ' has-attachments';
            }
            $cls = 'moment-item' . ($showPinned ? ' moment-pinned' : '') . $typeClass;
            $attrs = ' data-id="' . $id . '"';
            if ($username !== '') {
                $attrs .= ' data-username="' . $this->e($username) . '"';
            }

            $avatarClick = $username === '' ? '' : ' onclick="app.goUser(\'' . $this->js($username) . '\')"';
            $badges = '';
            if (($user['role'] ?? '') === 'admin') {
                $badges .= '<span class="admin-badge">管理员</span>';
            }
            if (!empty($p['is_anonymous'])) {
                $badges .= '<span class="anonymous-badge">匿名</span>';
            }
            if ($showPinned) {
                $badges .= '<span class="pinned-badge">置顶</span>';
            }
            $views = ((int)($p['view_count'] ?? 0)) > 0
                ? '<span class="moment-views-inline">👁 ' . (int)$p['view_count'] . '</span>' : '';

            $titleHtml = !empty($p['title'])
                ? '<a class="moment-title" href="' . $this->href($this->pageBase . '/p/' . $id) . '">' . $this->e((string)$p['title']) . '</a>' : '';
            $catName = $this->catName((int)($p['category_id'] ?? 0));
            $catHtml = $catName !== ''
                ? '<a class="moment-category" href="' . $this->href($this->pageBase . '/c/' . (int)$p['category_id']) . '">' . $this->e($catName) . '</a>' : '';

            $content = (string)($p['content'] ?? '');
            $textHtml = '';
            if (trim($content) !== '') {
                $plain = $this->plain($content);
                $textHtml = '<div class="moment-text" data-full="' . $this->e($content) . '">' . nl2br($this->e($plain)) . '</div>';
            }
            $typeHtml = $this->typeBlock($p, $id);

            $imgHtml = '';
            if ($images) {
                $json = $this->e(json_encode($images, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
                $parts = [];
                foreach ($images as $i => $img) {
                    $url = $this->safeUrl((string)$img);
                    if ($url === '') {
                        continue;
                    }
                    $thumb = preg_replace('/(\.[^.]+)$/', '_s$1', $url) ?? $url;
                    $parts[] = '<img src="' . $this->e($thumb) . '" alt="' . $this->e((string)($p['title'] ?? '动态图片')) . '" loading="lazy"'
                        . ' onclick="app.viewImage(\'' . $this->js($url) . '\', ' . $i . ', ' . $json . ')"'
                        . ' onerror="this.onerror=null;this.src=\'' . $this->js($url) . '\'">';
                }
                if ($parts) {
                    $imgHtml = '<div class="moment-images img-' . min(count($images), 9) . '">' . implode('', $parts) . '</div>';
                }
            }

            $videoHtml = '';
            if ($videos) {
                $parts = [];
                foreach ($videos as $i => $v) {
                    if (!is_array($v)) {
                        continue;
                    }
                    if (!empty($v['blocked'])) {
                        $parts[] = '<div class="moment-video-item blocked" onclick="app.showToast(\'视频已失效，无法播放\')"><span class="video-blocked-tip">视频已失效</span></div>';
                        continue;
                    }
                    $src = $this->safeUrl((string)($v['url'] ?? ''));
                    if ($src === '') {
                        continue;
                    }
                    $cover = $this->safeUrl((string)($v['cover'] ?? ''));
                    $sec = (int)($v['duration'] ?? 0);
                    $dur = $sec > 0 ? '<span class="moment-video-duration">' . sprintf('%02d:%02d', intdiv($sec, 60), $sec % 60) . '</span>' : '';
                    $parts[] = '<div class="moment-video-item" data-video-src="' . $this->e($src) . '" data-video-index="' . $i . '" data-post-id="' . $id . '">'
                        . '<video src="' . $this->e($src) . '"' . ($cover !== '' ? ' poster="' . $this->e($cover) . '"' : '')
                        . ' preload="metadata" muted playsinline webkit-playsinline x5-playsinline disableremote data-thumb="1"></video>'
                        . '<span class="moment-video-play" onclick="app.playVideo(' . $id . ', ' . $i . ')"><svg viewBox="0 0 24 24" fill="currentColor"><path d="M8 5v14l11-7z"/></svg></span>'
                        . $dur . '</div>';
                }
                if ($parts) {
                    $videoHtml = '<div class="moment-videos video-' . min(count($videos), 3) . '">' . implode('', $parts) . '</div>';
                }
            }

            $attHtml = '';
            if ($attachments) {
                $parts = [];
                foreach ($attachments as $att) {
                    if (!is_array($att)) {
                        continue;
                    }
                    $name = $this->e((string)($att['filename'] ?? '附件'));
                    if (!empty($att['blocked'])) {
                        $parts[] = '<div class="attachment-item blocked" onclick="app.showToast(\'附件已失效，无法下载\')"><span class="attachment-icon">📎</span><span class="attachment-name">' . $name . '</span><span class="attachment-status">（已失效）</span></div>';
                        continue;
                    }
                    $url = $this->safeUrl((string)($att['url'] ?? ''));
                    if ($url === '') {
                        continue;
                    }
                    $size = $this->size((int)($att['size'] ?? 0));
                    $parts[] = '<a class="attachment-item" href="' . $this->e($url) . '" target="_blank" download="' . $name . '"><span class="attachment-icon">📎</span><span class="attachment-name">' . $name . '</span><span class="attachment-size">' . $size . '</span></a>';
                }
                if ($parts) {
                    $attHtml = '<div class="moment-attachments">' . implode('', $parts) . '</div>';
                }
            }

            $locHtml = !empty($p['location'])
                ? '<div class="moment-location">📍 <span>' . $this->e((string)$p['location']) . '</span></div>' : '';

            $likes = (int)($p['like_count'] ?? (is_array($p['likes'] ?? null) ? count($p['likes']) : 0));
            $comments = (int)($p['comment_count'] ?? (is_array($p['comments'] ?? null) ? count($p['comments']) : 0));
            $likeCount = $likes > 99 ? '99+' : (string)$likes;
            $cmtCount = $comments > 99 ? '99+' : (string)$comments;

            $social = '';
            if ($likes > 0) {
                $social = '<div class="moment-social"><div class="likes-list" style="cursor:pointer;" onclick="event.stopPropagation(); app.openPostLikesModal(' . $id . ')" title="查看全部点赞用户">'
                    . '<span class="like-name-total" style="color:var(--text-secondary);">' . $likes . ' 人觉得很赞</span></div></div>';
            }

            return '<div class="' . $cls . '"' . $attrs . '>'
                . '<img src="' . $this->e($avatar) . '" class="moment-avatar" loading="lazy"' . $avatarClick . ' alt="' . $this->e($nickname) . '的头像">'
                . '<div class="moment-content">'
                . '<div class="moment-author"' . $avatarClick . ' style="display:flex;align-items:center;flex-wrap:wrap;">'
                . '<span style="display:inline-flex;align-items:center;gap:8px;flex-wrap:wrap;">'
                . $this->e($nickname) . $badges
                . '<span class="moment-time-inline">' . $this->e((string)($p['time_ago'] ?? '')) . '</span>' . $views
                . '</span></div>'
                . $titleHtml . $catHtml . $typeHtml . $textHtml . $imgHtml . $videoHtml . $attHtml . $locHtml
                . '<div class="moment-actions">'
                . '<button class="moment-action-btn moment-act-like' . (!empty($p['liked']) ? ' liked' : '') . '" onclick="app.toggleLike(' . $id . ')" aria-label="' . (!empty($p['liked']) ? '取消赞' : '赞') . '"><span class="ma-label">点赞</span>' . ($likes > 0 ? '<span class="ma-count">' . $likeCount . '</span>' : '') . '</button>'
                . '<button class="moment-action-btn moment-act-comment" onclick="app.openComment(' . $id . ')" aria-label="评论"><span class="ma-label">评论</span>' . ($comments > 0 ? '<span class="ma-count">' . $cmtCount . '</span>' : '') . '</button>'
                . '<button class="moment-action-btn moment-act-fav' . (!empty($p['favorited']) ? ' favorited' : '') . '" onclick="app.toggleFavorite(' . $id . ')" aria-label="' . (!empty($p['favorited']) ? '已收藏' : '收藏') . '"><span class="ma-label">收藏</span></button>'
                . '<button class="moment-action-btn moment-act-share" onclick="app.sharePost(' . $id . ')" aria-label="分享"><span class="ma-label">分享</span></button>'
                . '<button class="moment-action-btn moment-act-more" onclick="app.toggleMoreMenu(this, ' . $id . ', false)" aria-label="更多" title="更多"><svg viewBox="0 0 24 24" fill="currentColor"><circle cx="5" cy="12" r="2"/><circle cx="12" cy="12" r="2"/><circle cx="19" cy="12" r="2"/></svg></button>'
                . '</div>' . $social . '</div></div>';
        }

        /** 置顶轮播（对齐 renderPinnedSection） */
        private function pinnedSection(array $posts): string
        {
            $pages = array_chunk($posts, 6);
            $parts = [];
            foreach ($pages as $page) {
                $items = [];
                foreach ($page as $post) {
                    $title = trim((string)($post['title'] ?? ''));
                    $titleHtml = $title !== ''
                        ? '<div class="pinned-card-title">' . $this->e($title) . '</div>' : '';
                    $text = $title !== ''
                        ? mb_substr($this->plain((string)($post['content'] ?? '')), 0, 40, 'UTF-8')
                        : $this->plain((string)($post['content'] ?? ''));
                    $items[] = '<a class="pinned-item' . ($title !== '' ? ' has-title' : '') . '" href="' . $this->href($this->pageBase . '/p/' . (int)($post['id'] ?? 0)) . '">'
                        . '<div class="pinned-card-body">' . $titleHtml . '<div class="pinned-text">' . $this->e($text) . '</div></div>'
                        . '<div class="pinned-label">置顶</div></a>';
                }
                $parts[] = '<div class="pinned-page"><div class="pinned-grid">' . implode('', $items) . '</div></div>';
            }
            return '<div class="pinned-section">'
                . '<div class="pinned-header"><div class="pinned-title"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M17 3a2.828 2.828 0 1 1 4 4L7.5 20.5 2 22l1.5-5.5L17 3z"/></svg><span>置顶动态</span></div>'
                . '<a class="pinned-view-all" href="' . $this->href($this->pageBase . '/pinned') . '">查看全部</a></div>'
                . '<div class="pinned-carousel"><div class="pinned-track" id="pinned-track-ssr" style="width: ' . (count($pages) * 100) . '%">' . implode('', $parts) . '</div></div></div>';
        }

        /** 类型帖结构化区块（游客视角） */
        private function typeBlock(array $p, int $id): string
        {
            $type = (string)($p['post_type'] ?? 'normal');
            $label = ['question' => '问答', 'poll' => '投票', 'team' => '组队', 'checkin' => '打卡'][$type] ?? '';
            if ($label === '') {
                return '';
            }
            $html = '';
            if ($type === 'question' && is_array($p['question'] ?? null)) {
                $q = $p['question'];
                $solved = ((int)($q['status'] ?? 0) === 1) || !empty($q['answer']);
                $answer = !empty($q['answer'])
                    ? '<div class="tp-answer"><span class="tp-answer-label">回答</span><div class="tp-answer-body">' . $this->e((string)$q['answer']) . '</div></div>'
                    : '<div class="tp-pending">' . $this->e($this->optText('no_answer', '还没有人回答')) . '</div>';
                $html = '<div class="tp-head"><span class="tp-tag">问答</span><span class="tp-state' . ($solved ? ' tp-state-done' : '') . '">' . ($solved ? '已解决' : '待解答') . '</span></div>'
                    . '<div class="tp-q">' . $this->e((string)($q['question'] ?? '')) . '</div>' . $answer;
            } elseif ($type === 'poll' && is_array($p['poll'] ?? null)) {
                $poll = $p['poll'];
                $opts = [];
                foreach ((array)($poll['options'] ?? []) as $o) {
                    if (!is_array($o)) {
                        continue;
                    }
                    $opts[] = '<div class="tp-option"><div class="tp-opt-bar" style="width:' . (int)($o['percent'] ?? 0) . '%"></div>'
                        . '<span class="tp-opt-text">' . $this->e((string)($o['content'] ?? '')) . '</span>'
                        . '<span class="tp-opt-count">' . (int)($o['votes'] ?? 0) . ' 票 · ' . (int)($o['percent'] ?? 0) . '%</span></div>';
                }
                $html = '<div class="tp-head"><span class="tp-tag">投票</span></div>'
                    . '<div class="tp-q">' . $this->e((string)($poll['question'] ?? '')) . '</div>'
                    . '<div class="tp-options">' . implode('', $opts) . '</div>'
                    . '<div class="tp-foot">共 ' . (int)($poll['total_votes'] ?? 0) . ' 人参与 · 点击选项投票</div>';
            } elseif ($type === 'team' && is_array($p['team'] ?? null)) {
                $t = $p['team'];
                $need = (int)($t['need_count'] ?? 0);
                $joined = (int)($t['joined_count'] ?? 0);
                $meta = [];
                if (!empty($t['city'])) {
                    $meta[] = '📍 ' . $this->e((string)$t['city']);
                }
                if ($need > 0) {
                    $meta[] = $joined . '/' . $need . ' 人';
                }
                $html = '<div class="tp-head"><span class="tp-tag">组队</span><span class="tp-state">' . ($need > 0 ? '还差 ' . max(0, $need - $joined) . ' 人' : '人数不限') . '</span></div>'
                    . '<div class="tp-q">' . $this->e((string)($t['headline'] ?? '找人组队')) . '</div>'
                    . ($meta ? '<div class="tp-meta">' . implode(' · ', $meta) . '</div>' : '')
                    . '<div class="tp-foot"><button class="tp-btn" onclick="app.joinTeam(' . $id . ')">加入</button></div>';
            } elseif ($type === 'checkin' && is_array($p['checkin'] ?? null)) {
                $c = $p['checkin'];
                $pct = (int)($c['percent'] ?? 0);
                $html = '<div class="tp-head"><span class="tp-tag">打卡</span><span class="tp-state">' . ((int)($c['target_days'] ?? 0) > 0 ? '目标 ' . (int)$c['target_days'] . ' 天' : '每日打卡') . '</span></div>'
                    . '<div class="tp-q">' . $this->e((string)($c['goal'] ?? '每日打卡')) . '</div>'
                    . '<div class="tp-progress"><div class="tp-progress-bar" style="width:' . $pct . '%"></div></div>'
                    . '<div class="tp-foot">已坚持 ' . (int)($c['my_total'] ?? 0) . ' 天 · ' . $pct . '%<button class="tp-btn" onclick="app.checkinToday(' . $id . ')">打卡</button></div>';
            }
            return $html === '' ? '' : '<div class="tp-block tp-' . $type . '">' . $html . '</div>'
                . '<a class="tp-more" href="' . $this->href($this->pageBase . '/p/' . $id) . '">查看详情 ›</a>';
        }

        /* ==================== 工具 ==================== */

        /** 主题外观文案：空值一律回退模板默认，绝不输出空串（框架已完成净化） */
        private function optText(string $key, string $fallback): string
        {
            $val = $this->opts[$key] ?? null;
            return is_string($val) && trim($val) !== '' ? $val : $fallback;
        }

        private function e(string $text): string
        {
            if (!mb_check_encoding($text, 'UTF-8')) {
                $clean = @iconv('UTF-8', 'UTF-8//IGNORE', $text);
                $text = is_string($clean) ? $clean : '';
            }
            return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        }

        private function js(string $text): string
        {
            return str_replace(
                ['\\', "'", '"', '<', '>', '&', '=', ';', '`'],
                ['\\\\', "\\'", '\\"', '\\x3c', '\\x3e', '\\x26', '\\x3d', '\\x3b', '\\x60'],
                $text
            );
        }

        private function href(string $url): string
        {
            return htmlspecialchars($url, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        }

        private function safeUrl(string $url): string
        {
            $url = trim($url);
            if ($url === '') {
                return '';
            }
            if (preg_match('#^(/|\./|\.\./|//)#', $url) || preg_match('#^https?://#i', $url)) {
                return $url;
            }
            return '';
        }

        private function avatar(string $avatar): string
        {
            if ($avatar === '' || $avatar === 'null' || $avatar === 'undefined'
                || str_ends_with($avatar, '/uploads/avatars/default.svg')) {
                return 'assets/images/default-avatar.svg';
            }
            return $avatar;
        }

        private function plain(string $content): string
        {
            $text = preg_replace('/!\[[^\]]*\]\([^)]*\)/', '', $content) ?? $content;
            $text = preg_replace('/\[\[media:(image|video|attachment):\d+\]\]/', '', $text) ?? $text;
            $text = strip_tags($text);
            $text = preg_replace('/\[([^\]]+)\]\([^)]*\)/', '$1', $text) ?? $text;
            $text = preg_replace('/[*_`>#]/', '', $text) ?? $text;
            return trim(preg_replace('/\s+/', ' ', $text) ?? $text);
        }

        private function size(int $bytes): string
        {
            if ($bytes < 1024) {
                return $bytes . ' B';
            }
            if ($bytes < 1048576) {
                return round($bytes / 1024, 1) . ' KB';
            }
            return round($bytes / 1048576, 1) . ' MB';
        }

        private function catName(int $id): string
        {
            if ($id <= 0) {
                return '';
            }
            if (!$this->catNames) {
                try {
                    $rows = Cache::remember('app_categories', function () {
                        return Database::fetchAll("SELECT id, name FROM categories WHERE status = 1");
                    }, 600);
                    foreach ($rows as $row) {
                        $this->catNames[(int)$row['id']] = (string)$row['name'];
                    }
                } catch (\Throwable $e) {
                    return '';
                }
            }
            return $this->catNames[$id] ?? '';
        }
    }
}

return new SsrRenderer();
