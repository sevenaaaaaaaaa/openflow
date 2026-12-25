<?php
declare(strict_types=1);
/**
 * PayFlow 跨站一行嵌入收银台公共 API（P1-G4）
 *   GET  /api/payflow-embed.php?action=catalog
 *   POST /api/payflow-embed.php?action=create   { product_slug, email, amount, channel, ref_code, coupon_code }
 *   GET  /api/payflow-embed.php?action=status&order_no=...
 */
require_once __DIR__ . '/../admin/config.php';
require_once __DIR__ . '/../lib/PayFlowCommerce.php';
require_once __DIR__ . '/../lib/PayFlowChannels.php';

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
    echo json_encode([
        'ok'       => true,
        'site_url' => $siteUrl,
        'channels' => $channels,
        'embed_js' => $siteUrl . '/assets/payflow-embed.js',
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($action === 'status') {
    $orderNo = trim((string)($_GET['order_no'] ?? ''));
    if ($orderNo === '') { http_response_code(400); echo json_encode(['ok' => false, 'error' => '缺少 order_no']); exit; }
    pf_commerce_ensure();
    $rows = Database::query("SELECT order_no, status, amount, currency, product_slug, channel, paid_at FROM pf_orders WHERE order_no = ? LIMIT 1", [$orderNo]);
    if (!$rows) { http_response_code(404); echo json_encode(['ok' => false, 'error' => '订单不存在']); exit; }
    echo json_encode(['ok' => true, 'order' => $rows[0]], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($action === 'create' && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $product = trim((string)($body['product_slug'] ?? ''));
    $email   = trim((string)($body['email'] ?? ''));
    $amount  = (float)($body['amount'] ?? 0);
    if ($product === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || $amount <= 0) {
        http_response_code(422);
        echo json_encode(['ok' => false, 'error' => '请填写合法的商品标识、邮箱与金额'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $ord = pf_order_create([
        'email'        => $email,
        'product_slug' => $product,
        'amount'       => $amount,
        'currency'     => (string)($body['currency'] ?? 'CNY'),
        'channel'      => (string)($body['channel'] ?? 'manual'),
        'coupon_code'  => trim((string)($body['coupon_code'] ?? '')),
        'ref_code'     => trim((string)($body['ref_code'] ?? '')),
        'meta'         => ['via' => 'payflow_embed_js'],
    ]);
    if (empty($ord['ok'])) {
        http_response_code(422);
        echo json_encode($ord, JSON_UNESCAPED_UNICODE);
        exit;
    }
    echo json_encode([
        'ok'           => true,
        'order_no'     => $ord['order_no'],
        'amount'       => $ord['amount'],
        'currency'     => $ord['currency'] ?? 'CNY',
        'checkout_url' => $siteUrl . '/cart?order_no=' . urlencode((string)$ord['order_no']),
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

http_response_code(400);
echo json_encode(['ok' => false, 'error' => '不支持的 action'], JSON_UNESCAPED_UNICODE);
