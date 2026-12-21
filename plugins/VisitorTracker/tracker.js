/* ============================================================
 * VisitorTracker 前台采集脚本（外链加载，主题零改动）
 * 只上报页面路径、标题、来源域名、屏幕与匿名访客ID；URL 查询串不入库。
 * ============================================================ */
(function () {
    'use strict';
    var script = document.currentScript;
    if (!script) return;
    var endpoint = script.getAttribute('data-endpoint') || '';
    var heartbeatSec = Math.max(15, parseInt(script.getAttribute('data-heartbeat') || '60', 10) || 60);
    if (!endpoint) return;

    function cookieGet(name) {
        var parts = document.cookie ? document.cookie.split('; ') : [];
        for (var i = 0; i < parts.length; i++) {
            if (parts[i].indexOf(name + '=') === 0) return decodeURIComponent(parts[i].slice(name.length + 1));
        }
        return '';
    }
    function cookieSet(name, value, days) {
        var maxAge = days * 86400;
        document.cookie = name + '=' + encodeURIComponent(value)
            + '; Max-Age=' + maxAge + '; Path=/; SameSite=Lax';
    }
    function randomId() {
        var bytes = new Uint8Array(16);
        try {
            if (window.crypto && window.crypto.getRandomValues) window.crypto.getRandomValues(bytes);
            else for (var i = 0; i < bytes.length; i++) bytes[i] = Math.floor(Math.random() * 256);
        } catch (e) {
            return 'v' + Date.now().toString(36) + Math.random().toString(36).slice(2);
        }
        var hex = '';
        for (var j = 0; j < bytes.length; j++) hex += ('0' + bytes[j].toString(16)).slice(-2);
        return 'v' + hex;
    }

    var uid = cookieGet('vt_uid');
    if (!/^[a-zA-Z0-9_-]{8,64}$/.test(uid)) {
        uid = randomId();
        cookieSet('vt_uid', uid, 30);
    }

    var currentPath = window.location.pathname || '/';
    var lastSentAt = Date.now();
    var baseReferrer = document.referrer || '';

    function send(event, durationSec, isNewPage) {
        var query = new URLSearchParams();
        query.set('v', '1');
        query.set('ev', event);
        query.set('p', window.location.pathname || '/');
        query.set('t', document.title || '');
        query.set('s', (window.screen ? window.screen.width : 0) + 'x' + (window.screen ? window.screen.height : 0));
        query.set('l', navigator.language || '');
        query.set('d', String(Math.max(0, Math.min(600, Math.round(durationSec || 0)))));
        query.set('_t', String(Date.now()));
        if (isNewPage) query.set('r', baseReferrer);
        var url = endpoint + '?' + query.toString();
        try {
            fetch(url, {
                method: 'GET',
                keepalive: true,
                credentials: 'same-origin',
                cache: 'no-store'
            }).catch(function () {});
        } catch (e) {
            try { var img = new Image(); img.src = url; } catch (e2) {}
        }
    }

    function elapsed() {
        return Math.max(0, Math.min(600, (Date.now() - lastSentAt) / 1000));
    }

    // 首屏 PV
    send('pv', 0, true);
    lastSentAt = Date.now();

    // SPA 路由切换：pushState / replaceState / popstate
    var rawPush = history.pushState;
    var rawReplace = history.replaceState;
    function onRouteChange() {
        var path = window.location.pathname || '/';
        if (path === currentPath) return;
        send('pv', elapsed(), false);
        currentPath = path;
        lastSentAt = Date.now();
        baseReferrer = '';
    }
    history.pushState = function () {
        rawPush.apply(this, arguments);
        setTimeout(onRouteChange, 120);
    };
    history.replaceState = function () {
        rawReplace.apply(this, arguments);
        setTimeout(onRouteChange, 120);
    };
    window.addEventListener('popstate', function () { setTimeout(onRouteChange, 120); });

    // 停留心跳与离场上报
    setInterval(function () {
        if (document.visibilityState === 'hidden') return;
        var d = elapsed();
        if (d >= 5) {
            send('hb', d, false);
            lastSentAt = Date.now();
        }
    }, heartbeatSec * 1000);

    function flushOnHide() {
        var d = elapsed();
        if (d >= 1) send('hb', d, false);
        lastSentAt = Date.now();
    }
    document.addEventListener('visibilitychange', function () {
        if (document.visibilityState === 'hidden') flushOnHide();
        else lastSentAt = Date.now();
    });
    window.addEventListener('pagehide', flushOnHide);
})();
