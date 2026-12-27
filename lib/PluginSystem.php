<?php
declare(strict_types=1);
/**
 * OpenFlow Plugin System — hooks, actions, filters engine
 *
 * Usage in plugins:
 *   PluginSystem::add_action('admin_sidebar_menu', function() { echo '<a href="...">My Plugin</a>'; });
 *   PluginSystem::add_filter('article_save', function($data) { $data['extra'] = 'value'; return $data; });
 */

class PluginSystem {
    private static array $actions = [];
    private static array $filters = [];
    private static array $plugins = [];
    private static array $blocks = [];        // type => ['plugin','name','category','render','schema']
    private static array $cli = [];           // command => ['plugin','desc','cb']
    private static array $mcp = [];           // name => ['plugin','desc','schema','cb']
    private static bool $initialized = false;

    // ─── Hook Registration ───
    public static function add_action(string $hook, callable $callback, int $priority = 10): void {
        self::$actions[$hook][$priority][] = $callback;
    }

    /**
     * 触发动作钩子。
     *
     * 旁路契约：任何插件回调抛出的异常都在此被捕获并记录，绝不冒泡到调用方——
     * 业务主流程不能因为某个插件写坏而中断。
     *
     * @param string $hook    钩子名
     * @param mixed  ...$args 透传给回调的参数
     */
    public static function do_action(string $hook, mixed ...$args): void {
        if (empty(self::$actions[$hook])) return;
        ksort(self::$actions[$hook]);
        foreach (self::$actions[$hook] as $callbacks) {
            foreach ($callbacks as $cb) {
                try { call_user_func_array($cb, $args); }
                catch (\Throwable $e) { self::hook_error($hook, $e); }
            }
        }
    }

    public static function add_filter(string $hook, callable $callback, int $priority = 10): void {
        self::$filters[$hook][$priority][] = $callback;
    }

    /**
     * 应用过滤器钩子。
     *
     * 旁路契约：某个回调抛错时跳过该回调、保留上一轮的值继续，不中断主流程。
     *
     * @param string $hook    钩子名
     * @param mixed  $value   待过滤的值
     * @param mixed  ...$args 附加上下文
     * @return mixed 过滤后的值（全部回调失败时返回原值）
     */
    public static function apply_filters(string $hook, mixed $value, mixed ...$args): mixed {
        if (empty(self::$filters[$hook])) return $value;
        ksort(self::$filters[$hook]);
        foreach (self::$filters[$hook] as $callbacks) {
            foreach ($callbacks as $cb) {
                try { $value = call_user_func_array($cb, array_merge([$value], $args)); }
                catch (\Throwable $e) { self::hook_error($hook, $e); }
            }
        }
        return $value;
    }

    /** 钩子回调异常落盘（自身绝不抛出） */
    private static function hook_error(string $hook, \Throwable $e): void {
        try {
            $dir = defined('DATA_DIR') ? DATA_DIR : (__DIR__ . '/../data');
            $line = date('Y-m-d H:i:s') . " [hook:{$hook}] " . $e->getMessage()
                  . ' @ ' . $e->getFile() . ':' . $e->getLine() . PHP_EOL;
            @file_put_contents($dir . '/plugin-errors.log', $line, FILE_APPEND | LOCK_EX);
        } catch (\Throwable $ignore) {}
    }

    // ─── Registry & Directory Helpers (Platform v3) ───
    public static function plugins_dir(): string {
        $env = getenv('OF_PLUGINS_DIR');
        if (is_string($env) && trim($env) !== '' && is_dir(trim($env))) {
            return rtrim(trim($env), '/');
        }
        return __DIR__ . '/../plugins';
    }

    public static function registry_file(): string {
        $dataDir = defined('DATA_DIR') ? DATA_DIR : (__DIR__ . '/../data');
        return rtrim($dataDir, '/') . '/plugins.json';
    }

    /** 仅测试隔离用：重置静态注册表，便于在临时目录重复加载 */
    public static function reset_for_test(): void {
        self::$actions = [];
        self::$filters = [];
        self::$plugins = [];
        self::$blocks = [];
        self::$cli = [];
        self::$mcp = [];
        self::$apiRoutes = [];
        self::$adminMenus = [];
        self::$adminPages = [];
        self::$frontSlots = [];
        self::$frontAssets = [];
        self::$schedules = [];
        self::$initialized = false;
    }

    // ─── Plugin Loading (v2 plugin.json + v3 openflow-plugin.json) ───
    public static function load_plugins(): void {
        if (self::$initialized) return;
        self::$initialized = true;

        $pluginsDir = self::plugins_dir();
        $registry = function_exists('json_read') ? json_read(self::registry_file()) : [];

        if (!is_dir($pluginsDir)) return;
        $dirs = glob($pluginsDir . '/*', GLOB_ONLYDIR) ?: [];
        foreach ($dirs as $dir) {
            $pluginId = basename($dir);
            // v3 优先读 openflow-plugin.json，向下兼容 v2 plugin.json
            $v3Manifest = $dir . '/openflow-plugin.json';
            $v2Manifest = $dir . '/plugin.json';
            $manifest = is_file($v3Manifest) ? $v3Manifest : (is_file($v2Manifest) ? $v2Manifest : '');
            if ($manifest === '') continue;

            $meta = json_decode((string)file_get_contents($manifest), true);
            if (!is_array($meta) || empty($meta['id'])) continue;

            $runtime = strtolower(trim((string)($meta['runtime'] ?? 'php-inproc')));
            if (!in_array($runtime, ['php-inproc', 'service', 'client'], true)) {
                $runtime = 'php-inproc';
            }
            $entry = $dir . '/plugin.php';
            // php-inproc 必须有 plugin.php；service / client 允许纯声明式清单零 PHP 启动
            if ($runtime === 'php-inproc' && !is_file($entry)) continue;

            $category = strtolower(trim((string)($meta['category'] ?? 'community')));
            if (!in_array($category, ['core_module', 'flow', 'studio', 'community'], true)) {
                $category = 'community';
            }

            // 权限声明：manifest 未声明 permissions 的插件按「最小权限集」从严处理
            $meta['permissions'] = self::normalize_permissions($meta['permissions'] ?? null);
            $meta['schema_version'] = (int)($meta['schema_version'] ?? ($manifest === $v3Manifest ? 3 : 2));
            $meta['runtime'] = $runtime;
            $meta['category'] = $category;
            $meta['bundled'] = !isset($registry['installed'][$pluginId]);
            $meta['dir'] = $dir;
            if ($meta['schema_version'] < 3 && empty($meta['deprecation_notice'])) {
                $meta['deprecation_notice'] = "plugin.json (v{$meta['schema_version']}) 仍受向后兼容支持（至少保留 12 个月 / 2 个大版本过渡期），建议运行 `php bin/of plugin migrate plugins/{$pluginId}` 平滑升级为 openflow-plugin.json v3。";
            }

            // Check if plugin is enabled in registry
            $enabled = (bool)($registry['enabled'][$pluginId] ?? ($meta['enabled_by_default'] ?? true));
            $meta['enabled'] = $enabled;

            self::$plugins[$pluginId] = $meta;
            if ($enabled) {
                if (is_file($entry)) {
                    require_once $entry;
                }
                self::boot_declarative_v3($pluginId, $meta);
                self::do_action('plugin_loaded', $pluginId, $meta);
            }
        }
    }

    /**
     * Platform v3 声明式能力自动挂载（供纯 service / client 插件零样板代码接入后台与事件总线）
     */
    private static function boot_declarative_v3(string $pluginId, array $meta): void {
        // 1) 自动按 mount 声明挂载 TIPS 侧栏菜单与默认嵌入/状态页
        $mount = is_array($meta['mount'] ?? null) ? $meta['mount'] : [];
        if ($mount && !isset(self::$adminMenus[$pluginId])) {
            self::register_admin_menu([
                'id'    => $pluginId,
                'label' => (string)($mount['label'] ?? $meta['name'] ?? $pluginId),
                'area'  => (string)($mount['area'] ?? ''),
                'group' => (string)($mount['group'] ?? ''),
                'badge' => (string)($mount['badge'] ?? ($meta['category'] === 'flow' ? 'Flow' : ($meta['category'] === 'studio' ? 'Studio' : ''))),
                'subs'  => is_array($mount['subs'] ?? null) ? $mount['subs'] : [],
                'sort'  => (int)($mount['sort'] ?? 50),
            ]);
        }
        if ($mount && !isset(self::$adminPages[$pluginId])) {
            self::register_admin_page($pluginId, function () use ($pluginId, $meta, $mount): void {
                require_once __DIR__ . '/FamilyBridge.php';
                $subs = is_array($mount['subs'] ?? null) ? $mount['subs'] : [];
                $activeSub = (string)($_GET['sub'] ?? ($subs[0]['id'] ?? ''));
                $currentSpec = null;
                foreach ($subs as $s) {
                    if (is_array($s) && (string)($s['id'] ?? '') === $activeSub) { $currentSpec = $s; break; }
                }
                if ($subs && count($subs) > 1) {
                    echo '<nav class="of-ctabs">';
                    foreach ($subs as $s) {
                        $sid = (string)($s['id'] ?? '');
                        $on = $sid === $activeSub;
                        echo '<a class="of-ctab' . ($on ? ' on' : '') . '" href="/plugin-admin/' . urlencode($pluginId) . '?sub=' . urlencode($sid) . '">'
                            . htmlspecialchars((string)($s['label'] ?? $sid), ENT_QUOTES, 'UTF-8') . '</a>';
                    }
                    echo '</nav>';
                }
                if (is_array($currentSpec) && ($currentSpec['ui'] ?? '') === 'embedded' && !empty($currentSpec['path'])) {
                    echo FamilyBridge::renderEmbeddedHost($pluginId, (string)$currentSpec['path'], [
                        'title' => (string)($meta['name'] ?? $pluginId) . ' · ' . (string)($currentSpec['label'] ?? ''),
                    ]);
                    return;
                }
                echo '<div class="card"><h2>' . htmlspecialchars((string)($meta['name'] ?? $pluginId), ENT_QUOTES, 'UTF-8') . '</h2>'
                    . '<p class="hint">' . htmlspecialchars((string)($meta['description'] ?? ''), ENT_QUOTES, 'UTF-8') . '</p>'
                    . '<p class="hint">运行时：<code>' . htmlspecialchars((string)($meta['runtime'] ?? 'service'), ENT_QUOTES, 'UTF-8') . '</code> · 版本 '
                    . htmlspecialchars((string)($meta['version'] ?? '0.1.0'), ENT_QUOTES, 'UTF-8') . '</p></div>';
            });
        }

        // 2) 自动将 service 插件的 events.subscribes 注册到 EventBus
        $events = is_array($meta['events'] ?? null) ? $meta['events'] : [];
        $subscribes = is_array($events['subscribes'] ?? null) ? $events['subscribes'] : [];
        if ($subscribes && self::plugin_can($pluginId, 'events.sub')) {
            require_once __DIR__ . '/EventBus.php';
            require_once __DIR__ . '/FamilyBridge.php';
            $cfg = FamilyBridge::config($pluginId);
            $upstream = rtrim((string)($cfg['upstream'] ?? ($meta['service']['default_upstream'] ?? '')), '/');
            $webhookPath = (string)($events['webhook_path'] ?? '/api/openflow/events');
            $secret = (string)($cfg['secret'] ?? '');
            if ($upstream !== '') {
                $targetUrl = $upstream . '/' . ltrim($webhookPath, '/');
                foreach ($subscribes as $pattern) {
                    EventBus::subscribeRemote($pluginId, (string)$pattern, $targetUrl, $secret);
                }
            }
        }
    }

    /** 权限清单归一化：null（未声明）→ 基础集；数组 → 白名单交集 */
    public static function normalize_permissions($perms): array {
        $known = ['hooks','config','log','data.read','data.write','http','cdp','email','notify','schedule','api','menu','page','slot','asset','block','cli','mcp','events.pub','events.sub','ai.proxy'];
        if (!is_array($perms)) {
            // 未声明：只给基础能力（钩子观察/配置/日志）——老插件兼容，写能力需补声明
            return ['hooks','config','log'];
        }
        $out = [];
        foreach ($perms as $p) {
            $p = strtolower(trim((string)$p));
            if (in_array($p, $known, true)) $out[] = $p;
        }
        return array_values(array_unique($out)) ?: ['hooks','config','log'];
    }

    /** 插件是否已启用 */
    public static function is_enabled(string $pluginId): bool {
        if (isset(self::$plugins[$pluginId])) {
            return !empty(self::$plugins[$pluginId]['enabled']);
        }
        $registry = function_exists('json_read') ? json_read(self::registry_file()) : [];
        return !empty($registry['enabled'][$pluginId]);
    }

    /** 按分类筛选已注册插件（flow / studio / core_module / community） */
    public static function get_plugins_by_category(string $category): array {
        return array_filter(self::$plugins, fn(array $m) => ($m['category'] ?? 'community') === $category);
    }

    /** 插件是否被授予某权限（SDK 层能力闸门用） */
    public static function plugin_can(string $pluginId, string $perm): bool {
        $meta = self::$plugins[$pluginId] ?? null;
        if (!$meta) return false;
        return in_array($perm, (array)($meta['permissions'] ?? []), true);
    }

    /** 无权限调用的审计记录（谁想越权一目了然） */
    public static function permission_denied(string $pluginId, string $perm, string $api = ''): void {
        if (!defined('DATA_DIR')) return;
        $line = date('c') . " plugin={$pluginId} perm={$perm}" . ($api !== '' ? " api={$api}" : '') . " DENIED\n";
        @mkdir(DATA_DIR . '/plugins', 0775, true);
        @file_put_contents(DATA_DIR . '/plugin-permissions.log', $line, FILE_APPEND | LOCK_EX);
    }

    public static function get_plugins(): array { return self::$plugins; }

    // ─── Plugin Management ───
    public static function install_plugin(string $source): array {
        // Support GitHub shorthand: "user/repo" or full URL
        $pluginsDir = __DIR__ . '/../plugins';
        $pluginId = '';

        if (preg_match('/^[\w-]+\/[\w-]+$/', $source)) {
            // GitHub shorthand — build download URL
            $apiUrl = "https://api.github.com/repos/{$source}/releases/latest";
            $ch = curl_init($apiUrl);
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_USERAGENT => 'OpenFlow-CMS', CURLOPT_TIMEOUT => 15]);
            $resp = curl_exec($ch);
            $http = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            if ($http !== 200) return ['ok' => false, 'error' => "无法获取 {$source} 的最新版本"];
            $release = json_decode($resp, true);
            $zipUrl = $release['zipball_url'] ?? '';
            if (empty($zipUrl)) return ['ok' => false, 'error' => '未找到可下载的发布包'];
            $pluginId = $source;
            return self::install_from_url($zipUrl, $pluginId);
        }

        if (filter_var($source, FILTER_VALIDATE_URL)) {
            return self::install_from_url($source, basename(parse_url($source, PHP_URL_PATH)));
        }

        return ['ok' => false, 'error' => '不支持的来源格式，请使用 GitHub user/repo 或直接 ZIP URL'];
    }

    private static function install_from_url(string $url, string $pluginId): array {
        $pluginsDir = __DIR__ . '/../plugins';
        $tmp = sys_get_temp_dir() . '/openflow-plugin-' . md5($url) . '.zip';

        $ch = curl_init($url);
        $fp = fopen($tmp, 'w');
        curl_setopt_array($ch, [CURLOPT_FILE => $fp, CURLOPT_FOLLOWLOCATION => true, CURLOPT_TIMEOUT => 60, CURLOPT_USERAGENT => 'OpenFlow-CMS']);
        curl_exec($ch);
        $http = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        fclose($fp);

        if ($http !== 200) { unlink($tmp); return ['ok' => false, 'error' => "下载失败 (HTTP {$http})"]; }

        // Extract ZIP
        $zip = new ZipArchive();
        if ($zip->open($tmp) !== true) { unlink($tmp); return ['ok' => false, 'error' => '无法解压 ZIP']; }

        // Check if plugin.json exists in archive
        $hasManifest = false;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i);
            if (basename($name) === 'plugin.json') { $hasManifest = true; break; }
        }
        if (!$hasManifest) { $zip->close(); unlink($tmp); return ['ok' => false, 'error' => 'ZIP 中未找到 plugin.json']; }

        // 读 ZIP 内 manifest，做版本比较（降级安装需显式确认，防止误覆盖新版）
        $targetDir = $pluginsDir . '/' . $pluginId;
        $existingManifest = is_file($targetDir . '/plugin.json') ? (json_decode((string)file_get_contents($targetDir . '/plugin.json'), true) ?: []) : [];
        $newVersion = '';
        $newManifest = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i);
            if (basename($name) === 'plugin.json') {
                $m = json_decode((string)$zip->getFromIndex($i), true);
                if (!is_array($m)) $m = [];
                $newManifest = $m;
                $newVersion = (string)($m['version'] ?? '');
                // ZIP 内 id 与目标目录不一致 → 拒装（防装出不匹配目录）
                if (!empty($m['id']) && $m['id'] !== $pluginId) {
                    $zip->close(); unlink($tmp);
                    return ['ok' => false, 'error' => "plugin.json id「{$m['id']}」与目标目录「{$pluginId}」不一致，拒绝安装"];
                }
                break;
            }
        }
        if ($existingManifest && $newVersion !== '' && version_compare($newVersion, (string)($existingManifest['version'] ?? '0'), '<')) {
            $zip->close(); unlink($tmp);
            return ['ok' => false, 'error' => "新版本 {$newVersion} 低于已装 " . ($existingManifest['version'] ?? '?') . "（降级需先卸载再安装）"];
        }
        // 依赖 / 冲突检查：manifest 里声明 requires/conflicts 时强制校验（此前 pkg_check 从未被调用）
        if (!empty($newManifest['requires']) || !empty($newManifest['conflicts']) || !empty($newManifest['platform'])) {
            require_once __DIR__ . '/PackageRegistry.php';
            if (function_exists('pkg_check')) {
                $installedPkgs = [];
                foreach (self::get_plugins() as $pid => $pm) $installedPkgs[$pid] = (string)($pm['version'] ?? '0');
                $chk = pkg_check(['requires' => $newManifest['requires'] ?? [], 'conflicts' => $newManifest['conflicts'] ?? [], 'platform' => $newManifest['platform'] ?? ''], $installedPkgs);
                if (empty($chk['ok'])) {
                    $zip->close(); unlink($tmp);
                    return ['ok' => false, 'error' => '依赖不满足：' . implode('；', (array)($chk['reasons'] ?? []))];
                }
            }
        }

        // 升级前备份现有目录（保留最近 3 版，可回滚）
        $backupDir = DATA_DIR . '/plugin-backups/' . $pluginId;
        if (is_dir($targetDir)) {
            self::backup_plugin($pluginId, $targetDir, $backupDir);
            // Remove existing
            $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($targetDir, RecursiveDirectoryIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($it as $f) { $f->isFile() ? unlink($f->getRealPath()) : rmdir($f->getRealPath()); }
        }
        mkdir($targetDir, 0755, true);

        // The ZIP might contain a root directory; handle both cases
        $rootDir = null;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i);
            $parts = explode('/', $name);
            if (count($parts) > 1 && empty($rootDir)) $rootDir = $parts[0];
        }

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i);
            if ($name === $rootDir . '/' || $name === $rootDir . '/') continue;
            $relPath = $rootDir ? substr($name, strlen($rootDir) + 1) : $name;
            if (empty($relPath)) continue;
            $dest = $targetDir . '/' . $relPath;
            if (substr($name, -1) === '/') { mkdir($dest, 0755, true); }
            else { copy('zip://' . $tmp . '#' . $name, $dest); }
        }
        $zip->close();
        unlink($tmp);

        // Save to registry
        $manifest = json_decode((string)file_get_contents($targetDir . '/plugin.json'), true);
        $registry = json_read(self::registry_file());
        $registry['installed'][$pluginId] = ['id' => $pluginId, 'name' => $manifest['name'] ?? $pluginId, 'version' => $manifest['version'] ?? '1.0.0', 'installed_at' => date('Y-m-d H:i:s')];
        $registry['enabled'][$pluginId] = true;
        json_write(self::registry_file(), $registry);

        return ['ok' => true, 'plugin_id' => $pluginId, 'name' => $manifest['name'] ?? $pluginId];
    }

    public static function uninstall_plugin(string $pluginId): bool {
        $pluginsDir = __DIR__ . '/../plugins/' . $pluginId;
        if (!is_dir($pluginsDir)) return false;

        // 卸载前给插件一次清理机会（uninstall 钩子：删自己的数据/配置）
        $entry = $pluginsDir . '/plugin.php';
        if (is_file($entry)) {
            try {
                require_once $entry;
                self::do_action('plugin_uninstall', $pluginId);
            } catch (\Throwable $e) {}
        }

        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($pluginsDir, RecursiveDirectoryIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $f) { $f->isFile() ? unlink($f->getRealPath()) : rmdir($f->getRealPath()); }
        rmdir($pluginsDir);

        // 清理插件运行时数据目录（data/plugins/{id}/）与配置
        $dataDir = DATA_DIR . '/plugins/' . $pluginId;
        if (is_dir($dataDir)) {
            $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dataDir, RecursiveDirectoryIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($it as $f) { $f->isFile() ? unlink($f->getRealPath()) : rmdir($f->getRealPath()); }
            @rmdir($dataDir);
        }

        $registry = json_read(self::registry_file());
        unset($registry['installed'][$pluginId], $registry['enabled'][$pluginId]);
        json_write(self::registry_file(), $registry);
        return true;
    }

    /** 升级前备份插件目录（保留最近 3 版） */
    private static function backup_plugin(string $pluginId, string $srcDir, string $backupRoot): void {
        if (!is_dir($srcDir)) return;
        $srcReal = realpath($srcDir) ?: $srcDir;   // macOS /var → /private/var 对齐 realPath
        $m = is_file($srcDir . '/plugin.json') ? (json_decode((string)file_get_contents($srcDir . '/plugin.json'), true) ?: []) : [];
        $ver = (string)($m['version'] ?? '0');
        $dest = $backupRoot . '/' . $ver . '-' . date('YmdHis');
        @mkdir($dest, 0755, true);
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($srcReal, RecursiveDirectoryIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $f) {
            $rel = substr($f->getRealPath(), strlen($srcReal) + 1);
            $target = $dest . '/' . $rel;
            if ($f->isDir()) { @mkdir($target, 0755, true); }
            else { @mkdir(dirname($target), 0755, true); @copy($f->getRealPath(), $target); }
        }
        // 只保留最近 3 版
        $versions = glob($backupRoot . '/*', GLOB_ONLYDIR) ?: [];
        if (count($versions) > 3) {
            sort($versions);
            foreach (array_slice($versions, 0, count($versions) - 3) as $old) {
                $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($old, RecursiveDirectoryIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
                foreach ($it as $f) { $f->isFile() ? @unlink($f->getRealPath()) : @rmdir($f->getRealPath()); }
                @rmdir($old);
            }
        }
    }

    /** 回滚到最近一次备份（升级出问题时用） */
    public static function rollback_plugin(string $pluginId): array {
        $backupRoot = DATA_DIR . '/plugin-backups/' . $pluginId;
        $versions = glob($backupRoot . '/*', GLOB_ONLYDIR) ?: [];
        if (!$versions) return ['ok' => false, 'error' => '没有可用备份'];
        usort($versions, fn($a, $b) => strcmp($b, $a));   // 最新备份在前
        $targetDir = __DIR__ . '/../plugins/' . $pluginId;
        $curVer = is_file($targetDir . '/plugin.json') ? (string)(json_decode((string)file_get_contents($targetDir . '/plugin.json'), true)['version'] ?? '') : '';

        // 备份当前（回滚也可能需要再回滚）
        if (is_dir($targetDir)) self::backup_plugin($pluginId, $targetDir, $backupRoot);

        // 重新列出（backup_plugin 可能刚加了一个当前版本的备份）
        $versions = glob($backupRoot . '/*', GLOB_ONLYDIR) ?: [];
        usort($versions, fn($a, $b) => strcmp($b, $a));
        // 选恢复源：跳过与当前版本一致的备份（那是刚备份的当前），取上一个
        $src = $versions[0];
        if ($curVer !== '' && count($versions) > 1 && str_starts_with(basename($versions[0]), $curVer . '-')) {
            $src = $versions[1];
        }

        // 清空当前（不存在则创建）
        if (is_dir($targetDir)) {
            $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($targetDir, RecursiveDirectoryIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($it as $f) { $f->isFile() ? @unlink($f->getRealPath()) : @rmdir($f->getRealPath()); }
        } else {
            @mkdir($targetDir, 0755, true);
        }
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($src, RecursiveDirectoryIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        $srcReal = realpath($src) ?: $src;   // macOS /var → /private/var 对齐 getRealPath 前缀
        foreach ($it as $f) {
            $rel = substr($f->getRealPath(), strlen($srcReal) + 1);
            $dest = $targetDir . '/' . $rel;
            if ($f->isDir()) { @mkdir($dest, 0755, true); }
            else { @mkdir(dirname($dest), 0755, true); @copy($f->getRealPath(), $dest); }
        }
        // 更新注册表版本
        $m = is_file($targetDir . '/plugin.json') ? (json_decode((string)file_get_contents($targetDir . '/plugin.json'), true) ?: []) : [];
        $regFile = self::registry_file();
        $registry = function_exists('json_read') ? json_read($regFile) : (is_file($regFile) ? (json_decode((string)file_get_contents($regFile), true) ?: []) : []);
        if (is_array($registry) && isset($registry['installed'][$pluginId])) {
            $registry['installed'][$pluginId]['version'] = (string)($m['version'] ?? '0');
            $registry['installed'][$pluginId]['rolled_back_at'] = date('Y-m-d H:i:s');
            if (function_exists('json_write')) json_write($regFile, $registry);
            else @file_put_contents($regFile, json_encode($registry, JSON_UNESCAPED_UNICODE));
        }
        return ['ok' => true, 'version' => (string)($m['version'] ?? '0')];
    }

    /** 列出某插件的可用备份版本 */
    public static function plugin_backups(string $pluginId): array {
        $out = [];
        foreach ((glob(DATA_DIR . '/plugin-backups/' . $pluginId . '/*', GLOB_ONLYDIR) ?: []) as $dir) {
            $out[] = ['path' => $dir, 'label' => basename($dir)];
        }
        usort($out, fn($a, $b) => strcmp($b['label'], $a['label']));
        return $out;
    }

    public static function toggle_plugin(string $pluginId, bool $enabled): bool {
        $regFile = self::registry_file();
        $dir = self::plugins_dir() . '/' . $pluginId;
        $exists = isset(self::$plugins[$pluginId])
            || is_file($dir . '/openflow-plugin.json')
            || is_file($dir . '/plugin.json');
        $registry = function_exists('json_read') ? json_read($regFile) : [];
        if (!$exists && !isset($registry['installed'][$pluginId])) return false;

        $mutate = function (array $reg) use ($pluginId, $enabled): array {
            if (!isset($reg['enabled']) || !is_array($reg['enabled'])) $reg['enabled'] = [];
            $reg['enabled'][$pluginId] = $enabled;
            return $reg;
        };
        if (function_exists('json_update')) json_update($regFile, $mutate);
        elseif (function_exists('json_write')) json_write($regFile, $mutate($registry));

        if (isset(self::$plugins[$pluginId])) {
            self::$plugins[$pluginId]['enabled'] = $enabled;
        }
        self::do_action('plugin_toggled', $pluginId, $enabled);
        return true;
    }

    /* ════════════════════════════════════════════════════════════════
     * 插件开放 API（批C）：路由 / 后台菜单 / 前台插槽 / 定时任务
     * 让第三方开发者不改核心代码就能扩展四套能力。
     * ════════════════════════════════════════════════════════════════ */

    // ─── C1. API 路由：/api/plugin/{插件ID}/{路径} ───
    private static array $apiRoutes = [];   // pluginId => [ "METHOD path" => ['cb'=>, 'auth'=>] ]

    /**
     * 注册插件 API 端点。
     *   PluginSystem::register_api_route('my-plugin', 'GET', 'stats', fn($req) => ['n' => 42]);
     *   → GET /api/plugin/my-plugin/stats 返回 {"ok":true,"data":{"n":42}}
     *
     * @param string $pluginId 插件 ID（必须与 plugin.json 一致）
     * @param string $method   GET / POST / PUT / DELETE / ANY
     * @param string $path     端点路径（不含插件 ID），支持 {param} 占位：'report/{id}'
     * @param callable $cb     function (array $req): mixed
     *                         $req = ['params'=>路径参数, 'query'=>GET, 'body'=>POST/JSON, 'member'=>当前会员|null]
     *                         返回数组 → JSON data；返回 ApiResponse 可自定义状态码
     * @param array  $opts     ['auth' => 'admin'|'member'|'none'(默认)]  'admin' 需后台登录，'member' 需前台会员登录
     */
    public static function register_api_route(string $pluginId, string $method, string $path, callable $cb, array $opts = []): void {
        $path = trim($path, '/');
        self::$apiRoutes[$pluginId][strtoupper($method) . ' ' . $path] = [
            'cb' => $cb,
            // 安全默认：未声明 auth 的路由按「需要登录」从严处理（fail-closed），
            // 插件要公开端点必须显式声明 auth => 'none'——防止忘声明变成公开接口
            'auth' => in_array($opts['auth'] ?? '', ['none','admin','member'], true) ? $opts['auth'] : 'admin',
        ];
    }

    /**
     * 校验当前请求是否携带有效 CSRF Token（仅用于后台会话态写请求；Bearer 外部 Agent 不走此校验）。
     * 接受 X-CSRF-Token 头、表单 _csrf_token 或 JSON body _csrf_token。
     */
    public static function csrf_request_valid(?array $body = null): bool {
        $token = (string)($_SERVER['HTTP_X_CSRF_TOKEN'] ?? $_POST['_csrf_token'] ?? $_GET['_csrf_token'] ?? $_GET['csrf_token'] ?? '');
        if ($token === '' && is_array($body) && isset($body['_csrf_token'])) {
            $token = (string)$body['_csrf_token'];
        }
        if ($token === '') {
            $raw = (string)file_get_contents('php://input');
            if ($raw !== '') {
                $json = json_decode($raw, true);
                if (is_array($json) && isset($json['_csrf_token'])) $token = (string)$json['_csrf_token'];
            }
        }
        $expect = (string)($_SESSION['csrf_token'] ?? '');
        return $token !== '' && $expect !== '' && hash_equals($expect, $token);
    }

    /** 分发插件 API 请求（由 api/plugin.php 调用）。返回 false 表示无此路由。 */
    public static function dispatch_api_route(string $pluginId, string $method, string $path): bool {
        $routes = self::$apiRoutes[$pluginId] ?? [];
        $path = trim($path, '/');
        $method = strtoupper($method);
        foreach ($routes as $key => $route) {
            [$rm, $rp] = explode(' ', $key, 2);
            if ($rm !== 'ANY' && $rm !== $method) continue;
            // 路径匹配：支持 {param} 段
            $params = [];
            $rSegs = $rp === '' ? [] : explode('/', $rp);
            $aSegs = $path === '' ? [] : explode('/', $path);
            if (count($rSegs) !== count($aSegs)) continue;
            $match = true;
            foreach ($rSegs as $i => $seg) {
                if (preg_match('/^\{([a-z_]+)\}$/i', $seg, $m)) $params[$m[1]] = urldecode($aSegs[$i]);
                elseif ($seg !== $aSegs[$i]) { $match = false; break; }
            }
            if (!$match) continue;

            // 鉴权
            if ($route['auth'] === 'admin' && !(function_exists('is_logged_in') && is_logged_in())) {
                http_response_code(401); echo json_encode(['ok' => false, 'error' => '需要管理员登录']); return true;
            }
            $member = null;
            if ($route['auth'] === 'member') {
                if (function_exists('member_current')) $member = member_current();
                if (!$member) { http_response_code(401); echo json_encode(['ok' => false, 'error' => '需要会员登录']); return true; }
            } elseif (function_exists('member_current')) {
                try { $member = member_current(); } catch (\Throwable $e) {}
            }

            $raw = (string)file_get_contents('php://input');
            $body = $_POST ?: (json_decode($raw, true) ?: []);
            // 后台会话态写请求必须带 CSRF Token（防止已登录管理员被跨站 POST 伪造操作）
            if ($route['auth'] === 'admin' && !in_array($method, ['GET', 'HEAD', 'OPTIONS'], true)
                && !self::csrf_request_valid(is_array($body) ? $body : null)) {
                http_response_code(403);
                echo json_encode(['ok' => false, 'error' => 'CSRF 验证失败，请刷新页面重试。'], JSON_UNESCAPED_UNICODE);
                return true;
            }
            $req = [
                'params' => $params,
                'query'  => $_GET,
                'body'   => $body,
                'raw'    => $raw,   // 原始请求体：验签类端点（HMAC over raw body）需要
                'member' => $member,
                'method' => $method,
            ];
            try {
                $result = call_user_func($route['cb'], $req);
                if ($result instanceof PluginApiResponse) { $result->send(); return true; }
                echo json_encode(['ok' => true, 'data' => $result], JSON_UNESCAPED_UNICODE);
            } catch (\Throwable $e) {
                self::hook_error("api:{$pluginId}/{$path}", $e);
                http_response_code(500);
                echo json_encode(['ok' => false, 'error' => '插件内部错误（已记录）']);
            }
            return true;
        }
        return false;
    }

    // ─── C2. 后台菜单：主导航注册 ───
    private static array $adminMenus = [];  // id => item

    /**
     * 注册后台主导航项（渲染在侧栏「插件」区）。
     *   PluginSystem::register_admin_menu([
     *     'id'    => 'my-plugin',            // 必填
     *     'label' => '我的插件',              // 必填
     *     'icon'  => 'bolt',                 // 选填，图标名（见 includes/nav-icons.php），默认 puzzle
     *     'href'  => '/plugin-admin/my-plugin',// 选填；不填则自动指向插件设置页
     *     'sort'  => 50,                     // 选填，数字小的排前
     *   ]);
     */
    public static function register_admin_menu(array $item): void {
        if (empty($item['id']) || empty($item['label'])) return;
        $area = strtolower(trim((string)($item['area'] ?? '')));
        if (!in_array($area, ['touch', 'insight', 'personalize', 'sales', 'studio', 'system'], true)) {
            $area = '';
        }
        $item['icon']  = $item['icon'] ?? 'puzzle';
        $item['sort']  = (int)($item['sort'] ?? ($item['order'] ?? 50));
        $item['href']  = $item['href'] ?? ('/plugin-admin/' . $item['id']);
        $item['area']  = $area;
        $item['group']       = (string)($item['group'] ?? '');
        $item['badge']       = (string)($item['badge'] ?? '');
        $item['merged_into'] = (string)($item['merged_into'] ?? '');
        $item['subs']        = is_array($item['subs'] ?? null) ? $item['subs'] : [];
        self::$adminMenus[$item['id']] = $item;
    }

    /** 排序后的后台插件菜单（全部） */
    public static function get_admin_menus(): array {
        $items = array_values(self::$adminMenus);
        usort($items, fn($a, $b) => $a['sort'] <=> $b['sort']);
        return $items;
    }

    /**
     * 按目标 TIPS 区域筛选插件菜单：
     *   - 传 'touch'|'insight'|'personalize'|'sales'|'studio' → 返回挂入该区的扩展模块
     *   - 传 null 或 '' → 返回未指定区域、留在侧栏底部「插件」区的传统插件
     */
    public static function get_admin_menus_for_area(?string $area): array {
        $want = $area === null ? '' : strtolower(trim($area));
        $items = array_values(array_filter(self::$adminMenus, fn(array $m) => ($m['area'] ?? '') === $want));
        usort($items, fn($a, $b) => $a['sort'] <=> $b['sort']);
        return $items;
    }

    // ─── C2b. 插件设置页：/plugin-admin/{id} ───
    private static array $adminPages = [];  // pluginId => callable

    /**
     * 注册插件后台设置页（在 /plugin/{id} 渲染，已带后台外壳与登录保护）。
     *   PluginSystem::register_admin_page('my-plugin', function () {
     *       echo '<div class="card">…设置表单…</div>';
     *   });
     */
    public static function register_admin_page(string $pluginId, callable $cb): void {
        self::$adminPages[$pluginId] = $cb;
    }

    /** 渲染插件设置页（admin/plugin-page.php 调用）。无注册返回 false。 */
    public static function render_admin_page(string $pluginId): bool {
        if (empty(self::$adminPages[$pluginId])) return false;
        try { call_user_func(self::$adminPages[$pluginId]); }
        catch (\Throwable $e) {
            self::hook_error("admin-page:{$pluginId}", $e);
            echo '<div class="card" style="color:var(--danger)">插件页面渲染出错（已记录到 plugin-errors.log）</div>';
        }
        return true;
    }

    // ─── C3. 前台插槽与资产 ───
    private static array $frontSlots = [];   // slot => [priority => cb[]]
    private static array $frontAssets = [];  // ['css'=>[url...], 'js'=>[url...]]

    /**
     * 注册前台插槽内容。可用插槽：
     *   'head'          <head> 内（meta/样式/统计代码）
     *   'body_end'      </body> 前（脚本/浮层）
     *   'footer_before' 页脚上方（横幅/订阅框）
     *   'article_after' 文章正文后（相关推荐/作者卡）
     *   PluginSystem::register_front_slot('footer_before', fn() => print '<div>…</div>');
     */
    public static function register_front_slot(string $slot, callable $cb, int $priority = 10): void {
        self::$frontSlots[$slot][$priority][] = $cb;
    }

    /** 渲染插槽（前台外壳在对应位置调用）。$ctx 为页面上下文（如 ['article'=>…]）。 */
    public static function render_front_slot(string $slot, array $ctx = []): void {
        if (empty(self::$frontSlots[$slot])) return;
        ksort(self::$frontSlots[$slot]);
        foreach (self::$frontSlots[$slot] as $cbs) {
            foreach ($cbs as $cb) {
                try { call_user_func($cb, $ctx); }
                catch (\Throwable $e) { self::hook_error("slot:{$slot}", $e); }
            }
        }
    }

    /**
     * 注册前台资产（全站页面自动加载）。
     *   PluginSystem::register_front_asset('css', '/plugins/my-plugin/assets/style.css');
     *   PluginSystem::register_front_asset('js',  '/plugins/my-plugin/assets/app.js', ['defer' => true]);
     */
    public static function register_front_asset(string $type, string $url, array $opts = []): void {
        if (!in_array($type, ['css', 'js'], true) || $url === '') return;
        self::$frontAssets[$type][] = ['url' => $url, 'opts' => $opts];
    }

    /** 输出某类资产标签（of_head_assets/of_footer 调用） */
    public static function render_front_assets(string $type): void {
        foreach (self::$frontAssets[$type] ?? [] as $a) {
            $url = htmlspecialchars($a['url'], ENT_QUOTES);
            if ($type === 'css') echo '<link rel="stylesheet" href="' . $url . '">' . "\n";
            elseif ($type === 'js') echo '<script src="' . $url . '"' . (!empty($a['opts']['defer']) ? ' defer' : '') . '></script>' . "\n";
        }
    }

    // ─── C4. 插件定时任务 ───
    private static array $schedules = [];   // name => ['interval'=>秒, 'cb'=>, 'plugin'=>]

    /**
     * 注册定时任务（由 api/cron.php 每分钟驱动，按间隔到点执行）。
     *   PluginSystem::register_schedule('my-plugin.daily-report', 'daily', function () { … });
     *
     * @param string $name     任务名（建议带插件前缀，全局唯一）
     * @param string $interval 'every'|'5min'|'15min'|'hourly'|'6hours'|'daily'|'weekly'
     */
    public static function register_schedule(string $name, string $interval, callable $cb): void {
        $secs = ['every' => 0, '5min' => 300, '15min' => 900, 'hourly' => 3600, '6hours' => 21600, 'daily' => 86400, 'weekly' => 604800][$interval] ?? null;
        if ($secs === null || $name === '') return;
        self::$schedules[$name] = ['interval' => $secs, 'cb' => $cb];
    }

    /** 执行到点的插件任务（api/cron.php 末尾调用）。返回执行摘要。 */
    public static function run_schedules(): array {
        if (empty(self::$schedules)) return ['ran' => 0];
        $stateFile = (defined('DATA_DIR') ? DATA_DIR : __DIR__ . '/../data') . '/plugin-schedule.json';
        $state = function_exists('json_read') ? json_read($stateFile) : [];
        $now = time();
        $ran = 0; $errors = 0;
        foreach (self::$schedules as $name => $task) {
            $last = (int)($state[$name] ?? 0);
            if ($task['interval'] > 0 && $now - $last < $task['interval']) continue;
            try {
                call_user_func($task['cb']);
                $ran++;
            } catch (\Throwable $e) {
                $errors++;
                self::hook_error("schedule:{$name}", $e);
            }
            $state[$name] = $now;
        }
        if (function_exists('json_write')) json_write($stateFile, $state);
        return ['ran' => $ran, 'errors' => $errors, 'registered' => count(self::$schedules)];
    }

    /* ── 扩展面：插件可注册 区块 / CLI 命令 / MCP 工具 ── */

    /**
     * 注册一个前台区块类型（会出现在落地页构建器面板里）。
     *   PluginSystem::register_block('my-plugin', ['type'=>'promo','name'=>'促销条','category'=>'convert',
     *     'render'=>fn(array $b) => '<div>…</div>']);
     * requires 权限 block。
     */
    public static function register_block(string $pluginId, array $def): void {
        if (!self::plugin_can($pluginId, 'block')) { self::permission_denied($pluginId, 'block', 'register_block'); return; }
        $type = preg_replace('/[^a-z0-9_-]/', '', strtolower((string)($def['type'] ?? '')));
        if ($type === '' || !isset($def['render']) || !is_callable($def['render'])) return;
        if (isset(self::$blocks[$type])) return;   // 不覆盖已有类型
        $cat = preg_replace('/[^a-z_]/', '', strtolower((string)($def['category'] ?? 'other')));
        self::$blocks[$type] = ['plugin' => $pluginId, 'type' => $type, 'name' => (string)($def['name'] ?? $type), 'category' => $cat ?: 'other', 'render' => $def['render']];
    }

    /** 注册一个 CLI 命令（bin/of <command>），权限 cli */
    public static function register_cli(string $pluginId, string $command, string $desc, callable $cb): void {
        if (!self::plugin_can($pluginId, 'cli')) { self::permission_denied($pluginId, 'cli', 'register_cli'); return; }
        $command = preg_replace('/[^a-z0-9_-]/', '', strtolower($command));
        if ($command === '') return;
        self::$cli[$command] = ['plugin' => $pluginId, 'desc' => $desc, 'cb' => $cb];
    }

    /** 注册一个 MCP 工具（供 AI/外部调用），权限 mcp */
    public static function register_mcp_tool(string $pluginId, string $name, string $desc, array $schema, callable $cb): void {
        if (!self::plugin_can($pluginId, 'mcp')) { self::permission_denied($pluginId, 'mcp', 'register_mcp_tool'); return; }
        $name = preg_replace('/[^a-z0-9_]/', '', strtolower($name));
        if ($name === '') return;
        self::$mcp[$name] = ['plugin' => $pluginId, 'name' => $name, 'desc' => $desc, 'schema' => $schema, 'cb' => $cb];
    }

    public static function blocks(): array { return self::$blocks; }
    public static function cli_commands(): array { return self::$cli; }
    public static function mcp_tools(): array { return self::$mcp; }
}

/**
 * 插件 API 自定义响应（需要非 200 状态码或原始输出时 return 它）。
 *   return new PluginApiResponse(['x' => 1], 201);
 *   return PluginApiResponse::error('参数缺失', 422);
 */
class PluginApiResponse {
    public function __construct(
        public mixed $data = null,
        public int $status = 200,
        public bool $isError = false,
        public bool $isRaw = false,
    ) {}
    /** 原样输出：$data 直接作为响应体（不套 {"ok":true,"data":…}），供需遵守外部契约的端点使用 */
    public static function raw(array $data, int $status = 200): self {
        return new self($data, $status, false, true);
    }
    /** 成功响应：PluginApiResponse::json(['count' => 42]) */
    public static function json(mixed $data, int $status = 200): self {
        return new self($data, $status, false);
    }
    public static function error(string $msg, int $status = 400): self {
        return new self(['error' => $msg], $status, true);
    }
    public function send(): void {
        if (!headers_sent()) http_response_code($this->status);
        if ($this->isRaw && is_string($this->data)) {
            if (!headers_sent()) header('Content-Type: text/plain; charset=utf-8');
            echo $this->data;
            return;
        }
        if ($this->isRaw) { echo json_encode($this->data, JSON_UNESCAPED_UNICODE); return; }
        if ($this->isError) echo json_encode(['ok' => false, 'error' => $this->data['error'] ?? 'error'], JSON_UNESCAPED_UNICODE);
        else echo json_encode(['ok' => true, 'data' => $this->data], JSON_UNESCAPED_UNICODE);
    }
}
