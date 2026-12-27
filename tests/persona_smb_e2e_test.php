<?php
declare(strict_types=1);
/**
 * V5 Golden Journey E2E ⑤：国内小微增长包（SMB）
 *
 * 公众号/企微活码扫码留资 → 企微/模板消息跟进 → 支付宝/微信收款（买断 + 复购）→ 营收与复购看板
 */
require_once __DIR__ . '/persona_e2e_helpers.php';

$boot = e2e_boot('smb');
$root = $boot['root'];
echo "=== V5 E2E ⑤ 国内小微增长包 Golden Journey ===\n";

$w = e2e_open_workspace('smb', 'boss@localfans.cn', '陈老板', '本地门店 E2E');
$wsId = $w['ws_id'];
$token = $w['token'];
$tenant = $w['tenant'];

e2e_ok(!empty($w['redeem']['ok']) && str_starts_with($w['code'], 'INV-SMB-'), '邀请码 INV-SMB-XXXX 兑换并开通工作空间：' . $w['code']);
e2e_ok(is_file($tenant . '/launch/demo.json'), '小微演示数据（门店活动页、会员卡、微信线索与 demo 订单）已装配进隔离 tenant');
$seedOnb = json_read($tenant . '/onboarding.json');
e2e_ok(count((array)($seedOnb['first_win_steps'] ?? [])) === 4 && ($seedOnb['persona_pack'] ?? '') === 'smb', 'SMB 首胜引导 4 步已按小微人群包写入');
e2e_ok(!empty(workspace_boundary_report($wsId)['ok']), 'workspace 隔离边界全部通过');

$pre = launch_telemetry_funnel();
$row = null;
foreach ($pre['workspaces'] as $r) if (($r['id'] ?? '') === $wsId) $row = $r;
e2e_ok(is_array($row) && !empty($row['stages']['activated']['reached']) && empty($row['stages']['audience_or_lead']['reached']) && empty($row['stages']['first_order']['reached']), '开通初期：演示到店客与 demo 订单不点亮真实漏斗');

$body = <<<'BODY'
require_once $root . '/lib/WebsFlowStudio.php';
require_once $root . '/lib/QrTrack.php';
require_once $root . '/lib/CrmSystem.php';
require_once $root . '/lib/CdpSystem.php';
require_once $root . '/lib/UserLoopEngine.php';
require_once $root . '/lib/PayFlowCommerce.php';
require_once $root . '/lib/PaymentChannel.php';
require_once $root . '/lib/Database.php';
require_once $root . '/lib/WechatMp.php';
require_once $root . '/lib/Wecom.php';
require_once $root . '/lib/CreatorGrowth.php';
require_once $root . '/lib/LaunchTelemetry.php';

$leadEmail = 'wang@localfans.cn';

// 1) 中文行业落地页模板（门店服务预约）
$page = wf_save_page([
    'slug' => 'smb-e2e-store',
    'title' => '陈记门店 · 到店福利活动页',
    'template_id' => 'service-booking',
    'status' => 'published',
    'blocks' => [['type' => 'hero', 'title' => '扫码领到店福利，加企微预约']],
]);
$result['landing_ok'] = !empty($page['ok']) && (string)($page['page']['slug'] ?? '') === 'smb-e2e-store';

// 2) 公众号/企微活码扫码留资
qr_track_scan('smb-e2e-qr', '/smb-e2e-store', '127.0.0.1', 'MicroMessenger/8.0');
qr_track_register('smb-e2e-qr', 'mem-smb-e2e-001');
$qrStats = qr_track_stats('smb-e2e-qr');
$qrAll = qr_track_all();

// 3) 微信生态凭据（公众号 + 企微）就绪；粉丝扫码后进 CRM/CDP 并自动跟进
json_write(DATA_DIR . '/wechat.json', [
    'mp' => ['appid' => 'wx-e2e-appid', 'secret' => 'wx-e2e-secret'],
    'wecom' => ['corp_id' => 'ww-e2e-corp', 'secret' => 'ww-e2e-secret', 'agent_id' => '1000002'],
]);
$mpCfg = WechatMp::config();
$wecomReady = Wecom::configured();
$lead = crm_ensure_lead($leadEmail, '王女士', '13800138001');
crm_update_lead($leadEmail, ['source' => 'wechat-qr', 'utm_source' => 'wechat-qr', 'utm_campaign' => 'smb-e2e', 'tags' => ['扫码到店', '企微好友']]);
$tracked = CdpSystem::track('form_submit', [
    'email' => $leadEmail,
    'name' => '王女士',
    'phone' => '13800138001',
    'source' => 'wechat-qr',
    'utm_source' => 'wechat-qr',
    'utm_campaign' => 'smb-e2e',
    'channel' => 'wechat',
    'qr_id' => 'smb-e2e-qr',
], 'vis-smb-e2e');
crm_add_followup($leadEmail, '企微自动打招呼：发送到店福利并邀约预约时间', 'wecom-e2e');
$score = crm_score($leadEmail, 10);
$loop = ulo_loop_create([
    'name' => 'SMB E2E 扫码客企微培育',
    'audience' => ['type' => 'all'],
    'action' => ['type' => 'add_tag', 'tag' => 'smb-wechat-followup'],
    'goal_event' => 'purchase',
    'window_days' => 14,
], 'smb-e2e');
$loopId = (string)($loop['loop']['id'] ?? '');
$round = $loopId !== '' ? ulo_loop_run_round($loopId, ['max_touch' => 10, 'operator' => 'smb-e2e']) : ['ok' => false];

// 4) 国内支付通道配置 + 支付宝/微信收款（首购买断 + 老客复购）
payment_channels_save([
    'alipay' => ['enabled' => true, 'params' => [
        'app_id' => 'ali-e2e-app', 'private_key' => 'pk-e2e', 'public_key' => 'pub-e2e',
        'gateway' => 'https://openapi.alipay.com/gateway.do',
    ]],
]);
$alipayReady = payment_channel_ready('alipay');
$ord1 = pf_order_create([
    'email' => $leadEmail,
    'product_slug' => 'smb-e2e-member-card',
    'amount' => 399,
    'currency' => 'CNY',
    'channel' => 'alipay_rsa2',
    'delivery_type' => 'membership',
]);
$no1 = (string)($ord1['order']['order_no'] ?? '');
$paid1 = $no1 !== '' ? pf_order_mark_paid($no1, ['reason' => 'e2e-alipay-confirm']) : ['ok' => false];
$ord2 = pf_order_create([
    'email' => $leadEmail,
    'product_slug' => 'smb-e2e-repurchase-addon',
    'amount' => 99,
    'currency' => 'CNY',
    'channel' => 'wechat_v3',
    'delivery_type' => 'membership',
]);
$no2 = (string)($ord2['order']['order_no'] ?? '');
$paid2 = $no2 !== '' ? pf_order_mark_paid($no2, ['reason' => 'e2e-wechat-confirm']) : ['ok' => false];

// 5) 营收 + 复购看板
$summary = pf_revenue_summary();
$paidOrders = Database::query("SELECT * FROM pf_orders WHERE status = 'paid' AND order_no NOT LIKE 'DEMO-%' ORDER BY created_at ASC");
$repurchase = creator_stats('smb-e2e', $paidOrders);
$ent = pf_entitlement_get($leadEmail);
$result = array_merge($result, [
    'qr' => [
        'scans' => (int)($qrStats['scans'] ?? 0),
        'registrations' => (int)($qrStats['registrations'] ?? 0),
        'in_all' => isset($qrAll['smb-e2e-qr']),
    ],
    'wechat' => [
        'mp_appid' => (string)($mpCfg['appid'] ?? ''),
        'wecom_ready' => $wecomReady,
    ],
    'lead' => [
        'crm_ok' => ($lead['email'] ?? '') === $leadEmail,
        'score' => (int)$score,
        'tracked' => (bool)$tracked,
        'followups' => count((array)(crm_get()['leads'][$leadEmail]['follow_ups'] ?? [])),
        'loop_ok' => !empty($loop['ok']) && !empty($round['ok']) && (int)($round['round']['touched_count'] ?? 0) >= 1,
        'loop_touched' => (int)($round['round']['touched_count'] ?? 0),
    ],
    'pay' => [
        'alipay_ready' => $alipayReady,
        'paid1' => $no1 !== '' && !empty($paid1['ok']) && ($paid1['order']['status'] ?? '') === 'paid' && ($paid1['order']['channel'] ?? '') === 'alipay_rsa2',
        'paid2' => $no2 !== '' && !empty($paid2['ok']) && ($paid2['order']['status'] ?? '') === 'paid' && ($paid2['order']['channel'] ?? '') === 'wechat_v3',
        'entitlement_active' => !empty($ent['active']),
    ],
    'dashboard' => [
        'gross_revenue' => (float)($summary['gross_revenue'] ?? 0),
        'paid_orders' => (int)($summary['paid_orders'] ?? 0),
        'active_entitlements' => (int)($summary['active_entitlements'] ?? 0),
        'buyers' => (int)($repurchase['buyers'] ?? 0),
        'orders' => (int)($repurchase['orders'] ?? 0),
        'repeat_buyers' => (int)($repurchase['repeat_buyers'] ?? 0),
        'repeat_rate' => (int)($repurchase['repeat_rate'] ?? 0),
    ],
]);

$funnel = launch_telemetry_funnel();
$mine = null;
foreach ($funnel['workspaces'] as $r) if (($r['id'] ?? '') === $wsId) $mine = $r;
$result['stages'] = is_array($mine) ? array_keys(array_filter((array)$mine['stages'], static fn($s) => !empty($s['reached']))) : [];
$result['usage'] = workspace_get($wsId)['usage'] ?? [];
BODY;

$out = e2e_ws_exec($root, $boot['data'], $boot['upload'], $wsId, $token, 'boss@localfans.cn', '陈老板', $body);

e2e_ok(!empty($out['landing_ok']), '发布中文行业落地页模板（service-booking）');
e2e_ok((int)($out['qr']['scans'] ?? 0) === 1 && (int)($out['qr']['registrations'] ?? 0) === 1 && !empty($out['qr']['in_all']), '活码扫码与注册归因记录正确（1 扫码 / 1 注册）');
e2e_ok(($out['wechat']['mp_appid'] ?? '') === 'wx-e2e-appid' && !empty($out['wechat']['wecom_ready']), '公众号与企微凭据在 tenant 内独立就绪');
e2e_ok(!empty($out['lead']['crm_ok']) && (int)($out['lead']['score'] ?? 0) >= 30 && !empty($out['lead']['tracked']), '扫码留资写入 CRM（评分 ' . (int)($out['lead']['score'] ?? 0) . '）与 CDP 画像');
e2e_ok((int)($out['lead']['followups'] ?? 0) >= 1 && !empty($out['lead']['loop_ok']), '企微跟进记录已写入且 UserLoop 自动打标签触达（touched ' . (int)($out['lead']['loop_touched'] ?? 0) . '）');
e2e_ok(!empty($out['pay']['alipay_ready']) && !empty($out['pay']['paid1']) && !empty($out['pay']['paid2']) && !empty($out['pay']['entitlement_active']), '支付宝/微信收款通道就绪，首购买断 + 老客复购均支付成功并开通权益');
e2e_ok(abs((float)($out['dashboard']['gross_revenue'] ?? 0) - 498.0) < 0.01 && (int)($out['dashboard']['paid_orders'] ?? 0) === 2 && (int)($out['dashboard']['active_entitlements'] ?? 0) === 1, '营收看板：2 笔实收合计 ¥498，1 个有效权益（演示订单被排除）');
e2e_ok((int)($out['dashboard']['buyers'] ?? 0) === 1 && (int)($out['dashboard']['repeat_buyers'] ?? 0) === 1 && (int)($out['dashboard']['repeat_rate'] ?? 0) === 100, '复购看板：1 位买家复购 1 次，复购率 100%');
$stages = (array)$out['stages'];
e2e_ok(in_array('activated', $stages, true) && in_array('first_output', $stages, true) && in_array('audience_or_lead', $stages, true) && in_array('first_order', $stages, true), '漏斗点亮：激活 → 首产出 → 扫码线索 → 首单');
e2e_ok((int)($out['usage']['landing_pages'] ?? 0) === 1 && (int)($out['usage']['orders'] ?? 0) === 2, '独立配额统计正确：1 落地页 / 2 订单');

e2e_finish($boot['tmp']);
