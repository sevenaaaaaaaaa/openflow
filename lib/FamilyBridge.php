<?php
declare(strict_types=1);
/**
 * FamilyBridge — 跨语言 Service / Client 插件统一通信与嵌入桥（Platform v3）
 *
 * 统一承载 5 项平台基础设施，消除各插件重复造轮子：
 *  1. 统一配置存储（data/plugins/{id}/bridge.json）与安全 Secret 管理
 *  2. 带超时/HMAC-SHA256/幂等键/多租户头的 Service HTTP 代理请求
 *  3. 带 60 秒缓存的非阻塞健康检查（永不拖慢后台首屏）
 *  4. 统一主体 ForwardAuth 签名头生成与校验（解 B1/B4）
 *  5. 一次性 60 秒桌面配对码签发与兑换（供 Litmus/LinkTo/Liana/ZeroZen 等 client 连接器）
 *  6. Level-2 微前端嵌入容器 HTML 生成（自动接入 assets/openflow-bridge.js）
 */

class FamilyBridge
{
    private const HEALTH_TTL = 60;

    private static function dataDir(string $pluginId): string
    {
        $safe = preg_replace('/[^a-z0-9_-]/i', '', $pluginId);
        return (defined('DATA_DIR') ? DATA_DIR : (__DIR__ . '/../data')) . '/plugins/' . $safe;
    }

    public static function config(string $pluginId): array
    {
        $file = self::dataDir($pluginId) . '/bridge.json';
        return function_exists('json_read') ? json_read($file) : [];
    }

    public static function saveConfig(string $pluginId, array $cfg): bool
    {
        $file = self::dataDir($pluginId) . '/bridge.json';
        return function_exists('json_write') ? json_write($file, $cfg) : false;
    }

    /**
     * 获取或生成平台级 ForwardAuth 内部签名主密钥（落盘 data/platform-auth.key，永不入库）
     */
    public static function internalAuthSecret(): string
    {
        $env = getenv('OF_GATEWAY_SECRET');
        if (is_string($env) && trim($env) !== '') return trim($env);
        $file = (defined('DATA_DIR') ? DATA_DIR : (__DIR__ . '/../data')) . '/platform-auth.key';
        if (is_file($file)) {
            $k = trim((string)@file_get_contents($file));
            if ($k !== '') return $k;
        }
        $k = 'ofgw_' . bin2hex(random_bytes(24));
        @mkdir(dirname($file), 0755, true);
        @file_put_contents($file, $k . "\n", LOCK_EX);
        @chmod($file, 0600);
        return $k;
    }

    /**
     * 获取双活轮换期上一代签名密钥（OF_GATEWAY_SECRET_PREV 或 data/platform-auth.prev.key）
     */
    public static function internalAuthPrevSecret(): string
    {
        $env = getenv('OF_GATEWAY_SECRET_PREV');
        if (is_string($env) && trim($env) !== '') return trim($env);
        $file = (defined('DATA_DIR') ? DATA_DIR : (__DIR__ . '/../data')) . '/platform-auth.prev.key';
        if (is_file($file)) {
            $k = trim((string)@file_get_contents($file));
            if ($k !== '') return $k;
        }
        return '';
    }

    /**
     * 返回当前所有有效验签密钥（主密钥 + 轮换过渡期旧密钥），支持零停机双活轮换
     *
     * @return list<string>
     */
    public static function internalAuthSecrets(): array
    {
        $primary = self::internalAuthSecret();
        $prev = self::internalAuthPrevSecret();
        $list = [$primary];
        if ($prev !== '' && !hash_equals($primary, $prev)) {
            $list[] = $prev;
        }
        return $list;
    }

    /**
     * 原子轮换本地 ForwardAuth 密钥：旧主密钥降级为 prev 保留双活验签窗口，新主密钥立即生效。
     *
     * @return array{ok:bool,rotated_at:string,has_prev:bool,fingerprint:string,prev_fingerprint:string,env_override:bool}
     */
    public static function rotateAuthSecret(?string $newSecret = null): array
    {
        $dir = defined('DATA_DIR') ? DATA_DIR : (__DIR__ . '/../data');
        @mkdir($dir, 0755, true);
        $keyFile = $dir . '/platform-auth.key';
        $prevFile = $dir . '/platform-auth.prev.key';

        $old = is_file($keyFile) ? trim((string)@file_get_contents($keyFile)) : '';
        if ($old === '') {
            $old = self::internalAuthSecret();
        }
        $next = ($newSecret !== null && trim($newSecret) !== '')
            ? trim($newSecret)
            : ('ofgw_' . bin2hex(random_bytes(24)));

        @file_put_contents($prevFile, $old . "\n", LOCK_EX);
        @chmod($prevFile, 0600);
        @file_put_contents($keyFile, $next . "\n", LOCK_EX);
        @chmod($keyFile, 0600);

        $envOverride = is_string(getenv('OF_GATEWAY_SECRET')) && trim((string)getenv('OF_GATEWAY_SECRET')) !== '';
        return [
            'ok'               => true,
            'rotated_at'       => gmdate('Y-m-d\TH:i:s\Z'),
            'has_prev'         => $old !== '',
            'fingerprint'      => substr(hash('sha256', $next), 0, 12),
            'prev_fingerprint' => substr(hash('sha256', $old), 0, 12),
            'env_override'     => $envOverride,
        ];
    }

    /**
     * 为统一主体生成 ForwardAuth 签名请求头（供 Caddy/Nginx 透传给下游多语言 Service 插件）。
     *
     * @return array<string,string>
     */
    public static function buildActorHeaders(array $actor, ?string $secret = null): array
    {
        $sec = $secret ?? self::internalAuthSecret();
        $ts = (string)time();
        $actorType = (string)($actor['actor_type'] ?? 'member');
        $actorId   = (string)($actor['id'] ?? '');
        $email     = (string)($actor['email'] ?? '');
        $role      = (string)($actor['role'] ?? 'member');
        $tenant    = (string)($actor['tenant'] ?? (defined('OF_TENANT_ID') && (string)OF_TENANT_ID !== '' ? (string)OF_TENANT_ID : 'default'));
        $perms     = implode(',', array_map('strval', (array)($actor['permissions'] ?? [])));

        $canonical = implode("\n", [$ts, $actorType, $actorId, $role, $tenant]);
        $sig = 'sha256=' . hash_hmac('sha256', $canonical, $sec);

        return [
            'X-OpenFlow-Actor-Type'  => $actorType,
            'X-OpenFlow-Actor-Id'    => $actorId,
            'X-OpenFlow-User-Email'  => $email,
            'X-OpenFlow-Role'        => $role,
            'X-OpenFlow-Tenant'      => $tenant,
            'X-OpenFlow-Permissions' => $perms,
            'X-OpenFlow-Timestamp'   => $ts,
            'X-OpenFlow-Signature'   => $sig,
        ];
    }

    /**
     * 校验下游收到的 ForwardAuth 头签名（允许 ±300 秒时钟偏移；支持双活密钥轮换）。
     *
     * @param array<string,mixed>       $headers
     * @param string|list<string>|null  $secret  留空时自动尝试主密钥与 OF_GATEWAY_SECRET_PREV
     */
    public static function verifyActorHeaders(array $headers, string|array|null $secret = null, int $skew = 300): bool
    {
        $secrets = match (true) {
            is_array($secret)  => array_values(array_filter(array_map('strval', $secret), static fn(string $s): bool => $s !== '')),
            is_string($secret) => ($secret !== '' ? [$secret] : []),
            default            => self::internalAuthSecrets(),
        };
        if ($secrets === []) return false;

        $norm = [];
        foreach ($headers as $k => $v) $norm[strtolower((string)$k)] = (string)$v;
        $ts = $norm['x-openflow-timestamp'] ?? '';
        $sig = $norm['x-openflow-signature'] ?? '';
        if ($ts === '' || $sig === '' || abs(time() - (int)$ts) > $skew) return false;
        $canonical = implode("\n", [
            $ts,
            $norm['x-openflow-actor-type'] ?? '',
            $norm['x-openflow-actor-id'] ?? '',
            $norm['x-openflow-role'] ?? '',
            $norm['x-openflow-tenant'] ?? '',
        ]);
        foreach ($secrets as $sec) {
            $expect = 'sha256=' . hash_hmac('sha256', $canonical, $sec);
            if (hash_equals($expect, $sig)) {
                return true;
            }
        }
        return false;
    }

    /**
     * 向 Service 插件发起带超时与 HMAC 签名的 HTTP 请求（失败永不抛异常）。
     *
     * @return array{ok:bool,status:int,data:mixed,raw:string,error:string}
     */
    public static function request(string $pluginId, string $method, string $path, ?array $body = null, array $opts = []): array
    {
        $cfg = self::config($pluginId);
        $base = rtrim((string)($opts['base_url'] ?? $cfg['upstream'] ?? ''), '/');
        if ($base === '') {
            return ['ok' => false, 'status' => 0, 'data' => null, 'raw' => '', 'error' => "插件 {$pluginId} 未配置服务地址（upstream）"];
        }
        $url = $base . '/' . ltrim($path, '/');
        $rawBody = $body !== null ? (json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}') : '';
        $ts = (string)time();
        $tenant = defined('OF_TENANT_ID') && (string)OF_TENANT_ID !== '' ? (string)OF_TENANT_ID : 'default';

        $headers = [
            'Accept: application/json',
            'X-OpenFlow-Tenant: ' . $tenant,
            'X-OpenFlow-Timestamp: ' . $ts,
        ];
        if (!empty($opts['idempotency_key'])) {
            $headers[] = 'X-Idempotency-Key: ' . (string)$opts['idempotency_key'];
        }
        if ($body !== null) {
            $headers[] = 'Content-Type: application/json; charset=utf-8';
        }
        $token = (string)($opts['token'] ?? $cfg['token'] ?? '');
        if ($token !== '') {
            $headers[] = 'Authorization: Bearer ' . $token;
        }
        $secret = (string)($opts['secret'] ?? $cfg['secret'] ?? '');
        if ($secret !== '') {
            $headers[] = 'X-OpenFlow-Signature: sha256=' . hash_hmac('sha256', $ts . '.' . $rawBody, $secret);
        }
        if (!empty($opts['actor']) && is_array($opts['actor'])) {
            foreach (self::buildActorHeaders($opts['actor']) as $hk => $hv) {
                $headers[] = $hk . ': ' . $hv;
            }
        }

        $timeout = max(1, min(30, (int)($opts['timeout'] ?? 4)));
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST  => strtoupper($method),
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => min(2, $timeout),
            CURLOPT_TIMEOUT        => $timeout,
        ]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $rawBody);
        }
        $raw = curl_exec($ch);
        $err = curl_error($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        unset($ch);

        if ($raw === false) {
            return ['ok' => false, 'status' => 0, 'data' => null, 'raw' => '', 'error' => $err ?: '连接失败'];
        }
        $decoded = json_decode((string)$raw, true);
        return [
            'ok'     => $code >= 200 && $code < 300,
            'status' => $code,
            'data'   => $decoded,
            'raw'    => (string)$raw,
            'error'  => ($code >= 200 && $code < 300) ? '' : ("HTTP {$code}"),
        ];
    }

    /**
     * 非阻塞健康探针（60 秒缓存，支持注入自定义探针用于单测）
     *
     * @return array{ok:bool,status:string,latency_ms:int,checked_at:int,detail:string}
     */
    public static function health(string $pluginId, array $serviceSpec = [], bool $forceRefresh = false, ?callable $probe = null): array
    {
        $cacheFile = self::dataDir($pluginId) . '/health.json';
        if (!$forceRefresh && is_file($cacheFile) && function_exists('json_read')) {
            $cached = json_read($cacheFile);
            if (!empty($cached['checked_at']) && (time() - (int)$cached['checked_at']) < self::HEALTH_TTL) {
                return $cached;
            }
        }

        $cfg = self::config($pluginId);
        $upstream = trim((string)($cfg['upstream'] ?? ($serviceSpec['default_upstream'] ?? '')));
        if ($upstream === '') {
            return ['ok' => false, 'status' => 'unconfigured', 'latency_ms' => 0, 'checked_at' => time(), 'detail' => '未配置服务地址'];
        }
        $healthPath = (string)($serviceSpec['health'] ?? '/api/health');

        $t0 = microtime(true);
        if ($probe) {
            $res = call_user_func($probe, $upstream, $healthPath);
        } else {
            $res = self::request($pluginId, 'GET', $healthPath, null, ['base_url' => $upstream, 'timeout' => 2]);
        }
        $ms = (int)round((microtime(true) - $t0) * 1000);

        $out = [
            'ok'         => !empty($res['ok']),
            'status'     => !empty($res['ok']) ? 'healthy' : 'unreachable',
            'latency_ms' => $ms,
            'checked_at' => time(),
            'detail'     => !empty($res['ok']) ? ('HTTP ' . ($res['status'] ?? 200)) : (string)($res['error'] ?? '不可达'),
        ];
        if (function_exists('json_write')) json_write($cacheFile, $out);
        return $out;
    }

    /**
     * 为桌面/浏览器 Client 连接器签发 60 秒一次性配对码（Litmus / LinkTo / Liana / ZeroZen 共用）
     *
     * @return array{ok:bool,code:string,expires_at:int,deep_link:string}
     */
    public static function issuePairingCode(string $pluginId, array $actor, array $scopes = ['read'], int $ttl = 60, string $scheme = ''): array
    {
        $code = 'ofp_' . bin2hex(random_bytes(16));
        $exp = time() + max(15, min(600, $ttl));
        $file = self::dataDir($pluginId) . '/pairing-codes.json';

        $record = [
            'hash'       => hash('sha256', $code),
            'actor'      => $actor,
            'scopes'     => array_values(array_unique(array_map('strval', $scopes))),
            'exp'        => $exp,
            'used'       => false,
            'created_at' => date('c'),
        ];

        $mutate = function (array $list) use ($record): array {
            $list = array_values(array_filter($list, fn($x) => is_array($x) && (int)($x['exp'] ?? 0) > time()));
            $list[] = $record;
            return array_slice($list, -50);
        };
        if (function_exists('json_update')) json_update($file, $mutate);
        elseif (function_exists('json_write')) json_write($file, $mutate(json_read($file)));

        $site = function_exists('site_config_get') ? rtrim((string)site_config_get('site_url', ''), '/') : '';
        $deepLink = $scheme !== '' ? ($scheme . '://connect?site=' . urlencode($site) . '&code=' . urlencode($code)) : '';
        return ['ok' => true, 'code' => $code, 'expires_at' => $exp, 'deep_link' => $deepLink];
    }

    /**
     * 客户端拿一次性配对码兑换持久 PAT Token（落库仅存哈希，明文 Token 仅返回一次）
     *
     * @return array{ok:bool,token?:string,token_id?:string,scopes?:array,actor?:array,error?:string}
     */
    public static function redeemPairingCode(string $pluginId, string $code, string $deviceName = 'Desktop'): array
    {
        if ($code === '') return ['ok' => false, 'error' => '缺少配对码'];
        $hash = hash('sha256', $code);
        $file = self::dataDir($pluginId) . '/pairing-codes.json';
        $matched = null;
        $err = '配对码无效';

        $consume = function (array $list) use ($hash, &$matched, &$err): array {
            foreach ($list as $i => $item) {
                if (!is_array($item) || ($item['hash'] ?? '') !== $hash) continue;
                if (!empty($item['used'])) { $err = '配对码已使用'; return $list; }
                if ((int)($item['exp'] ?? 0) < time()) { $err = '配对码已过期'; return $list; }
                $list[$i]['used'] = true;
                $list[$i]['used_at'] = date('c');
                $matched = $item;
                return $list;
            }
            return $list;
        };

        if (function_exists('json_update')) json_update($file, $consume);
        elseif (function_exists('json_read')) {
            $next = $consume(json_read($file));
            if ($matched) json_write($file, $next);
        }

        if (!$matched) return ['ok' => false, 'error' => $err];

        $pat = 'ofc_' . bin2hex(random_bytes(24));
        $tokenFile = self::dataDir($pluginId) . '/client-tokens.json';
        $entry = [
            'id'         => 'tok_' . bin2hex(random_bytes(6)),
            'hash'       => hash('sha256', $pat),
            'device'     => mb_substr(trim($deviceName) ?: 'Desktop', 0, 80),
            'actor'      => $matched['actor'] ?? [],
            'scopes'     => $matched['scopes'] ?? ['read'],
            'created_at' => date('c'),
            'revoked'    => false,
        ];
        $append = function (array $tokens) use ($entry): array {
            $tokens[] = $entry;
            return array_slice($tokens, -100);
        };
        if (function_exists('json_update')) json_update($tokenFile, $append);
        elseif (function_exists('json_write')) json_write($tokenFile, $append(json_read($tokenFile)));

        return ['ok' => true, 'token' => $pat, 'token_id' => $entry['id'], 'scopes' => $entry['scopes'], 'actor' => $entry['actor']];
    }

    /** 校验客户端 PAT Token 是否有效且具备所需 scope */
    public static function verifyClientToken(string $pluginId, string $pat, string $requiredScope = ''): ?array
    {
        if ($pat === '') return null;
        $hash = hash('sha256', $pat);
        $tokens = function_exists('json_read') ? json_read(self::dataDir($pluginId) . '/client-tokens.json') : [];
        foreach ($tokens as $t) {
            if (!is_array($t) || !empty($t['revoked'])) continue;
            if (!hash_equals((string)($t['hash'] ?? ''), $hash)) continue;
            $scopes = (array)($t['scopes'] ?? []);
            if ($requiredScope !== '' && !in_array($requiredScope, $scopes, true) && !in_array('*', $scopes, true)) {
                return null;
            }
            return $t;
        }
        return null;
    }

    /**
     * 渲染 Level-2 微前端嵌入宿主容器（自动加载 assets/openflow-bridge.js，同步主题与全屏控制）
     */
    public static function renderEmbeddedHost(string $pluginId, string $iframeSrc, array $opts = []): string
    {
        $title = htmlspecialchars((string)($opts['title'] ?? $pluginId), ENT_QUOTES, 'UTF-8');
        $src   = htmlspecialchars($iframeSrc, ENT_QUOTES, 'UTF-8');
        $pid   = htmlspecialchars($pluginId, ENT_QUOTES, 'UTF-8');
        $ver   = defined('OF_ADMIN_UI_VER') ? OF_ADMIN_UI_VER : '20261208a';
        $h     = max(480, (int)($opts['min_height'] ?? 720));

        return '<div class="of-embed-shell" data-of-embed="' . $pid . '" style="display:flex;flex-direction:column;gap:10px">'
            . '<div style="display:flex;align-items:center;justify-content:space-between;padding:8px 12px;background:var(--surface-2);border:1px solid var(--border);border-radius:10px">'
            . '<span style="font-weight:600;font-size:13.5px">' . $title . '</span>'
            . '<div style="display:flex;gap:8px">'
            . '<button type="button" class="btn btn-ghost btn-sm" data-of-embed-fullscreen="' . $pid . '">全屏展开</button>'
            . '<a class="btn btn-ghost btn-sm" href="' . $src . '" target="_blank" rel="noopener">新窗口打开 ↗</a>'
            . '</div></div>'
            . '<iframe id="of-frame-' . $pid . '" src="' . $src . '" title="' . $title . '" '
            . 'style="width:100%;min-height:' . $h . 'px;border:1px solid var(--border);border-radius:12px;background:var(--surface)" '
            . 'sandbox="allow-same-origin allow-scripts allow-forms allow-popups allow-downloads"></iframe>'
            . '<script src="/assets/openflow-bridge.js?v=' . htmlspecialchars($ver, ENT_QUOTES, 'UTF-8') . '"></script>'
            . '<script>window.OpenFlowBridge && window.OpenFlowBridge.attachHost("of-frame-' . $pid . '", "' . $pid . '");</script>'
            . '</div>';
    }
}
