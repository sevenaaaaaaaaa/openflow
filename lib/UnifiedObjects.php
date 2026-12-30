<?php
declare(strict_types=1);
/**
 * UnifiedObjects —— 九类统一业务对象注册表与只读查询/关联图谱（P3）
 *
 * 严格遵循「复用现有权威存储，不新建冗余业务表」原则：
 *   1. Person      — 统一用户/访客/会员/学员/客户（CDP + CRM + Member + PayFlow + LearnFlow）
 *   2. Asset       — 文章/素材/下载/知识/MFlow 生产任务
 *   3. Campaign    — 增长目标/投放活动/MFlow 多渠道分发计划
 *   4. Page        — WebsFlow 落地页/聚合页/实验版本
 *   5. Journey     — UserLoop 8 阶段/Loop 态机/营销自动化流
 *   6. Order       — PayFlow 订单（权威主源）+ 历史商城去重投影 + 异常核账单
 *   7. Entitlement — PayFlow 权益/统一订阅/虚拟货 License/LearnFlow 学籍与证书
 *   8. Insight     — InsightStore 外部情报/内部数据洞察/14 天验证队列
 *   9. Action      — AI 决策提案（ul_ai_decisions）/Agent 运行记录/今日主线行动项
 *
 * 所有 AI 岗位、MCP 工具、自动化画布和今日主线围绕同一套对象信封工作。
 */

if (!function_exists('uo_catalog')) {

    /**
     * 九类统一业务对象的权威写主、存储真源、主键与引用关系（机读契约）
     *
     * @return array<string,array<string,mixed>>
     */
    function uo_catalog(): array {
        return [
            'Person' => [
                'label'       => '人（用户/访客/会员/学员/客户）',
                'owner'       => 'CdpProfileStore + MemberSystem + CrmSystem',
                'storage'     => ['cdp_profiles', 'members', 'data/crm/leads.json', 'pf_entitlements', 'lf_enrollments'],
                'primary_key' => 'email (fallback: member_id / visitor_id)',
                'refs'        => ['Order', 'Entitlement', 'Journey', 'Action'],
                'admin_url'   => '/person',
            ],
            'Asset' => [
                'label'       => '资产（文章/素材/视频/知识/内容任务）',
                'owner'       => 'ArticleSystem + MFlowFactory',
                'storage'     => ['data/articles/index.json', 'mf_tasks', 'data/downloads/index.json'],
                'primary_key' => 'id',
                'refs'        => ['Campaign', 'Page', 'Insight'],
                'admin_url'   => '/content-hub',
            ],
            'Campaign' => [
                'label'       => '增长活动（目标/渠道分发/投放活动）',
                'owner'       => 'GrowthGoal + MFlowFactory(distributions) + AdCampaign',
                'storage'     => ['data/growth_goal.json', 'mf_distributions', 'data/campaigns.json'],
                'primary_key' => 'id',
                'refs'        => ['Asset', 'Page', 'Order'],
                'admin_url'   => '/campaigns',
            ],
            'Page' => [
                'label'       => '页面与落地页（魔块 WebsFlow / 聚合页 / 实验版）',
                'owner'       => 'WebsFlowStudio + LandingPages',
                'storage'     => ['wf_pages', 'data/landing-pages.json'],
                'primary_key' => 'slug / id',
                'refs'        => ['Campaign', 'Asset', 'Person'],
                'admin_url'   => '/landing-pages',
            ],
            'Journey' => [
                'label'       => '旅程与自动化（UserLoop Loop 态机 / 规则流）',
                'owner'       => 'UserLoopNative + AutomationSystem',
                'storage'     => ['ul_loops', 'ul_stage_transitions', 'data/automation.json'],
                'primary_key' => 'id',
                'refs'        => ['Person', 'Action'],
                'admin_url'   => '/automation',
            ],
            'Order' => [
                'label'       => '交易订单（收款/退款/佣金/异常核账）',
                'owner'       => 'PayFlowCommerce + PayFlowFinance + PayFlowExceptions',
                'storage'     => ['pf_orders', 'pf_commissions', 'pf_exception_cases', 'orders (deduped)'],
                'primary_key' => 'order_no',
                'refs'        => ['Person', 'Entitlement', 'Campaign'],
                'admin_url'   => '/commerce?tab=orders',
            ],
            'Entitlement' => [
                'label'       => '权益与学籍（会员/统一订阅/License/课程学籍）',
                'owner'       => 'PayFlowCommerce + PayFlowUnifiedSub + LearnFlowAcademy',
                'storage'     => ['pf_entitlements', 'pf_subscriptions', 'pf_deliveries', 'lf_enrollments'],
                'primary_key' => 'id / email+product',
                'refs'        => ['Person', 'Order'],
                'admin_url'   => '/commerce?tab=subscriptions',
            ],
            'Insight' => [
                'label'       => '洞察与情报（外部情报/内部数据/14 天验证）',
                'owner'       => 'InsightStore + InFlowWorkspace',
                'storage'     => ['insights', 'data/plugins/insight-flow/verifications.json'],
                'primary_key' => 'id',
                'refs'        => ['Asset', 'Action', 'Campaign'],
                'admin_url'   => '/insights',
            ],
            'Action' => [
                'label'       => 'AI 行动（提案/审批/执行/效果验证）',
                'owner'       => 'UserLoopNative(ul_ai_decisions) + AgentRuntime + Mainline',
                'storage'     => ['ul_ai_decisions', 'data/agents/runs.json', 'data/mainline/events.json'],
                'primary_key' => 'id',
                'refs'        => ['Person', 'Insight', 'Journey'],
                'admin_url'   => '/automation?tab=approvals',
            ],
        ];
    }

    function uo_has_table(string $table): bool {
        if (!class_exists('Database')) return false;
        try {
            return (bool)Database::query("SELECT 1 FROM sqlite_master WHERE type='table' AND name = ? LIMIT 1", [$table]);
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * 标准化对象信封构造器
     *
     * @param array<string,mixed> $data
     * @return array<string,mixed>
     */
    function uo_envelope(
        string $type,
        string $id,
        string $title,
        string $status,
        string $owner,
        string $personRef = '',
        string $updatedAt = '',
        string $url = '',
        array $data = []
    ): array {
        return [
            'object_type' => $type,
            'id'          => $id,
            'title'       => $title,
            'status'      => $status,
            'owner'       => $owner,
            'person_ref'  => $personRef,
            'updated_at'  => $updatedAt,
            'url'         => $url,
            'data'        => $data,
        ];
    }

    /**
     * 按对象类型统一查询九类业务对象
     *
     * @param array<string,mixed> $filters q(string), status(string), person(string), limit(int=50)
     * @return array{ok:bool,object_type:string,owner?:string,count?:int,items?:list<array<string,mixed>>,error?:string}
     */
    function uo_query(string $type, array $filters = []): array {
        $catalog = uo_catalog();
        $canonical = '';
        foreach (array_keys($catalog) as $k) {
            if (strcasecmp($k, trim($type)) === 0) { $canonical = $k; break; }
        }
        if ($canonical === '') {
            return ['ok' => false, 'object_type' => $type, 'error' => 'unknown_object_type'];
        }

        $q = mb_strtolower(trim((string)($filters['q'] ?? '')));
        $status = trim((string)($filters['status'] ?? ''));
        $person = mb_strtolower(trim((string)($filters['person'] ?? ($filters['email'] ?? ''))));
        $limit = max(1, min(200, (int)($filters['limit'] ?? 50)));
        $items = [];

        switch ($canonical) {
            case 'Person':
                $seen = [];
                $addPerson = static function (string $key, string $name, string $email, string $status, string $src, string $at, array $extra = []) use (&$items, &$seen): void {
                    $k = $email !== '' ? strtolower($email) : $key;
                    if ($k === '' || isset($seen[$k])) return;
                    $seen[$k] = true;
                    $lookup = $email !== '' ? $email : $key;
                    $items[] = uo_envelope('Person', $lookup, $name ?: $lookup, $status, $src, $email, $at, '/person?id=' . urlencode($lookup), $extra);
                };
                if (defined('DATA_DIR') && function_exists('json_read')) {
                    foreach ((array)json_read(DATA_DIR . '/members/index.json') as $m) {
                        if (!is_array($m)) continue;
                        $addPerson((string)($m['id'] ?? ''), (string)($m['name'] ?? ''), (string)($m['email'] ?? ''), (string)($m['level'] ?? 'member'), 'MemberSystem', (string)($m['updated_at'] ?? $m['created_at'] ?? ''), ['member_id' => $m['id'] ?? '']);
                    }
                    $crmFile = DATA_DIR . '/crm/leads.json';
                    if (is_file($crmFile)) {
                        $crm = json_read($crmFile);
                        foreach ((array)($crm['leads'] ?? $crm) as $l) {
                            if (!is_array($l) || empty($l['email'])) continue;
                            $addPerson((string)($l['id'] ?? $l['email']), (string)($l['name'] ?? ''), (string)$l['email'], (string)($l['stage'] ?? 'lead'), 'CrmSystem', (string)($l['updated_at'] ?? $l['created_at'] ?? ''), ['value' => (float)($l['value'] ?? 0)]);
                        }
                    }
                }
                if (uo_has_table('pf_entitlements')) {
                    foreach (Database::query("SELECT * FROM pf_entitlements ORDER BY updated_at DESC LIMIT 200") as $e) {
                        $addPerson((string)$e['email'], (string)$e['email'], (string)$e['email'], !empty($e['active']) ? (string)$e['level'] : 'free', 'PayFlowCommerce', (string)$e['updated_at'], ['product' => $e['product']]);
                    }
                }
                if (uo_has_table('lf_enrollments')) {
                    foreach (Database::query("SELECT * FROM lf_enrollments ORDER BY updated_at DESC LIMIT 200") as $en) {
                        $addPerson((string)$en['email'], (string)$en['email'], (string)$en['email'], (string)$en['status'], 'LearnFlowAcademy', (string)$en['updated_at'], ['course_slug' => $en['course_slug']]);
                    }
                }
                break;

            case 'Asset':
                if (defined('DATA_DIR') && function_exists('json_read')) {
                    foreach ((array)json_read(DATA_DIR . '/articles/index.json') as $a) {
                        if (!is_array($a) || empty($a['id'])) continue;
                        $items[] = uo_envelope('Asset', (string)$a['id'], (string)($a['title'] ?? $a['id']), (string)($a['status'] ?? 'draft'), 'ArticleSystem', '', (string)($a['updated_at'] ?? $a['created_at'] ?? ''), '/article-edit?id=' . urlencode((string)$a['id']), ['kind' => 'article', 'source' => (string)($a['source'] ?? 'openflow'), 'category' => (string)($a['category'] ?? '')]);
                    }
                    foreach ((array)json_read(DATA_DIR . '/slide-decks.json') as $did => $deck) {
                        if (!is_array($deck)) continue;
                        $id = (string)($deck['id'] ?? $did);
                        $items[] = uo_envelope('Asset', $id, (string)($deck['title'] ?? $id), 'ready', 'ConFlowBridge', '', (string)($deck['created_at'] ?? ''), '/deck/' . urlencode($id), ['kind' => 'slide_deck', 'slides' => count((array)($deck['slides'] ?? []))]);
                    }
                    $clipsFile = DATA_DIR . '/plugins/connector-zerozen/clips.json';
                    if (is_file($clipsFile)) {
                        foreach ((array)json_read($clipsFile) as $c) {
                            if (!is_array($c) || empty($c['id'])) continue;
                            $items[] = uo_envelope('Asset', (string)$c['id'], (string)($c['title'] ?? $c['id']), (string)($c['target'] ?? 'source_material'), 'ZeroZenConnector', (string)($c['person_ref'] ?? ''), (string)($c['created_at'] ?? ''), '/plugin-admin/connector-zerozen', ['kind' => 'web_clip', 'url' => (string)($c['url'] ?? '')]);
                        }
                    }
                    foreach ((array)json_read(DATA_DIR . '/knowledge/index.json') as $kd) {
                        if (!is_array($kd) || empty($kd['id']) || ($kd['source'] ?? '') !== 'litmus_note') continue;
                        $items[] = uo_envelope('Asset', (string)$kd['id'], (string)($kd['title'] ?? $kd['id']), 'synced', 'LitmusConnector', '', (string)($kd['updated_at'] ?? $kd['created_at'] ?? ''), '/plugin-admin/connector-litmus', ['kind' => 'litmus_note', 'source_id' => (string)($kd['source_id'] ?? '')]);
                    }
                }
                if (uo_has_table('mf_tasks')) {
                    foreach (Database::query("SELECT * FROM mf_tasks ORDER BY updated_at DESC LIMIT 200") as $t) {
                        $items[] = uo_envelope('Asset', (string)$t['id'], (string)$t['title'], (string)($t['stage'] ?? 'idea'), 'MFlowFactory', '', (string)($t['updated_at'] ?? $t['created_at'] ?? ''), '/content-hub?tab=mflow', ['kind' => 'mflow_task', 'source' => (string)($t['source'] ?? 'manual'), 'category' => (string)($t['category'] ?? ''), 'priority' => (string)($t['priority'] ?? 'normal')]);
                    }
                }
                break;

            case 'Campaign':
                if (uo_has_table('of_campaigns')) {
                    foreach (Database::query("SELECT * FROM of_campaigns ORDER BY updated_at DESC LIMIT 200") as $oc) {
                        $items[] = uo_envelope('Campaign', (string)$oc['id'], (string)$oc['title'], (string)$oc['status'], 'OfferCampaignBackbone', '', (string)$oc['updated_at'], '/command?tab=campaigns', [
                            'slug'           => (string)$oc['slug'],
                            'target_revenue' => (float)$oc['target_revenue'],
                            'utm_campaign'   => (string)$oc['utm_campaign'],
                        ]);
                    }
                }
                if (defined('DATA_DIR') && function_exists('json_read')) {
                    $goal = json_read(DATA_DIR . '/growth_goal.json');
                    if (is_array($goal) && !empty($goal['metric'])) {
                        $items[] = uo_envelope('Campaign', 'goal:' . (string)$goal['metric'], (string)($goal['title'] ?? '当前增长目标'), 'active', 'GrowthGoal', '', (string)($goal['updated_at'] ?? ''), '/driver', $goal);
                    }
                    foreach ((array)json_read(DATA_DIR . '/campaigns.json') as $c) {
                        if (!is_array($c) || empty($c['id'])) continue;
                        $items[] = uo_envelope('Campaign', (string)$c['id'], (string)($c['name'] ?? $c['title'] ?? $c['id']), (string)($c['status'] ?? 'draft'), 'AdCampaign', '', (string)($c['updated_at'] ?? $c['created_at'] ?? ''), '/campaigns', $c);
                    }
                }
                if (uo_has_table('mf_distributions')) {
                    foreach (Database::query("SELECT * FROM mf_distributions ORDER BY updated_at DESC LIMIT 200") as $d) {
                        $items[] = uo_envelope('Campaign', (string)$d['id'], (string)($d['headline'] ?: ($d['channel'] . ' 分发')), (string)($d['status'] ?? 'planned'), 'MFlowFactory', '', (string)($d['updated_at'] ?? $d['created_at'] ?? ''), '/content-hub?tab=mflow&sub=distributions', ['channel' => (string)($d['channel'] ?? ''), 'task_id' => (string)($d['task_id'] ?? '')]);
                    }
                }
                break;

            case 'Page':
                if (uo_has_table('wf_pages')) {
                    foreach (Database::query("SELECT * FROM wf_pages ORDER BY updated_at DESC LIMIT 200") as $p) {
                        $slug = (string)($p['slug'] ?? '');
                        $items[] = uo_envelope('Page', $slug, (string)($p['title'] ?? $slug), (string)($p['status'] ?? 'draft'), 'WebsFlowStudio', '', (string)($p['updated_at'] ?? ''), '/landing-pages?slug=' . urlencode($slug), ['slug' => $slug, 'template' => (string)($p['template'] ?? '')]);
                    }
                }
                if (defined('DATA_DIR') && function_exists('json_read')) {
                    foreach ((array)json_read(DATA_DIR . '/landing-pages.json') as $lp) {
                        if (!is_array($lp) || empty($lp['id'])) continue;
                        $items[] = uo_envelope('Page', (string)$lp['id'], (string)($lp['title'] ?? $lp['id']), (string)($lp['status'] ?? 'draft'), 'LandingPages', '', (string)($lp['updated_at'] ?? $lp['created_at'] ?? ''), '/landing-pages?edit=' . urlencode((string)$lp['id']), ['slug' => (string)($lp['slug'] ?? '')]);
                    }
                }
                break;

            case 'Journey':
                if (uo_has_table('ul_loops')) {
                    foreach (Database::query("SELECT * FROM ul_loops ORDER BY updated_at DESC LIMIT 200") as $lp) {
                        $cid = (string)($lp['canonical_id'] ?? '');
                        $items[] = uo_envelope('Journey', (string)$lp['id'], (string)($lp['goal_event'] ?: ('Loop ' . $lp['id'])), (string)($lp['status'] ?? 'open'), 'UserLoopNative', $cid, (string)($lp['updated_at'] ?? $lp['created_at'] ?? ''), '/automation?tab=loops', ['stage' => (string)($lp['stage'] ?? ''), 'goal_event' => (string)($lp['goal_event'] ?? '')]);
                    }
                }
                if (defined('DATA_DIR') && function_exists('json_read')) {
                    foreach ((array)json_read(DATA_DIR . '/automation.json') as $fl) {
                        if (!is_array($fl) || empty($fl['id'])) continue;
                        $items[] = uo_envelope('Journey', (string)$fl['id'], (string)($fl['name'] ?? $fl['id']), !empty($fl['enabled']) ? 'active' : 'paused', 'AutomationSystem', '', (string)($fl['updated_at'] ?? $fl['created_at'] ?? ''), '/automation?edit=' . urlencode((string)$fl['id']), ['trigger' => (string)($fl['trigger'] ?? '')]);
                    }
                }
                break;

            case 'Order':
                if (is_file(__DIR__ . '/PayFlowFinance.php')) {
                    require_once __DIR__ . '/PayFlowFinance.php';
                    foreach (pf_finance_collect_orders()['orders'] as $o) {
                        $items[] = uo_envelope(
                            'Order',
                            (string)$o['order_no'],
                            (string)$o['product_slug'] . ' · ¥' . number_format((float)$o['amount'], 2),
                            (string)$o['status'],
                            $o['source'] === 'payflow' ? 'PayFlowCommerce' : 'ShopSystem',
                            (string)$o['email'],
                            (string)($o['paid_at'] ?: ($o['refunded_at'] ?: $o['created_at'])),
                            '/commerce?tab=orders',
                            $o
                        );
                    }
                }
                break;

            case 'Entitlement':
                if (uo_has_table('pf_subscriptions')) {
                    foreach (Database::query("SELECT * FROM pf_subscriptions ORDER BY updated_at DESC LIMIT 200") as $s) {
                        $items[] = uo_envelope('Entitlement', (string)$s['id'], '订阅：' . (string)$s['product_slug'], (string)$s['status'], 'PayFlowUnifiedSub', (string)$s['email'], (string)$s['updated_at'], '/commerce?tab=subscriptions', ['kind' => 'subscription', 'amount' => (float)$s['amount'], 'expires_at' => (string)$s['current_period_end'], 'member_id' => (string)($s['member_id'] ?? '')]);
                    }
                }
                if (uo_has_table('pf_entitlements')) {
                    foreach (Database::query("SELECT * FROM pf_entitlements ORDER BY updated_at DESC LIMIT 200") as $e) {
                        $items[] = uo_envelope('Entitlement', 'ent:' . (string)$e['email'], '会员权益：' . (string)$e['level'], !empty($e['active']) ? 'active' : 'inactive', 'PayFlowCommerce', (string)$e['email'], (string)$e['updated_at'], '/person?id=' . urlencode((string)$e['email']), ['kind' => 'entitlement', 'product' => (string)$e['product'], 'order_no' => (string)$e['order_no'], 'expires_at' => (string)$e['expires_at']]);
                    }
                }
                if (uo_has_table('lf_enrollments')) {
                    foreach (Database::query("SELECT * FROM lf_enrollments ORDER BY updated_at DESC LIMIT 200") as $en) {
                        $items[] = uo_envelope('Entitlement', (string)($en['id'] ?? ('enr:' . $en['email'] . ':' . $en['course_slug'])), '课程学籍：' . (string)$en['course_slug'], (string)$en['status'], 'LearnFlowAcademy', (string)$en['email'], (string)($en['updated_at'] ?? $en['created_at'] ?? ''), '/manage-courses?tab=enrollments', ['kind' => 'course_enrollment', 'course_slug' => (string)$en['course_slug'], 'order_no' => (string)($en['order_no'] ?? '')]);
                    }
                }
                if (uo_has_table('of_offer_grants')) {
                    foreach (Database::query("SELECT * FROM of_offer_grants ORDER BY granted_at DESC LIMIT 200") as $og) {
                        $items[] = uo_envelope('Entitlement', (string)$og['id'], 'Offer 权益：' . (string)$og['entitlement_type'] . ' (' . (string)$og['entitlement_target'] . ')', (string)$og['status'], 'OfferCampaignBackbone', (string)$og['email'], (string)$og['granted_at'], '/command?tab=campaigns', ['kind' => (string)$og['entitlement_type'], 'offer_id' => (string)$og['offer_id'], 'order_no' => (string)$og['order_no']]);
                    }
                }
                break;

            case 'Insight':
                if (uo_has_table('insights')) {
                    foreach (Database::query("SELECT * FROM insights ORDER BY updated_at DESC LIMIT 200") as $ins) {
                        $iid = (string)($ins['insight_id'] ?? ($ins['id'] ?? ''));
                        $items[] = uo_envelope('Insight', $iid, (string)($ins['title'] ?? $iid), (string)($ins['severity'] ?? 'info'), 'InsightStore', '', (string)($ins['updated_at'] ?: ($ins['received_at'] ?? '')), '/content-hub?tab=seo&sub=feed', ['source' => (string)($ins['source'] ?? ''), 'summary' => (string)($ins['summary'] ?? '')]);
                    }
                }
                break;

            case 'Action':
                if (uo_has_table('ul_ai_decisions')) {
                    foreach (Database::query("SELECT * FROM ul_ai_decisions ORDER BY created_at DESC LIMIT 200") as $d) {
                        $payload = json_decode((string)($d['payload_json'] ?? '{}'), true);
                        $subj = is_array($payload) ? (string)($payload['subject'] ?? '') : '';
                        $items[] = uo_envelope('Action', (string)$d['id'], $subj !== '' ? $subj : (string)($d['action_type'] ?? 'AI 决策'), (string)($d['status'] ?? 'pending_approval'), 'UserLoopNative', (string)($d['canonical_id'] ?? ''), (string)($d['updated_at'] ?? $d['created_at'] ?? ''), '/automation?tab=approvals', ['action_type' => (string)($d['action_type'] ?? ''), 'channel' => (string)($d['channel'] ?? ''), 'risk_level' => (string)($d['risk'] ?? '')]);
                    }
                }
                if (defined('DATA_DIR') && function_exists('json_read')) {
                    $runs = json_read(DATA_DIR . '/agents/runs.json');
                    if (is_array($runs)) {
                        foreach (array_reverse($runs) as $r) {
                            if (!is_array($r) || empty($r['id'])) continue;
                            $items[] = uo_envelope('Action', (string)$r['id'], (string)($r['goal'] ?? 'Agent 运行'), (string)($r['status'] ?? 'done'), 'AgentRuntime', '', (string)($r['updated_at'] ?? $r['created_at'] ?? ''), '/agent', ['steps' => count((array)($r['steps'] ?? []))]);
                        }
                    }
                }
                break;
        }

        // 统一过滤
        $filtered = array_values(array_filter($items, static function (array $it) use ($q, $status, $person): bool {
            if ($status !== '' && strcasecmp((string)$it['status'], $status) !== 0) return false;
            if ($person !== '' && !str_contains(mb_strtolower((string)$it['person_ref']), $person) && !str_contains(mb_strtolower((string)$it['id']), $person)) {
                return false;
            }
            if ($q !== '') {
                $hay = mb_strtolower($it['id'] . ' ' . $it['title'] . ' ' . $it['person_ref'] . ' ' . $it['status']);
                if (!str_contains($hay, $q)) return false;
            }
            return true;
        }));

        usort($filtered, static fn(array $a, array $b) => strcmp((string)$b['updated_at'], (string)$a['updated_at']));
        $sliced = array_slice($filtered, 0, $limit);

        return [
            'ok'          => true,
            'object_type' => $canonical,
            'owner'       => (string)$catalog[$canonical]['owner'],
            'total'       => count($filtered),
            'count'       => count($sliced),
            'items'       => $sliced,
        ];
    }

    /**
     * 九类统一业务对象全域健康快照（供 AI 调度、今日主线与驾驶舱共用）
     *
     * @return array<string,mixed>
     */
    function uo_overview(): array {
        $catalog = uo_catalog();
        $summary = [];
        foreach (array_keys($catalog) as $type) {
            $res = uo_query($type, ['limit' => 200]);
            $summary[$type] = [
                'label'     => $catalog[$type]['label'],
                'owner'     => $catalog[$type]['owner'],
                'total'     => (int)($res['total'] ?? 0),
                'admin_url' => $catalog[$type]['admin_url'],
            ];
        }
        return [
            'generated_at' => gmdate('Y-m-d\TH:i:s\Z'),
            'objects'      => $summary,
        ];
    }

    /**
     * 单客户完整 360° 统一对象图谱（Person → Orders / Entitlements / Journeys / Actions / Timeline）
     *
     * @return array<string,mixed>|null
     */
    function uo_person_graph(string $id): ?array {
        require_once __DIR__ . '/ObjectGraph.php';
        $person = og_person($id);
        if (!$person) return null;

        $summary = og_summary($person);
        $timeline = og_timeline($person, 100);
        $keys = array_values(array_unique(array_filter(array_map(
            static fn($v) => mb_strtolower(trim((string)$v)),
            array_merge((array)$person['emails'], (array)$person['member_ids'], (array)$person['uids'])
        ))));

        $matchPerson = static function (array $it) use ($keys): bool {
            $ref = mb_strtolower(trim((string)($it['person_ref'] ?? '')));
            if ($ref !== '' && in_array($ref, $keys, true)) return true;
            $mid = mb_strtolower(trim((string)($it['data']['member_id'] ?? '')));
            return $mid !== '' && in_array($mid, $keys, true);
        };

        $orders = array_values(array_filter(uo_query('Order', ['limit' => 200])['items'] ?? [], $matchPerson));
        $entitlements = array_values(array_filter(uo_query('Entitlement', ['limit' => 200])['items'] ?? [], $matchPerson));
        $journeys = array_values(array_filter(uo_query('Journey', ['limit' => 200])['items'] ?? [], $matchPerson));
        $actions = array_values(array_filter(uo_query('Action', ['limit' => 200])['items'] ?? [], $matchPerson));

        return [
            'person'       => $person,
            'summary'      => $summary,
            'orders'       => $orders,
            'entitlements' => $entitlements,
            'journeys'     => $journeys,
            'actions'      => $actions,
            'timeline'     => $timeline,
        ];
    }
}
