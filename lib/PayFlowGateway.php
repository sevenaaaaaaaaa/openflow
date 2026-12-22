<?php
declare(strict_types=1);

// 只向固定网关提交。网络异常、非签名响应都表示结果未知，不能据此发货或撤权。
function pf_gateway_http(string $url, ?string $body, array $headers): array {
    $transport = class_exists('PluginSystem') ? PluginSystem::apply_filters('payflow_http_transport', null) : null;
    if (is_callable($transport)) return $transport($url, $body, $headers);
    $response = [];
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 3, CURLOPT_TIMEOUT => 8,
        CURLOPT_HTTPHEADER => $headers, CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$response): int {
            if (str_contains($line, ':')) {
                [$name, $value] = explode(':', $line, 2);
                $response[strtolower($name)] = trim($value);
            }
            return strlen($line);
        }]);
    if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
    $raw = curl_exec($ch);
    return [is_string($raw) ? $raw : '', $response];
}

function pf_alipay_request(string $method, array $biz, array $cfg, bool $notify = false): array {
    $url = !empty($cfg['sandbox']) ? 'https://openapi-sandbox.dl.alipaydev.com/gateway.do' : 'https://openapi.alipay.com/gateway.do';
    $params = ['app_id' => $cfg['app_id'], 'method' => $method, 'format' => 'JSON', 'charset' => 'utf-8',
        'sign_type' => 'RSA2', 'timestamp' => gmdate('Y-m-d H:i:s', time() + 28800), 'version' => '1.0',
        'biz_content' => json_encode($biz, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)];
    if ($notify) $params['notify_url'] = $cfg['notify_url'];
    // 网关请求含 sign_type，只有异步通知验签时排除它。
    $params['sign'] = pf_alipay_sign($params, $cfg['private_key'], true);
    return [$url, http_build_query($params, '', '&', PHP_QUERY_RFC3986)];
}

function pf_alipay_call(string $method, array $biz, array $cfg): array {
    [$url, $body] = pf_alipay_request($method, $biz, $cfg, $method === 'alipay.trade.precreate');
    [$raw] = pf_gateway_http($url, $body, ['Content-Type: application/x-www-form-urlencoded;charset=utf-8']);
    $name = str_replace('.', '_', $method) . '_response';
    // 必须验证原始字节，重新编码会改变斜线、Unicode 以及数字格式。
    if (!preg_match('/^\s*\{\s*"' . $name . '"\s*:\s*(\{.*\})\s*,\s*"sign"\s*:\s*"([A-Za-z0-9+\/=]+)"\s*\}\s*$/sD', $raw, $parts)) return [];
    $signature = base64_decode($parts[2], true);
    if (!$signature || openssl_verify($parts[1], $signature, pf_normalize_pem($cfg['alipay_public_key'], 'PUBLIC'), OPENSSL_ALGO_SHA256) !== 1) return [];
    return json_decode($parts[1], true) ?: [];
}

function pf_wechat_call(string $path, ?array $payload, array $cfg): array {
    $body = $payload === null ? null : json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    $auth = pf_wechat_authorization($body === null ? 'GET' : 'POST', $path, $body ?? '', $cfg['mch_id'], $cfg['serial_no'], $cfg['private_key']);
    [$raw, $headers] = pf_gateway_http('https://api.mch.weixin.qq.com' . $path, $body,
        ['Content-Type: application/json', 'Accept: application/json', 'User-Agent: OpenFlow-PayFlow/3.0', 'Authorization: ' . $auth]);
    $ts = $headers['wechatpay-timestamp'] ?? '';
    if (abs(time() - (int)$ts) > 300 || !pf_wechat_verify_notify($ts, $headers['wechatpay-nonce'] ?? '', $raw,
        $headers['wechatpay-signature'] ?? '', $cfg['platform_cert'])) return [];
    return json_decode($raw, true) ?: [];
}

function pf_online_channels(): array {
    $channels = pf_channels_config();
    $ready = [];
    foreach (['alipay_rsa2' => ['alipay_public_key'], 'wechat_v3' => ['mch_id', 'serial_no', 'api_v3_key', 'platform_cert']] as $name => $fields) {
        $cfg = $channels[$name];
        if (!$cfg['enabled'] || !str_starts_with($cfg['notify_url'], 'https://')) continue;
        foreach (['app_id', 'private_key', ...$fields] as $field) {
            if (trim($cfg[$field]) === '') continue 2;
        }
        if ($name === 'wechat_v3' && strlen($cfg['api_v3_key']) !== 32) continue;
        $public = $name === 'wechat_v3' ? $cfg['platform_cert'] : $cfg['alipay_public_key'];
        if (!openssl_pkey_get_private(pf_normalize_pem($cfg['private_key'], 'PRIVATE'))
            || !openssl_pkey_get_public(pf_normalize_pem($public, 'PUBLIC'))) continue;
        $ready[$name] = $cfg;
    }
    return $ready;
}
