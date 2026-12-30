<?php
declare(strict_types=1);
/**
 * 第四期契约测试：D1 URL 参数规范化 / D4 导航与权限统一 / D9 上下文抽屉与列表速览
 *
 *   php tests/admin_phase4_navigation_permissions_drawer_test.php
 *
 * 验证：
 *   1. D1：顶级页签统一 ?tab=、MFlow 嵌套页签统一 ?sub=（历史 mftab / view / sub 永久别名兼容），
 *      全仓后台链接不再生成旧参数；
 *   2. D4：工作台权限键（studio / content-hub / insights / automation / ecoflow）驱动页面守卫、
 *      侧栏/顶栏/齿轮/快速新建显隐与登录落地；细分权限角色不再看到点入 403 的入口；
 *   3. D9：上下文抽屉 API 新增 lead / customer / module / landing_page 运行时快照，
 *      列表页统一 data-of-drawer 触发（CRM 线索/客户、模块库、WebsFlow 落地页），
 *      /page-modules?edit= 自动展开编辑弹窗。
 */

$root = dirname(__DIR__);
$pass = 0;
$fail = 0;
$check = static function (bool $cond, string $msg) use (&$pass, &$fail): void {
    if ($cond) { $pass++; echo "  ✓ {$msg}\n"; }
    else { $fail++; echo "  ✗ {$msg}\n"; }
};
$read = static fn(string $rel): string => (string)file_get_contents($root . '/' . $rel);

$tmp = sys_get_temp_dir() . '/of_phase4_' . bin2hex(random_bytes(4));
@mkdir($tmp . '/db', 0755, true);
@mkdir($tmp . '/uploads', 0755, true);
$pw = 'test_' . bin2hex(random_bytes(8)); // 随机临时密码，不输出

$users = [];
foreach (['admin', 'marketing', 'sales', 'editor', 'landing-user', 'viewer'] as $u) {
    $users[$u] = [
        'password_hash' => password_hash($pw, PASSWORD_DEFAULT),
        'role'          => $u === 'landing-user' ? 'landing-user' : $u,
        'name'          => $u,
    ];
}
$users['landing-user']['role'] = 'landing-user';
file_put_contents($tmp . '/users.json', json_encode($users, JSON_UNESCAPED_UNICODE));
file_put_contents($tmp . '/onboarding.json', json_encode(['completed' => true]));
file_put_contents($tmp . '/roles.json', json_encode([
    'editor'       => ['label' => '内容编辑', 'perms' => ['articles']],
    'landing-user' => ['label' => '落地页运营', 'perms' => ['landing']],
    'viewer'       => ['label' => '只读访客', 'perms' => []],
], JSON_UNESCAPED_UNICODE));

file_put_contents($tmp . '/crm.json', json_encode([
    'leads' => [
        'lead@example.com' => [
            'email'      => 'lead@example.com',
            'name'       => '测试线索',
            'phone'      => '13800000000',
            'company'    => '测试公司',
            'stage'      => 'qualified',
            'score'      => 77,
            'owner'      => 'sales',
            'value'      => 5000,
            'source'     => 'demo',
            'tags'       => ['demo', '重点'],
            'follow_ups' => [['time' => '2026-12-01 10:00', 'owner' => 'sales', 'content' => '首次沟通']],
            'tasks'      => [['title' => '发送方案', 'done' => false, 'due' => '2026-12-30']],
        ],
    ],
], JSON_UNESCAPED_UNICODE));
file_put_contents($tmp . '/customers.json', json_encode([[
    'id'             => 'cus_t1',
    'lead_key'       => 'lead@example.com',
    'name'           => '测试客户',
    'email'          => 'lead@example.com',
    'company'        => '测试公司',
    'plan_type'      => 'saas',
    'arr'            => 12000,
    'contract_start' => '2026-01-01',
    'contract_end'   => '2027-01-01',
    'health'         => 'healthy',
    'status'         => 'active',
    'notes'          => '年度合同',
]], JSON_UNESCAPED_UNICODE));
file_put_contents($tmp . '/page-modules.json', json_encode([[
    'id'          => 'mdl_t1',
    'name'        => '测试模块',
    'type'        => 'text',
    'description' => '可复用文本模块',
    'enabled'     => true,
    'block'       => ['title' => '标题', 'content' => '内容'],
    'created_at'  => '2026-12-01 10:00:00',
]], JSON_UNESCAPED_UNICODE));
file_put_contents($tmp . '/landing-pages.json', json_encode([[
    'id'      => 'lp1',
    'slug'    => 'demo',
    'title'   => '演示页',
    'modules' => ['mdl_t1'],
]], JSON_UNESCAPED_UNICODE));

$serverProc = null;
$cleanup = static function () use (&$serverProc, $tmp): void {
    if (is_resource($serverProc)) {
        @proc_terminate($serverProc);
        @proc_close($serverProc);
        $serverProc = null;
    }
    if (is_dir($tmp)) {
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($tmp, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $f) { $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname()); }
        @rmdir($tmp);
    }
};
register_shutdown_function($cleanup);

putenv('OF_DATA_DIR=' . $tmp);
putenv('OF_UPLOAD_DIR=' . $tmp . '/uploads');
$_SERVER['HTTP_HOST'] = 'nownexts.com';
$_SERVER['REQUEST_URI'] = '/studio';
$_SERVER['REQUEST_METHOD'] = 'GET';
ob_start();
require_once $root . '/admin/config.php';
ob_end_clean();
if (function_exists('restore_exception_handler')) restore_exception_handler();

echo "=== 第四期：D1 URL 规范化 / D4 导航权限统一 / D9 抽屉速览 ===\n\n";

// ─────────────────────────────────────────────────────────────
echo "── 1. D1 URL 参数规范化与旧别名兼容 ──\n";
$legacyHits = [];
$scanDirs = ['admin', 'includes', 'lib', 'api', 'contracts'];
foreach ($scanDirs as $dir) {
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/' . $dir, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        if (!$f->isFile()) continue;
        $rel = str_replace($root . '/', '', $f->getPathname());
        $raw = (string)file_get_contents($f->getPathname());
        if (str_contains($raw, 'mftab=') || str_contains($raw, 'landing-pages?view=') || str_contains($raw, 'landing-pages?sub=')) {
            $legacyHits[] = $rel;
        }
    }
}
$check($legacyHits === [], '后台/库/接口/契约代码不再生成 mftab= 或 landing-pages?view=/sub= 旧链接' . ($legacyHits ? '：' . implode(', ', $legacyHits) : ''));

$mflow = $read('lib/MFlowWorkspace.php');
$check(str_contains($mflow, "\$opts['tab_param'] ?? 'sub'")
    && str_contains($mflow, "\$_GET['mftab']")
    && str_contains($mflow, 'mftab 参数永久作为别名兼容'),
    'MFlow 嵌套页签 canonical 为 ?sub=，并用 mftab 历史别名兜底');
$check(str_contains($read('admin/content-hub.php'), "'tab_param'   => 'sub'"),
    'content-hub 以 sub 作为 MFlow 嵌套页签参数渲染');
$lpSrc = $read('admin/landing-pages.php');
$check(str_contains($lpSrc, "\$_GET['tab'] ?? \$_GET['view'] ?? \$_GET['sub'] ?? \$defaultView")
    && str_contains($lpSrc, "'sub_param'   => 'tab'")
    && !str_contains($lpSrc, 'landing-pages?view='),
    'landing-pages canonical 为 ?tab=，同时兼容 view / sub 历史别名');
$wfWs = $read('lib/WebsFlowWorkspace.php');
$check(str_contains($wfWs, "\$rawSub = \$opts['sub'] ?? \$_GET[\$subParam] ?? null;")
    && str_contains($wfWs, "if ((\$rawSub === null || \$rawSub === '') && \$subParam === 'tab')")
    && str_contains($wfWs, "\$_GET['view'] ?? \$_GET['sub'] ?? null"),
    'WebsFlow 嵌套页签 canonical ?tab=，并兼容 view / sub');

// ─────────────────────────────────────────────────────────────
echo "\n── 2. D4 工作台权限键 / 守卫 / 登录落地 ──\n";
$registry = of_perm_registry();
$check(in_array('studio', $registry, true) && in_array('content-hub', $registry, true) && in_array('ecoflow', $registry, true),
    '权限注册表包含工作台入口键 studio / content-hub / ecoflow');
$wm = of_workspace_access_map();
$check(array_keys($wm) === ['studio', 'content-hub', 'insights', 'automation', 'ecoflow'],
    'of_workspace_access_map() 固定输出五大工作台入口');
$check(in_array('settings', admin_workspace_perms('studio'), true)
    && in_array('articles', admin_workspace_perms('content-hub'), true)
    && in_array('pages', admin_workspace_perms('content-hub'), true)
    && in_array('analytics', admin_workspace_perms('insights'), true)
    && in_array('email', admin_workspace_perms('automation'), true)
    && in_array('crm', admin_workspace_perms('ecoflow'), true)
    && in_array('commerce', admin_workspace_perms('ecoflow'), true),
    '工作台权限键覆盖历史细粒度权限别名与 settings 兼容');

$hostGuards = [
    'admin/studio.php'      => 'studio',
    'admin/content-hub.php' => 'content-hub',
    'admin/insights.php'    => 'insights',
    'admin/automation.php'  => 'automation',
    'admin/ecoflow.php'     => 'ecoflow',
];
foreach ($hostGuards as $rel => $key) {
    $check(str_contains($read($rel), "require_workspace('{$key}')"), "{$rel} 使用统一工作台守卫 require_workspace('{$key}')");
}
$check(str_contains($read('admin/landing-pages.php'), "require_any_perm(['landing', 'conversion', 'pages'], 'landing')"),
    'landing-pages 使用 landing / conversion / pages 统一守卫');
$check(str_contains($read('admin/flow.php'), "require_any_perm(['flow', 'canvas', 'settings'], 'flow')")
    && str_contains($read('admin/dashboard.php'), "require_any_perm(['dashboard', 'settings'], 'dashboard')"),
    'flow / dashboard 专项页守卫与侧栏入口权限一致');
$check(str_contains($read('admin/project-profiles.php'), "require_perm('settings')"),
    'project-profiles 不再仅登录可进，与导航 settings 权限对齐');

$childGuards = [
    'admin/articles.php'      => ['articles', 'content-hub', 'settings'],
    'admin/pages-list.php'    => ['pages', 'content-hub', 'settings'],
    'admin/downloads.php'     => ['downloads', 'content-hub', 'settings'],
    'admin/media.php'         => ['media', 'content-hub', 'settings'],
    'admin/email.php'         => ['email', 'automation', 'settings'],
    'admin/forms.php'         => ['forms', 'automation', 'settings'],
    'admin/social.php'        => ['social', 'automation', 'settings'],
    'admin/cdp.php'           => ['cdp', 'leads', 'analytics', 'settings'],
    'admin/abtests.php'       => ['abtests', 'analytics', 'settings'],
    'admin/tracking.php'      => ['tracking', 'analytics', 'settings'],
    'admin/orders.php'        => ['shop-settings', 'commerce', 'settings'],
    'admin/agent.php'         => ['studio', 'settings'],
];
$seoSrc = $read('admin/seo-center.php');
$check((bool)preg_match("/'console'\s*=>\s*\[[^\]]*'seo-console'/", $seoSrc),
    'SEO 中心站长工具页签使用 seo-console 权限（不再误用 settings）');
foreach ($childGuards as $rel => $perms) {
    $src = $read($rel);
    $okGuard = false;
    if (preg_match('/require_any_perm\(\s*\[([^\]]*)\]/', $src, $m)) {
        preg_match_all("/'([^']+)'/", $m[1], $pm);
        $okGuard = array_diff($perms, $pm[1]) === [];
    }
    $check($okGuard, "{$rel} 页守卫覆盖 " . implode(' / ', $perms));
}

$rolesSrc = $read('admin/roles.php');
$check(str_contains($rolesSrc, "'工作台入口' => ['studio','content-hub','ecoflow']"),
    '角色编辑器将 studio / content-hub / ecoflow 归为工作台入口权限组');

$_SESSION['admin_login'] = true;
$_SESSION['admin_user'] = 'tester';
$homeFor = static function (string $role): string {
    $_SESSION['admin_role'] = $role;
    return admin_default_home_path();
};
$check($homeFor('admin') === '/studio' && $homeFor('marketing') === '/studio' && $homeFor('sales') === '/studio',
    'admin / marketing / sales 登录落地仍为 /studio');
$check($homeFor('editor') === '/content-hub' && $homeFor('landing-user') === '/landing-pages' && $homeFor('viewer') === '/workspace',
    '自定义角色按可访问工作台顺序回退默认落地（editor→content-hub，landing-user→landing-pages，viewer→workspace）');
$_SESSION['admin_role'] = 'sales';
$check(admin_workspace_can('ecoflow') && admin_workspace_can('insights') && !admin_workspace_can('content-hub') && !admin_workspace_can('automation'),
    'sales 仅能进入其拥有权限键的工作台');
$_SESSION['admin_role'] = 'marketing';
$check(admin_workspace_can('studio') && admin_workspace_can('content-hub') && admin_workspace_can('insights')
    && admin_workspace_can('automation') && admin_workspace_can('ecoflow'),
    'marketing 拥有五大工作台入口权限键');

$cfg = $read('admin/config.php');
$check(str_contains($cfg, "\$__tabAllowed = [")
    && str_contains($cfg, 'if (empty($__tabAllowed[$tid])) continue;')
    && str_contains($cfg, "is_logged_in() && has_perm('settings')")
    && str_contains($cfg, "if (has_perm('settings')): ?>")
    && str_contains($cfg, "has_any_perm(['articles', 'content-hub', 'settings'])")
    && str_contains($cfg, 'aria-label="系统与设置"'),
    '顶栏主导航 / 项目档案选择器 / 设置齿轮 / 快速新建均按工作台权限与 settings 显隐');
$navSrc = $read('includes/admin-nav.php');
$check(str_contains($navSrc, "if (!admin_nav_allowed(\$__mi['perm'])) continue;")
    && str_contains($navSrc, "if (!admin_nav_allowed(\$s['perm'] ?? null)) continue;")
    && str_contains($navSrc, "foreach ((array)\$perm as \$p) if (has_perm(\$p)) return true;"),
    '侧栏导航树与全引擎矩阵复用 admin_nav_allowed() 数组权限过滤');
$check(str_contains($read('admin/articles.php'), "\$isAdminRole = ((\$_SESSION['admin_role'] ?? '') === 'admin')")
    && str_contains($read('admin/articles.php'), "<?php if (\$isAdminRole): ?><a href=\"<?=of_hub_url(['trash'=>1])?>\""),
    '文章管理回收站入口仅管理员可见（与 delete_guard_auto 防误删守卫一致）');

// ─────────────────────────────────────────────────────────────
echo "\n── 3. D4 真机登录落地与按角色页面可见性 ──\n";
$cli = static function (string $code) use ($root, $tmp): string {
    $cmd = 'OF_DATA_DIR=' . escapeshellarg($tmp)
        . ' OF_UPLOAD_DIR=' . escapeshellarg($tmp . '/uploads')
        . ' ' . escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($code)
        . ' 2>&1';
    return (string)shell_exec('cd ' . escapeshellarg($root) . ' && ' . $cmd);
};
$setupWf = "require " . var_export($root . '/admin/config.php', true) . "; "
    . "require " . var_export($root . '/lib/WebsFlowStudio.php', true) . "; "
    . "Database::reset(); wf_create_from_template('saas-growth', 'demo-lp', '演示落地页');";
$cli($setupWf);

// 找空闲端口并拉起 PHP 内置服务器（stderr 写文件，避免管道写满阻塞）
$sock = @stream_socket_server('tcp://127.0.0.1:0', $e1, $e2);
$port = 19080;
if ($sock) {
    $addr = (string)stream_socket_get_name($sock, false);
    if (preg_match('/:(\d+)$/', $addr, $m)) $port = (int)$m[1];
    fclose($sock);
}
$env = array_merge(getenv(), ['OF_DATA_DIR' => $tmp, 'OF_UPLOAD_DIR' => $tmp . '/uploads']);
$serverProc = proc_open(
    [PHP_BINARY, '-S', "127.0.0.1:{$port}", 'router.php'],
    [0 => ['pipe', 'r'], 1 => ['file', $tmp . '/server.log', 'a'], 2 => ['file', $tmp . '/server.log', 'a']],
    $pipes,
    $root,
    $env
);
for ($i = 0; $i < 80; $i++) {
    $fp = @fsockopen('127.0.0.1', $port, $e3, $e4, 0.2);
    if ($fp) { fclose($fp); break; }
    usleep(100000);
}
$http = static function (string $method, string $path, array $post = [], array &$cookies = []) use ($port): array {
    $headers = ['Host: 127.0.0.1:' . $port];
    if ($cookies) {
        $pairs = [];
        foreach ($cookies as $k => $v) $pairs[] = "{$k}={$v}";
        $headers[] = 'Cookie: ' . implode('; ', $pairs);
    }
    $content = '';
    if ($method === 'POST') {
        $content = http_build_query($post);
        $headers[] = 'Content-Type: application/x-www-form-urlencoded';
        $headers[] = 'Content-Length: ' . strlen($content);
    }
    $ctx = stream_context_create(['http' => [
        'method' => $method,
        'header' => implode("\r\n", $headers),
        'content' => $content,
        'follow_location' => 0,
        'ignore_errors' => true,
        'timeout' => 20,
    ]]);
    $body = (string)@file_get_contents("http://127.0.0.1:{$port}{$path}", false, $ctx);
    $hs = $http_response_header ?? [];
    $status = 0;
    $loc = '';
    foreach ($hs as $h) {
        if (preg_match('#^HTTP/\S+\s+(\d+)#', $h, $m)) $status = (int)$m[1];
        if (preg_match('#^Location:\s*(.+)$#i', $h, $m)) $loc = trim($m[1]);
        if (preg_match('#^Set-Cookie:\s*([^=]+)=([^;]+)#i', $h, $m)) $cookies[trim($m[1])] = trim($m[2]);
    }
    return ['status' => $status, 'location' => $loc, 'body' => $body];
};
$loginAs = static function (string $user) use ($http, $pw): array {
    $c = [];
    $p = $http('GET', '/login', [], $c);
    $csrf = '';
    if (preg_match('/name="_csrf_token" value="([^"]+)"/', $p['body'], $m)) $csrf = $m[1];
    $ans = '';
    if (preg_match('/(\d+)\s*\+\s*(\d+)\s*=\s*\?/u', $p['body'], $m)) $ans = (string)((int)$m[1] + (int)$m[2]);
    $r = $http('POST', '/login', [
        'username'    => $user,
        'password'    => $pw,
        'captcha'     => $ans,
        '_csrf_token' => $csrf,
    ], $c);
    return [$c, $r];
};
$hasTab = static fn(string $html, string $id): bool => str_contains($html, 'data-area-tab="' . $id . '"');
$hasPanel = static fn(string $html, string $id): bool => (bool)preg_match('/class="sb-panel[^"]*" data-area="' . preg_quote($id, '/') . '"/', $html);

[$adminC, $adminLogin] = $loginAs('admin');
$check($adminLogin['status'] === 302 && $adminLogin['location'] === '/studio',
    'admin 真机登录后 302 → /studio');
$adminStudio = $http('GET', '/studio', [], $adminC);
$check($adminStudio['status'] === 200 && $hasTab($adminStudio['body'], 'studio') && $hasTab($adminStudio['body'], 'touch')
    && $hasTab($adminStudio['body'], 'insight') && $hasTab($adminStudio['body'], 'personalize') && $hasTab($adminStudio['body'], 'sales')
    && str_contains($adminStudio['body'], 'aria-label="切换项目档案"')
    && str_contains($adminStudio['body'], 'href="/settings" class="cbtn"'),
    'admin /studio 顶栏五入口、项目档案选择器、设置齿轮齐全');

[$mkC, $mkLogin] = $loginAs('marketing');
$check($mkLogin['status'] === 302 && $mkLogin['location'] === '/studio',
    'marketing 真机登录后 302 → /studio');
$mkStudio = $http('GET', '/studio', [], $mkC);
$mkBody = $mkStudio['body'];
$check($mkStudio['status'] === 200 && $hasTab($mkBody, 'studio') && $hasTab($mkBody, 'touch')
    && $hasTab($mkBody, 'insight') && $hasTab($mkBody, 'personalize') && $hasTab($mkBody, 'sales'),
    'marketing 拥有全部五个工作台入口页签');
$check(!str_contains($mkBody, 'href="/settings"') && !str_contains($mkBody, 'aria-label="切换项目档案"')
    && !str_contains($mkBody, 'href="/brain"') && !str_contains($mkBody, 'href="/prodeck"')
    && !str_contains($mkBody, 'href="/users"') && !str_contains($mkBody, 'href="/roles"'),
    'marketing 不渲染无权限的系统设置/项目档案/增长大脑/ProDeck/用户/角色入口');
$mkArt = $http('GET', '/content-hub?tab=articles', [], $mkC);
$check($mkArt['status'] === 200 && !str_contains($mkArt['body'], 'trash=1'),
    'marketing 文章管理可用且不显示会触发删除防护 403 的回收站入口');

[$slC, $slLogin] = $loginAs('sales');
$check($slLogin['status'] === 302 && $slLogin['location'] === '/studio',
    'sales 真机登录后 302 → /studio');
$slStudio = $http('GET', '/studio', [], $slC);
$slBody = $slStudio['body'];
$check($slStudio['status'] === 200 && $hasTab($slBody, 'studio') && $hasTab($slBody, 'insight') && $hasTab($slBody, 'sales')
    && !$hasTab($slBody, 'touch') && !$hasTab($slBody, 'personalize'),
    'sales 顶栏只显示 studio / insight / sales，隐藏触达与个性化');
$check($hasPanel($slBody, 'studio') && $hasPanel($slBody, 'insight') && $hasPanel($slBody, 'sales')
    && !$hasPanel($slBody, 'touch') && !$hasPanel($slBody, 'personalize'),
    'sales 侧栏只渲染有权限的工作台面板');
$check(!str_contains($slBody, 'href="/settings"') && !str_contains($slBody, 'href="/ai-config"')
    && !str_contains($slBody, 'href="/content-hub') && !str_contains($slBody, 'href="/landing-pages')
    && !str_contains($slBody, 'href="/automation') && !str_contains($slBody, 'href="/flow"'),
    'sales /studio 不渲染无权限的 settings / ai-config / content-hub / landing-pages / automation / flow 入口');

[$edC, $edLogin] = $loginAs('editor');
$check($edLogin['status'] === 302 && $edLogin['location'] === '/content-hub',
    '仅 articles 权限的自定义角色登录落点为 /content-hub');
$edHub = $http('GET', '/content-hub', [], $edC);
$edBody = $edHub['body'];
$check($edHub['status'] === 200 && $hasTab($edBody, 'touch') && !$hasTab($edBody, 'studio')
    && !$hasTab($edBody, 'insight') && !$hasTab($edBody, 'personalize') && !$hasTab($edBody, 'sales'),
    '自定义内容编辑角色 /content-hub 可用且顶栏仅显示触达');
$edStudio = $http('GET', '/studio', [], $edC);
$check($edStudio['status'] === 403, '自定义内容编辑角色直访 /studio 被工作台守卫 403 拦截');

[$ldC, $ldLogin] = $loginAs('landing-user');
$check($ldLogin['status'] === 302 && $ldLogin['location'] === '/landing-pages',
    '仅 landing 权限的自定义角色登录落点为 /landing-pages');
$ldPage = $http('GET', '/landing-pages', [], $ldC);
$ldBody = $ldPage['body'];
$check($ldPage['status'] === 200 && $hasTab($ldBody, 'touch') && !$hasTab($ldBody, 'studio')
    && !$hasTab($ldBody, 'insight') && !$hasTab($ldBody, 'sales'),
    '自定义落地页角色 /landing-pages 可用且顶栏仅显示触达');

// D1 真机：canonical 参数与历史别名渲染一致，且页面内链接不再输出旧参数
$mfCanon = $http('GET', '/content-hub?tab=mflow&sub=calendar', [], $adminC);
$mfLegacy = $http('GET', '/content-hub?tab=mflow&mftab=calendar', [], $adminC);
$check($mfCanon['status'] === 200 && $mfLegacy['status'] === 200
    && str_contains($mfCanon['body'], 'MFlow 选题排期') && str_contains($mfLegacy['body'], 'MFlow 选题排期')
    && str_contains($mfCanon['body'], 'sub=calendar') && !str_contains($mfCanon['body'], 'mftab='),
    'MFlow 选题排期 canonical ?sub=calendar 与历史 ?mftab=calendar 均 200，输出链接统一 sub=');
$lpCanon = $http('GET', '/landing-pages?tab=synced', [], $adminC);
$lpLegacy = $http('GET', '/landing-pages?view=synced', [], $adminC);
$check($lpCanon['status'] === 200 && $lpLegacy['status'] === 200
    && str_contains($lpCanon['body'], 'data-provider="websflow-builder"')
    && str_contains($lpLegacy['body'], 'data-provider="websflow-builder"')
    && str_contains($lpCanon['body'], 'landing-pages?tab=studio')
    && !str_contains($lpCanon['body'], 'landing-pages?view='),
    'landing-pages canonical ?tab=synced 与历史 ?view=synced 均 200，输出链接统一 tab=');

// D9 真机：列表页速览触发器与 ?edit= 自动展开模块编辑弹窗
$pmPage = $http('GET', '/page-modules?edit=mdl_t1', [], $adminC);
$check($pmPage['status'] === 200
    && str_contains($pmPage['body'], "document.getElementById('addModal').style.display='flex';")
    && str_contains($pmPage['body'], 'value="测试模块"')
    && str_contains($pmPage['body'], 'data-of-drawer="module"')
    && str_contains($pmPage['body'], 'data-of-drawer-id="mdl_t1"'),
    '/page-modules?edit=mdl_t1 自动展开编辑弹窗，且模块行输出统一 data-of-drawer 触发器');
$crmKanban = $http('GET', '/crm?tab=kanban', [], $adminC);
$check($crmKanban['status'] === 200
    && str_contains($crmKanban['body'], 'data-of-drawer="lead"')
    && str_contains($crmKanban['body'], 'data-of-drawer-id="lead@example.com"'),
    'CRM 看板线索卡片输出 data-of-drawer="lead" 速览触发器');
$crmCust = $http('GET', '/crm?tab=customers', [], $adminC);
$check($crmCust['status'] === 200
    && str_contains($crmCust['body'], 'data-of-drawer="customer"')
    && str_contains($crmCust['body'], 'data-of-drawer-id="cus_t1"'),
    'CRM 客户表输出 data-of-drawer="customer" 速览触发器');
$wfSynced = $http('GET', '/landing-pages?tab=synced', [], $adminC);
$check($wfSynced['status'] === 200
    && str_contains($wfSynced['body'], 'data-of-drawer="landing_page"')
    && str_contains($wfSynced['body'], 'data-of-drawer-id="demo-lp"'),
    'WebsFlow 落地页清单输出 data-of-drawer="landing_page" 速览触发器');

// 结束 HTTP 服务器（后续抽屉 API 走 CLI 子进程，不占用服务器）
if (is_resource($serverProc)) {
    @proc_terminate($serverProc);
    @proc_close($serverProc);
    $serverProc = null;
}

// ─────────────────────────────────────────────────────────────
echo "\n── 4. D9 全局抽屉 UI / 触发器助手 / 上下文 API 运行时 ──\n";
$check(str_contains($cfg, 'window.ofOpenDrawer')
    && str_contains($cfg, 'window.ofCloseDrawer')
    && str_contains($cfg, 'data-of-drawer')
    && str_contains($cfg, "closest('[data-of-drawer]')")
    && str_contains($cfg, 'ofDrawerBackdrop')
    && str_contains($cfg, 'ofDrawerPanel'),
    'admin_footer 注入全局抽屉壳与 [data-of-drawer] 事件委托监听');

$trig = admin_drawer_trigger('lead', 'a"b<c', '速览<&>');
$check(str_contains($trig, 'data-of-drawer="lead"')
    && str_contains($trig, 'data-of-drawer-id="a&quot;b&lt;c"')
    && str_contains($trig, '>速览&lt;&amp;&gt;</button>'),
    'admin_drawer_trigger() 输出标准 data 属性并转义 id / 文案');
$check(admin_drawer_trigger('lead', '', '速览') === '' && admin_drawer_trigger('', 'x') === '',
    'admin_drawer_trigger() 缺少 kind 或 id 时返回空串');
$check(str_contains($read('admin/crm.php'), "admin_drawer_trigger('lead'")
    && str_contains($read('admin/crm.php'), "admin_drawer_trigger('customer'")
    && str_contains($read('admin/page-modules.php'), "admin_drawer_trigger('module'")
    && str_contains($read('lib/WebsFlowWorkspace.php'), "admin_drawer_trigger('landing_page'"),
    'CRM / 模块库 / WebsFlow 均通过统一助手挂载速览触发');

$callDrawer = static function (string $query) use ($cli, $root): array {
    $code = "parse_str(" . var_export($query, true) . ", \$_GET); "
        . "\$_SERVER['REQUEST_METHOD']='GET'; \$_SERVER['HTTP_HOST']='nownexts.com'; "
        . "require " . var_export($root . '/admin/config.php', true) . "; "
        . "\$_SESSION['admin_login']=true; \$_SESSION['admin_user']='boss'; \$_SESSION['admin_role']='admin'; "
        . "require " . var_export($root . '/api/context-drawer.php', true) . ";";
    $raw = trim($cli($code));
    $d = json_decode($raw, true);
    return is_array($d) ? $d : ['raw' => $raw];
};

$dLead = $callDrawer('kind=lead&id=lead%40example.com');
$leadJson = (string)json_encode($dLead, JSON_UNESCAPED_UNICODE);
$check(!empty($dLead['ok']) && count((array)($dLead['sections'] ?? [])) === 4
    && str_contains((string)($dLead['title'] ?? ''), '测试线索')
    && str_contains($leadJson, '首次沟通') && str_contains($leadJson, '发送方案')
    && str_contains($leadJson, '距上次动作')
    && ($dLead['full_url'] ?? '') === '/crm-lead-detail?email=lead%40example.com',
    'GET context-drawer?kind=lead 返回线索概览/标签/跟进/任务 4 区块与完整页链接');
$dCustomer = $callDrawer('kind=customer&id=cus_t1');
$custJson = (string)json_encode($dCustomer, JSON_UNESCAPED_UNICODE);
$check(!empty($dCustomer['ok']) && count((array)($dCustomer['sections'] ?? [])) === 4
    && str_contains((string)($dCustomer['title'] ?? ''), '测试客户')
    && str_contains($custJson, '12,000') && str_contains($custJson, '2026-01-01')
    && str_contains($custJson, '有意向')
    && ($dCustomer['full_url'] ?? '') === '/customer-detail?c=cus_t1',
    'GET context-drawer?kind=customer 返回合同 ARR / 关联线索 / 订单 / 跟进 4 区块');
$dModule = $callDrawer('kind=module&id=mdl_t1');
$modJson = (string)json_encode($dModule, JSON_UNESCAPED_UNICODE);
$check(!empty($dModule['ok']) && count((array)($dModule['sections'] ?? [])) === 3
    && str_contains((string)($dModule['title'] ?? ''), '测试模块')
    && str_contains($modJson, '模块 ID：mdl_t1') && str_contains($modJson, '可复用文本模块')
    && ($dModule['full_url'] ?? '') === '/page-modules?edit=mdl_t1',
    'GET context-drawer?kind=module 返回模块概览 / 区块配置 / 复用入口 3 区块');
$dLanding = $callDrawer('kind=landing_page&id=demo-lp');
$landJson = (string)json_encode($dLanding, JSON_UNESCAPED_UNICODE);
$check(!empty($dLanding['ok']) && count((array)($dLanding['sections'] ?? [])) === 2
    && str_contains((string)($dLanding['title'] ?? ''), '演示落地页')
    && str_contains($landJson, 'wf=demo-lp')
    && ($dLanding['full_url'] ?? '') === '/landing-pages?tab=studio&slug=demo-lp',
    'GET context-drawer?kind=landing_page 返回落地页概览与 canonical /landing-pages?tab=studio 完整页链接');
$dMissing = $callDrawer('kind=lead&id=nobody%40example.com');
$check(empty($dMissing['ok']) && str_contains((string)($dMissing['error'] ?? ''), '未找到线索'),
    '不存在的线索返回 ok=false 与明确错误文案');
$dUnknown = $callDrawer('kind=nonexistent&id=x');
$check(empty($dUnknown['ok']) && str_contains((string)($dUnknown['error'] ?? ''), '不支持的抽屉类型'),
    '未知抽屉类型返回 ok=false 与明确错误文案');

echo "\n" . str_repeat('─', 50) . "\n";
echo $fail === 0 ? "全部通过：{$pass} 项\n" : "通过 {$pass} 项，失败 {$fail} 项\n";
exit($fail === 0 ? 0 : 1);
