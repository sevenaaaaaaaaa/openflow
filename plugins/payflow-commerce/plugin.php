<?php
declare(strict_types=1);
/**
 * 芭乐 Pay PayFlow · 原生商业收口插件（Platform v3 · Batch 3 整合版）
 *
 * 唯一真源收编至 OpenFlow SQLite（lib/PayFlowCommerce.php），完成全五件商业闭环：
 *  1. 四通道收款（manual / alipay_rsa2 / wechat_v3 / crypto）+ 优惠券/兑换券 + 订单确认与退款撤权
 *  2. 订阅到期自动续费单 + 扣款失败 1/3/5 天阶梯重试 + 宽限期自动降级
 *  3. 推荐归因 → 佣金冻结/解冻 → 提现审批 + /partner 推广伙伴业绩页
 *  4. 虚拟货自动发货（HMAC-SHA256 签名限时下载 / License Key / 电子发票号）
 *  5. 严格兼容原 HMAC-SHA256 Webhook 契约 + 6 个 MCP 工具 + 按 API Key 限流
 */
if (!class_exists('PluginSystem')) return;

require_once __DIR__ . '/../../lib/FamilyBridge.php';
require_once __DIR__ . '/../../lib/EventBus.php';
require_once __DIR__ . '/../../lib/CapabilityProvider.php';
require_once __DIR__ . '/../../lib/PayFlowCommerce.php';
require_once __DIR__ . '/../../lib/PayFlowChannels.php';
require_once __DIR__ . '/../../lib/PayFlowUnifiedSub.php';
require_once __DIR__ . '/../../lib/PayFlowExceptions.php';
require_once __DIR__ . '/../../lib/PayFlowFinance.php';
require_once __DIR__ . '/../../lib/PayFlowReadiness.php';

$PID = 'payflow-commerce';

/** @deprecated 影子文件路径仅保留兼容镜像，唯一真源已收编至 SQLite pf_orders / pf_entitlements */
function payflow_ledger_file(): string {
    return DATA_DIR . '/plugins/payflow-commerce/ledger.json';
}

function payflow_entitlements_file(): string {
    return DATA_DIR . '/plugins/payflow-commerce/entitlements.json';
}

function payflow_receive_order(string $event, string $key, string $no, string $email, string $sku, array $data, string $level, string $ref): array {
    $currency = strtoupper(trim((string)($data['currency'] ?? 'CNY')));
    $amount = $data['amount'] ?? null;
    if (!$no || trim($no) !== $no || !filter_var($email, FILTER_VALIDATE_EMAIL) || trim($sku) === '' || trim($sku) !== $sku
        || !is_numeric($amount) || !preg_match('/^\d+(?:\.\d{1,2})?$/D', (string)$amount) || !is_finite((float)$amount)) {
        return ['ok' => false, 'status' => 400, 'error' => 'invalid_order_data'];
    }
    $amount = (float)$amount;
    $fingerprint = hash('sha256', json_encode([$event, $no, $email, $sku, $amount, $currency]));
    pf_commerce_ensure();
    return txn_run(static function () use ($event, $key, $fingerprint, $no, $email, $sku, $amount, $currency, $level, $ref, $data) {
        $conflict = ['ok' => false, 'status' => 409, 'error' => 'order_conflict'];
        $receipt = Database::query('SELECT fingerprint FROM pf_order_receipts WHERE event_key=?', [$key])[0] ?? null;
        if ($receipt) {
            return $receipt['fingerprint'] === $fingerprint
                ? ['ok' => true, 'status' => 200, 'event' => $event, 'deduped' => true] : $conflict;
        }
        $order = Database::query('SELECT * FROM pf_orders WHERE order_no=?', [$no])[0] ?? null;
        if (pf_gateway_op($no, 'payment')) return $conflict;
        $paid = $event === 'order.paid';
        $expected = $order;
        if (!$order) {
            if (!$paid || $currency !== 'CNY') return $conflict;
            // 外部收银台只在商城留有购物车快照，不能把它当独立上游订单。
            if (str_starts_with($no, 'cart_')) {
                foreach (json_read(DATA_DIR . '/shop/orders.json') as $cart) {
                    if (($cart['id'] ?? '') === $no) { $expected = $cart; break; }
                }
                if (($expected['status'] ?? '') !== 'pending') return $conflict;
            }
        }
        if ($expected && ($expected['email'] !== $email || $expected['product_slug'] !== $sku
            || (float)($expected['total'] ?? $expected['amount']) !== $amount || $expected['currency'] !== $currency
            || !in_array($expected['status'], $paid ? ['pending', 'paid'] : ['paid', 'refunded'], true))) return $conflict;

        // 与订单同一事务，交付异常时连同回执一起回滚。
        Database::execute('INSERT INTO pf_order_receipts(event_key, fingerprint) VALUES (?, ?)', [$key, $fingerprint]);
        if (!$order) {
            pf_order_create(['order_no' => $no, 'email' => $email, 'product_slug' => $sku, 'amount' => $amount, 'ref_code' => $ref]);
        }
        $result = $paid ? pf_order_mark_paid($no, ['level' => $level, 'expires_at' => $data['expires_at'] ?? ''])
            : pf_order_refund($no, (string)($data['reason'] ?? ''));
        if (!$result['ok']) throw new RuntimeException($result['error']);
        if ($paid && !$result['deduped']) {
            Database::execute("INSERT INTO pf_gateway_ops(order_no, kind, merchant, state) VALUES (?, 'external', 'payflow', 'confirmed')", [$no]);
        }
        $state = pf_entitlement_get($email);
        if ($paid && !$result['deduped']) payflow_mirror_member($state);
        return ['ok' => true, 'status' => 200, 'event' => $event, 'deduped' => $result['deduped'], 'entitlement' => $state];
    });
}

/**
 * 校验 PayFlow Webhook HMAC 签名并执行权益状态机更新（SQLite 真源 + 兼容镜像 + EventBus）
 *
 * @return array{ok:bool,status:int,deduped?:bool,event?:string,entitlement?:array<string,mixed>,error?:string}
 */
function payflow_handle_webhook(string $rawBody, string $signatureHeader, string $secret, string $eventHeader = '', string $idemHeader = ''): array {
    if ($secret === '') {
        return ['ok' => false, 'status' => 503, 'error' => 'PayFlow webhook_secret 未配置'];
    }
    $sig = trim($signatureHeader);
    if (str_starts_with($sig, 'sha256=')) $sig = substr($sig, 7);
    $expect = hash_hmac('sha256', $rawBody, $secret);
    if ($sig === '' || !hash_equals($expect, $sig)) {
        return ['ok' => false, 'status' => 401, 'error' => 'HMAC 签名校验失败'];
    }

    $env = json_decode($rawBody, true);
    if (!is_array($env)) {
        return ['ok' => false, 'status' => 400, 'error' => '无效的 JSON 载荷'];
    }

    $eventType = (string)($env['type'] ?? $env['event'] ?? $eventHeader);
    $idemKey   = (string)($env['idempotency_key'] ?? $idemHeader ?: ('pf_' . hash('sha256', $rawBody)));
    $data      = is_array($env['data'] ?? null) ? $env['data'] : [];
    $subject   = is_array($env['subject'] ?? null) ? $env['subject'] : [];
    $email     = strtolower(trim((string)($subject['email'] ?? $data['email'] ?? '')));
    $orderNo   = (string)($data['order_no'] ?? $data['id'] ?? '');
    $product   = (string)($data['product_slug'] ?? $data['product_id'] ?? $data['product'] ?? 'default');
    $amount    = (float)($data['amount'] ?? 0);
    $refCode   = trim((string)($data['ref_code'] ?? $subject['ref_code'] ?? ''));

    $cfg = FamilyBridge::config('payflow-commerce');
    $skuMap = is_array($cfg['sku_level_map'] ?? null) ? $cfg['sku_level_map'] : [];
    $mappedLevel = (string)($skuMap[$product] ?? 'pro');

    if (in_array($eventType, ['order.paid', 'order.refunded'], true)) {
        if (!isset($data['product_slug']) && !isset($data['product_id']) && !isset($data['product'])) {
            return ['ok' => false, 'status' => 400, 'error' => 'missing_product'];
        }
        return payflow_receive_order($eventType, $idemKey, $orderNo, $email, $product, $data, $mappedLevel, $refCode);
    }

    // ① 幂等去重 + 写入兼容台账
    $isDup = false;
    json_update(payflow_ledger_file(), function (array $ledger) use ($idemKey, $eventType, $orderNo, $email, $product, $amount, &$isDup): array {
        foreach ($ledger as $row) {
            if (is_array($row) && (string)($row['idempotency_key'] ?? '') === $idemKey) {
                $isDup = true;
                return $ledger;
            }
        }
        array_unshift($ledger, [
            'idempotency_key' => $idemKey,
            'event'           => $eventType,
            'order_no'        => $orderNo,
            'email'           => $email,
            'product'         => $product,
            'amount'          => $amount,
            'received_at'     => date('c'),
        ]);
        return array_slice($ledger, 0, 500);
    });
    if ($isDup) {
        return ['ok' => true, 'status' => 200, 'deduped' => true, 'event' => $eventType];
    }

    // ② 权益状态机：同步写入 SQLite pf_entitlements / pf_orders（真源）+ 兼容镜像 + members/index.json
    $grantEvents  = ['subscription.created', 'subscription.renewed', 'subscription.active'];
    $revokeEvents = ['subscription.canceled', 'subscription.expired'];

    $entState = null;
    if ($email !== '' && (in_array($eventType, $grantEvents, true) || in_array($eventType, $revokeEvents, true))) {
        $active = in_array($eventType, $grantEvents, true);
        $newLevel = $active ? $mappedLevel : 'free';
        $entState = [
            'email'      => $email,
            'active'     => $active,
            'level'      => $newLevel,
            'product'    => $product,
            'order_no'   => $orderNo,
            'last_event' => $eventType,
            'expires_at' => (string)($data['expires_at'] ?? ''),
            'updated_at' => date('c'),
        ];
        pf_entitlement_put($entState);

        payflow_mirror_member($entState);
    }

    // ③ 向 EventBus 广播标准化 CloudEvents 事件
    $busType = match ($eventType) {
        'subscription.created', 'subscription.renewed', 'subscription.active',
        'subscription.canceled', 'subscription.expired'             => 'commerce.subscription.updated',
        default                                                     => 'commerce.' . preg_replace('/[^a-z0-9._-]/i', '_', $eventType),
    };
    EventBus::publish($busType, [
        'order_no' => $orderNo,
        'email'    => $email,
        'product'  => $product,
        'amount'   => $amount,
        'level'    => $entState['level'] ?? '',
        'ref_code' => $refCode,
        'raw_type' => $eventType,
    ], 'plugin:payflow-commerce', $idemKey);

    return ['ok' => true, 'status' => 200, 'deduped' => false, 'event' => $eventType, 'entitlement' => $entState ?? []];
}

function payflow_mirror_member(array $state): void {
    json_update(payflow_entitlements_file(), static function (array $map) use ($state): array {
        $map[$state['email']] = $state;
        return $map;
    });
    $file = DATA_DIR . '/members/index.json';
    if (!is_file($file)) return;
    json_update($file, static function (array $members) use ($state): array {
        foreach ($members as &$member) {
            if (strtolower((string)($member['email'] ?? '')) === $state['email']) {
                $member['level'] = $state['level'];
                $member['updated_at'] = date('Y-m-d H:i:s');
                break;
            }
        }
        return $members;
    });
}

// 外部付款也可能由商城后台退款，只有原授权仍属于该订单才同步降级。
EventBus::subscribe('commerce.refunded', static function (array $event): void {
    $data = $event['data'];
    if (empty($data['email']) || empty($data['order_no'])) return;
    $mirror = json_read(payflow_entitlements_file())[$data['email']] ?? [];
    if (($mirror['order_no'] ?? '') !== $data['order_no']) return;
    $state = pf_entitlement_get($data['email']);
    if (($state['order_no'] ?? '') === $data['order_no'] && !$state['active']) payflow_mirror_member($state);
}, 'payflow-commerce');

PluginSystem::register_admin_menu([
    'id'    => $PID,
    'label' => 'PayFlow 收款与订阅',
    'area'  => 'sales',
    'group' => '交易',
    'badge' => 'Flow',
    'sort'  => 10,
]);

// 接管 billing 能力槽（priority=50 > native 10）
CapabilityProvider::register('billing', $PID, function (string $action, array $payload) use ($PID): array {
    $cfg = FamilyBridge::config($PID);
    if ($action === 'entitlement') {
        return ['ok' => true, 'data' => pf_entitlement_get((string)($payload['email'] ?? ''))];
    }
    if ($action === 'ledger') {
        $limit = max(1, min(200, (int)($payload['limit'] ?? 50)));
        pf_commerce_ensure();
        $ledger = Database::query("SELECT order_no, email, product_slug AS product, amount, status AS event, updated_at AS received_at FROM pf_orders ORDER BY updated_at DESC LIMIT {$limit}");
        if (!$ledger) $ledger = json_read(payflow_ledger_file());
        return ['ok' => true, 'data' => array_slice($ledger, 0, $limit)];
    }
    if ($action === 'entitlements') {
        return ['ok' => true, 'data' => pf_entitlement_list(200)];
    }
    if ($action === 'revenue_summary') {
        return ['ok' => true, 'data' => pf_revenue_summary()];
    }
    if ($action === 'checkout') {
        $publicUrl = rtrim((string)($cfg['public_url'] ?? ''), '/');
        $upstream = rtrim((string)($cfg['upstream'] ?? ''), '/');
        if ($upstream !== '') {
            $res = FamilyBridge::request($PID, 'POST', '/api/v1/checkout', $payload, [
                'base_url' => $upstream,
                'token'    => (string)($cfg['api_key'] ?? ''),
                'timeout'  => 5,
            ]);
            if (!empty($res['ok']) && is_array($res['data'] ?? null)) {
                $url = (string)($res['data']['pay_url'] ?? $res['data']['checkout_url'] ?? $res['data']['url'] ?? '');
                if ($url !== '') return ['ok' => true, 'pay_url' => $url, 'url' => $url, 'data' => $res['data']];
            }
        }
        if ($publicUrl !== '') {
            $qs = http_build_query(array_filter([
                'order_id' => (string)($payload['order_id'] ?? ''),
                'product_slug' => (string)($payload['product_slug'] ?? ''),
                'amount'   => isset($payload['amount']) ? (string)$payload['amount'] : '',
                'title'    => (string)($payload['title'] ?? ''),
                'email'    => (string)($payload['email'] ?? ''),
                'source'   => (string)($payload['source'] ?? 'openflow'),
            ], static fn($v) => $v !== ''));
            $url = $publicUrl . '/checkout' . ($qs !== '' ? '?' . $qs : '');
            return ['ok' => true, 'pay_url' => $url, 'url' => $url];
        }
        if (!empty($cfg['native_checkout_enabled'])) {
            $ord = pf_order_create([
                'order_no'     => (string)($payload['order_id'] ?? ''),
                'email'        => (string)($payload['email'] ?? 'guest@openflow.local'),
                'product_slug' => (string)($payload['product_slug'] ?? $payload['title'] ?? 'order'),
                'amount'       => (float)($payload['amount'] ?? 0),
                'channel'      => (string)($payload['channel'] ?? 'manual'),
                'coupon_code'  => (string)($payload['coupon_code'] ?? ''),
                'ref_code'     => (string)($payload['ref_code'] ?? ''),
            ]);
            if (!empty($ord['ok'])) {
                $ono = (string)($ord['order']['order_no'] ?? '');
                $url = '/order-success?order=' . rawurlencode($ono);
                return ['ok' => true, 'pay_url' => $url, 'url' => $url, 'order' => $ord['order']];
            }
        }
        return ['fallback' => true, 'error' => 'PayFlow upstream/public_url 未配置'];
    }
    return ['ok' => false, 'error' => '未知 billing 动作: ' . $action];
}, 50);

// 前台可选自动注入 checkout.js
PluginSystem::register_front_slot('body_end', function () use ($PID): void {
    $cfg = FamilyBridge::config($PID);
    $base = rtrim((string)($cfg['public_url'] ?? ($cfg['upstream'] ?? '')), '/');
    if (empty($cfg['inject_checkout_js']) || $base === '') return;
    echo '<script src="' . htmlspecialchars($base . '/checkout.js', ENT_QUOTES, 'UTF-8') . '" defer></script>' . "\n";
});

// ── API 端点：Webhook / 权益 / 订单 / 授权码校验（带按 Key 限流）──
PluginSystem::register_api_route($PID, 'POST', 'webhook', function (array $req) use ($PID) {
    $cfg = FamilyBridge::config($PID);
    $res = payflow_handle_webhook(
        (string)($req['raw'] ?? ''),
        (string)($_SERVER['HTTP_X_PAYFLOW_SIGNATURE'] ?? ''),
        (string)($cfg['webhook_secret'] ?? ''),
        (string)($_SERVER['HTTP_X_PAYFLOW_EVENT'] ?? ''),
        (string)($_SERVER['HTTP_X_PAYFLOW_IDEMPOTENCY_KEY'] ?? '')
    );
    if (!$res['ok']) return PluginApiResponse::error((string)($res['error'] ?? 'webhook error'), (int)$res['status']);
    return PluginApiResponse::json($res);
}, ['auth' => 'none']);

PluginSystem::register_api_route($PID, 'GET', 'entitlements', function () {
    return PluginApiResponse::json(['entitlements' => pf_entitlement_list(200)]);
}, ['auth' => 'admin']);

PluginSystem::register_api_route($PID, 'GET', 'finance', function () {
    $days = isset($_GET['days']) ? max(0, (int)$_GET['days']) : 30;
    return PluginApiResponse::json(pf_finance_dashboard(['days' => $days]));
}, ['auth' => 'admin']);

PluginSystem::register_api_route($PID, 'GET', 'finance-csv', function () {
    $days = isset($_GET['days']) ? max(0, (int)$_GET['days']) : 30;
    $csv = pf_finance_export_csv(['days' => $days]);
    if (!headers_sent()) {
        header('Content-Disposition: attachment; filename="payflow-finance-' . date('Ymd') . '.csv"');
    }
    return new PluginApiResponse($csv, isRaw: true);
}, ['auth' => 'admin']);

PluginSystem::register_api_route($PID, 'GET', 'exceptions', function () {
    $status = trim((string)($_GET['status'] ?? 'active'));
    return PluginApiResponse::json([
        'summary' => pf_exceptions_summary(),
        'cases'   => pf_exceptions_list(['status' => $status, 'limit' => 100]),
    ]);
}, ['auth' => 'admin']);

PluginSystem::register_api_route($PID, 'GET', 'readiness', function () {
    return PluginApiResponse::json(pf_readiness_check(['scan_exceptions' => false]));
}, ['auth' => 'admin']);

PluginSystem::register_api_route($PID, 'GET', 'verify-license', function () use ($PID) {
    $cfg = FamilyBridge::config($PID);
    $apiKey = trim((string)($_SERVER['HTTP_X_API_KEY'] ?? ($_GET['api_key'] ?? 'public')));
    $rl = pf_rate_limit_check($apiKey, max(10, (int)($cfg['rate_limit_per_min'] ?? 60)));
    if (!$rl['allowed']) return PluginApiResponse::error('请求过于频繁，请稍后重试', 429);
    return PluginApiResponse::json(pf_verify_license((string)($_GET['license_key'] ?? '')));
}, ['auth' => 'none']);

// ── 三大真实支付网关异步回调端点（免登 + 各自密码学验签）──
PluginSystem::register_api_route($PID, 'POST', 'notify/alipay', function () {
    $chCfg = pf_channels_config()['alipay_rsa2'];
    $res = pf_alipay_handle_notify($_POST, $chCfg);
    if (!empty($res['ok'])) {
        return new PluginApiResponse('success', isRaw: true);
    }
    return PluginApiResponse::error((string)($res['error'] ?? 'alipay notify failed'), (int)($res['status'] ?? 400));
}, ['auth' => 'none']);

PluginSystem::register_api_route($PID, 'POST', 'notify/wechat', function (array $req) {
    $chCfg = pf_channels_config()['wechat_v3'];
    $res = pf_wechat_handle_notify((string)($req['raw'] ?? ''), $_SERVER, $chCfg);
    if (!empty($res['ok'])) {
        return PluginApiResponse::raw(['code' => 'SUCCESS', 'message' => '成功']);
    }
    return PluginApiResponse::error((string)($res['error'] ?? 'wechat notify failed'), (int)($res['status'] ?? 400));
}, ['auth' => 'none']);

PluginSystem::register_api_route($PID, 'POST', 'notify/crypto', function (array $req) {
    $chCfg = pf_channels_config()['crypto'];
    $res = pf_crypto_handle_notify((array)($req['body'] ?? []), $chCfg);
    if (!empty($res['ok'])) return PluginApiResponse::json($res);
    return PluginApiResponse::error((string)($res['error'] ?? 'crypto notify failed'), (int)($res['status'] ?? 400));
}, ['auth' => 'none']);

// ── 6 个 MCP 工具 ──
PluginSystem::register_mcp_tool(
    $PID,
    'payflow_entitlement_check',
    '查询指定邮箱在 PayFlow 商业收款体系下的当前有效付费权益与会员等级（直读 SQLite 真源）',
    ['type' => 'object', 'properties' => ['email' => ['type' => 'string']], 'required' => ['email']],
    fn(array $args): array => pf_entitlement_get((string)($args['email'] ?? ''))
);

PluginSystem::register_mcp_tool(
    $PID,
    'payflow_create_order',
    '创建一笔四通道收款订单（支持优惠券/兑换券与推荐归因 ref_code；兑换券 0 元自动成交发货）',
    [
        'type'       => 'object',
        'required'   => ['email', 'product_slug', 'amount'],
        'properties' => [
            'email'        => ['type' => 'string'],
            'product_slug' => ['type' => 'string'],
            'amount'       => ['type' => 'number'],
            'channel'      => ['type' => 'string', 'description' => 'manual / alipay_rsa2 / wechat_v3 / crypto'],
            'coupon_code'  => ['type' => 'string'],
            'ref_code'     => ['type' => 'string'],
        ],
    ],
    fn(array $args): array => pf_order_create($args)
);

PluginSystem::register_mcp_tool(
    $PID,
    'payflow_revenue_summary',
    '查询 PayFlow 全站营收、退款、有效付费权益、订阅状态与待审提现概览',
    ['type' => 'object', 'properties' => []],
    fn(): array => pf_revenue_summary()
);

PluginSystem::register_mcp_tool(
    $PID,
    'payflow_subscription_tick',
    '执行订阅到期心跳检查（自动续费、1/3/5 天失败重试与宽限期降级）',
    ['type' => 'object', 'properties' => []],
    fn(): array => pf_subscription_process_due()
);

PluginSystem::register_mcp_tool(
    $PID,
    'payflow_partner_summary',
    '查询推广伙伴（/partner）业绩汇总：推荐单数、GMV、冻结中佣金、可提现余额与提现记录',
    ['type' => 'object', 'required' => ['partner_code'], 'properties' => ['partner_code' => ['type' => 'string']]],
    fn(array $args): array => pf_partner_summary((string)($args['partner_code'] ?? ''))
);

PluginSystem::register_mcp_tool(
    $PID,
    'payflow_verify_license',
    '核验虚拟货自动发货生成的 License Key 是否有效且未退款',
    ['type' => 'object', 'required' => ['license_key'], 'properties' => ['license_key' => ['type' => 'string']]],
    fn(array $args): array => pf_verify_license((string)($args['license_key'] ?? ''))
);

PluginSystem::register_mcp_tool(
    $PID,
    'payflow_exceptions_summary',
    '查询支付异常订单中心的待核账/超时/缺口工单统计与最近异常列表',
    ['type' => 'object', 'properties' => ['scan' => ['type' => 'boolean', 'description' => '是否先执行一次异常扫描']]],
    function (array $args): array {
        if (!empty($args['scan'])) pf_exceptions_scan();
        return ['summary' => pf_exceptions_summary(), 'cases' => pf_exceptions_list(['status' => 'active', 'limit' => 20])];
    }
);

PluginSystem::register_mcp_tool(
    $PID,
    'payflow_finance_dashboard',
    '查询统一财务看板：收款、退款、净收入、MRR/ARR 续费健康、佣金负债与按渠道拆解（自动去重）',
    ['type' => 'object', 'properties' => ['days' => ['type' => 'integer', 'description' => '统计窗口天数（默认 30，0 表示全量）']]],
    fn(array $args): array => pf_finance_dashboard(['days' => isset($args['days']) ? (int)$args['days'] : 30])
);

PluginSystem::register_mcp_tool(
    $PID,
    'payflow_readiness_check',
    '执行商户配置检查与上线前全面验收（只读内存自检，绝不发起真实扣款或退款）',
    ['type' => 'object', 'properties' => []],
    fn(): array => pf_readiness_check()
);

// ── 后台全原生 6 页签商业收口控制台 ──
PluginSystem::register_admin_page($PID, function () use ($PID): void {
    $cfg = FamilyBridge::config($PID);
    $msg = '';
    $msgType = 'success';
    $operator = (string)($_SESSION['admin_user'] ?? 'admin');
    $pennyResult = null;
    $liveIntent = null;

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        csrf_verify();
        $act = (string)($_POST['pf_action'] ?? 'save_config');
        if ($act === 'create_order') {
            $r = pf_order_create([
                'email'        => (string)($_POST['email'] ?? ''),
                'product_slug' => (string)($_POST['product_slug'] ?? ''),
                'amount'       => (float)($_POST['amount'] ?? 0),
                'channel'      => (string)($_POST['channel'] ?? 'manual'),
                'coupon_code'  => (string)($_POST['coupon_code'] ?? ''),
                'ref_code'     => (string)($_POST['ref_code'] ?? ''),
            ]);
            $msgType = !empty($r['ok']) ? 'success' : 'error';
            $msg = !empty($r['ok']) ? '订单已创建：' . (string)($r['order']['order_no'] ?? '') : ('创建失败：' . (string)($r['error'] ?? ''));
        } elseif ($act === 'mark_paid') {
            pf_commerce_ensure();
            $no = trim((string)($_POST['order_no'] ?? ''));
            $r = pf_gateway_op($no, 'payment') ? ['ok' => false, 'error' => '线上订单请等待渠道确认'] : pf_order_mark_paid($no);
            $msg = !empty($r['ok']) ? '已确认收款，自动完成权益激活、虚拟货发货并广播开课/CDP 归因。' : ('确认失败：' . (string)($r['error'] ?? ''));
        } elseif ($act === 'refund_order') {
            $r = pf_request_refund(trim((string)($_POST['order_no'] ?? '')), 'admin_refund');
            $msgType = $r['ok'] || !empty($r['processing']) ? 'success' : 'error';
            $msg = $r['ok'] ? '已登记退款并回收权益。人工收款需另行核实资金退回。' : $r['error'];
        } elseif ($act === 'save_coupon') {
            $r = pf_coupon_save([
                'code'       => (string)($_POST['code'] ?? ''),
                'kind'       => (string)($_POST['kind'] ?? 'percent'),
                'value'      => (float)($_POST['value'] ?? 10),
                'max_uses'   => (int)($_POST['max_uses'] ?? 100),
                'expires_at' => (string)($_POST['expires_at'] ?? ''),
            ]);
            $msgType = !empty($r['ok']) ? 'success' : 'error';
            $msg = !empty($r['ok']) ? '优惠券/兑换券已保存。' : ('保存失败：' . (string)($r['error'] ?? ''));
        } elseif ($act === 'unfreeze_comm') {
            $n = pf_commission_unfreeze();
            $msg = "已批量解冻 {$n} 笔到期佣金。";
        } elseif ($act === 'decide_wd') {
            $r = pf_withdrawal_decide(trim((string)($_POST['wd_id'] ?? '')), trim((string)($_POST['decision'] ?? 'approved')), $operator);
            $msgType = !empty($r['ok']) ? 'success' : 'error';
            $msg = !empty($r['ok']) ? '提现审批状态已更新。' : ('审批失败：' . (string)($r['error'] ?? ''));
        } elseif ($act === 'migrate_legacy_subs') {
            $r = pf_sub_migrate_legacy();
            $msgType = !empty($r['ok']) ? 'success' : 'error';
            $msg = !empty($r['ok'])
                ? "旧订阅迁移完成：新增 {$r['migrated']} 条，更新 {$r['updated']} 条，已对齐 {$r['already_synced']} 条。"
                : ('迁移失败：' . (string)($r['error'] ?? ''));
        } elseif ($act === 'sub_cancel') {
            $r = pf_sub_cancel(trim((string)($_POST['sub_id'] ?? '')), trim((string)($_POST['reason'] ?? 'admin_cancel')), !empty($_POST['immediate']));
            $msgType = !empty($r['ok']) ? 'success' : 'error';
            $msg = !empty($r['ok']) ? ('订阅状态已更新为 ' . (string)$r['status']) : ('操作失败：' . (string)($r['error'] ?? ''));
        } elseif ($act === 'sub_resume') {
            $r = pf_sub_resume(trim((string)($_POST['sub_id'] ?? '')));
            $msgType = !empty($r['ok']) ? 'success' : 'error';
            $msg = !empty($r['ok']) ? '已恢复该订阅为 active。' : ('恢复失败：' . (string)($r['error'] ?? ''));
        } elseif ($act === 'sub_extend') {
            $r = pf_sub_extend(trim((string)($_POST['sub_id'] ?? '')), max(1, (int)($_POST['months'] ?? 1)));
            $msgType = !empty($r['ok']) ? 'success' : 'error';
            $msg = !empty($r['ok']) ? '已为该订阅人工续期。' : ('续期失败：' . (string)($r['error'] ?? ''));
        } elseif ($act === 'scan_exceptions') {
            $r = pf_exceptions_scan();
            $msg = "异常扫描完成：检出 {$r['detected']} 项，新开/重开 {$r['opened']} 笔，自动结案 {$r['auto_resolved']} 笔，当前待处理 {$r['open_total']} 笔。";
        } elseif ($act === 'open_exception') {
            $r = pf_exception_open(
                trim((string)($_POST['order_no'] ?? '')),
                'manual_flagged',
                trim((string)($_POST['summary'] ?? '人工发起核账')),
                trim((string)($_POST['severity'] ?? 'medium')),
                $operator
            );
            $msgType = !empty($r['ok']) ? 'success' : 'error';
            $msg = !empty($r['ok']) ? '已登记人工核账工单：' . (string)($r['case']['id'] ?? '') : ('登记失败：' . (string)($r['error'] ?? ''));
        } elseif ($act === 'exception_act') {
            $r = pf_exception_act(
                trim((string)($_POST['case_id'] ?? '')),
                trim((string)($_POST['exc_action'] ?? 'add_note')),
                $operator,
                [
                    'remote_id' => trim((string)($_POST['remote_id'] ?? '')),
                    'note'      => trim((string)($_POST['note'] ?? '')),
                ]
            );
            $msgType = !empty($r['ok']) ? 'success' : 'error';
            $msg = !empty($r['ok']) ? (string)($r['message'] ?? '处理完成') : ('处理失败：' . (string)($r['error'] ?? ''));
        } elseif ($act === 'run_penny_test') {
            $ch = (string)($_POST['test_channel'] ?? 'alipay_rsa2');
            $em = trim((string)($_POST['test_email'] ?? 'penny-test@nownexts.com')) ?: 'penny-test@nownexts.com';
            $autoRef = !empty($_POST['auto_refund']);
            $pennyResult = pf_run_penny_channel_test($ch, $em, $autoRef);
            $msgType = !empty($pennyResult['ok']) ? 'success' : 'error';
            $msg = !empty($pennyResult['ok'])
                ? "¥0.01 小额通道闭环自测通过（{$ch} · 订单 {$pennyResult['order_no']} · 加密验签与自动发货全通）"
                : ('自测失败：' . (string)($pennyResult['error'] ?? 'unknown'));
        } elseif ($act === 'save_channels') {
            $siteBase = function_exists('site_config_get') ? rtrim((string)site_config_get('site_url', 'https://nownexts.com'), '/') : 'https://nownexts.com';
            pf_channels_save([
                'alipay_rsa2' => [
                    'enabled'           => !empty($_POST['alipay_enabled']),
                    'sandbox'           => !empty($_POST['alipay_sandbox']),
                    'app_id'            => trim((string)($_POST['alipay_app_id'] ?? '')),
                    'private_key'       => trim((string)($_POST['alipay_private_key'] ?? '')),
                    'alipay_public_key' => trim((string)($_POST['alipay_public_key'] ?? '')),
                    'notify_url'        => $siteBase . '/api/plugin/payflow-commerce/notify/alipay',
                ],
                'wechat_v3' => [
                    'enabled'       => !empty($_POST['wechat_enabled']),
                    'app_id'        => trim((string)($_POST['wechat_app_id'] ?? '')),
                    'mch_id'        => trim((string)($_POST['wechat_mch_id'] ?? '')),
                    'serial_no'     => trim((string)($_POST['wechat_serial_no'] ?? '')),
                    'api_v3_key'    => trim((string)($_POST['wechat_api_v3_key'] ?? '')),
                    'private_key'   => trim((string)($_POST['wechat_private_key'] ?? '')),
                    'platform_cert' => trim((string)($_POST['wechat_platform_cert'] ?? '')),
                    'notify_url'    => $siteBase . '/api/plugin/payflow-commerce/notify/wechat',
                ],
                'crypto' => [
                    'enabled'       => !empty($_POST['crypto_enabled']),
                    'currency'      => trim((string)($_POST['crypto_currency'] ?? 'USDT-TRC20')),
                    'address'       => trim((string)($_POST['crypto_address'] ?? '')),
                    'rate_cny'      => max(0.01, (float)($_POST['crypto_rate_cny'] ?? 7.20)),
                    'notify_secret' => trim((string)($_POST['crypto_notify_secret'] ?? '')),
                ],
            ]);
            $msg = '商户通道凭据已安全保存至 0600 凭据文件（留空密钥字段自动保留原值）。';
        } elseif ($act === 'create_live_penny') {
            $ch = (string)($_POST['live_channel'] ?? 'alipay_rsa2');
            $em = trim((string)($_POST['live_email'] ?? 'penny-live@nownexts.com')) ?: 'penny-live@nownexts.com';
            $ord = pf_order_create(['email' => $em, 'product_slug' => 'live-penny-' . $ch, 'amount' => 0.01, 'channel' => $ch]);
            if (!empty($ord['ok'])) {
                $chCfg = pf_channels_config();
                $liveIntent = match ($ch) {
                    'alipay_rsa2' => pf_alipay_precreate($ord['order'], $chCfg['alipay_rsa2']),
                    'wechat_v3'   => pf_wechat_native_create($ord['order'], $chCfg['wechat_v3']),
                    'crypto'      => pf_crypto_create_intent($ord['order'], $chCfg['crypto']),
                    default       => ['ok' => true, 'channel' => 'manual', 'order_no' => $ord['order']['order_no'], 'qr_code' => '人工确认单号: ' . $ord['order']['order_no']],
                };
                $msgType = !empty($liveIntent['ok']) ? 'success' : 'error';
                $msg = !empty($liveIntent['ok'])
                    ? '已发起 ¥0.01 真实通道下单，请扫码支付等待自动回调核验。'
                    : ('通道下单返回：' . (string)($liveIntent['error'] ?? '请先在下方填写正式商户私钥'));
            }
        } else {
            $rawMap = trim((string)($_POST['sku_level_map'] ?? ''));
            $parsedMap = [];
            foreach (preg_split('/\R/', $rawMap) ?: [] as $line) {
                $parts = array_map('trim', explode('=', $line, 2));
                if (count($parts) === 2 && $parts[0] !== '' && $parts[1] !== '') $parsedMap[$parts[0]] = $parts[1];
            }
            $cfg = [
                'upstream'                => rtrim(trim((string)($_POST['upstream'] ?? '')), '/'),
                'public_url'              => rtrim(trim((string)($_POST['public_url'] ?? '')), '/'),
                'api_key'                 => trim((string)($_POST['api_key'] ?? '')),
                'webhook_secret'          => trim((string)($_POST['webhook_secret'] ?? '')),
                'native_checkout_enabled' => !empty($_POST['native_checkout_enabled']),
                'inject_checkout_js'      => !empty($_POST['inject_checkout_js']),
                'sku_level_map'           => $parsedMap,
            ];
            FamilyBridge::saveConfig($PID, $cfg);
            $msg = 'PayFlow 商业收款配置已保存。';
        }
    }

    pf_commerce_ensure();
    $tab = (string)($_GET['tab'] ?? 'orders');
    $rev = pf_revenue_summary();
    $excSum = pf_exceptions_summary();
    $excOpenCount = (int)($excSum['open'] ?? 0) + (int)($excSum['investigating'] ?? 0);
    $orders = $tab === 'orders' ? Database::query("SELECT o.*, p.state AS payment_state, r.state AS refund_state FROM pf_orders o
        LEFT JOIN pf_gateway_ops p ON o.order_no=p.order_no AND p.kind='payment'
        LEFT JOIN pf_gateway_ops r ON o.order_no=r.order_no AND r.kind='refund' ORDER BY o.created_at DESC LIMIT 100") : [];
    $subs = $tab === 'subscriptions' ? pf_sub_unified_list(['limit' => 150]) : [];
    $subDrift = $tab === 'subscriptions' ? pf_sub_legacy_drift() : null;
    $finDays = isset($_GET['days']) ? max(0, (int)$_GET['days']) : 30;
    $finance = $tab === 'finance' ? pf_finance_dashboard(['days' => $finDays]) : null;
    $excFilterStatus = (string)($_GET['exc_status'] ?? 'active');
    $excCases = $tab === 'exceptions' ? pf_exceptions_list(['status' => $excFilterStatus, 'limit' => 100]) : [];
    $readiness = $tab === 'readiness' ? pf_readiness_check(['scan_exceptions' => false]) : null;
    $coupons = $tab === 'coupons' ? Database::query("SELECT * FROM pf_coupons ORDER BY created_at DESC LIMIT 100") : [];
    $comms = $tab === 'commissions' ? Database::query("SELECT * FROM pf_commissions ORDER BY created_at DESC LIMIT 100") : [];
    $wds = $tab === 'commissions' ? Database::query("SELECT * FROM pf_withdrawals ORDER BY created_at DESC LIMIT 50") : [];
    $deliveries = $tab === 'deliveries' ? Database::query("SELECT * FROM pf_deliveries ORDER BY created_at DESC LIMIT 100") : [];
    $mapLines = [];
    foreach ((array)($cfg['sku_level_map'] ?? []) as $k => $v) $mapLines[] = $k . '=' . $v;
    ?>
    <div class="of-flow-head">
      <div>
        <h1>芭乐 Pay PayFlow · 原生收款与商业收口中心</h1>
        <p class="sub">四通道收款 · 统一订阅与 1/3/5 天重试 · 异常核账补偿 · 财务看板 · 商户上线验收与 <a href="/partner" target="_blank"><code>/partner</code> 业绩页</a>。</p>
      </div>
      <a class="btn btn-ghost btn-sm" href="/commerce">← 返回商业中心</a>
    </div>
    <?php if ($msg): ?><?=msg($msgType, $msg)?><?php endif; ?>

    <div class="of-flow-kpis">
      <div class="of-flow-kpi"><div class="k-l">成交订单 / 总额</div><div class="k-v"><?=$rev['paid_orders']?> <span class="k-s">· ¥<?=number_format($rev['gross_revenue'], 2)?></span></div></div>
      <div class="of-flow-kpi"><div class="k-l">有效付费权益</div><div class="k-v"><?=$rev['active_entitlements']?></div></div>
      <div class="of-flow-kpi"><div class="k-l">待处理异常单</div><div class="k-v" style="<?=$excOpenCount > 0 ? 'color:var(--danger)' : ''?>"><?=$excOpenCount?> <span class="k-s">· 高危 <?=(int)$excSum['critical_open'] + (int)$excSum['high_open']?></span></div></div>
      <div class="of-flow-kpi"><div class="k-l">待审提现 / 退款</div><div class="k-v"><?=$rev['pending_withdrawals']?> <span class="k-s">· 退 <?=$rev['refunded_orders']?> 笔</span></div></div>
    </div>

    <nav class="of-flow-tabs">
      <a class="of-flow-tab <?=$tab === 'finance' ? 'on' : ''?>" href="/plugin-admin/<?=$PID?>?tab=finance">财务看板</a>
      <a class="of-flow-tab <?=$tab === 'orders' ? 'on' : ''?>" href="/plugin-admin/<?=$PID?>?tab=orders">四通道订单</a>
      <a class="of-flow-tab <?=$tab === 'exceptions' ? 'on' : ''?>" href="/plugin-admin/<?=$PID?>?tab=exceptions">异常订单中心<?=$excOpenCount > 0 ? " ({$excOpenCount})" : ''?></a>
      <a class="of-flow-tab <?=$tab === 'subscriptions' ? 'on' : ''?>" href="/plugin-admin/<?=$PID?>?tab=subscriptions">统一订阅与重试</a>
      <a class="of-flow-tab <?=$tab === 'coupons' ? 'on' : ''?>" href="/plugin-admin/<?=$PID?>?tab=coupons">优惠券与兑换券</a>
      <a class="of-flow-tab <?=$tab === 'commissions' ? 'on' : ''?>" href="/plugin-admin/<?=$PID?>?tab=commissions">佣金与提现 (<?=$rev['pending_withdrawals']?>)</a>
      <a class="of-flow-tab <?=$tab === 'deliveries' ? 'on' : ''?>" href="/plugin-admin/<?=$PID?>?tab=deliveries">虚拟货发货</a>
      <a class="of-flow-tab <?=$tab === 'readiness' ? 'on' : ''?>" href="/plugin-admin/<?=$PID?>?tab=readiness">上线验收自检</a>
      <a class="of-flow-tab <?=$tab === 'sandbox' ? 'on' : ''?>" href="/plugin-admin/<?=$PID?>?tab=sandbox">¥0.01 联调与密钥</a>
      <a class="of-flow-tab <?=$tab === 'config' ? 'on' : ''?>" href="/plugin-admin/<?=$PID?>?tab=config">SKU 与 Webhook</a>
    </nav>

    <?php if ($tab === 'finance' && is_array($finance)):
      $fr = $finance['revenue']; $fs = $finance['subscriptions']; $fc = $finance['commissions'];
    ?>
      <div class="card mb-4">
        <div style="display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap">
          <div>
            <h2 style="margin:0">统一财务看板（收入 · 退款 · 续费 · 佣金）</h2>
            <p class="sub" style="margin:4px 0 0">窗口：<?=$finDays > 0 ? "近 {$finDays} 天（{$finance['window']['from']} ~ {$finance['window']['to']}）" : '全部历史'?> · 已自动去重 <?=(int)$fr['deduped_legacy']?> 条旧商城镜像单，避免重复记账。</p>
          </div>
          <div style="display:flex;gap:6px;flex-wrap:wrap">
            <?php foreach ([7 => '7天', 30 => '30天', 90 => '90天', 0 => '全部'] as $dk => $dl): ?>
              <a class="btn <?=$finDays === $dk ? 'btn-primary' : 'btn-ghost'?> btn-sm" href="/plugin-admin/<?=$PID?>?tab=finance&days=<?=$dk?>"><?=$dl?></a>
            <?php endforeach; ?>
            <a class="btn btn-ghost btn-sm" href="/api/plugin/<?=$PID?>/finance-csv?days=<?=$finDays?>">⬇ 导出 CSV 对账单</a>
          </div>
        </div>
        <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(160px,1fr));gap:10px;margin-top:14px">
          <div class="of-flow-kpi"><div class="k-l">总收款（<?=$fr['collected_orders']?> 笔）</div><div class="k-v">¥<?=number_format((float)$fr['gross_collected'], 2)?></div><div class="k-s">客单 ¥<?=number_format((float)$fr['avg_order_value'], 2)?> · 优惠 ¥<?=number_format((float)$fr['discount_total'], 2)?></div></div>
          <div class="of-flow-kpi"><div class="k-l">退款总额（<?=$fr['refunded_orders']?> 笔）</div><div class="k-v" style="color:var(--danger)">¥<?=number_format((float)$fr['refunded_amount'], 2)?></div><div class="k-s">退款率 <?=$fr['refund_rate']?>%</div></div>
          <div class="of-flow-kpi"><div class="k-l">净收入 / 扣佣留存</div><div class="k-v" style="color:var(--ok)">¥<?=number_format((float)$fr['net_revenue'], 2)?></div><div class="k-s">扣佣留存 ¥<?=number_format((float)$finance['net_retained_revenue'], 2)?></div></div>
          <div class="of-flow-kpi"><div class="k-l">订阅 MRR / ARR</div><div class="k-v">¥<?=number_format((float)$fs['mrr'], 2)?></div><div class="k-s">ARR ¥<?=number_format((float)$fs['arr'], 0)?> · 风险 ¥<?=number_format((float)$fs['at_risk_mrr'], 2)?></div></div>
          <div class="of-flow-kpi"><div class="k-l">当期续费净额</div><div class="k-v">¥<?=number_format((float)$fr['renewal_net'], 2)?></div><div class="k-s"><?=$fr['renewal_orders']?> 笔续费 · 代扣签约 <?=$fs['mandate_active']?></div></div>
          <div class="of-flow-kpi"><div class="k-l">未结佣金负债</div><div class="k-v">¥<?=number_format((float)$fc['unpaid_liability'], 2)?></div><div class="k-s">冻结 ¥<?=number_format((float)$fc['frozen'], 2)?> · 可提 ¥<?=number_format((float)$fc['available'], 2)?> · 回扣 ¥<?=number_format((float)$fc['clawed_back_total'], 2)?></div></div>
        </div>
      </div>

      <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(320px,1fr));gap:14px;margin-bottom:14px">
        <div class="card">
          <h2>按支付通道拆解</h2>
          <?php if (empty($finance['by_channel'])): ?><p class="muted">窗口内暂无成交记录</p><?php else: ?>
          <table>
            <thead><tr><th>通道</th><th>已付/退款</th><th>总收款</th><th>退款</th><th>净额</th><th>占比</th></tr></thead>
            <tbody>
              <?php foreach ($finance['by_channel'] as $bc): ?>
              <tr>
                <td><code><?=htmlspecialchars((string)$bc['channel'])?></code></td>
                <td><?=(int)$bc['paid_orders']?> / <?=(int)$bc['refunded_orders']?></td>
                <td>¥<?=number_format((float)$bc['gross'], 2)?></td>
                <td>¥<?=number_format((float)$bc['refunded'], 2)?></td>
                <td><strong>¥<?=number_format((float)$bc['net'], 2)?></strong></td>
                <td><?=$bc['share_pct']?>%</td>
              </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
          <?php endif; ?>
        </div>
        <div class="card">
          <h2>订阅健康与伙伴佣金 Top</h2>
          <p class="sub">活跃 <?=$fs['active']?> · 重试中 <?=$fs['past_due']?> · 宽限期 <?=$fs['grace']?> · 待取消 <?=$fs['pending_cancel']?> · 7日内到期 <?=$fs['expiring_7d']?> · 已退/降级 <?=$fs['downgraded'] + $fs['expired'] + $fs['cancelled']?></p>
          <?php if (empty($finance['top_partners'])): ?><p class="muted">暂无分销伙伴佣金记录</p><?php else: ?>
          <table>
            <thead><tr><th>伙伴码</th><th>单数</th><th>GMV</th><th>冻结/可提</th><th>已打款</th><th>回扣</th></tr></thead>
            <tbody>
              <?php foreach (array_slice($finance['top_partners'], 0, 8) as $tp): ?>
              <tr>
                <td><code><?=htmlspecialchars((string)$tp['partner_code'])?></code></td>
                <td><?=(int)$tp['orders']?></td>
                <td>¥<?=number_format((float)$tp['gmv'], 2)?></td>
                <td>¥<?=number_format((float)$tp['frozen'], 2)?> / ¥<?=number_format((float)$tp['available'], 2)?></td>
                <td>¥<?=number_format((float)$tp['withdrawn'], 2)?></td>
                <td>¥<?=number_format((float)$tp['clawed_back'], 2)?></td>
              </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
          <?php endif; ?>
        </div>
      </div>

      <div class="card">
        <h2>每日财务流水趋势（<?=count($finance['daily_series'])?> 天）</h2>
        <?php if (empty($finance['daily_series'])): ?><p class="muted">窗口内暂无日流水数据</p><?php else: ?>
        <table>
          <thead><tr><th>日期</th><th>订单数</th><th>总收款</th><th>其中续费</th><th>退款</th><th>有效佣金</th><th>当日净额</th></tr></thead>
          <tbody>
            <?php foreach (array_reverse($finance['daily_series']) as $ds): ?>
            <tr>
              <td><code><?=htmlspecialchars((string)$ds['day'])?></code></td>
              <td><?=(int)$ds['orders']?></td>
              <td>¥<?=number_format((float)$ds['gross'], 2)?></td>
              <td>¥<?=number_format((float)$ds['renewal'], 2)?></td>
              <td>¥<?=number_format((float)$ds['refunded'], 2)?></td>
              <td>¥<?=number_format((float)$ds['commission'], 2)?></td>
              <td><strong>¥<?=number_format((float)$ds['net'], 2)?></strong></td>
            </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
        <?php endif; ?>
      </div>
    <?php elseif ($tab === 'exceptions'): ?>
      <div class="card mb-4">
        <div style="display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap">
          <div>
            <h2 style="margin:0">支付异常订单中心（核账 · 安全补偿 · 审计追踪）</h2>
            <p class="sub" style="margin:4px 0 0">集中管理退款异常、支付超时、已付未发货缺口、商城投影漂移与人工争议单；人工核账入账/确认退款均须填写渠道流水号并落盘审计日志。</p>
          </div>
          <div style="display:flex;gap:8px;flex-wrap:wrap">
            <form method="post" style="display:inline"><?=csrf_field()?><input type="hidden" name="pf_action" value="scan_exceptions"><button class="btn btn-primary btn-sm">🔍 立即扫描异常</button></form>
            <?php foreach (['active' => '待处理', 'resolved' => '已结案', 'ignored' => '已忽略', '' => '全部'] as $sk => $sl): ?>
              <a class="btn <?=$excFilterStatus === $sk ? 'btn-primary' : 'btn-ghost'?> btn-sm" href="/plugin-admin/<?=$PID?>?tab=exceptions&exc_status=<?=urlencode($sk)?>"><?=$sl?></a>
            <?php endforeach; ?>
          </div>
        </div>
        <form method="post" style="display:flex;gap:8px;flex-wrap:wrap;margin-top:12px;align-items:center">
          <?=csrf_field()?>
          <input type="hidden" name="pf_action" value="open_exception">
          <input name="order_no" placeholder="订单号（手动登记核账单）" required style="min-width:190px">
          <select name="severity"><option value="medium">普通</option><option value="high">高危</option><option value="critical">严重</option></select>
          <input name="summary" placeholder="异常说明（如：用户反馈扣款未到账，待查商户流水）" required style="flex:1;min-width:220px">
          <button class="btn btn-ghost btn-sm">+ 登记人工核账单</button>
        </form>
      </div>

      <div class="card">
        <h2>异常工单列表（<?=count($excCases)?>）</h2>
        <?php if (empty($excCases)): ?>
          <?=empty_state('当前筛选下没有异常订单', '点击上方「立即扫描异常」巡检退款卡单、支付超时、发货缺口与商城投影一致性。')?>
        <?php else: ?>
          <?php foreach ($excCases as $ec): ?>
          <div style="border:1px solid var(--border);border-radius:12px;padding:14px;margin-bottom:12px">
            <div style="display:flex;justify-content:space-between;gap:10px;flex-wrap:wrap;align-items:center">
              <div>
                <span class="badge <?=$ec['severity'] === 'critical' ? 'badge-red' : ($ec['severity'] === 'high' ? 'badge-yellow' : 'badge-gray')?>"><?=htmlspecialchars((string)$ec['severity'])?></span>
                <strong><?=htmlspecialchars((string)$ec['kind_label'])?></strong>
                · 单号 <code><?=htmlspecialchars((string)$ec['order_no'])?></code>
                <?php if (!empty($ec['amount'])): ?>· ¥<?=number_format((float)$ec['amount'], 2)?> (<?=htmlspecialchars((string)($ec['channel'] ?? ''))?>)<?php endif; ?>
                <?php if (!empty($ec['email'])): ?>· <?=htmlspecialchars((string)$ec['email'])?><?php endif; ?>
              </div>
              <div class="text-sm text-muted">
                工单 <code><?=htmlspecialchars((string)$ec['id'])?></code> · 状态 <strong><?=htmlspecialchars((string)$ec['status'])?></strong> · 订单态 <?=htmlspecialchars((string)($ec['order_status'] ?? '—'))?>
              </div>
            </div>
            <p style="margin:8px 0;font-size:13px"><?=htmlspecialchars((string)$ec['summary'])?></p>
            <?php if (!empty($ec['resolution'])): ?>
              <p class="text-sm" style="color:var(--ok);margin:0 0 8px">结案说明：<?=htmlspecialchars((string)$ec['resolution'])?>（<?=htmlspecialchars((string)$ec['resolved_by'])?> · <?=htmlspecialchars(substr((string)$ec['resolved_at'], 0, 19))?>）</p>
            <?php endif; ?>

            <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;margin-top:8px">
              <?php if (in_array($ec['status'], ['open', 'investigating'], true)): ?>
                <?php if ($ec['kind'] === 'delivery_missing'): ?>
                  <form method="post" style="display:inline"><?=csrf_field()?><input type="hidden" name="pf_action" value="exception_act"><input type="hidden" name="case_id" value="<?=htmlspecialchars((string)$ec['id'])?>"><input type="hidden" name="exc_action" value="repair_delivery"><button class="btn btn-primary btn-sm">一键补发 License/发票</button></form>
                <?php endif; ?>
                <?php if ($ec['kind'] === 'cart_mismatch'): ?>
                  <form method="post" style="display:inline"><?=csrf_field()?><input type="hidden" name="pf_action" value="exception_act"><input type="hidden" name="case_id" value="<?=htmlspecialchars((string)$ec['id'])?>"><input type="hidden" name="exc_action" value="sync_cart"><button class="btn btn-primary btn-sm">对齐商城投影</button></form>
                <?php endif; ?>
                <form method="post" style="display:flex;gap:6px;flex-wrap:wrap;align-items:center">
                  <?=csrf_field()?>
                  <input type="hidden" name="pf_action" value="exception_act">
                  <input type="hidden" name="case_id" value="<?=htmlspecialchars((string)$ec['id'])?>">
                  <select name="exc_action">
                    <option value="add_note">记录核账备注</option>
                    <?php if (($ec['order_status'] ?? '') === 'pending'): ?><option value="manual_confirm_paid">人工核账确认入账（需流水号）</option><?php endif; ?>
                    <?php if (($ec['order_status'] ?? '') === 'paid'): ?><option value="manual_confirm_refund">人工核账确认退款（需退款号）</option><?php endif; ?>
                    <option value="resolve">标记已解决</option>
                    <option value="ignore">忽略误报</option>
                  </select>
                  <input name="remote_id" placeholder="渠道交易/退款流水号（核账必填）" value="<?=htmlspecialchars((string)$ec['remote_id'])?>" style="width:200px">
                  <input name="note" placeholder="核账/补偿说明" style="width:220px">
                  <button class="btn btn-ghost btn-sm">执行</button>
                </form>
              <?php else: ?>
                <form method="post" style="display:inline"><?=csrf_field()?><input type="hidden" name="pf_action" value="exception_act"><input type="hidden" name="case_id" value="<?=htmlspecialchars((string)$ec['id'])?>"><input type="hidden" name="exc_action" value="reopen"><button class="btn btn-ghost btn-sm">重新打开</button></form>
              <?php endif; ?>
            </div>

            <?php if (!empty($ec['logs'])): ?>
            <details style="margin-top:8px;font-size:12px">
              <summary style="cursor:pointer;color:var(--muted)">查看追踪时间线（<?=count($ec['logs'])?> 条）</summary>
              <ul style="margin:6px 0 0 18px;padding:0;line-height:1.7">
                <?php foreach ($ec['logs'] as $lg): ?>
                  <li><code><?=htmlspecialchars(substr((string)$lg['created_at'], 0, 19))?></code> [<?=htmlspecialchars((string)$lg['operator'])?> · <?=htmlspecialchars((string)$lg['action'])?>] <?=htmlspecialchars((string)$lg['note'])?></li>
                <?php endforeach; ?>
              </ul>
            </details>
            <?php endif; ?>
          </div>
          <?php endforeach; ?>
        <?php endif; ?>
      </div>
    <?php elseif ($tab === 'readiness' && is_array($readiness)):
      $rc = $readiness['counts'];
      $gradeBadge = $readiness['grade'] === 'go' ? 'badge-green' : ($readiness['grade'] === 'caution' ? 'badge-yellow' : 'badge-red');
      $gradeLabel = $readiness['grade'] === 'go' ? 'GO · 全项通过' : ($readiness['grade'] === 'caution' ? 'CAUTION · 无阻断但有提示' : 'BLOCKED · 存在阻断项');
    ?>
      <div class="card mb-4">
        <div style="display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap">
          <div>
            <h2 style="margin:0">商户配置检查与上线验收 <span class="badge <?=$gradeBadge?>"><?=$gradeLabel?></span></h2>
            <p class="sub" style="margin:4px 0 0">只读与内存加密原语自检（绝不发起真实扣款/退款，不改动生产环境）；CLI 命令：<code>php scripts/payflow-readiness.php --strict</code></p>
          </div>
          <div class="text-sm">PASS <strong><?=(int)$rc['pass']?></strong> · WARN <strong><?=(int)$rc['warn']?></strong> · FAIL <strong style="color:var(--danger)"><?=(int)$rc['fail']?></strong></div>
        </div>
        <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:10px;margin-top:12px">
          <?php foreach ($readiness['channels_summary'] as $cs): ?>
          <div style="padding:10px 12px;border:1px solid var(--border);border-radius:10px;font-size:13px">
            <div style="display:flex;justify-content:space-between;align-items:center">
              <strong><?=htmlspecialchars((string)$cs['label'])?></strong>
              <span class="badge <?=$cs['status'] === 'pass' ? 'badge-green' : ($cs['status'] === 'fail' ? 'badge-red' : 'badge-yellow')?>"><?=$cs['online_ready'] ? '生产就绪' : ($cs['enabled'] ? '待完善' : '未启用')?></span>
            </div>
            <?php if (!empty($cs['issues'])): ?><div style="color:var(--danger);font-size:12px;margin-top:4px"><?=htmlspecialchars(implode('；', $cs['issues']))?></div><?php endif; ?>
            <?php if (!empty($cs['warnings'])): ?><div style="color:var(--warn);font-size:12px;margin-top:4px"><?=htmlspecialchars(implode('；', $cs['warnings']))?></div><?php endif; ?>
          </div>
          <?php endforeach; ?>
        </div>
      </div>

      <div class="card mb-4">
        <h2>逐项验收清单（<?=count($readiness['checks'])?> 项）</h2>
        <table>
          <thead><tr><th>状态</th><th>分组</th><th>检查项</th><th>结果说明</th><th>修复指引</th></tr></thead>
          <tbody>
            <?php foreach ($readiness['checks'] as $ck): ?>
            <tr>
              <td><span class="badge <?=$ck['status'] === 'pass' ? 'badge-green' : ($ck['status'] === 'fail' ? 'badge-red' : 'badge-yellow')?>"><?=strtoupper((string)$ck['status'])?></span></td>
              <td class="text-sm text-muted"><?=htmlspecialchars((string)$ck['group'])?></td>
              <td><strong><?=htmlspecialchars((string)$ck['label'])?></strong></td>
              <td class="text-sm"><?=htmlspecialchars((string)$ck['detail'])?></td>
              <td class="text-sm text-muted"><?=htmlspecialchars((string)($ck['remediation'] ?: '—'))?></td>
            </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>

      <div class="card">
        <h2>上线前人工确认清单</h2>
        <ul style="margin:0 0 0 18px;line-height:1.8;font-size:13px">
          <?php foreach ($readiness['next_actions'] as $na): ?>
            <li><strong>[<?=htmlspecialchars((string)$na['priority'])?>] <?=htmlspecialchars((string)$na['label'])?>：</strong><?=htmlspecialchars((string)$na['action'])?></li>
          <?php endforeach; ?>
        </ul>
      </div>
    <?php elseif ($tab === 'orders'): ?>
      <div class="card mb-4">
        <h2>快速建单（四通道 + 优惠券 + 推荐归因）</h2>
        <form method="post" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(145px,1fr));gap:8px;align-items:end">
          <?=csrf_field()?>
          <input type="hidden" name="pf_action" value="create_order">
          <input type="email" name="email" placeholder="买家邮箱" required>
          <input name="product_slug" placeholder="商品/课程 SKU" required>
          <input type="number" step="0.01" name="amount" placeholder="金额" value="299" required>
          <select name="channel"><?php foreach (PF_PAYMENT_CHANNELS as $ck => $cv): ?><option value="<?=htmlspecialchars($ck)?>"><?=htmlspecialchars($cv['label'])?></option><?php endforeach; ?></select>
          <input name="coupon_code" placeholder="优惠券/兑换券（可选）">
          <input name="ref_code" placeholder="推荐码（可选）">
          <button class="btn btn-primary btn-sm">+ 创建订单</button>
        </form>
      </div>
      <div class="card">
        <h2>订单台账（<?=count($orders)?>）</h2>
        <?php if (!$orders): ?>
          <?=empty_state('暂无订单', '在上方创建一笔收款单，或通过四通道收银台接入真实付款。', '查看通道配置', '/plugin-admin/' . $PID . '?tab=config')?>
        <?php else: ?>
          <table>
            <thead><tr><th>订单号</th><th>买家</th><th>SKU</th><th>金额 / 通道</th><th>状态</th><th>操作</th></tr></thead>
            <tbody>
              <?php foreach ($orders as $o): ?>
              <tr>
                <td><code><?=htmlspecialchars((string)$o['order_no'])?></code></td>
                <td><?=htmlspecialchars((string)$o['email'])?></td>
                <td><code><?=htmlspecialchars((string)$o['product_slug'])?></code></td>
                <td>¥<?=number_format((float)$o['amount'], 2)?> · <?=htmlspecialchars((string)$o['channel'])?></td>
                <td><strong><?=htmlspecialchars((string)$o['status'])?></strong></td>
                <td>
                  <?php if ($o['refund_state'] === 'review'): ?>
                    <span class="muted">退款异常，请核账</span>
                  <?php elseif ($o['refund_state'] === 'processing'): ?>
                    <span class="muted">退款处理中</span>
                  <?php elseif ($o['payment_state'] === 'pending'): ?>
                    <span class="muted">等待渠道确认</span>
                  <?php elseif ($o['status'] === 'pending'): ?>
                    <form method="post" style="display:inline"><?=csrf_field()?><input type="hidden" name="pf_action" value="mark_paid"><input type="hidden" name="order_no" value="<?=htmlspecialchars((string)$o['order_no'])?>"><button class="btn btn-primary btn-sm">确认收款并自动发货</button></form>
                  <?php elseif ($o['status'] === 'paid'): ?>
                    <form method="post" style="display:inline"><?=csrf_field()?><input type="hidden" name="pf_action" value="refund_order"><input type="hidden" name="order_no" value="<?=htmlspecialchars((string)$o['order_no'])?>"><button class="btn btn-ghost btn-sm">退款撤权</button></form>
                  <?php else: ?>
                    <span class="muted">—</span>
                  <?php endif; ?>
                </td>
              </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        <?php endif; ?>
      </div>
    <?php elseif ($tab === 'subscriptions'): ?>
      <div class="card mb-4" style="display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap">
        <div>
          <h2 style="margin:0">统一订阅队列（SQLite 单轨真源 · <?=count($subs)?>）</h2>
          <p class="sub" style="margin:4px 0 0">旧订阅 state.json 与 PayFlow 订阅已统一收编；历史未迁移 <?=(int)($subDrift['unmigrated'] ?? 0)?> 条 / 状态漂移 <?=(int)($subDrift['drifted'] ?? 0)?> 条。</p>
        </div>
        <form method="post" style="display:inline"><?=csrf_field()?><input type="hidden" name="pf_action" value="migrate_legacy_subs"><button class="btn btn-primary btn-sm">一键迁移对齐旧订阅</button></form>
      </div>
      <div class="card">
        <?php if (!$subs): ?>
          <?=empty_state('暂无订阅记录', '创建周期订阅或迁移历史订阅后，系统到期自动处理续费、1/3/5 天重试与宽限期降级。', '返回订单页', '/plugin-admin/' . $PID . '?tab=orders')?>
        <?php else: ?>
          <table>
            <thead><tr><th>订阅 ID / 来源</th><th>邮箱 / 会员</th><th>计划 / 金额</th><th>通道与代扣</th><th>状态 / 重试</th><th>到期时间</th><th>操作</th></tr></thead>
            <tbody>
              <?php foreach ($subs as $s): ?>
              <tr>
                <td><code><?=htmlspecialchars((string)$s['id'])?></code><div class="text-sm text-muted"><?=htmlspecialchars((string)($s['source'] ?? 'payflow'))?></div></td>
                <td><?=htmlspecialchars((string)$s['email'])?><?=!empty($s['member_id']) ? '<div class="text-sm text-muted">' . htmlspecialchars((string)$s['member_id']) . '</div>' : ''?></td>
                <td><code><?=htmlspecialchars((string)$s['product_slug'])?></code> · ¥<?=number_format((float)$s['amount'], 2)?>/<?=(int)$s['plan_days']?>天</td>
                <td class="text-sm"><?=htmlspecialchars((string)$s['channel'])?><?=!empty($s['mandate_state']) ? ' · 代扣:' . htmlspecialchars((string)$s['mandate_state']) : ''?></td>
                <td><strong><?=htmlspecialchars((string)$s['status'])?></strong><div class="text-sm text-muted">重试 <?=(int)$s['retry_count']?> 次 <?=htmlspecialchars(substr((string)$s['next_retry_at'], 0, 16))?></div></td>
                <td><?=htmlspecialchars(substr((string)$s['current_period_end'], 0, 19))?></td>
                <td style="white-space:nowrap">
                  <form method="post" style="display:inline"><?=csrf_field()?><input type="hidden" name="pf_action" value="sub_extend"><input type="hidden" name="sub_id" value="<?=htmlspecialchars((string)$s['id'])?>"><input type="hidden" name="months" value="1"><button class="btn btn-ghost btn-sm">+1月</button></form>
                  <?php if (in_array($s['status'], ['active', 'past_due', 'grace'], true)): ?>
                    <form method="post" style="display:inline"><?=csrf_field()?><input type="hidden" name="pf_action" value="sub_cancel"><input type="hidden" name="sub_id" value="<?=htmlspecialchars((string)$s['id'])?>"><button class="btn btn-ghost btn-sm">到期取消</button></form>
                  <?php elseif ($s['status'] === 'pending_cancel'): ?>
                    <form method="post" style="display:inline"><?=csrf_field()?><input type="hidden" name="pf_action" value="sub_resume"><input type="hidden" name="sub_id" value="<?=htmlspecialchars((string)$s['id'])?>"><button class="btn btn-primary btn-sm">恢复</button></form>
                  <?php endif; ?>
                </td>
              </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        <?php endif; ?>
      </div>
    <?php elseif ($tab === 'coupons'): ?>
      <div class="card mb-4">
        <h2>新建优惠券 / 一次性兑换券</h2>
        <form method="post" style="display:flex;gap:8px;flex-wrap:wrap">
          <?=csrf_field()?>
          <input type="hidden" name="pf_action" value="save_coupon">
          <input name="code" placeholder="券码（如 VIP80 / FREE2026）" required>
          <select name="kind"><option value="percent">百分比折扣 (%)</option><option value="fixed">立减金额 (¥)</option><option value="redeem">100% 兑换券</option></select>
          <input type="number" step="0.01" name="value" value="20" placeholder="面值">
          <input type="number" name="max_uses" value="100" placeholder="上限次数">
          <button class="btn btn-primary btn-sm">保存券码</button>
        </form>
      </div>
      <div class="card">
        <h2>券码列表（<?=count($coupons)?>）</h2>
        <table>
          <thead><tr><th>券码</th><th>类型</th><th>面值</th><th>已用 / 上限</th><th>状态</th></tr></thead>
          <tbody>
            <?php foreach ($coupons as $cp): ?>
            <tr><td><code><?=htmlspecialchars((string)$cp['code'])?></code></td><td><?=htmlspecialchars((string)$cp['kind'])?></td><td><?=(float)$cp['value']?></td><td><?=(int)$cp['used_count']?> / <?=(int)$cp['max_uses'] ?: '∞'?></td><td><?=!empty($cp['enabled']) ? '启用' : '停用'?></td></tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php elseif ($tab === 'commissions'): ?>
      <div class="card mb-4">
        <div style="display:flex;justify-content:space-between;align-items:center">
          <h2 style="margin:0">分销佣金台账（<?=count($comms)?>） · 伙伴前台：<a href="/partner" target="_blank"><code>/partner</code> ↗</a></h2>
          <form method="post"><?=csrf_field()?><input type="hidden" name="pf_action" value="unfreeze_comm"><button class="btn btn-primary btn-sm">批量解冻到期佣金</button></form>
        </div>
        <table>
          <thead><tr><th>伙伴码</th><th>订单号</th><th>成交额</th><th>佣金</th><th>状态</th><th>解冻日</th></tr></thead>
          <tbody>
            <?php foreach ($comms as $cm): ?>
            <tr><td><code><?=htmlspecialchars((string)$cm['partner_code'])?></code></td><td><code><?=htmlspecialchars((string)$cm['order_no'])?></code></td><td>¥<?=number_format((float)$cm['order_amount'], 2)?></td><td>¥<?=number_format((float)$cm['commission_amount'], 2)?></td><td><strong><?=htmlspecialchars((string)$cm['status'])?></strong></td><td><?=htmlspecialchars(substr((string)$cm['freeze_until'], 0, 10))?></td></tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <div class="card">
        <h2>提现审批队列（<?=count($wds)?>）</h2>
        <table>
          <thead><tr><th>提现单</th><th>伙伴码</th><th>金额</th><th>收款账号</th><th>状态</th><th>审批</th></tr></thead>
          <tbody>
            <?php foreach ($wds as $w): ?>
            <tr>
              <td><code><?=htmlspecialchars((string)$w['id'])?></code></td>
              <td><code><?=htmlspecialchars((string)$w['partner_code'])?></code></td>
              <td>¥<?=number_format((float)$w['amount'], 2)?></td>
              <td><?=htmlspecialchars((string)$w['payout_account'])?></td>
              <td><strong><?=htmlspecialchars((string)$w['status'])?></strong></td>
              <td>
                <?php if ($w['status'] === 'pending' || $w['status'] === 'approved'): ?>
                  <form method="post" style="display:inline"><?=csrf_field()?><input type="hidden" name="pf_action" value="decide_wd"><input type="hidden" name="wd_id" value="<?=htmlspecialchars((string)$w['id'])?>"><input type="hidden" name="decision" value="paid"><button class="btn btn-primary btn-sm">打款完成</button></form>
                  <form method="post" style="display:inline"><?=csrf_field()?><input type="hidden" name="pf_action" value="decide_wd"><input type="hidden" name="wd_id" value="<?=htmlspecialchars((string)$w['id'])?>"><input type="hidden" name="decision" value="rejected"><button class="btn btn-ghost btn-sm">驳回</button></form>
                <?php else: ?><span class="muted"><?=htmlspecialchars((string)$w['operator'])?></span><?php endif; ?>
              </td>
            </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php elseif ($tab === 'deliveries'): ?>
      <div class="card">
        <h2>虚拟货自动发货记录（License Key / 限时下载 / 电子发票，<?=count($deliveries)?>）</h2>
        <table>
          <thead><tr><th>订单号</th><th>买家</th><th>SKU</th><th>License Key</th><th>发票号</th><th>下载过期时间</th></tr></thead>
          <tbody>
            <?php foreach ($deliveries as $dv): ?>
            <tr>
              <td><code><?=htmlspecialchars((string)$dv['order_no'])?></code></td>
              <td><?=htmlspecialchars((string)$dv['email'])?></td>
              <td><code><?=htmlspecialchars((string)$dv['product_slug'])?></code></td>
              <td><code><?=htmlspecialchars((string)$dv['license_key'])?></code></td>
              <td><code><?=htmlspecialchars((string)$dv['invoice_no'])?></code></td>
              <td><?=htmlspecialchars(substr((string)$dv['expires_at'], 0, 19))?></td>
            </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php elseif ($tab === 'sandbox'): $chCfg = pf_channels_config(); $siteBase = function_exists('site_config_get') ? rtrim((string)site_config_get('site_url', 'https://nownexts.com'), '/') : 'https://nownexts.com'; ?>
      <div class="card mb-4">
        <h2>1. ¥0.01 小额加密回调闭环自测（真实 RSA2 / AES-256-GCM / HMAC 验签）</h2>
        <p class="sub">无需商户私钥也可立即验证：系统在内存生成临时 2048 位 RSA / 32 字节 AES-256-GCM / HMAC 密钥，创建一笔 ¥0.01 订单并走真实回调验签 → 自动交付 License 与发票。</p>
        <form method="post" style="display:flex;gap:8px;flex-wrap:wrap;align-items:center">
          <?=csrf_field()?>
          <input type="hidden" name="pf_action" value="run_penny_test">
          <select name="test_channel">
            <option value="alipay_rsa2">支付宝 RSA2（SHA256withRSA）</option>
            <option value="wechat_v3">微信支付 APIv3（RSA2048 + AES-256-GCM）</option>
            <option value="crypto">加密货币 USDT（HMAC-SHA256）</option>
            <option value="manual">人工确认通道</option>
          </select>
          <input type="email" name="test_email" value="penny-test@nownexts.com" placeholder="测试买家邮箱">
          <label style="font-size:13px"><input type="checkbox" name="auto_refund" value="1" checked> 测完自动退款回滚（不留脏账）</label>
          <button class="btn btn-primary btn-sm">▶ 立即跑 ¥0.01 闭环自测</button>
        </form>
        <?php if (is_array($pennyResult)): ?>
          <div style="margin-top:12px;padding:12px;border:1px solid var(--border);border-radius:10px;font-size:13px">
            <strong>结果：<?=!empty($pennyResult['ok']) ? '✓ 全链路通过' : '✗ 失败'?></strong> · 通道 <code><?=htmlspecialchars((string)$pennyResult['channel'])?></code> · 金额 ¥0.01 · 单号 <code><?=htmlspecialchars((string)($pennyResult['order_no'] ?? ''))?></code><br>
            <span class="muted">加密凭证：<?=htmlspecialchars((string)($pennyResult['crypto_proof'] ?? ''))?> · License: <code><?=htmlspecialchars((string)($pennyResult['license_key'] ?? ''))?></code> · 发票: <code><?=htmlspecialchars((string)($pennyResult['invoice_no'] ?? ''))?></code><?=!empty($pennyResult['auto_refunded']) ? ' · 已自动退款清理' : ''?></span>
          </div>
        <?php endif; ?>
      </div>

      <div class="card mb-4">
        <h2>2. 发起 ¥0.01 真实商户扫码测试（填入下方商户私钥后即可真扫）</h2>
        <p class="sub">异步回调地址（填进支付宝/微信商户后台）：<br>
          支付宝：<code><?=htmlspecialchars($siteBase . '/api/plugin/payflow-commerce/notify/alipay')?></code><br>
          微信 v3：<code><?=htmlspecialchars($siteBase . '/api/plugin/payflow-commerce/notify/wechat')?></code><br>
          加密货币：<code><?=htmlspecialchars($siteBase . '/api/plugin/payflow-commerce/notify/crypto')?></code>
        </p>
        <form method="post" style="display:flex;gap:8px;flex-wrap:wrap;align-items:center">
          <?=csrf_field()?>
          <input type="hidden" name="pf_action" value="create_live_penny">
          <select name="live_channel">
            <option value="alipay_rsa2">支付宝 RSA2 (<?=!empty($chCfg['alipay_rsa2']['private_key']) ? '私钥已配' : '待填私钥'?>)</option>
            <option value="wechat_v3">微信 APIv3 (<?=!empty($chCfg['wechat_v3']['private_key']) ? '私钥已配' : '待填私钥'?>)</option>
            <option value="crypto">加密货币 USDT (<?=!empty($chCfg['crypto']['address']) ? '地址已配' : '待填地址'?>)</option>
          </select>
          <input type="email" name="live_email" value="penny-live@nownexts.com" placeholder="收票邮箱">
          <button class="btn btn-primary btn-sm">发起 ¥0.01 真单</button>
        </form>
        <?php if (is_array($liveIntent) && !empty($liveIntent['ok'])): ?>
          <div style="margin-top:12px;padding:12px;border:1px solid var(--border);border-radius:10px;word-break:break-all;font-size:13px">
            <strong>支付码 / URI：</strong><code><?=htmlspecialchars((string)($liveIntent['qr_code'] ?? ''))?></code>
          </div>
        <?php endif; ?>
      </div>

      <div class="card">
        <h2>3. 商户通道密钥配置（0600 落盘 · 留空保持原密钥不变）</h2>
        <form method="post" style="display:grid;gap:14px">
          <?=csrf_field()?>
          <input type="hidden" name="pf_action" value="save_channels">
          <fieldset style="border:1px solid var(--border);border-radius:10px;padding:12px">
            <legend style="font-weight:700;padding:0 6px">支付宝 RSA2 <?=!empty($chCfg['alipay_rsa2']['private_key']) ? '<span class="of-pill of-pill-ok">已配置私钥</span>' : ''?></legend>
            <label style="display:inline-block;margin-right:14px"><input type="checkbox" name="alipay_enabled" <?=!empty($chCfg['alipay_rsa2']['enabled']) ? 'checked' : ''?>> 启用</label>
            <label style="display:inline-block"><input type="checkbox" name="alipay_sandbox" <?=!empty($chCfg['alipay_rsa2']['sandbox']) ? 'checked' : ''?>> 沙箱环境（openapi-sandbox）</label>
            <div class="field"><label>AppID</label><input name="alipay_app_id" value="<?=htmlspecialchars((string)$chCfg['alipay_rsa2']['app_id'])?>" placeholder="202100..."></div>
            <div class="field"><label>应用私钥（RSA2 PEM 或纯 Base64，留空不改）</label><textarea name="alipay_private_key" rows="2" placeholder="已配置时留空即可"></textarea></div>
            <div class="field"><label>支付宝公钥（用于异步回调验签，留空不改）</label><textarea name="alipay_public_key" rows="2" placeholder="已配置时留空即可"></textarea></div>
          </fieldset>
          <fieldset style="border:1px solid var(--border);border-radius:10px;padding:12px">
            <legend style="font-weight:700;padding:0 6px">微信支付 APIv3 <?=!empty($chCfg['wechat_v3']['private_key']) ? '<span class="of-pill of-pill-ok">已配置私钥</span>' : ''?></legend>
            <label style="display:block;margin-bottom:8px"><input type="checkbox" name="wechat_enabled" <?=!empty($chCfg['wechat_v3']['enabled']) ? 'checked' : ''?>> 启用</label>
            <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(170px,1fr));gap:8px">
              <div class="field"><label>AppID</label><input name="wechat_app_id" value="<?=htmlspecialchars((string)$chCfg['wechat_v3']['app_id'])?>"></div>
              <div class="field"><label>商户号 MchID</label><input name="wechat_mch_id" value="<?=htmlspecialchars((string)$chCfg['wechat_v3']['mch_id'])?>"></div>
              <div class="field"><label>商户证书序列号</label><input name="wechat_serial_no" value="<?=htmlspecialchars((string)$chCfg['wechat_v3']['serial_no'])?>"></div>
              <div class="field"><label>APIv3 密钥（32 字节，留空不改）</label><input type="password" name="wechat_api_v3_key" placeholder="留空不改"></div>
            </div>
            <div class="field"><label>商户私钥 PEM（apiclient_key.pem，留空不改）</label><textarea name="wechat_private_key" rows="2"></textarea></div>
            <div class="field"><label>微信平台证书公钥 PEM（用于回调验签，留空不改）</label><textarea name="wechat_platform_cert" rows="2"></textarea></div>
          </fieldset>
          <fieldset style="border:1px solid var(--border);border-radius:10px;padding:12px">
            <legend style="font-weight:700;padding:0 6px">加密货币 USDT <?=!empty($chCfg['crypto']['address']) ? '<span class="of-pill of-pill-ok">已配置地址</span>' : ''?></legend>
            <label style="display:block;margin-bottom:8px"><input type="checkbox" name="crypto_enabled" <?=!empty($chCfg['crypto']['enabled']) ? 'checked' : ''?>> 启用</label>
            <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(170px,1fr));gap:8px">
              <div class="field"><label>币种网络</label><input name="crypto_currency" value="<?=htmlspecialchars((string)$chCfg['crypto']['currency'])?>"></div>
              <div class="field"><label>静态收款地址</label><input name="crypto_address" value="<?=htmlspecialchars((string)$chCfg['crypto']['address'])?>" placeholder="T... / 0x..."></div>
              <div class="field"><label>参考汇率（CNY）</label><input type="number" step="0.01" name="crypto_rate_cny" value="<?=htmlspecialchars((string)$chCfg['crypto']['rate_cny'])?>"></div>
              <div class="field"><label>链上回调 HMAC Secret</label><input type="password" name="crypto_notify_secret" placeholder="留空不改"></div>
            </div>
          </fieldset>
          <button class="btn btn-primary" style="width:fit-content">安全保存通道配置</button>
        </form>
      </div>
    <?php else: ?>
      <div class="card">
        <h2>通道密钥、原生收银台开关与 SKU 映射</h2>
        <form method="post">
          <?=csrf_field()?>
          <input type="hidden" name="pf_action" value="save_config">
          <label style="display:block;margin:8px 0"><input type="checkbox" name="native_checkout_enabled" <?=!empty($cfg['native_checkout_enabled']) ? 'checked' : ''?>> 启用 OpenFlow 原生四通道收银台（无需外部 PayFlow 容器）</label>
          <div class="field"><label>Webhook HMAC Secret</label><input type="password" name="webhook_secret" value="<?=htmlspecialchars((string)($cfg['webhook_secret'] ?? ''))?>"></div>
          <div class="field"><label>商品 SKU → OpenFlow 会员等级映射（每行一条 <code>sku=level</code>）</label><textarea name="sku_level_map" rows="3"><?=htmlspecialchars(implode("\n", $mapLines))?></textarea></div>
          <div class="field"><label>可选外部 PayFlow 地址（纯原生运行留空）</label><input name="upstream" value="<?=htmlspecialchars((string)($cfg['upstream'] ?? ''))?>"></div>
          <div class="field"><label>可选外部公网地址（纯原生运行留空）</label><input name="public_url" value="<?=htmlspecialchars((string)($cfg['public_url'] ?? ''))?>"></div>
          <div class="field"><label>API Key</label><input type="password" name="api_key" value="<?=htmlspecialchars((string)($cfg['api_key'] ?? ''))?>"></div>
          <label style="display:block;margin:8px 0"><input type="checkbox" name="inject_checkout_js" <?=!empty($cfg['inject_checkout_js']) ? 'checked' : ''?>> 前台注入外部 checkout.js</label>
          <button class="btn btn-primary">保存配置</button>
        </form>
      </div>
    <?php endif; ?>
    <?php
});
