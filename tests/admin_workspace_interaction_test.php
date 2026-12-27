<?php
declare(strict_types=1);
/**
 * Phase 3 后台工作区交互回归契约测试（P3-1 ~ P3-5）
 *
 *   php tests/admin_workspace_interaction_test.php
 *
 * 覆盖：
 *   1) WebsFlow 双栏工作区、按区块保存队列、CSRF、排序不刷页、预览默认可见与 handle 拖拽；
 *   2) MFlow 看板卡片 handle / 可访问阶段菜单、失败回滚、降级 FormData _csrf_token、主题 toast；
 *   3) 插件 API 会话态 auth=admin / 会话协同写接口缺 CSRF 被拒绝，带 CSRF 或 Bearer 外部 Agent 正常。
 */

$root = dirname(__DIR__);
$tmp = sys_get_temp_dir() . '/of-admin-ws-' . bin2hex(random_bytes(4));
@mkdir($tmp . '/db', 0777, true);
@mkdir($tmp . '/plugins/mflow-geo', 0777, true);
@mkdir($tmp . '/plugins/websflow-builder', 0777, true);
file_put_contents($tmp . '/plugins.json', json_encode([
    'enabled' => ['mflow-geo' => true, 'websflow-builder' => true],
], JSON_UNESCAPED_UNICODE));

putenv('OF_DATA_DIR=' . $tmp);
putenv('OF_UPLOAD_DIR=' . $tmp . '/uploads');
$_SERVER['HTTP_HOST'] = 'localhost';
$_SERVER['REQUEST_URI'] = '/t';
$_SERVER['REQUEST_METHOD'] = 'GET';

ob_start();
require_once $root . '/admin/config.php';
ob_end_clean();

$pass = 0;
$fail = 0;
$check = static function (bool $cond, string $msg, string $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  ✓ {$msg}\n"; }
    else { $fail++; echo "  ✗ {$msg}" . ($detail !== '' ? " — {$detail}" : '') . "\n"; }
};

/** @return array{handled:bool,json:array<string,mixed>,raw:string} */
$dispatch = static function (string $plugin, string $method, string $path, array $server = [], array $post = [], array $get = []): array {
    $bakServer = $_SERVER;
    $bakPost = $_POST;
    $bakGet = $_GET;
    $_SERVER = array_merge($_SERVER, $server, ['REQUEST_METHOD' => $method]);
    $_POST = $post;
    $_GET = $get;
    $lvl = error_reporting(E_ALL & ~E_WARNING);
    ob_start();
    $handled = PluginSystem::dispatch_api_route($plugin, $method, $path);
    $raw = (string)ob_get_clean();
    error_reporting($lvl);
    $_SERVER = $bakServer;
    $_POST = $bakPost;
    $_GET = $bakGet;
    $json = json_decode($raw, true);
    return ['handled' => $handled, 'json' => is_array($json) ? $json : [], 'raw' => $raw];
};

echo "=== Phase 3 后台工作区交互契约测试 ===\n";

// ── 1. 静态结构与交互模式检查 ──
echo "\n── 1. WebsFlow 双栏工场与保存/排序交互 ──\n";
$wfSrc = (string)file_get_contents($root . '/lib/WebsFlowWorkspace.php');
$mfSrc = (string)file_get_contents($root . '/lib/MFlowWorkspace.php');
$css = (string)file_get_contents($root . '/assets/admin-ui.css');
$js = (string)file_get_contents($root . '/assets/admin-ui.js');

$check(str_contains($wfSrc, 'class="of-workspace wf-workspace"')
    && str_contains($wfSrc, 'class="of-workspace-rail"')
    && str_contains($wfSrc, 'class="of-workspace-preview wf-preview-panel"')
    && !str_contains($wfSrc, 'wf-studio-grid'),
    'WebsFlow 工场已改为左编排轨 + 右预览双栏（旧三栏 wf-studio-grid 已移除）');
$check(!preg_match('/\bvar\s+timer\b/', $wfSrc)
    && str_contains($wfSrc, 'new Map()')
    && str_contains($wfSrc, 'queues.get(form)')
    && str_contains($wfSrc, 'queueFor(form)'),
    'WebsFlow 自动保存改为按区块独立的 Map 防抖队列，不再共享 var timer');
$check(str_contains($wfSrc, "'X-CSRF-Token': csrf")
    && substr_count($wfSrc, '_csrf_token: csrf') >= 2
    && !str_contains($wfSrc, 'location.reload'),
    'WebsFlow 自动保存/排序请求显式携带 CSRF，排序成功不调用 location.reload()');
$check(str_contains($wfSrc, "persistOrder(prevOrder)")
    && str_contains($wfSrc, '(prevOrder || []).forEach')
    && str_contains($wfSrc, "setGlobal('error', '排序保存失败，已恢复原顺序')"),
    'WebsFlow 排序失败按原 DOM 顺序回滚并提示错误');
$check(str_contains($wfSrc, 'data-wf-drag-handle')
    && preg_match('/class="of-drag-handle" data-wf-drag-handle draggable="true"[^>]*aria-label=/', $wfSrc) === 1
    && preg_match('/wf-block-item[^>]*draggable/i', $wfSrc) === 0,
    'WebsFlow 区块仅 ⋮⋮ handle 可拖拽，卡片/输入区不再整体 draggable');
$check(str_contains($wfSrc, 'data-wf-preview-panel')
    && preg_match('/data-wf-preview-panel[^>]*style="[^"]*display\s*:\s*none/i', $wfSrc) === 0
    && str_contains($wfSrc, 'data-wf-preview-toggle')
    && str_contains($wfSrc, 'sandbox="allow-same-origin"')
    && !str_contains($wfSrc, 'allow-scripts'),
    'WebsFlow 预览默认可见、移动端可展开收起，iframe 保持 sandbox="allow-same-origin"');
$check(str_contains($css, '.of-workspace{display:grid')
    && str_contains($css, '.of-workspace-rail{')
    && str_contains($css, '.of-workspace-main{')
    && str_contains($css, '.of-workspace-preview{position:sticky')
    && str_contains($css, '.of-workspace-toolbar{')
    && str_contains($css, '.of-drag-handle{')
    && str_contains($css, '.of-save-status{')
    && str_contains($css, '.of-table-wrap{')
    && str_contains($css, '.of-field-row{'),
    '共享工作区样式原语已定义（of-workspace-* / of-drag-handle / of-save-status / of-table-wrap / of-field-row）');
$check(str_contains($css, '@media (max-width:1100px)')
    && str_contains($css, '.wf-workspace[data-preview-open="0"] .wf-preview-panel{display:none}'),
    '≤1100px 预览收为可展开抽屉/下方区域，不挤坏编辑区');

echo "\n── 2. MFlow 看板 / 日历 / 页签结构与交互 ──\n";
$check(str_contains($mfSrc, "fd.append('_csrf_token', csrf)")
    && !str_contains($mfSrc, "fd.append('csrf_token'"),
    'MFlow moveItem 降级 FormData 字段已改为 _csrf_token');
$check(str_contains($mfSrc, "headers: {'Content-Type': 'application/json', 'X-CSRF-Token': csrf}")
    && str_contains($mfSrc, '_csrf_token: csrf'),
    'MFlow task-move 请求同时显式携带 X-CSRF-Token 头与 _csrf_token');
$check(!preg_match('/\.mf-toast[^{}]*\{[^}]*#[0-9a-fA-F]{3,6}/', $css)
    && !str_contains($mfSrc, 'toastEl.style.background')
    && str_contains($css, '.mf-toast.ok{')
    && str_contains($css, '.mf-toast.err{'),
    '.mf-toast 使用主题 token 类 ok/err，不再硬编码十六进制颜色');
$check(str_contains($mfSrc, 'data-mf-drag-handle')
    && str_contains($mfSrc, 'aria-label="拖拽卡片：')
    && str_contains($mfSrc, 'role="button"')
    && preg_match('/<div class="mf-card"[^>]*draggable/i', $mfSrc) === 0,
    'MFlow 看板卡片仅 handle 可拖拽，handle 带 aria-label/role=button');
$check(str_contains($mfSrc, '<details class="mf-card-menu">')
    && str_contains($mfSrc, '<summary>排期 / 分类 / 操作</summary>')
    && str_contains($mfSrc, 'data-mf-stage aria-label="移动阶段：')
    && str_contains($mfSrc, 'data-mf-cat aria-label="修改分类：')
    && str_contains($mfSrc, 'data-mf-date'),
    'MFlow 卡片操作收进可 Tab 操作的 details 菜单，保留阶段 select 作为非拖拽路径');
$check(str_contains($mfSrc, 'data-mf-board-view="active"')
    && str_contains($mfSrc, 'data-mf-board-view="all"')
    && str_contains($css, '.mf-board[data-view="active"] .mf-col[data-stage="published"]')
    && str_contains($mfSrc, '5 路选题信号统一汇入池')
    && str_contains($mfSrc, '<details class="card mf-source-pool">'),
    'MFlow 看板提供全部/进行中切换、来源池折叠、横向滚动与固定列宽');
$check(str_contains($mfSrc, 'restoreCard(')
    && str_contains($mfSrc, 'setPending(')
    && str_contains($mfSrc, 'calDropItem(')
    && str_contains($mfSrc, 'data-mf-unscheduled')
    && str_contains($mfSrc, 'data-mf-pool-items'),
    'MFlow 拖拽/内联修改带 pending 状态、DOM 快照与失败回滚，未排期池作为校期拖出目标');
$check(str_contains($css, '.of-table-wrap table{min-width:560px}')
    && str_contains($js, 'data-of-copy-target')
    && str_contains($mfSrc, 'data-of-copy-target="mf-api-token"')
    && str_contains($mfSrc, 'mf-disclosure')
    && str_contains($mfSrc, 'mf-capability-grid'),
    'MFlow 其余页签接入统一表格滚动/复制按钮/折叠表单/并列能力卡');

echo "\n── 3. 插件 API CSRF 运行时校验（会话 vs Bearer） ──\n";
$token = 'phase3_csrf_' . bin2hex(random_bytes(6));
$_SESSION = [
    'admin_login' => true,
    'admin_user'  => 'boss',
    'admin_role'  => 'admin',
    'csrf_token'  => $token,
];
unset($_SERVER['HTTP_X_CSRF_TOKEN'], $_SERVER['HTTP_AUTHORIZATION']);

$wsCreate = wf_create_from_template('saas-growth', 'csrf-ws-test', 'CSRF 测试页', ['status' => 'draft']);
$wsPageBefore = wf_get_page('csrf-ws-test');
$wsBlocks = is_array($wsPageBefore['blocks'] ?? null) ? array_values($wsPageBefore['blocks']) : [];
$check(!empty($wsCreate['ok']) && count($wsBlocks) >= 2, '测试落地页创建成功（用于校验写接口 CSRF）');
$check(count($wsBlocks) >= 2, '测试落地页至少包含 2 个区块');

// 3a. 后台会话态 auth=admin 非 GET 缺 CSRF → 403 拒绝
$wsReject = $dispatch('websflow-builder', 'POST', 'reorder', [], ['slug' => 'csrf-ws-test', 'order' => [0]]);
$check($wsReject['handled'] === true
    && ($wsReject['json']['ok'] ?? null) === false
    && str_contains((string)($wsReject['json']['error'] ?? ''), 'CSRF')
    && (int)(wf_get_page('csrf-ws-test')['version'] ?? 0) === (int)($wsPageBefore['version'] ?? 0),
    'WebsFlow reorder（auth=admin）后台会话缺 CSRF 被 403 拒绝且未落盘', $wsReject['raw']);

$wsAutoReject = $dispatch('websflow-builder', 'POST', 'autosave', [], ['slug' => 'csrf-ws-test', 'block_index' => 0, 'heading' => '伪造标题']);
$check($wsAutoReject['handled'] === true
    && ($wsAutoReject['json']['ok'] ?? null) === false
    && str_contains((string)($wsAutoReject['json']['error'] ?? ''), 'CSRF'),
    'WebsFlow autosave（auth=admin）后台会话缺 CSRF 被 403 拒绝', $wsAutoReject['raw']);

// 3b. 带 X-CSRF-Token 头 / _csrf_token 表单字段则正常通过，并返回 preview
$order = range(0, count($wsBlocks) - 1);
[$order[0], $order[1]] = [$order[1], $order[0]];
$wsOk = $dispatch('websflow-builder', 'POST', 'reorder', ['HTTP_X_CSRF_TOKEN' => $token], ['slug' => 'csrf-ws-test', 'order' => $order]);
$wsAfter = wf_get_page('csrf-ws-test');
$check($wsOk['handled'] === true
    && ($wsOk['json']['ok'] ?? null) === true
    && ($wsOk['json']['data']['ok'] ?? null) === true
    && is_string($wsOk['json']['data']['preview'] ?? null)
    && strlen((string)$wsOk['json']['data']['preview']) > 200
    && (int)($wsAfter['version'] ?? 0) > (int)($wsPageBefore['version'] ?? 0)
    && (string)($wsAfter['blocks'][0]['id'] ?? '') === (string)($wsBlocks[1]['id'] ?? ''),
    'WebsFlow reorder 带有效 CSRF 头成功落盘并返回 preview，不依赖整页刷新', $wsOk['raw']);

$wsAutoOk = $dispatch('websflow-builder', 'POST', 'autosave', [], [
    '_csrf_token' => $token,
    'slug'        => 'csrf-ws-test',
    'block_index' => 0,
    'heading'     => 'Phase3 新标题',
    'sub'         => 'Phase3 新副标题',
    'cta'         => 'Phase3 CTA',
]);
$wsAfterAuto = wf_get_page('csrf-ws-test');
$savedHeading = (string)($wsAfterAuto['blocks'][0]['props']['h1'] ?? $wsAfterAuto['blocks'][0]['props']['title'] ?? '');
$check($wsAutoOk['handled'] === true
    && ($wsAutoOk['json']['ok'] ?? null) === true
    && $savedHeading === 'Phase3 新标题'
    && str_contains((string)($wsAutoOk['json']['data']['preview'] ?? ''), 'Phase3 新标题'),
    'WebsFlow autosave 带 _csrf_token 成功保存并返回最新 preview', $wsAutoOk['raw']);

// 3c. auth=none 但允许后台会话的 sync-page / MFlow task-move 同样在会话分支校验 CSRF
$syncReject = $dispatch('websflow-builder', 'POST', 'sync-page', [], [
    'slug' => 'csrf-ws-test',
    'title' => 'CSRF 同步标题',
    'note' => 'should-not-save',
]);
$check($syncReject['handled'] === true
    && ($syncReject['json']['ok'] ?? null) === false
    && str_contains((string)($syncReject['json']['error'] ?? ''), 'CSRF'),
    'WebsFlow sync-page 会话调用缺 CSRF 被拒绝', $syncReject['raw']);

$enq = mflow_enqueue_topic(['title' => 'Phase3 CSRF 看板任务', 'category' => 'growth']);
$tid = (string)($enq['topic']['id'] ?? '');
$check(!empty($enq['ok']) && $tid !== '' && (mflow_task_get($tid)['category'] ?? '') === 'growth', 'MFlow 测试任务入队成功');
$mfReject = $dispatch('mflow-geo', 'POST', 'task-move', [], ['id' => $tid, 'category' => 'ai']);
$check($mfReject['handled'] === true
    && ($mfReject['json']['ok'] ?? null) === false
    && str_contains((string)($mfReject['json']['error'] ?? ''), 'CSRF')
    && (mflow_task_get($tid)['category'] ?? '') === 'growth',
    'MFlow task-move 会话调用缺 CSRF 被拒绝且任务未被修改', $mfReject['raw']);

$mfOk = $dispatch('mflow-geo', 'POST', 'task-move', ['HTTP_X_CSRF_TOKEN' => $token], ['id' => $tid, 'category' => 'ai']);
$check($mfOk['handled'] === true
    && ($mfOk['json']['ok'] ?? null) === true
    && ($mfOk['json']['data']['ok'] ?? null) === true
    && (string)($mfOk['json']['data']['task']['category'] ?? '') === 'ai'
    && (mflow_task_get($tid)['category'] ?? '') === 'ai',
    'MFlow task-move 会话调用带有效 CSRF 头成功更新任务', $mfOk['raw']);

// 3d. 外部 Bearer Agent 不受会话 CSRF 限制（原有契约不回归）
FamilyBridge::saveConfig('mflow-geo', [
    'api_token'          => 'mf_phase3_bearer_token',
    'collaborator_roles' => ['admin', 'marketing'],
]);
$_SESSION = [];
$mfBearer = $dispatch('mflow-geo', 'POST', 'task-move', ['HTTP_AUTHORIZATION' => 'Bearer mf_phase3_bearer_token'], ['id' => $tid, 'category' => 'growth']);
$check($mfBearer['handled'] === true
    && ($mfBearer['json']['ok'] ?? null) === true
    && (string)($mfBearer['json']['data']['task']['category'] ?? '') === 'growth'
    && (mflow_task_get($tid)['category'] ?? '') === 'growth',
    '外部 Agent 凭 Bearer Token 调用 task-move 不受 CSRF 影响（保持兼容）', $mfBearer['raw']);

// ── 4. 空间布局微调（看板 / 画布 / 工作区 / 入口目录 / 模块编辑）──
echo "\n── 4. 空间布局微调（Phase 3 补丁） ──\n";
$cfgLayout = (string)file_get_contents($root . '/admin/config.php');
$hubSrc = (string)file_get_contents($root . '/admin/content-hub.php');
$lpSrc = (string)file_get_contents($root . '/admin/landing-pages.php');
$modSrc = (string)file_get_contents($root . '/admin/modules.php');
$pmSrc = (string)file_get_contents($root . '/admin/page-modules.php');
$cvSrc = (string)file_get_contents($root . '/admin/canvas.php');
$check(str_contains($cfgLayout, '--main-max:1360px')
    && str_contains($cfgLayout, 'padding:20px 24px 56px')
    && str_contains($cfgLayout, '.main p.sub.of-page-head-tagline{margin:4px 0 0'),
    '壳层加宽主内容区、收紧左右留白并修复页头副标题被旧 .sub 规则撑高');
$check(str_contains($css, '.mf-kpi-strip{display:flex')
    && str_contains($css, '.mf-board[data-view="active"]{grid-auto-columns:minmax(220px,1fr)')
    && str_contains($css, '.mf-card .mf-stage-badge{display:none}')
    && str_contains($css, '.mf-board-head .mf-source-pool{position:relative')
    && str_contains($mfSrc, 'class="of-flow-kpis mf-kpi-strip"')
    && str_contains($mfSrc, 'mf-head-compact')
    && substr_count($mfSrc, 'href="/create"') === 1
    && str_contains($mfSrc, 'class="mf-source-pop"'),
    'MFlow 看板：嵌入头去重、KPI 压成条、4 列自适应当屏、来源池并入看板头浮层');
$check(str_contains($css, '.of-workspace-preview{position:sticky;top:calc(var(--chrome-h) + 10px)')
    && str_contains($css, '.wf-workspace{grid-template-columns:minmax(300px,360px)')
    && str_contains($css, '.wf-preview-title{')
    && str_contains($wfSrc, 'class="wf-preview-title"')
    && !str_contains($wfSrc, 'wf-preview-status-row'),
    'WebsFlow 工作区：左轨收窄、预览更宽、sticky 顶距避开顶栏、预览状态并入工具条');
$check(str_contains($lpSrc, "['label' => '魔块工场'")
    && !str_contains($lpSrc, "['label' => '魔块三栏工场'")
    && str_contains($lpSrc, 'class="of-entry-split"')
    && str_contains($lpSrc, 'class="of-entry-more"')
    && str_contains($css, '.of-entry-split{display:grid'),
    '落地页站点与转化改为左右双面板入口目录，兼容工具折叠、标签文案更新');
$check(str_contains($hubSrc, '$structureGovernance')
    && str_contains($hubSrc, 'class="card of-entry-panel"')
    && str_contains($hubSrc, '展示与社区治理（')
    && str_contains($hubSrc, 'class="of-entry-grid"'),
    '内容结构入口拆成 6 个主入口 + 折叠治理入口，目录卡片更紧凑');
$check(str_contains($css, '.icw-dock-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(250px,1fr));gap:6px;max-height:248px;overflow-y:auto')
    && str_contains($js, 'icw-opt-title')
    && str_contains($js, 'icw-opt-desc')
    && str_contains($css, '.icw-shell.icw-compact{padding:8px 10px'),
    'Agent 意图画布：紧凑启动条更矮、展开后能力池限高滚动并提升信息密度');
$check(str_contains($modSrc, 'class="module-workspace"')
    && str_contains($modSrc, 'class="module-rail"')
    && str_contains($modSrc, 'module-field-grid')
    && str_contains($modSrc, 'class="module-import"')
    && str_contains($modSrc, 'href="/page-modules"')
    && str_contains($css, '.module-workspace{display:grid;grid-template-columns:252px minmax(0,1fr)')
    && str_contains($css, '.module-rail{position:sticky'),
    '模块工厂：双栏工作区 + 粘性列表轨、字段编辑更紧凑、导入折叠并互链模块库');
$check(str_contains($pmSrc, 'class="of-flow-kpis mf-kpi-strip"')
    && str_contains($pmSrc, 'class="card pm-types"')
    && str_contains($pmSrc, 'class="card pm-help"')
    && str_contains($pmSrc, "'label' => '模块工厂'"),
    '落地页模块库：统计压条、区块类型与使用说明折叠、补模块工厂互链');
$check(str_contains($cvSrc, 'class="canvas-palette"')
    && str_contains($cvSrc, 'class="canvas-palette-more"')
    && str_contains($cvSrc, 'class="canvas-ai-bar"')
    && str_contains($cvSrc, 'height:calc(100vh - 340px)')
    && str_contains($css, '.canvas-palette{display:flex'),
    '画布编辑器：节点面板只留 4 个高频 + 更多节点菜单，工具栏压紧并扩大画布区');

// 清理临时目录
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmp, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
foreach ($it as $f) { $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname()); }
@rmdir($tmp);

echo "\nPassed: {$pass}, Failed: {$fail}\n";
exit($fail > 0 ? 1 : 0);
