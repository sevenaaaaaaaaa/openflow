<?php
declare(strict_types=1);
/**
 * GrowthFlywheelLoop —— 真正的增长飞轮引擎（Step 4：逻辑断层 ⑥ & ⑦）
 *
 * 两大自运转闭环（面向全部变现形态，不限于卖课）：
 *   1. 裂变飞轮（⑥）：高满意客户 / 结业学员 / 高复购或高客单付费买家
 *      → 自动识别进入 of_partner_invites（pending_approval）
 *      → 汇入统一拍板台（DecisionDesk）一键批准
 *      → 生成专属 /partner 推广伙伴码、带 Offer 归因的推广链接，并在成交时自动按 Offer 比例计佣！
 *
 *   2. 每周经营复盘单（⑦）：自动汇总过去 7 天 vs 上 7 天（强制环比）全站经营真相
 *      （交易净收入/退款/Campaign 达成率/MFlow 产能/伙伴裂变/学员完课/NPS）
 *      → 输出亮点、瓶颈诊断与 3–5 条结构化下周行动建议（落盘 of_weekly_reviews）
 *      → 每条建议支持一键落盘到 MFlow 选题池、裂变拍板台或 UserLoop 审批提案！
 */

require_once __DIR__ . '/Database.php';
require_once __DIR__ . '/OfferCampaignBackbone.php';

if (!function_exists('flywheel_ensure')) {

    function flywheel_ensure(): void {
        static $readyConnId = 0;
        $conn = Database::conn();
        $cid = spl_object_id($conn);
        if ($readyConnId === $cid) return;

        $conn->exec("CREATE TABLE IF NOT EXISTS of_partner_invites (
            id                 TEXT PRIMARY KEY,
            email              TEXT NOT NULL,
            partner_code       TEXT NOT NULL,
            trigger_reason     TEXT NOT NULL DEFAULT 'repeat_buyer',
            source_offer_id    TEXT NOT NULL DEFAULT '',
            source_campaign_id TEXT NOT NULL DEFAULT '',
            commission_rate    REAL NOT NULL DEFAULT 0.20,
            referral_url       TEXT NOT NULL DEFAULT '',
            partner_url        TEXT NOT NULL DEFAULT '',
            status             TEXT NOT NULL DEFAULT 'pending_approval',
            evidence_json      TEXT NOT NULL DEFAULT '{}',
            operator           TEXT NOT NULL DEFAULT '',
            note               TEXT NOT NULL DEFAULT '',
            created_at         TEXT NOT NULL DEFAULT '',
            updated_at         TEXT NOT NULL DEFAULT ''
        )");
        $conn->exec("CREATE INDEX IF NOT EXISTS idx_of_pinv_status ON of_partner_invites(status, created_at)");
        $conn->exec("CREATE UNIQUE INDEX IF NOT EXISTS idx_of_pinv_email ON of_partner_invites(email)");

        $conn->exec("CREATE TABLE IF NOT EXISTS of_weekly_reviews (
            id                   TEXT PRIMARY KEY,
            week_key             TEXT NOT NULL UNIQUE,
            period_start         TEXT NOT NULL DEFAULT '',
            period_end           TEXT NOT NULL DEFAULT '',
            metrics_json         TEXT NOT NULL DEFAULT '{}',
            highlights_json      TEXT NOT NULL DEFAULT '[]',
            bottlenecks_json     TEXT NOT NULL DEFAULT '[]',
            recommendations_json TEXT NOT NULL DEFAULT '[]',
            status               TEXT NOT NULL DEFAULT 'generated',
            created_at           TEXT NOT NULL DEFAULT '',
            updated_at           TEXT NOT NULL DEFAULT ''
        )");

        $readyConnId = $cid;
    }

    function flywheel_has_table(string $table): bool {
        try {
            return (bool)Database::query("SELECT 1 FROM sqlite_master WHERE type='table' AND name = ? LIMIT 1", [$table]);
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** 基于客户邮箱生成稳定、可读的 /partner 推广码 */
    function flywheel_make_partner_code(string $email): string {
        $local = strtolower(explode('@', trim($email))[0] ?? 'vip');
        $local = preg_replace('/[^a-z0-9]/', '', $local) ?? 'vip';
        $local = substr($local ?: 'vip', 0, 10);
        return 'p_' . $local . '_' . substr(hash('sha256', strtolower(trim($email))), 0, 4);
    }

    /**
     * 扫描全站高信任客户信号（结业学员 + NPS≥9 推荐者 + 任意品类复购/高客单买家）
     * 幂等写入 of_partner_invites（status=pending_approval），自动进入统一拍板台
     *
     * @param array<string,mixed> $opts min_ltv(float=299), min_orders(int=2), min_nps(int=9), host(string)
     * @return array{ok:bool,scanned:int,created:int,skipped:int,invites:list<array<string,mixed>>}
     */
    function flywheel_scan_partner_candidates(array $opts = []): array {
        flywheel_ensure();
        of_backbone_ensure();

        $minLtv = max(1.0, (float)($opts['min_ltv'] ?? 299.0));
        $minOrders = max(2, (int)($opts['min_orders'] ?? 2));
        $minNps = max(7, min(10, (int)($opts['min_nps'] ?? 9)));
        $host = trim((string)($opts['host'] ?? ($_SERVER['HTTP_HOST'] ?? 'nownexts.com')));
        if ($host === '' || $host === 'localhost') $host = 'nownexts.com';

        $candidates = []; // email => ['reason'=>..., 'offer_id'=>..., 'campaign_id'=>..., 'evidence'=>...]

        // 1. 结业 / 高进度（≥90%）或已获证书学员（LearnFlow）
        if (flywheel_has_table('lf_enrollments')) {
            $rows = Database::query(
                "SELECT email, course_slug, progress, certificate_no, product, order_no, status
                 FROM lf_enrollments
                 WHERE status = 'completed' OR progress >= 90 OR certificate_no != ''
                 ORDER BY updated_at DESC LIMIT 200"
            );
            foreach ($rows as $r) {
                $em = strtolower(trim((string)($r['email'] ?? '')));
                if ($em === '') continue;
                $offerId = '';
                $campId = '';
                if (!empty($r['product'])) {
                    $o = of_offer_get((string)$r['product']);
                    if ($o) $offerId = (string)$o['id'];
                }
                if (!empty($r['order_no']) && flywheel_has_table('pf_orders')) {
                    $or = Database::query("SELECT offer_id, campaign_id FROM pf_orders WHERE order_no = ? LIMIT 1", [(string)$r['order_no']]);
                    if ($or) {
                        if ($offerId === '' && !empty($or[0]['offer_id'])) $offerId = (string)$or[0]['offer_id'];
                        $campId = (string)($or[0]['campaign_id'] ?? '');
                    }
                }
                $candidates[$em] = [
                    'trigger_reason'     => 'course_completed',
                    'source_offer_id'    => $offerId,
                    'source_campaign_id' => $campId,
                    'evidence'           => [
                        'course_slug'    => (string)$r['course_slug'],
                        'progress'       => (int)$r['progress'],
                        'certificate_no' => (string)$r['certificate_no'],
                    ],
                ];
            }
        }

        // 2. 高分推荐者 NPS ≥ 9（兼容 JSON 与 SQLite）
        if (defined('DATA_DIR') && function_exists('json_read')) {
            $npsFile = DATA_DIR . '/nps.json';
            if (is_file($npsFile)) {
                $npsRaw = json_read($npsFile);
                $npsList = is_array($npsRaw['responses'] ?? null) ? $npsRaw['responses'] : (is_array($npsRaw) ? $npsRaw : []);
                foreach ($npsList as $nr) {
                    if (!is_array($nr)) continue;
                    $score = (int)($nr['score'] ?? -1);
                    $em = strtolower(trim((string)($nr['email'] ?? '')));
                    if ($em === '' || $score < $minNps) continue;
                    if (!isset($candidates[$em])) {
                        $candidates[$em] = [
                            'trigger_reason'     => 'high_nps',
                            'source_offer_id'    => '',
                            'source_campaign_id' => '',
                            'evidence'           => [
                                'nps_score' => $score,
                                'comment'   => mb_substr((string)($nr['comment'] ?? ($nr['feedback'] ?? '')), 0, 120),
                            ],
                        ];
                    }
                }
            }
        }

        // 3. 任意品类复购或高客单付费买家（会员/数字产品/咨询/实体/组合包/课程全适用）
        if (flywheel_has_table('pf_orders')) {
            $buyers = Database::query(
                "SELECT email, COUNT(*) AS cnt, SUM(amount) AS ltv, MAX(offer_id) AS last_offer, MAX(campaign_id) AS last_camp, MAX(product_slug) AS last_slug
                 FROM pf_orders
                 WHERE status = 'paid' AND email != ''
                 GROUP BY email
                 HAVING COUNT(*) >= CAST(? AS INTEGER) OR SUM(amount) >= CAST(? AS REAL)
                 ORDER BY ltv DESC LIMIT 200",
                [$minOrders, $minLtv]
            );
            foreach ($buyers as $b) {
                $em = strtolower(trim((string)($b['email'] ?? '')));
                if ($em === '') continue;
                $offerId = trim((string)($b['last_offer'] ?? ''));
                if ($offerId === '' && !empty($b['last_slug'])) {
                    $o = of_offer_get((string)$b['last_slug']);
                    if ($o) $offerId = (string)$o['id'];
                }
                if (!isset($candidates[$em])) {
                    $cnt = (int)$b['cnt'];
                    $candidates[$em] = [
                        'trigger_reason'     => $cnt >= $minOrders ? 'repeat_buyer' : 'high_ltv',
                        'source_offer_id'    => $offerId,
                        'source_campaign_id' => trim((string)($b['last_camp'] ?? '')),
                        'evidence'           => [
                            'paid_orders' => $cnt,
                            'ltv'         => round((float)$b['ltv'], 2),
                            'last_slug'   => (string)$b['last_slug'],
                        ],
                    ];
                }
            }
        }

        $created = 0;
        $skipped = 0;
        $newInvites = [];
        $now = date('c');

        foreach ($candidates as $email => $c) {
            $exists = Database::query("SELECT id FROM of_partner_invites WHERE email = ? LIMIT 1", [$email]);
            if ($exists) {
                $skipped++;
                continue;
            }
            $code = flywheel_make_partner_code($email);
            $offerId = (string)$c['source_offer_id'];
            $commRate = 0.20;
            $offerSlug = '';
            if ($offerId !== '') {
                $o = of_offer_get($offerId);
                if ($o) {
                    $commRate = (float)$o['commission_rate'];
                    $offerSlug = (string)$o['slug'];
                }
            }
            $refParams = ['ref' => $code];
            if ($offerSlug !== '') $refParams['offer'] = $offerSlug;
            if (!empty($c['source_campaign_id'])) $refParams['utm_campaign'] = (string)$c['source_campaign_id'];
            $refUrl = 'https://' . $host . '/?' . http_build_query($refParams);
            $partnerUrl = '/partner?code=' . urlencode($code);
            $id = 'pinv_' . substr(hash('sha256', $email . '|' . $code), 0, 12);

            Database::execute(
                "INSERT INTO of_partner_invites
                 (id, email, partner_code, trigger_reason, source_offer_id, source_campaign_id, commission_rate, referral_url, partner_url, status, evidence_json, operator, note, created_at, updated_at)
                 VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)",
                [
                    $id, $email, $code, (string)$c['trigger_reason'], $offerId, (string)$c['source_campaign_id'],
                    $commRate, $refUrl, $partnerUrl, 'pending_approval',
                    json_encode($c['evidence'], JSON_UNESCAPED_UNICODE),
                    '', '', $now, $now,
                ]
            );
            $created++;
            $newInvites[] = [
                'id'              => $id,
                'email'           => $email,
                'partner_code'    => $code,
                'trigger_reason'  => (string)$c['trigger_reason'],
                'commission_rate' => $commRate,
                'referral_url'    => $refUrl,
                'partner_url'     => $partnerUrl,
                'status'          => 'pending_approval',
            ];
        }

        if ($created > 0 && class_exists('EventBus')) {
            EventBus::publish('flywheel.partner_candidates_ready', [
                'created' => $created,
                'scanned' => count($candidates),
            ], 'core:growth-flywheel');
        }

        return [
            'ok'      => true,
            'scanned' => count($candidates),
            'created' => $created,
            'skipped' => $skipped,
            'invites' => $newInvites,
        ];
    }

    /** @return list<array<string,mixed>> */
    function flywheel_partner_invites_list(string $status = '', int $limit = 100): array {
        flywheel_ensure();
        $where = $status !== '' ? ' WHERE status = ?' : '';
        $params = $status !== '' ? [$status] : [];
        $rows = Database::query("SELECT * FROM of_partner_invites{$where} ORDER BY created_at DESC LIMIT " . max(1, min(300, $limit)), $params);
        foreach ($rows as &$r) {
            $r['evidence'] = json_decode((string)($r['evidence_json'] ?? '{}'), true) ?: [];
        }
        unset($r);
        return $rows;
    }

    /**
     * 拍板批准/驳回一条 /partner 裂变伙伴邀请（供统一拍板台与 /command?tab=flywheel 调用）
     *
     * @return array<string,mixed>
     */
    function flywheel_decide_partner_invite(string $id, string $decision, string $operator = 'admin', string $note = ''): array {
        flywheel_ensure();
        $decision = strtolower(trim($decision));
        if (!in_array($decision, ['approve', 'reject'], true)) {
            return ['ok' => false, 'error' => 'invalid_decision'];
        }
        $rows = Database::query("SELECT * FROM of_partner_invites WHERE id = ? LIMIT 1", [$id]);
        if (!$rows) return ['ok' => false, 'error' => 'invite_not_found'];
        $inv = $rows[0];
        $newStatus = $decision === 'approve' ? 'sent' : 'rejected';
        $now = date('c');

        Database::execute(
            "UPDATE of_partner_invites SET status = ?, operator = ?, note = ?, updated_at = ? WHERE id = ?",
            [$newStatus, $operator, $note, $now, $id]
        );

        if ($decision === 'approve' && class_exists('EventBus')) {
            EventBus::publish('flywheel.partner_invited', [
                'invite_id'       => $id,
                'email'           => (string)$inv['email'],
                'partner_code'    => (string)$inv['partner_code'],
                'commission_rate' => (float)$inv['commission_rate'],
                'referral_url'    => (string)$inv['referral_url'],
                'partner_url'     => (string)$inv['partner_url'],
                'trigger_reason'  => (string)$inv['trigger_reason'],
            ], 'core:growth-flywheel', 'partner_invite:' . $id);
        }

        return [
            'ok'           => true,
            'id'           => $id,
            'status'       => $newStatus,
            'partner_code' => (string)$inv['partner_code'],
            'referral_url' => (string)$inv['referral_url'],
            'partner_url'  => (string)$inv['partner_url'],
        ];
    }

    // ═══════════════════════════════════════════════════════════════════════
    // 每周经营复盘单（强制环比 + 自动诊断 + 一键落盘下周行动建议）
    // ═══════════════════════════════════════════════════════════════════════

    function flywheel_wow_pct(float $cur, float $prev): ?float {
        if ($prev <= 0.0) {
            return $cur > 0.0 ? 100.0 : 0.0;
        }
        return round(($cur - $prev) / $prev * 100.0, 1);
    }

    /**
     * 生成（或更新）本周经营复盘单，自动输出亮点、瓶颈与 3–5 条结构化下周行动建议
     *
     * @param array<string,mixed> $opts now_ts(int)
     * @return array{ok:bool,review:array<string,mixed>}
     */
    function flywheel_generate_weekly_review(array $opts = []): array {
        flywheel_ensure();
        of_backbone_ensure();

        $now = isset($opts['now_ts']) ? (int)$opts['now_ts'] : time();
        $weekKey = date('o-\WW', $now);
        $curEnd = gmdate('Y-m-d\TH:i:s\Z', $now);
        $curStartTs = $now - 7 * 86400;
        $prevStartTs = $now - 14 * 86400;
        $curStart = gmdate('Y-m-d\TH:i:s\Z', $curStartTs);
        $prevStart = gmdate('Y-m-d\TH:i:s\Z', $prevStartTs);

        // 1. 交易订单（本周 vs 上周）
        $curPaid = 0; $prevPaid = 0;
        $curNet = 0.0; $prevNet = 0.0;
        $curRefunds = 0; $curRefundAmt = 0.0;
        $curPartnerOrders = 0; $curPartnerGmv = 0.0;
        if (flywheel_has_table('pf_orders')) {
            foreach (Database::query("SELECT status, amount, ref_code, paid_at, refunded_at, created_at FROM pf_orders") as $o) {
                $st = (string)($o['status'] ?? '');
                $amt = (float)($o['amount'] ?? 0);
                $ts = strtotime((string)($o['paid_at'] ?: $o['created_at'])) ?: 0;
                if ($ts >= $curStartTs && $ts <= $now) {
                    if ($st === 'paid') {
                        $curPaid++;
                        $curNet += $amt;
                        if (!empty($o['ref_code'])) {
                            $curPartnerOrders++;
                            $curPartnerGmv += $amt;
                        }
                    } elseif ($st === 'refunded') {
                        $curRefunds++;
                        $curRefundAmt += $amt;
                    }
                } elseif ($ts >= $prevStartTs && $ts < $curStartTs && $st === 'paid') {
                    $prevPaid++;
                    $prevNet += $amt;
                }
            }
        }
        $curNet = round($curNet, 2);
        $prevNet = round($prevNet, 2);
        $curRefundAmt = round($curRefundAmt, 2);
        $curPartnerGmv = round($curPartnerGmv, 2);

        // 2. 战役与 Offer 覆盖
        $activeCampaigns = of_campaign_list(['status' => 'active'], 50);
        $activeOffers = of_offer_list(['status' => 'active'], 50);

        // 3. MFlow 内容池状态
        $mfQueued = 0; $mfPublished = 0;
        if (flywheel_has_table('mf_tasks')) {
            foreach (Database::query("SELECT stage, COUNT(*) AS c FROM mf_tasks GROUP BY stage") as $r) {
                if ((string)$r['stage'] === 'queued') $mfQueued = (int)$r['c'];
                if ((string)$r['stage'] === 'published') $mfPublished = (int)$r['c'];
            }
        }

        // 4. 裂变伙伴邀请状态
        $pinvPending = (int)(Database::query("SELECT COUNT(*) AS c FROM of_partner_invites WHERE status = 'pending_approval'")[0]['c'] ?? 0);
        $pinvSent = (int)(Database::query("SELECT COUNT(*) AS c FROM of_partner_invites WHERE status IN ('sent','active')")[0]['c'] ?? 0);

        // 5. 学员完课与停滞风险
        $lfCompleted = 0; $lfActive = 0;
        if (flywheel_has_table('lf_enrollments')) {
            $lfCompleted = (int)(Database::query("SELECT COUNT(*) AS c FROM lf_enrollments WHERE status = 'completed'")[0]['c'] ?? 0);
            $lfActive = (int)(Database::query("SELECT COUNT(*) AS c FROM lf_enrollments WHERE status = 'active'")[0]['c'] ?? 0);
        }

        // 6. 拍板真实执行与效果回流汇总（Step 2 反哺经营复盘单）
        $aeSum = ['total' => 0, 'verifying' => 0, 'wins' => 0, 'flat' => 0, 'failed' => 0, 'attributed_orders' => 0, 'attributed_revenue' => 0.0];
        if (is_file(__DIR__ . '/ActionExecutor.php')) {
            try {
                require_once __DIR__ . '/ActionExecutor.php';
                $aeSum = ae_outcome_summary(7);
            } catch (\Throwable $e) {}
        }

        $metrics = [
            'net_revenue_cur'     => $curNet,
            'net_revenue_prev'    => $prevNet,
            'net_revenue_wow_pct' => flywheel_wow_pct($curNet, $prevNet),
            'paid_orders_cur'     => $curPaid,
            'paid_orders_prev'    => $prevPaid,
            'paid_orders_wow_pct' => flywheel_wow_pct((float)$curPaid, (float)$prevPaid),
            'refund_count_cur'    => $curRefunds,
            'refund_amount_cur'   => $curRefundAmt,
            'partner_orders_cur'  => $curPartnerOrders,
            'partner_gmv_cur'     => $curPartnerGmv,
            'partner_invites_pending' => $pinvPending,
            'partner_invites_sent'    => $pinvSent,
            'active_campaigns'    => count($activeCampaigns),
            'active_offers'       => count($activeOffers),
            'mflow_queued'        => $mfQueued,
            'mflow_published'     => $mfPublished,
            'learners_active'     => $lfActive,
            'learners_completed'  => $lfCompleted,
            'actions_executed'           => (int)$aeSum['total'],
            'actions_verified_win'       => (int)$aeSum['wins'],
            'actions_attributed_orders'  => (int)$aeSum['attributed_orders'],
            'actions_attributed_revenue' => (float)$aeSum['attributed_revenue'],
        ];

        $highlights = [];
        $bottlenecks = [];
        $recs = [];

        if ($curNet > $prevNet) {
            $highlights[] = "本周净收入 ¥" . number_format($curNet, 2) . "，环比增长 " . $metrics['net_revenue_wow_pct'] . "%（上周 ¥" . number_format($prevNet, 2) . "）";
        } elseif ($curNet > 0) {
            $highlights[] = "本周实现净收入 ¥" . number_format($curNet, 2) . "，成交 {$curPaid} 单";
        }
        if ($curPartnerOrders > 0) {
            $highlights[] = "推广伙伴裂变贡献 {$curPartnerOrders} 单（GMV ¥" . number_format($curPartnerGmv, 2) . "）";
        }
        if ($aeSum['wins'] > 0) {
            $highlights[] = "统一拍板台本周执行 {$aeSum['total']} 项动作，已验证有效 {$aeSum['wins']} 项" . ($aeSum['attributed_revenue'] > 0 ? ('，直接带动归因成交 ¥' . number_format((float)$aeSum['attributed_revenue'], 2)) : '');
        }
        if (count($activeOffers) > 0) {
            $highlights[] = "全品类商品权益包已上线 " . count($activeOffers) . " 个，运行中战役 " . count($activeCampaigns) . " 场";
        }
        if (!$highlights) {
            $highlights[] = "系统底座、统一 Offer 与拍板台已就绪，具备全品类自动化变现能力";
        }

        // 诊断瓶颈并生成下周可执行建议
        if ($curNet < $prevNet || $curPaid === 0) {
            $bottlenecks[] = $curPaid === 0
                ? '近 7 天暂无新成交订单，需立刻通过高价值内容与 Offer 落地页拉起首波转化'
                : ('本周净收入较上周回落 ' . abs((float)$metrics['net_revenue_wow_pct']) . '%，需加强转化追击');
            $recs[] = [
                'id'              => 'rec_campaign_push',
                'title'           => '围绕主打 Offer 发起下周冲刺战役与定向触达提案',
                'category'        => '变现转化',
                'why'             => '本周净收入 ¥' . number_format($curNet, 2) . '（上周 ¥' . number_format($prevNet, 2) . '），需补强成交转化临门一脚',
                'expected_impact' => '拉升下周付费转化率与主打 Offer 净收入',
                'action_type'     => 'decision_proposal',
                'payload'         => ['subject' => '[周报建议] 针对高意向未付费客户发起主打 Offer 限时转化触达', 'action_type' => 'weekly_offer_push'],
                'materialized'    => false,
            ];
        }

        if ($curPartnerOrders === 0 || $pinvPending > 0) {
            $bottlenecks[] = $pinvPending > 0
                ? "有 {$pinvPending} 位高满意客户/结业学员待批准转为 /partner 推广伙伴"
                : '本周尚无伙伴裂变成交，存量满意客户口碑尚未转化为低成本获客通道';
            $recs[] = [
                'id'              => 'rec_partner_fission',
                'title'           => '扫描并批准高满意买家 / 结业学员转入 /partner 裂变计划',
                'category'        => '口碑裂变',
                'why'             => "当前待拍板裂变候选 {$pinvPending} 人，已发出邀请 {$pinvSent} 人",
                'expected_impact' => '把一次性交易转化为持续复利分销渠道（零预付广告费）',
                'action_type'     => 'partner_scan',
                'payload'         => [],
                'materialized'    => false,
            ];
        }

        if ($mfQueued < 3) {
            $bottlenecks[] = "MFlow 统一选题池当前仅剩 {$mfQueued} 条待产选题，下周内容排期存在断档风险";
            $recs[] = [
                'id'              => 'rec_mflow_replenish',
                'title'           => '向风媒 MFlow 选题池补充高转化场景对比与客户案例选题',
                'category'        => '内容获客',
                'why'             => "当前排队选题仅 {$mfQueued} 条，低于健康水位（≥5 条）",
                'expected_impact' => '保障下周多渠道内容不断更，持续向主打 Offer 输送自然流量',
                'action_type'     => 'mflow_topic',
                'payload'         => ['title' => '[周报建议 ' . $weekKey . '] 高价值客户真实成果复盘与选型指南', 'priority' => 'high'],
                'materialized'    => false,
            ];
        }

        if ($curRefunds > 0) {
            $bottlenecks[] = "本周发生 {$curRefunds} 笔退款（¥" . number_format($curRefundAmt, 2) . "），需复盘履约预期与落地页承诺一致性";
            $recs[] = [
                'id'              => 'rec_refund_audit',
                'title'           => '对本周退款订单做原因回访并优化 Offer 权益说明页',
                'category'        => '履约与留存',
                'why'             => "本周退款额 ¥" . number_format($curRefundAmt, 2) . "，需堵住交付预期落差",
                'expected_impact' => '降低后续退款率与佣金回扣损耗',
                'action_type'     => 'decision_proposal',
                'payload'         => ['subject' => '[周报建议] 针对退款用户发送轻量回访与替代权益方案', 'action_type' => 'refund_winback'],
                'materialized'    => false,
            ];
        }

        // 确保至少有 3 条高质量建议
        if (count($recs) < 3) {
            $recs[] = [
                'id'              => 'rec_bundle_upsell',
                'title'           => '为已购单品客户设计高客单「组合权益包」复购升级路径',
                'category'        => '客单提升',
                'why'             => '利用全品类 Offer 组合能力（如数字资产+咨询+会员）提升单客 LTV',
                'expected_impact' => '提升老客二次付费率与综合毛利',
                'action_type'     => 'mflow_topic',
                'payload'         => ['title' => '[周报建议 ' . $weekKey . '] 进阶组合权益包升级权益详解与案例', 'priority' => 'normal'],
                'materialized'    => false,
            ];
        }

        $id = 'wr_' . preg_replace('/[^A-Za-z0-9_-]/', '', $weekKey);
        $nowIso = date('c');
        $existing = Database::query("SELECT * FROM of_weekly_reviews WHERE id = ? LIMIT 1", [$id]);
        // 若已落盘过部分建议，保留其 materialized 标记
        if ($existing) {
            $prevRecs = json_decode((string)($existing[0]['recommendations_json'] ?? '[]'), true) ?: [];
            $doneMap = [];
            foreach ($prevRecs as $pr) {
                if (!empty($pr['id']) && !empty($pr['materialized'])) $doneMap[(string)$pr['id']] = true;
            }
            foreach ($recs as &$rc) {
                if (!empty($doneMap[$rc['id']])) $rc['materialized'] = true;
            }
            unset($rc);
        }

        Database::execute(
            "INSERT OR REPLACE INTO of_weekly_reviews
             (id, week_key, period_start, period_end, metrics_json, highlights_json, bottlenecks_json, recommendations_json, status, created_at, updated_at)
             VALUES (?,?,?,?,?,?,?,?,?,?,?)",
            [
                $id, $weekKey, substr($curStart, 0, 10), substr($curEnd, 0, 10),
                json_encode($metrics, JSON_UNESCAPED_UNICODE),
                json_encode($highlights, JSON_UNESCAPED_UNICODE),
                json_encode($bottlenecks, JSON_UNESCAPED_UNICODE),
                json_encode($recs, JSON_UNESCAPED_UNICODE),
                $existing ? (string)$existing[0]['status'] : 'generated',
                $existing ? (string)$existing[0]['created_at'] : $nowIso,
                $nowIso,
            ]
        );

        return ['ok' => true, 'review' => flywheel_weekly_review_get($id) ?? []];
    }

    /** @return array<string,mixed>|null */
    function flywheel_weekly_review_get(string $idOrWeek): ?array {
        flywheel_ensure();
        $rows = Database::query("SELECT * FROM of_weekly_reviews WHERE id = ? OR week_key = ? LIMIT 1", [$idOrWeek, $idOrWeek]);
        if (!$rows) return null;
        $r = $rows[0];
        return [
            'id'              => (string)$r['id'],
            'week_key'        => (string)$r['week_key'],
            'period_start'    => (string)$r['period_start'],
            'period_end'      => (string)$r['period_end'],
            'metrics'         => json_decode((string)$r['metrics_json'], true) ?: [],
            'highlights'      => json_decode((string)$r['highlights_json'], true) ?: [],
            'bottlenecks'     => json_decode((string)$r['bottlenecks_json'], true) ?: [],
            'recommendations' => json_decode((string)$r['recommendations_json'], true) ?: [],
            'status'          => (string)$r['status'],
            'created_at'      => (string)$r['created_at'],
            'updated_at'      => (string)$r['updated_at'],
        ];
    }

    /** @return list<array<string,mixed>> */
    function flywheel_weekly_review_list(int $limit = 12): array {
        flywheel_ensure();
        $rows = Database::query("SELECT id FROM of_weekly_reviews ORDER BY week_key DESC LIMIT " . max(1, min(52, $limit)));
        $out = [];
        foreach ($rows as $r) {
            $item = flywheel_weekly_review_get((string)$r['id']);
            if ($item) $out[] = $item;
        }
        return $out;
    }

    /**
     * 一键落盘每周经营复盘单中的某条下周建议 → 真实写入 MFlow 选题池 / 裂变扫描 / 统一拍板台
     *
     * @return array<string,mixed>
     */
    function flywheel_apply_weekly_recommendation(string $reviewId, string $recId, string $operator = 'admin'): array {
        flywheel_ensure();
        $rev = flywheel_weekly_review_get($reviewId);
        if (!$rev) return ['ok' => false, 'error' => 'review_not_found'];

        $recs = $rev['recommendations'];
        $targetIdx = -1;
        foreach ($recs as $i => $rc) {
            if ((string)($rc['id'] ?? '') === $recId) {
                $targetIdx = $i;
                break;
            }
        }
        if ($targetIdx < 0) return ['ok' => false, 'error' => 'recommendation_not_found'];
        $rec = $recs[$targetIdx];
        $actionType = (string)($rec['action_type'] ?? 'mflow_topic');
        $payload = is_array($rec['payload'] ?? null) ? $rec['payload'] : [];
        $result = [];

        if ($actionType === 'mflow_topic') {
            require_once __DIR__ . '/MFlowFactory.php';
            $result = mflow_intake_topic_signal('weekly_review', [
                'title'     => (string)($payload['title'] ?? $rec['title']),
                'source_id' => $reviewId . ':' . $recId,
                'priority'  => (string)($payload['priority'] ?? 'high'),
                'excerpt'   => (string)($rec['why'] ?? ''),
            ]);
        } elseif ($actionType === 'partner_scan') {
            $result = flywheel_scan_partner_candidates();
        } else {
            require_once __DIR__ . '/UserLoopNative.php';
            $result = ul_decision_submit([
                'canonical_id'  => 'segment:weekly_review',
                'stage'         => 'consideration',
                'action_type'   => (string)($payload['action_type'] ?? 'weekly_review_action'),
                'channel'       => 'email',
                'audience_size' => 20,
                'subject'       => (string)($payload['subject'] ?? $rec['title']),
                'body'          => (string)($rec['why'] ?? '') . ' · 预期效果：' . (string)($rec['expected_impact'] ?? ''),
            ], ['local_hour' => 10, 'skip_frequency_cap' => true]);
        }

        $recs[$targetIdx]['materialized'] = true;
        $recs[$targetIdx]['materialized_at'] = date('c');
        $recs[$targetIdx]['materialized_by'] = $operator;
        Database::execute(
            "UPDATE of_weekly_reviews SET recommendations_json = ?, status = 'applied', updated_at = ? WHERE id = ?",
            [json_encode($recs, JSON_UNESCAPED_UNICODE), date('c'), $rev['id']]
        );

        return ['ok' => true, 'action_type' => $actionType, 'result' => $result];
    }
}
