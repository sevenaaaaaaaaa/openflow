<?php
declare(strict_types=1);
/**
 * RedisClient — 零扩展纯 PHP RESP2 客户端（Platform v3 可选加速层）
 *
 * 仅在配置 OF_REDIS_URL 时启用（如 redis://:pass@redis:6379/0），
 * 无需安装 ext-redis 或 predis；连接失败时快速超时并抛异常，由上层（如 EventBus）静默退化到本机 Outbox。
 * 同时提供 setMockTransport() 供单测在无 Redis 环境下验证完整 Streams 协议流转。
 */

class RedisClient
{
    /** @var callable|null fn(array<int,string> $args): mixed */
    private static $mockTransport = null;

    /** @var resource|null */
    private $socket = null;
    private string $host;
    private int $port;
    private string $password;
    private int $db;
    private bool $tls;
    private float $timeout;

    public function __construct(string $url, float $timeout = 1.5)
    {
        $parsed = parse_url($url);
        if (!is_array($parsed) || empty($parsed['host'])) {
            throw new \InvalidArgumentException('无效的 Redis URL：' . $url);
        }
        $scheme = strtolower((string)($parsed['scheme'] ?? 'redis'));
        $this->tls = ($scheme === 'rediss');
        $this->host = (string)$parsed['host'];
        $this->port = (int)($parsed['port'] ?? 6379);
        $this->password = isset($parsed['pass']) ? urldecode((string)$parsed['pass']) : '';
        $path = trim((string)($parsed['path'] ?? ''), '/');
        $this->db = ($path !== '' && ctype_digit($path)) ? (int)$path : 0;
        $this->timeout = max(0.2, min(10.0, $timeout));
    }

    /** 仅供自动化测试注入内存 Redis Streams 模拟器 */
    public static function setMockTransport(?callable $transport): void
    {
        self::$mockTransport = $transport;
    }

    public static function hasMockTransport(): bool
    {
        return self::$mockTransport !== null;
    }

    public function connect(): void
    {
        if (self::$mockTransport !== null) {
            return;
        }
        if (is_resource($this->socket)) {
            return;
        }
        $proto = $this->tls ? 'tls' : 'tcp';
        $errno = 0;
        $errstr = '';
        $sock = @stream_socket_client(
            "{$proto}://{$this->host}:{$this->port}",
            $errno,
            $errstr,
            $this->timeout,
            STREAM_CLIENT_CONNECT
        );
        if (!is_resource($sock)) {
            throw new \RuntimeException("Redis 连接失败（{$this->host}:{$this->port}）：{$errstr} ({$errno})");
        }
        $sec = (int)floor($this->timeout);
        $usec = (int)round(($this->timeout - $sec) * 1_000_000);
        stream_set_timeout($sock, $sec, $usec);
        $this->socket = $sock;

        if ($this->password !== '') {
            $this->command('AUTH', $this->password);
        }
        if ($this->db > 0) {
            $this->command('SELECT', (string)$this->db);
        }
    }

    public function close(): void
    {
        if (is_resource($this->socket)) {
            @fclose($this->socket);
        }
        $this->socket = null;
    }

    public function __destruct()
    {
        $this->close();
    }

    /**
     * 发送一条 RESP2 命令并解析返回值。
     *
     * @param string ...$args
     * @return mixed
     */
    public function command(string ...$args): mixed
    {
        if (self::$mockTransport !== null) {
            return call_user_func(self::$mockTransport, $args);
        }
        $this->connect();
        $payload = self::encodeResp($args);
        $written = @fwrite($this->socket, $payload);
        if ($written === false || $written < strlen($payload)) {
            $this->close();
            throw new \RuntimeException('Redis 写入失败');
        }
        return $this->readResp();
    }

    /**
     * 将命令参数编码为 RESP2 数组字节流。
     *
     * @param list<string> $args
     */
    public static function encodeResp(array $args): string
    {
        $out = '*' . count($args) . "\r\n";
        foreach ($args as $arg) {
            $out .= '$' . strlen($arg) . "\r\n" . $arg . "\r\n";
        }
        return $out;
    }

    /** 从 Socket 流式解析一个 RESP2 响应值 */
    private function readResp(): mixed
    {
        $line = $this->readLine();
        if ($line === '') {
            throw new \RuntimeException('Redis 返回空响应');
        }
        $prefix = $line[0];
        $rest = substr($line, 1);

        if ($prefix === '+') {
            return $rest;
        }
        if ($prefix === '-') {
            throw new \RuntimeException('Redis ERROR: ' . $rest);
        }
        if ($prefix === ':') {
            return (int)$rest;
        }
        if ($prefix === '$') {
            $len = (int)$rest;
            if ($len < 0) {
                return null;
            }
            $data = $this->readBytes($len + 2);
            return substr($data, 0, $len);
        }
        if ($prefix === '*') {
            $count = (int)$rest;
            if ($count < 0) {
                return null;
            }
            $items = [];
            for ($i = 0; $i < $count; $i++) {
                $items[] = $this->readResp();
            }
            return $items;
        }
        throw new \RuntimeException('未知 RESP2 前缀：' . $prefix);
    }

    private function readLine(): string
    {
        if (!is_resource($this->socket)) {
            throw new \RuntimeException('Redis 连接已断开');
        }
        $line = @fgets($this->socket);
        if ($line === false) {
            $meta = stream_get_meta_data($this->socket);
            $this->close();
            if (!empty($meta['timed_out'])) {
                throw new \RuntimeException('Redis 读取超时');
            }
            throw new \RuntimeException('Redis 连接意外关闭');
        }
        return rtrim($line, "\r\n");
    }

    private function readBytes(int $len): string
    {
        if (!is_resource($this->socket)) {
            throw new \RuntimeException('Redis 连接已断开');
        }
        $buf = '';
        while (strlen($buf) < $len) {
            $chunk = @fread($this->socket, $len - strlen($buf));
            if ($chunk === false || $chunk === '') {
                $this->close();
                throw new \RuntimeException('Redis 块读取不完整');
            }
            $buf .= $chunk;
        }
        return $buf;
    }
}
