/**
 * V116 内容付费 · 作者提现卡（六主题钱包页共用，内联样式不改主题 CSS）。
 * 数据来自 /api/content-pay/withdraw-preview|withdraw-quote|withdraw|withdrawals。
 * 自适应多种钱包页挂载点：.wal-hero / #walletSummary / .hero-member / #page-module / body。
 */
(function () {
    'use strict';

    var mounted = false;
    var W = { available: '0.00', frozen: '0.00', feeRate: 0, min: '0.00', channels: [] };
    var WD_ROWS = [];

    function maskAccount(v, channel) {
        v = String(v || '');
        if (channel === 'manual' || v.length <= 4) return v;
        return v.slice(0, 2) + '***' + v.slice(-4);
    }

    function base() {
        var b = (window.HUBLOG_BASE_URL || '/');
        return b.charAt(b.length - 1) === '/' ? b : b + '/';
    }

    function api(path) { return base() + 'api' + path; }

    function request(path, opts) {
        opts = opts || {};
        var headers = { 'Accept': 'application/json' };
        if (opts.body) headers['Content-Type'] = 'application/json';
        return fetch(api(path), {
            credentials: 'same-origin',
            method: opts.method || 'GET',
            headers: headers,
            body: opts.body ? JSON.stringify(opts.body) : undefined
        }).then(function (r) {
            return r.json().catch(function () { return null; }).then(function (j) {
                if (!r.ok || !j || j.success === false) throw new Error((j && j.message) || '请求失败');
                return j.data !== undefined ? j.data : j;
            });
        });
    }

    function esc(v) {
        return String(v == null ? '' : v).replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    }

    function statusText(s) {
        return ({ pending: '待审核', approving: '待打款', paying: '打款中', paid: '已打款',
            failed: '失败', cancelled: '已撤销', rejected: '已驳回' })[s] || s;
    }

    function isAuthed() {
        if (window.app) {
            if (app.authed === false) return false;
            if (app.checkAuth && typeof app.checkAuth === 'function') return !!app.checkAuth();
        }
        return true;
    }

    function findAnchor() {
        var sels = ['.wal-hero', '#walletSummary', '.hero-member', '.wallet-hero', '#page-module', 'main', 'body'];
        for (var i = 0; i < sels.length; i++) {
            var el = document.querySelector(sels[i]);
            if (el) return el;
        }
        return null;
    }

    function mount() {
        if (mounted) return;
        if (!isAuthed()) return; // 未登录不渲染提现卡（auth 就绪后 init 会再试）
        var anchor = findAnchor();
        if (!anchor || document.getElementById('wd-card')) return;

        var card = document.createElement('div');
        card.id = 'wd-card';
        card.style.cssText = 'margin:12px 0;border:1px solid rgba(128,128,128,.25);border-radius:12px;padding:14px 16px;background:rgba(127,127,127,.06);';
        card.innerHTML =
            '<div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">'
            + '<strong style="font-size:14px;">申请提现</strong>'
            + '<span style="font-size:12px;opacity:.65;">收益结算到余额后可申请，站长审核后打款</span></div>'
            + '<div id="wd-summary" style="display:flex;gap:16px;flex-wrap:wrap;margin-top:10px;font-size:13px;">加载中…</div>'
            + '<div style="display:flex;gap:8px;flex-wrap:wrap;align-items:flex-end;margin-top:12px;">'
            + '<label style="font-size:12px;opacity:.8;">提现金额（元）'
            + '<input type="number" id="wd-amount" min="0" step="0.01" placeholder="0.00" style="display:block;margin-top:4px;padding:7px 10px;border:1px solid rgba(128,128,128,.35);border-radius:8px;background:transparent;color:inherit;font-size:14px;width:140px;"></label>'
            + '<label style="font-size:12px;opacity:.8;">打款通道'
            + '<select id="wd-channel" style="display:block;margin-top:4px;padding:7px 10px;border:1px solid rgba(128,128,128,.35);border-radius:8px;background:transparent;color:inherit;font-size:14px;"></select></label>'
            + '<label style="font-size:12px;opacity:.8;"><span id="wd-account-label">收款账户（脱敏备注）</span>'
            + '<input type="text" id="wd-account" maxlength="128" placeholder="如 微信 / 尾号8888" style="display:block;margin-top:4px;padding:7px 10px;border:1px solid rgba(128,128,128,.35);border-radius:8px;background:transparent;color:inherit;font-size:14px;width:180px;"></label>'
            + '<button type="button" id="wd-quote-btn" style="padding:8px 14px;border:1px solid rgba(128,128,128,.35);border-radius:8px;background:transparent;color:inherit;font-size:13px;cursor:pointer;">试算</button>'
            + '<button type="button" id="wd-submit-btn" style="padding:8px 16px;border:none;border-radius:8px;background:#2fb86a;color:#fff;font-size:13px;font-weight:600;cursor:pointer;">提交申请</button>'
            + '</div>'
            + '<div id="wd-quote" style="font-size:12px;margin-top:8px;min-height:16px;"></div>'
            + '<div id="wd-list" style="display:none;margin-top:12px;border-top:1px solid rgba(128,128,128,.2);padding-top:8px;font-size:12px;"></div>'
            + '<div id="wd-more" style="font-size:12px;color:#2fb86a;cursor:pointer;margin-top:6px;display:none;">展开提现记录 ▾</div>';

        // 插到锚点后方
        anchor.parentNode.insertBefore(card, anchor.nextSibling);
        mounted = true;

        document.getElementById('wd-quote-btn').addEventListener('click', doQuote);
        document.getElementById('wd-submit-btn').addEventListener('click', doApply);
        document.getElementById('wd-channel').addEventListener('change', updateChannelHint);
        document.getElementById('wd-more').addEventListener('click', function () {
            var box = document.getElementById('wd-list');
            var showing = box.style.display === 'block';
            box.style.display = showing ? 'none' : 'block';
            this.textContent = showing ? '展开提现记录 ▾' : '收起提现记录 ▴';
        });
        loadPreview();
    }

    /** 按所选通道切换收款标识输入提示；在线通道只接受 openid / 支付宝账号 */
    function updateChannelHint() {
        var sel = document.getElementById('wd-channel');
        var label = document.getElementById('wd-account-label');
        var input = document.getElementById('wd-account');
        if (!sel || !label || !input) return;
        var ch = sel.value;
        if (ch === 'wxpay') {
            label.textContent = '收款人微信 openid';
            input.placeholder = '以 o 开头的 openid';
        } else if (ch === 'alipay') {
            label.textContent = '收款人支付宝账号';
            input.placeholder = '手机号 / 邮箱 / UserID';
        } else {
            label.textContent = '收款账户（脱敏备注）';
            input.placeholder = '如 微信 / 尾号8888';
        }
        input.value = '';
    }

    function loadPreview() {
        request('/content-pay/withdraw-preview').then(function (d) {
            var s = d.summary || {};
            var c = d.config || {};
            W.channels = (d.channels || []).filter(function (x) { return x.ready; });
            W.available = s.available || '0.00';
            W.frozen = s.frozen || '0.00';
            W.feeRate = Number(c.fee_rate || 0);
            W.min = (Number(c.min_cents || 0) / 100).toFixed(2);
            var body = document.getElementById('wd-summary');
            if (body) {
                body.innerHTML = '<span>可提现 <b>¥' + esc(W.available) + '</b></span>'
                    + '<span>冻结中 <b>¥' + esc(W.frozen) + '</b></span>'
                    + '<span>费率 <b>' + W.feeRate + '%</b></span>'
                    + '<span>最低 <b>¥' + esc(W.min) + '</b></span>'
                    + '<span style="opacity:.7;">开放通道：' + W.channels.map(function (x) { return esc(x.label); }).join(' / ') + '</span>';
            }
            var sel = document.getElementById('wd-channel');
            if (sel) {
                var def = String(c.channel || 'manual');
                var has = W.channels.some(function (x) { return x.name === def; });
                sel.innerHTML = (W.channels.length ? W.channels : [{ name: 'manual', label: '手动打款' }]).map(function (x) {
                    return '<option value="' + esc(x.name) + '">' + esc(x.label) + '</option>';
                }).join('');
                sel.value = has ? def : 'manual';
                updateChannelHint();
            }
            loadList();
        }).catch(function (e) {
            var body = document.getElementById('wd-summary');
            if (body) body.textContent = '提现信息暂不可用：' + (e.message || '');
        });
    }

    function doQuote() {
        var amount = Number(document.getElementById('wd-amount').value || 0);
        var box = document.getElementById('wd-quote');
        if (!(amount > 0)) { box.textContent = '请输入提现金额'; return; }
        request('/content-pay/withdraw-quote?amount=' + encodeURIComponent(amount)).then(function (q) {
            box.innerHTML = '手续费 <b>¥' + esc(q.fee) + '</b> · 预计到账 <b style="color:#2fb86a;">¥' + esc(q.actual) + '</b>';
        }).catch(function (e) { box.textContent = e.message || '试算失败'; });
    }

    function doApply() {
        var amount = Number(document.getElementById('wd-amount').value || 0);
        var account = (document.getElementById('wd-account').value || '').trim();
        var channelEl = document.getElementById('wd-channel');
        var channel = channelEl ? (channelEl.value || 'manual') : 'manual';
        var box = document.getElementById('wd-quote');
        if (!(amount > 0)) { box.textContent = '请输入提现金额'; return; }
        if (!account) { box.textContent = channel === 'manual' ? '请填写收款账户备注' : '请填写收款账号'; return; }
        // 在线通道：明文收款标识只提交给服务端落库供转账读取；展示快照一律脱敏
        var payAccount = {};
        if (channel === 'wxpay') payAccount.openid = account;
        else if (channel === 'alipay') payAccount.account = account;
        var btn = document.getElementById('wd-submit-btn');
        btn.disabled = true;
        request('/content-pay/withdraw', {
            method: 'POST',
            body: {
                amount: amount,
                account_masked: maskAccount(account, channel),
                channel: channel,
                pay_account: payAccount
            }
        }).then(function () {
            document.getElementById('wd-amount').value = '';
            document.getElementById('wd-account').value = '';
            box.textContent = '申请已提交，等待站长审核';
            loadPreview();
            if (window.app && app.showToast) app.showToast('提现申请已提交');
        }).catch(function (e) {
            box.textContent = e.message || '提交失败';
            if (window.app && app.showToast) app.showToast(e.message || '提交失败');
        }).then(function () { btn.disabled = false; });
    }

    function loadList() {
        request('/content-pay/withdrawals?limit=10').then(function (d) {
            WD_ROWS = d.list || [];
            var box = document.getElementById('wd-list');
            var more = document.getElementById('wd-more');
            if (!box) return;
            if (!WD_ROWS.length) { box.innerHTML = '<div style="opacity:.7;">暂无提现记录</div>'; return; }
            box.innerHTML = '<div style="opacity:.7;margin-bottom:6px;">最近提现</div>'
                + WD_ROWS.map(function (w) {
                    return '<div style="display:flex;justify-content:space-between;gap:10px;padding:3px 0;">'
                        + '<span>' + esc(w.request_no) + ' · ' + esc(String(w.created_at || '').slice(0, 16)) + '</span>'
                        + '<span>¥' + esc(w.amount) + ' · ' + esc(statusText(w.status)) + '</span></div>';
                }).join('');
            if (more) more.style.display = 'block';
        }).catch(function () { /* 静默 */ });
    }

    function init() {
        // 等 app 与站点配置就绪再挂载，避免未登录态误判
        var tries = 0;
        (function wait() {
            if (isAuthed() && document.getElementById('wd-card')) return;
            if (!mounted) mount();
            if (!mounted && tries++ < 50) setTimeout(wait, 100);
        })();
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
