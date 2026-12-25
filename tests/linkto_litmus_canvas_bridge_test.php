<?php
declare(strict_types=1);
/**
 * 跨端大闭环契约测试：Litmus（本地思考画布）→ OpenFlow 增长画布（5 OS 节点 + 审批挂起续跑）
 * → LinkTo（审批单主干 + 今日简报 + 项目 + 知识库 + Agent）→ Litmus（经营周报与有效打法回流）
 */

$tmp = sys_get_temp_dir() . '/of_ll_canvas_' . bin2hex(random_bytes(4));
@mkdir($tmp . '/articles', 0777, true);
@mkdir($tmp . '/knowledge', 0777, true);
@mkdir($tmp . '/projects', 0777, true);
file_put_contents($tmp . '/plugins.json', json_encode([
    'enabled' => [
        'connector-linkto' => true,
        'connector-litmus' => true,
        'mflow-geo'        => true,
        'userloop-engine'  => true,
    ],
], JSON_UNESCAPED_UNICODE));

putenv('OF_DATA_DIR=' . $tmp);
putenv('OF_UPLOAD_DIR=' . $tmp . '/uploads');
$_SERVER['HTTP_HOST'] = 'nownexts.com';
$_SERVER['REQUEST_URI'] = '/command';
$_SESSION['admin_login'] = true;
$_SESSION['admin_user'] = 'boss';
$_SESSION['admin_role'] = 'admin';

require_once __DIR__ . '/../admin/config.php';
restore_exception_handler();
require_once __DIR__ . '/../lib/Database.php';
require_once __DIR__ . '/../lib/CanvasSystem.php';
require_once __DIR__ . '/../lib/OfferCampaignBackbone.php';
require_once __DIR__ . '/../lib/GrowthFlywheelLoop.php';
require_once __DIR__ . '/../lib/ActionExecutor.php';
require_once __DIR__ . '/../lib/DecisionDesk.php';
require_once __DIR__ . '/../lib/MFlowFactory.php';
require_once __DIR__ . '/../lib/PayFlowCommerce.php';

Database::reset($tmp . '/openflow.db');
pf_commerce_ensure();
of_backbone_ensure();
flywheel_ensure();
ae_ensure();
mflow_factory_ensure();
canvas_gate_ensure();
PluginSystem::load_plugins();

$pass = 0;
$fail = 0;
$assert = static function (bool $cond, string $msg) use (&$pass, &$fail): void {
    if ($cond) {
        $pass++;
        echo "  [PASS] {$msg}\n";
    } else {
        $fail++;
        echo "  [FAIL] {$msg}\n";
    }
};

echo "=== Cross-Terminal Super-Loop Test: Litmus <-> OpenFlow Canvas <-> LinkTo ===\n";

// ── 1. Litmus 本地思考画布一键发射 Offer 草案 + Campaign + Canvas 画布草案 ──
$lmOffer = litmus_push_note([
    'note_id'  => 'lm_offer_01',
    'title'    => '一人公司增长工具年卡',
    'content'  => '含全套模板、1v1 诊断与 VIP 圈子。',
    'intent'   => 'offer_draft',
    'category' => 'bundle',
    'price'    => 699,
]);
$assert(!empty($lmOffer['ok']) && !empty($lmOffer['offer_id']) && str_starts_with((string)$lmOffer['litmus_deep_link'], 'litmus://note/'), 'Litmus intent=offer_draft 自动创建 Offer 草案并返回 litmus:// 深链');

$lmCanvas = litmus_push_note([
    'note_id'        => 'lm_camp_01',
    'title'          => '春季高意向唤醒增长画布',
    'content'        => '命中高意向后先经 LinkTo 拍板，再发券并入池 MFlow 选题。',
    'intent'         => 'campaign_canvas',
    'target_revenue' => 20000,
    'nodes'          => [
        ['id' => 'n0', 'type' => 'trigger', 'trigger' => 'form_submit'],
        ['id' => 'n1', 'type' => 'approval_gate', 'title' => '确认是否向高意向客户发放 8 折券'],
        ['id' => 'n2', 'type' => 'issue_coupon', 'coupon_code' => 'LINKTO20', 'coupon_value' => 20],
        ['id' => 'n3', 'type' => 'mflow_enqueue', 'title' => '画布自动生成的案例复盘选题'],
        ['id' => 'n4', 'type' => 'partner_invite', 'commission_rate' => 0.25],
    ],
]);
$assert(!empty($lmCanvas['ok']) && !empty($lmCanvas['campaign_id']) && !empty($lmCanvas['canvas_id']), 'Litmus intent=campaign_canvas 一键生成 Campaign 战役与 Canvas 画布草案');

$savedFlow = null;
foreach (canvas_get() as $fl) {
    if (($fl['id'] ?? '') === $lmCanvas['canvas_id']) { $savedFlow = $fl; break; }
}
$assert($savedFlow !== null && empty($savedFlow['enabled']) && count($savedFlow['nodes']) === 5, 'Litmus 发射的画布默认为安全草稿态 (enabled=false) 且含 5 个节点');

// ── 2. 画布执行命中 approval_gate 挂起 → 推送至统一拍板台 & LinkTo → LinkTo 远程批准 → 画布断点续跑 ──
canvas_execute($savedFlow, ['email' => 'vip_lead@example.com', 'campaign_id' => (string)$lmCanvas['campaign_id']]);

$couponBefore = Database::query("SELECT * FROM pf_coupons WHERE code = 'LINKTO20'");
$assert(empty($couponBefore), '命中 approval_gate 时画布安全挂起，尚未提前发券');

$ddGates = dd_inbox(['kind' => 'canvas_gate']);
$assert((int)($ddGates['counts']['canvas_gate'] ?? 0) === 1, '挂起的画布审批闸门自动进入统一拍板台 (canvas_gate=1)');

$ltQueue = json_read(linkto_queue_file());
$gateNotice = null;
foreach ($ltQueue as $n) {
    if (($n['target_type'] ?? '') === 'canvas_gate') { $gateNotice = $n; break; }
}
$assert($gateNotice !== null, 'EventBus canvas.gate.waiting 自动向 LinkTo 推送画布挂起审批卡');

// 老板在手机/桌面 LinkTo 远程点「批准」
$ltAct = linkto_handle_action((string)$gateNotice['id'], 'approve_decision', 'LinkTo-macOS', '同意放行发券');
$assert(!empty($ltAct['ok']) && ($ltAct['decision_result']['status'] ?? '') === 'resumed', 'LinkTo 远程批准经 DecisionDesk 单主干唤醒画布断点续跑');

$couponAfter = Database::query("SELECT * FROM pf_coupons WHERE code = 'LINKTO20' LIMIT 1");
$assert(!empty($couponAfter) && (float)$couponAfter[0]['value'] === 20.0, '画布续跑后真实签发 LINKTO20 优惠券到 pf_coupons');

$mfCanvasTasks = Database::query("SELECT * FROM mf_tasks WHERE source = 'canvas'");
$assert(!empty($mfCanvasTasks), '画布续跑后 mflow_enqueue 节点真实写入 MFlow 统一选题池');

$pinvCanvas = Database::query("SELECT * FROM of_partner_invites WHERE email = 'vip_lead@example.com'");
$assert(!empty($pinvCanvas) && abs((float)$pinvCanvas[0]['commission_rate'] - 0.25) < 0.001, '画布续跑后 partner_invite 节点生成 25% 佣金裂变邀请');

// ── 3. LinkTo 4 大深度协同模块：今日简报 / 项目 / 知识库 / Agent ──
$ofActive = of_offer_save(['slug' => 'lt-demo-offer', 'title' => 'LinkTo 联调权益包', 'category' => 'digital', 'price' => 500.0]);
$ordPaid = of_offer_checkout_order('lt-demo-offer', 'vip_lead@example.com', ['coupon_code' => 'LINKTO20', 'auto_paid' => true]);
ae_verify_due(); // 核验 LINKTO20 核销 → verified_win + 触发 LinkTo 战果回执卡

$ltAfterOutcome = json_read(linkto_queue_file());
$hasOutcomeCard = false;
foreach ($ltAfterOutcome as $n) {
    if (($n['kind'] ?? '') === 'outcome' && str_contains((string)($n['title'] ?? ''), '拍板战果回执')) { $hasOutcomeCard = true; break; }
}
$assert($hasOutcomeCard, 'LINKTO20 用券成交后自动核验 verified_win 并向 LinkTo 推送战果回执卡');

flywheel_generate_weekly_review();
$briefing = linkto_daily_briefing();
$assert(($briefing['schema'] ?? '') === 'linkto.briefing.v1' && (float)($briefing['action_roi_7d']['attributed_revenue'] ?? 0) >= 400.0 && !empty($briefing['weekly_review']), 'LinkTo 今日简报完整聚合今日主线、待拍板数、周报与 7 天归因营收 ¥400+');

$projSync = linkto_project_sync_task(['project_id' => 'lt_q1', 'project_name' => 'LinkTo 增长项目', 'title' => '完成 Q1 落地页上线检查', 'priority' => 'high'], 'LinkTo-iOS');
$projOver = linkto_projects_overview();
$assert(!empty($projSync['ok']) && count($projOver['campaigns']) >= 1 && count($projOver['team_projects']) >= 1, 'LinkTo 项目协同双向打通 Campaign 战役与 Teams+ 协作任务');

$kbPush = linkto_knowledge_push(['title' => 'LinkTo 客户成交话术 SOP', 'content' => '先诊断痛点再匹配 Offer 组合包。', 'tags' => ['SOP']], 'LinkTo-macOS');
$kbQuery = linkto_knowledge_query('');
$kbKinds = array_unique(array_column((array)$kbQuery['items'], 'kind'));
$assert(!empty($kbPush['ok']) && in_array('knowledge', $kbKinds, true) && in_array('verified_playbook', $kbKinds, true), 'LinkTo 知识库双向打通 OpenFlow 知识库与已验证有效打法 Playbook');

$agents = linkto_agents_catalog();
$disp = linkto_agent_dispatch(['goal' => '通过数字工具包冲刺 3 万元营收', 'offer_slug' => 'lt-demo-offer'], 'LinkTo-Agent');
$assert(!empty($agents['canvas_flows']) && !empty($agents['mcp_tools']) && !empty($disp['ok']) && !empty($disp['materialized']['campaign_id']), 'LinkTo Agent 桥接可读取画布/MCP 目录并一句话调度安全落盘战役');

// ── 4. OpenFlow → Litmus v2 双向回流：周报 + 已验证打法沉淀回本地知识库 ──
$pull = litmus_pull_bundle();
$pullKinds = array_unique(array_column((array)$pull['items'], 'kind'));
$assert(($pull['schema'] ?? '') === 'litmus.sync.v2' && in_array('weekly_review', $pullKinds, true) && in_array('verified_playbook', $pullKinds, true), 'Litmus v2 拉取包自动回流每周经营复盘单与已验证有效打法 Playbook');

// 清理临时目录
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmp, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
foreach ($it as $f) { $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname()); }
@rmdir($tmp);

echo "\nPassed: {$pass}, Failed: {$fail}\n";
exit($fail > 0 ? 1 : 0);
