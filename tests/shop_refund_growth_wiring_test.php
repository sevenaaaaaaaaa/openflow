<?php
/**
 * 商店 / 报价单链路的退款回冲接线验收
 *
 *   php tests/shop_refund_growth_wiring_test.php
 *
 * 验两件事：
 *   1. 接线（静态）：成交侧把 order_id 传进成交记账、退款侧按实际退款金额调回冲；
 *   2. 行为（端到端语义）：按商店退款的口径（先部分退、再退完）账本与单数正确，
 *      以及上一版 pf-conv 留痕能被回冲（兼容窗口）。
 */

define('DATA_DIR', sys_get_temp_dir() . '/of-shopwire-' . getmypid());
@mkdir(DATA_DIR . '/growth/pf-conv', 0777, true);

require_once __DIR__ . '/../lib/GrowthSignal.php';

$pass = 0; $fail = 0;
function check(string $n, bool $ok, string $d = '') {
    global $pass, $fail;
    if ($ok) { $pass++; echo "  ✓ {$n}\n"; }
    else     { $fail++; echo "  ✗ {$n}" . ($d ? "  → {$d}" : '') . "\n"; }
}
function fn_body(string $file, string $name): string {
    $src = (string)file_get_contents($file);
    if (!preg_match('/\n[ \t]*function ' . preg_quote($name, '/') . '\(/', $src, $m, PREG_OFFSET_CAPTURE)) return '';
    $at = (int)$m[0][1];
    $open = strpos($src, '{', $at);
    if ($open === false) return '';
    $depth = 0;
    for ($i = $open, $n = strlen($src); $i < $n; $i++) {
        if ($src[$i] === '{') $depth++;
        elseif ($src[$i] === '}') { $depth--; if ($depth === 0) return substr($src, $at, $i - $at + 1); }
    }
    return '';
}

$root = dirname(__DIR__);

echo "\n── 1. 接线（静态）──\n";
$refund = fn_body($root . '/lib/ShopSystem.php', 'shop_refund_order');
check('商店退款调用 growth_signal_reversal', str_contains($refund, 'growth_signal_reversal('));
check('回冲带 order_id', (bool)preg_match("/growth_signal_reversal\(\s*\[[^\]]*'order_id'\s*=>\s*\\\$orderId/s", $refund));
check('回冲带实际退款金额', (bool)preg_match("/growth_signal_reversal\(\s*\[[^\]]*'amount'\s*=>\s*\\\$refund/s", $refund));

$paid = fn_body($root . '/lib/ShopSystem.php', 'shop_mark_paid');
check('商店成交把 order_id 传给 flow_handle(purchase)', str_contains($paid, "flow_handle('purchase'") && str_contains($paid, "'order_id'"));

$flow = (string)file_get_contents($root . '/lib/FlowSystem.php');
$convCtx = '';
$at = strpos($flow, 'growth_signal_conversion([');
if ($at !== false) {
    $end = strpos($flow, ']);', $at);
    if ($end !== false) $convCtx = substr($flow, $at, $end - $at);
}
check('成交记账 ctx 带 order_id', str_contains($convCtx, "'order_id'"));
check('成交记账 ctx 带 currency', str_contains($convCtx, "'currency'"));

$pfRefund = fn_body($root . '/lib/PayFlowCommerce.php', 'pf_order_refund');
check('PayFlow 退款成功后回冲', str_contains($pfRefund, 'pf_growth_reverse_conversion('));

echo "\n── 2. 行为：商店口径（先部分退、再退完）──\n";
growth_signal_conversion(['order_id' => 'SHOP-1', 'email' => 'shop@t.com', 'amount' => 300, 'source' => '自然搜索', 'segment' => 'VIP']);
$l0 = growth_conv_read();
check('成交记账 1 单 300', (int)$l0['total']['count'] === 1 && (float)$l0['total']['revenue'] === 300.0);

growth_signal_reversal(['order_id' => 'SHOP-1', 'amount' => 100, 'email' => 'shop@t.com', 'member_id' => 'm1']);
$l1 = growth_conv_read();
check('部分退款：金额 200、单数仍 1', (float)$l1['total']['revenue'] === 200.0 && (int)$l1['total']['count'] === 1, json_encode($l1['total']));
check('来源维度同步', (float)($l1['sources']['自然搜索']['revenue'] ?? -1) === 200.0);
check('分群维度同步', (float)($l1['segments']['VIP']['revenue'] ?? -1) === 200.0);

growth_signal_reversal(['order_id' => 'SHOP-1', 'amount' => 200, 'email' => 'shop@t.com', 'member_id' => 'm1']);
$l2 = growth_conv_read();
check('退完：金额 0、单数 0', (float)$l2['total']['revenue'] === 0.0 && (int)$l2['total']['count'] === 0, json_encode($l2['total']));
check('流水标记已回冲', (growth_txn_read('SHOP-1')['status'] ?? '') === 'reversed');

echo "\n── 3. 兼容：上一版 pf-conv 留痕也能回冲 ──\n";
file_put_contents(DATA_DIR . '/growth/pf-conv/LEGACY-1.json', json_encode([
    'order_no' => 'LEGACY-1', 'amount' => 199.0, 'source' => 'manual', 'segment' => '', 'at' => '2026-12-31 21:00:00',
], JSON_UNESCAPED_UNICODE));
// 旧版本当时已经把这单并进账本（无流水），这里模拟同样的账本状态
$ledger = growth_conv_apply(growth_conv_read(), 'manual', '', 199.0);
growth_conv_write_file(growth_conv_ledger_file(), $ledger);
$rev = growth_signal_reversal(['order_id' => 'LEGACY-1', 'amount' => 199.0, 'email' => 'legacy@t.com']);
check('旧留痕订单回冲成功（非 skipped）', ($rev['ok'] ?? false) === true && !isset($rev['skipped']), json_encode($rev));
$l3 = growth_conv_read();
check('账本被回冲（manual 归零）', (float)($l3['sources']['manual']['revenue'] ?? -1) === 0.0 && (int)($l3['sources']['manual']['count'] ?? -1) === 0, json_encode($l3['sources'] ?? []));
check('回冲后补出流水并标记已回冲', (growth_txn_read('LEGACY-1')['status'] ?? '') === 'reversed');

echo "\n";
echo $fail === 0 ? "✅ 全部通过（{$pass}）\n" : "❌ 失败 {$fail} / 通过 {$pass}\n";
@array_map('unlink', glob(DATA_DIR . '/growth/txns/*') ?: []);
@array_map('unlink', glob(DATA_DIR . '/growth/pf-conv/*') ?: []);
@array_map('unlink', glob(DATA_DIR . '/growth/*') ?: []);
@rmdir(DATA_DIR . '/growth/txns'); @rmdir(DATA_DIR . '/growth/pf-conv'); @rmdir(DATA_DIR . '/growth'); @rmdir(DATA_DIR);
exit($fail === 0 ? 0 : 1);
