<?php
declare(strict_types=1);
/**
 * UserLoopImporter —— 线上 UserLoop 历史监测数据幂等导入器（Batch 1）
 *
 * 严格对齐已核验的线上 UserLoop 双库结构：
 *   1. SQLite 主库（userloop.db）：
 *      - users(id, distinct_id, email, name, stage, props, stats, first_seen, last_seen)
 *      - identities(id, user_id, type, value, verified, source, created_at)
 *        type ∈ {anonymous_id, email, openflow_visitor, openflow_member, phone, websflow_visitor}
 *      - events(id, user_id, distinct_id, event, props, source, event_id, created_at)
 *   2. MySQL 事件库（userloop.events，127.0.0.1:3307）：
 *      - events(id, user_id, distinct_id, event, props, source, event_id, created_at)
 *
 * 迁移纪律：
 *   - 源库严格只读（绝不写源）；
 *   - 身份先于画像与事件（保持匿名→实名关系完整）；
 *   - 100% 原报文落 cdp_raw_events（RawEventArchive），归一化事件幂等落 EventStore（message_id 去重）；
 *   - 支持 dry_run 演练并输出逐项对账报告。
 */

require_once __DIR__ . '/Database.php';
require_once __DIR__ . '/EventStore.php';
require_once __DIR__ . '/CdpIdentityStore.php';
require_once __DIR__ . '/CdpProfileStore.php';
require_once __DIR__ . '/RawEventArchive.php';
require_once __DIR__ . '/IngestAdapters.php';

if (!function_exists('userloop_import_sqlite')) {

    /**
     * 将 UserLoop SQLite 主库（users + identities + 旧段 events）只读幂等导入 OpenFlow
     *
     * @param array<string,mixed> $opts  dry_run(bool), tenant(string), batch_size(int), include_events(bool)
     * @return array<string,mixed>
     */
    function userloop_import_sqlite(string $sqlitePath, array $opts = []): array {
        if (!is_file($sqlitePath)) {
            return ['ok' => false, 'error' => 'SQLite 文件不存在: ' . $sqlitePath];
        }
        $dryRun = !empty($opts['dry_run']);
        $tenant = trim((string)($opts['tenant'] ?? 'default')) ?: 'default';
        $batchSize = max(50, min(5000, (int)($opts['batch_size'] ?? 500)));
        $includeEvents = ($opts['include_events'] ?? true) !== false;

        $src = new PDO('sqlite:' . $sqlitePath, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $src->exec('PRAGMA query_only = ON');

        // 1. 预加载 identities 按 user_id 分组（内存可控：79,879 行约 12MB）
        $idByUser = [];
        $identitiesRead = 0;
        $hasIdentities = (bool)$src->query("SELECT 1 FROM sqlite_master WHERE type='table' AND name='identities'")->fetchColumn();
        if ($hasIdentities) {
            $stmt = $src->query("SELECT user_id, type, value, source FROM identities ORDER BY id ASC");
            while ($r = $stmt->fetch(PDO::FETCH_ASSOC)) {
                $identitiesRead++;
                $uid = (string)($r['user_id'] ?? '');
                if ($uid === '') continue;
                $idByUser[$uid][] = [
                    'type'   => (string)($r['type'] ?? ''),
                    'value'  => (string)($r['value'] ?? ''),
                    'source' => (string)($r['source'] ?? ''),
                ];
            }
        }

        // 2. 读取 users 并按批导入 CdpIdentityStore + CdpProfileStore
        $usersRead = 0;
        $canonicalWritten = 0;
        $profilesWritten = 0;
        $hasUsers = (bool)$src->query("SELECT 1 FROM sqlite_master WHERE type='table' AND name='users'")->fetchColumn();
        if ($hasUsers) {
            if (!$dryRun) {
                cid_identity_ensure();
                cdp_profile_ensure();
            }
            $stmt = $src->query("SELECT id, distinct_id, email, name, stage, props, stats, first_seen, last_seen FROM users ORDER BY rowid ASC");
            $batch = [];
            while ($u = $stmt->fetch(PDO::FETCH_ASSOC)) {
                $usersRead++;
                $batch[] = $u;
                if (count($batch) >= $batchSize) {
                    if (!$dryRun) {
                        [$cw, $pw] = _userloop_flush_user_batch($batch, $idByUser, $tenant);
                        $canonicalWritten += $cw;
                        $profilesWritten += $pw;
                    }
                    $batch = [];
                }
            }
            if ($batch && !$dryRun) {
                [$cw, $pw] = _userloop_flush_user_batch($batch, $idByUser, $tenant);
                $canonicalWritten += $cw;
                $profilesWritten += $pw;
            }
        }

        // 3. 导入 SQLite 旧段 events（2026-09-17 切 MySQL 前遗留）
        $eventsReport = ['events_read' => 0, 'raw_archived' => 0, 'raw_skipped' => 0, 'events_inserted' => 0, 'events_deduped' => 0, 'by_source' => []];
        $hasEvents = $includeEvents && (bool)$src->query("SELECT 1 FROM sqlite_master WHERE type='table' AND name='events'")->fetchColumn();
        if ($hasEvents) {
            $evStmt = $src->query("SELECT id, user_id, distinct_id, event, props, source, event_id, created_at FROM events ORDER BY id ASC");
            $eventsReport = userloop_import_events_stream($evStmt, 'userloop_sqlite', [
                'dry_run'    => $dryRun,
                'tenant'     => $tenant,
                'batch_size' => $batchSize,
            ]);
        }

        return [
            'ok'                => true,
            'dry_run'           => $dryRun,
            'tenant'            => $tenant,
            'users_read'        => $usersRead,
            'identities_read'   => $identitiesRead,
            'canonical_written' => $canonicalWritten,
            'profiles_written'  => $profilesWritten,
            'events'            => $eventsReport,
        ];
    }

    /**
     * 内部：批量提交 UserLoop users + identities 到 OpenFlow SQLite
     *
     * @param list<array<string,mixed>> $batch
     * @param array<string,list<array{type:string,value:string,source:string}>> $idByUser
     * @return array{0:int,1:int}
     */
    function _userloop_flush_user_batch(array $batch, array $idByUser, string $tenant): array {
        $conn = Database::conn();
        $own = !$conn->inTransaction();
        if ($own) $conn->beginTransaction();

        $cw = 0;
        $pw = 0;
        try {
            foreach ($batch as $u) {
                $uid = trim((string)($u['id'] ?? ''));
                $distinctId = trim((string)($u['distinct_id'] ?? ''));
                $email = strtolower(trim((string)($u['email'] ?? '')));
                $name = trim((string)($u['name'] ?? ''));
                $stage = trim((string)($u['stage'] ?? 'visitor'));
                $props = json_decode((string)($u['props'] ?? '{}'), true);
                if (!is_array($props)) $props = [];
                $stats = json_decode((string)($u['stats'] ?? '{}'), true);
                if (!is_array($stats)) $stats = [];

                $visitors = $distinctId !== '' ? [$distinctId] : [];
                $phone = '';
                $memberId = trim((string)($props['openflow_member_id'] ?? ''));
                $wfVisitor = '';
                $extraKeys = [];

                foreach (($idByUser[$uid] ?? []) as $idRow) {
                    $t = $idRow['type'];
                    $v = trim($idRow['value']);
                    if ($v === '') continue;
                    if ($t === 'email' && $email === '') $email = strtolower($v);
                    elseif ($t === 'phone' && $phone === '') $phone = $v;
                    elseif ($t === 'openflow_member' && $memberId === '') $memberId = $v;
                    elseif ($t === 'websflow_visitor') $wfVisitor = $v;
                    elseif ($t === 'anonymous_id' || $t === 'openflow_visitor') $visitors[] = $v;
                    else $extraKeys[] = 'ul_' . preg_replace('/[^a-z0-9_]/i', '_', $t) . ':' . $v;
                }

                $in = [
                    'userloop_user_id'   => $uid,
                    'distinct_id'        => $distinctId,
                    'visitors'           => array_values(array_unique($visitors)),
                    'email'              => $email,
                    'phone'              => $phone,
                    'member_id'          => $memberId,
                    'websflow_visitor'   => $wfVisitor,
                    'extra_keys'         => $extraKeys,
                    'name'               => $name,
                    'stage'              => $stage,
                    'first_seen'         => (string)($u['first_seen'] ?? ''),
                    'last_seen'          => (string)($u['last_seen'] ?? ''),
                    'event_count_override' => (int)($stats['event_count'] ?? 0),
                    'event_count_delta'  => 0,
                    'properties'         => array_merge($props, ['userloop_tenant' => $tenant]),
                    'stats'              => $stats,
                ];
                $res = cid_identity_merge_row($in, 'userloop:import');
                if (!empty($res['ok'])) {
                    $cw++;
                    $cid = (string)($res['canonical_id'] ?? '');
                    $profileKey = $cid !== '' ? $cid : ($distinctId !== '' ? $distinctId : $uid);
                    if ($profileKey !== '') {
                        $existing = cdp_profile_get($profileKey) ?? [];
                        $mergedProps = array_merge($props, is_array($existing['properties'] ?? null) ? $existing['properties'] : []);
                        if ($email !== '' && empty($mergedProps['email'])) $mergedProps['email'] = $email;
                        if ($name !== '' && empty($mergedProps['name'])) $mergedProps['name'] = $name;
                        $mergedProps['userloop_stage'] = $stage;
                        $mergedProps['userloop_user_id'] = $uid;

                        $mergedProfile = array_merge($existing, [
                            'visitor_id'   => $profileKey,
                            'member_id'    => $memberId !== '' ? $memberId : (string)($existing['member_id'] ?? ''),
                            'first_seen'   => !empty($existing['first_seen']) && (string)$existing['first_seen'] < (string)($u['first_seen'] ?? '')
                                ? (string)$existing['first_seen']
                                : ((string)($u['first_seen'] ?? '') ?: date('Y-m-d H:i:s')),
                            'last_seen'    => max((string)($existing['last_seen'] ?? ''), (string)($u['last_seen'] ?? '')),
                            'properties'   => $mergedProps,
                            'events_count' => max((int)($existing['events_count'] ?? 0), (int)($stats['event_count'] ?? 0)),
                            'tags'         => is_array($existing['tags'] ?? null) ? $existing['tags'] : [],
                        ]);
                        cdp_profile_put($profileKey, $mergedProfile);
                        $pw++;
                    }
                }
            }
            if ($own) $conn->commit();
        } catch (\Throwable $e) {
            if ($own && $conn->inTransaction()) $conn->rollBack();
            throw $e;
        }
        return [$cw, $pw];
    }

    /**
     * 内部：批量刷盘原报文归档与归一化 events 表
     *
     * @param list<array<string,mixed>> $rawBatch
     * @param list<array<string,mixed>> $evBatch
     * @return array{raw_archived:int,raw_skipped:int,events_inserted:int,events_deduped:int}
     */
    function _userloop_flush_events_batch(array $rawBatch, array $evBatch): array {
        $rawArchived = 0;
        $rawSkipped = 0;
        $eventsInserted = 0;
        $eventsDeduped = 0;

        if ($rawBatch !== []) {
            $r = raw_event_archive_put_batch($rawBatch);
            $rawArchived += $r['inserted'];
            $rawSkipped += $r['skipped'];
        }
        if ($evBatch !== []) {
            $conn = EventStore::conn();
            $own = !$conn->inTransaction();
            if ($own) $conn->beginTransaction();
            try {
                $isMysql = EventStore::isMysql();
                $sql = $isMysql
                    ? "INSERT IGNORE INTO events (event, label, variant, page, uid, member_id, member_email, props, ip, created_at, session_id, message_id, ts, event_category) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)"
                    : "INSERT OR IGNORE INTO events (event, label, variant, page, uid, member_id, member_email, props, ip, created_at, session_id, message_id, ts, event_category) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)";
                $stmt = $conn->prepare($sql);
                foreach ($evBatch as $e) {
                    $stmt->execute([
                        $e['event'], '', '', $e['page'], $e['uid'], $e['member_id'], $e['member_email'],
                        $e['props_json'], '', $e['created_at'], $e['session_id'], $e['message_id'], $e['ts'], $e['category'],
                    ]);
                    if ($stmt->rowCount() > 0) $eventsInserted++;
                    else $eventsDeduped++;
                }
                if ($own) $conn->commit();
            } catch (\Throwable $ex) {
                if ($own && $conn->inTransaction()) $conn->rollBack();
                throw $ex;
            }
        }
        return [
            'raw_archived'    => $rawArchived,
            'raw_skipped'     => $rawSkipped,
            'events_inserted' => $eventsInserted,
            'events_deduped'  => $eventsDeduped,
        ];
    }

    /**
     * 将任意可迭代的 UserLoop 事件流（MySQL PDOStatement / JSONL 迭代器 / 数组）
     * 100% 原报文归档进 cdp_raw_events + 幂等落入 EventStore（events 表）
     *
     * @param iterable<mixed> $rows
     * @param array<string,mixed> $opts  dry_run(bool), tenant(string), batch_size(int)
     * @return array<string,mixed>
     */
    function userloop_import_events_stream(iterable $rows, string $sourceLabel = 'userloop_mysql', array $opts = []): array {
        $dryRun = !empty($opts['dry_run']);
        $tenant = trim((string)($opts['tenant'] ?? 'default')) ?: 'default';
        $batchSize = max(50, min(5000, (int)($opts['batch_size'] ?? 500)));

        $eventsRead = 0;
        $rawArchived = 0;
        $rawSkipped = 0;
        $eventsInserted = 0;
        $eventsDeduped = 0;
        $bySource = [];

        if (!$dryRun) {
            raw_event_archive_ensure();
            EventStore::ensureTable();
        }

        $rawBatch = [];
        $evBatch = [];

        foreach ($rows as $row) {
            if (!is_array($row)) continue;
            $eventsRead++;
            $src = trim((string)($row['source'] ?? 'unknown')) ?: 'unknown';
            $bySource[$src] = ($bySource[$src] ?? 0) + 1;

            if ($dryRun) continue;

            $rowId = (string)($row['id'] ?? '');
            $eventId = trim((string)($row['event_id'] ?? ''));
            $createdAt = trim((string)($row['created_at'] ?? ''));
            $archiveKey = $rowId !== ''
                ? ($sourceLabel . ':' . $tenant . ':id:' . $rowId)
                : ($eventId !== '' ? ($sourceLabel . ':' . $tenant . ':evt:' . substr($eventId, 0, 150)) : '');

            $rawBatch[] = [
                'archive_key' => $archiveKey,
                'source'      => $sourceLabel . ':' . $src,
                'tenant'      => $tenant,
                'event_name'  => (string)($row['event'] ?? ''),
                'distinct_id' => (string)($row['distinct_id'] ?? ''),
                'user_id'     => (string)($row['user_id'] ?? ''),
                'event_id'    => $eventId,
                'raw_payload' => $row,
                'received_at' => $createdAt,
            ];

            $normalized = ingest_userloop_to_events($row);
            foreach ($normalized as $ne) {
                $props = is_array($ne['properties'] ?? null) ? $ne['properties'] : [];
                $props['_raw_archive_key'] = $archiveKey;
                $tsSec = $createdAt !== '' ? (strtotime($createdAt) ?: time()) : time();
                $sqlDate = date('Y-m-d H:i:s', $tsSec);
                $memberId = trim((string)($ne['member_id'] ?? ''));
                if (str_starts_with($memberId, 'member:')) $memberId = substr($memberId, 7);

                $evBatch[] = [
                    'event'        => (string)$ne['event'],
                    'page'         => (string)($props['url_path'] ?? $props['page'] ?? $props['url'] ?? ''),
                    'uid'          => (string)($ne['visitor_id'] ?? ''),
                    'member_id'    => $memberId,
                    'member_email' => (string)($ne['email'] ?? ''),
                    'props_json'   => json_encode($props, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}',
                    'created_at'   => $sqlDate,
                    'session_id'   => (string)($props['session_id'] ?? ''),
                    'message_id'   => (string)($ne['message_id'] ?? ''),
                    'ts'           => $tsSec * 1000,
                    'category'     => 'userloop:' . $src,
                ];
            }

            if (count($rawBatch) >= $batchSize) {
                $res = _userloop_flush_events_batch($rawBatch, $evBatch);
                $rawArchived += $res['raw_archived'];
                $rawSkipped += $res['raw_skipped'];
                $eventsInserted += $res['events_inserted'];
                $eventsDeduped += $res['events_deduped'];
                $rawBatch = [];
                $evBatch = [];
            }
        }

        if (!$dryRun && ($rawBatch !== [] || $evBatch !== [])) {
            $res = _userloop_flush_events_batch($rawBatch, $evBatch);
            $rawArchived += $res['raw_archived'];
            $rawSkipped += $res['raw_skipped'];
            $eventsInserted += $res['events_inserted'];
            $eventsDeduped += $res['events_deduped'];
        }

        return [
            'ok'              => true,
            'dry_run'         => $dryRun,
            'source_label'    => $sourceLabel,
            'tenant'          => $tenant,
            'events_read'     => $eventsRead,
            'raw_archived'    => $rawArchived,
            'raw_skipped'     => $rawSkipped,
            'events_inserted' => $eventsInserted,
            'events_deduped'  => $eventsDeduped,
            'by_source'       => $bySource,
        ];
    }

    /**
     * 读取 JSONL 导出的事件流（生成器，低内存）
     *
     * @return \Generator<int,array<string,mixed>>
     */
    function userloop_read_jsonl_stream(string $jsonlPath): \Generator {
        $fh = @fopen($jsonlPath, 'rb');
        if (!$fh) return;
        try {
            while (($line = fgets($fh)) !== false) {
                $line = trim($line);
                if ($line === '') continue;
                $row = json_decode($line, true);
                if (is_array($row)) yield $row;
            }
        } finally {
            fclose($fh);
        }
    }
}
