<?php
declare(strict_types=1);
/**
 * RawEventArchive —— 原始事件报文只读归档层（Batch 1 · UserLoop 并入底座）
 *
 * 【为什么存在】
 *   OpenFlow 的 events 表存的是归一化后的行为事件（供漏斗/分群/看板实时查询），
 *   而第三方 Webhook（Shopify / HubSpot / Segment / GA4 / 神策）以及历史 UserLoop
 *   监测数据必须保留 100% 原始 JSON 报文，确保：
 *     1. 原始监测证据零丢失、可追溯、可按 archive_key 精确幂等去重；
 *     2. 未来解析规则升级后，可通过 raw_event_archive_replay() 无损重放；
 *     3. 历史 UserLoop 12.8 万+ 监测事件迁移时可批量事务写入、不污染热查询。
 *
 * 依赖仅 Database + DATA_DIR（不强依赖 admin/config.php），便于 CLI 导入与单测隔离。
 */

require_once __DIR__ . '/Database.php';

if (!function_exists('raw_event_archive_ensure')) {

    /**
     * 确保 cdp_raw_events 归档表与索引存在（按 PDO 实例缓存，支持多库隔离测试）
     */
    function raw_event_archive_ensure(): void {
        static $readyConnId = 0;
        $conn = Database::conn();
        $cid = spl_object_id($conn);
        if ($readyConnId === $cid) return;

        $conn->exec("CREATE TABLE IF NOT EXISTS cdp_raw_events (
            id          INTEGER PRIMARY KEY AUTOINCREMENT,
            archive_key TEXT NOT NULL UNIQUE,
            source      TEXT NOT NULL DEFAULT '',
            tenant      TEXT NOT NULL DEFAULT 'default',
            event_name  TEXT NOT NULL DEFAULT '',
            distinct_id TEXT NOT NULL DEFAULT '',
            user_id     TEXT NOT NULL DEFAULT '',
            event_id    TEXT NOT NULL DEFAULT '',
            raw_payload TEXT NOT NULL DEFAULT '{}',
            received_at TEXT NOT NULL DEFAULT '',
            archived_at TEXT NOT NULL DEFAULT ''
        )");
        $conn->exec("CREATE INDEX IF NOT EXISTS idx_cdp_raw_source_ts ON cdp_raw_events(source, received_at)");
        $conn->exec("CREATE INDEX IF NOT EXISTS idx_cdp_raw_distinct ON cdp_raw_events(distinct_id)");
        $conn->exec("CREATE INDEX IF NOT EXISTS idx_cdp_raw_event_id ON cdp_raw_events(event_id)");
        $readyConnId = $cid;
    }

    /**
     * 归一化单条归档记录字段，确保原报文 JSON 与幂等键完整
     *
     * @param array<string,mixed> $record
     * @return array{archive_key:string,source:string,tenant:string,event_name:string,distinct_id:string,user_id:string,event_id:string,raw_payload:string,received_at:string,archived_at:string}
     */
    function raw_event_archive_normalize(array $record): array {
        $source = trim((string)($record['source'] ?? 'unknown')) ?: 'unknown';
        $tenant = trim((string)($record['tenant'] ?? 'default')) ?: 'default';
        $eventName = trim((string)($record['event_name'] ?? $record['event'] ?? ''));
        $distinctId = trim((string)($record['distinct_id'] ?? $record['visitor_id'] ?? ''));
        $userId = trim((string)($record['user_id'] ?? ''));
        $eventId = trim((string)($record['event_id'] ?? $record['message_id'] ?? ''));

        $raw = $record['raw_payload'] ?? $record['payload'] ?? '{}';
        if (is_string($raw)) {
            $rawJson = $raw !== '' ? $raw : '{}';
        } else {
            $encoded = json_encode($raw, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $rawJson = is_string($encoded) ? $encoded : '{}';
        }

        $receivedAt = trim((string)($record['received_at'] ?? $record['created_at'] ?? ''));
        if ($receivedAt === '') $receivedAt = gmdate('Y-m-d\TH:i:s\Z');
        $archivedAt = trim((string)($record['archived_at'] ?? ''));
        if ($archivedAt === '') $archivedAt = gmdate('Y-m-d\TH:i:s\Z');

        $archiveKey = trim((string)($record['archive_key'] ?? ''));
        if ($archiveKey === '') {
            if ($eventId !== '') {
                $archiveKey = $source . ':' . $tenant . ':evt:' . substr($eventId, 0, 160);
            } else {
                $archiveKey = $source . ':' . $tenant . ':sha:' . hash('sha256', $rawJson . '|' . $receivedAt . '|' . $distinctId);
            }
        }

        return [
            'archive_key' => substr($archiveKey, 0, 240),
            'source'      => substr($source, 0, 64),
            'tenant'      => substr($tenant, 0, 64),
            'event_name'  => substr($eventName, 0, 128),
            'distinct_id' => substr($distinctId, 0, 191),
            'user_id'     => substr($userId, 0, 128),
            'event_id'    => substr($eventId, 0, 191),
            'raw_payload' => $rawJson,
            'received_at' => substr($receivedAt, 0, 64),
            'archived_at' => substr($archivedAt, 0, 64),
        ];
    }

    /**
     * 幂等写入单条原始事件报文（INSERT OR IGNORE）
     *
     * @param array<string,mixed> $record
     * @return array{ok:bool,inserted:bool,archive_key:string}
     */
    function raw_event_archive_put(array $record): array {
        raw_event_archive_ensure();
        $row = raw_event_archive_normalize($record);
        $conn = Database::conn();
        $stmt = $conn->prepare(
            "INSERT OR IGNORE INTO cdp_raw_events
             (archive_key, source, tenant, event_name, distinct_id, user_id, event_id, raw_payload, received_at, archived_at)
             VALUES (?,?,?,?,?,?,?,?,?,?)"
        );
        $stmt->execute([
            $row['archive_key'], $row['source'], $row['tenant'], $row['event_name'],
            $row['distinct_id'], $row['user_id'], $row['event_id'], $row['raw_payload'],
            $row['received_at'], $row['archived_at'],
        ]);
        $inserted = $stmt->rowCount() > 0;
        if ($inserted && defined('DATA_DIR')) @unlink(DATA_DIR . '/cache/raw_archive_stats.json');
        return [
            'ok'          => true,
            'inserted'    => $inserted,
            'archive_key' => $row['archive_key'],
        ];
    }

    /**
     * 事务批量幂等归档（用于历史 UserLoop 大批量回灌）
     *
     * @param list<array<string,mixed>> $records
     * @return array{ok:bool,inserted:int,skipped:int,total:int}
     */
    function raw_event_archive_put_batch(array $records): array {
        if (!$records) return ['ok' => true, 'inserted' => 0, 'skipped' => 0, 'total' => 0];
        raw_event_archive_ensure();
        $conn = Database::conn();
        $own = !$conn->inTransaction();
        if ($own) $conn->beginTransaction();

        $inserted = 0;
        $skipped = 0;
        try {
            $stmt = $conn->prepare(
                "INSERT OR IGNORE INTO cdp_raw_events
                 (archive_key, source, tenant, event_name, distinct_id, user_id, event_id, raw_payload, received_at, archived_at)
                 VALUES (?,?,?,?,?,?,?,?,?,?)"
            );
            foreach ($records as $rec) {
                $row = raw_event_archive_normalize($rec);
                $stmt->execute([
                    $row['archive_key'], $row['source'], $row['tenant'], $row['event_name'],
                    $row['distinct_id'], $row['user_id'], $row['event_id'], $row['raw_payload'],
                    $row['received_at'], $row['archived_at'],
                ]);
                if ($stmt->rowCount() > 0) $inserted++;
                else $skipped++;
            }
            if ($own) $conn->commit();
        } catch (\Throwable $e) {
            if ($own && $conn->inTransaction()) $conn->rollBack();
            throw $e;
        }
        if ($inserted > 0 && defined('DATA_DIR')) @unlink(DATA_DIR . '/cache/raw_archive_stats.json');
        return ['ok' => true, 'inserted' => $inserted, 'skipped' => $skipped, 'total' => count($records)];
    }

    /**
     * 按 archive_key 精确读取归档原报文
     *
     * @return array<string,mixed>|null
     */
    function raw_event_archive_get(string $archiveKey): ?array {
        raw_event_archive_ensure();
        $rows = Database::query("SELECT * FROM cdp_raw_events WHERE archive_key = ? LIMIT 1", [$archiveKey]);
        if (!$rows) return null;
        $r = $rows[0];
        $decoded = json_decode((string)($r['raw_payload'] ?? '{}'), true);
        $r['decoded_payload'] = is_array($decoded) ? $decoded : null;
        return $r;
    }

    /**
     * 按条件分页浏览归档原报文（只读）
     *
     * @param array<string,mixed> $filters
     * @return list<array<string,mixed>>
     */
    function raw_event_archive_list(array $filters = [], int $limit = 50, int $offset = 0): array {
        raw_event_archive_ensure();
        $limit = max(1, min(500, $limit));
        $offset = max(0, $offset);
        $where = [];
        $params = [];

        if (!empty($filters['source'])) {
            $where[] = 'source = ?';
            $params[] = (string)$filters['source'];
        }
        if (!empty($filters['tenant'])) {
            $where[] = 'tenant = ?';
            $params[] = (string)$filters['tenant'];
        }
        if (!empty($filters['event_name'])) {
            $where[] = 'event_name = ?';
            $params[] = (string)$filters['event_name'];
        }
        if (!empty($filters['distinct_id'])) {
            $where[] = 'distinct_id = ?';
            $params[] = (string)$filters['distinct_id'];
        }
        if (!empty($filters['since'])) {
            $where[] = 'received_at >= ?';
            $params[] = (string)$filters['since'];
        }
        if (!empty($filters['until'])) {
            $where[] = 'received_at <= ?';
            $params[] = (string)$filters['until'];
        }

        $sql = "SELECT * FROM cdp_raw_events";
        if ($where) $sql .= " WHERE " . implode(' AND ', $where);
        $sql .= " ORDER BY id DESC LIMIT {$limit} OFFSET {$offset}";
        return Database::query($sql, $params);
    }

    /**
     * 统计原报文归档规模与来源分布（30 秒轻量缓存，写入时自动失效，避免 12 万+ 行每次点页面都扫表）
     *
     * @return array{total:int,by_source:array<string,int>,earliest_at:string,latest_at:string}
     */
    function raw_event_archive_stats(bool $fresh = false): array {
        raw_event_archive_ensure();
        $cacheFile = (defined('DATA_DIR') ? DATA_DIR : sys_get_temp_dir()) . '/cache/raw_archive_stats.json';
        if (!$fresh && is_file($cacheFile) && (time() - (int)@filemtime($cacheFile)) < 30) {
            $cached = json_decode((string)@file_get_contents($cacheFile), true);
            if (is_array($cached) && isset($cached['total'], $cached['by_source'])) {
                return $cached;
            }
        }
        $summary = Database::query("SELECT COUNT(*) AS total, MIN(received_at) AS earliest_at, MAX(received_at) AS latest_at FROM cdp_raw_events");
        $bySrcRows = Database::query("SELECT source, COUNT(*) AS cnt FROM cdp_raw_events GROUP BY source ORDER BY cnt DESC");
        $bySource = [];
        foreach ($bySrcRows as $r) {
            $bySource[(string)$r['source']] = (int)$r['cnt'];
        }
        $res = [
            'total'       => (int)($summary[0]['total'] ?? 0),
            'by_source'   => $bySource,
            'earliest_at' => (string)($summary[0]['earliest_at'] ?? ''),
            'latest_at'   => (string)($summary[0]['latest_at'] ?? ''),
        ];
        @mkdir(dirname($cacheFile), 0755, true);
        @file_put_contents($cacheFile, json_encode($res, JSON_UNESCAPED_UNICODE));
        return $res;
    }

    /**
     * 重放一条已归档原报文（默认走 ingest_handle_formatted 且不再二次归档）
     *
     * @return array<string,mixed>
     */
    function raw_event_archive_replay(string $archiveKey, ?callable $sink = null): array {
        $row = raw_event_archive_get($archiveKey);
        if (!$row) return ['ok' => false, 'error' => 'archive_not_found', 'archive_key' => $archiveKey];
        $payload = $row['decoded_payload'] ?? null;
        if (!is_array($payload)) {
            return ['ok' => false, 'error' => 'invalid_json_payload', 'archive_key' => $archiveKey];
        }
        if ($sink !== null) {
            $res = $sink($payload, $row);
            return ['ok' => true, 'archive_key' => $archiveKey, 'result' => $res];
        }
        require_once __DIR__ . '/IngestAdapters.php';
        $res = ingest_handle_formatted($payload, ['archive' => false, 'archive_key' => $archiveKey]);
        return array_merge(['archive_key' => $archiveKey, 'replayed' => true], $res);
    }
}
