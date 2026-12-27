<?php
declare(strict_types=1);
/**
 * 林可兔 LinkTo 连接器（Platform v3 · runtime: client）
 *
 * 唯一聚焦场景：OpenFlow 的通知、内容预览与发布确认全部通过 LinkTo 完成。
 *  - 注册 notify_approval 能力槽，监听 EventBus（content.draft.created / commerce.order.paid / insight.high_priority）
 *  - 生成带 HMAC 签名的限时预览链接 + 一次性安全动作（approve_publish / reject_draft / ack）
 *  - LinkTo 客户端拉取 /inbox 展示卡片，用户点「批准发布」直接触发文章发布并回写审计日志
 */
if (!class_exists('PluginSystem')) return;

require_once __DIR__ . '/../../lib/FamilyBridge.php';
require_once __DIR__ . '/../../lib/MatrixTicket.php';
require_once __DIR__ . '/../../lib/EventBus.php';
require_once __DIR__ . '/../../lib/CapabilityProvider.php';

$PID = 'connector-linkto';

function linkto_queue_file(): string {
    return DATA_DIR . '/plugins/connector-linkto/notifications.json';
}

function linkto_sign_preview(string $notifId, int $exp): string {
    return hash_hmac('sha256', $notifId . '|' . $exp, FamilyBridge::internalAuthSecret());
}

/** 写入一条结构化通知/发布审批项到 LinkTo 队列 */
function linkto_enqueue_notice(array $item): array {
    $id = 'ntf_' . bin2hex(random_bytes(8));
    $exp = time() + 86400 * 3;
    $sig = linkto_sign_preview($id, $exp);
    $site = function_exists('site_config_get') ? rtrim((string)site_config_get('site_url', ''), '/') : '';
    $record = [
        'id'           => $id,
        'kind'         => (string)($item['kind'] ?? 'notice'),   // publish_approval | order | insight | notice
        'title'        => (string)($item['title'] ?? 'OpenFlow 通知'),
        'summary'      => (string)($item['summary'] ?? ''),
        'target_type'  => (string)($item['target_type'] ?? ''),  // article | ...
        'target_id'    => (string)($item['target_id'] ?? ''),
        'preview_html' => (string)($item['preview_html'] ?? ''),
        'preview_url'  => $site . '/api/plugin/connector-linkto/preview/' . $id . '?exp=' . $exp . '&sig=' . $sig,
        'status'       => 'pending',                             // pending | approved | rejected | acked
        'created_at'   => date('c'),
        'handled_at'   => '',
        'handled_by'   => '',
    ];
    json_update(linkto_queue_file(), function (array $list) use ($record): array {
        array_unshift($list, $record);
        return array_slice($list, 0, 200);
    });
    return $record;
}

/** P4：将 UserLoop / Agent 待审批的 AI 决策提案推送到 LinkTo 审批收件箱 */
function linkto_enqueue_decision_approval(array $decision): array {
    $did = trim((string)($decision['decision_id'] ?? ($decision['id'] ?? '')));
    $subject = trim((string)($decision['subject'] ?? ($decision['title'] ?? 'AI 行动提案')));
    $channel = trim((string)($decision['channel'] ?? ''));
    $risk = trim((string)($decision['risk'] ?? 'medium'));
    return linkto_enqueue_notice([
        'kind'         => 'ai_decision',
        'title'        => 'AI 决策审批：' . $subject,
        'summary'      => trim('风险：' . $risk . ($channel !== '' ? ' · 渠道：' . $channel : '') . ' · 编号：' . $did),
        'target_type'  => 'ai_decision',
        'target_id'    => $did,
        'preview_html' => '<pre>' . htmlspecialchars((string)json_encode($decision, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)) . '</pre>',
    ]);
}

PluginSystem::register_admin_menu([
    'id'    => $PID,
    'label' => '林可兔通知与发布',
    'area'  => 'studio',
    'group' => '桌面连接器',
    'badge' => 'Studio',
    'sort'  => 21,
]);

// 注册 notify_approval 能力槽
CapabilityProvider::register('notify_approval', $PID, function (string $action, array $payload): array {
    if ($action === 'send' || $action === 'request_publish') {
        $rec = linkto_enqueue_notice($payload);
        return ['ok' => true, 'data' => $rec];
    }
    if ($action === 'request_decision') {
        $rec = linkto_enqueue_decision_approval($payload);
        return ['ok' => true, 'data' => $rec];
    }
    return ['ok' => false, 'error' => '不支持的动作: ' . $action];
}, 50);

// 注册 email_outreach 能力槽（UserLoop 邮件触达 & CRM 外联官方标杆插件示范）
function linkto_email_outbox_file(): string {
    return DATA_DIR . '/plugins/connector-linkto/email-outbox.json';
}

function linkto_enqueue_email_draft(array $payload): array {
    $to = trim((string)($payload['to'] ?? ($payload['email'] ?? '')));
    $subject = trim((string)($payload['subject'] ?? 'OpenFlow 外联邮件草稿'));
    $body = (string)($payload['body'] ?? ($payload['content'] ?? ''));
    if ($to === '') return ['ok' => false, 'error' => '缺少收件人邮箱 to'];
    $id = 'ltem_' . bin2hex(random_bytes(6));
    $rec = [
        'id'         => $id,
        'to'         => $to,
        'subject'    => $subject,
        'body'       => $body,
        'campaign_id'=> (string)($payload['campaign_id'] ?? ''),
        'status'     => 'queued_for_linkto',
        'created_at' => date('c'),
    ];
    json_update(linkto_email_outbox_file(), static function (array $list) use ($rec): array {
        array_unshift($list, $rec);
        return array_slice($list, 0, 200);
    });
    // 同时投递一条通知卡片，让 LinkTo 桌面端可直接审阅并发送
    linkto_enqueue_notice([
        'kind'        => 'email_draft',
        'title'       => '邮件外联草稿：' . $subject,
        'summary'     => '收件人：' . $to . ' · ' . mb_substr(strip_tags($body), 0, 120),
        'target_type' => 'email_draft',
        'target_id'   => $id,
    ]);
    return ['ok' => true, 'draft' => $rec];
}

CapabilityProvider::register('email_outreach', $PID, function (string $action, array $payload): array {
    if ($action === 'draft' || $action === 'send') {
        return linkto_enqueue_email_draft($payload);
    }
    if ($action === 'list') {
        return ['ok' => true, 'data' => json_read(linkto_email_outbox_file())];
    }
    return ['ok' => false, 'error' => '不支持的 email_outreach 动作: ' . $action];
}, 50);

// 监听 EventBus 自动生成 LinkTo 通知卡片
EventBus::subscribe('content.draft.created', function (array $env): void {
    $d = (array)($env['data'] ?? []);
    linkto_enqueue_notice([
        'kind'         => 'publish_approval',
        'title'        => '待发布审阅：' . (string)($d['title'] ?? '新草稿'),
        'summary'      => mb_substr(strip_tags((string)($d['content'] ?? ($d['summary'] ?? ''))), 0, 180),
        'target_type'  => 'article',
        'target_id'    => (string)($d['article_id'] ?? ''),
        'preview_html' => (string)($d['content'] ?? ''),
    ]);
}, $PID);

EventBus::subscribe('commerce.order.paid', function (array $env): void {
    $d = (array)($env['data'] ?? []);
    linkto_enqueue_notice([
        'kind'    => 'order',
        'title'   => '新成交订单：' . (string)($d['order_no'] ?? $d['product'] ?? ''),
        'summary' => '金额：' . (string)($d['amount'] ?? '0') . ' · 用户：' . (string)($d['email'] ?? ''),
    ]);
}, $PID);

// P4：补齐高优洞察与退款事件订阅，让 LinkTo 真正成为全局通知与审批终端
EventBus::subscribe('insight.high_priority', function (array $env): void {
    $d = (array)($env['data'] ?? []);
    $title = (string)($d['title'] ?? '高优外部情报');
    $summary = (string)($d['recommended_action'] ?? ($d['summary'] ?? ''));
    $did = trim((string)($d['decision_id'] ?? ''));
    linkto_enqueue_notice([
        'kind'        => $did !== '' ? 'ai_decision' : 'insight',
        'title'       => '高优洞察：' . $title,
        'summary'     => mb_substr($summary !== '' ? $summary : ('严重度：' . (string)($d['severity'] ?? 'high')), 0, 200),
        'target_type' => $did !== '' ? 'ai_decision' : 'insight',
        'target_id'   => $did !== '' ? $did : (string)($d['insight_id'] ?? ''),
    ]);
}, $PID);

EventBus::subscribe('commerce.refunded', function (array $env): void {
    $d = (array)($env['data'] ?? []);
    linkto_enqueue_notice([
        'kind'    => 'refund',
        'title'   => '订单退款告警：' . (string)($d['order_no'] ?? ($d['order_id'] ?? '')),
        'summary' => '金额：' . (string)($d['amount'] ?? '') . ' · 原因：' . (string)($d['reason'] ?? '已撤权'),
    ]);
}, $PID);

EventBus::subscribe('seo.report.generated', function (array $env): void {
    $d = (array)($env['data'] ?? []);
    linkto_enqueue_notice([
        'kind'        => 'insight',
        'title'       => 'SEO 环比报告已出炉：' . (string)($d['title'] ?? 'SEO 报告'),
        'summary'     => 'PV ' . (string)($d['pageviews_mom'] ?? '—') . ' · 自然搜索 ' . (string)($d['organic_mom'] ?? '—') . ' · 衰减页 ' . (int)($d['decay_count'] ?? 0),
        'target_type' => 'seo_report',
        'target_id'   => (string)($d['report_id'] ?? ''),
    ]);
}, $PID);

EventBus::subscribe('mflow.distribution.gate_pending', function (array $env): void {
    $d = (array)($env['data'] ?? []);
    linkto_enqueue_notice([
        'kind'        => 'publish_approval',
        'title'       => '四轨道分发人工闸门待批：' . (string)($d['title'] ?? ($d['task_id'] ?? '')),
        'summary'     => '轨道：' . implode(', ', (array)($d['tracks'] ?? [])),
        'target_type' => 'mflow_gate',
        'target_id'   => (string)($d['gate_id'] ?? ''),
    ]);
}, $PID);

EventBus::subscribe('canvas.gate.waiting', function (array $env): void {
    $d = (array)($env['data'] ?? []);
    linkto_enqueue_notice([
        'kind'        => 'canvas_gate',
        'title'       => '画布审批闸门挂起：' . (string)($d['title'] ?? ($d['flow_name'] ?? '增长画布')),
        'summary'     => '画布：' . (string)($d['flow_name'] ?? '') . ' · 目标：' . (string)($d['target_email'] ?: '当前上下文') . '（批准后自动续跑）',
        'target_type' => 'canvas_gate',
        'target_id'   => (string)($d['gate_id'] ?? ''),
    ]);
}, $PID);

EventBus::subscribe('flywheel.partner_candidates_ready', function (array $env): void {
    $d = (array)($env['data'] ?? []);
    $cnt = (int)($d['created'] ?? 0);
    if ($cnt <= 0) return;
    linkto_enqueue_notice([
        'kind'    => 'flywheel',
        'title'   => "发现 {$cnt} 位高满意/复购客户可转为 /partner 裂变伙伴",
        'summary' => '请在 LinkTo 审批台或 OpenFlow 统一拍板台一键批准发出专属分佣邀请。',
    ]);
}, $PID);

EventBus::subscribe('action.verified', function (array $env): void {
    $d = (array)($env['data'] ?? []);
    if (($d['status'] ?? '') !== 'verified_win') return;
    $rev = (float)($d['attributed_revenue'] ?? 0);
    linkto_enqueue_notice([
        'kind'    => 'outcome',
        'title'   => '拍板战果回执：' . (string)($d['action_type'] ?? '执行有效') . ($rev > 0 ? (' · 带动 ¥' . number_format($rev, 2)) : ''),
        'summary' => (string)($d['summary'] ?? '已通过效果回流核验为 verified_win'),
    ]);
}, $PID);

// ① 配对兑换
PluginSystem::register_api_route($PID, 'POST', 'pair/redeem', function (array $req) use ($PID) {
    $res = FamilyBridge::redeemPairingCode($PID, trim((string)($req['body']['code'] ?? '')), trim((string)($req['body']['device'] ?? 'LinkTo')));
    if (empty($res['ok'])) return PluginApiResponse::error((string)($res['error'] ?? '配对失败'), 401);
    return PluginApiResponse::json($res);
}, ['auth' => 'none']);

// ② LinkTo 客户端拉取待处理通知与发布审批队列（Bearer PAT，同步汇聚统一拍板台 DecisionDesk）
PluginSystem::register_api_route($PID, 'GET', 'inbox', function (array $req) use ($PID) {
    $auth = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? '');
    $pat = str_starts_with($auth, 'Bearer ') ? trim(substr($auth, 7)) : '';
    if (!FamilyBridge::verifyClientToken($PID, $pat, 'notify.read')) {
        return PluginApiResponse::error('无效的 LinkTo 凭据', 401);
    }
    $status = (string)($req['query']['status'] ?? 'pending');
    $list = json_read(linkto_queue_file());
    if ($status !== 'all') {
        $list = array_values(array_filter($list, fn($x) => is_array($x) && (string)($x['status'] ?? '') === $status));
    }
    $dd = ['counts' => [], 'total' => 0, 'items' => []];
    if (is_file(__DIR__ . '/../../lib/DecisionDesk.php')) {
        try {
            require_once __DIR__ . '/../../lib/DecisionDesk.php';
            $dd = dd_inbox(['limit' => 50]);
        } catch (\Throwable $e) {}
    }
    return PluginApiResponse::json([
        'items'         => array_slice($list, 0, 50),
        'total'         => count($list),
        'decision_desk' => $dd,
    ]);
}, ['auth' => 'none']);

// ③ 带 HMAC 签名的限时内容预览页（直接在 LinkTo 卡片内预览排版）
PluginSystem::register_api_route($PID, 'GET', 'preview/{id}', function (array $req) {
    $id  = (string)($req['params']['id'] ?? '');
    $exp = (int)($req['query']['exp'] ?? 0);
    $sig = (string)($req['query']['sig'] ?? '');
    if ($exp < time() || !hash_equals(linkto_sign_preview($id, $exp), $sig)) {
        return PluginApiResponse::error('预览链接无效或已过期', 403);
    }
    $found = null;
    foreach (json_read(linkto_queue_file()) as $n) {
        if (is_array($n) && (string)($n['id'] ?? '') === $id) { $found = $n; break; }
    }
    if (!$found) return PluginApiResponse::error('通知不存在', 404);
    return PluginApiResponse::json([
        'id'          => $found['id'],
        'kind'        => $found['kind'],
        'title'       => $found['title'],
        'summary'     => $found['summary'],
        'status'      => $found['status'],
        'target_type' => $found['target_type'],
        'target_id'   => $found['target_id'],
        'preview'     => $found['preview_html'] !== '' ? $found['preview_html'] : $found['summary'],
    ]);
}, ['auth' => 'none']);

/** 执行 LinkTo 通知/审批动作（供 API 与内部测试共享，涵盖文章发布审批与 UserLoop AI 决策审批） */
function linkto_handle_action(string $id, string $decision, string $device = 'LinkTo', string $note = ''): array {
    if ($id === '' || !in_array($decision, ['approve_publish', 'reject_draft', 'approve_decision', 'reject_decision', 'ack'], true)) {
        return ['ok' => false, 'status' => 422, 'error' => '参数错误：需提供 id 与有效 decision'];
    }
    $target = null;
    $statusMap = [
        'approve_publish'  => 'approved',
        'approve_decision' => 'approved',
        'reject_draft'     => 'rejected',
        'reject_decision'  => 'rejected',
        'ack'              => 'acked',
    ];
    json_update(linkto_queue_file(), function (array $list) use ($id, $decision, $statusMap, $device, &$target): array {
        foreach ($list as $i => $n) {
            if (!is_array($n) || (string)($n['id'] ?? '') !== $id) continue;
            $list[$i]['status'] = $statusMap[$decision];
            $list[$i]['handled_at'] = date('c');
            $list[$i]['handled_by'] = $device;
            $target = $list[$i];
            break;
        }
        return $list;
    });
    if (!$target) return ['ok' => false, 'status' => 404, 'error' => '通知不存在'];

    $publishedArticle = false;
    $decisionResult = null;
    $execution = null;
    $tType = (string)($target['target_type'] ?? '');
    $tId = (string)($target['target_id'] ?? '');
    $op = 'linkto:' . $device;
    $isApprove = in_array($decision, ['approve_publish', 'approve_decision'], true);
    $isReject = in_array($decision, ['reject_draft', 'reject_decision'], true);
    $ddVerb = $isApprove ? 'approve' : ($isReject ? 'reject' : '');

    // 收束至唯一单主干 DecisionDesk::dd_decide() → 自动触发 ActionExecutor 真实执行 + 验证倒计时 + 画布断点续跑
    $ddKindMap = [
        'article'        => 'draft_article',
        'ai_decision'    => 'ai_decision',
        'mflow_gate'     => 'mflow_gate',
        'partner_invite' => 'partner_invite',
        'canvas_gate'    => 'canvas_gate',
    ];
    if ($ddVerb !== '' && $tId !== '' && isset($ddKindMap[$tType]) && is_file(__DIR__ . '/../../lib/DecisionDesk.php')) {
        require_once __DIR__ . '/../../lib/DecisionDesk.php';
        $ddRes = dd_decide($ddKindMap[$tType], $tId, $ddVerb, $op, $note !== '' ? $note : ('Handled via LinkTo (' . $device . ')'));
        if ($tType === 'article' && $isApprove && !empty($ddRes['ok'])) {
            $publishedArticle = true;
        }
        $decisionResult = $ddRes;
        $execution = $ddRes['execution'] ?? null;
    } elseif ($tType === 'ai_decision' && $tId !== '' && $ddVerb !== '' && is_file(__DIR__ . '/../../lib/UserLoopNative.php')) {
        // 兼容兜底：仅当 DecisionDesk 不可用时直调 ul_decision_approve / ul_decision_reject
        require_once __DIR__ . '/../../lib/UserLoopNative.php';
        $decisionResult = $isApprove ? ul_decision_approve($tId, $op, $note ?: 'Approved via LinkTo') : ul_decision_reject($tId, $op, $note ?: 'Rejected via LinkTo');
    }

    if (class_exists('AuditLog')) {
        AuditLog::log('linkto_action', 'connector', [
            'notice_id'    => $id,
            'decision'     => $decision,
            'target_type'  => $tType,
            'target_id'    => $tId,
            'device'       => $device,
            'execution_id' => (string)($execution['id'] ?? ''),
        ]);
    }

    return [
        'ok'                => true,
        'id'                => $id,
        'status'            => $target['status'],
        'published_article' => $publishedArticle,
        'decision_result'   => $decisionResult,
        'execution'         => $execution,
    ];
}

/* ═══════════════ LinkTo 深度协同：今日简报 · 项目 · 知识库 · Agent ═══════════════ */

/** LinkTo 今日简报：融合今日主线 + 统一拍板台 + 活跃战役进度 + 周报复盘 + 7 天拍板真实归因战果 */
function linkto_daily_briefing(): array {
    $mainline = [];
    try {
        require_once __DIR__ . '/../../lib/Mainline.php';
        $items = mainline_items(['all' => true]);
        $mainline = array_slice($items, 0, 5);
    } catch (\Throwable $e) {}

    $inbox = ['counts' => [], 'total' => 0, 'items' => []];
    try {
        require_once __DIR__ . '/../../lib/DecisionDesk.php';
        $inbox = dd_inbox(['limit' => 20]);
    } catch (\Throwable $e) {}

    $campaigns = [];
    try {
        require_once __DIR__ . '/../../lib/OfferCampaignBackbone.php';
        foreach (of_campaign_list(['status' => 'active'], 5) as $cp) {
            $sb = of_campaign_scoreboard((string)$cp['id']);
            $campaigns[] = [
                'id'           => $cp['id'],
                'title'        => $cp['title'],
                'net_revenue'  => (float)($sb['finance']['net_revenue'] ?? 0),
                'target'       => (float)($sb['finance']['target_revenue'] ?? 0),
                'progress_pct' => (float)($sb['finance']['progress_pct'] ?? 0),
                'paid_orders'  => (int)($sb['funnel']['paid_orders'] ?? 0),
            ];
        }
    } catch (\Throwable $e) {}

    $outcomes = ['total' => 0, 'wins' => 0, 'verifying' => 0, 'attributed_revenue' => 0.0];
    try {
        require_once __DIR__ . '/../../lib/ActionExecutor.php';
        $outcomes = ae_outcome_summary(7);
    } catch (\Throwable $e) {}

    $latestWeekly = null;
    try {
        require_once __DIR__ . '/../../lib/GrowthFlywheelLoop.php';
        $revs = flywheel_weekly_review_list(1);
        $latestWeekly = $revs[0] ?? null;
    } catch (\Throwable $e) {}

    return [
        'schema'         => 'linkto.briefing.v1',
        'date'           => date('Y-m-d'),
        'generated_at'   => gmdate('Y-m-d\TH:i:s\Z'),
        'mainline_top5'  => $mainline,
        'pending_count'  => (int)$inbox['total'],
        'pending_counts' => $inbox['counts'],
        'campaigns'      => $campaigns,
        'action_roi_7d'  => $outcomes,
        'weekly_review'  => $latestWeekly,
    ];
}

/** LinkTo 项目协同读：聚合 OpenFlow Campaign 战役 + Teams+ 协作项目与任务 */
function linkto_projects_overview(): array {
    $campaigns = [];
    try {
        require_once __DIR__ . '/../../lib/OfferCampaignBackbone.php';
        foreach (of_campaign_list([], 20) as $cp) {
            $sb = of_campaign_scoreboard((string)$cp['id']);
            $campaigns[] = [
                'id'          => $cp['id'],
                'slug'        => $cp['slug'],
                'title'       => $cp['title'],
                'status'      => $cp['status'],
                'goal_text'   => $cp['goal_text'],
                'finance'     => $sb['finance'] ?? [],
                'funnel'      => $sb['funnel'] ?? [],
            ];
        }
    } catch (\Throwable $e) {}

    $teamProjects = [];
    try {
        require_once __DIR__ . '/../../lib/ProjectSystem.php';
        foreach (ps_projects() as $p) {
            $pid = (string)($p['id'] ?? '');
            $tasks = $pid !== '' ? ps_tasks($pid) : [];
            $teamProjects[] = [
                'id'          => $pid,
                'name'        => (string)($p['name'] ?? $pid),
                'status'      => (string)($p['status'] ?? 'active'),
                'task_count'  => count($tasks),
                'open_tasks'  => count(array_filter($tasks, static fn($t) => ($t['status'] ?? '') !== 'done')),
                'tasks'       => array_slice($tasks, 0, 20),
            ];
        }
    } catch (\Throwable $e) {}

    return ['schema' => 'linkto.projects.v1', 'campaigns' => $campaigns, 'team_projects' => $teamProjects];
}

/** LinkTo 项目协同写：从 LinkTo 项目创建/同步协作任务到 OpenFlow Teams+ ProjectSystem */
function linkto_project_sync_task(array $in, string $device = 'LinkTo'): array {
    require_once __DIR__ . '/../../lib/ProjectSystem.php';
    $projId = trim((string)($in['project_id'] ?? 'linkto_synced_project'));
    $projName = trim((string)($in['project_name'] ?? 'LinkTo 协同项目'));
    if (ps_project_get($projId) === null) {
        $pr = ps_project_save(['id' => $projId, 'name' => $projName, 'desc' => '与林可兔 LinkTo 双向同步的项目空间']);
        if (empty($pr['ok'])) return $pr;
        $projId = (string)$pr['id'];
    }
    $title = trim((string)($in['title'] ?? ''));
    if ($title === '') return ['ok' => false, 'error' => '缺少任务标题 title'];
    $stIn = (string)($in['status'] ?? 'todo');
    $prIn = (string)($in['priority'] ?? 'normal');
    $res = ps_task_save($projId, [
        'title'    => $title,
        'note'     => trim((string)($in['note'] ?? ('来自 LinkTo (' . $device . ')'))),
        'status'   => in_array($stIn, ['todo', 'doing', 'review', 'done'], true) ? $stIn : 'todo',
        'priority' => in_array($prIn, ['low', 'normal', 'high', 'urgent'], true) ? $prIn : 'normal',
        'assignee' => trim((string)($in['assignee'] ?? '')),
        'due'      => trim((string)($in['due'] ?? '')),
    ]);
    $res['project_id'] = $projId;
    return $res;
}

/** LinkTo 知识库互通：检索 OpenFlow 知识库 + 已验证有效的拍板打法 Playbook */
function linkto_knowledge_query(string $q = '', int $limit = 40): array {
    $qLower = mb_strtolower(trim($q));
    $items = [];
    foreach ((array)json_read(DATA_DIR . '/knowledge/index.json') as $kd) {
        if (!is_array($kd) || empty($kd['id'])) continue;
        $title = (string)($kd['title'] ?? '');
        $content = (string)($kd['content'] ?? '');
        if ($qLower !== '' && !str_contains(mb_strtolower($title . ' ' . $content), $qLower)) continue;
        $items[] = [
            'id'         => (string)$kd['id'],
            'kind'       => 'knowledge',
            'source'     => (string)($kd['source'] ?? 'openflow'),
            'title'      => $title,
            'excerpt'    => mb_substr(strip_tags($content), 0, 260),
            'tags'       => (array)($kd['tags'] ?? []),
            'updated_at' => (string)($kd['updated_at'] ?? ($kd['created_at'] ?? '')),
        ];
    }
    try {
        require_once __DIR__ . '/../../lib/ActionExecutor.php';
        foreach (ae_list('verified_win', 20) as $ex) {
            $summary = (string)($ex['outcome']['summary'] ?? '');
            if ($qLower !== '' && !str_contains(mb_strtolower($ex['title'] . ' ' . $summary), $qLower)) continue;
            $items[] = [
                'id'         => (string)$ex['id'],
                'kind'       => 'verified_playbook',
                'source'     => 'ActionExecutor',
                'title'      => '[已验证有效打法] ' . (string)$ex['title'],
                'excerpt'    => $summary,
                'tags'       => ['playbook', (string)$ex['action_type']],
                'updated_at' => (string)$ex['verified_at'],
            ];
        }
    } catch (\Throwable $e) {}
    return ['schema' => 'linkto.knowledge.v1', 'count' => count($items), 'items' => array_slice($items, 0, max(1, min(100, $limit)))];
}

/** LinkTo 知识库写入：将 LinkTo 沉淀的知识同步至 OpenFlow 知识库 */
function linkto_knowledge_push(array $in, string $device = 'LinkTo'): array {
    $title = trim((string)($in['title'] ?? ''));
    $content = trim((string)($in['content'] ?? ''));
    if ($title === '' || $content === '') return ['ok' => false, 'error' => '需要 title 与 content'];
    require_once __DIR__ . '/../../lib/KnowledgeSystem.php';
    $sid = trim((string)($in['source_id'] ?? '')) ?: ('lt_' . substr(hash('sha256', $title), 0, 12));
    $tags = array_values(array_unique(array_merge(['LinkTo'], array_map('strval', (array)($in['tags'] ?? [])))));
    $kbId = function_exists('knowledge_upsert') ? knowledge_upsert([
        'source'    => 'linkto_kb',
        'source_id' => $sid,
        'title'     => $title,
        'content'   => $content,
        'tags'      => $tags,
    ]) : '';
    return ['ok' => true, 'kb_id' => $kbId, 'source_id' => $sid, 'device' => $device];
}

/** LinkTo Agent 桥接：列举 OpenFlow AI 岗位、画布与 MCP 工具，并支持一句话目标编排落盘 */
function linkto_agents_catalog(): array {
    $flows = [];
    if (is_file(__DIR__ . '/../../lib/CanvasSystem.php')) {
        require_once __DIR__ . '/../../lib/CanvasSystem.php';
        foreach ((array)canvas_get() as $f) {
            if (!is_array($f)) continue;
            $flows[] = ['id' => (string)($f['id'] ?? ''), 'name' => (string)($f['name'] ?? ''), 'enabled' => !empty($f['enabled']), 'nodes_count' => count((array)($f['nodes'] ?? []))];
        }
    }
    $posts = (array)json_read(DATA_DIR . '/agent-posts/posts.json');
    $mcpTools = array_keys(PluginSystem::mcp_tools());
    return [
        'schema'       => 'linkto.agents.v1',
        'agent_posts'  => array_slice($posts, 0, 20),
        'canvas_flows' => $flows,
        'mcp_tools'    => $mcpTools,
    ];
}

function linkto_agent_dispatch(array $in, string $device = 'LinkTo'): array {
    $goal = trim((string)($in['goal'] ?? ($in['prompt'] ?? '')));
    if ($goal === '') return ['ok' => false, 'error' => '请提供业务目标 goal'];
    require_once __DIR__ . '/../../lib/GoalOrchestrator.php';
    return uo_orchestrate_goal($goal, [
        'keyword'             => trim((string)($in['keyword'] ?? '')),
        'product_slug'        => trim((string)($in['offer_slug'] ?? ($in['product_slug'] ?? ''))),
        'target_revenue'      => isset($in['target_revenue']) ? (float)$in['target_revenue'] : null,
        'materialize_actions' => !isset($in['materialize_actions']) || !empty($in['materialize_actions']),
        'operator'            => 'linkto:' . $device,
    ]);
}

// ⑤ LinkTo 深度协同 API：今日简报 / 项目 / 知识库 / Agent 编排
PluginSystem::register_api_route($PID, 'GET', 'briefing', function () use ($PID) {
    $auth = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? '');
    $pat = str_starts_with($auth, 'Bearer ') ? trim(substr($auth, 7)) : '';
    if (!FamilyBridge::verifyClientToken($PID, $pat, 'notify.read')) return PluginApiResponse::error('无效的 LinkTo 凭据', 401);
    return PluginApiResponse::json(linkto_daily_briefing());
}, ['auth' => 'none']);

PluginSystem::register_api_route($PID, 'GET', 'projects', function () use ($PID) {
    $auth = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? '');
    $pat = str_starts_with($auth, 'Bearer ') ? trim(substr($auth, 7)) : '';
    if (!FamilyBridge::verifyClientToken($PID, $pat, 'notify.read')) return PluginApiResponse::error('无效的 LinkTo 凭据', 401);
    return PluginApiResponse::json(linkto_projects_overview());
}, ['auth' => 'none']);

PluginSystem::register_api_route($PID, 'POST', 'projects', function (array $req) use ($PID) {
    $auth = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? '');
    $pat = str_starts_with($auth, 'Bearer ') ? trim(substr($auth, 7)) : '';
    $tok = FamilyBridge::verifyClientToken($PID, $pat, 'publish.approve');
    if (!$tok) return PluginApiResponse::error('无权同步项目任务', 401);
    $r = linkto_project_sync_task((array)($req['body'] ?? []), (string)($tok['device'] ?? 'LinkTo'));
    return !empty($r['ok']) ? PluginApiResponse::json($r) : PluginApiResponse::error((string)($r['error'] ?? '同步失败'), 422);
}, ['auth' => 'none']);

PluginSystem::register_api_route($PID, 'GET', 'knowledge', function (array $req) use ($PID) {
    $auth = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? '');
    $pat = str_starts_with($auth, 'Bearer ') ? trim(substr($auth, 7)) : '';
    if (!FamilyBridge::verifyClientToken($PID, $pat, 'notify.read')) return PluginApiResponse::error('无效的 LinkTo 凭据', 401);
    return PluginApiResponse::json(linkto_knowledge_query((string)($req['query']['q'] ?? ''), (int)($req['query']['limit'] ?? 40)));
}, ['auth' => 'none']);

PluginSystem::register_api_route($PID, 'POST', 'knowledge', function (array $req) use ($PID) {
    $auth = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? '');
    $pat = str_starts_with($auth, 'Bearer ') ? trim(substr($auth, 7)) : '';
    $tok = FamilyBridge::verifyClientToken($PID, $pat, 'publish.approve');
    if (!$tok) return PluginApiResponse::error('无权写入知识库', 401);
    $r = linkto_knowledge_push((array)($req['body'] ?? []), (string)($tok['device'] ?? 'LinkTo'));
    return !empty($r['ok']) ? PluginApiResponse::json($r) : PluginApiResponse::error((string)($r['error'] ?? '写入失败'), 422);
}, ['auth' => 'none']);

PluginSystem::register_api_route($PID, 'GET', 'agents', function () use ($PID) {
    $auth = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? '');
    $pat = str_starts_with($auth, 'Bearer ') ? trim(substr($auth, 7)) : '';
    if (!FamilyBridge::verifyClientToken($PID, $pat, 'notify.read')) return PluginApiResponse::error('无效的 LinkTo 凭据', 401);
    return PluginApiResponse::json(linkto_agents_catalog());
}, ['auth' => 'none']);

PluginSystem::register_api_route($PID, 'POST', 'agent/dispatch', function (array $req) use ($PID) {
    $auth = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? '');
    $pat = str_starts_with($auth, 'Bearer ') ? trim(substr($auth, 7)) : '';
    $tok = FamilyBridge::verifyClientToken($PID, $pat, 'publish.approve');
    if (!$tok) return PluginApiResponse::error('无权调度 Agent 编排', 401);
    $r = linkto_agent_dispatch((array)($req['body'] ?? []), (string)($tok['device'] ?? 'LinkTo'));
    return !empty($r['ok']) ? PluginApiResponse::json($r) : PluginApiResponse::error((string)($r['error'] ?? '调度失败'), 422);
}, ['auth' => 'none']);

// ⑥ Litmus ↔ LinkTo 邮件管道：出站发信流转 / 入站回复驱动审批与内容入库 / 流转审计日志
PluginSystem::register_api_route($PID, 'POST', 'email-pipe/send', function (array $req) use ($PID) {
    $auth = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? '');
    $pat = str_starts_with($auth, 'Bearer ') ? trim(substr($auth, 7)) : '';
    $tok = FamilyBridge::verifyClientToken($PID, $pat, 'publish.approve');
    if (!$tok) return PluginApiResponse::error('无权发送邮件管道消息', 401);
    require_once __DIR__ . '/../../lib/EmailPipeRelay.php';
    $r = email_pipe_send((array)($req['body'] ?? []));
    return !empty($r['ok']) ? PluginApiResponse::json($r) : PluginApiResponse::error((string)($r['error'] ?? '发送失败'), 422);
}, ['auth' => 'none']);

PluginSystem::register_api_route($PID, 'POST', 'email-pipe/inbound', function (array $req) use ($PID) {
    $auth = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? '');
    $pat = str_starts_with($auth, 'Bearer ') ? trim(substr($auth, 7)) : '';
    $tok = FamilyBridge::verifyClientToken($PID, $pat, 'publish.approve');
    if (!$tok) return PluginApiResponse::error('无权提交入站邮件流转', 401);
    require_once __DIR__ . '/../../lib/EmailPipeRelay.php';
    $r = email_pipe_ingest((array)($req['body'] ?? []));
    return !empty($r['ok']) ? PluginApiResponse::json($r) : PluginApiResponse::error((string)($r['error'] ?? '入站处理失败'), 422);
}, ['auth' => 'none']);

PluginSystem::register_api_route($PID, 'GET', 'email-pipe/log', function (array $req) use ($PID) {
    $auth = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? '');
    $pat = str_starts_with($auth, 'Bearer ') ? trim(substr($auth, 7)) : '';
    if (!FamilyBridge::verifyClientToken($PID, $pat, 'notify.read')) return PluginApiResponse::error('无效的 LinkTo 凭据', 401);
    require_once __DIR__ . '/../../lib/EmailPipeRelay.php';
    $dir = trim((string)($req['query']['direction'] ?? ''));
    return PluginApiResponse::json(['items' => email_pipe_list($dir, 50)]);
}, ['auth' => 'none']);

PluginSystem::register_mcp_tool(
    $PID,
    'email_pipe_relay',
    '通过 Litmus ↔ LinkTo 邮件管道发送可回复的内容/流程流转信，或投递入站邮件自动驱动审批与多项目入库',
    ['type' => 'object', 'required' => ['mode', 'subject'], 'properties' => [
        'mode'        => ['type' => 'string', 'description' => 'send 或 inbound'],
        'to'          => ['type' => 'string'],
        'from'        => ['type' => 'string'],
        'subject'     => ['type' => 'string'],
        'body'        => ['type' => 'string'],
        'project_id'  => ['type' => 'string'],
        'target_kind' => ['type' => 'string'],
        'target_id'   => ['type' => 'string'],
    ]],
    function (array $args): array {
        require_once __DIR__ . '/../../lib/EmailPipeRelay.php';
        return (($args['mode'] ?? 'send') === 'inbound') ? email_pipe_ingest($args) : email_pipe_send($args);
    }
);

// ④ LinkTo 客户端执行动作：approve_publish / reject_draft / approve_decision / reject_decision / ack
PluginSystem::register_api_route($PID, 'POST', 'action', function (array $req) use ($PID) {
    $auth = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? '');
    $pat = str_starts_with($auth, 'Bearer ') ? trim(substr($auth, 7)) : '';
    $tok = FamilyBridge::verifyClientToken($PID, $pat, 'publish.approve');
    if (!$tok) return PluginApiResponse::error('无权执行发布确认动作', 401);

    $res = linkto_handle_action(
        trim((string)($req['body']['id'] ?? '')),
        trim((string)($req['body']['decision'] ?? '')),
        (string)($tok['device'] ?? 'LinkTo'),
        trim((string)($req['body']['note'] ?? ''))
    );
    if (empty($res['ok'])) return PluginApiResponse::error((string)($res['error'] ?? '执行失败'), (int)($res['status'] ?? 400));
    return PluginApiResponse::json($res);
}, ['auth' => 'none']);

PluginSystem::register_mcp_tool(
    $PID,
    'linkto_send_approval',
    '向林可兔 LinkTo 桌面审批终端推送一条待审通知或 AI 决策审批卡片',
    ['type' => 'object', 'required' => ['title'], 'properties' => [
        'kind'        => ['type' => 'string', 'description' => 'publish_approval / ai_decision / insight / notice'],
        'title'       => ['type' => 'string'],
        'summary'     => ['type' => 'string'],
        'target_type' => ['type' => 'string'],
        'target_id'   => ['type' => 'string'],
    ]],
    fn(array $args): array => ['ok' => true, 'notice' => linkto_enqueue_notice($args)]
);

// ⑤ 后台管理页
PluginSystem::register_admin_page($PID, function () use ($PID): void {
    $paired = null;
    $msg = '';
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        csrf_verify();
        $act = (string)($_POST['act'] ?? '');
        if ($act === 'issue_pair') {
            $actor = matrix_current_actor() ?? ['actor_type' => 'admin', 'id' => 'admin', 'role' => 'admin'];
            $paired = FamilyBridge::issuePairingCode($PID, $actor, ['notify.read', 'publish.approve'], 60, 'linkto');
            $msg = '已生成 60 秒 LinkTo 配对码。';
        } elseif ($act === 'send_test') {
            linkto_enqueue_notice([
                'kind'    => 'notice',
                'title'   => 'LinkTo 连接测试通知',
                'summary' => '当文章待发、订单成交或高危洞察触发时，通知与预览将自动出现在你的 LinkTo 收件台。',
            ]);
            $msg = '已推送一条测试通知到 LinkTo 队列。';
        }
    }
    $items = json_read(linkto_queue_file());
    ?>
    <h1>林可兔 LinkTo · 通知、预览与发布确认</h1>
    <p class="sub">把 OpenFlow 的草稿待审预览、发布拍板与关键经营告警收口到日常必开的 LinkTo 客户端。</p>
    <?php if ($msg): ?><?=msg('success', $msg)?><?php endif; ?>

    <div class="card">
      <h2>1. 关联 LinkTo 客户端</h2>
      <div style="display:flex;gap:10px;flex-wrap:wrap">
        <form method="post"><?=csrf_field()?><input type="hidden" name="act" value="issue_pair"><button class="btn btn-primary">生成 60 秒配对码</button></form>
        <form method="post"><?=csrf_field()?><input type="hidden" name="act" value="send_test"><button class="btn btn-ghost">发一条测试通知</button></form>
      </div>
      <?php if ($paired): ?>
      <div style="margin-top:12px;padding:12px;border:1px solid var(--accent);border-radius:10px;background:var(--surface-2)">
        <div class="text-sm text-muted">LinkTo 配对码（60 秒有效）：</div>
        <div class="mono" style="font-weight:700;user-select:all;margin:4px 0"><?=htmlspecialchars($paired['code'])?></div>
      </div>
      <?php endif; ?>
    </div>

    <div class="card">
      <h2>2. 最近通知与发布确认队列（<?=count($items)?>）</h2>
      <?php if (!$items): ?>
      <?=empty_state('暂无待处理通知', '新草稿入库、订单成交或点击上方测试按钮后，通知与预览链接会出现在这里。', '发一条测试通知', '/plugin-admin/connector-linkto')?>
      <?php else: ?>
      <table>
        <thead><tr><th>类型</th><th>标题与摘要</th><th>状态</th><th>时间</th></tr></thead>
        <tbody>
          <?php foreach (array_slice($items, 0, 20) as $it): ?>
          <tr>
            <td><span class="badge badge-gray"><?=htmlspecialchars((string)($it['kind'] ?? 'notice'))?></span></td>
            <td><strong><?=htmlspecialchars((string)($it['title'] ?? ''))?></strong><div class="text-sm text-muted"><?=htmlspecialchars((string)($it['summary'] ?? ''))?></div></td>
            <td><span class="badge <?=($it['status'] ?? '') === 'approved' ? 'badge-green' : 'badge-gray'?>"><?=htmlspecialchars((string)($it['status'] ?? 'pending'))?></span></td>
            <td class="text-sm text-muted"><?=htmlspecialchars((string)($it['created_at'] ?? ''))?></td>
          </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
      <?php endif; ?>
    </div>
    <?php
});
