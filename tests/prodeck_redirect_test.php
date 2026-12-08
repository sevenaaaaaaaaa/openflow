<?php
declare(strict_types=1);
/**
 * ProDeck 登录回跳与安全边界回归测试：
 *  1. of_safe_redirect() 防开放重定向 / CRLF / 登录循环
 *  2. /p/<slug> 浏览器未登录 302 → /login?redirect=...（带 private no-store 防代理缓存）
 *  3. /p/<slug> CLI / 非 HTML / 子资源保持 403（兼容 prodeck.py verify 与资源隔离）
 *  4. /p/<slug>?t=<valid> 分享链接仍直接 200，无效 ?t= 跳转时自动剥离
 *  5. /login?redirect=... 表单透传与恶意 redirect 过滤
 */

$root = dirname(__DIR__);
$pass = 0; $fail = 0;
function check(string $label, bool $cond, string $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  ✓ {$label}\n"; }
    else { $fail++; echo "  ✗ {$label}" . ($detail !== '' ? " ({$detail})" : '') . "\n"; }
}

$tmpData = sys_get_temp_dir() . '/of-pd-redir-' . getmypid() . '-' . bin2hex(random_bytes(3));
@mkdir($tmpData, 0777, true);
putenv('OF_DATA_DIR=' . $tmpData);
putenv('OF_UPLOAD_DIR=' . $tmpData . '/uploads');

require_once $root . '/admin/config.php';
require_once $root . '/lib/ProDeck.php';

echo "── 1. of_safe_redirect() 安全矩阵 ──\n";
check('允许 /p/<slug>', of_safe_redirect('/p/understory-handbook') === '/p/understory-handbook');
check('允许 /p/<slug>/v2', of_safe_redirect('/p/understory-handbook/v2') === '/p/understory-handbook/v2');
check('允许带 query 的站内路径', of_safe_redirect('/prodeck?slug=understory-handbook') === '/prodeck?slug=understory-handbook');
check('允许 /r/<slug>', of_safe_redirect('/r/moodio-global-2026-11') === '/r/moodio-global-2026-11');
check('拒绝绝对外链 https://', of_safe_redirect('https://evil.com/p/a') === '');
check('拒绝协议相对 //evil.com', of_safe_redirect('//evil.com/p/a') === '');
check('拒绝反斜杠 /\\evil.com', of_safe_redirect('/\\evil.com') === '');
check('拒绝 CRLF 注入', of_safe_redirect("/p/a\r\nSet-Cookie: x=1") === '');
check('拒绝 /login 循环', of_safe_redirect('/login?redirect=/p/a') === '');
check('拒绝 /logout 循环', of_safe_redirect('/logout') === '');
check('拒绝空串', of_safe_redirect('   ') === '');

echo "\n── 2. 临时服务实测 /p/<slug> 与 /login?redirect= ──\n";
$slug = 'redir-demo';
$created = rh_create_project($slug, '登录回跳测试项目', '', 'members', 'tester', 'static');
check('创建测试项目', !empty($created['ok']));
$pub = rh_publish_static_files($slug, [['name' => 'index.html', 'content' => '<!doctype html><title>Demo</title><h1>OK</h1>']], 'v1', 'tester');
check('发布测试版本', !empty($pub['ok']));
$validToken = rh_make_share($slug, 'test-share');
check('生成分享 token', $validToken !== '');

// 找一个可用本地端口启动 PHP 内置服务（隔离 OF_DATA_DIR）
$sock = @stream_socket_server('tcp://127.0.0.1:0');
$addr = $sock ? stream_socket_get_name($sock, false) : '';
if ($sock) fclose($sock);
$port = $addr ? (int)explode(':', $addr)[1] : 18991;

$env = array_merge($_ENV, [
    'OF_DATA_DIR' => $tmpData,
    'OF_UPLOAD_DIR' => $tmpData . '/uploads',
    'OF_ENV' => 'prod',
]);
$cmd = [PHP_BINARY, '-S', "127.0.0.1:{$port}", $root . '/router.php'];
$proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root, $env);

$ready = false;
for ($i = 0; $i < 40; $i++) {
    $fp = @fsockopen('127.0.0.1', $port, $eno, $estr, 0.2);
    if ($fp) { fclose($fp); $ready = true; break; }
    usleep(50000);
}
check('测试 HTTP 服务启动', $ready);

function http_get(int $port, string $path, array $headers = []): array {
    $hdr = '';
    foreach ($headers as $k => $v) $hdr .= "{$k}: {$v}\r\n";
    $ctx = stream_context_create([
        'http' => [
            'method' => 'GET',
            'header' => $hdr,
            'follow_location' => 0,
            'ignore_errors' => true,
            'timeout' => 5,
        ],
    ]);
    $body = (string)@file_get_contents("http://127.0.0.1:{$port}{$path}", false, $ctx);
    $rawHdrs = $http_response_header ?? [];
    $status = 0;
    if (!empty($rawHdrs[0]) && preg_match('/\s(\d{3})\s/', $rawHdrs[0], $m)) $status = (int)$m[1];
    $map = [];
    foreach (array_slice($rawHdrs, 1) as $line) {
        if (str_contains($line, ':')) {
            [$k, $v] = explode(':', $line, 2);
            $map[strtolower(trim($k))] = trim($v);
        }
    }
    return ['status' => $status, 'headers' => $map, 'body' => $body];
}

if ($ready) {
    // 1) 浏览器访问 /p/redir-demo -> 302 跳转 /login/?redirect=%2Fp%2Fredir-demo
    $r1 = http_get($port, "/p/{$slug}", ['Accept' => 'text/html,application/xhtml+xml']);
    check('浏览器未登录访问 /p/<slug> 返回 302', $r1['status'] === 302, 'got ' . $r1['status']);
    check('Location 指向 /login/?redirect=/p/<slug>', ($r1['headers']['location'] ?? '') === '/login/?redirect=' . rawurlencode("/p/{$slug}"), $r1['headers']['location'] ?? '');
    check('带 private no-store 防缓存头', str_contains(strtolower($r1['headers']['cache-control'] ?? ''), 'no-store'), $r1['headers']['cache-control'] ?? '');
    check('带 Vary: Cookie, Accept', str_contains(strtolower($r1['headers']['vary'] ?? ''), 'accept'), $r1['headers']['vary'] ?? '');

    // 2) 无效 share token -> 302 且剥离死 token
    $r2 = http_get($port, "/p/{$slug}?t=expired_dead_token", ['Accept' => 'text/html']);
    check('无效 ?t= 浏览器访问仍 302', $r2['status'] === 302, 'got ' . $r2['status']);
    check('无效 ?t= 已从 redirect 中剥离', ($r2['headers']['location'] ?? '') === '/login/?redirect=' . rawurlencode("/p/{$slug}"), $r2['headers']['location'] ?? '');

    // 3) 显式版本 /p/redir-demo/v1 -> 302 跳转带 v1
    $r3 = http_get($port, "/p/{$slug}/v1", ['Accept' => 'text/html']);
    check('显式版本 /p/<slug>/v1 未登录返回 302', $r3['status'] === 302, 'got ' . $r3['status']);
    check('显式版本保留 /v1 回跳路径', ($r3['headers']['location'] ?? '') === '/login/?redirect=' . rawurlencode("/p/{$slug}/v1"), $r3['headers']['location'] ?? '');

    // 4) CLI / 非 HTML 请求 -> 保持 403（兼容 prodeck.py verify）
    $r4 = http_get($port, "/p/{$slug}", ['User-Agent' => 'ProDeck-CLI/1.0', 'Accept' => '*/*']);
    check('CLI 非 HTML 请求保持 403', $r4['status'] === 403, 'got ' . $r4['status']);

    // 5) 原始子资源 ?raw=1 / index.html -> 保持 403（不做 302）
    $r5 = http_get($port, "/p/{$slug}/index.html", ['Accept' => 'text/html']);
    check('未授权子资源保持 403', $r5['status'] === 403, 'got ' . $r5['status']);

    // 6) 有效分享链接 ?t=<valid> -> 直接 200
    $r6 = http_get($port, "/p/{$slug}?t={$validToken}", ['Accept' => 'text/html']);
    check('有效分享链接直接 200 放行', $r6['status'] === 200 && str_contains($r6['body'], 'ProDeck'), 'got ' . $r6['status']);

    // 7) /login/?redirect=/p/redir-demo 渲染透传字段与提示
    $r7 = http_get($port, '/login/?redirect=' . rawurlencode("/p/{$slug}"), ['Accept' => 'text/html']);
    check('/login/ 渲染 200', $r7['status'] === 200, 'got ' . $r7['status']);
    check('/login/ 含隐藏 redirect 字段', str_contains($r7['body'], 'name="redirect" value="/p/' . $slug . '"'));
    check('/login/ 显示 ProDeck 回跳提示', str_contains($r7['body'], 'ProDeck 项目访问登录'));

    // 8) 恶意 redirect 不得写入隐藏字段
    $r8 = http_get($port, '/login/?redirect=' . rawurlencode('//evil.com/phish'), ['Accept' => 'text/html']);
    check('恶意 //evil.com redirect 被过滤', !str_contains($r8['body'], 'evil.com'));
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
