<?php
declare(strict_types=1);
/**
 * PayFlowExceptions —— 支付异常订单中心（扫描、工单追踪、人工核账与安全补偿，Batch 4）
 *
 * 覆盖六类异常：
 *   1. refund_review    : 退款被渠道置为异常/关闭（pf_gateway_ops.state='review'），需人工核账
 *   2. refund_stuck     : 退款长时间停留在 processing（默认 >15 分钟）未终态
 *   3. payment_timeout  : 线上扫码/网关订单长时间停留在 pending（默认 >30 分钟）未确认
 *   4. delivery_missing : 订单已 paid 但缺少 pf_deliveries 发货记录（License/发票缺口）
 *   5. cart_mismatch    : cart_* 订单在 pf_orders 真源与 data/shop/orders.json 投影不一致
 *   6. manual_flagged   : 运营/财务人工登记的核账争议工单
 *
 * 安全红线：本模块绝不自动发起真实线上扣款或线上资金退回；
 * 人工确认入账/确认退款必须提供渠道流水号（remote_id）+ 核账备注 + 操作人，并全量记入 pf_exception_logs 审计时间线。
 */

require_once __DIR__ . '/PayFlowCommerce.php';
require_once __DIR__ . '/PayFlowSettlement.php';

if (!defined('PF_EXCEPTION_KINDS')) {
    define('PF_EXCEPTION_KINDS', [
        'refund_review'    => ['label' => '退款异常待核账', 'severity' => 'critical'],
        'refund_stuck'     => ['label' => '退款处理超时',   'severity' => 'high'],
        'delivery_missing' => ['label' => '已付未发货缺口', 'severity' => 'high'],
        'cart_mismatch'    => ['label' => '商城投影不一致', 'severity' => 'high'],
        'payment_timeout'  => ['label' => '支付待确认超时', 'severity' => 'medium'],
        'manual_flagged'   => ['label' => '人工标记核账',   'severity' => 'medium'],
    ]);
}

if (!function_exists('pf_exception_log')) {

    /**
     * 写入不可篡改的异常工单操作日志
     *
     * @param array<string,mixed> $meta
     */
    function pf_exception_log(string $caseId, string $orderNo, string $action, string $operator = 'system', string $note = '', array $meta = []): void {
        pf_commerce_ensure();
        Database::execute(
            "INSERT INTO pf_exception_logs (case_id, order_no, action, operator, note, meta_json, created_at)
             VALUES (?,?,?,?,?,?,?)",
            [$caseId, $orderNo, $action, $operator, $note, json_encode($meta, JSON_UNESCAPED_UNICODE) ?: '{}', gmdate('Y-m-d\TH:i:s\Z')]
        );
    }

    /**
     * 幂等创建或更新一笔异常工单（按 order_no + kind 唯一）
     *
     * @param array<string,mixed> $meta
     * @return array<string,mixed>
     */
    function pf_exception_open(
        string $orderNo,
        string $kind,
        string $summary,
        string $severity = '',
        string $operator = 'system',
        array $meta = []
    ): array {
        pf_commerce_ensure();
        $orderNo = trim($orderNo);
        $kind = trim($kind);
        if ($orderNo === '' || $kind === '') return ['ok' => false, 'error' => 'missing_order_or_kind'];
        if (!isset(PF_EXCEPTION_KINDS[$kind])) $kind = 'manual_flagged';
        if ($severity === '' || !in_array($severity, ['critical', 'high', 'medium', 'low'], true)) {
            $severity = (string)(PF_EXCEPTION_KINDS[$kind]['severity'] ?? 'medium');
        }

        $nowIso = gmdate('Y-m-d\TH:i:s\Z');
        $existing = Database::query("SELECT * FROM pf_exception_cases WHERE order_no = ? AND kind = ? LIMIT 1", [$orderNo, $kind])[0] ?? null;

        if ($existing) {
            $caseId = (string)$existing['id'];
            $curStatus = (string)$existing['status'];
            if (in_array($curStatus, ['open', 'investigating'], true)) {
                Database::execute(
                    "UPDATE pf_exception_cases SET severity = ?, summary = ?, updated_at = ? WHERE id = ?",
                    [$severity, $summary, $nowIso, $caseId]
                );
                $fresh = Database::query("SELECT * FROM pf_exception_cases WHERE id = ? LIMIT 1", [$caseId])[0] ?? $existing;
                return ['ok' => true, 'created' => false, 'reopened' => false, 'case' => $fresh];
            }
            // 手动标记时允许重开；自动扫描不对 ignored 反复打扰
            if ($operator !== 'system' || $curStatus === 'resolved') {
                if ($operator === 'system' && $curStatus === 'resolved' && $kind === 'manual_flagged') {
                    return ['ok' => true, 'created' => false, 'reopened' => false, 'case' => $existing];
                }
                if ($operator !== 'system' || $curStatus === 'resolved') {
                    Database::execute(
                        "UPDATE pf_exception_cases SET status = 'open', severity = ?, summary = ?, resolution = '', resolved_by = '', resolved_at = '', updated_at = ? WHERE id = ?",
                        [$severity, $summary, $nowIso, $caseId]
                    );
                    pf_exception_log($caseId, $orderNo, 'reopened', $operator, $summary, $meta);
                    $fresh = Database::query("SELECT * FROM pf_exception_cases WHERE id = ? LIMIT 1", [$caseId])[0] ?? $existing;
                    return ['ok' => true, 'created' => false, 'reopened' => true, 'case' => $fresh];
                }
            }
            return ['ok' => true, 'created' => false, 'reopened' => false, 'case' => $existing];
        }

        $caseId = 'exc_' . substr(hash('sha256', $orderNo . '|' . $kind), 0, 12);
        Database::execute(
            "INSERT INTO pf_exception_cases
             (id, order_no, kind, severity, status, summary, remote_id, assignee, resolution, resolved_by, resolved_at, created_at, updated_at)
             VALUES (?,?,?,?, 'open', ?, '', '', '', '', '', ?, ?)",
            [$caseId, $orderNo, $kind, $severity, $summary, $nowIso, $nowIso]
        );
        pf_exception_log($caseId, $orderNo, 'opened', $operator, $summary, $meta);
        $fresh = Database::query("SELECT * FROM pf_exception_cases WHERE id = ? LIMIT 1", [$caseId])[0] ?? [];
        return ['ok' => true, 'created' => true, 'reopened' => false, 'case' => $fresh];
    }

    /**
     * 扫描全量支付异常并同步工单状态（已恢复的自动结案，新增/复发的自动开单）
     *
     * @param array<string,mixed> $opts payment_timeout_sec(int=1800), refund_timeout_sec(int=900)
     * @return array<string,mixed>
     */
    function pf_exceptions_scan(?int $nowTs = null, array $opts = []): array {
        pf_commerce_ensure();
        $now = $nowTs ?? time();
        $payTimeout = max(60, (int)($opts['payment_timeout_sec'] ?? 1800));
        $refTimeout = max(60, (int)($opts['refund_timeout_sec'] ?? 900));

        $detected = []; // "order_no|kind" => ['order_no', 'kind', 'severity', 'summary', 'meta']

        // 1. 退款异常（review）与退款卡死（processing 超时）
        $refOps = Database::query(
            "SELECT g.*, o.amount, o.channel, o.email, o.status AS order_status, o.updated_at AS order_updated_at
             FROM pf_gateway_ops g
             JOIN pf_orders o ON o.order_no = g.order_no
             WHERE g.kind = 'refund' AND g.state IN ('review', 'processing') AND o.status = 'paid'"
        );
        foreach ($refOps as $r) {
            $no = (string)$r['order_no'];
            $state = (string)$r['state'];
            $checked = (int)($r['checked_at'] ?? 0);
            $refBase = $checked > 0 ? $checked : (strtotime((string)($r['order_updated_at'] ?? '')) ?: $now);
            if ($state === 'review') {
                $detected[$no . '|refund_review'] = [
                    'order_no' => $no,
                    'kind'     => 'refund_review',
                    'severity' => 'critical',
                    'summary'  => "通道 {$r['channel']} 退款返回异常（review），金额 ¥" . number_format((float)$r['amount'], 2) . "，请前往商户后台核对退款流水后人工确认",
                    'meta'     => ['channel' => $r['channel'], 'amount' => (float)$r['amount'], 'reason' => (string)($r['reason'] ?? '')],
                ];
            } elseif ($state === 'processing' && ($now - $refBase) >= $refTimeout) {
                $mins = max(1, (int)floor(($now - $refBase) / 60));
                $detected[$no . '|refund_stuck'] = [
                    'order_no' => $no,
                    'kind'     => 'refund_stuck',
                    'severity' => 'high',
                    'summary'  => "退款已处理约 {$mins} 分钟仍未终态（通道 {$r['channel']} · ¥" . number_format((float)$r['amount'], 2) . "）",
                    'meta'     => ['channel' => $r['channel'], 'elapsed_sec' => $now - $refBase],
                ];
            }
        }

        // 2. 线上支付待确认超时（payment pending 超过阈值）
        $payOps = Database::query(
            "SELECT g.*, o.amount, o.channel, o.email, o.created_at AS order_created_at
             FROM pf_gateway_ops g
             JOIN pf_orders o ON o.order_no = g.order_no
             WHERE g.kind = 'payment' AND g.state = 'pending' AND o.status = 'pending'"
        );
        foreach ($payOps as $p) {
            $createdTs = strtotime((string)($p['order_created_at'] ?? '')) ?: 0;
            if ($createdTs > 0 && ($now - $createdTs) >= $payTimeout) {
                $no = (string)$p['order_no'];
                $mins = max(1, (int)floor(($now - $createdTs) / 60));
                $detected[$no . '|payment_timeout'] = [
                    'order_no' => $no,
                    'kind'     => 'payment_timeout',
                    'severity' => 'medium',
                    'summary'  => "线上支付单（{$p['channel']} · ¥" . number_format((float)$p['amount'], 2) . "）已等待 {$mins} 分钟未收到渠道确认",
                    'meta'     => ['channel' => $p['channel'], 'elapsed_sec' => $now - $createdTs],
                ];
            }
        }

        // 3. 已支付但缺少自动发货记录（pf_deliveries 缺失）
        $missingDel = Database::query(
            "SELECT o.order_no, o.email, o.product_slug, o.amount, o.channel, o.paid_at
             FROM pf_orders o
             LEFT JOIN pf_deliveries d ON d.order_no = o.order_no
             WHERE o.status = 'paid' AND d.order_no IS NULL"
        );
        foreach ($missingDel as $m) {
            $no = (string)$m['order_no'];
            $detected[$no . '|delivery_missing'] = [
                'order_no' => $no,
                'kind'     => 'delivery_missing',
                'severity' => 'high',
                'summary'  => "订单已支付（¥" . number_format((float)$m['amount'], 2) . "）但缺少 License/发票发货记录，可一键补发",
                'meta'     => ['product_slug' => $m['product_slug'], 'email' => $m['email']],
            ];
        }

        // 4. cart_* 订单在 pf_orders 真源与 data/shop/orders.json 投影不一致
        $shopFile = defined('DATA_DIR') ? (DATA_DIR . '/shop/orders.json') : '';
        if ($shopFile !== '' && is_file($shopFile) && function_exists('json_read')) {
            $cartMap = [];
            foreach ((array)json_read($shopFile) as $co) {
                if (is_array($co) && !empty($co['id'])) $cartMap[(string)$co['id']] = $co;
            }
            $pfCarts = Database::query("SELECT order_no, status, amount, email, product_slug FROM pf_orders WHERE order_no LIKE 'cart_%'");
            foreach ($pfCarts as $pc) {
                $no = (string)$pc['order_no'];
                $proj = $cartMap[$no] ?? null;
                if (!$proj) {
                    $detected[$no . '|cart_mismatch'] = [
                        'order_no' => $no,
                        'kind'     => 'cart_mismatch',
                        'severity' => 'high',
                        'summary'  => "PayFlow 订单 {$no}（{$pc['status']}）在商城 orders.json 中缺少对应投影记录",
                        'meta'     => ['pf_status' => $pc['status'], 'shop_status' => 'MISSING'],
                    ];
                } elseif ((string)($proj['status'] ?? '') !== (string)$pc['status']
                    || round((float)($proj['total'] ?? $proj['amount'] ?? 0), 2) !== round((float)$pc['amount'], 2)) {
                    $detected[$no . '|cart_mismatch'] = [
                        'order_no' => $no,
                        'kind'     => 'cart_mismatch',
                        'severity' => 'high',
                        'summary'  => "购物车投影状态/金额漂移：PayFlow={$pc['status']}(¥{$pc['amount']}) vs Shop=" . ($proj['status'] ?? '?') . "(¥" . ($proj['total'] ?? $proj['amount'] ?? '?') . ")",
                        'meta'     => ['pf_status' => $pc['status'], 'shop_status' => $proj['status'] ?? ''],
                    ];
                }
            }
        }

        $opened = 0;
        $updated = 0;
        foreach ($detected as $item) {
            $res = pf_exception_open($item['order_no'], $item['kind'], $item['summary'], $item['severity'], 'system', $item['meta']);
            if (!empty($res['created']) || !empty($res['reopened'])) $opened++;
            else $updated++;
        }

        // 自动扫描类工单若异常已自行消除，则自动结案（不影响 manual_flagged）
        $autoResolved = 0;
        $openCases = Database::query(
            "SELECT * FROM pf_exception_cases WHERE status IN ('open', 'investigating') AND kind != 'manual_flagged'"
        );
        $nowIso = gmdate('Y-m-d\TH:i:s\Z', $now);
        foreach ($openCases as $c) {
            $k = (string)$c['order_no'] . '|' . (string)$c['kind'];
            if (!isset($detected[$k])) {
                Database::execute(
                    "UPDATE pf_exception_cases SET status = 'resolved', resolution = '系统巡检确认异常已消除', resolved_by = 'system:auto_reconcile', resolved_at = ?, updated_at = ? WHERE id = ?",
                    [$nowIso, $nowIso, (string)$c['id']]
                );
                pf_exception_log((string)$c['id'], (string)$c['order_no'], 'auto_resolved', 'system', '巡检确认订单状态与交付已恢复正常');
                $autoResolved++;
            }
        }

        $summary = pf_exceptions_summary();
        return [
            'scanned_at'    => $nowIso,
            'detected'      => count($detected),
            'opened'        => $opened,
            'updated'       => $updated,
            'auto_resolved' => $autoResolved,
            'open_total'    => $summary['open'] + $summary['investigating'],
            'summary'       => $summary,
        ];
    }

    /**
     * 异常订单中心概览统计
     *
     * @return array<string,mixed>
     */
    function pf_exceptions_summary(): array {
        pf_commerce_ensure();
        $out = [
            'open'          => 0,
            'investigating' => 0,
            'resolved'      => 0,
            'ignored'       => 0,
            'critical_open' => 0,
            'high_open'     => 0,
            'total'         => 0,
            'by_kind'       => [],
        ];
        foreach (Database::query("SELECT status, severity, kind, COUNT(*) AS cnt FROM pf_exception_cases GROUP BY status, severity, kind") as $r) {
            $st = (string)$r['status'];
            $sev = (string)$r['severity'];
            $kind = (string)$r['kind'];
            $cnt = (int)$r['cnt'];
            if (isset($out[$st])) $out[$st] += $cnt;
            $out['total'] += $cnt;
            if (in_array($st, ['open', 'investigating'], true)) {
                if ($sev === 'critical') $out['critical_open'] += $cnt;
                if ($sev === 'high') $out['high_open'] += $cnt;
                $out['by_kind'][$kind] = ($out['by_kind'][$kind] ?? 0) + $cnt;
            }
        }
        return $out;
    }

    /**
     * 查询异常工单列表（关联订单、网关状态与最近追踪时间线）
     *
     * @param array<string,mixed> $filters status, kind, severity, q, limit
     * @return list<array<string,mixed>>
     */
    function pf_exceptions_list(array $filters = []): array {
        pf_commerce_ensure();
        $sql = "SELECT c.*,
                       o.email, o.product_slug, o.amount, o.currency, o.channel, o.status AS order_status, o.created_at AS order_created_at,
                       gp.state AS payment_state, gp.remote_id AS payment_remote_id,
                       gr.state AS refund_state, gr.remote_id AS refund_remote_id
                FROM pf_exception_cases c
                LEFT JOIN pf_orders o ON o.order_no = c.order_no
                LEFT JOIN pf_gateway_ops gp ON gp.order_no = c.order_no AND gp.kind = 'payment'
                LEFT JOIN pf_gateway_ops gr ON gr.order_no = c.order_no AND gr.kind = 'refund'
                WHERE 1=1";
        $params = [];
        $status = trim((string)($filters['status'] ?? ''));
        if ($status === 'active') {
            $sql .= " AND c.status IN ('open', 'investigating')";
        } elseif ($status !== '') {
            $sql .= " AND c.status = ?";
            $params[] = $status;
        }
        if (!empty($filters['kind'])) {
            $sql .= " AND c.kind = ?";
            $params[] = (string)$filters['kind'];
        }
        if (!empty($filters['severity'])) {
            $sql .= " AND c.severity = ?";
            $params[] = (string)$filters['severity'];
        }
        if (!empty($filters['q'])) {
            $q = '%' . trim((string)$filters['q']) . '%';
            $sql .= " AND (c.id LIKE ? OR c.order_no LIKE ? OR c.summary LIKE ? OR o.email LIKE ?)";
            array_push($params, $q, $q, $q, $q);
        }
        $limit = max(1, min(300, (int)($filters['limit'] ?? 100)));
        $sql .= " ORDER BY CASE c.status WHEN 'open' THEN 1 WHEN 'investigating' THEN 2 ELSE 9 END,
                           CASE c.severity WHEN 'critical' THEN 1 WHEN 'high' THEN 2 WHEN 'medium' THEN 3 ELSE 4 END,
                           c.updated_at DESC
                  LIMIT {$limit}";
        $rows = Database::query($sql, $params);
        foreach ($rows as &$r) {
            $r['kind_label'] = (string)(PF_EXCEPTION_KINDS[$r['kind']]['label'] ?? $r['kind']);
            $r['logs'] = Database::query(
                "SELECT * FROM pf_exception_logs WHERE case_id = ? ORDER BY id DESC LIMIT 10",
                [(string)$r['id']]
            );
        }
        unset($r);
        return $rows;
    }

    /**
     * 对异常工单执行人工核账、安全补偿或状态流转
     *
     * @param array<string,mixed> $payload remote_id, note, assignee
     * @return array<string,mixed>
     */
    function pf_exception_act(string $caseId, string $action, string $operator, array $payload = []): array {
        pf_commerce_ensure();
        $case = Database::query("SELECT * FROM pf_exception_cases WHERE id = ? LIMIT 1", [$caseId])[0] ?? null;
        if (!$case) return ['ok' => false, 'error' => 'case_not_found'];

        $orderNo = (string)$case['order_no'];
        $operator = trim($operator) ?: 'admin';
        $note = trim((string)($payload['note'] ?? ''));
        $remoteId = trim((string)($payload['remote_id'] ?? ''));
        $nowIso = gmdate('Y-m-d\TH:i:s\Z');

        if ($action === 'add_note') {
            if ($note === '') return ['ok' => false, 'error' => '请填写核账/追踪备注'];
            $assignee = trim((string)($payload['assignee'] ?? ($case['assignee'] ?: $operator)));
            $nextStatus = $case['status'] === 'open' ? 'investigating' : (string)$case['status'];
            Database::execute(
                "UPDATE pf_exception_cases SET status = ?, assignee = ?, remote_id = CASE WHEN ? != '' THEN ? ELSE remote_id END, updated_at = ? WHERE id = ?",
                [$nextStatus, $assignee, $remoteId, $remoteId, $nowIso, $caseId]
            );
            pf_exception_log($caseId, $orderNo, 'note', $operator, $note, ['remote_id' => $remoteId, 'assignee' => $assignee]);
            return ['ok' => true, 'status' => $nextStatus, 'message' => '已记录核账追踪备注'];
        }

        if ($action === 'repair_delivery') {
            $order = Database::query("SELECT * FROM pf_orders WHERE order_no = ? LIMIT 1", [$orderNo])[0] ?? null;
            if (!$order || (string)$order['status'] !== 'paid') {
                return ['ok' => false, 'error' => '仅已支付订单支持补发虚拟货/权益'];
            }
            $del = txn_run(static function () use ($order, $nowIso) {
                $d = pf_auto_deliver($order);
                $ent = pf_entitlement_get((string)$order['email']);
                if (empty($ent['active'])) {
                    pf_entitlement_put([
                        'email'      => (string)$order['email'],
                        'active'     => true,
                        'level'      => 'pro',
                        'product'    => (string)$order['product_slug'],
                        'order_no'   => (string)$order['order_no'],
                        'last_event' => 'order.delivery_repaired',
                        'expires_at' => (string)($ent['expires_at'] ?? ''),
                        'updated_at' => $nowIso,
                    ]);
                }
                return $d;
            });
            $resolution = $note !== '' ? $note : '已补发 License 与电子发票并核验权益';
            Database::execute(
                "UPDATE pf_exception_cases SET status = 'resolved', resolution = ?, resolved_by = ?, resolved_at = ?, updated_at = ? WHERE id = ?",
                [$resolution, $operator, $nowIso, $nowIso, $caseId]
            );
            pf_exception_log($caseId, $orderNo, 'repair_delivery', $operator, $resolution, [
                'license_key' => (string)($del['delivery']['license_key'] ?? ''),
                'invoice_no'  => (string)($del['delivery']['invoice_no'] ?? ''),
            ]);
            return ['ok' => true, 'status' => 'resolved', 'delivery' => $del['delivery'] ?? null, 'message' => '虚拟货发货已补齐并结案'];
        }

        if ($action === 'sync_cart') {
            $order = Database::query("SELECT * FROM pf_orders WHERE order_no = ? LIMIT 1", [$orderNo])[0] ?? null;
            if (!$order || !str_starts_with($orderNo, 'cart_')) {
                return ['ok' => false, 'error' => '仅 cart_* 购物车订单支持投影对齐'];
            }
            $st = (string)$order['status'];
            if (!in_array($st, ['paid', 'refunded'], true)) {
                return ['ok' => false, 'error' => '订单尚未处于 paid/refunded 状态，无需投影同步'];
            }
            try {
                pf_project_cart($order, $st, $nowIso, $note ?: 'exception_center_sync');
            } catch (\Throwable $e) {
                return ['ok' => false, 'error' => '投影对齐失败：' . $e->getMessage()];
            }
            $resolution = $note !== '' ? $note : "已将商城订单投影对齐至 PayFlow 状态（{$st}）";
            Database::execute(
                "UPDATE pf_exception_cases SET status = 'resolved', resolution = ?, resolved_by = ?, resolved_at = ?, updated_at = ? WHERE id = ?",
                [$resolution, $operator, $nowIso, $nowIso, $caseId]
            );
            pf_exception_log($caseId, $orderNo, 'sync_cart', $operator, $resolution, ['synced_status' => $st]);
            return ['ok' => true, 'status' => 'resolved', 'message' => $resolution];
        }

        if ($action === 'manual_confirm_paid') {
            if ($remoteId === '' || $note === '') {
                return ['ok' => false, 'error' => '人工核账入账必须填写渠道交易流水号（remote_id）与核账说明'];
            }
            $order = Database::query("SELECT * FROM pf_orders WHERE order_no = ? LIMIT 1", [$orderNo])[0] ?? null;
            if (!$order) return ['ok' => false, 'error' => 'order_not_found'];
            if ((string)$order['status'] === 'refunded') return ['ok' => false, 'error' => '已退款订单不可人工确认入账'];

            $paidRes = txn_run(static function () use ($orderNo, $order, $remoteId, $nowIso) {
                $op = pf_gateway_op($orderNo, 'payment');
                if ($op) {
                    Database::execute(
                        "UPDATE pf_gateway_ops SET state = 'confirmed', remote_id = ?, checked_at = ? WHERE order_no = ? AND kind = 'payment'",
                        [$remoteId, time(), $orderNo]
                    );
                } else {
                    Database::execute(
                        "INSERT OR REPLACE INTO pf_gateway_ops (order_no, kind, merchant, state, remote_id, reason, checked_at)
                         VALUES (?, 'payment', ?, 'confirmed', ?, 'manual_reconcile', ?)",
                        [$orderNo, (string)$order['channel'] . ':manual', $remoteId, time()]
                    );
                }
                return pf_order_mark_paid($orderNo);
            });
            if (empty($paidRes['ok'])) {
                return ['ok' => false, 'error' => '人工入账失败：' . (string)($paidRes['error'] ?? 'unknown')];
            }
            $resolution = "人工核账确认收款（流水 {$remoteId}）：{$note}";
            Database::execute(
                "UPDATE pf_exception_cases SET status = 'resolved', remote_id = ?, resolution = ?, resolved_by = ?, resolved_at = ?, updated_at = ? WHERE id = ?",
                [$remoteId, $resolution, $operator, $nowIso, $nowIso, $caseId]
            );
            pf_exception_log($caseId, $orderNo, 'manual_confirm_paid', $operator, $resolution, ['remote_id' => $remoteId]);
            return ['ok' => true, 'status' => 'resolved', 'order' => $paidRes['order'] ?? null, 'message' => '已核账入账、自动发货并结案'];
        }

        if ($action === 'manual_confirm_refund') {
            if ($remoteId === '' || $note === '') {
                return ['ok' => false, 'error' => '人工核账确认退款必须填写渠道退款单号（remote_id）与核账说明'];
            }
            $order = Database::query("SELECT * FROM pf_orders WHERE order_no = ? LIMIT 1", [$orderNo])[0] ?? null;
            if (!$order) return ['ok' => false, 'error' => 'order_not_found'];
            if ((string)$order['status'] === 'pending') return ['ok' => false, 'error' => '未支付订单不能执行退款确认'];

            $refRes = txn_run(static function () use ($orderNo, $order, $remoteId, $note) {
                $op = pf_gateway_op($orderNo, 'refund');
                if ($op) {
                    Database::execute(
                        "UPDATE pf_gateway_ops SET state = 'confirmed', remote_id = ?, checked_at = ? WHERE order_no = ? AND kind = 'refund'",
                        [$remoteId, time(), $orderNo]
                    );
                } else {
                    Database::execute(
                        "INSERT OR REPLACE INTO pf_gateway_ops (order_no, kind, merchant, state, remote_id, reason, checked_at)
                         VALUES (?, 'refund', ?, 'confirmed', ?, ?, ?)",
                        [$orderNo, (string)$order['channel'] . ':manual', $remoteId, $note, time()]
                    );
                }
                $r = pf_order_refund($orderNo, $note);
                $reqFile = defined('DATA_DIR') ? (DATA_DIR . '/refund-requests.json') : '';
                if (!empty($r['ok']) && $reqFile !== '' && is_file($reqFile) && function_exists('json_update')) {
                    json_update($reqFile, static function (array $requests) use ($orderNo) {
                        foreach ($requests as &$req) {
                            if (($req['order_id'] ?? '') === $orderNo && in_array($req['status'] ?? '', ['pending', 'processing'], true)) {
                                $req['status'] = 'approved';
                                $req['handled_at'] = date('Y-m-d H:i:s');
                            }
                        }
                        return $requests;
                    });
                }
                return $r;
            });
            if (empty($refRes['ok'])) {
                return ['ok' => false, 'error' => '人工退款确认失败：' . (string)($refRes['error'] ?? 'unknown')];
            }
            $resolution = "人工核账确认原路退款完成（退款流水 {$remoteId}）：{$note}";
            Database::execute(
                "UPDATE pf_exception_cases SET status = 'resolved', remote_id = ?, resolution = ?, resolved_by = ?, resolved_at = ?, updated_at = ? WHERE id = ?",
                [$remoteId, $resolution, $operator, $nowIso, $nowIso, $caseId]
            );
            pf_exception_log($caseId, $orderNo, 'manual_confirm_refund', $operator, $resolution, ['remote_id' => $remoteId]);
            return ['ok' => true, 'status' => 'resolved', 'message' => '已确认退款、回收权益与佣金并结案'];
        }

        if (in_array($action, ['resolve', 'ignore'], true)) {
            $newStatus = $action === 'resolve' ? 'resolved' : 'ignored';
            $resolution = $note !== '' ? $note : ($action === 'resolve' ? '人工核对完成并结案' : '人工确认无需处理');
            Database::execute(
                "UPDATE pf_exception_cases SET status = ?, remote_id = CASE WHEN ? != '' THEN ? ELSE remote_id END, resolution = ?, resolved_by = ?, resolved_at = ?, updated_at = ? WHERE id = ?",
                [$newStatus, $remoteId, $remoteId, $resolution, $operator, $nowIso, $nowIso, $caseId]
            );
            pf_exception_log($caseId, $orderNo, $action, $operator, $resolution, ['remote_id' => $remoteId]);
            return ['ok' => true, 'status' => $newStatus, 'message' => $newStatus === 'resolved' ? '工单已结案' : '工单已忽略'];
        }

        if ($action === 'reopen') {
            $reason = $note !== '' ? $note : '人工重新打开核账';
            Database::execute(
                "UPDATE pf_exception_cases SET status = 'open', resolution = '', resolved_by = '', resolved_at = '', updated_at = ? WHERE id = ?",
                [$nowIso, $caseId]
            );
            pf_exception_log($caseId, $orderNo, 'reopen', $operator, $reason);
            return ['ok' => true, 'status' => 'open', 'message' => '工单已重新打开'];
        }

        return ['ok' => false, 'error' => 'unknown_action: ' . $action];
    }
}
