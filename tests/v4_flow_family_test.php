<?php
declare(strict_types=1);
/**
 * 契约测试：V4 Flow 家族 · 双态同契约 · Release Train · 零侵入定制版 · 本地全栈 dev
 *
 * 覆盖：
 *   1. contracts/ 7 大 Flow 能力契约 + 事件注册表 + compatibility.json 兼容矩阵；
 *   2. 双驱动：Embedded Lite 原生探针 / Standalone Pro 插件接管 / 远程失败无损降级 / php-inproc；
 *   3. CapabilityProvider 原生提供者注册（priority=10，Pro 插件 priority=50 可接管）；
 *   4. Flow 包安装 / 升级 / 体检 / 坏契约拒绝；
 *   5. 前端版本同步：Headless payload + site_config() + 官方前端套件 + 兼容矩阵；
 *   6. 定制版 Overlay：骨架 / 校验 / 构建 lock / 激活品牌与菜单裁剪 / 显式设置优先 / 停用；
 *   7. bin/of CLI：pack doctor / dev --dry-run / edition create|build|validate|activate|deactivate；
 *   8. 后台交互页 admin/flow-family.php：导航登记 / 无原生 confirm/alert / CSRF / 四个 tab。
 *
 *   php tests/v4_flow_family_test.php
 */

$root = dirname(__DIR__);
$tmp = sys_get_temp_dir() . '/of_v4_' . bin2hex(random_bytes(4));
$tmpData = $tmp . '/data';
$tmpEditions = $tmp . '/editions';
$tmpDist = $tmp . '/dist';
foreach ([$tmpData, $tmpData . '/uploads', $tmpEditions, $tmpDist] as $d) @mkdir($d, 0755, true);

putenv('OF_DATA_DIR=' . $tmpData);
putenv('OF_UPLOAD_DIR=' . $tmpData . '/uploads');
putenv('OF_EDITIONS_DIR=' . $tmpEditions);
putenv('OF_EDITION_DIST_DIR=' . $tmpDist);
putenv('OF_EDITION');
putenv('OF_CONTRACTS_DIR');
putenv('OF_EDITION');

$_SERVER['HTTP_HOST'] = 'example.test';
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';

require_once $root . '/admin/config.php';
restore_exception_handler();
require_once $root . '/lib/FlowPackRuntime.php';
require_once $root . '/lib/EditionOverlay.php';
require_once $root . '/lib/DevEnvironment.php';
require_once $root . '/lib/HeadlessDelivery.php';
require_once $root . '/lib/FamilyBridge.php';
require_once $root . '/lib/CapabilityProvider.php';

$pass = 0;
$fail = 0;
function ok(bool $cond, string $label): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  [PASS] {$label}\n"; }
    else { $fail++; echo "  [FAIL] {$label}\n"; }
}
function rrmdir(string $dir): void {
    if ($dir === '' || !is_dir($dir)) return;
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($it as $f) {
        if ($f instanceof SplFileInfo) {
            if ($f->isDir() && !$f->isLink()) @rmdir($f->getPathname());
            else @unlink($f->getPathname());
        }
    }
    @rmdir($dir);
}
function cli_json(string $args, array $env = []): array {
    global $root;
    $prefix = '';
    foreach ($env as $k => $v) $prefix .= $k . '=' . escapeshellarg((string)$v) . ' ';
    $cmd = $prefix . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/bin/of') . ' ' . $args . ' 2>&1';
    $out = (string)shell_exec($cmd);
    $decoded = json_decode(trim($out), true);
    return ['raw' => $out, 'json' => is_array($decoded) ? $decoded : null];
}

echo "=== V4 Flow 家族 · 契约矩阵 · 定制版 · 本地全栈 dev ===\n";

// ── 1. 契约与兼容矩阵 ──
$contracts = flow_pack_contracts_all();
$shipped = array_filter(array_keys($contracts), static fn($id) => is_file($root . '/contracts/flows/' . $id . '.json'));
sort($shipped);
ok($shipped === ['inflow', 'learnflow', 'mflow', 'payflow', 'prodeck', 'userloop', 'websflow'], '7 大 Flow 契约齐全：' . implode(',', $shipped));
$va = flow_pack_validate_all();
ok(!empty($va['ok']), '全部契约 + 事件注册表 + 兼容矩阵校验通过' . (empty($va['ok']) ? '：' . implode('；', $va['errors']) : ''));
ok((int)$va['events'] === 18, '事件注册表登记 18 个标准事件');
ok(flow_pack_core_api_version() === '1.0.0', 'Kernel core_api 版本为 1.0.0');
ok((string)(flow_pack_compatibility()['release_train'] ?? '') !== '', '兼容矩阵声明 Release Train');
ok(count(flow_pack_events_known()) === 18, 'flow_pack_events_known 返回 18 个事件');

$bad = flow_pack_validate_contract(['schema_version' => '1.0', 'id' => 'bad pack', 'version' => 'x'], '');
ok(empty($bad['ok']) && count($bad['errors']) > 3, '残缺/非法契约被校验拒绝');

$badFile = $tmp . '/bad-contract.json';
file_put_contents($badFile, json_encode(['schema_version' => '1.0', 'id' => 'broken', 'version' => '1.0.0'], JSON_UNESCAPED_UNICODE));
$badInstall = flow_pack_install($badFile);
ok(empty($badInstall['ok']), '非法契约无法安装');

// 兼容区间不满足的契约
$future = flow_pack_contract('mflow');
$future['core_api'] = '>=9.0 <10.0';
$futureCheck = flow_pack_validate_contract($future, 'mflow');
ok(empty($futureCheck['ok']) && implode(' ', $futureCheck['errors']) !== '' && str_contains(implode(' ', $futureCheck['errors']), 'core_api'), 'core_api 不兼容被拦截');

// ── 2. CapabilityProvider 原生提供者注册 ──
CapabilityProvider::reset();
$registered = flow_pack_register_native_providers();
ok($registered === 6, '6 个有标准能力槽的 Flow 注册原生提供者（ProDeck 独立工作台）');
$geoActive = CapabilityProvider::active('geo_content');
ok(is_array($geoActive) && $geoActive['provider'] === 'mflow-native' && $geoActive['priority'] === 10, 'geo_content 槽默认由 mflow-native（priority=10）提供');
ok(CapabilityProvider::has('landing') && CapabilityProvider::has('ma_cdp') && CapabilityProvider::has('intelligence') && CapabilityProvider::has('billing') && CapabilityProvider::has('courses'), 'landing / ma_cdp / intelligence / billing / courses 槽均已有原生提供者');

// ── 3. 驱动状态 / 双态调度 / 降级 ──
$st = flow_pack_driver_status('mflow');
ok(!empty($st['ok']) && $st['active'] === 'native' && !empty($st['native_available']), 'MFlow 默认 Embedded Lite 原生驱动（探针全部命中）');
ok((int)$st['native_probe_passed'] === (int)$st['native_probe_total'] && (int)$st['native_probe_total'] >= 3, 'MFlow 原生探针全部命中');

PluginSystem::toggle_plugin('mflow-geo', true);
FamilyBridge::saveConfig('mflow-geo', ['upstream' => 'https://pro.example.test']);
$st2 = flow_pack_driver_status('mflow');
ok($st2['active'] === 'remote' && !empty($st2['remote_available']) && $st2['remote_upstream'] === 'https://pro.example.test', '启用 mflow-geo 并配置 upstream 后进入 Standalone Pro 接管');

$probeCalled = false;
$r1 = flow_pack_dispatch('mflow', 'overview', [], [
    'remote_probe' => static function (string $action, array $payload, array $c, string $pluginId) use (&$probeCalled): array {
        $probeCalled = true;
        return ['ok' => true, 'data' => ['remote' => true, 'action' => $action, 'plugin' => $pluginId]];
    },
]);
ok($probeCalled && !empty($r1['ok']) && $r1['driver'] === 'remote' && $r1['provider'] === 'mflow-geo' && empty($r1['degraded']), 'Pro 接管时经远程契约端点调用，provider=mflow-geo');

$r2 = flow_pack_dispatch('mflow', 'overview', [], [
    'remote_probe' => static fn(): array => ['ok' => false, 'fallback' => true, 'error' => 'connect refused'],
]);
ok(!empty($r2['ok']) && $r2['driver'] === 'native' && !empty($r2['degraded']) && $r2['provider'] === 'mflow-native', '远程驱动失败时自动无损降级回原生驱动并标记 degraded');
ok(str_contains((string)($r2['error'] ?? ''), '远程驱动降级'), '降级原因在 error 中可见');

PluginSystem::toggle_plugin('mflow-geo', false);
$st3 = flow_pack_driver_status('mflow');
ok($st3['active'] === 'native', '关闭插件后回到 Embedded Lite 原生');

$probeCalled2 = false;
$r3 = flow_pack_dispatch('mflow', 'ping', [], [
    'remote_probe' => static function () use (&$probeCalled2): array { $probeCalled2 = true; return ['ok' => true]; },
]);
ok(!$probeCalled2 && !empty($r3['ok']) && $r3['driver'] === 'native', '原生驱动时不触发远程探针');

$r4 = flow_pack_dispatch('mflow', 'capabilities');
ok(!empty($r4['ok']) && is_array($r4['data']['capabilities'] ?? null) && $r4['data']['capabilities'] !== [], '原生 capabilities 动作返回契约能力集');

// php-inproc：payflow remote 与 native 同实现
PluginSystem::toggle_plugin('payflow-commerce', true);
$stPay = flow_pack_driver_status('payflow');
ok($stPay['runtime'] === 'php-inproc' || $stPay['remote_runtime'] === 'php-inproc', 'PayFlow 契约声明 php-inproc 运行时');
$rPayLite = flow_pack_dispatch('payflow', 'ping', [], ['force_native' => true]);
ok(!empty($rPayLite['ok']) && $rPayLite['driver'] === 'native', 'force_native 强制走 PayFlow 原生驱动');
PluginSystem::toggle_plugin('payflow-commerce', false);

// ProDeck 为纯原生/远程可选
$stPro = flow_pack_driver_status('prodeck');
ok($stPro['active'] === 'native' && !empty($stPro['remote_optional']) && $stPro['remote_plugin_id'] === '', 'ProDeck 为独立工作台（无插件、远程可选，固定走原生）');
$rPro = flow_pack_dispatch('prodeck', 'overview');
ok(!empty($rPro['ok']) && $rPro['driver'] === 'native', 'ProDeck 原生 overview 可用');

// ── 4. 安装 / 升级 / 体检 ──
$i1 = flow_pack_install('mflow');
ok(!empty($i1['ok']) && $i1['status'] === 'installed' && $i1['version'] === '2.0.0', '安装内置 Flow 包 mflow 2.0.0');
$i2 = flow_pack_install('mflow');
ok(!empty($i2['ok']) && $i2['status'] === 'already_installed', '重复安装同版本返回 already_installed');
$state = flow_pack_state_read();
$state['packs']['mflow']['version'] = '1.9.0';
flow_pack_state_write($state);
$up = flow_pack_upgrade('mflow');
ok(!empty($up['ok']) && $up['status'] === 'upgraded' && $up['from'] === '1.9.0' && $up['to'] === '2.0.0' && !empty($up['breaking']), '旧版本状态经 upgrade 升至 Release Train 版本并标记 breaking');
$up2 = flow_pack_upgrade('mflow');
ok(!empty($up2['ok']) && $up2['status'] === 'up_to_date', '再次 upgrade 返回 up_to_date');
$state = flow_pack_state_read();
$state['packs']['mflow']['version'] = '9.0.0';
flow_pack_state_write($state);
$down = flow_pack_install('mflow');
ok(empty($down['ok']) && ($down['status'] ?? '') === 'downgrade_blocked', '拒绝降级安装（需 force）');
// 清理回正常状态
$state = flow_pack_state_read();
$state['packs']['mflow']['version'] = '2.0.0';
flow_pack_state_write($state);

// 自定义本地契约安装
$custom = flow_pack_contract('prodeck');
$custom['id'] = 'prodeck-ext';
$custom['name'] = 'ProDeck 扩展包';
$custom['latin'] = 'ProDeck Ext';
$customFile = $tmp . '/prodeck-ext.json';
file_put_contents($customFile, json_encode($custom, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
$ci = flow_pack_install($customFile);
ok(!empty($ci['ok']) && ($ci['status'] ?? '') === 'installed' && is_file(flow_pack_data_dir() . '/contracts/prodeck-ext.json'), '本地自定义契约可校验并安装到 data/flow-packs/contracts');
$c2 = flow_pack_contract('prodeck-ext');
ok(is_array($c2) && ($c2['id'] ?? '') === 'prodeck-ext', '安装后的自定义契约可被 flow_pack_contract 读取');
$stCustom = flow_pack_state_read();
$stCustom['packs']['prodeck-ext']['version'] = '0.9.0';
flow_pack_state_write($stCustom);
$upCustom = flow_pack_upgrade('prodeck-ext');
ok(!empty($upCustom['ok']) && $upCustom['status'] === 'upgraded' && $upCustom['from'] === '0.9.0' && $upCustom['to'] === '1.0.0', '自定义契约包可从 0.9.0 升级到 1.0.0');

$doc = flow_pack_doctor();
ok(!empty($doc['ok']), 'flow_pack_doctor 全量体检通过' . (empty($doc['ok']) ? '：' . implode('；', $doc['errors']) : ''));
$checkIds = array_column($doc['checks'], 'id');
ok(in_array('contracts', $checkIds, true) && in_array('frontend', $checkIds, true) && in_array('native:mflow', $checkIds, true) && in_array('cli', $checkIds, true), '体检包含契约 / 前端同步 / 各 Flow 原生探针 / CLI');
$matrix = flow_pack_matrix();
$shippedMatrix = array_column($matrix['packs'], 'valid', 'id');
ok(!empty($matrix['ok']) && count(array_intersect_key($shippedMatrix, array_flip(['mflow', 'websflow', 'inflow', 'userloop', 'payflow', 'learnflow', 'prodeck']))) === 7, 'flow_pack_matrix 通过且 7 个内置契约包全部合法（含已安装自定义包）');
ok(count($matrix['events']['items']) === 18, 'flow_pack_matrix 携带事件注册表');

// ── 5. 前端版本同步 ──
$fe = flow_pack_frontend_sync_check();
ok(!empty($fe['ok']) && $fe['schema_version'] === '1.0' && $fe['frontend_compat'] === '>=1.0 <2.0', 'flow_pack_frontend_sync_check 通过且暴露 schema_version/frontend_compat');
ok(count($fe['checks']) >= 12, '前端同步检查覆盖 Headless/矩阵/三个 kit/包版本/版本锁/站点设置');
$sc = site_config();
ok(($sc['schema_version'] ?? '') === '1.0' && ($sc['frontend_compat'] ?? '') === '>=1.0 <2.0', 'site_config() 暴露 schema_version / frontend_compat');
$hl = hl_site_payload();
ok(($hl['schema_version'] ?? '') === '1.0' && ($hl['frontend_compat'] ?? '') === '>=1.0 <2.0', 'Headless site payload 暴露 schema_version / frontend_compat');
ok(is_array($hl['contract'] ?? null) && count($hl['contract']['packs'] ?? []) === 7 && ($hl['contract']['core_api'] ?? '') !== '', 'Headless site payload 携带 Flow 公开契约清单（7 包）');
$pub = flow_pack_public_manifest();
ok(isset($pub['packs']['mflow']['drivers']), '公开契约清单含双驱动声明');

// ── 6. 零侵入定制版 ──
$scaffold = edition_scaffold('acme', [
    'name' => 'Acme 增长版',
    'version' => '1.2.0',
    'site_name' => 'Acme 增长台',
    'company_name' => 'Acme Inc.',
    'site_slogan' => '让增长自己转起来',
]);
ok(!empty($scaffold['ok']) && is_file($tmpEditions . '/acme/edition.json') && is_file($tmpEditions . '/acme/theme/theme.json'), 'edition_scaffold 生成零侵入骨架');
ok(empty(edition_scaffold('acme')['ok']), '重复创建同名定制版被拒');
ok(empty(edition_scaffold('Bad ID')['ok']), '非法定制版 ID 被拒');

// 写入菜单裁剪 + 私有插件 + 模板
$mf = $tmpEditions . '/acme/edition.json';
$manifest = json_decode((string)file_get_contents($mf), true);
$manifest['menu'] = ['hide' => ['flow-family', 'click-tracking'], 'rename' => ['settings' => '系统设置（Acme）']];
$manifest['plugins'] = ['acme-private'];
$manifest['templates'] = ['templates/landing.html'];
file_put_contents($mf, json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
file_put_contents($tmpEditions . '/acme/templates/landing.html', '<section>Acme</section>');
@mkdir($tmpEditions . '/acme/plugins/acme-private', 0755, true);
file_put_contents($tmpEditions . '/acme/plugins/acme-private/openflow-plugin.json', json_encode([
    'schema_version' => 3,
    'id' => 'acme-private',
    'name' => 'Acme 私有插件',
    'version' => '1.0.0',
    'runtime' => 'php-inproc',
    'provides' => ['mcp_tools'],
], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
$v = edition_validate('acme');
ok(!empty($v['ok']), '定制版校验通过（含菜单裁剪/私有插件/模板）' . (empty($v['ok']) ? '：' . implode('；', $v['errors']) : ''));

// 坏定制版
@mkdir($tmpEditions . '/broken', 0755, true);
file_put_contents($tmpEditions . '/broken/edition.json', json_encode(['schema_version' => '1.0', 'id' => 'wrong', 'name' => '', 'version' => 'x']));
$vb = edition_validate('broken');
ok(empty($vb['ok']) && count($vb['errors']) >= 3, '非法定制版被校验拦截');

$list = edition_list();
ok(count($list) === 2 && $list[0]['id'] === 'acme', 'edition_list 列出定制版');
ok(!empty($list[0]['valid']) && empty($list[0]['active']) && $list[0]['brand_fields'] >= 3, '定制版列表带品牌字段/校验/激活状态');

$build = edition_build('acme', ['out' => $tmpDist . '/acme-1.2.0']);
ok(!empty($build['ok']) && $build['version'] === '1.2.0' && $build['files'] >= 6, 'edition_build 输出构建产物');
$lockFile = $tmpDist . '/acme-1.2.0/.edition-build.json';
$lock = is_file($lockFile) ? json_decode((string)file_get_contents($lockFile), true) : [];
ok(is_array($lock) && !empty($lock['zero_intrusion']) && !empty($lock['compatible']) && ($lock['edition']['id'] ?? '') === 'acme', '构建 lock 清单记录零侵入/兼容性/定制版版本');
ok(is_array($lock['files'] ?? null) && count($lock['files']) === $build['files'] && !empty($lock['files'][0]['sha256']), 'lock 清单为每个文件记录 sha256');
ok(is_file($tmpDist . '/acme-1.2.0/plugins/acme-private/openflow-plugin.json') && is_file($tmpDist . '/acme-1.2.0/templates/landing.html'), '构建产物包含私有插件与预置模板');
$buildBad = edition_build('broken');
ok(empty($buildBad['ok']), '非法定制版无法构建');
$buildIn = edition_build('acme', ['out' => $tmpEditions . '/acme/out']);
ok(empty($buildIn['ok']), '构建输出不能落在定制版源目录内');

$act = edition_activate('acme');
ok(!empty($act['ok']) && edition_active_id() === 'acme', '激活定制版');
$overlay = edition_brand_overlay();
ok(($overlay['site_name'] ?? '') === 'Acme 增长台' && ($overlay['company_name'] ?? '') === 'Acme Inc.', '激活后品牌覆盖生效');
$sc2 = site_config();
ok(($sc2['site_name'] ?? '') === 'Acme 增长台', 'site_config() 读取定制版品牌覆盖');
ok(($sc2['schema_version'] ?? '') === '1.0', '品牌覆盖不破坏契约版本字段');

// settings.json 显式设置优先
json_update($tmpData . '/settings.json', static function (array $s): array {
    $s['site_name'] = '显式站点名';
    return $s;
});
$sc3 = site_config();
ok(($sc3['site_name'] ?? '') === '显式站点名', 'data/settings.json 显式设置优先于定制版品牌');
json_update($tmpData . '/settings.json', static function (array $s): array {
    unset($s['site_name']);
    return $s;
});

// 菜单裁剪
$tree = [
    [
        'area' => 'system',
        'label' => '系统',
        'groups' => [[
            'label' => '分组',
            'items' => [
                ['id' => 'flow-family', 'label' => 'Flow 家族与定制版', 'href' => '/flow-family'],
                ['id' => 'settings', 'label' => '系统设置', 'href' => '/settings'],
                ['id' => 'plugins', 'label' => '插件', 'href' => '/manage-plugins'],
            ],
        ]],
    ],
    ['area' => 'touch', 'label' => '触达', 'groups' => [['label' => 'G', 'items' => [['id' => 'content-hub', 'label' => '内容', 'href' => '/content-hub']]]]],
];
$trimmed = edition_overlay_nav($tree);
$sysItems = $trimmed[0]['groups'][0]['items'];
$ids = array_column($sysItems, 'id');
ok(!in_array('flow-family', $ids, true) && in_array('settings', $ids, true), '菜单裁剪隐藏 flow-family，保留其他项');
$labels = array_column($sysItems, 'label', 'id');
ok(($labels['settings'] ?? '') === '系统设置（Acme）', '菜单重命名生效');
ok(count($trimmed[1]['groups']) === 1 && count($trimmed[1]['groups'][0]['items']) === 1, '不相关菜单区域保持不变');

$deact = edition_deactivate();
ok(!empty($deact['ok']) && edition_active_id() === '', '停用定制版');
$sc4 = site_config();
ok(($sc4['site_name'] ?? '') !== 'Acme 增长台', '停用后恢复 Core 默认品牌');
ok(edition_overlay_nav($tree) === $tree, '停用后菜单裁剪失效');

// ── 7. dev 计划（本地全栈）──
$plan = of_dev_plan(['host' => '127.0.0.1', 'port' => '8091', 'sandbox' => $tmp . '/sandbox', 'profile' => 'mflow', 'watch' => true]);
ok(!empty($plan['ok']), 'of_dev_plan 生成有效本地全栈计划' . (empty($plan['ok']) ? '：' . implode('；', $plan['errors']) : ''));
ok(str_contains($plan['server_command'], 'php -S') && str_contains($plan['server_command'], '8091') && str_contains($plan['server_command'], 'OF_DATA_DIR='), 'server 命令带隔离 OF_DATA_DIR 与端口');
ok($plan['sandbox'] === $tmp . '/sandbox' && $plan['data_dir'] === $tmp . '/sandbox/data', '沙箱路径隔离仓库 data/');
ok(str_contains($plan['seed_command'], 'demo-data.php'), '计划包含演示数据预置命令');
ok(isset($plan['profiles']['mflow']) && $plan['profile'] === 'mflow' && str_contains($plan['docker_command'], '--profile'), '可选 Docker Compose profile（mflow）');
ok($plan['checks']['contracts_ok'] && $plan['checks']['frontend_ok'] && $plan['checks']['router'] && $plan['checks']['php'], 'dev 前置检查覆盖 PHP/router/契约/前端同步');
$badPlan = of_dev_plan(['profile' => 'no-such-flow']);
ok(empty($badPlan['ok']), '未知 Docker profile 被拒');
$badPlan2 = of_dev_plan(['with_docker' => true, 'profile' => '']);
ok(empty($badPlan2['ok']), '启用 docker 但未指定 profile 被拒');
$prep = of_dev_prepare($plan);
ok(!empty($prep['ok']) && is_dir($tmp . '/sandbox/data') && is_dir($tmp . '/sandbox/uploads') && is_file($tmp . '/sandbox/dev.json'), 'of_dev_prepare 创建隔离沙箱与 dev.json');
$parse = of_dev_parse_args(['--port=9000', '--with-docker', '--profile', 'inflow']);
ok(($parse['port'] ?? '') === '9000' && !empty($parse['with_docker']) && ($parse['profile'] ?? '') === 'inflow', 'of_dev_parse_args 解析 --k=v / --flag / --k v');

// ── 8. bin/of CLI ──
$cliEnv = [
    'OF_DATA_DIR' => $tmp . '/cli-data',
    'OF_UPLOAD_DIR' => $tmp . '/cli-data/uploads',
    'OF_EDITIONS_DIR' => $tmp . '/cli-editions',
    'OF_EDITION_DIST_DIR' => $tmp . '/cli-dist',
];
@mkdir($tmp . '/cli-data/uploads', 0755, true);
@mkdir($tmp . '/cli-editions', 0755, true);
@mkdir($tmp . '/cli-dist', 0755, true);
$doctor = cli_json('pack doctor --json', $cliEnv);
ok(is_array($doctor['json']) && !empty($doctor['json']['ok']) && count($doctor['json']['checks'] ?? []) >= 9, 'CLI: bin/of pack doctor --json 通过');
$devDry = cli_json('dev --dry-run --json --port=8123 --sandbox=' . escapeshellarg($tmp . '/cli-sandbox'), $cliEnv);
ok(is_array($devDry['json']) && !empty($devDry['json']['ok']) && !empty($devDry['json']['plan']['dry_run']) && ($devDry['json']['plan']['port'] ?? 0) === 8123, 'CLI: bin/of dev --dry-run --json 输出隔离全栈计划');
ok(str_contains((string)($devDry['json']['plan']['server_command'] ?? ''), 'php -S'), 'CLI: dev 计划包含 PHP Server 启动命令');
$devSb = $tmp . '/cli-sandbox';
$devPrep = cli_json('dev --no-serve --no-watch --json --sandbox=' . escapeshellarg($devSb), $cliEnv);
ok(is_array($devPrep['json']) && !empty($devPrep['json']['ok']) && !empty($devPrep['json']['seed']['ok']) && is_file($devSb . '/dev.json') && is_file($devSb . '/.seeded'), 'CLI: bin/of dev 一次性准备沙箱并预置演示数据（--no-serve）');
ok(is_dir($devSb . '/data/articles') && !is_file($tmp . '/cli-data/articles/index.json'), 'CLI: dev 演示数据只写入隔离沙箱，不污染外部数据目录');
$edCreate = cli_json('edition create cli-demo --name="CLI 定制版" --site-name="CLI 站" --json', $cliEnv);
ok(is_array($edCreate['json']) && !empty($edCreate['json']['ok']) && ($edCreate['json']['id'] ?? '') === 'cli-demo', 'CLI: bin/of edition create 创建定制版');
$edVal = cli_json('edition validate cli-demo --json', $cliEnv);
ok(is_array($edVal['json']) && !empty($edVal['json']['ok']), 'CLI: bin/of edition validate 通过');
$edBuild = cli_json('edition build cli-demo --json', $cliEnv);
ok(is_array($edBuild['json']) && !empty($edBuild['json']['ok']) && is_file((string)($edBuild['json']['manifest'] ?? '')), 'CLI: bin/of edition build 生成 lock 清单');
$edAct = cli_json('edition activate cli-demo --json', $cliEnv);
ok(is_array($edAct['json']) && !empty($edAct['json']['ok']), 'CLI: bin/of edition activate 激活');
$edDeact = cli_json('edition deactivate --json', $cliEnv);
ok(is_array($edDeact['json']) && !empty($edDeact['json']['ok']), 'CLI: bin/of edition deactivate 停用');
$packInst = cli_json('pack install learnflow --json', $cliEnv);
ok(is_array($packInst['json']) && !empty($packInst['json']['ok']) && ($packInst['json']['status'] ?? '') === 'installed', 'CLI: bin/of pack install learnflow');
$packList = cli_json('pack list --json', $cliEnv);
ok(is_array($packList['json']) && !empty($packList['json']['ok']) && count($packList['json']['packs'] ?? []) === 7, 'CLI: bin/of pack list --json 列出 7 个 Flow 包');
$packMatrix = cli_json('pack matrix --json', $cliEnv);
ok(is_array($packMatrix['json']) && !empty($packMatrix['json']['ok']) && (int)($packMatrix['json']['summary']['valid'] ?? 0) === 7, 'CLI: bin/of pack matrix --json 通过');

// ── 9. 后台交互页 ──
$pageFile = $root . '/admin/flow-family.php';
$pageSrc = (string)@file_get_contents($pageFile);
ok($pageSrc !== '', 'admin/flow-family.php 存在');
ok(!preg_match('/\bconfirm\s*\(/', $pageSrc) && !preg_match('/\balert\s*\(/', $pageSrc), '后台页不使用原生 confirm()/alert()（统一 toast + data-confirm）');
ok(substr_count($pageSrc, 'csrf_field()') >= 8 && str_contains($pageSrc, 'csrf_verify()'), '全部 POST 动作带 CSRF 校验与 csrf_field');
ok(str_contains($pageSrc, "tab === 'packs'") && str_contains($pageSrc, "tab === 'editions'") && str_contains($pageSrc, "tab === 'dev'") && str_contains($pageSrc, "tab === 'contracts'"), '页面包含 packs / editions / dev / contracts 四个交互分区');
ok(str_contains($pageSrc, 'pack_driver') && str_contains($pageSrc, 'edition_build') && str_contains($pageSrc, 'dev_seed') && str_contains($pageSrc, 'validate_contracts'), '页面提供驱动切换 / 定制版构建 / 沙箱预置 / 契约校验动作');
$navSrc = (string)@file_get_contents($root . '/includes/admin-nav.php');
ok(str_contains($navSrc, "'flow-family'") && str_contains($navSrc, 'edition_overlay_nav'), '后台导航登记 flow-family 并接入定制版菜单裁剪');
$settingsSrc = (string)@file_get_contents($root . '/admin/settings.php');
ok(str_contains($settingsSrc, 'schema_version') && str_contains($settingsSrc, 'frontend_compat'), '系统设置页展示 schema_version / frontend_compat');

// 清理
rrmdir($tmp);
@unlink(sys_get_temp_dir() . '/of_v4_' . 'never');

echo "\n" . str_repeat('─', 46) . "\n";
echo $fail === 0 ? "全部通过：{$pass} 项\n" : "通过 {$pass} 项，失败 {$fail} 项\n";
exit($fail === 0 ? 0 : 1);
