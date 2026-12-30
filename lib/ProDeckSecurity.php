<?php
declare(strict_types=1);
/**
 * ProDeck 安全治理、角色权限矩阵、设备绑定与内容防泄漏引擎
 *
 * 覆盖能力：
 *  1. 精细化多维度角色权限矩阵（super_admin / owner / editor / commenter / viewer / observer）
 *  2. 账号首次登录设备与浏览器绑定 + 更换设备/浏览器自动销毁当前登录权限（pd_device_bindings）
 *  3. 随机参数页面链接设备绑定（?_pdv=），分享到其他设备立即失效（pd_page_tokens）
 *  4. 增强分享限制策略（版本锁定/最新、过期时间、浏览次数上限、设备数限制、跨设备吊销、登录/口令、水印与防导出）
 *  5. 内容防导出（PDF/HTML/PNG）、防打印、防复制、防爬虫/抓取服务端+前端双重护盾
 */

/**
 * 返回 ProDeck 6 级角色与多维度权限矩阵定义（供权限校验与后台角色矩阵展示共用）。
 *
 * @return array<string,array<string,mixed>>
 */
function pd_role_matrix(): array {
    return [
        'super_admin' => [
            'label' => '超级管理员',
            'badge' => '超管',
            'rank' => 5,
            'description' => '拥有 ProDeck 所有维度的最高管理权限（项目管理、角色权限、账号与设备绑定、分享策略、安全审计、免除导出限制），不可被降级或锁死。',
            'caps' => [
                'view_content' => true,
                'view_history' => true,
                'comment' => true,
                'edit_dynamic' => true,
                'create_project' => true,
                'edit_meta' => true,
                'publish_version' => true,
                'rollback_version' => true,
                'delete_project' => true,
                'manage_collaborators' => true,
                'create_share' => true,
                'revoke_share' => true,
                'configure_security' => true,
                'manage_roles' => true,
                'manage_accounts' => true,
                'manage_devices' => true,
                'view_audit' => true,
                'allow_export' => true,
                'allow_print' => true,
                'allow_copy' => true,
                'allow_raw_open' => true,
            ],
        ],
        'owner' => [
            'label' => '项目管理员',
            'badge' => '项目管',
            'rank' => 4,
            'description' => '管理指定项目的内容发版、版本回滚、协作者分配、分享策略与安全限制，不含全局角色与设备治理。',
            'caps' => [
                'view_content' => true,
                'view_history' => true,
                'comment' => true,
                'edit_dynamic' => true,
                'create_project' => true,
                'edit_meta' => true,
                'publish_version' => true,
                'rollback_version' => true,
                'delete_project' => false,
                'manage_collaborators' => true,
                'create_share' => true,
                'revoke_share' => true,
                'configure_security' => true,
                'manage_roles' => false,
                'manage_accounts' => false,
                'manage_devices' => false,
                'view_audit' => false,
                'allow_export' => true,
                'allow_print' => true,
                'allow_copy' => true,
                'allow_raw_open' => true,
            ],
        ],
        'editor' => [
            'label' => '协作编辑者',
            'badge' => '编辑',
            'rank' => 3,
            'description' => '可编辑项目内容、发布新版本、切换版本、发表评论与生成分享链接，禁止删除项目与修改全局账号/设备。',
            'caps' => [
                'view_content' => true,
                'view_history' => true,
                'comment' => true,
                'edit_dynamic' => true,
                'create_project' => true,
                'edit_meta' => true,
                'publish_version' => true,
                'rollback_version' => true,
                'delete_project' => false,
                'manage_collaborators' => false,
                'create_share' => true,
                'revoke_share' => true,
                'configure_security' => false,
                'manage_roles' => false,
                'manage_accounts' => false,
                'manage_devices' => false,
                'view_audit' => false,
                'allow_export' => true,
                'allow_print' => true,
                'allow_copy' => true,
                'allow_raw_open' => true,
            ],
        ],
        'commenter' => [
            'label' => '批注协作者',
            'badge' => '协作者',
            'rank' => 2,
            'description' => '可浏览项目、发表评论与批注、勾选协作待办与提交表单，不能编辑正文或发版。',
            'caps' => [
                'view_content' => true,
                'view_history' => false,
                'comment' => true,
                'edit_dynamic' => false,
                'create_project' => false,
                'edit_meta' => false,
                'publish_version' => false,
                'rollback_version' => false,
                'delete_project' => false,
                'manage_collaborators' => false,
                'create_share' => false,
                'revoke_share' => false,
                'configure_security' => false,
                'manage_roles' => false,
                'manage_accounts' => false,
                'manage_devices' => false,
                'view_audit' => false,
                'allow_export' => false,
                'allow_print' => false,
                'allow_copy' => true,
                'allow_raw_open' => true,
            ],
        ],
        'viewer' => [
            'label' => '普通查看者',
            'badge' => '只读',
            'rank' => 1,
            'description' => '只读浏览授权项目（受项目或分享链接的内容防护策略约束），不能编辑或评论。',
            'caps' => [
                'view_content' => true,
                'view_history' => false,
                'comment' => false,
                'edit_dynamic' => false,
                'create_project' => false,
                'edit_meta' => false,
                'publish_version' => false,
                'rollback_version' => false,
                'delete_project' => false,
                'manage_collaborators' => false,
                'create_share' => false,
                'revoke_share' => false,
                'configure_security' => false,
                'manage_roles' => false,
                'manage_accounts' => false,
                'manage_devices' => false,
                'view_audit' => false,
                'allow_export' => false,
                'allow_print' => false,
                'allow_copy' => false,
                'allow_raw_open' => false,
            ],
        ],
        'observer' => [
            'label' => '观察员（高密只读）',
            'badge' => '观察员',
            'rank' => 1,
            'description' => '严格只读观察员：不可编辑/评论/导出(PDF/HTML/PNG)/打印/复制/抓取；强制首登绑定设备与浏览器，更换设备即销毁登录权限；分享当前页随机参数链接至其他设备自动失效。',
            'caps' => [
                'view_content' => true,
                'view_history' => false,
                'comment' => false,
                'edit_dynamic' => false,
                'create_project' => false,
                'edit_meta' => false,
                'publish_version' => false,
                'rollback_version' => false,
                'delete_project' => false,
                'manage_collaborators' => false,
                'create_share' => false,
                'revoke_share' => false,
                'configure_security' => false,
                'manage_roles' => false,
                'manage_accounts' => false,
                'manage_devices' => false,
                'view_audit' => false,
                'allow_export' => false,
                'allow_print' => false,
                'allow_copy' => false,
                'allow_raw_open' => false,
            ],
        ],
    ];
}

/**
 * 权限维度中文名称表（用于后台多维权限矩阵展示）。
 *
 * @return array<string,array{group:string,label:string}>
 */
function pd_capability_labels(): array {
    return [
        'view_content' => ['group' => '内容浏览', 'label' => '浏览项目内容'],
        'view_history' => ['group' => '内容浏览', 'label' => '查看版本历史'],
        'comment' => ['group' => '协作交互', 'label' => '发表评论与批注'],
        'edit_dynamic' => ['group' => '协作交互', 'label' => '编辑动态内容'],
        'create_project' => ['group' => '项目管理', 'label' => '新建项目'],
        'edit_meta' => ['group' => '项目管理', 'label' => '修改元信息与可见性'],
        'publish_version' => ['group' => '项目管理', 'label' => '上传与发布新版本'],
        'rollback_version' => ['group' => '项目管理', 'label' => '回滚/切换生效版本'],
        'delete_project' => ['group' => '项目管理', 'label' => '删除项目'],
        'manage_collaborators' => ['group' => '权限与分享', 'label' => '管理项目协作者'],
        'create_share' => ['group' => '权限与分享', 'label' => '创建受限分享链接'],
        'revoke_share' => ['group' => '权限与分享', 'label' => '吊销/管理分享链接'],
        'configure_security' => ['group' => '权限与分享', 'label' => '配置项目内容防护策略'],
        'manage_roles' => ['group' => '平台治理', 'label' => '全局角色维度管理'],
        'manage_accounts' => ['group' => '平台治理', 'label' => '管理观察员/成员账号'],
        'manage_devices' => ['group' => '平台治理', 'label' => '设备绑定查看/重置/销毁'],
        'view_audit' => ['group' => '平台治理', 'label' => '查看安全审计日志'],
        'allow_export' => ['group' => '防泄漏豁免', 'label' => '允许导出 PDF/HTML/PNG'],
        'allow_print' => ['group' => '防泄漏豁免', 'label' => '允许打印页面'],
        'allow_copy' => ['group' => '防泄漏豁免', 'label' => '允许复制文本/源码'],
        'allow_raw_open' => ['group' => '防泄漏豁免', 'label' => '允许纯净全屏/原始文件'],
    ];
}

function pd_is_super_admin(): bool {
    return !empty($_SESSION['admin_login']) && (($_SESSION['admin_role'] ?? '') === 'admin');
}

function pd_is_observer_account(?string $role = null): bool {
    $r = $role ?? (string)($_SESSION['admin_role'] ?? '');
    if ($r === 'prodeck_observer') return true;
    if ($role === null && !empty($_SESSION['admin_login']) && $r !== 'admin' && function_exists('role_perms')) {
        $perms = role_perms()[$r] ?? [];
        if (in_array('prodeck_observe', $perms, true) && !in_array('prodeck', $perms, true)) {
            return true;
        }
    }
    return false;
}

function pd_role_has_cap(string $prodeckRole, string $cap): bool {
    $matrix = pd_role_matrix();
    return !empty($matrix[$prodeckRole]['caps'][$cap]);
}

/**
 * 生成 18 位强随机密码（必含大写、小写、数字与安全符号，避开易混淆字符 0/O/1/l/I）。
 */
function pd_generate_strong_password(int $length = 18): string {
    $length = max(12, $length);
    $upper = 'ABCDEFGHJKLMNPQRSTUVWXYZ';
    $lower = 'abcdefghijkmnopqrstuvwxyz';
    $digits = '23456789';
    $symbols = '@#$%&*+-=?';
    $all = $upper . $lower . $digits . $symbols;

    $chars = [
        $upper[random_int(0, strlen($upper) - 1)],
        $lower[random_int(0, strlen($lower) - 1)],
        $digits[random_int(0, strlen($digits) - 1)],
        $symbols[random_int(0, strlen($symbols) - 1)],
    ];
    while (count($chars) < $length) {
        $chars[] = $all[random_int(0, strlen($all) - 1)];
    }
    // Fisher-Yates shuffle with CSPRNG
    for ($i = count($chars) - 1; $i > 0; $i--) {
        $j = random_int(0, $i);
        [$chars[$i], $chars[$j]] = [$chars[$j], $chars[$i]];
    }
    return implode('', $chars);
}

// ═══════════════════════════════════════════════════════════════════════
// HMAC 签名密钥 & Cookie 工具
// ═══════════════════════════════════════════════════════════════════════

function pd_hmac_key(): string {
    static $cached = [];
    $file = DATA_DIR . '/.prodeck_hmac_key';
    if (isset($cached[$file])) return $cached[$file];
    if (is_file($file)) {
        $k = trim((string)@file_get_contents($file));
        if (strlen($k) >= 32) {
            $cached[$file] = $k;
            return $k;
        }
    }
    $k = bin2hex(random_bytes(32));
    @file_put_contents($file, $k . "\n", LOCK_EX);
    @chmod($file, 0600);
    $cached[$file] = $k;
    return $k;
}

function pd_sign_token(string $raw): string {
    return $raw . '.' . hash_hmac('sha256', $raw, pd_hmac_key());
}

function pd_verify_signed_token(string $signed): string {
    if ($signed === '' || !str_contains($signed, '.')) return '';
    [$raw, $sig] = explode('.', $signed, 2);
    if ($raw === '' || $sig === '') return '';
    $expected = hash_hmac('sha256', $raw, pd_hmac_key());
    return hash_equals($expected, $sig) ? $raw : '';
}

function pd_is_https(): bool {
    return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
}

function pd_device_cookie_name(string $username): string {
    return 'pd_dev_' . substr(hash('sha256', strtolower(trim($username))), 0, 10);
}

function pd_share_device_cookie_name(int $shareId): string {
    return 'pd_sdev_' . $shareId;
}

function pd_read_device_cookie(string $username): string {
    $cname = pd_device_cookie_name($username);
    if (!empty($GLOBALS['__pd_cookies'][$cname])) {
        return (string)$GLOBALS['__pd_cookies'][$cname];
    }
    return pd_verify_signed_token((string)($_COOKIE[$cname] ?? ''));
}

function pd_issue_device_cookie(string $username): string {
    $cname = pd_device_cookie_name($username);
    $raw = bin2hex(random_bytes(20));
    $signed = pd_sign_token($raw);
    $GLOBALS['__pd_cookies'][$cname] = $raw;
    $_COOKIE[$cname] = $signed;
    if (PHP_SAPI !== 'cli' && !headers_sent()) {
        setcookie($cname, $signed, [
            'expires' => time() + 86400 * 365,
            'path' => '/',
            'secure' => pd_is_https(),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }
    return $raw;
}

function pd_read_share_device_cookie(int $shareId): string {
    $cname = pd_share_device_cookie_name($shareId);
    if (!empty($GLOBALS['__pd_cookies'][$cname])) {
        return (string)$GLOBALS['__pd_cookies'][$cname];
    }
    return pd_verify_signed_token((string)($_COOKIE[$cname] ?? ''));
}

function pd_issue_share_device_cookie(int $shareId): string {
    $cname = pd_share_device_cookie_name($shareId);
    $raw = bin2hex(random_bytes(20));
    $signed = pd_sign_token($raw);
    $GLOBALS['__pd_cookies'][$cname] = $raw;
    $_COOKIE[$cname] = $signed;
    if (PHP_SAPI !== 'cli' && !headers_sent()) {
        setcookie($cname, $signed, [
            'expires' => time() + 86400 * 365,
            'path' => '/',
            'secure' => pd_is_https(),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }
    return $raw;
}

function pd_read_generic_device_cookie(): string {
    $cname = 'pd_client_id';
    if (!empty($GLOBALS['__pd_cookies'][$cname])) {
        return (string)$GLOBALS['__pd_cookies'][$cname];
    }
    return pd_verify_signed_token((string)($_COOKIE[$cname] ?? ''));
}

function pd_ensure_generic_device_cookie(): string {
    $cur = pd_read_generic_device_cookie();
    if ($cur !== '') return $cur;
    $cname = 'pd_client_id';
    $raw = bin2hex(random_bytes(20));
    $signed = pd_sign_token($raw);
    $GLOBALS['__pd_cookies'][$cname] = $raw;
    $_COOKIE[$cname] = $signed;
    if (PHP_SAPI !== 'cli' && !headers_sent()) {
        setcookie($cname, $signed, [
            'expires' => time() + 86400 * 365,
            'path' => '/',
            'secure' => pd_is_https(),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }
    return $raw;
}

// ═══════════════════════════════════════════════════════════════════════
// 客户端设备与浏览器解析 + 爬虫/抓取器识别
// ═══════════════════════════════════════════════════════════════════════

/**
 * 解析当前请求的设备名称、系统族、浏览器名称与浏览器族。
 *
 * @return array{device_name:string,os_family:string,browser_name:string,browser_family:string,client_fp_hash:string,ua_hash:string,ua_raw:string,ip:string}
 */
function pd_detect_client_info(string $deviceHint = '', string $browserHint = '', string $clientFp = ''): array {
    $ua = (string)($_SERVER['HTTP_USER_AGENT'] ?? '');
    $chPlat = trim((string)($_SERVER['HTTP_SEC_CH_UA_PLATFORM'] ?? ''), "\"' ");
    $chModel = trim((string)($_SERVER['HTTP_SEC_CH_UA_MODEL'] ?? ''), "\"' ");
    $chUa = (string)($_SERVER['HTTP_SEC_CH_UA'] ?? '');
    $ip = (string)($_SERVER['REMOTE_ADDR'] ?? '');

    // 1. OS / Device family
    $osFamily = 'Unknown';
    $deviceLabel = '未知设备';
    if (preg_match('/iPad/i', $ua)) {
        $osFamily = 'iPadOS';
        $deviceLabel = 'iPad';
    } elseif (preg_match('/iPhone/i', $ua)) {
        $osFamily = 'iOS';
        $deviceLabel = 'iPhone';
    } elseif (preg_match('/Android/i', $ua) || stripos($chPlat, 'android') !== false) {
        $osFamily = 'Android';
        if ($chModel !== '') {
            $deviceLabel = 'Android · ' . $chModel;
        } elseif (preg_match('/Android[^;)]*;\s*([^;)]+?)(?:\s+Build|\))/i', $ua, $m)) {
            $deviceLabel = 'Android · ' . trim($m[1]);
        } else {
            $deviceLabel = 'Android 设备';
        }
    } elseif (preg_match('/Macintosh|Mac OS X/i', $ua) || stripos($chPlat, 'mac') !== false) {
        $osFamily = 'macOS';
        $deviceLabel = 'macOS · Mac';
    } elseif (preg_match('/Windows NT/i', $ua) || stripos($chPlat, 'win') !== false) {
        $osFamily = 'Windows';
        $deviceLabel = 'Windows PC';
    } elseif (preg_match('/CrOS/i', $ua) || stripos($chPlat, 'chrome os') !== false) {
        $osFamily = 'ChromeOS';
        $deviceLabel = 'Chromebook';
    } elseif (preg_match('/Linux/i', $ua) || stripos($chPlat, 'linux') !== false) {
        $osFamily = 'Linux';
        $deviceLabel = 'Linux 设备';
    }

    $deviceHint = trim(preg_replace('/[\x00-\x1f\x7f]/', '', $deviceHint));
    if ($deviceHint !== '' && mb_strlen($deviceHint) <= 100) {
        $deviceLabel = $deviceLabel !== '未知设备' && !str_contains(strtolower($deviceHint), strtolower($osFamily))
            ? ($deviceLabel . ' (' . $deviceHint . ')')
            : $deviceHint;
    }

    // 2. Browser family & version
    $browserFamily = 'Unknown';
    $browserName = '未知浏览器';
    if (preg_match('/MicroMessenger\/([\d.]+)/i', $ua, $m)) {
        $browserFamily = 'WeChat';
        $browserName = '微信内置浏览器 ' . $m[1];
    } elseif (preg_match('/Lark\/([\d.]+)/i', $ua, $m)) {
        $browserFamily = 'Feishu';
        $browserName = '飞书浏览器 ' . $m[1];
    } elseif (preg_match('/Edg(?:A|iOS)?\/([\d.]+)/i', $ua, $m)) {
        $browserFamily = 'Edge';
        $browserName = 'Edge ' . explode('.', $m[1])[0];
    } elseif (preg_match('/OPR\/([\d.]+)/i', $ua, $m)) {
        $browserFamily = 'Opera';
        $browserName = 'Opera ' . explode('.', $m[1])[0];
    } elseif (preg_match('/Firefox\/([\d.]+)/i', $ua, $m) || preg_match('/FxiOS\/([\d.]+)/i', $ua, $m)) {
        $browserFamily = 'Firefox';
        $browserName = 'Firefox ' . explode('.', $m[1])[0];
    } elseif (preg_match('/(?:Chrome|CriOS)\/([\d.]+)/i', $ua, $m)) {
        $browserFamily = 'Chrome';
        $browserName = 'Chrome ' . explode('.', $m[1])[0];
        if (stripos($chUa, 'Brave') !== false) {
            $browserFamily = 'Brave';
            $browserName = 'Brave ' . explode('.', $m[1])[0];
        }
    } elseif (preg_match('/Version\/([\d.]+).*Safari/i', $ua, $m) || (preg_match('/Safari\//i', $ua) && !preg_match('/Chrome|CriOS|Edg/i', $ua))) {
        $browserFamily = 'Safari';
        $browserName = isset($m[1]) ? ('Safari ' . explode('.', $m[1])[0]) : 'Safari';
    }

    $browserHint = trim(preg_replace('/[\x00-\x1f\x7f]/', '', $browserHint));
    if ($browserHint !== '' && mb_strlen($browserHint) <= 80 && $browserFamily === 'Unknown') {
        $browserName = $browserHint;
        $browserFamily = preg_replace('/[^A-Za-z0-9_-]/', '', explode(' ', $browserHint)[0]) ?: 'Custom';
    }

    $uaSig = strtolower($osFamily . '|' . $browserFamily);
    $fpRaw = $clientFp !== '' ? ($uaSig . '|' . trim($clientFp)) : ($uaSig . '|' . substr($ua, 0, 120));

    return [
        'device_name' => mb_substr($deviceLabel, 0, 120),
        'os_family' => $osFamily,
        'browser_name' => mb_substr($browserName, 0, 80),
        'browser_family' => $browserFamily,
        'client_fp_hash' => hash('sha256', $fpRaw),
        'ua_hash' => hash('sha256', $uaSig),
        'ua_raw' => mb_substr($ua, 0, 260),
        'ip' => $ip,
    ];
}

/**
 * 识别命令行抓取工具、无头浏览器、PDF 导出抓取器等自动化脚本 UA。
 */
function pd_is_scraper_ua(string $ua): bool {
    if (function_exists('pd_is_crawler_ua') && pd_is_crawler_ua($ua)) return true;
    if ($ua === '') return false;
    return (bool)preg_match(
        '~(?:curl/|wget/|python-urllib|python-requests|httpx/|aiohttp/|httpie/|go-http-client|java/|okhttp|axios/|node-fetch|undici|libwww-perl|lwp-trivial|scrapy|headlesschrome|phantomjs|playwright|puppeteer|selenium|webdriver|wkhtmltopdf|weasyprint|prince/|httrack|aria2|postmanruntime|insomnia/|apifox|colly|grabber|webcopier|teleport|offline explorer)~i',
        $ua
    );
}

// ═══════════════════════════════════════════════════════════════════════
// 安全审计日志（pd_security_events）
// ═══════════════════════════════════════════════════════════════════════

function pd_log_security_event(
    string $eventType,
    string $severity = 'info',
    string $username = '',
    string $projectSlug = '',
    int $shareId = 0,
    string $detail = '',
    ?array $clientInfo = null
): void {
    try {
        rh_ensure();
        $ci = $clientInfo ?? pd_detect_client_info();
        Database::insert('pd_security_events', [
            'event_type' => mb_substr($eventType, 0, 60),
            'severity' => in_array($severity, ['info', 'warning', 'critical'], true) ? $severity : 'info',
            'username' => mb_substr($username, 0, 80),
            'project_slug' => mb_substr($projectSlug, 0, 80),
            'share_id' => $shareId,
            'device_name' => (string)($ci['device_name'] ?? ''),
            'browser_name' => (string)($ci['browser_name'] ?? ''),
            'ip' => (string)($ci['ip'] ?? ''),
            'detail' => mb_substr($detail, 0, 500),
            'created_at' => date('Y-m-d H:i:s'),
        ]);
        if (function_exists('audit')) {
            audit('prodeck:' . $eventType, 'security', [
                'user' => $username,
                'slug' => $projectSlug,
                'detail' => $detail,
            ]);
        }
    } catch (\Throwable $e) {
        // 审计日志失败不影响主流程
    }
}

function pd_security_events(int $limit = 80): array {
    rh_ensure();
    $limit = max(1, min(300, $limit));
    return Database::query("SELECT * FROM pd_security_events ORDER BY id DESC LIMIT {$limit}");
}

// ═══════════════════════════════════════════════════════════════════════
// 账号首次登录设备绑定 & 换设备自动销毁权限（pd_device_bindings）
// ═══════════════════════════════════════════════════════════════════════

function pd_device_binding_get(string $username): ?array {
    rh_ensure();
    $r = Database::query("SELECT * FROM pd_device_bindings WHERE username = ?", [trim($username)]);
    return $r[0] ?? null;
}

function pd_device_bindings_all(): array {
    rh_ensure();
    return Database::query("SELECT * FROM pd_device_bindings ORDER BY updated_at DESC, id DESC");
}

function pd_device_ensure_record(string $username, bool $lockEnabled = true): array {
    rh_ensure();
    $username = trim($username);
    $row = pd_device_binding_get($username);
    if ($row) return $row;
    $now = date('Y-m-d H:i:s');
    Database::insert('pd_device_bindings', [
        'username' => $username,
        'device_lock_enabled' => $lockEnabled ? 1 : 0,
        'status' => 'pending',
        'device_token_hash' => '',
        'client_fp_hash' => '',
        'device_name' => '',
        'browser_name' => '',
        'os_family' => '',
        'browser_family' => '',
        'ua_raw' => '',
        'first_ip' => '',
        'first_login_at' => '',
        'last_ip' => '',
        'last_seen_at' => '',
        'active_session_nonce' => '',
        'revoked_at' => '',
        'revoked_reason' => '',
        'revoked_attempt_device' => '',
        'revoked_attempt_browser' => '',
        'revoked_attempt_ip' => '',
        'updated_at' => $now,
    ]);
    return pd_device_binding_get($username) ?? [];
}

function pd_user_requires_device_lock(string $username, array $userRow = []): bool {
    $role = (string)($userRow['role'] ?? '');
    if ($role === 'admin') return false; // 超级管理员（Seven）永不被设备锁锁死
    if ($role === 'prodeck_observer' || !empty($userRow['device_lock'])) return true;
    $row = pd_device_binding_get($username);
    return $row !== null && (int)($row['device_lock_enabled'] ?? 0) === 1;
}

/**
 * 登录时执行设备绑定校验：
 *  - 首次登录：记录设备名称、浏览器、OS/浏览器族，签发设备 Cookie，状态置为 active
 *  - 后续登录（同设备同浏览器）：放行并轮换 active_session_nonce
 *  - 后续登录（更换设备或浏览器）：立即销毁当前登录权限（status=revoked + 清空 active_session_nonce + 清空页面随机令牌）
 *
 * @return array{ok:bool,locked:bool,revoked?:bool,first_login?:bool,session_nonce?:string,device_name?:string,browser_name?:string,error?:string}
 */
function pd_device_check_and_bind(string $username, array $userRow = [], string $deviceHint = '', string $browserHint = '', string $clientFp = ''): array {
    rh_ensure();
    if (!pd_user_requires_device_lock($username, $userRow)) {
        return ['ok' => true, 'locked' => false];
    }

    $row = pd_device_ensure_record($username, true);
    $info = pd_detect_client_info($deviceHint, $browserHint, $clientFp);
    $now = date('Y-m-d H:i:s');

    if (($row['status'] ?? '') === 'revoked') {
        pd_log_security_event(
            'login_blocked_revoked',
            'warning',
            $username,
            '',
            0,
            '已销毁权限的账号再次尝试登录：' . $info['device_name'] . ' / ' . $info['browser_name'],
            $info
        );
        return [
            'ok' => false,
            'locked' => true,
            'revoked' => true,
            'error' => '该账号的登录权限已因设备变更被销毁，请联系超级管理员重置设备绑定后再试。',
        ];
    }

    $devCookie = pd_read_device_cookie($username);
    $boundHash = (string)($row['device_token_hash'] ?? '');

    // 首次登录：绑定设备与浏览器
    if ($boundHash === '' || ($row['status'] ?? 'pending') === 'pending') {
        $rawTok = pd_issue_device_cookie($username);
        $tokHash = hash('sha256', $rawTok);
        $nonce = bin2hex(random_bytes(16));
        Database::execute(
            "UPDATE pd_device_bindings
                SET device_lock_enabled = 1,
                    status = 'active',
                    device_token_hash = ?,
                    client_fp_hash = ?,
                    device_name = ?,
                    browser_name = ?,
                    os_family = ?,
                    browser_family = ?,
                    ua_raw = ?,
                    first_ip = ?,
                    first_login_at = ?,
                    last_ip = ?,
                    last_seen_at = ?,
                    active_session_nonce = ?,
                    revoked_at = '',
                    revoked_reason = '',
                    revoked_attempt_device = '',
                    revoked_attempt_browser = '',
                    revoked_attempt_ip = '',
                    updated_at = ?
              WHERE username = ?",
            [
                $tokHash, $info['client_fp_hash'],
                $info['device_name'], $info['browser_name'],
                $info['os_family'], $info['browser_family'],
                $info['ua_raw'], $info['ip'], $now, $info['ip'], $now,
                $nonce, $now, $username,
            ]
        );
        pd_log_security_event(
            'device_bound_first_login',
            'info',
            $username,
            '',
            0,
            '首次登录自动绑定设备 [' . $info['device_name'] . '] 与浏览器 [' . $info['browser_name'] . ']',
            $info
        );
        return [
            'ok' => true,
            'locked' => true,
            'first_login' => true,
            'session_nonce' => $nonce,
            'device_name' => $info['device_name'],
            'browser_name' => $info['browser_name'],
        ];
    }

    // 后续登录：严格核验设备 Cookie + OS 族 + 浏览器族
    $cookieMatch = ($devCookie !== '' && hash_equals($boundHash, hash('sha256', $devCookie)));
    $boundOs = (string)($row['os_family'] ?? '');
    $boundBrowser = (string)($row['browser_family'] ?? '');
    $osMatch = ($boundOs === '' || $boundOs === 'Unknown' || $info['os_family'] === $boundOs);
    $browserMatch = ($boundBrowser === '' || $boundBrowser === 'Unknown' || $info['browser_family'] === $boundBrowser);

    if ($cookieMatch && $osMatch && $browserMatch) {
        $nonce = bin2hex(random_bytes(16));
        Database::execute(
            "UPDATE pd_device_bindings
                SET active_session_nonce = ?,
                    browser_name = ?,
                    last_ip = ?,
                    last_seen_at = ?,
                    updated_at = ?
              WHERE username = ?",
            [$nonce, $info['browser_name'], $info['ip'], $now, $now, $username]
        );
        return [
            'ok' => true,
            'locked' => true,
            'first_login' => false,
            'session_nonce' => $nonce,
            'device_name' => (string)$row['device_name'],
            'browser_name' => $info['browser_name'],
        ];
    }

    // 检测到更换设备或浏览器 → 立即销毁当前登录权限（同时踢掉原设备在线会话）
    $reason = sprintf(
        '检测到更换设备/浏览器：原绑定 [%s / %s]，本次尝试 [%s / %s]（cookie=%s）',
        (string)($row['device_name'] ?: '未知设备'),
        (string)($row['browser_name'] ?: '未知浏览器'),
        $info['device_name'],
        $info['browser_name'],
        $cookieMatch ? 'match' : 'mismatch'
    );
    Database::execute(
        "UPDATE pd_device_bindings
            SET status = 'revoked',
                active_session_nonce = '',
                revoked_at = ?,
                revoked_reason = ?,
                revoked_attempt_device = ?,
                revoked_attempt_browser = ?,
                revoked_attempt_ip = ?,
                updated_at = ?
          WHERE username = ?",
        [$now, $reason, $info['device_name'], $info['browser_name'], $info['ip'], $now, $username]
    );
    Database::execute("DELETE FROM pd_page_tokens WHERE username = ?", [$username]);
    pd_log_security_event('device_mismatch_revoked', 'critical', $username, '', 0, $reason, $info);

    return [
        'ok' => false,
        'locked' => true,
        'revoked' => true,
        'error' => '检测到更换设备或浏览器，当前账号登录权限已自动销毁！原设备会话已同步失效，请联系超级管理员重置。',
    ];
}

/**
 * 每次受保护请求时校验在线会话是否仍然有效且与绑定设备一致。
 *
 * @return array{ok:bool,error?:string}
 */
function pd_enforce_active_device_session(): array {
    if (empty($_SESSION['admin_login'])) return ['ok' => true];
    $role = (string)($_SESSION['admin_role'] ?? '');
    if ($role === 'admin') return ['ok' => true]; // 超级管理员不受设备锁限制
    $username = (string)($_SESSION['admin_user'] ?? '');
    if ($username === '') return ['ok' => true];

    $users = function_exists('get_users') ? get_users() : [];
    $uRow = is_array($users[$username] ?? null) ? $users[$username] : ['role' => $role];
    if (!pd_user_requires_device_lock($username, $uRow)) {
        return ['ok' => true];
    }

    $row = pd_device_binding_get($username);
    if (!$row || ($row['status'] ?? '') !== 'active') {
        $msg = '该账号的登录权限已失效或因更换设备被销毁，请联系超级管理员重置。';
        $_SESSION = [];
        return ['ok' => false, 'error' => $msg];
    }

    $sessNonce = (string)($_SESSION['pd_session_nonce'] ?? '');
    $dbNonce = (string)($row['active_session_nonce'] ?? '');
    if ($dbNonce === '' || $sessNonce === '' || !hash_equals($dbNonce, $sessNonce)) {
        $_SESSION = [];
        return ['ok' => false, 'error' => '当前登录会话已失效，请重新登录。'];
    }

    $devCookie = pd_read_device_cookie($username);
    $boundHash = (string)($row['device_token_hash'] ?? '');
    $info = pd_detect_client_info();
    $cookieMatch = ($boundHash !== '' && $devCookie !== '' && hash_equals($boundHash, hash('sha256', $devCookie)));
    $boundOs = (string)($row['os_family'] ?? '');
    $boundBrowser = (string)($row['browser_family'] ?? '');
    $osMatch = ($boundOs === '' || $boundOs === 'Unknown' || $info['os_family'] === $boundOs);
    $browserMatch = ($boundBrowser === '' || $boundBrowser === 'Unknown' || $info['browser_family'] === $boundBrowser);

    if (!$cookieMatch || !$osMatch || !$browserMatch) {
        $now = date('Y-m-d H:i:s');
        $reason = sprintf(
            '会话期检测到跨设备/浏览器劫持或切换：原绑定 [%s / %s]，当前请求 [%s / %s]',
            (string)$row['device_name'],
            (string)$row['browser_name'],
            $info['device_name'],
            $info['browser_name']
        );
        Database::execute(
            "UPDATE pd_device_bindings
                SET status = 'revoked',
                    active_session_nonce = '',
                    revoked_at = ?,
                    revoked_reason = ?,
                    revoked_attempt_device = ?,
                    revoked_attempt_browser = ?,
                    revoked_attempt_ip = ?,
                    updated_at = ?
              WHERE username = ?",
            [$now, $reason, $info['device_name'], $info['browser_name'], $info['ip'], $now, $username]
        );
        Database::execute("DELETE FROM pd_page_tokens WHERE username = ?", [$username]);
        pd_log_security_event('session_device_mismatch_revoked', 'critical', $username, '', 0, $reason, $info);
        $_SESSION = [];
        return ['ok' => false, 'error' => '检测到设备环境异常，当前登录权限已自动销毁。'];
    }

    // 刷新最近活跃时间（节流：距上次 >= 60s 才写库，减少 SQLite 写锁）
    $lastTs = !empty($row['last_seen_at']) ? (int)strtotime((string)$row['last_seen_at']) : 0;
    if (time() - $lastTs >= 60) {
        Database::execute(
            "UPDATE pd_device_bindings SET last_seen_at = ?, last_ip = ?, updated_at = ? WHERE username = ?",
            [date('Y-m-d H:i:s'), $info['ip'], date('Y-m-d H:i:s'), $username]
        );
    }
    return ['ok' => true];
}

function pd_device_reset(string $username, string $by = ''): bool {
    rh_ensure();
    $username = trim($username);
    if ($username === '') return false;
    pd_device_ensure_record($username, true);
    $now = date('Y-m-d H:i:s');
    Database::execute(
        "UPDATE pd_device_bindings
            SET status = 'pending',
                device_token_hash = '',
                client_fp_hash = '',
                device_name = '',
                browser_name = '',
                os_family = '',
                browser_family = '',
                ua_raw = '',
                first_ip = '',
                first_login_at = '',
                active_session_nonce = '',
                revoked_at = '',
                revoked_reason = '',
                revoked_attempt_device = '',
                revoked_attempt_browser = '',
                revoked_attempt_ip = '',
                updated_at = ?
          WHERE username = ?",
        [$now, $username]
    );
    Database::execute("DELETE FROM pd_page_tokens WHERE username = ?", [$username]);
    pd_log_security_event('device_binding_reset', 'info', $username, '', 0, '超级管理员 ' . ($by ?: 'admin') . ' 重置了设备绑定并恢复登录权限');
    return true;
}

function pd_device_revoke(string $username, string $reason = '', string $by = ''): bool {
    rh_ensure();
    $username = trim($username);
    if ($username === '') return false;
    pd_device_ensure_record($username, true);
    $now = date('Y-m-d H:i:s');
    $r = trim($reason) !== '' ? trim($reason) : ('由超级管理员 ' . ($by ?: 'admin') . ' 手动销毁登录权限');
    Database::execute(
        "UPDATE pd_device_bindings
            SET status = 'revoked',
                active_session_nonce = '',
                revoked_at = ?,
                revoked_reason = ?,
                updated_at = ?
          WHERE username = ?",
        [$now, $r, $now, $username]
    );
    Database::execute("DELETE FROM pd_page_tokens WHERE username = ?", [$username]);
    pd_log_security_event('device_manual_revoked', 'warning', $username, '', 0, $r);
    return true;
}

function pd_device_set_lock(string $username, bool $enabled, string $by = ''): bool {
    rh_ensure();
    $username = trim($username);
    if ($username === '') return false;
    $users = function_exists('get_users') ? get_users() : [];
    if (($users[$username]['role'] ?? '') === 'admin') return false;
    pd_device_ensure_record($username, $enabled);
    Database::execute(
        "UPDATE pd_device_bindings SET device_lock_enabled = ?, updated_at = ? WHERE username = ?",
        [$enabled ? 1 : 0, date('Y-m-d H:i:s'), $username]
    );
    if (isset($users[$username]) && function_exists('save_users')) {
        $users[$username]['device_lock'] = $enabled;
        save_users($users);
    }
    pd_log_security_event('device_lock_toggled', 'info', $username, '', 0, ($by ?: 'admin') . ' 将设备绑定锁设为 ' . ($enabled ? '开启' : '关闭'));
    return true;
}

// ═══════════════════════════════════════════════════════════════════════
// 随机参数页面链接设备绑定（?_pdv=）
// ═══════════════════════════════════════════════════════════════════════

/**
 * 为当前已验证设备签发随机参数页面令牌，分享给其他设备时校验失败。
 */
function pd_issue_page_token(
    int $projectId,
    string $username,
    string $sessionNonce,
    string $deviceTokenRaw,
    string $uaHash,
    int $shareId = 0,
    int $version = 0,
    int $ttlSeconds = 14400
): string {
    rh_ensure();
    // 清理过期令牌（轻量）
    $nowStr = date('Y-m-d H:i:s');
    Database::execute("DELETE FROM pd_page_tokens WHERE expires_at < ?", [$nowStr]);

    $tok = bin2hex(random_bytes(16));
    $devHash = $deviceTokenRaw !== '' ? hash('sha256', $deviceTokenRaw) : '';
    Database::insert('pd_page_tokens', [
        'token' => $tok,
        'project_id' => $projectId,
        'username' => $username,
        'session_nonce' => $sessionNonce,
        'device_token_hash' => $devHash,
        'ua_hash' => $uaHash,
        'share_id' => $shareId,
        'version' => $version,
        'expires_at' => date('Y-m-d H:i:s', time() + max(300, $ttlSeconds)),
        'created_at' => $nowStr,
    ]);
    return $tok;
}

/**
 * 校验随机参数页面链接 ?_pdv= 是否属于当前设备与会话。
 *
 * @return array{ok:bool,row?:array<string,mixed>,reason?:string}
 */
function pd_verify_page_token(
    string $token,
    int $projectId,
    string $username,
    string $sessionNonce,
    string $deviceTokenRaw,
    string $uaHash,
    int $shareId = 0
): array {
    rh_ensure();
    if ($token === '') return ['ok' => false, 'reason' => 'missing'];
    $rows = Database::query("SELECT * FROM pd_page_tokens WHERE token = ?", [$token]);
    if (!$rows) return ['ok' => false, 'reason' => 'not_found'];
    $row = $rows[0];

    if ((int)$row['project_id'] !== $projectId) {
        return ['ok' => false, 'reason' => 'project_mismatch'];
    }
    if (!empty($row['expires_at']) && strtotime((string)$row['expires_at']) < time()) {
        return ['ok' => false, 'reason' => 'expired'];
    }
    $devHash = $deviceTokenRaw !== '' ? hash('sha256', $deviceTokenRaw) : '';
    if ((string)$row['device_token_hash'] !== '' && ($devHash === '' || !hash_equals((string)$row['device_token_hash'], $devHash))) {
        return ['ok' => false, 'reason' => 'device_mismatch'];
    }
    if ((string)$row['username'] !== '' && $username !== (string)$row['username']) {
        return ['ok' => false, 'reason' => 'user_mismatch'];
    }
    if ((string)$row['session_nonce'] !== '' && ($sessionNonce === '' || !hash_equals((string)$row['session_nonce'], $sessionNonce))) {
        return ['ok' => false, 'reason' => 'session_mismatch'];
    }
    if ((string)$row['ua_hash'] !== '' && $uaHash !== '' && !hash_equals((string)$row['ua_hash'], $uaHash)) {
        return ['ok' => false, 'reason' => 'ua_mismatch'];
    }
    if ((int)$row['share_id'] > 0 && $shareId > 0 && (int)$row['share_id'] !== $shareId) {
        return ['ok' => false, 'reason' => 'share_mismatch'];
    }
    return ['ok' => true, 'row' => $row];
}

// ═══════════════════════════════════════════════════════════════════════
// 项目内容防护策略解析 & 增强分享链接校验
// ═══════════════════════════════════════════════════════════════════════

/**
 * 解析项目级内容防护策略（默认全部关闭，对日报等高密项目开启）。
 *
 * @return array<string,mixed>
 */
function pd_project_protection(array $project): array {
    $defaults = [
        'no_export' => false,
        'no_print' => false,
        'no_copy' => false,
        'anti_scrape' => false,
        'bind_page_device' => false,
        'watermark' => false,
        'watermark_text' => '',
        'restrict_observers' => false,
        'max_keep_versions' => 0,
    ];
    $raw = (string)($project['protection_json'] ?? '');
    if ($raw !== '') {
        $dec = json_decode($raw, true);
        if (is_array($dec)) {
            foreach ($defaults as $k => $v) {
                if (!array_key_exists($k, $dec)) continue;
                if (is_bool($v)) $defaults[$k] = !empty($dec[$k]);
                elseif (is_int($v)) $defaults[$k] = max(0, (int)$dec[$k]);
                else $defaults[$k] = mb_substr(trim((string)$dec[$k]), 0, 120);
            }
        }
    }
    return $defaults;
}

/**
 * 综合计算本次访问的有效内容防护策略（角色 + 项目策略 + 分享链接限制）。
 * 超级管理员（Seven）始终豁免防导出/打印/复制/设备页锁；观察员始终强制全套防护。
 *
 * @return array{no_export:bool,no_print:bool,no_copy:bool,anti_scrape:bool,bind_page_device:bool,watermark:bool,watermark_text:string,allow_raw_open:bool}
 */
function pd_effective_protection(array $project, array $actorCtx, ?array $share = null): array {
    $projProt = pd_project_protection($project);
    $isSuper = !empty($actorCtx['is_super_admin']);
    $role = (string)($actorCtx['role'] ?? 'viewer');
    $isObserver = ($role === 'observer') || !empty($actorCtx['is_observer']);

    if ($isSuper) {
        return [
            'no_export' => false,
            'no_print' => false,
            'no_copy' => false,
            'anti_scrape' => false,
            'bind_page_device' => false,
            'watermark' => false,
            'watermark_text' => '',
            'allow_raw_open' => true,
        ];
    }

    if ($isObserver) {
        return [
            'no_export' => true,
            'no_print' => true,
            'no_copy' => true,
            'anti_scrape' => true,
            'bind_page_device' => true,
            'watermark' => true,
            'watermark_text' => (string)($projProt['watermark_text'] ?? ''),
            'allow_raw_open' => false,
        ];
    }

    $noExport = !empty($projProt['no_export']);
    $noPrint = !empty($projProt['no_print']);
    $noCopy = !empty($projProt['no_copy']);
    $antiScrape = !empty($projProt['anti_scrape']);
    $bindPage = !empty($projProt['bind_page_device']);
    $watermark = !empty($projProt['watermark']);
    $wmText = (string)($projProt['watermark_text'] ?? '');

    if ($share !== null) {
        // 分享链接显式配置了限制（严格叠加）
        if (array_key_exists('allow_export', $share) && (int)$share['allow_export'] === 0 && (int)($share['max_devices'] ?? 0) > 0) {
            $noExport = true;
        }
        if (array_key_exists('allow_export', $share) && (int)$share['allow_export'] === 0 && ($share['allowed_role'] ?? '') === 'observer') {
            $noExport = true;
        }
        if (isset($share['allow_export']) && (int)$share['allow_export'] === -1) $noExport = true;
        if (isset($share['allow_print']) && (int)$share['allow_print'] === -1) $noPrint = true;
        if (isset($share['allow_copy']) && (int)$share['allow_copy'] === -1) $noCopy = true;
        if (!empty($share['watermark_enabled'])) {
            $watermark = true;
            if (trim((string)($share['watermark_text'] ?? '')) !== '') {
                $wmText = trim((string)$share['watermark_text']);
            }
        }
        if ((int)($share['max_devices'] ?? 0) > 0) {
            $bindPage = true;
        }
        if (($share['allowed_role'] ?? '') === 'observer') {
            $noExport = true;
            $noPrint = true;
            $noCopy = true;
            $antiScrape = true;
            $bindPage = true;
            $watermark = true;
        }
    }

    return [
        'no_export' => $noExport,
        'no_print' => $noPrint,
        'no_copy' => $noCopy,
        'anti_scrape' => $antiScrape,
        'bind_page_device' => $bindPage,
        'watermark' => $watermark,
        'watermark_text' => $wmText,
        'allow_raw_open' => !$noExport && !$antiScrape && !$bindPage,
    ];
}

// ═══════════════════════════════════════════════════════════════════════
// 内容防护前端护盾（防导出 PDF/HTML/PNG、防打印、防复制、防抓取 + 水印 + 参数透传）
// ═══════════════════════════════════════════════════════════════════════

/**
 * 轻量导航参数透传脚本（在多页面静态报告内自动透传 ?t= 与 ?_pdv=，保证站内跳转与子资源正常加载）。
 */
function pd_nav_bridge_html(string $shareToken, string $pageToken): string {
    if ($shareToken === '' && $pageToken === '') return '';
    $cfg = json_encode(['t' => $shareToken, 'pdv' => $pageToken], JSON_HEX_TAG | JSON_HEX_AMP);
    return <<<HTML
<script data-pd-bridge="1">(function(){
  try {
    var CFG = {$cfg};
    function patchUrl(u){
      if (!u || u.charAt(0) === '#' || /^(https?:|mailto:|tel:|javascript:|data:|blob:)/i.test(u)) return null;
      var parts = u.split('#');
      var base = parts[0];
      var hash = parts.length > 1 ? '#' + parts.slice(1).join('#') : '';
      var qIdx = base.indexOf('?');
      var path = qIdx === -1 ? base : base.slice(0, qIdx);
      var qs = qIdx === -1 ? '' : base.slice(qIdx + 1);
      var sp = new URLSearchParams(qs);
      var changed = false;
      if (CFG.t && !sp.has('t')) { sp.set('t', CFG.t); changed = true; }
      if (CFG.pdv && !sp.has('_pdv')) { sp.set('_pdv', CFG.pdv); changed = true; }
      if (!changed) return null;
      var s = sp.toString();
      return path + (s ? '?' + s : '') + hash;
    }
    function walk(root){
      if (!root || !root.querySelectorAll) return;
      root.querySelectorAll('a[href]').forEach(function(a){
        var nu = patchUrl(a.getAttribute('href') || '');
        if (nu) a.setAttribute('href', nu);
      });
      root.querySelectorAll('img[src],iframe[src],script[src],link[href]').forEach(function(el){
        var attr = el.tagName === 'LINK' ? 'href' : 'src';
        var nu = patchUrl(el.getAttribute(attr) || '');
        if (nu) el.setAttribute(attr, nu);
      });
    }
    var origFetch = window.fetch;
    if (origFetch) {
      window.fetch = function(input, init){
        try {
          if (typeof input === 'string') {
            var nu = patchUrl(input);
            if (nu) input = nu;
          }
        } catch(e){}
        return origFetch.call(this, input, init);
      };
    }
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', function(){ walk(document); });
    else walk(document);
    if (window.MutationObserver) {
      var obs = new MutationObserver(function(muts){
        muts.forEach(function(m){
          m.addedNodes.forEach(function(n){
            if (n.nodeType !== 1) return;
            if (n.tagName === 'A' && n.getAttribute('href')) {
              var nu = patchUrl(n.getAttribute('href'));
              if (nu) n.setAttribute('href', nu);
            } else {
              walk(n);
            }
          });
        });
      });
      if (document.documentElement) obs.observe(document.documentElement, { childList: true, subtree: true });
    }
  } catch(e){}
})();</script>
HTML;
}

/**
 * 生成防导出（PDF/HTML/PNG）、防打印、防复制、防抓取与防篡改动态水印护盾 HTML。
 */
function pd_protection_shield_html(array $policy, array $meta = []): string {
    $noExport = !empty($policy['no_export']);
    $noPrint = !empty($policy['no_print']);
    $noCopy = !empty($policy['no_copy']);
    $antiScrape = !empty($policy['anti_scrape']);
    $watermark = !empty($policy['watermark']);

    if (!$noExport && !$noPrint && !$noCopy && !$antiScrape && !$watermark) {
        return '';
    }

    $actor = (string)($meta['actor'] ?? 'Observer');
    $device = (string)($meta['device'] ?? '');
    $customWm = trim((string)($policy['watermark_text'] ?? ''));
    $wmLabel = $customWm !== ''
        ? $customWm
        : trim($actor . ' · ' . date('Y-m-d H:i') . ($device !== '' ? (' · ' . $device) : '') . ' · 机密只读');

    $css = "<style data-pd-shield=\"1\">\n";
    if ($noPrint) {
        $css .= "@media print{html,body,body *{display:none!important;visibility:hidden!important;opacity:0!important}html::after{content:'受保护机密内容，禁止打印或另存为 PDF';display:block!important;visibility:visible!important;opacity:1!important;padding:48px;font:700 20px system-ui,sans-serif;color:#b91c1c;text-align:center}}\n";
    }
    if ($noExport) {
        // 精准隐藏驾驶舱与常见报表内置的导出/打印/分享按钮（PDF/HTML/PNG/CSV）
        $css .= ".ckr-share-btn,.ckr-menu,[data-a=\"pdf\"],[data-a=\"html\"],[data-a=\"png\"],[data-a=\"link\"],[data-a=\"mail\"],.export-btn,.print-btn,a[download],button[data-export]{display:none!important;visibility:hidden!important;pointer-events:none!important}\n";
    }
    if ($noCopy) {
        $css .= "html,body,body *:not(input):not(textarea){-webkit-user-select:none!important;-moz-user-select:none!important;-ms-user-select:none!important;user-select:none!important;-webkit-touch-callout:none!important}\n";
    }
    $css .= ".pd-shield-toast{position:fixed;bottom:22px;left:50%;transform:translateX(-50%);background:#991b1b;color:#fff;padding:8px 16px;border-radius:999px;font:600 13px system-ui,-apple-system,sans-serif;z-index:2147483647;box-shadow:0 8px 24px rgba(0,0,0,.25);pointer-events:none}\n";
    $css .= "</style>\n";

    $jsCfg = json_encode([
        'noExport' => $noExport,
        'noPrint' => $noPrint,
        'noCopy' => $noCopy,
        'antiScrape' => $antiScrape,
        'watermark' => $watermark,
        'wmText' => $wmLabel,
    ], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP);

    $js = <<<HTML
<script data-pd-shield="1">(function(){
  var P = {$jsCfg};
  var toastTimer = null;
  function warn(msg){
    try {
      var el = document.getElementById('__pdShieldToast');
      if (!el) {
        el = document.createElement('div');
        el.id = '__pdShieldToast';
        el.className = 'pd-shield-toast';
        (document.body || document.documentElement).appendChild(el);
      }
      el.textContent = msg || '当前内容受安全策略保护，禁止此操作';
      el.style.display = 'block';
      clearTimeout(toastTimer);
      toastTimer = setTimeout(function(){ if (el) el.style.display = 'none'; }, 2400);
    } catch(e){}
  }

  // 1. 禁止自动化抓取 / WebDriver 检测
  if (P.antiScrape) {
    try {
      if (navigator.webdriver === true) {
        document.documentElement.innerHTML = '<body style="font:16px system-ui;padding:48px;text-align:center;color:#991b1b">检测到自动化抓取环境，已禁止访问受保护内容。</body>';
        return;
      }
    } catch(e){}
  }

  // 2. 禁止打印（window.print + beforeprint + 快捷键）
  if (P.noPrint) {
    try {
      var blockedPrint = function(){ warn('安全策略：禁止打印或另存为 PDF'); return false; };
      Object.defineProperty(window, 'print', { value: blockedPrint, writable: false, configurable: false });
    } catch(e) { try { window.print = function(){ warn('安全策略：禁止打印'); }; } catch(e2){} }
    window.addEventListener('beforeprint', function(e){
      if (document.body) document.body.style.visibility = 'hidden';
      warn('安全策略：禁止打印或导出 PDF');
    });
    window.addEventListener('afterprint', function(){
      if (document.body) document.body.style.visibility = '';
    });
  }

  // 3. 禁止导出 PDF / HTML / PNG（拦截内置导出按钮、window.open、a[download]、canvas导出、Blob下载）
  if (P.noExport) {
    try {
      var origOpen = window.open;
      window.open = function(url){
        // 阻止 cockpit printSec() 打开空白打印窗口或 blob/data 导出窗口
        if (!url || /^(about:blank|blob:|data:)/i.test(String(url))) {
          warn('安全策略：禁止导出或打印页面内容');
          return null;
        }
        return origOpen ? origOpen.apply(this, arguments) : null;
      };
    } catch(e){}

    // 拦截 <a download> 或 blob:/data: 下载
    document.addEventListener('click', function(e){
      var a = e.target && e.target.closest ? e.target.closest('a,button') : null;
      if (!a) return;
      if (a.tagName === 'A') {
        var href = a.getAttribute('href') || '';
        if (a.hasAttribute('download') || /^(blob:|data:)/i.test(href)) {
          e.preventDefault(); e.stopImmediatePropagation();
          warn('安全策略：禁止导出或下载文件');
          return false;
        }
      }
      if (a.classList && (a.classList.contains('ckr-share-btn') || a.closest('.ckr-menu'))) {
        e.preventDefault(); e.stopImmediatePropagation();
        warn('安全策略：禁止导出 PDF / HTML / PNG');
        return false;
      }
    }, true);

    try {
      var origAnchorClick = HTMLAnchorElement.prototype.click;
      HTMLAnchorElement.prototype.click = function(){
        var href = this.getAttribute('href') || this.href || '';
        if (this.hasAttribute('download') || this.download || /^(blob:|data:)/i.test(href)) {
          warn('安全策略：禁止导出 PDF / HTML / PNG');
          return;
        }
        return origAnchorClick.apply(this, arguments);
      };
    } catch(e){}

    // 拦截 canvas 导出为 PNG/JPEG/WebP（不影响图表正常绘制，仅拦截导出 API）
    try {
      if (window.HTMLCanvasElement) {
        HTMLCanvasElement.prototype.toDataURL = function(){
          warn('安全策略：禁止导出 PNG 图片');
          return 'data:image/gif;base64,R0lGODlhAQABAIAAAAAAAP///ywAAAAAAQABAAACAUwAOw==';
        };
        HTMLCanvasElement.prototype.toBlob = function(cb){
          warn('安全策略：禁止导出 PNG 图片');
          if (typeof cb === 'function') cb(null);
        };
      }
    } catch(e){}

    // 拦截文档/图片类 Blob URL（保留无类型/JS Worker Blob，不破坏驾驶舱数据解压）
    try {
      if (window.URL && URL.createObjectURL) {
        var origCreateObj = URL.createObjectURL.bind(URL);
        URL.createObjectURL = function(obj){
          var t = (obj && typeof obj.type === 'string') ? obj.type.toLowerCase() : '';
          if (t && /(text\/html|application\/pdf|image\/|text\/csv|application\/octet-stream|application\/zip|ms-excel|spreadsheet)/.test(t)) {
            warn('安全策略：禁止导出 HTML / PDF / PNG 文件');
            return 'about:blank';
          }
          return origCreateObj(obj);
        };
      }
    } catch(e){}

    // 清理页面动态注入的导出/分享按钮
    function stripExportControls(root){
      if (!root || !root.querySelectorAll) return;
      root.querySelectorAll('.ckr-share-btn,.ckr-menu,[data-a="pdf"],[data-a="html"],[data-a="png"],a[download]').forEach(function(el){
        try { el.remove(); } catch(e){}
      });
    }
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', function(){ stripExportControls(document); });
    else stripExportControls(document);
    if (window.MutationObserver && document.documentElement) {
      new MutationObserver(function(muts){
        muts.forEach(function(m){
          m.addedNodes.forEach(function(n){
            if (n.nodeType !== 1) return;
            if (n.matches && n.matches('.ckr-share-btn,.ckr-menu,[data-a="pdf"],[data-a="html"],[data-a="png"]')) {
              try { n.remove(); } catch(e){}
            } else {
              stripExportControls(n);
            }
          });
        });
      }).observe(document.documentElement, { childList: true, subtree: true });
    }
  }

  // 4. 禁止快捷键保存/打印/复制/查看源码/开发者工具 & 右键菜单
  if (P.noExport || P.noPrint || P.noCopy) {
    document.addEventListener('keydown', function(e){
      var k = (e.key || '').toLowerCase();
      var mod = e.ctrlKey || e.metaKey;
      if (P.noPrint && mod && k === 'p') { e.preventDefault(); e.stopImmediatePropagation(); warn('安全策略：禁止打印'); return false; }
      if (P.noExport && mod && (k === 's' || k === 'u')) { e.preventDefault(); e.stopImmediatePropagation(); warn('安全策略：禁止保存或查看源码'); return false; }
      if (P.noCopy && mod && (k === 'c' || k === 'x' || k === 'a')) {
        var tag = (e.target && e.target.tagName) ? e.target.tagName.toUpperCase() : '';
        if (tag !== 'INPUT' && tag !== 'TEXTAREA') {
          e.preventDefault(); e.stopImmediatePropagation(); warn('安全策略：禁止复制受保护内容'); return false;
        }
      }
      if ((P.noExport || P.antiScrape) && (k === 'f12' || (mod && e.shiftKey && (k === 'i' || k === 'j' || k === 'c')) || (e.metaKey && e.altKey && (k === 'i' || k === 'j' || k === 'u')))) {
        e.preventDefault(); e.stopImmediatePropagation(); warn('安全策略：禁止抓取或调试受保护内容'); return false;
      }
    }, true);
  }
  if (P.noCopy || P.noExport) {
    ['contextmenu', 'copy', 'cut', 'dragstart'].forEach(function(ev){
      document.addEventListener(ev, function(e){
        var tag = (e.target && e.target.tagName) ? e.target.tagName.toUpperCase() : '';
        if ((ev === 'copy' || ev === 'cut') && (tag === 'INPUT' || tag === 'TEXTAREA')) return;
        e.preventDefault();
        if (ev === 'contextmenu' || ev === 'copy') warn('安全策略：当前页面禁止右键与复制');
        return false;
      }, true);
    });
  }

  // 5. 防篡改动态溯源水印
  if (P.watermark && P.wmText) {
    function makeWatermarkSvg(txt){
      var safe = String(txt).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;');
      var svg = '<svg xmlns="http://www.w3.org/2000/svg" width="340" height="200">'
        + '<text x="170" y="105" text-anchor="middle" fill="rgba(15,23,42,0.065)" '
        + 'font-family="system-ui,-apple-system,sans-serif" font-size="13" font-weight="600" '
        + 'transform="rotate(-24 170 105)">' + safe + '</text></svg>';
      return 'url("data:image/svg+xml;charset=utf-8,' + encodeURIComponent(svg) + '")';
    }
    var bgImg = makeWatermarkSvg(P.wmText);
    function ensureWm(){
      if (!document.body) return;
      var wm = document.getElementById('__pdWatermark');
      if (!wm) {
        wm = document.createElement('div');
        wm.id = '__pdWatermark';
        wm.setAttribute('aria-hidden', 'true');
        document.body.appendChild(wm);
      }
      wm.style.cssText = 'position:fixed!important;inset:0!important;z-index:2147483646!important;pointer-events:none!important;background-repeat:repeat!important;background-image:' + bgImg + '!important;opacity:1!important;display:block!important;visibility:visible!important;';
    }
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', ensureWm);
    else ensureWm();
    setInterval(ensureWm, 2500);
  }
})();</script>
HTML;

    return $css . $js;
}

/**
 * 往 HTML 字符串安全注入额外片段（优先 </body> 前，否则 </head> 前，否则末尾），
 * 并在存在 ?t= / ?_pdv= 时自动改写 <meta http-equiv="refresh" content="0; url=..."> 相对跳转目标。
 */
function pd_inject_html_response(string $html, string $snippet, string $shareToken = '', string $pageToken = ''): string {
    if ($shareToken !== '' || $pageToken !== '') {
        $qs = [];
        if ($shareToken !== '') $qs['t'] = $shareToken;
        if ($pageToken !== '') $qs['_pdv'] = $pageToken;
        $html = (string)preg_replace_callback(
            '/(<meta\b[^>]*http-equiv=["\']?refresh["\']?[^>]*content=["\']\s*\d+\s*;\s*url=)([^"\'>\s]+)([^"\']*["\'][^>]*>)/i',
            static function (array $m) use ($qs): string {
                $url = $m[2];
                if (preg_match('/^(?:https?:|javascript:|data:)/i', $url)) return $m[0];
                $parts = explode('#', $url, 2);
                $base = $parts[0];
                $hash = isset($parts[1]) ? ('#' . $parts[1]) : '';
                $sep = str_contains($base, '?') ? '&' : '?';
                return $m[1] . $base . $sep . http_build_query($qs) . $hash . $m[3];
            },
            $html
        );
    }
    if ($snippet === '') return $html;
    $pos = stripos($html, '</body>');
    if ($pos !== false) {
        return substr($html, 0, $pos) . "\n" . $snippet . "\n" . substr($html, $pos);
    }
    $posH = stripos($html, '</head>');
    if ($posH !== false) {
        return substr($html, 0, $posH) . "\n" . $snippet . "\n" . substr($html, $posH);
    }
    return $html . "\n" . $snippet;
}
