/* ============================================================================
 * 我圈 woquan · 真实星空动态背景  woquan-starry-sky.js
 * 原生 JS，无任何依赖；自动挂载到首页 .dyn-sky / .dyn-home，不影响其他页面。
 *
 * 快速开始（二选一）：
 *   1) 直接在首页模板 </body> 前引入本文件（CSS 也要引入），默认即可工作；
 *   2) 或在引入前配置 window.WQ_STARRY_CONFIG（见下方默认配置）。
 *
 * 对外 API：
 *   window.WQStarrySky.setMode('galaxy'|'trails'|'photo'|'still')
 *   window.WQStarrySky.getMode()
 *   window.WQStarrySky.destroy()
 *
 * 修复记录（2026-12-06）：
 *   ① pointermove 由 root 改绑 document —— 原 root 有 pointer-events:none，视差事件收不到；
 *   ② 移除 <source media>，改由 applySources() 按 isMobile() 设置 src —— iOS Safari 不认 media 选源；
 *   ③ photo/still 海报按端选移动版 —— 原固定 PC 海报，移动端多下 84KB；
 *   ④ 视差幅度读 CSS 变量 --wq-parallax —— 原硬编码 14/10，改变量不生效；
 *   ⑤ 断点变化时重新选源并恢复播放（旋转屏幕 / 缩放窗口）。
 * ========================================================================== */
(function () {
  'use strict';

  /* 幂等：防止重复引入导致双重背景 */
  if (window.__WQ_STARRY_INIT__) return;
  window.__WQ_STARRY_INIT__ = true;

  /* ---------------- 默认配置（可被 window.WQ_STARRY_CONFIG 覆盖） ---------------- */
  var defaults = {
    base: '',                 // 素材目录（以 / 结尾）；留空则自动取本 JS 所在目录
    mode: 'galaxy',           // 初始方案：galaxy 银河视频 | trails 星轨视频 | photo 照片电影 | still 静帧
    enableTrails: true,       // 是否注入"星轨视频"层（preload=none，切换时才加载，不额外耗首屏流量）
    parallax: true,           // 电脑端鼠标视差（移动端自动关闭，幅度读 CSS 变量 --wq-parallax）
    switcher: false,          // 右下角方案切换器；woquan 站点已开启 true，游客也能切四种模式
    mount: 'auto',            // auto | dyn-sky | dyn-home | body
    mobileBreakpoint: 720,    // 移动端断点（与 CSS 保持一致）
    // 素材文件名（一般无需修改；若改名可在此覆盖）
    files: {
      galaxyPc: 'assets/bg-galaxy-pc.mp4',
      galaxyMobile: 'assets/bg-galaxy-mobile.mp4',
      trailsPc: 'assets/bg-startrails-pc.mp4',
      trailsMobile: 'assets/bg-startrails-mobile.mp4',
      posterGalaxy: 'assets/poster-galaxy.jpg',
      posterGalaxyMobile: 'assets/poster-galaxy-mobile.jpg',
      posterTrails: 'assets/poster-startrails.jpg'
    }
  };

  var cfg = {};
  try {
    cfg = mergeDeep({}, defaults, window.WQ_STARRY_CONFIG || {});
  } catch (e) {
    cfg = defaults;
  }

  /* 自动推导 base：优先配置，其次 <script src> 所在目录 */
  if (!cfg.base) {
    var scriptSrc = '';
    try {
      var cs = document.currentScript;
      if (cs && cs.src) scriptSrc = cs.src;
    } catch (e) { scriptSrc = ''; }
    if (!scriptSrc) {
      var scripts = document.getElementsByTagName('script');
      for (var i = scripts.length - 1; i >= 0; i--) {
        if (scripts[i].src && /woquan-starry-sky\.js/.test(scripts[i].src)) { scriptSrc = scripts[i].src; break; }
      }
    }
    cfg.base = scriptSrc ? scriptSrc.replace(/[^/]*$/, '') : '';
  }
  if (cfg.base && cfg.base.charAt(cfg.base.length - 1) !== '/') cfg.base += '/';

  function mergeDeep(target, src) {
    for (var a = 1; a < arguments.length; a++) {
      src = arguments[a];
      if (!src) continue;
      for (var k in src) {
        if (Object.prototype.hasOwnProperty.call(src, k)) {
          if (src[k] && typeof src[k] === 'object' && !Array.isArray(src[k])) {
            target[k] = mergeDeep(target[k] || {}, src[k]);
          } else {
            target[k] = src[k];
          }
        }
      }
    }
    return target;
  }
  function baseUrl(name) { return cfg.base + name; }
  function isMobile() { return window.matchMedia && window.matchMedia('(max-width:' + cfg.mobileBreakpoint + 'px)').matches; }
  function prefersReducedMotion() { return window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches; }

  /* ---------------- 挂载点 ---------------- */
  function findMount() {
    if (cfg.mount === 'body') return { el: document.body, mode: 'body' };
    var sky = document.querySelector('.dyn-sky');
    if (sky) return { el: sky, mode: 'sky' };
    var home = document.querySelector('.dyn-home');
    if (home) return { el: home, mode: 'home' };
    if (cfg.mount === 'dyn-home') return null;
    return null; // auto 模式下非首页（无 .dyn-sky/.dyn-home）静默不启用
  }

  var mountInfo = findMount();
  if (!mountInfo || !mountInfo.el) return;

  /* ---------------- 构建 DOM ----------------
   * 修复②：不再用 <source media> 选源（iOS Safari 支持不佳），
   *         视频 src 统一由 applySources() 按端设置。 */
  var f = cfg.files;
  var html =
    '<div class="wq-sky" aria-hidden="true">' +
      '<div class="wq-sky__layer wq-sky__layer--galaxy is-active" data-layer="galaxy">' +
        '<video class="wq-sky__video" autoplay muted loop playsinline preload="auto" poster="' + baseUrl(f.posterGalaxy) + '"></video>' +
      '</div>' +
      (cfg.enableTrails ?
        '<div class="wq-sky__layer wq-sky__layer--trails" data-layer="trails">' +
          '<video class="wq-sky__video" muted loop playsinline preload="none" poster="' + baseUrl(f.posterTrails) + '"></video>' +
        '</div>' : '') +
      '<div class="wq-sky__layer wq-sky__layer--photo" data-layer="photo">' +
        '<img class="wq-sky__photo" src="' + baseUrl(f.posterGalaxy) + '" alt="">' +
      '</div>' +
      '<div class="wq-sky__layer wq-sky__layer--still" data-layer="still">' +
        '<img class="wq-sky__still" src="' + baseUrl(f.posterGalaxy) + '" alt="">' +
      '</div>' +
      '<div class="wq-sky__mask"></div>' +
      '<div class="wq-sky__tint"></div>' +
      '<div class="wq-sky__vignette"></div>' +
    '</div>';

  var holder = document.createElement('div');
  holder.innerHTML = html;
  var root = holder.firstChild;

  /* 挂到主题容器：.dyn-sky 内（CSS 会隐藏旧子元素）；.dyn-home 则直接 prepend */
  if (mountInfo.mode === 'sky') {
    mountInfo.el.appendChild(root);
  } else if (mountInfo.mode === 'home') {
    mountInfo.el.insertBefore(root, mountInfo.el.firstChild);
  } else {
    mountInfo.el.appendChild(root);
  }

  var layers = Array.prototype.slice.call(root.querySelectorAll('.wq-sky__layer'));
  var videoGalaxy = root.querySelector('.wq-sky__layer--galaxy video');
  var videoTrails = root.querySelector('.wq-sky__layer--trails video');
  var photoImg = root.querySelector('.wq-sky__photo');
  var stillImg = root.querySelector('.wq-sky__still');
  var currentMode = 'galaxy';
  var switcher = null;

  /* ---------------- 按端选源（修复②③⑤） ----------------
   * 移动端走小码率视频 + 移动海报；photo/still 同样用移动海报，省 84KB。 */
  function applySources() {
    var mobile = isMobile();
    if (videoGalaxy) {
      var g = baseUrl(mobile ? f.galaxyMobile : f.galaxyPc);
      if (videoGalaxy.getAttribute('src') !== g) videoGalaxy.setAttribute('src', g);
    }
    if (videoTrails) {
      var t = baseUrl(mobile ? f.trailsMobile : f.trailsPc);
      if (videoTrails.getAttribute('src') !== t) videoTrails.setAttribute('src', t);
    }
    var p = baseUrl(mobile ? f.posterGalaxyMobile : f.posterGalaxy);
    if (photoImg && photoImg.getAttribute('src') !== p) photoImg.setAttribute('src', p);
    if (stillImg && stillImg.getAttribute('src') !== p) stillImg.setAttribute('src', p);
  }
  applySources();

  function playVideo(v) {
    if (!v) return;
    var p = v.play();
    if (p && typeof p.catch === 'function') p.catch(function () {});
  }
  function pauseVideo(v) { if (v) v.pause(); }

  /* ---------------- 方案切换 ---------------- */
  function setMode(mode) {
    if (!mode) mode = 'galaxy';
    currentMode = mode;
    layers.forEach(function (l) {
      l.classList.toggle('is-active', l.getAttribute('data-layer') === mode);
    });
    if (mode === 'galaxy') { pauseVideo(videoTrails); playVideo(videoGalaxy); }
    else if (mode === 'trails') { pauseVideo(videoGalaxy); playVideo(videoTrails); }
    else { pauseVideo(videoGalaxy); pauseVideo(videoTrails); }
    if (switcher) {
      switcher.querySelectorAll('button[data-mode]').forEach(function (b) {
        b.classList.toggle('is-active', b.getAttribute('data-mode') === mode);
      });
    }
    resetParallax();
  }
  function getMode() { return currentMode; }

  /* 视频加载失败 → 自动回退静帧，避免黑屏 */
  [videoGalaxy, videoTrails].forEach(function (v) {
    if (!v) return;
    v.addEventListener('error', function () {
      if (currentMode === 'galaxy' || currentMode === 'trails') setMode('still');
    });
  });

  /* ---------------- PC 鼠标视差（rAF 节流，仅作用于媒体层外层） ----------------
   * 修复①④：pointermove 绑 document（root 有 pointer-events:none 收不到事件）；
   *           位移幅度读 CSS 变量 --wq-parallax，不再硬编码 14/10。 */
  var tx = 0, ty = 0, cx = 0, cy = 0, raf = 0;
  var parallaxPx = 14;
  try {
    var pv = parseFloat(getComputedStyle(root).getPropertyValue('--wq-parallax'));
    if (isFinite(pv)) parallaxPx = pv;
  } catch (e) {}
  function parallaxLoop() {
    cx += (tx - cx) * 0.08;
    cy += (ty - cy) * 0.08;
    var layer = root.querySelector('.wq-sky__layer.is-active');
    if (layer && cfg.parallax && !isMobile() && !prefersReducedMotion()) {
      layer.style.transform = 'translate3d(' + (-cx * parallaxPx).toFixed(2) + 'px,' + (-cy * parallaxPx * 0.71).toFixed(2) + 'px,0) scale(1.045)';
    } else if (layer) {
      layer.style.transform = '';
    }
    raf = requestAnimationFrame(parallaxLoop);
  }
  function resetParallax() {
    tx = ty = cx = cy = 0;
    var layer = root.querySelector('.wq-sky__layer.is-active');
    if (layer) layer.style.transform = '';
  }
  function onPointerMove(e) {
    if (!cfg.parallax || isMobile() || prefersReducedMotion()) return;
    tx = e.clientX / window.innerWidth - 0.5;
    ty = e.clientY / window.innerHeight - 0.5;
  }
  document.addEventListener('pointermove', onPointerMove, { passive: true });
  if (cfg.parallax && !isMobile() && !prefersReducedMotion()) {
    raf = requestAnimationFrame(parallaxLoop);
  }

  /* 修复⑤：断点变化（旋转屏幕 / 缩放窗口）时重新选源并恢复播放 */
  var mq = null, onBreakpoint = null;
  if (window.matchMedia) {
    mq = window.matchMedia('(max-width:' + cfg.mobileBreakpoint + 'px)');
    onBreakpoint = function () {
      applySources();
      if (currentMode === 'galaxy' && !document.hidden && !prefersReducedMotion()) playVideo(videoGalaxy);
      if (currentMode === 'trails' && !document.hidden && !prefersReducedMotion()) playVideo(videoTrails);
      resetParallax();
    };
    if (mq.addEventListener) mq.addEventListener('change', onBreakpoint);
    else if (mq.addListener) mq.addListener(onBreakpoint);
  }

  /* ---------------- 页面隐藏时暂停视频，省电省流量 ---------------- */
  document.addEventListener('visibilitychange', function () {
    if (document.hidden) { pauseVideo(videoGalaxy); pauseVideo(videoTrails); }
    else if (currentMode === 'galaxy') { playVideo(videoGalaxy); }
    else if (currentMode === 'trails') { playVideo(videoTrails); }
  });

  /* ---------------- 方案切换器（游客可见，woquan 站点已开启） ---------------- */
  if (cfg.switcher) {
    switcher = document.createElement('div');
    switcher.className = 'wq-sky-switcher';
    var modes = [
      ['galaxy', '银河'], ['trails', '星轨'], ['photo', '照片'], ['still', '静帧']
    ];
    modes.forEach(function (m) {
      var b = document.createElement('button');
      b.type = 'button';
      b.setAttribute('data-mode', m[0]);
      b.textContent = m[1];
      b.addEventListener('click', function () { setMode(m[0]); });
      switcher.appendChild(b);
    });
    document.body.appendChild(switcher);
  }

  /* ---------------- 初始化：减少动态偏好 → 静帧；否则用配置方案 ---------------- */
  if (prefersReducedMotion()) {
    setMode('still');
  } else {
    setMode(cfg.mode || 'galaxy');
  }

  /* ---------------- 对外 API ---------------- */
  window.WQStarrySky = {
    setMode: setMode,
    getMode: getMode,
    destroy: function () {
      if (raf) cancelAnimationFrame(raf);
      document.removeEventListener('pointermove', onPointerMove);
      if (mq) {
        if (mq.removeEventListener) mq.removeEventListener('change', onBreakpoint);
        else if (mq.removeListener) mq.removeListener(onBreakpoint);
      }
      pauseVideo(videoGalaxy); pauseVideo(videoTrails);
      if (root && root.parentNode) root.parentNode.removeChild(root);
      if (switcher && switcher.parentNode) switcher.parentNode.removeChild(switcher);
      window.__WQ_STARRY_INIT__ = false;
      delete window.WQStarrySky;
    }
  };
})();
