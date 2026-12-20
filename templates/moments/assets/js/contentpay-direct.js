/**
 * V115 内容付费直接支付（六主题共享）。
 *
 * 由各主题 app.js 统一 import。暴露 window.HublogDirectPay.buy(app, opts)：
 *   - 先拉 /content-pay/channels，只有余额时走原 /content-pay/buy，零感知；
 *   - 选微信/支付宝时走 /content-pay/direct-create，网页展示二维码并轮询订单；
 *   - 选 IAP 时返回提示让 App 端接手（App 端有自己的 uni.requestPayment 流程）。
 *
 * 不侵入主题 CSS：弹层与二维码容器全部内联样式。
 * opts: { productType, targetId, onSuccess, onCancel, platform }
 */
import { API_BASE } from './modules/config.js';

let channelsCache = null;

function normalize(data) {
    if (!data || data.code !== 200) return null;
    return data.data;
}

async function request(path, options, app) {
    if (app && typeof app.request === 'function') {
        return await app.request(path, options);
    }
    const res = await fetch(API_BASE + path, {
        method: (options && options.method) || 'GET',
        credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json' },
        body: options && options.body ? JSON.stringify(options.body) : undefined,
    });
    const json = await res.json();
    if (!res.ok || json.code !== 200) throw new Error(json.msg || json.message || '请求失败');
    return json.data;
}

async function channels(app, platform) {
    if (channelsCache) return channelsCache;
    try {
        const d = normalize(await request('/content-pay/channels?platform=' + encodeURIComponent(platform || 'web'), {}, app));
        channelsCache = (d && d.channels) || [{ key: 'balance', label: '余额支付' }];
    } catch (e) {
        channelsCache = [{ key: 'balance', label: '余额支付' }];
    }
    return channelsCache;
}

function refundAck() {
    return (window.HublogRefundNotice && window.HublogRefundNotice.collect()) || 0;
}

function overlay() {
    const mask = document.createElement('div');
    mask.style.cssText = 'position:fixed;inset:0;background:rgba(0,0,0,.45);z-index:99999;display:flex;align-items:center;justify-content:center;padding:16px;';
    const box = document.createElement('div');
    box.style.cssText = 'width:100%;max-width:420px;background:#fff;color:#1f2937;border-radius:12px;padding:22px;box-shadow:0 10px 40px rgba(0,0,0,.2);font-family:inherit;';
    mask.appendChild(box);
    document.body.appendChild(mask);
    return { mask, box };
}

function close(mask) { if (mask && mask.parentNode) mask.parentNode.removeChild(mask); }

/** 余额支付（兼容原购解锁逻辑） */
async function payByBalance(app, opts) {
    const res = await request('/content-pay/buy', {
        method: 'POST',
        body: {
            product_type: opts.productType, target_id: opts.targetId,
            use_points: 0, refund_ack: refundAck(),
        },
    }, app);
    if (res && res.already_unlocked) return 'already';
    return 'paid';
}

/** 在线支付：下单 → 二维码 → 轮询订单状态 */
async function payOnline(app, opts, channel) {
    const order = await request('/content-pay/direct-create', {
        method: 'POST',
        body: {
            product_type: opts.productType, target_id: opts.targetId,
            channel, platform: opts.platform || 'web', qr: 1, refund_ack: refundAck(),
        },
    }, app);
    if (order && order.already_unlocked) return 'already';

    const { mask, box } = overlay();
    const title = document.createElement('div');
    title.style.cssText = 'font-size:17px;font-weight:600;margin-bottom:10px;';
    title.textContent = channel === 'wxpay' ? '微信扫码支付' : '支付宝扫码支付';
    box.appendChild(title);

    const amount = document.createElement('div');
    amount.style.cssText = 'font-size:13px;color:#6b7280;margin-bottom:12px;';
    amount.textContent = '应付 ¥' + Number(order.amount || 0).toFixed(2) + '，订单 ' + order.order_no;
    box.appendChild(amount);

    const qr = document.createElement('img');
    qr.style.cssText = 'display:block;width:220px;height:220px;margin:0 auto 12px;object-fit:contain;';
    if (order.qr_code) {
        // 用公开二维码图片服务渲染内容；不引入第三方 JS 依赖。
        qr.src = '/api/index.php/qrcode?text=' + encodeURIComponent(order.qr_code);
        qr.onerror = function () { qr.style.display = 'none'; tip.textContent = '二维码服务不可用，请在订单页查看支付信息：' + order.order_no; };
    }
    box.appendChild(qr);

    const tip = document.createElement('div');
    tip.style.cssText = 'font-size:12px;color:#6b7280;text-align:center;line-height:1.7;';
    tip.textContent = '支付完成后本窗口会自动关闭并解锁内容';
    box.appendChild(tip);

    const cancel = document.createElement('button');
    cancel.type = 'button';
    cancel.textContent = '稍后支付';
    cancel.style.cssText = 'display:block;margin:14px auto 0;padding:7px 18px;border:1px solid #d1d5db;background:#fff;border-radius:6px;cursor:pointer;';
    cancel.onclick = function () { close(mask); if (opts.onCancel) opts.onCancel(); };
    box.appendChild(cancel);

    const deadline = Date.now() + 10 * 60 * 1000;
    const timer = setInterval(async () => {
        if (!mask.parentNode || Date.now() > deadline) { clearInterval(timer); return; }
        try {
            const status = await request('/content-pay/order?order_no=' + encodeURIComponent(order.order_no), {}, app);
            if (status && status.status === 'paid') {
                clearInterval(timer);
                close(mask);
                if (opts.onSuccess) opts.onSuccess(status);
            } else if (status && (status.status === 'closed' || status.status === 'refunded')) {
                clearInterval(timer);
                close(mask);
                tip.textContent = '订单已关闭，请重新发起支付';
            }
        } catch (e) { /* 轮询失败继续 */ }
    }, 2500);

    return 'pending';
}

/**
 * 统一购买入口。返回 'paid' | 'already' | 'pending' | 'cancelled'。
 * 注意：调用方原本成功后 reload / 重渲染的回调由 opts.onSuccess 传入。
 */
export async function buy(app, opts) {
    opts = opts || {};
    const list = await channels(app, opts.platform);
    const online = list.filter(c => c.key !== 'balance' && c.key !== 'iap');
    if (!online.length) return payByBalance(app, opts);

    const { mask, box } = overlay();
    const title = document.createElement('div');
    title.style.cssText = 'font-size:17px;font-weight:600;margin-bottom:4px;';
    title.textContent = '选择支付方式';
    box.appendChild(title);
    const sub = document.createElement('div');
    sub.style.cssText = 'font-size:12px;color:#6b7280;margin-bottom:14px;';
    sub.textContent = '应付金额以结算页为准；在线支付完成回调后自动解锁。';
    box.appendChild(sub);

    let result = 'cancelled';
    for (const c of list) {
        const btn = document.createElement('button');
        btn.type = 'button';
        btn.textContent = c.label + (c.hint ? '　·　' + c.hint : '');
        btn.style.cssText = 'display:block;width:100%;padding:10px 12px;margin:8px 0;border:1px solid #d1d5db;border-radius:8px;background:#fff;cursor:pointer;text-align:left;font-size:14px;';
        btn.onclick = async function () {
            btn.disabled = true;
            close(mask);
            try {
                if (c.key === 'balance') result = await payByBalance(app, opts);
                else if (c.key === 'iap') {
                    result = 'cancelled';
                    if (opts.onIap) opts.onIap(opts);
                } else {
                    result = await payOnline(app, opts, c.key);
                }
                if (result === 'paid' || result === 'already') {
                    if (opts.onSuccess) opts.onSuccess({ status: 'paid' });
                }
            } catch (e) {
                if (app && app.showToast) app.showToast(e.message || '支付失败', 'error');
                else window.alert(e.message || '支付失败');
                btn.disabled = false;
            }
        };
        box.appendChild(btn);
    }
    const closeBtn = document.createElement('button');
    closeBtn.type = 'button';
    closeBtn.textContent = '取消';
    closeBtn.style.cssText = 'display:block;margin:12px auto 0;padding:6px 18px;border:0;background:none;color:#6b7280;cursor:pointer;';
    closeBtn.onclick = function () { close(mask); if (opts.onCancel) opts.onCancel(); };
    box.appendChild(closeBtn);
    return result;
}

window.HublogDirectPay = { buy, refresh() { channelsCache = null; } };
