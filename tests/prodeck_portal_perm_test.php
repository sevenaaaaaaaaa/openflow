<?php
declare(strict_types=1);
/**
 * ProDeck 独立权限项 `prodeck` 与前台目录 `/p` 回归测试
 */

$root = dirname(__DIR__);
$pass = 0; $fail = 0;
function check(string $label, bool $cond, string $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  ✓ {$label}\n"; }
    else { $fail++; echo "  ✗ {$label}" . ($detail !== '' ? " ({$detail})" : '') . "\n"; }
}

$tmpData = sys_get_temp_dir() . '/of-pd-portal-' . getmypid() . '-' . bin2hex(random_bytes(3));
@mkdir($tmpData, 0777, true);
putenv('OF_DATA_DIR=' . $tmpData);
putenv('OF_UPLOAD_DIR=' . $tmpData . '/uploads');

require_once $root . '/admin/config.php';
require_once $root . '/lib/ProDeck.php';

echo "── 1. 独立权限项 prodeck 静态与 RBAC 校验 ──\n";
check('of_perm_registry() 包含 prodeck', in_array('prodeck', of_perm_registry(), true));
check('admin 角色自动拥有 prodeck', in_array('prodeck', role_perms()['admin'] ?? [], true));
check('marketing 默认不含 prodeck', !in_array('prodeck', role_perms()['marketing'] ?? [], true));
check('sales 默认不含 prodeck', !in_array('prodeck', role_perms()['sales'] ?? [], true));

$adminProdeckSrc = (string)file_get_contents($root . '/admin/prodeck.php');
check('admin/prodeck.php 改为 require_perm(prodeck)', str_contains($adminProdeckSrc, "require_perm('prodeck')"));
check('admin/prodeck.php 不再依赖 require_perm(settings)', !str_contains($adminProdeckSrc, "require_perm('settings')"));
check('admin/roles.php 展示 prodeck 权限分组', str_contains((string)file_get_contents($root . '/admin/roles.php'), "'prodeck'"));
check('.htaccess 路由 /p 与 /p/', str_contains((string)file_get_contents($root . '/.htaccess'), 'RewriteRule ^p/?$ p.php'));
check('router.php 镜像 /p 与 /p/', str_contains((string)file_get_contents($root . '/router.php'), "'~^/p/?$~'"));

echo "\n── 2. 角色隔离与可访问项目过滤 ──\n";
json_write(DATA_DIR . '/roles.json', [
    'prodeck_editor' => ['label' => 'ProDeck 协作编辑', 'perms' => ['prodeck', 'security']],
]);

$pPub = rh_create_project('open-deck', '公开浏览项目', '免登录可看，登录可编辑', 'public', 'Seven', 'dynamic', 'Moodio,Deck');
$pMem = rh_create_project('team-doc', '团队手册', '仅内部成员可见', 'members', 'Seven', 'static', '林下,手册');
rh_publish_static_files('team-doc', [['name' => 'index.html', 'content' => '<h1>Team</h1>']], 'v1', 'Seven');
$pLink = rh_create_project('secret-link', '仅链接项目', '默认仅链接与协作者可见', 'link', 'Seven', 'dynamic', 'Moodio');
check('创建测试项目 open-deck / team-doc / secret-link', !empty($pPub['ok']) && !empty($pMem['ok']) && !empty($pLink['ok']));

// 2.0 匿名访客：仅见公开浏览项目（只读），不可编辑/管理，不可见私密项目
$_SESSION = [];
$accGuest = pd_accessible_projects();
check('匿名访客可见公开项目且隐藏私密项目', count($accGuest) === 1 && $accGuest[0]['slug'] === 'open-deck', 'got ' . count($accGuest));
check('匿名访客角色为 viewer 且不可编辑/管理', ($accGuest[0]['role'] ?? '') === 'viewer' && empty($accGuest[0]['can_edit']) && empty($accGuest[0]['can_manage']));

// 2a. prodeck_editor 角色：拥有 prodeck、无 settings/users、纯前台成员、全项目可编辑管理
$_SESSION = ['admin_login' => true, 'admin_user' => 'Yanru', 'admin_role' => 'prodeck_editor', 'admin_name' => 'Yanru'];
check('prodeck_editor 拥有 prodeck 权限', has_perm('prodeck'));
check('prodeck_editor 不拥有 settings 权限', !has_perm('settings'));
check('prodeck_editor 不拥有 users 权限', !has_perm('users'));
check('prodeck_editor 具备 pd_can_manage()', pd_can_manage());
check('prodeck_editor 识别为纯前台目录用户', pd_is_portal_only_user());
$accEditor = pd_accessible_projects();
check('prodeck_editor 可见全部 3 个项目', count($accEditor) === 3, 'got ' . count($accEditor));
check('prodeck_editor 对项目具备 editor 角色与管理权', ($accEditor[0]['role'] ?? '') === 'editor' && !empty($accEditor[0]['can_manage']));

// 2b. admin 角色：不视为纯前台目录用户，具备 owner
$_SESSION = ['admin_login' => true, 'admin_user' => 'Seven', 'admin_role' => 'admin', 'admin_name' => '超级管理员'];
check('admin 具备 pd_can_manage()', pd_can_manage());
check('admin 不识别为纯前台目录用户', !pd_is_portal_only_user());
$accAdmin = pd_accessible_projects();
check('admin 为 owner 角色', ($accAdmin[0]['role'] ?? '') === 'owner');

// 2c. sales 角色（无 prodeck 权限）：不能管理，默认看不见 link-only 项目
$_SESSION = ['admin_login' => true, 'admin_user' => 'sales', 'admin_role' => 'sales', 'admin_name' => '销售'];
check('sales 不具备 pd_can_manage()', !pd_can_manage());
$accSales = pd_accessible_projects();
$salesSlugs = array_column($accSales, 'slug');
check('sales 可见 public + members，看不见 link 项目', count($accSales) === 2 && in_array('open-deck', $salesSlugs, true) && in_array('team-doc', $salesSlugs, true));

// 2d. 前台会员 + 显式协作者：可见 public + members 项目 + 被授权的 link 项目
$linkProj = rh_project('secret-link');
pd_set_collaborator((int)$linkProj['id'], 'alice@example.com', 'Alice', 'editor');
$_SESSION = ['member_id' => 'm_1', 'member_email' => 'alice@example.com', 'member_name' => 'Alice'];
$accMember = pd_accessible_projects();
$bySlug = [];
foreach ($accMember as $item) $bySlug[$item['slug']] = $item;
check('前台会员可见被显式授权的 link 项目且角色为 editor', isset($bySlug['secret-link']) && $bySlug['secret-link']['role'] === 'editor');
check('前台会员可见 members 项目且角色为 commenter', isset($bySlug['team-doc']) && $bySlug['team-doc']['role'] === 'commenter');
check('前台会员不具备后台管理权', empty($bySlug['team-doc']['can_manage']));

echo "\n── 3. HTTP 实测 /p 与 /api/prodeck ──\n";
$sock = @stream_socket_server('tcp://127.0.0.1:0');
$addr = $sock ? stream_socket_get_name($sock, false) : '';
if ($sock) fclose($sock);
$port = $addr ? (int)explode(':', $addr)[1] : 18992;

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
check('测试 HTTP 服务启动', $ready);

function req_http(int $port, string $method, string $path, array $headers = [], string $body = ''): array {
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
    $map = [];
    foreach (array_slice($raw, 1) as $line) {
        if (str_contains($line, ':')) {
            [$k, $v] = explode(':', $line, 2);
            $map[strtolower(trim($k))] = trim($v);
        }
    }
    return ['status' => $status, 'headers' => $map, 'body' => $out];
}

if ($ready) {
    // 1) 匿名访客直接浏览 /p 与 /p/（免登录 200，展示公开项目，隐藏私密项目，显示登录以编辑）
    $r1 = req_http($port, 'GET', '/p', ['Accept' => 'text/html']);
    check('匿名访问 /p 免登录直接返回 200', $r1['status'] === 200, 'got ' . $r1['status']);
    check('/p 展示公开项目 open-deck 且不暴露私密项目 team-doc', str_contains($r1['body'], 'open-deck') && !str_contains($r1['body'], 'team-doc'));
    check('/p 为访客展示「登录以编辑」且不含新建按钮', str_contains($r1['body'], '登录以编辑') && !str_contains($r1['body'], 'id="pdNewBtn"'));
    check('/p 带 X-Robots-Tag: noindex, nofollow', str_contains(strtolower($r1['headers']['x-robots-tag'] ?? ''), 'noindex'));

    $r2 = req_http($port, 'GET', '/p/', ['Accept' => 'text/html']);
    check('匿名访问 /p/ 直接返回 200', $r2['status'] === 200, 'got ' . $r2['status']);

    // 1b) 搜索引擎 / AI 爬虫在 ProDeck 路由上硬拦截，robots.txt 同步屏蔽
    $rBot1 = req_http($port, 'GET', '/p', ['Accept' => 'text/html', 'User-Agent' => 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)']);
    check('Googlebot 访问 /p 返回 403', $rBot1['status'] === 403, 'got ' . $rBot1['status']);
    $rBot2 = req_http($port, 'GET', '/p/open-deck', ['Accept' => 'text/html', 'User-Agent' => 'Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko); compatible; GPTBot/1.2']);
    check('GPTBot 访问 /p/{slug} 返回 403', $rBot2['status'] === 403, 'got ' . $rBot2['status']);
    $rBot3 = req_http($port, 'GET', '/api/prodeck?action=list', ['Accept' => 'application/json', 'User-Agent' => 'Mozilla/5.0 (compatible; Bytespider; spider-feedback@bytedance.com)']);
    check('Bytespider 访问 /api/prodeck 返回 403', $rBot3['status'] === 403, 'got ' . $rBot3['status']);
    $rRobots = req_http($port, 'GET', '/robots.txt');
    check('robots.txt 屏蔽 /p/ 与 /prodeck', str_contains($rRobots['body'], 'Disallow: /p/') && str_contains($rRobots['body'], 'Disallow: /prodeck'));

    // 2) 匿名直接浏览公开项目 /p/open-deck -> 200 只读 + 登录以编辑入口
    $r3 = req_http($port, 'GET', '/p/open-deck', ['Accept' => 'text/html']);
    check('匿名浏览公开项目 /p/open-deck 返回 200', $r3['status'] === 200, 'got ' . $r3['status']);
    check('公开项目页为访客显示「登录以编辑」且无编辑模式按钮', str_contains($r3['body'], '登录以编辑') && !str_contains($r3['body'], 'id="pdEditToggle"'));

    // 3) 私密项目 /p/team-doc 仍需登录（302 -> /login/?redirect=...）
    $r3b = req_http($port, 'GET', '/p/team-doc', ['Accept' => 'text/html']);
    check('私密 members 项目仍触发 302 登录跳转', $r3b['status'] === 302 && ($r3b['headers']['location'] ?? '') === '/login/?redirect=%2Fp%2Fteam-doc', 'got ' . $r3b['status']);

    // 4) 匿名 API：list 仅返回公开项目；所有写/编辑/评论操作均返回 403
    $r4 = req_http($port, 'GET', '/api/prodeck?action=list', ['Accept' => 'application/json']);
    $d4 = json_decode($r4['body'], true);
    check('匿名 /api/prodeck?action=list 返回 200 且仅含公开项目', $r4['status'] === 200 && ($d4['logged_in'] ?? true) === false && count($d4['projects'] ?? []) === 1 && ($d4['projects'][0]['slug'] ?? '') === 'open-deck');

    $r5 = req_http($port, 'POST', '/api/prodeck', ['Content-Type' => 'application/json'], json_encode(['action' => 'project_create', 'slug' => 'hack', 'name' => 'Hack']));
    check('匿名调用 project_create 返回 403', $r5['status'] === 403, 'got ' . $r5['status']);

    $r6 = req_http($port, 'POST', '/api/prodeck', ['Content-Type' => 'application/json'], json_encode(['action' => 'state_save', 'slug' => 'open-deck', 'state' => ['title' => 'x', 'blocks' => []]]));
    check('匿名对公开项目调用 state_save 编辑返回 403', $r6['status'] === 403, 'got ' . $r6['status']);

    $r7 = req_http($port, 'POST', '/api/prodeck', ['Content-Type' => 'application/json'], json_encode(['action' => 'comment', 'slug' => 'open-deck', 'body' => 'anon comment']));
    check('匿名对公开项目发表评论返回 403', $r7['status'] === 403, 'got ' . $r7['status']);

    $r8 = req_http($port, 'POST', '/api/prodeck', ['Content-Type' => 'application/json'], json_encode(['action' => 'project_update', 'slug' => 'open-deck', 'name' => 'Hacked']));
    check('匿名对公开项目调用 project_update 返回 403', $r8['status'] === 403, 'got ' . $r8['status']);
}

if (is_resource($proc)) {
    proc_terminate($proc);
    foreach ($pipes as $p) @fclose($p);
    proc_close($proc);
}
rh_rmtree($tmpData);

echo "\n" . str_repeat('─', 46) . "\n";
echo $fail === 0 ? "全部通过：{$pass} 项\n" : "通过 {$pass} 项，失败 {$fail} 项\n";
exit($fail === 0 ? 0 : 1);
