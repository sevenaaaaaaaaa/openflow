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

// ── 后台全原生工作台（实名台账 + 8阶段旅程断点 + Loop验证态机 + 可解释评分 + AI风险审批 + A/B z检验 + 原报文归档 + 配置）──
PluginSystem::register_admin_page($PID, function () use ($PID): void {
    $cfg = FamilyBridge::config($PID);
    $msg = '';
    $msgType = 'success';
    $abCalcResult = null;
    $operator = (string)($_SESSION['admin_user'] ?? 'admin');

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        csrf_verify();
        $act = (string)($_POST['ul_action'] ?? 'save_config');
        if ($act === 'save_config') {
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
        } elseif ($act === 'trigger_loop') {
            $cid = trim((string)($_POST['canonical_id'] ?? ''));
            $tplId = trim((string)($_POST['template_id'] ?? ''));
            $r = ul_loop_trigger($cid, $tplId, ['operator' => $operator]);
            if (!empty($r['ok'])) {
                $msg = '已创建 Loop 实例 ' . $r['loop_id'] . '（状态：pending）。';
            } else {
                $msgType = 'error';
                $msg = '触发失败：' . (string)($r['error'] ?? 'unknown');
            }
        } elseif ($act === 'advance_loop') {
            $loopId = trim((string)($_POST['loop_id'] ?? ''));
            $nextSt = trim((string)($_POST['next_status'] ?? ''));
            $r = ul_loop_transition($loopId, $nextSt);
            if (!empty($r['ok'])) {
                $msg = "Loop {$loopId} 已推进至 {$nextSt}。";
            } else {
                $msgType = 'error';
                $msg = '状态推进被拒绝：' . (string)($r['error'] ?? 'unknown');
            }
        } elseif ($act === 'recompute_scores') {
            // 优先为全部实名用户刷新评分，再补齐近期活跃访客（避免被匿名访客占满）
            $realUsers = cid_canonical_search('', true, 200);
            $recentUsers = cid_canonical_list(50);
            $byId = [];
            foreach (array_merge($realUsers, $recentUsers) as $u) {
                $cid = (string)($u['canonical_id'] ?? '');
                if ($cid !== '') $byId[$cid] = $u;
            }
            $n = 0;
            foreach ($byId as $cid => $u) {
                ul_score_save($cid, ul_score_user($u));
                $n++;
            }
            $msg = "已按可解释规则刷新 {$n} 位用户（含全部实名用户）的 Churn / LTV / Propensity / STO 评分。";
        } elseif ($act === 'approve_decision') {
            $r = ul_decision_approve(trim((string)($_POST['decision_id'] ?? '')), $operator, trim((string)($_POST['note'] ?? '')));
            $msgType = !empty($r['ok']) ? 'success' : 'error';
            $msg = !empty($r['ok']) ? '已批准该中风险决策。' : ('审批失败：' . (string)($r['error'] ?? 'unknown'));
        } elseif ($act === 'reject_decision') {
            $r = ul_decision_reject(trim((string)($_POST['decision_id'] ?? '')), $operator, trim((string)($_POST['note'] ?? '')));
            $msgType = !empty($r['ok']) ? 'success' : 'error';
            $msg = !empty($r['ok']) ? '已驳回该决策提案。' : ('驳回失败：' . (string)($r['error'] ?? 'unknown'));
        } elseif ($act === 'ab_ztest_calc') {
            $abCalcResult = ab_two_proportion_z_test(
                (int)($_POST['n_a'] ?? 0),
                (int)($_POST['c_a'] ?? 0),
                (int)($_POST['n_b'] ?? 0),
                (int)($_POST['c_b'] ?? 0),
                (float)($_POST['confidence'] ?? 0.95),
                (int)($_POST['min_samples'] ?? 20)
            );
        } elseif ($act === 'ab_create') {
            $name = trim((string)($_POST['exp_name'] ?? ''));
            if ($name !== '') {
                $savedExp = ul_ab_save_experiment([
                    'name'        => $name,
                    'channel'     => trim((string)($_POST['channel'] ?? 'web')),
                    'goal_event'  => trim((string)($_POST['goal_event'] ?? 'conversion')),
                    'min_samples' => max(5, (int)($_POST['min_samples'] ?? 20)),
                    'confidence'  => (float)($_POST['confidence'] ?? 0.95),
                    'enabled'     => true,
                ]);
                $msg = '已新建实验：' . $savedExp['id'];
            }
        }
    }

    $tab = (string)($_GET['tab'] ?? 'identities');
    $idQuery = trim((string)($_GET['q'] ?? ''));
    $showAllIds = !empty($_GET['all']);
    $idStats = cid_stats();
    $rawStats = raw_event_archive_stats();
    $loopStats = ul_loop_stats();
    $pendingDecisions = ul_decision_list('pending_approval', 50);
    $abList = ul_ab_list_experiments();
    $identities = $tab === 'identities' ? cid_canonical_search($idQuery, !$showAllIds && $idQuery === '', 100) : [];
    $journey = $tab === 'journey' ? ul_journey_detect_breakpoints(cid_canonical_search('', true, 500) ?: cid_canonical_list(500)) : null;
    $loops = $tab === 'loops' ? ul_loop_list(null, 50) : [];
    $scores = $tab === 'scoring' ? ul_score_list(100) : [];
    $decisions = $tab === 'approvals' ? ul_decision_list(null, 50) : [];
    $rawRows = $tab === 'archive' ? raw_event_archive_list([], 50) : [];
    $templates = ul_loop_builtin_templates();
    ?>
    <h1>触级 UserLoop · AI 旅程与 CDP 引擎（全原生真源）</h1>
    <p class="sub">8 阶段旅程断点、Loop 验证态机（5 模板）、可解释 Churn/LTV/STO、AI 风险分级护栏、A/B 双比例 z 检验与原报文归档均已在 OpenFlow SQLite 原生就绪。</p>
    <?php if ($msg): ?><?=msg($msgType, $msg)?><?php endif; ?>

    <div class="grid" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(145px,1fr));gap:10px;margin-bottom:16px">
      <div class="card"><div class="muted">主身份档案</div><div style="font-size:22px;font-weight:700"><?=number_format($idStats['canonical_profiles'])?></div></div>
      <div class="card"><div class="muted">身份图谱映射</div><div style="font-size:22px;font-weight:700"><?=number_format($idStats['known_identities'])?></div></div>
      <div class="card"><div class="muted">原报文归档</div><div style="font-size:22px;font-weight:700"><?=number_format($rawStats['total'])?></div></div>
      <div class="card"><div class="muted">Loop 实例 / 有效率</div><div style="font-size:22px;font-weight:700"><?=$loopStats['total']?> <span style="font-size:13px;font-weight:500">· <?=$loopStats['verified_rate']?>%</span></div></div>
      <div class="card"><div class="muted">中风险待审批</div><div style="font-size:22px;font-weight:700"><?=count($pendingDecisions)?></div></div>
      <div class="card"><div class="muted">A/B 实验</div><div style="font-size:22px;font-weight:700"><?=count($abList)?></div></div>
    </div>

    <div class="flex gap-2 mb-4" style="flex-wrap:wrap">
      <a class="btn <?=$tab === 'identities' ? 'btn-primary' : 'btn-ghost'?>" href="/plugin-admin/<?=$PID?>?tab=identities">实名台账 (<?=number_format($idStats['canonical_profiles'])?>)</a>
      <a class="btn <?=$tab === 'journey' ? 'btn-primary' : 'btn-ghost'?>" href="/plugin-admin/<?=$PID?>?tab=journey">8 阶段旅程与断点</a>
      <a class="btn <?=$tab === 'loops' ? 'btn-primary' : 'btn-ghost'?>" href="/plugin-admin/<?=$PID?>?tab=loops">Loop 验证态机 (<?=$loopStats['total']?>)</a>
      <a class="btn <?=$tab === 'scoring' ? 'btn-primary' : 'btn-ghost'?>" href="/plugin-admin/<?=$PID?>?tab=scoring">Churn / LTV / STO</a>
      <a class="btn <?=$tab === 'approvals' ? 'btn-primary' : 'btn-ghost'?>" href="/plugin-admin/<?=$PID?>?tab=approvals">AI 风险审批 (<?=count($pendingDecisions)?>)</a>
      <a class="btn <?=$tab === 'ab' ? 'btn-primary' : 'btn-ghost'?>" href="/plugin-admin/<?=$PID?>?tab=ab">A/B z 检验</a>
      <a class="btn <?=$tab === 'archive' ? 'btn-primary' : 'btn-ghost'?>" href="/plugin-admin/<?=$PID?>?tab=archive">原报文归档 (<?=number_format($rawStats['total'])?>)</a>
      <a class="btn <?=$tab === 'config' ? 'btn-primary' : 'btn-ghost'?>" href="/plugin-admin/<?=$PID?>?tab=config">桥接配置</a>
    </div>

    <?php if ($tab === 'journey' && is_array($journey)): ?>
      <div class="card mb-4">
        <h2>8 阶段旅程分布（扫描最近 <?=$journey['total_users']?> 位主身份）</h2>
        <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(110px,1fr));gap:8px;margin-top:10px">
          <?php foreach (UL_JOURNEY_STAGES as $st): ?>
            <div style="padding:10px;border:1px solid var(--border);border-radius:10px;text-align:center">
              <div class="muted" style="font-size:12px"><?=htmlspecialchars($st)?></div>
              <div style="font-size:20px;font-weight:700"><?=(int)($journey['by_stage'][$st] ?? 0)?></div>
            </div>
          <?php endforeach; ?>
        </div>
      </div>
      <div class="card">
        <h2>三类断点检测（停滞 <?=$journey['by_type']['inactivity']?> · 漏斗流失 <?=$journey['by_type']['funnel_drop']?> · 沉默衰退 <?=$journey['by_type']['silence_decay']?>）</h2>
        <?php if (empty($journey['breakpoints'])): ?>
          <?=empty_state('当前未检测到高优旅程断点', '随着用户事件与导入的 UserLoop 监测数据持续进入，系统会自动识别注册未激活、加购未付与沉默流失断点。', '查看实名台账', '/plugin-admin/' . $PID . '?tab=identities')?>
        <?php else: ?>
          <table>
            <thead><tr><th>用户</th><th>当前阶段</th><th>断点类型</th><th>原因</th><th>建议模板</th><th>操作</th></tr></thead>
            <tbody>
              <?php foreach (array_slice($journey['breakpoints'], 0, 50) as $bp): ?>
              <tr>
                <td><code><?=htmlspecialchars((string)($bp['email'] ?: $bp['canonical_id']))?></code></td>
                <td><?=htmlspecialchars((string)$bp['stage'])?></td>
                <td><strong><?=htmlspecialchars((string)$bp['breakpoint_type'])?></strong> (<?=htmlspecialchars((string)$bp['severity'])?>)</td>
                <td><?=htmlspecialchars((string)$bp['reason'])?></td>
                <td><code><?=htmlspecialchars((string)$bp['suggested_template_id'])?></code></td>
                <td>
                  <form method="post" style="display:inline">
                    <?=csrf_field()?>
                    <input type="hidden" name="ul_action" value="trigger_loop">
                    <input type="hidden" name="canonical_id" value="<?=htmlspecialchars((string)$bp['canonical_id'])?>">
                    <input type="hidden" name="template_id" value="<?=htmlspecialchars((string)$bp['suggested_template_id'])?>">
                    <button class="btn btn-primary btn-sm">触发 Loop</button>
                  </form>
                </td>
              </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        <?php endif; ?>
      </div>
    <?php elseif ($tab === 'loops'): ?>
      <div class="card mb-4">
        <h2>5 套内置增长 Loop 模板</h2>
        <table>
          <thead><tr><th>模板 ID</th><th>名称</th><th>目标事件</th><th>风险档</th><th>验证窗口 / 冷却期</th><th>说明</th></tr></thead>
          <tbody>
            <?php foreach ($templates as $tpl): ?>
            <tr>
              <td><code><?=htmlspecialchars((string)$tpl['id'])?></code></td>
              <td><?=htmlspecialchars((string)$tpl['name'])?></td>
              <td><code><?=htmlspecialchars((string)$tpl['goal_event'])?></code></td>
              <td><?=htmlspecialchars((string)$tpl['risk'])?></td>
              <td><?=(int)$tpl['verify_window_hours']?>h / <?=(int)$tpl['cooldown_hours']?>h</td>
              <td><?=htmlspecialchars((string)$tpl['description'])?></td>
            </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <div class="card">
        <h2>Loop 验证态机实例（pending → running → verifying → verified / failed）</h2>
        <?php if (!$loops): ?>
          <?=empty_state('暂无运行中的 Loop 实例', '在「8 阶段旅程与断点」检测到断点后可一键触发，或由自动化事件流触发。', '前往旅程断点', '/plugin-admin/' . $PID . '?tab=journey')?>
        <?php else: ?>
          <table>
            <thead><tr><th>Loop ID</th><th>模板</th><th>主身份</th><th>状态</th><th>目标事件</th><th>验证截止</th><th>操作</th></tr></thead>
            <tbody>
              <?php foreach ($loops as $lp): ?>
              <tr>
                <td><code><?=htmlspecialchars((string)$lp['id'])?></code></td>
                <td><code><?=htmlspecialchars((string)$lp['template_id'])?></code></td>
                <td><code><?=htmlspecialchars((string)$lp['canonical_id'])?></code></td>
                <td><strong><?=htmlspecialchars((string)$lp['status'])?></strong></td>
                <td><code><?=htmlspecialchars((string)$lp['goal_event'])?></code></td>
                <td><?=htmlspecialchars(substr((string)$lp['verify_before'], 0, 19))?></td>
                <td>
                  <?php if ($lp['status'] === 'pending'): ?>
                    <form method="post" style="display:inline"><?=csrf_field()?><input type="hidden" name="ul_action" value="advance_loop"><input type="hidden" name="loop_id" value="<?=htmlspecialchars((string)$lp['id'])?>"><input type="hidden" name="next_status" value="running"><button class="btn btn-primary btn-sm">启动</button></form>
                  <?php elseif ($lp['status'] === 'running'): ?>
                    <form method="post" style="display:inline"><?=csrf_field()?><input type="hidden" name="ul_action" value="advance_loop"><input type="hidden" name="loop_id" value="<?=htmlspecialchars((string)$lp['id'])?>"><input type="hidden" name="next_status" value="verifying"><button class="btn btn-primary btn-sm">进入验证</button></form>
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
    <?php elseif ($tab === 'scoring'): ?>
      <div class="card">
        <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:12px">
          <h2 style="margin:0">可解释 Churn / LTV / Propensity / STO 评分榜</h2>
          <form method="post"><?=csrf_field()?><input type="hidden" name="ul_action" value="recompute_scores"><button class="btn btn-primary btn-sm">刷新全部评分</button></form>
        </div>
        <?php if (!$scores): ?>
          <?=empty_state('暂无评分记录', '点击右上角「刷新全部评分」立即基于 SQLite 身份档案生成可解释流失风险与价值分层。', '查看实名台账', '/plugin-admin/' . $PID . '?tab=identities')?>
        <?php else: ?>
          <table>
            <thead><tr><th>主身份</th><th>分层</th><th>流失风险</th><th>LTV 分</th><th>意向分</th><th>STO 最佳时段</th><th>可解释依据</th></tr></thead>
            <tbody>
              <?php foreach ($scores as $sc): ?>
              <tr>
                <td><code><?=htmlspecialchars((string)$sc['canonical_id'])?></code></td>
                <td><strong><?=htmlspecialchars((string)$sc['tier'])?></strong></td>
                <td><?=number_format((float)$sc['churn'] * 100, 1)?>%</td>
                <td><?=number_format((float)$sc['ltv'] * 100, 1)?>%</td>
                <td><?=number_format((float)$sc['propensity'] * 100, 1)?>%</td>
                <td><?=$sc['best_hour'] !== null ? sprintf('%02d:00', (int)$sc['best_hour']) : '默认白天'?></td>
                <td style="font-size:12px"><?=htmlspecialchars(implode('；', array_slice((array)($sc['reasons']['churn'] ?? []), 0, 2)))?></td>
              </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        <?php endif; ?>
      </div>
    <?php elseif ($tab === 'approvals'): ?>
      <div class="card">
        <h2>AI 风险分级审批台（low 自动放行 · medium 人工审批 · high 自动阻断）</h2>
        <?php if (!$decisions): ?>
          <?=empty_state('暂无 AI 风险决策记录', '当 AI 增长引擎或 MCP 提交触达/激励提案时，低风险自动执行，中风险落此人工审批，高风险自动阻断并留痕。', '前往 Loop 验证态机', '/plugin-admin/' . $PID . '?tab=loops')?>
        <?php else: ?>
          <table>
            <thead><tr><th>决策 ID</th><th>动作 / 渠道</th><th>风险</th><th>状态</th><th>护栏原因</th><th>操作</th></tr></thead>
            <tbody>
              <?php foreach ($decisions as $dc): ?>
              <tr>
                <td><code><?=htmlspecialchars((string)$dc['id'])?></code></td>
                <td><?=htmlspecialchars((string)$dc['action_type'])?> / <?=htmlspecialchars((string)$dc['channel'])?></td>
                <td><strong><?=htmlspecialchars((string)$dc['risk'])?></strong></td>
                <td><?=htmlspecialchars((string)$dc['status'])?></td>
                <td style="font-size:12px"><?=htmlspecialchars(implode('；', (array)($dc['reasons'] ?? [])))?></td>
                <td>
                  <?php if ($dc['status'] === 'pending_approval'): ?>
                    <form method="post" style="display:inline"><?=csrf_field()?><input type="hidden" name="ul_action" value="approve_decision"><input type="hidden" name="decision_id" value="<?=htmlspecialchars((string)$dc['id'])?>"><button class="btn btn-primary btn-sm">批准</button></form>
                    <form method="post" style="display:inline"><?=csrf_field()?><input type="hidden" name="ul_action" value="reject_decision"><input type="hidden" name="decision_id" value="<?=htmlspecialchars((string)$dc['id'])?>"><button class="btn btn-ghost btn-sm">驳回</button></form>
                  <?php else: ?>
                    <span class="muted"><?=htmlspecialchars((string)($dc['operator'] ?: '自动护栏'))?></span>
                  <?php endif; ?>
                </td>
              </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        <?php endif; ?>
      </div>
    <?php elseif ($tab === 'ab'): ?>
      <div class="card mb-4">
        <h2>双比例 z 检验即时计算器</h2>
        <form method="post" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(130px,1fr));gap:10px;align-items:end">
          <?=csrf_field()?>
          <input type="hidden" name="ul_action" value="ab_ztest_calc">
          <div class="field"><label>对照组 A 样本</label><input type="number" name="n_a" value="<?=htmlspecialchars((string)($_POST['n_a'] ?? '200'))?>"></div>
          <div class="field"><label>对照组 A 转化</label><input type="number" name="c_a" value="<?=htmlspecialchars((string)($_POST['c_a'] ?? '24'))?>"></div>
          <div class="field"><label>实验组 B 样本</label><input type="number" name="n_b" value="<?=htmlspecialchars((string)($_POST['n_b'] ?? '200'))?>"></div>
          <div class="field"><label>实验组 B 转化</label><input type="number" name="c_b" value="<?=htmlspecialchars((string)($_POST['c_b'] ?? '42'))?>"></div>
          <div class="field"><label>置信水平</label><input type="text" name="confidence" value="<?=htmlspecialchars((string)($_POST['confidence'] ?? '0.95'))?>"></div>
          <button class="btn btn-primary">计算 z 检验</button>
        </form>
        <?php if (is_array($abCalcResult)): ?>
          <div style="margin-top:12px;padding:12px;border:1px solid var(--border);border-radius:10px">
            <strong><?=htmlspecialchars($abCalcResult['summary'])?></strong>
            <div class="muted" style="margin-top:6px;font-size:13px">
              A 转化率 <?=$abCalcResult['rate_a']?>% · B 转化率 <?=$abCalcResult['rate_b']?>% · z=<?=$abCalcResult['z_score'] ?? '-'?> · p=<?=$abCalcResult['p_value'] ?? '-'?>
              <?php if (is_array($abCalcResult['ci'])): ?> · 差值区间 [<?=$abCalcResult['ci'][0]?>%, <?=$abCalcResult['ci'][1]?>%]<?php endif; ?>
              <?php if ($abCalcResult['required_sample_per_arm']): ?> · 建议每组样本 ≥ <?=$abCalcResult['required_sample_per_arm']?><?php endif; ?>
            </div>
          </div>
        <?php endif; ?>
      </div>
      <div class="card">
        <h2>UserLoop 原生实验清单（<?=count($abList)?>）</h2>
        <form method="post" style="display:flex;gap:8px;flex-wrap:wrap;margin-bottom:12px">
          <?=csrf_field()?>
          <input type="hidden" name="ul_action" value="ab_create">
          <input name="exp_name" placeholder="新建实验名称（如：欢迎邮件 CTA 紧迫感）" style="min-width:240px">
          <input name="channel" value="email" placeholder="渠道" style="width:100px">
          <input name="goal_event" value="activation" placeholder="目标事件" style="width:120px">
          <button class="btn btn-primary btn-sm">新建实验</button>
        </form>
        <?php if ($abList): ?>
          <table>
            <thead><tr><th>实验</th><th>渠道 / 目标</th><th>A (转化/样本)</th><th>B (转化/样本)</th><th>z / p</th><th>结论</th></tr></thead>
            <tbody>
              <?php foreach ($abList as $item): $ex = $item['experiment']; $st = $item['stats']; ?>
              <tr>
                <td><strong><?=htmlspecialchars((string)$ex['name'])?></strong><br><code style="font-size:11px"><?=htmlspecialchars((string)$ex['id'])?></code></td>
                <td><?=htmlspecialchars((string)$ex['channel'])?> / <code><?=htmlspecialchars((string)$ex['goal_event'])?></code></td>
                <td><?=$st['c_a']?> / <?=$st['n_a']?> (<?=$st['rate_a']?>%)</td>
                <td><?=$st['c_b']?> / <?=$st['n_b']?> (<?=$st['rate_b']?>%)</td>
                <td><?=$st['z_score'] ?? '-'?> / <?=$st['p_value'] ?? '-'?></td>
                <td><?=htmlspecialchars((string)$st['summary'])?></td>
              </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        <?php endif; ?>
      </div>
    <?php elseif ($tab === 'archive'): ?>
      <div class="card">
        <h2>原报文只读归档（<code>cdp_raw_events</code>）</h2>
        <?php if ($rawStats['by_source']): ?>
          <p class="sub">来源分布：<?php foreach ($rawStats['by_source'] as $src => $cnt): ?><code><?=htmlspecialchars($src)?>: <?=number_format($cnt)?></code> <?php endforeach; ?></p>
        <?php endif; ?>
        <?php if (!$rawRows): ?>
          <?=empty_state('暂无原报文归档', '通过 /api/webhook 或 scripts/import-userloop.php 接入 UserLoop / Shopify / HubSpot / GA4 / Segment 事件后，原始 JSON 会自动只读归档于此。', '查看 CDP 数据中台', '/cdp')?>
        <?php else: ?>
          <table>
            <thead><tr><th>归档键</th><th>来源</th><th>事件</th><th>Distinct ID</th><th>原始时间</th></tr></thead>
            <tbody>
              <?php foreach ($rawRows as $rr): ?>
              <tr>
                <td><code><?=htmlspecialchars(mb_substr((string)($rr['archive_key'] ?? ''), 0, 48))?></code></td>
                <td><?=htmlspecialchars((string)($rr['source'] ?? ''))?></td>
                <td><?=htmlspecialchars((string)($rr['event_name'] ?? ''))?></td>
                <td><code><?=htmlspecialchars((string)($rr['distinct_id'] ?? ''))?></code></td>
                <td><?=htmlspecialchars(substr((string)($rr['received_at'] ?? ''), 0, 19))?></td>
              </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        <?php endif; ?>
      </div>
    <?php elseif ($tab === 'config'): ?>
      <div class="card">
        <h2>UserLoop 过渡桥接配置（可选，留空即纯 OpenFlow 原生运行）</h2>
        <form method="post">
          <?=csrf_field()?>
          <input type="hidden" name="ul_action" value="save_config">
          <div class="field"><label>外部上游地址（旧实例下线后留空）</label><input name="upstream" value="<?=htmlspecialchars((string)($cfg['upstream'] ?? ''))?>" placeholder="留空表示纯原生运行"></div>
          <div class="field"><label>公开访问地址（仅用于旧 track.js 过渡）</label><input name="public_url" value="<?=htmlspecialchars((string)($cfg['public_url'] ?? ''))?>" placeholder=""></div>
          <div class="field"><label>UserLoop API Token（X-UserLoop-Token）</label><input type="password" name="api_token" value="<?=htmlspecialchars((string)($cfg['api_token'] ?? ''))?>"></div>
          <div class="field"><label>触达桥接密钥（X-UserLoop-Bridge）</label><input type="password" name="bridge_token" value="<?=htmlspecialchars((string)($cfg['bridge_token'] ?? ''))?>"></div>
          <label style="display:block;margin:8px 0"><input type="checkbox" name="forward_events" <?=!empty($cfg['forward_events']) ? 'checked' : ''?>> 启用 CDP 事件与实名档案旁路推送至外部 UserLoop</label>
          <label style="display:block;margin:8px 0"><input type="checkbox" name="inject_tracker" <?=!empty($cfg['inject_tracker']) ? 'checked' : ''?>> 在前台页面注入外部 UserLoop <code>track.js</code></label>
          <button class="btn btn-primary">保存配置</button>
        </form>
      </div>
    <?php else: ?>
      <div class="card">
        <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px;margin-bottom:12px">
          <h2 style="margin:0">自动实名归因台账（实名 <?=number_format((int)($idStats['identified_users'] ?? 0))?> / 总主身份 <?=number_format($idStats['canonical_profiles'])?>）</h2>
          <form method="get" style="display:flex;gap:6px;align-items:center;flex-wrap:wrap">
            <input type="hidden" name="tab" value="identities">
            <input name="q" value="<?=htmlspecialchars($idQuery)?>" placeholder="搜邮箱 / 手机 / distinct_id" style="min-width:200px">
            <button class="btn btn-primary btn-sm">搜索</button>
            <?php if (!$showAllIds && $idQuery === ''): ?>
              <a class="btn btn-ghost btn-sm" href="/plugin-admin/<?=$PID?>?tab=identities&all=1">看全部访客</a>
            <?php else: ?>
              <a class="btn btn-ghost btn-sm" href="/plugin-admin/<?=$PID?>?tab=identities">仅看实名</a>
            <?php endif; ?>
          </form>
        </div>
        <?php if (!$identities): ?>
          <?=empty_state('暂无匹配档案', '可切换到「看全部访客」查看匿名流量，或等待成交/留资事件自动沉淀实名档案。', '查看全部访客', '/plugin-admin/' . $PID . '?tab=identities&all=1')?>
        <?php else: ?>
          <table>
            <thead><tr><th>邮箱 / 手机号 / 主键</th><th>Distinct ID</th><th>阶段</th><th>来源链路</th><th>次数</th><th>更新时间</th></tr></thead>
            <tbody>
              <?php foreach ($identities as $row): ?>
              <tr>
                <td><?=htmlspecialchars((string)(($row['email'] ?? '') ?: ($row['phone'] ?? '') ?: ($row['key'] ?? $row['canonical_id'] ?? '')))?></td>
                <td><code><?=htmlspecialchars((string)($row['distinct_id'] ?? ''))?></code></td>
                <td><?=htmlspecialchars((string)($row['stage'] ?? 'visitor'))?></td>
                <td><?=htmlspecialchars(implode(', ', (array)($row['sources'] ?? [])))?></td>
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
