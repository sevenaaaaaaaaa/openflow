<?php
declare(strict_types=1);

function pf_merchant(array $cfg): string {
    return implode(':', [$cfg['app_id'] ?? '', $cfg['mch_id'] ?? '', !empty($cfg['sandbox']) ? 'sandbox' : 'live']);
}

function pf_gateway_op(string $no, string $kind): ?array {
    return Database::query('SELECT * FROM pf_gateway_ops WHERE order_no=? AND kind=?', [$no, $kind])[0] ?? null;
}

function pf_start_scan(string $no, string $channel): array {
    pf_commerce_ensure();
    $cfg = pf_online_channels()[$channel] ?? null;
    $unavailable = ['ok' => false, 'error' => '暂时无法生成付款码，请核对订单状态后重试。'];
    if (!$cfg || !empty($cfg['sandbox'])) return $unavailable;
    // 扫码前锁定通道，同一订单不能在两个网关各收一次。
    $order = txn_run(static function () use ($no, $channel, $cfg) {
        if (!Database::execute("UPDATE pf_orders SET channel=? WHERE order_no=? AND status='pending' AND currency='CNY'
            AND amount>0 AND channel IN ('manual', ?)", [$channel, $no, $channel])) return null;
        Database::execute("INSERT OR IGNORE INTO pf_gateway_ops(order_no, kind, merchant, state) VALUES (?, 'payment', ?, 'pending')", [$no, pf_merchant($cfg)]);
        $op = pf_gateway_op($no, 'payment');
        if ($op['merchant'] !== pf_merchant($cfg) || $op['state'] !== 'pending') return null;
        return Database::query('SELECT * FROM pf_orders WHERE order_no=?', [$no])[0];
    });
    if (!$order) return $unavailable;
    $res = $channel === 'alipay_rsa2' ? pf_alipay_precreate($order, $cfg) : pf_wechat_native_create($order, $cfg);
    return $res['ok'] ? $res : $unavailable;
}

function pf_matches_yuan(mixed $value, float $amount): bool {
    return is_numeric($value) && preg_match('/^\d+(?:\.\d{1,2})?$/D', (string)$value) && (float)$value === $amount;
}

function pf_query_payment(array $order, array $cfg): ?string {
    $no = $order['order_no'];
    if ($order['channel'] === 'alipay_rsa2') {
        $r = pf_alipay_call('alipay.trade.query', ['out_trade_no' => $no], $cfg);
        if (($r['code'] ?? '') !== '10000' || ($r['out_trade_no'] ?? '') !== $no
            || !in_array($r['trade_status'] ?? '', ['TRADE_SUCCESS', 'TRADE_FINISHED'], true)
            || !pf_matches_yuan($r['total_amount'] ?? null, (float)$order['amount'])) return null;
        return $r['trade_no'] ?? null;
    }
    $r = pf_wechat_call('/v3/pay/transactions/out-trade-no/' . rawurlencode($no) . '?mchid=' . rawurlencode($cfg['mch_id']), null, $cfg);
    if (($r['trade_state'] ?? '') !== 'SUCCESS' || ($r['out_trade_no'] ?? '') !== $no
        || ($r['appid'] ?? '') !== $cfg['app_id'] || ($r['mchid'] ?? '') !== $cfg['mch_id']
        || ($r['amount']['currency'] ?? '') !== 'CNY' || ($r['amount']['total'] ?? null) !== (int)round($order['amount'] * 100)) return null;
    return $r['transaction_id'] ?? null;
}

// 只有本地人工收款允许直接记账。线上订单必须拿到原交易的全额退款凭据。
function pf_request_refund(string $no, string $reason = ''): array {
    pf_commerce_ensure();
    $order = Database::query('SELECT * FROM pf_orders WHERE order_no=?', [$no])[0] ?? null;
    if (!$order || $order['status'] === 'pending') return ['ok' => false, 'error' => '订单尚未付款'];
    if ($order['status'] === 'refunded') return ['ok' => true, 'deduped' => true];
    if (pf_gateway_op($no, 'external')) return ['ok' => false, 'error' => '请在外部 PayFlow 收银台退款，等待签名通知确认'];
    $payment = pf_gateway_op($no, 'payment');
    if (!$payment && $order['channel'] === 'manual') return pf_order_refund($no, $reason);
    $cfg = pf_online_channels()[$order['channel']] ?? null;
    if (!$cfg || !$payment || $payment['state'] !== 'confirmed' || $payment['merchant'] !== pf_merchant($cfg)) {
        return ['ok' => false, 'error' => '缺少原收款通道或交易流水，请在原渠道核账'];
    }
    $first = Database::execute("INSERT OR IGNORE INTO pf_gateway_ops(order_no, kind, merchant, state, reason)
        VALUES (?, 'refund', ?, 'processing', ?)", [$no, $payment['merchant'], $reason]);
    return pf_check_refund($order, $cfg, (bool)$first);
}

function pf_check_refund(array $order, array $cfg, bool $submit): array {
    $no = $order['order_no'];
    $op = pf_gateway_op($no, 'refund');
    $payment = pf_gateway_op($no, 'payment');
    $id = 'RF' . substr(hash('sha256', $no), 0, 28);
    $amount = (float)$order['amount'];
    $pending = ['ok' => false, 'processing' => true, 'error' => '退款待渠道确认，系统将自动查单，请勿重复转账'];
    if ($order['channel'] === 'alipay_rsa2') {
        $biz = ['out_trade_no' => $no, 'out_request_no' => $id];
        if ($submit) $biz['refund_amount'] = number_format($amount, 2, '.', '');
        $r = pf_alipay_call($submit ? 'alipay.trade.refund' : 'alipay.trade.fastpay.refund.query', $biz, $cfg);
        if ($submit && ($r['code'] ?? '') === '40004') return pf_refund_review($no);
        if (($r['code'] ?? '') !== '10000' || ($r['out_trade_no'] ?? '') !== $no || ($r['trade_no'] ?? '') !== $payment['remote_id']
            || !pf_matches_yuan($r[$submit ? 'refund_fee' : 'refund_amount'] ?? null, $amount)
            || ($submit ? ($r['fund_change'] ?? '') !== 'Y' : (($r['refund_status'] ?? '') !== 'REFUND_SUCCESS' || ($r['out_request_no'] ?? '') !== $id))) return $pending;
        $remote = $id;
    } else {
        $cents = (int)round($amount * 100);
        $r = pf_wechat_call('/v3/refund/domestic/refunds' . ($submit ? '' : '/' . $id), $submit ? [
            'out_trade_no' => $no, 'out_refund_no' => $id, 'amount' => ['total' => $cents, 'refund' => $cents, 'currency' => 'CNY'],
        ] : null, $cfg);
        if (($r['out_trade_no'] ?? '') !== $no || ($r['out_refund_no'] ?? '') !== $id || ($r['transaction_id'] ?? '') !== $payment['remote_id']
            || ($r['amount']['total'] ?? null) !== $cents || ($r['amount']['refund'] ?? null) !== $cents
            || ($r['amount']['currency'] ?? 'CNY') !== 'CNY' || empty($r['refund_id'])) return $pending;
        if (in_array($r['status'] ?? '', ['CLOSED', 'ABNORMAL'], true)) return pf_refund_review($no);
        if (($r['status'] ?? '') !== 'SUCCESS') return $pending;
        $remote = $r['refund_id'];
    }
    return txn_run(static function () use ($op, $no, $remote) {
        Database::execute("UPDATE pf_gateway_ops SET state='confirmed', remote_id=? WHERE order_no=? AND kind='refund'", [$remote, $no]);
        $result = pf_order_refund($no, $op['reason']);
        $file = DATA_DIR . '/refund-requests.json';
        if ($result['ok'] && is_file($file)) {
            json_update($file, static function (array $requests) use ($no) {
                foreach ($requests as &$request) {
                    if ($request['order_id'] === $no && in_array($request['status'], ['pending', 'processing'], true)) {
                        $request['status'] = 'approved';
                        $request['handled_at'] = date('Y-m-d H:i:s');
                    }
                }
                return $requests;
            });
        }
        return $result;
    });
}

function pf_refund_review(string $no): array {
    Database::execute("UPDATE pf_gateway_ops SET state='review' WHERE order_no=? AND kind='refund' AND state='processing'", [$no]);
    return ['ok' => false, 'error' => '退款异常，请在原渠道核对退款流水，权益暂时保留'];
}

function pf_reconcile(): array {
    pf_commerce_ensure();
    $channels = pf_online_channels();
    $counts = ['confirmed' => 0, 'unresolved' => 0, 'deliveries_repaired' => 0];
    $deadline = microtime(true) + 10;
    $rows = Database::query("SELECT o.*, g.kind, g.merchant FROM pf_gateway_ops g JOIN pf_orders o ON o.order_no=g.order_no
        WHERE (g.kind='payment' AND g.state='pending' AND o.status='pending') OR (g.kind='refund' AND g.state IN ('processing','review') AND o.status='paid')
        ORDER BY g.checked_at LIMIT 20");
    foreach ($rows as $order) {
        if (microtime(true) >= $deadline) break;
        $no = $order['order_no'];
        Database::execute('UPDATE pf_gateway_ops SET checked_at=? WHERE order_no=? AND kind=?', [time(), $no, $order['kind']]);
        $cfg = $channels[$order['channel']] ?? null;
        $ok = false;
        try {
            if ($cfg && pf_merchant($cfg) === $order['merchant']) {
                if ($order['kind'] === 'refund') $ok = pf_check_refund($order, $cfg, false)['ok'];
                elseif ($trade = pf_query_payment($order, $cfg)) {
                    $ok = pf_confirm_payment($no, $order['channel'], (int)round($order['amount'] * 100), $trade, $cfg)['ok'];
                }
            }
        } catch (Throwable $e) {
            error_log('PayFlow reconciliation pending: ' . $no . ' ' . get_class($e));
        }
        $counts[$ok ? 'confirmed' : 'unresolved']++;
    }
    // 对交付缺口只补许可证，不重放成交事件、佣金或已被新订单覆盖的会员等级。
    $missing = Database::query("SELECT o.order_no FROM pf_orders o JOIN pf_gateway_ops g ON g.order_no=o.order_no
        LEFT JOIN pf_deliveries d ON d.order_no=o.order_no WHERE g.state='confirmed' AND g.kind IN ('payment','external')
        AND o.status='paid' AND d.order_no IS NULL LIMIT 50");
    foreach ($missing as $row) {
        $repaired = txn_run(static function () use ($row) {
            $order = Database::query("SELECT * FROM pf_orders WHERE order_no=? AND status='paid'", [$row['order_no']])[0] ?? null;
            return $order && !empty(pf_auto_deliver($order)['delivery']);
        });
        if ($repaired) $counts['deliveries_repaired']++;
    }
    return $counts;
}
