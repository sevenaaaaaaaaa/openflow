<?php
/**
 * 托管项目（Report Hub）— 静态文件 / ZIP 压缩包 / 动态交互页
 * 支持多版本回滚、四档权限、分享链接、CSP sandbox 预览与软删除。
 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/../lib/ReportHub.php';
require_login();
require_perm('settings');

$msg = '';
$err = '';
$activeSlug = strtolower(trim((string)($_GET['slug'] ?? '')));

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $act = (string)($_POST['act'] ?? '');
    $postSlug = strtolower(trim((string)($_POST['slug'] ?? '')));
    try {
        if ($act === 'create') {
            $r = rh_create_project(
                $postSlug,
                trim((string)($_POST['name'] ?? '')),
                trim((string)($_POST['description'] ?? '')),
                (string)($_POST['visibility'] ?? 'members'),
                (string)($_SESSION['admin_user'] ?? 'admin'),
                (string)($_POST['kind'] ?? 'static'),
                trim((string)($_POST['tags'] ?? ''))
            );
            if ($r['ok']) {
                header('Location: /xmp/report-hub?slug=' . rawurlencode($postSlug) . '&msg=created');
                exit;
            }
            $err = (string)($r['error'] ?? '创建失败');
        } elseif ($act === 'publish') {
            $activeSlug = $postSlug;
            $note = trim((string)($_POST['note'] ?? ''));
            $by = (string)($_SESSION['admin_user'] ?? 'admin');
            $src = trim((string)($_POST['src'] ?? ''));

            if (!empty($_FILES['zip']['tmp_name']) && is_uploaded_file($_FILES['zip']['tmp_name'])) {
                $r = rh_publish_zip($postSlug, (string)$_FILES['zip']['tmp_name'], $note, $by);
            } elseif (!empty($_FILES['files']['name'][0])) {
                $batch = [];
                $names = (array)$_FILES['files']['name'];
                $tmps = (array)$_FILES['files']['tmp_name'];
                $errs = (array)$_FILES['files']['error'];
                foreach ($names as $i => $fname) {
                    if (($errs[$i] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK && is_uploaded_file((string)$tmps[$i])) {
                        $batch[] = ['name' => (string)$fname, 'tmp_name' => (string)$tmps[$i]];
                    }
                }
                $r = rh_publish_static_files($postSlug, $batch, $note, $by);
            } elseif ($src !== '') {
                $r = rh_publish($postSlug, $src, $note, $by);
            } else {
                $r = ['ok' => false, 'error' => '请上传 ZIP、静态文件或填写服务器目录路径'];
            }

            if ($r['ok']) {
                $msg = "已发布 v{$r['version']}（{$r['files']} 个文件，" . number_format(((int)$r['bytes']) / 1024, 1) . ' KB）';
            } else {
                $err = (string)($r['error'] ?? '发布失败');
            }
        } elseif ($act === 'save_state') {
            $activeSlug = $postSlug;
            $raw = (string)($_POST['state_json'] ?? '');
            $decoded = json_decode($raw, true);
            if (!is_array($decoded)) {
                $err = 'state JSON 格式错误';
            } else {
                $r = rh_save_state($postSlug, $decoded, trim((string)($_POST['note'] ?? '更新状态')), (string)($_SESSION['admin_user'] ?? 'admin'));
                if ($r['ok']) $msg = "动态状态已保存为 v{$r['version']}";
                else $err = (string)($r['error'] ?? '保存失败');
            }
        } elseif ($act === 'rename') {
            $activeSlug = $postSlug;
            $r = rh_update_project(
                $postSlug,
                trim((string)($_POST['name'] ?? '')),
                trim((string)($_POST['description'] ?? '')),
                trim((string)($_POST['tags'] ?? ''))
            );
            if ($r['ok']) $msg = '项目信息已更新';
            else $err = (string)($r['error'] ?? '更新失败');
        } elseif ($act === 'activate') {
            $activeSlug = $postSlug;
            $p = rh_project($postSlug);
            if ($p && rh_activate((int)$p['id'], (int)($_POST['version'] ?? 0))) $msg = '已切换版本';
            else $err = '切换失败';
        } elseif ($act === 'visibility') {
            $activeSlug = $postSlug;
            $p = rh_project($postSlug);
            if ($p && rh_set_visibility((int)$p['id'], (string)($_POST['visibility'] ?? 'members'), (string)($_POST['password'] ?? ''))) $msg = '权限已更新';
            else $err = '更新失败';
        } elseif ($act === 'share') {
            $activeSlug = $postSlug;
            $t = rh_make_share($postSlug, trim((string)($_POST['share_note'] ?? '')));
            if ($t !== '') $msg = '分享链接：' . rtrim(SITE_URL, '/') . '/r/' . $postSlug . '?t=' . $t;
            else $err = '生成失败';
        } elseif ($act === 'delete') {
            if (rh_delete_project($postSlug)) {
                header('Location: /xmp/report-hub?msg=deleted');
                exit;
            }
            $err = '删除失败';
        }
    } catch (Throwable $e) {
        $err = $e->getMessage();
    }
}

if ($msg === '' && !empty($_GET['msg'])) {
    $msg = match ((string)$_GET['msg']) {
        'created' => '托管项目已创建，请上传文件或编辑动态状态。',
        'deleted' => '项目已软删并移入 _trash/。',
        default => '',
    };
}

$projects = rh_projects();
$totalBytes = rh_total_bytes();
$detail = $activeSlug !== '' ? rh_project($activeSlug) : null;

admin_header($detail ? ('托管项目 · ' . (string)$detail['name']) : '托管项目');
?>
<style>
.rh-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(290px,1fr));gap:14px}
.rh-card{display:flex;flex-direction:column;gap:8px}
.rh-split{display:grid;grid-template-columns:1fr 380px;gap:16px;align-items:start}
@media (max-width:1020px){.rh-split{grid-template-columns:1fr}}
.rh-frame{width:100%;height:72vh;min-height:520px;border:1px solid var(--border);border-radius:10px;background:#fff}
.hd-header{display:flex;justify-content:space-between;align-items:baseline;margin-bottom:12px;gap:10px;flex-wrap:wrap}
.hd-title{margin:0;font-size:20px}.hd-updated{font-size:12px;color:var(--faint)}
.hd-filters{display:flex;flex-wrap:wrap;gap:8px;margin-bottom:12px}
.hd-filter-group{display:flex;align-items:center;gap:6px;flex-wrap:wrap}
.hd-filter-key{font-size:12px;color:var(--muted);font-weight:600}
.hd-chip{padding:4px 10px;border:1px solid var(--border);border-radius:999px;background:var(--surface);color:var(--fg);font-size:12px;cursor:pointer}
.hd-chip.on{background:var(--accent);color:#fff;border-color:var(--accent)}
.hd-kpi-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:10px;margin-bottom:12px}
.hd-card{border:1px solid var(--border);border-radius:10px;padding:14px;background:var(--surface);margin-bottom:12px}
.hd-kpi-label{font-size:12px;color:var(--muted)}.hd-kpi-val{font-size:24px;font-weight:800;margin-top:4px}
.hd-kpi-delta{font-size:12px;margin-top:4px}.hd-kpi-delta.up{color:#16a34a}.hd-kpi-delta.down{color:#dc2626}
.hd-bar-row{display:grid;grid-template-columns:110px 1fr 70px;gap:8px;align-items:center;margin-bottom:6px;font-size:12.5px}
.hd-bar-track{height:10px;border-radius:999px;background:var(--hover);overflow:hidden}.hd-bar-fill{height:100%;background:var(--accent);border-radius:999px}
.hd-bar-val{text-align:right;font-variant-numeric:tabular-nums}.hd-table{width:100%;border-collapse:collapse;font-size:13px}
.hd-table th,.hd-table td{padding:7px 10px;border-bottom:1px solid var(--border);text-align:left}
.hd-blk{border:1px solid var(--border);border-radius:8px;padding:10px;margin-bottom:8px}
</style>

<div class="page-head" style="display:flex;justify-content:space-between;align-items:flex-end;gap:12px;flex-wrap:wrap">
  <div>
    <h1><?= $detail ? htmlspecialchars((string)$detail['name']) : '托管项目（Report Hub）' ?></h1>
    <p class="text-muted">
      <?php if ($detail): ?>
        <code>/r/<?= htmlspecialchars((string)$detail['slug']) ?></code>
        · 类型 <span class="badge"><?= htmlspecialchars((string)($detail['kind'] ?: 'static')) ?></span>
        · 权限 <span class="badge"><?= htmlspecialchars((string)$detail['visibility']) ?></span>
      <?php else: ?>
        支持静态文件、ZIP 压缩包与 JSON 驱动动态交互页；自带多版本回滚、四档权限与 CSP sandbox 隔离。已用 <?= number_format($totalBytes / (1024 * 1024), 2) ?> MB / 1,024 MB。
      <?php endif; ?>
    </p>
  </div>
  <div style="display:flex;gap:8px;flex-wrap:wrap">
    <?php if ($detail): ?>
      <a class="btn btn-sm" href="<?= htmlspecialchars(rtrim(SITE_URL, '/')) ?>/r/<?= htmlspecialchars((string)$detail['slug']) ?>" target="_blank" rel="noopener">新窗口打开 ↗</a>
      <a class="btn btn-sm" href="/xmp/report-hub">← 返回列表</a>
    <?php endif; ?>
  </div>
</div>

<?php if ($msg): ?><div style="margin-bottom:14px;padding:10px 14px;border-radius:10px;background:#ecfdf5;color:#065f46;border:1px solid #a7f3d0"><?= htmlspecialchars($msg) ?></div><?php endif; ?>
<?php if ($err): ?><div style="margin-bottom:14px;padding:10px 14px;border-radius:10px;background:#fef2f2;color:#991b1b;border:1px solid #fecaca"><?= htmlspecialchars($err) ?></div><?php endif; ?>

<?php if ($detail):
    $vs = rh_versions((int)$detail['id']);
    $act = rh_active_version((int)$detail['id']);
    $kind = (string)($detail['kind'] ?: 'static');
    $slug = (string)$detail['slug'];
    $state = $kind === 'dynamic' ? rh_get_state($slug) : null;
    $stateJson = $state ? json_encode($state, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) : '';
?>
<div class="rh-split">
  <div class="card">
    <?php if ($kind === 'dynamic'): ?>
      <div id="hdPreview"></div>
    <?php elseif ($act): ?>
      <iframe class="rh-frame" sandbox="allow-scripts allow-same-origin"
              src="/r/<?= htmlspecialchars($slug) ?>/<?= htmlspecialchars((string)($act['entry'] ?: 'index.html')) ?>"
              title="<?= htmlspecialchars((string)$detail['name']) ?>"></iframe>
    <?php else: ?>
      <div style="padding:48px 20px;text-align:center;color:var(--muted)">
        尚未发布任何版本，请在右侧上传 ZIP 压缩包或静态文件。
      </div>
    <?php endif; ?>
  </div>

  <div style="display:flex;flex-direction:column;gap:14px">
    <?php if ($kind === 'dynamic'): ?>
    <div class="card">
      <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:10px">
        <h3 style="margin:0">编辑动态状态</h3>
        <button type="button" class="btn btn-sm" onclick="hdToggleRaw()">切换 JSON</button>
      </div>
      <form method="post" id="hdStateForm">
        <?= csrf_field() ?>
        <input type="hidden" name="act" value="save_state">
        <input type="hidden" name="slug" value="<?= htmlspecialchars($slug) ?>">
        <div id="hdFormMode">
          <div class="field"><label>页面标题</label><input id="hdTitle" oninput="hdSync()"></div>
          <div class="field"><label>更新日期</label><input id="hdUpdated" oninput="hdSync()"></div>
          <div id="hdBlocks"></div>
          <div style="display:flex;gap:6px;flex-wrap:wrap;margin:8px 0">
            <button type="button" class="btn btn-sm" onclick="hdAdd('kpi')">+ KPI</button>
            <button type="button" class="btn btn-sm" onclick="hdAdd('text')">+ 文本</button>
            <button type="button" class="btn btn-sm" onclick="hdAdd('table')">+ 表格</button>
            <button type="button" class="btn btn-sm" onclick="hdAdd('chart')">+ 图表</button>
            <button type="button" class="btn btn-sm" onclick="hdAdd('filter')">+ 筛选器</button>
          </div>
        </div>
        <div id="hdRawMode" hidden>
          <textarea name="state_json" id="hdJsonText" rows="16" style="width:100%;font-family:monospace;font-size:12px"><?= htmlspecialchars($stateJson) ?></textarea>
        </div>
        <div class="field"><label>版本说明</label><input name="note" placeholder="更新数据"></div>
        <button type="submit" class="btn btn-primary" style="width:100%">保存为新版本</button>
      </form>
    </div>
    <?php else: ?>
    <div class="card">
      <h3 style="margin-top:0">发布新版本</h3>
      <form method="post" enctype="multipart/form-data" style="display:grid;gap:10px">
        <?= csrf_field() ?>
        <input type="hidden" name="act" value="publish">
        <input type="hidden" name="slug" value="<?= htmlspecialchars($slug) ?>">
        <div class="field">
          <label>上传 ZIP 压缩包（≤50 MB，解压 ≤200 MB / ≤2000 文件）</label>
          <input type="file" name="zip" accept=".zip">
        </div>
        <div class="field">
          <label>或上传静态文件（支持多选，无 HTML 自动生成目录页）</label>
          <input type="file" name="files[]" multiple>
        </div>
        <div class="field">
          <label>或服务器目录路径（三选一，ZIP 优先）</label>
          <input name="src" placeholder="/www/ops/openflow/report/pages">
        </div>
        <div class="field"><label>版本说明</label><input name="note" placeholder="2026-12-04 更新"></div>
        <button class="btn btn-primary">发布新版本</button>
      </form>
    </div>
    <?php endif; ?>

    <div class="card">
      <h3 style="margin-top:0">权限与分享</h3>
      <form method="post" style="display:grid;gap:8px;margin-bottom:12px">
        <?= csrf_field() ?>
        <input type="hidden" name="act" value="visibility">
        <input type="hidden" name="slug" value="<?= htmlspecialchars($slug) ?>">
        <div class="field"><label>可见性</label>
          <select name="visibility">
            <?php foreach (['members' => 'members（登录可见）', 'link' => 'link（凭分享链接）', 'password' => 'password（口令）', 'public' => 'public（公开）'] as $vk => $vl): ?>
            <option value="<?= $vk ?>" <?= $detail['visibility'] === $vk ? 'selected' : '' ?>><?= $vl ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="field"><label>访问口令（留空不改）</label><input name="password" type="password" placeholder="新口令"></div>
        <button class="btn btn-sm">保存权限</button>
      </form>
      <form method="post" style="display:flex;gap:8px;align-items:end">
        <?= csrf_field() ?>
        <input type="hidden" name="act" value="share">
        <input type="hidden" name="slug" value="<?= htmlspecialchars($slug) ?>">
        <div class="field" style="flex:1"><label>生成分享链接</label><input name="share_note" placeholder="备注（如：给客户）"></div>
        <button class="btn btn-sm">生成</button>
      </form>
      <?php $sh = rh_shares((int)$detail['id']); if ($sh): ?>
      <div style="margin-top:10px;font-size:12px;display:flex;flex-direction:column;gap:4px">
        <?php foreach (array_slice($sh, 0, 5) as $s): ?>
        <div><code>/r/<?= htmlspecialchars($slug) ?>?t=<?= htmlspecialchars((string)$s['token']) ?></code> <span class="text-muted"><?= htmlspecialchars((string)$s['note']) ?></span></div>
        <?php endforeach; ?>
      </div>
      <?php endif; ?>
    </div>

    <div class="card">
      <h3 style="margin-top:0">项目信息</h3>
      <form method="post" style="display:grid;gap:8px">
        <?= csrf_field() ?>
        <input type="hidden" name="act" value="rename">
        <input type="hidden" name="slug" value="<?= htmlspecialchars($slug) ?>">
        <div class="field"><label>名称</label><input name="name" value="<?= htmlspecialchars((string)$detail['name']) ?>" required></div>
        <div class="field"><label>标签（逗号分隔）</label><input name="tags" value="<?= htmlspecialchars((string)($detail['tags'] ?? '')) ?>"></div>
        <div class="field"><label>备注</label><input name="description" value="<?= htmlspecialchars((string)($detail['description'] ?? '')) ?>"></div>
        <button class="btn btn-sm">保存信息</button>
      </form>
      <form method="post" style="margin-top:12px;padding-top:12px;border-top:1px solid var(--border);display:flex;gap:8px;align-items:center">
        <?= csrf_field() ?>
        <input type="hidden" name="act" value="delete">
        <input type="hidden" name="slug" value="<?= htmlspecialchars($slug) ?>">
        <button type="button" class="btn btn-sm" style="color:#dc2626"
                onclick="var b=this;if(b.dataset.armed){b.form.submit();}else{b.dataset.armed='1';b.textContent='再次点击确认软删';setTimeout(function(){delete b.dataset.armed;b.textContent='软删除项目';},4000);}">软删除项目</button>
      </form>
    </div>
  </div>
</div>

<?php if ($vs): ?>
<div class="card" style="margin-top:16px">
  <h3 style="margin-top:0">版本历史（共 <?= count($vs) ?> 个版本）</h3>
  <table>
    <thead><tr><th>版本</th><th>入口</th><th>说明</th><th>文件</th><th>大小</th><th>状态</th><th>时间</th><th></th></tr></thead>
    <tbody>
      <?php foreach ($vs as $v): ?>
      <tr>
        <td>v<?= (int)$v['version'] ?></td>
        <td class="text-sm"><code><?= htmlspecialchars((string)$v['entry']) ?></code></td>
        <td class="text-sm"><?= htmlspecialchars((string)$v['note']) ?></td>
        <td class="text-sm"><?= (int)$v['file_count'] ?></td>
        <td class="text-sm"><?= number_format(((int)$v['bytes']) / 1024, 1) ?> KB</td>
        <td><span class="badge"><?= htmlspecialchars((string)$v['status']) ?></span></td>
        <td class="text-sm text-muted"><?= htmlspecialchars((string)$v['created_at']) ?></td>
        <td>
          <?php if ($v['status'] !== 'active'): ?>
          <form method="post" style="display:inline">
            <?= csrf_field() ?>
            <input type="hidden" name="act" value="activate">
            <input type="hidden" name="slug" value="<?= htmlspecialchars($slug) ?>">
            <input type="hidden" name="version" value="<?= (int)$v['version'] ?>">
            <button class="btn btn-sm">回滚到此版本</button>
          </form>
          <?php endif; ?>
        </td>
      </tr>
      <?php endforeach; ?>
    </tbody>
  </table>
</div>
<?php endif; ?>

<?php if ($kind === 'dynamic'): ?>
<script src="/assets/hosted-dynamic.js"></script>
<script>
var _hd = <?= json_encode($state, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?>;
var _raw = false;
function hdPaint(){ renderHostedDynamic(document.getElementById('hdPreview'), _hd); }
function hdBuild(){
  document.getElementById('hdTitle').value = _hd.title || '';
  document.getElementById('hdUpdated').value = _hd.updated || '';
  var box = document.getElementById('hdBlocks');
  box.innerHTML = '';
  (_hd.blocks || []).forEach(function(b, i){
    var d = document.createElement('div'); d.className = 'hd-blk';
    d.innerHTML = '<div style="display:flex;justify-content:space-between;font-size:12px;margin-bottom:6px"><b>#'+(i+1)+' · '+b.type+'</b>' +
      '<button type="button" style="border:0;background:none;color:#dc2626;cursor:pointer" onclick="hdDel('+i+')">移除</button></div>' +
      '<textarea rows="3" style="width:100%;font-family:monospace;font-size:11.5px" onchange="hdEditBlk('+i+',this.value)">'+JSON.stringify(b,null,2)+'</textarea>';
    box.appendChild(d);
  });
  document.getElementById('hdJsonText').value = JSON.stringify(_hd, null, 2);
}
function hdSync(){
  _hd.title = document.getElementById('hdTitle').value;
  _hd.updated = document.getElementById('hdUpdated').value;
  document.getElementById('hdJsonText').value = JSON.stringify(_hd, null, 2);
  hdPaint();
}
function hdEditBlk(i, raw){ try { _hd.blocks[i] = JSON.parse(raw); hdSync(); } catch(e){} }
function hdDel(i){ _hd.blocks.splice(i, 1); hdBuild(); hdPaint(); }
function hdAdd(t){
  var tpl = {
    kpi:{type:'kpi',label:'新指标',value:0,delta:0},
    text:{type:'text',md:'说明文本…'},
    table:{type:'table',columns:['渠道','数值'],rows:[['Direct',100]]},
    chart:{type:'chart',kind:'bars',data:[{label:'Direct',value:100}]},
    filter:{type:'filter',key:'channel',options:['全部','Direct']}
  }[t];
  _hd.blocks.push(tpl); hdBuild(); hdPaint();
}
function hdToggleRaw(){
  _raw = !_raw;
  document.getElementById('hdFormMode').hidden = _raw;
  document.getElementById('hdRawMode').hidden = !_raw;
  if (!_raw) { try { _hd = JSON.parse(document.getElementById('hdJsonText').value); hdBuild(); hdPaint(); } catch(e){} }
}
document.getElementById('hdStateForm').addEventListener('submit', function(){
  if (!_raw) document.getElementById('hdJsonText').value = JSON.stringify(_hd);
});
hdBuild(); hdPaint();
</script>
<?php endif; ?>

<?php else: ?>
<div class="card" style="margin-bottom:18px">
  <h2 style="margin-top:0">新建托管项目</h2>
  <form method="post" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(170px,1fr));gap:10px;align-items:end">
    <?= csrf_field() ?>
    <input type="hidden" name="act" value="create">
    <div class="field"><label>Slug（URL 用）</label><input name="slug" placeholder="moodio-global-2026-11" required></div>
    <div class="field"><label>名称</label><input name="name" placeholder="Moodio · 报表系统" required></div>
    <div class="field"><label>类型</label>
      <select name="kind">
        <option value="static">static（静态文件）</option>
        <option value="archive">archive（ZIP 压缩包）</option>
        <option value="dynamic">dynamic（动态交互页）</option>
      </select>
    </div>
    <div class="field"><label>可见性</label>
      <select name="visibility">
        <option value="members">members（登录可见）</option>
        <option value="link">link（凭分享链接）</option>
        <option value="password">password（口令）</option>
        <option value="public">public（公开）</option>
      </select>
    </div>
    <div class="field"><label>标签（可选）</label><input name="tags" placeholder="moodio, 驾驶舱"></div>
    <div><button class="btn btn-primary">创建</button></div>
  </form>
</div>

<?php if (!$projects): ?>
<div class="card" style="padding:36px;text-align:center;color:var(--muted)">
  还没有托管项目。在上方创建一个项目，上传 HTML / ZIP 或编排动态交互页。
</div>
<?php else: ?>
<div class="rh-grid">
  <?php foreach ($projects as $p):
      $act = rh_active_version((int)$p['id']);
      $slug = (string)$p['slug'];
  ?>
  <div class="card rh-card">
    <div style="display:flex;gap:6px;flex-wrap:wrap">
      <span class="badge"><?= htmlspecialchars((string)($p['kind'] ?: 'static')) ?></span>
      <span class="badge"><?= htmlspecialchars((string)$p['visibility']) ?></span>
      <?php if ($act): ?><span class="badge">v<?= (int)$act['version'] ?></span><?php endif; ?>
    </div>
    <h3 style="margin:2px 0 0"><?= htmlspecialchars((string)$p['name']) ?></h3>
    <div class="text-muted text-sm">
      <code>/r/<?= htmlspecialchars($slug) ?></code>
      <?php if ($act): ?> · <?= (int)$act['file_count'] ?> 文件 · <?= number_format(((int)$act['bytes']) / 1024, 1) ?> KB<?php endif; ?>
    </div>
    <?php if (!empty($p['description'])): ?>
    <div class="text-sm text-muted"><?= htmlspecialchars((string)$p['description']) ?></div>
    <?php endif; ?>
    <div style="margin-top:auto;padding-top:8px;display:flex;gap:10px;border-top:1px solid var(--border)">
      <a class="btn btn-sm btn-primary" href="/xmp/report-hub?slug=<?= rawurlencode($slug) ?>">管理 / 预览</a>
      <a class="btn btn-sm" href="<?= htmlspecialchars(rtrim(SITE_URL, '/')) ?>/r/<?= htmlspecialchars($slug) ?>" target="_blank" rel="noopener">打开 ↗</a>
    </div>
  </div>
  <?php endforeach; ?>
</div>
<?php endif; ?>
<?php endif; ?>

<?php admin_footer(); ?>
