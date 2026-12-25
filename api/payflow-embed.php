<?php
declare(strict_types=1);
/**
 * PayFlow 跨站一行嵌入收银台公共 API（P1-G4 + Step 1/4 全品类 Offer 与战役归因接入）
 *   GET  /api/payflow-embed.php?action=catalog
 *   POST /api/payflow-embed.php?action=create   { offer_id|product_slug, campaign_id|utm_campaign, email, amount, channel, ref_code, coupon_code }
 *   GET  /api/payflow-embed.php?action=status&order_no=...
 */
require_once __DIR__ . '/../admin/config.php';
require_once __DIR__ . '/../lib/PayFlowCommerce.php';
require_once __DIR__ . '/../lib/PayFlowChannels.php';
require_once __DIR__ . '/../lib/OfferCampaignBackbone.php';

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, X-Requested-With');
header('Cache-Control: no-store');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

$ip = (string)($_SERVER['REMOTE_ADDR'] ?? 'embed');
$rl = pf_rate_limit_check('embed:' . $ip, 60, 60);
if (empty($rl['allowed'])) {
    http_response_code(429);
    echo json_encode(['ok' => false, 'error' => '请求过于频繁，请稍后再试'], JSON_UNESCAPED_UNICODE);
    exit;
}

$raw = (string)file_get_contents('php://input');
$body = json_decode($raw, true);
if (!is_array($body)) $body = $_POST;
$action = (string)($_GET['action'] ?? ($body['action'] ?? 'catalog'));
$siteUrl = function_exists('site_config_get') ? rtrim((string)site_config_get('site_url', ''), '/') : '';

if ($action === 'catalog') {
    $channels = function_exists('pf_channels_public_list') ? pf_channels_public_list() : ['manual'];
    $offers = [];
    try {
        foreach (of_offer_list(['status' => 'active'], 60) as $of) {
            $offers[] = [
                'id'           => $of['id'],
                'slug'         => $of['slug'],
                'title'        => $of['title'],
                'category'     => $of['category'],
                'price'        => $of['price'],
                'currency'     => $of['currency'],
                'billing_mode' => $of['billing_mode'],
                'entitlements' => $of['entitlements'],
            ];
        }
    } catch (\Throwable $e) {}
    echo json_encode([
        'ok'       => true,
        'site_url' => $siteUrl,
        'channels' => $channels,
        'offers'   => $offers,
        'embed_js' => $siteUrl . '/assets/payflow-embed.js',
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($action === 'status') {
    $orderNo = trim((string)($_GET['order_no'] ?? ''));
    if ($orderNo === '') { http_response_code(400); echo json_encode(['ok' => false, 'error' => '缺少 order_no']); exit; }
    pf_commerce_ensure();
    $rows = Database::query("SELECT order_no, status, amount, currency, product_slug, offer_id, campaign_id, channel, paid_at FROM pf_orders WHERE order_no = ? LIMIT 1", [$orderNo]);
    if (!$rows) { http_response_code(404); echo json_encode(['ok' => false, 'error' => '订单不存在']); exit; }
    echo json_encode(['ok' => true, 'order' => $rows[0]], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($action === 'create' && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $offerKey   = trim((string)($body['offer_id'] ?? ($body['offer_slug'] ?? '')));
    $product    = trim((string)($body['product_slug'] ?? $offerKey));
    $campaignId = trim((string)($body['campaign_id'] ?? ($body['utm_campaign'] ?? '')));
    $email      = trim((string)($body['email'] ?? ''));
    $amount     = (float)($body['amount'] ?? 0);
    $couponCode = trim((string)($body['coupon_code'] ?? ''));
    $refCode    = trim((string)($body['ref_code'] ?? ''));
    $channel    = (string)($body['channel'] ?? 'manual');

    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        http_response_code(422);
        echo json_encode(['ok' => false, 'error' => '请填写合法的收货/开通权益邮箱'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    // 优先走统一 Offer 服务端权威定价（防前端篡改金额，同时全品类自动履约）
    $matchedOffer = null;
    try {
        $lookup = $offerKey !== '' ? $offerKey : $product;
        if ($lookup !== '') $matchedOffer = of_offer_get($lookup);
    } catch (\Throwable $e) {}

    if ($matchedOffer) {
        $ord = of_offer_checkout_order((string)$matchedOffer['id'], $email, [
            'campaign_id' => $campaignId,
            'channel'     => $channel,
            'coupon_code' => $couponCode,
            'ref_code'    => $refCode,
        ]);
    } else {
        if ($product === '' || $amount <= 0) {
            http_response_code(422);
            echo json_encode(['ok' => false, 'error' => '请填写合法的商品标识、邮箱与金额'], JSON_UNESCAPED_UNICODE);
            exit;
        }
        $ord = pf_order_create([
            'email'        => $email,
            'product_slug' => $product,
            'campaign_id'  => $campaignId,
            'amount'       => $amount,
            'currency'     => (string)($body['currency'] ?? 'CNY'),
            'channel'      => $channel,
            'coupon_code'  => $couponCode,
            'ref_code'     => $refCode,
            'meta'         => ['via' => 'payflow_embed_js'],
        ]);
    }

    if (empty($ord['ok'])) {
        http_response_code(422);
        echo json_encode($ord, JSON_UNESCAPED_UNICODE);
        exit;
    }
    $orderObj = is_array($ord['order'] ?? null) ? $ord['order'] : $ord;
    $orderNo = (string)($orderObj['order_no'] ?? '');
    echo json_encode([
        'ok'           => true,
        'order_no'     => $orderNo,
        'offer_id'     => (string)($orderObj['offer_id'] ?? ($matchedOffer['id'] ?? '')),
        'campaign_id'  => (string)($orderObj['campaign_id'] ?? $campaignId),
        'amount'       => round((float)($orderObj['amount'] ?? $amount), 2),
        'currency'     => (string)($orderObj['currency'] ?? 'CNY'),
        'status'       => (string)($orderObj['status'] ?? 'pending'),
        'checkout_url' => $siteUrl . '/cart?order_no=' . urlencode($orderNo),
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

http_response_code(400);
echo json_encode(['ok' => false, 'error' => '不支持的 action'], JSON_UNESCAPED_UNICODE);
