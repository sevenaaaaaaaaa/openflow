<?php
declare(strict_types=1);
/**
 * InFlowProDeckBridge —— 将 inFlow 体系报表（SEO 周/月报、每周经营复盘单、外部情报与 14 天验证看板）
 * 统一发布为 ProDeck 交互式动态项目（dynamic deck，支持版本回滚、批注评论、权限分享与 /r/<slug> 访问）。
 */

require_once __DIR__ . '/ProDeck.php';

if (!function_exists('inflow_prodeck_ensure_deck')) {

    /**
     * 确保目标 ProDeck 动态报表项目存在（不存在则创建，已存在则复用并递增不可变版本）
     *
     * @return array<string,mixed>
     */
    function inflow_prodeck_ensure_deck(
        string $slug,
        string $name,
        string $desc,
        string $tags = 'inflow,report',
        string $operator = 'admin',
        string $visibility = 'members'
    ): array {
        $slug = strtolower(trim($slug));
        $proj = rh_project($slug);
        if ($proj) {
            return ['ok' => true, 'project' => $proj, 'created' => false];
        }
        $cr = rh_create_project($slug, $name, $desc, $visibility, $operator, 'dynamic', $tags, 'default');
        if (empty($cr['ok'])) {
            return ['ok' => false, 'error' => (string)($cr['error'] ?? 'create_prodeck_failed')];
        }
        return ['ok' => true, 'project' => rh_project($slug) ?? [], 'created' => true];
    }

    /**
     * 将 SEO 强制环比周报 / 月报（RULES-10）发布为 ProDeck 交互式报表
     *
     * @return array<string,mixed>
     */
    function inflow_publish_seo_report_to_prodeck(
        string $reportId = '',
        string $operator = 'admin',
        string $visibility = 'members'
    ): array {
        require_once __DIR__ . '/SeoReportSystem.php';

        $report = null;
        if ($reportId !== '') {
            $report = seo_report_get($reportId);
        } else {
            $list = seo_report_list('', 1);
            if (!empty($list[0]['id'])) {
                $report = seo_report_get((string)$list[0]['id']);
            }
        }
        if (!$report) {
            $gen = seo_report_generate('weekly');
            if (empty($gen['ok']) || !is_array($gen['report'] ?? null)) {
                return ['ok' => false, 'error' => 'seo_report_not_found'];
            }
            $report = $gen['report'];
        }

        $pType = strtolower((string)($report['period_type'] ?? 'weekly')) === 'monthly' ? 'monthly' : 'weekly';
        $slug  = 'inflow-seo-' . $pType;
        $title = (string)($report['title'] ?? ('SEO ' . ($pType === 'monthly' ? '月报' : '周报')));
        $w     = (array)($report['window'] ?? []);

        $ens = inflow_prodeck_ensure_deck(
            $slug,
            $pType === 'monthly' ? 'inFlow · SEO 强制环比月报' : 'inFlow · SEO 强制环比周报',
            '由 OpenFlow SEO 环比引擎（RULES-10）自动推送至 ProDeck 的交互式可视化报表，支持历史版本对比与团队批注。',
            'inflow,seo,report,' . $pType,
            $operator,
            $visibility
        );
        if (empty($ens['ok'])) {
            return $ens;
        }

        $blocks = [];

        // 1. KPI 卡片区（核心环比指标）
        $coreMetrics = (array)($report['core_metrics'] ?? []);
        $chartData = [];
        $metricRows = [];
        foreach ($coreMetrics as $m) {
            if (!is_array($m)) continue;
            $label = (string)($m['label'] ?? ($m['key'] ?? '指标'));
            $cur   = (float)($m['current'] ?? 0);
            $prev  = (float)($m['previous'] ?? 0);
            $unit  = (string)($m['unit'] ?? '');
            $pct   = isset($m['pct']) && is_numeric($m['pct']) ? (float)$m['pct'] : null;

            $kpi = [
                'type'  => 'kpi',
                'label' => $label,
                'value' => seo_report_fmt_num($cur) . $unit,
            ];
            if ($pct !== null) {
                $kpi['delta'] = $pct;
            }
            $blocks[] = $kpi;

            if (count($chartData) < 8) {
                $chartData[] = ['label' => $label . '（本期）', 'value' => $cur];
                $chartData[] = ['label' => $label . '（上期）', 'value' => $prev];
            }

            $metricRows[] = [
                $label,
                seo_report_fmt_num($prev) . $unit,
                seo_report_fmt_num($cur) . $unit,
                (string)($m['display_mom'] ?? ''),
                seo_report_fmt_num((float)($m['daily_avg_previous'] ?? 0)),
                seo_report_fmt_num((float)($m['daily_avg_current'] ?? 0)),
            ];
        }

        // 2. 对比柱状图
        if ($chartData) {
            $blocks[] = [
                'type'  => 'chart',
                'title' => '本期 vs 上期核心流量与转化对比',
                'kind'  => 'bars',
                'data'  => $chartData,
            ];
        }

        // 3. 强制环比明细表
        if ($metricRows) {
            $blocks[] = [
                'type'    => 'table',
                'title'   => '核心指标强制环比明细（' . (string)($w['current_start'] ?? '') . '～' . (string)($w['current_end'] ?? '') . '）',
                'columns' => ['指标', '上期', '本期', '环比变化', '上期日均', '本期日均'],
                'rows'    => $metricRows,
            ];
        }

        // 4. Top 页面环比表
        $topPages = (array)($report['top_pages'] ?? []);
        if ($topPages) {
            $tpRows = [];
            foreach (array_slice($topPages, 0, 15) as $tp) {
                $tpRows[] = [
                    (string)($tp['page'] ?? ''),
                    (string)(int)($tp['previous'] ?? 0),
                    (string)(int)($tp['current'] ?? 0),
                    (string)($tp['display_mom'] ?? ''),
                ];
            }
            $blocks[] = [
                'type'    => 'table',
                'title'   => 'Top 页面环比明细',
                'columns' => ['页面路径', '上期', '本期', '环比'],
                'rows'    => $tpRows,
            ];
        }

        // 5. RULES-10 三段式洞察（Markdown）
        $mdLines = [];
        $mdLines[] = sprintf(
            '> 本期 `%s`～`%s`（%d天） vs 上期 `%s`～`%s`（%d天）%s｜口径：`%s`',
            (string)($w['current_start'] ?? ''),
            (string)($w['current_end'] ?? ''),
            (int)($w['current_days'] ?? 0),
            (string)($w['prev_start'] ?? ''),
            (string)($w['prev_end'] ?? ''),
            (int)($w['prev_days'] ?? 0),
            !empty($w['unequal_window']) ? '（不等长窗口已启用日均值）' : '',
            (string)($report['rules_standard'] ?? 'RULES-10')
        );
        $checkItems = [];
        foreach ((array)($report['sections'] ?? []) as $sec) {
            if (!is_array($sec)) continue;
            $ins = (array)($sec['insight'] ?? []);
            $mdLines[] = '';
            $mdLines[] = '### ' . (string)($sec['title'] ?? '分析章节');
            $mdLines[] = '- 💡 **问题**：' . (string)($ins['problem'] ?? '');
            $mdLines[] = '- 🔍 **根源**：' . (string)($ins['root_cause'] ?? '');
            $mdLines[] = '- 🛠 **缓解**：' . (string)($ins['mitigation'] ?? '');
            if (!empty($ins['mitigation'])) {
                $checkItems[] = ['text' => '[' . (string)($sec['title'] ?? 'SEO') . '] ' . (string)$ins['mitigation'], 'done' => false];
            }
        }
        $blocks[] = [
            'type'  => 'text',
            'title' => 'RULES-10 三段式经营洞察',
            'md'    => implode("\n", $mdLines),
        ];

        // 6. 衰减回炉 & 优化行动清单
        foreach ((array)($report['decay_pages'] ?? []) as $dp) {
            if (!is_array($dp)) continue;
            $checkItems[] = [
                'text' => sprintf('衰减页面回炉：%s（%d → %d，%s）', (string)($dp['page'] ?? ''), (int)($dp['previous'] ?? 0), (int)($dp['current'] ?? 0), (string)($dp['display_mom'] ?? '')),
                'done' => false,
            ];
        }
        if ($checkItems) {
            $blocks[] = [
                'type'  => 'checklist',
                'title' => '可执行优化与衰减回炉清单',
                'items' => array_slice($checkItems, 0, 20),
            ];
        }

        $state = [
            'title'   => $title,
            'updated' => date('Y-m-d'),
            'blocks'  => $blocks,
        ];
        $saved = rh_save_state($slug, $state, 'inFlow SEO 报告同步：' . (string)($report['period_key'] ?? date('Y-m-d')), $operator);
        if (empty($saved['ok'])) {
            return $saved;
        }

        if (class_exists('EventBus')) {
            EventBus::publish('inflow.report.prodeck_published', [
                'kind'      => 'seo_' . $pType,
                'report_id' => (string)($report['id'] ?? ''),
                'slug'      => $slug,
                'version'   => (int)($saved['version'] ?? 1),
                'url'       => '/r/' . $slug,
            ], 'core:inflow-prodeck', 'ipd:' . $slug . ':' . (int)($saved['version'] ?? 1));
        }

        return [
            'ok'           => true,
            'slug'         => $slug,
            'version'      => (int)($saved['version'] ?? 1),
            'url'          => '/r/' . $slug,
            'report_id'    => (string)($report['id'] ?? ''),
            'title'        => $title,
            'blocks_count' => count($blocks),
        ];
    }

    /**
     * 将每周经营复盘单（GrowthFlywheelLoop）发布为 ProDeck 交互式经营战报
     *
     * @return array<string,mixed>
     */
    function inflow_publish_weekly_review_to_prodeck(
        string $reviewId = '',
        string $operator = 'admin',
        string $visibility = 'members'
    ): array {
        require_once __DIR__ . '/GrowthFlywheelLoop.php';

        $rev = null;
        if ($reviewId !== '') {
            $rev = flywheel_weekly_review_get($reviewId);
        } else {
            $list = flywheel_weekly_review_list(1);
            $rev = $list[0] ?? null;
        }
        if (!$rev) {
            $gen = flywheel_generate_weekly_review();
            if (empty($gen['ok']) || !is_array($gen['review'] ?? null)) {
                return ['ok' => false, 'error' => 'weekly_review_not_found'];
            }
            $rev = $gen['review'];
        }

        $slug = 'inflow-weekly-exec';
        $weekKey = (string)($rev['week_key'] ?? date('o-\WW'));
        $title = 'OpenFlow 每周经营复盘战报 · ' . $weekKey;
        $wm = (array)($rev['metrics'] ?? []);

        $ens = inflow_prodeck_ensure_deck(
            $slug,
            'inFlow · 每周经营复盘战报',
            'OpenFlow 增长飞轮每周自动汇总的全站净收入、成交单量、裂变 GMV、MFlow 产能与闭环归因战报。',
            'inflow,weekly,exec,flywheel',
            $operator,
            $visibility
        );
        if (empty($ens['ok'])) {
            return $ens;
        }

        $aeRev = 0.0;
        $aeWins = 0;
        if (is_file(__DIR__ . '/ActionExecutor.php')) {
            try {
                require_once __DIR__ . '/ActionExecutor.php';
                $aeSum = ae_outcome_summary(14);
                $aeRev = (float)($aeSum['attributed_revenue'] ?? 0);
                $aeWins = (int)($aeSum['wins'] ?? 0);
            } catch (\Throwable $e) {}
        }

        $netCur  = (float)($wm['net_revenue_cur'] ?? 0);
        $netPrev = (float)($wm['net_revenue_prev'] ?? 0);
        $netWow  = (float)($wm['net_revenue_wow_pct'] ?? 0);
        $ordCur  = (int)($wm['paid_orders_cur'] ?? 0);
        $ordPrev = (int)($wm['paid_orders_prev'] ?? 0);
        $pGmv    = (float)($wm['partner_gmv_cur'] ?? 0);
        $mfQueue = (int)($wm['mflow_queued'] ?? 0);
        $mfPub   = (int)($wm['mflow_published'] ?? 0);

        $blocks = [
            ['type' => 'kpi', 'label' => '本周净收入', 'value' => '¥' . number_format($netCur, 2), 'delta' => $netWow],
            ['type' => 'kpi', 'label' => '本周成交单', 'value' => $ordCur, 'delta' => (float)($ordCur - $ordPrev)],
            ['type' => 'kpi', 'label' => '裂变贡献 GMV', 'value' => '¥' . number_format($pGmv, 2)],
            ['type' => 'kpi', 'label' => '动作闭环归因营收（14天）', 'value' => '¥' . number_format($aeRev, 2), 'delta' => (float)$aeWins],
            ['type' => 'kpi', 'label' => 'MFlow 排队选题 / 已发布', 'value' => "{$mfQueue} / {$mfPub}"],
            [
                'type'  => 'chart',
                'title' => '本周 vs 上周核心经营对比',
                'kind'  => 'bars',
                'data'  => [
                    ['label' => '本周净收入', 'value' => $netCur],
                    ['label' => '上周净收入', 'value' => $netPrev],
                    ['label' => '裂变 GMV', 'value' => $pGmv],
                    ['label' => '闭环归因营收', 'value' => $aeRev],
                ],
            ],
            [
                'type'  => 'text',
                'title' => '本周亮点与瓶颈诊断（' . (string)($rev['period_start'] ?? '') . '～' . (string)($rev['period_end'] ?? '') . '）',
                'md'    => "### ✨ 本周亮点\n- " . implode("\n- ", (array)($rev['highlights'] ?: ['本周数据已汇总完成']))
                    . "\n\n### ⚠️ 瓶颈诊断\n- " . implode("\n- ", (array)($rev['bottlenecks'] ?: ['暂无明显经营短板'])),
            ],
        ];

        $checkItems = [];
        foreach ((array)($rev['recommendations'] ?? []) as $rc) {
            if (!is_array($rc)) continue;
            $checkItems[] = [
                'text' => '[' . (string)($rc['category'] ?? '增长') . '] ' . (string)($rc['title'] ?? '') . ' — ' . (string)($rc['expected_impact'] ?? ''),
                'done' => !empty($rc['materialized']),
            ];
        }
        if ($checkItems) {
            $blocks[] = [
                'type'  => 'checklist',
                'title' => '下周可执行行动建议（可协作勾选/批注）',
                'items' => $checkItems,
            ];
        }

        $state = [
            'title'   => $title,
            'updated' => date('Y-m-d'),
            'blocks'  => $blocks,
        ];
        $saved = rh_save_state($slug, $state, '每周经营复盘同步：' . $weekKey, $operator);
        if (empty($saved['ok'])) {
            return $saved;
        }

        if (class_exists('EventBus')) {
            EventBus::publish('inflow.report.prodeck_published', [
                'kind'      => 'weekly_exec',
                'review_id' => (string)($rev['id'] ?? ''),
                'slug'      => $slug,
                'version'   => (int)($saved['version'] ?? 1),
                'url'       => '/r/' . $slug,
            ], 'core:inflow-prodeck', 'ipd:' . $slug . ':' . (int)($saved['version'] ?? 1));
        }

        return [
            'ok'           => true,
            'slug'         => $slug,
            'version'      => (int)($saved['version'] ?? 1),
            'url'          => '/r/' . $slug,
            'review_id'    => (string)($rev['id'] ?? ''),
            'title'        => $title,
            'blocks_count' => count($blocks),
        ];
    }

    /**
     * 将 inFlow 外部情报与 14 天验证队列汇总发布为 ProDeck 协作看板
     *
     * @return array<string,mixed>
     */
    function inflow_publish_insights_digest_to_prodeck(
        string $operator = 'admin',
        string $visibility = 'members'
    ): array {
        $slug = 'inflow-insights-digest';
        $ens = inflow_prodeck_ensure_deck(
            $slug,
            'inFlow · 情报与 14 天验证全景看板',
            '汇总 OpenFlow 外部情报、CDP 洞察与 14 天效果验证队列的 ProDeck 交互式协作看板。',
            'inflow,insights,verification',
            $operator,
            $visibility
        );
        if (empty($ens['ok'])) {
            return $ens;
        }

        $insights = [];
        if (is_file(__DIR__ . '/InsightStore.php')) {
            try {
                require_once __DIR__ . '/InsightStore.php';
                if (function_exists('insight_store_list')) {
                    $insights = insight_store_list([], 30);
                }
            } catch (\Throwable $e) {}
        }

        // 验证项真源必须与写入方一致（InFlowWorkspace / insight-flow 插件写 data/plugins/insight-flow/）；
        // 此前读的是从不存在的 data/inflow/verifications.json，导致周报里的验证项恒为空。
        $verifFile = function_exists('insight_flow_verifications_file')
            ? insight_flow_verifications_file()
            : (function_exists('inflow_verifications_path')
                ? inflow_verifications_path()
                : DATA_DIR . '/plugins/insight-flow/verifications.json');
        $verifs = function_exists('json_read') ? (array)json_read($verifFile) : [];
        $pendingV = 0;
        $verifiedV = 0;
        $cards = [];
        foreach ($insights as $ins) {
            if (!is_array($ins)) continue;
            $cards[] = [
                'title'  => (string)($ins['title'] ?? ($ins['summary'] ?? '情报项')),
                'column' => '新情报',
            ];
        }
        foreach ($verifs as $v) {
            if (!is_array($v)) continue;
            $st = strtolower((string)($v['status'] ?? 'pending'));
            $isDone = in_array($st, ['verified', 'verified_win', 'done', 'completed'], true);
            if ($isDone) {
                $verifiedV++;
                $cards[] = ['title' => (string)($v['title'] ?? ($v['action'] ?? '已验证项')), 'column' => '已验证有效'];
            } else {
                $pendingV++;
                $cards[] = ['title' => (string)($v['title'] ?? ($v['action'] ?? '验证中项')), 'column' => '14天验证中'];
            }
        }

        $rows = [];
        foreach (array_slice($insights, 0, 20) as $ins) {
            if (!is_array($ins)) continue;
            $rows[] = [
                (string)($ins['title'] ?? ($ins['id'] ?? '')),
                (string)($ins['category'] ?? ($ins['kind'] ?? 'insight')),
                (string)($ins['priority'] ?? 'normal'),
                (string)($ins['status'] ?? 'new'),
                (string)($ins['source'] ?? 'inflow'),
            ];
        }

        $blocks = [
            ['type' => 'kpi', 'label' => '活跃外部情报', 'value' => count($insights)],
            ['type' => 'kpi', 'label' => '14天验证中', 'value' => $pendingV],
            ['type' => 'kpi', 'label' => '已验证闭环', 'value' => $verifiedV],
            [
                'type'    => 'board',
                'columns' => ['新情报', '14天验证中', '已验证有效'],
                'cards'   => array_slice($cards, 0, 40),
            ],
        ];
        if ($rows) {
            $blocks[] = [
                'type'    => 'table',
                'title'   => '最新高价值情报清单',
                'columns' => ['标题', '分类', '优先级', '状态', '来源'],
                'rows'    => $rows,
            ];
        }
        $blocks[] = [
            'type'  => 'text',
            'title' => '情报消化说明',
            'md'    => sprintf(
                "本看板由 OpenFlow inFlow 实时同步至 ProDeck。\n\n- 当前收录情报 **%d** 条\n- 14 天效果验证队列中 **%d** 条，已验证 **%d** 条\n- 可直接在 ProDeck 页面添加团队批注或回溯历史版本。",
                count($insights),
                $pendingV,
                $verifiedV
            ),
        ];

        $title = 'inFlow 情报与 14 天验证看板 · ' . date('Y-m-d');
        $saved = rh_save_state($slug, ['title' => $title, 'updated' => date('Y-m-d'), 'blocks' => $blocks], 'inFlow 情报全景同步', $operator);
        if (empty($saved['ok'])) {
            return $saved;
        }

        return [
            'ok'           => true,
            'slug'         => $slug,
            'version'      => (int)($saved['version'] ?? 1),
            'url'          => '/r/' . $slug,
            'title'        => $title,
            'blocks_count' => count($blocks),
        ];
    }

    /**
     * 列出已同步到 ProDeck 的 inFlow 交互式报表清单
     *
     * @return list<array<string,mixed>>
     */
    function inflow_prodeck_list_decks(): array {
        $out = [];
        foreach (rh_projects() as $p) {
            $slug = (string)($p['slug'] ?? '');
            if (!str_starts_with($slug, 'inflow-')) continue;
            $act = rh_active_version((int)$p['id']);
            $out[] = [
                'slug'       => $slug,
                'name'       => (string)($p['name'] ?? $slug),
                'url'        => '/r/' . $slug,
                'version'    => (int)($act['version'] ?? 0),
                'updated_at' => (string)($p['updated_at'] ?? ''),
                'visibility' => (string)($p['visibility'] ?? 'members'),
            ];
        }
        return $out;
    }
}
