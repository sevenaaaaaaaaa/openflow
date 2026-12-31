<?php
declare(strict_types=1);
/**
 * 二期 6 & 8 契约：
 *   - 分发效果回流（metrics_json 写入方：站内 UTM 聚合 + 外部指标回传）
 *   - UserLoop 回验结果回写 inFlow（insights 表）
 *   - 洞察卡「建选题」「建触达」两按钮与真实落库
 *   - 14 天验证项到期自动结算（有正向证据判有效，到期无证据判无效）
 */

require_once __DIR__ . '/../admin/config.php';
require_once __DIR__ . '/../lib/MFlowFactory.php';
require_once __DIR__ . '/../lib/InFlowWorkspace.php';
require_once __DIR__ . '/../lib/UserLoopEngine.php';
require_once __DIR__ . '/../lib/InsightStore.php';
require_once __DIR__ . '/../lib/EventStore.php';

$pass = 0; $fail = 0;
function ok(bool $cond, string $label): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  [PASS] {$label}\n"; }
    else       { $fail++; echo "  [FAIL] {$label}\n"; }
}

echo "=== 二期 6 & 8：效果回流、洞察卡双按钮与验证项自动结算 ===\n";

$verifFile = inflow_verifications_path();
$verifBak = is_file($verifFile) ? file_get_contents($verifFile) : null;
$createdDistIds = [];
$createdTaskIds = [];
$createdLoopIds = [];
$createdInsightIds = [];
$tag = 'p268_' . substr(bin2hex(random_bytes(4)), 0, 6);

try {
    // ── 1. 分发效果回流（metrics_json 写入方） ──
    $utm = 'mf_test_' . $tag;
    $d = mflow_distribution_upsert([
        'channel'      => 'wechat',
        'headline'     => '二期6效果回流测试',
        'utm_campaign' => $utm,
    ], 'admin');
    $distId = (string)($d['distribution']['id'] ?? '');
    if ($distId !== '') $createdDistIds[] = $distId;
    ok($distId !== '', '创建带 UTM 的分发记录');

    // 写入站内真实事件（page_view + element_click + purchase）
    EventStore::ensureTable();
    EventStore::recordBatch([
        ['event' => 'page_view',     'visitor_id' => 'v_' . $tag, 'properties' => ['utm_campaign' => $utm], 'url' => '/', 'timestamp' => date('Y-m-d H:i:s'), 'ts' => time() * 1000],
        ['event' => 'element_click', 'visitor_id' => 'v_' . $tag, 'properties' => ['utm_campaign' => $utm], 'url' => '/', 'timestamp' => date('Y-m-d H:i:s'), 'ts' => time() * 1000],
        ['event' => 'purchase',      'visitor_id' => 'v_' . $tag, 'properties' => ['utm_campaign' => $utm], 'url' => '/', 'timestamp' => date('Y-m-d H:i:s'), 'ts' => time() * 1000],
    ]);

    $sync = mflow_distribution_sync_metrics($distId);
    ok(!empty($sync['ok']) && (int)$sync['updated'] >= 1, 'mflow_distribution_sync_metrics 执行成功');
    $listed = mflow_distribution_list(['project_id' => '*'], 200);
    $foundDist = null;
    foreach ($listed as $row) if (($row['id'] ?? '') === $distId) { $foundDist = $row; break; }
    ok((int)($foundDist['metrics']['visits'] ?? 0) >= 1, 'UTM 访问事件回流到 metrics.visits');
    ok((int)($foundDist['metrics']['clicks'] ?? 0) >= 1, 'UTM 点击事件回流到 metrics.clicks');
    ok((int)($foundDist['metrics']['conversions'] ?? 0) >= 1, 'UTM 转化事件回流到 metrics.conversions');

    // 外部平台指标回传
    $rec = mflow_distribution_record_metrics($distId, ['impressions' => 520, 'likes' => 38, 'revenue' => 199.5]);
    ok(!empty($rec['ok']) && (int)($rec['metrics']['impressions'] ?? 0) === 520 && (float)($rec['metrics']['revenue'] ?? 0) === 199.5, 'mflow_distribution_record_metrics 支持外部平台指标回写');

    // ── 2. UserLoop 回验结果回写 inFlow（insights 表） ──
    $fakeLoop = ['id' => 'lp_' . $tag, 'name' => '二期6回写测试Loop', 'audience' => ['type' => 'all'], 'action' => ['type' => 'send_email'], 'goal_event' => 'purchase', 'window_days' => 7];
    $fakeRound = ['id' => 'rd_' . $tag, 'round_no' => 1];
    ulo_write_feedback_insight($fakeLoop, $fakeRound, 'effective', 3, 10, 0.3, 0.1, 900.0, '有效', time());
    $insId = 'ulo_round_rd_' . $tag;
    $createdInsightIds[] = $insId;
    $storedIns = insight_store_get($insId);
    ok(is_array($storedIns) && ($storedIns['source'] ?? '') === 'userloop', 'UserLoop 回验结论已同步写入 inFlow insights 表');
    ok(($storedIns['status'] ?? '') === 'effective', '回写洞察保留真实回验状态 effective');

    // ── 3. 洞察卡「建选题」「建触达」两个按钮 + 真实落库 ──
    $tRes = inflow_create_topic_from_insight('ins_t_' . $tag, '洞察转选题测试', '写一篇深度拆解', 'high');
    ok(!empty($tRes['ok']) && !empty($tRes['task_id']), '洞察卡「建选题」真实落库 MFlow 任务');
    if (!empty($tRes['task_id'])) $createdTaskIds[] = (string)$tRes['task_id'];

    $rRes = inflow_create_reach_from_insight('ins_r_' . $tag, '洞察转触达测试', '发送定向召回邮件', 'high', 'tester');
    ok(!empty($rRes['ok']) && !empty($rRes['loop_id']), '洞察卡「建触达」真实落库 UserLoop Loop');
    if (!empty($rRes['loop_id'])) $createdLoopIds[] = (string)$rRes['loop_id'];

    $wsSrc = file_get_contents(__DIR__ . '/../lib/InFlowWorkspace.php');
    ok(strpos($wsSrc, 'value="create_topic"') !== false && strpos($wsSrc, '>建选题<') !== false, '洞察卡包含「建选题」按钮');
    ok(strpos($wsSrc, 'value="create_reach"') !== false && strpos($wsSrc, '>建触达<') !== false, '洞察卡包含「建触达」按钮');

    // ── 4. 二期 8：验证项到期自动结算 ──
    // 4a. 有正向证据（MFlow 任务已发布且分发回流有访问/转化）→ 自动结算为 effective
    $tTaskId = (string)($tRes['task_id'] ?? '');
    if ($tTaskId !== '') {
        mflow_task_move($tTaskId, ['stage' => 'published'], 'admin');
        $dPub = mflow_distribution_upsert(['task_id' => $tTaskId, 'channel' => 'wechat', 'headline' => '已发布效果'], 'admin');
        $dPubId = (string)($dPub['distribution']['id'] ?? '');
        if ($dPubId !== '') {
            $createdDistIds[] = $dPubId;
            mflow_distribution_record_metrics($dPubId, ['visits' => 42, 'conversions' => 2]);
        }
    }

    // 4b. 一条已到期且无任何正向证据的验证项 → 自动结算为 ineffective
    $expiredAid = 'act_exp_' . $tag;
    json_update($verifFile, static function (array $list) use ($expiredAid, $tag): array {
        $list[] = [
            'action_id'          => $expiredAid,
            'insight_id'         => 'ins_exp_' . $tag,
            'title'              => '到期无结果验证项',
            'recommended_action' => '测试自动结算',
            'severity'           => 'medium',
            'status'             => 'pending_verify',
            'created_at'         => date('c', time() - 20 * 86400),
            'verify_due_at'      => date('c', time() - 2 * 86400),
            'verified_at'        => '',
        ];
        return $list;
    });

    $settle = inflow_settle_due_verifications(time(), false);
    ok(!empty($settle['ok']) && (int)$settle['settled'] >= 2, 'inflow_settle_due_verifications 自动结算到期及已有证据的验证项');

    $verifsNow = json_read($verifFile);
    $topicVerif = null;
    $expVerif = null;
    foreach ($verifsNow as $v) {
        if (($v['action_id'] ?? '') === (string)($tRes['action_id'] ?? '')) $topicVerif = $v;
        if (($v['action_id'] ?? '') === $expiredAid) $expVerif = $v;
    }
    ok(($topicVerif['status'] ?? '') === 'effective' && !empty($topicVerif['auto_settled']), '有 MFlow 发布+分发效果证据的验证项自动结算为 effective');
    ok(($expVerif['status'] ?? '') === 'ineffective' && !empty($expVerif['auto_settled']), '到期无正向证据的验证项自动结算为 ineffective');

    // 5. FlowCron 已接入自动结算与分发效果回流
    $cronSrc = file_get_contents(__DIR__ . '/../lib/FlowCron.php');
    ok(strpos($cronSrc, 'inflow_settle_due_verifications') !== false, 'FlowCron 已接入验证项到期自动结算');
    ok(strpos($cronSrc, 'mflow_distribution_sync_metrics') !== false, 'FlowCron 已接入分发效果定期回流');
} finally {
    foreach ($createdDistIds as $did) { try { Database::execute("DELETE FROM mf_distributions WHERE id = ?", [$did]); } catch (\Throwable $e) {} }
    foreach ($createdTaskIds as $tid) { try { Database::execute("DELETE FROM mf_tasks WHERE id = ?", [$tid]); } catch (\Throwable $e) {} }
    foreach ($createdLoopIds as $lid) { try { Database::execute("DELETE FROM ul_growth_loops WHERE id = ?", [$lid]); } catch (\Throwable $e) {} }
    foreach ($createdInsightIds as $iid) { try { Database::execute("DELETE FROM insights WHERE insight_id = ?", [$iid]); } catch (\Throwable $e) {} }
    try { Database::execute("DELETE FROM events WHERE uid = ?", ['v_' . $tag]); } catch (\Throwable $e) {}
    if ($verifBak !== null) file_put_contents($verifFile, $verifBak); elseif (is_file($verifFile)) @unlink($verifFile);
}

echo "\n结果：{$pass} 通过，{$fail} 失败\n";
exit($fail > 0 ? 1 : 0);
