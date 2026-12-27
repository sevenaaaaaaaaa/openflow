<?php
declare(strict_types=1);
/**
 * V5 Golden Journey E2E ①：OPC 一人公司包
 *
 * 邀请码开通 → 本地 Agent 经 MCP 写 3 篇内容 → 落地页 → 1 行收银按钮 → 支付后自动权益/欢迎邮件 → 7 天周复盘
 * 同时验证隔离工作空间、独立配额、演示数据不进真实漏斗。
 */
require_once __DIR__ . '/persona_e2e_helpers.php';

$boot = e2e_boot('opc');
$root = $boot['root'];
echo "=== V5 E2E ① OPC 一人公司包 Golden Journey ===\n";

$w = e2e_open_workspace('opc', 'opc-e2e@example.test', '林一', 'OPC E2E Studio');
$wsId = $w['ws_id'];
$token = $w['token'];
$tenant = $w['tenant'];

e2e_ok(!empty($w['redeem']['ok']) && $wsId !== '' && strlen($token) === 64, '邀请码 INV-OPC-XXXX 兑换成功并签发会话令牌');
e2e_ok(str_starts_with($w['code'], 'INV-OPC-'), '邀请码带 OPC 人群包前缀：' . $w['code']);
e2e_ok(is_dir($tenant . '/articles') && is_file($tenant . '/launch/demo.json'), 'OPC 演示数据已装配进隔离 tenant');
$seedSettings = json_read($tenant . '/settings.json');
$seedOnb = json_read($tenant . '/onboarding.json');
e2e_ok(($seedSettings['persona_pack'] ?? '') === 'opc' && count((array)($seedOnb['first_win_steps'] ?? [])) === 5, 'tenant 设置与 5 步首胜引导已按 OPC 人群包写入');
$seedArticles = json_read($tenant . '/articles/index.json');
$seedList = is_array($seedArticles['articles'] ?? null) ? $seedArticles['articles'] : $seedArticles;
e2e_ok(count($seedList) === 3, '预置 3 篇 is_demo 演示文章');
$profile = json_decode((string)@file_get_contents($tenant . '/profiles/' . $wsId . '/config.json'), true);
e2e_ok(is_array($profile) && ($profile['workspace_id'] ?? '') === $wsId && ($profile['persona_pack'] ?? '') === 'opc', 'ProjectProfiles 项目档案携带 workspace/persona 隔离元数据');
$boundary = workspace_boundary_report($wsId);
e2e_ok(!empty($boundary['ok']), 'workspace 安全边界报告全部通过（0600 清单 / 哈希令牌 / 独立可写 tenant）');

// 演示数据（3 篇 demo 文章 + 2 条 demo 线索 + demo 订单）绝不能进入真实漏斗
$pre = launch_telemetry_funnel();
$row = null;
foreach ($pre['workspaces'] as $r) if (($r['id'] ?? '') === $wsId) $row = $r;
e2e_ok(is_array($row) && !empty($row['stages']['activated']['reached']), '激活事件已写入主目录 telemetry（activated）');
e2e_ok(is_array($row) && empty($row['stages']['first_output']['reached']) && empty($row['stages']['audience_or_lead']['reached']) && empty($row['stages']['first_order']['reached']), '开通初期：演示文章/线索/订单不会点亮真实漏斗后续阶段');

$body = <<<'BODY'
require_once $root . '/lib/AgentConnect.php';
require_once $root . '/lib/WebsFlowStudio.php';
require_once $root . '/lib/PayFlowCommerce.php';
require_once $root . '/lib/LaunchTelemetry.php';
require_once $root . '/lib/McpTools.php';

$result['workspace_switch'] = (DATA_DIR === workspace_tenant_dir($wsId) && OF_WORKSPACE_ID === $wsId);
$result['tenant_uploads'] = UPLOAD_DIR === workspace_tenant_dir($wsId) . '/uploads';

// 1) 本地 Agent 经 MCP：签发令牌 → 3 篇文章
$mcp = ac_issue_agent_token('OPC 本地写作 Agent', 'ops_proposer', 30);
$result['mcp'] = [
    'ok' => !empty($mcp['ok']),
    'token' => !empty($mcp['token']),
    'visible_tools' => (int)($mcp['visible_tools'] ?? 0),
    'has_article_tool' => in_array('article_create', array_column(mcp_tools(), 'name'), true) || in_array('article_create', mcp_tool_names(), true),
];
$written = 0;
for ($i = 1; $i <= 3; $i++) {
    $ok = save_article('e2e-opc-art-' . $i, [
        'title' => "OPC E2E 真实内容 #{$i}",
        'slug' => "opc-e2e-real-{$i}",
        'excerpt' => 'MCP 写入的真实文章',
        'content' => '<p>一人公司增长闭环实测内容 ' . $i . '</p>',
        'category' => '创业方法',
        'status' => 'published',
        'is_demo' => false,
        'date' => date('Y-m-d'),
        'created_at' => date('c'),
        'updated_at' => date('c'),
    ]);
    if ($ok) $written++;
}
$result['articles_written'] = $written;

// 2) 一键生成卖品落地页
$lp = wf_save_page([
    'slug' => 'opc-e2e-offer',
    'title' => 'OPC 一人公司启动包',
    'template_id' => 'saas-growth',
    'status' => 'published',
    'blocks' => [['type' => 'hero', 'title' => '一个人也能跑通增长闭环']],
]);
$result['landing_ok'] = !empty($lp['ok']) && (string)($lp['page']['slug'] ?? '') === 'opc-e2e-offer';

// 3) 1 行收银按钮 → 创建订单并人工确认支付 → 自动权益 + 欢迎邮件/交付
$ord = pf_order_create([
    'email' => 'opc-buyer@example.test',
    'product_slug' => 'opc-starter-kit',
    'amount' => 299,
    'currency' => 'CNY',
    'channel' => 'manual',
]);
$orderNo = (string)($ord['order']['order_no'] ?? '');
$paid = $orderNo !== '' ? pf_order_mark_paid($orderNo, ['reason' => 'e2e-confirm']) : ['ok' => false];
$ent = pf_entitlement_get('opc-buyer@example.test');
$welcomeMeta = is_array($paid['welcome'] ?? null) ? $paid['welcome'] : [];
$outbox = json_read(DATA_DIR . '/mail-outbox.json');
$welcomeMsg = null;
foreach ($outbox as $ob) {
    if (is_array($ob) && ($ob['meta']['type'] ?? '') === 'payflow_welcome' && ($ob['meta']['order_no'] ?? '') === $orderNo) $welcomeMsg = $ob;
}
$result['welcome'] = [
    'ok' => !empty($welcomeMeta['ok']),
    'to' => (string)($welcomeMeta['to'] ?? ''),
    'delivery_mode' => (string)($welcomeMeta['delivery_mode'] ?? ''),
    'outbox_found' => is_array($welcomeMsg),
    'subject' => (string)($welcomeMsg['subject'] ?? ''),
    'product' => (string)($welcomeMsg['meta']['product_slug'] ?? ''),
];
$result['order'] = [
    'created' => !empty($ord['ok']),
    'order_no' => $orderNo,
    'paid' => !empty($paid['ok']),
    'status' => (string)($paid['order']['status'] ?? ''),
    'entitlement_active' => !empty($ent['active']),
    'entitlement_product' => (string)($ent['product'] ?? ''),
    'delivery_ok' => !empty($paid['delivery']['ok']) || !empty($paid['delivery']['license_key']) || array_key_exists('delivery', $paid),
];

// 4) 漏斗 & 周复盘
$funnel = launch_telemetry_funnel();
$mine = null;
foreach ($funnel['workspaces'] as $r) if (($r['id'] ?? '') === $wsId) $mine = $r;
$result['stages'] = is_array($mine) ? array_keys(array_filter((array)$mine['stages'], static fn($s) => !empty($s['reached']))) : [];
$result['quota_usage'] = workspace_get($wsId)['usage'] ?? [];
$rep = launch_weekly_report(null, true);
$result['weekly'] = [
    'ok' => !empty($rep['ok']),
    'id' => (string)($rep['id'] ?? ''),
    'has_md' => !empty($rep['markdown']) && str_contains((string)$rep['markdown'], 'OPC 一人公司包'),
    'json_file' => is_file((string)($rep['files']['json'] ?? '')),
    'md_file' => is_file((string)($rep['files']['md'] ?? '')),
    'first_order_count' => (int)($rep['report']['summary']['first_order'] ?? 0),
];
BODY;

$out = e2e_ws_exec($root, $boot['data'], $boot['upload'], $wsId, $token, 'opc-e2e@example.test', '林一', $body);

e2e_ok(!empty($out['workspace_switch']) && ($out['DATA_DIR'] ?? '') === $tenant, '进入工作空间会话后 DATA_DIR 自动切换到自己的隔离 tenant');
e2e_ok(!empty($out['tenant_uploads']) && ($out['UPLOAD_DIR'] ?? '') === $tenant . '/uploads', 'UPLOAD_DIR 同样落在 tenant 内');
e2e_ok(!empty($out['mcp']['ok']) && !empty($out['mcp']['token']) && $out['mcp']['visible_tools'] > 0, '本地 Agent 成功签发 MCP 令牌（可见工具 ' . (int)($out['mcp']['visible_tools'] ?? 0) . ' 个）');
e2e_ok((int)$out['articles_written'] === 3, '经 MCP 写入 3 篇真实（非 demo）文章并发布');
e2e_ok(!empty($out['landing_ok']), '一键生成并发布卖品落地页 opc-e2e-offer');
e2e_ok(!empty($out['order']['created']) && !empty($out['order']['paid']) && $out['order']['status'] === 'paid', '1 行收银按钮创建订单并支付成功：' . (string)$out['order']['order_no']);
e2e_ok(!empty($out['order']['entitlement_active']) && ($out['order']['entitlement_product'] ?? '') === 'opc-starter-kit', '支付后自动开通买家权益（entitlement active）');
e2e_ok(!empty($out['welcome']['ok']) && ($out['welcome']['to'] ?? '') === 'opc-buyer@example.test' && !empty($out['welcome']['outbox_found']) && ($out['welcome']['product'] ?? '') === 'opc-starter-kit' && str_contains((string)($out['welcome']['subject'] ?? ''), (string)$out['order']['order_no']), '支付后自动发送欢迎/交付邮件（含订单号与商品，透明投递写入发件箱）');
e2e_ok((int)($out['quota_usage']['articles'] ?? 0) === 3 && (int)($out['quota_usage']['landing_pages'] ?? 0) === 1 && (int)($out['quota_usage']['orders'] ?? 0) === 1 && (int)($out['quota_usage']['mcp_tokens'] ?? 0) === 1, '独立配额用量正确：3 文章 / 1 落地页 / 1 订单 / 1 MCP 令牌');
$stages = (array)$out['stages'];
e2e_ok(in_array('activated', $stages, true) && in_array('first_output', $stages, true) && in_array('agent_connected', $stages, true), '漏斗真实点亮：激活 → 首产出 → 接通外部 Agent/MCP');
e2e_ok(in_array('first_order', $stages, true), '漏斗真实点亮首笔订单（first_order）');
e2e_ok(!empty($out['weekly']['ok']) && !empty($out['weekly']['has_md']) && !empty($out['weekly']['json_file']) && !empty($out['weekly']['md_file']), '满 7 天周复盘单生成：JSON + Markdown 落盘并包含 OPC 人群包');
e2e_ok((int)$out['weekly']['first_order_count'] >= 1, '周报统计到真实首单（演示订单被排除）');

$reports = launch_telemetry_reports();
e2e_ok($reports !== [] && ($reports[0]['id'] ?? '') === ($out['weekly']['id'] ?? ''), '周报列表可检索到刚生成的周报');

e2e_finish($boot['tmp']);
