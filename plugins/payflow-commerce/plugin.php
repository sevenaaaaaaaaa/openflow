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

$PID = 'payflow-commerce';

/** @deprecated 影子文件路径仅保留兼容镜像，唯一真源已收编至 SQLite pf_orders / pf_entitlements */
function payflow_ledger_file(): string {
    return DATA_DIR . '/plugins/payflow-commerce/ledger.json';
}

function payflow_entitlements_file(): string {
    return DATA_DIR . '/plugins/payflow-commerce/entitlements.json';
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
    $grantEvents  = ['order.paid', 'subscription.created', 'subscription.renewed', 'subscription.active'];
    $revokeEvents = ['order.refunded', 'subscription.canceled', 'subscription.expired'];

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

        // 同步订单与虚拟货发货 / 冻结佣金到 SQLite 真源
        if ($orderNo !== '' && $eventType === 'order.paid') {
            $now = date('c');
            Database::execute(
                "INSERT OR IGNORE INTO pf_orders
                 (order_no, email, product_slug, amount, original_amount, discount_amount, currency, channel, coupon_code, ref_code, status, delivery_type, idempotency_key, invoice_no, paid_at, refunded_at, created_at, updated_at)
                 VALUES (?,?,?,?,?,0,'CNY','manual','',?,'paid','license',?,'',?,'',?,?)",
                [$orderNo, $email, $product, $amount, $amount, $refCode, $idemKey, $now, $now, $now]
            );
            pf_auto_deliver(['order_no' => $orderNo, 'email' => $email, 'product_slug' => $product, 'delivery_type' => 'license']);
            if ($refCode !== '' && $amount > 0.0) {
                pf_commission_record($refCode, '', $orderNo, $email, $amount);
            }
        } elseif ($orderNo !== '' && $eventType === 'order.refunded') {
            $now = date('c');
            Database::execute("UPDATE pf_orders SET status = 'refunded', refunded_at = ?, updated_at = ? WHERE order_no = ?", [$now, $now, $orderNo]);
            Database::execute("UPDATE pf_commissions SET status = 'clawed_back', updated_at = ? WHERE order_no = ? AND status IN ('frozen','available')", [$now, $orderNo]);
        }

        json_update(payflow_entitlements_file(), function (array $map) use ($email, $entState): array {
            $map[$email] = $entState;
            return $map;
        });

        $memFile = DATA_DIR . '/members/index.json';
        if (is_file($memFile)) {
            json_update($memFile, function (array $members) use ($email, $newLevel): array {
                foreach ($members as $i => $m) {
                    if (is_array($m) && strtolower((string)($m['email'] ?? '')) === $email) {
                        $members[$i]['level'] = $newLevel;
                        $members[$i]['updated_at'] = date('Y-m-d H:i:s');
                        break;
                    }
                }
                return $members;
            });
        }
    }

    // ③ 向 EventBus 广播标准化 CloudEvents 事件
    $busType = match ($eventType) {
        'order.paid'                                                => 'commerce.order.paid',
        'order.refunded'                                            => 'commerce.refunded',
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
        $ledger = json_read(payflow_ledger_file());
        if (!$ledger) {
            pf_commerce_ensure();
            $ledger = Database::query("SELECT order_no, email, product_slug AS product, amount, status AS event, updated_at AS received_at FROM pf_orders ORDER BY updated_at DESC LIMIT {$limit}");
        }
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
                return ['ok' => true, 'pay_url' => '/order-success?order_no=' . urlencode($ono), 'url' => '/order-success?order_no=' . urlencode($ono), 'order' => $ord['order']];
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

PluginSystem::register_api_route($PID, 'GET', 'verify-license', function () use ($PID) {
    $cfg = FamilyBridge::config($PID);
    $apiKey = trim((string)($_SERVER['HTTP_X_API_KEY'] ?? ($_GET['api_key'] ?? 'public')));
    $rl = pf_rate_limit_check($apiKey, max(10, (int)($cfg['rate_limit_per_min'] ?? 60)));
    if (!$rl['allowed']) return PluginApiResponse::error('请求过于频繁，请稍后重试', 429);
    return PluginApiResponse::json(pf_verify_license((string)($_GET['license_key'] ?? '')));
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

// ── 后台全原生 6 页签商业收口控制台 ──
PluginSystem::register_admin_page($PID, function () use ($PID): void {
    $cfg = FamilyBridge::config($PID);
    $msg = '';
    $msgType = 'success';
    $operator = (string)($_SESSION['admin_user'] ?? 'admin');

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
            $r = pf_order_mark_paid(trim((string)($_POST['order_no'] ?? '')));
            $msg = !empty($r['ok']) ? '已确认收款，自动完成权益激活、虚拟货发货并广播开课/CDP 归因。' : ('确认失败：' . (string)($r['error'] ?? ''));
        } elseif ($act === 'refund_order') {
            $r = pf_order_refund(trim((string)($_POST['order_no'] ?? '')), 'admin_refund');
            $msg = !empty($r['ok']) ? '已执行退款、权益回收、佣金回扣并通知学院自动撤权。' : ('退款失败：' . (string)($r['error'] ?? ''));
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
    $orders = $tab === 'orders' ? Database::query("SELECT * FROM pf_orders ORDER BY created_at DESC LIMIT 100") : [];
    $subs = $tab === 'subscriptions' ? Database::query("SELECT * FROM pf_subscriptions ORDER BY updated_at DESC LIMIT 100") : [];
    $coupons = $tab === 'coupons' ? Database::query("SELECT * FROM pf_coupons ORDER BY created_at DESC LIMIT 100") : [];
    $comms = $tab === 'commissions' ? Database::query("SELECT * FROM pf_commissions ORDER BY created_at DESC LIMIT 100") : [];
    $wds = $tab === 'commissions' ? Database::query("SELECT * FROM pf_withdrawals ORDER BY created_at DESC LIMIT 50") : [];
    $deliveries = $tab === 'deliveries' ? Database::query("SELECT * FROM pf_deliveries ORDER BY created_at DESC LIMIT 100") : [];
    $mapLines = [];
    foreach ((array)($cfg['sku_level_map'] ?? []) as $k => $v) $mapLines[] = $k . '=' . $v;
    ?>
    <h1>芭乐 Pay PayFlow · 原生收款与商业收口中心</h1>
    <p class="sub">四通道收款 · 1/3/5 天订阅续费重试与宽限期降级 · 优惠券/兑换券 · 佣金冻结/解冻提现与 <a href="/partner" target="_blank"><code>/partner</code> 业绩页</a> · 虚拟货自动发货。</p>
    <?php if ($msg): ?><?=msg($msgType, $msg)?><?php endif; ?>

    <div class="grid" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(145px,1fr));gap:10px;margin-bottom:16px">
      <div class="card"><div class="muted">成交订单 / 总额</div><div style="font-size:20px;font-weight:700"><?=$rev['paid_orders']?> · ¥<?=number_format($rev['gross_revenue'], 2)?></div></div>
      <div class="card"><div class="muted">有效付费权益</div><div style="font-size:20px;font-weight:700"><?=$rev['active_entitlements']?></div></div>
      <div class="card"><div class="muted">待审提现</div><div style="font-size:20px;font-weight:700"><?=$rev['pending_withdrawals']?> · ¥<?=number_format($rev['pending_wd_amount'], 2)?></div></div>
      <div class="card"><div class="muted">退款笔数</div><div style="font-size:20px;font-weight:700"><?=$rev['refunded_orders']?></div></div>
    </div>

    <div class="flex gap-2 mb-4" style="flex-wrap:wrap">
      <a class="btn <?=$tab === 'orders' ? 'btn-primary' : 'btn-ghost'?>" href="/plugin-admin/<?=$PID?>?tab=orders">四通道订单与确认</a>
      <a class="btn <?=$tab === 'subscriptions' ? 'btn-primary' : 'btn-ghost'?>" href="/plugin-admin/<?=$PID?>?tab=subscriptions">订阅与 1/3/5 天重试</a>
      <a class="btn <?=$tab === 'coupons' ? 'btn-primary' : 'btn-ghost'?>" href="/plugin-admin/<?=$PID?>?tab=coupons">优惠券与兑换券</a>
      <a class="btn <?=$tab === 'commissions' ? 'btn-primary' : 'btn-ghost'?>" href="/plugin-admin/<?=$PID?>?tab=commissions">分销佣金与提现 (<?=$rev['pending_withdrawals']?>)</a>
      <a class="btn <?=$tab === 'deliveries' ? 'btn-primary' : 'btn-ghost'?>" href="/plugin-admin/<?=$PID?>?tab=deliveries">虚拟货自动发货</a>
      <a class="btn <?=$tab === 'config' ? 'btn-primary' : 'btn-ghost'?>" href="/plugin-admin/<?=$PID?>?tab=config">通道与 SKU 配置</a>
    </div>

    <?php if ($tab === 'orders'): ?>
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
                  <?php if ($o['status'] === 'pending'): ?>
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
      <div class="card">
        <h2>订阅周期与 1 / 3 / 5 天失败重试队列（<?=count($subs)?>）</h2>
        <?php if (!$subs): ?>
          <?=empty_state('暂无订阅记录', '创建周期订阅后，系统到期自动生成续费单，扣款失败按 1/3/5 天重试，宽限期满自动降级。', '返回订单页', '/plugin-admin/' . $PID . '?tab=orders')?>
        <?php else: ?>
          <table>
            <thead><tr><th>订阅 ID</th><th>邮箱</th><th>SKU</th><th>状态</th><th>重试次数 / 下次重试</th><th>当前周期截止</th></tr></thead>
            <tbody>
              <?php foreach ($subs as $s): ?>
              <tr>
                <td><code><?=htmlspecialchars((string)$s['id'])?></code></td>
                <td><?=htmlspecialchars((string)$s['email'])?></td>
                <td><code><?=htmlspecialchars((string)$s['product_slug'])?></code></td>
                <td><strong><?=htmlspecialchars((string)$s['status'])?></strong></td>
                <td><?=(int)$s['retry_count']?> 次 <?=htmlspecialchars((string)$s['next_retry_at'])?></td>
                <td><?=htmlspecialchars(substr((string)$s['current_period_end'], 0, 19))?></td>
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
