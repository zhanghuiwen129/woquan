/* 动态星空主页：悬停节点时把 SSR 直出的简介卡片放进 fixed 浮层。
 * 浮层可悬停、底部链接可点击进入详情；节点与浮层之间用短暂延迟桥接，
 * 避免鼠标从节点移向弹窗的十几像素空隙时弹窗立刻消失。
 * 不加载本脚本时，节点内的 CSS 回退弹窗同样可悬停、可点击。 */
(() => {
    'use strict';

    const layer = document.getElementById('dyn-tip-layer');
    if (!layer) return;
    const inners = document.querySelectorAll('.dyn-node-inner');
    if (!inners.length) return;

    const HIDE_DELAY = 260;
    let activeInner = null;
    let hideTimer = null;

    function cancelHide() {
        if (hideTimer) { clearTimeout(hideTimer); hideTimer = null; }
    }

    function hide() {
        cancelHide();
        if (activeInner) activeInner.classList.remove('is-tip-open');
        activeInner = null;
        layer.replaceChildren();
    }

    function scheduleHide() {
        cancelHide();
        hideTimer = setTimeout(hide, HIDE_DELAY);
    }

    function place(anchor) {
        const tip = layer.firstElementChild;
        if (!tip) return;
        const rect = anchor.getBoundingClientRect();
        const width = tip.offsetWidth || 246;
        const height = tip.offsetHeight || 140;
        const gap = 14;
        const pad = 12;

        let x = rect.right + gap;
        if (x + width > window.innerWidth - pad) x = rect.left - width - gap;
        x = Math.max(pad, Math.min(x, window.innerWidth - width - pad));

        let y = rect.top + rect.height / 2 - height / 2;
        y = Math.max(pad, Math.min(y, window.innerHeight - height - pad));

        layer.style.transform = 'translate(' + Math.round(x) + 'px, ' + Math.round(y) + 'px)';
    }

    function show(inner) {
        const anchor = inner.querySelector('.dyn-orbit-node');
        const tip = inner.querySelector('.dyn-node-tip');
        if (!anchor || !tip) return;
        cancelHide();
        if (activeInner && activeInner !== inner) activeInner.classList.remove('is-tip-open');
        activeInner = inner;
        // is-tip-open 隐藏节点内原版，并让旋转保持暂停（键盘聚焦时也生效）
        inner.classList.add('is-tip-open');
        const clone = tip.cloneNode(true);
        clone.removeAttribute('id');
        layer.replaceChildren(clone);
        place(anchor);
    }

    inners.forEach((inner) => {
        const anchor = inner.querySelector('.dyn-orbit-node');
        if (!anchor) return;
        anchor.addEventListener('pointerenter', () => show(inner));
        anchor.addEventListener('pointerleave', scheduleHide);
        anchor.addEventListener('focus', () => show(inner));
        anchor.addEventListener('blur', scheduleHide);
    });

    // 鼠标进入弹窗（含其中的详情链接）时取消隐藏，离开弹窗再延时关闭
    layer.addEventListener('pointerenter', cancelHide);
    layer.addEventListener('pointerleave', scheduleHide);
    layer.addEventListener('focusin', cancelHide);
    layer.addEventListener('focusout', scheduleHide);
    layer.addEventListener('click', hide);

    window.addEventListener('resize', () => {
        if (activeInner) place(activeInner.querySelector('.dyn-orbit-node'));
    }, { passive: true });
    window.addEventListener('scroll', () => {
        if (activeInner) place(activeInner.querySelector('.dyn-orbit-node'));
    }, { passive: true });
})();
