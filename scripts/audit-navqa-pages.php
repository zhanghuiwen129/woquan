<?php
/**
 * navqa 页面样式栈门禁。
 * audit-theme.js 只校验骨架结构与占位符，不校验页面实际加载的样式栈；
 * 曾因此漏过 app/apps/search/pinned/reset-password 五页顶栏错乱、品牌色回落到绿色的问题。
 * 用法: php scripts/audit-navqa-pages.php
 */
$dir = dirname(__DIR__) . '/templates/navqa';
$errors = [];
$checked = 0;

foreach (glob($dir . '/*.html') as $f) {
    $name = basename($f, '.html');
    $s = (string)file_get_contents($f);
    $checked++;

    if ($name === 'reset-password') {
        // 自包含页：app.js 会注入 emoji 面板，缺样式时表情铺满整页
        if (strpos($s, 'assets/js/app.js') !== false) {
            $errors[] = "$name: 自包含页不得加载 app.js（emoji 面板会铺满页面）";
        }
        continue;
    }
    if (strpos($s, 'assets/css/style.css') === false) {
        $errors[] = "$name: 缺少 style.css";
    }
    $isQa = strpos($s, 'qa-theme') !== false;
    $hasNav = strpos($s, 'assets/css/nav.css') !== false;
    if (!$isQa && !$hasNav) {
        $errors[] = "$name: 既未加载 nav.css 也无 qa-theme，公共顶栏会回落到朋友圈基线样式";
    }
    if (preg_match('/<title>[^<]*轻量级多用户社区博客系统/', $s)) {
        $errors[] = "$name: title 泄漏默认博客文案";
    }
    if (preg_match('/href="#"[^>]*location\.assign/s', $s)) {
        $errors[] = "$name: 仍存在 href=# + location.assign 占位链接";
    }
}

foreach (['questions', 'post'] as $n) {
    $s = (string)file_get_contents("$dir/$n.html");
    if (substr_count($s, '<h1') === 0) {
        $errors[] = "$n: 缺少语义化 h1";
    }
}

if ($errors) {
    foreach ($errors as $e) {
        echo "FAIL $e\n";
    }
    exit(1);
}
echo "PASS: $checked pages checked\n";
