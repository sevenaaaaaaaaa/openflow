<?php
declare(strict_types=1);
/**
 * LaunchPreflight —— V5 双环境（国内 / 出海）上线前一键体检
 *
 * 自动检测：域名 HTTPS、SMTP 通道与 SPF/DKIM/DMARC、对应地区支付通道
 * （国内：支付宝/微信；出海：Stripe/PayPal/USDT）、隐私合规开关
 * （国内备案号；出海 GDPR Consent + 一键退订）。
 * 每个红/黄灯项都带「一步修复指南」与后台直达链接，结果可保存为最近一次体检。
 */

require_once __DIR__ . '/EmailDeliverability.php';
require_once __DIR__ . '/ConsentSystem.php';
require_once __DIR__ . '/MailCampaign.php';
require_once __DIR__ . '/MailChannel.php';
require_once __DIR__ . '/PaymentChannel.php';

if (!function_exists('launch_preflight_envs')) {

    /** @return array<string,string> */
    function launch_preflight_envs(): array
    {
        return ['cn' => '国内环境（备案 / 微信 / 支付宝）', 'global' => '出海环境（GDPR / Stripe / 国际邮件）'];
    }

    function launch_preflight_fix(string $title, array $steps, string $href = '', string $action = ''): array
    {
        return ['title' => $title, 'steps' => array_values($steps), 'href' => $href, 'action' => $action];
    }

    /** 构造单个体检项 */
    function launch_preflight_check(string $id, string $group, string $label, string $status, string $detail, ?array $fix = null): array
    {
        $status = in_array($status, ['green', 'yellow', 'red'], true) ? $status : 'red';
        return [
            'id'     => $id,
            'group'  => $group,
            'label'  => $label,
            'status' => $status,
            'detail' => $detail,
            'fix'    => $fix,
        ];
    }

    /** @param array<string,mixed> $opts */
    function launch_preflight_settings(array $opts): array
    {
        if (is_array($opts['settings'] ?? null)) return $opts['settings'];
        return json_read(DATA_DIR . '/settings.json');
    }

    function launch_preflight_site_url(array $settings): string
    {
        $u = trim((string)($settings['site_url'] ?? ''));
        if ($u === '' && function_exists('site_config_get')) $u = trim((string)site_config_get('site_url', ''));
        return $u;
    }

    /** @param array<string,mixed> $opts @return array<string,array<string,mixed>> */
    function launch_preflight_mail_channels(array $opts): array
    {
        if (is_array($opts['mail_channels'] ?? null)) return $opts['mail_channels'];
        return function_exists('mail_channels') ? mail_channels() : [];
    }

    /**
     * 判断邮件通道是否可用
     *
     * @param array<string,array<string,mixed>> $channels
     * @return array{ready:bool,channel:string,detail:string}
     */
    function launch_preflight_mail_status(array $channels): array
    {
        $default = (string)($channels['_default'] ?? 'smtp');
        $keys = array_values(array_unique([$default, 'smtp', 'billionmail', 'ghost', 'custom']));
        foreach ($keys as $key) {
            $ch = $channels[$key] ?? null;
            if (!is_array($ch) || empty($ch['enabled'])) continue;
            $p = is_array($ch['params'] ?? null) ? $ch['params'] : [];
            if ($key === 'smtp') {
                if (!empty($p['host']) && (!empty($p['from']) || !empty($p['user']))) {
                    return ['ready' => true, 'channel' => $key, 'detail' => 'SMTP ' . (string)$p['host'] . ' 已启用'];
                }
            } elseif ($key === 'billionmail' || $key === 'ghost') {
                if (!empty($p['api_url']) && !empty($p['api_key'])) {
                    return ['ready' => true, 'channel' => $key, 'detail' => (string)($ch['label'] ?? $key) . ' 已启用'];
                }
            } elseif ($key === 'custom') {
                if (!empty($p['webhook_url'])) {
                    return ['ready' => true, 'channel' => $key, 'detail' => '自定义 Webhook 邮件通道已启用'];
                }
            }
        }
        return ['ready' => false, 'channel' => '', 'detail' => '未检测到已启用且参数完整的邮件通道'];
    }

    /**
     * 从 payment-channels.json 与 PayFlow channels.json 汇总已配置通道
     *
     * @param array<string,mixed> $opts
     * @return array<string,array{ready:bool,enabled:bool,label:string}>
     */
    function launch_preflight_payment_channels(array $opts): array
    {
        $raw = [];
        if (is_array($opts['payment_channels'] ?? null)) {
            $raw = $opts['payment_channels'];
        } else {
            $a = json_read(DATA_DIR . '/payment-channels.json');
            $b = json_read(DATA_DIR . '/plugins/payflow-commerce/channels.json');
            foreach ([$a, $b] as $src) {
                foreach ($src as $k => $v) {
                    if ($k === '_default' || !is_array($v)) continue;
                    $raw[$k] = $v;
                }
            }
        }
        $defs = [
            'alipay'       => ['label' => '支付宝', 'required' => [['app_id'], ['private_key']], 'params' => true],
            'alipay_rsa2'  => ['label' => '支付宝 RSA2', 'required' => ['app_id', 'private_key', 'alipay_public_key']],
            'wechat'       => ['label' => '微信支付', 'required' => [['mch_id'], ['api_key', 'app_id']], 'params' => true],
            'wechat_v3'    => ['label' => '微信支付 APIv3', 'required' => ['app_id', 'mch_id', 'api_v3_key', 'private_key']],
            'xfpay'        => ['label' => '虎皮椒聚合支付', 'required' => ['appid', 'secret'], 'params' => true],
            'stripe'       => ['label' => 'Stripe', 'required' => ['secret_key'], 'params' => true],
            'paypal'       => ['label' => 'PayPal', 'required' => ['client_id', 'secret'], 'params' => true],
            'crypto'       => ['label' => 'USDT 加密货币', 'required' => ['address', 'notify_secret']],
        ];
        $out = [];
        foreach ($defs as $key => $def) {
            $row = is_array($raw[$key] ?? null) ? $raw[$key] : [];
            $enabled = !empty($row['enabled']);
            $pool = is_array($row['params'] ?? null) ? array_merge($row, $row['params']) : $row;
            $ready = $enabled;
            if ($enabled) {
                foreach ($def['required'] as $req) {
                    if (is_array($req)) {
                        $any = false;
                        foreach ($req as $rk) if (!empty($pool[$rk])) { $any = true; break; }
                        if (!$any) { $ready = false; break; }
                    } elseif (empty($pool[$req])) {
                        $ready = false;
                        break;
                    }
                }
            }
            $out[$key] = ['ready' => $ready, 'enabled' => $enabled, 'label' => $def['label']];
        }
        return $out;
    }

    /** @param array<string,array{ready:bool,enabled:bool,label:string}> $channels */
    function launch_preflight_payment_check(array $channels, array $keys, string $envLabel): array
    {
        $readyLabels = [];
        $partialLabels = [];
        foreach ($keys as $k) {
            $c = $channels[$k] ?? null;
            if (!is_array($c)) continue;
            if (!empty($c['ready'])) $readyLabels[] = (string)$c['label'];
            elseif (!empty($c['enabled'])) $partialLabels[] = (string)$c['label'];
        }
        if ($readyLabels !== []) {
            return launch_preflight_check(
                $keys[0] === 'stripe' ? 'payment_global' : 'payment_cn',
                'payment',
                $envLabel . '收款通道',
                'green',
                '已就绪：' . implode(' / ', array_unique($readyLabels))
            );
        }
        if ($partialLabels !== []) {
            return launch_preflight_check(
                $keys[0] === 'stripe' ? 'payment_global' : 'payment_cn',
                'payment',
                $envLabel . '收款通道',
                'yellow',
                '已启用但参数不完整：' . implode(' / ', array_unique($partialLabels)),
                launch_preflight_fix(
                    '补齐支付通道参数',
                    ['打开对应支付配置页，补齐商户号 / AppID / 密钥 / 回调地址', '保存后点击「重新体检」确认变绿'],
                    $keys[0] === 'stripe' ? '/payment-settings' : '/payment-settings',
                    $keys[0] === 'stripe' ? '补齐 Stripe/PayPal/USDT 参数' : '补齐支付宝/微信参数'
                )
            );
        }
        $steps = $keys[0] === 'stripe'
            ? ['在「支付设置」启用 Stripe 并填入 secret_key / publishable_key（或启用 PayPal / USDT）', '配置支付回调 URL 为 /api/payflow?action=notify（以实际网关页为准）', '保存后重新体检']
            : ['在「支付设置」启用支付宝或微信支付，填入 AppID / 商户号 / 私钥与平台公钥', '保存后重新体检'];
        return launch_preflight_check(
            $keys[0] === 'stripe' ? 'payment_global' : 'payment_cn',
            'payment',
            $envLabel . '收款通道',
            'red',
            '未检测到可用的' . $envLabel . '收款通道',
            launch_preflight_fix('开通' . $envLabel . '收款通道', $steps, '/payment-settings', '去配置收款通道')
        );
    }

    /**
     * 执行单环境或双环境体检
     *
     * @param array<string,mixed> $opts settings / mail_channels / payment_channels / dns_auth / consent / unsubscribe_ready
     * @return array<string,mixed>
     */
    function launch_preflight_run(string $env = 'cn', array $opts = []): array
    {
        $env = strtolower(trim($env));
        if (!in_array($env, ['cn', 'global', 'all'], true)) $env = 'cn';
        if ($env === 'all') {
            $cn = launch_preflight_run('cn', $opts);
            $global = launch_preflight_run('global', $opts);
            $sum = ['green' => 0, 'yellow' => 0, 'red' => 0, 'total' => 0];
            foreach ([$cn, $global] as $r) {
                foreach ($sum as $k => $_) $sum[$k] += (int)($r['summary'][$k] ?? 0);
            }
            return [
                'ok'         => !empty($cn['ok']) && !empty($global['ok']),
                'env'        => 'all',
                'checked_at' => date('c'),
                'summary'    => $sum,
                'envs'       => ['cn' => $cn, 'global' => $global],
            ];
        }

        $settings = launch_preflight_settings($opts);
        $siteUrl = launch_preflight_site_url($settings);
        $parts = parse_url($siteUrl);
        $scheme = strtolower((string)($parts['scheme'] ?? ''));
        $host = strtolower((string)($parts['host'] ?? ''));
        $checks = [];

        // 1) 域名与 HTTPS
        $domainOk = $host !== '' && !in_array($host, ['localhost', '127.0.0.1', '::1'], true) && str_contains($host, '.');
        $httpsOk = $domainOk && $scheme === 'https';
        $checks[] = launch_preflight_check(
            'domain_https', 'domain', '域名 HTTPS',
            $httpsOk ? 'green' : 'red',
            $httpsOk ? ('正式域名已启用 HTTPS：' . $host) : ($siteUrl === '' ? '未配置站点 URL' : ('当前站点 URL 不是可公开访问的 HTTPS 域名：' . $siteUrl)),
            $httpsOk ? null : launch_preflight_fix(
                '配置 HTTPS 正式域名',
                ['在「系统设置 → 站点 URL」填写 https://你的域名', '确保反向代理 / Cloudflare Tunnel 已签发有效 TLS 证书并强制 HTTPS', '保存后重新体检'],
                '/settings', '去配置站点 URL'
            )
        );
        $checks[] = launch_preflight_check(
            'site_domain', 'domain', '正式域名',
            $domainOk ? 'green' : 'red',
            $domainOk ? ('域名：' . $host) : '未配置正式域名（仍为本地或空地址）',
            $domainOk ? null : launch_preflight_fix('绑定正式域名', ['在「系统设置 → 站点 URL」填写正式域名', '把域名解析指向当前部署服务器 / Tunnel'], '/settings', '绑定域名')
        );

        // 2) 邮件通道
        $mailStatus = launch_preflight_mail_status(launch_preflight_mail_channels($opts));
        $checks[] = launch_preflight_check(
            'mail_smtp', 'email', 'SMTP 邮件通道',
            $mailStatus['ready'] ? 'green' : 'red',
            $mailStatus['detail'],
            $mailStatus['ready'] ? null : launch_preflight_fix(
                '配置可发信的 SMTP / 邮件通道',
                ['打开「邮件设置」，填写 SMTP 主机、端口(465/587)、账号、密码与发件人地址', '点击发送测试邮件确认能收到', '保存后重新体检'],
                '/mail-settings', '去配置邮件通道'
            )
        );

        // 3) SPF / DKIM / DMARC
        $dnsDomain = $host !== '' ? $host : email_sending_domain();
        $dns = is_array($opts['dns_auth'] ?? null) ? $opts['dns_auth'] : email_dns_auth($dnsDomain);
        $spf = (string)($dns['spf'] ?? 'unknown');
        $dkim = (string)($dns['dkim'] ?? 'unknown');
        $dmarc = (string)($dns['dmarc'] ?? 'unknown');
        if ($spf === 'ok' && $dkim === 'ok' && $dmarc === 'ok') {
            $mailAuthStatus = 'green';
            $detail = "SPF / DKIM / DMARC 均已配置（{$dnsDomain}）";
        } elseif (($spf === 'ok' && $dkim === 'ok') || $spf === 'ok' || $dkim === 'ok') {
            $mailAuthStatus = $dmarc === 'ok' && $spf === 'ok' && $dkim === 'ok' ? 'green' : 'yellow';
            $detail = "SPF={$spf} · DKIM={$dkim} · DMARC={$dmarc}（{$dnsDomain}）";
        } elseif ($spf === 'unknown' || $dkim === 'unknown') {
            $mailAuthStatus = 'yellow';
            $detail = "DNS 记录未能完成核验：SPF={$spf} · DKIM={$dkim} · DMARC={$dmarc}（{$dnsDomain}）";
        } else {
            $mailAuthStatus = 'red';
            $detail = "发件域缺少认证记录：SPF={$spf} · DKIM={$dkim} · DMARC={$dmarc}（{$dnsDomain}）";
        }
        $checks[] = launch_preflight_check(
            'mail_auth', 'email', 'SPF / DKIM / DMARC 送达认证',
            $mailAuthStatus, $detail,
            $mailAuthStatus === 'green' ? null : launch_preflight_fix(
                '在 DNS 添加发件域认证记录',
                [
                    'SPF：添加 TXT 记录 `v=spf1 include:你的邮件服务商 ~all`',
                    'DKIM：在邮件设置填写 selector 后，把服务商给的 TXT 记录加到 `selector._domainkey.' . ($dnsDomain ?: '你的域名') . '`',
                    'DMARC：添加 TXT 记录 `_dmarc.' . ($dnsDomain ?: '你的域名') . '` 值为 `v=DMARC1; p=none; rua=mailto:you@域名`',
                    '等待 DNS 生效（5-30 分钟）后重新体检',
                ],
                '/mail-settings', '查看邮件设置'
            )
        );

        // 4) 地区支付通道
        $payChannels = launch_preflight_payment_channels($opts);
        if ($env === 'cn') {
            $checks[] = launch_preflight_payment_check($payChannels, ['alipay', 'alipay_rsa2', 'wechat', 'wechat_v3', 'xfpay'], '国内');
        } else {
            $checks[] = launch_preflight_payment_check($payChannels, ['stripe', 'paypal', 'crypto'], '出海');
        }

        // 4b) 国内私域与媒体加速（可选增强项：黄灯不阻断上线）
        if ($env === 'cn') {
            $wx = is_array($opts['wechat'] ?? null) ? $opts['wechat'] : json_read(DATA_DIR . '/wechat.json');
            $mp = is_array($wx['mp'] ?? null) ? $wx['mp'] : [];
            $wecom = is_array($wx['wecom'] ?? null) ? $wx['wecom'] : [];
            $mpOk = trim((string)($mp['appid'] ?? '')) !== '' && trim((string)($mp['secret'] ?? '')) !== '';
            $wcOk = trim((string)($wecom['corp_id'] ?? '')) !== '' && trim((string)($wecom['secret'] ?? '')) !== '' && trim((string)($wecom['agent_id'] ?? '')) !== '';
            $wxAny = $mp !== [] || $wecom !== [];
            if ($mpOk && $wcOk) {
                $wxStatus = 'green';
                $wxDetail = '微信公众号与企业微信均已配置（国内私域群发 / 模板消息可用）';
            } elseif ($wxAny) {
                $wxStatus = 'yellow';
                $wxDetail = '微信生态部分配置：公众号=' . ($mpOk ? '已配置' : '未配置') . ' · 企业微信=' . ($wcOk ? '已配置' : '未配置');
            } else {
                $wxStatus = 'yellow';
                $wxDetail = '未配置微信公众号 / 企业微信（国内私域触达可选能力，不影响上线）';
            }
            $checks[] = launch_preflight_check(
                'wechat_ecosystem', 'channel', '微信生态（公众号 / 企微）',
                $wxStatus, $wxDetail,
                $wxStatus === 'green' ? null : launch_preflight_fix(
                    '接入微信公众号与企业微信',
                    ['打开「微信公众号」完成服务号 AppID / AppSecret 绑定', '打开「企业微信」填写 CorpID / Secret / AgentID', '保存后重新体检，确认公众号与企微均可用'],
                    '/wechat-mp', '去配置微信生态'
                )
            );

            $mirror = is_array($opts['media_mirror'] ?? null) ? $opts['media_mirror'] : json_read(DATA_DIR . '/media-mirror.json');
            $r2Enabled = !empty($mirror['enabled']);
            $r2Fields = ['endpoint', 'bucket', 'access_key', 'secret_key'];
            $r2Missing = [];
            foreach ($r2Fields as $rf) {
                if (trim((string)($mirror[$rf] ?? '')) === '') $r2Missing[] = $rf;
            }
            $r2Ok = $r2Enabled && $r2Missing === [];
            $r2Touched = $r2Enabled || $mirror !== [];
            if ($r2Ok) {
                $r2Status = 'green';
                $r2Detail = 'R2 + CDN 媒体镜像已启用（bucket=' . (string)($mirror['bucket'] ?? '') . '）';
            } elseif ($r2Touched) {
                $r2Status = 'yellow';
                $r2Detail = 'R2/CDN 配置不完整：' . ($r2Enabled ? '已启用但缺少 ' . implode(' / ', $r2Missing) : '未启用') . '（国内静态资源加速可选能力）';
            } else {
                $r2Status = 'yellow';
                $r2Detail = '未启用 R2 / CDN 媒体镜像（国内静态资源加速可选能力，不影响上线）';
            }
            $checks[] = launch_preflight_check(
                'cdn_r2', 'channel', 'R2 / CDN 媒体加速',
                $r2Status, $r2Detail,
                $r2Status === 'green' ? null : launch_preflight_fix(
                    '启用 R2 + CDN 媒体镜像',
                    ['在数据目录配置 media-mirror.json：enabled=true、endpoint、bucket、access_key、secret_key（权限 600）', '运行 php deploy/uploads-r2-mirror.php 回填存量上传文件', '确认 /assets/uploads/ 经 CDN 可访问后重新体检'],
                    '/storage', '查看存储配置'
                )
            );
        }

        // 5) 合规开关
        if ($env === 'cn') {
            $beian = trim((string)($settings['beian'] ?? ''));
            if ($beian === '' && function_exists('site_config_get')) $beian = trim((string)site_config_get('beian', ''));
            $checks[] = launch_preflight_check(
                'cn_beian', 'compliance', 'ICP 备案信息',
                $beian !== '' ? 'green' : 'red',
                $beian !== '' ? ('已填写备案号：' . $beian) : '站点设置中未填写 ICP 备案号',
                $beian !== '' ? null : launch_preflight_fix(
                    '填写 ICP 备案号',
                    ['确认域名已完成 ICP 备案', '在「系统设置 → 站点信息」填写备案号（如 沪ICP备XXXXXXXX号）', '保存后重新体检'],
                    '/settings', '填写备案号'
                )
            );
        } else {
            $consent = is_array($opts['consent'] ?? null)
                ? $opts['consent']
                : (function_exists('consent_settings') ? consent_settings() : ['mode' => (string)($settings['consent']['mode'] ?? 'off')]);
            $mode = (string)($consent['mode'] ?? 'off');
            $consentStatus = $mode === 'explicit' ? 'green' : ($mode === 'implied' ? 'yellow' : 'red');
            $checks[] = launch_preflight_check(
                'gdpr_consent', 'compliance', 'GDPR Cookie Consent',
                $consentStatus,
                $mode === 'explicit' ? '已启用 explicit 明确同意（采集前必须同意）' : ($mode === 'implied' ? '当前为 implied 默认同意，可拒绝（非严格 GDPR）' : '尚未启用同意门（Cookie 采集前无同意控制）'),
                $consentStatus === 'green' ? null : launch_preflight_fix(
                    '开启明确同意门（explicit）',
                    ['打开「同意与数据保留」页', '同意模式选择「必须明确同意（opt-in / GDPR 式）」并填写横幅文案', '设置数据保留天数并保存'],
                    '/consent', '去配置同意门'
                )
            );

            if (array_key_exists('unsubscribe_ready', $opts)) {
                $unsubOk = (bool)$opts['unsubscribe_ready'];
                $unsubDetail = $unsubOk ? '一键退订端点与退订链接已就绪' : '未检测到可用的一键退订能力';
            } else {
                $unsubUrl = function_exists('mailc_unsub_link') ? mailc_unsub_link('preflight@example.test') : '';
                $unsubOk = is_file(dirname(__DIR__) . '/api/unsubscribe.php') && str_contains($unsubUrl, '/api/unsubscribe.php');
                $unsubDetail = $unsubOk ? '已检测到 /api/unsubscribe.php 与签名退订链接' : '缺少可用的 /api/unsubscribe.php 退订端点或签名链接';
            }
            $checks[] = launch_preflight_check(
                'one_click_unsubscribe', 'compliance', '一键退订链接',
                $unsubOk ? 'green' : 'red',
                $unsubDetail,
                $unsubOk ? null : launch_preflight_fix(
                    '接通一键退订',
                    ['确认站点保留 /api/unsubscribe.php 端点', '在「邮件模板 / 群发模板」中使用 {{unsubscribe}} 变量自动注入退订链接', '发送一封测试邮件，确认页脚出现退订链接且可一键退订'],
                    '/email', '检查邮件模板'
                )
            );

            $langsRaw = (string)($settings['multilang_languages'] ?? '');
            $langs = array_values(array_filter(array_map('trim', explode(',', $langsRaw))));
            $multiOk = !empty($settings['multilang_enabled']) && count($langs) >= 2;
            $checks[] = launch_preflight_check(
                'multilang_ready', 'i18n', '多语言前端',
                $multiOk ? 'green' : 'yellow',
                $multiOk ? ('已启用多语言：' . implode(', ', $langs)) : '多语言尚未启用或语种少于 2 个',
                $multiOk ? null : launch_preflight_fix(
                    '启用多语言并配置语种',
                    ['打开「系统设置 → 多语言」，勾选启用', '填写默认语言与支持语种（逗号分隔，如 en,ja,ko,zh-CN）', '保存后重新体检'],
                    '/settings', '配置多语言'
                )
            );
        }

        $sum = ['green' => 0, 'yellow' => 0, 'red' => 0, 'total' => count($checks)];
        $red = [];
        $fixes = [];
        foreach ($checks as $c) {
            $sum[$c['status']]++;
            if ($c['status'] !== 'green') {
                $fixes[] = ['id' => $c['id'], 'label' => $c['label'], 'status' => $c['status'], 'fix' => $c['fix']];
            }
            if ($c['status'] === 'red') $red[] = $c['id'];
        }

        return [
            'ok'         => $sum['red'] === 0,
            'env'        => $env,
            'label'      => $env === 'cn' ? '国内环境' : '出海环境',
            'checked_at' => date('c'),
            'summary'    => $sum,
            'checks'     => $checks,
            'red'        => $red,
            'fixes'      => $fixes,
            'site_url'   => $siteUrl,
        ];
    }

    /** 保存最近一次体检结果（后台展示用） @param array<string,mixed> $run */
    function launch_preflight_save_last(array $run): bool
    {
        $file = invite_launch_dir() . '/preflight.json';
        $cur = json_read($file);
        if (($run['env'] ?? '') === 'all' && is_array($run['envs'] ?? null)) {
            foreach ($run['envs'] as $e => $r) $cur[(string)$e] = $r;
        } else {
            $cur[(string)($run['env'] ?? 'cn')] = $run;
        }
        $cur['updated_at'] = date('c');
        return json_write($file, $cur);
    }

    /** @return array<string,mixed>|null */
    function launch_preflight_last(string $env = 'cn'): ?array
    {
        $file = invite_launch_dir() . '/preflight.json';
        $raw = json_read($file);
        $row = $raw[$env] ?? null;
        return is_array($row) ? $row : null;
    }
}
