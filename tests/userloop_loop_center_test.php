<?php
declare(strict_types=1);
/**
 * 契约测试：UserLoop 增长 Loop 中心（自动洞察汇总 → 快速建 Loop → 跑一圈 → 回验 → 放量自转）
 *   php tests/userloop_loop_center_test.php
 */

$tmpData = sys_get_temp_dir() . '/of_ulo_center_' . bin2hex(random_bytes(4));
foreach (['userloop', 'cdp', 'cache', 'members', 'shop', 'reports', 'inflow', 'submissions', 'forms', 'mail', 'email'] as $d) {
    @mkdir($tmpData . '/' . $d, 0755, true);
}
define('DATA_DIR', $tmpData);
define('SITE_ROOT', dirname(__DIR__));
$_SERVER['HTTP_HOST'] = 'example.test';
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';

require_once dirname(__DIR__) . '/admin/config.php';
restore_exception_handler();
Database::reset();
Database::migrate();
require_once dirname(__DIR__) . '/lib/CdpProfileStore.php';
cdp_profile_ensure();
require_once dirname(__DIR__) . '/lib/UserLoopInsights.php';
require_once dirname(__DIR__) . '/lib/UserLoopEngine.php';
require_once dirname(__DIR__) . '/lib/PayFlowCommerce.php';
require_once dirname(__DIR__) . '/lib/McpTools.php';
require_once dirname(__DIR__) . '/lib/McpGuard.php';
require_once dirname(__DIR__) . '/lib/EmailDeliverability.php';
require_once dirname(__DIR__) . '/lib/FrequencyCap.php';

$pass = 0;
$fail = 0;
function ok(bool $cond, string $label): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  [PASS] {$label}\n"; }
    else { $fail++; echo "  [FAIL] {$label}\n"; }
}

echo "=== UserLoop 增长 Loop 中心契约测试 ===\n";

// 真实投递注入点（ae_deliver_message 优先使用 of_mail_deliver）：
// 默认模拟"未配置邮件通道"，用 $GLOBALS['OF_TEST_MAIL_OK'] 切换成"真的发出"。
$GLOBALS['OF_TEST_MAIL_OK'] = false;
$GLOBALS['OF_TEST_MAIL_SENT'] = [];
function of_mail_deliver(string $to, string $subject, string $body): bool {
    if (empty($GLOBALS['OF_TEST_MAIL_OK'])) return false;
    $GLOBALS['OF_TEST_MAIL_SENT'][] = ['to' => $to, 'subject' => $subject];
    return true;
}

$now = time();
$fmt = static fn(int $daysAgo): string => date('Y-m-d H:i:s', $now - $daysAgo * 86400);

// ── 测试数据：3 位画像 + inFlow 分群（引擎格式 & CDP 格式）──
json_write(DATA_DIR . '/members/index.json', [
    ['id' => 'm1', 'email' => 'a@example.test', 'name' => 'Alice', 'updated_at' => $fmt(40)],
    ['id' => 'm2', 'email' => 'b@example.test', 'name' => 'Bob',   'updated_at' => $fmt(1)],
    ['id' => 'm3', 'email' => 'c@example.test', 'name' => 'Carol', 'updated_at' => $fmt(20)],
]);

cdp_profile_put('v_dormant', [
    'visitor_id' => 'v_dormant', 'member_id' => 'm1',
    'first_seen' => $fmt(60), 'last_seen' => $fmt(40),
    'properties' => ['email' => 'a@example.test', 'name' => 'Alice'],
    'tags'       => ['沉睡客'],
    'summaries'  => ['purchase_count' => 1, 'purchase_amount_total' => 199, 'page_views_30d' => 0],
    'lifecycle'  => ['stage' => 'dormant'],
    'segment_memberships' => [],
]);
cdp_profile_put('v_active', [
    'visitor_id' => 'v_active', 'member_id' => 'm2',
    'first_seen' => $fmt(2), 'last_seen' => $fmt(1),
    'properties' => ['email' => 'b@example.test', 'name' => 'Bob'],
    'tags'       => ['新线索'],
    'summaries'  => ['purchase_count' => 0, 'purchase_amount_total' => 0, 'page_views_30d' => 3],
    'lifecycle'  => ['stage' => 'active'],
    'segment_memberships' => [],
]);
cdp_profile_put('v_vip', [
    'visitor_id' => 'v_vip', 'member_id' => 'm3',
    'first_seen' => $fmt(20), 'last_seen' => $fmt(1),
    'properties' => ['email' => 'c@example.test', 'name' => 'Carol'],
    'tags'       => ['活跃潜客'],
    'summaries'  => ['purchase_count' => 2, 'purchase_amount_total' => 500, 'page_views_30d' => 5],
    'lifecycle'  => ['stage' => 'active'],
    'segment_memberships' => [],
]);

json_write(DATA_DIR . '/segments.json', [
    ['id' => 'seg_active', 'name' => '活跃潜客', 'operator' => 'and', 'rules' => [
        ['field' => 'is_purchased', 'operator' => 'eq', 'value' => 0],
        ['field' => 'page_views_30d', 'operator' => 'gte', 'value' => 1],
    ]],
    ['id' => 'seg_empty', 'name' => '空分群', 'operator' => 'and', 'rules' => [
        ['field' => 'total_spent', 'operator' => 'gt', 'value' => 999999],
    ]],
]);
json_write(DATA_DIR . '/cdp/segments.json', [
    ['id' => 'cdp_seg_vip', 'name' => '高价值老客', 'operator' => 'and', 'rules' => [
        ['type' => 'summary', 'field' => 'purchase_amount_total', 'operator' => 'gte', 'value' => 100],
    ]],
]);

// ── 1. 自动洞察汇总：CDP 结论 + inFlow 分群 + 标签 ──
$ins = ulo_insights_refresh(true);
$insIds = array_column($ins, 'id');
ok(count($ins) >= 6, '自动汇总出多条洞察（实际 ' . count($ins) . ' 条）');
ok(in_array('cdp:lifecycle_dormant', $insIds, true), 'CDP 沉睡结论自动形成洞察');
ok(in_array('cdp:active_unpurchased', $insIds, true), 'CDP 活跃未付费结论自动形成洞察');

$tagSleep = array_values(array_filter($ins, static fn(array $i): bool => ($i['kind'] ?? '') === 'tag' && ($i['audience']['tag'] ?? '') === '沉睡客'));
ok(count($tagSleep) === 1 && ($tagSleep[0]['action']['type'] ?? '') === 'send_coupon' && (float)($tagSleep[0]['action']['value'] ?? 0) === 15.0, '标签特征结论自动进入 UserLoop 并给出动作');

$segActive = array_values(array_filter($ins, static fn(array $i): bool => ($i['kind'] ?? '') === 'segment' && ($i['audience']['name'] ?? '') === '活跃潜客'));
ok(count($segActive) === 1 && str_contains((string)$segActive[0]['conclusion'], '1 人'), 'inFlow 引擎分群结论自动汇总');

$segCdp = array_values(array_filter($ins, static fn(array $i): bool => ($i['kind'] ?? '') === 'segment' && ($i['audience']['name'] ?? '') === '高价值老客'));
ok(count($segCdp) === 1 && str_contains((string)$segCdp[0]['conclusion'], '2 人'), 'CDP 格式分群结论自动汇总');

$segEmpty = array_values(array_filter($ins, static fn(array $i): bool => ($i['kind'] ?? '') === 'segment' && ($i['audience']['name'] ?? '') === '空分群'));
ok(count($segEmpty) === 1 && ($segEmpty[0]['severity'] ?? '') === 'low' && ($segEmpty[0]['action']['type'] ?? '') === 'notify', '0 人分群给出低频通知洞察');

$store1 = ulo_store_read();
ok(!empty($store1['base']) && (int)$store1['updated_at'] > 0, '洞察缓存落盘 data/userloop/insights-store.json');
ulo_insights_refresh(false);
$store2 = ulo_store_read();
ok((int)$store2['updated_at'] === (int)$store1['updated_at'], 'TTL 内复用缓存不重复计算');

// ── 2. 人群解析 ──
$u = ulo_audience_resolve(['type' => 'dormant', 'days' => 30]);
ok(count($u) === 1 && ($u[0]['email'] ?? '') === 'a@example.test', '人群：沉睡 ≥30 天');
$u = ulo_audience_resolve(['type' => 'tag', 'tag' => '新线索']);
ok(count($u) === 1 && ($u[0]['email'] ?? '') === 'b@example.test' && ($u[0]['key'] ?? '') === 'v_active', '人群：标签包含');
$u = ulo_audience_resolve(['type' => 'segment', 'id' => 'seg_active']);
ok(count($u) === 1 && ($u[0]['email'] ?? '') === 'b@example.test', '人群：inFlow 引擎分群');
$u = ulo_audience_resolve(['type' => 'segment', 'id' => 'cdp_seg_vip']);
ok(count($u) === 2, '人群：CDP 格式分群匹配 2 人');
$u = ulo_audience_resolve(['type' => 'active_unpurchased', 'days' => 14]);
ok(count($u) === 1 && ($u[0]['email'] ?? '') === 'b@example.test', '人群：近 14 天活跃未付费');
$u = ulo_audience_resolve(['type' => 'new', 'days' => 7]);
ok(count($u) === 1 && ($u[0]['email'] ?? '') === 'b@example.test', '人群：近 7 天新用户');
$u = ulo_audience_resolve(['type' => 'nl', 'query' => '近7天活跃且未付费']);
ok(count($u) === 1 && ($u[0]['email'] ?? '') === 'b@example.test' && ($u[0]['key'] ?? '') === 'v_active', '人群：自然语言筛选并映射回画像结构');

// ── 3. 一句话 AI 草稿（无 AI 配置走规则）──
$d = ulo_draft_from_text('给 30 天没来的沉睡用户发 10% 优惠券，7 天内看成交', 'admin');
$dr = (array)($d['draft'] ?? []);
ok(!empty($d['ok']), '一句话草稿解析成功');
ok(($dr['audience']['type'] ?? '') === 'dormant' && (int)($dr['audience']['days'] ?? 0) === 30, '草稿识别人群：沉睡 30 天');
ok(($dr['action']['type'] ?? '') === 'send_coupon' && (float)($dr['action']['value'] ?? 0) === 10.0, '草稿识别动作：发 10% 优惠券');
ok(($dr['goal_event'] ?? '') === 'purchase' && (int)($dr['window_days'] ?? 0) === 7, '草稿识别验证目标与窗口');
ok(($dr['source'] ?? '') === 'rules', '无 AI 配置时标记规则来源');
$d2 = ulo_draft_from_text('给已付费老客打上「复购重点」标签');
ok(($d2['draft']['audience']['type'] ?? '') === 'purchased' && ($d2['draft']['action']['type'] ?? '') === 'add_tag' && ($d2['draft']['action']['tag'] ?? '') === '复购重点', '草稿识别已付费人群 + 打标签动作');
ok(empty(ulo_draft_from_text('')['ok']), '空白输入返回失败');

// ── 3.5 数字真实性：未真正发出不得计为触达；notify 不得计为触达 ──
$cHonest = ulo_loop_create([
    'name'        => '未配置邮件通道的邮件 Loop',
    'source'      => 'manual',
    'audience'    => ['type' => 'tag', 'tag' => '活跃潜客'],
    'action'      => ['type' => 'send_email', 'subject' => '测试 {name}', 'body' => '你好 {name}'],
    'goal_event'  => 'page_view',
    'window_days' => 7,
], 'tester');
$runHonest = ulo_loop_run_round((string)$cHonest['loop']['id'], ['now_ts' => $now, 'operator' => 'tester']);
$rh = (array)($runHonest['round'] ?? []);
ok(empty($runHonest['ok']) && (int)($rh['touched_count'] ?? -1) === 0 && ($rh['status'] ?? '') === 'failed', '未真正发出时触达数为 0 且轮次判失败（不再报假成功）');
ok((int)($rh['action_result']['not_delivered'] ?? 0) === 1 && str_contains((string)($rh['note'] ?? ''), '未真正发出'), '轮次记录未送达人数并说明原因');
$outboxHonest = json_read(DATA_DIR . '/mail-outbox.json');
ok(is_array($outboxHonest) && count($outboxHonest) >= 1, '未发出时仍透明落发件队列（不丢消息）');
ok((string)($rh['action_result']['sample'][0]['error'] ?? '') === 'not_delivered:outbox_queued', '样本里标明未送达原因');

$cNotify = ulo_loop_create([
    'name'        => '只通知管理员的 Loop',
    'source'      => 'manual',
    'audience'    => ['type' => 'tag', 'tag' => '沉睡客'],
    'action'      => ['type' => 'notify', 'title' => '待处理', 'body' => '请到 UserLoop 查看'],
    'goal_event'  => 'page_view',
    'window_days' => 7,
], 'tester');
$runNotify = ulo_loop_run_round((string)$cNotify['loop']['id'], ['now_ts' => $now, 'operator' => 'tester']);
$rn = (array)($runNotify['round'] ?? []);
ok((int)($rn['touched_count'] ?? -1) === 0 && ($rn['status'] ?? '') === 'failed', 'notify 只通知管理员，触达数必须为 0');
ok(!empty($rn['action_result']['admin_notified']) && (int)($rn['action_result']['notified_targets'] ?? 0) === 1, 'notify 单独记录"已通知管理员"与目标人数');
ok(str_contains((string)($rn['note'] ?? ''), '通知管理员'), 'notify 轮次说明为什么不计触达');

// 抑制名单：退订/硬退信的人不得再发
email_suppress('c@example.test', 'unsubscribe');
$cSup = ulo_loop_create([
    'name'        => '命中抑制名单的邮件 Loop',
    'source'      => 'manual',
    'audience'    => ['type' => 'tag', 'tag' => '活跃潜客'],
    'action'      => ['type' => 'send_email', 'subject' => '测试 {name}', 'body' => '你好 {name}'],
    'goal_event'  => 'page_view',
    'window_days' => 7,
], 'tester');
$runSup = ulo_loop_run_round((string)$cSup['loop']['id'], ['now_ts' => $now, 'operator' => 'tester']);
$rs = (array)($runSup['round'] ?? []);
ok((int)($rs['touched_count'] ?? -1) === 0 && (int)($rs['action_result']['skipped'] ?? 0) === 1, '抑制名单命中：跳过且触达数为 0');
ok((string)($rs['action_result']['sample'][0]['error'] ?? '') === 'suppressed', '样本标明跳过原因 suppressed');
ok(str_contains((string)($rs['note'] ?? ''), '抑制名单或频控'), '轮次说明这是护栏生效而非故障');
email_unsuppress('c@example.test');

// 频控：当日邮件已达上限的人不得再发（默认 email_daily = 2）
freq_log('m3', 'email', '预置触达 1');
freq_log('m3', 'email', '预置触达 2');
$cCap = ulo_loop_create([
    'name'        => '命中频控的邮件 Loop',
    'source'      => 'manual',
    'audience'    => ['type' => 'tag', 'tag' => '活跃潜客'],
    'action'      => ['type' => 'send_email', 'subject' => '测试 {name}', 'body' => '你好 {name}'],
    'goal_event'  => 'page_view',
    'window_days' => 7,
], 'tester');
$runCap = ulo_loop_run_round((string)$cCap['loop']['id'], ['now_ts' => $now, 'operator' => 'tester']);
$rc = (array)($runCap['round'] ?? []);
ok((int)($rc['touched_count'] ?? -1) === 0 && (string)($rc['action_result']['sample'][0]['error'] ?? '') === 'freq_capped', '频控命中：跳过且触达数为 0');

// 之后的用例模拟"邮件通道已配置、真的发出"
$GLOBALS['OF_TEST_MAIL_OK'] = true;

// ── 4. 从洞察建 Loop → 跑一轮 → 幂等去重 → 回验无效 ──
$c1 = ulo_loop_create(['insight_id' => 'cdp:lifecycle_dormant', 'auto_scale' => 1, 'max_rounds' => 2], 'tester');
ok(!empty($c1['ok']) && (int)($c1['audience_preview'] ?? 0) === 1, '洞察一键建 Loop 并预览人群 1 人');
$lp1 = (array)$c1['loop'];
ok(($lp1['source'] ?? '') === 'insight' && ($lp1['goal_event'] ?? '') === 'page_view' && (int)($lp1['window_days'] ?? 0) === 7, 'Loop 继承洞察的人群 / 动作 / 目标 / 窗口');
ok(empty(ulo_loop_create(['insight_id' => 'not-exist'])['ok']), '不存在的洞察拒绝建 Loop');
ok(empty(ulo_loop_create(['audience' => ['type' => 'tag', 'tag' => ''], 'action' => ['type' => 'send_email']])['ok']), '空标签人群拒绝建 Loop');

$r1 = ulo_loop_run_round((string)$lp1['id'], ['now_ts' => $now, 'operator' => 'tester']);
ok(!empty($r1['ok']) && (int)($r1['round']['touched_count'] ?? 0) === 1 && ($r1['round']['status'] ?? '') === 'verifying', '跑第一轮触达 1 人并进入验证中');
ok((string)($r1['round']['action_result']['sample'][0]['mode'] ?? '') === 'mail_sent', '真实发出时记录投递模式 mail_sent');
$outbox = json_read(DATA_DIR . '/mail-outbox.json');
ok(is_array($outbox) && count($outbox) >= 1 && ($outbox[0]['to'] ?? '') === 'a@example.test', '发邮件动作透明写入 mail-outbox');

$r1b = ulo_loop_run_round((string)$lp1['id'], ['now_ts' => $now + 60, 'operator' => 'tester']);
ok(empty($r1b['ok']) && ($r1b['error'] ?? '') === 'no_new_audience', '已触达用户不重复打扰（无新人群时不建轮次）');

$v1 = ulo_loop_verify((string)$r1['round']['id'], $now + 8 * 86400, true);
ok(!empty($v1['ok']) && ($v1['verdict'] ?? '') === 'ineffective', '回验期满无转化判为未达预期');
$fb = ulo_insights_all(true, false);
ok(($fb[0]['kind'] ?? '') === 'loop' && ($fb[0]['id'] ?? '') === 'loop:' . (string)$r1['round']['id'] && ($fb[0]['verdict'] ?? '') === 'ineffective', '回验结论自动写回洞察流');

// ── 5. 发券 Loop → 真实订单回验有效 → 放量只触达新流入人群 ──
$c2 = ulo_loop_create([
    'name'        => '新线索首单券',
    'source'      => 'manual',
    'audience'    => ['type' => 'tag', 'tag' => '新线索'],
    'action'      => ['type' => 'send_coupon', 'kind' => 'percent', 'value' => 10, 'subject' => '首单券 {name}', 'body' => '你好 {name}，优惠已到账'],
    'goal_event'  => 'purchase',
    'window_days' => 7,
    'auto_scale'  => 1,
    'max_rounds'  => 3,
], 'tester');
ok(!empty($c2['ok']) && (int)($c2['audience_preview'] ?? 0) === 1, '手动筛选建 Loop（标签人群）');
$loop2Id = (string)$c2['loop']['id'];
$run21 = ulo_loop_run_round($loop2Id, ['now_ts' => $now, 'operator' => 'tester']);
ok(!empty($run21['ok']) && (int)($run21['round']['touched_count'] ?? 0) === 1, '发券 Loop 第一轮触达 1 人');
$coupons = Database::query("SELECT * FROM pf_coupons");
ok(count($coupons) === 1 && ($coupons[0]['kind'] ?? '') === 'percent' && (float)$coupons[0]['value'] === 10.0 && (int)$coupons[0]['max_uses'] === 1, '发券动作真实写入 pf_coupons 券码');

Database::execute(
    "INSERT INTO pf_orders (order_no, email, amount, status, paid_at, created_at) VALUES (?,?,?,?,?,?)",
    ['ULP-1', 'b@example.test', 99, 'paid', date('Y-m-d H:i:s', $now + 600), date('Y-m-d H:i:s', $now)]
);
$ver21 = ulo_loop_verify((string)$run21['round']['id'], $now + 1200, false);
ok(!empty($ver21['ok']) && ($ver21['verdict'] ?? '') === 'effective' && (int)($ver21['round']['converted_count'] ?? 0) === 1 && (float)($ver21['round']['rate'] ?? 0) === 1.0, '真实付费订单命中回验，跑赢基线判为有效');
$lp2a = ulo_loop_get($loop2Id);
ok((int)($lp2a['effective_rounds'] ?? 0) === 1 && ($lp2a['last_verdict'] ?? '') === 'effective', 'Loop 累计有效次数与最新结论更新');

cdp_profile_put('v_new2', [
    'visitor_id' => 'v_new2', 'member_id' => 'm4',
    'first_seen' => date('Y-m-d H:i:s', $now), 'last_seen' => date('Y-m-d H:i:s', $now),
    'properties' => ['email' => 'd@example.test', 'name' => 'Dave'],
    'tags'       => ['新线索'],
    'summaries'  => ['purchase_count' => 0],
    'lifecycle'  => ['stage' => 'new'],
]);
$scale1 = ulo_loop_scale($loop2Id, ['now_ts' => $now + 1800, 'operator' => 'tester']);
ok(!empty($scale1['ok']) && (int)($scale1['round']['round_no'] ?? 0) === 2 && (int)($scale1['round']['touched_count'] ?? 0) === 1, '放量跑出第 2 轮触达 1 人');
$touched2 = array_column((array)($scale1['round']['touched'] ?? []), 'email');
ok($touched2 === ['d@example.test'], '放量只触达新流入人群（排除已触达）');
ok((int)($scale1['loop']['scale_count'] ?? 0) === 1, '放量计数 +1');

Database::execute(
    "INSERT INTO pf_orders (order_no, email, amount, status, paid_at, created_at) VALUES (?,?,?,?,?,?)",
    ['ULP-2', 'd@example.test', 120, 'paid', date('Y-m-d H:i:s', $now + 2400), date('Y-m-d H:i:s', $now + 1800)]
);
$ver22 = ulo_loop_verify((string)$scale1['round']['id'], $now + 3000, false);
ok(!empty($ver22['ok']) && ($ver22['verdict'] ?? '') === 'effective', '第 2 轮回验同样有效');

// ── 6. 心跳自转：刷新洞察 + 有效且开启自动放量 → 自动跑下一轮 ──
cdp_profile_put('v_new3', [
    'visitor_id' => 'v_new3', 'member_id' => 'm5',
    'first_seen' => date('Y-m-d H:i:s', $now), 'last_seen' => date('Y-m-d H:i:s', $now),
    'properties' => ['email' => 'e@example.test', 'name' => 'Eve'],
    'tags'       => ['新线索'],
    'summaries'  => ['purchase_count' => 0],
    'lifecycle'  => ['stage' => 'new'],
]);
$hb = ulo_heartbeat($now + 3600, false);
ok(!empty($hb['insights_refreshed']), '心跳刷新自动汇总洞察');
ok((int)($hb['scaled'] ?? 0) >= 1, '心跳对有效且开启自动放量的 Loop 自动放量');
$rounds2 = ulo_loop_rounds($loop2Id, 5);
ok(count($rounds2) === 3 && (int)($rounds2[0]['round_no'] ?? 0) === 3 && ($rounds2[0]['status'] ?? '') === 'verifying', '心跳自动跑出第 3 轮并进入验证中');
$touched3 = array_column((array)($rounds2[0]['touched'] ?? []), 'email');
ok($touched3 === ['e@example.test'], '心跳放量只触达新流入的 e@example.test');
ok((int)(ulo_loop_get($loop2Id)['scale_count'] ?? 0) === 2, '心跳放量计数累加');

$stats = ulo_loop_stats();
ok((int)$stats['total'] >= 2 && (int)$stats['touched'] >= 4 && (int)$stats['effective_rounds'] >= 2 && (int)$stats['ineffective_rounds'] >= 1, 'Loop 汇总指标（触达 / 有效 / 无效）正确');

// ── 7. 自然语言建 Loop + 打标签写回画像 + 新标签自动汇总成洞察 ──
$c3 = ulo_loop_create([
    'name'        => 'NL 潜客打标',
    'source'      => 'mcp',
    'audience'    => ['type' => 'nl', 'query' => '近7天活跃且未付费'],
    'action'      => ['type' => 'add_tag', 'tag' => '召回候选'],
    'goal_event'  => 'page_view',
    'window_days' => 7,
], 'mcp_agent');
ok(!empty($c3['ok']) && (int)($c3['audience_preview'] ?? 0) === 1, '自然语言人群建 Loop');
$run3 = ulo_loop_run_round((string)$c3['loop']['id'], ['now_ts' => $now + 4000, 'operator' => 'mcp_agent']);
ok(!empty($run3['ok']) && (int)($run3['round']['touched_count'] ?? 0) === 1, '打标签 Loop 跑一轮');
$profAfter = cdp_profile_get('v_active');
ok(is_array($profAfter) && isset($profAfter['tags']['召回候选']) && ($profAfter['tags']['召回候选']['type'] ?? '') === 'userloop', 'add_tag 写回 CDP 画像标签');
$insAfter = ulo_insights_all(true, true);
$newTagIns = array_values(array_filter($insAfter, static fn(array $i): bool => ($i['kind'] ?? '') === 'tag' && ($i['audience']['tag'] ?? '') === '召回候选'));
ok(count($newTagIns) === 1, '新标签特征自动汇总为新洞察');

// ── 8. 启停 / 归档 ──
ok(ulo_loop_set_status($loop2Id, 'paused') && (ulo_loop_get($loop2Id)['status'] ?? '') === 'paused', '暂停 Loop');
$rp = ulo_loop_run_round($loop2Id, ['now_ts' => $now + 5000]);
ok(empty($rp['ok']) && ($rp['error'] ?? '') === 'loop_not_active', '暂停中的 Loop 不能跑轮次');
ok(ulo_loop_set_status($loop2Id, 'archived') && !in_array($loop2Id, array_column(ulo_loop_list(null, 50), 'id'), true), '归档后从默认列表隐藏');

// ── 9. MCP 工具 / 心跳 / 导航 / 页面契约 ──
$tools = mcp_tools();
$toolNames = array_column($tools, 'name');
foreach (['userloop_insights', 'userloop_loops', 'userloop_create_loop', 'userloop_loop_action'] as $tn) {
    ok(in_array($tn, $toolNames, true), "MCP 工具已声明：{$tn}");
}
$meta = mcp_tool_meta();
ok(($meta['userloop_insights'][0] ?? '') === 'read' && ($meta['userloop_create_loop'][0] ?? '') === 'write', 'MCP 工具读写权限元数据齐全');
ok(mcp_tool_scope('userloop_loop_action') === 'write' && mcp_tool_perm('userloop_create_loop') === 'automation', 'MCP 工具作用域与权限映射正确');

$mcpSrc = (string)file_get_contents(SITE_ROOT . '/mcp-server.php');
ok(str_contains($mcpSrc, "case 'userloop_insights'") && str_contains($mcpSrc, "case 'userloop_loops'") && str_contains($mcpSrc, "case 'userloop_create_loop'") && str_contains($mcpSrc, "case 'userloop_loop_action'"), 'MCP server 已接线 4 个 UserLoop 工具');
ok(str_contains($mcpSrc, 'userloop_turn_loop'), 'MCP prompt 新增自转流程');

$cronSrc = (string)file_get_contents(SITE_ROOT . '/lib/FlowCron.php');
ok(str_contains($cronSrc, "'userloop_growth'") && str_contains($cronSrc, 'ulo_heartbeat($now, false)'), 'FlowCron 心跳接入 UserLoop 自转任务');

$navSrc = (string)file_get_contents(SITE_ROOT . '/includes/admin-nav.php');
ok(str_contains($navSrc, "'id' => 'automation-channels'") && str_contains($navSrc, "'href' => '/automation?tab=flows'") && str_contains($navSrc, "'href' => '/automation?tab=channels'"), '个性化导航收敛为 Loop 中心 / 自动化流程 / 触达渠道');
ok(!str_contains($navSrc, "'id' => 'automation-journey'") && !str_contains($navSrc, "'id' => 'automation-omnichannel'"), '旧的密集子入口已移除');

$autoSrc = (string)file_get_contents(SITE_ROOT . '/admin/automation.php');
foreach (['connection_action', 'update_lead:', 'step_params[]', 'render_intent_canvas_widget(', 'ulo_action', 'quick_loop', 'ai_draft', 'verify_round', 'scale_loop', 'userloop_insights', 'userloop_create_loop', '更多工具'] as $needle) {
    ok(str_contains($autoSrc, $needle), "automation.php 保留/包含：{$needle}");
}
ok(str_contains($autoSrc, "\$_GET['tab'] ?? 'loop'"), 'automation.php 默认标签为 Loop 中心');

// ── 10. 增量对照（holdout）：留出对照组，回验用「触达组 vs 对照组」判定 ──
foreach ([['v_h1', 'h1@example.test'], ['v_h2', 'h2@example.test'], ['v_h3', 'h3@example.test'], ['v_h4', 'h4@example.test']] as [$vid, $em]) {
    cdp_profile_put($vid, [
        'visitor_id' => $vid, 'member_id' => '',
        'first_seen' => $fmt(10), 'last_seen' => $fmt(1),
        'properties' => ['email' => $em, 'name' => $em],
        'tags'       => ['对照测试'],
        'summaries'  => ['purchase_count' => 0],
        'lifecycle'  => ['stage' => 'active'],
        'segment_memberships' => [],
    ]);
}
$cH = ulo_loop_create([
    'name'        => '增量对照 Loop',
    'source'      => 'manual',
    'audience'    => ['type' => 'tag', 'tag' => '对照测试'],
    'action'      => ['type' => 'add_tag', 'tag' => '对照已触达'],
    'goal_event'  => 'page_view',
    'window_days' => 7,
    'holdout_pct' => 50,
], 'tester');
ok(!empty($cH['ok']) && (int)($cH['loop']['holdout_pct'] ?? -1) === 50, '建 Loop 时记录 holdout_pct=50');

$runH = ulo_loop_run_round((string)$cH['loop']['id'], ['now_ts' => $now + 9000, 'operator' => 'tester']);
$rh = (array)($runH['round'] ?? []);
$touchedH = array_column((array)($rh['touched'] ?? []), 'key');
$holdoutH = array_column((array)($rh['holdout'] ?? []), 'key');
ok((int)($rh['holdout_count'] ?? -1) === count($holdoutH) && count($holdoutH) > 0, '轮次记录对照组名单与人数');
ok(count($touchedH) > 0 && count(array_intersect($touchedH, $holdoutH)) === 0, '对照组与触达组不重叠');
ok(count($touchedH) + count($holdoutH) === (int)($rh['audience_count'] ?? -1), '触达组 + 对照组 = 本轮人群');
ok((int)($rh['action_result']['holdout'] ?? -1) === count($holdoutH), '动作结果记录对照组人数');

$holdoutTagged = 0;
foreach ($holdoutH as $hk) {
    $p = cdp_profile_get((string)$hk);
    if (is_array($p) && isset($p['tags']['对照已触达'])) $holdoutTagged++;
}
ok($holdoutTagged === 0, '对照组没有被执行动作');

$verH = ulo_loop_verify((string)$rh['id'], $now + 9000 + 8 * 86400, true);
$vj = (array)($verH['round']['verify'] ?? []);
ok(($vj['compare_basis'] ?? '') === 'holdout', '回验按增量对照判定');
ok(array_key_exists('holdout_rate', $vj) && (int)($vj['holdout_count'] ?? -1) === count($holdoutH), '回验记录对照组人数与转化率');
ok(str_contains((string)($verH['note'] ?? ''), '对照组'), '结论文案说明对照组口径');

$cH2 = ulo_loop_create([
    'name' => '上限测试', 'source' => 'manual',
    'audience' => ['type' => 'tag', 'tag' => '对照测试'],
    'action' => ['type' => 'add_tag', 'tag' => 'x'],
    'goal_event' => 'page_view', 'window_days' => 7, 'holdout_pct' => 90,
], 'tester');
ok((int)($cH2['loop']['holdout_pct'] ?? -1) === 50, 'holdout_pct 上限收敛到 50');
$cH3 = ulo_loop_create([
    'name' => '下限测试', 'source' => 'manual',
    'audience' => ['type' => 'tag', 'tag' => '对照测试'],
    'action' => ['type' => 'add_tag', 'tag' => 'y'],
    'goal_event' => 'page_view', 'window_days' => 7, 'holdout_pct' => -5,
], 'tester');
ok((int)($cH3['loop']['holdout_pct'] ?? -1) === 0, '负值归 0（等于关闭对照）');

// ── 11. 内容变体（个性化内容真的不同）：按 (实验,人) 稳定分流 ──
ok(ulo_normalize_variants([['subject' => '只有一条']]) === [], '少于两条变体视为没做对照');
ok(count(ulo_normalize_variants([['id' => 'A', 'subject' => '甲'], ['id' => 'B', 'body' => '乙']])) === 2, '两条有效变体被保留');
ok(count(ulo_normalize_variants([['id' => 'A', 'subject' => '甲'], ['id' => 'A', 'subject' => '重复'], ['id' => 'B', 'body' => '乙']])) === 2, '重复 id 只留一条');
ok(count(ulo_normalize_variants([['subject' => ''], ['body' => ''], ['id' => 'C', 'subject' => '丙'], ['id' => 'D', 'body' => '丁']])) === 2, '空变体被跳过');

// 固定实验 id + 固定人群键：输入确定 → 结果确定，用来锁住「按权重分桶」本身
if (!function_exists('ab_assign_variant') && is_file(SITE_ROOT . '/lib/AbTestStats.php')) {
    require_once SITE_ROOT . '/lib/AbTestStats.php';
}
$fixedSplit = ['A' => 0, 'B' => 0];
$fixedWeighted = ['A' => 0, 'B' => 0];
for ($fi = 1; $fi <= 200; $fi++) {
    $fid = 'fixed_user_' . $fi;
    $p50 = (string)(ab_assign_variant('exp_fixed_split_check', $fid, [['id' => 'A', 'weight' => 50], ['id' => 'B', 'weight' => 50]])['id'] ?? '');
    if (isset($fixedSplit[$p50])) $fixedSplit[$p50]++;
    $p80 = (string)(ab_assign_variant('exp_fixed_split_check', $fid, [['id' => 'A', 'weight' => 80], ['id' => 'B', 'weight' => 20]])['id'] ?? '');
    if (isset($fixedWeighted[$p80])) $fixedWeighted[$p80]++;
}
ok($fixedSplit['A'] > 0 && $fixedSplit['B'] > 0, '固定实验分流覆盖两个变体（A ' . $fixedSplit['A'] . ' / B ' . $fixedSplit['B'] . '）');
ok($fixedSplit['A'] >= 70 && $fixedSplit['A'] <= 130, '50/50 权重下分流大致均衡（A ' . $fixedSplit['A'] . ' / B ' . $fixedSplit['B'] . '）');
ok($fixedWeighted['A'] >= 140 && $fixedWeighted['A'] <= 180, '80/20 权重被尊重（A ' . $fixedWeighted['A'] . ' / B ' . $fixedWeighted['B'] . '）');

// 人群放大到 40 人：哈希分桶下「两个变体都出现」在 4 人时仍有约 12.5% 概率全落同一变体，
// 会让阻断门禁偶发失败；40 人时该概率约 1.8e-12，等价于确定性。
$variantProfiles = [];
for ($vi = 1; $vi <= 40; $vi++) {
    $variantProfiles[] = ['v_v' . $vi, 'v' . $vi . '@example.test'];
}
foreach ($variantProfiles as [$vid, $em]) {
    cdp_profile_put($vid, [
        'visitor_id' => $vid, 'member_id' => '',
        'first_seen' => $fmt(10), 'last_seen' => $fmt(1),
        'properties' => ['email' => $em, 'name' => $em],
        'tags'       => ['变体测试'],
        'summaries'  => ['purchase_count' => 0],
        'lifecycle'  => ['stage' => 'active'],
        'segment_memberships' => [],
    ]);
}
$GLOBALS['OF_TEST_MAIL_SENT'] = [];
$cV = ulo_loop_create([
    'name'        => '内容变体 Loop',
    'source'      => 'manual',
    'audience'    => ['type' => 'tag', 'tag' => '变体测试'],
    'action'      => [
        'type'    => 'send_email',
        'subject' => '默认标题',
        'body'    => '默认正文',
        'variants' => [
            ['id' => 'A', 'weight' => 50, 'subject' => 'A 版标题', 'body' => 'A 版正文'],
            ['id' => 'B', 'weight' => 50, 'subject' => 'B 版标题', 'body' => 'B 版正文'],
        ],
    ],
    'goal_event'  => 'page_view',
    'window_days' => 7,
], 'tester');
ok(!empty($cV['ok']) && count((array)($cV['loop']['action']['variants'] ?? [])) === 2, '建 Loop 时保留两条内容变体');

$runV = ulo_loop_run_round((string)$cV['loop']['id'], ['now_ts' => $now + 12000, 'operator' => 'tester']);
$rv = (array)($runV['round'] ?? []);
$vCounts = (array)($rv['action_result']['variants'] ?? []);
ok(array_sum($vCounts) === (int)($rv['touched_count'] ?? -1) && count($vCounts) >= 1, '动作结果按变体统计触达人数');
$subjects = array_values(array_unique(array_map(static fn(array $m): string => (string)($m['subject'] ?? ''), $GLOBALS['OF_TEST_MAIL_SENT'])));
ok(count($subjects) >= 2 && in_array('A 版标题', $subjects, true) && in_array('B 版标题', $subjects, true), '不同人收到不同文案', json_encode($subjects));

$assignRows = Database::query("SELECT variant FROM ul_ab_assignments WHERE experiment_id = ?", ['loop_' . (string)$cV['loop']['id']]);
ok(count($assignRows) === (int)($rv['touched_count'] ?? -1), '分流结果落到 A/B 分配表');
$firstVariant = [];
foreach (Database::query("SELECT user_key, variant FROM ul_ab_assignments WHERE experiment_id = ?", ['loop_' . (string)$cV['loop']['id']]) as $ar) {
    $firstVariant[(string)$ar['user_key']] = (string)$ar['variant'];
}
$againAsg = ul_ab_record_assignment('loop_' . (string)$cV['loop']['id'], (string)array_key_first($firstVariant));
ok(($againAsg['variant'] ?? '') === (string)reset($firstVariant) && !empty($againAsg['reused']), '同一人再次分流保持同一变体（稳定）');

// ── 清理 ──
$rm = static function (string $d) use (&$rm): void {
    if (!is_dir($d)) return;
    foreach (scandir($d) ?: [] as $f) {
        if ($f === '.' || $f === '..') continue;
        $p = $d . '/' . $f;
        is_dir($p) ? $rm($p) : @unlink($p);
    }
    @rmdir($d);
};
$rm($tmpData);

echo "\n结果：{$pass} 通过，{$fail} 失败\n";
exit($fail > 0 ? 1 : 0);
