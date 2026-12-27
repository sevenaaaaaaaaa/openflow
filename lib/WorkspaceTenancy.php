<?php
declare(strict_types=1);
/**
 * WorkspaceTenancy —— V5 邀请制独立工作空间（多租户隔离 / 独立配额 / 安全边界）
 *
 * 在 ProjectProfiles（项目档案隔离）之上再进一步：
 *   - 每个受邀 workspace 有独立目录 DATA_DIR/workspaces/{id}/：
 *       workspace.json  元数据（0600，仅保存会话 token 的 sha256 哈希，不存明文）
 *       tenant/         完整隔离的运行时 DATA_DIR（settings / articles / db / uploads / profiles ...）
 *   - 会话进入 workspace 后，admin/config.php 会把 DATA_DIR 切到该 workspace 的 tenant/，
 *     全仓所有读写自动落在自己的隔离数据目录，跨工作空间不可见；
 *   - 每个 workspace 独立配额（articles / landing_pages / contacts / mcp_tokens / members / orders / storage_mb），
 *     超限由 workspace_quota_consume() 拦截；
 *   - 安全边界：workspace id 白名单化、tenant 路径必须在 base/workspaces/{id}/tenant 内、
 *     会话 token 每次请求与 0600 workspace.json 中的哈希用 hash_equals 校验。
 */

if (!function_exists('workspace_base_dir')) {

    function workspace_base_data_dir(): string
    {
        return defined('OF_BASE_DATA_DIR') ? (string)OF_BASE_DATA_DIR : (defined('DATA_DIR') ? (string)DATA_DIR : dirname(__DIR__) . '/data');
    }

    function workspace_base_dir(): string
    {
        return rtrim(workspace_base_data_dir(), '/') . '/workspaces';
    }

    function workspace_safe_id(string $id): string
    {
        $clean = strtolower(trim($id));
        $clean = (string)preg_replace('/[^a-z0-9-]+/', '-', $clean);
        $clean = trim($clean, '-');
        if ($clean === '' || str_contains($clean, '..')) return '';
        return substr($clean, 0, 48);
    }

    function workspace_dir(string $id): string
    {
        $safe = workspace_safe_id($id);
        return workspace_base_dir() . ($safe !== '' ? '/' . $safe : '');
    }

    function workspace_manifest_file(string $id): string
    {
        $dir = workspace_dir($id);
        return $dir !== '' ? $dir . '/workspace.json' : '';
    }

    function workspace_tenant_dir(string $id): string
    {
        $dir = workspace_dir($id);
        return $dir !== '' ? $dir . '/tenant' : '';
    }

    /** @return array<string,mixed>|null 完整 manifest（含 token 哈希，仅供服务端内部使用） */
    function workspace_get(string $id): ?array
    {
        $safe = workspace_safe_id($id);
        if ($safe === '') return null;
        $file = workspace_manifest_file($safe);
        if (!is_file($file)) return null;
        $raw = @file_get_contents($file);
        if (!is_string($raw) || trim($raw) === '') return null;
        $data = json_decode($raw, true);
        return is_array($data) ? $data : null;
    }

    /** 配置启动期用的纯文件校验（不依赖自动加载） */
    function workspace_bootstrap_lookup(string $id, string $token): ?array
    {
        $safe = workspace_safe_id($id);
        if ($safe === '' || $token === '') return null;
        $file = workspace_base_dir() . '/' . $safe . '/workspace.json';
        if (!is_file($file)) return null;
        $raw = @file_get_contents($file);
        $data = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($data)) return null;
        if (($data['status'] ?? 'active') !== 'active') return null;
        $expiresAt = trim((string)($data['expires_at'] ?? ''));
        if ($expiresAt !== '') {
            $expTs = strtotime($expiresAt);
            if ($expTs !== false && $expTs < time()) return null;
        }
        $hash = (string)($data['access_token_hash'] ?? '');
        if ($hash === '' || !hash_equals($hash, hash('sha256', $token))) return null;
        return $data;
    }

    /**
     * 列出全部 workspace 摘要（默认剥离 token 哈希）
     *
     * @return list<array<string,mixed>>
     */
    function workspace_list(bool $redact = true): array
    {
        $base = workspace_base_dir();
        if (!is_dir($base)) return [];
        $out = [];
        foreach (glob($base . '/*/workspace.json') ?: [] as $file) {
            $raw = @file_get_contents($file);
            $data = is_string($raw) ? json_decode($raw, true) : null;
            if (!is_array($data)) continue;
            if ($redact) unset($data['access_token_hash']);
            $out[] = $data;
        }
        usort($out, static fn(array $a, array $b): int => strcmp((string)($b['created_at'] ?? ''), (string)($a['created_at'] ?? '')));
        return $out;
    }

    /** @return list<array<string,mixed>> 可对外展示的 workspace 摘要 */
    function workspace_public_list(): array
    {
        $out = [];
        foreach (workspace_list() as $w) {
            $out[] = workspace_public_summary($w);
        }
        return $out;
    }

    /** @param array<string,mixed> $w @return array<string,mixed> */
    function workspace_public_summary(array $w): array
    {
        return [
            'id'              => (string)($w['id'] ?? ''),
            'name'            => (string)($w['name'] ?? ''),
            'owner_name'      => (string)($w['owner_name'] ?? ''),
            'owner_username'  => (string)($w['owner_username'] ?? ''),
            'owner_email_masked' => function_exists('privacy_mask_email') ? privacy_mask_email((string)($w['owner_email'] ?? '')) : (string)($w['owner_email'] ?? ''),
            'persona_pack'    => (string)($w['persona_pack'] ?? ''),
            'persona_name'    => (string)($w['persona_name'] ?? ''),
            'invite_code'     => (string)($w['invite_code'] ?? ''),
            'status'          => (string)($w['status'] ?? 'active'),
            'status_effective'=> workspace_effective_status($w),
            'expires_at'      => (string)($w['expires_at'] ?? ''),
            'plan'            => (string)($w['plan'] ?? ''),
            'is_demo'         => !empty($w['is_demo']),
            'quota'           => (array)($w['quota'] ?? []),
            'usage'           => (array)($w['usage'] ?? []),
            'profile_id'      => (string)($w['profile_id'] ?? ''),
            'created_at'      => (string)($w['created_at'] ?? ''),
            'activated_at'    => (string)($w['activated_at'] ?? ''),
            'first_output_at' => (string)($w['first_output_at'] ?? ''),
            'last_seen_at'    => (string)($w['last_seen_at'] ?? ''),
            'suspended_at'    => (string)($w['suspended_at'] ?? ''),
        ];
    }

    /** 默认配额资源定义（展示用） @return array<string,string> */
    function workspace_quota_resources(): array
    {
        return [
            'articles'      => '内容文章',
            'landing_pages' => '落地页',
            'contacts'      => '线索 / 联系人',
            'mcp_tokens'    => 'Agent / MCP 令牌',
            'members'       => '会员',
            'orders'        => '订单',
            'storage_mb'    => '存储空间 (MB)',
        ];
    }

    /** @return array<string,int> */
    function workspace_default_quota(string $personaPack = ''): array
    {
        $fallback = [
            'articles' => 60, 'landing_pages' => 12, 'contacts' => 1000, 'mcp_tokens' => 5,
            'members' => 200, 'orders' => 100, 'storage_mb' => 512,
        ];
        if ($personaPack !== '' && function_exists('persona_pack_get')) {
            $p = persona_pack_get($personaPack);
            if (is_array($p) && is_array($p['quota'] ?? null)) {
                return array_merge($fallback, array_map('intval', $p['quota']));
            }
        }
        return $fallback;
    }

    /**
     * 创建一个隔离工作空间（目录 + tenant 数据目录 + 0600 manifest）
     *
     * @param array<string,mixed> $in
     * @return array{ok:bool,workspace?:array<string,mixed>,tenant_dir?:string,error?:string}
     */
    function workspace_create(array $in): array
    {
        $name = trim((string)($in['name'] ?? ''));
        $ownerEmail = strtolower(trim((string)($in['owner_email'] ?? '')));
        $ownerName = trim((string)($in['owner_name'] ?? ''));
        $ownerUsername = trim((string)($in['owner_username'] ?? ''));
        $ownerPasswordHash = (string)($in['owner_password_hash'] ?? '');
        if ($name === '' || $ownerEmail === '' || $ownerName === '' || $ownerUsername === '' || $ownerPasswordHash === '') {
            return ['ok' => false, 'error' => 'missing_workspace_fields'];
        }
        if (!filter_var($ownerEmail, FILTER_VALIDATE_EMAIL)) {
            return ['ok' => false, 'error' => 'invalid_owner_email'];
        }
        $persona = strtolower(trim((string)($in['persona_pack'] ?? '')));
        if ($persona === '') return ['ok' => false, 'error' => 'missing_persona_pack'];
        $pack = function_exists('persona_pack_get') ? persona_pack_get($persona) : null;
        if (function_exists('persona_pack_get') && $pack === null) {
            return ['ok' => false, 'error' => 'unknown_persona_pack'];
        }
        $personaId = is_array($pack) ? (string)$pack['id'] : $persona;
        $personaName = is_array($pack) ? (string)$pack['name'] : $persona;

        $requestedId = workspace_safe_id((string)($in['id'] ?? $in['slug'] ?? ''));
        if ($requestedId === '') {
            $seed = preg_replace('/[^a-z0-9]+/', '-', strtolower(strtok($ownerEmail, '@') ?: 'space')) ?: 'space';
            $requestedId = 'ws-' . trim((string)$seed, '-');
        }
        if (!str_starts_with($requestedId, 'ws-')) $requestedId = 'ws-' . $requestedId;
        $requestedId = substr($requestedId, 0, 42);
        $id = $requestedId;
        try {
            $suffix = strtolower(bin2hex(random_bytes(2)));
        } catch (\Throwable $e) {
            $suffix = substr((string)mt_rand(1000, 9999), 0, 4);
        }
        $tries = 0;
        while (is_file(workspace_manifest_file($id)) || is_dir(workspace_dir($id))) {
            $tries++;
            $id = substr($requestedId, 0, 43) . '-' . $suffix;
            if ($tries > 5) {
                $suffix = strtolower(bin2hex(random_bytes(3)));
                $id = substr($requestedId, 0, 40) . '-' . $suffix;
                break;
            }
        }

        $quota = workspace_default_quota($personaId);
        if (is_array($in['quota'] ?? null)) {
            foreach ($in['quota'] as $rk => $rv) {
                if (isset($quota[$rk]) && (int)$rv > 0) $quota[$rk] = min(10000000, (int)$rv);
            }
        }
        $usage = [];
        foreach (array_keys($quota) as $rk) $usage[$rk] = 0;

        $dir = workspace_dir($id);
        $tenantDir = workspace_tenant_dir($id);
        if (!@mkdir($tenantDir, 0750, true) && !is_dir($tenantDir)) {
            return ['ok' => false, 'error' => 'workspace_dir_create_failed'];
        }
        @chmod($dir, 0750);

        $now = date('c');
        $manifest = [
            'id'                => $id,
            'name'              => $name,
            'slug'              => $id,
            'status'            => 'active',
            'owner_name'        => $ownerName,
            'owner_email'       => $ownerEmail,
            'owner_username'    => $ownerUsername,
            'persona_pack'      => $personaId,
            'persona_name'      => $personaName,
            'invite_code'       => trim((string)($in['invite_code'] ?? '')),
            'plan'              => (string)($in['plan'] ?? 'invite_beta'),
            'expires_at'        => trim((string)($in['expires_at'] ?? '')),
            'is_demo'           => !empty($in['is_demo']),
            'access_token_hash' => '',
            'profile_id'        => $id,
            'isolation'         => [
                'mode'       => 'per_workspace_data_dir',
                'tenant_dir' => 'workspaces/' . $id . '/tenant',
                'boundary'   => 'session_token_hash_verified_each_request',
            ],
            'quota'             => $quota,
            'usage'             => $usage,
            'created_at'        => $now,
            'updated_at'        => $now,
            'activated_at'      => $now,
            'first_output_at'   => '',
            'last_seen_at'      => $now,
            'suspended_at'      => '',
        ];
        $file = workspace_manifest_file($id);
        if (!json_write($file, $manifest)) {
            return ['ok' => false, 'error' => 'workspace_manifest_write_failed'];
        }
        @chmod($file, 0600);

        return ['ok' => true, 'workspace' => $manifest, 'tenant_dir' => $tenantDir];
    }

    /**
     * 更新 workspace 元数据（不允许改 id/created_at；保留 token 哈希）
     *
     * @param array<string,mixed> $patch
     * @return array{ok:bool,workspace?:array<string,mixed>,error?:string}
     */
    function workspace_update(string $id, array $patch): array
    {
        $file = workspace_manifest_file($id);
        if ($file === '' || !is_file($file)) return ['ok' => false, 'error' => 'workspace_not_found'];
        $allowed = ['name', 'owner_name', 'owner_username', 'persona_pack', 'persona_name', 'status', 'plan', 'expires_at', 'quota', 'first_output_at', 'last_seen_at', 'suspended_at', 'meta'];
        $res = function_exists('json_update')
            ? json_update($file, static function (array $cur) use ($patch, $allowed): array {
                if (!isset($cur['id'])) return $cur;
                foreach ($patch as $k => $v) {
                    if (in_array((string)$k, $allowed, true)) $cur[$k] = $v;
                }
                if (isset($patch['status']) && in_array($patch['status'], ['active', 'suspended', 'archived'], true)) {
                    if ($patch['status'] === 'suspended') {
                        $cur['suspended_at'] = date('c');
                        if (!isset($cur['meta']) || !is_array($cur['meta'])) $cur['meta'] = [];
                        if (empty($cur['meta']['suspend_reason'])) $cur['meta']['suspend_reason'] = 'manual';
                    }
                    if ($patch['status'] === 'active') {
                        $cur['suspended_at'] = '';
                        if (isset($cur['meta']) && is_array($cur['meta'])) {
                            unset($cur['meta']['suspend_reason'], $cur['meta']['expired_at']);
                        }
                    }
                }
                $cur['updated_at'] = date('c');
                return $cur;
            })
            : ['ok' => false, 'data' => []];
        if (empty($res['ok'])) return ['ok' => false, 'error' => 'workspace_update_failed'];
        @chmod($file, 0600);
        return ['ok' => true, 'workspace' => (array)$res['data']];
    }

    /** 暂停 / 恢复工作空间 */
    function workspace_set_status(string $id, string $status): array
    {
        if (!in_array($status, ['active', 'suspended'], true)) return ['ok' => false, 'error' => 'invalid_status'];
        return workspace_update($id, ['status' => $status]);
    }

    /** 更新最近活跃时间（仅当比当前值新） */
    function workspace_touch(string $id, ?string $at = null): void
    {
        $file = workspace_manifest_file($id);
        if ($file === '' || !is_file($file)) return;
        $at = $at ?? date('c');
        if (function_exists('json_update')) {
            json_update($file, static function (array $cur) use ($at): array {
                if (!isset($cur['id'])) return $cur;
                if (strcmp((string)($cur['last_seen_at'] ?? ''), $at) < 0) $cur['last_seen_at'] = $at;
                return $cur;
            });
            @chmod($file, 0600);
        }
    }

    /** 有效状态：active / suspended / archived / expired（到期时间仅对 active 生效） */
    function workspace_effective_status(array $ws, ?int $nowTs = null): string
    {
        $status = (string)($ws['status'] ?? 'active');
        if ($status !== 'active') return $status;
        $exp = trim((string)($ws['expires_at'] ?? ''));
        if ($exp !== '') {
            $ts = strtotime($exp);
            if ($ts !== false && $ts < ($nowTs ?? time())) return 'expired';
        }
        return 'active';
    }

    /** 工作空间操作审计（主数据目录 launch/workspace-audit.json，0600，最多保留 500 条） */
    function workspace_audit_log(string $action, string $workspaceId = '', array $meta = [], string $actor = 'admin'): void
    {
        $file = workspace_base_data_dir() . '/launch/workspace-audit.json';
        $dir = dirname($file);
        if (!is_dir($dir)) @mkdir($dir, 0750, true);
        $entry = ['at' => date('c'), 'action' => $action, 'workspace_id' => $workspaceId, 'actor' => $actor, 'meta' => $meta];
        if (function_exists('json_update')) {
            json_update($file, static function (array $cur) use ($entry): array {
                $list = is_array($cur['entries'] ?? null) ? $cur['entries'] : [];
                array_unshift($list, $entry);
                return ['entries' => array_slice($list, 0, 500), 'updated_at' => date('c')];
            });
        } else {
            $cur = json_read($file);
            $list = is_array($cur['entries'] ?? null) ? $cur['entries'] : [];
            array_unshift($list, $entry);
            json_write($file, ['entries' => array_slice($list, 0, 500), 'updated_at' => date('c')]);
        }
        if (is_file($file)) @chmod($file, 0600);
    }

    /** @return list<array<string,mixed>> 最近审计记录 */
    function workspace_audit_recent(int $limit = 20): array
    {
        $file = workspace_base_data_dir() . '/launch/workspace-audit.json';
        $cur = json_read($file);
        $list = is_array($cur['entries'] ?? null) ? $cur['entries'] : [];
        $out = [];
        foreach (array_slice($list, 0, max(1, $limit)) as $row) {
            if (is_array($row)) $out[] = $row;
        }
        return $out;
    }

    /** 续期（days<=0 表示取消到期时间；到期暂停的 workspace 续期后自动恢复 active） */
    function workspace_renew(string $id, int $days, string $actor = 'admin'): array
    {
        $ws = workspace_get($id);
        if ($ws === null) return ['ok' => false, 'error' => 'workspace_not_found'];
        $days = max(0, min(3650, $days));
        $nowTs = time();
        $curExpTs = strtotime((string)($ws['expires_at'] ?? '')) ?: 0;
        if ($days <= 0) {
            $newExpires = '';
        } else {
            $base = max($nowTs, $curExpTs);
            $newExpires = date('c', $base + $days * 86400);
        }
        $meta = is_array($ws['meta'] ?? null) ? $ws['meta'] : [];
        $expiredReason = (($meta['suspend_reason'] ?? '') === 'expired')
            || (($ws['status'] ?? 'active') === 'active' && $curExpTs > 0 && $curExpTs < $nowTs);
        unset($meta['suspend_reason'], $meta['expired_at']);
        $patch = ['expires_at' => $newExpires, 'meta' => $meta];
        if ($expiredReason && ($ws['status'] ?? 'active') !== 'active') $patch['status'] = 'active';
        $res = workspace_update($id, $patch);
        if (empty($res['ok'])) return ['ok' => false, 'error' => (string)($res['error'] ?? 'workspace_update_failed')];
        workspace_audit_log('workspace_renew', $id, ['days' => $days, 'expires_at' => $newExpires], $actor);
        return ['ok' => true, 'workspace' => $res['workspace'] ?? [], 'expires_at' => $newExpires];
    }

    /** 递归删除目录（仅 workspace 归档内部使用） */
    function workspace_remove_dir(string $dir): bool
    {
        if ($dir === '' || !is_dir($dir)) return true;
        $items = scandir($dir);
        if ($items === false) return false;
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') continue;
            $path = $dir . '/' . $item;
            if (is_dir($path) && !is_link($path)) workspace_remove_dir($path);
            else @unlink($path);
        }
        return @rmdir($dir);
    }

    /** 归档并移除 workspace（tar.gz 快照落盘 launch/archives/，删除前先验证归档成功） */
    function workspace_archive(string $id, string $actor = 'admin'): array
    {
        $ws = workspace_get($id);
        if ($ws === null) return ['ok' => false, 'error' => 'workspace_not_found'];
        $safe = workspace_safe_id($id);
        $dir = workspace_dir($safe);
        if ($safe === '' || !is_dir($dir)) return ['ok' => false, 'error' => 'workspace_dir_missing'];
        $archivesDir = workspace_base_data_dir() . '/launch/archives';
        if (!is_dir($archivesDir) && !@mkdir($archivesDir, 0750, true)) {
            return ['ok' => false, 'error' => 'archive_dir_create_failed'];
        }
        $archiveFile = $archivesDir . '/' . $safe . '-' . date('Ymd-His') . '.tar.gz';
        if (class_exists('PharData')) {
            try {
                if (is_file($archiveFile)) @unlink($archiveFile);
                $phar = new PharData($archiveFile);
                $phar->buildFromDirectory($dir);
                unset($phar);
            } catch (\Throwable $e) {
                return ['ok' => false, 'error' => 'archive_failed', 'detail' => $e->getMessage()];
            }
        }
        if (!is_file($archiveFile) || (int)@filesize($archiveFile) <= 0) {
            return ['ok' => false, 'error' => 'archive_failed'];
        }
        workspace_remove_dir($dir);
        workspace_audit_log('workspace_archive', $safe, [
            'name' => (string)($ws['name'] ?? ''),
            'persona_pack' => (string)($ws['persona_pack'] ?? ''),
            'archive' => basename($archiveFile),
        ], $actor);
        return ['ok' => true, 'workspace' => $safe, 'archive' => $archiveFile, 'archive_name' => basename($archiveFile)];
    }

    /**
     * 到期生命周期巡检（cron / CLI 调用）：
     * 到期立即暂停（保留可续期）；超过宽限期自动归档并移除 tenant。
     *
     * @return array{checked:int,suspended:list<string>,archived:list<string>,skipped:array<string,string>}
     */
    function workspace_sweep_lifecycle(?int $nowTs = null, int $graceDays = 7, bool $autoArchive = true): array
    {
        $now = $nowTs ?? time();
        $graceDays = max(0, $graceDays);
        $out = ['checked' => 0, 'suspended' => [], 'archived' => [], 'skipped' => []];
        foreach (workspace_list(false) as $ws) {
            $out['checked']++;
            $id = (string)($ws['id'] ?? '');
            if ($id === '') continue;
            $status = (string)($ws['status'] ?? 'active');
            if ($status === 'archived') continue;
            $expRaw = trim((string)($ws['expires_at'] ?? ''));
            $expTs = $expRaw !== '' ? (strtotime($expRaw) ?: 0) : 0;
            if ($expTs <= 0 || $expTs > $now) continue;
            $meta = is_array($ws['meta'] ?? null) ? $ws['meta'] : [];
            $expiredSuspend = $status === 'suspended' && (($meta['suspend_reason'] ?? '') === 'expired');
            if ($status !== 'active' && !$expiredSuspend) continue;
            $pastGrace = ($now - $expTs) > $graceDays * 86400;
            if ($pastGrace && $autoArchive) {
                $arch = workspace_archive($id, 'system');
                if (!empty($arch['ok'])) $out['archived'][] = $id;
                else $out['skipped'][$id] = (string)($arch['error'] ?? 'archive_failed');
                continue;
            }
            if ($status === 'active') {
                $meta['suspend_reason'] = 'expired';
                $meta['expired_at'] = date('c', $expTs);
                $res = workspace_update($id, ['status' => 'suspended', 'meta' => $meta]);
                if (!empty($res['ok'])) {
                    $out['suspended'][] = $id;
                    workspace_audit_log('workspace_expire_suspend', $id, ['expires_at' => $expRaw], 'system');
                }
            }
        }
        return $out;
    }

    /**
     * 签发工作空间进入令牌（每次登录轮换；只把 sha256 写入 manifest，明文返回给会话）
     *
     * @return array{ok:bool,token?:string,error?:string}
     */
    function workspace_issue_session_token(string $id): array
    {
        $ws = workspace_get($id);
        if ($ws === null) return ['ok' => false, 'error' => 'workspace_not_found'];
        if (($ws['status'] ?? 'active') !== 'active') return ['ok' => false, 'error' => 'workspace_inactive'];
        try {
            $token = bin2hex(random_bytes(32));
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => 'token_generation_failed'];
        }
        $file = workspace_manifest_file($id);
        $res = function_exists('json_update')
            ? json_update($file, static function (array $cur) use ($token): array {
                if (!isset($cur['id'])) return $cur;
                $cur['access_token_hash'] = hash('sha256', $token);
                $cur['updated_at'] = date('c');
                return $cur;
            })
            : ['ok' => false];
        if (empty($res['ok'])) return ['ok' => false, 'error' => 'token_store_failed'];
        @chmod($file, 0600);
        return ['ok' => true, 'token' => $token];
    }

    /** @return array<string,mixed>|null 校验会话里的 workspace id + 明文 token */
    function workspace_validate_session(string $id, string $token): ?array
    {
        return workspace_bootstrap_lookup($id, $token);
    }

    /**
     * 外部受邀者 / 工作空间主人登录：按 owner_username 或 owner_email 匹配 + tenant/users.json 密码校验
     *
     * @return array<string,mixed>|null
     */
    function workspace_authenticate_owner(string $login, string $password): ?array
    {
        $login = strtolower(trim($login));
        if ($login === '' || $password === '') return null;
        foreach (workspace_list(false) as $ws) {
            if (workspace_effective_status($ws) !== 'active') continue;
            $u = strtolower((string)($ws['owner_username'] ?? ''));
            $e = strtolower((string)($ws['owner_email'] ?? ''));
            if ($login !== $u && $login !== $e) continue;
            $users = json_read(workspace_tenant_dir((string)$ws['id']) . '/users.json');
            $user = $users[(string)($ws['owner_username'] ?? '')] ?? null;
            if (!is_array($user) || empty($user['password_hash'])) continue;
            if (password_verify($password, (string)$user['password_hash'])) return $ws;
        }
        return null;
    }

    /** 当前请求是否处于隔离工作空间会话中 */
    function workspace_current_id(): string
    {
        return defined('OF_WORKSPACE_ID') ? (string)constant('OF_WORKSPACE_ID') : '';
    }

    /**
     * 查询配额是否足够。
     *
     * @return array{ok:bool,workspace?:string,resource?:string,used?:int,limit?:int,error?:string}
     */
    function workspace_quota_can(?string $workspaceId, string $resource, int $delta = 1): array
    {
        $id = $workspaceId !== null && $workspaceId !== '' ? $workspaceId : workspace_current_id();
        if ($id === '') return ['ok' => true, 'noop' => true];
        if ($delta < 1) $delta = 1;
        $ws = workspace_get($id);
        if ($ws === null) return ['ok' => false, 'error' => 'workspace_not_found'];
        $eff = workspace_effective_status($ws);
        if ($eff !== 'active') return ['ok' => false, 'error' => $eff === 'expired' ? 'workspace_expired' : 'workspace_inactive'];
        $limit = (int)($ws['quota'][$resource] ?? 0);
        if ($limit <= 0) return ['ok' => false, 'resource' => $resource, 'used' => 0, 'limit' => 0, 'error' => 'unknown_quota_resource'];
        $used = (int)($ws['usage'][$resource] ?? 0);
        if ($used + $delta > $limit) {
            return ['ok' => false, 'workspace' => (string)$ws['id'], 'resource' => $resource, 'used' => $used, 'limit' => $limit, 'error' => 'quota_exceeded'];
        }
        return ['ok' => true, 'workspace' => (string)$ws['id'], 'resource' => $resource, 'used' => $used, 'limit' => $limit];
    }

    /**
     * 占用配额（原子读改写；当前 workspace 会话可传 null 自动取 OF_WORKSPACE_ID）
     *
     * @return array{ok:bool,workspace?:string,resource?:string,used?:int,limit?:int,error?:string}
     */
    function workspace_quota_consume(?string $workspaceId, string $resource, int $delta = 1): array
    {
        $id = $workspaceId !== null && $workspaceId !== '' ? $workspaceId : workspace_current_id();
        if ($id === '') return ['ok' => true, 'noop' => true];
        if ($delta < 1) $delta = 1;
        $ws = workspace_get($id);
        if ($ws === null) return ['ok' => false, 'error' => 'workspace_not_found'];
        $eff = workspace_effective_status($ws);
        if ($eff !== 'active') return ['ok' => false, 'error' => $eff === 'expired' ? 'workspace_expired' : 'workspace_inactive'];
        $limit = (int)($ws['quota'][$resource] ?? 0);
        if ($limit <= 0) return ['ok' => false, 'resource' => $resource, 'used' => 0, 'limit' => 0, 'error' => 'unknown_quota_resource'];

        $out = ['ok' => false, 'workspace' => (string)$ws['id'], 'resource' => $resource, 'used' => (int)($ws['usage'][$resource] ?? 0), 'limit' => $limit];
        $file = workspace_manifest_file($id);
        $mutate = static function (array $cur) use ($resource, $delta, $limit, &$out): array {
            if (!isset($cur['id'])) return $cur;
            if (($cur['status'] ?? 'active') !== 'active' || workspace_effective_status($cur) !== 'active') return $cur;
            $used = (int)($cur['usage'][$resource] ?? 0);
            if ($used + $delta > $limit) {
                $out['used'] = $used;
                $out['limit'] = $limit;
                $out['error'] = 'quota_exceeded';
                return $cur;
            }
            $cur['usage'][$resource] = $used + $delta;
            $cur['updated_at'] = date('c');
            $out['ok'] = true;
            $out['used'] = $used + $delta;
            return $cur;
        };
        if (function_exists('json_update')) {
            $res = json_update($file, $mutate);
            if (empty($res['ok']) && !empty($out['ok'])) {
                $out['ok'] = false;
                $out['error'] = 'quota_write_failed';
            }
        } else {
            $next = $mutate($ws);
            if (!empty($out['ok'])) $out['ok'] = json_write($file, $next);
        }
        @chmod($file, 0600);
        return $out;
    }

    /** 释放配额（删除内容 / 回滚时调用） */
    function workspace_quota_release(?string $workspaceId, string $resource, int $delta = 1): array
    {
        $id = $workspaceId !== null && $workspaceId !== '' ? $workspaceId : workspace_current_id();
        if ($id === '') return ['ok' => true, 'noop' => true];
        $file = workspace_manifest_file($id);
        if ($file === '' || !is_file($file)) return ['ok' => false, 'error' => 'workspace_not_found'];
        $res = function_exists('json_update')
            ? json_update($file, static function (array $cur) use ($resource, $delta): array {
                if (!isset($cur['id'])) return $cur;
                $cur['usage'][$resource] = max(0, (int)($cur['usage'][$resource] ?? 0) - max(1, $delta));
                $cur['updated_at'] = date('c');
                return $cur;
            })
            : ['ok' => false, 'data' => []];
        @chmod($file, 0600);
        return ['ok' => !empty($res['ok']), 'workspace' => $id, 'resource' => $resource, 'used' => (int)($res['data']['usage'][$resource] ?? 0)];
    }

    /**
     * 安全边界体检：验证 workspace 目录、0600 配置、token 哈希、配额与隔离路径
     *
     * @return array{ok:bool,checks:list<array{id:string,ok:bool,label:string,detail:string}>}
     */
    function workspace_boundary_report(string $id): array
    {
        $checks = [];
        $ws = workspace_get($id);
        $safe = workspace_safe_id($id);
        $add = static function (string $cid, bool $ok, string $label, string $detail = '') use (&$checks): void {
            $checks[] = ['id' => $cid, 'ok' => $ok, 'label' => $label, 'detail' => $detail];
        };
        $add('exists', $ws !== null, 'workspace 已创建', $ws ? (string)($ws['id'] ?? '') : '未找到');
        $dir = workspace_dir($safe);
        $tenant = workspace_tenant_dir($safe);
        $expectedPrefix = workspace_base_dir() . '/' . $safe . '/tenant';
        $add('path_boundary', $safe !== '' && $tenant === $expectedPrefix && !str_contains($tenant, '..'), '独立 tenant 目录位于边界内', $safe);
        $manifestFile = workspace_manifest_file($safe);
        $perm = is_file($manifestFile) ? substr(sprintf('%o', (int)@fileperms($manifestFile)), -3) : '';
        $add('manifest_0600', $perm === '600', 'workspace.json 权限 0600', $perm);
        $tokenHash = $ws !== null ? (string)($ws['access_token_hash'] ?? '') : '';
        $tokenHashed = $ws !== null && ($tokenHash === '' || preg_match('/^[a-f0-9]{64}$/', $tokenHash) === 1);
        $add('token_hashed', $tokenHashed, '会话令牌仅存哈希', $tokenHash !== '' ? 'sha256' : '尚未签发');
        $tenantReal = realpath($tenant) ?: '';
        $wsDirReal = realpath($dir) ?: '';
        $baseReal = realpath(workspace_base_data_dir()) ?: '';
        $tenantIsolated = is_dir($tenant) && is_writable($tenant) && $tenantReal !== ''
            && $wsDirReal !== '' && str_starts_with($tenantReal, $wsDirReal . DIRECTORY_SEPARATOR)
            && $tenantReal !== $baseReal;
        $add('tenant_isolated', $tenantIsolated, 'tenant 为独立可写目录', $tenantIsolated ? 'isolated' : 'missing/unwritable');
        $profileCfg = $tenant . '/profiles/' . $safe . '/config.json';
        $profileOk = !is_file($profileCfg) || substr(sprintf('%o', (int)@fileperms($profileCfg)), -3) === '600';
        $add('profile_0600', $profileOk, '项目档案凭据 0600', is_file($profileCfg) ? 'found' : 'not seeded');
        $quotaOn = $ws !== null && is_array($ws['quota'] ?? null) && count((array)$ws['quota']) > 0;
        $add('quota_enabled', $quotaOn, '独立配额已启用', $quotaOn ? (string)count((array)$ws['quota']) . ' 项资源' : 'missing');
        $ok = true;
        foreach ($checks as $c) if (!$c['ok']) $ok = false;
        return ['ok' => $ok, 'checks' => $checks];
    }

    /** @return array<string,int> 按人群包统计 workspace 数 */
    function workspace_count_by_persona(): array
    {
        $out = [];
        foreach (workspace_list() as $w) {
            $p = (string)($w['persona_pack'] ?? 'unknown');
            $out[$p] = ($out[$p] ?? 0) + 1;
        }
        return $out;
    }
}
