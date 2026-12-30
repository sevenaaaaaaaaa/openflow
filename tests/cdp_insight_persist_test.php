<?php
declare(strict_types=1);
/**
 * 契约测试：本地 CDP 洞察落库（CdpInsight → insights 表）
 *
 *   php tests/cdp_insight_persist_test.php
 *
 * 验：规则/AI 洞察都会写进 insights 表（本地数据也能产出一等洞察卡）、
 *     insight_id 稳定幂等（重复运行只更新不重复插入）、异常行带建议动作、
 *     洞察卡读得到 recommended_action（promote 不再带空动作）、空结果不写脏数据。
 */

$tmpData = sys_get_temp_dir() . '/of_cdp_insight_persist_' . bin2hex(random_bytes(4));
@mkdir($tmpData, 0755, true);
define('DATA_DIR', $tmpData);
define('SITE_ROOT', dirname(__DIR__));
$_SERVER['HTTP_HOST'] = 'example.test';
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';

require_once dirname(__DIR__) . '/admin/config.php';
restore_exception_handler();
Database::reset();
Database::migrate();
require_once dirname(__DIR__) . '/lib/InsightStore.php';
require_once dirname(__DIR__) . '/lib/CdpInsight.php';

$pass = 0;
$fail = 0;
function ok(bool $cond, string $label): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  [PASS] {$label}\n"; }
    else { $fail++; echo "  [FAIL] {$label}\n"; }
}

echo "=== 本地 CDP 洞察落库契约测试 ===\n";

/** 用反射调用私有 persist()，避免依赖真实 CDP 数据与 AI 配置 */
$persist = static function (array $result): void {
    $m = new ReflectionMethod('CdpInsight', 'persist');
    $m->setAccessible(true);
    $m->invoke(null, $result);
};

$result = [
    'summary'   => '近 30 天整体平稳',
    'insights'  => [
        ['title' => '主要流量来源：搜索', 'detail' => '占比最高的获客渠道是「搜索」。', 'metric' => 'source', 'confidence' => 'high'],
        ['title' => '', 'detail' => '空标题应被跳过'],
    ],
    'anomalies' => [
        ['title' => '7日留存偏低', 'detail' => '首日到第7日留存下降明显。', 'severity' => 'high'],
        ['title' => '流量来源过于集中', 'detail' => '单渠道占比超过 80%。', 'severity' => 'weird'],
    ],
    'actions'   => [
        ['title' => '提升7日留存', 'detail' => '对首日用户设计召回内容。', 'priority' => 'high'],
        ['title' => '分散渠道投入', 'detail' => '降低单渠道依赖。', 'priority' => 'medium'],
    ],
    'ai'        => false,
];

// ── 1. 落库 ──
$persist($result);
$rows = insight_store_list([], 50);
ok(count($rows) === 3, '写入 3 条（2 洞察 + 2 异常，空标题跳过）实际 ' . count($rows));
ok(count(array_filter($rows, static fn(array $r): bool => (string)$r['source'] === 'cdp-local')) === 3, 'source 标记为 cdp-local');

$ins = insight_store_get('cdp-local:i:' . substr(sha1('主要流量来源：搜索'), 0, 16));
ok(is_array($ins) && ($ins['type'] ?? '') === 'insight' && ($ins['severity'] ?? '') === 'low', '洞察行 type=insight / severity=low');
ok(is_array($ins) && abs((float)($ins['confidence'] ?? 0) - 0.9) < 0.001, 'confidence=high 映射为 0.9');
ok(is_array($ins) && ($ins['evidence'][0]['metric'] ?? '') === 'source', 'metric 落进 evidence');
ok(is_array($ins) && ($ins['summary'] ?? '') === '近 30 天整体平稳', '整体 summary 带入行');

$ano = insight_store_get('cdp-local:a:' . substr(sha1('7日留存偏低'), 0, 16));
ok(is_array($ano) && ($ano['type'] ?? '') === 'anomaly' && ($ano['severity'] ?? '') === 'high', '异常行 type=anomaly / severity=high');
ok(is_array($ano) && ($ano['recommended_action'] ?? '') === '提升7日留存', '异常行读得到 recommended_action（promote 不再带空动作）');
ok(is_array($ano) && count((array)($ano['actions'] ?? [])) === 2, '异常行带建议动作列表');

$odd = insight_store_get('cdp-local:a:' . substr(sha1('流量来源过于集中'), 0, 16));
ok(is_array($odd) && ($odd['severity'] ?? '') === 'medium', '未知 severity 归一为 medium');

// ── 2. 幂等：重复运行只更新，不重复插入 ──
$before = insight_store_get('cdp-local:a:' . substr(sha1('7日留存偏低'), 0, 16));
$persist($result);
$rows2 = insight_store_list([], 50);
ok(count($rows2) === 3, '重复落库后仍是 3 条（幂等）');
$after = insight_store_get('cdp-local:a:' . substr(sha1('7日留存偏低'), 0, 16));
ok((string)($after['received_at'] ?? '') === (string)($before['received_at'] ?? ''), 'received_at 保留首次时间');

// ── 3. 标题变化 → 新 id；同标题 → 同一 id ──
$result2 = $result;
$result2['anomalies'] = [['title' => '7日留存偏低', 'detail' => '措辞更新。', 'severity' => 'high']];
$persist($result2);
$again = insight_store_get('cdp-local:a:' . substr(sha1('7日留存偏低'), 0, 16));
ok(count(insight_store_list([], 50)) === 3 && ($again['claim'] ?? '') === '措辞更新。', '同标题更新内容而非新增');

// ── 4. 空结果不写脏数据 ──
$persist(['summary' => '', 'insights' => [], 'anomalies' => [], 'actions' => []]);
ok(count(insight_store_list([], 50)) === 3, '空结果不产生新行');

// ── 5. row_out 的 recommended_action 兜底 ──
insight_store_upsert(['insight_id' => 'ext_1', 'title' => '外部洞察', 'actions' => ['直接发对比专题']], 'insight-flow');
$ext = insight_store_get('ext_1');
ok(($ext['recommended_action'] ?? '') === '直接发对比专题', '字符串型 actions 也能读出建议动作');
insight_store_upsert(['insight_id' => 'ext_2', 'title' => '无动作洞察'], 'insight-flow');
ok((insight_store_get('ext_2')['recommended_action'] ?? '') === '', '没有动作时保持空字符串');

echo "\n结果：" . $pass . " 通过，" . $fail . " 失败\n";
exit($fail > 0 ? 1 : 0);
