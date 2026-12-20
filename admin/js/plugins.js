// ============================================================
// plugins.js — 主题插件：主题 / 插件安装·启停·卸载·删除统一入口（V108/T03）
// V175：主题卡片自 settings.js 迁入；V108：改走 /admin/extensions 统一状态口径。
// 由 V166 后台拆分脚本从 admin/index.html 切出，内容与源文件逐字节一致
// ============================================================
import { API_BASE, token, escapeHtml, registerActions, request, showToast, confirmModal, promptModal, alertModal, showModal, closeModal } from './core.js';

// ===== 前台主题卡片（P1 主题系统，V175 自 settings.js 迁入） =====
let _themeList = [];       // 最近一次 GET /admin/extensions?type=theme 的主题清单
let _activeTheme = '';      // 当前选中（由 loadThemes 从后端 active 初始化；保存成功后同步）
let _savedActiveTheme = ''; // 后端实际启用的主题（与「当前选中」区分：选中≠已启用）
let _activeThemeOptTab = ''; // 外观面板当前激活的分组标签（保存/刷新后都保持，不跳回第一个）
let _currentOptTheme = '';   // 外观面板当前所属主题，用于按主题分槽记忆标签页
const _THEME_OPT_TAB_KEY = 'hublog_theme_opt_tab'; // localStorage 持久化键，按主题分槽存储

/** 读取当前主题记住的外观标签页；跨刷新保持，避免「保存后又回到主页风格」的错觉 */
function _readThemeOptTab(theme) {
    try {
        const raw = localStorage.getItem(_THEME_OPT_TAB_KEY);
        if (!raw) return '';
        const map = JSON.parse(raw);
        return (map && typeof map === 'object' && theme && typeof map[theme] === 'string') ? map[theme] : '';
    } catch (e) { return ''; }
}

/** 记住当前主题的外观标签页（点击/渲染时调用） */
function _rememberThemeOptTab(theme, group) {
    try {
        let map = {};
        const raw = localStorage.getItem(_THEME_OPT_TAB_KEY);
        if (raw) {
            const parsed = JSON.parse(raw);
            if (parsed && typeof parsed === 'object') map = parsed;
        }
        map[theme] = group;
        localStorage.setItem(_THEME_OPT_TAB_KEY, JSON.stringify(map));
    } catch (e) { /* 隐私模式/存储禁用时静默降级为内存记忆 */ }
}

/** 状态徽章文案：与后端 install_status 口径一致 */
function extStatusLabel(status) {
    return status === 'installed' ? '已安装' : (status === 'failed' ? '失败' : '未安装');
}

/** 统一操作按钮：安装/重试、卸载、删除；active 主题禁用卸载/删除 */
function extActionButtons(item, type) {
    const slug = String(item.slug || '');
    const status = String(item.install_status || 'not_installed');
    const installed = status === 'installed';
    const active = item.active === true;
    const disabled = active ? ' disabled title="请先切换主题"' : '';
    const safeSlug = escapeHtml(slug);
    let html = '';
    if (!installed) {
        html += '<button class="btn btn-primary" type="button" data-action="install-extension" data-ext-type="' + type + '" data-slug="' + safeSlug + '">' + (status === 'failed' ? '重试安装' : '安装') + '</button> ';
    }
    if (installed) {
        html += '<button class="btn" type="button" data-action="uninstall-extension" data-ext-type="' + type + '" data-slug="' + safeSlug + '"' + disabled + '>卸载</button> ';
    }
    if (item.deletable === true) {
        html += '<button class="btn btn-danger" type="button" data-action="delete-extension" data-ext-type="' + type + '" data-slug="' + safeSlug + '"' + disabled + '>删除</button> ';
    }
    return html;
}

/** 拉取统一主题列表并渲染卡片；未安装/失败/无效主题置灰且不可选为 active */
export async function loadThemes() {
    const box = document.getElementById('theme-cards');
    try {
        const data = await request('/admin/extensions?type=theme');
        _themeList = Array.isArray(data.items) ? data.items : [];
        const current = _themeList.find(t => t && t.active === true);
        const hidden = document.getElementById('ext-active_theme');
        const saved = current ? String(current.slug || '') : ((hidden && hidden.value) || 'moments');
        _activeTheme = saved;
        _savedActiveTheme = saved;
        if (hidden) hidden.value = saved;
        renderThemeCards(saved);
        loadThemeOptions();
        const note = document.getElementById('theme-cards-note');
        if (!_themeList.length && note) {
            note.textContent = '未发现任何主题（templates 下缺少 theme.json）。';
        }
    } catch (e) {
        if (box) {
            box.innerHTML = '<div style="font-size:13px;color:var(--danger);">主题列表加载失败：'
                + escapeHtml(String(e.message || '未知错误'))
                + ' <button class="btn" type="button" data-action="reload-extensions" data-ext-type="theme">重试</button></div>';
        }
    }
}

function renderThemeCards(selected) {
    const box = document.getElementById('theme-cards');
    if (!box) return;
    if (!_themeList.length) {
        box.innerHTML = '<div style="font-size:13px;color:var(--text-muted,#888);">暂无可用主题</div>';
        return;
    }
    box.innerHTML = _themeList.map(t => {
        const item = t || {};
        const slug = String(item.slug || '');
        const title = String(item.title || slug);
        const version = String(item.installed_version || item.version || '—');
        const status = String(item.install_status || 'not_installed');
        const installed = status === 'installed';
        const valid = item.valid === true;
        const active = item.active === true;
        const selectable = installed && valid;
        const isSel = selectable && slug === selected;
        const issues = Array.isArray(item.issues) ? item.issues.map(String) : [];
        const lastError = String(item.last_error || '');
        // preview 兼容两种形态：Response 出口已绝对化则原样用，否则补站点根前缀。
        const previewRaw = String(item.preview || '');
        const previewSrc = /^(https?:)?\/\//i.test(previewRaw) ? previewRaw : '/' + previewRaw.replace(/^\/+/, '');
        const preview = previewRaw
            ? '<img class="theme-card-preview" src="' + escapeHtml(previewSrc) + '" alt="' + escapeHtml(title) + '">'
            : '<div class="theme-card-preview" style="display:flex;align-items:center;justify-content:center;color:#bbb;font-size:12px;">无预览图</div>';
        const badge = '<span class="theme-card-badge">' + extStatusLabel(status) + '</span>'
            + (active ? '<span class="theme-card-badge">当前启用</span>' : '')
            + (valid ? '' : '<span class="theme-card-badge invalid-badge">契约不完整</span>');
        const tip = !valid
            ? '契约不完整，禁止启用：' + issues.join('；')
            : (lastError ? '安装失败：' + lastError : (installed ? '点击选中「' + title + '」' : '请先安装后再设为 active'));
        return '<div class="theme-card' + (isSel ? ' selected' : '') + (selectable ? '' : ' invalid')
            + '" data-theme-id="' + escapeHtml(slug) + '" title="' + escapeHtml(tip) + '" data-action="select-theme">'
            + '<div class="theme-card-check"></div>' + preview
            + '<div class="theme-card-body">'
            + '<div class="theme-card-name">' + escapeHtml(title) + ' ' + badge + '</div>'
            + '<div class="theme-card-meta">' + escapeHtml('版本 ' + version) + '</div>'
            + (item.description ? '<div class="theme-card-desc">' + escapeHtml(String(item.description)) + '</div>' : '')
            + (lastError ? '<div style="font-size:12px;color:#c62828;margin-top:6px;">' + escapeHtml(lastError) + '</div>' : '')
            + '<div style="margin-top:8px;display:flex;gap:6px;">' + extActionButtons(item, 'theme') + '</div>'
            + '</div></div>';
    }).join('');
    const note = document.getElementById('theme-cards-note');
    const blocked = _themeList.filter(t => t && (t.install_status !== 'installed' || t.valid !== true)).length;
    if (note) {
        note.textContent = blocked
            ? '共 ' + _themeList.length + ' 套主题，' + blocked + ' 套未安装 / 失败 / 契约不完整，已置灰禁止启用。' : '';
    }
}

/** 选中一张主题卡片：必须已安装且契约完整（与后端 422 校验同口径） */
function selectTheme(id) {
    const t = _themeList.find(x => x && String(x.slug) === id);
    if (!t) return;
    if (t.valid !== true) {
        showToast('该主题未通过契约校验，无法启用：' + (Array.isArray(t.issues) ? t.issues.map(String).join('；') : ''));
        return;
    }
    if (String(t.install_status) !== 'installed') {
        showToast('该主题尚未安装，请先点卡片上的「安装」');
        return;
    }
    _activeTheme = String(t.slug);
    const input = document.getElementById('ext-active_theme');
    if (input) input.value = _activeTheme;
    document.querySelectorAll('#theme-cards .theme-card').forEach(el => {
        el.classList.toggle('selected', el.dataset.themeId === _activeTheme);
    });
}

/** 保存主题（独立于「保存设置」：只提交 active_theme，后端 PUT 支持部分更新） */
async function saveTheme() {
    const target = _themeList.find(x => x && String(x.slug) === _activeTheme);
    if (!target) { showToast('请先选择一个已安装主题'); return; }
    if (target.valid !== true || String(target.install_status) !== 'installed') {
        showToast('目标主题未安装或未通过契约校验，无法启用');
        return;
    }
    const themeChanged = String(target.slug) !== _savedActiveTheme;
    try {
        await request('/admin/settings', { method: 'PUT', body: { active_theme: String(target.slug) } });
        _savedActiveTheme = String(target.slug);

        if (themeChanged) {
            // 真的切换了主题：外观面板要换成新主题的存档，必须重新加载
            loadThemeOptions();
            showToast('主题已切换，前台即时生效');
        } else {
            // 主题没变：绝不重载外观面板——否则会把管理员刚选好但还没点「保存外观设置」
            // 的选项（如「首页风格=动态星空」）用后端旧值刷回去，看起来像"保存没生效"。
            // 顺手把外观面板当前值一并提交，这样无论点「保存主题」还是「保存外观设置」，
            // 已改的外观都能落库，符合"点保存就生效"的直觉。
            const inputs = document.querySelectorAll('#theme-options-body [data-opt-key]');
            if (inputs.length) {
                const options = {};
                inputs.forEach(el => { options[el.dataset.optKey] = el.type === 'checkbox' ? el.checked : el.value; });
                try { await request('/admin/theme-options', { method: 'PUT', body: { options } }); }
                catch (e2) { showToast('主题已保存，但外观设置保存失败：' + e2.message); return; }
            }
            showToast('主题与外观设置已保存，前台即时生效');
        }
    } catch (e) { showToast(e.message); }
}

// ===== 主题外观选项（通用框架：按主题分别持久化，切主题不清存档） =====
let _themeOptionFields = [];
let _themeOptionValues = {};

/** 拉取当前主题的选项 schema 与已存值并渲染表单；主题无 settings.json 时隐藏面板 */
async function loadThemeOptions() {
    const panel = document.getElementById('theme-options-panel');
    const body = document.getElementById('theme-options-body');
    if (!panel || !body) return;
    try {
        const data = await request('/admin/theme-options');
        _themeOptionFields = Array.isArray(data.fields) ? data.fields : [];
        _themeOptionValues = data.values || {};
        if (!_themeOptionFields.length) {
            panel.classList.add('hidden');
            body.innerHTML = '';
            return;
        }
        // 面板标注当前生效主题，避免管理员切主题后不知道这份表单作用于谁
        const themeName = document.getElementById('theme-options-theme');
        if (themeName) themeName.textContent = data.theme ? '（当前：' + data.theme + '）' : '';
        _currentOptTheme = data.theme || '';
        // 刷新页面后从 localStorage 恢复上次停留的外观标签页（按主题分槽），
        // 否则 _activeThemeOptTab 重置为空会跳回第一个「主页风格」标签。
        _activeThemeOptTab = _readThemeOptTab(_currentOptTheme);
        panel.classList.remove('hidden');
        renderThemeOptions();
    } catch (e) {
        // 加载失败（鉴权/授权/服务端异常）要给出可见反馈，不能静默隐藏让管理员以为主题没有外观设置
        panel.classList.remove('hidden');
        body.innerHTML = '<div style="font-size:13px;color:var(--danger);">外观设置加载失败：' + escapeHtml(e.message || '未知错误') + '</div>';
    }
}

/** 渲染单个外观选项控件 */
function renderThemeField(f) {
    const val = _themeOptionValues[f.key];
    const label = escapeHtml(f.label || f.key);
    const desc = f.desc
        ? `<div style="font-size:11.5px;color:var(--text-muted);margin-top:5px;line-height:1.6;">${escapeHtml(f.desc)}</div>`
        : '';

    // action 类型：纯操作按钮，不产生 data-opt-key，因此不会被「保存外观设置」收集
    if (f.type === 'action') {
        const btn = escapeHtml(f.button || f.label || '执行');
        return `<div class="form-group" style="margin-bottom:14px;">
            <label>${label}</label>
            <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;">
                <button class="btn btn-primary" type="button" data-action="${escapeHtml(f.action || 'theme-action')}" data-action-key="${escapeHtml(f.key)}">${btn}</button>
                <span data-action-hint="${escapeHtml(f.key)}" style="font-size:12px;color:var(--text-muted);"></span>
            </div>${desc}
        </div>`;
    }

    if (f.type === 'switch') {
        const on = val === true || val === '1' || val === 1;
        return `<div class="switch-card" style="border:1px solid var(--border);border-radius:10px;padding:12px;margin-bottom:10px;">
            <label style="display:flex;align-items:center;gap:8px;cursor:pointer;">
                <input type="checkbox" data-opt-key="${escapeHtml(f.key)}" ${on ? 'checked' : ''}>
                <span class="sc-title">${label}</span>
            </label>${desc}
        </div>`;
    }

    let control = '';
    switch (f.type) {
        case 'color':
            control = `<input type="color" class="form-input" data-opt-key="${escapeHtml(f.key)}" value="${escapeHtml(val || '#000000')}" style="max-width:120px;padding:3px;height:38px;">`;
            break;
        case 'select': {
            const opts = (f.options || []).map(o =>
                `<option value="${escapeHtml(o.value)}" ${escapeHtml(String(val) === String(o.value) ? 'selected' : '')}>${escapeHtml(o.label || o.value)}</option>`
            ).join('');
            control = `<select class="form-input" data-opt-key="${escapeHtml(f.key)}">${opts}</select>`;
            break;
        }
        case 'textarea':
            control = `<textarea class="form-input" data-opt-key="${escapeHtml(f.key)}" rows="3">${escapeHtml(val == null ? '' : String(val))}</textarea>`;
            break;
        case 'number':
            control = `<input type="number" class="form-input" data-opt-key="${escapeHtml(f.key)}" value="${escapeHtml(val == null ? '' : String(val))}">`;
            break;
        case 'image':
            control = `<div style="display:flex;gap:8px;align-items:center;">
                <input type="text" class="form-input" data-opt-key="${escapeHtml(f.key)}" value="${escapeHtml(val == null ? '' : String(val))}" placeholder="点「上传」或直接粘贴图片地址" style="flex:1;">
                <button class="btn" type="button" data-action="upload-theme-image" data-opt-target="${escapeHtml(f.key)}">上传</button>
            </div>`;
            break;
        default:
            control = `<input type="text" class="form-input" data-opt-key="${escapeHtml(f.key)}" value="${escapeHtml(val == null ? '' : String(val))}">`;
    }
    return `<div class="form-group" style="margin-bottom:14px;"><label>${label}</label>${control}${desc}</div>`;
}

/**
 * grid4 紧凑字段（主题 settings.json 用 "layout":"grid4" 声明）：
 * 保留 data-opt-key / data-action / data-opt-target，保存与上传逻辑完全复用；
 * 只把「开关 / 图片 / 链接 / 角标」压成一行 4 列，desc 收进 title 提示省空间。
 * f.rowLabel（该组首字段声明）作为跨整行标题，让管理员分清每行是哪处广告位。
 */
function renderCompactThemeField(f) {
    const val = _themeOptionValues[f.key];
    const key = escapeHtml(f.key);
    const parts = String(f.label || f.key).split(/\s+/);
    const short = escapeHtml(parts.length > 1 ? parts.slice(1).join(' ') : (f.label || f.key));
    const tip = f.desc ? ` title="${escapeHtml(f.desc)}"` : '';

    if (f.type === 'switch') {
        const on = val === true || val === '1' || val === 1;
        return `<label class="tg4-switch"${tip}><input type="checkbox" data-opt-key="${key}" ${on ? 'checked' : ''}><span>${short}</span></label>`;
    }
    if (f.type === 'image') {
        return `<div class="tg4-field"><label class="tg4-label"${tip}>${short}</label>
            <div class="tg4-input-row">
                <input type="text" class="form-input" data-opt-key="${key}" value="${escapeHtml(val == null ? '' : String(val))}" placeholder="图片地址">
                <button class="btn btn-tiny" type="button" data-action="upload-theme-image" data-opt-target="${key}">上传</button>
            </div></div>`;
    }
    const type = f.type === 'number' ? 'number' : 'text';
    return `<div class="tg4-field"><label class="tg4-label"${tip}>${short}</label>
        <input type="${type}" class="form-input" data-opt-key="${key}" value="${escapeHtml(val == null ? '' : String(val))}"></div>`;
}

/** 按字段 group 渲染为标签页；无 group 的老主题全部归入「外观」单页，行为不变 */
function renderThemeOptions() {
    const body = document.getElementById('theme-options-body');
    if (!body) return;
    const hasGroups = _themeOptionFields.some(f => f.group);
    if (!hasGroups) {
        // 兼容旧主题：不分组，直接平铺
        body.innerHTML = `<div data-opt-panel="__all">${_themeOptionFields.map(renderThemeField).join('')}</div>`;
        return;
    }
    // 按字段出现顺序聚合分组
    const groups = [];
    const byName = {};
    _themeOptionFields.forEach(f => {
        const g = f.group || '其他';
        if (!byName[g]) { byName[g] = []; groups.push(g); }
        byName[g].push(f);
    });
    // 记住的标签若仍存在就恢复它，否则回退第一个；避免保存后跳回「主页风格」
    const active = groups.includes(_activeThemeOptTab) ? _activeThemeOptTab : groups[0];
    _activeThemeOptTab = active;
    _rememberThemeOptTab(_currentOptTheme, active);
    const tabs = groups.map((g) => {
        const on = g === active;
        return `<button type="button" class="theme-opt-tab${on ? ' active' : ''}" data-opt-tab="${escapeHtml(g)}" style="border:1px solid var(--border);background:${on ? 'var(--brand-soft,rgba(45,212,191,.12))' : 'transparent'};color:${on ? 'var(--brand,#2dd4bf)' : 'var(--text-secondary)'};padding:7px 14px;border-radius:8px;cursor:pointer;font-size:13px;white-space:nowrap;">${escapeHtml(g)}</button>`;
    }).join('');
    const panels = groups.map((g) => {
        const fields = byName[g];
        // 主题可用 "layout":"grid4" 声明分组紧凑排布（每 4 个字段一行），
        // 仅影响该分组，其它主题/分组仍走原来的单列渲染。
        let inner;
        if (fields.length && fields.every(f => f.layout === 'grid4')) {
            // 每 4 个字段一组：组标题（rowLabel）跨整行 + 该组 4 列字段
            const rows = [];
            for (let i = 0; i < fields.length; i += 4) {
                const groupFields = fields.slice(i, i + 4);
                const title = groupFields.find(f => f.rowLabel)?.rowLabel || '';
                rows.push(
                    (title ? `<div class="tg4-row-label">${escapeHtml(title)}</div>` : '')
                    + groupFields.map(renderCompactThemeField).join('')
                );
            }
            inner = `<div class="theme-opt-grid4">${rows.join('')}</div>`;
        } else {
            inner = fields.map(renderThemeField).join('');
        }
        return `<div data-opt-panel="${escapeHtml(g)}" style="${g === active ? '' : 'display:none;'}padding-top:14px;">${inner}</div>`;
    }).join('');
    body.innerHTML = `<div class="theme-opt-tabs" style="display:flex;gap:8px;flex-wrap:wrap;border-bottom:1px solid var(--border);padding-bottom:12px;">${tabs}</div>${panels}`;
    body.querySelectorAll('[data-opt-tab]').forEach(btn => {
        btn.addEventListener('click', () => {
            const g = btn.dataset.optTab;
            _activeThemeOptTab = g;
            _rememberThemeOptTab(_currentOptTheme, g);
            body.querySelectorAll('[data-opt-tab]').forEach(b => {
                const on = b === btn;
                b.classList.toggle('active', on);
                b.style.background = on ? 'var(--brand-soft,rgba(45,212,191,.12))' : 'transparent';
                b.style.color = on ? 'var(--brand,#2dd4bf)' : 'var(--text-secondary)';
            });
            body.querySelectorAll('[data-opt-panel]').forEach(p => {
                p.style.display = p.dataset.optPanel === g ? '' : 'none';
            });
        });
    });
}

/** 收集表单值并保存到当前主题 */
async function saveThemeOptions() {
    const inputs = document.querySelectorAll('#theme-options-body [data-opt-key]');
    const options = {};
    inputs.forEach(el => {
        const key = el.dataset.optKey;
        options[key] = el.type === 'checkbox' ? el.checked : el.value;
    });
    try {
        await request('/admin/theme-options', { method: 'PUT', body: { options } });
        showToast('外观设置已保存');
        // 重新拉取后端规范化后的值回填表单（如非法色值被回退默认），保证所见即所存
        loadThemeOptions();
    } catch (e) { showToast(e.message); }
}

/** 外观面板 action：一键更新 = 采集新站点 + 清理失效站点，已有站点一律不动 */
async function navUpdatePresets(dataset, el) {
    // gh-proxy 已失效，后端默认源走 gcore.jsdelivr 镜像；留空即使用后端默认源。
    const def = 'https://gcore.jsdelivr.net/gh/ikaijua/Awesome-AITools@master/README.md';
    const url = await promptModal(
        '采集源地址（社区维护的 AI 工具列表）。留空或点确定使用默认源。\n\n已有站点的名称、网址、描述一律不动，只新增数据里的新站点、清理确实打不开（404/410）的失效站点。',
        def,
        { title: '一键更新（新增 + 清理失效）' }
    );
    if (url === null) return;
    const hint = document.querySelector(`[data-action-hint="${dataset.actionKey || 'update_nav_presets'}"]`);
    if (el) { el.disabled = true; el.textContent = '更新中…'; }
    if (hint) hint.textContent = '正在采集并检测站点，约需十几秒…';
    try {
        const data = await request('/nav/admin/update-presets', {
            method: 'POST', body: { url: (url || '').trim() }, timeout: 180000
        });
        const removed = data.removed || 0;
        const added = data.added || 0;
        const unreachable = data.unreachable || 0;
        const text = `完成：新增 ${added} 个、清理失效 ${removed} 个、当前共 ${data.total || 0} 个站点；${unreachable} 个暂不可达（已保留）。已有站点未改动。`;
        if (hint) hint.textContent = text;
        // 慢操作结果必须显式告知，否则 2 秒 toast 一闪而过，管理员不知道跑没跑完、跑了多少。
        showToast('一键更新完成：新增 ' + added + '，清理 ' + removed, 6000);
        await alertModal(text, { title: '一键更新完成' });
    } catch (e) {
        if (hint) hint.textContent = '更新失败：' + (e.message || '未知错误');
        showToast(e.message || '更新失败');
    } finally {
        if (el) { el.disabled = false; el.textContent = dataset.button || '立即更新'; }
    }
}

async function navImportPresets(dataset, el) {
    if (!await confirmModal('按最新预设同步本站？将新增站点、更新已有预设站点信息，并删除预设里已下线的站点（用户提交的站点不受影响）。建议先点「更新预设数据」拉取最新版本。', { title: '同步预设数据' })) return;
    const hint = document.querySelector(`[data-action-hint="${dataset.actionKey || 'import_ai_presets'}"]`);
    if (el) { el.disabled = true; el.textContent = '同步中…'; }
    if (hint) hint.textContent = '';
    try {
        const data = await request('/nav/admin/import-presets', { method: 'POST', body: {}, timeout: 120000 });
        const text = `版本 ${data.version || '-'}：新增 ${data.sites || 0} 个、更新 ${data.updated || 0} 个、删除下线 ${data.removed || 0} 个、新增分类 ${data.categories || 0} 个。`;
        if (hint) hint.textContent = text;
        showToast('同步完成：' + text, 6000);
        await alertModal(text, { title: '同步预设数据完成' });
    } catch (e) {
        if (hint) hint.textContent = '同步失败：' + (e.message || '未知错误');
        showToast(e.message || '同步失败');
    } finally {
        if (el) { el.disabled = false; el.textContent = dataset.button || '立即同步'; }
    }
}

/** 批量扩充 = 从开放目录只增新站点，已有站点一律不动 */
async function navExpandPresets(dataset, el) {
    if (!await confirmModal('从 bestofai.io 开放目录批量新增工具？只新增、不改不删已有数据，最多 800 条。', { title: '批量扩充导航数据' })) return;
    const hint = document.querySelector(`[data-action-hint="${dataset.actionKey || 'expand_nav_presets'}"]`);
    if (el) { el.disabled = true; el.textContent = '扩充中…'; }
    if (hint) hint.textContent = '正在拉取开放目录并去重，约需十几秒…';
    try {
        const data = await request('/nav/admin/expand-presets', {
            method: 'POST', body: { limit: 800 }, timeout: 180000
        });
        const text = `完成：扫描 ${data.scanned || 0} 条，新增 ${data.added || 0} 条，当前共 ${data.total || 0} 个站点。已有站点未改动。`;
        if (hint) hint.textContent = text;
        showToast('批量扩充完成：新增 ' + (data.added || 0), 6000);
        await alertModal(text, { title: '批量扩充完成' });
    } catch (e) {
        if (hint) hint.textContent = '扩充失败：' + (e.message || '未知错误');
        showToast(e.message || '扩充失败');
    } finally {
        if (el) { el.disabled = false; el.textContent = dataset.button || '立即扩充'; }
    }
}

/** 一键恢复当前主题的全部外观选项为 schema 默认值 */
async function resetThemeOptions() {
    if (!await confirmModal('确定将当前主题的所有外观设置恢复为默认值吗？')) return;
    const options = {};
    _themeOptionFields.forEach(f => { options[f.key] = f.default; });
    try {
        await request('/admin/theme-options', { method: 'PUT', body: { options } });
        showToast('已恢复默认外观设置');
        loadThemeOptions();
    } catch (e) { showToast(e.message); }
}

/** image 字段：选文件 → 传 /admin/theme-options/upload → 回填地址框（落库仍走「保存外观设置」） */
function pickAndUploadThemeImage(key) {
    const picker = document.createElement('input');
    picker.type = 'file';
    picker.accept = 'image/*';
    picker.addEventListener('change', async () => {
        if (!picker.files || !picker.files[0]) return;
        const formData = new FormData();
        formData.append('image', picker.files[0]);
        try {
            const data = await request('/admin/theme-options/upload', { method: 'POST', body: formData, isFormData: true });
            const target = document.querySelector('#theme-options-body [data-opt-key="' + key + '"]');
            if (target) target.value = data.url;
            showToast('图片已上传，请点「保存外观设置」生效');
        } catch (e) { showToast(e.message || '图片上传失败'); }
    });
    picker.click();
}

// ===== 插件：统一列表 + 安装 / 启停 / 卸载 / 删除 =====
let _installedPluginsLoaded = false;   // 首次切到「插件」tab 时拉一次，失败后可重试

/** 拉取插件统一列表并渲染表格（数据源 /admin/extensions?type=plugin） */
export async function loadInstalledPlugins(force = false) {
    const tbody = document.getElementById('plugin-installed-table');
    if (!tbody) return;
    if (_installedPluginsLoaded && !force) return;
    _installedPluginsLoaded = true;
    tbody.innerHTML = '<tr><td colspan="6" style="color:var(--text-muted,#888);">加载中…</td></tr>';
    try {
        const data = await request('/admin/extensions?type=plugin');
        const list = Array.isArray(data.items) ? data.items : [];
        if (!list.length) {
            tbody.innerHTML = '<tr><td colspan="6" style="color:var(--text-muted,#888);">暂无插件</td></tr>';
            return;
        }
        tbody.innerHTML = list.map(p => {
            const item = p || {};
            const slug = String(item.slug || '');
            const status = String(item.install_status || 'not_installed');
            const installed = status === 'installed';
            // 所有后端字段都当作不可信文本：先取字符串再 escapeHtml
            const name = escapeHtml(String(item.title || slug));
            const type = escapeHtml(String(item.type || 'plugin'));
            const version = escapeHtml(String(item.installed_version || item.version || '—'));
            const description = item.description ? escapeHtml(String(item.description)) : '—';
            const lastError = String(item.last_error || '');
            let statusHtml = '<span style="color:#c62828;">' + extStatusLabel(status) + '</span>';
            if (installed) {
                statusHtml = item.enabled
                    ? '<span style="color:var(--success,#2e7d32);">已启用</span>'
                    : '<span style="color:var(--text-muted,#888);">已停用</span>';
            }
            const safeSlug = escapeHtml(slug);
            let op = extActionButtons(item, 'plugin');
            if (installed) {
                op += '<button class="btn" type="button" data-action="toggle-extension" data-slug="' + safeSlug + '" data-enabled="' + (item.enabled ? '1' : '0') + '">' + (item.enabled ? '停用' : '启用') + '</button> ';
            }
            // 仅「已安装 + 声明了 admin_settings」的插件显示设置入口（无声明的插件不显示）
            if (installed && item.has_settings) {
                op += '<button class="btn" type="button" data-action="open-plugin-settings" data-slug="' + safeSlug + '" data-enabled="' + (item.enabled ? '1' : '0') + '">设置</button> ';
            }
            return '<tr>'
                + '<td>' + name + '</td>'
                + '<td>' + type + '</td>'
                + '<td>' + version + '</td>'
                + '<td>' + statusHtml + (lastError ? '<div style="font-size:11px;color:#c62828;">' + escapeHtml(lastError) + '</div>' : '') + '</td>'
                + '<td>' + description + '</td>'
                + '<td>' + op + '</td>'
                + '</tr>';
        }).join('');
    } catch (e) {
        _installedPluginsLoaded = false;  // 允许下次切 tab 时重试
        tbody.innerHTML = '<tr><td colspan="6" style="color:#c62828;">加载失败：'
            + escapeHtml(String(e.message || '未知错误'))
            + ' <button class="btn" type="button" data-action="reload-extensions" data-ext-type="plugin">重试</button></td></tr>';
    }
}

/** 安装 / 重装：主题与插件共用统一接口 */
async function installExtension(type, slug) {
    if (!type || !slug) return;
    try {
        await request('/admin/extensions/install', { method: 'POST', body: { type, slug } });
        showToast('安装完成，可继续设为启用 / active');
        reloadExtensions(type);
    } catch (e) { showToast('安装失败：' + (e.message || '未知错误')); }
}

/** 卸载：留文件、留数据，可随时重装 */
async function uninstallExtension(type, slug) {
    if (!type || !slug) return;
    if (!await confirmModal('确定卸载 ' + slug + ' 吗？文件与数据会保留，可随时重装。')) return;
    try {
        await request('/admin/extensions/uninstall', { method: 'POST', body: { type, slug } });
        showToast('已卸载，文件已保留，可随时重装');
        reloadExtensions(type);
    } catch (e) { showToast('卸载失败：' + (e.message || '未知错误')); }
}

/** 删除：输入 slug 强确认 + danger 二次确认，仅应用中心扩展可用 */
async function deleteExtension(type, slug) {
    if (!type || !slug) return;
    const typed = await promptModal('该操作会彻底删除目录且不可恢复（删除前自动备份）。请输入 ' + slug + ' 确认：', '', { title: '删除扩展' });
    if (typed === null || typed === '') return;
    if (String(typed) !== slug) { showToast('确认文本与标识不一致，已取消删除'); return; }
    if (!await confirmModal('确认彻底删除 ' + slug + ' 吗？', { danger: true, okText: '确认删除' })) return;
    try {
        const data = await request('/admin/extensions/delete', { method: 'POST', body: { type, slug, confirm_text: String(typed) } });
        showToast('已删除，备份：' + String((data && data.backup) || '-'), 4000);
        reloadExtensions(type);
    } catch (e) { showToast('删除失败：' + (e.message || '未知错误')); }
}

/** 插件启停：沿用现有 /admin/plugins PUT 接口（统一接口未设 toggle action） */
async function toggleExtension(slug, enabled) {
    if (!slug) return;
    const turningOn = !(enabled === true || enabled === '1');
    try {
        await request('/admin/plugins', { method: 'PUT', body: { name: slug, enabled: turningOn } });
        showToast(turningOn ? '插件已启用' : '插件已停用');
        loadInstalledPlugins(true);
    } catch (e) { showToast(e.message || '操作失败'); }
}

function reloadExtensions(type) {
    if (type === 'theme') loadThemes();
    else loadInstalledPlugins(true);
}

// ===== 插件设置弹窗：从插件列表就地打开该插件的 settings.html，不跳页 =====
let _settingsModalPlugin = '';   // 当前弹窗所属的插件名
let _settingsModalEl = null;     // 当前弹窗节点（关闭时清空）

/** 读取目标插件的 settings.html 到弹窗，并逐键回填已有配置值 */
async function loadSettingsIntoModal(pluginName, modal) {
    const body = modal.querySelector('.admin-modal-body');
    if (!body) return;
    body.textContent = '正在载入设置页…';
    body.classList.add('plugin-settings-modal-body'); // 两列紧凑排版（样式见 admin.css）
    try {
        const headers = {};
        if (token) headers['Authorization'] = 'Bearer ' + token;
        const url = API_BASE + '/admin/plugin-settings-page?plugin_name=' + encodeURIComponent(pluginName);
        const res = await fetch(url, { headers, credentials: 'include' });
        if (!res.ok) throw new Error('HTTP ' + res.status);
        body.innerHTML = await res.text();
        // 与 plugin-settings.js 一致：带 data-config-key 的控件逐键回填
        body.querySelectorAll('[data-config-key]').forEach(async (el) => {
            const key = el.dataset.configKey;
            if (!key) return;
            try {
                const cfg = await request('/admin/plugin-config?plugin_name=' + encodeURIComponent(pluginName)
                    + '&key=' + encodeURIComponent(key));
                el.value = cfg && cfg.value != null ? String(cfg.value) : '';
            } catch (e) { /* 单键读取失败不阻塞：保留插件自带默认值 */ }
        });
    } catch (e) {
        body.textContent = '设置页加载失败：' + (e.message || '未知错误');
    }
}

/** 打开插件设置弹窗（已安装且有设置声明即可；接口只校验文件存在与路径安全） */
function openPluginSettings(slug) {
    if (!slug) return;
    _settingsModalPlugin = slug;
    _settingsModalEl = showModal({
        title: '插件设置 · ' + escapeHtml(slug),
        wide: true,
        content: '<div class="plugin-settings-modal">正在载入设置页…</div>',
        footer: '<button class="btn btn-default" type="button" data-modal-close>取消</button>'
            + '<button class="btn btn-primary" type="button" data-action="save-plugin-settings-modal">保存配置</button>',
    });
    loadSettingsIntoModal(slug, _settingsModalEl);
}

/** 保存弹窗内所有 data-config-key 控件的值（逐键幂等 upsert，与设置页口径一致） */
async function savePluginSettingsModal() {
    const plugin = _settingsModalPlugin;
    const modal = _settingsModalEl;
    const body = modal && modal.querySelector('.admin-modal-body');
    if (!plugin || !body) return;
    const fields = Array.from(body.querySelectorAll('[data-config-key]'));
    if (!fields.length) {
        showToast('该设置页没有可保存的配置项');
        return;
    }
    try {
        for (const el of fields) {
            await request('/admin/plugin-config', {
                method: 'POST',
                body: { plugin_name: plugin, key: el.dataset.configKey, value: String(el.value || '') },
            });
        }
        showToast('插件配置已保存（' + fields.length + ' 项），60 秒内生效');
        closeModal(modal);
        _settingsModalEl = null;
        _settingsModalPlugin = '';
    } catch (e) {
        showToast(e.message || '插件配置保存失败', 'error');
    }
}

/** 切换「主题 / 插件」两个 tab，插件 tab 首次进入时按需加载清单 */
function switchPluginTab(tab) {
    const isPlugins = tab === 'tab-plugins';
    document.querySelectorAll('#page-plugins [data-tab]').forEach(btn => {
        btn.classList.toggle('active', btn.dataset.tab === tab);
    });
    const themes = document.getElementById('tab-themes');
    const plugins = document.getElementById('tab-plugins');
    if (themes) themes.classList.toggle('hidden', isPlugins);
    if (plugins) plugins.classList.toggle('hidden', !isPlugins);
    if (isPlugins) loadInstalledPlugins();
}

// 主题插件页：主题卡片 / 保存主题 / 外观设置 / 装卸载删 / tab 切换
registerActions({
    'select-theme': (d) => selectTheme(d.themeId),
    'save-theme': () => saveTheme(),
    'save-theme-options': () => saveThemeOptions(),
    'reset-theme-options': () => resetThemeOptions(),
    'nav-import-presets': (d, el) => navImportPresets(d, el),
    'nav-update-presets': (d, el) => navUpdatePresets(d, el),
    'nav-expand-presets': (d, el) => navExpandPresets(d, el),
    'upload-theme-image': (d) => pickAndUploadThemeImage(d.optTarget),
    'switch-plugin-tab': (d) => switchPluginTab(d.tab),
    'install-extension': (d) => installExtension(d.extType, d.slug),
    'uninstall-extension': (d) => uninstallExtension(d.extType, d.slug),
    'delete-extension': (d) => deleteExtension(d.extType, d.slug),
    'toggle-extension': (d) => toggleExtension(d.slug, d.enabled),
    'reload-extensions': (d) => reloadExtensions(d.extType),
    'open-plugin-settings': (d) => openPluginSettings(d.slug, d.enabled),
    'save-plugin-settings-modal': () => savePluginSettingsModal(),
});
