<?php
declare(strict_types=1);
/**
 * 一期 16 契约：PayFlow 成交进 CDP LTV 与「成交真相账本」
 *   1. 真实订单支付成功 → 账本计数/金额 +1、CDP LTV 增加、成交信号 props 写入
 *   2. 幂等：重复调用 / 重复标记已支付都不重复记账
 *   3. demo 订单（DEMO- 前缀）不记账
 *   4. 不触发自动化：PayFlow 链路里不得出现 flow_handle('purchase')
 */

$tmpData = sys_get_temp_dir() . '/of_pf_growth_' . bin2hex(random_bytes(4));
foreach (['growth', 'growth/pf-conv', 'cdp', 'cache', 'shop', 'mail', 'userloop', 'courses'] as $d) {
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
require_once dirname(__DIR__) . '/lib/GrowthSignal.php';

$pass = 0;
$fail = 0;
function ok(bool $cond, string $label): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  [PASS] {$label}\n"; }
    else       { $fail++; echo "  [FAIL] {$label}\n"; }
}

echo "=== 一期 16：PayFlow 成交进 CDP LTV 与成交真相账本 ===\n";

$tag   = substr(bin2hex(random_bytes(4)), 0, 6);
$email = "pf_growth_{$tag}@example.test";

try {
    // ── 1. 真实订单 → 账本 + LTV ──
    $cust = cdp_get_or_create('uid_' . $tag, '', $email);
    $cid  = (string)($cust['id'] ?? '');
    ok($cid !== '', '准备 CDP 客户');

    $created = pf_order_create([
        'email'        => $email,
        'product_slug' => 'growth-ledger-' . $tag,
        'amount'       => 199.0,
        'channel'      => 'manual',
    ]);
    $orderNo = (string)($created['order']['order_no'] ?? '');
    ok(!empty($created['ok']) && $orderNo !== '', '创建 PayFlow 订单');

    $paid = pf_order_mark_paid($orderNo);
    ok(!empty($paid['ok']), '订单标记已支付并履约');

    $ledger = growth_conv_read();
    ok((int)($ledger['total']['count'] ?? 0) === 1, '账本成交次数 = 1');
    ok(abs((float)($ledger['total']['revenue'] ?? 0) - 199.0) < 0.01, '账本成交金额 = 199.00');
    ok(isset($ledger['sources']['manual']), '账本按来源聚合（manual）');

    $after = cdp_get_by_id($cid);
    ok(abs((float)($after['lifetime_value'] ?? 0) - 199.0) < 0.01, 'CDP LTV 增加 199.00');
    $props = json_decode((string)($after['props'] ?? '{}'), true) ?: [];
    ok((int)($props['won_count'] ?? 0) === 1, '成交信号 props.won_count = 1');
    $txn = growth_txn_read($orderNo);
    ok(is_array($txn) && ($txn['status'] ?? '') === 'counted', '成交流水已写入（幂等与回冲依据）');

    // ── 2. 幂等 ──
    $orderRow = Database::query('SELECT * FROM pf_orders WHERE order_no = ?', [$orderNo])[0] ?? [];
    $again = pf_growth_record_conversion($orderRow);
    ok(!empty($again['ok']) && !empty($again['deduped']), '重复调用直接跳过（deduped）');
    $ledger2 = growth_conv_read();
    ok((int)($ledger2['total']['count'] ?? 0) === 1, '重复调用后账本仍是 1 次');
    ok(abs((float)(cdp_get_by_id($cid)['lifetime_value'] ?? 0) - 199.0) < 0.01, '重复调用后 LTV 不变');

    $paidAgain = pf_order_mark_paid($orderNo);
    ok(!empty($paidAgain['ok']) && !empty($paidAgain['deduped']), '重复标记已支付被数据库幂等拦截');
    ok((int)(growth_conv_read()['total']['count'] ?? 0) === 1, '重复支付后账本仍是 1 次');

    // ── 3. demo 订单不记账 ──
    $demoNo = 'DEMO-' . strtoupper($tag);
    $demo = pf_order_create([
        'order_no'    => $demoNo,
        'email'       => $email,
        'product_slug' => 'growth-ledger-demo-' . $tag,
        'amount'      => 88.0,
        'channel'     => 'manual',
    ]);
    ok(!empty($demo['ok']), '创建 demo 订单');
    pf_order_mark_paid($demoNo);
    ok((int)(growth_conv_read()['total']['count'] ?? 0) === 1, 'demo 订单不进账本');
    ok(abs((float)(cdp_get_by_id($cid)['lifetime_value'] ?? 0) - 199.0) < 0.01, 'demo 订单不加 LTV');

    // ── 4. 退款回冲（财务真实）──
    $refund = pf_order_refund($orderNo, '测试退款');
    ok(!empty($refund['ok']), '订单退款成功');
    $lr = growth_conv_read();
    ok((int)($lr['total']['count'] ?? -1) === 0 && abs((float)($lr['total']['revenue'] ?? -1)) < 0.01, '退款后账本归零');
    ok(abs((float)(cdp_get_by_id($cid)['lifetime_value'] ?? -1)) < 0.01, '退款后 LTV 归零');
    ok((growth_txn_read($orderNo)['status'] ?? '') === 'reversed', '成交流水标记为已回冲');
    $refund2 = pf_order_refund($orderNo, '重复退款');
    ok(!empty($refund2['ok']) && !empty($refund2['deduped']), '重复退款被状态机幂等拦截');
    ok((int)(growth_conv_read()['total']['count'] ?? -1) === 0, '重复退款不重复回冲');

    // ── 5. LTV 不允许为负 ──
    $no2 = (string)(pf_order_create([
        'email'        => $email,
        'product_slug' => 'growth-clamp-' . $tag,
        'amount'       => 100.0,
        'channel'      => 'manual',
    ])['order']['order_no'] ?? '');
    ok($no2 !== '', '创建第二张订单');
    pf_order_mark_paid($no2);
    // 人为把画像 LTV 改小，制造数据不一致（账本记 100，画像只有 30）
    Database::execute("UPDATE cdp_customers SET lifetime_value = 30 WHERE id = ?", [$cid]);
    pf_order_refund($no2, '夹紧测试');
    ok(abs((float)(cdp_get_by_id($cid)['lifetime_value'] ?? -1)) < 0.01, 'LTV 被夹到 0，不出现负数');

    // ── 6. 部分退款：保留权益、佣金按比例、财务按实际金额 ──
    $no3 = (string)(pf_order_create([
        'email'        => $email,
        'product_slug' => 'growth-partial-' . $tag,
        'amount'       => 300.0,
        'channel'      => 'manual',
        'ref_code'     => 'P18PARTNER',
    ])['order']['order_no'] ?? '');
    ok($no3 !== '', '创建第三张订单（带推荐码，验证佣金按比例回扣）');
    pf_order_mark_paid($no3);
    $commBefore = Database::query("SELECT * FROM pf_commissions WHERE order_no = ?", [$no3])[0] ?? [];
    $p1 = pf_order_refund($no3, '部分退款', 100.0);
    ok(!empty($p1['ok']) && !empty($p1['partial']) && abs((float)$p1['amount'] - 100.0) < 0.01, '部分退款成功（100/300）');
    $rowP = Database::query('SELECT * FROM pf_orders WHERE order_no = ?', [$no3])[0] ?? [];
    ok((string)($rowP['status'] ?? '') === 'paid' && abs((float)($rowP['refund_amount'] ?? 0) - 100.0) < 0.01, '订单仍为已支付、累计已退 100');
    $entP = Database::query('SELECT * FROM pf_order_entitlements WHERE email = ? AND order_no = ?', [$email, $no3])[0] ?? [];
    ok((int)($entP['active'] ?? 0) === 1, '部分退款保留权益（订单级）');
    ok(!empty(pf_entitlement_get($email)['active']), '邮箱级汇总仍为有效（还有其它有效订单）');
    $commAfter = Database::query("SELECT * FROM pf_commissions WHERE order_no = ?", [$no3])[0] ?? [];
    ok((float)($commAfter['commission_amount'] ?? -1) < (float)($commBefore['commission_amount'] ?? 0), '佣金按比例回扣');
    $lp = growth_conv_read();
    ok((int)$lp['total']['count'] === 1 && abs((float)$lp['total']['revenue'] - 200.0) < 0.01, '账本：金额 200、单数不变');
    ok((growth_txn_read($no3)['status'] ?? '') === 'partially_reversed', '流水标记部分回冲');

    $p2 = pf_order_refund($no3, '退完剩余', 999.0);
    ok(!empty($p2['ok']) && empty($p2['partial']), '退完剩余自动转为全额退款');
    $rowP2 = Database::query('SELECT * FROM pf_orders WHERE order_no = ?', [$no3])[0] ?? [];
    ok((string)($rowP2['status'] ?? '') === 'refunded' && abs((float)($rowP2['refund_amount'] ?? 0) - 300.0) < 0.01, '订单转已退款、累计已退 300');
    $entP2 = Database::query('SELECT * FROM pf_order_entitlements WHERE email = ? AND order_no = ?', [$email, $no3])[0] ?? [];
    ok((int)($entP2['active'] ?? 1) === 0, '退完才撤权（订单级）');
    ok((int)growth_conv_read()['total']['count'] === 0, '退完后账本单数归零');

    // ── 7. 拒付（chargeback）：撤权 + 按剩余金额回冲 + 幂等 ──
    $no4 = (string)(pf_order_create([
        'email'        => $email,
        'product_slug' => 'growth-chargeback-' . $tag,
        'amount'       => 150.0,
        'channel'      => 'manual',
    ])['order']['order_no'] ?? '');
    pf_order_mark_paid($no4);
    $cb = pf_order_chargeback($no4, '渠道拒付');
    ok(!empty($cb['ok']) && ($cb['status'] ?? '') === 'chargeback', '拒付登记成功');
    $rowCb = Database::query('SELECT * FROM pf_orders WHERE order_no = ?', [$no4])[0] ?? [];
    ok((string)($rowCb['status'] ?? '') === 'chargeback' && (string)($rowCb['chargeback_at'] ?? '') !== '', '订单转 chargeback 并留时间');
    $entCb = Database::query('SELECT * FROM pf_order_entitlements WHERE email = ? AND order_no = ?', [$email, $no4])[0] ?? [];
    ok((int)($entCb['active'] ?? 1) === 0, '拒付撤销权益（订单级）');
    ok((int)growth_conv_read()['total']['count'] === 0, '拒付后账本回冲');
    $cb2 = pf_order_chargeback($no4, '重复拒付');
    ok(!empty($cb2['ok']) && !empty($cb2['deduped']), '重复拒付幂等');

    // 渠道订单：部分退款 / 拒付必须带凭证号
    $no5 = (string)(pf_order_create([
        'email'        => $email,
        'product_slug' => 'growth-gateway-' . $tag,
        'amount'       => 80.0,
        'channel'      => 'alipay_rsa2',
    ])['order']['order_no'] ?? '');
    pf_order_mark_paid($no5);
    $badPartial = pf_order_refund($no5, '部分', 10.0, '');
    ok(empty($badPartial['ok']) && str_contains((string)($badPartial['error'] ?? ''), '凭证'), '渠道订单部分退款缺凭证被拒');
    $badCb = pf_order_chargeback($no5, '争议', '');
    ok(empty($badCb['ok']) && str_contains((string)($badCb['error'] ?? ''), '编号'), '渠道订单拒付缺编号被拒');
    $okCb = pf_order_chargeback($no5, '争议', 'DISPUTE-' . $tag);
    ok(!empty($okCb['ok']), '带争议编号可登记拒付');

    // ── 8. 不触发自动化 ──
    $src = (string)file_get_contents(SITE_ROOT . '/lib/PayFlowCommerce.php');
    ok(preg_match('/flow_handle\(\s*[\'"]purchase[\'"]\s*,/', $src) !== 1, 'PayFlow 链路不调用 flow_handle(purchase)（不触发自动化）');
    ok(str_contains($src, 'pf_growth_record_conversion'), '履约链路已挂成交反哺');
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
