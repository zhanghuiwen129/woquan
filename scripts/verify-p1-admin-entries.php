<?php
/**
 * P1 缺口接入验证：
 *   批次一（高频）：备份 / 充值订单 / 大转盘奖品 / 内容付费赠送对账 / 在线升级。
 *   批次二（低中频）：话题封面 / 异常告警阈值 / 合同历史与签名 / 批量用户与评论。
 * 独立脚本，无需 PHPUnit。用法：php scripts/verify-p1-admin-entries.php
 */

declare(strict_types=1);

$pass = 0;
$fail = 0;

function ok(string $name, bool $cond, string $detail = ''): void
{
    global $pass, $fail;
    if ($cond) { $pass++; echo "  [OK]   {$name}\n"; }
    else { $fail++; echo "  [FAIL] {$name}" . ($detail !== '' ? " — {$detail}" : '') . "\n"; }
}
function src(string $path): string
{
    return (string)file_get_contents(__DIR__ . '/../' . $path);
}

echo "==== 1. 接口调用点 ====\n";
$body = '';
foreach (glob(__DIR__ . '/../admin/js/*.js') ?: [] as $f) $body .= (string)file_get_contents($f);
foreach (glob(__DIR__ . '/../admin/pages/*.html') ?: [] as $f) $body .= (string)file_get_contents($f);
$routes = [
    'upgrade/online-preflight', 'upgrade/online-compare', 'upgrade/online-run', 'upgrade-compare',
    'backup', 'backup/cleanup', 'backup/auto',
    'wheel-prizes', 'wheel-prize-save', 'wheel-prize-delete',
    'content-pay/grant', 'content-pay/notices', 'recharge-orders',
    // 批次二：剩余 4 组 P1
    'topics/cover', 'crash-alert-threshold', 'license/contracts', 'license/contract-signature',
    'users/batch', 'comments/batch',
];
foreach ($routes as $r) {
    ok($r . ' 有后台调用点', strpos($body, '/admin/' . $r) !== false);
}

echo "\n==== 2. 页面面板与动作 ====\n";
$upgradeHtml = src('admin/pages/upgrade.html');
$financeHtml = src('admin/pages/finance.html');
$shopHtml = src('admin/pages/shop.html');
$cpHtml = src('admin/pages/content-pay.html');
$settingsHtml = src('admin/pages/settings.html');
ok('升级页含在线升级 / 备份面板', strpos($upgradeHtml, '在线升级（远程仓库）') !== false && strpos($upgradeHtml, '数据备份') !== false);
ok('财务页含充值订单 Tab 与面板', strpos($financeHtml, 'data-value="recharge"') !== false && strpos($financeHtml, 'panel-finance-recharge') !== false);
ok('商城页含大转盘奖品 Tab 与弹窗', strpos($shopHtml, 'shop-pane-wheel') !== false && strpos($shopHtml, 'wheel-prize-modal') !== false);
ok('内容付费含赠送 / 回调面板', strpos($cpHtml, 'panel-content-pay-grant') !== false && strpos($cpHtml, 'panel-content-pay-notices') !== false);
ok('设置页含自动备份设置', strpos($settingsHtml, 'setting-backup_auto_enabled') !== false && strpos($settingsHtml, 'setting-backup_cron_secret') !== false);

// 批次二页面要素
$topicsHtml = src('admin/pages/topics.html');
$crashHtml = src('admin/pages/crash-logs.html');
$licensePage = src('admin/pages/license.html');
$usersHtml = src('admin/pages/users.html');
$commentsHtml = src('admin/pages/comments.html');
$topicsJs = src('admin/js/topics.js');
ok('话题页含封面列与设置封面动作', strpos($topicsHtml, '<th>封面</th>') !== false && strpos($topicsJs, 'data-action="set-topic-cover"') !== false);
ok('异常页含告警阈值输入与保存动作', strpos($crashHtml, 'id="crash-alert-threshold"') !== false && strpos($crashHtml, 'data-action="save-crash-threshold"') !== false);
ok('授权页含合同历史 Tab 与签名弹窗', strpos($licensePage, 'data-tab="license-contracts"') !== false && strpos($licensePage, 'id="license-signature-modal"') !== false);
ok('用户页含批量栏与全选', strpos($usersHtml, 'data-action="users-batch"') !== false && strpos($usersHtml, 'id="users-check-all"') !== false);
ok('评论页含批量删除与全选', strpos($commentsHtml, 'data-action="comments-batch-delete"') !== false && strpos($commentsHtml, 'id="comments-check-all"') !== false);

// 批次二：签名图安全取法（不得把 token 拼进 URL）
$licenseJs = src('admin/js/license.js');
$coreJs = src('admin/js/core.js');
ok('core.js 提供 requestBlob 且签名图走 Blob', strpos($coreJs, 'export async function requestBlob') !== false && strpos($licenseJs, 'requestBlob(') !== false);
ok('签名图 URL 不含 token 拼接', strpos($licenseJs, "contract-signature?contract_no=") !== false && strpos($licenseJs, "'token='") === false);

$js = '';
foreach (glob(__DIR__ . '/../admin/js/*.js') ?: [] as $f) $js .= (string)file_get_contents($f);
$actions = [
    'online-preflight', 'online-compare', 'online-run', 'compare-upload', 'manual-backup', 'auto-backup-now', 'cleanup-backups',
    'open-wheel-prize-form', 'save-wheel-prize', 'delete-wheel-prize', 'cp-grant', 'cp-load-notices',
    // 批次二动作
    'set-topic-cover', 'save-crash-threshold', 'license-load-contracts', 'license-load-contracts-all',
    'license-view-signature', 'license-signature-close', 'users-batch', 'users-toggle-all', 'users-count-selected',
    'comments-batch-delete', 'comments-toggle-all', 'comments-count-selected',
];
foreach ($actions as $a) {
    ok('动作 ' . $a . ' 已注册', preg_match('/[\'"' . preg_quote($a, '/') . '\']\s*:\s*(?:async\s*)?\(/', $js) === 1);
}

echo "\n==== 3. 后端白名单与版本戳 ====\n";
$controller = src('api/controllers/AdminSettingsController.php');
ok('backup_auto_enabled 进白名单', strpos($controller, "'backup_auto_enabled'") !== false);
ok('backup_auto_keep 进白名单', strpos($controller, "'backup_auto_keep'") !== false);
ok('backup_auto_enabled 进布尔键', preg_match("/'url_rule_enabled', 'backup_auto_enabled'/", $controller) === 1);
$nav = src('admin/js/nav-ui.js');
$main = src('admin/js/main.js');
$index = src('admin/index.html');
ok('后台版本戳三处一致为 20261215.9',
    strpos($nav, "PAGE_VER = '20261215.9'") !== false
    && strpos($main, 'nav-ui.js?v=20261215.9') !== false
    && strpos($index, 'main.js?v=20261215.9') !== false);

echo "\n==== 结果：{$pass} 通过 / {$fail} 失败 ====\n";
exit($fail > 0 ? 1 : 0);
