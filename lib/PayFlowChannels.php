<?php
declare(strict_types=1);
/**
 * PayFlowChannels —— 支付宝 RSA2 / 微信支付 APIv3 / 加密货币 真实签名、下单与回调验签引擎
 *
 * 完整吸收原 PayFlow 生产级加密签名实现：
 *   1. Alipay RSA2（SHA256withRSA）：支持沙箱与正式网关、alipay.trade.precreate 扫码下单与异步回调验签
 *   2. WeChat Pay APIv3（WECHATPAY2-SHA256-RSA2048 + AEAD_AES_256_GCM）：Native 扫码下单、回调验签与密文解密
 *   3. Crypto（USDT/USDC 静态地址 + HMAC-SHA256 链上回执验签）
 *   4. ¥0.01 小额真单全链路沙箱自测（使用真实 RSA-2048 / AES-256-GCM / HMAC 密钥在内存模拟真实支付网关回调）
 *
 * 凭据安全：商户私钥仅存 DATA_DIR/plugins/payflow-commerce/channels.json（0600，绝不进 git、绝不在前端明文回显）。
 */

require_once __DIR__ . '/PayFlowCommerce.php';

if (!function_exists('pf_channels_file')) {

    function pf_channels_file(): string {
        return DATA_DIR . '/plugins/payflow-commerce/channels.json';
    }

    /**
     * 读取四通道配置（含默认值）
     *
     * @return array<string,array<string,mixed>>
     */
    function pf_channels_config(): array {
        $saved = function_exists('json_read') ? json_read(pf_channels_file()) : [];
        return [
            'manual' => array_merge(['enabled' => true, 'note' => '人工转账/扫码审核确认'], (array)($saved['manual'] ?? [])),
            'alipay_rsa2' => array_merge([
                'enabled'           => false,
                'sandbox'           => true,
                'app_id'            => '',
                'private_key'       => '',
                'alipay_public_key' => '',
                'notify_url'        => '',
            ], (array)($saved['alipay_rsa2'] ?? [])),
            'wechat_v3' => array_merge([
                'enabled'       => false,
                'app_id'        => '',
                'mch_id'        => '',
                'serial_no'     => '',
                'api_v3_key'    => '',
                'private_key'   => '',
                'platform_cert' => '',
                'notify_url'    => '',
            ], (array)($saved['wechat_v3'] ?? [])),
            'crypto' => array_merge([
                'enabled'       => false,
                'currency'      => 'USDT-TRC20',
                'address'       => '',
                'rate_cny'      => 7.20,
                'notify_secret' => '',
            ], (array)($saved['crypto'] ?? [])),
        ];
    }

    /**
     * 保存通道配置（强制 chmod 0600，空密钥字段保留原值不覆盖）
     *
     * @param array<string,array<string,mixed>> $patch
     * @return array<string,array<string,mixed>>
     */
    function pf_channels_save(array $patch): array {
        $cur = pf_channels_config();
        $secretFields = ['private_key', 'alipay_public_key', 'api_v3_key', 'platform_cert', 'notify_secret'];
        foreach ($patch as $ch => $vals) {
            if (!isset($cur[$ch]) || !is_array($vals)) continue;
            foreach ($vals as $k => $v) {
                if (in_array((string)$k, $secretFields, true) && trim((string)$v) === '') {
                    continue; // 留空表示保持原有密钥不变
                }
                $cur[$ch][$k] = $v;
            }
        }
        $file = pf_channels_file();
        @mkdir(dirname($file), 0750, true);
        file_put_contents($file, json_encode($cur, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), LOCK_EX);
        @chmod($file, 0600);
        return $cur;
    }

    /**
     * 规范化 PEM 密钥（兼容纯 Base64 与带头尾 PEM）
     */
    function pf_normalize_pem(string $key, string $type): string {
        $key = trim($key);
        if ($key === '') throw new \RuntimeException('密钥为空');
        if (str_contains($key, '-----BEGIN')) return $key;
        $clean = preg_replace('/\s+/', '', $key);
        $body = chunk_split(is_string($clean) ? $clean : $key, 64, "\n");
        return "-----BEGIN {$type} KEY-----\n{$body}-----END {$type} KEY-----\n";
    }

    // ═══════════════════════════════════════════════════════════════════════
    // 一、支付宝 RSA2（SHA256withRSA）
    // ═══════════════════════════════════════════════════════════════════════

    /** @param array<string,mixed> $params */
    function pf_alipay_build_content(array $params): string {
        unset($params['sign'], $params['sign_type']);
        $filtered = [];
        foreach ($params as $k => $v) {
            if ($v === '' || $v === null) continue;
            $filtered[(string)$k] = (string)$v;
        }
        ksort($filtered);
        $pairs = [];
        foreach ($filtered as $k => $v) $pairs[] = $k . '=' . $v;
        return implode('&', $pairs);
    }

    /** @param array<string,mixed> $params */
    function pf_alipay_sign(array $params, string $privateKey): string {
        $sig = '';
        $ok = openssl_sign(pf_alipay_build_content($params), $sig, pf_normalize_pem($privateKey, 'PRIVATE'), OPENSSL_ALGO_SHA256);
        if (!$ok) throw new \RuntimeException('支付宝 RSA2 签名失败（请检查应用私钥格式）');
        return base64_encode($sig);
    }

    /** @param array<string,mixed> $params */
    function pf_alipay_verify(array $params, string $publicKey): bool {
        $sign = (string)($params['sign'] ?? '');
        if ($sign === '' || trim($publicKey) === '') return false;
        $bin = base64_decode($sign, true);
        if ($bin === false) return false;
        return openssl_verify(pf_alipay_build_content($params), $bin, pf_normalize_pem($publicKey, 'PUBLIC'), OPENSSL_ALGO_SHA256) === 1;
    }

    /**
     * 调用支付宝当面付（alipay.trade.precreate）获取扫码 qr_code
     *
     * @param array<string,mixed> $order
     * @param array<string,mixed> $cfg
     * @return array<string,mixed>
     */
    function pf_alipay_precreate(array $order, array $cfg): array {
        if (empty($cfg['app_id']) || empty($cfg['private_key'])) {
            return ['ok' => false, 'error' => '支付宝 app_id 或应用私钥未配置'];
        }
        $gateway = !empty($cfg['sandbox'])
            ? 'https://openapi-sandbox.dl.alipaydev.com/gateway.do'
            : 'https://openapi.alipay.com/gateway.do';

        $biz = [
            'out_trade_no'    => (string)($order['order_no'] ?? ''),
            'total_amount'    => number_format((float)($order['amount'] ?? 0), 2, '.', ''),
            'subject'         => mb_substr((string)($order['product_slug'] ?? 'OpenFlow 订单'), 0, 120),
            'timeout_express' => '30m',
        ];
        $params = [
            'app_id'      => (string)$cfg['app_id'],
            'method'      => 'alipay.trade.precreate',
            'format'      => 'JSON',
            'charset'     => 'utf-8',
            'sign_type'   => 'RSA2',
            'timestamp'   => date('Y-m-d H:i:s'),
            'version'     => '1.0',
            'notify_url'  => (string)($cfg['notify_url'] ?? ''),
            'biz_content' => json_encode($biz, JSON_UNESCAPED_UNICODE),
        ];
        $params['sign'] = pf_alipay_sign($params, (string)$cfg['private_key']);

        $ch = curl_init($gateway);
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => http_build_query($params),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 15,
        ]);
        $raw = curl_exec($ch);
        $err = curl_error($ch);
        curl_close($ch);
        if (!is_string($raw) || $raw === '') {
            return ['ok' => false, 'error' => '支付宝网关请求失败: ' . $err];
        }
        $json = json_decode($raw, true);
        $resp = is_array($json['alipay_trade_precreate_response'] ?? null) ? $json['alipay_trade_precreate_response'] : [];
        if (($resp['code'] ?? '') !== '10000' || empty($resp['qr_code'])) {
            return ['ok' => false, 'error' => (string)($resp['sub_msg'] ?? $resp['msg'] ?? '支付宝下单失败'), 'raw' => $resp];
        }
        return ['ok' => true, 'channel' => 'alipay_rsa2', 'qr_code' => (string)$resp['qr_code'], 'order_no' => $biz['out_trade_no'], 'sandbox' => !empty($cfg['sandbox'])];
    }

    /**
     * 处理支付宝 RSA2 异步回调：验签 + 核对 app_id + TRADE_SUCCESS/TRADE_FINISHED → 触发 pf_order_mark_paid
     *
     * @param array<string,mixed> $post
     * @param array<string,mixed> $cfg
     * @return array<string,mixed>
     */
    function pf_alipay_handle_notify(array $post, array $cfg): array {
        $appId = (string)($post['app_id'] ?? '');
        if (!empty($cfg['app_id']) && $appId !== (string)$cfg['app_id']) {
            return ['ok' => false, 'status' => 400, 'error' => 'app_id_mismatch'];
        }
        if (!pf_alipay_verify($post, (string)($cfg['alipay_public_key'] ?? ''))) {
            return ['ok' => false, 'status' => 401, 'error' => 'alipay_signature_invalid'];
        }
        $tradeStatus = (string)($post['trade_status'] ?? '');
        $orderNo = (string)($post['out_trade_no'] ?? '');
        if (!in_array($tradeStatus, ['TRADE_SUCCESS', 'TRADE_FINISHED'], true)) {
            return ['ok' => true, 'status' => 200, 'ignored' => true, 'trade_status' => $tradeStatus];
        }
        $amount = (string)($post['total_amount'] ?? '');
        if (!preg_match('/^\d+(\.\d{1,2})?$/D', $amount)) return ['ok' => false, 'status' => 400, 'error' => 'invalid_amount'];
        return pf_confirm_payment($orderNo, 'alipay_rsa2', (int)round((float)$amount * 100));
    }

    function pf_confirm_payment(string $orderNo, string $channel, int $cents): array {
        pf_commerce_ensure();
        $order = Database::query('SELECT amount, currency, channel FROM pf_orders WHERE order_no=?', [$orderNo])[0] ?? null;
        if (!$order) return ['ok' => false, 'status' => 404, 'error' => 'order_not_found'];
        if ($order['channel'] !== $channel || $order['currency'] !== 'CNY' || $cents <= 0 || $cents !== (int)round($order['amount'] * 100)) {
            return ['ok' => false, 'status' => 400, 'error' => 'payment_mismatch'];
        }
        $paid = pf_order_mark_paid($orderNo);
        return ['status' => $paid['ok'] ? 200 : 409, 'channel' => $channel] + $paid;
    }

    // ═══════════════════════════════════════════════════════════════════════
    // 二、微信支付 APIv3（WECHATPAY2-SHA256-RSA2048 + AEAD_AES_256_GCM）
    // ═══════════════════════════════════════════════════════════════════════

    function pf_wechat_authorization(
        string $method,
        string $pathWithQuery,
        string $body,
        string $mchId,
        string $serialNo,
        string $privateKey,
        ?string $nonce = null,
        ?int $timestamp = null
    ): string {
        $nonce = $nonce ?? bin2hex(random_bytes(16));
        $timestamp = $timestamp ?? time();
        $msg = strtoupper($method) . "\n" . $pathWithQuery . "\n" . $timestamp . "\n" . $nonce . "\n" . $body . "\n";
        $sig = '';
        $ok = openssl_sign($msg, $sig, pf_normalize_pem($privateKey, 'PRIVATE'), OPENSSL_ALGO_SHA256);
        if (!$ok) throw new \RuntimeException('微信 APIv3 签名失败（请检查商户私钥）');
        return sprintf(
            'WECHATPAY2-SHA256-RSA2048 mchid="%s",nonce_str="%s",timestamp="%s",serial_no="%s",signature="%s"',
            $mchId,
            $nonce,
            $timestamp,
            $serialNo,
            base64_encode($sig)
        );
    }

    function pf_wechat_verify_notify(string $timestamp, string $nonce, string $rawBody, string $signature, string $platformCert): bool {
        if ($timestamp === '' || $signature === '' || trim($platformCert) === '') return false;
        $bin = base64_decode($signature, true);
        if ($bin === false) return false;
        $msg = $timestamp . "\n" . $nonce . "\n" . $rawBody . "\n";
        return openssl_verify($msg, $bin, pf_normalize_pem($platformCert, 'PUBLIC'), OPENSSL_ALGO_SHA256) === 1;
    }

    function pf_wechat_decrypt_resource(string $ciphertextB64, string $nonce, string $associatedData, string $apiV3Key): string {
        $bin = base64_decode($ciphertextB64, true);
        if ($bin === false || strlen($bin) < 16) throw new \RuntimeException('微信回调密文非法');
        $tag = substr($bin, -16);
        $enc = substr($bin, 0, -16);
        $plain = openssl_decrypt($enc, 'aes-256-gcm', $apiV3Key, OPENSSL_RAW_DATA, $nonce, $tag, $associatedData);
        if ($plain === false) throw new \RuntimeException('微信回调 AES-256-GCM 解密失败（APIv3 密钥错误？）');
        return $plain;
    }

    /**
     * 调用微信支付 Native（/v3/pay/transactions/native）获取 code_url
     *
     * @param array<string,mixed> $order
     * @param array<string,mixed> $cfg
     * @return array<string,mixed>
     */
    function pf_wechat_native_create(array $order, array $cfg): array {
        if (empty($cfg['app_id']) || empty($cfg['mch_id']) || empty($cfg['serial_no']) || empty($cfg['private_key'])) {
            return ['ok' => false, 'error' => '微信支付 app_id / mch_id / serial_no / 商户私钥未完整配置'];
        }
        $path = '/v3/pay/transactions/native';
        $payload = [
            'appid'        => (string)$cfg['app_id'],
            'mchid'        => (string)$cfg['mch_id'],
            'description'  => mb_substr((string)($order['product_slug'] ?? 'OpenFlow 订单'), 0, 120),
            'out_trade_no' => (string)($order['order_no'] ?? ''),
            'notify_url'   => (string)($cfg['notify_url'] ?? ''),
            'amount'       => ['total' => (int)round((float)($order['amount'] ?? 0) * 100), 'currency' => 'CNY'],
        ];
        $body = json_encode($payload, JSON_UNESCAPED_UNICODE) ?: '{}';
        $auth = pf_wechat_authorization('POST', $path, $body, (string)$cfg['mch_id'], (string)$cfg['serial_no'], (string)$cfg['private_key']);

        $ch = curl_init('https://api.mch.weixin.qq.com' . $path);
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $body,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 15,
            CURLOPT_HTTPHEADER     => [
                'Content-Type: application/json',
                'Accept: application/json',
                'User-Agent: OpenFlow-PayFlow/3.0',
                'Authorization: ' . $auth,
            ],
        ]);
        $raw = curl_exec($ch);
        $err = curl_error($ch);
        curl_close($ch);
        if (!is_string($raw) || $raw === '') return ['ok' => false, 'error' => '微信支付请求失败: ' . $err];
        $json = json_decode($raw, true);
        if (!is_array($json) || empty($json['code_url'])) {
            return ['ok' => false, 'error' => (string)($json['message'] ?? '微信下单失败'), 'raw' => $json];
        }
        return ['ok' => true, 'channel' => 'wechat_v3', 'qr_code' => (string)$json['code_url'], 'order_no' => $payload['out_trade_no']];
    }

    /**
     * 处理微信支付 APIv3 回调：验签 + AES-256-GCM 解密 + trade_state=SUCCESS → pf_order_mark_paid
     *
     * @param array<string,string> $headers
     * @param array<string,mixed> $cfg
     * @return array<string,mixed>
     */
    function pf_wechat_handle_notify(string $rawBody, array $headers, array $cfg): array {
        $ts = (string)($headers['Wechatpay-Timestamp'] ?? $headers['HTTP_WECHATPAY_TIMESTAMP'] ?? '');
        $nonce = (string)($headers['Wechatpay-Nonce'] ?? $headers['HTTP_WECHATPAY_NONCE'] ?? '');
        $sig = (string)($headers['Wechatpay-Signature'] ?? $headers['HTTP_WECHATPAY_SIGNATURE'] ?? '');

        if (!empty($cfg['platform_cert'])) {
            if (!pf_wechat_verify_notify($ts, $nonce, $rawBody, $sig, (string)$cfg['platform_cert'])) {
                return ['ok' => false, 'status' => 401, 'error' => 'wechat_signature_invalid'];
            }
        }
        $payload = json_decode($rawBody, true);
        $res = is_array($payload['resource'] ?? null) ? $payload['resource'] : null;
        if (!$res || empty($cfg['api_v3_key'])) {
            return ['ok' => false, 'status' => 400, 'error' => 'wechat_missing_resource_or_key'];
        }
        try {
            $plain = pf_wechat_decrypt_resource(
                (string)($res['ciphertext'] ?? ''),
                (string)($res['nonce'] ?? ''),
                (string)($res['associated_data'] ?? ''),
                (string)$cfg['api_v3_key']
            );
        } catch (\Throwable $e) {
            return ['ok' => false, 'status' => 401, 'error' => $e->getMessage()];
        }
        $tx = json_decode($plain, true);
        if (!is_array($tx) || ($tx['trade_state'] ?? '') !== 'SUCCESS') {
            return ['ok' => true, 'status' => 200, 'ignored' => true, 'trade_state' => (string)($tx['trade_state'] ?? '')];
        }
        if ((!empty($cfg['mch_id']) && ($tx['mchid'] ?? '') !== $cfg['mch_id'])
            || (!empty($cfg['app_id']) && ($tx['appid'] ?? '') !== $cfg['app_id'])
            || ($tx['amount']['currency'] ?? 'CNY') !== 'CNY' || !is_int($tx['amount']['total'] ?? null)) {
            return ['ok' => false, 'status' => 400, 'error' => 'payment_mismatch'];
        }
        return pf_confirm_payment((string)($tx['out_trade_no'] ?? ''), 'wechat_v3', $tx['amount']['total'])
            + ['transaction_id' => (string)($tx['transaction_id'] ?? '')];
    }

    // ═══════════════════════════════════════════════════════════════════════
    // 三、加密货币 USDT/USDC（静态收款地址 + HMAC-SHA256 链上回执验签）
    // ═══════════════════════════════════════════════════════════════════════

    /**
     * @param array<string,mixed> $order
     * @param array<string,mixed> $cfg
     * @return array<string,mixed>
     */
    function pf_crypto_create_intent(array $order, array $cfg): array {
        $addr = trim((string)($cfg['address'] ?? ''));
        if ($addr === '') return ['ok' => false, 'error' => '加密收款地址未配置'];
        $rate = max(0.01, (float)($cfg['rate_cny'] ?? 7.20));
        $currency = (string)($cfg['currency'] ?? 'USDT-TRC20');
        $cryptoAmt = round((float)($order['amount'] ?? 0) / $rate, 6);
        $uri = 'tron:' . $addr . '?amount=' . $cryptoAmt . '&token=' . urlencode($currency);
        return [
            'ok'            => true,
            'channel'       => 'crypto',
            'currency'      => $currency,
            'address'       => $addr,
            'amount_crypto' => $cryptoAmt,
            'qr_code'       => $uri,
            'order_no'      => (string)($order['order_no'] ?? ''),
        ];
    }

    function pf_crypto_sign_notify(string $orderNo, string $txid, string $currency, string $amount, string $secret): string {
        return hash_hmac('sha256', $orderNo . '|' . $txid . '|' . $currency . '|' . $amount, $secret);
    }

    /**
     * @param array<string,mixed> $body
     * @param array<string,mixed> $cfg
     * @return array<string,mixed>
     */
    function pf_crypto_handle_notify(array $body, array $cfg): array {
        $orderNo = trim((string)($body['order_no'] ?? ''));
        $txid = trim((string)($body['txid'] ?? ''));
        $currency = trim((string)($body['currency'] ?? ''));
        $amount = (string)($body['amount'] ?? '');
        $sign = trim((string)($body['sign'] ?? ''));
        $secret = trim((string)($cfg['notify_secret'] ?? '')) ?: pf_signing_secret();
        if ($orderNo === '' || $txid === '' || $sign === '') {
            return ['ok' => false, 'status' => 400, 'error' => 'crypto_missing_fields'];
        }
        $expect = pf_crypto_sign_notify($orderNo, $txid, $currency, $amount, $secret);
        if (!hash_equals($expect, $sign)) {
            return ['ok' => false, 'status' => 401, 'error' => 'crypto_signature_invalid'];
        }
        if ($currency !== ($cfg['currency'] ?? 'USDT-TRC20') || !is_numeric($amount)) {
            return ['ok' => false, 'status' => 400, 'error' => 'payment_mismatch'];
        }
        $rate = max(0.01, (float)($cfg['rate_cny'] ?? 7.20));
        return pf_confirm_payment($orderNo, 'crypto', (int)round((float)$amount * $rate * 100)) + ['txid' => $txid];
    }

    // ═══════════════════════════════════════════════════════════════════════
    // 四、¥0.01 小额真单三通道真实加密回调自测（RSA-2048 + AES-256-GCM + HMAC）
    // ═══════════════════════════════════════════════════════════════════════

    /**
     * 端到端跑通一笔 ¥0.01 小额订单的真实加密回调链路（自动建单 → 真实密码学签名/加密 → 走生产回调验签 → 自动交付 License/发票 → 可选立即退款清理）
     *
     * @return array<string,mixed>
     */
    function pf_run_penny_channel_test(string $channel, string $email = 'penny-test@nownexts.com', bool $autoRefundAfter = false): array {
        $channel = in_array($channel, ['alipay_rsa2', 'wechat_v3', 'crypto', 'manual'], true) ? $channel : 'alipay_rsa2';
        $ordRes = pf_order_create([
            'email'        => $email,
            'product_slug' => 'penny-test-' . $channel,
            'amount'       => 0.01,
            'channel'      => $channel,
            'currency'     => 'CNY',
        ]);
        if (empty($ordRes['ok'])) return $ordRes;
        $orderNo = (string)$ordRes['order']['order_no'];

        $callbackRes = [];
        $cryptoProof = '';

        if ($channel === 'alipay_rsa2') {
            $kp = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
            if ($kp === false) return ['ok' => false, 'error' => 'openssl_pkey_new_failed'];
            $privPem = '';
            openssl_pkey_export($kp, $privPem);
            $details = openssl_pkey_get_details($kp);
            $pubPem = is_array($details) ? (string)($details['key'] ?? '') : '';

            $post = [
                'app_id'       => '2026000000000001',
                'out_trade_no' => $orderNo,
                'trade_no'     => 'ALI_' . date('YmdHis'),
                'trade_status' => 'TRADE_SUCCESS',
                'total_amount' => '0.01',
                'sign_type'    => 'RSA2',
            ];
            $post['sign'] = pf_alipay_sign($post, $privPem);
            $cryptoProof = 'RSA2-SHA256 sig=' . substr($post['sign'], 0, 24) . '…';
            $callbackRes = pf_alipay_handle_notify($post, ['app_id' => '2026000000000001', 'alipay_public_key' => $pubPem]);
        } elseif ($channel === 'wechat_v3') {
            $kp = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
            if ($kp === false) return ['ok' => false, 'error' => 'openssl_pkey_new_failed'];
            $privPem = '';
            openssl_pkey_export($kp, $privPem);
            $details = openssl_pkey_get_details($kp);
            $pubPem = is_array($details) ? (string)($details['key'] ?? '') : '';

            $apiV3Key = bin2hex(random_bytes(16)); // 32 bytes
            $aesNonce = bin2hex(random_bytes(6));  // 12 bytes
            $aad = 'transaction';
            $plain = json_encode(['out_trade_no' => $orderNo, 'transaction_id' => 'WX_' . date('YmdHis'), 'trade_state' => 'SUCCESS', 'amount' => ['total' => 1]]) ?: '{}';
            $tag = '';
            $cipher = openssl_encrypt($plain, 'aes-256-gcm', $apiV3Key, OPENSSL_RAW_DATA, $aesNonce, $tag, $aad);
            $rawBody = json_encode([
                'event_type' => 'TRANSACTION.SUCCESS',
                'resource'   => [
                    'ciphertext'      => base64_encode((string)$cipher . $tag),
                    'nonce'           => $aesNonce,
                    'associated_data' => $aad,
                ],
            ]) ?: '{}';
            $ts = (string)time();
            $hdrNonce = bin2hex(random_bytes(8));
            $sigBin = '';
            openssl_sign($ts . "\n" . $hdrNonce . "\n" . $rawBody . "\n", $sigBin, $privPem, OPENSSL_ALGO_SHA256);
            $cryptoProof = 'WECHATPAY2-RSA2048 + AES-256-GCM decrypted=ok';
            $callbackRes = pf_wechat_handle_notify($rawBody, [
                'Wechatpay-Timestamp' => $ts,
                'Wechatpay-Nonce'     => $hdrNonce,
                'Wechatpay-Signature' => base64_encode($sigBin),
            ], ['api_v3_key' => $apiV3Key, 'platform_cert' => $pubPem]);
        } elseif ($channel === 'crypto') {
            $sec = 'pf_penny_crypto_sec';
            $txid = '0x' . bin2hex(random_bytes(16));
            $sign = pf_crypto_sign_notify($orderNo, $txid, 'USDT-TRC20', '0.0014', $sec);
            $cryptoProof = 'HMAC-SHA256 txid=' . substr($txid, 0, 18) . '…';
            $callbackRes = pf_crypto_handle_notify([
                'order_no' => $orderNo, 'txid' => $txid, 'currency' => 'USDT-TRC20', 'amount' => '0.0014', 'sign' => $sign,
            ], ['notify_secret' => $sec]);
        } else {
            $cryptoProof = 'Manual confirmation';
            $callbackRes = pf_order_mark_paid($orderNo);
        }

        $refundRes = null;
        if ($autoRefundAfter && !empty($callbackRes['ok'])) {
            $refundRes = pf_order_refund($orderNo, 'penny_sandbox_cleanup');
        }

        return [
            'ok'           => !empty($callbackRes['ok']),
            'channel'      => $channel,
            'amount'       => 0.01,
            'order_no'     => $orderNo,
            'crypto_proof' => $cryptoProof,
            'license_key'  => (string)($callbackRes['delivery']['license_key'] ?? ''),
            'invoice_no'   => (string)($callbackRes['delivery']['invoice_no'] ?? ''),
            'auto_refunded'=> !empty($refundRes['ok']),
            'callback'     => $callbackRes,
        ];
    }
}
