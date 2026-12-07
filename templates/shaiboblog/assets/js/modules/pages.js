/**
 * shaiboblog 独立导航页：分类 / 标签 / 关于
 * 全部走真实后端接口，无演示数据。
 * - categories.html → /app/categories（公开分类列表）
 * - tags.html       → /topics（真实话题，回退 post_tags 使用量）
 * - about.html      → /site/config（站点名称与简介）
 */
import { PAGE_PATH } from './config.js?v=20261116.12';
import { escapeHtml } from './utils.js?v=20261116.12';

const esc = escapeHtml;

/* ==================== 归档页 ==================== */

function archiveMonthKey(post) {
    const raw = String(post && (post.created_at || post.time_ago) || '');
    const m = raw.match(/^(\d{4})[-/](\d{1,2})/);
    if (m) return m[1] + '-' + String(m[2]).padStart(2, '0');
    return '';
}

function archiveTitle(post) {
    return String(post && post.title || '').trim()
        || String(post && post.content || '').replace(/!\[[^\]]*\]\([^)]*\)/g, '')
            .replace(/\[\[media:[^\]]+\]\]/g, '').replace(/<[^>]+>/g, '')
            .replace(/[#*_`>]/g, '').replace(/\s+/g, ' ').trim().slice(0, 48)
        || '无题';
}

/**
 * 归档页：公开时间线分页拉全量（上限 500 条，避免恶意大站卡死），按年-月分组。
 * 只认 created_at 真实时间，不编造日期；年份 tab 可筛选。
 */
export async function renderArchive(app) {
    const years = document.getElementById('archiveYears');
    const timeline = document.getElementById('archiveTimeline');
    if (!years || !timeline) return;
    app.refreshSidebars([]);
    const posts = [];
    try {
        for (let page = 1; page <= 25; page++) {
            const d = await app.request(`/posts/timeline?page=${page}&limit=20`);
            const list = (d && d.list) || [];
            posts.push(...list);
            const pg = d && d.pagination;
            if (!pg || pg.page >= pg.pages || !list.length) break;
        }
    } catch (e) {
        timeline.innerHTML = '<div class="empty-state">归档加载失败，请稍后重试</div>';
        return;
    }
    if (!posts.length) {
        years.innerHTML = '';
        timeline.innerHTML = '<div class="empty-state">还没有文章可归档</div>';
        return;
    }

    // groups: { 'YYYY-MM': [post, ...] }，按时间倒序
    const groups = new Map();
    for (const post of posts) {
        const key = archiveMonthKey(post);
        if (!key) continue;
        if (!groups.has(key)) groups.set(key, []);
        groups.get(key).push(post);
    }
    const months = [...groups.keys()].sort().reverse();
    const yearList = [...new Set(months.map(k => k.slice(0, 4)))].sort().reverse();

    years.innerHTML = [
        `<button class="archive-year active" data-year="all">全部 <em>${posts.length}</em></button>`,
        ...yearList.map(y => `<button class="archive-year" data-year="${esc(y)}">${esc(y)} <em>${posts.filter(p => archiveMonthKey(p).startsWith(y)).length}</em></button>`),
    ].join('');

    const drawTimeline = (year) => {
        const visible = months.filter(k => year === 'all' || k.startsWith(year));
        timeline.innerHTML = visible.map(key => {
            const [y, m] = key.split('-');
            const items = groups.get(key).slice().sort((a, b) =>
                String(b.created_at || '').localeCompare(String(a.created_at || '')));
            return `<section class="archive-group" data-month="${esc(key)}">
              <header class="archive-group-head">
                <span class="archive-mon">${esc(y)} 年 ${Number(m)} 月</span>
                <span class="archive-count">${items.length} 篇</span>
              </header>
              <ul class="archive-posts">${items.map(p => {
                const date = String(p.created_at || p.time_ago || '').replace('T', ' ').slice(0, 10);
                return `<li><a href="${esc(PAGE_PATH + '/p/' + encodeURIComponent(p.id))}" data-spa="1">
                    <time>${esc(date)}</time><span class="archive-post-title">${esc(archiveTitle(p))}</span>
                  </a></li>`;
              }).join('')}</ul>
            </section>`;
        }).join('');
    };
    drawTimeline('all');

    years.querySelectorAll('.archive-year').forEach(btn => {
        btn.addEventListener('click', () => {
            years.querySelectorAll('.archive-year').forEach(b => b.classList.toggle('active', b === btn));
            drawTimeline(btn.getAttribute('data-year'));
        });
    });
}

/** 分类聚合页：一级分类 + 子分类，点击进 /c/{id} */
export async function renderCategories(app) {
    const grid = document.getElementById('catGrid');
    if (!grid) return;
    // 侧栏（分类/归档/最新/标签云）是公共区块，需显式填充
    app.refreshSidebars([]);
    try {
        const d = await app.request('/app/categories');
        const list = (d && d.list) || [];
        if (!list.length) {
            grid.innerHTML = '<div class="empty-state">暂无分类</div>';
            return;
        }
        const roots = list.filter(c => Number(c.parent_id) === 0);
        const childrenOf = id => list.filter(c => Number(c.parent_id) === Number(id));
        const card = c => {
            const kids = childrenOf(c.id);
            const url = PAGE_PATH + '/c/' + encodeURIComponent(c.id);
            return `<a class="cat-card" href="${esc(url)}" data-home-anchor-skip>
                <span class="cat-card-mark" aria-hidden="true">#</span>
                <span class="cat-card-name">${esc(c.name)}</span>
                ${kids.length ? `<span class="cat-card-sub">${kids.map(k => esc(k.name)).join(' · ')}</span>` : ''}
                <svg class="cat-card-arrow" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M9 6l6 6-6 6"/></svg>
            </a>`;
        };
        grid.innerHTML = (roots.length ? roots : list).map(card).join('');
    } catch (e) {
        grid.innerHTML = '<div class="empty-state">分类加载失败，请稍后重试</div>';
    }
}

/** 标签页：真实话题列表，点击进 /topic/{name} */
export async function renderTags(app) {
    const box = document.getElementById('pageTagCloud');
    if (!box) return;
    app.refreshSidebars([]);
    try {
        const d = await app.request('/topics?limit=60');
        const list = (d && (d.list || d.items)) || [];
        if (!list.length) {
            box.innerHTML = '<div class="empty-state">暂无标签</div>';
            return;
        }
        const max = Math.max.apply(null, list.map(t => Number(t.post_count) || 0).concat([1]));
        box.innerHTML = list.map(t => {
            const name = String(t.name || '').trim();
            if (!name) return '';
            const count = Number(t.post_count) || 0;
            const level = count / max > 0.66 ? 'lg' : (count / max > 0.33 ? 'md' : 'sm');
            const url = PAGE_PATH + '/topic/' + encodeURIComponent(name);
            return `<a class="tag-chip tag-${level}" href="${esc(url)}" data-home-anchor-skip>
                <span class="tag-hash">#</span>${esc(name)}<span class="tag-count">${count}</span>
            </a>`;
        }).join('');
    } catch (e) {
        box.innerHTML = '<div class="empty-state">标签加载失败，请稍后重试</div>';
    }
}

/** 关于页：展示站点真实配置 + 主题定位 */
export function renderAbout(app) {
    const nameEl = document.getElementById('aboutSiteName');
    const descEl = document.getElementById('aboutSiteDesc');
    const metaEl = document.getElementById('aboutMeta');
    if (!nameEl) return;
    app.refreshSidebars([]);
    const cfg = app.siteConfig || {};
    const name = cfg.site_name || cfg.siteName || window.document.title || '本站';
    const desc = cfg.site_desc || cfg.description || cfg.site_description || '记录与分享。';
    nameEl.textContent = String(name);
    descEl.textContent = String(desc);
    if (metaEl) {
        metaEl.innerHTML = [
            ['站点名称', String(name)],
            ['站点简介', String(desc)],
            ['内容形式', '图文文章'],
        ].map(([k, v]) => `<div class="about-meta-row"><span>${esc(k)}</span><b>${esc(v)}</b></div>`).join('');
    }
}

/* ==================== 图片查看器（灯箱） ==================== */
let lbState = { list: [], index: 0 };

function lbEl() {
    let box = document.getElementById('galleryLightbox');
    if (box) return box;
    box = document.createElement('div');
    box.id = 'galleryLightbox';
    box.className = 'gallery-lightbox';
    box.setAttribute('role', 'dialog');
    box.setAttribute('aria-modal', 'true');
    box.innerHTML = `
      <div class="lb-backdrop" data-lb-close></div>
      <button type="button" class="lb-close" data-lb-close aria-label="关闭">×</button>
      <button type="button" class="lb-nav lb-prev" data-lb-prev aria-label="上一张">‹</button>
      <figure class="lb-stage">
        <img class="lb-image" alt="">
        <figcaption class="lb-caption"><span class="lb-name"></span><span class="lb-count"></span></figcaption>
      </figure>
      <button type="button" class="lb-nav lb-next" data-lb-next aria-label="下一张">›</button>`;
    document.body.appendChild(box);
    box.addEventListener('click', e => {
        if (e.target.closest('[data-lb-close]')) closeLightbox();
        else if (e.target.closest('[data-lb-prev]')) lbStep(-1);
        else if (e.target.closest('[data-lb-next]')) lbStep(1);
    });
    return box;
}

function lbRender() {
    const box = document.getElementById('galleryLightbox');
    if (!box) return;
    const item = lbState.list[lbState.index];
    if (!item) return;
    const img = box.querySelector('.lb-image');
    img.src = item.url;
    img.alt = item.name || '图片';
    box.querySelector('.lb-name').textContent = item.name || '图片';
    box.querySelector('.lb-count').textContent = `${lbState.index + 1} / ${lbState.list.length}`;
    const multi = lbState.list.length > 1;
    box.querySelector('.lb-prev').style.display = multi ? '' : 'none';
    box.querySelector('.lb-next').style.display = multi ? '' : 'none';
}

function lbStep(delta) {
    if (!lbState.list.length) return;
    lbState.index = (lbState.index + delta + lbState.list.length) % lbState.list.length;
    lbRender();
}

function openLightbox(list, index) {
    lbState = { list: list || [], index: index || 0 };
    const box = lbEl();
    box.classList.add('open');
    document.body.classList.add('lb-open');
    lbRender();
    if (!lbKeyBound) {
        document.addEventListener('keydown', e => {
            if (!document.getElementById('galleryLightbox')?.classList.contains('open')) return;
            if (e.key === 'Escape') closeLightbox();
            else if (e.key === 'ArrowLeft') lbStep(-1);
            else if (e.key === 'ArrowRight') lbStep(1);
        });
        lbKeyBound = true;
    }
}

let lbKeyBound = false;

function closeLightbox() {
    const box = document.getElementById('galleryLightbox');
    if (!box) return;
    box.classList.remove('open');
    document.body.classList.remove('lb-open');
    const img = box.querySelector('.lb-image');
    if (img) img.src = '';
}

/* ==================== 404 页 ==================== */

/**
 * 软 404：FrontRouter 对未知路径回退首页模板（框架侧已带 noindex），
 * 这里在前端把首页主区替换成 404 提示。仅当确定是未知路径时调用，
 * 静态预览（.html 直开）与所有已知路由都不会进来。
 */
export function renderSoftNotFound(app) {
    const feed = document.getElementById('feed');
    const hero = document.getElementById('hero');
    const head = document.querySelector('.list-head h2');
    const sub = document.querySelector('.list-head .list-sub');
    const loadMore = document.getElementById('load-more');
    if (hero) hero.style.display = 'none';
    if (head) head.textContent = '页面未找到';
    if (sub) sub.textContent = '// SIGNAL LOST';
    if (loadMore) loadMore.style.display = 'none';
    if (feed) {
        feed.innerHTML = `<div class="soft-404">
          <div class="soft-404-code">404</div>
          <p>这个地址不存在，或者内容已经搬家了。</p>
          <div class="soft-404-actions">
            <a class="btn-ghost" href="${esc(PAGE_PATH + '/')}" data-home>返回首页</a>
            <a class="btn-ghost" href="${esc(PAGE_PATH + '/archive')}">查看归档</a>
            <a class="btn-ghost" href="${esc(PAGE_PATH + '/search')}">搜索文章</a>
          </div>
        </div>`;
    }
}

/** 未找到页：热门文章走真实榜单，搜索框与顶栏同规则跳转 */
export async function renderNotFound(app) {
    const hot = document.getElementById('notfoundHot');
    const form = document.getElementById('notfoundSearchForm');
    const input = document.getElementById('notfoundSearchInput');
    if (form && input) {
        form.addEventListener('submit', e => {
            e.preventDefault();
            const q = input.value.trim();
            if (q) location.href = PAGE_PATH + '/search?q=' + encodeURIComponent(q);
        });
    }
    if (!hot) return;
    try {
        const d = await app.request('/posts/popular?type=likes&limit=6');
        const list = (d && (d.list || d.items)) || [];
        if (!list.length) { hot.innerHTML = '<li class="empty-state">暂无热门文章</li>'; return; }
        hot.innerHTML = list.map(p => {
            const title = String(p.title || '').trim()
                || String(p.content || '').replace(/!\[[^\]]*\]\([^)]*\)/g, '').replace(/<[^>]+>/g, '')
                    .replace(/[#*_`>]/g, '').replace(/\s+/g, ' ').trim().slice(0, 40) || '无题';
            return `<li><a href="${esc(PAGE_PATH + '/p/' + encodeURIComponent(p.id))}" data-spa="1">
                <span>${esc(title)}</span><em>${Number(p.like_count) || 0} 赞</em></a></li>`;
        }).join('');
    } catch (e) {
        hot.innerHTML = '<li class="empty-state">热门文章加载失败</li>';
    }
}

/* ==================== 独立图库（V106，需登录）==================== */
/* 与上面文章配图相册不同：这是用户主动上传、可分组管理自己的图片库。 */

const mgrState = { albums: [], album: null, page: 1, hasMore: true, loading: false };

function mgrGalleryKey(a) {
    return a === null ? 'all' : String(a);
}

/** 相册 tabs：全部 / 未分组 / 各分组。点击切换筛选 */
async function mgrRenderAlbums(app) {
    const box = document.getElementById('galleryMgrAlbums');
    if (!box) return;
    try {
        const d = await app.request('/gallery/albums');
        mgrState.albums = (d && d.list) || [];
        const tabs = [{ id: null, name: '全部', count: null }];
        const ungrouped = mgrState.albums.length; // 计数由图片列表自行统计，此处仅占位
        tabs.push({ id: 0, name: '未分组', count: null });
        for (const a of mgrState.albums) tabs.push({ id: a.id, name: a.name, count: a.image_count });
        box.innerHTML = tabs.map(t => {
            const key = mgrGalleryKey(t.id);
            const active = key === mgrGalleryKey(mgrState.album) ? ' active' : '';
            const badge = t.count === null ? '' : `<em>${Number(t.count) || 0}</em>`;
            const rename = t.id > 0 ? `<button class="album-edit" data-album-edit="${t.id}" title="重命名">✎</button><button class="album-del" data-album-del="${t.id}" title="删除相册">×</button>` : '';
            return `<span class="album-tab${active}" data-album="${esc(key)}">${esc(t.name)}${badge}${rename}</span>`;
        }).join('');
        box.querySelectorAll('[data-album]').forEach(el => {
            el.addEventListener('click', e => {
                // 相册标签是「筛选切换」：必须阻止冒泡，否则可能被图片查看器的
                // 委托点击误判为「查看图片」，一点相册就弹出灯箱
                e.preventDefault();
                e.stopPropagation();
                if (e.target.closest('[data-album-edit]') || e.target.closest('[data-album-del]')) return;
                const key = el.getAttribute('data-album');
                mgrState.album = key === 'all' ? null : Number(key);
                mgrState.page = 1;
                mgrState.hasMore = true;
                closeLightbox();
                mgrRenderAlbums(app);
                mgrRenderImages(app);
            });
        });
        box.querySelectorAll('[data-album-edit]').forEach(btn => {
            btn.addEventListener('click', () => mgrPromptAlbum(app, Number(btn.getAttribute('data-album-edit'))));
        });
        box.querySelectorAll('[data-album-del]').forEach(btn => {
            btn.addEventListener('click', () => mgrDeleteAlbum(app, Number(btn.getAttribute('data-album-del'))));
        });
    } catch (e) {
        if (e.code === 401) { app.goLogin(); return; }
        box.innerHTML = `<span class="empty-state">相册加载失败 · <a href="javascript:;" id="mgrAlbumsRetry">重试</a></span>`;
        const retry = document.getElementById('mgrAlbumsRetry');
        if (retry) retry.onclick = () => mgrRenderAlbums(app);
    }
}

/** 图片网格：按当前相册筛选，分页加载 */
async function mgrRenderImages(app, append = false) {
    const grid = document.getElementById('galleryMgrGrid');
    if (!grid) return;
    if (mgrState.loading || (!append && !mgrState.hasMore && mgrState.page > 1)) return;
    mgrState.loading = true;
    const more = document.getElementById('galleryMgrMore');
    if (more) more.style.display = 'none';
    try {
        let url = `/gallery/images?page=${mgrState.page}&limit=20`;
        if (mgrState.album !== null) url += `&album=${mgrState.album}`;
        const d = await app.request(url);
        const list = (d && d.list) || [];
        if (!append) grid.innerHTML = '';
        if (!list.length && !append) {
            grid.innerHTML = '<div class="empty-state">还没有图片，点「上传图片」添加第一张吧</div>';
        } else {
            grid.insertAdjacentHTML('beforeend', list.map(mgrImageItem).join(''));
            mgrBindImageActions(app);
        }
        const pg = d && d.pagination;
        mgrState.hasMore = pg ? pg.page < pg.pages : false;
        if (mgrState.hasMore) mgrState.page++;
        if (more) {
            more.style.display = mgrState.hasMore ? 'block' : 'none';
            more.textContent = mgrState.hasMore ? '加载更多' : '';
            more.onclick = mgrState.hasMore ? () => mgrRenderImages(app, true) : null;
        }
    } catch (e) {
        if (e.code === 401) { app.goLogin(); return; }
        if (!append) grid.innerHTML = '<div class="empty-state">图片加载失败，请稍后重试</div>';
        if (more) { more.style.display = 'block'; more.textContent = '加载失败，点击重试'; more.onclick = () => mgrRenderImages(app, true); }
    } finally {
        mgrState.loading = false;
    }
}

function mgrImageItem(img) {
    const id = Number(img.id);
    const albumOpts = ['<option value="0">未分组</option>']
        .concat(mgrState.albums.map(a => `<option value="${a.id}"${Number(img.album_id) === Number(a.id) ? ' selected' : ''}>${esc(a.name)}</option>`))
        .join('');
    return `<div class="gallery-mgr-item" data-img="${id}">
        <a href="${esc(img.url)}" class="gallery-view-trigger" data-view="${id}" title="查看大图">
            <img src="${esc(img.url)}" alt="${esc(img.filename || '图片')}" loading="lazy">
        </a>
        <div class="gallery-mgr-cap">
            <span class="gallery-mgr-name" title="${esc(img.filename || '')}">${esc(img.filename || '未命名')}</span>
            <span class="gallery-mgr-ops">
                <select class="gallery-mgr-move" data-move="${id}" title="移动到相册">${albumOpts}</select>
                <button type="button" class="gallery-mgr-del" data-del="${id}" title="删除">×</button>
            </span>
        </div>
    </div>`;
}

function mgrBindImageActions(app) {
    const grid = document.getElementById('galleryMgrGrid');
    if (!grid || grid.dataset.bound === '1') return; // 一次性委托，避免重复渲染累积监听
    grid.dataset.bound = '1';
    grid.addEventListener('click', async e => {
        // 只有点图片缩略图本身才开灯箱；其余（删除按钮等）各走各的分支
        const trigger = e.target.closest('.gallery-view-trigger');
        if (trigger) {
            e.preventDefault();
            const imgs = Array.from(grid.querySelectorAll('.gallery-mgr-item')).map(el => {
                const a = el.querySelector('.gallery-view-trigger');
                const image = el.querySelector('img');
                return {
                    id: Number(el.getAttribute('data-img')),
                    url: a ? a.getAttribute('href') : '',
                    name: image ? image.getAttribute('alt') : '图片',
                };
            });
            const idx = imgs.findIndex(x => String(x.id) === String(trigger.getAttribute('data-view')));
            openLightbox(imgs, idx < 0 ? 0 : idx);
            return;
        }
        const delBtn = e.target.closest('[data-del]');
        if (delBtn) {
            const id = Number(delBtn.getAttribute('data-del'));
            if (!window.confirm('确定删除这张图片？')) return;
            try {
                await app.request('/gallery/images?id=' + id, { method: 'DELETE' });
                app.showToast('已删除');
                mgrState.page = 1; mgrState.hasMore = true;
                mgrRenderImages(app); mgrRenderAlbums(app);
            } catch (err) { app.showToast(err.message || '删除失败'); }
        }
    });
    grid.addEventListener('change', async e => {
        const sel = e.target.closest('[data-move]');
        if (!sel) return;
        const id = Number(sel.getAttribute('data-move'));
        const album = Number(sel.value);
        try {
            await app.request('/gallery/move', { method: 'POST', body: { id, album } });
            app.showToast('已移动');
            mgrRenderAlbums(app);
        } catch (err) { app.showToast(err.message || '移动失败'); }
    });
}

async function mgrPromptAlbum(app, id = 0) {
    const existing = id > 0 ? mgrState.albums.find(a => Number(a.id) === id) : null;
    const name = window.prompt('相册名称', existing ? existing.name : '');
    if (name === null) return;
    const trimmed = String(name).trim();
    if (!trimmed) { app.showToast('相册名称不能为空'); return; }
    try {
        if (id > 0) {
            await app.request('/gallery/albums', { method: 'PUT', body: { id, name: trimmed } });
            app.showToast('已重命名');
        } else {
            await app.request('/gallery/albums', { method: 'POST', body: { name: trimmed } });
            app.showToast('相册已创建');
        }
        mgrRenderAlbums(app);
    } catch (e) { app.showToast(e.message || '保存失败'); }
}

async function mgrDeleteAlbum(app, id) {
    if (!window.confirm('删除相册？相册内的图片会移回「未分组」，不会被删除。')) return;
    try {
        await app.request('/gallery/albums?id=' + id, { method: 'DELETE' });
        app.showToast('相册已删除');
        if (mgrState.album === id) mgrState.album = null;
        mgrState.page = 1; mgrState.hasMore = true;
        mgrRenderAlbums(app); mgrRenderImages(app);
    } catch (e) { app.showToast(e.message || '删除失败'); }
}

async function mgrUpload(app, files) {
    if (!files || !files.length) return;
    for (const file of files) {
        if (file.size > 10 * 1024 * 1024) { app.showToast(`${file.name} 超过 10MB，已跳过`); continue; }
        const fd = new FormData();
        fd.append('image', file);
        if (mgrState.album !== null && mgrState.album > 0) fd.append('album', String(mgrState.album));
        app.showToast('上传中…');
        try {
            await app.request('/gallery/upload', { method: 'POST', body: fd });
            app.showToast('已上传');
        } catch (e) { app.showToast(e.message || '上传失败'); }
    }
    mgrState.page = 1; mgrState.hasMore = true;
    mgrRenderImages(app); mgrRenderAlbums(app);
}

/** 独立图库页入口 */
export async function renderGalleryManage(app) {
    if (!app.checkAuth()) { app.goLogin(); return; }
    app.refreshSidebars([]);
    const uploadBtn = document.getElementById('galleryMgrUpload');
    const fileInput = document.getElementById('galleryMgrFile');
    if (uploadBtn && fileInput) {
        uploadBtn.onclick = () => fileInput.click();
        fileInput.onchange = () => { mgrUpload(app, Array.from(fileInput.files || [])); fileInput.value = ''; };
    }
    const newBtn = document.getElementById('galleryMgrNewAlbum');
    if (newBtn) newBtn.onclick = () => mgrPromptAlbum(app, 0);
    mgrState.album = null; mgrState.page = 1; mgrState.hasMore = true; mgrState.loading = false;
    await mgrRenderAlbums(app);
    await mgrRenderImages(app);
}
