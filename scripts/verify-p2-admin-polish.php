<?php
/**
 * P2 体验与一致性修复验证：
 *   P2-1 单页管理分组；P2-2 应用中心死代码；P2-3 财务页拆分；
 *   P2-4 表格滚动容器；P2-5 侧边栏计数；P2-6 window.prompt；P2-7 ac-search；
 *   导出 token 入 URL 隐患。
 * 独立脚本，无需 PHPUnit。用法：php scripts/verify-p2-admin-polish.php
 */
declare(strict_types=1);

$pass = 0;
$fail = 0;
function ok(string $name, bool $cond): void
{
    global $pass, $fail;
    if ($cond) { $pass++; echo "  [OK]   {$name}\n"; }
    else { $fail++; echo "  [FAIL] {$name}\n"; }
}
function src(string $p): string { return (string)file_get_contents(__DIR__ . '/../' . $p); }

echo "==== 1. 财务页拆分（P2-3）====\n";
$idx = src('admin/index.html');
$nav = src('admin/js/nav-ui.js');
$fin = src('admin/js/finance.js');
$cfg = src('admin/pages/finance-config.html');
$finHtml = src('admin/pages/finance.html');
$core = src('admin/js/core.js');

ok('新片段 finance-config.html 存在', file_exists(__DIR__ . '/../admin/pages/finance-config.html'));
ok('新片段 div 开合平衡', substr_count($cfg, '<div') === substr_count($cfg, '</div>'));
ok('导航新增「支付与配置」项', strpos($idx, 'data-page="finance-config"') !== false);
ok('loader 已注册 finance-config', strpos($nav, "'finance-config': () =>") !== false);
ok('标题映射已注册 finance-config', strpos($nav, "'finance-config':'支付与配置'") !== false);
ok('finance.js 提供 loadFinanceConfig', strpos($fin, 'export function loadFinanceConfig') !== false);
ok('finance.js 提供 fconfigTab', strpos($fin, 'export function fconfigTab') !== false);
ok('FINANCE_PANELS 已去掉 pay/ops', strpos($fin, "const FINANCE_PANELS = ['vip', 'recharge', 'wallet', 'withdraw', 'points', 'export']") !== false);
ok('原财务页已移除 pay/ops 面板', strpos($finHtml, 'panel-finance-pay') === false && strpos($finHtml, 'panel-finance-ops') === false);
ok('新片段含敏感支付字段', strpos($cfg, 'setting-wxpay_private_key') !== false && strpos($cfg, 'wd-contentpay_withdraw_channel') !== false);
ok('新页有风险提示', strpos($cfg, '低频高风险配置') !== false);

echo "\n==== 2. 菜单与导航（P2-1 / P2-2）====\n";
ok('单页管理移入「内容与社区」组', preg_match('/data-page="topics"[^\n]*话题管理[\s\S]{0,400}data-page="pages"/', $idx) === 1);
ok('应用中心外链死代码已清除', strpos($nav, 'open-app-center') === false && strpos($nav, 'applyAppCenterVisibility') === false);
ok('应用中心图标改为本地语义', strpos($idx, 'data-page="app-center"') !== false && strpos($idx, 'data-icon="puzzle"') !== false);

echo "\n==== 3. 布局与交互（P2-4 ~ P2-7）====\n";
ok('表格自动滚动包裹函数存在', strpos($nav, 'export function wrapPageTables') !== false);
ok('片段挂载后调用表格包裹', strpos($nav, 'wrapPageTables(page)') !== false);
ok('侧边栏 28 硬编码已移除', strpos($idx, '28 个功能模块') === false);
ok('侧边栏计数为动态占位', strpos($idx, 'id="sidebar-module-count"') !== false && strpos($idx, '模块加载中') !== false);
$cp = src('admin/js/content-pay.js');
ok('content-pay.js 无 window.prompt', strpos($cp, 'window.prompt') === false);
ok('finance.js 无 window.prompt / window.confirm', strpos($fin, 'window.prompt') === false && strpos($fin, 'window.confirm') === false);
ok('两处均改用 promptModal', strpos($cp, 'promptModal(') !== false && strpos($fin, 'promptModal(') !== false);
ok('app-center 无多余 data-input', strpos(src('admin/pages/app-center.html'), 'data-input="ac-search"') === false);

echo "\n==== 4. 导出 token 安全 ====\n";
$exp = src('admin/js/export.js');
ok('export.js 不再拼接 token 到 URL', strpos($exp, '&token=') === false && strpos($exp, "'token='") === false);
ok('core.js 提供 downloadFile', strpos($core, 'export async function downloadFile') !== false);
ok('导出改用 downloadFile', strpos($exp, 'downloadFile(') !== false);
ok('downloadFile 用 objectURL 触发下载', strpos($core, 'URL.createObjectURL') !== false && strpos($core, 'a.download') !== false);

echo "\n==== 5. 版本戳 ====\n";
$main = src('admin/js/main.js');
ok('后台版本戳三处一致为 20261215.9',
    strpos($nav, "PAGE_VER = '20261215.9'") !== false
    && strpos($main, 'nav-ui.js?v=20261215.9') !== false
    && strpos($idx, 'main.js?v=20261215.9') !== false);

echo "\n==== 结果：{$pass} 通过 / {$fail} 失败 ====\n";
exit($fail > 0 ? 1 : 0);
