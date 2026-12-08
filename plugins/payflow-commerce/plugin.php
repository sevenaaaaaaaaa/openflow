<?php
declare(strict_types=1);
/**
 * 芭乐 Pay PayFlow 商业收款插件（Platform v3 · runtime: php-inproc · 标杆①）
 *
 * 严格对齐 PayFlow 生产 Webhook 契约（PayFlow\Service\WebhookDispatcher）：
 *  - 请求头：X-PayFlow-Signature = hmac_sha256(raw_body, webhook_secret)
 *           X-PayFlow-Event / X-PayFlow-Idempotency-Key
 *  - 接管 billing 能力槽（priority=50），取代损坏的内置 PaymentChannel / SubscriptionSystem
 *  - 自动维护本地交易与权益台账，按 SKU 映射同步 OpenFlow 会员等级，并向 EventBus 广播 commerce.* 事件
 *  - 可选在前台 body_end 自动注入 PayFlow checkout.js，并向 MCP Hub 注册 payflow_entitlement_check 工具
 */
if (!class_exists('PluginSystem')) return;

require_once __DIR__ . '/../../lib/FamilyBridge.php';
require_once __DIR__ . '/../../lib/EventBus.php';
require_once __DIR__ . '/../../lib/CapabilityProvider.php';

$PID = 'payflow-commerce';

function payflow_ledger_file(): string {
    return DATA_DIR . '/plugins/payflow-commerce/ledger.json';
}

function payflow_entitlements_file(): string {
    return DATA_DIR . '/plugins/payflow-commerce/entitlements.json';
}

/**
 * 校验 PayFlow Webhook HMAC 签名并执行权益状态机更新（纯函数，便于单测直接验证）
 *
 * @return array{ok:bool,status:int,deduped?:bool,event?:string,entitlement?:array,error?:string}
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
    $amount    = $data['amount'] ?? 0;

    $cfg = FamilyBridge::config('payflow-commerce');
    $skuMap = is_array($cfg['sku_level_map'] ?? null) ? $cfg['sku_level_map'] : [];
    $mappedLevel = (string)($skuMap[$product] ?? 'pro');

    // ① 幂等去重 + 写入本地交易台账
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

    // ② 权益状态机：激活/续期 vs 退款/取消/过期降级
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
        json_update(payflow_entitlements_file(), function (array $map) use ($email, $entState): array {
            $map[$email] = $entState;
            return $map;
        });

        // 同步更新 OpenFlow 本地会员等级（若该邮箱已在 members/index.json 中）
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

    // ③ 向 EventBus 广播标准化 CloudEvents 事件（驱动 LinkTo 播报、UserLoop 实名归因等）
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
        $email = strtolower(trim((string)($payload['email'] ?? '')));
        $map = json_read(payflow_entitlements_file());
        return ['ok' => true, 'data' => $map[$email] ?? ['email' => $email, 'active' => false, 'level' => 'free']];
    }
    if ($action === 'ledger') {
        $limit = max(1, min(200, (int)($payload['limit'] ?? 50)));
        return ['ok' => true, 'data' => array_slice(json_read(payflow_ledger_file()), 0, $limit)];
    }
    if ($action === 'entitlements') {
        return ['ok' => true, 'data' => json_read(payflow_entitlements_file())];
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
                if ($url !== '') {
                    return ['ok' => true, 'pay_url' => $url, 'url' => $url, 'data' => $res['data']];
                }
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
        return ['fallback' => true, 'error' => 'PayFlow upstream/public_url 未配置'];
    }
    return ['ok' => false, 'error' => '未知 billing 动作: ' . $action];
}, 50);

// 前台可选自动注入 PayFlow checkout.js
PluginSystem::register_front_slot('body_end', function () use ($PID): void {
    $cfg = FamilyBridge::config($PID);
    $base = rtrim((string)($cfg['public_url'] ?? ($cfg['upstream'] ?? '')), '/');
    if (empty($cfg['inject_checkout_js']) || $base === '') return;
    echo '<script src="' . htmlspecialchars($base . '/checkout.js', ENT_QUOTES, 'UTF-8') . '" defer></script>' . "\n";
});

// 注册入站 Webhook（auth=none，强依赖 HMAC 验签）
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

// 管理员查看本地权益与台账 API
PluginSystem::register_api_route($PID, 'GET', 'entitlements', function () {
    return PluginApiResponse::json(['entitlements' => json_read(payflow_entitlements_file())]);
}, ['auth' => 'admin']);

// 注册 MCP 工具：让 AI Agent 可核验任意邮箱的当前付费权益
PluginSystem::register_mcp_tool(
    $PID,
    'payflow_entitlement_check',
    '查询指定邮箱在 PayFlow 商业收款体系下的当前有效付费权益与会员等级',
    ['type' => 'object', 'properties' => ['email' => ['type' => 'string']], 'required' => ['email']],
    function (array $args): array {
        $email = strtolower(trim((string)($args['email'] ?? '')));
        $map = json_read(payflow_entitlements_file());
        return $map[$email] ?? ['email' => $email, 'active' => false, 'level' => 'free'];
    }
);

// 后台原生控制台页面
PluginSystem::register_admin_page($PID, function () use ($PID): void {
    $cfg = FamilyBridge::config($PID);
    $msg = '';
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        csrf_verify();
        $rawMap = trim((string)($_POST['sku_level_map'] ?? ''));
        $parsedMap = [];
        foreach (preg_split('/\R/', $rawMap) ?: [] as $line) {
            $parts = array_map('trim', explode('=', $line, 2));
            if (count($parts) === 2 && $parts[0] !== '' && $parts[1] !== '') {
                $parsedMap[$parts[0]] = $parts[1];
            }
        }
        $cfg = [
            'upstream'           => rtrim(trim((string)($_POST['upstream'] ?? '')), '/'),
            'public_url'         => rtrim(trim((string)($_POST['public_url'] ?? '')), '/'),
            'api_key'            => trim((string)($_POST['api_key'] ?? '')),
            'webhook_secret'     => trim((string)($_POST['webhook_secret'] ?? '')),
            'inject_checkout_js' => !empty($_POST['inject_checkout_js']),
            'sku_level_map'      => $parsedMap,
        ];
        FamilyBridge::saveConfig($PID, $cfg);
        $msg = 'PayFlow 商业收款配置已保存。';
    }

    $health = FamilyBridge::health($PID, ['health' => '/api/v1/version'], isset($_GET['check']));
    $ledger = json_read(payflow_ledger_file());
    $ents   = json_read(payflow_entitlements_file());
    $site   = function_exists('site_config_get') ? rtrim((string)site_config_get('site_url', ''), '/') : '';
    $mapLines = [];
    foreach ((array)($cfg['sku_level_map'] ?? []) as $k => $v) $mapLines[] = $k . '=' . $v;
    ?>
    <h1>芭乐 Pay PayFlow · 统一收款与订阅中心</h1>
    <p class="sub">接管 OpenFlow <code>billing</code> 能力槽：收款、续费重试、退款撤权、会员权益同步与前台一行嵌入收银台。</p>
    <?php if ($msg): ?><?=msg('success', $msg)?><?php endif; ?>

    <div class="stats" style="grid-template-columns:repeat(3,1fr)">
      <div class="stat-card"><div class="num"><?=count($ledger)?></div><div class="label">已接收交易事件</div></div>
      <div class="stat-card"><div class="num"><?=count(array_filter($ents, fn($e) => !empty($e['active'])))?></div><div class="label">有效付费权益</div></div>
      <div class="stat-card"><div class="num" style="font-size:18px"><?=htmlspecialchars($health['status'])?></div><div class="label">PayFlow 服务状态</div></div>
    </div>

    <div class="card">
      <h2>1. 接入配置</h2>
      <p class="hint" style="margin-bottom:10px">在 PayFlow 后台 Webhook 填写入站地址：<code><?=htmlspecialchars($site . '/api/plugin/payflow-commerce/webhook')?></code></p>
      <form method="post">
        <?= csrf_field() ?>
        <div class="field"><label>PayFlow 内部服务地址（Upstream）</label><input name="upstream" value="<?=htmlspecialchars((string)($cfg['upstream'] ?? ''))?>" placeholder="http://127.0.0.1:8787 或 https://nownexts.com/payflow"></div>
        <div class="field"><label>PayFlow 公网访问地址（用于前台加载 checkout.js）</label><input name="public_url" value="<?=htmlspecialchars((string)($cfg['public_url'] ?? ''))?>" placeholder="https://nownexts.com/payflow"></div>
        <div class="field"><label>PayFlow API Key</label><input type="password" name="api_key" value="<?=htmlspecialchars((string)($cfg['api_key'] ?? ''))?>"></div>
        <div class="field"><label>Webhook HMAC Secret（与 PayFlow 一致）</label><input type="password" name="webhook_secret" value="<?=htmlspecialchars((string)($cfg['webhook_secret'] ?? ''))?>"></div>
        <div class="field"><label>商品 SKU → OpenFlow 会员等级映射 <span class="hint">每行一条，格式 sku=level</span></label><textarea name="sku_level_map" rows="3" placeholder="solo_monthly=solo&#10;growth_yearly=growth"><?=htmlspecialchars(implode("\n", $mapLines))?></textarea></div>
        <label style="display:block;margin:10px 0"><input type="checkbox" name="inject_checkout_js" <?=!empty($cfg['inject_checkout_js']) ? 'checked' : ''?>> 前台自动注入 PayFlow <code>checkout.js</code> 收银台脚本</label>
        <div style="display:flex;gap:8px"><button class="btn btn-primary">保存配置</button><a href="?check=1" class="btn btn-ghost">刷新连通性检测</a></div>
      </form>
    </div>

    <div class="card">
      <h2>2. 最近 Webhook 交易台账（<?=count($ledger)?>）</h2>
      <?php if (!$ledger): ?>
      <?=empty_state('尚未收到 PayFlow 交易事件', '配置好上方 Webhook Secret 并在 PayFlow 触发一次测试事件后，订单与权益变化会实时同步到这里。', '刷新状态', '/plugin-admin/payflow-commerce?check=1')?>
      <?php else: ?>
      <table>
        <thead><tr><th>事件</th><th>订单号</th><th>邮箱</th><th>商品</th><th>金额</th><th>时间</th></tr></thead>
        <tbody>
          <?php foreach (array_slice($ledger, 0, 25) as $r): ?>
          <tr>
            <td><span class="badge badge-gray"><?=htmlspecialchars((string)($r['event'] ?? ''))?></span></td>
            <td class="mono"><?=htmlspecialchars((string)($r['order_no'] ?? ''))?></td>
            <td><?=htmlspecialchars((string)($r['email'] ?? ''))?></td>
            <td class="mono"><?=htmlspecialchars((string)($r['product'] ?? ''))?></td>
            <td><?=htmlspecialchars((string)($r['amount'] ?? ''))?></td>
            <td class="text-sm text-muted"><?=htmlspecialchars((string)($r['received_at'] ?? ''))?></td>
          </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
      <?php endif; ?>
    </div>
    <?php
});
