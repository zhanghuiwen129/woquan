/**
 * V112 内容付费 · 作者收益卡（三套完整钱包页共用，内联样式不改主题 CSS）。
 * 数据来自 GET /api/content-pay/settlements；钱包接口本身已做懒结算，
 * 这里只负责展示「待结算 / 可结算 / 已结算」，不重复触发结算。
 */
(function () {
    'use strict';

    function base() {
        var b = (window.HUBLOG_BASE_URL || '/');
        return b.charAt(b.length - 1) === '/' ? b : b + '/';
    }

    function mount() {
        var hero = document.querySelector('.wal-hero');
        if (!hero || document.getElementById('cp-earnings-card')) return;

        var card = document.createElement('div');
        card.id = 'cp-earnings-card';
        card.style.cssText = 'margin-top:12px;border:1px solid rgba(128,128,128,.25);border-radius:12px;padding:14px 16px;background:rgba(127,127,127,.06);';
        card.innerHTML = '<div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">'
            + '<strong style="font-size:14px;">内容创作收益</strong>'
            + '<span style="font-size:12px;opacity:.65;">读者付款后先记待结算，过可退期自动转入钱包余额</span>'
            + '</div><div id="cp-earnings-body" style="display:flex;gap:18px;flex-wrap:wrap;margin-top:10px;font-size:13px;">加载中…</div>'
            + '<div id="cp-earnings-list" style="display:none;margin-top:10px;border-top:1px solid rgba(128,128,128,.2);padding-top:8px;font-size:12px;"></div>';
        hero.parentNode.insertBefore(card, hero.nextSibling);

        fetch(base() + 'api/content-pay/settlements', {
            credentials: 'same-origin',
            headers: { 'Accept': 'application/json' }
        }).then(function (r) { return r.ok ? r.json() : null; }).then(function (json) {
            var d = json && json.data ? json.data : json;
            var body = document.getElementById('cp-earnings-body');
            if (!body || !d || !d.summary) { if (body) body.textContent = '暂无收益数据'; return; }
            var s = d.summary;
            body.innerHTML = '<span>待结算 <b>¥' + esc(s.pending) + '</b></span>'
                + '<span>可结算 <b>¥' + esc(s.available) + '</b></span>'
                + '<span>累计已结算 <b>¥' + esc(s.settled) + '</b></span>'
                + (Number(s.owed) > 0 ? '<span style="color:#c2410c;">待抵扣挂账 ¥' + esc(s.owed) + '</span>' : '');

            var list = d.list || [];
            var host = document.getElementById('cp-earnings-list');
            if (list.length && host) {
                host.style.display = 'block';
                host.innerHTML = '<div style="opacity:.7;margin-bottom:6px;">最近收益</div>'
                    + list.slice(0, 5).map(function (it) {
                        return '<div style="display:flex;justify-content:space-between;gap:10px;padding:3px 0;">'
                            + '<span>' + esc(it.order_no) + ' · ' + (it.product_type === 'column' ? '专栏' : '单篇') + '</span>'
                            + '<span>¥' + esc(it.net) + ' · ' + esc(statusText(it.status)) + '</span></div>';
                    }).join('');
            }
        }).catch(function () {
            var body = document.getElementById('cp-earnings-body');
            if (body) body.textContent = '收益信息暂不可用';
        });
    }

    function statusText(s) {
        return ({ pending: '待结算', partial: '部分放款', settled: '已结算', reversed: '已冲回' })[s] || s;
    }

    function esc(v) {
        return String(v == null ? '' : v).replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', mount);
    } else {
        mount();
    }
})();
