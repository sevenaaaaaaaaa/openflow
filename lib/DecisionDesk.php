<?php
declare(strict_types=1);
/**
 * DecisionDesk —— 老板统一拍板台引擎（Innovation Wave 1）
 *
 * 将原本分散在 5 个模块的待决策事项收口到同一收件箱：
 *   1. ai_decision        — UserLoop AI 触达提案（ul_ai_decisions: pending_approval）
 *   2. mflow_gate         — MFlow 四轨道站外分发人工闸门（mf_distribution_gates: pending_human_gate）
 *   3. draft_article      — AI / ConFlow / Litmus 待发布草稿（articles/index.json: draft）
 *   4. payflow_exception  — PayFlow 支付异常核账单（pf_exception_cases: open/investigating）
 *   5. inflow_verify      — inFlow 14 天效果验证项（verifications.json: pending_verify）
 *
 * 所有拍板动作均调用权威底层函数执行真实状态迁移并落 AuditLog。
 */

if (!function_exists('dd_inbox')) {

    function dd_has_table(string $table): bool {
        if (!class_exists('Database')) return false;
        try {
            return (bool)Database::query("SELECT 1 FROM sqlite_master WHERE type='table' AND name = ? LIMIT 1", [$table]);
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * 聚合全部 5 类待拍板事项
     *
     * @param array<string,mixed> $opts kind(string='all'), limit(int=80)
     * @return array{counts:array<string,int>,total:int,items:list<array<string,mixed>>}
     */
    function dd_inbox(array $opts = []): array {
        $filterKind = trim((string)($opts['kind'] ?? 'all'));
        $limit = max(1, min(200, (int)($opts['limit'] ?? 80)));

        $counts = [
            'ai_decision'       => 0,
            'mflow_gate'        => 0,
            'draft_article'     => 0,
            'payflow_exception' => 0,
            'inflow_verify'     => 0,
            'partner_invite'    => 0,
            'canvas_gate'       => 0,
        ];
        $items = [];

        // 1. UserLoop AI 决策提案
        if (dd_has_table('ul_ai_decisions')) {
            try {
                foreach (Database::query("SELECT * FROM ul_ai_decisions WHERE status = 'pending_approval' ORDER BY created_at DESC LIMIT 60") as $r) {
                    $counts['ai_decision']++;
                    $payload = json_decode((string)($r['payload_json'] ?? '{}'), true) ?: [];
                    $subj = (string)($payload['subject'] ?? ($r['action_type'] ?? 'AI 行动提案'));
                    $items[] = [
                        'kind'          => 'ai_decision',
                        'kind_label'    => 'AI 触达决策',
                        'source'        => 'UserLoop',
                        'id'            => (string)$r['id'],
                        'title'         => $subj,
                        'summary'       => '渠道：' . (string)($r['channel'] ?? 'email') . ' · 目标：' . (string)($r['canonical_id'] ?? '') . ' · 动作：' . (string)($r['action_type'] ?? ''),
                        'risk'          => (string)($r['risk'] ?? 'medium'),
                        'created_at'    => (string)($r['created_at'] ?? ''),
                        'approve_label' => '批准执行',
                        'reject_label'  => '驳回提案',
                        'link'          => '/automation?tab=approvals',
                    ];
                }
            } catch (\Throwable $e) {}
        }

        // 2. MFlow 四轨道站外分发人工闸门
        if (dd_has_table('mf_distribution_gates')) {
            try {
                foreach (Database::query("SELECT * FROM mf_distribution_gates WHERE status = 'pending_human_gate' ORDER BY created_at DESC LIMIT 60") as $g) {
                    $counts['mflow_gate']++;
                    $tracks = json_decode((string)($g['tracks_json'] ?? '[]'), true) ?: [];
                    $payload = json_decode((string)($g['payload_json'] ?? '{}'), true) ?: [];
                    $items[] = [
                        'kind'          => 'mflow_gate',
                        'kind_label'    => '四轨道外发闸门',
                        'source'        => 'MFlow',
                        'id'            => (string)$g['id'],
                        'title'         => (string)($payload['title'] ?? ('分发任务 ' . (string)$g['task_id'])),
                        'summary'       => '目标轨道：' . implode(' / ', array_map('strval', $tracks)),
                        'risk'          => 'medium',
                        'created_at'    => (string)($g['created_at'] ?? ''),
                        'approve_label' => '放行外发',
                        'reject_label'  => '拦截退回',
                        'link'          => '/content-hub?tab=mflow&mftab=multilang',
                    ];
                }
            } catch (\Throwable $e) {}
        }

        // 3. 待发布文章草稿
        if (defined('DATA_DIR') && function_exists('json_read')) {
            foreach ((array)json_read(DATA_DIR . '/articles/index.json') as $a) {
                if (!is_array($a) || empty($a['id']) || ($a['status'] ?? '') !== 'draft') continue;
                $counts['draft_article']++;
                $src = (string)($a['source'] ?? 'openflow');
                $items[] = [
                    'kind'          => 'draft_article',
                    'kind_label'    => '草稿待发布',
                    'source'        => $src === 'conflow' ? 'ConFlow' : ($src === 'litmus' ? 'Litmus' : 'OpenFlow'),
                    'id'            => (string)$a['id'],
                    'title'         => (string)($a['title'] ?? $a['id']),
                    'summary'       => mb_substr(strip_tags((string)($a['seo_desc'] ?? ($a['content'] ?? ''))), 0, 140),
                    'risk'          => 'low',
                    'created_at'    => (string)($a['updated_at'] ?? ($a['created_at'] ?? '')),
                    'approve_label' => '批准发布',
                    'reject_label'  => '归档撤回',
                    'link'          => '/article-edit?id=' . urlencode((string)$a['id']),
                ];
            }
        }

        // 4. PayFlow 异常核账单
        if (dd_has_table('pf_exception_cases')) {
            try {
                foreach (Database::query("SELECT * FROM pf_exception_cases WHERE status IN ('open','investigating') ORDER BY created_at DESC LIMIT 60") as $ex) {
                    $counts['payflow_exception']++;
                    $items[] = [
                        'kind'          => 'payflow_exception',
                        'kind_label'    => '交易异常核账',
                        'source'        => 'PayFlow',
                        'id'            => (string)$ex['id'],
                        'title'         => (string)($ex['order_no'] ?? $ex['id']) . ' · ' . (string)($ex['kind'] ?? 'exception'),
                        'summary'       => (string)($ex['summary'] ?? '需人工核对账务状态'),
                        'risk'          => (string)($ex['severity'] ?? 'high'),
                        'created_at'    => (string)($ex['created_at'] ?? ''),
                        'approve_label' => '标记已核账结案',
                        'reject_label'  => '忽略关闭',
                        'link'          => '/commerce?tab=exceptions',
                    ];
                }
            } catch (\Throwable $e) {}
        }

        // 5. inFlow 14 天效果验证项
        if (defined('DATA_DIR') && function_exists('json_read')) {
            $vf = DATA_DIR . '/plugins/insight-flow/verifications.json';
            if (is_file($vf)) {
                foreach ((array)json_read($vf) as $v) {
                    if (!is_array($v) || ($v['status'] ?? '') !== 'pending_verify') continue;
                    $counts['inflow_verify']++;
                    $items[] = [
                        'kind'          => 'inflow_verify',
                        'kind_label'    => '14 天情报验证',
                        'source'        => 'inFlow',
                        'id'            => (string)($v['action_id'] ?? ''),
                        'title'         => (string)($v['title'] ?? '外部情报行动'),
                        'summary'       => (string)($v['recommended_action'] ?? ('到期验证：' . (string)($v['verify_due_at'] ?? ''))),
                        'risk'          => (string)($v['severity'] ?? 'medium'),
                        'created_at'    => (string)($v['created_at'] ?? ''),
                        'approve_label' => '验证有效',
                        'reject_label'  => '无效/忽略',
                        'link'          => '/content-hub?tab=seo&sub=verify',
                    ];
                }
            }
        }

        // 6. 增长飞轮：高满意客户 / 结业学员 / 复购买家 → /partner 裂变邀请审批
        if (dd_has_table('of_partner_invites')) {
            try {
                foreach (Database::query("SELECT * FROM of_partner_invites WHERE status = 'pending_approval' ORDER BY created_at DESC LIMIT 60") as $pi) {
                    $counts['partner_invite']++;
                    $reasonLabel = match ((string)($pi['trigger_reason'] ?? '')) {
                        'course_completed' => '结业/高进度学员',
                        'high_nps'         => '高分推荐者 (NPS≥9)',
                        'repeat_buyer'     => '高复购买家',
                        default            => '高客单付费客户',
                    };
                    $ratePct = round((float)($pi['commission_rate'] ?? 0.20) * 100, 1);
                    $items[] = [
                        'kind'          => 'partner_invite',
                        'kind_label'    => '裂变伙伴邀请',
                        'source'        => 'Flywheel',
                        'id'            => (string)$pi['id'],
                        'title'         => (string)$pi['email'] . ' → /partner (' . (string)$pi['partner_code'] . ')',
                        'summary'       => "触发：{$reasonLabel} · 佣金比例 {$ratePct}% · 推广链接 " . (string)($pi['referral_url'] ?? ''),
                        'risk'          => 'low',
                        'created_at'    => (string)($pi['created_at'] ?? ''),
                        'approve_label' => '批准发裂变邀请',
                        'reject_label'  => '暂不邀请',
                        'link'          => '/command?tab=flywheel',
                    ];
                }
            } catch (\Throwable $e) {}
        }

        // 7. 增长画布人工审批闸门（挂起等待拍板，批准后自动断点续跑画布后续节点）
        if (dd_has_table('of_canvas_gates')) {
            try {
                foreach (Database::query("SELECT * FROM of_canvas_gates WHERE status = 'pending_approval' ORDER BY created_at DESC LIMIT 60") as $cg) {
                    $counts['canvas_gate']++;
                    $items[] = [
                        'kind'          => 'canvas_gate',
                        'kind_label'    => '画布审批闸门',
                        'source'        => 'Canvas',
                        'id'            => (string)$cg['id'],
                        'title'         => (string)($cg['title'] ?: ('画布闸门 · ' . (string)$cg['flow_name'])),
                        'summary'       => '画布：' . (string)$cg['flow_name'] . ' · 目标：' . (string)($cg['target_email'] ?: '当前上下文') . '（批准后自动续跑后续节点）',
                        'risk'          => 'medium',
                        'created_at'    => (string)($cg['created_at'] ?? ''),
                        'approve_label' => '批准续跑画布',
                        'reject_label'  => '终止画布',
                        'link'          => '/canvas',
                    ];
                }
            } catch (\Throwable $e) {}
        }

        if ($filterKind !== '' && $filterKind !== 'all') {
            $items = array_values(array_filter($items, fn(array $x) => $x['kind'] === $filterKind));
        }

        $riskRank = ['critical' => 4, 'high' => 3, 'medium' => 2, 'low' => 1];
        usort($items, static function (array $a, array $b) use ($riskRank): int {
            $ra = $riskRank[strtolower((string)($a['risk'] ?? 'medium'))] ?? 2;
            $rb = $riskRank[strtolower((string)($b['risk'] ?? 'medium'))] ?? 2;
            if ($ra !== $rb) return $rb <=> $ra;
            return strcmp((string)($b['created_at'] ?? ''), (string)($a['created_at'] ?? ''));
        });

        return [
            'counts' => $counts,
            'total'  => array_sum($counts),
            'items'  => array_slice($items, 0, $limit),
        ];
    }

    /**
     * 在统一拍板台执行单条决策（批准 approve / 驳回 reject），真实回写对应权威表并留审计日志
     *
     * @return array<string,mixed>
     */
    function dd_decide(string $kind, string $id, string $decision, string $operator = 'admin', string $note = ''): array {
        $kind = trim($kind);
        $id = trim($id);
        $decision = strtolower(trim($decision));
        if ($id === '' || !in_array($decision, ['approve', 'reject'], true)) {
            return ['ok' => false, 'error' => '无效的决策参数'];
        }
        $res = ['ok' => false, 'error' => 'unsupported_kind'];

        if ($kind === 'ai_decision') {
            require_once __DIR__ . '/UserLoopNative.php';
            $res = $decision === 'approve'
                ? ul_decision_approve($id, $operator, $note ?: 'Approved in DecisionDesk')
                : ul_decision_reject($id, $operator, $note ?: 'Rejected in DecisionDesk');
        } elseif ($kind === 'mflow_gate') {
            require_once __DIR__ . '/MFlowMultiLang.php';
            $res = mflow_four_track_gate_decide($id, $decision, $operator, $note ?: 'Decided in DecisionDesk');
        } elseif ($kind === 'draft_article') {
            $artFile = DATA_DIR . '/articles/index.json';
            if (is_file($artFile) && function_exists('json_update')) {
                $found = false;
                $newStatus = $decision === 'approve' ? 'published' : 'archived';
                json_update($artFile, function (array $arts) use ($id, $newStatus, &$found): array {
                    foreach ($arts as $i => $a) {
                        if (is_array($a) && (string)($a['id'] ?? '') === $id) {
                            $arts[$i]['status'] = $newStatus;
                            $arts[$i]['updated_at'] = date('Y-m-d H:i:s');
                            $found = true;
                            break;
                        }
                    }
                    return $arts;
                });
                if ($found && $decision === 'approve' && class_exists('EventBus')) {
                    EventBus::publish('content.published', ['article_id' => $id, 'via' => 'decision_desk'], 'core:decision-desk');
                }
                $res = $found ? ['ok' => true, 'id' => $id, 'status' => $newStatus] : ['ok' => false, 'error' => 'article_not_found'];
            }
        } elseif ($kind === 'payflow_exception') {
            require_once __DIR__ . '/PayFlowExceptions.php';
            $act = $decision === 'approve' ? 'resolve' : 'ignore';
            $res = pf_exception_act($id, $act, $operator, ['note' => $note ?: 'Handled in DecisionDesk']);
        } elseif ($kind === 'inflow_verify') {
            $vf = DATA_DIR . '/plugins/insight-flow/verifications.json';
            if (is_file($vf) && function_exists('json_update')) {
                $found = false;
                $newSt = $decision === 'approve' ? 'effective' : 'dismissed';
                json_update($vf, function (array $list) use ($id, $newSt, &$found): array {
                    foreach ($list as $i => $v) {
                        if (is_array($v) && (string)($v['action_id'] ?? '') === $id) {
                            $list[$i]['status'] = $newSt;
                            $list[$i]['verified_at'] = date('c');
                            $found = true;
                            break;
                        }
                    }
                    return $list;
                });
                $res = $found ? ['ok' => true, 'id' => $id, 'status' => $newSt] : ['ok' => false, 'error' => 'verification_not_found'];
            }
        } elseif ($kind === 'partner_invite') {
            require_once __DIR__ . '/GrowthFlywheelLoop.php';
            $res = flywheel_decide_partner_invite($id, $decision, $operator, $note ?: 'Decided in DecisionDesk');
        } elseif ($kind === 'canvas_gate') {
            require_once __DIR__ . '/CanvasSystem.php';
            $res = canvas_gate_decide($id, $decision, $operator, $note ?: 'Decided in DecisionDesk');
        }

        // Step 2 真闭环单主干：拍板批准后立即自动进入 ActionExecutor 真实执行（发券/发信/发布/开课/裂变激活）+ 验证倒计时
        if (!empty($res['ok']) && $decision === 'approve' && is_file(__DIR__ . '/ActionExecutor.php')) {
            try {
                require_once __DIR__ . '/ActionExecutor.php';
                $aeRes = ae_execute_from_decision($kind, $id, $res, $operator, $note);
                $res['execution'] = $aeRes['execution'] ?? null;
                $res['execution_ok'] = !empty($aeRes['ok']);
            } catch (\Throwable $e) {
                $res['execution_error'] = $e->getMessage();
            }
        }

        if (!empty($res['ok']) && class_exists('AuditLog')) {
            AuditLog::log('decision_desk_' . $decision, 'governance', [
                'kind'         => $kind,
                'id'           => $id,
                'operator'     => $operator,
                'note'         => $note,
                'execution_id' => (string)($res['execution']['id'] ?? ''),
            ]);
        }
        return $res;
    }
}
