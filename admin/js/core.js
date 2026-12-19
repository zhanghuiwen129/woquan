// ============================================================
// core.js — 基础设施：API 基址、鉴权、HTTP 请求、提示、转义、通用分页、事件委托分发器
// 由 V166 后台拆分脚本从 admin/index.html 切出；B1 起追加事件委托分发器（与源文件不再逐字节一致）
// ============================================================

export const API_BASE = (() => {
    // 以路径中最后一个 admin 段为锚点，而不是要求它必须是最后一段。
    // 覆盖 /admin/、/admin/index.html、/sub/admin/index.html、/sub/admin/?tab=1 等场景；
    // 此前只认末段为 admin，/admin/index.html 会回退到站点根 /api/index.php，子目录部署全站 404。
    const segments = window.location.pathname.split('/').filter(Boolean);
    const adminIndex = segments.lastIndexOf('admin');
    const prefix = adminIndex > 0 ? '/' + segments.slice(0, adminIndex).join('/') : '';
    return window.location.origin + prefix + '/api/index.php';
})();
export const BASE_URL = API_BASE.replace(/\/api\/index\.php$/, '');

// ===== 敏感配置输入：保留掩码 + 显式清空 =====
// 与后端 AdminSettingsController 的三态约定保持一致：
//   掩码串 = 不修改；清空串 = 主动清空；空串 = 不修改（防误清）。
export const SENSITIVE_MASK_PREFIX = '******HUBLOG_SENSITIVE_MASKED:';
export const SENSITIVE_CLEAR_PREFIX = '******HUBLOG_SENSITIVE_CLEAR:';

export function sensitiveMask(key) { return SENSITIVE_MASK_PREFIX + key; }
export function sensitiveClear(key) { return SENSITIVE_CLEAR_PREFIX + key; }

function isSensitiveMask(value, key) {
    const v = String(value || '');
    return v.startsWith(SENSITIVE_MASK_PREFIX) && (!key || v === sensitiveMask(key));
}

function findClearButton(el, key) {
    return el?.parentElement?.querySelector('[data-clear-sensitive="' + key + '"]') || null;
}

/**
 * 给敏感配置输入框绑定「清空」按钮。
 * 仅在后端返回掩码占位串时显示按钮；用户手动改动后按钮复位为普通清空语义。
 */
export function bindSensitiveField(el, key) {
    if (!el || !key || el.dataset.sensitiveBound === '1') return;
    el.dataset.sensitiveBound = '1';
    el.dataset.sensitiveKey = key;
    el.dataset.originalValue = String(el.value || '');
    if (isSensitiveMask(el.value, key)) {
        el.dataset.masked = '1';
        const btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'btn';
        btn.dataset.clearSensitive = key;
        btn.textContent = '清空';
        btn.style.cssText = 'margin-left:6px;padding:4px 10px;font-size:12px;min-height:auto;';
        btn.addEventListener('click', (e) => {
            e.preventDefault();
            e.stopPropagation();
            el.value = sensitiveClear(key);
            el.dataset.masked = '';
            el.dataset.cleared = '1';
            btn.textContent = '待清空';
            showToast('已标记清空，点击保存后生效；重新输入密钥可撤销', 4000);
        });
        el.insertAdjacentElement('afterend', btn);
    }
    el.addEventListener('input', () => {
        const current = String(el.value || '');
        if (current.startsWith(SENSITIVE_CLEAR_PREFIX)) return;
        if (isSensitiveMask(current, key)) {
            el.dataset.masked = '1';
            el.dataset.cleared = '';
        } else {
            el.dataset.masked = '';
            el.dataset.cleared = '';
        }
        const btn = findClearButton(el, key);
        if (btn) btn.textContent = '清空';
    });
}

/** 返回本字段应提交的值；undefined 表示该键不提交（保留原值）。 */
export function sensitiveSubmitValue(el, key) {
    const v = String(el?.value ?? '').trim();
    if (v.startsWith(SENSITIVE_MASK_PREFIX) || v === '') return undefined;
    if (v.startsWith(SENSITIVE_CLEAR_PREFIX)) return sensitiveClear(key);
    return v;
}
export let token = localStorage.getItem('hublog_token');
// P0-3：cookie 鉴权模式（token 为空时依赖 httpOnly Cookie）下，写请求需带 CSRF 头。
// csrfToken 由 fetchCsrf() 从 GET /csrf 取得（绑定当前用户身份，含 Cookie 回退识别）。
export let csrfToken = '';

export async function fetchCsrf() {
    try {
        const data = await request('/csrf', { _skipCsrf: true });
        csrfToken = data.token || '';
    } catch (e) { /* 公开接口失败不阻塞 */ }
}

export let currentPage = { users:1, posts:1, comments:1, attachments:1 };

export async function request(url, opts={}) {
    const headers = {};
    // P0-3：token 仅内存态；为空时不带 Authorization 头（发 "Bearer null" 会阻断
    // 后端的 httpOnly Cookie 回退识别）
    // V179：Bearer + PHPSESSID Cookie 并存时，CsrfMiddleware 不视为「纯 Bearer」，
    // 写请求同样要求 CSRF 校验 → Bearer 模式下也带 X-CSRF-Token（fetchCsrf 已在入口预取）。
    if (token) {
        headers['Authorization'] = 'Bearer ' + token;
        if (!opts._skipCsrf && csrfToken && opts.method && opts.method.toUpperCase() !== 'GET') {
            headers['X-CSRF-Token'] = csrfToken;
        }
    } else if (!opts._skipCsrf && opts.method && opts.method.toUpperCase() !== 'GET') {
        // Cookie 鉴权模式下 CsrfMiddleware 对写请求启用 CSRF 校验
        headers['X-CSRF-Token'] = csrfToken;
    }
    let body = undefined;
    if (opts.isFormData) {
        body = opts.body; // FormData 直接传递，不设置 Content-Type（浏览器自动处理 multipart boundary）
    } else if (opts.body) {
        headers['Content-Type'] = 'application/json';
        body = JSON.stringify(opts.body);
    }
    // P1-1：默认 30s 超时，防止慢请求（压缩/导出/批量操作）把页面永久挂起。
    // 慢接口（导出、批量处理）可传 opts.timeout（毫秒）单独放宽；传 0 表示不限时。
    const timeout = opts.timeout !== undefined ? opts.timeout : 30000;
    const controller = new AbortController();
    const timer = timeout > 0 ? setTimeout(() => controller.abort(), timeout) : null;
    let res;
    try {
        res = await fetch(API_BASE+url, { headers, ...opts, body, signal: controller.signal });
    } catch(e) {
        if (e.name === 'AbortError') {
            throw new Error('请求超时（' + Math.round((timeout||0)/1000) + ' 秒未响应），请稍后重试');
        }
        throw e;
    } finally {
        if (timer) clearTimeout(timer);
    }
    const text = await res.text();
    if (!text || !text.trim()) {
        throw new Error('服务器未返回数据（可能执行超时）');
    }
    let data;
    try { data = JSON.parse(text); } catch(e) {
        throw new Error('服务器返回了非 JSON 数据');
    }
    // CSRF 失效自动重取并重试一次（对齐前台 api.js 的既有模式）。
    // 注意：本分支必须先于下方「非 200 抛错」——原实现 throw 在前，重试逻辑永远不可达（死代码），
    // Cookie 鉴权模式下 CSRF 过期后所有写请求直接失败且不自愈。
    if (data.code === 403 && /csrf/i.test(String(data.message || '')) && !opts._csrfRetried) {
        await fetchCsrf();
        return request(url, { ...opts, _csrfRetried: true });
    }
    if(data.code!==200) throw new Error(data.message);
    return data.data;
}

// 取二进制资源（签名图等 GET 接口直接输出图片，<img src> 带不了 Bearer 头、
// ?token= 又被禁用），统一复用 token/Cookie 鉴权后返回 Blob，由调用方生成本地 objectURL。
// 内部共用：带鉴权 fetch + 统一错误处理（GET，无需 CSRF）
async function _authFetch(url) {
    const headers = {};
    if (token) headers['Authorization'] = 'Bearer ' + token;
    return fetch(API_BASE + url, { headers, credentials: 'same-origin' });
}
async function _throwIfNotOk(res) {
    if (res.ok) return;
    // 错误形态是 JSON，尝试读出 message；读不到则用 HTTP 状态兜底
    try {
        const data = await res.json();
        throw new Error(data.message || ('请求失败（' + res.status + '）'));
    } catch (e) {
        throw new Error(e.message || ('请求失败（' + res.status + '）'));
    }
}
export async function requestBlob(url) {
    const res = await _authFetch(url);
    await _throwIfNotOk(res);
    return await res.blob();
}
/**
 * 带鉴权下载文件：用 Blob + objectURL 触发浏览器下载，避免在 URL 里拼接 JWT
 * （?token= 已被后端禁用，拼进去既不生效又泄露到历史/日志）。返回服务端建议文件名。
 */
export async function downloadFile(url, fallbackName) {
    const res = await _authFetch(url);
    await _throwIfNotOk(res);
    const blob = await res.blob();
    // 从 Content-Disposition: attachment; filename="xxx" 提取文件名
    let filename = fallbackName || 'download';
    const cd = res.headers.get('content-disposition') || '';
    const m = /filename\s*=\s*"([^"]+)"/i.exec(cd) || /filename\s*=\s*([^;]+)/i.exec(cd);
    if (m) filename = m[1].trim();
    const objUrl = URL.createObjectURL(blob);
    const a = document.createElement('a');
    a.href = objUrl;
    a.download = filename;
    a.rel = 'noopener';
    document.body.appendChild(a);
    a.click();
    a.remove();
    setTimeout(() => URL.revokeObjectURL(objUrl), 60000);
    return filename;
}

export function showToast(msg, ms) { const t=document.getElementById('toast'); t.textContent=msg; t.style.opacity=1; setTimeout(()=>t.style.opacity=0, ms||2000); }

// ============================================================
// 通用弹窗（后台全站复用）
// 两种用法：
//   1) 已有 DOM 弹窗（页面里的表单）：openModal(el) / closeModal(el)
//   2) 临时内容：showModal({ title, content, footer, wide }) → 返回弹窗节点
//      content/footer 是 HTML 字符串，外部数据务必先 escapeHtml。
// 遮罩点击、右上角关闭、Escape 由统一监听处理，业务脚本无需重复绑定；
// 临时弹窗关闭时自动从 DOM 移除，不残留监听器。
// ============================================================
export function openModal(el) {
    if (!el) return;
    // 页面片段的 .card 带 backdrop-filter，会给 position:fixed 后代建立包含块，
    // 弹窗挂在里面时会按卡片高度居中而不是按视口，顶部被裁掉。统一提升到 body。
    if (el.parentElement !== document.body) document.body.appendChild(el);
    document.querySelectorAll('.admin-modal.active').forEach(m => { if (m !== el) closeModal(m); });
    el.classList.add('active');
    document.body.classList.add('modal-open');
    const focusable = el.querySelector('input:not([type="hidden"]):not(:disabled), select:not(:disabled), textarea:not(:disabled), [data-modal-autofocus]');
    if (focusable) setTimeout(() => { try { focusable.focus(); } catch (e) {} }, 0);
}

export function closeModal(el) {
    if (!el) return;
    // 确认/输入类弹窗用 Promise 等待结果；点遮罩、×、Esc 关闭时统一按取消处理
    if (el.__modalResolveRef && !el.__modalSettled) {
        el.__modalSettled = true;
        el.__modalResolveRef(el.__modalCancelValue);
    }
    el.classList.remove('active');
    if (!document.querySelector('.admin-modal.active')) document.body.classList.remove('modal-open');
    if (el.hasAttribute('data-modal-dynamic')) el.remove();
}

export function closeTopModal() {
    const list = document.querySelectorAll('.admin-modal.active');
    if (list.length) closeModal(list[list.length - 1]);
}

/** 用同一套结构创建临时弹窗（不挂到页面 HTML 里，关闭即销毁） */
export function createModal({ title = '', content = '', footer = '', wide = false, className = '' } = {}) {
    const el = document.createElement('div');
    el.className = 'admin-modal' + (className ? ' ' + className : '');
    el.setAttribute('data-modal-dynamic', '');
    el.setAttribute('role', 'dialog');
    el.setAttribute('aria-modal', 'true');
    el.innerHTML = `
        <div class="admin-modal-backdrop" data-modal-close></div>
        <div class="admin-modal-dialog${wide ? ' admin-modal-wide' : ''}">
            <div class="admin-modal-head">
                <h3 class="admin-modal-title"></h3>
                <button class="admin-modal-x" type="button" data-modal-close aria-label="关闭"><i data-icon="x"></i></button>
            </div>
            <div class="admin-modal-body"></div>
            ${footer ? '<div class="admin-modal-foot"></div>' : ''}
        </div>`;
    el.querySelector('.admin-modal-title').innerHTML = title;
    el.querySelector('.admin-modal-body').innerHTML = content;
    if (footer) el.querySelector('.admin-modal-foot').innerHTML = footer;
    document.body.appendChild(el);
    return el;
}

export function showModal(options) {
    const el = createModal(options);
    openModal(el);
    return el;
}

// 替代浏览器原生 confirm/prompt/alert 的统一弹窗接口，均返回 Promise。
// 关闭（遮罩 / × / Esc）一律按取消处理，调用方 await 后即可继续原流程。
function modalText(message) {
    return '<div class="admin-confirm-text">' + escapeHtml(String(message)).replace(/\r?\n/g, '<br>') + '</div>';
}
function modalFooter(okText, cancelText, danger, withCancel) {
    let html = '<button class="btn ' + (danger ? 'btn-danger' : 'btn-primary') + '" data-modal-ok>' + escapeHtml(okText) + '</button>';
    if (withCancel) html += '<button class="btn btn-default" data-modal-close>' + escapeHtml(cancelText) + '</button>';
    return html;
}
function bindModalResult(el, readValue) {
    const resolve = el.__modalResolveRef;
    el.querySelector('[data-modal-ok]').addEventListener('click', () => {
        el.__modalSettled = true;
        resolve(readValue ? readValue(el) : true);
        closeModal(el);
    });
}
export function confirmModal(message, options = {}) {
    const { title = '请确认', okText = '确定', cancelText = '取消', danger = false } = options;
    return new Promise(resolve => {
        const el = showModal({ title: escapeHtml(title), content: modalText(message), footer: modalFooter(okText, cancelText, danger, true) });
        el.__modalResolveRef = resolve;
        el.__modalCancelValue = false;
        bindModalResult(el);
    });
}
export function promptModal(message, defaultValue = '', options = {}) {
    const { title = '请输入', okText = '确定', cancelText = '取消' } = options;
    return new Promise(resolve => {
        const content = modalText(message)
            + '<input type="text" class="form-input" data-modal-input value="' + escapeHtml(String(defaultValue == null ? '' : defaultValue)) + '" style="margin-top:12px;">';
        const el = showModal({ title: escapeHtml(title), content, footer: modalFooter(okText, cancelText, false, true) });
        el.__modalResolveRef = resolve;
        el.__modalCancelValue = null;
        bindModalResult(el, node => node.querySelector('[data-modal-input]').value);
    });
}
export function alertModal(message, options = {}) {
    const { title = '提示', okText = '知道了' } = options;
    return new Promise(resolve => {
        const el = showModal({ title: escapeHtml(title), content: modalText(message), footer: modalFooter(okText, '', false, false) });
        el.__modalResolveRef = resolve;
        el.__modalCancelValue = undefined;
        bindModalResult(el);
    });
}

document.addEventListener('click', (e) => {
    const trigger = e.target.closest('[data-modal-close]');
    if (trigger) closeModal(trigger.closest('.admin-modal'));
});

document.addEventListener('keydown', (e) => {
    if (e.key === 'Escape') closeTopModal();
});

export function escapeJs(str) {
    return str.replace(/\\/g,'\\\\').replace(/'/g,"\\'").replace(/\n/g,'\\n').replace(/\r/g,'\\r');
}

/** 把后端返回的 'YYYY-MM-DD HH:MM:SS' 转成 <input type="datetime-local"> 需要的 'YYYY-MM-DDTHH:MM' */
export function toLocalInputValue(v) {
    if (!v) return '';
    const s = String(v).replace(' ', 'T');
    return s.length >= 16 ? s.slice(0, 16) : s;
}

export function renderPagination(id, pagination, callback) {
    const container = document.getElementById(id);
    let html = '';
    const pages = pagination.pages || 0;
    const current = pagination.page || 1;
    // 移动端最多显示5个页码按钮，桌面端最多10个
    const maxButtons = window.innerWidth <= 768 ? 5 : 10;
    let startPage = Math.max(1, current - Math.floor(maxButtons / 2));
    let endPage = Math.min(pages, startPage + maxButtons - 1);
    if (endPage - startPage + 1 < maxButtons) startPage = Math.max(1, endPage - maxButtons + 1);

    if (startPage > 1) html += `<button class="page-btn" data-page="1">1</button>`;
    if (startPage > 2) html += `<span style="padding:4px;color:var(--text-muted);">...</span>`;
    for(let i = startPage; i <= endPage; i++) {
        html += `<button class="page-btn ${i===current?'active':''}" data-page="${i}">${i}</button>`;
    }
    if (endPage < pages - 1) html += `<span style="padding:4px;color:var(--text-muted);">...</span>`;
    if (endPage < pages) html += `<button class="page-btn" data-page="${pages}">${pages}</button>`;
    container.innerHTML = html;
    // 使用事件委托，避免 onclick 作用域问题；callback 一律为函数引用
    container.querySelectorAll('.page-btn').forEach(btn => {
        btn.addEventListener('click', () => {
            const page = parseInt(btn.dataset.page);
            callback(page);
        });
    });
}

// ============================================================
// 事件委托分发器（B1 改造）
// 全站唯一 click 监听，按 data-action 分发到 registerActions 注册的 handler，
// handler 签名统一为 (dataset, el, event)。B6 已拆除 window 全局挂载，
// 各模块动作经 registerActions 以模块作用域函数引用注册。
// ============================================================
const __actions = {};
export function registerActions(map) { Object.assign(__actions, map); }

document.addEventListener('click', (e) => {
    const el = e.target.closest('[data-action]');
    if (!el) return;
    const fn = __actions[el.dataset.action];
    if (!fn) { console.error('未注册的 action: ' + el.dataset.action); return; }
    fn(el.dataset, el, e);
});

// B6 委托化：change/input/keydown 与 data-action（click）同表分发，但用独立属性
// （data-change / data-input / data-keydown）声明，避免按钮聚焦时 Enter 经 keydown
// 与原生 click 双触发同一 handler。handler 签名与 click 一致：(dataset, el, event)。
const bindDelegated = (type, attr) => {
    document.addEventListener(type, (e) => {
        const el = e.target.closest('[' + attr + ']');
        if (!el) return;
        const name = el.getAttribute(attr);
        const fn = __actions[name];
        if (!fn) { console.error('未注册的 action: ' + name); return; }
        fn(el.dataset, el, e);
    });
};
bindDelegated('change', 'data-change');
bindDelegated('input', 'data-input');
bindDelegated('keydown', 'data-keydown');

// B6 委托化：图片加载失败统一隐藏（原模板串内联 error 处理已删除）。
// error 事件不冒泡，必须用捕获阶段监听。
document.addEventListener('error', (e) => {
    if (e.target && e.target.tagName === 'IMG') e.target.style.display = 'none';
}, true);

export function escapeHtml(str) {
    if (str == null) return '';
    return String(str).replace(/[&<>"']/g, ch => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'})[ch]);
}