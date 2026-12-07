/* 动态主页 · 真实感星空（Canvas）
 * 设计目标：解决纯 CSS 平铺星点的三大假象——网格重复、亮度无层次、星云是纯色圆圈。
 * 实现要点：
 *   1. 静态层（星云 + 银河尘埃带 + 全部星点）离屏预渲染一次，之后零重绘；
 *   2. 动态层只画少量闪烁亮星 + 流星，每帧开销极小；
 *   3. 视差用 transform（GPU 合成），不触发重绘；
 *   4. 确定性 PRNG，同一尺寸刷新出来是同一片星空，不会每次重排。
 * 无 JS / Canvas 不可用时，CSS 里的 dyn-stars/dyn-nebula 作为回退继续显示。 */
(function () {
    'use strict';
    var sky = document.querySelector('.dyn-sky');
    if (!sky || !document.body.classList.contains('home-style-dynamic')) return;

    var reduce = !!(window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches);
    var MOBILE = window.innerWidth < 720;
    var DPR = Math.min(window.devicePixelRatio || 1, MOBILE ? 1.5 : 2);
    var PAD = 26; // 视差位移余量，避免边缘露底

    var base = document.createElement('canvas');
    var live = document.createElement('canvas');
    base.className = 'dyn-sky-canvas dyn-sky-canvas--base';
    live.className = 'dyn-sky-canvas dyn-sky-canvas--live';
    sky.insertBefore(base, sky.firstChild);
    sky.insertBefore(live, base.nextSibling);
    var bctx = base.getContext('2d');
    var lctx = live.getContext('2d');
    if (!bctx || !lctx) { base.remove(); live.remove(); return; }
    sky.classList.add('has-canvas');

    var W = 0, H = 0, twinkles = [], meteors = [], raf = 0, t0 = 0;

    /** mulberry32：小而稳的确定性随机源 */
    function rng(seed) {
        return function () {
            seed |= 0; seed = (seed + 0x6D2B79F5) | 0;
            var t = Math.imul(seed ^ (seed >>> 15), 1 | seed);
            t = (t + Math.imul(t ^ (t >>> 7), 61 | t)) ^ t;
            return ((t ^ (t >>> 14)) >>> 0) / 4294967296;
        };
    }
    function rgba(c, a) { return 'rgba(' + c[0] + ',' + c[1] + ',' + c[2] + ',' + a + ')'; }

    /* 星色板：偏冷蓝白为主，少量暖星点缀，避免整屏一个色的塑料感。
     * 权重用重复项近似，越靠前出现越多。 */
    var STAR_COLORS = [
        [214, 233, 255], [214, 233, 255], [198, 222, 255],
        [255, 255, 255], [180, 214, 255], [167, 243, 208],
        [255, 232, 196], [255, 199, 176]
    ];

    /** 画一颗星：核心 + 柔光晕；亮星额外加四向衍射尖峰 */
    function star(ctx, x, y, r, color, alpha, spike) {
        if (alpha <= 0) return;
        // 光晕
        if (r >= 0.9) {
            var g = ctx.createRadialGradient(x, y, 0, x, y, r * 5.5);
            g.addColorStop(0, rgba(color, alpha * 0.55));
            g.addColorStop(0.35, rgba(color, alpha * 0.16));
            g.addColorStop(1, rgba(color, 0));
            ctx.fillStyle = g;
            ctx.fillRect(x - r * 5.5, y - r * 5.5, r * 11, r * 11);
        }
        // 核心
        ctx.fillStyle = rgba(color, alpha);
        ctx.beginPath();
        ctx.arc(x, y, r, 0, Math.PI * 2);
        ctx.fill();
        // 衍射尖峰：真实相机/肉眼对亮星的四向光芒，是"像真星空"的关键细节
        if (spike) {
            var len = r * 9;
            var gx = ctx.createLinearGradient(x - len, y, x + len, y);
            gx.addColorStop(0, rgba(color, 0));
            gx.addColorStop(0.5, rgba(color, alpha * 0.42));
            gx.addColorStop(1, rgba(color, 0));
            ctx.fillStyle = gx;
            ctx.fillRect(x - len, y - 0.45, len * 2, 0.9);
            var gy = ctx.createLinearGradient(x, y - len * 0.72, x, y + len * 0.72);
            gy.addColorStop(0, rgba(color, 0));
            gy.addColorStop(0.5, rgba(color, alpha * 0.3));
            gy.addColorStop(1, rgba(color, 0));
            ctx.fillStyle = gy;
            ctx.fillRect(x - 0.45, y - len * 0.72, 0.9, len * 1.44);
        }
    }

    /** 星云：每团由 3~5 个偏移的偏心椭圆叠加，形成丝状/云状而非纯色圆 */
    function nebula(ctx, r, W, H) {
        var clouds = [
            { x: 0.50, y: 0.44, rx: 0.34, ry: 0.24, c: [34, 211, 238], a: 0.13 },
            { x: 0.52, y: 0.40, rx: 0.20, ry: 0.15, c: [165, 180, 252], a: 0.09 },
            { x: 0.16, y: 0.82, rx: 0.28, ry: 0.20, c: [16, 185, 129], a: 0.09 },
            { x: 0.84, y: 0.24, rx: 0.26, ry: 0.19, c: [99, 102, 241], a: 0.08 },
            { x: 0.72, y: 0.88, rx: 0.18, ry: 0.13, c: [236, 72, 153], a: 0.045 }
        ];
        ctx.save();
        ctx.globalCompositeOperation = 'screen';
        clouds.forEach(function (cl) {
            for (var k = 0; k < 4; k++) {
                var ox = (r() - 0.5) * cl.rx * W * 0.7;
                var oy = (r() - 0.5) * cl.ry * H * 0.7;
                var cx = cl.x * W + ox;
                var cy = cl.y * H + oy;
                var rad = (0.55 + r() * 0.65);
                var rx = cl.rx * W * rad;
                var ry = cl.ry * H * rad;
                var a = cl.a * (0.55 + r() * 0.6);
                ctx.save();
                ctx.translate(cx, cy);
                ctx.scale(rx / ry, 1);
                var g = ctx.createRadialGradient(0, 0, 0, 0, 0, ry);
                g.addColorStop(0, rgba(cl.c, a));
                g.addColorStop(0.45, rgba(cl.c, a * 0.42));
                g.addColorStop(1, rgba(cl.c, 0));
                ctx.fillStyle = g;
                ctx.beginPath();
                ctx.arc(0, 0, ry, 0, Math.PI * 2);
                ctx.fill();
                ctx.restore();
            }
        });
        ctx.restore();
    }

    /** 银河带：斜向密集星尘 + 暗尘埃裂隙，让星空有"层次/纵深"而不是均匀撒点 */
    function milkyWay(ctx, r, W, H) {
        var x1 = W * 0.96, y1 = H * 0.03;   // 右上
        var x2 = W * 0.06, y2 = H * 0.98;   // 左下
        var dx = x2 - x1, dy = y2 - y1;
        var len = Math.sqrt(dx * dx + dy * dy);
        var ux = dx / len, uy = dy / len;
        var nx = -uy, ny = ux;

        ctx.save();
        ctx.globalCompositeOperation = 'screen';
        // 弥散辉光
        var g = ctx.createLinearGradient(x1, y1, x2, y2);
        g.addColorStop(0, 'rgba(148,163,184,0)');
        g.addColorStop(0.25, 'rgba(129,140,248,0.035)');
        g.addColorStop(0.5, 'rgba(190,255,240,0.075)');
        g.addColorStop(0.75, 'rgba(103,232,249,0.035)');
        g.addColorStop(1, 'rgba(148,163,184,0)');
        ctx.strokeStyle = g;
        // 三层由宽到窄的柔和辉光，避免单条粗线形成生硬边界
        ctx.lineWidth = H * 0.30;
        ctx.globalAlpha = 0.45;
        ctx.beginPath(); ctx.moveTo(x1, y1); ctx.lineTo(x2, y2); ctx.stroke();
        ctx.lineWidth = H * 0.17;
        ctx.globalAlpha = 0.7;
        ctx.beginPath(); ctx.moveTo(x1, y1); ctx.lineTo(x2, y2); ctx.stroke();
        ctx.globalAlpha = 1;

        // 带内星尘：离中心线越近越密、越亮
        var n = Math.round(len * (MOBILE ? 0.7 : 1.15));
        for (var i = 0; i < n; i++) {
            var t = r();
            var spread = (r() + r() + r() - 1.5) * H * 0.085; // 三角分布，中间密
            var px = x1 + dx * t + nx * spread;
            var py = y1 + dy * t + ny * spread;
            if (px < 0 || px > W || py < 0 || py > H) continue;
            var rr = 0.25 + Math.pow(r(), 4) * 0.9;
            var c = STAR_COLORS[(r() * STAR_COLORS.length) | 0];
            star(ctx, px, py, rr, c, 0.18 + r() * 0.42, false);
        }
        ctx.restore();

        // 层内明暗起伏：用极淡的亮结节制造星云团块感（暗部交给背景渐变，
        // 不再画深色圆斑——深色圆斑在深色底上会变成突兀的"黑圈"）。
        ctx.restore();
        ctx.save();
        ctx.globalCompositeOperation = 'screen';
        for (var d = 0; d < 8; d++) {
            var dt = 0.12 + r() * 0.76;
            var off = (r() - 0.5) * H * 0.06;
            var cx = x1 + dx * dt + nx * off;
            var cy = y1 + dy * dt + ny * off;
            var rr = H * (0.02 + r() * 0.035);
            ctx.save();
            ctx.translate(cx, cy);
            ctx.rotate(Math.atan2(dy, dx));
            ctx.scale(2.2, 1);
            var dg = ctx.createRadialGradient(0, 0, 0, 0, 0, rr);
            dg.addColorStop(0, 'rgba(160,220,235,0.06)');
            dg.addColorStop(1, 'rgba(160,220,235,0)');
            ctx.fillStyle = dg;
            ctx.beginPath();
            ctx.arc(0, 0, rr, 0, Math.PI * 2);
            ctx.fill();
            ctx.restore();
        }
        ctx.restore();
    }

    /** 生成并预渲染静态星空层 */
    function buildStatic() {
        var cw = Math.round((W + PAD * 2) * DPR);
        var ch = Math.round((H + PAD * 2) * DPR);
        base.width = cw; base.height = ch;
        var r = rng(20261206);
        bctx.setTransform(DPR, 0, 0, DPR, 0, 0);
        bctx.clearRect(0, 0, W + PAD * 2, H + PAD * 2);
        bctx.translate(PAD, PAD);

        nebula(bctx, r, W, H);
        milkyWay(bctx, r, W, H);

        // 均匀星场：幂律亮度分布——绝大多数暗弱、极少数明亮，这是真实星空的核心特征
        var count = Math.round(W * H / (MOBILE ? 1500 : 2050));
        count = Math.max(MOBILE ? 240 : 520, Math.min(count, 1400));
        twinkles = [];
        for (var i = 0; i < count; i++) {
            var x = r() * W, y = r() * H;
            var m = Math.pow(r(), 3.1);          // 亮度幂律
            var rad = 0.3 + m * 1.35;
            var alpha = 0.16 + m * 0.84;
            var col = STAR_COLORS[(r() * STAR_COLORS.length) | 0];
            var spike = m > 0.87 && rad > 1.05;
            star(bctx, x, y, rad, col, alpha, spike);
            // 挑最亮的一批做闪烁动画
            if (m > 0.79 && twinkles.length < (MOBILE ? 26 : 52)) {
                twinkles.push({
                    x: x, y: y, r: rad, c: col, spike: spike,
                    a: alpha, ph: r() * Math.PI * 2,
                    sp: 0.7 + r() * 1.5, amp: 0.3 + r() * 0.45
                });
            }
        }
    }

    /** 流星 */
    function spawnMeteor() {
        var r = Math.random();
        meteors.push({
            x: W * (0.15 + r * 0.8),
            y: H * (r() * 0.45),
            len: 90 + Math.random() * 130,
            life: 0, dur: 0.75 + Math.random() * 0.6,
            speed: 520 + Math.random() * 380
        });
    }
    var nextMeteor = 2.5;

    /** 动态层：只重绘闪烁星 + 流星，静态层完全不动 */
    function frame(now) {
        var t = (now - t0) / 1000;
        lctx.setTransform(DPR, 0, 0, DPR, 0, 0);
        lctx.clearRect(0, 0, W + PAD * 2, H + PAD * 2);
        lctx.save();
        lctx.translate(PAD, PAD);

        var k = reduce ? 0.25 : 1;
        for (var i = 0; i < twinkles.length; i++) {
            var s = twinkles[i];
            var wave = 0.5 + 0.5 * Math.sin(t * s.sp + s.ph);
            var a = s.a * (1 - s.amp * k + s.amp * k * wave);
            star(lctx, s.x, s.y, s.r, s.c, a, s.spike);
        }

        if (!reduce) {
            nextMeteor -= 1 / 60;
            if (nextMeteor <= 0) { spawnMeteor(); nextMeteor = 7 + Math.random() * 11; }
            for (var j = meteors.length - 1; j >= 0; j--) {
                var m = meteors[j];
                m.life += 1 / 60;
                if (m.life > m.dur) { meteors.splice(j, 1); continue; }
                var p = m.life / m.dur;
                var hx = m.x + t0 * 0 + m.life * m.speed * 0.82;
                var hy = m.y + m.life * m.speed * 0.57;
                var fade = Math.sin(p * Math.PI);
                var g = lctx.createLinearGradient(hx - m.len * 0.82, hy - m.len * 0.57, hx, hy);
                g.addColorStop(0, 'rgba(190,255,240,0)');
                g.addColorStop(0.7, 'rgba(190,255,240,' + (fade * 0.35) + ')');
                g.addColorStop(1, 'rgba(255,255,255,' + (fade * 0.9) + ')');
                lctx.strokeStyle = g;
                lctx.lineWidth = 1.3;
                lctx.beginPath();
                lctx.moveTo(hx - m.len * 0.82, hy - m.len * 0.57);
                lctx.lineTo(hx, hy);
                lctx.stroke();
            }
        }
        lctx.restore();
        raf = requestAnimationFrame(frame);
    }

    /** 视差：两层不同位移产生纵深，纯 transform 不重绘 */
    function parallax(e) {
        if (MOBILE || reduce) return;
        var px = (e.clientX / window.innerWidth - 0.5);
        var py = (e.clientY / window.innerHeight - 0.5);
        base.style.transform = 'translate3d(' + (-px * 9).toFixed(1) + 'px,' + (-py * 7).toFixed(1) + 'px,0)';
        live.style.transform = 'translate3d(' + (-px * 16).toFixed(1) + 'px,' + (-py * 12).toFixed(1) + 'px,0)';
    }

    function resize() {
        var rect = sky.getBoundingClientRect();
        var nw = Math.round(rect.width), nh = Math.round(rect.height);
        if (!nw || !nh || (nw === W && nh === H)) return;
        W = nw; H = nh;
        base.style.width = live.style.width = (W + PAD * 2) + 'px';
        base.style.height = live.style.height = (H + PAD * 2) + 'px';
        buildStatic();
    }

    var rtimer = 0;
    window.addEventListener('resize', function () {
        clearTimeout(rtimer);
        rtimer = setTimeout(resize, 180);
    }, { passive: true });
    window.addEventListener('pointermove', parallax, { passive: true });
    document.addEventListener('visibilitychange', function () {
        if (document.hidden) { cancelAnimationFrame(raf); }
        else { t0 = performance.now(); raf = requestAnimationFrame(frame); }
    });

    resize();
    t0 = performance.now();
    raf = requestAnimationFrame(frame);
})();
