<?php
declare(strict_types=1);
/**
 * Batch 1 · 线 A 契约测试：UserLoop 原报文归档层 + IngestAdapters 扩展 + 影子身份收编 + UserLoopImporter
 *   php tests/userloop_absorption_phase1_test.php
 */

$tmp = sys_get_temp_dir() . '/of-ul-p1-' . getmypid();
@mkdir($tmp . '/db', 0777, true);
@mkdir($tmp . '/plugins/userloop-engine', 0777, true);
@mkdir($tmp . '/cdp', 0777, true);

// 预置旧版影子 identities.json（验证冷启动自动收编到 SQLite）
file_put_contents($tmp . '/plugins/userloop-engine/identities.json', json_encode([
    'legacy@example.com' => [
        'key'         => 'legacy@example.com',
        'email'       => 'legacy@example.com',
        'phone'       => '13900001111',
        'distinct_id' => 'anon_legacy_01',
        'products'    => ['pro-pack'],
        'sources'     => ['payflow:order.paid'],
        'event_count' => 3,
        'first_seen'  => '2026-10-01T00:00:00Z',
        'updated_at'  => '2026-10-02T00:00:00Z',
    ],
], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));

file_put_contents($tmp . '/plugins.json', json_encode([
    'enabled' => ['userloop-engine' => true],
], JSON_UNESCAPED_UNICODE));

putenv('OF_DATA_DIR=' . $tmp);
putenv('OF_UPLOAD_DIR=' . $tmp . '/uploads');
$_SERVER['HTTP_HOST'] = 'localhost';
$_SERVER['REQUEST_URI'] = '/t';

$pass = 0; $fail = 0;
function check(string $name, bool $ok, string $detail = ''): void {
    global $pass, $fail;
    if ($ok) { $pass++; echo "  ✓ {$name}\n"; }
    else { $fail++; echo "  ✗ {$name}" . ($detail !== '' ? " — {$detail}" : '') . "\n"; }
}

require_once __DIR__ . '/../admin/config.php';
require_once __DIR__ . '/../lib/RawEventArchive.php';
require_once __DIR__ . '/../lib/CdpIdentityStore.php';
require_once __DIR__ . '/../lib/IngestAdapters.php';
require_once __DIR__ . '/../lib/UserLoopImporter.php';
require_once __DIR__ . '/../lib/PluginSystem.php';

echo "Batch 1 · 线 A（原报文归档 + IngestAdapters + 影子身份收编 + 导入器）契约测试\n";

// ── 1. 影子身份自动收编与 SQLite 唯一真源 ──
echo "\n── 1. 影子身份收编与 CdpIdentityStore ──\n";
$legacyFound = cid_canonical_find_by_key('legacy@example.com');
check('启动时自动把旧 identities.json 收编进 SQLite cdp_canonical', is_array($legacyFound) && ($legacyFound['phone'] ?? '') === '13900001111');
check('影子收编写入防重 marker', is_file($tmp . '/plugins/userloop-engine/.userloop_shadow_migrated'));
$reMig = cid_migrate_userloop_shadow($tmp . '/plugins/userloop-engine/identities.json');
check('重复调用影子迁移幂等跳过', !$reMig['migrated'] && ($reMig['skipped_reason'] ?? '') === 'already_migrated');

// 跨设备两段合并：先匿名 visitor，后通过 distinct_id + email 归并到同一 canonical
$m1 = cid_identity_merge_row(['distinct_id' => 'anon_dev_a', 'stage' => 'visitor'], 'web');
$m2 = cid_identity_merge_row(['distinct_id' => 'anon_dev_b', 'email' => 'alice@example.com'], 'signup');
$m3 = cid_identity_merge_row(['distinct_id' => 'anon_dev_a', 'email' => 'alice@example.com', 'phone' => '13800138001'], 'checkout');
check('跨设备合并收敛为同一 canonical_id', !empty($m3['ok']) && ($m3['merged'] ?? 0) === 1);
$alice = cid_canonical_find_by_key('anon_dev_a');
check('匿名 anon_dev_a 反查直达合并后实名画像', is_array($alice) && ($alice['email'] ?? '') === 'alice@example.com' && ($alice['phone'] ?? '') === '13800138001');

// 验证 userloop-engine 即使删掉镜像文件，MCP & CapabilityProvider 仍直读 SQLite 真源
userloop_record_identity(['email' => 'truth@example.com', 'phone' => '13700009999', 'product' => 'bootcamp'], 'payflow:order.paid');
@unlink(userloop_identities_file());
$tools = PluginSystem::mcp_tools();
$mcpRes = ($tools['userloop_user_profile']['cb'])(['email' => 'truth@example.com']);
check('删除影子 JSON 后 MCP userloop_user_profile 仍直读 SQLite 真源', !empty($mcpRes['found']) && ($mcpRes['profile']['phone'] ?? '') === '13700009999');
$capRes = CapabilityProvider::dispatch('ma_cdp', 'profile', ['email' => 'truth@example.com']);
check('CapabilityProvider ma_cdp/profile 直读 SQLite 真源', !empty($capRes['ok']) && ($capRes['data']['email'] ?? '') === 'truth@example.com');

// ── 2. 原报文只读归档层 RawEventArchive ──
echo "\n── 2. RawEventArchive 归档与重放 ──\n";
$p1 = raw_event_archive_put([
    'archive_key' => 'test:raw:001',
    'source'      => 'userloop_web',
    'event_name'  => 'page_view',
    'distinct_id' => 'anon_raw_1',
    'event_id'    => 'evt_raw_001',
    'raw_payload' => ['distinct_id' => 'anon_raw_1', 'event' => 'page_view', 'props' => ['page' => '/pricing']],
    'received_at' => '2026-12-09T23:00:00Z',
]);
$p2 = raw_event_archive_put([
    'archive_key' => 'test:raw:001',
    'source'      => 'userloop_web',
    'event_name'  => 'page_view',
    'distinct_id' => 'anon_raw_1',
    'raw_payload' => ['distinct_id' => 'anon_raw_1', 'event' => 'page_view'],
]);
check('原报文首次归档 inserted=true', $p1['ok'] && $p1['inserted'] === true);
check('相同 archive_key 二次归档幂等忽略 inserted=false', $p2['ok'] && $p2['inserted'] === false);
$gotRaw = raw_event_archive_get('test:raw:001');
check('原报文 JSON 可完整无损读回', is_array($gotRaw) && ($gotRaw['decoded_payload']['props']['page'] ?? '') === '/pricing');

$replayRes = raw_event_archive_replay('test:raw:001');
check('原报文重放走 IngestAdapters 成功落 CDP', !empty($replayRes['ok']) && !empty($replayRes['replayed']) && ($replayRes['ingested'] ?? 0) === 1);

// ── 3. IngestAdapters 扩展（UserLoop / Shopify / HubSpot + 修复 CdpSystem::track） ──
echo "\n── 3. IngestAdapters 6 种格式识别与幂等落库 ──\n";
check('识别 segment 格式', ingest_detect_format(['batch' => [['type' => 'track', 'event' => 'x']]]) === 'segment');
check('识别 ga4 格式', ingest_detect_format(['client_id' => 'c1', 'events' => [['name' => 'view_item']]]) === 'ga4');
check('识别 sensors 格式', ingest_detect_format(['distinct_id' => 's1', 'type' => 'track', 'event' => '$pageview']) === 'sensors');
check('识别 userloop 单事件格式', ingest_detect_format(['distinct_id' => 'anon_u1', 'event' => 'scroll_depth', 'props' => '{"depth":75}', 'source' => 'web']) === 'userloop');
check('识别 shopify 订单格式', ingest_detect_format(['id' => 9001, 'email' => 'buyer@shop.test', 'total_price' => '199.00', 'line_items' => [['sku' => 'A']]]) === 'shopify');
check('识别 hubspot 批量 webhook 格式', ingest_detect_format([['subscriptionType' => 'deal.propertyChange', 'objectId' => 555, 'propertyName' => 'dealstage', 'propertyValue' => 'closedwon', 'eventId' => 7788]]) === 'hubspot');

$beforeEvents = EventStore::count();
$rUl = ingest_handle_formatted([
    'distinct_id' => 'anon_ul_live',
    'user_id'     => 'u_live_99',
    'event'       => 'page_view',
    'props'       => '{"page":"/product/openflow","email":"ul.live@example.com"}',
    'source'      => 'web',
    'event_id'    => 'ul_live_evt_001',
    'created_at'  => '2026-12-10T10:00:00Z',
]);
$rShop = ingest_handle_formatted([
    'id'             => 88801,
    'shopify_topic'  => 'orders/paid',
    'email'          => 'shopper@example.com',
    'total_price'    => '299.00',
    'currency'       => 'CNY',
    'line_items'     => [['id' => 1, 'title' => 'Pro']],
    'created_at'     => '2026-12-10T10:05:00Z',
]);
$rHs = ingest_handle_formatted([
    [
        'eventId'          => 1002003,
        'portalId'         => 9988,
        'objectId'         => 4455,
        'subscriptionType' => 'contact.propertyChange',
        'propertyName'     => 'email',
        'propertyValue'    => 'hs.lead@example.com',
        'occurredAt'       => 1796890000000,
    ],
]);
$afterEvents = EventStore::count();
check('UserLoop 原报文接入成功并归档', !empty($rUl['ok']) && $rUl['format'] === 'userloop' && $rUl['ingested'] === 1 && !empty($rUl['archive_key']));
check('Shopify 订单接入成功并归档', !empty($rShop['ok']) && $rShop['format'] === 'shopify' && $rShop['ingested'] === 1 && $rShop['archived'] === true);
check('HubSpot Webhook 接入成功并归档', !empty($rHs['ok']) && $rHs['format'] === 'hubspot' && $rHs['ingested'] === 1 && $rHs['archived'] === true);
check('3 条事件真实写入 EventStore events 表（原 function_exists Bug 已修复）', ($afterEvents - $beforeEvents) === 3, "delta=" . ($afterEvents - $beforeEvents));
check('Shopify 买家身份同步落入 CdpIdentityStore', is_array(cid_canonical_find_by_key('shopper@example.com')));
check('HubSpot 线索身份同步落入 CdpIdentityStore', is_array(cid_canonical_find_by_key('hs.lead@example.com')));

// ── 4. UserLoopImporter 对齐线上双库结构（SQLite + MySQL/JSONL） ──
echo "\n── 4. UserLoopImporter 历史双库导入与幂等校验 ──\n";
$srcSqlite = $tmp . '/src_userloop.db';
$spdo = new PDO('sqlite:' . $srcSqlite);
$spdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$spdo->exec("CREATE TABLE users (id TEXT, distinct_id TEXT, email TEXT, name TEXT, stage TEXT, props TEXT, stats TEXT, first_seen TEXT, last_seen TEXT)");
$spdo->exec("CREATE TABLE identities (id INTEGER PRIMARY KEY, user_id TEXT, type TEXT, value TEXT, verified INTEGER, source TEXT, created_at TEXT)");
$spdo->exec("CREATE TABLE events (id INTEGER PRIMARY KEY, user_id TEXT, distinct_id TEXT, event TEXT, props TEXT, source TEXT, event_id TEXT, created_at TEXT)");
$spdo->exec("INSERT INTO users VALUES ('u_nas_1','anon_nas_1','nas.user@example.com','NasUser','paying','{\"page\":\"/pricing\"}','{\"event_count\":5}','2026-09-10T00:00:00Z','2026-12-09T23:00:00Z')");
$spdo->exec("INSERT INTO users VALUES ('u_nas_2','anon_nas_2',NULL,NULL,'visitor','{\"page\":\"/article/a\"}','{\"event_count\":1}','2026-12-09T20:00:00Z','2026-12-09T20:00:00Z')");
$spdo->exec("INSERT INTO identities VALUES (1,'u_nas_1','anonymous_id','anon_nas_1',0,'bus','2026-09-10T00:00:00Z')");
$spdo->exec("INSERT INTO identities VALUES (2,'u_nas_1','openflow_visitor','of_vis_nas_1',0,'event','2026-09-10T00:01:00Z')");
$spdo->exec("INSERT INTO identities VALUES (3,'u_nas_1','email','nas.user@example.com',1,'cdp','2026-09-10T00:02:00Z')");
$spdo->exec("INSERT INTO identities VALUES (4,'u_nas_2','anonymous_id','anon_nas_2',0,'bus','2026-12-09T20:00:00Z')");
$spdo->exec("INSERT INTO events VALUES (101,'u_nas_1','anon_nas_1','page_view','{\"page\":\"/pricing\"}','web','nas_sq_evt_101','2026-09-10T00:00:00Z')");

// 4a. dry-run 不写入
$dry = userloop_import_sqlite($srcSqlite, ['dry_run' => true]);
check('SQLite dry-run 准确统计 2 用户 / 4 身份 / 1 事件且零写入', $dry['ok'] && $dry['users_read'] === 2 && $dry['identities_read'] === 4 && $dry['canonical_written'] === 0 && ($dry['events']['events_read'] ?? 0) === 1);

// 4b. 正式导入 SQLite
$imp1 = userloop_import_sqlite($srcSqlite, ['dry_run' => false]);
check('SQLite 正式导入 2 主身份 + 2 画像 + 1 原报文归档', $imp1['ok'] && $imp1['canonical_written'] === 2 && $imp1['profiles_written'] === 2 && ($imp1['events']['raw_archived'] ?? 0) === 1 && ($imp1['events']['events_inserted'] ?? 0) === 1);
$nasFoundByOfVis = cid_canonical_find_by_key('of_vis_nas_1');
check('openflow_visitor 映射完整关联到 nas.user@example.com', is_array($nasFoundByOfVis) && ($nasFoundByOfVis['email'] ?? '') === 'nas.user@example.com');

// 4c. 模拟 MySQL 事件流（含 1 条重复 event_id + 1 条增量 web 事件）
$mysqlRows = [
    ['id' => 2001, 'user_id' => 'u_nas_1', 'distinct_id' => 'anon_nas_1', 'event' => 'page_view', 'props' => '{"page":"/pricing"}', 'source' => 'openflow', 'event_id' => 'nas_sq_evt_101', 'created_at' => '2026-09-10T00:00:00Z'],
    ['id' => 2002, 'user_id' => 'u_nas_2', 'distinct_id' => 'anon_nas_2', 'event' => 'scroll_depth', 'props' => '{"page":"/article/a","depth":80}', 'source' => 'web', 'event_id' => 'anon_nas_2-scroll_depth-1796858541319-0', 'created_at' => '2026-12-09T23:22:26Z'],
];
$impM1 = userloop_import_events_stream($mysqlRows, 'userloop_mysql');
check('MySQL 流 2 条原报文全部归档、events 表自动去重 1 条并新增 1 条', $impM1['ok'] && $impM1['raw_archived'] === 2 && $impM1['events_inserted'] === 1 && $impM1['events_deduped'] === 1);

// 4d. 二次重跑完全幂等
$impM2 = userloop_import_events_stream($mysqlRows, 'userloop_mysql');
check('MySQL 流二次重跑 0 新增（原报文与 events 全幂等）', $impM2['raw_archived'] === 0 && $impM2['raw_skipped'] === 2 && $impM2['events_inserted'] === 0 && $impM2['events_deduped'] === 2);

// 清理临时目录
$rm = function (string $d) use (&$rm): void {
    if (!is_dir($d)) return;
    foreach (scandir($d) ?: [] as $f) {
        if ($f === '.' || $f === '..') continue;
        $p = $d . '/' . $f;
        is_dir($p) ? $rm($p) : @unlink($p);
    }
    @rmdir($d);
};
$rm($tmp);

echo "\n结果：{$pass} 通过，{$fail} 失败\n";
exit($fail > 0 ? 1 : 0);
