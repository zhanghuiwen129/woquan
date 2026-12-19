<?php
/**
 * 一期「发布端自主定价」独立验证脚本（无需 PHPUnit / 真实数据库）
 *
 * 覆盖：
 *   1) 服务端权威定价校验（价格区间 / 试读比例白名单 / 关闭时返回免费配置）
 *   2) applyPublishPricing 同事务落库：开启=upsert status=1；改价=幂等更新；取消=软删 status=0 且不删行
 *   3) ContentPayService::resolve 单篇商品优先 → 未解锁锁定 + 试读比例正确
 *   4) 结构化数据来源：FrontRouter  paywallHtml 触发条件由锁定态驱动（静态断言）
 *
 * 用法：php scripts/verify-phase1-pricing.php
 */

declare(strict_types=1);

require_once __DIR__ . '/../api/core/AutoLoader.php';
\Hublog\Core\AutoLoader::register();

use Hublog\Core\ContentPayRepository as Repo;
use Hublog\Core\ContentPayService as Svc;
use Hublog\Core\Database;

$pass = 0;
$fail = 0;

function ok(string $name, bool $cond, string $detail = ''): void
{
    global $pass, $fail;
    if ($cond) {
        $pass++;
        echo "  [PASS] {$name}\n";
    } else {
        $fail++;
        echo "  [FAIL] {$name}" . ($detail !== '' ? " — {$detail}" : '') . "\n";
    }
}

// ---------- SQLite 内存库注入 ----------
$pdo = new PDO('sqlite::memory:', null, null, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$pdo->exec(<<<'SQL'
CREATE TABLE `posts` (
  `id` INTEGER PRIMARY KEY AUTOINCREMENT, `user_id` INTEGER NOT NULL,
  `content` TEXT, `post_type` TEXT DEFAULT 'normal', `status` INTEGER DEFAULT 1
);
CREATE TABLE `content_products` (
  `id` INTEGER PRIMARY KEY AUTOINCREMENT, `product_type` TEXT NOT NULL, `target_id` INTEGER NOT NULL,
  `post_type` TEXT DEFAULT 'normal', `price` REAL DEFAULT 0, `preview_ratio` INTEGER DEFAULT 30,
  `valid_days` INTEGER DEFAULT 0, `status` INTEGER DEFAULT 1, `sold_count` INTEGER DEFAULT 0,
  `created_at` TEXT, `updated_at` TEXT
);
CREATE UNIQUE INDEX `uk_product` ON `content_products` (`product_type`,`target_id`);
CREATE TABLE `content_columns` (
  `id` INTEGER PRIMARY KEY AUTOINCREMENT, `owner_id` INTEGER NOT NULL, `title` TEXT,
  `status` INTEGER DEFAULT 1, `valid_days` INTEGER DEFAULT 365, `item_count` INTEGER DEFAULT 0
);
CREATE TABLE `content_column_items` (
  `id` INTEGER PRIMARY KEY AUTOINCREMENT, `column_id` INTEGER NOT NULL, `post_id` INTEGER NOT NULL,
  `post_type` TEXT DEFAULT 'normal', `sort_order` INTEGER DEFAULT 0
);
CREATE TABLE `content_entitlements` (
  `id` INTEGER PRIMARY KEY AUTOINCREMENT, `user_id` INTEGER NOT NULL, `product_type` TEXT NOT NULL,
  `target_id` INTEGER NOT NULL, `post_type` TEXT DEFAULT 'normal', `source` TEXT DEFAULT 'purchase',
  `order_no` TEXT DEFAULT '', `expire_at` TEXT
);
CREATE UNIQUE INDEX `uk_entitlement` ON `content_entitlements` (`user_id`,`product_type`,`target_id`);
SQL);
$pdo->exec("INSERT INTO posts (user_id, content, post_type, status) VALUES (7, 'hello paid world, this is a long body for preview tests', 'normal', 1)");
$postId = (int)$pdo->lastInsertId();

$ref = new ReflectionProperty(Database::class, 'instance');
$ref->setAccessible(true);
$ref->setValue(null, $pdo);

// ---------- 1) 定价校验 ----------
echo "\n[1] 服务端权威定价校验\n";
$r = Svc::normalizePublishPricing(true, '9.9', 30, 'normal');
ok('合法 ¥9.9 / 30% 通过', $r['ok'] && $r['config']['price'] === 9.9 && $r['config']['preview_ratio'] === 30, json_encode($r));
ok('价格按分归一无浮点漂移', abs($r['config']['price'] * 100 - 990) < 0.001);
$r = Svc::normalizePublishPricing(true, '0', 0, 'normal');
ok('价格 0 被拒（低于 0.01）', !$r['ok']);
$r = Svc::normalizePublishPricing(true, '1000', 0, 'normal');
ok('价格 1000 被拒（高于 999）', !$r['ok']);
$r = Svc::normalizePublishPricing(true, '9.9', 25, 'normal');
ok('试读比例 25 被拒（非白名单）', !$r['ok']);
$r = Svc::normalizePublishPricing(true, 'abc', 30, 'normal');
ok('非数字价格被拒', !$r['ok']);
$r = Svc::normalizePublishPricing(false, '', 0, 'normal');
ok('关闭付费返回免费配置', $r['ok'] && $r['config']['is_paid'] === false);
$r = Svc::normalizePublishPricing('1', '0.01', 90, 'question');
ok('字符串 on + 边界价 ¥0.01 + 90% 通过', $r['ok'] && $r['config']['price'] === 0.01 && $r['config']['preview_ratio'] === 90);
ok('帖型白名单收窄', $r['config']['post_type'] === 'question');
$r = Svc::normalizePublishPricing(true, '9.9', 0, 'bogus');
ok('非法帖型降级 normal', $r['ok'] && $r['config']['post_type'] === 'normal');

// ---------- 2) applyPublishPricing 落库 ----------
echo "\n[2] 定价落库 / 改价 / 软删\n";
$cfg = Svc::normalizePublishPricing(true, '9.9', 30, 'normal')['config'];
Repo::applyPublishPricing($postId, $cfg);
$p = Repo::findProduct(Repo::PRODUCT_POST, $postId);
ok('开启付费：已建商品 status=1', $p && (int)$p['status'] === 1 && abs((float)$p['price'] - 9.9) < 0.001, json_encode($p));
ok('试读比例落库 30', $p && (int)$p['preview_ratio'] === 30);

$cfg2 = Svc::normalizePublishPricing(true, '19.8', 50, 'normal')['config'];
Repo::applyPublishPricing($postId, $cfg2);
$p2 = Repo::findProduct(Repo::PRODUCT_POST, $postId);
ok('改价：同一行被更新（幂等）', $p2 && (int)$p2['id'] === (int)$p['id'] && abs((float)$p2['price'] - 19.8) < 0.001, json_encode($p2));
$cnt = (int)$pdo->query("SELECT COUNT(*) FROM content_products")->fetchColumn();
ok('改价未产生重复行', $cnt === 1, "count={$cnt}");

$cfgOff = Svc::normalizePublishPricing(false, '', 0, 'normal')['config'];
Repo::applyPublishPricing($postId, $cfgOff);
$p3 = Repo::findProduct(Repo::PRODUCT_POST, $postId);
ok('取消收费：软删 status=0 但行保留', $p3 && (int)$p3['status'] === 0, json_encode($p3));
$cnt = (int)$pdo->query("SELECT COUNT(*) FROM content_products")->fetchColumn();
ok('软删未物理删除行（保住外键）', $cnt === 1, "count={$cnt}");

// 取消收费后重新开启应复用软删行
Repo::applyPublishPricing($postId, Svc::normalizePublishPricing(true, '6.6', 10, 'normal')['config']);
$p4 = Repo::findProduct(Repo::PRODUCT_POST, $postId);
ok('重新收费复用软删行', $p4 && (int)$p4['id'] === (int)$p['id'] && (int)$p4['status'] === 1 && (int)$p4['preview_ratio'] === 10);

// ---------- 3) 付费墙判定 ----------
echo "\n[3] 付费墙 resolve（单篇优先 + 试读比例）\n";
Svc::clearCache();
$post = ['id' => $postId, 'user_id' => 7, 'post_type' => 'normal'];
$author = Svc::resolve($post, 7);
ok('作者本人看全文不锁', $author['locked'] === false);
$guest = Svc::resolve($post, 0);
ok('游客锁定', $guest['locked'] === true, json_encode($guest));
ok('购买卡取试读比例 10', (int)($guest['preview_ratio'] ?? -1) === 10);
ok('购买卡取价格 6.6', abs((float)($guest['price'] ?? 0) - 6.6) < 0.001);
$prev = Svc::preview('abcdefghij', 30);
ok('试读 30% 截取 3 字并附提示', mb_strpos($prev, 'abc') === 0 && mb_strpos($prev, '需付费解锁') !== false, $prev);
ok('ratio=0 全文锁空试读', Svc::preview('abc', 0) === '');

// ---------- 4) 静态接线断言 ----------
echo "\n[4] 接线静态断言\n";
$root = dirname(__DIR__);
$create = file_get_contents($root . '/api/controllers/PostCrudTrait.php');
ok('create 调用定价校验', str_contains($create, 'normalizePublishPricing') && str_contains($create, "out['pricing']"));
ok('create 同事务应用定价', str_contains($create, 'applyPublishPricing($postId, $pricing)'));
$update = file_get_contents($root . '/api/controllers/PostUpdateTrait.php');
ok('update 支持改价/取消收费', str_contains($update, "request->has('is_paid')") && str_contains($update, 'applyPublishPricing'));
$seo = file_get_contents($root . '/api/core/SeoInjector.php');
ok('SEO 输出 isAccessibleForFree', str_contains($seo, "'isAccessibleForFree' => false"));
ok('SEO 输出 hasPart/WebPageElement', str_contains($seo, "'@type' => 'WebPageElement'") && str_contains($seo, "'hasPart'"));
$front = file_get_contents($root . '/api/core/FrontRouter.php');
ok('首屏按 preview_ratio 服务端裁剪', str_contains($front, 'ContentPayService::preview'));
$themes = ['daohangzhuti', 'moments', 'wendazhuti', 'shaiboblog', 'zhishifufei', 'zixunfeed'];
foreach ($themes as $t) {
    $helper = $root . "/templates/{$t}/assets/js/paid-publish.js";
    ok("主题 {$t} 含付费设置脚本", is_file($helper));
}

echo "\n==== 结果：{$pass} 通过 / {$fail} 失败 ====\n";
exit($fail === 0 ? 0 : 1);
