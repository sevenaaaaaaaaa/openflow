<?php
declare(strict_types=1);
/**
 * C10 契约：四轨道人工闸门批准后不再空转，真实创建对应渠道的分发动作并记录执行证据；驳回时不创建。
 */

require_once __DIR__ . '/../admin/config.php';
require_once __DIR__ . '/../lib/MFlowFactory.php';
require_once __DIR__ . '/../lib/MFlowMultiLang.php';

$pass = 0; $fail = 0;
function ok(bool $cond, string $label): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  [PASS] {$label}\n"; }
    else       { $fail++; echo "  [FAIL] {$label}\n"; }
}

echo "=== C10 四轨道闸门批准真实触发分发 ===\n";

$createdGateIds = [];
$createdTaskIds = [];
$createdDistIds = [];

try {
    // 1. 创建一个任务并提交四轨道闸门（social_cn + newsletter_community）
    $t = mflow_task_upsert([
        'title'    => 'C10 闸门测试任务',
        'stage'    => 'ready_to_publish',
        'category' => 'growth',
        'source'   => 'test',
    ]);
    $taskId = (string)($t['task']['id'] ?? '');
    if ($taskId !== '') $createdTaskIds[] = $taskId;
    ok($taskId !== '', '测试任务创建成功');

    $g1 = mflow_four_track_gate_submit($taskId, ['social_cn', 'newsletter_community'], [
        'title'            => 'C10 批准后真实分发',
        'audience_segment' => 'all',
    ]);
    $gid1 = (string)($g1['gate_id'] ?? '');
    if ($gid1 !== '') $createdGateIds[] = $gid1;
    ok(!empty($g1['ok']) && $g1['status'] === 'pending_human_gate', '提交闸门进入 pending_human_gate');

    // 批准前不应有分发记录
    $before = mflow_distribution_list(['task_id' => $taskId], 50);
    ok(count($before) === 0, '闸门未批准前不产生分发记录');

    // 2. 人工批准 → 真实创建 wechat / zhihu / xiaohongshu / newsletter 4 条分发记录
    $dec1 = mflow_four_track_gate_decide($gid1, 'approve', 'seveno', '确认发布');
    ok(!empty($dec1['ok']) && $dec1['status'] === 'approved_for_publish', '批准返回 approved_for_publish');
    ok((int)($dec1['distribution_count'] ?? 0) === 4, 'social_cn(3) + newsletter_community(1) 创建 4 条真实分发');

    $after = mflow_distribution_list(['task_id' => $taskId], 50);
    foreach ($after as $d) $createdDistIds[] = (string)$d['id'];
    $channels = array_column($after, 'channel');
    sort($channels);
    ok($channels === ['newsletter', 'wechat', 'xiaohongshu', 'zhihu'], '4 条分发覆盖全部目标渠道且已落库');
    ok(($after[0]['status'] ?? '') === 'ready', '批准生成的分发状态为 ready');

    // 检查闸门表 result_json 留痕
    $gateRows = Database::query("SELECT result_json FROM mf_distribution_gates WHERE id = ? LIMIT 1", [$gid1]);
    $resJson = json_decode((string)($gateRows[0]['result_json'] ?? '{}'), true);
    ok((int)($resJson['distribution_count'] ?? 0) === 4, '闸门表 result_json 持久化执行结果');

    // 3. 驳回闸门 → 绝不创建任何分发记录
    $t2 = mflow_task_upsert([
        'title'    => 'C10 驳回测试任务',
        'stage'    => 'ready_to_publish',
        'category' => 'growth',
        'source'   => 'test',
    ]);
    $taskId2 = (string)($t2['task']['id'] ?? '');
    if ($taskId2 !== '') $createdTaskIds[] = $taskId2;
    $g2 = mflow_four_track_gate_submit($taskId2, ['social_global'], ['title' => 'C10 应被驳回']);
    $gid2 = (string)($g2['gate_id'] ?? '');
    if ($gid2 !== '') $createdGateIds[] = $gid2;

    $dec2 = mflow_four_track_gate_decide($gid2, 'reject', 'seveno', '内容未达标');
    ok(!empty($dec2['ok']) && $dec2['status'] === 'rejected', '驳回返回 rejected');
    ok((int)($dec2['distribution_count'] ?? -1) === 0, '驳回时 distribution_count = 0');
    $afterRej = mflow_distribution_list(['task_id' => $taskId2], 50);
    ok(count($afterRej) === 0, '驳回后数据库中确实无分发记录');
} finally {
    foreach ($createdDistIds as $did) { try { Database::execute("DELETE FROM mf_distributions WHERE id = ?", [$did]); } catch (\Throwable $e) {} }
    foreach ($createdGateIds as $gid) { try { Database::execute("DELETE FROM mf_distribution_gates WHERE id = ?", [$gid]); } catch (\Throwable $e) {} }
    foreach ($createdTaskIds as $tid) { try { Database::execute("DELETE FROM mf_tasks WHERE id = ?", [$tid]); } catch (\Throwable $e) {} }
}

echo "\n结果：{$pass} 通过，{$fail} 失败\n";
exit($fail > 0 ? 1 : 0);
