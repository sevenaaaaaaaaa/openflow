<?php
declare(strict_types=1);
/**
 * V5 公测落地平台契约测试
 *
 * 覆盖：5 类 Persona Packs 定义 / 邀请码生命周期 / 隔离工作空间 + 配额 + 登录 /
 * 双环境上线体检 / 激活漏斗与留存周报 / 演示数据排除 / join.php 与 launch-center 访问边界。
 */
require_once __DIR__ . '/persona_e2e_helpers.php';

$boot = e2e_boot('platform');
$root = $boot['root'];
$data = $boot['data'];
$upload = $boot['upload'];
require_once $root . '/lib/LaunchPreflight.php';
echo "=== V5 公测落地平台契约测试 ===\n";

/* ───────────────────────── 1. 5 类 Persona Packs ───────────────────────── */
$ids = persona_pack_ids();
e2e_ok($ids === ['opc', 'creator', 'b2b', 'global', 'smb'], '5 类人群包 ID 固定顺序：opc / creator / b2b / global / smb');
$defs = persona_pack_defs();
$codesExpected = ['opc' => 'OPC', 'creator' => 'CREATOR', 'b2b' => 'B2B', 'global' => 'GLOBAL', 'smb' => 'SMB'];
$defsOk = true;
$details = [];
foreach ($codesExpected as $pid => $code) {
    $d = $defs[$pid] ?? null;
    if (!is_array($d)) { $defsOk = false; continue; }
    $firstWin = count((array)($d['first_win'] ?? []));
    $journey = count((array)($d['golden_journey'] ?? []));
    $quota = (array)($d['quota'] ?? []);
    $modules = (array)($d['modules'] ?? []);
    $demo = (array)($d['demo'] ?? []);
    if (($d['code'] ?? '') !== $code || trim((string)($d['name'] ?? '')) === '' || trim((string)($d['tagline'] ?? '')) === '') $defsOk = false;
    if ($firstWin < 4 || $journey < 4 || count($modules) < 4) $defsOk = false;
    foreach (workspace_quota_resources() as $qk => $_) {
        if (!isset($quota[$qk]) || (int)$quota[$qk] <= 0) $defsOk = false;
    }
    if (empty($demo['articles']) || empty($demo['landing_page']) || empty($demo['order']) || empty($demo['leads'])) $defsOk = false;
    $details[$pid] = ['first_win' => $firstWin, 'journey' => $journey, 'quota' => $quota, 'demo' => $demo, 'integrations' => (array)($d['integrations'] ?? [])];
}
e2e_ok($defsOk, '5 类人群包定义完整：前缀码 / 首胜步骤 / 黄金路径 / 模块 / 全部配额资源 / 演示数据');
e2e_ok(($details['opc']['first_win'] ?? 0) === 5 && ($details['opc']['journey'] ?? 0) === 5 && (int)($details['opc']['quota']['articles'] ?? 0) === 80, 'OPC 人群包：5 步闭环、80 篇内容配额');
e2e_ok(($details['creator']['first_win'] ?? 0) === 4 && in_array('partner', $details['creator']['integrations'] ?? [], true), 'Creator 人群包：4 步闭环并集成分销 /partner');
e2e_ok(($details['b2b']['first_win'] ?? 0) === 4 && in_array('crm', $details['b2b']['integrations'] ?? [], true) && in_array('capi', $details['b2b']['integrations'] ?? [], true), 'B2B 人群包：CRM + CAPI 集成');
e2e_ok(($details['global']['journey'] ?? 0) === 4 && in_array('stripe', $details['global']['integrations'] ?? [], true) && in_array('gdpr', $details['global']['integrations'] ?? [], true), 'Global 人群包：Stripe / Crypto / GDPR / GEO 集成');
e2e_ok(($details['smb']['journey'] ?? 0) === 4 && in_array('wechat_mp', $details['smb']['integrations'] ?? [], true) && in_array('wecom', $details['smb']['integrations'] ?? [], true) && in_array('payment_cn', $details['smb']['integrations'] ?? [], true), 'SMB 人群包：公众号 / 企微 / 国内支付集成');
$gSettings = (array)($defs['global']['settings'] ?? []);
e2e_ok((int)count(explode(',', (string)($gSettings['multilang_languages'] ?? ''))) === 10 && ($gSettings['multilang_default'] ?? '') === 'en' && ($gSettings['currency'] ?? '') === 'USD', 'Global 人群包默认 10 语种 / 英文 / USD 设置');
e2e_ok((persona_pack_get('OPC')['id'] ?? '') === 'opc' && persona_pack_get('not-exist') === null && count(persona_packs_summary()) === 5, '人群包按 ID 或编码查询；摘要返回 5 条');

/* ───────────────────────── 2. 邀请码生命周期 ───────────────────────── */
$r = invite_create(['persona_pack' => 'nope']);
e2e_ok(empty($r['ok']) && ($r['error'] ?? '') === 'unknown_persona_pack', '未知人群包拒绝生成邀请码');
$r = invite_create(['persona_pack' => 'opc', 'email' => 'not-an-email']);
e2e_ok(empty($r['ok']) && ($r['error'] ?? '') === 'invalid_email', '邀请码收件邮箱格式校验');

foreach ($codesExpected as $pid => $code) {
    $iv = invite_create(['persona_pack' => $pid, 'label' => 'Prefix ' . $pid]);
    $got = (string)($iv['invite']['code'] ?? '');
    e2e_ok(!empty($iv['ok']) && preg_match('/^INV-' . $code . '-[A-Z2-9]{4}$/', $got) === 1, "邀请码前缀随人群包生成：{$got}");
}

$inv = invite_create(['persona_pack' => 'opc', 'label' => 'Lifecycle', 'max_uses' => 2, 'expires_days' => 14, 'created_by' => 'tester']);
$code = (string)($inv['invite']['code'] ?? '');
e2e_ok(!empty($inv['ok']) && str_contains((string)($inv['link'] ?? ''), '/join.php?code=' . rawurlencode($code)), '邀请链接指向公开 /join.php?code=...');
$row = invite_get($code);
e2e_ok(is_array($row) && (int)($row['max_uses'] ?? 0) === 2 && (int)($row['used_count'] ?? -1) === 0, '邀请码可读取且初始使用次数 0');
$prev = invite_public_preview($code);
e2e_ok(!empty($prev['ok']) && ($prev['persona_pack'] ?? '') === 'opc' && ($prev['persona_name'] ?? '') === 'OPC 一人公司包' && !empty($prev['first_win']) && !empty($prev['golden_journey']) && !isset($prev['quota']) && !isset($prev['access_token']), '公开预览展示人群包首胜/路径，但不泄露配额与令牌');

$c1 = invite_claim($code);
$c2 = invite_claim($code);
$c3 = invite_claim($code);
e2e_ok(!empty($c1['ok']) && !empty($c2['ok']) && (int)($c2['invite']['used_count'] ?? 0) === 2, '邀请名额原子占用（2 次 max_uses）');
e2e_ok(empty($c3['ok']) && ($c3['error'] ?? '') === 'invite_exhausted', '名额用尽后拒绝继续占用（invite_exhausted）');
e2e_ok((invite_validate($code)['error'] ?? '') === 'invite_exhausted', 'validate 同步返回 invite_exhausted');
invite_release_claim($code, '');
$afterRelease = invite_get($code);
e2e_ok((int)($afterRelease['used_count'] ?? 0) === 1 && (invite_validate($code)['ok'] ?? false) === true, '回滚名额后邀请码恢复可用');

$rv = invite_create(['persona_pack' => 'creator', 'label' => 'To revoke']);
$rvCode = (string)($rv['invite']['code'] ?? '');
$rvRes = invite_revoke($rvCode);
e2e_ok(!empty($rvRes['ok']) && (invite_validate($rvCode)['error'] ?? '') === 'invite_revoked', '撤销邀请码后立即失效（invite_revoked）');
$pv = invite_public_preview($rvCode);
e2e_ok(empty($pv['ok']) && ($pv['error'] ?? '') === 'invite_revoked' && str_contains((string)($pv['message'] ?? ''), '撤销'), '公开预览对已撤销邀请码给出中文提示');

$exp = invite_create(['persona_pack' => 'b2b', 'expires_days' => 14]);
$expCode = (string)($exp['invite']['code'] ?? '');
$future = time() + 20 * 86400;
e2e_ok((invite_validate($expCode, $future)['error'] ?? '') === 'invite_expired', '超过有效期的邀请码返回 invite_expired');
e2e_ok((invite_claim($expCode, $future)['error'] ?? '') === 'invite_expired', '过期邀请码占用被拒');

$redInv = invite_create(['persona_pack' => 'opc', 'label' => 'Redeem', 'email' => 'owner@platform.io', 'max_uses' => 1]);
$redCode = (string)($redInv['invite']['code'] ?? '');
$bad = invite_redeem($redCode, ['name' => '', 'email' => 'owner@platform.io', 'password' => 'longenough1']);
e2e_ok(empty($bad['ok']) && ($bad['error'] ?? '') === 'missing_name_or_email', '兑换缺少称呼/邮箱被拒');
$bad = invite_redeem($redCode, ['name' => '周主理', 'email' => 'bad-email', 'password' => 'longenough1']);
e2e_ok(empty($bad['ok']) && ($bad['error'] ?? '') === 'invalid_email', '兑换邮箱格式校验');
$bad = invite_redeem($redCode, ['name' => '周主理', 'email' => 'owner@platform.io', 'password' => 'short']);
e2e_ok(empty($bad['ok']) && ($bad['error'] ?? '') === 'password_too_short', '兑换密码长度校验（至少 8 位）');
e2e_ok((invite_get($redCode)['used_count'] ?? -1) == 0, '参数校验失败不消耗邀请名额');

$password = 'Platform-Pass-123';
$red = invite_redeem($redCode, [
    'name' => '周主理',
    'email' => 'owner@platform.io',
    'password' => $password,
    'workspace_name' => 'Platform E2E Space',
]);
$ws1 = (array)($red['workspace'] ?? []);
$ws1Id = (string)($ws1['id'] ?? '');
$ws1Token = (string)($red['access_token'] ?? '');
$ws1Tenant = workspace_tenant_dir($ws1Id);
e2e_ok(!empty($red['ok']) && str_starts_with($ws1Id, 'ws-') && strlen($ws1Token) === 64 && ($red['redirect'] ?? '') === '/onboarding?welcome=1', '成功兑换邀请码：30 秒创建 workspace 并签发 64 位会话令牌');
e2e_ok($ws1Tenant !== '' && str_starts_with($ws1Tenant, $data . '/workspaces/') && is_dir($ws1Tenant), '隔离 tenant 目录位于主数据目录 workspaces/<id>/tenant');
$manifest = workspace_get($ws1Id);
$manifestRaw = (string)@file_get_contents(workspace_manifest_file($ws1Id));
e2e_ok(is_array($manifest) && ($manifest['access_token_hash'] ?? '') === hash('sha256', $ws1Token), 'workspace.json 只保存会话令牌 sha256 哈希');
e2e_ok(strpos($manifestRaw, $ws1Token) === false, '明文访问令牌绝不落盘');
e2e_ok((substr(sprintf('%o', (int)fileperms(workspace_manifest_file($ws1Id))), -3)) === '600', 'workspace.json 权限保持 0600');
e2e_ok(workspace_bootstrap_lookup($ws1Id, $ws1Token) !== null && workspace_validate_session($ws1Id, $ws1Token) !== null && workspace_validate_session($ws1Id, str_repeat('0', 64)) === null, '会话令牌每请求校验哈希；错误令牌被拒');
$redacted = workspace_list(true);
$redactedHit = null;
foreach ($redacted as $rw) if (($rw['id'] ?? '') === $ws1Id) $redactedHit = $rw;
e2e_ok(is_array($redactedHit) && !isset($redactedHit['access_token_hash']), 'workspace_list 默认剥离 token 哈希');

$demo = json_read($ws1Tenant . '/launch/demo.json');
$onb = json_read($ws1Tenant . '/onboarding.json');
$users = json_read($ws1Tenant . '/users.json');
$seedArticles = json_read($ws1Tenant . '/articles/index.json');
$profileCfg = json_decode((string)@file_get_contents($ws1Tenant . '/profiles/' . $ws1Id . '/config.json'), true);
$baseProfileIdx = json_read($data . '/profiles/index.json');
$profilePerm = is_file($ws1Tenant . '/profiles/' . $ws1Id . '/config.json') ? substr(sprintf('%o', (int)fileperms($ws1Tenant . '/profiles/' . $ws1Id . '/config.json')), -3) : '';
e2e_ok(($demo['dataset'] ?? '') === 'demo' && ($demo['production_data'] ?? true) === false && (int)($demo['articles'] ?? 0) === 3 && (int)($demo['leads'] ?? 0) === 2 && !empty($demo['landing_page']['slug']), '人群包演示数据摘要写入 tenant（3 文章 / 2 线索 / 1 落地页，明确 demo 标记）');
e2e_ok(count($seedArticles) === 3 && count(array_filter($seedArticles, static fn($a) => !empty($a['is_demo']))) === 3, '预置 3 篇演示文章全部标记 is_demo');
e2e_ok(($onb['persona_pack'] ?? '') === 'opc' && ($onb['workspace_id'] ?? '') === $ws1Id && ($onb['completed'] ?? true) === false && count((array)($onb['first_win_steps'] ?? [])) === 5, '写入 V1 五分钟首胜引导（未完成 + 5 步 + workspace 关联）');
e2e_ok(is_array($users['owner@platform.io'] ?? null) && ($users['owner@platform.io']['role'] ?? '') === 'admin' && password_verify($password, (string)($users['owner@platform.io']['password_hash'] ?? '')), 'tenant 独立管理员账号密码哈希校验通过');
e2e_ok(password_verify($password, (string)($manifest['owner_password_hash'] ?? '')) === false && !isset($manifest['password']), 'workspace 清单不额外保存明文/可逆密码');
e2e_ok(is_array($profileCfg) && ($profileCfg['workspace_id'] ?? '') === $ws1Id && ($profileCfg['persona_pack'] ?? '') === 'opc' && is_array($profileCfg['isolation'] ?? null) && $profilePerm === '600', 'ProjectProfiles 升级为 workspace 档案并复制到 tenant（0600）');
e2e_ok(is_array($baseProfileIdx[$ws1Id] ?? null) && is_file($ws1Tenant . '/launch/persona-playbook.md'), '主档案索引与人群包启动剧本落盘');
e2e_ok(!empty(workspace_boundary_report($ws1Id)['ok']), 'workspace 安全边界报告全部通过');

$red2 = invite_redeem($redCode, ['name' => '第二人', 'email' => 'second@platform.io', 'password' => $password]);
e2e_ok(empty($red2['ok']) && ($red2['error'] ?? '') === 'invite_exhausted', '单次邀请码兑换后立即失效（不可复用）');
$usedInv = invite_get($redCode);
e2e_ok((int)($usedInv['used_count'] ?? 0) === 1 && count((array)($usedInv['used_by'] ?? [])) === 1 && ($usedInv['used_by'][0]['workspace_id'] ?? '') === $ws1Id, '邀请使用记录写入 used_by + workspace_id');

e2e_ok((workspace_authenticate_owner('owner@platform.io', $password)['id'] ?? '') === $ws1Id, '工作空间主人可用邮箱密码登录');
e2e_ok(workspace_authenticate_owner('owner@platform.io', 'wrong-password') === null, '错误密码无法登录工作空间');
$stats = invite_stats();
e2e_ok((int)($stats['invites_total'] ?? 0) >= 9 && (int)($stats['workspaces_total'] ?? 0) >= 1 && (int)($stats['by_persona']['opc'] ?? 0) >= 1 && (int)($stats['invites_revoked'] ?? 0) >= 1 && (int)($stats['invites_active'] ?? 0) >= 6 && (int)($stats['invites_used'] ?? 0) >= 1, '邀请统计：总数 / 活跃 / 已用 / 撤销 / workspace / 人群包分布正确');

/* ───────────────────────── 3. 隔离与配额（子进程真实会话） ───────────────────────── */
$w2 = e2e_open_workspace('global', 'owner2@platform.io', 'Owner Two', 'Platform Global Space');
$ws2Id = $w2['ws_id'];
$ws2Token = $w2['token'];
$ws2Tenant = $w2['tenant'];
e2e_ok($ws2Id !== '' && $ws2Id !== $ws1Id && $ws2Tenant !== $ws1Tenant && !empty($w2['redeem']['ok']), '第二个受邀工作空间获得独立 ID 与独立 tenant 目录');

$isoBody = <<<'BODY'
require_once $root . '/lib/WeChatMp.php'; // harmless extra? no, use existing libs only
require_once $root . '/lib/CrmSystem.php';
$result['written_article'] = save_article('iso1-real', [
    'title' => 'Isolation Real Article',
    'slug' => 'iso1-real',
    'content' => '<p>tenant one only</p>',
    'status' => 'published',
    'is_demo' => false,
    'date' => date('Y-m-d'),
    'created_at' => date('c'),
    'updated_at' => date('c'),
]);
$result['tenant_article_count'] = count(json_read(DATA_DIR . '/articles/index.json'));
crm_ensure_lead('iso1@platform.io', 'Isolation Lead');
$result['crm_has_lead'] = isset(crm_get()['leads']['iso1@platform.io']);
$result['marker'] = 'tenant-one-marker';
file_put_contents(DATA_DIR . '/tenant-marker.txt', 'one');
BODY;
// remove accidental nonexistent require line before execution
$isoBody = str_replace("require_once \$root . '/lib/WeChatMp.php'; // harmless extra? no, use existing libs only\n", '', $isoBody);
$iso1 = e2e_ws_exec($root, $data, $upload, $ws1Id, $ws1Token, 'owner@platform.io', '周主理', $isoBody);
e2e_ok(($iso1['DATA_DIR'] ?? '') === $ws1Tenant && ($iso1['OF_WORKSPACE_ID'] ?? '') === $ws1Id && ($iso1['UPLOAD_DIR'] ?? '') === $ws1Tenant . '/uploads', '有效会话进入 tenant：DATA_DIR / UPLOAD_DIR 均切换到本工作空间');
e2e_ok(!empty($iso1['written_article']) && (int)($iso1['tenant_article_count'] ?? 0) === 4 && !empty($iso1['crm_has_lead']), '工作空间内真实写入文章与 CRM 线索');

$iso2Body = <<<'BODY'
require_once $root . '/lib/CrmSystem.php';
$allArticles = json_read(DATA_DIR . '/articles/index.json');
$slugs = array_map(static fn($a) => (string)($a['slug'] ?? ''), (array)$allArticles);
$crm = crm_get();
$result['data_dir_is_tenant2'] = DATA_DIR === workspace_tenant_dir($wsId);
$result['different_from_tenant1'] = DATA_DIR !== getenv('V5_WS1_TENANT');
$result['sees_iso1_article'] = in_array('iso1-real', $slugs, true);
$result['sees_iso1_crm'] = isset($crm['leads']['iso1@platform.io']);
$result['has_marker'] = is_file(DATA_DIR . '/tenant-marker.txt');
$result['page_count'] = count($allArticles);
$result['usage_articles'] = (int)(workspace_get($wsId)['usage']['articles'] ?? -1);
BODY;
$iso2 = e2e_ws_exec($root, $data, $upload, $ws2Id, $ws2Token, 'owner2@platform.io', 'Owner Two', $iso2Body, ['V5_WS1_TENANT' => $ws1Tenant]);
e2e_ok(!empty($iso2['data_dir_is_tenant2']) && !empty($iso2['different_from_tenant1']) && ($iso2['DATA_DIR'] ?? '') === $ws2Tenant, '另一工作空间会话只落在自己的 tenant');
e2e_ok(empty($iso2['sees_iso1_article']) && empty($iso2['sees_iso1_crm']) && empty($iso2['has_marker']) && (int)($iso2['page_count'] ?? 0) === 3, '跨工作空间数据隔离：B 看不到 A 的真实文章、CRM 线索与标记文件');
e2e_ok((int)($iso2['usage_articles'] ?? -1) === 0, 'A 的配额用量不串到 B');

$invalidBody = <<<'BODY'
$result['session_ws'] = $_SESSION['of_workspace_id'] ?? null;
$result['session_token'] = isset($_SESSION['of_workspace_token']);
BODY;
$badSess = e2e_ws_exec($root, $data, $upload, $ws1Id, str_repeat('0', 64), 'owner@platform.io', '周主理', $invalidBody);
e2e_ok(($badSess['DATA_DIR'] ?? '') === $data && ($badSess['OF_WORKSPACE_ID'] ?? '') === '' && empty($badSess['session_ws']) && empty($badSess['session_token']), '伪造/错误令牌：不回退攻击者到 tenant，清除会话并留在主数据目录');

workspace_set_status($ws2Id, 'suspended');
$susBody = <<<'BODY'
$result['session_ws'] = $_SESSION['of_workspace_id'] ?? null;
BODY;
$susp = e2e_ws_exec($root, $data, $upload, $ws2Id, $ws2Token, 'owner2@platform.io', 'Owner Two', $susBody);
e2e_ok(($susp['DATA_DIR'] ?? '') === $data && ($susp['OF_WORKSPACE_ID'] ?? '') === '' && empty($susp['session_ws']), '暂停的 workspace 会话立即失效并回落主目录边界');
e2e_ok((workspace_quota_consume($ws2Id, 'articles', 1)['error'] ?? '') === 'workspace_inactive', '暂停 workspace 的配额写入被拒绝（workspace_inactive）');
workspace_set_status($ws2Id, 'active');
e2e_ok(workspace_validate_session($ws2Id, $ws2Token) !== null, '恢复 workspace 后有效令牌可继续使用');

// 配额注入：articles / landing_pages / mcp_tokens / orders 各 1
$wsQ = e2e_open_workspace('opc', 'quota@platform.io', 'Quota Owner', 'Quota Space');
$wsQId = $wsQ['ws_id'];
$wsQToken = $wsQ['token'];
$wsQTenant = $wsQ['tenant'];
$qManifest = workspace_get($wsQId);
$newQuota = (array)$qManifest['quota'];
$newQuota['articles'] = 1;
$newQuota['landing_pages'] = 1;
$newQuota['mcp_tokens'] = 1;
$newQuota['orders'] = 1;
workspace_update($wsQId, ['quota' => $newQuota]);
e2e_ok(!empty(workspace_quota_can($wsQId, 'articles', 1)['ok']) && workspace_quota_can($wsQId, 'articles', 2)['error'] === 'quota_exceeded', 'workspace_quota_can 预检配额上限');
e2e_ok((workspace_quota_consume($wsQId, 'made_up_resource', 1)['error'] ?? '') === 'unknown_quota_resource', '未知配额资源被拒绝');

$quotaBody = <<<'BODY'
require_once $root . '/lib/AgentConnect.php';
require_once $root . '/lib/McpTools.php';
require_once $root . '/lib/WebsFlowStudio.php';
require_once $root . '/lib/PayFlowCommerce.php';
require_once $root . '/lib/LaunchTelemetry.php';

$art = ['title' => '配额测试文章', 'slug' => 'quota-art', 'content' => '<p>x</p>', 'status' => 'published', 'is_demo' => false, 'date' => date('Y-m-d'), 'created_at' => date('c'), 'updated_at' => date('c')];
$a1 = save_article('quota-art-1', $art);
$a2 = save_article('quota-art-2', array_merge($art, ['slug' => 'quota-art-2', 'title' => '配额第二篇']));
$aEdit = save_article('quota-art-1', array_merge($art, ['title' => '配额测试文章（改）']));
$p1 = wf_save_page(['slug' => 'quota-page-1', 'title' => '配额落地页 1', 'template_id' => 'saas-growth', 'status' => 'published']);
$p2 = wf_save_page(['slug' => 'quota-page-2', 'title' => '配额落地页 2', 'template_id' => 'saas-growth', 'status' => 'published']);
$pEdit = wf_save_page(['slug' => 'quota-page-1', 'title' => '配额落地页 1（改）', 'status' => 'published']);
$t1 = ac_issue_agent_token('配额 Agent 1', 'ops_proposer', 30);
$t2 = ac_issue_agent_token('配额 Agent 2', 'ops_proposer', 30);
$o1 = pf_order_create(['email' => 'quota-buyer@platform.io', 'product_slug' => 'quota-sku', 'amount' => 10, 'channel' => 'manual']);
$o2 = pf_order_create(['email' => 'quota-buyer@platform.io', 'product_slug' => 'quota-sku-2', 'amount' => 20, 'channel' => 'manual']);
$paid = pf_order_mark_paid((string)($o1['order']['order_no'] ?? ''));
$del = delete_article('quota-art-1');
$a3 = save_article('quota-art-3', array_merge($art, ['slug' => 'quota-art-3', 'title' => '配额释放后第三篇']));
$wsNow = workspace_get($wsId);
$funnel = launch_telemetry_funnel();
$mine = null;
foreach ($funnel['workspaces'] as $row) if (($row['id'] ?? '') === $wsId) $mine = $row;
$result['quota'] = [
    'article_first' => $a1,
    'article_second_blocked' => ($a2 === false),
    'article_edit_allowed' => $aEdit,
    'page_first_ok' => !empty($p1['ok']),
    'page_second_err' => (string)($p2['error'] ?? ''),
    'page_second_resource' => (string)($p2['resource'] ?? ''),
    'page_edit_ok' => !empty($pEdit['ok']) && (int)($pEdit['page']['version'] ?? 0) === 2,
    'token_first_ok' => !empty($t1['ok']),
    'token_second_err' => (string)($t2['error'] ?? ''),
    'token_second_resource' => (string)($t2['resource'] ?? ''),
    'order_first_ok' => !empty($o1['ok']),
    'order_second_err' => (string)($o2['error'] ?? ''),
    'order_second_resource' => (string)($o2['resource'] ?? ''),
    'order_paid' => !empty($paid['ok']),
    'delete_released' => (bool)$del && $a3 === true,
    'usage' => (array)($wsNow['usage'] ?? []),
    'quota_cfg' => (array)($wsNow['quota'] ?? []),
    'stages' => is_array($mine) ? array_keys(array_filter((array)$mine['stages'], static fn($s) => !empty($s['reached']))) : [],
];
BODY;
$qout = e2e_ws_exec($root, $data, $upload, $wsQId, $wsQToken, 'quota@platform.io', 'Quota Owner', $quotaBody);
$q = (array)($qout['quota'] ?? []);
e2e_ok(!empty($q['article_first']) && !empty($q['article_second_blocked']) && !empty($q['article_edit_allowed']), 'articles 配额：第 2 篇新建被拒、编辑已有文章不重复扣减');
e2e_ok(!empty($q['page_first_ok']) && ($q['page_second_err'] ?? '') === 'quota_exceeded' && ($q['page_second_resource'] ?? '') === 'landing_pages' && !empty($q['page_edit_ok']), 'landing_pages 配额：新建超限返回 quota_exceeded，编辑已有页面放行');
e2e_ok(!empty($q['token_first_ok']) && ($q['token_second_err'] ?? '') === 'quota_exceeded' && ($q['token_second_resource'] ?? '') === 'mcp_tokens', 'mcp_tokens 配额：超限拒绝签发新 Agent 令牌');
e2e_ok(!empty($q['order_first_ok']) && ($q['order_second_err'] ?? '') === 'quota_exceeded' && ($q['order_second_resource'] ?? '') === 'orders', 'orders 配额：超限拒绝创建新订单');
e2e_ok(!empty($q['delete_released']) && (int)($q['usage']['articles'] ?? -1) === 1 && (int)($q['usage']['landing_pages'] ?? -1) === 1 && (int)($q['usage']['mcp_tokens'] ?? -1) === 1 && (int)($q['usage']['orders'] ?? -1) === 1, '删除文章释放配额后可再新建；各类用量精确为 1');
e2e_ok(in_array('first_output', (array)$q['stages'], true) && in_array('agent_connected', (array)$q['stages'], true) && in_array('first_order', (array)$q['stages'], true), '配额拦截下的真实动作仍正确点亮漏斗事件');

/* ───────────────────────── 4. 遥测 / 检测 / 留存 / 周报 ───────────────────────── */
$t = e2e_open_workspace('creator', 'telemetry@platform.io', 'Telemetry Owner', 'Telemetry Space');
$tId = $t['ws_id'];
$tTenant = $t['tenant'];
$tWs = workspace_get($tId);
e2e_ok(launch_telemetry_detect_tenant($tId, $tWs) === [], '刚开通的演示数据（文章/落地页/线索/订单）全部不计入真实业务检测');

// 事件校验 / 去重 / 镜像
e2e_ok((launch_telemetry_track('not-a-ws', 'activated')['error'] ?? '') === 'workspace_not_found', '未知 workspace 遥测被拒');
e2e_ok((launch_telemetry_track($tId, 'bogus_stage')['error'] ?? '') === 'unknown_stage', '未知漏斗阶段被拒');
$ev1 = launch_telemetry_track($tId, 'first_output', ['source' => 'platform-test', 'kind' => 'manual'], ['mirror_event_store' => true]);
$ev2 = launch_telemetry_track($tId, 'first_output', ['source' => 'platform-test']);
$ev3 = launch_telemetry_track($tId, 'first_output', ['source' => 'repeat'], ['allow_repeat' => true, 'mirror_event_store' => false]);
e2e_ok(!empty($ev1['ok']) && !empty($ev1['recorded']) && !empty($ev1['event']['id']), '首产出事件成功写入 telemetry.json');
e2e_ok(!empty($ev2['ok']) && empty($ev2['recorded']) && !empty($ev2['deduped']), '同 workspace 同阶段默认去重（deduped）');
e2e_ok(!empty($ev3['recorded']) && ($ev3['event']['id'] ?? '') !== ($ev1['event']['id'] ?? ''), 'allow_repeat 允许记录重复阶段事件');
$tWsAfter = workspace_get($tId);
e2e_ok(($tWsAfter['meta']['telemetry']['first_output']['event_id'] ?? '') !== '' && !empty($tWsAfter['first_output_at']), '事件同步回写 workspace manifest（meta.telemetry + first_output_at）');
e2e_ok((substr(sprintf('%o', (int)fileperms(workspace_manifest_file($tId))), -3)) === '600', '遥测更新后 workspace.json 仍保持 0600');
require_once $root . '/lib/Database.php';
$mirrorRows = Database::query("SELECT COUNT(*) AS c FROM events WHERE event = 'launch_funnel' AND message_id LIKE ?", ['launch_funnel:' . $tId . ':first_output:%']);
e2e_ok((int)($mirrorRows[0]['c'] ?? 0) >= 1, '漏斗事件镜像写入 inFlow EventStore（events 表 launch_funnel）');

// tenant 自动检测：非 demo 证据
$seedList = json_read($tTenant . '/articles/index.json');
$seedList[] = ['id' => 'real-telemetry-article', 'title' => 'Real Article', 'slug' => 'real-telemetry-article', 'status' => 'published', 'is_demo' => false, 'created_at' => date('c'), 'date' => date('Y-m-d')];
json_write($tTenant . '/articles/index.json', $seedList);
$det = launch_telemetry_detect_tenant($tId, workspace_get($tId));
e2e_ok(($det['first_output']['source'] ?? '') === 'article' && !empty($det['first_output']['reached']), '自动检测：非 demo 已发布文章点亮 first_output');

json_write($tTenant . '/api_keys.json', [
    ['id' => 'k1', 'name' => '[MCP] Disabled', 'enabled' => false, 'created_at' => date('c')],
]);
$det = launch_telemetry_detect_tenant($tId, workspace_get($tId));
e2e_ok(empty($det['agent_connected']), '自动检测：停用的 [MCP] 令牌不算接通 Agent');
json_write($tTenant . '/api_keys.json', [
    ['id' => 'k1', 'name' => '[MCP] Disabled', 'enabled' => false, 'created_at' => date('c')],
    ['id' => 'k2', 'name' => '[MCP] Local Agent', 'enabled' => true, 'created_at' => date('c')],
]);
$det = launch_telemetry_detect_tenant($tId, workspace_get($tId));
e2e_ok(($det['agent_connected']['source'] ?? '') === 'mcp_token', '自动检测：启用的 [MCP] 令牌点亮 agent_connected');

json_write($tTenant . '/crm.json', ['leads' => [
    'demo@example.test' => ['email' => 'demo@example.test', 'created_at' => date('c')],
    'real-lead@platform.io' => ['email' => 'real-lead@platform.io', 'name' => 'Real Lead', 'created_at' => date('c')],
]]);
$det = launch_telemetry_detect_tenant($tId, workspace_get($tId));
e2e_ok(($det['audience_or_lead']['source'] ?? '') === 'crm', '自动检测：CRM 非 demo 线索点亮 audience_or_lead');

$csvPath = $tTenant . '/leads.csv';
$csvOld = date('c', time() - 3600);
file_put_contents($csvPath, "Real CSV Lead,real-csv@platform.io,13900001111,landing,test,70,{$csvOld},0\n", FILE_APPEND);
$det = launch_telemetry_detect_tenant($tId, workspace_get($tId));
e2e_ok(($det['audience_or_lead']['source'] ?? '') === 'leads_csv' && !empty($det['audience_or_lead']['reached']), '自动检测：leads.csv 非 is_demo 线索点亮（早于 CRM 时取更早时间）');

$orders = json_read($tTenant . '/shop/orders.json');
$orders['REAL-TELEMETRY-001'] = ['order_no' => 'REAL-TELEMETRY-001', 'email' => 'real-buyer@platform.io', 'amount' => 88, 'currency' => 'CNY', 'status' => 'paid', 'created_at' => date('c'), 'paid_at' => date('c')];
json_write($tTenant . '/shop/orders.json', $orders);
$det = launch_telemetry_detect_tenant($tId, workspace_get($tId));
e2e_ok(($det['first_order']['source'] ?? '') === 'shop_order', '自动检测：非 demo 已支付订单点亮 first_order');

// 留存 D7 / D30
$now = time();
$t4 = e2e_open_workspace('b2b', 'retention-a@platform.io', 'Retention A', 'Retention A Space');
$t4Id = $t4['ws_id'];
$old10 = $now - 10 * 86400;
launch_telemetry_track($t4Id, 'activated', ['source' => 'backdated'], ['at' => $old10, 'allow_repeat' => true, 'mirror_event_store' => false]);
workspace_update($t4Id, ['last_seen_at' => launch_telemetry_iso($old10)]);
$f4a = launch_telemetry_funnel($now);
$row4a = null;
foreach ($f4a['workspaces'] as $rw) if (($rw['id'] ?? '') === $t4Id) $row4a = $rw;
e2e_ok(is_array($row4a) && empty($row4a['stages']['retained_d7']['reached']) && !empty($row4a['stages']['retained_d7']['eligible']) && empty($row4a['stages']['retained_d30']['eligible']), 'D7：激活满 7 天但之后无真实活动 → eligible 但未留存');
launch_telemetry_track($t4Id, 'first_output', ['source' => 'retention-activity'], ['at' => $now, 'mirror_event_store' => false]);
$f4b = launch_telemetry_funnel($now);
$row4b = null;
foreach ($f4b['workspaces'] as $rw) if (($rw['id'] ?? '') === $t4Id) $row4b = $rw;
e2e_ok(is_array($row4b) && !empty($row4b['stages']['retained_d7']['reached']) && empty($row4b['stages']['retained_d30']['eligible']), 'D7：激活满 7 天后产生新活动 → retained_d7 达成；D30 尚未到期不误判');

$t5 = e2e_open_workspace('smb', 'retention-b@platform.io', 'Retention B', 'Retention B Space');
$t5Id = $t5['ws_id'];
$old35 = $now - 35 * 86400;
launch_telemetry_track($t5Id, 'activated', ['source' => 'backdated'], ['at' => $old35, 'allow_repeat' => true, 'mirror_event_store' => false]);
workspace_update($t5Id, ['last_seen_at' => launch_telemetry_iso($old35)]);
launch_telemetry_track($t5Id, 'agent_connected', ['source' => 'retention-activity'], ['at' => $now, 'mirror_event_store' => false]);
$f5 = launch_telemetry_funnel($now);
$row5 = null;
foreach ($f5['workspaces'] as $rw) if (($rw['id'] ?? '') === $t5Id) $row5 = $rw;
e2e_ok(is_array($row5) && !empty($row5['stages']['retained_d7']['reached']) && !empty($row5['stages']['retained_d30']['reached']) && !empty($row5['stages']['retained_d30']['eligible']), 'D30：激活满 30 天后有活动 → retained_d7 与 retained_d30 同时达成');

$funnel = $f5;
$stageIds = array_column((array)$funnel['stages'], 'id');
e2e_ok($stageIds === ['activated', 'first_output', 'agent_connected', 'audience_or_lead', 'first_order', 'retained_d7', 'retained_d30'], '漏斗按 7 阶段顺序输出（激活→首产出→Agent→线索→首单→D7→D30）');
$foundDrop = false;
foreach ((array)$funnel['dropoffs'] as $d) {
    if (!empty($d['action']) && (int)($d['count'] ?? 0) > 0 && !empty($d['label'])) $foundDrop = true;
}
e2e_ok($foundDrop && !empty($funnel['dropoffs']), '流失诊断按优先级列出流失阶段并给出下一步优化动作');
$rowT = null;
foreach ($funnel['workspaces'] as $rw) if (($rw['id'] ?? '') === $tId) $rowT = $rw;
e2e_ok(is_array($rowT) && ($rowT['next_stage'] ?? '') !== '' && ($rowT['next_action'] ?? '') !== '' && isset($rowT['usage'], $rowT['quota']), '工作空间明细带已完成阶段、下一步阶段/动作与配额用量');
$personaKeys = array_keys((array)$funnel['personas']);
e2e_ok(in_array('opc', $personaKeys, true) && in_array('creator', $personaKeys, true) && in_array('b2b', $personaKeys, true) && in_array('global', $personaKeys, true) && in_array('smb', $personaKeys, true), '漏斗按 5 类人群包分组统计');
$sumReached = 0;
foreach ($funnel['workspaces'] as $rw) if (!empty($rw['stages']['first_output']['reached'])) $sumReached++;
$foStage = null;
foreach ($funnel['stages'] as $st) if ($st['id'] === 'first_output') $foStage = $st;
e2e_ok(is_array($foStage) && (int)$foStage['count'] === $sumReached && $foStage['rate'] >= 0 && $foStage['step_rate'] > 0, '阶段计数与工作空间明细一致且转化率可计算');

// 周报
$rep = launch_weekly_report($now, true, ['suffix' => 'platform']);
$repId = (string)($rep['id'] ?? '');
$md = (string)($rep['markdown'] ?? '');
e2e_ok(!empty($rep['ok']) && $repId === 'weekly-' . date('Y-m-d', $now) . '-platform', '生成周报 ID：weekly-YYYY-MM-DD-platform');
e2e_ok(is_file((string)($rep['files']['json'] ?? '')) && is_file((string)($rep['files']['md'] ?? '')), '周报 JSON 与 Markdown 双文件落盘 launch/reports/');
$repJson = json_read((string)$rep['files']['json']);
e2e_ok(is_array($repJson) && (int)($repJson['summary']['first_order'] ?? -1) >= 1 && (int)($repJson['summary']['activated'] ?? 0) >= 1 && isset($repJson['summary']['top_dropoff'], $repJson['summary']['retained_d7']), '周报 JSON 含汇总指标与最大流失环节');
e2e_ok(str_contains($md, '# OpenFlow 公测激活漏斗周报') && str_contains($md, 'D7 / D30 留存') && str_contains($md, '下周优先优化') && str_contains($md, '演示数据（is_demo）已排除') && str_contains($md, 'Platform E2E Space'), '周报 Markdown 含概览 / 流失诊断 / 优化动作 / 工作空间明细');
$repList = launch_telemetry_reports(50);
$hitReport = null;
foreach ($repList as $rr) if (($rr['id'] ?? '') === $repId) $hitReport = $rr;
e2e_ok(is_array($hitReport) && !empty($hitReport['summary']) && is_file((string)($hitReport['md_file'] ?? '')), '周报历史列表可检索并定位 Markdown 文件');
$ephemeral = launch_weekly_report($now, false, ['suffix' => 'ephemeral']);
e2e_ok(($ephemeral['files']['json'] ?? 'x') === '' && ($ephemeral['files']['md'] ?? 'x') === '' && !is_file(invite_launch_dir() . '/reports/weekly-' . date('Y-m-d', $now) . '-ephemeral.json'), 'persist=false 只计算不落盘');

/* ───────────────────────── 5. 双环境 Preflight ───────────────────────── */
$envs = launch_preflight_envs();
e2e_ok(count($envs) === 2 && isset($envs['cn'], $envs['global']), '双环境体检定义：国内 cn / 出海 global');
$greenMail = ['_default' => 'smtp', 'smtp' => ['enabled' => true, 'params' => ['host' => 'smtp.resend.com', 'port' => 587, 'from' => 'hello@nownexts.com', 'user' => 'resend']]];
$dnsOk = ['domain' => 'nownexts.com', 'spf' => 'ok', 'dkim' => 'ok', 'dmarc' => 'ok', 'mx' => 'ok'];
$cnPay = [
    'alipay' => ['enabled' => true, 'app_id' => 'ali-app', 'private_key' => 'ali-pk', 'public_key' => 'ali-pub'],
    'wechat' => ['enabled' => true, 'mch_id' => 'wx-mch', 'api_key' => 'wx-key', 'app_id' => 'wx-app'],
];
$globalPay = [
    'stripe' => ['enabled' => true, 'params' => ['secret_key' => 'sk_test_x']],
    'crypto' => ['enabled' => true, 'address' => 'TXyz', 'notify_secret' => 'secret'],
];
$cnWechat = [
    'mp' => ['appid' => 'wx-mp-app', 'secret' => 'wx-mp-secret'],
    'wecom' => ['corp_id' => 'ww-corp', 'secret' => 'ww-secret', 'agent_id' => '1000002'],
];
$cnMirror = [
    'enabled' => true,
    'endpoint' => 'https://acct.r2.cloudflarestorage.com',
    'bucket' => 'nownexts-static',
    'access_key' => 'r2-ak',
    'secret_key' => 'r2-sk',
];
$cnPass = launch_preflight_run('cn', [
    'settings' => ['site_url' => 'https://nownexts.com', 'beian' => '沪ICP备12345678号'],
    'mail_channels' => $greenMail,
    'dns_auth' => $dnsOk,
    'payment_channels' => $cnPay,
    'wechat' => $cnWechat,
    'media_mirror' => $cnMirror,
]);
$byId = static function (array $run): array {
    $map = [];
    foreach ((array)($run['checks'] ?? []) as $c) $map[(string)$c['id']] = $c;
    return $map;
};
$cnMap = $byId($cnPass);
e2e_ok(!empty($cnPass['ok']) && (int)($cnPass['summary']['red'] ?? -1) === 0 && (int)($cnPass['summary']['green'] ?? 0) === 8, '国内环境全绿：域名 HTTPS / 域名 / SMTP / SPF-DKIM-DMARC / 支付宝微信 / 微信生态 / R2-CDN / ICP 备案');
e2e_ok(($cnMap['domain_https']['status'] ?? '') === 'green' && ($cnMap['mail_auth']['status'] ?? '') === 'green' && ($cnMap['payment_cn']['status'] ?? '') === 'green' && ($cnMap['wechat_ecosystem']['status'] ?? '') === 'green' && ($cnMap['cdn_r2']['status'] ?? '') === 'green' && ($cnMap['cn_beian']['status'] ?? '') === 'green' && $cnMap['cn_beian']['fix'] === null, '国内体检逐项命中绿灯且无需修复指引');

$cnFail = launch_preflight_run('cn', [
    'settings' => ['site_url' => 'http://localhost:8080'],
    'mail_channels' => [],
    'dns_auth' => ['spf' => 'missing', 'dkim' => 'missing', 'dmarc' => 'missing'],
    'payment_channels' => [],
]);
$cnFailMap = $byId($cnFail);
e2e_ok(empty($cnFail['ok']) && (int)($cnFail['summary']['red'] ?? 0) === 6 && count((array)$cnFail['red']) === 6 && (int)($cnFail['summary']['yellow'] ?? 0) === 2, '国内环境全红场景：6 项红灯阻断上线 + 微信生态/R2 可选黄灯（ok=false）');
$fixesOk = true;
foreach ((array)$cnFail['fixes'] as $fx) {
    if (empty($fx['fix']['title']) || empty($fx['fix']['steps']) || empty($fx['fix']['href']) || empty($fx['fix']['action'])) $fixesOk = false;
}
e2e_ok($fixesOk && count((array)$cnFail['fixes']) === 8, '每个红/黄灯项都附带「一步修复指南」（标题/步骤/后台直达链接/按钮文案）');
e2e_ok(($cnFailMap['domain_https']['fix']['href'] ?? '') === '/settings' && ($cnFailMap['mail_smtp']['fix']['href'] ?? '') === '/mail-settings' && ($cnFailMap['payment_cn']['fix']['href'] ?? '') === '/payment-settings' && ($cnFailMap['cn_beian']['fix']['href'] ?? '') === '/settings' && ($cnFailMap['wechat_ecosystem']['fix']['href'] ?? '') === '/wechat-mp' && ($cnFailMap['cdn_r2']['fix']['href'] ?? '') === '/storage', '红灯/黄灯修复指南直达对应配置页');

$cnYellow = launch_preflight_run('cn', [
    'settings' => ['site_url' => 'https://nownexts.com', 'beian' => '沪ICP备12345678号'],
    'mail_channels' => $greenMail,
    'dns_auth' => ['spf' => 'ok', 'dkim' => 'ok', 'dmarc' => 'missing'],
    'payment_channels' => ['alipay' => ['enabled' => true, 'app_id' => 'ali-app']],
]);
$cnYellowMap = $byId($cnYellow);
e2e_ok(!empty($cnYellow['ok']) && (int)($cnYellow['summary']['yellow'] ?? 0) === 4 && (int)($cnYellow['summary']['red'] ?? 0) === 0, '国内黄灯项不阻断上线（DMARC 缺失 / 支付参数不完整 / 微信生态 / R2 可选增强）');
e2e_ok(($cnYellowMap['mail_auth']['status'] ?? '') === 'yellow' && ($cnYellowMap['payment_cn']['status'] ?? '') === 'yellow' && ($cnYellowMap['wechat_ecosystem']['status'] ?? '') === 'yellow' && ($cnYellowMap['cdn_r2']['status'] ?? '') === 'yellow' && count((array)$cnYellow['fixes']) === 4 && ($cnYellowMap['payment_cn']['fix']['action'] ?? '') === '补齐支付宝/微信参数', '黄灯项给出具体补齐步骤与提示文案');

$globalPass = launch_preflight_run('global', [
    'settings' => ['site_url' => 'https://global.nownexts.com', 'multilang_enabled' => true, 'multilang_languages' => 'en,ja,ko'],
    'mail_channels' => $greenMail,
    'dns_auth' => $dnsOk,
    'payment_channels' => $globalPay,
    'consent' => ['mode' => 'explicit'],
    'unsubscribe_ready' => true,
]);
$globalMap = $byId($globalPass);
e2e_ok(!empty($globalPass['ok']) && (int)($globalPass['summary']['green'] ?? 0) === 8 && (int)($globalPass['summary']['red'] ?? -1) === 0, '出海环境全绿：HTTPS / SMTP / SPF-DKIM-DMARC / Stripe-Crypto / GDPR / 一键退订 / 多语言');
e2e_ok(($globalMap['payment_global']['status'] ?? '') === 'green' && ($globalMap['gdpr_consent']['status'] ?? '') === 'green' && ($globalMap['one_click_unsubscribe']['status'] ?? '') === 'green' && ($globalMap['multilang_ready']['status'] ?? '') === 'green', '出海专项检查（国际收款 / GDPR / 退订 / 多语言）逐项变绿');

$globalFail = launch_preflight_run('global', [
    'settings' => ['site_url' => 'https://global.nownexts.com', 'multilang_enabled' => false],
    'mail_channels' => [],
    'dns_auth' => ['spf' => 'missing', 'dkim' => 'missing', 'dmarc' => 'missing'],
    'payment_channels' => [],
    'consent' => ['mode' => 'off'],
    'unsubscribe_ready' => false,
]);
$globalFailMap = $byId($globalFail);
e2e_ok(empty($globalFail['ok']) && (int)($globalFail['summary']['red'] ?? 0) === 5 && ($globalFailMap['multilang_ready']['status'] ?? '') === 'yellow', '出海缺配场景：5 项红灯 + 多语言黄灯');
e2e_ok(($globalFailMap['gdpr_consent']['fix']['href'] ?? '') === '/consent' && strlen((string)($globalFailMap['gdpr_consent']['fix']['steps'][0] ?? '')) > 0 && ($globalFailMap['payment_global']['fix']['href'] ?? '') === '/payment-settings' && ($globalFailMap['one_click_unsubscribe']['fix']['href'] ?? '') === '/email', 'GDPR / 国际收款 / 退订红灯均有一键修复步骤与后台入口');

$globalDefaultUnsub = launch_preflight_run('global', [
    'settings' => ['site_url' => 'https://global.nownexts.com', 'multilang_enabled' => true, 'multilang_languages' => 'en,ja'],
    'mail_channels' => $greenMail,
    'dns_auth' => $dnsOk,
    'payment_channels' => $globalPay,
    'consent' => ['mode' => 'explicit'],
]);
$gduMap = $byId($globalDefaultUnsub);
e2e_ok(($gduMap['one_click_unsubscribe']['status'] ?? '') === 'green' && !empty($globalDefaultUnsub['ok']), '未显式注入时自动检测 /api/unsubscribe.php 与签名退订链接为绿灯');

$allRun = launch_preflight_run('all', [
    'settings' => ['site_url' => 'https://nownexts.com', 'beian' => '沪ICP备12345678号', 'multilang_enabled' => true, 'multilang_languages' => 'en,ja'],
    'mail_channels' => $greenMail,
    'dns_auth' => $dnsOk,
    'payment_channels' => array_merge($cnPay, $globalPay),
    'wechat' => $cnWechat,
    'media_mirror' => $cnMirror,
    'consent' => ['mode' => 'explicit'],
    'unsubscribe_ready' => true,
]);
e2e_ok(!empty($allRun['ok']) && ($allRun['env'] ?? '') === 'all' && isset($allRun['envs']['cn'], $allRun['envs']['global']) && (int)$allRun['summary']['total'] === 16, '双环境联合体检 all 汇总 8 + 8 = 16 项检查');
$saved = launch_preflight_save_last($allRun);
$lastCn = launch_preflight_last('cn');
$lastGl = launch_preflight_last('global');
e2e_ok($saved && is_file(invite_launch_dir() . '/preflight.json') && is_array($lastCn) && is_array($lastGl) && ($lastCn['env'] ?? '') === 'cn' && ($lastGl['env'] ?? '') === 'global', '最近一次双环境体检结果持久化并可分别读取 cn / global');

/* ───────────────────────── 6. join.php / launch-center 边界 ───────────────────────── */
$joinInv = invite_create(['persona_pack' => 'b2b', 'label' => 'Join Page E2E']);
$joinCode = (string)($joinInv['invite']['code'] ?? '');
$execPhp = static function (string $phpCode, array $extraEnv = []) use ($root, $data, $upload): array {
    $script = sys_get_temp_dir() . '/of-v5-platform-' . getmypid() . '-' . bin2hex(random_bytes(4)) . '.php';
    file_put_contents($script, "<?php\ndeclare(strict_types=1);\n" . $phpCode);
    $env = getenv();
    if (!is_array($env)) $env = [];
    $env['OF_DATA_DIR'] = $data;
    $env['OF_UPLOAD_DIR'] = $upload;
    unset($env['OF_MULTI_TENANT'], $env['OF_TENANT_ROOT']);
    foreach ($extraEnv as $k => $v) $env[$k] = $v;
    $proc = proc_open([PHP_BINARY, $script], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root, $env);
    $out = '';
    $err = '';
    if (is_resource($proc)) {
        $out = (string)stream_get_contents($pipes[1]);
        $err = (string)stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($proc);
    }
    @unlink($script);
    return ['out' => $out, 'err' => $err];
};
$joinRender = $execPhp('$_SERVER["HTTP_HOST"]="localhost";$_SERVER["REQUEST_METHOD"]="GET";$_SERVER["REQUEST_URI"]="/join.php?code=' . addslashes($joinCode) . '";$_GET["code"]="' . addslashes($joinCode) . '";require ' . var_export($root . '/join.php', true) . ';');
$joinHtml = $joinRender['out'];
e2e_ok(str_contains($joinHtml, $joinCode) && str_contains($joinHtml, '商业增长包') && str_contains($joinHtml, 'name="_csrf_token"') && str_contains($joinHtml, 'action="/join.php?code=') && str_contains($joinHtml, 'name="email"') && str_contains($joinHtml, 'name="password"'), '公开 join.php 用有效邀请码渲染人群包预览与开通表单（含 CSRF 字段）');
e2e_ok(str_contains($joinHtml, 'noindex') && str_contains($joinHtml, '30 秒创建独立工作空间'), 'join.php 禁止收录并展示 30 秒开通说明');

$joinInvalid = $execPhp('$_SERVER["HTTP_HOST"]="localhost";$_SERVER["REQUEST_METHOD"]="GET";$_SERVER["REQUEST_URI"]="/join.php?code=INV-NOPE-0000";$_GET["code"]="INV-NOPE-0000";require ' . var_export($root . '/join.php', true) . ';');
e2e_ok(str_contains($joinInvalid['out'], '邀请链接不可用') && str_contains($joinInvalid['out'], '邀请码不存在'), 'join.php 对无效邀请码渲染友好错误页');

$admin403Code = <<<'PHP'
$sessDir = sys_get_temp_dir() . '/of-v5-sess-' . getmypid() . '-' . bin2hex(random_bytes(4));
@mkdir($sessDir, 0700, true);
ini_set('session.save_path', $sessDir);
$sid = 'ofv5' . bin2hex(random_bytes(5));
$vals = [
    'admin_login' => true,
    'admin_user' => 'owner@platform.io',
    'admin_role' => 'admin',
    'admin_name' => '周主理',
    'of_workspace_id' => getenv('V5_WS_ID'),
    'of_workspace_token' => getenv('V5_WS_TOKEN'),
];
$sess = '';
foreach ($vals as $k => $v) $sess .= $k . '|' . serialize($v);
file_put_contents($sessDir . '/sess_' . $sid, $sess);
$_COOKIE['PHPSESSID'] = $sid;
register_shutdown_function(static function () use ($sessDir): void { foreach (glob($sessDir . '/*') ?: [] as $f) @unlink($f); @rmdir($sessDir); });
$_SERVER['HTTP_HOST'] = 'localhost';
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REQUEST_URI'] = '/xmp/launch-center.php';
require __DIR__ . '/../admin/config.php';
restore_exception_handler();
require __DIR__ . '/../admin/launch-center.php';
PHP;
$admin403Code = str_replace(["require __DIR__ . '/../admin/config.php';", "require __DIR__ . '/../admin/launch-center.php';"], ['require ' . var_export($root . '/admin/config.php', true) . ';', 'require ' . var_export($root . '/admin/launch-center.php', true) . ';'], $admin403Code);
$admin403 = $execPhp($admin403Code, ['V5_WS_ID' => $ws1Id, 'V5_WS_TOKEN' => $ws1Token]);
e2e_ok(str_contains($admin403['out'], '无权访问') && str_contains($admin403['out'], '公测与落地中心仅主站管理员可用'), '隔离工作空间会话访问 /xmp 公测中心被 403 拒绝，避免跨租户数据泄露');

e2e_ok(is_file($root . '/admin/launch-center.php') && str_contains((string)@file_get_contents($root . '/includes/admin-nav.php'), "'launch-center'"), '后台导航已注册公测与落地中心入口');

e2e_finish($boot['tmp']);
