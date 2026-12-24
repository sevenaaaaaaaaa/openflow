<?php
declare(strict_types=1);
/**
 * 林下学院 LearnFlow · 原生课程与训练营插件（Platform v3 · Batch 2 整合版）
 *
 * 唯一真源收编至 OpenFlow SQLite（lib/LearnFlowAcademy.php）：
 *  1. 订阅 EventBus commerce.order.paid / commerce.refunded 自动按 SKU 开课与撤权（SQLite lf_enrollments 真源）
 *  2. 训练营节奏管理（开营 / 每日任务 / 打卡与作业讲师+同学双点评）
 *  3. 章节测验与结业测验（及格自动联动 CertificateSystem 颁发可校验防伪证书）
 *  4. 防盗水印与 HMAC-SHA256 签名限时媒体 URL
 *  5. 每日自我体检 → 风险学员识别 → 护栏提案 + 营收/完课漏斗 CSV 导出 + 6 个 MCP 工具
 */
if (!class_exists('PluginSystem')) return;

require_once __DIR__ . '/../../lib/FamilyBridge.php';
require_once __DIR__ . '/../../lib/EventBus.php';
require_once __DIR__ . '/../../lib/CapabilityProvider.php';
require_once __DIR__ . '/../../lib/LearnFlowAcademy.php';

$PID = 'learnflow-academy';

/** @deprecated 影子文件路径仅保留迁移与旧读取方镜像，唯一真源已收编至 SQLite lf_enrollments */
function learnflow_enrollments_file(): string {
    return DATA_DIR . '/plugins/learnflow-academy/enrollments.json';
}

// 启动时一次性幂等收编旧影子 enrollments.json 进 SQLite
try {
    lf_migrate_shadow_enrollments(learnflow_enrollments_file());
} catch (\Throwable $e) {}

/** 按 PayFlow 商品 SKU 解析对应 LearnFlow 课程 slug */
function learnflow_resolve_course(string $product): string {
    $cfg = FamilyBridge::config('learnflow-academy');
    $map = is_array($cfg['sku_course_map'] ?? null) ? $cfg['sku_course_map'] : [];
    $prod = trim($product);
    if ($prod !== '' && isset($map[$prod]) && is_string($map[$prod]) && trim($map[$prod]) !== '') {
        return trim($map[$prod]);
    }
    return '';
}

/**
 * 幂等更新学员课程入学/进度/撤权状态（SQLite lf_enrollments 唯一真源 + EventBus 广播）
 *
 * @param array<string,mixed> $meta
 * @return array{ok:bool,enrollment?:array<string,mixed>,error?:string}
 */
function learnflow_upsert_enrollment(string $email, string $courseSlug, string $status, array $meta = []): array {
    $res = lf_enrollment_upsert($email, $courseSlug, $status, $meta);
    if (empty($res['ok']) || empty($res['enrollment'])) return $res;
    $saved = $res['enrollment'];
    $key = (string)$saved['key'];

    // 过渡兼容镜像（供仍在读取 enrollments.json 的旧契约测试使用）
    try {
        json_update(learnflow_enrollments_file(), function (array $map) use ($key, $saved): array {
            $map[$key] = array_merge($saved, ['_mirror_of' => 'lf_enrollments']);
            return $map;
        });
    } catch (\Throwable $e) {}

    // 若配置了外部上游，旁路同步（失败静默）
    $cfg = FamilyBridge::config('learnflow-academy');
    if (!empty($cfg['upstream']) && in_array($status, ['active', 'revoked'], true)) {
        FamilyBridge::request('learnflow-academy', 'POST', '/api/v1.php', [
            'action'      => $status === 'active' ? 'enroll' : 'revoke',
            'email'       => $saved['email'],
            'course_slug' => $saved['course_slug'],
            'order_no'    => $saved['order_no'],
        ], [
            'base_url' => (string)$cfg['upstream'],
            'token'    => (string)($cfg['secret'] ?? ''),
            'timeout'  => 3,
        ]);
    }

    $evType = match ($status) {
        'completed' => 'course.completed',
        'revoked'   => 'course.revoked',
        default     => 'course.enrolled',
    };
    $idemSuffix = $saved['order_no'] !== '' ? $saved['order_no'] : ($saved['certificate_no'] ?: substr(md5((string)$saved['updated_at']), 0, 8));
    EventBus::publish($evType, $saved, 'plugin:learnflow-academy', 'lf:' . $evType . ':' . $key . ':' . $idemSuffix);

    return ['ok' => true, 'enrollment' => $saved];
}

// ── 侧边栏挂载：已原生融合进「学院与活动」（不再单独列为「扩展能力」）──
PluginSystem::register_admin_menu([
    'id'          => $PID,
    'label'       => '林下学院训练营',
    'href'        => '/manage-courses?tab=camps',
    'area'        => 'touch',
    'group'       => '学院与活动',
    'badge'       => 'Flow',
    'merged_into' => 'courses',
    'sort'        => 35,
]);

// ── 接管 courses 能力槽（priority=50）──
CapabilityProvider::register('courses', $PID, function (string $action, array $payload): array {
    if ($action === 'enroll') {
        return learnflow_upsert_enrollment((string)($payload['email'] ?? ''), (string)($payload['course_slug'] ?? ''), 'active', $payload);
    }
    if ($action === 'revoke') {
        return learnflow_upsert_enrollment((string)($payload['email'] ?? ''), (string)($payload['course_slug'] ?? ''), 'revoked', $payload);
    }
    if ($action === 'status') {
        return ['ok' => true, 'data' => lf_enrollment_list((string)($payload['email'] ?? ''), (string)($payload['course_slug'] ?? ''))];
    }
    if ($action === 'list') {
        return ['ok' => true, 'data' => lf_enrollment_list()];
    }
    if ($action === 'health_check') {
        return ['ok' => true, 'data' => lf_daily_health_check((int)($payload['stalled_days'] ?? 3))];
    }
    return ['ok' => false, 'error' => '未知 courses 动作: ' . $action];
}, 50);

// ── EventBus 订阅：PayFlow 成交自动开课，退款自动撤权 ──
EventBus::subscribe('commerce.order.paid', function (array $ev): void {
    $d = is_array($ev['data'] ?? null) ? $ev['data'] : [];
    $email = (string)($d['email'] ?? '');
    if ($email === '') return;
    $seen = [];
    foreach ($d['products'] ?? [$d['product'] ?? ''] as $product) {
        $courseSlug = learnflow_resolve_course((string)$product);
        if ($courseSlug === '' || isset($seen[$courseSlug])) continue;
        $seen[$courseSlug] = true;
        learnflow_upsert_enrollment($email, $courseSlug, 'active', [
            'order_no' => (string)($d['order_no'] ?? ''),
            'product'  => $product,
            'source'   => 'payflow:order.paid',
        ]);
    }
}, 'learnflow-academy');

EventBus::subscribe('commerce.refunded', function (array $ev): void {
    $d = is_array($ev['data'] ?? null) ? $ev['data'] : [];
    $email = (string)($d['email'] ?? '');
    $orderNo = (string)($d['order_no'] ?? '');
    if ($email === '' || $orderNo === '') return;
    lf_academy_ensure();
    foreach (Database::query('SELECT course_slug, product FROM lf_enrollments WHERE email=? AND order_no=?', [strtolower($email), $orderNo]) as $row) {
        learnflow_upsert_enrollment($email, $row['course_slug'], 'revoked', [
            'order_no' => $orderNo,
            'product'  => $row['product'],
            'source'   => 'payflow:order.refunded',
        ]);
    }
}, 'learnflow-academy');

// ── API 端点：进度回传 / CSV 导出 / 训练营打卡 / 防盗签名 ──
PluginSystem::register_api_route($PID, 'POST', 'progress-hook', function (array $req) use ($PID) {
    $cfg = FamilyBridge::config($PID);
    $authed = function_exists('is_logged_in') && is_logged_in();
    if (!$authed) {
        $sec = (string)($cfg['secret'] ?? '');
        $sig = (string)($_SERVER['HTTP_X_OPENFLOW_SIGNATURE'] ?? '');
        if (str_starts_with($sig, 'sha256=')) $sig = substr($sig, 7);
        $hdr = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? '');
        $bearer = str_starts_with($hdr, 'Bearer ') ? trim(substr($hdr, 7)) : '';
        $sigOk = $sec !== '' && $sig !== '' && hash_equals(hash_hmac('sha256', (string)($req['raw'] ?? ''), $sec), $sig);
        $tokOk = $sec !== '' && $bearer !== '' && hash_equals($sec, $bearer);
        if (!$sigOk && !$tokOk) {
            return PluginApiResponse::error('签名或令牌校验失败', 401);
        }
    }
    $d = (array)($req['body'] ?? []);
    $progress = (int)($d['progress'] ?? 0);
    $status = (!empty($d['completed']) || $progress >= 100) ? 'completed' : 'active';
    $r = learnflow_upsert_enrollment((string)($d['email'] ?? ''), (string)($d['course_slug'] ?? ''), $status, [
        'progress'         => $progress,
        'certificate_no'   => (string)($d['certificate_no'] ?? ''),
        'auto_certificate' => $status === 'completed' && empty($d['certificate_no']),
        'source'           => 'learnflow:progress-hook',
    ]);
    return !empty($r['ok']) ? PluginApiResponse::json($r) : PluginApiResponse::error((string)($r['error'] ?? '更新失败'), 422);
}, ['auth' => 'none']);

PluginSystem::register_api_route($PID, 'GET', 'export-csv', function () {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="learnflow-enrollments-' . date('Ymd') . '.csv"');
    echo lf_export_enrollments_csv((string)($_GET['course_slug'] ?? ''));
    return null;
}, ['auth' => 'admin']);

// ── 6 个 MCP 工具 ──
PluginSystem::register_mcp_tool(
    $PID,
    'learnflow_enrollment_status',
    '查询林下学院 LearnFlow 的学员学籍、学习进度与防伪证书编号（直读 SQLite 真源）',
    ['type' => 'object', 'properties' => ['email' => ['type' => 'string'], 'course_slug' => ['type' => 'string']]],
    function (array $args): array {
        $rows = lf_enrollment_list((string)($args['email'] ?? ''), (string)($args['course_slug'] ?? ''));
        return ['count' => count($rows), 'enrollments' => array_slice($rows, 0, 50)];
    }
);

PluginSystem::register_mcp_tool(
    $PID,
    'learnflow_camp_overview',
    '查询林下学院全部训练营班期、每日任务与最近作业打卡记录',
    ['type' => 'object', 'properties' => ['camp_id' => ['type' => 'string']]],
    fn(array $args): array => ['camps' => lf_camp_list(), 'checkins' => lf_checkin_list((string)($args['camp_id'] ?? ''), 50)]
);

PluginSystem::register_mcp_tool(
    $PID,
    'learnflow_risk_students',
    '执行学院每日自我体检，返回完课率、风险停滞学员名单及经 AI 风险护栏校验的挽回提案',
    ['type' => 'object', 'properties' => ['stalled_days' => ['type' => 'integer']]],
    fn(array $args): array => lf_daily_health_check((int)($args['stalled_days'] ?? 3))
);

PluginSystem::register_mcp_tool(
    $PID,
    'learnflow_grade_homework',
    '对训练营学员作业提交讲师点评（可打分）或同学互评（双点评体系）',
    [
        'type'       => 'object',
        'required'   => ['camp_id', 'email', 'day_no', 'role', 'comment'],
        'properties' => [
            'camp_id' => ['type' => 'string'],
            'email'   => ['type' => 'string'],
            'day_no'  => ['type' => 'integer'],
            'role'    => ['type' => 'string', 'description' => 'instructor / peer'],
            'comment' => ['type' => 'string'],
            'score'   => ['type' => 'integer'],
        ],
    ],
    fn(array $args): array => lf_checkin_review(
        (string)($args['camp_id'] ?? ''),
        (string)($args['email'] ?? ''),
        (int)($args['day_no'] ?? 1),
        (string)($args['role'] ?? 'instructor'),
        (string)($args['comment'] ?? ''),
        isset($args['score']) ? (int)$args['score'] : null
    )
);

PluginSystem::register_mcp_tool(
    $PID,
    'learnflow_submit_quiz',
    '提交章节/结业测验答案并自动判分（结业测验达标自动颁发可校验防伪证书）',
    [
        'type'       => 'object',
        'required'   => ['quiz_id', 'email', 'answers'],
        'properties' => [
            'quiz_id'      => ['type' => 'string'],
            'email'        => ['type' => 'string'],
            'answers'      => ['type' => 'array'],
            'student_name' => ['type' => 'string'],
        ],
    ],
    fn(array $args): array => lf_quiz_submit((string)($args['quiz_id'] ?? ''), (string)($args['email'] ?? ''), (array)($args['answers'] ?? []), (string)($args['student_name'] ?? ''))
);

PluginSystem::register_mcp_tool(
    $PID,
    'learnflow_sign_media',
    '生成带学员邮箱水印与过期时间的 HMAC-SHA256 防盗媒体签名 URL',
    [
        'type'       => 'object',
        'required'   => ['media_path', 'email'],
        'properties' => [
            'media_path'  => ['type' => 'string'],
            'email'       => ['type' => 'string'],
            'ttl_seconds' => ['type' => 'integer'],
        ],
    ],
    fn(array $args): array => lf_sign_media_url((string)($args['media_path'] ?? ''), (string)($args['email'] ?? ''), (int)($args['ttl_seconds'] ?? 3600))
);

// ── 插件配置与诊断页（日常课程与训练营已原生融合至 /manage-courses，此处默认进入 SKU 映射与配置页）──
PluginSystem::register_admin_page($PID, function () use ($PID): void {
    require_once __DIR__ . '/../../lib/LearnFlowWorkspace.php';
    learnflow_render_workspace([
        'base_url'    => '/plugin-admin/' . $PID,
        'tab_param'   => 'tab',
        'tab'         => isset($_GET['tab']) ? (string)$_GET['tab'] : 'config',
        'embedded'    => false,
        'render_tabs' => true,
    ]);
});
