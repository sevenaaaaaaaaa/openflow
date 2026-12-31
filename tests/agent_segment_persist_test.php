<?php
declare(strict_types=1);
/**
 * 二期 7 · Agent 定制分群落库契约测试（数据真源 = CDP 分群）
 *
 *   php tests/agent_segment_persist_test.php
 *
 * 验：可无损表达的条件落成 CDP 规则并可复用（幂等）；无法无损表达的条件拒绝落库并说明；
 *     画布「一句话圈人」节点改为落库；未知条件一律拒绝。
 */

$tmp = sys_get_temp_dir() . '/of-agentseg-' . getmypid() . '-' . bin2hex(random_bytes(3));
@mkdir($tmp . '/cdp', 0777, true);
putenv('OF_DATA_DIR=' . $tmp);
putenv('OF_UPLOAD_DIR=' . $tmp . '/uploads');
$_SERVER['HTTP_HOST'] = 'localhost';
$_SERVER['REQUEST_METHOD'] = 'GET';

$pass = 0; $fail = 0;
function ok(bool $cond, string $label, string $d = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  [PASS] {$label}\n"; }
    else { $fail++; echo "  [FAIL] {$label}" . ($d !== '' ? " — {$d}" : '') . "\n"; }
}

require_once __DIR__ . '/../admin/config.php';
require_once __DIR__ . '/../lib/CdpSystem.php';
require_once __DIR__ . '/../lib/UserLoopNlSegment.php';
require_once __DIR__ . '/../lib/IntentCanvas.php';

echo "=== Agent 定制分群落库 ===\n";

// ── 1. 条件映射 ──
[$rules, $unmapped] = CdpSystem::rulesFromNlConditions([
    'active_within_days' => 7,
    'has_paid' => false,
    'min_score' => 70,
]);
ok(count($rules) === 3 && $unmapped === [], '活跃天数 / 付费状态 / 评分 都能无损映射', json_encode([$rules, $unmapped]));
ok(($rules[0]['type'] ?? '') === 'last_seen' && ($rules[0]['value'] ?? 0) === 7, '活跃天数 → last_seen lte 7');
ok(($rules[1]['type'] ?? '') === 'summary' && ($rules[1]['field'] ?? '') === 'purchase_count' && ($rules[1]['operator'] ?? '') === 'lt', '未付费 → purchase_count < 1');
ok(($rules[2]['field'] ?? '') === 'score' && ($rules[2]['operator'] ?? '') === 'gte', '评分 → score ≥ N');

[$r2, $u2] = CdpSystem::rulesFromNlConditions(['churn_risk' => 'high', 'is_student' => true, 'tag_or_level' => 'vip', 'keyword' => 'AI', 'tenant_id' => 'x', 'weird_key' => 1]);
ok($r2 === [] && count($u2) === 6, '无法无损表达的条件全部列入 unmapped', json_encode($u2));

// ── 2. 落库与幂等 ──
$r = CdpSystem::createSegmentFromNl('近7天活跃且未付费', 'tester');
ok(!empty($r['ok']) && empty($r['deduped']), '可映射的描述成功落库');
$seg = (array)($r['segment'] ?? []);
ok(($seg['source'] ?? '') === 'agent_nl' && ($seg['nl_query'] ?? '') === '近7天活跃且未付费', '记录来源与原始描述');
ok(count((array)($seg['rules'] ?? [])) === 2, '落库的是 CDP 规则');
ok(str_starts_with((string)($seg['id'] ?? ''), 'segnl_'), '分群 id 前缀可识别');

$again = CdpSystem::createSegmentFromNl('近7天活跃且未付费', 'tester');
ok(!empty($again['ok']) && !empty($again['deduped']) && ($again['segment']['id'] ?? '') === ($seg['id'] ?? ''), '同一句话幂等，不重复建分群');
$stored = CdpSystem::allSegments();
$mine = array_values(array_filter($stored, static fn($s): bool => is_array($s) && ($s['source'] ?? '') === 'agent_nl'));
ok(count($mine) === 1, '真源里只有一条 Agent 分群', (string)count($mine));

// ── 3. 拒绝静默降级 ──
$before = count($stored);
$bad = CdpSystem::createSegmentFromNl('高流失风险的学员', 'tester');
ok(empty($bad['ok']) && ($bad['error'] ?? '') === 'unmappable_conditions', '含无法表达条件时拒绝落库');
ok(count((array)($bad['unmapped'] ?? [])) >= 2 && str_contains((string)($bad['message'] ?? ''), '无法无损'), '拒绝时说明具体是哪些条件');
ok(count(CdpSystem::allSegments()) === $before, '拒绝时不动真源');

$none = CdpSystem::createSegmentFromNl('你好', 'tester');
ok(empty($none['ok']) && ($none['error'] ?? '') === 'no_conditions', '没解析出条件时返回 no_conditions');
ok(empty(CdpSystem::createSegmentFromNl('', 'tester')['ok']), '空描述被拒绝');

// ── 4. 画布节点改为落库 ──
$node = ic_execute_node('inflow_segment', ['query' => '评分大于70的已付费用户'], 'admin');
ok(!empty($node['ok']) && (string)($node['data']['segment_id'] ?? '') !== '', '画布「一句话圈人」落库并返回分群 id', json_encode($node));
ok(($node['artifact_url'] ?? '') === '/cdp?tab=segments', '产物链接指向 CDP 分群（真源）');
$nodeBad = ic_execute_node('inflow_segment', ['query' => 'VIP 高流失风险用户'], 'admin');
ok(!empty($nodeBad['ok']) && (string)($nodeBad['data']['persist_error'] ?? '') === 'unmappable_conditions', '画布节点对不可落库的描述如实说明');
ok((string)($nodeBad['data']['segment_id'] ?? '') === '', '不可落库时不返回分群 id');

echo "\n结果：" . $pass . " 通过，" . $fail . " 失败\n";
exit($fail > 0 ? 1 : 0);
