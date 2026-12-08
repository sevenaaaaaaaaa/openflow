<?php
declare(strict_types=1);
/**
 * 林下学院 LearnFlow · 课程与训练营交付插件 v1.0（Platform v3 · runtime: php-inproc）
 *
 * 核心闭环：
 *  1. 订阅 EventBus 的 commerce.order.paid 与 commerce.refunded（由 PayFlow 广播），按 sku_course_map 自动开课入学与退款撤权
 *  2. 提供 progress-hook 端点接收 LearnFlow 学员进度与结业证书回传，结业时广播 course.completed
 *  3. 接管 courses 能力槽（priority=50），挂入 触达 Touch → 学院与活动
 *  4. 注册 MCP 工具 learnflow_enrollment_status 供 AI Agent 查询学员在学/结业/撤权状态
 */
if (!class_exists('PluginSystem')) return;

require_once __DIR__ . '/../../lib/FamilyBridge.php';
require_once __DIR__ . '/../../lib/EventBus.php';
require_once __DIR__ . '/../../lib/CapabilityProvider.php';

$PID = 'learnflow-academy';

function learnflow_enrollments_file(): string {
    return DATA_DIR . '/plugins/learnflow-academy/enrollments.json';
}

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
 * 幂等更新学员课程入学/进度/撤权状态
 *
 * @return array{ok:bool,enrollment?:array<string,mixed>,error?:string}
 */
function learnflow_upsert_enrollment(string $email, string $courseSlug, string $status, array $meta = []): array {
    $email = strtolower(trim($email));
    $courseSlug = trim($courseSlug);
    if ($email === '' || $courseSlug === '') {
        return ['ok' => false, 'error' => '需要提供 email 与 course_slug'];
    }
    if (!in_array($status, ['active', 'completed', 'revoked'], true)) {
        return ['ok' => false, 'error' => '非法状态: ' . $status];
    }

    $key = $email . '::' . $courseSlug;
    $now = date('c');
    $saved = [];

    json_update(learnflow_enrollments_file(), function (array $map) use ($key, $email, $courseSlug, $status, $meta, $now, &$saved): array {
        $prev = is_array($map[$key] ?? null) ? $map[$key] : [];
        $progress = isset($meta['progress']) ? max(0, min(100, (int)$meta['progress'])) : (int)($prev['progress'] ?? 0);
        if ($status === 'completed') $progress = 100;

        $saved = [
            'key'            => $key,
            'email'          => $email,
            'course_slug'    => $courseSlug,
            'status'         => $status,
            'progress'       => $progress,
            'certificate_no' => trim((string)($meta['certificate_no'] ?? $prev['certificate_no'] ?? '')),
            'order_no'       => trim((string)($meta['order_no'] ?? $prev['order_no'] ?? '')),
            'product'        => trim((string)($meta['product'] ?? $prev['product'] ?? '')),
            'source'         => trim((string)($meta['source'] ?? $prev['source'] ?? 'openflow')),
            'enrolled_at'    => (string)($prev['enrolled_at'] ?? $now),
            'completed_at'   => $status === 'completed' ? ((string)($prev['completed_at'] ?? '') ?: $now) : (string)($prev['completed_at'] ?? ''),
            'updated_at'     => $now,
        ];
        $map[$key] = $saved;
        return $map;
    });

    // 若配置了独立 LearnFlow 上游，旁路同步入学/撤权状态（失败静默）
    $cfg = FamilyBridge::config('learnflow-academy');
    if (!empty($cfg['upstream']) && in_array($status, ['active', 'revoked'], true)) {
        FamilyBridge::request('learnflow-academy', 'POST', '/api/v1.php', [
            'action'      => $status === 'active' ? 'enroll' : 'revoke',
            'email'       => $email,
            'course_slug' => $courseSlug,
            'order_no'    => $saved['order_no'],
        ], [
            'base_url' => (string)$cfg['upstream'],
            'token'    => (string)($cfg['secret'] ?? ''),
            'timeout'  => 3,
        ]);
    }

    $evType = match ($status) {
        'active'    => 'course.enrolled',
        'completed' => 'course.completed',
        'revoked'   => 'course.revoked',
    };
    $idemSuffix = $saved['order_no'] !== '' ? $saved['order_no'] : ($saved['certificate_no'] ?: substr(md5($now), 0, 8));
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
        return learnflow_upsert_enrollment(
            (string)($payload['email'] ?? ''),
            (string)($payload['course_slug'] ?? ''),
            'active',
            $payload
        );
    }
    if ($action === 'revoke') {
        return learnflow_upsert_enrollment(
            (string)($payload['email'] ?? ''),
            (string)($payload['course_slug'] ?? ''),
            'revoked',
            $payload
        );
    }
    if ($action === 'status') {
        $email = strtolower(trim((string)($payload['email'] ?? '')));
        $all = array_values(json_read(learnflow_enrollments_file()));
        $rows = $email !== '' ? array_values(array_filter($all, fn($r) => is_array($r) && ($r['email'] ?? '') === $email)) : $all;
        return ['ok' => true, 'data' => $rows];
    }
    if ($action === 'list') {
        return ['ok' => true, 'data' => array_values(json_read(learnflow_enrollments_file()))];
    }
    return ['ok' => false, 'error' => '未知 courses 动作: ' . $action];
}, 50);

// ── 订阅 EventBus：PayFlow 成交自动开课，退款自动撤权 ──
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

// ── API 端点：学员进度与结业回传 / 入学名单 ──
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
    $isDone = !empty($d['completed']) || $progress >= 100;
    $r = learnflow_upsert_enrollment(
        (string)($d['email'] ?? ''),
        (string)($d['course_slug'] ?? ''),
        $isDone ? 'completed' : 'active',
        [
            'progress'       => $progress,
            'certificate_no' => (string)($d['certificate_no'] ?? ''),
            'source'         => 'learnflow:progress',
        ]
    );
    return !empty($r['ok']) ? PluginApiResponse::json($r) : PluginApiResponse::error((string)($r['error'] ?? '更新失败'), 422);
}, ['auth' => 'none']);

PluginSystem::register_api_route($PID, 'GET', 'enrollments', function () {
    return PluginApiResponse::json(['enrollments' => array_values(json_read(learnflow_enrollments_file()))]);
}, ['auth' => 'admin']);

// ── MCP 工具：查询学员课程与结业状态 ──
PluginSystem::register_mcp_tool(
    $PID,
    'learnflow_enrollment_status',
    '查询林下学院 LearnFlow 学员的课程入学、学习进度与结业证书状态（不传 email 返回最近 30 条）',
    [
        'type'       => 'object',
        'properties' => [
            'email' => ['type' => 'string', 'description' => '可选：学员邮箱'],
        ],
    ],
    function (array $args): array {
        $email = strtolower(trim((string)($args['email'] ?? '')));
        $all = array_values(json_read(learnflow_enrollments_file()));
        if ($email !== '') {
            $rows = array_values(array_filter($all, fn($r) => is_array($r) && ($r['email'] ?? '') === $email));
            return ['email' => $email, 'count' => count($rows), 'enrollments' => $rows];
        }
        return ['count' => count($all), 'enrollments' => array_slice($all, 0, 30)];
    }
);

// ── 后台三页签管理壳 ──
PluginSystem::register_admin_page($PID, function () use ($PID): void {
    $cfg = FamilyBridge::config($PID);
    $msg = '';
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        csrf_verify();
        $act = (string)($_POST['action'] ?? 'save_config');
        if ($act === 'manual_enroll') {
            $r = learnflow_upsert_enrollment(
                (string)($_POST['email'] ?? ''),
                (string)($_POST['course_slug'] ?? ''),
                'active',
                ['source' => 'admin:manual']
            );
            $msg = !empty($r['ok']) ? '已手动开通学员课程权限。' : ('开课失败：' . (string)($r['error'] ?? ''));
        } else {
            $rawMap = trim((string)($_POST['sku_course_map'] ?? ''));
            $parsedMap = [];
            foreach (preg_split('/\r?\n/', $rawMap) ?: [] as $line) {
                $line = trim($line);
                if ($line === '' || !str_contains($line, '=')) continue;
                [$sku, $course] = array_map('trim', explode('=', $line, 2));
                if ($sku !== '' && $course !== '') $parsedMap[$sku] = $course;
            }
            $cfg = [
                'upstream'       => rtrim(trim((string)($_POST['upstream'] ?? '')), '/'),
                'embed_url'      => trim((string)($_POST['embed_url'] ?? '')),
                'secret'         => trim((string)($_POST['secret'] ?? '')),
                'sku_course_map' => $parsedMap,
            ];
            FamilyBridge::saveConfig($PID, $cfg);
            $msg = '林下学院 LearnFlow 配置与 SKU 映射已保存。';
        }
    }

    $tab = (string)($_GET['tab'] ?? 'enrollments');
    $rows = array_values(json_read(learnflow_enrollments_file()));
    $mapLines = [];
    foreach ((array)($cfg['sku_course_map'] ?? []) as $sku => $course) {
        $mapLines[] = $sku . '=' . $course;
    }
    $embedUrl = (string)($cfg['embed_url'] ?? $cfg['upstream'] ?? '');
    ?>
    <h1>林下学院 LearnFlow · 课程与训练营</h1>
    <p class="sub">接管 <code>courses</code> 能力槽：自动消费 PayFlow 成交事件完成开课入学、退款自动撤权，并回流结业证书与学习进度。</p>
    <?php if ($msg): ?><?=msg('success', $msg)?><?php endif; ?>

    <div class="flex gap-2 mb-4">
      <a class="btn <?=$tab === 'enrollments' ? 'btn-primary' : 'btn-ghost'?>" href="/admin/plugin-page?id=<?=$PID?>&tab=enrollments">学员入学与结业 (<?=count($rows)?>)</a>
      <a class="btn <?=$tab === 'config' ? 'btn-primary' : 'btn-ghost'?>" href="/admin/plugin-page?id=<?=$PID?>&tab=config">SKU 课程映射与配置</a>
      <a class="btn <?=$tab === 'portal' ? 'btn-primary' : 'btn-ghost'?>" href="/admin/plugin-page?id=<?=$PID?>&tab=portal">学院交付台</a>
    </div>

    <?php if ($tab === 'portal'): ?>
      <?php if ($embedUrl === ''): ?>
        <div class="card">
          <?=empty_state('尚未配置独立 LearnFlow 交付台地址', '可直接仅用本插件的本地开课台账，或在配置页填入独立部署的 LearnFlow 地址实现画布嵌入。', '前往填写地址', '/admin/plugin-page?id=' . $PID . '&tab=config')?>
        </div>
      <?php else: ?>
        <?=FamilyBridge::renderEmbeddedHost($PID, $embedUrl, ['height' => '740px', 'title' => '林下学院 LearnFlow 交付台'])?>
      <?php endif; ?>
    <?php elseif ($tab === 'config'): ?>
      <div class="card">
        <h2>LearnFlow 联动与 PayFlow SKU 映射</h2>
        <form method="post">
          <?=csrf_field()?>
          <input type="hidden" name="action" value="save_config">
          <div class="field"><label>LearnFlow 上游地址（可选）</label><input name="upstream" value="<?=htmlspecialchars((string)($cfg['upstream'] ?? ''))?>" placeholder="https://learn.your-domain.com"></div>
          <div class="field"><label>后台内嵌地址（可选）</label><input name="embed_url" value="<?=htmlspecialchars((string)($cfg['embed_url'] ?? ''))?>" placeholder="https://learn.your-domain.com/admin"></div>
          <div class="field"><label>共享 Webhook 密钥（X-OpenFlow-Signature / Bearer）</label><input type="password" name="secret" value="<?=htmlspecialchars((string)($cfg['secret'] ?? ''))?>"></div>
          <div class="field"><label>PayFlow 商品 SKU → 课程 Slug 映射（每行一条：<code>sku=course-slug</code>）</label>
            <textarea name="sku_course_map" rows="5" placeholder="ai-bootcamp-2026=ai-growth-camp&#10;pro-annual=foundations-101"><?=htmlspecialchars(implode("\n", $mapLines))?></textarea>
          </div>
          <button class="btn btn-primary">保存配置</button>
        </form>
      </div>
    <?php else: ?>
      <div class="card">
        <h2>手动开通学员课程</h2>
        <form method="post" class="flex gap-4">
          <?=csrf_field()?>
          <input type="hidden" name="action" value="manual_enroll">
          <input name="email" type="email" required placeholder="learner@example.com" style="flex:1">
          <input name="course_slug" required placeholder="课程 slug，如 ai-growth-camp" style="flex:1">
          <button class="btn btn-primary">立即开课</button>
        </form>
      </div>

      <div class="card">
        <h2>学员入学与结业台账（<?=count($rows)?>）</h2>
        <?php if (!$rows): ?>
          <?=empty_state('暂无学员入学记录', '配置 PayFlow 商品 SKU 与课程映射后，用户支付成功将自动出现在此列表并完成开课。', '配置 SKU 课程映射', '/admin/plugin-page?id=' . $PID . '&tab=config')?>
        <?php else: ?>
          <table>
            <thead><tr><th>学员邮箱</th><th>课程 Slug</th><th>状态</th><th>进度</th><th>证书号</th><th>来源</th><th>更新时间</th></tr></thead>
            <tbody>
              <?php foreach (array_slice($rows, 0, 100) as $r): ?>
              <tr>
                <td><?=htmlspecialchars((string)($r['email'] ?? ''))?></td>
                <td><code><?=htmlspecialchars((string)($r['course_slug'] ?? ''))?></code></td>
                <td><span class="badge"><?=htmlspecialchars((string)($r['status'] ?? 'active'))?></span></td>
                <td><?=(int)($r['progress'] ?? 0)?>%</td>
                <td><?=htmlspecialchars((string)($r['certificate_no'] ?? '-'))?></td>
                <td><?=htmlspecialchars((string)($r['source'] ?? ''))?></td>
                <td><?=htmlspecialchars(substr((string)($r['updated_at'] ?? ''), 0, 19))?></td>
              </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        <?php endif; ?>
      </div>
    <?php endif; ?>
    <?php
});
