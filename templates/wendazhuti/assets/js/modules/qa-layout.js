/**
 * wendazhuti 问答主题 — 原型布局还原层
 *
 * 职责：把社交骨架渲染出的 .moment-item 卡片，原地改造成原型的高保真
 *       q-card 结构（左侧回答数统计列 + 标题/摘要/标签/作者统计行）。
 *
 * 硬约束：只重组 DOM、只读取卡片上已有的真实数据，绝不构造示例数据。
 *        所有字段来自 SSR / timeline.js 从真实接口渲染的结果。
 */
import { qaIcon } from './qa-icons.js?v=20261208.1';

const BASE = () => window.HUBLOG_PAGE_BASE || '';

function esc(s) {
  const d = document.createElement('div');
  d.textContent = s == null ? '' : String(s);
  return d.innerHTML;
}

/** 从卡片中读取真实字段（一律来自已渲染 DOM，不臆造） */
function readCard(card) {
  const q = card.querySelector('.tp-block.tp-question');
  const title = q?.querySelector('.tp-q')?.textContent?.trim() || '';
  const summary = card.querySelector('.moment-text')?.textContent?.trim() || '';
  const solved = !!q?.querySelector('.tp-state-done') ||
    (q?.querySelector('.tp-state')?.textContent || '').includes('已解决');
  const pendingText = q?.querySelector('.tp-pending')?.textContent || '';
  const answerMatch = pendingText.match(/(\d+)\s*个回答/);
  const hasAnswer = !!q?.querySelector('.tp-answer') || !!answerMatch || solved;
  const answers = answerMatch ? Number(answerMatch[1]) : (solved ? 1 : 0);
  const answerText = q?.querySelector('.tp-answer-body')?.textContent?.trim() || '';

  const authorEl = card.querySelector('.moment-author');
  let author = '';
  if (authorEl) {
    const clone = authorEl.cloneNode(true);
    clone.querySelectorAll('.moment-time-inline,.moment-views-inline,.admin-badge,.anonymous-badge,.pinned-badge,.moment-author-pm-btn').forEach(n => n.remove());
    author = clone.textContent.replace(/\s+/g, ' ').trim();
  }
  const time = card.querySelector('.moment-time-inline')?.textContent?.trim() || '';
  const catEl = card.querySelector('.moment-category');
  const category = catEl?.textContent?.trim() || '';
  const catHref = catEl?.getAttribute('href') || '';
  const tags = Array.from(card.querySelectorAll('.moment-category')).map(a => a.textContent.trim()).filter(Boolean);
  const views = (card.querySelector('.moment-views-inline')?.textContent || '').replace(/\D/g, '');
  const counts = {};
  card.querySelectorAll('.moment-action-btn').forEach(b => {
    const n = (b.querySelector('.ma-count')?.textContent || '').replace(/\D/g, '');
    if (b.classList.contains('moment-act-like')) counts.like = n;
    if (b.classList.contains('moment-act-comment')) counts.comment = n;
  });
  const href = card.querySelector('.tp-more')?.getAttribute('href') || `${BASE()}/p/${card.dataset.id}`;
  const avatarSrc = card.querySelector('.moment-avatar')?.getAttribute('src') || '';
  return { title, summary, solved, hasAnswer, answers, answerText, author, time, category, catHref, tags, views, counts, href, avatarSrc, id: card.dataset.id };
}

/** 把单张卡片改造成原型 q-card（保留真实 onclick 与 data-id） */
function restyleCard(card) {
  if (card.dataset.qaStyled === '1') return;
  const d = readCard(card);
  if (!d.title) return; // 非问题帖不改造

  const badge = d.solved
    ? '<span class="badge b-solved">'+qaIcon('i-check')+' 已解决</span>'
    : (d.hasAnswer ? '' : '<span class="badge b-gray">待回答</span>');

  const statClass = d.solved ? 'solved' : 'open';
  const statLabel = d.solved ? '已采纳' : '回答';
  const statNum = d.answers || (d.hasAnswer ? 1 : 0);

  const tagsHtml = d.tags.length
    ? `<div class="q-tags">${d.tags.map(t => `<a class="tag" href="${esc(d.catHref || '#')}">${esc(t)}</a>`).join('')}</div>`
    : '';

  const meta = [
    d.author ? `<span class="q-author">${esc(d.author)}</span>` : '',
    d.time ? `<span class="meta">${qaIcon('i-clock')} ${esc(d.time)}</span>` : '',
    `<span class="spacer">
       ${d.views ? `<span class="fbtn">${qaIcon('i-eye')} ${esc(d.views)}</span>` : ''}
       ${d.counts.like ? `<span class="fbtn">${qaIcon('i-thumb')} ${esc(d.counts.like)}</span>` : ''}
       ${d.counts.comment ? `<span class="fbtn">${qaIcon('i-comment')} ${esc(d.counts.comment)}</span>` : ''}
     </span>`
  ].join('');

  card.classList.add('qa-prototype-card');
  // 保留 qa.js 筛选所需的标记：tp-block.tp-question + tp-state-done
  // （筛选逻辑据此判断已解决/有回答，必须与原卡片等价）
  card.innerHTML = `
    <div class="tp-block tp-question" style="display:none;">
      ${d.solved ? '<span class="tp-state tp-state-done">已解决</span>' : '<span class="tp-state">待解答</span>'}
      ${d.hasAnswer ? '<div class="tp-answer"></div>' : ''}
    </div>
    <div class="q-stat ${statClass}"><div class="num">${statNum}</div><div class="lbl">${statLabel}</div></div>
    <div class="q-main">
      <div class="q-title"><a class="qt-text" href="${esc(d.href)}">${esc(d.title)}</a>${badge}</div>
      ${d.summary ? `<p class="q-excerpt">${esc(d.summary)}</p>` : ''}
      ${tagsHtml}
      <div class="q-foot">${meta}</div>
    </div>`;
  card.dataset.qaStyled = '1';
}

/** 全量改造当前列表中的卡片 */
export function applyPrototypeCards() {
  const list = document.getElementById('moments-list');
  if (!list) return;
  list.querySelectorAll('.moment-item').forEach(restyleCard);
}

/** 监听列表变化，JS 刷新/加载更多后自动改造新增卡片 */
export function initPrototypeCards() {
  applyPrototypeCards();
  const list = document.getElementById('moments-list');
  if (!list) return;
  new MutationObserver(() => applyPrototypeCards()).observe(list, { childList: true });
}

/* ==================== 详情页：把真实问题+回答转成原型卡片 ==================== */

/** 详情页：把真实问题+回答重排为原型 q-card / answer-card / 三栏侧栏 */
export function applyPrototypeDetail() {
    if (document.body.dataset.page !== 'post-detail') return;
    const list = document.getElementById('moments-list');
    if (!list || list.dataset.qaDetailStyled === '1') return;
    const card = list.querySelector('.moment-item');
    if (!card) return; // 等 JS 渲染完成

    const qBlock = card.querySelector('.tp-block.tp-question');
    if (!qBlock) return;

    // 读取真实字段（全部来自 SSR / timeline.js 已渲染 DOM）
    const title = qBlock.querySelector('.tp-q')?.textContent?.trim() || '';
    const solved = !!qBlock.querySelector('.tp-state-done') ||
        (qBlock.querySelector('.tp-state')?.textContent || '').includes('已解决');
    const authorEl = card.querySelector('.moment-author');
    let author = '';
    if (authorEl) {
        const clone = authorEl.cloneNode(true);
        // 去掉徽章/时间/浏览量等非昵称节点，避免「管理员管理员 11小时前」被当成昵称
        clone.querySelectorAll('.moment-time-inline,.moment-views-inline,.admin-badge,.anonymous-badge,.pinned-badge,.moment-author-pm-btn').forEach(n => n.remove());
        author = clone.textContent.replace(/\s+/g, ' ').trim();
    }
    const time = card.querySelector('.moment-time-inline')?.textContent?.trim() || '';
    const views = (card.querySelector('.moment-views-inline')?.textContent || '').replace(/\D/g, '');
    const bodyText = card.querySelector('.moment-text')?.textContent?.trim() || '';
    const avatarSrc = card.querySelector('.moment-avatar')?.getAttribute('src') || '';
    const catEl = card.querySelector('.moment-category');
    const category = catEl?.textContent?.trim() || '';
    const catHref = catEl?.getAttribute('href') || '';
    const answerNodes = Array.from(qBlock.querySelectorAll('.qa-answer-item'));
    const answerSummary = qBlock.querySelector('.tp-answer-body')?.textContent?.trim() || '';
    const hasForm = !!qBlock.querySelector('.tp-form');

    // 社交骨架已由 qa-proto.css 在首屏静态隐藏，无需 JS 再隐藏（避免异步改造期间的布局闪现）

    const wrap = document.createElement('div');
    wrap.className = 'qa-detail-wrap';

    const badge = solved ? '<span class="badge b-solved">'+qaIcon('i-check')+' 已解决</span>' : '<span class="badge b-gray">待解答</span>';
    const answerTotal = answerNodes.length || (answerSummary ? 1 : 0);

    const answerCards = answerNodes.map(a => {
        const acc = a.classList.contains('is-accepted');
        const who = a.querySelector('.qa-answer-who')?.textContent?.trim() || '用户';
        const content = a.querySelector('.qa-answer-body')?.textContent?.trim() || '';
        const when = a.querySelector('.qa-answer-time')?.textContent?.trim() || '';
        const acceptBtn = a.querySelector('.qa-accept-btn');
        return `<article class="answer-card${acc ? ' accepted' : ''}">
            ${acc ? '<div class="accepted-flag">'+qaIcon('i-check')+' 已采纳</div>' : ''}
            <div class="ans-head"><span class="avatar av-3 av-md">${esc(who.slice(0, 1))}</span>
              <div><div class="ah-name">${esc(who)}${acc ? '<span class="badge b-solved">已采纳</span>' : ''}</div>
              <div class="ah-meta">${esc(when)}</div></div></div>
            <div class="ans-body"><p>${esc(content)}</p></div>
            ${acceptBtn ? `<div class="ans-actions">${acceptBtn.outerHTML}</div>` : ''}
        </article>`;
    }).join('') || (answerSummary
        ? `<article class="answer-card"><div class="ans-head"><span class="avatar av-3 av-md">答</span><div><div class="ah-name">社区回答</div></div></div><div class="ans-body"><p>${esc(answerSummary)}</p></div></article>`
        : '');

    const postId = card.dataset.id;
    const likes = (card.querySelector('.moment-act-like .ma-count')?.textContent || '0').trim();
    const following = !!card.querySelector('.moment-author-pm-btn');

    wrap.innerHTML = `
        <div class="crumb"><a href="${BASE()}/">首页</a> / <span style="color:var(--t2)">问题详情</span></div>
        <main class="d-main qa-detail-main">
          <div class="qa-detail-col">
            <article class="q-head-card">
              <h1 class="q-h1">${esc(title)} <span class="q-h1-badge">${badge}</span></h1>
              <div class="q-meta-line">
                ${category ? `<a class="tag" href="${esc(catHref)}">${esc(category)}</a>` : ''}
                <span class="meta">${qaIcon('i-clock')} ${esc(time)}</span><span class="meta">${qaIcon('i-eye')} ${esc(views)}</span>
              </div>
              <div class="q-author-row">
                ${avatarSrc ? `<img class="avatar av-2 av-md" src="${esc(avatarSrc)}" alt="头像">` : `<span class="avatar av-2 av-md">${esc(author.slice(0, 1) || '用')}</span>`}
                <div><div class="qa-name">${esc(author)}</div><div class="qa-meta">发布于 ${esc(time)}</div></div>
              </div>
              ${bodyText ? `<div class="q-body"><p>${esc(bodyText)}</p></div>` : ''}
              <div class="q-actions">
                <button class="act-btn" onclick="app.toggleLike(${postId})">${qaIcon('i-thumb')} <span class="vote-num">${esc(likes)}</span></button>
                <button class="act-btn" onclick="app.toggleFavorite(${postId})">${qaIcon('i-star')} 收藏</button>
                <button class="act-btn" onclick="app.sharePost(${postId})">${qaIcon('i-share')} 分享</button>
                ${following ? '<button class="act-btn" type="button">＋ 关注问题</button>' : ''}
              </div>
            </article>
            <div class="answer-sort">
              <span class="as-t">${answerTotal} 个回答</span>
              <span class="as-hint">按采纳与时间排序</span>
            </div>
            ${answerCards}
            ${hasForm ? `<div class="editor-card"><div class="editor-head"><div style="flex:1">
              <textarea id="qa-input-${postId}" maxlength="500" placeholder="写下你的回答，纯文本 ≤ 500 字…"></textarea>
              <div class="editor-foot"><span class="ef-tip">核心回答为纯文本 ≤ 500 字 · 提交后进入站点审核流程</span>
              <button class="btn btn-primary" onclick="app.submitQuestionAnswer(${postId})">发布回答</button></div>
            </div></div></div>` : ''}
          </div>
          <aside class="side qa-detail-side">
            <div class="side-card status-card">
              <div class="side-title">问题状态</div>
              <div class="sc-row"><span>当前状态</span><b>${solved ? '已解决' : '待解答'}</b></div>
              <div class="sc-row"><span>回答数</span><b>${answerTotal}</b></div>
              <div class="sc-row"><span>浏览量</span><b>${esc(views)}</b></div>
            </div>
            <div class="side-card" id="qaRelatedCard">
              <div class="side-title">相关问题</div>
              <div class="rank-list"><div class="notice-item">加载中…</div></div>
            </div>
            <div class="side-card" id="qaActiveAnswerers">
              <div class="side-title">活跃回答者</div>
              <div class="rank-list"></div>
            </div>
          </aside>
        </main>`;

    list.style.display = 'none';
    const container = list.parentElement;
    container.insertBefore(wrap, list);
    list.dataset.qaDetailStyled = '1';
    loadDetailSide(postId, catHref, answerNodes);
}

/** 详情页侧栏：相关问题走真实 /posts/timeline；活跃回答者来自本页真实回答 */
async function loadDetailSide(postId, catHref, answerNodes) {
    const app = window.app;
    const base = BASE();

    // 活跃回答者：仅统计本页真实出现的回答者，不去编造
    const activeBox = document.querySelector('#qaActiveAnswerers .rank-list');
    if (activeBox) {
        const names = answerNodes.map(a => a.querySelector('.qa-answer-who')?.textContent?.trim()).filter(Boolean);
        const unique = Array.from(new Set(names));
        activeBox.innerHTML = unique.length
            ? unique.slice(0, 5).map((n, i) => `<div class="rank-item">
                <span class="rank-no">${i + 1}</span><span class="rk-t">${esc(n)}</span>
                <span class="qa-answer-count">回答 ${names.filter(x => x === n).length}</span></div>`).join('')
            : '<div class="notice-item">暂无回答者</div>';
    }

    // 相关问题：真实 /posts/timeline，按当前分类过滤，排除自己
    const relBox = document.querySelector('#qaRelatedCard .rank-list');
    if (!relBox || !app || typeof app.request !== 'function') {
        if (relBox) relBox.innerHTML = '<div class="notice-item">暂无相关问题</div>';
        return;
    }
    const renderRelated = (posts) => {
        const related = posts.filter(p => String(p.id) !== String(postId)).slice(0, 5);
        relBox.innerHTML = related.length
            ? related.map(p => {
                const q = p.question || {};
                const label = (typeof q.question === 'string' && q.question.trim()) ? q.question : (p.title || '未命名问题');
                const id = Number(p.id);
                const cnt = Number(q.answer_count ?? p.comment_count ?? 0);
                return `<div class="rank-item" onclick="location.assign('${base}/p/${id}')">
                    <span class="rk-t">${esc(label)}</span><span class="qa-answer-count">${cnt} 回答</span></div>`;
            }).join('')
            : '<div class="notice-item">暂无相关问题</div>';
    };
    try {
        const catId = (catHref.match(/\/c\/(\d+)/) || [])[1] || '';
        const url = `/posts/timeline?page=1&limit=8${catId ? `&category_id=${catId}` : ''}`;
        const data = await app.request(url);
        let posts = Array.isArray(data?.list) ? data.list : (Array.isArray(data?.posts) ? data.posts : []);
        // 同分类只有当前问题时，回退到全站最新问题，避免侧栏长期空白
        if (!posts.some(p => String(p.id) !== String(postId)) && catId) {
            try {
                const all = await app.request('/posts/timeline?page=1&limit=8');
                const allPosts = Array.isArray(all?.list) ? all.list : [];
                if (allPosts.length) posts = allPosts;
            } catch (e) {}
        }
        renderRelated(posts);
    } catch (e) {
        relBox.innerHTML = '<div class="notice-item">相关问题加载失败</div>';
    }
}

export function initPrototypeDetail() {
    if (document.body.dataset.page !== 'post-detail') return;
    applyPrototypeDetail();
    new MutationObserver(() => applyPrototypeDetail()).observe(document.getElementById('moments-list') || document.body, { childList: true, subtree: false });
}
