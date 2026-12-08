/**
 * wendazhuti 问答主题 — 全站公共顶栏
 *
 * 18 个页面统一由本模块生成并注入顶栏，包含完整版与 logo-only 版。
 * 事件采用 document 级委托，不依赖页面内联脚本的执行顺序，
 * 因此首页/详情/提问页与骨架页得到完全一致的导航与交互。
 *
 * 硬约束：导航项全部指向站内真实路由，不构造任何示例数据。
 */
import { qaIcon } from './qa-icons.js?v=20261208.1';

const BASE = () => window.HUBLOG_PAGE_BASE || '';
const LS_ELDER = 'qa-elder-mode';

/** 原型顶栏导航项（去掉原型中的演示项，全部落到真实页面） */
const NAV_ITEMS = [
  { label: '首页', href: '/', key: 'home' },
  { label: '问题库', href: '/search', key: 'search' },
  { label: '分类', href: '/categories', key: 'categories' },
  { label: '标签', href: '/tags', key: 'tags' },
  { label: '活跃用户', href: '/active-users', key: 'active-users' },
  { label: '积分', href: '/points', key: 'points' }
];

/** 按当前路径判定高亮项 */
function currentKey() {
  const path = window.location.pathname.replace(/\/+$/, '').replace(/\.html$/, '');
  if (!path || path === '/index') return 'home';
  const first = path.split('/').filter(Boolean)[0] || '';
  if (first === 'c') return 'categories';
  if (first === 'topic') return 'tags';
  if (first === 'u') return 'user';
  if (first === 'ask') return 'ask';
  return first;
}

function buildFull(key) {
  const nav = document.createElement('header');
  nav.className = 'pc-topnav qa-proto-topnav';
  nav.innerHTML = `
    <a class="pc-logo" href="#" data-qa-link="/"><span class="logo-dot">问</span><span>知答社区<small>QA COMMUNITY</small></span></a>
    <nav class="pn-links">
      ${NAV_ITEMS.map(it => `<a class="pn-link${it.key === key ? ' active' : ''}" href="#" data-qa-link="${it.href}">${it.label}</a>`).join('')}
    </nav>
    <form class="pc-search" data-qa-search><input type="text" placeholder="搜索问题、标签…" aria-label="搜索"></form>
    <div class="pc-nav-right">
      <button class="btn btn-primary btn-sm" type="button" data-qa-ask>＋ 我要提问</button>
      <button class="qa-elder-btn icon-btn" type="button" title="老年模式">老</button>
      <div class="pc-user" data-qa-user>
        <img class="avatar av-sm" id="qaNavAvatar" src="" alt="头像"><span class="uname" id="qaNavUser">登录</span><span class="pc-user-caret" aria-hidden="true">▾</span>
        <div class="qa-user-menu" data-qa-user-menu>
          <div class="qum-head">
            <img class="avatar av-md" id="qaMenuAvatar" src="" alt="头像">
            <div class="qum-who"><b id="qaMenuName">登录</b><span id="qaMenuSub">登录后查看你的提问与收藏</span></div>
          </div>
          <div class="qum-items" id="qaUserMenuItems"></div>
        </div>
      </div>
    </div>`;
  return nav;
}

/** 重置密码 / 外链提示等功能页：只保留品牌 logo */
function buildLogoOnly() {
  const nav = document.createElement('header');
  nav.className = 'pc-topnav qa-proto-topnav qa-topnav-logo-only';
  nav.innerHTML = `<a class="pc-logo" href="#" data-qa-link="/"><span class="logo-dot">问</span><span>知答社区<small>QA COMMUNITY</small></span></a>`;
  return nav;
}

function install(variant) {
  if (document.querySelector('.qa-proto-topnav')) return;
  const nav = variant === 'logo' ? buildLogoOnly() : buildFull(currentKey());
  const container = document.querySelector('.app-container') || document.body;
  container.insertBefore(nav, container.firstChild);
}

/** 真实头像地址（与 auth.js 的 resolveAvatar 同一套规则，不构造假头像） */
function avatarUrl(app) {
  const a = app?.user?.avatar;
  if (!a || a === 'null' || a === 'undefined' || /default\.svg$/.test(a)) {
    return (window.HUBLOG_BASE_URL || '/') + 'assets/images/default-avatar.svg';
  }
  return a;
}

/**
 * 登录态：app.authed 由异步 /auth/me 写入，且全站不派发 auth-changed，
 * 所以这里用「短轮询对比签名」感知真实变化，不依赖任何假数据。
 */
let lastAuthSig = '';
function readAuth() {
  const app = window.app;
  if (!app) return { sig: '', user: null, authed: false };
  const user = app.authed === true && app.user ? app.user : null;
  return { sig: user ? `${app.authed}|${user.id}|${user.username}|${user.nickname || ''}|${user.avatar || ''}` : 'guest', user, authed: !!user };
}

/** 用户下拉菜单项：全部为站内真实路由 / app 真实方法 */
function renderUserMenu(st) {
  const box = document.getElementById('qaUserMenuItems');
  if (!box) return;
  const link = (act, icon, label, extra = '') =>
    `<button type="button" class="qum-item" data-qa-menu="${act}" ${extra}><span class="qum-ico">${qaIcon(icon)}</span>${label}</button>`;
  if (st.user) {
    const isAdmin = st.user.role === 'admin';
    box.innerHTML = [
      link('profile', 'i-user', '个人主页'),
      link('favorites', 'i-star', '我的收藏'),
      link('chat', 'i-msg', '消息中心'),
      link('points', 'i-gift', '我的积分'),
      isAdmin ? link('admin', 'i-settings', '管理后台') : '',
      '<div class="qum-sep"></div>',
      link('logout', 'i-logout', '退出登录')
    ].join('');
  } else {
    box.innerHTML = link('login', 'i-key', '登录 / 注册');
  }
}

function updateUser() {
  const nameEl = document.getElementById('qaNavUser');
  const avEl = document.getElementById('qaNavAvatar');
  if (!nameEl) return;
  const st = readAuth();
  if (st.sig === lastAuthSig) return;
  lastAuthSig = st.sig;
  if (st.user) {
    nameEl.textContent = st.user.nickname || st.user.username || '我';
    if (avEl) avEl.src = avatarUrl(window.app);
    const mName = document.getElementById('qaMenuName');
    const mSub = document.getElementById('qaMenuSub');
    const mAv = document.getElementById('qaMenuAvatar');
    if (mName) mName.textContent = st.user.nickname || st.user.username || '我';
    if (mSub) mSub.textContent = st.user.role === 'admin' ? '管理员' : '查看你的提问与收藏';
    if (mAv) mAv.src = avatarUrl(window.app);
  } else {
    nameEl.textContent = '登录';
    if (avEl) avEl.src = (window.HUBLOG_BASE_URL || '/') + 'assets/images/default-avatar.svg';
    const mName = document.getElementById('qaMenuName');
    const mSub = document.getElementById('qaMenuSub');
    const mAv = document.getElementById('qaMenuAvatar');
    if (mName) mName.textContent = '未登录';
    if (mSub) mSub.textContent = '登录后查看你的提问与收藏';
    if (mAv) mAv.src = (window.HUBLOG_BASE_URL || '/') + 'assets/images/default-avatar.svg';
  }
  renderUserMenu(st);
}

/** 关闭下拉菜单 */
function closeUserMenu() {
  document.querySelectorAll('[data-qa-user-menu].open').forEach(m => m.classList.remove('open'));
  document.querySelectorAll('.pc-user.menu-open').forEach(u => u.classList.remove('menu-open'));
}

/** 主动感知异步登录态：前 5 秒高频，之后低频保底 */
function watchAuth() {
  let ticks = 0;
  const timer = setInterval(() => {
    updateUser();
    ticks++;
    if (ticks >= 25) {
      clearInterval(timer);
      setInterval(updateUser, 1500);
    }
  }, 200);
}

function syncElder() {
  const on = document.body.classList.contains('elder');
  document.querySelectorAll('.qa-elder-btn').forEach(btn => {
    btn.classList.toggle('on', on);
    btn.textContent = on ? '标准模式' : '老';
  });
}

let bound = false;
function bindEvents() {
  if (bound) return;
  bound = true;

  document.addEventListener('submit', e => {
    const form = e.target.closest?.('[data-qa-search]');
    if (!form) return;
    e.preventDefault();
    const kw = form.querySelector('input')?.value.trim();
    if (kw) window.location.assign(BASE() + '/search?q=' + encodeURIComponent(kw));
  });

  document.addEventListener('click', e => {
    const t = e.target;

    // 用户下拉菜单项
    const menuItem = t.closest?.('[data-qa-menu]');
    if (menuItem) {
      e.preventDefault();
      e.stopPropagation();
      closeUserMenu();
      const app = window.app;
      const st = readAuth();
      switch (menuItem.dataset.qaMenu) {
        case 'profile':
          if (st.user && typeof app?.goUser === 'function') app.goUser(st.user.username);
          else app?.openAuthModal?.();
          break;
        case 'favorites':
        case 'chat':
        case 'points': {
          const path = menuItem.dataset.qaMenu === 'favorites' ? '/favorites'
            : menuItem.dataset.qaMenu === 'chat' ? '/chat' : '/points';
          if (!st.user) { app?.openAuthModal?.(); break; }
          window.location.assign(BASE() + path);
          break;
        }
        case 'admin':
          window.open((window.HUBLOG_BASE_URL || '/') + 'admin/', '_blank');
          break;
        case 'logout':
          if (typeof app?.logout === 'function') app.logout();
          break;
        case 'login':
          app?.openAuthModal?.();
          break;
      }
      return;
    }

    const link = t.closest?.('[data-qa-link]');
    if (link) {
      e.preventDefault();
      window.location.assign(BASE() + link.dataset.qaLink);
      return;
    }
    const ask = t.closest?.('[data-qa-ask]');
    if (ask) {
      e.preventDefault();
      const app = window.app;
      if (app?.checkAuth && !app.checkAuth()) { app.openAuthModal?.(); return; }
      window.location.assign(BASE() + '/ask');
      return;
    }
    const user = t.closest?.('[data-qa-user]');
    if (user) {
      e.preventDefault();
      const menu = user.querySelector('[data-qa-user-menu]');
      if (menu) {
        const willOpen = !menu.classList.contains('open');
        closeUserMenu();
        if (willOpen) {
          menu.classList.add('open');
          user.classList.add('menu-open');
        }
      }
      return;
    }
    // 点击菜单外区域关闭
    if (!t.closest?.('[data-qa-user-menu]')) closeUserMenu();
    const elder = t.closest?.('.qa-elder-btn');
    if (elder) {
      e.preventDefault();
      const on = !document.body.classList.contains('elder');
      document.body.classList.toggle('elder', on);
      try { localStorage.setItem(LS_ELDER, on ? '1' : '0'); } catch (err) {}
      syncElder();
    }
  });

  try { if (localStorage.getItem(LS_ELDER) === '1') document.body.classList.add('elder'); } catch (e) {}
  syncElder();
  updateUser();
  watchAuth();
  window.addEventListener('hublog:auth-changed', updateUser);
  document.addEventListener('hublog:auth-changed', updateUser);
}

/** 页面调用入口：variant 传 'logo' 使用仅 logo 的功能页顶栏 */
export function initTopnav(variant) {
  install(variant);
  bindEvents();
}

function boot() {
  const path = window.location.pathname.replace(/\/+$/, '').replace(/\.html$/, '');
  const last = path.split('/').filter(Boolean).pop() || '';
  initTopnav(last === 'go' || last === 'reset-password' ? 'logo' : 'full');
}

if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', boot);
else boot();
