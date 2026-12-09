<?php
declare(strict_types=1);
/**
 * OpenFlow EventBus (Platform v3 · CloudEvents 1.0)
 *
 * 解耦核心与跨语言插件（php-inproc / service / client）的标准化异步事件总线：
 *  - 统一 CloudEvents 1.0 信封：{specversion, id, source, type, time, tenant_id, idempotency_key, data}
 *  - 幂等防重放：同一 idempotency_key 不重复入队/派发
 *  - 同进程订阅者（php-inproc）：同步旁路触发（异常隔离，永不拖垮主流程）
 *  - 跨进程订阅者（service webhook）：双驱动持久化队列——
 *      1) 配置 OF_REDIS_URL 时自动启用 Redis Streams（XADD / XGROUP / XREADGROUP / XACK），故障时自动降级到 Outbox；
 *      2) 未配置 Redis 时零依赖默认走 File Outbox（flock 串行 + 原子写），由 bin/of-worker.php 异步投递；
 *      3) 失败按 5s → 30s → 300s 指数退避重试，超限入死信队列（dead-letter.json）并支持 CLI/后台一键重放。
 */

require_once __DIR__ . '/RedisClient.php';

class EventBus
{
    /** @var array<string, list<array{plugin:string,pattern:string,cb:callable}>> */
    private static array $localSubscribers = [];

    /** @var array<string, list<array{plugin:string,pattern:string,url:string,secret:string}>> */
    private static array $remoteSubscribers = [];

    private static ?RedisClient $redis = null;
    private static string $redisUrlCache = '';
    private static bool $groupEnsured = false;

    private const MAX_ATTEMPTS = 3;
    private const BACKOFF_SECS = [5, 30, 300];
    private const MAX_OUTBOX = 1000;
    private const MAX_DLQ = 500;
    private const MAX_SEEN = 2000;
    private const REDIS_GROUP = 'openflow-workers';
    private const REDIS_MAXLEN = 5000;

    private static function dir(): string
    {
        return (defined('DATA_DIR') ? DATA_DIR : (__DIR__ . '/../data')) . '/event-bus';
    }

    public static function outboxFile(): string { return self::dir() . '/outbox.json'; }
    public static function dlqFile(): string { return self::dir() . '/dead-letter.json'; }
    public static function seenFile(): string { return self::dir() . '/seen.json'; }

    /** 返回当前配置的 Redis URL（空串表示单机零依赖 File Outbox 模式） */
    public static function redisUrl(): string
    {
        $url = getenv('OF_REDIS_URL');
        return is_string($url) ? trim($url) : '';
    }

    /** 当前租户使用的 Redis Stream Key */
    public static function streamKey(): string
    {
        $custom = getenv('OF_REDIS_STREAM');
        if (is_string($custom) && trim($custom) !== '') {
            return trim($custom);
        }
        $tenant = defined('OF_TENANT_ID') && (string)OF_TENANT_ID !== '' ? (string)OF_TENANT_ID : 'default';
        $safe = preg_replace('/[^a-z0-9_-]/i', '_', $tenant) ?: 'default';
        return 'openflow:events:' . $safe;
    }

    /** 当前生效的异步队列驱动：redis_streams | file_outbox */
    public static function driver(): string
    {
        return self::redisClient() !== null ? 'redis_streams' : 'file_outbox';
    }

    /** 测试重置内存订阅者与 Redis 连接状态 */
    public static function reset(): void
    {
        self::$localSubscribers = [];
        self::$remoteSubscribers = [];
        if (self::$redis !== null) {
            self::$redis->close();
        }
        self::$redis = null;
        self::$redisUrlCache = '';
        self::$groupEnsured = false;
    }

    /**
     * 注册同进程订阅者（支持精确事件名或前缀通配如 commerce.* / *）
     */
    public static function subscribe(string $pattern, callable $cb, string $pluginId = 'core'): void
    {
        $pattern = trim($pattern);
        if ($pattern === '') return;
        self::$localSubscribers[$pattern][] = [
            'plugin'  => $pluginId,
            'pattern' => $pattern,
            'cb'      => $cb,
        ];
    }

    /**
     * 注册远端 Service Webhook 订阅者（由 openflow-plugin.json 的 events.subscribes 自动挂载）
     */
    public static function subscribeRemote(string $pluginId, string $pattern, string $webhookUrl, string $secret = ''): void
    {
        $pattern = trim($pattern);
        $webhookUrl = trim($webhookUrl);
        if ($pattern === '' || $webhookUrl === '') return;
        $list = self::$remoteSubscribers[$pattern] ?? [];
        $list = array_values(array_filter($list, fn(array $s) => $s['plugin'] !== $pluginId));
        $list[] = [
            'plugin'  => $pluginId,
            'pattern' => $pattern,
            'url'     => $webhookUrl,
            'secret'  => $secret,
        ];
        self::$remoteSubscribers[$pattern] = $list;
    }

    /** 事件类型是否匹配订阅模式（支持 exact、prefix.*、*） */
    public static function matches(string $pattern, string $eventType): bool
    {
        if ($pattern === '*' || $pattern === $eventType) return true;
        if (str_ends_with($pattern, '.*')) {
            $prefix = substr($pattern, 0, -1);
            return str_starts_with($eventType, $prefix);
        }
        return false;
    }

    /**
     * 发布标准 CloudEvents 1.0 事件。
     *
     * @param string $type           事件类型，如 commerce.order.paid / content.published / clip.captured
     * @param array  $data           事件业务载荷
     * @param string $source         事件来源，如 openflow / plugin:payflow
     * @param string $idempotencyKey 可选幂等键（留空自动生成唯一 ID）
     * @return array{ok:bool,id:string,deduped:bool,local_ran:int,queued:int,driver:string,envelope:array}
     */
    public static function publish(string $type, array $data = [], string $source = 'openflow', string $idempotencyKey = ''): array
    {
        $tenant = defined('OF_TENANT_ID') && (string)OF_TENANT_ID !== '' ? (string)OF_TENANT_ID : 'default';
        $eventId = 'evt_' . bin2hex(random_bytes(12));
        $idem = $idempotencyKey !== '' ? $idempotencyKey : $eventId;

        if ($idempotencyKey !== '' && self::isSeen($idem)) {
            return [
                'ok'        => true,
                'id'        => $eventId,
                'deduped'   => true,
                'local_ran' => 0,
                'queued'    => 0,
                'driver'    => self::driver(),
                'envelope'  => [],
            ];
        }

        $envelope = [
            'specversion'     => '1.0',
            'id'              => $eventId,
            'source'          => $source,
            'type'            => $type,
            'time'            => gmdate('Y-m-d\TH:i:s\Z'),
            'tenant_id'       => $tenant,
            'idempotency_key' => $idem,
            'data'            => $data,
        ];

        if ($idempotencyKey !== '') {
            self::markSeen($idem);
        }

        // ① 同步旁路触发同进程订阅者（异常隔离）
        $localRan = 0;
        foreach (self::$localSubscribers as $pattern => $subs) {
            if (!self::matches($pattern, $type)) continue;
            foreach ($subs as $sub) {
                try {
                    call_user_func($sub['cb'], $envelope);
                    $localRan++;
                } catch (\Throwable $e) {
                    self::logError("local:{$sub['plugin']}:{$type}", $e->getMessage());
                }
            }
        }

        // ② 为所有命中的远端 Service 订阅者写入异步队列（优先 Redis Streams，失败自动降级 File Outbox）
        $jobs = [];
        $seenPlugins = [];
        foreach (self::$remoteSubscribers as $pattern => $subs) {
            if (!self::matches($pattern, $type)) continue;
            foreach ($subs as $sub) {
                if (isset($seenPlugins[$sub['plugin']])) continue;
                $seenPlugins[$sub['plugin']] = true;
                $jobs[] = [
                    'job_id'       => 'job_' . bin2hex(random_bytes(8)),
                    'plugin'       => $sub['plugin'],
                    'url'          => $sub['url'],
                    'secret'       => $sub['secret'],
                    'envelope'     => $envelope,
                    'attempts'     => 0,
                    'next_try_at'  => time(),
                    'created_at'   => date('c'),
                    'last_error'   => '',
                ];
            }
        }

        $usedDriver = 'file_outbox';
        if ($jobs) {
            $usedDriver = self::enqueueJobsSmart($jobs);
        } else {
            $usedDriver = self::driver();
        }

        return [
            'ok'        => true,
            'id'        => $eventId,
            'deduped'   => false,
            'local_ran' => $localRan,
            'queued'    => count($jobs),
            'driver'    => $usedDriver,
            'envelope'  => $envelope,
        ];
    }

    /**
     * 消费 Outbox 与 Redis Streams 中到点的远端投递任务（由 bin/of-worker.php 或定时任务调用）。
     *
     * @param int           $limit      单轮最多处理条数
     * @param callable|null $dispatcher 可选自定义投递器（测试注入用）：fn(array $job): array{ok:bool,status?:int,error?:string}
     * @return array{processed:int,delivered:int,retried:int,dead:int,remaining:int,driver:string}
     */
    public static function drain(int $limit = 50, ?callable $dispatcher = null): array
    {
        $now = time();
        $picked = [];
        $remaining = 0;

        // ① 先消费 File Outbox（单机主路径；Redis 恢复后也会把期间降级积压的任务顺带消化干净）
        $mutate = function (array $queue) use ($now, $limit, &$picked, &$remaining): array {
            $keep = [];
            foreach ($queue as $job) {
                if (!is_array($job)) continue;
                if (count($picked) < $limit && (int)($job['next_try_at'] ?? 0) <= $now) {
                    $picked[] = $job;
                } else {
                    $keep[] = $job;
                }
            }
            $remaining = count($keep);
            return $keep;
        };

        if (function_exists('json_update')) {
            json_update(self::outboxFile(), $mutate);
        } else {
            $q = function_exists('json_read') ? json_read(self::outboxFile()) : [];
            $keep = $mutate($q);
            if (function_exists('json_write')) json_write(self::outboxFile(), $keep);
        }

        // ② 如配置了 Redis Streams 且本轮仍有配额，拉取 XREADGROUP 消息
        $redisAckIds = [];
        $activeDriver = 'file_outbox';
        $leftBudget = max(0, $limit - count($picked));
        $client = self::redisClient();
        if ($client !== null) {
            $activeDriver = 'redis_streams';
            if ($leftBudget > 0) {
                $redisPicked = self::readRedisBatch($client, $leftBudget);
                foreach ($redisPicked as $entry) {
                    $picked[] = $entry['job'];
                    $redisAckIds[$entry['job']['job_id']] = $entry['stream_id'];
                }
            }
        }

        $delivered = 0;
        $retried = 0;
        $dead = 0;
        $requeue = [];
        $deadJobs = [];
        $toAck = [];

        foreach ($picked as $job) {
            $jobId = (string)($job['job_id'] ?? '');
            if (isset($redisAckIds[$jobId])) {
                $toAck[] = $redisAckIds[$jobId];
            }
            $res = $dispatcher ? call_user_func($dispatcher, $job) : self::deliverHttp($job);
            if (!empty($res['ok'])) {
                $delivered++;
                continue;
            }
            $attempts = (int)($job['attempts'] ?? 0) + 1;
            $job['attempts'] = $attempts;
            $job['last_error'] = (string)($res['error'] ?? ('HTTP ' . ($res['status'] ?? 0)));
            if ($attempts >= self::MAX_ATTEMPTS) {
                $job['failed_at'] = date('c');
                $deadJobs[] = $job;
                $dead++;
            } else {
                $delay = self::BACKOFF_SECS[min($attempts - 1, count(self::BACKOFF_SECS) - 1)];
                $job['next_try_at'] = time() + $delay;
                $requeue[] = $job;
                $retried++;
            }
        }

        if ($client !== null && $toAck !== []) {
            try {
                $client->command('XACK', self::streamKey(), self::REDIS_GROUP, ...$toAck);
            } catch (\Throwable $e) {
                self::logError('redis:xack', $e->getMessage());
            }
        }

        // 退避重试任务带延迟时间戳，统一落 Outbox 供到点精确触发（避免 Redis Streams 立即空转重读）
        if ($requeue) {
            self::enqueueJobs($requeue);
            $remaining += count($requeue);
        }
        if ($deadJobs) {
            self::appendDlq($deadJobs);
        }

        return [
            'processed' => count($picked),
            'delivered' => $delivered,
            'retried'   => $retried,
            'dead'      => $dead,
            'remaining' => $remaining,
            'driver'    => $activeDriver,
        ];
    }

    /** 读取死信队列条目 */
    public static function deadLetters(): array
    {
        $dlq = function_exists('json_read') ? json_read(self::dlqFile()) : [];
        return array_values($dlq);
    }

    /**
     * 将死信队列中的任务重新入队（可指定单个 job_id 或批量重放）。
     *
     * @return array{ok:bool,replayed:int,remaining_dlq:int,driver:string}
     */
    public static function replayDeadLetters(?string $jobId = null, int $limit = 50): array
    {
        $picked = [];
        $remainingDlq = 0;
        $mutate = function (array $dlq) use ($jobId, $limit, &$picked, &$remainingDlq): array {
            $keep = [];
            foreach ($dlq as $job) {
                if (!is_array($job)) continue;
                $match = ($jobId === null || $jobId === '' || ($job['job_id'] ?? '') === $jobId);
                if ($match && count($picked) < $limit) {
                    $job['attempts'] = 0;
                    $job['next_try_at'] = time();
                    $job['replayed_at'] = date('c');
                    unset($job['failed_at']);
                    $picked[] = $job;
                } else {
                    $keep[] = $job;
                }
            }
            $remainingDlq = count($keep);
            return $keep;
        };

        if (function_exists('json_update')) {
            json_update(self::dlqFile(), $mutate);
        } elseif (function_exists('json_write')) {
            json_write(self::dlqFile(), $mutate(self::deadLetters()));
        }

        $usedDriver = self::driver();
        if ($picked) {
            $usedDriver = self::enqueueJobsSmart($picked);
        }

        return [
            'ok'            => true,
            'replayed'      => count($picked),
            'remaining_dlq' => $remainingDlq,
            'driver'        => $usedDriver,
        ];
    }

    /** 统计当前队列与订阅概览（后台监控卡与 /api/v1/platform/events 用） */
    public static function stats(): array
    {
        $outbox = function_exists('json_read') ? json_read(self::outboxFile()) : [];
        $dlq = function_exists('json_read') ? json_read(self::dlqFile()) : [];
        $localCnt = 0;
        foreach (self::$localSubscribers as $s) $localCnt += count($s);
        $remoteCnt = 0;
        foreach (self::$remoteSubscribers as $s) $remoteCnt += count($s);

        $redisConfigured = self::redisUrl() !== '';
        $streamLen = 0;
        $driver = 'file_outbox';
        $client = self::redisClient();
        if ($client !== null) {
            $driver = 'redis_streams';
            try {
                $len = $client->command('XLEN', self::streamKey());
                $streamLen = is_numeric($len) ? (int)$len : 0;
            } catch (\Throwable $e) {
                $driver = 'file_outbox';
            }
        }

        return [
            'driver'             => $driver,
            'redis_configured'   => $redisConfigured,
            'redis_stream_len'   => $streamLen,
            'local_subscribers'  => $localCnt,
            'remote_subscribers' => $remoteCnt,
            'outbox_pending'     => count($outbox),
            'dead_letter_count'  => count($dlq),
        ];
    }

    /** 优先投递到 Redis Streams；未配置或连接失败时无损降级为 File Outbox */
    private static function enqueueJobsSmart(array $jobs): string
    {
        $client = self::redisClient();
        if ($client !== null) {
            $stream = self::streamKey();
            $fallback = [];
            foreach ($jobs as $job) {
                $payload = json_encode($job, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                if ($payload === false) {
                    $fallback[] = $job;
                    continue;
                }
                try {
                    $client->command(
                        'XADD',
                        $stream,
                        'MAXLEN',
                        '~',
                        (string)self::REDIS_MAXLEN,
                        '*',
                        'job_id',
                        (string)($job['job_id'] ?? ''),
                        'plugin',
                        (string)($job['plugin'] ?? ''),
                        'type',
                        (string)($job['envelope']['type'] ?? ''),
                        'payload',
                        $payload
                    );
                } catch (\Throwable $e) {
                    self::logError('redis:xadd', $e->getMessage() . ' (fallback to file_outbox)');
                    $fallback[] = $job;
                }
            }
            if ($fallback === []) {
                return 'redis_streams';
            }
            self::enqueueJobs($fallback);
            return 'file_outbox';
        }

        self::enqueueJobs($jobs);
        return 'file_outbox';
    }

    /** 懒初始化并缓存 Redis 客户端（不可用返回 null，触发优雅降级） */
    private static function redisClient(): ?RedisClient
    {
        $url = self::redisUrl();
        if ($url === '') {
            return null;
        }
        if (self::$redis !== null && self::$redisUrlCache === $url) {
            return self::$redis;
        }
        try {
            $c = new RedisClient($url);
            $c->connect();
            self::$redis = $c;
            self::$redisUrlCache = $url;
            self::$groupEnsured = false;
            return $c;
        } catch (\Throwable $e) {
            self::logError('redis:connect', $e->getMessage() . ' (fallback to file_outbox)');
            self::$redis = null;
            return null;
        }
    }

    /**
     * 从 Redis Stream 消费组读取一批待投递任务。
     *
     * @return list<array{stream_id:string,job:array}>
     */
    private static function readRedisBatch(RedisClient $client, int $count): array
    {
        $stream = self::streamKey();
        if (!self::$groupEnsured) {
            try {
                $client->command('XGROUP', 'CREATE', $stream, self::REDIS_GROUP, '0', 'MKSTREAM');
            } catch (\Throwable $e) {
                if (!str_contains($e->getMessage(), 'BUSYGROUP')) {
                    self::logError('redis:xgroup', $e->getMessage());
                    return [];
                }
            }
            self::$groupEnsured = true;
        }

        $consumer = 'of-' . (gethostname() ?: 'node') . '-' . getmypid();
        try {
            $resp = $client->command(
                'XREADGROUP',
                'GROUP',
                self::REDIS_GROUP,
                $consumer,
                'COUNT',
                (string)$count,
                'STREAMS',
                $stream,
                '>'
            );
        } catch (\Throwable $e) {
            self::logError('redis:xreadgroup', $e->getMessage());
            return [];
        }

        if (!is_array($resp)) {
            return [];
        }
        $out = [];
        foreach ($resp as $streamChunk) {
            if (!is_array($streamChunk) || count($streamChunk) < 2 || !is_array($streamChunk[1])) continue;
            foreach ($streamChunk[1] as $entry) {
                if (!is_array($entry) || count($entry) < 2) continue;
                $sid = (string)$entry[0];
                $kv = $entry[1];
                if (!is_array($kv)) continue;
                $fields = [];
                for ($i = 0; $i + 1 < count($kv); $i += 2) {
                    $fields[(string)$kv[$i]] = (string)$kv[$i + 1];
                }
                $job = json_decode((string)($fields['payload'] ?? ''), true);
                if (is_array($job)) {
                    $out[] = ['stream_id' => $sid, 'job' => $job];
                }
            }
        }
        return $out;
    }

    /** @return array{ok:bool,status:int,error:string} */
    private static function deliverHttp(array $job): array
    {
        $url = (string)($job['url'] ?? '');
        if ($url === '') return ['ok' => false, 'status' => 0, 'error' => '空目标 URL'];
        $raw = json_encode($job['envelope'] ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($raw === false) return ['ok' => false, 'status' => 0, 'error' => 'JSON 序列化失败'];

        $ts = (string)time();
        $headers = [
            'Content-Type: application/cloudevents+json; charset=utf-8',
            'X-OpenFlow-Event-Id: ' . (string)($job['envelope']['id'] ?? ''),
            'X-OpenFlow-Event-Type: ' . (string)($job['envelope']['type'] ?? ''),
            'X-OpenFlow-Tenant: ' . (string)($job['envelope']['tenant_id'] ?? 'default'),
            'X-OpenFlow-Timestamp: ' . $ts,
            'X-Idempotency-Key: ' . (string)($job['envelope']['idempotency_key'] ?? ''),
        ];
        $secret = (string)($job['secret'] ?? '');
        if ($secret !== '') {
            $sig = hash_hmac('sha256', $ts . '.' . $raw, $secret);
            $headers[] = 'X-OpenFlow-Signature: sha256=' . $sig;
        }

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $raw,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 2,
            CURLOPT_TIMEOUT        => 5,
        ]);
        $resp = curl_exec($ch);
        $err = curl_error($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        unset($ch);

        if ($resp === false) return ['ok' => false, 'status' => 0, 'error' => $err ?: '网络错误'];
        return ['ok' => $code >= 200 && $code < 300, 'status' => $code, 'error' => $code >= 200 && $code < 300 ? '' : "HTTP {$code}"];
    }

    private static function enqueueJobs(array $jobs): void
    {
        $cb = function (array $cur) use ($jobs): array {
            $merged = array_merge($cur, $jobs);
            return array_slice($merged, -self::MAX_OUTBOX);
        };
        if (function_exists('json_update')) json_update(self::outboxFile(), $cb);
        elseif (function_exists('json_write')) json_write(self::outboxFile(), $cb(json_read(self::outboxFile())));
    }

    private static function appendDlq(array $deadJobs): void
    {
        $cb = function (array $cur) use ($deadJobs): array {
            $merged = array_merge($cur, $deadJobs);
            return array_slice($merged, -self::MAX_DLQ);
        };
        if (function_exists('json_update')) json_update(self::dlqFile(), $cb);
        elseif (function_exists('json_write')) json_write(self::dlqFile(), $cb(json_read(self::dlqFile())));
    }

    private static function isSeen(string $idem): bool
    {
        $seen = function_exists('json_read') ? json_read(self::seenFile()) : [];
        return isset($seen[$idem]);
    }

    private static function markSeen(string $idem): void
    {
        $cb = function (array $cur) use ($idem): array {
            $cur[$idem] = time();
            if (count($cur) > self::MAX_SEEN) {
                asort($cur);
                $cur = array_slice($cur, -self::MAX_SEEN, null, true);
            }
            return $cur;
        };
        if (function_exists('json_update')) json_update(self::seenFile(), $cb);
        elseif (function_exists('json_write')) json_write(self::seenFile(), $cb(json_read(self::seenFile())));
    }

    private static function logError(string $ctx, string $msg): void
    {
        try {
            $dir = self::dir();
            if (!is_dir($dir)) @mkdir($dir, 0755, true);
            @file_put_contents($dir . '/errors.log', date('c') . " [{$ctx}] {$msg}\n", FILE_APPEND | LOCK_EX);
        } catch (\Throwable $ignore) {}
    }
}
