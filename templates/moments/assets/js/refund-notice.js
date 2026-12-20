/**
 * V113 内容付费退款条款与「知悉」勾选。
 *
 * 由各主题 app.js 统一 import，所有含付费墙的页面自动生效，不侵入主题 CSS：
 *  - 拉取公开退款政策 /api/content-pay/refund-policy；
 *  - 在付费墙卡片内追加条款说明（部署者可关无理由退款时显示独立勾选位）；
 *  - 暴露 collect()，购买请求把它作为 refund_ack 提交，服务端强校验留痕。
 */
import { API_BASE } from './modules/config.js';

let policy = null;

function normalize(data) {
    if (!data || data.code !== 200 || !data.data) return null;
    return data.data;
}

async function loadPolicy() {
    try {
        const res = await fetch(API_BASE + '/content-pay/refund-policy', { credentials: 'same-origin' });
        policy = normalize(await res.json());
    } catch (e) {
        policy = null;
    }
    render();
}

function render() {
    if (!policy || !policy.notice) return;
    const nodes = document.querySelectorAll('.pay-mask, .paywall-card, .pay-wall, [class*="paywall"]');
    nodes.forEach(host => {
        if (!host || host.dataset.refundNotice === '1') return;
        host.dataset.refundNotice = '1';
        const box = document.createElement('div');
        box.setAttribute('data-refund-notice', '1');
        box.style.cssText = 'font-size:12px;line-height:1.6;color:#6b7280;margin:10px 0 4px;padding:8px 10px;border-radius:6px;background:rgba(127,127,127,.08);';
        const text = document.createElement('div');
        text.textContent = policy.notice;
        box.appendChild(text);
        if (policy.notice_required) {
            const label = document.createElement('label');
            label.style.cssText = 'display:flex;align-items:center;gap:6px;margin-top:6px;cursor:pointer;';
            const input = document.createElement('input');
            input.type = 'checkbox';
            input.setAttribute('data-refund-ack', '1');
            label.appendChild(input);
            label.appendChild(document.createTextNode('我已阅读并知悉上述退款规则'));
            box.appendChild(label);
        }
        const anchor = host.querySelector('.pay-actions, .paywall-actions, .btn-pay, .btn-outline');
        if (anchor && anchor.parentNode) anchor.parentNode.insertBefore(box, anchor);
        else host.appendChild(box);
    });
}

/** 购买请求提交：1=已勾选（或本站点未要求勾选），0=未勾选 */
function collect() {
    if (!policy || !policy.notice_required) return 1;
    const box = document.querySelector('[data-refund-ack]');
    return box && box.checked ? 1 : 0;
}

window.HublogRefundNotice = {
    collect,
    refresh: loadPolicy,
    get policy() { return policy; },
};

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', loadPolicy, { once: true });
} else {
    loadPolicy();
}
