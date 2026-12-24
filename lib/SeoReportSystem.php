<?php
declare(strict_types=1);
/**
 * SeoReportSystem —— SEO 周报 / 月报强制环比自动成稿引擎（对标 MFlow RULES-10）
 *
 * 严格执行四条工程铁律：
 *   1. 强制环比：每个核心指标与每个页面维度必须携带本期、上期、绝对变化、百分比变化与趋势；
 *   2. 不等长窗口日均值口径：月报跨 28/29/30/31 天时强制同时给出「总量环比」与「日均值环比」；
 *   3. 三段式洞察：每个分析章节强制产出 💡 洞察（problem 问题 / root_cause 根源 / mitigation 缓解）；
 *   4. 零编造、可闭环：仅统计 OpenFlow 真实事件/文章/MFlow/线索/成交数据，并支持将衰减页面一键推入 MFlow decay_rework 队列。
 */

if (!function_exists('seo_report_dir')) {

    function seo_report_dir(): string {
        return DATA_DIR . '/seo/reports';
    }

    function seo_report_index_file(): string {
        return seo_report_dir() . '/index.json';
    }

    /**
     * 解析周报 / 月报的本期与上期精确时间窗口（含天数）
     *
     * @param string $periodType weekly | monthly
     * @param string $anchorDate YYYY-MM-DD（空则取今日）
     * @return array<string,mixed>
     */
    function seo_report_resolve_window(string $periodType = 'weekly', string $anchorDate = ''): array {
        $type = strtolower(trim($periodType)) === 'monthly' ? 'monthly' : 'weekly';
        $anchorTs = ($anchorDate !== '' && strtotime($anchorDate) !== false)
            ? strtotime($anchorDate)
            : time();

        if ($type === 'monthly') {
            // 默认汇报最近一个完整自然月（若指定 anchorDate 且非月初 1 日，则按 anchorDate 所在自然月整月计算）
            $anchorDay = (int)date('j', $anchorTs);
            $baseTs = ($anchorDate === '' && $anchorDay <= 3)
                ? strtotime('first day of last month', $anchorTs)
                : strtotime(date('Y-m-01', $anchorTs));
            $currStart = date('Y-m-01', $baseTs);
            $currEnd   = date('Y-m-t', $baseTs);
            $currDays  = (int)date('t', $baseTs);

            $prevBase  = strtotime('first day of previous month', $baseTs);
            $prevStart = date('Y-m-01', $prevBase);
            $prevEnd   = date('Y-m-t', $prevBase);
            $prevDays  = (int)date('t', $prevBase);
            $periodKey = date('Y-m', $baseTs);
            $label     = date('Y年m月', $baseTs) . ' SEO 环比月报';
        } else {
            // 7 天滚动完整周（截止到 anchorDate 当日 23:59:59）
            $endTs     = strtotime(date('Y-m-d', $anchorTs));
            $startTs   = strtotime('-6 days', $endTs);
            $prevEndTs = strtotime('-1 day', $startTs);
            $prevStTs  = strtotime('-6 days', $prevEndTs);

            $currStart = date('Y-m-d', $startTs);
            $currEnd   = date('Y-m-d', $endTs);
            $currDays  = 7;
            $prevStart = date('Y-m-d', $prevStTs);
            $prevEnd   = date('Y-m-d', $prevEndTs);
            $prevDays  = 7;
            $periodKey = date('o-\WW', $endTs);
            $label     = "{$periodKey}（{$currStart}～{$currEnd}）SEO 环比周报";
        }

        return [
            'period_type'    => $type,
            'period_key'     => $periodKey,
            'title'          => $label,
            'current_start'  => $currStart,
            'current_end'    => $currEnd,
            'current_days'   => $currDays,
            'prev_start'     => $prevStart,
            'prev_end'       => $prevEnd,
            'prev_days'      => $prevDays,
            'unequal_window' => $currDays !== $prevDays,
        ];
    }

    /**
     * 强制环比核心原语（RULES-10）：同时产出总量环比与日均值环比
     *
     * @return array<string,mixed>
     */
    function seo_report_compare_metric(
        string $key,
        string $label,
        float $current,
        float $previous,
        int $currDays,
        int $prevDays,
        string $unit = '',
        bool $higherIsBetter = true
    ): array {
        $currDays = max(1, $currDays);
        $prevDays = max(1, $prevDays);
        $delta = round($current - $previous, 2);
        $pct = null;
        if ($previous == 0.0) {
            $pct = $current == 0.0 ? 0.0 : null; // 0 -> N 标为 new，不造假百分比
        } else {
            $pct = round((($current - $previous) / abs($previous)) * 100, 1);
        }

        $dailyCurr = round($current / $currDays, 2);
        $dailyPrev = round($previous / $prevDays, 2);
        $dailyDelta = round($dailyCurr - $dailyPrev, 2);
        $dailyPct = null;
        if ($dailyPrev == 0.0) {
            $dailyPct = $dailyCurr == 0.0 ? 0.0 : null;
        } else {
            $dailyPct = round((($dailyCurr - $dailyPrev) / abs($dailyPrev)) * 100, 1);
        }

        $unequal = $currDays !== $prevDays;
        $cmpDelta = $unequal ? $dailyDelta : $delta;
        $cmpPct   = $unequal ? $dailyPct : $pct;

        if ($current == 0.0 && $previous == 0.0) {
            $trend = 'no_data';
        } elseif ($previous == 0.0 && $current > 0.0) {
            $trend = 'new';
        } elseif (abs($cmpDelta) < 0.005) {
            $trend = 'flat';
        } else {
            $trend = $cmpDelta > 0 ? 'up' : 'down';
        }

        $sign = $delta > 0 ? '+' : '';
        if ($trend === 'no_data') {
            $display = '0.0%（无基线数据）';
        } elseif ($trend === 'new') {
            $display = sprintf('新增 (%s%s%s)', $sign, seo_report_fmt_num($delta), $unit);
        } else {
            $basePct = $pct !== null ? sprintf('%s%.1f%%', $pct > 0 ? '+' : '', $pct) : 'N/A';
            $display = sprintf('%s (%s%s%s)', $basePct, $sign, seo_report_fmt_num($delta), $unit);
            if ($unequal && $dailyPct !== null) {
                $display .= sprintf('｜日均 %s%.1f%%', $dailyPct > 0 ? '+' : '', $dailyPct);
            }
        }

        return [
            'key'                => $key,
            'label'              => $label,
            'unit'               => $unit,
            'higher_is_better'   => $higherIsBetter,
            'current'            => round($current, 2),
            'previous'           => round($previous, 2),
            'delta'              => $delta,
            'pct'                => $pct,
            'daily_avg_current'  => $dailyCurr,
            'daily_avg_previous' => $dailyPrev,
            'daily_avg_delta'    => $dailyDelta,
            'daily_avg_pct'      => $dailyPct,
            'unequal_window'     => $unequal,
            'trend'              => $trend,
            'display_mom'        => $display,
        ];
    }

    function seo_report_fmt_num(float $n): string {
        return abs($n - round($n)) < 0.005 ? (string)(int)round($n) : number_format($n, 2, '.', '');
    }

    /** 判断来源/引荐是否属于传统搜索引擎或 AI 搜索引擎 */
    function seo_report_classify_source(string $referrer, string $utmSource, string $event): string {
        $hay = strtolower($referrer . ' ' . $utmSource . ' ' . $event);
        foreach (['perplexity', 'chatgpt', 'openai', 'claude.ai', 'gemini.google', 'kimi', 'doubao', 'copilot.microsoft', 'ai_citation', 'geo_hit'] as $ai) {
            if (str_contains($hay, $ai)) return 'ai_search';
        }
        foreach (['google.', 'bing.', 'baidu.', 'duckduckgo.', 'sogou.', 'so.com', 'yandex.', 'search.yahoo', 'organic', 'seo'] as $se) {
            if (str_contains($hay, $se)) return 'organic_search';
        }
        return 'other';
    }

    /** 采集某个时间窗内的 EventStore 流量、自然搜索、AI 引荐与页面排行 */
    function seo_report_collect_traffic(string $startDate, string $endDate): array {
        $startDt = $startDate . ' 00:00:00';
        $endDt   = $endDate . ' 23:59:59';
        $out = [
            'pageviews'         => 0,
            'unique_visitors'   => 0,
            'organic_visits'    => 0,
            'ai_referral_visits'=> 0,
            'pages'             => [],
        ];

        $evFile = __DIR__ . '/EventStore.php';
        if (!is_file($evFile)) return $out;
        require_once $evFile;
        try {
            EventStore::ensureTable();
            $rows = EventStore::query(
                "SELECT event, page, uid, props, created_at FROM events WHERE created_at >= ? AND created_at <= ? ORDER BY id ASC",
                [$startDt, $endDt]
            );
        } catch (\Throwable $e) {
            return $out;
        }

        $uids = [];
        foreach ($rows as $r) {
            $ev = strtolower((string)($r['event'] ?? ''));
            $page = trim((string)($r['page'] ?? ''));
            $uid = trim((string)($r['uid'] ?? ''));
            $props = json_decode((string)($r['props'] ?? '{}'), true);
            if (!is_array($props)) $props = [];
            $ref = (string)($props['referrer'] ?? ($props['ref'] ?? ''));
            $utm = (string)($props['utm_source'] ?? ($props['source'] ?? ''));

            $cls = seo_report_classify_source($ref, $utm, $ev);
            $isPv = in_array($ev, ['page_view', 'pageview', 'view', 'article_view', 'landing_view'], true);
            if ($isPv) {
                $out['pageviews']++;
                if ($uid !== '') $uids[$uid] = true;
                if ($page !== '') {
                    $out['pages'][$page] = ($out['pages'][$page] ?? 0) + 1;
                }
            }
            if ($cls === 'organic_search' && ($isPv || $ev === 'organic_hit')) {
                $out['organic_visits']++;
            } elseif ($cls === 'ai_search') {
                $out['ai_referral_visits']++;
                if (!$isPv && $page !== '') {
                    $out['pages'][$page] = ($out['pages'][$page] ?? 0) + 1;
                }
            }
        }
        $out['unique_visitors'] = count($uids);
        arsort($out['pages']);
        return $out;
    }

    /** 采集某个时间窗内的内容生产、更新与 SEO 元数据完整度 */
    function seo_report_collect_content(string $startDate, string $endDate): array {
        $startDt = $startDate . ' 00:00:00';
        $endDt   = $endDate . ' 23:59:59';
        $arts = function_exists('json_read') ? (array)json_read(DATA_DIR . '/articles/index.json') : [];

        $publishedInWin = 0;
        $updatedInWin = 0;
        $totalPublished = 0;
        $withSeoDesc = 0;
        $missingSeo = [];

        foreach ($arts as $a) {
            if (!is_array($a)) continue;
            $status = (string)($a['status'] ?? 'draft');
            $created = (string)($a['created_at'] ?? '');
            $updated = (string)($a['updated_at'] ?? $created);
            if ($status === 'published') {
                $totalPublished++;
                $desc = trim((string)($a['seo_desc'] ?? ($a['description'] ?? '')));
                if ($desc !== '') {
                    $withSeoDesc++;
                } else {
                    $missingSeo[] = [
                        'id'    => (string)($a['id'] ?? ''),
                        'title' => (string)($a['title'] ?? ''),
                        'slug'  => (string)($a['slug'] ?? ''),
                    ];
                }
                if ($created >= $startDt && $created <= $endDt) {
                    $publishedInWin++;
                } elseif ($updated >= $startDt && $updated <= $endDt) {
                    $updatedInWin++;
                }
            }
        }

        $qaPassed = 0;
        $decayQueue = 0;
        if (class_exists('Database')) {
            try {
                $has = Database::query("SELECT 1 FROM sqlite_master WHERE type='table' AND name='mf_tasks' LIMIT 1");
                if ($has) {
                    $r1 = Database::query(
                        "SELECT COUNT(*) AS c FROM mf_tasks WHERE stage IN ('scheduled','published') AND updated_at >= ? AND updated_at <= ?",
                        [$startDt, $endDt]
                    );
                    $qaPassed = (int)($r1[0]['c'] ?? 0);
                    $r2 = Database::query("SELECT COUNT(*) AS c FROM mf_tasks WHERE stage = 'decay_rework'");
                    $decayQueue = (int)($r2[0]['c'] ?? 0);
                }
            } catch (\Throwable $e) {}
        }

        $seoCompleteness = $totalPublished > 0 ? round(($withSeoDesc / $totalPublished) * 100, 1) : 0.0;
        return [
            'published_new'      => $publishedInWin,
            'updated_refreshed'  => $updatedInWin,
            'total_published'    => $totalPublished,
            'seo_completeness'   => $seoCompleteness,
            'missing_seo_count'  => count($missingSeo),
            'missing_seo_sample' => array_slice($missingSeo, 0, 10),
            'mflow_qa_passed'    => $qaPassed,
            'decay_rework_queue' => $decayQueue,
        ];
    }

    /** 采集某个时间窗内的 GEO 选题信号与可选 GSC 快照 */
    function seo_report_collect_geo(string $startDate, string $endDate): array {
        $startDt = $startDate . ' 00:00:00';
        $endDt   = $endDate . ' 23:59:59';
        $topics = function_exists('json_read') ? (array)json_read(DATA_DIR . '/geo/topics.json') : [];
        $topicsInWin = 0;
        foreach ($topics as $t) {
            if (!is_array($t)) continue;
            $at = (string)($t['created_at'] ?? ($t['discovered_at'] ?? ''));
            if ($at >= $startDt && $at <= $endDt) $topicsInWin++;
        }

        // 若存在本地 GSC 历史快照（DATA_DIR/geo/gsc-snapshots.json），读取真实点击与曝光
        $gscFile = DATA_DIR . '/geo/gsc-snapshots.json';
        $gscConnected = false;
        $gscClicks = 0;
        $gscImpressions = 0;
        if (is_file($gscFile) && function_exists('json_read')) {
            $snaps = (array)json_read($gscFile);
            foreach ($snaps as $s) {
                if (!is_array($s)) continue;
                $d = substr((string)($s['date'] ?? ''), 0, 10);
                if ($d >= $startDate && $d <= $endDate) {
                    $gscConnected = true;
                    $gscClicks += (int)($s['clicks'] ?? 0);
                    $gscImpressions += (int)($s['impressions'] ?? 0);
                }
            }
        }

        return [
            'geo_topics'      => $topicsInWin,
            'gsc_connected'   => $gscConnected,
            'gsc_clicks'      => $gscClicks,
            'gsc_impressions' => $gscImpressions,
            'gsc_ctr'         => $gscImpressions > 0 ? round(($gscClicks / $gscImpressions) * 100, 2) : 0.0,
        ];
    }

    /** 采集某个时间窗内的表单线索与 PayFlow 成交营收 */
    function seo_report_collect_conversion(string $startDate, string $endDate): array {
        $startDt = $startDate . ' 00:00:00';
        $endDt   = $endDate . ' 23:59:59';
        $subs = function_exists('json_read') ? (array)json_read(DATA_DIR . '/submissions/index.json') : [];
        $leads = 0;
        foreach ($subs as $s) {
            if (!is_array($s)) continue;
            $at = (string)($s['created_at'] ?? '');
            if ($at >= $startDt && $at <= $endDt) $leads++;
        }

        $paidOrders = 0;
        $revenue = 0.0;
        if (is_file(__DIR__ . '/PayFlowFinance.php')) {
            require_once __DIR__ . '/PayFlowFinance.php';
            if (function_exists('pf_finance_collect_orders')) {
                foreach ((array)(pf_finance_collect_orders()['orders'] ?? []) as $o) {
                    if (!is_array($o) || ($o['status'] ?? '') !== 'paid') continue;
                    $at = (string)($o['paid_at'] ?: ($o['created_at'] ?? ''));
                    if ($at >= $startDt && $at <= $endDt) {
                        $paidOrders++;
                        $revenue += (float)($o['amount'] ?? 0);
                    }
                }
            }
        }

        return [
            'leads'       => $leads,
            'paid_orders' => $paidOrders,
            'revenue'     => round($revenue, 2),
        ];
    }

    /**
     * 校验报告是否严格遵守 RULES-10 强制环比与三段式洞察契约
     *
     * @return array{ok:bool,violations:list<string>}
     */
    function seo_report_validate_contract(array $report): array {
        $violations = [];
        $metrics = (array)($report['core_metrics'] ?? []);
        if (!$metrics) {
            $violations[] = 'core_metrics_empty';
        }
        foreach ($metrics as $m) {
            if (!is_array($m)) { $violations[] = 'invalid_metric_entry'; continue; }
            $k = (string)($m['key'] ?? '?');
            foreach (['current', 'previous', 'delta', 'daily_avg_current', 'daily_avg_previous', 'trend', 'display_mom'] as $req) {
                if (!array_key_exists($req, $m)) {
                    $violations[] = "metric:{$k}:missing_{$req}";
                }
            }
            if (!array_key_exists('pct', $m)) {
                $violations[] = "metric:{$k}:missing_pct";
            }
        }
        $sections = (array)($report['sections'] ?? []);
        if (!$sections) {
            $violations[] = 'sections_empty';
        }
        foreach ($sections as $idx => $sec) {
            $ins = (array)($sec['insight'] ?? []);
            foreach (['problem', 'root_cause', 'mitigation'] as $part) {
                if (trim((string)($ins[$part] ?? '')) === '') {
                    $violations[] = "section:{$idx}:missing_insight_{$part}";
                }
            }
        }
        return ['ok' => count($violations) === 0, 'violations' => $violations];
    }

    /**
     * 生成一份完整的 SEO 周报或月报（强制环比 + 日均值口径 + 三段式洞察 + 可选衰减回炉）
     *
     * @param string $periodType weekly | monthly
     * @param array<string,mixed> $opts anchor_date(string), save(bool=true), enqueue_decay(bool=false), publish_event(bool=true)
     * @return array<string,mixed>
     */
    function seo_report_generate(string $periodType = 'weekly', array $opts = []): array {
        $win = seo_report_resolve_window($periodType, trim((string)($opts['anchor_date'] ?? '')));
        $cd = (int)$win['current_days'];
        $pd = (int)$win['prev_days'];

        $trCurr  = seo_report_collect_traffic($win['current_start'], $win['current_end']);
        $trPrev  = seo_report_collect_traffic($win['prev_start'], $win['prev_end']);
        $ctCurr  = seo_report_collect_content($win['current_start'], $win['current_end']);
        $ctPrev  = seo_report_collect_content($win['prev_start'], $win['prev_end']);
        $geoCurr = seo_report_collect_geo($win['current_start'], $win['current_end']);
        $geoPrev = seo_report_collect_geo($win['prev_start'], $win['prev_end']);
        $cvCurr  = seo_report_collect_conversion($win['current_start'], $win['current_end']);
        $cvPrev  = seo_report_collect_conversion($win['prev_start'], $win['prev_end']);

        $coreMetrics = [
            seo_report_compare_metric('pageviews', '全站浏览量 (PV)', $trCurr['pageviews'], $trPrev['pageviews'], $cd, $pd),
            seo_report_compare_metric('unique_visitors', '独立访客 (UV)', $trCurr['unique_visitors'], $trPrev['unique_visitors'], $cd, $pd),
            seo_report_compare_metric('organic_visits', '自然搜索流量', $trCurr['organic_visits'], $trPrev['organic_visits'], $cd, $pd),
            seo_report_compare_metric('ai_referral_visits', 'AI 引用/推荐流量', $trCurr['ai_referral_visits'], $trPrev['ai_referral_visits'], $cd, $pd),
            seo_report_compare_metric('published_new', '新发布文章数', $ctCurr['published_new'], $ctPrev['published_new'], $cd, $pd, ' 篇'),
            seo_report_compare_metric('seo_completeness', 'SEO 元数据完整率', $ctCurr['seo_completeness'], $ctPrev['seo_completeness'], 1, 1, '%'),
            seo_report_compare_metric('leads', '表单获客线索', $cvCurr['leads'], $cvPrev['leads'], $cd, $pd),
            seo_report_compare_metric('revenue', '成交营收', $cvCurr['revenue'], $cvPrev['revenue'], $cd, $pd, ' 元'),
        ];

        if ($geoCurr['gsc_connected'] || $geoPrev['gsc_connected']) {
            $coreMetrics[] = seo_report_compare_metric('gsc_clicks', 'GSC 搜索点击', $geoCurr['gsc_clicks'], $geoPrev['gsc_clicks'], $cd, $pd);
            $coreMetrics[] = seo_report_compare_metric('gsc_impressions', 'GSC 搜索曝光', $geoCurr['gsc_impressions'], $geoPrev['gsc_impressions'], $cd, $pd);
        }

        // 页面级环比 + 衰减页面自动检测（上期 ≥ 5 次访问且本期下降 ≥ 20%）
        $allPages = array_unique(array_merge(array_keys($trCurr['pages']), array_keys($trPrev['pages'])));
        $pageRows = [];
        $decayPages = [];
        foreach ($allPages as $pg) {
            $cVal = (int)($trCurr['pages'][$pg] ?? 0);
            $pVal = (int)($trPrev['pages'][$pg] ?? 0);
            $cmp = seo_report_compare_metric('page:' . $pg, $pg, $cVal, $pVal, $cd, $pd);
            $row = [
                'page'        => $pg,
                'current'     => $cVal,
                'previous'    => $pVal,
                'delta'       => $cmp['delta'],
                'pct'         => $cmp['pct'],
                'trend'       => $cmp['trend'],
                'display_mom' => $cmp['display_mom'],
            ];
            $pageRows[] = $row;
            if ($pVal >= 5 && $cmp['pct'] !== null && $cmp['pct'] <= -20.0) {
                $decayPages[] = $row;
            }
        }
        usort($pageRows, fn($a, $b) => ($b['current'] <=> $a['current']) ?: ($b['previous'] <=> $a['previous']));
        usort($decayPages, fn($a, $b) => ($a['pct'] <=> $b['pct']));
        $topPages = array_slice($pageRows, 0, 15);
        $decayPages = array_slice($decayPages, 0, 10);

        // 三段式洞察（RULES-10：问题 / 根源 / 缓解）
        $pvM = $coreMetrics[0];
        $orgM = $coreMetrics[2];
        $aiM = $coreMetrics[3];
        $pubM = $coreMetrics[4];
        $revM = $coreMetrics[7];

        $trafficInsight = [
            'problem'    => $orgM['trend'] === 'down'
                ? "本期自然搜索流量环比下降（{$orgM['display_mom']}），且全站浏览量变化为 {$pvM['display_mom']}。"
                : ($pvM['trend'] === 'no_data'
                    ? '本期与上期尚未采集到足够页面访问事件，自然流量基线不足。'
                    : "本期全站流量 {$pvM['display_mom']}，自然搜索 {$orgM['display_mom']}，AI 引荐 {$aiM['display_mom']}。"),
            'root_cause' => count($decayPages) > 0
                ? sprintf('检测到 %d 个高流量页面环比跌幅超过 20%%（最大跌幅：%s %s），拉低整体自然流量。', count($decayPages), $decayPages[0]['page'], $decayPages[0]['display_mom'])
                : ($trCurr['organic_visits'] === 0 ? '前端埋点或自然搜索引荐归因样本较少，或近期新词尚未完成索引爬坡。' : '核心落地页与文章页整体承接稳定，暂无显著断崖式掉量页面。'),
            'mitigation' => count($decayPages) > 0
                ? '立即将衰减页面推入 MFlow decay_rework 队列，补充最新实测案例、结构化 FAQ 与内链入口。'
                : '保持核心转化页结构化数据完整，持续监测 AI 搜索引擎引荐占比变化并强化高转化关键词覆盖。',
        ];

        $contentInsight = [
            'problem'    => $ctCurr['missing_seo_count'] > 0
                ? sprintf('当前存量 %d 篇已发布文章中，有 %d 篇缺失 SEO 摘要（完整率 %.1f%%）；本期新发 %d 篇（%s）。', $ctCurr['total_published'], $ctCurr['missing_seo_count'], $ctCurr['seo_completeness'], $ctCurr['published_new'], $pubM['display_mom'])
                : sprintf('本期新发文章 %d 篇（%s），更新 %d 篇，SEO 元数据完整率 %.1f%%。', $ctCurr['published_new'], $pubM['display_mom'], $ctCurr['updated_refreshed'], $ctCurr['seo_completeness']),
            'root_cause' => $ctCurr['published_new'] < $ctPrev['published_new']
                ? '本期发布节奏较上期放缓，或稿件滞留在 MFlow 审阅/排期列尚未发布。'
                : ($ctCurr['missing_seo_count'] > 0 ? '历史文章导入或快写草稿发布时未强制补齐 seo_desc 描述字段。' : '内容生产与元数据治理保持稳定节奏。'),
            'mitigation' => $ctCurr['missing_seo_count'] > 0
                ? '优先补齐缺失 seo_desc 的高流量文章元数据，并结合 inFlow 情报/ZeroZen 剪藏稳定每周新稿供给。'
                : '推进 MFlow 多渠道分发矩阵，将本周高潜力文章同步铺设至外部渠道并追踪 AI 引用增量。',
        ];

        $conversionInsight = [
            'problem'    => sprintf('本期获客线索 %d 条（%s），成交营收 %.2f 元（%s）。', $cvCurr['leads'], $coreMetrics[6]['display_mom'], $cvCurr['revenue'], $revM['display_mom']),
            'root_cause' => ($cvCurr['leads'] === 0 && $cvCurr['revenue'] === 0.0)
                ? '本期窗口内暂无新增表单线索与 PayFlow 已支付成交记录，内容页到转化页的 CTA 导流仍需验证。'
                : ($revM['trend'] === 'down' ? '成交额较上期回落，需排查高流量内容页 CTA 与结账链路转化率变化。' : '内容获客与 PayFlow 商业闭环保持正向转化。'),
            'mitigation' => '在 Top 自然流量文章页嵌入 WebsFlow 对应场景落地页 CTA，通过 UserLoop 旅程断点监测跟进未付款意向访客。',
        ];

        $sections = [
            [
                'id'      => 'traffic_organic',
                'title'   => '一、自然搜索与 AI 引荐流量环比',
                'metrics' => array_slice($coreMetrics, 0, 4),
                'insight' => $trafficInsight,
            ],
            [
                'id'      => 'content_health',
                'title'   => '二、内容生产与 SEO 健康度环比',
                'metrics' => array_slice($coreMetrics, 4, 2),
                'insight' => $contentInsight,
            ],
            [
                'id'      => 'conversion_truth',
                'title'   => '三、获客线索与营收归因环比',
                'metrics' => array_slice($coreMetrics, 6, 2),
                'insight' => $conversionInsight,
            ],
        ];

        $report = [
            'id'              => 'seorpt_' . $win['period_type'] . '_' . $win['period_key'],
            'schema'          => 'openflow.seo_report.v1',
            'rules_standard'  => 'RULES-10',
            'period_type'     => $win['period_type'],
            'period_key'      => $win['period_key'],
            'title'           => $win['title'],
            'window'          => $win,
            'generated_at'    => gmdate('Y-m-d\TH:i:s\Z'),
            'gsc_connected'   => $geoCurr['gsc_connected'] || $geoPrev['gsc_connected'],
            'core_metrics'    => $coreMetrics,
            'sections'        => $sections,
            'top_pages'       => $topPages,
            'decay_pages'     => $decayPages,
            'content_health'  => $ctCurr,
            'geo_signals'     => ['current' => $geoCurr, 'previous' => $geoPrev],
            'decay_enqueued'  => [],
        ];

        // RULES-10 强制契约校验（任何缺环比或缺三段洞察直接拦截）
        $check = seo_report_validate_contract($report);
        $report['contract_check'] = $check;
        if (!$check['ok']) {
            return ['ok' => false, 'error' => 'RULES-10 强制环比契约校验失败', 'violations' => $check['violations']];
        }

        // 可选：自动把衰减页面推入 MFlow decay_rework 队列
        if (!empty($opts['enqueue_decay']) && $decayPages) {
            $report['decay_enqueued'] = seo_report_enqueue_decay_tasks($decayPages, $win['period_key']);
        }

        $report['markdown'] = seo_report_render_markdown($report);

        $shouldSave = !isset($opts['save']) || !empty($opts['save']);
        if ($shouldSave) {
            $dir = seo_report_dir();
            @mkdir($dir, 0755, true);
            $jsonPath = $dir . '/' . $report['id'] . '.json';
            $mdPath   = $dir . '/' . $report['id'] . '.md';
            if (function_exists('json_write')) {
                json_write($jsonPath, $report);
            } else {
                @file_put_contents($jsonPath, json_encode($report, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), LOCK_EX);
            }
            @file_put_contents($mdPath, $report['markdown'], LOCK_EX);

            $summaryRow = [
                'id'              => $report['id'],
                'period_type'     => $report['period_type'],
                'period_key'      => $report['period_key'],
                'title'           => $report['title'],
                'current_start'   => $win['current_start'],
                'current_end'     => $win['current_end'],
                'prev_start'      => $win['prev_start'],
                'prev_end'        => $win['prev_end'],
                'unequal_window'  => $win['unequal_window'],
                'decay_count'     => count($decayPages),
                'generated_at'    => $report['generated_at'],
                'headline_mom'    => [
                    'pageviews'      => $pvM['display_mom'],
                    'organic_visits' => $orgM['display_mom'],
                    'ai_referral'    => $aiM['display_mom'],
                    'revenue'        => $revM['display_mom'],
                ],
            ];
            if (function_exists('json_update')) {
                json_update(seo_report_index_file(), function (array $list) use ($summaryRow): array {
                    foreach ($list as $i => $row) {
                        if (is_array($row) && (string)($row['id'] ?? '') === $summaryRow['id']) {
                            $list[$i] = $summaryRow;
                            return $list;
                        }
                    }
                    array_unshift($list, $summaryRow);
                    return array_slice($list, 0, 120);
                });
            }

            if (!isset($opts['publish_event']) || !empty($opts['publish_event'])) {
                $eb = __DIR__ . '/EventBus.php';
                if (is_file($eb)) {
                    require_once $eb;
                    if (class_exists('EventBus')) {
                        EventBus::publish('seo.report.generated', [
                            'report_id'      => $report['id'],
                            'period_type'    => $report['period_type'],
                            'period_key'     => $report['period_key'],
                            'title'          => $report['title'],
                            'pageviews_mom'  => $pvM['display_mom'],
                            'organic_mom'    => $orgM['display_mom'],
                            'ai_mom'         => $aiM['display_mom'],
                            'decay_count'    => count($decayPages),
                        ], 'core:seo-report', 'seo_rpt:' . $report['id']);
                    }
                }
            }
        }

        return ['ok' => true, 'report' => $report];
    }

    /** 将衰减页面批量幂等推入 MFlow decay_rework 列 */
    function seo_report_enqueue_decay_tasks(array $decayPages, string $periodKey): array {
        $mfLib = __DIR__ . '/MFlowFactory.php';
        if (!is_file($mfLib)) return [];
        require_once $mfLib;
        if (!function_exists('mflow_task_upsert')) return [];

        $enqueued = [];
        foreach ($decayPages as $dp) {
            $pg = trim((string)($dp['page'] ?? ''));
            if ($pg === '') continue;
            $r = mflow_task_upsert([
                'title'     => '[SEO 衰减回炉] ' . $pg,
                'stage'     => 'decay_rework',
                'priority'  => 'high',
                'source'    => 'seo_report',
                'source_id' => $periodKey . ':' . $pg,
                'url'       => $pg,
                'excerpt'   => sprintf('SEO 环比报告（%s）检测到该页流量由 %d 降至 %d（%s），建议更新内容、补充结构化 FAQ 与内链。', $periodKey, (int)($dp['previous'] ?? 0), (int)($dp['current'] ?? 0), (string)($dp['display_mom'] ?? '')),
            ]);
            if (!empty($r['ok'])) {
                $enqueued[] = [
                    'page'    => $pg,
                    'task_id' => (string)($r['task']['id'] ?? ($r['id'] ?? '')),
                ];
            }
        }
        return $enqueued;
    }

    /** 渲染符合 RULES-10 标准的 Markdown 报告 */
    function seo_report_render_markdown(array $report): string {
        $w = (array)($report['window'] ?? []);
        $lines = [];
        $lines[] = '# ' . (string)($report['title'] ?? 'SEO 环比报告');
        $lines[] = '';
        $lines[] = sprintf(
            '> 本期：`%s` ～ `%s`（%d 天）｜ 对比上期：`%s` ～ `%s`（%d 天）%s｜ 标准：`%s`',
            (string)($w['current_start'] ?? ''),
            (string)($w['current_end'] ?? ''),
            (int)($w['current_days'] ?? 0),
            (string)($w['prev_start'] ?? ''),
            (string)($w['prev_end'] ?? ''),
            (int)($w['prev_days'] ?? 0),
            !empty($w['unequal_window']) ? '（不等长窗口已启用日均值口径）' : '',
            (string)($report['rules_standard'] ?? 'RULES-10')
        );
        $lines[] = '';
        $lines[] = '## 核心指标强制环比总览';
        $lines[] = '';
        $lines[] = '| 指标 | 上期 | 本期 | 环比（含日均值） | 上期日均 | 本期日均 |';
        $lines[] = '| --- | ---: | ---: | --- | ---: | ---: |';
        foreach ((array)($report['core_metrics'] ?? []) as $m) {
            $lines[] = sprintf(
                '| %s | %s | %s | %s | %s | %s |',
                (string)$m['label'],
                seo_report_fmt_num((float)$m['previous']) . (string)$m['unit'],
                seo_report_fmt_num((float)$m['current']) . (string)$m['unit'],
                (string)$m['display_mom'],
                seo_report_fmt_num((float)$m['daily_avg_previous']),
                seo_report_fmt_num((float)$m['daily_avg_current'])
            );
        }

        foreach ((array)($report['sections'] ?? []) as $sec) {
            $lines[] = '';
            $lines[] = '## ' . (string)($sec['title'] ?? '');
            $ins = (array)($sec['insight'] ?? []);
            $lines[] = '';
            $lines[] = '- 💡 **问题**：' . (string)($ins['problem'] ?? '');
            $lines[] = '- 🔍 **根源**：' . (string)($ins['root_cause'] ?? '');
            $lines[] = '- 🛠 **缓解**：' . (string)($ins['mitigation'] ?? '');
        }

        $topPages = (array)($report['top_pages'] ?? []);
        if ($topPages) {
            $lines[] = '';
            $lines[] = '## Top 页面环比明细';
            $lines[] = '';
            $lines[] = '| 页面路径 | 上期 | 本期 | 环比 |';
            $lines[] = '| --- | ---: | ---: | --- |';
            foreach ($topPages as $tp) {
                $lines[] = sprintf('| `%s` | %d | %d | %s |', (string)$tp['page'], (int)$tp['previous'], (int)$tp['current'], (string)$tp['display_mom']);
            }
        }

        $decay = (array)($report['decay_pages'] ?? []);
        if ($decay) {
            $lines[] = '';
            $lines[] = '## 内容衰减预警（环比跌幅 ≥ 20%）';
            $lines[] = '';
            foreach ($decay as $dp) {
                $lines[] = sprintf('- `%s`：%d → %d（%s）', (string)$dp['page'], (int)$dp['previous'], (int)$dp['current'], (string)$dp['display_mom']);
            }
        }

        $lines[] = '';
        return implode("\n", $lines);
    }

    /** 列出历史 SEO 周报/月报摘要 */
    function seo_report_list(string $periodType = '', int $limit = 20): array {
        $list = function_exists('json_read') ? (array)json_read(seo_report_index_file()) : [];
        if ($periodType !== '') {
            $pt = strtolower(trim($periodType));
            $list = array_values(array_filter($list, fn($r) => is_array($r) && (string)($r['period_type'] ?? '') === $pt));
        }
        return array_slice($list, 0, max(1, min(100, $limit)));
    }

    /** 读取单份历史完整报告 */
    function seo_report_get(string $reportId): ?array {
        $safe = preg_replace('/[^a-zA-Z0-9_\-]/', '', $reportId);
        if ($safe === '') return null;
        $file = seo_report_dir() . '/' . $safe . '.json';
        if (!is_file($file)) return null;
        $data = json_decode((string)file_get_contents($file), true);
        return is_array($data) ? $data : null;
    }
}
