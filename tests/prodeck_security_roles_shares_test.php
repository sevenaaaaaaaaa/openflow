<?php
declare(strict_types=1);
/**
 * ProDeck 安全治理、精细化角色、首次登录设备绑定、防导出/打印/抓取与受限分享综合回归测试
 */

$root = dirname(__DIR__);
$pass = 0; $fail = 0;
function check(string $label, bool $cond, string $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  ✓ {$label}\n"; }
    else { $fail++; echo "  ✗ {$label}" . ($detail !== '' ? " ({$detail})" : '') . "\n"; }
}

$tmpData = sys_get_temp_dir() . '/of-pd-sec-' . getmypid() . '-' . bin2hex(random_bytes(3));
@mkdir($tmpData, 0777, true);
putenv('OF_DATA_DIR=' . $tmpData);
putenv('OF_UPLOAD_DIR=' . $tmpData . '/uploads');

require_once $root . '/admin/config.php';
require_once $root . '/lib/ProDeck.php';

echo "── 1. 多维度角色矩阵与 18 位强随机密码 ──\n";
$matrix = pd_role_matrix();
check('角色矩阵包含 6 级角色（含 super_admin 与 observer）', isset($matrix['super_admin'], $matrix['owner'], $matrix['editor'], $matrix['commenter'], $matrix['viewer'], $matrix['observer']));
$allCaps = array_keys(pd_capability_labels());
$superMissing = array_filter($allCaps, fn($c) => empty($matrix['super_admin']['caps'][$c]));
check('super_admin（Seven）拥有全部维度权限', count($superMissing) === 0, implode(',', $superMissing));
check('observer 禁止编辑/评论/导出/打印/复制/发版/删项目',
    !pd_role_has_cap('observer', 'edit_dynamic') &&
    !pd_role_has_cap('observer', 'comment') &&
    !pd_role_has_cap('observer', 'allow_export') &&
    !pd_role_has_cap('observer', 'allow_print') &&
    !pd_role_has_cap('observer', 'allow_copy') &&
    !pd_role_has_cap('observer', 'publish_version') &&
    !pd_role_has_cap('observer', 'delete_project')
);
$pw18 = pd_generate_strong_password(18);
check('生成的随机密码严格为 18 位且含大小写/数字/符号',
    strlen($pw18) === 18 &&
    preg_match('/[A-Z]/', $pw18) &&
    preg_match('/[a-z]/', $pw18) &&
    preg_match('/[0-9]/', $pw18) &&
    preg_match('/[^A-Za-z0-9]/', $pw18),
    $pw18
);

echo "\n── 2. 首次登录设备与浏览器绑定 + 更换设备自动销毁权限 ──\n";
json_write(DATA_DIR . '/roles.json', [
    'prodeck_observer' => ['label' => 'ProDeck 观察员', 'perms' => ['prodeck_observe']],
]);
$users = get_users();
foreach (['Mo1Z', 'Mo2T', 'Mo3J', 'Mo4Y'] as $u) {
    $users[$u] = [
        'password_hash' => password_hash(pd_generate_strong_password(18), PASSWORD_DEFAULT),
        'role' => 'prodeck_observer',
        'name' => '观察员 · ' . $u,
        'email' => '',
        'device_lock' => true,
    ];
}
save_users($users);

// 超级管理员 Seven 不受设备锁限制
$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 Chrome/131.0.0.0 Safari/537.36';
$_SERVER['REMOTE_ADDR'] = '10.0.0.1';
$sevenChk = pd_device_check_and_bind('Seven', $users['Seven']);
check('超级管理员 Seven 免受设备绑定锁限制', !empty($sevenChk['ok']) && empty($sevenChk['locked']));

// Mo1Z 首次登录（macOS + Chrome）
$_COOKIE = []; $GLOBALS['__pd_cookies'] = [];
$rFirst = pd_device_check_and_bind('Mo1Z', $users['Mo1Z'], 'macOS · Desktop · 1728x1117', 'Chrome 131', 'mac-fp-1');
check('Mo1Z 首次登录成功并自动绑定设备', !empty($rFirst['ok']) && !empty($rFirst['first_login']) && !empty($rFirst['session_nonce']));
$b1 = pd_device_binding_get('Mo1Z');
check('首次登录记录了设备名称、OS、浏览器且状态为 active',
    $b1 !== null && $b1['status'] === 'active' && $b1['os_family'] === 'macOS' && $b1['browser_family'] === 'Chrome' && str_contains((string)$b1['device_name'], 'macOS')
);

// 保存原设备 Cookie 与 Session
$origCookies = $_COOKIE;
$origGlobalCookies = $GLOBALS['__pd_cookies'];
$origNonce = (string)$rFirst['session_nonce'];

// 同设备同浏览器再次登录 → 放行
$rSame = pd_device_check_and_bind('Mo1Z', $users['Mo1Z'], 'macOS · Desktop · 1728x1117', 'Chrome 132', 'mac-fp-1');
check('Mo1Z 同设备同浏览器再次登录正常放行', !empty($rSame['ok']) && empty($rSame['first_login']));
$origNonce = (string)$rSame['session_nonce'];

// 模拟原设备在线会话
$_SESSION = [
    'admin_login' => true,
    'admin_user' => 'Mo1Z',
    'admin_role' => 'prodeck_observer',
    'admin_name' => '观察员 · Mo1Z',
    'pd_session_nonce' => $origNonce,
];
$aliveBefore = pd_enforce_active_device_session();
check('换设备前原设备在线会话有效', !empty($aliveBefore['ok']));

// 换另一台设备（Windows + Edge，且无原设备 Cookie）尝试登录 → 立即销毁登录权限！
$_COOKIE = []; $GLOBALS['__pd_cookies'] = [];
$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/131.0.0.0 Safari/537.36 Edg/131.0.0.0';
$_SERVER['REMOTE_ADDR'] = '198.51.100.77';
$rSwitch = pd_device_check_and_bind('Mo1Z', $users['Mo1Z'], 'Windows · Desktop · 1920x1080', 'Edge 131', 'win-fp-2');
check('Mo1Z 更换设备登录被拒且触发权限销毁', empty($rSwitch['ok']) && !empty($rSwitch['revoked']));
$bRev = pd_device_binding_get('Mo1Z');
check('数据库已标记 status=revoked 并记录尝试入侵的设备/浏览器',
    $bRev !== null && $bRev['status'] === 'revoked' && $bRev['active_session_nonce'] === '' &&
    str_contains((string)$bRev['revoked_attempt_device'], 'Windows') && str_contains((string)$bRev['revoked_attempt_browser'], 'Edge')
);

// 原设备即使带着原 Cookie 和原 Session，在线会话也已被同步销毁！
$_COOKIE = $origCookies; $GLOBALS['__pd_cookies'] = $origGlobalCookies;
$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 Chrome/131.0.0.0 Safari/537.36';
$_SESSION = [
    'admin_login' => true,
    'admin_user' => 'Mo1Z',
    'admin_role' => 'prodeck_observer',
    'pd_session_nonce' => $origNonce,
];
$aliveAfter = pd_enforce_active_device_session();
check('更换设备销毁权限后，原设备在线会话立即失效', empty($aliveAfter['ok']) && empty($_SESSION['admin_login']));

// 销毁后即使回到原设备重新登录，在超管重置前仍被拒绝
$rRetry = pd_device_check_and_bind('Mo1Z', $users['Mo1Z']);
check('权限销毁后原设备重试登录仍被拦截', empty($rRetry['ok']) && !empty($rRetry['revoked']));

// 超级管理员重置设备绑定 → 恢复并允许重新首次绑定
pd_device_reset('Mo1Z', 'Seven');
$_COOKIE = []; $GLOBALS['__pd_cookies'] = [];
$rAfterReset = pd_device_check_and_bind('Mo1Z', $users['Mo1Z']);
check('超级管理员重置后 Mo1Z 可重新首次绑定设备', !empty($rAfterReset['ok']) && !empty($rAfterReset['first_login']));

echo "\n── 3. 项目授权隔离、版本历史与增强分享限制 ──\n";
$pDaily = rh_create_project('lovart-global', 'Lovart 海外 · 每日增长报告', '日报测试', 'members', 'Seven', 'archive', 'Lovart海外,日报');
$pOther = rh_create_project('other-secret', '其他内部项目', '不应被 Mo1Z 看到', 'members', 'Seven', 'static', '内部');
check('创建测试项目 lovart-global 与 other-secret', !empty($pDaily['ok']) && !empty($pOther['ok']));

$dailyId = (int)$pDaily['project']['id'];
rh_set_protection($dailyId, [
    'no_export' => true, 'no_print' => true, 'no_copy' => true,
    'anti_scrape' => true, 'bind_page_device' => true, 'watermark' => true,
    'restrict_observers' => true, 'max_keep_versions' => 2,
]);
pd_set_collaborator($dailyId, 'Mo1Z', '观察员 · Mo1Z', 'observer');

$pubV1 = rh_publish_static_files('lovart-global', [
    ['name' => 'index.html', 'content' => '<!doctype html><meta http-equiv="refresh" content="0; url=1-core/cockpit.html"><body>v1-redirect</body>'],
    ['name' => '1-core/cockpit.html', 'content' => '<!doctype html><html><body><h1>VER_ONE_CONTENT</h1><button class="ckr-share-btn">分享 / 导出</button></body></html>'],
], 'v1 初始版', 'Seven');
$pubV2 = rh_publish_static_files('lovart-global', [
    ['name' => 'index.html', 'content' => '<!doctype html><meta http-equiv="refresh" content="0; url=1-core/cockpit.html"><body>v2-redirect</body>'],
    ['name' => '1-core/cockpit.html', 'content' => '<!doctype html><html><body><h1>VER_TWO_CONTENT</h1><button class="ckr-share-btn">分享 / 导出</button></body></html>'],
], 'v2 第二版', 'Seven');
check('发布 v1 与 v2 版本成功', !empty($pubV1['ok']) && !empty($pubV2['ok']));

// Mo1Z 仅可见被显式授权的 lovart-global，不可见 other-secret
$_SESSION = ['admin_login' => true, 'admin_user' => 'Mo1Z', 'admin_role' => 'prodeck_observer', 'admin_name' => '观察员 · Mo1Z'];
$moProjs = pd_accessible_projects();
check('观察员 Mo1Z 仅可见显式授权项目且角色为 observer/不可编辑',
    count($moProjs) === 1 && $moProjs[0]['slug'] === 'lovart-global' &&
    $moProjs[0]['role'] === 'observer' && empty($moProjs[0]['can_edit']) && empty($moProjs[0]['can_manage'])
);

// 创建锁定 v1 的单设备分享链接（跨设备自动吊销）+ 过期链接
$_SESSION = ['admin_login' => true, 'admin_user' => 'Seven', 'admin_role' => 'admin', 'admin_name' => '超级管理员'];
$shPinned = rh_make_share_ex('lovart-global', [
    'note' => '锁定v1单设备测试',
    'version_mode' => 'pinned',
    'pinned_version' => 1,
    'max_views' => 2,
    'max_devices' => 1,
    'revoke_on_device_mismatch' => true,
    'allowed_role' => 'observer',
    'allow_export' => -1,
    'allow_print' => -1,
    'allow_copy' => -1,
    'watermark_enabled' => true,
]);
$shExpired = rh_make_share_ex('lovart-global', [
    'note' => '已过期测试',
    'expires_at' => date('Y-m-d H:i:s', time() - 3600),
]);
check('创建锁定 v1 分享与过期分享成功', !empty($shPinned['ok']) && !empty($shExpired['ok']));

// 发布 v3 后，max_keep_versions=2 触发清理，但因为 v1 被有效分享锁定，v1 绝不会被误删！
$pubV3 = rh_publish_static_files('lovart-global', [
    ['name' => 'index.html', 'content' => '<!doctype html><html><body><h1>VER_THREE_CONTENT</h1></body></html>'],
], 'v3 第三版', 'Seven');
$versNow = array_column(rh_versions($dailyId), 'version');
check('版本自动清理永不删除被分享锁定的历史版本 v1', in_array(1, $versNow, true) && in_array(3, $versNow, true));

// 以匿名访客身份校验分享限制
$_SESSION = []; $_COOKIE = []; $GLOBALS['__pd_cookies'] = [];
$evExp = rh_evaluate_share($shExpired['token'], $dailyId, true, 'lovart-global');
check('已过期分享链接被拒绝', empty($evExp['ok']) && str_contains((string)$evExp['error'], '过期'));

$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) Chrome/131.0.0.0 Safari/537.36';
$evDev1 = rh_evaluate_share($shPinned['token'], $dailyId, true, 'lovart-global');
check('单设备锁定分享在设备 A 首次打开成功且指向锁定版本 v1', !empty($evDev1['ok']) && (int)$evDev1['target_version'] === 1);
$devACookies = $_COOKIE; $devAGlobals = $GLOBALS['__pd_cookies'];

// 设备 B（无设备 A 的 cookie）尝试打开同一分享链接 → 被拒且触发自动吊销！
$_COOKIE = []; $GLOBALS['__pd_cookies'] = [];
$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) Safari/604.1';
$evDev2 = rh_evaluate_share($shPinned['token'], $dailyId, true, 'lovart-global');
check('单设备分享转发到设备 B 立即失效并触发吊销', empty($evDev2['ok']) && !empty($evDev2['device_blocked']));

// 设备 A 再打开已被吊销的链接 → 同样失效
$_COOKIE = $devACookies; $GLOBALS['__pd_cookies'] = $devAGlobals;
$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) Chrome/131.0.0.0 Safari/537.36';
$evDev1Again = rh_evaluate_share($shPinned['token'], $dailyId, true, 'lovart-global');
check('跨设备触发吊销后原分享链接彻底失效', empty($evDev1Again['ok']));

// 测试随机参数页面令牌 ?_pdv= 跨设备失效
$ptok = pd_issue_page_token($dailyId, 'Mo1Z', 'nonce-1', 'dev-secret-A', hash('sha256', 'macos|chrome'), 0, 3);
$vSame = pd_verify_page_token($ptok, $dailyId, 'Mo1Z', 'nonce-1', 'dev-secret-A', hash('sha256', 'macos|chrome'), 0);
$vOtherDev = pd_verify_page_token($ptok, $dailyId, 'Mo1Z', 'nonce-1', 'dev-secret-B', hash('sha256', 'windows|edge'), 0);
check('页面随机参数令牌 ?_pdv= 同设备有效、转发其他设备立即失效', !empty($vSame['ok']) && empty($vOtherDev['ok']));

echo "\n── 4. HTTP 实测：防抓取 / 防导出护盾 / 版本锁定 / 跨设备失效 ──\n";
$shLatestObs = rh_make_share_ex('lovart-global', [
    'note' => 'HTTP实测观察员分享',
    'version_mode' => 'pinned',
    'pinned_version' => 1,
    'max_views' => 5,
    'max_devices' => 1,
    'revoke_on_device_mismatch' => false,
    'allowed_role' => 'observer',
    'allow_export' => -1,
    'allow_print' => -1,
    'allow_copy' => -1,
    'watermark_enabled' => true,
]);

$sock = @stream_socket_server('tcp://127.0.0.1:0');
$addr = $sock ? stream_socket_get_name($sock, false) : '';
if ($sock) fclose($sock);
$port = $addr ? (int)explode(':', $addr)[1] : 18995;

$env = array_merge($_ENV, [
    'OF_DATA_DIR' => $tmpData,
    'OF_UPLOAD_DIR' => $tmpData . '/uploads',
    'OF_ENV' => 'prod',
]);
$proc = proc_open([PHP_BINARY, '-S', "127.0.0.1:{$port}", $root . '/router.php'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root, $env);
$ready = false;
for ($i = 0; $i < 40; $i++) {
    $fp = @fsockopen('127.0.0.1', $port, $eno, $estr, 0.2);
    if ($fp) { fclose($fp); $ready = true; break; }
    usleep(50000);
}
check('HTTP 测试服务启动成功', $ready);

function http_call(int $port, string $method, string $path, array $headers = [], string $body = ''): array {
    $hdr = '';
    foreach ($headers as $k => $v) $hdr .= "{$k}: {$v}\r\n";
    $ctx = stream_context_create([
        'http' => [
            'method' => $method,
            'header' => $hdr,
            'content' => $body,
            'follow_location' => 0,
            'ignore_errors' => true,
            'timeout' => 5,
        ],
    ]);
    $out = (string)@file_get_contents("http://127.0.0.1:{$port}{$path}", false, $ctx);
    $raw = $http_response_header ?? [];
    $status = 0;
    if (!empty($raw[0]) && preg_match('/\s(\d{3})\s/', $raw[0], $m)) $status = (int)$m[1];
    $map = []; $cookies = [];
    foreach (array_slice($raw, 1) as $line) {
        if (str_contains($line, ':')) {
            [$k, $v] = explode(':', $line, 2);
            $lk = strtolower(trim($k));
            $val = trim($v);
            if ($lk === 'set-cookie') {
                $pair = explode(';', $val, 2)[0];
                if (str_contains($pair, '=')) {
                    [$ck, $cv] = explode('=', $pair, 2);
                    $cookies[trim($ck)] = trim($cv);
                }
            }
            $map[$lk] = $val;
        }
    }
    return ['status' => $status, 'headers' => $map, 'cookies' => $cookies, 'body' => $out];
}
function fmt_cookies(array $c): string {
    $parts = [];
    foreach ($c as $k => $v) $parts[] = "{$k}={$v}";
    return implode('; ', $parts);
}

if ($ready) {
    $macUa = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36';
    $winUa = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36 Edg/131.0.0.0';

    // 1) curl / Playwright 抓取受保护项目 → 403
    $rCurl = http_call($port, 'GET', '/p/lovart-global?t=' . $shLatestObs['token'], ['User-Agent' => 'curl/8.5.0']);
    check('curl 抓取受保护项目返回 403', $rCurl['status'] === 403, 'got ' . $rCurl['status']);
    $rPw = http_call($port, 'GET', '/p/lovart-global?t=' . $shLatestObs['token'], ['User-Agent' => 'Mozilla/5.0 HeadlessChrome/131.0 Playwright']);
    check('HeadlessChrome/Playwright 抓取返回 403', $rPw['status'] === 403, 'got ' . $rPw['status']);

    // 2) 设备 A 访问受限分享链接 → 自动 302 附带随机参数 _pdv=
    $rA1 = http_call($port, 'GET', '/p/lovart-global?t=' . $shLatestObs['token'], ['User-Agent' => $macUa, 'Accept' => 'text/html']);
    $locA = $rA1['headers']['location'] ?? '';
    check('设备 A 打开观察员链接自动签发随机参数 _pdv=', $rA1['status'] === 302 && str_contains($locA, '_pdv='), "status={$rA1['status']} loc={$locA}");
    $jarA = $rA1['cookies'];

    // 3) 设备 A 带着 cookie 访问 _pdv= 链接 → 200 且含防导出/防打印护盾、无纯净全屏按钮、无 allow-downloads
    $rA2 = http_call($port, 'GET', $locA, ['User-Agent' => $macUa, 'Accept' => 'text/html', 'Cookie' => fmt_cookies($jarA)]);
    $jarA = array_merge($jarA, $rA2['cookies']);
    check('设备 A 正常加载受保护外框 200 且包含防导出/打印护盾',
        $rA2['status'] === 200 &&
        str_contains($rA2['body'], 'data-pd-shield="1"') &&
        str_contains($rA2['body'], 'sandbox="allow-scripts allow-same-origin"') &&
        !str_contains($rA2['body'], '纯净全屏') &&
        !str_contains($rA2['body'], 'allow-downloads'),
        'status=' . $rA2['status']
    );

    // 4) 把设备 A 的完整随机参数链接（含 ?t= 和 ?_pdv=）转发给设备 B → 403 立即失效！
    $rB = http_call($port, 'GET', $locA, ['User-Agent' => $winUa, 'Accept' => 'text/html']);
    check('转发当前页随机参数链接到设备 B 立即返回 403 失效', $rB['status'] === 403, 'got ' . $rB['status']);

    // 5) 设备 A 加载 iframe 内的 index.html（验证 meta refresh 改写保留 _pdv）与 cockpit.html（验证锁定 v1 + 护盾注入）
    parse_str((string)parse_url($locA, PHP_URL_QUERY), $qA);
    $pdvA = (string)($qA['_pdv'] ?? '');
    $rIdx = http_call($port, 'GET', '/p/lovart-global/index.html?raw=1&t=' . $shLatestObs['token'] . '&_pdv=' . $pdvA, [
        'User-Agent' => $macUa, 'Cookie' => fmt_cookies($jarA), 'Sec-Fetch-Dest' => 'iframe',
    ]);
    check('iframe 内根 index.html 改写 meta refresh 自动透传 _pdv',
        $rIdx['status'] === 200 && str_contains($rIdx['body'], '1-core/cockpit.html') && str_contains($rIdx['body'], '_pdv=' . $pdvA)
    );

    $rCk = http_call($port, 'GET', '/p/lovart-global/1-core/cockpit.html?raw=1&t=' . $shLatestObs['token'] . '&_pdv=' . $pdvA, [
        'User-Agent' => $macUa, 'Cookie' => fmt_cookies($jarA), 'Sec-Fetch-Dest' => 'iframe',
    ]);
    check('锁定 v1 分享在 iframe 内正确返回 v1 内容且注入防导出/防打印/水印护盾',
        $rCk['status'] === 200 &&
        str_contains($rCk['body'], 'VER_ONE_CONTENT') &&
        !str_contains($rCk['body'], 'VER_TWO_CONTENT') &&
        str_contains($rCk['body'], 'data-pd-shield="1"') &&
        str_contains($rCk['body'], '.ckr-share-btn') &&
        !str_contains($rCk['headers']['content-security-policy'] ?? '', 'allow-downloads')
    );

    // 6) 观察员尝试在新标签页直接打开原始 HTML（Sec-Fetch-Dest: document）→ 403
    $rDirect = http_call($port, 'GET', '/p/lovart-global/1-core/cockpit.html?raw=1&t=' . $shLatestObs['token'] . '&_pdv=' . $pdvA, [
        'User-Agent' => $macUa, 'Cookie' => fmt_cookies($jarA), 'Sec-Fetch-Dest' => 'document',
    ]);
    check('受保护页面禁止在新标签直接打开 raw HTML（返回 403）', $rDirect['status'] === 403, 'got ' . $rDirect['status']);
}

if (is_resource($proc)) {
    proc_terminate($proc);
    foreach ($pipes as $p) @fclose($p);
    proc_close($proc);
}
rh_rmtree($tmpData);

echo "\n" . str_repeat('─', 52) . "\n";
echo $fail === 0 ? "全部通过：{$pass} 项\n" : "通过 {$pass} 项，失败 {$fail} 项\n";
exit($fail === 0 ? 0 : 1);
