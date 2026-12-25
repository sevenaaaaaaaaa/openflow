<?php
declare(strict_types=1);
/**
 * Innovation Wave 1 端到端契约测试：增长指挥舱 (/command) + 老板统一拍板台 (DecisionDesk) + 专注视图 + MFlow UI
 *   php tests/command_center_decision_desk_test.php
 */

$tmp = sys_get_temp_dir() . '/of-cmd-dd-' . getmypid();
@mkdir($tmp . '/articles', 0777, true);
@mkdir($tmp . '/plugins/insight-flow', 0777, true);
@mkdir($tmp . '/db', 0777, true);

putenv('OF_DATA_DIR=' . $tmp);
putenv('OF_UPLOAD_DIR=' . $tmp . '/uploads');
$_SERVER['HTTP_HOST'] = 'localhost';
$_SERVER['REQUEST_URI'] = '/command';
$_SESSION['admin_login'] = true;
$_SESSION['admin_user'] = 'boss';
$_SESSION['admin_role'] = 'admin';

require_once __DIR__ . '/../admin/config.php';
require_once __DIR__ . '/../lib/AuditLog.php';
require_once __DIR__ . '/../lib/DecisionDesk.php';
require_once __DIR__ . '/../lib/UserLoopNative.php';
require_once __DIR__ . '/../lib/MFlowMultiLang.php';
require_once __DIR__ . '/../lib/PayFlowCommerce.php';
require_once __DIR__ . '/../lib/PayFlowExceptions.php';

$pass = 0; $fail = 0;
function d_check(string $name, bool $ok, string $detail = ''): void {
    global $pass, $fail;
    if ($ok) { $pass++; echo "  ✓ {$name}\n"; }
    else { $fail++; echo "  ✗ {$name}" . ($detail !== '' ? " — {$detail}" : '') . "\n"; }
}

echo "Innovation Wave 1：增长指挥舱与统一拍板台测试\n";

// ── 1. 构造全部 5 类待拍板事项 ──
$dec = ul_decision_submit(['canonical_id' => 'vip@a.com', 'stage' => 'engaged', 'action_type' => 'discount_coupon', 'channel' => 'email', 'risk' => 'medium', 'subject' => '训练营早鸟立减 200'], ['ignore_quiet_hours' => true, 'skip_frequency_cap' => true]);
$gate = mflow_four_track_gate_submit('task_1', ['owned_site', 'social_cn'], ['title' => 'AI 出海深度指南']);
json_write($tmp . '/articles/index.json', [
    ['id' => 'art_cf_1', 'title' => 'ConFlow 拆解长文', 'status' => 'draft', 'source' => 'conflow', 'content' => '<p>草稿正文</p>', 'created_at' => date('Y-m-d H:i:s')],
]);
$ord = pf_order_create(['email' => 'buyer@a.com', 'product_slug' => 'camp', 'amount' => 199]);
$ordNo = (string)($ord['order']['order_no'] ?? ($ord['order_no'] ?? ''));
$exc = pf_exception_open($ordNo, 'manual_flagged', '待人工核账', 'high', 'boss');
json_write($tmp . '/plugins/insight-flow/verifications.json', [
    ['action_id' => 'act_v1', 'insight_id' => 'ins_1', 'title' => '高优竞品情报验证', 'recommended_action' => '发对比专题', 'severity' => 'high', 'status' => 'pending_verify', 'created_at' => date('c')],
]);

$inbox = dd_inbox();
d_check('统一拍板台一次汇聚全部 5 类待决策事项（共 5 条）',
    $inbox['total'] === 5
    && $inbox['counts']['ai_decision'] === 1
    && $inbox['counts']['mflow_gate'] === 1
    && $inbox['counts']['draft_article'] === 1
    && $inbox['counts']['payflow_exception'] === 1
    && $inbox['counts']['inflow_verify'] === 1,
    json_encode($inbox['counts'])
);

// ── 2. 在统一拍板台逐一拍板并验证底层权威表真实落盘 ──
$r1 = dd_decide('ai_decision', (string)$dec['decision_id'], 'approve', 'boss');
$r2 = dd_decide('mflow_gate', (string)$gate['gate_id'], 'approve', 'boss');
$r3 = dd_decide('draft_article', 'art_cf_1', 'approve', 'boss');
$r4 = dd_decide('payflow_exception', (string)$exc['case']['id'], 'approve', 'boss');
$r5 = dd_decide('inflow_verify', 'act_v1', 'approve', 'boss');

d_check('5 类拍板动作全部执行成功', !empty($r1['ok']) && !empty($r2['ok']) && !empty($r3['ok']) && !empty($r4['ok']) && !empty($r5['ok']));
d_check('拍板完成后统一收件箱自动清零（total=0）', dd_inbox()['total'] === 0);
d_check('草稿拍板批准后真实切为 published', (json_read($tmp . '/articles/index.json')[0]['status'] ?? '') === 'published');
d_check('5 次拍板全部记录进 AuditLog', count(array_filter(AuditLog::all(), fn($l) => str_starts_with((string)($l['action'] ?? ''), 'decision_desk_'))) >= 5);

// ── 3. UI 暴露守卫：原先为 0 的核心能力全部已挂载进后台页面 ──
$cmdSrc = (string)file_get_contents(__DIR__ . '/../admin/command.php');
$navSrc = (string)file_get_contents(__DIR__ . '/../includes/admin-nav.php');
$mfSrc  = (string)file_get_contents(__DIR__ . '/../lib/MFlowWorkspace.php');
d_check('/command 页面暴露目标编排、统一拍板台、NL 圈人与九类对象浏览器',
    str_contains($cmdSrc, 'uo_orchestrate_goal(')
    && str_contains($cmdSrc, 'dd_inbox(')
    && str_contains($cmdSrc, 'ul_nl_parse_segment(')
    && str_contains($cmdSrc, 'uo_query(')
);
d_check('侧栏置顶 /command 并提供老板 5 入口专注视图切换器', str_contains($navSrc, "'/command'") && str_contains($navSrc, 'sbFocusToggle'));
d_check('MFlow 工作台暴露 10 语言重写、AI 引用探测与四轨道人工闸门 UI',
    str_contains($mfSrc, 'mflow_multilang_plan(')
    && str_contains($mfSrc, 'mflow_citation_record(')
    && str_contains($mfSrc, 'mflow_four_track_gate_submit(')
);

$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmp, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
foreach ($it as $f) { $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname()); }
@rmdir($tmp);

echo "\n结果：{$pass} 通过，{$fail} 失败\n";
exit($fail > 0 ? 1 : 0);
