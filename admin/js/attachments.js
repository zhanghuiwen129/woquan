// ============================================================
// attachments.js — 附件管理（含孤儿清理）
// 由 V166 后台拆分脚本从 admin/index.html 切出，内容与源文件逐字节一致
// ============================================================
import { BASE_URL, currentPage, escapeHtml, registerActions, renderPagination, request, showModal, showToast, confirmModal } from './core.js';


export let currentAttachmentType = 'all';

const IMAGE_EXT = /\.(png|jpe?g|gif|webp|bmp|svg|avif)(\?|$)/i;

/** uploads.url 既有绝对路径也有完整 URL，统一补成可直接访问的完整地址 */
function resolveAttachmentUrl(url) {
    if (!url) return '';
    const s = String(url).trim();
    if (/^https?:\/\//i.test(s)) return s;
    if (s.startsWith('/')) return BASE_URL + s;
    return BASE_URL + '/' + s;
}

function isImageAttachment(a) {
    return a.type === 'image' || IMAGE_EXT.test(a.filename || '') || IMAGE_EXT.test(a.url || '');
}

function attachmentThumb(a) {
    if (!isImageAttachment(a)) {
        const icon = a.type === 'video' ? 'video' : 'file-text';
        return `<span class="attachment-thumb" title="${escapeHtml(a.type === 'video' ? '视频' : '普通附件')}"><i data-icon="${icon}"></i></span>`;
    }
    const url = resolveAttachmentUrl(a.url);
    if (!url) return '<span class="attachment-thumb"><i data-icon="image"></i></span>';
    return `<span class="attachment-thumb" data-action="preview-attachment" data-id="${a.id}" data-url="${escapeHtml(url)}" data-name="${escapeHtml(a.filename || '')}" title="点击查看大图"><i data-icon="image"></i><img src="${escapeHtml(url)}" alt="" loading="lazy"></span>`;
}

export function previewAttachment(url, name) {
    if (!url) return;
    showModal({
        title: escapeHtml(name || '附件预览'),
        wide: true,
        content: `<div class="admin-modal-preview"><img src="${escapeHtml(url)}" alt="附件预览"></div>`,
        footer: `<a class="btn btn-primary" href="${escapeHtml(url)}" target="_blank" rel="noopener">新窗口打开</a>
                 <button class="btn btn-default" data-modal-close>关闭</button>`
    });
}

export function switchAttachmentTab(type) {
    currentAttachmentType = type;
    document.querySelectorAll('.attachment-tab').forEach(el=>el.classList.remove('active'));
    document.querySelector('.attachment-tab[data-type="'+type+'"]').classList.add('active');
    currentPage.attachments = 1;
    loadAttachments();
}

// B2 委托化：附件 Tab 切换（data-action="switch-attachment-tab"，复用 data-type 属性）
registerActions({
    'switch-attachment-tab': (d) => switchAttachmentTab(d.type),
    'preview-attachment': (d) => previewAttachment(d.url, d.name),
    // B4a 委托化：附件上架/下架 / 删除
    'update-attachment-status': (d) => updateAttachmentStatus(+d.id, +d.status),
    'delete-attachment': (d) => deleteAttachment(+d.id),
    // B4b 委托化：静态搜索 / 孤儿清理
    'load-attachments': () => loadAttachments(),
    'cleanup-post-orphan-uploads': () => cleanupPostOrphanUploads(),
    // B6 委托化：搜索框回车（原 onkeypress 直调）
    'enter-attachments': (d, el, e) => { if (e.key === 'Enter') loadAttachments(); },
});

export async function loadAttachments(page=1) {
    currentPage.attachments = page;
    try {
        const keyword = document.getElementById('attachment-search')?.value || '';
        const typeParam = currentAttachmentType === 'all' ? '' : '&type='+encodeURIComponent(currentAttachmentType);
        const data = await request(`/admin/attachments?page=${page}&limit=15${typeParam}&keyword=${encodeURIComponent(keyword)}`);
        document.getElementById('attachments-table').innerHTML = data.list.map(a=>{
            const postCell = a.post_id
                ? `<a href="${BASE_URL}/post.html?id=${a.post_id}" target="_blank" rel="noopener" style="color:var(--info);text-decoration:none;font-weight:600;">#${a.post_id} ↗</a>${a.post_status != 1 ? ' <span class="badge badge-danger">动态已下架</span>' : ''}${a.post_content ? `<div style="font-size:12px;color:var(--text-muted);margin-top:3px;max-width:220px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;">${escapeHtml(a.post_content.slice(0, 30))}</div>` : ''}`
                : '<span style="color:var(--text-muted);">未绑定</span>';
            return `
            <tr><td data-label="ID">${a.id}</td><td data-label="缩略图">${attachmentThumb(a)}</td><td data-label="类型">${a.type==='image'?'图片':(a.type==='video'?'视频':'附件')}</td><td data-label="文件名" data-full title="${escapeHtml(a.filename)}">${escapeHtml(a.filename)}</td><td data-label="用户">${escapeHtml(a.nickname)}</td><td data-label="所属动态" data-full>${postCell}</td><td data-label="大小">${a.size_text}</td>
            <td data-label="状态"><span class="badge ${a.status===1?'badge-success':'badge-danger'}">${a.status===1?'正常':'下架'}</span></td>
            <td data-label="时间">${a.created_at}</td>
            <td data-label="操作" data-actions>
                <button class="btn btn-default" data-action="update-attachment-status" data-id="${a.id}" data-status="${a.status===1?0:1}">${a.status===1?'下架':'上架'}</button>
                <button class="btn btn-danger" data-action="delete-attachment" data-id="${a.id}">删除</button>
            </td></tr>
        `;
        }).join('') || '<tr><td colspan="10" style="text-align:center;padding:40px;">暂无数据</td></tr>';
        renderPagination('attachments-pagination', data.pagination, loadAttachments);
    } catch(e) { showToast(e.message); }
}

export async function updateAttachmentStatus(id, status) {
    try { await request('/admin/attachments/status', {method:'PUT', body:{id,status}}); loadAttachments(currentPage.attachments); showToast('操作成功'); } catch(e){ showToast(e.message); }
}

export async function deleteAttachment(id) {
    if(!await confirmModal('确定删除？此操作不可恢复！')) return;
    try { await request('/admin/attachments?id='+id, {method:'DELETE'}); loadAttachments(currentPage.attachments); showToast('删除成功'); } catch(e){ showToast(e.message); }
}

/**
 * 清理动态孤儿文件：uploads 表里 post_id IS NULL 且 created_at 早于 N 小时前的记录
 * （用户上传了图片/视频/附件但未发布就放弃了，文件常驻在服务器上）
 */
export async function cleanupPostOrphanUploads() {
    const hoursInput = document.getElementById('post-orphan-hours');
    const hours = Math.max(1, parseInt(hoursInput?.value) || 24);
    if (!await confirmModal(`确定要清理 ${hours} 小时前仍未发布绑定的孤儿文件吗？\n此操作不可恢复！`)) return;
    const resultEl = document.getElementById('post-orphan-result');
    resultEl.textContent = '扫描中...';
    try {
        const r = await request('/admin/posts/cleanup-orphan-uploads', { method: 'POST', body: { hours }, timeout: 300000 }); // 物理文件清理较慢，放宽到 5 分钟
        resultEl.innerHTML = `<span style="color:var(--success);">已清理 ${r.deleted_records} 条记录，删除 ${r.deleted_files} 个物理文件，释放 ${r.freed_mb} MB 空间</span>`;
        loadAttachments(currentPage.attachments);
    } catch (e) {
        resultEl.innerHTML = `<span style="color:var(--danger);">${escapeHtml(e.message)}</span>`;
    }
}