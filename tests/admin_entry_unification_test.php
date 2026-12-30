<?php
declare(strict_types=1);
/**
 * 后台顶级入口基础交互统一契约测试
 *
 * 验证：
 *   1. 统一页内页签组件 admin_tab_nav()：.of-flow-tabs / .of-flow-tab、.on + aria-current、转义与 extra 插槽；
 *   2. 顶级工作台页内导航全部走统一组件，不再保留私有 .hub-tabs / .seo-tabs / CRM 自定义 .tabs；
 *   3. 嵌套中心页的二级页签使用 of-flow-tabs-sub 降级层级（content-hub 的 MFlow / 内容库 / SEO 视图）；
 *   4. admin_nav_locate() 能把 ?tab=/?view= 定位到正确导航子项（含历史别名）；
 *   5. landing-pages 兼容 ?tab= 别名；automation 隐藏工具在激活时展开并高亮当前项。
 *
 *   php tests/admin_entry_unification_test.php
 */

$root = dirname(__DIR__);
$tmpDir = sys_get_temp_dir() . '/of_admin_entry_unification_' . uniqid();
@mkdir($tmpDir . '/db', 0755, true);
putenv('OF_DATA_DIR=' . $tmpDir);
putenv('OF_UPLOAD_DIR=' . $tmpDir . '/uploads');
$_SERVER['HTTP_HOST'] = 'localhost';
$_SERVER['REQUEST_URI'] = '/content-hub';
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['SCRIPT_FILENAME'] = $root . '/admin/content-hub.php';

ob_start();
require_once $root . '/admin/config.php';
require_once $root . '/includes/admin-nav.php';
ob_end_clean();
$_SESSION['admin_role'] = 'admin';

$pass = 0;
$fail = 0;
function ok(bool $cond, string $label): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  [PASS] {$label}\n"; }
    else { $fail++; echo "  [FAIL] {$label}\n"; }
}

echo "\n── 1. admin_tab_nav() 统一页签组件 ──\n";
$html = admin_tab_nav([
    ['label' => '第一页', 'href' => '/x?tab=a', 'on' => true],
    ['label' => 'A & B', 'href' => '/x?tab=b&y=1'],
], ['id' => 'demoTabs', 'provider' => 'demo-provider', 'aria' => '演示页签', 'class' => 'of-flow-tabs-sub', 'extra' => '<span class="demo-extra"></span>']);
ok(str_contains($html, 'class="of-flow-tabs of-flow-tabs-sub"'), '支持基础 class 与二级页签 class 叠加');
ok(str_contains($html, 'id="demoTabs"') && str_contains($html, 'data-provider="demo-provider"') && str_contains($html, 'aria-label="演示页签"'), '支持 id / data-provider / aria-label');
ok(str_contains($html, 'class="of-flow-tab on" href="/x?tab=a" aria-current="page"'), '当前页签带 .on 与 aria-current="page"');
ok(str_contains($html, '>A &amp; B</a>'), '页签文案默认 HTML 转义');
ok(str_contains($html, 'href="/x?tab=b&amp;y=1"'), '页签链接默认 HTML 转义');
ok(str_contains($html, '<span class="demo-extra"></span></nav>'), 'extra 插槽渲染在 nav 末尾');

echo "\n── 2. 顶级工作台统一使用 admin_tab_nav() ──\n";
$pages = ['content-hub', 'landing-pages', 'insights', 'automation', 'ecoflow', 'command', 'commerce', 'courses', 'crm', 'seo-center'];
foreach ($pages as $p) {
    $src = (string)file_get_contents($root . "/admin/{$p}.php");
    ok(str_contains($src, 'admin_tab_nav('), "admin/{$p}.php 使用统一页签组件 admin_tab_nav()");
}
$hubSrc = (string)file_get_contents($root . '/admin/content-hub.php');
$crmSrc = (string)file_get_contents($root . '/admin/crm.php');
$seoSrc = (string)file_get_contents($root . '/admin/seo-center.php');
ok(!preg_match('/class="hub-tabs?"/', $hubSrc), 'content-hub 不再使用私有 .hub-tabs 组件');
ok(!str_contains($crmSrc, 'class="tabs"'), 'CRM 不再使用旧版 .tabs 组件');
ok(!preg_match('/class="seo-tabs?"/', $seoSrc), 'SEO 中心不再使用私有 .seo-tabs 组件');

echo "\n── 3. 二级页签层级与视觉降级 ──\n";
$css = (string)file_get_contents($root . '/assets/admin-ui.css');
ok(str_contains($css, '.of-flow-tabs-sub'), 'admin-ui.css 定义二级页签 .of-flow-tabs-sub');
$mflowSrc = (string)file_get_contents($root . '/lib/MFlowWorkspace.php');
ok(str_contains($mflowSrc, "of-flow-tabs-sub") && str_contains($mflowSrc, '$embedded'), 'MFlow 嵌入 content-hub 时页签自动降级为二级页签');
ok(substr_count($hubSrc, "'class' => 'of-flow-tabs-sub'") === 2, 'content-hub 的历史内容库 / SEO 子视图统一为二级页签');

echo "\n── 4. admin_nav_locate() 页签定位与历史别名 ──\n";
$cases = [
    ['content-hub', 'tab=mflow', 'content-hub'],
    ['content-hub', 'tab=articles', 'content-library'],
    ['content-hub', 'tab=calendar', 'content-calendar'],
    ['content-hub', 'tab=structure', 'content-structure'],
    ['content-hub', 'tab=assets', 'dam'],
    ['content-hub', 'tab=seo', 'seo-center'],
    ['content-hub', 'tab=io', 'ingest'],
    ['landing-pages', 'tab=studio', 'landing-pages'],
    ['landing-pages', 'tab=synced', 'websflow-h5'],
    ['landing-pages', 'tab=site', 'pages'],
    ['landing-pages', 'view=studio', 'landing-pages'],
    ['landing-pages', 'view=synced', 'websflow-h5'],
    ['landing-pages', 'tab=conversion', 'pages'],
    ['landing-pages', 'view=site', 'pages'],
    ['landing-pages', 'view=ab', 'websflow-ab'],
    ['landing-pages', 'tab=aggregate', 'pages'],
    ['landing-pages', 'view=aggregate', 'pages'],
    ['insights', 'tab=glance', 'insights'],
    ['insights', 'tab=insight', 'analytics'],
    ['insights', 'tab=cdp', 'analytics'],
    ['insights', 'tab=reports', 'inflow-reports'],
    ['insights', 'tab=tracking', 'tracking'],
    ['automation', 'tab=flows', 'automation-flows'],
    ['automation', 'tab=channels', 'automation-channels'],
    ['automation', 'tab=omnichannel', 'automation-channels'],
    ['automation', 'tab=scoring', 'automation'],
    ['ecoflow', 'tab=overview', 'ecoflow'],
    ['ecoflow', 'tab=ecosystem', 'ecoflow-eco'],
    ['ecoflow', 'tab=payflow', 'commerce'],
    ['ecoflow', 'tab=learnflow', 'courses'],
    ['ecoflow', 'tab=crm', 'crm'],
    ['command', 'tab=goal', 'command'],
    ['command', 'tab=campaigns', 'command'],
    ['command', 'tab=decisions', 'command'],
    ['commerce', 'tab=finance', 'commerce'],
    ['courses', 'tab=camps', 'courses'],
    ['crm', 'tab=raw', 'crm'],
];
$bad = [];
foreach ($cases as [$script, $qs, $want]) {
    parse_str($qs, $_GET);
    $got = (string)(admin_nav_locate('', $script)['sub'] ?? '');
    if ($got !== $want) $bad[] = "{$script}?{$qs} => {$got} (want {$want})";
}
$_GET = [];
ok($bad === [], '顶级工作台 ' . count($cases) . ' 组 tab/view 定位全部正确' . ($bad ? '：' . implode('；', array_slice($bad, 0, 4)) : ''));

echo "\n── 5. 入口兼容与隐藏工具可见性 ──\n";
$lpSrc = (string)file_get_contents($root . '/admin/landing-pages.php');
ok(str_contains($lpSrc, "\$_GET['tab'] ?? \$_GET['view'] ?? \$_GET['sub']"), 'landing-pages 以 ?tab= 为规范参数，同时兼容历史 ?view= / ?sub=');
$auSrc = (string)file_get_contents($root . '/admin/automation.php');
ok(str_contains($auSrc, '$auMoreActive') && str_contains($auSrc, "? ' open' : ''"), 'automation 处于隐藏工具页签时自动展开「更多工具」');
ok(str_contains($auSrc, "class=\"on\" aria-current=\"page\""), 'automation「更多工具」内当前项高亮');
ok(str_contains($auSrc, '.ulc-more.on summary'), 'automation 隐藏工具激活时「更多工具」触发器高亮');

// 清理临时目录
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmpDir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
foreach ($it as $f) {
    $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
}
@rmdir($tmpDir);

echo "\n结果：{$pass} 通过，{$fail} 失败\n";
exit($fail === 0 ? 0 : 1);
