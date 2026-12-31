<?php
/**
 * OpenFlow MCP Server — 让 AI 客户端（Claude/Codex 等）操作 CMS
 *
 * 支持两种传输：
 *   - stdio: php mcp-server.php  （AI 客户端通过子进程调用）
 *   - HTTP:  php mcp-server.php --http  (SSE 流式)
 *
 * MCP 协议：JSON-RPC 2.0
 *   initialize → tools/list → tools/call
 */

// CLI 模式
if (PHP_SAPI === 'cli') {
    $_SERVER['HTTP_HOST'] = 'mcp.local';
}

require_once __DIR__ . '/admin/config.php';
require_once __DIR__ . '/lib/MemberSystem.php';
require_once __DIR__ . '/lib/SentimentSystem.php';
require_once __DIR__ . '/lib/Database.php';
require_once __DIR__ . '/lib/SkillSystem.php';
require_once __DIR__ . '/lib/McpGuard.php';
require_once __DIR__ . '/lib/McpTools.php';   // 工具注册表（与开发者页同源）   // P0-01：逐工具鉴权 + 审计留痕
require_once __DIR__ . '/lib/PluginSystem.php';

PluginSystem::load_plugins();

// HTTP 模式：web 请求或显式 --http 参数
$httpMode = PHP_SAPI !== 'cli' || in_array('--http', $argv ?? []);

// ─── 工具定义（核心工具来自 lib/McpTools.php + 已启用插件动态注册的 MCP 工具）───
$tools = mcp_tools();
foreach (PluginSystem::mcp_tools() as $pTool) {
    $tools[] = [
        'name'        => (string)$pTool['name'],
        'description' => '[' . (string)$pTool['plugin'] . '] ' . (string)$pTool['desc'],
        'inputSchema' => is_array($pTool['schema'] ?? null) ? $pTool['schema'] : ['type' => 'object', 'properties' => []],
    ];
}

/**
 * MCP Prompts — 增长技能包:让 Claude / ChatGPT 等外部 Agent 用「模板 + 工具」
 * 直接执行增长任务,而不是只会查数据。每个 prompt 内嵌执行步骤与要求输出。
 */
function mcp_growth_prompts(): array {
    return [
        ['id' => 'weekly_growth_review', 'description' => '周增长复盘:拉数据 → 对比目标 → 找最大瓶颈 → 给下周一件事',
         'arguments' => ['instructions' => ['default' =>
"请用 OpenFlow 的 MCP 工具做一次周增长复盘:
1) 用 growth_goal_status 看目标进度;
2) 用 orders_revenue 和 growth_conversion_truth 看真实成交与来源;
3) 用 sentiment_topics 看本周用户在讨论什么;
4) 输出:三行结论(达标情况 / 最大瓶颈 / 下周最值得做的一件事),并列出你用到的工具与数字。"]]],
        ['id' => 'content_idea_from_trends', 'description' => '从热点与受众讨论里挑 3 个值得写的选题,并说明理由',
         'arguments' => ['instructions' => ['default' =>
"请基于本站数据提出本周内容选题:
1) 用 growth_ask_data 或 sentiment_topics 了解受众关心什么;
2) 挑 3 个与「{{topic_hint}}」相关、且能用本站数据支撑的选题;
3) 每个选题给出:标题、切入角度、为什么现在写、可引用的本站数据点。"]]],
        ['id' => 'lead_nurture_plan', 'description' => '为高意向线索制定 7 天培育计划(内容 + 触达节奏 + 成交动作)',
         'arguments' => ['instructions' => ['default' =>
"请为高意向线索设计 7 天培育计划:
1) 用 growth_conversion_truth 看已成交用户来自哪里、看了什么;
2) 输出 7 天计划:每天一条动作(发什么内容/什么渠道/什么时机);
3) 触达必须尊重频控,不设计轰炸式触达;
4) 标注哪些步骤可用本站自动化执行、哪些需要人工。"]]],
        ['id' => 'site_growth_audit', 'description' => '整站增长体检:流量 → 内容 → 转化 → 保留,四环各给一个改进项',
         'arguments' => ['instructions' => ['default' =>
"请对本站做增长体检,每一环用一个工具取数:
1) 流量:sentiment_scan 或 growth_ask_data 看访问与来源;
2) 内容:articles_list 看最近发布;
3) 转化:growth_conversion_truth 看成交真相;
4) 保留:growth_goal_status 看复购/订阅状态。
输出:四环各一条结论 + 一个本周可执行的改进项,不超过 200 字。"]]],
        ['id' => 'local_agent_canvas_build', 'description' => 'V2 本地强 Agent 剧本：把业务需求编排到能力画布、执行基础节点并固化为 Flow',
         'arguments' => ['instructions' => ['default' =>
"请作为我的本地增长 Agent 操作 OpenFlow：
1) 先调 canvas_plan_intent 把「{{goal}}」编排为后台真实能力节点链；
2) 对安全的草稿/建页/埋点节点调 canvas_execute_node 完成基础落盘；
3) 调 canvas_save_flow 保存为持久化 Flow；
4) 若涉及发邮件/发优惠券/公开发布，必须调 proposal_submit 提交到统一拍板台等我在 Web 确认，切勿直接越权发送。"]]],
        ['id' => 'local_agent_campaign_launch', 'description' => 'V2 本地强 Agent 剧本：从数据诊断到提交待拍板增长提案（人机协同闭环）',
         'arguments' => ['instructions' => ['default' =>
"请帮我筹备下一场增长战役：
1) 调 offers_list、campaigns_list 与 growth_conversion_truth 摸清当前在售 Offer 与真实转化；
2) 调 decisions_pending 确认目前无重复待审项；
3) 调 proposal_submit 提交 2-3 条具体可执行的营销提案进入 OpenFlow 统一拍板台，等我一键拍板真执行。"]]],
        ['id' => 'userloop_turn_loop', 'description' => 'UserLoop 增长 Loop 自转：读自动汇总洞察 → 快速建 Loop → 跑一轮 → 回验 → 有效放量',
         'arguments' => ['instructions' => ['default' =>
"请用 OpenFlow 的增长 Loop 能力帮我跑一轮闭环：
1) 调 userloop_insights 读取最新自动汇总的洞察（CDP 结论 / inFlow 分群 / 标签特征 / Loop 回验）；
2) 挑一条证据最扎实的洞察，调 userloop_create_loop 传 insight_id 并设 run_now=true（或自行传 audience + action）快速建 Loop 并跑第一轮；
3) 调 userloop_loops 查看每轮回验结果；有效就调 userloop_loop_action(action=scale) 用新流入人群放量，无效就换动作/人群再建一条；
4) 汇报：洞察依据、触达与转化数字、是否放量及下一步。触达必须尊重人群与频控，不设计轰炸式群发。"]]],
    ];
}

// ─── 工具执行 ───
function mcp_call(string $name, array $args): array {
    switch ($name) {
        case 'articles_list':
            $arts = get_articles();
            if (!empty($args['category'])) $arts = array_values(array_filter($arts, fn($a) => ($a['category'] ?? '') === $args['category']));
            if (!empty($args['status'])) $arts = array_values(array_filter($arts, fn($a) => ($a['status'] ?? '') === $args['status']));
            return ['content'=>[['type'=>'text','text'=>json_encode(array_slice($arts,0,20), JSON_UNESCAPED_UNICODE)]]];

        case 'article_get':
            $a = get_article($args['id'] ?? '');
            return ['content'=>[['type'=>'text','text'=>json_encode($a ?: ['error'=>'not found'], JSON_UNESCAPED_UNICODE)]]];

        case 'knowledge_search': {
            require_once __DIR__ . '/lib/KnowledgeSystem.php';
            $q = trim((string)($args['query'] ?? ''));
            $limit = max(1, min(10, (int)($args['limit'] ?? 5)));
            if ($q === '') {
                return ['content'=>[['type'=>'text','text'=>json_encode(['ok'=>false,'error'=>'query required'], JSON_UNESCAPED_UNICODE)]]];
            }
            $docs = function_exists('knowledge_search_semantic') ? knowledge_search_semantic($q, $limit) : knowledge_search($q, $limit);
            $out = [];
            foreach (is_array($docs) ? $docs : [] as $d) {
                if (!is_array($d)) continue;
                $out[] = [
                    'id'       => (string)($d['id'] ?? ''),
                    'title'    => (string)($d['title'] ?? ''),
                    'category' => (string)($d['category'] ?? ''),
                    'snippet'  => mb_substr(trim(strip_tags((string)($d['content'] ?? ''))), 0, 300),
                ];
            }
            return ['content'=>[['type'=>'text','text'=>json_encode(['ok'=>true,'query'=>$q,'results'=>$out], JSON_UNESCAPED_UNICODE)]]];
        }

        case 'article_create':
            $id = 'article_' . date('YmdHis') . '_' . substr(bin2hex(random_bytes(4)), 0, 8);
            $article = [
                'id'=>$id, 'title'=>$args['title'], 'slug'=>preg_replace('/[^a-z0-9\x{4e00}-\x{9fff}-]/u','-',$args['title']),
                'content'=>$args['content'], 'editor_mode'=>'richtext', 'category'=>$args['category'] ?? 'insight',
                'tags'=>[], 'cover'=>'', 'author'=>'AI Assistant', 'status'=>$args['status'] ?? 'draft',
                'seo_title'=>$args['title'], 'seo_desc'=>'', 'seo_keywords'=>'',
                'created_at'=>date('Y-m-d H:i:s'), 'updated_at'=>date('Y-m-d H:i:s'),
            ];
            $all = get_articles(); $all[] = $article; json_write(ARTICLES_DIR . '/index.json', $all);
            return ['content'=>[['type'=>'text','text'=>json_encode(['ok'=>true,'id'=>$id], JSON_UNESCAPED_UNICODE)]]];

        case 'article_publish':
            $a = get_article($args['id'] ?? '');
            if ($a) { $a['status']='published'; save_article($a['id'], $a); return ['content'=>[['type'=>'text','text'=>json_encode(['ok'=>true,'title'=>$a['title']], JSON_UNESCAPED_UNICODE)]]]; }
            return ['content'=>[['type'=>'text','text'=>json_encode(['error'=>'not found'])]]];

        case 'members_list':
            return ['content'=>[['type'=>'text','text'=>json_encode(json_read(DATA_DIR.'/members/index.json'), JSON_UNESCAPED_UNICODE)]]];

        case 'leads_count':
            return ['content'=>[['type'=>'text','text'=>json_encode(['total'=>count(json_read(DATA_DIR.'/submissions/index.json'))])]]];

        case 'orders_revenue':
            $orders = shop_all_orders();
            $paid = array_filter($orders, fn($o)=>($o['status']??'')==='paid');
            return ['content'=>[['type'=>'text','text'=>json_encode(['paid'=>count($paid),'revenue'=>round(array_sum(array_map(fn($o)=>(float)($o['amount']??0),$paid)),2)])]]];

        case 'search':
            $q = $args['q'] ?? ''; $results = [];
            foreach (get_articles() as $a) if (mb_strpos($a['title'] ?? '', $q) !== false) $results[] = ['type'=>'article','id'=>$a['id'],'title'=>$a['title']];
            foreach (json_read(DATA_DIR.'/courses/index.json') as $c) if (mb_strpos($c['title'] ?? '', $q) !== false) $results[] = ['type'=>'course','id'=>$c['id'],'title'=>$c['title']];
            return ['content'=>[['type'=>'text','text'=>json_encode($results, JSON_UNESCAPED_UNICODE)]]];

        case 'sentiment_scan':
            $r = sent_run_scan($args['topicId'] ?? '');
            return ['content'=>[['type'=>'text','text'=>json_encode($r, JSON_UNESCAPED_UNICODE)]]];

        case 'sentiment_topics':
            return ['content'=>[['type'=>'text','text'=>json_encode(sent_topics(), JSON_UNESCAPED_UNICODE)]]];

        case 'skills_list':
            $list = array_values(array_filter(skills_all(), fn($s) => ($s['status'] ?? '') === 'published'));
            if (!empty($args['type'])) $list = array_values(array_filter($list, fn($s) => $s['type'] === $args['type']));
            $out = array_map(fn($s) => ['id'=>$s['id'],'title'=>$s['title'],'type'=>$s['type'],'description'=>$s['description']], $list);
            return ['content'=>[['type'=>'text','text'=>json_encode($out, JSON_UNESCAPED_UNICODE)]]];

        case 'skill_execute':
            $r = skill_execute($args['id'] ?? '', $args['params'] ?? []);
            return ['content'=>[['type'=>'text','text'=>json_encode($r, JSON_UNESCAPED_UNICODE)]]];

        // 贡献三通第②腿：社区贡献物对外可被 Agent 调用
        case 'contributions_list':
            require_once __DIR__ . '/lib/ContributionPipeline.php';
            $out = contrib_mcp_list((int)($args['limit'] ?? 50));
            return ['content'=>[['type'=>'text','text'=>json_encode($out, JSON_UNESCAPED_UNICODE)]]];

        case 'contributions_recommend':
            require_once __DIR__ . '/lib/ContributionPipeline.php';
            $out = contrib_recommend((array)($args['interests'] ?? []), (int)($args['limit'] ?? 5));
            return ['content'=>[['type'=>'text','text'=>json_encode($out, JSON_UNESCAPED_UNICODE)]]];

        // ── 增长 OS 对外──
        case 'growth_next_best_action': {
            require_once __DIR__ . '/lib/CdpSync.php';
            require_once __DIR__ . '/lib/GrowthSignal.php';
            require_once __DIR__ . '/lib/GrowthGoal.php';
            require_once __DIR__ . '/lib/GrowthBrain.php';
            $rows = [];
            try { cdp_ensure_table(); $rows = Database::query("SELECT * FROM cdp_customers ORDER BY score DESC LIMIT 200"); }
            catch (\Throwable $e) { $rows = []; }
            $digest = growth_brain_digest(is_array($rows) ? $rows : [], growth_conversion_truth(),
                                          max(1, (int)($args['limit'] ?? 5)), growth_goal_current());
            $out = array_map(fn($r) => [
                'who' => $r['profile']['name'] ?? '', 'action' => $r['best']['action'] ?? '',
                'module' => $r['best']['module'] ?? '', 'reason' => $r['best']['reason'] ?? '',
                'priority' => $r['best']['priority'] ?? 0,
            ], $digest);
            return ['content'=>[['type'=>'text','text'=>json_encode($out, JSON_UNESCAPED_UNICODE)]]];
        }

        case 'growth_goal_status':
            require_once __DIR__ . '/lib/GrowthSignal.php';
            require_once __DIR__ . '/lib/GrowthGoal.php';
            return ['content'=>[['type'=>'text','text'=>json_encode(growth_goal_progress(), JSON_UNESCAPED_UNICODE)]]];

        case 'growth_conversion_truth':
            require_once __DIR__ . '/lib/GrowthSignal.php';
            return ['content'=>[['type'=>'text','text'=>json_encode(growth_conversion_truth(), JSON_UNESCAPED_UNICODE)]]];

        case 'growth_ask_data': {
            require_once __DIR__ . '/lib/CdpInsight.php';
            require_once __DIR__ . '/lib/GrowthSignal.php';
            require_once __DIR__ . '/lib/AskData.php';
            $r = askdata_answer((string)($args['question'] ?? ''));
            return ['content'=>[['type'=>'text','text'=>json_encode(
                ['ok'=>$r['ok'] ?? false, 'answer'=>$r['answer'] ?? ($r['error'] ?? '')], JSON_UNESCAPED_UNICODE)]]];
        }

        // ── 动作类工具（线B：让 agent 能"执行"而非只"查"，全部走 McpGuard write 登记） ──
        case 'flow_run':
            require_once __DIR__ . '/lib/FlowSystem.php';
            require_once __DIR__ . '/lib/AutomationSystem.php';
            $ev = (string)($args['event'] ?? '');
            $ctx = (array)($args['context'] ?? []);
            if ($ev === '') return ['content'=>[['type'=>'text','text'=>json_encode(['error'=>'event required'])]]];
            flow_handle($ev, $ctx);
            return ['content'=>[['type'=>'text','text'=>json_encode(['ok'=>true,'event'=>$ev], JSON_UNESCAPED_UNICODE)]]];

        case 'automation_run':
            require_once __DIR__ . '/lib/AutomationSystem.php';
            $flows = automation_get();
            $flow = null; foreach ($flows as $fl) if (($fl['trigger'] ?? '') === ($args['trigger'] ?? '')) { $flow = $fl; break; }
            if (!$flow) return ['content'=>[['type'=>'text','text'=>json_encode(['error'=>'no flow for trigger'])]]];
            automation_execute_flow($flow, (array)($args['context'] ?? []));
            return ['content'=>[['type'=>'text','text'=>json_encode(['ok'=>true,'flow'=>$flow['id'] ?? ''], JSON_UNESCAPED_UNICODE)]]];

        case 'cdp_add_tag':
            require_once __DIR__ . '/lib/CdpSystem.php';
            $uid = (string)($args['visitor_id'] ?? $args['uid'] ?? '');
            $tag = (string)($args['tag'] ?? '');
            if ($uid === '' || $tag === '') return ['content'=>[['type'=>'text','text'=>json_encode(['error'=>'visitor_id+tag required'])]]];
            $profiles = CdpSystem::allProfiles();
            if (isset($profiles[$uid])) { $profiles[$uid]['tags'][$tag] = ['type'=>'manual','by'=>'mcp-agent','at'=>date('Y-m-d H:i:s')]; CdpSystem::saveProfiles($profiles); }
            return ['content'=>[['type'=>'text','text'=>json_encode(['ok'=>true,'tagged'=>$uid])]]];

        case 'email_send':
            require_once __DIR__ . '/lib/AutomationSystem.php';
            $to = (string)($args['to'] ?? $args['email'] ?? '');
            $subject = (string)($args['subject'] ?? '');
            $content = (string)($args['content'] ?? '');
            if ($to === '') return ['content'=>[['type'=>'text','text'=>json_encode(['error'=>'email required'])]]];
            automation_send_email(['subject'=>$subject,'content'=>$content], ['addr'=>$to], 'mcp_email');
            return ['content'=>[['type'=>'text','text'=>json_encode(['ok'=>true,'to'=>$to])]]];

        case 'lead_create':
            require_once __DIR__ . '/lib/CrmSystem.php';
            $email = (string)($args['email'] ?? '');
            if ($email === '') return ['content'=>[['type'=>'text','text'=>json_encode(['error'=>'email required'])]]];
            $r = crm_ensure_lead($email, (string)($args['name'] ?? ''));
            return ['content'=>[['type'=>'text','text'=>json_encode(['ok'=>true,'lead'=>$email], JSON_UNESCAPED_UNICODE)]]];

        case 'objects_catalog':
            require_once __DIR__ . '/lib/UnifiedObjects.php';
            $out = ['catalog' => uo_catalog()];
            if (!isset($args['include_overview']) || !empty($args['include_overview'])) {
                $out['overview'] = uo_overview();
            }
            return ['content'=>[['type'=>'text','text'=>json_encode($out, JSON_UNESCAPED_UNICODE)]]];

        case 'objects_query':
            require_once __DIR__ . '/lib/UnifiedObjects.php';
            $out = uo_query((string)($args['type'] ?? ''), [
                'q'      => (string)($args['q'] ?? ''),
                'status' => (string)($args['status'] ?? ''),
                'person' => (string)($args['person'] ?? ''),
                'limit'  => (int)($args['limit'] ?? 50),
            ]);
            return ['content'=>[['type'=>'text','text'=>json_encode($out, JSON_UNESCAPED_UNICODE)]]];

        case 'person_360':
            require_once __DIR__ . '/lib/UnifiedObjects.php';
            $g = uo_person_graph((string)($args['id'] ?? ''));
            return ['content'=>[['type'=>'text','text'=>json_encode($g ?: ['ok' => false, 'error' => 'person_not_found'], JSON_UNESCAPED_UNICODE)]]];

        case 'goal_orchestrate':
            require_once __DIR__ . '/lib/GoalOrchestrator.php';
            $out = uo_orchestrate_goal((string)($args['goal'] ?? ''), [
                'keyword'             => (string)($args['keyword'] ?? ''),
                'target_revenue'      => $args['target_revenue'] ?? null,
                'product_slug'        => (string)($args['product_slug'] ?? ''),
                'course_slug'         => (string)($args['course_slug'] ?? ''),
                'materialize_actions' => !empty($args['materialize_actions']),
                'operator'            => 'mcp',
            ]);
            return ['content'=>[['type'=>'text','text'=>json_encode($out, JSON_UNESCAPED_UNICODE)]]];

        case 'seo_report_list':
            require_once __DIR__ . '/lib/SeoReportSystem.php';
            $list = seo_report_list((string)($args['period_type'] ?? ''), (int)($args['limit'] ?? 20));
            return ['content'=>[['type'=>'text','text'=>json_encode(['ok' => true, 'count' => count($list), 'items' => $list], JSON_UNESCAPED_UNICODE)]]];

        case 'seo_report_generate':
            require_once __DIR__ . '/lib/SeoReportSystem.php';
            $res = seo_report_generate((string)($args['period_type'] ?? 'weekly'), [
                'anchor_date'   => (string)($args['anchor_date'] ?? ''),
                'enqueue_decay' => !empty($args['enqueue_decay']),
            ]);
            return ['content'=>[['type'=>'text','text'=>json_encode($res, JSON_UNESCAPED_UNICODE)]]];

        case 'decisions_pending':
            require_once __DIR__ . '/lib/DecisionDesk.php';
            $inbox = dd_inbox(['kind' => (string)($args['kind'] ?? 'all'), 'limit' => (int)($args['limit'] ?? 30)]);
            return ['content'=>[['type'=>'text','text'=>json_encode($inbox, JSON_UNESCAPED_UNICODE)]]];

        case 'proposal_submit':
            require_once __DIR__ . '/lib/UserLoopNative.php';
            $targetEmail = strtolower(trim((string)($args['target_email'] ?? ($args['email'] ?? ''))));
            $propInput = [
                'canonical_id'  => $targetEmail !== '' ? $targetEmail : 'segment:mcp_agent',
                'stage'         => 'consideration',
                'action_type'   => trim((string)($args['action_type'] ?? 'issue_coupon')),
                'channel'       => 'email',
                'audience_size' => 1,
                'subject'       => trim((string)($args['subject'] ?? '本地 Agent 行动提案')),
                'body'          => trim((string)($args['body'] ?? '')),
                'coupon_code'   => strtoupper(trim((string)($args['coupon_code'] ?? ''))),
                'coupon_value'  => is_numeric($args['coupon_value'] ?? '') ? (float)$args['coupon_value'] : 15.0,
                'offer_slug'    => trim((string)($args['offer_slug'] ?? '')),
                'tag'           => trim((string)($args['tag'] ?? '')),
            ];
            if ($targetEmail !== '') {
                $propInput['target_email'] = $targetEmail;
                $propInput['addr'] = $targetEmail;
            }
            $sr = ul_decision_submit($propInput, ['local_hour' => 10, 'skip_frequency_cap' => true, 'force_approval' => true]);
            return ['content'=>[['type'=>'text','text'=>json_encode($sr, JSON_UNESCAPED_UNICODE)]]];

        case 'canvas_plan_intent':
            require_once __DIR__ . '/lib/IntentCanvas.php';
            $plan = ic_plan_from_intent((string)($args['intent'] ?? ''), (string)($args['scope'] ?? 'studio'));
            return ['content'=>[['type'=>'text','text'=>json_encode($plan, JSON_UNESCAPED_UNICODE)]]];

        case 'canvas_execute_node':
            require_once __DIR__ . '/lib/IntentCanvas.php';
            $ex = ic_execute_node((string)($args['node_id'] ?? ''), is_array($args['params'] ?? null) ? $args['params'] : [], 'mcp_agent');
            return ['content'=>[['type'=>'text','text'=>json_encode($ex, JSON_UNESCAPED_UNICODE)]]];

        case 'canvas_save_flow':
            require_once __DIR__ . '/lib/IntentCanvas.php';
            $sv = ic_save_as_flow($args, 'mcp_agent');
            return ['content'=>[['type'=>'text','text'=>json_encode($sv, JSON_UNESCAPED_UNICODE)]]];

        case 'offers_list':
            require_once __DIR__ . '/lib/OfferCampaignBackbone.php';
            $offers = of_offer_list([], (int)($args['limit'] ?? 50));
            return ['content'=>[['type'=>'text','text'=>json_encode(['ok' => true, 'count' => count($offers), 'items' => $offers], JSON_UNESCAPED_UNICODE)]]];

        case 'campaigns_list':
            require_once __DIR__ . '/lib/OfferCampaignBackbone.php';
            $camps = of_campaign_list([], (int)($args['limit'] ?? 50));
            return ['content'=>[['type'=>'text','text'=>json_encode(['ok' => true, 'count' => count($camps), 'items' => $camps], JSON_UNESCAPED_UNICODE)]]];

        case 'ecoflow_blueprint':
            require_once __DIR__ . '/lib/EcoFlowSystem.php';
            return ['content'=>[['type'=>'text','text'=>json_encode([
                'ok'        => true,
                'blueprint' => ecoflow_tips_slot_blueprint(),
                'showcases' => ecoflow_official_showcases(),
                'plugins'   => ecoflow_plugin_list([], 100),
            ], JSON_UNESCAPED_UNICODE)]]];

        case 'ecosystem_introspect':
            require_once __DIR__ . '/lib/AgentPluginBridge.php';
            return ['content'=>[['type'=>'text','text'=>json_encode(apb_introspect(), JSON_UNESCAPED_UNICODE)]]];

        case 'ecosystem_github_bootstrap':
            require_once __DIR__ . '/lib/AgentPluginBridge.php';
            $gb = apb_github_bootstrap_prompt((string)($args['github_url'] ?? ''), [
                'goal'      => (string)($args['goal'] ?? ''),
                'tips_area' => (string)($args['tips_area'] ?? ''),
                'slot'      => (string)($args['slot'] ?? ''),
                'license'   => (string)($args['license'] ?? ''),
            ]);
            return ['content'=>[['type'=>'text','text'=>json_encode($gb, JSON_UNESCAPED_UNICODE)]]];

        case 'ecosystem_evaluate':
            require_once __DIR__ . '/lib/EcoAdvisory.php';
            return ['content'=>[['type'=>'text','text'=>json_encode(eco_advisory_evaluate($args), JSON_UNESCAPED_UNICODE)]]];

        case 'ecosystem_install_local':
            require_once __DIR__ . '/lib/AgentPluginBridge.php';
            $inst = apb_install_local($args, 'mcp_agent');
            return ['content'=>[['type'=>'text','text'=>json_encode($inst, JSON_UNESCAPED_UNICODE)]]];

        // ── UserLoop 增长 Loop：洞察自动汇总 → 快速建 Loop → 跑一轮 → 回验反哺 → 放量 ──
        case 'userloop_insights': {
            require_once __DIR__ . '/lib/UserLoopInsights.php';
            $refresh = !empty($args['refresh']);
            if ($refresh) ulo_insights_refresh(true);
            $all = ulo_insights_all(true, !$refresh);
            $kind = trim((string)($args['kind'] ?? ''));
            if ($kind !== '' && $kind !== 'all') {
                $all = array_values(array_filter($all, static fn(array $i): bool => (string)($i['kind'] ?? '') === $kind));
            }
            $limit = max(1, min(50, (int)($args['limit'] ?? 20)));
            $store = ulo_store_read();
            $out = [
                'ok'         => true,
                'updated_at' => (int)$store['updated_at'] > 0 ? date('Y-m-d H:i:s', (int)$store['updated_at']) : '',
                'total'      => count($all),
                'insights'   => array_slice($all, 0, $limit),
                'next'       => '挑一条洞察，把它的 id 传给 userloop_create_loop 并设 run_now=true，即可快速建 Loop 并跑第一轮',
            ];
            return ['content'=>[['type'=>'text','text'=>json_encode($out, JSON_UNESCAPED_UNICODE)]]];
        }

        case 'userloop_loops': {
            require_once __DIR__ . '/lib/UserLoopInsights.php';
            require_once __DIR__ . '/lib/UserLoopEngine.php';
            $loopId = trim((string)($args['loop_id'] ?? ''));
            if ($loopId !== '') {
                $loop = ulo_loop_get($loopId);
                if (!$loop) return ['content'=>[['type'=>'text','text'=>json_encode(['ok'=>false,'error'=>'loop_not_found'], JSON_UNESCAPED_UNICODE)]]];
                $out = ['ok'=>true, 'loop'=>$loop, 'rounds'=>ulo_loop_rounds($loopId, 20), 'stats'=>ulo_loop_stats(), 'insights'=>array_slice(ulo_insights_all(true, false), 0, 5)];
            } else {
                $status = trim((string)($args['status'] ?? ''));
                $limit = max(1, min(50, (int)($args['limit'] ?? 20)));
                $loops = ulo_loop_list($status !== '' ? $status : null, $limit);
                foreach ($loops as &$lp) {
                    $lp['rounds'] = ulo_loop_rounds((string)$lp['id'], 5);
                }
                unset($lp);
                $out = ['ok'=>true, 'loops'=>$loops, 'stats'=>ulo_loop_stats()];
            }
            return ['content'=>[['type'=>'text','text'=>json_encode($out, JSON_UNESCAPED_UNICODE)]]];
        }

        case 'userloop_create_loop': {
            require_once __DIR__ . '/lib/UserLoopInsights.php';
            require_once __DIR__ . '/lib/UserLoopEngine.php';
            $insightId = trim((string)($args['insight_id'] ?? ''));
            $aud = $args['audience'] ?? null;
            if (is_string($aud) && trim($aud) !== '') $aud = ['type'=>'nl','query'=>trim($aud)];
            if (!is_array($aud) && trim((string)($args['audience_query'] ?? '')) !== '') {
                $aud = ['type'=>'nl','query'=>trim((string)$args['audience_query'])];
            }
            $created = ulo_loop_create([
                'insight_id'  => $insightId,
                'name'        => (string)($args['name'] ?? ''),
                'source'      => $insightId !== '' ? 'insight' : 'mcp',
                'audience'    => is_array($aud) ? $aud : [],
                'action'      => is_array($args['action'] ?? null) ? $args['action'] : [],
                'goal_event'  => (string)($args['goal_event'] ?? ''),
                'window_days' => (int)($args['window_days'] ?? 0),
                'auto_scale'  => !empty($args['auto_scale']),
                'max_rounds'  => (int)($args['max_rounds'] ?? 5),
                'holdout_pct' => (int)($args['holdout_pct'] ?? 0),
            ], 'mcp_agent');
            if (empty($created['ok'])) {
                return ['content'=>[['type'=>'text','text'=>json_encode(['ok'=>false,'error'=>(string)($created['error'] ?? 'create_failed')], JSON_UNESCAPED_UNICODE)]]];
            }
            $out = [
                'ok'               => true,
                'loop'             => $created['loop'] ?? null,
                'audience_preview' => (int)($created['audience_preview'] ?? 0),
            ];
            if (!empty($args['run_now']) && !empty($created['loop']['id'])) {
                $run = ulo_loop_run_round((string)$created['loop']['id'], ['operator'=>'mcp_agent']);
                $out['round']       = $run['round'] ?? null;
                $out['round_ok']    = !empty($run['ok']);
                $out['round_error'] = (string)($run['error'] ?? '');
                $out['message']     = (string)($run['message'] ?? '');
                $out['loop']        = $run['loop'] ?? ($created['loop'] ?? null);
            }
            return ['content'=>[['type'=>'text','text'=>json_encode($out, JSON_UNESCAPED_UNICODE)]]];
        }

        case 'userloop_loop_action': {
            require_once __DIR__ . '/lib/UserLoopInsights.php';
            require_once __DIR__ . '/lib/UserLoopEngine.php';
            $loopId = trim((string)($args['loop_id'] ?? ''));
            $act = trim((string)($args['action'] ?? ''));
            if ($loopId === '' || $act === '') {
                return ['content'=>[['type'=>'text','text'=>json_encode(['ok'=>false,'error'=>'loop_id+action required'], JSON_UNESCAPED_UNICODE)]]];
            }
            switch ($act) {
                case 'run':
                    $r = ulo_loop_run_round($loopId, ['operator'=>'mcp_agent']);
                    break;
                case 'scale':
                    $opts = ['operator'=>'mcp_agent'];
                    if (is_array($args['audience'] ?? null)) $opts['audience'] = $args['audience'];
                    $r = ulo_loop_scale($loopId, $opts);
                    break;
                case 'verify':
                    $rid = trim((string)($args['round_id'] ?? ''));
                    if ($rid !== '') {
                        $rd = ulo_loop_round($rid);
                        if (!$rd || (string)$rd['loop_id'] !== $loopId) {
                            $r = ['ok'=>false, 'error'=>'round_not_found'];
                        } else {
                            $r = ulo_loop_verify($rid, null, true);
                        }
                    } else {
                        $r = ulo_loop_verify_all($loopId, null, true);
                    }
                    break;
                case 'pause':
                case 'resume':
                case 'archive':
                    $st = $act === 'pause' ? 'paused' : ($act === 'resume' ? 'active' : 'archived');
                    $ok = ulo_loop_set_status($loopId, $st);
                    $r = ['ok'=>$ok, 'error'=>$ok ? '' : 'loop_not_found', 'loop'=>ulo_loop_get($loopId)];
                    break;
                default:
                    $r = ['ok'=>false, 'error'=>'unsupported_action'];
            }
            $out = ['ok'=>!empty($r['ok']), 'action'=>$act, 'result'=>$r, 'loop'=>ulo_loop_get($loopId)];
            return ['content'=>[['type'=>'text','text'=>json_encode($out, JSON_UNESCAPED_UNICODE)]]];
        }
    }
    // Platform v3：分发已启用插件通过 PluginSystem::register_mcp_tool() 注册的工具
    $pTools = PluginSystem::mcp_tools();
    if (isset($pTools[$name]) && is_callable($pTools[$name]['cb'] ?? null)) {
        $out = call_user_func($pTools[$name]['cb'], $args);
        return ['content' => [['type' => 'text', 'text' => json_encode($out, JSON_UNESCAPED_UNICODE)]]];
    }
    return ['content'=>[['type'=>'text','text'=>json_encode(['error'=>'unknown tool'])]]];
}

// ─── 协议处理 ───
function mcp_handle(array $msg): ?array {
    $method = $msg['method'] ?? '';
    $id = $msg['id'] ?? null;

    switch ($method) {
        case 'initialize':
            return ['jsonrpc'=>'2.0','id'=>$id,'result'=>[
                'protocolVersion'=>'2024-11-05',
                'capabilities'=>['tools'=>['listChanged'=>false], 'prompts'=>['listChanged'=>false]],
                'serverInfo'=>['name'=>'openflow-mcp','version'=>'1.1.0'],
            ]];

        case 'prompts/list':
            return ['jsonrpc'=>'2.0','id'=>$id,'result'=>['prompts'=>mcp_growth_prompts()]];

        case 'prompts/get': {
            $pname = (string)($msg['params']['name'] ?? '');
            $pargs = (array)($msg['params']['arguments'] ?? []);
            foreach (mcp_growth_prompts() as $p) {
                if (($p['id'] ?? '') === $pname) {
                    // 参数填空:把 {{arg}} 占位符替换成调用方给的值(未给则留空,由外部 Agent 自行补充)
                    $text = $p['arguments']['instructions']['default'] ?? '';
                    foreach ($pargs as $k => $v) $text = str_replace('{{' . $k . '}}', (string)$v, $text);
                    return ['jsonrpc'=>'2.0','id'=>$id,'result'=>['description'=>$p['description'],'messages'=>[
                        ['role'=>'user','content'=>['type'=>'text','text'=>$text]],
                    ]]];
                }
            }
            return ['jsonrpc'=>'2.0','id'=>$id,'error'=>['code'=>-32602,'message'=>'未知 prompt：'.$pname]];
        }

        case 'tools/list':
            global $tools, $MCP_CTX;
            // 核心工具按 McpGuard 权限过滤；已启用插件工具需具备 admin 权限才可见（fail-closed）
            $allowed = mcp_filter_tools($tools, $MCP_CTX ?? []);
            $ctxPerms = (array)(($MCP_CTX ?? [])['permissions'] ?? []);
            $isAdminCtx = in_array('admin', $ctxPerms, true) || (($MCP_CTX['transport'] ?? '') === 'stdio');
            if ($isAdminCtx) {
                $existingNames = array_column($allowed, 'name');
                foreach (PluginSystem::mcp_tools() as $pt) {
                    if (!in_array($pt['name'], $existingNames, true)) {
                        $allowed[] = [
                            'name'        => (string)$pt['name'],
                            'description' => '[' . (string)$pt['plugin'] . '] ' . (string)$pt['desc'],
                            'inputSchema' => is_array($pt['schema'] ?? null) ? $pt['schema'] : ['type' => 'object', 'properties' => []],
                        ];
                    }
                }
            }
            return ['jsonrpc'=>'2.0','id'=>$id,'result'=>['tools'=>$allowed]];

        case 'tools/call':
            global $MCP_CTX;
            $name = $msg['params']['name'] ?? '';
            $args = $msg['params']['arguments'] ?? [];
            $ctx  = $MCP_CTX ?? ['transport'=>'stdio','permissions'=>['admin'],'name'=>'本机 stdio','key_id'=>''];
            $t0   = microtime(true);

            $isPluginTool = isset(PluginSystem::mcp_tools()[$name]);
            // 未登记的工具按写操作从严处理，防止新增工具漏登记就等于放开
            if (!isset(mcp_tool_meta()[$name]) && !$isPluginTool) {
                mcp_audit($name, $args, $ctx, false, '未在工具注册表中登记', (microtime(true)-$t0)*1000);
                return ['jsonrpc'=>'2.0','id'=>$id,'error'=>['code'=>-32601,'message'=>'未知工具：'.$name]];
            }
            if ($isPluginTool) {
                $perms = (array)($ctx['permissions'] ?? []);
                if (!in_array('admin', $perms, true) && ($ctx['transport'] ?? '') !== 'stdio') {
                    mcp_audit($name, $args, $ctx, false, '插件 MCP 工具需要 admin 权限', (microtime(true)-$t0)*1000);
                    return ['jsonrpc'=>'2.0','id'=>$id,'error'=>['code'=>-32002,'message'=>'权限不足：插件工具需要 admin 权限']];
                }
            } elseif (!mcp_can($ctx, $name)) {
                mcp_audit($name, $args, $ctx, false, '权限不足（需要 '.mcp_tool_scope($name).'）', (microtime(true)-$t0)*1000);
                return ['jsonrpc'=>'2.0','id'=>$id,'error'=>['code'=>-32002,
                    'message'=>'权限不足：'.mcp_tool_label($name).' 需要 '.mcp_tool_scope($name).' 权限']];
            }

            // 让修订快照知道这一版是 Agent 改的（RevisionSystem 读这个全局）
            $GLOBALS['of_actor'] = ['name' => 'AI · ' . ($ctx['name'] ?: 'MCP'), 'source' => 'mcp'];
            try {
                $res = mcp_call($name, $args);
                mcp_audit($name, $args, $ctx, true, '', (microtime(true)-$t0)*1000);
                return ['jsonrpc'=>'2.0','id'=>$id,'result'=>$res];
            } catch (Throwable $e) {
                mcp_audit($name, $args, $ctx, false, '执行失败：'.$e->getMessage(), (microtime(true)-$t0)*1000);
                return ['jsonrpc'=>'2.0','id'=>$id,'error'=>['code'=>-32603,'message'=>'执行失败：'.$e->getMessage()]];
            }

        case 'ping':
            return ['jsonrpc'=>'2.0','id'=>$id,'result'=>[]];

        case 'notifications/initialized':
            return null; // 无响应

        default:
            return ['jsonrpc'=>'2.0','id'=>$id,'result'=>[]];
    }
}

// ─── 传输模式 ───
if ($httpMode) {
    // HTTP SSE 模式 — 需 API Key 鉴权（Authorization: Bearer <key> 或 X-Api-Key）
    header('Content-Type: text/event-stream');
    header('Cache-Control: no-cache');
    // 身份识别走 McpGuard：正式 Key 可按权限 / 到期 / IP 分权，旧的单一 Key 仍兼容
    $auth = mcp_identify('http');
    if (!$auth['ok']) {
        header('Content-Type: application/json');
        header('Access-Control-Allow-Origin: *');
        http_response_code(401);
        echo json_encode(['jsonrpc'=>'2.0','id'=>null,'error'=>['code'=>-32001,'message'=>$auth['error']]], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $MCP_CTX = $auth['ctx'];
    header('Access-Control-Allow-Origin: *');
    header('Access-Control-Allow-Headers: Authorization, X-Api-Key, Content-Type');
    $input = json_decode(file_get_contents('php://input'), true);
    if ($input) {
        $resp = mcp_handle($input);
        if ($resp) {
            echo 'data: ' . json_encode($resp) . "\n\n";
        }
    }
    exit;
}

// stdio 模式：读一行 JSON-RPC，回一行
if (PHP_SAPI === 'cli' && !$httpMode) {
    $MCP_CTX = mcp_identify('stdio')['ctx'];   // 本机子进程视同管理员，但调用同样留痕
    while (($line = fgets(STDIN)) !== false) {
        $line = trim($line);
        if ($line === '') continue;
        $msg = json_decode($line, true);
        if (!$msg) continue;
        $resp = mcp_handle($msg);
        if ($resp) {
            fwrite(STDOUT, json_encode($resp) . "\n");
            fflush(STDOUT);
        }
    }
}
