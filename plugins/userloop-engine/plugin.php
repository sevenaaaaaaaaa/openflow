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
require_once __DIR__ . '/../../lib/CdpIdentityStore.php';
require_once __DIR__ . '/../../lib/RawEventArchive.php';
require_once __DIR__ . '/../../lib/AbTestStats.php';
require_once __DIR__ . '/../../lib/UserLoopNative.php';

$PID = 'userloop-engine';
$p = plugin($PID);

/** @deprecated 影子文件路径仅保留做一次性迁移与旧读取方兼容镜像，唯一真源已收编至 SQLite CdpIdentityStore */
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

// 启动时静默尝试一次性平滑迁移旧插件配置 + 收编影子 identities.json 到 SQLite 唯一真源
userloop_migrate_legacy_config();
try {
    cid_migrate_userloop_shadow(userloop_identities_file());
} catch (\Throwable $e) {
    // 迁移异常不阻塞插件加载
}

/**
 * 幂等沉淀并归并一条实名用户档案（唯一真源：SQLite CdpIdentityStore）
 *
 * @return array{ok:bool,canonical_id?:string,identity?:array<string,mixed>,forwarded?:bool,error?:string}
 */
function userloop_record_identity(array $in, string $source = 'event_bus'): array {
    $res = cid_identity_merge_row($in, $source);
    if (empty($res['ok']) || empty($res['identity']) || !is_array($res['identity'])) {
        return ['ok' => false, 'error' => (string)($res['error'] ?? '身份写入失败')];
    }
    $saved = $res['identity'];
    $key = (string)($saved['key'] ?? '');
    $canonicalId = (string)($res['canonical_id'] ?? ($saved['canonical_id'] ?? ''));

    // 过渡期只读镜像同步到 identities.json（兼容仍在读该文件的旧调用/契约测试；真源始终在 SQLite）
    try {
        if ($key !== '') {
            json_update(userloop_identities_file(), function (array $map) use ($key, $saved): array {
                $map[$key] = array_merge($saved, ['_mirror_of' => 'cdp_canonical']);
                return $map;
            });
        }
    } catch (\Throwable $e) {}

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
        'canonical_id' => $canonicalId,
        'key'          => $saved['key'],
        'email'        => $saved['email'],
        'phone'        => $saved['phone'],
        'distinct_id'  => $saved['distinct_id'],
        'source'       => $source,
    ], 'plugin:userloop-engine', 'ul_id:' . $key . ':' . $source . ':' . (string)($saved['event_count'] ?? 1));

    return ['ok' => true, 'canonical_id' => $canonicalId, 'identity' => $saved, 'forwarded' => $forwarded];
}

// ── 侧边栏挂载：已原生融合进「个性化 → 营销自动化与 AI 旅程」（不再单独列为「扩展能力」）──
PluginSystem::register_admin_menu([
    'id'          => $PID,
    'label'       => '触级 AI 旅程与 CDP',
    'href'        => '/automation?tab=journey',
    'area'        => 'personalize',
    'group'       => '营销自动化',
    'badge'       => 'Flow',
    'merged_into' => 'automation',
    'sort'        => 15,
]);

// ── 接管 ma_cdp 能力槽（priority=50 > native 10）──
CapabilityProvider::register('ma_cdp', $PID, function (string $action, array $payload) use ($PID): array {
    $cfg = FamilyBridge::config($PID);
    if ($action === 'identify') {
        return userloop_record_identity($payload, (string)($payload['source'] ?? 'capability'));
    }
    if ($action === 'profile') {
        $q = trim((string)($payload['email'] ?? $payload['key'] ?? $payload['distinct_id'] ?? ''));
        if ($q !== '') {
            return ['ok' => true, 'data' => cid_canonical_find_by_key($q)];
        }
        return ['ok' => true, 'data' => cid_canonical_list(100)];
    }
    if ($action === 'list_identities') {
        $limit = max(1, min(500, (int)($payload['limit'] ?? 100)));
        return ['ok' => true, 'data' => cid_canonical_list($limit)];
    }
    if ($action === 'raw_archive_stats') {
        return ['ok' => true, 'data' => raw_event_archive_stats()];
    }
    if ($action === 'journey_overview') {
        return ['ok' => true, 'data' => ul_journey_overview((int)($payload['limit'] ?? 500))];
    }
    if ($action === 'score_user') {
        return ['ok' => true, 'data' => ul_score_user($payload)];
    }
    if ($action === 'ab_ztest') {
        return ['ok' => true, 'data' => ab_two_proportion_z_test(
            (int)($payload['n_a'] ?? 0),
            (int)($payload['c_a'] ?? 0),
            (int)($payload['n_b'] ?? 0),
            (int)($payload['c_b'] ?? 0),
            (float)($payload['confidence'] ?? 0.95),
            (int)($payload['min_samples'] ?? 20)
        )];
    }
    if ($action === 'risk_evaluate') {
        return ['ok' => true, 'data' => ul_risk_classify($payload, is_array($payload['policy'] ?? null) ? $payload['policy'] : [])];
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
    $idStats = cid_stats();
    $rawStats = raw_event_archive_stats();
    return PluginApiResponse::json(['channels' => [
        'email'       => $enabled,
        'automation'  => function_exists('flow_handle') ? ['flow_handle'] : [],
        'identities'  => $idStats['canonical_profiles'],
        'raw_archive' => $rawStats['total'],
    ]]);
}, ['auth' => 'none']);

PluginSystem::register_api_route($PID, 'POST', 'ingest', function (array $req) use ($bridgeGuard) {
    if ($err = $bridgeGuard()) return PluginApiResponse::error($err, 401);
    $d = (array)($req['body'] ?? []);
    if (!$d) return PluginApiResponse::error('缺少事件载荷', 422);
    require_once __DIR__ . '/../../lib/IngestAdapters.php';
    $r = ingest_handle_formatted($d);
    if (empty($r['ok'])) return PluginApiResponse::error((string)($r['error'] ?? 'ingest_failed'), 400);
    return PluginApiResponse::json($r);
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

// ── MCP 工具：供 AI Agent 查询实名画像（直读 SQLite 唯一真源 CdpIdentityStore） ──
PluginSystem::register_mcp_tool(
    $PID,
    'userloop_user_profile',
    '按邮箱 / distinct_id / canonical_id 查询 OpenFlow CDP 唯一真源中的用户档案与成交/留资归因（不传参返回最近 20 条）',
    [
        'type'       => 'object',
        'properties' => [
            'email' => ['type' => 'string', 'description' => '可选：用户邮箱、手机号或 distinct_id'],
        ],
    ],
    function (array $args): array {
        $q = trim((string)($args['email'] ?? $args['key'] ?? ''));
        if ($q !== '') {
            $prof = cid_canonical_find_by_key($q);
            return ['found' => $prof !== null, 'profile' => $prof];
        }
        $stats = cid_stats();
        return ['count' => $stats['canonical_profiles'], 'profiles' => cid_canonical_list(20)];
    }
);

PluginSystem::register_mcp_tool(
    $PID,
    'userloop_ab_ztest',
    '计算 A/B 对照组与实验组的双比例 z 检验（z 值、双尾 p 值、置信区间、相对提升、最小样本量门禁与胜出结论）',
    [
        'type'       => 'object',
        'properties' => [
            'n_a'         => ['type' => 'integer', 'description' => '对照组 A 样本量'],
            'c_a'         => ['type' => 'integer', 'description' => '对照组 A 转化数'],
            'n_b'         => ['type' => 'integer', 'description' => '实验组 B 样本量'],
            'c_b'         => ['type' => 'integer', 'description' => '实验组 B 转化数'],
            'confidence'  => ['type' => 'number',  'description' => '置信水平（默认 0.95）'],
            'min_samples' => ['type' => 'integer', 'description' => '每组最小样本量（默认 20）'],
        ],
        'required'   => ['n_a', 'c_a', 'n_b', 'c_b'],
    ],
    function (array $args): array {
        return ab_two_proportion_z_test(
            (int)($args['n_a'] ?? 0),
            (int)($args['c_a'] ?? 0),
            (int)($args['n_b'] ?? 0),
            (int)($args['c_b'] ?? 0),
            (float)($args['confidence'] ?? 0.95),
            (int)($args['min_samples'] ?? 20)
        );
    }
);

PluginSystem::register_mcp_tool(
    $PID,
    'userloop_score_user',
    '对指定用户信号计算可解释 Churn 流失风险、LTV、购买意向、价值分层与 STO 最佳触达小时',
    [
        'type'       => 'object',
        'properties' => [
            'canonical_id'          => ['type' => 'string', 'description' => '可选：按主身份或邮箱从 SQLite 读取画像'],
            'purchases'             => ['type' => 'integer'],
            'total_amount'          => ['type' => 'number'],
            'days_since_last_event' => ['type' => 'number'],
            'events_7d'             => ['type' => 'integer'],
        ],
    ],
    function (array $args): array {
        $signals = $args;
        $cid = trim((string)($args['canonical_id'] ?? ''));
        if ($cid !== '') {
            $prof = cid_canonical_find_by_key($cid);
            if (is_array($prof)) $signals = array_merge($prof, $signals);
        }
        return ul_score_user($signals);
    }
);

PluginSystem::register_mcp_tool(
    $PID,
    'userloop_loop_status',
    '查询 UserLoop 原生 Loop 验证态机统计、5 套内置增长模板及最近 Loop 运行实例',
    [
        'type'       => 'object',
        'properties' => [
            'status' => ['type' => 'string', 'description' => '可选筛选：pending / running / verifying / verified / failed / skipped'],
            'limit'  => ['type' => 'integer', 'description' => '返回条数（默认 20）'],
        ],
    ],
    function (array $args): array {
        $st = isset($args['status']) ? trim((string)$args['status']) : null;
        $limit = max(1, min(100, (int)($args['limit'] ?? 20)));
        return [
            'stats'     => ul_loop_stats(),
            'templates' => array_values(ul_loop_builtin_templates()),
            'loops'     => ul_loop_list($st ?: null, $limit),
        ];
    }
);

PluginSystem::register_mcp_tool(
    $PID,
    'userloop_risk_evaluate',
    '按 AI 风险分级护栏评估增长动作提案（low 自动放行 / medium 进人工审批 / high 自动阻断，并校验静默期与频控）',
    [
        'type'       => 'object',
        'properties' => [
            'action_type'   => ['type' => 'string', 'description' => '动作类型，如 email / discount_coupon / churn_rescue / delete_user'],
            'channel'       => ['type' => 'string', 'description' => '触达渠道，如 email / sms / feishu'],
            'audience_size' => ['type' => 'integer', 'description' => '目标人数'],
            'risk'          => ['type' => 'string', 'description' => '可选显式风险等级 low/medium/high'],
            'subject'       => ['type' => 'string'],
            'body'          => ['type' => 'string'],
        ],
    ],
    function (array $args): array {
        return ul_risk_classify($args, ['ignore_quiet_hours' => !empty($args['ignore_quiet_hours'])]);
    }
);

PluginSystem::register_mcp_tool(
    $PID,
    'userloop_nl_segment',
    '将自然语言分群描述解析为可执行规则并在指定租户隔离范围内实时匹配用户',
    [
        'type'       => 'object',
        'required'   => ['query'],
        'properties' => [
            'query'     => ['type' => 'string', 'description' => '如：近7天活跃但未付费的高流失风险学员'],
            'tenant_id' => ['type' => 'string'],
        ],
    ],
    function (array $args): array {
        require_once __DIR__ . '/../../lib/UserLoopNlSegment.php';
        $spec = ul_nl_parse_segment((string)($args['query'] ?? ''), (string)($args['tenant_id'] ?? ''));
        return ul_nl_eval_segment($spec);
    }
);

PluginSystem::register_mcp_tool(
    $PID,
    'userloop_touch_dispatch',
    '调用 UserLoop 多短信商驱动（aliyun/tencent/twilio/webhook）或 HubSpot Lifecycle 回写（未配置密钥安全返回 not_configured）',
    [
        'type'       => 'object',
        'required'   => ['mode'],
        'properties' => [
            'mode'     => ['type' => 'string', 'description' => 'sms 或 hubspot_lifecycle'],
            'provider' => ['type' => 'string'],
            'phone'    => ['type' => 'string'],
            'template' => ['type' => 'string'],
            'email'    => ['type' => 'string'],
            'stage'    => ['type' => 'string'],
        ],
    ],
    function (array $args) use ($PID): array {
        require_once __DIR__ . '/../../lib/UserLoopTouch.php';
        $cfg = FamilyBridge::config($PID);
        if (($args['mode'] ?? '') === 'hubspot_lifecycle') {
            return ul_hubspot_sync_lifecycle((string)($args['email'] ?? ''), (string)($args['stage'] ?? 'engaged'), [], $cfg);
        }
        return ul_sms_send((string)($args['provider'] ?? 'webhook'), (string)($args['phone'] ?? ''), (string)($args['template'] ?? ''), [], $cfg);
    }
);

// ── 插件配置与诊断页（日常画像与旅程已原生融合至 /automation，此处默认进入桥接配置页）──
PluginSystem::register_admin_page($PID, function () use ($PID): void {
    require_once __DIR__ . '/../../lib/UserLoopWorkspace.php';
    userloop_render_workspace([
        'base_url'    => '/plugin-admin/' . $PID,
        'tab_param'   => 'tab',
        'tab'         => isset($_GET['tab']) ? (string)$_GET['tab'] : 'config',
        'embedded'    => false,
        'render_tabs' => true,
        'render_kpis' => false,
    ]);
});
