// ============================================================
// stats-panel.js — 访客记录面板（插件自带，挂载到后台「概览与数据 → 数据统计」）
// 核心 stats.js 仅在插件启用时动态 import 本模块；禁用后零渲染、零请求。
// ============================================================
import { request, escapeHtml, showToast } from '../../admin/js/core.js';

const SOURCE_LABELS = { direct: '直接访问', search: '搜索引擎', external: '外部链接', internal: '站内跳转' };
const DEVICE_LABELS = { desktop: '桌面端', mobile: '手机端', tablet: '平板', bot: '爬虫' };
let state = { startDate: '', endDate: '', page: 1, limit: 20, filters: {}, bound: false };

function pad(n) { return String(n).padStart(2, '0'); }
function dateStr(d) { return d.getFullYear() + '-' + pad(d.getMonth() + 1) + '-' + pad(d.getDate()); }
function defaultStart() {
    const d = new Date(); d.setDate(d.getDate() - 29); return dateStr(d);
}
function todayStr() { return dateStr(new Date()); }
function fmt(n) { return Number(n || 0).toLocaleString('zh-CN'); }
function pct(part, total) { return total > 0 ? (part / total * 100).toFixed(1) + '%' : '0.0%'; }
function bar(part, total) {
    const w = total > 0 ? Math.min(100, part / total * 100) : 0;
    return `<span class="vt-bar"><span style="width:${w.toFixed(1)}%"></span></span>`;
}
function dur(sec) {
    sec = Number(sec || 0);
    if (sec < 60) return sec + '秒';
    if (sec < 3600) return Math.floor(sec / 60) + '分' + (sec % 60) + '秒';
    return Math.floor(sec / 3600) + '时' + Math.floor((sec % 3600) / 60) + '分';
}
function emptyRow(cols) {
    return `<tr><td colspan="${cols}" style="text-align:center;padding:30px;color:var(--text-muted);">暂无访客记录</td></tr>`;
}

/** 由核心 stats.js 调用；未启用/未安装时静默隐藏 */
export async function mountVisitorPanel(host, options = {}) {
    if (!host) return;
    if (!document.getElementById('vt-panel-style')) {
        const style = document.createElement('style');
        style.id = 'vt-panel-style';
        style.textContent = '.vt-bar{display:inline-block;width:52px;height:6px;border-radius:4px;background:var(--surface-3);vertical-align:middle;margin-right:6px;overflow:hidden}'
            + '.vt-bar>span{display:block;height:100%;background:var(--primary);border-radius:4px}';
        document.head.appendChild(style);
    }
    let probe = null;
    try {
        probe = await request('/visitor-tracker/admin/enabled');
    } catch (e) {
        host.innerHTML = '';
        return;
    }
    if (!probe || !probe.enabled) {
        host.innerHTML = '';
        return;
    }
    state.startDate = options.startDate || defaultStart();
    state.endDate = options.endDate || todayStr();
    state.page = 1;
    state.filters = {};
    if (!state.bound) {
        bindEvents(host);
        state.bound = true;
    }
    host.innerHTML = skeleton();
    await Promise.all([loadOverview(host), loadLogs(host)]);
}

function skeleton() {
    return `
    <div class="card" id="vt-panel" style="margin-top:20px;">
        <div class="card-head">
            <h3><i data-icon="activity"></i>访客记录 · 网站统计</h3>
            <div class="card-head-actions">
                <button class="btn btn-sm" data-vt-action="range" data-range="today">今日</button>
                <button class="btn btn-sm" data-vt-action="range" data-range="yesterday">昨日</button>
                <button class="btn btn-sm" data-vt-action="range" data-range="7d">近7天</button>
                <button class="btn btn-sm" data-vt-action="range" data-range="30d">近30天</button>
                <button class="btn btn-sm" data-vt-action="refresh"><i data-icon="refresh"></i>刷新</button>
                <button class="btn btn-sm" data-vt-action="prune"><i data-icon="broom"></i>清理旧记录</button>
                <button class="btn btn-sm" data-vt-action="clear"><i data-icon="trash"></i>清空</button>
            </div>
        </div>
        <div class="toolbar" style="margin-bottom:14px;">
            <label>统计区间</label>
            <input type="date" class="form-input" id="vt-start" value="${state.startDate}">
            <label>至</label>
            <input type="date" class="form-input" id="vt-end" value="${state.endDate}">
            <button class="btn btn-primary btn-sm" data-vt-action="apply-range"><i data-icon="search"></i>查询</button>
            <span id="vt-range-tip" style="font-size:12px;color:var(--text-muted);margin-left:auto;">数据由访客记录插件提供</span>
        </div>
        <div id="vt-summary" class="stats-grid"></div>
    </div>
    <div class="card">
        <h3><i data-icon="chart"></i>访客访问趋势（PV / UV）</h3>
        <div style="width:100%;overflow-x:auto;"><svg id="vt-trend" viewBox="0 0 680 260" style="width:100%;min-width:420px;height:260px;"></svg></div>
        <div style="display:flex;gap:16px;font-size:12px;color:var(--text-secondary);margin-top:6px;">
            <span><i style="display:inline-block;width:10px;height:3px;background:var(--primary);vertical-align:middle;margin-right:5px;"></i>浏览量 PV</span>
            <span><i style="display:inline-block;width:10px;height:3px;background:#10b981;vertical-align:middle;margin-right:5px;"></i>独立访客 UV</span>
        </div>
    </div>
    <div class="card">
        <h3><i data-icon="clock"></i>24 小时访问分布</h3>
        <div style="width:100%;overflow-x:auto;"><svg id="vt-hourly" viewBox="0 0 680 190" style="width:100%;min-width:420px;height:190px;"></svg></div>
    </div>
    <div class="section-grid stats-two-col">
        <div class="card">
            <h3><i data-icon="pie"></i>来源分析</h3>
            <table><thead><tr><th>来源类型</th><th>PV</th><th>UV</th><th>占比</th></tr></thead><tbody id="vt-sources"></tbody></table>
            <div id="vt-source-detail" style="margin-top:16px;"></div>
        </div>
        <div class="card">
            <h3><i data-icon="monitor"></i>访客终端分布</h3>
            <div id="vt-devices"></div>
        </div>
    </div>
    <div class="card">
        <h3><i data-icon="file-text"></i>访问页面 TOP 20</h3>
        <div class="table-scroll">
            <table><thead><tr><th>页面路径</th><th>页面标题</th><th>PV</th><th>UV</th><th>平均停留</th></tr></thead><tbody id="vt-pages"></tbody></table>
        </div>
    </div>
    <div class="card" id="vt-region-card" style="display:none;">
        <h3><i data-icon="globe"></i>地域分布</h3>
        <table><thead><tr><th>地区</th><th>PV</th><th>UV</th><th>占比</th></tr></thead><tbody id="vt-regions"></tbody></table>
    </div>
    <div class="card">
        <div class="card-head">
            <h3><i data-icon="list"></i>访客访问明细</h3>
            <div class="card-head-actions">
                <input type="text" class="form-input" id="vt-keyword" placeholder="搜索路径 / 标题 / 来源 / IP" style="width:220px;">
                <select class="form-input" id="vt-filter-source" style="width:130px;">
                    <option value="">全部来源</option>
                    <option value="direct">直接访问</option>
                    <option value="search">搜索引擎</option>
                    <option value="external">外部链接</option>
                    <option value="internal">站内跳转</option>
                </select>
                <select class="form-input" id="vt-filter-device" style="width:120px;">
                    <option value="">全部终端</option>
                    <option value="desktop">桌面端</option>
                    <option value="mobile">手机端</option>
                    <option value="tablet">平板</option>
                    <option value="bot">爬虫</option>
                </select>
                <button class="btn btn-sm btn-primary" data-vt-action="filter"><i data-icon="filter"></i>筛选</button>
                <button class="btn btn-sm" data-vt-action="export"><i data-icon="download"></i>导出 CSV</button>
            </div>
        </div>
        <div class="table-scroll">
            <table>
                <thead><tr><th>访问时间</th><th>访客ID</th><th>IP</th><th>来源</th><th>访问页面</th><th>终端 / 系统 / 浏览器</th><th>停留</th><th>标记</th></tr></thead>
                <tbody id="vt-logs"></tbody>
            </table>
        </div>
        <div id="vt-pager" style="display:flex;align-items:center;justify-content:space-between;gap:10px;margin-top:14px;font-size:12.5px;color:var(--text-secondary);"></div>
    </div>`;
}

async function loadOverview(host) {
    try {
        const data = await request('/visitor-tracker/admin/overview?start_date=' + encodeURIComponent(state.startDate)
            + '&end_date=' + encodeURIComponent(state.endDate));
        renderOverview(host, data);
    } catch (e) {
        const el = host.querySelector('#vt-summary');
        if (el) el.innerHTML = `<div style="color:var(--text-muted);padding:20px;">访客统计加载失败：${escapeHtml(e.message)}</div>`;
    }
}

function renderOverview(host, data) {
    const s = data.summary || {};
    const el = host.querySelector('#vt-summary');
    if (el) {
        el.innerHTML = [
            ['今日浏览量 PV', fmt(s.today_pv), '今日独立访客 ' + fmt(s.today_uv)],
            ['今日独立访客 UV', fmt(s.today_uv), '今日独立 IP ' + fmt(s.today_ip)],
            ['今日独立 IP', fmt(s.today_ip), '今日新访客 ' + fmt(s.today_new_uv)],
            ['当前在线', fmt(s.online), '近 5 分钟活跃访客'],
            ['区间浏览量', fmt(s.period_pv), data.start_date + ' ~ ' + data.end_date],
            ['区间独立访客', fmt(s.period_uv), '新访客 ' + fmt(s.period_new_uv)],
            ['平均停留时长', dur(s.avg_duration), '按访问次数计算'],
            ['累计浏览量', fmt(s.total_pv), '历史总计'],
        ].map(([label, value, hint]) => `
            <div class="stat-card">
                <div class="stat-value">${value}</div>
                <div class="stat-label">${escapeHtml(label)}</div>
                <div class="stat-hint">${escapeHtml(hint)}</div>
            </div>`).join('');
    }
    const tip = host.querySelector('#vt-range-tip');
    if (tip) tip.textContent = data.start_date + ' 至 ' + data.end_date + ' · 数据由访客记录插件提供';

    renderTrend(host.querySelector('#vt-trend'), data.trend || []);
    renderHourly(host.querySelector('#vt-hourly'), data.hourly || []);
    renderSources(host, data);
    renderDevices(host, data);
    renderPages(host, data.pages || []);
    const regions = data.regions || [];
    const regionCard = host.querySelector('#vt-region-card');
    if (regionCard) {
        regionCard.style.display = regions.length ? '' : 'none';
        const body = host.querySelector('#vt-regions');
        if (body) {
            const total = regions.reduce((a, r) => a + (Number(r.pv) || 0), 0);
            body.innerHTML = regions.map(r => `<tr>
                <td data-label="地区">${escapeHtml(r.region || '未知')}</td>
                <td data-label="PV">${fmt(r.pv)}</td>
                <td data-label="UV">${fmt(r.uv)}</td>
                <td data-label="占比">${bar(Number(r.pv) || 0, total)} ${pct(Number(r.pv) || 0, total)}</td>
            </tr>`).join('');
        }
    }
}

function renderTrend(svg, trend) {
    if (!svg) return;
    const W = 680, H = 260, padL = 48, padR = 18, padT = 18, padB = 36;
    const cw = W - padL - padR, ch = H - padT - padB;
    if (!trend.length) {
        svg.innerHTML = `<text x="${W / 2}" y="${H / 2}" text-anchor="middle" fill="var(--text-muted)" font-size="13">该区间暂无访问数据</text>`;
        return;
    }
    const max = Math.max(...trend.map(d => Math.max(Number(d.pv) || 0, Number(d.uv) || 0)), 1);
    const step = cw / Math.max(trend.length - 1, 1);
    const x = i => padL + i * step;
    const y = v => padT + ch - (Number(v) || 0) / max * ch;
    let grid = '';
    for (let i = 0; i <= 4; i++) {
        const gy = padT + ch / 4 * i;
        grid += `<line x1="${padL}" y1="${gy}" x2="${W - padR}" y2="${gy}" stroke="var(--border)" stroke-width="1"/>`;
        grid += `<text x="${padL - 8}" y="${gy + 4}" text-anchor="end" fill="var(--text-muted)" font-size="10">${Math.round(max - max / 4 * i)}</text>`;
    }
    let labels = '';
    const stepLabel = Math.ceil(trend.length / 10);
    trend.forEach((d, i) => {
        if (i % stepLabel === 0 || i === trend.length - 1) {
            labels += `<text x="${x(i)}" y="${H - padB + 18}" text-anchor="middle" fill="var(--text-muted)" font-size="10">${escapeHtml(String(d.date || '').slice(5))}</text>`;
        }
    });
    const line = (key, color, fill) => {
        const pts = trend.map((d, i) => `${x(i)},${y(d[key])}`).join(' ');
        const path = 'M ' + trend.map((d, i) => `${x(i)} ${y(d[key])}`).join(' L ');
        const area = trend.length > 1 ? path + ` L ${x(trend.length - 1)} ${padT + ch} L ${padL} ${padT + ch} Z` : '';
        return (fill ? `<path d="${area}" fill="${fill}"/>` : '')
            + `<polyline points="${pts}" fill="none" stroke="${color}" stroke-width="2" stroke-linejoin="round"/>`
            + trend.map((d, i) => `<circle cx="${x(i)}" cy="${y(d[key])}" r="2.6" fill="${color}"><title>${escapeHtml(d.date)} ${key === 'pv' ? 'PV' : 'UV'}: ${fmt(d[key])}</title></circle>`).join('');
    };
    svg.innerHTML = grid + labels
        + line('pv', 'var(--primary)', 'rgba(37,99,235,0.08)')
        + line('uv', '#10b981', '');
}

function renderHourly(svg, hourly) {
    if (!svg) return;
    const W = 680, H = 190, padL = 40, padR = 12, padT = 16, padB = 30;
    const cw = W - padL - padR, ch = H - padT - padB;
    const max = Math.max(...hourly.map(h => Number(h.pv) || 0), 1);
    const bw = cw / 24;
    let bars = '';
    hourly.forEach((h, i) => {
        const pv = Number(h.pv) || 0;
        const bh = pv / max * ch;
        const bx = padL + i * bw + 2;
        const by = padT + ch - bh;
        bars += `<rect x="${bx.toFixed(1)}" y="${by.toFixed(1)}" width="${(bw - 4).toFixed(1)}" height="${Math.max(bh, pv ? 2 : 0).toFixed(1)}" rx="2" fill="var(--primary)" opacity="0.85"><title>${pad(i)}:00 PV ${fmt(pv)} / UV ${fmt(h.uv)}</title></rect>`;
        if (i % 3 === 0) {
            bars += `<text x="${(bx + bw / 2 - 2).toFixed(1)}" y="${H - padB + 16}" text-anchor="middle" fill="var(--text-muted)" font-size="10">${pad(i)}时</text>`;
        }
    });
    let grid = '';
    for (let i = 0; i <= 3; i++) {
        const gy = padT + ch / 3 * i;
        grid += `<line x1="${padL}" y1="${gy}" x2="${W - padR}" y2="${gy}" stroke="var(--border)" stroke-width="1"/>`;
        grid += `<text x="${padL - 6}" y="${gy + 4}" text-anchor="end" fill="var(--text-muted)" font-size="10">${Math.round(max - max / 3 * i)}</text>`;
    }
    svg.innerHTML = grid + bars;
}

function renderSources(host, data) {
    const sources = data.sources || [];
    const body = host.querySelector('#vt-sources');
    const total = sources.reduce((a, s) => a + (Number(s.pv) || 0), 0);
    if (body) {
        body.innerHTML = sources.length ? sources.map(s => {
            const pv = Number(s.pv) || 0;
            const name = SOURCE_LABELS[s.source_type] || escapeHtml(s.source_type || '未知');
            return `<tr><td data-label="来源类型">${name}</td><td data-label="PV">${fmt(pv)}</td><td data-label="UV">${fmt(s.uv)}</td><td data-label="占比">${bar(pv, total)} ${pct(pv, total)}</td></tr>`;
        }).join('') : emptyRow(4);
    }
    const detail = host.querySelector('#vt-source-detail');
    if (!detail) return;
    const engines = data.engines || [];
    const referers = data.referers || [];
    let html = '';
    if (engines.length) {
        html += '<div style="font-size:12.5px;font-weight:600;color:var(--text-secondary);margin-bottom:6px;">搜索引擎明细</div>'
            + '<table><thead><tr><th>引擎</th><th>PV</th><th>UV</th></tr></thead><tbody>'
            + engines.map(e => `<tr><td data-label="引擎">${escapeHtml(e.search_engine)}</td><td data-label="PV">${fmt(e.pv)}</td><td data-label="UV">${fmt(e.uv)}</td></tr>`).join('')
            + '</tbody></table>';
    }
    if (referers.length) {
        html += '<div style="font-size:12.5px;font-weight:600;color:var(--text-secondary);margin:14px 0 6px;">外链域名 TOP 10</div>'
            + '<table><thead><tr><th>来源域名</th><th>PV</th><th>UV</th></tr></thead><tbody>'
            + referers.map(r => `<tr><td data-label="来源域名">${escapeHtml(r.referer_host)}</td><td data-label="PV">${fmt(r.pv)}</td><td data-label="UV">${fmt(r.uv)}</td></tr>`).join('')
            + '</tbody></table>';
    }
    detail.innerHTML = html;
}

function renderDevices(host, data) {
    const el = host.querySelector('#vt-devices');
    if (!el) return;
    const groups = [
        ['设备类型', data.devices || [], DEVICE_LABELS],
        ['操作系统', data.oses || [], {}],
        ['浏览器', data.browsers || [], {}],
    ];
    el.innerHTML = groups.map(([title, rows, labels]) => {
        const total = rows.reduce((a, r) => a + (Number(r.pv) || 0), 0);
        return `<div style="margin-bottom:16px;">
            <div style="font-size:12.5px;font-weight:600;color:var(--text-secondary);margin-bottom:6px;">${title}</div>
            <table><thead><tr><th>名称</th><th>PV</th><th>UV</th><th>占比</th></tr></thead><tbody>
            ${rows.length ? rows.map(r => {
                const pv = Number(r.pv) || 0;
                const key = String(r.device_type || r.os || r.browser || '');
                return `<tr><td data-label="名称">${escapeHtml(labels[key] || key || '未知')}</td><td data-label="PV">${fmt(pv)}</td><td data-label="UV">${fmt(r.uv)}</td><td data-label="占比">${bar(pv, total)} ${pct(pv, total)}</td></tr>`;
            }).join('') : emptyRow(4)}
            </tbody></table></div>`;
    }).join('');
}

function renderPages(host, pages) {
    const body = host.querySelector('#vt-pages');
    if (!body) return;
    body.innerHTML = pages.length ? pages.map(p => `<tr>
        <td data-label="页面路径" style="font-family:monospace;font-size:12px;">${escapeHtml(p.page_path || '/')}</td>
        <td data-label="页面标题">${escapeHtml(p.title || '-')}</td>
        <td data-label="PV">${fmt(p.pv)}</td>
        <td data-label="UV">${fmt(p.uv)}</td>
        <td data-label="平均停留">${dur(p.avg_duration)}</td>
    </tr>`).join('') : emptyRow(5);
}

async function loadLogs(host) {
    try {
        const q = new URLSearchParams({
            start_date: state.startDate,
            end_date: state.endDate,
            page: String(state.page),
            limit: String(state.limit),
        });
        Object.entries(state.filters).forEach(([k, v]) => { if (v) q.set(k, String(v)); });
        const data = await request('/visitor-tracker/admin/logs?' + q.toString());
        renderLogs(host, data);
    } catch (e) {
        const body = host.querySelector('#vt-logs');
        if (body) body.innerHTML = emptyRow(8);
    }
}

function renderLogs(host, data) {
    const rows = data.list || [];
    const body = host.querySelector('#vt-logs');
    if (body) {
        body.innerHTML = rows.length ? rows.map(r => {
            const src = r.source_type === 'search'
                ? ('搜索 · ' + (r.search_engine || '未知'))
                : (r.source_type === 'external' ? ('外链 · ' + (r.referer_host || '')) : (SOURCE_LABELS[r.source_type] || r.source_type));
            const tags = [];
            if (Number(r.is_new) === 1) tags.push('<span style="color:#10b981;">新访客</span>');
            if (Number(r.user_id) > 0) tags.push('<span style="color:var(--primary);">会员#' + Number(r.user_id) + '</span>');
            return `<tr>
                <td data-label="访问时间" style="font-size:12px;white-space:nowrap;">${escapeHtml(String(r.created_at || '').slice(0, 19))}</td>
                <td data-label="访客ID" style="font-family:monospace;font-size:12px;">${escapeHtml(r.visitor_id || '-')}</td>
                <td data-label="IP" style="font-family:monospace;font-size:12px;">${escapeHtml(r.ip || '-')}</td>
                <td data-label="来源" style="font-size:12px;">${escapeHtml(src || '直接访问')}</td>
                <td data-label="访问页面" style="font-size:12px;max-width:220px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;" title="${escapeHtml(r.page_title || r.page_path || '')}">${escapeHtml(r.page_path || '/')}</td>
                <td data-label="终端" style="font-size:12px;">${escapeHtml(DEVICE_LABELS[r.device_type] || r.device_type || '桌面端')} · ${escapeHtml(r.os || '未知')} · ${escapeHtml(r.browser || '未知')}</td>
                <td data-label="停留">${dur(r.duration_sec)}</td>
                <td data-label="标记" style="font-size:12px;">${tags.join(' / ') || '-'}</td>
            </tr>`;
        }).join('') : emptyRow(8);
    }
    const pager = host.querySelector('#vt-pager');
    if (pager) {
        const total = Number(data.total || 0), limit = Number(data.limit || state.limit);
        const pages = Math.max(1, Math.ceil(total / limit));
        pager.innerHTML = `<span>共 ${fmt(total)} 条记录 · 第 ${state.page} / ${pages} 页</span>
            <span style="display:flex;gap:6px;">
                <button class="btn btn-sm" data-vt-action="page" data-page="${Math.max(1, state.page - 1)}" ${state.page <= 1 ? 'disabled' : ''}>上一页</button>
                <button class="btn btn-sm" data-vt-action="page" data-page="${Math.min(pages, state.page + 1)}" ${state.page >= pages ? 'disabled' : ''}>下一页</button>
            </span>`;
    }
}

function bindEvents(host) {
    host.addEventListener('click', async (e) => {
        const btn = e.target.closest('[data-vt-action]');
        if (!btn) return;
        const action = btn.dataset.vtAction;
        const syncTopDates = () => {
            const s = document.getElementById('stats-start-date');
            const en = document.getElementById('stats-end-date');
            if (s) s.value = state.startDate;
            if (en) en.value = state.endDate;
        };
        if (action === 'range') {
            const r = btn.dataset.range;
            const end = new Date();
            let start = new Date();
            if (r === 'today') start = new Date();
            else if (r === 'yesterday') { start.setDate(start.getDate() - 1); end.setDate(end.getDate() - 1); }
            else if (r === '7d') start.setDate(start.getDate() - 6);
            else start.setDate(start.getDate() - 29);
            state.startDate = dateStr(start);
            state.endDate = dateStr(end);
            state.page = 1;
            const s = host.querySelector('#vt-start'), en = host.querySelector('#vt-end');
            if (s) s.value = state.startDate;
            if (en) en.value = state.endDate;
            syncTopDates();
            await Promise.all([loadOverview(host), loadLogs(host)]);
        } else if (action === 'apply-range') {
            const s = host.querySelector('#vt-start'), en = host.querySelector('#vt-end');
            state.startDate = (s && s.value) || defaultStart();
            state.endDate = (en && en.value) || todayStr();
            state.page = 1;
            syncTopDates();
            await Promise.all([loadOverview(host), loadLogs(host)]);
        } else if (action === 'refresh') {
            await Promise.all([loadOverview(host), loadLogs(host)]);
            showToast('访客统计已刷新');
        } else if (action === 'filter') {
            state.filters = {
                keyword: (host.querySelector('#vt-keyword')?.value || '').trim(),
                source_type: host.querySelector('#vt-filter-source')?.value || '',
                device_type: host.querySelector('#vt-filter-device')?.value || '',
            };
            state.page = 1;
            await loadLogs(host);
        } else if (action === 'page') {
            state.page = Math.max(1, parseInt(btn.dataset.page || '1', 10));
            await loadLogs(host);
        } else if (action === 'prune') {
            if (!window.confirm('确认清理超过保留天数的旧访客记录？此操作不可恢复。')) return;
            try {
                const res = await request('/visitor-tracker/admin/prune', { method: 'POST' });
                showToast('已清理 ' + (res.deleted || 0) + ' 条旧记录');
                await Promise.all([loadOverview(host), loadLogs(host)]);
            } catch (err) { showToast(err.message); }
        } else if (action === 'clear') {
            if (!window.confirm('确认清空全部访客记录？此操作不可恢复。')) return;
            try {
                const res = await request('/visitor-tracker/admin/clear', { method: 'POST' });
                showToast('已清空 ' + (res.deleted || 0) + ' 条记录');
                await Promise.all([loadOverview(host), loadLogs(host)]);
            } catch (err) { showToast(err.message); }
        } else if (action === 'export') {
            const q = new URLSearchParams({ start_date: state.startDate, end_date: state.endDate, limit: '100', page: '1' });
            Object.entries(state.filters).forEach(([k, v]) => { if (v) q.set(k, String(v)); });
            try {
                const data = await request('/visitor-tracker/admin/logs?' + q.toString());
                const head = ['访问时间', '访客ID', 'IP', '来源', '页面路径', '页面标题', '终端', '系统', '浏览器', '停留秒', '新访客'];
                const lines = [head.join(',')].concat((data.list || []).map(r => [
                    r.created_at, r.visitor_id, r.ip, r.source_type, r.page_path, r.page_title,
                    r.device_type, r.os, r.browser, r.duration_sec, r.is_new
                ].map(v => '"' + String(v ?? '').replace(/"/g, '""') + '"').join(',')));
                const blob = new Blob(['\ufeff' + lines.join('\r\n')], { type: 'text/csv;charset=utf-8' });
                const a = document.createElement('a');
                a.href = URL.createObjectURL(blob);
                a.download = 'visitor-logs-' + state.startDate + '-' + state.endDate + '.csv';
                a.click();
                URL.revokeObjectURL(a.href);
            } catch (err) { showToast(err.message); }
        }
    });
}
