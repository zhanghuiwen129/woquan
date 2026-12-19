// ============================================================
// dashboard.js — 数据概览 + 系统升级
// 由 V166 后台拆分脚本从 admin/index.html 切出，内容与源文件逐字节一致
// ============================================================
import { BASE_URL, escapeHtml, registerActions, request, showToast, confirmModal } from './core.js';

// B4b 委托化：静态重新检测版本 / 立即升级 / 执行回滚
registerActions({
    'check-version': () => checkVersion(),
    'do-upgrade': () => doUpgrade(),
    'do-rollback': () => doRollback(),
    'compare-upload': () => compareUpload(),
    'online-preflight': () => onlinePreflight(),
    'online-compare': () => onlineCompare(),
    'online-run': () => onlineRun(),
    'manual-backup': () => manualBackup(),
    'auto-backup-now': () => autoBackupNow(),
    'cleanup-backups': () => cleanupBackups(),
});



export async function loadDashboard() {
    try {
        const data = await request('/admin/dashboard');
        const stats = [
            { label: '总用户', icon: 'users',      value: data.users.total,    today: data.users.today },
            { label: '总动态', icon: 'file-text',  value: data.posts.total,    today: data.posts.today },
            { label: '总评论', icon: 'comment',    value: data.comments.total, today: data.comments.today },
            { label: '总点赞', icon: 'heart',      value: data.likes.total,    today: data.likes.today },
        ];
        document.getElementById('stats-grid').innerHTML = stats.map(s => `
            <div class="stat-card">
                <div class="stat-card-top">
                    <span class="stat-icon"><i data-icon="${escapeHtml(s.icon)}"></i></span>
                    <span class="stat-trend">今日 +${escapeHtml(String(s.today))}</span>
                </div>
                <div class="stat-value">${escapeHtml(String(s.value))}</div>
                <div class="stat-label">${escapeHtml(s.label)}</div>
            </div>`).join('');
        if (data.version) {
            document.getElementById('version-current').textContent = data.version.current;
            document.getElementById('version-latest').textContent = data.version.latest;
            const tip = document.getElementById('version-tip');
            const link = document.getElementById('version-link');
            if (data.version.has_new) {
                tip.innerHTML = '<span class="badge badge-danger">发现新版本</span>';
                link.style.display = 'inline-block';
            } else if (data.version.fetched) {
                tip.textContent = '当前已是最新版本';
                link.style.display = 'none';
            } else {
                tip.textContent = '无法获取远程版本';
                link.style.display = 'none';
            }
        }
        if (data.server) {
            document.getElementById('server-php').textContent = data.server.php_version;
            document.getElementById('server-os').textContent = data.server.os;
            document.getElementById('server-software').textContent = data.server.server_software;
            document.getElementById('server-mysql').textContent = data.server.mysql_version;
            document.getElementById('server-upload').textContent = data.server.upload_max_filesize;
            document.getElementById('server-post').textContent = data.server.post_max_size;
            document.getElementById('server-execution').textContent = data.server.max_execution_time + 's';
            document.getElementById('server-memory').textContent = data.server.memory_limit;
            document.getElementById('server-disk').textContent = data.server.disk_free;
        }
        if (Array.isArray(data.capabilities)) {
            const grid = document.getElementById('integration-status-grid');
            grid.replaceChildren();
            for (const c of data.capabilities) {
                const item = document.createElement('div');
                const label = document.createElement('strong');
                label.textContent = c.label;
                const state = document.createElement('div');
                const dot = document.createElement('span');
                dot.style.cssText = 'display:inline-block;width:8px;height:8px;border-radius:50%;margin-right:6px;background:'
                    + (c.ok ? 'var(--success, #2e7d32)' : 'var(--danger, #c62828)');
                state.appendChild(dot);
                state.appendChild(document.createTextNode(c.ok ? '已就绪' : '未就绪'));
                const reason = document.createElement('div');
                reason.style.cssText = 'margin-top:4px;color:var(--text-muted);font-size:12px;line-height:1.5;';
                reason.textContent = c.reason;
                item.append(label, state, reason);
                grid.appendChild(item);
            }
        }
    } catch(e) { showToast(e.message); if(e.message.includes('权限')) location.href=BASE_URL+'/'; }
}

// ===== P1：在线升级 / 备份入口 =====
function onlineRef() {
    return (document.getElementById('online-ref')?.value || '').trim();
}
function onlineQuery() {
    const ref = onlineRef();
    return ref ? '?ref=' + encodeURIComponent(ref) : '';
}
function setBusy(id, busy, text) {
    const btn = document.getElementById(id);
    if (!btn) return;
    btn.disabled = busy;
    if (text) btn.textContent = text;
}
function renderReport(host, data, label) {
    if (!host) return;
    const s = (data && data.summary) || {};
    const parts = [];
    if (s.added) parts.push(s.added + ' 新增');
    if (s.modified) parts.push(s.modified + ' 修改');
    if (s.removed) parts.push(s.removed + ' 待删除');
    if (s.protected) parts.push(s.protected + ' 受保护');
    const source = (data && data.source) || {};
    host.innerHTML = '<span style="color:var(--primary);">' + escapeHtml(label) + '完成：'
        + escapeHtml(parts.length ? parts.join('，') : '无差异') + '</span>'
        + (source.ref ? '<br><small>来源：' + escapeHtml(source.ref) + '</small>' : '');
}

/** 上传包只看差异，不执行升级 */
export async function compareUpload() {
    const input = document.getElementById('upgrade-package');
    if (!input.files || !input.files[0]) { showToast('请先选择升级包'); return; }
    const host = document.getElementById('upgrade-compare-result');
    setBusy('btn-compare-upload', true, '分析中...');
    host.textContent = '正在分析升级包差异...';
    try {
        const formData = new FormData();
        formData.append('package', input.files[0]);
        const data = await request('/admin/upgrade-compare', { method: 'POST', body: formData, isFormData: true, timeout: 600000 });
        renderReport(host, data, '差异分析');
        showToast('差异分析完成', 3000);
    } catch (e) {
        host.textContent = '差异分析失败：' + e.message;
        showToast(e.message || '差异分析失败', 4000);
    } finally {
        setBusy('btn-compare-upload', false, '只看差异');
    }
}

export async function onlinePreflight() {
    const host = document.getElementById('online-preflight-result');
    setBusy('btn-online-preflight', true, '预检中...');
    host.textContent = '正在读取远程仓库信息...';
    try {
        const data = await request('/admin/upgrade/online-preflight' + onlineQuery(), { timeout: 120000 });
        const src = (data && data.source) || {};
        const remote = (data && data.remote) || {};
        const local = (data && data.local) || {};
        host.innerHTML = '<span style="color:var(--primary);">预检完成</span><br><small>'
            + '来源：' + escapeHtml(src.provider || '-') + ' / ' + escapeHtml(src.owner || '-') + '/' + escapeHtml(src.repo || '-')
            + ' · 分支：' + escapeHtml(src.branch || '-') + '<br>'
            + '远程 Commit：' + escapeHtml(remote.commit || '-') + ' · ' + escapeHtml(remote.date || '-') + '<br>'
            + '本地版本：' + escapeHtml(local.version || '-')
            + '</small>';
    } catch (e) {
        host.textContent = '预检失败：' + e.message;
        showToast(e.message || '预检失败', 4000);
    } finally {
        setBusy('btn-online-preflight', false, '远程预检');
    }
}

export async function onlineCompare() {
    const host = document.getElementById('online-compare-result');
    setBusy('btn-online-compare', true, '下载并比对...');
    host.textContent = '正在下载远程源码并比对文件（可能需要几分钟）...';
    try {
        const data = await request('/admin/upgrade/online-compare' + onlineQuery(), { timeout: 600000 });
        renderReport(host, data, '在线差异分析');
        showToast('差异分析完成', 3000);
    } catch (e) {
        host.textContent = '在线差异分析失败：' + e.message;
        showToast(e.message || '差异分析失败', 4000);
    } finally {
        setBusy('btn-online-compare', false, '差异预览');
    }
}

export async function onlineRun() {
    if (!await confirmModal('即将从远程仓库拉取源码并覆盖本站代码、执行数据库迁移。系统会自动备份，但强烈建议先手动备份一次并确认差异预览无异常。确定继续吗？')) return;
    const host = document.getElementById('online-run-result');
    setBusy('btn-online-run', true, '升级中，请勿关闭页面...');
    host.textContent = '正在下载、备份并升级...';
    try {
        const data = await request('/admin/upgrade/online-run' + onlineQuery(), { method: 'POST', timeout: 600000 });
        host.textContent = '在线升级成功：' + (data.message || '已完成');
        showToast('在线升级成功', 4000);
    } catch (e) {
        host.textContent = '在线升级失败：' + e.message;
        showToast(e.message || '在线升级失败', 4000);
    } finally {
        setBusy('btn-online-run', false, '执行在线升级');
    }
}

export async function manualBackup() {
    const host = document.getElementById('backup-result');
    setBusy('btn-manual-backup', true, '备份中...');
    host.textContent = '正在创建数据备份...';
    try {
        const data = await request('/admin/backup', { method: 'POST', timeout: 300000 });
        host.innerHTML = '<span style="color:var(--primary);">备份成功</span><br><small>'
            + escapeHtml(data.filename || '') + ' · ' + escapeHtml(String(data.filesize_bytes || 0)) + ' 字节<br>'
            + escapeHtml(data.note || '') + '</small>';
        showToast('备份成功', 3000);
    } catch (e) {
        host.textContent = '备份失败：' + e.message;
        showToast(e.message || '备份失败', 4000);
    } finally {
        setBusy('btn-manual-backup', false, '立即手动备份');
    }
}

export async function autoBackupNow() {
    const host = document.getElementById('auto-backup-result');
    setBusy('btn-auto-backup-now', true, '执行中...');
    host.textContent = '正在按自动备份策略执行...';
    try {
        const data = await request('/admin/backup/auto', { method: 'POST', timeout: 300000 });
        const backup = (data && data.backup) || {};
        host.textContent = '自动备份完成：' + (backup.message || backup.filename || '已生成') + ' · 保留 ' + (data.kept_count ?? '-') + ' 份';
        showToast('自动备份完成', 3000);
    } catch (e) {
        host.textContent = '自动备份失败：' + e.message;
        showToast(e.message || '自动备份失败', 4000);
    } finally {
        setBusy('btn-auto-backup-now', false, '执行一次自动备份');
    }
}

export async function cleanupBackups() {
    if (!await confirmModal('确定清理超出保留数量的旧备份吗？此操作不可撤销。')) return;
    const host = document.getElementById('cleanup-backup-result');
    setBusy('btn-cleanup-backups', true, '清理中...');
    host.textContent = '正在清理旧备份...';
    try {
        const data = await request('/admin/backup/cleanup', { method: 'POST', timeout: 120000 });
        host.textContent = data.message || ('已清理 ' + (data.deleted ?? 0) + ' 个旧备份');
        showToast('旧备份已清理', 3000);
    } catch (e) {
        host.textContent = '清理失败：' + e.message;
        showToast(e.message || '清理失败', 4000);
    } finally {
        setBusy('btn-cleanup-backups', false, '清理旧备份');
    }
}

export async function checkVersion() {
    document.getElementById('current-version').textContent = '检测中...';
    document.getElementById('latest-version').textContent = '-';
    document.getElementById('version-message').textContent = '';
    document.getElementById('download-link').style.display = 'none';
    try {
        const data = await request('/admin/version-check');
        document.getElementById('current-version').textContent = data.current;
        document.getElementById('latest-version').textContent = data.latest;
        if (data.has_new) {
            document.getElementById('version-message').innerHTML = '<span style="color:var(--danger);font-weight:600;">发现新版本，请前往 Gitee 下载升级包</span>';
            const link = document.getElementById('download-link');
            link.href = data.download_url || data.release_page;
            link.style.display = 'inline-block';
        } else {
            document.getElementById('version-message').textContent = data.message || '当前已是最新版本';
        }
    } catch(e) {
        document.getElementById('version-message').textContent = '检测失败：' + e.message;
    }
}

export async function doUpgrade() {
    const input = document.getElementById('upgrade-package');
    if (!input.files || !input.files[0]) {
        showToast('请选择升级包');
        return;
    }
    if (!await confirmModal('升级前系统会自动备份数据库与代码文件，确定继续吗？')) return;

    const btn = document.getElementById('btn-upgrade');
    const result = document.getElementById('upgrade-result');
    btn.disabled = true;
    btn.textContent = '升级中，请勿关闭页面...';
    result.innerHTML = '<span style="color:var(--text-secondary);">正在备份并升级，请稍候...</span>';

    try {
        const formData = new FormData();
        formData.append('package', input.files[0]);
        // 统一走 core.request：Cookie 模式（无 Bearer）自动带 X-CSRF-Token，
        // 避免「Bearer null」阻断后端 Cookie 回退识别；升级耗时，超时放宽到 10 分钟
        const data = await request('/admin/upgrade', { method: 'POST', body: formData, isFormData: true, timeout: 600000 });
        result.innerHTML = `<span style="color:var(--primary);">升级成功！${escapeHtml(data.message)}</span><br><small>数据库备份：${escapeHtml(data.db_backup)}<br>代码备份：${escapeHtml(data.code_backup)}</small>`;
        showToast('升级成功');
    } catch(e) {
        result.innerHTML = `<span style="color:var(--danger);">升级失败：${escapeHtml(e.message)}</span>`;
        showToast('升级失败');
    } finally {
        btn.disabled = false;
        btn.textContent = '立即升级';
    }
}

export async function doRollback() {
    if (!await confirmModal('确定要回滚到最近一次升级前的备份吗？当前数据将被覆盖。')) return;

    const btn = document.getElementById('btn-rollback');
    const result = document.getElementById('rollback-result');
    btn.disabled = true;
    btn.textContent = '回滚中...';
    result.innerHTML = '<span style="color:var(--text-secondary);">正在恢复备份...</span>';

    try {
        // 统一走 core.request（与 doUpgrade 同因：修 Cookie 模式鉴权 + CSRF 头）；回滚耗时放宽到 10 分钟
        const data = await request('/admin/rollback', { method: 'POST', timeout: 600000 });
        result.innerHTML = `<span style="color:var(--primary);">回滚成功！${escapeHtml(data.message)}</span>`;
        showToast('回滚成功');
    } catch(e) {
        result.innerHTML = `<span style="color:var(--danger);">回滚失败：${escapeHtml(e.message)}</span>`;
        showToast('回滚失败');
    } finally {
        btn.disabled = false;
        btn.textContent = '执行回滚';
    }
}