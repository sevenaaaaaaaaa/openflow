<?php
declare(strict_types=1);
/**
 * CdpProfileStore —— CDP 画像的 SQLite 存储层
 *
 * 【为什么】画像原先存 data/cdp/profiles.json，一个大字典整存整取：每来一个事件，
 * updateProfile 都要「读全量 → 改一条 → 写全量」，写放大随用户数平方级恶化，
 * 是 CDP 上量的第一块地基债。本层把画像迁到 SQLite：一画像一行，
 * visitor_id 主键 + member_id 索引；读写都按行，updateProfile 不再动全量。
 *
 * 【迁移】首次访问自动把老 profiles.json 一次性导入表（事务内、INSERT OR REPLACE
 * 幂等），并留 marker 防重导；**保留原 profiles.json 不删**，作回滚备份。
 *
 * 依赖仅 Database + DATA_DIR（不 require config），便于隔离测试。
 * 只负责画像的落库；画像字段计算仍在 CdpSystem，分群洞察在 SegmentEngine/CdpInsight。
 */

require_once __DIR__ . '/Database.php';

if (!function_exists('cdp_profile_ensure')) {

    function cdp_profile_ensure(): void {
        static $ready = false;
        if ($ready) return;
        Database::execute("CREATE TABLE IF NOT EXISTS cdp_profiles (
            visitor_id TEXT PRIMARY KEY,
            member_id  TEXT DEFAULT '',
            updated_at TEXT DEFAULT '',
            data       TEXT DEFAULT '{}'
        )");
        Database::execute("CREATE INDEX IF NOT EXISTS idx_cdp_profiles_member ON cdp_profiles(member_id)");

        // 一次性迁移：老 profiles.json → 表（保留原文件作回滚备份）
        $marker = DATA_DIR . '/cdp/.profiles_migrated';
        if (!is_file($marker)) {
            $file = DATA_DIR . '/cdp/profiles.json';
            $legacy = _cdp_profile_read_json($file);
            if (is_array($legacy) && $legacy) {
                $conn = Database::conn();
                $own = !$conn->inTransaction();
                if ($own) $conn->beginTransaction();
                try {
                    foreach ($legacy as $vid => $p) {
                        if (is_array($p)) cdp_profile_put((string)$vid, $p);
                    }
                    if ($own) $conn->commit();
                } catch (\Throwable $e) {
                    if ($own && $conn->inTransaction()) $conn->rollBack();
                    $ready = true;   // 别卡死请求；下次再试导入
                    return;
                }
            }
            @mkdir(dirname($marker), 0755, true);
            @file_put_contents($marker, date('c'));
        }
        $ready = true;
    }

    /** 单画像写入（幂等 upsert）。member_id 抽成列便于按会员查。 */
    function cdp_profile_put(string $visitorId, array $profile): void {
        Database::execute(
            "INSERT OR REPLACE INTO cdp_profiles (visitor_id, member_id, updated_at, data) VALUES (?,?,?,?)",
            [
                $visitorId,
                (string)($profile['member_id'] ?? ''),
                date('Y-m-d H:i:s'),
                json_encode($profile, JSON_UNESCAPED_UNICODE),
            ]
        );
    }

    /** 按 visitor_id 取一条（按行读，不碰全量）。 */
    function cdp_profile_get(string $visitorId): ?array {
        cdp_profile_ensure();
        $rows = Database::query("SELECT data FROM cdp_profiles WHERE visitor_id = ?", [$visitorId]);
        if (!$rows) return null;
        $d = json_decode($rows[0]['data'] ?? 'null', true);
        return is_array($d) ? $d : null;
    }

    /** 画像总数（O(1) 计数，不把全表读进内存）。 */
    function cdp_profile_count(): int {
        cdp_profile_ensure();
        $rows = Database::query("SELECT COUNT(*) AS n FROM cdp_profiles");
        return (int)($rows[0]['n'] ?? 0);
    }

    /**
     * 取最近活跃画像，返回 {visitor_id => profile} 字典（与老 allProfiles 同形）。
     * 默认上限 5000 条并流式 fetch，避免 8 万+ 画像库把 PHP 256MB 内存打爆（传 0 表示显式不限）。
     */
    function cdp_profile_all(int $limit = 5000): array {
        cdp_profile_ensure();
        $conn = Database::conn();
        $sql = $limit > 0
            ? "SELECT visitor_id, data FROM cdp_profiles ORDER BY updated_at DESC LIMIT " . $limit
            : "SELECT visitor_id, data FROM cdp_profiles";
        $stmt = $conn->query($sql);
        if (!$stmt) return [];
        $out = [];
        while ($r = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $d = json_decode((string)($r['data'] ?? 'null'), true);
            if (is_array($d)) $out[(string)$r['visitor_id']] = $d;
        }
        return $out;
    }

    /**
     * 全量写回：让表精确等于给定集合——集合内 upsert、集合外删除。
     * 安全护栏：当表内已有超过 4500 条且入参 ≤ 5000 条（典型来自 cdp_profile_all 默认分页窗口）时，
     * 仅执行 upsert、绝不误删窗口外的历史画像。
     */
    function cdp_profile_save_all(array $profiles): void {
        cdp_profile_ensure();
        $conn = Database::conn();
        $totalExisting = cdp_profile_count();
        $allowPrune = !($totalExisting > 4500 && count($profiles) <= 5000);
        $toDelete = [];
        if ($allowPrune) {
            $existing = array_map('strval', array_column(Database::query("SELECT visitor_id FROM cdp_profiles"), 'visitor_id'));
            $keep = array_map('strval', array_keys($profiles));
            $toDelete = array_values(array_diff($existing, $keep));
        }

        $own = !$conn->inTransaction();
        if ($own) $conn->beginTransaction();
        try {
            foreach (array_chunk($toDelete, 200) as $chunk) {
                $ph = implode(',', array_fill(0, count($chunk), '?'));
                Database::execute("DELETE FROM cdp_profiles WHERE visitor_id IN ($ph)", $chunk);
            }
            foreach ($profiles as $vid => $p) {
                if (is_array($p)) cdp_profile_put((string)$vid, $p);
            }
            if ($own) $conn->commit();
        } catch (\Throwable $e) {
            if ($own && $conn->inTransaction()) $conn->rollBack();
            throw $e;
        }
    }

    /** 删一条画像（供未来身份合并显式删除用）。 */
    function cdp_profile_delete(string $visitorId): void {
        Database::execute("DELETE FROM cdp_profiles WHERE visitor_id = ?", [$visitorId]);
    }

    function _cdp_profile_read_json(string $f): array {
        if (function_exists('json_read')) return json_read($f);
        if (!is_file($f)) return [];
        $d = json_decode((string)file_get_contents($f), true);
        return is_array($d) ? $d : [];
    }
}
