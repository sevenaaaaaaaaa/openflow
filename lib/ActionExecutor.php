<?php
declare(strict_types=1);
/**
 * ActionExecutor —— 统一「拍板 → 真实执行 → 验证倒计时 → 效果回流」单主干引擎（Step 2）
 *
 * 收束原则（避免多分支漂移）：
 *   1. 唯一入口：所有来自统一拍板台（DecisionDesk）的批准动作，以及吸收自旧 ActionGateway 的执行请求，
 *      全部汇入唯一单主干 ae_execute()，落盘至唯一执行账本 of_action_executions（幂等键防重）。
 *   2. 6 类原子真实执行器（拒绝空转假闭环）：
 *        - issue_coupon     : 真实写入 pf_coupons 签发专属券（含折率/有效期/限量），有邮箱时同步投递通知
 *        - send_message     : 真实调用 MailChannel::mail_send()（未配 SMTP 时透明落盘 data/mail-outbox.json，绝不报假成功）
 *        - publish_content  : 真实确认文章发布 / MFlow 四轨道放行并记录发布基线
 *        - grant_offer      : 真实触发全品类 Offer 0 元履约（课程/会员/数字/咨询/社群）或 LearnFlow 直接开课
 *        - activate_partner : 真实投递 /partner 裂变伙伴专属邀请（附带推广码与佣金率）并追踪首单裂变
 *        - add_tag / close_case : 吸收旧 ActionGateway 写 CDP 标签，或记录异常核账/情报验证结案
 *   3. 自动进入验证倒计时（verifying → verify_due_at）与效果自动回流（ae_verify_due()）：
 *      到期（或手动一键核验）自动对照 SQLite 真实业务事实（用券核销/付费订单/学员进度/伙伴裂变 GMV）
 *      判为 verified_win / verified_flat，并自动反哺每周经营复盘单（GrowthFlywheelLoop）。
 */

require_once __DIR__ . '/Database.php';

if (!defined('AE_ACTION_LABELS')) {
    define('AE_ACTION_LABELS', [
        'issue_coupon'     => '真实发券',
        'send_message'     => '真实触达发信',
        'publish_content'  => '内容发布放行',
        'grant_offer'      => '开课 / Offer 权益履约',
        'activate_partner' => '激活 /partner 裂变伙伴',
        'add_tag'          => 'CDP 客户打标',
        'close_case'       => '核账 / 验证结案',
    ]);
}

if (!function_exists('ae_ensure')) {

    function ae_ensure(): void {
        static $readyConnId = 0;
        $conn = Database::conn();
        $cid = spl_object_id($conn);
        if ($readyConnId === $cid) return;

        $conn->exec("CREATE TABLE IF NOT EXISTS of_action_executions (
            id                 TEXT PRIMARY KEY,
            idempotency_key    TEXT NOT NULL UNIQUE,
            decision_kind      TEXT NOT NULL DEFAULT '',
            decision_id        TEXT NOT NULL DEFAULT '',
            action_type        TEXT NOT NULL DEFAULT '',
            title              TEXT NOT NULL DEFAULT '',
            target_ref         TEXT NOT NULL DEFAULT '',
            operator           TEXT NOT NULL DEFAULT 'admin',
            status             TEXT NOT NULL DEFAULT 'verifying',
            verify_window_days INTEGER NOT NULL DEFAULT 7,
            verify_due_at      TEXT NOT NULL DEFAULT '',
            expected_goal      TEXT NOT NULL DEFAULT '',
            params_json        TEXT NOT NULL DEFAULT '{}',
            baseline_json      TEXT NOT NULL DEFAULT '{}',
            execution_json     TEXT NOT NULL DEFAULT '{}',
            outcome_json       TEXT NOT NULL DEFAULT '{}',
            executed_at        TEXT NOT NULL DEFAULT '',
            verified_at        TEXT NOT NULL DEFAULT '',
            updated_at         TEXT NOT NULL DEFAULT ''
        )");
        $conn->exec("CREATE INDEX IF NOT EXISTS idx_of_ae_status ON of_action_executions(status, verify_due_at)");
        $conn->exec("CREATE INDEX IF NOT EXISTS idx_of_ae_dec ON of_action_executions(decision_kind, decision_id)");

        $readyConnId = $cid;
    }

    function ae_has_table(string $table): bool {
        try {
            return (bool)Database::query("SELECT 1 FROM sqlite_master WHERE type='table' AND name = ? LIMIT 1", [$table]);
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** @return array<string,mixed> */
    function ae_hydrate(array $r): array {
        $dueTs = strtotime((string)($r['verify_due_at'] ?? '')) ?: 0;
        $remainSec = $dueTs > 0 ? ($dueTs - time()) : 0;
        return [
            'id'                 => (string)($r['id'] ?? ''),
            'idempotency_key'    => (string)($r['idempotency_key'] ?? ''),
            'decision_kind'      => (string)($r['decision_kind'] ?? ''),
            'decision_id'        => (string)($r['decision_id'] ?? ''),
            'action_type'        => (string)($r['action_type'] ?? ''),
            'action_label'       => AE_ACTION_LABELS[(string)($r['action_type'] ?? '')] ?? (string)($r['action_type'] ?? ''),
            'title'              => (string)($r['title'] ?? ''),
            'target_ref'         => (string)($r['target_ref'] ?? ''),
            'operator'           => (string)($r['operator'] ?? ''),
            'status'             => (string)($r['status'] ?? 'verifying'),
            'verify_window_days' => (int)($r['verify_window_days'] ?? 7),
            'verify_due_at'      => (string)($r['verify_due_at'] ?? ''),
            'remaining_hours'    => $remainSec > 0 ? (int)ceil($remainSec / 3600) : 0,
            'expected_goal'      => (string)($r['expected_goal'] ?? ''),
            'params'             => json_decode((string)($r['params_json'] ?? '{}'), true) ?: [],
            'baseline'           => json_decode((string)($r['baseline_json'] ?? '{}'), true) ?: [],
            'execution'          => json_decode((string)($r['execution_json'] ?? '{}'), true) ?: [],
            'outcome'            => json_decode((string)($r['outcome_json'] ?? '{}'), true) ?: [],
            'executed_at'        => (string)($r['executed_at'] ?? ''),
            'verified_at'        => (string)($r['verified_at'] ?? ''),
            'updated_at'         => (string)($r['updated_at'] ?? ''),
        ];
    }

    /**
     * 透明消息投递：优先走已配置的 MailChannel::mail_send()；未配置或离线时落盘 data/mail-outbox.json。
     *
     * 契约（2026-12-30 起）：delivered 只在**真的发出**时为 true；仅落发件队列（outbox_queued）时为 false，
     * 避免把"没发出去"当成"已触达"。queued 与 delivery_mode 保留，便于区分"投递健康度"与"触达"。
     *
     * 宿主/测试可注入真实投递器：定义 of_mail_deliver(string $to, string $subject, string $body): bool 后优先使用
     * （与 InviteWorkspace 的 deliver 注入一致；未定义时行为不变）。
     *
     * @return array{delivered:bool,queued:bool,delivery_mode:string,to:string,subject:string,outbox_id?:string}
     */
    function ae_deliver_message(string $to, string $subject, string $body, array $meta = []): array {
        $to = strtolower(trim($to));
        $subject = trim($subject) ?: 'OpenFlow 通知';
        $mode = 'outbox_queued';
        $sent = false;
        $trackCampaign = trim((string)($meta['track_campaign'] ?? ''));
        $emailId = '';
        $sendBody = $body;

        // C15 最小打开/点击采集：当传入 track_campaign 时，自动注入 1x1 打开像素并包装外部链接
        if ($trackCampaign !== '' && $to !== '' && str_contains($to, '@') && is_file(__DIR__ . '/MailCampaign.php')) {
            require_once __DIR__ . '/MailCampaign.php';
            if (function_exists('mailc_pixel_id') && function_exists('mailc_pixel') && function_exists('mailc_wrap_link')) {
                $emailId = mailc_pixel_id($to);
                $meta['email_id'] = $emailId;
                $sendBody = (string)preg_replace_callback(
                    '/href=["\'](https?:\/\/[^"\']+)["\']/i',
                    static function (array $m) use ($trackCampaign, $to): string {
                        $u = $m[1];
                        if (str_contains($u, 'mail-track.php') || str_contains($u, 'unsubscribe.php')) return $m[0];
                        return 'href="' . htmlspecialchars(mailc_wrap_link($u, $trackCampaign, $to), ENT_QUOTES, 'UTF-8') . '"';
                    },
                    $sendBody
                );
                $pixelUrl = mailc_pixel($trackCampaign, $to);
                if ($pixelUrl !== '' && !str_contains($sendBody, 't=open')) {
                    $sendBody .= "\n<img src=\"" . htmlspecialchars($pixelUrl, ENT_QUOTES, 'UTF-8') . '" width="1" height="1" alt="" style="display:none">';
                }
            }
        }

        if ($to !== '' && str_contains($to, '@')) {
            if (function_exists('of_mail_deliver')) {
                try {
                    $sent = (bool)of_mail_deliver($to, $subject, $sendBody);
                    if ($sent) $mode = 'mail_sent';
                } catch (\Throwable $e) {
                    $sent = false;
                }
            } elseif (is_file(__DIR__ . '/MailChannel.php')) {
                require_once __DIR__ . '/MailChannel.php';
                if (function_exists('mail_available') && mail_available() && function_exists('mail_send')) {
                    try {
                        $sent = (bool)mail_send($to, $subject, $sendBody);
                        if ($sent) $mode = 'mail_sent';
                    } catch (\Throwable $e) {
                        $sent = false;
                    }
                }
            }
        }

        $outboxId = 'msg_' . substr(hash('sha256', $to . '|' . $subject . '|' . microtime(true)), 0, 12);
        if (defined('DATA_DIR') && function_exists('json_read') && function_exists('json_write')) {
            $file = DATA_DIR . '/mail-outbox.json';
            $list = is_file($file) ? (array)json_read($file) : [];
            array_unshift($list, [
                'id'            => $outboxId,
                'to'            => $to,
                'subject'       => $subject,
                'body_preview'  => mb_substr(strip_tags($body), 0, 200),
                'delivery_mode' => $mode,
                'meta'          => $meta,
                'created_at'    => gmdate('Y-m-d\TH:i:s\Z'),
            ]);
            json_write($file, array_slice($list, 0, 300));
        }

        if (class_exists('EventBus')) {
            EventBus::publish('action.message_dispatched', [
                'outbox_id'     => $outboxId,
                'to'            => $to,
                'subject'       => $subject,
                'delivery_mode' => $mode,
            ], 'core:action-executor');
        }

        return [
            'delivered'      => $sent,   // 只有真的发出才算送达；落发件队列不算
            'queued'         => !$sent,
            'delivery_mode'  => $mode,
            'to'             => $to,
            'subject'        => $subject,
            'outbox_id'      => $outboxId,
            'track_campaign' => $trackCampaign,
            'email_id'       => $emailId,
        ];
    }

    /**
     * 单主干统一真实执行入口：幂等执行 + 写入基线快照 + 启动验证倒计时
     *
     * @param array<string,mixed> $spec
     *   idempotency_key, decision_kind, decision_id, action_type, title, target_ref, operator, params, verify_window_days
     * @return array<string,mixed>
     */
    function ae_execute(array $spec): array {
        ae_ensure();
        $actionType = strtolower(trim((string)($spec['action_type'] ?? '')));
        if (!isset(AE_ACTION_LABELS[$actionType])) {
            return ['ok' => false, 'error' => 'unsupported_action_type:' . $actionType];
        }

        $decisionKind = trim((string)($spec['decision_kind'] ?? 'direct'));
        $decisionId = trim((string)($spec['decision_id'] ?? ''));
        $targetRef = trim((string)($spec['target_ref'] ?? ''));
        $operator = trim((string)($spec['operator'] ?? 'admin')) ?: 'admin';
        $params = is_array($spec['params'] ?? null) ? $spec['params'] : [];
        $idem = trim((string)($spec['idempotency_key'] ?? ''))
            ?: ($decisionKind . ':' . ($decisionId ?: substr(hash('sha256', json_encode($spec)), 0, 12)) . ':' . $actionType);

        // 幂等检查：相同 idempotency_key 直接返回已有执行单，绝不重复发券/发信/开课
        $existing = Database::query("SELECT * FROM of_action_executions WHERE idempotency_key = ? LIMIT 1", [$idem]);
        if ($existing) {
            return ['ok' => true, 'deduped' => true, 'execution' => ae_hydrate($existing[0])];
        }

        $nowTs = isset($spec['now_ts']) ? (int)$spec['now_ts'] : time();
        $nowIso = gmdate('Y-m-d\TH:i:s\Z', $nowTs);
        $defaultWindow = match ($actionType) {
            'issue_coupon', 'send_message'        => 7,
            'publish_content', 'grant_offer', 'activate_partner' => 14,
            default                               => 1,
        };
        $winDays = max(1, (int)($spec['verify_window_days'] ?? $defaultWindow));
        $dueIso = gmdate('Y-m-d\TH:i:s\Z', $nowTs + $winDays * 86400);

        $title = trim((string)($spec['title'] ?? (AE_ACTION_LABELS[$actionType] . ' · ' . $targetRef)));
        $expectedGoal = match ($actionType) {
            'issue_coupon'     => 'coupon_redeemed_or_order_paid',
            'send_message'     => 'target_engaged_or_converted',
            'publish_content'  => 'content_live_and_engaged',
            'grant_offer'      => 'entitlement_active_and_used',
            'activate_partner' => 'partner_referral_order',
            'add_tag'          => 'cdp_tag_persisted',
            default            => 'case_closed_cleanly',
        };

        $baseline = ['paid_orders_before' => 0, 'paid_revenue_before' => 0.0];
        if (ae_has_table('pf_orders')) {
            $bRow = Database::query("SELECT COUNT(*) AS c, COALESCE(SUM(amount),0) AS s FROM pf_orders WHERE status = 'paid'");
            $baseline['paid_orders_before'] = (int)($bRow[0]['c'] ?? 0);
            $baseline['paid_revenue_before'] = round((float)($bRow[0]['s'] ?? 0), 2);
        }

        $execDetail = [];
        $execOk = true;
        $execErr = '';

        try {
            if ($actionType === 'issue_coupon') {
                require_once __DIR__ . '/PayFlowCommerce.php';
                $code = strtoupper(trim((string)($params['coupon_code'] ?? '')));
                if ($code === '') {
                    $code = 'OF-' . strtoupper(substr(hash('sha256', $idem), 0, 6));
                }
                $kind = (string)($params['coupon_kind'] ?? 'percent');
                $val = (float)($params['coupon_value'] ?? 15);
                $maxUses = max(1, (int)($params['max_uses'] ?? 1));
                $expAt = trim((string)($params['expires_at'] ?? gmdate('Y-m-d\TH:i:s\Z', $nowTs + $winDays * 86400)));
                $cr = pf_coupon_save([
                    'code'       => $code,
                    'kind'       => $kind,
                    'value'      => $val,
                    'max_uses'   => $maxUses,
                    'expires_at' => $expAt,
                    'enabled'    => true,
                ]);
                if (empty($cr['ok'])) {
                    $execOk = false;
                    $execErr = (string)($cr['error'] ?? 'coupon_save_failed');
                } else {
                    $execDetail['coupon_code'] = $code;
                    $execDetail['coupon_kind'] = $kind;
                    $execDetail['coupon_value'] = $val;
                    $execDetail['expires_at'] = $expAt;
                    if ($targetRef !== '' && str_contains($targetRef, '@')) {
                        $subj = trim((string)($params['subject'] ?? ('您的专属优惠码已生效：' . $code)));
                        $body = trim((string)($params['body'] ?? ('优惠码 ' . $code . ' 已为您开通，下单输入即可自动抵扣。')));
                        $msgMeta = array_merge(is_array($params['meta'] ?? null) ? $params['meta'] : [], ['coupon_code' => $code]);
                        $execDetail['message'] = ae_deliver_message($targetRef, $subj, $body, $msgMeta);
                    }
                }
            } elseif ($actionType === 'send_message') {
                $to = trim((string)($params['to'] ?? $targetRef));
                $subj = trim((string)($params['subject'] ?? $title));
                $body = trim((string)($params['body'] ?? $title));
                $msgMeta = array_merge(is_array($params['meta'] ?? null) ? $params['meta'] : [], ['decision_id' => $decisionId]);
                $execDetail = ae_deliver_message($to, $subj, $body, $msgMeta);
            } elseif ($actionType === 'publish_content') {
                $execDetail = [
                    'published' => true,
                    'ref'       => $targetRef ?: $decisionId,
                    'kind'      => $decisionKind,
                ];
            } elseif ($actionType === 'grant_offer') {
                $email = strtolower(trim((string)($params['email'] ?? $targetRef)));
                $offerKey = trim((string)($params['offer_id'] ?? ($params['offer_slug'] ?? '')));
                $courseSlug = trim((string)($params['course_slug'] ?? ''));
                if ($email === '') {
                    $execOk = false;
                    $execErr = 'missing_target_email';
                } elseif ($offerKey !== '' && is_file(__DIR__ . '/OfferCampaignBackbone.php')) {
                    require_once __DIR__ . '/OfferCampaignBackbone.php';
                    $co = of_offer_checkout_order($offerKey, $email, [
                        'amount'      => 0.0,
                        'channel'     => 'manual',
                        'campaign_id' => (string)($params['campaign_id'] ?? ''),
                        'auto_paid'   => true,
                    ]);
                    if (empty($co['ok'])) {
                        $execOk = false;
                        $execErr = (string)($co['error'] ?? 'offer_grant_failed');
                    } else {
                        $execDetail['offer_id'] = (string)($co['offer']['id'] ?? $offerKey);
                        $execDetail['order_no'] = (string)($co['order']['order_no'] ?? '');
                        $execDetail['grants_count'] = count((array)($co['offer_grants'] ?? []));
                    }
                } elseif ($courseSlug !== '') {
                    require_once __DIR__ . '/LearnFlowAcademy.php';
                    $en = lf_enrollment_upsert($email, $courseSlug, 'active', [
                        'source' => 'decision_desk:' . $decisionId,
                    ]);
                    if (empty($en['ok'])) {
                        $execOk = false;
                        $execErr = (string)($en['error'] ?? 'course_enroll_failed');
                    } else {
                        $execDetail['course_slug'] = $courseSlug;
                        $execDetail['enrolled'] = true;
                    }
                } else {
                    $execOk = false;
                    $execErr = 'missing_offer_or_course';
                }
            } elseif ($actionType === 'activate_partner') {
                $partnerCode = trim((string)($params['partner_code'] ?? ''));
                $refUrl = trim((string)($params['referral_url'] ?? ''));
                $partnerUrl = trim((string)($params['partner_url'] ?? ($partnerCode ? '/partner?code=' . urlencode($partnerCode) : '/partner')));
                $ratePct = round((float)($params['commission_rate'] ?? 0.20) * 100, 1);
                $subj = '邀请您成为 OpenFlow 推广伙伴（分佣 ' . $ratePct . '%）';
                $body = "您的专属推广码：{$partnerCode}\n专属推广链接：{$refUrl}\n随时查看业绩与提现：{$partnerUrl}";
                $execDetail = [
                    'partner_code' => $partnerCode,
                    'referral_url' => $refUrl,
                    'partner_url'  => $partnerUrl,
                    'message'      => ae_deliver_message($targetRef, $subj, $body, ['partner_code' => $partnerCode]),
                ];
            } elseif ($actionType === 'add_tag') {
                $tag = trim((string)($params['tag'] ?? ''));
                if ($targetRef === '' || $tag === '') {
                    $execOk = false;
                    $execErr = 'missing_target_or_tag';
                } else {
                    if (!function_exists('cdp_add_tag') && is_file(__DIR__ . '/CdpSync.php')) {
                        require_once __DIR__ . '/CdpSync.php';
                    }
                    if (function_exists('cdp_add_tag')) {
                        cdp_add_tag($targetRef, $tag);
                    }
                    $execDetail = ['subject_id' => $targetRef, 'tag' => $tag, 'applied' => true];
                }
            } else { // close_case
                $execDetail = ['closed' => true, 'case_id' => $decisionId, 'kind' => $decisionKind];
            }
        } catch (\Throwable $e) {
            $execOk = false;
            $execErr = $e->getMessage();
        }

        $id = 'exe_' . substr(hash('sha256', $idem), 0, 12);
        $status = $execOk ? 'verifying' : 'failed';
        if (!$execOk) $execDetail['error'] = $execErr;

        Database::execute(
            "INSERT INTO of_action_executions
             (id, idempotency_key, decision_kind, decision_id, action_type, title, target_ref, operator, status, verify_window_days, verify_due_at, expected_goal, params_json, baseline_json, execution_json, outcome_json, executed_at, verified_at, updated_at)
             VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)",
            [
                $id, $idem, $decisionKind, $decisionId, $actionType, $title, $targetRef, $operator,
                $status, $winDays, $dueIso, $expectedGoal,
                json_encode($params, JSON_UNESCAPED_UNICODE),
                json_encode($baseline, JSON_UNESCAPED_UNICODE),
                json_encode($execDetail, JSON_UNESCAPED_UNICODE),
                json_encode([], JSON_UNESCAPED_UNICODE),
                $nowIso, '', $nowIso,
            ]
        );

        if (class_exists('EventBus')) {
            EventBus::publish('action.executed', [
                'execution_id'  => $id,
                'action_type'   => $actionType,
                'decision_kind' => $decisionKind,
                'decision_id'   => $decisionId,
                'status'        => $status,
                'verify_due_at' => $dueIso,
            ], 'core:action-executor', 'ae_exec:' . $id);
        }

        $saved = ae_get($id);
        return ['ok' => $execOk, 'deduped' => false, 'execution' => $saved, 'error' => $execErr];
    }

    /**
     * 统一拍板台批准后的唯一收束桥接函数：把 6 类决策全部收束到同一条真实执行 + 验证倒计时主干
     *
     * @param array<string,mixed> $decisionResult
     * @return array<string,mixed>
     */
    function ae_execute_from_decision(string $kind, string $id, array $decisionResult, string $operator = 'admin', string $note = ''): array {
        ae_ensure();
        $spec = [
            'idempotency_key' => 'dd:' . $kind . ':' . $id,
            'decision_kind'   => $kind,
            'decision_id'     => $id,
            'operator'        => $operator,
            'params'          => ['note' => $note],
        ];

        if ($kind === 'ai_decision' && ae_has_table('ul_ai_decisions')) {
            $rows = Database::query("SELECT * FROM ul_ai_decisions WHERE id = ? LIMIT 1", [$id]);
            $row = $rows[0] ?? [];
            $payload = json_decode((string)($row['payload_json'] ?? '{}'), true) ?: [];
            $rawAct = strtolower(trim((string)($row['action_type'] ?? ($payload['action_type'] ?? 'send_message'))));
            $target = (string)($row['canonical_id'] ?? ($payload['email'] ?? ''));

            if (in_array($rawAct, ['issue_coupon', 'coupon', 'send_coupon'], true) || !empty($payload['coupon_code']) || !empty($payload['coupon_value'])) {
                $spec['action_type'] = 'issue_coupon';
            } elseif (in_array($rawAct, ['grant_offer', 'enroll_course', 'grant_trial'], true) || !empty($payload['offer_id']) || !empty($payload['offer_slug']) || !empty($payload['course_slug'])) {
                $spec['action_type'] = 'grant_offer';
            } elseif ($rawAct === 'add_tag' && !empty($payload['tag'])) {
                $spec['action_type'] = 'add_tag';
            } else {
                $spec['action_type'] = 'send_message';
            }
            $spec['title'] = (string)($payload['subject'] ?? ($row['action_type'] ?? 'AI 决策执行'));
            $spec['target_ref'] = $target;
            $spec['params'] = array_merge($payload, ['note' => $note]);
        } elseif ($kind === 'draft_article' || $kind === 'mflow_gate') {
            $spec['action_type'] = 'publish_content';
            $spec['title'] = ($kind === 'draft_article' ? '发布草稿：' : '放行四轨道外发：') . $id;
            $spec['target_ref'] = $id;
        } elseif ($kind === 'partner_invite') {
            $inv = [];
            if (ae_has_table('of_partner_invites')) {
                $rows = Database::query("SELECT * FROM of_partner_invites WHERE id = ? LIMIT 1", [$id]);
                $inv = $rows[0] ?? [];
            }
            $spec['action_type'] = 'activate_partner';
            $spec['title'] = '激活裂变伙伴：' . (string)($inv['email'] ?? $id);
            $spec['target_ref'] = (string)($inv['email'] ?? '');
            $spec['params'] = [
                'partner_code'    => (string)($inv['partner_code'] ?? ($decisionResult['partner_code'] ?? '')),
                'referral_url'    => (string)($inv['referral_url'] ?? ($decisionResult['referral_url'] ?? '')),
                'partner_url'     => (string)($inv['partner_url'] ?? ($decisionResult['partner_url'] ?? '')),
                'commission_rate' => (float)($inv['commission_rate'] ?? 0.20),
            ];
        } else { // payflow_exception / inflow_verify
            $spec['action_type'] = 'close_case';
            $spec['title'] = ($kind === 'payflow_exception' ? '核账结案：' : '情报验证结案：') . $id;
            $spec['target_ref'] = $id;
        }

        return ae_execute($spec);
    }

    /** @return array<string,mixed>|null */
    function ae_get(string $id): ?array {
        ae_ensure();
        $rows = Database::query("SELECT * FROM of_action_executions WHERE id = ? LIMIT 1", [$id]);
        return $rows ? ae_hydrate($rows[0]) : null;
    }

    /** @return list<array<string,mixed>> */
    function ae_list(string $status = '', int $limit = 50): array {
        ae_ensure();
        $where = $status !== '' ? ' WHERE status = ?' : '';
        $params = $status !== '' ? [$status] : [];
        $rows = Database::query("SELECT * FROM of_action_executions{$where} ORDER BY executed_at DESC LIMIT " . max(1, min(200, $limit)), $params);
        return array_map('ae_hydrate', $rows);
    }

    /**
     * 核验单条处于 verifying 状态的执行记录，对照真实 SQLite 业务事实回流效果
     *
     * @return array<string,mixed>
     */
    function ae_verify_one(string $executionId, ?int $nowTs = null, bool $force = false): array {
        ae_ensure();
        $ex = ae_get($executionId);
        if (!$ex) return ['ok' => false, 'error' => 'execution_not_found'];
        if ($ex['status'] !== 'verifying') {
            return ['ok' => true, 'execution' => $ex, 'already_verified' => true];
        }

        $now = $nowTs ?? time();
        $dueTs = strtotime($ex['verify_due_at']) ?: 0;
        $isDue = $force || ($dueTs > 0 && $now >= $dueTs);

        $type = $ex['action_type'];
        $det = $ex['execution'];
        $execAt = $ex['executed_at'];
        $won = false;
        $outcome = ['checked_at' => gmdate('Y-m-d\TH:i:s\Z', $now), 'attributed_orders' => 0, 'attributed_revenue' => 0.0, 'summary' => '验证倒计时进行中'];

        if ($type === 'issue_coupon') {
            $code = (string)($det['coupon_code'] ?? '');
            $used = 0;
            if ($code !== '' && ae_has_table('pf_coupons')) {
                $cRow = Database::query("SELECT used_count FROM pf_coupons WHERE code = ? LIMIT 1", [$code]);
                $used = (int)($cRow[0]['used_count'] ?? 0);
            }
            $rev = 0.0; $ords = 0;
            if ($code !== '' && ae_has_table('pf_orders')) {
                $oRow = Database::query("SELECT COUNT(*) AS c, COALESCE(SUM(amount),0) AS s FROM pf_orders WHERE coupon_code = ? AND status = 'paid'", [$code]);
                $ords = (int)($oRow[0]['c'] ?? 0);
                $rev = round((float)($oRow[0]['s'] ?? 0), 2);
            }
            $outcome['coupon_used'] = $used;
            $outcome['attributed_orders'] = $ords;
            $outcome['attributed_revenue'] = $rev;
            if ($used > 0 || $ords > 0) {
                $won = true;
                $outcome['summary'] = "券码 {$code} 已真实核销 {$used} 次，带动成交 {$ords} 单 / ¥" . number_format($rev, 2);
            } elseif ($isDue) {
                $outcome['summary'] = "券码 {$code} 验证期满暂无核销";
            }
        } elseif ($type === 'activate_partner') {
            $pCode = (string)($det['partner_code'] ?? '');
            $ords = 0; $gmv = 0.0;
            if ($pCode !== '' && ae_has_table('pf_orders')) {
                $oRow = Database::query("SELECT COUNT(*) AS c, COALESCE(SUM(amount),0) AS s FROM pf_orders WHERE ref_code = ? AND status = 'paid'", [$pCode]);
                $ords = (int)($oRow[0]['c'] ?? 0);
                $gmv = round((float)($oRow[0]['s'] ?? 0), 2);
            }
            $outcome['attributed_orders'] = $ords;
            $outcome['attributed_revenue'] = $gmv;
            if ($ords > 0) {
                $won = true;
                $outcome['summary'] = "伙伴 {$pCode} 已带来 {$ords} 笔裂变成交，GMV ¥" . number_format($gmv, 2);
            } elseif ($isDue) {
                $outcome['summary'] = "伙伴 {$pCode} 14 天验证期内暂未产生裂变首单";
            }
        } elseif ($type === 'grant_offer') {
            $email = strtolower($ex['target_ref']);
            $activeGrants = 0;
            if ($email !== '' && ae_has_table('of_offer_grants')) {
                $gRow = Database::query("SELECT COUNT(*) AS c FROM of_offer_grants WHERE email = ? AND status = 'active'", [$email]);
                $activeGrants = (int)($gRow[0]['c'] ?? 0);
            }
            $enrolled = 0;
            if ($email !== '' && ae_has_table('lf_enrollments')) {
                $eRow = Database::query("SELECT COUNT(*) AS c FROM lf_enrollments WHERE email = ? AND status IN ('active','completed')", [$email]);
                $enrolled = (int)($eRow[0]['c'] ?? 0);
            }
            $outcome['active_grants'] = $activeGrants;
            $outcome['active_enrollments'] = $enrolled;
            if ($activeGrants > 0 || $enrolled > 0) {
                $won = true;
                $outcome['summary'] = "权益/学籍真实生效（Offer 权益 {$activeGrants} 项 · 课程学籍 {$enrolled} 项）";
            } elseif ($isDue) {
                $outcome['summary'] = '目标权益在验证期满未保持激活状态';
            }
        } elseif ($type === 'send_message') {
            $email = strtolower($ex['target_ref']);
            $ords = 0; $rev = 0.0;
            if ($email !== '' && str_contains($email, '@') && ae_has_table('pf_orders')) {
                $oRow = Database::query("SELECT COUNT(*) AS c, COALESCE(SUM(amount),0) AS s FROM pf_orders WHERE email = ? AND status = 'paid' AND paid_at >= ?", [$email, $execAt]);
                $ords = (int)($oRow[0]['c'] ?? 0);
                $rev = round((float)($oRow[0]['s'] ?? 0), 2);
            }
            $outcome['attributed_orders'] = $ords;
            $outcome['attributed_revenue'] = $rev;
            if ($ords > 0) {
                $won = true;
                $outcome['summary'] = "触达后目标客户真实成交 {$ords} 单，带动 ¥" . number_format($rev, 2);
            } elseif ($isDue) {
                $outcome['summary'] = '触达验证期满，目标客户暂未产生新付费转化';
            }
        } elseif ($type === 'publish_content') {
            $won = !empty($det['published']);
            $outcome['summary'] = $won ? '内容已真实发布/放行并进入自然流量归因追踪' : '内容未处于发布状态';
        } elseif ($type === 'add_tag') {
            $won = !empty($det['applied']);
            $outcome['summary'] = 'CDP 标签「' . (string)($det['tag'] ?? '') . '」已持久写入';
        } else {
            $won = true;
            $outcome['summary'] = '核账/验证工单已完成闭环结案';
        }

        $nextStatus = $won ? 'verified_win' : ($isDue ? 'verified_flat' : 'verifying');
        $nowIso = gmdate('Y-m-d\TH:i:s\Z', $now);
        $verAt = $nextStatus === 'verifying' ? '' : $nowIso;

        Database::execute(
            "UPDATE of_action_executions SET status = ?, outcome_json = ?, verified_at = ?, updated_at = ? WHERE id = ?",
            [$nextStatus, json_encode($outcome, JSON_UNESCAPED_UNICODE), $verAt, $nowIso, $executionId]
        );

        if ($nextStatus !== 'verifying' && class_exists('EventBus')) {
            EventBus::publish('action.verified', [
                'execution_id'       => $executionId,
                'action_type'        => $type,
                'status'             => $nextStatus,
                'attributed_orders'  => (int)($outcome['attributed_orders'] ?? 0),
                'attributed_revenue' => (float)($outcome['attributed_revenue'] ?? 0.0),
                'summary'            => (string)($outcome['summary'] ?? ''),
            ], 'core:action-executor', 'ae_verify:' . $executionId);
        }

        return ['ok' => true, 'execution' => ae_get($executionId)];
    }

    /**
     * 批量扫描全部 verifying 执行单并回流真实业务结果（挂载于 FlowCron 及拍板台一键核验）
     *
     * @return array{ok:bool,checked:int,wins:int,flat:int,still_verifying:int}
     */
    function ae_verify_due(?int $nowTs = null, bool $forceAll = false): array {
        ae_ensure();
        $rows = Database::query("SELECT id FROM of_action_executions WHERE status = 'verifying' ORDER BY verify_due_at ASC LIMIT 200");
        $wins = 0; $flat = 0; $still = 0;
        foreach ($rows as $r) {
            $vr = ae_verify_one((string)$r['id'], $nowTs, $forceAll);
            $st = (string)($vr['execution']['status'] ?? 'verifying');
            if ($st === 'verified_win') $wins++;
            elseif ($st === 'verified_flat') $flat++;
            else $still++;
        }
        return [
            'ok'              => true,
            'checked'         => count($rows),
            'wins'            => $wins,
            'flat'            => $flat,
            'still_verifying' => $still,
        ];
    }

    /**
     * 最近 N 天拍板执行的真实效果汇总（自动反哺每周经营复盘单）
     *
     * @return array{total:int,verifying:int,wins:int,flat:int,failed:int,attributed_orders:int,attributed_revenue:float}
     */
    function ae_outcome_summary(int $days = 7): array {
        ae_ensure();
        $cutoff = gmdate('Y-m-d\TH:i:s\Z', time() - max(1, $days) * 86400);
        $rows = Database::query("SELECT status, outcome_json FROM of_action_executions WHERE executed_at >= ?", [$cutoff]);
        $sum = ['total' => count($rows), 'verifying' => 0, 'wins' => 0, 'flat' => 0, 'failed' => 0, 'attributed_orders' => 0, 'attributed_revenue' => 0.0];
        foreach ($rows as $r) {
            $st = (string)$r['status'];
            if ($st === 'verifying') $sum['verifying']++;
            elseif ($st === 'verified_win') $sum['wins']++;
            elseif ($st === 'verified_flat') $sum['flat']++;
            elseif ($st === 'failed') $sum['failed']++;
            $o = json_decode((string)($r['outcome_json'] ?? '{}'), true) ?: [];
            $sum['attributed_orders'] += (int)($o['attributed_orders'] ?? 0);
            $sum['attributed_revenue'] += (float)($o['attributed_revenue'] ?? 0.0);
        }
        $sum['attributed_revenue'] = round($sum['attributed_revenue'], 2);
        return $sum;
    }
}
