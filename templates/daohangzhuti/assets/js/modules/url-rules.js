/**
 * woquan 网址自定义：前台页面链接统一构造
 *
 * 规则由后端 SeoInjector 注入 window.HUBLOG_URL_RULES（与 canonical / sitemap 同源）。
 * payload 缺失（其他主题 / 旧缓存）或未启用时，一律回退系统默认路径 /p/{id}，
 * 保证与改动前的链接字节一致；绝不在这里拼 /index.php，前缀由 PAGE_BASE 提供。
 */
import { PAGE_BASE } from './config.js?v=20260803.5';

/**
 * 按类型把模板渲染成干净路径（以 / 开头）。
 * @param {string} type post | category | user
 * @param {string|number} id 动态/分类 id 或用户名
 * @returns {string} 干净路径
 */
function pathFor(type, id) {
    const rules = window.HUBLOG_URL_RULES || {};
    const spec = rules[type] || {};
    const active = !!spec.active;
    const template = active && spec.template
        ? spec.template
        : (spec.default || (type === 'user' ? '/u/{username}' : type === 'category' ? '/c/{id}' : '/p/{id}'));
    const value = encodeURIComponent(String(id));
    return String(template)
        .replace('{id}', value)
        .replace('{username}', value);
}

/** 动态详情页链接（P0） */
export function buildPostUrl(id) {
    return PAGE_BASE + pathFor('post', id);
}

/** 分类聚合页链接（P1 预留，规则未开放时使用默认路径） */
export function buildCategoryUrl(id) {
    return PAGE_BASE + pathFor('category', id);
}

/** 用户主页链接（P1 预留，规则未开放时使用默认路径） */
export function buildUserUrl(username) {
    return PAGE_BASE + pathFor('user', username);
}
