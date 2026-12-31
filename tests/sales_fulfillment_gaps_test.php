<?php
declare(strict_types=1);
/**
 * 二期 9 契约：销售侧交付补齐
 *   1. 实体发货状态机（pending_shipment → packed → shipped → delivered / cancelled）
 *   2. 测验 / 打卡后台入口与查询函数
 *   3. 退款与订阅联动（订单退款自动取消关联订阅、停止自动续费）
 */

require_once __DIR__ . '/../admin/config.php';
require_once __DIR__ . '/../lib/PayFlowCommerce.php';
require_once __DIR__ . '/../lib/OfferCampaignBackbone.php';
require_once __DIR__ . '/../lib/LearnFlowAcademy.php';

$pass = 0; $fail = 0;
function ok(bool $cond, string $label): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  [PASS] {$label}\n"; }
    else       { $fail++; echo "  [FAIL] {$label}\n"; }
}

echo "=== 二期 9：销售侧交付补齐 ===\n";

$tag = 'p29_' . substr(bin2hex(random_bytes(4)), 0, 6);
$email = "p29_{$tag}@example.com";
$cleanupOrders = [];
$cleanupOffers = [];
$cleanupSubs = [];
$cleanupQuizzes = [];

try {
    // ── 1. 实体发货状态机 ──
    $off1 = of_offer_save([
        'slug'         => 'phys_' . $tag,
        'title'        => '二期9 实体礼包',
        'price'        => 199.0,
        'entitlements' => [
            ['type' => 'physical_good', 'target' => 'book-kit-' . $tag],
        ],
    ]);
    $offerId1 = (string)($off1['offer']['id'] ?? '');
    if ($offerId1 !== '') $cleanupOffers[] = $offerId1;
    ok(!empty($off1['ok']), '创建含实体商品权益的 Offer');

    $ord1 = of_offer_checkout_order('phys_' . $tag, $email, ['amount' => 199.0, 'channel' => 'manual', 'auto_paid' => true]);
    $orderNo1 = (string)($ord1['order']['order_no'] ?? '');
    if ($orderNo1 !== '') $cleanupOrders[] = $orderNo1;
    ok(!empty($ord1['ok']), '实体商品 Offer 下单并履约成功');

    $ships = of_physical_shipments_list('pending_shipment', 100);
    $grantId = '';
    foreach ($ships as $s) {
        if (($s['order_no'] ?? '') === $orderNo1) { $grantId = (string)$s['id']; break; }
    }
    ok($grantId !== '', '实体商品自动生成 pending_shipment 发货记录');

    // 非法跃迁：pending_shipment 不能直接跳到 delivered
    $bad1 = of_physical_shipment_transition($grantId, 'delivered');
    ok(empty($bad1['ok']) && ($bad1['error'] ?? '') === 'invalid_shipment_transition', '拒绝非法跳步（pending_shipment → delivered）');

    // 发货无物流单号被拒
    $bad2 = of_physical_shipment_transition($grantId, 'shipped', ['carrier' => '顺丰']);
    ok(empty($bad2['ok']) && ($bad2['error'] ?? '') === 'tracking_no_required', '推进至 shipped 必须提供物流单号');

    // 正常流转：pending_shipment → packed → shipped → delivered
    $st1 = of_physical_shipment_transition($grantId, 'packed', ['operator' => 'ops']);
    ok(!empty($st1['ok']) && ($st1['status'] ?? '') === 'packed', '状态推进：pending_shipment → packed');

    $st2 = of_physical_shipment_transition($grantId, 'shipped', ['carrier' => '顺丰', 'tracking_no' => 'SF' . $tag, 'operator' => 'ops']);
    ok(!empty($st2['ok']) && ($st2['status'] ?? '') === 'shipped' && ($st2['tracking_no'] ?? '') === 'SF' . $tag, '状态推进：packed → shipped 并留存物流单号');

    $st3 = of_physical_shipment_transition($grantId, 'delivered', ['operator' => 'ops']);
    ok(!empty($st3['ok']) && ($st3['status'] ?? '') === 'delivered', '状态推进：shipped → delivered');

    // 终态不可回退
    $bad3 = of_physical_shipment_transition($grantId, 'packed');
    ok(empty($bad3['ok']) && ($bad3['error'] ?? '') === 'invalid_shipment_transition', '终态 delivered 拒绝任何回退');

    // PayFlow 工作台已挂载实体发货状态机 UI
    $pfWsSrc = file_get_contents(__DIR__ . '/../lib/PayFlowWorkspace.php');
    ok(strpos($pfWsSrc, 'shipment_transition') !== false && strpos($pfWsSrc, '实体商品发货状态机') !== false, 'PayFlowWorkspace 发货页签包含实体商品发货状态机 UI');

    // ── 2. 测验 / 打卡后台入口 ──
    $qzRes = lf_quiz_save([
        'course_slug' => 'course_' . $tag,
        'title'       => '二期9 章节测验',
        'pass_score'  => 60,
        'is_final'    => false,
        'questions'   => [
            ['q' => '1+1=?', 'options' => ['1', '2', '3'], 'answer' => '1'],
        ],
    ]);
    $quizId = (string)($qzRes['quiz_id'] ?? '');
    if ($quizId !== '') $cleanupQuizzes[] = $quizId;
    ok(!empty($qzRes['ok']) && $quizId !== '', '创建课程测验成功');

    $qList = lf_quiz_list('course_' . $tag, 20);
    ok(count($qList) === 1 && ($qList[0]['id'] ?? '') === $quizId, 'lf_quiz_list 返回已保存测验');

    $subRes = lf_quiz_submit($quizId, $email, ['1'], '测试学员');
    ok(!empty($subRes['ok']) && !empty($subRes['passed']) && (int)$subRes['score'] === 100, '测验作答自动判分并记录通过');

    $attList = lf_quiz_attempts_list($quizId, 20);
    ok(count($attList) === 1 && ($attList[0]['email'] ?? '') === $email, 'lf_quiz_attempts_list 返回学员作答记录');

    $lfWsSrc = file_get_contents(__DIR__ . '/../lib/LearnFlowWorkspace.php');
    ok(strpos($lfWsSrc, 'save_quiz') !== false && strpos($lfWsSrc, '章节测验与结业测验管理') !== false, 'LearnFlowWorkspace 包含测验管理后台入口');
    ok(strpos($lfWsSrc, 'submit_checkin') !== false && strpos($lfWsSrc, 'review_checkin') !== false, 'LearnFlowWorkspace 包含打卡补录与双点评入口');

    // ── 3. 退款与订阅联动 ──
    // 3a. 直接 PayFlow 订阅 + 同商品订单退款 → 订阅自动取消且关闭自动续费
    $prodSlug = 'pro_sub_' . $tag;
    $sub1 = pf_subscription_create([
        'email'        => $email,
        'product_slug' => $prodSlug,
        'plan_days'    => 30,
        'amount'       => 99.0,
    ]);
    $subId1 = (string)($sub1['subscription']['id'] ?? '');
    if ($subId1 !== '') $cleanupSubs[] = $subId1;
    ok(!empty($sub1['ok']) && ($sub1['subscription']['status'] ?? '') === 'active', '创建活跃订阅成功');

    $oSub = pf_order_create(['email' => $email, 'product_slug' => $prodSlug, 'amount' => 99.0, 'channel' => 'manual']);
    $oSubNo = (string)($oSub['order']['order_no'] ?? '');
    if ($oSubNo !== '') $cleanupOrders[] = $oSubNo;
    pf_order_mark_paid($oSubNo);

    $refRes = pf_order_refund($oSubNo, 'customer_requested');
    ok(!empty($refRes['ok']) && (int)($refRes['cancelled_subscriptions'] ?? 0) >= 1, '订单退款返回 cancelled_subscriptions >= 1');

    $subAfter = Database::query("SELECT status, auto_renew, cancel_reason FROM pf_subscriptions WHERE id = ? LIMIT 1", [$subId1]);
    ok(($subAfter[0]['status'] ?? '') === 'cancelled' && (int)($subAfter[0]['auto_renew'] ?? 1) === 0, '退款后关联订阅自动变为 cancelled 且 auto_renew=0');

    // 3b. Offer 含实体货未发货即退款 → 发货状态自动取消
    $ord2 = of_offer_checkout_order('phys_' . $tag, 'cancel_' . $email, ['amount' => 199.0, 'channel' => 'manual', 'auto_paid' => true]);
    $orderNo2 = (string)($ord2['order']['order_no'] ?? '');
    if ($orderNo2 !== '') $cleanupOrders[] = $orderNo2;
    pf_order_refund($orderNo2, 'cancel_before_ship');
    $cancelledShips = of_physical_shipments_list('cancelled', 100);
    $foundCancelled = false;
    foreach ($cancelledShips as $cs) {
        if (($cs['order_no'] ?? '') === $orderNo2) $foundCancelled = true;
    }
    ok($foundCancelled, '未签收实体订单退款后，发货状态自动置为 cancelled');
} finally {
    foreach ($cleanupOrders as $no) {
        try { Database::execute("DELETE FROM pf_orders WHERE order_no = ?", [$no]); } catch (\Throwable $e) {}
        try { Database::execute("DELETE FROM pf_deliveries WHERE order_no = ?", [$no]); } catch (\Throwable $e) {}
        try { Database::execute("DELETE FROM of_offer_grants WHERE order_no = ?", [$no]); } catch (\Throwable $e) {}
        try { Database::execute("DELETE FROM shipments WHERE order_id = ?", [$no]); } catch (\Throwable $e) {}
    }
    foreach ($cleanupOffers as $oid) { try { Database::execute("DELETE FROM of_offers WHERE id = ?", [$oid]); } catch (\Throwable $e) {} }
    foreach ($cleanupSubs as $sid) { try { Database::execute("DELETE FROM pf_subscriptions WHERE id = ?", [$sid]); } catch (\Throwable $e) {} }
    foreach ($cleanupQuizzes as $qid) {
        try { Database::execute("DELETE FROM lf_quizzes WHERE id = ?", [$qid]); } catch (\Throwable $e) {}
        try { Database::execute("DELETE FROM lf_quiz_attempts WHERE quiz_id = ?", [$qid]); } catch (\Throwable $e) {}
    }
    try { Database::execute("DELETE FROM pf_entitlements WHERE email LIKE ?", ["%{$tag}%"]); } catch (\Throwable $e) {}
}

echo "\n结果：{$pass} 通过，{$fail} 失败\n";
exit($fail > 0 ? 1 : 0);
