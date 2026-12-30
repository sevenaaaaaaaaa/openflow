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

// 1. 能力目录完整性 + ApiPolicy 登记 + 现行后台 IA 路由有效性（MFlow/inFlow/UserLoop 大改后防回归）
$cat = ic_node_catalog();
$check(count($cat) === 14, 'IntentCanvas 注册全部 14 个覆盖五大引擎的真实可执行后台能力节点');
$check(isset(api_policy_defaults()['intent-canvas']) && api_policy_defaults()['intent-canvas']['tier'] === 'admin', 'api/intent-canvas.php 已在 ApiPolicy 显式登记为 admin');
$check(empty(api_policy_unregistered_endpoints()), '全仓无未登记 API 端点');

// 按现行后台页签白名单核对 V1 所有深链（防止 MFlow 分 tab / inFlow 合并 / UserLoop 精简入口后链接失效）
$adminUrlOk = static function (string $u): bool {
    $parts = parse_url($u);
    if (!is_array($parts) || empty($parts['path'])) return false;
    $name = ltrim((string)$parts['path'], '/');
    if ($name === '' || !is_file(dirname(__DIR__) . '/admin/' . $name . '.php')) return false;
    parse_str((string)($parts['query'] ?? ''), $q);
    $frag = (string)($parts['fragment'] ?? '');
    switch ($name) {
        case 'content-hub':
            if (!in_array((string)($q['tab'] ?? 'mflow'), ['mflow', 'articles', 'calendar', 'structure', 'assets', 'seo', 'io'], true)) return false;
            $mfSubs = ['board', 'distributions', 'calendar', 'snapshot', 'multilang', 'agent-api'];
            if ((string)($q['tab'] ?? 'mflow') === 'mflow' && isset($q['sub']) && !in_array((string)$q['sub'], $mfSubs, true)) return false;
            if (isset($q['mftab']) && !in_array((string)$q['mftab'], $mfSubs, true)) return false;
            if (isset($q['sub']) && ((string)($q['tab'] ?? '') === 'seo') && !in_array((string)$q['sub'], ['tools', 'center', 'audit', 'batch', 'console', 'structured', 'images', 'redirects', 'bots', 'reports', 'feed', 'verify'], true)) return false;
            break;
        case 'landing-pages':
            if (isset($q['view']) && !in_array((string)$q['view'], ['studio', 'templates', 'synced', 'conversion', 'site', 'ab', 'aggregate', 'config'], true)) return false;
            break;
        case 'insights':
            if (!in_array((string)($q['tab'] ?? ''), ['glance', 'insight', 'reports', 'tracking', 'config', 'console'], true)) return false;
            if ($frag !== '' && (!in_array($frag, ['cdp', 'analysis', 'audience', 'ab'], true) || (string)($q['tab'] ?? '') !== 'insight')) return false;
            break;
        case 'automation':
            if (isset($q['tab']) && !in_array((string)$q['tab'], ['loop', 'flows', 'journey', 'loops', 'scoring', 'approvals', 'identities', 'ab', 'archive', 'cro', 'channels', 'config'], true)) return false;
            break;
        case 'ecoflow':
            if (isset($q['tab']) && !in_array((string)$q['tab'], ['overview', 'ecosystem'], true)) return false;
            break;
        case 'command':
            if (isset($q['tab']) && !in_array((string)$q['tab'], ['goal', 'campaigns', 'decisions', 'flywheel', 'audience'], true)) return false;
            break;
    }
    return true;
};
$badDeep = [];
foreach ($cat as $nid => $node) {
    $du = (string)($node['deep_url'] ?? '');
    if (!$adminUrlOk($du)) $badDeep[] = $nid . ':' . $du;
}
$check($badDeep === [], 'V1 全部节点深链均命中现行后台页签/锚点白名单', implode(', ', $badDeep));
$check(($cat['mflow_distribute']['deep_url'] ?? '') === '/content-hub?tab=mflow&sub=distributions', 'MFlow 分发节点直达 MFlow 分发中心（规范参数 sub=distributions）');
$check(($cat['userloop_wechat']['deep_url'] ?? '') === '/automation?tab=channels', 'UserLoop 私域节点使用规范化触达渠道入口（tab=channels，不再依赖 omnichannel 旧别名）');
$chSrc = (string)file_get_contents(__DIR__ . '/../admin/content-hub.php');
$check(!str_contains($chSrc, 'mftab=global') && str_contains($chSrc, 'sub=multilang'), 'MFlow SEO 工具卡不再指向已废弃的 mftab=global（改为 sub=multilang 多语种工作台）');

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

$eDist = ic_execute_node('mflow_distribute', ['title' => 'V1 分发实测', 'channel' => 'wechat', 'tone' => '专业干货'], 'boss');
$check(!empty($eDist['ok']) && ($eDist['artifact_url'] ?? '') === '/content-hub?tab=mflow&sub=distributions',
    '画布执行 MFlow 分发节点后产物链接直达分发队列（sub=distributions）');

$eWechat = ic_execute_node('userloop_wechat', ['name' => 'V1 企微承接流', 'tag' => 'V1 私域意向'], 'boss');
$check(!empty($eWechat['ok']) && ($eWechat['artifact_url'] ?? '') === '/automation?tab=channels',
    '画布执行 UserLoop 微信节点后产物链接使用规范化触达渠道入口（tab=channels）');

$badArtifacts = [];
foreach ([$eLanding, $eTrack, $eEmail, $eOffer, $eDist, $eWechat] as $res) {
    $au = (string)($res['artifact_url'] ?? '');
    if ($au === '' || !$adminUrlOk($au)) $badArtifacts[] = $au;
}
$check($badArtifacts === [], 'V1 节点执行返回的产物链接全部命中现行后台路由', implode(', ', $badArtifacts));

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

$saveLogs = array_values(array_filter(AuditLog::all(), static fn($l): bool => is_array($l)
    && ($l['category'] ?? '') === 'flow'
    && (string)($l['details']['flow_id'] ?? '') === (string)$saved['flow_id']));
$check(count($saveLogs) === 1, '保存意图画布 Flow 写入真实审计日志（flow 分类含 flow_id/mode/nodes）');

// 5. 全局 Studio + 五大 TIPS 入口 + Onboarding 全部挂载了 Agent 能力画布，且传统入口零删除
foreach (['admin/studio.php', 'admin/onboarding.php', 'admin/content-hub.php', 'admin/landing-pages.php', 'admin/insights.php', 'admin/automation.php', 'admin/ecoflow.php'] as $f) {
    $src = (string)file_get_contents(__DIR__ . '/../' . $f);
    $check(str_contains($src, 'render_intent_canvas_widget('), "{$f} 已挂载 V1 Agent 需求→能力画布入口");
}
$autoSrc = (string)file_get_contents(__DIR__ . '/../admin/automation.php');
$wPos = strpos($autoSrc, 'render_intent_canvas_widget(');
$wBefore = $wPos !== false ? substr($autoSrc, max(0, $wPos - 220), 220) : '';
$check($wPos !== false && !str_contains($wBefore, "auTab !== 'loop'") && substr_count($autoSrc, 'render_intent_canvas_widget(') === 1,
    '/automation 默认 Loop 中心 tab 不再隐藏 V1 能力画布入口（无条件渲染一次）');

// 清理临时目录
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmpDir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
foreach ($it as $f) { $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname()); }
@rmdir($tmpDir);

echo "\nPassed: {$pass}, Failed: {$fail}\n";
exit($fail > 0 ? 1 : 0);
