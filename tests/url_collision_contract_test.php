<?php
declare(strict_types=1);
/**
 * 前后端 URL 零重合与无前缀后台路由契约测试
 *
 *   php tests/url_collision_contract_test.php
 *
 * 永久守卫 5 条红线：
 *   1. 任何后台无前缀路由不得与根目录前端 *.php、根目录子目录或 .htaccess 前台固定前缀重合
 *   2. 全部导航树（侧栏 + 置顶 + 齿轮）生成的无前缀 href 均能解析到真实 admin/*.php 且不撞前台
 *   3. .htaccess 与 router.php 均配置了 /console、/login、/plugin-admin/{id}、/manage-* 冲突映射及旧 /xmp/* 301
 *   4. admin/*.php 不得再出现指向后台脚本的相对 .php 链接（在无 /xmp/ 前缀下会 404 或错跳前台）
 *   5. admin/config.php 对后台脚本输出 noindex + private, no-store 防收录与防 CDN 误缓存
 */

$ROOT = dirname(__DIR__);
require_once $ROOT . '/lib/AdminInventory.php';

$pass = 0;
$fail = 0;
function ok(bool $cond, string $name, string $detail = ''): void
{
    global $pass, $fail;
    if ($cond) {
        $pass++;
        echo "  ✓ {$name}\n";
    } else {
        $fail++;
        echo "  ✗ {$name}" . ($detail !== '' ? " — {$detail}" : '') . "\n";
    }
}

echo "前后端 URL 零重合契约\n";

$ht = (string) file_get_contents($ROOT . '/.htaccess');
$rt = (string) file_get_contents($ROOT . '/router.php');

// 1. 收集所有前台保留首段（根 *.php + 根目录 + .htaccess 前台规则）
$frontReserved = [];
foreach (glob($ROOT . '/*.php') ?: [] as $f) {
    $frontReserved[strtolower(basename($f, '.php'))] = 'root_php';
}
foreach (scandir($ROOT) ?: [] as $d) {
    if ($d[0] === '.') continue;
    if (is_dir($ROOT . '/' . $d)) $frontReserved[strtolower($d)] = 'root_dir';
}
// 排除 login（login/ 仅是 admin/login.php 的免 rewrite 兜底目录）
unset($frontReserved['login']);

if (preg_match_all('/^\s*RewriteRule\s+\^([^\s]+)/m', $ht, $rm)) {
    foreach ($rm[1] as $pat) {
        if (str_starts_with($pat, 'xmp') || str_starts_with($pat, '(?:xmp/)?')
            || str_starts_with($pat, 'manage-') || str_starts_with($pat, 'console')
            || str_starts_with($pat, 'plugin-admin') || str_starts_with($pat, 'login')
            || str_starts_with($pat, '([a-z0-9]')) {
            continue;
        }
        if (preg_match('/^\(([a-zA-Z0-9_|.-]+)\)/', $pat, $am)) {
            foreach (explode('|', $am[1]) as $part) {
                $frontReserved[strtolower($part)] = 'htaccess';
            }
        } elseif (preg_match('/^([a-zA-Z0-9_-]+)(?:\/|\?|\$|\\\.|$)/', $pat, $lm)) {
            $frontReserved[strtolower($lm[1])] = 'htaccess';
        }
    }
}

// 2. 校验全部后台页面对外路由与前台保留集零交集
$inv = admin_page_inventory($ROOT);
$collisions = [];
foreach ($inv['pages'] as $slug => $route) {
    $seg = strtolower(trim((string) parse_url($route, PHP_URL_PATH), '/'));
    $seg = explode('/', $seg)[0] ?? '';
    if (isset($frontReserved[$seg])) {
        $collisions[] = "{$slug} → {$route} (冲突源: {$frontReserved[$seg]})";
    }
}
ok($collisions === [], '全部后台页面无前缀路由与前台/目录零重合', implode('；', array_slice($collisions, 0, 8)));

// 校验 16 个显式冲突页全部映射到 /manage-* 且不重合
$badManage = [];
foreach (ADMIN_COLLISION_SLUGS as $c) {
    $r = admin_route_for($c);
    if ($r !== '/manage-' . $c) $badManage[] = "{$c}→{$r}";
    $seg = ltrim($r, '/');
    if (isset($frontReserved[$seg])) $badManage[] = "{$r}仍撞前台";
}
ok($badManage === [], '16 个同名后台页均安全映射到 /manage-* 且无冲突', implode('；', $badManage));

// 3. 导航树所有 href 均不含 /xmp/、不撞前台、且能还原到存在的 admin/*.php
$_SESSION = ['admin_role' => 'admin'];
if (!function_exists('has_perm')) {
    function has_perm(string $p): bool { return true; }
}
require_once $ROOT . '/includes/admin-nav.php';
$navBad = [];
$checkNavHref = static function (string $href, string $label) use ($ROOT, $frontReserved, &$navBad): void {
    if (str_starts_with($href, '/xmp')) {
        $navBad[] = "{$label} 仍含 /xmp ({$href})";
        return;
    }
    $path = (string) parse_url($href, PHP_URL_PATH);
    $seg = strtolower(explode('/', trim($path, '/'))[0] ?? '');
    if (isset($frontReserved[$seg])) {
        $navBad[] = "{$label} 撞前台 {$href}";
        return;
    }
    $slug = admin_slug_from_route($href);
    if (!is_file($ROOT . '/admin/' . $slug . '.php')) {
        $navBad[] = "{$label} 找不到 admin/{$slug}.php ({$href})";
    }
};
foreach (admin_nav_pinned() as $p) {
    $checkNavHref((string) ($p['href'] ?? ''), (string) ($p['label'] ?? ''));
    foreach ((array) ($p['subs'] ?? []) as $s) {
        $checkNavHref((string) ($s['href'] ?? ''), (string) ($s['label'] ?? ''));
    }
}
foreach (admin_nav_tree() as $area) {
    foreach ((array) ($area['groups'] ?? []) as $g) {
        foreach ((array) ($g['items'] ?? []) as $it) {
            $checkNavHref((string) ($it['href'] ?? ''), (string) ($it['label'] ?? ''));
            foreach ((array) ($it['subs'] ?? []) as $s) {
                $checkNavHref((string) ($s['href'] ?? ''), (string) ($s['label'] ?? ''));
            }
        }
    }
}
ok($navBad === [], '全部后台导航入口无 /xmp/、零前台冲突、均指向真实文件', implode('；', array_slice($navBad, 0, 6)));

// 4. .htaccess 与 router.php 关键规则存在且顺序正确（无前缀后台通用规则必须在 landing.php 兜底之前）
$posAdminGeneric = strpos($ht, 'RewriteCond %{DOCUMENT_ROOT}/admin/$1.php -f');
$posLanding = strrpos($ht, 'landing.php?slug=$1');
ok($posAdminGeneric !== false && $posLanding !== false && $posAdminGeneric < $posLanding,
    '.htaccess 无前缀后台通用规则位于 landing.php 兜底之前');
ok(str_contains($ht, 'RewriteRule ^console/?$ admin/index.php'), '.htaccess 存在 /console 规则');
ok(str_contains($ht, 'RewriteRule ^plugin-admin/([a-z0-9-]+)/?$ admin/plugin-page.php?plugin=$1'), '.htaccess 存在 /plugin-admin/{id} 规则');
ok(str_contains($ht, 'RewriteRule ^xmp/?$ /console [R=301'), '.htaccess 保留 /xmp → /console 301');
ok(str_contains($rt, "'~^/console/?$~'"), 'router.php 镜像 /console 规则');
ok(str_contains($rt, "'~^/plugin-admin/([a-z0-9-]+)/?$~'"), 'router.php 镜像 /plugin-admin/{id} 规则');

// 5. admin/*.php 不得残留相对 .php 链接（href/action="foo.php"）
$adminSlugs = [];
foreach (glob($ROOT . '/admin/*.php') ?: [] as $f) {
    $adminSlugs[strtolower(basename($f, '.php'))] = true;
}
$relBad = [];
foreach (glob($ROOT . '/admin/*.php') ?: [] as $f) {
    $src = (string) file_get_contents($f);
    if (preg_match_all('/(?:href|action)=["\']([a-z0-9_-]+)\.php(?:\?[^"\']*)?["\']/i', $src, $mm)) {
        foreach ($mm[1] as $s) {
            if (isset($adminSlugs[strtolower($s)])) {
                $relBad[] = basename($f) . ' → ' . $s . '.php';
            }
        }
    }
}
ok($relBad === [], 'admin/*.php 无残留相对 .php 后台链接', implode('；', array_slice($relBad, 0, 8)));

// 6. admin/config.php 后台防收录与防缓存头
$cfg = (string) file_get_contents($ROOT . '/admin/config.php');
ok(str_contains($cfg, 'X-Robots-Tag: noindex, nofollow') && str_contains($cfg, 'Cache-Control: private, no-store'),
    'admin/config.php 为后台脚本统一输出 noindex 与 private, no-store');

echo "\n合计：{$pass} 通过，{$fail} 失败\n";
exit($fail === 0 ? 0 : 1);
