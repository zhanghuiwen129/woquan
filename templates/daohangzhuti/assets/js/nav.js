/* 导航主题扩展页交互：复用 moments 的登录态、CSRF 与请求层。 */
const navPageBase = () => window.HUBLOG_PAGE_BASE || '';
const navEsc = (value) => String(value ?? '').replace(/[&<>"']/g, (ch) => ({
    '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#039;'
}[ch]));

// 站点列表的置顶/推广徽章：置顶需未过期（pin_until 为空视为长期有效），与前台卡片口径一致。
const navStateBadges = (row) => {
    const now = Date.now();
    const pinActive = Number(row.is_pinned) === 1
        && (!row.pin_until || new Date(String(row.pin_until).replace(' ', 'T')).getTime() > now);
    return (pinActive ? '<span class="nav-mini-badge nav-mini-badge--pin">置顶</span>' : '')
        + (Number(row.is_sponsored) === 1 ? '<span class="nav-mini-badge nav-mini-badge--sponsor">推广</span>' : '');
};

async function navAppReady() {
    for (let i = 0; i < 100; i++) {
        if (window.app && window.app.authed !== null) return true;
        await new Promise((resolve) => setTimeout(resolve, 50));
    }
    return false;
}

function navToast(message) {
    if (window.app?.showToast) window.app.showToast(message);
}

function initNavAuth() {
    const params = new URLSearchParams(window.location.search);
    const wantsLogin = params.get('login') === '1';
    const next = params.get('next') || '';
    const sync = () => {
        const loggedIn = !!window.app?.user;
        document.querySelectorAll('.nav-login-btn').forEach((btn) => { btn.hidden = loggedIn; });
        if (loggedIn && next.startsWith('/') && !next.startsWith('//')) {
            window.location.replace(navPageBase() + next);
        }
    };
    document.querySelectorAll('.profile-info').forEach((profile) => {
        new MutationObserver(sync).observe(profile, { attributes: true, attributeFilter: ['style'] });
    });
    sync();

    if (!wantsLogin) return;
    navAppReady().then(() => {
        if (window.app?.authed === false) window.app.openAuthModal();
    });
}

function initNavSearch() {
    document.querySelectorAll('.nav-search').forEach((form) => {
        const input = form.querySelector('input[name="q"]');
        const picker = form.querySelector('[data-engine-picker]');
        let engine = 'site';
        let prefix = '';

        const closeMenu = () => {
            const trigger = picker?.querySelector('.nav-engine-picker__trigger');
            const menu = picker?.querySelector('.nav-engine-picker__menu');
            if (!menu) return;
            menu.hidden = true;
            trigger?.setAttribute('aria-expanded', 'false');
        };
        const applyChoice = (option) => {
            engine = option?.dataset.engine || 'site';
            prefix = option?.dataset.prefix || '';
            const label = option?.dataset.label || '站内';
            picker?.querySelectorAll('.nav-engine-picker__option').forEach((item) => {
                const selected = item === option;
                item.classList.toggle('is-active', selected);
                item.setAttribute('aria-selected', selected ? 'true' : 'false');
            });
            picker?.querySelector('.nav-engine-picker__trigger')
                ?.setAttribute('aria-label', `选择搜索引擎，当前：${label}`);
            if (input) {
                if (!input.dataset.placeholderDefault) {
                    input.dataset.placeholderDefault = input.getAttribute('placeholder') || '';
                }
                input.placeholder = engine === 'site'
                    ? input.dataset.placeholderDefault
                    : `通过 ${label} 搜索（工具、网站或场景）`;
            }
            try {
                localStorage.setItem('navSearchEngine', JSON.stringify({ engine, prefix, label }));
            } catch (_) { /* 隐私模式下忽略持久化失败 */ }
        };

        if (picker) {
            const trigger = picker.querySelector('.nav-engine-picker__trigger');
            const menu = picker.querySelector('.nav-engine-picker__menu');
            trigger?.addEventListener('click', (event) => {
                event.stopPropagation();
                const open = menu?.hidden === true;
                if (menu) menu.hidden = !open;
                trigger.setAttribute('aria-expanded', open ? 'true' : 'false');
            });
            menu?.querySelectorAll('.nav-engine-picker__option').forEach((option) => {
                option.addEventListener('click', (event) => {
                    event.stopPropagation();
                    applyChoice(option);
                    closeMenu();
                    input?.focus();
                });
            });
            document.addEventListener('click', (event) => {
                if (!picker.contains(event.target)) closeMenu();
            });
            document.addEventListener('keydown', (event) => {
                if (event.key === 'Escape') closeMenu();
            });
            try {
                const saved = JSON.parse(localStorage.getItem('navSearchEngine') || 'null');
                if (saved && saved.engine === 'external' && saved.prefix) {
                    const match = Array.from(menu?.querySelectorAll('.nav-engine-picker__option') || [])
                        .find((option) => option.dataset.prefix === saved.prefix);
                    if (match) applyChoice(match);
                }
            } catch (_) { /* 忽略损坏的历史偏好 */ }
        } else {
            // 兼容旧版平铺按钮（浏览器缓存的旧 HTML）
            const tabs = form.querySelectorAll('.nav-engine');
            tabs.forEach((tab) => {
                tab.addEventListener('click', () => {
                    tabs.forEach((item) => {
                        const selected = item === tab;
                        item.classList.toggle('active', selected);
                        item.setAttribute('aria-pressed', selected ? 'true' : 'false');
                    });
                    engine = tab.dataset.engine || 'site';
                    prefix = tab.dataset.prefix || '';
                    input?.focus();
                });
            });
        }
        form.addEventListener('submit', (event) => {
            const q = input?.value.trim() || '';
            if (engine === 'site') return;
            event.preventDefault();
            if (!q) {
                navToast('请输入搜索关键词');
                input?.focus();
                return;
            }
            try {
                const target = prefix.includes('{q}')
                    ? prefix.replaceAll('{q}', encodeURIComponent(q))
                    : prefix + encodeURIComponent(q);
                const url = new URL(target);
                if (!['http:', 'https:'].includes(url.protocol)) throw new Error('unsafe');
                window.open(url.href, '_blank', 'noopener,noreferrer');
            } catch (_) {
                navToast('搜索引擎地址配置不正确');
            }
        });
    });

    document.addEventListener('keydown', (event) => {
        if (event.key !== '/' || event.ctrlKey || event.metaKey || event.altKey) return;
        const target = event.target;
        if (target?.matches('input, textarea, select, [contenteditable="true"]')) return;
        const input = document.getElementById('nav-search-input');
        if (!input) return;
        event.preventDefault();
        input.focus();
    });
}

/**
 * 【2026-12-07 搜索专项 A7】搜索补全下拉：debounce 200ms 调 /api/nav/search-suggest。
 * 仅增强，不替代原生 form submit（爬虫/无 JS 仍走 SSR）。任何异常静默降级。
 */
function initNavSuggest() {
    const input = document.getElementById('nav-search-input');
    const form = document.getElementById('nav-search-form');
    if (!input || !form) return;
    const base = window.HUBLOG_BASE_URL || '/';
    let box = null;
    let timer = null;
    let controller = null;

    const hide = () => { if (box) { box.hidden = true; } };
    const show = (items) => {
        if (!items || !items.length) { hide(); return; }
        if (!box) {
            box = document.createElement('div');
            box.className = 'nav-suggest';
            box.setAttribute('role', 'listbox');
            form.appendChild(box);
        }
        box.innerHTML = '';
        items.forEach((it) => {
            const option = document.createElement('button');
            option.type = 'button';
            option.className = 'nav-suggest__item';
            option.setAttribute('role', 'option');
            option.textContent = it.label || it.value || '';
            option.addEventListener('mousedown', (e) => {
                e.preventDefault();
                input.value = it.value || it.label || '';
                hide();
                form.requestSubmit ? form.requestSubmit() : form.submit();
            });
            box.appendChild(option);
        });
        box.hidden = false;
    };

    input.addEventListener('input', () => {
        const q = input.value.trim();
        if (q.length < 1) { hide(); return; }
        clearTimeout(timer);
        timer = setTimeout(async () => {
            try {
                if (controller) controller.abort();
                controller = new AbortController();
                const url = `${base.replace(/\/$/, '')}/api/nav/search-suggest?q=${encodeURIComponent(q)}`;
                const res = await fetch(url, { signal: controller.signal, credentials: 'omit' });
                if (!res.ok) { hide(); return; }
                const json = await res.json();
                const data = Array.isArray(json?.data) ? json.data : (Array.isArray(json) ? json : []);
                show(data.slice(0, 8));
            } catch (_) { hide(); }
        }, 200);
    });
    input.addEventListener('blur', () => setTimeout(hide, 150));
    input.addEventListener('keydown', (e) => { if (e.key === 'Escape') hide(); });
}

async function initNavSubmit() {
    const form = document.getElementById('nav-submit-form');
    if (!form) return;
    const category = form.elements.category_id;
    try {
        const rows = await window.app.request('/nav/categories');
        category.innerHTML = '<option value="0">未分类</option>' + rows.map((row) =>
            `<option value="${Number(row.id)}">${navEsc(row.name)}</option>`
        ).join('');
    } catch (_) {
        category.innerHTML = '<option value="0">未分类</option>';
    }

    form.addEventListener('submit', async (event) => {
        event.preventDefault();
        const button = form.querySelector('button[type="submit"]');
        const result = document.getElementById('nav-submit-result');
        button.disabled = true;
        result.textContent = '正在提交…';
        try {
            await navAppReady();
            const body = Object.fromEntries(new FormData(form).entries());
            const data = await window.app.request('/nav/submit', { method: 'POST', body });
            form.reset();
            const qLink = document.createElement('a');
            qLink.href = (window.HUBLOG_PAGE_BASE || '') + '/apply-status';
            qLink.textContent = '查询申请状态';
            qLink.style.marginLeft = '8px';
            result.textContent = '';
            result.append(document.createTextNode(data?.id ? `提交成功，申请编号 #${data.id}，审核通过后展示。` : '提交成功，审核通过后展示。'));
            if (data?.id) result.append(qLink);
            result.className = 'nav-form-result success';
        } catch (error) {
            result.textContent = error.message || '提交失败，请稍后重试';
            result.className = 'nav-form-result error';
        } finally {
            button.disabled = false;
        }
    });
}

async function initNavAdmin() {
    const workspace = document.getElementById('nav-admin-workspace');
    if (!workspace) return;
    await navAppReady();
    if (window.app?.authed === false) {
        window.location.replace(navPageBase() + '/?login=1&next=%2Fnavadmin');
        return;
    }
    if (window.app?.user?.role !== 'admin') {
        document.getElementById('nav-admin-denied').hidden = false;
        return;
    }
    workspace.hidden = false;

    let categories = [];
    let sites = [];
    const siteForm = document.getElementById('nav-site-form');
    const categoryForm = document.getElementById('nav-category-form');
    const siteModal = document.getElementById('nav-site-modal');
    const categoryModal = document.getElementById('nav-category-modal');
    const rejectModal = document.getElementById('nav-reject-modal');
    const rejectForm = document.getElementById('nav-reject-form');
    const statusFilter = document.getElementById('nav-admin-status');
    const appStatusFilter = document.getElementById('nav-app-status');
    let applications = [];

    const showError = (error) => {
        const message = error?.message || String(error);
        document.getElementById('nav-admin-message').textContent = message;
        navToast(message);
    };
    const categoryOptions = (selected = 0) => '<option value="0">未分类</option>' + categories.map((row) =>
        `<option value="${Number(row.id)}"${Number(row.id) === Number(selected) ? ' selected' : ''}>${navEsc(row.name)}${Number(row.status) === 1 ? '' : '（停用）'}</option>`
    ).join('');
    const closeModals = () => {
        siteModal.classList.remove('active');
        categoryModal.classList.remove('active');
        rejectModal.classList.remove('active');
    };
    const renderCategories = () => {
        document.getElementById('nav-category-rows').innerHTML = categories.map((row) => `
            <tr>
                <td>${Number(row.id)}</td>
                <td><span class="nav-admin-icon">${navEsc(row.icon || '📁')}</span>${navEsc(row.name)}${row.name_en ? `<small>${navEsc(row.name_en)}</small>` : ''}</td>
                <td>${Number(row.site_count || 0)}</td>
                <td>${Number(row.sort_order || 0)}</td>
                <td><span class="nav-status ${Number(row.status) === 1 ? 'active' : 'pending'}">${Number(row.status) === 1 ? '启用' : '停用'}</span></td>
                <td class="nav-table-actions"><button type="button" data-edit-category="${Number(row.id)}">编辑</button><button type="button" class="danger" data-delete-category="${Number(row.id)}">删除</button></td>
            </tr>`).join('') || '<tr><td colspan="6" class="nav-table-empty">暂无分类</td></tr>';
    };
    const renderSites = () => {
        document.getElementById('nav-site-rows').innerHTML = sites.map((row) => `
            <tr>
                <td>${Number(row.id)}</td>
                <td title="${navEsc(row.url || '')}"><strong>${navEsc(row.name)}</strong>${navStateBadges(row)}<small>${navEsc(row.url)}</small></td>
                <td>${navEsc(row.category_name || '未分类')}</td>
                <td title="${navEsc(row.price || '')}">${navEsc(row.price || '—')}</td>
                <td>${Number(row.sort_order || 0)}</td>
                <td><span class="nav-status ${Number(row.status) === 1 ? 'active' : 'pending'}">${Number(row.status) === 1 ? '公开' : '待审核/停用'}</span></td>
                <td class="nav-table-actions"><button type="button" data-edit-site="${Number(row.id)}">编辑</button><button type="button" class="danger" data-delete-site="${Number(row.id)}">删除</button></td>
            </tr>`).join('') || '<tr><td colspan="7" class="nav-table-empty">暂无站点</td></tr>';
    };
    const renderApplications = () => {
        const statusCls = { 0: 'pending', 1: 'active', 2: 'rejected' };
        document.getElementById('nav-app-rows').innerHTML = applications.map((row) => `
            <tr>
                <td>${Number(row.id)}</td>
                <td title="${navEsc(row.url || '')}"><strong>${navEsc(row.name)}</strong><small>${navEsc(row.url)}</small></td>
                <td>${Number(row.category_id) || '未分类'}</td>
                <td>${navEsc(row.created_at || '')}</td>
                <td title="${navEsc(row.reject_reason || '')}"><span class="nav-status ${statusCls[row.status] || 'pending'}">${navEsc(row.status_text)}</span>${row.reject_reason ? `<small>${navEsc(row.reject_reason)}</small>` : ''}</td>
                <td class="nav-table-actions">${Number(row.status) === 0 ? `<button type="button" data-approve="${Number(row.id)}">通过</button><button type="button" class="danger" data-reject="${Number(row.id)}">驳回</button>` : '—'}</td>
            </tr>`).join('') || '<tr><td colspan="6" class="nav-table-empty">暂无申请</td></tr>';
    };
    const loadApplications = async () => {
        const status = appStatusFilter.value;
        const data = await window.app.request('/nav/admin/applications' + (status !== '' ? '?status=' + encodeURIComponent(status) : ''));
        applications = Array.isArray(data?.list) ? data.list : [];
        renderApplications();
        if (status === '0' || status === '') {
            const pending = status === '0' ? applications.length : applications.filter((a) => Number(a.status) === 0).length;
            document.getElementById('nav-pending-count').textContent = pending ? `(${pending})` : '';
        }
    };
    const loadCategories = async () => {
        categories = await window.app.request('/nav/admin/categories');
        renderCategories();
    };
    const loadSites = async () => {
        const status = statusFilter.value;
        const data = await window.app.request('/nav/admin/sites?limit=200' + (status !== '' ? '&status=' + encodeURIComponent(status) : ''));
        sites = Array.isArray(data?.list) ? data.list : [];
        renderSites();
    };

    const loadPromoPrice = async () => {
        const grid = document.getElementById('nav-promo-price-grid');
        if (!grid) return;
        try {
            const data = await window.app.request('/nav/admin/promotion-price');
            grid.innerHTML = (data?.plans || []).map((p) => `
                <label class="nav-promo-price-item">
                    <span>${p.slot === 'pinned' ? '置顶' : '推广标记'} · ${Number(p.days)}天</span>
                    <input class="form-input" type="number" min="0" max="99999" step="0.01" name="price_${navEsc(p.slot)}_${Number(p.days)}" value="${Number(p.price).toFixed(2)}">
                </label>`).join('');
        } catch (error) { showError(error); }
    };
    const promoPriceForm = document.getElementById('nav-promo-price-form');
    if (promoPriceForm) {
        promoPriceForm.addEventListener('submit', async (event) => {
            event.preventDefault();
            const body = Object.fromEntries(new FormData(promoPriceForm).entries());
            try {
                await window.app.request('/nav/admin/promotion-price', { method: 'POST', body });
                navToast('定价已保存');
            } catch (error) { showError(error); }
        });
    }

    document.querySelectorAll('[data-admin-tab]').forEach((tab) => {
        tab.addEventListener('click', () => {
            document.querySelectorAll('[data-admin-tab]').forEach((item) => item.classList.toggle('active', item === tab));
            document.querySelectorAll('.nav-admin-panel').forEach((panel) => {
                panel.hidden = panel.dataset.adminPanel !== tab.dataset.adminTab;
            });
            if (tab.dataset.adminTab === 'promotion') loadPromoPrice();
        });
    });
    document.querySelectorAll('[data-close-modal]').forEach((button) => button.addEventListener('click', closeModals));
    document.getElementById('nav-add-site').addEventListener('click', () => {
        siteForm.reset();
        siteForm.elements.id.value = '0';
        siteForm.elements.status.value = '1';
        siteForm.elements.category_id.innerHTML = categoryOptions();
        document.getElementById('nav-site-modal-title').textContent = '新增站点';
        siteModal.classList.add('active');
    });
    document.getElementById('nav-add-category').addEventListener('click', () => {
        categoryForm.reset();
        categoryForm.elements.id.value = '0';
        categoryForm.elements.status.value = '1';
        document.getElementById('nav-category-modal-title').textContent = '新增分类';
        categoryModal.classList.add('active');
    });
    statusFilter.addEventListener('change', () => loadSites().catch(showError));
    appStatusFilter.addEventListener('change', () => loadApplications().catch(showError));

    // 申请审核：通过 / 驳回
    document.getElementById('nav-app-rows').addEventListener('click', async (event) => {
        const approve = event.target.closest('[data-approve]');
        const reject = event.target.closest('[data-reject]');
        try {
            if (approve) {
                await window.app.request('/nav/admin/application/review', {
                    method: 'POST', body: { id: Number(approve.dataset.approve), action: 'approve' }
                });
                navToast('已通过并上架');
                await Promise.all([loadApplications(), loadSites(), loadCategories()]);
            }
            if (reject) {
                rejectForm.reset();
                rejectForm.elements.id.value = reject.dataset.reject;
                rejectModal.classList.add('active');
            }
        } catch (error) { showError(error); }
    });
    rejectForm.addEventListener('submit', async (event) => {
        event.preventDefault();
        const button = rejectForm.querySelector('button[type="submit"]');
        button.disabled = true;
        try {
            const body = Object.fromEntries(new FormData(rejectForm).entries());
            body.id = Number(body.id);
            body.action = 'reject';
            await window.app.request('/nav/admin/application/review', { method: 'POST', body });
            closeModals();
            navToast('已驳回');
            await loadApplications();
        } catch (error) { showError(error); }
        finally { button.disabled = false; }
    });

    document.getElementById('nav-site-rows').addEventListener('click', async (event) => {
        const edit = event.target.closest('[data-edit-site]');
        const remove = event.target.closest('[data-delete-site]');
        try {
            if (edit) {
                const row = sites.find((item) => Number(item.id) === Number(edit.dataset.editSite));
                if (!row) return;
                siteForm.reset();
                for (const [key, value] of Object.entries(row)) {
                    const field = siteForm.elements[key];
                    if (!field) continue;
                    if (key === 'pin_until') {
                        // datetime-local 需要 YYYY-MM-DDTHH:mm
                        field.value = value ? String(value).slice(0, 16).replace(' ', 'T') : '';
                        continue;
                    }
                    field.value = ['price_checked_at', 'last_verified_at'].includes(key) ? String(value || '').slice(0, 10) : String(value ?? '');
                }
                siteForm.elements.category_id.innerHTML = categoryOptions(row.category_id);
                siteForm.elements.category_id.value = String(row.category_id || 0);
                document.getElementById('nav-site-modal-title').textContent = `编辑站点 #${row.id}`;
                siteModal.classList.add('active');
            }
            if (remove && window.confirm('确定删除这个站点？此操作不可撤销。')) {
                await window.app.request('/nav/admin/site', { method: 'DELETE', body: { id: Number(remove.dataset.deleteSite) } });
                await Promise.all([loadSites(), loadCategories()]);
                navToast('站点已删除');
            }
        } catch (error) { showError(error); }
    });

    document.getElementById('nav-category-rows').addEventListener('click', async (event) => {
        const edit = event.target.closest('[data-edit-category]');
        const remove = event.target.closest('[data-delete-category]');
        try {
            if (edit) {
                const row = categories.find((item) => Number(item.id) === Number(edit.dataset.editCategory));
                if (!row) return;
                categoryForm.reset();
                ['id', 'name', 'name_en', 'description', 'icon', 'sort_order', 'status'].forEach((key) => {
                    categoryForm.elements[key].value = String(row[key] ?? '');
                });
                document.getElementById('nav-category-modal-title').textContent = `编辑分类 #${row.id}`;
                categoryModal.classList.add('active');
            }
            if (remove && window.confirm('确定删除这个空分类？')) {
                await window.app.request('/nav/admin/category', { method: 'DELETE', body: { id: Number(remove.dataset.deleteCategory) } });
                await loadCategories();
                navToast('分类已删除');
            }
        } catch (error) { showError(error); }
    });

    siteForm.addEventListener('submit', async (event) => {
        event.preventDefault();
        const button = siteForm.querySelector('button[type="submit"]');
        button.disabled = true;
        try {
            const body = Object.fromEntries(new FormData(siteForm).entries());
            ['price_checked_at', 'last_verified_at'].forEach((key) => {
                if (body[key]) body[key] += ' 00:00:00';
            });
            await window.app.request('/nav/admin/site', { method: 'POST', body });
            closeModals();
            await Promise.all([loadSites(), loadCategories()]);
            navToast('站点已保存');
        } catch (error) { showError(error); }
        finally { button.disabled = false; }
    });

    categoryForm.addEventListener('submit', async (event) => {
        event.preventDefault();
        const button = categoryForm.querySelector('button[type="submit"]');
        button.disabled = true;
        try {
            const body = Object.fromEntries(new FormData(categoryForm).entries());
            await window.app.request('/nav/admin/category', { method: 'POST', body });
            closeModals();
            await loadCategories();
            navToast('分类已保存');
        } catch (error) { showError(error); }
        finally { button.disabled = false; }
    });

    try {
        await Promise.all([loadCategories(), loadSites(), loadApplications()]);
    } catch (error) {
        showError(error);
    }
}

async function initNavApplyStatus() {
    const form = document.getElementById('nav-apply-form');
    if (!form) return;
    const result = document.getElementById('nav-apply-result');
    // 支持从查询参数预填（提交成功页跳转过来）
    const params = new URLSearchParams(window.location.search);
    if (params.get('id')) form.elements.id.value = params.get('id');
    if (params.get('url')) form.elements.url.value = params.get('url');
    if (params.get('id') && params.get('url')) form.requestSubmit();

    form.addEventListener('submit', async (event) => {
        event.preventDefault();
        const button = form.querySelector('button[type="submit"]');
        button.disabled = true;
        result.hidden = false;
        result.textContent = '查询中…';
        try {
            await navAppReady();
            const body = Object.fromEntries(new FormData(form).entries());
            const data = await window.app.request('/nav/apply-status?id=' + encodeURIComponent(body.id) + '&url=' + encodeURIComponent(body.url));
            const list = data?.list || [];
            const statusClass = { 0: 'pending', 1: 'active', 2: 'rejected' };
            result.innerHTML = list.map((row) => `
                <div class="nav-apply-card">
                    <div class="nav-apply-card__head"><strong>${navEsc(row.name)}</strong>
                        <span class="nav-status ${statusClass[row.status] || 'pending'}">${navEsc(row.status_text)}</span></div>
                    <div class="nav-apply-card__meta">申请编号 #${Number(row.id)} · 提交于 ${navEsc(row.created_at || '')}</div>
                    ${row.reject_reason ? `<div class="nav-apply-card__reason">驳回原因：${navEsc(row.reject_reason)}</div>` : ''}
                    ${row.status === 1 ? '<div class="nav-apply-card__ok">已上架，感谢你的推荐！</div>' : ''}
                </div>`).join('');
        } catch (error) {
            result.textContent = error.message || '查询失败，请稍后重试';
        } finally {
            button.disabled = false;
        }
    });
}

/**
 * 钱包充值弹窗（网页扫码支付）
 * 后台配置了支付 key 时由推广中心的「充值」按钮唤起。
 */
let navRechargeTimer = null;
async function navOpenRecharge() {
    if (!window.app?.user?.id) return app.openAuthModal();
    // 复用 app 的登录弹窗容器结构，自建一个独立弹层
    let mask = document.getElementById('nav-recharge-modal');
    if (!mask) {
        mask = document.createElement('div');
        mask.id = 'nav-recharge-modal';
        mask.className = 'nav-recharge-mask';
        mask.addEventListener('click', (e) => { if (e.target === mask) navCloseRecharge(); });
        document.body.appendChild(mask);
    }
    mask.innerHTML = `
        <div class="nav-recharge-dialog">
            <div class="nav-recharge-hd"><h3>钱包充值</h3><button type="button" class="nav-recharge-x" onclick="navCloseRecharge()" aria-label="关闭">✕</button></div>
            <div class="nav-recharge-body" id="nav-recharge-body">
                <div class="nav-recharge-loading">加载支付方式…</div>
            </div>
        </div>`;
    mask.style.display = '';
    const body = mask.querySelector('#nav-recharge-body');

    let cfg;
    try {
        cfg = await window.app.request('/pay/recharge-config');
    } catch (e) {
        body.innerHTML = '<div class="nav-recharge-tip">充值配置加载失败，请稍后重试。</div>';
        return;
    }
    if (!cfg.qr_enabled || !cfg.qr_methods?.length) {
        body.innerHTML = '<div class="nav-recharge-empty">'
            + '<div class="nav-recharge-empty__icon">¥</div>'
            + '<strong>在线充值暂未开放</strong>'
            + '<p>' + navEsc(cfg.hint || '站长尚未开启在线充值，当前无法自助充值。') + '</p>'
            + '<span>如需充值，请联系站长手动入账。</span>'
            + '</div>';
        return;
    }

    const amounts = Array.isArray(cfg.amounts) && cfg.amounts.length ? cfg.amounts : [10, 30, 50, 100, 200, 500];
    body.innerHTML = `
        <div class="nav-recharge-field">
            <span class="nav-recharge-label">充值金额</span>
            <div class="nav-recharge-amounts">
                ${amounts.map((a, i) => `<button type="button" class="nav-recharge-amt${i === 0 ? ' on' : ''}" data-amt="${Number(a)}">¥${Number(a)}</button>`).join('')}
            </div>
            <label class="nav-recharge-custom">自定义金额 <input type="number" id="nav-recharge-amount" min="${Number(cfg.min_amount || 1)}" max="${Number(cfg.max_amount || 5000)}" step="0.01" value="${Number(amounts[0])}"></label>
        </div>
        <div class="nav-recharge-field">
            <span class="nav-recharge-label">支付方式</span>
            <div class="nav-recharge-methods">
                ${cfg.qr_methods.map((m, i) => `<button type="button" class="nav-recharge-method${i === 0 ? ' on' : ''}" data-method="${navEsc(m.key)}">${navEsc(m.label)}</button>`).join('')}
            </div>
        </div>
        <button type="button" class="btn btn-primary nav-recharge-submit" id="nav-recharge-submit">立即充值</button>
        <p class="nav-recharge-hint">${navEsc(cfg.hint || '支付完成后余额自动到账。')}</p>
        <div class="nav-recharge-qr" id="nav-recharge-qr" hidden></div>`;

    let chosenAmt = Number(amounts[0]);
    let chosenMethod = cfg.qr_methods[0].key;
    body.querySelectorAll('.nav-recharge-amt').forEach((b) => {
        b.addEventListener('click', () => {
            body.querySelectorAll('.nav-recharge-amt').forEach((x) => x.classList.toggle('on', x === b));
            chosenAmt = Number(b.dataset.amt);
            body.querySelector('#nav-recharge-amount').value = chosenAmt;
        });
    });
    body.querySelector('#nav-recharge-amount').addEventListener('input', (e) => {
        chosenAmt = Number(e.target.value || 0);
        body.querySelectorAll('.nav-recharge-amt').forEach((x) => x.classList.toggle('on', Number(x.dataset.amt) === chosenAmt));
    });
    body.querySelectorAll('.nav-recharge-method').forEach((b) => {
        b.addEventListener('click', () => {
            body.querySelectorAll('.nav-recharge-method').forEach((x) => x.classList.toggle('on', x === b));
            chosenMethod = b.dataset.method;
        });
    });

    body.querySelector('#nav-recharge-submit').addEventListener('click', async (e) => {
        const btn = e.currentTarget;
        const min = Number(cfg.min_amount || 1), max = Number(cfg.max_amount || 5000);
        if (!(chosenAmt >= min && chosenAmt <= max)) {
            app.showToast('充值金额需在 ' + min + ' ~ ' + max + ' 元之间');
            return;
        }
        btn.disabled = true;
        btn.textContent = '生成二维码…';
        try {
            const res = await window.app.request('/pay/recharge-create', {
                method: 'POST',
                body: { amount: chosenAmt, method: chosenMethod },
            });
            const qr = res.qr_code || '';
            if (!qr) throw new Error('未获取到支付二维码');
            const qrBox = body.querySelector('#nav-recharge-qr');
            qrBox.hidden = false;
            qrBox.innerHTML = `
                <div class="nav-recharge-qr-title">请用${chosenMethod.indexOf('alipay') === 0 ? '支付宝' : '微信'}扫码支付</div>
                <div class="nav-recharge-qr-img">${typeof window.QRCodeSVG === 'function'
                    ? window.QRCodeSVG(qr, { size: 200, margin: 2 })
                    : '<span class="nav-recharge-tip">二维码组件未加载</span>'}</div>
                <div class="nav-recharge-qr-meta">订单 ${navEsc(res.order_no || '')} · ¥${Number(res.amount || chosenAmt).toFixed(2)}</div>
                <div class="nav-recharge-qr-status" id="nav-recharge-status">等待支付…</div>`;
            btn.textContent = '等待支付中';
            navPollRecharge(res.order_no, body, btn);
        } catch (err) {
            app.showToast(err.message || '下单失败，请稍后重试');
            btn.disabled = false;
            btn.textContent = '立即充值';
        }
    });
}

function navPollRecharge(orderNo, body, btn) {
    if (navRechargeTimer) clearInterval(navRechargeTimer);
    let tries = 0;
    navRechargeTimer = setInterval(async () => {
        tries++;
        if (tries > 60 || !document.body.contains(body)) {
            clearInterval(navRechargeTimer);
            navRechargeTimer = null;
            return;
        }
        try {
            const rows = await window.app.request('/pay/recharge-orders?limit=20');
            const list = Array.isArray(rows) ? rows : (rows?.list || []);
            const hit = list.find((r) => r.order_no === orderNo);
            const st = body.querySelector('#nav-recharge-status');
            if (hit && hit.status === 'paid') {
                clearInterval(navRechargeTimer);
                navRechargeTimer = null;
                if (st) { st.textContent = '支付成功，余额已到账'; st.className = 'nav-recharge-qr-status ok'; }
                if (btn) { btn.textContent = '充值成功'; }
                if (typeof window.navPromoRefreshBalance === 'function') window.navPromoRefreshBalance();
                app.showToast('充值成功，余额已到账');
            } else if (st) {
                st.textContent = '等待支付…（' + tries + '）';
            }
        } catch (_) { /* 轮询失败继续 */ }
    }, 2000);
}

function navCloseRecharge() {
    if (navRechargeTimer) { clearInterval(navRechargeTimer); navRechargeTimer = null; }
    const mask = document.getElementById('nav-recharge-modal');
    if (mask) mask.style.display = 'none';
}

// 本文件以 <script type="module"> 加载，顶层函数不会自动成为 window 属性。
// 充值按钮/关闭按钮用的是内联 onclick（在全局作用域求值），必须显式暴露，否则点击无任何反应。
window.navOpenRecharge = navOpenRecharge;
window.navCloseRecharge = navCloseRecharge;

/**
 * 推广中心（/promotion）：选站点 → 选档位 → 购买 → 我的推广。
 * 预设站点无归属人，任何登录用户都可推广；用户申请站点仅本人可推广（服务端最终校验）。
 */
async function initPromotionCenter() {
    const root = document.getElementById('nav-promo-center');
    if (!root) return;
    await navAppReady();
    if (!window.app?.user?.id) {
        root.innerHTML = '<div class="nav-empty"><strong>请先登录</strong><span>登录后即可为站点购买推广位。</span>'
            + '<button type="button" class="btn btn-primary" onclick="app.openAuthModal()">登录</button></div>';
        return;
    }

    let plans = [];
    try {
        const data = await window.app.request('/nav/promotion/price');
        plans = data?.plans || [];
    } catch (_) { /* 定价接口失败时提示 */ }
    if (!plans.length) {
        root.innerHTML = '<div class="nav-empty"><strong>推广位暂未开放</strong><span>请联系站长配置定价。</span></div>';
        return;
    }

    root.innerHTML = `
        <section class="nav-promo-account">
            <div class="nav-promo-account__eyebrow">MY ACCOUNT</div>
            <div class="nav-promo-account__grid">
                <div class="nav-promo-wallet" id="promo-wallet">
                    <div class="nav-promo-wallet__top">
                        <span class="nav-promo-wallet__label">我的钱包余额</span>
                        <button type="button" class="nav-promo-wallet__recharge" id="promo-recharge" onclick="navOpenRecharge()">充值</button>
                    </div>
                    <strong class="nav-promo-wallet__balance" id="promo-balance">¥0.00</strong>
                    <span class="nav-promo-wallet__sub" id="promo-points-tip"></span>
                </div>
                <div class="nav-promo-account__mine">
                    <div class="nav-promo-account__mine-head">
                        <h2>我的推广</h2>
                        <p>本人已购买的曝光位记录</p>
                    </div>
                    <div class="nav-promo__mine" id="promo-mine"><div class="promo-site-empty">加载中…</div></div>
                </div>
            </div>
        </section>
        <div class="nav-promo-center__grid">
            <section class="nav-promo__card">
                <div class="nav-promo__head"><h2>1. 选择站点</h2><p>输入名称或网址搜索，也可从列表中选择。</p></div>
                <input type="search" id="promo-site-q" class="nav-promo__input" placeholder="搜索站点名称或网址" autocomplete="off">
                <div class="promo-site-list" id="promo-site-list"><div class="promo-site-empty">加载中…</div></div>
                <p class="promo-site-picked" id="promo-site-picked" hidden></p>
            </section>
            <section class="nav-promo__card">
                <div class="nav-promo__head"><h2>2. 购买曝光位</h2><p>服务端统一定价，到期自动下架。</p></div>
                <div class="nav-promo__plans">${plans.map((p, i) => `
                    <label class="nav-promo__plan">
                        <input type="radio" name="promo-plan" value="${navEsc(p.slot)}_${Number(p.days)}" ${i === 0 ? 'checked' : ''}>
                        <span class="nav-promo__plan-name">${p.slot === 'pinned' ? '置顶' : '推广标记'} · ${Number(p.days)}天</span>
                        <span class="nav-promo__plan-price">¥${Number(p.price).toFixed(2)}</span>
                    </label>`).join('')}</div>
                <div class="nav-promo__row">
                    <label>置顶竞价分 <input type="number" id="promo-bid" min="0" max="999999" value="0"></label>
                    <label>使用积分抵扣 <input type="number" id="promo-points" min="0" value="0"></label>
                </div>
                <button type="button" class="btn btn-primary nav-promo__buy" id="promo-buy">立即购买</button>
                <p class="nav-promo__result" id="promo-result" hidden></p>
            </section>
        </div>`;

    const listEl = root.querySelector('#promo-site-list');
    const pickedEl = root.querySelector('#promo-site-picked');
    const resultEl = root.querySelector('#promo-result');
    const buyBtn = root.querySelector('#promo-buy');
    let selectedSiteId = 0;
    let selectedName = '';

    const renderSites = (rows) => {
        if (!rows.length) { listEl.innerHTML = '<div class="promo-site-empty">没有匹配的站点</div>'; return; }
        listEl.innerHTML = rows.map((s) => `
            <button type="button" class="promo-site-item${Number(s.id) === selectedSiteId ? ' selected' : ''}" data-id="${Number(s.id)}" data-name="${navEsc(s.name)}">
                <span class="promo-site-item__name">${navEsc(s.name)}</span>
                <span class="promo-site-item__url">${navEsc(String(s.url || '').replace(/^https?:\/\//, '').slice(0, 40))}</span>
            </button>`).join('');
        listEl.querySelectorAll('.promo-site-item').forEach((btn) => {
            btn.addEventListener('click', () => {
                selectedSiteId = Number(btn.dataset.id || 0);
                selectedName = btn.dataset.name || '';
                pickedEl.hidden = false;
                pickedEl.textContent = '已选择：' + selectedName;
                listEl.querySelectorAll('.promo-site-item').forEach((b) => b.classList.toggle('selected', b === btn));
            });
        });
    };

    const loadSites = async (q = '') => {
        try {
            const data = await window.app.request('/nav/sites?limit=50' + (q ? '&q=' + encodeURIComponent(q) : ''));
            const rows = Array.isArray(data) ? data : (data?.list || []);
            renderSites(rows);
        } catch (_) {
            listEl.innerHTML = '<div class="promo-site-empty">站点列表加载失败，请重试</div>';
        }
    };

    const renderMine = async () => {
        const mine = root.querySelector('#promo-mine');
        try {
            const rows = await window.app.request('/nav/promotion/mine');
            const active = (rows || []).filter((r) => r.status === 'active' && new Date(r.expire_at) > new Date());
            if (!active.length) { mine.innerHTML = '<div class="promo-site-empty">暂无生效中的推广</div>'; return; }
            mine.innerHTML = active.map((r) => `
                <div class="nav-promo__mine-item">${navEsc(r.site_name || ('站点#' + r.site_id))} · ${r.slot_type === 'pinned' ? '置顶' : '推广标记'} ${Number(r.days)}天
                    <span>到期 ${navEsc(String(r.expire_at).slice(0, 16))}</span></div>`).join('');
        } catch (_) {
            mine.innerHTML = '<div class="promo-site-empty">推广记录加载失败</div>';
        }
    };

    let searchTimer = null;
    root.querySelector('#promo-site-q').addEventListener('input', (e) => {
        clearTimeout(searchTimer);
        const q = e.target.value.trim();
        searchTimer = setTimeout(() => loadSites(q), 300);
    });

    buyBtn.addEventListener('click', async () => {
        if (!selectedSiteId) { resultEl.hidden = false; resultEl.textContent = '请先选择要推广的站点'; return; }
        const checked = root.querySelector('input[name="promo-plan"]:checked');
        if (!checked) { resultEl.hidden = false; resultEl.textContent = '请选择推广档位'; return; }
        const [slotType, days] = checked.value.split('_');
        buyBtn.disabled = true;
        resultEl.hidden = false;
        resultEl.textContent = '下单中…';
        try {
            const data = await window.app.request('/nav/promotion/buy', {
                method: 'POST',
                body: {
                    site_id: selectedSiteId,
                    slot_type: slotType,
                    days: Number(days),
                    bid: Number(root.querySelector('#promo-bid').value || 0),
                    use_points: Number(root.querySelector('#promo-points').value || 0),
                    request_id: 'np' + Date.now() + Math.random().toString(36).slice(2, 10),
                },
            });
            resultEl.textContent = `购买成功：${selectedName} · 到期 ${navEsc(String(data.expire_at).slice(0, 16))}，实付 ¥${Number(data.pay_amount).toFixed(2)}`;
            resultEl.className = 'nav-promo__result success';
            renderMine();
        } catch (error) {
            resultEl.textContent = error.message || '下单失败，请稍后重试';
            resultEl.className = 'nav-promo__result error';
        } finally {
            buyBtn.disabled = false;
        }
    });

    // 钱包余额 + 充值入口（后台配置了支付 key 才显示充值按钮）
    window.navPromoRefreshBalance = async function () {
        try {
            const w = await window.app.request('/pay/wallet?limit=1');
            const el = root.querySelector('#promo-balance');
            if (el) el.textContent = '¥' + Number(w.balance || 0).toFixed(2);
            const pt = root.querySelector('#promo-points-tip');
            if (pt) pt.textContent = w.points ? ('可用积分 ' + Number(w.points)) : '';
        } catch (_) { /* 余额加载失败不阻断推广功能 */ }
    };
    window.navPromoRefreshBalance();
    // 充值入口常驻显示：具体支付方式是否可用由 navOpenRecharge() 打开弹窗时读配置判断，
    // 未配 key 时在弹窗内给出明确提示，避免用户找不到入口。
    loadSites();
    renderMine();
}

function initNavIconFallback() {
    // 站点图标走远程 favicon：网络好就显示官方图标；主源失败依次换备用源，全失败才回退首字母。
    const fallback = (img) => {
        if (!img.isConnected || img.dataset.iconFallbackDone === '1') return;
        img.dataset.iconFallbackDone = '1';
        const span = document.createElement('span');
        span.className = img.dataset.fallbackVariant === 'abbr' ? 'dyn-node-abbr' : 'nav-row__avatar';
        span.textContent = img.dataset.iconFallback || '';
        img.replaceWith(span);
    };
    // 按 SSR 下发的候选源顺序换图；换到最后一个仍失败才回退首字母。
    const tryNextSource = (img) => {
        if (!img.isConnected || img.dataset.iconFallbackDone === '1') return;
        const sources = (img.dataset.faviconSources || '').split('|').filter(Boolean);
        const idx = Number(img.dataset.faviconSourceIdx || '0');
        if (idx + 1 < sources.length) {
            img.dataset.faviconSourceIdx = String(idx + 1);
            img.src = sources[idx + 1];
            return;
        }
        fallback(img);
    };
    document.addEventListener('error', (event) => {
        const img = event.target;
        if (img instanceof HTMLImageElement && img.hasAttribute('data-icon-fallback')) tryNextSource(img);
    }, true);
    const sweep = () => {
        document.querySelectorAll('img[data-icon-fallback]:not([data-icon-fallback-done])').forEach((img) => {
            if (!img.complete || img.naturalWidth !== 0) return; // complete 且无图像 = 明确失败；仍在加载的不误杀
            const box = img.getBoundingClientRect();
            if (box.top >= window.innerHeight + 200 || box.bottom <= -200) return;
            tryNextSource(img);
        });
    };
    // 注册前就可能已加载失败，立即补扫一次；之后只补扫明确失败的，不再强制回退仍在加载的图标。
    sweep();
    setTimeout(sweep, 4000);
    setTimeout(sweep, 12000);
}

/**
 * 首页卡片入场动效：卡片在首屏下方，加载即播用户根本看不到。
 * 用 IntersectionObserver 在卡片进入视口时逐张加 .fx-in 触发，每批错峰 40ms。
 * 只对「简洁导航首页 + 非 static + 未开启减少动态效果」生效；
 * 不支持 IO 时直接全部显示，绝不把卡片永久藏起来。
 */
function initHomeCardFx() {
    if (document.body.dataset.page !== 'nav-home') return;
    if (!document.body.classList.contains('home-style-simple')) return;
    if (document.body.classList.contains('home-fx-static')) return;
    if (window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches) return;
    const rows = [...document.querySelectorAll('.nav-feed--grid .nav-row')];
    if (!rows.length || !('IntersectionObserver' in window)) return;

    // JS 已接管：此刻起未进入视口的卡片才允许被 CSS 藏起来
    document.body.classList.add('fx-ready');

    const reveal = (row, i) => {
        row.style.setProperty('--fx-i', String(Math.min(i, 7)));
        row.classList.add('fx-in');
    };
    const io = new IntersectionObserver((entries) => {
        // 同一批进入视口的卡片按出现顺序错峰
        const entering = entries.filter((e) => e.isIntersecting)
            .sort((a, b) => a.boundingClientRect.top - b.boundingClientRect.top || a.boundingClientRect.left - b.boundingClientRect.left);
        entering.forEach((e, i) => { reveal(e.target, i); io.unobserve(e.target); });
    }, { rootMargin: '0px 0px -8% 0px', threshold: 0.01 });
    rows.forEach((row) => io.observe(row));
}

document.addEventListener('DOMContentLoaded', () => {
    initNavIconFallback();
    initHomeCardFx();
    initNavAuth();
    initNavSearch();
    initNavSuggest();
    if (document.body.dataset.page === 'nav-submit') initNavSubmit();
    if (document.body.dataset.page === 'nav-apply-status') initNavApplyStatus();
    if (document.body.dataset.page === 'nav-admin') initNavAdmin();
    if (document.body.dataset.page === 'nav-promotion') initPromotionCenter();
});
