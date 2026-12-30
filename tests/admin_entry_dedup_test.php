<?php
declare(strict_types=1);
/**
 * Phase 1 冗余入口清理（P1-1 ~ P1-5）契约测试
 *
 *   php tests/admin_entry_dedup_test.php
 *
 * 覆盖：
 *   P1-1 EcoFlow 只保留 overview / ecosystem，旧 payflow/learnflow/crm GET 302；
 *   P1-2 PayFlow 旧页面收口到 /commerce 唯一 tab 栏（GET 302，POST 原页可用，侧栏仅一个入口）；
 *   P1-3 WebsFlow / landing-pages 6 个主标签（conversion 并入 site，aggregate 仅保留兼容视图），保存不再跳回 aggregate；
 *   P1-4 内容日历工作台嵌入 content-hub，SEO 中心 8 个子页并入 content-hub?tab=seo&sub=...；
 *   P1-5 Studio / Command / UserLoop 重复入口收敛。
 */

$root = dirname(__DIR__);
$tmpDir = sys_get_temp_dir() . '/of_admin_entry_dedup_' . uniqid();
@mkdir($tmpDir . '/db', 0755, true);
putenv('OF_DATA_DIR=' . $tmpDir);
putenv('OF_UPLOAD_DIR=' . $tmpDir . '/uploads');
$_SERVER['HTTP_HOST'] = 'localhost';
$_SERVER['REQUEST_URI'] = '/commerce';
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['SCRIPT_FILENAME'] = $root . '/admin/commerce.php';

ob_start();
require_once $root . '/admin/config.php';
require_once $root . '/includes/admin-nav.php';
ob_end_clean();
$_SESSION['admin_role'] = 'admin';

$pass = 0;
$fail = 0;
function dedup_ok(bool $cond, string $label): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  [PASS] {$label}\n"; }
    else { $fail++; echo "  [FAIL] {$label}\n"; }
}

function dedup_section(string $src, string $from, string $to): string {
    $a = strpos($src, $from);
    if ($a === false) return '';
    $b = strpos($src, $to, $a + strlen($from));
    return $b === false ? '' : substr($src, $a, $b - $a);
}

/** 取导航树里某条目（按 item id） */
function dedup_nav_item(string $itemId): ?array {
    foreach (admin_nav_tree() as $area) {
        foreach ($area['groups'] as $g) {
            foreach ($g['items'] as $it) {
                if (($it['id'] ?? '') === $itemId) return $it;
            }
        }
    }
    return null;
}

echo "\n── P1-1 EcoFlow：只留总览与插件生态 ──\n";
$eco = (string)file_get_contents($root . '/admin/ecoflow.php');
dedup_ok(str_contains($eco, "\$legacyEcoflowTabs = [")
    && str_contains($eco, "'payflow'   => '/commerce'")
    && str_contains($eco, "'learnflow' => '/manage-courses'")
    && str_contains($eco, "'crm'       => '/crm'")
    && str_contains($eco, "header('Location: ' . \$legacyEcoflowTabs[\$tab], true, 302)"),
    'EcoFlow 旧 payflow / learnflow / crm 页签 GET 302 到对应业务入口');
dedup_ok(str_contains($eco, "if (!in_array(\$tab, ['overview', 'ecosystem'], true))")
    && !str_contains($eco, "elseif (\$tab === 'payflow')")
    && !str_contains($eco, "elseif (\$tab === 'learnflow')")
    && !str_contains($eco, "elseif (\$tab === 'crm')"),
    'EcoFlow 已移除三个业务目录分支，仅保留 overview / ecosystem');
$ecoNav = dedup_section($eco, "echo admin_tab_nav(", "]) ?>");
$ecoTabBlock = dedup_section($eco, "<?= admin_tab_nav([", "]) ?>");
dedup_ok(substr_count($ecoTabBlock, "'href' => '/ecoflow?tab=") === 2
    && substr_count($eco, 'class="kpi"') >= 4,
    'EcoFlow 主标签只有 2 项，四大支柱 KPI 卡片保留');

echo "\n── P1-2 PayFlow：/commerce 单一工作台 ──\n";
$navSrc = (string)file_get_contents($root . '/includes/admin-nav.php');
$payItem = dedup_nav_item('commerce');
$paySubs = $payItem['subs'] ?? [];
dedup_ok(count($paySubs) === 1 && ($paySubs[0]['id'] ?? '') === 'commerce' && ($paySubs[0]['href'] ?? '') === '/commerce',
    '侧栏 PayFlow 只剩「统一交易中心」一个子入口');
dedup_ok(admin_nav_cluster_bar('', 'commerce') === '', '统一交易中心不再渲染重复的 .of-ctabs 簇内导航条');
$legacyMap = [
    'orders' => 'commerce', 'refunds' => 'commerce', 'mall' => 'commerce', 'catalog' => 'commerce',
    'coupons' => 'commerce', 'shop-settings' => 'commerce', 'payment-settings' => 'commerce',
    'membership' => 'commerce', 'subscription' => 'commerce', 'distribution' => 'commerce',
    'commission' => 'commerce', 'api-affiliate' => 'commerce', 'ecom-reports' => 'commerce',
];
$badAlias = [];
foreach ($legacyMap as $old => $want) {
    if ((ADMIN_NAV_ALIAS[$old] ?? '') !== $want) $badAlias[] = $old;
    $loc = admin_nav_locate('', $old);
    if (($loc['sub'] ?? '') !== $want) $badAlias[] = $old . '(locate)';
}
dedup_ok($badAlias === [], '旧 PayFlow 页面/别名统一指向 commerce 导航项' . ($badAlias ? '：' . implode(', ', $badAlias) : ''));

$comm = (string)file_get_contents($root . '/admin/commerce.php');
foreach (['/commerce?tab=orders', '/commerce?tab=mall', '/commerce?tab=membership', '/commerce?tab=commissions', '/commerce?tab=reports'] as $u) {
    dedup_ok(str_contains($comm, "'href' => '{$u}'"), "统一交易中心页签包含 {$u}");
}
foreach (['orders.php', 'mall.php', 'membership.php', 'distribution.php', 'ecom-reports.php'] as $f) {
    dedup_ok(str_contains($comm, "include __DIR__ . '/{$f}'"), "统一交易中心内嵌旧页面 {$f}");
}
dedup_ok(substr_count($comm, '/plugin-admin/payflow-commerce') === 1, 'commerce.php 仅保留 1 个 PayFlow 配置入口');
dedup_ok(str_contains($comm, "define('OF_EMBED', 1);") && strpos($comm, "define('OF_EMBED', 1);") < strpos($comm, "admin_header('统一交易中心')"),
    'commerce.php 在输出外壳前定义 OF_EMBED，内嵌旧页面跳过外壳与 GET 重定向');
$oldPages = [
    'orders.php' => ['tab=orders', 'shop-settings'],
    'mall.php' => ['mtab', 'mall'],
    'membership.php' => ['mbtab', 'membership'],
    'distribution.php' => ['dtab', 'commissions'],
    'ecom-reports.php' => ['reports', 'reports'],
];
foreach ($oldPages as $f => [$inner, $needle]) {
    $src = (string)file_get_contents($root . '/admin/' . $f);
    dedup_ok(str_contains($src, "if (!defined('OF_EMBED') && (\$_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET')")
        && str_contains($src, "header('Location: /commerce?' . http_build_query(")
        && str_contains($src, $inner) && str_contains($src, $needle)
        && str_contains($src, "if (!defined('OF_EMBED')) admin_header(")
        && str_contains($src, "<?php if (!defined('OF_EMBED')): ?>"),
        "{$f}：GET 302 到 /commerce（保留参数）、POST 原页可用、已加 OF_EMBED 守卫");
}
$ordSrc = (string)file_get_contents($root . '/admin/orders.php');
dedup_ok(str_contains($ordSrc, "\$error = \$r['error']") && !str_contains($ordSrc, '/plugin-admin/'),
    'orders.php 保留退款失败提示与零 /plugin-admin/ 跳转');

echo "\n── P1-3 WebsFlow / landing-pages：6 个主标签 ──\n";
$lp = (string)file_get_contents($root . '/admin/landing-pages.php');
dedup_ok(str_contains($lp, "\$defaultView = isset(\$_GET['edit']) ? 'aggregate' : 'studio';")
    && !str_contains(dedup_section($lp, '$defaultView =', "\n"), "\$_POST['save']"),
    'landing-pages 默认视图只由 ?edit 决定，保存后不再跳回 aggregate');
$lpTabs = dedup_section($lp, '<?= admin_tab_nav([', "], ['provider' => 'websflow-builder'");
dedup_ok(substr_count($lpTabs, "'href' => '/landing-pages?tab=") === 6
    && !str_contains($lpTabs, 'tab=conversion')
    && !str_contains($lpTabs, 'tab=aggregate'),
    'landing-pages 主标签为 6 个（studio/templates/synced/site/ab/config），统一使用 ?tab=，不含 conversion / aggregate');
dedup_ok(str_contains($lp, "if (\$view === 'site' || \$view === 'conversion')")
    && str_contains($lp, '<div id="conversion"')
    && str_contains($lp, 'href="/landing-pages?tab=aggregate"'),
    'conversion 合并进 site（保留 ?view=conversion 与 #conversion 锚点），旧聚合页从 site 卡片可达');
$hero = dedup_section($lp, "'title' => '魔块 WebsFlow'", '<?= admin_tab_nav');
dedup_ok(str_contains($hero, '＋ 新建落地页') && str_contains($hero, '/landing-pages?tab=templates')
    && !str_contains($hero, 'href="/conversion"') && !str_contains($hero, '/pages?page=index'),
    'hero 移除重复的 /conversion 与 /pages?page=index 入口，改为「新建落地页」');
$landItem = null;
foreach (admin_nav_tree() as $area) foreach ($area['groups'] as $g) foreach ($g['items'] as $it) {
    if (($it['label'] ?? '') === '魔块 WebsFlow') $landItem = $it;
}
$landSubIds = array_column($landItem['subs'] ?? [], 'id');
dedup_ok($landSubIds === ['landing-pages', 'websflow-h5', 'pages', 'websflow-ab'],
    'WebsFlow 侧栏收敛为 studio / synced / site(含 conversion) / ab 四项');
foreach ([['tab=conversion', 'pages'], ['view=conversion', 'pages'], ['view=site', 'pages'], ['view=aggregate', 'pages']] as [$qs, $want]) {
    parse_str($qs, $_GET);
    dedup_ok((string)(admin_nav_locate('', 'landing-pages')['sub'] ?? '') === $want, "landing-pages?{$qs} 定位高亮 {$want}");
}
$_GET = [];

echo "\n── P1-4 内容日历工作台与 SEO 中心收口 ──\n";
$hub = (string)file_get_contents($root . '/admin/content-hub.php');
$calBranch = dedup_section($hub, "elseif (\$tab === 'calendar')", "elseif (\$tab === 'structure')");
dedup_ok(str_contains($calBranch, "include __DIR__ . '/content-calendar.php'")
    && !str_contains($calBranch, 'mf-hub-card')
    && !str_contains($calBranch, '内容日历与生产矩阵'),
    'content-hub?tab=calendar 直接嵌入真实内容日历工作台，移除 10 张目录卡片');
foreach (['/create', '/trend-radar', '/product-scout', '/tasks', '/publish', '/channels'] as $u) {
    dedup_ok(str_contains($calBranch, "['{$u}'"), "日历顶部工具栏包含 {$u}");
}
$calSrc = (string)file_get_contents($root . '/admin/content-calendar.php');
dedup_ok(str_contains($calSrc, "if (!defined('OF_EMBED')) admin_header('内容日历');")
    && str_contains($calSrc, "<?php if (!defined('OF_EMBED')): ?>")
    && str_contains($calSrc, "if (!defined('OF_EMBED')) admin_footer();"),
    'content-calendar.php 具备三处 OF_EMBED 守卫（可独立访问也可被嵌入）');

require_once $root . '/lib/MFlowSeoSignals.php';
$seoSubs = mflow_seo_subs();
$wantSeoSubs = ['tools', 'center', 'audit', 'batch', 'console', 'structured', 'images', 'redirects', 'bots', 'reports', 'feed', 'verify'];
dedup_ok(array_keys($seoSubs) === $wantSeoSubs, 'SEO 子视图 = 工具总览 + 原 SEO 中心 8 个子页 + 环比/情报/验证');
dedup_ok(mflow_seo_center_sub_for_tab('pages') === 'center'
    && mflow_seo_center_sub_for_tab('tools') === 'audit'
    && mflow_seo_center_tab_for_sub('audit') === 'tools'
    && mflow_seo_center_tab_for_sub('redirects') === 'redirects'
    && mflow_seo_center_sub_for_tab('redirects') === 'redirects',
    'SEO 中心 tab ↔ content-hub sub 映射正确');
$seoSection = dedup_section($hub, "elseif (\$tab === 'seo'):", "elseif (\$tab === 'io'):");
dedup_ok(str_contains($hub, 'seo_center_tabs()')
    && str_contains($seoSection, '$seoCenterAllowed')
    && str_contains($seoSection, 'mflow_seo_center_tab_for_sub')
    && str_contains($seoSection, 'include $seoChildFile')
    && !str_contains($seoSection, "'/seo-center'"),
    'content-hub?tab=seo 直接承载 SEO 中心子页并移除重复 /seo-center 卡片');
foreach (['/geo', '/sentiment', '/manage-survey', '/manage-nps'] as $keep) {
    dedup_ok(str_contains($seoSection, "'{$keep}'"), "SEO 工具总览仍保留 {$keep} 卡片");
}
$seoCenter = (string)file_get_contents($root . '/admin/seo-center.php');
dedup_ok(str_contains($seoCenter, "if (!defined('OF_EMBED') && (\$_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET')")
    && str_contains($seoCenter, "header('Location: /content-hub?'")
    && str_contains($seoCenter, 'mflow_seo_center_sub_for_tab')
    && str_contains($seoCenter, '__seo_center_tabs_only'),
    'seo-center 旧 GET 入口 302 到 content-hub，并支持仅导出 tab 定义');
$sd = (string)file_get_contents($root . '/admin/structured-data.php');
dedup_ok(str_contains($sd, 'of_hub_url') && !str_contains($sd, "location.href='?type="),
    '结构化数据页的相对筛选链接已改为 of_hub_url（嵌入不丢 tab/sub）');
$mf = (string)file_get_contents($root . '/lib/MFlowWorkspace.php');
dedup_ok(str_contains($mf, 'MFlow 选题排期') && !str_contains($mf, '发布排期日历（拖拽）'),
    'MFlow mftab=calendar 更名为「MFlow 选题排期」，与内容日历区分');
dedup_ok(substr_count($hub, "'class' => 'of-flow-tabs-sub'") === 2, 'content-hub 仍只保留 2 处二级页签组件');

echo "\n── P1-5 Studio / Command / UserLoop 去重 ──\n";
$studio = (string)file_get_contents($root . '/admin/studio.php');
dedup_ok(substr_count($studio, 'onclick="window.ofOpenAgentConnect') === 1 && !str_contains($studio, '1-Click 接入配置'),
    'Studio 只保留 hero 一处「连接本地 Agent」，MCP 状态条不再重复接入按钮');
$cmd = (string)file_get_contents($root . '/admin/command.php');
$cmdHero = dedup_section($cmd, "'title' => '🎯 OpenFlow 增长指挥舱'", '<?= admin_tab_nav');
dedup_ok(str_contains($cmdHero, "'href' => '/person'") && str_contains($cmdHero, "'href' => '/commerce'")
    && !str_contains($cmdHero, '/today'),
    'Command hero 只保留 /person 与 /commerce，不重复「今日主线」入口');
$studioItem = dedup_nav_item('studio');
$studioSubIds = [];
foreach (($studioItem['subs'] ?? []) as $sb) $studioSubIds[] = $sb['id'];
foreach (admin_nav_tree() as $area) foreach ($area['groups'] as $g) foreach ($g['items'] as $it) {
    foreach (($it['subs'] ?? []) as $sb) if (str_starts_with((string)$sb['id'], 'studio-')) $studioSubIds[] = $sb['id'];
    if (($it['label'] ?? '') === '超级驾驶舱') {
        $studioSubIds = array_merge($studioSubIds, array_column($it['subs'] ?? [], 'id'));
    }
}
dedup_ok(!in_array('command-decisions', $studioSubIds, true)
    && (ADMIN_NAV_ALIAS['command-decisions'] ?? '') === 'command',
    'Studio 簇内不再有 command-decisions 子项，旧链接别名仍定位到 command');
$_GET = ['tab' => 'decisions'];
dedup_ok((string)(admin_nav_locate('', 'command')['sub'] ?? '') === 'command',
    'command?tab=decisions 定位到 command（统一拍板台）');
$_GET = [];
$au = (string)file_get_contents($root . '/admin/automation.php');
$more = dedup_section($au, "['journey', 'loops'", "\n");
$moreMenu = dedup_section($au, '<div class="ulc-more-menu">', '</div>');
dedup_ok(str_contains($more, 'approvals') === false
    && !str_contains($moreMenu, 'tab=approvals')
    && str_contains($au, "if (\$auTab === 'approvals')")
    && str_contains($au, 'admin_canonical_notice(')
    && str_contains($au, "'/command?tab=decisions'")
    && str_contains($au, "'/action-approvals'"),
    'UserLoop 隐藏工具不再重复审批台，approvals 历史视图提示收口到统一拍板台 / 行动审批审计');
dedup_ok(str_contains($moreMenu, 'UserLoop 旧版 · 8 阶段旅程')
    && str_contains($moreMenu, 'UserLoop 旧版 · Loop 验证态机')
    && str_contains($moreMenu, 'UserLoop 实验 A/B z 检验'),
    'UserLoop 旧视图在「更多工具」中明确标注，不再伪装成日常入口');

// 清理临时目录
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmpDir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
foreach ($it as $f) {
    $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
}
@rmdir($tmpDir);

echo "\n结果：{$pass} 通过，{$fail} 失败\n";
exit($fail === 0 ? 0 : 1);
