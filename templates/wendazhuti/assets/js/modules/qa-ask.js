/**
 * wendazhuti 提问页
 * 所有数据来自站点真实接口：
 *   - 分类：GET /app/categories
 *   - 提交：POST /posts（post_type=question）
 * 不含任何示例数据或本地假分类。
 */

const msg = document.getElementById('qaAskMsg');
const getApp = () => window.app || null;

function say(text, ok) {
    if (!msg) return;
    msg.textContent = text;
    msg.style.color = ok ? '#12A150' : '#E5484D';
}

function escapeHtml(s) {
    return String(s).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
}

/** 加载真实分类（公开接口，游客可读） */
async function loadCategories() {
    const sel = document.getElementById('qaAskCat');
    const app = getApp();
    if (!sel || !app) return;
    try {
        const data = await app.request('/app/categories');
        const list = Array.isArray(data?.list) ? data.list : [];
        sel.innerHTML = '<option value="0">不指定分类</option>' +
            list.map(c => `<option value="${Number(c.id)}">${escapeHtml(c.name || '')}</option>`).join('');
    } catch (e) {
        sel.innerHTML = '<option value="0">分类加载失败，可不选分类直接提问</option>';
    }
}

/** 等待 app.js 完成初始化（登录态与 CSRF 由它负责） */
function waitAppReady(cb, tries) {
    const app = getApp();
    if ((app && app.csrfToken) || (tries > 60)) { cb(); return; }
    setTimeout(() => waitAppReady(cb, (tries || 0) + 1), 100);
}

waitAppReady(() => {
    loadCategories();
    const app = getApp();

    if (!app || !app.checkAuth || !app.checkAuth()) {
        say('请先登录后再提问');
        if (app && app.openAuthModal) app.openAuthModal();
    }

    const form = document.getElementById('qaAskForm');
    form?.addEventListener('submit', async (e) => {
        e.preventDefault();
        const title = document.getElementById('qaAskTitle').value.trim();
        const desc = document.getElementById('qaAskDesc').value.trim();
        const catId = Number(document.getElementById('qaAskCat').value || 0);
        const tags = document.getElementById('qaAskTags').value
            .split(/[,，]/).map(t => t.trim()).filter(Boolean).slice(0, 5);

        if (title.length < 5) { say('问题标题至少 5 个字'); return; }
        if (desc.length > 2000) { say('问题描述不能超过 2000 字'); return; }
        const cur = getApp();
        if (!cur || !cur.checkAuth || !cur.checkAuth()) {
            say('请先登录后再提问');
            if (cur && cur.openAuthModal) cur.openAuthModal();
            return;
        }

        const content = desc ? title + '\n\n' + desc : title;
        const body = { post_type: 'question', question: title, content, category_id: catId };
        if (tags.length) body.tags = tags;

        const btn = form.querySelector('button[type="submit"]');
        if (btn) { btn.disabled = true; btn.textContent = '提交中…'; }
        try {
            const res = await cur.request('/posts', { method: 'POST', body });
            const id = res?.id || res?.post?.id;
            say('发布成功，正在跳转…', true);
            setTimeout(() => {
                const base = window.HUBLOG_PAGE_BASE || '';
                location.assign(base + (id ? '/p/' + id : '/'));
            }, 600);
        } catch (err) {
            say(err?.message || '发布失败，请稍后重试');
            if (btn) { btn.disabled = false; btn.textContent = '发布问题'; }
        }
    });

    document.getElementById('qaAskCancel')?.addEventListener('click', () => history.back());
}, 0);
