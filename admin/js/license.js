// ============================================================
// license.js — 授权管理
// 由 V166 后台拆分脚本从 admin/index.html 切出，内容与源文件逐字节一致
// ============================================================
import { escapeHtml, registerActions, request, requestBlob, showToast, confirmModal } from './core.js';



// ============ 授权管理 ============
export function licenseSwitchTab(tab) {
    // 切换 Tab：隐藏所有面板 → 显示目标面板 → 更新按钮 active 状态
    document.querySelectorAll('#page-license [id^="license-tab-"]').forEach(el => el.classList.add('hidden'));
    document.getElementById('license-tab-' + tab).classList.remove('hidden');
    document.querySelectorAll('#page-license .setting-tab').forEach(el => el.classList.remove('active'));
    const activeBtn = document.querySelector('#page-license .setting-tab[data-tab="license-' + tab + '"]');
    if (activeBtn) activeBtn.classList.add('active');
    // 合同历史：首次切入时懒加载一次（其余靠「查询」按钮刷新）
    if (tab === 'contracts') loadLicenseContracts();
}

// B2 委托化：授权 Tab 切换（data-action="license-switch-tab"，data-tab 值带 license- 前缀需剥离）
registerActions({
    'license-switch-tab': (d) => licenseSwitchTab(String(d.tab).replace(/^license-/, '')),
    // B4b 委托化：静态激活 / 刷新 / 重算哈希 / 停用 / 远程测试 / 同步吊销清单 / 保存验签配置
    'license-activate': () => licenseActivate(),
    'load-license-status': () => loadLicenseStatus(),
    'license-refresh-hashes': () => licenseRefreshHashes(),
    'license-deactivate': () => licenseDeactivate(),
    'license-test-remote': () => licenseTestRemote(),
    'do-license-sync-revoked': () => doLicenseSyncRevoked(),
    'license-save-settings': () => licenseSaveSettings(),
    // B6 委托化：验签模式切换（原 onchange 直调）
    'toggle-license-verify-mode': () => toggleLicenseVerifyMode(),
    // V107 合同签署
    'license-contract-cancel': () => licenseContractClose(),
    'license-contract-clear-sign': () => _contractResetSign(),
    'license-contract-submit': () => licenseContractSubmit(),
    // 合同历史 + 签名预览
    'license-load-contracts': () => loadLicenseContracts(),
    'license-load-contracts-all': () => loadLicenseContracts(true),
    'license-sync-contract': (d) => licenseSyncContract(d.no),
    'license-view-signature': (d) => licenseViewSignature(d.no),
    'license-signature-close': () => licenseSignatureClose(),
});

// 签署表单变化 → 更新提交按钮可用态（事件委托，禁内联）
document.addEventListener('input', (e) => {
    if (!e.target?.id) return;
    if (['license-contract-signer'].includes(e.target.id)) _contractUpdateSubmit();
});
document.addEventListener('change', (e) => {
    if (e.target?.id === 'license-contract-agree') _contractUpdateSubmit();
});

// P1-2 懒加载：upgrade-form 元素在 page-upgrade 片段内（不在本页），顶层绑定会因
// 片段未挂载而静默跳过（且行为依赖访问顺序）。改为导出函数，由 upgrade 页入口调用。
export function bindUpgradeFormGuard() {
    document.getElementById('upgrade-form')?.addEventListener('submit', (e) => e.preventDefault());
}
export async function loadLicensePage() {
    await loadLicenseStatus();
    await loadLicenseSettings();
}

export function renderLicenseMatrix(data) {
    const tbody = document.getElementById('license-matrix-table');
    const box0 = document.getElementById('license-usage-box');
    // 授权系统已关闭时，所有限制都不生效，直接说明，避免对照表误导
    if (data.status && data.status.enabled === false) {
        tbody.innerHTML = '<tr><td colspan="3" style="text-align:center;color:var(--text-muted);">授权系统已关闭，当前站点无任何功能限制</td></tr>';
        box0.innerHTML = '';
        return;
    }
    const list = data.feature_matrix || [];
    if (!list.length) {
        tbody.innerHTML = '<tr><td colspan="3" style="text-align:center;color:var(--text-muted);">暂无数据</td></tr>';
        return;
    }
    // 说明：额度与开放范围均由授权策略决定，后台不可自行调整，
    // 因此对照表只保留「功能 / 已授权 / 未授权（试用）」三列，不做任何可改列的展示。
    tbody.innerHTML = list.map(f => {
        const trialTxt = f.trial || '';
        const closed = /^不可用|^不开放/.test(trialTxt);
        const color = closed ? 'var(--danger)' : 'var(--warn)';
        return `<tr>
            <td data-label="功能">${escapeHtml(f.name)}</td>
            <td data-label="已授权" style="color:var(--primary);">${f.authorized}</td>
            <td data-label="未授权（试用）" style="color:${color};">${trialTxt}${f.daily ? ' <span style="color:var(--text-muted);">（每日重置）</span>' : ''}</td>
        </tr>`;
    }).join('');

    const u = data.usage || {};
    const box = document.getElementById('license-usage-box');
    box.innerHTML = '当前站点用量：用户 <b>' + (u.users || 0) + '</b> 个 · 动态 <b>' + (u.posts || 0) +
        '</b> 条（今日新增 ' + (u.today_posts || 0) + '）· 私信 <b>' + (u.today_messages || 0) +
        '</b> 条（今日）· 会话 <b>' + (u.conversations || 0) + '</b> 个' +
        (u.today_ai !== undefined ? ' · AI 辅助 <b>' + (u.today_ai || 0) + '</b> 次（今日）' : '');
}

export function renderLicenseStatus(status) {
    const box = document.getElementById('license-status-content');
    if (!status.enabled) {
        box.innerHTML = `
            <div style="text-align:center;padding:20px;">
                <div style="margin-bottom:12px;color:var(--warn);"><i data-icon="alert" data-ico-class="ico-xl"></i></div>
                <div style="font-size:18px;font-weight:600;color:var(--warn);margin-bottom:8px;">授权系统未启用</div>
                <div style="color:var(--text-secondary);font-size:14px;line-height:1.7;">当前站点不受任何授权限制，所有功能无限制使用。<br>是否受限只由授权码决定：在下方填入授权码并点「立即激活」，即可按授权范围生效。</div>
            </div>
        `;
        document.getElementById('btn-license-deactivate').style.display = 'none';
        return;
    }

    // 授权类型显示
    const typeLabels = {
        disabled: '已关闭',
        unauthorized: '未授权',
        trial: '试用版',
        personal: '个人版',
        business: '商业版',
        enterprise: '企业版',
        expired: '已过期',
        revoked: '授权已吊销',
        inactive: '授权未激活',
        domain_mismatch: '域名不匹配',
        integrity_failed: '文件篡改检测'
    };
    const typeColors = {
        disabled: '#8c8c8c',
        unauthorized: 'var(--danger)',
        trial: 'var(--warn)',
        personal: 'var(--info)',
        business: '#722ed1',
        enterprise: 'var(--primary)',
        expired: 'var(--danger)',
        revoked: '#a8071a',
        inactive: '#873800',
        domain_mismatch: 'var(--danger)',
        integrity_failed: 'var(--danger)'
    };
    const typeLabel = typeLabels[status.type] || status.type;
    const typeColor = typeColors[status.type] || 'var(--text)';
    const authorizedBadge = status.authorized
        ? '<span class="badge badge-success" style="padding:4px 12px;font-size:13px;">已授权</span>'
        : '<span class="badge badge-danger" style="padding:4px 12px;font-size:13px;">未授权</span>';

    // 状态细节：标签 + 内容同行，多条细节平铺并用竖线分隔；
    // 内容过长时允许自动换行，避免长文件列表把状态卡撑破。
    const detailItems = [];
    // 细节行允许在窄屏/长内容时换行（如文件完整性校验失败会列出多个文件路径），
    // 强制 nowrap 会让这一整行撑破 .card 并横向溢出浏览器窗口。
    const detailRow = (label, html) => detailItems.push(
        `<div style="font-size:14px;overflow-wrap:anywhere;"><span style="color:var(--text-muted);font-size:13px;margin-right:6px;">${label}</span>${html}</div>`
    );

    // 客户信息
    if (status.customer_name || status.customer_email) {
        const parts = [];
        if (status.customer_name) parts.push('名称：' + escapeHtml(status.customer_name));
        if (status.customer_email) parts.push('邮箱：' + escapeHtml(status.customer_email));
        detailRow('客户信息', parts.join(' &nbsp;|&nbsp; '));
    }

    // 过期时间
    if (status.expires_at) {
        const expireColor = status.expired ? 'var(--danger)' : 'var(--success)';
        detailRow('有效期', `<span style="color:${expireColor};">${status.expired ? '已过期：' : '到期时间：'}${status.expires_at}</span>`);
    } else if (status.authorized) {
        detailRow('有效期', '<span style="color:var(--success);">永久授权</span>');
    }

    // 域名绑定
    if (status.domain) {
        const domainStatus = status.domain_ok
            ? '<span style="color:var(--success);">域名匹配</span>'
            : '<span style="color:var(--danger);">域名不匹配（当前：' + escapeHtml(status.current_domain || '') + '）</span>';
        detailRow('域名绑定', '授权域名 <code style="background:var(--surface-2);padding:2px 6px;border-radius:3px;">' + escapeHtml(status.domain) + '</code> ' + domainStatus);
    }

    // 资源限制
    if (status.authorized && (status.max_users !== null || status.max_posts !== null)) {
        const lim = [];
        lim.push(status.max_users !== null
            ? '最大用户数：<strong>' + status.max_users + '</strong>'
            : '最大用户数：<span style="color:var(--success);">不限</span>');
        lim.push(status.max_posts !== null
            ? '最大动态数：<strong>' + status.max_posts + '</strong>'
            : '最大动态数：<span style="color:var(--success);">不限</span>');
        detailRow('资源限制', lim.join(' &nbsp;|&nbsp; '));
    }

    // 文件完整性
    if (!status.integrity_ok) {
        // 后端 integrity_issues 每项形如 {file:'xxx', issue:'文件哈希不匹配（可能被篡改）'}
        // 直接 escapeHtml(对象) 会渲染成 [object Object]，这里统一取字段
        const issuesList = (status.integrity_issues || []).map(f => {
            const txt = (f && typeof f === 'object') ? (f.file + '：' + (f.issue || '文件校验异常')) : String(f || '');
            return `<code class="license-issue-chip">${escapeHtml(txt)}</code>`;
        }).join(' ');
        detailRow('文件完整性校验失败', `<span style="color:var(--danger);">${issuesList}</span>`);
    }

    // 功能列表
    if (status.authorized && status.features && status.features.length > 0) {
        const featureLabels = {
            '*': '全部模块',
            ai: 'AI 智能辅助',
            scheduled: '定时发布',
            dataops: '数据运维（导出·统计·插件·升级）',
            circles: '圈子',
            shop: '商城',
            points: '积分',
            finance: '财务会员',
            activities: '活动',
            realname: '实名认证',
            badges: '徽章',
            moderation: '内容治理'
        };
        const featuresText = status.features.map(f => featureLabels[f] || f).join('、');
        detailRow('已授权功能', `<span style="color:var(--success);">${featuresText}</span>`);
    }

    // 不再单独输出「未授权版本限制」：额度上限与当前用量都已在下方「授权 / 未授权 功能对照」及用量行完整展示，
    // 状态卡重复列一遍只会让同一组数字出现两次，这里只保留授权状态本身。

    box.innerHTML = `
        <div style="display:flex;justify-content:space-between;align-items:baseline;flex-wrap:wrap;gap:6px 12px;margin-bottom:10px;">
            <div style="display:flex;align-items:baseline;flex-wrap:wrap;gap:8px;">
                <span style="font-size:20px;font-weight:600;color:${typeColor};">${typeLabel}</span>
                ${authorizedBadge}
            </div>
            <div style="font-size:12px;color:var(--text-muted);">
                ${status.license_key ? '授权码：<code style="background:var(--surface-2);padding:2px 6px;border-radius:3px;">' + escapeHtml(status.license_key.substring(0, 16) + '...') + '</code>' : '尚未激活授权码'}
            </div>
        </div>
        ${detailItems.length
            ? '<div class="license-detail">' + detailItems.map(t => '<div>' + t + '</div>').join('<span class="license-detail-sep">|</span>') + '</div>'
            : ''}
    `;

    document.getElementById('btn-license-deactivate').style.display = status.license_key ? '' : 'none';
}

export async function loadLicenseStatus() {
    try {
        const data = await request('/admin/license');
        // 合并后端返回的各部分数据，供渲染使用
        const status = Object.assign({}, data.status || {});
        status.current_domain = data.current_domain || '';
        // 未授权限制信息：来自 resource_limit
        if (data.resource_limit) {
            if (!status.authorized) {
                // 额度上限与当前用量不在这里展示（下方对照表 + 用量行已覆盖），只取字段备用
            }
            status.current_users = data.resource_limit.users;
            status.current_posts = data.resource_limit.posts;
        }
        renderLicenseStatus(status);
        renderLicenseMatrix(data);
    } catch(e) { showToast(e.message); }
}

export async function loadLicenseSettings() {
    try {
        const data = await request('/admin/license');
        const s = data.settings || {};
        // 说明：授权「总开关 / 完整性校验开关 / 绑定域名 / 未授权横幅」已从后台移除——
        // 买授权 = 全功能可用，没买 = 限制版，能不能用只由授权码决定，站点不该有开关能改它。
        // 这里只回填「验签配置」（公钥、远程验签地址），那部分是技术项，见进阶 tab。
        // 公钥后端原样返回完整 PEM，可直接回填，保存不会破坏已存储的值。
        const verifyMode = s.license_verify_mode || 'local';
        document.getElementById('license-setting-verify_mode').value = verifyMode;
        document.getElementById('license-setting-public_key').value = s.license_public_key || '';
        document.getElementById('license-setting-remote_url').value = s.license_remote_url || '';
        document.getElementById('license-setting-remote_pubkey').value = s.license_remote_pubkey || '';
        document.getElementById('license-setting-remote_timeout').value = s.license_remote_timeout ?? '8';
        document.getElementById('license-setting-remote_ssl_verify').checked = s.license_remote_ssl_verify !== '0';
        toggleLicenseVerifyMode(verifyMode);

        // 展示最近一次远程错误（如果有）
        if (data.status && typeof data.status.remote_last_error === 'string' && data.status.remote_last_error !== '') {
            document.getElementById('license-remote-last-error').classList.remove('hidden');
            document.getElementById('license-remote-last-error-body').textContent = data.status.remote_last_error;
        } else {
            document.getElementById('license-remote-last-error').classList.add('hidden');
        }
    } catch(e) { showToast(e.message); }
}

export async function doLicenseSyncRevoked() {
    const box = document.getElementById('license-revoked-sync-result');
    // 元素缺失时不再中断（旧版在 try 之前裸访问 .classList，按钮点了毫无反应）
    if (!box) { showToast('页面片段缺少结果显示区，请刷新后台重试'); return; }
    const hint = document.getElementById('license-revoked-hint');
    box.classList.remove('hidden');
    box.textContent = '正在同步…';
    if (hint) hint.textContent = '';
    try {
        const r = await request('/admin/license/sync-revoked', {method:'POST'});
        const lines = [];
        lines.push('同步完成，清单共 ' + (r.count || 0) + ' 条');
        if (r.synced_at) lines.push('同步时间：' + new Date(r.synced_at * 1000).toLocaleString());
        lines.push('当前授权：' + (r.authorized ? '有效（' + (r.type || '') + '）' : '无效（' + (r.type || '') + (r.revoked_reason ? '，原因：' + r.revoked_reason : '') + '）'));
        box.textContent = lines.join('\n');
        if (hint) hint.textContent = '已同步 ' + (r.count || 0) + ' 条';
    } catch(e) {
        box.textContent = '同步失败：' + e.message;
        if (hint) hint.textContent = '';
    }
}

export function toggleLicenseVerifyMode(mode) {
    mode = mode || document.getElementById('license-setting-verify_mode').value;
    const remoteBox = document.getElementById('license-remote-settings');
    if (mode === 'remote') {
        remoteBox.classList.remove('hidden');
    } else {
        remoteBox.classList.add('hidden');
    }
}

// ============ V107：授权电子合同（手写签名 + 签署激活） ============
let _contractCtx = null;          // 签名 canvas 上下文
let _contractPreview = null;      // 当前预览数据
let _contractHasInk = false;      // 是否有有效笔画
let _contractSignType = 'mouse';  // 输入方式 touch/pen/mouse
let _contractDrawing = false;

/** 合同模板关键条款（含全部【特别注意】，与合同条款文本一致） */
const LICENSE_CONTRACT_NOTICES = [
    { id: '2.7', title: '按现状交付 / 自担运维', text: '授权标的按现状交付，甲方不担保适配或效果；部署、配置、测试、运维、数据备份均由乙方自行负责。' },
    { id: '5.4', title: '品牌不授权', text: '「我圈 / woquan」品牌名、Logo 与文档不属于授权范围，乙方须以自有品牌运营。' },
    { id: '6', title: '禁止转让 / 转授权', text: '授权为非独占、不可转让、不可转授权，乙方不得转售、出租、再分发或绕过授权校验。' },
    { id: '8.2', title: '甲方责任边界', text: '甲方仅提供软件工具，不参与乙方运营；除故意或重大过失外，不对乙方运营行为负责。' },
    { id: '8.4', title: '责任上限与间接损失排除', text: '甲方不对间接损失、可得利益、数据损失、第三方索赔负责，累计赔偿不超过本次实付授权费。' },
    { id: '8.6', title: '乙方赔偿义务', text: '乙方违约致甲方向第三方赔偿、被处罚或被索赔的，应全额赔偿甲方损失及律师费等维权支出。' },
    { id: '9.3', title: '违约通知与补救前置', text: '乙方主张甲方违约须先书面通知并给予 15 日补救期，未经该程序不得主张赔偿或解除。' },
    { id: '11.2', title: '管辖地', text: '争议协商不成，由甲方所在地有管辖权的人民法院管辖。' },
    { id: '11.4', title: '维权费用自担', text: '乙方向甲方主张权利的费用由其自行承担，甲方不承担乙方律师费、诉讼费（生效裁判另有确定除外）。' },
    { id: '12.3', title: '证据效力边界', text: '手写签名图像 + 勾选 + 验真码构成证据链，但不是司法鉴定级电子签名，不宣称可靠电子签名全部要件。' },
];

/** 档位标准价表（与后端 ContractService::TIER_PRICES 一致） */
const LICENSE_TIERS = [
    { type: 'trial', name: '试用版', price: '免费' },
    { type: 'personal', name: '个人版', price: '¥299 / 永久' },
    { type: 'business', name: '商业版', price: '¥1999 / 年' },
    { type: 'enterprise', name: '企业版', price: '面议' },
];

function _contractResetSign() {
    _contractHasInk = false;
    const canvas = document.getElementById('license-sign-canvas');
    if (!canvas || !_contractCtx) return;
    _contractCtx.clearRect(0, 0, canvas.width, canvas.height);
    const ph = document.getElementById('license-sign-placeholder');
    if (ph) ph.classList.remove('hidden');
    const st = document.getElementById('license-sign-status');
    if (st) { st.textContent = '未签名'; st.style.color = 'var(--danger)'; }
    _contractUpdateSubmit();
}

function _contractInitCanvas() {
    const canvas = document.getElementById('license-sign-canvas');
    if (!canvas) return;
    // 裸全局引用：审计器禁止 window.X 白名单外调用，devicePixelRatio 是浏览器全局
    const dpr = devicePixelRatio || 1;
    const rect = canvas.getBoundingClientRect();
    const w = Math.max(320, rect.width || 600);
    const h = 180;
    canvas.width = Math.round(w * dpr);
    canvas.height = Math.round(h * dpr);
    canvas.style.height = h + 'px';
    _contractCtx = canvas.getContext('2d');
    _contractCtx.scale(dpr, dpr);
    _contractCtx.lineWidth = 2.4;
    _contractCtx.lineCap = 'round';
    _contractCtx.lineJoin = 'round';
    _contractCtx.strokeStyle = '#1a1a1a';
    _contractCtx.fillStyle = '#1a1a1a';

    // 统一 Pointer Events：触屏手指/触控笔 + PC 鼠标
    const pos = (e) => {
        const r = canvas.getBoundingClientRect();
        return { x: e.clientX - r.left, y: e.clientY - r.top };
    };
    canvas.addEventListener('pointerdown', (e) => {
        e.preventDefault();
        _contractDrawing = true;
        _contractSignType = (e.pointerType === 'touch') ? 'touch' : (e.pointerType === 'pen') ? 'pen' : 'mouse';
        const p = pos(e);
        _contractCtx.beginPath();
        _contractCtx.moveTo(p.x, p.y);
        _contractCtx.lineTo(p.x + 0.1, p.y + 0.1);
        _contractCtx.stroke();
        _contractHasInk = true;
        const ph = document.getElementById('license-sign-placeholder');
        if (ph) ph.classList.add('hidden');
        const st = document.getElementById('license-sign-status');
        if (st) { st.textContent = '已签名'; st.style.color = 'var(--success)'; }
        _contractUpdateSubmit();
        try { canvas.setPointerCapture(e.pointerId); } catch (_) { /* ignore */ }
    });
    canvas.addEventListener('pointermove', (e) => {
        if (!_contractDrawing) return;
        e.preventDefault();
        const p = pos(e);
        _contractCtx.lineTo(p.x, p.y);
        _contractCtx.stroke();
    });
    const end = (e) => {
        if (!_contractDrawing) return;
        _contractDrawing = false;
        try { canvas.releasePointerCapture(e.pointerId); } catch (_) { /* ignore */ }
    };
    canvas.addEventListener('pointerup', end);
    canvas.addEventListener('pointercancel', end);
    canvas.addEventListener('pointerleave', (e) => { if (_contractDrawing) end(e); });
}

function _contractUpdateSubmit() {
    const btn = document.getElementById('license-contract-submit');
    if (!btn) return;
    const signer = (document.getElementById('license-contract-signer')?.value || '').trim();
    const agreed = document.getElementById('license-contract-agree')?.checked === true;
    btn.disabled = !(_contractHasInk && signer !== '' && agreed);
}

/** 渲染合同摘要 + 条款 + 价表 */
function _contractRender(data) {
    const p = data.payload || {};
    const fmt = (v, fallback) => (v === null || v === undefined || v === '' ? fallback : String(v));
    const summary = document.getElementById('license-contract-summary');
    if (summary) {
        summary.innerHTML = `
            <div class="license-contract-summary-grid">
                <span>乙方：${escapeHtml(fmt(p.customer_name, '未填写'))}</span>
                <span>邮箱：${escapeHtml(fmt(p.customer_email, '未填写'))}</span>
                <span>授权类型：${escapeHtml(fmt(data.body?.tier_name, p.type || '未填写'))}</span>
                <span>绑定域名：${escapeHtml(fmt(p.domain, '不绑定'))}</span>
                <span>期限：${escapeHtml(fmt(p.expires_at, '永久'))}</span>
                <span>最大用户：${escapeHtml(fmt(p.max_users, '不限'))}</span>
                <span>最大动态：${escapeHtml(fmt(p.max_posts, '不限'))}</span>
                <span>费用：${escapeHtml(fmt(data.body?.tier_price, '面议'))}</span>
            </div>`;
    }

    const terms = document.getElementById('license-contract-terms');
    if (terms) {
        // v1.1：后端下发完整合同正文章节 → 渲染全文；老版本/缓存回退到 10 条特别注意摘要。
        const chapters = Array.isArray(data.body?.contract_chapters) ? data.body.contract_chapters : [];
        const intro = `
            <div class="license-contract-intro">
                甲方授予乙方源码软件商业使用许可。合同编号：<code>${escapeHtml(data.contract_no || '')}</code>　模板版本：<code>${escapeHtml(data.template_version || '')}</code>。
                下列条款中标注「特别注意」的部分与乙方有重大利害关系，已加粗并默认展开，请重点阅读。
            </div>`;
        if (chapters.length > 0) {
            const bodyHtml = chapters.map(ch => `
                <div class="license-contract-chapter">
                    <div class="license-chapter-title">${escapeHtml(ch.no)}　${escapeHtml(ch.title || '')}</div>
                    ${(Array.isArray(ch.clauses) ? ch.clauses : []).map(cl => cl.notice
                        ? `<div class="license-notice">
                             <div class="license-notice-title">${escapeHtml(cl.no)}　<span class="license-notice-tag">特别注意</span></div>
                             <div class="license-notice-text">${escapeHtml(cl.text)}</div>
                           </div>`
                        : `<div class="license-clause"><span class="license-clause-no">${escapeHtml(cl.no)}</span>${escapeHtml(cl.text)}</div>`
                    ).join('')}
                </div>`).join('');
            terms.innerHTML = intro + bodyHtml + `
                <div class="license-contract-note">以上为合同完整正文，签署后固化快照不可变更；终端用户不是本合同当事人。</div>`;
        } else {
            const noticesHtml = LICENSE_CONTRACT_NOTICES.map(n => `
                <div class="license-notice">
                    <div class="license-notice-title">${escapeHtml(n.id)}　${escapeHtml(n.title)}　<span class="license-notice-tag">特别注意</span></div>
                    <div class="license-notice-text">${escapeHtml(n.text)}</div>
                </div>`).join('');
            terms.innerHTML = intro + noticesHtml + `
                <div class="license-contract-note">完整条款以本合同正文为准，签署后固化快照不可变更；终端用户不是本合同当事人。</div>`;
        }
    }

    const tbody = document.querySelector('#license-contract-tiers tbody');
    if (tbody) {
        tbody.innerHTML = LICENSE_TIERS.map(t => {
            const active = t.type === (data.body?.purchased_tier || p.type);
            return `<tr class="${active ? 'purchased-tier' : ''}">
                <td>${escapeHtml(t.type)}</td><td>${escapeHtml(t.name)}</td><td>${escapeHtml(t.price)}</td>
                <td>${active ? '<strong style="color:#d32f2f;">★ 本次购买</strong>' : ''}</td></tr>`;
        }).join('');
    }
}

export async function licenseContractOpen(preview) {
    _contractPreview = preview;
    const modal = document.getElementById('license-contract-modal');
    if (!modal) return;
    modal.classList.remove('hidden');
    _contractRender(preview);
    // 预填乙方名称/邮箱
    const p = preview.payload || {};
    const c = document.getElementById('license-contract-customer');
    const e = document.getElementById('license-contract-email');
    if (c && !c.value) c.value = p.customer_name || '';
    if (e && !e.value) e.value = p.customer_email || '';
    _contractResetSign();
    // 弹窗展开后初始化 canvas（此时尺寸可见）
    requestAnimationFrame(() => _contractInitCanvas());
}

export function licenseContractClose() {
    const modal = document.getElementById('license-contract-modal');
    if (modal) modal.classList.add('hidden');
    _contractPreview = null;
}

export async function licenseActivate() {
    // 去除所有空白字符（含换行、Tab、零宽空格），不止 trim 首尾。
    const raw = document.getElementById('license-key-input').value;
    const key = raw.replace(/\s+/g, '');
    if (!key) { showToast('请输入授权码'); return; }
    try {
        // V107：先预览合同 → 弹出签署窗；实际激活在签署提交后执行
        const preview = await request('/admin/license/contract-preview', {method:'POST', body:{license_key: key}});
        await licenseContractOpen(preview);
    } catch(e) {
        // 授权码无效 → 不弹窗，直接报错（合规提示义务）
        showToast(e.message || '授权码无效或无法解析');
    }
}

export async function licenseContractSubmit() {
    const btn = document.getElementById('license-contract-submit');
    if (!btn || btn.disabled) { showToast('请先手写签名、填写姓名并勾选同意'); return; }
    if (!_contractPreview) { showToast('合同预览已失效，请重新激活'); return; }
    const raw = document.getElementById('license-key-input').value;
    const key = raw.replace(/\s+/g, '');
    const canvas = document.getElementById('license-sign-canvas');
    if (!canvas || !_contractHasInk) { showToast('请先在签名区手写签名'); return; }

    btn.disabled = true;
    btn.textContent = '签署中...';
    try {
        // 记录已显著提示条款（甲方举证材料）
        const notices = LICENSE_CONTRACT_NOTICES.map(n => n.id);
        const body = {
            license_key: key,
            signature_data_url: canvas.toDataURL('image/png'),
            signature_input_type: _contractSignType,
            signer_name: (document.getElementById('license-contract-signer')?.value || '').trim(),
            customer_name: (document.getElementById('license-contract-customer')?.value || '').trim(),
            customer_email: (document.getElementById('license-contract-email')?.value || '').trim(),
            paid_amount: (document.getElementById('license-contract-paid')?.value || '').trim(),
            pay_method: (document.getElementById('license-contract-paymethod')?.value || '').trim(),
            pay_voucher: (document.getElementById('license-contract-voucher')?.value || '').trim(),
            viewed_notices: notices,
            notice_expanded: notices,
        };
        const confirm = await request('/admin/license/contract-confirm', {method:'POST', body});
        // 带一次性 token 激活
        const status = await request('/admin/license/activate', {
            method:'POST',
            body:{
                license_key: key,
                contract_no: confirm.contract_no,
                contract_token: confirm.token,
            }
        });
        showToast(confirm.reused ? '已签署，激活完成' : '合同已签署，激活成功');
        renderLicenseStatus(status);
        document.getElementById('license-key-input').value = '';
        licenseContractClose();
    } catch(e) {
        showToast(e.message || '签署/激活失败');
        btn.disabled = false;
        btn.textContent = '签署并激活';
    }
}

export async function licenseDeactivate() {
    if (!await confirmModal('确定要取消当前授权吗？取消后站点将按未授权策略运行。')) return;
    try {
        await request('/admin/license/deactivate', {method:'POST'});
        showToast('授权已取消');
        await loadLicensePage();
    } catch(e) { showToast(e.message); }
}

export async function licenseRefreshHashes() {
    try {
        const data = await request('/admin/license/refresh-hashes', {method:'POST'});
        const count = (data && data.count) ? data.count : 0;
        showToast(`已重新计算 ${count} 个核心文件的哈希值`);
        await loadLicenseStatus();
    } catch(e) { showToast(e.message); }
}

export async function licenseSaveSettings() {
    try {
        // 只提交「验签配置」类字段。
        // 授权总开关 / 完整性校验 / 绑定域名 / 未授权横幅 / 功能白名单 / 试用额度 一律不再提交：
        // 这些属于授权策略与防盗设置，界面已移除，后端也不再接收写入。
        const body = {
            license_verify_mode: document.getElementById('license-setting-verify_mode').value,
            license_remote_url: document.getElementById('license-setting-remote_url').value.trim(),
            license_remote_pubkey: document.getElementById('license-setting-remote_pubkey').value.trim(),
            license_remote_timeout: parseInt(document.getElementById('license-setting-remote_timeout').value) || 8,
            license_remote_ssl_verify: document.getElementById('license-setting-remote_ssl_verify').checked ? '1' : '0',
            license_public_key: document.getElementById('license-setting-public_key').value.trim()
        };
        const r = await request('/admin/license/save-settings', {method:'POST', body: body});
        // 未授权状态下部分受保护项会被后端拒绝，这里提示出来，避免管理员以为保存成功实际没生效
        if (r && Array.isArray(r.blocked) && r.blocked.length) {
            showToast('已保存；以下项未授权不可修改：' + r.blocked.join('、'), 4000);
        } else {
            showToast('验签配置已保存');
        }
        await loadLicensePage();
    } catch(e) { showToast(e.message); }
}

export async function licenseTestRemote() {
    const box = document.getElementById('license-remote-test-result');
    box.classList.remove('hidden');
    box.textContent = '正在请求...';
    box.style.background = '#e6f7ff';
    box.style.color = '#096dd9';
    box.style.borderLeft = '3px solid #096dd9';
    box.style.border = '1px solid #91d5ff';
    try {
        const body = {
            url: document.getElementById('license-setting-remote_url').value.trim(),
            pubkey: document.getElementById('license-setting-remote_pubkey').value.trim(),
            timeout: parseInt(document.getElementById('license-setting-remote_timeout').value) || 8,
            ssl_verify: document.getElementById('license-setting-remote_ssl_verify').checked ? '1' : '0',
            test_license_key: document.getElementById('license-key-input').value.trim()
        };
        const res = await request('/admin/license/test-remote', {method:'POST', body});
        const latency = (res.latency_ms ?? 0).toFixed(0);
        if (res.ok) {
            box.style.background = '#f6ffed';
            box.style.color = '#389e0d';
            box.style.borderLeft = '3px solid #389e0d';
            box.style.border = '1px solid #b7eb8f';
            let html = `<strong>远程服务器连接成功</strong>（延迟 ${latency} ms）\n`;
            if (res.licensed) {
                html += `• 测试授权码验证：<span style="color:#389e0d;">合法授权</span>\n`;
                if (res.license_info) html += `• 授权信息：${res.license_info}`; // audit-skip: 拼接结果仅由 textContent 渲染，不解析 HTML
            } else {
                html += `• 测试授权码验证：<span style="color:var(--warn);">无效/未填写</span>（原因：${res.reason || '未提供测试授权码'}）\n`; // audit-skip: 同上，textContent 渲染
                html += `  小提示：在上方「激活授权」输入框粘贴授权码，再点测试就能验证真实有效性`;
            }
            box.textContent = html;
        } else {
            box.style.background = '#fff1f0';
            box.style.color = 'var(--danger)';
            box.style.borderLeft = '3px solid var(--danger)';
            box.style.border = '1px solid #ffa39e';
            box.textContent = `远程服务器连接失败（${latency} ms）\n原因：${res.reason || '未知错误'}\n\n诊断：${res.diagnosis || ''}`;
        }
    } catch(e) {
        box.style.background = '#fff1f0';
        box.style.color = 'var(--danger)';
        box.style.borderLeft = '3px solid var(--danger)';
        box.style.border = '1px solid #ffa39e';
        box.textContent = `接口错误：${e.message}`;
    }
}

// ============ 授权合同历史 + 签名预览 ============
export async function loadLicenseContracts(forceAll = false) {
    const tbody = document.getElementById('license-contracts-table');
    if (!tbody) return;
    const keyEl = document.getElementById('license-contract-key');
    const licenseKey = (!forceAll && keyEl) ? keyEl.value.replace(/\s+/g, '') : '';
    const url = '/admin/license/contracts' + (licenseKey ? '?license_key=' + encodeURIComponent(licenseKey) : '');
    tbody.innerHTML = '<tr><td colspan="7" style="text-align:center;color:var(--text-muted);">加载中...</td></tr>';
    try {
        const data = await request(url);
        const list = (data && data.list) ? data.list : [];
        // 后端实际取值：status = draft/effective/void；sync_status = pending/archived。
        // 旧映射只认 signed/active、synced，导致 effective/archived 露出英文原值。
        const statusLabel = (s) => ({ draft: '草稿', signed: '已签署', active: '生效中', effective: '已生效', void: '已作废' }[s] || s || '-');
        const syncLabel = (s) => ({ synced: '已同步', archived: '已同步', pending: '待同步', failed: '同步失败' }[s] || s || '-');
        // 同步状态：所有状态都渲染成可点击按钮，已同步也能再次点击重新推送。
        // 背景：历史归档合同的完整正文此前未落盘到 B 端，需借幂等重推补存；若已同步态是纯文字就无法补登。
        const syncCell = (c) => {
            const st = c.sync_status;
            const done = (st === 'archived' || st === 'synced');
            return '<button class="btn btn-sm btn-default" data-action="license-sync-contract" '
                + 'data-no="' + escapeHtml(c.contract_no || '') + '" '
                + (done ? 'style="color:var(--success);" ' : '')
                + 'title="' + (done ? '已同步，点击可重新推送（补登完整合同正文）' : '点击推送合同到授权中心') + '">'
                + (done ? '✓ ' : '⟳ ') + escapeHtml(syncLabel(st)) + '</button>';
        };
        tbody.innerHTML = list.length ? list.map(c => `
            <tr>
                <td data-label="合同编号"><code>${escapeHtml(c.contract_no || '-')}</code></td>
                <td data-label="客户名称">${escapeHtml(c.customer_name || '-')}</td>
                <td data-label="签署人">${escapeHtml(c.signer_name || '-')}</td>
                <td data-label="签署时间">${escapeHtml(c.signed_at || '-')}</td>
                <td data-label="状态">${escapeHtml(statusLabel(c.status))}</td>
                <td data-label="同步状态">${syncCell(c)}</td>
                <td data-label="操作" data-actions>
                    <button class="btn btn-default" data-action="license-view-signature" data-no="${escapeHtml(c.contract_no || '')}">签名</button>
                </td>
            </tr>`).join('')
            : '<tr><td colspan="7" style="text-align:center;color:var(--text-muted);">暂无合同记录</td></tr>';
    } catch (e) {
        tbody.innerHTML = '<tr><td colspan="7" style="text-align:center;color:var(--danger);">加载失败：' + escapeHtml(e.message) + '</td></tr>';
    }
}

/**
 * 手动重新同步单个合同：点击「待同步 / 已同步」按钮均可触发（幂等重推），成功后刷新列表。
 */
export async function licenseSyncContract(contractNo) {
    if (!contractNo) { showToast('合同编号缺失'); return; }
    // 找到被点的按钮，进入 loading 态防重复点击
    const escNo = (window.CSS && CSS.escape) ? CSS.escape(contractNo) : contractNo;
    const btn = document.querySelector(
        '#license-contracts-table [data-action="license-sync-contract"][data-no="' + escNo + '"]'
    );
    if (btn && btn.disabled) return;
    const original = btn ? btn.innerHTML : '';
    if (btn) { btn.disabled = true; btn.textContent = '同步中...'; }
    try {
        await request('/admin/license/contract-sync', {
            method: 'POST',
            body: { contract_no: contractNo },
        });
        showToast('同步成功，合同已归档');
        await loadLicenseContracts();
    } catch (e) {
        showToast(e.message || '同步失败，请检查远程地址/验签公钥配置');
        if (btn) { btn.disabled = false; btn.innerHTML = original; }
    }
}

let _signatureObjectUrl = '';
export async function licenseViewSignature(contractNo) {
    const modal = document.getElementById('license-signature-modal');
    const body = document.getElementById('license-signature-body');
    const noEl = document.getElementById('license-signature-no');
    if (!modal || !body) return;
    if (!contractNo) { showToast('合同编号缺失'); return; }
    if (noEl) noEl.textContent = '· ' + contractNo;
    body.innerHTML = '加载中...';
    modal.classList.remove('hidden');
    // 释放上一次的 objectURL，避免内存泄漏
    if (_signatureObjectUrl) { URL.revokeObjectURL(_signatureObjectUrl); _signatureObjectUrl = ''; }
    try {
        const blob = await requestBlob('/admin/license/contract-signature?contract_no=' + encodeURIComponent(contractNo));
        _signatureObjectUrl = URL.createObjectURL(blob);
        body.innerHTML = `<img src="${_signatureObjectUrl}" alt="手写签名" style="max-width:100%;max-height:60vh;background:#fff;border:1px solid var(--border);">`;
    } catch (e) {
        body.innerHTML = '<span style="color:var(--danger);">' + escapeHtml(e.message) + '</span>';
    }
}

export function licenseSignatureClose() {
    const modal = document.getElementById('license-signature-modal');
    if (modal) modal.classList.add('hidden');
    if (_signatureObjectUrl) { URL.revokeObjectURL(_signatureObjectUrl); _signatureObjectUrl = ''; }
}