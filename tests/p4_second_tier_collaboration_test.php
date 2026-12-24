<?php
declare(strict_types=1);
/**
 * P4 第二梯队六件产品深度协同 + P1 等价审计探针端到端契约测试
 *   php tests/p4_second_tier_collaboration_test.php
 *
 * 严格使用临时目录 OF_DATA_DIR，零污染仓库 data/。
 */

$tmp = sys_get_temp_dir() . '/of-p4-collab-' . getmypid();
@mkdir($tmp . '/articles', 0777, true);
@mkdir($tmp . '/knowledge', 0777, true);
@mkdir($tmp . '/members', 0777, true);
@mkdir($tmp . '/db', 0777, true);

// 启用全部六件第二梯队插件 + MFlow/UserLoop 底座插件
file_put_contents($tmp . '/plugins.json', json_encode([
    'enabled' => [
        'mflow-geo'         => true,
        'userloop-engine'   => true,
        'insight-flow'      => true,
        'conflow-bridge'    => true,
        'connector-linkto'  => true,
        'connector-zerozen' => true,
        'connector-litmus'  => true,
        'connector-liana'   => true,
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
require_once __DIR__ . '/../lib/AuditLog.php';
require_once __DIR__ . '/../lib/UnifiedObjects.php';
require_once __DIR__ . '/../lib/MFlowFactory.php';
require_once __DIR__ . '/../lib/UserLoopNative.php';
require_once __DIR__ . '/../lib/InsightStore.php';
require_once __DIR__ . '/../lib/KnowledgeSystem.php';

PluginSystem::load_plugins();

$pass = 0; $fail = 0;
function t_check(string $name, bool $ok, string $detail = ''): void {
    global $pass, $fail;
    if ($ok) { $pass++; echo "  ✓ {$name}\n"; }
    else { $fail++; echo "  ✗ {$name}" . ($detail !== '' ? " — {$detail}" : '') . "\n"; }
}

echo "P4 第二梯队六件深度协同 & P1 审计探针测试\n";

$mcpTools = PluginSystem::mcp_tools();
$mcpNames = array_keys($mcpTools);

// ── 1. inFlow 洞澜：外部情报 → 14 天验证 + MFlow 选题 + UserLoop 提案 + LinkTo 高优通知 ──
echo "\n── 1. inFlow 洞澜深度闭环 ──\n";
insight_store_upsert([
    'insight_id'         => 'ins_p4_001',
    'title'              => 'AI 出海训练营搜索量周涨 180%',
    'summary'            => '近 7 天目标关键词检索显著飙升，建议立即发专题文章与落地页。',
    'recommended_action' => '撰写深度指南并上线招生页',
    'severity'           => 'high',
    'source'             => 'inflow-gsc',
]);
$promo = insight_flow_promote_action('ins_p4_001', '', '', '', ['create_mflow_task' => true, 'create_action' => true]);
t_check('inFlow 自动补全情报标题并生成 14 天验证项', ($promo['status'] ?? '') === 'pending_verify' && str_contains((string)($promo['title'] ?? ''), 'AI 出海'));
t_check('inFlow 自动生成 MFlow 选题任务', !empty($promo['mflow_task_id']));
t_check('inFlow 自动生成 UserLoop 待审行动提案', !empty($promo['decision_id']));

$mfTasks = mflow_task_list();
$inflowTask = null;
foreach ($mfTasks as $t) {
    if (($t['source'] ?? '') === 'inflow' && ($t['source_id'] ?? '') === 'ins_p4_001') { $inflowTask = $t; break; }
}
t_check('MFlow 看板真实落库 inflow 来源任务', $inflowTask !== null && ($inflowTask['priority'] ?? '') === 'high');

$linktoInbox = json_read(linkto_queue_file());
$hasInsightNotice = false;
foreach ($linktoInbox as $n) {
    if (($n['target_id'] ?? '') === (string)($promo['decision_id'] ?? '') && str_contains((string)($n['title'] ?? ''), '高优洞察')) {
        $hasInsightNotice = true;
        break;
    }
}
t_check('EventBus insight.high_priority 自动推入 LinkTo 收件箱', $hasInsightNotice);
t_check('注册 MCP 工具 inflow_promote_insight', in_array('inflow_promote_insight', $mcpNames, true));

// ── 2. ConFlow 成章：视频产物 → 幻灯片 + 草稿 + MFlow 审阅任务 + LinkTo 审批 + Asset ──
echo "\n── 2. ConFlow 成章深度闭环 ──\n";
$cfRes = conflow_import_output([
    'video_id'   => 'yt_abc123',
    'title'      => '视频拆解：一人公司增长闭环实战',
    'subtitle'   => 'TIPS 方法论拆解',
    'source_url' => 'https://youtube.com/watch?v=yt_abc123',
    'content'    => '<p>这是由 ConFlow 成章自动拆解生成的结构化长文草稿。</p>',
    'slides'     => [
        ['title' => '封面', 'bullets' => ['TIPS 闭环']],
        ['title' => '核心步骤', 'bullets' => ['触达', '洞察', '成交']],
    ],
]);
t_check('ConFlow 导入返回 deck_id / article_id / mflow_task_id', !empty($cfRes['ok']) && !empty($cfRes['deck_id']) && !empty($cfRes['article_id']) && !empty($cfRes['mflow_task_id']));
$cfImports = json_read(conflow_imports_file());
t_check('ConFlow 本地持久化导入记录 imports.json', count($cfImports) === 1 && ($cfImports[0]['slide_count'] ?? 0) === 2);
$cfTask = mflow_task_get((string)$cfRes['mflow_task_id']);
t_check('ConFlow 任务进入 MFlow qa_review 审阅列并绑定 article_id', is_array($cfTask) && ($cfTask['stage'] ?? '') === 'qa_review' && ($cfTask['article_id'] ?? '') === $cfRes['article_id']);
t_check('注册 MCP 工具 conflow_import_output 与 conflow_list_imports', in_array('conflow_import_output', $mcpNames, true) && in_array('conflow_list_imports', $mcpNames, true));

// ── 3. ZeroZen 零真：素材入知识库 / 选题入 MFlow / 导航入待审队列 ──
echo "\n── 3. ZeroZen 零真三路闭环 ──\n";
$zzMat = zerozen_save_clip([
    'url'        => 'https://example.com/research/ai-outbound',
    'title'      => '客户案例研究：AI 获客转化路径',
    'excerpt'    => '重点总结了三个高转化钩子与邮件跟进节奏。',
    'target'     => 'source_material',
    'person_ref' => 'vip@example.com',
    'tags'       => ['客户研究'],
]);
t_check('ZeroZen source_material 入库并保留 person_ref', !empty($zzMat['ok']) && ($zzMat['clip']['person_ref'] ?? '') === 'vip@example.com');
$kbList = knowledge_get();
t_check('ZeroZen source_material 自动沉淀进 KnowledgeSystem', count(array_filter($kbList, fn($d) => ($d['source'] ?? '') === 'zerozen_clip')) >= 1);

$zzTopic = zerozen_save_clip([
    'url'     => 'https://example.com/ideas/geo-2026',
    'title'   => '选题灵感：2026 GEO 引用率提升实操',
    'excerpt' => '梳理结构化 FAQ 与权威数据引用写法。',
    'target'  => 'topic_idea',
]);
t_check('ZeroZen topic_idea 自动生成 MFlow 选题任务', !empty($zzTopic['ok']) && !empty($zzTopic['mflow_task_id']));
$zzTopic2 = zerozen_save_clip([
    'url'     => 'https://example.com/ideas/geo-2026',
    'title'   => '选题灵感：2026 GEO 引用率提升实操（更新）',
    'excerpt' => '二次剪藏幂等验证。',
    'target'  => 'topic_idea',
]);
t_check('ZeroZen 同 URL 重复剪藏自动去重且复用 MFlow 任务', !empty($zzTopic2['deduped']) && ($zzTopic2['mflow_task_id'] ?? '') === ($zzTopic['mflow_task_id'] ?? ''));

$zzNav = zerozen_save_clip([
    'url'     => 'https://example.com/tool/nice-seo',
    'title'   => '增长导航候选：NiceSEO',
    'excerpt' => '轻量 SEO 诊断工具',
    'target'  => 'nav_candidate',
]);
t_check('ZeroZen nav_candidate 写入增长导航待审队列', !empty($zzNav['nav_queued']) && count(json_read(zerozen_nav_candidates_file())) === 1);
t_check('注册 MCP 工具 zerozen_list_clips', in_array('zerozen_list_clips', $mcpNames, true));

// ── 4. LinkTo 林可兔：文章发布审批 + UserLoop AI 决策审批/驳回 + 退款告警 ──
echo "\n── 4. LinkTo 林可兔桌面审批终端闭环 ──\n";
EventBus::publish('commerce.refunded', ['order_no' => 'PF_REF_99', 'amount' => '199.00', 'reason' => '测试退款'], 'test');
$inboxAfter = json_read(linkto_queue_file());
$hasRefund = count(array_filter($inboxAfter, fn($n) => ($n['kind'] ?? '') === 'refund' && str_contains((string)($n['title'] ?? ''), 'PF_REF_99'))) >= 1;
t_check('LinkTo 自动接收 commerce.refunded 告警', $hasRefund);

// 找到 ConFlow 触发的待发布审阅卡片并批准发布
$artNotice = null;
foreach ($inboxAfter as $n) {
    if (($n['target_type'] ?? '') === 'article' && ($n['target_id'] ?? '') === $cfRes['article_id']) {
        $artNotice = $n;
        break;
    }
}
t_check('ConFlow 草稿自动触发 LinkTo 待发布审批卡片', $artNotice !== null);
$actArt = linkto_handle_action((string)($artNotice['id'] ?? ''), 'approve_publish', 'LinkTo-macOS');
t_check('LinkTo 批准发布直接将文章状态切为 published', !empty($actArt['ok']) && !empty($actArt['published_article']));
$arts = json_read($tmp . '/articles/index.json');
$pubRow = array_values(array_filter($arts, fn($a) => ($a['id'] ?? '') === $cfRes['article_id']))[0] ?? null;
t_check('磁盘 articles/index.json 已持久化为 published', ($pubRow['status'] ?? '') === 'published');

// 测试 UserLoop AI 决策审批（批准 + 驳回）
$dec1 = ul_decision_submit(['canonical_id' => 'usr_1', 'stage' => 'engaged', 'action_type' => 'send_offer', 'channel' => 'email', 'risk' => 'medium', 'subject' => '训练营早鸟优惠'], ['ignore_quiet_hours' => true, 'skip_frequency_cap' => true]);
$ntf1 = linkto_enqueue_decision_approval(['decision_id' => $dec1['decision_id'], 'subject' => '训练营早鸟优惠', 'channel' => 'email', 'risk' => 'medium']);
$resApprove = linkto_handle_action($ntf1['id'], 'approve_decision', 'LinkTo-iPhone', '同意发送');
t_check('LinkTo approve_decision 直接批准 UserLoop AI 决策', !empty($resApprove['ok']) && !empty($resApprove['decision_result']['ok']) && ($resApprove['decision_result']['status'] ?? '') === 'approved');

$dec2 = ul_decision_submit(['canonical_id' => 'usr_2', 'stage' => 'engaged', 'action_type' => 'send_offer', 'channel' => 'email', 'risk' => 'medium', 'subject' => '夜间群发提案'], ['ignore_quiet_hours' => true, 'skip_frequency_cap' => true]);
$ntf2 = linkto_enqueue_decision_approval(['decision_id' => $dec2['decision_id'], 'subject' => '夜间群发提案', 'channel' => 'email', 'risk' => 'medium']);
$resReject = linkto_handle_action($ntf2['id'], 'reject_decision', 'LinkTo-macOS', '暂不发送');
t_check('LinkTo reject_decision 直接驳回 UserLoop AI 决策', !empty($resReject['ok']) && !empty($resReject['decision_result']['ok']) && ($resReject['decision_result']['status'] ?? '') === 'rejected');
t_check('LinkTo 审批动作写入 AuditLog 审计日志', count(array_filter(AuditLog::all(), fn($l) => ($l['action'] ?? '') === 'linkto_action')) >= 3);
t_check('注册 MCP 工具 linkto_send_approval', in_array('linkto_send_approval', $mcpNames, true));

// ── 5. Litmus 鹿蕊：配对授权 + 双向知识/草稿同步 ──
echo "\n── 5. Litmus 鹿蕊双向知识协同 ──\n";
$pair = FamilyBridge::issuePairingCode('connector-litmus', ['actor_type' => 'admin', 'id' => 'admin:tester', 'role' => 'admin'], ['admin.link', 'kb.read', 'content.draft'], 60, 'litmus');
$redeem = FamilyBridge::redeemPairingCode('connector-litmus', $pair['code'], 'Litmus-Mac');
t_check('Litmus 60s 配对码成功兑换含 kb.read/content.draft 的 PAT', !empty($redeem['ok']) && FamilyBridge::verifyClientToken('connector-litmus', (string)$redeem['token'], 'kb.read') !== null);

$pull = litmus_pull_bundle();
t_check('Litmus pull 拉取已发布文章、知识库与零真剪藏并生成 ETag', ($pull['count'] ?? 0) >= 3 && strlen((string)($pull['etag'] ?? '')) === 16);

$push = litmus_push_note([
    'note_id'       => 'note_ai_playbook',
    'title'         => '鹿蕊本地沉淀：AI 增长手册',
    'content'       => '# 核心原则\n\n本地 Markdown 沉淀一键推送到 OpenFlow 草稿箱。',
    'tags'          => ['增长手册'],
    'create_draft'  => true,
    'enqueue_mflow' => true,
], 'Litmus-Mac');
t_check('Litmus push 同步写入知识库、文章草稿与 MFlow 看板', !empty($push['ok']) && !empty($push['kb_id']) && !empty($push['article_id']) && !empty($push['mflow_task_id']));
$syncLogs = json_read(litmus_sync_log_file());
t_check('Litmus 双向同步写入 sync-log.json 审计记录', count($syncLogs) >= 1 && ($syncLogs[0]['direction'] ?? '') === 'push');
$inboxLitmus = json_read(linkto_queue_file());
t_check('Litmus 推送草稿自动联动 LinkTo 待审通知', count(array_filter($inboxLitmus, fn($n) => ($n['target_id'] ?? '') === $push['article_id'])) >= 1);
t_check('注册 MCP 工具 litmus_sync_summary', in_array('litmus_sync_summary', $mcpNames, true));

// ── 6. Liana 松萝：自定义品牌词库 + ETag + 严守单向只读零击键边界 ──
echo "\n── 6. Liana 松萝单向只读知识库与隐私护栏 ──\n";
$customTerms = liana_parse_custom_terms_text("TIPS|增长方法论|Touch-Insight-Personalize-Sell\nUnderstory|林下|一人公司增长矩阵");
t_check('Liana 解析自定义品牌词库成功', count($customTerms) === 2 && ($customTerms[0]['word'] ?? '') === 'TIPS');
$lianaCfg = ['include_terms' => true, 'include_kb' => true, 'include_articles' => true, 'custom_terms' => $customTerms];
$bundle = liana_build_kb_bundle($lianaCfg);
$hasCustomTips = count(array_filter($bundle['terms'], fn($t) => ($t['word'] ?? '') === 'TIPS')) === 1;
t_check('Liana 导出包包含自定义品牌词库与家族词条', $hasCustomTips && count($bundle['terms']) >= 14);
t_check('Liana 严格声明单向只读与零击键隐私护栏', ($bundle['direction'] ?? '') === 'openflow_to_liana_readonly' && ($bundle['privacy'] ?? '') === 'no_keystroke_upload');
ob_start();
$lianaMatched = PluginSystem::dispatch_api_route('connector-liana', 'POST', 'kb-sync');
$lianaOut = (string)ob_get_clean();
$lianaDecoded = json_decode($lianaOut, true);
t_check('Liana POST kb-sync 硬阻断返回失败响应（禁止上传用户输入）', $lianaMatched && is_array($lianaDecoded) && empty($lianaDecoded['ok']) && str_contains((string)($lianaDecoded['error'] ?? ''), '单向只读'));
t_check('注册 MCP 工具 liana_kb_bundle', in_array('liana_kb_bundle', $mcpNames, true));

// ── 7. UnifiedObjects Asset 全量可见性验证 ──
echo "\n── 7. UnifiedObjects Asset 收口第二梯队产物 ──\n";
$assets = uo_query('Asset', ['limit' => 100]);
$kinds = array_unique(array_map(fn($it) => (string)($it['data']['kind'] ?? ''), (array)($assets['items'] ?? [])));
t_check('UnifiedObjects Asset 同时覆盖 article / slide_deck / web_clip / litmus_note / mflow_task',
    in_array('article', $kinds, true)
    && in_array('slide_deck', $kinds, true)
    && in_array('web_clip', $kinds, true)
    && in_array('litmus_note', $kinds, true)
    && in_array('mflow_task', $kinds, true),
    'actual kinds=' . implode(',', $kinds)
);

// ── 8. P1 审计脚本可执行与严格探针校验 ──
echo "\n── 8. P1 十一件家族产品等价审计脚本校验 ──\n";
$auditCmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/../scripts/family-equivalence-audit.php') . ' --json --strict';
$auditOut = [];
$auditCode = 1;
exec($auditCmd, $auditOut, $auditCode);
$auditJson = json_decode(implode("\n", $auditOut), true);
t_check('family-equivalence-audit.php --json --strict 退出码为 0', $auditCode === 0);
t_check('P1 审计覆盖全部 11 件家族产品且所有代码证据探针 100% 通过',
    is_array($auditJson)
    && (int)($auditJson['product_count'] ?? 0) === 11
    && !empty($auditJson['probes']['all_pass'])
    && (int)($auditJson['probes']['checked'] ?? 0) >= 35,
    'checked=' . (string)($auditJson['probes']['checked'] ?? 0) . ' failed=' . json_encode($auditJson['probes']['failed'] ?? [])
);

// 清理临时目录
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmp, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
foreach ($it as $f) { $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname()); }
@rmdir($tmp);

echo "\n结果：{$pass} 通过，{$fail} 失败\n";
exit($fail > 0 ? 1 : 0);
