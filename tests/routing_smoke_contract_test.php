<?php
declare(strict_types=1);
/**
 * Sprint A 路由与后台崩溃防回归契约测试（静态守卫 + 真机 PHP 内置服务器 HTTP 冒烟）
 *   php tests/routing_smoke_contract_test.php
 *
 * 永久防回归以下 P0/P1 缺陷：
 *  1. 后台插件入口统一为 /plugin-admin/{id}（绝不回退到前台资产页 /plugin/{id} 或 /admin/plugin-page）
 *  2. Service 插件微前端网关统一走 /svc/{id}/*（绝不与 ProDeck 前台项目门户 /p/{slug} 撞车）
 *  3. /c/{type}[/{slug}] CPT 前台路由放行，同时 /c/clb_{hex}.{hex} 外部协作口令链路保持正常
 *  4. /feed、/feed.xml、/rss、/rss.xml 本地开发路由与生产一致返回 200 XML
 *  5. /sentiment-report 直访 302 跳回 /sentiment（不再 200 白屏）且归类为 fragment
 *  6. /user-profile 管理员无参直访展示后台空态引导（不再 302 死跳 /login）
 *  7. /abtests-stats 无实验时展示后台空态引导（不再吐裸 404 HTML）
 */

$root = dirname(__DIR__);
$pass = 0; $fail = 0;

function check(string $name, bool $ok, string $detail = ''): void {
    global $pass, $fail;
    if ($ok) { $pass++; echo "  ✓ {$name}\n"; }
    else { $fail++; echo "  ✗ {$name}" . ($detail !== '' ? " — {$detail}" : '') . "\n"; }
}

echo "Sprint A 路由与后台防崩溃契约测试\n";

// ── 1. 静态契约守卫 ──
echo "\n── 1. 静态路由与前缀规范守卫 ──\n";

$psSrc = (string)file_get_contents($root . '/lib/PluginSystem.php');
check('PluginSystem 默认菜单与子标签均指向 /plugin-admin/',
    str_contains($psSrc, "('/plugin-admin/' . \$item['id'])")
    && str_contains($psSrc, 'href="/plugin-admin/\'')
    && !str_contains($psSrc, "('/plugin/' . \$item['id'])"));

$pluginsAdminSrc = (string)file_get_contents($root . '/admin/plugins.php');
check('admin/plugins.php 配置按钮指向 /plugin-admin/{id}',
    str_contains($pluginsAdminSrc, 'href="/plugin-admin/') && !str_contains($pluginsAdminSrc, 'href="/plugin/'));

$badPluginLinks = [];
foreach (glob($root . '/plugins/*/plugin.php') ?: [] as $pf) {
    $src = (string)file_get_contents($pf);
    if (preg_match('#[\'"](/plugin/[a-z0-9_-]+|/admin/plugin-page)#i', $src, $m)) {
        $badPluginLinks[] = basename(dirname($pf)) . ':' . $m[1];
    }
}
check('所有插件内部链接零残留 /plugin/{id} 或 /admin/plugin-page', empty($badPluginLinks), implode(', ', $badPluginLinks));

$badSvcPrefixes = [];
foreach (array_merge(
    glob($root . '/plugins/*/openflow-plugin.json') ?: [],
    glob($root . '/plugins/*/plugin.php') ?: [],
    [$root . '/deploy/Caddyfile.platform', $root . '/docker-compose.yml']
) as $sf) {
    $src = (string)file_get_contents($sf);
    if (preg_match('#/p/(websflow|userloop|inflow|mflow|conflow)\b#', $src, $m)) {
        $badSvcPrefixes[] = str_replace($root . '/', '', $sf) . ':' . $m[0];
    }
}
check('Service 网关/清单/Compose 零残留 /p/{svc}（全面迁移至 /svc/）', empty($badSvcPrefixes), implode(', ', $badSvcPrefixes));

$caddySrc = (string)file_get_contents($root . '/deploy/Caddyfile.platform');
foreach (['/svc/websflow/*', '/svc/userloop/*', '/svc/inflow/*', '/svc/mflow/*', '/svc/conflow/*'] as $pfx) {
    check("Caddyfile.platform 配置 {$pfx}", str_contains($caddySrc, "handle_path {$pfx}"));
}

$ht = (string)file_get_contents($root . '/.htaccess');
$rt = (string)file_get_contents($root . '/router.php');
check('.htaccess 限定 /c/ 协作口令为 clb_ 前缀，释放 CPT 路由',
    str_contains($ht, 'RewriteRule ^c/(clb_[a-f0-9]+\.[a-f0-9]+)/?$ collab.php?t=$1'));
check('router.php 镜像 /c/ 协作口令与 CPT 归档/详情路由',
    str_contains($rt, "'~^/c/(clb_[a-f0-9]+\\.[a-f0-9]+)/?\$~'")
    && str_contains($rt, 'cpt-view.php?type=$1&slug=$2')
    && str_contains($rt, 'cpt-archive.php?type=$1'));
check('router.php /feed.xml 正则含前导斜杠', str_contains($rt, "'~^/(feed|rss)(\\.xml)?\$~'"));

require_once $root . '/lib/AdminInventory.php';
$inv = admin_page_inventory($root);
check('AdminInventory 将 sentiment-report 归类为 fragment',
    in_array('sentiment-report', $inv['fragments'], true) && !isset($inv['pages']['sentiment-report']));

// ── 2. 真机 HTTP 冒烟（隔离临时 OF_DATA_DIR + 临时端口 php -S）──
echo "\n── 2. 真机 HTTP 路由与后台冒烟 ──\n";

$tmp = sys_get_temp_dir() . '/of-route-smoke-' . getmypid();
@mkdir($tmp . '/uploads', 0777, true);
@mkdir($tmp . '/collab', 0777, true);
@mkdir($tmp . '/cpt/entries', 0777, true);

// 播种测试管理员、全部 v3 插件、CPT 类型与条目、外部协作 grant
$pwHash = password_hash('SmokePass123!', PASSWORD_DEFAULT);
file_put_contents($tmp . '/users.json', json_encode([
    'smokeadmin' => ['password_hash' => $pwHash, 'role' => 'admin', 'name' => 'Smoke Admin', 'email' => 'admin@example.com'],
]));
$v3Plugins = [
    'payflow-commerce', 'websflow-builder', 'userloop-engine', 'insight-flow',
    'mflow-geo', 'learnflow-academy', 'conflow-bridge',
    'connector-litmus', 'connector-linkto', 'connector-liana', 'connector-zerozen',
];
file_put_contents($tmp . '/plugins.json', json_encode(['enabled' => array_fill_keys($v3Plugins, true)]));
file_put_contents($tmp . '/cpt/types.json', json_encode([
    ['slug' => 'cases', 'name' => '客户案例', 'name_plural' => '客户案例', 'public' => true, 'fields' => [['key' => 'summary', 'label' => '摘要', 'type' => 'text']]],
]));
file_put_contents($tmp . '/cpt/entries/cases.json', json_encode([
    ['id' => 'c1', 'slug' => 'demo-case', 'title' => '测试案例一', 'status' => 'published', 'fields' => ['summary' => '案例正文内容'], 'created_at' => date('Y-m-d H:i:s')],
]));
$collabSecret = str_repeat('a', 64);
$collabToken  = 'clb_0123456789ab.' . $collabSecret;
file_put_contents($tmp . '/collab/grants.json', json_encode([[
    'id'          => 'clb_0123456789ab',
    'secret_hash' => hash('sha256', $collabSecret),
    'label'       => '外部测试协作者',
    'type'        => 'article',
    'target_id'   => 'art_1',
    'caps'        => ['view'],
    'expires_at'  => date('Y-m-d H:i:s', time() + 86400),
    'revoked'     => false,
]]));

// 选择随机空闲端口启动 php -S
$sock = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
$port = 18997;
if ($sock) {
    $addr = stream_socket_get_name($sock, false);
    if (is_string($addr) && preg_match('/:(\d+)$/', $addr, $pm)) $port = (int)$pm[1];
    fclose($sock);
}

$env = array_merge($_ENV, getenv(), [
    'OF_DATA_DIR'   => $tmp,
    'OF_UPLOAD_DIR' => $tmp . '/uploads',
]);
$cmd = [PHP_BINARY, '-S', "127.0.0.1:{$port}", 'router.php'];
$proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root, $env);

$httpReq = function (string $method, string $path, array $post = [], array &$cookies = []) use ($port): array {
    $hdrs = ['Host: 127.0.0.1:' . $port];
    if ($cookies) {
        $pairs = [];
        foreach ($cookies as $k => $v) $pairs[] = "{$k}={$v}";
        $hdrs[] = 'Cookie: ' . implode('; ', $pairs);
    }
    $content = '';
    if ($method === 'POST') {
        $content = http_build_query($post);
        $hdrs[] = 'Content-Type: application/x-www-form-urlencoded';
        $hdrs[] = 'Content-Length: ' . strlen($content);
    }
    $ctx = stream_context_create([
        'http' => [
            'method'           => $method,
            'header'           => implode("\r\n", $hdrs),
            'content'          => $content,
            'follow_location'  => 0,
            'ignore_errors'    => true,
            'timeout'          => 6,
        ],
    ]);
    $body = (string)@file_get_contents("http://127.0.0.1:{$port}{$path}", false, $ctx);
    $respHeaders = $http_response_header ?? [];
    $status = 0;
    $location = '';
    foreach ($respHeaders as $h) {
        if (preg_match('#^HTTP/\S+\s+(\d+)#', $h, $m)) $status = (int)$m[1];
        if (preg_match('#^Location:\s*(.+)$#i', $h, $m)) $location = trim($m[1]);
        if (preg_match('#^Set-Cookie:\s*([^=]+)=([^;]+)#i', $h, $m)) $cookies[trim($m[1])] = trim($m[2]);
    }
    return ['status' => $status, 'location' => $location, 'body' => $body];
};

try {
    // 等待内置服务器就绪
    $ready = false;
    for ($i = 0; $i < 30; $i++) {
        $fp = @fsockopen('127.0.0.1', $port, $e1, $e2, 0.2);
        if ($fp) { fclose($fp); $ready = true; break; }
        usleep(100000);
    }
    check('本地测试服务器启动就绪', $ready);

    if ($ready) {
        // 2a. Feed/RSS 路由
        $anon = [];
        foreach (['/feed', '/feed.xml', '/rss', '/rss.xml'] as $fp) {
            $r = $httpReq('GET', $fp, [], $anon);
            check("{$fp} 返回 200 XML", $r['status'] === 200 && (str_contains($r['body'], '<?xml') || str_contains($r['body'], '<rss')), "status={$r['status']}");
        }

        // 2b. /c/ CPT 与外部协作互不冲突
        $cptArc = $httpReq('GET', '/c/cases', [], $anon);
        check('/c/cases 到达 CPT 归档页（非 403 协作拦截）', $cptArc['status'] === 200 && str_contains($cptArc['body'], '客户案例'), "status={$cptArc['status']}");

        $cptItem = $httpReq('GET', '/c/cases/demo-case', [], $anon);
        check('/c/cases/demo-case 到达 CPT 详情页（非 403 协作拦截）', $cptItem['status'] === 200 && str_contains($cptItem['body'], '测试案例一'), "status={$cptItem['status']}");

        $clbTok = $httpReq('GET', '/c/' . $collabToken, [], $anon);
        check('/c/clb_{hex}.{hex} 仍走外部协作换会话并 302 → /c/', $clbTok['status'] === 302 && $clbTok['location'] === '/c/', "status={$clbTok['status']} loc={$clbTok['location']}");

        $anonNoSess = [];
        $clbBare = $httpReq('GET', '/c/', [], $anonNoSess);
        check('无会话直访 /c/ 保持 403 拒绝', $clbBare['status'] === 403, "status={$clbBare['status']}");

        // 2c. 管理员登录
        $adminCookies = [];
        $loginPage = $httpReq('GET', '/login', [], $adminCookies);
        $csrfName = 'csrf_token'; $csrfVal = '';
        if (preg_match('#name="(_csrf[^"]*|csrf[^"]*)"\s+value="([^"]+)"#', $loginPage['body'], $cm)) {
            $csrfName = $cm[1]; $csrfVal = $cm[2];
        }
        $capAns = '';
        if (preg_match('#(\d+)\s*\+\s*(\d+)\s*=\s*\?#', $loginPage['body'], $km)) {
            $capAns = (string)((int)$km[1] + (int)$km[2]);
        }
        $loginPost = $httpReq('POST', '/login', [
            'username' => 'smokeadmin',
            'password' => 'SmokePass123!',
            'captcha'  => $capAns,
            $csrfName  => $csrfVal,
        ], $adminCookies);
        check('管理员真机登录成功', $loginPost['status'] === 302, "status={$loginPost['status']} loc={$loginPost['location']}");

        // 2d. /manage-plugins 与 5 个核心插件页
        $mp = $httpReq('GET', '/manage-plugins', [], $adminCookies);
        check('/manage-plugins 200 且配置按钮均指向 /plugin-admin/',
            $mp['status'] === 200
            && str_contains($mp['body'], '/plugin-admin/payflow-commerce')
            && !str_contains($mp['body'], 'href="/plugin/'));

        foreach (['websflow-builder', 'userloop-engine', 'mflow-geo', 'learnflow-academy', 'insight-flow'] as $pid) {
            $pr = $httpReq('GET', '/plugin-admin/' . $pid, [], $adminCookies);
            $hasWarn = (bool)preg_match('#(Fatal error|Parse error|Warning:|Notice:|Deprecated:).+in /#', $pr['body']);
            $hasOldLink = (bool)preg_match('#href="(/plugin/|/admin/plugin-page)#', $pr['body']);
            check("/plugin-admin/{$pid} 200 无告警且零旧链接", $pr['status'] === 200 && !$hasWarn && !$hasOldLink,
                "status={$pr['status']} warn=" . ($hasWarn ? '1' : '0') . ' old=' . ($hasOldLink ? '1' : '0'));
        }

        // 2e. 修复后的 3 个后台页：/sentiment-report、/user-profile、/abtests-stats
        $sr = $httpReq('GET', '/sentiment-report', [], $adminCookies);
        check('/sentiment-report 直访 302 跳回 /sentiment（非 0 字节白屏）',
            $sr['status'] === 302 && $sr['location'] === '/sentiment', "status={$sr['status']} loc={$sr['location']}");

        $up = $httpReq('GET', '/user-profile', [], $adminCookies);
        check('/user-profile 管理员无参直访 200 展示空态引导（非 302 死跳 /login）',
            $up['status'] === 200 && str_contains($up['body'], '请先选择要查看的用户'), "status={$up['status']} loc={$up['location']}");

        $ab = $httpReq('GET', '/abtests-stats', [], $adminCookies);
        check('/abtests-stats 无实验时 200 展示后台空态引导（非裸 404）',
            $ab['status'] === 200 && str_contains($ab['body'], '还没有可统计的 A/B 实验'), "status={$ab['status']}");

        // 2f. Sprint A 切流页面 + 统一 AI Gateway 真机 HTTP 冒烟
        $ordOld = $httpReq('GET', '/orders', [], $adminCookies);
        check('/orders GET 302 到 /commerce?tab=orders',
            $ordOld['status'] === 302 && str_starts_with($ordOld['location'], '/commerce?') && str_contains($ordOld['location'], 'tab=orders'),
            "status={$ordOld['status']} loc={$ordOld['location']}");

        $ord = $httpReq('GET', '/commerce?tab=orders', [], $adminCookies);
        check('/commerce?tab=orders 200 且显示 PayFlow Billing 能力槽横幅与旧商城订单退款区',
            $ord['status'] === 200 && str_contains($ord['body'], 'payflow-commerce')
            && str_contains($ord['body'], '商城 / 课程 / 会员订单与退款'), "status={$ord['status']}");

        // P1-2 内嵌旧页面必须真的渲染正文（不能因 OF_EMBED 缺失被 GET 守卫截断）
        foreach ([
            ['/commerce?tab=mall&mtab=products', '实体商品', '商城'],
            ['/commerce?tab=membership&mbtab=plans', '会员计划（权益定义）', '会员'],
            ['/commerce?tab=commissions&dtab=ambassadors', '推荐大使列表', '分销'],
            ['/commerce?tab=reports', '电商运营报表', '报表'],
        ] as [$path, $marker, $label]) {
            $embed = $httpReq('GET', $path, [], $adminCookies);
            check("{$path} 200 且完整渲染内嵌{$label}正文",
                $embed['status'] === 200
                && str_contains($embed['body'], $marker)
                && str_contains($embed['body'], '</html>')
                && !preg_match('#(Fatal error|Parse error|Warning:|Notice:).+in /#', $embed['body']),
                "status={$embed['status']} marker=" . (str_contains($embed['body'], $marker) ? '1' : '0')
                . ' closed=' . (str_contains($embed['body'], '</html>') ? '1' : '0'));
        }

        // Phase 1 旧入口 302 收口（保留查询参数）
        $ecoOld = $httpReq('GET', '/ecoflow?tab=payflow', [], $adminCookies);
        check('/ecoflow?tab=payflow 302 到 /commerce',
            $ecoOld['status'] === 302 && $ecoOld['location'] === '/commerce', "status={$ecoOld['status']} loc={$ecoOld['location']}");

        $seoOld = $httpReq('GET', '/seo-center?tab=redirects', [], $adminCookies);
        check('/seo-center?tab=redirects 302 到 /content-hub?tab=seo&sub=redirects',
            $seoOld['status'] === 302 && $seoOld['location'] === '/content-hub?tab=seo&sub=redirects',
            "status={$seoOld['status']} loc={$seoOld['location']}");

        $mallOld = $httpReq('GET', '/mall?tab=points', [], $adminCookies);
        check('/mall?tab=points 302 到 /commerce?tab=mall&mtab=points',
            $mallOld['status'] === 302 && str_contains($mallOld['location'], 'tab=mall') && str_contains($mallOld['location'], 'mtab=points'),
            "status={$mallOld['status']} loc={$mallOld['location']}");

        $memOld = $httpReq('GET', '/membership?tab=plans', [], $adminCookies);
        check('/membership?tab=plans 302 到 /commerce?tab=membership&mbtab=plans',
            $memOld['status'] === 302 && str_contains($memOld['location'], 'tab=membership') && str_contains($memOld['location'], 'mbtab=plans'),
            "status={$memOld['status']} loc={$memOld['location']}");

        $distOld = $httpReq('GET', '/distribution?tab=withdrawals', [], $adminCookies);
        check('/distribution?tab=withdrawals 302 到 /commerce?tab=commissions&dtab=withdrawals',
            $distOld['status'] === 302 && str_contains($distOld['location'], 'tab=commissions') && str_contains($distOld['location'], 'dtab=withdrawals'),
            "status={$distOld['status']} loc={$distOld['location']}");

        $repOld = $httpReq('GET', '/ecom-reports?days=7', [], $adminCookies);
        check('/ecom-reports?days=7 302 到 /commerce?tab=reports 并保留 days',
            $repOld['status'] === 302 && str_contains($repOld['location'], 'tab=reports') && str_contains($repOld['location'], 'days=7'),
            "status={$repOld['status']} loc={$repOld['location']}");

        $lp = $httpReq('GET', '/landing-pages', [], $adminCookies);
        check('/landing-pages 200 且显示 WebsFlow Landing 能力槽卡片',
            $lp['status'] === 200 && str_contains($lp['body'], 'websflow-builder'), "status={$lp['status']}");

        // D3：工作区写操作 PRG + flash（真机 303 回到原页，下一次 GET 弹出 toast）
        $pmPage = $httpReq('GET', '/page-modules', [], $adminCookies);
        $pmCsrf = '';
        if (preg_match('/name="_csrf_token" value="([^"]+)"/', $pmPage['body'], $cm)) $pmCsrf = $cm[1];
        $pmPost = $httpReq('POST', '/page-modules', [
            '_csrf_token' => $pmCsrf,
            'action'      => 'save',
            'name'        => 'PRG Smoke Module',
            'type'        => 'text',
            'block_title' => 'PRG Title',
            'enabled'     => '1',
        ], $adminCookies);
        check('工作区写操作成功返回 303 PRG 回原页',
            $pmPost['status'] === 303 && $pmPost['location'] === '/page-modules',
            "status={$pmPost['status']} loc={$pmPost['location']}");
        $pmAfter = $httpReq('GET', '/page-modules', [], $adminCookies);
        check('PRG 后 GET 渲染 flash toast 且模块已真实落盘',
            str_contains($pmAfter['body'], 'window.fcToast("模块已保存"')
            && str_contains($pmAfter['body'], 'PRG Smoke Module'),
            "toast=" . (str_contains($pmAfter['body'], 'window.fcToast("模块已保存"') ? '1' : '0')
            . ' saved=' . (str_contains($pmAfter['body'], 'PRG Smoke Module') ? '1' : '0'));

        $aiAnon = $httpReq('GET', '/api/ai-proxy.php?action=models', [], $anonNoSess);
        check('匿名请求 /api/ai-proxy.php 返回 401 authentication_error',
            $aiAnon['status'] === 401 && str_contains($aiAnon['body'], 'authentication_error'), "status={$aiAnon['status']}");

        $aiAdmin = $httpReq('GET', '/api/ai-proxy.php?action=models', [], $adminCookies);
        check('已登录管理员请求 /api/ai-proxy.php?action=models 返回 200',
            $aiAdmin['status'] === 200 && str_contains($aiAdmin['body'], '"object":"list"'), "status={$aiAdmin['status']}");
    }
} finally {
    if (is_resource($proc)) {
        proc_terminate($proc);
        @proc_close($proc);
    }
    $rm = function (string $d) use (&$rm): void {
        if (!is_dir($d)) return;
        foreach (scandir($d) ?: [] as $f) {
            if ($f === '.' || $f === '..') continue;
            $p = $d . '/' . $f;
            is_dir($p) ? $rm($p) : @unlink($p);
        }
        @rmdir($d);
    };
    $rm($tmp);
}

echo "\n结果：{$pass} 通过，{$fail} 失败\n";
exit($fail > 0 ? 1 : 0);
