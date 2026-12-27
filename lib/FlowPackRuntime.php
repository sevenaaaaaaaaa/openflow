<?php
declare(strict_types=1);
/**
 * FlowPackRuntime — V4 7 大 Flow 产品包运行时（Contract-First · 双态同契约 · Release Train）
 *
 * 职责：
 *  1. 读取/校验 contracts/ 契约、事件注册表与 compatibility.json 兼容矩阵；
 *  2. 将 Flow 契约映射为 Embedded Lite（Native Driver）与 Standalone Pro（Remote Service Driver）双驱动，
 *     远程可用时经 FamilyBridge 调用，失败自动无损降级回原生实现；
 *  3. 管理 Flow 包安装 / 升级 / 体检状态（data/flow-packs/installed.json）；
 *  4. 前端版本同步校验（schema_version / frontend_compat ↔ HeadlessDelivery / 官方前端套件）；
 *  5. 与 CapabilityProvider 对接：为有标准能力槽的 Flow 注册 priority=10 原生提供者。
 */

require_once __DIR__ . '/PackageRegistry.php';
require_once __DIR__ . '/CapabilityProvider.php';

if (!function_exists('flow_pack_root')) {
    function flow_pack_root(): string
    {
        return dirname(__DIR__);
    }

    function flow_pack_contracts_dir(): string
    {
        $env = trim((string)getenv('OF_CONTRACTS_DIR'));
        if ($env !== '' && is_dir($env)) return rtrim($env, '/');
        return flow_pack_root() . '/contracts';
    }

    /** @return array<string,mixed> */
    function flow_pack_json_read(string $file): array
    {
        if (!is_file($file)) return [];
        $raw = @file_get_contents($file);
        if (!is_string($raw) || trim($raw) === '') return [];
        $decoded = json_decode($raw, true);
        return is_array($decoded) ? $decoded : [];
    }

    /** @return array<string,mixed> */
    function flow_pack_compatibility(): array
    {
        return flow_pack_json_read(flow_pack_contracts_dir() . '/compatibility.json');
    }

    function flow_pack_core_api_version(): string
    {
        $compat = flow_pack_compatibility();
        $ver = trim((string)($compat['core']['api_version'] ?? ''));
        return $ver !== '' ? $ver : '1.0.0';
    }

    function flow_pack_core_version(): string
    {
        $raw = @file_get_contents(flow_pack_root() . '/VERSION');
        $ver = is_string($raw) ? trim($raw) : '';
        return $ver !== '' ? $ver : '0.0.0';
    }

    /** @return array<string,mixed> */
    function flow_pack_events_registry(): array
    {
        return flow_pack_json_read(flow_pack_contracts_dir() . '/events.json');
    }

    /** @return array<string,array<string,mixed>> */
    function flow_pack_events_known(): array
    {
        $reg = flow_pack_events_registry();
        $events = $reg['events'] ?? [];
        return is_array($events) ? $events : [];
    }

    /** @return array<string,array<string,mixed>> */
    function flow_pack_contracts_all(bool $includeCustom = true): array
    {
        $dir = flow_pack_contracts_dir();
        $out = [];
        foreach (glob($dir . '/flows/*.json') ?: [] as $file) {
            $data = flow_pack_json_read($file);
            $id = trim((string)($data['id'] ?? ''));
            if ($id !== '') $out[$id] = $data;
        }
        if ($includeCustom) {
            $customDir = flow_pack_data_dir() . '/contracts';
            foreach (glob($customDir . '/*.json') ?: [] as $file) {
                $data = flow_pack_json_read($file);
                $id = trim((string)($data['id'] ?? ''));
                if ($id !== '') $out[$id] = $data;
            }
        }
        ksort($out);
        return $out;
    }

    /** @return array<string,mixed>|null */
    function flow_pack_contract(string $id): ?array
    {
        $id = trim($id);
        if ($id === '') return null;
        $all = flow_pack_contracts_all();
        return $all[$id] ?? null;
    }

    /** Release Train 清单（兼容矩阵 + 契约名称） */
    function flow_pack_release_train(): array
    {
        $compat = flow_pack_compatibility();
        $contracts = flow_pack_contracts_all(false);
        $packs = [];
        $matrixPacks = is_array($compat['packs'] ?? null) ? $compat['packs'] : [];
        foreach ($matrixPacks as $id => $row) {
            if (!is_array($row)) continue;
            $c = $contracts[(string)$id] ?? [];
            $packs[(string)$id] = [
                'id'             => (string)$id,
                'name'           => (string)($c['name'] ?? $id),
                'latin'          => (string)($c['latin'] ?? $id),
                'version'        => (string)($row['version'] ?? ($c['version'] ?? '')),
                'core_api'       => (string)($row['core_api'] ?? ($c['core_api'] ?? '')),
                'plugin_id'      => (string)($row['plugin_id'] ?? ($c['plugin_id'] ?? '')),
                'capability_slot'=> $row['capability_slot'] ?? ($c['capability_slot'] ?? null),
                'area'           => (string)($row['area'] ?? ($c['area'] ?? '')),
                'contract'       => (string)($row['contract'] ?? ('flows/' . $id . '.json')),
                'entry'          => (string)($c['entry'] ?? ''),
            ];
        }
        return [
            'release_train' => (string)($compat['release_train'] ?? ''),
            'core'          => is_array($compat['core'] ?? null) ? $compat['core'] : [],
            'packs'         => $packs,
        ];
    }

    function flow_pack_abs_path(string $rel): string
    {
        if ($rel === '') return '';
        if (str_starts_with($rel, '/')) return $rel;
        return flow_pack_root() . '/' . ltrim($rel, '/');
    }

    function flow_pack_symbol_exists(string $relFile, string $symbol): bool
    {
        $symbol = trim($symbol);
        if ($symbol === '' || !preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $symbol)) return false;
        $path = flow_pack_abs_path($relFile);
        if ($path === '' || !is_file($path)) return false;
        $src = (string)@file_get_contents($path);
        if ($src === '') return false;
        return (bool)preg_match('/\bfunction\s+' . preg_quote($symbol, '/') . '\s*\(/', $src);
    }

    function flow_pack_is_semver(string $v): bool
    {
        return (bool)preg_match('/^\d+\.\d+\.\d+$/', $v);
    }

    /** 探针检查：驱动文件 + 每个 {file, symbol} 是否存在 */
    function flow_pack_probe_native(array $contract): array
    {
        $native = is_array($contract['drivers']['native'] ?? null) ? $contract['drivers']['native'] : [];
        $driverFile = (string)($native['file'] ?? '');
        $probes = [];
        $allOk = $driverFile !== '' && is_file(flow_pack_abs_path($driverFile));
        foreach ((array)($native['probes'] ?? []) as $probe) {
            if (!is_array($probe)) continue;
            $file = (string)($probe['file'] ?? '');
            $symbol = (string)($probe['symbol'] ?? '');
            $fileOk = $file !== '' && is_file(flow_pack_abs_path($file));
            $symbolOk = $fileOk && flow_pack_symbol_exists($file, $symbol);
            if (!$symbolOk) $allOk = false;
            $probes[] = [
                'file'         => $file,
                'symbol'       => $symbol,
                'file_exists'  => $fileOk,
                'symbol_exists'=> $symbolOk,
                'ok'           => $symbolOk,
            ];
        }
        if ($probes === []) $allOk = false;
        return [
            'ok'           => $allOk,
            'driver_file'  => $driverFile,
            'file_exists'  => $driverFile !== '' && is_file(flow_pack_abs_path($driverFile)),
            'probes'       => $probes,
            'passed'       => count(array_filter($probes, static fn(array $p): bool => (bool)$p['ok'])),
            'total'        => count($probes),
        ];
    }

    /**
     * 单份契约结构校验
     *
     * @return array{ok:bool,errors:list<string>,warnings:list<string>}
     */
    function flow_pack_validate_contract(array $c, string $expectedId = ''): array
    {
        $errors = [];
        $warnings = [];

        $schema = (string)($c['schema_version'] ?? '');
        if ($schema !== '1.0') $errors[] = 'schema_version 必须为 "1.0"';

        $id = (string)($c['id'] ?? '');
        if ($id === '' || !preg_match('/^[a-z][a-z0-9_-]{1,30}$/', $id)) {
            $errors[] = 'id 不合法（需匹配 ^[a-z][a-z0-9_-]{1,30}$）';
        }
        if ($expectedId !== '' && $id !== $expectedId) {
            $errors[] = "契约 id「{$id}」与期望「{$expectedId}」不一致";
        }
        foreach (['name', 'latin', 'entry', 'description'] as $key) {
            if (trim((string)($c[$key] ?? '')) === '') $errors[] = "缺少非空字段 {$key}";
        }
        if (!str_starts_with((string)($c['entry'] ?? ''), '/')) {
            $errors[] = 'entry 必须以 / 开头';
        }
        $version = (string)($c['version'] ?? '');
        if (!flow_pack_is_semver($version)) $errors[] = 'version 必须为 x.y.z 语义化版本';
        $coreApi = (string)($c['core_api'] ?? '');
        if ($coreApi === '') {
            $errors[] = '缺少 core_api 版本区间';
        } elseif (!semver_satisfies(flow_pack_core_api_version(), $coreApi)) {
            $errors[] = 'core_api「' . $coreApi . '」与当前 Kernel API ' . flow_pack_core_api_version() . ' 不兼容';
        }

        $areas = ['touch', 'insight', 'personalize', 'sales', 'studio', 'system'];
        $area = (string)($c['area'] ?? '');
        if (!in_array($area, $areas, true)) $errors[] = "area 不合法：{$area}";

        $slotRaw = $c['capability_slot'] ?? null;
        $slot = is_string($slotRaw) ? trim($slotRaw) : '';
        if ($slot !== '') {
            if (!array_key_exists($slot, CapabilityProvider::SLOTS)) {
                $errors[] = "capability_slot「{$slot}」未在 CapabilityProvider::SLOTS 登记";
            }
        } else {
            $warnings[] = '该 Flow 未占用标准能力槽（保留为独立工作台）';
        }

        // UI Shell
        $ui = is_array($c['ui'] ?? null) ? $c['ui'] : [];
        $shell = (string)($ui['shell'] ?? '');
        $renderer = (string)($ui['renderer'] ?? '');
        $host = (string)($ui['host'] ?? '');
        if ($shell === '' || !is_file(flow_pack_abs_path($shell))) {
            $errors[] = 'ui.shell 文件不存在：' . $shell;
        } elseif ($renderer === '' || !flow_pack_symbol_exists($shell, $renderer)) {
            $errors[] = "ui.renderer「{$renderer}」未在 {$shell} 中定义";
        }
        if ($host === '' || !is_file(flow_pack_abs_path($host))) {
            $errors[] = 'ui.host 宿主页不存在：' . $host;
        }

        // Native Driver
        $native = is_array($c['drivers']['native'] ?? null) ? $c['drivers']['native'] : [];
        if ($native === []) {
            $errors[] = '缺少 drivers.native 原生驱动声明';
        } else {
            $probe = flow_pack_probe_native($c);
            if (!$probe['file_exists']) $errors[] = 'Native Driver 文件不存在：' . (string)($native['file'] ?? '');
            if ((int)($probe['total'] ?? 0) === 0) $errors[] = 'Native Driver 至少需要一个探针符号';
            foreach ($probe['probes'] as $p) {
                if (!$p['ok']) $errors[] = 'Native 探针未命中：' . $p['file'] . ' → ' . $p['symbol'];
            }
            if ((int)($native['priority'] ?? 0) <= 0) $errors[] = 'drivers.native.priority 必须为正整数';
        }

        // Remote Service Driver
        $remote = is_array($c['drivers']['remote'] ?? null) ? $c['drivers']['remote'] : [];
        $pluginId = trim((string)($c['plugin_id'] ?? ($remote['plugin_id'] ?? '')));
        $remoteOptional = !empty($remote['optional']);
        if ($remote === []) {
            $errors[] = '缺少 drivers.remote 远程驱动声明';
        } else {
            $health = (string)($remote['health_path'] ?? '');
            if ($health === '' || !str_starts_with($health, '/')) $errors[] = 'drivers.remote.health_path 需以 / 开头';
            $endpoint = (string)($remote['contract_endpoint'] ?? '');
            if ($endpoint === '') $errors[] = 'drivers.remote.contract_endpoint 不能为空';
            if ((int)($remote['priority'] ?? 0) < 50) $warnings[] = 'drivers.remote.priority 应不低于插件默认优先级（>=50，确保 Pro 可接管原生驱动）';
            if ($pluginId !== '') {
                $pluginDir = flow_pack_root() . '/plugins/' . $pluginId;
                $manifestFile = $pluginDir . '/openflow-plugin.json';
                if (!is_file($manifestFile)) {
                    $errors[] = "远程驱动插件清单不存在：plugins/{$pluginId}/openflow-plugin.json";
                } else {
                    $manifest = flow_pack_json_read($manifestFile);
                    if ((string)($manifest['id'] ?? '') !== $pluginId) {
                        $errors[] = "插件清单 id 与契约不一致（{$pluginId}）";
                    }
                    if ((string)($manifest['version'] ?? '') !== $version) {
                        $errors[] = "插件版本 {$manifest['version']} 与契约版本 {$version} 不一致";
                    }
                    $provides = is_array($manifest['provides'] ?? null) ? $manifest['provides'] : [];
                    if ($slot !== '' && !in_array($slot, $provides, true)) {
                        $errors[] = "插件 {$pluginId} provides 未声明能力槽 {$slot}";
                    }
                    $mRuntime = (string)($manifest['runtime'] ?? '');
                    $rRuntime = (string)($remote['runtime'] ?? '');
                    if ($mRuntime !== '' && $rRuntime !== '' && $mRuntime !== $rRuntime) {
                        $errors[] = "插件 runtime「{$mRuntime}」与契约 remote.runtime「{$rRuntime}」不一致";
                    }
                    $mEvents = is_array($manifest['events'] ?? null) ? $manifest['events'] : [];
                    $cEvents = is_array($c['events'] ?? null) ? $c['events'] : [];
                    foreach (['publishes', 'subscribes'] as $kind) {
                        $declared = array_map('strval', (array)($mEvents[$kind] ?? []));
                        $contractList = array_map('strval', (array)($cEvents[$kind] ?? []));
                        $missing = array_values(array_diff($declared, $contractList));
                        if ($missing !== []) {
                            $errors[] = "插件清单 {$kind} 事件未在契约 events.{$kind} 声明：" . implode(', ', $missing);
                        }
                    }
                    $mProfile = trim((string)($manifest['service']['compose_profile'] ?? ''));
                    $cProfile = trim((string)($remote['compose_profile'] ?? ''));
                    if ($mProfile !== '' && $cProfile !== '' && $mProfile !== $cProfile) {
                        $warnings[] = "插件 compose_profile「{$mProfile}」与契约「{$cProfile}」不一致";
                    }
                }
            } elseif (!$remoteOptional) {
                $errors[] = 'plugin_id 为空时必须声明 drivers.remote.optional = true';
            }
            $profile = trim((string)($remote['compose_profile'] ?? ''));
            if ($profile !== '') {
                $compose = (string)@file_get_contents(flow_pack_root() . '/docker-compose.yml');
                if ($compose !== '' && !str_contains($compose, '"' . $profile . '"')) {
                    $warnings[] = "docker-compose.yml 未找到 profile「{$profile}」";
                }
            }
        }

        // 事件契约
        $events = is_array($c['events'] ?? null) ? $c['events'] : [];
        $knownEvents = flow_pack_events_known();
        foreach (['publishes', 'subscribes'] as $kind) {
            $list = $events[$kind] ?? [];
            if (!is_array($list)) {
                $errors[] = "events.{$kind} 必须为数组";
                continue;
            }
            $seen = [];
            foreach ($list as $ev) {
                $ev = (string)$ev;
                if ($ev === '') {
                    $errors[] = "events.{$kind} 存在空事件名";
                    continue;
                }
                if (isset($seen[$ev])) $warnings[] = "events.{$kind} 重复事件：{$ev}";
                $seen[$ev] = true;
                if (!isset($knownEvents[$ev])) {
                    $errors[] = "事件「{$ev}」未在 contracts/events.json 登记";
                }
            }
        }

        $caps = $c['capabilities'] ?? [];
        if (!is_array($caps) || $caps === []) $errors[] = 'capabilities 至少声明一项能力';
        $tools = $c['mcp_tools'] ?? [];
        if (!is_array($tools)) $errors[] = 'mcp_tools 必须为数组';

        return ['ok' => $errors === [], 'errors' => $errors, 'warnings' => $warnings];
    }

    /** 读取 HeadlessDelivery 源码中的版本常量，避免为校验额外加载整套交付依赖 */
    function flow_pack_headless_constants(): array
    {
        $src = (string)@file_get_contents(flow_pack_root() . '/lib/HeadlessDelivery.php');
        $schema = preg_match("/define\\('HL_SCHEMA_VERSION',\\s*'([^']+)'\\)/", $src, $m1) ? $m1[1] : '';
        $compat = preg_match("/define\\('HL_FRONTEND_COMPAT',\\s*'([^']+)'\\)/", $src, $m2) ? $m2[1] : '';
        return ['schema_version' => $schema, 'frontend_compat' => $compat];
    }

    /**
     * @return array<string,mixed>
     */
    function flow_pack_frontend_manifest(): array
    {
        $compat = flow_pack_compatibility();
        $fe = is_array($compat['frontend'] ?? null) ? $compat['frontend'] : [];
        $const = flow_pack_headless_constants();
        $kits = [];
        foreach ((array)($fe['kits'] ?? []) as $name => $kit) {
            if (!is_array($kit)) continue;
            $kits[(string)$name] = [
                'version' => (string)($kit['version'] ?? ''),
                'compat'  => (string)($kit['compat'] ?? ''),
                'path'    => (string)($kit['path'] ?? ''),
            ];
        }
        return [
            'schema_version'          => $const['schema_version'],
            'frontend_compat'         => $const['frontend_compat'],
            'expected_schema_version' => (string)($fe['schema_version'] ?? ''),
            'expected_compat'         => (string)($fe['compat'] ?? ''),
            'kits'                    => $kits,
        ];
    }

    /**
     * 前后端契约一致性校验（前端构建 / CI / 后台控制中心共用）
     *
     * @return array{ok:bool,checked_at:string,schema_version:string,frontend_compat:string,expected_schema_version:string,expected_compat:string,checks:list<array{id:string,label:string,ok:bool,detail:string}>,errors:list<string>,kits:array<string,mixed>}
     */
    function flow_pack_frontend_sync_check(): array
    {
        $compat = flow_pack_compatibility();
        $fe = is_array($compat['frontend'] ?? null) ? $compat['frontend'] : [];
        $expectedSchema = (string)($fe['schema_version'] ?? '');
        $expectedCompat = (string)($fe['compat'] ?? '');
        $const = flow_pack_headless_constants();
        $actualSchema = $const['schema_version'];
        $actualCompat = $const['frontend_compat'];
        $checks = [];
        $errors = [];
        $add = static function (string $id, string $label, bool $ok, string $detail = '') use (&$checks, &$errors): void {
            $checks[] = ['id' => $id, 'label' => $label, 'ok' => $ok, 'detail' => $detail];
            if (!$ok) $errors[] = $label . ($detail !== '' ? '（' . $detail . '）' : '');
        };

        $add('schema_version', 'Headless schema_version 与兼容矩阵一致', $actualSchema !== '' && $actualSchema === $expectedSchema, "actual={$actualSchema} expected={$expectedSchema}");
        $add('frontend_compat', 'Headless frontend_compat 与兼容矩阵一致', $actualCompat !== '' && $actualCompat === $expectedCompat, "actual={$actualCompat} expected={$expectedCompat}");
        $coreCompat = (string)($compat['core']['api_compat'] ?? '');
        $add('core_compat', '前端兼容区间与 Kernel core_api 区间一致', $coreCompat !== '' && $coreCompat === $actualCompat, "core={$coreCompat} frontend={$actualCompat}");
        $schemaMajor = explode('.', $actualSchema)[0] ?? '';

        $kits = is_array($fe['kits'] ?? null) ? $fe['kits'] : [];
        $kitSummary = [];
        foreach ($kits as $name => $kit) {
            if (!is_array($kit)) continue;
            $kitSummary[(string)$name] = ['version' => (string)($kit['version'] ?? ''), 'compat' => (string)($kit['compat'] ?? ''), 'path' => (string)($kit['path'] ?? '')];
            $path = flow_pack_abs_path((string)($kit['path'] ?? ''));
            $add('kit_path:' . $name, "前端套件 {$name} 路径存在", $path !== '' && file_exists($path), (string)($kit['path'] ?? ''));
            $kitCompat = (string)($kit['compat'] ?? '');
            $add('kit_compat:' . $name, "前端套件 {$name} 兼容当前 Schema", $kitCompat !== '' && semver_satisfies($actualSchema, $kitCompat), "schema={$actualSchema} compat={$kitCompat}");
        }

        // 官方 Astro 样板
        $astroPkgFile = flow_pack_root() . '/starters/astro-site/package.json';
        $astroPkg = flow_pack_json_read($astroPkgFile);
        $astroVer = (string)($astroPkg['version'] ?? '');
        $astroExpected = (string)($kits['astro-site']['version'] ?? '');
        $add('astro_version', 'Astro 样板版本与兼容矩阵一致', $astroVer !== '' && $astroVer === $astroExpected, "pkg={$astroVer} matrix={$astroExpected}");
        $astroText = '';
        foreach ([$astroPkgFile, flow_pack_root() . '/starters/astro-site/README.md'] as $pf) {
            if (is_file($pf)) $astroText .= "\n" . (string)@file_get_contents($pf);
        }
        $astroSrc = flow_pack_root() . '/starters/astro-site/src';
        if (is_dir($astroSrc)) {
            $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($astroSrc, FilesystemIterator::SKIP_DOTS));
            foreach ($it as $f) {
                if ($f instanceof SplFileInfo && $f->isFile() && $f->getSize() < 512000) {
                    $astroText .= "\n" . (string)@file_get_contents($f->getPathname());
                }
            }
        }
        $astroMajor = preg_match('/checkFrontendSync\(\s*[\'"](\d+)[\'"]/', $astroText, $am) ? $am[1] : '';
        $add('astro_major', 'Astro 样板 checkFrontendSync 版本锁匹配', $schemaMajor !== '' && $astroMajor === $schemaMajor, "lock={$astroMajor} schema_major={$schemaMajor}");

        // TS SDK
        $sdkPkgFile = flow_pack_root() . '/packages/sdk-ts/package.json';
        $sdkPkg = flow_pack_json_read($sdkPkgFile);
        $sdkVer = (string)($sdkPkg['version'] ?? '');
        $sdkExpected = (string)($kits['sdk-ts']['version'] ?? '');
        $add('sdk_version', 'TS SDK 版本与兼容矩阵一致', $sdkVer !== '' && $sdkVer === $sdkExpected, "pkg={$sdkVer} matrix={$sdkExpected}");
        $sdkSrc = (string)@file_get_contents(flow_pack_root() . '/packages/sdk-ts/index.ts');
        $sdkMajor = preg_match('/checkFrontendSync\(\s*expectedMajor\s*=\s*[\'"](\d+)[\'"]/', $sdkSrc, $sm) ? $sm[1] : '';
        $add('sdk_major', 'TS SDK checkFrontendSync 默认主版本匹配', $schemaMajor !== '' && $sdkMajor === $schemaMajor, "lock={$sdkMajor} schema_major={$schemaMajor}");
        $add('sdk_fields', 'TS SDK 暴露 schema_version 与 frontend_compat', str_contains($sdkSrc, 'schema_version') && str_contains($sdkSrc, 'frontend_compat'), '');

        // 站点设置暴露
        if (function_exists('site_config')) {
            $cfg = site_config();
            $add('site_settings', '站点设置暴露 schema_version / frontend_compat',
                (string)($cfg['schema_version'] ?? '') === $actualSchema && (string)($cfg['frontend_compat'] ?? '') === $actualCompat,
                'schema=' . (string)($cfg['schema_version'] ?? '') . ' compat=' . (string)($cfg['frontend_compat'] ?? ''));
        }

        return [
            'ok'                      => $errors === [],
            'checked_at'              => date('c'),
            'schema_version'          => $actualSchema,
            'frontend_compat'         => $actualCompat,
            'expected_schema_version' => $expectedSchema,
            'expected_compat'         => $expectedCompat,
            'checks'                  => $checks,
            'errors'                  => $errors,
            'kits'                    => $kitSummary,
        ];
    }

    /**
     * 全量契约校验：逐个 Flow + 兼容矩阵 + 事件注册表 + 前端版本同步
     *
     * @return array{ok:bool,checked:int,events:int,errors:list<string>,warnings:list<string>}
     */
    function flow_pack_validate_all(): array
    {
        $errors = [];
        $warnings = [];
        $contracts = [];
        $dir = flow_pack_contracts_dir();
        $files = glob($dir . '/flows/*.json') ?: [];
        if ($files === []) $errors[] = 'contracts/flows/ 下未找到任何 Flow 契约';
        foreach ($files as $file) {
            $raw = (string)@file_get_contents($file);
            $decoded = json_decode($raw, true);
            if (!is_array($decoded)) {
                $errors[] = '契约 JSON 解析失败：' . basename($file);
                continue;
            }
            $id = (string)($decoded['id'] ?? basename($file, '.json'));
            $contracts[$id] = $decoded;
        }
        foreach ($contracts as $id => $c) {
            $res = flow_pack_validate_contract($c, (string)$id);
            foreach ($res['errors'] as $e) $errors[] = "[{$id}] {$e}";
            foreach ($res['warnings'] as $w) $warnings[] = "[{$id}] {$w}";
        }

        // 兼容矩阵
        $compat = flow_pack_compatibility();
        if ($compat === []) {
            $errors[] = 'contracts/compatibility.json 缺失或不是合法 JSON';
        } else {
            if ((string)($compat['schema_version'] ?? '') !== '1.0') $errors[] = 'compatibility.json schema_version 必须为 "1.0"';
            $core = is_array($compat['core'] ?? null) ? $compat['core'] : [];
            $apiVer = (string)($core['api_version'] ?? '');
            $apiCompat = (string)($core['api_compat'] ?? '');
            if (!flow_pack_is_semver($apiVer)) $errors[] = 'compatibility.core.api_version 必须为 x.y.z';
            if ($apiCompat === '' || !semver_satisfies($apiVer, $apiCompat)) $errors[] = 'compatibility.core.api_compat 不包含当前 api_version';
            $matrix = is_array($compat['packs'] ?? null) ? $compat['packs'] : [];
            $contractIds = array_keys($contracts);
            $matrixIds = array_keys($matrix);
            sort($contractIds);
            sort($matrixIds);
            if ($contractIds !== $matrixIds) {
                $errors[] = 'compatibility.json packs 与 contracts/flows 不一致：缺 [' . implode(',', array_diff($contractIds, $matrixIds)) . '] 多 [' . implode(',', array_diff($matrixIds, $contractIds)) . ']';
            }
            foreach ($matrix as $id => $row) {
                $id = (string)$id;
                if (!is_array($row)) {
                    $errors[] = "compatibility.packs.{$id} 不是对象";
                    continue;
                }
                $c = $contracts[$id] ?? null;
                if ($c === null) continue;
                if ((string)($row['version'] ?? '') !== (string)($c['version'] ?? '')) {
                    $errors[] = "[{$id}] compatibility 版本与契约不一致";
                }
                if ((string)($row['core_api'] ?? '') !== (string)($c['core_api'] ?? '')) {
                    $errors[] = "[{$id}] compatibility core_api 与契约不一致";
                }
                if ((string)($row['plugin_id'] ?? '') !== (string)($c['plugin_id'] ?? '')) {
                    $errors[] = "[{$id}] compatibility plugin_id 与契约不一致";
                }
                if ((string)($row['area'] ?? '') !== (string)($c['area'] ?? '')) {
                    $errors[] = "[{$id}] compatibility area 与契约不一致";
                }
                $rowSlot = $row['capability_slot'] ?? null;
                $cSlot = $c['capability_slot'] ?? null;
                if ($rowSlot !== $cSlot) $errors[] = "[{$id}] compatibility capability_slot 与契约不一致";
                $relContract = (string)($row['contract'] ?? '');
                if ($relContract === '' || !is_file($dir . '/' . ltrim($relContract, '/'))) {
                    $errors[] = "[{$id}] compatibility.contract 文件不存在：{$relContract}";
                }
                if (!semver_satisfies($apiVer, (string)($c['core_api'] ?? ''))) {
                    $errors[] = "[{$id}] 契约 core_api 不满足 Kernel API {$apiVer}";
                }
            }
        }

        // 事件注册表
        $eventsReg = flow_pack_events_registry();
        $known = flow_pack_events_known();
        if ((string)($eventsReg['schema_version'] ?? '') !== '1.0') {
            $errors[] = 'contracts/events.json schema_version 必须为 "1.0"';
        }
        if ($known === []) $errors[] = 'contracts/events.json 未登记任何事件';
        $validOwners = array_fill_keys(array_merge(['core'], array_keys($contracts)), true);
        foreach ($known as $name => $def) {
            if (!is_array($def)) {
                $errors[] = "事件 {$name} 定义不是对象";
                continue;
            }
            if (trim((string)($def['version'] ?? '')) === '') $errors[] = "事件 {$name} 缺少 version";
            if (trim((string)($def['description'] ?? '')) === '') $errors[] = "事件 {$name} 缺少 description";
            $owner = (string)($def['owner'] ?? '');
            if ($owner === '' || !isset($validOwners[$owner])) $errors[] = "事件 {$name} owner 非法：{$owner}";
            if (!is_array($def['required'] ?? null)) $errors[] = "事件 {$name} 缺少 required 数组";
        }

        // 前端版本同步
        $fe = flow_pack_frontend_sync_check();
        foreach ($fe['errors'] as $e) $errors[] = '[frontend] ' . $e;

        return [
            'ok'       => $errors === [],
            'checked'  => count($contracts) + 2,
            'events'   => count($known),
            'errors'   => $errors,
            'warnings' => $warnings,
        ];
    }

    function flow_pack_data_dir(): string
    {
        $base = defined('DATA_DIR') ? DATA_DIR : flow_pack_root() . '/data';
        return rtrim((string)$base, '/') . '/flow-packs';
    }

    function flow_pack_state_file(): string
    {
        return flow_pack_data_dir() . '/installed.json';
    }

    /** @return array<string,mixed> */
    function flow_pack_state_read(): array
    {
        $state = flow_pack_json_read(flow_pack_state_file());
        if (!is_array($state['packs'] ?? null)) $state['packs'] = [];
        return $state;
    }

    function flow_pack_state_write(array $state): bool
    {
        $file = flow_pack_state_file();
        $dir = dirname($file);
        if (!is_dir($dir)) @mkdir($dir, 0755, true);
        $state['updated_at'] = date('c');
        if (function_exists('json_write')) return json_write($file, $state);
        return @file_put_contents($file, json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n", LOCK_EX) !== false;
    }

    /** @return array<string,array<string,mixed>> */
    function flow_pack_installed_map(): array
    {
        $state = flow_pack_state_read();
        $packs = $state['packs'] ?? [];
        if (!is_array($packs)) return [];
        $out = [];
        foreach ($packs as $id => $row) {
            if (is_array($row)) $out[(string)$id] = $row;
        }
        return $out;
    }

    function flow_pack_plugin_manifest(string $pluginId): array
    {
        if ($pluginId === '') return [];
        return flow_pack_json_read(flow_pack_root() . '/plugins/' . $pluginId . '/openflow-plugin.json');
    }

    function flow_pack_plugin_enabled(string $pluginId): bool
    {
        if ($pluginId === '') return false;
        if (class_exists('PluginSystem')) {
            return PluginSystem::is_enabled($pluginId);
        }
        if (function_exists('json_read') && defined('DATA_DIR')) {
            $registry = json_read(DATA_DIR . '/plugins.json');
            return !empty($registry['enabled'][$pluginId]);
        }
        return false;
    }

    /**
     * 解析某 Flow 当前驱动状态：远程（Pro 插件）是否接管、原生（Lite）探针是否健康
     *
     * @return array<string,mixed>
     */
    function flow_pack_driver_status(string $id): array
    {
        $c = flow_pack_contract($id);
        if ($c === null) {
            return ['ok' => false, 'pack' => $id, 'error' => '未知 Flow 契约：' . $id, 'active' => 'none'];
        }
        $native = is_array($c['drivers']['native'] ?? null) ? $c['drivers']['native'] : [];
        $remote = is_array($c['drivers']['remote'] ?? null) ? $c['drivers']['remote'] : [];
        $probe = flow_pack_probe_native($c);
        $pluginId = trim((string)($c['plugin_id'] ?? ($remote['plugin_id'] ?? '')));
        $runtime = (string)($remote['runtime'] ?? 'service');
        $manifest = flow_pack_plugin_manifest($pluginId);
        $pluginInstalled = $pluginId !== '' && $manifest !== [];
        $enabled = flow_pack_plugin_enabled($pluginId);
        $upstream = '';
        if ($pluginId !== '' && class_exists('FamilyBridge')) {
            $cfg = FamilyBridge::config($pluginId);
            $upstream = trim((string)($cfg['upstream'] ?? ($remote['default_upstream'] ?? '')));
        } elseif ($pluginId !== '') {
            $upstream = trim((string)($remote['default_upstream'] ?? ''));
        }
        $needsUpstream = $runtime === 'service';
        $remoteAvailable = $pluginId !== '' && $pluginInstalled && $enabled && (!$needsUpstream || $upstream !== '');
        $remoteConfigured = $pluginId !== '' && $pluginInstalled;
        $active = $remoteAvailable ? 'remote' : 'native';
        $modeLabel = $active === 'remote'
            ? 'Standalone Pro 已接管'
            : ($remoteConfigured ? 'Embedded Lite 原生运行（Pro 插件待启用）' : ($remote['optional'] ?? false ? 'Embedded Lite（远程可选）' : 'Embedded Lite 原生降级'));

        return [
            'ok'                         => true,
            'pack'                       => $id,
            'active'                     => $active,
            'mode_label'                 => $modeLabel,
            'native_available'           => (bool)$probe['ok'],
            'native_file'                => (string)($native['file'] ?? ''),
            'native_priority'            => (int)($native['priority'] ?? 10),
            'native_probes'              => $probe['probes'],
            'native_probe_passed'        => (int)$probe['passed'],
            'native_probe_total'         => (int)$probe['total'],
            'remote_plugin_id'           => $pluginId,
            'remote_runtime'             => $runtime,
            'remote_plugin_installed'    => $pluginInstalled,
            'remote_enabled'             => $enabled,
            'remote_upstream'            => $upstream,
            'remote_upstream_required'   => $needsUpstream,
            'remote_available'           => $remoteAvailable,
            'remote_optional'            => !empty($remote['optional']),
            'remote_compose_profile'     => (string)($remote['compose_profile'] ?? ''),
            'remote_contract_endpoint'   => (string)($remote['contract_endpoint'] ?? ''),
            'remote_label'               => (string)($remote['label'] ?? ''),
        ];
    }

    /** @return list<array<string,mixed>> */
    function flow_pack_list_rows(): array
    {
        $contracts = flow_pack_contracts_all();
        $installed = flow_pack_installed_map();
        $rows = [];
        foreach ($contracts as $id => $c) {
            $id = (string)$id;
            $validation = flow_pack_validate_contract($c, $id);
            $driver = flow_pack_driver_status($id);
            $inst = $installed[$id] ?? null;
            $installedVer = is_array($inst) ? (string)($inst['version'] ?? '') : '';
            $contractVer = (string)($c['version'] ?? '');
            $status = 'not_installed';
            if ($installedVer !== '') {
                $cmp = semver_cmp($installedVer, $contractVer);
                $status = $cmp < 0 ? 'upgrade_available' : ($cmp > 0 ? 'installed_ahead' : 'installed');
            }
            $events = is_array($c['events'] ?? null) ? $c['events'] : [];
            $rows[] = [
                'id'               => $id,
                'name'             => (string)($c['name'] ?? $id),
                'latin'            => (string)($c['latin'] ?? $id),
                'version'          => $contractVer,
                'installed_version'=> $installedVer,
                'install_status'   => $status,
                'installed_at'     => is_array($inst) ? (string)($inst['installed_at'] ?? '') : '',
                'updated_at'       => is_array($inst) ? (string)($inst['updated_at'] ?? '') : '',
                'core_api'         => (string)($c['core_api'] ?? ''),
                'area'             => (string)($c['area'] ?? ''),
                'capability_slot'  => $c['capability_slot'] ?? null,
                'plugin_id'        => (string)($c['plugin_id'] ?? ''),
                'entry'            => (string)($c['entry'] ?? ''),
                'description'      => (string)($c['description'] ?? ''),
                'ui'               => is_array($c['ui'] ?? null) ? $c['ui'] : [],
                'drivers'          => is_array($c['drivers'] ?? null) ? $c['drivers'] : [],
                'capabilities'     => is_array($c['capabilities'] ?? null) ? array_values(array_map('strval', $c['capabilities'])) : [],
                'events'           => [
                    'publishes'  => array_values(array_map('strval', (array)($events['publishes'] ?? []))),
                    'subscribes' => array_values(array_map('strval', (array)($events['subscribes'] ?? []))),
                ],
                'mcp_tools'        => is_array($c['mcp_tools'] ?? null) ? array_values(array_map('strval', $c['mcp_tools'])) : [],
                'valid'            => (bool)$validation['ok'],
                'validation_errors'=> $validation['errors'],
                'validation_warnings' => $validation['warnings'],
                'driver'           => $driver,
            ];
        }
        return $rows;
    }

    /** @return array<string,mixed> */
    function flow_pack_matrix(): array
    {
        $rows = flow_pack_list_rows();
        $shippedIds = array_keys(flow_pack_contracts_all(false));
        $seen = [];
        $installed = 0;
        $valid = 0;
        $remote = 0;
        $native = 0;
        foreach ($rows as $r) {
            $rid = (string)($r['id'] ?? '');
            if ($rid !== '') $seen[$rid] = true;
            if (($r['install_status'] ?? '') !== 'not_installed') $installed++;
            if (!empty($r['valid'])) $valid++;
            if (($r['driver']['active'] ?? '') === 'remote') $remote++;
            else $native++;
        }
        $allShippedPresent = true;
        foreach ($shippedIds as $sid) {
            if (empty($seen[(string)$sid])) $allShippedPresent = false;
        }
        $fe = flow_pack_frontend_sync_check();
        return [
            'ok'      => count($shippedIds) === 7 && $allShippedPresent && $valid === count($rows) && !empty($fe['ok']),
            'summary' => [
                'total'         => count($rows),
                'valid'         => $valid,
                'installed'     => $installed,
                'remote_active' => $remote,
                'native_active' => $native,
                'frontend_ok'   => !empty($fe['ok']),
            ],
            'packs'   => $rows,
            'events'  => [
                'schema_version' => (string)(flow_pack_events_registry()['schema_version'] ?? ''),
                'total'          => count(flow_pack_events_known()),
                'items'          => flow_pack_events_known(),
            ],
            'frontend' => $fe,
            'compatibility' => flow_pack_release_train(),
        ];
    }

    /**
     * 将 7 大 Flow 的原生驱动注册进 CapabilityProvider（priority=10，插件 priority=50 可热接管）
     */
    function flow_pack_register_native_providers(): int
    {
        static $registered = [];
        $count = 0;
        foreach (flow_pack_contracts_all() as $id => $c) {
            $id = (string)$id;
            $slot = is_string($c['capability_slot'] ?? null) ? trim((string)$c['capability_slot']) : '';
            if ($slot === '' || !array_key_exists($slot, CapabilityProvider::SLOTS)) continue;
            if (!empty($registered[$id])) continue;
            $native = is_array($c['drivers']['native'] ?? null) ? $c['drivers']['native'] : [];
            $priority = max(1, (int)($native['priority'] ?? 10));
            CapabilityProvider::register(
                $slot,
                $id . '-native',
                static function (string $action, array $payload) use ($id): array {
                    return flow_pack_native_invoke($id, $action, $payload);
                },
                $priority,
                ['driver' => 'native', 'pack' => $id, 'core_api' => (string)($c['core_api'] ?? '')]
            );
            $registered[$id] = true;
            $count++;
        }
        return $count;
    }

    /**
     * Embedded Lite 原生驱动动作调度
     *
     * @return array{ok:bool,data?:mixed,error?:string}
     */
    function flow_pack_native_invoke(string $id, string $action, array $payload = []): array
    {
        $c = flow_pack_contract($id);
        if ($c === null) return ['ok' => false, 'error' => '未知 Flow 契约：' . $id];
        $action = trim($action) !== '' ? trim($action) : 'overview';

        if ($action === 'ping') {
            return ['ok' => true, 'data' => [
                'pack' => $id,
                'driver' => 'native',
                'version' => (string)($c['version'] ?? ''),
                'core_api' => (string)($c['core_api'] ?? ''),
                'capabilities' => is_array($c['capabilities'] ?? null) ? count($c['capabilities']) : 0,
            ]];
        }
        if ($action === 'capabilities') {
            return ['ok' => true, 'data' => [
                'pack' => $id,
                'capabilities' => array_values(array_map('strval', (array)($c['capabilities'] ?? []))),
                'mcp_tools' => array_values(array_map('strval', (array)($c['mcp_tools'] ?? []))),
            ]];
        }
        if ($action !== 'overview') {
            return ['ok' => false, 'error' => '原生驱动暂不支持动作：' . $action];
        }

        try {
            switch ($id) {
                case 'mflow':
                    require_once __DIR__ . '/MFlowFactory.php';
                    if (function_exists('mflow_factory_ensure')) mflow_factory_ensure();
                    $snap = function_exists('mflow_content_snapshot') ? mflow_content_snapshot($payload) : [];
                    return ['ok' => true, 'data' => [
                        'pack' => 'mflow',
                        'tasks' => is_array($snap['tasks'] ?? null) ? count($snap['tasks']) : 0,
                        'articles' => is_array($snap['articles'] ?? null) ? count($snap['articles']) : 0,
                    ]];
                case 'websflow':
                    require_once __DIR__ . '/WebsFlowStudio.php';
                    if (function_exists('wf_studio_ensure')) wf_studio_ensure();
                    $pages = function_exists('wf_list_pages') ? wf_list_pages(20) : [];
                    $blocks = function_exists('wf_block_catalog') ? wf_block_catalog() : [];
                    return ['ok' => true, 'data' => [
                        'pack' => 'websflow',
                        'pages' => count($pages),
                        'blocks' => count($blocks),
                    ]];
                case 'inflow':
                    require_once __DIR__ . '/ReportEngine.php';
                    require_once __DIR__ . '/InsightGlance.php';
                    $metrics = function_exists('glance_period_metrics') ? glance_period_metrics(7) : [];
                    $keep = ['visitors', 'pageviews', 'leads', 'orders', 'revenue', 'conv', 'aov'];
                    return ['ok' => true, 'data' => [
                        'pack' => 'inflow',
                        'days' => 7,
                        'kpis' => array_intersect_key($metrics, array_flip($keep)),
                    ]];
                case 'userloop':
                    require_once __DIR__ . '/UserLoopEngine.php';
                    if (function_exists('ulo_ensure')) ulo_ensure();
                    $stats = function_exists('ulo_loop_stats') ? ulo_loop_stats() : [];
                    return ['ok' => true, 'data' => [
                        'pack' => 'userloop',
                        'stats' => $stats,
                    ]];
                case 'payflow':
                    require_once __DIR__ . '/PayFlowCommerce.php';
                    if (function_exists('pf_commerce_ensure')) pf_commerce_ensure();
                    $rev = function_exists('pf_revenue_summary') ? pf_revenue_summary() : [];
                    return ['ok' => true, 'data' => ['pack' => 'payflow', 'revenue' => $rev]];
                case 'learnflow':
                    require_once __DIR__ . '/LearnFlowAcademy.php';
                    if (function_exists('lf_academy_ensure')) lf_academy_ensure();
                    $enrolls = function_exists('lf_enrollment_list') ? lf_enrollment_list('', '', 200) : [];
                    $camps = function_exists('lf_camp_list') ? lf_camp_list() : [];
                    return ['ok' => true, 'data' => [
                        'pack' => 'learnflow',
                        'enrollments' => count($enrolls),
                        'camps' => count($camps),
                    ]];
                case 'prodeck':
                    require_once __DIR__ . '/ProDeckWorkspace.php';
                    $sum = function_exists('prodeck_workspace_summary') ? prodeck_workspace_summary() : ['ok' => false];
                    return ['ok' => !empty($sum['ok']), 'data' => $sum, 'error' => (string)($sum['error'] ?? '')];
            }
            return ['ok' => false, 'error' => '未知 Flow：' . $id];
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * Standalone Pro 远程服务调用：统一 POST 契约端点，失败/未实现返回 fallback=true 交由原生兜底。
     *
     * @return array{ok:bool,fallback?:bool,data?:mixed,error?:string,via?:string}
     */
    function flow_pack_remote_call(string $id, array $c, string $action, array $payload = [], array $opts = []): array
    {
        $remote = is_array($c['drivers']['remote'] ?? null) ? $c['drivers']['remote'] : [];
        $pluginId = trim((string)($c['plugin_id'] ?? ($remote['plugin_id'] ?? '')));
        $runtime = (string)($remote['runtime'] ?? 'service');

        if (isset($opts['remote_probe']) && is_callable($opts['remote_probe'])) {
            try {
                $res = call_user_func($opts['remote_probe'], $action, $payload, $c, $pluginId);
                if (!is_array($res)) return ['ok' => false, 'fallback' => true, 'error' => 'remote probe 返回非法类型'];
                if (!empty($res['fallback'])) return ['ok' => false, 'fallback' => true, 'error' => (string)($res['error'] ?? 'remote fallback')];
                return [
                    'ok'       => !empty($res['ok']),
                    'data'     => $res['data'] ?? $res,
                    'error'    => (string)($res['error'] ?? ''),
                    'via'      => 'remote_probe',
                    'fallback' => false,
                ];
            } catch (\Throwable $e) {
                return ['ok' => false, 'fallback' => true, 'error' => $e->getMessage()];
            }
        }

        if ($runtime === 'php-inproc') {
            $native = flow_pack_native_invoke($id, $action, $payload);
            return [
                'ok'       => !empty($native['ok']),
                'data'     => $native['data'] ?? null,
                'error'    => (string)($native['error'] ?? ''),
                'via'      => 'php-inproc',
                'fallback' => empty($native['ok']),
            ];
        }

        if ($pluginId === '' || !class_exists('FamilyBridge')) {
            return ['ok' => false, 'fallback' => true, 'error' => '远程驱动不可用'];
        }
        $cfg = FamilyBridge::config($pluginId);
        $upstream = trim((string)($opts['upstream'] ?? ($cfg['upstream'] ?? ($remote['default_upstream'] ?? ''))));
        if ($upstream === '') {
            return ['ok' => false, 'fallback' => true, 'error' => '未配置远程服务地址'];
        }
        $endpoint = (string)($remote['contract_endpoint'] ?? '/api/v1/contract/{action}');
        $path = str_replace('{action}', rawurlencode($action), $endpoint);
        $res = FamilyBridge::request($pluginId, 'POST', $path, [
            'pack'     => $id,
            'action'   => $action,
            'core_api' => flow_pack_core_api_version(),
            'payload'  => $payload,
        ], [
            'base_url' => $upstream,
            'timeout'  => max(1, min(10, (int)($opts['timeout'] ?? 2))),
        ]);
        if (empty($res['ok'])) {
            return ['ok' => false, 'fallback' => true, 'error' => (string)($res['error'] ?? '远程调用失败')];
        }
        $data = $res['data'] ?? null;
        if (is_array($data) && (!empty($data['fallback']) || (array_key_exists('ok', $data) && !$data['ok']))) {
            return ['ok' => false, 'fallback' => true, 'error' => (string)($data['error'] ?? '远程服务降级')];
        }
        $payloadData = is_array($data) && array_key_exists('data', $data) ? $data['data'] : $data;
        return ['ok' => true, 'data' => $payloadData, 'error' => '', 'via' => 'remote', 'fallback' => false];
    }

    /**
     * 统一调度入口：有远程 Pro 驱动接管时优先远程，失败自动降级原生；返回实际 driver/provider。
     *
     * @return array{ok:bool,pack:string,action:string,driver:string,provider:string,degraded:bool,data?:mixed,error?:string}
     */
    function flow_pack_dispatch(string $id, string $action = 'overview', array $payload = [], array $opts = []): array
    {
        flow_pack_register_native_providers();
        $c = flow_pack_contract($id);
        if ($c === null) {
            return ['ok' => false, 'pack' => $id, 'action' => $action, 'driver' => 'none', 'provider' => 'none', 'degraded' => false, 'error' => '未知 Flow 契约：' . $id];
        }
        $status = flow_pack_driver_status($id);
        $degraded = false;
        $remoteErr = '';
        if (empty($opts['force_native']) && ($status['active'] ?? 'native') === 'remote') {
            $remote = flow_pack_remote_call($id, $c, $action, $payload, $opts);
            if (!empty($remote['ok']) && empty($remote['fallback'])) {
                return [
                    'ok'       => true,
                    'pack'     => $id,
                    'action'   => $action,
                    'driver'   => 'remote',
                    'provider' => (string)($status['remote_plugin_id'] ?: $id),
                    'degraded' => false,
                    'data'     => $remote['data'] ?? null,
                ];
            }
            $degraded = true;
            $remoteErr = (string)($remote['error'] ?? '远程驱动不可用');
        }
        $native = flow_pack_native_invoke($id, $action, $payload);
        return [
            'ok'       => !empty($native['ok']),
            'pack'     => $id,
            'action'   => $action,
            'driver'   => 'native',
            'provider' => $id . '-native',
            'degraded' => $degraded,
            'data'     => $native['data'] ?? null,
            'error'    => $degraded
                ? ('远程驱动降级（' . $remoteErr . '）' . ((string)($native['error'] ?? '') !== '' ? '；' . (string)$native['error'] : ''))
                : (string)($native['error'] ?? ''),
        ];
    }

    /**
     * 安装 Flow 包（内置契约 ID 或本地契约 JSON 路径）
     *
     * @return array<string,mixed>
     */
    function flow_pack_install(string $idOrPath, array $opts = []): array
    {
        $idOrPath = trim($idOrPath);
        if ($idOrPath === '') return ['ok' => false, 'error' => '缺少 Flow 包 ID 或契约路径'];
        $custom = false;
        if (is_file($idOrPath)) {
            $data = flow_pack_json_read($idOrPath);
            if ($data === []) return ['ok' => false, 'error' => '契约文件不是合法 JSON：' . $idOrPath];
            $id = trim((string)($data['id'] ?? ''));
            $validation = flow_pack_validate_contract($data, $id);
            if (empty($validation['ok'])) return ['ok' => false, 'error' => '契约校验失败：' . implode('；', $validation['errors']), 'errors' => $validation['errors']];
            $custom = true;
        } else {
            $id = $idOrPath;
            $data = flow_pack_contract($id);
            if ($data === null) return ['ok' => false, 'error' => '未找到 Flow 契约：' . $id];
            $validation = flow_pack_validate_contract($data, $id);
            if (empty($validation['ok'])) return ['ok' => false, 'error' => '契约校验失败：' . implode('；', $validation['errors']), 'errors' => $validation['errors']];
        }
        if (!semver_satisfies(flow_pack_core_api_version(), (string)($data['core_api'] ?? ''))) {
            return ['ok' => false, 'error' => '该包要求 core_api ' . (string)($data['core_api'] ?? '') . '，当前 Kernel API ' . flow_pack_core_api_version()];
        }
        if ($custom) {
            $destDir = flow_pack_data_dir() . '/contracts';
            if (!is_dir($destDir)) @mkdir($destDir, 0755, true);
            $dest = $destDir . '/' . $id . '.json';
            $encoded = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if ($encoded === false || @file_put_contents($dest, $encoded . "\n", LOCK_EX) === false) {
                return ['ok' => false, 'error' => '无法写入自定义契约：' . $dest];
            }
        }
        $state = flow_pack_state_read();
        $packs = $state['packs'];
        $prev = is_array($packs[$id] ?? null) ? $packs[$id] : null;
        $prevVer = is_array($prev) ? (string)($prev['version'] ?? '') : '';
        $ver = (string)($data['version'] ?? '0.0.0');
        if ($prevVer !== '') {
            $cmp = semver_cmp($ver, $prevVer);
            if ($cmp === 0 && empty($opts['force'])) {
                return ['ok' => true, 'id' => $id, 'version' => $ver, 'status' => 'already_installed', 'message' => "{$id} {$ver} 已安装"];
            }
            if ($cmp < 0 && empty($opts['force'])) {
                return ['ok' => false, 'error' => "已安装更高版本 {$prevVer}，拒绝降级到 {$ver}（如需强制请传入 force）", 'status' => 'downgrade_blocked'];
            }
        }
        $now = date('c');
        $packs[$id] = [
            'id'           => $id,
            'version'      => $ver,
            'core_api'     => (string)($data['core_api'] ?? ''),
            'plugin_id'    => (string)($data['plugin_id'] ?? ''),
            'source'       => $custom ? 'local' : 'bundled',
            'installed_at' => is_array($prev) ? (string)($prev['installed_at'] ?? $now) : $now,
            'updated_at'   => $now,
        ];
        $state['packs'] = $packs;
        if (!flow_pack_state_write($state)) return ['ok' => false, 'error' => '写入安装状态失败'];
        if (!empty($opts['enable_plugin']) && (string)($data['plugin_id'] ?? '') !== '' && class_exists('PluginSystem')) {
            PluginSystem::toggle_plugin((string)$data['plugin_id'], true);
        }
        $status = $prevVer === '' ? 'installed' : (semver_cmp($ver, $prevVer) > 0 ? 'upgraded' : 'reinstalled');
        return ['ok' => true, 'id' => $id, 'version' => $ver, 'previous_version' => $prevVer, 'status' => $status, 'message' => "{$id} {$ver} " . ($status === 'installed' ? '已安装' : ($status === 'upgraded' ? "已从 {$prevVer} 升级" : '已重新安装'))];
    }

    /**
     * 升级已安装 Flow 包到 Release Train 当前契约版本（或 $opts['contract'] 指定的新契约）
     *
     * @return array<string,mixed>
     */
    function flow_pack_upgrade(string $id, array $opts = []): array
    {
        $id = trim($id);
        $contract = null;
        if (isset($opts['contract']) && is_array($opts['contract'])) {
            $contract = $opts['contract'];
        } elseif (isset($opts['path']) && is_string($opts['path']) && is_file($opts['path'])) {
            $contract = flow_pack_json_read($opts['path']);
        } else {
            $contract = flow_pack_contract($id);
        }
        if ($contract === null) return ['ok' => false, 'error' => '未找到 Flow 契约：' . $id];
        $contractId = (string)($contract['id'] ?? $id);
        if ($contractId !== $id) return ['ok' => false, 'error' => '契约 id 不匹配：' . $contractId];
        $validation = flow_pack_validate_contract($contract, $id);
        if (empty($validation['ok'])) return ['ok' => false, 'error' => '契约校验失败：' . implode('；', $validation['errors']), 'errors' => $validation['errors']];

        $state = flow_pack_state_read();
        $packs = $state['packs'];
        $prev = is_array($packs[$id] ?? null) ? $packs[$id] : null;
        if ($prev === null || trim((string)($prev['version'] ?? '')) === '') {
            return ['ok' => false, 'error' => '尚未安装该 Flow 包，请先执行 pack install ' . $id, 'status' => 'not_installed'];
        }
        $from = (string)$prev['version'];
        $to = (string)($contract['version'] ?? '0.0.0');
        $cmp = semver_cmp($to, $from);
        if ($cmp === 0) {
            return ['ok' => true, 'id' => $id, 'from' => $from, 'to' => $to, 'status' => 'up_to_date', 'upgraded' => false, 'message' => "{$id} 已是最新版本 {$to}"];
        }
        if ($cmp < 0) {
            return ['ok' => true, 'id' => $id, 'from' => $from, 'to' => $to, 'status' => 'installed_ahead', 'upgraded' => false, 'message' => "已安装版本 {$from} 高于 Release Train 版本 {$to}，未变更"];
        }
        $now = date('c');
        $packs[$id] = array_merge($prev, [
            'version'    => $to,
            'core_api'   => (string)($contract['core_api'] ?? ''),
            'plugin_id'  => (string)($contract['plugin_id'] ?? ($prev['plugin_id'] ?? '')),
            'updated_at' => $now,
        ]);
        $state['packs'] = $packs;
        if (!flow_pack_state_write($state)) return ['ok' => false, 'error' => '写入升级状态失败'];
        if (!empty($opts['enable_plugin']) && (string)($contract['plugin_id'] ?? '') !== '' && class_exists('PluginSystem')) {
            PluginSystem::toggle_plugin((string)$contract['plugin_id'], true);
        }
        return [
            'ok'       => true,
            'id'       => $id,
            'from'     => $from,
            'to'       => $to,
            'status'   => 'upgraded',
            'upgraded' => true,
            'breaking' => semver_parse($from)[0] !== semver_parse($to)[0],
            'message'  => "{$id} 已从 {$from} 升级至 {$to}",
        ];
    }

    /**
     * V4 全量体检：契约矩阵 / 原生探针 / 远程插件 / 状态版本 / 前端同步 / 定制版
     *
     * @return array{ok:bool,checked_at:string,checks:list<array{id:string,label:string,ok:bool,detail:string}>,errors:list<string>,warnings:list<string>,matrix:array<string,int>}
     */
    function flow_pack_doctor(array $opts = []): array
    {
        $checks = [];
        $errors = [];
        $warnings = [];
        $add = static function (string $id, string $label, bool $ok, string $detail = '', string $severity = 'error') use (&$checks, &$errors, &$warnings): void {
            $checks[] = ['id' => $id, 'label' => $label, 'ok' => $ok, 'detail' => $detail];
            if ($ok) return;
            if ($severity === 'warning') $warnings[] = $label . ($detail !== '' ? '（' . $detail . '）' : '');
            else $errors[] = $label . ($detail !== '' ? '（' . $detail . '）' : '');
        };

        $report = flow_pack_validate_all();
        $add('contracts', '7 大 Flow 契约 + 事件注册表 + 兼容矩阵', (bool)$report['ok'], "checked={$report['checked']} events={$report['events']}" . ($report['errors'] !== [] ? ' · ' . implode('；', array_slice($report['errors'], 0, 4)) : ''));
        foreach ($report['warnings'] as $w) $warnings[] = $w;

        $fe = flow_pack_frontend_sync_check();
        $add('frontend', '前端版本同步（schema_version / frontend_compat）', (bool)$fe['ok'], "schema={$fe['schema_version']} compat={$fe['frontend_compat']}" . ($fe['errors'] !== [] ? ' · ' . implode('；', array_slice($fe['errors'], 0, 3)) : ''));

        $rows = flow_pack_list_rows();
        foreach ($rows as $row) {
            $id = (string)$row['id'];
            $d = $row['driver'];
            $add('native:' . $id, "Native Lite 驱动探针 · {$row['name']}", !empty($d['native_available']), (string)($d['native_probe_passed'] ?? 0) . '/' . (string)($d['native_probe_total'] ?? 0));
            if (!empty($row['validation_errors'])) {
                $add('contract:' . $id, "契约校验 · {$row['name']}", false, implode('；', array_slice($row['validation_errors'], 0, 2)));
            }
            if ((string)($row['installed_version'] ?? '') !== '' && (string)$row['installed_version'] !== (string)$row['version']) {
                $warnings[] = "{$id} 已安装 {$row['installed_version']}，Release Train 当前版本 {$row['version']}";
            }
        }
        $add('cli', 'CLI 入口 bin/of 存在', is_file(flow_pack_root() . '/bin/of'), '仅本地/开发机提供（服务器按部署白名单不推送 bin/）', 'warning');

        if (function_exists('edition_list')) {
            $editions = edition_list();
            $bad = array_values(array_filter($editions, static fn(array $e): bool => empty($e['valid'])));
            $add('editions', '定制版 Overlay 校验', $bad === [], count($editions) . ' 个定制版' . ($bad !== [] ? ' · 异常：' . implode(',', array_map(static fn(array $e): string => (string)$e['id'], $bad)) : ''));
        } elseif (is_file(flow_pack_root() . '/lib/EditionOverlay.php')) {
            require_once flow_pack_root() . '/lib/EditionOverlay.php';
            if (function_exists('edition_list')) {
                $editions = edition_list();
                $bad = array_values(array_filter($editions, static fn(array $e): bool => empty($e['valid'])));
                $add('editions', '定制版 Overlay 校验', $bad === [], count($editions) . ' 个定制版' . ($bad !== [] ? ' · 异常：' . implode(',', array_map(static fn(array $e): string => (string)$e['id'], $bad)) : ''));
            }
        }

        $matrix = flow_pack_matrix();
        return [
            'ok'         => $errors === [],
            'checked_at' => date('c'),
            'checks'     => $checks,
            'errors'     => $errors,
            'warnings'   => $warnings,
            'matrix'     => is_array($matrix['summary'] ?? null) ? $matrix['summary'] : [],
        ];
    }

    /**
     * 对外公开的契约清单（平台 API contracts / Headless site 共用，不含任何密钥配置）
     *
     * @return array<string,mixed>
     */
    function flow_pack_public_manifest(): array
    {
        $train = flow_pack_release_train();
        $compat = flow_pack_compatibility();
        $fe = is_array($compat['frontend'] ?? null) ? $compat['frontend'] : [];
        $packs = [];
        foreach ($train['packs'] as $id => $p) {
            $c = flow_pack_contract((string)$id) ?? [];
            $packs[(string)$id] = [
                'id'              => (string)$id,
                'name'            => (string)($p['name'] ?? $id),
                'latin'           => (string)($p['latin'] ?? $id),
                'version'         => (string)($p['version'] ?? ''),
                'core_api'        => (string)($p['core_api'] ?? ''),
                'plugin_id'       => (string)($p['plugin_id'] ?? ''),
                'capability_slot' => $p['capability_slot'],
                'area'            => (string)($p['area'] ?? ''),
                'entry'           => (string)($p['entry'] ?? ''),
                'drivers'         => [
                    'native' => (string)($c['drivers']['native']['label'] ?? 'Embedded Lite'),
                    'remote' => (string)($c['drivers']['remote']['label'] ?? 'Standalone Pro'),
                ],
            ];
        }
        return [
            'contract_schema_version' => '1.0',
            'core'                   => is_array($compat['core'] ?? null) ? $compat['core'] : [],
            'core_api'               => flow_pack_core_api_version(),
            'release_train'          => (string)($train['release_train'] ?? ''),
            'packs'                  => $packs,
            'events'                 => [
                'schema_version' => (string)(flow_pack_events_registry()['schema_version'] ?? ''),
                'count'          => count(flow_pack_events_known()),
            ],
            'frontend'               => [
                'schema_version'  => (string)($fe['schema_version'] ?? ''),
                'frontend_compat' => (string)($fe['compat'] ?? ''),
                'kits'            => is_array($fe['kits'] ?? null) ? $fe['kits'] : [],
            ],
        ];
    }
}
