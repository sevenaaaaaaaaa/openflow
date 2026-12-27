<?php
declare(strict_types=1);
/**
 * OpenFlow V2 契约测试：交互质变 + 本地强 Agent（MCP & Scoped Token）赋能 + 全局对象搜索 + 极轻行内微 AI
 *   php tests/v2_agent_ux_mcp_test.php
 */

$tmpDir = sys_get_temp_dir() . '/of_v2_agent_' . bin2hex(random_bytes(4));
@mkdir($tmpDir . '/articles', 0755, true);
putenv('OF_DATA_DIR=' . $tmpDir);
putenv('OF_UPLOAD_DIR=' . $tmpDir . '/uploads');
$_SERVER['HTTP_HOST'] = 'nownexts.com';
$_SERVER['REQUEST_URI'] = '/studio';

require_once __DIR__ . '/../admin/config.php';
$_SESSION['admin_login'] = true;
$_SESSION['admin_user'] = 'boss';
$_SESSION['admin_role'] = 'admin';

require_once __DIR__ . '/../lib/Database.php';
require_once __DIR__ . '/../lib/ApiPolicy.php';
require_once __DIR__ . '/../lib/McpTools.php';
require_once __DIR__ . '/../lib/McpGuard.php';
require_once __DIR__ . '/../lib/AgentConnect.php';
require_once __DIR__ . '/../lib/IntentCanvas.php';
require_once __DIR__ . '/../lib/OfferCampaignBackbone.php';
require_once __DIR__ . '/../lib/WebsFlowStudio.php';
require_once __DIR__ . '/../lib/MFlowFactory.php';
require_once __DIR__ . '/../lib/AutomationSystem.php';
require_once __DIR__ . '/../lib/UnifiedObjects.php';

Database::reset();
of_backbone_ensure();
wf_studio_ensure();

$pass = 0; $fail = 0;
$check = static function (bool $cond, string $msg) use (&$pass, &$fail): void {
    if ($cond) { $pass++; echo "  [PASS] {$msg}\n"; }
    else { $fail++; echo "  [FAIL] {$msg}\n"; }
};

echo "=== V2 Agent Externalization (MCP) + Object Search + Drawer + Micro-AI Test ===\n";

// 1. ApiPolicy 登记全量通过
foreach (['agent-connect', 'palette-search', 'micro-ai'] as $ep) {
    $check(isset(api_policy_defaults()[$ep]) && api_policy_defaults()[$ep]['tier'] === 'admin', "api/{$ep}.php 已登记为 admin 权限");
}
$check(empty(api_policy_unregistered_endpoints()), '全仓无未登记 API 端点');

// 2. V2 新增 8 个 MCP 工具 + 细粒度安全作用域强制校验
$toolNames = array_keys(mcp_tool_names());
$v2Tools = ['decisions_pending', 'proposal_submit', 'canvas_plan_intent', 'canvas_execute_node', 'canvas_save_flow', 'offers_list', 'campaigns_list', 'ecoflow_blueprint'];
$allPresent = true;
foreach ($v2Tools as $t) {
    if (!in_array($t, $toolNames, true) || !isset(mcp_tool_meta()[$t])) $allPresent = false;
}
$check($allPresent && count($toolNames) >= 37, 'McpTools + McpGuard 完整登记全部 8 个 V2 工具（总计 ' . count($toolNames) . ' 个）');

// 细粒度安全作用域防越权测试
$ctxRead    = ['permissions' => ['read']];
$ctxPropose = ['permissions' => ['read', 'propose']];
$ctxDraft   = ['permissions' => ['read', 'draft']];
$check(mcp_can($ctxRead, 'decisions_pending') && !mcp_can($ctxRead, 'proposal_submit') && !mcp_can($ctxRead, 'email_send'), '只读分析师作用域仅允许读操作，拦截写与提案');
$check(mcp_can($ctxPropose, 'proposal_submit') && mcp_can($ctxPropose, 'goal_orchestrate') && !mcp_can($ctxPropose, 'email_send') && !mcp_can($ctxPropose, 'article_publish'), '受控运营助手作用域允许提议进拍板台，严禁直接发信/发布');
$check(mcp_can($ctxDraft, 'canvas_execute_node') && mcp_can($ctxDraft, 'canvas_save_flow') && mcp_can($ctxDraft, 'article_create') && !mcp_can($ctxDraft, 'email_send') && !mcp_can($ctxDraft, 'article_publish'), '草稿创作者作用域允许写草稿与操作画布，严禁直接发信/发布');

// 3. AgentConnect 一键签发 Scoped Token + 4 大本地 Agent 客户端配置生成 + 吊销
$issued = ac_issue_agent_token('MacBook Claude Code', 'ops_proposer', 90);
$check(!empty($issued['ok']) && !empty($issued['token']) && ($issued['permissions'] ?? []) === ['read', 'propose'], 'ac_issue_agent_token() 成功签发受控运营助手令牌');
$cfgs = (array)($issued['client_configs'] ?? []);
$check(
    isset($cfgs['claude_code'], $cfgs['cursor_antigravity'], $cfgs['codex'], $cfgs['http_rest'])
    && str_contains((string)$cfgs['claude_code']['snippet'], 'claude mcp add')
    && str_contains((string)$cfgs['codex']['snippet'], '[mcp_servers.openflow]')
    && str_contains((string)$cfgs['cursor_antigravity']['snippet'], $issued['token']),
    '一键生成 Claude Code / Cursor-Antigravity / Codex / HTTP REST 4 套即用配置片段'
);
$listed = ac_list_agent_tokens();
$check(count($listed) === 1 && !str_contains((string)$listed[0]['key_prefix'], (string)$issued['token']), '已签发令牌列表正确脱敏不回显完整明文密钥');
$check(count(ac_boundary_matrix()) === 4, '线上 Web × 本地强 Agent 黄金分工矩阵完整');
$check(ApiKeyAuth::delete((string)$issued['key_id']) && count(ac_list_agent_tokens()) === 0, '支持一键吊销本地 Agent 令牌');

// 3.5 MCP 调用审计流（Agent Connect 面板与 /api/agent-connect 状态依赖）
AuditLog::log('无关系统操作', 'system', ['x' => 1]);
mcp_audit('objects_query', ['type' => 'Person'], ['transport' => 'http', 'key_id' => 'k_v2', 'name' => 'V2 Agent'], true, '', 12.0);
mcp_audit('email_send', ['to' => 'a@example.com'], ['transport' => 'http', 'key_id' => 'k_v2', 'name' => 'V2 Agent'], false, '权限不足（需要 write）', 3.0);
$recentAudit = ac_recent_mcp_audit(5);
$check(count($recentAudit) >= 2
    && str_starts_with((string)($recentAudit[0]['action'] ?? ''), 'MCP 拒绝')
    && (string)($recentAudit[0]['detail']['tool'] ?? '') === 'email_send'
    && (string)($recentAudit[0]['time'] ?? '') !== ''
    && (string)($recentAudit[0]['user'] ?? '') !== '',
    'ac_recent_mcp_audit 正确读取 MCP 审计流（时间倒序、字段完整、排除非 MCP 日志）');
$limitedAudit = ac_recent_mcp_audit(1);
$check(count($limitedAudit) === 1 && (string)($limitedAudit[0]['detail']['tool'] ?? '') === 'email_send',
    'ac_recent_mcp_audit 截断时保留最新记录而非最旧记录');

// 4. 构造业务对象并实测 ⌘K 对象搜索 + 3 类新上下文抽屉 + 跨模块零复制 bind_offer + 行内微 AI
wf_create_from_template('saas-growth', 'v2-lp-demo', 'V2 魔块演示落地页', ['status' => 'published']);
of_offer_save(['slug' => 'v2-pro-offer', 'title' => 'V2 专业版年卡', 'category' => 'membership', 'price' => 599.0]);
$savedFlow = ic_save_as_flow(['name' => 'V2 画布测试流', 'intent' => '测试', 'node_ids' => ['websflow_landing', 'userloop_email']], 'boss');
$campSaved = of_campaign_save(['title' => 'V2 增长战役', 'goal_text' => '验证对象搜索与抽屉', 'target_revenue' => 1200, 'status' => 'active']);
$campId = (string)($campSaved['campaign']['id'] ?? '');
$taskSaved = mflow_task_upsert(['title' => 'V2 MFlow 选题任务', 'stage' => 'queued', 'category' => 'ai', 'priority' => 'high']);
$taskId = (string)($taskSaved['task']['id'] ?? ($taskSaved['id'] ?? ''));
$autoFlows = automation_get();
$autoFlowId = 'flow_v2_link_test';
$autoFlows[] = ['id' => $autoFlowId, 'name' => 'V2 自动化旅程', 'trigger' => 'form_submit', 'enabled' => true, 'steps' => [], 'created_at' => date('c'), 'updated_at' => date('c')];
automation_save($autoFlows);
$journeys = uo_query('Journey', ['q' => 'V2 自动化旅程']);
$journeyItem = null;
foreach ((array)($journeys['items'] ?? []) as $it) {
    if ((string)($it['owner'] ?? '') === 'AutomationSystem' && (string)($it['id'] ?? '') === $autoFlowId) { $journeyItem = $it; break; }
}
$check($journeyItem !== null && (string)($journeyItem['url'] ?? '') === '/automation?edit=' . urlencode($autoFlowId),
    'UnifiedObjects Journey 自动化流链接直达当前流程编辑器（/automation?edit=），不再误落 Loop 中心首页');

$runPhp = static function (string $code) use ($tmpDir): array {
    $cmd = sprintf('OF_DATA_DIR=%s php -r %s', escapeshellarg($tmpDir), escapeshellarg($code));
    $out = trim((string)shell_exec($cmd));
    return json_decode($out, true) ?: ['_raw' => $out];
};

$pal = $runPhp("\$_SERVER['HTTP_HOST']='nownexts.com'; \$_SERVER['REQUEST_METHOD']='GET'; \$_GET=['q'=>'V2']; require 'admin/config.php'; \$_SESSION['admin_login']=true; \$_SESSION['admin_user']='boss'; \$_SESSION['admin_role']='admin'; require 'api/palette-search.php';");
$palKinds = array_values(array_filter(array_column((array)($pal['items'] ?? []), 'drawer_kind')));
$check(!empty($pal['ok']) && in_array('landing_page', $palKinds, true) && in_array('offer', $palKinds, true) && in_array('flow', $palKinds, true),
    '⌘K 实时对象搜索命中魔块落地页、Offer 与 Flow 并附带抽屉元数据');
$check(in_array('campaign', $palKinds, true) && in_array('mflow_card', $palKinds, true),
    '⌘K 实时对象搜索覆盖统一增长战役与 MFlow 内容任务（大改后的核心生产对象）');

$drLp = $runPhp("\$_SERVER['HTTP_HOST']='nownexts.com'; \$_SERVER['REQUEST_METHOD']='GET'; \$_GET=['kind'=>'landing_page','id'=>'v2-lp-demo']; require 'admin/config.php'; \$_SESSION['admin_login']=true; \$_SESSION['admin_user']='boss'; \$_SESSION['admin_role']='admin'; require 'api/context-drawer.php';");
$check(!empty($drLp['ok']) && str_contains((string)($drLp['title'] ?? ''), 'V2 魔块演示落地页'), '上下文抽屉支持 landing_page 原位速览与跨模块衔接');

$drOf = $runPhp("\$_SERVER['HTTP_HOST']='nownexts.com'; \$_SERVER['REQUEST_METHOD']='GET'; \$_GET=['kind'=>'offer','id'=>'v2-pro-offer']; require 'admin/config.php'; \$_SESSION['admin_login']=true; \$_SESSION['admin_user']='boss'; \$_SESSION['admin_role']='admin'; require 'api/context-drawer.php';");
$check(!empty($drOf['ok']) && str_contains(json_encode($drOf, JSON_UNESCAPED_UNICODE), 'data-payflow-buy'), '上下文抽屉支持 offer 原位速览与一行收银台代码');

$drFl = $runPhp("\$_SERVER['HTTP_HOST']='nownexts.com'; \$_SERVER['REQUEST_METHOD']='GET'; \$_GET=['kind'=>'flow','id'=>" . var_export((string)$savedFlow['flow_id'], true) . "]; require 'admin/config.php'; \$_SESSION['admin_login']=true; \$_SESSION['admin_user']='boss'; \$_SESSION['admin_role']='admin'; require 'api/context-drawer.php';");
$check(!empty($drFl['ok']) && str_contains((string)($drFl['title'] ?? ''), 'V2 画布测试流'), '上下文抽屉支持 flow 节点拓扑原位速览');

$drCamp = $runPhp("\$_SERVER['HTTP_HOST']='nownexts.com'; \$_SERVER['REQUEST_METHOD']='GET'; \$_GET=['kind'=>'campaign','id'=>" . var_export($campId, true) . "]; require 'admin/config.php'; \$_SESSION['admin_login']=true; \$_SESSION['admin_user']='boss'; \$_SESSION['admin_role']='admin'; require 'api/context-drawer.php';");
$check(!empty($drCamp['ok']) && str_contains((string)($drCamp['title'] ?? ''), 'V2 增长战役')
    && str_contains(json_encode($drCamp, JSON_UNESCAPED_UNICODE), '全链路漏斗')
    && (string)($drCamp['full_url'] ?? '') === '/command?tab=campaigns',
    '上下文抽屉支持 campaign 全链路速览（漏斗/财务/诊断）并跳转 /command?tab=campaigns');

$drMfTask = $runPhp("\$_SERVER['HTTP_HOST']='nownexts.com'; \$_SERVER['REQUEST_METHOD']='GET'; \$_GET=['kind'=>'mflow_card','id'=>" . var_export($taskId, true) . "]; require 'admin/config.php'; \$_SESSION['admin_login']=true; \$_SESSION['admin_user']='boss'; \$_SESSION['admin_role']='admin'; require 'api/context-drawer.php';");
$check(!empty($drMfTask['ok']) && str_contains((string)($drMfTask['title'] ?? ''), 'V2 MFlow 选题任务'),
    '上下文抽屉 mflow_card 可直接打开 MFlow 内容任务');

$bind = $runPhp("\$_SERVER['HTTP_HOST']='nownexts.com'; \$_SERVER['REQUEST_METHOD']='POST'; \$_GET=['action'=>'bind_offer']; require 'admin/config.php'; \$_SESSION['admin_login']=true; \$_SESSION['admin_user']='boss'; \$_SESSION['admin_role']='admin'; \$_POST=['_csrf_token'=>csrf_token(),'slug'=>'v2-lp-demo','offer_slug'=>'v2-pro-offer','cta_label'=>'立即开通']; require 'api/context-drawer.php';");
$check(!empty($bind['ok']), '上下文抽屉支持跨模块零复制 bind_offer（直接将 Offer 挂上落地页）');

$mai = $runPhp("\$_SERVER['HTTP_HOST']='nownexts.com'; \$_SERVER['REQUEST_METHOD']='POST'; require 'admin/config.php'; \$_SESSION['admin_login']=true; \$_SESSION['admin_user']='boss'; \$_SESSION['admin_role']='admin'; \$_POST=['_csrf_token'=>csrf_token(),'task'=>'rewrite_title','text'=>'AI 营销自动化']; require 'api/micro-ai.php';");
$check(!empty($mai['ok']) && count((array)($mai['suggestions'] ?? [])) >= 3, '极轻行内微 AI（rewrite_title）秒级返回 3 条改写建议');

// 5. 全局 UI 接线校验
$cfgSrc = (string)file_get_contents(__DIR__ . '/../admin/config.php');
$stSrc  = (string)file_get_contents(__DIR__ . '/../admin/studio.php');
$check(str_contains($cfgSrc, 'ofOpenAgentConnect') && str_contains($cfgSrc, 'ofAgentConnectWrap') && str_contains($cfgSrc, '/api/palette-search.php'), 'admin/config.php 全局顶栏已接入「连接 Agent」抽屉与 ⌘K 实时对象搜索');
$check(str_contains($stSrc, 'MCP 赋能本地 Agent') && str_contains($stSrc, "ofOpenDrawer('flow'"), 'admin/studio.php 已展示线上×本地 Agent 协同条并支持 Flow/Decision 抽屉原位速览');

// 清理临时目录
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmpDir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
foreach ($it as $f) { $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname()); }
@rmdir($tmpDir);

echo "\nPassed: {$pass}, Failed: {$fail}\n";
exit($fail > 0 ? 1 : 0);
