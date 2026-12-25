<?php
declare(strict_types=1);
/**
 * UserLoopNative —— UserLoop 核心增长能力原生引擎（Batch 1 · 线 A 第二批）
 *
 * 在 OpenFlow SQLite（Database::conn）上原生实现原 UserLoop 四大核心闭环：
 *   1. 8 阶段旅程（visitor → signup → activated → paying → retained → advocate / churn_risk / churned）
 *      与三类断点检测（inactivity 停滞不活跃 / funnel_drop 漏斗流失 / silence_decay 沉默衰退）
 *   2. Loop 验证态机（pending → running → verifying → verified / failed / skipped）+ 5 套内置增长模板
 *      （含冷却期防重、验证窗口目标事件核验与 feedback 归因沉淀）
 *   3. 可解释 Churn / LTV / Propensity 评分规则引擎 + STO（最佳触达时段推算）
 *   4. AI 风险分级护栏（low 自动执行 / medium 人工审批队列 / high 自动阻断 + 静默期 + 跨渠道频控）
 *
 * 全部核心计算函数均为纯函数（支持注入 $nowTs / $policy 便于精确单测），持久化走 OpenFlow SQLite。
 */

require_once __DIR__ . '/Database.php';
require_once __DIR__ . '/CdpIdentityStore.php';

if (!defined('UL_JOURNEY_STAGES')) {
    /** 8 阶段标准序列 */
    define('UL_JOURNEY_STAGES', [
        'visitor',
        'signup',
        'activated',
        'paying',
        'retained',
        'advocate',
        'churn_risk',
        'churned',
    ]);
}

if (!function_exists('ul_native_ensure')) {

    /**
     * 确保 UserLoop 原生核心表存在（按 PDO 实例缓存，支持多库隔离测试）
     */
    function ul_native_ensure(): void {
        static $readyConnId = 0;
        $conn = Database::conn();
        $cid = spl_object_id($conn);
        if ($readyConnId === $cid) return;

        $conn->exec("CREATE TABLE IF NOT EXISTS ul_stage_transitions (
            id           INTEGER PRIMARY KEY AUTOINCREMENT,
            canonical_id TEXT NOT NULL,
            from_stage   TEXT NOT NULL DEFAULT '',
            to_stage     TEXT NOT NULL,
            reason       TEXT NOT NULL DEFAULT '',
            created_at   TEXT NOT NULL DEFAULT ''
        )");
        $conn->exec("CREATE INDEX IF NOT EXISTS idx_ul_stage_cid ON ul_stage_transitions(canonical_id, id)");

        $conn->exec("CREATE TABLE IF NOT EXISTS ul_loops (
            id            TEXT PRIMARY KEY,
            template_id   TEXT NOT NULL,
            canonical_id  TEXT NOT NULL,
            status        TEXT NOT NULL DEFAULT 'pending',
            goal_event    TEXT NOT NULL DEFAULT '',
            trigger_json  TEXT NOT NULL DEFAULT '{}',
            context_json  TEXT NOT NULL DEFAULT '{}',
            verify_after  TEXT NOT NULL DEFAULT '',
            verify_before TEXT NOT NULL DEFAULT '',
            created_at    TEXT NOT NULL DEFAULT '',
            updated_at    TEXT NOT NULL DEFAULT '',
            error         TEXT NOT NULL DEFAULT ''
        )");
        $conn->exec("CREATE INDEX IF NOT EXISTS idx_ul_loops_cid_tpl ON ul_loops(canonical_id, template_id, created_at)");
        $conn->exec("CREATE INDEX IF NOT EXISTS idx_ul_loops_status ON ul_loops(status, updated_at)");

        $conn->exec("CREATE TABLE IF NOT EXISTS ul_loop_feedback (
            id          INTEGER PRIMARY KEY AUTOINCREMENT,
            loop_id     TEXT NOT NULL,
            template_id TEXT NOT NULL,
            verdict     TEXT NOT NULL,
            goal_event  TEXT NOT NULL DEFAULT '',
            evidence    TEXT NOT NULL DEFAULT '{}',
            created_at  TEXT NOT NULL DEFAULT ''
        )");
        $conn->exec("CREATE INDEX IF NOT EXISTS idx_ul_feedback_loop ON ul_loop_feedback(loop_id)");

        $conn->exec("CREATE TABLE IF NOT EXISTS ul_user_scores (
            canonical_id TEXT PRIMARY KEY,
            churn        REAL NOT NULL DEFAULT 0,
            ltv          REAL NOT NULL DEFAULT 0,
            propensity   REAL NOT NULL DEFAULT 0,
            tier         TEXT NOT NULL DEFAULT 'low',
            best_hour    INTEGER DEFAULT NULL,
            reasons_json TEXT NOT NULL DEFAULT '{}',
            computed_at  TEXT NOT NULL DEFAULT ''
        )");
        $conn->exec("CREATE INDEX IF NOT EXISTS idx_ul_scores_tier ON ul_user_scores(tier, churn)");

        $conn->exec("CREATE TABLE IF NOT EXISTS ul_ai_decisions (
            id          TEXT PRIMARY KEY,
            canonical_id TEXT NOT NULL DEFAULT '',
            stage       TEXT NOT NULL DEFAULT '',
            action_type TEXT NOT NULL DEFAULT '',
            channel     TEXT NOT NULL DEFAULT '',
            risk        TEXT NOT NULL DEFAULT 'medium',
            status      TEXT NOT NULL DEFAULT 'pending_approval',
            reasons_json TEXT NOT NULL DEFAULT '[]',
            payload_json TEXT NOT NULL DEFAULT '{}',
            operator    TEXT NOT NULL DEFAULT '',
            note        TEXT NOT NULL DEFAULT '',
            created_at  TEXT NOT NULL DEFAULT '',
            updated_at  TEXT NOT NULL DEFAULT ''
        )");
        $conn->exec("CREATE INDEX IF NOT EXISTS idx_ul_decisions_status ON ul_ai_decisions(status, created_at)");

        $readyConnId = $cid;
    }

    // ═══════════════════════════════════════════════════════════════════════
    // 一、8 阶段旅程与三类断点检测
    // ═══════════════════════════════════════════════════════════════════════

    /**
     * 基于用户信号推导 8 阶段旅程所处阶段（纯函数）
     *
     * @param array<string,mixed> $signals
     * @return array{stage:string,rank:int,reason:string}
     */
    function ul_journey_classify_stage(array $signals, ?int $nowTs = null): array {
        $now = $nowTs ?? time();
        $purchases = (int)($signals['purchases'] ?? 0);
        $referrals = (int)($signals['referrals'] ?? 0);
        $activated = !empty($signals['activated']) || (int)($signals['activation_events'] ?? 0) > 0;
        $signedUp = !empty($signals['signed_up']) || !empty($signals['member_id']) || !empty($signals['email']);
        $activeDays30d = (int)($signals['active_days_30d'] ?? 0);
        $churnDays = max(14, (int)($signals['churn_days'] ?? 45));
        $riskDays = max(7, (int)($signals['churn_risk_days'] ?? 14));

        $lastSeen = trim((string)($signals['last_seen'] ?? ''));
        $daysSinceLast = isset($signals['days_since_last_event'])
            ? (float)$signals['days_since_last_event']
            : ($lastSeen !== '' && strtotime($lastSeen) ? max(0.0, ($now - strtotime($lastSeen)) / 86400.0) : 0.0);

        $firstSeen = trim((string)($signals['first_seen'] ?? ''));
        $tenureDays = isset($signals['tenure_days'])
            ? (float)$signals['tenure_days']
            : ($firstSeen !== '' && strtotime($firstSeen) ? max(0.0, ($now - strtotime($firstSeen)) / 86400.0) : 0.0);

        // 先识别已付费/已激活用户的流失与流失风险
        if ($purchases > 0 || $activated) {
            if ($daysSinceLast >= $churnDays) {
                return ['stage' => 'churned', 'rank' => 7, 'reason' => sprintf('已沉默 %.1f 天（≥%d 天流失阈值）', $daysSinceLast, $churnDays)];
            }
            if ($daysSinceLast >= $riskDays) {
                return ['stage' => 'churn_risk', 'rank' => 6, 'reason' => sprintf('已沉默 %.1f 天（≥%d 天流失预警线）', $daysSinceLast, $riskDays)];
            }
        }

        if ($purchases > 0 && $referrals > 0) {
            return ['stage' => 'advocate', 'rank' => 5, 'reason' => sprintf('已付费 %d 次且推荐 %d 位新用户', $purchases, $referrals)];
        }
        if ($purchases >= 2 || ($purchases >= 1 && ($activeDays30d >= 3 || $tenureDays >= 30.0))) {
            return ['stage' => 'retained', 'rank' => 4, 'reason' => sprintf('付费 %d 次、近 30 天活跃 %d 天，进入稳定留存', $purchases, $activeDays30d)];
        }
        if ($purchases >= 1) {
            return ['stage' => 'paying', 'rank' => 3, 'reason' => sprintf('已完成 %d 笔付费转化', $purchases)];
        }
        if ($activated) {
            return ['stage' => 'activated', 'rank' => 2, 'reason' => '已完成核心功能激活'];
        }
        if ($signedUp) {
            return ['stage' => 'signup', 'rank' => 1, 'reason' => '已注册/留资，尚未完成核心激活'];
        }
        return ['stage' => 'visitor', 'rank' => 0, 'reason' => '匿名访客阶段'];
    }

    /**
     * 记录一次阶段跃迁并同步更新 cdp_canonical 的 stage 字段
     *
     * @return array{ok:bool,changed:bool,from_stage:string,to_stage:string}
     */
    function ul_journey_record_transition(string $canonicalId, string $toStage, string $reason = '', ?string $fromStage = null): array {
        if (!in_array($toStage, UL_JOURNEY_STAGES, true)) {
            return ['ok' => false, 'changed' => false, 'from_stage' => '', 'to_stage' => $toStage];
        }
        ul_native_ensure();
        cid_identity_ensure();

        $prof = cid_canonical_get($canonicalId) ?? [];
        $prev = $fromStage !== null ? $fromStage : (string)($prof['stage'] ?? '');
        if ($prev === $toStage) {
            return ['ok' => true, 'changed' => false, 'from_stage' => $prev, 'to_stage' => $toStage];
        }

        $now = date('c');
        Database::execute(
            "INSERT INTO ul_stage_transitions (canonical_id, from_stage, to_stage, reason, created_at) VALUES (?,?,?,?,?)",
            [$canonicalId, $prev, $toStage, $reason, $now]
        );
        if ($prof !== []) {
            $prof['stage'] = $toStage;
            $prof['updated_at'] = $now;
            cid_canonical_put($canonicalId, $prof);
        }
        return ['ok' => true, 'changed' => true, 'from_stage' => $prev, 'to_stage' => $toStage];
    }

    /**
     * 三类旅程断点检测（纯函数）：
     *   1. inactivity    — 注册未激活（signup 停滞）或高意向访客未注册
     *   2. funnel_drop   — 触发 add_to_cart / checkout_started / pricing_view 但未成交
     *   3. silence_decay — paying/retained/activated 沉默超标或超过历史活跃间隔 3×
     *
     * @param list<array<string,mixed>> $users
     * @param array<string,mixed> $opts
     * @return array{breakpoints:list<array<string,mixed>>,by_type:array<string,int>,by_stage:array<string,int>,total_users:int}
     */
    function ul_journey_detect_breakpoints(array $users, array $opts = []): array {
        $now = isset($opts['now_ts']) ? (int)$opts['now_ts'] : time();
        $signupIdleDays = (float)($opts['signup_no_activate_days'] ?? 1.0);
        $silenceRiskDays = (float)($opts['churn_risk_days'] ?? 14.0);
        $cadenceMultiplier = (float)($opts['cadence_multiplier'] ?? 3.0);

        $breakpoints = [];
        $byType = ['inactivity' => 0, 'funnel_drop' => 0, 'silence_decay' => 0];
        $byStage = array_fill_keys(UL_JOURNEY_STAGES, 0);

        foreach ($users as $u) {
            if (!is_array($u)) continue;
            $cid = (string)($u['canonical_id'] ?? $u['id'] ?? $u['distinct_id'] ?? '');
            if ($cid === '') continue;

            $stage = trim((string)($u['stage'] ?? ''));
            if ($stage === '' || !in_array($stage, UL_JOURNEY_STAGES, true)) {
                $stage = ul_journey_classify_stage($u, $now)['stage'];
            }
            $byStage[$stage] = ($byStage[$stage] ?? 0) + 1;

            $lastSeen = trim((string)($u['last_seen'] ?? $u['updated_at'] ?? ''));
            $daysSilent = isset($u['days_since_last_event'])
                ? (float)$u['days_since_last_event']
                : ($lastSeen !== '' && strtotime($lastSeen) ? max(0.0, ($now - strtotime($lastSeen)) / 86400.0) : 0.0);

            $purchases = (int)($u['purchases'] ?? ($u['stats']['purchases'] ?? 0));
            $avgInterval = (float)($u['avg_interval_days'] ?? 0.0);
            $recentEvents = is_array($u['recent_events'] ?? null) ? $u['recent_events'] : [];
            $hasCartOrCheckout = !empty($u['has_abandoned_checkout'])
                || in_array('checkout_started', $recentEvents, true)
                || in_array('add_to_cart', $recentEvents, true);

            // 断点 1：funnel_drop（加购/发起结账未成交）
            if ($hasCartOrCheckout && $purchases === 0) {
                $byType['funnel_drop']++;
                $breakpoints[] = [
                    'canonical_id'          => $cid,
                    'email'                 => (string)($u['email'] ?? ''),
                    'stage'                 => $stage,
                    'breakpoint_type'       => 'funnel_drop',
                    'severity'              => 'high',
                    'reason'                => '触发加购/发起结账但未完成支付转化',
                    'suggested_template_id' => 'cart_abandon_rescue',
                    'days_silent'           => round($daysSilent, 1),
                ];
            }

            // 断点 2：inactivity（注册超过阈值未激活）
            if ($stage === 'signup' && $daysSilent >= $signupIdleDays) {
                $byType['inactivity']++;
                $breakpoints[] = [
                    'canonical_id'          => $cid,
                    'email'                 => (string)($u['email'] ?? ''),
                    'stage'                 => $stage,
                    'breakpoint_type'       => 'inactivity',
                    'severity'              => 'medium',
                    'reason'                => sprintf('注册后已停滞 %.1f 天未完成核心激活', $daysSilent),
                    'suggested_template_id' => 'signup_no_activate',
                    'days_silent'           => round($daysSilent, 1),
                ];
            }

            // 断点 3：silence_decay（付费/留存/激活用户沉默衰退或超历史活跃间隔 3×）
            $cadenceBroken = $avgInterval > 0.0 && $daysSilent >= ($avgInterval * $cadenceMultiplier) && $daysSilent >= 3.0;
            if (in_array($stage, ['activated', 'paying', 'retained', 'churn_risk', 'churned'], true)
                && ($daysSilent >= $silenceRiskDays || $cadenceBroken)) {
                $byType['silence_decay']++;
                $reason = $cadenceBroken
                    ? sprintf('沉默 %.1f 天，约为历史活跃间隔（%.1f 天）的 %.1f 倍', $daysSilent, $avgInterval, $daysSilent / $avgInterval)
                    : sprintf('%s 阶段已沉默 %.1f 天（≥%.0f 天预警线）', $stage, $daysSilent, $silenceRiskDays);
                $breakpoints[] = [
                    'canonical_id'          => $cid,
                    'email'                 => (string)($u['email'] ?? ''),
                    'stage'                 => $stage,
                    'breakpoint_type'       => 'silence_decay',
                    'severity'              => $daysSilent >= ($silenceRiskDays * 2) ? 'high' : 'medium',
                    'reason'                => $reason,
                    'suggested_template_id' => 'churn_risk_rescue',
                    'days_silent'           => round($daysSilent, 1),
                ];
            }
        }

        return [
            'breakpoints' => $breakpoints,
            'by_type'     => $byType,
            'by_stage'    => $byStage,
            'total_users' => count($users),
        ];
    }

    /**
     * 扫描 SQLite cdp_canonical 生成实时 8 阶段分布与断点概览
     *
     * @return array<string,mixed>
     */
    function ul_journey_overview(int $limit = 500): array {
        $users = cid_canonical_list($limit);
        return ul_journey_detect_breakpoints($users);
    }

    // ═══════════════════════════════════════════════════════════════════════
    // 二、Loop 验证态机（pending → running → verifying → verified / failed / skipped）+ 5 模板
    // ═══════════════════════════════════════════════════════════════════════

    /**
     * 5 套内置增长闭环模板（与生产 UserLoop 对齐）
     *
     * @return array<string,array<string,mixed>>
     */
    function ul_loop_builtin_templates(): array {
        return [
            'signup_no_activate' => [
                'id'                  => 'signup_no_activate',
                'name'                => '注册未激活引导',
                'description'         => '注册后 24 小时未完成核心激活 → 发送轻量引导并观察 72 小时内激活转化',
                'trigger'             => ['type' => 'inactivity', 'stage' => 'signup', 'days' => 1],
                'goal_event'          => 'activation',
                'channel'             => 'email',
                'risk'                => 'low',
                'verify_window_hours' => 72,
                'cooldown_hours'      => 168,
            ],
            'cart_abandon_rescue' => [
                'id'                  => 'cart_abandon_rescue',
                'name'                => '加购/结账未付挽回',
                'description'         => '触发加购或发起结账未完成支付 → 经中风险审批后触发挽回提醒，验证 48 小时内成单',
                'trigger'             => ['type' => 'funnel_drop', 'event' => 'checkout_started'],
                'goal_event'          => 'purchase',
                'channel'             => 'email',
                'risk'                => 'medium',
                'verify_window_hours' => 48,
                'cooldown_hours'      => 72,
            ],
            'first_purchase_celebrate' => [
                'id'                  => 'first_purchase_celebrate',
                'name'                => '首单欢迎与权益激活',
                'description'         => '进入 paying 阶段 → 自动推送欢迎与权益开启指南，验证 72 小时内使用',
                'trigger'             => ['type' => 'stage_enter', 'stage' => 'paying'],
                'goal_event'          => 'activation',
                'channel'             => 'email',
                'risk'                => 'low',
                'verify_window_hours' => 72,
                'cooldown_hours'      => 720,
            ],
            'churn_risk_rescue' => [
                'id'                  => 'churn_risk_rescue',
                'name'                => '流失风险沉默召回',
                'description'         => '付费/留存用户进入沉默衰退 → 提交挽回提案并验证 7 天内回访或复购',
                'trigger'             => ['type' => 'silence_decay', 'days' => 14],
                'goal_event'          => 'page_view',
                'channel'             => 'email',
                'risk'                => 'medium',
                'verify_window_hours' => 168,
                'cooldown_hours'      => 336,
            ],
            'advocate_prompt' => [
                'id'                  => 'advocate_prompt',
                'name'                => '推荐官培育与裂变邀请',
                'description'         => '高价值留存/推荐官用户 → 邀请参与推荐分佣计划，验证 14 天内 referral 事件',
                'trigger'             => ['type' => 'stage_enter', 'stage' => 'advocate'],
                'goal_event'          => 'referral',
                'channel'             => 'email',
                'risk'                => 'low',
                'verify_window_hours' => 336,
                'cooldown_hours'      => 720,
            ],
        ];
    }

    /**
     * 合法状态机迁移表（fail-closed）
     *
     * @return array<string,list<string>>
     */
    function ul_loop_allowed_transitions(): array {
        return [
            'pending'   => ['running', 'skipped', 'failed'],
            'running'   => ['verifying', 'failed', 'skipped'],
            'verifying' => ['verified', 'failed'],
            'verified'  => [],
            'failed'    => [],
            'skipped'   => [],
        ];
    }

    /**
     * 触发一条 Loop 实例（自动校验冷却期 cooldown_hours，初始状态 pending）
     *
     * @param array<string,mixed> $context
     * @return array<string,mixed>
     */
    function ul_loop_trigger(string $canonicalId, string $templateId, array $context = [], ?int $nowTs = null): array {
        ul_native_ensure();
        $templates = ul_loop_builtin_templates();
        if (!isset($templates[$templateId])) {
            return ['ok' => false, 'error' => 'unknown_template:' . $templateId];
        }
        $tpl = $templates[$templateId];
        $now = $nowTs ?? time();
        $nowIso = gmdate('Y-m-d\TH:i:s\Z', $now);

        // 冷却期检查：同一 (canonical_id, template_id) 在 cooldown_hours 内不得重复触发
        $cooldownHours = (int)($tpl['cooldown_hours'] ?? 72);
        if ($cooldownHours > 0) {
            $cutoff = gmdate('Y-m-d\TH:i:s\Z', $now - $cooldownHours * 3600);
            $recent = Database::query(
                "SELECT id, status, created_at FROM ul_loops WHERE canonical_id = ? AND template_id = ? AND created_at >= ? AND status != 'skipped' ORDER BY created_at DESC LIMIT 1",
                [$canonicalId, $templateId, $cutoff]
            );
            if ($recent) {
                return [
                    'ok'          => false,
                    'cooldown'    => true,
                    'error'       => 'in_cooldown_window',
                    'existing_id' => (string)$recent[0]['id'],
                ];
            }
        }

        $loopId = 'loop_' . substr(bin2hex(random_bytes(8)), 0, 12);
        $verifyHours = max(1, (int)($tpl['verify_window_hours'] ?? 72));
        $verifyAfter = $nowIso;
        $verifyBefore = gmdate('Y-m-d\TH:i:s\Z', $now + $verifyHours * 3600);

        Database::execute(
            "INSERT INTO ul_loops (id, template_id, canonical_id, status, goal_event, trigger_json, context_json, verify_after, verify_before, created_at, updated_at, error)
             VALUES (?,?,?,?,?,?,?,?,?,?,?,?)",
            [
                $loopId,
                $templateId,
                $canonicalId,
                'pending',
                (string)$tpl['goal_event'],
                json_encode($tpl['trigger'], JSON_UNESCAPED_UNICODE),
                json_encode($context, JSON_UNESCAPED_UNICODE),
                $verifyAfter,
                $verifyBefore,
                $nowIso,
                $nowIso,
                '',
            ]
        );

        return [
            'ok'            => true,
            'loop_id'       => $loopId,
            'template_id'   => $templateId,
            'canonical_id'  => $canonicalId,
            'status'        => 'pending',
            'goal_event'    => (string)$tpl['goal_event'],
            'verify_after'  => $verifyAfter,
            'verify_before' => $verifyBefore,
        ];
    }

    /**
     * 执行 Loop 状态机跃迁（严格校验允许转移，非法跳转直接拒绝）
     *
     * @param array<string,mixed> $meta
     * @return array<string,mixed>
     */
    function ul_loop_transition(string $loopId, string $nextStatus, array $meta = []): array {
        ul_native_ensure();
        $rows = Database::query("SELECT * FROM ul_loops WHERE id = ? LIMIT 1", [$loopId]);
        if (!$rows) return ['ok' => false, 'error' => 'loop_not_found'];
        $loop = $rows[0];
        $cur = (string)$loop['status'];
        $allowed = ul_loop_allowed_transitions()[$cur] ?? [];
        if (!in_array($nextStatus, $allowed, true)) {
            return ['ok' => false, 'error' => "illegal_transition:{$cur}->{$nextStatus}", 'status' => $cur];
        }

        $nowIso = isset($meta['now_ts']) ? gmdate('Y-m-d\TH:i:s\Z', (int)$meta['now_ts']) : gmdate('Y-m-d\TH:i:s\Z');
        $err = (string)($meta['error'] ?? '');
        Database::execute(
            "UPDATE ul_loops SET status = ?, updated_at = ?, error = ? WHERE id = ?",
            [$nextStatus, $nowIso, $err, $loopId]
        );

        return ['ok' => true, 'loop_id' => $loopId, 'from' => $cur, 'status' => $nextStatus, 'updated_at' => $nowIso];
    }

    /**
     * 核验处于 verifying 状态的 Loop：检查验证窗口内是否出现 goal_event，
     * 命中 → verified（写入 feedback verdict=effective）；超时未命中 → failed（verdict=ineffective）；窗口内未命中 → 保持 verifying。
     *
     * @param list<array{event:string,created_at?:string}> $observedEvents
     * @return array<string,mixed>
     */
    function ul_loop_verify(string $loopId, array $observedEvents = [], ?int $nowTs = null): array {
        ul_native_ensure();
        $rows = Database::query("SELECT * FROM ul_loops WHERE id = ? LIMIT 1", [$loopId]);
        if (!$rows) return ['ok' => false, 'error' => 'loop_not_found'];
        $loop = $rows[0];
        if ((string)$loop['status'] !== 'verifying') {
            return ['ok' => false, 'error' => 'not_in_verifying_state', 'status' => (string)$loop['status']];
        }

        $now = $nowTs ?? time();
        $goal = (string)$loop['goal_event'];
        $afterTs = strtotime((string)$loop['verify_after']) ?: 0;
        $beforeTs = strtotime((string)$loop['verify_before']) ?: ($now + 3600);

        $hits = 0;
        foreach ($observedEvents as $ev) {
            if (($ev['event'] ?? '') !== $goal) continue;
            $evTs = isset($ev['created_at']) && $ev['created_at'] !== '' ? (strtotime((string)$ev['created_at']) ?: $now) : $now;
            if ($evTs >= $afterTs && $evTs <= $beforeTs) {
                $hits++;
            }
        }

        $nowIso = gmdate('Y-m-d\TH:i:s\Z', $now);
        if ($hits > 0) {
            ul_loop_transition($loopId, 'verified', ['now_ts' => $now]);
            $evidence = ['hits' => $hits, 'window' => [$loop['verify_after'], $loop['verify_before']]];
            Database::execute(
                "INSERT INTO ul_loop_feedback (loop_id, template_id, verdict, goal_event, evidence, created_at) VALUES (?,?,?,?,?,?)",
                [$loopId, (string)$loop['template_id'], 'effective', $goal, json_encode($evidence, JSON_UNESCAPED_UNICODE), $nowIso]
            );
            return ['ok' => true, 'loop_id' => $loopId, 'status' => 'verified', 'verdict' => 'effective', 'hits' => $hits];
        }

        if ($now > $beforeTs) {
            ul_loop_transition($loopId, 'failed', ['now_ts' => $now, 'error' => 'verify_window_expired']);
            $evidence = ['hits' => 0, 'window' => [$loop['verify_after'], $loop['verify_before']]];
            Database::execute(
                "INSERT INTO ul_loop_feedback (loop_id, template_id, verdict, goal_event, evidence, created_at) VALUES (?,?,?,?,?,?)",
                [$loopId, (string)$loop['template_id'], 'ineffective', $goal, json_encode($evidence, JSON_UNESCAPED_UNICODE), $nowIso]
            );
            return ['ok' => true, 'loop_id' => $loopId, 'status' => 'failed', 'verdict' => 'ineffective', 'hits' => 0];
        }

        return ['ok' => true, 'loop_id' => $loopId, 'status' => 'verifying', 'verdict' => 'pending', 'hits' => 0];
    }

    /**
     * 查询 Loop 运行列表与状态统计
     *
     * @return list<array<string,mixed>>
     */
    function ul_loop_list(?string $status = null, int $limit = 50): array {
        ul_native_ensure();
        $limit = max(1, min(200, $limit));
        if ($status !== null && $status !== '') {
            return Database::query("SELECT * FROM ul_loops WHERE status = ? ORDER BY updated_at DESC LIMIT {$limit}", [$status]);
        }
        return Database::query("SELECT * FROM ul_loops ORDER BY updated_at DESC LIMIT {$limit}");
    }

    /**
     * @return array{total:int,by_status:array<string,int>,verified_rate:float}
     */
    function ul_loop_stats(): array {
        ul_native_ensure();
        $rows = Database::query("SELECT status, COUNT(*) AS cnt FROM ul_loops GROUP BY status");
        $byStatus = ['pending' => 0, 'running' => 0, 'verifying' => 0, 'verified' => 0, 'failed' => 0, 'skipped' => 0];
        $total = 0;
        foreach ($rows as $r) {
            $st = (string)$r['status'];
            $c = (int)$r['cnt'];
            $byStatus[$st] = $c;
            $total += $c;
        }
        $closed = $byStatus['verified'] + $byStatus['failed'];
        return [
            'total'         => $total,
            'by_status'     => $byStatus,
            'verified_rate' => $closed > 0 ? round(($byStatus['verified'] / $closed) * 100.0, 1) : 0.0,
        ];
    }

    // ═══════════════════════════════════════════════════════════════════════
    // 三、可解释 Churn / LTV / Propensity 评分规则 + STO（最佳触达时段）
    // ═══════════════════════════════════════════════════════════════════════

    /**
     * 计算单用户的可解释流失风险、LTV、购买意向、分层与最佳触达小时（STO，纯函数）
     *
     * @param array<string,mixed> $signals
     * @return array{
     *   churn:float, ltv:float, propensity:float, tier:string, best_hour:int|null,
     *   reasons:array{churn:list<string>,ltv:list<string>,propensity:list<string>,sto:list<string>},
     *   computed_at:string
     * }
     */
    function ul_score_user(array $signals, ?int $nowTs = null): array {
        $now = $nowTs ?? time();
        $tzOffset = (int)($signals['tz_offset_hours'] ?? 8);
        $quietStart = (int)($signals['quiet_start'] ?? 22);
        $quietEnd = (int)($signals['quiet_end'] ?? 8);

        $stage = (string)($signals['stage'] ?? ul_journey_classify_stage($signals, $now)['stage']);
        $lastSeen = trim((string)($signals['last_seen'] ?? ''));
        $firstSeen = trim((string)($signals['first_seen'] ?? ''));
        $daysSilent = isset($signals['days_since_last_event'])
            ? max(0.0, (float)$signals['days_since_last_event'])
            : ($lastSeen !== '' && strtotime($lastSeen) ? max(0.0, ($now - strtotime($lastSeen)) / 86400.0) : 0.0);
        $tenureDays = isset($signals['tenure_days'])
            ? max(0.0, (float)$signals['tenure_days'])
            : ($firstSeen !== '' && strtotime($firstSeen) ? max(0.0, ($now - strtotime($firstSeen)) / 86400.0) : 0.0);

        $avgInterval = max(0.0, (float)($signals['avg_interval_days'] ?? 0.0));
        $events7d = (int)($signals['events_7d'] ?? 0);
        $purchases = max(0, (int)($signals['purchases'] ?? 0));
        $totalAmount = max(0.0, (float)($signals['total_amount'] ?? 0.0));
        $pricingViews7d = max(0, (int)($signals['pricing_views_7d'] ?? 0));
        $checkoutStarts7d = max(0, (int)($signals['checkout_starts_7d'] ?? 0));
        $coursePreviews7d = max(0, (int)($signals['course_previews_7d'] ?? 0));

        // 1. Churn 流失风险分（0.0 ~ 1.0）
        $churn = 0.05;
        $churnReasons = [];
        if ($daysSilent >= 30.0) {
            $churn += 0.45;
            $churnReasons[] = sprintf('沉默 %.1f 天（≥30 天高危）', $daysSilent);
        } elseif ($daysSilent >= 14.0) {
            $churn += 0.30;
            $churnReasons[] = sprintf('沉默 %.1f 天（≥14 天预警）', $daysSilent);
        } elseif ($daysSilent >= 7.0) {
            $churn += 0.15;
            $churnReasons[] = sprintf('沉默 %.1f 天（近一周无互动）', $daysSilent);
        } else {
            $churnReasons[] = sprintf('近期活跃（距上次互动 %.1f 天）', $daysSilent);
        }

        if ($avgInterval > 0.0 && $daysSilent > ($avgInterval * 2.0)) {
            $ratio = $daysSilent / $avgInterval;
            $churn += min(0.25, 0.05 * $ratio);
            $churnReasons[] = sprintf('沉默时长约为历史活跃间隔（%.1f 天）的 %.1f 倍', $avgInterval, $ratio);
        }
        if ($events7d === 0 && $daysSilent >= 7.0) {
            $churn += 0.15;
            $churnReasons[] = '近 7 天零活跃';
        }
        if (in_array($stage, ['paying', 'retained', 'churn_risk', 'churned'], true) && $daysSilent >= 14.0) {
            $churn += 0.10;
            $churnReasons[] = sprintf('付费/留存阶段已沉默 %.0f 天', $daysSilent);
        } elseif ($stage === 'signup' && $daysSilent >= 2.0) {
            $churn += 0.15;
            $churnReasons[] = '注册后超 2 天仍未完成核心激活';
        }
        $churn = round(max(0.0, min(0.99, $churn)), 3);

        // 2. LTV 价值分（0.0 ~ 1.0）
        $ltv = 0.05;
        $ltvReasons = [];
        if ($purchases > 0) {
            $ltv += min(0.45, 0.18 * $purchases);
            $ltvReasons[] = sprintf('累计付费 %d 次', $purchases);
        }
        if ($totalAmount > 0.0) {
            $ltv += min(0.35, log10(1.0 + $totalAmount) / 4.0 * 0.35);
            $ltvReasons[] = sprintf('累计贡献金额 %.2f', $totalAmount);
        }
        if ($tenureDays >= 30.0) {
            $ltv += min(0.15, ($tenureDays / 180.0) * 0.15);
            $ltvReasons[] = sprintf('关系时长 %.0f 天', $tenureDays);
        }
        if (!$ltvReasons) {
            $ltvReasons[] = '尚无付费记录，属早期培育潜客';
        }
        $ltv = round(max(0.0, min(1.0, $ltv)), 3);

        // 3. Propensity 购买意向分（0.0 ~ 1.0）
        $propensity = 0.0;
        $propReasons = [];
        if ($checkoutStarts7d > 0) {
            $propensity += min(0.55, 0.40 + 0.15 * ($checkoutStarts7d - 1));
            $propReasons[] = sprintf('近 7 天发起结账/加购 %d 次', $checkoutStarts7d);
        }
        if ($pricingViews7d > 0) {
            $propensity += min(0.30, 0.15 * $pricingViews7d);
            $propReasons[] = sprintf('近 7 天查看定价页 %d 次', $pricingViews7d);
        }
        if ($coursePreviews7d > 0) {
            $propensity += min(0.20, 0.10 * $coursePreviews7d);
            $propReasons[] = sprintf('近 7 天试看课程/资料 %d 次', $coursePreviews7d);
        }
        if ($events7d >= 5) {
            $propensity += 0.10;
            $propReasons[] = sprintf('近 7 天高频互动（%d 次）', $events7d);
        }
        if (!$propReasons) {
            $propReasons[] = '暂无明确购买意向信号';
        }
        $propensity = round(max(0.0, min(1.0, $propensity)), 3);

        // 4. 分层
        $tier = ($ltv >= 0.60 || ($purchases >= 2 && $totalAmount >= 500.0))
            ? 'high'
            : (($ltv >= 0.25 || $purchases >= 1 || $propensity >= 0.45) ? 'mid' : 'low');

        // 5. STO 最佳触达时段推算（基于历史活跃时间戳，自动避开静默期）
        $bestHour = null;
        $stoReasons = [];
        $timestamps = is_array($signals['event_timestamps'] ?? null) ? $signals['event_timestamps'] : [];
        if (count($timestamps) >= 3) {
            $hourBuckets = [];
            foreach ($timestamps as $tsVal) {
                $tsSec = is_numeric($tsVal)
                    ? ((int)$tsVal > 10000000000 ? (int)floor((int)$tsVal / 1000) : (int)$tsVal)
                    : (strtotime((string)$tsVal) ?: 0);
                if ($tsSec <= 0) continue;
                $localHour = ((int)gmdate('G', $tsSec) + $tzOffset + 24) % 24;
                $isQuiet = $quietStart > $quietEnd
                    ? ($localHour >= $quietStart || $localHour < $quietEnd)
                    : ($localHour >= $quietStart && $localHour < $quietEnd);
                if ($isQuiet) continue;
                $hourBuckets[$localHour] = ($hourBuckets[$localHour] ?? 0) + 1;
            }
            if ($hourBuckets) {
                arsort($hourBuckets);
                $topHour = (int)array_key_first($hourBuckets);
                $bestHour = $topHour;
                $stoReasons[] = sprintf('基于 %d 条历史行为推算，用户在本地 %02d:00 时段最活跃（已避开 %02d:00-%02d:00 静默期）', count($timestamps), $topHour, $quietStart, $quietEnd);
            } else {
                $stoReasons[] = '历史行为均落在静默期，暂不指定 STO 小时';
            }
        } else {
            $stoReasons[] = '历史行为不足 3 条，暂用默认白天触达窗口';
        }

        return [
            'churn'       => $churn,
            'ltv'         => $ltv,
            'propensity'  => $propensity,
            'tier'        => $tier,
            'best_hour'   => $bestHour,
            'reasons'     => [
                'churn'      => $churnReasons,
                'ltv'        => $ltvReasons,
                'propensity' => $propReasons,
                'sto'        => $stoReasons,
            ],
            'computed_at' => gmdate('Y-m-d\TH:i:s\Z', $now),
        ];
    }

    /**
     * 持久化用户评分到 SQLite ul_user_scores
     *
     * @param array<string,mixed> $score
     */
    function ul_score_save(string $canonicalId, array $score): void {
        ul_native_ensure();
        Database::execute(
            "INSERT OR REPLACE INTO ul_user_scores (canonical_id, churn, ltv, propensity, tier, best_hour, reasons_json, computed_at)
             VALUES (?,?,?,?,?,?,?,?)",
            [
                $canonicalId,
                (float)($score['churn'] ?? 0.0),
                (float)($score['ltv'] ?? 0.0),
                (float)($score['propensity'] ?? 0.0),
                (string)($score['tier'] ?? 'low'),
                isset($score['best_hour']) ? (int)$score['best_hour'] : null,
                json_encode($score['reasons'] ?? [], JSON_UNESCAPED_UNICODE),
                (string)($score['computed_at'] ?? gmdate('Y-m-d\TH:i:s\Z')),
            ]
        );
    }

    /**
     * 查询评分排行榜（默认按流失风险从高到低）
     *
     * @return list<array<string,mixed>>
     */
    function ul_score_list(int $limit = 100): array {
        ul_native_ensure();
        $limit = max(1, min(500, $limit));
        $rows = Database::query("SELECT * FROM ul_user_scores ORDER BY churn DESC, ltv DESC LIMIT {$limit}");
        foreach ($rows as &$r) {
            $r['reasons'] = json_decode((string)($r['reasons_json'] ?? '{}'), true) ?: [];
        }
        unset($r);
        return $rows;
    }

    // ═══════════════════════════════════════════════════════════════════════
    // 四、AI 风险分级护栏（low 自动 / medium 人工审批 / high 自动阻断）
    // ═══════════════════════════════════════════════════════════════════════

    /**
     * 判定一次 AI 增长触达/动作提案的风险等级与放行决策（纯函数，含静默期与频控校验）
     *
     * @param array<string,mixed> $proposal
     * @param array<string,mixed> $policy
     * @return array{risk:string,decision:string,requires_approval:bool,can_execute:bool,reasons:list<string>}
     */
    function ul_risk_classify(array $proposal, array $policy = []): array {
        $actionType = strtolower(trim((string)($proposal['action_type'] ?? 'email')));
        $explicitRisk = strtolower(trim((string)($proposal['risk'] ?? '')));
        $audienceSize = max(1, (int)($proposal['audience_size'] ?? 1));
        $estimatedCost = max(0.0, (float)($proposal['estimated_cost'] ?? 0.0));
        $text = strtolower((string)($proposal['subject'] ?? '') . ' ' . (string)($proposal['body'] ?? ''));
        $suppressed = !empty($proposal['suppressed']);
        $channel = strtolower(trim((string)($proposal['channel'] ?? 'email')));

        $maxBatchAuto = max(1, (int)($policy['max_batch_size'] ?? 50));
        $dailyBudget = max(0.0, (float)($policy['daily_budget'] ?? 200.0));
        $spentToday = max(0.0, (float)($policy['spent_today'] ?? 0.0));
        $quietStart = (int)($policy['quiet_start'] ?? 22);
        $quietEnd = (int)($policy['quiet_end'] ?? 8);
        $tzOffset = (int)($policy['tz_offset_hours'] ?? 8);
        $nowTs = isset($policy['now_ts']) ? (int)$policy['now_ts'] : time();
        $localHour = isset($policy['local_hour']) ? (int)$policy['local_hour'] : (((int)gmdate('G', $nowTs) + $tzOffset + 24) % 24);
        $autoApproveMedium = !empty($policy['auto_execute_medium']);

        $reasons = [];
        $risk = 'low';

        // ── High 风险（一律自动阻断，不可绕过）──
        if ($suppressed) {
            $risk = 'high';
            $reasons[] = '目标用户在抑制/退订名单中，严禁触达';
        }
        if ($explicitRisk === 'high') {
            $risk = 'high';
            $reasons[] = '提案显式声明为 high 风险动作';
        }
        if (in_array($actionType, ['delete_user', 'refund_auto', 'price_change', 'mass_blast', 'grant_admin'], true)) {
            $risk = 'high';
            $reasons[] = "高危不可逆动作类型：{$actionType}";
        }
        if ($audienceSize > $maxBatchAuto) {
            $risk = 'high';
            $reasons[] = sprintf('批量触达人数 %d 超出安全上限 %d', $audienceSize, $maxBatchAuto);
        }
        if (($spentToday + $estimatedCost) > $dailyBudget && $estimatedCost > 0.0) {
            $risk = 'high';
            $reasons[] = sprintf('预计花费 %.2f 将超出当日预算 %.2f', $spentToday + $estimatedCost, $dailyBudget);
        }
        foreach (['全额退款', '永久封号', '删除账号', '内部密钥'] as $kw) {
            if (str_contains($text, $kw)) {
                $risk = 'high';
                $reasons[] = "文案命中高风险敏感词：{$kw}";
                break;
            }
        }

        if ($risk === 'high') {
            return [
                'risk'              => 'high',
                'decision'          => 'blocked',
                'requires_approval' => false,
                'can_execute'       => false,
                'reasons'           => $reasons,
            ];
        }

        // ── Medium 风险（进人工审批队列）──
        if ($explicitRisk === 'medium'
            || !empty($policy['force_approval'])
            || in_array($actionType, ['discount_coupon', 'issue_coupon', 'grant_offer', 'cart_rescue', 'churn_rescue', 'webhook_write', 'sms', 'ai.discount'], true)
            || $audienceSize > 5
            || str_contains($text, '优惠券')
            || str_contains($text, '折扣')) {
            $risk = 'medium';
            $reasons[] = "涉及商业激励/主动促单或外发动作（{$actionType}），按护栏归为 medium 风险";
        }

        // ── 静默期与跨渠道频控门禁 ──
        $inQuiet = $quietStart > $quietEnd
            ? ($localHour >= $quietStart || $localHour < $quietEnd)
            : ($localHour >= $quietStart && $localHour < $quietEnd);
        if ($inQuiet && empty($policy['ignore_quiet_hours'])) {
            $reasons[] = sprintf('命中静默期 %02d:00-%02d:00（当前本地 %02d:00），已延迟执行', $quietStart, $quietEnd, $localHour);
            return [
                'risk'              => $risk,
                'decision'          => 'deferred',
                'requires_approval' => $risk === 'medium' && !$autoApproveMedium,
                'can_execute'       => false,
                'reasons'           => $reasons,
            ];
        }

        $memberKey = trim((string)($proposal['canonical_id'] ?? $proposal['email'] ?? ''));
        if ($memberKey !== '' && empty($policy['skip_frequency_cap'])) {
            $freqBlocked = false;
            if (isset($policy['frequency_used_today'], $policy['frequency_daily_limit'])) {
                $freqBlocked = (int)$policy['frequency_used_today'] >= (int)$policy['frequency_daily_limit'];
            } elseif (is_file(__DIR__ . '/FrequencyCap.php')) {
                require_once __DIR__ . '/FrequencyCap.php';
                if (function_exists('freq_can_send')) {
                    $check = freq_can_send($memberKey, $channel ?: 'email');
                    $freqBlocked = empty($check['allowed']);
                }
            }
            if ($freqBlocked) {
                $reasons[] = "命中跨渠道触达频控上限（channel={$channel}）";
                return [
                    'risk'              => $risk,
                    'decision'          => 'blocked_by_frequency',
                    'requires_approval' => false,
                    'can_execute'       => false,
                    'reasons'           => $reasons,
                ];
            }
        }

        if ($risk === 'medium' && !$autoApproveMedium) {
            return [
                'risk'              => 'medium',
                'decision'          => 'pending_approval',
                'requires_approval' => true,
                'can_execute'       => false,
                'reasons'           => $reasons,
            ];
        }

        if (!$reasons) {
            $reasons[] = '低风险常规引导动作，已通过静默期与频控护栏校验';
        }
        return [
            'risk'              => $risk,
            'decision'          => 'auto_approved',
            'requires_approval' => false,
            'can_execute'       => true,
            'reasons'           => $reasons,
        ];
    }

    /**
     * 提交并持久化一条 AI 决策提案（落 ul_ai_decisions）
     *
     * @param array<string,mixed> $proposal
     * @param array<string,mixed> $policy
     * @return array<string,mixed>
     */
    function ul_decision_submit(array $proposal, array $policy = []): array {
        ul_native_ensure();
        $eval = ul_risk_classify($proposal, $policy);
        $id = 'aid_' . substr(bin2hex(random_bytes(8)), 0, 12);
        $now = gmdate('Y-m-d\TH:i:s\Z');

        Database::execute(
            "INSERT INTO ul_ai_decisions (id, canonical_id, stage, action_type, channel, risk, status, reasons_json, payload_json, operator, note, created_at, updated_at)
             VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)",
            [
                $id,
                (string)($proposal['canonical_id'] ?? ''),
                (string)($proposal['stage'] ?? ''),
                (string)($proposal['action_type'] ?? 'email'),
                (string)($proposal['channel'] ?? 'email'),
                $eval['risk'],
                $eval['decision'],
                json_encode($eval['reasons'], JSON_UNESCAPED_UNICODE),
                json_encode($proposal, JSON_UNESCAPED_UNICODE),
                '',
                '',
                $now,
                $now,
            ]
        );

        return array_merge(['ok' => true, 'decision_id' => $id, 'created_at' => $now], $eval);
    }

    /**
     * 人工批准一条 pending_approval（中风险）决策；严禁批准 high/blocked 提案
     *
     * @return array<string,mixed>
     */
    function ul_decision_approve(string $decisionId, string $operator, string $note = ''): array {
        ul_native_ensure();
        $rows = Database::query("SELECT * FROM ul_ai_decisions WHERE id = ? LIMIT 1", [$decisionId]);
        if (!$rows) return ['ok' => false, 'error' => 'decision_not_found'];
        $d = $rows[0];
        if ((string)$d['risk'] === 'high' || (string)$d['status'] === 'blocked') {
            return ['ok' => false, 'error' => 'high_risk_cannot_be_approved'];
        }
        if ((string)$d['status'] !== 'pending_approval') {
            return ['ok' => false, 'error' => 'not_pending_approval', 'status' => (string)$d['status']];
        }
        $now = gmdate('Y-m-d\TH:i:s\Z');
        Database::execute(
            "UPDATE ul_ai_decisions SET status = 'approved', operator = ?, note = ?, updated_at = ? WHERE id = ?",
            [$operator, $note, $now, $decisionId]
        );
        return ['ok' => true, 'decision_id' => $decisionId, 'status' => 'approved', 'operator' => $operator];
    }

    /**
     * 人工驳回一条 pending_approval 决策
     *
     * @return array<string,mixed>
     */
    function ul_decision_reject(string $decisionId, string $operator, string $note = ''): array {
        ul_native_ensure();
        $rows = Database::query("SELECT * FROM ul_ai_decisions WHERE id = ? LIMIT 1", [$decisionId]);
        if (!$rows) return ['ok' => false, 'error' => 'decision_not_found'];
        if ((string)$rows[0]['status'] !== 'pending_approval') {
            return ['ok' => false, 'error' => 'not_pending_approval', 'status' => (string)$rows[0]['status']];
        }
        $now = gmdate('Y-m-d\TH:i:s\Z');
        Database::execute(
            "UPDATE ul_ai_decisions SET status = 'rejected', operator = ?, note = ?, updated_at = ? WHERE id = ?",
            [$operator, $note, $now, $decisionId]
        );
        return ['ok' => true, 'decision_id' => $decisionId, 'status' => 'rejected', 'operator' => $operator];
    }

    /**
     * 列出 AI 决策记录
     *
     * @return list<array<string,mixed>>
     */
    function ul_decision_list(?string $status = null, int $limit = 50): array {
        ul_native_ensure();
        $limit = max(1, min(200, $limit));
        if ($status !== null && $status !== '') {
            $rows = Database::query("SELECT * FROM ul_ai_decisions WHERE status = ? ORDER BY created_at DESC LIMIT {$limit}", [$status]);
        } else {
            $rows = Database::query("SELECT * FROM ul_ai_decisions ORDER BY created_at DESC LIMIT {$limit}");
        }
        foreach ($rows as &$r) {
            $r['reasons'] = json_decode((string)($r['reasons_json'] ?? '[]'), true) ?: [];
            $r['payload'] = json_decode((string)($r['payload_json'] ?? '{}'), true) ?: [];
        }
        unset($r);
        return $rows;
    }
}
