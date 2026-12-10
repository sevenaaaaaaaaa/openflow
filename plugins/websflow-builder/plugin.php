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
$wfAuthed = static function () use ($PID): bool {
    if (function_exists('is_logged_in') && is_logged_in()) return true;
    $cfg = FamilyBridge::config($PID);
    $sec = (string)($cfg['secret'] ?? '');
    $hdr = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? '');
    $tok = str_starts_with($hdr, 'Bearer ') ? trim(substr($hdr, 7)) : '';
    return $sec !== '' && $tok !== '' && hash_equals($sec, $tok);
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
PluginSystem::register_api_route($PID, 'POST', 'sync-page', function (array $req) use ($wfAuthed) {
    if (!$wfAuthed()) return PluginApiResponse::error('鉴权失败', 401);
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

// ── 后台全原生 5 页签落地页工场（零 iframe）──
PluginSystem::register_admin_page($PID, function () use ($PID): void {
    $cfg = FamilyBridge::config($PID);
    $msg = '';
    $msgType = 'success';

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        csrf_verify();
        $act = (string)($_POST['wf_action'] ?? 'save_config');
        if ($act === 'create_from_tpl') {
            $r = wf_create_from_template(
                (string)($_POST['template_id'] ?? 'saas-growth'),
                (string)($_POST['slug'] ?? ''),
                (string)($_POST['title'] ?? ''),
                ['status' => (string)($_POST['status'] ?? 'draft')]
            );
            $msgType = !empty($r['ok']) ? 'success' : 'error';
            $msg = !empty($r['ok']) ? '已从模板创建落地页：' . (string)($r['page']['slug'] ?? '') : ('创建失败：' . (string)($r['error'] ?? ''));
        } elseif ($act === 'add_block') {
            $slug = trim((string)($_POST['slug'] ?? ''));
            $bType = trim((string)($_POST['block_type'] ?? 'hero_split'));
            $page = wf_get_page($slug);
            $cat = wf_block_catalog();
            if ($page && isset($cat[$bType])) {
                $blocks = (array)$page['blocks'];
                $blocks[] = [
                    'id'       => 'blk_' . (count($blocks) + 1) . '_' . $bType,
                    'type'     => $bType,
                    'label'    => $cat[$bType]['label'],
                    'props'    => $cat[$bType]['defaults'],
                    'audience' => array_filter([
                        'visitor' => trim((string)($_POST['aud_visitor'] ?? '')),
                        'stage'   => trim((string)($_POST['aud_stage'] ?? '')),
                        'device'  => trim((string)($_POST['aud_device'] ?? '')),
                        'utm'     => trim((string)($_POST['aud_utm'] ?? '')),
                    ]),
                ];
                wf_save_page(array_merge($page, ['blocks' => $blocks, 'note' => '添加区块 ' . $bType]));
                $msg = '已向页面添加区块并自动生成新快照。';
            }
        } elseif ($act === 'edit_block') {
            $slug = trim((string)($_POST['slug'] ?? ''));
            $idx = (int)($_POST['block_index'] ?? -1);
            $page = wf_get_page($slug);
            if ($page && isset($page['blocks'][$idx]) && is_array($page['blocks'][$idx])) {
                $blocks = (array)$page['blocks'];
                $props = is_array($blocks[$idx]['props'] ?? null) ? $blocks[$idx]['props'] : [];
                $headingKey = array_key_exists('h1', $props) ? 'h1' : 'title';
                if (isset($_POST['heading'])) $props[$headingKey] = trim((string)$_POST['heading']);
                if (isset($_POST['sub'])) $props[array_key_exists('sub', $props) ? 'sub' : 'text'] = trim((string)$_POST['sub']);
                if (isset($_POST['cta']) && trim((string)$_POST['cta']) !== '') $props['cta'] = trim((string)$_POST['cta']);
                $blocks[$idx]['props'] = $props;
                wf_save_page(array_merge($page, ['blocks' => $blocks, 'note' => '编辑区块 #' . ($idx + 1)]));
                $msg = '区块文案已更新并留快照。';
            }
        } elseif ($act === 'move_block') {
            $slug = trim((string)($_POST['slug'] ?? ''));
            $idx = (int)($_POST['block_index'] ?? -1);
            $dir = (string)($_POST['dir'] ?? 'up');
            $page = wf_get_page($slug);
            if ($page && isset($page['blocks'][$idx])) {
                $blocks = array_values((array)$page['blocks']);
                $swap = $dir === 'down' ? $idx + 1 : $idx - 1;
                if (isset($blocks[$swap])) {
                    [$blocks[$idx], $blocks[$swap]] = [$blocks[$swap], $blocks[$idx]];
                    wf_save_page(array_merge($page, ['blocks' => $blocks, 'note' => '调整区块顺序']));
                    $msg = '区块顺序已调整并留快照。';
                }
            }
        } elseif ($act === 'delete_block') {
            $slug = trim((string)($_POST['slug'] ?? ''));
            $idx = (int)($_POST['block_index'] ?? -1);
            $page = wf_get_page($slug);
            if ($page && isset($page['blocks'][$idx])) {
                $blocks = array_values((array)$page['blocks']);
                array_splice($blocks, $idx, 1);
                wf_save_page(array_merge($page, ['blocks' => $blocks, 'note' => '删除区块 #' . ($idx + 1)]));
                $msg = '已删除该区块（可随时从右侧快照一键回滚）。';
            }
        } elseif ($act === 'toggle_status') {
            $slug = trim((string)($_POST['slug'] ?? ''));
            $page = wf_get_page($slug);
            if ($page) {
                $next = $page['status'] === 'published' ? 'draft' : 'published';
                wf_save_page(array_merge($page, ['status' => $next, 'note' => '切换状态为 ' . $next]));
                $msg = "页面 {$slug} 状态已更新为 {$next}。";
            }
        } elseif ($act === 'restore_snap') {
            $r = wf_restore_snapshot(trim((string)($_POST['slug'] ?? '')), (int)($_POST['version'] ?? 1));
            $msgType = !empty($r['ok']) ? 'success' : 'error';
            $msg = !empty($r['ok']) ? '已回滚到历史快照版本。' : ('回滚失败：' . (string)($r['error'] ?? ''));
        } else {
            $cfg = [
                'upstream' => rtrim(trim((string)($_POST['upstream'] ?? '')), '/'),
                'secret'   => trim((string)($_POST['secret'] ?? '')),
            ];
            FamilyBridge::saveConfig($PID, $cfg);
            $msg = 'WebsFlow 配置已保存。';
        }
    }

    $sub = (string)($_GET['sub'] ?? 'studio');
    if (!in_array($sub, ['studio', 'templates', 'synced', 'ab', 'config'], true)) $sub = 'studio';
    $pages = wf_list_pages(100);
    $templates = wf_templates();
    $catalog = wf_block_catalog();
    $editSlug = trim((string)($_GET['slug'] ?? ($pages[0]['slug'] ?? '')));
    $activePage = $editSlug !== '' ? wf_get_page($editSlug) : null;
    $activeAudit = $activePage ? wf_audit_page($activePage) : null;
    $activeSnaps = $activePage ? wf_list_snapshots((string)$activePage['id'], 10) : [];
    $abList = $sub === 'ab' ? ul_ab_list_experiments() : [];
    ?>
    <h1>魔块 WebsFlow · 原生落地页工场</h1>
    <p class="sub">13 套场景模板 · 44 个成品区块 · 区块级人群定向（直读 UserLoop 画像）· 版本快照一键回滚 · 单文件 HTML 导出与交付包质检。</p>
    <nav class="of-ctabs">
      <a class="of-ctab <?=$sub === 'studio' ? 'on' : ''?>" href="/plugin-admin/websflow-builder?sub=studio">三栏工场</a>
      <a class="of-ctab <?=$sub === 'templates' ? 'on' : ''?>" href="/plugin-admin/websflow-builder?sub=templates">13 套模板库</a>
      <a class="of-ctab <?=$sub === 'synced' ? 'on' : ''?>" href="/plugin-admin/websflow-builder?sub=synced">页面与转化 (<?=count($pages)?>)</a>
      <a class="of-ctab <?=$sub === 'ab' ? 'on' : ''?>" href="/plugin-admin/websflow-builder?sub=ab">A/B z 检验</a>
      <a class="of-ctab <?=$sub === 'config' ? 'on' : ''?>" href="/plugin-admin/websflow-builder?sub=config">密钥与配置</a>
    </nav>
    <?php if ($msg): ?><?=msg($msgType, $msg)?><?php endif; ?>

    <?php if ($sub === 'studio'): ?>
      <?php if (!$activePage): ?>
        <div class="card"><?=empty_state('还没有落地页工程', '先从「13 套模板库」一键实例化一个落地页，即可在三栏工场中编排 44 个成品区块、配置人群定向并导出单文件 HTML。', '浏览 13 套场景模板', '/plugin-admin/websflow-builder?sub=templates')?></div>
      <?php else: ?>
        <div style="display:grid;grid-template-columns:260px 1fr 290px;gap:14px;align-items:start">
          <div class="card">
            <h3>44 成品区块插入</h3>
            <form method="post">
              <?=csrf_field()?>
              <input type="hidden" name="wf_action" value="add_block">
              <input type="hidden" name="slug" value="<?=htmlspecialchars((string)$activePage['slug'])?>">
              <div class="field"><label>选择区块（共 <?=count($catalog)?> 个）</label>
                <select name="block_type">
                  <?php foreach ($catalog as $bk => $bm): ?>
                    <option value="<?=htmlspecialchars($bk)?>">[<?=htmlspecialchars($bm['group'])?>] <?=htmlspecialchars($bm['label'])?></option>
                  <?php endforeach; ?>
                </select>
              </div>
              <div class="field"><label>人群定向：访客</label><select name="aud_visitor"><option value="">全员可见</option><option value="new">仅新访客</option><option value="return">仅老访客</option></select></div>
              <div class="field"><label>UserLoop 阶段</label><select name="aud_stage"><option value="">不限阶段</option><option value="visitor">visitor</option><option value="signup">signup</option><option value="paying">paying</option><option value="churn_risk">churn_risk</option></select></div>
              <div class="field"><label>设备</label><select name="aud_device"><option value="">不限设备</option><option value="mobile">仅移动端</option><option value="desktop">仅桌面端</option></select></div>
              <div class="field"><label>UTM 来源</label><input name="aud_utm" placeholder="如 wechat"></div>
              <button class="btn btn-primary btn-sm" style="width:100%">+ 插入画布并留快照</button>
            </form>
          </div>
          <div class="card">
            <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:10px;flex-wrap:wrap;gap:8px">
              <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap">
                <select onchange="location.href='/plugin-admin/websflow-builder?sub=studio&slug='+encodeURIComponent(this.value)" aria-label="切换页面">
                  <?php foreach ($pages as $pg): ?>
                    <option value="<?=htmlspecialchars((string)$pg['slug'])?>" <?=$pg['slug'] === $activePage['slug'] ? 'selected' : ''?>><?=htmlspecialchars((string)$pg['title'])?> (/<?=htmlspecialchars((string)$pg['slug'])?>)</option>
                  <?php endforeach; ?>
                </select>
                <span class="muted">v<?=(int)$activePage['version']?> · <?=htmlspecialchars((string)$activePage['status'])?></span>
              </div>
              <div style="display:flex;gap:6px">
                <form method="post" style="display:inline"><?=csrf_field()?><input type="hidden" name="wf_action" value="toggle_status"><input type="hidden" name="slug" value="<?=htmlspecialchars((string)$activePage['slug'])?>"><button class="btn btn-primary btn-sm"><?=$activePage['status'] === 'published' ? '切回草稿' : '公开发布'?></button></form>
                <a class="btn btn-ghost btn-sm" target="_blank" href="/api/plugin/websflow-builder/export-html?slug=<?=urlencode((string)$activePage['slug'])?>&download=1">导出 HTML</a>
              </div>
            </div>
            <?php $blkTotal = count((array)$activePage['blocks']); foreach ((array)$activePage['blocks'] as $idx => $blk): $bp = is_array($blk['props'] ?? null) ? $blk['props'] : []; ?>
              <div style="padding:10px;border:1px solid var(--border);border-radius:10px;margin-bottom:8px">
                <div style="display:flex;justify-content:space-between;align-items:center;gap:6px;flex-wrap:wrap">
                  <span><strong>#<?=$idx + 1?> <?=htmlspecialchars((string)($blk['label'] ?? $blk['type'] ?? ''))?></strong> <code style="font-size:11px"><?=htmlspecialchars((string)($blk['type'] ?? ''))?></code></span>
                  <span style="display:flex;gap:4px">
                    <?php if ($idx > 0): ?><form method="post" style="display:inline"><?=csrf_field()?><input type="hidden" name="wf_action" value="move_block"><input type="hidden" name="slug" value="<?=htmlspecialchars((string)$activePage['slug'])?>"><input type="hidden" name="block_index" value="<?=$idx?>"><input type="hidden" name="dir" value="up"><button class="btn btn-ghost btn-sm" title="上移">↑</button></form><?php endif; ?>
                    <?php if ($idx < $blkTotal - 1): ?><form method="post" style="display:inline"><?=csrf_field()?><input type="hidden" name="wf_action" value="move_block"><input type="hidden" name="slug" value="<?=htmlspecialchars((string)$activePage['slug'])?>"><input type="hidden" name="block_index" value="<?=$idx?>"><input type="hidden" name="dir" value="down"><button class="btn btn-ghost btn-sm" title="下移">↓</button></form><?php endif; ?>
                    <form method="post" style="display:inline"><?=csrf_field()?><input type="hidden" name="wf_action" value="delete_block"><input type="hidden" name="slug" value="<?=htmlspecialchars((string)$activePage['slug'])?>"><input type="hidden" name="block_index" value="<?=$idx?>"><button class="btn btn-ghost btn-sm" title="删除">✕</button></form>
                  </span>
                </div>
                <form method="post" style="display:grid;grid-template-columns:1fr 1fr auto;gap:6px;margin-top:8px">
                  <?=csrf_field()?>
                  <input type="hidden" name="wf_action" value="edit_block">
                  <input type="hidden" name="slug" value="<?=htmlspecialchars((string)$activePage['slug'])?>">
                  <input type="hidden" name="block_index" value="<?=$idx?>">
                  <input name="heading" value="<?=htmlspecialchars((string)($bp['h1'] ?? $bp['title'] ?? ''))?>" placeholder="主标题">
                  <input name="sub" value="<?=htmlspecialchars((string)($bp['sub'] ?? $bp['text'] ?? ''))?>" placeholder="副标题/文案">
                  <button class="btn btn-ghost btn-sm">保存</button>
                </form>
                <?php if (!empty($blk['audience'])): ?><div class="muted" style="font-size:11px;margin-top:4px">定向：<?=htmlspecialchars(json_encode($blk['audience'], JSON_UNESCAPED_UNICODE) ?: '')?></div><?php endif; ?>
              </div>
            <?php endforeach; ?>
          </div>
          <div class="card">
            <h3>上线质检：<?=(int)($activeAudit['score'] ?? 0)?> 分</h3>
            <?php foreach ((array)($activeAudit['checks'] ?? []) as $chk): ?>
              <div style="font-size:12px;margin:4px 0"><?=$chk['ok'] ? '✓' : '✗'?> <?=htmlspecialchars((string)$chk['detail'])?></div>
            <?php endforeach; ?>
            <h3 style="margin-top:14px">版本快照（<?=count($activeSnaps)?>）</h3>
            <?php foreach ($activeSnaps as $sn): ?>
              <div style="display:flex;justify-content:space-between;align-items:center;font-size:12px;padding:4px 0;border-bottom:1px solid var(--border)">
                <span>v<?=(int)$sn['version']?> · <?=htmlspecialchars((string)$sn['note'])?></span>
                <form method="post" style="display:inline"><?=csrf_field()?><input type="hidden" name="wf_action" value="restore_snap"><input type="hidden" name="slug" value="<?=htmlspecialchars((string)$activePage['slug'])?>"><input type="hidden" name="version" value="<?=(int)$sn['version']?>"><button class="btn btn-ghost btn-sm">回滚</button></form>
              </div>
            <?php endforeach; ?>
          </div>
        </div>
      <?php endif; ?>
    <?php elseif ($sub === 'templates'): ?>
      <div class="card">
        <h2>13 套场景模板库（一键实例化）</h2>
        <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(240px,1fr));gap:12px;margin-top:12px">
          <?php foreach ($templates as $tpl): ?>
          <div style="border:1px solid var(--border);border-radius:12px;padding:12px">
            <strong><?=htmlspecialchars($tpl['name'])?></strong>
            <div class="muted" style="font-size:12px;margin:4px 0 8px">场景：<?=htmlspecialchars($tpl['scenario'])?> · 含 <?=count($tpl['blocks'])?> 区块</div>
            <form method="post" style="display:grid;gap:6px">
              <?=csrf_field()?>
              <input type="hidden" name="wf_action" value="create_from_tpl">
              <input type="hidden" name="template_id" value="<?=htmlspecialchars($tpl['id'])?>">
              <input name="slug" placeholder="页面 slug（如 <?=$tpl['id']?>-lp）" required>
              <input name="title" placeholder="落地页标题" value="<?=htmlspecialchars($tpl['name'])?>" required>
              <button class="btn btn-primary btn-sm">用此模板创建</button>
            </form>
          </div>
          <?php endforeach; ?>
        </div>
      </div>
    <?php elseif ($sub === 'synced'): ?>
      <div class="card">
        <h2>落地页清单与转化看板（<?=count($pages)?>）</h2>
        <?php if (!$pages): ?>
          <?=empty_state('暂无落地页', '从 13 套模板库创建一个页面，或让外部 Agent 调用 MCP websflow_create_from_template。', '前往模板库', '/plugin-admin/websflow-builder?sub=templates')?>
        <?php else: ?>
          <table>
            <thead><tr><th>Slug</th><th>标题</th><th>状态</th><th>曝光 / 转化</th><th>版本</th><th>操作</th></tr></thead>
            <tbody>
              <?php foreach ($pages as $p): $cvr = $p['views'] > 0 ? round($p['conversions'] / $p['views'] * 100, 1) : 0; ?>
              <tr>
                <td><code><?=htmlspecialchars((string)$p['slug'])?></code></td>
                <td><?=htmlspecialchars((string)$p['title'])?></td>
                <td><?=htmlspecialchars((string)$p['status'])?></td>
                <td><?=(int)$p['views']?> / <?=(int)$p['conversions']?> (<?=$cvr?>%)</td>
                <td>v<?=(int)$p['version']?></td>
                <td>
                  <a class="btn btn-ghost btn-sm" href="/plugin-admin/websflow-builder?sub=studio&slug=<?=urlencode((string)$p['slug'])?>">编辑</a>
                  <?php if ($p['status'] === 'published'): ?><a class="btn btn-ghost btn-sm" target="_blank" href="/api/plugin/websflow-builder/public?slug=<?=urlencode((string)$p['slug'])?>">公开页 ↗</a><?php endif; ?>
                </td>
              </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        <?php endif; ?>
      </div>
    <?php elseif ($sub === 'ab'): ?>
      <div class="card">
        <h2>落地页 A/B 双比例 z 检验（与 UserLoop 共享统计引擎）</h2>
        <p class="sub">直接在 <a href="/plugin-admin/userloop-engine?tab=ab">UserLoop A/B 工作台</a> 或 OpenFlow <a href="/abtests">A/B 测试</a> 创建实验，落地页转化指标自动接入双比例 z 检验。</p>
        <?php if ($abList): ?>
          <table>
            <thead><tr><th>实验</th><th>A 转化</th><th>B 转化</th><th>结论</th></tr></thead>
            <tbody>
              <?php foreach ($abList as $it): $st = $it['stats']; ?>
              <tr><td><?=htmlspecialchars((string)$it['experiment']['name'])?></td><td><?=$st['c_a']?>/<?=$st['n_a']?> (<?=$st['rate_a']?>%)</td><td><?=$st['c_b']?>/<?=$st['n_b']?> (<?=$st['rate_b']?>%)</td><td><?=htmlspecialchars((string)$st['summary'])?></td></tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        <?php endif; ?>
      </div>
    <?php else: ?>
      <div class="card">
        <h2>WebsFlow API 密钥与过渡配置</h2>
        <form method="post">
          <?=csrf_field()?>
          <input type="hidden" name="wf_action" value="save_config">
          <div class="field"><label>API / Webhook 共享密钥（Bearer / HMAC-SHA256）</label><input type="password" name="secret" value="<?=htmlspecialchars((string)($cfg['secret'] ?? ''))?>"></div>
          <div class="field"><label>可选外部上游地址（纯原生运行留空）</label><input name="upstream" value="<?=htmlspecialchars((string)($cfg['upstream'] ?? ''))?>" placeholder="留空即纯 OpenFlow 原生运行"></div>
          <button class="btn btn-primary">保存配置</button>
        </form>
      </div>
    <?php endif; ?>
    <?php
});
