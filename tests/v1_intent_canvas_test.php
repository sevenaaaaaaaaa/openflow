<?php
declare(strict_types=1);
/**
 * V1 意图→可执行能力画布→Flow/Loop 专项契约测试
 *   php tests/v1_intent_canvas_test.php
 */

$tmpDir = sys_get_temp_dir() . '/of_v1_ic_' . bin2hex(random_bytes(4));
@mkdir($tmpDir . '/articles', 0755, true);
@mkdir($tmpDir . '/forms', 0755, true);
putenv('OF_DATA_DIR=' . $tmpDir);
putenv('OF_UPLOAD_DIR=' . $tmpDir . '/uploads');
$_SERVER['HTTP_HOST'] = 'nownexts.com';
$_SERVER['REQUEST_URI'] = '/studio';

require_once __DIR__ . '/../admin/config.php';
$_SESSION['admin_login'] = true;
$_SESSION['admin_user'] = 'boss';
$_SESSION['admin_role'] = 'admin';

require_once __DIR__ . '/../lib/Database.php';
require_once __DIR__ . '/../lib/ApiPolicy.php';
require_once __DIR__ . '/../lib/IntentCanvas.php';
require_once __DIR__ . '/../lib/FlowWorkspace.php';

Database::reset();

$pass = 0; $fail = 0;
$check = static function (bool $cond, string $msg) use (&$pass, &$fail): void {
    if ($cond) { $pass++; echo "  [PASS] {$msg}\n"; }
    else { $fail++; echo "  [FAIL] {$msg}\n"; }
};

echo "=== V1 Intent-to-Canvas → Flow/Loop Contract Test ===\n";

// 1. 能力目录完整性 + ApiPolicy 登记
$cat = ic_node_catalog();
$check(count($cat) === 14, 'IntentCanvas 注册全部 14 个覆盖五大引擎的真实可执行后台能力节点');
$check(isset(api_policy_defaults()['intent-canvas']) && api_policy_defaults()['intent-canvas']['tier'] === 'admin', 'api/intent-canvas.php 已在 ApiPolicy 显式登记为 admin');
$check(empty(api_policy_unregistered_endpoints()), '全仓无未登记 API 端点');

// 2. 多类真实企业单点意图 → 精准编排主画布节点 + 备选扩展能力池
$p1 = ic_plan_from_intent('我想做一个落地页收集潜客，填完表自动发欢迎邮件并监测转化数据', 'studio');
$ids1 = array_column($p1['canvas_nodes'], 'id');
$opt1 = array_column($p1['optional_nodes'], 'id');
$check(
    !empty($p1['ok'])
    && in_array('websflow_landing', $ids1, true)
    && in_array('userloop_email', $ids1, true)
    && count($opt1) === (14 - count($ids1)),
    '复合获客意图正确编排出魔块落地页 + 邮件自动触达主节点链，并列出其余备选扩展池'
);

$p2 = ic_plan_from_intent('我只想先给官网加数据监测', 'insight');
$ids2 = array_column($p2['canvas_nodes'], 'id');
$check(in_array('inflow_tracking', $ids2, true) && count($ids2) >= 2, '单点数据监测意图直接编排 inFlow 埋点节点并补充紧邻协同节点');

$p3 = ic_plan_from_intent('把文章分发到公众号和小红书并做 SEO', 'touch');
$ids3 = array_column($p3['canvas_nodes'], 'id');
$check(in_array('mflow_distribute', $ids3, true) && in_array('mflow_seo_geo', $ids3, true), '内容分发 + SEO 意图精准编排 MFlow 分发与 SEO/GEO 节点');

// 3. 画布内原地执行真实后台动作（非假建议）
$eLanding = ic_execute_node('websflow_landing', ['title' => 'V1 画布实测落地页', 'slug' => 'v1-canvas-lp', 'template_id' => 'saas-growth'], 'boss');
$check(!empty($eLanding['ok']) && str_contains((string)($eLanding['snippet'] ?? ''), 'v1-canvas-lp'), '画布内直接执行魔块落地页节点，真实创建页面并返回预览链接');

$eTrack = ic_execute_node('inflow_tracking', ['domain' => 'demo.company.com'], 'boss');
$check(!empty($eTrack['ok']) && str_contains((string)($eTrack['snippet'] ?? ''), '/assets/track.js'), '画布内直接执行 inFlow 埋点节点，生成 1 行可粘贴统计脚本');

$eEmail = ic_execute_node('userloop_email', ['name' => 'V1 欢迎邮件流', 'trigger' => 'form_submit', 'subject' => '欢迎领取资料'], 'boss');
$check(!empty($eEmail['ok']) && !empty($eEmail['data']['flow_id']), '画布内直接执行 UserLoop 邮件节点，真实写入自动化流');

$eOffer = ic_execute_node('ecoflow_offer', ['title' => 'V1 测试会员包', 'price' => 299, 'category' => 'membership'], 'boss');
$check(!empty($eOffer['ok']) && str_contains((string)($eOffer['snippet'] ?? ''), 'data-payflow-buy'), '画布内直接执行 EcoFlow Offer 节点，真实创建商品并输出 1 行收银按钮');

// 4. 一键保存为 Flow + 升级为持续 Loop（复用 CanvasSystem / FlowWorkspace / LoopLifecycle）
$saved = ic_save_as_flow([
    'name'     => '获客到收款 V1 首条 Flow',
    'intent'   => '落地页获客并自动欢迎邮件',
    'node_ids' => ['websflow_landing', 'inflow_tracking', 'userloop_email', 'ecoflow_offer'],
    'mode'     => 'loop',
], 'boss');
$check(!empty($saved['ok']) && !empty($saved['flow_id']) && !empty($saved['loop']['id']), '画布一键保存为 Flow 并升级为持续 Loop 成功');

$canvases = canvas_get();
$check(count($canvases) === 1 && count($canvases[0]['nodes'] ?? []) === 5 && count($canvases[0]['edges'] ?? []) === 4,
    'CanvasSystem 持久化完整 5 节点 4 连线结构（Trigger + 4 个能力节点）');

$fw = flow_workspace_current((string)$saved['flow_id']);
$check(!empty($fw['definition']) && ($fw['definition']['id'] ?? '') === (string)$saved['flow_id'],
    '保存的画布 Flow 自动投影进 FlowWorkspace（与现有 Flow 模式无缝统一）');

$loops = loop_lifecycle_read();
$check(count((array)($loops['definitions'] ?? [])) === 1, '升级后的 Loop 正式落盘 LoopLifecycle（与现有 Loop 模式无缝统一）');

// 5. 全局 Studio + 五大 TIPS 入口 + Onboarding 全部挂载了 Agent 能力画布，且传统入口零删除
foreach (['admin/studio.php', 'admin/onboarding.php', 'admin/content-hub.php', 'admin/landing-pages.php', 'admin/insights.php', 'admin/automation.php', 'admin/ecoflow.php'] as $f) {
    $src = (string)file_get_contents(__DIR__ . '/../' . $f);
    $check(str_contains($src, 'render_intent_canvas_widget('), "{$f} 已挂载 V1 Agent 需求→能力画布入口");
}

// 清理临时目录
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmpDir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
foreach ($it as $f) { $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname()); }
@rmdir($tmpDir);

echo "\nPassed: {$pass}, Failed: {$fail}\n";
exit($fail > 0 ? 1 : 0);
