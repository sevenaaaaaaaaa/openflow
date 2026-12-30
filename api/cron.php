<?php
/**
 * Scheduled Publisher — call via cron: * * * * * curl https://example.com/api/cron.php
 * Publishes articles with publish_at <= now and status = draft
 */
require_once __DIR__ . '/../admin/config.php';
require_once __DIR__ . '/../lib/AutomationSystem.php';
require_once __DIR__ . '/../lib/SubscriptionSystem.php';
require_once __DIR__ . '/../lib/AnalyticsSystem.php';
require_once __DIR__ . '/../lib/StorageSystem.php';
require_once __DIR__ . '/../lib/ModerationSystem.php';
require_once __DIR__ . '/../lib/WechatMp.php';
require_once __DIR__ . '/../lib/SocialPublisher.php';
require_once __DIR__ . '/../lib/Database.php';

// Require cron secret token for authentication
$cronSecret = json_read(DATA_DIR . '/cron_secret.json')['secret'] ?? '';
$requestSecret = $_GET['secret'] ?? $_SERVER['HTTP_X_CRON_SECRET'] ?? '';

if (empty($cronSecret)) {
    // Generate and save a new cron secret if none exists
    $cronSecret = bin2hex(random_bytes(32));
    json_write(DATA_DIR . '/cron_secret.json', ['secret' => $cronSecret]);
}

if (!hash_equals($cronSecret, $requestSecret)) {
    http_response_code(401);
    echo json_encode(['ok' => false, 'error' => '需要有效的 cron secret']);
    exit;
}

// 注：CDP 画像 → cdp_customers 的渠道写入不放这里。全量 cdp_profiles_export() 要跑分钟级，
// 会被 cron 的 curl --max-time 55 掐断；改为在 CdpSystem::track() 里按事件单行写入（见 cdp_set_channel_once）。

// ── AI 后台任务的执行时段（lib/AiSchedule.php）──
// 只在工作日凌晨窗口（默认 00:00–06:00）放行；周末/法定节假日不跑。
// 标记之后，本次 cron 里任何 AiCenter 调用都会被时段闸二次把关，且超时压到窗口结束前。
// 定时发布、邮件、Webhook、收款等「重要任务」不调 AI，不受影响。
require_once __DIR__ . '/../lib/AiSchedule.php';
$GLOBALS['OF_AI_BACKGROUND'] = true;
$__aiWin = AiSchedule::decision();
$__aiOk  = $__aiWin['allowed'];
$__aiSkip = ['status' => 'skipped', 'detail' => $__aiWin['reason']];

$published = 0;
foreach (get_articles() as $a) {
    $publishAt = $a['publish_at'] ?? '';
    if (($a['status'] ?? 'draft') === 'published') continue;
    if (empty($publishAt)) continue;
    if ($publishAt <= date('Y-m-d H:i:s')) {
        $a['status'] = 'published';
        $a['published_at'] = date('Y-m-d H:i:s');
        save_article($a['id'], $a);
        $published++;

        // IndexNow ping
        if (!empty($a['slug'])) {
            $protocol = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on' ? 'https' : 'http');
            $url = $protocol . '://' . ($_SERVER['HTTP_HOST'] ?? '') . '/article/' . $a['slug'];
            indexnow_ping($url);
        }
    }
}

// 处理自动化延迟队列
automation_process_queue();
// 画布延时续跑（kind=canvas 的队列项）
try {
    if (!function_exists('canvas_process_queue')) require_once __DIR__ . '/../lib/CanvasSystem.php';
    if (function_exists('canvas_process_queue')) canvas_process_queue();
} catch (\Throwable $e) {}
// ④ 定时 newsletter 发送（Revue 式定时）
try { require_once __DIR__ . '/../lib/MailCampaign.php'; require_once __DIR__ . '/../lib/BillionMail.php'; nl_process_schedule(); } catch (\Throwable $e) {}

// CRM 未跟进提醒（每天最多跑一次；线索超过 N 天没跟进就提醒负责人）
try {
    require_once __DIR__ . '/../lib/CrmSystem.php';
    require_once __DIR__ . '/../lib/NotifyChannels.php';
    $rmFile = DATA_DIR . '/crm_reminder_run.json';
    $lastRun = json_read($rmFile)['date'] ?? '';
    if ($lastRun !== date('Y-m-d')) {
        $crmCfg = json_read(DATA_DIR . '/crm_settings.json');
        $days = max(1, (int)($crmCfg['followup_days'] ?? 7));   // 阈值可配，默认 7 天
        $res = crm_send_followup_reminders($days);
        json_write($rmFile, ['date' => date('Y-m-d'), 'result' => $res]);
    }
} catch (Exception $e) {}

// 重复任务：完成的实例 → 生成下一个实例（幂等；页面里完成时也会即时生成一次）
try {
    if (is_file(__DIR__ . '/../lib/ProjectSystem.php')) {
        require_once __DIR__ . '/../lib/ProjectSystem.php';
        $rpFile = DATA_DIR . '/project_repeat_run.json';
        if (time() - (int) (json_read($rpFile)['ts'] ?? 0) >= 900) {
            $made = ps_repeat_spawn_due();
            json_write($rpFile, ['ts' => time(), 'spawned' => $made]);
        }
    }
} catch (Exception $e) {}

// 项目任务到期提醒（每 15 分钟扫一次；同一任务同一到期日只提醒一次）
// 两条腿：外部 IM 渠道 + 负责人邮件。**只要有一条腿能送达就落幂等键**，
// 两条都不通（没配渠道 / 负责人没填邮箱 / 没配备用收件人）就不落键——等配好再提醒，不静默吞掉。
try {
    if (is_file(__DIR__ . '/../lib/ProjectSystem.php')) {
        require_once __DIR__ . '/../lib/ProjectSystem.php';
        require_once __DIR__ . '/../lib/NotifyChannels.php';
        require_once __DIR__ . '/../lib/MailChannel.php';
        $trFile = DATA_DIR . '/project_reminder_run.json';
        if (time() - (int) (json_read($trFile)['ts'] ?? 0) >= 900) {
            $ch = notify_channels();
            $imReady = false;
            foreach (['wecom', 'feishu', 'slack', 'whatsapp'] as $c) {
                if (!empty($ch[$c]['enabled']) && !empty($ch[$c]['webhook'])) { $imReady = true; break; }
            }
            $mc = mail_channels();
            $mkey = (string) ($mc['_default'] ?? 'smtp');
            $mailReady = !empty($mc[$mkey]['enabled']) || !empty($mc['smtp']['enabled']);
            $sent = [];
            if ($imReady || $mailReady) {
                $sent = ps_notify_due_reminders(static function (array $r) use ($imReady, $mailReady): bool {
                    $m = ps_reminder_text($r);
                    $link = rtrim(SITE_URL, '/') . '/today?view=team&project=' . urlencode((string) ($r['project'] ?? ''));
                    $delivered = false;
                    if ($imReady) {
                        try { notify_channels_send($m['title'], $m['body'], $link); $delivered = true; } catch (\Throwable $e) {}
                    }
                    if ($mailReady) {
                        $to = ps_reminder_recipients((array) ($r['task'] ?? []));
                        if ($to !== []) {
                            $html = '<p style="font-size:15px;font-weight:600;margin:0 0 8px">' . htmlspecialchars($m['title']) . '</p>'
                                . '<p style="margin:0 0 10px;line-height:1.7">' . nl2br(htmlspecialchars($m['body'])) . '</p>'
                                . '<p style="margin:0 0 4px"><a href="' . htmlspecialchars($link) . '">在团队视角打开</a></p>'
                                . '<p style="color:#888;font-size:12px;margin:12px 0 0">来自团队视角的任务提醒，可在后台「通知渠道」里关闭或改收件人。</p>';
                            foreach ($to as $em) {
                                try { if (mail_send($em, $m['title'], $html)) $delivered = true; } catch (\Throwable $e) {}
                            }
                        }
                    }
                    return $delivered;
                });
            }
            json_write($trFile, ['ts' => time(), 'im' => $imReady, 'mail' => $mailReady, 'sent' => $sent]);
        }
    }
} catch (Exception $e) {}

// 外部数据连接器定时同步（REST API / CSV 拉取）
try {
    require_once __DIR__ . '/../lib/DataSync.php';
    datasync_run_all();
} catch (Exception $e) {}

// 活动开始前提醒（报名者：开始前 2 小时提醒，每小时检查一次，防重复）
try {
    require_once __DIR__ . '/../lib/MessageSystem.php';    $events = json_read(DATA_DIR . '/events/index.json');
    $regs = json_read(DATA_DIR . '/event-registrations.json');
    $remindedFile = DATA_DIR . '/event-reminded.json';
    $reminded = json_read($remindedFile);
    $changed = false;
    foreach ($events as $ev) {
        if (($ev['status'] ?? '') !== 'published' || empty($ev['start_date'])) continue;
        $start = strtotime($ev['start_date']);
        if ($start < time() + 2 * 3600 && $start > time() - 1800) { // 开始前 2 小时内
            foreach (($regs[$ev['id']] ?? []) as $r) {
                $rid = ($r['id'] ?? '') ?: ($r['member_id'] ?? '');
                if ($rid === '' || isset($reminded[$rid])) continue;
                $reminded[$rid] = date('Y-m-d H:i:s');
                $changed = true;
                try { inbox_send($r['member_id'] ?? '', '🔔 活动即将开始：' . ($ev['title'] ?? ''), "你报名的活动「{$ev['title']}」将在 " . substr($ev['start_date'], 0, 16) . " 开始\n" . (($ev['event_type'] ?? '') === 'online' ? '线上参与' : '地点：' . ($ev['location'] ?? ''))); } catch (Throwable $e) {}
            }
        }
    }
    if ($changed) json_write($remindedFile, array_slice($reminded, -5000));
} catch (Exception $e) {}

// 转化漏斗级巡检（每 6 小时，对比 7 天转化率环比）
try {
    require_once __DIR__ . '/../lib/FunnelGuard.php';
    $fg = json_read(funnel_guard_file());
    if (empty($fg) || strtotime($fg['scanned_at'] ?? '2000-01-01') < time() - 6 * 3600) {
        $report = funnel_guard_scan();
        if (($report['alerts'] ?? 0) > 0) {
            require_once __DIR__ . '/../lib/MessageSystem.php';
            try { notify('funnel', '🚨 转化漏斗告警', $report['alerts'] . ' 个页面/渠道转化率骤降，点击查看详情', '/funnel-guard'); } catch (Throwable $e) {}
        }
    }
} catch (Exception $e) {}

// 报表邮件订阅推送（每日 9 点 / 每周一早）
try {
    $subs = json_read(DATA_DIR . '/report-subscribers.json');
    $today = date('Y-m-d');
    $isMonday = date('N') === '1';
    $sentFile = DATA_DIR . '/report-sent.json';
    $sent = json_read($sentFile);
    $needSend = [];
    foreach ($subs as $s) {
        if (empty($s['email'])) continue;
        $period = $s['period'] ?? 'daily';
        $key = ($period === 'weekly' ? 'w' : 'd') . ':' . $s['email'] . ':' . $today;
        if (($period === 'daily' && ($sent[$key] ?? 0) === 0) || ($period === 'weekly' && $isMonday && ($sent[$key] ?? 0) === 0)) {
            $needSend[] = $s['email'];
            $sent[$key] = 1;
        }
    }
    if (!empty($needSend)) {
        require_once __DIR__ . '/../lib/DashboardSystem.php';
        $html = report_build_html();
        $subject = '【经营报表】' . $today;
        foreach ($needSend as $em) report_send_mail($em, $subject, $html);
        json_write($sentFile, array_slice($sent, -2000));
    }
} catch (Exception $e) {}

// 自动化运行与 Token 消耗简报（每天清晨 / 傍晚各一封，发给管理员；当天发过不重发）
$opsDigest = ['status' => 'skipped'];
try {
    require_once __DIR__ . '/../lib/OpsDigest.php';
    $opsDigest = ops_digest_maybe_send();
} catch (Throwable $e) { $opsDigest = ['status' => 'error', 'detail' => $e->getMessage()]; }

// 多平台内容定时发布
try { SocialPublisher::processQueue(); } catch (Exception $e) {}

// 微信定时群发（到点执行）
$wxMassFile = DATA_DIR . '/wechat-mass.json';
$wxMass = json_read($wxMassFile);
$wxMassRemaining = [];
$wxSent = 0;
foreach ($wxMass as $task) {
    if (($task['status'] ?? '') === 'sent') continue;
    if (strtotime($task['send_at'] ?? '') > time()) { $wxMassRemaining[] = $task; continue; }
    // 到点执行
    try {
        $contentBody = $task['msg_type'] === 'text' ? ['content' => $task['content']] : ['media_id' => $task['media_id'] ?? ''];
        if (($task['target'] ?? 'all') === 'tag' && !empty($task['tag_id'])) {
            $r = WechatMp::massSendByTag($contentBody, $task['msg_type'], (int)$task['tag_id']);
        } else {
            $r = WechatMp::massSendByTag($contentBody, $task['msg_type'], 0);
        }
        if (($r['errcode'] ?? 1) === 0) {
            $task['status'] = 'sent';
            $task['sent_at'] = date('Y-m-d H:i:s');
            $wxSent++;
        } else {
            $task['status'] = 'failed';
            $task['error'] = $r['errmsg'] ?? '未知';
        }
        $wxMassRemaining[] = $task;
    } catch (Exception $e) {
        $task['status'] = 'failed';
        $task['error'] = $e->getMessage();
        $wxMassRemaining[] = $task;
    }
}
if (count($wxMass) > 0) json_write($wxMassFile, $wxMassRemaining);

// 订阅过期检查 + 自动续费 + 到期提醒（启用 PayFlow 时统一由 FlowCron 负责续费，避免双轨重复出单）
sub_expire_check();
if (function_exists('sub_attempt_renewals') && !(class_exists('PluginSystem') && PluginSystem::is_enabled('payflow-commerce'))) {
    sub_attempt_renewals();
}
if (function_exists('sub_send_reminders')) sub_send_reminders();

// CAPI 回传 worker：把待发送的转化事件回传广告平台（此前 conversion_events.json 只进不出）
$convRun = ['status' => 'skipped'];
try { require_once __DIR__ . '/../lib/ConversionApi.php'; $convRun = array_merge(['status' => 'ok'], conv_process()); } catch (Throwable $e) { $convRun = ['status' => 'error', 'detail' => $e->getMessage()]; }

// 记录本次 cron 运行时间（系统体检据此判断定时任务是否正常）
json_write(DATA_DIR . '/cron-last.json', ['ts' => time(), 'at' => date('Y-m-d H:i:s')]);

// 每日存储维护（每 6 小时一次的频率保护）
$lastMaintain = (int)(json_read(DATA_DIR . '/storage-maintain.json')['ts'] ?? 0);
if (time() - $lastMaintain > 6 * 3600) {
    storage_maintain();
    json_write(DATA_DIR . '/storage-maintain.json', ['ts' => time()]);
}

// 定期风控扫描（每 12 小时）
$lastMod = (int)(json_read(DATA_DIR . '/mod-scan.json')['ts'] ?? 0);
if (time() - $lastMod > 12 * 3600) {
    try { mod_scan_all(); } catch (Exception $e) {}
    json_write(DATA_DIR . '/mod-scan.json', ['ts' => time()]);
}

// 流失预警扫描（通知管理员，不自动发送）
$atRisk = analytics_at_risk();
if (count($atRisk) > 0) {
    $names = array_slice(array_column($atRisk, 'name'), 0, 5);
    notify('运营', '流失预警：' . count($atRisk) . ' 位用户可挽回', implode('、', array_filter($names)) . '…', 'admin/analytics.php');
}

// 自我进化扫描（每 6 小时体检一次，发现改进点）
$lastEvolve = (int)(json_read(DATA_DIR . '/evolution-scan.json')['ts'] ?? 0);
if (time() - $lastEvolve > 6 * 3600) {
    try {
        $evolveResult = SelfEvolve::runScan();
        json_write(DATA_DIR . '/evolution-scan.json', ['ts' => time()]);
        // 自我进化台账：落一次指标快照 + 结算到期验证（没有对比快照时保持待验证，不假装改善）
        try {
            if (is_file(__DIR__ . '/../lib/EvolutionLedger.php')) {
                require_once __DIR__ . '/../lib/EvolutionLedger.php';
                EvolutionLedger::snapshot();
                $settled = EvolutionLedger::settle();
                if ($settled !== []) json_write(DATA_DIR . '/evolution-settle.json', ['ts' => time(), 'settled' => $settled]);
            }
        } catch (\Throwable $e) {}
        // 建议过期清理（每 24 小时）
        $lastExpire = (int)(json_read(DATA_DIR . '/evolution-expire.json')['ts'] ?? 0);
        if (time() - $lastExpire > 24 * 3600) {
            SelfEvolve::expireStale(30);
            json_write(DATA_DIR . '/evolution-expire.json', ['ts' => time()]);
        }
        // 发现严重问题则通知
        $critical = array_filter(SelfEvolve::state()['suggestions'] ?? [], fn($s) => ($s['status'] ?? 'open') === 'open' && ($s['severity'] ?? '') === 'critical');
        if (count($critical) > 0) {
            notify('进化', '自我体检发现 ' . count($critical) . ' 个严重问题', '进入自我进化中心查看建议', 'admin/evolution.php');
        }
    } catch (Throwable $e) {}
}

// 增长驱动引擎（每 6 小时自动推一轮，主动驱动网站前进）
$lastDriver = (int)(json_read(DATA_DIR . '/driver-scan.json')['ts'] ?? 0);
if ($__aiOk && time() - $lastDriver > 6 * 3600) {
    try {
        GrowthFlywheel::runCycle();
        json_write(DATA_DIR . '/driver-scan.json', ['ts' => time()]);
    } catch (Throwable $e) {}
}

// 预热 AI 运营洞察缓存（工作台秒开，避免首次访问阻塞 9 秒）
try {
    require_once __DIR__ . '/../lib/CdpInsight.php';
    $insightCache = DATA_DIR . '/cache/cdp-insight-30.json';
    $stale = true;
    if (is_file($insightCache)) {
        $c = json_decode(file_get_contents($insightCache), true);
        if (is_array($c) && ($c['_t'] ?? 0) > time() - 3600) $stale = false;
    }
    if ($stale && $__aiOk) { CdpInsight::generate(30); }
} catch (Throwable $e) {}

// 事件数据保留策略（每 24 小时清理 90 天前的埋点事件，防止数据库无限增长）
$lastEventsCleanup = (int)(json_read(DATA_DIR . '/events-cleanup.json')['ts'] ?? 0);
if (time() - $lastEventsCleanup > 24 * 3600) {
    try {
        $cutoff = date('Y-m-d H:i:s', strtotime('-90 days'));
        $removed = Database::execute("DELETE FROM events WHERE created_at < ?", [$cutoff]);
        // 顺手清理 heartbeat 噪音（保留最近 7 天）
        Database::execute("DELETE FROM events WHERE event = 'heartbeat' AND created_at < ?", [date('Y-m-d H:i:s', strtotime('-7 days'))]);
        json_write(DATA_DIR . '/events-cleanup.json', ['ts' => time()]);
        // 记录清理结果
        json_write(DATA_DIR . '/events-cleanup-log.json', ['ts' => time(), 'cutoff' => $cutoff]);
    } catch (Throwable $e) {}
}

// 数据保留策略：按后台配置的合规保留期清理过期事件与画像。
// 与上面 90 天兜底并存；retention_days=0 时跳过（默认不启用，行为不变）。
$consentPurge = ['skipped' => true];
try {
    require_once __DIR__ . '/../lib/ConsentSystem.php';
    $lastPurge = (int)(json_read(DATA_DIR . '/consent-purge.json')['ts'] ?? 0);
    if (time() - $lastPurge > 24 * 3600) {
        $consentPurge = consent_purge_expired();
        json_write(DATA_DIR . '/consent-purge.json', ['ts' => time(), 'result' => $consentPurge]);
    }
} catch (Throwable $e) {}

// ── Webhook 重投（P0-02）：首投失败的事件按指数退避在这里重发，耗尽转死信 ──
$webhookRetry = ['skipped' => true];
try {
    require_once __DIR__ . '/../lib/WebhookSystem.php';
    $webhookRetry = wh_process_queue(50);
} catch (Throwable $e) { $webhookRetry = ['error' => $e->getMessage()]; }

// ── 插件定时任务（PluginSystem::register_schedule 注册的到点执行）──
$pluginCron = ['ran' => 0];
try { $pluginCron = PluginSystem::run_schedules(); } catch (Throwable $e) { $pluginCron = ['error' => $e->getMessage()]; }

// ── Flow 家族无人值守心跳（PayFlow 1/3/5天订阅重试 + 佣金自动解冻 + UserLoop 自动验证 + LearnFlow 每日体检）──
$flowCron = ['status' => 'skipped'];
try {
    require_once __DIR__ . '/../lib/FlowCron.php';
    $flowCron = flow_cron_run();
} catch (Throwable $e) { $flowCron = ['error' => $e->getMessage()]; }

// ── 产品发现 Loop：每天跑一次（内部自判当天是否已跑）──
$scout = ['status' => 'skipped'];
try { $scout = $__aiOk ? ProductScout::dailyRun() : $__aiSkip; } catch (Throwable $e) { $scout = ['status' => 'error', 'detail' => $e->getMessage()]; }

// ── GEO 内容引擎：每天抓取→AI提炼→选题库（内部自判当天是否已跑）──
$geoRun = ['status' => 'skipped'];
try { require_once __DIR__ . '/../lib/GeoSystem.php'; $geoRun = $__aiOk ? geo_daily_run() : $__aiSkip; } catch (Throwable $e) { $geoRun = ['status' => 'error', 'detail' => $e->getMessage()]; }

// ── 热点雷达：每天一次多源抓取+聚类 ──
$trendRun = ['status' => 'skipped'];
try {
    $trLast = (string)(json_read(DATA_DIR . '/trends/last.json')['date'] ?? '');
    if ($__aiOk && $trLast !== date('Y-m-d')) {
        require_once __DIR__ . '/../lib/TrendRadar.php';
        $trendRun = trend_run(true);
        json_write(DATA_DIR . '/trends/last.json', ['date' => date('Y-m-d'), 'result' => $trendRun]);
    }
} catch (Throwable $e) { $trendRun = ['status' => 'error', 'detail' => $e->getMessage()]; }

// ── AI 岗位:每个在岗岗位每天交班一次(内部按日期防重) ──
$agentPostRun = [];
try { require_once __DIR__ . '/../lib/AgentPost.php'; $agentPostRun = $__aiOk ? agent_posts_cron() : $__aiSkip; } catch (Throwable $e) { $agentPostRun = ['error' => $e->getMessage()]; }

// ── 定时备份（后台「⏰ 定时备份」设置的执行者；此前该设置无处理器、无执行者）──
$backupRun = ['status' => 'skipped'];
try {
    require_once __DIR__ . '/../lib/BackupSystem.php';
    $backupRun = backup_run_if_due();
} catch (Throwable $e) { $backupRun = ['status' => 'error', 'detail' => $e->getMessage()]; }

// 自助入驻队列：每轮处理少量提交（预算与并发由 adapter_sub_config() 控制）
$adapterIntake = ['status' => 'skipped'];
try {
    require_once __DIR__ . '/../lib/AdapterSubmission.php';
    $__icfg = adapter_sub_config();
    if ($__icfg['enabled'] && !$__aiOk) {
        $adapterIntake = $__aiSkip;
    } elseif ($__icfg['enabled']) {
        $__ai = null;
        if (class_exists('AiCenter')) {
            $__ai = static function (string $system, string $user, array $opts): array {
                $r = AiCenter::chat($system, $user, ['feature' => 'adapter_intake',
                                                     'max_tokens' => (int) ($opts['max_tokens'] ?? 2200)]);
                return ['ok' => (bool) ($r['ok'] ?? false), 'text' => (string) ($r['text'] ?? ''),
                        'error' => (string) ($r['error'] ?? '')];
            };
        }
        $__tick = adapter_sub_tick(['ai' => $__ai]);
        $adapterIntake = $__tick['processed'] > 0
            ? ['status' => 'done', 'processed' => $__tick['processed'], 'rows' => $__tick['rows']]
            : ['status' => 'idle'];
    } else {
        $adapterIntake = ['status' => 'disabled'];
    }
} catch (Throwable $e) { $adapterIntake = ['status' => 'error', 'detail' => $e->getMessage()]; }

// 页面使用埋点：过期日文件清理（一天一次足够，避免每分钟扫目录）
$usagePrune = ['status' => 'skipped'];
try {
    require_once __DIR__ . '/../lib/PageUsage.php';
    $stamp = DATA_DIR . '/page-usage/.pruned';
    if (!is_file($stamp) || date('Y-m-d', (int) @filemtime($stamp)) !== date('Y-m-d')) {
        $usagePrune = ['status' => 'done', 'removed' => page_usage_prune()];
        @mkdir(dirname($stamp), 0755, true);
        @touch($stamp);
    }
} catch (Throwable $e) { $usagePrune = ['status' => 'error', 'detail' => $e->getMessage()]; }

// ── 站点巡检告警（每日一次；异常时走已配置的通知渠道）──
$healthRun = ['status' => 'skipped'];
try {
    $hfile = DATA_DIR . '/health-alert.json';
    $hst = json_read($hfile);
    if (($hst['date'] ?? '') !== date('Y-m-d')) {
        $paths = ['/', '/product', '/capability', '/courses', '/academy', '/community', '/events', '/pricing', '/help', '/api/public-content?type=articles&limit=1'];
        $bad = [];
        foreach ($paths as $hp) {
            $ch = curl_init('https://127.0.0.1' . $hp);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 8, CURLOPT_CONNECTTIMEOUT => 4,
                CURLOPT_SSL_VERIFYPEER => false, CURLOPT_SSL_VERIFYHOST => 0,
                CURLOPT_HTTPHEADER => ['Host: nownexts.com'],
            ]);
            $body = (string)curl_exec($ch);
            $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            if ($code !== 200 || $body === '') $bad[] = $hp . ' → ' . ($code ?: 'ERR');
        }
        if ($bad) {
            require_once __DIR__ . '/../lib/NotifyChannels.php';
            notify_channels_send('站点巡检异常 ' . date('m-d H:i'), implode("\n", $bad), rtrim(SITE_URL, '/') . '/site-health');
        }
        $healthRun = ['status' => $bad ? 'alerted' : 'ok', 'bad' => $bad];
        json_write($hfile, ['date' => date('Y-m-d'), 'result' => $healthRun, 'ts' => date('Y-m-d H:i:s')]);
    }
} catch (Throwable $e) { $healthRun = ['status' => 'error', 'detail' => $e->getMessage()]; }

// ── V5 公测运营：工作空间到期巡检（暂停/宽限归档）+ 每周激活漏斗周报自动生成（每日一次）──
$v5Launch = ['status' => 'skipped'];
try {
    require_once __DIR__ . '/../lib/WorkspaceTenancy.php';
    require_once __DIR__ . '/../lib/InviteWorkspace.php';
    require_once __DIR__ . '/../lib/LaunchTelemetry.php';
    $v5Marker = workspace_base_data_dir() . '/launch/cron_run.json';
    $v5Last = json_read($v5Marker);
    if (($v5Last['date'] ?? '') !== date('Y-m-d')) {
        $v5Sweep = workspace_sweep_lifecycle();
        $v5Report = launch_weekly_report_auto();
        $v5Launch = ['status' => 'done', 'sweep' => $v5Sweep, 'weekly_report' => $v5Report];
        $v5Dir = dirname($v5Marker);
        if (!is_dir($v5Dir)) @mkdir($v5Dir, 0750, true);
        json_write($v5Marker, ['date' => date('Y-m-d'), 'result' => $v5Launch, 'ts' => date('Y-m-d H:i:s')]);
        if (is_file($v5Marker)) @chmod($v5Marker, 0600);
    }
} catch (\Throwable $e) { $v5Launch = ['status' => 'error', 'detail' => $e->getMessage()]; }

header('Content-Type: application/json; charset=utf-8');
echo json_encode(['ok' => true, 'published' => $published, 'retention' => $consentPurge,
                  'webhook_retry' => $webhookRetry, 'plugin_cron' => $pluginCron, 'flow_cron' => $flowCron, 'product_scout' => $scout,
                  'geo_run' => $geoRun, 'conv_run' => $convRun, 'trend_run' => $trendRun,
                  'agent_posts' => $agentPostRun, 'backup' => $backupRun, 'usage_prune' => $usagePrune, 'adapter_intake' => $adapterIntake, 'health' => $healthRun,
                  'ops_digest' => $opsDigest, 'ai_window' => $__aiWin, 'v5_launch' => $v5Launch,
                  'time' => date('Y-m-d H:i:s')]);
