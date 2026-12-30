<?php
declare(strict_types=1);
/**
 * 契约测试：inFlow 报表统一走 ProDeck 交互呈现 + Litmus 三库批量管理与桌面发文客户端
 */

$tmpData = sys_get_temp_dir() . '/of_inflow_prodeck_litmus_' . bin2hex(random_bytes(4));
mkdir($tmpData . '/articles', 0755, true);
mkdir($tmpData . '/knowledge', 0755, true);
mkdir($tmpData . '/inflow', 0755, true);
mkdir($tmpData . '/plugins/insight-flow', 0755, true);
mkdir($tmpData . '/profiles/alpha/docs', 0755, true);
file_put_contents($tmpData . '/articles/index.json', '[]');
file_put_contents($tmpData . '/knowledge/index.json', '[]');
// 验证项真源：与 InFlowWorkspace / insight-flow 插件的写入路径一致
file_put_contents($tmpData . '/plugins/insight-flow/verifications.json', json_encode([
    ['id' => 'v1', 'title' => '落地页首屏改版验证', 'status' => 'pending'],
    ['id' => 'v2', 'title' => '老客复购券实验', 'status' => 'verified_win'],
], JSON_UNESCAPED_UNICODE));
file_put_contents($tmpData . '/profiles/index.json', json_encode([
    ['id' => 'alpha', 'name' => 'Alpha 核心项目', 'domain' => 'alpha.example.com'],
], JSON_UNESCAPED_UNICODE));

define('DATA_DIR', $tmpData);
define('SITE_ROOT', dirname(__DIR__));
$_SERVER['HTTP_HOST'] = 'example.test';
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';

require_once dirname(__DIR__) . '/admin/config.php';
restore_exception_handler();

Database::reset($tmpData . '/openflow.db');
require_once dirname(__DIR__) . '/lib/ProDeck.php';
require_once dirname(__DIR__) . '/lib/SeoReportSystem.php';
require_once dirname(__DIR__) . '/lib/GrowthFlywheelLoop.php';
require_once dirname(__DIR__) . '/lib/InFlowProDeckBridge.php';
require_once dirname(__DIR__) . '/lib/WebsFlowStudio.php';
require_once dirname(__DIR__) . '/lib/OfferCampaignBackbone.php';
require_once dirname(__DIR__) . '/lib/PluginSystem.php';
require_once dirname(__DIR__) . '/plugins/connector-litmus/plugin.php';

$pass = 0;
$fail = 0;
function ok(bool $cond, string $label): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  [PASS] {$label}\n"; }
    else { $fail++; echo "  [FAIL] {$label}\n"; }
}

echo "=== inFlow → ProDeck 交互报表 & Litmus 三库批量发文客户端契约测试 ===\n";

// 1. SEO 环比周报发布至 ProDeck（自动创建 dynamic 项目 + 校验全块 schema + 二次发布版本递增）
$seoGen = seo_report_generate('weekly', ['publish_event' => false]);
ok(!empty($seoGen['ok']) && !empty($seoGen['report']['id']), 'SEO 环比周报生成成功');

$pdSeo1 = inflow_publish_seo_report_to_prodeck((string)$seoGen['report']['id'], 'boss');
ok(!empty($pdSeo1['ok']) && $pdSeo1['slug'] === 'inflow-seo-weekly', 'SEO 报告成功发布至 ProDeck (inflow-seo-weekly)');
ok((int)($pdSeo1['version'] ?? 0) >= 1 && $pdSeo1['url'] === '/r/inflow-seo-weekly', '返回 ProDeck 版本号与 /r/<slug> 分享链接');

$seoState = rh_get_state('inflow-seo-weekly');
$seoTypes = array_unique(array_map(static fn($b) => (string)($b['type'] ?? ''), (array)($seoState['blocks'] ?? [])));
ok(in_array('kpi', $seoTypes, true) && in_array('chart', $seoTypes, true) && in_array('table', $seoTypes, true) && in_array('text', $seoTypes, true), 'ProDeck SEO 报表包含 kpi + chart + table + text 交互区块');

$pdSeo2 = inflow_publish_seo_report_to_prodeck((string)$seoGen['report']['id'], 'boss');
ok(!empty($pdSeo2['ok']) && (int)$pdSeo2['version'] === (int)$pdSeo1['version'] + 1, '重复同步 SEO 报告自动递增 ProDeck 不可变版本');

// 2. 每周经营复盘单发布至 ProDeck
$pdWk = inflow_publish_weekly_review_to_prodeck('', 'boss');
ok(!empty($pdWk['ok']) && $pdWk['slug'] === 'inflow-weekly-exec' && $pdWk['url'] === '/r/inflow-weekly-exec', '每周经营复盘单成功发布至 ProDeck (inflow-weekly-exec)');
$wkState = rh_get_state('inflow-weekly-exec');
$wkTypes = array_unique(array_map(static fn($b) => (string)($b['type'] ?? ''), (array)($wkState['blocks'] ?? [])));
ok(in_array('kpi', $wkTypes, true) && in_array('chart', $wkTypes, true) && in_array('checklist', $wkTypes, true), 'ProDeck 经营战报包含 KPI + 对比柱状图 + 下周行动清单');

// 3. inFlow 情报与 14 天验证看板发布至 ProDeck
$pdIns = inflow_publish_insights_digest_to_prodeck('boss');
ok(!empty($pdIns['ok']) && $pdIns['slug'] === 'inflow-insights-digest', 'inFlow 情报与 14 天验证看板成功发布至 ProDeck');
$insState = rh_get_state('inflow-insights-digest');
$insTypes = array_unique(array_map(static fn($b) => (string)($b['type'] ?? ''), (array)($insState['blocks'] ?? [])));
ok(in_array('board', $insTypes, true) && in_array('kpi', $insTypes, true), '情报 ProDeck 报表包含三列协作看板与 KPI');
$insJson = json_encode($insState, JSON_UNESCAPED_UNICODE);
ok(str_contains((string)$insJson, '落地页首屏改版验证') && str_contains((string)$insJson, '老客复购券实验'), '验证项从真源路径读入看板（不再读空的 data/inflow 路径）');

$inflowDecks = inflow_prodeck_list_decks();
ok(count($inflowDecks) === 3, 'inflow_prodeck_list_decks() 汇总全部 3 套 inFlow ProDeck 报表');

// 4. Litmus 桌面发文客户端：有 content.publish 直接发布 + 自动回流站内 RAG 知识库
$pub1 = litmus_publish_article([
    'title'    => 'OpenFlow + Litmus 协同工作流实战',
    'slug'     => 'openflow-litmus-workflow',
    'content'  => "# 实战指南\n\n通过 Litmus 本地写作并一键发布到 OpenFlow 官网与知识库。",
    'category' => 'growth',
    'tags'     => ['OpenFlow', 'Litmus'],
    'status'   => 'published',
], 'Litmus MacBook', true);
ok(!empty($pub1['ok']) && $pub1['status'] === 'published' && empty($pub1['downgraded_to_draft']), '拥有 content.publish 权限时 Litmus 一键直发文章上线');
ok($pub1['url'] === '/article/openflow-litmus-workflow', '返回直发文章标准 URL');

$kbDocs = json_read($tmpData . '/knowledge/index.json');
$kbHasPublished = false;
foreach ($kbDocs as $kd) {
    if (($kd['source'] ?? '') === 'article' && ($kd['source_id'] ?? '') === $pub1['id']) $kbHasPublished = true;
}
ok($kbHasPublished, 'Litmus 直发文章自动回流 OpenFlow RAG 知识库');

// 5. Litmus 发文门控：缺少 content.publish 时强制降级为 draft（安全审稿）
$pub2 = litmus_publish_article([
    'title'   => '待审稿件：新季度产品规划',
    'slug'    => 'q2-roadmap-draft',
    'content' => '仅持有 content.draft 凭据时应安全降级为草稿。',
    'status'  => 'published',
], 'Litmus Guest', false);
ok(!empty($pub2['ok']) && $pub2['status'] === 'draft' && !empty($pub2['downgraded_to_draft']), '无 content.publish 权限时自动安全降级为 draft');

// 6. Litmus 三库批量操作（文章库 + 知识库/项目文档 + 页面库 + 批量改状态 + 安全归档）
of_offer_save(['slug' => 'pro-bundle', 'title' => '增长全家桶', 'price' => 299.0, 'status' => 'active']);
$batch = litmus_library_batch([
    [
        'op'       => 'upsert_article',
        'title'    => '批量发布文章二',
        'slug'     => 'batch-article-2',
        'content'  => '批量发文正文内容。',
        'status'   => 'published',
        'tags'     => ['Batch'],
    ],
    [
        'op'       => 'batch_status',
        'ids'      => [$pub1['id'], 'batch-article-2'],
        'category' => 'playbook',
        'add_tags' => ['精选'],
    ],
    [
        'op'         => 'upsert_knowledge',
        'title'      => 'Alpha 项目品牌口吻规范',
        'content'    => '坚持真实数据、不夸大承诺。',
        'project_id' => 'alpha',
        'tags'       => ['规范'],
    ],
    [
        'op'         => 'upsert_page',
        'slug'       => 'litmus-landing-pro',
        'title'      => 'Litmus 批量管理的增长落地页',
        'status'     => 'published',
        'offer_slug' => 'pro-bundle',
    ],
    [
        'op'      => 'archive_item',
        'library' => 'articles',
        'id'      => $pub2['id'],
    ],
], 'Litmus MacBook', true);
ok(!empty($batch['ok']) && (int)$batch['succeeded'] === 5 && (int)$batch['failed'] === 0, 'Litmus 三库混合批量操作 5/5 全部成功');
ok(is_dir($tmpData . '/profiles/alpha/docs') && count(glob($tmpData . '/profiles/alpha/docs/*.md') ?: []) >= 1, 'upsert_knowledge 同步落盘至项目专属 docs/*.md');
ok(wf_get_page('litmus-landing-pro') !== null, 'upsert_page 在 WebsFlow 落地页库中真实建页并绑定 Offer');

// 校验无 content.publish 时 batch_status 禁止直接 published
$deniedBatch = litmus_library_batch([
    ['op' => 'batch_status', 'ids' => [$pub2['id']], 'status' => 'published'],
], 'Litmus Guest', false);
ok(empty($deniedBatch['ok']) && (int)$deniedBatch['failed'] === 1, '无 content.publish 权限时 batch_status 拒绝越权发布');

// 7. Litmus 三库统一列表与过滤（文章库 / 知识库 / 页面库）
$libAll = litmus_library_list(['library' => 'all']);
ok(!empty($libAll['ok']) && $libAll['counts']['articles'] === 3 && $libAll['counts']['knowledge'] >= 3 && $libAll['counts']['pages'] >= 1, 'litmus_library_list 返回三大库完整统计（文章=3, 知识>=3, 页面>=1）');

$libPages = litmus_library_list(['library' => 'pages', 'q' => '增长落地页']);
ok($libPages['matched_total'] === 1 && $libPages['items'][0]['slug'] === 'litmus-landing-pro', '按 library=pages + 关键词精准检索页面库');

$libProj = litmus_library_list(['library' => 'knowledge', 'project_id' => 'alpha']);
ok($libProj['matched_total'] >= 1, '按 project_id=alpha 精准检索项目知识库');

// 8. 验证 ProDeck 报表自动进入 Litmus pull 同步包 + 后台页面按钮接线
$pull = litmus_pull_bundle();
$pullIds = array_map(static fn($it) => (string)($it['id'] ?? ''), (array)($pull['items'] ?? []));
ok(in_array('prodeck_inflow-seo-weekly', $pullIds, true) && in_array('prodeck_inflow-weekly-exec', $pullIds, true), 'ProDeck inFlow 交互报表自动出现在 Litmus 增量同步包中');

// SEO 环比 / 情报与验证已收归风媒 MFlow（/content-hub?tab=seo），发布按钮随之迁移；inFlow 侧保留 Glance 发布
$seoSrc      = (string)file_get_contents(dirname(__DIR__) . '/lib/MFlowSeoSignals.php');
$insightsSrc = (string)file_get_contents(dirname(__DIR__) . '/admin/insights.php');
$commandSrc  = (string)file_get_contents(dirname(__DIR__) . '/admin/command.php');
$litmusSrc   = (string)file_get_contents(dirname(__DIR__) . '/plugins/connector-litmus/plugin.php');
ok(str_contains($seoSrc, 'publish_prodeck') && str_contains($seoSrc, 'publish_insights_prodeck'), 'MFlow SEO 与 GEO 已接入 SEO/情报一键发布 ProDeck 按钮');
ok(str_contains($insightsSrc, 'glance_publish_prodeck'), 'admin/insights.php Glance 已接入一键发布 ProDeck');
ok(str_contains($commandSrc, 'publish_weekly_prodeck'), 'admin/command.php 已接入每周经营复盘单一键发布 ProDeck 按钮');
ok(str_contains($litmusSrc, "'library/list'") && str_contains($litmusSrc, "'articles/publish'") && str_contains($litmusSrc, "'library/batch'") && str_contains($litmusSrc, "'content.publish'"), 'connector-litmus 已注册三库列表/批量管理/一键发文路由与权限');

// 清理临时目录
rh_rmtree($tmpData);

echo "\n结果：{$pass} 通过，{$fail} 失败\n";
exit($fail > 0 ? 1 : 0);
