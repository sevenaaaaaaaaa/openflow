<?php
declare(strict_types=1);
/**
 * Batch 2 交互质变契约测试：
 *  1. 侧栏默认老板专注模式 + 3 角色模式切换器（老板/运营/全量）+ 专项页自动展开兜底
 *  2. 全局右侧上下文抽屉 API（person / decision / execution / mflow_card）+ 原地拍板 + ApiPolicy 登记
 *  3. 全局抽屉 UI 挂载（admin/config.php）与 /command、MFlowWorkspace 触发入口
 *  4. WebsFlow 魔块原生 Offer 收银台绑定（保持 44 区块契约不变，自动输出 data-payflow-buy 与 payflow-embed.js）
 *  5. admin/studio.php 统一收口提示条
 */

$tmpDir = sys_get_temp_dir() . '/of_ux_b2_' . bin2hex(random_bytes(4));
@mkdir($tmpDir . '/articles', 0755, true);
putenv('OF_DATA_DIR=' . $tmpDir);
putenv('OF_UPLOAD_DIR=' . $tmpDir . '/uploads');
$_SERVER['HTTP_HOST'] = 'nownexts.com';
$_SERVER['REQUEST_URI'] = '/command';

require_once __DIR__ . '/../admin/config.php';
restore_exception_handler();
require_once __DIR__ . '/../lib/Database.php';
require_once __DIR__ . '/../lib/ApiPolicy.php';
require_once __DIR__ . '/../lib/OfferCampaignBackbone.php';
require_once __DIR__ . '/../lib/MFlowFactory.php';
require_once __DIR__ . '/../lib/UserLoopNative.php';
require_once __DIR__ . '/../lib/ActionExecutor.php';
require_once __DIR__ . '/../lib/WebsFlowStudio.php';

Database::reset($tmpDir . '/openflow.db');
of_backbone_ensure();
mflow_factory_ensure();
ul_native_ensure();
ae_ensure();
wf_studio_ensure();

$pass = 0;
$fail = 0;
$assert = static function (bool $cond, string $msg) use (&$pass, &$fail): void {
    if ($cond) {
        $pass++;
        echo "  [PASS] {$msg}\n";
    } else {
        $fail++;
        echo "  [FAIL] {$msg}\n";
    }
};

echo "=== Batch 2 UX Upgrade: Default Focus Mode + Context Drawer + WebsFlow Offer Checkout ===\n";

// 1. 侧栏默认老板专注模式 + 3 模式切换器
$navSrc = (string)file_get_contents(__DIR__ . '/../includes/admin-nav.php');
$assert(str_contains($navSrc, 'sbModeBar') && str_contains($navSrc, 'data-mode="boss"') && str_contains($navSrc, 'data-mode="ops"') && str_contains($navSrc, 'data-mode="full"'), '侧栏提供 3 档工作模式切换器（老板 / 运营 / 全量）');
$assert(str_contains($navSrc, "return 'boss';") && str_contains($navSrc, 'sbSpecialistBar'), '默认进入老板专注模式且访问专项页时自动展开并提示一键回专注');

// 2. ApiPolicy 注册 + 抽屉 API 4 类只读查询 + 原地拍板
$assert(isset(api_policy_defaults()['context-drawer']) && api_policy_defaults()['context-drawer']['tier'] === 'admin', 'api/context-drawer.php 已在 ApiPolicy 显式登记为 admin 权限');
$assert(empty(api_policy_unregistered_endpoints()), '全仓无未登记的新增 API 端点');

// 准备测试数据：Offer + MFlow 任务 + AI 待拍板提案 + 执行记录
$of = of_offer_save(['slug' => 'drawer-pro', 'title' => '抽屉测试会员包', 'category' => 'membership', 'price' => 299.0]);
$mt = mflow_intake_topic_signal('inflow', ['title' => '右侧抽屉速览测试选题', 'source_id' => 'dr_mf_1']);
$pr = ul_decision_submit([
    'canonical_id' => 'drawer@example.com',
    'stage'        => 'consideration',
    'action_type'  => 'issue_coupon',
    'channel'      => 'email',
    'subject'      => '抽屉原地拍板发券测试',
    'coupon_code'  => 'DRW15',
    'coupon_value' => 15,
], ['local_hour' => 10, 'skip_frequency_cap' => true, 'force_approval' => true]);

$callDrawer = static function (string $query) use ($tmpDir): array {
    $cmd = sprintf(
        'OF_DATA_DIR=%s php -r %s',
        escapeshellarg($tmpDir),
        escapeshellarg(
            "parse_str(" . var_export($query, true) . ", \$_GET); " .
            "\$_SERVER['REQUEST_METHOD']='GET'; \$_SERVER['HTTP_HOST']='nownexts.com'; " .
            "require 'admin/config.php'; " .
            "\$_SESSION['admin_login']=true; \$_SESSION['admin_user']='boss'; \$_SESSION['admin_role']='admin'; " .
            "require 'api/context-drawer.php';"
        )
    );
    $raw = trim((string)shell_exec($cmd));
    return json_decode($raw, true) ?: ['raw' => $raw];
};

$dPerson = $callDrawer('kind=person&id=drawer@example.com');
$assert(!empty($dPerson['ok']) && count((array)($dPerson['sections'] ?? [])) === 4, 'GET context-drawer?kind=person 返回完整 4 区块客户 360° 快照');

$dDec = $callDrawer('kind=decision&dd_kind=ai_decision&id=' . urlencode((string)$pr['decision_id']));
$assert(!empty($dDec['ok']) && !empty($dDec['decision_action']['dd_id']), 'GET context-drawer?kind=decision 返回待拍板上下文与原地批准元数据');

$dMf = $callDrawer('kind=mflow_card&id=' . urlencode((string)$mt['task']['id']));
$assert(!empty($dMf['ok']) && str_contains((string)($dMf['title'] ?? ''), '右侧抽屉速览测试选题'), 'GET context-drawer?kind=mflow_card 返回 MFlow 看板卡片详情');

// 模拟抽屉内原地拍板 POST → 验证自动进入 ActionExecutor 倒计时
$decideCmd = sprintf(
    'OF_DATA_DIR=%s php -r %s',
    escapeshellarg($tmpDir),
    escapeshellarg(
        "\$_SERVER['REQUEST_METHOD']='POST'; \$_SERVER['HTTP_HOST']='nownexts.com'; \$_GET['action']='decide'; " .
        "require 'admin/config.php'; " .
        "\$_SESSION['admin_login']=true; \$_SESSION['admin_user']='boss'; \$_SESSION['admin_role']='admin'; " .
        "\$_POST=['_csrf_token'=>csrf_token(), 'action'=>'decide', 'dd_kind'=>'ai_decision', 'dd_id'=>" . var_export((string)$pr['decision_id'], true) . ", 'decision'=>'approve']; " .
        "require 'api/context-drawer.php';"
    )
);
$decideResp = json_decode(trim((string)shell_exec($decideCmd)), true) ?: [];
$assert(!empty($decideResp['ok']) && !empty($decideResp['execution']['id']), 'POST context-drawer?action=decide 原地拍板成功并触发 ActionExecutor 真实执行');

$dExe = $callDrawer('kind=execution&id=' . urlencode((string)($decideResp['execution']['id'] ?? '')));
$assert(!empty($dExe['ok']) && str_contains((string)json_encode($dExe), 'DRW15'), 'GET context-drawer?kind=execution 返回真实发券产物 DRW15 与倒计时');

// 3. 全局抽屉 UI 与各入口挂载
$cfgSrc = (string)file_get_contents(__DIR__ . '/../admin/config.php');
$assert(str_contains($cfgSrc, 'window.ofOpenDrawer') && str_contains($cfgSrc, 'ofDrawerPanel'), 'admin/config.php 全局 admin_footer 已注入右侧上下文抽屉壳');

$cmdSrc = (string)file_get_contents(__DIR__ . '/../admin/command.php');
$assert(str_contains($cmdSrc, 'ofOpenDrawer("decision"') && str_contains($cmdSrc, 'ofOpenDrawer("execution"') && str_contains($cmdSrc, 'ofOpenDrawer("person"'), 'admin/command.php 已接入拍板台、执行倒计时与客户 360° 抽屉触发');

$mfWsSrc = (string)file_get_contents(__DIR__ . '/../lib/MFlowWorkspace.php');
$assert(str_contains($mfWsSrc, 'ofOpenDrawer("mflow_card"'), 'lib/MFlowWorkspace.php 看板卡片已接入右侧抽屉速览');

// 4. WebsFlow 魔块 Offer 收银台区块绑定（保持 44 区块不变）
$assert(count(wf_block_catalog()) === 44, 'WebsFlow 标准区块目录严格保持 44 个不变');
$pg = wf_create_from_template('saas-growth', 'lp-offer-test', 'Offer 收银台测试页');
$bind = wf_bind_offer_checkout('lp-offer-test', 'drawer-pro', 'camp_drawer_01', '立即开通会员 ¥299');
$assert(!empty($bind['ok']), 'wf_bind_offer_checkout() 成功为落地页绑定 Offer 与 Campaign');
$html = wf_render_page_html(wf_get_page('lp-offer-test') ?? [], [], true);
$assert(str_contains($html, 'data-payflow-buy') && str_contains($html, 'data-offer="drawer-pro"') && str_contains($html, 'data-campaign="camp_drawer_01"') && str_contains($html, '/assets/payflow-embed.js'), 'WebsFlow 落地页渲染自动输出全品类 Offer 收银台按钮与 payflow-embed.js');

// 5. Studio 统一收口条
$studioSrc = (string)file_get_contents(__DIR__ . '/../admin/studio.php');
$assert(str_contains($studioSrc, 'admin_canonical_notice(') && str_contains($studioSrc, '/command'), 'admin/studio.php 已挂载统一收口提示条');

// 清理临时目录
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmpDir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
foreach ($it as $f) { $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname()); }
@rmdir($tmpDir);

echo "\nPassed: {$pass}, Failed: {$fail}\n";
exit($fail > 0 ? 1 : 0);
