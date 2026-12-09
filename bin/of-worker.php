#!/usr/bin/env php
<?php
declare(strict_types=1);
/**
 * OpenFlow 平台异步事件与插件定时 Worker（解 B5：不再只靠 1 分钟 HTTP Cron 硬扛）
 *
 * 用法：
 *   php bin/of-worker.php --once                   # 跑一轮即退出（适配 cron / 测试）
 *   php bin/of-worker.php --daemon --interval=2    # 常驻后台每 2 秒轮询消费 EventBus + 插件定时任务
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only\n");
}

$args = array_slice((array)($_SERVER['argv'] ?? []), 1);
$daemon = in_array('--daemon', $args, true);
$interval = 2;
$limit = 50;
foreach ($args as $a) {
    if (str_starts_with($a, '--interval=')) $interval = max(1, (int)substr($a, 11));
    if (str_starts_with($a, '--limit=')) $limit = max(1, min(500, (int)substr($a, 8)));
}

$_SERVER['HTTP_HOST'] = $_SERVER['HTTP_HOST'] ?? 'localhost';
$_SERVER['REQUEST_URI'] = $_SERVER['REQUEST_URI'] ?? '/cli/worker';

require_once __DIR__ . '/../admin/config.php';
require_once __DIR__ . '/../lib/EventBus.php';
require_once __DIR__ . '/../lib/PluginSystem.php';

PluginSystem::load_plugins();

// 单实例进程锁：防止多个 Worker 同时拉同一批 Outbox
$lockFile = DATA_DIR . '/event-bus/worker.lock';
@mkdir(dirname($lockFile), 0755, true);
$lockFp = @fopen($lockFile, 'c+');
if ($lockFp === false || !flock($lockFp, LOCK_EX | LOCK_NB)) {
    fwrite(STDERR, "[of-worker] 已有另一个 Worker 实例正在运行，跳过本次启动。\n");
    exit(0);
}

$runTick = function () use ($limit): array {
    $bus = EventBus::drain($limit);
    $sched = PluginSystem::run_schedules();
    return ['bus' => $bus, 'schedules' => $sched];
};

$stop = false;
if (function_exists('pcntl_signal')) {
    pcntl_async_signals(true);
    pcntl_signal(SIGTERM, function () use (&$stop): void { $stop = true; });
    pcntl_signal(SIGINT, function () use (&$stop): void { $stop = true; });
}

if (!$daemon) {
    $res = $runTick();
    echo json_encode(['ok' => true, 'mode' => 'once', 'driver' => EventBus::driver(), 'ts' => date('c')] + $res, JSON_UNESCAPED_UNICODE) . "\n";
    flock($lockFp, LOCK_UN);
    fclose($lockFp);
    exit(0);
}

echo "[of-worker] daemon started (driver=" . EventBus::driver() . ", interval={$interval}s, limit={$limit})\n";
while (!$stop) {
    $res = $runTick();
    if ($res['bus']['processed'] > 0 || (int)($res['schedules']['ran'] ?? 0) > 0) {
        echo '[' . date('H:i:s') . '] ' . json_encode($res, JSON_UNESCAPED_UNICODE) . "\n";
    }
    sleep($interval);
}

echo "[of-worker] graceful shutdown\n";
flock($lockFp, LOCK_UN);
fclose($lockFp);
