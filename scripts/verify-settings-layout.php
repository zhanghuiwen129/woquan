<?php
/**
 * 系统设置归类调整验证（静态断言，无需数据库）
 * 覆盖：
 *  1. 归类搬移——字段落在正确的主 tab 面板内
 *  2. 主 tab 改名与面板映射一致性
 *  3. 12 个补 UI 字段的 HTML / 回填 / 保存 / 白名单四处接线
 *  4. nav_publish_enabled / nav_items_order 保存 bug 修复
 *  5. 白名单字段全部有对应 UI（含独立页面）
 *  6. 字段 id 无重复
 */
declare(strict_types=1);

$root = dirname(__DIR__);
$html = (string)file_get_contents($root . '/admin/pages/settings.html');
$js   = (string)file_get_contents($root . '/admin/js/settings.js');
$ctl  = (string)file_get_contents($root . '/api/controllers/AdminSettingsController.php');

$pass = 0;
$fail = 0;
function ok(string $name, bool $cond, string $extra = ''): void
{
    global $pass, $fail;
    if ($cond) { $pass++; echo "  OK   $name\n"; }
    else { $fail++; echo "  FAIL $name" . ($extra !== '' ? "  [$extra]" : '') . "\n"; }
}

/** 取某面板 div 起始到下一个 setting-tab- div 之间的 HTML 片段 */
function panel(string $html, string $id): string
{
    $start = strpos($html, 'id="setting-tab-' . $id . '"');
    if ($start === false) return '';
    $next = strpos($html, 'id="setting-tab-', $start + 20);
    return $next === false ? substr($html, $start) : substr($html, $start, $next - $start);
}

echo "\n==== 1. 归类搬移：字段落在正确面板 ====\n";
ok('语言设置 site_language 在站点面板', str_contains(panel($html, 'site'), 'setting-site_language'));
ok('allow_language_switch 在站点面板', str_contains(panel($html, 'site'), 'setting-allow_language_switch'));
ok('语言设置已离开安全面板', !str_contains(panel($html, 'security'), 'setting-site_language'));
ok('ai_auto_install 在安全面板', str_contains(panel($html, 'security'), 'setting-ai_auto_install'));
ok('ai_auto_install 已离开 AI 面板', !str_contains(panel($html, 'ai'), 'setting-ai_auto_install'));
ok('forbidden_nicknames 在基础权限面板', str_contains(panel($html, 'permission'), 'setting-forbidden_nicknames'));
ok('allowed_email_domains 在基础权限面板', str_contains(panel($html, 'permission'), 'setting-allowed_email_domains'));
ok('forbidden_nicknames 已离开安全面板', !str_contains(panel($html, 'security'), 'setting-forbidden_nicknames'));
ok('amap_web_key 在地图面板', str_contains(panel($html, 'map'), 'setting-amap_web_key'));
ok('amap_web_key 已离开互动功能面板', !str_contains(panel($html, 'interaction'), 'setting-amap_web_key'));

echo "\n==== 2. 主 tab 改名与面板映射 ====\n";
ok('会员与货币已改名为货币命名', str_contains($html, '货币命名</button>') && !str_contains($html, '会员与货币</button>'));
preg_match('/SETTING_TAB_PANELS = \{(.*?)\n\};/s', $js, $m);
preg_match_all('/[\x27"]([a-z0-9\-]+)[\x27"]/', $m[1] ?? '', $mm);
$declared = array_unique($mm[1]);
preg_match_all('/id="setting-tab-([a-z0-9\-]+)"/', $html, $hh);
$htmlPanels = array_unique($hh[1]);
$missMap = array_diff($declared, $htmlPanels);
$extraMap = array_diff($htmlPanels, $declared);
ok('JS声明面板全部在HTML存在', count($missMap) === 0, implode(',', $missMap));
ok('HTML面板全部已映射', count($extraMap) === 0, implode(',', $extraMap));
ok('url-rules 归到 site 组', str_contains($m[1], "site:     ['site', 'cover', 'url-rules']"));
ok('map 面板归到 service 组', str_contains($m[1], "'ai', 'map', 'i18n'"));

echo "\n==== 3. 补 UI 的 12 字段四处接线 ====\n";
$added = [
    'currency_points_symbol',
    'ai_audit_enabled', 'ai_audit_provider', 'ai_audit_api_url',
    'ai_audit_api_key', 'ai_audit_model', 'ai_audit_custom_words',
    'mall_switch', 'shop_user_post', 'shop_notice', 'wheel_cost', 'wheel_free_daily',
];
foreach ($added as $k) {
    $hasHtml = str_contains($html, 'id="setting-' . $k . '"');
    $hasJs   = str_contains($js, 'setting-' . $k) && preg_match('/\b' . preg_quote($k, '/') . '\s*:/', $js) === 1;
    $hasCtl  = str_contains($ctl, "'" . $k . "'");
    ok("字段 {$k} HTML+回填+保存+白名单", $hasHtml && $hasJs && $hasCtl,
       'html=' . (int)$hasHtml . ' js=' . (int)$hasJs . ' ctl=' . (int)$hasCtl);
}

echo "\n==== 4. nav 保存 bug 修复 ====\n";
ok('nav_publish_enabled 进白名单', str_contains($ctl, "'nav_publish_enabled'"));
ok('nav_items_order 进白名单', str_contains($ctl, "'nav_items_order'"));
ok('saveSettings 提交 nav_items_order', str_contains($js, "nav_items_order: document.getElementById('setting-nav_items_order').value"));
ok('站点模式保存也提交 nav_items_order', preg_match('/nav_items_order: \(document\.getElementById\(\x27setting-nav_items_order\x27\)/', $js) === 1);

echo "\n==== 5. 白名单字段全部有 UI ====\n";
preg_match('/\$allowed = \[(.*?)\n        \];/s', $ctl, $am);
preg_match_all('/\x27([a-z0-9_]+)\x27/', $am[1] ?? '', $amx);
$allowed = array_unique($amx[1]);
$allAdmin = '';
foreach (glob($root . '/admin/pages/*.html') as $f) $allAdmin .= (string)file_get_contents($f);
foreach (glob($root . '/admin/js/*.js') as $f) $allAdmin .= (string)file_get_contents($f);
$noUi = [];
foreach ($allowed as $k) if (!str_contains($allAdmin, $k)) $noUi[] = $k;
ok('白名单无"零UI引用"字段', count($noUi) === 0, implode(',', $noUi));

echo "\n==== 6. 字段 id 唯一性 ====\n";
preg_match_all('/id="setting-([a-z0-9_]+)"/', $html, $ids);
$dups = array_filter(array_count_values($ids[1]), static fn($c) => $c > 1);
ok('无重复 setting-* id', count($dups) === 0, implode(',', array_keys($dups)));

echo "\n==== 结果：{$pass} 通过 / {$fail} 失败 ====\n";
exit($fail === 0 ? 0 : 1);
