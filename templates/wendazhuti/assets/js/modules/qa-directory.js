/**
 * wendazhuti 问答主题 — 分类 / 标签 / 活跃用户 三个总览页的真实数据渲染
 *
 * 硬约束：所有数字、名称、头像均来自站点真实接口，绝不构造示例数据。
 *   - 分类：/app/categories + /posts/timeline（按 category_id 聚合真实问题数）
 *   - 标签：/topics（name + post_count）
 *   - 活跃用户：/site/user-ranking（真实积分与提问数）
 */
import { qaIcon } from './qa-icons.js?v=20261208.1';

const BASE = () => window.HUBLOG_PAGE_BASE || '';

function esc(s) {
  return String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
}

function req(path) {
  const app = window.app;
  return app && typeof app.request === 'function' ? app.request(path) : Promise.reject(new Error('app 未就绪'));
}

/** 通用：请求失败时的空态，不编造任何数据 */
function fail(el, msg = '加载失败，请稍后重试') {
  el.innerHTML = `<div class="empty-state">${qaIcon('i-alert')}<div>${esc(msg)}</div></div>`;
}

/** 取真实时间线问题（一次请求，失败返回空数组，绝不编造） */
async function fetchPosts() {
  try {
    const feed = await req('/posts/timeline?page=1&limit=100');
    return Array.isArray(feed?.list) ? feed.list : (Array.isArray(feed?.posts) ? feed.posts : []);
  } catch (e) { return []; }
}

/** 把真实问题渲染成与首页一致的 q-card 列表 */
function questionCards(posts, cats = []) {
  const catMap = {};
  cats.forEach(c => { catMap[Number(c.id)] = c.name; });
  return posts.map(p => {
    const q = p.question || {};
    const title = (typeof q.question === 'string' && q.question.trim()) ? q.question : (p.title || '未命名问题');
    const summary = String(p.content || '').replace(/<[^>]*>/g, ' ').replace(/\s+/g, ' ').trim();
    const solved = Number(q.status) === 1 || !!q.accepted_answer_id;
    const ans = Number(q.answer_count ?? 0);
    const catName = catMap[Number(p.category_id)] || '';
    const tags = (Array.isArray(p.tags) ? p.tags : [])
      .map(t => (typeof t === 'string' ? t : (t?.name || ''))).filter(Boolean);
    const author = p.user?.nickname || p.user?.username || '';
    const stats = [
      p.view_count ? `<span class="fbtn">${qaIcon('i-eye')} ${p.view_count}</span>` : '',
      p.like_count ? `<span class="fbtn">${qaIcon('i-thumb')} ${p.like_count}</span>` : '',
      `<span class="fbtn">${qaIcon('i-comment')} ${p.comment_count ?? ans}</span>`
    ].join('');
    const badge = solved
      ? `<span class="badge b-solved">${qaIcon('i-check')} 已解决</span>`
      : (ans ? '' : '<span class="badge b-gray">待回答</span>');
    const label = catName || tags[0] || '';
    return `<a class="q-card" href="${BASE()}/p/${Number(p.id)}">
      <div class="q-stat ${solved ? 'solved' : 'open'}"><div class="num">${ans}</div><div class="lbl">${solved ? '已采纳' : '回答'}</div></div>
      <div class="q-main">
        <div class="q-title"><span class="qt-text">${esc(title)}</span>${badge}</div>
        ${summary ? `<p class="q-excerpt">${esc(summary)}</p>` : ''}
        ${label ? `<div class="q-tags"><span class="tag">${esc(label)}</span>${tags.filter(t => t !== label).slice(0, 3).map(t => `<span class="tag">${esc(t)}</span>`).join('')}</div>` : ''}
        <div class="q-foot">
          ${author ? `<span class="q-author">${esc(author)}</span>` : ''}
          ${p.time_ago ? `<span class="meta">${qaIcon('i-clock')} ${esc(p.time_ago)}</span>` : ''}
          <span class="spacer">${stats}</span>
        </div>
      </div>
    </a>`;
  }).join('');
}

/** 问答列表区块（标题 + 真实问题卡片） */
function questionSection(title, sub, posts, cats, moreHref) {
  if (!posts.length) return '';
  return `<section class="dir-section">
    <div class="dir-section-head">
      <div><h3>${esc(title)}</h3>${sub ? `<small>${esc(sub)}</small>` : ''}</div>
      <a class="dir-section-more" href="${esc(moreHref || BASE())}">查看全部${qaIcon('i-chevron')}</a>
    </div>
    <div class="dir-q-list">${questionCards(posts, cats)}</div>
  </section>`;
}

/** 分类总览：真实分类卡片宫格 */
export async function renderCategories(el) {
  try {
    const catData = await req('/app/categories');
    const cats = Array.isArray(catData?.list) ? catData.list : [];
    if (!cats.length) { fail(el, '暂无分类'); return; }

    // 一次拉取全量时间线：既统计各分类真实问题数，也用于下方问答列表
    const posts = await fetchPosts();
    const counts = {};
    posts.forEach(p => { const id = Number(p.category_id || p.cid || 0); if (id) counts[id] = (counts[id] || 0) + 1; });

    const cards = cats.map(c => {
      const id = Number(c.id);
      const count = counts[id];
      return `<a class="dir-card" href="${BASE()}/c/${id}">
        <span class="dir-card-ico">${qaIcon('i-grid')}</span>
        <span class="dir-card-body">
          <strong>${esc(c.name)}</strong>
          <small>${count === undefined ? '浏览该分类下的问答' : count + ' 个问题'}</small>
        </span>
        <span class="dir-card-arrow">${qaIcon('i-chevron')}</span>
      </a>`;
    }).join('');

    el.innerHTML = `<div class="dir-cards">${cards}</div>` +
      questionSection('最新问答', '站内最新发布的真实问题', posts.slice(0, 8), cats, BASE());
  } catch (e) {
    fail(el);
  }
}

/** 标签总览：真实话题云 */
export async function renderTags(el) {
  try {
    const data = await req('/topics');
    const list = Array.isArray(data?.list) ? data.list : (Array.isArray(data) ? data : []);
    const tags = list.map(t => ({
      name: String(typeof t === 'string' ? t : (t.name || t.tag || '')),
      count: Number(typeof t === 'object' ? (t.post_count ?? t.count ?? 0) : 0)
    })).filter(t => t.name);
    if (!tags.length) { fail(el, '暂无话题标签'); return; }

    const max = Math.max(1, ...tags.map(t => t.count));
    const cloud = `<div class="dir-tag-cloud">` + tags.map(t => {
      // 字号按真实 post_count 分档，纯视觉呈现、数值真实
      const scale = t.count / max;
      const size = scale > .75 ? 22 : scale > .5 ? 19 : scale > .25 ? 16 : 14;
      return `<a class="dir-tag" style="font-size:${size}px" href="${BASE()}/topic/${encodeURIComponent(t.name)}" title="${t.count} 个问题">
        ${esc(t.name)}<span class="dir-tag-count">${t.count}</span>
      </a>`;
    }).join('') + `</div>`;

    // 下方补真实问答列表：优先取带标签的问题，按真实浏览量排序
    const posts = await fetchPosts();
    const ranked = [...posts].sort((a, b) => Number(b.view_count || 0) - Number(a.view_count || 0));
    el.innerHTML = cloud + questionSection('热门问答', '站内真实问题 · 按浏览量排序', ranked.slice(0, 8), [], BASE());
  } catch (e) {
    fail(el);
  }
}

/** 活跃用户榜：真实用户排行 */
export async function renderActiveUsers(el) {
  try {
    const data = await req('/site/user-ranking');
    const list = Array.isArray(data) ? data : (Array.isArray(data?.list) ? data.list : []);
    if (!list.length) { fail(el, '暂无用户数据'); return; }

    el.innerHTML = list.map((u, i) => {
      const name = u.nickname || u.username || '用户';
      const avatar = u.avatar
        ? `<img class="dir-avatar" src="${esc(u.avatar)}" alt="">`
        : `<span class="dir-avatar dir-avatar-fallback">${esc(name.slice(0, 1))}</span>`;
      const rankClass = i === 0 ? 'rank-1' : i === 1 ? 'rank-2' : i === 2 ? 'rank-3' : '';
      return `<a class="dir-user" href="${BASE()}/u/${encodeURIComponent(u.username)}">
        <span class="dir-rank ${rankClass}">${i + 1}</span>
        ${avatar}
        <span class="dir-user-main">
          <strong>${esc(name)}</strong>
          <small>${u.bio ? esc(u.bio) : '@' + esc(u.username)}</small>
        </span>
        <span class="dir-user-stat"><b>${Number(u.score || 0)}</b><small>积分</small></span>
        <span class="dir-user-stat"><b>${Number(u.post_count || 0)}</b><small>提问</small></span>
        <span class="dir-user-arrow">${qaIcon('i-chevron')}</span>
      </a>`;
    }).join('');
  } catch (e) {
    fail(el);
  }
}

/** 按 data-page 自动渲染；等待 window.app 就绪（app.js 为后置 module） */
export function initDirectory() {
  const page = document.body.dataset.page;
  const el = document.getElementById('qaDirectory');
  if (!el) return;
  const run = () => {
    if (page === 'categories') renderCategories(el);
    else if (page === 'tags') renderTags(el);
    else if (page === 'active-users') renderActiveUsers(el);
  };
  let tries = 0;
  const wait = () => {
    if (window.app && typeof window.app.request === 'function') { run(); return; }
    if (++tries < 60) setTimeout(wait, 100); // 最多等 6s
    else fail(el, '应用未就绪，请刷新重试');
  };
  wait();
}
