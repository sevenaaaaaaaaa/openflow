<?php
declare(strict_types=1);
/**
 * InsightGlance —— 洞澜 inFlow「Glance」一屏总览（原「洞察总览」+「运营分析」合并升级）
 *
 * 以 CDP 为内核，一屏回答四个问题：
 *   1. 这一期经营怎么样？    —— 8 个核心 KPI，全部与上一等长周期做环比；
 *   2. 走势如何？            —— 访客 / 成交额按日趋势；
 *   3. 卡在哪、从哪来？      —— 转化漏斗、渠道来源、热门页面、线索来源、商品成交、RFM 分层；
 *   4. 下一步做什么？        —— 异常预警 + 来自风媒 MFlow（SEO/GEO）的同步信号 + 可执行清单。
 *
 * 输出即 ProDeck dynamic state（blocks），后台渲染与发布到 ProDeck（/r/inflow-glance）完全同构。
 */

require_once __DIR__ . '/ReportEngine.php';

if (!function_exists('glance_build')) {

    /** 允许的周期（天） */
    function glance_periods(): array {
        return [7 => '近 7 天', 14 => '近 14 天', 30 => '近 30 天', 90 => '近 90 天'];
    }

    function glance_days(mixed $raw): int {
        $d = (int)$raw;
        return isset(glance_periods()[$d]) ? $d : 7;
    }

    /** 表单提交（线索的另一来源）在窗口内的条数 */
    function glance_submissions(int $days, int $offsetDays = 0): int {
        $file = DATA_DIR . '/submissions/index.json';
        if (!is_file($file)) return 0;
        $to = time() - $offsetDays * 86400;
        $from = $to - $days * 86400;
        $n = 0;
        foreach ((array)json_read($file) as $s) {
            $t = is_array($s) ? strtotime((string)($s['created_at'] ?? '')) : false;
            if ($t !== false && $t >= $from && $t < $to) $n++;
        }
        return $n;
    }

    /** 单期核心指标 */
    function glance_period_metrics(int $days, int $offsetDays = 0): array {
        $events = report_fetch_rows('events', $days, $offsetDays);
        $visitors = []; $sessions = []; $pv = 0;
        foreach ($events as $e) {
            $k = report_distinct_key($e, 'users');
            if ($k !== '') $visitors[$k] = true;
            $s = (string)($e['session_id'] ?? '');
            if ($s !== '') $sessions[$s] = true;
            if (($e['event'] ?? '') === 'page_view') $pv++;
        }
        $paid = 0; $revenue = 0.0; $buyers = [];
        foreach (report_fetch_rows('orders', $days, $offsetDays) as $o) {
            if (in_array(strtolower((string)($o['status'] ?? '')), REPORT_UNPAID_STATUSES, true)) continue;
            $paid++;
            $revenue += (float)($o['amount'] ?? 0);
            $bk = report_distinct_key($o, 'buyers');
            if ($bk !== '') $buyers[$bk] = true;
        }
        $leads = count(report_fetch_rows('leads', $days, $offsetDays)) + glance_submissions($days, $offsetDays);
        $nv = count($visitors);
        return [
            'visitors'  => $nv,
            'sessions'  => count($sessions),
            'pageviews' => $pv,
            'events'    => count($events),
            'leads'     => $leads,
            'orders'    => $paid,
            'revenue'   => round($revenue, 2),
            'buyers'    => count($buyers),
            'conv'      => $nv > 0 ? round(count($buyers) / $nv * 100, 2) : 0.0,
            'aov'       => $paid > 0 ? round($revenue / $paid, 2) : 0.0,
        ];
    }

    /** 风媒 MFlow（SEO / GEO）推送到 inFlow 的同步信号 —— inFlow 只消费，不另设入口 */
    function glance_mflow_signals(): array {
        $out = ['seo' => null, 'intel' => 0, 'pending_verify' => 0, 'url' => '/content-hub?tab=seo'];
        try {
            require_once __DIR__ . '/SeoReportSystem.php';
            $list = seo_report_list('', 1);
            if (!empty($list[0])) {
                $r = $list[0];
                $out['seo'] = [
                    'title'          => (string)($r['title'] ?? 'SEO 环比报告'),
                    'period'         => trim((string)($r['current_start'] ?? '') . ' ～ ' . (string)($r['current_end'] ?? '')),
                    'pageviews_mom'  => (string)($r['headline_mom']['pageviews'] ?? '—'),
                    'organic_mom'    => (string)($r['headline_mom']['organic_visits'] ?? '—'),
                    'decay'          => (int)($r['decay_count'] ?? 0),
                    'url'            => '/content-hub?tab=seo&sub=reports&report_id=' . rawurlencode((string)($r['id'] ?? '')),
                ];
            }
        } catch (\Throwable $e) {}
        try {
            require_once __DIR__ . '/InFlowWorkspace.php';
            $m = inflow_cdp_metrics();
            $out['intel'] = (int)$m['insights'];
            $out['pending_verify'] = (int)$m['pending_verifs'];
        } catch (\Throwable $e) {}
        return $out;
    }

    /** 某维度 Top N（events 去重访客），返回 chart data */
    function glance_top(string $source, string $metric, string $dimension, int $days, int $limit = 8): array {
        $res = report_aggregate(report_fetch_rows($source, $days), $source, $metric, $dimension, [], $limit);
        return array_values(array_filter(
            array_map(static fn(array $r): array => ['label' => (string)$r['label'], 'value' => (float)$r['value']], $res['rows']),
            static fn(array $r): bool => $r['value'] > 0
        ));
    }

    /** 按日序列（补零） */
    function glance_daily(string $source, string $metric, int $days): array {
        $res = report_aggregate(report_fetch_rows($source, $days), $source, $metric, 'day', [], 400);
        $by = [];
        foreach ($res['rows'] as $r) $by[(string)$r['label']] = (float)$r['value'];
        $out = [];
        for ($i = $days - 1; $i >= 0; $i--) {
            $d = date('Y-m-d', time() - $i * 86400);
            $out[] = ['label' => substr($d, 5), 'value' => round($by[$d] ?? 0, 2)];
        }
        return $out;
    }

    /**
     * 构建 Glance。
     *
     * @return array{days:int,label:string,cur:array,prev:array,signals:array,alerts:list<string>,at_risk:array,state:array}
     */
    function glance_build(int $days = 7): array {
        $days = glance_days($days);
        $cur = glance_period_metrics($days);
        $prev = glance_period_metrics($days, $days);
        $signals = glance_mflow_signals();
        $profiles = function_exists('cdp_profile_count') ? cdp_profile_count() : 0;

        $kpiDef = [
            ['visitors', '访客（去重）', false],
            ['pageviews', '页面浏览 PV', false],
            ['leads', '新增线索', false],
            ['orders', '成交订单', false],
            ['revenue', '成交额', true],
            ['conv', '访客→成交转化率', false],
            ['aov', '客单价', true],
        ];
        $blocks = [];
        $alerts = [];
        foreach ($kpiDef as [$k, $label, $money]) {
            $v = $cur[$k];
            $blk = ['type' => 'kpi', 'label' => $label, 'value' => $k === 'conv' ? $v . '%' : ($money ? '¥' . number_format((float)$v, 2) : (int)$v)];
            $d = report_pct_delta((float)$cur[$k], (float)$prev[$k]);
            if ($d !== null) {
                $blk['delta'] = $d;
                if ($d <= -20) $alerts[] = "⚠️ **{$label}** 环比 {$d}%（{$prev[$k]} → {$cur[$k]}），优先排查";
                elseif ($d >= 30) $alerts[] = "✨ **{$label}** 环比 +{$d}%，复盘放大有效动作";
            } elseif ((float)$v > 0) {
                $blk['hint'] = '上期无数据';
            }
            $blocks[] = $blk;
        }
        $blocks[] = ['type' => 'kpi', 'label' => 'CDP 画像总量', 'value' => (int)$profiles, 'hint' => '累计 · 统一身份'];

        $blocks[] = ['type' => 'chart', 'title' => '每日访客趋势', 'kind' => 'columns', 'data' => glance_daily('events', 'users', $days)];
        $blocks[] = ['type' => 'chart', 'title' => '每日成交额趋势（¥）', 'kind' => 'columns', 'data' => glance_daily('orders', 'revenue', $days)];

        $funnel = [];
        try {
            if (!function_exists('analytics_funnel')) require_once __DIR__ . '/AnalyticsSystem.php';
            foreach (analytics_funnel() as $s) $funnel[] = ['label' => (string)$s['name'] . '（' . (string)$s['rate'] . '%）', 'value' => (int)$s['count']];
        } catch (\Throwable $e) {}
        $blocks[] = ['type' => 'chart', 'title' => '转化漏斗（近 30 天）', 'kind' => 'bars', 'data' => $funnel];

        $channels = glance_top('events', 'users', 'utm_source', $days);
        $byChannel = glance_top('events', 'users', 'channel', $days);
        if (count(array_filter($byChannel, static fn($r) => $r['label'] !== '(未标注)')) > count(array_filter($channels, static fn($r) => $r['label'] !== '(未标注)'))) $channels = $byChannel;
        $blocks[] = ['type' => 'chart', 'title' => '访客来源渠道', 'kind' => 'bars', 'data' => $channels];

        $pages = report_aggregate(report_fetch_rows('events', $days), 'events', 'events', 'page', [['field' => 'event', 'op' => 'eq', 'value' => 'page_view']], 10);
        $pageUsers = [];
        foreach (report_aggregate(report_fetch_rows('events', $days), 'events', 'users', 'page', [['field' => 'event', 'op' => 'eq', 'value' => 'page_view']], 200)['rows'] as $r) $pageUsers[(string)$r['label']] = (int)$r['value'];
        $blocks[] = ['type' => 'table', 'title' => '热门页面 Top 10', 'columns' => ['页面', 'PV', '访客'],
            'rows' => array_map(static fn(array $r): array => [(string)$r['label'], (string)(int)$r['value'], (string)($pageUsers[(string)$r['label']] ?? 0)], $pages['rows'])];

        $blocks[] = ['type' => 'chart', 'title' => '线索来源', 'kind' => 'bars', 'data' => glance_top('leads', 'leads', 'source', $days)];

        $prodRev = report_aggregate(report_fetch_rows('orders', $days), 'orders', 'revenue', 'course', [], 10);
        $prodCnt = [];
        foreach (report_aggregate(report_fetch_rows('orders', $days), 'orders', 'orders', 'course', [], 200)['rows'] as $r) $prodCnt[(string)$r['label']] = (int)$r['value'];
        $blocks[] = ['type' => 'table', 'title' => '商品 / 课程成交 Top 10', 'columns' => ['商品', '订单', '成交额'],
            'rows' => array_map(static fn(array $r): array => [(string)$r['label'], (string)($prodCnt[(string)$r['label']] ?? 0), '¥' . number_format((float)$r['value'], 2)], array_values(array_filter($prodRev['rows'], static fn($r) => (float)$r['value'] > 0)))];

        $atRisk = [];
        try {
            if (!function_exists('analytics_rfm')) require_once __DIR__ . '/AnalyticsSystem.php';
            $rfm = analytics_rfm();
            $labels = ['high_value' => '高价值', 'potential' => '潜力', 'new' => '新客', 'at_risk' => '流失风险', 'churned' => '沉睡'];
            $rfmData = [];
            foreach ($labels as $k => $l) $rfmData[] = ['label' => $l, 'value' => (int)($rfm[$k] ?? 0)];
            $blocks[] = ['type' => 'chart', 'title' => 'RFM 客户分层', 'kind' => 'bars', 'data' => $rfmData];
            $atRisk = analytics_at_risk();
        } catch (\Throwable $e) {}

        if ($cur['events'] === 0) $alerts[] = '📡 本期没有任何行为事件：先到「埋点与接入」装一行 SDK 并做健康检查';
        if ($atRisk) $alerts[] = '🚨 ' . count($atRisk) . ' 位有消费记录的会员 7–30 天未互动，可一键发挽回邮件';
        if (!empty($signals['seo']['decay'])) $alerts[] = '📉 MFlow SEO 报告检出 ' . (int)$signals['seo']['decay'] . ' 个衰减页，建议推入改稿回炉';
        if ($signals['pending_verify'] > 0) $alerts[] = '⏱️ ' . $signals['pending_verify'] . ' 条情报动作处于 14 天效果验证中';

        $md = ["## 异常与信号（{$days} 天 vs 上一 {$days} 天）"];
        foreach ($alerts ?: ['✅ 本期核心指标无显著异常'] as $a) $md[] = '- ' . $a;
        $md[] = '';
        $md[] = '### 来自风媒 MFlow 的 SEO / GEO 同步';
        if ($signals['seo']) {
            $s = $signals['seo'];
            $md[] = "- {$s['title']}（{$s['period']}）：PV 环比 {$s['pageviews_mom']}，自然搜索环比 {$s['organic_mom']}，衰减页 {$s['decay']} 个";
        } else {
            $md[] = '- 尚未生成 SEO 环比报告（在 风媒 MFlow › SEO 与 GEO 生成后自动同步到这里）';
        }
        $md[] = "- 外部情报 {$signals['intel']} 条 · 14 天验证中 {$signals['pending_verify']} 条";
        $head = [];
        $rest = [];
        foreach ($blocks as $b) { if ($b['type'] === 'kpi') $head[] = $b; else $rest[] = $b; }
        $head[] = ['type' => 'text', 'title' => '', 'md' => implode("\n", $md)];
        $todo = [];
        foreach ($alerts as $a) if (str_starts_with($a, '⚠️') || str_starts_with($a, '🚨') || str_starts_with($a, '📉')) $todo[] = ['text' => str_replace('**', '', $a), 'done' => false];
        if ($todo) $rest[] = ['type' => 'checklist', 'title' => '本期待处理', 'items' => array_slice($todo, 0, 12)];
        $blocks = array_merge($head, $rest);

        return [
            'days'    => $days,
            'label'   => glance_periods()[$days],
            'cur'     => $cur,
            'prev'    => $prev,
            'signals' => $signals,
            'alerts'  => $alerts,
            'at_risk' => $atRisk,
            'state'   => ['title' => 'inFlow Glance · ' . glance_periods()[$days] . '经营总览', 'updated' => date('Y-m-d'), 'blocks' => $blocks],
        ];
    }

    /** 发布 Glance 到 ProDeck（/r/inflow-glance，每次发布递增不可变版本） */
    function glance_publish_prodeck(int $days, string $operator = 'admin'): array {
        require_once __DIR__ . '/InFlowProDeckBridge.php';
        $slug = 'inflow-glance';
        $ens = inflow_prodeck_ensure_deck($slug, 'inFlow · Glance 经营总览', 'inFlow Glance 一屏总览：核心 KPI 环比、趋势、漏斗、渠道、RFM 与异常信号，由后台一键同步。', 'inflow,glance,cockpit', $operator);
        if (empty($ens['ok'])) return $ens;
        $g = glance_build($days);
        $saved = rh_save_state($slug, $g['state'], 'Glance 同步：' . $g['label'], $operator);
        if (empty($saved['ok'])) return $saved;
        return ['ok' => true, 'slug' => $slug, 'url' => '/r/' . $slug, 'version' => (int)($saved['version'] ?? 1)];
    }
}
