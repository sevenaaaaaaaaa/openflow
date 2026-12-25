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

    $cfg = FamilyBridge::config($PID);
    $sub = (string)($opts['sub'] ?? $_GET[$subParam] ?? 'studio');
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
    ?>
    <?php if (!$embedded): ?>
    <div class="of-flow-head" data-provider="websflow-builder">
      <div>
        <h1>魔块 WebsFlow · 原生页面与落地页工场</h1>
        <p class="sub">13 套场景模板 · 44 个成品区块 · 实时预览 · 区块级人群定向（直读 UserLoop 画像）· 版本快照一键回滚 · 单文件 HTML 导出与交付包质检。</p>
      </div>
      <a class="btn btn-ghost btn-sm" href="/landing-pages">前往页面与落地页 →</a>
    </div>
    <?php endif; ?>

    <?php if ($renderTabs): ?>
    <nav class="of-flow-tabs" data-provider="websflow-builder">
      <a class="of-flow-tab <?=$sub === 'studio' ? 'on' : ''?>" href="<?=htmlspecialchars($mkUrl([$subParam => 'studio']))?>">魔块 WebsFlow 三栏工场</a>
      <a class="of-flow-tab <?=$sub === 'templates' ? 'on' : ''?>" href="<?=htmlspecialchars($mkUrl([$subParam => 'templates']))?>">13 套模板库</a>
      <a class="of-flow-tab <?=$sub === 'synced' ? 'on' : ''?>" href="<?=htmlspecialchars($mkUrl([$subParam => 'synced']))?>">页面与转化 (<?=count($pages)?>)</a>
      <a class="of-flow-tab <?=$sub === 'ab' ? 'on' : ''?>" href="<?=htmlspecialchars($mkUrl([$subParam => 'ab']))?>">A/B z 检验</a>
      <a class="of-flow-tab <?=$sub === 'config' ? 'on' : ''?>" href="<?=htmlspecialchars($mkUrl([$subParam => 'config']))?>">密钥与配置</a>
    </nav>
    <?php endif; ?>

    <?php if ($msg): ?>
      <?=msg($msgType, $msg)?>
      <?php if ($createdSlug !== ''): ?>
        <div style="margin:-6px 0 14px"><a class="btn btn-primary btn-sm" href="<?=htmlspecialchars($mkUrl([$subParam => 'studio', 'slug' => $createdSlug]))?>">立即进入魔块 WebsFlow 三栏工场编辑 →</a></div>
      <?php endif; ?>
    <?php endif; ?>

    <?php if ($sub === 'studio'): ?>
      <?php if (!$activePage): ?>
        <div class="card" data-provider="websflow-builder"><?=empty_state('还没有魔块 WebsFlow 落地页工程', '先从「13 套模板库」一键实例化一个落地页，即可在三栏工场中编排 44 个成品区块、实时预览、配置人群定向并导出单文件 HTML。', '浏览 13 套场景模板', $mkUrl([$subParam => 'templates']))?></div>
      <?php else: ?>
        <div class="wf-studio-grid" data-provider="websflow-builder">
          <div class="card">
            <h3>44 成品区块插入</h3>
            <form method="post" action="<?=htmlspecialchars($mkUrl([$subParam => 'studio', 'slug' => (string)$activePage['slug']]))?>">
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
                <select onchange="location.href=<?=htmlspecialchars(json_encode($mkUrl([$subParam => 'studio']) . (str_contains($mkUrl([$subParam => 'studio']), '?') ? '&slug=' : '?slug=')) ?: '""', ENT_QUOTES)?>+encodeURIComponent(this.value)" aria-label="切换页面">
                  <?php foreach ($pages as $pg): ?>
                    <option value="<?=htmlspecialchars((string)$pg['slug'])?>" <?=$pg['slug'] === $activePage['slug'] ? 'selected' : ''?>><?=htmlspecialchars((string)$pg['title'])?> (/<?=htmlspecialchars((string)$pg['slug'])?>)</option>
                  <?php endforeach; ?>
                </select>
                <span class="muted">v<?=(int)$activePage['version']?> · <?=htmlspecialchars((string)$activePage['status'])?></span>
              </div>
              <div style="display:flex;gap:6px;flex-wrap:wrap">
                <button type="button" class="btn btn-ghost btn-sm" onclick="var p=document.getElementById('wf-live-preview');if(p){p.style.display=p.style.display==='none'?'block':'none';}">👁 实时预览</button>
                <form method="post" action="<?=htmlspecialchars($mkUrl([$subParam => 'studio', 'slug' => (string)$activePage['slug']]))?>" style="display:inline"><?=csrf_field()?><input type="hidden" name="wf_action" value="toggle_status"><input type="hidden" name="slug" value="<?=htmlspecialchars((string)$activePage['slug'])?>"><button class="btn btn-primary btn-sm"><?=$activePage['status'] === 'published' ? '切回草稿' : '公开发布'?></button></form>
                <a class="btn btn-ghost btn-sm" target="_blank" href="/api/plugin/websflow-builder/export-html?slug=<?=urlencode((string)$activePage['slug'])?>&download=1">导出 HTML</a>
              </div>
            </div>
            <div id="wf-live-preview" style="display:none;margin-bottom:12px;border:1px solid var(--border);border-radius:12px;overflow:hidden;background:var(--surface-strong)">
              <div style="display:flex;justify-content:space-between;align-items:center;padding:8px 12px;border-bottom:1px solid var(--border);font-size:12px">
                <strong>魔块 WebsFlow 实时预览（草稿可见）</strong>
                <span style="display:flex;gap:6px">
                  <button type="button" class="btn btn-ghost btn-sm" onclick="var f=document.getElementById('wf-preview-frame');if(f)f.style.width='100%';">桌面</button>
                  <button type="button" class="btn btn-ghost btn-sm" onclick="var f=document.getElementById('wf-preview-frame');if(f)f.style.width='390px';">手机</button>
                </span>
              </div>
              <div style="display:flex;justify-content:center;background:var(--hover);padding:8px">
                <iframe id="wf-preview-frame" title="魔块 WebsFlow 预览" sandbox="allow-same-origin" style="width:100%;height:460px;border:1px solid var(--border);border-radius:8px;background:#fff;transition:width .2s" srcdoc="<?=htmlspecialchars($activePreviewHtml, ENT_QUOTES)?>"></iframe>
              </div>
            </div>
            <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:8px;font-size:12px;color:var(--text-3)">
              <span>💡 拖动区块卡片可自由排序；修改标题/副标题/CTA 后 800ms 自动保存并刷新预览</span>
              <span id="wf-autosave-status" class="mono">自动保存就绪</span>
            </div>
            <div id="wf-block-list" data-slug="<?=htmlspecialchars((string)$activePage['slug'])?>">
            <?php $blkTotal = count((array)$activePage['blocks']); foreach ((array)$activePage['blocks'] as $idx => $blk): $bp = is_array($blk['props'] ?? null) ? $blk['props'] : []; ?>
              <div class="wf-block-item" draggable="true" data-block-index="<?=$idx?>" style="cursor:grab">
                <div style="display:flex;justify-content:space-between;align-items:center;gap:6px;flex-wrap:wrap">
                  <span><span style="opacity:.5;margin-right:4px">⋮⋮</span><strong>#<?=$idx + 1?> <?=htmlspecialchars((string)($blk['label'] ?? $blk['type'] ?? ''))?></strong> <code style="font-size:11px"><?=htmlspecialchars((string)($blk['type'] ?? ''))?></code></span>
                  <span style="display:flex;gap:4px">
                    <?php if ($idx > 0): ?><form method="post" action="<?=htmlspecialchars($mkUrl([$subParam => 'studio', 'slug' => (string)$activePage['slug']]))?>" style="display:inline"><?=csrf_field()?><input type="hidden" name="wf_action" value="move_block"><input type="hidden" name="slug" value="<?=htmlspecialchars((string)$activePage['slug'])?>"><input type="hidden" name="block_index" value="<?=$idx?>"><input type="hidden" name="dir" value="up"><button class="btn btn-ghost btn-sm" title="上移">↑</button></form><?php endif; ?>
                    <?php if ($idx < $blkTotal - 1): ?><form method="post" action="<?=htmlspecialchars($mkUrl([$subParam => 'studio', 'slug' => (string)$activePage['slug']]))?>" style="display:inline"><?=csrf_field()?><input type="hidden" name="wf_action" value="move_block"><input type="hidden" name="slug" value="<?=htmlspecialchars((string)$activePage['slug'])?>"><input type="hidden" name="block_index" value="<?=$idx?>"><input type="hidden" name="dir" value="down"><button class="btn btn-ghost btn-sm" title="下移">↓</button></form><?php endif; ?>
                    <form method="post" action="<?=htmlspecialchars($mkUrl([$subParam => 'studio', 'slug' => (string)$activePage['slug']]))?>" style="display:inline"><?=csrf_field()?><input type="hidden" name="wf_action" value="delete_block"><input type="hidden" name="slug" value="<?=htmlspecialchars((string)$activePage['slug'])?>"><input type="hidden" name="block_index" value="<?=$idx?>"><button class="btn btn-ghost btn-sm" title="删除">✕</button></form>
                  </span>
                </div>
                <form method="post" action="<?=htmlspecialchars($mkUrl([$subParam => 'studio', 'slug' => (string)$activePage['slug']]))?>" class="wf-block-edit" data-autosave-idx="<?=$idx?>">
                  <?=csrf_field()?>
                  <input type="hidden" name="wf_action" value="edit_block">
                  <input type="hidden" name="slug" value="<?=htmlspecialchars((string)$activePage['slug'])?>">
                  <input type="hidden" name="block_index" value="<?=$idx?>">
                  <input name="heading" value="<?=htmlspecialchars((string)($bp['h1'] ?? $bp['title'] ?? ''))?>" placeholder="主标题">
                  <input name="sub" value="<?=htmlspecialchars((string)($bp['sub'] ?? $bp['text'] ?? ''))?>" placeholder="副标题/文案">
                  <input name="cta" value="<?=htmlspecialchars((string)($bp['cta'] ?? ''))?>" placeholder="CTA 按钮文案">
                  <button class="btn btn-ghost btn-sm">保存</button>
                </form>
                <?php if (!empty($blk['audience'])): ?><div class="muted" style="font-size:11px;margin-top:4px">定向：<?=htmlspecialchars(json_encode($blk['audience'], JSON_UNESCAPED_UNICODE) ?: '')?></div><?php endif; ?>
              </div>
            <?php endforeach; ?>
            </div>
            <script>
            (function(){
              var list=document.getElementById('wf-block-list');if(!list)return;
              var slug=list.dataset.slug||'';var statusEl=document.getElementById('wf-autosave-status');
              var dragged=null;
              list.addEventListener('dragstart',function(e){var it=e.target.closest('.wf-block-item');if(!it)return;dragged=it;it.style.opacity='.45';});
              list.addEventListener('dragend',function(){if(dragged)dragged.style.opacity='';dragged=null;});
              list.addEventListener('dragover',function(e){
                e.preventDefault();var it=e.target.closest('.wf-block-item');if(!it||!dragged||it===dragged)return;
                var rect=it.getBoundingClientRect();
                list.insertBefore(dragged,(e.clientY-rect.top>rect.height/2)?it.nextSibling:it);
              });
              list.addEventListener('drop',function(e){
                e.preventDefault();
                var order=Array.from(list.querySelectorAll('.wf-block-item')).map(function(n){return parseInt(n.dataset.blockIndex||'0',10);});
                if(statusEl)statusEl.textContent='保存排序中…';
                fetch('/api/plugin/websflow-builder/reorder',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({slug:slug,order:order})})
                  .then(function(r){return r.json();}).then(function(res){
                    if(res&&res.ok){if(statusEl)statusEl.textContent='排序已保存';location.reload();}
                  }).catch(function(){if(statusEl)statusEl.textContent='排序保存失败';});
              });
              var timer=null;
              list.addEventListener('input',function(e){
                var form=e.target.closest('.wf-block-edit');if(!form)return;
                if(statusEl)statusEl.textContent='编辑中…';
                clearTimeout(timer);
                timer=setTimeout(function(){
                  var fd=new FormData(form);
                  fetch('/api/plugin/websflow-builder/autosave',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({
                    slug:slug,block_index:parseInt(form.dataset.autosaveIdx||'0',10),
                    heading:fd.get('heading')||'',sub:fd.get('sub')||'',cta:fd.get('cta')||''
                  })}).then(function(r){return r.json();}).then(function(res){
                    if(res&&res.ok){
                      if(statusEl)statusEl.textContent='已自动保存 '+new Date().toTimeString().slice(0,8);
                      var fr=document.getElementById('wf-preview-frame');if(fr&&res.preview)fr.srcdoc=res.preview;
                    }
                  }).catch(function(){if(statusEl)statusEl.textContent='自动保存失败';});
                },800);
              });
            })();
            </script>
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
                <form method="post" action="<?=htmlspecialchars($mkUrl([$subParam => 'studio', 'slug' => (string)$activePage['slug']]))?>" style="display:inline"><?=csrf_field()?><input type="hidden" name="wf_action" value="restore_snap"><input type="hidden" name="slug" value="<?=htmlspecialchars((string)$activePage['slug'])?>"><input type="hidden" name="version" value="<?=(int)$sn['version']?>"><button class="btn btn-ghost btn-sm">回滚</button></form>
              </div>
            <?php endforeach; ?>
          </div>
        </div>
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
          <?=empty_state('暂无落地页', '从 13 套模板库创建一个页面，或让外部 Agent 调用 MCP websflow_create_from_template。', '前往模板库', $mkUrl([$subParam => 'templates']))?>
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
        <p class="sub">直接在 <a href="/abtests">A/B 测试</a> 创建实验，落地页转化指标自动接入双比例 z 检验。</p>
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
