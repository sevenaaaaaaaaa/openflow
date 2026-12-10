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

// ── 侧边栏挂载：触达 Touch → 学院与活动 ──
PluginSystem::register_admin_menu([
    'id'    => $PID,
    'label' => '林下学院训练营',
    'area'  => 'touch',
    'group' => '学院与活动',
    'badge' => 'Flow',
    'sort'  => 35,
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
    $product = (string)($d['product'] ?? '');
    $courseSlug = learnflow_resolve_course($product);
    if ($email !== '' && $courseSlug !== '') {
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
    $product = (string)($d['product'] ?? '');
    $courseSlug = learnflow_resolve_course($product);
    if ($email !== '' && $courseSlug !== '') {
        learnflow_upsert_enrollment($email, $courseSlug, 'revoked', [
            'order_no' => (string)($d['order_no'] ?? ''),
            'product'  => $product,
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

// ── 后台全原生 6 页签学院工作台 ──
PluginSystem::register_admin_page($PID, function () use ($PID): void {
    $cfg = FamilyBridge::config($PID);
    $msg = '';
    $msgType = 'success';
    $signedDemo = null;

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        csrf_verify();
        $act = (string)($_POST['lf_action'] ?? 'save_config');
        if ($act === 'save_config') {
            $rawMap = trim((string)($_POST['sku_course_map'] ?? ''));
            $map = [];
            foreach (preg_split('/\r?\n/', $rawMap) ?: [] as $line) {
                if (!str_contains($line, '=')) continue;
                [$k, $v] = array_map('trim', explode('=', $line, 2));
                if ($k !== '' && $v !== '') $map[$k] = $v;
            }
            $cfg = [
                'upstream'       => rtrim(trim((string)($_POST['upstream'] ?? '')), '/'),
                'secret'         => trim((string)($_POST['secret'] ?? '')),
                'sku_course_map' => $map,
            ];
            FamilyBridge::saveConfig($PID, $cfg);
            $msg = '林下学院配置与 SKU 映射已保存。';
        } elseif ($act === 'manual_enroll') {
            $r = learnflow_upsert_enrollment(
                (string)($_POST['email'] ?? ''),
                (string)($_POST['course_slug'] ?? ''),
                'active',
                ['source' => 'admin:manual']
            );
            $msgType = !empty($r['ok']) ? 'success' : 'error';
            $msg = !empty($r['ok']) ? '已手工开课入学。' : ('开课失败：' . (string)($r['error'] ?? ''));
        } elseif ($act === 'create_camp') {
            $tasks = array_values(array_filter(array_map('trim', preg_split('/\r?\n/', (string)($_POST['daily_tasks'] ?? '')) ?: [])));
            $r = lf_camp_save([
                'title'       => (string)($_POST['title'] ?? ''),
                'course_slug' => (string)($_POST['course_slug'] ?? ''),
                'start_date'  => (string)($_POST['start_date'] ?? date('Y-m-d')),
                'end_date'    => (string)($_POST['end_date'] ?? ''),
                'daily_tasks' => $tasks,
            ]);
            $msgType = !empty($r['ok']) ? 'success' : 'error';
            $msg = !empty($r['ok']) ? '已创建训练营班期。' : ('创建失败：' . (string)($r['error'] ?? ''));
        } elseif ($act === 'review_checkin') {
            $r = lf_checkin_review(
                (string)($_POST['camp_id'] ?? ''),
                (string)($_POST['email'] ?? ''),
                (int)($_POST['day_no'] ?? 1),
                (string)($_POST['role'] ?? 'instructor'),
                (string)($_POST['comment'] ?? ''),
                $_POST['score'] !== '' ? (int)$_POST['score'] : null
            );
            $msgType = !empty($r['ok']) ? 'success' : 'error';
            $msg = !empty($r['ok']) ? '已记录双点评。' : ('点评失败：' . (string)($r['error'] ?? ''));
        } elseif ($act === 'sign_media') {
            $signedDemo = lf_sign_media_url((string)($_POST['media_path'] ?? '/uploads/lesson.m3u8'), (string)($_POST['email'] ?? 'student@example.com'), (int)($_POST['ttl'] ?? 3600));
            $msg = '已生成带学员水印的防盗签名链接。';
        }
    }

    $tab = (string)($_GET['tab'] ?? 'enrollments');
    $enrollments = lf_enrollment_list('', '', 200);
    $camps = lf_camp_list();
    $checkins = $tab === 'camps' ? lf_checkin_list('', 50) : [];
    $health = lf_daily_health_check(3);
    $skuLines = [];
    foreach ((array)($cfg['sku_course_map'] ?? []) as $k => $v) $skuLines[] = $k . '=' . $v;
    ?>
    <h1>林下学院 LearnFlow · 原生课程与训练营</h1>
    <p class="sub">学籍唯一真源收编至 OpenFlow SQLite：PayFlow 成交自动开课/退款撤权、训练营打卡双点评、测验自动出防伪证书、防盗水印签名与每日自我体检。</p>
    <?php if ($msg): ?><?=msg($msgType, $msg)?><?php endif; ?>

    <div class="grid" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(145px,1fr));gap:10px;margin-bottom:16px">
      <div class="card"><div class="muted">在读学籍</div><div style="font-size:22px;font-weight:700"><?=$health['total_active']?></div></div>
      <div class="card"><div class="muted">已结业 / 完课率</div><div style="font-size:22px;font-weight:700"><?=$health['completed']?> <span style="font-size:13px">· <?=$health['completion_rate']?>%</span></div></div>
      <div class="card"><div class="muted">训练营班期</div><div style="font-size:22px;font-weight:700"><?=count($camps)?></div></div>
      <div class="card"><div class="muted">风险停滞学员</div><div style="font-size:22px;font-weight:700"><?=count($health['risk_students'])?></div></div>
    </div>

    <div class="flex gap-2 mb-4" style="flex-wrap:wrap">
      <a class="btn <?=$tab === 'enrollments' ? 'btn-primary' : 'btn-ghost'?>" href="/plugin-admin/<?=$PID?>?tab=enrollments">学籍与导出 (<?=count($enrollments)?>)</a>
      <a class="btn <?=$tab === 'camps' ? 'btn-primary' : 'btn-ghost'?>" href="/plugin-admin/<?=$PID?>?tab=camps">训练营与双点评 (<?=count($camps)?>)</a>
      <a class="btn <?=$tab === 'health' ? 'btn-primary' : 'btn-ghost'?>" href="/plugin-admin/<?=$PID?>?tab=health">每日体检与风险学员 (<?=count($health['risk_students'])?>)</a>
      <a class="btn <?=$tab === 'media' ? 'btn-primary' : 'btn-ghost'?>" href="/plugin-admin/<?=$PID?>?tab=media">防盗水印签名</a>
      <a class="btn <?=$tab === 'config' ? 'btn-primary' : 'btn-ghost'?>" href="/plugin-admin/<?=$PID?>?tab=config">SKU 映射与配置</a>
    </div>

    <?php if ($tab === 'camps'): ?>
      <div class="card mb-4">
        <h2>开营与每日任务编排</h2>
        <form method="post" style="display:grid;gap:8px">
          <?=csrf_field()?>
          <input type="hidden" name="lf_action" value="create_camp">
          <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(170px,1fr));gap:8px">
            <input name="title" placeholder="训练营名称（如：R.B.E 增长实战营 第 3 期）" required>
            <input name="course_slug" placeholder="关联课程 slug（如 rbe-camp）" required>
            <input type="date" name="start_date" value="<?=date('Y-m-d')?>">
            <input type="date" name="end_date" value="<?=date('Y-m-d', strtotime('+14 days'))?>">
          </div>
          <textarea name="daily_tasks" rows="3" placeholder="每日任务（每行一天，如 Day 1: 完成站点 CDP 诊断）"></textarea>
          <button class="btn btn-primary btn-sm" style="width:fit-content">创建 / 更新训练营</button>
        </form>
      </div>
      <div class="card">
        <h2>作业打卡与双点评（讲师点评 + 同学互评）</h2>
        <?php if (!$checkins): ?>
          <?=empty_state('暂无打卡作业', '学员提交训练营每日任务后将展示于此，支持讲师打分与同学互评双点评。', '查看课程列表', '/manage-courses')?>
        <?php else: ?>
          <table>
            <thead><tr><th>学员</th><th>Day</th><th>作业摘要</th><th>讲师点评 / 分数</th><th>同学互评</th></tr></thead>
            <tbody>
              <?php foreach ($checkins as $ck): ?>
              <tr>
                <td><?=htmlspecialchars((string)$ck['email'])?></td>
                <td>Day <?=(int)$ck['day_no']?></td>
                <td><?=htmlspecialchars(mb_substr((string)$ck['content'], 0, 80))?></td>
                <td><?=htmlspecialchars((string)($ck['instructor_review'] ?: '待点评'))?> (<?=(int)$ck['score']?>)</td>
                <td><?=htmlspecialchars((string)($ck['peer_review'] ?: '待互评'))?></td>
              </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        <?php endif; ?>
      </div>
    <?php elseif ($tab === 'health'): ?>
      <div class="card">
        <h2>每日自我体检 · 风险停滞学员与护栏提案（<?=count($health['risk_students'])?>）</h2>
        <?php if (empty($health['risk_students'])): ?>
          <?=empty_state('当前无风险停滞学员', '所有在读学员均保持活跃进度或已顺利结业。', '查看学籍列表', '/plugin-admin/' . $PID . '?tab=enrollments')?>
        <?php else: ?>
          <table>
            <thead><tr><th>学员</th><th>课程</th><th>进度</th><th>停滞原因</th><th>AI 护栏决策</th></tr></thead>
            <tbody>
              <?php foreach ($health['risk_students'] as $i => $rs): $prop = $health['proposals'][$i] ?? []; ?>
              <tr>
                <td><?=htmlspecialchars((string)$rs['email'])?></td>
                <td><code><?=htmlspecialchars((string)$rs['course_slug'])?></code></td>
                <td><?=(int)$rs['progress']?>%</td>
                <td><?=htmlspecialchars((string)$rs['reason'])?></td>
                <td><strong><?=htmlspecialchars((string)($prop['decision'] ?? 'pending'))?></strong> (<?=htmlspecialchars((string)($prop['risk'] ?? 'low'))?>)</td>
              </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        <?php endif; ?>
      </div>
    <?php elseif ($tab === 'media'): ?>
      <div class="card">
        <h2>防盗水印与限时签名 URL（HMAC-SHA256）</h2>
        <form method="post" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(180px,1fr));gap:8px;align-items:end">
          <?=csrf_field()?>
          <input type="hidden" name="lf_action" value="sign_media">
          <div class="field"><label>媒体路径（HLS / 视频 / PDF）</label><input name="media_path" value="/uploads/courses/demo.m3u8"></div>
          <div class="field"><label>学员邮箱水印</label><input name="email" value="learner@example.com"></div>
          <div class="field"><label>有效期（秒）</label><input type="number" name="ttl" value="3600"></div>
          <button class="btn btn-primary btn-sm">生成签名链接</button>
        </form>
        <?php if (is_array($signedDemo)): ?>
          <div style="margin-top:12px;padding:10px;border:1px solid var(--border);border-radius:10px;word-break:break-all;font-size:12px">
            <strong>签名 URL：</strong><code><?=htmlspecialchars($signedDemo['url'])?></code>
          </div>
        <?php endif; ?>
      </div>
    <?php elseif ($tab === 'config'): ?>
      <div class="card">
        <h2>PayFlow SKU → 课程自动开课映射与密钥</h2>
        <form method="post">
          <?=csrf_field()?>
          <input type="hidden" name="lf_action" value="save_config">
          <div class="field"><label>SKU → 课程 Slug 映射（每行一条 <code>sku=course-slug</code>）</label><textarea name="sku_course_map" rows="5" placeholder="ai-bootcamp=course-ai-growth"><?=htmlspecialchars(implode("\n", $skuLines))?></textarea></div>
          <div class="field"><label>Webhook / API 共享密钥</label><input type="password" name="secret" value="<?=htmlspecialchars((string)($cfg['secret'] ?? ''))?>"></div>
          <div class="field"><label>可选外部上游地址（纯原生运行留空）</label><input name="upstream" value="<?=htmlspecialchars((string)($cfg['upstream'] ?? ''))?>" placeholder="留空表示纯 OpenFlow 原生运行"></div>
          <button class="btn btn-primary">保存配置</button>
        </form>
      </div>
    <?php else: ?>
      <div class="card mb-4">
        <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px">
          <form method="post" style="display:flex;gap:8px;flex-wrap:wrap">
            <?=csrf_field()?>
            <input type="hidden" name="lf_action" value="manual_enroll">
            <input type="email" name="email" placeholder="学员邮箱" required>
            <input name="course_slug" placeholder="课程 slug" required>
            <button class="btn btn-primary btn-sm">+ 手工开课</button>
          </form>
          <a class="btn btn-ghost btn-sm" href="/api/plugin/learnflow-academy/export-csv">导出学籍 CSV ↘</a>
        </div>
      </div>
      <div class="card">
        <h2>学籍台账（SQLite 唯一真源 · <?=count($enrollments)?>）</h2>
        <?php if (!$enrollments): ?>
          <?=empty_state('暂无学籍记录', '开启 PayFlow 后用户下单将按 SKU 自动开课，或直接在上方手工开课。', '配置 SKU 映射', '/plugin-admin/' . $PID . '?tab=config')?>
        <?php else: ?>
          <table>
            <thead><tr><th>学员邮箱</th><th>课程</th><th>状态</th><th>进度</th><th>防伪证书</th><th>更新时间</th></tr></thead>
            <tbody>
              <?php foreach ($enrollments as $row): ?>
              <tr>
                <td><?=htmlspecialchars((string)$row['email'])?></td>
                <td><code><?=htmlspecialchars((string)$row['course_slug'])?></code></td>
                <td><strong><?=htmlspecialchars((string)$row['status'])?></strong></td>
                <td><?=(int)$row['progress']?>%</td>
                <td><?=!empty($row['certificate_no']) ? '<a href="/certificate/' . urlencode((string)$row['certificate_no']) . '" target="_blank"><code>' . htmlspecialchars((string)$row['certificate_no']) . '</code></a>' : '—'?></td>
                <td><?=htmlspecialchars(substr((string)$row['updated_at'], 0, 19))?></td>
              </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        <?php endif; ?>
      </div>
    <?php endif; ?>
    <?php
});
