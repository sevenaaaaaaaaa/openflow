<?php
declare(strict_types=1);
/**
 * 画布流程引擎 — 可视化流程编排的执行端
 * 画布结构：nodes[]（触发器/动作/分支/延迟）+ edges[]（连线）
 * 支持：顺序、分支（条件）、并行
 *
 * ── 流程编排三件套：本文件是「可视化画布执行器」 ──
 * 关系：FlowSystem = 总事件总线（入口，接收事件并分发）；
 *       本文件 = 画布编排执行（用户拖拽配置的 nodes/edges 流程）；
 *       AutomationSystem = 营销自动化执行器（触发器+动作）。
 * 加代码指引：画布的节点类型、连线逻辑、执行顺序加这里，
 *             不要在这里加全局事件分发（归 FlowSystem）。
 */

function canvas_file(): string { return DATA_DIR . '/canvas-flows.json'; }
function canvas_get(): array { return json_read(canvas_file()); }
function canvas_save(array $flows): bool { return json_write(canvas_file(), $flows); }

// 从画布执行一个流程
function canvas_execute(array $flow, array $context): void {
    $nodes = $flow['nodes'] ?? [];
    $edges = $flow['edges'] ?? [];
    $byId = [];
    foreach ($nodes as $n) $byId[$n['id']] = $n;

    // 找到入口节点（触发器）
    $start = null;
    foreach ($nodes as $n) if (($n['type'] ?? '') === 'trigger') { $start = $n; break; }
    if (!$start) return;

    $context['_canvas_flow_id'] = (string)($flow['id'] ?? '');
    $context['_canvas_flow_name'] = (string)($flow['name'] ?? '');
    $context['_canvas_campaign_id'] = (string)($flow['campaign_id'] ?? ($context['campaign_id'] ?? ''));

    // 简单遍历：从起点沿边推进（支持条件分支与审批闸门挂起续跑）
    canvas_walk($start['id'], $byId, $edges, $context, [], 0);
}

function canvas_walk(string $nodeId, array $byId, array $edges, array $context, array $visited, int $depth): void {
    if ($depth > 20) return; // 防止死循环
    if (isset($visited[$nodeId])) return;
    $visited[$nodeId] = true;
    $node = $byId[$nodeId] ?? null;
    if (!$node) return;

    switch ($node['type']) {
        case 'trigger':
            break; // 触发器本身不做事
        case 'send_email':
            canvas_send_email($node, $context);
            break;
        case 'delay':
            // 延时：记录断点后停止推进（此前 break 后会继续走下一个节点，延时等于没生效）
            $nextIds = [];
            foreach ($edges as $e) {
                if (($e['from'] ?? '') === $nodeId && empty($e['condition'])) $nextIds[] = (string)$e['to'];
            }
            canvas_schedule_delay($node, $context, $nextIds);
            return;
        case 'condition':
            // 条件节点：根据条件决定走哪条边（支持多条件 rules[] AND/OR）
            $ok = canvas_eval_condition($node, $context);
            foreach ($edges as $e) {
                if ($e['from'] === $nodeId && ($e['condition'] ?? 'true') === ($ok ? 'true' : 'false')) {
                    canvas_walk($e['to'], $byId, $edges, $context, $visited, $depth + 1);
                }
            }
            return;
        case 'split':
            // A/B 分流 + 灰度：按 rollout 比例放量，未放量走 default；放量内按 variant_a 比例分 A/B
            $path = canvas_split_next($node, $edges, $nodeId, $context);
            if ($path) canvas_walk($path, $byId, $edges, $context, $visited, $depth + 1);
            return;
        case 'notify':
            notify('画布流程', $node['title'] ?? '流程通知', $context['email'] ?? '', $node['link'] ?? '');
            break;
        case 'tag':      canvas_action_tag($node, $context); break;
        case 'score':    canvas_action_score($node, $context); break;
        case 'stage':    canvas_action_stage($node, $context); break;
        case 'webhook':  canvas_action_webhook($node, $context); break;
        case 'connection': canvas_action_connection($node, $context); break;
        case 'approval_gate':
            // 人工审批闸门：挂起当前画布执行并落盘 of_canvas_gates，推至统一拍板台与 LinkTo，批准后断点续跑
            $nextIds = [];
            foreach ($edges as $e) {
                if (($e['from'] ?? '') === $nodeId && empty($e['condition'])) {
                    $nextIds[] = (string)$e['to'];
                }
            }
            canvas_gate_suspend($node, $nextIds, $byId, $edges, $context);
            return;
        case 'issue_coupon':   canvas_action_issue_coupon($node, $context); break;
        case 'grant_offer':    canvas_action_grant_offer($node, $context); break;
        case 'mflow_enqueue':  canvas_action_mflow_enqueue($node, $context); break;
        case 'partner_invite': canvas_action_partner_invite($node, $context); break;
    }

    // 找下一个节点（普通顺序）
    foreach ($edges as $e) {
        if ($e['from'] === $nodeId && empty($e['condition'])) {
            canvas_walk($e['to'], $byId, $edges, $context, $visited, $depth + 1);
        }
    }
}

/**
 * 画布动作类型清单（UI 下拉/按钮的单一出处）。
 * 这也是"大脑可调用的动作库"：每个 key 是 Agent 将来能直接调的一个动作。
 */
function canvas_action_types(): array {
    return [
        'send_email'     => ['icon' => '📧', 'label' => '发送邮件'],
        'tag'            => ['icon' => '🏷', 'label' => '打标签'],
        'score'          => ['icon' => '⭐', 'label' => '加分'],
        'stage'          => ['icon' => '📊', 'label' => '改 CRM 阶段'],
        'webhook'        => ['icon' => '🔗', 'label' => 'Webhook'],
        'connection'     => ['icon' => '🔌', 'label' => '连接动作'],
        'notify'         => ['icon' => '📢', 'label' => '通知'],
        'delay'          => ['icon' => '⏱', 'label' => '延迟'],
        'condition'      => ['icon' => '🔀', 'label' => '条件分支'],
        'split'          => ['icon' => '🧪', 'label' => 'A/B 分流'],
        'approval_gate'  => ['icon' => '🛡️', 'label' => '人工审批闸门（推拍板台+LinkTo）'],
        'issue_coupon'   => ['icon' => '🎟️', 'label' => '真实发券（ActionExecutor）'],
        'grant_offer'    => ['icon' => '🎁', 'label' => 'Offer / 开课履约'],
        'mflow_enqueue'  => ['icon' => '✍️', 'label' => '推入 MFlow 统一选题池'],
        'partner_invite' => ['icon' => '🔁', 'label' => '生成 /partner 裂变邀请'],
    ];
}

/** 从上下文解析 CDP 客户 id（email/member/uid）。 */
function canvas_ctx_customer_id(array $context): string {
    if (!function_exists('cdp_find')) return '';
    $c = cdp_find((string)($context['email'] ?? ''), (string)($context['member_id'] ?? ''), (string)($context['uid'] ?? ''));
    return $c['id'] ?? '';
}

/**
 * A/B 分流 + 灰度决策：返回下一个要走的节点 id（按边上的 variant/condition）。
 * 逻辑：
 *   - rollout_percent：整体放量比例（灰度）。0-100；context 里没有稳定 key 则比 hash。
 *   - variant_a_percent：在放量人群中，A 分支占比。
 *   未放量者走 variant='default' 的边；A 走 variant='a'，B 走 variant='b'。
 */
function canvas_split_next(array $node, array $edges, string $nodeId, array $context): ?string {
    $rollout = max(0, min(100, (int)($node['rollout_percent'] ?? 100)));
    $aPct = max(0, min(100, (int)($node['variant_a_percent'] ?? 50)));
    // 稳定 key：优先客户 id/邮箱/member/uid，否则随机（无稳定身份时不重复分流）
    $key = (string)($context['email'] ?? $context['member_id'] ?? $context['uid'] ?? $context['customer_id'] ?? '');
    $rolloutBucket = $key !== '' ? abs(crc32($key)) % 1000 : mt_rand(0, 999);
    $path = null;
    if ($rolloutBucket < $rollout * 10) {
        // 进入放量人群：A/B 用另一维度哈希，避免与放量判断同源（否则<rollout全落A）
        $abBucket = $key !== '' ? abs(crc32($key . ':ab')) % 1000 : mt_rand(0, 999);
        $path = $abBucket < $aPct * 10 ? 'a' : 'b';
    } else {
        $path = 'default';
    }
    // 找匹配的边；找不到则回退到默认顺序
    foreach ($edges as $e) {
        if ($e['from'] === $nodeId && ($e['variant'] ?? '') === $path) return $e['to'];
    }
    foreach ($edges as $e) {
        if ($e['from'] === $nodeId && empty($e['variant']) && empty($e['condition'])) return $e['to'];
    }
    return null;
}

/** 动作：打标签（CDP + 尽力同步 CRM 线索）。 */
function canvas_action_tag(array $node, array $context): void {
    $tag = trim((string)($node['tag'] ?? $node['value'] ?? ''));
    if ($tag === '') return;
    try {
        $cid = canvas_ctx_customer_id($context);
        if ($cid && function_exists('cdp_add_tag')) cdp_add_tag($cid, $tag);
        $email = (string)($context['email'] ?? '');
        if ($email !== '' && function_exists('crm_update_lead') && function_exists('crm_ensure_lead')) {
            $lead = crm_ensure_lead($email);
            $tags = array_values(array_unique(array_merge((array)($lead['tags'] ?? []), [$tag])));
            crm_update_lead($email, ['tags' => $tags]);
        }
    } catch (\Throwable $e) {}
}

/** 动作：加分（CDP score 累加）。 */
function canvas_action_score(array $node, array $context): void {
    $delta = (int)($node['score'] ?? $node['value'] ?? 0);
    if ($delta === 0) return;
    try {
        $cid = canvas_ctx_customer_id($context);
        if ($cid && function_exists('cdp_get_by_id') && function_exists('cdp_set_score')) {
            $cur = (int)((cdp_get_by_id($cid)['score'] ?? 0));
            cdp_set_score($cid, $cur + $delta);
        }
    } catch (\Throwable $e) {}
}

/** 动作：改 CRM 阶段。 */
function canvas_action_stage(array $node, array $context): void {
    $stage = trim((string)($node['stage'] ?? $node['value'] ?? ''));
    $email = (string)($context['email'] ?? '');
    if ($stage === '' || $email === '') return;
    try {
        if (function_exists('crm_ensure_lead') && function_exists('crm_update_lead')) {
            crm_ensure_lead($email);
            crm_update_lead($email, ['stage' => $stage]);
        }
    } catch (\Throwable $e) {}
}

/** 动作：Webhook（把上下文 POST 出去）。 */
/** 开放能力：走连接动作（鉴权、SSRF 防护、留痕都在连接层，这里只是转交） */
function canvas_action_connection(array $node, array $context): void {
    $aid = trim((string)($node['action_id'] ?? $node['value'] ?? ''));
    if ($aid === '') return;
    require_once __DIR__ . '/ConnectionActions.php';
    action_run_safe($aid, $context);
}

function canvas_action_webhook(array $node, array $context): void {
    $url = trim((string)($node['url'] ?? $node['value'] ?? ''));
    if ($url === '' || !filter_var($url, FILTER_VALIDATE_URL)) return;
    try {
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($context, JSON_UNESCAPED_UNICODE),
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'], CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 8]);
        curl_exec($ch); curl_close($ch);
    } catch (\Throwable $e) {}
}

/**
 * 条件节点可选字段清单（画布 UI 的下拉数据源，单一出处）
 *
 * 键为存进 node['field'] 的值，值为中文显示名。
 * crm.* 前缀的字段在评估时实时回查 CRM，而不是读事件上下文。
 */
function canvas_condition_fields(): array {
    return [
        '事件上下文' => [
            'email'      => '邮箱',
            'form_type'  => '表单类型',
            'score'      => '事件评分',
            'label'      => '事件标签',
            'page'       => '页面路径',
        ],
        'CRM 线索' => [
            'crm.stage'           => '线索阶段',
            'crm.score'           => '线索评分',
            'crm.owner'           => '负责销售',
            'crm.value'           => '预计金额',
            'crm.source'          => '线索来源',
            'crm.followup_count'  => '跟进次数',
            'crm.days_since_followup' => '距上次跟进天数',
            'crm.tags'            => '线索标签',
            'crm.exists'          => '是否已是线索',
        ],
    ];
}

/**
 * 解析条件字段的实际值。
 *
 * crm.* 走 CRM 实时数据（按 context['email'] 关联），其余读事件上下文。
 * CRM 不可用或线索不存在时统一返回 ''，让条件走「为空」分支而不是报错。
 *
 * @return string|int|float
 */
function canvas_resolve_field(string $field, array $context) {
    if (strpos($field, 'crm.') !== 0) {
        return $context[$field] ?? '';
    }
    $email = trim((string)($context['email'] ?? ''));
    if ($email === '' || !function_exists('crm_get')) return '';

    $lead = null;
    try {
        $data = crm_get();
        $lead = $data['leads'][mb_strtolower($email)] ?? null;
    } catch (\Throwable $e) { return ''; }

    $key = substr($field, 4);
    if ($key === 'exists') return $lead ? '1' : '';
    if (!$lead) return '';

    switch ($key) {
        case 'stage':  return (string)($lead['stage'] ?? '');
        case 'score':  return (int)($lead['score'] ?? 0);
        case 'owner':  return (string)($lead['owner'] ?? '');
        case 'value':  return (float)($lead['value'] ?? 0);
        case 'source': return (string)($lead['source'] ?? '');
        case 'tags':   return implode(',', (array)($lead['tags'] ?? []));
        case 'followup_count': return count((array)($lead['follow_ups'] ?? []));
        case 'days_since_followup':
            $ups = (array)($lead['follow_ups'] ?? []);
            if (!$ups) return '';                       // 从未跟进 → 空，走「为空」分支
            $last = end($ups);
            $t = strtotime((string)($last['time'] ?? ''));
            return $t ? (int)floor((time() - $t) / 86400) : '';
        default: return (string)($lead[$key] ?? '');
    }
}

// 条件评估（事件上下文 + CRM 实时字段）
function canvas_eval_condition(array $node, array $context): bool {
    // 线B：多条件分支 —— 支持 rules[] (AND/OR)；保持单函数自含（测试从源码抽取此函数）
    if (isset($node['rules']) && is_array($node['rules']) && $node['rules']) {
        $operator = ($node['rules_operator'] ?? 'and') === 'or' ? 'or' : 'and';
        foreach ($node['rules'] as $r) {
            $ok = canvas_eval_single_cond($r['field'] ?? '', $r['op'] ?? 'eq', $r['value'] ?? '', $context);
            if ($operator === 'and' && !$ok) return false;
            if ($operator === 'or' && $ok) return true;
        }
        return $operator === 'and';
    }
    $field = $node['field'] ?? '';
    $op = $node['op'] ?? 'eq';
    $value = $node['value'] ?? '';
    $actual = canvas_resolve_field($field, $context);
    switch ($op) {
        case 'eq': return $actual == $value;
        case 'neq': return $actual != $value;
        case 'gt': return (float)$actual > (float)$value;
        case 'gte': return (float)$actual >= (float)$value;
        case 'lt': return (float)$actual < (float)$value;
        case 'lte': return (float)$actual <= (float)$value;
        case 'contains': return $value !== '' && strpos((string)$actual, (string)$value) !== false;
        case 'in':
            $list = array_map('trim', explode(',', (string)$value));
            return in_array((string)$actual, $list, true);
        case 'empty': return $actual === '' || $actual === null;
        case 'not_empty': return !($actual === '' || $actual === null);
        default: return true;
    }
}

// 单条件判定（多条件 rules 用；保持独立以便复用）
function canvas_eval_single_cond(string $field, string $op, string $value, array $context): bool {
    $actual = canvas_resolve_field($field, $context);
    switch ($op) {
        case 'eq': return $actual == $value;
        case 'neq': return $actual != $value;
        case 'gt': return (float)$actual > (float)$value;
        case 'gte': return (float)$actual >= (float)$value;
        case 'lt': return (float)$actual < (float)$value;
        case 'lte': return (float)$actual <= (float)$value;
        case 'contains': return $value !== '' && strpos((string)$actual, (string)$value) !== false;
        case 'in':
            $list = array_map('trim', explode(',', (string)$value));
            return in_array((string)$actual, $list, true);
        case 'empty': return $actual === '' || $actual === null;
        case 'not_empty': return !($actual === '' || $actual === null);
        default: return true;
    }
}

// 发送邮件（复用自动化逻辑）
function canvas_send_email(array $node, array $context): void {
    $email = $context['email'] ?? '';
    if (empty($email)) return;
    $subject = $node['subject'] ?? '来自 OpenFlow';
    $content = $node['content'] ?? '';
    foreach ($context as $k => $v) if (is_string($v)) $content = str_replace('{' . $k . '}', $v, $content);
    $bm = BillionMail::fromConfig();
    if ($bm) { $bm->send($email, $subject, $content); return; }
    $mautic = Mautic::fromConfig();
    if ($mautic && !empty($node['mautic_email_id'])) {
        $res = $mautic->createContact($email, ['email'=>$email]);
        if ($res && isset($res['contact']['id'])) $mautic->sendEmail((int)$node['mautic_email_id'], $res['contact']['id']);
    }
}

// 延迟动作入队
function canvas_schedule_delay(array $node, array $context, array $nextIds = []): void {
    $delayMin = (int)($node['delay_minutes'] ?? 60);
    $queue = json_read(DATA_DIR . '/automation-queue.json');
    if (!is_array($queue)) $queue = [];
    $queue[] = [
        'id'         => 'cq_' . date('YmdHis') . '_' . substr(bin2hex(random_bytes(4)), 0, 6),
        // kind=canvas：与自动化队列区分。旧实现写死 flow_id='canvas' 且伪造一个 send_email 步骤，
        // cron 去 automation.json 找不到同名流程 → 只记一句「流程不存在」，延时永远续不上。
        'kind'       => 'canvas',
        'flow_id'    => (string)($context['_canvas_flow_id'] ?? ''),
        'node_id'    => (string)($node['id'] ?? ''),
        'next_ids'   => array_values($nextIds),
        'context'    => $context,
        'run_at'     => date('Y-m-d H:i:s', time() + $delayMin * 60),
        'created_at' => date('Y-m-d H:i:s'),
    ];
    json_write(DATA_DIR . '/automation-queue.json', $queue);
}

/**
 * 画布延时续跑：到点后从断点继续走（只处理 kind=canvas 的队列项，其余交给 automation_process_queue）。
 * 流程已删除或停用时丢弃并留痕，不无限重试。
 */
function canvas_process_queue(): void {
    $file = DATA_DIR . '/automation-queue.json';
    $queue = json_read($file);
    if (!is_array($queue) || !$queue) return;
    $now = time();
    $consumed = [];
    foreach ($queue as $q) {
        if (!is_array($q) || ($q['kind'] ?? '') !== 'canvas') continue;
        if (strtotime((string)($q['run_at'] ?? '')) > $now) continue;
        $consumed[] = (string)($q['id'] ?? '');

        $flowId = (string)($q['flow_id'] ?? '');
        $flow = null;
        foreach (canvas_get() as $f) {
            if ((string)($f['id'] ?? '') === $flowId) { $flow = $f; break; }
        }
        if (!$flow || ($flow['enabled'] ?? false) !== true) {
            canvas_delay_log($flowId, $flow ? 'flow_disabled' : 'flow_not_found');
            continue;
        }
        $byId = [];
        foreach ((array)($flow['nodes'] ?? []) as $n) $byId[$n['id']] = $n;
        $edges = (array)($flow['edges'] ?? []);
        $ctx = (array)($q['context'] ?? []);
        foreach ((array)($q['next_ids'] ?? []) as $nid) {
            canvas_walk((string)$nid, $byId, $edges, $ctx, [], 0);
        }
    }
    if (!$consumed) return;
    // 续跑过程中可能又追加了新的延时项（延时链），必须重新读取后只剔除已消费的项，
    // 不能用处理前的快照整体覆盖，否则新队列项会被写丢。
    $latest = json_read($file);
    $keep = [];
    foreach ($latest as $q) {
        if (is_array($q) && in_array((string)($q['id'] ?? ''), $consumed, true)) continue;
        $keep[] = $q;
    }
    json_write($file, $keep);
}

/** 延时续跑失败留痕（丢弃的队列项） */
function canvas_delay_log(string $flowId, string $reason): void {
    $file = DATA_DIR . '/canvas-delay-log.json';
    $log = json_read($file);
    if (!is_array($log)) $log = [];
    array_unshift($log, ['flow_id' => $flowId, 'reason' => $reason, 'at' => date('Y-m-d H:i:s')]);
    json_write($file, array_slice($log, 0, 200));
}

// 触发画布流程（按触发器类型匹配；支持事件别名组）
function canvas_trigger(string $trigger, array $context): void {
    if (str_starts_with($trigger, 'flow_')) $trigger = substr($trigger, 5);
    if (!class_exists('EventAliases')) require_once __DIR__ . '/EventAliases.php';
    foreach (canvas_get() as $flow) {
        if (($flow['enabled'] ?? false) !== true) continue;
        $start = null;
        foreach (($flow['nodes'] ?? []) as $n) {
            if (($n['type'] ?? '') === 'trigger' && EventAliases::sameEvent((string)($n['trigger'] ?? ''), $trigger)) {
                $start = $n;
                break;
            }
        }
        if (!$start) continue;
        $matchTrigger = (string)($start['trigger'] ?? $trigger);
        // 表单过滤
        if ($matchTrigger === 'form_submit' && !empty($start['form_slug']) && ($context['form_slug'] ?? '') !== $start['form_slug']) continue;
        if ($matchTrigger === 'nps_submit') {
            $threshold = (int)($start['threshold'] ?? 7);
            if ((int)($context['score'] ?? 0) < $threshold) continue;
        }
        // 行为类触发：匹配字段/值
        if (in_array($matchTrigger, ['page_view','article_view','element_click','download','purchase','course_buy','course_complete','course_enroll','lesson_complete','role_selected','tool_use'], true)) {
            $mf = $start['match_field'] ?? '';
            $mv = trim($start['match_value'] ?? '');
            if ($mf && $mv) {
                $actual = $context[$mf] ?? '';
                if (is_array($actual)) $actual = implode(',', $actual);
                if (mb_strpos((string)$actual, $mv) === false) continue;
            }
        }
        canvas_execute($flow, $context);
    }
}

/* ═══════════════ OpenFlow 增长 OS 画布原生节点（5 类 + 审批闸门挂起续跑） ═══════════════ */

function canvas_gate_ensure(): void {
    require_once __DIR__ . '/Database.php';
    static $readyConnId = 0;
    $conn = Database::conn();
    $cid = spl_object_id($conn);
    if ($readyConnId === $cid) return;
    $conn->exec("CREATE TABLE IF NOT EXISTS of_canvas_gates (
        id            TEXT PRIMARY KEY,
        flow_id       TEXT NOT NULL DEFAULT '',
        flow_name     TEXT NOT NULL DEFAULT '',
        node_id       TEXT NOT NULL DEFAULT '',
        title         TEXT NOT NULL DEFAULT '',
        target_email  TEXT NOT NULL DEFAULT '',
        next_ids_json TEXT NOT NULL DEFAULT '[]',
        graph_json    TEXT NOT NULL DEFAULT '{}',
        context_json  TEXT NOT NULL DEFAULT '{}',
        status        TEXT NOT NULL DEFAULT 'pending_approval',
        operator      TEXT NOT NULL DEFAULT '',
        note          TEXT NOT NULL DEFAULT '',
        created_at    TEXT NOT NULL DEFAULT '',
        updated_at    TEXT NOT NULL DEFAULT ''
    )");
    $conn->exec("CREATE INDEX IF NOT EXISTS idx_of_cg_status ON of_canvas_gates(status, created_at)");
    $readyConnId = $cid;
}

/** 画布执行命中 approval_gate 时挂起断点，推入统一拍板台与 LinkTo */
function canvas_gate_suspend(array $node, array $nextIds, array $byId, array $edges, array $context): array {
    canvas_gate_ensure();
    $flowId = (string)($context['_canvas_flow_id'] ?? 'canvas');
    $flowName = (string)($context['_canvas_flow_name'] ?? $flowId);
    $nodeId = (string)($node['id'] ?? 'gate');
    $email = strtolower(trim((string)($context['email'] ?? '')));
    $title = trim((string)($node['title'] ?? '')) ?: ('画布审批确认：' . $flowName);
    $id = 'cg_' . substr(hash('sha256', $flowId . '|' . $nodeId . '|' . $email . '|' . microtime(true)), 0, 12);
    $now = gmdate('Y-m-d\TH:i:s\Z');

    Database::execute(
        "INSERT INTO of_canvas_gates (id, flow_id, flow_name, node_id, title, target_email, next_ids_json, graph_json, context_json, status, operator, note, created_at, updated_at)
         VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)",
        [
            $id, $flowId, $flowName, $nodeId, $title, $email,
            json_encode(array_values($nextIds), JSON_UNESCAPED_UNICODE),
            json_encode(['by_id' => $byId, 'edges' => $edges], JSON_UNESCAPED_UNICODE),
            json_encode($context, JSON_UNESCAPED_UNICODE),
            'pending_approval', '', '', $now, $now,
        ]
    );

    if (class_exists('EventBus')) {
        EventBus::publish('canvas.gate.waiting', [
            'gate_id'      => $id,
            'flow_id'      => $flowId,
            'flow_name'    => $flowName,
            'title'        => $title,
            'target_email' => $email,
        ], 'core:canvas-system', 'cg_wait:' . $id);
    }

    return ['ok' => true, 'gate_id' => $id, 'status' => 'pending_approval'];
}

/** 批准或终止挂起的画布审批闸门；批准后自动从下一个节点断点续跑整条画布 */
function canvas_gate_decide(string $gateId, string $decision, string $operator = 'admin', string $note = ''): array {
    canvas_gate_ensure();
    $decision = strtolower(trim($decision));
    if (!in_array($decision, ['approve', 'reject'], true)) {
        return ['ok' => false, 'error' => 'invalid_decision'];
    }
    $rows = Database::query("SELECT * FROM of_canvas_gates WHERE id = ? LIMIT 1", [$gateId]);
    if (!$rows) return ['ok' => false, 'error' => 'canvas_gate_not_found'];
    $g = $rows[0];
    if ((string)$g['status'] !== 'pending_approval') {
        return ['ok' => false, 'error' => 'already_decided', 'status' => (string)$g['status']];
    }

    $newStatus = $decision === 'approve' ? 'resumed' : 'rejected';
    $now = gmdate('Y-m-d\TH:i:s\Z');
    Database::execute(
        "UPDATE of_canvas_gates SET status = ?, operator = ?, note = ?, updated_at = ? WHERE id = ?",
        [$newStatus, $operator, $note, $now, $gateId]
    );

    $resumedNodes = 0;
    if ($decision === 'approve') {
        $nextIds = json_decode((string)$g['next_ids_json'], true) ?: [];
        $graph = json_decode((string)$g['graph_json'], true) ?: [];
        $ctx = json_decode((string)$g['context_json'], true) ?: [];
        $ctx['_canvas_operator'] = $operator;
        $ctx['_canvas_gate_id'] = $gateId;
        $byId = (array)($graph['by_id'] ?? []);
        $edges = (array)($graph['edges'] ?? []);
        foreach ($nextIds as $nid) {
            if (isset($byId[$nid])) {
                canvas_walk((string)$nid, $byId, $edges, $ctx, [], 0);
                $resumedNodes++;
            }
        }
    }

    return ['ok' => true, 'gate_id' => $gateId, 'status' => $newStatus, 'resumed_branches' => $resumedNodes];
}

/** 画布 OS 节点：真实发券（单主干 ActionExecutor） */
function canvas_action_issue_coupon(array $node, array $context): void {
    try {
        require_once __DIR__ . '/ActionExecutor.php';
        $email = strtolower(trim((string)($context['email'] ?? '')));
        $code = strtoupper(trim((string)($node['coupon_code'] ?? '')));
        $val = (float)($node['coupon_value'] ?? 15);
        ae_execute([
            'decision_kind' => 'canvas',
            'decision_id'   => (string)($context['_canvas_flow_id'] ?? 'canvas') . ':' . (string)($node['id'] ?? 'n') . ':' . ($email ?: date('YmdHi')),
            'action_type'   => 'issue_coupon',
            'title'         => '画布自动发券：' . ($code ?: ($val . '% 折扣')),
            'target_ref'    => $email,
            'operator'      => (string)($context['_canvas_operator'] ?? 'canvas'),
            'params'        => ['coupon_code' => $code, 'coupon_value' => $val, 'coupon_kind' => (string)($node['coupon_kind'] ?? 'percent')],
        ]);
    } catch (\Throwable $e) {}
}

/** 画布 OS 节点：全品类 Offer / 开课履约（单主干 ActionExecutor） */
function canvas_action_grant_offer(array $node, array $context): void {
    try {
        require_once __DIR__ . '/ActionExecutor.php';
        $email = strtolower(trim((string)($context['email'] ?? '')));
        if ($email === '') return;
        ae_execute([
            'decision_kind' => 'canvas',
            'decision_id'   => (string)($context['_canvas_flow_id'] ?? 'canvas') . ':' . (string)($node['id'] ?? 'n') . ':' . $email,
            'action_type'   => 'grant_offer',
            'title'         => '画布自动履约：' . (string)($node['offer_slug'] ?? ($node['course_slug'] ?? 'Offer')),
            'target_ref'    => $email,
            'operator'      => (string)($context['_canvas_operator'] ?? 'canvas'),
            'params'        => [
                'email'       => $email,
                'offer_slug'  => (string)($node['offer_slug'] ?? ''),
                'course_slug' => (string)($node['course_slug'] ?? ''),
                'campaign_id' => (string)($context['_canvas_campaign_id'] ?? ''),
            ],
        ]);
    } catch (\Throwable $e) {}
}

/** 画布 OS 节点：向 MFlow 统一选题池入队 */
function canvas_action_mflow_enqueue(array $node, array $context): void {
    try {
        require_once __DIR__ . '/MFlowFactory.php';
        $title = trim((string)($node['title'] ?? ($context['title'] ?? '')));
        if ($title === '') return;
        mflow_intake_topic_signal('canvas', [
            'title'    => $title,
            'priority' => (string)($node['priority'] ?? 'high'),
            'excerpt'  => (string)($context['summary'] ?? ''),
        ]);
    } catch (\Throwable $e) {}
}

/** 画布 OS 节点：为高满意客户生成 /partner 裂变邀请进统一拍板台 */
function canvas_action_partner_invite(array $node, array $context): void {
    try {
        require_once __DIR__ . '/GrowthFlywheelLoop.php';
        flywheel_ensure();
        $email = strtolower(trim((string)($context['email'] ?? '')));
        if ($email === '') {
            flywheel_scan_partner_candidates();
            return;
        }
        $exists = Database::query("SELECT id FROM of_partner_invites WHERE email = ? LIMIT 1", [$email]);
        if ($exists) return;
        $code = flywheel_make_partner_code($email);
        $rate = max(0.05, min(0.80, (float)($node['commission_rate'] ?? 0.20)));
        $host = (string)($_SERVER['HTTP_HOST'] ?? 'nownexts.com');
        if ($host === '' || $host === 'localhost') $host = 'nownexts.com';
        $id = 'pinv_' . substr(hash('sha256', $email . '|' . $code), 0, 12);
        $now = date('c');
        Database::execute(
            "INSERT INTO of_partner_invites (id, email, partner_code, trigger_reason, source_offer_id, source_campaign_id, commission_rate, referral_url, partner_url, status, evidence_json, operator, note, created_at, updated_at)
             VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)",
            [
                $id, $email, $code, 'canvas_trigger', '', (string)($context['_canvas_campaign_id'] ?? ''),
                $rate, 'https://' . $host . '/?ref=' . urlencode($code), '/partner?code=' . urlencode($code),
                'pending_approval', json_encode(['flow_id' => (string)($context['_canvas_flow_id'] ?? '')], JSON_UNESCAPED_UNICODE),
                '', '', $now, $now,
            ]
        );
    } catch (\Throwable $e) {}
}
