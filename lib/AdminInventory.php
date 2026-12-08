<?php
declare(strict_types=1);
/**
 * 后台页面清单与无前缀路由真源（单一来源）
 *
 * 所有后台页已移除冗余的 /xmp/ 前缀，直接挂载到根路径：
 *   - 常规后台页：admin/<name>.php → /<name>
 *   - 首页/登录/插件：admin/index.php → /console，admin/login.php → /login，admin/plugin-page.php → /plugin-admin/{id}
 *   - 与前台页面或根目录同名的 16 个后台页：admin/<name>.php → /manage-<name>（确保前后端 URL 零重合）
 *   - 已归并进中心页的 3 个同名旧页（articles / downloads / podcasts）：原 /xmp/<name> 301 到 /content-hub?tab=<name>
 */

if (!defined('ADMIN_COLLISION_SLUGS')) {
    define('ADMIN_COLLISION_SLUGS', [
        'authors',
        'consultation',
        'courses',
        'developers',
        'events',
        'live',
        'marketplace',
        'messages',
        'navigation',
        'nps',
        'plugins',
        'qr',
        'reviews',
        'scripts',
        'survey',
        'topics',
    ]);
}

/** 根据 admin/<slug>.php 的脚本名返回对外无前缀路由（带前导 /） */
function admin_route_for(string $slug): string
{
    $slug = strtolower(trim($slug));
    $slug = preg_replace('/\.php$/', '', $slug) ?? $slug;
    if ($slug === '' || $slug === 'index') return '/console';
    if ($slug === 'login') return '/login';
    if (in_array($slug, ADMIN_COLLISION_SLUGS, true)) return '/manage-' . $slug;
    return '/' . $slug;
}

/** 把对外无前缀路由（或旧 /xmp/ 路径）还原成 admin/<slug>.php 的脚本名 */
function admin_slug_from_route(string $hrefOrPath): string
{
    $p = (string) parse_url($hrefOrPath, PHP_URL_PATH);
    $p = trim($p, '/');
    if ($p === '' || $p === 'xmp' || $p === 'console') return 'index';
    if (str_starts_with($p, 'xmp/')) $p = substr($p, 4);
    if (str_starts_with($p, 'admin/')) $p = substr($p, 6);
    $p = preg_replace('/\.php$/i', '', $p) ?? $p;
    $p = strtolower($p);
    if ($p === '' || $p === 'console') return 'index';
    if (str_starts_with($p, 'plugin-admin/') || str_starts_with($p, 'plugin/')) return 'plugin-page';
    if (str_starts_with($p, 'manage-')) {
        $orig = substr($p, 7);
        if (in_array($orig, ADMIN_COLLISION_SLUGS, true)) return $orig;
    }
    return $p;
}

/**
 * @return array{pages: array<string,string>, alias_301: array<string,string>,
 *               fragments: list<string>, root: string}
 */
function admin_page_inventory(?string $root = null): array
{
    static $cache = [];
    $root = $root !== null ? rtrim($root, '/') : dirname(__DIR__);
    if (isset($cache[$root])) return $cache[$root];

    // 301 别名：从 .htaccess 读，避免另维护一份名单造成漂移
    // 识别：B1/B2/B3 归并旧页（^xmp/<name>/?$ → /content-hub?... 或 /seo-center?... 等带 ? 的归并目标）
    $alias = [];
    $ht = (string) @file_get_contents($root . '/.htaccess');
    if ($ht !== '' && preg_match_all('#^RewriteRule\s+\^(?:\(\?:xmp/\)\?|xmp/)([a-z0-9-]+)/\?\$\s+(/\S+\?\S+)\s+\[R=301#mi', $ht, $m)) {
        foreach ($m[1] as $i => $a) $alias[(string) $a] = (string) ($m[2][$i] ?? '');
    }

    $pages = [];
    $fragments = [];
    foreach (glob($root . '/admin/*.php') ?: [] as $f) {
        $base = basename($f, '.php');
        if (str_starts_with($base, '_')) { $fragments[] = $base; continue; }
        if (in_array($base, ['config', 'login', 'logout', 'sentiment-report'], true)) { $fragments[] = $base; continue; }
        if (isset($alias[$base])) continue;                       // 别名单独归类
        $src = (string) @file_get_contents($f);
        if (!str_contains($src, 'admin_header(') && !str_contains($src, 'admin_footer(')) {
            $fragments[] = $base; continue;                        // 被 include 的片段，不是页面
        }
        $pages[$base] = $base === 'index' ? '/dashboard' : admin_route_for($base);
    }
    ksort($pages);
    sort($fragments);

    return $cache[$root] = [
        'pages' => $pages,
        'alias_301' => $alias,
        'fragments' => $fragments,
        'root' => $root,
    ];
}

/** 只要页面清单（slug => 无前缀路径） @return array<string,string> */
function admin_pages(?string $root = null): array
{
    return admin_page_inventory($root)['pages'];
}

/** 把 /foo 或 /manage-courses 或 /xmp/foo 还原成页面 slug（找不到返回 ''） */
function admin_page_slug_from_path(string $path, ?string $root = null): string
{
    $p = (string) parse_url($path, PHP_URL_PATH);
    if ($p === '' || $p === '/') return '';
    $inv = admin_page_inventory($root);
    $slug = admin_slug_from_route($p);
    if ($slug === '' || !preg_match('/^[a-z0-9-]{1,64}$/', $slug)) return '';
    if (isset($inv['pages'][$slug])) return $slug;
    if (isset($inv['alias_301'][$slug])) return '';   // 旧地址会 301，不重复计数
    return '';
}
