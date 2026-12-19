// ============================================================
// comments.js — 评论管理
// 评论正文走受控 Markdown 图片渲染（保留 emoji），评论配图以缩略图展示，
// 点击复用 core.js 的通用弹窗预览大图。所有外部数据先转义再拼 HTML。
// ============================================================
import { BASE_URL, currentPage, escapeHtml, registerActions, renderPagination, request, showModal, showToast, confirmModal } from './core.js';

// 历史数据里可能存着开发机地址，直接渲染会加载失败，统一换成当前站点基址
const LEGACY_ORIGINS = [
    /^https?:\/\/127\.0\.0\.1:8080(?=\/)/i,
    /^https?:\/\/localhost:8080(?=\/)/i
];

export function normalizeCommentMediaUrl(url) {
    let u = String(url ?? '').trim();
    if (!u) return '';
    for (const re of LEGACY_ORIGINS) u = u.replace(re, '');
    if (u.startsWith('//')) u = window.location.protocol + u;
    if (/^https?:\/\//i.test(u)) return u;
    if (u.startsWith('/')) return BASE_URL + u;
    return '';
}

function collectCommentImages(value) {
    let raw = value;
    if (typeof raw === 'string' && raw) {
        try { raw = JSON.parse(raw); } catch (e) { raw = []; }
    }
    return Array.isArray(raw) ? raw.map(normalizeCommentMediaUrl).filter(Boolean) : [];
}

function thumbHtml(url, name, extraClass = '') {
    const safe = normalizeCommentMediaUrl(url);
    if (!safe) return '';
    const label = escapeHtml(name || '图片');
    return `<span class="comment-thumb ${extraClass}" data-action="preview-comment-image" data-url="${escapeHtml(safe)}" data-name="${label}" title="点击预览大图"><img src="${escapeHtml(safe)}" alt="${label}" loading="lazy"></span>`;
}

/** 正文里的 ![alt](url) 转成可点开的内联图片，其余文本（含 emoji）只做转义 */
function renderRichText(raw) {
    const parts = [];
    const text = String(raw ?? '').replace(/!\[([^\]]*)\]\(([^)\s]+)\)/g, (match, alt, url) => {
        const safe = normalizeCommentMediaUrl(url);
        if (!safe) return alt || '图片';
        const name = alt || '正文图片';
        const i = parts.push(
            `<img class="comment-inline-img" src="${escapeHtml(safe)}" alt="${escapeHtml(name)}" loading="lazy" data-action="preview-comment-image" data-url="${escapeHtml(safe)}" data-name="${escapeHtml(name)}">`
        ) - 1;
        return `\u0000${i}\u0000`;
    });
    return escapeHtml(text).replace(/\u0000(\d+)\u0000/g, (match, i) => parts[Number(i)] || '');
}

/** 所属动态：图床链接替换为缩略图 + 「[图片]」，不再露出裸 URL */
function renderPostCell(raw) {
    const text = String(raw ?? '').replace(/\s+/g, ' ').trim();
    let firstImage = '';
    const plain = text.replace(/!\[([^\]]*)\]\(([^)\s]+)\)/g, (match, alt, url) => {
        const safe = normalizeCommentMediaUrl(url);
        if (safe && !firstImage) firstImage = safe;
        return '[图片]';
    });
    const brief = plain.length > 42 ? plain.slice(0, 42) + '…' : plain;
    return `<div class="comment-post-cell">${thumbHtml(firstImage, '动态图片')}<span>${escapeHtml(brief)}</span></div>`;
}

export function previewCommentImage(url, name) {
    const safe = normalizeCommentMediaUrl(url);
    if (!safe) return;
    const label = escapeHtml(name || '图片预览');
    showModal({
        title: label,
        wide: true,
        content: `<div class="admin-modal-preview"><img src="${escapeHtml(safe)}" alt="${label}"></div>`,
        footer: `<a class="btn btn-primary" href="${escapeHtml(safe)}" target="_blank" rel="noopener">新窗口打开</a>
                 <button class="btn btn-default" data-modal-close>关闭</button>`
    });
}

export async function loadComments(page = 1) {
    currentPage.comments = page;
    try {
        const data = await request(`/admin/comments?page=${page}&limit=15`);
        document.getElementById('comments-table').innerHTML = data.list.map(c => {
            const images = collectCommentImages(c.comment_images);
            if (!images.length && c.comment_image) images.push(normalizeCommentMediaUrl(c.comment_image));
            const thumbs = images.slice(0, 3).map(u => thumbHtml(u, '评论图片')).join('')
                + (images.length > 3 ? `<span class="comment-thumb-more">+${images.length - 3}</span>` : '');
            // 两个 helper 内部已先转义；用局部变量承接，便于静态审计辨认
            const richHtml = renderRichText(c.content);
            const postHtml = renderPostCell(c.post_content);
            return `
            <tr><td data-label="选择"><input type="checkbox" class="comment-row-check" value="${c.id}" data-change="comments-count-selected"></td><td data-label="ID">${c.id}</td><td data-label="用户">${escapeHtml(c.nickname)}</td>
            <td data-label="内容" data-full><div class="comment-rich">${richHtml}${thumbs ? `<div class="comment-thumbs">${thumbs}</div>` : ''}</div></td>
            <td data-label="所属动态" data-full>${postHtml}</td>
            <td data-label="时间">${c.created_at}</td>
            <td data-label="操作" data-actions><button class="btn btn-danger" data-action="delete-comment" data-id="${c.id}">删除</button></td></tr>
        `;
        }).join('') || '<tr><td colspan="7" style="text-align:center;padding:40px;">暂无数据</td></tr>';
        renderPagination('comments-pagination', data.pagination, loadComments);
        updateCommentsSelectedCount();
    } catch (e) { showToast(e.message); }
}

export async function deleteComment(id) {
    if (!await confirmModal('确定删除？')) return;
    try { await request('/admin/comments?id=' + id, { method: 'DELETE' }); loadComments(currentPage.comments); showToast('删除成功'); } catch (e) { showToast(e.message); }
}

function selectedCommentIds() {
    return Array.from(document.querySelectorAll('.comment-row-check:checked')).map(el => Number(el.value)).filter(Boolean);
}

function updateCommentsSelectedCount() {
    const el = document.getElementById('comments-selected-count');
    if (el) el.textContent = '已选 ' + selectedCommentIds().length + ' 项';
}

export function commentsToggleAll(checked) {
    document.querySelectorAll('.comment-row-check').forEach(el => { el.checked = !!checked; });
    updateCommentsSelectedCount();
}

export async function commentsBatchDelete() {
    const ids = selectedCommentIds();
    if (!ids.length) { showToast('请先勾选要删除的评论'); return; }
    if (!await confirmModal(`确定要批量删除选中的 ${ids.length} 条评论吗？此操作不可恢复。`)) return;
    try {
        const r = await request('/admin/comments/batch', { method: 'POST', body: { ids, action: 'delete' } });
        showToast(`批量删除完成，影响 ${r?.affected ?? ids.length} 条评论`);
        loadComments(currentPage.comments);
    } catch (e) { showToast(e.message); }
}

registerActions({
    'delete-comment': (d) => deleteComment(+d.id),
    'preview-comment-image': (d) => previewCommentImage(d.url, d.name),
    'comments-batch-delete': () => commentsBatchDelete(),
    'comments-toggle-all': (d, el) => commentsToggleAll(!!el.checked),
    'comments-count-selected': () => updateCommentsSelectedCount(),
});
