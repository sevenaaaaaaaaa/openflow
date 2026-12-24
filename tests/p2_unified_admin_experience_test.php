<?php
declare(strict_types=1);
/**
 * P2 · 彻底统一后台工作体验契约测试
 *
 * 验证：
 *   1. 六大已融合家族引擎全部声明 merged_into、登记 ADMIN_NAV_ALIAS 与 admin_nav_merged_workbenches()，不再在侧栏「扩展能力」重复暴露；
 *   2. 统一交易中心（/commerce）原生内嵌 PayFlowWorkspace 全部 7 个日常经营页签（财务/订单/异常/订阅/优惠券/佣金/发货）+ 数字商品，日常链接零跳转 /plugin-admin/*；
 *   3. orders.php / subscription.php / project-profiles.php 不再把日常经营跳往 /plugin-admin/*；
 *   4. /plugin-admin/{id} 统一进入「模块配置与诊断」模式（默认打开 config/agent-api/readiness，并展示前往原生工作台引导条）。
 */

$tmpDir = sys_get_temp_dir() . '/of_p2_admin_' . uniqid();
@mkdir($tmpDir . '/db', 0755, true);
@mkdir($tmpDir . '/members', 0755, true);
file_put_contents($tmpDir . '/plugins.json', json_encode([
    'enabled' => [
        'mflow-geo'         => true,
        'websflow-builder'  => true,
        'learnflow-academy' => true,
        'insight-flow'      => true,
        'userloop-engine'   => true,
        'payflow-commerce'  => true,
    ],
], JSON_UNESCAPED_UNICODE));

putenv('OF_DATA_DIR=' . $tmpDir);
putenv('OF_UPLOAD_DIR=' . $tmpDir . '/uploads');
$_SERVER['HTTP_HOST'] = 'localhost';
$_SERVER['REQUEST_URI'] = '/commerce';
$_SERVER['REQUEST_METHOD'] = 'GET';

require_once __DIR__ . '/../admin/config.php';
require_once __DIR__ . '/../includes/admin-nav.php';
require_once __DIR__ . '/../lib/PayFlowWorkspace.php';

$pass = 0;
$fail = 0;
function p2_ok(bool $cond, string $msg): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  ✓ {$msg}\n"; }
    else { $fail++; echo "  ✗ FAIL: {$msg}\n"; }
}

echo "P2 · 后台统一工作体验契约测试\n\n";

$root = dirname(__DIR__);
$six = [
    'mflow-geo'         => ['workspace' => 'lib/MFlowWorkspace.php',     'alias' => 'content-hub',   'default_cfg' => 'agent-api'],
    'websflow-builder'  => ['workspace' => 'lib/WebsFlowWorkspace.php',  'alias' => 'landing-pages', 'default_cfg' => 'config'],
    'learnflow-academy' => ['workspace' => 'lib/LearnFlowWorkspace.php', 'alias' => 'courses',       'default_cfg' => 'config'],
    'insight-flow'      => ['workspace' => 'lib/InFlowWorkspace.php',    'alias' => 'insights',      'default_cfg' => 'config'],
    'userloop-engine'   => ['workspace' => 'lib/UserLoopWorkspace.php',  'alias' => 'automation',    'default_cfg' => 'config'],
    'payflow-commerce'  => ['workspace' => 'lib/PayFlowWorkspace.php',   'alias' => 'commerce',      'default_cfg' => 'readiness'],
];

echo "── 1. 六大引擎原生融合声明与侧栏去重 ──\n";
$mergedWbs = admin_nav_merged_workbenches();
foreach ($six as $pid => $meta) {
    p2_ok(is_file($root . '/' . $meta['workspace']), "{$pid} 已抽离复用工作台 {$meta['workspace']}");
    p2_ok((ADMIN_NAV_ALIAS['plugin-' . $pid] ?? '') === $meta['alias'], "ADMIN_NAV_ALIAS['plugin-{$pid}'] → {$meta['alias']}");
    p2_ok(isset($mergedWbs[$pid]) && str_starts_with($mergedWbs[$pid]['url'], '/'), "admin_nav_merged_workbenches() 包含 {$pid} 原生入口");
}

// 侧栏「扩展能力」过滤后不再重复出现六大已融合引擎
$leakedMenus = [];
foreach (['touch', 'insight', 'personalize', 'sales'] as $area) {
    foreach (PluginSystem::get_admin_menus_for_area($area) as $m) {
        if (isset($six[$m['id']]) && empty($m['merged_into'])) {
            $leakedMenus[] = $m['id'];
        }
    }
}
p2_ok(empty($leakedMenus), '六大已融合引擎全部设置 merged_into，侧栏扩展能力零重复');

echo "\n── 2. 原生业务页面不再跳出到 /plugin-admin/* ──\n";
$ordersSrc = (string)file_get_contents($root . '/admin/orders.php');
$subSrc = (string)file_get_contents($root . '/admin/subscription.php');
$projSrc = (string)file_get_contents($root . '/admin/project-profiles.php');
$commSrc = (string)file_get_contents($root . '/admin/commerce.php');

p2_ok(!str_contains($ordersSrc, '/plugin-admin/'), 'admin/orders.php 零日常 /plugin-admin/ 跳转');
p2_ok(!str_contains($subSrc, '/plugin-admin/'), 'admin/subscription.php 零日常 /plugin-admin/ 跳转');
p2_ok(!str_contains($projSrc, '/plugin-admin/'), 'admin/project-profiles.php 零日常 /plugin-admin/ 跳转');
p2_ok(str_contains($commSrc, 'payflow_render_workspace') && str_contains($commSrc, "'mode'        => 'business'"), 'admin/commerce.php 原生内嵌 PayFlowWorkspace 统一交易中心');
p2_ok(substr_count($commSrc, '/plugin-admin/payflow-commerce') === 1, 'admin/commerce.php 仅保留顶栏 1 个「通道密钥与验收」配置入口，无日常业务跳转');

echo "\n── 3. PayFlowWorkspace 业务模式 vs 插件配置模式渲染核验 ──\n";
foreach (['finance', 'orders', 'exceptions', 'subscriptions', 'coupons', 'commissions', 'deliveries'] as $btab) {
    ob_start();
    payflow_render_workspace([
        'base_url'    => '/commerce',
        'tab_param'   => 'tab',
        'tab'         => $btab,
        'mode'        => 'business',
        'embedded'    => true,
        'render_tabs' => false,
        'render_kpis' => false,
    ]);
    $html = (string)ob_get_clean();
    p2_ok($html !== '' && !str_contains($html, '/plugin-admin/'), "PayFlowWorkspace business/{$btab} 渲染正常且无 /plugin-admin/ 链接泄漏");
}

ob_start();
payflow_render_workspace([
    'base_url'    => '/plugin-admin/payflow-commerce',
    'tab_param'   => 'tab',
    'mode'        => 'config',
    'embedded'    => false,
    'render_tabs' => true,
    'render_kpis' => false,
]);
$cfgHtml = (string)ob_get_clean();
p2_ok(str_contains($cfgHtml, '上线验收自检') && str_contains($cfgHtml, '打开统一交易中心') && !str_contains($cfgHtml, '?tab=finance'),
    'PayFlow 插件配置页默认进入上线验收自检，仅展示配置/联调/验收页签并引导前往 /commerce');

echo "\n── 4. 插件宿主页与插件中心边界核验 ──\n";
$pluginPageSrc = (string)file_get_contents($root . '/admin/plugin-page.php');
$pluginsSrc = (string)file_get_contents($root . '/admin/plugins.php');
p2_ok(str_contains($pluginPageSrc, 'admin_nav_merged_workbenches') && str_contains($pluginPageSrc, '打开原生工作台'),
    'admin/plugin-page.php 为六大已融合插件统一展示「模块配置与诊断」引导条');
p2_ok(str_contains($pluginsSrc, '打开工作台') && str_contains($pluginsSrc, '配置与诊断'),
    'admin/plugins.php 清晰区分「打开工作台」（原生 TIPS）与「配置与诊断」（/plugin-admin/*）');

foreach (['mflow-geo', 'websflow-builder', 'learnflow-academy', 'insight-flow', 'userloop-engine'] as $pid) {
    $psrc = (string)file_get_contents($root . '/plugins/' . $pid . '/plugin.php');
    $want = $six[$pid]['default_cfg'];
    p2_ok(str_contains($psrc, "'{$want}'"), "{$pid} 插件配置页默认落点为 {$want}");
}

// 清理临时目录
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmpDir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
foreach ($it as $f) {
    $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
}
@rmdir($tmpDir);

echo "\n结果：{$pass} 通过，{$fail} 失败\n";
exit($fail === 0 ? 0 : 1);
