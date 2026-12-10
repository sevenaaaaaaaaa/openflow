<?php
declare(strict_types=1);
/**
 * Batch 1 · 线 A 第二批契约测试：UserLoop 原生体验补齐
 *   php tests/userloop_native_experience_test.php
 *
 * 覆盖：
 *   1. A/B 双比例 z 检验 + 最小样本量门禁 + 确定性分流 + SQLite 实验闭环
 *   2. 8 阶段旅程分类 + 跃迁落库 + 三类断点检测（inactivity / funnel_drop / silence_decay）
 *   3. Loop 验证态机（pending → running → verifying → verified / failed）+ 5 模板 + 冷却期 + 非法状态拦截
 *   4. 可解释 Churn / LTV / Propensity 评分 + STO 最佳触达小时（避开静默期）
 *   5. AI 风险分级护栏（low 自动 / medium 人工审批 / high 阻断不可批准 + 静默期 + 频控）
 *   6. MCP 工具与 ma_cdp 能力槽集成
 */

$tmp = sys_get_temp_dir() . '/of-ul-native-' . getmypid();
@mkdir($tmp . '/db', 0777, true);
@mkdir($tmp . '/cdp', 0777, true);
file_put_contents($tmp . '/plugins.json', json_encode([
    'enabled' => ['userloop-engine' => true],
], JSON_UNESCAPED_UNICODE));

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
require_once __DIR__ . '/../lib/AbTestStats.php';
require_once __DIR__ . '/../lib/UserLoopNative.php';
require_once __DIR__ . '/../lib/PluginSystem.php';

echo "Batch 1 · UserLoop 原生体验补齐契约测试\n";

// ── 1. A/B 双比例 z 检验 ──
echo "\n── 1. A/B 双比例 z 检验与实验闭环 ──\n";
$sigB = ab_two_proportion_z_test(200, 20, 200, 48, 0.95, 20);
check('显著胜出 B：significant=true, winner=B, p<0.05, z>0',
    $sigB['significant'] === true && $sigB['winner'] === 'B' && $sigB['p_value'] < 0.05 && $sigB['z_score'] > 3.0,
    json_encode($sigB));
check('显著胜出 B 计算 95% 置信区间与建议样本量',
    is_array($sigB['ci']) && $sigB['ci'][0] > 0 && is_int($sigB['required_sample_per_arm']) && $sigB['required_sample_per_arm'] > 0);

$insuff = ab_two_proportion_z_test(10, 1, 10, 8, 0.95, 20);
check('低于最小样本量门禁强制 winner=insufficient_data 且不判显著',
    $insuff['winner'] === 'insufficient_data' && $insuff['significant'] === false && $insuff['samples_ready'] === false);

$tie = ab_two_proportion_z_test(200, 20, 200, 22, 0.95, 20);
check('微小差异未达显著性：winner=tie, significant=false',
    $tie['winner'] === 'tie' && $tie['significant'] === false && $tie['p_value'] > 0.05);

$v1 = ab_assign_variant('exp_det', 'user_42', [['id' => 'A', 'weight' => 50], ['id' => 'B', 'weight' => 50]]);
$v2 = ab_assign_variant('exp_det', 'user_42', [['id' => 'A', 'weight' => 50], ['id' => 'B', 'weight' => 50]]);
check('确定性分流对同一 (experiment, user) 始终返回同一变体', ($v1['id'] ?? '') === ($v2['id'] ?? ''));

$exp = ul_ab_save_experiment(['id' => 'cta_test', 'name' => 'CTA 紧迫感', 'min_samples' => 25, 'confidence' => 0.95, 'enabled' => true]);
for ($i = 0; $i < 30; $i++) {
    ul_ab_record_assignment('cta_test', 'a_' . $i, 'A');
    if ($i < 3) ul_ab_record_conversion('cta_test', 'a_' . $i);
    ul_ab_record_assignment('cta_test', 'b_' . $i, 'B');
    if ($i < 15) ul_ab_record_conversion('cta_test', 'b_' . $i);
}
$ev = ul_ab_evaluate('cta_test');
check('SQLite 实验持久化与 z 检验评估正确判定 B 胜出',
    !empty($ev['ok']) && ($ev['stats']['winner'] ?? '') === 'B' && ($ev['stats']['significant'] ?? false) === true);

// ── 2. 8 阶段旅程与三类断点 ──
echo "\n── 2. 8 阶段旅程与三类断点检测 ──\n";
$now = 1796900000;
check('8 阶段标准序列完整（8 个阶段）', count(UL_JOURNEY_STAGES) === 8);
check('阶段 1：visitor', ul_journey_classify_stage([], $now)['stage'] === 'visitor');
check('阶段 2：signup', ul_journey_classify_stage(['email' => 's@e.com'], $now)['stage'] === 'signup');
check('阶段 3：activated', ul_journey_classify_stage(['email' => 'a@e.com', 'activated' => true, 'days_since_last_event' => 1], $now)['stage'] === 'activated');
check('阶段 4：paying', ul_journey_classify_stage(['purchases' => 1, 'days_since_last_event' => 2], $now)['stage'] === 'paying');
check('阶段 5：retained', ul_journey_classify_stage(['purchases' => 2, 'active_days_30d' => 5, 'days_since_last_event' => 2], $now)['stage'] === 'retained');
check('阶段 6：advocate', ul_journey_classify_stage(['purchases' => 1, 'referrals' => 2, 'days_since_last_event' => 3], $now)['stage'] === 'advocate');
check('阶段 7：churn_risk', ul_journey_classify_stage(['purchases' => 1, 'days_since_last_event' => 20], $now)['stage'] === 'churn_risk');
check('阶段 8：churned', ul_journey_classify_stage(['purchases' => 1, 'days_since_last_event' => 60], $now)['stage'] === 'churned');

$mRow = cid_identity_merge_row(['email' => 'journey@example.com', 'stage' => 'visitor'], 'test');
$jCid = (string)$mRow['canonical_id'];
$tr1 = ul_journey_record_transition($jCid, 'signup', 'event:signup');
$tr2 = ul_journey_record_transition($jCid, 'signup', 'duplicate');
check('旅程跃迁落库并同步更新 cdp_canonical.stage（同阶段幂等不重记）',
    $tr1['ok'] && $tr1['changed'] === true && $tr2['changed'] === false && (cid_canonical_get($jCid)['stage'] ?? '') === 'signup');

$bpRes = ul_journey_detect_breakpoints([
    ['canonical_id' => 'u_bp_1', 'stage' => 'signup', 'days_since_last_event' => 2.5],
    ['canonical_id' => 'u_bp_2', 'stage' => 'activated', 'purchases' => 0, 'recent_events' => ['checkout_started'], 'days_since_last_event' => 0.5],
    ['canonical_id' => 'u_bp_3', 'stage' => 'paying', 'purchases' => 1, 'days_since_last_event' => 18.0, 'avg_interval_days' => 3.0],
], ['now_ts' => $now]);
check('三类断点全部准确检出（inactivity=1, funnel_drop=1, silence_decay=1）',
    $bpRes['by_type']['inactivity'] === 1 && $bpRes['by_type']['funnel_drop'] === 1 && $bpRes['by_type']['silence_decay'] === 1);

// ── 3. Loop 验证态机 + 5 套内置模板 ──
echo "\n── 3. Loop 验证态机与 5 套内置模板 ──\n";
$tpls = ul_loop_builtin_templates();
check('内置 5 套完整 Loop 模板',
    count($tpls) === 5
    && isset($tpls['signup_no_activate'], $tpls['cart_abandon_rescue'], $tpls['first_purchase_celebrate'], $tpls['churn_risk_rescue'], $tpls['advocate_prompt']));

$lt1 = ul_loop_trigger($jCid, 'signup_no_activate', ['source' => 'breakpoint'], $now);
check('触发 Loop 初始状态为 pending', !empty($lt1['ok']) && $lt1['status'] === 'pending');

$ltDup = ul_loop_trigger($jCid, 'signup_no_activate', [], $now + 3600);
check('冷却期（cooldown_hours）内重复触发同一模板被拦截', empty($ltDup['ok']) && !empty($ltDup['cooldown']));

$badJump = ul_loop_transition($lt1['loop_id'], 'verified');
check('非法状态跃迁 pending→verified 被 fail-closed 拒绝', empty($badJump['ok']) && str_starts_with((string)$badJump['error'], 'illegal_transition'));

$tRun = ul_loop_transition($lt1['loop_id'], 'running', ['now_ts' => $now + 60]);
$tVer = ul_loop_transition($lt1['loop_id'], 'verifying', ['now_ts' => $now + 120]);
$vOk = ul_loop_verify($lt1['loop_id'], [
    ['event' => 'activation', 'created_at' => gmdate('Y-m-d\TH:i:s\Z', $now + 3600)],
], $now + 7200);
check('验证态机完整闭环 pending→running→verifying→verified（命中 goal_event）',
    $tRun['ok'] && $tVer['ok'] && $vOk['ok'] && $vOk['status'] === 'verified' && $vOk['verdict'] === 'effective');

$lt2 = ul_loop_trigger($jCid, 'cart_abandon_rescue', [], $now);
ul_loop_transition($lt2['loop_id'], 'running', ['now_ts' => $now + 60]);
ul_loop_transition($lt2['loop_id'], 'verifying', ['now_ts' => $now + 120]);
$vExp = ul_loop_verify($lt2['loop_id'], [], $now + 60 * 3600); // 48h 窗口已过期
check('验证窗口超时未命中目标事件自动转 failed（verdict=ineffective）',
    $vExp['ok'] && $vExp['status'] === 'failed' && $vExp['verdict'] === 'ineffective');

// ── 4. 可解释 Churn / LTV / Propensity + STO ──
echo "\n── 4. 可解释 Churn / LTV / Propensity 与 STO ──\n";
$silentPaying = ul_score_user([
    'stage'                 => 'paying',
    'purchases'             => 2,
    'total_amount'          => 1999.0,
    'tenure_days'           => 90,
    'days_since_last_event' => 45.0,
    'avg_interval_days'     => 5.0,
    'events_7d'             => 0,
    // 5 条历史活跃时间：3 条在 UTC 06:00 (= 北京 14:00)，2 条在静默期 UTC 16:00 (= 北京 00:00)
    'event_timestamps'      => [
        '2026-10-01T06:10:00Z', '2026-10-05T06:30:00Z', '2026-10-10T06:45:00Z',
        '2026-10-12T16:10:00Z', '2026-10-15T16:20:00Z',
    ],
    'tz_offset_hours'       => 8,
], $now);
check('高流失沉默付费用户：churn ≥ 0.8 且含多条可解释理由',
    $silentPaying['churn'] >= 0.8 && count($silentPaying['reasons']['churn']) >= 3);
check('高价值老客：ltv ≥ 0.6 且 tier=high',
    $silentPaying['ltv'] >= 0.6 && $silentPaying['tier'] === 'high');
check('STO 避开静默期准确推算本地最佳时段 best_hour=14',
    $silentPaying['best_hour'] === 14);

$hotProspect = ul_score_user([
    'stage'              => 'activated',
    'pricing_views_7d'   => 2,
    'checkout_starts_7d' => 1,
    'events_7d'          => 6,
], $now);
check('高意向潜客：propensity ≥ 0.7 且含意向依据',
    $hotProspect['propensity'] >= 0.7 && count($hotProspect['reasons']['propensity']) >= 2);

ul_score_save($jCid, $silentPaying);
$scoreRows = ul_score_list(10);
check('用户评分持久化到 ul_user_scores 并可按风险倒序读取',
    count($scoreRows) >= 1 && ($scoreRows[0]['canonical_id'] ?? '') === $jCid && (int)$scoreRows[0]['best_hour'] === 14);

// ── 5. AI 风险分级护栏 ──
echo "\n── 5. AI 风险分级护栏（low / medium / high + 静默期 + 频控）──\n";
$dayPolicy = ['local_hour' => 14, 'skip_frequency_cap' => true];
$dLow = ul_decision_submit(['canonical_id' => $jCid, 'action_type' => 'welcome_email', 'channel' => 'email', 'audience_size' => 1], $dayPolicy);
check('low 风险白天自动放行（auto_approved, can_execute=true）',
    $dLow['risk'] === 'low' && $dLow['decision'] === 'auto_approved' && $dLow['can_execute'] === true);

$dMed = ul_decision_submit(['canonical_id' => $jCid, 'action_type' => 'discount_coupon', 'channel' => 'email', 'subject' => '专属 8 折优惠券'], $dayPolicy);
check('medium 风险进入人工审批队列（pending_approval, requires_approval=true）',
    $dMed['risk'] === 'medium' && $dMed['decision'] === 'pending_approval' && $dMed['requires_approval'] === true && $dMed['can_execute'] === false);
$appOk = ul_decision_approve($dMed['decision_id'], 'seveno', '核对折扣合理');
check('管理员可批准中风险待批提案', !empty($appOk['ok']) && $appOk['status'] === 'approved');

$dHigh = ul_decision_submit(['canonical_id' => $jCid, 'action_type' => 'email', 'audience_size' => 500, 'subject' => '全员群发'], $dayPolicy);
check('high 风险（超批量上限）自动阻断（blocked）',
    $dHigh['risk'] === 'high' && $dHigh['decision'] === 'blocked' && $dHigh['can_execute'] === false);
$tryApproveHigh = ul_decision_approve($dHigh['decision_id'], 'seveno');
check('高风险阻断提案严禁被人工批准绕过', empty($tryApproveHigh['ok']) && ($tryApproveHigh['error'] ?? '') === 'high_risk_cannot_be_approved');

$dQuiet = ul_risk_classify(['action_type' => 'welcome_email', 'channel' => 'email'], ['local_hour' => 23, 'skip_frequency_cap' => true]);
check('命中静默期（23:00）自动 deferred 不执行', $dQuiet['decision'] === 'deferred' && $dQuiet['can_execute'] === false);

$dFreq = ul_risk_classify(['canonical_id' => $jCid, 'action_type' => 'welcome_email', 'channel' => 'email'], ['local_hour' => 14, 'frequency_used_today' => 2, 'frequency_daily_limit' => 2]);
check('命中频控上限自动 blocked_by_frequency', $dFreq['decision'] === 'blocked_by_frequency' && $dFreq['can_execute'] === false);

// ── 6. MCP 工具集成 ──
echo "\n── 6. MCP 工具注册与可调用性 ──\n";
$tools = PluginSystem::mcp_tools();
foreach (['userloop_ab_ztest', 'userloop_score_user', 'userloop_loop_status', 'userloop_risk_evaluate'] as $tn) {
    check("MCP Hub 已注册 {$tn}", isset($tools[$tn]['cb']));
}
$mcpZ = ($tools['userloop_ab_ztest']['cb'])(['n_a' => 200, 'c_a' => 20, 'n_b' => 200, 'c_b' => 48]);
check('MCP userloop_ab_ztest 返回显著胜出 B', ($mcpZ['winner'] ?? '') === 'B' && !empty($mcpZ['significant']));
$mcpLoop = ($tools['userloop_loop_status']['cb'])([]);
check('MCP userloop_loop_status 返回 5 模板与实时运行统计', count((array)($mcpLoop['templates'] ?? [])) === 5 && ($mcpLoop['stats']['total'] ?? 0) >= 2);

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
