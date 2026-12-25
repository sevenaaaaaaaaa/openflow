<?php
declare(strict_types=1);
/**
 * UserLoopTouch —— 多短信商驱动适配器 + HubSpot Lifecycle 回写（P1-G4）
 *
 * 补齐独立 UserLoop 仓 touch/sms_providers.py 与 HubSpot lifecycle 回写：
 *   1. 短信商适配器：aliyun / tencent / twilio / webhook（未配密钥安全返回 not_configured，绝不假装发送）
 *   2. HubSpot Contacts v3 Lifecycle 回写：将 UserLoop 8 阶段映射为标准 HubSpot lifecyclestage
 *   3. 统一频控门禁 + 留痕审计日志（DATA_DIR/userloop/touch-log.json）
 */

if (!function_exists('ul_sms_providers')) {

    function ul_touch_log_file(): string {
        return DATA_DIR . '/userloop/touch-log.json';
    }

    function ul_touch_log_append(array $entry): void {
        $entry['at'] = $entry['at'] ?? gmdate('Y-m-d\TH:i:s\Z');
        if (function_exists('json_update')) {
            json_update(ul_touch_log_file(), function (array $list) use ($entry): array {
                array_unshift($list, $entry);
                return array_slice($list, 0, 300);
            });
        }
    }

    /** @return array<string,array{label:string,required_keys:list<string>}> */
    function ul_sms_providers(): array {
        return [
            'aliyun'  => ['label' => '阿里云短信 (Dysmsapi)',    'required_keys' => ['access_key_id', 'access_key_secret', 'sign_name']],
            'tencent' => ['label' => '腾讯云短信 (TC3-SMS)',     'required_keys' => ['secret_id', 'secret_key', 'sdk_app_id', 'sign_name']],
            'twilio'  => ['label' => 'Twilio Programmable SMS',  'required_keys' => ['account_sid', 'auth_token', 'from']],
            'webhook' => ['label' => '自定义短信 Webhook 网关',  'required_keys' => ['endpoint']],
        ];
    }

    /**
     * 通过指定短信商驱动发送短信（支持注入 $transport 做无外网单测）
     *
     * @param array<string,mixed> $params 模板变量
     * @param array<string,mixed> $cfg    渠道凭据配置
     * @param callable|null $transport    fn(string $method, string $url, array $headers, string $body): array{ok:bool,status:int,body:string,error?:string}
     * @return array<string,mixed>
     */
    function ul_sms_send(string $provider, string $phone, string $template, array $params = [], array $cfg = [], ?callable $transport = null): array {
        $provider = strtolower(trim($provider));
        $providers = ul_sms_providers();
        if (!isset($providers[$provider])) {
            return ['ok' => false, 'error' => 'unsupported_sms_provider', 'provider' => $provider];
        }
        $phone = preg_replace('/[^\d+]/', '', trim($phone));
        if (strlen($phone) < 7) {
            return ['ok' => false, 'error' => 'invalid_phone'];
        }

        // 检查必填凭据，未配置安全返回 not_configured
        foreach ($providers[$provider]['required_keys'] as $rk) {
            if (trim((string)($cfg[$rk] ?? '')) === '') {
                return ['ok' => false, 'error' => 'not_configured', 'missing' => $rk, 'provider' => $provider];
            }
        }

        // 跨渠道频控门禁
        if (empty($cfg['skip_frequency_cap']) && is_file(__DIR__ . '/FrequencyCap.php')) {
            require_once __DIR__ . '/FrequencyCap.php';
            if (function_exists('freq_can_send')) {
                $fc = freq_can_send($phone, 'sms');
                if (empty($fc['allowed'])) {
                    return ['ok' => false, 'error' => 'blocked_by_frequency', 'provider' => $provider];
                }
            }
        }

        $method = 'POST';
        $url = '';
        $headers = ['Content-Type: application/json'];
        $body = '';

        if ($provider === 'twilio') {
            $sid = (string)$cfg['account_sid'];
            $tok = (string)$cfg['auth_token'];
            $url = "https://api.twilio.com/2010-04-01/Accounts/{$sid}/Messages.json";
            $headers = ['Authorization: Basic ' . base64_encode("{$sid}:{$tok}"), 'Content-Type: application/x-www-form-urlencoded'];
            $text = (string)($params['text'] ?? $template);
            $body = http_build_query(['To' => $phone, 'From' => (string)$cfg['from'], 'Body' => $text]);
        } elseif ($provider === 'aliyun') {
            $url = 'https://dysmsapi.aliyuncs.com/';
            $q = [
                'Action'           => 'SendSms',
                'Version'          => '2017-05-25',
                'Format'           => 'JSON',
                'AccessKeyId'      => (string)$cfg['access_key_id'],
                'SignatureMethod'  => 'HMAC-SHA1',
                'SignatureVersion' => '1.0',
                'SignatureNonce'   => bin2hex(random_bytes(8)),
                'Timestamp'        => gmdate('Y-m-d\TH:i:s\Z'),
                'PhoneNumbers'     => $phone,
                'SignName'         => (string)$cfg['sign_name'],
                'TemplateCode'     => $template,
                'TemplateParam'    => json_encode($params, JSON_UNESCAPED_UNICODE),
            ];
            ksort($q);
            $canon = implode('&', array_map(fn($k, $v) => rawurlencode((string)$k) . '=' . rawurlencode((string)$v), array_keys($q), array_values($q)));
            $sig = base64_encode(hash_hmac('sha1', 'POST&%2F&' . rawurlencode($canon), (string)$cfg['access_key_secret'] . '&', true));
            $q['Signature'] = $sig;
            $headers = ['Content-Type: application/x-www-form-urlencoded'];
            $body = http_build_query($q);
        } elseif ($provider === 'tencent') {
            $url = 'https://sms.tencentcloudapi.com/';
            $ts = time();
            $payload = (string)json_encode([
                'PhoneNumberSet'   => [$phone],
                'SmsSdkAppId'      => (string)$cfg['sdk_app_id'],
                'SignName'         => (string)$cfg['sign_name'],
                'TemplateId'       => $template,
                'TemplateParamSet' => array_values(array_map('strval', $params)),
            ], JSON_UNESCAPED_UNICODE);
            $date = gmdate('Y-m-d', $ts);
            $canonReq = "POST\n/\n\ncontent-type:application/json\nhost:sms.tencentcloudapi.com\n\ncontent-type;host\n" . hash('sha256', $payload);
            $credScope = "{$date}/sms/tc3_request";
            $strToSign = "TC3-HMAC-SHA256\n{$ts}\n{$credScope}\n" . hash('sha256', $canonReq);
            $kDate = hash_hmac('sha256', $date, 'TC3' . (string)$cfg['secret_key'], true);
            $kSvc  = hash_hmac('sha256', 'sms', $kDate, true);
            $kSign = hash_hmac('sha256', 'tc3_request', $kSvc, true);
            $sig   = hash_hmac('sha256', $strToSign, $kSign);
            $headers = [
                'Content-Type: application/json',
                'Host: sms.tencentcloudapi.com',
                'X-TC-Action: SendSms',
                'X-TC-Version: 2021-01-11',
                'X-TC-Timestamp: ' . $ts,
                "Authorization: TC3-HMAC-SHA256 Credential={$cfg['secret_id']}/{$credScope}, SignedHeaders=content-type;host, Signature={$sig}",
            ];
            $body = $payload;
        } else {
            // webhook
            $url = (string)$cfg['endpoint'];
            $body = (string)json_encode(['phone' => $phone, 'template' => $template, 'params' => $params], JSON_UNESCAPED_UNICODE);
            if (!empty($cfg['secret'])) {
                $headers[] = 'X-OpenFlow-Signature: ' . hash_hmac('sha256', $body, (string)$cfg['secret']);
            }
        }

        $resp = $transport !== null
            ? (array)$transport($method, $url, $headers, $body)
            : ul_touch_http($method, $url, $headers, $body);

        $ok = !empty($resp['ok']);
        ul_touch_log_append([
            'channel'  => 'sms:' . $provider,
            'target'   => substr($phone, 0, 3) . '****' . substr($phone, -4),
            'template' => $template,
            'ok'       => $ok,
            'status'   => (int)($resp['status'] ?? 0),
        ]);
        return ['ok' => $ok, 'provider' => $provider, 'status' => (int)($resp['status'] ?? 0), 'error' => (string)($resp['error'] ?? '')];
    }

    /** UserLoop 8 阶段 → HubSpot 标准 lifecyclestage 映射 */
    function ul_hubspot_stage_map(string $ulStage): string {
        return [
            'anonymous'  => 'subscriber',
            'aware'      => 'subscriber',
            'engaged'    => 'lead',
            'evaluating' => 'marketingqualifiedlead',
            'activated'  => 'salesqualifiedlead',
            'paying'     => 'customer',
            'expanding'  => 'evangelist',
            'at_risk'    => 'customer',
        ][strtolower(trim($ulStage))] ?? 'lead';
    }

    /**
     * 将 UserLoop 旅程阶段回写至 HubSpot Contacts v3 lifecyclestage
     *
     * @param array<string,mixed> $extraProps
     * @param array<string,mixed> $cfg hubspot_token(string), base_url(string)
     * @return array<string,mixed>
     */
    function ul_hubspot_sync_lifecycle(string $email, string $ulStage, array $extraProps = [], array $cfg = [], ?callable $transport = null): array {
        $email = strtolower(trim($email));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return ['ok' => false, 'error' => 'invalid_email'];
        }
        $token = trim((string)($cfg['hubspot_token'] ?? ''));
        if ($token === '') {
            return ['ok' => false, 'error' => 'not_configured', 'missing' => 'hubspot_token'];
        }
        $hsStage = ul_hubspot_stage_map($ulStage);
        $base = rtrim((string)($cfg['base_url'] ?? 'https://api.hubapi.com'), '/');
        $url = $base . '/crm/v3/objects/contacts/' . rawurlencode($email) . '?idProperty=email';
        $payload = (string)json_encode([
            'properties' => array_merge($extraProps, [
                'lifecyclestage'   => $hsStage,
                'openflow_stage'   => $ulStage,
            ]),
        ], JSON_UNESCAPED_UNICODE);
        $headers = [
            'Authorization: Bearer ' . $token,
            'Content-Type: application/json',
        ];
        $resp = $transport !== null
            ? (array)$transport('PATCH', $url, $headers, $payload)
            : ul_touch_http('PATCH', $url, $headers, $payload);

        $ok = !empty($resp['ok']);
        ul_touch_log_append([
            'channel'        => 'hubspot:lifecycle',
            'target'         => $email,
            'ul_stage'       => $ulStage,
            'lifecyclestage' => $hsStage,
            'ok'             => $ok,
            'status'         => (int)($resp['status'] ?? 0),
        ]);
        return ['ok' => $ok, 'email' => $email, 'lifecyclestage' => $hsStage, 'status' => (int)($resp['status'] ?? 0), 'error' => (string)($resp['error'] ?? '')];
    }

    function ul_touch_http(string $method, string $url, array $headers, string $body): array {
        if (!function_exists('curl_init')) {
            return ['ok' => false, 'status' => 0, 'body' => '', 'error' => 'curl_unavailable'];
        }
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_POSTFIELDS     => $body,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 8,
            CURLOPT_CONNECTTIMEOUT => 4,
        ]);
        $out = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        return ['ok' => $out !== false && $code >= 200 && $code < 300, 'status' => $code, 'body' => (string)$out, 'error' => $err];
    }
}
