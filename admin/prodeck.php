<?php
/**
 * ProDeck（Project Deck）— 综合项目托管与协作展示空间
 * 支持静态 HTML / ZIP 项目包与可交互、可协作动态项目（待办/表单/看板/批注评论/多版本回滚）
 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/../lib/ProDeck.php';
require_login();
require_perm('prodeck');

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
                (string)($_POST['visibility'] ?? 'public'),
                (string)($_SESSION['admin_user'] ?? 'admin'),
                (string)($_POST['kind'] ?? 'static'),
                trim((string)($_POST['tags'] ?? '')),
                (string)($_POST['template'] ?? 'default')
            );
            if ($r['ok']) {
                header('Location: /prodeck?slug=' . rawurlencode($postSlug) . '&msg=created');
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
        } elseif ($act === 'collab_add') {
            $activeSlug = $postSlug;
            $p = rh_project($postSlug);
            if ($p) {
                $r = pd_set_collaborator(
                    (int)$p['id'],
                    (string)($_POST['identity'] ?? ''),
                    (string)($_POST['display_name'] ?? ''),
                    (string)($_POST['role'] ?? 'commenter')
                );
                if ($r['ok']) $msg = '协作者已更新';
                else $err = (string)($r['error'] ?? '添加失败');
            }
        } elseif ($act === 'collab_rm') {
            $activeSlug = $postSlug;
            $p = rh_project($postSlug);
            if ($p) {
                pd_remove_collaborator((int)$p['id'], (string)($_POST['identity'] ?? ''));
                $msg = '已移除协作者';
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
            if ($t !== '') $msg = '分享链接：' . rtrim(SITE_URL, '/') . '/p/' . $postSlug . '?t=' . $t;
            else $err = '生成失败';
        } elseif ($act === 'delete') {
            if (($_SESSION['admin_role'] ?? '') !== 'admin') {
                $err = '仅超级管理员可删除项目';
            } elseif (rh_delete_project($postSlug)) {
                header('Location: /prodeck?msg=deleted');
                exit;
            } else {
                $err = '删除失败';
            }
        }
    } catch (Throwable $e) {
        $err = $e->getMessage();
    }
}

if ($msg === '' && !empty($_GET['msg'])) {
    $msg = match ((string)$_GET['msg']) {
        'created' => '项目已创建。静态项目可上传文件/ZIP，动态项目可直接在下方预览区进入「编辑模式」协作。',
        'deleted' => '项目已软删并移入 _trash/。',
        default => '',
    };
}

$projects = rh_projects();
$totalBytes = rh_total_bytes();
$detail = $activeSlug !== '' ? rh_project($activeSlug) : null;

admin_header($detail ? ('ProDeck · ' . (string)$detail['name']) : 'ProDeck 项目空间');
?>
<style>
.pdx-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(300px,1fr));gap:14px}
.pdx-card{display:flex;flex-direction:column;gap:8px}
.pdx-split{display:grid;grid-template-columns:1fr 370px;gap:16px;align-items:start}
@media (max-width:1060px){.pdx-split{grid-template-columns:1fr}}
.pdx-frame{width:100%;height:76vh;min-height:580px;border:1px solid var(--border);border-radius:10px;background:#fff}
.pdx-chips{display:flex;gap:8px;flex-wrap:wrap;margin-bottom:14px;align-items:center}
.pdx-chip{padding:5px 12px;border:1px solid var(--border);border-radius:999px;background:var(--surface);color:var(--fg);font-size:12.5px;cursor:pointer}
.pdx-chip.on{background:var(--accent);color:#fff;border-color:var(--accent)}
</style>

<div class="page-head" style="display:flex;justify-content:space-between;align-items:flex-end;gap:12px;flex-wrap:wrap">
  <div>
    <h1><?= $detail ? htmlspecialchars((string)$detail['name']) : 'ProDeck · 项目展示与协作空间' ?></h1>
    <p class="text-muted">
      <?php if ($detail): ?>
        <code>/p/<?= htmlspecialchars((string)$detail['slug']) ?></code>
        · 类型 <span class="badge"><?= htmlspecialchars((string)($detail['kind'] ?: 'static')) ?></span>
        · 权限 <span class="badge"><?= htmlspecialchars((string)$detail['visibility']) ?></span>
      <?php else: ?>
        综合项目托管平台：既可托管静态 HTML / ZIP 项目包（自带协作批注壳），也可创建可交互、多人协作的动态项目。已用 <?= number_format($totalBytes / (1024 * 1024), 2) ?> MB / 1,024 MB。
      <?php endif; ?>
    </p>
  </div>
  <div style="display:flex;gap:8px;flex-wrap:wrap">
    <a class="btn btn-sm" href="/p" target="_blank" rel="noopener">前台项目目录 /p ↗</a>
    <?php if ($detail): ?>
      <a class="btn btn-primary btn-sm" href="<?= htmlspecialchars(rtrim(SITE_URL, '/')) ?>/p/<?= htmlspecialchars((string)$detail['slug']) ?>" target="_blank" rel="noopener">打开协作空间 ↗</a>
      <a class="btn btn-sm" href="/prodeck">← 返回全部项目</a>
    <?php endif; ?>
  </div>
</div>

<?php if ($msg): ?><div style="margin-bottom:14px;padding:10px 14px;border-radius:10px;background:#ecfdf5;color:#065f46;border:1px solid #a7f3d0"><?= htmlspecialchars($msg) ?></div><?php endif; ?>
<?php if ($err): ?><div style="margin-bottom:14px;padding:10px 14px;border-radius:10px;background:#fef2f2;color:#991b1b;border:1px solid #fecaca"><?= htmlspecialchars($err) ?></div><?php endif; ?>

<?php if ($detail):
    $pid = (int)$detail['id'];
    $vs = rh_versions($pid);
    $act = rh_active_version($pid);
    $kind = (string)($detail['kind'] ?: 'static');
    $slug = (string)$detail['slug'];
    $collabs = pd_collaborators($pid);
    $openCmts = count(pd_comments($pid, 'open'));
    $recCount = count(pd_records($pid, '', 200));
?>
<div class="pdx-split">
  <div class="card" style="padding:10px">
    <?php if ($act || $kind === 'dynamic'): ?>
      <iframe class="pdx-frame" src="/p/<?= htmlspecialchars($slug) ?>" title="<?= htmlspecialchars((string)$detail['name']) ?>"></iframe>
      <div class="text-muted text-sm" style="margin-top:8px;display:flex;justify-content:space-between;flex-wrap:wrap;gap:8px">
        <span>待处理评论：<b><?= $openCmts ?></b> · 表单提交记录：<b><?= $recCount ?></b> · 协作者：<b><?= count($collabs) ?></b></span>
        <span>支持在上方协作空间内直接评论批注<?= $kind === 'dynamic' ? '、点击「✏️ 编辑模式」在线协作' : '或切换全屏纯净浏览' ?></span>
      </div>
    <?php else: ?>
      <div style="padding:56px 20px;text-align:center;color:var(--muted)">
        尚未发布内容，请在右侧上传 ZIP 压缩包或静态文件。
      </div>
    <?php endif; ?>
  </div>

  <div style="display:flex;flex-direction:column;gap:14px">
    <?php if ($kind !== 'dynamic'): ?>
    <div class="card">
      <h3 style="margin-top:0">发布新版本</h3>
      <form method="post" enctype="multipart/form-data" style="display:grid;gap:10px">
        <?= csrf_field() ?>
        <input type="hidden" name="act" value="publish">
        <input type="hidden" name="slug" value="<?= htmlspecialchars($slug) ?>">
        <div class="field">
          <label>上传 ZIP 项目包（≤50 MB，解压 ≤200 MB / ≤2000 文件）</label>
          <input type="file" name="zip" accept=".zip">
        </div>
        <div class="field">
          <label>或上传静态文件（支持多选，无 HTML 自动生成目录页）</label>
          <input type="file" name="files[]" multiple>
        </div>
        <div class="field">
          <label>或服务器目录路径（三选一，ZIP 优先）</label>
          <input name="src" placeholder="/www/ops/openflow/project">
        </div>
        <div class="field"><label>版本说明</label><input name="note" placeholder="更新说明"></div>
        <button class="btn btn-primary">发布新版本</button>
      </form>
    </div>
    <?php endif; ?>

    <div class="card">
      <h3 style="margin-top:0">协作者与角色</h3>
      <form method="post" style="display:grid;gap:8px;margin-bottom:10px">
        <?= csrf_field() ?>
        <input type="hidden" name="act" value="collab_add">
        <input type="hidden" name="slug" value="<?= htmlspecialchars($slug) ?>">
        <div class="field"><label>成员邮箱 / 用户名</label><input name="identity" placeholder="user@example.com" required></div>
        <div class="field"><label>显示名称（可选）</label><input name="display_name" placeholder="张三"></div>
        <div class="field"><label>协作角色</label>
          <select name="role">
            <option value="editor">editor（可在线编辑 / 推看板 / 评论）</option>
            <option value="commenter" selected>commenter（可评论批注 / 勾选待办 / 填表）</option>
            <option value="viewer">viewer（仅查看与提交表单）</option>
            <option value="owner">owner（项目管理员）</option>
          </select>
        </div>
        <button class="btn btn-sm">添加 / 更新协作者</button>
      </form>
      <?php if ($collabs): ?>
      <div style="display:flex;flex-direction:column;gap:6px;font-size:12.5px">
        <?php foreach ($collabs as $c): ?>
        <div style="display:flex;justify-content:space-between;align-items:center;gap:8px;padding:6px 8px;border:1px solid var(--border);border-radius:8px">
          <div><b><?= htmlspecialchars((string)($c['display_name'] ?: $c['identity'])) ?></b> <span class="badge"><?= htmlspecialchars((string)$c['role']) ?></span></div>
          <form method="post" style="display:inline">
            <?= csrf_field() ?>
            <input type="hidden" name="act" value="collab_rm">
            <input type="hidden" name="slug" value="<?= htmlspecialchars($slug) ?>">
            <input type="hidden" name="identity" value="<?= htmlspecialchars((string)$c['identity']) ?>">
            <button class="btn btn-sm" style="color:#dc2626">移除</button>
          </form>
        </div>
        <?php endforeach; ?>
      </div>
      <?php endif; ?>
    </div>

    <div class="card">
      <h3 style="margin-top:0">浏览与编辑权限</h3>
      <div class="text-muted text-sm" style="margin-bottom:10px">编辑 / 评论 / 发版默认仅限已登录且具编辑权的成员；下方仅控制「浏览访问」门槛。</div>
      <form method="post" style="display:grid;gap:8px;margin-bottom:12px">
        <?= csrf_field() ?>
        <input type="hidden" name="act" value="visibility">
        <input type="hidden" name="slug" value="<?= htmlspecialchars($slug) ?>">
        <div class="field"><label>浏览权限（谁可直接看）</label>
          <select name="visibility">
            <?php foreach (['public' => 'public（免登录公开浏览，编辑需登录）', 'members' => 'members（仅登录成员可见）', 'link' => 'link（凭分享链接可见）', 'password' => 'password（凭访问口令可见）'] as $vk => $vl): ?>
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
        <div class="field" style="flex:1"><label>生成分享链接</label><input name="share_note" placeholder="如：给客户评审"></div>
        <button class="btn btn-sm">生成</button>
      </form>
      <?php $sh = rh_shares($pid); if ($sh): ?>
      <div style="margin-top:10px;font-size:12px;display:flex;flex-direction:column;gap:4px">
        <?php foreach (array_slice($sh, 0, 5) as $s): ?>
        <div><code>/p/<?= htmlspecialchars($slug) ?>?t=<?= htmlspecialchars((string)$s['token']) ?></code> <span class="text-muted"><?= htmlspecialchars((string)$s['note']) ?></span></div>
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
        <div class="field"><label>简介</label><input name="description" value="<?= htmlspecialchars((string)($detail['description'] ?? '')) ?>"></div>
        <button class="btn btn-sm">保存信息</button>
      </form>
      <form method="post" style="margin-top:12px;padding-top:12px;border-top:1px solid var(--border)">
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
    <thead><tr><th>版本</th><th>入口</th><th>说明</th><th>文件</th><th>大小</th><th>操作人</th><th>状态</th><th>时间</th><th></th></tr></thead>
    <tbody>
      <?php foreach ($vs as $v): ?>
      <tr>
        <td>v<?= (int)$v['version'] ?></td>
        <td class="text-sm"><code><?= htmlspecialchars((string)$v['entry']) ?></code></td>
        <td class="text-sm"><?= htmlspecialchars((string)$v['note']) ?></td>
        <td class="text-sm"><?= (int)$v['file_count'] ?></td>
        <td class="text-sm"><?= number_format(((int)$v['bytes']) / 1024, 1) ?> KB</td>
        <td class="text-sm"><?= htmlspecialchars((string)$v['created_by']) ?></td>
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

<?php else: ?>
<div class="card" style="margin-bottom:18px">
  <h2 style="margin-top:0">新建 ProDeck 项目</h2>
  <form method="post" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(170px,1fr));gap:10px;align-items:end">
    <?= csrf_field() ?>
    <input type="hidden" name="act" value="create">
    <div class="field"><label>Slug（URL 标识）</label><input name="slug" placeholder="moodio-global-2026-11" required></div>
    <div class="field"><label>项目名称</label><input name="name" placeholder="项目名称" required></div>
    <div class="field"><label>项目类型</label>
      <select name="kind" id="pdCreateKind" onchange="document.getElementById('pdTplBox').style.display=this.value==='dynamic'?'':'none'">
        <option value="dynamic">dynamic（可交互 / 多人协作动态项目）</option>
        <option value="static">static（静态 HTML / 多文件）</option>
        <option value="archive">archive（ZIP 项目压缩包）</option>
      </select>
    </div>
    <div class="field" id="pdTplBox"><label>动态项目模板</label>
      <select name="template">
        <option value="default">综合协作页（KPI + 待办 + 图表）</option>
        <option value="kanban">项目推进看板（看板 + 上线清单）</option>
        <option value="intake">需求 / 反馈收集表单</option>
      </select>
    </div>
    <div class="field"><label>浏览权限</label>
      <select name="visibility">
        <option value="public" selected>public（免登录浏览，编辑需登录）</option>
        <option value="members">members（仅登录可见）</option>
        <option value="link">link（凭分享链接）</option>
        <option value="password">password（口令）</option>
      </select>
    </div>
    <div class="field"><label>标签（可选）</label><input name="tags" placeholder="协作, 看板, 驾驶舱"></div>
    <div><button class="btn btn-primary">创建项目</button></div>
  </form>
</div>

<div class="pdx-chips">
  <button type="button" class="pdx-chip on" data-k="" onclick="pdFilterKind(this)">全部（<?= count($projects) ?>）</button>
  <button type="button" class="pdx-chip" data-k="dynamic" onclick="pdFilterKind(this)">协作动态项目</button>
  <button type="button" class="pdx-chip" data-k="static" onclick="pdFilterKind(this)">静态文件</button>
  <button type="button" class="pdx-chip" data-k="archive" onclick="pdFilterKind(this)">ZIP 项目包</button>
  <input id="pdSearch" type="search" placeholder="搜索项目名 / 标签…" oninput="pdApplyFilter()" style="margin-left:auto;min-width:200px">
</div>

<?php if (!$projects): ?>
<?= empty_state('还没有 ProDeck 项目', '创建一个协作动态项目，或上传静态 HTML / ZIP 包。', '立即创建', '#pdCreate') ?>
<?php else: ?>
<div class="pdx-grid" id="pdGrid">
  <?php foreach ($projects as $p):
      $pid = (int)$p['id'];
      $act = rh_active_version($pid);
      $slug = (string)$p['slug'];
      $k = (string)($p['kind'] ?: 'static');
      $openC = count(pd_comments($pid, 'open'));
  ?>
  <div class="card pdx-card" data-kind="<?= htmlspecialchars($k) ?>"
       data-text="<?= htmlspecialchars(strtolower((string)$p['name'] . ' ' . $slug . ' ' . ($p['tags'] ?? '') . ' ' . ($p['description'] ?? ''))) ?>">
    <div style="display:flex;gap:6px;flex-wrap:wrap">
      <span class="badge"><?= htmlspecialchars($k) ?></span>
      <span class="badge"><?= htmlspecialchars((string)$p['visibility']) ?></span>
      <?php if ($act): ?><span class="badge">v<?= (int)$act['version'] ?></span><?php endif; ?>
      <?php if ($openC > 0): ?><span class="badge" style="background:#fee2e2;color:#b91c1c"><?= $openC ?> 条评论</span><?php endif; ?>
    </div>
    <h3 style="margin:2px 0 0"><?= htmlspecialchars((string)$p['name']) ?></h3>
    <div class="text-muted text-sm">
      <code>/p/<?= htmlspecialchars($slug) ?></code>
      <?php if ($act): ?> · <?= (int)$act['file_count'] ?> 文件 · <?= number_format(((int)$act['bytes']) / 1024, 1) ?> KB<?php endif; ?>
    </div>
    <?php if (!empty($p['description'])): ?>
    <div class="text-sm text-muted"><?= htmlspecialchars((string)$p['description']) ?></div>
    <?php endif; ?>
    <div style="margin-top:auto;padding-top:8px;display:flex;gap:8px;border-top:1px solid var(--border)">
      <a class="btn btn-sm btn-primary" href="/prodeck?slug=<?= rawurlencode($slug) ?>">管理 / 预览</a>
      <a class="btn btn-sm" href="<?= htmlspecialchars(rtrim(SITE_URL, '/')) ?>/p/<?= htmlspecialchars($slug) ?>" target="_blank" rel="noopener">打开协作空间 ↗</a>
    </div>
  </div>
  <?php endforeach; ?>
</div>
<?php endif; ?>

<script>
var _pdKind = '';
function pdFilterKind(btn){
  document.querySelectorAll('.pdx-chip').forEach(function(b){ b.classList.remove('on'); });
  btn.classList.add('on');
  _pdKind = btn.getAttribute('data-k') || '';
  pdApplyFilter();
}
function pdApplyFilter(){
  var q = (document.getElementById('pdSearch').value || '').trim().toLowerCase();
  document.querySelectorAll('#pdGrid .pdx-card').forEach(function(c){
    var okK = !_pdKind || c.getAttribute('data-kind') === _pdKind;
    var okQ = !q || (c.getAttribute('data-text') || '').indexOf(q) !== -1;
    c.style.display = (okK && okQ) ? '' : 'none';
  });
}
</script>
<?php endif; ?>

<?php admin_footer(); ?>
