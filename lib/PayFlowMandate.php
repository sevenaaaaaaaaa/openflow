<?php
declare(strict_types=1);

// 只允许为已有订阅签约，金额、周期、身份均取自服务端，签约本身不发货。
function pf_mandate_terms(array $sub): string {
    return hash('sha256', json_encode([$sub['email'], $sub['product_slug'], $sub['amount'], $sub['plan_days'], $sub['created_at']]));
}

function pf_mandate_url(string $id, string $email): ?string {
    pf_commerce_ensure();
    $cfg = pf_online_channels()['alipay_rsa2'] ?? null;
    $scene = trim((string)getenv('OF_ALIPAY_SIGN_SCENE'));
    $sub = Database::query("SELECT * FROM pf_subscriptions WHERE id=? AND email=? AND channel='alipay_rsa2' AND status='active'", [$id, strtolower($email)])[0] ?? null;
    if (!$cfg || $cfg['sandbox'] || !$scene || !$sub || $sub['amount'] <= 0 || $sub['amount'] > 100
        || $sub['plan_days'] < 7 || strtotime($sub['current_period_end']) <= time()) return null;
    Database::execute("INSERT OR IGNORE INTO pf_mandates(subscription_id, external_no, merchant, scene, terms, state) VALUES (?,?,?,?,?,'pending')",
        [$id, 'OF' . bin2hex(random_bytes(14)), pf_merchant($cfg), $scene, pf_mandate_terms($sub)]);
    $m = Database::query('SELECT * FROM pf_mandates WHERE subscription_id=?', [$id])[0];
    if ($m['state'] !== 'pending' || $m['terms'] !== pf_mandate_terms($sub) || $m['merchant'] !== pf_merchant($cfg) || $m['scene'] !== $scene) return null;
    [$url, $params] = pf_alipay_request('alipay.user.agreement.page.sign', [
        'product_code' => 'CYCLE_PAY_AUTH', 'personal_product_code' => 'CYCLE_PAY_AUTH_P',
        'external_agreement_no' => $m['external_no'], 'sign_scene' => $scene, 'access_params' => ['channel' => 'QRCODE'],
        'period_rule_params' => ['period_type' => 'DAY', 'period' => (int)$sub['plan_days'],
            'execute_time' => gmdate('Y-m-d', strtotime($sub['current_period_end']) + 28800),
            'single_amount' => number_format((float)$sub['amount'], 2, '.', '')],
    ], $cfg, true);
    return $url . '?' . $params;
}

function pf_mandate_notify(array $post, array $cfg): array {
    pf_commerce_ensure();
    $m = Database::query('SELECT * FROM pf_mandates WHERE external_no=?', [$post['external_agreement_no'] ?? ''])[0] ?? null;
    $agreement = $post['agreement_no'] ?? '';
    $cancel = $post['notify_type'] === 'dut_user_unsign';
    if (!$m || !$agreement || $m['merchant'] !== pf_merchant($cfg) || $m['scene'] !== ($post['sign_scene'] ?? '')
        || ($post['personal_product_code'] ?? '') !== 'CYCLE_PAY_AUTH_P' || ($post['status'] ?? '') !== ($cancel ? 'UNSIGN' : 'NORMAL')
        || ($m['agreement_no'] && $agreement !== $m['agreement_no'])) return ['ok' => false, 'status' => 409, 'error' => 'agreement_mismatch'];
    Database::execute("UPDATE pf_mandates SET state=?, agreement_no=? WHERE external_no=? AND state!='cancelled' AND (agreement_no IS NULL OR agreement_no=?)",
        [$cancel ? 'cancelled' : 'active', $agreement, $m['external_no'], $agreement]);
    return ['ok' => true, 'status' => 200];
}

function pf_alipay_charger(array $sub, int $now): ?callable {
    if ($sub['channel'] !== 'alipay_rsa2' || !class_exists('PluginSystem') || !PluginSystem::is_enabled('payflow-commerce')) return null;
    $m = Database::query('SELECT * FROM pf_mandates WHERE subscription_id=?', [$sub['id']])[0] ?? null;
    if (!$m || $m['terms'] !== pf_mandate_terms($sub)) return null;
    $cfg = pf_online_channels()['alipay_rsa2'] ?? null;
    if (!$cfg || $cfg['sandbox'] || pf_merchant($cfg) !== $m['merchant']) return null;
    $no = 'RNW-' . $sub['id'] . '-' . strtotime($sub['current_period_end']);
    return static function () use ($m, $sub, $cfg, $no, $now): ?bool {
        $op = pf_gateway_op($no, 'payment');
        if ($op && $op['merchant'] !== $m['merchant']) return null;
        if ($op && $op['state'] === 'confirmed') return true;
        if (!$op) {
            if ($m['state'] !== 'active' || $m['scene'] !== getenv('OF_ALIPAY_SIGN_SCENE')
                || gmdate('Ymd', $now + 28800) !== gmdate('Ymd', strtotime($sub['current_period_end']) + 28800)) return null;
            $agreement = pf_alipay_call('alipay.user.agreement.query', ['agreement_no' => $m['agreement_no']], $cfg);
            if (($agreement['code'] ?? '') !== '10000' || ($agreement['status'] ?? '') !== 'NORMAL'
                || ($agreement['agreement_no'] ?? '') !== $m['agreement_no'] || ($agreement['external_agreement_no'] ?? '') !== $m['external_no']) return null;
            // 先占用本期唯一单号。进程中断或响应超时，后续心跳只查原单，不再发起扣款。
            if (!Database::execute("INSERT OR IGNORE INTO pf_gateway_ops(order_no, kind, merchant, state)
                SELECT ?, 'payment', merchant, 'pending' FROM pf_mandates WHERE external_no=? AND state='active'", [$no, $m['external_no']])) return null;
            $r = pf_alipay_call('alipay.trade.pay', ['product_code' => 'CYCLE_PAY_AUTH', 'subject' => 'OpenFlow 订阅续费',
                'agreement_params' => ['agreement_no' => $m['agreement_no']], 'out_trade_no' => $no,
                'total_amount' => number_format((float)$sub['amount'], 2, '.', '')], $cfg);
            if (($r['code'] ?? '') !== '10000' || ($r['out_trade_no'] ?? '') !== $no || !pf_matches_yuan($r['total_amount'] ?? null, (float)$sub['amount'])) return null;
            $trade = $r['trade_no'] ?? null;
        } else {
            $trade = pf_query_payment(['order_no' => $no] + $sub, $cfg);
        }
        if (!$trade) return null;
        Database::execute("UPDATE pf_gateway_ops SET state='confirmed', remote_id=? WHERE order_no=? AND kind='payment'", [$trade, $no]);
        return true;
    };
}
