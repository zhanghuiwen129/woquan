/**
 * 协议弹窗：登录页点《用户协议》《隐私政策》就地查看正文。
 * 弹窗内只有标题 + 正文 + 关闭，不带导航、协议切换标签或其他登录信息。
 * 正文来源与协议展示页一致：/app/agreements?type=（后台单页 → 旧配置 → 源码缺省）。
 */
import { renderContent } from './agreement.js?v=20261122.01';

const LABELS = { user: '用户协议', privacy: '隐私政策', realname: '实名认证协议' };
let currentType = null;
let lastTrigger = null;

function panel() {
  let overlay = document.getElementById('agreementModal');
  if (overlay) return overlay;
  overlay = document.createElement('div');
  overlay.id = 'agreementModal';
  overlay.className = 'agm-overlay';
  overlay.hidden = true;
  overlay.innerHTML =
    '<div class="agm-panel" role="dialog" aria-modal="true" aria-labelledby="agmTitle">' +
      '<div class="agm-head">' +
        '<h3 class="agm-title" id="agmTitle"></h3>' +
        '<button type="button" class="agm-close" aria-label="关闭协议">&times;</button>' +
      '</div>' +
      '<div class="agm-body"></div>' +
    '</div>';
  document.body.appendChild(overlay);
  overlay.addEventListener('click', (e) => { if (e.target === overlay) close(); });
  overlay.querySelector('.agm-close').addEventListener('click', close);
  document.addEventListener('keydown', (e) => {
    if (e.key === 'Escape' && !overlay.hidden) close();
  });
  return overlay;
}

function close() {
  const overlay = document.getElementById('agreementModal');
  if (!overlay || overlay.hidden) return;
  overlay.hidden = true;
  document.body.classList.remove('agm-locked');
  if (lastTrigger && typeof lastTrigger.focus === 'function') lastTrigger.focus();
  lastTrigger = null;
  currentType = null;
}

async function open(app, type, trigger) {
  const key = Object.prototype.hasOwnProperty.call(LABELS, type) ? type : 'user';
  const overlay = panel();
  const titleEl = overlay.querySelector('.agm-title');
  const bodyEl = overlay.querySelector('.agm-body');

  currentType = key;
  lastTrigger = trigger || null;
  titleEl.textContent = LABELS[key];
  bodyEl.textContent = '正在加载…';
  bodyEl.classList.add('agm-loading');
  overlay.hidden = false;
  document.body.classList.add('agm-locked');
  overlay.querySelector('.agm-close').focus();

  try {
    const d = await app.request('/app/agreements?type=' + encodeURIComponent(key));
    if (currentType !== key) return;
    titleEl.textContent = (d && d.title) || LABELS[key];
    bodyEl.replaceChildren(renderContent(d && d.content));
    bodyEl.classList.remove('agm-loading');
  } catch (e) {
    if (currentType !== key) return;
    bodyEl.textContent = '协议内容加载失败，请稍后重试。';
    bodyEl.classList.remove('agm-loading');
  }
}

/** 绑定所有 <a data-agreement-modal="user|privacy|realname">，一次调用即可 */
export function bindAgreementModals(app) {
  document.querySelectorAll('[data-agreement-modal]').forEach((link) => {
    link.addEventListener('click', (e) => {
      e.preventDefault();
      open(app, link.getAttribute('data-agreement-modal') || 'user', link);
    });
  });
}
