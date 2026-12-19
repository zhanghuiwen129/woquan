// ============================================================
// export.js — 数据导出
// 由 V166 后台拆分脚本从 admin/index.html 切出，内容与源文件逐字节一致
// ============================================================
import { downloadFile, registerActions, showToast } from './core.js';

// B4b 委托化：静态导出数据
registerActions({
    'do-export': () => doExport(),
});



// ============ 数据导出 ============
export function initExport() {
    // 默认设置日期为空时不需要额外初始化
}

export async function doExport() {
    const type = document.getElementById('export-type').value;
    const format = document.getElementById('export-format').value;
    // 安全：JWT 不再拼进 URL（?token= 后端已禁用，拼进去既无效又泄露到浏览器历史、
    // 代理与访问日志）。改为带鉴权头的 fetch 取 Blob，再用 objectURL 触发下载。
    const url = '/admin/export?type=' + encodeURIComponent(type) + '&format=' + encodeURIComponent(format);
    showToast('正在导出数据...');
    try {
        await downloadFile(url, 'hublog_' + type + '.' + format);
    } catch (e) {
        showToast('导出失败：' + e.message, 4000);
    }
}
