<?php
declare(strict_types=1);
/**
 * 触级 UserLoop 统一引擎插件 v2.0（Platform v3 · runtime: service）
 *
 * 合并原 userloop-tracker + userloop-bridge 能力，并接入 EventBus 与 ma_cdp 能力槽：
 *  1. 订阅 commerce.order.paid 与 landing.form.submitted，自动沉淀实名档案并同步至 UserLoop /api/v1/identify
 *  2. 旁路转发 cdp_event_received 至 UserLoop /api/v1/ingest（2 秒超时、失败静默、绝不阻塞主链路）
 *  3. 提供邮件/抑制名单/自动化/能力自述触达桥接 API（X-UserLoop-Bridge Token 鉴权）
 *  4. 接管 ma_cdp 能力槽（priority=50），后台「个性化 → 营销自动化」内嵌 UserLoop 旅程审批台
 *  5. 注册 MCP 工具 userloop_user_profile 供 AI Agent 查询实名画像与归因记录
 */
if (!class_exists('PluginSystem')) return;

require_once __DIR__ . '/../../lib/PluginSDK.php';
require_once __DIR__ . '/../../lib/FamilyBridge.php';
require_once __DIR__ . '/../../lib/EventBus.php';
require_once __DIR__ . '/../../lib/CapabilityProvider.php';

$PID = 'userloop-engine';
$p = plugin($PID);

function userloop_identities_file(): string {
    return DATA_DIR . '/plugins/userloop-engine/identities.json';
}

/**
 * 平滑迁移旧版 userloop-tracker + userloop-bridge 配置到 userloop-engine（幂等，仅在尚未配置时执行一次）
 *
 * @return array{migrated:bool,fields:list<string>}
 */
function userloop_migrate_legacy_config(): array {
    $cur = FamilyBridge::config('userloop-engine');
    if (!empty($cur['upstream']) || !empty($cur['bridge_token']) || !empty($cur['migrated_from_legacy'])) {
        return ['migrated' => false, 'fields' => []];
    }
    $trackerFile = DATA_DIR . '/plugins/userloop-tracker/config.json';
    $bridgeFile  = DATA_DIR . '/plugins/userloop-bridge/config.json';
    $oldTracker = is_file($trackerFile) ? json_read($trackerFile) : [];
    $oldBridge  = is_file($bridgeFile) ? json_read($bridgeFile) : [];
    if (!$oldTracker && !$oldBridge) {
        return ['migrated' => false, 'fields' => []];
    }

    $fields = [];
    $merged = $cur;
    if (!empty($oldTracker['userloop_url'])) {
        $merged['upstream']   = rtrim((string)$oldTracker['userloop_url'], '/');
        $merged['public_url'] = $merged['upstream'];
        $fields[] = 'upstream';
    }
    if (!empty($oldTracker['api_token'])) {
        $merged['api_token'] = (string)$oldTracker['api_token'];
        $fields[] = 'api_token';
    }
    if (isset($oldTracker['forward_events'])) {
        $merged['forward_events'] = (bool)$oldTracker['forward_events'];
        $fields[] = 'forward_events';
    }
    if (!empty($oldBridge['bridge_token'])) {
        $merged['bridge_token'] = (string)$oldBridge['bridge_token'];
        $fields[] = 'bridge_token';
    }
    if ($fields) {
        $merged['embed_url'] = (string)($merged['embed_url'] ?? '/svc/userloop/');
        $merged['migrated_from_legacy'] = true;
        $merged['migrated_at'] = date('c');
        FamilyBridge::saveConfig('userloop-engine', $merged);
        return ['migrated' => true, 'fields' => $fields];
    }
    return ['migrated' => false, 'fields' => []];
}

// 启动时静默尝试一次性平滑迁移旧插件配置
userloop_migrate_legacy_config();

/**
 * 幂等沉淀并归并一条实名用户档案（自动拉升匿名访客实名率）
 *
 * @return array{ok:bool,identity?:array<string,mixed>,forwarded?:bool,error?:string}
 */
function userloop_record_identity(array $in, string $source = 'event_bus'): array {
    $email = strtolower(trim((string)($in['email'] ?? '')));
    $phone = trim((string)($in['phone'] ?? ''));
    $distinctId = trim((string)($in['distinct_id'] ?? $in['visitor_id'] ?? ''));
    if ($email === '' && $phone === '' && $distinctId === '') {
        return ['ok' => false, 'error' => '至少需要 email、phone 或 distinct_id 之一'];
    }
    $key = $email !== '' ? $email : ($phone !== '' ? 'phone:' . $phone : 'did:' . $distinctId);
    $now = date('c');
    $saved = [];

    json_update(userloop_identities_file(), function (array $map) use ($key, $email, $phone, $distinctId, $in, $source, $now, &$saved): array {
        $prev = is_array($map[$key] ?? null) ? $map[$key] : [];
        $sources = is_array($prev['sources'] ?? null) ? $prev['sources'] : [];
        if (!in_array($source, $sources, true)) $sources[] = $source;

        $products = is_array($prev['products'] ?? null) ? $prev['products'] : [];
        $prod = trim((string)($in['product'] ?? ''));
        if ($prod !== '' && !in_array($prod, $products, true)) $products[] = $prod;

        $saved = [
            'key'         => $key,
            'email'       => $email !== '' ? $email : (string)($prev['email'] ?? ''),
            'phone'       => $phone !== '' ? $phone : (string)($prev['phone'] ?? ''),
            'distinct_id' => $distinctId !== '' ? $distinctId : (string)($prev['distinct_id'] ?? ('of_' . substr(md5($key), 0, 12))),
            'member_id'   => (string)($in['member_id'] ?? $prev['member_id'] ?? ''),
            'level'       => (string)($in['level'] ?? $prev['level'] ?? ''),
            'last_slug'   => (string)($in['slug'] ?? $prev['last_slug'] ?? ''),
            'products'    => $products,
            'sources'     => $sources,
            'event_count' => (int)($prev['event_count'] ?? 0) + 1,
            'first_seen'  => (string)($prev['first_seen'] ?? $now),
            'updated_at'  => $now,
        ];
        $map[$key] = $saved;
        return $map;
    });

    // 若已配置 UserLoop 上游且启用出站同步，旁路推送 /api/v1/identify（2s 超时、失败静默）
    $forwarded = false;
    $cfg = FamilyBridge::config('userloop-engine');
    if (!empty($cfg['upstream']) && !empty($cfg['forward_events'])) {
        $headers = [];
        if (!empty($cfg['api_token'])) $headers[] = 'X-UserLoop-Token: ' . (string)$cfg['api_token'];
        $r = FamilyBridge::request('userloop-engine', 'POST', '/api/v1/identify', [
            'distinct_id' => $saved['distinct_id'],
            'email'       => $saved['email'],
            'phone'       => $saved['phone'],
            'traits'      => [
                'source'    => $source,
                'level'     => $saved['level'],
                'products'  => $saved['products'],
                'last_slug' => $saved['last_slug'],
            ],
        ], [
            'base_url' => (string)$cfg['upstream'],
            'headers'  => $headers,
            'timeout'  => 2,
        ]);
        $forwarded = !empty($r['ok']);
    }

    EventBus::publish('cdp.identity.merged', [
        'key'         => $saved['key'],
        'email'       => $saved['email'],
        'phone'       => $saved['phone'],
        'distinct_id' => $saved['distinct_id'],
        'source'      => $source,
    ], 'plugin:userloop-engine', 'ul_id:' . $key . ':' . $source . ':' . (string)($saved['event_count'] ?? 1));

    return ['ok' => true, 'identity' => $saved, 'forwarded' => $forwarded];
}

// ── 侧边栏挂载：个性化 Personalize → 营销自动化 ──
PluginSystem::register_admin_menu([
    'id'    => $PID,
    'label' => '触级 AI 旅程与 CDP',
    'area'  => 'personalize',
    'group' => '营销自动化',
    'badge' => 'Flow',
    'sort'  => 15,
]);

// ── 接管 ma_cdp 能力槽（priority=50 > native 10）──
CapabilityProvider::register('ma_cdp', $PID, function (string $action, array $payload) use ($PID): array {
    $cfg = FamilyBridge::config($PID);
    if ($action === 'identify') {
        return userloop_record_identity($payload, (string)($payload['source'] ?? 'capability'));
    }
    if ($action === 'profile') {
        $email = strtolower(trim((string)($payload['email'] ?? '')));
        $map = json_read(userloop_identities_file());
        return ['ok' => true, 'data' => $email !== '' ? ($map[$email] ?? null) : array_values($map)];
    }
    if ($action === 'list_identities') {
        return ['ok' => true, 'data' => array_values(json_read(userloop_identities_file()))];
    }
    if ($action === 'health') {
        $h = FamilyBridge::health($PID, ['health' => '/health', 'default_upstream' => (string)($cfg['upstream'] ?? '')]);
        if (!$h['ok']) return ['fallback' => true, 'error' => $h['detail']];
        return ['ok' => true, 'data' => $h];
    }
    return ['ok' => false, 'error' => '未知 ma_cdp 动作: ' . $action];
}, 50);

// ── 订阅 EventBus：自动实名归因（成交 + 落地页留资）──
EventBus::subscribe('commerce.order.paid', function (array $ev): void {
    $d = is_array($ev['data'] ?? null) ? $ev['data'] : [];
    if (!empty($d['email'])) {
        userloop_record_identity($d, 'payflow:order.paid');
    }
}, 'userloop-engine');

EventBus::subscribe('landing.form.submitted', function (array $ev): void {
    $d = is_array($ev['data'] ?? null) ? $ev['data'] : [];
    if (!empty($d['email']) || !empty($d['phone'])) {
        userloop_record_identity($d, 'websflow:lead');
    }
}, 'userloop-engine');

// ── 旁路转发 CDP 行为事件（原样返回，永不阻塞主链路）──
$p->filter('cdp_event_received', function ($entry) use ($PID) {
    if (!is_array($entry)) return $entry;
    $cfg = FamilyBridge::config($PID);
    if (empty($cfg['upstream']) || empty($cfg['forward_events'])) return $entry;
    $props = (array)($entry['properties'] ?? []);
    $payload = [
        'distinct_id' => $entry['visitor_id'] ?? ('of_' . substr(md5((string)($entry['member_id'] ?? '')), 0, 12)),
        'event'       => $entry['event'] ?? 'unknown',
        'props'       => array_merge($props, [
            'url'                 => $entry['url'] ?? '',
            'referrer'            => $entry['referrer'] ?? '',
            'openflow_member_id'  => (string)($entry['member_id'] ?? ''),
            'openflow_visitor_id' => (string)($entry['visitor_id'] ?? ''),
        ]),
        'source'   => 'openflow',
        'event_id' => $entry['message_id'] ?? ('of_' . md5((string)json_encode($entry))),
        'ts'       => isset($entry['timestamp']) ? date('c', (int)strtotime((string)$entry['timestamp'])) : date('c'),
    ];
    if (!empty($props['email'])) $payload['email'] = (string)$props['email'];
    $headers = [];
    if (!empty($cfg['api_token'])) $headers[] = 'X-UserLoop-Token: ' . (string)$cfg['api_token'];
    FamilyBridge::request($PID, 'POST', '/api/v1/ingest', $payload, [
        'base_url' => (string)$cfg['upstream'],
        'headers'  => $headers,
        'timeout'  => 2,
    ]);
    return $entry;
});

// ── 可选前台埋点脚本注入（显式开启且填了 public_url 才注入）──
PluginSystem::register_front_slot('body_end', function () use ($PID): void {
    $cfg = FamilyBridge::config($PID);
    if (empty($cfg['inject_tracker'])) return;
    $pub = rtrim((string)($cfg['public_url'] ?? ''), '/');
    if ($pub === '') return;
    echo "\n<script src=\"" . htmlspecialchars($pub . '/track.js', ENT_QUOTES, 'UTF-8') . "\" defer></script>\n";
});

// ── 服务间触达桥接鉴权 ──
$bridgeGuard = static function () use ($PID): ?string {
    $cfg = FamilyBridge::config($PID);
    $expect = (string)($cfg['bridge_token'] ?? $cfg['secret'] ?? '');
    if ($expect === '') return 'bridge_token 未配置';
    $got = (string)($_SERVER['HTTP_X_USERLOOP_BRIDGE'] ?? '');
    if (!hash_equals($expect, $got)) return '鉴权失败';
    return null;
};

// ── API 端点：健康 / 能力 / 邮件 / 抑制名单 / 自动化触发 ──
PluginSystem::register_api_route($PID, 'GET', 'health', function () use ($PID) {
    $h = FamilyBridge::health($PID, ['health' => '/health'], true);
    return PluginApiResponse::json($h);
}, ['auth' => 'admin']);

PluginSystem::register_api_route($PID, 'GET', 'capabilities', function () use ($bridgeGuard) {
    if ($err = $bridgeGuard()) return PluginApiResponse::error($err, 401);
    require_once __DIR__ . '/../../lib/MailChannel.php';
    $channels = function_exists('mail_channels') ? mail_channels() : [];
    $enabled = [];
    foreach ($channels as $k => $c) {
        if ($k !== '_default' && is_array($c) && !empty($c['enabled'])) $enabled[] = $k;
    }
    return PluginApiResponse::json(['channels' => [
        'email'      => $enabled,
        'automation' => function_exists('flow_handle') ? ['flow_handle'] : [],
        'identities' => count(json_read(userloop_identities_file())),
    ]]);
}, ['auth' => 'none']);

PluginSystem::register_api_route($PID, 'POST', 'mail', function (array $req) use ($bridgeGuard) {
    if ($err = $bridgeGuard()) return PluginApiResponse::error($err, 401);
    $d = (array)($req['body'] ?? []);
    $to = trim((string)($d['to'] ?? ''));
    $subject = (string)($d['subject'] ?? '');
    $html = (string)($d['html'] ?? '');
    if ($to === '' || $subject === '') return PluginApiResponse::error('缺少 to 或 subject', 422);
    require_once __DIR__ . '/../../lib/MailChannel.php';
    require_once __DIR__ . '/../../lib/EmailDeliverability.php';
    if (function_exists('email_is_suppressed') && email_is_suppressed($to)) {
        return PluginApiResponse::json(['ok' => false, 'suppressed' => true, 'message' => '收件人在抑制名单']);
    }
    $channel = (string)($d['channel'] ?? '');
    $ok = function_exists('mail_send') && mail_send($to, $subject, $html, $channel);
    if (!$ok) return PluginApiResponse::error('mail_send 失败');
    return PluginApiResponse::json(['ref' => 'mail:' . substr(md5($to . $subject . microtime()), 0, 16), 'channel' => $channel ?: 'default']);
}, ['auth' => 'none']);

PluginSystem::register_api_route($PID, 'POST', 'suppress', function (array $req) use ($bridgeGuard) {
    if ($err = $bridgeGuard()) return PluginApiResponse::error($err, 401);
    require_once __DIR__ . '/../../lib/EmailDeliverability.php';
    if (!function_exists('email_suppress')) return PluginApiResponse::error('EmailDeliverability 不可用');
    $d = (array)($req['body'] ?? []);
    $email = trim((string)($d['email'] ?? ''));
    if ($email === '') return PluginApiResponse::error('缺少 email', 422);
    $ok = email_suppress($email, (string)($d['reason'] ?? 'userloop_unsubscribe'));
    return $ok ? PluginApiResponse::json(['email' => $email]) : PluginApiResponse::error('写入抑制名单失败');
}, ['auth' => 'none']);

PluginSystem::register_api_route($PID, 'POST', 'automation', function (array $req) use ($bridgeGuard) {
    if ($err = $bridgeGuard()) return PluginApiResponse::error($err, 401);
    require_once __DIR__ . '/../../lib/FlowSystem.php';
    if (!function_exists('flow_handle')) return PluginApiResponse::error('FlowSystem 不可用');
    $d = (array)($req['body'] ?? []);
    $event = trim((string)($d['event'] ?? ''));
    if ($event === '') return PluginApiResponse::error('缺少 event', 422);
    $ctx = [
        'uid'         => (string)($d['visitor_id'] ?? ''),
        'email'       => (string)($d['email'] ?? ''),
        'member_id'   => (string)($d['member_id'] ?? ''),
        'source'      => 'userloop',
        'loop_id'     => (string)($d['loop_id'] ?? ''),
        'template_id' => (string)($d['template_id'] ?? ''),
        'message'     => (string)($d['message'] ?? ''),
        'extra'       => (array)($d['extra'] ?? []),
    ];
    $r = flow_handle($event, $ctx);
    EventBus::publish('ma.journey.triggered', ['event' => $event, 'email' => $ctx['email'], 'loop_id' => $ctx['loop_id']], 'plugin:userloop-engine');
    return PluginApiResponse::json(['triggered' => true, 'event' => $event, 'triggers' => $r['triggers'] ?? []]);
}, ['auth' => 'none']);

// ── MCP 工具：供 AI Agent 查询实名画像 ──
PluginSystem::register_mcp_tool(
    $PID,
    'userloop_user_profile',
    '按邮箱查询触级 UserLoop 同步到 OpenFlow 的实名用户档案与成交/留资归因（不传 email 返回最近 20 条）',
    [
        'type'       => 'object',
        'properties' => [
            'email' => ['type' => 'string', 'description' => '可选：用户邮箱'],
        ],
    ],
    function (array $args): array {
        $email = strtolower(trim((string)($args['email'] ?? '')));
        $map = json_read(userloop_identities_file());
        if ($email !== '') {
            return ['found' => isset($map[$email]), 'profile' => $map[$email] ?? null];
        }
        return ['count' => count($map), 'profiles' => array_slice(array_values($map), 0, 20)];
    }
);

// ── 后台三页签管理壳（微前端内嵌 + 实名台账 + 配置）──
PluginSystem::register_admin_page($PID, function () use ($PID): void {
    $cfg = FamilyBridge::config($PID);
    $msg = '';
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        csrf_verify();
        $cfg = [
            'upstream'       => rtrim(trim((string)($_POST['upstream'] ?? '')), '/'),
            'public_url'     => rtrim(trim((string)($_POST['public_url'] ?? '')), '/'),
            'embed_url'      => trim((string)($_POST['embed_url'] ?? '/svc/userloop/')),
            'api_token'      => trim((string)($_POST['api_token'] ?? '')),
            'bridge_token'   => trim((string)($_POST['bridge_token'] ?? '')),
            'forward_events' => !empty($_POST['forward_events']),
            'inject_tracker' => !empty($_POST['inject_tracker']),
        ];
        FamilyBridge::saveConfig($PID, $cfg);
        $msg = '触级 UserLoop 引擎配置已保存。';
    }

    $tab = (string)($_GET['tab'] ?? 'identities');
    $identities = array_values(json_read(userloop_identities_file()));
    $health = FamilyBridge::health($PID, ['health' => '/health']);
    $embedUrl = (string)($cfg['embed_url'] ?? '/svc/userloop/');
    ?>
    <h1>触级 UserLoop · AI 旅程与 CDP 引擎</h1>
    <p class="sub">接管 <code>ma_cdp</code> 能力槽：自动消费 PayFlow 成交与 WebsFlow 表单留资事件拉升实名归因率，并为 UserLoop 提供 OpenFlow 邮件/自动化触达桥接。</p>
    <?php if ($msg): ?><?=msg('success', $msg)?><?php endif; ?>

    <div class="flex gap-2 mb-4">
      <a class="btn <?=$tab === 'identities' ? 'btn-primary' : 'btn-ghost'?>" href="/plugin-admin/<?=$PID?>?tab=identities">实名归因台账 (<?=count($identities)?>)</a>
      <a class="btn <?=$tab === 'console' ? 'btn-primary' : 'btn-ghost'?>" href="/plugin-admin/<?=$PID?>?tab=console">旅程审批台</a>
      <a class="btn <?=$tab === 'config' ? 'btn-primary' : 'btn-ghost'?>" href="/plugin-admin/<?=$PID?>?tab=config">引擎配置（<?=$health['ok'] ? '在线' : '待连接'?>）</a>
    </div>

    <?php if ($tab === 'console'): ?>
      <?=FamilyBridge::renderEmbeddedHost($PID, $embedUrl, ['height' => '740px', 'title' => '触级 UserLoop 控制台'])?>
    <?php elseif ($tab === 'config'): ?>
      <div class="card">
        <h2>UserLoop Sidecar 与触达桥配置</h2>
        <form method="post">
          <?=csrf_field()?>
          <div class="field"><label>上游服务地址（内网或反代）</label><input name="upstream" value="<?=htmlspecialchars((string)($cfg['upstream'] ?? ''))?>" placeholder="http://127.0.0.1:8600"></div>
          <div class="field"><label>公开访问地址（用于前台加载 track.js）</label><input name="public_url" value="<?=htmlspecialchars((string)($cfg['public_url'] ?? ''))?>" placeholder="https://your-domain.com/svc/userloop"></div>
          <div class="field"><label>后台内嵌路径（推荐走 Caddy 网关）</label><input name="embed_url" value="<?=htmlspecialchars($embedUrl)?>" placeholder="/svc/userloop/"></div>
          <div class="field"><label>UserLoop API Token（X-UserLoop-Token）</label><input type="password" name="api_token" value="<?=htmlspecialchars((string)($cfg['api_token'] ?? ''))?>"></div>
          <div class="field"><label>触达桥接密钥（X-UserLoop-Bridge）</label><input type="password" name="bridge_token" value="<?=htmlspecialchars((string)($cfg['bridge_token'] ?? ''))?>"></div>
          <label style="display:block;margin:8px 0"><input type="checkbox" name="forward_events" <?=!empty($cfg['forward_events']) ? 'checked' : ''?>> 启用 CDP 事件与实名档案旁路推送至 UserLoop</label>
          <label style="display:block;margin:8px 0"><input type="checkbox" name="inject_tracker" <?=!empty($cfg['inject_tracker']) ? 'checked' : ''?>> 在前台页面自动注入 UserLoop <code>track.js</code></label>
          <button class="btn btn-primary">保存配置</button>
        </form>
      </div>
    <?php else: ?>
      <div class="card">
        <h2>自动实名归因台账（<?=count($identities)?>）</h2>
        <?php if (!$identities): ?>
          <?=empty_state('暂无实名归因记录', '开启 PayFlow 收款或 WebsFlow 落地页后，成交与留资事件会自动沉淀实名档案并推送至 UserLoop。', '前往配置引擎', '/plugin-admin/' . $PID . '?tab=config')?>
        <?php else: ?>
          <table>
            <thead><tr><th>邮箱 / 手机号</th><th>Distinct ID</th><th>来源链路</th><th>已购/关联产品</th><th>次数</th><th>更新时间</th></tr></thead>
            <tbody>
              <?php foreach (array_slice($identities, 0, 100) as $row): ?>
              <tr>
                <td><?=htmlspecialchars((string)($row['email'] ?: $row['phone'] ?: $row['key']))?></td>
                <td><code><?=htmlspecialchars((string)($row['distinct_id'] ?? ''))?></code></td>
                <td><?=htmlspecialchars(implode(', ', (array)($row['sources'] ?? [])))?></td>
                <td><?=htmlspecialchars(implode(', ', (array)($row['products'] ?? [])))?></td>
                <td><?=(int)($row['event_count'] ?? 1)?></td>
                <td><?=htmlspecialchars(substr((string)($row['updated_at'] ?? ''), 0, 19))?></td>
              </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        <?php endif; ?>
      </div>
    <?php endif; ?>
    <?php
});
