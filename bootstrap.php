<?php
/**
 * Hublog 共享启动引导（S6 / S7 修复）
 *
 * 背景：根 index.php 与 api/index.php 各自重复实现 FATAL 兜底和 JWT_SECRET 兜底，
 * P1-6「生产错误脱敏」只落地在 api 入口，前端入口仍无条件回显消息 + 绝对路径；
 * P2-12「弱密钥失败关闭」也只在 api 入口，且黑名单漏了 config.example.php 的
 * 公开示例值，前端入口甚至仍允许 'change-me-in-production'。
 *
 * 现在两个入口共用这里的唯一实现。本文件必须早于 config.php 加载，
 * 不依赖任何项目类、自动加载器或配置常量。
 */

declare(strict_types=1);

namespace Hublog\Bootstrap;

/**
 * S8：安装锁放在站点根目录，不再放 cache/（清缓存会连锁一起删掉）。
 * 旧路径仅用于「已安装」判定，保证老部署升级后不会突然跳安装向导。
 */
const INSTALL_LOCK_FILE = '.installed.lock';
const INSTALL_LOCK_LEGACY = 'cache/install.lock';

function installLockPath(string $root): string
{
    return rtrim($root, '/\\') . '/' . INSTALL_LOCK_FILE;
}

function isInstalled(string $root): bool
{
    $root = rtrim($root, '/\\');
    return file_exists($root . '/' . INSTALL_LOCK_FILE)
        || file_exists($root . '/' . INSTALL_LOCK_LEGACY);
}

/** 已知/公开的弱 JWT 密钥，生产环境一律拒绝启动 */
const WEAK_JWT_SECRETS = [
    '',
    'change-me-in-production',
    'your-random-jwt-secret-key',
    'dev-only-insecure-secret-do-not-use-in-prod',
    'please-change-this-to-a-64-char-random-hex-string-change-me',
    'secret',
    'jwt_secret',
];

function isDebug(): bool
{
    return defined('APP_DEBUG') && APP_DEBUG === true;
}

/**
 * 公共默认常量（四个入口共用一份定义）
 *
 * P3「四入口初始化收敛」：
 *   原先 index.php（前台）与 api/index.php（API）各自抄了一遍这 5 个 define()，
 *   install.php / bin/reconcile-counters.php 则一个都没定义 ——
 *   于是「某个常量到底在哪个入口有值」全靠记忆，改默认值必然漏改一处。
 *
 * 语义与原先**逐字一致**（同样的默认值、同样的「已定义则不覆盖」规则）：
 *   config.php 里定义过的值优先（config 是唯一真实来源），这里只兜底。
 *
 * 调用时机：require config.php 之后、任何业务代码之前。
 */
/**
 * 发行版内置的应用包验签公钥与策略默认值。
 *
 * 安全约定：公钥随发行版内置（keyId => PEM），绝不通过注册接口下发，
 * 否则中心被攻陷即可塞入攻击者公钥。站点 config.php 可显式 define 覆盖，
 * 便于本地连接自建测试中心；未定义时一律走这里的安全默认值。
 */
function bootstrapDefaults(): void
{
    defined('APP_DEBUG') || define('APP_DEBUG', false);
    defined('JWT_EXPIRE') || define('JWT_EXPIRE', 86400);
    defined('CACHE_TTL') || define('CACHE_TTL', 3600);
    defined('APP_NAME') || define('APP_NAME', '我圈');
    defined('TRUSTED_PROXIES') || define('TRUSTED_PROXIES', '127.0.0.1,::1');

    // 应用中心 API 地址：站点 config.php 是安装生成物，老站点不含此常量，
    // 这里按发行版兜底，后台「设置与校验」才能自动预填；config.php 显式定义（含置空隐藏入口）优先。
    defined('APP_CENTER_URL') || define('APP_CENTER_URL', 'https://addon.woquan.com.cn/api.php');

    // 默认 required：缺失 / 格式错 / 验签失败 / 未内置公钥，一律拒绝安装。
    // permissive 仅为未来灰度回退保留（需 config.php 显式定义），默认路径不再兼容老中心。
    defined('APP_CENTER_SIGN_MODE') || define('APP_CENTER_SIGN_MODE', 'required');

    // 来自 api/core/Hook.php 的 doAction/addAction 真实调用点，以及前台渲染三件套。
    // front_path_alias / front_html / sitemap_urls 是前台扩展位，外部主题/插件可声明。
    defined('APP_CENTER_ALLOWED_HOOKS') || define('APP_CENTER_ALLOWED_HOOKS', [
        'routes_register',
        'post_created',
        'post_updated',
        'post_deleted',
        'post_commented',
        'post_liked',
        'post_viewed',
        'front_path_alias',
        'front_html',
        'sitemap_urls',
    ]);

    // 应用中心下载签名公钥（RSA-4096）。上线只内置当前正式公钥，不留测试密钥；
    // 轮换时可把新公钥并列加入本数组，旧 keyId 仍可验历史包。
    defined('APP_CENTER_PUBLIC_KEYS') || define('APP_CENTER_PUBLIC_KEYS', [
        'SOm524hzRt4cVMVc' => "-----BEGIN PUBLIC KEY-----\n"
            . "MIICIjANBgkqhkiG9w0BAQEFAAOCAg8AMIICCgKCAgEA0TfhB+/GrRcgYYaKi8sW\n"
            . "vQ+R2HrqcNcalbsZapjmdAGMoG+3jeAh43ESFkhWe/oH4Fry1CVBU18uNcwGYPgC\n"
            . "jXZOFX2FGMjbBW/aucBFgR8ckSni5z8yiLz/KvC7/mAGDNTSx+f1xs3BAchwdflx\n"
            . "g/tm2YauL+v4gSEPbXxUvPIQRWvONiOutfh3eapHzMhpuQjEbmswsK18bKLiBZMU\n"
            . "vUM3YX0y4iQrVTmbejUR/rnVMb4CbftTCBaOANIzzSDZe78R3DO88ohYTTe6PC02\n"
            . "NZimpjridb5WUuU2uWafhtnMLzh74WQ+nmU+vA35S/41phr6kqUS0QnbUfk8mhG2\n"
            . "fmwZHRU70+hiy6TBnsh18usd4Yaql8c28vjhwy8c3YVhZW6D+b7QT8RbdrzpBA8o\n"
            . "Oj4+t2AeVe5AZTj9atWdSEYqqnoV832fR7B2qcMAt8cLm5uLuDBFrSCktFxHmJz4\n"
            . "ZvJpBxoery1lqjdd2/0uLtaNqlfkmc+b4v+m30AXZfIRwSveRDuvfeN9J1dSBvfb\n"
            . "Vj/l3CqwVy1IdCNBsCFvfP5PBbASyFVwTUsyAfQABnRgcmDhTpB6YYSx8HpXXrq7\n"
            . "eWQAkdIw9Irv4ggnyzqX5P+OhUygfwdaivqc00iy7kWmWaZvVgNChV7qOSGwawMm\n"
            . "q3ojsqlMfpfmtg4CcmxTBcUCAwEAAQ==\n"
            . "-----END PUBLIC KEY-----\n",
    ]);
}

/** 兼容原有调用点：公共默认常量统一入口。 */
function defineDefaults(): void
{
    bootstrapDefaults();
}

/**
 * 注册统一的 FATAL 兜底：生产只给通用文案 + error_id，完整信息写服务端日志。
 *
 * @param bool $asJson true = API 入口返回 JSON；false = 站点前端返回 HTML
 */
function registerFatalHandler(bool $asJson): void
{
    register_shutdown_function(static function () use ($asJson): void {
        $error = error_get_last();
        if (!$error || !in_array(
            $error['type'],
            [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR],
            true
        )) {
            return;
        }

        $errorId = bin2hex(random_bytes(4));
        error_log(sprintf(
            '[Hublog FATAL %s] %s @ %s:%d',
            $errorId,
            $error['message'],
            $error['file'],
            $error['line']
        ));

        $debug = isDebug();
        if (!headers_sent()) {
            http_response_code(500);
            header('Content-Type: '
                . ($asJson ? 'application/json' : 'text/html') . '; charset=utf-8');
        }

        if ($asJson) {
            $payload = [
                'code'     => 500,
                'message'  => $debug
                    ? ('服务器错误: ' . $error['message'])
                    : '服务器内部错误，请稍后重试。如持续出现请联系站长并提供错误ID',
                'data'     => null,
                'error_id' => $errorId,
            ];
            if ($debug) {
                $payload['debug'] = ['file' => $error['file'], 'line' => $error['line']];
            }
            echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            return;
        }

        echo $debug
            ? '<h1>服务器错误</h1><p>' . htmlspecialchars($error['message'], ENT_QUOTES, 'UTF-8') . '</p>'
                . '<p>文件: ' . htmlspecialchars($error['file'], ENT_QUOTES, 'UTF-8')
                . ' | 行: ' . (int)$error['line'] . '</p>'
            : '<h1>服务器内部错误</h1><p>请稍后重试。如持续出现请联系站长并提供错误ID：'
                . $errorId . '</p>';
    });
}

/**
 * 校验 JWT_SECRET：生产缺密钥 / 公开示例值 / 过短密钥一律拒绝启动（失败关闭）。
 * 必须在 require config.php 且 APP_DEBUG 定义之后调用。
 *
 * @param bool $asJson true = API 入口返回 JSON；false = 站点前端返回 HTML
 */
function assertJwtSecret(bool $asJson): void
{
    $secret = defined('JWT_SECRET') ? (string)JWT_SECRET : '';
    $weak = in_array($secret, WEAK_JWT_SECRETS, true) || strlen($secret) < 32;

    if (!$weak) {
        return;
    }

    // 本地联调：未定义时补一个固定的开发密钥；已定义弱值就沿用（不能重复 define）。
    if (isDebug()) {
        if (!defined('JWT_SECRET')) {
            define('JWT_SECRET', 'dev-only-insecure-secret-do-not-use-in-prod');
        }
        return;
    }

    $message = '服务器配置错误：JWT_SECRET 未配置或使用了公开示例密钥，已拒绝启动。'
        . '请在 config.php 中设置至少 32 字节的随机密钥。';
    error_log('[Hublog BOOT] ' . $message);
    if (!headers_sent()) {
        http_response_code(500);
        header('Content-Type: '
            . ($asJson ? 'application/json' : 'text/html') . '; charset=utf-8');
    }
    echo $asJson
        ? json_encode(['code' => 500, 'message' => $message, 'data' => null], JSON_UNESCAPED_UNICODE)
        : '<h1>服务器配置错误</h1><p>' . htmlspecialchars($message, ENT_QUOTES, 'UTF-8') . '</p>';
    exit;
}
