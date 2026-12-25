<?php
declare(strict_types=1);
/**
 * Batch 1 · MFlow 原生内容工厂契约测试（外部 Agent API/MCP + Trello 拖拽看板 + 发布日历双向同步 + 协同权限）
 *   php tests/mflow_native_factory_test.php
 */

$tmp = sys_get_temp_dir() . '/of-mflow-factory-' . getmypid();
@mkdir($tmp . '/db', 0777, true);
@mkdir($tmp . '/articles', 0777, true);
@mkdir($tmp . '/plugins/mflow-geo', 0777, true);

// 预置分类与两篇 OpenFlow 文章（1 篇 120 天前已发布用于测试衰减回炉，1 篇未关联任务的草稿用于测试直拖同步）
file_put_contents($tmp . '/categories.json', json_encode([
    'article' => [
        ['key' => 'growth', 'name' => '增长实战'],
        ['key' => 'ai',     'name' => 'AI 工作流'],
    ],
], JSON_UNESCAPED_UNICODE));

$oldDate = date('Y-m-d H:i:s', time() - 120 * 86400);
file_put_contents($tmp . '/articles/index.json', json_encode([
    [
        'id'         => 'art_old_001',
        'title'      => 'AI 增长旧文（120天前）',
        'slug'       => 'old-growth-guide',
        'content'    => '# Old content',
        'status'     => 'published',
        'category'   => 'growth',
        'lang'       => 'zh',
        'created_at' => $oldDate,
        'updated_at' => $oldDate,
    ],
    [
        'id'         => 'art_draft_002',
        'title'      => '未关联看板的草稿文章',
        'slug'       => 'unlinked-draft',
        'content'    => '# Draft',
        'status'     => 'draft',
        'category'   => 'growth',
        'lang'       => 'en',
        'created_at' => date('Y-m-d H:i:s'),
        'updated_at' => date('Y-m-d H:i:s'),
    ],
], JSON_UNESCAPED_UNICODE));

file_put_contents($tmp . '/plugins.json', json_encode([
    'enabled' => ['mflow-geo' => true],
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
require_once __DIR__ . '/../lib/MFlowFactory.php';
require_once __DIR__ . '/../lib/PluginSystem.php';

echo "Batch 1 · MFlow 原生内容工厂契约测试\n";

// ── 1. 外部 Agent 全景快照 ──
echo "\n── 1. 内容全景快照（给外部强 Agent 读取） ──\n";
$snap = mflow_content_snapshot(['decay_days' => 90, 'gap_days' => 14]);
check('快照读取 2 篇文章及状态分布（1 published / 1 draft）',
    !empty($snap['ok'])
    && $snap['articles_summary']['total'] === 2
    && $snap['articles_summary']['by_status']['published'] === 1
    && $snap['articles_summary']['by_status']['draft'] === 1);
check('快照包含分类目录与语种矩阵（zh + en）',
    count($snap['categories']) === 2
    && ($snap['articles_summary']['by_lang']['zh'] ?? 0) === 1
    && ($snap['articles_summary']['by_lang']['en'] ?? 0) === 1);
check('快照识别 120 天前旧文进入衰减回炉候选',
    count($snap['decay_candidates']) === 1 && $snap['decay_candidates'][0]['article_id'] === 'art_old_001');
check('快照计算未来 14 天排期空档', count($snap['calendar']['gap_days']) === 14);

// ── 2. 外部 Agent 认领 → 提交草稿 → ≤3 轮质检熔断 ──
echo "\n── 2. 外部 Agent 认领、提交草稿与 ≤3 轮质检熔断 ──\n";
$enq = mflow_enqueue_topic([
    'title'          => '外部 Agent 驱动的多语 GEO 内容指南',
    'category'       => 'ai',
    'scheduled_date' => '2026-12-20',
    'priority'       => 'high',
    'languages'      => ['zh', 'en', 'ja'],
    'source'         => 'mcp',
]);
$tid = (string)($enq['topic']['id'] ?? '');
check('入队选题落 SQLite mf_tasks 并保留分类与排期', !empty($enq['ok']) && $tid !== '' && (mflow_task_get($tid)['category'] ?? '') === 'ai');

$claim1 = mflow_agent_claim_task($tid, 'claude-code');
check('外部 Agent claude-code 认领任务自动切入 writing', !empty($claim1['ok']) && ($claim1['task']['stage'] ?? '') === 'writing' && ($claim1['task']['assigned_agent'] ?? '') === 'claude-code');

$claimConflict = mflow_agent_claim_task($tid, 'codex');
check('另一外部 Agent codex 未 force 时不能抢占已认领任务', empty($claimConflict['ok']) && str_starts_with((string)$claimConflict['error'], 'already_claimed_by'));

$draft = mflow_ingest_draft([
    'topic_id'       => $tid,
    'title'          => '外部 Agent 驱动的多语 GEO 内容指南',
    'content'        => "# GEO 指南\n\n由外部强 Agent 产出。",
    'lang'           => 'zh',
    'category'       => 'ai',
    'scheduled_date' => '2026-12-20',
    'qa_score'       => 72,
]);
$artId = (string)($draft['article_id'] ?? '');
check('外部 Agent 提交草稿强制锁定 draft 且自动关联任务推入 qa_review',
    !empty($draft['ok']) && $draft['status'] === 'draft' && (mflow_task_get($tid)['stage'] ?? '') === 'qa_review' && (mflow_task_get($tid)['article_id'] ?? '') === $artId);

// 连续 3 轮质检未通过 → 触发熔断
mflow_submit_qa($tid, 65, '缺少一手数据', false);
mflow_submit_qa($tid, 70, '引用链接失效', false);
$qa3 = mflow_submit_qa($tid, 74, '结构仍不达标', false);
check('第 3 轮质检未通过触发熔断（circuit_broken=true）', !empty($qa3['ok']) && $qa3['qa_rounds'] === 3 && $qa3['circuit_broken'] === true);
$claimBroken = mflow_agent_claim_task($tid, 'codex');
check('熔断任务阻止外部 Agent 继续盲目认领重试', empty($claimBroken['ok']) && ($claimBroken['error'] ?? '') === 'circuit_broken_requires_human_review');

// ── 3. 人工发布闸门 + Trello/日历拖拽双向同步真实文章 ──
echo "\n── 3. 发布闸门与拖拽改排期/分类双向同步 OpenFlow 文章 ──\n";
$agentTryPub = mflow_task_move($tid, ['stage' => 'published'], 'agent:claude-code');
check('外部 Agent 尝试直接发布被硬闸门拒绝（publish_gate_human_only）', empty($agentTryPub['ok']) && ($agentTryPub['error'] ?? '') === 'publish_gate_human_only');

$schedDate1 = date('Y-m-d', strtotime('+2 days'));
$schedDate2 = date('Y-m-d', strtotime('+5 days'));
$schedMonth = substr($schedDate1, 0, 7);
$humanMove = mflow_task_move($tid, ['stage' => 'scheduled', 'scheduled_date' => $schedDate1, 'category' => 'growth'], 'user:editor1');
$syncedArt = get_article($artId);
check('运营拖拽改排期与分类，真实 OpenFlow 文章同步更新（publish_at + category + scheduled）',
    !empty($humanMove['ok'])
    && !empty($humanMove['article_synced'])
    && is_array($syncedArt)
    && ($syncedArt['category'] ?? '') === 'growth'
    && str_starts_with((string)($syncedArt['publish_at'] ?? ''), $schedDate1)
    && ($syncedArt['status'] ?? '') === 'scheduled');

// 拖拽未关联任务的 OpenFlow 草稿文章（article:art_draft_002）
$dragUnlinked = mflow_task_move('article:art_draft_002', ['scheduled_date' => $schedDate2, 'category' => 'ai'], 'user:editor1');
$unlinkedArtAfter = get_article('art_draft_002');
check('在看板/日历直接拖拽未建任务的 OpenFlow 文章自动建联并回写分类与排期',
    !empty($dragUnlinked['ok'])
    && is_array($unlinkedArtAfter)
    && ($unlinkedArtAfter['category'] ?? '') === 'ai'
    && str_starts_with((string)($unlinkedArtAfter['publish_at'] ?? ''), $schedDate2));

// 人工发布通过闸门
$humanPub = mflow_task_move($tid, ['stage' => 'published'], 'user:admin');
check('后台授权人员拖拽到已发布列同步文章 status=published', !empty($humanPub['ok']) && (get_article($artId)['status'] ?? '') === 'published');

// ── 4. 日历月视图与看板列聚合 ──
echo "\n── 4. 看板与排期日历聚合 ──\n";
$cal1 = mflow_calendar_month($schedMonth);
$cal2 = substr($schedDate2, 0, 7) === $schedMonth ? $cal1 : mflow_calendar_month(substr($schedDate2, 0, 7));
check('排期日历两处未来排期均命中拖拽后卡片',
    count($cal1['by_date'][$schedDate1] ?? []) >= 1 && count($cal2['by_date'][$schedDate2] ?? []) >= 1);

// ── 5. 协同角色权限与外部 Agent Bearer API / MCP ──
echo "\n── 5. 协同权限 + 外部 Agent API + 7 个 MCP 工具 ──\n";
FamilyBridge::saveConfig('mflow-geo', [
    'api_token'          => 'mf_ext_secret_token',
    'collaborator_roles' => ['admin', 'marketing'],
]);
$_SESSION['admin_login'] = true;
$_SESSION['admin_role'] = 'marketing';
check('白名单角色 marketing 获得看板拖拽协同权限', mflow_can_collaborate() === true);
$_SESSION['admin_role'] = 'guest_viewer';
check('非白名单角色 guest_viewer 无拖拽协同权限', mflow_can_collaborate() === false);
unset($_SESSION['admin_login'], $_SESSION['admin_role']);

// 测试 Bearer Token 调 GET /api/plugin/mflow-geo/snapshot 与 POST task-move（尝试发布被 403 拦截）
$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer mf_ext_secret_token';
$_SERVER['HTTP_X_AGENT_NAME'] = 'codex-cli';
ob_start();
PluginSystem::dispatch_api_route('mflow-geo', 'GET', 'snapshot');
$snapResp = json_decode((string)ob_get_clean(), true);
check('外部 Agent 凭 Bearer Token 可读 GET /api/plugin/mflow-geo/snapshot', !empty($snapResp['ok']) && ($snapResp['data']['articles_summary']['total'] ?? 0) >= 2);

$_POST = ['id' => $tid, 'stage' => 'published'];
ob_start();
PluginSystem::dispatch_api_route('mflow-geo', 'POST', 'task-move');
$forbidResp = json_decode((string)ob_get_clean(), true);
unset($_SERVER['HTTP_AUTHORIZATION'], $_SERVER['HTTP_X_AGENT_NAME'], $_POST);
check('外部 Agent 凭 Bearer Token 调 task-move 发布被拒绝', empty($forbidResp['ok']) && str_contains((string)($forbidResp['error'] ?? ''), 'publish_gate_human_only'));

$tools = PluginSystem::mcp_tools();
foreach (['mflow_content_snapshot', 'mflow_queue_topic', 'mflow_list_tasks', 'mflow_claim_task', 'mflow_update_task', 'mflow_submit_draft', 'mflow_submit_qa', 'mflow_plan_distribution', 'mflow_list_distributions'] as $tn) {
    check("MCP Hub 已注册 {$tn}", isset($tools[$tn]['cb']));
}
$mcpSnap = ($tools['mflow_content_snapshot']['cb'])([]);
check('MCP mflow_content_snapshot 返回完整内容全景与分发矩阵', !empty($mcpSnap['ok']) && isset($mcpSnap['calendar']['gap_days'], $mcpSnap['distributions']['by_channel']));

// ── 6. 个性化多渠道分发矩阵（渠道 × UserLoop 受众分群 × 错峰排期 × 发布闸门）──
echo "\n── 6. 个性化多渠道分发矩阵 ──\n";
$dWechat = ($tools['mflow_plan_distribution']['cb'])([
    'task_id'          => $tid,
    'channel'          => 'wechat',
    'audience_segment' => 'opc_founders',
    'tone'             => '实战拆解',
    'headline'         => '一人公司如何用外部强 Agent 跑通全渠道内容分发',
    'adapted_copy'     => '公众号定制版正文……',
    'cta'              => '回复「分发」领取模板',
    'scheduled_date'   => '2026-12-26',
    'status'           => 'ready',
]);
check('外部 Agent 通过 MCP 创建公众号×受众分群个性化分发变体（自动生成 UTM）',
    !empty($dWechat['ok']) && ($dWechat['distribution']['channel'] ?? '') === 'wechat' && str_starts_with((string)($dWechat['distribution']['utm_campaign'] ?? ''), 'mf_wechat_'));

$dAgentPub = mflow_distribution_upsert(['task_id' => $tid, 'channel' => 'x', 'status' => 'published'], 'mcp:agent');
check('外部 Agent 尝试直接把分发变体标为 published 被人工闸门拦截', empty($dAgentPub['ok']) && ($dAgentPub['error'] ?? '') === 'publish_gate_human_only');

$dXhs = mflow_distribution_upsert(['task_id' => $tid, 'channel' => 'xiaohongshu', 'audience_segment' => 'new_signups', 'headline' => '小红书痛点版', 'status' => 'published'], 'user:editor1');
check('授权运营人员可确认发布小红书个性化变体', !empty($dXhs['ok']) && ($dXhs['distribution']['status'] ?? '') === 'published');

$distMat = ($tools['mflow_list_distributions']['cb'])(['task_id' => $tid]);
check('分发矩阵准确统计 2 渠道变体与受众分群分布',
    ($distMat['matrix']['total'] ?? 0) === 2
    && ($distMat['matrix']['by_channel']['wechat']['ready'] ?? 0) === 1
    && ($distMat['matrix']['by_channel']['xiaohongshu']['published'] ?? 0) === 1
    && ($distMat['matrix']['by_segment']['opc_founders'] ?? 0) === 1);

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
