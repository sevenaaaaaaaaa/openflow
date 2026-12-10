<?php
declare(strict_types=1);
/**
 * 身份解析 Identity Resolution
 * 跨设备/跨渠道合并同一用户：
 *   匿名访客(visitor_id) → 注册(member_id) → 多设备(多个 visitor_id)
 * 通过身份标识 (email / phone / 微信 openid / member_id) 建立「身份图谱」并合并画像
 */
require_once __DIR__ . '/../admin/config.php';
require_once __DIR__ . '/CdpSystem.php';
// P1-1：身份图谱迁 SQLite（优先走行级存储，失败回退 JSON 图）
require_once __DIR__ . '/CdpIdentityStore.php';

class IdentityResolver {
    private static string $graphFile = DATA_DIR . '/cdp/identity.json';
    private static string $aliasFile = DATA_DIR . '/cdp/aliases.json';

    // ─── 身份图谱结构 ───
    // {
    //   "canonical_id": "usr_xxx",                 // 主身份 ID（指向合并后的画像）
    //   "identities": {                            // 已知身份标识 → 主身份
    //     "visitor:abc123": "usr_xxx",
    //     "member:u_001": "usr_xxx",
    //     "email:foo@bar.com": "usr_xxx",
    //     "openid:wx_xxx": "usr_xxx"
    //   },
    //   "profile": {                               // 合并后的统一画像（引用 CdpSystem profile 冗余）
    //     "member_id": "u_001",
    //     "email": "foo@bar.com",
    //     "phone": "138...",
    //     "visitors": ["abc123", "def456"],
    //     "first_seen": "...", "last_seen": "...",
    //     "tags": [...], "properties": {...},
    //     "merge_count": 2, "merged_at": "..."
    //   }
    // }

    private static function graph(): array {
        return json_read(self::$graphFile);
    }

    private static function saveGraph(array $g): void {
        json_write(self::$graphFile, $g);
        // P1-1：同步到 SQLite，供 resolve/unifiedProfile/stats 走行级读（读热路径受益，JSON 作回滚备份）
        try {
            if (function_exists('cid_identity_ensure')) {
                cid_identity_ensure();
                $conn = Database::conn();
                $own = !$conn->inTransaction();
                if ($own) $conn->beginTransaction();
                foreach ((array)($g['identities'] ?? []) as $key => $canonical) {
                    $memberId = ($g['profile'][$canonical]['member_id'] ?? '');
                    cid_identity_put((string)$key, (string)$canonical, (string)$memberId);
                }
                foreach ((array)($g['profile'] ?? []) as $cid => $p) {
                    if (is_array($p)) cid_canonical_put((string)$cid, $p);
                }
                if ($own) $conn->commit();
            }
        } catch (\Throwable $e) {}
    }

    /**
     * 已知标识列表（用于合并）
     * 返回形如 ['visitor:abc'=>true, 'member:u_001'=>true, 'email:x@y.com'=>true]
     */
    public static function knownKeys(string $visitorId = '', string $memberId = '', string $email = '', string $phone = '', string $openid = ''): array {
        $keys = [];
        if ($visitorId) $keys['visitor:' . $visitorId] = true;
        if ($memberId) $keys['member:' . $memberId] = true;
        if ($email) $keys['email:' . strtolower(trim($email))] = true;
        if ($phone) $keys['phone:' . preg_replace('/[^0-9]/', '', $phone)] = true;
        if ($openid) $keys['openid:' . $openid] = true;
        return $keys;
    }

    /**
     * 解析身份：根据任意已知标识返回主身份 canonical_id
     */
    public static function resolve(string $visitorId = '', string $memberId = '', string $email = '', string $phone = '', string $openid = ''): ?string {
        $keys = self::knownKeys($visitorId, $memberId, $email, $phone, $openid);
        // P1-1：优先 SQLite 点查（热路径，不再整读图谱）
        try {
            if (function_exists('cid_identity_ensure')) {
                cid_identity_ensure();
                $found = cid_identity_get_many($keys);
                foreach ($keys as $k => $_) {
                    if (!empty($found[$k])) return $found[$k];
                }
            }
        } catch (\Throwable $e) {}
        // 回退：原 JSON 图
        $g = self::graph();
        foreach ($keys as $k => $_) {
            if (isset($g['identities'][$k])) {
                return $g['identities'][$k];
            }
        }
        return null;
    }

    /**
     * 注册/合并身份：把一组标识归并到同一个 canonical_id
     * 若这些标识已属于不同主身份，则合并它们（图谱合并）
     */
    public static function merge(string $visitorId = '', string $memberId = '', string $email = '', string $phone = '', string $openid = ''): string {
        $g = self::graph();
        if (!isset($g['identities'])) $g['identities'] = [];
        if (!isset($g['profile'])) $g['profile'] = [];

        $keys = self::knownKeys($visitorId, $memberId, $email, $phone, $openid);
        if (empty($keys)) {
            // 无任何标识：以 visitor 为准
            if ($visitorId) $keys = ['visitor:' . $visitorId => true];
            else return '';
        }

        // 找出涉及的所有已有 canonical
        $foundCanonicals = [];
        foreach ($keys as $k => $_) {
            if (isset($g['identities'][$k]) && !in_array($g['identities'][$k], $foundCanonicals, true)) {
                $foundCanonicals[] = $g['identities'][$k];
            }
        }

        // 决定 canonical_id：优先已存在且关联了 member 的那个，否则新建
        $canonical = '';
        foreach ($foundCanonicals as $cid) {
            $p = $g['profile'][$cid] ?? [];
            if (!empty($p['member_id'])) { $canonical = $cid; break; }
        }
        if (!$canonical && $foundCanonicals) $canonical = $foundCanonicals[0];
        if (!$canonical) {
            $canonical = 'usr_' . bin2hex(random_bytes(6));
            $g['profile'][$canonical] = [
                'member_id' => '', 'email' => '', 'phone' => '',
                'visitors' => [], 'tags' => [], 'properties' => [],
                'first_seen' => date('Y-m-d H:i:s'), 'last_seen' => date('Y-m-d H:i:s'),
                'merge_count' => 1, 'merged_at' => '',
            ];
        }

        // 合并多个 canonical → 全部指向主 canonical
        foreach ($foundCanonicals as $cid) {
            if ($cid === $canonical) continue;
            self::absorbProfile($g, $canonical, $cid);
        }

        // 写入所有 keys → canonical
        foreach ($keys as $k => $_) {
            $g['identities'][$k] = $canonical;
        }

        // 更新主画像冗余字段
        $p = &$g['profile'][$canonical];
        if ($memberId && empty($p['member_id'])) $p['member_id'] = $memberId;
        if ($email) $p['email'] = $email;
        if ($phone) $p['phone'] = $phone;
        if ($visitorId && !in_array($visitorId, $p['visitors'], true)) $p['visitors'][] = $visitorId;
        $p['last_seen'] = date('Y-m-d H:i:s');

        self::saveGraph($g);

        // 同步到 CdpSystem 画像：把匿名访客数据合并到主身份
        self::syncCdpProfiles($canonical, $g);

        return $canonical;
    }

    /**
     * 把被合并 canonical 的画像吸收到主 canonical
     */
    private static function absorbProfile(array &$g, string $main, string $sub): void {
        $sp = $g['profile'][$sub] ?? [];
        $mp = &$g['profile'][$main];

        foreach ($sp['visitors'] ?? [] as $v) {
            if (!in_array($v, $mp['visitors'] ?? [], true)) $mp['visitors'][] = $v;
        }
        foreach ($sp['tags'] ?? [] as $t) {
            if (!in_array($t, $mp['tags'] ?? [], true)) $mp['tags'][] = $t;
        }
        foreach ($sp['properties'] ?? [] as $k => $v) {
            if (!isset($mp['properties'][$k]) || empty($mp['properties'][$k])) $mp['properties'][$k] = $v;
        }
        if (empty($mp['member_id']) && !empty($sp['member_id'])) $mp['member_id'] = $sp['member_id'];
        if (empty($mp['email']) && !empty($sp['email'])) $mp['email'] = $sp['email'];
        if (empty($mp['phone']) && !empty($sp['phone'])) $mp['phone'] = $sp['phone'];
        if (empty($mp['first_seen']) || ($sp['first_seen'] ?? '') < $mp['first_seen']) $mp['first_seen'] = $sp['first_seen'] ?? $mp['first_seen'];
        if (($sp['last_seen'] ?? '') > $mp['last_seen']) $mp['last_seen'] = $sp['last_seen'];

        $mp['merge_count'] = (int)($mp['merge_count'] ?? 1) + (int)($sp['merge_count'] ?? 1);
        $mp['merged_at'] = date('Y-m-d H:i:s');
        $mp['merged_from'][] = $sub;

        unset($g['profile'][$sub]);
        // 把 sub 的 identities 重指向 main（由其调用方处理 keys 写入）
    }

    /**
     * 同步到 CdpSystem：把 identity 图谱主画像按行合并进 SQLite cdp_profiles（不加载全表）
     */
    private static function syncCdpProfiles(string $canonical, array $g): void {
        require_once __DIR__ . '/CdpProfileStore.php';
        $p = $g['profile'][$canonical] ?? [];
        $main = cdp_profile_get($canonical);

        // 1. 主画像已存在则更新，否则新建
        if (is_array($main)) {
            $main['member_id'] = $p['member_id'] ?? $main['member_id'] ?? '';
            $main['last_seen'] = $p['last_seen'] ?? $main['last_seen'] ?? '';
            if (!is_array($main['properties'] ?? null)) $main['properties'] = [];
            if (!is_array($main['tags'] ?? null)) $main['tags'] = [];
            foreach (['email', 'name', 'phone', 'company', 'city'] as $k) {
                if (!empty($p['properties'][$k])) $main['properties'][$k] = $p['properties'][$k];
            }
        } else {
            $main = [
                'visitor_id' => $canonical,
                'member_id' => $p['member_id'] ?? '',
                'first_seen' => $p['first_seen'] ?? date('Y-m-d H:i:s'),
                'last_seen' => $p['last_seen'] ?? date('Y-m-d H:i:s'),
                'properties' => $p['properties'] ?? [],
                'events_count' => 0,
                'tags' => $p['tags'] ?? [],
            ];
        }

        // 2. 按行吸收被合并的匿名 visitor 画像数据并删除旧行
        foreach ($p['visitors'] ?? [] as $vid) {
            $vidStr = (string)$vid;
            if ($vidStr === '' || $vidStr === $canonical) continue;
            $vp = cdp_profile_get($vidStr);
            if (is_array($vp)) {
                foreach ($vp['tags'] ?? [] as $t) {
                    if (!in_array($t, $main['tags'], true)) $main['tags'][] = $t;
                }
                foreach ($vp['properties'] ?? [] as $k => $v) {
                    if (empty($main['properties'][$k])) $main['properties'][$k] = $v;
                }
                $main['events_count'] = (int)($main['events_count'] ?? 0) + (int)($vp['events_count'] ?? 0);
                cdp_profile_delete($vidStr);
            }
        }

        cdp_profile_put($canonical, $main);
    }

    /**
     * 获取统一用户画像（主身份 + 各匿名子画像合并视图）
     */
    public static function unifiedProfile(string $visitorId = '', string $memberId = '', string $email = ''): ?array {
        $canonical = self::resolve($visitorId, $memberId, $email);
        if (!$canonical) return null;
        $p = function_exists('cid_canonical_get') ? cid_canonical_get($canonical) : null;
        if (!is_array($p)) {
            $g = self::graph();
            $p = $g['profile'][$canonical] ?? null;
        }
        if (!$p) return null;

        require_once __DIR__ . '/CdpProfileStore.php';
        $cdp = cdp_profile_get($canonical) ?? [];
        return [
            'canonical_id' => $canonical,
            'identity' => $p,
            'cdp_profile' => $cdp,
        ];
    }

    /**
     * 按 member 或 email 获取所有关联 visitor（多设备）
     */
    public static function linkedVisitors(string $memberId = ''): array {
        $g = self::graph();
        $out = [];
        foreach ($g['profile'] ?? [] as $cid => $p) {
            if ($memberId && ($p['member_id'] ?? '') === $memberId) {
                $out[$cid] = $p['visitors'] ?? [];
            }
        }
        return $out;
    }

    /**
     * 全量统计
     */
    public static function stats(): array {
        // P1-1：优先 SQLite 统计（行级），失败回退 JSON 图
        try {
            if (function_exists('cid_stats')) return cid_stats();
        } catch (\Throwable $e) {}
        $g = self::graph();
        $profiles = $g['profile'] ?? [];
        $merged = 0;
        foreach ($profiles as $p) $merged += max(0, (int)($p['merge_count'] ?? 1) - 1);
        return [
            'canonical_profiles' => count($profiles),
            'known_identities' => count($g['identities'] ?? []),
            'merged_events' => $merged,
            'with_member' => count(array_filter($profiles, fn($p) => !empty($p['member_id']))),
        ];
    }
}
