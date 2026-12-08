<?php
declare(strict_types=1);
/**
 * OpenFlow EventBus (Platform v3 · CloudEvents 1.0)
 *
 * 解耦核心与跨语言插件（php-inproc / service / client）的标准化异步事件总线：
 *  - 统一 CloudEvents 1.0 信封：{specversion, id, source, type, time, tenant_id, idempotency_key, data}
 *  - 幂等防重放：同一 idempotency_key 不重复入队/派发
 *  - 同进程订阅者（php-inproc）：同步旁路触发（异常隔离，永不拖垮主流程）
 *  - 跨进程订阅者（service webhook）：落持久化 Outbox（flock 串行 + 原子写），由 bin/of-worker.php 异步投递，
 *    失败按 5s → 30s → 300s 指数退避重试，超限入死信队列（dead-letter.json）供后台排障重放
 */

class EventBus
{
    /** @var array<string, list<array{plugin:string,pattern:string,cb:callable}>> */
    private static array $localSubscribers = [];

    /** @var array<string, list<array{plugin:string,pattern:string,url:string,secret:string}>> */
    private static array $remoteSubscribers = [];

    private const MAX_ATTEMPTS = 3;
    private const BACKOFF_SECS = [5, 30, 300];
    private const MAX_OUTBOX = 1000;
    private const MAX_DLQ = 500;
    private const MAX_SEEN = 2000;

    private static function dir(): string
    {
        return (defined('DATA_DIR') ? DATA_DIR : (__DIR__ . '/../data')) . '/event-bus';
    }

    public static function outboxFile(): string { return self::dir() . '/outbox.json'; }
    public static function dlqFile(): string { return self::dir() . '/dead-letter.json'; }
    public static function seenFile(): string { return self::dir() . '/seen.json'; }

    /** 测试重置内存订阅者 */
    public static function reset(): void
    {
        self::$localSubscribers = [];
        self::$remoteSubscribers = [];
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
        // 去重：同一插件同一模式只保留最新端点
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
            $prefix = substr($pattern, 0, -1); // 保留末尾点号，如 "commerce."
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
     * @return array{ok:bool,id:string,deduped:bool,local_ran:int,queued:int,envelope:array}
     */
    public static function publish(string $type, array $data = [], string $source = 'openflow', string $idempotencyKey = ''): array
    {
        $tenant = defined('OF_TENANT_ID') && (string)OF_TENANT_ID !== '' ? (string)OF_TENANT_ID : 'default';
        $eventId = 'evt_' . bin2hex(random_bytes(12));
        $idem = $idempotencyKey !== '' ? $idempotencyKey : $eventId;

        // 幂等去重：显式传入 idempotencyKey 且已处理过时直接短路返回
        if ($idempotencyKey !== '' && self::isSeen($idem)) {
            return ['ok' => true, 'id' => $eventId, 'deduped' => true, 'local_ran' => 0, 'queued' => 0, 'envelope' => []];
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

        // ② 为所有命中的远端 Service 订阅者写入持久化 Outbox（异步 Worker 投递）
        $jobs = [];
        $seenPlugins = [];
        foreach (self::$remoteSubscribers as $pattern => $subs) {
            if (!self::matches($pattern, $type)) continue;
            foreach ($subs as $sub) {
                if (isset($seenPlugins[$sub['plugin']])) continue; // 同一事件对同一插件只投一次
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

        if ($jobs) {
            self::enqueueJobs($jobs);
        }

        return [
            'ok'        => true,
            'id'        => $eventId,
            'deduped'   => false,
            'local_ran' => $localRan,
            'queued'    => count($jobs),
            'envelope'  => $envelope,
        ];
    }

    /**
     * 消费 Outbox 中到点的远端投递任务（由 bin/of-worker.php 或定时任务调用）。
     *
     * @param int           $limit      单轮最多处理条数
     * @param callable|null $dispatcher 可选自定义投递器（测试注入用）：fn(array $job): array{ok:bool,status?:int,error?:string}
     * @return array{processed:int,delivered:int,retried:int,dead:int,remaining:int}
     */
    public static function drain(int $limit = 50, ?callable $dispatcher = null): array
    {
        $now = time();
        $picked = [];
        $remaining = 0;

        // 原子取出到点任务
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

        $delivered = 0;
        $retried = 0;
        $dead = 0;
        $requeue = [];
        $deadJobs = [];

        foreach ($picked as $job) {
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
        ];
    }

    /** 统计当前队列与订阅概览（后台监控卡用） */
    public static function stats(): array
    {
        $outbox = function_exists('json_read') ? json_read(self::outboxFile()) : [];
        $dlq = function_exists('json_read') ? json_read(self::dlqFile()) : [];
        $localCnt = 0;
        foreach (self::$localSubscribers as $s) $localCnt += count($s);
        $remoteCnt = 0;
        foreach (self::$remoteSubscribers as $s) $remoteCnt += count($s);
        return [
            'local_subscribers'  => $localCnt,
            'remote_subscribers' => $remoteCnt,
            'outbox_pending'     => count($outbox),
            'dead_letter_count'  => count($dlq),
        ];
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
        curl_close($ch);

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
