<?php
declare(strict_types=1);
/**
 * PayFlowReadiness —— 商户配置检查与上线验收工具（Batch 4）
 *
 * 全程只读/内存验签自检：
 *   - 绝不向支付宝/微信/链上网关发起真实扣款或真实退款；
 *   - 绝不自动修改线上部署或覆盖生产数据；
 *   - 按「运行环境 / 站点安全 / 商户通道 / 运营闭环」四组输出 pass / warn / fail 检查报告与修复指引。
 */

require_once __DIR__ . '/PayFlowCommerce.php';
require_once __DIR__ . '/PayFlowChannels.php';
require_once __DIR__ . '/PayFlowUnifiedSub.php';
require_once __DIR__ . '/PayFlowExceptions.php';

if (!function_exists('pf_readiness_check')) {

    /**
     * 执行离线加密原语自检（内存临时密钥，不落盘、不发网络请求、不扣款）
     *
     * @return array{ok:bool,detail:string}
     */
    function pf_readiness_crypto_selftest(): array {
        if (!extension_loaded('openssl')) {
            return ['ok' => false, 'detail' => '缺少 openssl 扩展'];
        }
        $kp = @openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        if ($kp === false) {
            return ['ok' => false, 'detail' => 'openssl_pkey_new 生成 RSA-2048 密钥失败'];
        }
        $priv = '';
        openssl_pkey_export($kp, $priv);
        $det = openssl_pkey_get_details($kp);
        $pub = is_array($det) ? (string)($det['key'] ?? '') : '';

        // 1. Alipay RSA2 签名/验签
        $sample = ['app_id' => 'selftest', 'out_trade_no' => 'SELFTEST-001', 'total_amount' => '0.01', 'trade_status' => 'TRADE_SUCCESS'];
        $sample['sign'] = pf_alipay_sign($sample, $priv);
        if (!pf_alipay_verify($sample, $pub)) {
            return ['ok' => false, 'detail' => 'RSA2 签名验签闭环异常'];
        }

        // 2. WeChat AES-256-GCM 加解密 + RSA 验签
        $key32 = bin2hex(random_bytes(16));
        $nonce = bin2hex(random_bytes(6));
        $tag = '';
        $plain = '{"trade_state":"SUCCESS","out_trade_no":"SELFTEST-001"}';
        $cipher = openssl_encrypt($plain, 'aes-256-gcm', $key32, OPENSSL_RAW_DATA, $nonce, $tag, 'transaction');
        if ($cipher === false || pf_wechat_decrypt_resource(base64_encode($cipher . $tag), $nonce, 'transaction', $key32) !== $plain) {
            return ['ok' => false, 'detail' => 'AES-256-GCM 解密闭环异常'];
        }

        // 3. Crypto HMAC-SHA256
        $sig = pf_crypto_sign_notify('SELFTEST-001', '0xabc', 'USDT-TRC20', '1.00', 'selftest_secret');
        if (strlen($sig) !== 64) {
            return ['ok' => false, 'detail' => 'HMAC-SHA256 签名异常'];
        }

        return ['ok' => true, 'detail' => 'RSA-2048 + AES-256-GCM + HMAC-SHA256 离线验签原语全部通过'];
    }

    /**
     * 检查单个商户通道配置完整度与密钥有效性
     *
     * @param array<string,mixed> $cfg
     * @return array{channel:string,label:string,enabled:bool,online_ready:bool,sandbox:bool,status:string,issues:list<string>,warnings:list<string>}
     */
    function pf_readiness_inspect_channel(string $name, array $cfg): array {
        $label = (string)(PF_PAYMENT_CHANNELS[$name]['label'] ?? $name);
        $enabled = !empty($cfg['enabled']);
        $sandbox = !empty($cfg['sandbox']);
        $issues = [];
        $warnings = [];

        if ($name === 'manual') {
            return [
                'channel'      => $name,
                'label'        => $label,
                'enabled'      => $enabled,
                'online_ready' => false,
                'sandbox'      => false,
                'status'       => $enabled ? 'pass' : 'warn',
                'issues'       => [],
                'warnings'     => $enabled ? [] : ['人工兜底通道已关闭'],
            ];
        }

        if ($name === 'alipay_rsa2') {
            if ($enabled) {
                if (trim((string)($cfg['app_id'] ?? '')) === '') $issues[] = '缺少 app_id';
                $notify = trim((string)($cfg['notify_url'] ?? ''));
                if ($notify === '' || !str_starts_with($notify, 'https://')) $issues[] = 'notify_url 必须为 https:// 公网地址';
                $priv = trim((string)($cfg['private_key'] ?? ''));
                $pub = trim((string)($cfg['alipay_public_key'] ?? ''));
                if ($priv === '') {
                    $issues[] = '缺少应用私钥 private_key';
                } else {
                    try {
                        $pkey = @openssl_pkey_get_private(pf_normalize_pem($priv, 'PRIVATE'));
                        if (!$pkey) {
                            $issues[] = '应用私钥格式无效（OpenSSL 无法解析）';
                        } else {
                            pf_alipay_sign(['probe' => '1'], $priv);
                        }
                    } catch (\Throwable $e) {
                        $issues[] = '应用私钥验签测试失败：' . $e->getMessage();
                    }
                }
                if ($pub === '') {
                    $issues[] = '缺少支付宝公钥 alipay_public_key';
                } else {
                    try {
                        if (!@openssl_pkey_get_public(pf_normalize_pem($pub, 'PUBLIC'))) {
                            $issues[] = '支付宝公钥格式无效（OpenSSL 无法解析）';
                        }
                    } catch (\Throwable $e) {
                        $issues[] = '支付宝公钥解析失败：' . $e->getMessage();
                    }
                }
                if ($sandbox) {
                    $warnings[] = '当前仍处于沙箱模式（sandbox=true），正式上线前须关闭沙箱并使用正式商户密钥';
                }
                if (trim((string)getenv('OF_ALIPAY_SIGN_SCENE')) === '') {
                    $warnings[] = '未设置环境变量 OF_ALIPAY_SIGN_SCENE（若需开启支付宝周期自动代扣签约，须配置签约场景码）';
                }
            }
        } elseif ($name === 'wechat_v3') {
            if ($enabled) {
                foreach (['app_id' => 'AppID', 'mch_id' => '商户号 mch_id', 'serial_no' => '证书序列号 serial_no'] as $k => $title) {
                    if (trim((string)($cfg[$k] ?? '')) === '') $issues[] = "缺少 {$title}";
                }
                $notify = trim((string)($cfg['notify_url'] ?? ''));
                if ($notify === '' || !str_starts_with($notify, 'https://')) $issues[] = 'notify_url 必须为 https:// 公网地址';
                $v3Key = (string)($cfg['api_v3_key'] ?? '');
                if ($v3Key === '') {
                    $issues[] = '缺少 APIv3 密钥 api_v3_key';
                } elseif (strlen($v3Key) !== 32) {
                    $issues[] = 'api_v3_key 长度必须严格为 32 字节（当前 ' . strlen($v3Key) . ' 字节）';
                }
                $priv = trim((string)($cfg['private_key'] ?? ''));
                if ($priv === '') {
                    $issues[] = '缺少商户 API 私钥 private_key';
                } else {
                    try {
                        if (!@openssl_pkey_get_private(pf_normalize_pem($priv, 'PRIVATE'))) {
                            $issues[] = '商户 API 私钥格式无效（OpenSSL 无法解析）';
                        }
                    } catch (\Throwable $e) {
                        $issues[] = '商户 API 私钥解析失败：' . $e->getMessage();
                    }
                }
                $cert = trim((string)($cfg['platform_cert'] ?? ''));
                if ($cert === '') {
                    $issues[] = '缺少微信平台公钥/证书 platform_cert';
                } else {
                    try {
                        if (!@openssl_pkey_get_public(pf_normalize_pem($cert, 'PUBLIC'))) {
                            $issues[] = '微信平台公钥/证书格式无效（OpenSSL 无法解析）';
                        }
                    } catch (\Throwable $e) {
                        $issues[] = '微信平台公钥解析失败：' . $e->getMessage();
                    }
                }
            }
        } elseif ($name === 'crypto') {
            if ($enabled) {
                if (trim((string)($cfg['address'] ?? '')) === '') $issues[] = '缺少加密收款钱包地址 address';
                if ((float)($cfg['rate_cny'] ?? 0) <= 0) $issues[] = '汇率 rate_cny 必须大于 0';
                if (trim((string)($cfg['notify_secret'] ?? '')) === '') {
                    $warnings[] = '未配置独立 notify_secret，当前回退使用站点 install_secret';
                }
            }
        }

        $onlineReady = $enabled && !$sandbox && empty($issues);
        $status = !$enabled ? 'warn' : (!empty($issues) ? 'fail' : (!empty($warnings) ? 'warn' : 'pass'));

        return [
            'channel'      => $name,
            'label'        => $label,
            'enabled'      => $enabled,
            'online_ready' => $onlineReady,
            'sandbox'      => $sandbox,
            'status'       => $status,
            'issues'       => $issues,
            'warnings'     => $warnings,
        ];
    }

    /**
     * 执行商户配置检查与上线前全面验收
     *
     * @param array<string,mixed> $opts site_url(string), scan_exceptions(bool=true), now_ts(int), root_dir(string)
     * @return array<string,mixed>
     */
    function pf_readiness_check(array $opts = []): array {
        pf_commerce_ensure();
        $now = isset($opts['now_ts']) ? (int)$opts['now_ts'] : time();
        $rootDir = rtrim((string)($opts['root_dir'] ?? dirname(__DIR__)), '/');
        $scanExceptions = array_key_exists('scan_exceptions', $opts) ? (bool)$opts['scan_exceptions'] : true;

        $checks = [];
        $add = static function (
            string $id,
            string $group,
            string $label,
            string $status,
            string $detail,
            string $remediation = '',
            bool $blocking = false
        ) use (&$checks): void {
            $checks[] = [
                'id'          => $id,
                'group'       => $group,
                'label'       => $label,
                'status'      => $status,
                'detail'      => $detail,
                'remediation' => $remediation,
                'blocking'    => $blocking,
            ];
        };

        // ── 1. 运行环境与存储 ──
        $phpOk = version_compare(PHP_VERSION, '8.1.0', '>=');
        $missingExt = array_values(array_filter(['openssl', 'curl', 'pdo_sqlite'], static fn(string $e) => !extension_loaded($e)));
        $add(
            'runtime_php',
            'runtime',
            'PHP 版本与支付必需扩展',
            ($phpOk && empty($missingExt)) ? 'pass' : 'fail',
            'PHP ' . PHP_VERSION . (empty($missingExt) ? ' · openssl / curl / pdo_sqlite 就绪' : (' · 缺少扩展：' . implode(', ', $missingExt))),
            empty($missingExt) ? '' : '请安装缺失 PHP 扩展后重启 Web 服务',
            true
        );

        $reqTables = ['pf_orders', 'pf_entitlements', 'pf_subscriptions', 'pf_gateway_ops', 'pf_mandates', 'pf_coupons', 'pf_commissions', 'pf_withdrawals', 'pf_deliveries', 'pf_exception_cases', 'pf_exception_logs'];
        $present = [];
        foreach (Database::query("SELECT name FROM sqlite_master WHERE type='table'") as $t) {
            $present[(string)$t['name']] = true;
        }
        $missingTbls = array_values(array_filter($reqTables, static fn(string $t) => !isset($present[$t])));
        $add(
            'runtime_schema',
            'runtime',
            'PayFlow SQLite 核心表结构',
            empty($missingTbls) ? 'pass' : 'fail',
            empty($missingTbls) ? ('全部 ' . count($reqTables) . ' 张核心表完整') : ('缺少表：' . implode(', ', $missingTbls)),
            empty($missingTbls) ? '' : '执行 pf_commerce_ensure() 初始化缺失表结构',
            true
        );

        $dataWritable = defined('DATA_DIR') && is_dir(DATA_DIR) && is_writable(DATA_DIR);
        $add(
            'runtime_data_dir',
            'runtime',
            'DATA_DIR 目录可写权限',
            $dataWritable ? 'pass' : 'fail',
            $dataWritable ? ('可写：' . DATA_DIR) : ('不可写或不存在：' . (defined('DATA_DIR') ? DATA_DIR : '(未定义)')),
            $dataWritable ? '' : '确认 Web 运行用户对 data/ 目录拥有写权限（chown www-data / www）',
            true
        );

        $chFile = pf_channels_file();
        if (is_file($chFile)) {
            $perms = @fileperms($chFile);
            $mode = is_int($perms) ? ($perms & 0777) : 0;
            $strict = ($mode & 0077) === 0;
            $add(
                'runtime_channel_perms',
                'runtime',
                '商户私钥文件权限（channels.json）',
                $strict ? 'pass' : 'fail',
                sprintf('当前权限 %04o（要求 0600，仅属主可读写）', $mode),
                $strict ? '' : '执行 chmod 600 ' . $chFile . ' 防止私钥被同机其他用户读取',
                true
            );
        } else {
            $add(
                'runtime_channel_perms',
                'runtime',
                '商户私钥文件（channels.json）',
                'warn',
                '尚未保存商户通道凭据文件（当前仅运行默认配置）',
                '在 PayFlow 控制台「通道密钥」页填写并保存商户配置，将自动以 0600 权限落盘'
            );
        }

        $cryptoTest = pf_readiness_crypto_selftest();
        $add(
            'runtime_crypto',
            'runtime',
            '离线加密签名自检（RSA2 / AES-256-GCM / HMAC）',
            $cryptoTest['ok'] ? 'pass' : 'fail',
            $cryptoTest['detail'],
            $cryptoTest['ok'] ? '' : '检查 OpenSSL 版本与配置，修复前勿开启线上收款',
            true
        );

        // ── 2. 站点与回调安全 ──
        $siteUrl = trim((string)($opts['site_url'] ?? ''));
        if ($siteUrl === '' && function_exists('site_config_get')) {
            try { $siteUrl = trim((string)site_config_get('site_url', '')); } catch (\Throwable $e) {}
        }
        if ($siteUrl === '' && defined('DATA_DIR') && function_exists('json_read')) {
            $siteUrl = trim((string)(json_read(DATA_DIR . '/settings.json')['site_url'] ?? ''));
        }
        $httpsOk = $siteUrl !== '' && str_starts_with($siteUrl, 'https://');
        $add(
            'sec_site_url',
            'security',
            '站点公开 HTTPS 域名（SITE_URL）',
            $httpsOk ? 'pass' : 'warn',
            $httpsOk ? "已配置：{$siteUrl}" : ($siteUrl !== '' ? "当前为非 HTTPS：{$siteUrl}" : '未配置 site_url（默认回退）'),
            $httpsOk ? '' : '在后台「设置 → 站点配置」填写正式 https:// 域名，确保回调地址一致'
        );

        $installSecret = '';
        if (defined('DATA_DIR') && function_exists('json_read')) {
            $installSecret = trim((string)(json_read(DATA_DIR . '/settings.json')['install_secret'] ?? ''));
        }
        $secretStrong = strlen($installSecret) >= 16;
        $add(
            'sec_install_secret',
            'security',
            '站点签名主密钥（install_secret）',
            $secretStrong ? 'pass' : 'warn',
            $secretStrong ? '已配置独立随机主密钥（用于 License 与签名下载）' : '未配置独立 install_secret（正在使用默认兜底值）',
            $secretStrong ? '' : '在 data/settings.json 写入至少 32 位随机 install_secret'
        );

        $pluginCfg = class_exists('FamilyBridge') ? FamilyBridge::config('payflow-commerce') : [];
        $hasExternal = !empty($pluginCfg['upstream']) || !empty($pluginCfg['public_url']);
        $whSecret = trim((string)($pluginCfg['webhook_secret'] ?? ''));
        if ($hasExternal) {
            $whOk = strlen($whSecret) >= 16;
            $add(
                'sec_webhook_secret',
                'security',
                '外部 PayFlow Webhook HMAC 密钥',
                $whOk ? 'pass' : 'fail',
                $whOk ? '已配置（长度 ' . strlen($whSecret) . '）' : '已配外部 upstream/public_url 但 webhook_secret 缺失或过短（<16 位）',
                $whOk ? '' : '在「SKU 与 Webhook 配置」填入 ≥32 位随机 webhook_secret 并与上游保持一致',
                true
            );
        } else {
            $add(
                'sec_webhook_secret',
                'security',
                '外部 Webhook 配置状态',
                'pass',
                '当前为纯原生 SQLite 闭环模式（未挂载外部收银台）'
            );
        }

        $qrAsset = $rootDir . '/assets/vendor/qrcode-generator-1.4.4.min.js';
        $qrExists = is_file($qrAsset);
        $add(
            'sec_qr_asset',
            'security',
            '前端扫码二维码库（qrcode-generator）',
            $qrExists ? 'pass' : 'fail',
            $qrExists ? '静态资源就绪：assets/vendor/qrcode-generator-1.4.4.min.js' : '缺少前端二维码生成库，扫码收银台无法渲染二维码',
            $qrExists ? '' : '确认 assets/vendor/qrcode-generator-1.4.4.min.js 已同步并上传 R2',
            true
        );

        // ── 3. 商户支付通道检查 ──
        $chCfg = pf_channels_config();
        $channelsSummary = [];
        $onlineReadyList = [];
        $enabledCount = 0;

        foreach (['alipay_rsa2', 'wechat_v3', 'crypto', 'manual'] as $chName) {
            $info = pf_readiness_inspect_channel($chName, (array)($chCfg[$chName] ?? []));
            $channelsSummary[$chName] = $info;
            if ($info['enabled']) $enabledCount++;
            if ($info['online_ready']) $onlineReadyList[] = $info['label'];

            if ($chName !== 'manual') {
                if (!$info['enabled']) {
                    $add('ch_' . $chName, 'channels', $info['label'] . ' 商户配置', 'warn', '未启用', '如需开通该通道，请在「¥0.01 通道联调与密钥」填入商户凭据并启用');
                } elseif (!empty($info['issues'])) {
                    $add('ch_' . $chName, 'channels', $info['label'] . ' 商户配置', 'fail', '已启用但存在配置阻断：' . implode('；', $info['issues']), '补齐上述必填字段与有效 PEM 密钥后再上线', true);
                } elseif (!empty($info['warnings'])) {
                    $add('ch_' . $chName, 'channels', $info['label'] . ' 商户配置', 'warn', '配置结构完整，提示：' . implode('；', $info['warnings']), '上线前核对沙箱开关与环境变量');
                } else {
                    $add('ch_' . $chName, 'channels', $info['label'] . ' 商户配置', 'pass', '商户参数与密钥校验通过，已达到线上就绪状态');
                }
            }
        }

        if (!empty($onlineReadyList)) {
            $add('ch_summary', 'channels', '线上自动收款通道就绪度', 'pass', '已就绪生产线上通道：' . implode('、', $onlineReadyList));
        } elseif ($enabledCount > 0) {
            $add('ch_summary', 'channels', '线上自动收款通道就绪度', 'warn', '当前仅人工/沙箱通道可用，尚无正式线上扫码通道就绪', '填入支付宝 RSA2 或微信支付 APIv3 正式商户密钥并关闭沙箱');
        } else {
            $add('ch_summary', 'channels', '线上自动收款通道就绪度', 'fail', '未启用任何收款通道', '至少启用一个收款通道后再对外开放交易', true);
        }

        // ── 4. 商业闭环与运营就绪 ──
        $drift = pf_sub_legacy_drift();
        $driftTotal = (int)$drift['unmigrated'] + (int)$drift['drifted'];
        $add(
            'ops_sub_unified',
            'operations',
            '订阅单轨统一检查（旧 state.json → pf_subscriptions）',
            $driftTotal === 0 ? 'pass' : 'warn',
            $driftTotal === 0
                ? ($drift['total_legacy'] > 0 ? "全部 {$drift['total_legacy']} 条历史订阅已与 PayFlow 同步对齐" : '无未迁移旧订阅，已单轨运行')
                : "发现 {$drift['unmigrated']} 条未迁移 + {$drift['drifted']} 条状态漂移记录",
            $driftTotal === 0 ? '' : '在订阅管理页点击「一键迁移对齐至 PayFlow 统一订阅」消除双轨差异'
        );

        $excSummary = $scanExceptions ? (pf_exceptions_scan($now)['summary'] ?? pf_exceptions_summary()) : pf_exceptions_summary();
        $openExc = (int)($excSummary['open'] ?? 0) + (int)($excSummary['investigating'] ?? 0);
        $severeExc = (int)($excSummary['critical_open'] ?? 0) + (int)($excSummary['high_open'] ?? 0);
        $excStatus = $severeExc > 0 ? 'fail' : ($openExc > 0 ? 'warn' : 'pass');
        $add(
            'ops_exceptions',
            'operations',
            '支付异常订单核账清零',
            $excStatus,
            $openExc === 0
                ? '当前无待处理异常订单'
                : "存在 {$openExc} 笔未结案异常订单（其中高危/严重 {$severeExc} 笔）",
            $openExc === 0 ? '' : '前往 PayFlow「异常订单中心」完成人工核账或补发处理后再放量',
            $severeExc > 0
        );

        $cronTs = 0;
        if (defined('DATA_DIR') && function_exists('json_read')) {
            $fc = json_read(DATA_DIR . '/flow-cron-state.json');
            $cl = json_read(DATA_DIR . '/cron-last.json');
            $cronTs = max((int)($fc['payflow_subscriptions']['ts'] ?? 0), (int)($cl['ts'] ?? 0));
        }
        $cronFresh = $cronTs > 0 && ($now - $cronTs) <= 1800;
        $add(
            'ops_cron',
            'operations',
            '无人值守定时心跳（查单 / 续费 / 佣金解冻）',
            $cronFresh ? 'pass' : 'warn',
            $cronFresh
                ? ('最近心跳正常（' . date('Y-m-d H:i:s', $cronTs) . '）')
                : ($cronTs > 0 ? ('上次心跳已超 30 分钟：' . date('Y-m-d H:i:s', $cronTs)) : '尚未检测到 cron 心跳记录'),
            $cronFresh ? '' : '确认服务器 /etc/cron.d/openflow 每分钟请求 /api/cron.php 正常运行'
        );

        // 汇总结果
        $counts = ['pass' => 0, 'warn' => 0, 'fail' => 0, 'blocking_fails' => 0];
        $nextActions = [];
        foreach ($checks as $c) {
            $st = $c['status'];
            $counts[$st] = ($counts[$st] ?? 0) + 1;
            if ($st === 'fail' && $c['blocking']) $counts['blocking_fails']++;
            if ($st !== 'pass' && $c['remediation'] !== '') {
                $nextActions[] = [
                    'priority' => $st === 'fail' ? 'P0' : 'P1',
                    'id'       => $c['id'],
                    'label'    => $c['label'],
                    'action'   => $c['remediation'],
                ];
            }
        }
        $nextActions[] = [
            'priority' => 'GATE',
            'id'       => 'manual_live_confirmation',
            'label'    => '人工单独确认闸门',
            'action'   => '完成上述验收后，再单独确认执行真实 ¥0.01 扣款/退款联调与生产环境部署（不包含在自动检查中）。',
        ];

        $ready = $counts['fail'] === 0;
        $grade = $counts['fail'] > 0 ? 'blocked' : ($counts['warn'] > 0 ? 'caution' : 'go');

        return [
            'checked_at'       => gmdate('Y-m-d\TH:i:s\Z', $now),
            'ready'            => $ready,
            'grade'            => $grade,
            'counts'           => $counts,
            'channels_summary' => $channelsSummary,
            'checks'           => $checks,
            'next_actions'     => $nextActions,
        ];
    }

    /**
     * 格式化 CLI 终端验收报告
     *
     * @param array<string,mixed> $report
     */
    function pf_readiness_format_cli(array $report): string {
        $lines = [];
        $gradeMap = ['go' => 'GO（全项通过）', 'caution' => 'CAUTION（无阻断项，存在告警）', 'blocked' => 'BLOCKED（存在阻断项，禁止上线）'];
        $grade = (string)($report['grade'] ?? 'blocked');
        $lines[] = '═══ PayFlow 商户配置与上线验收报告 ═══';
        $lines[] = '结论：' . ($gradeMap[$grade] ?? $grade) . '  |  时间：' . (string)($report['checked_at'] ?? '');
        $cnt = (array)($report['counts'] ?? []);
        $lines[] = sprintf('统计：PASS %d · WARN %d · FAIL %d（阻断 %d）', (int)($cnt['pass'] ?? 0), (int)($cnt['warn'] ?? 0), (int)($cnt['fail'] ?? 0), (int)($cnt['blocking_fails'] ?? 0));
        $lines[] = '';

        $groupTitles = [
            'runtime'    => '一、运行环境与存储',
            'security'   => '二、站点与回调安全',
            'channels'   => '三、商户支付通道',
            'operations' => '四、商业闭环与运营就绪',
        ];
        $icons = ['pass' => '✓', 'warn' => '⚠', 'fail' => '✗'];
        $byGroup = [];
        foreach ((array)($report['checks'] ?? []) as $c) {
            $byGroup[(string)$c['group']][] = $c;
        }
        foreach ($groupTitles as $gk => $gt) {
            if (empty($byGroup[$gk])) continue;
            $lines[] = $gt;
            foreach ($byGroup[$gk] as $c) {
                $ic = $icons[$c['status']] ?? '?';
                $lines[] = sprintf('  [%s] %s — %s', $ic, $c['label'], $c['detail']);
                if ($c['status'] !== 'pass' && !empty($c['remediation'])) {
                    $lines[] = '      ↳ 修复建议：' . $c['remediation'];
                }
            }
            $lines[] = '';
        }
        if (!empty($report['next_actions'])) {
            $lines[] = '上线前待办清单：';
            foreach ($report['next_actions'] as $na) {
                $lines[] = sprintf('  [%s] %s：%s', $na['priority'], $na['label'], $na['action']);
            }
        }
        return implode("\n", $lines) . "\n";
    }
}
