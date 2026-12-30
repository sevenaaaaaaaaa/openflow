<?php
/**
 * 模块工厂 —— 可视化定义新模块（模块化页面生态的核心）
 *
 * 像 Elementor/Gutenberg 那样：后台定义一个模块，声明它的字段（schema）与样式，
 * 就能像内置块一样拖进落地页、到处复用，无需程序员写 PHP。
 *
 * - 字段类型：文本/富文本/图片/链接/颜色/数字/下拉/开关/重复列表/表单嵌入/引用模块
 * - 样式：背景/圆角/对齐/内边距（走 CSS 变量）
 * - 代码模式：高级开发者直接写 custom_html，用 {{字段}} 占位符映射
 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/../lib/BlockSchema.php';
require_login();
require_any_perm(['pages', 'content-hub', 'settings'], 'pages');

$msg = ''; $err = '';
$types = blockschema_field_types();
$mods  = blockschema_all();
$curKey = preg_replace('/[^a-z0-9_-]/', '', (string)($_GET['key'] ?? ''));
$edit = $curKey ? blockschema_get($curKey) : null;

// 导出模块 schema（JSON）
if (isset($_GET['export']) && $edit) {
    header('Content-Type: application/json; charset=utf-8');
    header('Content-Disposition: attachment; filename="module-' . $edit['key'] . '.json"');
    echo json_encode(['key' => $edit['key'], 'name' => $edit['name'], 'category' => $edit['category'] ?? 'other',
        'subcategory' => $edit['subcategory'] ?? '', 'status' => $edit['status'], 'style' => $edit['style'],
        'variants' => $edit['variants'] ?? [], 'custom_html' => $edit['custom_html'] ?? '', 'fields' => $edit['fields']], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $act = $_POST['action'] ?? '';
    if ($act === 'save') {
        $fields = [];
        foreach ((array)($_POST['f_key'] ?? []) as $i => $k) {
            if (trim((string)$k) === '') continue;
            $type = (string)($_POST['f_type'][$i] ?? 'text');
            $f = ['key' => trim((string)$k), 'label' => $_POST['f_label'][$i] ?? $k, 'type' => $type,
                  'required' => !empty($_POST['f_req'][$i]), 'placeholder' => $_POST['f_ph'][$i] ?? ''];
            if ($type === 'select') {
                $opts = trim((string)($_POST['f_opts'][$i] ?? ''));
                $f['options'] = $opts === '' ? [] : array_values(array_filter(array_map('trim', explode(',', $opts))));
            }
            if ($type === 'repeat') {
                $sub = [];
                foreach ((array)($_POST['f_sub_key'][$i] ?? []) as $j => $sk) {
                    if (trim((string)$sk) === '') continue;
                    $sub[] = ['key' => trim((string)$sk), 'label' => $_POST['f_sub_label'][$i][$j] ?? $sk,
                              'type' => $_POST['f_sub_type'][$i][$j] ?? 'text'];
                }
                $f['children'] = $sub;
            }
            $fields[] = $f;
        }
        $style = [
            'bg'      => trim((string)($_POST['st_bg'] ?? '')),
            'radius'  => trim((string)($_POST['st_radius'] ?? '')),
            'align'   => in_array($_POST['st_align'] ?? '', ['left','center','right'], true) ? $_POST['st_align'] : '',
            'padding' => trim((string)($_POST['st_padding'] ?? '')),
        ];
        $mod = ['key' => trim((string)($_POST['key'] ?? '')), 'name' => trim((string)($_POST['name'] ?? '')),
                'status' => ($_POST['status'] ?? 'active') === 'active' ? 'active' : 'draft',
                'category' => (string)($_POST['category'] ?? 'other'),
                'subcategory' => trim((string)($_POST['subcategory'] ?? '')),
                'fields' => $fields, 'style' => $style,
                'variants' => json_decode((string)($_POST['variants_json'] ?? '[]'), true) ?: [],
                'custom_html' => (string)($_POST['custom_html'] ?? ''),
                'updated_at' => date('c')];
        $r = blockschema_save($mod);
        if ($r['ok']) {
            audit('保存模块 ' . $mod['key'], 'module');
            header('Location: /modules?key=' . urlencode($r['schema']['key']) . '&ok=1');
            exit;
        }
        $err = implode('；', $r['errors']);
    } elseif ($act === 'clone') {
        $srcKey = preg_replace('/[^a-z0-9_-]/', '', (string)($_POST['key'] ?? ''));
        $src = $srcKey ? blockschema_get($srcKey) : null;
        if ($src) {
            $newKey = $srcKey . '_copy' . substr(bin2hex(random_bytes(2)), 0, 3);
            $clone = $src; $clone['key'] = $newKey; $clone['name'] = ($src['name'] ?? $newKey) . ' 副本'; $clone['id'] = '';
            blockschema_save($clone);
            audit('克隆模块 ' . $srcKey . ' → ' . $newKey, 'module');
            header('Location: /modules?key=' . urlencode($newKey) . '&ok=1');
            exit;
        }
        $err = '克隆失败：模块不存在';
    } elseif ($act === 'import') {
        $raw = (string)($_POST['import_json'] ?? '');
        $data = json_decode($raw, true);
        if (is_array($data) && isset($data['key'])) {
            $r = blockschema_save($data);
            if ($r['ok']) { header('Location: /modules?key=' . urlencode($r['schema']['key']) . '&ok=1'); exit; }
            $err = implode('；', $r['errors']);
        } else { $err = '导入失败：需要单个模块 schema 的 JSON（含 key）'; }
    } elseif ($act === 'delete') {
        blockschema_delete((string)($_POST['key'] ?? ''));
        audit('删除模块 ' . ($_POST['key'] ?? ''), 'module');
        header('Location: /modules?deleted=1');
        exit;
    }
}

$mods = blockschema_all();
$fieldTypeLabels = array_map(fn($x) => $x['label'], $types);
admin_header('模块工厂');
?>
<div class="module-workspace">
  <div class="module-workspace-head">
    <h1 style="margin:0 0 3px">🧩 模块工厂</h1>
    <p class="v-sub" style="margin:0 0 10px">定义自己的页面模块（像内置块一样用）。写字段、定样式，无需写代码。</p>
    <?php if ($err): ?><div class="card" style="padding:9px 12px;margin-bottom:10px;color:var(--danger);border-left:3px solid var(--danger)"><?=htmlspecialchars($err)?></div><?php endif; ?>
    <?php if (isset($_GET['ok'])): ?><div class="card" style="padding:9px 12px;margin-bottom:10px;color:var(--ok);border-left:3px solid var(--ok)">模块已保存。</div><?php endif; ?>
    <?php if (isset($_GET['deleted'])): ?><div class="card" style="padding:9px 12px;margin-bottom:10px;color:var(--muted);border-left:3px solid var(--muted)">模块已删除。</div><?php endif; ?>
  </div>

  <!-- 左：模块列表 -->
  <aside class="module-rail">
    <div class="card" style="padding:10px">
      <div class="module-rail-head">
        <strong>模块（<?=count($mods)?>）</strong>
        <a href="/modules?key=new" class="btn btn-primary btn-sm">＋ 新建</a>
      </div>
      <div class="module-rail-list">
        <?php if (!$mods): ?><div class="text-sm text-muted">还没有模块，点右上角新建一个。</div><?php endif; ?>
        <?php foreach ($mods as $m): $active = ($m['key'] === $curKey); ?>
        <a href="/modules?key=<?=urlencode($m['key'])?>" class="module-rail-item<?=$active?' on':''?>">
          <span><strong><?=htmlspecialchars($m['name'])?></strong><small><?=htmlspecialchars($m['key'])?> · <?=count($m['fields'])?> 字段</small></span>
          <?php if ($m['custom_html']): ?><span class="st st-faint" title="代码模式">code</span><?php endif; ?>
        </a>
        <?php endforeach; ?>
      </div>
      <details class="module-import" data-no-guard>
        <summary>导入模块 JSON</summary>
        <form method="post">
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="import">
          <textarea class="inp" name="import_json" rows="2" placeholder='粘贴模块 JSON 导入（含 "key"）' style="font-family:var(--font-mono);font-size:11px"></textarea>
          <button type="submit" class="btn btn-ghost btn-sm">导入</button>
        </form>
      </details>
    </div>
    <p class="module-rail-tip">建好的模块会出现在「落地页构建器」的区块下拉里，和内置块一样可拖进页面、可复用。 · <a href="/page-modules">落地页模块库 →</a></p>
  </aside>

  <!-- 右：编辑当前模块 -->
  <div class="module-editor">
    <?php if ($curKey === 'new' || $edit): $m = $edit ?: ['key'=>'','name'=>'','status'=>'active','fields'=>[],'style'=>[],'custom_html'=>'']; ?>
    <form method="post" id="module-save-form">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="save">
      <div class="card">
        <h2><?=$edit?'编辑模块':'新建模块'?></h2>
        <div class="field-row">
          <div class="field"><label>模块名</label><input class="inp" type="text" name="name" value="<?=htmlspecialchars($m['name'])?>" required placeholder="如：学员评价"></div>
          <div class="field"><label>模块 key（唯一标识，英文）</label><input class="inp" type="text" name="key" value="<?=htmlspecialchars($m['key'])?>" placeholder="testimonial" <?=$edit?'disabled':''?>></div>
        </div>
        <div class="field-row" style="grid-template-columns:repeat(3,minmax(0,1fr))">
          <div class="field"><label>状态</label>
            <select class="inp" name="status"><option value="active" <?=($m['status']??'active')==='active'?'selected':''?>>启用</option><option value="draft" <?=($m['status']??'')==='draft'?'selected':''?>>停用</option></select>
          </div>
          <div class="field"><label>分类</label>
            <select class="inp" name="category"><?php foreach (blockschema_categories() as $ck => $cl): ?><option value="<?=$ck?>" <?=($m['category']??'other')===$ck?'selected':''?>><?=htmlspecialchars($cl)?></option><?php endforeach; ?></select>
          </div>
          <div class="field"><label>子分类 <span class="hint">· 可选，如「课程页」</span></label><input class="inp" type="text" name="subcategory" value="<?=htmlspecialchars($m['subcategory'] ?? '')?>" placeholder="可选"></div>
        </div>
        <div class="field" style="margin-bottom:0"><label>样式变体 <span class="hint">· JSON：[{"id":"dark","name":"深色","style":{"bg":"#111","align":"center"}}]</span></label><textarea class="inp" name="variants_json" rows="2" style="font-family:var(--font-mono);font-size:12px" placeholder='[{"id":"dark","name":"深色","style":{"bg":"#111827","radius":"16"}}]'><?=htmlspecialchars(json_encode($m['variants'] ?? [], JSON_UNESCAPED_UNICODE))?></textarea></div>
        <?php if (!empty($_GET['ok'])): ?><div class="text-sm text-muted" style="margin-top:8px">修改 key 请删掉重建（已建模块被页面引用，改 key 会失联）。</div><?php endif; ?>
      </div>

      <div class="card">
        <h2>字段定义</h2>
        <div id="fieldsList" class="module-fields-list">
          <?php foreach (($m['fields'] ?? []) as $i => $f): ?>
          <div class="module-field-row fld-row">
            <div class="module-field-grid">
              <input type="text" name="f_key[]" value="<?=htmlspecialchars($f['key'])?>" placeholder="字段 key">
              <input type="text" name="f_label[]" value="<?=htmlspecialchars($f['label']??'')?>" placeholder="字段标签">
              <select name="f_type[]" class="f-type">
                <?php foreach ($fieldTypeLabels as $tk=>$tl): ?><option value="<?=$tk?>" <?=($f['type']??'text')===$tk?'selected':''?>><?=htmlspecialchars($tl)?></option><?php endforeach; ?>
              </select>
              <label><input type="checkbox" name="f_req[]" value="1" <?=!empty($f['required'])?'checked':''?>>必填</label>
            </div>
            <div class="module-field-grid-2">
              <input type="text" name="f_ph[]" value="<?=htmlspecialchars($f['placeholder']??'')?>" placeholder="占位提示">
              <input type="text" name="f_opts[]" value="<?=htmlspecialchars(implode(',', $f['options']??[]))?>" placeholder="下拉选项(逗号分隔)" class="f-opts">
            </div>
            <div class="f-repeat module-repeat">
              <div class="text-xs text-muted" style="margin-bottom:4px">列表子字段（每条含这些）：</div>
              <?php foreach (($f['children'] ?? []) as $j => $sub): ?>
              <div class="module-field-grid-4 srow">
                <input type="text" name="f_sub_key[<?=$i?>][]" value="<?=htmlspecialchars($sub['key']??'')?>" placeholder="子字段 key">
                <input type="text" name="f_sub_label[<?=$i?>][]" value="<?=htmlspecialchars($sub['label']??'')?>" placeholder="子字段名">
                <select name="f_sub_type[<?=$i?>][]">
                  <?php foreach ($fieldTypeLabels as $tk=>$tl): ?><option value="<?=$tk?>" <?=($sub['type']??'text')===$tk?'selected':''?>><?=htmlspecialchars($tl)?></option><?php endforeach; ?>
                </select>
                <button type="button" class="btn btn-ghost btn-sm" onclick="this.closest('.srow').remove()">✕</button>
              </div>
              <?php endforeach; ?>
              <button type="button" class="btn btn-ghost btn-sm" onclick="addSubField(this)">+ 子字段</button>
            </div>
            <div style="display:flex;justify-content:flex-end;margin-top:6px"><button type="button" class="btn btn-ghost btn-sm" onclick="this.closest('.fld-row').remove()">移除字段</button></div>
          </div>
          <?php endforeach; ?>
        </div>
        <button type="button" class="btn btn-ghost btn-sm" style="margin-top:8px" onclick="addField()">+ 添加字段</button>
      </div>

      <div class="card">
        <h2>样式与代码模式</h2>
        <div class="field-row" style="grid-template-columns:repeat(auto-fit,minmax(120px,1fr))">
          <div class="field"><label>背景色</label><input class="inp" type="text" name="st_bg" value="<?=htmlspecialchars($m['style']['bg']??'')?>" placeholder="#f4f3e9"></div>
          <div class="field"><label>圆角(px)</label><input class="inp" type="text" name="st_radius" value="<?=htmlspecialchars($m['style']['radius']??'')?>" placeholder="16"></div>
          <div class="field"><label>对齐</label><select class="inp" name="st_align"><option value="">默认</option><option value="left" <?=($m['style']['align']??'')==='left'?'selected':''?>>左</option><option value="center" <?=($m['style']['align']??'')==='center'?'selected':''?>>中</option><option value="right" <?=($m['style']['align']??'')==='right'?'selected':''?>>右</option></select></div>
          <div class="field"><label>内边距(px)</label><input class="inp" type="text" name="st_padding" value="<?=htmlspecialchars($m['style']['padding']??'')?>" placeholder="24"></div>
        </div>
        <div class="field" style="margin-bottom:0">
          <label>自定义 HTML 模板（可选） <span class="hint">· 用 <code>{{字段key}}</code> 映射值；<code>{{#items}}…{{/items}}</code> 循环；留空 = 自动渲染</span></label>
          <textarea class="inp" name="custom_html" rows="3" placeholder="如：<div class=&quot;hd&quot;>{{title}}</div><div class=&quot;bd&quot;>{{body}}</div>" style="font-family:var(--font-mono);font-size:12px"><?=htmlspecialchars($m['custom_html']??'')?></textarea>
        </div>
      </div>
    </form>
    <div class="module-editor-actions">
      <button type="submit" form="module-save-form" class="btn btn-primary">保存模块</button>
      <?php if ($edit): ?>
      <form method="post" data-no-guard style="margin:0">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="clone">
        <input type="hidden" name="key" value="<?=htmlspecialchars($m['key'])?>">
        <button type="submit" class="btn btn-ghost btn-sm">克隆模块</button>
      </form>
      <a class="btn btn-ghost btn-sm" href="/modules?key=<?=urlencode($m['key'])?>&export=1">导出 JSON</a>
      <form method="post" data-confirm="删除模块「<?=htmlspecialchars($m['name']??'',ENT_QUOTES)?>」？" style="margin:0;margin-left:auto">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="delete">
        <input type="hidden" name="key" value="<?=htmlspecialchars($m['key'])?>">
        <button type="submit" class="btn btn-ghost btn-sm" style="color:var(--danger)">删除此模块</button>
      </form>
      <?php endif; ?>
    </div>
    <?php else: ?>
    <div class="card" style="padding:36px;text-align:center;color:var(--muted)">← 从左侧选一个模块，或「＋ 新建」。</div>
    <?php endif; ?>
  </div>
</div>

<script>
var fieldTypes = <?=json_encode($fieldTypeLabels, JSON_UNESCAPED_UNICODE)?>;
function addField(f) {
  f = f || {};
  var div = document.createElement('div');
  div.className = 'fld-row module-field-row';
  var optsHtml = Object.keys(fieldTypes).map(function(k){ return '<option value="'+k+'"'+(f.type===k?' selected':'')+'>'+fieldTypes[k]+'</option>'; }).join('');
  div.innerHTML =
    '<div class="module-field-grid">' +
      '<input type="text" name="f_key[]" value="'+(f.key||'')+'" placeholder="字段 key">' +
      '<input type="text" name="f_label[]" value="'+(f.label||'')+'" placeholder="字段标签">' +
      '<select name="f_type[]" class="f-type">'+optsHtml+'</select>' +
      '<label><input type="checkbox" name="f_req[]" value="1">必填</label>' +
    '</div>' +
    '<div class="module-field-grid-2">' +
      '<input type="text" name="f_ph[]" placeholder="占位提示">' +
      '<input type="text" name="f_opts[]" placeholder="下拉选项(逗号分隔)" class="f-opts">' +
    '</div>' +
    '<div class="f-repeat module-repeat">' +
      '<div class="text-xs text-muted" style="margin-bottom:4px">列表子字段：</div><div class="sub-list"></div>' +
      '<button type="button" class="btn btn-ghost btn-sm" onclick="addSubField(this)">+ 子字段</button>' +
    '</div>' +
    '<div style="display:flex;justify-content:flex-end;margin-top:6px"><button type="button" class="btn btn-ghost btn-sm" onclick="this.closest(\'.fld-row\').remove()">移除字段</button></div>';
  document.getElementById('fieldsList').appendChild(div);
  toggleRepeat(div);
  div.querySelector('.f-type').addEventListener('change', function(){ toggleRepeat(this.closest('.fld-row')); });
}
function toggleRepeat(row) {
  var t = row.querySelector('.f-type').value;
  var rep = row.querySelector('.f-repeat');
  if (rep) rep.style.display = (t === 'repeat') ? 'block' : 'none';
  var opts = row.querySelector('.f-opts');
  if (opts) opts.style.display = (t === 'select') ? 'block' : ((t==='repeat'?0:!!opts) ? '' : (t==='select'?'block':'none'));
}
function addSubField(btn) {
  var list = btn.closest('.f-repeat').querySelector('.sub-list');
  var div = document.createElement('div');
  div.className = 'srow module-field-grid-4';
  var optsHtml = Object.keys(fieldTypes).map(function(k){ return '<option value="'+k+'"'+(k==='text'?' selected':'')+'>'+fieldTypes[k]+'</option>'; }).join('');
  div.innerHTML =
    '<input type="text" name="f_sub_key[][]" placeholder="子字段 key">' +
    '<input type="text" name="f_sub_label[][]" placeholder="子字段名">' +
    '<select name="f_sub_type[][]">'+optsHtml+'</select>' +
    '<button type="button" class="btn btn-ghost btn-sm" onclick="this.closest(\'.srow\').remove()">✕</button>';
  list.appendChild(div);
}
// 已有行的 repeat 可见性
document.querySelectorAll('.fld-row').forEach(function(row){ toggleRepeat(row); if (row.querySelector('.f-type')) row.querySelector('.f-type').addEventListener('change', function(){ toggleRepeat(row); }); });
</script>
<?php admin_footer(); ?>
