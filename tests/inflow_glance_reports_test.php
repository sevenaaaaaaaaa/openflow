<?php
declare(strict_types=1);
/**
 * 契约测试：inFlow 洞察重构
 *   1. Glance（洞察总览 + 运营分析合并）：KPI 带上期环比、输出 ProDeck 同构 blocks、可发布 /r/inflow-glance；
 *   2. 自定义报表 v2：多组件 → ProDeck blocks（通过 rh_validate_state），可发布 /r/inflow-rpt-*，同报表重复发布递增版本；
 *   3. 报表引擎事件口径修复：EventStore 行（timestamp / visitor_id / url）能被时间窗口与去重正确统计；
 *   4. 导航：inFlow 只剩 Glance · 洞察 · 自定义报表 · 埋点与接入；CDP / A/B / 人群标签页并入「洞察」；
 *   5. SEO 环比 · 情报与验证迁入 MFlow（/content-hub?tab=seo），inFlow 旧链接 302，Glance 消费同步信号。
 *   php tests/inflow_glance_reports_test.php
 */

$tmpData = sys_get_temp_dir() . '/of_inflow_glance_' . bin2hex(random_bytes(4));
foreach (['reports', 'inflow', 'submissions', 'shop', 'members', 'cache'] as $d) @mkdir($tmpData . '/' . $d, 0755, true);
define('DATA_DIR', $tmpData);
define('SITE_ROOT', dirname(__DIR__));
$_SERVER['HTTP_HOST'] = 'example.test';
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';

require_once dirname(__DIR__) . '/admin/config.php';
restore_exception_handler();
Database::reset($tmpData . '/openflow.db');
require_once dirname(__DIR__) . '/lib/ProDeck.php';
require_once dirname(__DIR__) . '/lib/ReportEngine.php';
require_once dirname(__DIR__) . '/lib/InsightGlance.php';
require_once dirname(__DIR__) . '/includes/pd-blocks.php';

$pass = 0;
$fail = 0;
function ok(bool $cond, string $label): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  [PASS] {$label}\n"; }
    else { $fail++; echo "  [FAIL] {$label}\n"; }
}

echo "=== inFlow Glance · 自定义报表 · ProDeck 同构契约测试 ===\n";

// ── 3. 事件口径：EventStore 形态的行 ──
$now = time();
$evRow = ['event' => 'page_view', 'visitor_id' => 'v1', 'member_id' => '', 'url' => '/a', 'timestamp' => date('Y-m-d H:i:s', $now - 3600), 'properties' => []];
ok(report_row_time($evRow) > 0, 'report_row_time 识别 EventStore 的 timestamp 字段');
ok(report_dim_value($evRow, 'events', 'day') === date('Y-m-d', $now - 3600), '按日维度识别 timestamp');
ok(report_distinct_key($evRow, 'users') === 'v1', '去重访客在 member_id 为空串时回落到 visitor_id');
ok(report_pct_delta(120, 100) === 20.0 && report_pct_delta(5, 0) === null, '环比：上期为 0 时不给出无意义百分比');
$agg = report_aggregate([
    ['status' => 'paid', 'amount' => 100, 'course_title' => 'A'],
    ['status' => 'refunded', 'amount' => 999, 'course_title' => 'A'],
], 'orders', 'revenue', 'course');
ok((float)$agg['total'] === 100.0, '成交额不计入已退款 / 未支付订单');

// ── 2. 报表 v2 ──
$widgets = report_normalize_widgets([
    ['type' => 'kpi', 'source' => 'orders', 'metric' => 'revenue', 'title' => '成交额'],
    ['type' => 'trend', 'source' => 'events', 'metric' => 'users', 'dimension' => 'page'],
    ['type' => 'chart', 'source' => 'events', 'metric' => 'users', 'dimension' => 'utm_source'],
    ['type' => 'table', 'source' => 'leads', 'metric' => 'leads', 'dimension' => 'stage', 'limit' => 999],
    ['type' => 'text', 'md' => '## 结论'],
    ['type' => 'bogus'],
    ['type' => 'chart', 'source' => 'events', 'metric' => 'nope', 'dimension' => 'nope'],
]);
ok(count($widgets) === 6, '非法组件类型被丢弃');
ok($widgets[1]['dimension'] === 'day', '趋势组件强制按日');
ok($widgets[3]['limit'] === 30, '条数上限钳制为 30');
ok($widgets[5]['metric'] === 'events' && $widgets[5]['dimension'] === 'day', '非法指标/维度回落到该来源默认值');

$state = report_board_state(['name' => '经营周报', 'desc' => '每周一复盘', 'days' => 7, 'widgets' => $widgets]);
$v = rh_validate_state($state);
ok(!empty($v['ok']), '报表 → ProDeck state 通过 rh_validate_state 校验' . (empty($v['ok']) ? '：' . ($v['error'] ?? '') : ''));
$types = array_column($state['blocks'], 'type');
ok($types[0] === 'text' && in_array('kpi', $types, true) && in_array('table', $types, true), 'blocks 含说明文本 / KPI / 表格');
$trend = array_values(array_filter($state['blocks'], static fn($b) => ($b['kind'] ?? '') === 'columns'));
ok(count($trend) === 1 && count($trend[0]['data']) === 7, '每日趋势按周期补零为 7 个点（kind=columns）');

$legacy = report_widgets_of(['spec' => ['source' => 'orders', 'metric' => 'orders', 'dimension' => 'course']]);
ok(count($legacy) === 2 && $legacy[0]['type'] === 'kpi' && $legacy[1]['type'] === 'chart', '老版单 spec 报表自动升级为 KPI + 条形图');

$saved = report_save(['name' => '渠道周报', 'days' => 14, 'widgets' => $widgets]);
ok(!empty($saved['ok']) && count($saved['report']['widgets']) === 6 && $saved['report']['days'] === 14, '保存多组件报表');
$rid = (string)$saved['report']['id'];
$pub1 = report_publish_prodeck($rid, 'tester');
ok(!empty($pub1['ok']) && str_starts_with((string)$pub1['slug'], 'inflow-rpt-') && rh_slug_ok((string)$pub1['slug']), '发布到 ProDeck，slug 合法：' . ($pub1['slug'] ?? ($pub1['error'] ?? '')));
$pub2 = report_publish_prodeck($rid, 'tester');
ok(!empty($pub2['ok']) && $pub2['slug'] === $pub1['slug'] && $pub2['version'] === $pub1['version'] + 1, '同一报表重复发布 = 同一 ProDeck 项目递增版本');
ok((report_find($rid)['prodeck_slug'] ?? '') === $pub1['slug'], '报表记住已发布的 ProDeck 项目');
$resave = report_save(['id' => $rid, 'name' => '渠道周报 v2', 'days' => 7, 'widgets' => $widgets]);
ok(($resave['report']['prodeck_slug'] ?? '') === $pub1['slug'], '再次保存不丢失 ProDeck 关联');
$deckState = rh_get_state((string)$pub1['slug']);
ok(is_array($deckState) && ($deckState['title'] ?? '') === '渠道周报', 'ProDeck 项目内容即报表内容');

// ── 1. Glance ──
$g = glance_build(7);
ok($g['days'] === 7 && glance_days(999) === 7 && glance_days('30') === 30, 'Glance 周期白名单');
$gv = rh_validate_state($g['state']);
ok(!empty($gv['ok']), 'Glance → ProDeck state 通过校验' . (empty($gv['ok']) ? '：' . ($gv['error'] ?? '') : ''));
$kpis = array_values(array_filter($g['state']['blocks'], static fn($b) => $b['type'] === 'kpi'));
ok(count($kpis) === 8, 'Glance 提供 8 个核心 KPI');
$gTypes = array_column($g['state']['blocks'], 'type');
ok($gTypes[count($kpis)] === 'text', 'KPI 后紧跟「异常与信号」（先看重要信息）');
$titles = array_column($g['state']['blocks'], 'title');
foreach (['每日访客趋势', '转化漏斗（近 30 天）', '访客来源渠道', '热门页面 Top 10', 'RFM 客户分层'] as $t) ok(in_array($t, $titles, true), "Glance 含「{$t}」");
$md = (string)$g['state']['blocks'][count($kpis)]['md'];
ok(str_contains($md, '风媒 MFlow') && str_contains($md, 'SEO'), 'Glance 消费 MFlow SEO/GEO 同步信号');
ok(isset($g['signals']['url']) && str_starts_with($g['signals']['url'], '/content-hub?tab=seo'), 'MFlow 信号指回 MFlow 处理入口');
$gp = glance_publish_prodeck(7, 'tester');
ok(!empty($gp['ok']) && $gp['url'] === '/r/inflow-glance', 'Glance 一键发布到 ProDeck');

// 渲染器
$html = pdx_render_blocks($g['state']['blocks'], ['pair' => true]);
ok(str_contains($html, 'pdx-kpi-grid') && str_contains($html, 'pdx-cols') && str_contains($html, 'pdx-grid2'), '同构渲染器输出 KPI 网格 / 柱状趋势 / 双列布局');
ok(!str_contains(pdx_md('<script>x</script> **b**'), '<script>') && str_contains(pdx_md('**b**'), '<b>b</b>'), 'Markdown 渲染先转义再格式化');

// ── 4. 导航 ──
$_SESSION = ['admin_role' => 'admin'];
require_once dirname(__DIR__) . '/includes/admin-nav.php';
$insightArea = null;
foreach (admin_nav_tree() as $a) if ($a['id'] === 'insight') $insightArea = $a;
$subs = $insightArea['groups'][0]['items'][0]['subs'] ?? [];
ok(array_column($subs, 'label') === ['Glance', '洞察', '自定义报表', '埋点与接入'], 'inFlow 侧栏收敛为 Glance · 洞察 · 自定义报表 · 埋点与接入');
foreach (['cdp', 'abtests', 'segments', 'tag-rules', 'attribution'] as $pg) {
    ok((admin_nav_locate('', $pg)['sub'] ?? '') === 'analytics', "{$pg} 页并入「洞察」");
}
ok((admin_nav_locate('', 'reports')['sub'] ?? '') === 'inflow-reports', '单指标探索页归入「自定义报表」');
ok(!str_contains((string)file_get_contents(dirname(__DIR__) . '/includes/admin-nav.php'), 'seo_reports'), '导航不再有 inFlow 的 SEO 环比入口');

// ── 5. 迁移与跳转 ──
$ins = (string)file_get_contents(dirname(__DIR__) . '/admin/insights.php');
ok(str_contains($ins, "'seo_reports' => 'reports'") && str_contains($ins, "'feed' => 'feed'") && str_contains($ins, 'Location: /content-hub?'), 'inFlow 旧 SEO / 情报 / 验证链接 302 到 MFlow');
ok(str_contains($ins, "'overview' => 'glance'") && str_contains($ins, "'cdp' => 'insight'"), '旧 overview / cdp / analytics / abtests / audience 页签映射到新结构');
$an = (string)file_get_contents(dirname(__DIR__) . '/admin/analytics.php');
ok(str_contains($an, '/insights?tab=glance'), '/analytics 并入 Glance');
$hub = (string)file_get_contents(dirname(__DIR__) . '/admin/content-hub.php');
ok(str_contains($hub, 'mflow_seo_render_reports') && str_contains($hub, 'inflow_render_workspace'), 'MFlow SEO 与 GEO 承载 SEO 环比 / 情报流 / 14 天验证');
require_once dirname(__DIR__) . '/lib/MFlowSeoSignals.php';
ok(array_keys(mflow_seo_subs()) === ['tools', 'center', 'audit', 'batch', 'console', 'structured', 'images', 'redirects', 'bots', 'reports', 'feed', 'verify'], 'MFlow SEO 与 GEO 二级视图（原 SEO 中心 8 个子页已并入）');
$pdJs = (string)file_get_contents(dirname(__DIR__) . '/assets/prodeck-app.js');
ok(str_contains($pdJs, "b.kind === 'columns'"), 'ProDeck 前台支持 columns 趋势图（发布后与后台一致）');

rh_rmtree($tmpData);
echo $fail ? "❌ {$fail} 失败 / {$pass} 通过\n" : "✅ 全部通过（{$pass}）\n";
exit($fail ? 1 : 0);
