<?php
declare(strict_types=1);
/**
 * EditionOverlay — V4 零侵入定制版（editions/<name>/）打包与叠加层
 *
 * 原则：严禁 fork / 修改 Core 文件。所有客户或垂直行业定制全部落在 editions/<name>/：
 *  - brand：站点品牌覆盖（作为 site_config() 默认基线，显式 settings.json 仍优先）
 *  - theme：私有主题覆盖（theme/theme.json，默认继承 default）
 *  - plugins：私有插件（plugins/<id>/openflow-plugin.json，随包构建）
 *  - menu：菜单裁剪策略（hide / rename，注入 admin_nav_tree()）
 *  - templates / migrations：预置模板与迁移脚本（随 build 打包并生成 lock 清单）
 *
 * Core 升级时只需升级 Kernel，再 `bin/of edition build <name>` 即可平滑跟随。
 */

require_once __DIR__ . '/PackageRegistry.php';

if (!function_exists('edition_root_dir')) {
    function edition_root_dir(): string
    {
        $env = trim((string)getenv('OF_EDITIONS_DIR'));
        if ($env !== '') return rtrim($env, '/');
        return dirname(__DIR__) . '/editions';
    }

    function edition_id_valid(string $id): bool
    {
        return (bool)preg_match('/^[a-z][a-z0-9-]{1,30}$/', $id);
    }

    function edition_dir(string $id): string
    {
        return edition_id_valid($id) ? edition_root_dir() . '/' . $id : '';
    }

    /** 允许 Edition 覆盖的品牌字段白名单（不允许触碰契约版本 / 敏感配置） */
    function edition_brand_fields(): array
    {
        return [
            'site_name', 'site_url', 'company_name', 'company_year', 'company_address',
            'site_slogan', 'site_desc', 'site_keywords', 'site_logo', 'footer_about',
            'footer_contact', 'phone', 'email', 'address', 'beian', 'copyright_text',
            'social_github', 'social_x', 'social_youtube', 'social_wechat',
            'social_bilibili', 'social_zhihu', 'assistant_theme',
        ];
    }

    function edition_json_read(string $file): array
    {
        if (!is_file($file)) return [];
        $raw = @file_get_contents($file);
        if (!is_string($raw) || trim($raw) === '') return [];
        $decoded = json_decode($raw, true);
        return is_array($decoded) ? $decoded : [];
    }

    function edition_kernel_version(): string
    {
        $raw = @file_get_contents(dirname(__DIR__) . '/VERSION');
        $v = is_string($raw) ? trim($raw) : '';
        return $v !== '' ? $v : '0.0.0';
    }

    function edition_contract_compat(): array
    {
        $compat = edition_json_read(dirname(__DIR__) . '/contracts/compatibility.json');
        $core = is_array($compat['core'] ?? null) ? $compat['core'] : [];
        $frontend = is_array($compat['frontend'] ?? null) ? $compat['frontend'] : [];
        return [
            'core_api'        => (string)($core['api_version'] ?? '1.0.0'),
            'core_api_compat' => (string)($core['api_compat'] ?? '>=1.0 <2.0'),
            'frontend_schema' => (string)($frontend['schema_version'] ?? '1.0'),
            'frontend_compat' => (string)($frontend['compat'] ?? '>=1.0 <2.0'),
            'release_train'   => (string)($compat['release_train'] ?? ''),
        ];
    }

    /**
     * 校验单个定制版目录/ID（无副作用）
     *
     * @return array{ok:bool,id:string,errors:list<string>,warnings:list<string>,manifest:array<string,mixed>}
     */
    function edition_validate(string $idOrDir): array
    {
        $dir = is_dir($idOrDir) ? rtrim($idOrDir, '/') : edition_dir($idOrDir);
        $id = is_dir($idOrDir) ? basename(rtrim($idOrDir, '/')) : $idOrDir;
        $errors = [];
        $warnings = [];
        $manifest = [];
        if ($dir === '' || !is_dir($dir)) {
            return ['ok' => false, 'id' => $id, 'errors' => ['定制版目录不存在：' . $idOrDir], 'warnings' => [], 'manifest' => []];
        }
        $manifestFile = $dir . '/edition.json';
        if (!is_file($manifestFile)) {
            return ['ok' => false, 'id' => $id, 'errors' => ['缺少 edition.json'], 'warnings' => [], 'manifest' => []];
        }
        $raw = (string)@file_get_contents($manifestFile);
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return ['ok' => false, 'id' => $id, 'errors' => ['edition.json 不是合法 JSON 对象'], 'warnings' => [], 'manifest' => []];
        }
        $manifest = $decoded;
        if ((string)($manifest['schema_version'] ?? '') !== '1.0') $errors[] = 'schema_version 必须为 "1.0"';
        $mid = (string)($manifest['id'] ?? '');
        if (!edition_id_valid($mid)) {
            $errors[] = 'id 不合法（需匹配 ^[a-z][a-z0-9-]{1,30}$）';
        } elseif (basename($dir) !== $mid) {
            $errors[] = "edition.json id「{$mid}」与目录名「" . basename($dir) . "」不一致";
        }
        if (trim((string)($manifest['name'] ?? '')) === '') $errors[] = '缺少非空字段 name';
        $version = (string)($manifest['version'] ?? '');
        if (!preg_match('/^\d+\.\d+\.\d+$/', $version)) $errors[] = 'version 必须为 x.y.z';
        $coreApi = (string)($manifest['core_api'] ?? '');
        if ($coreApi === '') {
            $errors[] = '缺少 core_api 版本区间';
        } else {
            $compat = edition_contract_compat();
            if (!semver_satisfies($compat['core_api'], $coreApi)) {
                $errors[] = "core_api「{$coreApi}」与当前 Kernel API {$compat['core_api']} 不兼容";
            }
        }

        // brand 白名单
        if (isset($manifest['brand'])) {
            if (!is_array($manifest['brand'])) {
                $errors[] = 'brand 必须为对象';
            } else {
                $allowed = array_flip(edition_brand_fields());
                foreach ($manifest['brand'] as $k => $v) {
                    $k = (string)$k;
                    if (!isset($allowed[$k])) {
                        $warnings[] = "brand.{$k} 不在品牌白名单内，构建时会被忽略";
                        continue;
                    }
                    if (!is_scalar($v) && $v !== null) $errors[] = "brand.{$k} 必须为标量值";
                }
            }
        }

        // theme
        $theme = $manifest['theme'] ?? null;
        if ($theme !== null) {
            if (!is_array($theme)) {
                $errors[] = 'theme 必须为对象';
            } else {
                $themeFile = (string)($theme['file'] ?? '');
                if ($themeFile !== '') {
                    $tf = $dir . '/' . ltrim($themeFile, '/');
                    if (!is_file($tf)) {
                        $errors[] = "theme.file 不存在：{$themeFile}";
                    } elseif (!is_array(json_decode((string)@file_get_contents($tf), true))) {
                        $errors[] = "theme.file 不是合法 JSON：{$themeFile}";
                    }
                }
                if (isset($theme['overrides']) && !is_array($theme['overrides'])) $errors[] = 'theme.overrides 必须为对象';
            }
        }

        // 私有插件
        $declaredPlugins = $manifest['plugins'] ?? [];
        if (!is_array($declaredPlugins)) {
            $errors[] = 'plugins 必须为数组';
            $declaredPlugins = [];
        }
        $pluginDirRoot = $dir . '/plugins';
        $foundPlugins = [];
        if (is_dir($pluginDirRoot)) {
            foreach (glob($pluginDirRoot . '/*', GLOB_ONLYDIR) ?: [] as $pd) {
                $pid = basename($pd);
                $mf = $pd . '/openflow-plugin.json';
                if (!is_file($mf)) {
                    $warnings[] = "plugins/{$pid} 缺少 openflow-plugin.json，构建时跳过";
                    continue;
                }
                $pm = edition_json_read($mf);
                if ((int)($pm['schema_version'] ?? 0) !== 3) $errors[] = "私有插件 {$pid} 必须为 v3 清单（schema_version=3）";
                if ((string)($pm['id'] ?? '') !== $pid) $errors[] = "私有插件 {$pid} 的清单 id 与目录名不一致";
                if (trim((string)($pm['name'] ?? '')) === '') $errors[] = "私有插件 {$pid} 缺少 name";
                if (trim((string)($pm['version'] ?? '')) === '') $errors[] = "私有插件 {$pid} 缺少 version";
                $foundPlugins[] = $pid;
            }
        }
        foreach ($declaredPlugins as $p) {
            if (!is_string($p) || trim($p) === '') {
                $errors[] = 'plugins 中存在非法条目';
                continue;
            }
            if (!in_array($p, $foundPlugins, true)) $errors[] = "plugins 声明的 {$p} 在 plugins/ 目录下不存在（缺少 openflow-plugin.json）";
        }

        // menu 裁剪策略
        if (isset($manifest['menu'])) {
            if (!is_array($manifest['menu'])) {
                $errors[] = 'menu 必须为对象';
            } else {
                if (isset($manifest['menu']['hide']) && !is_array($manifest['menu']['hide'])) $errors[] = 'menu.hide 必须为数组';
                if (isset($manifest['menu']['rename']) && !is_array($manifest['menu']['rename'])) $errors[] = 'menu.rename 必须为对象';
            }
        }

        // migrations
        $migrations = $manifest['migrations'] ?? [];
        if (!is_array($migrations)) {
            $errors[] = 'migrations 必须为数组';
        } else {
            foreach ($migrations as $m) {
                if (!is_string($m) || trim($m) === '') {
                    $errors[] = 'migrations 存在非法条目';
                    continue;
                }
                $mf = $dir . '/' . ltrim($m, '/');
                if (!is_file($mf)) $errors[] = "迁移脚本不存在：{$m}";
                elseif (!preg_match('/\.(php|sql|json)$/i', $m)) $warnings[] = "迁移脚本 {$m} 非 .php/.sql/.json";
            }
        }

        // templates
        $templates = $manifest['templates'] ?? [];
        if (!is_array($templates)) {
            $errors[] = 'templates 必须为数组';
        } else {
            foreach ($templates as $t) {
                if (!is_string($t) || trim($t) === '') {
                    $errors[] = 'templates 存在非法条目';
                    continue;
                }
                $tf = $dir . '/' . ltrim($t, '/');
                if (!file_exists($tf)) $errors[] = "预置模板不存在：{$t}";
            }
        }

        return [
            'ok'       => $errors === [],
            'id'       => $mid !== '' ? $mid : $id,
            'errors'   => $errors,
            'warnings' => $warnings,
            'manifest' => $manifest,
        ];
    }

    /** @return array<string,mixed> */
    function edition_get(string $id): array
    {
        $validation = edition_validate($id);
        $dir = edition_dir($id);
        $m = $validation['manifest'];
        $brand = [];
        if (is_array($m['brand'] ?? null)) {
            $allowed = array_flip(edition_brand_fields());
            foreach ($m['brand'] as $k => $v) {
                if (isset($allowed[(string)$k]) && (is_scalar($v) || $v === null)) $brand[(string)$k] = (string)$v;
            }
        }
        $theme = is_array($m['theme'] ?? null) ? $m['theme'] : [];
        $themeFile = (string)($theme['file'] ?? '');
        $themeData = $themeFile !== '' ? edition_json_read($dir . '/' . ltrim($themeFile, '/')) : [];
        if ($themeData === [] && is_array($theme['overrides'] ?? null)) $themeData = ['extends' => (string)($theme['extends'] ?? 'default'), 'overrides' => $theme['overrides']];
        $plugins = [];
        if ($dir !== '' && is_dir($dir . '/plugins')) {
            foreach (glob($dir . '/plugins/*', GLOB_ONLYDIR) ?: [] as $pd) {
                if (is_file($pd . '/openflow-plugin.json')) $plugins[] = basename($pd);
            }
        }
        $templates = [];
        if ($dir !== '' && is_dir($dir . '/templates')) {
            foreach (glob($dir . '/templates/*') ?: [] as $tf) {
                if (is_file($tf) && basename($tf) !== 'README.md') $templates[] = basename($tf);
            }
        }
        return [
            'id'         => $id,
            'dir'        => $dir,
            'valid'      => (bool)$validation['ok'],
            'errors'     => $validation['errors'],
            'warnings'   => $validation['warnings'],
            'manifest'   => $m,
            'name'       => (string)($m['name'] ?? $id),
            'version'    => (string)($m['version'] ?? ''),
            'core_api'   => (string)($m['core_api'] ?? ''),
            'description'=> (string)($m['description'] ?? ''),
            'brand'      => $brand,
            'theme'      => ['config' => $theme, 'data' => $themeData],
            'plugins'    => $plugins,
            'templates'  => $templates,
            'migrations' => is_array($m['migrations'] ?? null) ? array_values(array_map('strval', $m['migrations'])) : [],
            'menu'       => is_array($m['menu'] ?? null) ? $m['menu'] : ['hide' => [], 'rename' => []],
        ];
    }

    /** @return list<array<string,mixed>> */
    function edition_list(): array
    {
        $root = edition_root_dir();
        $active = edition_active_id();
        $rows = [];
        if (!is_dir($root)) return $rows;
        $dirs = glob($root . '/*', GLOB_ONLYDIR) ?: [];
        sort($dirs);
        foreach ($dirs as $dir) {
            $id = basename($dir);
            if (!is_file($dir . '/edition.json')) continue;
            $e = edition_get($id);
            $rows[] = [
                'id'           => $id,
                'name'         => $e['name'],
                'version'      => $e['version'],
                'description'  => $e['description'],
                'core_api'     => $e['core_api'],
                'valid'        => $e['valid'],
                'errors'       => $e['errors'],
                'warnings'     => $e['warnings'],
                'active'       => $active !== '' && $active === $id,
                'brand_fields' => count($e['brand']),
                'brand'        => $e['brand'],
                'plugins'      => $e['plugins'],
                'templates'    => $e['templates'],
                'migrations'   => $e['migrations'],
                'menu'         => $e['menu'],
                'theme'        => $e['theme'],
                'dir'          => $e['dir'],
            ];
        }
        return $rows;
    }

    /**
     * 创建零侵入定制版骨架
     *
     * @return array<string,mixed>
     */
    function edition_scaffold(string $id, array $opts = []): array
    {
        $id = strtolower(trim($id));
        if (!edition_id_valid($id)) {
            return ['ok' => false, 'error' => '非法定制版 ID（小写字母开头，仅含小写字母/数字/-，长度 2–31）'];
        }
        $root = edition_root_dir();
        $dir = $root . '/' . $id;
        if (is_dir($dir)) return ['ok' => false, 'error' => '定制版已存在：' . $id];
        foreach ([$dir, $dir . '/theme', $dir . '/plugins', $dir . '/migrations', $dir . '/templates'] as $d) {
            if (!is_dir($d) && !@mkdir($d, 0755, true)) {
                return ['ok' => false, 'error' => '无法创建目录：' . $d];
            }
        }
        $name = trim((string)($opts['name'] ?? '')) ?: (ucfirst($id) . ' 定制版');
        $brand = [];
        $brandMap = [
            'site_name' => 'site_name',
            'company_name' => 'company_name',
            'site_slogan' => 'site_slogan',
            'site_url' => 'site_url',
            'email' => 'email',
            'phone' => 'phone',
            'beian' => 'beian',
            'site_desc' => 'site_desc',
        ];
        foreach ($brandMap as $optKey => $brandKey) {
            $val = trim((string)($opts[$optKey] ?? ''));
            if ($val !== '') $brand[$brandKey] = $val;
        }
        if ($brand === []) {
            $brand = [
                'site_name'   => $name,
                'company_name' => $name,
                'site_slogan' => trim((string)($opts['slogan'] ?? '')),
            ];
        }
        $version = trim((string)($opts['version'] ?? '1.0.0'));
        if (!preg_match('/^\d+\.\d+\.\d+$/', $version)) $version = '1.0.0';
        $manifest = [
            'schema_version' => '1.0',
            'id'             => $id,
            'name'           => $name,
            'version'        => $version,
            'core_api'       => '>=1.0 <2.0',
            'description'    => trim((string)($opts['description'] ?? "{$name} · 零侵入 Edition Overlay（品牌 / 主题 / 私有插件 / 菜单裁剪 / 预置模板）")),
            'brand'          => $brand,
            'theme'          => [
                'extends' => 'default',
                'name'    => $name . ' Theme',
                'file'    => 'theme/theme.json',
            ],
            'plugins'        => [],
            'menu'           => ['hide' => [], 'rename' => []],
            'templates'      => [],
            'migrations'     => ['migrations/001-init.php'],
        ];
        $theme = [
            'extends' => 'default',
            'tokens'  => ['light' => [], 'dark' => [], 'layout' => []],
        ];
        $migration = "<?php\ndeclare(strict_types=1);\n/**\n * Edition {$id} · 001-init\n * 仅通过 Overlay 数据迁移准备定制版初始数据；严禁修改 Core 文件。\n */\nreturn ['ok' => true, 'edition' => '{$id}', 'steps' => []];\n";
        $files = [
            'edition.json' => json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n",
            'theme/theme.json' => json_encode($theme, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n",
            'migrations/001-init.php' => $migration,
            'plugins/README.md' => "# 私有插件目录\n\n将 v3 插件（含 `openflow-plugin.json`）放在 `plugins/<plugin-id>/` 下，并在 `edition.json` 的 `plugins` 数组声明；`bin/of edition build {$id}` 会一并打包并登记到 lock 清单。\n",
            'templates/README.md' => "# 预置模板目录\n\n放置站点 / 落地页 / 项目模板，并在 `edition.json` 的 `templates` 数组声明。\n",
        ];
        $files['README.md'] = "# {$name}\n\n零侵入定制版（Edition Overlay），不修改 OpenFlow Core 文件。\n\n```bash\nphp bin/of edition validate {$id}\nphp bin/of edition build {$id}\nphp bin/of edition activate {$id}\n```\n\n- 品牌覆盖：`edition.json → brand`（白名单字段，`data/settings.json` 显式设置优先）\n- 私有主题：`theme/theme.json`（继承 `default`）\n- 私有插件：`plugins/<id>/openflow-plugin.json`\n- 菜单裁剪：`edition.json → menu.hide / menu.rename`\n- 迁移脚本：`migrations/`\n";
        $written = [];
        foreach ($files as $rel => $content) {
            $target = $dir . '/' . $rel;
            if (!is_dir(dirname($target))) @mkdir(dirname($target), 0755, true);
            if (@file_put_contents($target, $content) === false) {
                return ['ok' => false, 'error' => '写入失败：' . $rel];
            }
            $written[] = $rel;
        }
        return ['ok' => true, 'id' => $id, 'dir' => $dir, 'files' => $written, 'manifest' => $manifest];
    }

    function edition_rmtree(string $dir): void
    {
        if ($dir === '' || !is_dir($dir)) return;
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $f) {
            if (!$f instanceof SplFileInfo) continue;
            if ($f->isDir() && !$f->isLink()) @rmdir($f->getPathname());
            else @unlink($f->getPathname());
        }
        @rmdir($dir);
    }

    /**
     * 构建定制版分发包（含 lock 清单与兼容性元数据，可直接同步升级 Kernel）
     *
     * @return array<string,mixed>
     */
    function edition_build(string $id, array $opts = []): array
    {
        $edition = edition_get($id);
        if (!$edition['valid']) {
            return ['ok' => false, 'error' => '定制版校验失败：' . implode('；', $edition['errors']), 'errors' => $edition['errors']];
        }
        $srcDir = rtrim((string)$edition['dir'], '/');
        $version = (string)$edition['version'];
        $outOpt = trim((string)($opts['out'] ?? ''));
        if ($outOpt !== '') {
            $out = str_starts_with($outOpt, '/') ? rtrim($outOpt, '/') : rtrim(dirname(__DIR__) . '/' . ltrim($outOpt, '/'), '/');
        } else {
            $distRoot = trim((string)getenv('OF_EDITION_DIST_DIR'));
            if ($distRoot === '') $distRoot = dirname(__DIR__) . '/dist/editions';
            $out = rtrim($distRoot, '/') . '/' . $id . '-' . $version;
        }
        if ($out === '' || $out === '/' || !str_contains($out, '/')) {
            return ['ok' => false, 'error' => '非法输出目录'];
        }
        if ($out === $srcDir || str_starts_with($out . '/', $srcDir . '/')) {
            return ['ok' => false, 'error' => '输出目录不能位于定制版源目录内'];
        }
        if (is_dir($out)) {
            if (!is_file($out . '/.edition-build.json')) {
                $entries = array_diff(scandir($out) ?: [], ['.', '..']);
                if ($entries !== []) return ['ok' => false, 'error' => '目标目录已存在且不是构建产物：' . $out];
            }
            edition_rmtree($out);
        }
        if (!is_dir($out) && !@mkdir($out, 0755, true)) {
            return ['ok' => false, 'error' => '无法创建输出目录：' . $out];
        }

        $manifestFiles = [];
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($srcDir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST
        );
        foreach ($it as $f) {
            if (!$f instanceof SplFileInfo) continue;
            $rel = ltrim(substr($f->getPathname(), strlen($srcDir)), '/');
            if ($rel === '' || str_contains($rel, '../') || basename($rel) === '.DS_Store') continue;
            $target = $out . '/' . $rel;
            if ($f->isDir()) {
                if (!is_dir($target)) @mkdir($target, 0755, true);
                continue;
            }
            if (!is_dir(dirname($target))) @mkdir(dirname($target), 0755, true);
            if (!@copy($f->getPathname(), $target)) {
                return ['ok' => false, 'error' => '复制失败：' . $rel];
            }
            $manifestFiles[] = [
                'path'   => $rel,
                'size'   => (int)$f->getSize(),
                'sha256' => (string)hash_file('sha256', $target),
            ];
        }
        usort($manifestFiles, static fn(array $a, array $b): int => strcmp($a['path'], $b['path']));
        $compat = edition_contract_compat();
        $lock = [
            'schema_version' => '1.0',
            'built_at'       => date('c'),
            'edition'        => [
                'id'          => $id,
                'name'        => (string)$edition['name'],
                'version'     => $version,
                'core_api'    => (string)$edition['core_api'],
                'description' => (string)$edition['description'],
            ],
            'kernel' => [
                'version'         => edition_kernel_version(),
                'core_api'        => $compat['core_api'],
                'core_api_compat' => $compat['core_api_compat'],
                'frontend_schema' => $compat['frontend_schema'],
                'frontend_compat' => $compat['frontend_compat'],
                'release_train'   => $compat['release_train'],
            ],
            'overlay' => [
                'brand'       => $edition['brand'],
                'theme'       => $edition['theme']['config'],
                'plugins'     => $edition['plugins'],
                'menu'        => $edition['menu'],
                'templates'   => $edition['templates'],
                'migrations'  => $edition['migrations'],
            ],
            'compatible'       => semver_satisfies($compat['core_api'], (string)$edition['core_api']),
            'zero_intrusion'   => true,
            'upgrade_policy'   => 'overlay-only：升级 Kernel 后重新 build，不修改 Core 文件',
            'files'            => $manifestFiles,
        ];
        $lockFile = $out . '/.edition-build.json';
        $encoded = json_encode($lock, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($encoded === false || @file_put_contents($lockFile, $encoded . "\n") === false) {
            return ['ok' => false, 'error' => '无法写入构建清单'];
        }
        return [
            'ok'       => true,
            'id'       => $id,
            'version'  => $version,
            'out'      => $out,
            'files'    => count($manifestFiles),
            'manifest' => $lockFile,
            'lock'     => $lock,
        ];
    }

    function edition_active_id(): string
    {
        $env = trim((string)getenv('OF_EDITION'));
        if ($env !== '') return edition_id_valid($env) ? $env : '';
        if (!function_exists('json_read') || !defined('DATA_DIR')) return '';
        $settings = json_read(DATA_DIR . '/settings.json');
        $id = trim((string)($settings['active_edition'] ?? ''));
        return edition_id_valid($id) ? $id : '';
    }

    /** @return array<string,mixed> */
    function edition_activate(string $id): array
    {
        $id = trim($id);
        $validation = edition_validate($id);
        if (!$validation['ok']) {
            return ['ok' => false, 'error' => '定制版校验失败：' . implode('；', $validation['errors']), 'errors' => $validation['errors']];
        }
        if (!function_exists('json_update') || !function_exists('json_write') || !defined('DATA_DIR')) {
            return ['ok' => false, 'error' => '设置存储不可用'];
        }
        $file = DATA_DIR . '/settings.json';
        $ok = json_update($file, static function (array $settings) use ($id): array {
            $settings['active_edition'] = $id;
            return $settings;
        });
        if (isset($ok['ok']) && !$ok['ok']) return ['ok' => false, 'error' => (string)($ok['error'] ?? '写入设置失败')];
        return ['ok' => true, 'id' => $id, 'active' => $id, 'message' => "已激活定制版 {$validation['id']}"];
    }

    /** @return array<string,mixed> */
    function edition_deactivate(): array
    {
        if (!function_exists('json_update') || !defined('DATA_DIR')) {
            return ['ok' => false, 'error' => '设置存储不可用'];
        }
        $file = DATA_DIR . '/settings.json';
        $ok = json_update($file, static function (array $settings): array {
            $settings['active_edition'] = '';
            return $settings;
        });
        if (isset($ok['ok']) && !$ok['ok']) return ['ok' => false, 'error' => (string)($ok['error'] ?? '写入设置失败')];
        return ['ok' => true, 'active' => '', 'message' => '已停用定制版，恢复 Core 默认品牌'];
    }

    /** 当前激活 Edition 的品牌覆盖（白名单字段 + 标量值） */
    function edition_brand_overlay(): array
    {
        $id = edition_active_id();
        if ($id === '') return [];
        $dir = edition_dir($id);
        $manifest = edition_json_read($dir . '/edition.json');
        $brand = is_array($manifest['brand'] ?? null) ? $manifest['brand'] : [];
        $allowed = array_flip(edition_brand_fields());
        $out = [];
        foreach ($brand as $k => $v) {
            if (isset($allowed[(string)$k]) && is_scalar($v)) $out[(string)$k] = (string)$v;
        }
        return $out;
    }

    /**
     * 菜单裁剪策略：按激活 Edition 的 hide / rename 过滤导航树
     *
     * @param array<int,array<string,mixed>> $tree
     * @return array<int,array<string,mixed>>
     */
    function edition_overlay_nav(array $tree): array
    {
        $id = edition_active_id();
        if ($id === '') return $tree;
        $dir = edition_dir($id);
        $manifest = edition_json_read($dir . '/edition.json');
        $menu = is_array($manifest['menu'] ?? null) ? $manifest['menu'] : [];
        $hide = array_fill_keys(array_map('strval', (array)($menu['hide'] ?? [])), true);
        $rename = is_array($menu['rename'] ?? null) ? $menu['rename'] : [];
        if ($hide === [] && $rename === []) return $tree;

        foreach ($tree as &$area) {
            if (!is_array($area['groups'] ?? null)) continue;
            foreach ($area['groups'] as &$group) {
                if (!is_array($group['items'] ?? null)) continue;
                $items = [];
                foreach ($group['items'] as $item) {
                    if (!is_array($item)) continue;
                    $iid = (string)($item['id'] ?? '');
                    if ($iid !== '' && isset($hide[$iid])) continue;
                    if ($iid !== '' && isset($rename[$iid]) && empty($item['subs'])) {
                        $item['label'] = (string)$rename[$iid];
                    }
                    if (!empty($item['subs']) && is_array($item['subs'])) {
                        $subs = [];
                        foreach ($item['subs'] as $sub) {
                            if (!is_array($sub)) continue;
                            $sid = (string)($sub['id'] ?? '');
                            if ($sid !== '' && isset($hide[$sid])) continue;
                            if ($sid !== '' && isset($rename[$sid])) $sub['label'] = (string)$rename[$sid];
                            $subs[] = $sub;
                        }
                        $item['subs'] = $subs;
                        if ($subs === []) continue;
                    }
                    $items[] = $item;
                }
                $group['items'] = $items;
            }
            unset($group);
            $area['groups'] = array_values(array_filter($area['groups'], static fn($g): bool => is_array($g) && !empty($g['items'])));
        }
        unset($area);
        return $tree;
    }
}
