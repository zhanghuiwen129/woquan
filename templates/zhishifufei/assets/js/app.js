/**
 * 知行专栏（zhishifufei）主题前端入口（ES Module）
 *
 * 业务卡片为设计稿示例数据（不臆造后端接口）；以下通用能力复用站点既有基建：
 *  - 登录/注册：/auth/me、/auth/login、/auth/register（经 auth.js → /login 独立页）
 *  - 搜索：顶部输入框回车跳 /search?q=
 *  - 品牌名 / 外观：window.__THEME_OPTIONS__ 与 /site/config
 *  - 登录态：app.authed 由 /auth/me 确认（null 未确认 / true 已登录 / false 游客）
 */
import { PAGE_BASE, PAGE_PATH, HOME_URL } from './modules/config.js?v=20261122.04';
import * as api from './modules/api.js?v=20261122.04';
import * as utils from './modules/utils.js?v=20261122.04';
import * as auth from './modules/auth.js?v=20261122.04';
import * as nav from './modules/nav.js?v=20261122.04';
import * as login from './modules/login.js?v=20261128.01';
import * as homeData from './modules/home-data.js?v=20261129.14';
import * as agreement from './modules/agreement.js?v=20261122.04';
import * as agreementModal from './modules/agreement-modal.js?v=20261122.04';
import * as site from './modules/site.js?v=20261129.14';

const app = {
  token: localStorage.getItem('hublog_token'),
  user: null, authed: null, csrfToken: '', siteConfig: null,
  opt: { brandName: '知行专栏' },

  request(url, opts = {}) { return api.request(this, url, opts); },
  fetchCsrf() { return api.fetchCsrf(this); },
  showToast(msg) { nav.toast(msg); },
  escapeHtml: utils.escapeHtml,
  escapeJs: utils.escapeJs,
  renderMarkdown: utils.renderMarkdown,
  safeUrl: utils.safeUrl,
  resolveAvatar(u) { return auth.resolveAvatar(this, u); },
  checkAuth() { return auth.checkAuth(this); },
  openAuthModal() { auth.goLogin(this); },
  openRegister() { auth.goLogin(this, 'register'); },
  fetchUser() { return auth.fetchUser(this); },
  updateAuthUI() { applyHeaderAuth(document.getElementById('loginBtn')); },
  logout() { return auth.logout(this); },
  goUser(u) { location.href = PAGE_PATH + '/u/' + encodeURIComponent(u); },
};

window.__zf_app = app;
window.__zf_auth = auth;

function applyBrand() {
  const inline = (typeof window !== 'undefined' && window.__THEME_OPTIONS__) || {};
  const opts = (app.siteConfig && app.siteConfig.theme_options) || {};
  const merged = { ...inline, ...opts };
  // 设计稿默认品牌名是「知行专栏」：后台未显式设置主题外观品牌名时保持 1:1 视觉，
  // 不套用通用 resolveBrandName 的 woquan 兜底（那会覆盖设计稿文案）。
  const configured = (typeof merged.brand_name === 'string' ? merged.brand_name.trim() : '');
  const brand = configured || '知行专栏';
  app.opt.brandName = brand;
  document.querySelectorAll('#brandName, [data-brand-name]').forEach(el => { el.textContent = brand; });
  if (document.title) {
    document.title = document.title.replace(/知行专栏/g, brand).replace(/woquan/gi, brand);
  }
}

/** 顶栏登录 / 注册 / 搜索：只操作设计稿里真实存在的节点 */
function bindHeader() {
  utils.initSpaLinks();
  nav.initHomeLinks();

  // 设计稿里的 CTA 按钮：data-go 指向主题已有页面，不改视觉、不接后端
  document.querySelectorAll('[data-go]').forEach(el => {
    if (el.dataset.zfGoBound === '1') return;
    el.dataset.zfGoBound = '1';
    el.addEventListener('click', () => {
      let target = el.dataset.go || '';
      // 静态预览（未走 index.php）时占位符不会被替换，用全局前缀兜底
      if (target.indexOf('{{PAGE_BASE}}') !== -1) {
        target = target.replace('{{PAGE_BASE}}', window.HUBLOG_PAGE_BASE || '');
      }
      if (target) location.href = target;
    });
  });

  const bindOnce = (el, fn) => {
    if (!el || el.dataset.zfBound === '1') return;
    el.dataset.zfBound = '1';
    el.addEventListener('click', fn);
  };
  const loginBtn = document.getElementById('loginBtn');
  bindOnce(loginBtn, (e) => {
    e.preventDefault();
    if (app.user) app.goUser(app.user.username);
    else app.openAuthModal();
  });
  const registerBtn = document.getElementById('registerBtn');
  bindOnce(registerBtn, (e) => { e.preventDefault(); app.openRegister(); });

  const searchInput = document.getElementById('searchInput');
  if (searchInput && searchInput.dataset.zfBound !== '1') {
    searchInput.dataset.zfBound = '1';
    searchInput.addEventListener('keydown', (e) => {
      if (e.key !== 'Enter') return;
      const q = searchInput.value.trim();
      if (q) location.href = PAGE_PATH + '/search?q=' + encodeURIComponent(q);
    });
  }

  // 顶栏登录态：登录后隐藏「登录/注册」，显示头像+昵称+下拉菜单；游客态恢复
  applyHeaderAuth(loginBtn);
}

const TB_MENU_SVG = {
  user: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="8" r="4"/><path d="M4 21c0-4 3.6-6 8-6s8 2 8 6"/></svg>',
  write: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 20h9"/><path d="M16.5 3.5a2.1 2.1 0 0 1 3 3L7 19l-4 1 1-4z"/></svg>',
  wallet: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="6" width="18" height="13" rx="2"/><path d="M3 10h18M16 14h2"/></svg>',
  admin: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="4" y="3" width="16" height="18" rx="2"/><path d="M9 8h6M9 12h6M9 16h4"/></svg>',
  logout: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><path d="M16 17l5-5-5-5M21 12H9"/></svg>',
};

function applyHeaderAuth(loginBtn) {
  const avatar = document.getElementById('topbarAvatar');
  const registerBtn = document.getElementById('registerBtn');
  const user = app.user;
  if (!avatar) return;

  if (!user) {
    avatar.style.display = 'none';
    if (loginBtn) loginBtn.style.display = '';
    if (registerBtn) registerBtn.style.display = '';
    return;
  }

  const name = user.nickname || user.username || '?';
  if (loginBtn) loginBtn.style.display = 'none';
  if (registerBtn) registerBtn.style.display = 'none';
  avatar.style.display = 'flex';

  // 头像（真实头像优先，失败回退首字）
  let img = avatar.querySelector('img');
  let fallback = avatar.querySelector('.tb-avatar-text');
  if (!img) {
    img = document.createElement('img'); img.alt = '';
    fallback = document.createElement('span'); fallback.className = 'tb-avatar-text';
    avatar.insertBefore(img, avatar.firstChild);
    avatar.insertBefore(fallback, img.nextSibling);
  }
  const avatarUrl = app.resolveAvatar(user.avatar);
  img.onerror = () => { img.style.display = 'none'; fallback.style.display = 'flex'; fallback.textContent = name[0]; };
  img.src = avatarUrl;
  img.style.display = '';
  fallback.style.display = 'none';

  // 昵称 + 下拉箭头（只插入一次）
  if (!avatar.querySelector('.tb-name')) {
    const label = document.createElement('span'); label.className = 'tb-name';
    const caret = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
    caret.setAttribute('class', 'tb-caret'); caret.setAttribute('viewBox', '0 0 24 24');
    caret.setAttribute('fill', 'none'); caret.setAttribute('stroke', 'currentColor'); caret.setAttribute('stroke-width', '2');
    caret.innerHTML = '<path d="m6 9 6 6 6-6"/>';
    avatar.insertBefore(label, avatar.querySelector('.tb-menu') || null);
    avatar.insertBefore(caret, avatar.querySelector('.tb-menu') || null);
  }
  avatar.querySelector('.tb-name').textContent = name;

  // 下拉菜单（只插入一次）
  let menu = avatar.querySelector('.tb-menu');
  if (!menu) {
    menu = document.createElement('div'); menu.className = 'tb-menu';
    const profileHref = PAGE_PATH + '/u/' + encodeURIComponent(user.username || '');
    const isAdmin = user.role === 'admin';
    menu.innerHTML =
      '<a href="' + profileHref + '">' + TB_MENU_SVG.user + '个人主页</a>' +
      '<a href="' + PAGE_PATH + '/write">' + TB_MENU_SVG.write + '发布内容</a>' +
      '<a href="' + PAGE_PATH + '/wallet">' + TB_MENU_SVG.wallet + '我的会员</a>' +
      (isAdmin ? '<div class="tb-divider"></div><a href="' + HOME_URL + 'admin/" target="_blank" rel="noopener">' + TB_MENU_SVG.admin + '管理后台</a>' : '') +
      '<div class="tb-divider"></div>' +
      '<button type="button" class="tb-logout">' + TB_MENU_SVG.logout + '退出登录</button>';
    avatar.appendChild(menu);
    menu.addEventListener('click', async (e) => {
      const logoutBtn = e.target.closest('.tb-logout');
      if (logoutBtn) { e.preventDefault(); e.stopPropagation(); await app.logout(); return; }
      if (e.target.closest('.tb-menu a')) e.stopPropagation();
    });
  } else {
    // 用户切换时更新个人主页链接与后台可见性
    const profile = menu.querySelector('a[href*="/u/"]');
    if (profile) profile.href = PAGE_PATH + '/u/' + encodeURIComponent(user.username || '');
  }

  if (avatar.dataset.tbBound !== '1') {
    avatar.dataset.tbBound = '1';
    avatar.addEventListener('click', (e) => {
      if (e.target.closest('.tb-menu')) return;
      e.preventDefault();
      avatar.classList.toggle('open');
    });
    document.addEventListener('click', (e) => {
      if (!avatar.contains(e.target)) avatar.classList.remove('open');
    });
  }
}

async function boot() {
  try { bindHeader(); } catch (e) { console.error('[zhishifufei] 顶栏初始化异常', e); }
  try { applyBrand(); } catch (e) { console.error('[zhishifufei] 品牌名初始化异常', e); }

  // 三项互不依赖，并行拉取；单项失败不阻断页面
  await Promise.all([
    app.fetchCsrf().catch(() => {}),
    app.fetchUser().catch(() => {}),
    (async () => {
      try {
        const cfg = await app.request('/site/config');
        app.siteConfig = cfg || {};
      } catch (e) { app.siteConfig = {}; }
    })(),
  ]);
  try { applyBrand(); } catch (e) {}
  try { bindHeader(); } catch (e) {}
  // 用主题自己的登录态渲染（通用版不处理注册按钮与头像回退）
  try { app.updateAuthUI(); } catch (e) {}

  // 通用交互：顶栏搜索框 / 死链提示（所有页面都要，登录页除外）
  if (!document.getElementById('loginRoot')) {
    try { site.initSearchBox(app); } catch (e) { console.error('[zhishifufei] 搜索框初始化异常', e); }
    try { site.bindDeadLinks(app); } catch (e) { console.error('[zhishifufei] 死链绑定异常', e); }
  }

  // 独立登录页：复用通用 login 模块（/auth/login、/auth/register、/auth/phone-code）
  if (document.getElementById('loginRoot')) {
    login.renderLogin(app);
    // 协议链接改为就地弹窗：只显示正文，不跳新页面
    try { agreementModal.bindAgreementModals(app); } catch (e) { console.error('[zhishifufei] 协议弹窗初始化异常', e); }
    document.documentElement.classList.remove('zf-home-pending');
    return;
  }
  // 协议展示页：用户协议 / 隐私政策 / 实名认证协议
  if (document.getElementById('agreementRoot')) {
    try { await agreement.renderAgreement(app); } catch (e) { console.error('[zhishifufei] 协议页渲染异常', e); }
    document.documentElement.classList.remove('zf-home-pending');
    return;
  }

  const page = location.pathname;

  // 首页：用站点真实数据替换卡片文本；失败保留设计稿示例，不影响页面可用性
  if (document.querySelector('.rank-row') && document.querySelector('.column-grid')) {
    try {
      const filled = await homeData.hydrateHomeData(app);
      console.info('[zhishifufei] 首页卡片数据', filled);
    } catch (e) {
      console.warn('[zhishifufei] 首页卡片数据跳过', e);
    } finally {
      // 数据已注入（或已降级为空态）：解除水合前占位态，让真实内容淡入
      document.documentElement.classList.remove('zf-home-pending');
    }
    return;
  }

  // 以下页面接入站点真实接口。每项独立容错，失败仅保留设计稿示例。
  const route = (fn, name) => (async () => {
    try { await fn(); } catch (e) { console.warn('[zhishifufei] ' + name + ' 数据跳过', e); }
    finally { document.documentElement.classList.remove('zf-home-pending'); }
  })();

  if (document.querySelector('.article-body')) {
    // 真实详情 /p/{id} 走接口；裸 /post 模板页由 initPostPage 自己清成中性空态
    await route(() => site.initPostPage(app), '文章详情');
  } else if (document.querySelector('.question-card')) {
    await route(() => site.initQuestionPage(app), '问答详情');
  } else if (document.querySelector('.qa-list')) {
    await route(() => site.initTopicPage(app), '问答列表');
  } else if (document.querySelector('.search-bar') && page.includes('/search')) {
    await route(() => site.initSearchPage(app), '搜索');
  } else if (document.querySelector('.filter-bar .chips') || (page.includes('/category'))) {
    await route(() => site.initCategoryPage(app), '专栏列表');
  } else if (document.querySelector('.profile-banner')) {
    await route(() => site.initAuthorPage(app), '作者主页');
  } else if (document.querySelector('.btn-publish') && document.querySelector('.textarea')) {
    await route(() => site.initWritePage(app), '发布页');
  } else if (document.querySelector('.consultant-banner') || (page.includes('/consult') && document.querySelector('.plans'))) {
    site.initConsultPage(app);
  } else if (document.querySelector('.buy-card .buy-btn')) {
    await route(() => site.initColumnPage(app), '专栏详情');
  } else if (document.querySelector('.plans') && page.includes('/wallet')) {
    await route(() => site.initWalletPage(app), '会员套餐');
  } else if (document.querySelector('.bought-list')) {
    await route(() => site.initUserCenter(app), '个人中心');
  } else if (document.querySelector('.shell-card')) {
    const m = page.match(/\/(favorites|followers|following|pinned|messages|points)(?:\/|$)/);
    if (m) await route(() => site.initListPage(app, m[1]), m[1] + ' 列表');
  }
}

if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', boot);
else boot();
