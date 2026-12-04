<?php
declare(strict_types=1);
/**
 * Report Hub / 托管项目出流：/r/{slug}[/{path...}]
 *
 * 权限四档在 lib/ReportHub.php；这里做四件事：
 * 1) 鉴权（admin / public / members / link token / password）
 * 2) dynamic 项目渲染独立交互页（assets/hosted-dynamic.js，本地零往返过滤）
 * 3) static / archive 项目严格 realpath + DIRECTORY_SEPARATOR 防穿越定位文件
 * 4) HTML/SVG 强制加 Content-Security-Policy: sandbox allow-scripts allow-same-origin 隔离
 */

$root = __DIR__;
require_once $root . '/admin/config.php';
require_once $root . '/lib/ReportHub.php';

$uri = (string)($_SERVER['REQUEST_URI'] ?? '/');
$path = (string)parse_url($uri, PHP_URL_PATH);
$rest = preg_replace('~^/r/~', '', $path);
$rest = trim((string)$rest, '/');

if ($rest === '') {
    http_response_code(404);
    exit('Not found');
}

$segments = explode('/', $rest);
$slug = array_shift($segments) ?: '';
$project = rh_project($slug);
if (!$project) {
    http_response_code(404);
    echo '<h1>404</h1><p>托管项目不存在。</p>';
    exit;
}

// ── 版本：/r/slug/v3/... 显式指定，否则用 active ──
$versionRow = rh_active_version((int)$project['id']);
if ($segments && preg_match('/^v(\d+)$/', $segments[0], $m)) {
    if (empty($_SESSION['admin_login'])) { http_response_code(403); exit('指定版本需要登录'); }
    $vr = Database::query("SELECT * FROM rh_versions WHERE project_id = ? AND version = ?", [(int)$project['id'], (int)$m[1]]);
    if (!$vr) { http_response_code(404); exit('版本不存在'); }
    $versionRow = $vr[0];
    array_shift($segments);
}
if (!$versionRow) {
    http_response_code(404);
    echo '<h1>还没有发布内容</h1>';
    exit;
}

// ── 鉴权 ──
$vis = (string)$project['visibility'];
$token = (string)($_GET['t'] ?? '');
$share = rh_share_valid($token);
// 仅当分享令牌属于当前项目时有效
if ($share && (int)$share['project_id'] !== (int)$project['id']) {
    $share = null;
}
$isAdmin = !empty($_SESSION['admin_login']);
$isMember = !empty($_SESSION['member_id']);
$unlocked = !empty($_SESSION['rh_unlock'][$slug]);

$allowed = $isAdmin || $vis === 'public';
if (!$allowed && $vis === 'members') $allowed = $isMember;
if (!$allowed && $vis === 'link') $allowed = (bool)$share;
if (!$allowed && $share) $allowed = true;
if (!$allowed && $vis === 'password') {
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['pw'])) {
        if (!empty($project['password_hash']) && password_verify((string)$_POST['pw'], (string)$project['password_hash'])) {
            $_SESSION['rh_unlock'][$slug] = true;
            $unlocked = true; $allowed = true;
        }
    }
    if (!$allowed && $unlocked) $allowed = true;
}

if (!$allowed) {
    if ($vis === 'password') {
        http_response_code(401);
        echo '<!doctype html><meta charset="utf-8"><title>需要口令</title>'
           . '<div style="font:15px -apple-system,system-ui;max-width:360px;margin:18vh auto;padding:0 20px">'
           . '<h2 style="font-size:18px">' . htmlspecialchars((string)$project['name']) . '</h2>'
           . '<p style="color:#888">该项目需要访问口令。</p>'
           . '<form method="post"><input name="pw" type="password" placeholder="口令" autofocus '
           . 'style="width:100%;padding:9px 11px;border:1px solid #ccc;border-radius:8px;margin:8px 0">'
           . '<button style="padding:9px 16px;border:0;border-radius:8px;background:#111;color:#fff">打开</button>'
           . '</form></div>';
        exit;
    }
    http_response_code(403);
    echo '<h1>无权访问</h1><p>请用有效分享链接，或先登录。</p>';
    exit;
}

// ── dynamic 类型：渲染状态驱动交互页（不直接暴露 state.json）──
if (($project['kind'] ?? 'static') === 'dynamic') {
    $stateFile = rh_root() . '/' . $slug . '/' . (int)$versionRow['version'] . '/state.json';
    $state = is_file($stateFile) ? json_decode((string)file_get_contents($stateFile), true) : null;
    if (!is_array($state)) $state = rh_default_dynamic_state((string)$project['name']);
    rh_log_view((int)$project['id'], (int)$versionRow['version'], '/dynamic');
    header('Content-Type: text/html; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, no-store');
    $stateJson = json_encode($state, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP);
    $title = htmlspecialchars((string)$project['name'], ENT_QUOTES, 'UTF-8');
    echo "<!doctype html><html lang=\"zh-CN\"><head><meta charset=\"utf-8\">"
        . "<meta name=\"viewport\" content=\"width=device-width,initial-scale=1\">"
        . "<title>{$title} | OpenFlow</title>"
        . "<style>:root{--fg:#0f172a;--muted:#475569;--faint:#64748b;--border:#e2e8f0;--surface:#fff;--surface-strong:#f1f5f9;--accent:#2563eb;--on-accent:#fff}"
        . "body{margin:0;padding:24px 20px;font-family:system-ui,-apple-system,sans-serif;background:#f8fafc;color:var(--fg)}"
        . "#app{max-width:980px;margin:0 auto}.hd-header{display:flex;justify-content:space-between;align-items:baseline;margin-bottom:14px;gap:10px;flex-wrap:wrap}"
        . ".hd-title{margin:0;font-size:22px}.hd-updated{font-size:12.5px;color:var(--faint)}"
        . ".hd-filters{display:flex;flex-wrap:wrap;gap:10px;margin-bottom:14px}.hd-filter-group{display:flex;align-items:center;gap:6px;flex-wrap:wrap}"
        . ".hd-filter-key{font-size:12px;color:var(--muted);font-weight:600}.hd-chip{padding:4px 12px;border:1px solid var(--border);border-radius:999px;background:var(--surface);color:var(--fg);font-size:12.5px;cursor:pointer}"
        . ".hd-chip.on{background:var(--accent);color:var(--on-accent);border-color:var(--accent)}"
        . ".hd-kpi-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(180px,1fr));gap:12px;margin-bottom:14px}"
        . ".hd-card{border:1px solid var(--border);border-radius:10px;padding:16px;background:var(--surface);margin-bottom:14px}"
        . ".hd-kpi-label{font-size:12.5px;color:var(--muted)}.hd-kpi-val{font-size:26px;font-weight:800;margin-top:4px}"
        . ".hd-kpi-delta{font-size:12.5px;margin-top:4px}.hd-kpi-delta.up{color:#16a34a}.hd-kpi-delta.down{color:#dc2626}.hd-kpi-delta.flat{color:var(--faint)}"
        . ".hd-block-title{font-weight:600;margin-bottom:10px;font-size:14px}.hd-bar-row{display:grid;grid-template-columns:120px 1fr 72px;gap:10px;align-items:center;margin-bottom:8px;font-size:13px}"
        . ".hd-bar-label{overflow:hidden;text-overflow:ellipsis;white-space:nowrap;color:var(--muted)}"
        . ".hd-bar-track{height:10px;border-radius:999px;background:var(--surface-strong);overflow:hidden}.hd-bar-fill{height:100%;background:var(--accent);border-radius:999px}"
        . ".hd-bar-val{text-align:right;font-variant-numeric:tabular-nums}.hd-table{width:100%;border-collapse:collapse;font-size:13.5px}"
        . ".hd-table th,.hd-table td{padding:8px 10px;border-bottom:1px solid var(--border);text-align:left}.hd-table th{color:var(--muted);font-weight:600}"
        . ".hd-empty{color:var(--faint);font-size:13px;padding:16px;text-align:center}</style>"
        . "</head><body><div id=\"app\"></div>"
        . "<script src=\"/assets/hosted-dynamic.js\"></script>"
        . "<script>renderHostedDynamic(document.getElementById('app'), {$stateJson});</script>"
        . "</body></html>";
    exit;
}

// ── 定位文件（严格 realpath + DIRECTORY_SEPARATOR 防前缀绕过）──
$base = rh_root() . '/' . $slug . '/' . (int)$versionRow['version'];
$baseReal = realpath($base);
if ($baseReal === false) {
    http_response_code(404);
    echo '<h1>404</h1><p>版本目录不存在。</p>';
    exit;
}

$rel = $segments ? implode('/', $segments) : (string)($versionRow['entry'] ?: 'index.html');
$relNorm = rh_normalize_rel($rel);
if ($relNorm === null) {
    http_response_code(404);
    echo '<h1>404</h1><p>非法路径。</p>';
    exit;
}

$inBase = static function (string $target, string $rootDir): bool {
    return $target === $rootDir || str_starts_with($target, $rootDir . DIRECTORY_SEPARATOR);
};

$file = realpath($baseReal . '/' . $relNorm);
if ($file === false || !$inBase($file, $baseReal) || is_dir($file)) {
    $try = realpath($baseReal . '/' . $relNorm . '/index.html');
    if ($try !== false && $inBase($try, $baseReal) && is_file($try)) {
        $file = $try;
    } else {
        http_response_code(404);
        echo '<h1>404</h1><p>文件不存在。</p>';
        exit;
    }
}

rh_log_view((int)$project['id'], (int)$versionRow['version'], '/' . $relNorm);

// ── 输出（HTML / SVG 强制 CSP sandbox 隔离，防止同域脚本读取后台会话）──
$ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
header('Content-Type: ' . rh_mime($file));
header('X-Content-Type-Options: nosniff');
if (in_array($ext, ['html', 'htm', 'svg'], true)) {
    header('Content-Security-Policy: sandbox allow-scripts allow-same-origin');
}
header($ext === 'html' || $ext === 'htm' ? 'Cache-Control: private, max-age=300' : 'Cache-Control: public, max-age=86400');
header('Content-Length: ' . (string)filesize($file));
readfile($file);
