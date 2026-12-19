// ============================================================
// levels.js — 后台成长等级 / 经验管理（V111）
// 由 nav-ui.js 首次进入「等级与经验」页时动态 import()。
// request() 返回解包后的 data，非 200 抛 Error → 统一 try/catch。
// ============================================================
import { registerActions, request, showToast, showModal, confirmModal, escapeHtml, renderPagination } from './core.js';

let currentTab = 'levels';

function q(id) { return document.getElementById(id); }
const TABS = ['levels', 'rules', 'users', 'logs', 'ops'];

function switchTab(tab) {
    if (!TABS.includes(tab)) tab = 'levels';
    currentTab = tab;
    TABS.forEach(t => {
        q('lv-panel-' + t)?.style.setProperty('display', t === tab ? '' : 'none');
    });
    // 同步按钮高亮：原先只切面板不切按钮，点「经验规则」后「等级配置」仍是蓝色，
    // 视觉上像没切换成功（用户反馈的“功能不对劲”之一）。
    document.querySelectorAll('#page-levels [data-action="lv-tab"]').forEach(btn => {
        const active = btn.dataset.value === tab;
        btn.classList.toggle('btn-primary', active);
        btn.classList.toggle('btn-default', !active);
    });
    if (tab === 'levels') loadLevels();
    if (tab === 'rules') loadRules();
    if (tab === 'users') loadUsers(1);
    if (tab === 'logs') loadLogs(1);
    if (tab === 'ops') loadOps();
}

// ---------- 体验与运营配置 ----------
export async function loadOps() {
    try {
        const d = await request('/admin/exp-settings');
        const on = (v) => v === '1' || v === 1 || v === true;
        if (q('lv-opt-gain-toast')) q('lv-opt-gain-toast').checked = on(d.exp_gain_toast);
        if (q('lv-opt-appeal')) q('lv-opt-appeal').checked = on(d.exp_appeal_enabled);
        if (q('lv-opt-appeal-contact')) q('lv-opt-appeal-contact').value = d.exp_appeal_contact || '';
        if (q('lv-opt-alert')) q('lv-opt-alert').checked = on(d.exp_alert_enabled);
        if (q('lv-opt-alert-threshold')) q('lv-opt-alert-threshold').value = d.exp_alert_threshold || '0';
    } catch (e) { showToast('加载运营配置失败：' + e.message, 3000); }
}

export async function saveOps() {
    const body = {
        exp_gain_toast: q('lv-opt-gain-toast')?.checked ? '1' : '0',
        exp_appeal_enabled: q('lv-opt-appeal')?.checked ? '1' : '0',
        exp_appeal_contact: (q('lv-opt-appeal-contact')?.value || '').trim(),
        exp_alert_enabled: q('lv-opt-alert')?.checked ? '1' : '0',
        exp_alert_threshold: (q('lv-opt-alert-threshold')?.value || '0').trim()
    };
    try {
        await request('/admin/exp-settings', { method: 'POST', body });
        showToast('运营配置已保存', 2500);
    } catch (e) { showToast('保存失败：' + e.message, 3000); }
}

// ---------- 等级配置 ----------
export async function loadLevels() {
    try {
        const list = await request('/admin/levels');
        q('lv-levels-body').innerHTML = (list || []).map(r => `
            <tr>
                <td><strong>Lv.${r.level}</strong></td>
                <td>${escapeHtml(r.name || '')}</td>
                <td>${r.exp_required}</td>
                <td>${r.points_required}</td>
                <td>${r.balance_required}</td>
                <td>${r.reward_badge_id ? ('#' + r.reward_badge_id) : '—'}</td>
                <td>${r.protect_days} 天</td>
                <td>${r.degrade_buffer_days} 天</td>
                <td>Lv.${r.no_degrade_below}</td>
                <td>${r.status == 1 ? '启用' : '停用'}</td>
                <td>${r.is_default == 1 ? '<span style="color:var(--primary);">系统默认</span>' : '自定义'}</td>
                <td>
                    <button class="btn btn-default" data-action="lv-level-edit" data-id="${r.id}">编辑</button>
                    <button class="btn btn-default" data-action="lv-level-delete" data-id="${r.id}">删除</button>
                </td>
            </tr>`).join('') || '<tr><td colspan="12" style="text-align:center;color:var(--text-muted);">暂无等级配置</td></tr>';
        window.__lvLevels = list || [];
    } catch (e) { showToast(e.message); }
}

function levelEditor(r) {
    const isNew = !r || !r.id;
    if (isNew) {
        // 新增时自动取「下一个空等级 + 比当前最高门槛再高一档」，
        // 不再默认 Lv1（Lv1 已由源码模板占用，直接保存必然撞唯一键/门槛校验）。
        const levels = window.__lvLevels || [];
        const used = new Set(levels.map(x => Number(x.level)));
        let nextLevel = 1;
        while (used.has(nextLevel)) nextLevel++;
        const maxExp = levels.reduce((m, x) => Math.max(m, Number(x.exp_required) || 0), 0);
        r = {
            level: nextLevel,
            name: '',
            exp_required: maxExp + 100,
            points_required: 0,
            balance_required: 0,
            reward_badge_id: 0,
            protect_days: 30,
            degrade_buffer_days: 7,
            no_degrade_below: 1,
            perks_json: '',
            status: 1,
        };
    }
    const checked = (v) => (v == 1 ? 'checked' : '');
    const content = `
        <div style="display:grid;grid-template-columns:1fr 1fr;gap:12px;">
            <label>等级序号<input id="lv-f-level" class="form-input" type="number" min="1" max="100" value="${r.level || 1}"></label>
            <label>等级名称<input id="lv-f-name" class="form-input" value="${escapeHtml(r.name || '')}" placeholder="如：骨干"></label>
            <label>经验门槛<input id="lv-f-exp" class="form-input" type="number" min="0" value="${r.exp_required || 0}"></label>
            <label>积分门槛（拥有即达标，不扣）<input id="lv-f-points" class="form-input" type="number" min="0" value="${r.points_required || 0}"></label>
            <label>余额门槛（默认私有判定）<input id="lv-f-balance" class="form-input" type="number" min="0" step="0.01" value="${r.balance_required || 0}"></label>
            <label>达标颁发徽章ID（0=不发）<input id="lv-f-badge" class="form-input" type="number" min="0" value="${r.reward_badge_id || 0}"></label>
            <label>升级保护期（天，0=无）<input id="lv-f-protect" class="form-input" type="number" min="0" value="${r.protect_days != null ? r.protect_days : 30}"></label>
            <label>降级缓冲期（天，0=立即）<input id="lv-f-buffer" class="form-input" type="number" min="0" value="${r.degrade_buffer_days != null ? r.degrade_buffer_days : 7}"></label>
            <label>低于此等级不降级<input id="lv-f-floor" class="form-input" type="number" min="1" value="${r.no_degrade_below || 1}"></label>
            <label>权益配置JSON（demote_badge_policy 生效，其余为预留位）<input id="lv-f-perks" class="form-input" value="${escapeHtml(r.perks_json || '')}" placeholder='{"unlock_circle":1}'></label>
            <label style="display:flex;align-items:center;gap:8px;"><input id="lv-f-publicbal" type="checkbox" ${checked(r.public_balance)}> 公开展示余额门槛</label>
            <label style="display:flex;align-items:center;gap:8px;"><input id="lv-f-status" type="checkbox" ${r.status == null || r.status == 1 ? 'checked' : ''}> 启用</label>
        </div>`;
    const modal = showModal({ title: (r.id ? '编辑等级 Lv.' + r.level : '新增等级'), content, wide: true,
        footer: '<button class="btn btn-primary" data-modal-ok>保存</button><button class="btn btn-default" data-modal-close>取消</button>' });
    modal.querySelector('[data-modal-ok]').addEventListener('click', async () => {
        try {
            await request('/admin/level-save', { method: 'POST', timeout: 120000, body: {
                id: r.id || 0,
                level: q('lv-f-level').value, name: q('lv-f-name').value,
                exp_required: q('lv-f-exp').value, points_required: q('lv-f-points').value,
                balance_required: q('lv-f-balance').value, reward_badge_id: q('lv-f-badge').value,
                protect_days: q('lv-f-protect').value, degrade_buffer_days: q('lv-f-buffer').value,
                no_degrade_below: q('lv-f-floor').value, perks_json: q('lv-f-perks').value,
                public_balance: q('lv-f-publicbal').checked ? 1 : 0,
                status: q('lv-f-status').checked ? 1 : 0,
            }});
            showToast('已保存（阈值变更请点「全量重算」）'); modal.remove(); loadLevels();
        } catch (e) { showToast(e.message); }
    });
}

async function deleteLevel(id) {
    if (!await confirmModal('确定删除该等级配置？', { danger: true, okText: '删除' })) return;
    try { await request('/admin/level-delete', { method: 'POST', timeout: 120000, body: { id } }); showToast('已删除', 2500); loadLevels(); }
    catch (e) { showToast(e.message); }
}

// ---------- V114：源码默认六级模板 ----------
export async function viewDefaults() {
    try {
        const d = await request('/admin/levels-defaults');
        const rows = d.levels || [];
        const current = d.current || [];
        const cols = d.guide?.columns || {};
        const colNote = Object.keys(cols).map(k => `${k}：${cols[k]}`).join('；');
        const byLevel = {};
        current.forEach(r => { byLevel[r.level] = r; });
        const changed = rows.filter(r => byLevel[r.level] && Number(byLevel[r.level].is_default) !== 1);
        const content = `
            <div style="font-size:13px;line-height:1.8;color:var(--text-muted);margin-bottom:12px;">
                ${escapeHtml(d.guide?.note || '')}
            </div>
            <div style="overflow-x:auto;">
                <table class="table">
                    <thead><tr><th>等级</th><th>名称</th><th>经验</th><th>积分</th><th>余额</th><th>保护/缓冲</th><th>不降级线</th><th>权益示例</th><th>当前状态</th></tr></thead>
                    <tbody>${rows.map(r => `
                        <tr>
                            <td><strong>Lv.${r.level}</strong></td>
                            <td>${escapeHtml(r.name)}</td>
                            <td>${r.exp_required}</td>
                            <td>${r.points_required}</td>
                            <td>${r.balance_required}</td>
                            <td>${r.protect_days}/${r.degrade_buffer_days} 天</td>
                            <td>Lv.${r.no_degrade_below}</td>
                            <td style="max-width:220px;word-break:break-all;">${escapeHtml(r.perks_json || '')}</td>
                            <td>${!byLevel[r.level] ? '未配置' : (Number(byLevel[r.level].is_default) === 1 ? '模板原样' : '已被改写')}</td>
                        </tr>`).join('')}</tbody>
                </table>
            </div>
            <div style="font-size:12px;color:var(--text-muted);margin-top:10px;">字段说明：${escapeHtml(colNote)}</div>
            ${changed.length ? `<div style="margin-top:8px;color:var(--warning,#d97706);font-size:12px;">有 ${changed.length} 个默认等级已被改写，恢复默认会覆盖它们。</div>` : ''}`;
        const modal = showModal({
            title: '源码默认等级模板（最高 Lv.' + (d.guide?.max_level || 6) + '）',
            content, wide: true,
            footer: '<button class="btn btn-default" data-modal-close>关闭</button>'
        });
        modal.querySelector('[data-modal-close]')?.addEventListener('click', () => modal.remove());
    } catch (e) { showToast('加载默认模板失败：' + e.message, 3000); }
}

export async function restoreDefaults() {
    const ok = await confirmModal(
        '恢复默认会把 Lv1~Lv6 改回源码模板（含经验/积分/余额门槛与权益示例），并自动全量重算等级；Lv7+ 自定义等级不受影响。确定继续？',
        { danger: true, okText: '恢复默认六级' }
    );
    if (!ok) return;
    try {
        const res = await request('/admin/levels-defaults-restore', { method: 'POST', timeout: 180000, body: {} });
        showToast('已恢复默认六级，写入 ' + (res?.written || 0) + ' 项配置并重算等级', 2500);
        loadLevels();
    } catch (e) { showToast('恢复失败：' + e.message, 3000); }
}

// ---------- 经验规则 ----------
export async function loadRules() {
    try {
        const list = await request('/admin/exp-rules');
        q('lv-rules-body').innerHTML = (list || []).map(r => `
            <tr>
                <td><code>${escapeHtml(r.event)}</code></td>
                <td>${escapeHtml(r.name || '')}</td>
                <td>${r.exp}</td>
                <td>${r.daily_limit || '不限'}</td>
                <td>${r.total_limit || '不限'}</td>
                <td>${r.sort}</td>
                <td>${r.status == 1 ? '启用' : '停用'}</td>
                <td>
                    <button class="btn btn-default" data-action="lv-rule-edit" data-id="${r.id}">编辑</button>
                    <button class="btn btn-default" data-action="lv-rule-delete" data-id="${r.id}">删除</button>
                </td>
            </tr>`).join('') || '<tr><td colspan="8" style="text-align:center;color:var(--text-muted);">暂无规则</td></tr>';
        window.__lvRules = list || [];
    } catch (e) { showToast(e.message); }
}

function ruleEditor(r) {
    r = r || {};
    const content = `
        <div style="display:grid;grid-template-columns:1fr 1fr;gap:12px;">
            <label>行为标识（小写字母/数字/下划线）<input id="lv-r-event" class="form-input" value="${escapeHtml(r.event || '')}" ${r.id ? 'readonly' : ''} placeholder="如：video_watch"></label>
            <label>规则名称<input id="lv-r-name" class="form-input" value="${escapeHtml(r.name || '')}"></label>
            <label>单次经验（可负）<input id="lv-r-exp" class="form-input" type="number" value="${r.id ? (r.exp || 0) : 1}"></label>
            <label>每日上限（0=不限）<input id="lv-r-daily" class="form-input" type="number" min="0" value="${r.daily_limit || 0}"></label>
            <label>总量上限（0=不限）<input id="lv-r-total" class="form-input" type="number" min="0" value="${r.total_limit || 0}"></label>
            <label>排序<input id="lv-r-sort" class="form-input" type="number" min="0" value="${r.sort || 0}"></label>
            <label style="display:flex;align-items:center;gap:8px;"><input id="lv-r-status" type="checkbox" ${r.status == null || r.status == 1 ? 'checked' : ''}> 启用</label>
        </div>`;
    const modal = showModal({ title: (r.id ? '编辑规则' : '新增规则'), content,
        footer: '<button class="btn btn-primary" data-modal-ok>保存</button><button class="btn btn-default" data-modal-close>取消</button>' });
    modal.querySelector('[data-modal-ok]').addEventListener('click', async () => {
        try {
            await request('/admin/exp-rule-save', { method: 'POST', body: {
                id: r.id || 0, event: q('lv-r-event').value.trim(), name: q('lv-r-name').value.trim(),
                exp: q('lv-r-exp').value, daily_limit: q('lv-r-daily').value,
                total_limit: q('lv-r-total').value, sort: q('lv-r-sort').value,
                status: q('lv-r-status').checked ? 1 : 0,
            }});
            showToast('已保存'); modal.remove(); loadRules();
        } catch (e) { showToast(e.message); }
    });
}

async function deleteRule(id) {
    if (!await confirmModal('确定删除该经验规则？', { danger: true, okText: '删除' })) return;
    try { await request('/admin/exp-rule-delete', { method: 'POST', body: { id } }); showToast('已删除'); loadRules(); }
    catch (e) { showToast(e.message); }
}

// ---------- 用户等级 ----------
export async function loadUsers(page) {
    const kw = q('lv-user-keyword')?.value || '';
    try {
        const data = await request('/admin/exp-users?page=' + page + '&keyword=' + encodeURIComponent(kw));
        const list = data.list || [];
        q('lv-users-body').innerHTML = list.map(r => `
            <tr>
                <td>${escapeHtml(r.nickname || r.username)} <span style="color:var(--text-muted);">#${r.id}</span></td>
                <td><strong>Lv.${r.level}</strong></td>
                <td>${r.exp}</td><td>${r.points}</td><td>${r.balance}</td><td>VIP${r.vip_level}</td>
                <td>${r.level_locked ? '已锁定' : '正常'}</td>
                <td>
                    <button class="btn btn-default" data-action="lv-user-set" data-id="${r.id}" data-level="${r.level}">调级</button>
                    <button class="btn btn-default" data-action="lv-user-lock" data-id="${r.id}" data-locked="${r.level_locked}">${r.level_locked ? '解锁' : '锁定'}</button>
                </td>
            </tr>`).join('') || '<tr><td colspan="8" style="text-align:center;color:var(--text-muted);">暂无用户</td></tr>';
        renderPagination('lv-users-pagination', data.pagination, loadUsers);
    } catch (e) { showToast(e.message); }
}

function setUserLevel(userId, cur) {
    // 只允许调到已配置等级：调到无配置的 Lv7~100 会被读时现算立刻逐级掉回来，
    // 表现就是「调级没生效」。
    const configured = (window.__lvLevels || []).map(x => Number(x.level)).filter(n => n > 0);
    const maxLevel = configured.length ? Math.max(...configured) : Number(cur) || 1;
    const content = `<div style="display:grid;gap:12px;">
        <label>目标等级（1-${maxLevel}）<input id="lv-u-level" class="form-input" type="number" min="1" max="${maxLevel}" value="${cur}"></label>
        <label>备注<input id="lv-u-remark" class="form-input" placeholder="调整原因"></label>
        <div style="font-size:12px;color:var(--text-muted);line-height:1.6;">等级与资源实时挂钩；若该用户资源不达标，仍在保护期内保持手动等级，保护期结束后按配置回落。</div>
    </div>`;
    const modal = showModal({ title: '调整用户等级', content,
        footer: '<button class="btn btn-primary" data-modal-ok>确定</button><button class="btn btn-default" data-modal-close>取消</button>' });
    modal.querySelector('[data-modal-ok]').addEventListener('click', async () => {
        try {
            await request('/admin/exp-level-set', { method: 'POST', body: {
                user_id: userId, level: q('lv-u-level').value, remark: q('lv-u-remark').value }});
            showToast('已调整'); modal.remove(); loadUsers(1);
        } catch (e) { showToast(e.message); }
    });
}

async function toggleLock(userId, locked) {
    try {
        await request('/admin/exp-lock', { method: 'POST', body: { user_id: userId, locked: locked ? 0 : 1 } });
        showToast(locked ? '已解锁' : '已锁定'); loadUsers(1);
    } catch (e) { showToast(e.message); }
}

// ---------- 经验流水 ----------
export async function loadLogs(page) {
    const ev = q('lv-log-event')?.value || '';
    const uid = q('lv-log-user')?.value || '';
    try {
        const data = await request('/admin/exp-logs?page=' + page + '&event=' + encodeURIComponent(ev) + '&user_id=' + encodeURIComponent(uid));
        const list = data.list || [];
        q('lv-logs-body').innerHTML = list.map(r => `
            <tr>
                <td>${escapeHtml(r.nickname || r.username || '')} #${r.user_id}</td>
                <td><code>${escapeHtml(r.event)}</code></td>
                <td style="color:${r.delta >= 0 ? 'var(--success, #2e7d32)' : 'var(--danger, #c62828)'};">${r.delta >= 0 ? '+' : ''}${r.delta}</td>
                <td>${r.biz_id || '—'}</td>
                <td>${r.balance_after}</td>
                <td>${escapeHtml(r.remark || '')}</td>
                <td>${r.created_at || ''}</td>
            </tr>`).join('') || '<tr><td colspan="7" style="text-align:center;color:var(--text-muted);">暂无流水</td></tr>';
        renderPagination('lv-logs-pagination', data.pagination, loadLogs);
    } catch (e) { showToast(e.message); }
}

export function loadLevelsPage() { switchTab(currentTab); }

registerActions({
    'lv-tab': (d) => switchTab(d.value),
    'lv-level-edit': (d) => levelEditor(d.id > 0 ? (window.__lvLevels || []).find(x => x.id == d.id) : null),
    'lv-level-delete': (d) => deleteLevel(d.id),
    'lv-defaults-view': () => viewDefaults(),
    'lv-defaults-restore': () => restoreDefaults(),
    'lv-rule-edit': (d) => ruleEditor(d.id > 0 ? (window.__lvRules || []).find(x => x.id == d.id) : null),
    'lv-rule-delete': (d) => deleteRule(d.id),
    'lv-users-load': () => loadUsers(1),
    'lv-user-enter': (d, el, e) => { if (e.key === 'Enter') { e.preventDefault(); loadUsers(1); } },
    'lv-user-set': (d) => setUserLevel(d.id, d.level),
    'lv-user-lock': (d) => toggleLock(d.id, d.locked == 1),
    'lv-logs-load': () => loadLogs(1),
    'lv-log-enter': (d, el, e) => { if (e.key === 'Enter') { e.preventDefault(); loadLogs(1); } },
    'lv-ops-save': () => saveOps(),
    'lv-rebuild': async () => {
        if (!await confirmModal('全量重算会按当前等级配置刷新所有用户等级并写审计日志，确定继续？', { okText: '开始重算' })) return;
        try {
            const res = await request('/admin/exp-rebuild', { method: 'POST', timeout: 300000, body: {} });
            showToast('重算完成：' + (res?.total || 0) + ' 人，变更 ' + (res?.changed || 0) + ' 人');
            switchTab(currentTab);
        } catch (e) { showToast(e.message); }
    },
});
