/**
 * 发布端自主定价（一期）· 通用付费设置卡片
 *
 * 六主题共用：在发布表单里动态注入一个「设为付费内容」折叠设置（开关 + 价格 + 试读比例），
 * 并暴露 window.HublogPaidPublish.collect() 供各主题发布请求体合并。
 *
 * 设计取舍：
 * - 全部内联样式，避免改动六套主题各自的 CSS；视觉走中性色，随深浅主题都能看清。
 * - 只做输入采集，价格区间/试读比例白名单一律由服务端权威校验（见 ContentPayService）。
 * - 未勾选收费时返回 { is_paid:false }，使编辑场景能显式取消收费。
 */
(function () {
  'use strict';
  if (window.HublogPaidPublish) return;

  var ATTR = 'data-hpay';
  var mounted = false;

  function el(tag, attrs, style, text) {
    var n = document.createElement(tag);
    if (attrs) Object.keys(attrs).forEach(function (k) { n.setAttribute(k, attrs[k]); });
    if (style) n.style.cssText = style;
    if (text) n.textContent = text;
    return n;
  }

  function makeUI() {
    var box = el('details', { 'data-hpay': '1' },
      'margin:12px 0;border:1px solid rgba(128,128,128,.28);border-radius:10px;'
      + 'background:rgba(128,128,128,.06);font-size:13px;overflow:hidden;');

    var summary = el('summary',
      null,
      'cursor:pointer;padding:10px 12px;font-weight:600;list-style:none;user-select:none;'
      + 'display:flex;align-items:center;gap:6px;',
      '设为付费内容（可选）');
    summary.appendChild(el('span', null, 'opacity:.6;font-weight:400;', '· 读者付款后解锁全文'));
    box.appendChild(summary);

    var body = el('div', null, 'padding:0 12px 12px;display:flex;flex-wrap:wrap;gap:12px;align-items:flex-end;');

    var onWrap = el('label', null, 'display:flex;align-items:center;gap:6px;cursor:pointer;');
    var on = el('input', { type: 'checkbox', 'data-hpay-on': '1' }, 'width:16px;height:16px;accent-color:#e0483c;');
    onWrap.appendChild(on);
    onWrap.appendChild(el('span', null, '', '开启收费'));
    body.appendChild(onWrap);

    var priceWrap = el('label', null, 'display:flex;flex-direction:column;gap:4px;');
    priceWrap.appendChild(el('span', null, 'opacity:.75;', '价格（元）'));
    var price = el('input', {
      type: 'number', min: '0.01', max: '999', step: '0.01', value: '9.9',
      'data-hpay-price': '1', placeholder: '0.01 - 999'
    }, 'width:130px;padding:7px 9px;border:1px solid rgba(128,128,128,.35);border-radius:8px;'
      + 'background:transparent;color:inherit;font-size:13px;');
    priceWrap.appendChild(price);
    body.appendChild(priceWrap);

    var previewWrap = el('label', null, 'display:flex;flex-direction:column;gap:4px;');
    previewWrap.appendChild(el('span', null, 'opacity:.75;', '免费试读'));
    var select = el('select', { 'data-hpay-preview': '1' },
      'padding:7px 9px;border:1px solid rgba(128,128,128,.35);border-radius:8px;'
      + 'background:transparent;color:inherit;font-size:13px;');
    [[0, '全文锁（不试读）'], [10, '前 10%'], [20, '前 20%'], [30, '前 30%'],
     [40, '前 40%'], [50, '前 50%'], [60, '前 60%'], [70, '前 70%'],
     [80, '前 80%'], [90, '前 90%']].forEach(function (pair) {
      var opt = el('option', { value: String(pair[0]) }, null, pair[1]);
      if (pair[0] === 30) opt.selected = true;
      select.appendChild(opt);
    });
    previewWrap.appendChild(select);
    body.appendChild(previewWrap);

    var sync = function () {
      price.disabled = !on.checked;
      select.disabled = !on.checked;
      priceWrap.style.opacity = on.checked ? '1' : '.5';
      previewWrap.style.opacity = on.checked ? '1' : '.5';
    };
    on.addEventListener('change', sync);
    sync();

    box.appendChild(body);
    return box;
  }

  function findAnchor() {
    var selectors = [
      '.publish-toolbar-row', '.write-actions', '.side-actions',
      '.publish-bar', '.submit-bar', '.qa-ask-form .submit-bar'
    ];
    for (var i = 0; i < selectors.length; i++) {
      var node = document.querySelector(selectors[i]);
      if (node && node.parentNode) return node;
    }
    return null;
  }

  function mount() {
    if (mounted) return;
    if (document.querySelector('[' + ATTR + '="1"]')) { mounted = true; return; }
    var anchor = findAnchor();
    if (!anchor) return; // 非发布页：静默跳过
    anchor.parentNode.insertBefore(makeUI(), anchor);
    mounted = true;
  }

  /** 供发布请求体合并：未开启返回 {is_paid:false}，开启返回 is_paid/price/preview_ratio */
  function collect() {
    var box = document.querySelector('[' + ATTR + '="1"]');
    if (!box) return null;
    var on = box.querySelector('[data-hpay-on]');
    if (!on || !on.checked) return { is_paid: false };
    var price = box.querySelector('[data-hpay-price]');
    var preview = box.querySelector('[data-hpay-preview]');
    return {
      is_paid: true,
      price: ((price && price.value) || '').trim(),
      preview_ratio: (preview && preview.value) || '30'
    };
  }

  window.HublogPaidPublish = { collect: collect, mount: mount };

  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', mount);
  else mount();
})();
