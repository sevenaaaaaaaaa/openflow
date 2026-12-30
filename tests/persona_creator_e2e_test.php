<?php
declare(strict_types=1);
/**
 * V5 Golden Journey E2E ②：达人变现包（Creator）
 *
 * 个人主页/领资料页 → 粉丝留资进 UserLoop 培育 → 售卖课程/1v1 咨询/付费专栏 → 老学员分销码带新赚佣金
 */
require_once __DIR__ . '/persona_e2e_helpers.php';

$boot = e2e_boot('creator');
$root = $boot['root'];
echo "=== V5 E2E ② 达人变现包 Golden Journey ===\n";

$w = e2e_open_workspace('creator', 'creator-e2e@creatorhub.cn', '夏老师', 'Creator E2E Studio');
$wsId = $w['ws_id'];
$token = $w['token'];
$tenant = $w['tenant'];

e2e_ok(!empty($w['redeem']['ok']) && str_starts_with($w['code'], 'INV-CREATOR-'), '邀请码 INV-CREATOR-XXXX 兑换并开通工作空间：' . $w['code']);
e2e_ok(is_file($tenant . '/launch/demo.json') && is_file($tenant . '/settings.json'), '达人演示数据已装配进隔离 tenant');
$seedOnb = json_read($tenant . '/onboarding.json');
e2e_ok(count((array)($seedOnb['first_win_steps'] ?? [])) === 4 && count((array)($seedOnb['golden_journey'] ?? [])) === 4, '首胜引导 4 步 + 黄金路径 4 步按达人包写入');
$boundary = workspace_boundary_report($wsId);
e2e_ok(!empty($boundary['ok']), 'workspace 隔离边界全部通过');

$pre = launch_telemetry_funnel();
$row = null;
foreach ($pre['workspaces'] as $r) if (($r['id'] ?? '') === $wsId) $row = $r;
e2e_ok(is_array($row) && !empty($row['stages']['activated']['reached']) && empty($row['stages']['first_output']['reached']) && empty($row['stages']['audience_or_lead']['reached']) && empty($row['stages']['first_order']['reached']), '开通初期演示粉丝/demo 订单/演示课程不点亮真实漏斗');

$body = <<<'BODY'
require_once $root . '/lib/WebsFlowStudio.php';
require_once $root . '/lib/CrmSystem.php';
require_once $root . '/lib/CdpSystem.php';
require_once $root . '/lib/UserLoopEngine.php';
require_once $root . '/lib/PayFlowCommerce.php';
require_once $root . '/lib/LearnFlowAcademy.php';
require_once $root . '/lib/ConsultationSystem.php';
require_once $root . '/lib/LaunchTelemetry.php';

// E2E：模拟邮件通道已配置、真实发出（ae_deliver_message 优先使用 of_mail_deliver 注入点）。
// 不注入时邮件只会落入发件队列，按新口径不得计为触达。
function of_mail_deliver(string $to, string $subject, string $body): bool { return true; }

$fanEmail = 'fan-e2e@fansite.cn';
$oldStudent = 'old.student@fansite.cn';

// 1) 达人聚合个人主页 + 领资料页
$home = wf_save_page([
    'slug' => 'creator-e2e-home',
    'title' => '夏老师 · 达人主页',
    'template_id' => 'course-sales',
    'status' => 'published',
    'blocks' => [['type' => 'hero', 'title' => '关注我，领取这份实战资料包']],
]);
$magnet = wf_save_page([
    'slug' => 'creator-e2e-leadmagnet',
    'title' => '领资料 · 粉丝留资页',
    'template_id' => 'lead-magnet',
    'status' => 'published',
    'blocks' => [['type' => 'form', 'title' => '留下邮箱，领取资料包']],
]);
$result['pages'] = [
    'home' => !empty($home['ok']) && (string)($home['page']['slug'] ?? '') === 'creator-e2e-home',
    'magnet' => !empty($magnet['ok']) && (string)($magnet['page']['slug'] ?? '') === 'creator-e2e-leadmagnet',
];

// 2) 粉丝留资 → CRM + CDP 画像 → 自动进入 UserLoop 培育并跑第一轮触达
$lead = crm_ensure_lead($fanEmail, '粉丝小夏', '13800138000');
crm_update_lead($fanEmail, ['source' => 'creator-e2e-leadmagnet', 'utm_source' => 'xiaohongshu', 'utm_campaign' => 'creator-e2e', 'tags' => ['creator-lead']]);
crm_add_followup($fanEmail, '已通过企微发送资料包', 'creator-e2e');
$score = crm_score($fanEmail, 15);
$tracked = CdpSystem::track('form_submit', [
    'email' => $fanEmail,
    'name' => '粉丝小夏',
    'phone' => '13800138000',
    'source' => 'creator-e2e-leadmagnet',
    'utm_source' => 'xiaohongshu',
    'utm_campaign' => 'creator-e2e',
    'channel' => 'xiaohongshu',
], 'vis-fan-creator-e2e');
$loop = ulo_loop_create([
    'name' => 'Creator E2E 粉丝欢迎培育',
    'audience' => ['type' => 'all'],
    'action' => ['type' => 'send_email', 'subject' => '欢迎来到我的主页', 'body' => '你好 {name}，这是你领取的实战资料包。'],
    'goal_event' => 'purchase',
    'window_days' => 7,
    'source' => 'manual',
], 'creator-e2e');
$loopId = (string)($loop['loop']['id'] ?? '');
$round = $loopId !== '' ? ulo_loop_run_round($loopId, ['max_touch' => 10, 'operator' => 'creator-e2e']) : ['ok' => false];
$touched = (int)($round['round']['touched_count'] ?? 0);
$result['lead'] = [
    'crm_ok' => isset($lead['email']) && $lead['email'] === $fanEmail,
    'score' => $score,
    'cdp_tracked' => (bool)$tracked,
    'loop_created' => !empty($loop['ok']),
    'loop_round_ok' => !empty($round['ok']),
    'loop_touched' => $touched,
    'loop_targeted_email' => (bool)array_filter((array)($round['round']['touched'] ?? []), static fn($u) => ($u['email'] ?? '') === $fanEmail),
];

// 3a) 卖课：粉丝报名课程，老学员已结业
$enroll = lf_enrollment_upsert($fanEmail, 'creator-e2e-course', 'active', ['source' => 'e2e', 'course_title' => '7 天达人变现训练营']);
$oldEnroll = lf_enrollment_upsert($oldStudent, 'creator-e2e-course', 'completed', ['source' => 'e2e', 'course_title' => '7 天达人变现训练营', 'student_name' => '老学员']);
$oldList = lf_enrollment_list($oldStudent, 'creator-e2e-course');

// 3b) 1v1 咨询：导师 + 预约 + 支付
con_mentor_save(['id' => 'mentor-e2e', 'name' => '夏老师 1v1', 'title' => '达人变现教练', 'price' => 699, 'bio' => 'E2E 导师', 'slots' => ['19:30-21:00']]);
$book = con_create_booking(['id' => 'mem-fan-e2e', 'name' => '粉丝小夏', 'email' => $fanEmail], 'mentor-e2e', ['goal' => '跑通达人生意', 'slots' => ['19:30-21:00']]);
$bookingId = (string)($book['booking']['id'] ?? '');
if ($bookingId !== '') con_booking_update($bookingId, ['status' => 'approved']);
$consultPaid = $bookingId !== '' ? con_mark_paid($bookingId, 'manual') : false;
$bookingAfter = $bookingId !== '' ? con_booking($bookingId) : null;

// 3c) 付费专栏：PayFlow 订阅
$sub = pf_subscription_create([
    'email' => $fanEmail,
    'product_slug' => 'creator-paid-column',
    'amount' => 29,
    'plan_days' => 30,
    'channel' => 'manual',
    'source' => 'creator-e2e',
]);
$ent = pf_entitlement_get($fanEmail);

// 4) 课程成交走 PayFlow，带老学员分销码 → 自动生成冻结佣金；老学员可查 /partner 业绩
$ord = pf_order_create([
    'email' => $fanEmail,
    'product_slug' => 'creator-e2e-course',
    'amount' => 199,
    'currency' => 'CNY',
    'channel' => 'manual',
    'delivery_type' => 'course',
    'ref_code' => 'STUDENT-OLDTAN',
]);
$orderNo = (string)($ord['order']['order_no'] ?? '');
$paid = $orderNo !== '' ? pf_order_mark_paid($orderNo, ['partner_email' => $oldStudent, 'reason' => 'e2e-verify']) : ['ok' => false];
$partner = pf_partner_summary('STUDENT-OLDTAN');
$result['sell'] = [
    'course_enrolled' => !empty($enroll['ok']) && count($oldList) === 1 && ($oldList[0]['status'] ?? '') === 'completed',
    'consult_paid' => $consultPaid && is_array($bookingAfter) && ($bookingAfter['status'] ?? '') === 'paid',
    'subscription_active' => !empty($sub['ok']) && ($sub['subscription']['status'] ?? '') === 'active' && !empty($ent['active']),
    'order_paid' => $orderNo !== '' && !empty($paid['ok']) && ($paid['order']['status'] ?? '') === 'paid',
    'order_no' => $orderNo,
    'commission_status' => (string)($paid['commission']['status'] ?? ''),
    'commission_amount' => (float)($paid['commission']['commission_amount'] ?? 0),
    'partner_orders' => (int)($partner['orders_count'] ?? 0),
    'partner_frozen' => (float)($partner['frozen'] ?? 0),
    'partner_gmv' => (float)($partner['total_gmv'] ?? 0),
];

$funnel = launch_telemetry_funnel();
$mine = null;
foreach ($funnel['workspaces'] as $r) if (($r['id'] ?? '') === $wsId) $mine = $r;
$result['stages'] = is_array($mine) ? array_keys(array_filter((array)$mine['stages'], static fn($s) => !empty($s['reached']))) : [];
$result['usage'] = workspace_get($wsId)['usage'] ?? [];
BODY;

$out = e2e_ws_exec($root, $boot['data'], $boot['upload'], $wsId, $token, 'creator-e2e@creatorhub.cn', '夏老师', $body);

e2e_ok(!empty($out['pages']['home']) && !empty($out['pages']['magnet']), '搭建达人聚合主页与领资料页（WebsFlow 已发布）');
e2e_ok(!empty($out['lead']['crm_ok']) && (int)$out['lead']['score'] >= 35, '粉丝留资进入 CRM 并获得线索评分：' . (int)($out['lead']['score'] ?? 0));
e2e_ok(!empty($out['lead']['cdp_tracked']), '粉丝留资写入 CDP 画像（form_submit）');
e2e_ok(!empty($out['lead']['loop_created']) && !empty($out['lead']['loop_round_ok']) && (int)$out['lead']['loop_touched'] >= 1 && !empty($out['lead']['loop_targeted_email']), '粉丝自动沉淀进 UserLoop 并成功触达欢迎邮件（touched ' . (int)($out['lead']['loop_touched'] ?? 0) . '）');
e2e_ok(!empty($out['sell']['course_enrolled']), 'LearnFlow 学院：新学员在读 + 老学员已结业');
e2e_ok(!empty($out['sell']['consult_paid']), '1v1 咨询：预约创建并完成支付');
e2e_ok(!empty($out['sell']['subscription_active']), '付费专栏：PayFlow 订阅生效且自动开通权益');
e2e_ok(!empty($out['sell']['order_paid']) && ($out['sell']['commission_status'] ?? '') === 'frozen' && abs((float)$out['sell']['commission_amount'] - 39.8) < 0.01, '课程成交自动记录老学员分销佣金（¥39.80 冻结中）');
e2e_ok((int)$out['sell']['partner_orders'] === 1 && abs((float)$out['sell']['partner_frozen'] - 39.8) < 0.01 && abs((float)$out['sell']['partner_gmv'] - 199) < 0.01, '/partner 业绩汇总可查到老学员分销单与冻结佣金');
$stages = (array)$out['stages'];
e2e_ok(in_array('activated', $stages, true) && in_array('first_output', $stages, true) && in_array('audience_or_lead', $stages, true) && in_array('first_order', $stages, true), '漏斗点亮：激活 → 首产出 → 真实粉丝线索 → 首笔订单');
e2e_ok((int)($out['usage']['landing_pages'] ?? 0) === 2 && (int)($out['usage']['orders'] ?? 0) === 1, '独立配额统计正确：2 落地页 / 1 订单');

e2e_finish($boot['tmp']);
