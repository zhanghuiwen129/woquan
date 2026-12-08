/**
 * wendazhuti 问答主题增强模块
 *
 * 硬性约束：本模块只做「筛选 / 展示 / 视觉」增强，绝不构造任何示例数据。
 * 所有问题、回答、统计均来自 app 已加载的真实接口数据（/posts/timeline、/posts/detail）。
 */

const LS_ELDER = 'qa-elder-mode';
const LS_FILTER = 'qa-feed-filter';

/** 适老化初始化（CSS 变量切换 + 状态持久化） */
export function initElderMode() {
    try {
        if (localStorage.getItem(LS_ELDER) === '1') {
            document.body.classList.add('elder');
        }
    } catch (e) { /* 隐私模式下忽略 */ }
    document.querySelectorAll('.qa-elder-btn').forEach(btn => {
        // 公共顶栏 qa-topnav.js 已做委托绑定，这里只在尚未绑定时补绑，避免重复切换
        if (btn.dataset.qaElderBound) return;
        btn.dataset.qaElderBound = '1';
        btn.addEventListener('click', () => {
            const on = !document.body.classList.contains('elder');
            document.body.classList.toggle('elder', on);
            btn.classList.toggle('on', on);
            btn.textContent = on ? '标准模式' : '老年模式';
            try { localStorage.setItem(LS_ELDER, on ? '1' : '0'); } catch (e) {}
        });
    });
    const cur = document.body.classList.contains('elder');
    document.querySelectorAll('.qa-elder-btn').forEach(btn => {
        btn.classList.toggle('on', cur);
        if (cur) btn.textContent = '标准模式';
    });
}

/**
 * 问题流筛选：基于真实已渲染的 .moment-item 节点做显示切换。
 * filter 取值：all / solved / pending / answered / unanswered
 * 判定依据全部来自卡片内真实 DOM（tp-state-done / tp-answer），无硬编码。
 */
export function initFeedFilter() {
    const tabsWrap = document.getElementById('qaFeedTabs');
    if (!tabsWrap) return;
    const list = document.getElementById('moments-list');
    if (!list) return;

    const apply = (filter) => {
        let shown = 0;
        Array.from(list.querySelectorAll('.moment-item')).forEach(card => {
            const block = card.querySelector('.tp-block.tp-question');
            // 非问答帖一律不显示：本主题是问答社区
            if (!block) { card.style.display = 'none'; return; }
            const solved = !!block.querySelector('.tp-state-done');
            const hasAnswer = !!block.querySelector('.tp-answer') || !!block.querySelector('.tp-state-done');
            let ok = true;
            if (filter === 'solved') ok = solved;
            else if (filter === 'pending') ok = !solved;
            else if (filter === 'answered') ok = hasAnswer && !solved;
            else if (filter === 'unanswered') ok = !hasAnswer;
            card.style.display = ok ? '' : 'none';
            if (ok) shown++;
        });
        renderEmpty(list, shown);
        try { localStorage.setItem(LS_FILTER, filter); } catch (e) {}
    };

    tabsWrap.addEventListener('click', (e) => {
        const btn = e.target.closest('.qa-ftab');
        if (!btn) return;
        tabsWrap.querySelectorAll('.qa-ftab').forEach(b => b.classList.remove('active'));
        btn.classList.add('active');
        apply(btn.dataset.filter || 'all');
    });

    // 新内容加载后重新应用当前筛选（MutationObserver 只观察子节点变化，不构造数据）
    // URL ?filter= 优先于 localStorage，供顶栏「已解决 / 待解答」直达链接使用
    const urlFilter = new URLSearchParams(window.location.search).get('filter');
    const validFilters = ['all', 'solved', 'pending', 'answered', 'unanswered'];
    let saved = 'all';
    try { saved = localStorage.getItem(LS_FILTER) || 'all'; } catch (e) {}
    const current = validFilters.includes(urlFilter) ? urlFilter : saved;
    const activeBtn = tabsWrap.querySelector(`.qa-ftab[data-filter="${current}"]`);
    if (activeBtn) {
        tabsWrap.querySelectorAll('.qa-ftab').forEach(b => b.classList.remove('active'));
        activeBtn.classList.add('active');
    }
    apply(current);
    new MutationObserver(() => apply(current)).observe(list, { childList: true });
}

/** 真实空状态：没有任何匹配问题时显示提示，不填充示例内容 */
function renderEmpty(list, shown) {
    let empty = list.querySelector('.qa-empty');
    if (shown === 0) {
        if (!empty) {
            empty = document.createElement('div');
            empty.className = 'qa-empty';
            empty.textContent = '当前筛选条件下暂无问题，换个条件看看，或登录后提出第一个问题。';
            list.appendChild(empty);
        }
        empty.style.display = '';
    } else if (empty) {
        empty.style.display = 'none';
    }
}

/** Hero / 顶栏搜索：跳转到站点真实搜索页 */
export function initSearch() {
    document.querySelectorAll('[data-qa-search]').forEach(form => {
        if (form.dataset.qaSearchBound) return;
        form.dataset.qaSearchBound = '1';
        form.addEventListener('submit', (e) => {
            e.preventDefault();
            const input = form.querySelector('input');
            const kw = input && input.value.trim();
            if (!kw) return;
            const base = window.HUBLOG_PAGE_BASE || '';
            // 注意：站内 search.js 读取的参数名是 q（与 FrontRouter 一致），不能用 keyword
            window.location.assign(base + '/search?q=' + encodeURIComponent(kw));
        });
    });
}

/* 提问入口 [data-qa-ask] 已由 qa-topnav.js 的 document 级委托统一处理 */

/* ==================== 原型布局：侧栏真实数据 + 快捷入口 ==================== */

/** 侧栏：分类/标签/统计，全部来自站点真实公开接口 */
export async function initPrototypeSidebar() {
    // 部分扩展页的内联 module 可能先于 app.js 执行，等待 app 就绪后再取真实数据
    for (let i = 0; i < 60 && (!window.app || typeof window.app.request !== 'function'); i++) {
        await new Promise(r => setTimeout(r, 100));
    }
    const app = window.app;
    if (!app || typeof app.request !== 'function') return;

    const catBox = document.getElementById('qaSideCategories');
    const tagBox = document.getElementById('qaSideTags');
    const statBox = document.getElementById('qaSideStats');
    const base = window.HUBLOG_PAGE_BASE || '';

    // 分类：真实 /app/categories
    if (catBox) {
        try {
            const data = await app.request('/app/categories');
            const list = Array.isArray(data?.list) ? data.list : [];
            catBox.innerHTML = list.length
                ? list.slice(0, 8).map((c, i) =>
                    `<div class="rank-item" onclick="location.assign('${base}/c/${Number(c.id)}')">
                       <span class="rank-no">${i + 1}</span><span class="rk-t">${escapeHtml(c.name || '')}</span>
                     </div>`).join('')
                : '<div class="notice-item">暂无分类</div>';
        } catch (e) {
            catBox.innerHTML = '<div class="notice-item">分类加载失败</div>';
        }
    }

    // 标签：真实 /topics（站点公开话题接口，返回 name/post_count）
    if (tagBox || document.getElementById('qa-hero-hotwords')) {
        try {
            const data = await app.request('/topics');
            const list = Array.isArray(data?.list) ? data.list : (Array.isArray(data) ? data : []);
            const tags = list.map(t => (typeof t === 'string' ? t : (t.name || t.tag || ''))).filter(Boolean);
            if (tagBox) {
                tagBox.innerHTML = tags.length
                    ? tags.slice(0, 16).map(name => `<a class="tag" href="${base}/search?q=${encodeURIComponent(name)}">${escapeHtml(name)}</a>`).join('')
                    : '<div class="notice-item">暂无标签</div>';
            }
            // 搜索页 Hero 热门搜索：同一批真实话题，不再编造热词
            const hotBox = document.getElementById('qa-hero-hotwords');
            if (hotBox) {
                hotBox.innerHTML = tags.length
                    ? `<span>热门搜索：</span>` + tags.slice(0, 8).map(name =>
                        `<button type="button" data-qa-hotword="${escapeHtml(name)}">${escapeHtml(name)}</button>`).join('')
                    : '';
            }
        } catch (e) {
            if (tagBox) tagBox.innerHTML = '<div class="notice-item">标签加载失败</div>';
        }
    }

    // 统计：真实 /site/stats（失败则显示 0，绝不编造数字）
    if (statBox) {
        let stats = null;
        for (const path of ['/site/stats', '/app/stats']) {
            try { stats = await app.request(path); if (stats) break; } catch (e) {}
        }
        const rows = [
            ['问题总数', 'stats-total-posts'],
            ['回答总数', 'stats-total-comments'],
            ['注册用户', 'stats-total-users']
        ];
        statBox.innerHTML = rows.map(([label, id]) =>
            `<div class="notice-item" style="justify-content:space-between;cursor:default;">
               <span>${label}</span><b id="${id}">—</b></div>`).join('');
        if (stats) {
            const v = (k) => stats[k] ?? stats?.data?.[k] ?? '—';
            const set = (id, val) => { const el = document.getElementById(id); if (el) el.textContent = val; };
            set('stats-total-posts', v('total_posts'));
            set('stats-total-comments', v('total_comments'));
            set('stats-total-users', v('total_users'));
        }
    }
}

function escapeHtml(s) {
    return String(s).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
}

/** 六宫格 / 热词：走真实筛选与搜索，不做假跳转 */
export function bindPrototypeEntries() {
    document.querySelectorAll('[data-qa-filter]').forEach(el => {
        if (el.dataset.qaFilterBound) return;
        el.dataset.qaFilterBound = '1';
        el.addEventListener('click', (e) => {
            e.preventDefault();
            const f = el.dataset.qaFilter;
            const tabs = document.getElementById('qaFeedTabs');
            const btn = tabs?.querySelector(`.qa-ftab[data-filter="${f}"]`);
            if (btn) { btn.click(); btn.scrollIntoView({ behavior: 'smooth', block: 'center' }); }
        });
    });
    document.querySelectorAll('[data-qa-hotword]').forEach(el => {
        if (el.dataset.qaHotwordBound) return;
        el.dataset.qaHotwordBound = '1';
        el.addEventListener('click', (e) => {
            e.preventDefault();
            const kw = el.dataset.qaHotword;
            const base = window.HUBLOG_PAGE_BASE || '';
            location.assign(base + '/search?q=' + encodeURIComponent(kw));
        });
    });
    // [data-qa-link] / [data-qa-ask] / 登录态 / 老年模式统一由 qa-topnav.js 的 document 级委托处理
}

/** 顶部导航：登录态显示真实用户 */
export function initPrototypeNav() {
    // 登录态更新已并入公共顶栏 qa-topnav.js；保留本函数仅为兼容旧调用
}
