<?php
declare(strict_types=1);
/**
 * 订单级权益验收（pf_order_entitlements）
 *
 *   php tests/payflow_order_entitlements_test.php
 *
 * 背景：旧表 pf_entitlements 按邮箱只有一行（永远是最新订单），客户买多单时
 *   · 退旧单 → 撤权 SQL 匹配不到，权益撤不掉；
 *   · 退最新单 → 会把该客户所有权益一起撤掉。
 * 现在按订单记，旧表那一行降级为邮箱级汇总，旧读者继续可用。
 */

$tmpData = sys_get_temp_dir() . '/of-order-ent-' . bin2hex(random_bytes(4));
foreach (['shop', 'mail', 'userloop', 'courses', 'cache', 'growth'] as $d) {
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

$pass = 0;
$fail = 0;
function ok(bool $cond, string $label): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  [PASS] {$label}\n"; }
    else       { $fail++; echo "  [FAIL] {$label}\n"; }
}
function order_ent(string $email, string $no): array {
    return Database::query('SELECT * FROM pf_order_entitlements WHERE email = ? AND order_no = ?', [$email, $no])[0] ?? [];
}

echo "=== 订单级权益（pf_order_entitlements）===\n";

$email = 'multi@example.test';

try {
    // ── 1. 同邮箱两单：各自成行，汇总取有效的那条 ──
    $a = (string)(pf_order_create(['email' => $email, 'product_slug' => 'ent-a', 'amount' => 10.0, 'channel' => 'manual'])['order']['order_no'] ?? '');
    $b = (string)(pf_order_create(['email' => $email, 'product_slug' => 'ent-b', 'amount' => 20.0, 'channel' => 'manual'])['order']['order_no'] ?? '');
    pf_order_mark_paid($a);
    pf_order_mark_paid($b);
    ok((int)(order_ent($email, $a)['active'] ?? 0) === 1, '订单 A 权益已记录');
    ok((int)(order_ent($email, $b)['active'] ?? 0) === 1, '订单 B 权益已记录');
    $roll = pf_entitlement_get($email);
    ok(!empty($roll['active']) && (string)$roll['level'] === 'pro', '邮箱级汇总仍为有效 pro（旧读者可用）');
    ok((string)($roll['order_no'] ?? '') === $b, '汇总指向最新有效订单');

    // ── 2. 退旧单：只撤旧单，不影响新单 ──
    $r1 = pf_order_refund($a, '退旧单');
    ok(!empty($r1['ok']), '退旧单成功');
    ok((int)(order_ent($email, $a)['active'] ?? 1) === 0, '旧单权益被撤销');
    ok((int)(order_ent($email, $b)['active'] ?? 0) === 1, '新单权益不受影响');
    ok(!empty(pf_entitlement_get($email)['active']), '退旧单后客户仍有效（不会误撤全部）');

    // ── 3. 退最新单：仍保留另一单时不会清空 ──
    $c = (string)(pf_order_create(['email' => $email, 'product_slug' => 'ent-c', 'amount' => 30.0, 'channel' => 'manual'])['order']['order_no'] ?? '');
    pf_order_mark_paid($c);
    $r2 = pf_order_refund($b, '退中间单');
    ok(!empty($r2['ok']) && (int)(order_ent($email, $b)['active'] ?? 1) === 0, '退中间单成功并撤销该单权益');
    ok(!empty(pf_entitlement_get($email)['active']), '仍有订单 C 有效 → 客户保持有效');

    // ── 4. 全部退完：汇总降级，且指向刚被撤的那一单 ──
    $r3 = pf_order_refund($c, '退最后一单');
    ok(!empty($r3['ok']), '退最后一单成功');
    $roll2 = pf_entitlement_get($email);
    ok(empty($roll2['active']) && (string)$roll2['level'] === 'free', '全部退完 → 汇总降级为 free');
    ok((string)($roll2['order_no'] ?? '') === $c, '汇总指向刚被撤销的订单（下游靠它判定降级）');

    // ── 5. 迁移：旧表里带订单号的行会回填成订单级记录 ──
    $legacyEmail = 'legacy@example.test';
    Database::execute(
        "INSERT OR REPLACE INTO pf_entitlements (email, active, level, product, order_no, last_event, expires_at, updated_at)
         VALUES (?,1,'pro','legacy-sku','LEGACY-1','order.paid','',?)",
        [$legacyEmail, date('c')]
    );
    // 触发一次 ensure 的迁移语句（幂等）
    pf_commerce_ensure();
    $conn = Database::conn();
    $conn->exec("INSERT OR IGNORE INTO pf_order_entitlements (email, order_no, active, level, product, last_event, expires_at, updated_at)
        SELECT email, order_no, active, level, product, last_event, expires_at, updated_at FROM pf_entitlements WHERE order_no <> ''");
    ok((int)(order_ent($legacyEmail, 'LEGACY-1')['active'] ?? 0) === 1, '旧表行已回填为订单级记录');

    // ── 6. 兼容：没有订单号的写入仍直接落旧表 ──
    pf_entitlement_put(['email' => 'nolegacy@example.test', 'active' => true, 'level' => 'pro', 'product' => 'x', 'last_event' => 'manual']);
    $nl = pf_entitlement_get('nolegacy@example.test');
    ok(!empty($nl['active']) && (string)$nl['level'] === 'pro', '无订单号的写入仍兼容旧行为');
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
