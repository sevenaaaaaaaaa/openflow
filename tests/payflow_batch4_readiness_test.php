<?php
declare(strict_types=1);
/**
 * Batch 4 · 商业链路统一与上线准备契约测试
 *
 * 覆盖四项交付目标（全程使用临时沙箱目录与内存加密密钥，绝不触发真实扣款/退款或生产部署）：
 *   1. 统一旧订阅系统与 PayFlow 订阅，消除双轨运行（迁移、双向同步、到期终止、防双轨续费）
 *   2. 支付异常订单中心（5 类自动检出、安全补偿、必须凭流水号人工核账与完整审计时间线）
 *   3. 统一财务看板（防 cart_* 重复记账、收款/退款/净收入/MRR/续费/佣金负债/渠道拆解/CSV 防注入导出）
 *   4. 商户配置检查与上线验收工具（密钥校验、权限校验、异常阻断、GO/CAUTION/BLOCKED 分级与 CLI --json）
 */

$tmpDir = sys_get_temp_dir() . '/of_batch4_' . uniqid();
@mkdir($tmpDir . '/db', 0755, true);
@mkdir($tmpDir . '/subscription', 0755, true);
@mkdir($tmpDir . '/shop', 0755, true);
@mkdir($tmpDir . '/members', 0755, true);
@mkdir($tmpDir . '/plugins/payflow-commerce', 0755, true);
file_put_contents($tmpDir . '/plugins.json', json_encode([
    'enabled' => ['payflow-commerce' => true],
], JSON_UNESCAPED_UNICODE));

putenv('OF_DATA_DIR=' . $tmpDir);
putenv('OF_UPLOAD_DIR=' . $tmpDir . '/uploads');
$_SERVER['HTTP_HOST'] = 'localhost';
$_SERVER['REQUEST_URI'] = '/t';

require_once __DIR__ . '/../admin/config.php';
require_once __DIR__ . '/../lib/SubscriptionSystem.php';
require_once __DIR__ . '/../lib/PayFlowCommerce.php';
require_once __DIR__ . '/../lib/PayFlowChannels.php';
require_once __DIR__ . '/../lib/PayFlowUnifiedSub.php';
require_once __DIR__ . '/../lib/PayFlowExceptions.php';
require_once __DIR__ . '/../lib/PayFlowFinance.php';
require_once __DIR__ . '/../lib/PayFlowReadiness.php';
require_once __DIR__ . '/../lib/FlowCron.php';

$pass = 0;
$fail = 0;
function b4_assert(bool $cond, string $msg): void {
    global $pass, $fail;
    if ($cond) {
        $pass++;
        echo "  ✓ {$msg}\n";
    } else {
        $fail++;
        echo "  ✗ FAIL: {$msg}\n";
    }
}

echo "Batch 4 · 商业链路统一与上线准备契约测试\n\n";

// 准备会员与计划基础数据
json_write(DATA_DIR . '/members/index.json', [
    ['id' => 'mem_legacy_1', 'email' => 'legacy1@example.com', 'name' => 'Legacy One', 'level' => 'free'],
    ['id' => 'mem_legacy_2', 'email' => 'legacy2@example.com', 'name' => 'Legacy Two', 'level' => 'free'],
    ['id' => 'mem_pf_only',  'email' => 'pfonly@example.com',  'name' => 'PF Only',    'level' => 'free'],
]);
sub_save_plans([
    ['id' => 'pro_monthly', 'name' => '专业月付', 'price' => 99, 'period' => 'month', 'enabled' => true],
    ['id' => 'pro_yearly',  'name' => '专业年付', 'price' => 960, 'period' => 'year', 'enabled' => true],
]);

// payflow-commerce 插件已通过 plugins.json 由 admin/config.php 自动加载

// ═══════════════════════════════════════════════════════════════════════════
// 1. 统一订阅系统与消除双轨
// ═══════════════════════════════════════════════════════════════════════════
echo "── 1. 统一旧订阅系统与 PayFlow 订阅 ──\n";

// 直接写入历史遗留 state.json（模拟上线前尚未迁移的旧数据）
sub_save_state([
    'mem_legacy_1' => [
        'plan_id'        => 'pro_monthly',
        'status'         => 'active',
        'auto_renew'     => true,
        'expires_at'     => date('Y-m-d', strtotime('+15 days')),
        'payment_method' => 'alipay',
        'created_at'     => date('Y-m-d H:i:s', strtotime('-15 days')),
    ],
    'mem_legacy_2' => [
        'plan_id'        => 'pro_yearly',
        'status'         => 'pending_cancel',
        'auto_renew'     => false,
        'expires_at'     => date('Y-m-d', strtotime('+5 days')),
        'cancel_at'      => date('Y-m-d', strtotime('+5 days')),
        'cancel_reason'  => 'user_request',
        'payment_method' => 'wechat',
        'created_at'     => date('Y-m-d H:i:s', strtotime('-300 days')),
    ],
]);

$driftBefore = pf_sub_legacy_drift();
b4_assert($driftBefore['unmigrated'] === 2, '迁移前准确检测到 2 条未迁移旧订阅');

$mig1 = pf_sub_migrate_legacy();
b4_assert($mig1['ok'] && $mig1['migrated'] === 2 && $mig1['already_synced'] === 0, '首次迁移将 2 条旧订阅导入 pf_subscriptions');

$mig2 = pf_sub_migrate_legacy();
b4_assert($mig2['ok'] && $mig2['migrated'] === 0 && $mig2['already_synced'] === 2, '二次迁移保持幂等（migrated=0, already_synced=2）');

$driftAfter = pf_sub_legacy_drift();
b4_assert($driftAfter['unmigrated'] === 0 && $driftAfter['drifted'] === 0, '迁移后旧订阅漂移清零');

// PayFlow 原生创建的订阅反向对 sub_get_member / sub_is_active 可见
$t0 = time();
$pfSub = pf_subscription_create([
    'member_id'    => 'mem_pf_only',
    'email'        => 'pfonly@example.com',
    'product_slug' => 'pro_monthly',
    'plan_id'      => 'pro_monthly',
    'plan_days'    => 30,
    'amount'       => 99,
    'channel'      => 'alipay_rsa2',
    'auto_renew'   => 1,
], $t0);
b4_assert(!empty($pfSub['ok']) && sub_is_active('mem_pf_only'), 'PayFlow 原生订阅对旧入口 sub_is_active() 实时可见');
$legacyView = sub_get_member('mem_pf_only');
b4_assert(($legacyView['pf_subscription_id'] ?? '') === $pfSub['subscription']['id'], 'sub_get_member() 直接读取统一真源视图');

// 启用 PayFlow 时旧续费入口自动让渡，消除双轨并发出单
$legacyRenewRes = sub_attempt_renewals();
b4_assert(($legacyRenewRes['delegated'] ?? '') === 'payflow' && $legacyRenewRes['attempted'] === 0, '启用 PayFlow 后旧 sub_attempt_renewals 自动让渡不双轨出单');

// 统一取消（pending_cancel）→ 恢复（active）→ 到期取消由 pf_subscription_process_due 结案
$pfSubId = (string)$pfSub['subscription']['id'];
$c1 = pf_sub_cancel($pfSubId, 'test_pause', false, $t0);
b4_assert($c1['ok'] && $c1['status'] === 'pending_cancel' && sub_is_active('mem_pf_only'), '到期取消进入 pending_cancel，到期前保留权益');
$r1 = pf_sub_resume($pfSubId, $t0 + 60);
b4_assert($r1['ok'] && $r1['status'] === 'active', 'pending_cancel 可恢复为 active');
pf_sub_cancel($pfSubId, 'final_cancel', false, $t0 + 120);
$tickCancel = pf_subscription_process_due($t0 + 31 * 86400);
b4_assert($tickCancel['cancelled'] === 2 && !sub_is_active('mem_pf_only') && !sub_is_active('mem_legacy_2'), 'pending_cancel（含迁移旧订阅与 PayFlow 订阅）到期后由统一心跳正式终止并回收权益');

// 非自动续费订阅（auto_renew=0）到期自然过期
$noAutoSub = pf_subscription_create([
    'email'        => 'noauto@example.com',
    'product_slug' => 'pro_monthly',
    'plan_days'    => 30,
    'amount'       => 60,
    'channel'      => 'manual',
    'auto_renew'   => 0,
], $t0);
$tickExp = pf_subscription_process_due($t0 + 31 * 86400);
b4_assert($tickExp['expired'] === 1 && !pf_entitlement_get('noauto@example.com')['active'], '非自动续费订阅到期自然 expired 并回收权益');

// 人工续期写入统一真源
$extRes = pf_sub_extend($pfSubId, 2);
b4_assert($extRes['ok'] && ($extRes['subscription']['status'] ?? '') === 'active', 'pf_sub_extend 人工续期重新激活并延长周期');

// ═══════════════════════════════════════════════════════════════════════════
// 2. 支付异常订单中心（扫描、人工核账、补偿与追踪）
// ═══════════════════════════════════════════════════════════════════════════
echo "\n── 2. 支付异常订单中心 ──\n";

$now = time();
$oldIso = gmdate('Y-m-d\TH:i:s\Z', $now - 3600);

// 构造 5 类典型异常：
// (a) payment_timeout
$ordPayTo = pf_order_create(['order_no' => 'PF-PAYTO-1', 'email' => 'payto@example.com', 'product_slug' => 'course-a', 'amount' => 199, 'channel' => 'alipay_rsa2']);
Database::execute("UPDATE pf_orders SET created_at = ? WHERE order_no = 'PF-PAYTO-1'", [$oldIso]);
Database::execute("INSERT INTO pf_gateway_ops(order_no, kind, merchant, state, checked_at) VALUES ('PF-PAYTO-1', 'payment', 'app1::live', 'pending', ?)", [$now - 3600]);

// (b) refund_review (critical)
pf_order_create(['order_no' => 'PF-REFREV-1', 'email' => 'refrev@example.com', 'product_slug' => 'course-b', 'amount' => 299, 'channel' => 'wechat_v3', 'ref_code' => 'PARTNER_X']);
pf_order_mark_paid('PF-REFREV-1');
Database::execute("INSERT INTO pf_gateway_ops(order_no, kind, merchant, state, remote_id, checked_at) VALUES ('PF-REFREV-1', 'payment', 'wx1:mch1:live', 'confirmed', 'WX_PAY_1', ?)", [$now - 7200]);
Database::execute("INSERT INTO pf_gateway_ops(order_no, kind, merchant, state, reason, checked_at) VALUES ('PF-REFREV-1', 'refund', 'wx1:mch1:live', 'review', 'user_refund', ?)", [$now - 1800]);
json_write(DATA_DIR . '/refund-requests.json', [
    ['id' => 'rr_1', 'order_id' => 'PF-REFREV-1', 'member_id' => 'm_ref', 'amount' => 299, 'status' => 'processing', 'created_at' => date('Y-m-d H:i:s')],
]);

// (c) refund_stuck (high)
pf_order_create(['order_no' => 'PF-REFSTK-1', 'email' => 'refstk@example.com', 'product_slug' => 'course-c', 'amount' => 99, 'channel' => 'alipay_rsa2']);
pf_order_mark_paid('PF-REFSTK-1');
Database::execute("INSERT INTO pf_gateway_ops(order_no, kind, merchant, state, reason, checked_at) VALUES ('PF-REFSTK-1', 'refund', 'app1::live', 'processing', 'timeout', ?)", [$now - 2400]);

// (d) delivery_missing (high)
pf_order_create(['order_no' => 'PF-NODEL-1', 'email' => 'nodel@example.com', 'product_slug' => 'skill-pack', 'amount' => 149, 'channel' => 'manual']);
pf_order_mark_paid('PF-NODEL-1');
Database::execute("DELETE FROM pf_deliveries WHERE order_no = 'PF-NODEL-1'");
Database::execute("UPDATE pf_entitlements SET active = 0 WHERE email = 'nodel@example.com'");

// (e) cart_mismatch (high)
json_write(DATA_DIR . '/shop/orders.json', [
    [
        'id'           => 'cart_MISMATCH_1',
        'member_id'    => 'm_cart',
        'email'        => 'cart@example.com',
        'product_slug' => 'course-cart',
        'type'         => 'cart',
        'status'       => 'pending',
        'amount'       => 88,
        'total'        => 88,
        'currency'     => 'CNY',
        'items'        => [['id' => 'course-cart', 'type' => 'course', 'name' => 'Cart Course']],
        'created_at'   => date('Y-m-d H:i:s'),
    ],
]);
pf_order_create(['order_no' => 'cart_MISMATCH_1', 'email' => 'cart@example.com', 'product_slug' => 'course-cart', 'amount' => 88, 'channel' => 'manual']);
// 故意直接修改 pf_orders 状态造成投影不一致
Database::execute("UPDATE pf_orders SET status = 'paid', paid_at = ? WHERE order_no = 'cart_MISMATCH_1'", [date('c')]);
pf_auto_deliver(Database::query("SELECT * FROM pf_orders WHERE order_no = 'cart_MISMATCH_1'")[0]);

$scan = pf_exceptions_scan($now);
b4_assert($scan['detected'] === 5 && $scan['opened'] === 5, '异常扫描一次性检出全部 5 类支付异常');
$casesByOrder = [];
foreach (pf_exceptions_list(['status' => 'active']) as $c) {
    $casesByOrder[$c['order_no'] . '|' . $c['kind']] = $c;
}
b4_assert(isset($casesByOrder['PF-REFREV-1|refund_review']) && $casesByOrder['PF-REFREV-1|refund_review']['severity'] === 'critical', '退款异常被标记为 critical 严重级别');

// 安全补发发货
$repRes = pf_exception_act($casesByOrder['PF-NODEL-1|delivery_missing']['id'], 'repair_delivery', 'ops_alice', ['note' => '补发缺失许可']);
b4_assert($repRes['ok'] && !empty($repRes['delivery']['license_key']) && pf_entitlement_get('nodel@example.com')['active'], '一键补发修复 License 并恢复权益');

// 对齐商城投影
$syncCartRes = pf_exception_act($casesByOrder['cart_MISMATCH_1|cart_mismatch']['id'], 'sync_cart', 'ops_alice');
$shopAfter = json_read(DATA_DIR . '/shop/orders.json');
b4_assert($syncCartRes['ok'] && ($shopAfter[0]['status'] ?? '') === 'paid', 'sync_cart 将商城投影状态对齐到 PayFlow 真源');

// 人工核账入账：缺流水号必须拒绝，补齐后入账并记日志
$badManualPaid = pf_exception_act($casesByOrder['PF-PAYTO-1|payment_timeout']['id'], 'manual_confirm_paid', 'fin_bob', ['note' => '无流水号']);
b4_assert(!$badManualPaid['ok'], '人工核账入账缺少渠道流水号时被严格拦截');
$okManualPaid = pf_exception_act($casesByOrder['PF-PAYTO-1|payment_timeout']['id'], 'manual_confirm_paid', 'fin_bob', [
    'remote_id' => 'ALI_202612230001',
    'note'      => '已在支付宝商户后台核实实收 ¥199.00',
]);
$payOpAfter = pf_gateway_op('PF-PAYTO-1', 'payment');
b4_assert($okManualPaid['ok'] && ($payOpAfter['state'] ?? '') === 'confirmed' && ($payOpAfter['remote_id'] ?? '') === 'ALI_202612230001', '人工核账凭渠道流水号完成入账并锁定 remote_id');

// 人工核账确认退款：缺退款号必须拒绝，补齐后回收权益+回扣佣金+更新退款申请
$badManualRef = pf_exception_act($casesByOrder['PF-REFREV-1|refund_review']['id'], 'manual_confirm_refund', 'fin_bob', ['remote_id' => '']);
b4_assert(!$badManualRef['ok'], '人工核账确认退款缺少渠道退款单号时被严格拦截');
$okManualRef = pf_exception_act($casesByOrder['PF-REFREV-1|refund_review']['id'], 'manual_confirm_refund', 'fin_bob', [
    'remote_id' => 'WX_RF_202612230001',
    'note'      => '微信商户平台已原路退回 ¥299.00',
]);
$commRow = Database::query("SELECT status FROM pf_commissions WHERE order_no = 'PF-REFREV-1'")[0] ?? [];
$reqAfter = json_read(DATA_DIR . '/refund-requests.json')[0] ?? [];
b4_assert($okManualRef['ok'] && !pf_entitlement_get('refrev@example.com')['active'] && ($commRow['status'] ?? '') === 'clawed_back' && ($reqAfter['status'] ?? '') === 'approved',
    '人工确认退款同步回收权益、回扣佣金并结案用户退款申请');

// 备注追踪与日志审计时间线
$noteRes = pf_exception_act($casesByOrder['PF-REFSTK-1|refund_stuck']['id'], 'add_note', 'ops_alice', ['note' => '已提交渠道工单 #8821']);
$stuckDetail = pf_exceptions_list(['q' => 'PF-REFSTK-1'])[0] ?? [];
b4_assert($noteRes['ok'] && ($stuckDetail['status'] ?? '') === 'investigating' && count($stuckDetail['logs'] ?? []) >= 2, '异常工单支持备注流转 investigating 与完整追踪时间线');

// 模拟 refund_stuck 自行恢复后巡检自动结案
Database::execute("UPDATE pf_gateway_ops SET state = 'confirmed' WHERE order_no = 'PF-REFSTK-1' AND kind = 'refund'");
$scanHeal = pf_exceptions_scan($now);
b4_assert($scanHeal['auto_resolved'] === 1 && $scanHeal['open_total'] === 0, '异常自愈后巡检自动结案，待处理清零');

// ═══════════════════════════════════════════════════════════════════════════
// 3. 统一财务看板（去重、收款/退款/续费/佣金/CSV 导出）
// ═══════════════════════════════════════════════════════════════════════════
echo "\n── 3. 统一财务看板与 CSV 对账单 ──\n";

// 追加一笔带推荐码的付费单、一笔续费单、以及一条仅存在于旧 orders.json 的历史单
pf_order_create(['order_no' => 'PF-NEW-1', 'email' => 'buyer@example.com', 'product_slug' => 'pro-kit', 'amount' => 500, 'channel' => 'wechat_v3', 'ref_code' => 'PARTNER_Y']);
pf_order_mark_paid('PF-NEW-1');
pf_order_create(['order_no' => 'RNW-sub1-100', 'email' => '=SUM(1+1)@example.com', 'product_slug' => 'pro_monthly', 'amount' => 99, 'channel' => 'alipay_rsa2']);
pf_order_mark_paid('RNW-sub1-100');

// 在 shop/orders.json 中额外加一条仅属于旧商城的订单（验证合并且 cart_MISMATCH_1 不重复统计）
$shopOrders = json_read(DATA_DIR . '/shop/orders.json');
$shopOrders[] = [
    'id'             => 'legacy_shop_999',
    'member_id'      => 'm_old',
    'email'          => 'old@example.com',
    'course_id'      => 'course-old',
    'amount'         => 120,
    'status'         => 'paid',
    'payment_method' => 'xfpay',
    'paid_at'        => date('Y-m-d H:i:s'),
    'created_at'     => date('Y-m-d H:i:s'),
];
json_write(DATA_DIR . '/shop/orders.json', $shopOrders);

$dash = pf_finance_dashboard(['days' => 30]);
// 校验去重：cart_MISMATCH_1 在 pf_orders 和 shop/orders.json 都有，必须计 deduped_legacy=1
b4_assert($dash['revenue']['deduped_legacy'] === 1, '财务汇总自动对 cart_* 双源投影去重，杜绝重复记收入');
// 已收款订单：PF-PAYTO-1(199) + PF-REFREV-1(299,已退) + PF-REFSTK-1(99) + PF-NODEL-1(149) + cart_MISMATCH_1(88) + PF-NEW-1(500) + RNW-sub1-100(99) + legacy_shop_999(120) = 1553
$expectGross = 199.0 + 299.0 + 99.0 + 149.0 + 88.0 + 500.0 + 99.0 + 120.0;
b4_assert($dash['revenue']['gross_collected'] === $expectGross, '总收款口径精确（¥' . $dash['revenue']['gross_collected'] . '）');
b4_assert($dash['revenue']['refunded_amount'] === 299.0 && $dash['revenue']['net_revenue'] === ($expectGross - 299.0), '退款额与净收入勾稽一致（总收款 - 退款 = 净收入）');
b4_assert($dash['revenue']['renewal_orders'] === 1 && $dash['revenue']['renewal_net'] === 99.0, '续费单数与续费净额单独核算准确');
b4_assert($dash['subscriptions']['mrr'] > 0 && $dash['subscriptions']['arr'] === round($dash['subscriptions']['mrr'] * 12, 2), '统一订阅 MRR / ARR 核算准确');
b4_assert($dash['commissions']['frozen'] === 100.0 && $dash['commissions']['clawed_back_total'] === 59.8 && $dash['commissions']['unpaid_liability'] === 100.0, '佣金冻结负债（¥100）与退款回扣（¥59.80）准确');
b4_assert($dash['net_retained_revenue'] === round($dash['revenue']['net_revenue'] - 100.0, 2), '扣佣后平台净留存计算准确');
b4_assert(count($dash['by_channel']) >= 4 && count($dash['daily_series']) >= 1, '按通道拆解与每日财务流水趋势输出完整');

// CSV 导出 + 公式注入防护（pf_order_create 会将邮箱转为小写）
$csv = pf_finance_export_csv(['days' => 30]);
b4_assert(str_starts_with($csv, "\xEF\xBB\xBF") && str_contains($csv, "'=sum(1+1)@example.com") && str_contains($csv, 'legacy_shop_999'),
    'CSV 对账单带 UTF-8 BOM、防公式注入转义且包含去重后全量明细');

// ═══════════════════════════════════════════════════════════════════════════
// 4. 商户配置检查与上线验收工具（含 CLI 工具与 MCP）
// ═══════════════════════════════════════════════════════════════════════════
echo "\n── 4. 商户配置检查与上线验收工具 ──\n";

// 4a. 故障态检查：配置错误密钥 + 过宽文件权限 + 沙箱开启 + 存在高危异常
pf_channels_save([
    'alipay_rsa2' => [
        'enabled'           => true,
        'sandbox'           => true,
        'app_id'            => '20260001',
        'private_key'       => 'INVALID_KEY',
        'alipay_public_key' => 'INVALID_PUB',
        'notify_url'        => 'http://insecure.example.com/notify',
    ],
    'wechat_v3' => [
        'enabled'       => true,
        'app_id'        => 'wx123',
        'mch_id'        => '1900001',
        'serial_no'     => 'SER001',
        'api_v3_key'    => 'too_short',
        'private_key'   => 'BAD',
        'platform_cert' => 'BAD',
        'notify_url'    => 'https://nownexts.com/api/plugin/payflow-commerce/notify/wechat',
    ],
]);
@chmod(pf_channels_file(), 0644);
$badReport = pf_readiness_check(['site_url' => 'http://nownexts.com', 'root_dir' => dirname(__DIR__)]);
b4_assert(!$badReport['ready'] && $badReport['grade'] === 'blocked' && $badReport['counts']['fail'] >= 3,
    '配置错误密钥、非 HTTPS 回调与 0644 私钥权限被严格拦截（grade=blocked）');

// 4b. 生产就绪态检查：真实内存 RSA-2048 密钥 + 32 字节 APIv3 Key + 0600 权限 + 关沙箱 + HTTPS + 新鲜心跳
$kp = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
$privPem = '';
openssl_pkey_export($kp, $privPem);
$pubPem = (string)(openssl_pkey_get_details($kp)['key'] ?? '');

putenv('OF_ALIPAY_SIGN_SCENE=INDUSTRY|DIGITAL_MEDIA');
json_write(DATA_DIR . '/settings.json', [
    'site_url'       => 'https://nownexts.com',
    'install_secret' => bin2hex(random_bytes(24)),
]);
pf_channels_save([
    'alipay_rsa2' => [
        'enabled'           => true,
        'sandbox'           => false,
        'app_id'            => '2026000000000088',
        'private_key'       => $privPem,
        'alipay_public_key' => $pubPem,
        'notify_url'        => 'https://nownexts.com/api/plugin/payflow-commerce/notify/alipay',
    ],
    'wechat_v3' => [
        'enabled'       => true,
        'app_id'        => 'wx_live_app',
        'mch_id'        => '1900000088',
        'serial_no'     => 'SER888888',
        'api_v3_key'    => bin2hex(random_bytes(16)), // 严格 32 字节
        'private_key'   => $privPem,
        'platform_cert' => $pubPem,
        'notify_url'    => 'https://nownexts.com/api/plugin/payflow-commerce/notify/wechat',
    ],
    'crypto' => [
        'enabled'       => true,
        'currency'      => 'USDT-TRC20',
        'address'       => 'TQn9Y2khEsLJW1ChVWFMSMeRDow5KcbLSE',
        'rate_cny'      => 7.20,
        'notify_secret' => bin2hex(random_bytes(16)),
    ],
]);
json_write(DATA_DIR . '/cron-last.json', ['ts' => time(), 'at' => date('Y-m-d H:i:s')]);

$goodReport = pf_readiness_check(['site_url' => 'https://nownexts.com', 'root_dir' => dirname(__DIR__)]);
b4_assert($goodReport['ready'] && $goodReport['grade'] === 'go' && $goodReport['counts']['fail'] === 0 && $goodReport['counts']['warn'] === 0,
    '全套合法商户配置、0600 权限、零异常、零漂移、心跳新鲜达到全绿 GO 状态');
b4_assert($goodReport['channels_summary']['alipay_rsa2']['online_ready'] && $goodReport['channels_summary']['wechat_v3']['online_ready'],
    '支付宝 RSA2 与微信 APIv3 均被判定为生产 online_ready');

$cliText = pf_readiness_format_cli($goodReport);
b4_assert(str_contains($cliText, 'GO（全项通过）') && str_contains($cliText, '人工单独确认闸门'), 'CLI 报告格式化包含分级结论与人工确认闸门提示');

// 验证 9 个 MCP 工具已注册（原有 6 个 + Batch 4 新增 3 个）
$mcpNames = array_column(PluginSystem::mcp_tools(), 'name');
foreach (['payflow_exceptions_summary', 'payflow_finance_dashboard', 'payflow_readiness_check'] as $toolName) {
    b4_assert(in_array($toolName, $mcpNames, true), "MCP Hub 已注册 {$toolName}");
}

// 验证 FlowCron 心跳联动异常巡检
$cronRes = flow_cron_run(['force' => true, 'now_ts' => time()]);
b4_assert(isset($cronRes['payflow_subscriptions']['result']['exceptions']['open_total']), 'FlowCron 定时心跳自动联动支付异常扫描');

// 清理临时目录
putenv('OF_ALIPAY_SIGN_SCENE=');
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmpDir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
foreach ($it as $f) {
    $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
}
@rmdir($tmpDir);

echo "\n结果：{$pass} 通过，{$fail} 失败\n";
exit($fail === 0 ? 0 : 1);
