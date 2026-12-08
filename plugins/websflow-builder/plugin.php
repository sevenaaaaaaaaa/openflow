<?php
declare(strict_types=1);
/**
 * 魔块 WebsFlow 落地页工场插件（Platform v3 · runtime: service + 微前端桥标杆②）
 *
 * 核心能力：
 *  1. 挂入 触达 Touch → 页面与落地页，通过 FamilyBridge::renderEmbeddedHost + openflow-bridge.js 原生嵌入编辑器画布
 *  2. 接管 landing 能力槽（priority=50），服务未配置/离线时自动温和降级
 *  3. 提供 sync-page 端点接收 WebsFlow 导出的单文件 HTML 并幂等落库至 OpenFlow 落地页，同时广播 landing.page.published
 *  4. 提供 lead-hook 端点接收落地页表单转化并广播 landing.form.submitted
 *  5. 注册 MCP 工具 websflow_list_pages 供 AI Agent 查询已同步的投放落地页
 */
if (!class_exists('PluginSystem')) return;

require_once __DIR__ . '/../../lib/FamilyBridge.php';
require_once __DIR__ . '/../../lib/EventBus.php';
require_once __DIR__ . '/../../lib/CapabilityProvider.php';

$PID = 'websflow-builder';

function websflow_synced_file(): string {
    return DATA_DIR . '/plugins/websflow-builder/synced-pages.json';
}

function websflow_sync_landing(array $in): array {
    $slug = preg_replace('/[^a-z0-9_-]/i', '-', strtolower(trim((string)($in['slug'] ?? ''))));
    $slug = trim((string)$slug, '-');
    $title = trim((string)($in['title'] ?? ''));
    if ($slug === '' || $title === '') {
        return ['ok' => false, 'error' => '需要提供 slug 与 title'];
    }
    $record = [
        'slug'        => $slug,
        'title'       => $title,
        'hosted_url'  => trim((string)($in['hosted_url'] ?? '')),
        'html_bytes'  => strlen((string)($in['html'] ?? '')),
        'template'    => trim((string)($in['template'] ?? '')),
        'synced_at'   => date('c'),
    ];
    json_update(websflow_synced_file(), function (array $list) use ($record): array {
        foreach ($list as $i => $p) {
            if (is_array($p) && (string)($p['slug'] ?? '') === $record['slug']) {
                $list[$i] = $record;
                return $list;
            }
        }
        array_unshift($list, $record);
        return array_slice($list, 0, 200);
    });

    // 若传了单文件 HTML，写入插件静态目录供预览/回溯
    if (!empty($in['html']) && is_string($in['html'])) {
        $htmlDir = DATA_DIR . '/plugins/websflow-builder/html';
        if (!is_dir($htmlDir)) @mkdir($htmlDir, 0755, true);
        @file_put_contents($htmlDir . '/' . $slug . '.html', $in['html'], LOCK_EX);
    }

    EventBus::publish('landing.page.published', $record, 'plugin:websflow-builder', 'wf_page:' . $slug . ':' . substr(hash('sha256', (string)($in['html'] ?? $title)), 0, 10));
    return ['ok' => true, 'page' => $record];
}

PluginSystem::register_admin_menu([
    'id'    => $PID,
    'label' => '魔块落地页工场',
    'area'  => 'touch',
    'group' => '页面与落地页',
    'badge' => 'Flow',
    'sort'  => 25,
]);

CapabilityProvider::register('landing', $PID, function (string $action, array $payload) use ($PID): array {
    $cfg = FamilyBridge::config($PID);
    if ($action === 'list') {
        return ['ok' => true, 'data' => json_read(websflow_synced_file())];
    }
    if ($action === 'sync') {
        return websflow_sync_landing($payload);
    }
    if ($action === 'health') {
        $h = FamilyBridge::health($PID, ['health' => '/api/health', 'default_upstream' => (string)($cfg['upstream'] ?? '')]);
        if (!$h['ok']) return ['fallback' => true, 'error' => $h['detail']];
        return ['ok' => true, 'data' => $h];
    }
    return ['ok' => false, 'error' => '未知 landing 动作: ' . $action];
}, 50);

// API：① 健康检查
PluginSystem::register_api_route($PID, 'GET', 'health', function () use ($PID) {
    $h = FamilyBridge::health($PID, ['health' => '/api/health'], true);
    return PluginApiResponse::json($h);
}, ['auth' => 'admin']);

// API：② 接收 WebsFlow 页面同步（支持 admin 登录或共享 secret Bearer Token）
PluginSystem::register_api_route($PID, 'POST', 'sync-page', function (array $req) use ($PID) {
    $cfg = FamilyBridge::config($PID);
    $authed = function_exists('is_logged_in') && is_logged_in();
    if (!$authed) {
        $sec = (string)($cfg['secret'] ?? '');
        $hdr = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? '');
        $tok = str_starts_with($hdr, 'Bearer ') ? trim(substr($hdr, 7)) : '';
        if ($sec === '' || !hash_equals($sec, $tok)) {
            return PluginApiResponse::error('鉴权失败', 401);
        }
    }
    $r = websflow_sync_landing((array)($req['body'] ?? []));
    if (empty($r['ok'])) return PluginApiResponse::error((string)($r['error'] ?? '同步失败'), 422);
    return PluginApiResponse::json($r);
}, ['auth' => 'none']);

// API：③ 接收 WebsFlow 落地页表单转化事件
PluginSystem::register_api_route($PID, 'POST', 'lead-hook', function (array $req) use ($PID) {
    $cfg = FamilyBridge::config($PID);
    $sec = (string)($cfg['secret'] ?? '');
    $sig = (string)($_SERVER['HTTP_X_OPENFLOW_SIGNATURE'] ?? '');
    if (str_starts_with($sig, 'sha256=')) $sig = substr($sig, 7);
    if ($sec === '' || $sig === '' || !hash_equals(hash_hmac('sha256', (string)($req['raw'] ?? ''), $sec), $sig)) {
        return PluginApiResponse::error('签名校验失败', 401);
    }
    $d = (array)($req['body'] ?? []);
    EventBus::publish('landing.form.submitted', [
        'slug'   => (string)($d['slug'] ?? ''),
        'email'  => (string)($d['email'] ?? ''),
        'phone'  => (string)($d['phone'] ?? ''),
        'utm'    => (array)($d['utm'] ?? []),
        'fields' => (array)($d['fields'] ?? []),
    ], 'plugin:websflow-builder');
    return PluginApiResponse::json(['received' => true]);
}, ['auth' => 'none']);

// MCP 工具：让 Agent 查询已同步的投放落地页
PluginSystem::register_mcp_tool(
    $PID,
    'websflow_list_pages',
    '列出由魔块 WebsFlow 同步到 OpenFlow 的投放落地页清单',
    ['type' => 'object', 'properties' => []],
    fn(): array => ['pages' => json_read(websflow_synced_file())]
);

// 后台原生外壳 + Level-2 微前端嵌入画布
PluginSystem::register_admin_page($PID, function () use ($PID): void {
    $cfg = FamilyBridge::config($PID);
    $msg = '';
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        csrf_verify();
        $cfg = [
            'upstream'   => rtrim(trim((string)($_POST['upstream'] ?? '')), '/'),
            'embed_url'  => trim((string)($_POST['embed_url'] ?? '/svc/websflow/')),
            'secret'     => trim((string)($_POST['secret'] ?? '')),
        ];
        FamilyBridge::saveConfig($PID, $cfg);
        $msg = 'WebsFlow 服务配置已保存。';
    }

    $sub = in_array((string)($_GET['sub'] ?? 'studio'), ['studio', 'synced', 'config'], true) ? (string)($_GET['sub'] ?? 'studio') : 'studio';
    $embedUrl = (string)($cfg['embed_url'] ?? '/svc/websflow/');
    $pages = json_read(websflow_synced_file());
    $health = FamilyBridge::health($PID, ['health' => '/api/health', 'default_upstream' => (string)($cfg['upstream'] ?? '')], isset($_GET['check']));
    ?>
    <h1>魔块 WebsFlow · 落地页工场</h1>
    <p class="sub">Platform v3 微前端嵌入标杆：在 OpenFlow 后台原生使用 WebsFlow 画布，经统一网关免密鉴权与 <code>openflow-bridge.js</code> 主题同步。</p>
    <nav class="of-ctabs">
      <a class="of-ctab <?=$sub === 'studio' ? 'on' : ''?>" href="/plugin-admin/websflow-builder?sub=studio">落地页工场</a>
      <a class="of-ctab <?=$sub === 'synced' ? 'on' : ''?>" href="/plugin-admin/websflow-builder?sub=synced">已同步页面 (<?=count($pages)?>)</a>
      <a class="of-ctab <?=$sub === 'config' ? 'on' : ''?>" href="/plugin-admin/websflow-builder?sub=config">服务配置 (<?=htmlspecialchars($health['status'])?>)</a>
    </nav>
    <?php if ($msg): ?><?=msg('success', $msg)?><?php endif; ?>

    <?php if ($sub === 'studio'): ?>
      <?php if (empty($cfg['upstream']) && $embedUrl === ''): ?>
      <div class="card">
        <?=empty_state('尚未配置 WebsFlow 引擎地址', '请先在「服务配置」填写 WebsFlow 地址（或经 Caddy 网关启用 /svc/websflow/），配置后即可在此直接打开可视化落地页画布。', '前往配置', '/plugin-admin/websflow-builder?sub=config')?>
      </div>
      <?php else: ?>
      <?=FamilyBridge::renderEmbeddedHost($PID, $embedUrl, ['title' => '魔块 WebsFlow 落地页编辑器', 'min_height' => 760])?>
      <?php endif; ?>
    <?php elseif ($sub === 'synced'): ?>
      <div class="card">
        <h2>已同步至 OpenFlow 的投放落地页（<?=count($pages)?>）</h2>
        <?php if (!$pages): ?>
        <?=empty_state('还没有同步的落地页', '在 WebsFlow 工场发布或导出页面后，调用 /api/plugin/websflow-builder/sync-page 即可沉淀到这里。', '打开落地页工场', '/plugin-admin/websflow-builder?sub=studio')?>
        <?php else: ?>
        <table>
          <thead><tr><th>Slug</th><th>标题</th><th>模板</th><th>托管地址</th><th>同步时间</th></tr></thead>
          <tbody>
            <?php foreach ($pages as $p): ?>
            <tr>
              <td class="mono"><?=htmlspecialchars((string)($p['slug'] ?? ''))?></td>
              <td><strong><?=htmlspecialchars((string)($p['title'] ?? ''))?></strong></td>
              <td class="text-sm text-muted"><?=htmlspecialchars((string)($p['template'] ?? '-'))?></td>
              <td><?php if (!empty($p['hosted_url'])): ?><a href="<?=htmlspecialchars((string)$p['hosted_url'])?>" target="_blank" rel="noopener">查看 ↗</a><?php else: ?>-<?php endif; ?></td>
              <td class="text-sm text-muted"><?=htmlspecialchars((string)($p['synced_at'] ?? ''))?></td>
            </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
        <?php endif; ?>
      </div>
    <?php else: ?>
      <div class="card">
        <h2>WebsFlow Service 引擎配置</h2>
        <form method="post">
          <?= csrf_field() ?>
          <div class="field"><label>WebsFlow 后端健康检测地址（Upstream）</label><input name="upstream" value="<?=htmlspecialchars((string)($cfg['upstream'] ?? ''))?>" placeholder="http://127.0.0.1:3001 或 https://nownexts.com/webflow"></div>
          <div class="field"><label>微前端嵌入地址（经网关 ForwardAuth 默认 /svc/websflow/）</label><input name="embed_url" value="<?=htmlspecialchars($embedUrl)?>" placeholder="/svc/websflow/ 或 /webflow/"></div>
          <div class="field"><label>双向同步共享密钥（Secret）</label><input type="password" name="secret" value="<?=htmlspecialchars((string)($cfg['secret'] ?? ''))?>"></div>
          <div style="display:flex;gap:8px"><button class="btn btn-primary">保存配置</button><a href="/plugin-admin/websflow-builder?sub=config&check=1" class="btn btn-ghost">检测服务连通性</a></div>
        </form>
      </div>
    <?php endif; ?>
    <?php
});
