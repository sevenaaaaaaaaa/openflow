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
    ok(is_file(DATA_DIR . '/growth/pf-conv/' . $orderNo . '.json'), '订单留痕文件已写入（幂等依据）');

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

    // ── 4. 不触发自动化 ──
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
