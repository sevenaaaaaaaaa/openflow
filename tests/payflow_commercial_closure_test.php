<?php
declare(strict_types=1);
/**
 * Batch 3 · PayFlow 原生商业收口 + 全五件 TIPS 端到端闭环契约测试
 *   php tests/payflow_commercial_closure_test.php
 */

$tmp = sys_get_temp_dir() . '/of-pf-b3-' . getmypid();
@mkdir($tmp . '/db', 0777, true);
@mkdir($tmp . '/courses', 0777, true);
@mkdir($tmp . '/articles', 0777, true);
@mkdir($tmp . '/members', 0777, true);
file_put_contents($tmp . '/members/index.json', json_encode([
    ['id' => 'mem_b3_1', 'email' => 'buyer@example.com', 'level' => 'free'],
], JSON_UNESCAPED_UNICODE));
file_put_contents($tmp . '/plugins.json', json_encode([
    'enabled' => [
        'userloop-engine'   => true,
        'mflow-geo'         => true,
        'websflow-builder'  => true,
        'learnflow-academy' => true,
        'payflow-commerce'  => true,
    ],
], JSON_UNESCAPED_UNICODE));

putenv('OF_DATA_DIR=' . $tmp);
putenv('OF_UPLOAD_DIR=' . $tmp . '/uploads');
$_SERVER['HTTP_HOST'] = 'localhost';
$_SERVER['REQUEST_URI'] = '/t';

$pass = 0; $fail = 0;
function check(string $name, bool $ok, string $detail = ''): void {
    global $pass, $fail;
    if ($ok) { $pass++; echo "  ✓ {$name}\n"; }
    else { $fail++; echo "  ✗ {$name}" . ($detail !== '' ? " — {$detail}" : '') . "\n"; }
}

require_once __DIR__ . '/../admin/config.php';
require_once __DIR__ . '/../lib/PayFlowCommerce.php';
require_once __DIR__ . '/../lib/PluginSystem.php';

echo "Batch 3 · PayFlow 原生商业收口与全五件闭环契约测试\n";

// ── 1. 四通道 + 优惠券/兑换券 + 虚拟货自动发货 ──
echo "\n── 1. 四通道、优惠券/兑换券与虚拟货自动发货 ──\n";
check('内置 4 种收款通道（manual / alipay_rsa2 / wechat_v3 / crypto）',
    count(PF_PAYMENT_CHANNELS) === 4 && isset(PF_PAYMENT_CHANNELS['manual'], PF_PAYMENT_CHANNELS['alipay_rsa2'], PF_PAYMENT_CHANNELS['wechat_v3'], PF_PAYMENT_CHANNELS['crypto']));

pf_coupon_save(['code' => 'VIP20', 'kind' => 'percent', 'value' => 20, 'max_uses' => 10]);
pf_coupon_save(['code' => 'REDEEM1', 'kind' => 'redeem', 'value' => 100, 'max_uses' => 1]);

$oRedeem = pf_order_create(['email' => 'free@example.com', 'product_slug' => 'ebook-pack', 'amount' => 99.0, 'channel' => 'manual', 'coupon_code' => 'REDEEM1']);
check('一次性兑换券 0 元自动成交并完成虚拟货发货',
    !empty($oRedeem['ok']) && ($oRedeem['order']['status'] ?? '') === 'paid' && !empty($oRedeem['delivery']['license_key']) && !empty($oRedeem['delivery']['invoice_no']));

$oRedeemAgain = pf_order_create(['email' => 'free2@example.com', 'product_slug' => 'ebook-pack', 'amount' => 99.0, 'coupon_code' => 'REDEEM1']);
check('兑换券超过上限次数自动拦截（coupon_exhausted）', empty($oRedeemAgain['ok']) && ($oRedeemAgain['error'] ?? '') === 'coupon_exhausted');

$licCheck = pf_verify_license((string)$oRedeem['delivery']['license_key']);
check('虚拟货 License Key 核验有效', !empty($licCheck['valid']) && ($licCheck['email'] ?? '') === 'free@example.com');

// ── 2. 订阅到期续费 + 1/3/5 天失败重试 + 宽限期自动降级 ──
echo "\n── 2. 订阅 1/3/5 天重试与宽限期降级状态机 ──\n";
$t0 = 1797000000;
$sub = pf_subscription_create(['id' => 'sub_retry_1', 'email' => 'sub@example.com', 'product_slug' => 'pro-monthly', 'plan_days' => 30, 'amount' => 99.0, 'channel' => 'alipay_rsa2'], $t0);
check('创建订阅激活权益', !empty($sub['ok']) && pf_entitlement_get('sub@example.com')['active'] === true);

$failCharge = static fn(array $s): bool => false;
// 第 1 次到期扣款失败 → 等 1 天
$r1 = pf_subscription_process_due($t0 + 30 * 86400, $failCharge);
check('第 1 次扣款失败排期 +1 天重试', ($r1['details'][0]['attempt'] ?? 0) === 1 && ($r1['details'][0]['wait_days'] ?? 0) === 1);
// 第 2 次（+1 天）失败 → 等 3 天
$r2 = pf_subscription_process_due($t0 + 31 * 86400, $failCharge);
check('第 2 次扣款失败排期 +3 天重试', ($r2['details'][0]['attempt'] ?? 0) === 2 && ($r2['details'][0]['wait_days'] ?? 0) === 3);
// 第 3 次（+3 天）失败 → 等 5 天
$r3 = pf_subscription_process_due($t0 + 34 * 86400, $failCharge);
check('第 3 次扣款失败排期 +5 天重试', ($r3['details'][0]['attempt'] ?? 0) === 3 && ($r3['details'][0]['wait_days'] ?? 0) === 5);
// 第 4 次（+5 天）仍失败 → 进入宽限期 grace
$r4 = pf_subscription_process_due($t0 + 39 * 86400, $failCharge, 2);
check('1/3/5 天重试耗尽后进入 2 天宽限期 grace', ($r4['details'][0]['action'] ?? '') === 'entered_grace');
// 宽限期满 → 自动降级 downgraded 并回收权益 free
$r5 = pf_subscription_process_due($t0 + 41 * 86400, $failCharge, 2);
check('宽限期结束自动降级并回收会员权益', ($r5['downgraded'] ?? 0) === 1 && pf_entitlement_get('sub@example.com')['active'] === false && pf_entitlement_get('sub@example.com')['level'] === 'free');

// 正常续费验证
$subOk = pf_subscription_create(['id' => 'sub_ok_1', 'email' => 'oksub@example.com', 'product_slug' => 'pro-monthly', 'plan_days' => 30, 'amount' => 99.0], $t0);
$rOk = pf_subscription_process_due($t0 + 30 * 86400, static fn(array $s): bool => true);
check('到期扣款成功自动生成续费单并顺延周期', ($rOk['renewed'] ?? 0) === 1 && str_starts_with((string)($rOk['details'][0]['order_no'] ?? ''), 'RNW-'));

// ── 3. 全五件 TIPS 端到端闭环（MFlow → WebsFlow → UserLoop → PayFlow → LearnFlow → /partner）──
echo "\n── 3. 全五件 TIPS 端到端商业闭环 ──\n";
FamilyBridge::saveConfig('learnflow-academy', ['sku_course_map' => ['rbe-bootcamp' => 'rbe-camp']]);

// ① MFlow 选题 + 个性化分发
$mfTopic = mflow_enqueue_topic(['title' => '2026 OPC 增长实战营招生推文', 'category' => 'growth']);
$mfDist = mflow_distribution_upsert(['task_id' => $mfTopic['topic']['id'], 'channel' => 'wechat', 'audience_segment' => 'opc_founders', 'status' => 'ready'], 'mcp:agent');
check('① MFlow 产出选题并生成公众号个性化分发变体', !empty($mfTopic['ok']) && !empty($mfDist['ok']));

// ② WebsFlow 落地页承接
$wfLp = wf_create_from_template('bootcamp-enroll', 'rbe-2026', 'R.B.E 实战营', ['status' => 'published']);
EventBus::publish('landing.form.submitted', ['slug' => 'rbe-2026', 'email' => 'buyer@example.com', 'phone' => '13800138888'], 'plugin:websflow-builder');
check('② WebsFlow 落地页发布且留资回流 UserLoop SQLite 真源',
    !empty($wfLp['ok']) && (cid_canonical_find_by_key('buyer@example.com')['phone'] ?? '') === '13800138888');

// ③ PayFlow 带推荐码与 8 折券下单 + 确认收款
$ord = pf_order_create(['email' => 'buyer@example.com', 'product_slug' => 'rbe-bootcamp', 'amount' => 1000.0, 'channel' => 'wechat_v3', 'coupon_code' => 'VIP20', 'ref_code' => 'partner_kol']);
$paid = pf_order_mark_paid((string)$ord['order']['order_no'], ['commission_rate' => 0.25, 'freeze_days' => 14]);
check('③ PayFlow 8 折券后实付 ¥800 成交、自动发 License + 冻结 ¥200 佣金',
    !empty($paid['ok']) && (float)$paid['order']['amount'] === 800.0 && (float)($paid['commission']['commission_amount'] ?? 0) === 200.0 && ($paid['commission']['status'] ?? '') === 'frozen');

// ④ LearnFlow 自动开课 + 结业测验自动出防伪证书
$enr = lf_enrollment_list('buyer@example.com', 'rbe-camp');
check('④ PayFlow 成交自动触发 LearnFlow 按 SKU 开课（status=active）',
    count($enr) === 1 && ($enr[0]['status'] ?? '') === 'active');
$qz = lf_quiz_save(['course_slug' => 'rbe-camp', 'title' => 'R.B.E 结业考', 'is_final' => true, 'pass_score' => 60, 'questions' => [['q' => 'Q1', 'answer' => 'A']]]);
$qzRes = lf_quiz_submit((string)$qz['quiz_id'], 'buyer@example.com', ['A'], 'Buyer');
check('④ 学员通过结业考自动获可校验防伪证书', !empty($qzRes['passed']) && cert_verify((string)$qzRes['certificate_no']) === true);

// ⑤ 佣金解冻 → 提现防超提校验 → 管理员打款 → /partner 业绩汇总
$unfrozen = pf_commission_unfreeze(time() + 15 * 86400);
$overWd = pf_withdrawal_request('partner_kol', 999.0, 'alipay:kol');
$okWd = pf_withdrawal_request('partner_kol', 200.0, 'alipay:kol', 'kol@example.com');
$paidWd = pf_withdrawal_decide((string)($okWd['withdrawal_id'] ?? ''), 'paid', 'seveno');
$pSum = pf_partner_summary('partner_kol');
check('⑤ 佣金到期解冻、超额提现拦截、审批打款后 /partner 业绩准确',
    $unfrozen >= 1 && empty($overWd['ok']) && !empty($okWd['ok']) && !empty($paidWd['ok']) && $pSum['withdrawn'] === 200.0 && $pSum['withdrawable'] === 0.0);

// ⑥ 退款全链路回滚（撤权 + 佣金回扣 + License 失效 + LearnFlow 撤权）
$ord2 = pf_order_create(['email' => 'refundee@example.com', 'product_slug' => 'rbe-bootcamp', 'amount' => 500.0, 'ref_code' => 'partner_kol']);
$paid2 = pf_order_mark_paid((string)$ord2['order']['order_no']);
$lic2 = (string)($paid2['delivery']['license_key'] ?? '');
$ref2 = pf_order_refund((string)$ord2['order']['order_no'], '用户申请退款');
$enr2 = lf_enrollment_list('refundee@example.com', 'rbe-camp');
check('⑥ 退款同步回收权益、使 License 失效、回扣冻结佣金并自动撤消 LearnFlow 学籍',
    !empty($ref2['ok'])
    && pf_entitlement_get('refundee@example.com')['active'] === false
    && pf_verify_license($lic2)['valid'] === false
    && ($enr2[0]['status'] ?? '') === 'revoked'
    && pf_partner_summary('partner_kol')['clawed_back'] === 100.0);

// ── 4. 按 Key 限流 + 6 个 MCP 工具 ──
echo "\n── 4. 按 Key 限流与 6 个 MCP 工具 ──\n";
$rl1 = pf_rate_limit_check('key_demo', 2, $t0);
$rl2 = pf_rate_limit_check('key_demo', 2, $t0);
$rl3 = pf_rate_limit_check('key_demo', 2, $t0);
check('按 API Key 限流第 3 次触发拒绝（allowed=false）', $rl1['allowed'] && $rl2['allowed'] && !$rl3['allowed']);

$tools = PluginSystem::mcp_tools();
foreach (['payflow_entitlement_check', 'payflow_create_order', 'payflow_revenue_summary', 'payflow_subscription_tick', 'payflow_partner_summary', 'payflow_verify_license'] as $tn) {
    check("MCP Hub 已注册 {$tn}", isset($tools[$tn]['cb']));
}
$rev = ($tools['payflow_revenue_summary']['cb'])([]);
check('MCP payflow_revenue_summary 返回准确成交额与退款笔数', ($rev['paid_orders'] ?? 0) >= 3 && ($rev['refunded_orders'] ?? 0) >= 1);

// ── 5. 三通道 ¥0.01 小额真实加密回调闭环测试（RSA2 / WeChat APIv3 AES-256-GCM / Crypto HMAC）──
echo "\n── 5. 三通道 ¥0.01 小额真实加密回调联调 ──\n";
$pAli = pf_run_penny_channel_test('alipay_rsa2', 'penny.ali@example.com', true);
check('支付宝 RSA2 ¥0.01 真实 2048-bit 签名回调验签 + 交付 + 自动退款闭环',
    !empty($pAli['ok']) && $pAli['amount'] === 0.01 && !empty($pAli['license_key']) && !empty($pAli['auto_refunded']));

$pWx = pf_run_penny_channel_test('wechat_v3', 'penny.wx@example.com', true);
check('微信 APIv3 ¥0.01 真实 RSA2048 验签 + AES-256-GCM 解密 + 交付 + 自动退款闭环',
    !empty($pWx['ok']) && $pWx['amount'] === 0.01 && !empty($pWx['license_key']) && !empty($pWx['auto_refunded']));

$pCry = pf_run_penny_channel_test('crypto', 'penny.usdt@example.com', true);
check('加密货币 USDT ¥0.01 真实 HMAC-SHA256 回调验签 + 交付 + 自动退款闭环',
    !empty($pCry['ok']) && $pCry['amount'] === 0.01 && !empty($pCry['license_key']) && !empty($pCry['auto_refunded']));

$badAli = pf_alipay_handle_notify(['app_id' => '2026', 'out_trade_no' => 'FAKE', 'trade_status' => 'TRADE_SUCCESS', 'sign' => 'bad'], ['app_id' => '2026', 'alipay_public_key' => '']);
check('支付宝伪造签名回调被严格 401 拒绝', empty($badAli['ok']) && ($badAli['status'] ?? 0) === 401);

require_once __DIR__ . '/../lib/CartSystem.php';
require_once __DIR__ . '/../lib/MemberSystem.php';
require_once __DIR__ . '/../lib/ShopSystem.php';
FamilyBridge::saveConfig('payflow-commerce', ['native_checkout_enabled' => true]);
json_write(DATA_DIR . '/courses/index.json', [['id' => 'rbe-bootcamp']]);
json_write(shop_settings_file(), ['course_prices' => ['rbe-bootcamp' => 128.50]]);
cart_clear();
cart_add('rbe-bootcamp', 'course', '实战营', 128.50);
$checkout = cart_checkout('mem_b3_1', 'alipay');
$id = $checkout['order_id'];
$native = Database::query('SELECT * FROM pf_orders WHERE order_no = ?', [$id])[0];
check('购物车保留真实会员、SKU、金额、通道和会员订单链接', $native['email'] === 'buyer@example.com'
    && $native['product_slug'] === 'rbe-bootcamp' && $native['channel'] === 'alipay_rsa2'
    && $checkout['pay_url'] === '/order-success?order=' . $id);
check('未支付不能退款', !pf_order_refund($id)['ok']);
$before = pf_revenue_summary();
$key = openssl_pkey_new(['private_key_bits' => 2048]);
openssl_pkey_export($key, $private);
$config = ['enabled' => true, 'sandbox' => false, 'app_id' => 'fixture', 'notify_url' => 'https://example.test/notify',
    'private_key' => $private, 'alipay_public_key' => openssl_pkey_get_details($key)['key']];
$wechat = ['enabled' => true, 'app_id' => 'wx', 'mch_id' => 'm1', 'serial_no' => 's1', 'api_v3_key' => str_repeat('0', 32),
    'private_key' => $private, 'platform_cert' => $config['alipay_public_key'], 'notify_url' => 'https://example.test/wx'];
pf_channels_save(['alipay_rsa2' => $config, 'wechat_v3' => $wechat]);
$calls = [];
$reply = [];
$transport = static function ($url, $body, $headers) use ($key, &$calls, &$reply): array {
    if (str_contains($url, 'weixin.qq.com')) {
        $calls[] = [$url, json_decode($body ?? '', true)];
        $raw = json_encode($reply);
        $ts = (string)time();
        openssl_sign("$ts\nfixture\n$raw\n", $sig, $key, OPENSSL_ALGO_SHA256);
        return [$raw, ['wechatpay-timestamp' => $ts, 'wechatpay-nonce' => 'fixture', 'wechatpay-signature' => base64_encode($sig)]];
    }
    parse_str($body, $params);
    $sign = base64_decode($params['sign']);
    unset($params['sign']);
    ksort($params);
    $pairs = [];
    foreach ($params as $k => $v) $pairs[] = "$k=$v";
    if (openssl_verify(implode('&', $pairs), $sign, openssl_pkey_get_details($key)['key'], OPENSSL_ALGO_SHA256) !== 1) throw new LogicException('请求签名不匹配');
    $method = $params['method'];
    $biz = json_decode($params['biz_content'], true);
    $calls[] = [$method, $biz];
    $data = is_callable($reply) ? $reply($method, $biz) : $reply;
    if (!$data) return ['', []];
    $raw = json_encode($data, JSON_UNESCAPED_SLASHES);
    openssl_sign($raw, $sig, $key, OPENSSL_ALGO_SHA256);
    return ['{"' . str_replace('.', '_', $method) . '_response":' . $raw . ',"sign":"' . base64_encode($sig) . '"}', []];
};
PluginSystem::add_filter('payflow_http_transport', static fn() => $transport);
$reply = ['code' => '10000', 'out_trade_no' => $id, 'qr_code' => 'https://example.test/qr'];
check('扫码订单按目录金额签名，选定通道后不能重复跨渠道收款', pf_start_scan($id, 'alipay_rsa2')['ok']
    && $calls[0][1]['total_amount'] === '128.50' && !pf_start_scan($id, 'wechat_v3')['ok']);
$notify = static function (string $amount) use ($id, $private, $config): array {
    $post = ['out_trade_no' => $id, 'trade_status' => 'TRADE_SUCCESS', 'total_amount' => $amount, 'app_id' => 'fixture', 'trade_no' => 'ALI1'];
    $post['sign'] = pf_alipay_sign($post, $private);
    return pf_alipay_handle_notify($post, $config);
};
check('签名正确但差一分、通道不符及旧商城通知均不能入账', !$notify('128.49')['ok']
    && !pf_confirm_payment($id, 'wechat_v3', 12850)['ok'] && !shop_mark_paid($id, 'xfpay')
    && pf_revenue_summary() === $before);
Database::execute("CREATE TEMP TRIGGER fail_delivery BEFORE INSERT ON pf_deliveries BEGIN SELECT RAISE(ABORT, 'delivery unavailable'); END");
$rolledBack = false;
try {
    $notify('128.50');
} catch (PDOException $e) {
    $rolledBack = str_contains($e->getMessage(), 'delivery unavailable');
} finally {
    Database::execute('DROP TRIGGER fail_delivery');
}
check('发货失败回滚双方订单和权益，支付回调可重试', $rolledBack && pf_revenue_summary() === $before
    && shop_orders_for_member('mem_b3_1', 'pending')[0]['id'] === $id
    && pf_entitlement_get('buyer@example.com')['order_no'] === $ord['order']['order_no']);
check('重复回调只入账一次，商城与学籍可查同一订单', $notify('128.50')['ok'] && !empty($notify('128.50')['deduped'])
    && pf_revenue_summary()['gross_revenue'] === $before['gross_revenue'] + 128.50
    && in_array('rbe-bootcamp', shop_course_ids_for_member('mem_b3_1'), true)
    && lf_enrollment_list('buyer@example.com', 'rbe-camp')[0]['order_no'] === $id);
check('旧单退款不影响新单会员和学籍', pf_order_refund($ord['order']['order_no'])['ok']
    && pf_entitlement_get('buyer@example.com')['active']
    && lf_enrollment_list('buyer@example.com', 'rbe-camp')[0]['status'] === 'active');
check('部分退款不能误触发全额撤权', !shop_refund_order($id, '', 1.0)['ok'] && pf_entitlement_get('buyer@example.com')['active']);
$reply = [];
check('退款超时不撤课，重复申请只查原单', !empty(shop_refund_order($id)['processing']) && !empty(shop_refund_order($id)['processing'])
    && count(array_filter($calls, fn($c) => $c[0] === 'alipay.trade.refund')) === 1 && shop_course_ids_for_member('mem_b3_1'));
$reply = ['code' => '10000', 'out_trade_no' => $id, 'trade_no' => 'ALI1', 'out_request_no' => $calls[1][1]['out_request_no'],
    'refund_status' => 'REFUND_SUCCESS', 'refund_amount' => '128.49'];
check('退款差一分不回收权益', pf_reconcile()['unresolved'] === 1 && pf_entitlement_get('buyer@example.com')['active']);
$reply['refund_amount'] = '128.50';
check('商城全额退款同步撤课，迟到的支付不能复活订单', pf_reconcile()['confirmed'] === 1 && shop_refund_order($id)['ok']
    && !empty(pf_order_refund($id)['deduped']) && !$notify('128.50')['ok']
    && !shop_course_ids_for_member('mem_b3_1')
    && lf_enrollment_list('buyer@example.com', 'rbe-camp')[0]['status'] === 'revoked');

// 同一购物车从外部 Webhook 入账，金额只计一次，各商品分别交付。
require_once __DIR__ . '/../lib/CommerceSystem.php';
CommerceSystem::saveProducts([['id' => 'theme1', 'type' => 'theme', 'status' => 'published', 'pricing' => ['price' => 10]]]);
json_write(DATA_DIR . '/courses/index.json', [['id' => 'courseA'], ['id' => 'courseB']]);
json_write(shop_settings_file(), ['course_prices' => ['courseA' => 30, 'courseB' => 60]]);
FamilyBridge::saveConfig('learnflow-academy', ['sku_course_map' => ['courseA' => 'alpha', 'courseB' => 'beta']]);
cart_add('courseA', 'course', '课程 A', 30);
cart_add('courseB', 'course', '课程 B', 60);
cart_add('theme1', 'product', '主题', 10);
$cartId = cart_checkout('mem_b3_1')['order_id'];
$send = static function (string $type, string $key, array $patch = []) use ($cartId): array {
    $raw = json_encode(['type' => $type, 'idempotency_key' => $key,
        'data' => $patch + ['email' => 'buyer@example.com', 'order_no' => $cartId, 'product_slug' => $cartId, 'amount' => 100]]);
    return payflow_handle_webhook($raw, hash_hmac('sha256', $raw, 'fixture'), 'fixture');
};
$baseline = pf_revenue_summary()['gross_revenue'];
check('拒绝错人、错商品、错金额、未知退款，不提前消耗回调键',
    !$send('order.paid', 'ext', ['email' => 'other@example.com'])['ok']
    && !$send('order.paid', 'ext', ['product_slug' => 'other'])['ok']
    && !$send('order.paid', 'ext', ['amount' => 99.99])['ok']
    && !$send('order.refunded', 'missing', ['order_no' => 'unknown'])['ok']);
$external = $send('order.paid', 'ext');
check('已存在的待支付订单由 Webhook 入账一次，异键重放也不重复发货', $external['ok'] && !$external['deduped']
    && !empty($send('order.paid', 'ext-retry')['deduped']) && !empty(pf_order_mark_paid($cartId)['deduped'])
    && pf_revenue_summary()['gross_revenue'] === $baseline + 100);
check('一次结算两门课和主题分别生效', (lf_enrollment_list('buyer@example.com', 'alpha')[0]['status'] ?? '') === 'active'
    && (lf_enrollment_list('buyer@example.com', 'beta')[0]['status'] ?? '') === 'active' && CommerceSystem::owns('mem_b3_1', 'theme1'));
check('拒绝重复使用支付键退款和部分金额退款', !$send('order.refunded', 'ext')['ok']
    && !$send('order.refunded', 'ext-ref', ['amount' => 10])['ok']);
FamilyBridge::saveConfig('learnflow-academy', ['sku_course_map' => []]);
check('SKU 配置变更后按原订单撤课，迟到的支付不能恢复权益', $send('order.refunded', 'ext-ref')['ok']
    && !empty($send('order.refunded', 'ext-ref')['deduped']) && !$send('order.paid', 'late')['ok']
    && (lf_enrollment_list('buyer@example.com', 'alpha')[0]['status'] ?? '') === 'revoked'
    && (lf_enrollment_list('buyer@example.com', 'beta')[0]['status'] ?? '') === 'revoked'
    && !CommerceSystem::owns('mem_b3_1', 'theme1') && !shop_course_ids_for_member('mem_b3_1')
    && pf_revenue_summary()['gross_revenue'] === $baseline);

FamilyBridge::saveConfig('payflow-commerce', ['public_url' => 'https://checkout.example.test']);
cart_add('theme1', 'product', '主题', 10);
$remote = cart_checkout('mem_b3_1');
$remoteId = $remote['order_id'];
$details = ['order_no' => $remoteId, 'product_slug' => 'theme1', 'amount' => 10];
parse_str(parse_url($remote['pay_url'], PHP_URL_QUERY), $params);
check('外部结算链接携带 SKU，金额或币种异常不能凭空创建本地单', $params['product_slug'] === 'theme1'
    && $params['order_id'] === $remoteId && !$send('order.paid', 'remote', ['amount' => 10.001] + $details)['ok']
    && !$send('order.paid', 'remote', ['currency' => 'USD'] + $details)['ok']
    && !$send('order.paid', 'remote', ['amount' => 9.99] + $details)['ok'] && !shop_native_cart($remoteId));
Database::execute("CREATE TEMP TRIGGER fail_remote BEFORE INSERT ON pf_deliveries BEGIN SELECT RAISE(ABORT, 'remote unavailable'); END");
$rolledBack = false;
try {
    $send('order.paid', 'remote', $details);
} catch (PDOException $e) {
    $rolledBack = str_contains($e->getMessage(), 'remote unavailable');
} finally {
    Database::execute('DROP TRIGGER fail_remote');
}
check('外部交付失败回滚新订单和商品授权，同键重试可完成付款', $rolledBack && !shop_native_cart($remoteId)
    && !CommerceSystem::owns('mem_b3_1', 'theme1') && $send('order.paid', 'remote', $details)['ok']
    && CommerceSystem::owns('mem_b3_1', 'theme1') && pf_revenue_summary()['gross_revenue'] === $baseline + 10);
check('外部订单不能本地假退款，收到签名退款通知后会员镜像与商品权益同步撤回', member_get('mem_b3_1')['level'] === 'pro'
    && !shop_refund_order($remoteId)['ok'] && CommerceSystem::owns('mem_b3_1', 'theme1')
    && $send('order.refunded', 'remote-refund', $details)['ok'] && member_get('mem_b3_1')['level'] === 'free'
    && !CommerceSystem::owns('mem_b3_1', 'theme1'));

// 微信交易未收到异步通知，自动查单补付，再确认异步退款。
$wxNo = pf_order_create(['email' => 'wx@example.com', 'amount' => 6.23, 'product_slug' => 'wx-course'])['order']['order_no'];
$reply = ['code_url' => 'weixin://fixture'];
check('微信 Native 下单使用分', pf_start_scan($wxNo, 'wechat_v3')['ok'] && end($calls)[1]['amount']['total'] === 623);
$reply = ['out_trade_no' => $wxNo, 'amount' => ['total' => 623, 'currency' => 'CNY'], 'mchid' => 'other', 'appid' => 'wx', 'trade_state' => 'SUCCESS', 'transaction_id' => 'WX1'];
check('微信不同商户的查单响应不能入账', pf_reconcile()['unresolved'] === 1);
$reply['mchid'] = 'm1';
check('微信漏通知自动查单补付一次', pf_reconcile()['confirmed'] === 1 && pf_reconcile()['confirmed'] === 0 && pf_entitlement_get('wx@example.com')['active']);
$beforeRepair = pf_revenue_summary();
Database::execute('DELETE FROM pf_deliveries WHERE order_no=?', [$wxNo]);
check('已付订单缺少许可证时仅补发一次，不重复入账', pf_reconcile()['deliveries_repaired'] === 1
    && pf_reconcile()['deliveries_repaired'] === 0 && pf_revenue_summary() === $beforeRepair);
$reply = ['status' => 'PROCESSING'];
check('微信受理不等于退款成功', !empty(pf_request_refund($wxNo)['processing']) && pf_entitlement_get('wx@example.com')['active']);
$reply = end($calls)[1] + ['status' => 'ABNORMAL', 'transaction_id' => 'WX1', 'refund_id' => 'WXR1'];
check('微信退款异常转人工核账，不提前撤权', pf_reconcile()['unresolved'] === 1 && pf_gateway_op($wxNo, 'refund')['state'] === 'review'
    && pf_entitlement_get('wx@example.com')['active']);
$reply['status'] = 'SUCCESS';
check('微信原单原金额确认后撤权', pf_reconcile()['confirmed'] === 1 && !pf_entitlement_get('wx@example.com')['active']);

putenv('OF_ALIPAY_SIGN_SCENE=TEST');
$due = time() + 7 * 86400;
pf_subscription_create(['id' => 'cycle', 'email' => 'cycle@example.com', 'channel' => 'alipay_rsa2', 'product_slug' => 'pro',
    'amount' => 19.95, 'plan_days' => 30, 'current_period_end' => gmdate('c', $due)]);
$url = pf_mandate_url('cycle', 'cycle@example.com');
parse_str(parse_url($url, PHP_URL_QUERY), $signParams);
$terms = json_decode($signParams['biz_content'], true);
check('签约限定本人、金额和周期', !pf_mandate_url('cycle', 'other@example.com') && $terms['period_rule_params']['period'] === 30
    && $terms['period_rule_params']['single_amount'] === '19.95');
$post = ['app_id' => 'fixture', 'external_agreement_no' => $terms['external_agreement_no'], 'agreement_no' => 'agr1',
    'notify_type' => 'dut_user_sign', 'status' => 'NORMAL', 'sign_scene' => 'TEST', 'personal_product_code' => 'CYCLE_PAY_AUTH_P'];
$post['sign'] = pf_alipay_sign($post, $private);
check('未签约不扣款', pf_subscription_process_due($due)['renewed'] === 0);
$_POST = $post;
ob_start();
PluginSystem::dispatch_api_route('payflow-commerce', 'POST', 'notify/alipay');
$ack = ob_get_clean();
$_POST = [];
check('签约回调验签后只返回支付宝要求的纯文本', $ack === 'success');
$reply = static fn($method, $biz) => match ($method) {
    'alipay.user.agreement.query' => ['code' => '10000'] + $post,
    'alipay.trade.query' => ['code' => '10000', 'out_trade_no' => $biz['out_trade_no'], 'trade_status' => 'TRADE_SUCCESS', 'trade_no' => 'RN1', 'total_amount' => '19.95'],
    default => [],
};
check('代扣超时先查单，只扣一次且续期不漂移', pf_subscription_process_due($due)['renewed'] === 0
    && pf_subscription_process_due($due + 900)['renewed'] === 1 && pf_subscription_process_due($due + 1800)['renewed'] === 0
    && count(array_filter($calls, fn($c) => $c[0] === 'alipay.trade.pay')) === 1
    && strtotime(pf_entitlement_get('cycle@example.com')['expires_at']) === $due + 30 * 86400);
$cancel = ['notify_type' => 'dut_user_unsign', 'status' => 'UNSIGN'] + $post;
$cancel['sign'] = pf_alipay_sign($cancel, $private);
$count = count($calls);
check('解约后旧通知不能恢复代扣', pf_alipay_handle_notify($cancel, $config)['ok'] && pf_alipay_handle_notify($post, $config)['ok']
    && pf_subscription_process_due($due + 30 * 86400)['renewed'] === 0 && count($calls) === $count);

// 清理
$rm = function (string $d) use (&$rm): void {
    if (!is_dir($d)) return;
    foreach (scandir($d) ?: [] as $f) {
        if ($f === '.' || $f === '..') continue;
        $p = $d . '/' . $f;
        is_dir($p) ? $rm($p) : @unlink($p);
    }
    @rmdir($d);
};
$rm($tmp);

echo "\n结果：{$pass} 通过，{$fail} 失败\n";
exit($fail > 0 ? 1 : 0);
