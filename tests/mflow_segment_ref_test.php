<?php
declare(strict_types=1);
/**
 * C14 契约：MFlow 分发受众分群从自由文本改为 CDP 分群引用（真源），同时兼容历史文本。
 */

require_once __DIR__ . '/../admin/config.php';
require_once __DIR__ . '/../lib/CdpSystem.php';
require_once __DIR__ . '/../lib/MFlowFactory.php';

$pass = 0; $fail = 0;
function ok(bool $cond, string $label): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  [PASS] {$label}\n"; }
    else       { $fail++; echo "  [FAIL] {$label}\n"; }
}

echo "=== C14 MFlow 分发受众分群引用 ===\n";

$segFile = DATA_DIR . '/cdp/segments.json';
$segBackup = is_file($segFile) ? file_get_contents($segFile) : null;
$createdDistIds = [];

try {
    // 准备一条测试 CDP 分群
    $segs = json_read($segFile);
    if (!is_array($segs)) $segs = [];
    $testSegId = 'seg_c14_test_' . substr(bin2hex(random_bytes(4)), 0, 6);
    $testSegName = 'C14 高价值付费用户';
    $segs[] = [
        'id'    => $testSegId,
        'name'  => $testSegName,
        'desc'  => 'C14 test segment',
        'rules' => [['field' => 'purchase_count', 'op' => 'gte', 'value' => 1]],
    ];
    json_write($segFile, $segs);

    // 1. mflow_segment_options 读取 CDP 真源
    $opts = mflow_segment_options();
    $found = false;
    foreach ($opts as $o) {
        if ($o['id'] === $testSegId && $o['name'] === $testSegName) $found = true;
    }
    ok($found, 'mflow_segment_options 包含 CDP 真源分群');

    // 2. 按 ID 引用分群 → audience_segment_id 正确解析
    $r1 = mflow_distribution_upsert([
        'channel'          => 'wechat',
        'audience_segment' => $testSegId,
        'headline'         => 'C14 按ID引用',
    ], 'admin');
    ok(!empty($r1['ok']), '按 CDP 分群 ID 创建分发成功');
    $d1 = $r1['distribution'] ?? [];
    if (!empty($d1['id'])) $createdDistIds[] = $d1['id'];
    ok(($d1['audience_segment_id'] ?? '') === $testSegId, '按 ID 引用回填 audience_segment_id');
    ok(!empty($d1['audience_resolved']), '按 ID 引用标记 audience_resolved=true');
    ok(($d1['audience_segment_name'] ?? '') === $testSegName, '按 ID 引用带出分群名称');

    // 3. 按分群名称引用 → 兼容解析到真实 ID
    $r2 = mflow_distribution_upsert([
        'channel'          => 'newsletter',
        'audience_segment' => $testSegName,
        'headline'         => 'C14 按名称引用',
    ], 'admin');
    $d2 = $r2['distribution'] ?? [];
    if (!empty($d2['id'])) $createdDistIds[] = $d2['id'];
    ok(($d2['audience_segment_id'] ?? '') === $testSegId, '按分群名称同样解析到 CDP 分群 ID');
    ok(!empty($d2['audience_resolved']), '按名称引用标记 audience_resolved=true');

    // 4. 传 audience_segment_id 且未传 audience_segment → 自动回填
    $r3 = mflow_distribution_upsert([
        'channel'             => 'zhihu',
        'audience_segment_id' => $testSegId,
        'headline'            => 'C14 显式ID',
    ], 'admin');
    $d3 = $r3['distribution'] ?? [];
    if (!empty($d3['id'])) $createdDistIds[] = $d3['id'];
    ok(($d3['audience_segment_id'] ?? '') === $testSegId, '显式传 audience_segment_id 正确落库');
    ok(($d3['audience_segment'] ?? '') === $testSegId, '省略 audience_segment 时用分群 ID 回填');

    // 5. all（全部用户）→ 无需 segment_id，audience_resolved=true
    $r4 = mflow_distribution_upsert([
        'channel'          => 'x',
        'audience_segment' => 'all',
        'headline'         => 'C14 全部用户',
    ], 'admin');
    $d4 = $r4['distribution'] ?? [];
    if (!empty($d4['id'])) $createdDistIds[] = $d4['id'];
    ok(($d4['audience_segment_id'] ?? '') === '', 'all 不绑具体分群 ID');
    ok(!empty($d4['audience_resolved']), 'all 视为已解析');

    // 6. 历史未匹配自由文本 → 保留兼容，但明确标注 audience_resolved=false
    $r5 = mflow_distribution_upsert([
        'channel'          => 'linkedin',
        'audience_segment' => 'legacy_free_text_xyz',
        'headline'         => 'C14 历史自由文本',
    ], 'admin');
    $d5 = $r5['distribution'] ?? [];
    if (!empty($d5['id'])) $createdDistIds[] = $d5['id'];
    ok(($d5['audience_segment_id'] ?? '') === '', '未知自由文本不编造分群 ID');
    ok(($d5['audience_resolved'] ?? true) === false, '未知自由文本明确标记 audience_resolved=false');

    // 7. mflow_distribution_list 支持按 audience_segment_id 筛选
    $listed = mflow_distribution_list(['audience_segment_id' => $testSegId], 50);
    ok(count($listed) >= 3, 'mflow_distribution_list 支持按 audience_segment_id 筛选');

    // 8. UI 表单使用下拉框而非自由文本框
    $wsSrc = file_get_contents(__DIR__ . '/../lib/MFlowWorkspace.php');
    ok(strpos($wsSrc, '<select name="audience_segment">') !== false, 'MFlow 分发矩阵表单改用 CDP 分群下拉框');
    ok(strpos($wsSrc, '<input name="audience_segment"') === false, 'MFlow 分发矩阵表单不再使用自由文本 input');
} finally {
    foreach ($createdDistIds as $did) {
        try { Database::execute("DELETE FROM mf_distributions WHERE id = ?", [$did]); } catch (\Throwable $e) {}
    }
    if ($segBackup !== null) file_put_contents($segFile, $segBackup);
    elseif (is_file($segFile)) @unlink($segFile);
}

echo "\n结果：{$pass} 通过，{$fail} 失败\n";
exit($fail > 0 ? 1 : 0);
