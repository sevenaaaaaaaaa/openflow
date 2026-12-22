<?php
declare(strict_types=1);
/**
 * Flow 家族无人值守定时心跳（FlowCron + api/cron.php 接线）契约测试
 *   php tests/flow_cron_heartbeat_test.php
 */

$tmp = sys_get_temp_dir() . '/of-flow-cron-' . getmypid();
@mkdir($tmp . '/db', 0777, true);
@mkdir($tmp . '/courses', 0777, true);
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

require_once __DIR__ . '/../admin/config.php';
require_once __DIR__ . '/../lib/FlowCron.php';
require_once __DIR__ . '/../lib/PayFlowCommerce.php';
require_once __DIR__ . '/../lib/LearnFlowAcademy.php';
require_once __DIR__ . '/../lib/UserLoopNative.php';
require_once __DIR__ . '/../lib/EventStore.php';

echo "Flow 家族无人值守定时心跳契约测试\n";

$t0 = 1797100000;

// 1. 造一条到期订阅（验证 1/3/5 天重试）
pf_subscription_create(['id' => 'sub_cron_1', 'email' => 'cron.sub@example.com', 'product_slug' => 'pro', 'plan_days' => 30, 'amount' => 99.0], $t0 - 31 * 86400);

// 2. 造一条已到解冻期的冻结佣金
pf_commission_record('partner_cron', 'p@example.com', 'ORD-CRON-1', 'buyer@example.com', 500.0, 0.2, 14, $t0 - 15 * 86400);

// 3. 造一条 verifying 状态的 UserLoop + 对应 goal_event 入 EventStore
$lt = ul_loop_trigger('usr_cron_1', 'signup_no_activate', [], $t0 - 3600);
ul_loop_transition((string)$lt['loop_id'], 'running', ['now_ts' => $t0 - 3000]);
ul_loop_transition((string)$lt['loop_id'], 'verifying', ['now_ts' => $t0 - 2400]);
EventStore::record([
    'event'      => 'activation',
    'visitor_id' => 'usr_cron_1',
    'timestamp'  => date('Y-m-d H:i:s', $t0 - 600),
    'ts'         => ($t0 - 600) * 1000,
    'message_id' => 'cron_act_001',
]);

// 4. 造一条停滞 7 天的 LearnFlow 在读学员
lf_enrollment_upsert('stalled@example.com', 'rbe-camp', 'active', ['progress' => 20]);
Database::execute("UPDATE lf_enrollments SET updated_at = ? WHERE email = ?", [gmdate('Y-m-d\TH:i:s\Z', $t0 - 7 * 86400), 'stalled@example.com']);

// 首轮执行：4 项任务全部触发
$r1 = flow_cron_run(['now_ts' => $t0]);
check('未配置代扣时保留权益，不消耗重试次数',
    ($r1['payflow_subscriptions']['result']['details'][0]['action'] ?? '') === 'charge_unavailable'
    && Database::query('SELECT status FROM pf_subscriptions')[0]['status'] === 'active'
    && pf_entitlement_get('cron.sub@example.com')['active']);
check('PayFlow 到期佣金自动解冻（unfrozen=1）',
    ($r1['payflow_commissions']['status'] ?? '') === 'done' && ($r1['payflow_commissions']['unfrozen'] ?? 0) === 1);
check('UserLoop 验证态机自动命中 goal_event 结案（verified=1）',
    ($r1['userloop_loops']['status'] ?? '') === 'done' && ($r1['userloop_loops']['result']['verified'] ?? 0) === 1);
check('LearnFlow 每日体检检出风险学员并落 AI 决策提案（risk_count=1）',
    ($r1['learnflow_health']['status'] ?? '') === 'done'
    && ($r1['learnflow_health']['summary']['risk_count'] ?? 0) === 1
    && ($r1['learnflow_health']['summary']['decisions_saved'] ?? 0) === 1);

// 5 分钟后再次触发：全部应被周期节流跳过（防每分钟重复跑）
$r2 = flow_cron_run(['now_ts' => $t0 + 300]);
check('5 分钟内重复心跳全部按周期节流 skipped',
    ($r2['payflow_subscriptions']['status'] ?? '') === 'skipped'
    && ($r2['payflow_commissions']['status'] ?? '') === 'skipped'
    && ($r2['userloop_loops']['status'] ?? '') === 'skipped'
    && ($r2['learnflow_health']['status'] ?? '') === 'skipped');

// 20 分钟后再次触发：15 分钟档（订阅/Loop）再次运行，60 分钟档（佣金）与每日档（学院体检）保持 skipped
PluginSystem::add_filter('payflow_subscription_charger', static fn() => static fn(array $sub) => false);
$r3 = flow_cron_run(['now_ts' => $t0 + 1200]);
check('明确扣款失败才安排首次重试', ($r3['payflow_subscriptions']['result']['retried'] ?? 0) === 1);
// 同一笔代扣超时后再次核实，沿用渠道幂等键，不能当作第二次拒付。
$attemptKey = '';
$unknown = pf_subscription_process_due($t0 + 1200 + 86400, static function (array $sub) use (&$attemptKey) {
    $attemptKey = $sub['idempotency_key'];
    throw new RuntimeException('timeout');
});
check('扣款超时保留原重试计划', $unknown['details'][0]['action'] === 'charge_unknown' && $unknown['retried'] === 0);
PluginSystem::add_filter('payflow_subscription_charger', static fn() => static fn(array $sub) => $attemptKey !== '' && $sub['idempotency_key'] === $attemptKey);
$next = flow_cron_run(['now_ts' => $t0 + 1200 + 86400]);
check('次日代扣成功，重复心跳不重复出单', ($next['payflow_subscriptions']['result']['renewed'] ?? 0) === 1
    && flow_cron_run(['now_ts' => $t0 + 2400 + 86400])['payflow_subscriptions']['result']['renewed'] === 0
    && pf_revenue_summary()['gross_revenue'] === 99.0);
check('20 分钟后 15m 档运行，60m 档与每日档仍节流',
    ($r3['payflow_subscriptions']['status'] ?? '') === 'done'
    && ($r3['userloop_loops']['status'] ?? '') === 'done'
    && ($r3['payflow_commissions']['status'] ?? '') === 'skipped'
    && ($r3['learnflow_health']['status'] ?? '') === 'skipped');

// 校验 api/cron.php 已接线 flow_cron_run()
$cronSrc = (string)file_get_contents(__DIR__ . '/../api/cron.php');
check('api/cron.php 已引入 FlowCron.php 并输出 flow_cron 字段',
    str_contains($cronSrc, 'FlowCron.php') && str_contains($cronSrc, 'flow_cron_run()') && str_contains($cronSrc, "'flow_cron'"));

// 清理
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
