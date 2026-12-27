<?php
declare(strict_types=1);
/**
 * V5 Golden Journey E2E ③：B2B / SaaS 商业增长包
 *
 * 带 UTM 投放页 → 留资进 CRM 公海并打分 → UserLoop 培育 + 客户 360 报价链接 →
 * 成单回传 CAPI 与多触点归因
 */
require_once __DIR__ . '/persona_e2e_helpers.php';

$boot = e2e_boot('b2b');
$root = $boot['root'];
echo "=== V5 E2E ③ B2B / SaaS 商业增长包 Golden Journey ===\n";

$w = e2e_open_workspace('b2b', 'buyer@acme.cn', '王增长', 'Acme Growth E2E');
$wsId = $w['ws_id'];
$token = $w['token'];
$tenant = $w['tenant'];

e2e_ok(!empty($w['redeem']['ok']) && str_starts_with($w['code'], 'INV-B2B-'), '邀请码 INV-B2B-XXXX 兑换并开通工作空间：' . $w['code']);
e2e_ok(is_file($tenant . '/launch/demo.json') && is_file($tenant . '/settings.json'), 'B2B 演示线索/报价/订单已装配进隔离 tenant');
$seedOnb = json_read($tenant . '/onboarding.json');
e2e_ok(count((array)($seedOnb['first_win_steps'] ?? [])) === 4, 'B2B 首个 5 分钟首胜引导 4 步已写入');
e2e_ok(!empty(workspace_boundary_report($wsId)['ok']), 'workspace 隔离边界全部通过');

$pre = launch_telemetry_funnel();
$row = null;
foreach ($pre['workspaces'] as $r) if (($r['id'] ?? '') === $wsId) $row = $r;
e2e_ok(is_array($row) && !empty($row['stages']['activated']['reached']) && empty($row['stages']['audience_or_lead']['reached']) && empty($row['stages']['first_order']['reached']), '开通初期：演示 B2B 线索与 demo 订单不点亮真实漏斗');

$body = <<<'BODY'
require_once $root . '/lib/WebsFlowStudio.php';
require_once $root . '/lib/CrmSystem.php';
require_once $root . '/lib/CdpSystem.php';
require_once $root . '/lib/UserLoopEngine.php';
require_once $root . '/lib/QuoteSystem.php';
require_once $root . '/lib/PayFlowCommerce.php';
require_once $root . '/lib/AttributionModel.php';
require_once $root . '/lib/ConversionApi.php';
require_once $root . '/lib/LaunchTelemetry.php';

$leadEmail = 'buyer@acme.cn';

// 1) 带 UTM 参数的投放落地页
$page = wf_save_page([
    'slug' => 'b2b-e2e-utm',
    'title' => 'Acme 增长方案 · UTM 投放页',
    'template_id' => 'lead-magnet',
    'status' => 'published',
    'blocks' => [['type' => 'hero', 'title' => '把每一条线索变成可追踪的商机']],
]);
$result['landing_ok'] = !empty($page['ok']) && (string)($page['page']['slug'] ?? '') === 'b2b-e2e-utm';

// 2) 投放页留资：CDP 行为 + CRM 公海自动打分/阶段推进/跟进
$isNewLead = crm_ensure_lead($leadEmail, '王采购', '13900001111');
crm_update_lead($leadEmail, [
    'source' => 'google-ads',
    'utm_source' => 'google-ads',
    'utm_medium' => 'cpc',
    'utm_campaign' => 'b2b-q4',
    'company' => 'Acme 科技',
    'tags' => ['utm:google-ads', 'campaign:b2b-q4'],
]);
$tracked = CdpSystem::track('form_submit', [
    'email' => $leadEmail,
    'name' => '王采购',
    'phone' => '13900001111',
    'company' => 'Acme 科技',
    'source' => 'b2b-e2e-utm',
    'utm_source' => 'google-ads',
    'utm_medium' => 'cpc',
    'utm_campaign' => 'b2b-q4',
    'channel' => 'google-ads',
], 'vis-b2b-e2e');
crm_add_followup($leadEmail, '已发送 B2B 案例与 Demo 邀请', 'sales-e2e');
crm_convert($leadEmail, 'qualified', 19800, date('Y-m-d', strtotime('+30 days')));
$score = crm_score($leadEmail, 12);
$leadAfter = crm_get()['leads'][$leadEmail] ?? [];
$result['crm'] = [
    'tracked' => (bool)$tracked,
    'stage' => (string)($leadAfter['stage'] ?? ''),
    'score' => (int)$score,
    'value' => (float)($leadAfter['value'] ?? 0),
    'followups' => count((array)($leadAfter['follow_ups'] ?? [])),
];

// 3) UserLoop 线索培育：自动打标签并触达一轮
$loop = ulo_loop_create([
    'name' => 'B2B E2E 线索培育',
    'audience' => ['type' => 'all'],
    'action' => ['type' => 'add_tag', 'tag' => 'b2b-nurture'],
    'goal_event' => 'purchase',
    'window_days' => 14,
], 'b2b-e2e');
$loopId = (string)($loop['loop']['id'] ?? '');
$round = $loopId !== '' ? ulo_loop_run_round($loopId, ['max_touch' => 10, 'operator' => 'b2b-e2e']) : ['ok' => false];
$result['nurture'] = [
    'loop_created' => !empty($loop['ok']),
    'round_ok' => !empty($round['ok']),
    'touched' => (int)($round['round']['touched_count'] ?? 0),
];

// 4) 客户 360 路径 + 定制报价链接
AttributionModel::addTouchpoint(['user_id' => $leadEmail, 'source' => 'google-ads', 'medium' => 'cpc', 'campaign' => 'b2b-q4', 'page' => '/b2b-e2e-utm', 'event' => 'pageview']);
AttributionModel::addTouchpoint(['user_id' => $leadEmail, 'source' => 'linkedin', 'medium' => 'social', 'campaign' => 'b2b-q4', 'page' => '/b2b-case', 'event' => 'pageview']);
AttributionModel::addTouchpoint(['user_id' => $leadEmail, 'source' => 'newsletter', 'medium' => 'email', 'campaign' => 'b2b-nurture', 'page' => '/email/click', 'event' => 'email_click']);
$quote = quote_create([
    'title' => 'Acme 商业增长年度方案',
    'email' => $leadEmail,
    'customer' => 'Acme 科技',
    'amount' => 19800,
    'items' => [['name' => '商业增长年度方案', 'qty' => 1, 'price' => 19800]],
    'note' => 'E2E 定制报价',
    'expires_at' => date('Y-m-d', strtotime('+14 days')),
]);
$payUrl = (string)($quote['pay_url'] ?? '');
$token = (string)($quote['order']['pay_token'] ?? '');
$quoteBack = $token !== '' ? quote_get_by_token($token) : null;
$result['quote'] = [
    'ok' => !empty($quote['ok']),
    'pay_url_ok' => str_contains($payUrl, '/pay?t='),
    'token_lookup' => is_array($quoteBack) && (float)($quoteBack['amount'] ?? 0) === 19800.0,
    'customer_360_paths' => count(AttributionModel::getUserTouchpoints($leadEmail)),
];

// 5) 成单：支付成功 → 自动 CAPI 回传 + 购买触点归因 + 客户 360 成交
$ord = pf_order_create([
    'email' => $leadEmail,
    'product_slug' => 'b2b-e2e-growth-plan',
    'amount' => 19800,
    'currency' => 'CNY',
    'channel' => 'manual',
    'delivery_type' => 'service',
    'campaign_id' => 'b2b-q4',
]);
$orderNo = (string)($ord['order']['order_no'] ?? '');
$paid = $orderNo !== '' ? pf_order_mark_paid($orderNo, [
    'visitor_id' => 'vis-b2b-e2e',
    'utm_source' => 'google-ads',
    'utm_medium' => 'cpc',
    'click_id' => 'click-e2e-001',
    'phone' => '13900001111',
    'reason' => 'e2e-win',
]) : ['ok' => false];
$customer = crm_to_customer($leadEmail, ['plan_type' => 'saas', 'arr' => 19800, 'company' => 'Acme 科技', 'notes' => 'E2E 成交']);
$convList = json_read(DATA_DIR . '/conversion_events.json');
$conv = is_array($convList) && $convList !== [] ? $convList[count($convList) - 1] : [];
$convProcess = conv_process();
$linear = AttributionModel::calculate('linear', $leadEmail);
$first = AttributionModel::calculate('first_touch', $leadEmail);
$result['win'] = [
    'order_paid' => $orderNo !== '' && !empty($paid['ok']) && ($paid['order']['status'] ?? '') === 'paid',
    'entitlement_active' => !empty(pf_entitlement_get($leadEmail)['active']),
    'customer_ok' => is_array($customer) && ($customer['email'] ?? '') === $leadEmail && ($customer['arr'] ?? 0) == 19800,
    'capi_event' => (string)($conv['event_name'] ?? ''),
    'capi_order' => (string)($conv['order_id'] ?? '') === $orderNo,
    'capi_email_hash_ok' => ($conv['email_hash'] ?? '') === hash('sha256', $leadEmail),
    'capi_value' => (float)($conv['value'] ?? 0),
    'capi_skipped' => (string)($convProcess['skipped'] ?? ''),
    'linear' => $linear,
    'linear_sum' => round(array_sum($linear), 2),
    'first_source' => (string)(array_key_first($first) ?? ''),
    'touch_count' => count(AttributionModel::getUserTouchpoints($leadEmail)),
    'models' => count(AttributionModel::models()),
];

$funnel = launch_telemetry_funnel();
$mine = null;
foreach ($funnel['workspaces'] as $r) if (($r['id'] ?? '') === $wsId) $mine = $r;
$result['stages'] = is_array($mine) ? array_keys(array_filter((array)$mine['stages'], static fn($s) => !empty($s['reached']))) : [];
$result['usage'] = workspace_get($wsId)['usage'] ?? [];
BODY;

$out = e2e_ws_exec($root, $boot['data'], $boot['upload'], $wsId, $token, 'buyer@acme.cn', '王增长', $body);

e2e_ok(!empty($out['landing_ok']), 'WebsFlow 发布带 UTM 参数的 B2B 投放落地页');
e2e_ok(!empty($out['crm']['tracked']) && ($out['crm']['stage'] ?? '') === 'qualified' && (int)$out['crm']['score'] >= 60, '访客留资自动进入 CRM 公海并推进到 qualified（评分 ' . (int)($out['crm']['score'] ?? 0) . '）');
e2e_ok((float)($out['crm']['value'] ?? 0) === 19800.0 && (int)($out['crm']['followups'] ?? 0) >= 1, 'CRM 记录商机金额与销售跟进');
e2e_ok(!empty($out['nurture']['loop_created']) && !empty($out['nurture']['round_ok']) && (int)($out['nurture']['touched'] ?? 0) >= 1, 'UserLoop 按阶段自动培育线索（touched ' . (int)($out['nurture']['touched'] ?? 0) . '）');
e2e_ok(!empty($out['quote']['ok']) && !empty($out['quote']['pay_url_ok']) && !empty($out['quote']['token_lookup']), '生成客户定制报价链接并可按 token 回查收款单');
e2e_ok((int)($out['quote']['customer_360_paths'] ?? 0) === 3, '客户 360° 可查看 3 条跨渠道触点路径');
e2e_ok(!empty($out['win']['order_paid']) && !empty($out['win']['entitlement_active']) && !empty($out['win']['customer_ok']), '成单支付成功、自动开通权益并沉淀为客户 360 档案');
e2e_ok(($out['win']['capi_event'] ?? '') === 'purchase' && !empty($out['win']['capi_order']) && !empty($out['win']['capi_email_hash_ok']) && (float)($out['win']['capi_value'] ?? 0) === 19800.0, '成单自动回传 CAPI purchase（PII 已 SHA256 哈希，金额 19800）');
e2e_ok(($out['win']['capi_skipped'] ?? '') === 'no_enabled_platform', 'CAPI worker 在未配置广告平台时安全跳过（不报错）');
$linear = (array)($out['win']['linear'] ?? []);
e2e_ok(count($linear) >= 3 && abs((float)($out['win']['linear_sum'] ?? 0) - 100.0) < 0.05 && !empty($out['win']['first_source']), '多触点归因 linear 覆盖 3+ 渠道且权重合计 100%（first=' . (string)($out['win']['first_source'] ?? '') . '）');
e2e_ok((int)($out['win']['touch_count'] ?? 0) >= 4 && (int)($out['win']['models'] ?? 0) === 6, '购买触点自动写入归因轨迹（6 种归因模型可用）');
$stages = (array)$out['stages'];
e2e_ok(in_array('activated', $stages, true) && in_array('first_output', $stages, true) && in_array('audience_or_lead', $stages, true) && in_array('first_order', $stages, true), '漏斗点亮：激活 → 首产出 → 线索 → 首单');
e2e_ok((int)($out['usage']['landing_pages'] ?? 0) === 1 && (int)($out['usage']['orders'] ?? 0) === 1, '独立配额统计正确：1 落地页 / 1 订单');

e2e_finish($boot['tmp']);
