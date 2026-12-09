<?php
declare(strict_types=1);
/**
 * ApiEnvelope — Platform v3 `/api/v1/*` 统一标准信封（解 B6 公开 API 契约）
 *
 * 所有对外承诺的 `/api/v1/*` 端点统一输出：
 * {
 *   "ok": true|false,
 *   "data": <payload|null>,
 *   "error": null | { "code": "...", "message": "...", "details": ... },
 *   "meta": {
 *     "api_version": "1.0",
 *     "request_id": "req_...",
 *     "timestamp": "2026-12-09T00:00:00Z"
 *   }
 * }
 *
 * 契约演化规则：
 *  - v1 仅做向后兼容的增字段（Additive-only）；
 *  - 破坏性变更一律升级到 `/api/v2/*`，并通过 `Deprecation` + `Sunset` 响应头给出至少 12 个月过渡期。
 */

class ApiEnvelope
{
    public const API_VERSION = '1.0';

    public static function requestId(): string
    {
        $hdr = (string)($_SERVER['HTTP_X_REQUEST_ID'] ?? '');
        $hdr = preg_replace('/[^a-zA-Z0-9._-]/', '', $hdr) ?? '';
        if ($hdr !== '' && strlen($hdr) <= 64) {
            return $hdr;
        }
        return 'req_' . bin2hex(random_bytes(8));
    }

    /**
     * 构造成功信封（纯函数，便于单测）。
     *
     * @param array<string,mixed> $extraMeta
     * @return array{ok:bool,data:mixed,error:null,meta:array<string,mixed>}
     */
    public static function ok(mixed $data, array $extraMeta = []): array
    {
        return [
            'ok'    => true,
            'data'  => $data,
            'error' => null,
            'meta'  => array_merge([
                'api_version' => self::API_VERSION,
                'request_id'  => self::requestId(),
                'timestamp'   => gmdate('Y-m-d\TH:i:s\Z'),
            ], $extraMeta),
        ];
    }

    /**
     * 构造错误信封（纯函数，便于单测）。
     *
     * @param array<string,mixed> $extraMeta
     * @return array{ok:bool,data:null,error:array<string,mixed>,meta:array<string,mixed>}
     */
    public static function error(string $code, string $message, mixed $details = null, array $extraMeta = []): array
    {
        $err = [
            'code'    => $code,
            'message' => $message,
        ];
        if ($details !== null) {
            $err['details'] = $details;
        }
        return [
            'ok'    => false,
            'data'  => null,
            'error' => $err,
            'meta'  => array_merge([
                'api_version' => self::API_VERSION,
                'request_id'  => self::requestId(),
                'timestamp'   => gmdate('Y-m-d\TH:i:s\Z'),
            ], $extraMeta),
        ];
    }

    /**
     * 输出标准 JSON 信封并设置契约响应头。
     *
     * @param array<string,mixed> $envelope
     */
    public static function emit(array $envelope, int $status = 200, ?string $sunsetDate = null): void
    {
        if (!headers_sent()) {
            http_response_code($status);
            header('Content-Type: application/json; charset=utf-8');
            header('X-OpenFlow-API-Version: ' . self::API_VERSION);
            $rid = (string)($envelope['meta']['request_id'] ?? '');
            if ($rid !== '') {
                header('X-Request-Id: ' . $rid);
            }
            if ($sunsetDate !== null && $sunsetDate !== '') {
                header('Deprecation: true');
                header('Sunset: ' . $sunsetDate);
            }
        }
        echo json_encode($envelope, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** @param array<string,mixed> $extraMeta */
    public static function sendOk(mixed $data, int $status = 200, array $extraMeta = []): void
    {
        self::emit(self::ok($data, $extraMeta), $status);
    }

    /** @param array<string,mixed> $extraMeta */
    public static function sendError(string $code, string $message, int $status = 400, mixed $details = null, array $extraMeta = []): void
    {
        self::emit(self::error($code, $message, $details, $extraMeta), $status);
    }
}
