<?php
declare(strict_types=1);
/**
 * 可复用 V1 组件：Agent 需求入口 → 可执行能力画布 → 底部备选功能池 → 一键保存 Flow/Loop
 *
 * 用法：
 *   require_once dirname(__DIR__) . '/includes/intent-canvas-widget.php';
 *   render_intent_canvas_widget(['scope' => 'studio', 'expanded' => true]);
 */
require_once dirname(__DIR__) . '/lib/IntentCanvas.php';

function render_intent_canvas_widget(array $opts = []): void {
    $scope = (string)($opts['scope'] ?? 'studio');
    $expanded = array_key_exists('expanded', $opts) ? (bool)$opts['expanded'] : ($scope === 'studio');
    $title = (string)($opts['title'] ?? ($scope === 'studio'
        ? '✨ 说出你的业务需求，AI 直接在下方画布编排后台能力并一键保存为 Flow'
        : '✨ Agent 快捷画布：说出你在这里想干什么，AI 帮你把后台节点排好并可直接执行'));
    $defaultIntent = (string)($opts['default_intent'] ?? '');
    $uid = 'icw_' . preg_replace('/[^a-z0-9_]/i', '', $scope);
    $quickIntents = ic_quick_intents($scope);
    $initialPlan = ic_plan_from_intent($defaultIntent, $scope);
    $allCatalog = array_values(ic_node_catalog());
    $csrf = function_exists('csrf_token') ? csrf_token() : '';
    ?>
<section class="icw-shell" id="<?=htmlspecialchars($uid)?>" data-scope="<?=htmlspecialchars($scope)?>" data-expanded="<?=$expanded ? '1' : '0'?>">
  <div class="icw-top">
    <div class="icw-head">
      <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap">
        <span class="icw-badge">Agent → Canvas</span>
        <strong style="font-size:14.5px"><?=htmlspecialchars($title)?></strong>
      </div>
      <?php if (!$expanded): ?>
      <button type="button" class="btn btn-ghost btn-sm icw-toggle-btn" data-icw-toggle>展开能力画布 ▾</button>
      <?php endif; ?>
    </div>
    <form class="icw-form" data-icw-form>
      <input type="text" class="icw-input" data-icw-input value="<?=htmlspecialchars($defaultIntent)?>" placeholder="例如：我想做一个落地页收集潜客，填完表自动发欢迎邮件并监测转化数据…">
      <button type="submit" class="btn btn-primary btn-sm" data-icw-plan-btn>✨ 编排到画布</button>
    </form>
    <div class="icw-chips">
      <?php foreach ($quickIntents as $qi): ?>
      <button type="button" class="icw-chip" data-icw-chip="<?=htmlspecialchars((string)$qi['intent'])?>"><?=htmlspecialchars((string)$qi['label'])?></button>
      <?php endforeach; ?>
    </div>
  </div>

  <div class="icw-workspace" data-icw-workspace style="<?=$expanded ? '' : 'display:none'?>">
    <div class="icw-bar">
      <div class="icw-summary" data-icw-summary><?=htmlspecialchars((string)($initialPlan['summary'] ?? ''))?></div>
      <div class="icw-save-row">
        <input type="text" class="icw-flow-name" data-icw-flow-name value="<?=htmlspecialchars((string)($initialPlan['flow_name'] ?? 'Studio Flow'))?>" placeholder="为这条 Flow 命名">
        <button type="button" class="btn btn-primary btn-sm" data-icw-save="flow">💾 保存为 Flow</button>
        <button type="button" class="btn btn-ghost btn-sm" data-icw-save="loop">🔁 升级为 Loop</button>
      </div>
    </div>

    <div class="icw-notice" data-icw-notice style="display:none"></div>

    <!-- 主画布：真实后台能力节点链 -->
    <div class="icw-canvas-wrap">
      <div class="icw-canvas-label">① 当前画布工作流（点击任意节点，在画布内完成基础配置与直接执行）</div>
      <div class="icw-track" data-icw-track></div>
    </div>

    <!-- 当前选中节点的基础操作区（原地执行 + 进传统后台精调） -->
    <div class="icw-inspector" data-icw-inspector style="display:none"></div>

    <!-- 底部备选功能池：其余后台真实能力，点 ＋ 即刻挂上画布 -->
    <div class="icw-dock">
      <div class="icw-dock-head">
        <span class="icw-canvas-label" style="margin:0">② 备选扩展能力池（按需点「＋ 加入画布」，随时拓展到其他 TIPS 环节）</span>
        <div class="icw-dock-filters" data-icw-filters>
          <button type="button" class="icw-flt on" data-area="all">全部</button>
          <button type="button" class="icw-flt" data-area="touch">触达</button>
          <button type="button" class="icw-flt" data-area="insight">洞察</button>
          <button type="button" class="icw-flt" data-area="personalize">个性化</button>
          <button type="button" class="icw-flt" data-area="sales">销售 EcoFlow</button>
        </div>
      </div>
      <div class="icw-dock-grid" data-icw-dock></div>
    </div>
  </div>
</section>

<?php if (empty($GLOBALS['__of_icw_assets_done'])): $GLOBALS['__of_icw_assets_done'] = true; ?>
<style>
.icw-shell{background:linear-gradient(145deg,color-mix(in oklch,var(--accent) 9%,var(--surface)),var(--surface));border:1px solid color-mix(in oklch,var(--accent) 28%,var(--border));border-radius:16px;padding:16px 18px;margin-bottom:16px}
.icw-head{display:flex;align-items:center;justify-content:space-between;gap:10px;flex-wrap:wrap;margin-bottom:10px}
.icw-badge{display:inline-flex;align-items:center;padding:2px 9px;border-radius:999px;font-size:11px;font-weight:800;background:var(--accent);color:var(--on-accent,#fff);letter-spacing:.03em}
.icw-form{display:flex;gap:8px;flex-wrap:wrap;margin-bottom:8px}
.icw-input{flex:1;min-width:240px;height:40px;padding:0 13px;border:1.5px solid var(--border);border-radius:10px;background:var(--surface);color:var(--fg);font-size:13.5px}
.icw-input:focus{outline:none;border-color:var(--accent)}
.icw-chips{display:flex;gap:6px;flex-wrap:wrap}
.icw-chip{border:1px solid var(--border);background:var(--surface);color:var(--fg);border-radius:999px;padding:4px 10px;font-size:12px;cursor:pointer;transition:.15s}
.icw-chip:hover{border-color:var(--accent);color:var(--accent)}
.icw-workspace{margin-top:14px;padding-top:14px;border-top:1px dashed var(--border)}
.icw-bar{display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;margin-bottom:10px}
.icw-summary{font-size:12.5px;color:var(--muted);flex:1;min-width:220px}
.icw-save-row{display:flex;gap:6px;align-items:center;flex-wrap:wrap}
.icw-flow-name{height:32px;padding:0 10px;border:1px solid var(--border);border-radius:8px;background:var(--surface);color:var(--fg);font-size:12.5px;min-width:190px}
.icw-notice{padding:10px 13px;border-radius:10px;font-size:13px;margin-bottom:12px;border:1px solid var(--border);background:var(--surface)}
.icw-notice.ok{border-color:var(--ok,#16a34a);background:color-mix(in oklch,var(--ok,#16a34a) 9%,var(--surface))}
.icw-notice.err{border-color:var(--danger,#dc2626);background:color-mix(in oklch,var(--danger,#dc2626) 9%,var(--surface))}
.icw-canvas-wrap{background:radial-gradient(circle,color-mix(in oklch,var(--border) 60%,transparent) 1px,transparent 1px) 0 0/16px 16px,var(--surface-2);border:1px solid var(--border);border-radius:13px;padding:14px;margin-bottom:12px}
.icw-canvas-label{font-size:11.5px;font-weight:700;color:var(--muted);margin-bottom:10px}
.icw-track{display:flex;align-items:stretch;gap:10px;overflow-x:auto;padding-bottom:4px}
.icw-node{min-width:210px;max-width:240px;flex:0 0 auto;border:1.5px solid var(--border);border-radius:12px;background:var(--surface);padding:12px;cursor:pointer;transition:.15s;display:flex;flex-direction:column;gap:5px;position:relative}
.icw-node:hover{border-color:var(--accent)}
.icw-node.selected{border-color:var(--accent);box-shadow:0 0 0 3px color-mix(in oklch,var(--accent) 18%,transparent)}
.icw-node.done{border-color:var(--ok,#16a34a)}
.icw-node-top{display:flex;align-items:center;justify-content:space-between;gap:6px;font-size:11px;color:var(--muted)}
.icw-node-rm{border:0;background:transparent;color:var(--muted);cursor:pointer;font-size:14px;line-height:1;padding:0 3px}
.icw-node-rm:hover{color:var(--danger,#dc2626)}
.icw-arrow{display:flex;align-items:center;color:var(--muted);font-weight:800;font-size:16px;flex:0 0 auto}
.icw-inspector{border:1px solid color-mix(in oklch,var(--accent) 30%,var(--border));border-radius:12px;background:var(--surface);padding:14px 16px;margin-bottom:14px}
.icw-insp-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:10px;margin:10px 0}
.icw-insp-field label{display:block;font-size:12px;font-weight:600;margin-bottom:4px}
.icw-insp-field input,.icw-insp-field select,.icw-insp-field textarea{width:100%;padding:7px 10px;border:1px solid var(--border);border-radius:8px;background:var(--surface-2);color:var(--fg);font-size:13px}
.icw-dock{border-top:1px solid var(--border);padding-top:12px}
.icw-dock-head{display:flex;align-items:center;justify-content:space-between;gap:10px;flex-wrap:wrap;margin-bottom:10px}
.icw-dock-filters{display:flex;gap:4px;flex-wrap:wrap}
.icw-flt{border:1px solid var(--border);background:var(--surface);color:var(--muted);border-radius:999px;padding:2px 9px;font-size:11.5px;cursor:pointer}
.icw-flt.on{background:var(--accent);color:var(--on-accent,#fff);border-color:var(--accent)}
.icw-dock-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(220px,1fr));gap:8px}
.icw-opt{display:flex;align-items:flex-start;justify-content:space-between;gap:8px;padding:10px 12px;border:1px solid var(--border);border-radius:10px;background:var(--surface);font-size:12.5px}
.icw-opt-add{border:1px solid var(--accent);background:transparent;color:var(--accent);border-radius:7px;padding:3px 8px;font-size:11.5px;font-weight:700;cursor:pointer;white-space:nowrap;flex-shrink:0}
.icw-opt-add:hover{background:var(--accent);color:var(--on-accent,#fff)}
</style>
<script>
window.__ofInitIntentCanvas = function(rootId, initData) {
  var root = document.getElementById(rootId);
  if (!root || root.dataset.icwReady) return;
  root.dataset.icwReady = '1';

  var scope = root.getAttribute('data-scope') || 'studio';
  var ws = root.querySelector('[data-icw-workspace]');
  var toggleBtn = root.querySelector('[data-icw-toggle]');
  var form = root.querySelector('[data-icw-form]');
  var input = root.querySelector('[data-icw-input]');
  var summaryEl = root.querySelector('[data-icw-summary]');
  var flowNameEl = root.querySelector('[data-icw-flow-name]');
  var noticeEl = root.querySelector('[data-icw-notice]');
  var trackEl = root.querySelector('[data-icw-track]');
  var inspEl = root.querySelector('[data-icw-inspector]');
  var dockEl = root.querySelector('[data-icw-dock]');
  var filterBar = root.querySelector('[data-icw-filters]');

  var catalogMap = {};
  (initData.catalog || []).forEach(function(n){ catalogMap[n.id] = n; });
  var state = {
    intent: initData.plan.intent || '',
    flowName: initData.plan.flow_name || 'Studio Flow',
    nodes: (initData.plan.canvas_nodes || []).map(function(n){ return n.id; }),
    selected: (initData.plan.canvas_nodes && initData.plan.canvas_nodes[0]) ? initData.plan.canvas_nodes[0].id : '',
    configs: {},
    results: {},
    filterArea: 'all'
  };

  function esc(s) {
    return String(s == null ? '' : s).replace(/[&<>"']/g, function(c){ return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]; });
  }
  function showNotice(type, html) {
    noticeEl.className = 'icw-notice ' + (type === 'ok' ? 'ok' : 'err');
    noticeEl.innerHTML = html;
    noticeEl.style.display = 'block';
  }
  function ensureExpanded() {
    if (ws.style.display === 'none') {
      ws.style.display = 'block';
      if (toggleBtn) toggleBtn.textContent = '收起能力画布 ▴';
    }
  }
  if (toggleBtn) {
    toggleBtn.addEventListener('click', function(){
      var open = ws.style.display !== 'none';
      ws.style.display = open ? 'none' : 'block';
      toggleBtn.textContent = open ? '展开能力画布 ▾' : '收起能力画布 ▴';
    });
  }

  function render() {
    // 1. 渲染画布节点链
    if (!state.nodes.length) {
      trackEl.innerHTML = '<div class="text-sm text-muted" style="padding:12px">画布为空，请从下方备选能力池点击「＋ 加入画布」或输入需求重新编排。</div>';
    } else {
      var h = '';
      state.nodes.forEach(function(nid, idx){
        var n = catalogMap[nid];
        if (!n) return;
        if (idx > 0) h += '<div class="icw-arrow">→</div>';
        var done = state.results[nid] && state.results[nid].ok;
        var sel = state.selected === nid;
        h += '<div class="icw-node' + (sel ? ' selected' : '') + (done ? ' done' : '') + '" data-icw-select="' + esc(nid) + '">'
          + '<div class="icw-node-top"><span>#' + (idx + 1) + ' · ' + esc(n.engine) + '</span>'
          + '<button type="button" class="icw-node-rm" title="从画布移除" data-icw-rm="' + esc(nid) + '">×</button></div>'
          + '<div style="font-weight:800;font-size:13.5px">' + esc(n.icon) + ' ' + esc(n.title) + '</div>'
          + '<div class="text-xs text-muted" style="flex:1">' + esc(n.summary) + '</div>'
          + '<div style="display:flex;justify-content:space-between;align-items:center;margin-top:4px;font-size:11px">'
          + '<span style="font-weight:700;color:' + (done ? 'var(--ok,#16a34a)' : 'var(--accent)') + '">' + (done ? '✅ 已完成基础动作' : '点击配置并执行') + '</span>'
          + '<a href="' + esc(n.deep_url) + '" onclick="event.stopPropagation()" style="color:var(--muted);text-decoration:none">精调 ↗</a>'
          + '</div></div>';
      });
      trackEl.innerHTML = h;
    }

    // 2. 渲染当前选中节点的画布内基础配置与直接执行面板
    var cur = catalogMap[state.selected];
    if (!cur || state.nodes.indexOf(state.selected) === -1) {
      inspEl.style.display = 'none';
    } else {
      inspEl.style.display = 'block';
      var cfg = state.configs[cur.id] || {};
      var res = state.results[cur.id] || null;
      var fHtml = '';
      (cur.fields || []).forEach(function(f){
        var val = (cfg[f.name] !== undefined) ? cfg[f.name] : (f['default'] || '');
        fHtml += '<div class="icw-insp-field"><label>' + esc(f.label) + (f.required ? ' *' : '') + '</label>';
        if (f.type === 'select') {
          fHtml += '<select data-icw-field="' + esc(f.name) + '">';
          Object.keys(f.options || {}).forEach(function(ok){
            fHtml += '<option value="' + esc(ok) + '"' + (String(val) === String(ok) ? ' selected' : '') + '>' + esc(f.options[ok]) + '</option>';
          });
          fHtml += '</select>';
        } else if (f.type === 'textarea') {
          fHtml += '<textarea rows="2" data-icw-field="' + esc(f.name) + '" placeholder="' + esc(f.placeholder || '') + '">' + esc(val) + '</textarea>';
        } else {
          fHtml += '<input type="' + esc(f.type || 'text') + '" data-icw-field="' + esc(f.name) + '" value="' + esc(val) + '" placeholder="' + esc(f.placeholder || '') + '">';
        }
        fHtml += '</div>';
      });
      var resHtml = '';
      if (res) {
        resHtml = '<div class="icw-notice ' + (res.ok ? 'ok' : 'err') + '" style="margin-top:10px;margin-bottom:0">'
          + '<div><strong>' + (res.ok ? '✅ 执行成功：' : '❌ 执行失败：') + '</strong>' + esc(res.summary || res.error || '') + '</div>'
          + (res.snippet ? '<pre style="margin:8px 0 0;padding:8px;border-radius:8px;background:var(--surface-2);font-size:11.5px;overflow:auto">' + esc(res.snippet) + '</pre>' : '')
          + (res.artifact_url ? '<div style="margin-top:8px"><a class="btn btn-ghost btn-sm" href="' + esc(res.artifact_url) + '">' + esc(res.artifact_label || '查看产物') + ' →</a></div>' : '')
          + '</div>';
      }
      inspEl.innerHTML = '<div style="display:flex;align-items:center;justify-content:space-between;gap:10px;flex-wrap:wrap">'
        + '<div><strong>' + esc(cur.icon) + ' ' + esc(cur.title) + '</strong> <span class="badge badge-gray">' + esc(cur.engine) + '</span></div>'
        + '<a class="btn btn-ghost btn-sm" href="' + esc(cur.deep_url) + '">需要进阶能力？' + esc(cur.deep_label) + ' →</a>'
        + '</div>'
        + '<div class="icw-insp-grid">' + fHtml + '</div>'
        + '<div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap">'
        + '<button type="button" class="btn btn-primary btn-sm" data-icw-exec="' + esc(cur.id) + '">▶ 在画布内直接执行此节点</button>'
        + '<span class="text-xs text-muted">执行的是真实 OpenFlow 后台能力，完成后可继续点下一个节点或保存为 Flow</span>'
        + '</div>' + resHtml;
    }

    // 3. 渲染底部备选扩展能力池
    var optHtml = '';
    (initData.catalog || []).forEach(function(n){
      if (state.nodes.indexOf(n.id) !== -1) return;
      if (state.filterArea !== 'all' && n.area !== state.filterArea) return;
      optHtml += '<div class="icw-opt">'
        + '<div><div style="font-weight:700">' + esc(n.icon) + ' ' + esc(n.title) + '</div>'
        + '<div class="text-xs text-muted">' + esc(n.engine) + ' · ' + esc(n.summary.slice(0, 34)) + '</div></div>'
        + '<button type="button" class="icw-opt-add" data-icw-add="' + esc(n.id) + '">＋ 加入画布</button>'
        + '</div>';
    });
    dockEl.innerHTML = optHtml || '<div class="text-xs text-muted">该分类下的能力已全部加入画布。</div>';
  }

  function runPlan(intentText) {
    ensureExpanded();
    state.intent = intentText;
    fetch('/api/intent-canvas.php?action=plan', {
      method: 'POST', credentials: 'include',
      headers: {'Content-Type': 'application/json'},
      body: JSON.stringify({_csrf_token: initData.csrf, intent: intentText, scope: scope})
    }).then(function(r){ return r.json(); }).then(function(d){
      if (!d.ok) { showNotice('err', esc(d.error || '编排失败')); return; }
      state.nodes = (d.canvas_nodes || []).map(function(n){ return n.id; });
      state.selected = state.nodes[0] || '';
      state.flowName = d.flow_name || 'Studio Flow';
      if (flowNameEl) flowNameEl.value = state.flowName;
      if (summaryEl) summaryEl.textContent = d.summary || '';
      noticeEl.style.display = 'none';
      render();
    }).catch(function(){ showNotice('err', '网络异常，请重试'); });
  }

  form.addEventListener('submit', function(e){
    e.preventDefault();
    runPlan(input.value.trim());
  });
  root.querySelectorAll('[data-icw-chip]').forEach(function(btn){
    btn.addEventListener('click', function(){
      var txt = btn.getAttribute('data-icw-chip') || '';
      input.value = txt;
      runPlan(txt);
    });
  });

  trackEl.addEventListener('click', function(e){
    var rm = e.target.closest('[data-icw-rm]');
    if (rm) {
      e.stopPropagation();
      var rid = rm.getAttribute('data-icw-rm');
      state.nodes = state.nodes.filter(function(x){ return x !== rid; });
      if (state.selected === rid) state.selected = state.nodes[0] || '';
      render();
      return;
    }
    var card = e.target.closest('[data-icw-select]');
    if (card) {
      state.selected = card.getAttribute('data-icw-select');
      render();
    }
  });

  inspEl.addEventListener('input', function(e){
    var el = e.target.closest('[data-icw-field]');
    if (!el || !state.selected) return;
    if (!state.configs[state.selected]) state.configs[state.selected] = {};
    state.configs[state.selected][el.getAttribute('data-icw-field')] = el.value;
  });

  inspEl.addEventListener('click', function(e){
    var ex = e.target.closest('[data-icw-exec]');
    if (!ex) return;
    var nid = ex.getAttribute('data-icw-exec');
    var params = Object.assign({}, state.configs[nid] || {});
    inspEl.querySelectorAll('[data-icw-field]').forEach(function(f){ params[f.getAttribute('data-icw-field')] = f.value; });
    state.configs[nid] = params;
    ex.disabled = true; ex.textContent = '执行中…';
    fetch('/api/intent-canvas.php?action=execute', {
      method: 'POST', credentials: 'include',
      headers: {'Content-Type': 'application/json'},
      body: JSON.stringify({_csrf_token: initData.csrf, node_id: nid, params: params})
    }).then(function(r){ return r.json(); }).then(function(d){
      state.results[nid] = d;
      render();
    }).catch(function(){
      state.results[nid] = {ok: false, error: '执行请求失败'};
      render();
    });
  });

  dockEl.addEventListener('click', function(e){
    var add = e.target.closest('[data-icw-add]');
    if (!add) return;
    var aid = add.getAttribute('data-icw-add');
    if (state.nodes.indexOf(aid) === -1) {
      state.nodes.push(aid);
      state.selected = aid;
      render();
    }
  });

  if (filterBar) {
    filterBar.addEventListener('click', function(e){
      var fb = e.target.closest('[data-area]');
      if (!fb) return;
      state.filterArea = fb.getAttribute('data-area') || 'all';
      filterBar.querySelectorAll('.icw-flt').forEach(function(b){ b.classList.toggle('on', b === fb); });
      render();
    });
  }

  root.querySelectorAll('[data-icw-save]').forEach(function(btn){
    btn.addEventListener('click', function(){
      var mode = btn.getAttribute('data-icw-save') || 'flow';
      var fname = (flowNameEl ? flowNameEl.value.trim() : '') || state.flowName;
      btn.disabled = true;
      fetch('/api/intent-canvas.php?action=save_flow', {
        method: 'POST', credentials: 'include',
        headers: {'Content-Type': 'application/json'},
        body: JSON.stringify({
          _csrf_token: initData.csrf,
          name: fname,
          intent: input.value.trim() || state.intent,
          node_ids: state.nodes,
          configs: state.configs,
          mode: mode
        })
      }).then(function(r){ return r.json(); }).then(function(d){
        btn.disabled = false;
        if (!d.ok) { showNotice('err', esc(d.error || '保存失败')); return; }
        var links = '<a class="btn btn-ghost btn-sm" href="' + esc(d.flow_url) + '">在 Flow 工作台查看 →</a> '
          + '<a class="btn btn-ghost btn-sm" href="' + esc(d.canvas_url) + '">在画布编辑器精调 →</a>'
          + (d.loop_url ? ' <a class="btn btn-ghost btn-sm" href="' + esc(d.loop_url) + '">在 Loop 工作台运行 →</a>' : '');
        showNotice('ok', '<strong>✅ 已固化保存为 ' + (mode === 'loop' ? '持续 Loop + Flow' : 'Flow') + '（' + esc(d.flow_id) + '）！</strong><div style="margin-top:8px;display:flex;gap:6px;flex-wrap:wrap">' + links + '</div>');
      }).catch(function(){ btn.disabled = false; showNotice('err', '保存请求失败'); });
    });
  });

  render();
};
</script>
<?php endif; ?>
<script>
window.__ofInitIntentCanvas(<?=json_encode($uid)?>, <?=json_encode([
    'csrf'    => $csrf,
    'catalog' => $allCatalog,
    'plan'    => $initialPlan,
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)?>);
</script>
<?php
}
