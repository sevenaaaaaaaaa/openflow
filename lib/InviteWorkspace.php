<?php
declare(strict_types=1);
/**
 * InviteWorkspace —— V5 邀请制自助开通流水线（Invite-to-Workspace）
 *
 * 后台一键生成带人群模板包预设的邀请码（INV-OPC-XXXX / INV-CREATOR-XXXX ...）；
 * 外部受邀者打开 /join.php?code=... → 30 秒创建自己的隔离工作空间
 * （WorkspaceTenancy + ProjectProfiles）→ 自动装配对应 Persona Pack 与演示数据 → 进入 V1 首胜引导。
 */

require_once __DIR__ . '/WorkspaceTenancy.php';
require_once __DIR__ . '/PersonaPacks.php';

if (!function_exists('invite_launch_dir')) {

    function invite_launch_dir(): string
    {
        return workspace_base_data_dir() . '/launch';
    }

    function invite_file(): string
    {
        return invite_launch_dir() . '/invites.json';
    }

    function invite_code_alphabet(): string
    {
        return 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    }

    function invite_normalize_code(string $code): string
    {
        return strtoupper(trim($code));
    }

    /** 读取邀请表 @return array<string,array<string,mixed>> */
    function invite_all(): array
    {
        $raw = json_read(invite_file());
        $invites = is_array($raw['invites'] ?? null) ? $raw['invites'] : [];
        $out = [];
        foreach ($invites as $code => $row) {
            if (is_array($row)) $out[invite_normalize_code((string)$code)] = $row;
        }
        return $out;
    }

    /** 写入邀请表（原子） @param array<string,array<string,mixed>> $invites */
    function invite_save_all(array $invites): bool
    {
        return json_write(invite_file(), ['invites' => $invites, 'updated_at' => date('c')]);
    }

    /**
     * 生成后台邀请码（前缀由人群模板包决定，如 INV-OPC-XXXX）
     *
     * @param array<string,mixed> $in
     * @return array{ok:bool,invite?:array<string,mixed>,link?:string,error?:string}
     */
    function invite_create(array $in): array
    {
        $pack = persona_pack_get((string)($in['persona_pack'] ?? $in['persona'] ?? ''));
        if ($pack === null) return ['ok' => false, 'error' => 'unknown_persona_pack'];
        $persona = (string)$pack['id'];
        $label = trim((string)($in['label'] ?? ''));
        if ($label === '') $label = $pack['name'] . ' 受邀伙伴';
        $email = strtolower(trim((string)($in['email'] ?? '')));
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return ['ok' => false, 'error' => 'invalid_email'];
        }
        $maxUses = max(1, min(1000, (int)($in['max_uses'] ?? 1)));
        $expiresDays = max(0, min(365, (int)($in['expires_days'] ?? 14)));
        $workspaceDays = array_key_exists('workspace_days', $in) ? max(0, min(3650, (int)$in['workspace_days'])) : 30;
        $createdBy = trim((string)($in['created_by'] ?? 'admin'));
        $now = time();
        $expiresAt = $expiresDays > 0 ? date('c', $now + $expiresDays * 86400) : '';

        $alphabet = invite_code_alphabet();
        $suffixLen = (int)($in['suffix_len'] ?? 4);
        if ($suffixLen < 4 || $suffixLen > 8) $suffixLen = 4;
        $tries = 0;
        $code = '';
        $invites = invite_all();
        do {
            $suffix = '';
            for ($i = 0; $i < $suffixLen; $i++) {
                $suffix .= $alphabet[random_int(0, strlen($alphabet) - 1)];
            }
            $code = 'INV-' . strtoupper((string)$pack['code']) . '-' . $suffix;
            $tries++;
        } while (isset($invites[$code]) && $tries < 50);
        if (isset($invites[$code])) return ['ok' => false, 'error' => 'code_collision'];

        $invite = [
            'code'         => $code,
            'persona_pack' => $persona,
            'persona_name' => (string)$pack['name'],
            'label'        => $label,
            'email'        => $email,
            'max_uses'     => $maxUses,
            'used_count'   => 0,
            'workspace_days' => $workspaceDays,
            'status'       => 'active',
            'expires_at'   => $expiresAt,
            'created_by'   => $createdBy,
            'created_at'   => date('c'),
            'used_by'      => [],
            'revoked_at'   => '',
        ];
        $res = function_exists('json_update')
            ? json_update(invite_file(), static function (array $cur) use ($invite): array {
                $all = is_array($cur['invites'] ?? null) ? $cur['invites'] : [];
                $all[$invite['code']] = $invite;
                return ['invites' => $all, 'updated_at' => date('c')];
            })
            : ['ok' => invite_save_all(array_merge($invites, [$code => $invite]))];
        if (empty($res['ok'])) return ['ok' => false, 'error' => 'invite_save_failed'];
        workspace_audit_log('invite_create', '', ['code' => $code, 'persona_pack' => $persona, 'email' => $email, 'workspace_days' => $workspaceDays], $createdBy);

        return ['ok' => true, 'invite' => $invite, 'link' => invite_link($code)];
    }

    /** 邀请链接（公开加入页 /join.php?code=...） */
    function invite_link(string $code): string
    {
        $code = invite_normalize_code($code);
        $path = '/join.php?code=' . rawurlencode($code);
        if (function_exists('of_abs_url')) return of_abs_url($path);
        $host = (string)($_SERVER['HTTP_HOST'] ?? 'localhost');
        return 'https://' . $host . $path;
    }

    /** 邀请邮件内容（HTML + 纯文本；不发送，供后台预览/测试） @return array<string,mixed> */
    function invite_email_preview(string $code): array
    {
        $code = invite_normalize_code($code);
        $inv = invite_get($code);
        if ($inv === null) return ['ok' => false, 'error' => 'invalid_invite_code'];
        $pack = persona_pack_get((string)($inv['persona_pack'] ?? ''));
        if ($pack === null) return ['ok' => false, 'error' => 'unknown_persona_pack'];
        $link = invite_link($code);
        $siteName = 'OpenFlow';
        $base = workspace_base_data_dir();
        $st = json_read($base . '/settings.json');
        if (!empty($st['site_name'])) $siteName = (string)$st['site_name'];
        $inviter = trim((string)($inv['created_by'] ?? ''));
        $wsDays = max(0, (int)($inv['workspace_days'] ?? 0));
        $invExp = (string)($inv['expires_at'] ?? '');
        $subject = '邀请你开通「' . (string)$pack['name'] . '」· 30 秒进入 ' . $siteName;
        $stepsHtml = '';
        $stepsText = '';
        foreach ((array)$pack['first_win'] as $i => $step) {
            if (!is_array($step)) continue;
            $stepsHtml .= '<li style="margin:0 0 6px"><strong>' . htmlspecialchars((string)($step['label'] ?? ''), ENT_QUOTES, 'UTF-8') . '</strong> — ' . htmlspecialchars((string)($step['hint'] ?? ''), ENT_QUOTES, 'UTF-8') . '</li>';
            $stepsText .= ($i + 1) . '. ' . (string)($step['label'] ?? '') . '：' . (string)($step['hint'] ?? '') . "\n";
        }
        $validityHtml = $wsDays > 0 ? ('工作空间独立有效期为开通后 ' . $wsDays . ' 天，可随时联系邀请人续期。') : '工作空间长期有效。';
        $expireHtml = $invExp !== '' ? ('本邀请链接有效期至 ' . htmlspecialchars($invExp, ENT_QUOTES, 'UTF-8') . '。') : '本邀请链接长期有效。';
        $html = '<div style="font-family:-apple-system,BlinkMacSystemFont,PingFang SC,Segoe UI,sans-serif;max-width:620px;margin:0 auto;color:#1a1625;line-height:1.7">'
            . '<h2 style="margin:0 0 8px">你收到一个「' . htmlspecialchars((string)$pack['name'], ENT_QUOTES, 'UTF-8') . '」邀请</h2>'
            . '<p style="color:#6b6580;margin:0 0 14px">' . htmlspecialchars((string)$pack['tagline'], ENT_QUOTES, 'UTF-8') . '</p>'
            . '<p>邀请码：<code style="background:#f2f0e8;padding:2px 6px;border-radius:5px">' . htmlspecialchars($code, ENT_QUOTES, 'UTF-8') . '</code></p>'
            . '<p><a href="' . htmlspecialchars($link, ENT_QUOTES, 'UTF-8') . '" style="display:inline-block;background:#1e1e1e;color:#ddff0e;padding:11px 18px;border-radius:10px;text-decoration:none;font-weight:700">30 秒开通我的工作空间 →</a></p>'
            . '<p style="color:#6b6580;font-size:13px">打开链接后填写称呼、邮箱与密码即可自动装配独立数据目录、演示数据与 5 分钟首胜引导。' . htmlspecialchars($validityHtml . $expireHtml, ENT_QUOTES, 'UTF-8') . '</p>'
            . '<h3 style="margin:18px 0 8px">你的 5 分钟首胜</h3><ol style="padding-left:20px">' . $stepsHtml . '</ol>'
            . '<p style="color:#8a8498;font-size:12px;margin-top:18px">如果按钮无法点击，请复制链接到浏览器：' . htmlspecialchars($link, ENT_QUOTES, 'UTF-8') . '</p>'
            . ($inviter !== '' ? '<p style="color:#8a8498;font-size:12px">邀请人：' . htmlspecialchars($inviter, ENT_QUOTES, 'UTF-8') . ' · ' . htmlspecialchars($siteName, ENT_QUOTES, 'UTF-8') . '</p>' : '')
            . '</div>';
        $text = '你收到「' . (string)$pack['name'] . '」邀请' . "\n\n"
            . (string)$pack['tagline'] . "\n\n"
            . '邀请码：' . $code . "\n"
            . '开通链接：' . $link . "\n"
            . $validityHtml . $expireHtml . "\n\n"
            . "你的 5 分钟首胜：\n" . $stepsText . "\n"
            . '—— ' . $siteName;
        return [
            'ok' => true,
            'code' => $code,
            'to' => (string)($inv['email'] ?? ''),
            'subject' => $subject,
            'html' => $html,
            'text' => $text,
            'link' => $link,
            'persona_name' => (string)$pack['name'],
        ];
    }

    /**
     * 发送邀请邮件（绑定邮箱必填；走统一透明投递 ae_deliver_message：有 SMTP 真发，未配置时入发件队列）
     *
     * @param array<string,mixed> $opts deliver callable 可注入测试桩（签名 fn(string $to,string $subject,string $html): bool）
     * @return array{ok:bool,error?:string,to?:string,delivery_mode?:string,invite?:array<string,mixed>}
     */
    function invite_send_email(string $code, array $opts = []): array
    {
        $code = invite_normalize_code($code);
        $inv = invite_get($code);
        if ($inv === null) return ['ok' => false, 'error' => 'invalid_invite_code'];
        $status = invite_compute_status($inv);
        if ($status !== 'active') return ['ok' => false, 'error' => 'invite_' . $status];
        $to = strtolower(trim((string)($inv['email'] ?? '')));
        if ($to === '' || !filter_var($to, FILTER_VALIDATE_EMAIL)) return ['ok' => false, 'error' => 'missing_invite_email'];
        $mail = invite_email_preview($code);
        if (empty($mail['ok'])) return ['ok' => false, 'error' => (string)($mail['error'] ?? 'mail_preview_failed')];
        $subject = (string)$mail['subject'];
        $html = (string)$mail['html'];
        $delivery = ['delivered' => false, 'delivery_mode' => 'outbox_queued'];
        if (isset($opts['deliver']) && is_callable($opts['deliver'])) {
            $sent = (bool)call_user_func($opts['deliver'], $to, $subject, $html);
            $delivery = ['delivered' => $sent, 'delivery_mode' => $sent ? 'mail_sent' : 'outbox_queued'];
        } else {
            require_once __DIR__ . '/ActionExecutor.php';
            if (function_exists('ae_deliver_message')) {
                $delivery = ae_deliver_message($to, $subject, $html, [
                    'type' => 'invite',
                    'invite_code' => $code,
                    'persona_pack' => (string)($inv['persona_pack'] ?? ''),
                ]);
            }
        }
        $mode = (string)($delivery['delivery_mode'] ?? 'outbox_queued');
        $now = date('c');
        $updated = null;
        if (function_exists('json_update')) {
            $res = json_update(invite_file(), static function (array $cur) use ($code, $mode, $now, &$updated): array {
                $all = is_array($cur['invites'] ?? null) ? $cur['invites'] : [];
                if (!isset($all[$code]) || !is_array($all[$code])) return $cur;
                $all[$code]['email_status'] = $mode;
                $all[$code]['email_last_sent_at'] = $now;
                if (empty($all[$code]['email_sent_at'])) $all[$code]['email_sent_at'] = $now;
                $all[$code]['email_sent_count'] = (int)($all[$code]['email_sent_count'] ?? 0) + 1;
                $updated = $all[$code];
                return ['invites' => $all, 'updated_at' => date('c')];
            });
            if (empty($res['ok'])) $updated = null;
        } else {
            $all = invite_all();
            if (isset($all[$code])) {
                $all[$code]['email_status'] = $mode;
                $all[$code]['email_last_sent_at'] = $now;
                if (empty($all[$code]['email_sent_at'])) $all[$code]['email_sent_at'] = $now;
                $all[$code]['email_sent_count'] = (int)($all[$code]['email_sent_count'] ?? 0) + 1;
                $updated = $all[$code];
                invite_save_all($all);
            }
        }
        workspace_audit_log('invite_send_email', '', ['code' => $code, 'to' => $to, 'delivery_mode' => $mode], (string)($opts['actor'] ?? ($_SESSION['admin_user'] ?? 'admin')));
        return ['ok' => true, 'to' => $to, 'delivery_mode' => $mode, 'delivered' => !empty($delivery['delivered']), 'invite' => $updated ?? $inv];
    }

    /** @return array<string,mixed>|null */
    function invite_get(string $code): ?array
    {
        $code = invite_normalize_code($code);
        if ($code === '') return null;
        $all = invite_all();
        return $all[$code] ?? null;
    }

    /**
     * 计算邀请码当前状态：active / used / expired / revoked
     *
     * @param array<string,mixed> $inv
     */
    function invite_compute_status(array $inv, ?int $nowTs = null): string
    {
        if (($inv['status'] ?? 'active') === 'revoked') return 'revoked';
        $now = $nowTs ?? time();
        if (!empty($inv['expires_at']) && strtotime((string)$inv['expires_at']) < $now) return 'expired';
        if ((int)($inv['used_count'] ?? 0) >= (int)($inv['max_uses'] ?? 1)) return 'used';
        if (($inv['status'] ?? 'active') !== 'active') return (string)$inv['status'];
        return 'active';
    }

    /** @return list<array<string,mixed>> 带运行时 status / remaining / link 的邀请码列表 */
    function invite_list(): array
    {
        $out = [];
        foreach (invite_all() as $code => $inv) {
            $status = invite_compute_status($inv);
            $inv['status_effective'] = $status;
            $inv['remaining_uses'] = max(0, (int)($inv['max_uses'] ?? 1) - (int)($inv['used_count'] ?? 0));
            $inv['link'] = invite_link($code);
            $out[] = $inv;
        }
        usort($out, static fn(array $a, array $b): int => strcmp((string)($b['created_at'] ?? ''), (string)($a['created_at'] ?? '')));
        return $out;
    }

    /**
     * @return array{ok:bool,invite?:array<string,mixed>,error?:string}
     */
    function invite_validate(string $code, ?int $nowTs = null): array
    {
        $inv = invite_get($code);
        if ($inv === null) return ['ok' => false, 'error' => 'invalid_invite_code'];
        $status = invite_compute_status($inv, $nowTs);
        if ($status === 'revoked') return ['ok' => false, 'error' => 'invite_revoked', 'invite' => $inv];
        if ($status === 'expired') return ['ok' => false, 'error' => 'invite_expired', 'invite' => $inv];
        if ($status === 'used') return ['ok' => false, 'error' => 'invite_exhausted', 'invite' => $inv];
        if ($status !== 'active') return ['ok' => false, 'error' => 'invite_unavailable', 'invite' => $inv];
        return ['ok' => true, 'invite' => $inv];
    }

    /** 撤销邀请码 @return array{ok:bool,error?:string} */
    function invite_revoke(string $code): array
    {
        $code = invite_normalize_code($code);
        $found = false;
        $res = function_exists('json_update')
            ? json_update(invite_file(), static function (array $cur) use ($code, &$found): array {
                $all = is_array($cur['invites'] ?? null) ? $cur['invites'] : [];
                if (!isset($all[$code])) return $cur;
                $all[$code]['status'] = 'revoked';
                $all[$code]['revoked_at'] = date('c');
                $found = true;
                return ['invites' => $all, 'updated_at' => date('c')];
            })
            : ['ok' => false, 'data' => []];
        if (empty($res['ok']) || !$found) return ['ok' => false, 'error' => 'invite_not_found'];
        workspace_audit_log('invite_revoke', '', ['code' => $code], (string)($_SESSION['admin_user'] ?? 'admin'));
        return ['ok' => true];
    }

    /** 原子占用一次邀请名额（先 claim 再建 workspace，避免并发超卖） */
    function invite_claim(string $code, ?int $nowTs = null): array
    {
        $code = invite_normalize_code($code);
        $claimed = null;
        $error = 'invalid_invite_code';
        $res = function_exists('json_update')
            ? json_update(invite_file(), static function (array $cur) use ($code, $nowTs, &$claimed, &$error): array {
                $all = is_array($cur['invites'] ?? null) ? $cur['invites'] : [];
                if (!isset($all[$code]) || !is_array($all[$code])) { $error = 'invalid_invite_code'; return $cur; }
                $inv = $all[$code];
                $status = invite_compute_status($inv, $nowTs);
                if ($status !== 'active') {
                    $error = match ($status) {
                        'revoked' => 'invite_revoked',
                        'expired' => 'invite_expired',
                        'used' => 'invite_exhausted',
                        default => 'invite_unavailable',
                    };
                    return $cur;
                }
                $all[$code]['used_count'] = (int)($inv['used_count'] ?? 0) + 1;
                if ($all[$code]['used_count'] >= (int)($inv['max_uses'] ?? 1)) {
                    $all[$code]['status'] = 'exhausted';
                }
                $claimed = $all[$code];
                $error = '';
                return ['invites' => $all, 'updated_at' => date('c')];
            })
            : ['ok' => false, 'data' => []];
        if (empty($res['ok'])) return ['ok' => false, 'error' => 'invite_claim_failed'];
        if (!is_array($claimed)) return ['ok' => false, 'error' => $error ?: 'invite_unavailable'];
        return ['ok' => true, 'invite' => $claimed];
    }

    /** 回滚一次邀请名额（workspace 创建失败时） */
    function invite_release_claim(string $code, string $email = ''): void
    {
        $code = invite_normalize_code($code);
        if (!function_exists('json_update')) return;
        json_update(invite_file(), static function (array $cur) use ($code, $email): array {
            $all = is_array($cur['invites'] ?? null) ? $cur['invites'] : [];
            if (!isset($all[$code])) return $cur;
            $all[$code]['used_count'] = max(0, (int)($all[$code]['used_count'] ?? 0) - 1);
            if (($all[$code]['status'] ?? '') === 'exhausted') $all[$code]['status'] = 'active';
            if ($email !== '' && is_array($all[$code]['used_by'] ?? null)) {
                $all[$code]['used_by'] = array_values(array_filter($all[$code]['used_by'], static fn($u): bool => strtolower((string)($u['email'] ?? '')) !== strtolower($email)));
            }
            return ['invites' => $all, 'updated_at' => date('c')];
        });
    }

    /** 公开邀请预览（给 /join.php 展示，不泄露内部配额与访问令牌） */
    function invite_public_preview(string $code): array
    {
        $v = invite_validate($code);
        if (empty($v['ok'])) {
            $map = [
                'invalid_invite_code' => '邀请码不存在，请核对后重试。',
                'invite_revoked' => '该邀请码已被撤销。',
                'invite_expired' => '该邀请码已过期，请联系邀请人重新生成。',
                'invite_exhausted' => '该邀请码的使用次数已用完。',
                'invite_unavailable' => '该邀请码当前不可用。',
            ];
            return ['ok' => false, 'error' => (string)($v['error'] ?? 'invalid_invite_code'), 'message' => $map[(string)($v['error'] ?? '')] ?? '邀请码不可用。'];
        }
        $inv = (array)$v['invite'];
        $pack = persona_pack_get((string)$inv['persona_pack']);
        if ($pack === null) return ['ok' => false, 'error' => 'unknown_persona_pack', 'message' => '邀请码绑定的人群包不存在。'];
        return [
            'ok'             => true,
            'code'           => (string)$inv['code'],
            'label'          => (string)($inv['label'] ?? ''),
            'persona_pack'   => (string)$pack['id'],
            'persona_name'   => (string)$pack['name'],
            'persona_emoji'  => (string)$pack['emoji'],
            'persona_tagline'=> (string)$pack['tagline'],
            'summary'        => (string)$pack['summary'],
            'first_win'      => (array)$pack['first_win'],
            'golden_journey' => (array)$pack['golden_journey'],
            'remaining_uses' => max(0, (int)($inv['max_uses'] ?? 1) - (int)($inv['used_count'] ?? 0)),
            'workspace_days' => max(0, (int)($inv['workspace_days'] ?? 0)),
        ];
    }

    /** 计算 workspace 隔离数据落点路径 */
    function invite_tenant_dir(string $workspaceId): string
    {
        return workspace_tenant_dir($workspaceId);
    }

    /** 递归复制目录（用于把 ProjectProfiles 档案同步到 tenant 隔离目录） */
    function invite_copy_dir(string $src, string $dst): bool
    {
        if (!is_dir($src)) return false;
        if (!is_dir($dst) && !@mkdir($dst, 0750, true)) return false;
        foreach (scandir($src) ?: [] as $item) {
            if ($item === '.' || $item === '..') continue;
            $from = $src . '/' . $item;
            $to = $dst . '/' . $item;
            if (is_dir($from)) {
                invite_copy_dir($from, $to);
            } elseif (is_file($from)) {
                @copy($from, $to);
                $perm = @fileperms($from);
                if ($perm !== false) @chmod($to, $perm & 0777);
            }
        }
        return true;
    }

    /**
     * 外部受邀者兑换邀请码：创建隔离工作空间 + 装配人群包与演示数据 + 进入首胜引导
     *
     * @param array<string,mixed> $in name / email / password / workspace_name / slug / owner_name
     * @return array{ok:bool,workspace?:array<string,mixed>,access_token?:string,redirect?:string,persona?:array<string,mixed>,demo?:array<string,mixed>,error?:string}
     */
    function invite_redeem(string $code, array $in): array
    {
        $code = invite_normalize_code($code);
        if ($code === '') return ['ok' => false, 'error' => 'missing_invite_code'];
        $ownerName = trim((string)($in['name'] ?? $in['owner_name'] ?? ''));
        $email = strtolower(trim((string)($in['email'] ?? '')));
        $password = (string)($in['password'] ?? '');
        if ($ownerName === '' || $email === '') return ['ok' => false, 'error' => 'missing_name_or_email'];
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) return ['ok' => false, 'error' => 'invalid_email'];
        if (strlen($password) < 8) return ['ok' => false, 'error' => 'password_too_short'];
        $workspaceName = trim((string)($in['workspace_name'] ?? ''));
        if ($workspaceName === '') $workspaceName = $ownerName . ' 的工作空间';
        if (mb_strlen($workspaceName) > 60) $workspaceName = mb_substr($workspaceName, 0, 60);

        $claim = invite_claim($code);
        if (empty($claim['ok'])) return ['ok' => false, 'error' => (string)($claim['error'] ?? 'invite_unavailable')];
        $inv = (array)$claim['invite'];
        $pack = persona_pack_get((string)$inv['persona_pack']);
        if ($pack === null) {
            invite_release_claim($code, $email);
            return ['ok' => false, 'error' => 'unknown_persona_pack'];
        }

        try {
            $passwordHash = password_hash($password, PASSWORD_DEFAULT);
        } catch (\Throwable $e) {
            invite_release_claim($code, $email);
            return ['ok' => false, 'error' => 'password_hash_failed'];
        }

        $wsDays = max(0, (int)($inv['workspace_days'] ?? 0));
        $wsExpiresAt = $wsDays > 0 ? date('c', time() + $wsDays * 86400) : '';
        $create = workspace_create([
            'name'                => $workspaceName,
            'slug'                => (string)($in['slug'] ?? ''),
            'owner_name'          => $ownerName,
            'owner_email'         => $email,
            'owner_username'      => $email,
            'owner_password_hash' => $passwordHash,
            'persona_pack'        => (string)$pack['id'],
            'invite_code'         => $code,
            'plan'                => 'invite_beta',
            'expires_at'          => $wsExpiresAt,
            'is_demo'             => !empty($in['is_demo']),
        ]);
        if (empty($create['ok'])) {
            invite_release_claim($code, $email);
            return ['ok' => false, 'error' => (string)($create['error'] ?? 'workspace_create_failed')];
        }
        $ws = (array)$create['workspace'];
        $wsId = (string)$ws['id'];
        $tenantDir = (string)$create['tenant_dir'];

        // 1) 人群包 + 演示数据装配到隔离 tenant 目录
        $seed = persona_pack_seed_tenant($wsId, (string)$pack['id'], array_merge($ws, ['owner_name' => $ownerName]), $tenantDir);
        if (empty($seed['ok'])) {
            workspace_set_status($wsId, 'suspended');
            invite_release_claim($code, $email);
            return ['ok' => false, 'error' => (string)($seed['error'] ?? 'persona_seed_failed')];
        }

        // 2) tenant 独立管理员账号（只存在自己隔离的 tenant/users.json）
        json_write($tenantDir . '/users.json', [
            $email => [
                'password_hash' => $passwordHash,
                'role'          => 'admin',
                'name'          => $ownerName,
                'email'         => $email,
                'workspace_id'  => $wsId,
                'created_at'    => date('c'),
            ],
        ]);

        // 3) 基于 ProjectProfiles 升级：创建独立项目档案并同步到 tenant（0600 凭据）
        try {
            require_once __DIR__ . '/ProjectProfiles.php';
            $langs = array_values(array_filter(array_map('trim', explode(',', (string)($pack['settings']['multilang_languages'] ?? 'zh-CN,en')))));
            $prof = project_profile_create([
                'id'           => $wsId,
                'name'         => $workspaceName,
                'tagline'      => (string)$pack['tagline'],
                'domain'       => (string)($in['domain'] ?? ''),
                'languages'    => $langs ?: ['zh', 'en'],
                'brand_voice'  => (string)$pack['tagline'],
                'workspace_id' => $wsId,
                'persona_pack' => (string)$pack['id'],
                'isolation'    => ['mode' => 'workspace', 'tenant' => 'workspaces/' . $wsId . '/tenant', 'workspace_id' => $wsId],
            ]);
            if (!empty($prof['ok'])) {
                project_profile_seed_playbooks($wsId, false);
                $playbookMd = (string)@file_get_contents($tenantDir . '/launch/persona-playbook.md');
                if ($playbookMd !== '') project_doc_save($wsId, 'persona-pack', $playbookMd);
                $srcProfile = project_profile_dir($wsId);
                $dstProfile = $tenantDir . '/profiles/' . $wsId;
                invite_copy_dir($srcProfile, $dstProfile);
                json_write($tenantDir . '/profiles/index.json', [
                    $wsId => [
                        'id'         => $wsId,
                        'name'       => $workspaceName,
                        'tagline'    => (string)$pack['tagline'],
                        'domain'     => (string)($in['domain'] ?? ''),
                        'cms_driver' => 'openflow_local',
                        'created_at' => date('c'),
                    ],
                ]);
                @chmod($tenantDir . '/profiles/' . $wsId . '/config.json', 0600);
            }
        } catch (\Throwable $e) {
            // 项目档案同步失败不阻塞开通（tenant 核心已就绪）
        }

        // 4) 写入 workspace 邀请使用记录 + 演示摘要
        $demo = json_read($tenantDir . '/launch/demo.json');
        workspace_update($wsId, ['meta' => ['demo' => [
            'articles' => (int)($demo['articles'] ?? 0),
            'leads' => (int)($demo['leads'] ?? 0),
            'landing_page' => (string)($demo['landing_page']['slug'] ?? ''),
        ]]]);
        $invites = invite_all();
        if (isset($invites[$code])) {
            if (!is_array($invites[$code]['used_by'] ?? null)) $invites[$code]['used_by'] = [];
            $invites[$code]['used_by'][] = ['email' => $email, 'workspace_id' => $wsId, 'at' => date('c')];
            invite_save_all($invites);
        }

        // 5) 签发会话访问令牌（仅哈希落盘）
        $tok = workspace_issue_session_token($wsId);
        if (empty($tok['ok'])) {
            return ['ok' => false, 'error' => (string)($tok['error'] ?? 'token_issue_failed')];
        }

        // 6) 漏斗第一环：注册激活（写 base/launch/telemetry.json，不随 workspace 切换丢失）
        try {
            require_once __DIR__ . '/LaunchTelemetry.php';
            launch_telemetry_track($wsId, 'activated', [
                'persona' => (string)$pack['id'],
                'invite_code' => $code,
                'source' => !empty($in['is_demo']) ? 'demo' : 'invite',
            ]);
        } catch (\Throwable $e) {}

        workspace_audit_log('invite_redeem', $wsId, [
            'invite_code' => $code,
            'persona_pack' => (string)$pack['id'],
            'email' => $email,
            'expires_at' => $wsExpiresAt,
        ], $email);
        $fresh = workspace_get($wsId) ?? $ws;
        unset($fresh['access_token_hash']);
        return [
            'ok'           => true,
            'workspace'    => $fresh,
            'access_token' => (string)$tok['token'],
            'persona'      => [
                'id' => (string)$pack['id'], 'name' => (string)$pack['name'], 'emoji' => (string)$pack['emoji'],
                'tagline' => (string)$pack['tagline'],
            ],
            'demo'         => $demo,
            'redirect'     => '/onboarding?welcome=1',
            'onboarding_url' => '/onboarding?welcome=1',
        ];
    }

    /** 邀请 / 工作空间统计（后台概览用） */
    function invite_stats(): array
    {
        $invites = invite_list();
        $invCounts = ['active' => 0, 'used' => 0, 'expired' => 0, 'revoked' => 0];
        foreach ($invites as $inv) {
            $s = (string)($inv['status_effective'] ?? 'active');
            if (!isset($invCounts[$s])) $s = 'active';
            $invCounts[$s]++;
        }
        $ws = workspace_list();
        $wsStatus = ['active' => 0, 'suspended' => 0, 'archived' => 0];
        foreach ($ws as $w) {
            $s = (string)($w['status'] ?? 'active');
            if (!isset($wsStatus[$s])) $s = 'active';
            $wsStatus[$s]++;
        }
        return [
            'invites_total'    => count($invites),
            'invites_active'   => $invCounts['active'],
            'invites_used'     => $invCounts['used'],
            'invites_expired'  => $invCounts['expired'],
            'invites_revoked'  => $invCounts['revoked'],
            'workspaces_total' => count($ws),
            'workspaces_active'=> $wsStatus['active'],
            'workspaces_suspended' => $wsStatus['suspended'],
            'by_persona'       => workspace_count_by_persona(),
        ];
    }
}
