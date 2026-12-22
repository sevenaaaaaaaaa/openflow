<?php
declare(strict_types=1);
/**
 * 购物车系统 — A2 商业化核心
 *
 * 能力：多商品统一结算 · 优惠码 · 单笔支付 · 会员折扣
 * 存储：SESSION（短期）+ JSON（持久化订单）
 * 依赖：ShopSystem（订单）、CouponSystem（优惠码）、PaymentChannel（支付）
 */

// ─── 购物车 SESSION 管理 ───

function cart_session_key(): string {
    if (session_status() !== PHP_SESSION_ACTIVE) @session_start();
    return $_SESSION['cart_key'] ?? 'default';
}

function cart_get(): array {
    if (session_status() !== PHP_SESSION_ACTIVE) @session_start();
    $key = cart_session_key();
    return $_SESSION['cart'][$key] ?? ['items' => [], 'coupon' => '', 'updated_at' => ''];
}

function cart_save(array $cart): void {
    if (session_status() !== PHP_SESSION_ACTIVE) @session_start();
    $key = cart_session_key();
    $cart['updated_at'] = date('Y-m-d H:i:s');
    $_SESSION['cart'][$key] = $cart;
}

function cart_clear(): void {
    if (session_status() !== PHP_SESSION_ACTIVE) @session_start();
    $key = cart_session_key();
    unset($_SESSION['cart'][$key]);
}

// ─── 购物车操作 ───

/**
 * 添加商品到购物车
 * @param string $itemId   商品ID（课程ID/模板ID等）
 * @param string $type     商品类型（course/template/skill/plugin）
 * @param string $name     商品名称
 * @param float  $price    单价
 * @param int    $qty      数量
 */
function cart_add(string $itemId, string $type, string $name, float $price, int $qty = 1): array {
    $cart = cart_get();
    $found = false;
    foreach ($cart['items'] as &$item) {
        if ($item['id'] === $itemId && $item['type'] === $type) {
            $item['qty'] += $qty;
            $found = true;
            break;
        }
    }
    unset($item);
    if (!$found) {
        $cart['items'][] = [
            'id'    => $itemId,
            'type'  => $type,
            'name'  => $name,
            'price' => $price,
            'qty'   => $qty,
        ];
    }
    cart_save($cart);
    return ['ok' => true, 'cart' => $cart];
}

/**
 * 更新购物车商品数量
 */
function cart_update_qty(string $itemId, string $type, int $qty): array {
    $cart = cart_get();
    if ($qty <= 0) {
        $cart['items'] = array_values(array_filter($cart['items'], fn($i) => !($i['id'] === $itemId && $i['type'] === $type)));
    } else {
        foreach ($cart['items'] as &$item) {
            if ($item['id'] === $itemId && $item['type'] === $type) {
                $item['qty'] = $qty;
                break;
            }
        }
        unset($item);
    }
    cart_save($cart);
    return ['ok' => true, 'cart' => $cart];
}

/**
 * 移除购物车商品
 */
function cart_remove(string $itemId, string $type): array {
    $cart = cart_get();
    $cart['items'] = array_values(array_filter($cart['items'], fn($i) => !($i['id'] === $itemId && $i['type'] === $type)));
    cart_save($cart);
    return ['ok' => true, 'cart' => $cart];
}

/**
 * 应用优惠码
 */
function cart_apply_coupon(string $code, ?array $member = null): array {
    if (!function_exists('coupon_validate')) return ['ok' => false, 'error' => '优惠码系统不可用'];
    $cart = cart_get();
    if (empty($cart['items'])) return ['ok' => false, 'error' => '购物车为空'];
    $subtotal = cart_subtotal($cart);
    $result = coupon_validate($member, $code, $subtotal);
    if (!$result['ok']) return $result;
    $cart['coupon'] = $code;
    cart_save($cart);
    return ['ok' => true, 'cart' => $cart, 'discount' => $result['discount'] ?? 0];
}

/**
 * 移除优惠码
 */
function cart_remove_coupon(): array {
    $cart = cart_get();
    $cart['coupon'] = '';
    cart_save($cart);
    return ['ok' => true, 'cart' => $cart];
}

// ─── 价格计算 ───

function cart_subtotal(array $cart): float {
    $total = 0;
    foreach ($cart['items'] as $item) {
        $total += ($item['price'] ?? 0) * ($item['qty'] ?? 1);
    }
    return round($total, 2);
}

function cart_discount(array $cart, ?array $member = null): float {
    $code = $cart['coupon'] ?? '';
    if (empty($code)) return 0;
    if (!function_exists('coupon_validate')) return 0;
    $subtotal = cart_subtotal($cart);
    $result = coupon_validate($member, $code, $subtotal);
    return ($result['ok'] ?? false) ? (float)($result['discount'] ?? 0) : 0;
}

function cart_total(array $cart, ?array $member = null): float {
    $subtotal = cart_subtotal($cart);
    $discount = cart_discount($cart, $member);
    // 会员折扣（如果会员有专属折扣率）
    $memberDiscount = 0;
    if ($member && function_exists('member_shop_plan')) {
        $plan = member_shop_plan($member);
        if ($plan && ($plan['discount_rate'] ?? 0) > 0) {
            $memberDiscount = round($subtotal * $plan['discount_rate'], 2);
        }
    }
    return round(max(0, $subtotal - $discount - $memberDiscount), 2);
}

function cart_summary(?array $member = null): array {
    $cart = cart_get();
    $subtotal = cart_subtotal($cart);
    $discount = cart_discount($cart, $member);
    $total = cart_total($cart, $member);
    return [
        'items'       => $cart['items'],
        'coupon'      => $cart['coupon'] ?? '',
        'subtotal'    => $subtotal,
        'discount'    => $discount,
        'total'       => $total,
        'item_count'  => array_sum(array_column($cart['items'], 'qty')),
    ];
}

// 购物车来自浏览器；交付前按目录重新核价，价格变动需买家重新确认。
function cart_catalog_price(array &$item): ?float {
    unset($item['grant']);
    if ($item['type'] === 'course') {
        require_once __DIR__ . '/ShopSystem.php';
        $settings = shop_settings();
        $id = $item['id'];
        if (!in_array($id, array_column(json_read(DATA_DIR . '/courses/index.json'), 'id'), true)) return null;
        $price = $settings['course_prices'][$id] ?? null;
        $promo = $settings['course_promos'][$id] ?? [];
        if (empty($promo['price'])) $promo = [];
    } else {
        require_once __DIR__ . '/CommerceSystem.php';
        $product = CommerceSystem::getProduct($item['id']);
        if (!$product || $product['status'] !== 'published') return null;
        if ($item['type'] !== 'product' && $item['type'] !== $product['type']) return null;
        // 只保存交付所需的目录字段，后续改价、下架不改变已购期限。
        $item['grant'] = [
            'type' => $product['type'], 'asset_id' => $product['asset_id'] ?? '',
            'pricing' => array_intersect_key($product['pricing'] ?? [], ['mode' => true, 'period' => true]),
        ];
        $price = $product['pricing']['price'] ?? null;
        $promo = $product['promo'] ?? [];
    }
    if (isset($promo['price']) && (empty($promo['start']) || strtotime($promo['start']) <= time())
        && (empty($promo['end']) || strtotime($promo['end']) >= time())) $price = $promo['price'];
    return is_numeric($price) && $price >= 0 ? round((float)$price, 2) : null;
}

// ─── 结算（创建订单） ───

/**
 * 购物车结算 → 创建订单 + 发起支付
 * @param string $memberId 会员ID
 * @param string $method   支付方式（xfpay/wechat/alipay）
 */
function cart_checkout(string $memberId, string $method = ''): array {
    $cart = cart_get();
    if (empty($cart['items'])) return ['ok' => false, 'error' => '购物车为空'];
    foreach ($cart['items'] as &$item) {
        if ($item['qty'] < 1 || cart_catalog_price($item) !== (float)$item['price']) {
            return ['ok' => false, 'error' => '商品已下架或价格已变，请重新加入购物车'];
        }
    }
    unset($item);

    $member = function_exists('member_get') ? member_get($memberId) : null;
    $total = cart_total($cart, $member);
    if ($total < 0) return ['ok' => false, 'error' => '订单金额异常'];

    // 创建订单（复用 ShopSystem 的订单格式）
    // 微信 out_trade_no 上限为 32 字符，会员身份单独保存在订单内。
    $orderId = 'cart_' . bin2hex(random_bytes(12));
    $single = count($cart['items']) === 1 ? $cart['items'][0] : null;
    $email = strtolower(trim((string)($member['email'] ?? '')));
    if ($total > 0 && $member && $email === '') return ['ok' => false, 'error' => '请先补充会员邮箱'];
    $sku = $single['id'] ?? $orderId;
    $order = [
        'id'              => $orderId,
        'member_id'       => $memberId,
        'email'           => $email,
        'product_slug'    => $sku,
        'amount'          => $total,
        'goods_title'     => $single['name'] ?? '购物车订单',
        'type'            => 'cart',
        'items'           => $cart['items'],
        'subtotal'        => cart_subtotal($cart),
        'discount'        => cart_discount($cart, $member),
        'coupon'          => $cart['coupon'] ?? '',
        'total'           => $total,
        'currency'        => 'CNY',
        'status'          => 'pending',
        'payment_method'  => $method,
        'created_at'      => date('Y-m-d H:i:s'),
    ];

    // 持久化订单
    $ordersFile = DATA_DIR . '/shop/orders.json';
    if (!json_update($ordersFile, static fn(array $orders) => [...$orders, $order])['ok']) {
        return ['ok' => false, 'error' => '订单保存失败'];
    }

    // 优先走 Platform v3 billing 能力槽（如已启用 PayFlow 插件；未配置/离线自动回退原生渠道）
    if ($total > 0 && class_exists('CapabilityProvider') && CapabilityProvider::has('billing')) {
        $bill = CapabilityProvider::dispatch('billing', 'checkout', [
            'order_id'  => $orderId,
            'member_id' => $memberId,
            'email'     => $email,
            'product_slug' => $sku,
            'channel'   => ['alipay' => 'alipay_rsa2', 'wechat' => 'wechat_v3'][$method] ?? $method,
            'amount'    => $total,
            'title'     => count($cart['items']) === 1 ? (string)($cart['items'][0]['name'] ?? '购物车订单') : ('购物车订单（' . count($cart['items']) . '件）'),
            'items'     => $cart['items'],
            'source'    => 'cart',
        ]);
        $billData = is_array($bill['data'] ?? null) ? $bill['data'] : [];
        $payUrl = (string)($billData['pay_url'] ?? $billData['url'] ?? '');
        if (!empty($bill['ok']) && $payUrl !== '') {
            cart_clear();
            return ['ok' => true, 'order_id' => $orderId, 'pay_url' => $payUrl, 'total' => $total, 'provider' => $bill['provider']];
        }
    }

    // 发起支付（复用 ShopSystem 的支付通道）
    if ($total > 0 && $method && function_exists('payment_channel_create')) {
        $payResult = payment_channel_create($method, $order);
        if (!empty($payResult['pay_url'])) {
            cart_clear();
            return ['ok' => true, 'order_id' => $orderId, 'pay_url' => $payResult['pay_url'], 'total' => $total];
        }
    }

    // 金额为 0 的订单直接完成（免费）
    if ($total == 0) {
        cart_mark_completed($orderId, $memberId, $cart);
        cart_clear();
        return ['ok' => true, 'order_id' => $orderId, 'total' => 0, 'free' => true];
    }

    // 非免费单：订单已创建即清空购物车（防止重复下单；支付失败可从订单页重新发起支付）
    cart_clear();
    return ['ok' => true, 'order_id' => $orderId, 'total' => $total];
}

/**
 * 支付成功后标记订单完成 + 交付商品
 */
function cart_mark_completed(string $orderId, string $memberId, array $cart): void {
    // 更新订单状态
    $ordersFile = DATA_DIR . '/shop/orders.json';
    $orders = json_read($ordersFile);
    foreach ($orders as &$o) {
        if ($o['id'] === $orderId) {
            $o['status'] = 'paid';
            $o['paid_at'] = date('Y-m-d H:i:s');
            break;
        }
    }
    unset($o);
    json_write($ordersFile, $orders);

    // 交付商品（根据类型调用对应系统）
    foreach ($cart['items'] as $item) {
        switch ($item['type'] ?? '') {
            case 'course':
                // 课程：调用 ShopSystem 的 mark_paid
                if (function_exists('shop_mark_paid')) shop_mark_paid($orderId, 'cart');
                break;
            case 'template':
            case 'skill':
            case 'plugin':
                // Skill/模板/插件：记录购买
                $purchasesFile = DATA_DIR . '/shop/purchases.json';
                $purchases = json_read($purchasesFile);
                $purchases[] = [
                    'member_id' => $memberId,
                    'item_id'   => $item['id'],
                    'type'      => $item['type'],
                    'order_id'  => $orderId,
                    'purchased_at' => date('Y-m-d H:i:s'),
                ];
                json_write($purchasesFile, $purchases);
                break;
        }
    }

    // 使用优惠码
    $couponCode = $cart['coupon'] ?? '';
    if ($couponCode && function_exists('coupon_by_code') && function_exists('coupon_mark_used')) {
        $coupon = coupon_by_code($couponCode);
        if ($coupon) coupon_mark_used($coupon['id'], $memberId, $orderId);
    }

    // 清空购物车
    cart_clear();
}

// ─── 购物车状态查询 ───

function cart_is_empty(): bool {
    $cart = cart_get();
    return empty($cart['items']);
}

function cart_item_count(): int {
    $cart = cart_get();
    return array_sum(array_column($cart['items'], 'qty'));
}
