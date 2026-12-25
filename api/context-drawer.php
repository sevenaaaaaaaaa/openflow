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
 *   - POST ?action=decide                    原地拍板（CSRF 校验 → DecisionDesk → ActionExecutor）
 */
require_once __DIR__ . '/../admin/config.php';
require_login();

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$action = trim((string)($_GET['action'] ?? ($_POST['action'] ?? '')));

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

http_response_code(400);
echo json_encode(['ok' => false, 'error' => '不支持的抽屉类型: ' . $kind], JSON_UNESCAPED_UNICODE);
