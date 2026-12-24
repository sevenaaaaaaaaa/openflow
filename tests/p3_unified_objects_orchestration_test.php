<?php
declare(strict_types=1);
/**
 * P3 · 九类统一业务对象与 AI 调度契约测试
 *
 * 验证：
 *   1. 九类业务对象（Person/Asset/Campaign/Page/Journey/Order/Entitlement/Insight/Action）目录、写主、查询与全域快照；
 *   2. 客户完整 360° 生命周期图谱（从阅读文章、访问页面、提交表单、PayFlow 成交与交付、LearnFlow 开课打卡到 UserLoop 旅程与 AI 提案）；
 *   3. 跨产品 AI 目标编排（干跑 dry_run 与落盘待审批提案，绝不绕过审批门）；
 *   4. MCP 工具注册与权限守卫（McpTools + McpGuard）、AgentRuntime 统一工具、以及 Mainline 今日主线跨产品信号联动。
 */

$tmpDir = sys_get_temp_dir() . '/of_p3_uo_' . uniqid();
@mkdir($tmpDir . '/db', 0755, true);
@mkdir($tmpDir . '/members', 0755, true);
@mkdir($tmpDir . '/crm', 0755, true);
@mkdir($tmpDir . '/articles', 0755, true);
@mkdir($tmpDir . '/shop', 0755, true);
@mkdir($tmpDir . '/subscription', 0755, true);
@mkdir($tmpDir . '/agents', 0755, true);
@mkdir($tmpDir . '/mainline', 0755, true);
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
$_SERVER['REQUEST_URI'] = '/person';

require_once __DIR__ . '/../admin/config.php';
require_once __DIR__ . '/../lib/UnifiedObjects.php';
require_once __DIR__ . '/../lib/ObjectGraph.php';
require_once __DIR__ . '/../lib/GoalOrchestrator.php';
require_once __DIR__ . '/../lib/AgentRuntime.php';
require_once __DIR__ . '/../lib/McpTools.php';
require_once __DIR__ . '/../lib/McpGuard.php';
require_once __DIR__ . '/../lib/Mainline.php';
require_once __DIR__ . '/../lib/PayFlowCommerce.php';
require_once __DIR__ . '/../lib/PayFlowExceptions.php';
require_once __DIR__ . '/../lib/LearnFlowAcademy.php';
require_once __DIR__ . '/../lib/UserLoopNative.php';
require_once __DIR__ . '/../lib/MFlowFactory.php';
require_once __DIR__ . '/../lib/WebsFlowStudio.php';
require_once __DIR__ . '/../lib/InsightStore.php';

$pass = 0;
$fail = 0;
function p3_ok(bool $cond, string $msg): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  ✓ {$msg}\n"; }
    else { $fail++; echo "  ✗ FAIL: {$msg}\n"; }
}

echo "P3 · 九类统一业务对象与 AI 调度契约测试\n\n";

// ── 构造跨九类对象的真实业务数据（模拟一个 AI 出海训练营客户完整旅程）──
$email = 'alice@ai-global.example';
json_write(DATA_DIR . '/members/index.json', [
    ['id' => 'mem_alice', 'name' => 'Alice Zhang', 'email' => $email, 'level' => 'pro', 'created_at' => date('Y-m-d H:i:s', strtotime('-10 days'))],
]);
json_write(DATA_DIR . '/articles/index.json', [
    ['id' => 'art_ai_global', 'title' => 'AI 出海增长实战指南', 'status' => 'published', 'category' => 'ai', 'updated_at' => date('Y-m-d H:i:s')],
]);
json_write(DATA_DIR . '/growth_goal.json', [
    'metric' => 'revenue', 'title' => '下月训练营 10 万营收目标', 'target' => 100000, 'updated_at' => date('c'),
]);

// Asset (MFlow) + Campaign (distribution)
$taskRes = mflow_task_upsert(['title' => 'AI 出海训练营招生文章', 'stage' => 'drafting', 'category' => 'ai', 'priority' => 'high']);
mflow_distribution_upsert(['task_id' => (string)($taskRes['task']['id'] ?? 't1'), 'channel' => 'wechat', 'headline' => 'AI 出海训练营限时报名', 'status' => 'planned'], 'tester');

// Page (WebsFlow)
wf_save_page(['slug' => 'ai-global-camp', 'title' => 'AI 出海训练营落地页', 'status' => 'published', 'blocks' => []]);

// Insight (inFlow / InsightStore)
insight_store_upsert([
    'insight_id' => 'ins_ai_global_1',
    'title'      => '海外 AI Agent 获客成本下降 35%',
    'summary'    => 'AI 出海赛道高意向流量窗口打开',
    'severity'   => 'high',
], 'inflow');

// Order + Entitlement (PayFlow) + cart shadow to verify dedup
json_write(DATA_DIR . '/shop/orders.json', [
    [
        'id'           => 'cart_ALICE_1',
        'member_id'    => 'mem_alice',
        'email'        => $email,
        'product_slug' => 'camp-ai-global',
        'type'         => 'cart',
        'amount'       => 1999,
        'total'        => 1999,
        'currency'     => 'CNY',
        'status'       => 'pending',
        'items'        => [['id' => 'camp-ai-global', 'type' => 'course', 'name' => 'AI 出海训练营']],
        'created_at'   => date('Y-m-d H:i:s'),
    ],
]);
pf_order_create(['order_no' => 'cart_ALICE_1', 'email' => $email, 'product_slug' => 'camp-ai-global', 'amount' => 1999, 'channel' => 'alipay_rsa2']);
pf_order_mark_paid('cart_ALICE_1');
pf_subscription_create(['member_id' => 'mem_alice', 'email' => $email, 'product_slug' => 'pro_monthly', 'plan_days' => 30, 'amount' => 99, 'channel' => 'alipay_rsa2']);

// LearnFlow Enrollment + Checkin
lf_enrollment_upsert($email, 'camp-ai-global', 'active', ['order_no' => 'cart_ALICE_1']);
$camp = lf_camp_save(['title' => 'AI 出海第一期训练营', 'course_slug' => 'camp-ai-global', 'start_date' => date('Y-m-d')]);
lf_checkin_submit((string)($camp['camp']['id'] ?? 'camp1'), $email, 1, '完成 Day 1 出海定位作业');

// UserLoop Journey Loop + Pending Action
ul_loop_trigger($email, 'cart_abandon_rescue', ['page' => 'ai-global-camp']);
ul_decision_submit([
    'canonical_id' => $email, 'stage' => 'consideration', 'action_type' => 'camp_invite',
    'channel' => 'email', 'audience_size' => 25, 'subject' => 'AI 出海训练营开营邀请', 'body' => '欢迎加入',
], ['local_hour' => 10, 'skip_frequency_cap' => true]);

// 异常单（供 Mainline 验证）
pf_exception_open('cart_ALICE_1', 'manual_flagged', '测试异常提醒入主线', 'high', 'tester');

// ═══════════════════════════════════════════════════════════════════════════
// 1. 九类统一业务对象目录与查询
// ═══════════════════════════════════════════════════════════════════════════
echo "── 1. 九类统一业务对象目录与查询 ──\n";
$cat = uo_catalog();
$expectedTypes = ['Person', 'Asset', 'Campaign', 'Page', 'Journey', 'Order', 'Entitlement', 'Insight', 'Action'];
p3_ok(count($cat) === 9 && array_keys($cat) === $expectedTypes, 'uo_catalog 精确定义全部 9 类统一业务对象');

$ov = uo_overview();
foreach ($expectedTypes as $tp) {
    $q = uo_query($tp, ['limit' => 20]);
    p3_ok(!empty($q['ok']) && $q['count'] >= 1, "uo_query('{$tp}') 返回标准对象信封（count={$q['count']}）");
    p3_ok(($ov['objects'][$tp]['total'] ?? 0) >= 1 && !empty($cat[$tp]['owner']), "{$tp} 具备明确权威写主且计入全域快照");
}

$badQ = uo_query('NonExistent');
p3_ok(empty($badQ['ok']), '非法对象类型查询被明确拒绝');

// ═══════════════════════════════════════════════════════════════════════════
// 2. 客户完整 360° 图谱与跨产品时间线
// ═══════════════════════════════════════════════════════════════════════════
echo "\n── 2. 客户完整 360° 图谱与跨产品时间线 ──\n";
$graph = uo_person_graph($email);
p3_ok(is_array($graph) && in_array($email, $graph['person']['emails'], true), 'uo_person_graph 精准解析客户主身份');
p3_ok($graph['summary']['orders']['count'] === 1 && $graph['summary']['orders']['total'] === 1999.0, 'Person 消费汇总严格去重（cart_ALICE_1 不重复统计）');
p3_ok(count($graph['entitlements']) >= 3, 'Person 关联全部统一权益（订阅 + PayFlow 权益 + LearnFlow 学籍）');
p3_ok(count($graph['journeys']) >= 1 && count($graph['actions']) >= 1, 'Person 关联 UserLoop 旅程与 AI 行动提案');

$tlTypes = array_values(array_unique(array_column($graph['timeline'], 'type')));
p3_ok(in_array('交易', $tlTypes, true) && in_array('交付', $tlTypes, true) && in_array('学院', $tlTypes, true) && in_array('旅程', $tlTypes, true) && in_array('AI 行动', $tlTypes, true),
    '统一时间线串联完整闭环：交易 → 交付 → 学院 → 旅程 → AI 行动');

// 即使未在 members/crm 注册，仅靠 PayFlow 订单邮箱也能被 og_person 解析
pf_order_create(['order_no' => 'PF-ONLY-99', 'email' => 'guest-buyer@example.com', 'product_slug' => 'ebook-1', 'amount' => 49, 'channel' => 'manual']);
$pfOnlyPerson = og_person('guest-buyer@example.com');
p3_ok(is_array($pfOnlyPerson) && in_array('payflow', $pfOnlyPerson['channels'], true), '仅在 PayFlow 下单的新客也可被 og_person() 统一解析');

// ═══════════════════════════════════════════════════════════════════════════
// 3. 跨产品 AI 目标编排（dry-run 与带审批门落盘）
// ═══════════════════════════════════════════════════════════════════════════
echo "\n── 3. 跨产品 AI 目标编排 ──\n";
$goalText = '帮我把最近关注 AI 出海的潜在客户，转化为下个月训练营的付费学员，目标营收 10 万元';
$dryPlan = uo_orchestrate_goal($goalText, ['keyword' => 'AI', 'product_slug' => 'camp-ai-global', 'materialize_actions' => false]);
p3_ok(!empty($dryPlan['ok']) && $dryPlan['target_revenue'] === 100000.0 && $dryPlan['mode'] === 'dry_run', 'dry_run 目标编排准确解析 10 万元目标且不写业务库');
p3_ok(count($dryPlan['steps']) === 8 && !empty($dryPlan['human_approval_steps']), '编排计划覆盖 TIPS 8 步闭环并显式标出人工审批门');
p3_ok($dryPlan['materialized']['mflow_task_id'] === '' && $dryPlan['materialized']['approval_decision_id'] === '', 'dry_run 模式零副作用');

$matPlan = uo_orchestrate_goal($goalText, ['keyword' => 'AI', 'product_slug' => 'camp-ai-global', 'materialize_actions' => true, 'operator' => 'ceo']);
p3_ok($matPlan['mode'] === 'materialized_with_approval_gate' && $matPlan['materialized']['mflow_task_id'] !== '' && $matPlan['materialized']['approval_decision_id'] !== '',
    'materialize_actions=true 生成 MFlow 选题草稿 + 待审批 AI 提案并落盘审计');

// ═══════════════════════════════════════════════════════════════════════════
// 4. MCP 工具 / AgentRuntime / 今日主线联动
// ═══════════════════════════════════════════════════════════════════════════
echo "\n── 4. MCP / AgentRuntime / 今日主线统一对象接线 ──\n";
$mcpNames = array_column(mcp_tools(), 'name');
$mcpMeta = mcp_tool_meta();
foreach (['objects_catalog' => 'read', 'objects_query' => 'read', 'person_360' => 'read', 'goal_orchestrate' => 'write'] as $tn => $sc) {
    p3_ok(in_array($tn, $mcpNames, true) && ($mcpMeta[$tn][0] ?? '') === $sc, "MCP 注册并治理 {$tn} (scope={$sc})");
}

$agTools = agent_tools();
foreach (['object_catalog', 'object_query', 'person_360', 'orchestrate_goal'] as $at) {
    p3_ok(isset($agTools[$at]) && is_callable($agTools[$at]['invoke']), "AgentRuntime 接入统一对象工具 {$at}");
}
$agCall = ($agTools['person_360']['invoke'])(['id' => $email]);
p3_ok(!empty($agCall['ok']) && ($agCall['result']['summary']['orders']['total'] ?? 0) === 1999.0, 'AgentRuntime 调用 person_360 返回准确 360° 客户事实');

$mlItems = mainline_items(['all' => true]);
$mlIds = array_column($mlItems, 'id');
p3_ok(in_array('uo:order_exceptions', $mlIds, true) && in_array('uo:pending_actions', $mlIds, true) && in_array('uo:high_insights', $mlIds, true),
    '今日主线（Mainline）自动汇入 Order 异常、Action 待审与 Insight 高优情报');

// 清理临时目录
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmpDir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
foreach ($it as $f) {
    $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
}
@rmdir($tmpDir);

echo "\n结果：{$pass} 通过，{$fail} 失败\n";
exit($fail === 0 ? 0 : 1);
