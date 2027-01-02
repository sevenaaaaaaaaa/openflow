<?php
declare(strict_types=1);
/**
 * 渠道部分退款验收（支付宝 / 微信）
 *
 *   php tests/payflow_gateway_partial_refund_test.php
 *
 * 渠道层用打桩（pf_gw_refund_submit / pf_gw_refund_query / pf_online_channels），
 * 重点验状态机与记账：
 *   1. 提交即确认 → 只退钱、保留权益、财务按实际金额回冲
 *   2. 渠道处理中 → 只占额度不记账；查单确认后补记
 *   3. 超额（含未确认占用）被拒
 *   4. 渠道异常（40004）→ 转人工复核，权益保留、不记账
 *   5. 累计退满 → 自动转全额退款（撤权）
 *   6. 同一请求重复确认 → 幂等，不重复记账
 *   7. 微信渠道金额校验；非已支付 / 外部收银台订单被拒
 *
 * 注意：pf_entitlements 按邮箱一行（不是按订单），所以每张订单用独立邮箱，
 * 否则「撤权」断言会落到别人的权益行上。
 */

$tmpData = sys_get_temp_dir() . '/of-gw-partial-' . bin2hex(random_bytes(4));
foreach (['growth', 'growth/txns', 'shop', 'mail', 'userloop', 'courses', 'cache'] as $d) {
    @mkdir($tmpData . '/' . $d, 0755, true);
}
define('DATA_DIR', $tmpData);
define('SITE_ROOT', dirname(__DIR__));
$_SERVER['HTTP_HOST'] = 'example.test';
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';

require_once dirname(__DIR__) . '/admin/config.php';
restore_exception_handler();
Database::reset();
Database::migrate();
require_once dirname(__DIR__) . '/lib/PayFlowCommerce.php';

// ── 渠道层打桩（必须早于 PayFlowSettlement）──
$GLOBALS['GW'] = ['submit' => null, 'query' => null, 'calls' => []];
if (!function_exists('pf_online_channels')) {
    function pf_online_channels(): array {
        return [
            'alipay_rsa2' => ['app_id' => 'app1', 'mch_id' => '',  'sandbox' => false],
            'wechat_v3'   => ['app_id' => 'wx1',  'mch_id' => 'm1', 'sandbox' => false],
        ];
    }
}
if (!function_exists('pf_gw_refund_submit')) {
    function pf_gw_refund_submit(array $order, array $cfg, array $req): array {
        $GLOBALS['GW']['calls'][] = ['submit', (string)$order['order_no'], (string)$req['id'], (float)$req['amount']];
        return is_callable($GLOBALS['GW']['submit']) ? ($GLOBALS['GW']['submit'])($order, $cfg, $req) : [];
    }
}
if (!function_exists('pf_gw_refund_query')) {
    function pf_gw_refund_query(array $order, array $cfg, array $req): array {
        $GLOBALS['GW']['calls'][] = ['query', (string)$order['order_no'], (string)$req['id'], (float)$req['amount']];
        return is_callable($GLOBALS['GW']['query']) ? ($GLOBALS['GW']['query'])($order, $cfg, $req) : [];
    }
}
require_once dirname(__DIR__) . '/lib/PayFlowSettlement.php';

$pass = 0;
$fail = 0;
function ok(bool $cond, string $label): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  [PASS] {$label}\n"; }
    else       { $fail++; echo "  [FAIL] {$label}\n"; }
}

/** 建一张「渠道已收款」的订单，返回 [订单号, 买家邮箱] */
function gw_order(string $sku, float $amount, string $channel, string $tradeNo): array {
    $email = $sku . '@example.test';
    $r = pf_order_create(['email' => $email, 'product_slug' => $sku, 'amount' => $amount, 'channel' => $channel]);
    $no = (string)($r['order']['order_no'] ?? '');
    pf_order_mark_paid($no);
    Database::execute(
        "INSERT OR REPLACE INTO pf_gateway_ops(order_no, kind, merchant, state, remote_id, reason, checked_at) VALUES (?,?,?,?,?,?,?)",
        [$no, 'payment', pf_merchant(pf_online_channels()[$channel]), 'confirmed', $tradeNo, '', time()]
    );
    return [$no, $email];
}
function order_row(string $no): array { return Database::query('SELECT * FROM pf_orders WHERE order_no=?', [$no])[0] ?? []; }
function ent_row(string $email, string $no): array { return Database::query('SELECT * FROM pf_order_entitlements WHERE email=? AND order_no=?', [$email, $no])[0] ?? []; }

echo "=== 渠道部分退款（支付宝 / 微信）===\n";

$ali = pf_online_channels()['alipay_rsa2'];

try {
    // ── 1. 支付宝：提交即确认 ──
    [$no1, $em1] = gw_order('gw-1', 300.0, 'alipay_rsa2', 'TRADE-1');
    $GLOBALS['GW']['submit'] = static fn(array $o, array $c, array $q): array => [
        'code' => '10000', 'out_trade_no' => $o['order_no'], 'trade_no' => 'TRADE-1',
        'refund_fee' => number_format((float)$q['amount'], 2, '.', ''), 'fund_change' => 'Y',
    ];
    $r1 = pf_request_partial_refund($no1, '测试部分退款', 100.0);
    ok(!empty($r1['ok']), '支付宝部分退款提交并确认');
    $o1 = order_row($no1);
    ok((string)($o1['status'] ?? '') === 'paid' && abs((float)($o1['refund_amount'] ?? 0) - 100.0) < 0.01, '订单仍为已支付、累计已退 100');
    ok((int)(ent_row($em1, $no1)['active'] ?? 0) === 1, '部分退款保留权益');
    ok((growth_txn_read($no1)['status'] ?? '') === 'partially_reversed', '成交流水标记部分回冲');
    $gw1 = pf_gateway_refund_list($no1);
    ok(count($gw1) === 1 && (string)($gw1[0]['state'] ?? '') === 'confirmed', '渠道退款请求标记 confirmed');

    // ── 2. 处理中：只占额度不记账 ──
    [$no2, $em2] = gw_order('gw-2', 300.0, 'alipay_rsa2', 'TRADE-2');
    $ledgerBefore = growth_conv_read();
    $GLOBALS['GW']['submit'] = static fn(array $o, array $c, array $q): array => [
        'code' => '10000', 'out_trade_no' => $o['order_no'], 'trade_no' => 'TRADE-2',
        'refund_fee' => number_format((float)$q['amount'], 2, '.', ''), 'fund_change' => 'N',
    ];
    $r2 = pf_request_partial_refund($no2, '处理中', 50.0);
    ok(!empty($r2['processing']) && empty($r2['ok']), '渠道未确认时返回处理中');
    ok(abs((float)(order_row($no2)['refund_amount'] ?? -1)) < 0.01, '未确认不记账（refund_amount 仍为 0）');
    ok((int)(ent_row($em2, $no2)['active'] ?? 0) === 1, '未确认不动权益');
    ok((string)(pf_gateway_refund_list($no2)[0]['state'] ?? '') === 'processing', '渠道退款请求标记 processing');
    ok(abs((float)pf_gateway_refund_pending_amount($no2) - 50.0) < 0.01, '未确认金额占用额度 50');

    // ── 3. 超额（含未确认占用）被拒 ──
    $GLOBALS['GW']['submit'] = static fn(): array => ['code' => '10000'];
    $r3 = pf_request_partial_refund($no2, '超额', 300.0);
    ok(empty($r3['ok']) && str_contains((string)($r3['error'] ?? ''), '超过可退金额'), '超过可退金额（300 - 占用 50）被拒');

    // ── 4. 查单确认后补记 ──
    $GLOBALS['GW']['query'] = static fn(array $o, array $c, array $q): array => [
        'code' => '10000', 'out_trade_no' => $o['order_no'], 'trade_no' => 'TRADE-2',
        'refund_amount' => number_format((float)$q['amount'], 2, '.', ''),
        'refund_status' => 'REFUND_SUCCESS', 'out_request_no' => $q['id'],
    ];
    $req2 = pf_gateway_refund_list($no2)[0];
    $r4 = pf_check_partial_refund(order_row($no2), $ali, $req2, false);
    ok(!empty($r4['ok']), '查单确认成功');
    ok(abs((float)(order_row($no2)['refund_amount'] ?? 0) - 50.0) < 0.01, '确认后累计已退 50');
    ok((growth_txn_read($no2)['status'] ?? '') === 'partially_reversed', '确认后成交流水部分回冲');
    $ledgerAfter = growth_conv_read();
    ok((int)$ledgerAfter['total']['count'] === (int)$ledgerBefore['total']['count'], '确认不改变成交单数（部分退款）');
    ok(abs((float)$ledgerAfter['total']['revenue'] - ((float)$ledgerBefore['total']['revenue'] - 50.0)) < 0.01, '确认后账本金额减 50');

    // ── 5. 重复确认幂等 ──
    $r5 = pf_check_partial_refund(order_row($no2), $ali, pf_gateway_refund_list($no2)[0], false);
    ok(!empty($r5['ok']) && !empty($r5['deduped']), '同一请求重复确认被幂等拦截');
    ok(abs((float)(order_row($no2)['refund_amount'] ?? 0) - 50.0) < 0.01, '重复确认不重复记账');

    // ── 6. 渠道异常 → 转人工复核 ──
    [$no3, $em3] = gw_order('gw-3', 200.0, 'alipay_rsa2', 'TRADE-3');
    $GLOBALS['GW']['submit'] = static fn(): array => ['code' => '40004'];
    $r6 = pf_request_partial_refund($no3, '异常', 50.0);
    ok(empty($r6['ok']) && str_contains((string)($r6['error'] ?? ''), '异常'), '渠道返回 40004 → 提示人工核账');
    ok((string)(pf_gateway_refund_list($no3)[0]['state'] ?? '') === 'review', '渠道退款请求标记 review');
    ok((int)(ent_row($em3, $no3)['active'] ?? 0) === 1, '复核期间权益保留');
    ok(abs((float)(order_row($no3)['refund_amount'] ?? -1)) < 0.01, '复核期间不记账');

    // ── 7. 累计退满 → 全额退款（撤权）──
    $GLOBALS['GW']['submit'] = static fn(array $o, array $c, array $q): array => [
        'code' => '10000', 'out_trade_no' => $o['order_no'], 'trade_no' => 'TRADE-1',
        'refund_fee' => number_format((float)$q['amount'], 2, '.', ''), 'fund_change' => 'Y',
    ];
    $r7 = pf_request_partial_refund($no1, '退完剩余', 200.0);
    ok(!empty($r7['ok']), '退完剩余金额成功');
    ok((string)(order_row($no1)['status'] ?? '') === 'refunded', '订单转已退款');
    ok((int)(ent_row($em1, $no1)['active'] ?? 1) === 0, '退满才撤权');
    ok((growth_txn_read($no1)['status'] ?? '') === 'reversed', '成交流水标记已全额回冲');

    // ── 8. 微信渠道：金额与退款号校验 ──
    [$no4, $em4] = gw_order('gw-4', 120.0, 'wechat_v3', 'WX-TRADE-1');
    $GLOBALS['GW']['submit'] = static fn(array $o, array $c, array $q): array => [
        'out_trade_no' => $o['order_no'], 'out_refund_no' => $q['id'], 'transaction_id' => 'WX-TRADE-1',
        'amount' => ['total' => 12000, 'refund' => (int)round((float)$q['amount'] * 100), 'currency' => 'CNY'],
        'refund_id' => 'WX-REFUND-1', 'status' => 'SUCCESS',
    ];
    $r8 = pf_request_partial_refund($no4, '微信部分退款', 40.0);
    ok(!empty($r8['ok']), '微信部分退款提交并确认');
    ok(abs((float)(order_row($no4)['refund_amount'] ?? 0) - 40.0) < 0.01, '微信部分退款累计已退 40');
    ok((int)(ent_row($em4, $no4)['active'] ?? 0) === 1, '微信部分退款保留权益');

    // 微信金额被篡改 → 不确认
    [$no5, $em5] = gw_order('gw-5', 120.0, 'wechat_v3', 'WX-TRADE-2');
    $GLOBALS['GW']['submit'] = static fn(array $o, array $c, array $q): array => [
        'out_trade_no' => $o['order_no'], 'out_refund_no' => $q['id'], 'transaction_id' => 'WX-TRADE-2',
        'amount' => ['total' => 12000, 'refund' => 999999, 'currency' => 'CNY'],
        'refund_id' => 'WX-REFUND-2', 'status' => 'SUCCESS',
    ];
    $r9 = pf_request_partial_refund($no5, '金额不符', 40.0);
    ok(!empty($r9['processing']), '微信退款金额与请求不符 → 不确认');
    ok(abs((float)(order_row($no5)['refund_amount'] ?? -1)) < 0.01, '金额不符不记账');

    // ── 9. 非已支付 / 外部收银台被拒 ──
    $pending = (string)(pf_order_create(['email' => 'gw-6@example.test', 'product_slug' => 'gw-6', 'amount' => 60.0, 'channel' => 'alipay_rsa2'])['order']['order_no'] ?? '');
    $r10 = pf_request_partial_refund($pending, '未支付', 10.0);
    ok(empty($r10['ok']) && str_contains((string)($r10['error'] ?? ''), '已支付'), '未支付订单被拒');

    [$no7, $em7] = gw_order('gw-7', 90.0, 'alipay_rsa2', 'TRADE-7');
    Database::execute(
        "INSERT OR REPLACE INTO pf_gateway_ops(order_no, kind, merchant, state, remote_id, reason, checked_at) VALUES (?,?,?,?,?,?,?)",
        [$no7, 'external', pf_merchant($ali), 'confirmed', 'EXT-1', '', time()]
    );
    $r11 = pf_request_partial_refund($no7, '外部收银台', 10.0);
    ok(empty($r11['ok']) && str_contains((string)($r11['error'] ?? ''), '外部'), '外部收银台订单被拒');
} finally {
    $rm = static function (string $d) use (&$rm): void {
        if (!is_dir($d)) return;
        foreach (scandir($d) ?: [] as $f) {
            if ($f === '.' || $f === '..') continue;
            $p = $d . '/' . $f;
            is_dir($p) ? $rm($p) : @unlink($p);
        }
        @rmdir($d);
    };
    $rm($tmpData);
}

echo "\n结果：{$pass} 通过，{$fail} 失败\n";
exit($fail > 0 ? 1 : 0);
