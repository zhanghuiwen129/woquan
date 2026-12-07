/**
 * 首页卡片数据注入（zhishifufei）
 *
 * 原则：
 *  - 只替换设计稿里已存在的文本节点，不改 DOM 结构、不改 class、不改样式；
 *  - 每个区块独立请求、独立容错，任一接口失败只保留该区块的示例数据；
 *  - 接口没有的字段（价格、星级、悬赏）如实显示或改为中性文案，绝不臆造数据；
 *  - 卡片补上跳转：帖子 → /p/{id}，用户 → /u/{username}。
 */
import { PAGE_PATH } from './config.js?v=20261122.01';
import { scrubFakeText, priceLabel } from './site.js?v=20261128.06';

const hideEl = (el) => { if (!el) return; scrubFakeText(el); el.style.display = 'none'; };

const setText = (el, text) => {
  if (el && text !== undefined && text !== null && String(text) !== '') el.textContent = String(text);
};
/** 正文（Markdown/HTML 混排）压成一行纯文本摘要：整段移除图片、链接只留文字、去标记与换行。
 *  帖子 content 常以 ![标题](/uploads/...jpg) 开头，不清洗会把 URL 原文显示出来并撑破卡片。 */
const plainText = (s) => String(s == null ? '' : s)
  .replace(/!\[[^\]]*\]\([^)]*\)/g, '')      // Markdown 图片整段移除
  .replace(/\[([^\]]+)\]\([^)]*\)/g, '$1')   // Markdown 链接保留文字
  .replace(/<[^>]+>/g, '')                    // HTML 标签
  .replace(/^\s{0,3}#{1,6}\s+/gm, '')         // 标题井号
  .replace(/[*_`~>]/g, '')                    // 强调/引用标记
  .replace(/\s+/g, ' ')                       // 换行与多空格压成单个
  .trim();
const num = (v) => {
  const n = Number(v || 0);
  return n >= 10000 ? (n / 10000).toFixed(1) + ' 万' : String(n);
};
const firstChar = (name) => (name || '?').trim().charAt(0) || '?';
const displayName = (u) => (u && (u.nickname || u.username)) || '匿名';

function goTo(el, url) {
  if (!el || !url) return;
  el.style.cursor = 'pointer';
  el.addEventListener('click', (e) => {
    // 卡片内部若有链接/按钮，交给它们自己处理
    if (e.target.closest('a, button')) return;
    location.href = url;
  });
}

/** 榜单：/posts/popular */
function fillRank(app, list) {
  const cards = Array.from(document.querySelectorAll('.rank-card'));
  if (!cards.length) return 0;
  if (!Array.isArray(list) || !list.length) {
    // 接口无数据：清掉写死的「产品经理入门实战 ¥29」示例
    const first = cards[0];
    if (first) {
      setText(first.querySelector('.rank-title'), '暂无榜单内容');
      setText(first.querySelector('.rank-meta'), '稍后再来看看');
      setText(first.querySelector('.rank-price'), '—');
    }
    cards.slice(1).forEach(hideEl);
    return 0;
  }
  let n = 0;
  cards.forEach((card, i) => {
    const p = list[i];
    if (!p) { hideEl(card); return; }
    card.style.display = '';
    setText(card.querySelector('.rank-title'), p.title);
    setText(card.querySelector('.rank-meta'), `${displayName(p.user)} · ${num(p.like_count)} 赞 · ${p.time_ago || ''}`.replace(/ · $/, ''));
    setText(card.querySelector('.rank-price'), priceLabel(p)); // 付费帖显示服务端价格，其余免费
    goTo(card, PAGE_PATH + '/p/' + p.id);
    n++;
  });
  return n;
}

/** 精选专栏：/posts/timeline */
function fillColumns(app, list) {
  const cards = Array.from(document.querySelectorAll('.column-card'));
  if (!cards.length) return 0;
  if (!Array.isArray(list) || !list.length) {
    const first = cards[0];
    if (first) {
      setText(first.querySelector('.cover-title'), '暂无内容');
      setText(first.querySelector('.column-title'), '暂无内容');
      setText(first.querySelector('.column-meta'), '暂无可展示的精选内容');
      setText(first.querySelector('.price'), '—');
      setText(first.querySelector('.buy-link'), '去逛逛 ›');
      goTo(first, PAGE_PATH + '/category');
    }
    cards.slice(1).forEach(hideEl);
    return 0;
  }
  let n = 0;
  cards.forEach((card, i) => {
    const p = list[i];
    if (!p) { hideEl(card); return; }
    card.style.display = '';
    const name = displayName(p.user);
    setText(card.querySelector('.cover-title'), p.title);
    setText(card.querySelector('.column-title'), p.title);
    const avatar = card.querySelector('.avatar-sm');
    setText(avatar, firstChar(name));
    const meta = card.querySelector('.column-meta');
    if (meta) setText(meta.querySelectorAll('span')[1], `${name} · ${p.time_ago || '最新'}`);
    setText(card.querySelector('.column-score'), `★ ${num(p.like_count)} 赞 · ${num(p.comment_count)} 评论`);
    setText(card.querySelector('.price'), priceLabel(p));
    const oldPrice = card.querySelector('.price-old');
    if (oldPrice) hideEl(oldPrice); // 设计稿原价 ¥59/¥49/¥69 无对应真实字段
    setText(card.querySelector('.buy-link'), p.paywall && p.paywall.locked ? '解锁' : '阅读');
    goTo(card, PAGE_PATH + '/p/' + p.id);
    n++;
  });
  return n;
}

/** 热门问答：/posts/popular 里的 question 类型帖（无则清空为中性空态，不留假悬赏） */
function fillQuestions(app, list) {
  const items = Array.from(document.querySelectorAll('.qa-item'));
  if (!items.length || !Array.isArray(list)) return 0;
  const questions = list.filter(p => p && p.post_type === 'question');
  if (!questions.length) {
    // 无悬赏问答业务数据：第一条改为中性空态，其余隐藏，绝不保留假的「悬赏 ¥50」
    const first = items[0];
    if (first) {
      setText(first.querySelector('.qa-title'), '暂无问答内容，去图文专栏看看真实讨论');
      const tags = first.querySelector('.qa-tags');
      if (tags) tags.innerHTML = '';
      setText(first.querySelector('.qa-answers'), '—');
      setText(first.querySelector('.qa-reward'), '浏览专栏 ›');
      goTo(first, PAGE_PATH + '/category');
    }
    items.slice(1).forEach(hideEl);
    return 0;
  }
  let n = 0;
  items.forEach((item, i) => {
    const p = questions[i];
    if (!p) { hideEl(item); return; }
    item.style.display = '';
    setText(item.querySelector('.qa-title'), p.title || (p.question && p.question.title));
    const tags = item.querySelector('.qa-tags');
    if (tags) tags.innerHTML = '';
    setText(item.querySelector('.qa-answers'), `${num(p.comment_count)} 回答`);
    setText(item.querySelector('.qa-reward'), '查看详情 ›');
    goTo(item, PAGE_PATH + '/p/' + p.id);
    n++;
  });
  return n;
}

/** 名师专区：/site/ranking?type=user */
function fillExperts(app, list) {
  const cards = Array.from(document.querySelectorAll('.expert-card'));
  if (!cards.length) return 0;
  if (!Array.isArray(list) || !list.length) {
    const first = cards[0];
    if (first) {
      setText(first.querySelector('.expert-name'), '暂无作者');
      setText(first.querySelector('.expert-role'), '稍后再来看看');
      setText(first.querySelector('.expert-score'), '—');
      setText(first.querySelector('.expert-count'), '—');
    }
    cards.slice(1).forEach(hideEl);
    return 0;
  }
  let n = 0;
  cards.forEach((card, i) => {
    const u = list[i];
    if (!u) { hideEl(card); return; }
    card.style.display = '';
    const name = displayName(u);
    setText(card.querySelector('.avatar-xl'), firstChar(name));
    setText(card.querySelector('.expert-name'), name);
    setText(card.querySelector('.expert-role'), u.bio || '社区作者');
    setText(card.querySelector('.expert-score'), `★ ${num(u.score || 0)} 积分`);
    setText(card.querySelector('.expert-count'), `${num(u.post_count)} 篇内容 · ${num(u.follower_count)} 人关注`);
    goTo(card, PAGE_PATH + '/u/' + encodeURIComponent(u.username));
    n++;
  });
  return n;
}

/** 推荐作者：/follow/suggest */
function fillAuthors(app, list) {
  const rows = Array.from(document.querySelectorAll('.author-row'));
  if (!rows.length) return 0;
  if (!Array.isArray(list) || !list.length) {
    const first = rows[0];
    if (first) {
      setText(first.querySelector('.author-name'), '暂无推荐作者');
      setText(first.querySelector('.author-score'), '—');
      const f = first.querySelector('.follow-btn');
      if (f) hideEl(f);
    }
    rows.slice(1).forEach(hideEl);
    return 0;
  }
  let n = 0;
  rows.forEach((row, i) => {
    const u = list[i];
    if (!u) { hideEl(row); return; }
    row.style.display = '';
    const name = displayName(u);
    setText(row.querySelector('.avatar-lg'), firstChar(name));
    setText(row.querySelector('.author-name'), name);
    setText(row.querySelector('.author-score'), `${num(u.follower_count)} 粉丝`);
    const desc = row.querySelector('.author-desc');
    if (desc) setText(desc, u.bio || '社区作者');
    const follow = row.querySelector('.follow-btn');
    if (follow) {
      follow.style.cursor = 'pointer';
      follow.addEventListener('click', (e) => {
        e.stopPropagation();
        location.href = PAGE_PATH + '/u/' + encodeURIComponent(u.username || '');
      });
    }
    goTo(row, PAGE_PATH + '/u/' + encodeURIComponent(u.username));
    n++;
  });
  return n;
}

/** 首屏统计 / 信任背书：/site/stats（真实数字，标签同步改成对应含义） */
function fillSiteStats(app, stats) {
  if (!stats) return 0;
  const hero = Array.from(document.querySelectorAll('.hero-stat'));
  const heroMap = [
    [stats.total_posts, '内容总数'],
    [stats.total_users, '注册用户'],
    [stats.total_likes, '互动总数'],
  ];
  hero.forEach((el, i) => {
    if (!heroMap[i]) return;
    setText(el.querySelector('b'), num(heroMap[i][0]));
    setText(el.querySelector('span'), heroMap[i][1]);
  });
  const trust = Array.from(document.querySelectorAll('.trust-item'));
  const trustMap = [
    [stats.total_users, '注册用户'],
    [stats.total_posts, '已发布内容'],
  ];
  trust.forEach((el, i) => {
    if (!trustMap[i]) return;
    setText(el.querySelector('.trust-num'), num(trustMap[i][0]));
    setText(el.querySelector('.trust-desc'), trustMap[i][1]);
  });
  // 设计稿的「7 天无理由退款」站点无对应保障接口：改为无数字的中性说明
  if (trust[2]) {
    setText(trust[2].querySelector('.trust-num'), '长期有效');
    setText(trust[2].querySelector('.trust-desc'), '已购内容永久回看');
  }
  return hero.length + trust.length;
}

/** 首屏悬浮畅销卡：用真实热门帖填充，无数据则清空为中性态（不臆造作者/星级/订阅数） */
function fillHeroCard(app, list) {
  const card = document.querySelector('.hero-card');
  if (!card || !Array.isArray(list) || !list.length) return 0;
  const p = list[0];
  setName(card.querySelector('.hc-cover-title'), p.title);
  setText(card.querySelector('.hc-desc'), plainText(p.summary || p.content).slice(0, 60) || '暂无简介');
  const name = displayName(p.user || p.author);
  setText(card.querySelector('.hc-avatar'), firstChar(name));
  setText(card.querySelector('.hc-author-name'), name);
  setText(card.querySelector('.hc-author-role'), '社区作者');
  setText(card.querySelector('.hc-badge'), '热门内容');
  const meta = card.querySelector('.hc-meta');
  if (meta) {
    meta.innerHTML = '';
    const star = document.createElement('span'); star.className = 'star'; star.textContent = '★';
    meta.append(star, document.createTextNode(' ' + num(p.like_count) + ' 赞 · ' + num(p.comment_count) + ' 评论'));
  }
  setText(card.querySelector('.hc-count'), p.time_ago ? ('发布于 ' + p.time_ago) : '最新发布');
  // 「订阅专栏」= 关注该帖作者，走真实 /follow 接口（不是跳详情页）
  const btn = card.querySelector('.hc-btn');
  const authorId = p.user && p.user.id;
  if (btn && authorId) {
    const following = !!(p.user && p.user.is_following);
    btn.textContent = following ? '已订阅' : '订阅专栏';
    btn.dataset.zfBound = '1';
    btn.style.cursor = 'pointer';
    let on = following;
    btn.addEventListener('click', async (e) => {
      e.stopPropagation(); // 不让外层 goTo(card) 把点击带去详情页
      if (typeof app.checkAuth === 'function' && !app.checkAuth()) return;
      btn.disabled = true;
      try {
        const res = await app.request('/follow', { method: 'POST', body: { user_id: authorId } });
        on = !!(res && typeof res.following === 'boolean' ? res.following : !on);
        btn.textContent = on ? '已订阅' : '订阅专栏';
        app.showToast(on ? '已订阅该作者' : '已取消订阅');
      } catch (err) {
        app.showToast((err && err.message) || '操作失败，请重试');
      } finally {
        btn.disabled = false;
      }
    });
  }
  setText(card.querySelector('.hc-cover-sub'), '沉淀思考，与世界分享');
  goTo(card, PAGE_PATH + '/p/' + p.id);
  return 1;
}

function setName(el, text) { setText(el, text); }

/** 限时营销条：文案由后台「外观设置」提供，首屏服务端已直出正确值。
 *  水合时只在节点为空时兜底，绝不把管理员自定义文案覆盖回默认值。 */
function neutralizePromo() {
  const o = window.__THEME_OPTIONS__ || {};
  const pick = (key, fallback) => (typeof o[key] === 'string' && o[key].trim() ? o[key] : fallback);
  const fill = (sel, text) => {
    const el = document.querySelector(sel);
    if (el && !el.textContent.trim()) el.textContent = text;
  };
  fill('.promo-timer', pick('promo_timer', '会员权益 详情见会员页'));
  fill('.promo-title', pick('promo_title', '开通会员，解锁全站专栏'));
  fill('.promo-desc', pick('promo_desc', '会员有效期内畅读专栏与专属内容'));
  fill('.promo-tag', pick('promo_tag', '会员专享'));
}

/**
 * 拉取并注入首页卡片数据。
 * 返回值仅用于诊断，页面视觉不依赖它。
 */
export async function hydrateHomeData(app) {
  // 营销条数字是纯静态假的，先直接改成中性文案（不依赖接口）
  neutralizePromo();
  const jobs = [
    ['stats', '/site/stats', (a, data) => fillSiteStats(a, data)],
    ['hero', '/posts/popular?type=comments&limit=1', (a, data) => fillHeroCard(a, Array.isArray(data) ? data : (data && data.list) || [])],
    ['rank', '/posts/popular?type=comments&limit=3', (a, data) => fillRank(a, Array.isArray(data) ? data : (data && data.list) || [])],
    ['columns', '/posts/timeline?limit=3', (a, data) => fillColumns(a, (data && (data.list || data.posts)) || [])],
    ['questions', '/posts/popular?type=comments&limit=20', (a, data) => fillQuestions(a, Array.isArray(data) ? data : (data && data.list) || [])],
    ['experts', '/site/ranking?type=user&period=all&limit=4', (a, data) => fillExperts(a, Array.isArray(data) ? data : ((data && (data.list || data.users)) || []))],
    ['authors', '/follow/suggest?limit=3', (a, data) => fillAuthors(a, (data && (data.list || data.users)) || [])],
  ];
  const result = {};
  await Promise.all(jobs.map(async ([key, url, fill]) => {
    try {
      const data = await app.request(url);
      result[key] = fill(app, data);
    } catch (e) {
      result[key] = 'skip:' + (e.code || e.message || 'error');
      // 接口失败也要把对应的假数据块清掉，避免骗人的示例人名/数字/价格
      if (key === 'questions') fillQuestions(app, []);
      else if (key === 'rank') fillRank(app, []);
      else if (key === 'columns') fillColumns(app, []);
      else if (key === 'experts') fillExperts(app, []);
      else if (key === 'authors') fillAuthors(app, []);
      else if (key === 'hero') {
        const card = document.querySelector('.hero-card');
        if (card) {
          setText(card.querySelector('.hc-author-name'), '暂无内容');
          setText(card.querySelector('.hc-meta'), '—');
          const hcBtn = card.querySelector('.hc-btn');
          if (hcBtn) { hcBtn.textContent = '去逛逛'; hcBtn.style.cursor = 'pointer'; hcBtn.addEventListener('click', () => { location.href = PAGE_PATH + '/category'; }); }
        }
      }
    }
  }));
  return result;
}
