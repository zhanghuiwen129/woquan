<?php
/**
 * 网址自定义规则引擎（前台 URL 路径样式可配置）
 *
 * 用「类型注册表 + 带占位符的模板」统一驱动前台路径的正向解析与反向生成：
 *   - validate()：R1–R12 服务端权威校验，返回带 R 编号的中文原因
 *   - compile()：模板 tokenize 后编译为整段锚定的具名正则（字面量 preg_quote）
 *   - match()/render()：正向解析、反向渲染共用同一份 token，杜绝两边漂移
 *   - mode()/legacyToCustom()/customToLegacy()：三态模型与 301 目标计算
 *
 * 契约：本类只产出「干净路径」（以 / 开头、不含 $base、不含 /index.php）。
 * 只有 PathResolver::pageUrl() 能拼绝对地址与 /index.php 前缀，本类绝不自行拼。
 * render() 任何异常都降级为默认路径，绝不把异常抛进 SSR 链路。
 */

declare(strict_types=1);

namespace Hublog\Core;

final class UrlRule
{
    /** 类型注册表：P0 只启用 post，category/user 为 P1 扩展位（引擎已支持） */
    public const TYPES = [
        'post' => [
            'key' => 'url_rule_post',
            'default' => '/p/{id}',
            'placeholders' => ['id'],
            'label' => '动态详情',
        ],
        'category' => [
            'key' => 'url_rule_category',
            'default' => '/c/{id}',
            'placeholders' => ['id'],
            'label' => '分类聚合',
        ],
        'user' => [
            'key' => 'url_rule_user',
            'default' => '/u/{username}',
            'placeholders' => ['username'],
            'label' => '用户主页',
        ],
    ];

    /** 占位符白名单：取值格式强校验，未知占位符一律拒绝 */
    public const PLACEHOLDERS = [
        'id' => '[0-9]+',
        'username' => '[a-zA-Z0-9_-]+',
    ];

    /** 默认模板（NEUTRAL 态；与 TYPES 内 default 同源，便于外部单独引用） */
    public const DEFAULT_TEMPLATES = [
        'post' => '/p/{id}',
        'category' => '/c/{id}',
        'user' => '/u/{username}',
    ];

    /** R8 系统保留前缀（大小写不敏感） */
    private const RESERVED_PREFIXES = [
        'api', 'admin', 'index.php', 'robots.txt', 'sitemap.xml', 'install',
        'health', 'metrics', 'cron', 'uploads', 'templates', 'assets', 'plugins',
        'data', 'config.php', 'bootstrap.php',
    ];

    /** R9 前台固定路由首段（大小写不敏感） */
    private const FIXED_ROUTES = [
        'search', 'login', 'pinned', 'favorites', 'followers', 'following', 'go',
        'circles', 'circle', 'chat', 'messages', 'wallet', 'points',
        'reset-password', 'site', 'sites', 'app', 'apps', 'submit', 'navadmin',
    ];

    /**
     * R1–R12 校验（短路，首个失败即返回）。
     *
     * @param string $type         类型注册表键（post/category/user）
     * @param string $template     待校验模板
     * @param array  $allTemplates 全量配置（settings 扁平映射或 type=>template 映射）
     * @return array{valid:bool, reason:string, normalized:string, sample:string}
     */
    public static function validate(string $type, string $template, array $allTemplates = []): array
    {
        $normalized = self::purifyTemplate($template);
        $fail = static function (string $reason) use ($normalized): array {
            return ['valid' => false, 'reason' => $reason, 'normalized' => $normalized, 'sample' => ''];
        };

        if (!isset(self::TYPES[$type])) {
            return $fail('R6 未知的页面类型');
        }

        // R3 长度：先做，避免超长字符串进入后续正则
        if (mb_strlen($normalized) > 200) {
            return $fail('R3 模板长度不能超过 200 字符');
        }
        // R1 单前导 /
        if (preg_match('#^/(?!/)#', $normalized) !== 1) {
            return $fail('R1 模板必须以单个 / 开头');
        }
        // R2 无 /index.php、无站点部署目录前缀
        $segments = explode('/', trim($normalized, '/'));
        $first = strtolower((string)($segments[0] ?? ''));
        if (stripos($normalized, 'index.php') !== false) {
            return $fail('R2 模板不得包含 index.php');
        }
        $base = trim(PathResolver::baseUrl(), '/');
        if ($base !== '' && preg_match('#^/' . preg_quote($base, '#') . '(/|$)#i', $normalized) === 1) {
            return $fail('R2 模板不得包含站点部署目录前缀');
        }
        // R4 字符白名单（禁 ? # % & = 空格 中文 反斜杠 控制字符）
        if (preg_match('/^[A-Za-z0-9\/_.\{\}-]+$/', $normalized) !== 1) {
            return $fail('R4 含非法字符，仅允许字母、数字、/ _ . - 与占位符');
        }
        // R5 路径穿越 / 编码穿越
        if (str_contains($normalized, '..') || str_contains($normalized, '//')
            || str_contains($normalized, '\\') || preg_match('/%[0-9a-f]{2}/i', $normalized) === 1) {
            return $fail('R5 禁止路径穿越序列');
        }
        // R6 必需占位符恰好一次，未知占位符拒绝
        $required = self::TYPES[$type]['placeholders'];
        if (substr_count($normalized, '{') !== substr_count($normalized, '}')) {
            return $fail('R6 占位符格式不合法');
        }
        preg_match_all('/\{([A-Za-z0-9_-]+)\}/', $normalized, $placeholderMatches);
        $names = $placeholderMatches[1] ?? [];
        foreach ($names as $name) {
            if (!in_array($name, $required, true)) {
                return $fail('R6 占位符 {' . $name . '} 不适用于该页面类型');
            }
        }
        foreach ($required as $name) {
            if (count(array_keys($names, $name, true)) !== 1) {
                return $fail('R6 必须恰好包含一次 {' . $name . '}');
            }
        }
        // R7 至少一个静态片段（{/id} 这类纯通配拒绝）
        $literal = preg_replace('/\{[A-Za-z0-9_-]+\}/', '', $normalized) ?? '';
        if (str_replace('/', '', $literal) === '') {
            return $fail('R7 必须至少包含一个静态片段');
        }
        // R8 系统保留前缀
        if (in_array($first, self::RESERVED_PREFIXES, true)) {
            return $fail('R8 首段使用了系统保留前缀');
        }
        // R9 前台固定路由冲突
        if (in_array($first, self::FIXED_ROUTES, true)) {
            return $fail('R9 与前台固定路由冲突');
        }

        // R11 同一模板不得落在两种类型（按本次提交的映射判定）。
        // 必须先于 R10：两者命中同一场景时，R11 的文案更精确（"同一模板多类型"而非笼统的"路径重复"）。
        $configured = [];
        foreach ($allTemplates as $key => $value) {
            if (!is_string($value)) {
                continue;
            }
            $submittedType = null;
            if (isset(self::TYPES[(string)$key])) {
                $submittedType = (string)$key;
            } else {
                foreach (self::TYPES as $candidate => $spec) {
                    if ($spec['key'] === $key) {
                        $submittedType = $candidate;
                        break;
                    }
                }
            }
            if ($submittedType !== null) {
                $configured[$submittedType] = self::purifyTemplate($value);
            }
        }
        $configured[$type] = $normalized;
        $seen = [];
        foreach ($configured as $seenType => $seenTemplate) {
            $key = self::normalizePath($seenTemplate);
            if (isset($seen[$key]) && $seen[$key] !== $seenType) {
                return $fail('R11 同一模板不能用于多种页面类型');
            }
            $seen[$key] = $seenType;
        }

        // R10 与其他类型默认路径 / 已配置模板重复（自身默认路径允许，用于 NEUTRAL 回退）
        // 默认路径即便被该类型改掉也要继续保留给旧链接 301，不能被别的类型占用。
        $all = self::extractTemplates($allTemplates);
        $all[$type] = $normalized;
        foreach (self::DEFAULT_TEMPLATES as $otherType => $defaultTemplate) {
            if ($otherType === $type) {
                continue;
            }
            if (self::normalizePath($defaultTemplate) === self::normalizePath($normalized)) {
                return $fail('R10 与其他页面类型的路径重复');
            }
        }
        foreach ($all as $otherType => $otherTemplate) {
            if ($otherType === $type) {
                continue;
            }
            if (self::normalizePath($otherTemplate) === self::normalizePath($normalized)) {
                return $fail('R10 与其他页面类型的路径重复');
            }
        }

        // R12 编译后必须整段锚定；单段静态前缀与主题扩展页的潜在歧义仅属提示，
        // 不拦截（PRD 示例 /article/{id} 正是这种形状）
        $compiled = self::compile($type, $normalized);
        if ($compiled['regex'] === '' || !str_ends_with($compiled['regex'], '/?$#')) {
            return $fail('R12 模板无法编译为合法路由');
        }
        try {
            $sample = self::renderWithTemplate($type, $normalized, self::sampleParams($type));
        } catch (\Throwable $e) {
            return $fail('R12 模板无法生成示例链接');
        }
        return ['valid' => true, 'reason' => '', 'normalized' => $normalized, 'sample' => $sample];
    }

    /**
     * 编译模板为具名锚定正则 + token 序列。
     *
     * @return array{regex:string, tokens:array, staticSegments:array}
     */
    public static function compile(string $type, string $template): array
    {
        $empty = ['regex' => '', 'tokens' => [], 'staticSegments' => []];
        if (!isset(self::TYPES[$type])) {
            return $empty;
        }
        $tokens = self::tokenize($template);
        if ($tokens === null) {
            return $empty;
        }
        $regex = '#^';
        $segments = [];
        foreach ($tokens as $token) {
            if ($token['type'] === 'literal') {
                $regex .= preg_quote((string)$token['value'], '#');
                foreach (explode('/', (string)$token['value']) as $seg) {
                    $seg = trim($seg);
                    if ($seg !== '') {
                        $segments[] = $seg;
                    }
                }
                continue;
            }
            $regex .= '(?P<' . $token['name'] . '>' . $token['pattern'] . ')';
        }
        $regex .= '/?$#';
        if (@preg_match($regex, '') === false) {
            return $empty;
        }
        return ['regex' => $regex, 'tokens' => $tokens, 'staticSegments' => $segments];
    }

    /**
     * 正向解析：仅 ACTIVE 态尝试，用当前生效模板反解出参数。
     *
     * @param string $cleanPath 已剥 base 与 /index.php 的干净路径
     * @return array<string, int|string>|null 例：['id' => 4]
     */
    public static function match(string $type, string $cleanPath, array $settings): ?array
    {
        if (!self::isActive($type, $settings)) {
            return null;
        }
        $compiled = self::compile($type, self::templateFor($type, $settings));
        if ($compiled['regex'] === '') {
            return null;
        }
        $clean = self::normalizePath($cleanPath);
        if (preg_match($compiled['regex'], $clean, $matches) !== 1) {
            return null;
        }
        return self::extractParams($compiled['tokens'], $matches);
    }

    /**
     * 反向渲染：ACTIVE 用当前模板，其余状态一律用默认模板。
     *
     * 任何异常都降级为默认路径，绝不向 SSR / sitemap 抛异常。
     */
    public static function render(string $type, array $params, array $settings): string
    {
        $default = self::DEFAULT_TEMPLATES[$type] ?? '/p/{id}';
        try {
            $template = self::isActive($type, $settings)
                ? self::templateFor($type, $settings)
                : $default;
            return self::renderWithTemplate($type, $template, $params);
        } catch (\Throwable $e) {
            // 降级：默认形状 + 合法参数；非法参数用安全值替代，保证仍能落到默认路由
            try {
                $safe = [];
                foreach (self::TYPES[$type]['placeholders'] ?? ['id'] as $name) {
                    $raw = (string)($params[$name] ?? '');
                    $pattern = '#^' . (self::PLACEHOLDERS[$name] ?? '[0-9]+') . '$#';
                    $safe[$name] = preg_match($pattern, $raw) === 1 ? $raw : '0';
                }
                return self::renderWithTemplate($type, $default, $safe);
            } catch (\Throwable $e2) {
                return $type === 'user' ? '/u/0' : ($type === 'category' ? '/c/0' : '/p/0');
            }
        }
    }

    /** 语义化包装：动态详情的干净路径 */
    public static function postPath(int $id, array $settings): string
    {
        return self::render('post', ['id' => $id], $settings);
    }

    /** 三态：ACTIVE / REVERTING / NEUTRAL */
    public static function mode(array $settings, string $type = 'post'): string
    {
        $default = self::DEFAULT_TEMPLATES[$type] ?? '/p/{id}';
        if (self::normalizePath(self::templateFor($type, $settings)) === self::normalizePath($default)) {
            return 'NEUTRAL';
        }
        return self::enabled($settings) ? 'ACTIVE' : 'REVERTING';
    }

    /** 当前类型是否处于 ACTIVE（新地址 200 / 旧地址 301） */
    public static function isActive(string $type, array $settings): bool
    {
        return self::mode($settings, $type) === 'ACTIVE';
    }

    /**
     * 默认路径 → 当前自定义路径（ACTIVE 时旧链接 301 的目标）。
     *
     * @return string|null 需要跳转时返回干净路径；已一致或不适用返回 null
     */
    public static function legacyToCustom(string $type, string $cleanPath, array $settings): ?string
    {
        if (!self::isActive($type, $settings)) {
            return null;
        }
        $default = self::DEFAULT_TEMPLATES[$type] ?? '/p/{id}';
        $compiled = self::compile($type, $default);
        if ($compiled['regex'] === '') {
            return null;
        }
        $clean = self::normalizePath($cleanPath);
        if (preg_match($compiled['regex'], $clean, $matches) !== 1) {
            return null;
        }
        $params = self::extractParams($compiled['tokens'], $matches);
        if ($params === null) {
            return null;
        }
        $custom = self::render($type, $params, $settings);
        return ($custom !== '' && $custom !== $clean) ? $custom : null;
    }

    /**
     * 自定义路径 → 默认路径（REVERTING 时新链接 301 的目标）。
     *
     * @return string|null 需要跳转时返回干净路径；已一致或不适用返回 null
     */
    public static function customToLegacy(string $type, string $cleanPath, array $settings): ?string
    {
        if (self::mode($settings, $type) !== 'REVERTING') {
            return null;
        }
        $compiled = self::compile($type, self::templateFor($type, $settings));
        if ($compiled['regex'] === '') {
            return null;
        }
        $clean = self::normalizePath($cleanPath);
        if (preg_match($compiled['regex'], $clean, $matches) !== 1) {
            return null;
        }
        $params = self::extractParams($compiled['tokens'], $matches);
        if ($params === null) {
            return null;
        }
        // REVERTING 态下 render() 天然使用默认模板
        $legacy = self::render($type, $params, $settings);
        return ($legacy !== '' && $legacy !== $clean) ? $legacy : null;
    }

    /**
     * 注入前端的只读快照：JSON 由 SeoInjector 用 JSON_HEX_* 安全编码。
     */
    public static function frontendPayload(array $settings): array
    {
        $payload = ['enabled' => self::enabled($settings)];
        foreach (self::TYPES as $type => $spec) {
            $payload[$type] = [
                'template' => self::templateFor($type, $settings),
                'active' => self::isActive($type, $settings),
                'default' => $spec['default'],
            ];
        }
        return $payload;
    }

    /** 总开关：设置值为字符串 '0'/'1'，同时兼容 bool / int 调用方 */
    private static function enabled(array $settings): bool
    {
        $value = $settings['url_rule_enabled'] ?? '0';
        return $value === true || $value === 1 || $value === '1';
    }

    /** 取当前模板（未配置回退默认） */
    private static function templateFor(string $type, array $settings): string
    {
        $spec = self::TYPES[$type] ?? null;
        if ($spec === null) {
            return self::DEFAULT_TEMPLATES[$type] ?? '/p/{id}';
        }
        $raw = $settings[$spec['key']] ?? '';
        $template = is_string($raw) ? trim($raw) : '';
        return $template === '' ? $spec['default'] : $template;
    }

    /** 净化模板：Security::purify + trim + 去控制字符 */
    private static function purifyTemplate(string $template): string
    {
        $clean = trim(Security::purify($template));
        $cleaned = preg_replace('/[\x00-\x1F\x7F]/', '', $clean);
        return is_string($cleaned) ? $cleaned : $clean;
    }

    /**
     * 模板 → token 序列（字面量 / 占位符）。
     * 未知占位符或同一占位符重复出现视为不可编译，返回 null。
     */
    private static function tokenize(string $template): ?array
    {
        if ($template === '') {
            return null;
        }
        $pieces = preg_split('#(\{[A-Za-z0-9_-]+\})#', $template, -1, PREG_SPLIT_DELIM_CAPTURE);
        if (!is_array($pieces)) {
            return null;
        }
        $tokens = [];
        $seen = [];
        foreach ($pieces as $piece) {
            if ($piece === '') {
                continue;
            }
            if (preg_match('/^\{([A-Za-z0-9_-]+)\}$/', $piece, $m) === 1) {
                $name = $m[1];
                if (!isset(self::PLACEHOLDERS[$name]) || isset($seen[$name])) {
                    return null;
                }
                $seen[$name] = true;
                $tokens[] = [
                    'type' => 'placeholder',
                    'name' => $name,
                    'value' => $name,
                    'pattern' => self::PLACEHOLDERS[$name],
                ];
                continue;
            }
            $tokens[] = [
                'type' => 'literal',
                'name' => '',
                'value' => $piece,
                'pattern' => '',
            ];
        }
        return $tokens === [] ? null : $tokens;
    }

    /** 用同一份 token 反向拼接干净路径 */
    private static function renderWithTemplate(string $type, string $template, array $params): string
    {
        if (!isset(self::TYPES[$type])) {
            throw new \InvalidArgumentException('Unknown URL rule type');
        }
        $tokens = self::tokenize($template);
        if ($tokens === null) {
            throw new \InvalidArgumentException('Invalid URL rule template');
        }
        $out = '';
        foreach ($tokens as $token) {
            if ($token['type'] === 'literal') {
                $out .= (string)$token['value'];
                continue;
            }
            $name = (string)$token['name'];
            if (!array_key_exists($name, $params)) {
                throw new \InvalidArgumentException('Missing URL rule parameter');
            }
            $value = (string)$params[$name];
            if (preg_match('#^' . $token['pattern'] . '$#', $value) !== 1) {
                throw new \InvalidArgumentException('Invalid URL rule parameter');
            }
            $out .= $value;
        }
        $out = self::normalizePath($out);
        if (str_contains($out, '..') || str_contains($out, '//')) {
            throw new \InvalidArgumentException('Unsafe URL rule path');
        }
        return $out;
    }

    /** 从具名匹配结果中提取参数（数字 id 转 int） */
    private static function extractParams(array $tokens, array $matches): ?array
    {
        $params = [];
        foreach ($tokens as $token) {
            if ($token['type'] !== 'placeholder') {
                continue;
            }
            $name = (string)$token['name'];
            $raw = (string)($matches[$name] ?? '');
            if ($raw === '') {
                return null;
            }
            $params[$name] = $name === 'id' ? (int)$raw : $raw;
        }
        return $params === [] ? null : $params;
    }

    /** 归一化干净路径：剥 /index.php、保证单前导 /、去尾部 / */
    private static function normalizePath(string $path): string
    {
        $clean = $path;
        if (str_starts_with($clean, '/index.php')) {
            $clean = substr($clean, strlen('/index.php'));
        }
        $clean = '/' . ltrim($clean, '/');
        return $clean === '/' ? '/' : rtrim($clean, '/');
    }

    /** 兼容 type=>template 与 configKey=>template 两种入参 */
    private static function extractTemplates(array $allTemplates): array
    {
        $out = self::DEFAULT_TEMPLATES;
        foreach ($allTemplates as $key => $value) {
            if (!is_string($value)) {
                continue;
            }
            if (isset(self::TYPES[(string)$key])) {
                $out[(string)$key] = self::purifyTemplate($value);
                continue;
            }
            foreach (self::TYPES as $type => $spec) {
                if ($key === $spec['key']) {
                    $out[$type] = self::purifyTemplate($value);
                    break;
                }
            }
        }
        return $out;
    }

    /** 预览用参数：固定示例 id=4、用户名 demo */
    private static function sampleParams(string $type): array
    {
        $params = [];
        foreach (self::TYPES[$type]['placeholders'] ?? [] as $name) {
            $params[$name] = $name === 'id' ? 4 : 'demo';
        }
        return $params;
    }
}
