<?php
// Session security settings (must be before session_start)
$requestHost = $_SERVER['HTTP_HOST'] ?? 'localhost';
$requestIsHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
    || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
ini_set('session.cookie_httponly', 1);
ini_set('session.cookie_secure', $requestIsHttps ? '1' : '0');
ini_set('session.cookie_samesite', 'Lax');
ini_set('session.gc_maxlifetime', 7200); // 2 hours
session_start();
date_default_timezone_set('Asia/Shanghai');

// ─── 全局错误处理（稳定性） ───
// 生产环境：不显示原始错误，记录日志，友好提示；开发环境：显示详细错误
$OF_ENV = ($_SERVER['OF_ENV'] ?? getenv('OF_ENV') ?: (preg_match('/^(localhost|127\.0\.0\.1)(:\d+)?$/', $requestHost) ? 'dev' : 'prod'));
if ($OF_ENV === 'dev') {
    ini_set('display_errors', '1');
    error_reporting(E_ALL);
} else {
    ini_set('display_errors', '0');
    error_reporting(E_ALL & ~E_DEPRECATED & ~E_NOTICE);
}

// 错误日志路径
$OF_ERRLOG = dirname(__DIR__) . '/data/php-error.log';
ini_set('log_errors', '1');
ini_set('error_log', $OF_ERRLOG);

// 未捕获异常捕获
set_exception_handler(function ($e) use ($OF_ENV, $OF_ERRLOG) {
    $msg = '[' . date('Y-m-d H:i:s') . '] Uncaught Exception: ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine() . "\n" . $e->getTraceAsString() . "\n";
    @file_put_contents($OF_ERRLOG, $msg, FILE_APPEND);
    $isApi = strpos($_SERVER['REQUEST_URI'] ?? '', '/api/') === 0;
    if ($isApi) {
        http_response_code(500);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => false, 'error' => '服务器内部错误', 'type' => 'error'], JSON_UNESCAPED_UNICODE);
    } elseif ($OF_ENV === 'dev') {
        http_response_code(500);
        echo '<pre style="padding:40px;font-family:monospace;color:#dc2626">' . htmlspecialchars($e->getMessage()) . "\n\n" . htmlspecialchars($e->getFile() . ':' . $e->getLine()) . '</pre>';
    } else {
        http_response_code(500);
        echo '<!DOCTYPE html><html lang="zh-CN"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0"><title>出错了 | OpenFlow</title></head><body style="font-family:system-ui,-apple-system,sans-serif;background:#f4f3e9;display:grid;place-items:center;min-height:100vh;margin:0"><div style="text-align:center;max-width:420px;padding:40px"><div style="font-size:48px;margin-bottom:12px">😥</div><h1 style="color:#1a1625;font-size:22px;margin:0 0 8px">系统开小差了</h1><p style="color:#6b6580;font-size:14px;line-height:1.8">服务器遇到一点问题，我们已记录。请稍后重试。</p><a href="/" style="display:inline-block;margin-top:20px;padding:10px 24px;border-radius:999px;background:#1e1e1e;color:#ddff0e;font-size:14px;font-weight:700;text-decoration:none">返回首页</a></div></body></html>';
    }
    exit;
});

// 致命错误捕获（E_ERROR / E_PARSE 等）
register_shutdown_function(function () use ($OF_ENV, $OF_ERRLOG) {
    $err = error_get_last();
    if ($err && in_array($err['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR])) {
        $msg = '[' . date('Y-m-d H:i:s') . '] Fatal Error: ' . $err['message'] . ' in ' . $err['file'] . ':' . $err['line'] . "\n";
        @file_put_contents($OF_ERRLOG, $msg, FILE_APPEND);
        if (strpos($_SERVER['REQUEST_URI'] ?? '', '/api/') === 0) {
            http_response_code(500);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['ok' => false, 'error' => '服务器内部错误']);
        } elseif ($OF_ENV === 'dev') {
            http_response_code(500);
            echo '<pre style="padding:40px;font-family:monospace;color:#dc2626">' . htmlspecialchars($err['message']) . "\n" . htmlspecialchars($err['file'] . ':' . $err['line']) . '</pre>';
        } else {
            http_response_code(500);
            echo '<!DOCTYPE html><html lang="zh-CN"><head><meta charset="UTF-8"><title>出错了 | OpenFlow</title></head><body style="font-family:system-ui,sans-serif;background:#f4f3e9;display:grid;place-items:center;min-height:100vh;margin:0"><div style="text-align:center;max-width:420px;padding:40px"><div style="font-size:48px">😥</div><h1 style="color:#1a1625;font-size:22px;margin:0 0 8px">系统开小差了</h1><p style="color:#6b6580;font-size:14px">请稍后重试，我们已记录问题。</p></div></body></html>';
        }
    }
});

// ─── 路径配置（开源：支持环境变量 / .env 覆盖，默认本项目布局） ───
// 支持的方式（优先级从高到低）：
//   1. 环境变量  OF_DATA_DIR / OF_UPLOAD_DIR
//   2. 根目录 .env 文件（OF_DATA_DIR=...）
//   3. 默认 __DIR__/../data 与 __DIR__/../uploads
if (!defined('OF_DATA_DIR')) {
    $envFile = __DIR__ . '/../.env';
    if (file_exists($envFile)) {
        // 与 scripts/deploy.py 的解析规则保持一致：支持 export 前缀与成对引号；真实环境变量优先（含空值）；
        // 同一个键出现多次时第一条生效（避免 shell 与 Python 读取顺序不一致）。
        foreach (file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#' || !str_contains($line, '=')) continue;
            if (str_starts_with($line, 'export ')) $line = ltrim(substr($line, 7));
            [$k, $v] = array_map('trim', explode('=', $line, 2));
            if ($k === '' || getenv($k) !== false) continue;
            $len = strlen($v);
            if ($len >= 2 && ($v[0] === '"' || $v[0] === "'") && $v[$len - 1] === $v[0]) {
                $v = substr($v, 1, -1);
            }
            putenv("$k=$v");
        }
    }
    $dataDir = getenv('OF_DATA_DIR') ?: __DIR__ . '/../data';
    $uploadDir = getenv('OF_UPLOAD_DIR') ?: __DIR__ . '/../uploads';
    $ofMainDataDir = rtrim($dataDir, '/');

    // ─── 多租户地基───────────────────────
    //
    // 【为什么这一行值钱】全仓有 861 处在用 DATA_DIR，但它们全都读这一个常量，
    // 而常量只在这里定义一次。所以"一个客户一个独立数据目录"这件通常要翻遍
    // 全仓的改造，在这里只需要改这一个解析步骤——861 处自动跟着走。
    //
    // 【默认什么都不变】OF_MULTI_TENANT 不开启时，走的还是原来那两行，
    // 单站部署的行为与之前逐字节一致。这是"大型分支的门票"，不是大型分支本身。
    //
    // 【开启方式】.env 里写：
    //     OF_MULTI_TENANT=1
    //     OF_TENANT_ROOT=/var/www/tenants      # 可选，默认 <data>/tenants
    //   然后 a.example.com 的数据落在 <root>/a.example.com/，
    //        b.example.com 落在 <root>/b.example.com/，天然隔离、可单独备份导出。
    if (getenv('OF_MULTI_TENANT')) {
        $host = strtolower((string)($_SERVER['HTTP_HOST'] ?? ''));
        $host = preg_replace('/:\d+$/', '', $host);              // 去端口
        // 只允许域名字符，杜绝 ../ 之类的目录穿越——这里是拿外部输入拼路径，
        // 是整个多租户方案唯一的安全要害。
        $host = preg_replace('/[^a-z0-9.\-]/', '', (string)$host);
        $host = trim($host, '.-');
        if ($host !== '' && strpos($host, '..') === false) {
            $tenantRoot = getenv('OF_TENANT_ROOT') ?: ($dataDir . '/tenants');
            $dataDir    = rtrim($tenantRoot, '/') . '/' . $host;
            $uploadDir  = getenv('OF_TENANT_UPLOAD_ROOT')
                ? rtrim(getenv('OF_TENANT_UPLOAD_ROOT'), '/') . '/' . $host
                : $dataDir . '/uploads';
            if (!is_dir($dataDir)) @mkdir($dataDir, 0755, true);
            if (!is_dir($uploadDir)) @mkdir($uploadDir, 0755, true);
            define('OF_TENANT', $host);
        }
    }

    // ─── V5 邀请制隔离工作空间会话（workspace tenant）───
    // 不改变默认部署：没有 of_workspace_id 会话时，下面两行与之前逐字节一致。
    // 当会话带有有效 workspace id + 令牌（与 0600 workspace.json 中的 sha256 哈希 hash_equals 校验）时，
    // DATA_DIR / UPLOAD_DIR 切到 base/workspaces/{id}/tenant，全仓 800+ 处读写自动隔离。
    // /join.php 会先定义 OF_MAIN_DATA，确保即便当前已在某个 workspace 里也能读取主目录的邀请码。
    if (!defined('OF_BASE_DATA_DIR')) {
        define('OF_BASE_DATA_DIR', $ofMainDataDir);
    }
    if (!defined('OF_MAIN_DATA') && !empty($_SESSION['of_workspace_id']) && !empty($_SESSION['of_workspace_token'])) {
        require_once __DIR__ . '/../lib/WorkspaceTenancy.php';
        $ofWsId = workspace_safe_id((string)$_SESSION['of_workspace_id']);
        $ofWs = $ofWsId !== '' ? workspace_bootstrap_lookup($ofWsId, (string)$_SESSION['of_workspace_token']) : null;
        if ($ofWs !== null) {
            $dataDir = workspace_tenant_dir($ofWsId);
            $uploadDir = $dataDir . '/uploads';
            if (!is_dir($dataDir)) @mkdir($dataDir, 0750, true);
            if (!is_dir($uploadDir)) @mkdir($uploadDir, 0750, true);
            define('OF_WORKSPACE_ID', $ofWsId);
        } else {
            unset($_SESSION['of_workspace_id'], $_SESSION['of_workspace_token']);
        }
    }

    define('DATA_DIR', rtrim($dataDir, '/'));
    define('UPLOAD_DIR', rtrim($uploadDir, '/'));
}
if (!defined('OF_BASE_DATA_DIR')) define('OF_BASE_DATA_DIR', DATA_DIR);
if (!defined('OF_WORKSPACE_ID')) define('OF_WORKSPACE_ID', '');
// 当前租户标识（单站部署恒为空字符串）
if (!defined('OF_TENANT')) define('OF_TENANT', '');
define('PAGES_DIR', DATA_DIR . '/pages');
define('ARTICLES_DIR', DATA_DIR . '/articles');
define('LEADS_CSV', DATA_DIR . '/leads.csv');
define('SITE_URL', '//' . ($_SERVER['HTTP_HOST'] ?? 'localhost'));

// ─── 后台/API 脚本识别（不再依赖 URL 前缀 /xmp） ───
function of_is_admin_script(): bool {
    $sf = (string)($_SERVER['SCRIPT_FILENAME'] ?? '');
    return $sf !== '' && basename(dirname($sf)) === 'admin';
}
function of_is_api_script(): bool {
    $sf = (string)($_SERVER['SCRIPT_FILENAME'] ?? '');
    return $sf !== '' && basename(dirname($sf)) === 'api';
}
if (PHP_SAPI !== 'cli' && of_is_admin_script() && !headers_sent()) {
    header('Cache-Control: private, no-store, max-age=0');
    header('X-Robots-Tag: noindex, nofollow');
}

// ─── A1 可用化：redirects.json 301 拦截（死配置变生效） ───
// 请求期命中 redirects.json 的 from → 301 到 to。仅 Web GET、非后台/API、精确匹配 path。
if (PHP_SAPI !== 'cli' && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET' && !of_is_admin_script() && !of_is_api_script()) {
    $__reqPath = parse_url(($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/';
    $__redirects = @json_decode((string)@file_get_contents(DATA_DIR . '/redirects.json'), true);
    if (is_array($__redirects) && $__redirects) {
        foreach ($__redirects as $__r) {
            $__from = '/' . trim((string)($__r['from'] ?? ''), '/');
            if ($__from === $__reqPath) {
                $__to = (string)($__r['to'] ?? '');
                if (!empty($__r['gone'])) { http_response_code(410); header('Cache-Control: no-store, max-age=0'); header('Content-Type: text/plain; charset=utf-8'); echo '410 Gone'; exit; }
                if ($__to !== '') { header('Cache-Control: no-store, max-age=0'); header('Location: ' . $__to, true, 301); exit; }
            }
        }
    }
}

/**
 * 绝对 URL —— 站点设置里配了就用配的，否则按当前请求推断。
 * 之前 lib/QuoteSystem.php 里有一份同样的实现；外部协作链接也要用，
 * 与其抄第二份，不如提到这里，让原来那份改成调用它。
 */
function of_abs_url(string $path = ''): string {
    $u = function_exists('site_config_get') ? (string)site_config_get('site_url') : '';
    if ($u === '') {
        $https = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on')
              || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
        $u = ($https ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost');
    }
    return rtrim($u, '/') . ($path !== '' ? '/' . ltrim($path, '/') : '');
}

foreach ([DATA_DIR, PAGES_DIR, ARTICLES_DIR, UPLOAD_DIR] as $dir) {
    if (!is_dir($dir)) mkdir($dir, 0755, true);
}

// ─── 提前页面缓存检查（命中时直接输出并 exit，不加载任何 lib） ───
// 大幅优化有 PageCache 页面的命中速度：此处只做最小操作（无需加载 lib 类）
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET'
    && !of_is_admin_script() && !of_is_api_script()
    && empty($_SESSION['admin_login']) && empty($_SESSION['member_id'])
    && !isset($_GET['nocache'])) {
    $__uri = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
    $__uri = preg_replace('~^/(zh-CN|zh-TW|en|ja|ko|ru|es|pt|ar|fr|de)(/|$)~', '/', $__uri);
    $__path = trim($__uri, '/');
    $__seg = explode('/', $__path)[0] ?? '';
    // 缓存 key 与 PageCache::fullKey() 完全一致：首段 + sha1(路径 + 排序后的查询串 + 主题/语言 cookie)。
    // 以前只用首段：/category/a 与 /category/b 共用缓存，匿名访客点导航任何一项都拿到同一页。
    if ($__seg !== '') {
        $__q = $_GET; unset($__q['nocache'], $__q['utm_source'], $__q['utm_medium'], $__q['utm_campaign'], $__q['utm_term'], $__q['utm_content'], $__q['fbclid'], $__q['gclid']); ksort($__q);
        $__full = $__seg . ':' . sha1($__uri . ($__q ? '?' . http_build_query($__q) : '') . '|' . ($_COOKIE['of_theme'] ?? '') . '|' . ($_COOKIE['of_lang'] ?? ''));
        $__cacheFile = DATA_DIR . '/cache/' . md5('page:' . $__full) . '.cache';
        if (is_file($__cacheFile)) {
            $__data = json_decode(@file_get_contents($__cacheFile), true);
            if (is_array($__data) && ($__data['expires'] ?? 0) > time() && !empty($__data['value'])) {
                echo $__data['value'];
                exit;
            }
        }
    }
}

// ─── 自动加载（按需加载 lib 下纯类） ───
spl_autoload_register(function ($class) {
    $map = [
        'SiteConfig' => 'SiteConfig.php',
        'Cache' => 'Cache.php',
        'FileCache' => 'Cache.php',
        'RedisCache' => 'Cache.php',
    ];
    $file = __DIR__ . '/../lib/' . ($map[$class] ?? $class . '.php');
    if (is_file($file)) require_once $file;
});

require_once __DIR__ . '/seo-functions.php';
require_once __DIR__ . '/review-lib.php';

// ─── 框架库（纯类 + 全局函数型，全部加载以保证函数/类可用） ───
// 说明：函数型库提供全局函数，无法走 autoload，必须显式 require。opcache 下函数定义开销极小。
require_once __DIR__ . '/../lib/PluginSystem.php';
require_once __DIR__ . '/../lib/AuditLog.php';   // 审计：全后台自动留痕依赖它
require_once __DIR__ . '/../lib/CommandPalette.php';
require_once __DIR__ . '/../lib/BookmarkSystem.php';
require_once __DIR__ . '/../lib/FollowSystem.php';
require_once __DIR__ . '/../lib/ReportSystem.php';
require_once __DIR__ . '/../lib/FeaturedSystem.php';
require_once __DIR__ . '/../lib/VersionDiff.php';
require_once __DIR__ . '/../lib/AttributionModel.php';
require_once __DIR__ . '/../lib/SegmentEngine.php';
require_once __DIR__ . '/../lib/IdentityResolver.php';
require_once __DIR__ . '/../lib/DataConnector.php';
require_once __DIR__ . '/../lib/Personalizer.php';
require_once __DIR__ . '/../lib/BillionMail.php';
require_once __DIR__ . '/../lib/WechatMp.php';
require_once __DIR__ . '/../lib/Wecom.php';
require_once __DIR__ . '/../lib/ArticleExport.php';
require_once __DIR__ . '/../lib/AiCenter.php';
require_once __DIR__ . '/../lib/CdpInsight.php';
require_once __DIR__ . '/../lib/MediaMirror.php';  // uploads → R2 双写（fail-soft）
require_once __DIR__ . '/../lib/RealtimeData.php';
require_once __DIR__ . '/../lib/AIBusiness.php';
require_once __DIR__ . '/../lib/CommerceSystem.php';
require_once __DIR__ . '/../lib/WebTools.php';
require_once __DIR__ . '/../lib/WebhookSystem.php';
require_once __DIR__ . '/../lib/CloudflareApi.php';
require_once __DIR__ . '/../lib/EventDictionary.php';
require_once __DIR__ . '/../lib/SearchEngine.php';
require_once __DIR__ . '/../lib/CrawlerDetect.php';
require_once __DIR__ . '/../lib/PageCache.php';
require_once __DIR__ . '/../lib/SelfEvolve.php';
require_once __DIR__ . '/../lib/GrowthEngine.php';
require_once __DIR__ . '/../lib/SafeFix.php';
require_once __DIR__ . '/../lib/ThemeSystem.php';
require_once __DIR__ . '/../lib/GrowthFlywheel.php';
require_once __DIR__ . '/../lib/WorkspaceMode.php';

// ─── 业务函数库（全局函数，必须加载以保证被各类/页面调用） ───
require_once __DIR__ . '/../lib/SiteConfig.php';
require_once __DIR__ . '/../lib/EditionOverlay.php';
require_once __DIR__ . '/../lib/CdpSync.php';
require_once __DIR__ . '/../lib/CdpSystem.php';
require_once __DIR__ . '/../lib/I18n.php';
require_once __DIR__ . '/../lib/I18nContent.php';
require_once __DIR__ . '/../lib/SeoHead.php';
require_once __DIR__ . '/../lib/SkillSystem.php';
require_once __DIR__ . '/../lib/SkillGenerator.php';
require_once __DIR__ . '/../lib/MemberSystem.php';
require_once __DIR__ . '/../lib/FlowSystem.php';
require_once __DIR__ . '/../lib/CrmSystem.php';
require_once __DIR__ . '/../lib/AnalyticsSystem.php';
require_once __DIR__ . '/../lib/DashboardSystem.php';
require_once __DIR__ . '/../lib/ShopSystem.php';
require_once __DIR__ . '/../lib/MallSystem.php';
require_once __DIR__ . '/../lib/MessageSystem.php';
require_once __DIR__ . '/../lib/MembershipSystem.php';
require_once __DIR__ . '/../lib/SubscriptionSystem.php';
require_once __DIR__ . '/../lib/ConsultationSystem.php';
require_once __DIR__ . '/../lib/LiveSystem.php';
require_once __DIR__ . '/../lib/KnowledgeSystem.php';
require_once __DIR__ . '/../lib/AutomationSystem.php';
require_once __DIR__ . '/../lib/CanvasSystem.php';
require_once __DIR__ . '/../lib/MailCampaign.php';
require_once __DIR__ . '/../lib/MailChannel.php';
require_once __DIR__ . '/../lib/GeoSystem.php';
require_once __DIR__ . '/../lib/SentimentSystem.php';
require_once __DIR__ . '/../lib/SocialPublisher.php';
require_once __DIR__ . '/../lib/ModerationSystem.php';
require_once __DIR__ . '/../lib/NotifyChannels.php';
require_once __DIR__ . '/../lib/StorageSystem.php';
require_once __DIR__ . '/../lib/ProfilingSystem.php';
require_once __DIR__ . '/../lib/ArticleStats.php';
require_once __DIR__ . '/../lib/FunnelGuard.php';
require_once __DIR__ . '/../lib/FrequencyCap.php';
require_once __DIR__ . '/../lib/Gamification.php';
require_once __DIR__ . '/../lib/ProgressSystem.php';
require_once __DIR__ . '/../lib/CouponSystem.php';
require_once __DIR__ . '/../lib/QrTrack.php';
require_once __DIR__ . '/../lib/ShareTrack.php';
require_once __DIR__ . '/../lib/SeoConsole.php';
require_once __DIR__ . '/../lib/ShortcodeSystem.php';
require_once __DIR__ . '/../lib/CommentSystem.php';
require_once __DIR__ . '/../lib/OrgSystem.php';
require_once __DIR__ . '/../lib/AdSystem.php';
require_once __DIR__ . '/../lib/AdCampaign.php';
require_once __DIR__ . '/../lib/ActivationSystem.php';
require_once __DIR__ . '/../lib/MarketplaceSystem.php';
require_once __DIR__ . '/../lib/PaymentChannel.php';
require_once __DIR__ . '/../lib/PrivacySystem.php';
require_once __DIR__ . '/../lib/ConversionApi.php';
require_once __DIR__ . '/../lib/CopilotActions.php';
require_once __DIR__ . '/../lib/InboundReceiver.php';
require_once __DIR__ . '/../lib/KnowledgeSync.php';
require_once __DIR__ . '/../lib/MigrationSystem.php';
require_once __DIR__ . '/../lib/DataSync.php';
require_once __DIR__ . '/../lib/WorkspaceTenancy.php';
require_once __DIR__ . '/../lib/comment-widget.php';
PluginSystem::load_plugins();

// ─── RBAC ──────────────────────────────────────────
// Users stored in data/users.json
function get_users(): array {
    return json_read(DATA_DIR . '/users.json');
}

function save_users(array $users): bool {
    return json_write(DATA_DIR . '/users.json', $users);
}

// Bootstrap default users if none exist
$users = json_read(DATA_DIR . '/users.json');
if (empty($users)) {
    $users = [
        'Seven' => [
            'password_hash' => password_hash('jWj2HB3SmZM6a&4zir', PASSWORD_DEFAULT),
            'role' => 'admin',
            'name' => '超级管理员',
        ],
        'marketing' => [
            'password_hash' => password_hash('marketing2024', PASSWORD_DEFAULT),
            'role' => 'marketing',
            'name' => '市场总监',
        ],
        'sales' => [
            'password_hash' => password_hash('sales2024', PASSWORD_DEFAULT),
            'role' => 'sales',
            'name' => '销售总监',
        ],
    ];
    save_users($users);
}

// 全量权限清单（唯一真源）。admin 永远等于它——新增权限自动归 admin，
// 也就不会因为"忘了给 admin 加"而把自己关在门外。角色编辑器也按它出复选框。
function of_perm_registry(): array {
    return ['pages', 'articles', 'ingest', 'categories', 'tags', 'topics', 'authors', 'promos', 'landing', 'events', 'courses', 'downloads', 'community-config', 'tasks', 'survey', 'nps', 'campaigns', 'ai-config', 'knowledge', 'sms', 'forms', 'submissions', 'channels', 'wechat-mp', 'social', 'conversion', 'seo', 'seo-tools', 'seo-batch', 'redirects', 'structured', 'geo', 'sentiment', 'seo-console', 'profiling', 'notify-channels', 'cdp', 'themes', 'plugins', 'activity', 'media', 'dam', 'qr', 'utm-builder', 'scripts', 'abtests', 'ma-sync', 'reviews', 'approvals', 'shop-settings', 'commerce', 'navigation', 'site-builder', 'podcasts', 'community-mod', 'automation', 'insights', 'subscription', 'consultation', 'live', 'membership', 'messages', 'storage', 'moderation', 'marketplace', 'flow', 'tracking', 'canvas', 'analytics', 'dashboard', 'crm', 'leads', 'quotes', 'brain', 'cpt', 'export', 'settings', 'evolution', 'devops', 'users', 'email', 'bookmarks', 'follows', 'featured', 'version-diff', 'segments', 'security', 'prodeck', 'prodeck_observe', 'studio', 'content-hub', 'ecoflow'];
}

// 内置角色。admin 恒为全量；marketing/sales 是可被 data/roles.json 覆盖的默认值。
function of_builtin_roles(): array {
    return [
        'admin'     => of_perm_registry(),
        'marketing' => ['studio', 'content-hub', 'ecoflow', 'pages', 'articles', 'cpt', 'ingest', 'categories', 'tags', 'topics', 'authors', 'promos', 'landing', 'events', 'courses', 'downloads', 'community-config', 'tasks', 'survey', 'nps', 'campaigns', 'ai-config', 'knowledge', 'sms', 'forms', 'submissions', 'channels', 'wechat-mp', 'social', 'conversion', 'seo', 'seo-tools', 'seo-batch', 'redirects', 'structured', 'geo', 'sentiment', 'seo-console', 'profiling', 'notify-channels', 'cdp', 'themes', 'plugins', 'activity', 'media', 'dam', 'qr', 'utm-builder', 'reviews', 'approvals', 'shop-settings', 'commerce', 'navigation', 'site-builder', 'podcasts', 'community-mod', 'automation', 'insights', 'subscription', 'consultation', 'live', 'membership', 'messages', 'storage', 'moderation', 'marketplace', 'flow', 'tracking', 'canvas', 'analytics', 'dashboard', 'crm', 'email', 'bookmarks', 'follows', 'featured', 'version-diff', 'segments', 'security'],
        'sales'     => ['studio', 'ecoflow', 'dashboard', 'crm', 'leads', 'quotes', 'brain', 'segments', 'consultation', 'insights', 'security'],
    ];
}

// 自定义角色（data/roles.json）。结构：{"角色名": {"label": "...", "perms": [...]}}。
function of_custom_roles(): array {
    $raw = json_read(DATA_DIR . '/roles.json');
    return is_array($raw) ? $raw : [];
}

// Role permission map：内置 + 自定义合并。admin 永不被覆盖（防自锁）。
function role_perms(): array {
    $roles = of_builtin_roles();
    foreach (of_custom_roles() as $name => $def) {
        if ($name === 'admin') continue;                 // admin 恒为全量，不许削弱
        $perms = is_array($def['perms'] ?? null) ? $def['perms'] : (is_array($def) ? $def : []);
        // 只接受注册表里存在的权限，挡掉脏数据
        $roles[$name] = array_values(array_intersect(of_perm_registry(), $perms));
    }
    return $roles;
}

// 角色的中文名（内置固定，自定义读 label）
function role_label(string $role): string {
    $builtin = ['admin' => '超级管理员', 'marketing' => '市场运营', 'sales' => '销售'];
    if (isset($builtin[$role])) return $builtin[$role];
    $c = of_custom_roles()[$role] ?? [];
    return $c['label'] ?? $role;
}

function has_perm(string $perm): bool {
    $role = $_SESSION['admin_role'] ?? '';

    // Fallback: if admin_user exists but no role, treat as admin (migration safety)
    if (empty($role) && isset($_SESSION['admin_user'])) {
        $role = 'admin';
        $_SESSION['admin_role'] = 'admin';
    }

    $perms = role_perms()[$role] ?? [];
    return in_array($perm, $perms, true);
}

function require_perm(string $perm): void {
    if (!has_perm($perm)) {
        http_response_code(403);
        $role = $_SESSION['admin_role'] ?? '未设置';
        $user = $_SESSION['admin_user'] ?? '未登录';
        die("权限不足 (角色: {$role}, 用户: {$user}, 所需权限: {$perm})，请联系管理员。");
    }
}

// ─── 工作台权限键（D4：五大入口统一守卫 / 侧栏显隐复用同一组权限）────────
function has_any_perm(array $perms): bool {
    foreach ($perms as $p) if (is_string($p) && $p !== '' && has_perm($p)) return true;
    return false;
}

function require_any_perm(array $perms, string $label = ''): void {
    if (!has_any_perm($perms)) {
        http_response_code(403);
        $role = $_SESSION['admin_role'] ?? '未设置';
        $user = $_SESSION['admin_user'] ?? '未登录';
        $need = $label !== '' ? $label : implode(' / ', array_map('strval', $perms));
        die("权限不足 (角色: {$role}, 用户: {$user}, 所需权限: {$need})，请联系管理员。");
    }
}

/**
 * 工作台入口权限映射：每个入口一个工作台权限键 + 历史细粒度权限别名（向后兼容自定义角色）。
 * 侧栏显隐与页面守卫统一读取这里，同一个角色看到什么就能进什么。
 *
 * @return array<string,array{label:string,perms:array<int,string>}>
 */
function of_workspace_access_map(): array {
    return [
        'studio'      => ['label' => 'Studio',      'perms' => ['studio', 'settings']],
        'content-hub' => ['label' => '风媒 MFlow',  'perms' => ['content-hub', 'pages', 'articles', 'tasks', 'community-config', 'dam', 'media', 'seo', 'seo-tools', 'redirects', 'ingest', 'downloads', 'podcasts', 'settings']],
        'insights'    => ['label' => '洞澜 inFlow', 'perms' => ['insights', 'analytics', 'cdp', 'segments', 'abtests', 'tracking', 'settings']],
        'automation'  => ['label' => '触级 UserLoop', 'perms' => ['automation', 'email', 'wechat-mp', 'forms', 'social', 'settings']],
        'ecoflow'     => ['label' => '生态 EcoFlow', 'perms' => ['ecoflow', 'commerce', 'marketplace', 'crm', 'courses', 'plugins', 'events', 'live', 'consultation', 'leads', 'quotes', 'shop-settings', 'navigation', 'settings']],
    ];
}

/** 某工作台入口可用的权限列表（供侧栏 perm 与守卫复用）。 */
function admin_workspace_perms(string $key): array {
    return of_workspace_access_map()[$key]['perms'] ?? [$key];
}

/** 当前角色是否可以进入某工作台入口。 */
function admin_workspace_can(string $key): bool {
    return has_any_perm(admin_workspace_perms($key));
}

/** 工作台入口守卫：无任一权限时返回标准 403。 */
function require_workspace(string $key): void {
    if (!admin_workspace_can($key)) {
        $map = of_workspace_access_map();
        require_any_perm(admin_workspace_perms($key), $key . ($map[$key]['label'] ?? ''));
    }
}

/**
 * D4：后台页面路径 → 当前用户能否打开（用于「使用分析」等全量页面清单视图，避免展示打不开的死链）。
 * 仅登记守卫比 settings 更严的页面；未登记的页面按默认放行，由页面自身守卫兜底。
 */
function admin_path_can_open(string $path): bool {
    if (!function_exists('admin_slug_from_route')) {
        require_once dirname(__DIR__) . '/lib/AdminInventory.php';
    }
    $slug = admin_slug_from_route($path);
    $restricted = [
        'api-permissions' => ['security'],
        'bookmarks'       => ['bookmarks'],
        'follows'         => ['follows'],
        'inbox'           => ['messages'],
        'landing-pages'   => ['landing', 'conversion', 'pages'],
        'prodeck'         => ['prodeck'],
        'roles'           => ['users'],
        'users'           => ['users'],
        'debug'           => ['devops'],
    ];
    if (!isset($restricted[$slug])) return true;
    return has_any_perm($restricted[$slug]);
}

/** 登录后默认落点：按角色真实可访问的工作台顺序回退，避免一登录就撞 403。 */
function admin_default_home_path(): string {
    if (admin_workspace_can('studio')) return '/studio';
    if (admin_workspace_can('content-hub')) return '/content-hub';
    if (has_any_perm(['landing', 'conversion', 'pages'])) return '/landing-pages';
    if (admin_workspace_can('insights')) return '/insights';
    if (admin_workspace_can('automation')) return '/automation';
    if (admin_workspace_can('ecoflow')) return '/ecoflow';
    if (has_perm('prodeck')) return '/prodeck';
    return '/workspace';
}

// ─── Auth ──────────────────────────────────────────
/**
 * 校验站内登录回跳路径，严格防御开放重定向（Open Redirect）与响应头注入。
 * 仅允许单斜杠 "/" 开头的同源相对路径，拒绝 "//evil"、反斜杠、控制字符及登录/登出页循环。
 */
function of_safe_redirect(string $raw): string {
    $raw = trim($raw);
    if ($raw === '' || strlen($raw) > 1024) return '';
    if (preg_match('/[\x00-\x1f\x7f\\\\]/', $raw)) return '';
    if ($raw[0] !== '/' || str_starts_with($raw, '//')) return '';
    $parts = @parse_url($raw);
    if (!is_array($parts)) return '';
    if (isset($parts['scheme']) || isset($parts['host']) || isset($parts['user']) || isset($parts['pass']) || isset($parts['port'])) {
        return '';
    }
    $path = (string)($parts['path'] ?? '');
    if ($path === '' || $path[0] !== '/' || str_starts_with($path, '//')) return '';
    if (preg_match('~^/(?:xmp/)?(?:login|logout)(?:\.php)?(?:/|$)~i', $path)) return '';
    return $raw;
}

function is_logged_in(): bool {
    return isset($_SESSION['admin_login']) && $_SESSION['admin_login'] === true;
}

function require_login(): void {
    if (PHP_SAPI !== 'cli' && !headers_sent()) {
        header('Cache-Control: private, no-store, max-age=0');
        header('X-Robots-Tag: noindex, nofollow');
    }
    if (!is_logged_in()) {
        $to = '/login/';
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
            $req = of_safe_redirect((string)($_SERVER['REQUEST_URI'] ?? ''));
            if ($req !== '' && $req !== '/' && $req !== '/workspace') {
                $to .= '?redirect=' . rawurlencode($req);
            }
        }
        header('Location: ' . $to);
        exit;
    }
    // 设备绑定在线会话校验（观察员等开启设备锁定的账号，若在其他设备触发销毁则原会话立即失效）
    if (($_SESSION['admin_role'] ?? '') !== 'admin' && is_file(__DIR__ . '/../lib/ProDeck.php')) {
        require_once __DIR__ . '/../lib/ProDeck.php';
        $devSess = pd_enforce_active_device_session();
        if (empty($devSess['ok'])) {
            header('Location: /login/?pd_revoked=1');
            exit;
        }
    }
    // 结构性 CSRF 收口：每个后台页都在顶部调用 require_login()，把校验放这里，
    // 整类「某个 POST 处理器忘了校验」的漏洞就结构性消失了，而不是逐页去补。
    // 公开页 / API 不调用 require_login()，所以不受影响（它们有各自的鉴权）。
    csrf_guard_auto();
    // 删除防护：非 admin 角色（内测/受限账号）可查看、新增、编辑，但禁止删除/清空/恢复已删内容。
    delete_guard_auto();
    // 同一个闸口顺带把「谁在什么时候改了什么」记下来——审计从此是结构性覆盖，
    // 而不是指望每个处理器记得手写。具体处理器仍可再补更详细的 audit()。
    audit_auto();
    // 写操作有了留痕，**读**却一直没有：于是"他们实际在用哪些页"从来无法回答，
    // 裁剪导航只能靠猜。这里按天聚合计数（不存单条、不记 IP），补上这块空白。
    page_usage_auto();
}

/**
 * 页面访问埋点的安全外壳：懒加载 + 全程吞异常。
 * 埋点是观测手段，任何情况下都不该让它把页面打挂。
 */
function page_usage_auto(): void {
    if (defined('OF_NO_PAGE_USAGE')) return;
    try {
        require_once __DIR__ . '/../lib/PageUsage.php';
        page_usage_record();
    } catch (\Throwable $e) { /* 埋点失败静默 */ }
}

/**
 * 统一审计入口：包一层 try/catch，记日志绝不能反过来搞挂业务。
 * 用它而不是直接 AuditLog::log()，这样即使审计类不在也安全降级。
 */
function audit(string $action, string $category = 'admin', array $details = []): void {
    try {
        if (class_exists('AuditLog')) AuditLog::log($action, $category, $details);
    } catch (\Throwable $e) { /* 审计失败静默 */ }
}

/**
 * 对每个「改状态」的后台请求自动留痕（在 CSRF 校验通过之后）。
 * 只记路径、方法、脱敏后的参数键值——密码/token/卡号等敏感字段一律抹掉。
 */
/** 参数脱敏：密码/token/卡号一类的键一律抹掉，长值截断。后台与 API 共用一份。 */
function audit_redact(array $src): array {
    $out = [];
    foreach ($src as $k => $v) {
        if (preg_match('/pass|pwd|token|secret|csrf|cvv|card|api[_-]?key|private/i', (string)$k)) {
            $out[$k] = '***'; continue;
        }
        if (is_array($v)) { $out[$k] = '[array]'; continue; }
        $s = (string)$v;
        $out[$k] = mb_strlen($s) > 120 ? mb_substr($s, 0, 120) . '…' : $s;
    }
    return $out;
}

/**
 * 判断这次请求是不是「会改状态」。后台与 API 共用同一套判定，
 * 免得两边对"什么算写操作"理解不一致。
 * @return string '' 表示只读；否则返回动作词（post/delete/…）
 */
function audit_write_verb(): string {
    $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
    if (in_array($method, ['POST', 'PUT', 'PATCH', 'DELETE'], true)) return strtolower($method);
    foreach (['delete','del','remove','uninstall','toggle','purge','clear','reset','drop','destroy','revoke'] as $k) {
        if (isset($_GET[$k]) && $_GET[$k] !== '') return $k;
    }
    return '';
}

/**
 * 删除防护：内测/受限角色可查看、新增、编辑，但禁止任何删除/清空/恢复已删内容的动作。
 *
 * 设计意图：
 * -「能看所有、能用所有，但不能删东西」——这是给同事/内测用户的安全边界。
 * - 只在「会改状态」的删除类动作上拦截，不影响新增/编辑/审核等非破坏性操作。
 * - admin 角色不受限；所有其他角色（operator / marketing / sales 等）一律拦截，
 *   避免某些模块没在角色白名单里挂删除权限而漏网。
 */
function delete_guard_auto(): void {
    if (defined('OF_NO_DELETE_GUARD')) return;                 // 逃生舱
    if (!is_logged_in()) return;
    if (($_SESSION['admin_role'] ?? '') === 'admin') return;   // 管理员不受限

    $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
    $action = '';

    // POST/PUT/PATCH：读 action 字段（动作语义），忽略纯新增/编辑
    if ($method !== 'GET') {
        $a = isset($_POST['action']) ? strtolower(trim((string)$_POST['action'])) : '';
        $batch = isset($_POST['batch_action']) ? strtolower(trim((string)$_POST['batch_action'])) : '';
        $action = ($a !== '' ? $a : $batch);
    } else {
        // 破坏性 GET 参数
        foreach (['delete','del','remove','uninstall','purge','clear','reset','drop','destroy','revoke','trash','restore','empty'] as $k) {
            if (isset($_GET[$k]) && $_GET[$k] !== '') { $action = $k; break; }
        }
    }

    // 删除语义词表：只要动作名命中即拦截（new/save/update/edit/approve 等不在列）
    static $destructive = ['delete','del','remove','purge','clear','reset','drop','destroy','revoke',
                           'trash','restore','empty','permanent_delete','bulk_delete','batch_delete',
                           'clear_all','clear_trash','empty_trash','restore_trash','clear_cache','delete_all'];
    $hit = '';
    foreach ($destructive as $k) {
        if (strpos($action, $k) !== false) { $hit = $k; break; }
    }
    if ($hit === '') return;

    http_response_code(403);
    $role = $_SESSION['admin_role'] ?? '未设置';
    $user = $_SESSION['admin_user'] ?? '未登录';
    die("删除防护：当前账号（{$user}，角色：{$role}）仅可查看与编辑，无法执行删除/清空/恢复操作。如需删除，请联系管理员。");
}

function audit_auto(): void {
    if (defined('OF_NO_AUTO_AUDIT')) return;
    $verb = audit_write_verb();
    if ($verb === '') return;
    $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
    $params = audit_redact($method === 'GET' ? $_GET : $_POST);
    // 从路径推断模块名，作为分类
    $page = basename(strtok((string)($_SERVER['REQUEST_URI'] ?? ''), '?'), '.php') ?: 'admin';
    audit("{$verb} {$page}", 'admin', ['params' => $params]);
}

/**
 * 对「会改状态」的请求自动校验 CSRF。
 *
 * - 所有非幂等方法（POST/PUT/PATCH/DELETE）一律校验。
 * - 破坏性 GET（?delete= / ?uninstall= / ?toggle= 等）也校验——历史遗留
 *   用 GET 触发删除的地方不少，一个 <img src> 就能打，必须堵。
 * - 页面若确有特殊理由自行处理，可在 require_login() 前 define('OF_NO_AUTO_CSRF', 1)
 *   显式退出（目前无页面需要，留作逃生舱）。
 */
function csrf_guard_auto(): void {
    if (defined('OF_NO_AUTO_CSRF')) return;
    $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
    $unsafe = in_array($method, ['POST', 'PUT', 'PATCH', 'DELETE'], true);
    if (!$unsafe) {
        // 破坏性 GET 动作参数
        static $destructive = ['delete', 'del', 'remove', 'uninstall', 'toggle',
                               'purge', 'clear', 'reset', 'drop', 'destroy', 'revoke'];
        foreach ($destructive as $k) {
            if (isset($_GET[$k]) && $_GET[$k] !== '') { $unsafe = true; break; }
        }
    }
    if ($unsafe) csrf_verify();
}

// ─── CSRF Token ─────────────────────────────────────
function csrf_token(): string {
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function csrf_field(): string {
    return '<input type="hidden" name="_csrf_token" value="' . csrf_token() . '">';
}

function csrf_verify(): void {
    $token = $_POST['_csrf_token'] ?? $_GET['_csrf_token'] ?? $_GET['csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
    if (empty($token) || !hash_equals($_SESSION['csrf_token'] ?? '', $token)) {
        http_response_code(403);
        die('CSRF 验证失败，请刷新页面重试。');
    }
}

// ─── 输入参数安全读取 ──────────────────────────
/**
 * 安全读取 GET/POST 参数，强制转字符串（防止 ?param[]=x 数组注入导致的 Array to string conversion）
 * @param string $key  参数名
 * @param string $def  默认值
 * @param bool $post   优先取 POST 还是 GET（默认 GET）
 */
function req_str(string $key, string $def = '', bool $post = false): string {
    $src = $post ? ($_POST[$key] ?? $_GET[$key] ?? null) : ($_GET[$key] ?? $_POST[$key] ?? null);
    return is_string($src) ? $src : $def;
}

// ─── CORS ──────────────────────────────────────────
function cors_headers(): void {
    // 允许的跨域来源：默认主站 + 可配置的监控站点
    $allowed = [rtrim(site_config_get('site_url'), '/')];
    $settings = json_read(DATA_DIR . '/settings.json');
    $extra = $settings['cors_origins'] ?? '';
    if ($extra) {
        foreach (array_map('trim', explode(',', $extra)) as $o) {
            if ($o) $allowed[] = rtrim($o, '/');
        }
    }
    $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
    if ($origin && in_array(rtrim($origin, '/'), $allowed, true)) {
        header('Access-Control-Allow-Origin: ' . $origin);
        header('Vary: Origin');
    }
    header('Access-Control-Allow-Headers: Content-Type, X-CSRF-Token');
    header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
    header('Access-Control-Allow-Credentials: true');
}

// ─── Security Headers ──────────────────────────────
function security_headers(): void {
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: SAMEORIGIN');
    header('X-XSS-Protection: 1; mode=block');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') {
        header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
    }
}

// ── Login URL & password reset ───
function user_login_url(string $username): string {
    // 站点 URL：优先 SiteConfig，其次自动检测，最后相对路径
    if (function_exists('site_config_get')) {
        $base = site_config_get('site_url');
        if ($base && !str_contains($base, 'localhost')) {
            return rtrim($base, '/') . '/login';
        }
    }
    $protocol = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on') ? 'https' : 'http';
    $host = $_SERVER['HTTP_HOST'] ?? '';
    if ($host) {
        $base = $protocol . '://' . $host;
        return $base . '/login';
    }
    return '/login';
}

function user_reset_password(string $username, string $newPassword): array {
    $users = get_users();
    if (!isset($users[$username])) return ['ok' => false, 'error' => '用户不存在'];
    $users[$username]['password_hash'] = password_hash($newPassword, PASSWORD_DEFAULT);
    save_users($users);
    return ['ok' => true];
}

// Send password reset email (requires SMTP)
function user_send_reset_email(string $username): array {
    $users = get_users();
    if (!isset($users[$username])) return ['ok' => false, 'error' => '用户不存在'];
    $u = $users[$username];
    if (empty($u['email'])) return ['ok' => false, 'error' => '该账户未设置邮箱'];

    $token = bin2hex(random_bytes(16));
    $users[$username]['reset_token'] = $token;
    $users[$username]['reset_token_expires'] = time() + 3600;
    save_users($users);

    $url = site_config_get('site_url') . '/reset-password?token=' . $token;
    $subject = 'OpenFlow 密码重置';
    $body = "你好 {$u['name']}，\n\n点击以下链接重置密码（1小时内有效）：\n{$url}\n\n如非本人操作请忽略。";

    $settings = site_config();
    if (!empty($settings['smtp_host']) && !empty($settings['smtp_user'])) {
        // 邮件发送实现缺失时优雅降级（此前会直接 Fatal），并把链接交给管理员转达
        if (!function_exists('smtp_send')) {
            error_log('[openflow] smtp_send() 未实现，密码重置邮件无法发送（to=' . $u['email'] . '）');
            return ['ok' => false, 'error' => '邮件发送功能尚未实现，请联系管理员手动重置', 'token_url' => $url];
        }
        $sent = smtp_send($u['email'], $subject, $body, $settings);
        return $sent ? ['ok' => true] : ['ok' => false, 'error' => '邮件发送失败', 'token_url' => $url];
    }
    return ['ok' => false, 'error' => 'SMTP 未配置，请联系管理员手动重置', 'token_url' => $url];
}

// ─── JSON helpers ──────────────────────────────────
function json_read(string $path): array {
    if (!is_file($path)) return [];
    $raw = @file_get_contents($path);
    if ($raw === false || $raw === '') return [];
    $decoded = json_decode($raw, true);
    return is_array($decoded) ? $decoded : [];
}

function json_write(string $path, array $data): bool {
    $dir = dirname($path);
    if (!is_dir($dir)) {
        @mkdir($dir, 0755, true);
    }
    // 编码守卫：json_encode 失败（例如数据里混入非 UTF-8 二进制）时**绝不落盘**——
    // 否则会把文件写成空字符串，静默丢掉整份数据。这种情况记一条日志，返回 false 让调用方知道。
    $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    if ($json === false) {
        @error_log('[json_write] 编码失败，已跳过写入：' . $path . '（' . json_last_error_msg() . '）');
        return false;
    }
    // 原子落盘（解 B3 并发写穿/截断风险）：先写临时文件（带 LOCK_EX），成功后再 rename 替换目标文件。
    try {
        $suffix = bin2hex(random_bytes(4));
    } catch (\Throwable $e) {
        $suffix = (string)mt_rand(100000, 999999);
    }
    $tmp = $path . '.tmp.' . getmypid() . '.' . $suffix;
    $written = @file_put_contents($tmp, $json, LOCK_EX);
    if ($written === false) {
        @unlink($tmp);
        // 极端权限回退：若目录不可建新文件但目标文件可写，退回带 LOCK_EX 直写
        return @file_put_contents($path, $json, LOCK_EX) !== false;
    }
    if (!@rename($tmp, $path)) {
        @unlink($tmp);
        return @file_put_contents($path, $json, LOCK_EX) !== false;
    }
    return true;
}

/**
 * 并发安全的读-改-写原语（flock 独占锁 + 原子落盘，用于多插件/Webhook 并发更新同一 JSON 文件）。
 *
 * @param callable(array): array $mutator 接收当前数组，返回新数组
 * @return array{ok:bool, data:array}
 */
function json_update(string $path, callable $mutator): array {
    $dir = dirname($path);
    if (!is_dir($dir)) {
        @mkdir($dir, 0755, true);
    }
    $lockFile = $path . '.lock';
    $fh = @fopen($lockFile, 'c+');
    if ($fh === false) {
        $cur = json_read($path);
        $next = $mutator($cur);
        if (!is_array($next)) $next = $cur;
        return ['ok' => json_write($path, $next), 'data' => $next];
    }
    $ok = false;
    $next = [];
    try {
        if (flock($fh, LOCK_EX)) {
            $cur = json_read($path);
            $next = $mutator($cur);
            if (!is_array($next)) $next = $cur;
            $ok = json_write($path, $next);
            flock($fh, LOCK_UN);
        }
    } finally {
        fclose($fh);
    }
    return ['ok' => $ok, 'data' => $next];
}

/**
 * 统一空态：一句话说明「为什么空」+ 下一步 + 一个直达动作。
 *
 * 【为什么集中一处】空态是最容易变成"死胡同"的地方——用户第一次进来看到「暂无」
 * 就退出了。各页手写会越写越不一样，也没法统一审计；这里给一个组件，
 * 审计脚本按 empty-next 标记即可准确统计"有多少空态给了出路"。
 */
function empty_state(string $title, string $hint = '', string $cta = '', string $href = '', string $agentIntent = ''): string {
    $html = '<div class="empty empty-next"><b class="empty-t">' . htmlspecialchars($title) . '</b>';
    if ($hint !== '') $html .= '<p class="empty-h">' . htmlspecialchars($hint) . '</p>';
    $actions = [];
    if ($cta !== '' && $href !== '') {
        $actions[] = '<a class="btn btn-p btn-sm" href="' . htmlspecialchars($href) . '">' . htmlspecialchars($cta) . '</a>';
    }
    if ($agentIntent !== '') {
        $actions[] = '<button type="button" class="btn btn-ghost btn-sm" data-of-agent-open data-agent-intent="' . htmlspecialchars($agentIntent) . '">让 Agent 帮我做</button>';
    }
    if ($actions) $html .= '<div class="empty-actions">' . implode('', $actions) . '</div>';
    return $html . '</div>';
}

/**
 * 可复用帮助气泡：? 按钮 + 浮层；点击 / 键盘可开合，Esc 或点外部关闭（交互在 assets/admin-ui.js）。
 * 页面首屏的说明文字尽量收进这里，不再铺长段解释。
 */
function admin_help(string $title, string $text, string $label = '?'): string {
    static $seq = 0;
    $seq++;
    $id = 'ofHelp' . $seq;
    return '<span class="of-help">'
        . '<button type="button" class="of-help-btn" data-of-help aria-expanded="false" aria-controls="' . $id . '" aria-label="' . htmlspecialchars($title . ' 说明') . '">' . htmlspecialchars($label) . '</button>'
        . '<span class="of-help-pop" id="' . $id . '" role="note" hidden><strong>' . htmlspecialchars($title) . '</strong><span>' . htmlspecialchars($text) . '</span></span>'
        . '</span>';
}

/**
 * 统一后台页头（h1 + banner tag + 一句话副标题 + 右侧动作 + 可选 ? 帮助气泡）。
 * TIPS 五大入口 / Studio / Command 等顶级工作台均通过本函数输出，避免各页自造一套头图/长文案。
 *
 * $opts:
 *   title, tag, tagline, help (string|['title'=>..,'text'=>..]),
 *   actions (list: ['label'=>..,'href'=>..?,'class'=>..?,'attrs'=>[..],'html'=>raw])
 *   more    (list: 同 actions；渲染进「更多 ▾」下拉，低频动作收这里)
 */
function admin_page_head(array $opts): string {
    $title = (string)($opts['title'] ?? '');
    $tag = (string)($opts['tag'] ?? '');
    $tagline = (string)($opts['tagline'] ?? '');
    $help = $opts['help'] ?? null;
    $html = '<div class="of-page-head"><div class="of-page-head-main"><div class="of-page-head-row"><h1>' . htmlspecialchars($title) . '</h1>';
    if ($tag !== '') $html .= '<span class="of-flow-banner-tag">' . htmlspecialchars($tag) . '</span>';
    if (is_array($help)) {
        $html .= admin_help((string)($help['title'] ?? '说明'), (string)($help['text'] ?? ''));
    } elseif (is_string($help) && $help !== '') {
        $html .= admin_help('说明', $help);
    }
    $html .= '</div>';
    if ($tagline !== '') $html .= '<p class="sub of-page-head-tagline">' . htmlspecialchars($tagline) . '</p>';
    $html .= '</div>';

    $renderItems = static function (array $items): string {
        $out = '';
        foreach ($items as $it) {
            if (!is_array($it)) continue;
            if (isset($it['html'])) { $out .= (string)$it['html']; continue; }
            $label = (string)($it['label'] ?? '');
            if ($label === '') continue;
            $cls = (string)($it['class'] ?? 'btn btn-ghost btn-sm');
            $attrs = '';
            if (!empty($it['id'])) $attrs .= ' id="' . htmlspecialchars((string)$it['id']) . '"';
            if (!empty($it['title'])) $attrs .= ' title="' . htmlspecialchars((string)$it['title']) . '"';
            foreach ((array)($it['attrs'] ?? []) as $k => $v) {
                if (!preg_match('/^[a-z0-9_.-]+$/i', (string)$k)) continue;
                $attrs .= ' ' . $k . '="' . htmlspecialchars((string)$v) . '"';
            }
            if (!empty($it['href'])) {
                $out .= '<a class="' . htmlspecialchars($cls) . '" href="' . htmlspecialchars((string)$it['href']) . '"' . $attrs . '>' . htmlspecialchars($label) . '</a>';
            } else {
                $out .= '<button type="button" class="' . htmlspecialchars($cls) . '"' . $attrs . '>' . htmlspecialchars($label) . '</button>';
            }
        }
        return $out;
    };

    $actionsHtml = $renderItems(is_array($opts['actions'] ?? null) ? $opts['actions'] : []);
    $moreHtml = $renderItems(is_array($opts['more'] ?? null) ? $opts['more'] : []);
    if ($moreHtml !== '') {
        $actionsHtml .= '<details class="of-menu of-head-more"><summary class="btn btn-ghost btn-sm">更多 ▾</summary><div class="of-menu-list">' . $moreHtml . '</div></details>';
    }
    if ($actionsHtml !== '') $html .= '<div class="of-page-head-actions">' . $actionsHtml . '</div>';
    return $html . '</div>';
}

function is_installed(): bool {
    $settings = json_read(DATA_DIR . '/settings.json');
    return !empty($settings['installed']);
}

function msg(string $type, string $text): string {
    return '<div class="msg msg-' . $type . '">' . htmlspecialchars($text) . '</div>';
}

/**
 * 统一后台页内主标签栏（所有顶级工作台与二级页面共用，样式见 assets/admin-ui.css 的 .of-flow-tabs）。
 *
 * 约定（docs/ADMIN-UX.md）：
 * - 页内主 tab 统一用 .of-flow-tabs / .of-flow-tab，当前项带 .on + aria-current="page"；
 * - 嵌套在中心页里的二级 tab 追加 class "of-flow-tabs-sub"（视觉降级，避免与一级页签抢层级）；
 * - 簇内兄弟页跳转继续由框架注入的 .of-ctabs 负责，页面不再另造一套 tab 组件；
 * - $items 每项：['label' => 文案, 'href' => 链接, 'on' => bool, 'raw' => 是否原样输出 HTML（默认 false 会转义）]。
 *
 * @param array<int,array{label:string,href:string,on?:bool,raw?:bool}> $items
 * @param array{id?:string,provider?:string,aria?:string,class?:string,style?:string,extra?:string} $opts
 */
function admin_tab_nav(array $items, array $opts = []): string {
    $cls = 'of-flow-tabs';
    if (!empty($opts['class'])) {
        $extraCls = trim((string)preg_replace('/[^a-z0-9 _-]/i', '', (string)$opts['class']));
        if ($extraCls !== '') $cls .= ' ' . $extraCls;
    }
    $attrs = ' class="' . htmlspecialchars($cls) . '"';
    if (!empty($opts['id'])) $attrs .= ' id="' . htmlspecialchars((string)$opts['id']) . '"';
    if (!empty($opts['provider'])) $attrs .= ' data-provider="' . htmlspecialchars((string)$opts['provider']) . '"';
    if (!empty($opts['style'])) $attrs .= ' style="' . htmlspecialchars((string)$opts['style']) . '"';
    $attrs .= ' aria-label="' . htmlspecialchars((string)($opts['aria'] ?? '页内导航')) . '"';

    $html = '<nav' . $attrs . '>';
    foreach ($items as $it) {
        $on = !empty($it['on']);
        $label = !empty($it['raw'])
            ? (string)$it['label']
            : htmlspecialchars((string)$it['label']);
        $html .= '<a class="of-flow-tab' . ($on ? ' on' : '') . '" href="' . htmlspecialchars((string)$it['href']) . '"'
               . ($on ? ' aria-current="page"' : '') . '>' . $label . '</a>';
    }
    if (!empty($opts['extra'])) $html .= (string)$opts['extra'];
    return $html . '</nav>';
}

/**
 * 生成「保留当前标签页」的链接。
 *
 * 子页被 SEO 中心 / 内容中心 / 二级 Tab 页 include 之后，原来的相对链接
 * href="?filter=x" 会解析到 hub 自身并丢掉 tab/sub 参数，于是点一下筛选
 * 就被弹回默认标签页。凡是子页里的「?参数」链接都应改用本函数。
 *
 *   <a href="<?= of_hub_url(['filter' => 'missing']) ?>">缺少 Alt</a>
 *
 * 未被嵌入时（独立访问子页）行为与原来的相对链接一致。
 */
function of_hub_url(array $params = []): string {
    $path = strtok((string)($_SERVER['REQUEST_URI'] ?? ''), '?');
    if ($path === '' || $path === false) $path = '';
    $keep = [];
    foreach (['tab', 'sub'] as $k) {
        if (isset($_GET[$k]) && $_GET[$k] !== '') $keep[$k] = (string)$_GET[$k];
    }
    $query = array_merge($keep, $params);
    return $path . ($query ? '?' . http_build_query($query) : '');
}

// ─── Pages ─────────────────────────────────────────
function default_page_content(string $page): array {
    $d = [
        'index' => [
            'hero_title' => '让网站，成为',
            'hero_title_highlight' => '自己的增长引擎',
            'hero_subtitle' => 'AI 重塑了搜索、内容与转化方式。当「做好一个网站」不再等于「获得增长」，被数据驱动的增长链路才是穿越周期的唯一变量。',
            'hero_chip' => '从建站时代 → AI 增长时代',
            'hero_trust_text' => '服务 1000+ 网站与品牌',
            'problem_title' => '网站还在，增长却先「失灵」了',
            'capability_title' => '三大核心能力，内容 → 增长 → 转化',
            'solutions_title' => '分层设计，覆盖增长的每一环',
            'cases_title' => '1000+ 网站的共同选择',
            'vision_title' => '推动 100 万网站成为自动增长型站点',
            'cta_title' => '先做一次网站增长诊断',
            'cta_phone' => '13800000000',
        ],
        'about' => [
            'founder_quote' => '增长不是运气，是一套可以被构建的系统',
            'mission' => '让网站的增长能力成为每个组织的基础设施',
        ],
        'capability' => [
            'banner_title' => '一套闭环能力，把「内容」变成「增长」',
            'content_title' => '内容引擎 + SEO/GEO',
        ],
        'courses' => [
            'banner_title' => '分层设计，覆盖增长的每一环',
        ],
    ];
    return $d[$page] ?? [];
}

function page_content(string $page): array {
    $saved = json_read(PAGES_DIR . '/' . $page . '.json');
    return array_merge(default_page_content($page), $saved);
}

function save_page_content(string $page, array $data): bool {
    $existing = json_read(PAGES_DIR . '/' . $page . '.json');
    $merged = array_merge($existing, $data);
    $ok = json_write(PAGES_DIR . '/' . $page . '.json', $merged);
    if ($ok) {
        try {
            require_once dirname(__DIR__) . '/lib/RevisionSystem.php';
            rev_record('page', $page, $existing ?: null, $merged);
        } catch (\Throwable $e) {}
    }
    return $ok;
}

// ─── Leads ─────────────────────────────────────────
function get_leads(): array {
    if (!file_exists(LEADS_CSV)) return [];
    $fp = fopen(LEADS_CSV, 'r');
    if (!$fp) return [];
    $headers = fgetcsv($fp, 0, ',', '"', '\\');
    if (!$headers) { fclose($fp); return []; }
    $rows = [];
    while ($row = fgetcsv($fp, 0, ',', '"', '\\')) {
        if (count($row) === count($headers)) $rows[] = array_combine($headers, $row);
    }
    fclose($fp);
    return array_reverse($rows);
}

// ─── Articles ──────────────────────────────────────
function get_articles(): array {
    $all = json_read(ARTICLES_DIR . '/index.json');
    // 定时发布：scheduled 且到 publish_at 自动转 published（惰性发布）
    $changed = false;
    $justPublished = [];
    foreach ($all as &$a) {
        if (($a['status'] ?? '') === 'scheduled' && !empty($a['publish_at']) && strtotime($a['publish_at']) <= time()) {
            $a['status'] = 'published';
            $a['published_at'] = $a['publish_at'];
            $justPublished[] = $a;
            $changed = true;
        }
    }
    unset($a);
    if ($changed) {
        json_write(ARTICLES_DIR . '/index.json', $all);
        // 定时文章到点上线 → 出站 webhook
        try {
            if (class_exists('WebhookSystem')) {
                foreach ($justPublished as $jp) \WebhookSystem::trigger('article.published', ['title' => $jp['title'] ?? '', 'slug' => $jp['slug'] ?? '']);
            }
        } catch (Exception $e) {}
    }
    usort($all, fn($a, $b) => strcmp($b['created_at'] ?? '', $a['created_at'] ?? ''));
    return $all;
}

// 轻量文章列表（供 academy/列表页用）：剥离 content 等重字段，缓存轻量结果（约726KB），避免每次解码7MB全文
function get_articles_list(): array {
    $file = ARTICLES_DIR . '/index.json';
    $key = 'articles_list:' . md5((string)@filemtime($file)) . ':' . @filesize($file);
    try {
        $fc = new FileCache();
        $cached = $fc->get($key);
        if (is_array($cached) && !empty($cached)) return $cached;
    } catch (\Throwable $e) {}

    $all = json_read($file);
    // 惰性发布（与 get_articles 一致）
    $changed = false;
    foreach ($all as &$a) {
        if (($a['status'] ?? '') === 'scheduled' && !empty($a['publish_at']) && strtotime($a['publish_at']) <= time()) {
            $a['status'] = 'published';
            $a['published_at'] = $a['publish_at'];
            $changed = true;
        }
    }
    unset($a);
    if ($changed) json_write($file, $all);

    // 剥离重字段，仅保留列表/看板/日历展示所需
    $keep = ['id', 'title', 'slug', 'excerpt', 'status', 'author', 'category', 'lang', 'tags', 'cover', 'publish_at', 'created_at', 'updated_at'];
    $light = [];
    foreach ($all as &$a) {
        $row = [];
        foreach ($keep as $k) if (isset($a[$k])) $row[$k] = $a[$k];
        $light[] = $row;
    }
    unset($a);
    usort($light, fn($a, $b) => strcmp($b['created_at'] ?? '', $a['created_at'] ?? ''));
    try {
        $fc = new FileCache();
        $fc->set($key, $light, 300);
    } catch (\Throwable $e) {}
    return $light;
}

function get_article(string $id): ?array {
    foreach (get_articles() as $a) {
        if ($a['id'] === $id) return $a;
    }
    return null;
}

function save_article(string $id, array $data): bool {
    $all = json_read(ARTICLES_DIR . '/index.json');
    $found = false;
    $before = null;      // 合并前的旧记录，用于判断是否「刚发布」
    $after  = null;
    foreach ($all as &$a) {
        if ($a['id'] === $id) {
            $before = $a;
            $a = array_merge($a, $data);
            $after = $a;
            $found = true;
            break;
        }
    }
    unset($a);
    if (!$found) {
        $data['id'] = $id;
        $all[] = $data;
        $after = $data;
    }
    // V5 工作空间独立配额：新建文章占用 articles 配额（超限直接拒绝，不落盘）
    $ofWsId = function_exists('workspace_current_id') ? workspace_current_id() : '';
    $ofQuotaConsumed = false;
    if (!$found && $ofWsId !== '' && function_exists('workspace_quota_consume')) {
        $ofQ = workspace_quota_consume(null, 'articles', 1);
        if (empty($ofQ['ok'])) return false;
        $ofQuotaConsumed = true;
    }
    $ok = json_write(ARTICLES_DIR . '/index.json', $all);
    if (!$ok) {
        if ($ofQuotaConsumed) workspace_quota_release(null, 'articles', 1);
        return false;
    }

    // ── 修订快照（P0-03）──
    // 挂在这里而不是各个页面：光文章就有 37 个写入点（后台 / MCP / 批量导入 / 定时任务 / API），
    // 逐个补必然漏。旁路执行，记版失败不影响保存本身。
    try {
        require_once dirname(__DIR__) . '/lib/RevisionSystem.php';
        rev_record('article', $id, $before, $after ?? $data);
    } catch (\Throwable $e) {}

    // ── 内容联动（旁路：失败不影响保存结果）──
    $wasPublished = ($before['status'] ?? '') === 'published';
    $isPublished  = ($after['status'] ?? '')  === 'published';
    $justPublished = $isPublished && !$wasPublished;

    if (class_exists('PluginSystem')) {
        PluginSystem::do_action('content_updated', 'article', $id, $after, $before);
        if ($justPublished) PluginSystem::do_action('content_published', 'article', $id, $after);
    }
    // 事件总线：此前只有 admin/article-edit.php 一条路径会触发，
    // 批量导入/API 写入都绕过了；下沉到这里后所有写入路径统一生效。
    if ($justPublished && function_exists('flow_content_published')) {
        try { flow_content_published($after); } catch (\Throwable $e) {}
    }
    // V5 公测漏斗：工作空间内首次发布真实（非 demo）文章 → first_output
    if ($justPublished && $ofWsId !== '' && empty($after['is_demo'])) {
        try {
            require_once dirname(__DIR__) . '/lib/LaunchTelemetry.php';
            launch_telemetry_track($ofWsId, 'first_output', [
                'source' => 'article',
                'article_id' => $id,
                'title' => (string)($after['title'] ?? ''),
            ]);
        } catch (\Throwable $e) {}
    }
    return true;
}

function delete_article(string $id): bool {
    $all = json_read(ARTICLES_DIR . '/index.json');
    $removed = null;
    foreach ($all as $a) { if (($a['id'] ?? '') === $id) { $removed = $a; break; } }
    $all = array_values(array_filter($all, fn($a) => $a['id'] !== $id));
    $ok = json_write(ARTICLES_DIR . '/index.json', $all);
    $ofWsId = function_exists('workspace_current_id') ? workspace_current_id() : '';
    if ($ok && $removed && $ofWsId !== '' && function_exists('workspace_quota_release')) {
        workspace_quota_release(null, 'articles', 1);
    }
    if ($ok && $removed && class_exists('PluginSystem')) {
        PluginSystem::do_action('content_deleted', 'article', $id, $removed);
    }
    return $ok;
}

function article_slug_exists(string $slug, ?string $excludeId = null): bool {
    foreach (get_articles() as $a) {
        if (($a['slug'] ?? '') === $slug && $a['id'] !== $excludeId) return true;
    }
    return false;
}

// ─── Categories (type-aware) ──────────────────────
function get_categories(string $type = 'article'): array {
    $all = json_read(DATA_DIR . '/categories.json');
    return $all[$type] ?? [];
}
function save_categories(string $type, array $data): bool {
    $all = json_read(DATA_DIR . '/categories.json');
    $all[$type] = $data;
    return json_write(DATA_DIR . '/categories.json', $all);
}
function get_tags(): array {
    return json_read(DATA_DIR . '/tags.json');
}
function save_tags(array $data): bool {
    return json_write(DATA_DIR . '/tags.json', $data);
}

// ─── UI ───────────────────────────────────────────
if (!defined('OF_ADMIN_UI_VER')) define('OF_ADMIN_UI_VER', '20270103a');   // 20270103a: admin-ui.js 增加统一拖拽外壳 OfDrag（内容日历 / MFlow 排期接入）

function admin_header(string $title): void {
security_headers();
?><!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<link rel="stylesheet" href="/assets/fonts/fonts.css">
<script>try{var t=localStorage.getItem('of_theme');if(t==='dark')document.documentElement.setAttribute('data-theme','dark');}catch(e){}</script>
<title><?=htmlspecialchars($title)?> | OpenFlow 运营台</title>
<style>
*,*::before,*::after{box-sizing:border-box;margin:0;padding:0}
:root{
  --bg:oklch(96.5% .016 85); --bg-soft:oklch(94% .02 85);
  --surface:oklch(100% 0 0 / .62); --surface-strong:oklch(100% 0 0 / .88);
  --fg:oklch(22% .02 70); --muted:oklch(46% .016 70); --faint:oklch(51% .014 75);
  --border:oklch(86% .014 80); --border-strong:oklch(76% .02 80);
  --hover:oklch(22% .02 70 / .055); --hover-strong:oklch(22% .02 70 / .11);
  --accent:oklch(52% .17 258); --accent-strong:oklch(46% .17 258); --accent-soft:oklch(52% .17 258/.12); --on-accent:oklch(100% 0 0);
  --ok:oklch(58% .17 152); --ok-soft:oklch(58% .17 152/.12);
  --warn:oklch(66% .15 75); --warn-soft:oklch(66% .15 75/.14);
  --danger:oklch(55% .2 25); --danger-soft:oklch(55% .2 25/.12);
  --glass:oklch(100% 0 0 / .5); --glass-bright:oklch(100% 0 0 / .68);
  --shadow:0 24px 60px -24px oklch(30% .04 80 / .3); --shadow-sm:0 10px 28px -14px oklch(30% .04 80 / .24);
  --r-lg:26px; --r-md:18px; --r-sm:12px;
  --chrome-h:56px; --sb-w:268px; /* 与 admin-ui.css 唯一来源一致（旧值 240 是从未生效的死声明） */
  /* 字阶：全后台只允许这 8 档，禁止再出现一次性 px 字号 */
  --fs-xs:10.5px;   /* mono 标签 / 表头 / 徽标 */
  --fs-sm:11.5px;   /* 辅助说明 */
  --fs-md:12.5px;   /* 次级正文 */
  --fs-lg:13.5px;   /* 正文 / 控件 */
  --fs-xl:15px;     /* 面板标题 */
  --fs-2xl:17px;    /* 卡片标题 / 对话框标题 */
  --fs-3xl:clamp(21px,2.2vw,26px); /* 页标题 */
  --fs-metric:30px; /* KPI 大数字 */
  --main-max:1360px;
  --grad:linear-gradient(135deg,oklch(52% .17 258),oklch(58% .16 285));
  --font-body: "Space Grotesk",-apple-system,BlinkMacSystemFont,"PingFang SC","HarmonyOS Sans SC","MiSans","Segoe UI",system-ui,sans-serif;
  --font-display: "Space Grotesk","PingFang SC","HarmonyOS Sans SC","MiSans","Segoe UI",system-ui,sans-serif;
  --ease-spring: cubic-bezier(.32,.72,0,1);
  --font-mono:ui-monospace,'SF Mono','JetBrains Mono',Menlo,monospace;
  --text-2:var(--muted); --text-3:var(--faint); --surface-2:var(--surface-strong);
  --text:var(--fg); --mono:var(--font-mono); --border-soft:oklch(90% .012 80); --border-2:var(--border-strong); --radius:var(--r-md); --radius-lg:var(--r-lg); --shadow-lg:var(--shadow); --surfaces:var(--surface); --ease-out:cubic-bezier(.22,1,.36,1);
  color-scheme:light;
}
[data-theme="dark"]{
  --bg:oklch(19% .014 70); --bg-soft:oklch(22.5% .014 72);
  --surface:oklch(27% .016 75 / .55); --surface-strong:oklch(30% .016 75 / .82);
  --fg:oklch(93% .008 85); --muted:oklch(72% .014 80); --faint:oklch(62% .012 80);
  --border:oklch(100% 0 0 / .1); --border-strong:oklch(100% 0 0 / .22);
  --hover:oklch(93% .008 85 / .07); --hover-strong:oklch(93% .008 85 / .13);
  --accent:oklch(74% .13 258); --accent-strong:oklch(80% .12 258); --accent-soft:oklch(74% .13 258/.15); --on-accent:oklch(16% .03 260);
  --ok:oklch(74% .15 152); --ok-soft:oklch(74% .15 152/.15);
  --warn:oklch(76% .13 75); --warn-soft:oklch(76% .13 75/.16);
  --danger:oklch(72% .16 25); --danger-soft:oklch(72% .16 25/.14);
  --glass:oklch(30% .014 75 / .5); --glass-bright:oklch(34% .014 75 / .64);
  --shadow:0 24px 60px -24px oklch(0% 0 0 / .55); --shadow-sm:0 10px 28px -14px oklch(0% 0 0 / .5);
  --grad:linear-gradient(135deg,oklch(74% .13 258),oklch(70% .14 285));
  --border-soft:oklch(100% 0 0 / .06);
  color-scheme:dark;
}
body{font-family:var(--font-body); color:var(--fg); background:var(--bg); -webkit-font-smoothing:antialiased; overflow-x:clip; line-height:1.5}
::selection{background:var(--accent-soft)}
:focus-visible{outline:2px solid var(--accent); outline-offset:2px; border-radius:8px}
button{font:inherit; color:inherit; background:none; border:0; cursor:pointer}
input,select,textarea{font:inherit; color:inherit}
h1,h2,h3,h4,p{margin:0}
svg{display:block}
::-webkit-scrollbar{width:10px;height:10px}
::-webkit-scrollbar-thumb{background:var(--border-strong); border-radius:99px; border:3px solid transparent; background-clip:padding-box}
::-webkit-scrollbar-track{background:transparent}

/* ── sidebar ── */
#sidebar{position:fixed; top:76px; left:14px; bottom:14px; width:var(--sb-w); z-index:50; display:flex; flex-direction:column;
  padding:12px 10px; border-radius:var(--r-lg); background:var(--glass); -webkit-backdrop-filter:blur(24px) saturate(170%); backdrop-filter:blur(24px) saturate(170%);
  border:1px solid var(--border); overflow:hidden; scrollbar-width:none; transition:width .35s ease, transform .35s ease}
.sb-foot{margin-top:auto; padding-top:8px; border-top:1px solid var(--border)}

/* ── cards / forms / tables ── */
.card{background:var(--surface); -webkit-backdrop-filter:blur(20px) saturate(160%); backdrop-filter:blur(20px) saturate(160%); border:1px solid var(--border); border-radius:var(--r-md); padding:22px; box-shadow:var(--shadow-sm); margin-bottom:18px}
.card h2{font-size:var(--fs-2xl); font-weight:800; margin-bottom:16px}
.fld{display:flex; flex-direction:column; gap:6px; margin-bottom:14px}
.fld label{font-size:var(--fs-md); font-weight:700; color:var(--muted)}
.fld label .hint{font-weight:400; color:var(--faint); font-size:var(--fs-sm)}
.inp{height:40px; padding:0 12px; border-radius:12px; border:1px solid var(--border); background:var(--surface-strong); color:var(--fg); font-size:var(--fs-lg); outline:none; transition:border-color .2s, box-shadow .2s; width:100%}
.inp:focus{border-color:var(--accent); box-shadow:0 0 0 3px var(--accent-soft)}
textarea.inp{height:auto; padding:10px 12px; resize:vertical; line-height:1.6}
select.inp{appearance:none; background-image:linear-gradient(45deg,transparent 50%,var(--muted) 50%),linear-gradient(135deg,var(--muted) 50%,transparent 50%); background-position:calc(100% - 18px) 17px,calc(100% - 13px) 17px; background-size:5px 5px; background-repeat:no-repeat; padding-right:34px}
.fld-row{display:grid; grid-template-columns:1fr 1fr; gap:14px}
@media(max-width:768px){.fld-row{grid-template-columns:1fr}}
.btn{display:inline-flex; align-items:center; justify-content:center; gap:7px; height:40px; padding:0 18px; border-radius:13px; font-size:var(--fs-lg); font-weight:700; border:1px solid transparent; cursor:pointer; text-decoration:none; transition:transform .2s ease, box-shadow .25s, background .2s; white-space:nowrap}
.btn.primary{background:var(--grad); color:var(--on-accent); box-shadow:0 10px 24px -10px oklch(68% .18 140/.5)}
.btn.primary:hover{transform:translateY(-1px)}
.btn.ghost{background:var(--surface-strong); border-color:var(--border); color:var(--fg)}
.btn.ghost:hover{background:var(--hover-strong); border-color:var(--border-strong)}
.btn.danger{background:var(--danger-soft); color:var(--danger)}
.btn.danger:hover{background:var(--danger)}
.btn.sm{height:34px; padding:0 12px; font-size:var(--fs-lg); border-radius:11px}
.btn.sm svg{width:14px;height:14px}
.btn:disabled{cursor:default; opacity:.5}
.msg{padding:12px 16px; border-radius:12px; font-size:var(--fs-lg); margin-bottom:14px}
.msg-success{background:var(--ok-soft); color:var(--ok)}
.msg-error{background:var(--danger-soft); color:var(--danger)}
.msg-info{background:var(--accent-soft); color:var(--accent)}
.pill{display:inline-flex; align-items:center; gap:6px; height:24px; padding:0 10px; border-radius:99px; font-size:var(--fs-md); font-weight:700}
.pill.ok{background:var(--ok-soft); color:var(--ok)}
.pill.err{background:var(--danger-soft); color:var(--danger)}
.pill.gray{background:var(--hover); color:var(--muted)}
table{width:100%; border-collapse:collapse; font-size:var(--fs-lg)}
table th{text-align:left; padding:10px 14px; font-family:var(--font-mono); font-size:var(--fs-xs); font-weight:600; letter-spacing:.07em; color:var(--faint); border-bottom:1px solid var(--border-strong)}
table td{padding:10px 14px; border-bottom:1px solid var(--border)}
table tr:hover td{background:var(--hover)}
.tabs{display:flex; gap:4px; margin-bottom:20px; border-bottom:1px solid var(--border); padding-bottom:0}
/* 文字 tab 与底线之间留出呼吸:line-height 撑高触区,底线压在 8px 呼吸带下 */
.tabs a{padding:14px 18px; line-height:1.2; font-size:var(--fs-lg); font-weight:600; color:var(--muted); text-decoration:none; border-bottom:2px solid transparent; margin-bottom:-1px; transition:all .15s}
/* live 等页把 .tabs 当按钮组用(内联 flex 覆盖),去掉继承的底线避免「tab 贴线」 */
.tabs[style*="display:flex"] a{border-bottom:1px solid transparent}
.tabs[style*="display:flex"]{border-bottom:none; align-items:center; padding-bottom:2px}
.tabs a:hover{color:var(--fg)}
.tabs a.active{color:var(--accent); border-bottom-color:var(--accent)}
.stats{display:grid; grid-template-columns:repeat(auto-fit,minmax(180px,1fr)); gap:14px; margin-bottom:20px}
.stat-card{background:var(--surface); border:1px solid var(--border); border-radius:var(--r-md); padding:18px; box-shadow:var(--shadow-sm)}
.stat-card .num{font-size:var(--fs-metric); font-weight:800; font-family:var(--font-mono)}
.stat-card .num{background:var(--grad); -webkit-background-clip:text; background-clip:text; -webkit-text-fill-color:transparent}
.stat-card .label{font-size:var(--fs-md); color:var(--muted); margin-top:4px}
.tag .rem{cursor:pointer; color:var(--faint); font-size:var(--fs-xl); line-height:1}
.tag .rem:hover{color:var(--danger)}
code{font-family:var(--font-mono); font-size:var(--fs-md); background:var(--hover); padding:2px 6px; border-radius:5px}
.pagination{display:flex; gap:6px; align-items:center; padding:12px 0; flex-wrap:wrap}
.pagination a,.pagination span{padding:6px 13px; border-radius:10px; font-size:var(--fs-lg); text-decoration:none; color:var(--muted); border:1px solid var(--border); transition:all .15s}
.pagination a:hover{border-color:var(--accent); color:var(--fg)}
.pagination .active{background:var(--accent); border-color:var(--accent); color:var(--on-accent); font-weight:700}
.pagination .disabled{opacity:.4; pointer-events:none}
.pagination .info{font-size:var(--fs-md); color:var(--faint); border:none; padding:6px 0}
.ml-auto{margin-left:auto}.flex{display:flex}.items-center{align-items:center}.gap-2{gap:8px}.gap-3{gap:12px}.gap-4{gap:16px}.mb-4{margin-bottom:16px}.mt-4{margin-top:16px}.mt-6{margin-top:24px}.text-sm{font-size:var(--fs-md)}.text-xs{font-size:var(--fs-sm,12px)}.text-muted{color:var(--muted)}.surface-2{background:var(--surface-2,var(--hover))}

/* ── login page ── */
.login-page{display:flex; align-items:center; justify-content:center; min-height:100vh; background:var(--bg)}
.login-box{background:var(--surface); border:1px solid var(--border); border-radius:var(--r-lg); padding:44px; width:420px; max-width:90vw; box-shadow:var(--shadow); text-align:center}
.login-box h1{font-size:var(--fs-3xl); font-weight:800; margin-bottom:6px; letter-spacing:-.02em}
.login-box .sub{color:var(--muted); font-size:var(--fs-lg); margin-bottom:28px}
.login-box .fld{text-align:left}

/* ── mobile ── */
@media(max-width:840px){
  #sidebar{transform:translateX(-110%); transition:transform .35s ease}
  #sidebar.open{transform:translateX(0)}
  .stats{grid-template-columns:1fr 1fr}
}

/* ═══ 顶栏（浏览器外壳契约 · 对齐设计稿） ═══ */
#chrome{position:sticky;top:0;z-index:70;height:var(--chrome-h);display:flex;align-items:center;padding:0 14px;border-bottom:1px solid var(--border);background:color-mix(in oklab,var(--bg) 78%,transparent);backdrop-filter:blur(20px) saturate(170%)}
#chrome .bar{display:grid;grid-template-columns:1fr auto 1fr;align-items:center;gap:12px;width:100%}
#chrome .bar-start{display:flex;align-items:center;gap:12px;justify-self:start;min-width:0}
#chrome .bar-center{justify-self:center;min-width:0;width:min(500px,100%)}
#chrome .bar-end{display:flex;align-items:center;gap:8px;justify-self:end;position:relative}
#chrome .lights{display:flex;gap:8px;flex:0 0 auto}
/* ── 顶栏 TIPS 主导航(四力+Studio):与侧栏区切换联动 ── */
.main-tabs{display:flex;gap:2px;margin-left:14px}
.main-tab{position:relative;padding:7px 13px;border-radius:9px;font-size:var(--fs-lg);font-weight:600;color:var(--muted);text-decoration:none;transition:background .15s,color .15s;white-space:nowrap}
.main-tab:hover{background:var(--hover);color:var(--fg)}
.main-tab.on{background:var(--accent-soft);color:var(--accent-strong)}
@media (max-width:1180px){.main-tab{padding:7px 9px}}
@media (max-width:1024px){.main-tabs{display:none}}   /* 窄屏收进侧栏区切换,避免顶栏溢出 */
/* ── 齿轮悬停系统面板 ── */
.gear-wrap{position:relative}
.gear-menu{display:none;position:absolute;right:0;top:calc(100% + 8px);width:340px;max-height:min(520px,70vh);overflow:auto;background:var(--surface-strong);border:1px solid var(--border);border-radius:16px;box-shadow:var(--shadow);padding:12px;z-index:9980}
.gear-wrap:hover .gear-menu,.gear-wrap:focus-within .gear-menu{display:block}
.gear-menu .g-h{font-size:var(--fs-xs);color:var(--faint);font-weight:700;margin:10px 0 4px;letter-spacing:.06em}
.gear-menu .g-h:first-child{margin-top:0}
.gear-menu .g-grid{display:grid;grid-template-columns:1fr 1fr;gap:2px}
.gear-menu a{display:block;padding:7px 10px;border-radius:8px;font-size:var(--fs-md);color:var(--fg);text-decoration:none}
.gear-menu a:hover{background:var(--hover)}
#chrome .light{width:12px;height:12px;border-radius:50%;box-shadow:inset 0 0 2px oklch(0% 0 0/.18)}
#chrome .light-r{background:oklch(64% .19 28)} #chrome .light-y{background:oklch(82% .15 82)} #chrome .light-g{background:oklch(68% .15 150)}
#chrome .brand{font-family:var(--font-display);font-size:var(--fs-xl);font-weight:600;display:flex;align-items:baseline;gap:8px;white-space:nowrap}
#chrome .brand .bn-sub{font-size:var(--fs-md);color:var(--faint);font-weight:500}
#chrome .searchbox{display:flex;align-items:center;gap:10px;width:100%;height:40px;padding:0 10px 0 14px;border-radius:12px;border:1px solid var(--border);background:var(--glass);font-size:var(--fs-lg);color:var(--faint);cursor:pointer;transition:border-color .2s,background .2s,color .2s;text-align:left}
#chrome .searchbox:hover{border-color:var(--border-strong);color:var(--muted)}
#chrome .searchbox svg{width:15px;height:15px;flex:0 0 auto}
#chrome .searchbox kbd{font-family:var(--font-mono);font-size:var(--fs-xs);color:var(--faint);border:1px solid var(--border);border-radius:6px;padding:2px 6px;background:var(--surface);margin-left:auto}
#chrome .who{display:flex;align-items:center;gap:9px;padding:4px 8px 4px 4px;border-radius:999px;border:1px solid transparent;transition:border-color .2s,background .2s;white-space:nowrap}
#chrome .who:hover{border-color:var(--border);background:var(--glass)}
#chrome .who .ava{width:30px;height:30px;border-radius:50%;background:linear-gradient(135deg,var(--accent),var(--accent-strong));color:var(--on-accent);display:grid;place-items:center;font-size:var(--fs-md);font-weight:600;flex:0 0 auto}
#chrome .who em{font-style:normal;font-size:var(--fs-sm);color:var(--faint)}
#chrome .cbtn{width:36px;height:36px;border-radius:10px;display:grid;place-items:center;color:var(--muted);transition:background .2s,color .2s;position:relative}
#chrome .cbtn:hover{background:var(--hover);color:var(--fg)}
#chrome .cbtn svg{width:17px;height:17px}
#chrome .cbtn .dot{position:absolute;top:8px;right:8px;width:7px;height:7px;border-radius:50%;background:var(--danger);border:2px solid var(--bg)}
#chrome .notif-dropdown{position:absolute;right:0;top:44px;z-index:999;width:380px;max-width:calc(100vw - 32px);background:var(--surface-strong);-webkit-backdrop-filter:blur(30px) saturate(170%);backdrop-filter:blur(30px) saturate(170%);border:1px solid var(--border);border-radius:18px;box-shadow:var(--shadow);display:none;max-height:480px;overflow-y:auto;padding:6px}
#chrome .notif-dropdown.show{display:block}
@media(max-width:840px){#chrome .bar-center{display:none}#chrome .light{width:10px;height:10px}#chrome .who em{display:none}}

/* ═══ 通用组件（对齐设计稿 openflow-admin.html） ═══ */
.kpi-grid{display:grid;grid-template-columns:repeat(4,1fr);gap:16px;margin-bottom:16px}
.kpi{background:var(--surface);border:1px solid var(--border);border-radius:var(--r-md);padding:20px 22px;backdrop-filter:blur(10px);transition:border-color .2s,box-shadow .2s}
.kpi:hover{border-color:var(--border-strong);box-shadow:var(--shadow-sm)}
.kpi .k-label{font-family:var(--font-mono);font-size:var(--fs-xs);letter-spacing:.08em;text-transform:uppercase;color:var(--faint)}
.kpi .k-val{font-family:var(--font-display);font-size:var(--fs-metric);font-weight:650;letter-spacing:-.02em;margin:8px 0 2px;color:var(--fg)}
.kpi .k-val em{font-style:normal;font-size:var(--fs-xl);color:var(--muted);font-weight:500;margin-left:3px}
.kpi .k-sub{font-size:var(--fs-md);color:var(--muted)}
.panels{display:grid;grid-template-columns:1.15fr .85fr;gap:16px;margin-bottom:16px}
.panels.p2{grid-template-columns:1fr 1fr}
.panel{background:var(--surface);border:1px solid var(--border);border-radius:var(--r-md);backdrop-filter:blur(10px);overflow:hidden}
.p-head{display:flex;align-items:center;justify-content:space-between;gap:12px;padding:15px 20px;border-bottom:1px solid var(--border-soft)}
.p-head h3{font-size:var(--fs-xl);font-weight:600}
.p-head .p-sub{font-size:var(--fs-md);color:var(--faint)}
.p-body{padding:18px 20px}
.eng{display:flex;gap:16px;align-items:flex-start}
.eng .eng-ic{width:46px;height:46px;border-radius:14px;background:var(--accent-soft);color:var(--accent);display:grid;place-items:center;flex:0 0 auto}
.eng .eng-ic svg{width:22px;height:22px}
.eng h4{font-size:var(--fs-xl);display:flex;align-items:center;gap:9px}
.eng .eng-d{font-size:var(--fs-md);color:var(--muted);margin:5px 0 0}
.param-grid{display:grid;grid-template-columns:repeat(5,1fr);gap:8px;margin-top:16px}
.param{background:var(--bg-soft);border:1px solid var(--border-soft);border-radius:12px;padding:11px 12px}
.param .p-v{font-family:var(--font-mono);font-size:19px;font-weight:600;color:var(--fg)}
.param .p-l{font-size:var(--fs-sm);color:var(--faint);margin-top:2px}
.todo-row{display:flex;align-items:center;gap:12px;padding:13px 0;border-bottom:1px solid var(--border-soft);cursor:pointer;border-radius:10px;transition:background .15s;text-decoration:none;color:inherit}
.todo-row:last-child{border-bottom:none}
.todo-row:hover{background:var(--hover)}
.todo-row .t-ic{width:34px;height:34px;border-radius:10px;display:grid;place-items:center;flex:0 0 auto;background:var(--hover);color:var(--muted)}
.todo-row .t-ic svg{width:16px;height:16px}
.todo-row .t-b{flex:1;min-width:0}
.todo-row .t-t{font-size:var(--fs-lg);font-weight:500}
.todo-row .t-d{font-size:var(--fs-md);color:var(--faint);margin-top:1px}
.tl{position:relative;padding-left:22px}
.tl::before{content:"";position:absolute;left:5px;top:6px;bottom:6px;width:1px;background:var(--border)}
.tl-item{position:relative;padding:0 0 16px}
.tl-item:last-child{padding-bottom:0}
.tl-item::before{content:"";position:absolute;left:-21px;top:5px;width:9px;height:9px;border-radius:50%;background:var(--surface);border:2px solid var(--border-strong)}
.tl-item.ok::before{border-color:var(--ok)}
.tl-item.accent::before{border-color:var(--accent)}
.tl-item.warn::before{border-color:var(--warn)}
.tl-item .t-time{font-family:var(--font-mono);font-size:var(--fs-xs);color:var(--faint)}
.tl-item .t-title{font-size:var(--fs-lg);font-weight:500;margin:2px 0}
.tl-item .t-desc{font-size:var(--fs-md);color:var(--muted)}
.chips{display:flex;flex-wrap:wrap;gap:8px}
.chip{display:inline-flex;align-items:center;gap:6px;padding:4px 11px;border-radius:999px;background:var(--accent-soft);color:var(--accent);font-size:var(--fs-md);font-weight:500}
.chip .c{font-family:var(--font-mono);font-size:var(--fs-xs);opacity:.75}
.bar-row{display:grid;grid-template-columns:96px 1fr 40px;align-items:center;gap:10px;font-size:var(--fs-md);color:var(--muted);margin-top:9px}
.bar-row .b-track{height:8px;border-radius:99px;background:var(--hover);overflow:hidden}
.bar-row .b-fill{height:100%;border-radius:99px;background:var(--accent);transition:width .5s var(--ease-out)}
.bar-row .b-fill.ok{background:var(--ok)}
.bar-row .b-num{font-family:var(--font-mono);text-align:right;color:var(--faint)}
.st{display:inline-flex;align-items:center;gap:6px;padding:3px 10px;border-radius:999px;font-size:var(--fs-md);font-weight:500;white-space:nowrap}
.st::before{content:"";width:6px;height:6px;border-radius:50%;background:currentColor}
.st-ok{color:var(--ok);background:var(--ok-soft)}
.st-warn{color:var(--warn);background:var(--warn-soft)}
.st-danger{color:var(--danger);background:var(--danger-soft)}
.st-faint{color:var(--faint);background:var(--hover)}
.st-accent{color:var(--accent);background:var(--accent-soft)}
.v-head{display:flex;align-items:flex-end;justify-content:space-between;gap:20px;flex-wrap:wrap;margin-bottom:22px}
.v-head h1{font-size:clamp(21px,2.2vw,26px);font-weight:650;font-family:var(--font-display)}
.v-head .v-sub{font-size:var(--fs-lg);color:var(--muted);margin-top:5px;max-width:56ch}
.v-actions{display:flex;gap:10px;align-items:center;flex-wrap:wrap}
.empty{padding:44px 20px;text-align:center;color:var(--faint);font-size:var(--fs-lg)}
@media(max-width:1100px){.kpi-grid{grid-template-columns:repeat(2,1fr)}.panels,.panels.p2{grid-template-columns:1fr}.param-grid{grid-template-columns:repeat(3,1fr)}}

/* ═══ 表格 / 筛选 / 功能页头部组件（对齐设计稿） ═══ */
.ftabs{display:flex;gap:4px;flex-wrap:wrap}
.ftab{display:inline-flex;align-items:center;gap:7px;min-height:40px;padding:0 14px;border-radius:10px;font-size:var(--fs-lg);color:var(--muted);border:1px solid transparent;transition:background .2s,color .2s,border-color .2s;cursor:pointer;background:none;font-family:inherit}
.ftab:hover{background:var(--glass);color:var(--fg)}
.ftab.on{background:var(--surface-strong);color:var(--fg);border-color:var(--border);box-shadow:var(--shadow-sm)}
.ftab .n{font-family:var(--font-mono);font-size:var(--fs-xs);color:var(--faint)}
.ftab.on .n{color:var(--accent)}
.toolbar{display:flex;align-items:center;gap:12px;flex-wrap:wrap;margin:16px 0 14px}
.tbar-search{display:flex;align-items:center;gap:8px;height:40px;padding:0 13px;border-radius:10px;border:1px solid var(--border);background:var(--glass);min-width:210px;flex:1;max-width:320px;transition:border-color .2s}
.tbar-search:focus-within{border-color:var(--accent)}
.tbar-search input{flex:1;background:none;border:none;outline:none;color:var(--fg);font-size:var(--fs-lg);font-family:inherit}
.tbar-search input::placeholder{color:var(--faint)}
.tbar-search svg{width:15px;height:15px;color:var(--faint)}
.tbar-meta{font-family:var(--font-mono);font-size:var(--fs-md);color:var(--faint);margin-left:auto;white-space:nowrap}
.tbl-wrap{border:1px solid var(--border);border-radius:var(--r-md);background:var(--surface);backdrop-filter:blur(10px);overflow:hidden}
.tbl{width:100%;border-collapse:collapse;font-size:var(--fs-lg)}
.tbl th{font-family:var(--font-mono);font-size:var(--fs-xs);letter-spacing:.07em;text-transform:uppercase;color:var(--faint);font-weight:600;text-align:left;padding:12px 16px;border-bottom:1px solid var(--border);white-space:nowrap;background:color-mix(in oklab,var(--bg) 45%,transparent)}
.tbl td{padding:13px 16px;border-bottom:1px solid var(--border-soft);vertical-align:middle}
.tbl tbody tr{transition:background .15s}
.tbl tbody tr:hover{background:var(--hover)}
.tbl tbody tr:last-child td{border-bottom:none}
.tbl .num{font-family:var(--font-mono);font-variant-numeric:tabular-nums}
.tbl .r{text-align:right}
.tbl .t-main{font-weight:500;color:var(--fg)}
.tbl .t-sub{font-size:var(--fs-md);color:var(--faint);margin-top:2px}
.batch{position:sticky;bottom:14px;margin:12px auto 0;display:flex;align-items:center;gap:10px;width:fit-content;max-width:100%;padding:7px 10px 7px 18px;border-radius:999px;background:var(--surface-strong);border:1px solid var(--border-strong);box-shadow:var(--shadow);backdrop-filter:blur(14px);font-size:var(--fs-lg)}
.f-crumb{display:flex;align-items:center;gap:8px;font-size:var(--fs-md);color:var(--faint);margin-bottom:14px;flex-wrap:wrap}
.f-crumb b{font-weight:600;color:var(--muted)}
.f-hero{display:flex;gap:18px;align-items:flex-start;background:var(--surface);border:1px solid var(--border);border-radius:var(--r-lg);padding:24px 26px;backdrop-filter:blur(10px);margin-bottom:18px}
.f-hero .f-ic{width:50px;height:50px;border-radius:15px;background:var(--accent-soft);color:var(--accent);display:grid;place-items:center;flex:0 0 auto}
.f-hero .f-ic svg{width:23px;height:23px}
.f-hero h2{font-size:var(--fs-3xl);font-weight:650}
.f-hero .f-desc{font-size:var(--fs-lg);color:var(--muted);margin-top:6px;max-width:62ch}
.f-meta{display:flex;gap:8px;flex-wrap:wrap;margin-top:12px}
.f-chip{display:inline-flex;align-items:center;gap:6px;padding:3px 10px;border-radius:999px;border:1px solid var(--border);font-family:var(--font-mono);font-size:var(--fs-xs);color:var(--faint);white-space:nowrap}
.f-chip b{color:var(--muted);font-weight:600}
.f-kpis{display:grid;grid-template-columns:repeat(3,1fr);gap:16px;margin-bottom:18px}
.f-grid{display:grid;grid-template-columns:1.35fr .65fr;gap:16px;margin-bottom:18px}
.f-feats{display:grid;grid-template-columns:repeat(auto-fill,minmax(220px,1fr));gap:10px}
.f-feat{display:flex;align-items:center;gap:10px;padding:12px 14px;border:1px solid var(--border);border-radius:12px;background:var(--surface);font-size:var(--fs-lg);color:var(--muted);cursor:pointer;transition:border-color .2s,background .2s,color .2s;text-align:left;text-decoration:none;font-family:inherit}
.f-feat:hover{border-color:var(--accent);color:var(--fg);background:var(--surface-strong)}
.f-feat .f-dot{width:6px;height:6px;border-radius:50%;background:var(--border-strong);flex:0 0 auto}
.f-feat:hover .f-dot{background:var(--accent)}
.tag{display:inline-flex;align-items:center;padding:2px 9px;border-radius:999px;border:1px solid var(--border);color:var(--muted);font-size:var(--fs-sm);white-space:nowrap}

/* ═══ 旧版 class 兼容层（映射到新设计系统，保证 admin 页面不崩） ═══ */
.admin-layout{display:flex; min-height:100vh}
/* 顶距 20px：chrome 是 sticky 在文档流里（高 56），内容顶线 = 56+20 = 76，与侧栏顶线对齐；
   旧值 96px 是 fixed 顶栏时代的遗留，会让内容比侧栏矮一截。
   左距：宽屏时在「侧栏右侧的可用区域」里居中，不再左贴边右留白。 */
.main{flex:1; padding:20px 24px 56px; min-width:0; max-width:var(--main-max); position:relative; z-index:10;
  margin-left:calc(var(--sb-w) + 20px + max(0px,(100vw - var(--sb-w) - 32px - var(--main-max))/2)); margin-right:12px}
.main h1{font-size:var(--fs-3xl); font-weight:800; letter-spacing:-.02em; margin-bottom:6px}
.main p.sub{color:var(--muted); font-size:var(--fs-lg); margin-bottom:22px; max-width:560px; line-height:1.6}
.main p.sub.of-page-head-tagline{margin:4px 0 0; max-width:68ch; font-size:var(--fs-md)}
.field{margin-bottom:16px}
.field label{display:block; font-size:var(--fs-lg); font-weight:600; margin-bottom:6px; color:var(--fg)}
.field label .hint{font-weight:400; color:var(--faint); font-size:var(--fs-md)}
.field input,.field textarea,.field select{width:100%; padding:10px 14px; border:1.5px solid var(--border); border-radius:12px; font-size:var(--fs-lg); font-family:inherit; color:var(--fg); background:var(--surface-strong); outline:none; transition:border-color .2s}
.field input:focus,.field textarea:focus,.field select:focus{border-color:var(--accent); box-shadow:0 0 0 3px var(--accent-soft)}
.field textarea{min-height:80px; resize:vertical}
.field-row{display:grid; grid-template-columns:1fr 1fr; gap:16px}
@media(max-width:768px){.field-row{grid-template-columns:1fr}}
.btn-primary{background:var(--grad); color:var(--on-accent); border:1px solid transparent}
.btn-primary:hover{transform:translateY(-1px)}
.btn-p{background:var(--accent);color:var(--on-accent)}
.btn-p:hover{background:var(--accent-strong)}
.btn-s{background:transparent;color:var(--fg);border:1px solid var(--border)}
.btn-s:hover{border-color:var(--border-strong);background:var(--hover)}
.btn-ghost{background:var(--surface-strong); border:1px solid var(--border); color:var(--fg)}
.btn-ghost:hover{background:var(--hover-strong); border-color:var(--border-strong)}
.btn-danger{background:var(--danger-soft); color:var(--danger)}
.btn-sm{padding:6px 14px; font-size:var(--fs-lg); height:34px}
.btn-xs{padding:4px 10px; font-size:var(--fs-md); height:28px}
.badge{display:inline-flex; padding:3px 10px; border-radius:99px; font-size:var(--fs-md); font-weight:600}
.badge-green{background:var(--ok-soft); color:var(--ok)}
.badge-yellow{background:var(--warn-soft); color:var(--warn)}
.badge-gray{background:var(--hover); color:var(--muted)}
.badge-red,.badge-danger{background:var(--danger-soft,color-mix(in oklab,var(--danger) 14%,transparent)); color:var(--danger)}
.badge-blue,.badge-accent{background:var(--accent-soft); color:var(--accent)}
.text-muted{color:var(--muted)}
.lbl{font-size:var(--fs-md); font-weight:700; color:var(--muted); display:block; margin-bottom:6px}
.dot{width:6px;height:6px; border-radius:50%; flex:0 0 auto}

/* 通知中心 */
.notification-bell{position:relative; cursor:pointer; padding:6px; border-radius:10px; transition:background .15s}
.notification-bell:hover{background:var(--hover)}
.notification-bell .badge-dot{position:absolute; top:2px; right:2px; width:8px; height:8px; border-radius:50%; background:var(--danger); animation:pulse-notif 2s infinite}
@keyframes pulse-notif{0%,100%{opacity:1}50%{opacity:.4}}
.notif-dropdown{position:fixed; left:16px; bottom:70px; z-index:999; width:380px; max-width:calc(100vw - 32px); background:var(--surface-strong); -webkit-backdrop-filter:blur(30px) saturate(170%); backdrop-filter:blur(30px) saturate(170%); border:1px solid var(--border); border-radius:18px; box-shadow:var(--shadow); display:none; max-height:480px; overflow-y:auto; padding:6px}
.notif-dropdown.show{display:block}
.notif-item{padding:12px 14px; border-radius:12px; border-bottom:1px solid var(--border); transition:background .1s; cursor:pointer}
.notif-item:hover{background:var(--hover)}
.notif-item .title{font-weight:600; font-size:var(--fs-lg); color:var(--fg); margin-left:6px}
.notif-item .msg{font-size:var(--fs-lg); color:var(--muted); margin-top:3px}
.notif-item .time{font-size:var(--fs-sm); color:var(--faint); margin-top:4px; font-variant-numeric:tabular-nums}
.notif-item .tag{display:inline-block; padding:2px 8px; border-radius:99px; font-size:var(--fs-xs); font-weight:700; vertical-align:1px}
.notif-item .tag.lead{background:var(--accent-soft); color:var(--accent)}
.notif-item .tag.submission{background:var(--warn-soft); color:var(--warn)}
.notif-item .tag.system{background:var(--accent-soft); color:var(--accent)}
.notif-item .tag.article{background:var(--ok-soft); color:var(--ok)}
.notif-item .tag.crm{background:var(--accent-soft); color:var(--accent)}
.notif-item .tag.consult{background:var(--ok-soft); color:var(--ok)}
.notif-item .tag.review{background:var(--warn-soft); color:var(--warn)}
.sub{color:var(--muted); font-size:var(--fs-lg)}
@media(max-width:840px){
  .main{margin:0 14px; padding-top:20px}
  .admin-layout{flex-direction:column}
  .sidebar{transform:translateX(-110%); transition:transform .35s ease}
  .sidebar.open{transform:translateX(0)}
}
 </style>
 <link rel="stylesheet" href="/assets/admin-ui.css?v=<?= OF_ADMIN_UI_VER ?>">
 <link rel="stylesheet" href="/assets/admin-ai-kit.css?v=<?= OF_ADMIN_UI_VER ?>">
<?php
$unreadCount = function_exists('get_unread_count') ? get_unread_count() : 0;
$role = $_SESSION['admin_role'] ?? '';
$name = $_SESSION['admin_name'] ?? '';
$roleLabels = ['admin' => '超管', 'marketing' => '市场', 'sales' => '销售'];
$roleLabel = $roleLabels[$role] ?? $role;
?>
  <link rel="manifest" href="/assets/pwa/manifest.webmanifest">
  <meta name="theme-color" content="#1e1e1e">
  <meta name="mobile-web-app-capable" content="yes">
  <meta name="apple-mobile-web-app-capable" content="yes">
  <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
  <meta name="apple-mobile-web-app-title" content="OpenFlow">
  <meta name="application-name" content="OpenFlow Studio">
  <link rel="apple-touch-icon" href="/assets/pwa/icon-192.png">
  <link rel="icon" type="image/png" href="/assets/pwa/icon-192.png">
  <script>
  // PWA Service Worker 注册（支持 mac/win/linux/iPad/安卓pad/鸿蒙 桌面安装）
  if ('serviceWorker' in navigator && location.protocol === 'https:') {
    window.addEventListener('load', function() {
      navigator.serviceWorker.register('/assets/pwa/sw.js').catch(function(){});
    });
  }
  </script>
  </head>
  <body>
<header id="chrome" data-od-id="chrome">
  <div class="bar">
    <div class="bar-start">
      <span class="lights" aria-hidden="true"><i class="light light-r"></i><i class="light light-y"></i><i class="light light-g"></i></span>
      <button class="cbtn" onclick="fcToggleSidebar()" aria-label="切换侧栏" title="切换侧栏（full / rail / closed）"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="3" width="18" height="18" rx="2"/><path d="M9 3v18"/></svg></button>
      <span class="brand" style="align-items:center"><img src="/favicon.svg" alt="" width="24" height="24" style="border-radius:6px;margin-right:2px">OpenFlow<span class="bn-sub">运营台</span></span>
      <nav class="main-tabs" aria-label="Studio 与 TIPS 主导航" style="display:flex;gap:2px;margin-left:14px">
        <?php
        // Studio 作为默认首置入口（超级驾驶舱 + 编排中枢），排在 TIPS 四力之前；每项直达真实工作台
        $__tabs = [
            ['studio',      'Studio', '/studio'],
            ['touch',       '触达',   '/content-hub'],
            ['insight',     '洞察',   '/insights'],
            ['personalize', '个性化', '/automation'],
            ['sales',       '销售',   '/ecoflow'],
        ];
        // D4：顶栏主导航与侧栏显隐复用同一组工作台权限键
        $__tabAllowed = [
            'studio'      => admin_workspace_can('studio'),
            'touch'       => admin_workspace_can('content-hub') || has_any_perm(['landing', 'conversion', 'pages']),
            'insight'     => admin_workspace_can('insights'),
            'personalize' => admin_workspace_can('automation'),
            'sales'       => admin_workspace_can('ecoflow'),
        ];
        $__curArea = (string)($_GET['area'] ?? '');
        foreach ($__tabs as [$tid, $tlabel, $thref]):
            if (empty($__tabAllowed[$tid])) continue;
            if ($tid === 'touch' && !admin_workspace_can('content-hub')) $thref = '/landing-pages';
            $tlabel = __a($tlabel);
        ?>
        <a href="<?=htmlspecialchars($thref)?>" class="main-tab<?=$__curArea === $tid ? ' on' : ''?>" data-area-tab="<?=htmlspecialchars($tid)?>" onclick="return fcGotoArea('<?=htmlspecialchars($tid)?>', '<?=htmlspecialchars($thref)?>')" title="<?=htmlspecialchars($tlabel)?>"><?=htmlspecialchars($tlabel)?></a>
        <?php endforeach; ?>
      </nav>
    </div>
    <div class="bar-center">
      <button class="searchbox" onclick="fcFocusSearch()" aria-label="全局搜索（⌘K）"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="8"/><path d="m21 21-4.35-4.35"/></svg><span>搜索模块、内容、订单、线索…</span><kbd>⌘K</kbd></button>
    </div>
    <div class="bar-end">
      <?php if (is_logged_in() && has_perm('settings')):
      require_once dirname(__DIR__) . '/lib/ProjectProfiles.php';
      $__ppList = project_profile_list();
      $__ppCur  = project_profile_active_id();
      $__ppBack = rawurlencode(of_safe_redirect((string)($_SERVER['REQUEST_URI'] ?? '/workspace')) ?: '/workspace');
      ?>
      <select onchange="if(this.value==='__manage__'){location.href='/project-profiles'}else{location.href='/project-profiles?switch='+encodeURIComponent(this.value)+'&back=<?=htmlspecialchars($__ppBack,ENT_QUOTES)?>'}" aria-label="切换项目档案" title="切换活动项目档案（完全隔离配置与内容队列）" style="padding:6px 9px;border:1px solid color-mix(in oklch,var(--accent) 40%,var(--border));border-radius:9px;background:var(--accent-soft);color:var(--fg);font-size:12.5px;font-weight:650;cursor:pointer;max-width:165px">
        <?php foreach ($__ppList as $__pp): ?>
        <option value="<?=htmlspecialchars((string)$__pp['id'])?>"<?=$__pp['id']===$__ppCur?' selected':''?>>📁 <?=htmlspecialchars((string)$__pp['name'])?></option>
        <?php endforeach; ?>
        <option value="__manage__">⚙ 管理项目档案…</option>
      </select>
      <?php endif; ?>
      <?php if (has_perm('tasks')): ?>
      <a href="/teams" class="cbtn teams-entry" aria-label="Teams+" title="Teams+ · 团队协作（项目 / 任务 / 多维表格）"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" style="width:16px;height:16px"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg><span>Teams+</span></a>
      <?php endif; ?>
      <?php if (has_perm('settings')): ?>
      <button type="button" class="cbtn teams-entry" onclick="window.ofOpenAgentConnect&&window.ofOpenAgentConnect()" aria-label="连接本地 Agent (MCP)" title="V2 · 一键签发 Scoped Token，连接 Claude Code / Cursor / Codex / Antigravity 本地强 Agent">🔌 <span>连接 Agent</span></button>
      <?php endif; ?>
      <select onchange="document.cookie='of_lang_admin='+encodeURIComponent(this.value)+';path=/;max-age=31536000';location.reload()" aria-label="界面语言" title="界面语言" style="padding:6px 9px;border:1px solid var(--border);border-radius:9px;background:var(--surface);color:var(--fg);font-size:12.5px;cursor:pointer">
        <?php foreach ([['zh-CN','简体'],['zh-TW','繁體'],['en','EN'],['ja','日本語']] as $__al): ?>
        <option value="<?=htmlspecialchars($__al[0])?>"<?=of_admin_locale()===$__al[0]?' selected':''?>><?=htmlspecialchars($__al[1])?></option>
        <?php endforeach; ?>
      </select>
      <div style="position:relative">
        <button class="cbtn" onclick="fcQuickCreate(event)" aria-label="快速新建" title="快速新建" style="font-size:17px;font-weight:700">＋</button>
        <div id="fcQuickMenu" style="display:none;position:absolute;right:0;top:calc(100% + 8px);min-width:200px;background:var(--surface-strong);border:1px solid var(--border);border-radius:14px;box-shadow:var(--shadow);padding:6px;z-index:9980">
          <div style="padding:8px 12px 4px;font-size:var(--fs-xs);color:var(--faint);font-weight:600">快速新建</div>
          <?php
          $__quickLinks = [];
          if (has_any_perm(['articles', 'content-hub', 'settings'])) {
              $__quickLinks[] = ['/article-edit', '✍️ 写文章'];
              $__quickLinks[] = ['/create?tab=slides', '📊 生成 PPT'];
              $__quickLinks[] = ['/create?tab=script', '🎬 视频脚本'];
          }
          if (has_any_perm(['live', 'settings'])) $__quickLinks[] = ['/manage-live', '📡 开播'];
          if (has_any_perm(['landing', 'conversion', 'pages'])) $__quickLinks[] = ['/landing-pages', '🎯 落地页'];
          foreach ($__quickLinks as [$__qu, $__ql]): ?>
          <a href="<?=htmlspecialchars($__qu)?>" style="display:flex;gap:10px;align-items:center;padding:9px 12px;border-radius:9px;text-decoration:none;color:inherit;font-size:var(--fs-lg)" onmouseover="this.style.background='var(--hover)'" onmouseout="this.style.background=''"><?=htmlspecialchars($__ql)?></a>
          <?php endforeach; ?>
        </div>
      </div>
      <button class="cbtn" onclick="fcToggleTheme()" aria-label="切换明暗主题" title="切换明暗主题">🌙</button>
      <button class="cbtn notification-bell" onclick="toggleNotif(event)" aria-label="通知" title="通知"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M6 8a6 6 0 0 1 12 0c0 7 3 9 3 9H3s3-2 3-9"/><path d="M10.3 21a1.94 1.94 0 0 0 3.4 0"/></svg><i class="dot" style="display:<?=$unreadCount > 0?'block':'none'?>"></i></button>
      <div class="notif-dropdown" id="notifDropdown">
        <div style="padding:12px 16px;font-weight:600;font-size:var(--fs-lg);border-bottom:1px solid var(--border);display:flex;justify-content:space-between"><span>通知</span><a href="javascript:markNotifRead()" style="font-size:var(--fs-md);color:var(--faint);text-decoration:none">全部已读</a></div>
        <?php foreach (get_notifications(10) as $nn): ?>
        <div class="notif-item" onclick="<?=htmlspecialchars($nn['link'] ? "location.href='{$nn['link']}'" : '')?>">
          <div><span class="tag <?=$nn['type']?>"><?=htmlspecialchars($nn['type'])?></span><span class="title"><?=htmlspecialchars($nn['title'])?></span></div>
          <div class="msg"><?=htmlspecialchars($nn['message'])?></div>
          <div class="time"><?=htmlspecialchars($nn['created_at'] ?? '')?></div>
        </div>
        <?php endforeach; ?>
        <?php if ($unreadCount === 0): ?><div class="notif-item"><div class="msg" style="text-align:center;padding:12px">暂无新通知</div></div><?php endif; ?>
      </div>
      <?php
      // 系统区内容在悬停面板里展开(侧栏不再有系统区);需要 admin-nav
      if (!function_exists('admin_nav_system_area')) require_once dirname(__DIR__) . '/includes/admin-nav.php';
      $__gearArea = function_exists('admin_nav_system_area') ? admin_nav_system_area() : ['groups' => []];
      $__gearGroups = array_values(array_filter($__gearArea['groups'] ?? [], static fn($gg) => !empty($gg['items'])));
      if ($__gearGroups):
      ?>
      <div class="gear-wrap">
        <?php if (has_perm('settings')): ?>
        <a href="/settings" class="cbtn" aria-label="系统设置" title="系统设置"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 0 1-2.83 2.83l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-4 0v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 0 1-2.83-2.83l.06-.06A1.65 1.65 0 0 0 4.6 15a1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1 0-4h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 0 1 2.83-2.83l.06.06A1.65 1.65 0 0 0 9 4.6a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 4 0v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 0 1 2.83 2.83l-.06.06A1.65 1.65 0 0 0 19.4 9c.14.35.14.74.01 1.09"/></svg></a>
        <?php else: ?>
        <span class="cbtn" aria-label="系统与设置" title="系统与设置" style="cursor:default"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 0 1-2.83 2.83l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-4 0v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 0 1-2.83-2.83l.06-.06A1.65 1.65 0 0 0 4.6 15a1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1 0-4h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 0 1 2.83-2.83l.06.06A1.65 1.65 0 0 0 9 4.6a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 4 0v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 0 1 2.83 2.83l-.06.06A1.65 1.65 0 0 0 19.4 9c.14.35.14.74.01 1.09"/></svg></span>
        <?php endif; ?>
        <div class="gear-menu" role="menu" aria-label="系统与设置">
          <?php foreach ($__gearGroups as $__gg): ?>
          <div class="g-h"><?=htmlspecialchars($__gg['label'] ?? '')?></div>
          <div class="g-grid">
            <?php foreach ($__gg['items'] as $__gi): ?>
            <a href="<?=htmlspecialchars($__gi['href'] ?? (function_exists('admin_route_for') ? admin_route_for((string)$__gi['id']) : '/' . $__gi['id']))?>" role="menuitem"><?=htmlspecialchars($__gi['label'])?></a>
            <?php endforeach; ?>
          </div>
          <?php endforeach; ?>
        </div>
      </div>
      <?php endif; ?>
      <span class="who" title="<?=htmlspecialchars($name)?> · <?=htmlspecialchars($roleLabel)?>"><span class="ava"><?=htmlspecialchars(mb_substr($name,0,1))?></span></span>
      <a href="/logout" class="cbtn" aria-label="退出登录" title="退出登录"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M15 4h4a1 1 0 0 1 1 1v14a1 1 0 0 1-1 1h-4"/><path d="m10 8-4 4 4 4M6 12h11"/></svg></a>
    </div>
  </div>
</header>
<?php
    // 页面正文开始缓冲：17 个页面（同意与数据保留 / AI 用量 / API 权限矩阵 / 统一商品目录…）
    // 调了 admin_header() 却从没写过 <div class="admin-layout"><div class="main">，
    // 于是既没有侧栏、正文也没有任何边距，直接怼在顶栏底下的左上角。
    // 与其逐页补 17 遍模板，不如在框架层兜底：admin_footer() 里发现没渲染过侧栏，就把正文包起来。
    $GLOBALS['__of_body_ob'] = ob_get_level() + 1;
    ob_start();
}

/** admin_footer() 用：正文没被 admin-layout 包过就补上（见 admin_header 末尾说明） */
function admin_wrap_body(): void {
    $lv = $GLOBALS['__of_body_ob'] ?? 0;
    if (!$lv || ob_get_level() < $lv) return;                 // 没开缓冲（OF_EMBED 等）→ 不管
    while (ob_get_level() > $lv) ob_end_flush();              // 页面自己开的层先收掉
    $body = ob_get_clean();
    $GLOBALS['__of_body_ob'] = 0;
    if (!empty($GLOBALS['__of_sidebar_done'])) {
        // 簇内子 tab 条：侧栏只留一个聚合入口，兄弟功能靠这条在页内切换。
        // 在框架层注入到 .main 的开头，90 多个页面一行都不用改。
        $bar = function_exists('admin_nav_cluster_bar') ? admin_nav_cluster_bar() : '';
        if ($bar !== '' && !str_contains($body, 'of-ctabs')) {
            $body = preg_replace_callback('~<div class="main"[^>]*>~', function ($m) use (&$bar) {
                $out = $m[0] . $bar; $bar = ''; return $out;
            }, $body, 1);
        }
        echo $body; return;
    }
    $cur = basename((string)($_SERVER['SCRIPT_FILENAME'] ?? ''), '.php');
    echo '<div class="admin-layout">';
    admin_sidebar($cur);
    echo '<div class="main">', admin_nav_cluster_bar('', $cur), $body, '</div></div>';
}

// ─── 后台界面多语言（zh-CN / zh-TW / en / ja；cookie of_lang_admin） ───
function of_admin_locale(): string {
    static $loc = null;
    if ($loc !== null) return $loc;
    $supported = ['zh-CN', 'zh-TW', 'en', 'ja'];
    $loc = 'zh-CN';
    if (!empty($_COOKIE['of_lang_admin']) && in_array($_COOKIE['of_lang_admin'], $supported, true)) {
        $loc = $_COOKIE['of_lang_admin'];
    }
    return $loc;
}
/** 后台标签翻译：读 data/lang/admin-{locale}.json（键=中文原文），缺译文回落原文。 */
function __a(string $text): string {
    if (of_admin_locale() === 'zh-CN') return $text;
    static $dict = null, $dl = null;
    if ($dict === null || $dl !== of_admin_locale()) {
        $f = DATA_DIR . '/lang/admin-' . of_admin_locale() . '.json';
        $dict = is_file($f) ? (json_decode((string)file_get_contents($f), true) ?: []) : [];
        $dl = of_admin_locale();
    }
    return (string)($dict[$text] ?? $text);
}

function admin_sidebar(string $current): void {
    // v1（2026-09-03）：侧栏改为数据驱动（includes/admin-nav.php），当前页决定展开哪个区，不再记忆模块。
    $GLOBALS['__of_sidebar_done'] = true;
    require_once dirname(__DIR__) . '/includes/admin-nav.php';
    // 以调用方文件名定位当前页（页面传的 id 常是历史遗留）
    $bt = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 1);
    $script = isset($bt[0]['file']) ? basename($bt[0]['file'], '.php') : '';
    admin_nav_render($current, $script);
?>
<script>
function toggleNotif(e) { e.stopPropagation(); var d = document.getElementById('notifDropdown'); if (d) d.classList.toggle('show'); }
document.addEventListener('click', function() { var d = document.getElementById('notifDropdown'); if (d) d.classList.remove('show'); });
/* 顶栏 Studio + TIPS 主导航：点击直接进入对应主工作台（Studio → /studio，触达 → MFlow，洞察 → inFlow，个性化 → UserLoop，销售 → EcoFlow）；按 Alt 点击仅切侧栏不跳页 */
function fcGotoArea(areaId, targetHref) {
  var sb = document.getElementById('sidebar');
  var panels = document.querySelectorAll('.sb-panel[data-area="' + areaId + '"]');
  if (!sb || !panels.length) return true;
  if (targetHref && !(window.event && window.event.altKey)) {
    return true;   // 直接导航到该区主入口，确保点 Studio 进 /studio、点销售进 /ecoflow 等，彻底消除错位
  }
  document.querySelectorAll('.sb-panel').forEach(function (p) { p.classList.toggle('on', p.dataset.area === areaId); });
  sb.dataset.area = areaId;
  var tab = document.querySelector('.main-tab[data-area-tab="' + areaId + '"]');
  var title = document.getElementById('sbAreaName') || document.getElementById('sbAreaTitle');
  if (title && tab) title.textContent = tab.textContent.trim();
  document.querySelectorAll('.main-tab').forEach(function (t) { t.classList.toggle('on', t.getAttribute('data-area-tab') === areaId); });
  if (document.body.getAttribute('data-sb') === 'closed') { document.body.setAttribute('data-sb', 'full'); try { localStorage.setItem('of_sb', 'full'); } catch (e) {} }
  var p = document.querySelector('.sb-panel[data-area="' + areaId + '"] a.sb-link');
  if (p) p.focus({ preventScroll: true });
  return false;
}
// 页面加载后按当前区高亮顶栏 tab
document.addEventListener('DOMContentLoaded', function () {
  var cur = document.getElementById('sidebar');
  if (!cur) return;
  var area = cur.getAttribute('data-area');
  document.querySelectorAll('.main-tab').forEach(function (t) { t.classList.toggle('on', t.getAttribute('data-area-tab') === area); });
});
// ─── 侧栏切换（full / closed 两态；旧 localStorage 的 rail 值按 full 处理） ───
function fcToggleSidebar() {
  if (window.matchMedia && window.matchMedia('(max-width:840px)').matches) {   // 窄屏：抽屉开关
    var s = document.getElementById('sidebar'); if (!s) return;
    var open = s.classList.toggle('open'); document.body.classList.toggle('sb-open', open); return;
  }
  var cur = document.body.getAttribute('data-sb') || 'full';
  var next = cur === 'closed' ? 'full' : 'closed';
  document.body.setAttribute('data-sb', next);
  try { localStorage.setItem('of_sb', next); } catch (e) {}
}
// ─── 聚焦顶栏搜索框（打开命令面板） ───
function fcFocusSearch() { var b = document.getElementById('fcPalette'); if (b) { b.classList.add('open'); var i = document.getElementById('fcPaletteInput'); if (i) { i.focus(); i.select(); } } }
function fcQuickCreate(e) {
  e.stopPropagation();
  var m = document.getElementById('fcQuickMenu');
  if (!m) return;
  var open = m.style.display !== 'none';
  m.style.display = open ? 'none' : 'block';
  if (!open) setTimeout(function(){ document.addEventListener('click', function h(){ m.style.display = 'none'; document.removeEventListener('click', h); }); }, 0);
}
// ─── 主题切换：早绑定脚本读的是 of_theme，这里也写 of_theme（原先写 fc_theme，刷新就丢）───
function fcToggleTheme() {
  var html = document.documentElement;
  var dark = html.getAttribute('data-theme') === 'dark';
  html.setAttribute('data-theme', dark ? '' : 'dark');
  try { localStorage.setItem('of_theme', dark ? '' : 'dark'); } catch (e) {}
  var btn = document.getElementById('themeToggle');
  if (btn) btn.textContent = dark ? '🌙' : '☀️';
}
(function() {
  var dark = document.documentElement.getAttribute('data-theme') === 'dark';
  var btn = document.getElementById('themeToggle');
  if (btn) btn.textContent = dark ? '☀️' : '🌙';
  var sb = null; try { sb = localStorage.getItem('of_sb'); } catch (e) {}
  if (sb && sb !== 'rail') document.body.setAttribute('data-sb', sb);   // rail 随竖排区条废弃,按 full 渲染
})();
function markNotifRead() {
  var xhr = new XMLHttpRequest();
  xhr.open('POST', '/api/notifications', true);
  xhr.setRequestHeader('Content-Type', 'application/json');
  xhr.onload = function() {
    var dot = document.getElementById('notifDot'); if (dot) dot.style.display = 'none';
    document.getElementById('notifDropdown').innerHTML = '<div style="padding:20px;text-align:center;color:var(--text-3);font-size:var(--fs-lg)">已全部标为已读</div>';
  };
  xhr.send(JSON.stringify({action: 'mark_read'}));
}
</script>
<?php }

function admin_footer(): void {
    admin_wrap_body();
    // Toast notification support
    $flashType = '';
    $flashText = '';
    if (isset($_SESSION['_flash'])) {
        $f = $_SESSION['_flash'];
        $flashType = $f['type'];
        $flashText = $f['text'];
        unset($_SESSION['_flash']);
    }
    echo '<style>@keyframes fadeIn{from{opacity:0;transform:translateY(-10px)}to{opacity:1;transform:none}}
    @keyframes toastIn{from{opacity:0;transform:translateY(12px)}to{opacity:1;transform:none}}
    .fc-toast{position:fixed;right:22px;bottom:22px;z-index:99999;display:flex;flex-direction:column;gap:10px;pointer-events:none}
    .fc-toast .t-item{pointer-events:auto;min-width:280px;max-width:420px;padding:12px 18px;border-radius:12px;background:var(--surface-strong);color:var(--fg);font-size:var(--fs-lg);line-height:1.6;box-shadow:0 12px 32px rgba(0,0,0,.25);animation:toastIn .25s;display:flex;align-items:flex-start;gap:10px}
    .fc-toast .t-item.success{background:var(--ok)}
    .fc-toast .t-item.error{background:var(--danger)}
    .fc-toast .t-item.warning{background:var(--warn)}
    .fc-toast .t-item .t-close{background:none;border:none;color:var(--fg);font-size:var(--fs-lg);cursor:pointer;margin-left:auto;opacity:.7;padding:0 2px}
    </style>';
?>
<div class="fc-toast" id="fcToastWrap"></div>
<script>
// ─── 全局 Toast ───
window.fcToast = function(msg, type) {
  var wrap = document.getElementById('fcToastWrap');
  if (!wrap) { alert(msg); return; }
  var el = document.createElement('div');
  el.className = 't-item ' + (type || 'info');
  el.innerHTML = '<span style="flex:1">' + msg.replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;') + '</span><button class="t-close" onclick="this.parentElement.remove()">✕</button>';
  wrap.appendChild(el);
  setTimeout(function() {
    el.style.transition = 'opacity .3s';
    el.style.opacity = '0';
    setTimeout(function() { el.remove(); }, 300);
  }, 3500);
};

// ─── CSRF 前端兜底 ───
// 服务端已在 require_login() 里对所有改状态请求强制校验 token。这里是第二层：
// 就算某个表单/fetch 忘了带 token，也自动补上，避免"忘了带"变成"功能坏了"。
// 三处覆盖：POST 表单补隐藏域、破坏性 <a> 链接补 query、fetch/XHR 补请求头。
(function () {
  var CSRF = <?=json_encode(csrf_token())?>;
  window.OF_CSRF = CSRF;
  var DESTRUCT = /[?&](delete|del|remove|uninstall|toggle|purge|clear|reset|drop|destroy|revoke)=/;

  // 1) 给所有 POST 表单补隐藏域
  function patchForms(root) {
    (root || document).querySelectorAll('form').forEach(function (f) {
      var m = (f.getAttribute('method') || 'get').toLowerCase();
      if (m !== 'post') return;
      if (f.querySelector('input[name="_csrf_token"]')) return;
      var i = document.createElement('input');
      i.type = 'hidden'; i.name = '_csrf_token'; i.value = CSRF;
      f.appendChild(i);
    });
  }
  // 2) 给破坏性 GET 链接补 token
  function patchLinks(root) {
    (root || document).querySelectorAll('a[href]').forEach(function (a) {
      var h = a.getAttribute('href');
      if (!h || h.indexOf('?') < 0) return;
      if (!DESTRUCT.test(h)) return;
      if (h.indexOf('csrf_token=') >= 0 || h.indexOf('_csrf_token=') >= 0) return;
      a.setAttribute('href', h + '&csrf_token=' + encodeURIComponent(CSRF));
    });
  }
  function run() { patchForms(); patchLinks(); }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', run);
  else run();
  // 动态插入的节点也覆盖
  new MutationObserver(function (muts) {
    muts.forEach(function (mu) {
      mu.addedNodes.forEach(function (n) {
        if (n.nodeType === 1) { patchForms(n); patchLinks(n); }
      });
    });
  }).observe(document.documentElement, { childList: true, subtree: true });

  // 3) fetch / XHR 自动带上 X-CSRF-Token（仅同源）
  var of = window.fetch;
  if (of) {
    window.fetch = function (input, init) {
      init = init || {};
      var url = (typeof input === 'string') ? input : (input && input.url) || '';
      var same = !/^https?:\/\//i.test(url) || url.indexOf(location.origin) === 0;
      if (same) {
        var h = new Headers(init.headers || (typeof input !== 'string' && input.headers) || {});
        if (!h.has('X-CSRF-Token')) h.set('X-CSRF-Token', CSRF);
        init.headers = h;
      }
      return of.call(this, input, init);
    };
  }
  var xo = window.XMLHttpRequest && XMLHttpRequest.prototype.open;
  if (xo) {
    XMLHttpRequest.prototype.open = function (m, url) {
      var same = !/^https?:\/\//i.test(url) || String(url).indexOf(location.origin) === 0;
      var r = xo.apply(this, arguments);
      if (same) { try { this.setRequestHeader('X-CSRF-Token', CSRF); } catch (e) {} }
      return r;
    };
  }
})();
<?php if ($flashType && $flashText): ?>
window.fcToast(<?=json_encode($flashText, JSON_UNESCAPED_UNICODE)?>, <?=json_encode($flashType, JSON_UNESCAPED_UNICODE)?>);
<?php endif; ?>
// ─── 全局表单增强：必填校验 + 错误高亮 + 防止误提交 ───
document.addEventListener('submit', function(e) {
  var form = e.target;
  // 跳过有特殊处理（有 onsubmit 返回 false 控制）的表单
  if (form.dataset.noEnhance) return;
  if (form.hasAttribute('onsubmit')) return;
  var invalid = null;
  form.querySelectorAll('input[required], textarea[required], select[required]').forEach(function(field) {
    if (field.disabled) return;
    if (!field.value.trim()) {
      if (!invalid) invalid = field;
      field.style.borderColor = 'var(--danger)';
      field.style.boxShadow = '0 0 0 3px rgba(220,38,38,.12)';
      // 提示
      var label = field.closest('.field');
      if (label) {
        var old = label.querySelector('.fc-field-error');
        if (old) old.remove();
        var tip = document.createElement('div');
        tip.className = 'fc-field-error';
        tip.style.cssText = 'color:var(--danger);font-size:var(--fs-md);margin-top:4px';
        tip.textContent = '此项为必填';
        label.appendChild(tip);
      }
      var clear = function() {
        field.style.borderColor = '';
        field.style.boxShadow = '';
        var t = (field.closest('.field') || document).querySelector('.fc-field-error');
        if (t) t.remove();
      };
      field.addEventListener('input', clear, { once: true });
    }
  });
  if (invalid) {
    e.preventDefault();
    invalid.scrollIntoView({ behavior: 'smooth', block: 'center' });
    if (window.fcToast) window.fcToast('请先填写必填项', 'warning');
    invalid.focus();
  }
});
</script>
<script>
// fcMarkErrors({title: '标题不能为空', cover: '请选择封面'})  → 标红对应字段并提示
window.fcMarkErrors = function(errors) {
  var hasError = false;
  Object.keys(errors || {}).forEach(function(name) {
    var input = document.querySelector('input[name="' + name + '"], textarea[name="' + name + '"], select[name="' + name + '"]');
    if (!input) return;
    input.style.borderColor = 'var(--danger)';
    input.style.boxShadow = '0 0 0 3px rgba(220,38,38,.12)';
    // 清除之前的错误提示
    var old = input.parentElement.querySelector('.fc-field-error');
    if (old) old.remove();
    var tip = document.createElement('div');
    tip.className = 'fc-field-error';
    tip.style.cssText = 'color:var(--danger);font-size:var(--fs-md);margin-top:4px';
    tip.textContent = errors[name];
    input.parentElement.appendChild(tip);
    input.addEventListener('input', function() {
      input.style.borderColor = '';
      input.style.boxShadow = '';
      var t = input.parentElement.querySelector('.fc-field-error');
      if (t) t.remove();
    }, { once: true });
    hasError = true;
    if (input.scrollIntoView) { input.scrollIntoView({ behavior: 'smooth', block: 'center' }); }
  });
  return hasError;
};
</script>
<!-- ═══ 全局右侧上下文抽屉（Batch 2 交互质变：不跳页预览与原地拍板） ═══ -->
<style>
  #ofDrawerBackdrop{display:none;position:fixed;inset:0;z-index:99980;background:rgba(15,23,42,.42);backdrop-filter:blur(2px)}
  #ofDrawerPanel{position:fixed;top:0;right:0;bottom:0;width:min(520px,94vw);z-index:99981;background:var(--surface-strong,var(--surface,#fff));color:var(--fg,#111);border-left:1px solid var(--border);box-shadow:-12px 0 36px rgba(0,0,0,.22);display:flex;flex-direction:column;transform:translateX(100%);transition:transform .22s cubic-bezier(.22,1,.36,1)}
  #ofDrawerBackdrop.open{display:block}
  #ofDrawerBackdrop.open #ofDrawerPanel{transform:translateX(0)}
  .of-dr-head{padding:16px 18px;border-bottom:1px solid var(--border);display:flex;align-items:flex-start;justify-content:space-between;gap:12px}
  .of-dr-body{flex:1;overflow-y:auto;padding:16px 18px;display:flex;flex-direction:column;gap:14px}
  .of-dr-sec{border:1px solid var(--border);border-radius:12px;padding:12px 14px;background:var(--surface-2,var(--bg-soft))}
  .of-dr-sec h4{margin:0 0 8px;font-size:13px;font-weight:700}
  .of-dr-row{display:flex;justify-content:space-between;gap:12px;padding:5px 0;border-bottom:1px solid var(--border-soft,var(--border));font-size:12.5px}
  .of-dr-row:last-child{border-bottom:none}
  .of-dr-row .k{color:var(--muted);flex:0 0 auto}.of-dr-row .v{text-align:right;word-break:break-word;font-weight:500}
  .of-dr-pre{margin:0;white-space:pre-wrap;word-break:break-word;font-size:12.5px;line-height:1.6;max-height:240px;overflow:auto}
  .of-dr-foot{padding:12px 18px;border-top:1px solid var(--border);display:flex;align-items:center;justify-content:space-between;gap:8px;flex-wrap:wrap}
</style>
<div id="ofDrawerBackdrop" aria-hidden="true">
  <aside id="ofDrawerPanel" role="dialog" aria-modal="true" aria-labelledby="ofDrTitle">
    <div class="of-dr-head">
      <div style="min-width:0">
        <div id="ofDrBadges" style="display:flex;gap:6px;flex-wrap:wrap;margin-bottom:4px"></div>
        <h3 id="ofDrTitle" style="margin:0;font-size:16px;font-weight:800;line-height:1.35">加载中…</h3>
        <div id="ofDrSub" class="text-xs text-muted" style="margin-top:3px"></div>
      </div>
      <button type="button" class="btn btn-ghost btn-sm" id="ofDrClose" aria-label="关闭抽屉">✕</button>
    </div>
    <div id="ofDrBody" class="of-dr-body"><div class="text-sm text-muted">正在拉取上下文…</div></div>
    <div id="ofDrFoot" class="of-dr-foot"></div>
  </aside>
</div>
<script>
(function(){
  var bd=document.getElementById('ofDrawerBackdrop'),
      titleEl=document.getElementById('ofDrTitle'),
      subEl=document.getElementById('ofDrSub'),
      badgesEl=document.getElementById('ofDrBadges'),
      bodyEl=document.getElementById('ofDrBody'),
      footEl=document.getElementById('ofDrFoot'),
      closeBtn=document.getElementById('ofDrClose');
  if(!bd)return;
  function esc(s){return String(s==null?'':s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;');}
  function closeDrawer(){ bd.classList.remove('open'); bd.setAttribute('aria-hidden','true'); }
  closeBtn.addEventListener('click', closeDrawer);
  bd.addEventListener('click', function(e){ if(e.target===bd) closeDrawer(); });
  document.addEventListener('keydown', function(e){ if(e.key==='Escape'&&bd.classList.contains('open')) closeDrawer(); });

  window.ofCloseDrawer = closeDrawer;
  window.ofOpenDrawer = function(kind, params){
    params = params || {};
    var qs = new URLSearchParams(Object.assign({kind: kind}, params));
    badgesEl.innerHTML=''; titleEl.textContent='加载上下文…'; subEl.textContent='';
    bodyEl.innerHTML='<div class="text-sm text-muted">正在拉取实时数据…</div>';
    footEl.innerHTML='';
    bd.classList.add('open'); bd.setAttribute('aria-hidden','false');

    fetch('/api/context-drawer.php?' + qs.toString(), {credentials:'same-origin'})
      .then(function(r){ return r.json(); })
      .then(function(d){
        if(!d || !d.ok){
          titleEl.textContent='无法加载详情';
          bodyEl.innerHTML='<div class="text-sm" style="color:var(--danger)">' + esc((d&&d.error)||'请求失败') + '</div>';
          return;
        }
        titleEl.textContent = d.title || '详情速览';
        subEl.textContent = d.subtitle || '';
        badgesEl.innerHTML = (d.badges || []).map(function(b){ return '<span class="badge badge-gray">' + esc(b) + '</span>'; }).join('');
        bodyEl.innerHTML = (d.sections || []).map(function(sec){
          var inner = '';
          if(sec.rows && sec.rows.length){
            inner = sec.rows.map(function(r){ return '<div class="of-dr-row"><span class="k">' + esc(r.k) + '</span><span class="v">' + esc(r.v) + '</span></div>'; }).join('');
          } else if(sec.text){
            inner = '<pre class="of-dr-pre">' + esc(sec.text) + '</pre>';
          }
          return '<div class="of-dr-sec"><h4>' + esc(sec.title || '') + '</h4>' + inner + '</div>';
        }).join('');

        var footHtml = d.full_url ? ('<a class="btn btn-ghost btn-sm" href="' + esc(d.full_url) + '">打开完整页 ↗</a>') : '<span></span>';
        if(d.decision_action){
          var da = d.decision_action;
          footHtml += '<div style="display:flex;gap:6px;margin-left:auto">'
            + '<button type="button" class="btn btn-ghost btn-sm" id="ofDrReject">✕ ' + esc(da.reject_label||'驳回') + '</button>'
            + '<button type="button" class="btn btn-primary btn-sm" id="ofDrApprove">✓ ' + esc(da.approve_label||'批准执行') + '</button>'
            + '</div>';
        }
        footEl.innerHTML = footHtml;

        if(d.decision_action){
          var da = d.decision_action;
          var runDecide = function(decision){
            var btnA = document.getElementById('ofDrApprove'), btnR = document.getElementById('ofDrReject');
            if(btnA) btnA.disabled = true; if(btnR) btnR.disabled = true;
            fetch('/api/context-drawer.php?action=decide', {
              method: 'POST', credentials: 'same-origin',
              headers: {'Content-Type':'application/json', 'X-CSRF-Token': window.OF_CSRF || ''},
              body: JSON.stringify({dd_kind: da.dd_kind, dd_id: da.dd_id, decision: decision})
            }).then(function(r){return r.json();}).then(function(res){
              if(res && res.ok){
                if(window.fcToast) window.fcToast(decision==='approve' ? '已原地拍板并触发真实执行与验证倒计时' : '已驳回该提案', 'success');
                closeDrawer();
                setTimeout(function(){ location.reload(); }, 450);
              } else {
                if(window.fcToast) window.fcToast('处理失败：' + ((res&&res.error)||'未知错误'), 'error');
                if(btnA) btnA.disabled = false; if(btnR) btnR.disabled = false;
              }
            }).catch(function(){
              if(window.fcToast) window.fcToast('网络异常，请重试', 'error');
              if(btnA) btnA.disabled = false; if(btnR) btnR.disabled = false;
            });
          };
          var ba=document.getElementById('ofDrApprove'), br=document.getElementById('ofDrReject');
          if(ba) ba.addEventListener('click', function(){ runDecide('approve'); });
          if(br) br.addEventListener('click', function(){ runDecide('reject'); });
        }
      })
      .catch(function(){
        titleEl.textContent='网络异常';
        bodyEl.innerHTML='<div class="text-sm text-muted">拉取上下文失败，请刷新重试。</div>';
      });
  };
  // D9：所有列表页「速览」按钮统一走 data-of-drawer 委托，避免各页手写内联 onclick
  document.addEventListener('click', function(e){
    var el = e.target && e.target.closest ? e.target.closest('[data-of-drawer]') : null;
    if(!el) return;
    e.preventDefault();
    var kind = el.getAttribute('data-of-drawer') || '';
    var id = el.getAttribute('data-of-drawer-id') || '';
    if(kind && window.ofOpenDrawer) window.ofOpenDrawer(kind, {id: id});
  });
})();
</script>
<!-- ═══ 全局 AI 小助手 ═══ -->
<style>
  /* 默认皮肤跟随后台 token（暗色模式自动适配）；其余四套是显式主题，保持原样 */
  :root{
    --h-head-grad:var(--grad);
    --h-head-text:var(--on-accent);
    --h-body-bg:var(--bg-soft);
    --h-user-bg:var(--accent);
    --h-user-text:var(--on-accent);
    --h-bot-bg:var(--surface-strong);
    --h-bot-border:var(--border);
    --h-accent:var(--grad);
    --h-accent-text:var(--on-accent);
    --h-btn-bg:var(--hover);
    --h-btn-text:var(--muted);
    --h-suggest-hover:var(--accent-soft);
    --h-focus:var(--accent);
  }
  /* 主题：黑夜 */
  [data-helper-theme="dark"]{
    --h-head-grad:linear-gradient(135deg,#0f0f13,#1f2430);
    --h-head-text:#e8e8ee;
    --h-body-bg:#16161c;
    --h-user-bg:#3d3d55;
    --h-user-text:#fff;
    --h-bot-bg:#232330;
    --h-bot-border:#353545;
    --h-accent:linear-gradient(135deg,#a78bfa,#7dd3fc);
    --h-accent-text:#101018;
    --h-btn-bg:#353545;
    --h-btn-text:#b5b5c2;
    --h-suggest-hover:#7dd3fc;
    --h-focus:#a78bfa;
  }
  /* 主题：清新 */
  [data-helper-theme="fresh"]{
    --h-head-grad:linear-gradient(135deg,#065f46,#059669);
    --h-head-text:#f0fdf4;
    --h-body-bg:#f0fdf4;
    --h-user-bg:#059669;
    --h-user-text:#fff;
    --h-bot-bg:#fff;
    --h-bot-border:#a7f3d0;
    --h-accent:linear-gradient(135deg,#34d399,#a7f3d0);
    --h-accent-text:#064e3b;
    --h-btn-bg:#d1fae5;
    --h-btn-text:#065f46;
    --h-suggest-hover:#34d399;
    --h-focus:#059669;
  }
  /* 主题：玉石 */
  [data-helper-theme="jade"]{
    --h-head-grad:linear-gradient(135deg,#1e3a5f,#2e6b4f);
    --h-head-text:#eef6f0;
    --h-body-bg:#f2f7f3;
    --h-user-bg:#2e6b4f;
    --h-user-text:#fff;
    --h-bot-bg:#fff;
    --h-bot-border:#cfe3d5;
    --h-accent:linear-gradient(135deg,#86efac,#7dd3fc);
    --h-accent-text:#1a2e24;
    --h-btn-bg:#e0efe5;
    --h-btn-text:#2e6b4f;
    --h-suggest-hover:#86efac;
    --h-focus:#2e6b4f;
  }
  /* 主题：花嫁（二次元花嫁造型） */
  [data-helper-theme="bride"]{
    --h-head-grad:linear-gradient(135deg,#3b1f47,#c46a8a,#f7d3e0);
    --h-head-text:#fff8fb;
    --h-body-bg:#fff5f9;
    --h-user-bg:#d98bb0;
    --h-user-text:#fff;
    --h-bot-bg:#fff;
    --h-bot-border:#f2d3e2;
    --h-accent:linear-gradient(135deg,#e8a6c8,#f7d3e0);
    --h-accent-text:#7a3b5c;
    --h-btn-bg:#fbe3ee;
    --h-btn-text:#8b4a6b;
    --h-suggest-hover:#f7d3e0;
    --h-focus:#d98bb0;
  }
  .fc-helper-fab{position:fixed;right:22px;bottom:22px;width:60px;height:60px;border-radius:50%;border:none;cursor:pointer;z-index:9990;background:linear-gradient(135deg,var(--accent),#0284c7 60%,#7dd3fc);box-shadow:0 8px 24px rgba(30,30,30,.28);display:grid;place-items:center;transition:transform .2s,box-shadow .2s;padding:0}
  .fc-helper-fab:hover{transform:scale(1.08);box-shadow:0 12px 32px rgba(30,30,30,.34)}
  .fc-helper-fab img{width:42px;height:42px;border-radius:50%;object-fit:cover}
  .fc-helper-fab .pulse{position:absolute;inset:0;border-radius:50%;border:3px solid #7dd3fc;animation:fcPulse 2s infinite}
  @keyframes fcPulse{0%{transform:scale(1);opacity:.7}70%{transform:scale(1.35);opacity:0}100%{opacity:0}}
  .fc-helper-window{position:fixed;right:22px;bottom:22px;width:380px;max-width:calc(100vw - 32px);height:560px;max-height:calc(100vh - 100px);background:var(--h-bot-bg);border-radius:18px;box-shadow:0 24px 64px rgba(30,30,30,.3);z-index:9991;display:none;flex-direction:column;overflow:hidden;border:1px solid var(--h-bot-border)}
  .fc-helper-window.open{display:flex}
  /* 看板娘在场时：聊天窗挪到她左边，旧圆钮隐藏，toast 让出右下角 */
  body.waifu-on .fc-helper-window{right:226px}
  body.waifu-on .fc-helper-fab{display:none}
  body.waifu-on .fc-toast{right:226px}
  /* ── 看板娘（Live2D）── */
  .of-waifu{position:fixed;right:10px;bottom:0;width:210px;height:300px;z-index:9989;pointer-events:none;user-select:none}
  .of-waifu-canvas{width:210px;height:300px;pointer-events:auto;cursor:pointer}
  .of-waifu-bubble{position:absolute;left:50%;bottom:292px;transform:translateX(-88%) translateY(6px);min-width:150px;max-width:230px;padding:9px 13px;border-radius:14px 14px 4px 14px;background:var(--surface-strong);-webkit-backdrop-filter:blur(20px) saturate(170%);backdrop-filter:blur(20px) saturate(170%);border:1px solid var(--border);box-shadow:var(--shadow-sm);font-size:var(--fs-md);line-height:1.55;color:var(--fg);opacity:0;pointer-events:none;transition:opacity .25s,transform .3s var(--ease-spring)}
  .of-waifu-bubble.show{opacity:1;transform:translateX(-88%) translateY(0)}
  /* 衣橱菜单（右键） */
  .of-waifu-menu{position:fixed;z-index:9999;width:180px;background:var(--surface-strong);-webkit-backdrop-filter:blur(20px) saturate(170%);backdrop-filter:blur(20px) saturate(170%);border:1px solid var(--border);border-radius:14px;box-shadow:var(--shadow-lg,0 12px 40px rgba(0,0,0,.18));padding:6px;animation:ofWaifuMenuIn .18s var(--ease-spring,ease)}
  @keyframes ofWaifuMenuIn{from{opacity:0;transform:translateY(6px) scale(.97)}to{opacity:1;transform:none}}
  .of-waifu-menu .m-head{font-family:var(--font-mono,monospace);font-size:10.5px;font-weight:700;letter-spacing:.12em;text-transform:uppercase;color:var(--faint,var(--muted));padding:7px 10px 5px}
  .of-waifu-menu .m-item{display:flex;flex-direction:column;gap:1px;width:100%;text-align:left;border:0;background:transparent;padding:8px 10px;border-radius:9px;cursor:pointer;color:var(--fg);font-size:13px}
  .of-waifu-menu .m-item:hover{background:var(--hover)}
  .of-waifu-menu .m-item.on{background:var(--accent-soft)}
  .of-waifu-menu .m-item.on b::after{content:" ✓";color:var(--accent)}
  .of-waifu-menu .m-item b{font-weight:700}
  .of-waifu-menu .m-item small{color:var(--muted);font-size:11px}
  .of-waifu-menu .m-hide{margin-top:4px;border-top:1px dashed var(--border);border-radius:0 0 9px 9px;color:var(--muted)}
  .of-waifu-menu .m-credit{font-size:10px;line-height:1.5;color:var(--faint,var(--muted));padding:6px 10px 4px;border-top:1px dashed var(--border);margin-top:4px}
  .of-waifu-bubble::after{content:"";position:absolute;right:16px;bottom:-5px;width:10px;height:10px;background:inherit;border-right:1px solid var(--border);border-bottom:1px solid var(--border);transform:rotate(45deg)}
  @media(max-width:840px){.of-waifu{display:none}body.waifu-on .fc-helper-fab{display:grid}body.waifu-on .fc-helper-window{right:22px}body.waifu-on .fc-toast{right:22px}}
  /* Copilot 建议与消息附件（原先散落在 JS 里的内联样式） */
  .fc-cop-banner{padding:10px 14px;background:var(--h-accent-bg,rgba(125,211,252,.12));border-radius:10px;margin-bottom:10px;font-size:var(--fs-md);color:var(--h-accent-text);line-height:1.6}
  .fc-cop-item{padding:9px 12px;background:var(--h-btn-bg);border-radius:8px;margin-bottom:6px;cursor:pointer;font-size:var(--fs-lg);font-weight:500;transition:background .15s}
  .fc-cop-item:hover{background:var(--h-suggest-hover)}
  .fc-cop-foot{text-align:center;font-size:var(--fs-xs);color:var(--h-head-text);opacity:.5;margin-top:12px}
  .fc-msg-acts{display:flex;flex-wrap:wrap;gap:6px;margin-top:8px}
  .fc-msg-sources{margin-top:8px;padding-top:8px;border-top:1px dashed var(--h-bot-border);font-size:var(--fs-xs);color:var(--faint)}
  .fc-msg-skill{margin-top:8px;padding:6px 10px;border-radius:8px;background:var(--warn-soft);font-size:var(--fs-xs);color:var(--warn)}
  .fc-helper-head{background:var(--h-head-grad);color:var(--h-head-text);padding:14px 18px;display:flex;align-items:center;gap:12px}
  .fc-helper-head img{width:40px;height:40px;border-radius:50%;object-fit:cover;border:2px solid var(--h-suggest-hover)}
  .fc-helper-head .name{font-weight:700;font-size:var(--fs-xl)}
  .fc-helper-head .status{font-size:var(--fs-xs);opacity:.75}
  .fc-helper-head .close{margin-left:auto;background:none;border:none;color:var(--h-head-text);font-size:20px;cursor:pointer;opacity:.7}
  .fc-helper-head .close:hover{opacity:1}
  .fc-helper-head .theme-btn{background:none;border:1px solid rgba(255,255,255,.3);border-radius:8px;color:var(--h-head-text);font-size:var(--fs-lg);cursor:pointer;padding:3px 8px;opacity:.8;margin-left:6px}
  .fc-helper-head .theme-btn:hover{opacity:1}
  .fc-helper-body{flex:1;overflow-y:auto;padding:16px;background:var(--h-body-bg);display:flex;flex-direction:column;gap:10px}
  .fc-msg{max-width:82%;padding:10px 14px;border-radius:14px;font-size:var(--fs-lg);line-height:1.65;white-space:pre-wrap;word-break:break-word}
  .fc-msg.user{align-self:flex-end;background:var(--h-user-bg);color:var(--h-user-text);border-bottom-right-radius:4px}
  .fc-msg.bot{align-self:flex-start;background:var(--h-bot-bg);border:1px solid var(--h-bot-border);border-bottom-left-radius:4px}
  .fc-msg.bot .thinking{color:#9a94ac;font-style:italic;font-size:var(--fs-md)}
  .fc-helper-input{display:flex;gap:8px;padding:12px;border-top:1px solid var(--h-bot-border);background:var(--h-bot-bg)}
  .fc-helper-input textarea{flex:1;resize:none;border:1.5px solid var(--h-bot-border);border-radius:10px;padding:9px 12px;font-size:var(--fs-lg);font-family:inherit;outline:none;max-height:90px;min-height:40px;background:var(--h-bot-bg);color:inherit}
  .fc-helper-input textarea:focus{border-color:var(--h-focus)}
  .fc-helper-input button{background:var(--h-accent);color:var(--h-accent-text);border:none;border-radius:10px;padding:0 16px;font-weight:700;cursor:pointer;font-size:var(--fs-lg)}
  .fc-helper-input button:disabled{opacity:.5;cursor:not-allowed}
  .fc-helper-suggest{display:flex;flex-wrap:wrap;gap:6px;padding:10px 12px 0;background:var(--h-body-bg)}
  .fc-helper-suggest button{font-size:var(--fs-sm);padding:5px 11px;border-radius:999px;border:1px solid var(--h-btn-bg);background:var(--h-bot-bg);color:var(--h-btn-text);cursor:pointer}
  .fc-helper-suggest button:hover{border-color:var(--h-suggest-hover);background:var(--h-suggest-hover);color:#1e1e1e}
  .fc-msg.bot .fc-act-btn{display:inline-flex;align-items:center;gap:4px;padding:6px 12px;border-radius:8px;background:var(--h-accent);color:var(--h-accent-text);font-size:var(--fs-md);font-weight:600;text-decoration:none}
  .fc-msg.bot .fc-act-btn:hover{filter:brightness(1.05)}
</style>
<div class="fc-helper-window" id="fcHelperWin">
  <div class="fc-helper-head">
    <img id="fcHelperAvatarWin" src="" alt="OFOR" style="display:none">
    <svg id="fcHelperAvatarSvgWin" viewBox="0 0 64 64" width="40" height="40" style="border-radius:50%;background:linear-gradient(160deg,#0284c7,#38bdf8 55%,#7dd3fc);border:2px solid #7dd3fc"><defs><radialGradient id="bhair" cx="50%" cy="40%"><stop offset="0" stop-color="#ffe3a8"/><stop offset="1" stop-color="#e8b46a"/></radialGradient></defs><path d="M14 34 C10 20 20 8 32 8 C44 8 54 20 50 34 L50 40 H14 Z" fill="url(#bhair)"/><path d="M14 30 C8 16 22 6 32 6 C42 6 56 16 50 30 L50 36 H14 Z" fill="#fff" opacity=".55"/><circle cx="32" cy="30" r="13" fill="#ffd9c2"/><path d="M19 30 C18 20 26 13 32 13 C38 13 46 20 45 30 C46 18 38 10 32 10 C26 10 18 18 19 30 Z" fill="url(#bhair)"/><circle cx="27" cy="30" r="2.2" fill="#8a5a44"/><circle cx="37" cy="30" r="2.2" fill="#8a5a44"/><circle cx="27" cy="31" r="1" fill="#fff"/><circle cx="37" cy="31" r="1" fill="#fff"/><path d="M29 36 c2 1.4 4 1.4 6 0" stroke="#c46a8a" stroke-width="1.4" fill="none" stroke-linecap="round"/><path d="M27 25 q5 -3 10 0" stroke="#c46a8a" stroke-width="1.2" fill="none" opacity=".7"/><path d="M10 52 C14 42 22 36 32 36 C42 36 50 42 54 52 Z" fill="#fff" stroke="#f2d3e2" stroke-width="1.5"/><path d="M18 44 l4 6 m8 -9 l0 8 m8 -5 l4 6" stroke="#fbe3ee" stroke-width="2" opacity=".8"/><circle cx="14" cy="36" r="2.4" fill="#f7a8c8"/><circle cx="50" cy="36" r="2.4" fill="#f7a8c8"/></svg>
    <div>
      <div class="name">OFOR · 后台助手</div>
      <div class="status">🟢 在线 · 随时提问</div>
    </div>
    <button id="fcModeBtn" onclick="fcHelperToggleMode()" title="切换 Copilot 模式" style="background:none;border:1px solid rgba(255,255,255,.3);color:var(--h-head-text);border-radius:6px;padding:3px 8px;font-size:var(--fs-xs);cursor:pointer;margin-left:auto">🧭 Copilot</button>
    <button class="theme-btn" onclick="fcHelperCycleTheme()" title="切换皮肤">🎨</button>
    <button class="close" onclick="fcHelperReset()" title="清空会话" style="font-size:var(--fs-md)">↺</button>
    <button class="close" onclick="fcHelperToggle(false)">✕</button>
  </div>
  <div class="fc-helper-body" id="fcHelperBody"></div>
  <div class="fc-helper-suggest" id="fcHelperSuggest"></div>
  <div class="fc-helper-input">
    <textarea id="fcHelperInput" rows="1" placeholder="问我任何后台操作问题…" onkeydown="if(event.key==='Enter'&&!event.shiftKey){event.preventDefault();fcHelperSend()}"></textarea>
    <button id="fcHelperBtn" onclick="fcHelperSend()">发送</button>
  </div>
</div>
<button class="fc-helper-fab" id="fcHelperFab" onclick="fcHelperToggle()" title="OFOR助手">
  <span class="pulse"></span>
  <img id="fcHelperAvatarImgFab" src="" alt="OFOR" style="display:none">
  <svg id="fcHelperAvatarSvgFab" viewBox="0 0 64 64" width="44" height="44" style="border-radius:50%"><defs><radialGradient id="bhair" cx="50%" cy="40%"><stop offset="0" stop-color="#ffe3a8"/><stop offset="1" stop-color="#e8b46a"/></radialGradient></defs><path d="M14 34 C10 20 20 8 32 8 C44 8 54 20 50 34 L50 40 H14 Z" fill="url(#bhair)"/><path d="M14 30 C8 16 22 6 32 6 C42 6 56 16 50 30 L50 36 H14 Z" fill="#fff" opacity=".55"/><circle cx="32" cy="30" r="13" fill="#ffd9c2"/><path d="M19 30 C18 20 26 13 32 13 C38 13 46 20 45 30 C46 18 38 10 32 10 C26 10 18 18 19 30 Z" fill="url(#bhair)"/><circle cx="27" cy="30" r="2.2" fill="#8a5a44"/><circle cx="37" cy="30" r="2.2" fill="#8a5a44"/><circle cx="27" cy="31" r="1" fill="#fff"/><circle cx="37" cy="31" r="1" fill="#fff"/><path d="M29 36 c2 1.4 4 1.4 6 0" stroke="#c46a8a" stroke-width="1.4" fill="none" stroke-linecap="round"/><path d="M27 25 q5 -3 10 0" stroke="#c46a8a" stroke-width="1.2" fill="none" opacity=".7"/><path d="M10 52 C14 42 22 36 32 36 C42 36 50 42 54 52 Z" fill="#fff" stroke="#f2d3e2" stroke-width="1.5"/><path d="M18 44 l4 6 m8 -9 l0 8 m8 -5 l4 6" stroke="#fbe3ee" stroke-width="2" opacity=".8"/><circle cx="14" cy="36" r="2.4" fill="#f7a8c8"/><circle cx="50" cy="36" r="2.4" fill="#f7a8c8"/></svg>
</button>
<script>
var FC_HELPER_AVATAR = '<?=htmlspecialchars(json_read(DATA_DIR . "/ai-config.json")['assistant_avatar'] ?? '', ENT_QUOTES)?>';
if (FC_HELPER_AVATAR) {
  ['fcHelperAvatarWin','fcHelperAvatarImgFab'].forEach(function(id) {
    var img = document.getElementById(id);
    if (img) { img.src = FC_HELPER_AVATAR; img.style.display = 'block'; }
  });
  var svg1 = document.getElementById('fcHelperAvatarSvgWin'), svg2 = document.getElementById('fcHelperAvatarSvgFab');
  if (svg1) svg1.style.display = 'none';
  if (svg2) svg2.style.display = 'none';
}
var FC_HELPER = {
  open: false,
  mode: 'chat',  // chat | copilot
  history: [],
  themes: ['default', 'dark', 'fresh', 'jade', 'bride'],
  themeNames: { 'default': '默认', 'dark': '暗夜', 'fresh': '清新', 'jade': '玉石', 'bride': '花嫁' },
  suggestions: ['怎么发布一篇文章？','公司知识库里有什么？','如何批量导入文章？','写个公众号标题','看看运营数据','怎么配置微信公众号？','如何添加一个表单？','SEO 标题怎么批量设置？','健康检测怎么用？','去管理线索','生态市场有什么技能？'],
  // Copilot 模式：按当前页面注入上下文建议
  pageHints: {
    'dashboard':   ['生成 AI 洞察','看看收入趋势','检查月目标进度'],
    'crm':         ['看看公海线索','跟进高意向线索','给线索打标签'],
    'cdp':         ['生成分群','自动打标签','看看 RFM 分层'],
    'automation':  ['新建自动化流程','用 AI 生成流程','看流程漏斗'],
    'canvas':      ['用 AI 生成流程','加一个 A/B 分流','看画布全屏'],
    'article-edit':['AI 润色','AI 续写','一键复用成社媒'],
    'forms':       ['用 AI 生成表单','加条件逻辑字段','看提交统计'],
    'email':       ['打开 Newsletter 编辑器','发测试邮件','看打开率'],
    'segments':    ['从筛选创建分群','给分群打标签','推送到人群激活'],
    'seo-center':  ['批量设置 SEO','看重定向','站点验证'],
    'studio':      ['打开画布','看 Flow 运行','看 Loop 沙盘'],
    'marketplace': ['浏览技能','看看贡献推荐','开发者文档'],
    'inbox':       ['看未读消息','统一收件箱','转线索'],
  },
  copilotLabel: '🧭 Copilot 模式'
};
function fcHelperCurrentPage() {
  var path = location.pathname.replace(/^\/(xmp|admin)\//,'').replace(/^\/+/,'').replace(/^manage-/,'').replace(/\.php$/,'').split('?')[0];
  if (path.indexOf('article-edit') > -1) return 'article-edit';
  if (path.indexOf('crm-lead-detail') > -1) return 'crm';
  if (path.indexOf('customer-detail') > -1) return 'crm';
  if (path.indexOf('profile-detail') > -1) return 'cdp';
  return path || 'dashboard';
}
function fcHelperToggleMode() {
  FC_HELPER.mode = FC_HELPER.mode === 'chat' ? 'copilot' : 'chat';
  try { localStorage.setItem('fc_helper_mode', FC_HELPER.mode); } catch(e) {}
  var btn = document.getElementById('fcModeBtn');
  if (btn) btn.textContent = FC_HELPER.mode === 'copilot' ? '💬 聊天' : '🧭 Copilot';
  var win = document.getElementById('fcHelperWin');
  win.classList.toggle('copilot', FC_HELPER.mode === 'copilot');
  if (FC_HELPER.mode === 'copilot') fcCopilotRender();
  fcToast(FC_HELPER.mode === 'copilot' ? '已切换 Copilot 模式：根据当前页面实时给建议' : '已切回聊天模式');
}
function fcCopilotRender() {
  var body = document.getElementById('fcHelperBody');
  var page = fcHelperCurrentPage();
  var hints = FC_HELPER.pageHints[page] || ['生成 AI 洞察','去管理线索','看看运营数据'];
  var html = '<div class="fc-cop-banner">🧭 检测到你在 <b>' + fcEscape(page) + '</b> 页面，OFOR 建议：</div>';
  html += hints.map(function(h) {
    return '<div class="fc-cop-item" onclick="fcHelperAsk(\'' + h.replace(/'/g,"\\'") + '\')">→ ' + fcEscape(h) + '</div>';
  }).join('');
  html += '<div class="fc-cop-foot">点建议直接执行 · 切回聊天模式继续对话</div>';
  body.innerHTML = html;
  document.getElementById('fcHelperSuggest').innerHTML = '';
  document.getElementById('fcHelperInput').style.display = 'none';
  document.getElementById('fcHelperBtn').style.display = 'none';
}
function fcHelperChatModeRestore() {
  document.getElementById('fcHelperInput').style.display = '';
  document.getElementById('fcHelperBtn').style.display = '';
}
// 小助手皮肤
function fcHelperApplyTheme(t) {
  var win = document.getElementById('fcHelperWin');
  if (!t || FC_HELPER.themes.indexOf(t) < 0) return;
  win.setAttribute('data-helper-theme', t);
  try { localStorage.setItem('fc_helper_theme', t); } catch(e) {}
  var btn = win.querySelector('.theme-btn');
  if (btn) btn.title = '皮肤：' + (FC_HELPER.themeNames[t] || t);
}
function fcHelperCycleTheme() {
  var win = document.getElementById('fcHelperWin');
  var cur = win.getAttribute('data-helper-theme') || 'default';
  var i = FC_HELPER.themes.indexOf(cur);
  var next = FC_HELPER.themes[(i + 1) % FC_HELPER.themes.length];
  fcHelperApplyTheme(next);
  fcToast('小助手皮肤已切换为「' + (FC_HELPER.themeNames[next] || next) + '」');
}
// 初始化皮肤
(function(){
  try {
    var t = localStorage.getItem('fc_helper_theme') || 'default';
    fcHelperApplyTheme(t);
    var m = localStorage.getItem('fc_helper_mode');
    if (m === 'copilot') { FC_HELPER.mode = 'copilot'; var mb = document.getElementById('fcModeBtn'); if (mb) mb.textContent = '💬 聊天'; }
  } catch(e) {}
})();
function fcHelperReset() {
  var doReset = function() {
    fetch('/api/assistant?action=reset', { method: 'POST' }).catch(function() {});
    document.getElementById('fcHelperBody').innerHTML = '';
    FC_HELPER.open = true;
    fcHelperBoot();
  };
  if (window.ofConfirm) {
    ofConfirm({ title: '清空对话', message: '清空当前对话记录，开始新会话？', okText: '清空' }).then(function(ok){ if (ok) doReset(); });
  } else if (confirm('清空当前对话记录，开始新会话？')) doReset();
}
function fcHelperToggle(force) {
  var win = document.getElementById('fcHelperWin');
  var open = (typeof force === 'boolean') ? force : !FC_HELPER.open;
  FC_HELPER.open = open;
  win.classList.toggle('open', open);
  if (window.OFWaifu) OFWaifu.onChatToggle(open);
  try { localStorage.setItem('fc_helper_open', open ? '1' : '0'); } catch(e) {}
  if (open && !document.getElementById('fcHelperBody').innerHTML) fcHelperBoot();
  if (open && FC_HELPER.mode === 'chat') { fcHelperChatModeRestore(); setTimeout(function(){ document.getElementById('fcHelperInput').focus(); }, 100); }
  if (open && FC_HELPER.mode === 'copilot') fcCopilotRender();
}
// 记住上次打开状态（常驻体验）
(function(){
  try { if (localStorage.getItem('fc_helper_open') === '1') fcHelperToggle(true); } catch(e) {}
})();
function fcHelperBoot() {
  var body = document.getElementById('fcHelperBody');
  var greet = '嗨，我是「OFOR」✨ 后台小助手！\n\n有什么不会用的地方尽管问我，比如：\n• 怎么发布一篇文章\n• 如何配置微信公众号\n• 怎么批量导入 100 篇旧文章\n• 健康检测 / SEO 工具怎么用\n\n也可以让我帮你写标题、摘要或文案～';
  body.innerHTML = fcMsgHtml('bot', greet);
  renderSuggestions();
}
function fcMsgHtml(role, text) {
  return '<div class="fc-msg ' + role + '">' + fcEscape(text).replace(/\n/g, '<br>') + '</div>';
}
function fcEscape(s) {
  return String(s == null ? '' : s).replace(/[&<>"']/g, function(c) {
    return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c];
  });
}
// 确认创建自动化：必须显式确认 + CSRF，落库默认停用（不允许草率上线）
function fcConfirmFlow(btn) {
  var fid = btn.getAttribute('data-fc-confirm');
  var flow = (window.__fcFlows || {})[fid];
  if (!flow) return;
  var go = function () {
    btn.disabled = true;
    fetch('/api/assistant?action=confirm_flow', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ _csrf_token: window.OF_CSRF || '', flow: flow })
    }).then(function (r) { return r.json(); }).then(function (d) {
      btn.disabled = false;
      var body = document.getElementById('fcHelperBody');
      if (!body) return;
      if (d && d.ok) {
        body.insertAdjacentHTML('beforeend', fcMsgHtml('bot', '✅ 已创建自动化「' + (d.name || '') + '」（默认停用）。确认内容后再启用。'));
        body.insertAdjacentHTML('beforeend', '<div class="fc-msg-acts"><a class="fc-act-btn" href="' + fcEscape(d.manage_url || '/automation?tab=flows') + '">去自动化流程管理 →</a></div>');
      } else {
        body.insertAdjacentHTML('beforeend', fcMsgHtml('bot', '😅 创建失败：' + ((d && d.error) || '未知错误')));
      }
      body.scrollTop = body.scrollHeight;
    }).catch(function () { btn.disabled = false; });
  };
  if (window.ofConfirm) {
    window.ofConfirm({
      title: '创建自动化流程',
      message: '将创建「' + (flow.name || '未命名') + '」，默认停用，需你在自动化流程里确认后再启用。',
      okText: '确认创建'
    }).then(function (ok) { if (ok) go(); });
  } else if (window.confirm('确认创建该自动化流程（默认停用）？')) {
    go();
  }
}
document.addEventListener('click', function (ev) {
  var t = ev.target && ev.target.closest ? ev.target : null;
  if (!t) return;
  var cbtn = t.closest('[data-fc-confirm]');
  if (cbtn) { fcConfirmFlow(cbtn); return; }
  var kbtn = t.closest('[data-fc-canvas]');
  if (kbtn && window.ofAgentOpen) {
    window.ofAgentOpen({ intent: kbtn.getAttribute('data-fc-canvas') || '' });
  }
});
function renderSuggestions() {
  var box = document.getElementById('fcHelperSuggest');
  box.innerHTML = FC_HELPER.suggestions.slice(0, 4).map(function(s) {
    return '<button onclick="fcHelperAsk(\'' + s.replace(/'/g,"\\'") + '\')">' + s + '</button>';
  }).join('');
}
function fcHelperAsk(q) {
  document.getElementById('fcHelperInput').value = q;
  fcHelperSend();
}
function fcHelperSend() {
  var input = document.getElementById('fcHelperInput');
  var msg = input.value.trim();
  if (!msg) return;
  var body = document.getElementById('fcHelperBody');
  body.insertAdjacentHTML('beforeend', fcMsgHtml('user', msg));
  body.scrollTop = body.scrollHeight;
  input.value = '';
  document.getElementById('fcHelperBtn').disabled = true;
  if (window.OFWaifu) OFWaifu.onSend();
  var thinking = '<div class="fc-msg bot" id="fcThinking"><span class="thinking">OFOR正在思考…</span></div>';
  body.insertAdjacentHTML('beforeend', thinking);
  body.scrollTop = body.scrollHeight;
  fetch('/api/assistant', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ message: msg })
  }).then(function(r) { return r.json(); }).then(function(d) {
    var t = document.getElementById('fcThinking');
    if (t) t.remove();
    if (d.ok) {
      var replyHtml = fcMsgHtml('bot', d.reply || '（没有回复）');
      if (d.actions && d.actions.length) {
        replyHtml = replyHtml.slice(0, -5) + '<div class="fc-msg-acts">' +
          (d.actions || []).map(function(a) {
            if (a.kind === 'confirm_flow') {
              window.__fcFlows = window.__fcFlows || {};
              var fid = 'f' + Date.now() + '_' + Math.floor(Math.random() * 1e6);
              window.__fcFlows[fid] = a.flow;
              return '<button type="button" class="fc-act-btn" data-fc-confirm="' + fid + '" title="' + fcEscape(a.summary || '') + '">' + fcEscape(a.icon || '') + ' ' + fcEscape(a.label) + '</button>';
            }
            if (a.kind === 'agent_canvas') {
              return '<button type="button" class="fc-act-btn" data-fc-canvas="' + fcEscape(a.intent || '') + '">' + fcEscape(a.icon || '') + ' ' + fcEscape(a.label) + '</button>';
            }
            return '<a href="' + fcEscape(a.url) + '" class="fc-act-btn">' + fcEscape(a.icon || '') + ' ' + fcEscape(a.label) + ' →</a>';
          }).join('') + '</div></div>';
      }
      if (d.sources && d.sources.length) {
        replyHtml = replyHtml.slice(0, -5) + '<div class="fc-msg-sources">📚 参考：' +
          d.sources.map(function(s) { return fcEscape(s.title); }).join(' · ') + '</div></div>';
      }
      if (d.skill && d.skill.title) {
        replyHtml = replyHtml.slice(0, -5) + '<div class="fc-msg-skill">⚡ 已调用技能「' + fcEscape(d.skill.title) + '」辅助回答</div></div>';
      }
      body.insertAdjacentHTML('beforeend', replyHtml);
      if (window.OFWaifu) OFWaifu.onReceive();
    } else {
      body.insertAdjacentHTML('beforeend', fcMsgHtml('bot', '😅 ' + (d.error || '出错了，稍后再试')));
      if (window.OFWaifu) OFWaifu.onError();
    }
    body.scrollTop = body.scrollHeight;
    document.getElementById('fcHelperBtn').disabled = false;
    renderSuggestions();
  }).catch(function() {
    var t = document.getElementById('fcThinking');
    if (t) t.remove();
    body.insertAdjacentHTML('beforeend', fcMsgHtml('bot', '😅 网络异常，请检查 AI 供应商配置'));
    if (window.OFWaifu) OFWaifu.onError();
    document.getElementById('fcHelperBtn').disabled = false;
  });
}
</script>
<!-- ═══ 全局命令面板 (Ctrl+K) ═══ -->
<style>
  .fc-palette{position:fixed;inset:0;z-index:9995;background:rgba(20,18,25,.45);backdrop-filter:blur(3px);display:none;align-items:flex-start;justify-content:center;padding-top:14vh}
  .fc-palette.open{display:flex}
  .fc-palette-box{width:620px;max-width:calc(100vw - 40px);background:var(--surface-strong);border:1px solid var(--border);border-radius:16px;box-shadow:var(--shadow);overflow:hidden;animation:fcPalIn .16s}
  @keyframes fcPalIn{from{opacity:0;transform:translateY(-8px) scale(.98)}to{opacity:1;transform:none}}
  .fc-palette input{width:100%;padding:18px 20px;font-size:16px;border:none;outline:none;background:transparent;color:var(--fg);font-family:var(--font-body)}
  .fc-palette .pal-hint{padding:0 20px 10px;font-size:var(--fs-xs);color:var(--faint);display:flex;gap:14px}
  .fc-palette .pal-hint kbd{background:var(--hover);border-radius:4px;padding:1px 5px;font-size:var(--fs-xs);font-family:var(--font-mono)}
  .fc-palette-list{max-height:52vh;overflow-y:auto;border-top:1px solid var(--border);padding:8px}
  .fc-palette-item{display:flex;align-items:center;gap:12px;padding:9px 12px;border-radius:10px;cursor:pointer;font-size:var(--fs-lg)}
  .fc-palette-item .p-ic{font-size:18px;width:26px;text-align:center}
  .fc-palette-item .p-sec{font-size:var(--fs-xs);color:var(--faint);margin-left:auto;white-space:nowrap;padding-left:12px}
  .fc-palette-item.sel{background:var(--accent-soft)}
  .fc-palette-empty{padding:28px;text-align:center;color:var(--faint);font-size:var(--fs-lg)}
  .fc-palette-grp{font-size:var(--fs-xs);color:var(--faint);padding:10px 14px 4px;font-weight:600}
</style>
<div class="fc-palette" id="fcPalette">
  <div class="fc-palette-box">
    <input id="fcPaletteInput" placeholder="搜索页面、文章、落地页、Offer、战役、MFlow 任务、客户、Flow…（⌘K）" autocomplete="off">
    <div class="pal-hint"><span>⌨️ 搜页面或实时对象 · 回车直达或右侧抽屉打开</span><span style="margin-left:auto">ESC 关闭</span></div>
    <div class="fc-palette-list" id="fcPaletteList"></div>
  </div>
</div>
<!-- V2：连接本地强 Agent（MCP & API）全局滑出工作台 -->
<div id="ofAgentConnectWrap" style="display:none;position:fixed;inset:0;z-index:10020;background:rgba(15,23,42,.45);backdrop-filter:blur(2px)" onclick="if(event.target===this)window.ofCloseAgentConnect()">
  <aside id="ofAgentConnectPanel" style="position:absolute;top:0;right:0;bottom:0;width:min(560px,95vw);background:var(--surface);border-left:1px solid var(--border);box-shadow:var(--shadow);display:flex;flex-direction:column;overflow:hidden">
    <div style="display:flex;align-items:center;justify-content:space-between;gap:10px;padding:16px 20px;border-bottom:1px solid var(--border)">
      <div>
        <div style="font-weight:800;font-size:16px">🔌 连接本地强 Agent（MCP & API）</div>
        <div class="text-xs text-muted">不重造弱智内置聊天框——把 OpenFlow 全量业务能力通过安全 MCP 交给你的 Claude Code / Cursor / Codex / Antigravity</div>
      </div>
      <button type="button" class="btn btn-ghost btn-sm" onclick="window.ofCloseAgentConnect()">✕</button>
    </div>
    <div id="ofAgentConnectBody" style="flex:1;overflow:auto;padding:16px 20px;font-size:13px">加载中…</div>
  </aside>
</div>
<script>
(function(){
  var wrap = document.getElementById('ofAgentConnectWrap');
  var body = document.getElementById('ofAgentConnectBody');
  function esc(s){ return String(s==null?'':s).replace(/[&<>"']/g,function(c){return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c];}); }
  function renderConnect(d, issued){
    var h = '';
    h += '<div style="display:flex;gap:8px;flex-wrap:wrap;margin-bottom:14px">'
      + '<span class="badge badge-green">MCP 工具 ' + (d.total_mcp_tools||0) + ' 个</span>'
      + '<span class="badge badge-gray">待拍板提案 ' + (d.pending_decisions||0) + ' 条</span>'
      + '<span class="badge badge-gray mono">' + esc(d.mcp_endpoint||'') + '</span>'
      + '</div>';
    if (issued && issued.ok) {
      h += '<div style="border:1.5px solid var(--ok,#16a34a);border-radius:12px;padding:12px 14px;background:color-mix(in oklch,var(--ok,#16a34a) 8%,var(--surface));margin-bottom:14px">'
        + '<div style="font-weight:800;margin-bottom:6px">✅ 新令牌已签发（仅展示一次，请立即复制配置）</div>'
        + '<div class="text-xs text-muted" style="margin-bottom:8px">名称：' + esc(issued.name) + ' · 可用工具 ' + issued.visible_tools + ' 个 · 权限：<code>' + esc((issued.permissions||[]).join(',')) + '</code></div>';
      Object.keys(issued.client_configs||{}).forEach(function(ck){
        var c = issued.client_configs[ck];
        h += '<div style="margin-top:8px"><div style="display:flex;justify-content:space-between;align-items:center"><strong style="font-size:12px">' + esc(c.label) + '</strong>'
          + '<button type="button" class="btn btn-ghost btn-sm" onclick="navigator.clipboard&&navigator.clipboard.writeText(this.nextElementSibling.textContent).then(function(){window.fcToast&&fcToast(\'已复制配置\',\'success\')})">复制</button>'
          + '<pre style="display:none">' + esc(c.snippet) + '</pre></div>'
          + '<pre style="margin:4px 0 0;padding:8px;border-radius:8px;background:var(--surface-2);font-size:11px;overflow:auto;border:1px solid var(--border)">' + esc(c.snippet) + '</pre></div>';
      });
      h += '</div>';
    }
    h += '<div style="border:1px solid var(--border);border-radius:12px;padding:14px;margin-bottom:14px">'
      + '<div style="font-weight:800;margin-bottom:8px">① 一键签发最小权限 Agent 令牌</div>'
      + '<div style="display:flex;gap:8px;flex-wrap:wrap;margin-bottom:8px">'
      + '<input id="ofAcName" placeholder="给这台设备起个名（如：MacBook Claude Code）" style="flex:1;min-width:180px;height:36px;padding:0 10px;border:1px solid var(--border);border-radius:8px;background:var(--surface-2);color:var(--fg)">'
      + '<select id="ofAcPreset" style="height:36px;padding:0 10px;border:1px solid var(--border);border-radius:8px;background:var(--surface-2);color:var(--fg)">';
    (d.presets||[]).forEach(function(p){
      h += '<option value="' + esc(p.id) + '">' + esc(p.label) + '</option>';
    });
    h += '</select><button type="button" class="btn btn-primary btn-sm" onclick="window.__ofIssueAgentToken()">签发并生成配置</button></div>'
      + '<div class="text-xs text-muted">推荐选「受控运营助手」：本地强 Agent 可读全站数据并提交提案，但所有发信/发券/发布必须经你在拍板台确认。</div>'
      + '</div>';
    h += '<div style="border:1px solid var(--border);border-radius:12px;padding:14px;margin-bottom:14px">'
      + '<div style="font-weight:800;margin-bottom:8px">② 线上 Web × 本地强 Agent 黄金分工边界</div>';
    (d.boundary_matrix||[]).forEach(function(b){
      h += '<div style="padding:7px 0;border-top:1px dashed var(--border)"><div style="display:flex;justify-content:space-between;gap:8px;flex-wrap:wrap"><strong>' + esc(b.task) + '</strong><span class="badge badge-gray">' + esc(b.where) + '</span></div>'
        + '<div class="text-xs text-muted" style="margin-top:2px">' + esc(b.why) + '</div></div>';
    });
    h += '</div>';
    h += '<div style="border:1px solid var(--border);border-radius:12px;padding:14px;margin-bottom:14px">'
      + '<div style="font-weight:800;margin-bottom:8px">③ 已连接令牌（' + (d.tokens||[]).length + '）</div>';
    if (!(d.tokens||[]).length) {
      h += '<div class="text-xs text-muted">暂未签发本地 Agent 令牌，点击上方「签发并生成配置」即可 1 分钟接通。</div>';
    } else {
      (d.tokens||[]).slice(0,8).forEach(function(t){
        h += '<div style="display:flex;justify-content:space-between;align-items:center;gap:8px;padding:7px 0;border-top:1px dashed var(--border)">'
          + '<div><strong>' + esc(t.name) + '</strong> <code style="font-size:11px">' + esc(t.key_prefix) + '</code><div class="text-xs text-muted">权限：' + esc((t.permissions||[]).join(',')) + ' · 可用 ' + t.visible_tools + ' 工具 · 调用 ' + t.request_count + ' 次</div></div>'
          + '<button type="button" class="btn btn-ghost btn-sm" style="color:var(--danger)" onclick="window.__ofRevokeAgentToken(\'' + esc(t.id) + '\')">吊销</button></div>';
      });
    }
    h += '</div>';
    h += '<div style="border:1px solid var(--border);border-radius:12px;padding:14px">'
      + '<div style="font-weight:800;margin-bottom:8px">④ 最近外部 Agent MCP 调用审计（' + (d.recent_audit||[]).length + '）</div>';
    if (!(d.recent_audit||[]).length) {
      h += '<div class="text-xs text-muted">暂无外部 Agent 调用记录。</div>';
    } else {
      (d.recent_audit||[]).slice(0,8).forEach(function(a){
        h += '<div class="text-xs" style="padding:6px 0;border-top:1px dashed var(--border)"><span class="mono text-muted">' + esc(a.time) + '</span> · <strong>' + esc(a.action) + '</strong> · ' + esc(a.user) + '</div>';
      });
    }
    h += '</div>';
    body.innerHTML = h;
  }
  function loadConnect(issued){
    fetch('/api/agent-connect.php?action=status', {credentials:'include'}).then(function(r){return r.json();}).then(function(d){
      if(!d.ok){ body.innerHTML = '<div class="text-sm text-muted">加载失败：' + esc(d.error||'') + '</div>'; return; }
      renderConnect(d, issued||null);
    }).catch(function(){ body.innerHTML = '<div class="text-sm text-muted">网络异常</div>'; });
  }
  window.ofOpenAgentConnect = function(){ if(!wrap)return; wrap.style.display='block'; body.innerHTML='正在读取 MCP 与令牌状态…'; loadConnect(); };
  window.ofCloseAgentConnect = function(){ if(wrap) wrap.style.display='none'; };
  window.__ofIssueAgentToken = function(){
    var nm = (document.getElementById('ofAcName')||{}).value || '';
    var pr = (document.getElementById('ofAcPreset')||{}).value || 'ops_proposer';
    fetch('/api/agent-connect.php?action=issue', {
      method:'POST', credentials:'include', headers:{'Content-Type':'application/json'},
      body: JSON.stringify({_csrf_token: window.OF_CSRF || '', name: nm, preset: pr, expire_days: 90})
    }).then(function(r){return r.json();}).then(function(res){ loadConnect(res); });
  };
  window.__ofRevokeAgentToken = function(kid){
    fetch('/api/agent-connect.php?action=revoke', {
      method:'POST', credentials:'include', headers:{'Content-Type':'application/json'},
      body: JSON.stringify({_csrf_token: window.OF_CSRF || '', key_id: kid})
    }).then(function(){ loadConnect(); });
  };
})();
</script>
<script>
var FC_PALETTE_ITEMS = <?=json_encode(cp_items(), JSON_UNESCAPED_UNICODE)?>;
(function(){
  var box = document.getElementById('fcPalette');
  var input = document.getElementById('fcPaletteInput');
  var list = document.getElementById('fcPaletteList');
  var items = [], sel = -1, allItems = FC_PALETTE_ITEMS || [];
  var RECENT_KEY = 'of_pal_recent';

  /* ── 最近使用 ── */
  function getRecent(){ try { return JSON.parse(localStorage.getItem(RECENT_KEY) || '[]'); } catch(e){ return []; } }
  function pushRecent(it){
    if (!it.url) return;
    try {
      var r = getRecent().filter(function(u){ return u !== it.url; });
      r.unshift(it.url); r = r.slice(0, 5);
      localStorage.setItem(RECENT_KEY, JSON.stringify(r));
    } catch(e){}
  }
  function recentItems(){
    var urls = getRecent(), out = [];
    urls.forEach(function(u){
      var it = allItems.find(function(x){ return x.url === u; });
      if (it) out.push(Object.assign({}, it, {section: '🕘 最近使用'}));
    });
    return out;
  }

  /* ── 动作执行（不跳页，原地完成 + toast 反馈）── */
  function runAction(it){
    close();
    switch (it.action) {
      case 'theme':
        if (window.fcToggleTheme) fcToggleTheme();
        var dark = document.documentElement.getAttribute('data-theme') === 'dark';
        if (window.fcToast) fcToast(dark ? '🌙 已切到深色' : '☀️ 已切到浅色', 'success');
        break;
      case 'copy-site':
        var url = <?=json_encode(rtrim(site_config_get('site_url', ''), '/') ?: '')?> || location.origin;
        navigator.clipboard && navigator.clipboard.writeText(url).then(function(){
          if (window.fcToast) fcToast('🔗 已复制：' + url, 'success');
        });
        break;
      case 'purge-cache':
        if (window.fcToast) fcToast('☁️ 正在清理缓存…');
        fetch('/admin/cloudflare.php?purge=1&csrf_token=' + encodeURIComponent(window.OF_CSRF || ''), { credentials: 'same-origin' })
          .then(function(r){ if (window.fcToast) fcToast(r.ok ? '☁️ 缓存已清理' : '清理失败（' + r.status + '）', r.ok ? 'success' : 'error'); })
          .catch(function(){ if (window.fcToast) fcToast('清理请求失败', 'error'); });
        break;
      case 'ask':
        if (window.fcHelperToggle) {
          fcHelperToggle(true);
          var ta = document.getElementById('fcHelperInput');
          if (ta) { ta.value = it.query || ''; }
          setTimeout(function(){ if (window.fcHelperSend && ta && ta.value.trim()) fcHelperSend(); }, 350);
        }
        break;
    }
  }

  function exec(it){
    if (!it) return;
    if (it.drawer_kind && it.drawer_id && window.ofOpenDrawer) {
      close();
      window.ofOpenDrawer(it.drawer_kind, { id: it.drawer_id });
      return;
    }
    if (it.action === 'agent-connect') { close(); window.ofOpenAgentConnect && window.ofOpenAgentConnect(); return; }
    if (it.action) { if (it.action === 'ask') it.query = input.value.trim(); runAction(it); return; }
    if (it.url) { pushRecent(it); location.href = it.url; }
  }

  var liveItems = [], liveTimer = null;
  function fetchLive(q){
    if (liveTimer) clearTimeout(liveTimer);
    if (!q || q.length < 1) { liveItems = []; return; }
    liveTimer = setTimeout(function(){
      fetch('/api/palette-search.php?q=' + encodeURIComponent(q) + '&limit=8', { credentials: 'include' })
        .then(function(r){ return r.json(); })
        .then(function(d){
          if (d && d.ok && input.value.trim().toLowerCase() === q) {
            liveItems = d.items || [];
            render(true);
          }
        }).catch(function(){});
    }, 160);
  }

  function open(){ box.classList.add('open'); input.value=''; liveItems=[]; render(); input.focus(); }
  function close(){ box.classList.remove('open'); }

  function render(skipFetch){
    var q = input.value.trim().toLowerCase();
    if (!skipFetch) fetchLive(q);
    if (q) {
      var scored = [];
      allItems.forEach(function(it, idx){
        var label = (it.label||'').toLowerCase();
        var kw = (it.keywords||'').toLowerCase();
        var hay = label + ' ' + kw + ' ' + (it.section||'').toLowerCase();
        var s = 0;
        if (label === q) s = 100;
        else if (label.indexOf(q) === 0) s = 60;
        else if (label.indexOf(q) >= 0) s = 40;
        else if (kw.indexOf(q) >= 0) s = 25;
        else if (hay.indexOf(q) >= 0) s = 12;
        else if (q.length >= 2) {
          var all = true;
          for (var i=0;i<q.length;i++){ if (hay.indexOf(q[i])<0){ all=false; break; } }
          if (all) s = 5;
        }
        if (s > 0) scored.push({ s: s, w: (it.weight||0), i: idx, it: it });
      });
      scored.sort(function(a,b){ return (b.s - a.s) || (a.w - b.w) || (a.i - b.i); });
      items = liveItems.concat(scored.slice(0, 10).map(function(r){ return r.it; }));
      items.push({ label: '🔌 连接本地强 Agent（MCP 令牌与配置）', icon: '🔌', section: '🤖 本地 Agent', action: 'agent-connect', url: '' });
      items.push({ label: '让 AI 助手处理「' + input.value.trim() + '」', icon: '✨', section: '🤖 AI', action: 'ask', url: '' });
    } else {
      var rec = recentItems();
      var acts = [{ label: '🔌 连接本地强 Agent（Claude / Cursor / Codex MCP）', icon: '🔌', section: '⚡ 快捷动作', action: 'agent-connect', url: '' }]
        .concat(allItems.filter(function(it){ return it.section.indexOf('快捷动作') >= 0; }));
      items = rec.concat(acts).concat(allItems.filter(function(it){ return it.section.indexOf('快捷动作') < 0; })).slice(0, 15);
    }
    sel = items.length ? 0 : -1;
    var html = '', lastSec = '';
    for (var i=0;i<items.length;i++){
      var it = items[i];
      var sec = it.section || '';
      if (sec !== lastSec){ html += '<div class="fc-palette-grp">' + fcEscape(sec) + '</div>'; lastSec = sec; }
      var rightTag = it.drawer_kind ? ('抽屉预览 · ' + (it.sub||'')) : (it.action ? (it.action === 'ask' ? 'AI 执行' : '直接执行') : (it.sub || it.url));
      html += '<div class="fc-palette-item" data-i="' + i + '">' +
        '<span class="p-ic">' + (it.icon||'') + '</span><span>' + fcEscape(it.label) + '</span>' +
        '<span class="p-sec">' + fcEscape(rightTag) + '</span></div>';
    }
    list.innerHTML = html || '<div class="fc-palette-empty">没有找到匹配的功能</div>';
    var els = list.querySelectorAll('.fc-palette-item');
    els.forEach(function(el){
      el.addEventListener('click', function(){ exec(items[parseInt(el.dataset.i, 10)]); });
    });
    if (els[sel]) els[sel].classList.add('sel');
  }
  document.addEventListener('keydown', function(e){
    if ((e.metaKey || e.ctrlKey) && e.key.toLowerCase() === 'k'){ e.preventDefault(); box.classList.contains('open') ? close() : open(); }
    if (!box.classList.contains('open')) return;
    if (e.key === 'Escape'){ e.preventDefault(); close(); return; }
    if (e.key === 'ArrowDown'){ e.preventDefault(); sel = Math.min(sel+1, items.length-1); mark(); return; }
    if (e.key === 'ArrowUp'){ e.preventDefault(); sel = Math.max(sel-1, 0); mark(); return; }
    if (e.key === 'Enter' && sel >= 0 && items[sel]){ e.preventDefault(); exec(items[sel]); }
  });
  function mark(){
    var els = list.querySelectorAll('.fc-palette-item');
    els.forEach(function(el, i){ el.classList.toggle('sel', i===sel); });
  }
  input.addEventListener('input', render);
  box.addEventListener('click', function(e){ if (e.target === box) close(); });
})();
</script>
<script src="/assets/admin-ui.js?v=<?= OF_ADMIN_UI_VER ?>"></script>
<script src="/assets/admin-ai-kit.js?v=<?= OF_ADMIN_UI_VER ?>"></script>
<script>window.OF_WAIFU_CONFIG = { default: <?=json_encode(site_config_get('waifu_model', 'rice'))?>, mode: <?=json_encode(site_config_get('waifu_mode', '2d'))?>, ver: <?=json_encode(site_config_get('waifu_model_ver', '0'))?> };</script>
<script src="/assets/admin-waifu.js?v=<?= OF_ADMIN_UI_VER ?>"></script>
</body></html>
<?php }

function paginate(array $items, int $page = 1, int $perPage = 50): array {
    $total = count($items);
    $maxPage = max(1, ceil($total / $perPage));
    $page = max(1, min($page, $maxPage));
    $offset = ($page - 1) * $perPage;
    return [
        'items' => array_slice($items, $offset, $perPage),
        'page' => $page,
        'perPage' => $perPage,
        'total' => $total,
        'maxPage' => $maxPage,
        'offset' => $offset,
    ];
}

function pagination_html(array $pag, string $urlBase): string {
    $html = '<div class="pagination"><span class="info">共 ' . $pag['total'] . ' 条</span>';
    if ($pag['maxPage'] <= 1) return $html . '</div>';

    $prev = $pag['page'] > 1 ? '<a href="' . $urlBase . '&page=' . ($pag['page'] - 1) . '">‹ 上一页</a>' : '<span class="disabled">‹ 上一页</span>';
    $next = $pag['page'] < $pag['maxPage'] ? '<a href="' . $urlBase . '&page=' . ($pag['page'] + 1) . '">下一页 ›</a>' : '<span class="disabled">下一页 ›</span>';
    $html .= $prev;

    $start = max(1, $pag['page'] - 2);
    $end = min($pag['maxPage'], $pag['page'] + 2);
    if ($start > 1) $html .= '<a href="' . $urlBase . '&page=1">1</a>' . ($start > 2 ? '<span>…</span>' : '');
    for ($i = $start; $i <= $end; $i++) {
        $html .= $i === $pag['page'] ? '<span class="active">' . $i . '</span>' : '<a href="' . $urlBase . '&page=' . $i . '">' . $i . '</a>';
    }
    if ($end < $pag['maxPage']) $html .= ($end < $pag['maxPage'] - 1 ? '<span>…</span>' : '') . '<a href="' . $urlBase . '&page=' . $pag['maxPage'] . '">' . $pag['maxPage'] . '</a>';
    $html .= $next . '</div>';
    return $html;
}

function flash(string $type, string $text, array $extra = []): void {
    $_SESSION['_flash'] = array_merge(['type' => $type, 'text' => $text], $extra);
}

/**
 * 读取本次 flash 附带的扩展数据（如 created_slug / penny_result），不消费；由 admin_footer 统一清理。
 */
function flash_extra(string $key, mixed $default = null): mixed {
    if (!isset($_SESSION['_flash']) || !is_array($_SESSION['_flash'])) return $default;
    return $_SESSION['_flash'][$key] ?? $default;
}

/**
 * 工作区写操作统一 PRG 出口：成功 → flash 并 303 回当前页，避免刷新重复提交；错误/不可重定向时返回 false 原地展示。
 */
function admin_workspace_prg(string $type, string $message, array $extra = [], ?string $url = null): bool {
    if ($type === 'error' || $message === '') return false;
    if (PHP_SAPI === 'cli' || headers_sent()) return false;
    if (session_status() !== PHP_SESSION_ACTIVE) return false;
    if ($url === null) {
        $url = (string)($_SERVER['REQUEST_URI'] ?? '');
    }
    if ($url === '' || $url[0] !== '/' || str_starts_with($url, '//') || preg_match('/[\r\n]/', $url)) $url = '/';
    flash($type, $message, $extra);
    header('Location: ' . $url, true, 303);
    exit;
}

/**
 * 标准化「速览」抽屉触发器（D9）。
 * 列表页统一输出 data-of-drawer，由 admin_footer 的全局委托监听调用 window.ofOpenDrawer。
 */
function admin_drawer_trigger(string $kind, string $id, string $label = '👁 速览', string $class = 'btn btn-ghost btn-sm'): string {
    if ($kind === '' || $id === '') return '';
    return '<button type="button" class="' . htmlspecialchars($class, ENT_QUOTES) . '"'
        . ' data-of-drawer="' . htmlspecialchars($kind, ENT_QUOTES) . '"'
        . ' data-of-drawer-id="' . htmlspecialchars($id, ENT_QUOTES) . '">'
        . htmlspecialchars($label) . '</button>';
}

/**
 * HTML 转义输出辅助
 */
function h(mixed $value): string {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

/**
 * 表单 selected 状态辅助
 */
function selected(string $value, string $current): string {
    return $value === $current ? 'selected' : '';
}

// ─── Notifications ────────────────────────────
/**
 * 发送通知
 * @param string $type 类型
 * @param string $title 标题
 * @param string $message 内容
 * @param string $link 跳转链接
 * @param mixed $audience 受众：'all' 全部 / 角色数组 ['admin','marketing'] / 定向用户 'user:username' / 数组混排
 */
function notify(string $type, string $title, string $message, string $link = '', $audience = 'all'): void {
    if (preg_match('#^/?admin/([a-z0-9-]+)\.php(.*)$#i', $link, $m)) {
        if (!function_exists('admin_route_for')) require_once __DIR__ . '/../lib/AdminInventory.php';
        $link = admin_route_for($m[1]) . $m[2];
    }
    $n = json_read(DATA_DIR . '/notifications.json');
    $n['unread'][] = [
        'id' => 'notif_' . date('Ymd_His') . '_' . substr(bin2hex(random_bytes(4)), 0, 6),
        'type' => $type, // lead, submission, system, article, review
        'title' => $title,
        'message' => $message,
        'link' => $link,
        'audience' => is_array($audience) ? $audience : [$audience],
        'created_at' => date('Y-m-d H:i:s'),
        'read' => false,
    ];
    // Keep max 200 notifications
    if (count($n['unread']) > 200) $n['unread'] = array_slice($n['unread'], -200);
    json_write(DATA_DIR . '/notifications.json', $n);

    // 外部渠道通知（企业微信/飞书/WhatsApp）
    static $channelsLoaded = false;
    if (!$channelsLoaded) {
        $channelsLib = __DIR__ . '/../lib/NotifyChannels.php';
        if (file_exists($channelsLib)) require_once $channelsLib;
        $channelsLoaded = true;
    }
    if (function_exists('notify_channels_send')) {
        notify_channels_send($title, $message, $link);
    }
}

// 当前用户是否可见某条通知
function notif_visible_to(array $nn): bool {
    $aud = $nn['audience'] ?? ['all'];
    if (in_array('all', $aud)) return true;
    $role = $_SESSION['admin_role'] ?? '';
    $user = $_SESSION['admin_user'] ?? '';
    foreach ($aud as $a) {
        if ($a === $role) return true;
        if (strpos($a, 'user:') === 0 && substr($a, 5) === $user) return true;
    }
    return false;
}

function get_notifications(int $limit = 10): array {
    $n = json_read(DATA_DIR . '/notifications.json');
    $all = array_reverse($n['unread'] ?? []);
    $mine = array_values(array_filter($all, 'notif_visible_to'));
    return array_slice($mine, 0, $limit);
}

function get_unread_count(): int {
    $n = json_read(DATA_DIR . '/notifications.json');
    return count(array_filter($n['unread'] ?? [], fn($nn) => !$nn['read'] && notif_visible_to($nn)));
}

function mark_notifications_read(): void {
    $n = json_read(DATA_DIR . '/notifications.json');
    foreach ($n['unread'] as &$nn) $nn['read'] = true;
    json_write(DATA_DIR . '/notifications.json', $n);
}

// ─── Activity Log ─────────────────────────────
function log_activity(string $action, string $target_type, string $target_id, string $details = ''): void {
    $logFile = DATA_DIR . '/activity.json';
    $log = json_read($logFile);
    $log[] = [
        'time' => date('Y-m-d H:i:s'),
        'user' => $_SESSION['admin_user'] ?? 'system',
        'user_name' => $_SESSION['admin_name'] ?? 'System',
        'action' => $action,
        'target_type' => $target_type,
        'target_id' => $target_id,
        'details' => $details,
    ];
    if (count($log) > 500) $log = array_slice($log, -500);
    json_write($logFile, $log);
}

// ─── API 权限矩阵：统一入口执行───────────────
//
// 【为什么放在这里】所有 api/*.php 的第一行都是 require_once 本文件，
// 这是一道现成的统一关卡。在关卡里按脚本名查表，**92 个文件一个都不用动**，
// 也就不会有"漏改了一个"这种事——和当初 CSRF 收口到 require_login 是同一个套路。
//
// 【默认不改变现有行为】策略表里只有明确是后台工具的端点才是 admin（逐个核过
// 调用方，确认只有 admin/ 在调）；没列到的一律 public，也就是跟今天一模一样。
// 具体档位可在后台「API 权限矩阵」页逐个调整，不用改代码。
//
// 放在文件末尾是必需的：它依赖上面定义的 has_perm()，也需要 session 已开启。
if (PHP_SAPI !== 'cli') {
    $__ofScript = $_SERVER['SCRIPT_FILENAME'] ?? '';
    if ($__ofScript !== '' && basename(dirname((string)$__ofScript)) === 'api') {
        require_once __DIR__ . '/../lib/ApiPolicy.php';
        api_policy_guard((string)$__ofScript);
    }
    unset($__ofScript);
}

// ─── 前台 SEO 兜底：从请求最开始捕获整页 HTML，只补缺失的 canonical/description/og ───
// 以前在 of_head_assets() 里才 ob_start，页面先 echo 的 <title>/<meta> 收不到，
// 导致重复 description 与错误的 og:title 兜底。移到这里（全站第一个公共包含点）即可完整捕获。
// 后台（admin/ 目录脚本）与 /api 不介入；CLI（测试/脚本）不介入。
if (PHP_SAPI !== 'cli') {
    $__ofSeoUri = (string)($_SERVER['REQUEST_URI'] ?? '/');
    if (!of_is_admin_script() && !of_is_api_script() && !preg_match('#^/(xmp|admin|api)(/|$|\?)#', $__ofSeoUri)) {
        require_once __DIR__ . '/../includes/site-head.php';
        of_seo_bootstrap();
    }
    unset($__ofSeoUri);
}
