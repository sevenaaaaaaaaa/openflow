<?php
declare(strict_types=1);
/**
 * FlowCron —— Flow 家族无人值守定时心跳协调器（挂载于 api/cron.php）
 *
 * 按各自合理周期自动调度四项后台自运转任务（单项异常互不阻塞，状态落盘防重）：
 *   1. payflow_subscriptions （每 15 分钟）：pf_subscription_process_due() — 1/3/5 天续费重试与宽限期降级
 *   2. payflow_commissions   （每 60 分钟）：pf_commission_unfreeze() — 冻结期满佣金自动解冻
 *   3. userloop_loops        （每 15 分钟）：自动扫描 verifying 状态 Loop，对照 EventStore 结案（verified / failed）
 *   4. learnflow_health      （每日一次）  ：lf_daily_health_check() — 识别停滞 ≥3 天风险学员并生成护栏提案
 */

if (!function_exists('flow_cron_state_file')) {

    function flow_cron_state_file(): string {
        return DATA_DIR . '/flow-cron-state.json';
    }

    /**
     * 执行一轮 Flow 家族自主心跳
     *
     * @param array<string,mixed> $opts  now_ts(int), force(bool), stalled_days(int=3)
     * @return array<string,mixed>
     */
    function flow_cron_run(array $opts = []): array {
        $now = isset($opts['now_ts']) ? (int)$opts['now_ts'] : time();
        $today = date('Y-m-d', $now);
        $force = !empty($opts['force']);
        $stalledDays = max(1, (int)($opts['stalled_days'] ?? 3));

        $stateFile = flow_cron_state_file();
        $state = is_file($stateFile) ? (json_decode((string)@file_get_contents($stateFile), true) ?: []) : [];
        if (!is_array($state)) $state = [];

        $out = [
            'payflow_subscriptions' => ['status' => 'skipped'],
            'payflow_commissions'   => ['status' => 'skipped'],
            'userloop_loops'        => ['status' => 'skipped'],
            'learnflow_health'      => ['status' => 'skipped'],
            'seo_reports'           => ['status' => 'skipped'],
            'db_hygiene'            => ['status' => 'skipped'],
            'growth_flywheel'       => ['status' => 'skipped'],
            'userloop_growth'       => ['status' => 'skipped'],
        ];
        $dirty = false;

        // ── 1. PayFlow 订阅到期续费 / 1-3-5 天失败重试 / 宽限期降级 / 异常巡检（每 15 分钟）──
        $lastSubTs = (int)($state['payflow_subscriptions']['ts'] ?? 0);
        if ($force || ($now - $lastSubTs) >= 900) {
            try {
                require_once __DIR__ . '/PayFlowChannels.php';
                require_once __DIR__ . '/PayFlowExceptions.php';
                $res = pf_subscription_process_due($now);
                $res['reconciliation'] = pf_reconcile();
                $res['exceptions'] = pf_exceptions_scan($now);
                $out['payflow_subscriptions'] = ['status' => 'done', 'result' => $res];
                $state['payflow_subscriptions'] = ['ts' => $now, 'at' => date('Y-m-d H:i:s', $now), 'result' => $res];
                $dirty = true;
            } catch (\Throwable $e) {
                $out['payflow_subscriptions'] = ['status' => 'error', 'error' => $e->getMessage()];
            }
        }

        // ── 2. PayFlow 冻结佣金到期自动解冻（每 60 分钟）──
        $lastCommTs = (int)($state['payflow_commissions']['ts'] ?? 0);
        if ($force || ($now - $lastCommTs) >= 3600) {
            try {
                require_once __DIR__ . '/PayFlowCommerce.php';
                $unfrozen = pf_commission_unfreeze($now);
                $out['payflow_commissions'] = ['status' => 'done', 'unfrozen' => $unfrozen];
                $state['payflow_commissions'] = ['ts' => $now, 'at' => date('Y-m-d H:i:s', $now), 'unfrozen' => $unfrozen];
                $dirty = true;
            } catch (\Throwable $e) {
                $out['payflow_commissions'] = ['status' => 'error', 'error' => $e->getMessage()];
            }
        }

        // ── 3. UserLoop 验证态机自动核验结案（每 15 分钟）──
        $lastLoopTs = (int)($state['userloop_loops']['ts'] ?? 0);
        if ($force || ($now - $lastLoopTs) >= 900) {
            try {
                require_once __DIR__ . '/UserLoopNative.php';
                require_once __DIR__ . '/EventStore.php';
                $verifying = ul_loop_list('verifying', 100);
                $verifiedCnt = 0;
                $failedCnt = 0;
                $pendingCnt = 0;
                foreach ($verifying as $lp) {
                    $cid = (string)($lp['canonical_id'] ?? '');
                    $goal = (string)($lp['goal_event'] ?? '');
                    $observed = [];
                    if ($cid !== '' && $goal !== '') {
                        $rows = EventStore::query(
                            "SELECT event, created_at, ts FROM events WHERE (uid = ? OR member_email = ?) AND event = ? ORDER BY id DESC LIMIT 20",
                            [$cid, $cid, $goal]
                        );
                        foreach ($rows as $r) {
                            $tsMs = (int)($r['ts'] ?? 0);
                            $evAt = $tsMs > 0
                                ? gmdate('Y-m-d\TH:i:s\Z', (int)floor($tsMs / 1000))
                                : (string)$r['created_at'];
                            $observed[] = ['event' => (string)$r['event'], 'created_at' => $evAt];
                        }
                    }
                    $vr = ul_loop_verify((string)$lp['id'], $observed, $now);
                    $st = (string)($vr['status'] ?? 'verifying');
                    if ($st === 'verified') $verifiedCnt++;
                    elseif ($st === 'failed') $failedCnt++;
                    else $pendingCnt++;
                }
                $res = ['checked' => count($verifying), 'verified' => $verifiedCnt, 'failed' => $failedCnt, 'pending' => $pendingCnt];
                $out['userloop_loops'] = ['status' => 'done', 'result' => $res];
                $state['userloop_loops'] = ['ts' => $now, 'at' => date('Y-m-d H:i:s', $now), 'result' => $res];
                $dirty = true;
            } catch (\Throwable $e) {
                $out['userloop_loops'] = ['status' => 'error', 'error' => $e->getMessage()];
            }
        }

        // ── 4. LearnFlow 每日学院风险学员体检与护栏提案（每日一次）──
        $lastLfDate = (string)($state['learnflow_health']['date'] ?? '');
        if ($force || $lastLfDate !== $today) {
            try {
                require_once __DIR__ . '/LearnFlowAcademy.php';
                $hc = lf_daily_health_check($stalledDays, $now);
                $submitted = 0;
                foreach (array_slice((array)($hc['risk_students'] ?? []), 0, 50) as $rs) {
                    $sub = ul_decision_submit([
                        'canonical_id'  => (string)($rs['email'] ?? ''),
                        'stage'         => 'activated',
                        'action_type'   => 'study_nudge',
                        'channel'       => 'email',
                        'audience_size' => 1,
                        'subject'       => '学习进度陪伴提醒：' . (string)($rs['course_slug'] ?? ''),
                        'body'          => (string)($rs['reason'] ?? ''),
                    ], ['local_hour' => 10, 'skip_frequency_cap' => true]);
                    if (!empty($sub['ok'])) $submitted++;
                }
                $summary = [
                    'active'          => $hc['total_active'],
                    'completed'       => $hc['completed'],
                    'completion_rate' => $hc['completion_rate'],
                    'risk_count'      => count($hc['risk_students']),
                    'decisions_saved' => $submitted,
                ];
                $out['learnflow_health'] = ['status' => 'done', 'summary' => $summary];
                $state['learnflow_health'] = ['date' => $today, 'ts' => $now, 'at' => date('Y-m-d H:i:s', $now), 'summary' => $summary];
                $dirty = true;
            } catch (\Throwable $e) {
                $out['learnflow_health'] = ['status' => 'error', 'error' => $e->getMessage()];
            }
        }

        // ── 5. SEO 周报 / 月报强制环比自动成稿（每周一 / 每月 1 日幂等生成）──
        $weekKey = date('o-\WW', $now);
        $monthKey = date('Y-m', $now);
        $isMon = ((int)date('N', $now)) === 1;
        $isFirstDay = ((int)date('j', $now)) === 1;
        $lastSeoWeek = (string)($state['seo_reports']['week_key'] ?? '');
        $lastSeoMonth = (string)($state['seo_reports']['month_key'] ?? '');
        if ($force || ($isMon && $lastSeoWeek !== $weekKey) || ($isFirstDay && $lastSeoMonth !== $monthKey)) {
            try {
                require_once __DIR__ . '/SeoReportSystem.php';
                $generated = [];
                if ($force || ($isMon && $lastSeoWeek !== $weekKey)) {
                    $wr = seo_report_generate('weekly', ['anchor_date' => $today, 'enqueue_decay' => true]);
                    if (!empty($wr['ok'])) {
                        $generated['weekly'] = (string)$wr['report']['id'];
                        $state['seo_reports']['week_key'] = $weekKey;
                    }
                }
                if ($force || ($isFirstDay && $lastSeoMonth !== $monthKey)) {
                    $mr = seo_report_generate('monthly', ['anchor_date' => $today, 'enqueue_decay' => true]);
                    if (!empty($mr['ok'])) {
                        $generated['monthly'] = (string)$mr['report']['id'];
                        $state['seo_reports']['month_key'] = $monthKey;
                    }
                }
                if ($generated) {
                    $state['seo_reports']['at'] = date('Y-m-d H:i:s', $now);
                    $out['seo_reports'] = ['status' => 'done', 'generated' => $generated];
                    $dirty = true;
                }
            } catch (\Throwable $e) {
                $out['seo_reports'] = ['status' => 'error', 'error' => $e->getMessage()];
            }
        }

        // ── 6. SQLite 热库每日轻量保洁（清理 >14 天爬虫日志与 >30 天无身份僵尸匿名客户 + WAL checkpoint）──
        $lastDbDate = (string)($state['db_hygiene']['date'] ?? '');
        if ($force || $lastDbDate !== $today) {
            try {
                require_once __DIR__ . '/Database.php';
                $conn = Database::conn();
                $botCutoff = date('Y-m-d H:i:s', $now - 14 * 86400);
                $anonCutoff = date('Y-m-d H:i:s', $now - 30 * 86400);
                $prunedBots = 0;
                $prunedAnonCust = 0;
                if (Database::query("SELECT 1 FROM sqlite_master WHERE type='table' AND name='events_bot' LIMIT 1")) {
                    $st = $conn->prepare("DELETE FROM events_bot WHERE created_at < ?");
                    $st->execute([$botCutoff]);
                    $prunedBots = $st->rowCount();
                }
                if (Database::query("SELECT 1 FROM sqlite_master WHERE type='table' AND name='cdp_customers' LIMIT 1")) {
                    $st = $conn->prepare("DELETE FROM cdp_customers WHERE (email='' OR email IS NULL) AND (member_id='' OR member_id IS NULL) AND last_seen < ?");
                    $st->execute([$anonCutoff]);
                    $prunedAnonCust = $st->rowCount();
                }
                try { $conn->exec("PRAGMA wal_checkpoint(TRUNCATE)"); } catch (\Throwable $e) {}
                $hyg = ['pruned_events_bot' => $prunedBots, 'pruned_anon_customers' => $prunedAnonCust];
                $out['db_hygiene'] = ['status' => 'done', 'summary' => $hyg];
                $state['db_hygiene'] = ['date' => $today, 'ts' => $now, 'at' => date('Y-m-d H:i:s', $now), 'summary' => $hyg];
                $dirty = true;
            } catch (\Throwable $e) {
                $out['db_hygiene'] = ['status' => 'error', 'error' => $e->getMessage()];
            }
        }

        // ── 7. 增长飞轮 & 效果回流：执行验证倒计时回流 + 每日扫描 /partner 裂变候选 + 每周一经营复盘单 ──
        $lastFwDate = (string)($state['growth_flywheel']['date'] ?? '');
        $lastFwWeek = (string)($state['growth_flywheel']['week_key'] ?? '');
        $lastAeTs = (int)($state['growth_flywheel']['ae_ts'] ?? 0);
        if ($force || ($now - $lastAeTs) >= 900 || $lastFwDate !== $today || ($isMon && $lastFwWeek !== $weekKey)) {
            try {
                require_once __DIR__ . '/GrowthFlywheelLoop.php';
                require_once __DIR__ . '/ActionExecutor.php';
                $fwRes = [];
                if ($force || ($now - $lastAeTs) >= 900) {
                    $fwRes['action_verify'] = ae_verify_due($now);
                    // 二期 8：inFlow 14 天验证项到期自动结算
                    if (is_file(__DIR__ . '/InFlowWorkspace.php')) {
                        require_once __DIR__ . '/InFlowWorkspace.php';
                        if (function_exists('inflow_settle_due_verifications')) {
                            $fwRes['inflow_verify'] = inflow_settle_due_verifications($now);
                        }
                    }
                    // 二期 6：MFlow 分发效果按 UTM 定期回流
                    if (is_file(__DIR__ . '/MFlowFactory.php')) {
                        require_once __DIR__ . '/MFlowFactory.php';
                        if (function_exists('mflow_distribution_sync_metrics')) {
                            $fwRes['dist_metrics'] = mflow_distribution_sync_metrics();
                        }
                    }
                    $state['growth_flywheel']['ae_ts'] = $now;
                }
                if ($force || $lastFwDate !== $today) {
                    $scan = flywheel_scan_partner_candidates();
                    $fwRes['partner_scan'] = ['scanned' => (int)($scan['scanned'] ?? 0), 'created' => (int)($scan['created'] ?? 0)];
                    $state['growth_flywheel']['date'] = $today;
                }
                if ($force || ($isMon && $lastFwWeek !== $weekKey)) {
                    $wr = flywheel_generate_weekly_review(['now_ts' => $now]);
                    $fwRes['weekly_review'] = (string)($wr['review']['id'] ?? '');
                    $state['growth_flywheel']['week_key'] = $weekKey;
                }
                $state['growth_flywheel']['at'] = date('Y-m-d H:i:s', $now);
                $out['growth_flywheel'] = ['status' => 'done', 'summary' => $fwRes];
                $dirty = true;
            } catch (\Throwable $e) {
                $out['growth_flywheel'] = ['status' => 'error', 'error' => $e->getMessage()];
            }
        }

        // ── 8. UserLoop 增长 Loop 自转：自动汇总洞察 + 回验轮次 + 有效后放量（每 15 分钟）──
        $lastUlgTs = (int)($state['userloop_growth']['ts'] ?? 0);
        if ($force || ($now - $lastUlgTs) >= 900) {
            try {
                require_once __DIR__ . '/UserLoopEngine.php';
                $ug = ulo_heartbeat($now, false);
                $out['userloop_growth'] = ['status' => 'done', 'result' => $ug];
                $state['userloop_growth'] = ['ts' => $now, 'at' => date('Y-m-d H:i:s', $now), 'result' => $ug];
                $dirty = true;
            } catch (\Throwable $e) {
                $out['userloop_growth'] = ['status' => 'error', 'error' => $e->getMessage()];
            }
        }

        if ($dirty) {
            @mkdir(dirname($stateFile), 0755, true);
            @file_put_contents($stateFile, json_encode($state, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), LOCK_EX);
        }

        return $out;
    }
}
