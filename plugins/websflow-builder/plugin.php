<?php
declare(strict_types=1);
/**
 * 魔块 WebsFlow · 原生落地页工场插件（Platform v3 · Batch 2 整合版）
 *
 * 彻底淘汰 iframe 依赖，在 OpenFlow SQLite 原生承载完整落地页闭环：
 *  1. 13 套场景模板库 + 44 成品区块目录 + 版本快照与一键回滚（wf_pages / wf_snapshots）
 *  2. 区块级人群定向（直读 UserLoop CDP 画像/阶段、新老访客、UTM、设备、时段）
 *  3. 故事线 → 质检（0–100 分）→ 单文件 HTML 导出（Meta/OG/JSON-LD 内嵌）→ 交付包流水线
 *  4. 公开免登托管路由（/api/plugin/websflow-builder/public?slug=...，已发布 200 / 草稿 404）+ 表单转化回流 EventBus
 *  5. 直连 Batch 1 双比例 z 检验（lib/AbTestStats.php）+ 6 个 MCP 工具供外部 Agent 直接生成/质检/导出落地页
 */
if (!class_exists('PluginSystem')) return;

require_once __DIR__ . '/../../lib/FamilyBridge.php';
require_once __DIR__ . '/../../lib/EventBus.php';
require_once __DIR__ . '/../../lib/CapabilityProvider.php';
require_once __DIR__ . '/../../lib/WebsFlowStudio.php';

$PID = 'websflow-builder';

/** @deprecated 兼容旧读取方镜像，唯一真源已收编至 SQLite wf_pages */
function websflow_synced_file(): string {
    return DATA_DIR . '/plugins/websflow-builder/synced-pages.json';
}

/**
 * 幂等同步/保存一条落地页（SQLite wf_pages 唯一真源 + 兼容镜像 + EventBus 广播）
 *
 * @param array<string,mixed> $in
 * @return array{ok:bool,page?:array<string,mixed>,error?:string}
 */
function websflow_sync_landing(array $in): array {
    $slug = trim((string)preg_replace('/[^a-z0-9_-]/i', '-', strtolower(trim((string)($in['slug'] ?? '')))), '-');
    $title = trim((string)($in['title'] ?? ''));
    if ($slug === '' || $title === '') {
        return ['ok' => false, 'error' => '需要提供 slug 与 title'];
    }

    $res = wf_save_page([
        'slug'        => $slug,
        'title'       => $title,
        'template_id' => trim((string)($in['template'] ?? $in['template_id'] ?? 'custom')),
        'hosted_url'  => trim((string)($in['hosted_url'] ?? '')),
        'status'      => (string)($in['status'] ?? 'published'),
        'blocks'      => is_array($in['blocks'] ?? null) ? $in['blocks'] : null,
        'seo'         => is_array($in['seo'] ?? null) ? $in['seo'] : null,
        'note'        => trim((string)($in['note'] ?? 'sync-page')),
    ]);
    if (empty($res['ok']) || empty($res['page'])) return $res;

    $page = $res['page'];
    $record = [
        'slug'       => $slug,
        'title'      => $title,
        'hosted_url' => (string)($page['hosted_url'] ?? ''),
        'html_bytes' => strlen((string)($in['html'] ?? '')),
        'template'   => (string)($page['template_id'] ?? ''),
        'synced_at'  => date('c'),
    ];
    try {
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
    } catch (\Throwable $e) {}

    if (!empty($in['html']) && is_string($in['html'])) {
        $htmlDir = DATA_DIR . '/plugins/websflow-builder/html';
        if (!is_dir($htmlDir)) @mkdir($htmlDir, 0755, true);
        @file_put_contents($htmlDir . '/' . $slug . '.html', $in['html'], LOCK_EX);
    }

    EventBus::publish('landing.page.published', $record, 'plugin:websflow-builder', 'wf_page:' . $slug . ':' . substr(hash('sha256', (string)($in['html'] ?? $title)), 0, 10));
    return ['ok' => true, 'page' => $page];
}

// ── 侧边栏挂载：已原生融合进「页面与落地页（魔块 WebsFlow）」（不再单独列为「扩展能力」）──
PluginSystem::register_admin_menu([
    'id'          => $PID,
    'label'       => '魔块 WebsFlow 落地页工场',
    'href'        => '/landing-pages',
    'area'        => 'touch',
    'group'       => '页面与落地页',
    'badge'       => 'Flow',
    'merged_into' => 'landing-pages',
    'sort'        => 25,
]);

CapabilityProvider::register('landing', $PID, function (string $action, array $payload) use ($PID): array {
    $cfg = FamilyBridge::config($PID);
    if ($action === 'list') {
        $pages = wf_list_pages(200);
        if (!$pages) $pages = json_read(websflow_synced_file());
        return ['ok' => true, 'data' => $pages];
    }
    if ($action === 'sync') {
        return websflow_sync_landing($payload);
    }
    if ($action === 'audit') {
        $p = wf_get_page((string)($payload['slug'] ?? ''));
        return $p ? ['ok' => true, 'data' => wf_audit_page($p)] : ['ok' => false, 'error' => 'page_not_found'];
    }
    if ($action === 'delivery_pack') {
        return wf_build_delivery_pack((string)($payload['slug'] ?? ''));
    }
    if ($action === 'health') {
        $h = FamilyBridge::health($PID, ['health' => '/api/health', 'default_upstream' => (string)($cfg['upstream'] ?? '')]);
        if (!$h['ok']) return ['fallback' => true, 'error' => $h['detail']];
        return ['ok' => true, 'data' => $h];
    }
    return ['ok' => false, 'error' => '未知 landing 动作: ' . $action];
}, 50);

// ── 鉴权助手（管理员登录或 Bearer secret）──
$wfIsBearer = static function () use ($PID): bool {
    $cfg = FamilyBridge::config($PID);
    $sec = (string)($cfg['secret'] ?? '');
    $hdr = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? '');
    $tok = str_starts_with($hdr, 'Bearer ') ? trim(substr($hdr, 7)) : '';
    return $sec !== '' && $tok !== '' && hash_equals($sec, $tok);
};
$wfAuthed = static function () use ($wfIsBearer): bool {
    if (function_exists('is_logged_in') && is_logged_in()) return true;
    return $wfIsBearer();
};

// API ①：健康检查
PluginSystem::register_api_route($PID, 'GET', 'health', function () use ($PID) {
    return PluginApiResponse::json(FamilyBridge::health($PID, ['health' => '/api/health'], true));
}, ['auth' => 'admin']);

// API ②：公开托管落地页（免登 200 HTML；草稿/不存在 404；按访客上下文做区块级人群定向）
PluginSystem::register_api_route($PID, 'GET', 'public', function () {
    $slug = trim((string)($_GET['slug'] ?? ''));
    $page = $slug !== '' ? wf_get_page($slug) : null;
    if (!$page || ($page['status'] ?? 'draft') !== 'published') {
        return PluginApiResponse::error('落地页不存在或未发布', 404);
    }
    wf_record_metric($slug, 'views');
    $ctx = blocktarget_context();
    $ua = strtolower((string)($_SERVER['HTTP_USER_AGENT'] ?? ''));
    $ctx['device'] = str_contains($ua, 'mobile') ? 'mobile' : 'desktop';
    header('Content-Type: text/html; charset=utf-8');
    echo wf_render_page_html($page, $ctx, true);
    return null;
}, ['auth' => 'none']);

// API ③：页面同步与创建
PluginSystem::register_api_route($PID, 'POST', 'sync-page', function (array $req) use ($wfAuthed, $wfIsBearer) {
    if (!$wfAuthed()) return PluginApiResponse::error('鉴权失败', 401);
    if (!$wfIsBearer() && !PluginSystem::csrf_request_valid(is_array($req['body'] ?? null) ? $req['body'] : null)) {
        return PluginApiResponse::error('CSRF 验证失败，请刷新页面重试。', 403);
    }
    $r = websflow_sync_landing((array)($req['body'] ?? []));
    return !empty($r['ok']) ? PluginApiResponse::json($r) : PluginApiResponse::error((string)($r['error'] ?? '同步失败'), 422);
}, ['auth' => 'none']);

// API ④：落地页表单转化回流（支持公开表单提交或 HMAC 签名回调）
PluginSystem::register_api_route($PID, 'POST', 'lead-hook', function (array $req) use ($PID) {
    $cfg = FamilyBridge::config($PID);
    $sec = (string)($cfg['secret'] ?? '');
    $sig = (string)($_SERVER['HTTP_X_OPENFLOW_SIGNATURE'] ?? '');
    if (str_starts_with($sig, 'sha256=')) $sig = substr($sig, 7);
    if ($sec !== '' && $sig !== '') {
        if (!hash_equals(hash_hmac('sha256', (string)($req['raw'] ?? ''), $sec), $sig)) {
            return PluginApiResponse::error('签名校验失败', 401);
        }
    } elseif ($sec !== '' && !(function_exists('is_logged_in') && is_logged_in()) && empty($_POST['slug'])) {
        return PluginApiResponse::error('签名校验失败', 401);
    }
    $d = (array)($req['body'] ?? []);
    $slug = (string)($d['slug'] ?? '');
    if ($slug !== '') wf_record_metric($slug, 'conversions');
    EventBus::publish('landing.form.submitted', [
        'slug'   => $slug,
        'email'  => (string)($d['email'] ?? ''),
        'phone'  => (string)($d['phone'] ?? ''),
        'utm'    => (array)($d['utm'] ?? []),
        'fields' => (array)($d['fields'] ?? []),
    ], 'plugin:websflow-builder');
    return PluginApiResponse::json(['received' => true, 'slug' => $slug]);
}, ['auth' => 'none']);

// API ⑤：交付包与单文件 HTML 导出
PluginSystem::register_api_route($PID, 'GET', 'export-html', function () use ($wfAuthed) {
    if (!$wfAuthed()) return PluginApiResponse::error('鉴权失败', 401);
    $slug = trim((string)($_GET['slug'] ?? ''));
    $pack = wf_build_delivery_pack($slug);
    if (empty($pack['ok'])) return PluginApiResponse::error('页面不存在', 404);
    if (!empty($_GET['download'])) {
        header('Content-Type: text/html; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . preg_replace('/[^a-z0-9_-]/i', '-', $slug) . '.html"');
        echo (string)$pack['html'];
        return null;
    }
    return PluginApiResponse::json($pack);
}, ['auth' => 'none']);

// API ⑤b：轻量预览刷新（管理员会话或 Bearer secret；只读，不落盘）
PluginSystem::register_api_route($PID, 'GET', 'preview', function () use ($wfAuthed) {
    if (!$wfAuthed()) return PluginApiResponse::error('鉴权失败', 401);
    $slug = trim((string)($_GET['slug'] ?? ''));
    $page = $slug !== '' ? wf_get_page($slug) : null;
    if (!$page) return PluginApiResponse::error('页面不存在', 404);
    return PluginApiResponse::json([
        'ok'      => true,
        'slug'    => $slug,
        'version' => (int)($page['version'] ?? 0),
        'preview' => wf_render_page_html($page, [], true),
    ]);
}, ['auth' => 'none']);

// API ⑥：P1-G3 区块拖拽重排（管理员）
PluginSystem::register_api_route($PID, 'POST', 'reorder', function (array $req) {
    $d = (array)($req['body'] ?? []);
    $slug = trim((string)($d['slug'] ?? ''));
    $order = is_array($d['order'] ?? null) ? $d['order'] : [];
    $r = wf_reorder_blocks($slug, $order);
    if (empty($r['ok'])) return PluginApiResponse::error((string)($r['error'] ?? '重排失败'), 422);
    $page = is_array($r['page'] ?? null) ? $r['page'] : wf_get_page($slug);
    $r['preview'] = $page ? wf_render_page_html($page, [], true) : '';
    return PluginApiResponse::json($r);
}, ['auth' => 'admin']);

// API ⑦：P1-G3 无感防抖自动保存（管理员，不刷爆版本快照）
PluginSystem::register_api_route($PID, 'POST', 'autosave', function (array $req) {
    $d = (array)($req['body'] ?? []);
    $slug = trim((string)($d['slug'] ?? ''));
    $r = wf_autosave_draft($slug, $d);
    return !empty($r['ok']) ? PluginApiResponse::json($r) : PluginApiResponse::error((string)($r['error'] ?? '自动保存失败'), 422);
}, ['auth' => 'admin']);

// ── 6 个 MCP 工具：供外部强 Agent 直接编排、质检与导出落地页 ──
PluginSystem::register_mcp_tool(
    $PID,
    'websflow_list_pages',
    '列出魔块 WebsFlow 落地页工场中的所有落地页及曝光/转化统计',
    ['type' => 'object', 'properties' => []],
    fn(): array => ['pages' => wf_list_pages(100), 'templates' => array_keys(wf_templates()), 'block_count' => count(wf_block_catalog())]
);

PluginSystem::register_mcp_tool(
    $PID,
    'websflow_create_from_template',
    '从 13 套场景模板一键创建落地页（自动写首版版本快照）',
    [
        'type'       => 'object',
        'required'   => ['template_id', 'slug', 'title'],
        'properties' => [
            'template_id' => ['type' => 'string'],
            'slug'        => ['type' => 'string'],
            'title'       => ['type' => 'string'],
            'status'      => ['type' => 'string', 'description' => 'draft / published'],
        ],
    ],
    fn(array $args): array => wf_create_from_template((string)($args['template_id'] ?? 'saas-growth'), (string)($args['slug'] ?? ''), (string)($args['title'] ?? ''), $args)
);

PluginSystem::register_mcp_tool(
    $PID,
    'websflow_update_blocks',
    '更新落地页区块内容、区块级人群定向规则与 SEO 元数据（自动记录新版本快照）',
    [
        'type'       => 'object',
        'required'   => ['slug', 'title', 'blocks'],
        'properties' => [
            'slug'   => ['type' => 'string'],
            'title'  => ['type' => 'string'],
            'blocks' => ['type' => 'array'],
            'seo'    => ['type' => 'object'],
            'status' => ['type' => 'string'],
            'note'   => ['type' => 'string'],
        ],
    ],
    fn(array $args): array => wf_save_page($args)
);

PluginSystem::register_mcp_tool(
    $PID,
    'websflow_audit_page',
    '对指定落地页执行故事线与上线前质检（返回 0-100 分与逐条修改建议）',
    ['type' => 'object', 'required' => ['slug'], 'properties' => ['slug' => ['type' => 'string']]],
    function (array $args): array {
        $p = wf_get_page((string)($args['slug'] ?? ''));
        return $p ? wf_audit_page($p) : ['ok' => false, 'error' => 'page_not_found'];
    }
);

PluginSystem::register_mcp_tool(
    $PID,
    'websflow_export_html',
    '导出落地页自包含单文件 HTML（内嵌 Meta / OG / JSON-LD 结构化数据）',
    ['type' => 'object', 'required' => ['slug'], 'properties' => ['slug' => ['type' => 'string']]],
    function (array $args): array {
        $p = wf_get_page((string)($args['slug'] ?? ''));
        if (!$p) return ['ok' => false, 'error' => 'page_not_found'];
        $html = wf_render_page_html($p, [], true);
        return ['ok' => true, 'slug' => $p['slug'], 'html_bytes' => strlen($html), 'html' => $html];
    }
);

PluginSystem::register_mcp_tool(
    $PID,
    'websflow_delivery_pack',
    '生成落地页完整交付包（单文件 HTML + 质检分 + UTM 投放链接 + A/B z 检验结论）',
    ['type' => 'object', 'required' => ['slug'], 'properties' => ['slug' => ['type' => 'string']]],
    fn(array $args): array => wf_build_delivery_pack((string)($args['slug'] ?? ''))
);

// ── 插件配置与诊断页（日常落地页制作已原生融合至 /landing-pages，此处默认进入密钥与配置页）──
PluginSystem::register_admin_page($PID, function () use ($PID): void {
    require_once __DIR__ . '/../../lib/WebsFlowWorkspace.php';
    websflow_render_workspace([
        'base_url'    => '/plugin-admin/' . $PID,
        'sub_param'   => 'sub',
        'sub'         => isset($_GET['sub']) ? (string)$_GET['sub'] : 'config',
        'embedded'    => false,
        'render_tabs' => true,
    ]);
});
