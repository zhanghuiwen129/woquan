/**
 * 知行专栏（zhishifufei）专用功能适配层
 *
 * 设计原则：
 *  - 只操作设计稿里真实存在的 DOM，不改 HTML 结构、不改样式；
 *  - 全部数据走站点既有真实接口，不臆造业务接口；
 *  - 后端没有对应业务的（悬赏问答 / 专家咨询预约）给明确提示，不假装成功；
 *  - 每个页面独立初始化、独立容错，单个接口失败不影响其它模块。
 *
 * 由 app.js 按页面路由调用。
 */
import { PAGE_PATH, HOME_URL } from './config.js?v=20261122.01';
import { escapeHtml, safeUrl } from './utils.js?v=20261122.01';

const $ = (sel, root = document) => root.querySelector(sel);
const $$ = (sel, root = document) => Array.from(root.querySelectorAll(sel));
const setText = (el, text) => {
  if (el && text !== undefined && text !== null && String(text) !== '') el.textContent = String(text);
};
/** 正文（Markdown/HTML 混排）压成一行纯文本：整段移除图片、链接只留文字、去标记与换行。
 *  帖子 content 常以 ![标题](/uploads/...jpg) 开头，不清洗会把图片 URL 原文显示出来。 */
const plainText = (s) => String(s == null ? '' : s)
  .replace(/!\[[^\]]*\]\([^)]*\)/g, '')
  .replace(/\[([^\]]+)\]\([^)]*\)/g, '$1')
  .replace(/<[^>]+>/g, '')
  .replace(/^\s{0,3}#{1,6}\s+/gm, '')
  .replace(/[*_`~>]/g, '')
  .replace(/\s+/g, ' ')
  .trim();
const path = () => {
  let p = location.pathname;
  const base = window.HUBLOG_PAGE_BASE || '';
  if (base && p.startsWith(base)) p = p.slice(base.length) || '/';
  return p || '/';
};
const currentPath = () => path();

/** 列表卡价格文案：后端列表项带 paywall.locked 时用真实服务端价格，否则免费 */
export const priceLabel = (p) => {
  const pw = p && p.paywall;
  if (pw && pw.locked && pw.price !== undefined && pw.price !== null) {
    return '¥' + Number(pw.price);
  }
  return '免费';
};

/** 把设计稿的「展示型搜索框」升级为可输入；已有 input 的主搜索页跳过 */
export function initSearchBox(app) {
  $$('label.search-box').forEach(label => {
    if (label.dataset.zfSearch === '1') return;
    label.dataset.zfSearch = '1';
    const ph = label.querySelector('.search-ph');
    // 首页等页面已有真实 input：复用它，避免双输入框
    let input = label.querySelector('input');
    if (!input) {
      input = document.createElement('input');
      input.className = 'nav-search-input';
      input.type = 'search';
      input.placeholder = ph ? ph.textContent : '搜索专栏、问题或作者…';
      input.setAttribute('aria-label', '搜索');
      // 视觉上与原来的 .search-ph 占位一致：样式表已为 .nav-search-input 补齐
      if (ph) ph.style.display = 'none';
      label.appendChild(input);
    }
    const submit = () => {
      const q = input.value.trim();
      if (q) location.href = PAGE_PATH + '/search?q=' + encodeURIComponent(q);
    };
    // 统一用 zfBound：app.js 的 bindHeader 已给 #searchInput 绑过 Enter，跳过避免重复跳转
    if (input.dataset.zfBound !== '1') {
      input.dataset.zfBound = '1';
      input.addEventListener('keydown', e => { if (e.key === 'Enter') { e.preventDefault(); submit(); } });
    }
    label.addEventListener('click', e => { if (e.target === label) { e.preventDefault(); submit(); input.focus(); } });
  });

  // 搜索结果页顶部大搜索框：URL 关键词优先，覆盖设计稿示例词
  // 顶栏已有的 #searchInput 由上面处理；这里只处理搜索页 .search-input
  const bigInput = $('.search-input');
  const bigBtn = $('.search-btn');
  if (bigInput) {
    bigInput.dataset.zfSearch = '1';
    const q = new URLSearchParams(location.search).get('q');
    if (q) bigInput.value = q;
    const submit = () => {
      const q = bigInput.value.trim();
      location.href = PAGE_PATH + '/search' + (q ? '?q=' + encodeURIComponent(q) : '');
    };
    bigInput.addEventListener('keydown', e => { if (e.key === 'Enter') { e.preventDefault(); submit(); } });
    if (bigBtn && bigBtn.dataset.zfBound !== '1') {
      bigBtn.dataset.zfBound = '1';
      bigBtn.addEventListener('click', submit);
    }
  }

  // 热门搜索词
  $$('.hw').forEach(el => {
    if (el.dataset.zfBound === '1') return;
    el.dataset.zfBound = '1';
    el.style.cursor = 'pointer';
    el.addEventListener('click', () => {
      location.href = PAGE_PATH + '/search?q=' + encodeURIComponent(el.textContent.trim());
    });
  });
}

/** 所有 javascript:; 死链：无明确用途的统一给提示，不静默无响应 */
export function bindDeadLinks(app) {
  $$('a[href="javascript:;"], a[href="#"]').forEach(a => {
    if (a.dataset.zfDead === '1') return;
    a.dataset.zfDead = '1';
    // 已被其它模块绑定过真实行为的跳过
    if (a.id === 'loginBtn' || a.id === 'registerBtn' || a.id === 'topbarAvatar') return;
    a.addEventListener('click', e => {
      e.preventDefault();
      const label = (a.textContent || '').trim();
      app.showToast(label ? `「${label}」功能即将开放` : '功能即将开放');
    });
  });
  // 发起提问：接到真实发帖页（/posts/create 可用），用户能真正发布问题
  $$('.btn-ask').forEach(btn => {
    if (btn.dataset.zfBound === '1') return;
    btn.dataset.zfBound = '1';
    btn.addEventListener('click', () => { location.href = PAGE_PATH + '/write'; });
  });
  // 明确标注的「无后端业务」入口：专家咨询预约（后端无此业务）
  // consult 页的套餐卡、question 页的咨询按钮都在此列
  const noBizSelectors = '.btn-consult, .consult-card button';
  $$(noBizSelectors).forEach(btn => {
    if (btn.dataset.zfNobiz === '1' || btn.dataset.zfBound === '1') return;
    btn.dataset.zfNobiz = '1';
    btn.addEventListener('click', e => {
      e.preventDefault();
      app.showToast('该业务需站点开通「专家咨询 / 悬赏问答」服务，当前版本暂未开放');
    });
  });
}

/** 未登录时统一引导登录；已登录执行 fn */
export function requireLogin(app, fn) {
  if (!app.checkAuth()) return;
  fn();
}

/* ==================== 通用数据渲染工具 ==================== */

const num = (v) => {
  const n = Number(v || 0);
  return n >= 10000 ? (n / 10000).toFixed(1) + ' 万' : String(n);
};
const displayName = (u) => (u && (u.nickname || u.username)) || '匿名';
const firstChar = (name) => (name || '?').trim().charAt(0) || '?';
/** 帖子封面图：图片优先，其次视频封面；与 ranking/topic/video.js 的 coverOf 同逻辑 */
const coverOf = (p) => {
  const imgs = Array.isArray(p && p.images) ? p.images : [];
  const vids = Array.isArray(p && p.videos) ? p.videos : [];
  return safeUrl(imgs[0] || (vids[0] && vids[0].cover) || '');
};
/**
 * 安全轻量 Markdown：先整体转义，再只处理白名单块级/行内语法。
 * 不引入外部依赖，避免在 18 个页面逐个加 script；绝不解析用户原始 HTML。
 */
function renderSafeMarkdown(src) {
  const lines = String(src || '').replace(/\r\n?/g, '\n').split('\n');
  const out = [];
  let inList = false;
  const inline = (s) => escapeHtml(s)
    .replace(/\*\*([^*]+)\*\*/g, '<strong>$1</strong>')
    .replace(/(^|[^*])\*([^*]+)\*/g, '$1<em>$2</em>')
    .replace(/`([^`]+)`/g, '<code>$1</code>');
  // 图片：Markdown ![alt](url) 与 HTML <img src="url">。
  // 先抽出成占位符，避免被 escapeHtml 转义；只放行 safeUrl 过的地址，
  // 图片独占一行时单独成 <figure>，混在文字里时按行内 <img> 渲染。
  const images = [];
  const stash = (alt, url) => {
    const safe = safeUrl(String(url || '').replace(/&amp;/g, '&'));
    if (!safe) return '';
    images.push({ alt: String(alt || ''), url: safe });
    return '\u0000IMG' + (images.length - 1) + '\u0000';
  };
  const extractImages = (s) => String(s || '')
    .replace(/!\[([^\]]*)\]\(\s*<?([^)\s>]+)>?[^)]*\)/g, (m, alt, url) => stash(alt, url))
    .replace(/<img\b[^>]*?\bsrc\s*=\s*["']([^"']+)["'][^>]*>/gi, (m, url) => stash('', url));
  for (const raw of lines) {
    const line = extractImages(raw.trimEnd()); // 先抽图，占位符不会被后续 escapeHtml 转义
    const h = line.match(/^(#{1,6})\s+(.*)$/);
    const li = line.match(/^\s*[-*+]\s+(.*)$/);
    const quote = line.match(/^>\s?(.*)$/);
    // 图片独占一行：输出 <figure>，不套 <p>；混在文字中则由末尾统一还原为行内 <img>
    const onlyImg = /^\s*(\u0000IMG\d+\u0000\s*)+$/.test(line);
    if (onlyImg) {
      if (inList) { out.push('</ul>'); inList = false; }
      out.push(line.trim().split(/\s+/).map(tok => {
        const im = images[Number(tok.match(/\d+/)[0])];
        return `<figure><img src="${escapeHtml(im.url)}" alt="${escapeHtml(im.alt)}" loading="lazy"></figure>`;
      }).join(''));
    } else if (h) {
      if (inList) { out.push('</ul>'); inList = false; }
      const lv = Math.min(h[1].length + 1, 6); // 正文里 ## 对应 <h3>，避免盖过页面 h1/h2
      out.push(`<h${lv}>${inline(h[2])}</h${lv}>`);
    } else if (li) {
      if (!inList) { out.push('<ul>'); inList = true; }
      out.push(`<li>${inline(li[1])}</li>`);
    } else if (quote) {
      if (inList) { out.push('</ul>'); inList = false; }
      out.push(`<blockquote>${inline(quote[1])}</blockquote>`);
    } else if (line === '') {
      if (inList) { out.push('</ul>'); inList = false; }
    } else {
      if (inList) { out.push('</ul>'); inList = false; }
      out.push(`<p>${inline(line)}</p>`);
    }
  }
  if (inList) out.push('</ul>');
  return out.join('').replace(/\u0000IMG(\d+)\u0000/g, (m, i) => {
    const im = images[Number(i)];
    return `<img src="${escapeHtml(im.url)}" alt="${escapeHtml(im.alt)}" loading="lazy">`;
  });
}

const timeAgo = (v) => {
  if (!v) return '';
  const ts = new Date(String(v).replace(/-/, '/')).getTime();
  if (!ts || isNaN(ts)) return '';
  const d = Math.floor((Date.now() - ts) / 1000);
  if (d < 60) return '刚刚';
  if (d < 3600) return Math.floor(d / 60) + ' 分钟前';
  if (d < 86400) return Math.floor(d / 3600) + ' 小时前';
  if (d < 86400 * 30) return Math.floor(d / 86400) + ' 天前';
  return String(v).slice(0, 10);
};
const goTo = (el, url) => {
  if (!el || !url) return;
  el.style.cursor = 'pointer';
  el.addEventListener('click', e => {
    if (e.target.closest('a, button')) return;
    location.href = url;
  });
};
/**
 * 设计稿示例文本指纹：与 QA 的 FAKE 列表一致。
 * 隐藏节点虽然用户不可见，但 textContent 仍留在 DOM 里；按「假数据清零」要求一并 scrub。
 */
const FAKE_TEXT_RES = [
  /林晚秋/g, /林知远/g, /叶小白/g, /陈默/g, /苏晚/g, /张牧/g, /何清/g, /周予安/g, /赵一舟/g, /陈予/g, /小舟/g,
  /陈\*\*/g, /王\*\*/g, /周\*\*/g, /吴\*\*/g,
  /产品经理入门实战/g, /职场写作进阶指南/g, /个人品牌搭建课/g, /副业起步实操手册/g,
  /¥\s*39(?![\d.])/g, /¥\s*25(?![\d.])/g, /¥\s*32(?![\d.])/g, /¥\s*29(?![\d.])/g,
  /¥\s*49(?![\d.])/g, /¥\s*59(?![\d.])/g, /¥\s*99(?![\d.])/g, /¥\s*299(?![\d.])/g,
  /¥\s*899(?![\d.])/g, /¥\s*19(?![\d.])/g, /¥\s*168(?![\d.])/g, /¥\s*399(?![\d.])/g,
  /4\.9\s*分/g, /4\.8\s*分/g, /5\.0\s*分/g, /4\.7\s*分/g,
  /3,?260\s*学员/g, /18\.6\s*万/g, /2,?400\+/g, /1\.2\s*万人/g,
  /9,860/g, /7,540/g, /3,216/g, /1,084/g, /762/g,
  /86\s*回答/g, /32\s*咨询/g, /悬赏\s*¥?\s*\d+(\.\d+)?/g, /02:41:18/g,
  /62\s*%/g, /30\s*%/g, /2027-03-01/g,
  /评价\s*[（(]\s*186\s*[）)]/g, /评价\s*[（(]\s*18\s*[）)]/g,
];
/** 只清文本节点里的示例字符串，保留 DOM 结构（后续真实数据填充依赖这些节点） */
export function scrubFakeText(root) {
  if (!root) return;
  const walker = document.createTreeWalker(root, NodeFilter.SHOW_TEXT, null, false);
  const nodes = [];
  let n;
  while ((n = walker.nextNode())) nodes.push(n);
  nodes.forEach(node => {
    let v = node.nodeValue || '';
    let next = v;
    FAKE_TEXT_RES.forEach(re => { next = next.replace(re, ''); });
    if (next !== v) node.nodeValue = next;
  });
}
/** 隐藏元素并顺带清掉内部示例文本（隐藏节点同样不留假数据） */
const hideEl = (el) => { if (!el) return; scrubFakeText(el); el.style.display = 'none'; };
const hideAll = (els) => els.forEach(hideEl);

/* ==================== 专栏列表页 /category ==================== */

export async function initCategoryPage(app) {
  let cats = [];
  try {
    const res = await app.request('/app/categories');
    cats = (res && (res.list || res.categories)) || [];
  } catch (e) { cats = []; }

  // 分类 chips：接真实分类，点击拉对应分类内容
  const chipsBar = $('.filter-bar .chips') || $('.filter-group .chips');
  if (chipsBar && cats.length) {
    chipsBar.innerHTML = '';
    const all = document.createElement('span');
    all.className = 'chip active';
    all.textContent = '全部';
    chipsBar.appendChild(all);
    cats.forEach(c => {
      const chip = document.createElement('span');
      chip.className = 'chip';
      chip.textContent = c.name;
      chip.dataset.catId = c.id;
      chipsBar.appendChild(chip);
    });
    chipsBar.addEventListener('click', e => {
      const chip = e.target.closest('.chip');
      if (!chip) return;
      $$('.chip', chipsBar).forEach(x => x.classList.remove('active'));
      chip.classList.add('active');
      window.__zfCatId = chip.dataset.catId || '';
      loadCategoryPosts(app, 1);
    });
  }

  // 侧栏「开通会员」按钮：接到真实会员页，不再是点了没反应的摆设
  const memberBtn = $('.sidebar .btn-member');
  if (memberBtn && memberBtn.dataset.zfBound !== '1') {
    memberBtn.dataset.zfBound = '1';
    memberBtn.addEventListener('click', () => { location.href = PAGE_PATH + '/wallet'; });
  }

  // 侧栏「推荐作者」：用公开接口替换写死的示例人名/星级
  await fillSideAuthors(app);

  // 排序：最新 / 热门
  const sort = $('.sort-select');
  if (sort && sort.dataset.zfBound !== '1') {
    sort.dataset.zfBound = '1';
    sort.style.cursor = 'pointer';
    sort.title = '点击切换：最新 / 最热';
    sort.addEventListener('click', () => {
      window.__zfSort = window.__zfSort === 'hot' ? 'new' : 'hot';
      sort.textContent = '排序：' + (window.__zfSort === 'hot' ? '最热' : '最新更新');
      loadCategoryPosts(app, 1);
    });
  }

  // 分页占位：接成真实页码
  const pager = $('.pager');
  if (pager && pager.dataset.zfBound !== '1') {
    pager.dataset.zfBound = '1';
    pager.addEventListener('click', e => {
      const no = e.target.closest('.page-no');
      if (!no || !/^\d+$/.test(no.textContent.trim())) return;
      loadCategoryPosts(app, parseInt(no.textContent.trim(), 10));
    });
  }
  await loadCategoryPosts(app, 1);
  // SSR 失败降级时首屏带 zf-home-pending 遮罩；真实数据已注入，解除遮罩让内容显示
  document.documentElement.classList.remove('zf-home-pending');
}

/** 分类页侧栏推荐作者：接 /follow/suggest，无数据给中性空态（不保留假人名/星级） */
async function fillSideAuthors(app) {
  const rows = $$('.sidebar .side-card .author-row');
  if (!rows.length) return;
  let list = [];
  try {
    const res = await app.request('/follow/suggest?limit=3');
    list = (res && (res.list || res.users)) || [];
  } catch (e) { list = []; }
  if (!list.length) {
    setText(rows[0].querySelector('.author-name'), '暂无推荐作者');
    setText(rows[0].querySelector('.author-desc'), '稍后再来看看');
    setText(rows[0].querySelector('.author-score'), '');
    hideAll(rows.slice(1));
    return;
  }
  rows.forEach((row, i) => {
    const u = list[i];
    if (!u) { hideEl(row); return; }
    row.style.display = '';
    const name = displayName(u);
    setText(row.querySelector('.avatar-lg'), firstChar(name));
    setText(row.querySelector('.author-name'), name);
    setText(row.querySelector('.author-desc'), u.bio || '社区作者');
    setText(row.querySelector('.author-score'), num(u.follower_count) + ' 粉丝');
    goTo(row, PAGE_PATH + '/u/' + encodeURIComponent(u.username));
  });
}

/** 分页器：按真实页数重建页码，保留设计稿的省略号槽位；无内容时整体隐藏 */
function renderPager(pages, current) {
  const pager = $('.pager');
  if (!pager) return;
  if (!pages || pages <= 1) { hideEl(pager); return; }
  pager.style.display = '';
  const nos = $$('.page-no', pager);
  const cap = nos.length || 5;
  let seq;
  if (pages <= cap) {
    // 页数不超过槽位数：依次铺满，多余槽位隐藏
    seq = Array.from({ length: pages }, (_, i) => i + 1);
  } else if (cap >= 5) {
    // 5 槽位设计：常见 1 2 3 … 末页；当前页靠后时保留 1 … 当前 … 末页，避免页码缺失
    if (current <= 3) seq = [1, 2, 3, '…', pages];
    else if (current >= pages - 2) seq = [1, '…', pages - 2, pages - 1, pages];
    else seq = [1, '…', current, '…', pages];
  } else {
    seq = [1, '…', pages].slice(0, cap);
  }
  nos.forEach((el, i) => {
    if (i < seq.length) {
      el.style.display = '';
      el.textContent = String(seq[i]);
      el.classList.toggle('active', seq[i] === current);
    } else { hideEl(el); }
  });
}

async function loadCategoryPosts(app, page) {
  const grid = $('.grid');
  if (!grid) return;
  const catId = window.__zfCatId || '';
  const sort = window.__zfSort || 'new';
  const limit = 6;
  let list = [];
  let pages = 0;
  try {
    const url = catId
      ? `/posts/category?id=${catId}&page=${page}&limit=${limit}`
      : `/posts/timeline?page=${page}&limit=${limit}&sort=${sort}`;
    const res = await app.request(url);
    list = (res && (res.list || res.posts)) || [];
    pages = (res && res.pagination && Number(res.pagination.pages)) || (list.length ? Math.ceil(list.length / limit) : 0);
  } catch (e) { list = []; pages = 0; }

  const cards = $$('.card', grid);
  if (!list.length) {
    // 无真实内容：第一条卡片改为中性空态，其余隐藏；绝不保留假的「林晚秋 ¥39」示例
    if (cards[0]) {
      setText(cards[0].querySelector('.title'), '暂无内容');
      setText(cards[0].querySelector('.meta span:last-child'), catId ? '该分类还没有发布内容' : '暂时没有可展示的内容');
      const price = cards[0].querySelector('.price');
      if (price) { price.textContent = '—'; price.style.textDecoration = 'none'; }
      const old = cards[0].querySelector('.price-old');
      if (old) hideEl(old);
      setText(cards[0].querySelector('.link'), '返回首页');
      goTo(cards[0], PAGE_PATH + '/');
    }
    hideAll(cards.slice(1));
    renderPager(0, 1);
    return;
  }

  cards.forEach((card, i) => {
    const p = list[i];
    if (!p) { hideEl(card); return; }
    card.style.display = '';
    // 封面：真实图片优先（图片/视频封面），无图才保留设计稿的 emoji 占位
    const coverEl = card.querySelector('.cover');
    if (coverEl) {
      const src = coverOf(p);
      if (src) {
        const img = document.createElement('img');
        img.src = src;
        img.alt = '';
        img.loading = 'lazy';
        coverEl.textContent = '';
        coverEl.appendChild(img);
      }
    }
    setText(card.querySelector('.title'), p.title || plainText(p.content).slice(0, 40));
    setText(card.querySelector('.meta span:last-child'), `${displayName(p.user)} · ${timeAgo(p.created_at) || '最新'}`);
    const price = card.querySelector('.price');
    if (price) { price.textContent = priceLabel(p); price.style.textDecoration = 'none'; }
    const old = card.querySelector('.price-old');
    if (old) hideEl(old);
    setText(card.querySelector('.link'), p.paywall && p.paywall.locked ? '解锁' : '阅读');
    goTo(card, PAGE_PATH + '/p/' + p.id);
  });
  hideAll(cards.slice(list.length));
  renderPager(pages, page);
}

/* ==================== 文章详情页 /p/{id} ==================== */

export async function initPostPage(app) {
  const m = currentPath().match(/\/p\/(\d+)/);
  const postId = m ? m[1] : (window.__HUBLOG_POST__ && window.__HUBLOG_POST__.id);
  if (!postId) {
    // 裸 /post 模板页：没有具体文章，把设计稿写死的正文/评论/推荐清成中性态
    setText($('.article-title'), '暂无文章内容');
    setText($('.crumb'), '图文专栏 / 文章详情');
    const meta = $('.article-meta'); if (meta) meta.innerHTML = '';
    const body = $('.article-body');
    if (body) body.innerHTML = '<p>当前没有可展示的文章，请从图文专栏选择内容阅读。</p>';
    const mask = $('.pay-mask'); if (mask) hideEl(mask);
    const title = $('.comment-title'); if (title) title.textContent = '评论与答疑（0）';
    hideAll($$('.comment-card .comment'));
    $$('.aside-r .rel-item').forEach(el => {
      const t = el.querySelector('.rel-title'); const mt = el.querySelector('.rel-meta');
      if (t) t.textContent = '暂无相关推荐'; if (mt) mt.textContent = '—';
    });
    return;
  }
  const ssr = window.__HUBLOG_POST__;
  let post = ssr || null;
  try {
    const res = await app.request('/posts/detail?id=' + postId);
    if (res) post = res.post || res.detail || res;
  } catch (e) { /* SSR 数据兜底 */ }
  if (!post) return;

  // SSR 首屏注入的正文是纯文本；有真实接口时优先用 Markdown 渲染
  setText($('.article-title'), post.title);
  const crumb = $('.crumb');
  if (crumb) crumb.textContent = '图文专栏 / 文章详情';
  const meta = $('.article-meta');
  if (meta && meta.dataset.zfSsr !== '1') {
    meta.innerHTML = '';
    const author = document.createElement('span'); author.textContent = displayName(post.author || post.user);
    const avatar = document.createElement('span'); avatar.className = 'avatar-sm'; avatar.textContent = firstChar(author.textContent);
    const t = document.createElement('span'); t.textContent = '·';
    const tm = document.createElement('span'); tm.textContent = timeAgo(post.created_at) || '最新';
    meta.append(avatar, author, t, tm);
  }

  const body = $('.article-body');
  if (body && post.content && body.dataset.zfSsr !== '1') {
    body.innerHTML = renderSafeMarkdown(post.content);
  }

  // 付费墙：优先用详情接口自带的 post.paywall（游客/登录都可用，前端不猜价格）。
  // 不能再依赖 /content-pay/product——那是登录接口，游客 401 会导致付费墙被隐藏、误显示成免费全文。
  const mask = $('.pay-mask');
  let paywallVisible = false;
  if (mask) {
    const pw = post.paywall;
    if (pw && pw.locked && pw.price !== undefined) {
      const price = String(pw.price);
      setText(mask.querySelector('.pay-price'), '¥' + price);
      const unlockBtn = mask.querySelector('.btn-pay');
      if (unlockBtn) {
        unlockBtn.dataset.zfBound = '1';
        unlockBtn.textContent = '解锁全文 ¥' + price;
        // info 传 null：buyProduct 内部 requireLogin 会先引导游客登录；
        // 已登录者购买时接口价格由服务端读，积分汇率非必需（0 表示不用积分）
        unlockBtn.addEventListener('click', () => buyProduct(app, 'post', postId, null));
      }
      const singleBtn = mask.querySelector('.btn-outline');
      if (singleBtn) {
        singleBtn.dataset.zfBound = '1';
        hideEl(singleBtn); // 单篇即本文，避免两个按钮重复
      }
      paywallVisible = true;
    } else {
      // 未锁定（免费帖或已解锁）：隐藏付费墙
      hideEl(mask);
    }
  }

  // 左栏目录：按真实正文标题生成，点击定位；右栏推荐：真实帖子，点击跳详情
  bindToc(app, paywallVisible);
  await bindRelated(app, post);

  bindArticleActions(app, postId);
  // 评论随详情接口返回；后端无独立评论列表接口，无数据时保留设计稿示例
  renderComments(post.comments || []);
  bindCommentCompose(app, postId);
}

/** 左栏「本章目录」：按正文真实标题生成可点击锚点，替代设计稿写死的假章节 */
function bindToc(app, paywallVisible) {
  const list = $('.toc-list');
  const body = $('.article-body');
  if (!list || !body) return;
  const heads = $$('h3, h4', body);
  // SSR 已按真实正文生成目录：只补锚点与点击，绝不重建 DOM（避免首屏跳变）
  if (list.dataset.zfSsr === '1') {
    heads.forEach((h, i) => { if (!h.id) h.id = 'toc-sec-' + i; });
    $$('.toc-item[data-target]', list).forEach(item => {
      const target = document.getElementById(item.dataset.target);
      if (target) goTo(item, '#' + target.id);
    });
    return;
  }
  if (!heads.length) {
    // 正文无小标题（如纯段落图文）：隐藏整张假目录卡，不保留设计稿写死的章节
    const aside = list.closest('.toc') || list.closest('.toc-card') || list;
    aside.style.display = 'none';
    return;
  }
  const titleEl = $('.toc-title');
  if (titleEl) titleEl.textContent = '本文目录';
  heads.forEach((h, i) => { if (!h.id) h.id = 'toc-sec-' + i; });
  list.innerHTML = '';
  const items = [];
  let suppressUntil = 0; // 点击触发平滑滚动期间，不让滚动监听覆盖高亮
  heads.forEach((h, i) => {
    const label = (h.textContent || '').trim().replace(/^\d+[.、·\s]+/, '');
    const item = document.createElement('div');
    item.className = 'toc-item' + (i === 0 ? ' current' : '');
    item.textContent = String(i + 1).padStart(2, '0') + ' · ' + (label.length > 16 ? label.slice(0, 15) + '…' : label);
    item.title = label;
    item.style.cursor = 'pointer';
    item.addEventListener('click', () => {
      h.scrollIntoView({ behavior: 'smooth', block: 'start' });
      items.forEach(x => x.classList.remove('current'));
      item.classList.add('current');
      suppressUntil = Date.now() + 900;
    });
    items.push(item);
    list.appendChild(item);
  });
  // 付费未解锁：末尾加真实解锁入口（不是假章节），点击滚到付费墙
  if (paywallVisible) {
    const lock = document.createElement('div');
    lock.className = 'toc-item locked';
    lock.textContent = String(heads.length + 1).padStart(2, '0') + ' · 订阅后解锁完整内容';
    lock.style.cursor = 'pointer';
    lock.addEventListener('click', () => {
      const mask = $('.pay-mask');
      if (mask) mask.scrollIntoView({ behavior: 'smooth', block: 'center' });
      app.showToast('订阅专栏后可阅读完整内容');
    });
    list.appendChild(lock);
  }
  // 滚动时高亮当前章节
  let ticking = false;
  window.addEventListener('scroll', () => {
    if (ticking || Date.now() < suppressUntil) return;
    ticking = true;
    requestAnimationFrame(() => {
      let active = 0;
      heads.forEach((h, i) => { if (h.getBoundingClientRect().top <= 160) active = i; });
      items.forEach((x, i) => x.classList.toggle('current', i === active));
      ticking = false;
    });
  }, { passive: true });
}

/** 右栏「相关专栏 / 作者其他内容」：用站点真实帖子填充，点击跳真实详情 */
async function bindRelated(app, post) {
  const cards = $$('.aside-r .side-card');
  if (!cards.length) return;
  const host = $('.aside-r');
  if (host && host.dataset.zfSsr === '1') {
    $$('.rel-item[data-href]', host).forEach(el => goTo(el, el.dataset.href));
    return;
  }
  let pool = [];
  try {
    const res = await app.request('/posts/timeline?page=1&limit=12');
    pool = (res && (res.list || res.posts)) || [];
  } catch (e) { pool = []; }
  const others = pool.filter(p => String(p.id) !== String(post.id));
  if (!others.length) {
    // 无真实推荐内容：隐藏写死的「产品经理入门实战」等示例，给中性空态
    cards.forEach((card) => {
      const st = card.querySelector('.side-title');
      if (st && st.textContent.includes('相关')) st.textContent = st.textContent.includes('作者') ? '作者其他内容' : '相关阅读';
      const related = card.querySelector('.related');
      if (related) {
        related.innerHTML = '';
        const tip = document.createElement('div');
        tip.className = 'rel-item';
        const info = document.createElement('div'); info.className = 'rel-info';
        const t = document.createElement('div'); t.className = 'rel-title'; t.textContent = '暂无相关内容';
        const meta = document.createElement('div'); meta.className = 'rel-meta'; meta.textContent = '稍后再来看看';
        info.append(t, meta); tip.appendChild(info); related.appendChild(tip);
      }
    });
    return;
  }
  const catId = post.category_id;
  const author = displayName(post.author || post.user);
  const sameCat = catId ? others.filter(p => String(p.category_id) === String(catId)) : [];
  const rel = [...sameCat, ...others.filter(p => !sameCat.includes(p))].slice(0, 3);
  const sameAuthor = others.filter(p => displayName(p.author || p.user) === author).slice(0, 3);

  const fill = (box, list, covers) => {
    if (!box || !list.length) return;
    box.innerHTML = '';
    list.forEach((p, i) => {
      const el = document.createElement('div'); el.className = 'rel-item';
      const cover = document.createElement('div'); cover.className = 'rel-cover';
      // 优先显示帖子真实封面（图片优先，视频取 cover）；无图时才降级为 emoji 占位
      const imgs = Array.isArray(p && p.images) ? p.images : [];
      const vids = Array.isArray(p && p.videos) ? p.videos : [];
      const src = safeUrl(imgs[0] || (vids[0] && vids[0].cover) || '');
      if (src) {
        const img = document.createElement('img');
        img.src = src; img.alt = ''; img.loading = 'lazy';
        cover.appendChild(img);
      } else {
        cover.textContent = covers[i % covers.length];
      }
      const info = document.createElement('div'); info.className = 'rel-info';
      const t = document.createElement('div'); t.className = 'rel-title'; t.textContent = p.title || '（无标题）';
      const meta = document.createElement('div'); meta.className = 'rel-meta';
      meta.textContent = displayName(p.author || p.user) + ' · ' + num(p.view_count) + ' 浏览';
      info.append(t, meta); el.append(cover, info);
      if (p.id) goTo(el, PAGE_PATH + '/p/' + p.id);
      box.appendChild(el);
    });
  };
  const covers = ['📐', '🎯', '🚀'];
  // 第一张卡：相关专栏（同分类优先，不足用其它补）
  if (cards[0]) {
    const st = cards[0].querySelector('.side-title');
    if (st) st.textContent = '相关阅读';
    fill(cards[0].querySelector('.related'), rel, covers);
  }
  // 第二张卡：作者其他内容（同作者优先，不足用其它补）
  if (cards[1]) {
    const arr = sameAuthor.length ? sameAuthor : others.slice(0, 2);
    fill(cards[1].querySelector('.related'), arr, ['✍️', '📚', '💡']);
  }
}

/** 评论发表：POST /posts/comment，成功后插入列表顶部并更新计数 */
function bindCommentCompose(app, postId) {
  const form = $('#commentCompose');
  const input = $('.comment-input');
  if (!form || !input || form.dataset.zfBound === '1') return;
  form.dataset.zfBound = '1';
  form.addEventListener('submit', (e) => {
    e.preventDefault();
    requireLogin(app, async () => {
      const content = (input.value || '').trim();
      if (!content) { app.showToast('请先写下评论内容'); input.focus(); return; }
      const submit = $('.comment-submit', form);
      const old = submit ? submit.textContent : '';
      if (submit) { submit.disabled = true; submit.textContent = '发表中…'; }
      try {
        const res = await app.request('/posts/comment', {
          method: 'POST',
          body: { post_id: Number(postId), content },
        });
        const comment = res && (res.comment || res);
        prependComment(comment, content);
        input.value = '';
        app.showToast('评论发表成功');
      } catch (err) {
        app.showToast(err.message || '评论失败，请稍后重试');
      } finally {
        if (submit) { submit.disabled = false; submit.textContent = old; }
      }
    });
  });
}

/** 把新评论插到列表顶部（发表框之后、示例评论之前），并把计数 +1 */
function prependComment(comment, fallbackContent) {
  const card = $('.comment-card');
  if (!card) return;
  const el = document.createElement('div');
  el.className = 'comment';
  const av = document.createElement('div'); av.className = 'c-avatar';
  av.textContent = firstChar(displayName(comment && (comment.user || comment.author)) || '我');
  const bd = document.createElement('div'); bd.className = 'c-body';
  const hd = document.createElement('div'); hd.className = 'c-head';
  const nm = document.createElement('span'); nm.className = 'c-name';
  nm.textContent = displayName(comment && (comment.user || comment.author)) || '我';
  const tm = document.createElement('span'); tm.className = 'c-time'; tm.textContent = '刚刚';
  const tx = document.createElement('div'); tx.className = 'c-text';
  tx.textContent = (comment && comment.content) || fallbackContent;
  hd.append(nm, tm); bd.append(hd, tx); el.append(av, bd);
  const compose = $('.comment-compose', card);
  const anchor = compose ? compose.nextSibling : (card.querySelector('.comment-title')?.nextSibling || null);
  card.insertBefore(el, anchor);
  const title = card.querySelector('.comment-title');
  if (title) {
    const mm = title.textContent.match(/(\d+)/);
    const n = mm ? parseInt(mm[1], 10) + 1 : 1;
    setText(title, `评论与答疑（${n}）`);
  }
}

function bindArticleActions(app, postId) {
  $$('.act-btn').forEach(btn => {
    if (btn.dataset.zfBound === '1') return;
    btn.dataset.zfBound = '1';
    btn.style.cursor = 'pointer';
    const label = btn.textContent.trim();
    btn.addEventListener('click', async () => {
      if (label.includes('收藏')) {
        requireLogin(app, async () => {
          try {
            const res = await app.request('/favorites/toggle', { method: 'POST', body: { post_id: Number(postId) } });
            btn.textContent = res && res.favorited ? '★ 已收藏' : '☆ 收藏';
            app.showToast(res && res.favorited ? '已收藏' : '已取消收藏');
          } catch (e) { app.showToast(e.message || '操作失败'); }
        });
      } else if (label.includes('记笔记')) {
        app.showToast('笔记功能请在移动端使用');
      } else if (label.includes('分享')) {
        const url = location.href;
        if (navigator.clipboard && navigator.clipboard.writeText) {
          navigator.clipboard.writeText(url).then(() => app.showToast('链接已复制')).catch(() => app.showToast('请手动复制地址栏链接'));
        } else {
          window.prompt('复制分享链接：', url);
        }
      }
    });
  });
}

function renderComments(list) {
  const card = $('.comment-card');
  if (!card || card.dataset.zfSsr === '1') return;
  // 无论接口是否有数据，先移除设计稿写死的示例评论（陈**/王**）
  $$('.comment', card).forEach(c => c.remove());
  if (!Array.isArray(list) || !list.length) {
    setText(card.querySelector('.comment-title'), '评论与答疑（0）');
    return;
  }
  list.forEach(c => {
    const el = document.createElement('div');
    el.className = 'comment';
    const av = document.createElement('div'); av.className = 'c-avatar'; av.textContent = firstChar(displayName(c.user));
    const bd = document.createElement('div'); bd.className = 'c-body';
    const hd = document.createElement('div'); hd.className = 'c-head';
    const nm = document.createElement('span'); nm.className = 'c-name'; nm.textContent = displayName(c.user);
    const tm = document.createElement('span'); tm.className = 'c-time'; tm.textContent = timeAgo(c.created_at);
    const tx = document.createElement('div'); tx.className = 'c-text'; tx.textContent = c.content || '';
    hd.append(nm, tm); bd.append(hd, tx); el.append(av, bd);
    card.insertBefore(el, card.querySelector('.comment-title')?.nextSibling || null);
  });
  setText(card.querySelector('.comment-title'), `评论与答疑（${list.length}）`);
}

/** 内容付费购买闭环 */
async function buyProduct(app, productType, targetId, info) {
  requireLogin(app, async () => {
    try {
      if (info && info.point_rate > 0) {
        const use = window.prompt(`可用积分抵扣（当前积分汇率 ${info.point_rate} 积分=¥1，输入 0 表示不用）：`, '0');
        const usePoints = Math.max(0, parseInt(use || '0', 10) || 0);
        const res = await app.request('/content-pay/buy', { method: 'POST', body: { product_type: productType, target_id: targetId, use_points: usePoints } });
        app.showToast(res && res.already_unlocked ? '已解锁' : '解锁成功');
      } else {
        const res = await app.request('/content-pay/buy', { method: 'POST', body: { product_type: productType, target_id: targetId, use_points: 0 } });
        app.showToast(res && res.already_unlocked ? '已解锁' : '解锁成功');
      }
      setTimeout(() => location.reload(), 800);
    } catch (e) {
      if (e.code === 402) app.showToast('余额不足，请先充值');
      else app.showToast(e.message || '购买失败');
    }
  });
}

/* ==================== 搜索结果页 /search ==================== */

export async function initSearchPage(app) {
  const q = new URLSearchParams(location.search).get('q') || '';
  const summary = $('.search-summary');
  const results = $$('.result', $('.content'));
  const counts = $$('.filter-tabs .count');
  if (!q) {
    // 无关键词：清空设计稿写死的示例词/示例结果，给中性引导
    const big = $('.search-input');
    if (big) big.value = '';
    if (summary) summary.textContent = '请输入关键词，搜索专栏、文章或作者';
    hideAll(results);
    counts.forEach(c => { c.textContent = '0'; });
    return;
  }
  // 两个 <b> 各司其职：关键词（escapeHtml 防 XSS）与结果条数，避免条数覆盖关键词
  if (summary) summary.innerHTML = `找到与 “<b>${escapeHtml(q)}</b>” 相关的内容共 <b class="zf-sum-count">0</b> 条`;

  let list = [];
  try {
    const res = await app.request('/search?q=' + encodeURIComponent(q) + '&page=1&limit=20');
    list = (res && (res.list || res.posts || res.items)) || [];
  } catch (e) { list = []; }
  if (!list.length) {
    // 无结果：隐藏全部示例结果，绝不留下写死的「职场写作进阶指南 ¥39」等假数据
    if (summary) summary.textContent = `未找到与「${q}」相关的内容`;
    hideAll(results);
    counts.forEach((c, i) => { c.textContent = '0'; });
    return;
  }
  setText(summary && summary.querySelector('.zf-sum-count'), String(list.length));
  if (counts[0]) counts[0].textContent = String(list.length);
  if (counts[1]) counts[1].textContent = '0';
  if (counts[2]) counts[2].textContent = '0';
  const content = $('.content');
  results.forEach((el, i) => {
    const p = list[i];
    if (!p) { hideEl(el); return; }
    el.style.display = '';
    const title = el.querySelector('.r-title');
    if (title) {
      title.textContent = p.title || plainText(p.content).slice(0, 60);
      // 关键词高亮
      const re = new RegExp(`(${q.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')})`, 'gi');
      title.innerHTML = escapeHtml(title.textContent).replace(re, '<mark>$1</mark>');
    }
    setText(el.querySelector('.r-desc'), plainText(p.summary || p.content).slice(0, 90));
    const meta = el.querySelector('.r-meta');
    if (meta) meta.innerHTML = `<span>${escapeHtml(displayName(p.user))}</span><span>${escapeHtml(timeAgo(p.created_at) || '最新')}</span>`;
    const type = el.querySelector('.r-type');
    if (type) type.textContent = '内容';
    const price = el.querySelector('.r-price');
    if (price) hideEl(price);
    const author = el.querySelector('.r-author');
    if (author) hideEl(author);
    goTo(el, PAGE_PATH + '/p/' + p.id);
  });
  hideAll(results.slice(list.length));

  // 筛选 tabs：全部时显示帖子，作者 tab 用 /user/search
  const tabs = $('.filter-tabs');
  if (tabs && tabs.dataset.zfBound !== '1') {
    tabs.dataset.zfBound = '1';
    tabs.addEventListener('click', async e => {
      const tab = e.target.closest('.ftab');
      if (!tab) return;
      $$('.ftab', tabs).forEach(x => x.classList.remove('active'));
      tab.classList.add('active');
      const label = tab.textContent.trim();
      if (label.startsWith('作者')) {
        try {
          const users = await app.request('/user/search?keyword=' + encodeURIComponent(q) + '&limit=20');
          const ulist = (users && (users.list || users.users)) || [];
          const content = $('.content');
          $$('.result', content).forEach((el, i) => {
            const u = ulist[i];
            if (!u) { hideEl(el); return; }
            el.style.display = '';
            const au = el.querySelector('.r-author') || el;
            au.style.display = '';
            setText(au.querySelector('.a-name'), displayName(u));
            setText(au.querySelector('.a-desc'), u.bio || '社区作者');
            setText(au.querySelector('.a-score'), num(u.follower_count) + ' 粉丝');
            goTo(au, PAGE_PATH + '/u/' + encodeURIComponent(u.username));
          });
        } catch (err) { app.showToast('作者搜索暂不可用'); }
      } else {
        initSearchPage(app);
      }
    });
  }
}

/* ==================== 发布页 /write ==================== */

export async function initWritePage(app) {
  const btn = $('.btn-publish');
  const draft = $('.btn-draft');
  if (!btn) return;
  const DRAFT = 'zf_write_draft';
  const title = $('.form-col .input');
  const textarea = $('.textarea');
  const category = $('.form-col .select');

  // 「所属专栏 / 分类标签」的下拉与 pill 用真实分类填充，去掉写死的示例专栏名
  let cats = [];
  try {
    const res = await app.request('/app/categories');
    cats = (res && (res.list || res.categories)) || [];
  } catch (e) { cats = []; }
  if (cats.length && category) {
    category.innerHTML = '';
    cats.forEach(c => {
      const opt = document.createElement('option');
      opt.value = String(c.id);
      opt.textContent = c.name || ('分类 ' + c.id);
      category.appendChild(opt);
    });
  }
  const pillHost = $('.form-col .radio-pills');
  if (cats.length && pillHost) {
    pillHost.innerHTML = '';
    cats.slice(0, 8).forEach((c, i) => {
      const pill = document.createElement('span');
      pill.className = 'pill' + (i === 0 ? ' active' : '');
      pill.textContent = c.name || ('分类 ' + c.id);
      pillHost.appendChild(pill);
    });
  }

  const collect = () => ({
    title: (title && title.value || '').trim(),
    content: (textarea && textarea.value || '').trim(),
    category_id: category && category.value ? Number(category.value) : undefined,
  });

  if (draft && draft.dataset.zfBound !== '1') {
    draft.dataset.zfBound = '1';
    draft.addEventListener('click', () => {
      try { localStorage.setItem(DRAFT, JSON.stringify(collect())); app.showToast('草稿已保存到本机'); }
      catch (e) { app.showToast('草稿保存失败'); }
    });
    try {
      const saved = JSON.parse(localStorage.getItem(DRAFT) || 'null');
      if (saved && title && textarea) { title.value = saved.title || ''; textarea.value = saved.content || ''; }
    } catch (e) {}
  }

  if (btn.dataset.zfBound !== '1') {
    btn.dataset.zfBound = '1';
    btn.addEventListener('click', async () => {
      requireLogin(app, async () => {
        const data = collect();
        if (!data.title) { app.showToast('请填写标题'); title && title.focus(); return; }
        if (!data.content) { app.showToast('请填写正文'); textarea && textarea.focus(); return; }
        const old = btn.textContent;
        btn.textContent = '发布中…'; btn.disabled = true;
        try {
          const res = await app.request('/posts', { method: 'POST', body: data });
          try { localStorage.removeItem(DRAFT); } catch (e) {}
          app.showToast(res && res.pending_review ? '已提交，等待审核' : '发布成功');
          const id = res && (res.id || res.post_id);
          setTimeout(() => { location.href = id ? (PAGE_PATH + '/p/' + id) : HOME_URL; }, 800);
        } catch (e) {
          app.showToast(e.message || '发布失败，请稍后重试');
          btn.textContent = old; btn.disabled = false;
        }
      });
    });
  }

  // 模式切换 / 标签 pill 的选中态（不影响业务，只做交互反馈）
  $$('.mode-switch .mode, .radio-pills .pill').forEach(el => {
    if (el.dataset.zfBound === '1') return;
    el.dataset.zfBound = '1';
    el.style.cursor = 'pointer';
    el.addEventListener('click', () => {
      $$(`.${el.className.split(' ')[0]}`).forEach(x => x.classList.remove('active'));
      el.classList.add('active');
      if (el.className.includes('mode') && el.textContent.includes('问答')) {
        app.showToast('悬赏问答暂未开放，可发布普通内容');
      }
    });
  });
}

/* ==================== 专栏详情页 /column ==================== */

export async function initColumnPage(app) {
  const buyBtn = $('.buy-card .buy-btn');
  const trialBtn = $('.buy-card .ghost-btn');
  const followBtn = $('.author-box .btn-follow');
  if (!buyBtn) return;

  // 设计稿专栏是示例内容，后端 column 详情仅登录可见（/content-pay/column 需鉴权）
  const colId = Number(new URLSearchParams(location.search).get('id') || window.__zfColumnId || 0);
  let real = null;
  if (colId && app.user) {
    try { real = await app.request('/content-pay/column?id=' + colId); } catch (e) { real = null; }
  }
  if (real) {
    // 真实专栏：标题/简介/目录条数/价格均由服务端给出，前端不猜
    setText($('.intro-title'), real.title);
    setText($('.intro-desc'), real.summary);
    const stats = $$('.intro-stats .stat');
    if (stats[0]) setText(stats[0].querySelector('.stat-num'), (real.item_count || 0) + ' 篇');
    if (stats[1]) setText(stats[1].querySelector('.stat-num'), real.unlocked ? '已解锁' : '未订阅');
    if (stats[2]) setText(stats[2].querySelector('.stat-num'), '—');
    if (stats[3]) setText(stats[3].querySelector('.stat-num'), real.valid_days ? (real.valid_days + ' 天有效') : '长期有效');
    const outline = $('.outline');
    if (outline && Array.isArray(real.items)) {
      outline.innerHTML = '';
      real.items.forEach((it, i) => {
        const row = document.createElement('div'); row.className = 'outline-item';
        const no = document.createElement('div'); no.className = 'chapter-no'; no.textContent = String(i + 1).padStart(2, '0');
        const main = document.createElement('div'); main.className = 'chapter-main';
        const name = document.createElement('div'); name.className = 'chapter-name'; name.textContent = it.title || ('章节 ' + (i + 1));
        const meta = document.createElement('div'); meta.className = 'chapter-meta'; meta.textContent = real.unlocked ? '已解锁' : '订阅后可读';
        main.append(name, meta);
        const state = document.createElement('div'); state.className = 'chapter-state' + (real.unlocked ? ' free' : ''); state.textContent = real.unlocked ? '已解锁' : '订阅可读';
        row.append(no, main, state); outline.appendChild(row);
      });
    }
  } else {
    // 无真实专栏接口数据：把整页写死的示例标题/价格/学员评价清空为中性空态
    setText($('.intro-title'), '专栏详情');
    setText($('.intro-desc'), '当前为演示专栏，暂未开放订阅。可前往图文专栏浏览真实内容。');
    const stats = $$('.intro-stats .stat-num');
    stats.forEach(s => { s.textContent = '—'; });
    const tags = $('.intro-tags');
    if (tags) tags.innerHTML = '';
    const outline = $('.outline');
    if (outline) {
      outline.innerHTML = '';
      const tip = document.createElement('div'); tip.className = 'outline-item';
      const main = document.createElement('div'); main.className = 'chapter-main';
      const name = document.createElement('div'); name.className = 'chapter-name'; name.textContent = '暂无公开目录';
      const meta = document.createElement('div'); meta.className = 'chapter-meta'; meta.textContent = '前往图文专栏查看真实内容';
      main.append(name, meta); tip.appendChild(main); outline.appendChild(tip);
    }
    setText($('.author-box .author-name'), '—');
    setText($('.author-box .author-desc'), '暂无专栏作者信息');
    const reviewTitle = $$('.block-title').find(el => el.textContent.includes('学员评价'));
    if (reviewTitle) reviewTitle.textContent = '学员评价（0）';
    hideAll($$('.review'));
    setText($('.price-now'), '—');
    const oldPrice = $('.price-old');
    if (oldPrice) hideEl(oldPrice);
    hideAll($$('.buy-benefits .b-buy'));
    setText($('.buy-card .price-note'), '订阅功能需站点开通付费专栏后可用');
  }

  if (trialBtn && trialBtn.dataset.zfBound !== '1') {
    trialBtn.dataset.zfBound = '1';
    trialBtn.addEventListener('click', () => {
      location.href = PAGE_PATH + '/category'; // 试读跳真实内容列表
    });
  }

  if (followBtn && followBtn.dataset.zfBound !== '1') {
    followBtn.dataset.zfBound = '1';
    followBtn.addEventListener('click', () => {
      requireLogin(app, () => app.showToast('专栏作者关注功能需在作者主页使用'));
    });
  }

  if (buyBtn.dataset.zfBound === '1') return;
  buyBtn.dataset.zfBound = '1';
  buyBtn.addEventListener('click', async () => {
    if (!app.user) { app.showToast('请先登录后再订阅'); authGoLogin(app); return; }
    if (!colId || !real) {
      // 演示专栏的「订阅」按钮变成真实可跳转的引导，不留骗人的 ¥39
      location.href = PAGE_PATH + '/category';
      return;
    }
    try {
      const info = await app.request('/content-pay/product?column_id=' + colId);
      await buyProduct(app, 'column', colId, info);
    } catch (e) {
      app.showToast(e.message || '该专栏暂未开放订阅');
    }
  });
  if (buyBtn.textContent.includes('¥')) buyBtn.textContent = real ? '订阅专栏' : '浏览真实内容';
}

function authGoLogin(app) {
  const back = location.pathname + location.search;
  location.href = PAGE_PATH + '/login?redirect=' + encodeURIComponent(back);
}

/* ==================== 专家咨询页 /consult ==================== */

export async function initConsultPage(app) {
  // 后端无「专家咨询预约」业务接口：套餐价格作为服务档位示例保留，按钮明确提示暂未开放
  $$('.plans .plan-btn').forEach(btn => {
    if (btn.dataset.zfNobiz === '1' || btn.dataset.zfBound === '1') return;
    btn.dataset.zfNobiz = '1';
    btn.style.cursor = 'pointer';
    btn.addEventListener('click', () => {
      app.showToast('专家咨询预约服务暂未开放，敬请期待');
    });
  });
  // 真实内容列表：用站点公开帖子填充「相关阅读」，点击跳真实详情
  const feed = $('#consultFeed');
  if (!feed) return;
  let list = [];
  try {
    const res = await app.request('/posts/timeline?page=1&limit=6');
    list = (res && (res.list || res.posts)) || [];
  } catch (e) { list = []; }
  if (!list.length) {
    feed.innerHTML = '<div class="feed-empty">暂无可展示的内容</div>';
    return;
  }
  feed.innerHTML = '';
  list.forEach(p => {
    const card = document.createElement('div');
    card.className = 'feed-card';
    const cover = coverOf(p);
    const title = p.title || plainText(p.content).slice(0, 40) || '（无标题）';
    card.innerHTML = `<div class="feed-cover">${cover ? `<img src="${escapeHtml(cover)}" alt="" loading="lazy">` : '<span>✦</span>'}</div>`
      + `<div class="feed-body"><div class="feed-title">${escapeHtml(title)}</div>`
      + `<div class="feed-meta">${escapeHtml(displayName(p.author || p.user))} · ${num(p.view_count)} 浏览</div></div>`;
    if (p.id) goTo(card, PAGE_PATH + '/p/' + p.id);
    feed.appendChild(card);
  });
}

/* ==================== 会员套餐页 /wallet ==================== */

/** 价格是公开营销信息：从 /site/config 的 vip_plans 读真实后台配置，
 *  游客也能看到「各档多少钱」。无数据时保持中性态「—」，绝不臆造价格。 */
function fillPublicPrices(app, plans, labelOf) {
  const list = (app.siteConfig && app.siteConfig.vip_plans) || [];
  const opts = window.__THEME_OPTIONS__ || {};
  const symbol = (typeof opts.price_symbol === 'string' && opts.price_symbol.trim().length > 0
    && opts.price_symbol.trim().length <= 4) ? opts.price_symbol.trim() : '¥';
  plans.forEach((p, i) => {
    const sp = list[i];
    if (!sp) return;
    const name = p.querySelector('.plan-name');
    if (name) setText(name, labelOf(sp));
    const cycle = p.querySelector('.plan-cycle');
    if (cycle) setText(cycle, `${sp.days} 天有效期`);
    const now = p.querySelector('.price-now');
    if (now && sp.price !== undefined) now.textContent = symbol + Number(sp.price).toFixed(0);
    const old = p.querySelector('.price-old');
    if (old) hideEl(old);
  });
  return list.length > 0;
}

export async function initWalletPage(app) {
  const plans = $$('.plan');
  if (!plans.length) return;
  // 后端权威：level 1/2/3 = 30/90/365 天，档位名按天数派生，不用前端臆造的「青铜/白银/黄金」
  const labelOf = (sp) => sp.days >= 365 ? '年度会员' : (sp.days >= 90 ? '季度会员' : '月度会员');
  fillPublicPrices(app, plans, labelOf);

  // 查看页面不强制跳登录；只在点开通按钮时引导
  if (!app.user) {
    plans.forEach(p => {
      const b = p.querySelector('.plan-btn');
      if (b && b.dataset.zfBound !== '1') {
        b.dataset.zfBound = '1';
        b.addEventListener('click', () => app.showToast('请先登录后再开通会员'));
      }
    });
    return;
  }
  // 登录态：用 /pay/vip-info 标记「当前档位」并绑定购买（价格仍用公开配置，失败不影响展示）
  let info = null;
  try { info = await app.request('/pay/vip-info'); } catch (e) { return; }
  const serverPlans = (info && info.plans) || [];
  if (!serverPlans.length) return;
  plans.forEach((p, i) => {
    const sp = serverPlans[i];
    if (!sp) return;
    const btn = p.querySelector('.plan-btn');
    if (!btn) return;
    if (sp.current) btn.textContent = '当前档位';
    if (btn.dataset.zfBound === '1') return;
    btn.dataset.zfBound = '1';
    btn.addEventListener('click', async () => {
      if (sp.current) { app.showToast('当前已是该档位'); return; }
      try {
        await app.request('/pay/vip-buy', { method: 'POST', body: { level: sp.level, use_points: 0 } });
        app.showToast('开通成功');
        setTimeout(() => location.reload(), 800);
      } catch (e) {
        // 402 = 站点未开通 finance 模块（License 门禁），不是余额不足；不误导用户去充值
        app.showToast(e.code === 402 ? '本站暂未开通会员服务，请联系管理员' : (e.message || '开通失败'));
      }
    });
  });
}

/* ==================== 个人中心 /u/{username} ==================== */

/** 已购列表无真实数据时，把写死的「职场写作进阶指南 62%」清成中性态 */
function clearBoughtFakes() {
  const boughtList = $('.bought-list');
  if (!boughtList) return;
  const items = $$('.bought', boughtList);
  if (items[0]) {
    setText(items[0].querySelector('.b-title'), '暂无已购内容');
    setText(items[0].querySelector('.b-meta'), '登录后查看你的订阅与解锁记录');
    setText(items[0].querySelector('.b-status'), '去逛逛');
    goTo(items[0], PAGE_PATH + '/category');
  }
  hideAll(items.slice(1));
}

/** 个人中心无真实数据时，把写死的统计/进度/订单/徽标清成中性态 */
function clearUserCenterFakes() {
  setText($('.u-name'), '我的账户');
  setText($('.u-level'), '普通会员');
  setText($('.mp-name'), '登录后可查看会员权益');
  $$('.stat-num').forEach(el => { el.textContent = '—'; });
  hideAll($$('.menu-badge'));
  clearBoughtFakes();
  hideAll($$('.b-progress'));
  const tbody = $('.order-table tbody');
  if (tbody) {
    tbody.innerHTML = '';
    const tr = document.createElement('tr');
    const td = document.createElement('td');
    td.colSpan = 5;
    td.textContent = '暂无订单记录';
    tr.appendChild(td); tbody.appendChild(tr);
  }
}

function bindUserMenu(app) {
  // 菜单项：已知页面直接跳转，其余给提示
  $$('.menu-item').forEach(item => {
    if (item.dataset.zfBound === '1') return;
    item.dataset.zfBound = '1';
    item.style.cursor = 'pointer';
    item.addEventListener('click', () => {
      const label = item.textContent.replace(/\d+/g, '').trim();
      const map = { '收藏与笔记': '/favorites', '消息通知': '/messages' };
      if (map[label]) location.href = PAGE_PATH + map[label];
      else if (label === '账户设置') app.showToast('账户设置请在移动端完成');
      else app.showToast(`「${label}」暂未开放`);
    });
  });
}

export async function initUserCenter(app) {
  if (!app.user) {
    clearUserCenterFakes();
    bindUserMenu(app);
    return;
  }
  let entitlements = [], orders = [], wallet = null;
  try { entitlements = await app.request('/content-pay/entitlements'); } catch (e) {}
  try { orders = await app.request('/content-pay/orders?page=1&limit=10'); } catch (e) {}
  try { wallet = await app.request('/pay/wallet'); } catch (e) {}

  const u = app.user || {};
  setText($('.u-name'), u.nickname || u.username || '我的账户');
  const av = $('.u-avatar');
  if (av) {
    const src = app.resolveAvatar(u.avatar);
    if (src) { av.innerHTML = `<img src="${escapeHtml(safeUrl(src) || src)}" alt="">`; }
  }
  setText($('.u-level'), wallet && wallet.vip_level > 0 ? ('VIP ' + wallet.vip_level) : '普通会员');
  setText($('.mp-name'), wallet && wallet.vip_expire_at
    ? ('会员有效期至 ' + String(wallet.vip_expire_at).slice(0, 10))
    : '当前为普通会员，暂无有效期');

  const list = (entitlements && (entitlements.list || entitlements)) || [];
  const boughtList = $('.bought-list');
  if (boughtList && Array.isArray(list) && list.length) {
    boughtList.innerHTML = '';
    list.slice(0, 5).forEach(it => {
      const el = document.createElement('div');
      el.className = 'bought';
      el.innerHTML = '<div class="b-cover">📖</div><div class="b-info"><div class="b-title"></div><div class="b-meta"></div></div>'
        + '<div class="b-status">继续阅读</div>';
      setText(el.querySelector('.b-title'), it.title || ('内容 #' + (it.target_id || it.id)));
      setText(el.querySelector('.b-meta'), (it.product_type === 'column' ? '专栏订阅' : '单篇解锁') + (it.expire_at ? ' · 有效至 ' + String(it.expire_at).slice(0, 10) : ''));
      boughtList.appendChild(el);
    });
  } else {
    // 无真实订阅：清掉写死的「职场写作进阶指南 62%」示例
    clearBoughtFakes();
  }
  // 后端无「学习进度」接口：一律隐藏设计稿写死的进度条
  hideAll($$('.b-progress'));

  const tbody = $('.order-table tbody');
  const ordersList = (orders && (orders.list || orders)) || [];
  if (tbody && Array.isArray(ordersList) && ordersList.length) {
    tbody.innerHTML = '';
    ordersList.slice(0, 5).forEach(o => {
      const tr = document.createElement('tr');
      const cells = [o.title || ('订单 #' + o.id), (o.product_type === 'column' ? '专栏订阅' : '单篇解锁'), '¥' + Number(o.price || 0).toFixed(2), String(o.created_at || '').slice(0, 10), '已完成'];
      cells.forEach(v => { const td = document.createElement('td'); td.textContent = v; tr.appendChild(td); });
      tbody.appendChild(tr);
    });
  } else if (tbody) {
    tbody.innerHTML = '';
    const tr = document.createElement('tr');
    const td = document.createElement('td'); td.colSpan = 5; td.textContent = '暂无订单记录';
    tr.appendChild(td); tbody.appendChild(tr);
  }

  // 顶部 4 个统计：只用真实接口给得出的数字，其余显示「—」，不留假的 3/2/18/7
  const statNums = $$('.stat-num');
  const realStats = [list.length, '—', '—', '—'];
  statNums.forEach((el, i) => { if (realStats[i] !== undefined) el.textContent = String(realStats[i]); });
  hideAll($$('.menu-badge'));

  bindUserMenu(app);
}

/* ==================== 其它 shell 页：接真实数据 ==================== */

/** 积分中心：/points/home 返回单个对象而非列表，按真实字段渲染，不套列表循环 */
function renderPointsCard(content, data) {
  const points = Number(data.points) || 0;
  const streak = Number(data.streak) || 0;
  const signed = !!data.today_signed;
  const tasks = Array.isArray(data.tasks) ? data.tasks : [];

  content.innerHTML = '';
  const head = document.createElement('div');
  head.className = 'shell-card';
  head.innerHTML = '<div class="shell-badge">知行专栏</div><div class="shell-title"></div><div class="shell-desc"></div>';
  setText(head.querySelector('.shell-title'), '我的积分 ' + points);
  setText(head.querySelector('.shell-desc'), '连续签到 ' + streak + ' 天 · ' + (signed ? '今日已签到' : '今日未签到'));
  content.appendChild(head);

  if (!tasks.length) return;
  tasks.forEach(task => {
    const el = document.createElement('div');
    el.className = 'shell-card';
    el.innerHTML = '<div class="shell-title"></div><div class="shell-desc"></div>';
    const title = (task.title || '任务') + ' +' + (Number(task.points) || 0) + ' 分';
    const state = task.claimed ? '已领取' : (task.done ? '可领取' : (Number(task.current) || 0) + '/' + (Number(task.target) || 1));
    setText(el.querySelector('.shell-title'), title);
    setText(el.querySelector('.shell-desc'), (task.desc || '') + ' · ' + state);
    content.appendChild(el);
  });
}

export async function initListPage(app, type) {
  const content = $('.content');
  if (!content) return;
  if (!app.user) {
    content.innerHTML = '<div class="shell-card"><div class="shell-badge">知行专栏</div><div class="shell-title">请先登录</div>'
      + '<div class="shell-desc">登录后即可查看该列表。</div><a class="shell-link" href="' + PAGE_PATH + '/login">去登录 ›</a></div>';
    return;
  }
  const urls = {
    favorites: '/favorites/list',
    followers: '/follow/followers',
    following: '/follow/following',
    pinned: '/posts/pinned',
    messages: '/notifications',
    points: '/points/home',
  };
  let list = [];
  try {
    const res = await app.request(urls[type]);
    // /points/home 返回的是单个积分对象（points/rate/streak/tasks...），不含列表字段。
    // 其余列表接口统一取 list/items/users/posts，避免 points 误判为空。
    if (type === 'points') {
      renderPointsCard(content, res || {});
      return;
    }
    list = (res && (res.list || res.items || res.users || res.posts)) || [];
  } catch (e) { app.showToast('数据加载失败，请稍后重试'); return; }
  content.innerHTML = '';
  if (!list.length) {
    content.innerHTML = '<div class="shell-card"><div class="shell-badge">知行专栏</div><div class="shell-title">暂无内容</div>'
      + '<div class="shell-desc">这里还没有数据，去首页看看吧。</div><a class="shell-link" href="' + PAGE_PATH + '/">返回首页 ›</a></div>';
    return;
  }
  list.slice(0, 30).forEach(item => {
    const el = document.createElement('div');
    el.className = 'shell-card';
    const title = item.title || plainText(item.content).slice(0, 60) || displayName(item.user || item);
    const desc = type === 'points' ? (`当前积分 ${item.points ?? item.value ?? 0}`) : (timeAgo(item.created_at) || (item.bio || ''));
    el.innerHTML = '<div class="shell-title"></div><div class="shell-desc"></div>';
    setText(el.querySelector('.shell-title'), title);
    setText(el.querySelector('.shell-desc'), desc);
    if (item.id && (item.title || item.content)) goTo(el, PAGE_PATH + '/p/' + item.id);
    else if (item.username) goTo(el, PAGE_PATH + '/u/' + encodeURIComponent(item.username));
    content.appendChild(el);
  });
}

/* ==================== 付费问答列表 /topic ==================== */
// 后端无「悬赏问答」实体，此处用站点真实帖子填充列表，不伪造悬赏金额
export async function initTopicPage(app) {
  const list = $('.qa-list');
  if (!list) return;
  let posts = [];
  try {
    const res = await app.request('/posts/timeline?page=1&limit=12');
    posts = (res && (res.list || res.posts)) || [];
  } catch (e) { posts = []; }
  if (!posts.length) {
    // 无可展示内容：清掉写死的「悬赏 ¥19.9」示例问答，保留中性空态
    const items = $$('.qa-item', list);
    const first = items[0];
    if (first) {
      setText(first.querySelector('.q-title'), '暂无问答内容');
      setText(first.querySelector('.q-tags'), '');
      first.querySelectorAll('.q-foot > span').forEach((s, i) => {
        s.textContent = i === 0 ? '动态' : (i === 3 ? '—' : '—');
      });
    }
    hideAll(items.slice(1));
    return;
  }
  const tabs = $$('.tabs .tab');
  // tab 做成真实筛选：全部 / 最新 / 热门（原设计稿的「待回答/已采纳/已关闭」无后端对应）
  const tabDefs = [
    { name: '全部内容', get: () => posts },
    { name: '最新发布', get: () => posts },
    { name: '最多讨论', get: () => [...posts].sort((a, b) => (b.comment_count || 0) - (a.comment_count || 0)) },
    { name: '最多浏览', get: () => [...posts].sort((a, b) => (b.view_count || 0) - (a.view_count || 0)) },
  ];
  tabs.forEach((tab, i) => {
    if (tabDefs[i]) setText(tab, tabDefs[i].name);
    if (tab.dataset.zfBound === '1') return;
    tab.dataset.zfBound = '1';
    tab.style.cursor = 'pointer';
    tab.addEventListener('click', () => {
      tabs.forEach(t => t.classList.remove('active'));
      tab.classList.add('active');
      fill(tabDefs[i] ? tabDefs[i].get() : posts);
    });
  });
  const tabsHost = $('.tabs');
  function fill(items) {
    list.innerHTML = '';
    items.forEach(p => {
      const el = document.createElement('div'); el.className = 'qa-item';
      // 顶部：作者头像 + 标题 + 摘要标签
      const top = document.createElement('div'); top.className = 'qa-top';
      const av = document.createElement('div'); av.className = 'q-avatar';
      av.textContent = firstChar(displayName(p.author || p.user) || '知');
      const main = document.createElement('div'); main.className = 'q-main';
      const title = document.createElement('div'); title.className = 'q-title'; title.textContent = p.title || '（无标题）';
      const tagWrap = document.createElement('div'); tagWrap.className = 'q-tags';
      const summary = plainText(p.summary || p.content).slice(0, 30);
      if (summary) { const tg = document.createElement('span'); tg.className = 'tag'; tg.textContent = summary; tagWrap.appendChild(tg); }
      main.append(title, tagWrap); top.append(av, main);
      // 底部：互动数据替代假的「悬赏金额」
      const foot = document.createElement('div'); foot.className = 'q-foot';
      const ans = document.createElement('span'); ans.textContent = (p.comment_count || 0) + ' 条讨论';
      const tm = document.createElement('span'); tm.textContent = timeAgo(p.created_at) || '最新';
      const reward = document.createElement('span'); reward.className = 'reward';
      reward.textContent = (p.view_count || 0) + ' 次浏览';
      foot.append(ans, tm, reward);
      el.append(top, foot);
      if (p.id) { el.style.cursor = 'pointer'; el.addEventListener('click', () => { location.href = PAGE_PATH + '/p/' + p.id; }); }
      list.appendChild(el);
    });
  }
  fill(posts);
}

/* ==================== 付费问答详情 /question ==================== */
// 问题主体接真实帖子；「采纳回答」无后端实体，保留展示但明确标注示例
export async function initQuestionPage(app) {
  const card = $('.question-card');
  if (!card) return;
  // 从列表点进来可带 id；否则取最新一条真实帖子
  let id = new URLSearchParams(location.search).get('id');
  let post = null;
  try {
    if (id) post = await app.request('/posts/detail?id=' + id).catch(() => null);
    if (!post) {
      const res = await app.request('/posts/timeline?page=1&limit=1').catch(() => null);
      post = (res && (res.list || res.posts || [])[0]) || null;
    }
  } catch (e) { post = null; }
  if (!post) {
    // 无真实问题数据：把写死的「陈默 · 已采纳回答 / 悬赏 ¥15」清成中性态
    setText($('.q-title', card), '暂无问答内容');
    setText($('.q-body', card), '当前没有可展示的问题，可到图文专栏浏览真实内容。');
    $$('.q-tags .tag', card).forEach(t => { t.textContent = ''; });
    const f = $('.q-footer', card);
    if (f) f.querySelectorAll(':scope > span, .q-author span:last-child').forEach(s => { s.textContent = '—'; });
    const pill = $('.reward-pill', f);
    if (pill) pill.textContent = '—';
  } else {
    setText($('.q-title', card), post.title);
    const bodyEl = $('.q-body', card);
    if (bodyEl && post.content) bodyEl.textContent = String(post.content).replace(/\s+/g, ' ').slice(0, 300);
    const foot = $('.q-footer', card);
    if (foot) {
      const author = $('.q-author span:last-child', foot);
      setText(author, displayName(post.author || post.user));
      const spans = foot.querySelectorAll(':scope > span');
      if (spans[0]) setText(spans[0], timeAgo(post.created_at) || '最新');
      if (spans[1]) setText(spans[1], (post.comment_count || 0) + ' 条讨论');
      const pill = $('.reward-pill', foot);
      if (pill) { pill.textContent = (post.view_count || 0) + ' 次浏览'; pill.classList.remove('reward-pill'); }
    }
    $$('.q-tags .tag', card).forEach(t => { t.textContent = ''; });
  }
  // 「采纳回答 / 付费追问 / 相关问题」无对应后端实体：清掉写死的人名、价格与问题
  const sec = $('.section-title');
  if (sec) sec.textContent = '回答（该问答业务暂未开放）';
  hideAll($$('.answer.accepted'));
  const consultBtn = $('.btn-consult');
  if (consultBtn) consultBtn.textContent = '预约咨询（暂未开放）';
  const followPrice = $('.follow-price');
  if (followPrice) followPrice.textContent = '付费追问暂未开放';
  const followBtn = $('.follow-box .btn-follow');
  if (followBtn && followBtn.dataset.zfBound !== '1') {
    followBtn.dataset.zfBound = '1';
    followBtn.addEventListener('click', () => app.showToast('付费追问业务暂未开放'));
  }
  const relTitle = $$('.side-title').find(el => el.textContent.includes('相关问题'));
  if (relTitle) {
    const sideCard = relTitle.closest('.side-card');
    if (sideCard) {
      const items = $$('.related-q', sideCard);
      if (items[0]) {
        setText(items[0].querySelector('.rq-title'), '暂无相关问题');
        setText(items[0].querySelector('.rq-meta'), '稍后再来看看');
      }
      hideAll(items.slice(1));
    }
  }
}

/* ==================== 作者主页 /author ==================== */

/**
 * 作者主页：接真实公开接口（/user/profile、/posts/timeline?username=、/user/comments）
 * 无 username 参数时用公开推荐用户兜底；任何数据缺失都给中性空态，绝不保留写死的「林晚秋 3260 学员」。
 */
export async function initAuthorPage(app) {
  const banner = $('.profile-banner');
  if (!banner) return;
  const qs = new URLSearchParams(location.search);
  let username = qs.get('username') || qs.get('u') || '';
  let profile = null;

  if (!username) {
    // 无明确作者：从公开推荐里取第一位真实创作者（跳过系统账号），避免展示设计稿示例
    const isSystem = (u) => /系统|通知|管理员|admin/i.test((u && (u.nickname || u.username)) || '');
    try {
      const r = await app.request('/follow/suggest?limit=10').catch(() => null);
      const arr = (r && (r.list || r.users)) || [];
      username = (arr.find(u => !isSystem(u)) || {}).username || '';
    } catch (e) { username = ''; }
    try {
      const r = await app.request('/site/ranking?type=user&period=all&limit=10').catch(() => null);
      const arr = Array.isArray(r) ? r : ((r && (r.list || r.users)) || []);
      if (!username) username = (arr.find(u => !isSystem(u)) || {}).username || '';
    } catch (e) {}
  }

  if (username) {
    try { profile = await app.request('/user/profile?username=' + encodeURIComponent(username)); } catch (e) { profile = null; }
  }
  const user = profile && profile.user;
  const stats = profile && profile.stats;

  if (!user) {
    // 无作者数据：整页写死的人名、数字、专栏、评价清成中性态
    setText($('.p-avatar'), '知');
    setText($('.p-name'), '暂无作者信息');
    setText($('.p-badge'), '');
    setText($('.p-desc'), '当前没有可展示的作者，请稍后再来。');
    $$('.p-stat-num').forEach(el => { el.textContent = '—'; });
    hideAll($$('.profile-banner .p-actions button'));
    const tabs = $$('.main .tabs .tab');
    if (tabs[0]) tabs[0].textContent = '专栏内容';
    if (tabs[1]) tabs[1].textContent = '回答';
    if (tabs[2]) hideAll([tabs[2]]);
    const firstCard = $('.grid .card');
    if (firstCard) {
      setText(firstCard.querySelector('.title'), '暂无内容');
      setText(firstCard.querySelector('.meta span'), '该作者还没有发布内容');
      setText(firstCard.querySelector('.footer span:last-child'), '—');
      const p = firstCard.querySelector('.price'); if (p) p.textContent = '—';
    }
    hideAll($$('.grid .card').slice(1));
    const sec = $('.section-title');
    if (sec) sec.textContent = '最新回答';
    const aFirst = $('.answer-list .a-item');
    if (aFirst) {
      setText(aFirst.querySelector('.a-q'), '暂无回答');
      setText(aFirst.querySelector('.a-text'), '该作者还没有公开回答');
      setText(aFirst.querySelector('.a-meta'), '—');
    }
    hideAll($$('.answer-list .a-item').slice(1));
    return;
  }

  const name = user.nickname || user.username || '作者';
  setText($('.p-avatar'), firstChar(name));
  setText($('.p-name'), name);
  setText($('.p-badge'), user.realname_verified ? '认证作者' : (user.vip_level > 0 ? ('VIP ' + user.vip_level) : '社区作者'));
  setText($('.p-desc'), user.bio || '这位作者还没有填写简介');
  if (stats) {
    const nums = $$('.p-stat-num');
    const labels = $$('.p-stat-label');
    const real = [
      [stats.posts || 0, '内容'],
      [(stats.comments_received ?? stats.comments) || 0, '获评'],
      [stats.followers || 0, '粉丝'],
      [(stats.likes_received ?? stats.likes) || 0, '获赞'],
    ];
    nums.forEach((el, i) => { if (real[i]) el.textContent = num(real[i][0]); });
    labels.forEach((el, i) => { if (real[i]) el.textContent = real[i][1]; });
  }

  // 作者内容：/posts/timeline?username=
  let posts = [];
  try {
    const r = await app.request('/posts/timeline?username=' + encodeURIComponent(user.username || '') + '&page=1&limit=3');
    posts = (r && (r.list || r.posts)) || [];
  } catch (e) { posts = []; }
  const tabs = $$('.main .tabs .tab');
  if (tabs[1]) tabs[1].textContent = '回答（' + (stats && stats.comments ? stats.comments : 0) + '）';
  const cards = $$('.grid .card');
  if (!posts.length) {
    const first = cards[0];
    if (first) {
      setText(first.querySelector('.title'), '暂无内容');
      setText(first.querySelector('.meta span'), '该作者还没有发布内容');
      setText(first.querySelector('.footer span:last-child'), '—');
      const p = first.querySelector('.price'); if (p) p.textContent = '—';
    }
    hideAll(cards.slice(1));
  } else {
    cards.forEach((card, i) => {
      const p = posts[i];
      if (!p) { hideEl(card); return; }
      card.style.display = '';
      setText(card.querySelector('.title'), p.title || '（无标题）');
      setText(card.querySelector('.meta span'), (p.category_name || '内容') + ' · ' + (timeAgo(p.created_at) || '最新'));
      setText(card.querySelector('.footer span:last-child'), num(p.view_count) + ' 浏览');
      const price = card.querySelector('.price'); if (price) price.textContent = priceLabel(p);
      goTo(card, PAGE_PATH + '/p/' + p.id);
    });
    hideAll(cards.slice(posts.length));
  }

  // 作者回答：/user/comments?username=（真实评论内容 + 所属帖子标题）
  let comments = [];
  try {
    const r = await app.request('/user/comments?username=' + encodeURIComponent(user.username || '') + '&page=1&limit=2');
    comments = (r && (r.list || r.comments)) || [];
    comments = comments.map(x => x && (x.comment ? { ...x.comment, post_title: x.post && x.post.title } : x));
  } catch (e) { comments = []; }
  const answers = $$('.answer-list .a-item');
  if (!comments.length) {
    const first = answers[0];
    if (first) {
      setText(first.querySelector('.a-q'), '暂无回答');
      setText(first.querySelector('.a-text'), '该作者还没有公开回答');
      setText(first.querySelector('.a-meta'), '—');
    }
    hideAll(answers.slice(1));
  } else {
    answers.forEach((el, i) => {
      const c = comments[i];
      if (!c) { hideEl(el); return; }
      el.style.display = '';
      setText(el.querySelector('.a-q'), c.post_title ? ('回复：' + c.post_title) : '回答');
      setText(el.querySelector('.a-text'), String(c.content || '').replace(/\s+/g, ' ').slice(0, 160));
      const meta = el.querySelector('.a-meta');
      if (meta) meta.textContent = timeAgo(c.created_at) || '最新';
      if (c.post_id) goTo(el, PAGE_PATH + '/p/' + c.post_id);
    });
    hideAll(answers.slice(comments.length));
  }
  const sec = $('.section-title');
  if (sec) sec.textContent = '最新回答';

  // 关注按钮：/follow/check + POST /follow（真实动作，非摆设）
  const followBtn = $('.profile-banner .btn-follow');
  if (followBtn && followBtn.dataset.zfBound !== '1') {
    followBtn.dataset.zfBound = '1';
    const targetId = user.id;
    const paint = (following) => { followBtn.textContent = following ? '✓ 已关注' : '＋ 关注'; };
    if (app.user && targetId) {
      try {
        const r = await app.request('/follow/check?user_id=' + targetId).catch(() => null);
        paint(!!(r && r.following));
      } catch (e) {}
    }
    followBtn.addEventListener('click', async () => {
      requireLogin(app, async () => {
        if (!targetId) { app.showToast('该作者暂不可关注'); return; }
        try {
          const r = await app.request('/follow', { method: 'POST', body: { user_id: targetId } });
          paint(!!(r && r.following));
          app.showToast(r && r.following ? '关注成功' : '已取消关注');
        } catch (e) { app.showToast(e.message || '操作失败'); }
      });
    });
  }
}
