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

$pMem = rh_create_project('team-doc', '团队手册', '公开给内部成员', 'members', 'Seven', 'static', '林下,手册');
rh_publish_static_files('team-doc', [['name' => 'index.html', 'content' => '<h1>Team</h1>']], 'v1', 'Seven');
$pLink = rh_create_project('secret-link', '仅链接项目', '默认仅链接与协作者可见', 'link', 'Seven', 'dynamic', 'Moodio');
check('创建测试项目 team-doc / secret-link', !empty($pMem['ok']) && !empty($pLink['ok']));

// 2a. prodeck_editor 角色：拥有 prodeck、无 settings/users、纯前台成员、全项目可编辑管理
$_SESSION = ['admin_login' => true, 'admin_user' => 'Yanru', 'admin_role' => 'prodeck_editor', 'admin_name' => 'Yanru'];
check('prodeck_editor 拥有 prodeck 权限', has_perm('prodeck'));
check('prodeck_editor 不拥有 settings 权限', !has_perm('settings'));
check('prodeck_editor 不拥有 users 权限', !has_perm('users'));
check('prodeck_editor 具备 pd_can_manage()', pd_can_manage());
check('prodeck_editor 识别为纯前台目录用户', pd_is_portal_only_user());
$accEditor = pd_accessible_projects();
check('prodeck_editor 可见全部 2 个项目', count($accEditor) === 2, 'got ' . count($accEditor));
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
check('sales 仅看见 members 项目，看不见 link 项目', count($accSales) === 1 && $accSales[0]['slug'] === 'team-doc');

// 2d. 前台会员 + 显式协作者：可见 members 项目 + 被授权的 link 项目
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
    $r1 = req_http($port, 'GET', '/p', ['Accept' => 'text/html']);
    check('浏览器未登录访问 /p 返回 302', $r1['status'] === 302, 'got ' . $r1['status']);
    check('/p 跳转至 /login/?redirect=%2Fp', ($r1['headers']['location'] ?? '') === '/login/?redirect=%2Fp', $r1['headers']['location'] ?? '');
    check('/p 携带 no-store 防缓存头', str_contains(strtolower($r1['headers']['cache-control'] ?? ''), 'no-store'));

    $r2 = req_http($port, 'GET', '/p/', ['Accept' => 'text/html']);
    check('浏览器未登录访问 /p/ 返回 302', $r2['status'] === 302, 'got ' . $r2['status']);

    $r3 = req_http($port, 'GET', '/p', ['Accept' => '*/*', 'User-Agent' => 'ProDeck-CLI/1.0']);
    check('CLI 未登录访问 /p 返回 403', $r3['status'] === 403, 'got ' . $r3['status']);

    $r4 = req_http($port, 'GET', '/api/prodeck?action=list', ['Accept' => 'application/json']);
    check('匿名调用 /api/prodeck?action=list 返回 401', $r4['status'] === 401, 'got ' . $r4['status']);

    $r5 = req_http($port, 'POST', '/api/prodeck', ['Content-Type' => 'application/json'], json_encode(['action' => 'project_create', 'slug' => 'hack', 'name' => 'Hack']));
    check('匿名调用 project_create 返回 403', $r5['status'] === 403, 'got ' . $r5['status']);

    $r6 = req_http($port, 'GET', '/login/?redirect=%2Fp', ['Accept' => 'text/html']);
    check('/login/?redirect=%2Fp 显示 ProDeck 登录提示', $r6['status'] === 200 && str_contains($r6['body'], 'ProDeck 项目访问登录'));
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
