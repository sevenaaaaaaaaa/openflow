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
    'id'          => $PID,
    'label'       => 'PayFlow 收款与订阅',
    'area'        => 'sales',
    'group'       => '交易',
    'badge'       => 'Flow',
    'sort'        => 10,
    'merged_into' => 'commerce',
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

// ── 插件配置与诊断页（日常财务、订单、异常核账、订阅、佣金已原生融合至 /commerce 统一交易中心）──
PluginSystem::register_admin_page($PID, function () use ($PID): void {
    require_once __DIR__ . '/../../lib/PayFlowWorkspace.php';
    payflow_render_workspace([
        'base_url'    => '/plugin-admin/' . $PID,
        'tab_param'   => 'tab',
        'mode'        => 'config',
        'embedded'    => false,
        'render_tabs' => true,
        'render_kpis' => false,
    ]);
});
