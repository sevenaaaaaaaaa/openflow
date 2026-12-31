<?php
declare(strict_types=1);
/**
 * 洞澜 inFlow × CDP 洞察 — 原生内嵌工作台
 *
 * 将外部情报流、14 天效果验证闭环、CDP 事件出站与 inFlow 双向 HMAC 通道
 * 直接融合到「洞察中心」（/insights）与「CDP 数据中台」（/cdp?tab=inflow），
 * 同时兼容 /plugin-admin/insight-flow 独立访问（复用同一渲染器，零重复代码）。
 */

require_once __DIR__ . '/PluginSDK.php';
require_once __DIR__ . '/EventBus.php';
require_once __DIR__ . '/FamilyBridge.php';
require_once __DIR__ . '/InsightStore.php';
require_once __DIR__ . '/CdpProfileStore.php';
require_once __DIR__ . '/EventStore.php';

if (is_file(__DIR__ . '/../plugins/insight-flow/functions.php')) {
    require_once __DIR__ . '/../plugins/insight-flow/functions.php';
}

function inflow_verifications_path(): string {
    return function_exists('insight_flow_verifications_file')
        ? insight_flow_verifications_file()
        : (DATA_DIR . '/plugins/insight-flow/verifications.json');
}

/**
 * 将一条洞察提升为「今日主线 + 14 天效果验证跟踪项」（插件未启用时也原生可用）。
 *
 * @return array<string,mixed>
 */
function inflow_promote_action(string $insightId, string $title, string $recommendedAction = '', string $severity = 'medium'): array {
    if (function_exists('insight_flow_promote_action')) {
        return insight_flow_promote_action($insightId, $title, $recommendedAction, $severity);
    }
    $id = 'act_' . bin2hex(random_bytes(6));
    $rec = [
        'action_id'          => $id,
        'insight_id'         => $insightId,
        'title'              => $title,
        'recommended_action' => $recommendedAction,
        'severity'           => $severity,
        'status'             => 'pending_verify',
        'created_at'         => date('c'),
        'verify_due_at'      => date('c', time() + 14 * 86400),
        'verified_at'        => '',
    ];
    json_update(inflow_verifications_path(), static function (array $list) use ($rec): array {
        array_unshift($list, $rec);
        return array_slice($list, 0, 200);
    });
    EventBus::publish('insight.high_priority', $rec, 'plugin:insight-flow', 'if_promote:' . $insightId);
    return $rec;
}

/**
 * 二期 6：从洞察卡一键「建选题」——真实落库 MFlow 生产看板任务并挂入 14 天验证。
 *
 * @return array<string,mixed>
 */
function inflow_create_topic_from_insight(string $insightId, string $title, string $recommendedAction = '', string $severity = 'medium'): array {
    $title = trim($title);
    if ($insightId === '' || $title === '') {
        return ['ok' => false, 'error' => 'missing_insight_or_title'];
    }
    if (!function_exists('mflow_task_upsert') && is_file(__DIR__ . '/MFlowFactory.php')) {
        require_once __DIR__ . '/MFlowFactory.php';
    }
    if (!function_exists('mflow_task_upsert')) {
        return ['ok' => false, 'error' => 'mflow_unavailable'];
    }
    $taskRes = mflow_task_upsert([
        'title'     => $title,
        'stage'     => 'queued',
        'priority'  => $severity === 'high' ? 'high' : 'normal',
        'source'    => 'inflow_insight',
        'source_id' => $insightId,
        'excerpt'   => $recommendedAction !== '' ? ('洞察建议：' . $recommendedAction) : '',
    ]);
    if (empty($taskRes['ok'])) {
        return ['ok' => false, 'error' => (string)($taskRes['error'] ?? 'task_create_failed')];
    }
    $taskId = (string)($taskRes['task']['id'] ?? ($taskRes['id'] ?? ''));
    $verif = inflow_promote_action($insightId, $title, $recommendedAction !== '' ? $recommendedAction : '已转入 MFlow 选题看板', $severity);
    // 把 task_id 挂到验证记录上，方便到期自动结算核对分发/发布事实
    if ($taskId !== '' && !empty($verif['action_id'])) {
        json_update(inflow_verifications_path(), static function (array $list) use ($verif, $taskId): array {
            foreach ($list as $i => $row) {
                if (is_array($row) && (string)($row['action_id'] ?? '') === (string)$verif['action_id']) {
                    $list[$i]['kind'] = 'topic';
                    $list[$i]['task_id'] = $taskId;
                    break;
                }
            }
            return $list;
        });
    }
    return ['ok' => true, 'task_id' => $taskId, 'action_id' => (string)($verif['action_id'] ?? ''), 'url' => '/flow?tab=board'];
}

/**
 * 二期 6：从洞察卡一键「建触达」——真实创建 UserLoop 增长 Loop 并挂入 14 天验证。
 *
 * @return array<string,mixed>
 */
function inflow_create_reach_from_insight(string $insightId, string $title, string $recommendedAction = '', string $severity = 'medium', string $operator = 'admin'): array {
    $title = trim($title);
    if ($insightId === '' || $title === '') {
        return ['ok' => false, 'error' => 'missing_insight_or_title'];
    }
    if (!function_exists('ulo_loop_create') && is_file(__DIR__ . '/UserLoopEngine.php')) {
        require_once __DIR__ . '/UserLoopEngine.php';
    }
    if (!function_exists('ulo_loop_create')) {
        return ['ok' => false, 'error' => 'userloop_unavailable'];
    }
    $body = $recommendedAction !== ''
        ? "你好 {name}，\n\n{$recommendedAction}"
        : "你好 {name}，\n\n关于「{$title}」，我们为你准备了最新更新与实用资料。";
    $loopRes = ulo_loop_create([
        'name'        => mb_substr($title, 0, 60),
        'source'      => 'inflow_insight',
        'audience'    => ['type' => 'active_unpurchased', 'days' => 30],
        'action'      => ['type' => 'send_email', 'subject' => $title, 'body' => $body],
        'goal_event'  => 'purchase',
        'window_days' => 14,
    ], $operator);
    if (empty($loopRes['ok'])) {
        return ['ok' => false, 'error' => (string)($loopRes['error'] ?? 'loop_create_failed')];
    }
    $loopId = (string)($loopRes['loop']['id'] ?? '');
    $verif = inflow_promote_action($insightId, $title, $recommendedAction !== '' ? $recommendedAction : '已转入 UserLoop 增长触达', $severity);
    if ($loopId !== '' && !empty($verif['action_id'])) {
        json_update(inflow_verifications_path(), static function (array $list) use ($verif, $loopId): array {
            foreach ($list as $i => $row) {
                if (is_array($row) && (string)($row['action_id'] ?? '') === (string)$verif['action_id']) {
                    $list[$i]['kind'] = 'reach';
                    $list[$i]['loop_id'] = $loopId;
                    break;
                }
            }
            return $list;
        });
    }
    return ['ok' => true, 'loop_id' => $loopId, 'action_id' => (string)($verif['action_id'] ?? ''), 'url' => '/automation?tab=loop'];
}

/**
 * 二期 8：14 天验证项到期自动结算（供 FlowCron 定时调用或手动触发）。
 *
 * 核对下游真实业务事实：
 *   1. 关联 UserLoop（loop_id）已有已结案轮次（effective / ineffective）→ 直接沿用其真实结论
 *   2. 关联 ActionExecutor（of_action_executions）已结案 → 沿用其真实结论
 *   3. 关联 MFlow 任务（task_id 或 source_id=insight_id）已发布且分发回流有访问/转化 → 判 effective
 *   4. 若到期仍无上述有效证据 → 自动结算为 ineffective（标记 auto_settled=true 并写明原因）
 *
 * @return array{ok:bool,checked:int,settled:int,effective:int,ineffective:int,items:list<array<string,mixed>>}
 */
function inflow_settle_due_verifications(?int $nowTs = null, bool $force = false): array {
    $now = $nowTs ?? time();
    $path = inflow_verifications_path();
    $list = json_read($path);
    if (!is_array($list) || !$list) {
        return ['ok' => true, 'checked' => 0, 'settled' => 0, 'effective' => 0, 'ineffective' => 0, 'items' => []];
    }

    $checked = 0;
    $settled = [];
    $effectiveCount = 0;
    $ineffectiveCount = 0;
    $dirty = false;

    foreach ($list as $i => $row) {
        if (!is_array($row) || (string)($row['status'] ?? '') !== 'pending_verify') continue;
        $checked++;
        $dueTs = strtotime((string)($row['verify_due_at'] ?? '')) ?: 0;
        $isDue = $force || ($dueTs > 0 && $now >= $dueTs);

        $verdict = '';
        $reason = '';

        // 证据 1：关联 UserLoop 轮次回验结论
        $loopId = trim((string)($row['loop_id'] ?? ''));
        if ($loopId !== '') {
            try {
                if (!function_exists('ulo_loop_rounds') && is_file(__DIR__ . '/UserLoopEngine.php')) {
                    require_once __DIR__ . '/UserLoopEngine.php';
                }
                if (function_exists('ulo_loop_rounds')) {
                    foreach (ulo_loop_rounds($loopId, 10) as $rd) {
                        $rs = (string)($rd['status'] ?? '');
                        if ($rs === 'effective') {
                            $verdict = 'effective';
                            $reason = '关联 UserLoop 轮次已回验有效：' . (string)($rd['note'] ?? '');
                            break;
                        }
                        if ($rs === 'ineffective' && $isDue) {
                            $verdict = 'ineffective';
                            $reason = '关联 UserLoop 轮次回验未达预期：' . (string)($rd['note'] ?? '');
                        }
                    }
                }
            } catch (\Throwable $e) {}
        }

        // 证据 2：关联 ActionExecutor 执行核验结论
        $aid = trim((string)($row['action_id'] ?? ''));
        if ($verdict === '' && $aid !== '') {
            try {
                $t = Database::query("SELECT name FROM sqlite_master WHERE type='table' AND name='of_action_executions' LIMIT 1");
                if ($t) {
                    $aeRows = Database::query(
                        "SELECT status, verify_note FROM of_action_executions WHERE decision_id = ? OR target_ref = ? ORDER BY executed_at DESC LIMIT 3",
                        [$aid, (string)($row['insight_id'] ?? '')]
                    );
                    foreach ($aeRows as $ar) {
                        $as = (string)($ar['status'] ?? '');
                        if ($as === 'verified_effective') {
                            $verdict = 'effective';
                            $reason = '关联执行核验有效：' . (string)($ar['verify_note'] ?? '');
                            break;
                        }
                        if ($as === 'verified_ineffective' && $isDue) {
                            $verdict = 'ineffective';
                            $reason = '关联执行核验未达预期：' . (string)($ar['verify_note'] ?? '');
                        }
                    }
                }
            } catch (\Throwable $e) {}
        }

        // 证据 3：关联 MFlow 任务已发布且分发效果回流有访问/线索/转化
        $taskId = trim((string)($row['task_id'] ?? ''));
        $iid = trim((string)($row['insight_id'] ?? ''));
        if ($verdict === '' && ($taskId !== '' || $iid !== '')) {
            try {
                if (!function_exists('mflow_task_get') && is_file(__DIR__ . '/MFlowFactory.php')) {
                    require_once __DIR__ . '/MFlowFactory.php';
                }
                if (function_exists('mflow_factory_ensure')) {
                    mflow_factory_ensure();
                    $tRow = null;
                    if ($taskId !== '' && function_exists('mflow_task_get')) {
                        $tRow = mflow_task_get($taskId);
                    } elseif ($iid !== '') {
                        $found = Database::query("SELECT * FROM mf_tasks WHERE source_id = ? LIMIT 1", [$iid]);
                        if ($found) $tRow = $found[0];
                    }
                    if (is_array($tRow) && (string)($tRow['stage'] ?? '') === 'published') {
                        $tid = (string)$tRow['id'];
                        $dists = function_exists('mflow_distribution_list') ? mflow_distribution_list(['task_id' => $tid, 'project_id' => '*'], 50) : [];
                        $totVisits = 0; $totConv = 0; $totLeads = 0;
                        foreach ($dists as $d) {
                            $m = is_array($d['metrics'] ?? null) ? $d['metrics'] : [];
                            $totVisits += (int)($m['visits'] ?? 0) + (int)($m['opens'] ?? 0) + (int)($m['clicks'] ?? 0);
                            $totLeads += (int)($m['leads'] ?? 0);
                            $totConv += (int)($m['conversions'] ?? 0);
                        }
                        if ($totConv > 0 || $totLeads > 0 || $totVisits > 0) {
                            $verdict = 'effective';
                            $reason = "关联 MFlow 内容已发布并产生分发效果（访问/互动 {$totVisits} · 线索 {$totLeads} · 转化 {$totConv}）";
                        }
                    }
                }
            } catch (\Throwable $e) {}
        }

        // 到期仍无正向证据 → 自动结算为 ineffective
        if ($verdict === '' && $isDue) {
            $verdict = 'ineffective';
            $reason = '14 天验证期满，未检测到关联触达/内容产生有效转化，自动结算为未达预期';
        }

        if ($verdict !== '') {
            $list[$i]['status'] = $verdict;
            $list[$i]['verified_at'] = gmdate('Y-m-d\TH:i:s\Z', $now);
            $list[$i]['auto_settled'] = true;
            $list[$i]['settlement_note'] = $reason;
            $dirty = true;
            if ($verdict === 'effective') $effectiveCount++;
            else $ineffectiveCount++;
            $settled[] = [
                'action_id'  => $aid,
                'insight_id' => $iid,
                'status'     => $verdict,
                'reason'     => $reason,
            ];

            try {
                EventBus::publish('action.completed', [
                    'action_id'    => $aid,
                    'insight_id'   => $iid,
                    'status'       => $verdict,
                    'auto_settled' => true,
                    'reason'       => $reason,
                ], 'plugin:insight-flow');
            } catch (\Throwable $e) {}

            // 若配置了远端 inFlow 出站，自动回传验证结论
            try {
                $p = plugin('insight-flow');
                if ($iid !== '' && function_exists('insight_flow_outbound_ready') && insight_flow_outbound_ready($p)) {
                    $env = insight_flow_feedback_envelope(
                        ['insight_id' => $iid, 'action_id' => $aid, 'status' => $verdict, 'note' => $reason],
                        (string)$p->get('workspace_id', 'default')
                    );
                    if ($env) insight_flow_send($p, $env);
                }
            } catch (\Throwable $e) {}
        }
    }

    if ($dirty) {
        json_write($path, $list);
    }

    return [
        'ok'          => true,
        'checked'     => $checked,
        'settled'     => count($settled),
        'effective'   => $effectiveCount,
        'ineffective' => $ineffectiveCount,
        'items'       => $settled,
    ];
}

/**
 * 处理 inFlow 洞察工作台 POST 表单动作（配置保存 / 推入主线 / 14 天验证回流）。
 *
 * @return array{msg:string,type:string}
 */
function inflow_handle_post(): array {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        return ['msg' => '', 'type' => 'success'];
    }
    $act = (string)($_POST['if_act'] ?? $_POST['act'] ?? '');
    if (!in_array($act, ['save_cfg', 'promote', 'verify', 'create_topic', 'create_reach', 'settle_due'], true)) {
        return ['msg' => '', 'type' => 'success'];
    }
    csrf_verify();
    $p = plugin('insight-flow');

    if ($act === 'save_cfg') {
        $p->set('if_url', rtrim(trim((string)($_POST['if_url'] ?? '')), '/'));
        $p->set('if_secret', trim((string)($_POST['if_secret'] ?? '')));
        $p->set('if_api_key', trim((string)($_POST['if_api_key'] ?? '')));
        $p->set('workspace_id', trim((string)($_POST['workspace_id'] ?? 'default')) ?: 'default');
        $p->set('embed_url', trim((string)($_POST['embed_url'] ?? '/svc/inflow/console')));
        if (isset($_POST['push_switches_present'])) {
            $p->set('push_cdp_events', !empty($_POST['push_cdp_events']));
            $p->set('push_orders', !empty($_POST['push_orders']));
        }
        $out = ['msg' => 'CDP × inFlow 情报通道配置已保存。', 'type' => 'success'];
    } elseif ($act === 'promote' && !empty($_POST['insight_id'])) {
        inflow_promote_action(
            (string)$_POST['insight_id'],
            (string)($_POST['title'] ?? ''),
            (string)($_POST['recommended_action'] ?? ''),
            (string)($_POST['severity'] ?? 'high')
        );
        $out = ['msg' => '已加入今日主线并启动 14 天效果验证窗口。', 'type' => 'success'];
    } elseif ($act === 'create_topic' && !empty($_POST['insight_id'])) {
        $tr = inflow_create_topic_from_insight(
            (string)$_POST['insight_id'],
            (string)($_POST['title'] ?? ''),
            (string)($_POST['recommended_action'] ?? ''),
            (string)($_POST['severity'] ?? 'high')
        );
        $out = !empty($tr['ok'])
            ? ['msg' => '已从洞察创建 MFlow 选题任务（' . (string)$tr['task_id'] . '）并纳入 14 天验证，可前往内容生产看板查看。', 'type' => 'success']
            : ['msg' => '建选题失败：' . (string)($tr['error'] ?? ''), 'type' => 'error'];
    } elseif ($act === 'create_reach' && !empty($_POST['insight_id'])) {
        $rr = inflow_create_reach_from_insight(
            (string)$_POST['insight_id'],
            (string)($_POST['title'] ?? ''),
            (string)($_POST['recommended_action'] ?? ''),
            (string)($_POST['severity'] ?? 'high'),
            (string)($_SESSION['admin_user'] ?? 'admin')
        );
        $out = !empty($rr['ok'])
            ? ['msg' => '已从洞察创建 UserLoop 触达 Loop（' . (string)$rr['loop_id'] . '）并纳入 14 天验证，可前往自动化 Loop 中心运行。', 'type' => 'success']
            : ['msg' => '建触达失败：' . (string)($rr['error'] ?? ''), 'type' => 'error'];
    } elseif ($act === 'settle_due') {
        $sr = inflow_settle_due_verifications();
        $out = ['msg' => '验证结算完成：检查 ' . (int)$sr['checked'] . ' 项，自动结算 ' . (int)$sr['settled'] . ' 项（有效 ' . (int)$sr['effective'] . ' · 未达预期 ' . (int)$sr['ineffective'] . '）。', 'type' => 'success'];
    } elseif ($act === 'verify' && !empty($_POST['action_id'])) {
        $aid = (string)$_POST['action_id'];
        $st = in_array((string)($_POST['status'] ?? ''), ['effective', 'ineffective', 'dismissed'], true)
            ? (string)$_POST['status']
            : 'effective';
        $iid = '';
        json_update(inflow_verifications_path(), static function (array $list) use ($aid, $st, &$iid): array {
            foreach ($list as $i => $row) {
                if (is_array($row) && (string)($row['action_id'] ?? '') === $aid) {
                    $list[$i]['status'] = $st;
                    $list[$i]['verified_at'] = date('c');
                    $iid = (string)($row['insight_id'] ?? '');
                    break;
                }
            }
            return $list;
        });
        EventBus::publish('action.completed', ['action_id' => $aid, 'insight_id' => $iid, 'status' => $st], 'plugin:insight-flow');
        if ($iid !== '' && function_exists('insight_flow_outbound_ready') && insight_flow_outbound_ready($p)) {
            $env = insight_flow_feedback_envelope(
                ['insight_id' => $iid, 'action_id' => $aid, 'status' => $st],
                (string)$p->get('workspace_id', 'default')
            );
            if ($env) insight_flow_send($p, $env);
        }
        $out = ['msg' => '验证结果已记录并回流。', 'type' => 'success'];
    } else {
        $out = ['msg' => '', 'type' => 'success'];
    }

    if (function_exists('admin_workspace_prg')) {
        admin_workspace_prg($out['type'], $out['msg']);
    }
    return $out;
}

/**
 * 汇总 CDP 底座与 inFlow 洞察关键指标。
 *
 * @return array{profiles:int,events:int,insights:int,pending_verifs:int,outbound_ready:bool}
 */
function inflow_cdp_metrics(): array {
    $p = plugin('insight-flow');
    $insights = insight_store_list([], 200);
    $verifs = json_read(inflow_verifications_path());
    $pending = count(array_filter($verifs, static fn($v): bool => is_array($v) && (string)($v['status'] ?? '') === 'pending_verify'));
    $outbound = function_exists('insight_flow_outbound_ready') ? insight_flow_outbound_ready($p) : false;
    return [
        'profiles'       => function_exists('cdp_profile_count') ? cdp_profile_count() : 0,
        'events'         => class_exists('EventStore') ? EventStore::count() : 0,
        'insights'       => count($insights),
        'pending_verifs' => $pending,
        'outbound_ready' => $outbound,
    ];
}

/**
 * 渲染 inFlow 情报与 14 天验证工作台。
 *
 * @param array{
 *   base_url?:string,
 *   sub_param?:string,
 *   sub?:string,
 *   fixed_query?:array<string,string>,
 *   embedded?:bool,
 *   render_tabs?:bool,
 *   post_result?:array{msg:string,type:string}
 * } $opts
 */
function inflow_render_workspace(array $opts = []): void {
    $baseUrl = (string)($opts['base_url'] ?? '/insights');
    $subParam = (string)($opts['sub_param'] ?? 'sub');
    $fixedQuery = is_array($opts['fixed_query'] ?? null) ? $opts['fixed_query'] : [];
    $embedded = (bool)($opts['embedded'] ?? true);
    $renderTabs = (bool)($opts['render_tabs'] ?? !$embedded);

    $mkUrl = static function (array $params = []) use ($baseUrl, $fixedQuery): string {
        $q = array_merge($fixedQuery, $params);
        $q = array_filter($q, static fn($v) => $v !== '' && $v !== null);
        if (!$q) return $baseUrl;
        $sep = str_contains($baseUrl, '?') ? '&' : '?';
        return $baseUrl . $sep . http_build_query($q);
    };

    $postRes = is_array($opts['post_result'] ?? null) ? $opts['post_result'] : inflow_handle_post();
    $msg = $postRes['msg'];
    $msgType = $postRes['type'];

    $p = plugin('insight-flow');
    $sub = (string)($opts['sub'] ?? $_GET[$subParam] ?? 'feed');
    if (!in_array($sub, ['feed', 'verify', 'console', 'config'], true)) {
        $sub = 'feed';
    }
    $insights = insight_store_list([], 30);
    $verifs = json_read(inflow_verifications_path());
    $embedUrl = (string)$p->get('embed_url', '/svc/inflow/console');
    $ifUrl = function_exists('insight_flow_cfg') ? insight_flow_cfg($p, 'if_url') : (string)$p->get('if_url', '');
    $ifSecret = function_exists('insight_flow_cfg') ? insight_flow_cfg($p, 'if_secret') : (string)$p->get('if_secret', '');
    $ifApiKey = function_exists('insight_flow_cfg') ? insight_flow_cfg($p, 'if_api_key') : (string)$p->get('if_api_key', '');
    $metrics = inflow_cdp_metrics();
    ?>
    <?php if (!$embedded): ?>
    <div class="of-flow-head" data-provider="insight-flow">
      <div>
        <h1>洞澜 inFlow · CDP 洞察与 14 天验证</h1>
        <p class="sub">以 OpenFlow CDP 事件、画像与成交真相为底座，将内外部洞察统一推入今日主线与 14 天效果验证闭环。</p>
      </div>
      <div style="display:flex;gap:6px;flex-wrap:wrap">
        <?php if (function_exists('admin_workspace_can') && admin_workspace_can('insights')): ?>
        <a class="btn btn-ghost btn-sm" href="/cdp">CDP 数据中台</a>
        <a class="btn btn-ghost btn-sm" href="/insights">洞察中心 →</a>
        <?php endif; ?>
      </div>
    </div>
    <?php endif; ?>

    <?php if ($renderTabs): ?>
    <nav class="of-flow-tabs" data-provider="insight-flow">
      <a class="of-flow-tab <?=$sub === 'feed' ? 'on' : ''?>" href="<?=htmlspecialchars($mkUrl([$subParam => 'feed']))?>">外部情报流 (<?=count($insights)?>)</a>
      <a class="of-flow-tab <?=$sub === 'verify' ? 'on' : ''?>" href="<?=htmlspecialchars($mkUrl([$subParam => 'verify']))?>">14 天验证队列 (<?=count($verifs)?>)</a>
      <a class="of-flow-tab <?=$sub === 'console' ? 'on' : ''?>" href="<?=htmlspecialchars($mkUrl([$subParam => 'console']))?>">inFlow 控制台</a>
      <a class="of-flow-tab <?=$sub === 'config' ? 'on' : ''?>" href="<?=htmlspecialchars($mkUrl([$subParam => 'config']))?>">CDP × inFlow 通道</a>
    </nav>
    <?php endif; ?>

    <?php if ($msg): ?><?=msg($msgType, $msg)?><?php endif; ?>

    <?php if ($sub === 'feed'): ?>
      <div class="of-flow-kpis" data-provider="insight-flow">
        <div class="of-flow-kpi"><div class="k-l">CDP 画像底座</div><div class="k-v"><?=number_format($metrics['profiles'])?></div></div>
        <div class="of-flow-kpi"><div class="k-l">CDP 行为事件</div><div class="k-v"><?=number_format($metrics['events'])?></div></div>
        <div class="of-flow-kpi"><div class="k-l">已汇入洞察</div><div class="k-v"><?=$metrics['insights']?></div></div>
        <div class="of-flow-kpi"><div class="k-l">待 14 天验证</div><div class="k-v"><?=$metrics['pending_verifs']?></div></div>
      </div>
      <div class="card">
        <div style="display:flex;justify-content:space-between;align-items:center;gap:8px;flex-wrap:wrap;margin-bottom:10px">
          <h2 style="margin:0">最新情报洞察（CDP × inFlow）</h2>
          <span class="badge <?=$metrics['outbound_ready'] ? 'badge-green' : 'badge-gray'?>"><?=$metrics['outbound_ready'] ? 'CDP 出站已连通' : '本地 CDP 模式'?></span>
        </div>
        <?php if (!$insights): ?>
          <?=empty_state('暂无缓存的外部洞察', '在「CDP × inFlow 通道」配置 inFlow 地址与 Secret 后，CDP 行为/成交事件会自动流向 inFlow，外部趋势与高优洞察会自动汇入这里。', '前往通道配置', $mkUrl([$subParam => 'config']))?>
        <?php else: ?>
        <table>
          <thead><tr><th>级别</th><th>洞察标题</th><th>推荐动作</th><th>操作</th></tr></thead>
          <tbody>
            <?php foreach ($insights as $ins): ?>
            <tr>
              <td><span class="badge badge-gray"><?=htmlspecialchars((string)($ins['severity'] ?? 'info'))?></span></td>
              <td><strong><?=htmlspecialchars((string)($ins['title'] ?? $ins['insight_id'] ?? ''))?></strong><div class="text-sm text-muted"><?=htmlspecialchars(mb_substr((string)($ins['summary'] ?? ''), 0, 120))?></div></td>
              <td class="text-sm"><?=htmlspecialchars((string)($ins['recommended_action'] ?? '-'))?></td>
              <td style="white-space:nowrap">
                <form method="post" action="<?=htmlspecialchars($mkUrl([$subParam => 'feed']))?>" style="display:inline">
                  <?=csrf_field()?>
                  <input type="hidden" name="if_act" value="create_topic">
                  <input type="hidden" name="insight_id" value="<?=htmlspecialchars((string)($ins['insight_id'] ?? ''))?>">
                  <input type="hidden" name="title" value="<?=htmlspecialchars((string)($ins['title'] ?? ''))?>">
                  <input type="hidden" name="recommended_action" value="<?=htmlspecialchars((string)($ins['recommended_action'] ?? ''))?>">
                  <input type="hidden" name="severity" value="<?=htmlspecialchars((string)($ins['severity'] ?? 'high'))?>">
                  <button class="btn btn-primary btn-sm">建选题</button>
                </form>
                <form method="post" action="<?=htmlspecialchars($mkUrl([$subParam => 'feed']))?>" style="display:inline">
                  <?=csrf_field()?>
                  <input type="hidden" name="if_act" value="create_reach">
                  <input type="hidden" name="insight_id" value="<?=htmlspecialchars((string)($ins['insight_id'] ?? ''))?>">
                  <input type="hidden" name="title" value="<?=htmlspecialchars((string)($ins['title'] ?? ''))?>">
                  <input type="hidden" name="recommended_action" value="<?=htmlspecialchars((string)($ins['recommended_action'] ?? ''))?>">
                  <input type="hidden" name="severity" value="<?=htmlspecialchars((string)($ins['severity'] ?? 'high'))?>">
                  <button class="btn btn-secondary btn-sm">建触达</button>
                </form>
                <form method="post" action="<?=htmlspecialchars($mkUrl([$subParam => 'feed']))?>" style="display:inline">
                  <?=csrf_field()?>
                  <input type="hidden" name="if_act" value="promote">
                  <input type="hidden" name="insight_id" value="<?=htmlspecialchars((string)($ins['insight_id'] ?? ''))?>">
                  <input type="hidden" name="title" value="<?=htmlspecialchars((string)($ins['title'] ?? ''))?>">
                  <input type="hidden" name="recommended_action" value="<?=htmlspecialchars((string)($ins['recommended_action'] ?? ''))?>">
                  <input type="hidden" name="severity" value="<?=htmlspecialchars((string)($ins['severity'] ?? 'high'))?>">
                  <button class="btn btn-ghost btn-sm">推入主线 & 14 天验证</button>
                </form>
              </td>
            </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
        <?php endif; ?>
      </div>
    <?php elseif ($sub === 'verify'): ?>
      <div class="card" data-provider="insight-flow">
        <div style="display:flex;justify-content:space-between;align-items:center;gap:8px;flex-wrap:wrap;margin-bottom:10px">
          <h2 style="margin:0">14 天效果验证队列</h2>
          <form method="post" action="<?=htmlspecialchars($mkUrl([$subParam => 'verify']))?>" style="margin:0">
            <?=csrf_field()?>
            <input type="hidden" name="if_act" value="settle_due">
            <button class="btn btn-ghost btn-sm">↻ 立即结算到期验证</button>
          </form>
        </div>
        <?php if (!$verifs): ?>
          <?=empty_state('暂无待验证动作', '从「外部情报流」把高优洞察推入主线后，系统会自动创建 14 天验证窗口并在确认后回流给 CDP 与 inFlow。', '查看外部情报流', $mkUrl([$subParam => 'feed']))?>
        <?php else: ?>
        <table>
          <thead><tr><th>洞察动作</th><th>到期日</th><th>状态</th><th>回传验证</th></tr></thead>
          <tbody>
            <?php foreach ($verifs as $v): ?>
            <tr>
              <td><strong><?=htmlspecialchars((string)($v['title'] ?? ''))?></strong><div class="text-sm text-muted"><?=htmlspecialchars((string)($v['recommended_action'] ?? ''))?></div></td>
              <td class="text-sm text-muted"><?=htmlspecialchars(substr((string)($v['verify_due_at'] ?? ''), 0, 10))?></td>
              <td><span class="badge <?=($v['status'] ?? '') === 'effective' ? 'badge-green' : 'badge-gray'?>"><?=htmlspecialchars((string)($v['status'] ?? ''))?></span></td>
              <td style="white-space:nowrap">
                <form method="post" action="<?=htmlspecialchars($mkUrl([$subParam => 'verify']))?>" style="display:inline"><?=csrf_field()?><input type="hidden" name="if_act" value="verify"><input type="hidden" name="action_id" value="<?=htmlspecialchars((string)($v['action_id'] ?? ''))?>"><input type="hidden" name="status" value="effective"><button class="btn btn-primary btn-sm">有效</button></form>
                <form method="post" action="<?=htmlspecialchars($mkUrl([$subParam => 'verify']))?>" style="display:inline"><?=csrf_field()?><input type="hidden" name="if_act" value="verify"><input type="hidden" name="action_id" value="<?=htmlspecialchars((string)($v['action_id'] ?? ''))?>"><input type="hidden" name="status" value="ineffective"><button class="btn btn-ghost btn-sm">无效</button></form>
              </td>
            </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
        <?php endif; ?>
      </div>
    <?php elseif ($sub === 'console'): ?>
      <div data-provider="insight-flow">
        <?=FamilyBridge::renderEmbeddedHost('insight-flow', $embedUrl, ['title' => '洞澜 inFlow 情报台', 'min_height' => 760])?>
      </div>
    <?php else: ?>
      <div class="card" data-provider="insight-flow">
        <h2>CDP × inFlow 双向 HMAC 通道配置</h2>
        <p class="sub">OpenFlow CDP 自动将行为事件（<code>cdp.event</code>）、分群变更、表单线索（<code>cdp.lead</code>）与成交订单（<code>cdp.order</code>）经 HMAC-SHA256 签名推送至 inFlow，再将高优洞察与 14 天验证闭环回写本地。</p>
        <form method="post" action="<?=htmlspecialchars($mkUrl([$subParam => 'config']))?>">
          <?=csrf_field()?>
          <input type="hidden" name="if_act" value="save_cfg">
          <input type="hidden" name="push_switches_present" value="1">
          <div class="field"><label>inFlow 服务地址（if_url）</label><input name="if_url" value="<?=htmlspecialchars($ifUrl)?>" placeholder="http://127.0.0.1:8400 或 https://inflow.example.com"></div>
          <div class="field"><label>共享 HMAC 密钥（if_secret）</label><input type="password" name="if_secret" value="<?=htmlspecialchars($ifSecret)?>"></div>
          <div class="field"><label>回源 API Key（if_api_key）</label><input type="password" name="if_api_key" value="<?=htmlspecialchars($ifApiKey)?>"></div>
          <div class="field"><label>Workspace ID</label><input name="workspace_id" value="<?=htmlspecialchars((string)$p->get('workspace_id', 'default'))?>"></div>
          <div class="field"><label>控制台嵌入地址（embed_url）</label><input name="embed_url" value="<?=htmlspecialchars($embedUrl)?>"></div>
          <div style="display:flex;gap:16px;flex-wrap:wrap;margin:10px 0 14px">
            <label style="font-size:13px"><input type="checkbox" name="push_cdp_events" value="1" <?=$p->get('push_cdp_events', true) ? 'checked' : ''?>> 自动推送 CDP 行为与分群事件</label>
            <label style="font-size:13px"><input type="checkbox" name="push_orders" value="1" <?=$p->get('push_orders', true) ? 'checked' : ''?>> 自动推送成交订单与商机（LTV / RFM）</label>
          </div>
          <button class="btn btn-primary">保存配置</button>
        </form>
      </div>
    <?php endif; ?>
    <?php
}
