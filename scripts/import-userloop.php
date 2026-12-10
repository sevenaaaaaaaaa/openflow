#!/usr/bin/env php
<?php
declare(strict_types=1);
/**
 * UserLoop 历史监测数据幂等导入 CLI（Batch 1）
 *
 * 用法：
 *   php scripts/import-userloop.php --dry-run --sqlite=/path/to/userloop.db [--events-jsonl=/path/to/events.jsonl]
 *   php scripts/import-userloop.php --sqlite=/path/to/userloop.db --events-jsonl=/path/to/events.jsonl
 *   php scripts/import-userloop.php --mysql-dsn="mysql:host=127.0.0.1;port=3307;dbname=userloop;charset=utf8mb4" --mysql-user=userloop --mysql-pass-env=UL_MYSQL_PASS
 *
 * 纪律：源库严格只读，OpenFlow 侧全量幂等（可安全重跑），支持先 --dry-run 对账。
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only\n");
}

$opts = getopt('', [
    'dry-run',
    'sqlite:',
    'events-jsonl:',
    'mysql-dsn:',
    'mysql-user:',
    'mysql-pass-env:',
    'tenant:',
    'batch-size:',
    'help',
]);

if (isset($opts['help']) || (empty($opts['sqlite']) && empty($opts['events-jsonl']) && empty($opts['mysql-dsn']))) {
    fwrite(STDERR, "用法:\n"
        . "  php scripts/import-userloop.php [--dry-run] [--tenant=default] [--batch-size=500] \\\n"
        . "      [--sqlite=/path/to/userloop.db] \\\n"
        . "      [--events-jsonl=/path/to/mysql-events.jsonl] \\\n"
        . "      [--mysql-dsn='mysql:host=127.0.0.1;port=3307;dbname=userloop;charset=utf8mb4' --mysql-user=userloop --mysql-pass-env=UL_MYSQL_PASS]\n");
    exit(isset($opts['help']) ? 0 : 1);
}

$_SERVER['HTTP_HOST'] = $_SERVER['HTTP_HOST'] ?? 'localhost';
$_SERVER['REQUEST_URI'] = $_SERVER['REQUEST_URI'] ?? '/cli/import-userloop';

require_once __DIR__ . '/../admin/config.php';
require_once __DIR__ . '/../lib/UserLoopImporter.php';

$dryRun = array_key_exists('dry-run', $opts);
$tenant = isset($opts['tenant']) ? (string)$opts['tenant'] : 'default';
$batchSize = isset($opts['batch-size']) ? max(50, (int)$opts['batch-size']) : 500;

$report = [
    'dry_run'    => $dryRun,
    'tenant'     => $tenant,
    'started_at' => date('c'),
    'steps'      => [],
];

if (!empty($opts['sqlite'])) {
    $report['steps']['sqlite'] = userloop_import_sqlite((string)$opts['sqlite'], [
        'dry_run'    => $dryRun,
        'tenant'     => $tenant,
        'batch_size' => $batchSize,
    ]);
}

if (!empty($opts['events-jsonl'])) {
    $path = (string)$opts['events-jsonl'];
    if (!is_file($path)) {
        fwrite(STDERR, "JSONL 文件不存在: {$path}\n");
        exit(2);
    }
    $report['steps']['events_jsonl'] = userloop_import_events_stream(
        userloop_read_jsonl_stream($path),
        'userloop_mysql',
        ['dry_run' => $dryRun, 'tenant' => $tenant, 'batch_size' => $batchSize]
    );
}

if (!empty($opts['mysql-dsn'])) {
    $dsn = (string)$opts['mysql-dsn'];
    $user = (string)($opts['mysql-user'] ?? '');
    $passEnv = (string)($opts['mysql-pass-env'] ?? 'UL_MYSQL_PASS');
    $pass = getenv($passEnv) !== false ? (string)getenv($passEnv) : '';
    $pdo = new PDO($dsn, $user, $pass, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::MYSQL_ATTR_USE_BUFFERED_QUERY => false,
    ]);
    $stmt = $pdo->query("SELECT id, user_id, distinct_id, event, props, source, event_id, created_at FROM events ORDER BY id ASC");
    $report['steps']['mysql_events'] = userloop_import_events_stream(
        $stmt,
        'userloop_mysql',
        ['dry_run' => $dryRun, 'tenant' => $tenant, 'batch_size' => $batchSize]
    );
}

$report['finished_at'] = date('c');
if (!$dryRun) {
    $report['after_stats'] = [
        'cdp_identities' => cid_stats(),
        'raw_archive'    => raw_event_archive_stats(),
        'events_count'   => EventStore::count(),
    ];
}

echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n";
