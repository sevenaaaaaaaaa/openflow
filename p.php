<?php
declare(strict_types=1);
/**
 * ProDeck（Project Deck）统一项目展示与协作入口：/p/{slug}[/{path...}]（兼容 /r/{slug}）
 *
 * 两种模式：
 * 1) 项目根路径（无子文件且无 ?raw=1）：呈现 ProDeck 通用协作壳
 *    - static / archive：全高 <iframe sandbox> 承载静态项目 + 顶栏版本切换 + 右侧评论/批注抽屉 + 安全防护护盾
 *    - dynamic         ：前台可交互、可协作动态工作区（8 种块 + 在线编辑 + 乐观锁 + 准实时同步）
 * 2) 子文件或 ?raw=1：严格 realpath 防穿越安全出流，HTML/SVG 强制 CSP sandbox 隔离 + 按策略注入防导出/防打印/防抓取护盾与参数透传
 */

$root = __DIR__;
require_once $root . '/admin/config.php';
require_once $root . '/lib/ProDeck.php';

$pdRobotsHeader = 'noindex, nofollow, noarchive, nosnippet, noimageindex, noai, noimageai';
$ua = (string)($_SERVER['HTTP_USER_AGENT'] ?? '');
if (pd_is_crawler_ua($ua)) {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    header('X-Robots-Tag: ' . $pdRobotsHeader);
    exit('Forbidden');
}
header('X-Robots-Tag: ' . $pdRobotsHeader);
header('CDN-Cache-Control: no-store');
header('Cloudflare-CDN-Cache-Control: no-store');

// 校验已登录用户的设备绑定在线会话（若因换设备权限已销毁，立刻清空会话并提示）
$devSessionErr = '';
if (is_logged_in()) {
    $devAlive = pd_enforce_active_device_session();
    if (empty($devAlive['ok'])) {
        $devSessionErr = (string)($devAlive['error'] ?? '当前登录权限已失效');
    }
}

$uri = (string)($_SERVER['REQUEST_URI'] ?? '/');
$path = (string)parse_url($uri, PHP_URL_PATH);
$prefix = str_starts_with($path, '/r/') || $path === '/r' ? '/r/' : '/p/';
$rest = preg_replace('~^/[pr](?:/|$)~', '', $path);
$rest = trim((string)$rest, '/');

// /p（或 /p/）：独立前台 ProDeck 项目工作空间目录页
if ($rest === '') {
    if ($devSessionErr !== '') {
        header('Location: /login/?pd_revoked=1', true, 302);
        exit;
    }
    require $root . '/includes/prodeck-portal.php';
    exit;
}

$segments = array_map('rawurldecode', explode('/', $rest));
$slug = array_shift($segments) ?: '';
$project = rh_project($slug);
if (!$project) {
    http_response_code(404);
    echo '<h1>404</h1><p>项目不存在。</p>';
    exit;
}

$pid = (int)$project['id'];
$kind = (string)($project['kind'] ?: 'static');
$vis = (string)$project['visibility'];
$projProt = pd_project_protection($project);
$wantsHtml = str_contains(strtolower((string)($_SERVER['HTTP_ACCEPT'] ?? '')), 'text/html');
$sendNoCache = static function (): void {
    header('Cache-Control: private, no-store, no-cache, must-revalidate');
    header('Pragma: no-cache');
    header('Vary: Cookie, Accept');
};
$buildLoginUrl = static function (bool $stripInvalidToken = false) use ($uri, $prefix, $slug): string {
    $target = $uri;
    if ($stripInvalidToken) {
        $p = (string)(parse_url($uri, PHP_URL_PATH) ?: ($prefix . rawurlencode($slug)));
        $q = $_GET;
        unset($q['t'], $q['_pdv']);
        $target = $p . ($q ? ('?' . http_build_query($q)) : '');
    }
    $safe = of_safe_redirect($target);
    if ($safe === '') $safe = $prefix . rawurlencode($slug);
    return '/login/?redirect=' . rawurlencode($safe);
};
$renderDenied = static function (int $code, string $heading, string $message, string $actionHref = '', string $actionLabel = '') use ($sendNoCache, $pdRobotsHeader): void {
    $sendNoCache();
    http_response_code($code);
    header('Content-Type: text/html; charset=utf-8');
    header('X-Robots-Tag: ' . $pdRobotsHeader);
    echo '<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
       . '<title>' . htmlspecialchars($heading, ENT_QUOTES, 'UTF-8') . ' · ProDeck</title>'
       . '<div style="font:15px -apple-system,system-ui;max-width:440px;margin:16vh auto;padding:24px;border:1px solid #e2e8f0;border-radius:14px;background:#fff;box-shadow:0 4px 20px rgba(15,23,42,.06)">'
       . '<h2 style="margin:0 0 10px;font-size:18px;color:#0f172a">' . htmlspecialchars($heading, ENT_QUOTES, 'UTF-8') . '</h2>'
       . '<p style="margin:0 0 18px;color:#64748b;line-height:1.65">' . htmlspecialchars($message, ENT_QUOTES, 'UTF-8') . '</p>'
       . ($actionHref !== '' ? '<a href="' . htmlspecialchars($actionHref, ENT_QUOTES, 'UTF-8') . '" style="display:inline-block;padding:9px 16px;border-radius:8px;background:#2563eb;color:#fff;text-decoration:none;font-size:14px">' . htmlspecialchars($actionLabel, ENT_QUOTES, 'UTF-8') . '</a>' : '')
       . '</div>';
    exit;
};

// 受保护项目（开启防抓取）直接拦截命令行/无头抓取工具
if (!empty($projProt['anti_scrape']) && !pd_is_super_admin() && pd_is_scraper_ua($ua)) {
    pd_log_security_event('scraper_blocked', 'warning', (string)($_SESSION['admin_user'] ?? 'guest'), $slug, 0, '拦截抓取工具 UA：' . mb_substr($ua, 0, 120));
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    exit('Forbidden: Automated scraping is disabled for this protected project.');
}

// 若会话刚被设备锁销毁，立即提示并跳回登录页
if ($devSessionErr !== '') {
    $sendNoCache();
    if ($wantsHtml && empty($_GET['raw'])) {
        header('Location: /login/?pd_revoked=1', true, 302);
        exit;
    }
    $renderDenied(403, '登录权限已销毁', $devSessionErr, '/login/?pd_revoked=1', '返回登录页');
}

// ── 显式版本段：/p/slug/v3/... ──
$versionRow = rh_active_version($pid);
$explicitVer = 0;
if ($segments && preg_match('/^v(\d+)$/', $segments[0], $m)) {
    if (!pd_can_manage()) {
        $sendNoCache();
        $isExplicitRaw = !empty($_GET['raw']) || ($kind !== 'dynamic' && count($segments) > 1);
        if (!is_logged_in() && !$isExplicitRaw && $wantsHtml) {
            header('Location: ' . $buildLoginUrl(false), true, 302);
            exit;
        }
        http_response_code(403);
        exit('指定版本需要 ProDeck 管理权限');
    }
    $vr = Database::query("SELECT * FROM rh_versions WHERE project_id = ? AND version = ?", [$pid, (int)$m[1]]);
    if (!$vr) { http_response_code(404); exit('版本不存在'); }
    $versionRow = $vr[0];
    $explicitVer = (int)$m[1];
    array_shift($segments);
}

$isRaw = !empty($_GET['raw']) || ($kind !== 'dynamic' && !empty($segments));

// ── 分享链接评估（支持版本锁定、过期、次数上限、登录要求、独立口令、设备绑定上限与跨设备吊销）──
$token = (string)($_GET['t'] ?? '');
$tokenFromQuery = $token !== '';
if ($token === '' && !empty($_SESSION['rh_share'][$slug])) {
    $token = (string)$_SESSION['rh_share'][$slug];
}

// 若提交了分享独立口令，先核验
if ($token !== '' && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['share_passcode'])) {
    $sRows = Database::query("SELECT * FROM rh_shares WHERE token = ? AND project_id = ?", [$token, $pid]);
    if ($sRows && !empty($sRows[0]['passcode_hash']) && password_verify((string)$_POST['share_passcode'], (string)$sRows[0]['passcode_hash'])) {
        $_SESSION['pd_share_unlock'][(int)$sRows[0]['id']] = true;
    }
}

$share = null;
$shareErr = '';
$shareEval = null;
if ($token !== '') {
    $shareEval = rh_evaluate_share($token, $pid, !$isRaw, $slug);
    if (!empty($shareEval['ok']) && !empty($shareEval['share'])) {
        $share = $shareEval['share'];
        $_SESSION['rh_share'][$slug] = (string)$share['token'];
        // 若分享链接锁定了版本，强制使用锁定版本（且不允许外部自行切换）
        $pinnedVer = (int)($shareEval['target_version'] ?? 0);
        if ($pinnedVer > 0 && $explicitVer === 0) {
            $vr = Database::query("SELECT * FROM rh_versions WHERE project_id = ? AND version = ?", [$pid, $pinnedVer]);
            if ($vr) $versionRow = $vr[0];
        }
    } else {
        $shareErr = (string)($shareEval['error'] ?? '');
        if (!$tokenFromQuery && isset($_SESSION['rh_share'][$slug])) {
            unset($_SESSION['rh_share'][$slug]);
        }
        // 处理分享独立口令 / 需登录 / 设备被拒等显式错误（仅当用户带 ?t= 显式访问且不是已登录管理员时）
        if ($tokenFromQuery && !pd_can_manage()) {
            if (!empty($shareEval['need_passcode'])) {
                $sendNoCache();
                http_response_code(401);
                header('Content-Type: text/html; charset=utf-8');
                echo '<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>分享口令 · ProDeck</title>'
                   . '<div style="font:15px -apple-system,system-ui;max-width:380px;margin:18vh auto;padding:24px;border:1px solid #e2e8f0;border-radius:14px">'
                   . '<h2 style="margin:0 0 8px;font-size:18px">' . htmlspecialchars((string)$project['name']) . '</h2>'
                   . '<p style="color:#64748b;margin:0 0 12px">此分享链接受独立口令保护，请输入口令继续浏览。</p>'
                   . '<form method="post"><input name="share_passcode" type="password" placeholder="输入分享口令" autofocus required '
                   . 'style="width:100%;padding:9px 11px;border:1px solid #cbd5e1;border-radius:8px;margin-bottom:10px;box-sizing:border-box">'
                   . '<button style="padding:9px 16px;border:0;border-radius:8px;background:#2563eb;color:#fff;cursor:pointer;width:100%">验证并打开</button></form></div>';
                exit;
            }
            if (!empty($shareEval['need_login']) && !is_logged_in() && !$isRaw && $wantsHtml) {
                $sendNoCache();
                header('Location: ' . $buildLoginUrl(false), true, 302);
                exit;
            }
            if (!empty($shareEval['device_blocked'])) {
                $renderDenied(403, '分享链接已失效', $shareErr);
            }
        }
    }
}

if (!$versionRow) {
    http_response_code(404);
    echo '<h1>还没有发布内容</h1>';
    exit;
}

if ($vis === 'password' && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['pw'])) {
    if (!empty($project['password_hash']) && password_verify((string)$_POST['pw'], (string)$project['password_hash'])) {
        $_SESSION['rh_unlock'][$slug] = true;
    }
}

$actorCtx = pd_resolve_actor($project, $share);
if (!$actorCtx['allowed']) {
    $sendNoCache();
    $loginUrl = $buildLoginUrl($tokenFromQuery && !$share);
    if ($vis === 'password') {
        http_response_code(401);
        echo '<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>需要口令 · ProDeck</title>'
           . '<div style="font:15px -apple-system,system-ui;max-width:360px;margin:18vh auto;padding:0 20px">'
           . '<h2 style="font-size:18px">' . htmlspecialchars((string)$project['name']) . '</h2>'
           . '<p style="color:#64748b">该项目需要访问口令。</p>'
           . '<form method="post"><input name="pw" type="password" placeholder="口令" autofocus '
           . 'style="width:100%;padding:9px 11px;border:1px solid #cbd5e1;border-radius:8px;margin:8px 0;box-sizing:border-box">'
           . '<button style="padding:9px 16px;border:0;border-radius:8px;background:#111;color:#fff;cursor:pointer">打开</button>'
           . '</form>'
           . '<p style="margin-top:14px;font-size:13px"><a href="' . htmlspecialchars($loginUrl, ENT_QUOTES, 'UTF-8') . '" style="color:#2563eb;text-decoration:none">已有团队账号？登录后直接访问 →</a></p>'
           . '</div>';
        exit;
    }
    $shareRealDenied = $tokenFromQuery && is_array($shareEval) && empty($shareEval['not_found']) && $shareErr !== '';
    if (!is_logged_in() && !$isRaw && $wantsHtml && !$shareRealDenied) {
        header('Location: ' . $loginUrl, true, 302);
        exit;
    }
    $denyMsg = $shareErr !== '' ? $shareErr : '无权访问该项目。请使用有效分享链接，或登录后查看。';
    $renderDenied(
        403,
        (string)$project['name'],
        $denyMsg,
        !is_logged_in() ? $loginUrl : '/p',
        !is_logged_in() ? '登录并打开项目 →' : '返回 ProDeck 项目空间'
    );
}

$verNum = (int)$versionRow['version'];
$policy = pd_effective_protection($project, $actorCtx, $share);
$clientInfo = pd_detect_client_info();

// 若最终生效策略开启防抓取（例如通过 observer 分享链接进入），拦截抓取器
if (!empty($policy['anti_scrape']) && pd_is_scraper_ua($ua)) {
    pd_log_security_event('scraper_blocked', 'warning', $actorCtx['actor'], $slug, (int)($share['id'] ?? 0), '生效防护策略拦截抓取器 UA：' . mb_substr($ua, 0, 120), $clientInfo);
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    exit('Forbidden');
}

// ── 随机参数页面链接设备绑定（?_pdv=）：转发当前页随机参数链接给另一台设备即失效 ──
$pageToken = trim((string)($_GET['_pdv'] ?? ''));
$currentUser = is_logged_in() ? (string)($_SESSION['admin_user'] ?? '') : '';
$currentSessNonce = (string)($_SESSION['pd_session_nonce'] ?? '');
$currentDevRaw = '';
if ($currentUser !== '' && !empty($_SESSION['pd_session_nonce'])) {
    $currentDevRaw = pd_read_device_cookie($currentUser);
} elseif ($share !== null && (int)($share['max_devices'] ?? 0) > 0) {
    $currentDevRaw = pd_read_share_device_cookie((int)$share['id']);
}
if ($currentDevRaw === '') {
    $currentDevRaw = pd_ensure_generic_device_cookie();
}

if (!empty($policy['bind_page_device'])) {
    $shareIdForTok = (int)($share['id'] ?? 0);
    if (!$isRaw) {
        if ($pageToken === '') {
            // 自动签发设备绑定随机参数令牌并 302 写入 URL，后续转发此 URL 给另一设备立即失效
            $issued = pd_issue_page_token(
                $pid,
                $currentUser,
                $currentSessNonce,
                $currentDevRaw,
                $clientInfo['ua_hash'],
                $shareIdForTok,
                $verNum
            );
            $q = $_GET;
            $q['_pdv'] = $issued;
            $sendNoCache();
            header('Location: ' . $path . '?' . http_build_query($q), true, 302);
            exit;
        }
        $vtok = pd_verify_page_token(
            $pageToken,
            $pid,
            $currentUser,
            $currentSessNonce,
            $currentDevRaw,
            $clientInfo['ua_hash'],
            $shareIdForTok
        );
        if (empty($vtok['ok'])) {
            pd_log_security_event(
                'page_link_device_mismatch',
                'warning',
                $actorCtx['actor'],
                $slug,
                $shareIdForTok,
                '随机参数页面链接跨设备或失效被拒（reason=' . (string)($vtok['reason'] ?? 'invalid') . '）',
                $clientInfo
            );
            $renderDenied(
                403,
                '页面链接已失效',
                '该页面的随机参数链接已绑定原访问设备与会话，在当前设备或已过期环境下已自动失效。请在本设备重新打开项目入口。',
                is_logged_in() ? '/p' : '/login/',
                is_logged_in() ? '返回我的项目目录' : '前往登录'
            );
        }
    } else {
        // Mode B（iframe 与子资源）：必须携带有效的设备绑定随机令牌，禁止脱离外壳直接抓包/直链打开
        $vtok = pd_verify_page_token(
            $pageToken,
            $pid,
            $currentUser,
            $currentSessNonce,
            $currentDevRaw,
            $clientInfo['ua_hash'],
            $shareIdForTok
        );
        if (empty($vtok['ok'])) {
            pd_log_security_event(
                'raw_asset_token_blocked',
                'warning',
                $actorCtx['actor'],
                $slug,
                $shareIdForTok,
                '受保护子资源缺少或跨设备使用 _pdv 令牌被拒（reason=' . (string)($vtok['reason'] ?? 'invalid') . '）',
                $clientInfo
            );
            $renderDenied(403, '访问受限', '该内容链接已绑定原设备与页面会话，禁止跨设备打开或直接抓取。');
        }
    }
}

$shieldMeta = [
    'actor' => $actorCtx['actor'],
    'device' => $clientInfo['device_name'] . ' / ' . $clientInfo['browser_name'],
];

// ═══════════════════════════════════════════════════════════════════════
// 模式 A：ProDeck 通用协作壳（项目根路径，static/archive/dynamic 统一协作体验）
// ═══════════════════════════════════════════════════════════════════════
if (!$isRaw) {
    rh_log_view($pid, $verNum, $kind === 'dynamic' ? '/dynamic' : '/deck');
    $state = null;
    if ($kind === 'dynamic') {
        $sf = rh_root() . '/' . $slug . '/' . $verNum . '/state.json';
        $state = is_file($sf) ? json_decode((string)file_get_contents($sf), true) : null;
        if (!is_array($state)) $state = rh_default_dynamic_state((string)$project['name']);
    }

    $entry = (string)($versionRow['entry'] ?: 'index.html');
    $entryEncoded = implode('/', array_map('rawurlencode', explode('/', ltrim($entry, '/'))));
    $verSeg = $explicitVer > 0 ? "v{$explicitVer}/" : '';
    $qsParts = ['raw=1'];
    if ($token !== '') $qsParts[] = 't=' . rawurlencode($token);
    if ($pageToken !== '') $qsParts[] = '_pdv=' . rawurlencode($pageToken);
    $rawUrl = $prefix . rawurlencode($slug) . '/' . $verSeg . $entryEncoded . '?' . implode('&', $qsParts);

    $rank = pd_role_rank($actorCtx['role']);
    $canManage = pd_can_manage() && empty($actorCtx['is_observer']);
    $isObserver = !empty($actorCtx['is_observer']);
    $isSuper = !empty($actorCtx['is_super_admin']);
    $isAuthed = is_logged_in() || !empty($_SESSION['member_id']);
    $canSeeCollab = !$isObserver && ($isAuthed || $share !== null);
    $versions = ($rank >= 4 || $canManage) ? rh_versions($pid) : [];
    $manageUrl = '/p?manage=' . rawurlencode($slug);
    $collabsSafe = array_map(static function (array $c) use ($rank): array {
        $row = ['display_name' => (string)($c['display_name'] ?: $c['identity']), 'role' => (string)$c['role']];
        if ($rank >= 4) $row['identity'] = (string)$c['identity'];
        return $row;
    }, pd_collaborators($pid));
    $boot = [
        'slug' => $slug,
        'name' => (string)$project['name'],
        'kind' => $kind,
        'version' => $verNum,
        'token' => $token,
        'me' => [
            'actor' => $actorCtx['actor'],
            'role' => $actorCtx['role'],
            'prodeck_role' => $actorCtx['prodeck_role'],
            'is_observer' => $isObserver,
            'is_super_admin' => $isSuper,
        ],
        'state' => $state,
        'comments' => $canSeeCollab ? pd_comments($pid) : [],
        'records' => (!$isObserver && $rank >= 2) ? pd_records($pid, '', 100) : [],
        'collaborators' => $canSeeCollab ? $collabsSafe : [],
    ];
    $bootJson = json_encode($boot, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP);
    $title = htmlspecialchars((string)$project['name'], ENT_QUOTES, 'UTF-8');
    $iframeSandbox = !empty($policy['no_export'])
        ? 'allow-scripts allow-same-origin'
        : 'allow-scripts allow-same-origin allow-popups allow-popups-to-escape-sandbox allow-modals allow-downloads';
    $shellShield = pd_protection_shield_html($policy, $shieldMeta);

    header('Content-Type: text/html; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: SAMEORIGIN');
    header('X-Robots-Tag: ' . $pdRobotsHeader);
    header('Cache-Control: private, no-store, no-cache, must-revalidate');
    header('Pragma: no-cache');
    header('Vary: Cookie');
    ?>
<!doctype html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex,nofollow,noarchive,nosnippet,noimageindex">
<title><?= $title ?> · ProDeck</title>
<style>
:root{--bg:#f8fafc;--fg:#0f172a;--muted:#64748b;--border:#e2e8f0;--surface:#ffffff;--accent:#2563eb;--accent-soft:#eff6ff;--danger:#dc2626}
*{box-sizing:border-box}
body{margin:0;font-family:system-ui,-apple-system,BlinkMacSystemFont,"Segoe UI",sans-serif;background:var(--bg);color:var(--fg);height:100vh;display:flex;flex-direction:column;overflow:hidden}
.pd-bar{height:48px;background:var(--surface);border-bottom:1px solid var(--border);display:flex;align-items:center;justify-content:space-between;padding:0 14px;gap:10px;flex-shrink:0}
.pd-bar-l,.pd-bar-r{display:flex;align-items:center;gap:8px;min-width:0}
.pd-brand{font-weight:800;font-size:13px;padding:3px 8px;border-radius:6px;background:var(--accent-soft);color:var(--accent);letter-spacing:.3px;flex-shrink:0}
.pd-name{font-weight:650;font-size:14px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.pd-badge{font-size:11.5px;padding:2px 7px;border-radius:999px;background:#f1f5f9;color:var(--muted);flex-shrink:0}
.pd-badge.sec{background:#fef2f2;color:#991b1b;border:1px solid #fecaca}
.pd-badge.adm{background:#ecfdf5;color:#065f46;border:1px solid #a7f3d0}
.pd-btn{border:1px solid var(--border);background:var(--surface);color:var(--fg);padding:5px 11px;border-radius:7px;font-size:12.5px;cursor:pointer;text-decoration:none;display:inline-flex;align-items:center;gap:5px;white-space:nowrap}
.pd-btn:hover{background:#f1f5f9}
.pd-btn.primary{background:var(--accent);color:#fff;border-color:var(--accent)}
.pd-btn.primary:hover{filter:brightness(.95)}
.pd-btn.sm{padding:4px 9px;font-size:12px}
.pd-dot{background:#ef4444;color:#fff;border-radius:999px;padding:0 6px;font-size:11px;font-weight:700}
.pd-live{font-size:12px;color:#065f46;background:#ecfdf5;border:1px solid #a7f3d0;padding:3px 9px;border-radius:999px;cursor:pointer}
.pd-main{flex:1;display:flex;min-height:0;position:relative}
.pd-stage{flex:1;min-width:0;height:100%;overflow:auto}
.pd-iframe{width:100%;height:100%;border:0;display:block;background:#fff}
.pd-dyn-wrap{max-width:980px;margin:0 auto;padding:24px 20px 60px}
.pd-dyn-head{display:flex;justify-content:space-between;align-items:flex-start;gap:12px;flex-wrap:wrap;margin-bottom:16px}
.pd-dyn-title{margin:0;font-size:24px}
.pd-dyn-sub{font-size:12.5px;color:var(--muted);margin-top:4px}
.pd-title-input{font-size:22px;font-weight:700;border:1px solid var(--accent);border-radius:8px;padding:4px 10px;width:360px;max-width:100%}
.pd-edit-bar{display:flex;gap:8px}
.pd-filters{display:flex;flex-wrap:wrap;gap:10px;margin-bottom:14px}
.pd-filter-group{display:flex;align-items:center;gap:6px;flex-wrap:wrap}
.pd-filter-key{font-size:12px;color:var(--muted);font-weight:600}
.pd-chip{padding:4px 12px;border:1px solid var(--border);border-radius:999px;background:var(--surface);color:var(--fg);font-size:12.5px;cursor:pointer}
.pd-chip.on{background:var(--accent);color:#fff;border-color:var(--accent)}
.pd-kpi-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(180px,1fr));gap:12px;margin-bottom:14px}
.pd-card{background:var(--surface);border:1px solid var(--border);border-radius:12px;padding:16px;margin-bottom:14px}
.pd-kpi-label{font-size:12.5px;color:var(--muted)}.pd-kpi-val{font-size:28px;font-weight:800;margin-top:4px}
.pd-kpi-delta{font-size:12.5px;margin-top:4px}.pd-kpi-delta.up{color:#16a34a}.pd-kpi-delta.down{color:#dc2626}.pd-kpi-delta.flat{color:var(--muted)}
.pd-blk-title{font-weight:650;font-size:14.5px;margin-bottom:10px}
.pd-blk-ctrl{display:flex;align-items:center;gap:10px;font-size:12px;color:var(--muted);margin-bottom:8px;padding-bottom:6px;border-bottom:1px dashed var(--border)}
.pd-bar-row{display:grid;grid-template-columns:120px 1fr 72px;gap:10px;align-items:center;margin-bottom:8px;font-size:13px}
.pd-bar-label{overflow:hidden;text-overflow:ellipsis;white-space:nowrap;color:var(--muted)}
.pd-bar-track{height:10px;border-radius:999px;background:#f1f5f9;overflow:hidden}.pd-bar-fill{height:100%;background:var(--accent);border-radius:999px}
.pd-bar-val{text-align:right;font-variant-numeric:tabular-nums}
.pd-cols{display:flex;align-items:flex-end;gap:4px;height:140px;padding-top:10px}
.pd-col{flex:1;min-width:0;display:flex;flex-direction:column;align-items:center;justify-content:flex-end;gap:3px;height:100%}
.pd-col i{display:block;width:100%;max-width:28px;background:var(--accent);border-radius:4px 4px 2px 2px;min-height:2px}
.pd-col span{font-size:9.5px;color:var(--muted);white-space:nowrap;overflow:hidden;max-width:100%}
.pd-table{width:100%;border-collapse:collapse;font-size:13.5px}
.pd-table th,.pd-table td{padding:8px 10px;border-bottom:1px solid var(--border);text-align:left}
.pd-table th{color:var(--muted);font-weight:600}
.pd-chk-list{display:flex;flex-direction:column;gap:8px}
.pd-chk-item{display:flex;align-items:center;gap:8px;font-size:14px;cursor:pointer;padding:6px 8px;border-radius:8px;border:1px solid var(--border)}
.pd-chk-item.done span:first-of-type{text-decoration:line-through;color:var(--muted)}
.pd-chk-meta{margin-left:auto;font-size:11.5px;color:#16a34a}
.pd-board{display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:12px}
.pd-bcol{background:#f8fafc;border:1px solid var(--border);border-radius:10px;padding:10px;display:flex;flex-direction:column;gap:8px}
.pd-bcol-h{font-size:13px;font-weight:700;display:flex;justify-content:space-between;color:var(--muted)}
.pd-bcard{background:#fff;border:1px solid var(--border);border-radius:8px;padding:10px;display:flex;flex-direction:column;gap:6px}
.pd-bcard-t{font-size:13.5px;font-weight:600}
.pd-bcard-m{display:flex;gap:6px;align-items:center;font-size:11.5px;color:var(--muted)}
.pd-bcard-a{display:flex;gap:8px;justify-content:space-between;padding-top:4px;border-top:1px solid #f1f5f9}
.pd-bcol-add{display:flex;gap:6px;margin-top:auto}
.pd-form{display:grid;gap:10px;max-width:560px}
.pd-field{display:flex;flex-direction:column;gap:4px;font-size:13px}
.pd-in,.pd-ta{width:100%;padding:7px 9px;border:1px solid var(--border);border-radius:7px;font-size:13px;font-family:inherit;background:#fff}
.pd-inline-row{display:grid;grid-template-columns:1fr 1fr 100px;gap:8px}
.pd-recs{margin-top:14px;padding-top:12px;border-top:1px solid var(--border)}
.pd-recs-h{font-size:12.5px;font-weight:600;color:var(--muted);margin-bottom:8px}
.pd-rec-row{padding:8px 10px;border:1px solid var(--border);border-radius:8px;margin-bottom:6px;font-size:12.5px;display:flex;justify-content:space-between;gap:10px;flex-wrap:wrap}
.pd-add-bar{display:flex;gap:6px;flex-wrap:wrap;align-items:center;font-size:12.5px;color:var(--muted)}
.pd-drawer{width:340px;max-width:92vw;background:var(--surface);border-left:1px solid var(--border);display:none;flex-direction:column;height:100%;flex-shrink:0}
.pd-drawer.open{display:flex}
.pd-drawer-h{padding:12px 14px;border-bottom:1px solid var(--border);display:flex;justify-content:space-between;align-items:center;font-weight:650;font-size:14px}
.pd-drawer-tabs{display:flex;gap:6px;padding:8px 14px;border-bottom:1px solid var(--border)}
.pd-tab{border:0;background:transparent;font-size:12px;color:var(--muted);padding:4px 8px;border-radius:6px;cursor:pointer}
.pd-tab.on{background:var(--accent-soft);color:var(--accent);font-weight:600}
.pd-drawer-body{flex:1;overflow:auto;padding:12px 14px;display:flex;flex-direction:column;gap:10px}
.pd-drawer-foot{padding:12px 14px;border-top:1px solid var(--border);display:flex;flex-direction:column;gap:8px}
.pd-cmt{border:1px solid var(--border);border-radius:10px;padding:10px;font-size:13px;display:flex;flex-direction:column;gap:6px}
.pd-cmt.resolved{opacity:.65;background:#f8fafc}
.pd-cmt-head{display:flex;align-items:center;gap:6px;font-size:12px}
.pd-cmt-time{margin-left:auto;color:var(--muted)}
.pd-cmt-body{line-height:1.5;white-space:pre-wrap;word-break:break-word}
.pd-cmt-foot{display:flex;justify-content:space-between;align-items:center;font-size:11.5px;color:var(--muted)}
.pd-cmt-res{color:#16a34a}
.pd-tag{font-size:11px;padding:1px 6px;border-radius:5px;background:var(--accent-soft);color:var(--accent)}
.pd-pill{display:inline-flex;gap:4px;font-size:11.5px;padding:2px 8px;border-radius:999px;background:#f1f5f9;margin:2px}
.pd-pill em{font-style:normal;color:var(--accent)}
.pd-link-btn{border:0;background:none;color:var(--accent);font-size:12px;cursor:pointer;padding:0}
.pd-link-btn.err{color:var(--danger)}
.pd-muted{color:var(--muted);font-size:12px}
.pd-empty{color:var(--muted);font-size:12.5px;text-align:center;padding:14px}
.pd-toast{position:fixed;bottom:18px;left:50%;transform:translateX(-50%);background:#0f172a;color:#fff;padding:8px 16px;border-radius:999px;font-size:13px;opacity:0;pointer-events:none;transition:opacity .2s;z-index:99}
.pd-toast.show{opacity:1}.pd-toast.err{background:#b91c1c}
</style>
<?= $shellShield ?>
</head>
<body>
<header class="pd-bar">
  <div class="pd-bar-l">
    <a class="pd-brand" href="/p" style="text-decoration:none" title="返回 ProDeck 项目目录">ProDeck</a>
    <a class="pd-btn sm" href="/p" title="返回全部项目">← 目录</a>
    <span class="pd-name" title="<?= $title ?>"><?= $title ?></span>
    <span class="pd-badge"><?= htmlspecialchars($kind) ?> · v<?= $verNum ?></span>
    <?php if ($isSuper): ?>
    <span class="pd-badge adm">超级管理员</span>
    <?php elseif ($isObserver || !empty($policy['no_export'])): ?>
    <span class="pd-badge sec">🔒 <?= $isObserver ? '观察员只读' : '受保护只读' ?> · 禁导出/打印/转发</span>
    <?php endif; ?>
    <span class="pd-live" id="pdLiveNote" hidden></span>
  </div>
  <div class="pd-bar-r">
    <?php if (($rank >= 4 || $canManage) && count($versions) > 1): ?>
    <select class="pd-btn sm" onchange="if(this.value)location.href=this.value" aria-label="切换版本">
      <?php foreach ($versions as $v):
        $vUrl = $prefix . rawurlencode($slug) . '/v' . (int)$v['version'] . ($token !== '' ? '?t=' . rawurlencode($token) : '');
      ?>
      <option value="<?= htmlspecialchars($vUrl) ?>" <?= (int)$v['version'] === $verNum ? 'selected' : '' ?>>
        v<?= (int)$v['version'] ?><?= $v['status'] === 'active' ? ' (active)' : '' ?>
      </option>
      <?php endforeach; ?>
    </select>
    <?php endif; ?>
    <?php if ($kind === 'dynamic' && $rank >= 3 && !$isObserver): ?>
    <button type="button" class="pd-btn primary" id="pdEditToggle">✏️ 编辑模式</button>
    <?php endif; ?>
    <?php if (!$isObserver): ?>
    <button type="button" class="pd-btn" id="pdDrawerToggle">💬 协作 <span class="pd-dot" id="pdOpenCount" hidden></span></button>
    <?php endif; ?>
    <?php if ($kind !== 'dynamic' && !empty($policy['allow_raw_open'])): ?>
    <a class="pd-btn" href="<?= htmlspecialchars($rawUrl) ?>" target="_blank" rel="noopener">⛶ 纯净全屏</a>
    <?php endif; ?>
    <?php if ($rank >= 4 || $canManage): ?>
    <a class="pd-btn" href="<?= htmlspecialchars($manageUrl, ENT_QUOTES, 'UTF-8') ?>">⚙ 编辑 / 分享 / 版本</a>
    <?php elseif (!$isAuthed): ?>
    <a class="pd-btn primary" href="<?= htmlspecialchars($buildLoginUrl(false), ENT_QUOTES, 'UTF-8') ?>">登录以编辑</a>
    <?php elseif ($isObserver): ?>
    <a class="pd-btn sm" href="/logout">退出</a>
    <?php endif; ?>
  </div>
</header>

<div class="pd-main">
  <div class="pd-stage">
    <?php if ($kind === 'dynamic'): ?>
    <div class="pd-dyn-wrap"><div id="pdDynamicRoot"></div></div>
    <?php else: ?>
    <iframe class="pd-iframe" sandbox="<?= $iframeSandbox ?>"
            src="<?= htmlspecialchars($rawUrl) ?>" title="<?= $title ?>"></iframe>
    <?php endif; ?>
  </div>

  <?php if (!$isObserver): ?>
  <aside class="pd-drawer" id="pdDrawer">
    <div class="pd-drawer-h">
      <span>协作与批注</span>
      <button type="button" class="pd-link-btn" id="pdDrawerClose">收起</button>
    </div>
    <div style="padding:8px 14px;border-bottom:1px solid var(--border)">
      <div class="pd-muted" style="margin-bottom:4px">项目协作者（你的角色：<b><?= htmlspecialchars($actorCtx['prodeck_role']) ?></b>）</div>
      <div id="pdCollabList"></div>
    </div>
    <div class="pd-drawer-tabs">
      <button type="button" class="pd-tab on" data-cmt-tab="open">待处理</button>
      <button type="button" class="pd-tab" data-cmt-tab="resolved">已解决</button>
      <button type="button" class="pd-tab" data-cmt-tab="all">全部</button>
    </div>
    <div class="pd-drawer-body" id="pdCommentList"></div>
    <?php if ($rank >= 2): ?>
    <form class="pd-drawer-foot" id="pdCommentForm">
      <input class="pd-in" id="pdCommentAnchor" placeholder="关联区块 / 页面（可选，如：首页 KPI）">
      <textarea class="pd-ta" id="pdCommentBody" rows="3" placeholder="发表评论、批注或修改建议…" required></textarea>
      <button type="submit" class="pd-btn primary" style="justify-content:center">发送评论</button>
    </form>
    <?php else: ?>
    <div class="pd-drawer-foot">
      <div class="pd-muted">当前为只读浏览模式；登录后可评论、协作与编辑。</div>
      <?php if (!$isAuthed): ?>
      <a class="pd-btn primary" style="justify-content:center" href="<?= htmlspecialchars($buildLoginUrl(false), ENT_QUOTES, 'UTF-8') ?>">登录以参与编辑 →</a>
      <?php endif; ?>
    </div>
    <?php endif; ?>
  </aside>
  <?php endif; ?>
</div>

<div class="pd-toast" id="pdToast"></div>
<script src="/assets/prodeck-app.js?v=<?= (int)@filemtime(__DIR__ . '/assets/prodeck-app.js') ?>"></script>
<script>createProDeck(<?= $bootJson ?>);</script>
</body>
</html>
<?php
    exit;
}

// ═══════════════════════════════════════════════════════════════════════
// 模式 B：原始文件安全出流（子资源或 ?raw=1，严格防穿越 + CSP sandbox + 内容防泄漏注入）
// ═══════════════════════════════════════════════════════════════════════
$base = rh_root() . '/' . $slug . '/' . $verNum;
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

$ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));

// 受保护内容禁止在浏览器顶级标签直接打开/另存 raw HTML 或下载 CSV/PDF
if ((!empty($policy['no_export']) || !empty($policy['anti_scrape'])) && empty($actorCtx['is_super_admin'])) {
    $secDest = strtolower((string)($_SERVER['HTTP_SEC_FETCH_DEST'] ?? ''));
    if (in_array($ext, ['html', 'htm'], true) && $secDest === 'document') {
        $renderDenied(403, '禁止直接打开原始页面', '受保护项目仅允许在 ProDeck 安全视图内浏览，禁止直接打开或下载原始 HTML。', $prefix . rawurlencode($slug), '返回安全视图');
    }
    if (in_array($ext, ['pdf', 'csv', 'docx', 'xlsx', 'pptx', 'zip'], true) && !empty($policy['no_export'])) {
        $renderDenied(403, '禁止导出下载', '当前安全策略禁止导出或下载此文件类型（' . strtoupper($ext) . '）。');
    }
}

rh_log_view($pid, $verNum, '/' . $relNorm);

header('Content-Type: ' . rh_mime($file));
header('Content-Disposition: inline');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: SAMEORIGIN');
header('Referrer-Policy: same-origin');
header('X-Robots-Tag: ' . $pdRobotsHeader);
if (in_array($ext, ['html', 'htm', 'svg'], true)) {
    $cspSandbox = !empty($policy['no_export'])
        ? 'sandbox allow-scripts allow-same-origin'
        : 'sandbox allow-scripts allow-same-origin allow-popups allow-popups-to-escape-sandbox allow-modals allow-downloads';
    header('Content-Security-Policy: ' . $cspSandbox);
}
if ($vis === 'public' && empty($policy['no_export']) && empty($policy['bind_page_device']) && $share === null) {
    header($ext === 'html' || $ext === 'htm' ? 'Cache-Control: public, max-age=300' : 'Cache-Control: public, max-age=86400');
} else {
    header('Cache-Control: private, no-store, no-cache, must-revalidate');
    header('Pragma: no-cache');
    header('Vary: Cookie');
}

// HTML 文件按需注入导航参数透传脚本 + 防导出/防打印/防复制/防抓取/水印护盾
$needHtmlTransform = in_array($ext, ['html', 'htm'], true) && (
    $token !== '' || $pageToken !== '' || !empty($policy['no_export']) || !empty($policy['no_print'])
    || !empty($policy['no_copy']) || !empty($policy['anti_scrape']) || !empty($policy['watermark'])
);
if ($needHtmlTransform) {
    $rawHtml = (string)file_get_contents($file);
    $inject = pd_nav_bridge_html($token, $pageToken) . pd_protection_shield_html($policy, $shieldMeta);
    $outHtml = pd_inject_html_response($rawHtml, $inject, $token, $pageToken);
    header('Content-Length: ' . (string)strlen($outHtml));
    echo $outHtml;
    exit;
}

header('Content-Length: ' . (string)filesize($file));
readfile($file);
