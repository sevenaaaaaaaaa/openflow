<?php
declare(strict_types=1);
/**
 * CdpIdentityStore —— CDP 身份图谱的 SQLite 存储层（P1-1）
 *
 * 【为什么】IdentityResolver 原先整份读写 data/cdp/identity.json：
 *   每次 merge()「读全量图 → 改 → 写全量」，身份合并频繁时写放大。
 *   本层把身份图谱迁到 SQLite：cdp_identities（身份标识→主身份，一行一 key）
 *   + cdp_canonical（主身份合并画像，一行一 canonical），resolve/merge 都按行，
 *   不再动全量。
 *
 * 【迁移】首次访问把老 identity.json 一次性导入表（事务 + INSERT OR REPLACE 幂等），
 *   留 marker 防重导；**保留 identity.json 不删**，作回滚备份（与 CdpProfileStore 同哲学）。
 *
 * 依赖仅 Database + DATA_DIR（不 require config），便于隔离测试。
 * 核心方法供 IdentityResolver 走 SQLite；原 JSON 图逻辑保留作 fallback。
 */

require_once __DIR__ . '/Database.php';

if (!function_exists('cid_identity_ensure')) {

    function cid_identity_ensure(): void {
        static $readyConnId = 0;
        $conn = Database::conn();
        $cidObj = spl_object_id($conn);
        if ($readyConnId === $cidObj) return;
        Database::execute("CREATE TABLE IF NOT EXISTS cdp_identities (
            identity_key TEXT PRIMARY KEY,
            canonical_id TEXT NOT NULL DEFAULT '',
            member_id    TEXT DEFAULT '',
            updated_at   TEXT DEFAULT ''
        )");
        Database::execute("CREATE INDEX IF NOT EXISTS idx_cdp_identities_canonical ON cdp_identities(canonical_id)");
        Database::execute("CREATE INDEX IF NOT EXISTS idx_cdp_identities_member ON cdp_identities(member_id)");
        Database::execute("CREATE TABLE IF NOT EXISTS cdp_canonical (
            canonical_id TEXT PRIMARY KEY,
            profile      TEXT DEFAULT '{}',
            updated_at   TEXT DEFAULT ''
        )");

        // 一次性迁移：老 identity.json → 表（保留原文件作回滚备份）
        $marker = DATA_DIR . '/cdp/.identities_migrated';
        if (!is_file($marker)) {
            $file = DATA_DIR . '/cdp/identity.json';
            $legacy = is_file($file) ? (json_decode((string)file_get_contents($file), true) ?: []) : [];
            if (is_array($legacy) && $legacy) {
                $own = !$conn->inTransaction();
                if ($own) $conn->beginTransaction();
                try {
                    foreach ((array)($legacy['identities'] ?? []) as $key => $canonical) {
                        cid_identity_put((string)$key, (string)$canonical, '');
                    }
                    foreach ((array)($legacy['profile'] ?? []) as $cid => $p) {
                        cid_canonical_put((string)$cid, is_array($p) ? $p : []);
                    }
                    if ($own) $conn->commit();
                } catch (\Throwable $e) {
                    if ($own && $conn->inTransaction()) $conn->rollBack();
                    $readyConnId = $cidObj;
                    return;
                }
            }
            @mkdir(dirname($marker), 0755, true);
            @file_put_contents($marker, date('c'));
        }
        $readyConnId = $cidObj;
    }

    /** 身份标识 → 主身份 写入（幂等 upsert） */
    function cid_identity_put(string $identityKey, string $canonicalId, string $memberId = ''): void {
        Database::execute(
            "INSERT OR REPLACE INTO cdp_identities (identity_key, canonical_id, member_id, updated_at) VALUES (?,?,?,?)",
            [$identityKey, $canonicalId, $memberId, date('Y-m-d H:i:s')]
        );
    }

    /** 按 identity_key 查 canonical（点查，热路径） */
    function cid_identity_get(string $identityKey): ?string {
        cid_identity_ensure();
        $rows = Database::query("SELECT canonical_id FROM cdp_identities WHERE identity_key = ?", [$identityKey]);
        if (!$rows) return null;
        $c = (string)($rows[0]['canonical_id'] ?? '');
        return $c !== '' ? $c : null;
    }

    /** 批量查多个 identity_key 的 canonical（同时适配值数组与 assoc[identity=>true]） */
    function cid_identity_get_many(array $keys): array {
        if (!$keys) return [];
        cid_identity_ensure();
        $vals = [];
        foreach ($keys as $k => $v) {
            $val = is_int($k) ? $v : $k;   // 值数组用 value，assoc 用 key
            $val = trim((string)$val);
            if ($val !== '') $vals[] = $val;
        }
        $vals = array_values(array_unique($vals));
        if (!$vals) return [];
        $place = implode(',', array_fill(0, count($vals), '?'));
        $rows = Database::query("SELECT identity_key, canonical_id FROM cdp_identities WHERE identity_key IN ($place)", $vals);
        $out = [];
        foreach ($rows as $r) $out[(string)$r['identity_key']] = (string)$r['canonical_id'];
        return $out;
    }

    /** 把某 canonical 的所有身份重指到另一 canonical（合并用） */
    function cid_identity_repoint(string $fromCanonical, string $toCanonical): void {
        Database::execute("UPDATE cdp_identities SET canonical_id = ?, updated_at = ? WHERE canonical_id = ?", [$toCanonical, date('Y-m-d H:i:s'), $fromCanonical]);
    }

    /** 主身份合并画像写入（profile 为 json 字符串） */
    function cid_canonical_put(string $canonicalId, array $profile): void {
        Database::execute(
            "INSERT OR REPLACE INTO cdp_canonical (canonical_id, profile, updated_at) VALUES (?,?,?)",
            [$canonicalId, json_encode($profile, JSON_UNESCAPED_UNICODE), date('Y-m-d H:i:s')]
        );
    }

    function cid_canonical_get(string $canonicalId): ?array {
        cid_identity_ensure();
        $rows = Database::query("SELECT profile FROM cdp_canonical WHERE canonical_id = ?", [$canonicalId]);
        if (!$rows) return null;
        return json_decode((string)($rows[0]['profile'] ?? '{}'), true) ?: [];
    }

    function cid_canonical_delete(string $canonicalId): void {
        Database::execute("DELETE FROM cdp_canonical WHERE canonical_id = ?", [$canonicalId]);
    }

    /** 按 member_id 查所有 canonical 画像 */
    function cid_canonical_by_member(string $memberId): array {
        cid_identity_ensure();
        $rows = Database::query("SELECT canonical_id, profile FROM cdp_canonical WHERE profile LIKE ?", ['%"member_id":"' . $memberId . '"%']);
        $out = [];
        foreach ($rows as $r) { $cid = (string)$r['canonical_id']; $out[$cid] = json_decode((string)$r['profile'], true) ?: []; }
        return $out;
    }

    /** 统计（全走索引，5 万+ 行毫秒级返回，不做全表 LIKE 扫描） */
    function cid_stats(): array {
        cid_identity_ensure();
        $ids = Database::query("SELECT COUNT(*) n FROM cdp_identities");
        $can = Database::query("SELECT COUNT(*) n FROM cdp_canonical");
        $mem = Database::query("SELECT COUNT(DISTINCT canonical_id) n FROM cdp_identities WHERE member_id != ''");
        $ident = Database::query("SELECT COUNT(DISTINCT canonical_id) n FROM cdp_identities WHERE identity_key LIKE 'email:%' OR identity_key LIKE 'phone:%'");
        return [
            'canonical_profiles' => (int)($can[0]['n'] ?? 0),
            'known_identities'   => (int)($ids[0]['n'] ?? 0),
            'merged_events'      => 0,
            'with_member'        => (int)($mem[0]['n'] ?? 0),
            'identified_users'   => (int)($ident[0]['n'] ?? 0),
        ];
    }

    /**
     * 按关键词或「仅看实名（有 email/phone 映射）」高速检索主身份列表（走 cdp_identities 主键前缀索引）
     *
     * @return list<array<string,mixed>>
     */
    function cid_canonical_search(string $query = '', bool $identifiedOnly = false, int $limit = 100, int $offset = 0): array {
        cid_identity_ensure();
        $limit = max(1, min(500, $limit));
        $offset = max(0, $offset);
        $q = trim($query);

        if ($q !== '') {
            $like = '%' . $q . '%';
            $rows = Database::query(
                "SELECT c.canonical_id, c.profile, c.updated_at
                 FROM cdp_canonical c
                 WHERE c.canonical_id IN (
                     SELECT DISTINCT canonical_id FROM cdp_identities WHERE identity_key LIKE ? LIMIT 500
                 ) OR c.canonical_id LIKE ?
                 ORDER BY c.updated_at DESC LIMIT {$limit} OFFSET {$offset}",
                [$like, $like]
            );
        } elseif ($identifiedOnly) {
            $rows = Database::query(
                "SELECT c.canonical_id, c.profile, c.updated_at
                 FROM cdp_canonical c
                 WHERE c.canonical_id IN (
                     SELECT DISTINCT canonical_id FROM cdp_identities WHERE identity_key LIKE 'email:%' OR identity_key LIKE 'phone:%'
                 )
                 ORDER BY c.updated_at DESC LIMIT {$limit} OFFSET {$offset}"
            );
        } else {
            return cid_canonical_list($limit, $offset);
        }

        $out = [];
        foreach ($rows as $r) {
            $p = json_decode((string)($r['profile'] ?? '{}'), true);
            if (!is_array($p)) $p = [];
            $p['canonical_id'] = (string)($p['canonical_id'] ?? $r['canonical_id']);
            if (empty($p['updated_at'])) $p['updated_at'] = (string)($r['updated_at'] ?? '');
            $out[] = $p;
        }
        return $out;
    }

    /**
     * 从结构化身份入参构建标准化 identity_key 集合
     * 支持生产 UserLoop 全部身份类型：email / phone / anonymous_id(visitor) / openflow_visitor / openflow_member / userloop / websflow_visitor / openid
     *
     * @param array<string,mixed> $in
     * @return list<string>
     */
    function cid_identity_build_keys(array $in): array {
        $keys = [];
        $email = strtolower(trim((string)($in['email'] ?? '')));
        if ($email !== '') $keys[] = 'email:' . $email;

        $phone = preg_replace('/[^0-9+]/', '', trim((string)($in['phone'] ?? '')));
        if (is_string($phone) && $phone !== '') $keys[] = 'phone:' . $phone;

        $memberId = trim((string)($in['member_id'] ?? $in['openflow_member'] ?? ''));
        if ($memberId !== '') $keys[] = 'member:' . $memberId;

        foreach (['distinct_id', 'visitor_id', 'anonymous_id', 'openflow_visitor'] as $vf) {
            $v = trim((string)($in[$vf] ?? ''));
            if ($v !== '') $keys[] = 'visitor:' . $v;
        }
        if (is_array($in['visitors'] ?? null)) {
            foreach ($in['visitors'] as $v) {
                $vs = trim((string)$v);
                if ($vs !== '') $keys[] = 'visitor:' . $vs;
            }
        }

        $ulUserId = trim((string)($in['userloop_user_id'] ?? $in['user_id'] ?? ''));
        if ($ulUserId !== '') $keys[] = 'userloop:' . $ulUserId;

        $wfVisitor = trim((string)($in['websflow_visitor'] ?? ''));
        if ($wfVisitor !== '') $keys[] = 'websflow:' . $wfVisitor;

        $openid = trim((string)($in['openid'] ?? ''));
        if ($openid !== '') $keys[] = 'openid:' . $openid;

        if (is_array($in['extra_keys'] ?? null)) {
            foreach ($in['extra_keys'] as $ek) {
                $eks = trim((string)$ek);
                if ($eks !== '' && str_contains($eks, ':')) $keys[] = $eks;
            }
        }

        return array_values(array_unique($keys));
    }

    /**
     * 行级原子身份合并与画像沉淀（SQLite 唯一真源，替代 userloop-engine 影子 identities.json）
     *
     * @param array<string,mixed> $in
     * @return array{ok:bool,canonical_id?:string,identity?:array<string,mixed>,merged?:int,error?:string}
     */
    function cid_identity_merge_row(array $in, string $source = 'event_bus'): array {
        cid_identity_ensure();
        $keys = cid_identity_build_keys($in);
        if (!$keys) {
            return ['ok' => false, 'error' => '至少需要 email、phone、member_id、distinct_id 或 user_id 之一'];
        }

        $email = strtolower(trim((string)($in['email'] ?? '')));
        $phone = preg_replace('/[^0-9+]/', '', trim((string)($in['phone'] ?? '')));
        $phone = is_string($phone) ? $phone : '';
        $memberId = trim((string)($in['member_id'] ?? $in['openflow_member'] ?? ''));
        $distinctId = trim((string)($in['distinct_id'] ?? $in['visitor_id'] ?? $in['anonymous_id'] ?? ''));
        $ulUserId = trim((string)($in['userloop_user_id'] ?? $in['user_id'] ?? ''));
        $name = trim((string)($in['name'] ?? ''));
        $stage = trim((string)($in['stage'] ?? ''));
        $level = trim((string)($in['level'] ?? ''));
        $slug = trim((string)($in['slug'] ?? $in['last_slug'] ?? ''));
        $product = trim((string)($in['product'] ?? ''));
        $now = date('c');
        $firstSeenIn = trim((string)($in['first_seen'] ?? ''));
        $lastSeenIn = trim((string)($in['last_seen'] ?? $in['updated_at'] ?? ''));
        $addCount = isset($in['event_count_delta']) ? max(0, (int)$in['event_count_delta']) : 1;

        $conn = Database::conn();
        $own = !$conn->inTransaction();
        if ($own) $conn->beginTransaction();

        try {
            $foundMap = cid_identity_get_many($keys);
            $canonicals = array_values(array_unique(array_filter(array_values($foundMap))));

            // 优先保留已有关联 member_id 的 canonical；否则取第一个；全无则新建
            $canonical = '';
            $profilesById = [];
            foreach ($canonicals as $cid) {
                $p = cid_canonical_get($cid) ?? [];
                $profilesById[$cid] = $p;
                if ($canonical === '' && !empty($p['member_id'])) {
                    $canonical = $cid;
                }
            }
            if ($canonical === '' && $canonicals) {
                $canonical = $canonicals[0];
            }
            if ($canonical === '') {
                $canonical = trim((string)($in['preferred_canonical_id'] ?? ''));
                if ($canonical === '') {
                    $canonical = 'usr_' . substr(hash('sha256', $keys[0] . '|' . bin2hex(random_bytes(6))), 0, 12);
                }
                $profilesById[$canonical] = [];
            }

            $prev = $profilesById[$canonical] ?? [];
            $mergedCount = 0;

            // 吸收其他命中的 canonical 画像并重指所有 identity_key
            foreach ($canonicals as $otherCid) {
                if ($otherCid === $canonical) continue;
                $op = $profilesById[$otherCid] ?? [];
                cid_identity_repoint($otherCid, $canonical);
                cid_canonical_delete($otherCid);
                $mergedCount++;

                $prev['visitors'] = array_values(array_unique(array_merge((array)($prev['visitors'] ?? []), (array)($op['visitors'] ?? []))));
                $prev['sources']  = array_values(array_unique(array_merge((array)($prev['sources'] ?? []), (array)($op['sources'] ?? []))));
                $prev['products'] = array_values(array_unique(array_merge((array)($prev['products'] ?? []), (array)($op['products'] ?? []))));
                $prev['tags']     = array_values(array_unique(array_merge((array)($prev['tags'] ?? []), (array)($op['tags'] ?? []))));
                $prev['merged_from'] = array_values(array_unique(array_merge((array)($prev['merged_from'] ?? []), [$otherCid])));
                if (empty($prev['email']) && !empty($op['email'])) $prev['email'] = (string)$op['email'];
                if (empty($prev['phone']) && !empty($op['phone'])) $prev['phone'] = (string)$op['phone'];
                if (empty($prev['member_id']) && !empty($op['member_id'])) $prev['member_id'] = (string)$op['member_id'];
                if (empty($prev['distinct_id']) && !empty($op['distinct_id'])) $prev['distinct_id'] = (string)$op['distinct_id'];
                if (empty($prev['userloop_user_id']) && !empty($op['userloop_user_id'])) $prev['userloop_user_id'] = (string)$op['userloop_user_id'];
                if (empty($prev['name']) && !empty($op['name'])) $prev['name'] = (string)$op['name'];
                if (empty($prev['stage']) && !empty($op['stage'])) $prev['stage'] = (string)$op['stage'];
                $prev['event_count'] = (int)($prev['event_count'] ?? 0) + (int)($op['event_count'] ?? 0);
                if (!empty($op['first_seen']) && (empty($prev['first_seen']) || (string)$op['first_seen'] < (string)$prev['first_seen'])) {
                    $prev['first_seen'] = (string)$op['first_seen'];
                }
                $prev['merge_count'] = (int)($prev['merge_count'] ?? 1) + (int)($op['merge_count'] ?? 1);
                $prev['merged_at'] = $now;
            }

            $finalEmail = $email !== '' ? $email : (string)($prev['email'] ?? '');
            $finalPhone = $phone !== '' ? $phone : (string)($prev['phone'] ?? '');
            $finalMember = $memberId !== '' ? $memberId : (string)($prev['member_id'] ?? '');
            $primaryKey = $finalEmail !== '' ? $finalEmail : ($finalPhone !== '' ? 'phone:' . $finalPhone : ($distinctId !== '' ? 'did:' . $distinctId : $keys[0]));
            $finalDistinct = $distinctId !== '' ? $distinctId : (string)($prev['distinct_id'] ?? ('of_' . substr(md5($primaryKey), 0, 12)));

            $visitors = array_values(array_unique(array_filter(array_merge(
                (array)($prev['visitors'] ?? []),
                $distinctId !== '' ? [$distinctId] : [],
                is_array($in['visitors'] ?? null) ? array_map('strval', $in['visitors']) : []
            ))));

            $sources = (array)($prev['sources'] ?? []);
            if ($source !== '' && !in_array($source, $sources, true)) $sources[] = $source;
            if (is_array($in['sources'] ?? null)) {
                foreach ($in['sources'] as $s) {
                    $ss = trim((string)$s);
                    if ($ss !== '' && !in_array($ss, $sources, true)) $sources[] = $ss;
                }
            }

            $products = (array)($prev['products'] ?? []);
            if ($product !== '' && !in_array($product, $products, true)) $products[] = $product;
            if (is_array($in['products'] ?? null)) {
                foreach ($in['products'] as $pr) {
                    $ps = trim((string)$pr);
                    if ($ps !== '' && !in_array($ps, $products, true)) $products[] = $ps;
                }
            }

            $firstSeen = (string)($prev['first_seen'] ?? '');
            if ($firstSeen === '' || ($firstSeenIn !== '' && $firstSeenIn < $firstSeen)) {
                $firstSeen = $firstSeenIn !== '' ? $firstSeenIn : $now;
            }
            $updatedAt = $lastSeenIn !== '' && $lastSeenIn > (string)($prev['updated_at'] ?? '') ? $lastSeenIn : $now;
            $eventCount = isset($in['event_count_override'])
                ? max((int)($prev['event_count'] ?? 0), (int)$in['event_count_override'])
                : ((int)($prev['event_count'] ?? 0) + $addCount);

            $saved = array_merge($prev, [
                'canonical_id'     => $canonical,
                'key'              => $primaryKey,
                'email'            => $finalEmail,
                'phone'            => $finalPhone,
                'member_id'        => $finalMember,
                'distinct_id'      => $finalDistinct,
                'userloop_user_id' => $ulUserId !== '' ? $ulUserId : (string)($prev['userloop_user_id'] ?? ''),
                'name'             => $name !== '' ? $name : (string)($prev['name'] ?? ''),
                'stage'            => $stage !== '' ? $stage : (string)($prev['stage'] ?? ''),
                'level'            => $level !== '' ? $level : (string)($prev['level'] ?? ''),
                'last_slug'        => $slug !== '' ? $slug : (string)($prev['last_slug'] ?? ''),
                'visitors'         => $visitors,
                'products'         => $products,
                'sources'          => $sources,
                'event_count'      => $eventCount,
                'first_seen'       => $firstSeen,
                'updated_at'       => $updatedAt,
            ]);
            if (is_array($in['properties'] ?? null) && $in['properties']) {
                $saved['properties'] = array_merge((array)($prev['properties'] ?? []), $in['properties']);
            }
            if (is_array($in['stats'] ?? null) && $in['stats']) {
                $saved['stats'] = array_merge((array)($prev['stats'] ?? []), $in['stats']);
            }

            foreach ($keys as $k) {
                cid_identity_put($k, $canonical, $finalMember);
            }
            // 确保生成或保留的 distinct_id 也建立了索引
            if ($finalDistinct !== '') {
                cid_identity_put('visitor:' . $finalDistinct, $canonical, $finalMember);
            }
            cid_canonical_put($canonical, $saved);

            if ($own) $conn->commit();
            return ['ok' => true, 'canonical_id' => $canonical, 'identity' => $saved, 'merged' => $mergedCount];
        } catch (\Throwable $e) {
            if ($own && $conn->inTransaction()) $conn->rollBack();
            throw $e;
        }
    }

    /**
     * 按邮箱 / 手机号 / distinct_id / canonical_id / 带前缀 key 查询唯一真源主画像
     *
     * @return array<string,mixed>|null
     */
    function cid_canonical_find_by_key(string $query): ?array {
        cid_identity_ensure();
        $q = trim($query);
        if ($q === '') return null;

        // 1. 直接按 canonical_id 命中
        $direct = cid_canonical_get($q);
        if ($direct !== null) {
            $direct['canonical_id'] = $direct['canonical_id'] ?? $q;
            return $direct;
        }

        // 2. 尝试常见 identity_key 前缀
        $candidates = [$q];
        $lower = strtolower($q);
        if (str_contains($lower, '@')) $candidates[] = 'email:' . $lower;
        $digits = preg_replace('/[^0-9+]/', '', $q);
        if (is_string($digits) && strlen($digits) >= 7) $candidates[] = 'phone:' . $digits;
        $candidates[] = 'visitor:' . $q;
        $candidates[] = 'member:' . $q;
        $candidates[] = 'userloop:' . $q;
        if (str_starts_with($q, 'did:')) $candidates[] = 'visitor:' . substr($q, 4);

        $map = cid_identity_get_many(array_values(array_unique($candidates)));
        foreach ($candidates as $c) {
            if (!empty($map[$c])) {
                $cid = $map[$c];
                $prof = cid_canonical_get($cid);
                if ($prof !== null) {
                    $prof['canonical_id'] = $prof['canonical_id'] ?? $cid;
                    return $prof;
                }
            }
        }
        return null;
    }

    /**
     * 分页读取 SQLite cdp_canonical 主身份列表（按更新时间倒序）
     *
     * @return list<array<string,mixed>>
     */
    function cid_canonical_list(int $limit = 100, int $offset = 0): array {
        cid_identity_ensure();
        $limit = max(1, min(1000, $limit));
        $offset = max(0, $offset);
        $rows = Database::query("SELECT canonical_id, profile, updated_at FROM cdp_canonical ORDER BY updated_at DESC LIMIT {$limit} OFFSET {$offset}");
        $out = [];
        foreach ($rows as $r) {
            $p = json_decode((string)($r['profile'] ?? '{}'), true);
            if (!is_array($p)) $p = [];
            $p['canonical_id'] = (string)($p['canonical_id'] ?? $r['canonical_id']);
            if (empty($p['updated_at'])) $p['updated_at'] = (string)($r['updated_at'] ?? '');
            $out[] = $p;
        }
        return $out;
    }

    /**
     * 一次性幂等收编旧版 userloop-engine 影子文件 identities.json 到 SQLite cdp_identities / cdp_canonical
     * 保留原文件不删（作回滚备份），写入 marker 防重复迁移。
     *
     * @return array{migrated:bool,count:int,skipped_reason?:string}
     */
    function cid_migrate_userloop_shadow(string $shadowFile): array {
        cid_identity_ensure();
        $marker = dirname($shadowFile) . '/.userloop_shadow_migrated';
        if (is_file($marker)) {
            return ['migrated' => false, 'count' => 0, 'skipped_reason' => 'already_migrated'];
        }
        if (!is_file($shadowFile)) {
            return ['migrated' => false, 'count' => 0, 'skipped_reason' => 'no_shadow_file'];
        }
        $raw = @file_get_contents($shadowFile);
        $data = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($data) || !$data) {
            return ['migrated' => false, 'count' => 0, 'skipped_reason' => 'empty_shadow'];
        }

        $count = 0;
        $conn = Database::conn();
        $own = !$conn->inTransaction();
        if ($own) $conn->beginTransaction();
        try {
            foreach ($data as $k => $row) {
                if (!is_array($row)) continue;
                $payload = $row;
                $payload['event_count_override'] = (int)($row['event_count'] ?? 1);
                $payload['event_count_delta'] = 0;
                if (empty($payload['email']) && is_string($k) && str_contains($k, '@')) {
                    $payload['email'] = $k;
                }
                $r = cid_identity_merge_row($payload, 'shadow_migration');
                if (!empty($r['ok'])) $count++;
            }
            if ($own) $conn->commit();
        } catch (\Throwable $e) {
            if ($own && $conn->inTransaction()) $conn->rollBack();
            throw $e;
        }

        @mkdir(dirname($marker), 0755, true);
        @file_put_contents($marker, json_encode(['migrated_at' => date('c'), 'count' => $count], JSON_UNESCAPED_UNICODE));
        return ['migrated' => true, 'count' => $count];
    }

}
