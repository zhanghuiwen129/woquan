<?php
/**
 * 应用中心 · 站点端安装器
 *
 * 把从应用中心下载的 zip 包部署到本 woquan 站点：
 *  1. 下载响应签名验签 + sha256 校验（有签名必验，超限直接拒装）；
 *  2. zip 安全解压：拒绝 Zip Slip / 绝对路径 / 符号链接 / 超限条目与单文件；
 *  3. M4 交叉校验（manifest ↔ 签名头 ↔ 应用信息）+ 全量 PHP lint + 钩子白名单；
 *  4. 插件：把应用中心清单包适配成 woquan 可发现的格式
 *     （目录 PascalCase、命名空间 Hublog\Plugin\{X}、init() 入口、docblock 元信息、
 *      并重写 plugin.json 使 name=目录名且只保留 woquan 白名单字段）；
 *  5. M3 staging 原子切换：写 staging → 备份 → rename 旧包 → rename 新包 → 记录基线，
 *     任一步失败反向回滚，目标包始终保持可用；
 *  6. 主题：部署 theme.json + contract.json + 骨架页到 templates/{slug}/。
 *
 * 适配逻辑移植自应用中心 app/Services/TargetSiteService.php::deployPluginForHublog，
 * 保持两端包格式兼容。
 */

declare(strict_types=1);

namespace Hublog\Core;

class AppCenterInstaller
{
    private const MAX_PACKAGE = 20971520;   // 20MB（下载与 zip 本体）
    private const MAX_UNPACK = 104857600;   // 100MB（解压后总量）
    private const MAX_ENTRIES = 5000;       // L1：zip 条目上限
    private const MAX_FILE = 20971520;      // L1：zip 单文件上限
    private const MAX_PHP_LINT = 1000;      // M4：最多 lint 1000 个 PHP 文件

    /** @var string|null 测试用根目录覆盖（生产恒为 null）。 */
    private static ?string $testRoot = null;

    /** 测试钩子：把部署根目录指向临时目录，避免污染生产 plugins/ 与 templates/。 */
    public static function setTestRoot(?string $root): void
    {
        self::$testRoot = $root;
    }

    /** 供 AppCenterClient 把下载临时文件也放进测试根目录。 */
    public static function testRoot(): ?string
    {
        return self::$testRoot;
    }

    /** 根目录（woquan 项目根）。 */
    private static function root(): string
    {
        return self::$testRoot ?? dirname(__DIR__, 2);
    }

    private static function pluginDir(): string
    {
        return self::root() . '/plugins';
    }

    private static function themeDir(): string
    {
        return self::root() . '/templates/';
    }

    /**
     * 从应用中心在线安装/更新一个应用。
     *
     * @param array<string,mixed> $app 中心应用信息（含 id/slug/type/title 等）
     * @param string $zipPath 下载得到的 zip 文件路径
     * @param array<string,string>|string $headers 响应头数组；兼容旧调用传单个 hash 字符串
     * @return array<string,mixed>
     */
    public static function install(array $app, string $zipPath, array|string $headers = []): array
    {
        // 确保 AppCenterClientException（与 AppCenterClient 同文件定义）可被自动加载。
        class_exists(AppCenterClient::class, true);

        $appId = (int)($app['id'] ?? 0);
        $slug = (string)($app['slug'] ?? '');
        $type = (string)($app['type'] ?? 'plugin');
        $version = (string)($app['latest_version'] ?? $app['version'] ?? '1.0.0');
        if ($appId <= 0 || $slug === '' || !in_array($type, ['plugin', 'theme'], true)) {
            throw new AppCenterClientException('应用信息不完整或类型不合法', 0);
        }

        $legacyBinary = false;
        if (is_string($headers)) {
            // 旧调用：第三个参数是 hash 字符串，不涉及响应签名。
            $headers = ['X-Package-Hash' => $headers];
        }
        if (!is_file($zipPath)) {
            if ($zipPath === '' || !str_starts_with($zipPath, "PK\x03\x04")) {
                throw new AppCenterClientException('下载内容为空或应用包文件不存在', 0);
            }
            $legacyBinary = true; // 老探针直接传 zip 二进制
        }

        // 1) 响应签名（fail-closed）+ sha256 本体校验，均在触碰 target 前完成。
        $sig = PackageSignature::validateHeaders($headers);
        $declaredHash = (string)($sig['hash'] ?? '');
        if ($declaredHash === '') {
            throw new AppCenterClientException('应用包缺少 X-Package-Hash，已拒绝安装', PackageSignature::ERR_HASH_MISMATCH);
        }
        $actualHash = $legacyBinary
            ? hash('sha256', $zipPath)
            : (string)@hash_file('sha256', $zipPath);
        if (!hash_equals(strtolower($declaredHash), strtolower($actualHash))) {
            throw new AppCenterClientException('应用包校验失败（sha256 不匹配），已拒绝安装', PackageSignature::ERR_HASH_MISMATCH);
        }

        if (!empty($sig['signed'])) {
            $signedAppId = (string)($sig['fields']['app_id'] ?? '');
            $signedSlug = (string)($sig['fields']['slug'] ?? '');
            if ($signedAppId !== (string)$appId
                || self::normalizeSlug($signedSlug) !== self::normalizeSlug($slug)) {
                throw new AppCenterClientException('签名头与应用信息不一致', PackageSignature::ERR_MANIFEST_MISMATCH);
            }
            $expectedVersion = (string)($sig['fields']['version'] ?? '');
        } else {
            // 老中心没有签名头：保持既有行为，版本取详情里的值。
            $expectedVersion = $version;
        }

        // 2) 落隔离工作目录 + 安全解压
        $tmpBase = self::root() . '/cache/app-center-tmp';
        self::ensureDir($tmpBase);
        $workDir = $tmpBase . '/install_' . bin2hex(random_bytes(6));
        self::ensureDir($workDir);
        $zipFile = $workDir . '/package.zip';
        $extractDir = $workDir . '/extracted';
        $stage = null;
        $stageCreated = false;
        $stageMoved = false;
        $old = null;
        $targetMoved = false;
        $backup = null;

        try {
            if ($legacyBinary) {
                if (@file_put_contents($zipFile, $zipPath) === false) {
                    throw new \RuntimeException('无法写入临时应用包');
                }
            } elseif (!@copy($zipPath, $zipFile)) {
                throw new \RuntimeException('无法复制临时应用包');
            }
            self::extractZip($zipFile, $extractDir);
            $source = self::singleRoot($extractDir);
            $manifest = self::readManifest($source, $type, $slug);

            // 3) 计算目标目录
            $dirName = $type === 'plugin'
                ? self::pascalSlug((string)($manifest['name'] ?? $slug))
                : (self::safeDirName((string)($manifest['id'] ?? $slug)) ? (string)($manifest['id'] ?? $slug) : $slug);
            if ($dirName === '') {
                $dirName = $type === 'plugin' ? self::pascalSlug($slug) : $slug;
            }
            $base = $type === 'plugin' ? self::pluginDir() : rtrim(self::themeDir(), '/');
            self::ensureDir($base);
            $target = $base . '/' . $dirName;
            if (!self::pathSafe($base, $target)) {
                throw new \RuntimeException('部署路径越界');
            }

            // 4) M4 交叉校验 + 钩子白名单（全部在触碰 target 之前）
            self::assertCrossChecks($manifest, $app, $expectedVersion, $source, $type, $dirName);

            // 5) staging 目录：所有写入（适配 + 全量 lint）都先落在目标父目录内的临时目录
            $stage = $base . '/.ac-stage_' . bin2hex(random_bytes(6));
            if (!self::pathSafe($base, $stage)) {
                throw new \RuntimeException('staging 路径越界');
            }
            self::ensureDir($stage);
            $stageCreated = true;

            $warnings = [];
            if (!empty($sig['warning'])) {
                $warnings[] = (string)$sig['warning'];
            }
            if ($type === 'plugin') {
                $warnings = array_merge($warnings, self::deployPlugin($source, $stage, $manifest, $dirName));
            } else {
                self::copyTree($source, $stage);
                $warnings = array_merge($warnings, self::checkThemeContract($stage));
            }
            self::lintTree($stage);

            // 6) 覆盖前备份（保留既有备份策略）
            if (is_dir($target)) {
                $backupDir = self::root() . '/cache/app-center-backups';
                self::ensureDir($backupDir);
                $backup = $backupDir . '/' . preg_replace('/[^a-zA-Z0-9_-]/', '_', $dirName) . '-' . date('YmdHis');
                self::copyTree($target, $backup);
            }

            // 7) 原子切换
            if (is_dir($target)) {
                $old = $target . '.ac-old-' . bin2hex(random_bytes(4));
                if (!@rename($target, $old)) {
                    $old = null;
                    throw new AppCenterClientException('目标目录被占用，无法切换新包', PackageSignature::ERR_ROLLBACK_FAILED);
                }
                $targetMoved = true;
            }
            if (!@rename($stage, $target)) {
                throw new AppCenterClientException('staging 切换失败，目标目录可能被占用', PackageSignature::ERR_ROLLBACK_FAILED);
            }
            $stageMoved = true;
            $stageCreated = false;

            // 8) 记录 + 基线。失败也要回滚到旧包。
            try {
                AppCenterStore::recordInstall($type, $dirName, [
                    'app_id' => $appId,
                    'slug' => $dirName,
                    'version' => $expectedVersion,
                    'hash' => $actualHash,
                    'backup' => $backup,
                    'source' => 'appcenter',
                    'key_id' => (string)($sig['key_id'] ?? ''),
                    'sign_verified' => !empty($sig['verified']),
                    'signed_at' => (int)($sig['signed_at'] ?? 0),
                ]);
                $baseline = AppCenterStore::buildBaseline($type, $dirName, $target);
            } catch (\Throwable $e) {
                // 记录区本身可能就是故障点（如缓存目录不可写）；清理失败不能掩盖回滚错误。
                try {
                    AppCenterStore::removeInstall($type, $dirName);
                    AppCenterStore::deleteBaseline($type, $dirName);
                } catch (\Throwable $ignore) {
                    // 忽略清理失败，保持 429 语义。
                }
                throw new AppCenterClientException(
                    '写入安装记录失败，已回滚旧包：' . $e->getMessage(),
                    PackageSignature::ERR_ROLLBACK_FAILED
                );
            }

            if ($old !== null) {
                self::removeTree($old);
                $old = null;
            }

            return [
                'app_id' => $appId,
                'type' => $type,
                'slug' => $dirName,
                'version' => $expectedVersion,
                'deploy_path' => $target,
                'backup' => $backup,
                'warnings' => $warnings,
                'baseline' => $baseline,
                'sign_verified' => !empty($sig['verified']),
                'key_id' => (string)($sig['key_id'] ?? ''),
            ];
        } catch (\Throwable $e) {
            // 步骤 3 之后失败：反向 rename old→target；步骤 5 失败：清理 stage。
            if ($stageMoved && is_dir($target)) {
                self::removeTree($target);
            }
            if ($targetMoved && $old !== null && is_dir($old)) {
                @rename($old, $target);
            }
            if ($stageCreated && $stage !== null && is_dir($stage)) {
                self::removeTree($stage);
            }
            throw $e;
        } finally {
            self::removeTree($workDir);
        }
    }

    /** 卸载：删目录 + 删记录 + 删基线（目录先备份）。 */
    public static function uninstall(string $type, string $slug): array
    {
        if (!in_array($type, ['plugin', 'theme'], true)) {
            throw new AppCenterClientException('应用类型不合法', 0);
        }
        if (!self::safeDirName($slug)) {
            throw new AppCenterClientException('目录名不合法', 0);
        }
        $base = $type === 'plugin' ? self::pluginDir() : rtrim(self::themeDir(), '/');
        $target = $base . '/' . $slug;
        if (!self::pathSafe($base, $target)) {
            throw new \RuntimeException('目标路径越界');
        }
        if (!is_dir($target)) {
            throw new AppCenterClientException('本机未找到该扩展', 404);
        }
        $backupDir = self::root() . '/cache/app-center-backups';
        self::ensureDir($backupDir);
        $backup = $backupDir . '/' . preg_replace('/[^a-zA-Z0-9_-]/', '_', $slug) . '-uninstall-' . date('YmdHis');
        self::copyTree($target, $backup);
        self::removeTree($target);
        AppCenterStore::removeInstall($type, $slug);
        AppCenterStore::deleteBaseline($type, $slug);
        return ['type' => $type, 'slug' => $slug, 'removed' => true, 'backup' => $backup];
    }

    // ==================== M4 校验 ====================

    /**
     * 清单 / 签名头 / 应用信息交叉校验。任一失败 427；钩子与内容策略失败 428。
     * 本方法只读 source，绝不触碰 target。
     */
    private static function assertCrossChecks(
        array $manifest,
        array $app,
        string $expectedVersion,
        string $source,
        string $type,
        string $dirName
    ): void {
        // 主题以 theme.json:id 作为标识（name 是展示名），插件仍用 name。
        $manifestIdentity = $type === 'theme'
            ? (string)($manifest['id'] ?? $manifest['name'] ?? '')
            : (string)($manifest['name'] ?? '');
        $manifestName = self::normalizeSlug($manifestIdentity);
        $appSlug = self::normalizeSlug((string)($app['slug'] ?? ''));
        if ($manifestName === '' || !hash_equals($appSlug, $manifestName)) {
            throw new AppCenterClientException(
                $type === 'theme' ? 'theme.id 与应用 slug 不一致' : 'manifest.name 与应用 slug 不一致',
                PackageSignature::ERR_MANIFEST_MISMATCH
            );
        }
        // 清单未声明 type 时按应用类型兜底（woquan 原生 theme.json 本身没有 type 字段）。
        if ((string)($manifest['type'] ?? $type) !== (string)($app['type'] ?? '')) {
            throw new AppCenterClientException('manifest.type 与应用类型不一致', PackageSignature::ERR_MANIFEST_MISMATCH);
        }
        // 版本以「签名头 X-Package-Version」为准，不用 app.latest_version（用户可能指定旧版）。
        if ((string)($manifest['version'] ?? '') !== $expectedVersion) {
            throw new AppCenterClientException('manifest.version 与请求/签名版本不一致', PackageSignature::ERR_MANIFEST_MISMATCH);
        }
        if ($type === 'theme') {
            $themeId = (string)($manifest['id'] ?? '');
            if ($themeId === '' || !self::safeDirName($themeId) || $themeId !== $dirName) {
                throw new AppCenterClientException('主题 manifest.id 缺失或与部署目录名不一致', PackageSignature::ERR_MANIFEST_MISMATCH);
            }
        } else {
            $entry = (string)($manifest['entry'] ?? 'Plugin.php');
            if (!self::safeFileName($entry) || !is_file($source . '/' . $entry)) {
                throw new AppCenterClientException('插件入口文件不存在：' . $entry, PackageSignature::ERR_MANIFEST_MISMATCH);
            }
        }

        $hooks = $manifest['hooks'] ?? [];
        if (!is_array($hooks)) {
            throw new AppCenterClientException('manifest.hooks 格式错误', PackageSignature::ERR_CONTENT_REJECTED);
        }
        $allowed = self::allowedHooks();
        foreach ($hooks as $hook) {
            $tag = is_scalar($hook) ? (string)$hook : '';
            if (preg_match('/^[a-z][a-z0-9_]{0,63}$/D', $tag) !== 1 || !in_array($tag, $allowed, true)) {
                throw new AppCenterClientException('声明了未被允许的钩子：' . $tag, PackageSignature::ERR_CONTENT_REJECTED);
            }
        }
    }

    /** 递归全量 PHP lint，返回首个错误；超过 1000 个文件直接拒绝。 */
    private static function lintTree(string $dir): void
    {
        $files = [];
        if (is_dir($dir)) {
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)
            );
            foreach ($iterator as $info) {
                /** @var \SplFileInfo $info */
                if ($info->isFile() && strtolower($info->getExtension()) === 'php') {
                    $files[] = $info->getPathname();
                }
            }
        }
        sort($files, SORT_STRING);
        if (count($files) > self::MAX_PHP_LINT) {
            throw new AppCenterClientException('PHP 文件数超过 lint 上限（' . self::MAX_PHP_LINT . '）', PackageSignature::ERR_CONTENT_REJECTED);
        }
        $bad = [];
        foreach ($files as $file) {
            $error = self::phpLint($file);
            if ($error !== '') {
                $bad[] = basename($file) . ': ' . $error;
            }
        }
        if ($bad !== []) {
            throw new AppCenterClientException(
                '应用包内 PHP 语法错误：' . implode('；', $bad),
                PackageSignature::ERR_CONTENT_REJECTED
            );
        }
    }

    /** 允许的钩子白名单；常量未定义时走与 bootstrapDefaults 一致的安全默认（含 routes_register）。 */
    private static function allowedHooks(): array
    {
        // 框架内置前台扩展点强制允许，避免站点 config 的历史白名单挡住新主题/插件。
        $core = ['front_path_alias', 'front_html', 'sitemap_urls'];
        if (defined('APP_CENTER_ALLOWED_HOOKS') && is_array(APP_CENTER_ALLOWED_HOOKS)) {
            $configured = array_values(array_map('strval', APP_CENTER_ALLOWED_HOOKS));
            return array_values(array_unique(array_merge($core, $configured)));
        }
        return array_merge($core, [
            'routes_register',
            'post_created',
            'post_updated',
            'post_deleted',
            'post_commented',
            'post_liked',
            'post_viewed',
        ]);
    }

    /** slug 归一化：小写 + 非字母数字折叠为 '-' + 去首尾 '-'。 */
    private static function normalizeSlug(string $value): string
    {
        $normalized = strtolower(trim($value));
        $normalized = preg_replace('/[^a-z0-9]+/', '-', $normalized) ?? '';
        return trim($normalized, '-');
    }

    // ==================== 适配核心（移植自应用中心） ====================

    /** 把清单包适配成 woquan 可发现的 Hublog 插件格式。 */
    private static function deployPlugin(string $source, string $target, array $manifest, string $dirName): array
    {
        self::copyTree($source, $target);
        $entry = self::safeFileName((string)($manifest['entry'] ?? 'Plugin.php')) ? (string)($manifest['entry'] ?? 'Plugin.php') : 'Plugin.php';
        $entryPath = $target . '/' . $entry;
        $warnings = [];
        if (!is_file($entryPath)) {
            return ['入口文件不存在：' . $entry];
        }

        $content = (string)@file_get_contents($entryPath);
        $pascal = self::pascalSlug((string)($manifest['name'] ?? $dirName));
        if ($pascal === '') {
            $pascal = $dirName;
        }

        // 1) 注入 woquan parseMeta 需要的 docblock（清单优先）
        $title = self::oneLine((string)($manifest['title'] ?? $manifest['name'] ?? $dirName));
        $description = self::oneLine((string)($manifest['description'] ?? ''));
        $version = self::oneLine((string)($manifest['version'] ?? '1.0.0'));
        $author = self::oneLine((string)($manifest['author'] ?? 'appcenter'));
        $doc = "/**\n * " . $title . "\n"
            . " * " . $description . "\n"
            . " * @name " . $title . "\n"
            . " * @description " . $description . "\n"
            . " * @version " . $version . "\n"
            . " * @author " . $author . "\n */\n";
        $content = preg_replace('/<\?php\s*\/\*\*.*?\*\//s', '<?php', $content, 1) ?? $content;
        $content = preg_replace('/<\?php\s*/', "<?php\n" . $doc . "\n", $content, 1) ?? $content;

        // 2) 命名空间：任意 AppCenter\...\Plugin\{X} → Hublog\Plugin\{Pascal}
        if (preg_match('/^namespace\s+[^;]+;/m', $content, $m) === 1) {
            $content = str_replace($m[0], 'namespace Hublog\\Plugin\\' . $pascal . ';', $content);
        } else {
            $content = preg_replace('/(<\?php\s*(?:\/\*\*.*?\*\/\s*)?)/s', '${1}namespace Hublog\\Plugin\\' . $pascal . ";\n", $content, 1) ?? $content;
            $warnings[] = '源文件缺少命名空间，已注入 Hublog\\Plugin\\' . $pascal;
        }

        // 3) HookEngine → woquan Hook；boot(HookEngine) → init()
        $hadHookEngine = strpos($content, 'HookEngine') !== false;
        if ($hadHookEngine) {
            $content = str_replace('use AppCenter\\Services\\HookEngine;', 'use Hublog\\Core\\Hook;', $content);
            $content = str_replace('$hooks->', 'Hook::', $content);
        }
        if (preg_match('/function\s+init\s*\(/', $content) !== 1) {
            if (preg_match('/function\s+boot\s*\([^)]*\)/', $content) === 1) {
                $content = preg_replace('/function\s+boot\s*\([^)]*\)/', 'function init()', $content, 1) ?? $content;
                $warnings[] = '已将 boot(HookEngine) 适配为 woquan 的 init()';
            } else {
                $pos = strrpos($content, '}');
                if ($pos !== false) {
                    $content = substr($content, 0, $pos)
                        . "\n    public function init(): void { /* 由应用中心在线安装生成，按需补全业务逻辑 */ }\n"
                        . substr($content, $pos);
                    $warnings[] = '源文件无 init()，已注入空实现';
                }
            }
        }

        if (@file_put_contents($entryPath, $content) === false) {
            throw new \RuntimeException('无法写入适配后的插件入口');
        }
        if ($hadHookEngine) {
            $warnings[] = 'HookEngine 调用已转换为 Hublog\\Core\\Hook 静态方法';
        }

        // 4) 适配后语法自检（语法坏了就不让装，避免拖垮全站插件加载）
        $lint = self::phpLint($entryPath);
        if ($lint !== '') {
            throw new \RuntimeException('适配后插件入口语法错误：' . $lint);
        }

        // 5) 清单适配：woquan 要求 plugin.json:name 必须等于目录名，且只接受白名单字段。
        //    应用中心包里的 name 是「小写 slug」、type/entry 等字段 woquan 并不认识，
        //    直接原样落盘会被 PluginManifest 判非法，插件永远不会被加载。
        self::writeHublogManifest($target, $manifest, $dirName, $title, $description, $version, $author);

        return $warnings;
    }

    /**
     * 把应用中心 plugin.json 改写成 woquan PluginManifest 可接受的清单。
     *
     * - name 固定为部署目录名（PascalCase），与 woquan 的扫描规则一致；
     * - 只保留 woquan 白名单字段，丢弃 type/entry/category/tags/requires 等应用中心字段；
     * - core_version / permissions / hooks / required_tables 等生命周期字段原样保留。
     */
    private static function writeHublogManifest(
        string $target,
        array $manifest,
        string $dirName,
        string $title,
        string $description,
        string $version,
        string $author
    ): void {
        $out = [
            'name' => $dirName,
            'title' => $title,
            'description' => $description,
            'version' => $version,
            'author' => $author,
        ];
        $allowed = [
            'link', 'core_version', 'permissions', 'hooks', 'required_tables', 'required_columns',
            'drop_tables_on_uninstall', 'admin_menu', 'admin_settings',
            'install_hook', 'uninstall_hook', 'upgrade_hook',
        ];
        foreach ($allowed as $key) {
            if (array_key_exists($key, $manifest)) {
                $out[$key] = $manifest[$key];
            }
        }
        if (@file_put_contents(
            $target . '/plugin.json',
            json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n"
        ) === false) {
            throw new \RuntimeException('无法写入 woquan 插件清单 plugin.json');
        }
    }

    /** 主题契约自检：theme.json + contract.json + 三页骨架。 */
    private static function checkThemeContract(string $dir): array
    {
        $warnings = [];
        if (!is_file($dir . '/theme.json')) {
            $warnings[] = '主题缺少 theme.json';
        }
        $contract = [];
        if (is_file($dir . '/contract.json')) {
            $decoded = json_decode((string)@file_get_contents($dir . '/contract.json'), true);
            $contract = is_array($decoded) ? $decoded : [];
        } else {
            $warnings[] = '主题缺少 contract.json（契约校验可能不完整）';
        }

        // woquan 原生主题：18 个骨架页 + 静态资源；安装阶段只告警，启用时 Theme::validate 强校验。
        if ((string)($contract['schema'] ?? '') === 'hublog-theme-contract/1.0') {
            foreach (Theme::REQUIRED_PAGES as $page) {
                if (!is_file($dir . '/' . $page . '.html')) {
                    $warnings[] = '主题缺少 woquan 页面 ' . $page . '.html';
                }
            }
            foreach (['assets/css/style.css', 'assets/js/app.js', 'assets/js/modules', 'assets/images/default-avatar.svg'] as $asset) {
                if (!file_exists($dir . '/' . $asset)) {
                    $warnings[] = '主题缺少资源 ' . $asset;
                }
            }
            return $warnings;
        }

        // 应用中心预览主题（历史三页契约）
        foreach (['index.html', 'apps.html', 'app.html'] as $file) {
            if (!is_file($dir . '/' . $file)) {
                $warnings[] = '主题缺少 ' . $file;
            }
        }
        return $warnings;
    }

    /** 读清单（plugin.json / theme.json），失败从 docblock 兜底。 */
    private static function readManifest(string $dir, string $type, string $slug): array
    {
        $file = $dir . '/' . ($type === 'theme' ? 'theme.json' : 'plugin.json');
        if (is_file($file)) {
            $decoded = json_decode((string)@file_get_contents($file), true);
            if (is_array($decoded)) {
                return $decoded;
            }
        }
        $entry = $dir . '/Plugin.php';
        $out = [
            'name' => $slug,
            'type' => $type,
            'entry' => 'Plugin.php',
            'version' => '1.0.0',
            'title' => $slug,
            'description' => '',
            'author' => '',
        ];
        if (is_file($entry)) {
            $head = (string)@file_get_contents($entry);
            foreach (['title', 'name', 'version', 'description', 'author'] as $field) {
                if (preg_match('/@' . $field . '\s+(.+)$/m', $head, $m) === 1) {
                    $out[$field === 'name' ? 'title' : $field] = trim($m[1]);
                }
            }
        }
        return $out;
    }

    // ==================== 通用文件工具 ====================

    /** 安全解压 zip（拒绝 Zip Slip / 绝对路径 / 符号链接 / 条目数 / 单文件 / 总量超限）。 */
    private static function extractZip(string $zipFile, string $dest): void
    {
        if (!class_exists(\ZipArchive::class)) {
            throw new \RuntimeException('服务端缺少 zip 扩展');
        }
        if ((int)@filesize($zipFile) > self::MAX_PACKAGE) {
            throw new AppCenterClientException('应用包超过大小上限', PackageSignature::ERR_TOO_LARGE);
        }
        $zip = new \ZipArchive();
        $rc = $zip->open($zipFile);
        if ($rc !== true) {
            throw new \RuntimeException('无法打开 zip 应用包（code=' . $rc . '）');
        }
        self::ensureDir($dest);
        $base = realpath($dest);
        if ($base === false) {
            $zip->close();
            throw new \RuntimeException('解压目录不可访问');
        }
        try {
            if ($zip->numFiles > self::MAX_ENTRIES) {
                throw new AppCenterClientException('应用包条目数超过上限（' . self::MAX_ENTRIES . '）', PackageSignature::ERR_TOO_LARGE);
            }
            $total = 0;
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $stat = $zip->statIndex($i);
                if (!is_array($stat)) {
                    continue;
                }
                $name = (string)($stat['name'] ?? '');
                $size = (int)($stat['size'] ?? 0);
                if ($size > self::MAX_FILE) {
                    throw new AppCenterClientException('应用包单文件超过 20MB：' . $name, PackageSignature::ERR_TOO_LARGE);
                }
                $total += $size;
                if (!self::safeZipEntry($name, $stat)) {
                    throw new \RuntimeException('应用包包含不安全路径：' . $name);
                }
            }
            if ($total > self::MAX_UNPACK) {
                throw new AppCenterClientException('解压后总大小超过上限', PackageSignature::ERR_TOO_LARGE);
            }
            if (!$zip->extractTo($base)) {
                throw new \RuntimeException('解压失败');
            }
            // 解压后再查符号链接并清理越界
            $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($base, \FilesystemIterator::SKIP_DOTS));
            foreach ($iterator as $info) {
                /** @var \SplFileInfo $info */
                if (is_link($info->getPathname())) {
                    @unlink($info->getPathname());
                    throw new \RuntimeException('应用包包含符号链接，已拒绝');
                }
                if (!self::pathSafe($base, $info->getPathname())) {
                    throw new \RuntimeException('解压路径越界');
                }
            }
        } finally {
            $zip->close();
        }
    }

    private static function safeZipEntry(string $name, array $stat): bool
    {
        if ($name === '' || strpos($name, "\0") !== false) {
            return false;
        }
        if (str_starts_with($name, '/') || str_starts_with($name, '\\') || preg_match('/^[A-Za-z]:/', $name) === 1) {
            return false;
        }
        if (preg_match('#://#', $name) === 1) {
            return false;
        }
        foreach (explode('/', str_replace('\\', '/', $name)) as $seg) {
            if ($seg === '..') {
                return false;
            }
        }
        $external = (int)($stat['external_attributes'] ?? 0);
        $mode = ($external >> 16) & 0177777;
        return !((($mode & 0170000) === 0120000)); // 拒绝符号链接
    }

    /** zip 单一顶层目录。 */
    private static function singleRoot(string $dir): string
    {
        $children = [];
        foreach (scandir($dir, SCANDIR_SORT_ASCENDING) ?: [] as $item) {
            if ($item !== '.' && $item !== '..') {
                $children[] = $item;
            }
        }
        return count($children) === 1 && is_dir($dir . '/' . $children[0]) ? $dir . '/' . $children[0] : $dir;
    }

    /** 递归复制目录。 */
    private static function copyTree(string $src, string $dst): void
    {
        if (!is_dir($src)) {
            return;
        }
        self::ensureDir($dst);
        foreach (scandir($src, SCANDIR_SORT_ASCENDING) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $s = $src . '/' . $entry;
            $d = $dst . '/' . $entry;
            if (is_dir($s)) {
                self::copyTree($s, $d);
            } elseif (is_file($s)) {
                @copy($s, $d);
            }
        }
    }

    /** 递归删除目录/文件。 */
    public static function removeTree(string $target): void
    {
        if (is_link($target) || (is_file($target))) {
            @unlink($target);
            return;
        }
        if (!is_dir($target)) {
            return;
        }
        foreach (scandir($target, SCANDIR_SORT_ASCENDING) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            self::removeTree($target . '/' . $entry);
        }
        @rmdir($target);
    }

    private static function ensureDir(string $dir): void
    {
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new \RuntimeException('无法创建目录：' . $dir);
        }
    }

    private static function pathSafe(string $base, string $target): bool
    {
        $baseReal = realpath($base);
        if ($baseReal === false) {
            return false;
        }
        $targetReal = realpath($target);
        if ($targetReal === false) {
            $parent = realpath(dirname($target));
            if ($parent === false) {
                return false;
            }
            $targetReal = $parent . '/' . basename($target);
        }
        $baseN = rtrim(str_replace('\\', '/', $baseReal), '/');
        $targetN = rtrim(str_replace('\\', '/', $targetReal), '/');
        return $targetN === $baseN || strpos($targetN, $baseN . '/') === 0;
    }

    private static function pascalSlug(string $slug): string
    {
        $parts = preg_split('/[^a-zA-Z0-9]+/', $slug, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $out = '';
        foreach ($parts as $part) {
            $out .= ucfirst($part);
        }
        return $out;
    }

    private static function safeDirName(string $name): bool
    {
        return preg_match('/^[A-Za-z][A-Za-z0-9_-]{0,63}$/', $name) === 1;
    }

    private static function safeFileName(string $name): bool
    {
        return preg_match('/^[A-Za-z][A-Za-z0-9_.-]{0,127}$/', $name) === 1 && strpos($name, '..') === false;
    }

    private static function oneLine(string $text): string
    {
        return trim(preg_replace('/[\r\n]+/', ' ', $text) ?? $text);
    }

    /** 用 PHP 二进制做语法检查，返回错误串或空。 */
    private static function phpLint(string $file): string
    {
        $bin = defined('PHP_BINARY') ? PHP_BINARY : 'php';
        $cmd = escapeshellarg($bin) . ' -l ' . escapeshellarg($file) . ' 2>&1';
        $out = [];
        @exec($cmd, $out, $code);
        return $code === 0 ? '' : implode(' ', $out);
    }
}
