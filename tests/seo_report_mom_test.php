<?php
declare(strict_types=1);
/**
 * SEO 周报 / 月报强制环比引擎契约测试（RULES-10 · P1-G1）
 *   php tests/seo_report_mom_test.php
 *
 * 严格使用临时目录 OF_DATA_DIR，零污染仓库 data/。
 */

$tmp = sys_get_temp_dir() . '/of-seo-rpt-' . getmypid();
@mkdir($tmp . '/articles', 0777, true);
@mkdir($tmp . '/submissions', 0777, true);
@mkdir($tmp . '/geo', 0777, true);
@mkdir($tmp . '/db', 0777, true);

file_put_contents($tmp . '/plugins.json', json_encode([
    'enabled' => [
        'mflow-geo'        => true,
        'connector-linkto' => true,
        'payflow-commerce' => true,
    ],
], JSON_UNESCAPED_UNICODE));

putenv('OF_DATA_DIR=' . $tmp);
putenv('OF_UPLOAD_DIR=' . $tmp . '/uploads');
$_SERVER['HTTP_HOST'] = 'localhost';
$_SERVER['REQUEST_URI'] = '/t';
$_SESSION['admin_login'] = true;
$_SESSION['admin_user'] = 'tester';
$_SESSION['admin_role'] = 'admin';

require_once __DIR__ . '/../admin/config.php';
require_once __DIR__ . '/../lib/EventStore.php';
require_once __DIR__ . '/../lib/MFlowFactory.php';
require_once __DIR__ . '/../lib/PayFlowCommerce.php';
require_once __DIR__ . '/../lib/SeoReportSystem.php';
require_once __DIR__ . '/../lib/FlowCron.php';
require_once __DIR__ . '/../lib/McpTools.php';
require_once __DIR__ . '/../lib/McpGuard.php';

PluginSystem::load_plugins();

$pass = 0; $fail = 0;
function s_check(string $name, bool $ok, string $detail = ''): void {
    global $pass, $fail;
    if ($ok) { $pass++; echo "  ✓ {$name}\n"; }
    else { $fail++; echo "  ✗ {$name}" . ($detail !== '' ? " — {$detail}" : '') . "\n"; }
}

echo "SEO 周报 / 月报强制环比引擎测试（RULES-10）\n";

// ── 1. 窗口解析与不等长日均值口径 ──
echo "\n── 1. 窗口解析与 RULES-10 强制环比原语 ──\n";
$wWeek = seo_report_resolve_window('weekly', '2026-03-14');
s_check('周报窗口为 7 天 vs 前 7 天', $wWeek['current_start'] === '2026-03-08' && $wWeek['current_end'] === '2026-03-14' && $wWeek['prev_start'] === '2026-03-01' && $wWeek['prev_end'] === '2026-03-07' && !$wWeek['unequal_window']);

$wMonth = seo_report_resolve_window('monthly', '2026-02-15');
s_check('月报跨 2 月（28天）vs 1 月（31天）自动标记 unequal_window', $wMonth['current_days'] === 28 && $wMonth['prev_days'] === 31 && !empty($wMonth['unequal_window']));

$mUnequal = seo_report_compare_metric('pv', 'PV', 280, 310, 28, 31);
s_check('不等长月报正确计算日均值持平（10/天 vs 10/天，日均 0.0%）', $mUnequal['daily_avg_current'] === 10.0 && $mUnequal['daily_avg_previous'] === 10.0 && $mUnequal['trend'] === 'flat' && str_contains($mUnequal['display_mom'], '日均'));

$mZero = seo_report_compare_metric('zero', '零基线', 0, 0, 7, 7);
$mNew  = seo_report_compare_metric('new', '新增项', 12, 0, 7, 7);
s_check('零基线诚实标为 no_data 且 0→N 标为 new（不造假百分比）', $mZero['trend'] === 'no_data' && $mNew['trend'] === 'new' && $mNew['pct'] === null);

// ── 2. RULES-10 契约硬校验器 ──
echo "\n── 2. RULES-10 强制契约校验器 ──\n";
$badCheck = seo_report_validate_contract([
    'core_metrics' => [['key' => 'pv', 'current' => 10]], // 缺 previous/delta/pct
    'sections'     => [['title' => '坏章节', 'insight' => ['problem' => '只有问题']]],
]);
s_check('缺失环比或三段洞察时校验器严格拦截', !$badCheck['ok'] && count($badCheck['violations']) >= 5);

// ── 3. 构造两期真实数据并生成周报（含衰减页自动回炉 + LinkTo 通知）──
echo "\n── 3. 真实两期数据周报生成与衰减闭环 ──\n";
EventStore::ensureTable();
// 上期（2026-03-01 ~ 2026-03-07）：/blog/old-guide 10 次自然访问
for ($i = 1; $i <= 10; $i++) {
    EventStore::record([
        'event'      => 'page_view',
        'page'       => '/blog/old-guide',
        'visitor_id' => 'u_prev_' . $i,
        'properties' => ['referrer' => 'https://www.google.com/search?q=openflow'],
        'timestamp'  => '2026-03-03 10:00:00',
        'message_id' => 'seo_prev_' . $i,
    ]);
}
// 本期（2026-03-08 ~ 2026-03-14）：/blog/old-guide 跌到 3 次（-70% 触发衰减），/blog/geo-2026 新增 8 次含 AI 引荐
for ($i = 1; $i <= 3; $i++) {
    EventStore::record([
        'event'      => 'page_view',
        'page'       => '/blog/old-guide',
        'visitor_id' => 'u_curr_a_' . $i,
        'properties' => ['referrer' => 'https://www.google.com/search?q=openflow'],
        'timestamp'  => '2026-03-10 10:00:00',
        'message_id' => 'seo_curr_a_' . $i,
    ]);
}
for ($i = 1; $i <= 8; $i++) {
    EventStore::record([
        'event'      => 'page_view',
        'page'       => '/blog/geo-2026',
        'visitor_id' => 'u_curr_b_' . $i,
        'properties' => ['referrer' => $i <= 4 ? 'https://www.perplexity.ai/' : 'https://www.bing.com/'],
        'timestamp'  => '2026-03-12 11:00:00',
        'message_id' => 'seo_curr_b_' . $i,
    ]);
}

// 写入文章（含 1 篇缺失 seo_desc）
json_write($tmp . '/articles/index.json', [
    ['id' => 'a1', 'title' => '旧指南', 'slug' => 'old-guide', 'status' => 'published', 'seo_desc' => '完整摘要', 'created_at' => '2026-03-02 09:00:00', 'updated_at' => '2026-03-02 09:00:00'],
    ['id' => 'a2', 'title' => 'GEO 2026 指南', 'slug' => 'geo-2026', 'status' => 'published', 'seo_desc' => '', 'created_at' => '2026-03-11 09:00:00', 'updated_at' => '2026-03-11 09:00:00'],
]);
// 写入线索
json_write($tmp . '/submissions/index.json', [
    ['id' => 's1', 'created_at' => '2026-03-04 10:00:00'],
    ['id' => 's2', 'created_at' => '2026-03-11 10:00:00'],
    ['id' => 's3', 'created_at' => '2026-03-12 10:00:00'],
]);

$gen = seo_report_generate('weekly', ['anchor_date' => '2026-03-14', 'enqueue_decay' => true]);
s_check('周报生成成功且通过 RULES-10 契约校验', !empty($gen['ok']) && !empty($gen['report']['contract_check']['ok']));
$rpt = $gen['report'];
$byKey = [];
foreach ($rpt['core_metrics'] as $m) $byKey[$m['key']] = $m;

s_check('PV 环比准确（10 → 11，+10.0%）', $byKey['pageviews']['previous'] === 10.0 && $byKey['pageviews']['current'] === 11.0 && $byKey['pageviews']['pct'] === 10.0);
s_check('AI 引荐流量精准识别 Perplexity（0 → 4，new）', $byKey['ai_referral_visits']['current'] === 4.0 && $byKey['ai_referral_visits']['trend'] === 'new');
s_check('线索环比准确（1 → 2，+100.0%）', $byKey['leads']['previous'] === 1.0 && $byKey['leads']['current'] === 2.0 && $byKey['leads']['pct'] === 100.0);
s_check('SEO 元数据完整率准确统计（50.0%，缺失 1 篇）', $rpt['content_health']['seo_completeness'] === 50.0 && $rpt['content_health']['missing_seo_count'] === 1);
s_check('衰减页面检测准确命中 /blog/old-guide（-70.0%）', count($rpt['decay_pages']) === 1 && $rpt['decay_pages'][0]['page'] === '/blog/old-guide' && $rpt['decay_pages'][0]['pct'] === -70.0);
s_check('衰减页面自动推入 MFlow decay_rework 列', count($rpt['decay_enqueued']) === 1 && !empty($rpt['decay_enqueued'][0]['task_id']));

$mfTask = mflow_task_get((string)$rpt['decay_enqueued'][0]['task_id']);
s_check('MFlow 任务真实落库 stage=decay_rework & source=seo_report', is_array($mfTask) && $mfTask['stage'] === 'decay_rework' && $mfTask['source'] === 'seo_report');

$md = (string)$rpt['markdown'];
s_check('Markdown 报告含核心环比表、三段式洞察与衰减预警',
    str_contains($md, 'RULES-10')
    && str_contains($md, '💡 **问题**')
    && str_contains($md, '🔍 **根源**')
    && str_contains($md, '🛠 **缓解**')
    && str_contains($md, '/blog/old-guide')
);

// 历史持久化与 LinkTo 通知
$listed = seo_report_list('weekly', 10);
$loaded = seo_report_get((string)$rpt['id']);
s_check('周报索引与详情持久化可回读', count($listed) === 1 && is_array($loaded) && ($loaded['id'] ?? '') === $rpt['id']);

$ltInbox = json_read(linkto_queue_file());
$hasSeoNotice = count(array_filter($ltInbox, fn($n) => ($n['target_type'] ?? '') === 'seo_report' && ($n['target_id'] ?? '') === $rpt['id'])) >= 1;
s_check('EventBus seo.report.generated 自动推送速览至 LinkTo', $hasSeoNotice);

// ── 4. FlowCron 定时调度与 MCP 注册 ──
echo "\n── 4. FlowCron 定时成稿与 MCP 工具注册 ──\n";
$cronRes = flow_cron_run(['force' => true, 'now_ts' => strtotime('2026-03-16 08:00:00')]);
s_check('FlowCron 自动生成周报与月报任务完成', ($cronRes['seo_reports']['status'] ?? '') === 'done' && !empty($cronRes['seo_reports']['generated']['weekly']) && !empty($cronRes['seo_reports']['generated']['monthly']));

$toolNames = array_keys(mcp_tool_names());
s_check('MCP 注册 seo_report_list (read) 与 seo_report_generate (write)',
    in_array('seo_report_list', $toolNames, true)
    && in_array('seo_report_generate', $toolNames, true)
    && mcp_tool_scope('seo_report_list') === 'read'
    && mcp_tool_scope('seo_report_generate') === 'write'
);

// ── 5. P1 审计探针验证（🔴 尚未吸收项已清零）──
echo "\n── 5. P1 审计探针清零校验 ──\n";
$auditOut = [];
$auditCode = 1;
exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/../scripts/family-equivalence-audit.php') . ' --json --strict', $auditOut, $auditCode);
$audit = json_decode(implode("\n", $auditOut), true);
s_check('P1 审计 --strict 通过且 🔴 尚未吸收项已清零（0 项）',
    $auditCode === 0
    && is_array($audit)
    && !empty($audit['probes']['all_pass'])
    && (int)($audit['status_totals']['missing'] ?? -1) === 0
    && (float)($audit['overall_score'] ?? 0) >= 91.0,
    'missing=' . (string)($audit['status_totals']['missing'] ?? '?') . ' score=' . (string)($audit['overall_score'] ?? '?')
);

// 清理临时目录
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmp, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
foreach ($it as $f) { $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname()); }
@rmdir($tmp);

echo "\n结果：{$pass} 通过，{$fail} 失败\n";
exit($fail > 0 ? 1 : 0);
