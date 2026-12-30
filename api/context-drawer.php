<?php
declare(strict_types=1);
/**
 * 全局右侧上下文抽屉 API（Batch 2 交互质变）
 *
 * 让老板与运营在 /command 与 MFlow 看板不跳页即可：
 *   - GET  ?kind=person&id=<email|uid>       查看客户 360°（消费/Offer 权益/裂变业绩/执行回流）
 *   - GET  ?kind=decision&dd_kind=...&id=... 查看待拍板详情 + 支持原地批准/驳回
 *   - GET  ?kind=execution&id=<exe_id>       查看真闭环执行产物、倒计时与归因结果
 *   - GET  ?kind=mflow_card&id=<task_id>     查看 MFlow 看板卡片详情与关联原文/分发
 *   - GET  ?kind=landing_page&id=<slug>      查看魔块 WebsFlow 落地页速览
 *   - GET  ?kind=offer&id=<slug>             查看全品类 Offer 与一行收银台代码
 *   - GET  ?kind=campaign&id=<id|slug>       查看统一增长战役全链路仪表盘
 *   - GET  ?kind=flow&id=<flow_id>           查看 Studio Canvas Flow 节点拓扑
 *   - GET  ?kind=lead&id=<email>             查看 CRM 线索速览（阶段/跟进/任务）
 *   - GET  ?kind=customer&id=<customer_id>   查看 CRM 客户速览（ARR/合同/订单/跟进）
 *   - GET  ?kind=module&id=<module_id>       查看落地页可复用模块速览
 *   - POST ?action=decide                    原地拍板（CSRF 校验 → DecisionDesk → ActionExecutor）
 *   - POST ?action=bind_offer                跨模块零复制绑定 Offer 收银台到落地页
 */
require_once __DIR__ . '/../admin/config.php';
require_login();

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$action = trim((string)($_GET['action'] ?? ($_POST['action'] ?? '')));

// 原地跨模块零复制动作：把全品类 Offer 直接绑定到魔块 WebsFlow 落地页
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && $action === 'bind_offer') {
    csrf_verify();
    $raw = (string)file_get_contents('php://input');
    $body = json_decode($raw, true);
    if (!is_array($body)) $body = $_POST;
    require_once __DIR__ . '/../lib/WebsFlowStudio.php';
    $slug = trim((string)($body['slug'] ?? ''));
    $offerSlug = trim((string)($body['offer_slug'] ?? ''));
    $ctaLabel = trim((string)($body['cta_label'] ?? '立即购买开通'));
    $r = wf_bind_offer_checkout($slug, $offerSlug, '', $ctaLabel);
    if (empty($r['ok'])) http_response_code(422);
    echo json_encode($r, JSON_UNESCAPED_UNICODE);
    exit;
}

// 原地拍板提交（支持 JSON 或表单 POST）
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && $action === 'decide') {
    csrf_verify();
    $raw = (string)file_get_contents('php://input');
    $body = json_decode($raw, true);
    if (!is_array($body)) $body = $_POST;

    require_once __DIR__ . '/../lib/DecisionDesk.php';
    $op = (string)($_SESSION['admin_user'] ?? 'admin');
    $r = dd_decide(
        (string)($body['dd_kind'] ?? ''),
        (string)($body['dd_id'] ?? ''),
        (string)($body['decision'] ?? ''),
        $op,
        trim((string)($body['note'] ?? 'Decided in Context Drawer'))
    );
    if (empty($r['ok'])) {
        http_response_code(422);
    }
    echo json_encode($r, JSON_UNESCAPED_UNICODE);
    exit;
}

$kind = trim((string)($_GET['kind'] ?? ''));
$id = trim((string)($_GET['id'] ?? ''));

if ($kind === 'person') {
    if ($id === '') { http_response_code(400); echo json_encode(['ok' => false, 'error' => '缺少客户标识 id'], JSON_UNESCAPED_UNICODE); exit; }
    require_once __DIR__ . '/../lib/ObjectGraph.php';
    require_once __DIR__ . '/../lib/OfferCampaignBackbone.php';
    require_once __DIR__ . '/../lib/GrowthFlywheelLoop.php';
    require_once __DIR__ . '/../lib/PayFlowCommerce.php';
    require_once __DIR__ . '/../lib/ActionExecutor.php';

    $person = og_person($id);
    $summary = $person ? og_summary($person) : null;
    $email = strtolower(trim((string)($person['emails'][0] ?? (str_contains($id, '@') ? $id : ''))));
    $grants = $email !== '' ? of_offer_grants_list(['email' => $email], 20) : [];
    $partner = null; $partnerSum = null;
    if ($email !== '') {
        try {
            flywheel_ensure();
            $pRows = Database::query("SELECT * FROM of_partner_invites WHERE email = ? LIMIT 1", [$email]);
            if ($pRows) {
                $partner = $pRows[0];
                $partnerSum = pf_partner_summary((string)$partner['partner_code']);
            }
        } catch (\Throwable $e) {}
    }
    $execs = [];
    if ($email !== '') {
        try {
            ae_ensure();
            $execs = array_map('ae_hydrate', Database::query("SELECT * FROM of_action_executions WHERE LOWER(target_ref) = ? ORDER BY executed_at DESC LIMIT 10", [$email]));
        } catch (\Throwable $e) {}
    }

    $name = $person['name'] ?? ($email ?: $id);
    $sections = [
        [
            'title' => '核心交易与身份概览',
            'rows'  => [
                ['k' => '邮箱',     'v' => $email ?: '—'],
                ['k' => '累计消费', 'v' => '¥' . number_format((float)($summary['orders']['total'] ?? 0), 2) . '（' . (int)($summary['orders']['paid'] ?? 0) . ' 笔已付）'],
                ['k' => '学院学籍', 'v' => count((array)($summary['enrollments'] ?? [])) . ' 门'],
                ['k' => '会员/权益','v' => (string)($summary['entitlement']['level'] ?? ($summary['member']['level'] ?? 'free'))],
            ],
        ],
        [
            'title' => '全品类 Offer 权益包（' . count($grants) . '）',
            'rows'  => $grants
                ? array_map(static fn(array $g) => ['k' => (string)$g['entitlement_type'] . ' · ' . (string)$g['entitlement_target'], 'v' => (string)$g['status']], $grants)
                : [['k' => '状态', 'v' => '暂无 Offer 多态权益发放记录']],
        ],
        [
            'title' => '/partner 裂变伙伴',
            'rows'  => $partner
                ? [
                    ['k' => '推广码 / 状态', 'v' => (string)$partner['partner_code'] . ' · ' . (string)$partner['status']],
                    ['k' => '分佣比例',      'v' => round((float)$partner['commission_rate'] * 100, 1) . '%'],
                    ['k' => '裂变业绩',      'v' => (int)($partnerSum['orders_count'] ?? 0) . ' 单 · GMV ¥' . number_format((float)($partnerSum['total_gmv'] ?? 0), 2)],
                ]
                : [['k' => '状态', 'v' => '尚未进入裂变伙伴池']],
        ],
        [
            'title' => '拍板执行与效果回流（' . count($execs) . '）',
            'rows'  => $execs
                ? array_map(static fn(array $e) => ['k' => (string)$e['action_label'] . ' · ' . (string)$e['title'], 'v' => (string)$e['status'] . (!empty($e['outcome']['summary']) ? (' · ' . (string)$e['outcome']['summary']) : '')], $execs)
                : [['k' => '状态', 'v' => '暂无针对该客户的拍板执行记录']],
        ],
    ];

    echo json_encode([
        'ok'       => true,
        'title'    => '客户 360° · ' . $name,
        'subtitle' => $email ?: $id,
        'badges'   => array_values(array_filter([$partner ? '裂变伙伴' : '', count($grants) > 0 ? (count($grants) . ' 项 Offer 权益') : ''])),
        'sections' => $sections,
        'full_url' => '/person?id=' . urlencode($email ?: $id),
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($kind === 'decision') {
    $ddKind = trim((string)($_GET['dd_kind'] ?? ''));
    require_once __DIR__ . '/../lib/DecisionDesk.php';
    $inbox = dd_inbox(['kind' => $ddKind ?: 'all', 'limit' => 200]);
    $found = null;
    foreach ($inbox['items'] as $it) {
        if ((string)$it['id'] === $id && ($ddKind === '' || (string)$it['kind'] === $ddKind)) {
            $found = $it;
            break;
        }
    }
    if (!$found) {
        http_response_code(404);
        echo json_encode(['ok' => false, 'error' => '该待拍板事项已处理或不存在'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $extraRows = [
        ['k' => '来源模块', 'v' => (string)$found['source']],
        ['k' => '决策类型', 'v' => (string)$found['kind_label']],
        ['k' => '风险等级', 'v' => (string)$found['risk']],
        ['k' => '创建时间', 'v' => (string)$found['created_at']],
        ['k' => '摘要说明', 'v' => (string)$found['summary']],
    ];
    $previewText = '';
    if ($found['kind'] === 'draft_article' && defined('DATA_DIR')) {
        foreach ((array)json_read(DATA_DIR . '/articles/index.json') as $a) {
            if (is_array($a) && (string)($a['id'] ?? '') === $id) {
                $previewText = mb_substr(strip_tags((string)($a['content'] ?? '')), 0, 800);
                break;
            }
        }
    } elseif ($found['kind'] === 'ai_decision' && dd_has_table('ul_ai_decisions')) {
        $r = Database::query("SELECT * FROM ul_ai_decisions WHERE id = ? LIMIT 1", [$id])[0] ?? null;
        if ($r) {
            $pl = json_decode((string)($r['payload_json'] ?? '{}'), true) ?: [];
            $previewText = (string)($pl['body'] ?? json_encode($pl, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
            $extraRows[] = ['k' => '目标对象', 'v' => (string)($r['canonical_id'] ?? '')];
            $extraRows[] = ['k' => '动作类型', 'v' => (string)($r['action_type'] ?? '')];
        }
    } elseif ($found['kind'] === 'partner_invite' && dd_has_table('of_partner_invites')) {
        $r = Database::query("SELECT * FROM of_partner_invites WHERE id = ? LIMIT 1", [$id])[0] ?? null;
        if ($r) {
            $extraRows[] = ['k' => '推广码', 'v' => (string)$r['partner_code']];
            $extraRows[] = ['k' => '专属推广链接', 'v' => (string)$r['referral_url']];
            $extraRows[] = ['k' => '证据快照', 'v' => (string)$r['evidence_json']];
        }
    }

    $sections = [['title' => '决策上下文（批准后自动走 ActionExecutor 真实执行）', 'rows' => $extraRows]];
    if ($previewText !== '') {
        $sections[] = ['title' => '内容 / 载荷预览', 'text' => $previewText];
    }

    echo json_encode([
        'ok'              => true,
        'title'           => (string)$found['title'],
        'subtitle'        => (string)$found['kind_label'] . ' · ' . (string)$found['id'],
        'badges'          => [(string)$found['source'], '风险:' . (string)$found['risk']],
        'sections'        => $sections,
        'decision_action' => [
            'dd_kind'       => (string)$found['kind'],
            'dd_id'         => (string)$found['id'],
            'approve_label' => (string)$found['approve_label'],
            'reject_label'  => (string)$found['reject_label'],
        ],
        'full_url'        => (string)$found['link'],
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($kind === 'execution') {
    require_once __DIR__ . '/../lib/ActionExecutor.php';
    $ex = ae_get($id);
    if (!$ex) { http_response_code(404); echo json_encode(['ok' => false, 'error' => '执行记录不存在'], JSON_UNESCAPED_UNICODE); exit; }
    $sections = [
        [
            'title' => '执行摘要与验证倒计时',
            'rows'  => [
                ['k' => '执行编号', 'v' => (string)$ex['id']],
                ['k' => '动作类型', 'v' => (string)$ex['action_label']],
                ['k' => '目标对象', 'v' => (string)($ex['target_ref'] ?: '—')],
                ['k' => '状态',     'v' => (string)$ex['status'] . ($ex['status'] === 'verifying' ? ('（剩 ' . (int)$ex['remaining_hours'] . ' 小时）') : '')],
                ['k' => '执行人',   'v' => (string)$ex['operator'] . ' · ' . (string)$ex['executed_at']],
                ['k' => '验证窗口', 'v' => (int)$ex['verify_window_days'] . ' 天（截止 ' . (string)$ex['verify_due_at'] . '）'],
            ],
        ],
        [
            'title' => '真实执行产物',
            'text'  => (string)json_encode($ex['execution'], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT),
        ],
        [
            'title' => '效果回流核验结果',
            'rows'  => [
                ['k' => '核验结论', 'v' => (string)($ex['outcome']['summary'] ?? '等待业务结果回流')],
                ['k' => '归因订单', 'v' => (int)($ex['outcome']['attributed_orders'] ?? 0) . ' 单'],
                ['k' => '归因营收', 'v' => '¥' . number_format((float)($ex['outcome']['attributed_revenue'] ?? 0), 2)],
            ],
        ],
    ];
    echo json_encode([
        'ok'       => true,
        'title'    => '执行追踪 · ' . (string)$ex['title'],
        'subtitle' => (string)$ex['action_label'] . ' · ' . (string)$ex['status'],
        'badges'   => [(string)$ex['status'], (string)$ex['decision_kind']],
        'sections' => $sections,
        'full_url' => '/command?tab=decisions',
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($kind === 'mflow_card') {
    require_once __DIR__ . '/../lib/MFlowFactory.php';
    $task = mflow_task_get($id);
    if (!$task) { http_response_code(404); echo json_encode(['ok' => false, 'error' => '看板任务不存在'], JSON_UNESCAPED_UNICODE); exit; }
    $dists = mflow_distribution_list(['task_id' => $id], 20);
    $sections = [
        [
            'title' => 'MFlow 内容任务元数据',
            'rows'  => [
                ['k' => '阶段',     'v' => (string)(MFLOW_STAGE_LABELS[$task['stage']] ?? $task['stage'])],
                ['k' => '信号来源', 'v' => (string)$task['source']],
                ['k' => '优先级',   'v' => (string)$task['priority']],
                ['k' => '计划排期', 'v' => (string)($task['scheduled_date'] ?: '未排期')],
                ['k' => 'QA 质检',  'v' => '第 ' . (int)$task['qa_rounds'] . ' 轮 · ' . (int)$task['qa_score'] . ' 分'],
                ['k' => '关联文章', 'v' => (string)($task['article_id'] ?: '尚未生成草稿')],
            ],
        ],
    ];
    if ($task['excerpt'] !== '') {
        $sections[] = ['title' => '选题摘要 / 切入角度', 'text' => (string)$task['excerpt']];
    }
    if ($dists) {
        $sections[] = [
            'title' => '关联多渠道分发变体（' . count($dists) . '）',
            'rows'  => array_map(static fn(array $d) => ['k' => (string)$d['channel'] . ' · ' . (string)$d['audience_segment'], 'v' => (string)$d['status'] . ' · ' . (string)$d['headline']], $dists),
        ];
    }
    echo json_encode([
        'ok'       => true,
        'title'    => (string)$task['title'],
        'subtitle' => 'MFlow 任务 · ' . (string)$task['id'],
        'badges'   => [(string)$task['stage'], '源:' . (string)$task['source']],
        'sections' => $sections,
        'full_url' => !empty($task['article_id']) ? ('/article-edit?id=' . urlencode((string)$task['article_id'])) : '/content-hub?tab=mflow',
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($kind === 'landing_page') {
    require_once __DIR__ . '/../lib/WebsFlowStudio.php';
    require_once __DIR__ . '/../lib/OfferCampaignBackbone.php';
    $pg = wf_get_page($id);
    if (!$pg) { http_response_code(404); echo json_encode(['ok' => false, 'error' => '未找到落地页：' . $id], JSON_UNESCAPED_UNICODE); exit; }
    $offers = of_offer_list([], 20);
    $sections = [
        [
            'title' => '魔块 WebsFlow 落地页概览',
            'rows'  => [
                ['k' => '页面路径',   'v' => '/landing.php?wf=' . (string)$pg['slug']],
                ['k' => '状态 / 模板','v' => (string)($pg['status'] ?? 'draft') . ' · ' . (string)($pg['template_id'] ?? 'custom')],
                ['k' => '区块数量',   'v' => count((array)($pg['blocks'] ?? [])) . ' 个成品区块'],
                ['k' => '更新时间',   'v' => (string)($pg['updated_at'] ?? '')],
            ],
        ],
        [
            'title' => '零复制跨模块衔接（一键串联下一个 TIPS 环节）',
            'rows'  => [
                ['k' => '挂上收款按钮', 'v' => count($offers) > 0 ? ('可选 ' . count($offers) . ' 个在售 Offer：' . implode(' / ', array_slice(array_column($offers, 'slug'), 0, 3))) : '尚无 Offer，可去 EcoFlow 建首个 Offer'],
                ['k' => '接数据监测',   'v' => '已自动复用全站 track.js，去 inFlow 看实时来源'],
                ['k' => '接欢迎邮件',   'v' => '去 UserLoop 开启「表单提交 → 自动欢迎信」'],
            ],
        ],
    ];
    echo json_encode([
        'ok'       => true,
        'title'    => '🧱 ' . (string)($pg['title'] ?? $pg['slug']),
        'subtitle' => '魔块 WebsFlow 落地页 · ' . (string)$pg['slug'],
        'badges'   => [(string)($pg['status'] ?? 'draft'), count((array)($pg['blocks'] ?? [])) . ' 区块'],
        'sections' => $sections,
        'full_url' => '/landing-pages?tab=studio&slug=' . urlencode((string)$pg['slug']),
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($kind === 'offer') {
    require_once __DIR__ . '/../lib/OfferCampaignBackbone.php';
    $of = of_offer_get($id);
    if (!$of) { http_response_code(404); echo json_encode(['ok' => false, 'error' => '未找到 Offer：' . $id], JSON_UNESCAPED_UNICODE); exit; }
    $slug = (string)($of['slug'] ?? $id);
    $price = (float)($of['price'] ?? 0);
    $snippet = '<button data-payflow-buy data-offer="' . htmlspecialchars($slug, ENT_QUOTES) . '">立即购买 ¥' . number_format($price, 2) . '</button>';
    $sections = [
        [
            'title' => '全品类 Offer 商业元数据',
            'rows'  => [
                ['k' => 'Slug / 品类', 'v' => $slug . ' · ' . (string)($of['category'] ?? 'bundle')],
                ['k' => '权威售价',     'v' => '¥' . number_format($price, 2) . '（' . (string)($of['billing_mode'] ?? 'one_time') . '）'],
                ['k' => '裂变分佣',     'v' => round((float)($of['commission_rate'] ?? 0) * 100, 1) . '%'],
                ['k' => '自动履约权益', 'v' => count((array)($of['entitlements'] ?? [])) . ' 项多态权益'],
            ],
        ],
        [
            'title' => '一行嵌入式收银台代码（复制粘贴即可收款）',
            'text'  => $snippet,
        ],
    ];
    echo json_encode([
        'ok'       => true,
        'title'    => '💰 ' . (string)($of['title'] ?? $slug),
        'subtitle' => 'EcoFlow 全品类 Offer · ¥' . number_format($price, 2),
        'badges'   => [(string)($of['category'] ?? 'bundle'), (string)($of['status'] ?? 'active')],
        'sections' => $sections,
        'full_url' => '/command?tab=campaigns',
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($kind === 'campaign') {
    require_once __DIR__ . '/../lib/OfferCampaignBackbone.php';
    $camp = of_campaign_get($id);
    if (!$camp) { http_response_code(404); echo json_encode(['ok' => false, 'error' => '未找到增长战役：' . $id], JSON_UNESCAPED_UNICODE); exit; }
    $sc = of_campaign_scoreboard((string)$camp['id']);
    $funnel = (array)($sc['funnel'] ?? []);
    $finance = (array)($sc['finance'] ?? []);
    $sections = [
        [
            'title' => '战役目标与归属',
            'rows'  => [
                ['k' => '战役编号 / Slug', 'v' => (string)$camp['id'] . ' · ' . (string)$camp['slug']],
                ['k' => '状态 / 负责人',   'v' => (string)$camp['status'] . ' · ' . (string)($camp['owner'] ?? 'admin')],
                ['k' => '战役目标',        'v' => (string)($camp['goal_text'] ?: '—')],
                ['k' => '周期',            'v' => (string)($camp['start_date'] ?? '—') . ' → ' . ((string)($camp['end_date'] ?? '') ?: '持续')],
                ['k' => 'UTM Campaign',    'v' => (string)($camp['utm_campaign'] ?? '')],
            ],
        ],
        [
            'title' => '全链路漏斗（增长战役背书）',
            'rows'  => [
                ['k' => '绑定 Offer / MFlow / 落地页', 'v' => count((array)($camp['offer_ids'] ?? [])) . ' / ' . (int)($funnel['mflow_tasks'] ?? 0) . ' / ' . (int)($funnel['landing_pages'] ?? 0)],
                ['k' => '分群匹配 / 转化率',           'v' => number_format((int)($funnel['audience_matched'] ?? 0)) . ' 人 · ' . (string)($funnel['conversion_rate'] ?? 0) . '%'],
                ['k' => '订单（已付 / 退款 / 裂变）',  'v' => (int)($funnel['paid_orders'] ?? 0) . ' 已付 · ' . (int)($funnel['refunded_orders'] ?? 0) . ' 退款 · ' . (int)($funnel['partner_orders'] ?? 0) . ' 裂变'],
                ['k' => '净收入 / 目标进度',           'v' => '¥' . number_format((float)($finance['net_revenue'] ?? 0), 2) . ' / ¥' . number_format((float)($finance['target_revenue'] ?? 0), 2) . '（' . (string)($finance['progress_pct'] ?? 0) . '%）'],
                ['k' => '分佣 / 权益发放',             'v' => '¥' . number_format((float)($finance['partner_commission'] ?? 0), 2) . ' · ' . (int)($funnel['active_grants'] ?? 0) . ' 项生效权益'],
            ],
        ],
        [
            'title' => '系统诊断与下一步建议',
            'rows'  => array_map(static fn(string $d): array => ['k' => '建议', 'v' => $d], (array)($sc['diagnosis'] ?? [])) ?: [['k' => '建议', 'v' => '暂无诊断建议']],
        ],
    ];
    if (!empty($camp['segment_query'])) {
        $sections[] = ['title' => '分群查询（来自 UserLoop 洞察）', 'text' => (string)$camp['segment_query']];
    }
    echo json_encode([
        'ok'       => true,
        'title'    => '🚀 ' . (string)($camp['title'] ?? $camp['slug']),
        'subtitle' => '统一增长战役 · ' . (string)$camp['slug'],
        'badges'   => [(string)($camp['status'] ?? 'active'), (string)($finance['progress_pct'] ?? 0) . '% 目标进度'],
        'sections' => $sections,
        'full_url' => '/command?tab=campaigns',
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($kind === 'flow') {
    require_once __DIR__ . '/../lib/CanvasSystem.php';
    $found = null;
    foreach ((array)canvas_get() as $f) {
        if (is_array($f) && (string)($f['id'] ?? '') === $id) { $found = $f; break; }
    }
    if (!$found) { http_response_code(404); echo json_encode(['ok' => false, 'error' => '未找到编排记录或画布流程：' . $id], JSON_UNESCAPED_UNICODE); exit; }
    // 只有带 trigger 事件的画布流程才会被事件触发运行；Studio 保存的编排记录不会自动运行
    $hasTrigger = false;
    foreach ((array)($found['nodes'] ?? []) as $n) {
        if (($n['type'] ?? '') === 'trigger' && trim((string)($n['trigger'] ?? '')) !== '') { $hasTrigger = true; break; }
    }
    $nodeRows = [];
    foreach ((array)($found['nodes'] ?? []) as $idx => $n) {
        $nodeRows[] = ['k' => '节点 #' . ($idx + 1) . ' · ' . (string)($n['type'] ?? ''), 'v' => (string)($n['label'] ?? $n['id'] ?? '')];
    }
    $sections = [
        [
            'title' => $hasTrigger ? '画布流程概览' : '编排记录概览',
            'rows'  => [
                ['k' => '状态 / 模式', 'v' => ($hasTrigger
                    ? (!empty($found['enabled']) ? '已启用（事件触发运行）' : '已停用')
                    : '编排记录（不会自动运行）') . ' · ' . (string)($found['mode'] ?? 'flow')],
                ['k' => '原始意图',     'v' => (string)($found['intent'] ?? '手动编排画布')],
                ['k' => '节点 / 连线',  'v' => count((array)($found['nodes'] ?? [])) . ' 节点 · ' . count((array)($found['edges'] ?? [])) . ' 连线'],
                ['k' => '创建时间',     'v' => (string)($found['created_at'] ?? '')],
            ],
        ],
        [
            'title' => '节点拓扑链',
            'rows'  => $nodeRows ?: [['k' => '状态', 'v' => '暂无节点']],
        ],
    ];
    echo json_encode([
        'ok'       => true,
        'title'    => '🔄 ' . (string)($found['name'] ?? $id),
        'subtitle' => 'Studio Canvas Flow · ' . $id,
        'badges'   => [!empty($found['enabled']) ? '运行中' : '已停', (string)($found['mode'] ?? 'flow')],
        'sections' => $sections,
        'full_url' => '/flow-workspace?id=' . urlencode($id),
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($kind === 'lead') {
    require_once __DIR__ . '/../lib/CrmSystem.php';
    $needle = mb_strtolower(trim($id));
    if ($needle === '') { http_response_code(400); echo json_encode(['ok' => false, 'error' => '缺少线索标识 id'], JSON_UNESCAPED_UNICODE); exit; }
    $lead = null;
    foreach ((crm_get()['leads'] ?? []) as $key => $l) {
        if (mb_strtolower((string)$key) === $needle || mb_strtolower((string)($l['email'] ?? '')) === $needle) { $lead = $l; break; }
    }
    if (!is_array($lead)) { http_response_code(404); echo json_encode(['ok' => false, 'error' => '未找到线索：' . $id], JSON_UNESCAPED_UNICODE); exit; }
    $stages = crm_stages();
    $email = (string)($lead['email'] ?? $id);
    $stage = (string)($lead['stage'] ?? 'new');
    $followUps = array_values((array)($lead['follow_ups'] ?? []));
    $tasks = array_values((array)($lead['tasks'] ?? []));
    $fuRows = [];
    foreach (array_slice(array_reverse($followUps), 0, 6) as $f) {
        $fuRows[] = ['k' => trim((string)($f['time'] ?? '') . ' · ' . (string)($f['owner'] ?? '—')), 'v' => (string)($f['content'] ?? '')];
    }
    $taskRows = [];
    foreach (array_slice($tasks, 0, 6) as $tk) {
        if (is_array($tk)) $taskRows[] = ['k' => (string)($tk['title'] ?? $tk['name'] ?? '任务'), 'v' => (!empty($tk['done']) ? '已完成 · ' : '待办 · ') . (string)($tk['due'] ?? $tk['due_date'] ?? '')];
        elseif (is_string($tk) && $tk !== '') $taskRows[] = ['k' => '任务', 'v' => $tk];
    }
    $sections = [
        [
            'title' => '线索概览',
            'rows'  => [
                ['k' => '姓名',     'v' => (string)($lead['name'] ?? '—')],
                ['k' => '邮箱',     'v' => $email],
                ['k' => '电话',     'v' => (string)($lead['phone'] ?? '—')],
                ['k' => '公司',     'v' => (string)($lead['company'] ?? '—')],
                ['k' => '阶段',     'v' => (string)($stages[$stage] ?? $stage)],
                ['k' => '评分',     'v' => (string)(int)($lead['score'] ?? 0)],
                ['k' => '商机金额', 'v' => '¥' . number_format((float)($lead['value'] ?? 0), 0)],
                ['k' => '跟进人',   'v' => (string)($lead['owner'] ?? '') !== '' ? (string)$lead['owner'] : '未分配'],
                ['k' => '来源',     'v' => (string)($lead['source'] ?? '—')],
                ['k' => '预计成交', 'v' => (string)(($lead['expected_close'] ?? '') ?: '—')],
                ['k' => '距上次动作', 'v' => crm_days_since_activity($lead) . ' 天'],
            ],
        ],
        [
            'title' => '标签与来源',
            'rows'  => !empty($lead['tags'])
                ? array_map(static fn($t) => ['k' => '标签', 'v' => (string)$t], array_slice((array)$lead['tags'], 0, 8))
                : [['k' => '标签', 'v' => '暂无标签']],
        ],
        [
            'title' => '最近跟进（' . count($followUps) . '）',
            'rows'  => $fuRows ?: [['k' => '状态', 'v' => '暂无跟进记录']],
        ],
        [
            'title' => '待办任务（' . count($tasks) . '）',
            'rows'  => $taskRows ?: [['k' => '状态', 'v' => '暂无待办任务']],
        ],
    ];
    echo json_encode([
        'ok'       => true,
        'title'    => '👤 ' . (string)(($lead['name'] ?? '') ?: $email),
        'subtitle' => 'CRM 线索 · ' . $email,
        'badges'   => array_values(array_filter([(string)($stages[$stage] ?? $stage), '评分 ' . (int)($lead['score'] ?? 0), (string)($lead['owner'] ?? '') ?: '未分配'])),
        'sections' => $sections,
        'full_url' => '/crm-lead-detail?email=' . urlencode($email),
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($kind === 'customer') {
    require_once __DIR__ . '/../lib/CrmSystem.php';
    $customer = null;
    foreach (crm_get_customers() as $c) {
        if ((string)($c['id'] ?? '') === $id) { $customer = $c; break; }
    }
    if (!is_array($customer)) { http_response_code(404); echo json_encode(['ok' => false, 'error' => '未找到客户：' . $id], JSON_UNESCAPED_UNICODE); exit; }
    $lead = null;
    $crm = crm_get();
    $leadKey = (string)($customer['lead_key'] ?? mb_strtolower((string)($customer['email'] ?? '')));
    if (isset($crm['leads'][$leadKey]) && is_array($crm['leads'][$leadKey])) $lead = $crm['leads'][$leadKey];
    $orders = [];
    try {
        if (class_exists('Database')) {
            $orders = Database::query("SELECT * FROM orders WHERE member_email = ? OR member_id = ? ORDER BY created_at DESC LIMIT 20", [(string)($customer['email'] ?? ''), (string)($customer['lead_key'] ?? '')]);
        }
    } catch (\Throwable $e) {}
    $orderRows = [];
    foreach (array_slice($orders, 0, 5) as $o) {
        $orderRows[] = ['k' => (string)(($o['created_at'] ?? '') ? substr((string)$o['created_at'], 0, 10) : '订单'), 'v' => (string)($o['course_title'] ?? $o['title'] ?? '') . ' · ¥' . number_format((float)($o['amount'] ?? 0), 2) . ' · ' . (string)($o['status'] ?? '')];
    }
    $healthMap = ['healthy' => '健康', 'at_risk' => '有风险', 'churned' => '流失'];
    $statusMap = ['active' => '使用中', 'churned' => '已流失'];
    $fuRows = [];
    foreach (array_slice(array_reverse((array)($lead['follow_ups'] ?? [])), 0, 6) as $f) {
        $fuRows[] = ['k' => trim((string)($f['time'] ?? '') . ' · ' . (string)($f['owner'] ?? '—')), 'v' => (string)($f['content'] ?? '')];
    }
    $sections = [
        [
            'title' => '合同与 ARR',
            'rows'  => [
                ['k' => '客户',     'v' => (string)($customer['name'] ?? '—')],
                ['k' => '邮箱',     'v' => (string)($customer['email'] ?? '—')],
                ['k' => '公司',     'v' => (string)($customer['company'] ?? '—')],
                ['k' => '方案',     'v' => (string)($customer['plan_type'] ?? '—')],
                ['k' => '年化 ARR', 'v' => '¥' . number_format((float)($customer['arr'] ?? 0), 0)],
                ['k' => '合同周期', 'v' => (string)($customer['contract_start'] ?? '—') . ' ~ ' . (string)($customer['contract_end'] ?? '—')],
                ['k' => '健康度',   'v' => (string)($healthMap[$customer['health'] ?? ''] ?? ($customer['health'] ?? '—'))],
                ['k' => '状态',     'v' => (string)($statusMap[$customer['status'] ?? ''] ?? ($customer['status'] ?? '—'))],
                ['k' => '备注',     'v' => (string)(($customer['notes'] ?? '') ?: '—')],
            ],
        ],
        [
            'title' => '关联线索',
            'rows'  => $lead ? [
                ['k' => '阶段 / 评分', 'v' => (string)(crm_stages()[$lead['stage'] ?? ''] ?? ($lead['stage'] ?? '')) . ' · ' . (int)($lead['score'] ?? 0) . ' 分'],
                ['k' => '商机金额',    'v' => '¥' . number_format((float)($lead['value'] ?? 0), 0)],
                ['k' => '来源 / 跟进人', 'v' => (string)(($lead['source'] ?? '—')) . ' · ' . (string)(($lead['owner'] ?? '') ?: '未分配')],
            ] : [['k' => '状态', 'v' => '无关联线索']],
        ],
        [
            'title' => '订单摘要（' . count($orders) . '）',
            'rows'  => $orderRows ?: [['k' => '状态', 'v' => '暂无订单']],
        ],
        [
            'title' => '跟进记录',
            'rows'  => $fuRows ?: [['k' => '状态', 'v' => '暂无跟进记录']],
        ],
    ];
    echo json_encode([
        'ok'       => true,
        'title'    => '🏢 ' . (string)(($customer['name'] ?? '') ?: ($customer['email'] ?? $id)),
        'subtitle' => 'CRM 客户 · ' . (string)($customer['company'] ?? '') . (($customer['company'] ?? '') ? ' · ' : '') . (string)($customer['email'] ?? ''),
        'badges'   => array_values(array_filter([(string)($customer['plan_type'] ?? ''), (string)($healthMap[$customer['health'] ?? ''] ?? ''), (string)($statusMap[$customer['status'] ?? ''] ?? '')])),
        'sections' => $sections,
        'full_url' => '/customer-detail?c=' . urlencode((string)$customer['id']),
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($kind === 'module') {
    $mods = json_read(DATA_DIR . '/page-modules.json');
    $mod = null;
    foreach ((array)$mods as $m) if (is_array($m) && (string)($m['id'] ?? '') === $id) { $mod = $m; break; }
    if (!is_array($mod)) { http_response_code(404); echo json_encode(['ok' => false, 'error' => '未找到模块：' . $id], JSON_UNESCAPED_UNICODE); exit; }
    $typeLabel = (string)($mod['type'] ?? '');
    try {
        if (is_file(dirname(__DIR__) . '/lib/BlockRegistry.php')) {
            require_once dirname(__DIR__) . '/lib/BlockRegistry.php';
            if (function_exists('block_types')) $typeLabel = (string)(block_types()[(string)($mod['type'] ?? '')] ?? $typeLabel);
        }
    } catch (\Throwable $e) {}
    $usage = 0;
    try {
        if (function_exists('get_landing_pages')) {
            foreach ((array)get_landing_pages() as $lp) {
                if (is_array($lp) && isset($lp['modules']) && is_array($lp['modules']) && in_array($id, $lp['modules'], true)) $usage++;
            }
        }
    } catch (\Throwable $e) {}
    $blk = is_array($mod['block'] ?? null) ? $mod['block'] : [];
    $blockRows = [];
    foreach (['title' => '标题', 'subtitle' => '副标题', 'content' => '内容', 'image' => '图片', 'button_text' => '按钮文案', 'button_url' => '按钮链接', 'bg_color' => '背景色'] as $bk => $bl) {
        $bv = (string)($blk[$bk] ?? '');
        if ($bk === 'content' && mb_strlen($bv) > 280) $bv = mb_substr($bv, 0, 280) . '…';
        $blockRows[] = ['k' => $bl, 'v' => $bv !== '' ? $bv : '—'];
    }
    $sections = [
        [
            'title' => '模块概览',
            'rows'  => [
                ['k' => '名称',     'v' => (string)($mod['name'] ?? '—')],
                ['k' => '类型',     'v' => $typeLabel],
                ['k' => '描述',     'v' => (string)(($mod['description'] ?? '') ?: '—')],
                ['k' => '状态',     'v' => !empty($mod['enabled']) ? '启用中' : '已停用'],
                ['k' => '使用中',   'v' => $usage . ' 个落地页'],
                ['k' => '更新时间', 'v' => (string)(($mod['updated_at'] ?? '') ?: ($mod['created_at'] ?? '—'))],
            ],
        ],
        [
            'title' => '区块配置',
            'rows'  => $blockRows,
        ],
        [
            'title' => '复用入口',
            'text'  => "模块 ID：{$id}\n在落地页构建器中点击「+ 从模块库插入」即可复用；打开完整页可编辑模块配置。",
        ],
    ];
    echo json_encode([
        'ok'       => true,
        'title'    => '🧩 ' . (string)($mod['name'] ?? $id),
        'subtitle' => '落地页可复用模块 · ' . $typeLabel,
        'badges'   => array_values(array_filter([$typeLabel, !empty($mod['enabled']) ? '启用中' : '已停用', $usage . ' 页使用'])),
        'sections' => $sections,
        'full_url' => '/page-modules?edit=' . urlencode($id),
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

http_response_code(400);
echo json_encode(['ok' => false, 'error' => '不支持的抽屉类型: ' . $kind], JSON_UNESCAPED_UNICODE);
