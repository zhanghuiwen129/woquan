/**
 * wendazhuti 问答主题 — 通用页面原型外壳
 *
 * 职责：为 18 骨架页中除首页/详情/提问外的页面，统一套用高保真原型的
 *       顶栏 + 两栏布局 + 真实数据侧栏 + 面包屑，并把真实问题列表卡片
 *       原地改造成原型 q-card 结构。
 *
 * 硬约束：只重排 DOM、只读取页面已渲染的真实数据或站点真实接口，
 *         绝不构造任何示例/假数据。分类、标签、统计全部走 qa.js 的真实请求。
 */
import { initPrototypeSidebar, bindPrototypeEntries } from './qa.js?v=20261210.2';
import { applyPrototypeCards } from './qa-layout.js';
import { qaIcon } from './qa-icons.js?v=20261208.1';

const BASE = () => window.HUBLOG_PAGE_BASE || '';

/** 各骨架页的真实中文标题（来自页面自身语义，非内容假数据） */
const TITLES = {
  home: '首页', post: '问题详情', ask: '我要提问', search: '搜索结果',
  category: '问题分类', topic: '话题标签', pinned: '我的提问',
  categories: '问题分类', tags: '话题标签', 'active-users': '活跃用户',
  favorites: '我的收藏', user: '用户主页', followers: '粉丝列表', following: '关注列表',
  messages: '消息中心', chat: '私信', circles: '圈子', circle: '圈子详情',
  points: '积分中心', wallet: '我的钱包', go: '安全提示', 'reset-password': '重置密码'
};

/** 按当前路径判定页面 key（覆盖 /u/{name}/followers 等二级路径） */
function currentKey() {
  const parts = window.location.pathname.replace(/\/+$/, '').replace(/\.html$/, '').split('/').filter(Boolean);
  if (!parts.length || parts[0] === 'index') return 'home';
  const first = parts[0];
  // 用户主页及其子页：/u/admin → user，/u/admin/followers → followers，/u/admin/following → following
  if (first === 'u') {
    if (parts[2] === 'followers') return 'followers';
    if (parts[2] === 'following') return 'following';
    return 'user';
  }
  // 无用户名前缀的粉丝/关注页
  if (first === 'followers' || first === 'following') return first;
  // 分类页 /c/{id} → category，话题页 /topic/{name} → topic，详情 /p/{id} → post
  if (first === 'c') return 'category';
  if (first === 'p') return 'post';
  return first;
}

function esc(s) {
  return String(s == null ? '' : s).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
}

/** 原型侧栏：分类/标签/统计，由 qa.js 的 initPrototypeSidebar 填真实数据 */
function buildSide() {
  const side = document.createElement('aside');
  side.className = 'side qa-side';
  side.id = 'qaSide';
  side.innerHTML = `
    <div class="side-card"><div class="side-title"><span class="qa-ico" style="color:var(--primary)">${qaIcon('i-grid')}</span>问题分类</div><div id="qaSideCategories" class="rank-list"><div class="notice-item">加载中…</div></div></div>
    <div class="side-card"><div class="side-title"><span class="qa-ico" style="color:var(--orange)">${qaIcon('i-tag')}</span>热门标签</div><div id="qaSideTags" class="tag-cloud"><div class="notice-item">加载中…</div></div></div>
    <div class="side-card"><div class="side-title"><span class="qa-ico" style="color:var(--green)">${qaIcon('i-compass')}</span>站点统计</div><div id="qaSideStats" class="rank-list"><div class="notice-item">加载中…</div></div></div>`;
  return side;
}

/**
 * 功能头：每个页面突出自身核心功能（标题 + 说明 + 关键操作）。
 * 只展示页面语义与真实动态标题，不构造任何示例数据。
 */
const PAGE_HEADERS = {
  search:   { icon: 'i-search', title: '搜索结果', desc: '搜索站内真实问题与用户', action: '我要提问' },
  category: { icon: 'i-grid', title: '问题分类', desc: '按分类浏览站内的真实问题', action: '我要提问' },
  topic:    { icon: 'i-tag', title: '话题标签', desc: '围绕话题发现相关问题', action: '我要提问' },
  categories:   { icon: 'i-grid', title: '问题分类', desc: '按分类浏览站内真实问答', action: '我要提问' },
  tags:         { icon: 'i-tag', title: '话题标签', desc: '按真实话题发现相关问题', action: '我要提问' },
  'active-users':{ icon: 'i-trophy', title: '活跃用户', desc: '社区真实活跃度与积分排行', action: null },
  pinned:   { icon: 'i-file', title: '我的提问', desc: '你发布的问题都在这里', action: '我要提问' },
  favorites:{ icon: 'i-star', title: '我的收藏', desc: '你收藏的问题都在这里', action: '我要提问' },
  user:     { icon: 'i-user', title: '用户主页', desc: '查看该成员的提问与回答', action: null },
  followers:{ icon: 'i-user-plus', title: '粉丝列表', desc: '关注该成员的社区成员', action: null },
  following:{ icon: 'i-user-check', title: '关注列表', desc: '该成员关注的社区成员', action: null },
  messages: { icon: 'i-bell', title: '消息中心', desc: '查看通知与私信', action: null },
  circles:  { icon: 'i-grid', title: '圈子', desc: '按兴趣聚集的讨论圈', action: null },
  circle:   { icon: 'i-grid', title: '圈子详情', desc: '圈子内的真实讨论', action: null },
  chat:     { icon: 'i-msg', title: '私信', desc: '与社区成员一对一交流', action: null },
  points:   { icon: 'i-gift', title: '积分中心', desc: '签到、积分任务与积分记录', action: null },
  wallet:   { icon: 'i-compass', title: '我的钱包', desc: '余额、积分与流水记录', action: null }
};

/** 动态标题元素 id：这些元素由页面内联脚本写入真实分类名/话题名/用户名 */
const DYNAMIC_TITLE_IDS = ['category-title', 'topic-title', 'follow-list-title', 'circle-title', 'header-title'];

function buildPageHeader(key) {
  const cfg = PAGE_HEADERS[key];
  if (!cfg) return null;
  const h = document.createElement('section');
  h.className = 'qa-page-header';
  h.innerHTML = `
    <div class="qph-icon">${qaIcon(cfg.icon)}</div>
    <div class="qph-main">
      <h1>${esc(cfg.title)}</h1>
      <p>${esc(cfg.desc)}</p>
      <div class="qph-dynamic" hidden></div>
    </div>
    ${cfg.action ? `<button class="btn btn-primary qph-action" type="button" data-qa-ask>${esc(cfg.action)}</button>` : ''}`;
  return h;
}

/** 同步页面内联脚本写入的真实标题（分类名/话题名/用户名）到功能头 */
function watchDynamicTitle() {
  const dyn = document.querySelector('.qa-page-header .qph-dynamic');
  if (!dyn) return;
  const update = () => {
    for (const id of DYNAMIC_TITLE_IDS) {
      const el = document.getElementById(id);
      if (!el) continue;
      const text = el.textContent?.trim();
      if (!text || text === '分类' || text === '话题' || text === '粉丝' || text === '关注' || text === '圈子') continue;
      dyn.textContent = '当前：' + text;
      dyn.hidden = false;
      return;
    }
    dyn.hidden = true;
  };
  update();
  DYNAMIC_TITLE_IDS.forEach(id => {
    const el = document.getElementById(id);
    if (!el) return;
    try { new MutationObserver(update).observe(el, { childList: true, characterData: true, subtree: true }); } catch (e) {}
  });
  window.addEventListener('hublog:timeline-rendered', update);
}

/** 面包屑：首页 / 当前页 */
function buildCrumb(title) {
  const c = document.createElement('div');
  c.className = 'crumb qa-shell-crumb';
  c.innerHTML = `<a href="${BASE()}/">首页</a> <span style="color:var(--t3)">/</span> <span style="color:var(--t2)">${esc(title)}</span>`;
  return c;
}

/** 主内容区包成原型白卡 feed-card（列表页 / 内容页通用） */
function wrapFeedCard(main) {
  if (main.querySelector(':scope > .qa-shell-feed')) return;
  // 已存在的原型卡片容器不重复包装
  const feed = document.createElement('div');
  feed.className = 'feed-card qa-shell-feed';
  // 把 main 内除遮罩层/toast/评论栏/图片查看器以外的“内容块”移入白卡
  const KEEP_OUTSIDE = /^(modal-overlay|toast|image-viewer|comment-input-bar|bottom-nav)/;
  const nodes = Array.from(main.childNodes).filter(n => {
    if (n.nodeType !== 1) return false;
    if (n.classList.contains('qa-search-hero')) return false; // 搜索 Hero 保持在白卡之外
    if (n.classList.contains('qa-page-header')) return false; // 功能头保持在白卡之外
    return !KEEP_OUTSIDE.test(n.className || '');
  });
  // 面包屑不进白卡
  const contentNodes = nodes.filter(n => !n.classList.contains('qa-shell-crumb'));
  if (!contentNodes.length) return;
  // 插入到面包屑之后；功能头 / 搜索 Hero 必须保持在白卡之上（功能重点）
  const crumb = main.querySelector(':scope > .qa-shell-crumb');
  const hero = main.querySelector(':scope > .qa-search-hero, :scope > .qa-page-header');
  const anchor = hero ? hero.nextSibling : (crumb ? crumb.nextSibling : main.firstChild);
  main.insertBefore(feed, anchor);
  contentNodes.forEach(n => feed.appendChild(n));
}

export function initQaShell() {
  const app = document.querySelector('.app-container');
  if (!app) return;
  const key = currentKey();
  document.body.classList.add('qa-shell');

  // 1) 顶栏由公共模块 qa-topnav.js 统一注入，本模块只负责页面骨架

  // 2) 两栏侧栏（有 pc-layout 的页面注入，数据走真实接口）
  const layout = document.querySelector('.pc-layout');
  if (layout && !document.querySelector('.qa-side')) {
    layout.appendChild(buildSide());
  }

  // 3) 面包屑 + 主内容白卡
  const main = document.querySelector('.main-content');
  if (main) {
    // 被隐藏的移动页头里若有操作按钮（如消息中心「全部已读」），把原节点移到面包屑行，
    // 保留 id 唯一性与 app.js 已绑定的事件，避免功能丢失。
    const oldNav = main.querySelector(':scope > .navbar');
    const oldActions = oldNav?.querySelector('.actions');
    const crumb = buildCrumb(TITLES[key] || '问答社区');
    if (oldActions && oldActions.children.length) {
      const actions = document.createElement('span');
      actions.className = 'qa-shell-crumb-actions';
      Array.from(oldActions.children).forEach(btn => actions.appendChild(btn));
      crumb.appendChild(actions);
    }
    if (!main.querySelector(':scope > .qa-shell-crumb')) {
      main.insertBefore(crumb, main.firstChild);
    }
    // 功能头插在面包屑之后、白卡之前
    if (!main.querySelector(':scope > .qa-page-header')) {
      const ph = buildPageHeader(key);
      if (ph) main.insertBefore(ph, crumb.nextSibling);
    }
    wrapFeedCard(main);
  }

  // 4) 真实问题列表卡片改造（复用首页同一套逻辑）
  const list = document.getElementById('moments-list');
  if (list) {
    list.classList.add('qa-moments-list');
    applyPrototypeCards();
    try { new MutationObserver(() => applyPrototypeCards()).observe(list, { childList: true }); } catch (e) {}
  }
  window.addEventListener('hublog:timeline-rendered', () => applyPrototypeCards());

  // 5) 交互：顶栏相关交互由 qa-topnav.js 统一处理；这里只绑定页面自身入口与侧栏真实数据
  bindPrototypeEntries();
  initPrototypeSidebar();
  watchDynamicTitle();
  guardGuestLoading();
}

/** 游客访问消息/私信页：接口不会加载，避免永久停在「加载中...」 */
function guardGuestLoading() {
  const key = currentKey();
  if (key !== 'messages' && key !== 'chat') return;
  let tries = 0;
  const tick = () => {
    const app = window.app;
    if (app && app.authed === true) return; // 已登录，交给站点原逻辑
    if (app && app.authed === false && tries > 20) {
      ['notification-list', 'messages-chat-list', 'conversation-list'].forEach(id => {
        const el = document.getElementById(id);
        if (el && /加载中/.test(el.textContent)) {
          el.innerHTML = '<div class="empty-state">请先登录查看消息</div>';
        }
      });
      // 私信页左侧会话列表可能用不同 id，兜底遍历所有 .empty-state 含「加载中」的容器
      if (key === 'chat') {
        document.querySelectorAll('.empty-state').forEach(el => {
          if (/加载中/.test(el.textContent)) el.textContent = '请先登录查看私信';
        });
      }
      return;
    }
    if (++tries < 40) setTimeout(tick, 150);
  };
  tick();
}

if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', initQaShell);
else initQaShell();
