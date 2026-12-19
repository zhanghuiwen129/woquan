// ============================================================
// content-pay.js — 内容付费管理（定价 / 专栏 / 订单），V97
// 三个表单统一复用 core.js 的通用弹窗；商品列表读 /admin/content-pay/products。
// ============================================================
import { closeModal, escapeHtml, openModal, registerActions, request, showToast, promptModal } from './core.js';

const PANELS = ['product', 'column', 'orders', 'refunds', 'grant', 'notices'];
let currentTab = 'product';
let orderStatus = '';
let orderPage = 1;
let refundStatus = '';
let refundPage = 1;
let productsCache = [];
let columnsCache = [];

function esc(v) { return escapeHtml(v == null ? '' : String(v)); }
function val(id) { const el = document.getElementById(id); return el ? el.value : ''; }

export function contentPayTab(kind) {
    currentTab = kind;
    document.querySelectorAll('.admin-modal.active').forEach(m => closeModal(m));
    PANELS.forEach(p => {
        const el = document.getElementById('panel-content-pay-' + p);
        if (el) el.classList.toggle('hidden', p !== kind);
    });
    document.querySelectorAll('[data-action="content-pay-tab"]').forEach(el => {
        el.classList.toggle('active', el.dataset.value === kind);
    });
    if (kind === 'notices') loadNotices();
}

/** 页面加载入口（由 nav-ui 的 pageLoaders 调用） */
export function loadContentPay() {
    contentPayTab('product');
    return loadContentPayData();
}

export async function loadContentPayData(refresh = false) {
    if (refresh) { orderPage = 1; refundPage = 1; }
    const statusSel = document.getElementById('cp-order-status');
    if (statusSel) orderStatus = statusSel.value || '';
    const refundSel = document.getElementById('cp-refund-status');
    if (refundSel) refundStatus = refundSel.value || '';
    try {
        await Promise.all([loadProductList(), loadColumns(), loadOrders(), loadRefunds(), loadCpSettings()]);
    } catch (e) {
        showToast(e.message || '加载失败');
    }
}

/** V112：收益规则（抽成 / 可退期 / 结算留存） */
async function loadCpSettings() {
    try {
        const cfg = await request('/admin/content-pay/settings');
        if (!cfg) return;
        const set = (id, v) => { const el = document.getElementById(id); if (el) el.value = v; };
        set('cp-commission', cfg.commission_rate);
        set('cp-refund-days', cfg.refund_window_days);
        set('cp-reserve-rate', cfg.reserve_rate);
        const rf = cfg.refund || {};
        set('cp-allow-no-reason', rf.allow_no_reason ? '1' : '0');
        set('cp-notice-required', rf.notice_required ? '1' : '0');
        set('cp-refund-fee-rate', rf.fee_rate || 0);
        set('cp-refund-fee-bearer', rf.fee_bearer || 'reader');
        const note = document.getElementById('cp-settings-note');
        if (note) note.textContent = cfg.notice || '';
    } catch (e) {
        // 规则读取失败不阻断定价/订单列表
    }
}

async function loadProductList() {
    const tbody = document.getElementById('cp-products-table');
    if (!tbody) return;
    const data = await request('/admin/content-pay/products');
    const list = (data && data.list) || [];
    productsCache = list;
    tbody.innerHTML = list.length ? list.map(p => {
        const id = esc(p.id);
        const kind = esc(p.product_type === 'column' ? '专栏' : '单篇');
        const target = esc(p.target_id);
        const title = esc(p.target_title || '-');
        const type = esc(p.post_type);
        const price = esc(Number(p.price).toFixed(2));
        const ratio = esc(p.preview_ratio);
        const days = esc(p.valid_days || '-');
        const status = Number(p.status) === 1 ? '上架' : '下架';
        const sold = esc(p.sold_count || 0);
        const row = '<tr><td>' + id + '</td><td>' + kind + '</td><td>' + target + '</td><td>' + title
            + '</td><td>' + type + '</td><td>¥' + price + '</td><td>' + ratio + '%</td><td>' + days
            + '</td><td>' + status + '</td><td>' + sold + '</td><td data-actions>'
            + '<button class="btn btn-default" data-action="cp-edit-product" data-id="' + id + '">编辑</button> '
            + '<button class="btn btn-default" data-action="cp-toggle-product" data-id="' + id + '">' + (Number(p.status) === 1 ? '下架' : '上架') + '</button>'
            + '</td></tr>';
        return row;
    }).join('') : '<tr><td colspan="11" style="color:var(--text-muted,#888);">暂无已定价商品，点右上角「新增定价」开始配置。</td></tr>';
}

function openProductModal(p) {
    const modal = document.getElementById('cp-product-modal');
    if (!modal) return;
    const editing = !!p;
    document.getElementById('cp-product-title').textContent = editing ? '编辑定价' : '新增定价';
    const typeEl = document.getElementById('cp-product-type');
    const targetEl = document.getElementById('cp-target-id');
    typeEl.value = p ? p.product_type : 'post';
    targetEl.value = p ? p.target_id : '';
    // 唯一键由 (product_type,target_id) 决定，编辑时只读，避免改成另一条商品
    typeEl.disabled = editing;
    targetEl.readOnly = editing;
    document.getElementById('cp-post-type').value = p ? p.post_type : 'normal';
    document.getElementById('cp-price').value = p ? p.price : '';
    document.getElementById('cp-ratio').value = p ? p.preview_ratio : 30;
    document.getElementById('cp-valid-days').value = p ? p.valid_days : 0;
    modal.dataset.key = editing ? p.product_type + ':' + p.target_id : '';
    openModal(modal);
}

async function loadColumns() {
    const tbody = document.getElementById('cp-columns-table');
    if (!tbody) return;
    const data = await request('/admin/content-pay/columns');
    const list = (data && data.list) || [];
    columnsCache = list;
    tbody.innerHTML = list.length ? list.map(c => {
        const id = esc(c.id);
        const title = esc(c.title);
        const owner = esc(c.owner_id);
        const days = esc(c.valid_days);
        const count = esc(c.item_count);
        const status = Number(c.status) === 1 ? '上架' : '下架';
        return '<tr><td>' + id + '</td><td>' + title + '</td><td>' + owner + '</td><td>' + days
            + '天</td><td>' + count + '</td><td>' + status + '</td><td data-actions>'
            + '<button class="btn btn-default" data-action="cp-edit-column" data-id="' + id + '">编辑</button></td></tr>';
    }).join('') : '<tr><td colspan="7" style="color:var(--text-muted,#888);">暂无专栏</td></tr>';
}

function openColumnModal(c) {
    const modal = document.getElementById('cp-column-modal');
    if (!modal) return;
    document.getElementById('cp-column-title').textContent = c ? '编辑专栏' : '新建专栏';
    document.getElementById('cp-col-title').value = c ? c.title : '';
    document.getElementById('cp-col-owner').value = c ? c.owner_id : '';
    document.getElementById('cp-col-days').value = c ? c.valid_days : 365;
    modal.dataset.id = c ? c.id : '';
    openModal(modal);
}

function productBodyFromForm(modal) {
    const key = modal.dataset.key || '';
    const sep = key.indexOf(':');
    return {
        product_type: sep > 0 ? key.slice(0, sep) : val('cp-product-type'),
        target_id: parseInt(sep > 0 ? key.slice(sep + 1) : val('cp-target-id'), 10) || 0,
        post_type: val('cp-post-type') || 'normal',
        price: parseFloat(val('cp-price')) || 0,
        preview_ratio: parseInt(val('cp-ratio'), 10) || 0,
        valid_days: parseInt(val('cp-valid-days'), 10) || 0,
        status: 1,
    };
}

async function loadOrders() {
    const tbody = document.getElementById('cp-orders-table');
    if (!tbody) return;
    const qs = 'status=' + encodeURIComponent(orderStatus) + '&page=' + orderPage + '&limit=20';
    const data = await request('/admin/content-pay/orders?' + qs);
    const list = (data && data.list) || [];
    tbody.innerHTML = list.length ? list.map(o =>
        '<tr><td>' + esc(o.id) + '</td><td>' + esc(o.user_id) + '</td>'
        + '<td>' + esc(o.product_type === 'column' ? '专栏' : '单篇') + '</td><td>' + esc(o.target_id) + '</td>'
        + '<td>¥' + esc(Number(o.amount).toFixed(2)) + '</td><td>' + esc(o.points_used) + '</td>'
        + '<td>¥' + esc(Number(o.pay_amount).toFixed(2)) + '</td><td>' + esc(o.status) + '</td>'
        + '<td>' + esc(o.order_no) + '</td><td>' + esc(o.created_at) + '</td></tr>'
    ).join('') : '<tr><td colspan="10" style="color:var(--text-muted,#888);">暂无订单</td></tr>';
    renderCpPagination(data);
}

function renderCpPagination(data) {
    const host = document.getElementById('cp-orders-pagination');
    if (!host) return;
    const total = (data && data.total) || 0;
    const pages = Math.max(1, Math.ceil(total / 20));
    host.innerHTML = '<span>共 ' + total + ' 条 · 第 ' + orderPage + '/' + pages + ' 页</span>'
        + '<span><button class="btn" data-action="cp-order-page" data-page="' + Math.max(1, orderPage - 1) + '"' + (orderPage <= 1 ? ' disabled' : '') + '>上一页</button> '
        + '<button class="btn" data-action="cp-order-page" data-page="' + Math.min(pages, orderPage + 1) + '"' + (orderPage >= pages ? ' disabled' : '') + '>下一页</button></span>';
}

/** V113：退款审核列表 */
async function loadRefunds() {
    const tbody = document.getElementById('cp-refunds-table');
    if (!tbody) return;
    const qs = 'status=' + encodeURIComponent(refundStatus) + '&page=' + refundPage + '&limit=20';
    const data = await request('/admin/content-pay/refunds?' + qs);
    const list = (data && data.list) || [];
    const label = { apply: '待审核', approved: '已同意', rejected: '已驳回', refunded: '已退款', failed: '失败转人工' };
    tbody.innerHTML = list.length ? list.map(r =>
        '<tr><td>' + esc(r.id) + '</td><td>' + esc(r.refund_no) + '</td><td>' + esc(r.order_no)
        + '</td><td>' + esc(r.user_id) + '</td><td>' + esc(r.type === 'manual' ? '人工有理由' : '无理由')
        + '</td><td>¥' + esc(r.amount) + '</td><td>' + esc(r.reason || r.audit_reason || '-')
        + '</td><td>' + esc(label[r.status] || r.status) + '</td><td>' + esc(r.created_at || '')
        + '</td><td data-actions>' + (r.status === 'apply'
            ? '<button class="btn btn-primary" data-action="cp-refund-audit" data-id="' + esc(r.id) + '" data-do="approve">同意退款</button> '
              + '<button class="btn btn-default" data-action="cp-refund-audit" data-id="' + esc(r.id) + '" data-do="reject">驳回</button>'
            : '—') + '</td></tr>'
    ).join('') : '<tr><td colspan="10" style="color:var(--text-muted,#888);">暂无退款单</td></tr>';
    renderRefundPagination(data);
}

function renderRefundPagination(data) {
    const host = document.getElementById('cp-refunds-pagination');
    if (!host) return;
    const total = (data && data.total) || 0;
    const pages = Math.max(1, Math.ceil(total / 20));
    host.innerHTML = '<span>共 ' + total + ' 条 · 第 ' + refundPage + '/' + pages + ' 页</span>'
        + '<span><button class="btn" data-action="cp-refund-page" data-page="' + Math.max(1, refundPage - 1) + '"' + (refundPage <= 1 ? ' disabled' : '') + '>上一页</button> '
        + '<button class="btn" data-action="cp-refund-page" data-page="' + Math.min(pages, refundPage + 1) + '"' + (refundPage >= pages ? ' disabled' : '') + '>下一页</button></span>';
}

/** P1：支付回调对账（按订单号查 content_pay_notices） */
export async function loadNotices() {
    const host = document.getElementById('cp-notices-table');
    if (!host) return;
    const orderNo = (document.getElementById('cp-notice-order')?.value || '').trim();
    if (!orderNo) { host.innerHTML = '<tr><td colspan="6" style="color:var(--text-muted,#888);">请输入订单号后查询。</td></tr>'; return; }
    try {
        const data = await request('/admin/content-pay/notices?order_no=' + encodeURIComponent(orderNo) + '&limit=100');
        const list = (data && data.list) || [];
        host.innerHTML = list.map(n => {
            const amount = (Number(n.amount_fen || 0) / 100).toFixed(2);
            const ok = String(n.result || '').toLowerCase() === 'success';
            return '<tr><td>' + esc(n.channel || '-') + '</td><td>' + esc(n.trade_no || '-') + '</td><td>¥' + amount
                + '</td><td style="color:' + (ok ? 'var(--success,#2e7d32)' : 'var(--danger,#c62828)') + ';">' + esc(n.result || '-')
                + '</td><td style="font-family:monospace;font-size:12px;">' + esc(n.payload_hash || '-') + '</td><td>' + esc(n.created_at || '') + '</td></tr>';
        }).join('') || '<tr><td colspan="6" style="color:var(--text-muted,#888);">该订单暂无回调记录。</td></tr>';
    } catch (e) {
        host.innerHTML = '<tr><td colspan="6" style="color:var(--danger,#c62828);">查询失败：' + esc(e.message) + '</td></tr>';
    }
}

registerActions({
    'content-pay-tab': (d) => contentPayTab(d.value),
    'load-content-pay': (d) => loadContentPayData(d && d.refresh === '1'),
    // P1：权益赠送（不产生订单、不走资金流）
    'cp-grant': async () => {
        const body = {
            user_id: parseInt(val('cp-grant-uid'), 10) || 0,
            product_type: val('cp-grant-type'),
            target_id: parseInt(val('cp-grant-target'), 10) || 0,
            post_type: val('cp-grant-post-type') || 'normal',
            days: parseInt(val('cp-grant-days'), 10) || 0,
        };
        if (!body.user_id || !body.target_id) { showToast('请填写用户 ID 与目标 ID'); return; }
        try {
            await request('/admin/content-pay/grant', { method: 'POST', body });
            showToast('权益已赠送');
        } catch (e) { showToast(e.message || '赠送失败'); }
    },
    'cp-load-notices': () => loadNotices(),
    'cp-notice-enter': (d, el, e) => { if (e.key === 'Enter') loadNotices(); },
    'cp-save-settings': async () => {
        const body = {
            commission_rate: parseFloat(val('cp-commission')) || 0,
            refund_window_days: parseInt(val('cp-refund-days'), 10) || 0,
            reserve_rate: parseFloat(val('cp-reserve-rate')) || 0,
            allow_no_reason_refund: val('cp-allow-no-reason'),
            refund_notice_required: val('cp-notice-required'),
            refund_fee_rate: parseFloat(val('cp-refund-fee-rate')) || 0,
            refund_fee_bearer: val('cp-refund-fee-bearer'),
        };
        try {
            await request('/admin/content-pay/settings', { method: 'POST', body });
            showToast('收益规则已保存');
            await loadCpSettings();
        } catch (e) { showToast(e.message || '保存失败'); }
    },
    'cp-order-page': (d) => { orderPage = parseInt(d.page, 10) || 1; loadOrders(); },
    'cp-refund-page': (d) => { refundPage = parseInt(d.page, 10) || 1; loadRefunds(); },
    'cp-open-refund-manual': () => openModal(document.getElementById('cp-refund-manual-modal')),
    'cp-refund-manual': async () => {
        const modal = document.getElementById('cp-refund-manual-modal');
        const orderNo = val('cp-refund-order').trim();
        const reason = val('cp-refund-reason').trim();
        if (!orderNo || !reason) { showToast('请填写订单号与退款理由'); return; }
        try {
            await request('/admin/content-pay/refund-manual', { method: 'POST', body: { order_no: orderNo, reason } });
            closeModal(modal);
            showToast('退款成功');
            await Promise.all([loadRefunds(), loadOrders()]);
        } catch (e) { showToast(e.message || '退款失败'); }
    },
    'cp-refund-audit': async (d) => {
        const action = d.do;
        const reason = action === 'reject'
            ? ((await promptModal('请填写驳回理由（留痕，必填）：', '', { title: '驳回退款', okText: '确认驳回' })) || '').trim()
            : ((await promptModal('审核意见（可选）：', '同意退款', { title: '通过退款', okText: '确认通过' })) || '同意退款');
        if (action === 'reject' && !reason.trim()) { showToast('驳回必须填写理由'); return; }
        try {
            await request('/admin/content-pay/refund-audit', {
                method: 'POST', body: { id: parseInt(d.id, 10) || 0, action, reason },
            });
            showToast(action === 'approve' ? '退款已完成' : '已驳回');
            await Promise.all([loadRefunds(), loadOrders()]);
        } catch (e) { showToast(e.message || '操作失败'); }
    },
    'cp-open-product': () => openProductModal(null),
    'cp-edit-product': (d) => {
        const p = productsCache.find(x => String(x.id) === String(d.id));
        if (p) openProductModal(p);
    },
    'cp-toggle-product': async (d) => {
        const p = productsCache.find(x => String(x.id) === String(d.id));
        if (!p) return;
        try {
            await request('/admin/content-pay/product', {
                method: 'POST',
                body: {
                    product_type: p.product_type, target_id: p.target_id, post_type: p.post_type,
                    price: p.price, preview_ratio: p.preview_ratio, valid_days: p.valid_days,
                    status: Number(p.status) === 1 ? 0 : 1,
                },
            });
            showToast('状态已更新');
            await loadProductList();
        } catch (e) { showToast(e.message || '操作失败'); }
    },
    'cp-save-product': async () => {
        const modal = document.getElementById('cp-product-modal');
        const body = productBodyFromForm(modal);
        if (!body.target_id) { showToast('请填写目标 ID'); return; }
        try {
            await request('/admin/content-pay/product', { method: 'POST', body });
            closeModal(modal);
            showToast('定价已保存');
            await loadProductList();
        } catch (e) { showToast(e.message || '保存失败'); }
    },
    'cp-open-column': () => openColumnModal(null),
    'cp-edit-column': (d) => {
        const c = columnsCache.find(x => String(x.id) === String(d.id));
        if (c) openColumnModal(c);
    },
    'cp-save-column': async () => {
        const modal = document.getElementById('cp-column-modal');
        const title = val('cp-col-title').trim();
        if (!title) { showToast('请填写专栏标题'); return; }
        const body = {
            id: parseInt(modal.dataset.id, 10) || 0,
            title,
            owner_id: parseInt(val('cp-col-owner'), 10) || 0,
            valid_days: parseInt(val('cp-col-days'), 10) || 365,
        };
        try {
            await request('/admin/content-pay/column', { method: 'POST', body });
            closeModal(modal);
            showToast('专栏已保存');
            await Promise.all([loadColumns(), loadProductList()]);
        } catch (e) { showToast(e.message || '保存失败'); }
    },
    'cp-open-item': () => openModal(document.getElementById('cp-item-modal')),
    'cp-save-item': async () => {
        const modal = document.getElementById('cp-item-modal');
        const body = {
            column_id: parseInt(val('cp-item-column'), 10) || 0,
            post_id: parseInt(val('cp-item-post'), 10) || 0,
            sort_order: parseInt(val('cp-item-sort'), 10) || 0,
        };
        if (!body.column_id || !body.post_id) { showToast('请填写专栏 ID 和帖子 ID'); return; }
        try {
            await request('/admin/content-pay/item', { method: 'POST', body });
            closeModal(modal);
            showToast('条目已加入');
            await loadColumns();
        } catch (e) { showToast(e.message || '加入失败'); }
    },
});
