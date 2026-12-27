<?php
declare(strict_types=1);
/**
 * GoalOrchestrator —— 基于九类统一业务对象的跨产品 AI 目标编排器（P3）
 *
 * 用户提出一个业务目标（例如：「把最近关注 AI 出海的潜在客户，转化为下个月训练营的付费学员，目标营收 10 万元」），
 * 系统自动读取九类统一对象的真实上下文，按 TIPS 闭环组织跨家族产品的可执行步骤：
 *   Insight (inFlow) → Asset (MFlow) → Page (WebsFlow) → Person/Journey (UserLoop)
 *   → Approval Action (LinkTo / 审批门) → Order (PayFlow) → Entitlement (LearnFlow) → Verify
 *
 * 安全护栏：
 *   - 默认 dry_run=true（只生成带真实对象上下文的计划，不写业务库）；
 *   - 显式 materialize_actions=true 时，仅写入待审批 Action 提案与选题草稿，绝不绕过人工审批擅自群发、发布或扣款。
 */

require_once __DIR__ . '/UnifiedObjects.php';

if (!function_exists('uo_orchestrate_goal')) {

    function uo_goal_plans_file(): string {
        return DATA_DIR . '/agents/goal-plans.json';
    }

    /**
     * 从自然语言目标中解析营收数字（支持「10 万」「100000」「¥5000」等）
     */
    function uo_parse_target_revenue(string $goalText, array $opts = []): float {
        if (isset($opts['target_revenue']) && (float)$opts['target_revenue'] > 0) {
            return round((float)$opts['target_revenue'], 2);
        }
        if (preg_match('/(\d+(?:\.\d+)?)\s*万/u', $goalText, $m)) {
            return round((float)$m[1] * 10000, 2);
        }
        if (preg_match('/[¥￥]\s*(\d+(?:\.\d+)?)/u', $goalText, $m)) {
            return round((float)$m[1], 2);
        }
        if (preg_match('/营收[^\d]{0,6}(\d+(?:\.\d+)?)/u', $goalText, $m)) {
            return round((float)$m[1], 2);
        }
        return 0.0;
    }

    /**
     * 按业务目标编排跨 TIPS 家族能力的统一对象执行计划
     *
     * @param array<string,mixed> $opts keyword, target_revenue, product_slug, course_slug, materialize_actions(bool=false), operator(string)
     * @return array<string,mixed>
     */
    function uo_orchestrate_goal(string $goalText, array $opts = []): array {
        $goalText = trim($goalText);
        if ($goalText === '') {
            return ['ok' => false, 'error' => '请提供明确的业务目标描述'];
        }

        $keyword = trim((string)($opts['keyword'] ?? ''));
        $productSlug = trim((string)($opts['product_slug'] ?? ''));
        $courseSlug = trim((string)($opts['course_slug'] ?? $productSlug));
        $targetRevenue = uo_parse_target_revenue($goalText, $opts);
        $materialize = !empty($opts['materialize_actions']);
        $operator = trim((string)($opts['operator'] ?? 'ai_orchestrator')) ?: 'ai_orchestrator';

        // 读取九类统一对象的真实上下文
        $overview = uo_overview();
        $insights = uo_query('Insight', ['q' => $keyword, 'limit' => 5])['items'] ?? [];
        $assets = uo_query('Asset', ['q' => $keyword, 'limit' => 5])['items'] ?? [];
        $pages = uo_query('Page', ['q' => $keyword, 'limit' => 5])['items'] ?? [];
        $persons = uo_query('Person', ['q' => $keyword, 'limit' => 10])['items'] ?? [];
        $orders = uo_query('Order', ['status' => 'paid', 'limit' => 20])['items'] ?? [];
        $entitlements = uo_query('Entitlement', ['status' => 'active', 'limit' => 20])['items'] ?? [];
        $pendingActions = uo_query('Action', ['status' => 'pending_approval', 'limit' => 10])['items'] ?? [];

        $currentPaidRev = 0.0;
        foreach ($orders as $o) $currentPaidRev += (float)($o['data']['amount'] ?? 0);
        $currentPaidRev = round($currentPaidRev, 2);

        $planId = 'plan_' . substr(hash('sha256', $goalText . '|' . date('Y-m-d')), 0, 12);
        $nowIso = gmdate('Y-m-d\TH:i:s\Z');

        $steps = [
            [
                'step'        => 1,
                'phase'       => 'Insight',
                'object_type' => 'Insight',
                'capability'  => 'inFlow',
                'tool'        => 'mcp:inflow_list_insights',
                'risk'        => 'safe',
                'auto'        => true,
                'action'      => '盘点近期相关市场趋势与高优情报，提炼核心痛点与卖点',
                'context'     => ['matched_insights' => count($insights), 'total_insights' => (int)($overview['objects']['Insight']['total'] ?? 0)],
                'admin_url'   => '/content-hub?tab=seo&sub=feed',
            ],
            [
                'step'        => 2,
                'phase'       => 'Touch',
                'object_type' => 'Asset',
                'capability'  => 'MFlow',
                'tool'        => 'mcp:mflow_create_task',
                'risk'        => 'safe',
                'auto'        => true,
                'action'      => '基于洞察生成招生/转化专题内容任务与多渠道个性化变体（公众号/小红书/Newsletter）',
                'context'     => ['existing_assets' => count($assets), 'total_assets' => (int)($overview['objects']['Asset']['total'] ?? 0)],
                'admin_url'   => '/content-hub?tab=mflow',
            ],
            [
                'step'        => 3,
                'phase'       => 'Touch',
                'object_type' => 'Page',
                'capability'  => 'WebsFlow',
                'tool'        => 'mcp:websflow_delivery_pack',
                'risk'        => 'safe',
                'auto'        => true,
                'action'      => '构建或复用高转化落地页与 A/B 实验版本，绑定 UTM 与表单留资归因',
                'context'     => ['matched_pages' => count($pages), 'total_pages' => (int)($overview['objects']['Page']['total'] ?? 0)],
                'admin_url'   => '/landing-pages',
            ],
            [
                'step'        => 4,
                'phase'       => 'Personalize',
                'object_type' => 'Person',
                'capability'  => 'UserLoop',
                'tool'        => 'objects_query',
                'risk'        => 'safe',
                'auto'        => true,
                'action'      => '从统一 Person 图谱筛选高意向潜在客户并建立可验证转化 Loop（goal_event=order.paid）',
                'context'     => ['matched_persons' => count($persons), 'total_persons' => (int)($overview['objects']['Person']['total'] ?? 0)],
                'admin_url'   => '/automation?tab=journey',
            ],
            [
                'step'        => 5,
                'phase'       => 'Personalize',
                'object_type' => 'Action',
                'capability'  => 'LinkTo / 审批门',
                'tool'        => 'mcp:userloop_submit_decision',
                'risk'        => 'approval_required',
                'auto'        => false,
                'action'      => '将待发布内容与定向触达方案提交人工审批（批准后方可执行外发）',
                'context'     => ['pending_approvals' => count($pendingActions)],
                'admin_url'   => '/automation?tab=approvals',
            ],
            [
                'step'        => 6,
                'phase'       => 'Sales',
                'object_type' => 'Order',
                'capability'  => 'PayFlow',
                'tool'        => 'mcp:payflow_readiness_check',
                'risk'        => 'safe',
                'auto'        => true,
                'action'      => '核验商户收款通道就绪度、优惠券策略与实时营收追踪' . ($targetRevenue > 0 ? ('（目标营收 ¥' . number_format($targetRevenue, 0) . '）') : ''),
                'context'     => ['recent_paid_revenue' => $currentPaidRev, 'target_revenue' => $targetRevenue, 'product_slug' => $productSlug],
                'admin_url'   => '/commerce?tab=finance',
            ],
            [
                'step'        => 7,
                'phase'       => 'Sales',
                'object_type' => 'Entitlement',
                'capability'  => 'LearnFlow',
                'tool'        => 'mcp:learnflow_health_check',
                'risk'        => 'safe',
                'auto'        => true,
                'action'      => '确认 PayFlow 成交后按 SKU 自动开课、发放 License 并追踪学员结业与停滞风险',
                'context'     => ['active_entitlements' => count($entitlements), 'course_slug' => $courseSlug],
                'admin_url'   => '/manage-courses?tab=enrollments',
            ],
            [
                'step'        => 8,
                'phase'       => 'Verify',
                'object_type' => 'Campaign',
                'capability'  => 'OpenFlow + UserLoop + inFlow',
                'tool'        => 'mcp:payflow_finance_dashboard',
                'risk'        => 'safe',
                'auto'        => true,
                'action'      => '按真实净收入（扣除退款与佣金）核算活动 ROI 并驱动下一轮策略迭代',
                'context'     => ['total_campaigns' => (int)($overview['objects']['Campaign']['total'] ?? 0)],
                'admin_url'   => '/commerce?tab=finance',
            ],
        ];

        $materialized = ['mflow_task_id' => '', 'approval_decision_id' => '', 'campaign_id' => ''];
        if ($materialize) {
            // 1. 仅写入安全选题草稿（stage=queued，绝不自动发布）
            if (is_file(__DIR__ . '/MFlowFactory.php')) {
                try {
                    require_once __DIR__ . '/MFlowFactory.php';
                    if (function_exists('mflow_task_upsert')) {
                        $tRes = mflow_task_upsert([
                            'title'     => '[目标编排] ' . mb_substr($goalText, 0, 60),
                            'stage'     => 'queued',
                            'priority'  => 'high',
                            'source'    => 'goal_orchestrator',
                            'source_id' => $planId,
                            'excerpt'   => $goalText,
                        ]);
                        if (!empty($tRes['ok'])) {
                            $materialized['mflow_task_id'] = (string)($tRes['task']['id'] ?? ($tRes['id'] ?? ''));
                        }
                    }
                } catch (\Throwable $e) {}
            }

            // 2. 落盘真实 Campaign 战役脊梁，自动绑定选题与匹配 Offer（Step 1）
            if (is_file(__DIR__ . '/OfferCampaignBackbone.php')) {
                try {
                    require_once __DIR__ . '/OfferCampaignBackbone.php';
                    $bindOffers = [];
                    foreach (array_filter([$productSlug, $courseSlug]) as $candSlug) {
                        $of = of_offer_get($candSlug);
                        if ($of) $bindOffers[] = (string)$of['id'];
                    }
                    $cRes = of_campaign_save([
                        'slug'           => 'camp-' . $planId,
                        'title'          => mb_substr($goalText, 0, 48),
                        'goal_text'      => $goalText,
                        'status'         => 'active',
                        'offer_ids'      => array_values(array_unique($bindOffers)),
                        'mflow_task_ids' => $materialized['mflow_task_id'] !== '' ? [$materialized['mflow_task_id']] : [],
                        'segment_query'  => $keyword,
                        'target_revenue' => $targetRevenue,
                        'owner'          => $operator,
                    ]);
                    if (!empty($cRes['ok'])) {
                        $materialized['campaign_id'] = (string)($cRes['campaign']['id'] ?? '');
                    }
                } catch (\Throwable $e) {}
            }

            // 2. 写入待人工审批的 Action 提案（走 UserLoop 审批门，绝不擅自外发）
            if (is_file(__DIR__ . '/UserLoopNative.php')) {
                try {
                    require_once __DIR__ . '/UserLoopNative.php';
                    if (function_exists('ul_decision_submit')) {
                        $dRes = ul_decision_submit([
                            'canonical_id'  => $persons[0]['person_ref'] ?? 'segment:target',
                            'stage'         => 'consideration',
                            'action_type'   => 'campaign_outreach',
                            'channel'       => 'email',
                            'audience_size' => max(10, count($persons)),
                            'subject'       => '[待审批] 目标编排触达方案：' . mb_substr($goalText, 0, 48),
                            'body'          => $goalText,
                        ], ['local_hour' => 10, 'skip_frequency_cap' => true]);
                        if (!empty($dRes['ok'])) {
                            $materialized['approval_decision_id'] = (string)($dRes['decision_id'] ?? ($dRes['decision']['id'] ?? ($dRes['id'] ?? '')));
                        }
                    }
                } catch (\Throwable $e) {}
            }
        }

        $plan = [
            'ok'                   => true,
            'plan_id'              => $planId,
            'goal'                 => $goalText,
            'target_revenue'       => $targetRevenue,
            'mode'                 => $materialize ? 'materialized_with_approval_gate' : 'dry_run',
            'created_at'           => $nowIso,
            'operator'             => $operator,
            'objects_snapshot'     => $overview['objects'],
            'steps'                => $steps,
            'human_approval_steps' => array_values(array_map(
                static fn(array $s) => $s['step'],
                array_filter($steps, static fn(array $s) => empty($s['auto']))
            )),
            'materialized'         => $materialized,
        ];

        if ($materialize && defined('DATA_DIR') && function_exists('json_read') && function_exists('json_write')) {
            $file = uo_goal_plans_file();
            @mkdir(dirname($file), 0755, true);
            $hist = json_read($file);
            if (!is_array($hist)) $hist = [];
            array_unshift($hist, [
                'plan_id'              => $planId,
                'goal'                 => $goalText,
                'target_revenue'       => $targetRevenue,
                'created_at'           => $nowIso,
                'operator'             => $operator,
                'materialized'         => $materialized,
                'steps_count'          => count($steps),
            ]);
            json_write($file, array_slice($hist, 0, 50));
        }

        return $plan;
    }
}
