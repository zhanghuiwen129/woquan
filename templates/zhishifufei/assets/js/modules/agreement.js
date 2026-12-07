/**
 * 协议展示页：读取 /app/agreements?type= 的正文并渲染
 * 游客可用；正文由后端三级回退（后台单页 → 旧配置 → 源码缺省）
 */
import { PAGE_PATH } from './config.js?v=20261122.01';

const TYPES = [
  { key: 'user', label: '用户协议' },
  { key: 'privacy', label: '隐私政策' },
  { key: 'realname', label: '实名认证协议' },
];

function currentType() {
  const m = location.search.match(/[?&]type=([^&]+)/);
  const v = m ? decodeURIComponent(m[1]) : 'user';
  return TYPES.some(t => t.key === v) ? v : 'user';
}

/** 把纯文本正文渲染为段落；首行标题与"生效日期/最近更新"单独强调 */
export function renderContent(text) {
  const lines = String(text || '').split(/\r?\n/);
  const frag = document.createDocumentFragment();
  let paras = [];
  const flush = () => {
    if (!paras.length) return;
    const block = paras.join('\n').trim();
    paras = [];
    if (!block) return;
    const p = document.createElement('p');
    p.textContent = block;
    frag.appendChild(p);
  };
  lines.forEach((line, i) => {
    const t = line.trim();
    if (i < 4 && (i === 0 || /^生效日期|^最近更新/.test(t))) {
      flush();
      const p = document.createElement('p');
      p.className = i === 0 ? 'ag-lead' : 'ag-meta-line';
      p.textContent = t;
      frag.appendChild(p);
      return;
    }
    if (t === '') { flush(); return; }
    // 中文编号章节（一、二、…）单独成段并加样式
    if (/^[一二三四五六七八九十]+、/.test(t)) {
      flush();
      const h = document.createElement('p');
      h.className = 'ag-section';
      h.textContent = t;
      frag.appendChild(h);
      return;
    }
    paras.push(line);
  });
  flush();
  return frag;
}

export async function renderAgreement(app) {
  const root = document.getElementById('agreementRoot');
  if (!root) return;
  const tabs = document.getElementById('agreementTabs');
  const titleEl = document.getElementById('agreementTitle');
  const metaEl = document.getElementById('agreementMeta');
  const bodyEl = document.getElementById('agreementBody');
  if (!tabs || !titleEl || !bodyEl) return;

  const type = currentType();
  tabs.innerHTML = TYPES.map(t =>
    '<a class="ag-tab' + (t.key === type ? ' active' : '') + '" href="' +
    PAGE_PATH + '/agreement?type=' + t.key + '">' + t.label + '</a>'
  ).join('');

  try {
    const d = await app.request('/app/agreements?type=' + encodeURIComponent(type));
    titleEl.textContent = (d && d.title) || (TYPES.find(t => t.key === type) || {}).label || '协议';
    bodyEl.replaceChildren(renderContent(d && d.content));
    if (metaEl) {
      const at = d && d.updated_at;
      metaEl.textContent = at ? ('更新日期：' + String(at).slice(0, 10)) : '';
    }
    document.title = titleEl.textContent + ' - ' + (document.querySelector('#brandName')?.textContent || '');
  } catch (e) {
    bodyEl.textContent = '协议内容加载失败，请稍后重试。';
    if (metaEl) metaEl.textContent = '';
  }
}
