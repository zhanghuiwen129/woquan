/**
 * 二维码生成封装（基于 qrcode-generator，MIT，Kazuhiko Arase）
 * 依赖同目录 qrcode-lib.js 先加载。
 * 暴露：window.QRCodeSVG(text, options) -> SVG 字符串
 *   options: { size, margin, foreground, background }
 */
(function (global) {
    'use strict';

    global.QRCodeSVG = function (text, options) {
        options = options || {};
        var size = options.size || 200;
        var margin = options.margin != null ? options.margin : 4;
        var fg = options.foreground || '#111827';
        var bg = options.background || '#ffffff';

        if (typeof global.qrcode !== 'function') {
            throw new Error('qrcode-lib.js 未加载');
        }
        // typeNumber=0 自动选版本；纠错级别 M（支付 URL 足够可靠）
        var qr = global.qrcode(0, 'M');
        // UTF-8 支持：支付 URL 均为 ASCII，但保留通用性
        try {
            qr.addData(text, 'Byte');
        } catch (e) {
            qr = global.qrcode(0, 'M');
            qr.addData(unescape(encodeURIComponent(text)), 'Byte');
        }
        qr.make();

        var n = qr.getModuleCount();
        var dim = n + margin * 2;
        var parts = ['<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ' + dim + ' ' + dim + '" width="' + size + '" height="' + size + '" shape-rendering="crispEdges">'];
        parts.push('<rect width="' + dim + '" height="' + dim + '" fill="' + bg + '"/>');
        var path = '';
        for (var r = 0; r < n; r++) {
            for (var c = 0; c < n; c++) {
                if (qr.isDark(r, c)) {
                    path += 'M' + (c + margin) + ' ' + (r + margin) + 'h1v1h-1z';
                }
            }
        }
        parts.push('<path d="' + path + '" fill="' + fg + '"/>');
        parts.push('</svg>');
        return parts.join('');
    };
})(window);
