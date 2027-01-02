<?php
/**
 * 退款回冲验收：经营要看真实财务状态
 *
 *   php tests/growth_refund_reversal_test.php
 *
 * 重点验：
 *   1. 全额退款回冲账本 + LTV + props，幂等；
 *   2. 部分退款只减金额、成交次数等全额退完才减；
 *   3. 从未记账的订单退款不凭空虚减；
 *   4. 0 元订单、退款后不出现负数；
 *   5. 多币种各自成账，不与人民币混加；
 *   6. LTV 不允许为负（夹到 0）。
 */

define('DATA_DIR', sys_get_temp_dir() . '/of-grev-test-' . getmypid());
@mkdir(DATA_DIR . '/growth', 0777, true);

// ── 桩：cdp_* 记录调用 ──
$GLOBALS['CDP'] = ['ltv' => [], 'props' => [], 'tags' => [], 'store' => []];
$GLOBALS['DB_EXEC'] = [];

function cdp_find(string $email, string $memberId = '', string $uid = ''): ?array {
    return $GLOBALS['CDP']['store'][$email] ?? null;
}
function cdp_get_by_id(string $id): ?array {
    foreach ($GLOBALS['CDP']['store'] as $c) if ($c['id'] === $id) return $c;
    return null;
}
function cdp_add_ltv(string $id, float $amount): void {
    $GLOBALS['CDP']['ltv'][$id] = ($GLOBALS['CDP']['ltv'][$id] ?? 0) + $amount;
    foreach ($GLOBALS['CDP']['store'] as &$c) if ($c['id'] === $id) $c['lifetime_value'] = $GLOBALS['CDP']['ltv'][$id];
    unset($c);
}
function cdp_set_prop(string $id, string $key, $value): void {
    $GLOBALS['CDP']['props'][$id][$key] = $value;
    foreach ($GLOBALS['CDP']['store'] as &$c) if ($c['id'] === $id) {
        $p = json_decode($c['props'] ?? '{}', true) ?: []; $p[$key] = $value;
        $c['props'] = json_encode($p, JSON_UNESCAPED_UNICODE);
    }
    unset($c);
}
function cdp_add_tag(string $id, string $tag): void { $GLOBALS['CDP']['tags'][$id][] = $tag; }
function cdp_remove_tag(string $id, string $tag): void {
    $GLOBALS['CDP']['tags'][$id] = array_values(array_filter($GLOBALS['CDP']['tags'][$id] ?? [], fn($t) => (string)$t !== $tag));
}

// 注意：这里不桩 Database —— GrowthMemory 会加载真实 lib/Database.php，重复声明会致命。
// LTV 夹紧（不允许为负）由带真实数据库的 PayFlow 契约覆盖。

require_once __DIR__ . '/../lib/GrowthSignal.php';

$pass = 0; $fail = 0;
function check(string $n, bool $ok, string $d = '') {
    global $pass, $fail;
    if ($ok) { $pass++; echo "  ✓ {$n}\n"; }
    else     { $fail++; echo "  ✗ {$n}" . ($d ? "  → {$d}" : '') . "\n"; }
}

$GLOBALS['CDP']['store']['buyer@t.com'] = ['id' => 'c1', 'email' => 'buyer@t.com', 'channel' => '公众号', 'props' => '{}', 'lifetime_value' => 0];

echo "\n── 1. 成交记账 + 全额退款回冲 ──\n";
$r = growth_signal_conversion(['order_id' => 'ORD-1', 'email' => 'buyer@t.com', 'amount' => 200, 'source' => '广告', 'segment' => '新客']);
check('成交记账 ok', ($r['ok'] ?? false) === true, json_encode($r));
check('账本 1 单 200', (int)growth_conv_read()['total']['count'] === 1 && (float)growth_conv_read()['total']['revenue'] === 200.0);
check('LTV = 200', ($GLOBALS['CDP']['ltv']['c1'] ?? 0) === 200.0);
$txn = growth_txn_read('ORD-1');
check('成交流水 status=counted', ($txn['status'] ?? '') === 'counted');

$rev = growth_signal_reversal(['order_id' => 'ORD-1']);
check('退款回冲 ok 且 full', ($rev['ok'] ?? false) === true && !empty($rev['full']), json_encode($rev));
$l = growth_conv_read();
check('账本归零', (int)$l['total']['count'] === 0 && (float)$l['total']['revenue'] === 0.0, json_encode($l['total']));
check('来源维度归零', (float)($l['sources']['广告']['revenue'] ?? -1) === 0.0 && (int)($l['sources']['广告']['count'] ?? -1) === 0);
check('LTV 归零', ($GLOBALS['CDP']['ltv']['c1'] ?? -1) === 0.0);
check('props won_count=0 / won_value_total=0', (int)($GLOBALS['CDP']['props']['c1']['won_count'] ?? -1) === 0 && (float)($GLOBALS['CDP']['props']['c1']['won_value_total'] ?? -1) === 0.0);
check('流水 status=reversed', (growth_txn_read('ORD-1')['status'] ?? '') === 'reversed');

$rev2 = growth_signal_reversal(['order_id' => 'ORD-1']);
check('重复退款幂等（deduped）', ($rev2['ok'] ?? false) === true && !empty($rev2['deduped']), json_encode($rev2));
check('重复退款后账本仍为 0', (int)growth_conv_read()['total']['count'] === 0);

echo "\n── 2. 部分退款：只减金额，全额退完才减单数 ──\n";
growth_signal_conversion(['order_id' => 'ORD-2', 'email' => 'buyer@t.com', 'amount' => 300, 'source' => '广告', 'segment' => '新客']);
$p1 = growth_signal_reversal(['order_id' => 'ORD-2', 'amount' => 100]);
check('部分退款 ok 且未全额', ($p1['ok'] ?? false) === true && empty($p1['full']));
$l2 = growth_conv_read();
check('金额减到 200、单数仍为 1', (float)$l2['total']['revenue'] === 200.0 && (int)$l2['total']['count'] === 1, json_encode($l2['total']));
check('流水 status=partially_reversed', (growth_txn_read('ORD-2')['status'] ?? '') === 'partially_reversed');
$p2 = growth_signal_reversal(['order_id' => 'ORD-2', 'amount' => 999]);
check('第二次退款被夹到剩余金额并全额结清', ($p2['ok'] ?? false) === true && !empty($p2['full']) && (float)$p2['amount'] === 200.0, json_encode($p2));
$l3 = growth_conv_read();
check('结清后金额 0、单数 0', (float)$l3['total']['revenue'] === 0.0 && (int)$l3['total']['count'] === 0, json_encode($l3['total']));
$p3 = growth_signal_reversal(['order_id' => 'ORD-2', 'amount' => 50]);
check('结清后再退被幂等拦截', !empty($p3['deduped']));

echo "\n── 3. 从未记账的订单退款：不凭空虚减 ──\n";
$before = growth_conv_read();
$skip = growth_signal_reversal(['order_id' => 'ORD-NEVER', 'amount' => 500]);
check('返回 skipped=no_record', ($skip['ok'] ?? false) === true && ($skip['skipped'] ?? '') === 'no_record', json_encode($skip));
check('账本未被改动', json_encode(growth_conv_read()['total']) === json_encode($before['total']));

echo "\n── 4. 0 元订单 ──\n";
growth_signal_conversion(['order_id' => 'ORD-0', 'email' => 'buyer@t.com', 'amount' => 0, 'source' => '赠品', 'segment' => '']);
$l4 = growth_conv_read();
check('0 元订单计 1 单、金额 0', (int)$l4['total']['count'] === 1 && (float)$l4['total']['revenue'] === 0.0);
growth_signal_reversal(['order_id' => 'ORD-0']);
check('退款后单数归零', (int)growth_conv_read()['total']['count'] === 0);

echo "\n── 5. 多币种：各自成账，不与人民币混加 ──\n";
$ltvBefore = $GLOBALS['CDP']['ltv']['c1'] ?? 0;
$u = growth_signal_conversion(['order_id' => 'ORD-USD', 'email' => 'buyer@t.com', 'amount' => 50, 'currency' => 'USD', 'source' => '海外', 'segment' => '']);
check('USD 成交 ok', ($u['ok'] ?? false) === true && ($u['currency'] ?? '') === 'USD');
check('人民币账本不受影响', (int)growth_conv_read()['total']['count'] === 0);
check('LTV 不加美元', ($GLOBALS['CDP']['ltv']['c1'] ?? 0) === $ltvBefore);
$usd = growth_conv_read_file(growth_ledger_file_for('USD'));
check('美元账本 1 单 50', (int)$usd['total']['count'] === 1 && (float)$usd['total']['revenue'] === 50.0);
check('props 记 won_value_total_USD=50', (float)($GLOBALS['CDP']['props']['c1']['won_value_total_USD'] ?? -1) === 50.0);
growth_signal_reversal(['order_id' => 'ORD-USD']);
$usd2 = growth_conv_read_file(growth_ledger_file_for('USD'));
check('美元退款回冲归零', (int)$usd2['total']['count'] === 0 && (float)$usd2['total']['revenue'] === 0.0);
check('props 美元金额归零', (float)($GLOBALS['CDP']['props']['c1']['won_value_total_USD'] ?? -1) === 0.0);
$truth = growth_conversion_truth();
check('truth 暴露 by_currency（CNY + USD）', isset($truth['by_currency']['CNY']) && isset($truth['by_currency']['USD']), json_encode(array_keys($truth['by_currency'] ?? [])));

echo "\n── 6. 数据不一致时回冲不抛异常 ──\n";
growth_signal_conversion(['order_id' => 'ORD-3', 'email' => 'buyer@t.com', 'amount' => 100, 'source' => '广告', 'segment' => '']);
// 人为制造不一致：账本记了 100，画像 LTV 只有 30
$GLOBALS['CDP']['ltv']['c1'] = 30;
foreach ($GLOBALS['CDP']['store'] as &$c) if ($c['id'] === 'c1') $c['lifetime_value'] = 30;
unset($c);
$rev3 = growth_signal_reversal(['order_id' => 'ORD-3']);
check('回冲仍返回 ok（不冒泡）', ($rev3['ok'] ?? false) === true, json_encode($rev3));
check('账本仍被正确回冲', (int)growth_conv_read()['total']['count'] === 0);

echo "\n── 7. 纯函数：回冲不会把账本减成负数 ──\n";
$L = growth_conv_apply(growth_conv_blank(), '广告', '新客', 100);
$L = growth_conv_revert($L, '广告', '新客', 500, true);
check('超额回冲金额夹到 0', (float)$L['total']['revenue'] === 0.0 && (int)$L['total']['count'] === 0);
$L2 = growth_conv_revert(growth_conv_blank(), '不存在的来源', '不存在的分群', 100, true);
check('没记过的维度不会被凭空虚减', !isset($L2['sources']['不存在的来源']) && (int)$L2['total']['count'] === 0);

echo "\n── 8. 标签精确回冲 ──\n";
growth_signal_conversion(['order_id' => 'TAG-1', 'email' => 'buyer@t.com', 'amount' => 10, 'source' => '小红书', 'segment' => 'VIP']);
growth_signal_conversion(['order_id' => 'TAG-2', 'email' => 'buyer@t.com', 'amount' => 20, 'source' => '小红书', 'segment' => 'VIP']);
check('打了来源与分群标签', in_array('成交来源:小红书', $GLOBALS['CDP']['tags']['c1'] ?? [], true) && in_array('成交分群:VIP', $GLOBALS['CDP']['tags']['c1'] ?? [], true));
growth_signal_reversal(['order_id' => 'TAG-1']);
check('退一笔后标签仍在（该来源还有另一笔成交）', in_array('成交来源:小红书', $GLOBALS['CDP']['tags']['c1'] ?? [], true));
growth_signal_reversal(['order_id' => 'TAG-2']);
check('该来源成交归零 → 摘掉来源标签', !in_array('成交来源:小红书', $GLOBALS['CDP']['tags']['c1'] ?? [], true));
check('该分群成交归零 → 摘掉分群标签', !in_array('成交分群:VIP', $GLOBALS['CDP']['tags']['c1'] ?? [], true));

echo "\n";
echo $fail === 0 ? "✅ 全部通过（{$pass}）\n" : "❌ 失败 {$fail} / 通过 {$pass}\n";
@array_map('unlink', glob(DATA_DIR . '/growth/txns/*') ?: []);
@array_map('unlink', glob(DATA_DIR . '/growth/*') ?: []);
@rmdir(DATA_DIR . '/growth/txns'); @rmdir(DATA_DIR . '/growth'); @rmdir(DATA_DIR);
exit($fail === 0 ? 0 : 1);
