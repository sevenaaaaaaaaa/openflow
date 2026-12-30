<?php
declare(strict_types=1);
/**
 * ProDeck 前台项目工作空间目录页（/p）
 *
 * - 超级管理员（Seven）：拥有全部管理入口，可一键进入后台角色/设备/审计治理
 * - 协作编辑者：管理项目元信息、版本历史、受限分享设置与安全防护
 * - 观察员（如 Mo1Z~Mo4Y）：严格只读视图，仅可见显式授权项目，展示已绑定设备状态
 */

header('Cache-Control: private, no-store, no-cache, must-revalidate');
header('Pragma: no-cache');
header('Vary: Cookie, Accept');
header('X-Robots-Tag: noindex, nofollow, noarchive, nosnippet, noimageindex, noai, noimageai');

$isAuthed = is_logged_in() || !empty($_SESSION['member_id']);
$isSuperAdmin = pd_is_super_admin();
$isObserverUser = is_logged_in() && pd_is_observer_account();
$canManage = pd_can_manage() && !$isObserverUser;
$projects = pd_accessible_projects();

$actorName = is_logged_in()
    ? (string)($_SESSION['admin_name'] ?? ($_SESSION['admin_user'] ?? '成员'))
    : (!empty($_SESSION['member_id'])
        ? (string)($_SESSION['member_name'] ?? ($_SESSION['member_email'] ?? ('成员#' . $_SESSION['member_id'])))
        : '访客');
$actorUser = is_logged_in() ? (string)($_SESSION['admin_user'] ?? '') : '';
$roleBadge = $isSuperAdmin ? '超级管理员' : ($isObserverUser ? '观察员（高密只读）' : ($canManage ? '协作编辑者' : ($isAuthed ? '协作成员' : '只读浏览')));
$boundDevLabel = '';
if ($isObserverUser && $actorUser !== '') {
    $bRow = pd_device_binding_get($actorUser);
    if ($bRow && !empty($bRow['device_name'])) {
        $boundDevLabel = (string)$bRow['device_name'] . ' · ' . (string)$bRow['browser_name'];
    }
}
$totalBytes = $canManage ? rh_total_bytes() : 0;
$quotaMb = (int)round(RH_QUOTA_BYTES / (1024 * 1024));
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
    'isObserver' => $isObserverUser,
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
.pd-user.obs em{color:#b91c1c}
.pd-btn{border:1px solid var(--border);background:var(--surface);color:var(--fg);padding:6px 12px;border-radius:8px;font-size:13px;cursor:pointer;text-decoration:none;display:inline-flex;align-items:center;gap:5px;white-space:nowrap;font-weight:500}
.pd-btn:hover{background:#f1f5f9}
.pd-btn.primary{background:var(--accent);color:#fff;border-color:var(--accent)}
.pd-btn.primary:hover{filter:brightness(.95)}
.pd-btn.danger{color:var(--danger);border-color:#fecaca}
.pd-btn.sm{padding:4px 10px;font-size:12px}
.pd-wrap{max-width:1240px;margin:0 auto;padding:24px 20px 64px}
.pd-hero{display:flex;justify-content:space-between;align-items:flex-end;gap:16px;flex-wrap:wrap;margin-bottom:20px}
.pd-hero h1{margin:0;font-size:24px;letter-spacing:-.3px}
.pd-hero p{margin:6px 0 0;font-size:13.5px;color:var(--muted)}
.pd-notice{margin-bottom:16px;padding:10px 14px;border-radius:10px;background:#fef2f2;border:1px solid #fecaca;color:#991b1b;font-size:13px;line-height:1.55}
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
.pd-badge.ok{background:var(--ok-soft);color:var(--ok)}
.pd-badge.cmt,.pd-badge.sec{background:var(--danger-soft);color:var(--danger)}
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
.pd-drawer{width:540px;max-width:100vw;height:100%;background:var(--surface);box-shadow:-8px 0 28px rgba(15,23,42,.15);display:flex;flex-direction:column}
.pd-modal{width:500px;max-width:100%;max-height:92vh;overflow:auto;background:var(--surface);border-radius:16px;box-shadow:0 20px 50px rgba(15,23,42,.22);display:flex;flex-direction:column}
.pd-dh{padding:16px 18px;border-bottom:1px solid var(--border);display:flex;justify-content:space-between;align-items:center;gap:10px}
.pd-dh h2{margin:0;font-size:16px}
.pd-db{flex:1;overflow:auto;padding:16px 18px;display:flex;flex-direction:column;gap:16px}
.pd-sec{border:1px solid var(--border);border-radius:12px;padding:14px;display:flex;flex-direction:column;gap:10px}
.pd-sec h3{margin:0;font-size:14px;display:flex;justify-content:space-between;align-items:center}
.pd-fld{display:flex;flex-direction:column;gap:4px;font-size:12.5px;color:var(--muted)}
.pd-grid2{display:grid;grid-template-columns:1fr 1fr;gap:8px}
.pd-chk{display:flex;align-items:center;gap:6px;font-size:12.5px;color:var(--fg);cursor:pointer}
.pd-in,.pd-sel{width:100%;padding:7px 10px;border:1px solid var(--border);border-radius:8px;font-size:13px;font-family:inherit;color:var(--fg);background:#fff}
.pd-in:focus,.pd-sel:focus{outline:none;border-color:var(--accent)}
.pd-list-item{display:flex;justify-content:space-between;align-items:flex-start;gap:8px;padding:9px 10px;border:1px solid var(--border);border-radius:8px;font-size:12.5px}
.pd-share-url{font-family:ui-monospace,SFMono-Regular,Menlo,monospace;font-size:11.5px;color:#1e293b;word-break:break-all}
.pd-toast{position:fixed;bottom:20px;left:50%;transform:translateX(-50%);background:#0f172a;color:#fff;padding:9px 18px;border-radius:999px;font-size:13px;opacity:0;pointer-events:none;transition:opacity .2s;z-index:99}
.pd-toast.show{opacity:1}
.pd-toast.err{background:#b91c1c}
@media (max-width:640px){.pd-sub{display:none}.pd-search{min-width:100%;margin-left:0}.pd-grid2{grid-template-columns:1fr}}
</style>
</head>
<body>
<header class="pd-top">
  <div class="pd-top-l">
    <a class="pd-brand" href="/p">ProDeck</a>
    <span class="pd-sub">项目工作空间</span>
  </div>
  <div class="pd-top-r">
    <span class="pd-user <?= $isObserverUser ? 'obs' : '' ?>"><?= htmlspecialchars($actorName, ENT_QUOTES, 'UTF-8') ?><?= $actorUser !== '' && $actorUser !== $actorName ? ' (' . htmlspecialchars($actorUser, ENT_QUOTES, 'UTF-8') . ')' : '' ?> · <em><?= htmlspecialchars($roleBadge, ENT_QUOTES, 'UTF-8') ?></em></span>
    <?php if ($canManage): ?>
    <button type="button" class="pd-btn primary" id="pdNewBtn">+ 新建项目</button>
    <?php endif; ?>
    <?php if ($isSuperAdmin): ?>
    <a class="pd-btn" href="/prodeck?tab=roles">角色与设备治理</a>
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
  <?php if ($isObserverUser): ?>
  <div class="pd-notice">
    <b>🔒 观察员安全须知：</b>本账号已启用首次登录设备与浏览器绑定<?= $boundDevLabel !== '' ? ('（当前绑定：<b>' . htmlspecialchars($boundDevLabel, ENT_QUOTES, 'UTF-8') . '</b>）') : '' ?>；更换设备或浏览器登录将立即销毁当前登录权限。页面内容禁止导出（PDF / HTML / PNG）、禁止打印、禁止抓取，且转发当前页随机参数链接给其他设备会自动失效。
  </div>
  <?php endif; ?>

  <div class="pd-hero">
    <div>
      <h1><?= $isObserverUser ? '我的授权日报与观察项目' : ($isAuthed ? '全部有权限的项目' : 'ProDeck 项目目录') ?></h1>
      <p>共 <b id="pdCount"><?= count($projects) ?></b> 个<?= $isAuthed ? '可访问项目' : '免登录可浏览项目 · 浏览无限制，登录团队账号后可编辑与管理' ?><?= $canManage ? ' · 已用空间 ' . number_format($totalBytes / (1024 * 1024), 1) . ' MB / ' . number_format($quotaMb) . ' MB' : '' ?></p>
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

<!-- 编辑 / 发版 / 高级分享设置 / 版本历史 / 安全策略 侧滑抽屉 -->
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
  function roleText(r, pr){
    if (pr === 'super_admin') return '超级管理员';
    return {owner:'项目管理员', editor:'协作编辑', commenter:'可评论', viewer:'只读', observer:'观察员'}[r] || r;
  }
  function shareStatusBadge(st){
    var map = {active:['生效中','ok'], expired:['已过期','sec'], exhausted:['次数已满','sec'], revoked:['已吊销','sec']};
    var x = map[st] || [st, ''];
    return '<span class="pd-badge ' + x[1] + '">' + x[0] + '</span>';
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
      var prot = p.protection || {};
      var isProtected = !!(prot.no_export || prot.bind_page_device || p.is_observer);
      return '<article class="pd-card">'
        + '<div class="pd-badges">'
        +   '<span class="pd-badge">' + esc(p.kind) + '</span>'
        +   (p.version ? '<span class="pd-badge">v' + esc(p.version) + '</span>' : '')
        +   '<span class="pd-badge">' + esc(p.visibility) + '</span>'
        +   '<span class="pd-badge ' + (p.role === 'observer' ? 'sec' : 'role') + '">' + esc(roleText(p.role, p.prodeck_role)) + '</span>'
        +   (isProtected ? '<span class="pd-badge sec">🔒 防泄漏</span>' : '')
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
        +   (BOOT.canManage ? '<button type="button" class="pd-btn sm" data-manage="' + esc(p.slug) + '">管理 / 分享 / 版本</button>' : '')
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

  function calcExpiry(preset, customVal){
    if (preset === 'custom') return customVal || '';
    var hours = Number(preset || 0);
    if (!hours) return '';
    var dt = new Date(Date.now() + hours * 3600 * 1000);
    function pad(n){ return n < 10 ? '0' + n : '' + n; }
    return dt.getFullYear() + '-' + pad(dt.getMonth()+1) + '-' + pad(dt.getDate()) + ' ' + pad(dt.getHours()) + ':' + pad(dt.getMinutes()) + ':' + pad(dt.getSeconds());
  }

  function renderDrawerContent(d){
    var p = d.project;
    var prot = p.protection || {};
    var versions = d.versions || [];
    var shares = d.shares || [];
    var collabs = d.collaborators || [];
    document.getElementById('pdDrawerTitle').textContent = p.name;
    var body = document.getElementById('pdDrawerBody');

    var verOpts = versions.map(function(v){
      return '<option value="' + v.version + '">v' + v.version + (v.status === 'active' ? '（当前最新）' : '') + ' · ' + esc((v.note || v.created_at || '').slice(0, 24)) + '</option>';
    }).join('');

    var html = '';
    // 1. 高级分享设置（版本锁定 / 过期 / 次数 / 设备数 / 跨设备吊销 / 角色 / 防导出）
    html += '<div class="pd-sec"><h3>对外分享与限制设置</h3>'
      + '<form id="pdShareForm" style="display:flex;flex-direction:column;gap:8px">'
      +   '<div class="pd-grid2">'
      +     '<div class="pd-fld"><label>分享备注</label><input class="pd-in" name="note" placeholder="如：发给合作方评审"></div>'
      +     '<div class="pd-fld"><label>访问角色</label><select class="pd-sel" name="allowed_role">'
      +       '<option value="observer">观察员（高密只读/防导出打印）</option>'
      +       '<option value="viewer" selected>普通查看者（只读）</option>'
      +       '<option value="commenter">批注协作者（可评论）</option>'
      +     '</select></div>'
      +   '</div>'
      +   '<div class="pd-grid2">'
      +     '<div class="pd-fld"><label>版本范围</label><select class="pd-sel" name="version_mode" id="pdShareVerMode">'
      +       '<option value="latest">始终跟随最新版本</option>'
      +       '<option value="pinned">锁定到指定历史版本</option>'
      +     '</select></div>'
      +     '<div class="pd-fld" id="pdSharePinWrap" style="display:none"><label>选择锁定版本</label><select class="pd-sel" name="pinned_version" id="pdSharePinVer">' + verOpts + '</select></div>'
      +   '</div>'
      +   '<div class="pd-grid2">'
      +     '<div class="pd-fld"><label>过期时间</label><select class="pd-sel" name="exp_preset" id="pdShareExpPreset">'
      +       '<option value="">永不过期</option><option value="1">1 小时后过期</option><option value="24">24 小时后过期</option><option value="168">7 天后过期</option><option value="720">30 天后过期</option><option value="custom">自定义日期时间</option>'
      +     '</select></div>'
      +     '<div class="pd-fld" id="pdShareExpCustomWrap" style="display:none"><label>自定义过期时间</label><input class="pd-in" type="datetime-local" name="exp_custom"></div>'
      +   '</div>'
      +   '<div class="pd-grid2">'
      +     '<div class="pd-fld"><label>最大浏览次数（0=不限）</label><input class="pd-in" type="number" min="0" name="max_views" value="0"></div>'
      +     '<div class="pd-fld"><label>允许绑定设备数（1=单设备锁, 0=不限）</label><input class="pd-in" type="number" min="0" name="max_devices" value="1"></div>'
      +   '</div>'
      +   '<div class="pd-grid2">'
      +     '<div class="pd-fld"><label>独立访问口令（留空不设）</label><input class="pd-in" type="password" name="passcode" placeholder="选填二次口令"></div>'
      +     '<div class="pd-fld"><label>自定义水印文案（选填）</label><input class="pd-in" name="watermark_text" placeholder="留空则自动带访问者与时间"></div>'
      +   '</div>'
      +   '<div style="display:flex;flex-wrap:wrap;gap:10px;padding:4px 0">'
      +     '<label class="pd-chk"><input type="checkbox" name="revoke_on_device_mismatch" value="1" checked> 跨设备访问立即吊销</label>'
      +     '<label class="pd-chk"><input type="checkbox" name="require_login" value="1"> 要求登录账号</label>'
      +     '<label class="pd-chk"><input type="checkbox" name="no_export" value="1" checked> 禁导出 PDF/HTML/PNG</label>'
      +     '<label class="pd-chk"><input type="checkbox" name="no_print" value="1" checked> 禁打印</label>'
      +     '<label class="pd-chk"><input type="checkbox" name="no_copy" value="1" checked> 禁复制抓取</label>'
      +     '<label class="pd-chk"><input type="checkbox" name="watermark_enabled" value="1" checked> 动态水印</label>'
      +   '</div>'
      +   '<div><button type="submit" class="pd-btn primary sm">生成受限分享链接</button></div>'
      + '</form>'
      + (shares.length
          ? shares.map(function(s){
              var verTag = s.version_mode === 'pinned' ? ('锁定 v' + s.pinned_version) : '始终最新';
              var viewTxt = '浏览 ' + s.view_count + (s.max_views > 0 ? (' / ' + s.max_views) : ' / 不限');
              var devTxt = '设备 ' + (s.bound_devices ? s.bound_devices.length : 0) + (s.max_devices > 0 ? (' / ' + s.max_devices) : ' / 不限');
              var devDetails = (s.bound_devices || []).map(function(d){ return esc(d.device_name + ' · ' + d.browser_name); }).join('；');
              return '<div class="pd-list-item">'
                + '<div style="min-width:0;flex:1">'
                +   '<div class="pd-badges" style="margin-bottom:4px">'
                +     shareStatusBadge(s.status)
                +     '<span class="pd-badge">' + esc(verTag) + '</span>'
                +     '<span class="pd-badge">' + esc(viewTxt) + '</span>'
                +     '<span class="pd-badge">' + esc(devTxt) + '</span>'
                +     (s.expires_at ? '<span class="pd-badge">止 ' + esc(s.expires_at.slice(0, 16)) + '</span>' : '<span class="pd-badge">永不过期</span>')
                +     (s.require_login ? '<span class="pd-badge sec">需登录</span>' : '')
                +     (s.has_passcode ? '<span class="pd-badge sec">口令</span>' : '')
                +   '</div>'
                +   '<div class="pd-share-url">' + esc(s.url) + '</div>'
                +   (s.note ? '<div style="font-size:11.5px;color:var(--muted);margin-top:2px">备注：' + esc(s.note) + '</div>' : '')
                +   (devDetails ? '<div style="font-size:11.5px;color:var(--muted);margin-top:2px">已绑设备：' + devDetails + '</div>' : '')
                +   (s.revoked_reason ? '<div style="font-size:11.5px;color:var(--danger);margin-top:2px">失效原因：' + esc(s.revoked_reason) + '</div>' : '')
                + '</div>'
                + '<div style="display:flex;flex-direction:column;gap:4px">'
                +   '<button type="button" class="pd-btn sm" data-copy="' + esc(s.url) + '">复制</button>'
                +   (s.status === 'active' ? '<button type="button" class="pd-btn sm danger" data-revoke-share="' + s.id + '">吊销</button>' : '')
                + '</div>'
                + '</div>';
            }).join('')
          : '<div style="font-size:12.5px;color:var(--muted)">暂无分享链接</div>')
      + '</div>';

    // 2. 版本历史（支持预览、回滚与一键锁定分享该版本）
    if (versions.length) {
      html += '<div class="pd-sec"><h3>版本历史（共 ' + versions.length + ' 版）</h3>'
        + versions.slice(0, 20).map(function(v){
            return '<div class="pd-list-item">'
              + '<div><b>v' + esc(v.version) + '</b> '
              +   (v.status === 'active' ? '<span class="pd-badge role">当前生效</span> ' : '')
              +   (v.pinned_shares > 0 ? '<span class="pd-badge ok">' + v.pinned_shares + ' 条分享锁定</span> ' : '')
              +   '<span style="color:var(--muted)">' + esc(v.note || v.entry) + '</span>'
              +   '<div style="font-size:11.5px;color:var(--muted);margin-top:2px">' + esc(v.file_count) + ' 文件 · ' + fmtKb(v.bytes) + ' · ' + esc(v.created_by) + ' · ' + esc(v.created_at) + '</div>'
              + '</div>'
              + '<div style="display:flex;gap:4px;flex-wrap:wrap;justify-content:flex-end">'
              +   '<a class="pd-btn sm" href="/p/' + encodeURIComponent(p.slug) + '/v' + v.version + '" target="_blank">预览</a>'
              +   '<button type="button" class="pd-btn sm" data-pin-share="' + v.version + '">分享此版</button>'
              +   (v.status !== 'active' ? '<button type="button" class="pd-btn sm" data-act-ver="' + esc(v.version) + '">设为当前</button>' : '')
              + '</div>'
              + '</div>';
          }).join('')
        + '</div>';
    }

    // 3. 项目级安全与内容防泄漏策略（超管/项目管理员）
    if (BOOT.isAdmin) {
      html += '<form class="pd-sec" id="pdProtForm"><h3>项目安全与内容防泄漏策略</h3>'
        + '<div style="display:flex;flex-wrap:wrap;gap:10px">'
        +   '<label class="pd-chk"><input type="checkbox" name="no_export" value="1"' + (prot.no_export ? ' checked' : '') + '> 禁止导出 PDF/HTML/PNG</label>'
        +   '<label class="pd-chk"><input type="checkbox" name="no_print" value="1"' + (prot.no_print ? ' checked' : '') + '> 禁止打印</label>'
        +   '<label class="pd-chk"><input type="checkbox" name="no_copy" value="1"' + (prot.no_copy ? ' checked' : '') + '> 禁止复制与右键</label>'
        +   '<label class="pd-chk"><input type="checkbox" name="anti_scrape" value="1"' + (prot.anti_scrape ? ' checked' : '') + '> 禁止爬虫与抓取</label>'
        +   '<label class="pd-chk"><input type="checkbox" name="bind_page_device" value="1"' + (prot.bind_page_device ? ' checked' : '') + '> 随机参数链接跨设备失效</label>'
        +   '<label class="pd-chk"><input type="checkbox" name="watermark" value="1"' + (prot.watermark ? ' checked' : '') + '> 强制动态水印</label>'
        +   '<label class="pd-chk"><input type="checkbox" name="restrict_observers" value="1"' + (prot.restrict_observers ? ' checked' : '') + '> 仅显式授权成员可看</label>'
        + '</div>'
        + '<div class="pd-grid2">'
        +   '<div class="pd-fld"><label>历史版本保留上限（0=不限，建议日报 30）</label><input class="pd-in" type="number" min="0" max="365" name="max_keep_versions" value="' + esc(prot.max_keep_versions || 0) + '"></div>'
        +   '<div class="pd-fld"><label>默认水印文案（留空自动含账号与时间）</label><input class="pd-in" name="watermark_text" value="' + esc(prot.watermark_text || '') + '"></div>'
        + '</div>'
        + '<div><button type="submit" class="pd-btn primary sm">保存安全策略</button></div>'
        + '</form>';
    }

    // 4. 基本信息与浏览权限
    html += '<form class="pd-sec" id="pdEditMetaForm">'
      + '<h3>项目信息与浏览/编辑权限</h3>'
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

    // 5. 发布新版本
    if (p.kind !== 'dynamic') {
      html += '<form class="pd-sec" id="pdPublishForm">'
        + '<h3>发布新版本</h3>'
        + '<div class="pd-fld"><label>上传 ZIP 项目包（≤50 MB）</label><input type="file" name="zip" accept=".zip"></div>'
        + '<div class="pd-fld"><label>或上传静态文件（可多选，ZIP 优先）</label><input type="file" name="files[]" multiple></div>'
        + '<div class="pd-fld"><label>版本说明</label><input class="pd-in" name="note" placeholder="本次更新要点"></div>'
        + '<div><button type="submit" class="pd-btn primary sm">上传并发布</button></div>'
        + '</form>';
    }

    body.innerHTML = html;

    // 绑定分享版本模式与过期下拉联动
    var vmSel = document.getElementById('pdShareVerMode');
    if (vmSel) vmSel.addEventListener('change', function(){
      document.getElementById('pdSharePinWrap').style.display = this.value === 'pinned' ? '' : 'none';
    });
    var epSel = document.getElementById('pdShareExpPreset');
    if (epSel) epSel.addEventListener('change', function(){
      document.getElementById('pdShareExpCustomWrap').style.display = this.value === 'custom' ? '' : 'none';
    });

    // 版本历史「分享此版」快捷填充
    body.querySelectorAll('[data-pin-share]').forEach(function(b){
      b.addEventListener('click', function(){
        var v = b.getAttribute('data-pin-share');
        if (vmSel) { vmSel.value = 'pinned'; vmSel.dispatchEvent(new Event('change')); }
        var pv = document.getElementById('pdSharePinVer');
        if (pv) pv.value = v;
        document.getElementById('pdShareForm').scrollIntoView({behavior:'smooth'});
        toast('已选中锁定 v' + v + '，设置限制后点「生成受限分享链接」');
      });
    });

    // 生成增强分享链接
    var shareForm = document.getElementById('pdShareForm');
    if (shareForm) {
      shareForm.addEventListener('submit', function(e){
        e.preventDefault();
        var fd = new FormData(shareForm);
        var exp = calcExpiry(fd.get('exp_preset'), fd.get('exp_custom'));
        apiJson('share_create', {
          note: fd.get('note'),
          allowed_role: fd.get('allowed_role'),
          version_mode: fd.get('version_mode'),
          pinned_version: Number(fd.get('pinned_version') || 0),
          expires_at: exp,
          max_views: Number(fd.get('max_views') || 0),
          max_devices: Number(fd.get('max_devices') || 0),
          revoke_on_device_mismatch: fd.get('revoke_on_device_mismatch') ? 1 : 0,
          require_login: fd.get('require_login') ? 1 : 0,
          passcode: fd.get('passcode'),
          allow_export: fd.get('no_export') ? -1 : 1,
          allow_print: fd.get('no_print') ? -1 : 1,
          allow_copy: fd.get('no_copy') ? -1 : 1,
          watermark_enabled: fd.get('watermark_enabled') ? 1 : 0,
          watermark_text: fd.get('watermark_text')
        }, p.slug).then(function(r){
          if (r && r.ok) {
            if (navigator.clipboard && r.url) navigator.clipboard.writeText(r.url).catch(function(){});
            toast('受限分享链接已生成并复制');
            openDrawer(p.slug);
          } else {
            toast((r && r.error) || '生成失败', true);
          }
        });
      });
    }

    body.querySelectorAll('[data-revoke-share]').forEach(function(b){
      b.addEventListener('click', function(){
        var sid = Number(b.getAttribute('data-revoke-share') || 0);
        apiJson('share_revoke', {share_id: sid}, p.slug).then(function(r){
          if (r && r.ok) { toast('已吊销该分享链接'); openDrawer(p.slug); }
          else toast((r && r.error) || '吊销失败', true);
        });
      });
    });

    var protForm = document.getElementById('pdProtForm');
    if (protForm) {
      protForm.addEventListener('submit', function(e){
        e.preventDefault();
        var fd = new FormData(protForm);
        apiJson('protection_update', {
          protection: {
            no_export: !!fd.get('no_export'),
            no_print: !!fd.get('no_print'),
            no_copy: !!fd.get('no_copy'),
            anti_scrape: !!fd.get('anti_scrape'),
            bind_page_device: !!fd.get('bind_page_device'),
            watermark: !!fd.get('watermark'),
            restrict_observers: !!fd.get('restrict_observers'),
            max_keep_versions: Number(fd.get('max_keep_versions') || 0),
            watermark_text: fd.get('watermark_text') || ''
          }
        }, p.slug).then(function(r){
          if (r && r.ok) { toast('安全策略已保存'); reloadProjects(); openDrawer(p.slug); }
          else toast((r && r.error) || '保存失败', true);
        });
      });
    }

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
          if (r && r.ok) { toast('项目信息已保存'); reloadProjects(); openDrawer(p.slug); }
          else toast((r && r.error) || '保存失败', true);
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
            if (r && r.ok) { toast('已发布 v' + r.version); reloadProjects(); openDrawer(p.slug); }
            else toast((r && r.error) || '发布失败', true);
          }).catch(function(){
            btn.disabled = false; btn.textContent = '上传并发布';
            toast('上传失败，请检查文件大小与网络', true);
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
          if (r && r.ok) { toast('已切换至 v' + ver); reloadProjects(); openDrawer(p.slug); }
          else toast((r && r.error) || '切换失败', true);
        });
      });
    });
  }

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

  var drawerMask = document.getElementById('pdDrawerMask');
  document.getElementById('pdDrawerClose').addEventListener('click', function(){ drawerMask.classList.remove('open'); });
  drawerMask.addEventListener('click', function(e){ if (e.target === drawerMask) drawerMask.classList.remove('open'); });

  var createMask = document.getElementById('pdCreateMask');
  var newBtn = document.getElementById('pdNewBtn');
  if (newBtn) newBtn.addEventListener('click', function(){ createMask.classList.add('open'); });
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
        if (kind === 'dynamic') location.href = '/p/' + encodeURIComponent(slug);
        else reloadProjects(function(){ openDrawer(slug); });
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
