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

// ① 配对兑换
PluginSystem::register_api_route($PID, 'POST', 'pair/redeem', function (array $req) use ($PID) {
    $res = FamilyBridge::redeemPairingCode($PID, trim((string)($req['body']['code'] ?? '')), trim((string)($req['body']['device'] ?? 'LinkTo')));
    if (empty($res['ok'])) return PluginApiResponse::error((string)($res['error'] ?? '配对失败'), 401);
    return PluginApiResponse::json($res);
}, ['auth' => 'none']);

// ② LinkTo 客户端拉取待处理通知与发布审批队列（Bearer PAT）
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
    return PluginApiResponse::json(['items' => array_slice($list, 0, 50), 'total' => count($list)]);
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
    $tType = (string)($target['target_type'] ?? '');
    $tId = (string)($target['target_id'] ?? '');

    if ($decision === 'approve_publish' && $tType === 'article' && $tId !== '') {
        $artFile = DATA_DIR . '/articles/index.json';
        if (is_file($artFile)) {
            json_update($artFile, function (array $arts) use ($tId, &$publishedArticle): array {
                foreach ($arts as $i => $a) {
                    if (is_array($a) && (string)($a['id'] ?? '') === $tId) {
                        $arts[$i]['status'] = 'published';
                        $arts[$i]['updated_at'] = date('Y-m-d H:i:s');
                        $publishedArticle = true;
                        break;
                    }
                }
                return $arts;
            });
        }
        EventBus::publish('content.published', ['article_id' => $tId, 'via' => 'linkto'], 'plugin:connector-linkto');
    } elseif ($tType === 'ai_decision' && $tId !== '' && in_array($decision, ['approve_publish', 'approve_decision', 'reject_draft', 'reject_decision'], true)) {
        $ulLib = __DIR__ . '/../../lib/UserLoopNative.php';
        if (is_file($ulLib)) {
            require_once $ulLib;
            $op = 'linkto:' . $device;
            if (in_array($decision, ['approve_publish', 'approve_decision'], true) && function_exists('ul_decision_approve')) {
                $decisionResult = ul_decision_approve($tId, $op, $note !== '' ? $note : 'Approved via LinkTo');
            } elseif (in_array($decision, ['reject_draft', 'reject_decision'], true) && function_exists('ul_decision_reject')) {
                $decisionResult = ul_decision_reject($tId, $op, $note !== '' ? $note : 'Rejected via LinkTo');
            }
        }
    }

    if (class_exists('AuditLog')) {
        AuditLog::log('linkto_action', 'connector', [
            'notice_id'   => $id,
            'decision'    => $decision,
            'target_type' => $tType,
            'target_id'   => $tId,
            'device'      => $device,
        ]);
    }

    return [
        'ok'                => true,
        'id'                => $id,
        'status'            => $target['status'],
        'published_article' => $publishedArticle,
        'decision_result'   => $decisionResult,
    ];
}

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
