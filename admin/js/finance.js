// ============================================================
// finance.js — 财务与会员：VIP 订单、钱包流水
// 由 V166 后台拆分脚本从 admin/index.html 切出，内容与源文件逐字节一致
// ============================================================
import { loadPointTasks, loadPointsLogs } from './points.js';
import { API_BASE, bindSensitiveField, escapeHtml, registerActions, request, sensitiveSubmitValue, showToast, token, promptModal, confirmModal } from './core.js';



// ==================== V67 财务 / 会员 ====================
export let financeCurrentTab = 'vip';
export let vipOrdersCurrentPage = 1;
export let walletLogsCurrentPage = 1;
export let pointsLogsCurrentPage = 1;

// V177：本页只保留高频数据面板 vip/recharge/wallet/withdraw/points/export（拉数据）。
// 低频高风险的 pay/ops 配置已拆到独立的「支付与配置」页（finance-config.html）。
const FINANCE_PANELS = ['vip', 'recharge', 'wallet', 'withdraw', 'points', 'export'];
let financeExportAllowFull = false;
let rechargeCurrentPage = 1;

/** 切主标签：显隐面板 + 点亮 Tab；「刷新」按钮只对数据 Tab 有意义 */
export function financeTab(kind) {
    financeCurrentTab = kind;
    FINANCE_PANELS.forEach(p => {
        const el = document.getElementById('panel-finance-' + p);
        if (el) el.classList.toggle('hidden', p !== kind);
    });
    document.querySelectorAll('[data-action="finance-tab"]').forEach(el => {
        el.classList.toggle('active', el.dataset.value === kind);
    });
    const refreshBtn = document.getElementById('finance-refresh-btn');
    if (refreshBtn) refreshBtn.classList.toggle('hidden', kind === 'export');
}

// 「支付与配置」独立页的两个子 Tab（面板 id 前缀 panel-fconfig-*，与本页 panel-finance-* 区分）
const FCONFIG_PANELS = ['pay', 'ops'];
export function fconfigTab(kind) {
    if (!FCONFIG_PANELS.includes(kind)) kind = 'pay';
    FCONFIG_PANELS.forEach(p => {
        const el = document.getElementById('panel-fconfig-' + p);
        if (el) el.classList.toggle('hidden', p !== kind);
    });
    document.querySelectorAll('#page-finance-config [data-action="fconfig-tab"]').forEach(el => {
        el.classList.toggle('active', el.dataset.value === kind);
    });
}

/** 「支付与配置」页入口：只回填配置表单，不拉任何流水数据 */
export function loadFinanceConfig() {
    fconfigTab('pay');
    loadPayConfig();
}

// B2 委托化：财务 Tab 切换（data-action="finance-tab" data-value="vip|wallet|points|pay|ops"）
registerActions({
    'finance-tab': (d) => financeTab(d.value),
    'fconfig-tab': (d) => fconfigTab(d.value),
});

// ==================== 支付配置面板（V176 自系统设置页迁入）====================
// 背景：V176 把会员定价 / 在线充值 / 支付参数面板从「系统设置」页迁到本页 pay Tab，
// 但加载与保存逻辑没有跟着迁——旧 saveSettings 读取本页不存在的系统设置元素直接
// TypeError，导致两侧保存按钮全部失效。这里补上独立的回填与提交。
// GET /admin/settings 对未提交字段不做覆盖（按提交键遍历白名单），部分提交安全。

const PAY_TEXT_KEYS = [
    'vip_price_1', 'vip_price_2', 'vip_price_3', 'point_rate',
    'circle_subscribe_days', 'circle_expire_remind_days',
    'wxpay_appid', 'wxpay_mchid', 'wxpay_serial_no', 'wxpay_api_v3_key', 'wxpay_private_key',
    'alipay_appid', 'alipay_private_key', 'alipay_public_key',
];
const PAY_BOOL_KEYS = ['pay_enabled', 'pay_wxpay_enabled', 'pay_alipay_enabled', 'circle_sub_auto_cleanup', 'finance_export_allow_full'];
// 仅这三个支付字段是密钥：掩码保留 + 显式清空；其它文本字段仍允许空串清空。
const PAY_SENSITIVE_KEYS = ['wxpay_api_v3_key', 'wxpay_private_key', 'alipay_private_key'];
let financeSensitiveKeys = PAY_SENSITIVE_KEYS;
// V115：内容付费直接支付策略，走独立接口（与充值凭证同页，避免混入站点通用设置白名单）
const CP_DIRECT_KEYS = [
    'contentpay_direct_enabled', 'contentpay_iap_enabled',
    'contentpay_order_timeout_min', 'contentpay_iap_shared_secret', 'contentpay_iap_sandbox',
];
// V116：提现策略走独立接口（金额在后端按元→分换算，界面只填元）
const WITHDRAW_TEXT_KEYS = [
    'contentpay_withdraw_fee_rate', 'contentpay_withdraw_min_cents',
    'contentpay_withdraw_daily_limit_cents',
];
const WITHDRAW_BOOL_KEYS = ['contentpay_withdraw_realname_required', 'contentpay_withdraw_tax_voucher_required'];
const WITHDRAW_CHANNEL_KEY = 'contentpay_withdraw_channel';
// V117 打款通道配置（复用收款凭证，这里只存开关与微信转账场景ID）
const WITHDRAW_CHANNEL_BOOL_KEYS = ['contentpay_withdraw_wxpay_enabled', 'contentpay_withdraw_alipay_enabled'];
const WITHDRAW_CHANNEL_TEXT_KEYS = ['contentpay_withdraw_wxpay_scene_id', 'contentpay_withdraw_alipay_identity_type'];

async function loadDirectPayConfig() {
    try {
        const data = await request('/admin/content-pay/direct-settings');
        CP_DIRECT_KEYS.forEach(k => {
            const el = document.getElementById('cp-direct-' + k);
            if (!el) return;
            if (el.type === 'checkbox') el.checked = String(data[k] || '0') === '1';
            else el.value = String(data[k] || '');
        });
    } catch (e) { showToast(e.message); }
}

async function saveDirectPayConfig() {
    const body = {};
    CP_DIRECT_KEYS.forEach(k => {
        const el = document.getElementById('cp-direct-' + k);
        if (el) body[k] = el.type === 'checkbox' ? (el.checked ? '1' : '0') : el.value.trim();
    });
    await request('/admin/content-pay/direct-settings', { method: 'POST', body });
}

async function loadWithdrawConfig() {
    try {
        const data = await request('/admin/content-pay/withdraw-settings');
        WITHDRAW_TEXT_KEYS.forEach(k => {
            const el = document.getElementById('wd-' + k);
            if (!el) return;
            let v = String(data[k] ?? '');
            // 金额键后端存分，界面填元
            if (k === 'contentpay_withdraw_min_cents' || k === 'contentpay_withdraw_daily_limit_cents') {
                v = (Number(v || 0) / 100).toFixed(2);
            }
            el.value = v;
        });
        WITHDRAW_BOOL_KEYS.forEach(k => {
            const el = document.getElementById('wd-' + k);
            if (el) el.checked = String(data[k] || '0') === '1';
        });
        const ch = document.getElementById('wd-' + WITHDRAW_CHANNEL_KEY);
        if (ch) ch.value = String(data[WITHDRAW_CHANNEL_KEY] || 'manual');
        WITHDRAW_CHANNEL_BOOL_KEYS.forEach(k => {
            const el = document.getElementById('wd-' + k);
            if (el) el.checked = String(data[k] || '0') === '1';
        });
        WITHDRAW_CHANNEL_TEXT_KEYS.forEach(k => {
            const el = document.getElementById('wd-' + k);
            if (el) el.value = String(data[k] || (k.endsWith('identity_type') ? 'ALIPAY_LOGON_ID' : ''));
        });
        renderWithdrawChannelStatus(data.channels || []);
    } catch (e) { showToast(e.message); }
}

function renderWithdrawChannelStatus(channels) {
    const box = document.getElementById('withdraw-channel-status');
    if (!box) return;
    box.innerHTML = channels.map(c => {
        const mark = c.ready ? '<span style="color:#2e7d32;">● 就绪</span>' : '<span style="color:#c62828;">○ 未就绪</span>';
        const miss = c.ready ? '' : '（' + (c.missing || []).join('、') + '）';
        return `${escapeHtml(c.label)}：${mark}${escapeHtml(miss)}`;
    }).join('　·　');
}

async function saveWithdrawConfig() {
    const body = {};
    WITHDRAW_TEXT_KEYS.forEach(k => {
        const el = document.getElementById('wd-' + k);
        if (el) body[k] = el.value.trim();
    });
    WITHDRAW_BOOL_KEYS.forEach(k => {
        const el = document.getElementById('wd-' + k);
        if (el) body[k] = el.checked ? '1' : '0';
    });
    const ch = document.getElementById('wd-' + WITHDRAW_CHANNEL_KEY);
    if (ch) body[WITHDRAW_CHANNEL_KEY] = ch.value;
    WITHDRAW_CHANNEL_BOOL_KEYS.forEach(k => {
        const el = document.getElementById('wd-' + k);
        if (el) body[k] = el.checked ? '1' : '0';
    });
    WITHDRAW_CHANNEL_TEXT_KEYS.forEach(k => {
        const el = document.getElementById('wd-' + k);
        if (el) body[k] = el.value.trim();
    });
    const res = await request('/admin/content-pay/withdraw-settings', { method: 'POST', body });
    if (res && res.channels) renderWithdrawChannelStatus(res.channels);
}

export async function loadPayConfig() {
    try {
        const data = await request('/admin/settings');
        financeSensitiveKeys = Array.isArray(data._sensitive_keys)
            ? PAY_TEXT_KEYS.filter(k => data._sensitive_keys.includes(k))
            : PAY_SENSITIVE_KEYS;
        PAY_TEXT_KEYS.forEach(k => {
            const el = document.getElementById('setting-' + k);
            const v = data[k] || '';
            if (!el) return;
            el.value = String(v);
            if (financeSensitiveKeys.includes(k)) bindSensitiveField(el, k);
        });
        PAY_BOOL_KEYS.forEach(k => {
            const el = document.getElementById('setting-' + k);
            if (el) el.checked = (data[k] == '1');
        });
    } catch(e) { showToast(e.message); }
    await loadDirectPayConfig();
    await loadWithdrawConfig();
}

export async function savePayConfig() {
    try {
        const body = {};
        PAY_TEXT_KEYS.forEach(k => {
            const el = document.getElementById('setting-' + k);
            if (!el) return;
            const v = String(el.value).trim();
            if (financeSensitiveKeys.includes(k)) {
                const safe = sensitiveSubmitValue(el, k);
                if (safe === undefined) delete body[k];
                else body[k] = safe;
                return;
            }
            body[k] = v;
        });
        PAY_BOOL_KEYS.forEach(k => {
            const el = document.getElementById('setting-' + k);
            if (el) body[k] = el.checked ? '1' : '0';
        });
        await request('/admin/settings', { method: 'PUT', body });
        await saveDirectPayConfig();
        await saveWithdrawConfig();
        showToast('保存成功');
    } catch(e) { showToast(e.message); }
}

export async function loadFinance(resetPage) {
    if (financeCurrentTab === 'recharge') {
        if (resetPage) rechargeCurrentPage = 1;
        await loadRechargeOrders();
        return;
    }
    if (financeCurrentTab === 'wallet') {
        if (resetPage) walletLogsCurrentPage = 1;
        await loadWalletLogs();
        return;
    }
    if (financeCurrentTab === 'withdraw') {
        if (resetPage) withdrawCurrentPage = 1;
        await loadWithdrawals();
        return;
    }
    if (financeCurrentTab === 'points') {
        if (resetPage) pointsLogsCurrentPage = 1;
        await loadPointTasks();
        await loadPointsLogs();
        return;
    }
    if (financeCurrentTab === 'export') {
        await loadFinanceExportMeta();
        return;
    }
    if (resetPage) vipOrdersCurrentPage = 1;
    await loadVipOrders();
}

/** P1：在线充值订单（微信/支付宝直充），独立于会员订单 */
export async function loadRechargeOrders() {
    const status = document.getElementById('recharge-status')?.value || '';
    const method = document.getElementById('recharge-method')?.value || '';
    const params = new URLSearchParams({ page: rechargeCurrentPage, limit: 20 });
    if (status) params.set('status', status);
    if (method) params.set('method', method);
    try {
        const data = await request('/admin/recharge-orders?' + params.toString());
        const list = data.list || [];
        const statusText = { pending: '待支付', paid: '已支付', closed: '已关闭' };
        const methodText = { wxpay: '微信支付', alipay: '支付宝', balance: '余额' };
        document.getElementById('recharge-orders-table').innerHTML = list.map(r => `
            <tr>
                <td data-label="订单号">${escapeHtml(r.order_no || '')}</td>
                <td data-label="用户">${escapeHtml(r.nickname || r.user_username || ('ID:' + r.user_id))}</td>
                <td data-label="金额">¥${Number(r.amount || 0).toFixed(2)}</td>
                <td data-label="方式">${methodText[r.method] || escapeHtml(r.method || '-')}</td>
                <td data-label="状态">${statusText[r.status] || escapeHtml(r.status || '-')}</td>
                <td data-label="商户单号">${escapeHtml(r.trade_no || '-')}</td>
                <td data-label="支付时间">${escapeHtml(r.paid_at || '-')}</td>
                <td data-label="下单时间">${escapeHtml(r.created_at || '')}</td>
            </tr>`).join('') || '<tr><td colspan="8" style="text-align:center;color:var(--text-muted);">暂无充值订单</td></tr>';
        const total = Number(data.total || 0);
        const pages = Math.max(1, Math.ceil(total / 20));
        const host = document.getElementById('recharge-pagination');
        if (host) {
            host.innerHTML = `共 ${total} 条 · 第 ${rechargeCurrentPage}/${pages} 页
                <span>
                    <button class="btn btn-default" ${rechargeCurrentPage <= 1 ? 'disabled' : ''} data-action="finance-page" data-kind="recharge" data-page="${rechargeCurrentPage - 1}">上一页</button>
                    <button class="btn btn-default" ${rechargeCurrentPage >= pages ? 'disabled' : ''} data-action="finance-page" data-kind="recharge" data-page="${rechargeCurrentPage + 1}">下一页</button>
                </span>`;
        }
    } catch (e) { showToast(e.message); }
}

export async function loadVipOrders() {
    try {
        const data = await request('/admin/vip-orders?page=' + vipOrdersCurrentPage + '&limit=20');
        const list = data.list || [];
        const lvText = { 1: '月度', 2: '季度', 3: '年度' };
        document.getElementById('vip-orders-table').innerHTML = list.map(o => `
            <tr>
                <td data-label="ID">${o.id}</td>
                <td data-label="用户">${escapeHtml(o.nickname || o.username || ('ID:' + o.user_id))}</td>
                <td data-label="等级">Lv${o.level} ${lvText[o.level] || ''}</td>
                <td data-label="天数">${o.days}</td>
                <td data-label="金额">¥${o.amount}</td>
                <td data-label="订单号">${escapeHtml(o.order_no || '')}</td>
                <td data-label="生效">${o.started_at || '-'}</td>
                <td data-label="到期">${o.expire_at || '-'}</td>
                <td data-label="下单时间">${o.created_at || ''}</td>
            </tr>`).join('') || '<tr><td colspan="9" style="text-align:center;color:var(--text-muted);">暂无会员订单</td></tr>';
        renderFinancePagination(data.pagination, 'vip');
    } catch(e) { showToast(e.message); }
}

export async function loadWalletLogs() {
    const type = document.getElementById('wallet-log-type')?.value || '';
    const keyword = (document.getElementById('wallet-keyword')?.value || '').trim();
    const params = new URLSearchParams({ page: walletLogsCurrentPage, limit: 20 });
    if (type) params.set('type', type);
    if (keyword) params.set('keyword', keyword);
    try {
        const data = await request('/admin/wallet-logs?' + params.toString());
        const list = data.list || [];
        const typeText = { recharge: '充值', consume: '消费', adjust: '后台调整', refund: '退款', income: '收入' };
        document.getElementById('wallet-logs-table').innerHTML = list.map(w => `
            <tr>
                <td data-label="ID">${w.id}</td>
                <td data-label="用户">${escapeHtml(w.nickname || w.username || ('ID:' + w.user_id))}</td>
                <td data-label="变动" style="color:${w.amount >= 0 ? '#2e9e5b' : '#d93025'};font-weight:600;">${w.amount >= 0 ? '+' : ''}${w.amount}</td>
                <td data-label="类型">${typeText[w.type] || w.type}</td>
                <td data-label="业务">${w.biz_type}${w.biz_id ? '#' + w.biz_id : ''}</td>
                <td data-label="变动后余额">${w.balance_after}</td>
                <td data-label="备注" data-full>${escapeHtml(w.remark || '-')}</td>
                <td data-label="时间">${w.created_at || ''}</td>
            </tr>`).join('') || '<tr><td colspan="8" style="text-align:center;color:var(--text-muted);">暂无流水</td></tr>';
        renderFinancePagination(data.pagination, 'wallet');
    } catch(e) { showToast(e.message); }
}

// ==================== V116 提现审核 ====================
let withdrawCurrentPage = 1;
let withdrawPaidId = 0; // 打款登记弹窗当前提现单 ID

const WD_STATUS_TEXT = {
    pending: '待审核', approving: '待打款', paying: '打款中', paid: '已打款',
    failed: '失败', cancelled: '已撤销', rejected: '已驳回'
};

export async function loadWithdrawals() {
    const status = document.getElementById('withdraw-status')?.value || '';
    const keyword = (document.getElementById('withdraw-keyword')?.value || '').trim();
    const params = new URLSearchParams({ page: withdrawCurrentPage, limit: 20 });
    if (status) params.set('status', status);
    if (keyword) params.set('keyword', keyword);
    try {
        const data = await request('/admin/content-pay/withdrawals?' + params.toString());
        const list = data.list || [];
        const rows = list.map(w => {
            const canApprove = w.status === 'pending';
            const canPay = w.status === 'approving' || w.status === 'paying' || w.status === 'pending';
            const canReject = w.status === 'pending' || w.status === 'approving';
            let actions = '';
            if (canApprove) actions += `<button class="btn btn-default" data-action="wd-audit" data-id="${w.id}" data-op="approve">通过</button> `;
            // 在线通道：发起真实转账；手动通道：保留原来的「登记打款」留痕入口
            if (canPay && w.pay_channel && w.pay_channel !== 'manual') {
                actions += `<button class="btn btn-primary" data-action="wd-channel-pay" data-id="${w.id}">通道打款</button> `;
            }
            if (canPay) actions += `<button class="btn btn-default" data-action="wd-open-paid" data-id="${w.id}" data-no="${escapeHtml(w.request_no)}" data-amount="${escapeHtml(w.actual)}">手动登记</button> `;
            if (w.out_bill_no && w.status !== 'paid' && w.pay_channel !== 'manual') {
                actions += `<button class="btn btn-default" data-action="wd-channel-sync" data-id="${w.id}">同步状态</button> `;
            }
            if (canReject) actions += `<button class="btn btn-default" data-action="wd-reject" data-id="${w.id}" data-op="reject">驳回</button>`;
            const rn = w.realname || {};
            const rnText = rn.verified ? `${escapeHtml(rn.name || '已实名')}${rn.id_card ? ' · ' + escapeHtml(rn.id_card) : ''}` : '<span style="color:var(--text-muted);">未实名</span>';
            const acct = w.pay_account || {};
            const acctText = acct.account_masked ? escapeHtml(String(acct.bank || '') + ' ' + String(acct.account_masked)) : '-';
            return `<tr>
                <td data-label="ID">${w.id}</td>
                <td data-label="提现单号">${escapeHtml(w.request_no)}</td>
                <td data-label="作者">${escapeHtml(w.nickname || w.username || ('ID:' + w.user_id))}<br><span style="font-size:11px;color:var(--text-muted);">${acctText}</span></td>
                <td data-label="申请额">¥${w.amount}</td>
                <td data-label="费率/手续费">${w.fee_rate}% / ¥${w.fee}</td>
                <td data-label="到账">¥${w.actual}</td>
                <td data-label="通道">${escapeHtml(w.pay_channel)}</td>
                <td data-label="实名快照">${rnText}</td>
                <td data-label="状态">${WD_STATUS_TEXT[w.status] || w.status}${w.channel_status ? '<br><span style="font-size:11px;color:var(--text-muted);">通道：' + escapeHtml(w.channel_status) + '</span>' : ''}${w.out_bill_no ? '<br><span style="font-size:11px;color:var(--text-muted);">' + escapeHtml(w.out_bill_no) + '</span>' : ''}</td>
                <td data-label="申请时间">${w.created_at || ''}</td>
                <td data-label="操作">${actions || '-'}</td>
            </tr>`;
        }).join('') || '<tr><td colspan="11" style="text-align:center;color:var(--text-muted);">暂无提现申请</td></tr>';
        const box = document.getElementById('withdraw-rows-table');
        if (box) box.innerHTML = rows;
        const total = Number(data.total || 0);
        const pages = Math.max(1, Math.ceil(total / 20));
        const pager = document.getElementById('withdraw-pagination');
        if (pager) {
            pager.innerHTML = `共 ${total} 条 · 第 ${withdrawCurrentPage}/${pages} 页
                <span>
                    <button class="btn btn-default" ${withdrawCurrentPage <= 1 ? 'disabled' : ''} data-action="wd-page" data-page="${withdrawCurrentPage - 1}">上一页</button>
                    <button class="btn btn-default" ${withdrawCurrentPage >= pages ? 'disabled' : ''} data-action="wd-page" data-page="${withdrawCurrentPage + 1}">下一页</button>
                </span>`;
        }
    } catch (e) { showToast(e.message); }
}

function openPaidModal(id, no, amount) {
    withdrawPaidId = id;
    const hint = document.getElementById('withdraw-paid-hint');
    if (hint) hint.textContent = `提现单 ${no} · 预计到账 ¥${amount}。请先在打款通道完成真实转账，再在此登记结果。`;
    const modal = document.getElementById('withdraw-paid-modal');
    if (modal) modal.classList.remove('hidden');
}

function closePaidModal() {
    withdrawPaidId = 0;
    const modal = document.getElementById('withdraw-paid-modal');
    if (modal) modal.classList.add('hidden');
}

async function confirmPaid() {
    if (!withdrawPaidId) return;
    const yuan = (v) => Math.round((Number(v || 0)) * 100);
    const body = {
        id: withdrawPaidId,
        action: 'mark-paid',
        out_bill_no: (document.getElementById('withdraw-out-bill-no')?.value || '').trim(),
        tax_gross_cents: yuan(document.getElementById('withdraw-tax-gross')?.value),
        tax_withheld_cents: yuan(document.getElementById('withdraw-tax-withheld')?.value),
        tax_net_cents: yuan(document.getElementById('withdraw-tax-net')?.value),
        voucher_no: (document.getElementById('withdraw-voucher-no')?.value || '').trim(),
        tax_reported: document.getElementById('withdraw-tax-reported')?.checked ? 1 : 0,
    };
    try {
        await request('/admin/content-pay/withdraw-audit', { method: 'POST', body });
        closePaidModal();
        showToast('已登记打款');
        await loadWithdrawals();
    } catch (e) { showToast(e.message); }
}

async function doWithdrawAudit(id, action) {
    const reason = action === 'reject'
        ? ((await promptModal('驳回理由（必填，留痕给作者）：', '', { title: '驳回提现', okText: '确认驳回' })) || '').trim()
        : '';
    if (action === 'reject' && !reason.trim()) return;
    try {
        await request('/admin/content-pay/withdraw-audit', {
            method: 'POST',
            body: { id, action, reason },
        });
        showToast(action === 'approve' ? '已通过，等待打款' : '已驳回并退回余额');
        await loadWithdrawals();
    } catch (e) { showToast(e.message); }
}

/** 在线通道打款：发起真实转账成功后才推进资金，失败只留痕 */
async function doChannelPay(id) {
    if (!await confirmModal('确认向支付通道发起真实打款？请先在商户平台核对收款账户与场景配置。', { title: '通道打款确认', okText: '确认打款', danger: true })) return;
    const taxNet = ((await promptModal('税后实际打款额（元，留空=按扣除手续费后的到账额）：', '', { title: '税后打款额' })) || '').trim();
    const body = {
        id, action: 'channel-pay',
        tax_net_cents: taxNet === '' ? 0 : Math.round(Number(taxNet) * 100),
    };
    try {
        const res = await request('/admin/content-pay/withdraw-audit', { method: 'POST', body });
        showToast(res && res.pending ? '已提交通道，请稍后点「同步状态」' : '通道打款已完成');
        await loadWithdrawals();
    } catch (e) { showToast(e.message); }
}

/** 查单确认通道侧结果，成功才 markPaid */
async function syncChannelStatus(id) {
    try {
        const res = await request('/admin/content-pay/withdraw-audit', {
            method: 'POST', body: { id, action: 'channel-sync' },
        });
        showToast(res && res.synced ? '通道已确认到账，打款完成' : '已同步，通道尚未确认到账');
        await loadWithdrawals();
    } catch (e) { showToast(e.message); }
}

export function renderFinancePagination(pager, kind) {
    const box = document.getElementById(
        kind === 'vip' ? 'finance-pagination' : (kind === 'wallet' ? 'wallet-logs-pagination' : 'points-logs-pagination')
    );
    if (!box || !pager) { return; }
    box.innerHTML = `第 ${pager.total} 条 · 第 ${pager.page}/${pager.pages} 页
        <span>
            <button class="btn btn-default" ${pager.page <= 1 ? 'disabled' : ''} data-action="finance-page" data-kind="${kind}" data-page="${pager.page - 1}">上一页</button>
            <button class="btn btn-default" ${pager.page >= pager.pages ? 'disabled' : ''} data-action="finance-page" data-kind="${kind}" data-page="${pager.page + 1}">下一页</button>
        </span>`;
}

export function financeGoPage(kind, page) {
    if (page < 1) return;
    if (kind === 'vip') vipOrdersCurrentPage = page;
    else if (kind === 'recharge') rechargeCurrentPage = page;
    else if (kind === 'wallet') walletLogsCurrentPage = page;
    else if (kind === 'withdraw') withdrawCurrentPage = page;
    else pointsLogsCurrentPage = page;
    loadFinance(false);
}

// V118 全站财务导出：加载类型清单与权限开关，window.open 触发流式下载
export async function loadFinanceExportMeta() {
    try {
        const data = await request('/admin/content-pay/finance-export-meta');
        const sel = document.getElementById('fe-type');
        if (sel) {
            const types = data.types || {};
            sel.innerHTML = Object.keys(types).map(k => '<option value="' + k + '">' + escapeHtml(types[k]) + '</option>').join('');
        }
        financeExportAllowFull = !!data.allow_full;
        const chk = document.getElementById('fe-sensitive');
        if (chk) {
            chk.disabled = !financeExportAllowFull;
            chk.checked = false;
        }
        const note = document.getElementById('fe-note');
        if (note) note.textContent = financeExportAllowFull
            ? '本站已开启完整敏感字段导出权限，请按当地法规使用。'
            : '默认脱敏导出；完整字段需在「支付配置」开启权限。';
        const start = document.getElementById('fe-start');
        const end = document.getElementById('fe-end');
        if (start && !start.value) {
            const d = new Date(); d.setDate(d.getDate() - 30);
            start.value = d.toISOString().slice(0, 10);
        }
        if (end && !end.value) end.value = new Date().toISOString().slice(0, 10);
    } catch (e) { showToast(e.message); }
}

export function doFinanceExport() {
    const q = new URLSearchParams();
    const g = id => (document.getElementById(id) || {}).value || '';
    q.set('type', g('fe-type') || 'recharge');
    q.set('format', g('fe-format') || 'csv');
    q.set('start_date', g('fe-start'));
    q.set('end_date', g('fe-end'));
    q.set('user_id', g('fe-uid') || '0');
    q.set('phone', g('fe-phone'));
    q.set('status', g('fe-status'));
    q.set('channel', g('fe-channel'));
    const chk = document.getElementById('fe-sensitive');
    q.set('sensitive', (financeExportAllowFull && chk && chk.checked) ? 'full' : 'masked');
    q.set('token', token || '');
    window.open(API_BASE + '/admin/content-pay/finance-export?' + q.toString(), '_blank');
    showToast('正在生成导出文件…');
}

// B4a 委托化：财务分页（VIP 订单 / 钱包流水 / 积分流水共用）
registerActions({
    'finance-page': (d) => financeGoPage(d.kind, +d.page),
    // B4b 委托化：静态刷新 / 搜索（data-refresh="1" 时重置页码）
    'load-finance': (d) => loadFinance(d.refresh === '1'),
    // B6 委托化：钱包/积分搜索回车（原 onkeydown 直调，等价 loadFinance(true)）
    'enter-finance': (d, el, e) => { if (e.key === 'Enter') loadFinance(true); },
    // 支付配置面板（pay Tab）：保存 + 手动刷新回填
    'save-pay-settings': () => savePayConfig(),
    'load-pay-config': () => loadPayConfig(),
    // V116 提现审核
    'load-withdraws': () => { withdrawCurrentPage = 1; loadWithdrawals(); },
    'enter-withdraws': (d, el, e) => { if (e.key === 'Enter') { withdrawCurrentPage = 1; loadWithdrawals(); } },
    'wd-page': (d) => { withdrawCurrentPage = +d.page; loadWithdrawals(); },
    'wd-audit': (d) => doWithdrawAudit(+d.id, d.op),
    'wd-reject': (d) => doWithdrawAudit(+d.id, d.op),
    'wd-open-paid': (d) => openPaidModal(+d.id, d.no, d.amount),
    'wd-channel-pay': (d) => doChannelPay(+d.id),
    'wd-channel-sync': (d) => syncChannelStatus(+d.id),
    'close-withdraw-modal': () => closePaidModal(),
    'confirm-withdraw-paid': () => confirmPaid(),
    // V118 全站财务导出
    'do-finance-export': () => doFinanceExport(),
});