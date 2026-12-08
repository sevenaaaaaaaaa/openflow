<?php
declare(strict_types=1);
/**
 * Milestone 3 全家桶 5 大引擎 + 跨插件闭环契约测试
 *   php tests/milestone3_plugins_test.php
 *
 * 覆盖：
 *  1. 5 个 M3 引擎（insight-flow v2.0 / userloop-engine / mflow-geo / learnflow-academy / conflow-bridge v1.0）
 *     全部以 schema_version=3 被发现、默认开关符合约定、开启后精准挂入 TIPS 区（insight/personalize/touch）
 *  2. 能力槽接管：intelligence / ma_cdp / geo_content / courses / video_content 全部升级到 priority=50
 *  3. 跨插件闭环 ①（洞察 + 剪藏 → MFlow GEO → LinkTo 人工审批）：
 *       - insight_flow_promote_action() 创建 14 天验证项并广播 insight.high_priority → 自动入队 MFlow 选题
 *       - zerozen_save_clip() 广播 clip.captured → 自动入队 MFlow 选题
 *       - mflow_ingest_draft() 写入草稿（强制 status=draft）并广播 content.draft.created → 自动进入 LinkTo 审批队列
 *  4. 跨插件闭环 ②（PayFlow 成交/退款 → UserLoop 实名归因 + LearnFlow 自动开课与撤权）：
 *       - payflow_handle_webhook(order.paid) → UserLoop 自动沉淀实名档案 + LearnFlow 按 SKU 自动开课
 *       - LearnFlow progress-hook 达成 100% 结业 → 记录证书号并广播 course.completed
 *       - payflow_handle_webhook(order.refunded) → LearnFlow 自动撤权 revoked
 *  5. 跨插件闭环 ③（ConFlow 视频产物 → /deck/{id} 幻灯片 + LinkTo 审批队列 + CSRF 防护校验）
 *  6. MCP Hub 聚合：全部 M3 MCP 工具（inflow_list_insights / userloop_user_profile / mflow_queue_topic / learnflow_enrollment_status）可直接调用
 *  7. docker-compose.yml Profiles 编排契约校验（默认仅启动 openflow，含全部 Flow Profiles）
 */

$tmp = sys_get_temp_dir() . '/of-m3-' . getmypid();
@mkdir($tmp . '/members', 0777, true);
@mkdir($tmp . '/articles', 0777, true);
@mkdir($tmp . '/knowledge', 0777, true);

putenv('OF_DATA_DIR=' . $tmp);
putenv('OF_UPLOAD_DIR=' . $tmp . '/uploads');
$_SERVER['HTTP_HOST'] = 'localhost';
$_SERVER['REQUEST_URI'] = '/t';

$pass = 0; $fail = 0;
function check(string $name, bool $ok, string $detail = ''): void {
    global $pass, $fail;
    if ($ok) { $pass++; echo "  ✓ {$name}\n"; }
    else { $fail++; echo "  ✗ {$name}" . ($detail !== '' ? " — {$detail}" : '') . "\n"; }
}

$m3Ids = [
    'insight-flow',
    'userloop-engine',
    'mflow-geo',
    'learnflow-academy',
    'conflow-bridge',
];
// 同时开启联动所需的 M2 插件（PayFlow / LinkTo / ZeroZen / WebsFlow）
$allEnable = array_merge($m3Ids, ['payflow-commerce', 'connector-linkto', 'connector-zerozen', 'websflow-builder']);

// 先用独立子进程探测空库默认状态（在首次 echo 前完成，避免 CLI session_start 告警）
$probeCode = 'putenv("OF_DATA_DIR=" . $argv[1]); $_SERVER["HTTP_HOST"]="localhost"; $_SERVER["REQUEST_URI"]="/t"; '
    . 'require $argv[2] . "/admin/config.php"; echo json_encode(PluginSystem::get_plugins());';
$cmd = escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($probeCode) . ' ' . escapeshellarg($tmp) . ' ' . escapeshellarg(dirname(__DIR__));
$defaultAll = json_decode((string)shell_exec($cmd), true) ?: [];

// 启用全部 M3+M2 联动插件并执行单次完整冷启动（100% 还原生产单请求生命周期）
$enabledMap = [];
foreach ($allEnable as $id) $enabledMap[$id] = true;
file_put_contents($tmp . '/plugins.json', json_encode(['enabled' => $enabledMap], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

require_once __DIR__ . '/../admin/config.php';
require_once __DIR__ . '/../lib/EventBus.php';
require_once __DIR__ . '/../lib/CapabilityProvider.php';
require_once __DIR__ . '/../lib/FamilyBridge.php';
require_once __DIR__ . '/../lib/PluginSystem.php';

echo "Milestone 3 全家桶引擎与跨插件闭环契约\n";

// ── 1. 全新空库默认状态探测 ──
echo "\n── 1. 发现与默认状态 ──\n";
foreach ($m3Ids as $id) {
    $meta = $defaultAll[$id] ?? null;
    check("已发现 {$id} (v3 manifest)", is_array($meta) && (int)($meta['schema_version'] ?? 0) === 3);
}
check('insight-flow 默认开启（原有已装插件保持兼容）', !empty($defaultAll['insight-flow']['enabled']));
foreach (['userloop-engine', 'mflow-geo', 'learnflow-academy', 'conflow-bridge'] as $id) {
    check("{$id} 默认关闭（零侵入）", empty($defaultAll[$id]['enabled']));
}

// ── 2. TIPS 区域挂载与 5 大能力槽接管 ──
echo "\n── 2. TIPS 挂载与 5 大能力槽接管 ──\n";

$insightIds = array_column(PluginSystem::get_admin_menus_for_area('insight'), 'id');
$persIds    = array_column(PluginSystem::get_admin_menus_for_area('personalize'), 'id');
$touchIds   = array_column(PluginSystem::get_admin_menus_for_area('touch'), 'id');

check('insight-flow 挂入 insight 区', in_array('insight-flow', $insightIds, true));
check('userloop-engine 挂入 personalize 区', in_array('userloop-engine', $persIds, true));
check('mflow-geo / learnflow-academy / conflow-bridge 挂入 touch 区',
    in_array('mflow-geo', $touchIds, true)
    && in_array('learnflow-academy', $touchIds, true)
    && in_array('conflow-bridge', $touchIds, true));

check('intelligence 能力槽由 insight-flow 接管', (CapabilityProvider::active('intelligence')['provider'] ?? '') === 'insight-flow');
check('ma_cdp 能力槽由 userloop-engine 接管', (CapabilityProvider::active('ma_cdp')['provider'] ?? '') === 'userloop-engine');
check('geo_content 能力槽由 mflow-geo 接管', (CapabilityProvider::active('geo_content')['provider'] ?? '') === 'mflow-geo');
check('courses 能力槽由 learnflow-academy 接管', (CapabilityProvider::active('courses')['provider'] ?? '') === 'learnflow-academy');
check('video_content 能力槽由 conflow-bridge 接管', (CapabilityProvider::active('video_content')['provider'] ?? '') === 'conflow-bridge');

// ── 3. 闭环①：inFlow 洞察 + ZeroZen 剪藏 → MFlow GEO → LinkTo 人工审批 ──
echo "\n── 3. 闭环①：inFlow + ZeroZen → MFlow GEO → LinkTo ──\n";
$promoted = insight_flow_promote_action('ins_geo_01', 'AI 搜索引流率上升 40%', '产出中英双语 GEO 指南', 'high');
check('inFlow 提升洞察生成 14 天验证跟踪项', !empty($promoted['action_id']) && ($promoted['status'] ?? '') === 'pending_verify');

$clipRes = zerozen_save_clip([
    'url'     => 'https://example.org/geo-playbook',
    'title'   => '实体图谱与 GEO 索引结构',
    'excerpt' => '使用结构化 Schema 与事实库提升 AI 引用率。',
    'tags'    => ['GEO'],
    'target'  => 'source_material',
]);
check('ZeroZen 剪藏成功', !empty($clipRes['ok']));

$topics = json_read(mflow_topics_file());
$topicSources = array_column($topics, 'source');
check('inFlow 高优洞察自动喂入 MFlow 选题队列', in_array('inflow_insight', $topicSources, true));
check('ZeroZen 剪藏自动喂入 MFlow 选题队列', in_array('zerozen_clip', $topicSources, true));

$firstTopicId = (string)($topics[0]['id'] ?? '');
$draftRes = mflow_ingest_draft([
    'topic_id' => $firstTopicId,
    'title'    => 'GEO 实体索引实战（中英双语草稿）',
    'content'  => '# GEO 实体索引实战' . "\n\n经 MFlow 三轮质检生成。",
    'lang'     => 'zh',
    'qa_score' => 92,
]);
check('MFlow 入稿强制锁定 draft（绝不绕过人工审批）', !empty($draftRes['ok']) && ($draftRes['status'] ?? '') === 'draft');

$arts = json_read(DATA_DIR . '/articles/index.json');
$matchedArt = null;
foreach ($arts as $a) {
    if (is_array($a) && ($a['id'] ?? '') === ($draftRes['article_id'] ?? '')) { $matchedArt = $a; break; }
}
check('articles/index.json 存在该草稿且状态为 draft', is_array($matchedArt) && ($matchedArt['status'] ?? '') === 'draft');

$linktoQ = json_read(linkto_queue_file());
$foundDraftApproval = false;
foreach ($linktoQ as $q) {
    if (is_array($q) && ($q['kind'] ?? '') === 'publish_approval' && ($q['target_id'] ?? '') === ($draftRes['article_id'] ?? '')) {
        $foundDraftApproval = true;
        break;
    }
}
check('MFlow 草稿自动进入 LinkTo 审批预览队列', $foundDraftApproval);

// ── 4. 闭环②：PayFlow 成交/退款 → UserLoop 实名归因 + LearnFlow 自动开课/结业/撤权 ──
echo "\n── 4. 闭环②：PayFlow → UserLoop 实名 + LearnFlow 自动开课与撤权 ──\n";
FamilyBridge::saveConfig('payflow-commerce', [
    'webhook_secret' => 'pf_m3_secret',
    'sku_level_map'  => ['ai-bootcamp' => 'vip'],
]);
FamilyBridge::saveConfig('learnflow-academy', [
    'secret'         => 'lf_m3_secret',
    'sku_course_map' => ['ai-bootcamp' => 'course-ai-growth'],
]);
json_write(DATA_DIR . '/members/index.json', [
    ['id' => 'mem_m3', 'email' => 'learner@example.com', 'level' => 'free'],
]);

$paidBody = (string)json_encode([
    'type'            => 'order.paid',
    'idempotency_key' => 'pf_m3_order_001',
    'subject'         => ['email' => 'learner@example.com'],
    'data'            => ['order_no' => 'ORD-M3-01', 'product_slug' => 'ai-bootcamp', 'amount' => 1999],
]);
$paidSig = hash_hmac('sha256', $paidBody, 'pf_m3_secret');
$pfPaid = payflow_handle_webhook($paidBody, $paidSig, 'pf_m3_secret');
check('PayFlow 成交 Webhook 校验通过', !empty($pfPaid['ok']));

// 4a. UserLoop 自动实名归因
$ulIdentities = json_read(userloop_identities_file());
check('UserLoop 自动消费成交事件沉淀实名档案', isset($ulIdentities['learner@example.com'])
    && in_array('payflow:order.paid', (array)($ulIdentities['learner@example.com']['sources'] ?? []), true));

// 4b. WebsFlow 表单留资再触发一次 UserLoop 归并
EventBus::publish('landing.form.submitted', [
    'slug'  => 'camp-lp',
    'email' => 'learner@example.com',
    'phone' => '13800138000',
], 'plugin:websflow-builder');
$ulIdentities2 = json_read(userloop_identities_file());
check('UserLoop 归并落地页留资手机号并累计次数', ($ulIdentities2['learner@example.com']['phone'] ?? '') === '13800138000'
    && (int)($ulIdentities2['learner@example.com']['event_count'] ?? 0) >= 2);

// 4c. LearnFlow 自动按 SKU 开课
$enrolls = json_read(learnflow_enrollments_file());
$ek = 'learner@example.com::course-ai-growth';
check('LearnFlow 自动按 SKU 映射开课（status=active）', isset($enrolls[$ek]) && ($enrolls[$ek]['status'] ?? '') === 'active');

// 4d. LearnFlow 进度回传 100% 结业 + 广播 course.completed
$completedSeen = false;
EventBus::subscribe('course.completed', function (array $ev) use (&$completedSeen): void {
    if (($ev['data']['certificate_no'] ?? '') === 'CERT-2026-888') $completedSeen = true;
}, 'test:course-done');
$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer lf_m3_secret';
$_POST = [
    'email'          => 'learner@example.com',
    'course_slug'    => 'course-ai-growth',
    'progress'       => 100,
    'completed'      => true,
    'certificate_no' => 'CERT-2026-888',
];
ob_start();
$dispatched = PluginSystem::dispatch_api_route('learnflow-academy', 'POST', 'progress-hook');
$progResp = json_decode((string)ob_get_clean(), true);
unset($_SERVER['HTTP_AUTHORIZATION'], $_POST);
check('LearnFlow progress-hook 鉴权并标记结业', $dispatched && !empty($progResp['ok']) && ($progResp['data']['enrollment']['status'] ?? '') === 'completed');
check('LearnFlow 结业广播 course.completed 含证书号', $completedSeen);

// 4e. PayFlow 退款 → LearnFlow 自动撤权
$refBody = (string)json_encode([
    'type'            => 'order.refunded',
    'idempotency_key' => 'pf_m3_refund_001',
    'subject'         => ['email' => 'learner@example.com'],
    'data'            => ['order_no' => 'ORD-M3-01', 'product_slug' => 'ai-bootcamp', 'amount' => 1999],
]);
$pfRef = payflow_handle_webhook($refBody, hash_hmac('sha256', $refBody, 'pf_m3_secret'), 'pf_m3_secret');
$enrollsAfterRef = json_read(learnflow_enrollments_file());
check('PayFlow 退款触发 LearnFlow 自动撤权（status=revoked）', !empty($pfRef['ok']) && ($enrollsAfterRef[$ek]['status'] ?? '') === 'revoked');

// ── 5. 闭环③：ConFlow 视频产物 → /deck/{id} + LinkTo 审批 + 安全加固 ──
echo "\n── 5. 闭环③：ConFlow → /deck/{id} + LinkTo + CSRF 加固 ──\n";
$cfRes = conflow_import_output([
    'video_id' => 'yt_demo_01',
    'title'    => 'OpenFlow Platform v3 架构拆解',
    'subtitle' => '从单站工具到跨语言插件平台',
    'slides'   => [
        ['type' => 'cover', 'title' => 'OpenFlow Platform v3'],
        ['type' => 'bullets', 'title' => '四大解耦', 'items' => ['认证', '事件总线', '能力槽', '微前端']],
    ],
    'content'  => '# OpenFlow Platform v3 架构拆解' . "\n\n由 ConFlow 视频自动转写。",
]);
check('ConFlow 导入返回 /deck/{id} 与 article_id', !empty($cfRes['ok'])
    && str_starts_with((string)($cfRes['deck_url'] ?? ''), '/deck/cf_')
    && !empty($cfRes['article_id']));
$decks = json_read(DATA_DIR . '/slide-decks.json');
check('幻灯片库 slide-decks.json 已落库 2 页幻灯片', isset($decks[$cfRes['deck_id']]) && count($decks[$cfRes['deck_id']]['slides']) === 2);
$cfSrc = (string)file_get_contents(__DIR__ . '/../plugins/conflow-bridge/plugin.php');
check('ConFlow 后台 POST 已补齐 csrf_verify()', str_contains($cfSrc, 'csrf_verify()'));

// ── 6. MCP Hub 工具聚合调用 ──
echo "\n── 6. MCP Hub 聚合工具调用 ──\n";
$tools = PluginSystem::mcp_tools();
$toolNames = array_keys($tools);
foreach (['inflow_list_insights', 'userloop_user_profile', 'mflow_queue_topic', 'learnflow_enrollment_status'] as $tn) {
    check("MCP Hub 已注册 {$tn}", in_array($tn, $toolNames, true));
}
$ulTool = ($tools['userloop_user_profile']['cb'])(['email' => 'learner@example.com']);
check('MCP userloop_user_profile 可命中实名档案', !empty($ulTool['found']) && ($ulTool['profile']['phone'] ?? '') === '13800138000');

$lfTool = ($tools['learnflow_enrollment_status']['cb'])(['email' => 'learner@example.com']);
check('MCP learnflow_enrollment_status 返回撤权记录', ($lfTool['count'] ?? 0) === 1 && ($lfTool['enrollments'][0]['status'] ?? '') === 'revoked');

$mfTool = ($tools['mflow_queue_topic']['cb'])(['title' => 'Agent 自动投喂 GEO 选题', 'languages' => ['zh', 'en', 'ja']]);
check('MCP mflow_queue_topic 成功投喂 3 语种选题', !empty($mfTool['ok']) && count((array)($mfTool['topic']['languages'] ?? [])) === 3);

$ifTool = ($tools['inflow_list_insights']['cb'])([]);
check('MCP inflow_list_insights 返回 14 天验证跟踪项', count((array)($ifTool['verifications'] ?? [])) >= 1);

// ── 7. docker-compose.yml Profiles 编排契约 ──
echo "\n── 7. docker-compose.yml Profiles 契约 ──\n";
$compose = (string)file_get_contents(__DIR__ . '/../docker-compose.yml');
check('docker-compose.yml 包含 openflow 默认服务且不带 profiles', (bool)preg_match('/^\s{2}openflow:\s*$/m', $compose));
foreach (['openflow-worker:', 'caddy:', 'redis:', 'postgres:', 'payflow:', 'websflow:', 'userloop:', 'inflow:', 'mflow:', 'learnflow:', 'conflow:'] as $svc) {
    check("docker-compose.yml 定义可选服务 {$svc}", str_contains($compose, $svc));
}
check('docker-compose.yml 挂载 deploy/Caddyfile.platform', str_contains($compose, './deploy/Caddyfile.platform:/etc/caddy/Caddyfile:ro'));

// 清理临时目录
$rm = function (string $d) use (&$rm): void {
    if (!is_dir($d)) return;
    foreach (scandir($d) ?: [] as $f) {
        if ($f === '.' || $f === '..') continue;
        $p = $d . '/' . $f;
        is_dir($p) ? $rm($p) : @unlink($p);
    }
    @rmdir($d);
};
$rm($tmp);

echo "\n结果：{$pass} 通过，{$fail} 失败\n";
exit($fail > 0 ? 1 : 0);
