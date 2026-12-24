<?php
declare(strict_types=1);
/**
 * ProDeck 前台项目工作空间目录页（/p）
 *
 * 成员无需感知后台管理框架，登录后即可在此一站式浏览、检索、打开、新建、编辑元信息、
 * 上传发布新版本与生成分享链接，仅展示当前会话有权限访问的项目。
 */

header('Cache-Control: private, no-store, no-cache, must-revalidate');
header('Pragma: no-cache');
header('Vary: Cookie, Accept');
header('X-Robots-Tag: noindex, nofollow, noarchive, nosnippet, noimageindex, noai, noimageai');

$isAuthed = is_logged_in() || !empty($_SESSION['member_id']);
$projects = pd_accessible_projects();
$canManage = pd_can_manage();
$isSuperAdmin = is_logged_in() && (($_SESSION['admin_role'] ?? '') === 'admin');
$actorName = is_logged_in()
    ? (string)($_SESSION['admin_name'] ?? ($_SESSION['admin_user'] ?? '成员'))
    : (!empty($_SESSION['member_id'])
        ? (string)($_SESSION['member_name'] ?? ($_SESSION['member_email'] ?? ('成员#' . $_SESSION['member_id'])))
        : '访客');
$actorUser = is_logged_in() ? (string)($_SESSION['admin_user'] ?? '') : '';
$roleBadge = $isSuperAdmin ? '管理员' : ($canManage ? '可编辑' : ($isAuthed ? '协作成员' : '只读浏览'));
$totalBytes = $canManage ? rh_total_bytes() : 0;
$csrf = $canManage ? csrf_token() : '';
$initialManage = $canManage ? strtolower(trim((string)($_GET['manage'] ?? ''))) : '';
$portalLoginUrl = '/login/?redirect=' . rawurlencode(of_safe_redirect((string)($_SERVER['REQUEST_URI'] ?? '/p')) ?: '/p');

// 统计高频标签（前 10 个）用于一键筛选
$tagFreq = [];
foreach ($projects as $p) {
    foreach (array_filter(array_map('trim', explode(',', (string)$p['tags']))) as $tg) {
        $tagFreq[$tg] = ($tagFreq[$tg] ?? 0) + 1;
    }
}
arsort($tagFreq);
$topTags = array_slice(array_keys($tagFreq), 0, 10);

$bootData = [
    'csrf' => $csrf,
    'canManage' => $canManage,
    'isAdmin' => $isSuperAdmin,
    'initialManage' => $initialManage,
    'projects' => $projects,
];
$bootJson = json_encode($bootData, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP);

header('Content-Type: text/html; charset=utf-8');
header('X-Content-Type-Options: nosniff');
?>
<!doctype html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex,nofollow,noarchive,nosnippet,noimageindex">
<title>ProDeck · 项目工作空间</title>
<style>
:root{--bg:#f8fafc;--surface:#ffffff;--fg:#0f172a;--muted:#64748b;--border:#e2e8f0;--accent:#2563eb;--accent-soft:#eff6ff;--ok:#16a34a;--ok-soft:#ecfdf5;--danger:#dc2626;--danger-soft:#fef2f2;--shadow:0 1px 2px rgba(15,23,42,.05)}
*{box-sizing:border-box}
body{margin:0;font-family:system-ui,-apple-system,BlinkMacSystemFont,"Segoe UI",sans-serif;background:var(--bg);color:var(--fg);min-height:100vh}
.pd-top{position:sticky;top:0;z-index:20;height:56px;background:rgba(255,255,255,.92);backdrop-filter:blur(10px);border-bottom:1px solid var(--border);display:flex;align-items:center;justify-content:space-between;padding:0 20px;gap:12px}
.pd-top-l,.pd-top-r{display:flex;align-items:center;gap:10px;min-width:0}
.pd-brand{font-weight:800;font-size:14px;padding:4px 10px;border-radius:8px;background:var(--accent-soft);color:var(--accent);text-decoration:none;letter-spacing:.3px}
.pd-sub{font-size:14px;font-weight:600;color:var(--fg);white-space:nowrap}
.pd-user{display:inline-flex;align-items:center;gap:6px;padding:4px 10px;border-radius:999px;background:#f1f5f9;font-size:12.5px;color:var(--fg)}
.pd-user em{font-style:normal;color:var(--accent);font-weight:600}
.pd-btn{border:1px solid var(--border);background:var(--surface);color:var(--fg);padding:6px 12px;border-radius:8px;font-size:13px;cursor:pointer;text-decoration:none;display:inline-flex;align-items:center;gap:5px;white-space:nowrap;font-weight:500}
.pd-btn:hover{background:#f1f5f9}
.pd-btn.primary{background:var(--accent);color:#fff;border-color:var(--accent)}
.pd-btn.primary:hover{filter:brightness(.95)}
.pd-btn.sm{padding:4px 10px;font-size:12px}
.pd-wrap{max-width:1240px;margin:0 auto;padding:24px 20px 64px}
.pd-hero{display:flex;justify-content:space-between;align-items:flex-end;gap:16px;flex-wrap:wrap;margin-bottom:20px}
.pd-hero h1{margin:0;font-size:24px;letter-spacing:-.3px}
.pd-hero p{margin:6px 0 0;font-size:13.5px;color:var(--muted)}
.pd-toolbar{display:flex;flex-direction:column;gap:10px;margin-bottom:18px}
.pd-row{display:flex;gap:8px;flex-wrap:wrap;align-items:center}
.pd-chip{padding:5px 12px;border:1px solid var(--border);border-radius:999px;background:var(--surface);color:var(--fg);font-size:12.5px;cursor:pointer;transition:.15s}
.pd-chip:hover{border-color:#cbd5e1;background:#f8fafc}
.pd-chip.on{background:var(--accent);color:#fff;border-color:var(--accent)}
.pd-chip.tag{font-size:12px;padding:3px 10px;color:var(--muted)}
.pd-chip.tag.on{background:#0f172a;color:#fff;border-color:#0f172a}
.pd-search{margin-left:auto;min-width:240px;flex:0 1 320px;padding:7px 12px;border:1px solid var(--border);border-radius:9px;font-size:13px;background:var(--surface);outline:none}
.pd-search:focus{border-color:var(--accent);box-shadow:0 0 0 3px rgba(37,99,235,.12)}
.pd-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(320px,1fr));gap:14px}
.pd-card{background:var(--surface);border:1px solid var(--border);border-radius:14px;padding:16px;display:flex;flex-direction:column;gap:10px;box-shadow:var(--shadow);transition:border-color .15s,transform .15s}
.pd-card:hover{border-color:#cbd5e1;transform:translateY(-1px)}
.pd-badges{display:flex;gap:6px;flex-wrap:wrap;align-items:center}
.pd-badge{font-size:11.5px;padding:2px 8px;border-radius:999px;background:#f1f5f9;color:var(--muted);font-weight:500}
.pd-badge.role{background:var(--accent-soft);color:var(--accent)}
.pd-badge.cmt{background:var(--danger-soft);color:var(--danger)}
.pd-title{margin:0;font-size:15.5px;font-weight:700;line-height:1.4}
.pd-title a{color:inherit;text-decoration:none}
.pd-title a:hover{color:var(--accent)}
.pd-desc{font-size:13px;color:var(--muted);line-height:1.5;display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;overflow:hidden}
.pd-tags{display:flex;gap:5px;flex-wrap:wrap}
.pd-tag{font-size:11px;padding:1px 7px;border-radius:6px;background:#f8fafc;border:1px solid var(--border);color:var(--muted)}
.pd-meta{font-size:12px;color:var(--muted);display:flex;gap:8px;flex-wrap:wrap;align-items:center}
.pd-meta code{font-size:11.5px;background:#f1f5f9;padding:1px 6px;border-radius:5px;color:#334155}
.pd-foot{margin-top:auto;padding-top:10px;border-top:1px solid var(--border);display:flex;justify-content:space-between;align-items:center;gap:8px}
.pd-empty{text-align:center;padding:64px 20px;color:var(--muted);background:var(--surface);border:1px dashed var(--border);border-radius:14px}
/* Modal & Slide-over Drawer */
.pd-mask{position:fixed;inset:0;background:rgba(15,23,42,.38);z-index:50;display:none;justify-content:flex-end}
.pd-mask.open{display:flex}
.pd-mask.center{justify-content:center;align-items:center;padding:16px}
.pd-drawer{width:460px;max-width:100vw;height:100%;background:var(--surface);box-shadow:-8px 0 28px rgba(15,23,42,.15);display:flex;flex-direction:column}
.pd-modal{width:500px;max-width:100%;max-height:92vh;overflow:auto;background:var(--surface);border-radius:16px;box-shadow:0 20px 50px rgba(15,23,42,.22);display:flex;flex-direction:column}
.pd-dh{padding:16px 18px;border-bottom:1px solid var(--border);display:flex;justify-content:space-between;align-items:center;gap:10px}
.pd-dh h2{margin:0;font-size:16px}
.pd-db{flex:1;overflow:auto;padding:16px 18px;display:flex;flex-direction:column;gap:16px}
.pd-sec{border:1px solid var(--border);border-radius:12px;padding:14px;display:flex;flex-direction:column;gap:10px}
.pd-sec h3{margin:0;font-size:14px}
.pd-fld{display:flex;flex-direction:column;gap:4px;font-size:12.5px;color:var(--muted)}
.pd-in,.pd-sel{width:100%;padding:8px 10px;border:1px solid var(--border);border-radius:8px;font-size:13px;font-family:inherit;color:var(--fg);background:#fff}
.pd-in:focus,.pd-sel:focus{outline:none;border-color:var(--accent)}
.pd-list-item{display:flex;justify-content:space-between;align-items:center;gap:8px;padding:8px 10px;border:1px solid var(--border);border-radius:8px;font-size:12.5px}
.pd-share-url{font-family:ui-monospace,SFMono-Regular,Menlo,monospace;font-size:11.5px;color:#1e293b;word-break:break-all}
.pd-toast{position:fixed;bottom:20px;left:50%;transform:translateX(-50%);background:#0f172a;color:#fff;padding:9px 18px;border-radius:999px;font-size:13px;opacity:0;pointer-events:none;transition:opacity .2s;z-index:99}
.pd-toast.show{opacity:1}
.pd-toast.err{background:#b91c1c}
@media (max-width:640px){.pd-sub{display:none}.pd-search{min-width:100%;margin-left:0}}
</style>
</head>
<body>
<header class="pd-top">
  <div class="pd-top-l">
    <a class="pd-brand" href="/p">ProDeck</a>
    <span class="pd-sub">项目工作空间</span>
  </div>
  <div class="pd-top-r">
    <span class="pd-user"><?= htmlspecialchars($actorName, ENT_QUOTES, 'UTF-8') ?><?= $actorUser !== '' && $actorUser !== $actorName ? ' (' . htmlspecialchars($actorUser, ENT_QUOTES, 'UTF-8') . ')' : '' ?> · <em><?= htmlspecialchars($roleBadge, ENT_QUOTES, 'UTF-8') ?></em></span>
    <?php if ($canManage): ?>
    <button type="button" class="pd-btn primary" id="pdNewBtn">+ 新建项目</button>
    <?php endif; ?>
    <?php if ($isSuperAdmin): ?>
    <a class="pd-btn" href="/prodeck">后台管理</a>
    <?php endif; ?>
    <?php if ($isAuthed): ?>
    <a class="pd-btn" href="/logout">退出</a>
    <?php else: ?>
    <a class="pd-btn primary" href="<?= htmlspecialchars($portalLoginUrl, ENT_QUOTES, 'UTF-8') ?>">登录以编辑</a>
    <?php endif; ?>
  </div>
</header>

<main class="pd-wrap">
  <div class="pd-hero">
    <div>
      <h1><?= $isAuthed ? '全部有权限的项目' : 'ProDeck 项目目录' ?></h1>
      <p>共 <b id="pdCount"><?= count($projects) ?></b> 个<?= $isAuthed ? '可访问项目' : '免登录可浏览项目 · 浏览无限制，登录团队账号后可编辑与管理' ?><?= $canManage ? ' · 已用空间 ' . number_format($totalBytes / (1024 * 1024), 1) . ' MB / 1,024 MB' : '' ?></p>
    </div>
  </div>

  <div class="pd-toolbar">
    <div class="pd-row">
      <button type="button" class="pd-chip on" data-kind="">全部（<?= count($projects) ?>）</button>
      <button type="button" class="pd-chip" data-kind="dynamic">协作动态</button>
      <button type="button" class="pd-chip" data-kind="static">静态文件</button>
      <button type="button" class="pd-chip" data-kind="archive">ZIP 项目包</button>
      <input id="pdSearch" class="pd-search" type="search" placeholder="搜索项目名称、slug、标签或简介…">
    </div>
    <?php if ($topTags): ?>
    <div class="pd-row">
      <span style="font-size:12px;color:var(--muted)">标签：</span>
      <button type="button" class="pd-chip tag on" data-tag="">不限</button>
      <?php foreach ($topTags as $tg): ?>
      <button type="button" class="pd-chip tag" data-tag="<?= htmlspecialchars(mb_strtolower($tg), ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($tg, ENT_QUOTES, 'UTF-8') ?></button>
      <?php endforeach; ?>
    </div>
    <?php endif; ?>
  </div>

  <div id="pdGrid" class="pd-grid"></div>
  <div id="pdEmpty" class="pd-empty" hidden>没有匹配的项目。</div>
</main>

<!-- 编辑 / 发版 / 分享 侧滑抽屉 -->
<div class="pd-mask" id="pdDrawerMask">
  <div class="pd-drawer" role="dialog" aria-modal="true">
    <div class="pd-dh">
      <h2 id="pdDrawerTitle">项目管理</h2>
      <div style="display:flex;gap:8px;align-items:center">
        <a class="pd-btn sm" id="pdDrawerOpen" href="#" target="_blank" rel="noopener">打开项目 ↗</a>
        <button type="button" class="pd-btn sm" id="pdDrawerClose">关闭</button>
      </div>
    </div>
    <div class="pd-db" id="pdDrawerBody"></div>
  </div>
</div>

<!-- 新建项目弹窗 -->
<div class="pd-mask center" id="pdCreateMask">
  <div class="pd-modal" role="dialog" aria-modal="true">
    <div class="pd-dh">
      <h2>新建 ProDeck 项目</h2>
      <button type="button" class="pd-btn sm" id="pdCreateClose">关闭</button>
    </div>
    <form class="pd-db" id="pdCreateForm">
      <div class="pd-fld"><label>项目标识（Slug，用于 URL /p/&lt;slug&gt;）</label><input class="pd-in" name="slug" placeholder="例如：q2-growth-plan" required pattern="[a-z0-9][a-z0-9._-]{1,78}"></div>
      <div class="pd-fld"><label>项目名称</label><input class="pd-in" name="name" placeholder="项目中文或英文标题" required></div>
      <div class="pd-fld"><label>项目类型</label>
        <select class="pd-sel" name="kind" id="pdNewKind">
          <option value="dynamic">协作动态项目（在线编辑 / 看板 / 待办 / 表单）</option>
          <option value="archive">ZIP 项目包（上传静态站点压缩包）</option>
          <option value="static">静态文件（上传单/多份 HTML、PDF、文档）</option>
        </select>
      </div>
      <div class="pd-fld" id="pdNewTplWrap"><label>动态模板</label>
        <select class="pd-sel" name="template">
          <option value="default">综合协作页（KPI + 待办 + 图表）</option>
          <option value="kanban">项目推进看板（看板 + 清单）</option>
          <option value="intake">需求 / 反馈收集表单</option>
        </select>
      </div>
      <div class="pd-fld"><label>浏览权限（编辑/发版仅限已登录编辑者）</label>
        <select class="pd-sel" name="visibility">
          <option value="public" selected>公开浏览（免登录可看，编辑需登录）</option>
          <option value="members">仅登录成员可见</option>
          <option value="link">凭分享链接可见</option>
          <option value="password">凭访问口令可见</option>
        </select>
      </div>
      <div class="pd-fld"><label>标签（逗号分隔，选填）</label><input class="pd-in" name="tags" placeholder="Moodio, 增长, 协作"></div>
      <div class="pd-fld"><label>简介（选填）</label><input class="pd-in" name="description" placeholder="一句话说明项目用途"></div>
      <div style="display:flex;justify-content:flex-end;gap:8px;padding-top:4px">
        <button type="button" class="pd-btn" id="pdCreateCancel">取消</button>
        <button type="submit" class="pd-btn primary">立即创建</button>
      </div>
    </form>
  </div>
</div>

<div class="pd-toast" id="pdToast"></div>

<script>
(function(){
  var BOOT = <?= $bootJson ?>;
  var projects = BOOT.projects || [];
  var filterKind = '';
  var filterTag = '';
  var activeSlug = '';

  function esc(s){
    return String(s == null ? '' : s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');
  }
  function fmtKb(bytes){
    var b = Number(bytes || 0);
    if (b >= 1048576) return (b / 1048576).toFixed(2) + ' MB';
    return (b / 1024).toFixed(1) + ' KB';
  }
  var toastTimer = null;
  function toast(msg, isErr){
    var el = document.getElementById('pdToast');
    el.textContent = msg;
    el.className = 'pd-toast show' + (isErr ? ' err' : '');
    clearTimeout(toastTimer);
    toastTimer = setTimeout(function(){ el.className = 'pd-toast'; }, 2800);
  }
  function roleText(r){
    return {owner:'管理员', editor:'可编辑', commenter:'可评论', viewer:'只读'}[r] || r;
  }
  function apiJson(action, payload, slug){
    var body = Object.assign({action: action}, payload || {});
    if (slug) body.slug = slug;
    return fetch('/api/prodeck', {
      method: 'POST',
      headers: {'Content-Type': 'application/json', 'X-CSRF-Token': BOOT.csrf},
      body: JSON.stringify(body)
    }).then(function(r){ return r.json(); });
  }

  function renderGrid(){
    var q = (document.getElementById('pdSearch').value || '').trim().toLowerCase();
    var list = projects.filter(function(p){
      if (filterKind && p.kind !== filterKind) return false;
      if (filterTag) {
        var tags = (p.tags || '').split(',').map(function(t){ return t.trim().toLowerCase(); });
        if (tags.indexOf(filterTag) === -1) return false;
      }
      if (q) {
        var hay = (p.name + ' ' + p.slug + ' ' + p.tags + ' ' + p.description).toLowerCase();
        if (hay.indexOf(q) === -1) return false;
      }
      return true;
    });
    document.getElementById('pdCount').textContent = list.length;
    var grid = document.getElementById('pdGrid');
    var empty = document.getElementById('pdEmpty');
    if (!list.length) {
      grid.innerHTML = '';
      empty.hidden = false;
      return;
    }
    empty.hidden = true;
    grid.innerHTML = list.map(function(p){
      var tags = (p.tags || '').split(',').map(function(t){ return t.trim(); }).filter(Boolean);
      var url = '/p/' + encodeURIComponent(p.slug);
      return '<article class="pd-card">'
        + '<div class="pd-badges">'
        +   '<span class="pd-badge">' + esc(p.kind) + '</span>'
        +   (p.version ? '<span class="pd-badge">v' + esc(p.version) + '</span>' : '')
        +   '<span class="pd-badge">' + esc(p.visibility) + '</span>'
        +   '<span class="pd-badge role">' + esc(roleText(p.role)) + '</span>'
        +   (p.open_comments > 0 ? '<span class="pd-badge cmt">' + esc(p.open_comments) + ' 条待处理</span>' : '')
        + '</div>'
        + '<h3 class="pd-title"><a href="' + url + '">' + esc(p.name) + '</a></h3>'
        + (p.description ? '<div class="pd-desc">' + esc(p.description) + '</div>' : '')
        + (tags.length ? '<div class="pd-tags">' + tags.slice(0, 5).map(function(t){ return '<span class="pd-tag">' + esc(t) + '</span>'; }).join('') + '</div>' : '')
        + '<div class="pd-meta">'
        +   '<code>/p/' + esc(p.slug) + '</code>'
        +   (p.version ? '<span>' + esc(p.file_count) + ' 文件 · ' + fmtKb(p.bytes) + '</span>' : '<span>尚未发版</span>')
        + '</div>'
        + '<div class="pd-foot">'
        +   '<a class="pd-btn primary sm" href="' + url + '">打开项目 →</a>'
        +   (BOOT.canManage ? '<button type="button" class="pd-btn sm" data-manage="' + esc(p.slug) + '">编辑 / 发版</button>' : '')
        + '</div>'
        + '</article>';
    }).join('');

    grid.querySelectorAll('[data-manage]').forEach(function(btn){
      btn.addEventListener('click', function(){ openDrawer(btn.getAttribute('data-manage')); });
    });
  }

  function reloadProjects(cb){
    fetch('/api/prodeck?action=list').then(function(r){ return r.json(); }).then(function(d){
      if (d && d.ok) {
        projects = d.projects || [];
        renderGrid();
        if (cb) cb();
      }
    });
  }

  function openDrawer(slug){
    if (!BOOT.canManage) return;
    activeSlug = slug;
    var mask = document.getElementById('pdDrawerMask');
    var body = document.getElementById('pdDrawerBody');
    document.getElementById('pdDrawerTitle').textContent = '加载中…';
    document.getElementById('pdDrawerOpen').href = '/p/' + encodeURIComponent(slug);
    body.innerHTML = '<div style="padding:24px;color:var(--muted)">正在加载项目详情…</div>';
    mask.classList.add('open');

    fetch('/api/prodeck?action=detail&slug=' + encodeURIComponent(slug))
      .then(function(r){ return r.json(); })
      .then(function(d){
        if (!d || !d.ok) {
          body.innerHTML = '<div style="color:var(--danger)">' + esc((d && d.error) || '加载失败') + '</div>';
          return;
        }
        renderDrawerContent(d);
      }).catch(function(){
        body.innerHTML = '<div style="color:var(--danger)">网络错误，请重试</div>';
      });
  }

  function renderDrawerContent(d){
    var p = d.project;
    var versions = d.versions || [];
    var shares = d.shares || [];
    document.getElementById('pdDrawerTitle').textContent = p.name;
    var body = document.getElementById('pdDrawerBody');

    var html = '';
    // 1. 基本信息与浏览/编辑权限
    html += '<form class="pd-sec" id="pdEditMetaForm">'
      + '<h3>项目信息与浏览/编辑权限</h3>'
      + '<div style="font-size:12px;color:var(--muted)">编辑权限固定仅限已登录且具编辑权的成员；下方控制浏览访问门槛。</div>'
      + '<div class="pd-fld"><label>项目名称</label><input class="pd-in" name="name" value="' + esc(p.name) + '" required></div>'
      + '<div class="pd-fld"><label>标签（逗号分隔）</label><input class="pd-in" name="tags" value="' + esc(p.tags) + '"></div>'
      + '<div class="pd-fld"><label>简介</label><input class="pd-in" name="description" value="' + esc(p.description) + '"></div>'
      + '<div class="pd-fld"><label>浏览权限</label><select class="pd-sel" name="visibility">'
      +   ['public:公开浏览（免登录可看，编辑需登录）','members:仅登录成员可看','link:凭分享链接可看','password:访问口令可看'].map(function(opt){
            var kv = opt.split(':');
            return '<option value="' + kv[0] + '"' + (p.visibility === kv[0] ? ' selected' : '') + '>' + kv[1] + '</option>';
          }).join('')
      + '</select></div>'
      + '<div class="pd-fld"><label>访问口令（仅口令模式，留空不改）</label><input class="pd-in" name="password" type="password" placeholder="留空保持不变"></div>'
      + '<div><button type="submit" class="pd-btn primary sm">保存修改</button></div>'
      + '</form>';

    // 2. 发布新版本（静态/ZIP）或引导进入在线编辑（动态）
    if (p.kind !== 'dynamic') {
      html += '<form class="pd-sec" id="pdPublishForm">'
        + '<h3>发布新版本</h3>'
        + '<div class="pd-fld"><label>上传 ZIP 项目包（≤50 MB）</label><input type="file" name="zip" accept=".zip"></div>'
        + '<div class="pd-fld"><label>或上传静态文件（可多选，ZIP 优先）</label><input type="file" name="files[]" multiple></div>'
        + '<div class="pd-fld"><label>版本说明</label><input class="pd-in" name="note" placeholder="本次更新要点"></div>'
        + '<div><button type="submit" class="pd-btn primary sm">上传并发布</button></div>'
        + '</form>';
    } else {
      html += '<div class="pd-sec"><h3>在线内容编辑</h3>'
        + '<div style="font-size:13px;color:var(--muted)">动态协作项目支持在项目页右上角点击「✏️ 编辑模式」直接在线编辑模块与看板。</div>'
        + '<div><a class="pd-btn primary sm" href="/p/' + encodeURIComponent(p.slug) + '">进入协作编辑 →</a></div></div>';
    }

    // 3. 分享链接
    html += '<div class="pd-sec"><h3>对外分享链接</h3>'
      + '<form id="pdShareForm" style="display:flex;gap:8px">'
      +   '<input class="pd-in" name="note" placeholder="备注（如：发给客户评审）">'
      +   '<button type="submit" class="pd-btn sm">生成链接</button>'
      + '</form>'
      + (shares.length
          ? shares.map(function(s){
              return '<div class="pd-list-item">'
                + '<div style="min-width:0"><div class="pd-share-url">' + esc(s.url) + '</div>'
                + (s.note ? '<div style="font-size:11.5px;color:var(--muted);margin-top:2px">' + esc(s.note) + '</div>' : '')
                + '</div>'
                + '<button type="button" class="pd-btn sm" data-copy="' + esc(s.url) + '">复制</button>'
                + '</div>';
            }).join('')
          : '<div style="font-size:12.5px;color:var(--muted)">暂无分享链接</div>')
      + '</div>';

    // 4. 版本历史
    if (versions.length) {
      html += '<div class="pd-sec"><h3>版本历史（' + versions.length + '）</h3>'
        + versions.slice(0, 12).map(function(v){
            return '<div class="pd-list-item">'
              + '<div><b>v' + esc(v.version) + '</b> '
              +   (v.status === 'active' ? '<span class="pd-badge role">当前</span> ' : '')
              +   '<span style="color:var(--muted)">' + esc(v.note || v.entry) + '</span>'
              +   '<div style="font-size:11.5px;color:var(--muted);margin-top:2px">' + esc(v.file_count) + ' 文件 · ' + fmtKb(v.bytes) + ' · ' + esc(v.created_by) + ' · ' + esc(v.created_at) + '</div>'
              + '</div>'
              + (v.status !== 'active' ? '<button type="button" class="pd-btn sm" data-act-ver="' + esc(v.version) + '">切换</button>' : '')
              + '</div>';
          }).join('')
        + '</div>';
    }

    body.innerHTML = html;

    // 绑定事件
    var metaForm = document.getElementById('pdEditMetaForm');
    if (metaForm) {
      metaForm.addEventListener('submit', function(e){
        e.preventDefault();
        var fd = new FormData(metaForm);
        apiJson('project_update', {
          name: fd.get('name'),
          tags: fd.get('tags'),
          description: fd.get('description'),
          visibility: fd.get('visibility'),
          password: fd.get('password')
        }, p.slug).then(function(r){
          if (r && r.ok) {
            toast('项目信息已保存');
            reloadProjects();
            openDrawer(p.slug);
          } else {
            toast((r && r.error) || '保存失败', true);
          }
        });
      });
    }

    var pubForm = document.getElementById('pdPublishForm');
    if (pubForm) {
      pubForm.addEventListener('submit', function(e){
        e.preventDefault();
        var fd = new FormData(pubForm);
        fd.append('action', 'project_publish');
        fd.append('slug', p.slug);
        fd.append('_csrf_token', BOOT.csrf);
        var btn = pubForm.querySelector('button[type="submit"]');
        btn.disabled = true; btn.textContent = '上传中…';
        fetch('/api/prodeck', {method: 'POST', headers: {'X-CSRF-Token': BOOT.csrf}, body: fd})
          .then(function(r){ return r.json(); })
          .then(function(r){
            btn.disabled = false; btn.textContent = '上传并发布';
            if (r && r.ok) {
              toast('已发布 v' + r.version);
              reloadProjects();
              openDrawer(p.slug);
            } else {
              toast((r && r.error) || '发布失败', true);
            }
          }).catch(function(){
            btn.disabled = false; btn.textContent = '上传并发布';
            toast('上传失败，请检查文件大小与网络', true);
          });
      });
    }

    var shareForm = document.getElementById('pdShareForm');
    if (shareForm) {
      shareForm.addEventListener('submit', function(e){
        e.preventDefault();
        var fd = new FormData(shareForm);
        apiJson('share_create', {note: fd.get('note')}, p.slug).then(function(r){
          if (r && r.ok) {
            if (navigator.clipboard && r.url) navigator.clipboard.writeText(r.url).catch(function(){});
            toast('分享链接已生成并复制');
            openDrawer(p.slug);
          } else {
            toast((r && r.error) || '生成失败', true);
          }
        });
      });
    }

    body.querySelectorAll('[data-copy]').forEach(function(b){
      b.addEventListener('click', function(){
        var u = b.getAttribute('data-copy') || '';
        if (navigator.clipboard) navigator.clipboard.writeText(u);
        toast('已复制分享链接');
      });
    });

    body.querySelectorAll('[data-act-ver]').forEach(function(b){
      b.addEventListener('click', function(){
        var ver = Number(b.getAttribute('data-act-ver') || 0);
        apiJson('project_activate', {version: ver}, p.slug).then(function(r){
          if (r && r.ok) {
            toast('已切换至 v' + ver);
            reloadProjects();
            openDrawer(p.slug);
          } else {
            toast((r && r.error) || '切换失败', true);
          }
        });
      });
    });
  }

  // 顶部筛选与搜索绑定
  document.querySelectorAll('[data-kind]').forEach(function(b){
    b.addEventListener('click', function(){
      document.querySelectorAll('[data-kind]').forEach(function(x){ x.classList.remove('on'); });
      b.classList.add('on');
      filterKind = b.getAttribute('data-kind') || '';
      renderGrid();
    });
  });
  document.querySelectorAll('[data-tag]').forEach(function(b){
    b.addEventListener('click', function(){
      document.querySelectorAll('[data-tag]').forEach(function(x){ x.classList.remove('on'); });
      b.classList.add('on');
      filterTag = b.getAttribute('data-tag') || '';
      renderGrid();
    });
  });
  document.getElementById('pdSearch').addEventListener('input', renderGrid);

  // 抽屉关闭
  var drawerMask = document.getElementById('pdDrawerMask');
  document.getElementById('pdDrawerClose').addEventListener('click', function(){ drawerMask.classList.remove('open'); });
  drawerMask.addEventListener('click', function(e){ if (e.target === drawerMask) drawerMask.classList.remove('open'); });

  // 新建项目弹窗
  var createMask = document.getElementById('pdCreateMask');
  var newBtn = document.getElementById('pdNewBtn');
  if (newBtn) {
    newBtn.addEventListener('click', function(){ createMask.classList.add('open'); });
  }
  ['pdCreateClose', 'pdCreateCancel'].forEach(function(id){
    document.getElementById(id).addEventListener('click', function(){ createMask.classList.remove('open'); });
  });
  createMask.addEventListener('click', function(e){ if (e.target === createMask) createMask.classList.remove('open'); });
  document.getElementById('pdNewKind').addEventListener('change', function(){
    document.getElementById('pdNewTplWrap').style.display = this.value === 'dynamic' ? '' : 'none';
  });
  document.getElementById('pdCreateForm').addEventListener('submit', function(e){
    e.preventDefault();
    var fd = new FormData(this);
    var slug = String(fd.get('slug') || '').trim().toLowerCase();
    var kind = String(fd.get('kind') || 'dynamic');
    apiJson('project_create', {
      slug: slug,
      name: fd.get('name'),
      kind: kind,
      template: fd.get('template'),
      visibility: fd.get('visibility'),
      tags: fd.get('tags'),
      description: fd.get('description')
    }).then(function(r){
      if (r && r.ok) {
        createMask.classList.remove('open');
        toast('项目已创建');
        if (kind === 'dynamic') {
          location.href = '/p/' + encodeURIComponent(slug);
        } else {
          reloadProjects(function(){ openDrawer(slug); });
        }
      } else {
        toast((r && r.error) || '创建失败', true);
      }
    });
  });

  renderGrid();
  if (BOOT.initialManage && BOOT.canManage) {
    openDrawer(BOOT.initialManage);
  }
})();
</script>
</body>
</html>
