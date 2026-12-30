<?php
declare(strict_types=1);
/**
 * 魔块 WebsFlow · 页面与落地页工场 — 原生内嵌工作台
 *
 * 直接融合为「页面与落地页」（/landing-pages）的默认主工作台，
 * 同时兼容 /plugin-admin/websflow-builder 独立访问（复用同一渲染函数，零重复代码）。
 */

require_once __DIR__ . '/FamilyBridge.php';
require_once __DIR__ . '/WebsFlowStudio.php';

/**
 * 处理魔块 WebsFlow 工场 POST 表单动作并返回提示信息。
 *
 * @return array{msg:string,type:string,created_slug:string}
 */
function websflow_handle_post(): array {
    $PID = 'websflow-builder';
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !isset($_POST['wf_action'])) {
        return ['msg' => '', 'type' => 'success', 'created_slug' => ''];
    }
    csrf_verify();
    $act = (string)$_POST['wf_action'];
    $msg = '';
    $msgType = 'success';
    $createdSlug = '';

    if ($act === 'create_from_tpl') {
        $r = wf_create_from_template(
            (string)($_POST['template_id'] ?? 'saas-growth'),
            (string)($_POST['slug'] ?? ''),
            (string)($_POST['title'] ?? ''),
            ['status' => (string)($_POST['status'] ?? 'draft')]
        );
        $msgType = !empty($r['ok']) ? 'success' : 'error';
        if (!empty($r['ok'])) {
            $createdSlug = (string)($r['page']['slug'] ?? '');
            $msg = '已从模板创建魔块 WebsFlow 落地页：' . $createdSlug;
        } else {
            $msg = '创建失败：' . (string)($r['error'] ?? '');
        }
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
    } elseif ($act === 'save_config') {
        $cfg = [
            'upstream' => rtrim(trim((string)($_POST['upstream'] ?? '')), '/'),
            'secret'   => trim((string)($_POST['secret'] ?? '')),
        ];
        FamilyBridge::saveConfig($PID, $cfg);
        $msg = '魔块 WebsFlow 配置已保存。';
    }

    if (function_exists('admin_workspace_prg')) {
        admin_workspace_prg($msgType, $msg, $createdSlug !== '' ? ['created_slug' => $createdSlug] : []);
    }

    return ['msg' => $msg, 'type' => $msgType, 'created_slug' => $createdSlug];
}

/**
 * 渲染魔块 WebsFlow 工场的单个子视图（studio / templates / synced / ab / config）。
 *
 * @param array{
 *   base_url?:string,
 *   sub_param?:string,
 *   sub?:string,
 *   embedded?:bool,
 *   render_tabs?:bool,
 *   post_result?:array{msg:string,type:string,created_slug?:string}
 * } $opts
 */
function websflow_render_workspace(array $opts = []): void {
    $PID = 'websflow-builder';
    $baseUrl = (string)($opts['base_url'] ?? '/landing-pages');
    $subParam = (string)($opts['sub_param'] ?? 'sub');
    $embedded = (bool)($opts['embedded'] ?? true);
    $renderTabs = (bool)($opts['render_tabs'] ?? !$embedded);

    $mkUrl = static function (array $params = []) use ($baseUrl): string {
        $q = array_filter($params, static fn($v) => $v !== '' && $v !== null);
        if (!$q) return $baseUrl;
        $sep = str_contains($baseUrl, '?') ? '&' : '?';
        return $baseUrl . $sep . http_build_query($q);
    };

    $postRes = isset($opts['post_result']) && is_array($opts['post_result'])
        ? $opts['post_result']
        : websflow_handle_post();
    $msg = (string)($postRes['msg'] ?? '');
    $msgType = (string)($postRes['type'] ?? 'success');
    $createdSlug = (string)($postRes['created_slug'] ?? '');
    if ($createdSlug === '' && function_exists('flash_extra')) {
        $createdSlug = (string)flash_extra('created_slug', '');
    }

    $cfg = FamilyBridge::config($PID);
    $rawSub = $opts['sub'] ?? $_GET[$subParam] ?? null;
    if (($rawSub === null || $rawSub === '') && $subParam === 'tab') {
        // D1：canonical 为 ?tab=，历史 ?view= / ?sub= 永久作为别名兼容
        $rawSub = $_GET['view'] ?? $_GET['sub'] ?? null;
    }
    $sub = (string)($rawSub ?? 'studio');
    if (!in_array($sub, ['studio', 'templates', 'synced', 'ab', 'config'], true)) {
        $sub = 'studio';
    }
    $pages = wf_list_pages(100);
    $templates = wf_templates();
    $catalog = wf_block_catalog();
    $editSlug = trim((string)($_GET['slug'] ?? ($createdSlug !== '' ? $createdSlug : ($pages[0]['slug'] ?? ''))));
    $activePage = $editSlug !== '' ? wf_get_page($editSlug) : null;
    $activeAudit = $activePage ? wf_audit_page($activePage) : null;
    $activeSnaps = $activePage ? wf_list_snapshots((string)$activePage['id'], 10) : [];
    $activePreviewHtml = ($sub === 'studio' && $activePage) ? wf_render_page_html($activePage, [], true) : '';
    $abList = ($sub === 'ab' && function_exists('ul_ab_list_experiments')) ? ul_ab_list_experiments() : [];
    $csrfTok = function_exists('csrf_token') ? csrf_token() : '';
    $catalogGroups = [];
    foreach ($catalog as $bk => $bm) {
        $grp = (string)($bm['group'] ?? '其他');
        $catalogGroups[$grp][$bk] = $bm;
    }
    ?>
    <?php if (!$embedded): ?>
    <div class="of-flow-head" data-provider="websflow-builder">
      <div>
        <h1>魔块 WebsFlow · 原生页面与落地页工场</h1>
        <div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap;margin-top:5px">
          <span class="of-pill">13 套模板</span>
          <span class="of-pill">44 个成品区块</span>
          <span class="of-pill of-pill-ok">实时预览</span>
          <?php if (function_exists('admin_help')): ?><?=admin_help('WebsFlow 说明', '13 套场景模板 · 44 个成品区块 · 实时预览 · 区块级人群定向（直读 UserLoop 画像）· 版本快照一键回滚 · 单文件 HTML 导出与交付包质检。')?><?php endif; ?>
        </div>
      </div>
      <a class="btn btn-ghost btn-sm" href="/landing-pages">前往页面与落地页 →</a>
    </div>
    <?php endif; ?>

    <?php if ($renderTabs): ?>
    <nav class="of-flow-tabs" data-provider="websflow-builder">
      <a class="of-flow-tab <?=$sub === 'studio' ? 'on' : ''?>" href="<?=htmlspecialchars($mkUrl([$subParam => 'studio']))?>">魔块 WebsFlow 工场</a>
      <a class="of-flow-tab <?=$sub === 'templates' ? 'on' : ''?>" href="<?=htmlspecialchars($mkUrl([$subParam => 'templates']))?>">13 套模板库</a>
      <a class="of-flow-tab <?=$sub === 'synced' ? 'on' : ''?>" href="<?=htmlspecialchars($mkUrl([$subParam => 'synced']))?>">页面与转化 (<?=count($pages)?>)</a>
      <a class="of-flow-tab <?=$sub === 'ab' ? 'on' : ''?>" href="<?=htmlspecialchars($mkUrl([$subParam => 'ab']))?>">A/B z 检验</a>
      <a class="of-flow-tab <?=$sub === 'config' ? 'on' : ''?>" href="<?=htmlspecialchars($mkUrl([$subParam => 'config']))?>">密钥与配置</a>
    </nav>
    <?php endif; ?>

    <?php if ($msg): ?><?=msg($msgType, $msg)?><?php endif; ?>
    <?php if ($createdSlug !== ''): ?>
      <div style="margin:-6px 0 14px"><a class="btn btn-primary btn-sm" href="<?=htmlspecialchars($mkUrl([$subParam => 'studio', 'slug' => $createdSlug]))?>">立即进入魔块 WebsFlow 工场编辑 →</a></div>
    <?php endif; ?>

<?php if ($sub === 'studio'): ?>
      <?php if (!$activePage): ?>
        <div class="card" data-provider="websflow-builder"><?=empty_state('还没有魔块 WebsFlow 落地页工程', '先从「13 套模板库」一键实例化一个落地页，即可在工场中编排 44 个成品区块、实时预览、配置人群定向并导出单文件 HTML。', '浏览 13 套场景模板', $mkUrl([$subParam => 'templates']), '用模板创建一个投放落地页并挂上留资表单')?></div>
      <?php else: ?>
        <?php
          $pageSlug = (string)$activePage['slug'];
          $studioUrl = $mkUrl([$subParam => 'studio', 'slug' => $pageSlug]);
          $blocks = array_values((array)($activePage['blocks'] ?? []));
          $blockTotal = count($blocks);
          $firstIdx = $blockTotal > 0 ? 0 : -1;
        ?>
        <div class="of-workspace wf-workspace" data-wf-workspace data-slug="<?=htmlspecialchars($pageSlug)?>" data-csrf="<?=htmlspecialchars($csrfTok)?>" data-preview-open="0" data-provider="websflow-builder">
          <div class="of-workspace-rail">
            <div class="card wf-rail-card">
              <div class="of-workspace-toolbar wf-page-toolbar">
                <label class="icw-sr" for="wf-page-switch">切换页面</label>
                <select id="wf-page-switch" data-wf-page-switch aria-label="切换页面">
                  <?php foreach ($pages as $pg): $pgHref = $mkUrl([$subParam => 'studio', 'slug' => (string)$pg['slug']]); ?>
                    <option value="<?=htmlspecialchars((string)$pg['slug'])?>" data-href="<?=htmlspecialchars($pgHref)?>" <?=$pg['slug'] === $activePage['slug'] ? 'selected' : ''?>><?=htmlspecialchars((string)$pg['title'])?> (/<?=htmlspecialchars((string)$pg['slug'])?>)</option>
                  <?php endforeach; ?>
                </select>
                <span class="of-pill">v<?=(int)$activePage['version']?></span>
                <span class="of-pill<?=$activePage['status'] === 'published' ? ' of-pill-ok' : ''?>"><?=htmlspecialchars((string)$activePage['status'])?></span>
                <button type="button" class="btn btn-ghost btn-sm wf-mobile-only" data-wf-preview-toggle aria-expanded="false" aria-controls="wf-preview-panel">预览</button>
              </div>
              <div class="of-workspace-toolbar wf-rail-actions">
                <button type="button" class="btn btn-primary btn-sm" data-wf-toggle-add aria-expanded="false" aria-controls="wf-add-panel">＋ 添加区块</button>
                <span class="of-save-status" data-wf-save-status data-state="saved" role="status" aria-live="polite">已保存</span>
                <span class="wf-rail-spacer"></span>
                <form method="post" action="<?=htmlspecialchars($studioUrl)?>" style="margin:0"><?=csrf_field()?><input type="hidden" name="wf_action" value="toggle_status"><input type="hidden" name="slug" value="<?=htmlspecialchars($pageSlug)?>"><button class="btn btn-ghost btn-sm"><?=$activePage['status'] === 'published' ? '切回草稿' : '公开发布'?></button></form>
                <a class="btn btn-ghost btn-sm" target="_blank" href="/api/plugin/websflow-builder/export-html?slug=<?=urlencode($pageSlug)?>&download=1">导出 HTML</a>
              </div>
              <div id="wf-add-panel" class="wf-add-panel" hidden>
                <form method="post" action="<?=htmlspecialchars($studioUrl)?>" data-wf-add-form>
                  <?=csrf_field()?>
                  <input type="hidden" name="wf_action" value="add_block">
                  <input type="hidden" name="slug" value="<?=htmlspecialchars($pageSlug)?>">
                  <div class="of-field-row">
                    <div class="field"><label for="wf-block-type">选择区块（共 <?=count($catalog)?> 个）</label>
                      <select id="wf-block-type" name="block_type">
                        <?php foreach ($catalogGroups as $grp => $items): ?>
                          <optgroup label="<?=htmlspecialchars((string)$grp)?>">
                            <?php foreach ($items as $bk => $bm): ?>
                              <option value="<?=htmlspecialchars((string)$bk)?>"><?=htmlspecialchars((string)$bm['label'])?></option>
                            <?php endforeach; ?>
                          </optgroup>
                        <?php endforeach; ?>
                      </select>
                    </div>
                    <div class="wf-add-actions"><button class="btn btn-primary btn-sm">+ 插入画布并留快照</button></div>
                  </div>
                  <details class="wf-advanced">
                    <summary>高级定向（可选）</summary>
                    <div class="of-field-row">
                      <div class="field"><label>访客</label><select name="aud_visitor"><option value="">全员可见</option><option value="new">仅新访客</option><option value="return">仅老访客</option></select></div>
                      <div class="field"><label>UserLoop 阶段</label><select name="aud_stage"><option value="">不限阶段</option><option value="visitor">visitor</option><option value="signup">signup</option><option value="paying">paying</option><option value="churn_risk">churn_risk</option></select></div>
                      <div class="field"><label>设备</label><select name="aud_device"><option value="">不限设备</option><option value="mobile">仅移动端</option><option value="desktop">仅桌面端</option></select></div>
                      <div class="field"><label>UTM 来源</label><input name="aud_utm" placeholder="如 wechat"></div>
                    </div>
                  </details>
                </form>
              </div>
            </div>

            <div class="card wf-blocks-card">
              <div class="of-workspace-toolbar">
                <strong>区块（<span data-wf-block-total><?=$blockTotal?></span>）</strong>
                <span class="text-sm text-muted">拖动 ⋮⋮ 排序 · 点击标题行展开编辑</span>
              </div>
              <div id="wf-block-list" class="wf-block-list" data-slug="<?=htmlspecialchars($pageSlug)?>">
                <?php if ($blockTotal === 0): ?>
                  <div class="wf-empty">还没有区块，点击「＋ 添加区块」开始编排。</div>
                <?php endif; ?>
                <?php foreach ($blocks as $idx => $blk): $bp = is_array($blk['props'] ?? null) ? $blk['props'] : []; $bLabel = (string)($blk['label'] ?? $blk['type'] ?? ''); $isOpen = $idx === $firstIdx; ?>
                <div class="wf-block-item" data-block-index="<?=$idx?>" data-block-id="<?=htmlspecialchars((string)($blk['id'] ?? ('blk_' . $idx)))?>">
                  <div class="wf-block-summary">
                    <span class="of-drag-handle" data-wf-drag-handle draggable="true" tabindex="0" role="button" aria-label="拖拽排序区块 #<?=$idx + 1?> <?=htmlspecialchars($bLabel)?>" title="拖拽排序">⋮⋮</span>
                    <button type="button" class="wf-block-toggle" data-wf-block-toggle aria-expanded="<?=$isOpen ? 'true' : 'false'?>" aria-controls="wf-block-edit-<?=$idx?>">
                      <span class="wf-block-title"><span data-wf-block-num>#<?=$idx + 1?></span> <?=htmlspecialchars($bLabel)?> <code><?=htmlspecialchars((string)($blk['type'] ?? ''))?></code></span>
                      <span class="wf-block-peek"><?=htmlspecialchars((string)($bp['h1'] ?? $bp['title'] ?? $bp['sub'] ?? $bp['text'] ?? ''))?></span>
                    </button>
                    <span class="wf-block-actions">
                      <?php if ($idx > 0): ?>
                      <form method="post" action="<?=htmlspecialchars($studioUrl)?>" data-wf-move="up"><?=csrf_field()?><input type="hidden" name="wf_action" value="move_block"><input type="hidden" name="slug" value="<?=htmlspecialchars($pageSlug)?>"><input type="hidden" name="block_index" value="<?=$idx?>"><input type="hidden" name="dir" value="up"><button class="btn btn-ghost btn-sm" title="上移" aria-label="上移区块 #<?=$idx + 1?>">↑</button></form>
                      <?php endif; ?>
                      <?php if ($idx < $blockTotal - 1): ?>
                      <form method="post" action="<?=htmlspecialchars($studioUrl)?>" data-wf-move="down"><?=csrf_field()?><input type="hidden" name="wf_action" value="move_block"><input type="hidden" name="slug" value="<?=htmlspecialchars($pageSlug)?>"><input type="hidden" name="block_index" value="<?=$idx?>"><input type="hidden" name="dir" value="down"><button class="btn btn-ghost btn-sm" title="下移" aria-label="下移区块 #<?=$idx + 1?>">↓</button></form>
                      <?php endif; ?>
                      <form method="post" action="<?=htmlspecialchars($studioUrl)?>" data-wf-confirm="确认删除该区块？"><?=csrf_field()?><input type="hidden" name="wf_action" value="delete_block"><input type="hidden" name="slug" value="<?=htmlspecialchars($pageSlug)?>"><input type="hidden" name="block_index" value="<?=$idx?>"><button class="btn btn-ghost btn-sm" title="删除" aria-label="删除区块 #<?=$idx + 1?>">✕</button></form>
                    </span>
                  </div>
                  <form method="post" action="<?=htmlspecialchars($studioUrl)?>" class="wf-block-edit" id="wf-block-edit-<?=$idx?>" data-wf-block-form data-autosave-idx="<?=$idx?>" data-block-id="<?=htmlspecialchars((string)($blk['id'] ?? ('blk_' . $idx)))?>"<?=$isOpen ? '' : ' hidden'?>>
                    <?=csrf_field()?>
                    <input type="hidden" name="wf_action" value="edit_block">
                    <input type="hidden" name="slug" value="<?=htmlspecialchars($pageSlug)?>">
                    <input type="hidden" name="block_index" value="<?=$idx?>">
                    <div class="field"><label for="wf-b<?=$idx?>-heading">主标题</label><input id="wf-b<?=$idx?>-heading" name="heading" value="<?=htmlspecialchars((string)($bp['h1'] ?? $bp['title'] ?? ''))?>" placeholder="主标题"></div>
                    <div class="field"><label for="wf-b<?=$idx?>-sub">副标题 / 文案</label><input id="wf-b<?=$idx?>-sub" name="sub" value="<?=htmlspecialchars((string)($bp['sub'] ?? $bp['text'] ?? ''))?>" placeholder="副标题 / 文案"></div>
                    <div class="field"><label for="wf-b<?=$idx?>-cta">CTA 按钮文案</label><input id="wf-b<?=$idx?>-cta" name="cta" value="<?=htmlspecialchars((string)($bp['cta'] ?? ''))?>" placeholder="CTA 按钮文案"></div>
                    <?php if (!empty($blk['audience'])): ?><div class="wf-block-audience" title="区块级人群定向">定向：<?=htmlspecialchars(json_encode($blk['audience'], JSON_UNESCAPED_UNICODE) ?: '')?></div><?php endif; ?>
                    <div class="wf-block-edit-actions">
                      <span class="of-save-status" data-wf-block-status data-state="saved" role="status" aria-live="polite">已保存</span>
                      <button type="submit" class="btn btn-primary btn-sm" data-wf-save-btn>保存</button>
                    </div>
                  </form>
                </div>
                <?php endforeach; ?>
              </div>
            </div>
          </div>

          <div class="of-workspace-preview wf-preview-panel" id="wf-preview-panel" data-wf-preview-panel>
            <div class="card wf-preview-card">
              <div class="of-workspace-toolbar wf-preview-toolbar">
                <div class="wf-preview-title">
                  <strong>实时预览 <span class="text-sm text-muted">（草稿可见）</span></strong>
                  <span class="of-save-status" data-wf-preview-status data-state="saved" role="status" aria-live="polite">预览已更新</span>
                </div>
                <div class="wf-preview-controls">
                  <button type="button" class="btn btn-ghost btn-sm on" data-wf-device="desktop" aria-pressed="true">桌面</button>
                  <button type="button" class="btn btn-ghost btn-sm" data-wf-device="mobile" aria-pressed="false">手机</button>
                  <button type="button" class="btn btn-ghost btn-sm" data-wf-preview-fullscreen aria-pressed="false">全屏</button>
                  <button type="button" class="btn btn-ghost btn-sm" data-wf-preview-refresh>刷新</button>
                </div>
              </div>
              <div class="wf-preview-stage" data-wf-preview-stage>
                <iframe id="wf-preview-frame" data-wf-preview-frame title="魔块 WebsFlow 实时预览" sandbox="allow-same-origin" srcdoc="<?=htmlspecialchars($activePreviewHtml, ENT_QUOTES)?>"></iframe>
              </div>
            </div>
          </div>
        </div>

        <div class="wf-meta-grid">
          <div class="card">
            <h3>上线质检：<?=(int)($activeAudit['score'] ?? 0)?> 分</h3>
            <div class="wf-audit-list">
              <?php foreach ((array)($activeAudit['checks'] ?? []) as $chk): ?>
              <div class="wf-audit-item <?=!empty($chk['ok']) ? 'ok' : 'err'?>"><?=!empty($chk['ok']) ? '✓' : '✗'?> <?=htmlspecialchars((string)$chk['detail'])?></div>
              <?php endforeach; ?>
            </div>
          </div>
          <div class="card">
            <h3>版本快照（<?=count($activeSnaps)?>）</h3>
            <?php foreach ($activeSnaps as $sn): ?>
              <div class="wf-snap-row">
                <span>v<?=(int)$sn['version']?> · <?=htmlspecialchars((string)$sn['note'])?></span>
                <form method="post" action="<?=htmlspecialchars($studioUrl)?>" style="display:inline"><?=csrf_field()?><input type="hidden" name="wf_action" value="restore_snap"><input type="hidden" name="slug" value="<?=htmlspecialchars($pageSlug)?>"><input type="hidden" name="version" value="<?=(int)$sn['version']?>"><button class="btn btn-ghost btn-sm">回滚</button></form>
              </div>
            <?php endforeach; ?>
          </div>
        </div>

        <script>
        (function(){
          var root = document.querySelector('[data-wf-workspace]');
          if (!root) return;
          var list = document.getElementById('wf-block-list');
          var slug = root.getAttribute('data-slug') || (list ? list.getAttribute('data-slug') : '') || '';
          var csrf = root.getAttribute('data-csrf') || '';
          var statusEl = root.querySelector('[data-wf-save-status]');
          var previewStatus = root.querySelector('[data-wf-preview-status]');
          var previewStage = root.querySelector('[data-wf-preview-stage]');
          var previewFrame = root.querySelector('[data-wf-preview-frame]');
          var previewCard = root.querySelector('.wf-preview-card');
          var queues = new Map();
          var ordering = false;
          var dragged = null;
          var originOrder = null;

          function setStatus(el, state, text) {
            if (!el) return;
            el.setAttribute('data-state', state || 'saved');
            el.textContent = text || '';
          }
          function setGlobal(state, text) { setStatus(statusEl, state, text); }
          function setPreviewStatus(state, text) { setStatus(previewStatus, state, text); }
          function updatePreview(html) {
            if (!previewFrame || !html) return;
            previewFrame.srcdoc = html;
            setPreviewStatus('saved', '预览已更新');
          }
          function jsonHeaders() {
            return {'Content-Type': 'application/json', 'X-CSRF-Token': csrf};
          }
          function unwrap(d) {
            if (d && typeof d === 'object' && d.data && typeof d.data === 'object' && !Array.isArray(d.data)) return d.data;
            return d || {};
          }
          function items() {
            if (!list) return [];
            return Array.prototype.slice.call(list.children).filter(function(el) {
              return el.classList && el.classList.contains('wf-block-item');
            });
          }
          function formPayload(form) {
            var fd = new FormData(form);
            return {
              slug: slug,
              block_index: parseInt(form.getAttribute('data-autosave-idx') || '0', 10),
              heading: fd.get('heading') || '',
              sub: fd.get('sub') || '',
              cta: fd.get('cta') || '',
              _csrf_token: csrf
            };
          }
          function blockStatus(form, state, text) {
            setStatus(form.querySelector('[data-wf-block-status]'), state, text);
          }
          function queueFor(form) {
            var q = queues.get(form);
            if (!q) {
              q = {timer: null, dirty: false, saving: false};
              queues.set(form, q);
            }
            return q;
          }
          function sendSave(form, opts) {
            opts = opts || {};
            var q = queueFor(form);
            if (q.saving) return;
            if (!q.dirty && !opts.force) return;
            q.dirty = false;
            q.saving = true;
            if (q.timer) { clearTimeout(q.timer); q.timer = null; }
            var payload = formPayload(form);
            blockStatus(form, 'saving', '保存中…');
            setGlobal('saving', '保存中…');
            var fetchOpts = {
              method: 'POST',
              credentials: 'include',
              headers: jsonHeaders(),
              body: JSON.stringify(payload)
            };
            if (opts.keepalive) fetchOpts.keepalive = true;
            fetch('/api/plugin/websflow-builder/autosave', fetchOpts)
              .then(function(r) {
                return r.json().then(function(d) {
                  var inner = unwrap(d);
                  return {ok: r.ok && d && d.ok !== false && inner.ok !== false, data: inner};
                });
              })
              .then(function(res) {
                q.saving = false;
                if (res.ok) {
                  if (q.dirty) { sendSave(form); return; }
                  blockStatus(form, 'saved', '已保存');
                  setGlobal('saved', '全部已保存');
                  if (res.data.preview) updatePreview(res.data.preview);
                } else {
                  q.dirty = true;
                  blockStatus(form, 'error', '保存失败');
                  setGlobal('error', '保存失败，请重试');
                  setPreviewStatus('error', '预览未更新（保留旧预览）');
                }
              })
              .catch(function() {
                q.saving = false;
                q.dirty = true;
                blockStatus(form, 'error', '保存失败');
                setGlobal('error', '保存失败，请重试');
                setPreviewStatus('error', '预览未更新（保留旧预览）');
              });
          }
          function enqueueSave(form, immediate, opts) {
            var q = queueFor(form);
            q.dirty = true;
            blockStatus(form, 'pending', '未保存');
            setGlobal('pending', '有未保存更改');
            if (q.timer) { clearTimeout(q.timer); q.timer = null; }
            if (immediate) { sendSave(form, opts); return; }
            q.timer = setTimeout(function() {
              q.timer = null;
              sendSave(form);
            }, 800);
          }
          function flushAll(keepalive) {
            queues.forEach(function(q, form) {
              if (q.dirty) sendSave(form, {keepalive: !!keepalive});
            });
          }
          function syncPeek(form) {
            var item = form.closest('.wf-block-item');
            var peek = item && item.querySelector('.wf-block-peek');
            var heading = form.querySelector('[name="heading"]');
            if (peek && heading) peek.textContent = heading.value;
          }
          function renumber() {
            items().forEach(function(item, idx) {
              item.setAttribute('data-block-index', String(idx));
              var num = item.querySelector('[data-wf-block-num]');
              if (num) num.textContent = '#' + (idx + 1);
              item.querySelectorAll('input[name="block_index"]').forEach(function(inp) { inp.value = String(idx); });
              item.querySelectorAll('[data-autosave-idx]').forEach(function(f) { f.setAttribute('data-autosave-idx', String(idx)); });
              item.querySelectorAll('[data-wf-block-form]').forEach(function(f) { f.id = 'wf-block-edit-' + idx; });
              item.querySelectorAll('[data-wf-block-toggle]').forEach(function(b) { b.setAttribute('aria-controls', 'wf-block-edit-' + idx); });
            });
          }
          function persistOrder(prevOrder) {
            if (!list || ordering) return;
            ordering = true;
            var order = items().map(function(n) { return parseInt(n.getAttribute('data-block-index') || '0', 10); });
            var focused = document.activeElement;
            setGlobal('saving', '保存排序中…');
            setPreviewStatus('saving', '排序保存中…');
            fetch('/api/plugin/websflow-builder/reorder', {
              method: 'POST',
              credentials: 'include',
              headers: jsonHeaders(),
              body: JSON.stringify({slug: slug, order: order, _csrf_token: csrf})
            }).then(function(r) {
              return r.json().then(function(d) {
                var inner = unwrap(d);
                return {ok: r.ok && d && d.ok !== false && inner.ok !== false, data: inner};
              });
            }).then(function(res) {
              ordering = false;
              if (res.ok) {
                renumber();
                setGlobal('saved', '排序已保存');
                if (res.data.preview) updatePreview(res.data.preview);
              } else {
                (prevOrder || []).forEach(function(it) { if (it) list.appendChild(it); });
                setGlobal('error', '排序保存失败，已恢复原顺序');
                setPreviewStatus('error', '预览未更新（保留旧预览）');
              }
              if (focused && focused.focus) { try { focused.focus(); } catch (err) {} }
            }).catch(function() {
              ordering = false;
              (prevOrder || []).forEach(function(it) { if (it) list.appendChild(it); });
              setGlobal('error', '排序保存失败，已恢复原顺序');
              setPreviewStatus('error', '预览未更新（保留旧预览）');
            });
          }
          function finishDrag(cancelled) {
            if (!dragged) return;
            var item = dragged;
            var orig = originOrder || [];
            dragged = null;
            originOrder = null;
            item.classList.remove('is-dragging');
            if (ordering) return;
            var now = items();
            var changed = now.length !== orig.length || now.some(function(n, i) { return n !== orig[i]; });
            if (cancelled || !changed) {
              if (changed) orig.forEach(function(n) { if (n && list) list.appendChild(n); });
              return;
            }
            persistOrder(orig);
          }
          function setFullscreen(on) {
            if (previewCard) previewCard.classList.toggle('is-fullscreen', on);
            var b = root.querySelector('[data-wf-preview-fullscreen]');
            if (b) {
              b.setAttribute('aria-pressed', on ? 'true' : 'false');
              b.textContent = on ? '退出全屏' : '全屏';
            }
          }
          function refreshPreview() {
            setPreviewStatus('saving', '刷新中…');
            fetch('/api/plugin/websflow-builder/preview?slug=' + encodeURIComponent(slug), {
              credentials: 'include',
              headers: {'X-CSRF-Token': csrf}
            }).then(function(r) {
              return r.json().then(function(d) { return {r: r, inner: unwrap(d)}; });
            }).then(function(res) {
              if (res.r.ok && res.inner && res.inner.preview) updatePreview(res.inner.preview);
              else setPreviewStatus('error', '刷新失败（保留旧预览）');
            }).catch(function() {
              setPreviewStatus('error', '刷新失败（保留旧预览）');
            });
          }

          if (list) {
            list.addEventListener('input', function(e) {
              var form = e.target.closest ? e.target.closest('[data-wf-block-form]') : null;
              if (!form) return;
              syncPeek(form);
              enqueueSave(form, false);
            });
            list.addEventListener('focusout', function(e) {
              var form = e.target.closest ? e.target.closest('[data-wf-block-form]') : null;
              if (!form) return;
              var q = queues.get(form);
              if (q && q.dirty) sendSave(form);
            });
            list.addEventListener('change', function(e) {
              var form = e.target.closest ? e.target.closest('[data-wf-block-form]') : null;
              if (!form) return;
              var q = queues.get(form);
              if (q && q.dirty) sendSave(form);
            });
            list.addEventListener('submit', function(e) {
              var form = e.target;
              if (!form) return;
              if (form.matches && form.matches('[data-wf-block-form]')) {
                e.preventDefault();
                var q = queueFor(form);
                q.dirty = true;
                blockStatus(form, 'pending', '未保存');
                sendSave(form, {force: true});
                return;
              }
              var confirmMsg = form.getAttribute('data-wf-confirm');
              if (confirmMsg && !window.confirm(confirmMsg)) {
                e.preventDefault();
                return;
              }
              if (form.hasAttribute('data-wf-move')) {
                e.preventDefault();
                if (ordering) return;
                var item = form.closest('.wf-block-item');
                if (!item) return;
                var dir = form.getAttribute('data-wf-move');
                var orig = items();
                if (dir === 'up' && item.previousElementSibling) {
                  list.insertBefore(item, item.previousElementSibling);
                } else if (dir === 'down' && item.nextElementSibling) {
                  list.insertBefore(item.nextElementSibling, item);
                }
                persistOrder(orig);
              }
            });
            list.addEventListener('dragstart', function(e) {
              var handle = e.target.closest ? e.target.closest('.of-drag-handle[data-wf-drag-handle]') : null;
              if (!handle) return;
              var item = handle.closest('.wf-block-item');
              if (!item || ordering) { e.preventDefault(); return; }
              dragged = item;
              originOrder = items();
              item.classList.add('is-dragging');
              if (e.dataTransfer) {
                e.dataTransfer.effectAllowed = 'move';
                try { e.dataTransfer.setData('text/plain', item.getAttribute('data-block-index') || ''); } catch (err) {}
              }
            });
            list.addEventListener('dragover', function(e) {
              if (!dragged) return;
              e.preventDefault();
              var target = e.target.closest ? e.target.closest('.wf-block-item') : null;
              if (!target || target === dragged) return;
              var rect = target.getBoundingClientRect();
              var after = (e.clientY - rect.top) > rect.height / 2;
              list.insertBefore(dragged, after ? target.nextSibling : target);
            });
            list.addEventListener('drop', function(e) {
              if (!dragged) return;
              e.preventDefault();
              finishDrag(false);
            });
            list.addEventListener('dragend', function() {
              if (!dragged) return;
              finishDrag(true);
            });
          }

          root.addEventListener('click', function(e) {
            var toggleAdd = e.target.closest ? e.target.closest('[data-wf-toggle-add]') : null;
            if (toggleAdd) {
              var addPanel = document.getElementById('wf-add-panel');
              if (addPanel) {
                var openAdd = addPanel.hidden;
                addPanel.hidden = !openAdd;
                toggleAdd.setAttribute('aria-expanded', openAdd ? 'true' : 'false');
              }
              return;
            }
            var blockToggle = e.target.closest ? e.target.closest('[data-wf-block-toggle]') : null;
            if (blockToggle) {
              var panelId = blockToggle.getAttribute('aria-controls') || '';
              var panel = document.getElementById(panelId);
              if (!panel) return;
              var willOpen = panel.hidden;
              if (list) {
                list.querySelectorAll('[data-wf-block-form]').forEach(function(p) { p.hidden = true; });
                list.querySelectorAll('[data-wf-block-toggle]').forEach(function(b) { b.setAttribute('aria-expanded', 'false'); });
              }
              if (willOpen) {
                panel.hidden = false;
                blockToggle.setAttribute('aria-expanded', 'true');
              }
              return;
            }
            var deviceBtn = e.target.closest ? e.target.closest('[data-wf-device]') : null;
            if (deviceBtn) {
              var isMobile = deviceBtn.getAttribute('data-wf-device') === 'mobile';
              if (previewStage) previewStage.classList.toggle('wf-device-mobile', isMobile);
              root.querySelectorAll('[data-wf-device]').forEach(function(b) {
                var on = b === deviceBtn;
                b.classList.toggle('on', on);
                b.setAttribute('aria-pressed', on ? 'true' : 'false');
              });
              return;
            }
            var fsBtn = e.target.closest ? e.target.closest('[data-wf-preview-fullscreen]') : null;
            if (fsBtn) {
              setFullscreen(!(previewCard && previewCard.classList.contains('is-fullscreen')));
              return;
            }
            var refreshBtn = e.target.closest ? e.target.closest('[data-wf-preview-refresh]') : null;
            if (refreshBtn) { refreshPreview(); return; }
            var previewToggle = e.target.closest ? e.target.closest('[data-wf-preview-toggle]') : null;
            if (previewToggle) {
              var openPreview = root.getAttribute('data-preview-open') !== '1';
              root.setAttribute('data-preview-open', openPreview ? '1' : '0');
              previewToggle.setAttribute('aria-expanded', openPreview ? 'true' : 'false');
              if (openPreview && previewCard && previewCard.scrollIntoView) {
                try { previewCard.scrollIntoView({block: 'nearest'}); } catch (err) {}
              }
              return;
            }
          });

          var pageSwitch = root.querySelector('[data-wf-page-switch]');
          if (pageSwitch) {
            pageSwitch.addEventListener('change', function() {
              var opt = pageSwitch.options[pageSwitch.selectedIndex];
              var href = opt && opt.getAttribute('data-href');
              if (href) location.href = href;
            });
          }
          document.addEventListener('keydown', function(e) {
            if (e.key === 'Escape' && previewCard && previewCard.classList.contains('is-fullscreen')) {
              setFullscreen(false);
            }
          });
          window.addEventListener('pagehide', function() { flushAll(true); });
        })();
        </script>
      <?php endif; ?>
    <?php elseif ($sub === 'templates'): ?>
      <div class="card" data-provider="websflow-builder">
        <h2>13 套场景模板库（一键实例化）</h2>
        <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(240px,1fr));gap:12px;margin-top:12px">
          <?php foreach ($templates as $tpl): ?>
          <div style="border:1px solid var(--border);border-radius:12px;padding:12px">
            <strong><?=htmlspecialchars($tpl['name'])?></strong>
            <div class="muted" style="font-size:12px;margin:4px 0 8px">场景：<?=htmlspecialchars($tpl['scenario'])?> · 含 <?=count($tpl['blocks'])?> 区块</div>
            <form method="post" action="<?=htmlspecialchars($mkUrl([$subParam => 'templates']))?>" style="display:grid;gap:6px">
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
      <div class="card" data-provider="websflow-builder">
        <h2>落地页清单与转化看板（<?=count($pages)?>）</h2>
        <?php if (!$pages): ?>
          <?=empty_state('暂无落地页', '从 13 套模板库创建一个页面，或让外部 Agent 调用 MCP websflow_create_from_template。', '前往模板库', $mkUrl([$subParam => 'templates']), '用模板创建一个投放落地页并挂上留资表单')?>
        <?php else: ?>
          <div class="of-flow-table-wrap"><table>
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
                  <?=function_exists('admin_drawer_trigger') ? admin_drawer_trigger('landing_page', (string)$p['slug']) : ''?>
                  <a class="btn btn-ghost btn-sm" href="<?=htmlspecialchars($mkUrl([$subParam => 'studio', 'slug' => (string)$p['slug']]))?>">编辑</a>
                  <?php if ($p['status'] === 'published'): ?><a class="btn btn-ghost btn-sm" target="_blank" href="/api/plugin/websflow-builder/public?slug=<?=urlencode((string)$p['slug'])?>">公开页 ↗</a><?php endif; ?>
                </td>
              </tr>
              <?php endforeach; ?>
            </tbody>
          </table></div>
        <?php endif; ?>
      </div>
    <?php elseif ($sub === 'ab'): ?>
      <div class="card" data-provider="websflow-builder">
        <h2>魔块 WebsFlow · 落地页 A/B 双比例 z 检验（与触级 UserLoop 共享统计引擎）</h2>
        <p class="sub"><?php if (has_any_perm(['abtests', 'analytics', 'settings'])): ?>直接在 <a href="/abtests">A/B 测试</a> 创建实验，<?php else: ?>在拥有 A/B 测试权限后可在 A/B 测试中创建实验，<?php endif; ?>落地页转化指标自动接入双比例 z 检验。</p>
        <?php if ($abList): ?>
          <div class="of-flow-table-wrap"><table>
            <thead><tr><th>实验</th><th>A 转化</th><th>B 转化</th><th>结论</th></tr></thead>
            <tbody>
              <?php foreach ($abList as $it): $st = $it['stats']; ?>
              <tr><td><?=htmlspecialchars((string)$it['experiment']['name'])?></td><td><?=$st['c_a']?>/<?=$st['n_a']?> (<?=$st['rate_a']?>%)</td><td><?=$st['c_b']?>/<?=$st['n_b']?> (<?=$st['rate_b']?>%)</td><td><?=htmlspecialchars((string)$st['summary'])?></td></tr>
              <?php endforeach; ?>
            </tbody>
          </table></div>
        <?php endif; ?>
      </div>
    <?php else: ?>
      <div class="card" data-provider="websflow-builder">
        <h2>魔块 WebsFlow · API 密钥与过渡配置</h2>
        <form method="post" action="<?=htmlspecialchars($mkUrl([$subParam => 'config']))?>">
          <?=csrf_field()?>
          <input type="hidden" name="wf_action" value="save_config">
          <div class="field"><label>API / Webhook 共享密钥（Bearer / HMAC-SHA256）</label><input type="password" name="secret" value="<?=htmlspecialchars((string)($cfg['secret'] ?? ''))?>"></div>
          <div class="field"><label>可选外部上游地址（纯原生运行留空）</label><input name="upstream" value="<?=htmlspecialchars((string)($cfg['upstream'] ?? ''))?>" placeholder="留空即纯 OpenFlow 原生运行"></div>
          <button class="btn btn-primary">保存配置</button>
        </form>
      </div>
    <?php endif; ?>
    <?php
}
