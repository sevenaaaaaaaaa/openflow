<?php
declare(strict_types=1);
/**
 * ReportEngine — 自定义报表：任意「维度 × 指标 × 筛选」+ 下钻
 *
 * 把固定指标变成可组合报表：选数据源(events/orders/leads)、选指标(次数/去重人数/营收…)、
 * 选维度(日期/页面/渠道/设备/UTM/课程/阶段…)、加筛选条件，服务端聚合；每一行可下钻到原始记录。
 * 报表可保存复用。聚合在 PHP 完成（无 SQL 拼接，避免注入）。
 */

function report_dir(): string { return DATA_DIR . '/reports'; }
function report_saved_file(): string { return report_dir() . '/index.json'; }

/** 维度目录（按来源） */
function report_dimensions(string $source = ''): array {
    $all = [
        'events' => ['day' => '日期', 'event' => '事件', 'page' => '页面', 'event_category' => '事件类别', 'channel' => '渠道', 'device' => '设备', 'browser' => '浏览器', 'os' => '系统', 'utm_source' => 'UTM来源', 'utm_medium' => 'UTM媒介', 'utm_campaign' => 'UTM活动', 'country' => '国家'],
        'orders' => ['day' => '日期', 'course' => '商品/课程', 'source' => '来源', 'status' => '状态', 'payment_method' => '支付方式'],
        'leads' => ['day' => '日期', 'stage' => '阶段', 'source' => '来源', 'owner' => '负责人'],
    ];
    return $source !== '' ? ($all[$source] ?? []) : $all;
}

/** 指标目录（按来源） */
function report_metrics(string $source = ''): array {
    $all = [
        'events' => ['events' => '事件次数', 'users' => '去重访客', 'sessions' => '会话数'],
        'orders' => ['orders' => '订单数', 'revenue' => '成交额', 'buyers' => '成交人数'],
        'leads' => ['leads' => '线索数', 'pipeline_value' => '管道金额'],
    ];
    return $source !== '' ? ($all[$source] ?? []) : $all;
}

/** 取某行的维度值 */
function report_dim_value(array $row, string $source, string $dim): string {
    $props = (array)($row['properties'] ?? $row['props'] ?? []);
    switch ($dim) {
        case 'day': return substr((string)($row['paid_at'] ?? $row['created_at'] ?? $row['timestamp'] ?? $row['time'] ?? ''), 0, 10);
        case 'event': return (string)($row['event'] ?? '');
        case 'page': return (string)($row['page'] ?? $row['url'] ?? '');
        case 'event_category': return (string)($row['event_category'] ?? ($props['event_category'] ?? ''));
        case 'course': return (string)($row['course_title'] ?? $row['goods_title'] ?? '');
        case 'status': return (string)($row['status'] ?? '');
        case 'payment_method': return (string)($row['payment_method'] ?? '');
        case 'stage': return (string)($row['stage'] ?? '');
        case 'source': return (string)($row['source'] ?? '');
        case 'owner': return (string)($row['owner'] ?? '');
        default: return (string)($props[$dim] ?? ($row[$dim] ?? ''));
    }
}

/** 是否去重指标 */
function report_metric_is_distinct(string $source, string $metric): bool {
    return in_array($metric, ['users', 'sessions', 'buyers'], true);
}

/** 去重键：访客取 uid/visitor_id/member_id，会话取 session_id，成交人取 member_id/email（第一个非空值） */
function report_distinct_key(array $row, string $metric): string {
    $fields = match ($metric) {
        'sessions' => ['session_id'],
        'buyers'   => ['member_id', 'email', 'buyer_email', 'uid', 'id'],
        default    => ['uid', 'visitor_id', 'member_id', 'session_id', 'id'],
    };
    foreach ($fields as $f) {
        $v = (string)($row[$f] ?? '');
        if ($v !== '') return $v;
    }
    return '';
}

/** 不计入成交额的订单状态 */
const REPORT_UNPAID_STATUSES = ['pending', 'unpaid', 'cancelled', 'canceled', 'refunded', 'failed', 'closed', 'expired'];

/** 命中筛选条件 */
function report_row_matches(array $row, string $source, array $filters): bool {
    foreach ($filters as $f) {
        if (!is_array($f)) continue;
        $dim = (string)($f['field'] ?? ''); $op = (string)($f['op'] ?? 'eq'); $val = (string)($f['value'] ?? '');
        if ($dim === '' ) continue;
        $actual = report_dim_value($row, $source, $dim);
        if ($op === 'eq' && $actual !== $val) return false;
        if ($op === 'neq' && $actual === $val) return false;
        if ($op === 'contains' && mb_stripos($actual, $val) === false) return false;
        if ($op === 'in') { $set = array_filter(array_map('trim', explode(',', $val))); if ($set && !in_array($actual, $set, true)) return false; }
    }
    return true;
}

/** 纯聚合：rows → 按维度分组的指标值 */
function report_aggregate(array $rows, string $source, string $metric, string $dimension, array $filters = [], int $limit = 20): array {
    $groups = [];
    foreach ($rows as $row) {
        if (!is_array($row)) continue;
        if (!report_row_matches($row, $source, $filters)) continue;
        $label = report_dim_value($row, $source, $dimension);
        if ($label === '') $label = '(未标注)';
        if (!isset($groups[$label])) $groups[$label] = ['sum' => 0.0, 'set' => []];
        if (report_metric_is_distinct($source, $metric)) {
            $key = report_distinct_key($row, $metric);
            if ($key !== '') $groups[$label]['set'][$key] = true;
        } elseif ($metric === 'revenue' || $metric === 'pipeline_value') {
            if ($metric === 'revenue' && in_array(strtolower((string)($row['status'] ?? '')), REPORT_UNPAID_STATUSES, true)) continue;
            $groups[$label]['sum'] += (float)($row['amount'] ?? $row['value'] ?? 0);
        } else {
            $groups[$label]['sum'] += 1;
        }
    }
    $rowsOut = [];
    foreach ($groups as $label => $g) {
        $rowsOut[] = ['label' => $label, 'value' => report_metric_is_distinct($source, $metric) ? count($g['set']) : round($g['sum'], 2)];
    }
    usort($rowsOut, fn($a, $b) => $b['value'] <=> $a['value']);
    $total = array_sum(array_column($rowsOut, 'value'));
    return ['rows' => array_slice($rowsOut, 0, $limit), 'total' => round($total, 2), 'dimension' => $dimension, 'metric' => $metric, 'source' => $source];
}

/** 行的时间戳（订单优先 paid_at；事件兼容 EventStore 的 timestamp） */
function report_row_time(array $row): int {
    foreach (['paid_at', 'created_at', 'timestamp', 'time'] as $f) {
        $v = (string)($row[$f] ?? '');
        if ($v !== '' && ($t = strtotime($v)) !== false) return $t;
    }
    return 0;
}

/**
 * 某来源全部原始行（单请求内缓存）。事件行统一成 created_at / uid / page 口径
 * （EventStore 返回的是 timestamp / visitor_id / url，旧实现按 created_at 过滤导致事件报表恒为空）。
 */
function report_source_rows(string $source): array {
    static $cache = [];
    if (isset($cache[$source])) return $cache[$source];
    $out = [];
    try {
        if ($source === 'orders') {
            if (!function_exists('shop_all_orders')) require_once __DIR__ . '/ShopSystem.php';
            $out = array_values(array_filter(shop_all_orders(), 'is_array'));
        } elseif ($source === 'leads') {
            if (!function_exists('crm_get')) require_once __DIR__ . '/CrmSystem.php';
            foreach ((array)(crm_get()['leads'] ?? []) as $l) {
                if (!is_array($l)) continue;
                $l['source'] = $l['source'] ?? '';
                $out[] = $l;
            }
        } else {
            if (!class_exists('CdpSystem')) require_once __DIR__ . '/CdpSystem.php';
            foreach (CdpSystem::allEvents(10000) as $e) {
                if (!is_array($e)) continue;
                $e['created_at'] = $e['created_at'] ?? ($e['timestamp'] ?? '');
                $e['uid'] = (string)($e['uid'] ?? '') !== '' ? $e['uid'] : (string)($e['visitor_id'] ?? '');
                $e['page'] = $e['page'] ?? ($e['url'] ?? '');
                $out[] = $e;
            }
        }
    } catch (\Throwable $e) {}
    return $cache[$source] = $out;
}

/**
 * 取某来源原始行：时间落在 [now-(days+offset)天, now-offset天) 的记录。
 * offsetDays=days 即「上一周期」，供 KPI 环比。无时间的线索只计入当前周期。
 */
function report_fetch_rows(string $source, int $days = 30, int $offsetDays = 0): array {
    $to = time() - max(0, $offsetDays) * 86400;
    $from = $to - max(1, $days) * 86400;
    $out = [];
    foreach (report_source_rows($source) as $row) {
        $t = report_row_time($row);
        if ($t === 0) { if ($source === 'leads' && $offsetDays === 0) $out[] = $row; continue; }
        if ($t >= $from && $t < $to) $out[] = $row;
    }
    return $out;
}

/** 运行报表 */
function report_run(array $spec): array {
    $source = in_array($spec['source'] ?? '', ['events', 'orders', 'leads'], true) ? $spec['source'] : 'events';
    $metric = (string)($spec['metric'] ?? array_key_first(report_metrics($source)));
    if (!isset(report_metrics($source)[$metric])) $metric = array_key_first(report_metrics($source));
    $dimension = (string)($spec['dimension'] ?? 'day');
    if (!isset(report_dimensions($source)[$dimension])) $dimension = array_key_first(report_dimensions($source));
    $days = max(1, min(365, (int)($spec['days'] ?? 30)));
    $limit = max(5, min(100, (int)($spec['limit'] ?? 20)));
    $rows = report_fetch_rows($source, $days);
    $res = report_aggregate($rows, $source, $metric, $dimension, (array)($spec['filters'] ?? []), $limit);
    $res['spec'] = ['source' => $source, 'metric' => $metric, 'dimension' => $dimension, 'days' => $days, 'filters' => array_values((array)($spec['filters'] ?? []))];
    return $res;
}

/** 下钻：某维度值对应的原始记录（供跳转/查看） */
function report_drill(array $spec, string $value, int $limit = 50): array {
    $source = in_array($spec['source'] ?? '', ['events', 'orders', 'leads'], true) ? $spec['source'] : 'events';
    $dimension = (string)($spec['dimension'] ?? 'day');
    $days = max(1, min(365, (int)($spec['days'] ?? 30)));
    $rows = report_fetch_rows($source, $days);
    $out = [];
    foreach ($rows as $row) {
        if (report_dim_value($row, $source, $dimension) !== $value) continue;
        if ($source === 'orders') {
            $out[] = ['id' => (string)($row['id'] ?? ''), 'title' => (string)($row['course_title'] ?? $row['goods_title'] ?? ''), 'extra' => '¥' . number_format((float)($row['amount'] ?? 0), 2), 'url' => '/orders'];
        } elseif ($source === 'leads') {
            $em = (string)($row['email'] ?? ''); $out[] = ['id' => $em, 'title' => (string)($row['name'] ?? $em), 'extra' => (string)($row['stage'] ?? ''), 'url' => '/crm-lead-detail?email=' . urlencode($em)];
        } else {
            $uid = (string)($row['uid'] ?? $row['visitor_id'] ?? '');
            $out[] = ['id' => $uid, 'title' => (string)($row['event'] ?? ''), 'extra' => (string)($row['page'] ?? ''), 'url' => $uid !== '' ? '/person?id=' . urlencode($uid) : ''];
        }
        if (count($out) >= $limit) break;
    }
    return ['rows' => $out, 'count' => count($out), 'value' => $value];
}

/* ── 保存的报表 ── */
function report_saved(): array { $d = json_read(report_saved_file()); return is_array($d) ? array_values($d) : []; }
function report_find(string $id): ?array { foreach (report_saved() as $r) if (($r['id'] ?? '') === $id) return $r; return null; }
function report_save(array $r): array {
    $name = trim((string)($r['name'] ?? ''));
    if ($name === '') return ['ok' => false, 'error' => '报表名必填'];
    $id = preg_replace('/[^a-z0-9_-]/', '', (string)($r['id'] ?? ''));
    if ($id === '') $id = 'rpt_' . date('YmdHis') . substr(bin2hex(random_bytes(3)), 0, 4);
    $row = ['id' => $id, 'name' => mb_substr($name, 0, 60), 'spec' => (array)($r['spec'] ?? []), 'updated_at' => date('Y-m-d H:i:s')];
    if (isset($r['widgets']) && is_array($r['widgets'])) {
        $row['widgets'] = report_normalize_widgets($r['widgets']);
        $row['days'] = max(1, min(365, (int)($r['days'] ?? 30)));
        $row['desc'] = mb_substr(trim((string)($r['desc'] ?? '')), 0, 200);
    }
    $prev = report_find($id);
    if ($prev && !empty($prev['prodeck_slug'])) $row['prodeck_slug'] = (string)$prev['prodeck_slug'];
    $list = report_saved(); $found = false;
    foreach ($list as &$x) if (($x['id'] ?? '') === $id) { $x = $row; $found = true; break; }
    unset($x);
    if (!$found) $list[] = $row;
    json_write(report_saved_file(), $list);
    return ['ok' => true, 'report' => $row];
}
function report_delete(string $id): bool {
    $list = array_values(array_filter(report_saved(), fn($r) => ($r['id'] ?? '') !== $id));
    return json_write(report_saved_file(), $list);
}

/* ── 报表看板（v2）：多组件报表，组件 1:1 对应 ProDeck 驾驶舱 block ──
 * 组件类型：kpi（总量 + 上期环比）· chart（按维度条形图）· trend（按日柱状趋势）· table（维度明细 + 占比）· text（结论/备注）
 * 报表整体共用一个周期（days），KPI 与上一等长周期对比 —— 与 ProDeck kpi.delta 同口径，发布后视觉一致。
 */

const REPORT_WIDGET_TYPES = ['kpi', 'chart', 'trend', 'table', 'text'];

/** 规范化组件列表（丢弃非法项，限制 40 个） */
function report_normalize_widgets(array $widgets): array {
    $out = [];
    foreach ($widgets as $w) {
        if (!is_array($w)) continue;
        $type = (string)($w['type'] ?? '');
        if (!in_array($type, REPORT_WIDGET_TYPES, true)) continue;
        $item = ['type' => $type, 'title' => mb_substr(trim((string)($w['title'] ?? '')), 0, 80)];
        if ($type === 'text') {
            $item['md'] = mb_substr((string)($w['md'] ?? ''), 0, 4000);
        } else {
            $source = in_array($w['source'] ?? '', ['events', 'orders', 'leads'], true) ? (string)$w['source'] : 'events';
            $metric = (string)($w['metric'] ?? '');
            if (!isset(report_metrics($source)[$metric])) $metric = (string)array_key_first(report_metrics($source));
            $dim = $type === 'trend' ? 'day' : (string)($w['dimension'] ?? '');
            if (!isset(report_dimensions($source)[$dim])) $dim = (string)array_key_first(report_dimensions($source));
            $filters = [];
            foreach ((array)($w['filters'] ?? []) as $f) {
                if (!is_array($f) || (string)($f['field'] ?? '') === '' || (string)($f['value'] ?? '') === '') continue;
                $filters[] = ['field' => (string)$f['field'], 'op' => in_array($f['op'] ?? 'eq', ['eq', 'neq', 'contains', 'in'], true) ? (string)$f['op'] : 'eq', 'value' => (string)$f['value']];
            }
            $item += ['source' => $source, 'metric' => $metric, 'dimension' => $dim, 'filters' => $filters, 'limit' => max(3, min(30, (int)($w['limit'] ?? 10)))];
        }
        $out[] = $item;
        if (count($out) >= 40) break;
    }
    return $out;
}

/** 老报表（单 spec）→ 组件列表 */
function report_widgets_of(array $report): array {
    if (!empty($report['widgets']) && is_array($report['widgets'])) return report_normalize_widgets($report['widgets']);
    $spec = (array)($report['spec'] ?? []);
    if (!$spec) return [];
    return report_normalize_widgets([
        ['type' => 'kpi', 'title' => '', 'source' => $spec['source'] ?? 'events', 'metric' => $spec['metric'] ?? '', 'filters' => $spec['filters'] ?? []],
        ['type' => 'chart', 'title' => '', 'source' => $spec['source'] ?? 'events', 'metric' => $spec['metric'] ?? '', 'dimension' => $spec['dimension'] ?? '', 'filters' => $spec['filters'] ?? []],
    ]);
}

/** 环比百分比（上期为 0 时返回 null，避免无意义的 ∞） */
function report_pct_delta(float $cur, float $prev): ?float {
    if ($prev == 0.0) return null;
    return round(($cur - $prev) / abs($prev) * 100, 1);
}

/** 指标的单期总量（去重指标对全期去重，而非各组相加） */
function report_metric_total(string $source, string $metric, array $filters, int $days, int $offsetDays = 0): float {
    $rows = report_fetch_rows($source, $days, $offsetDays);
    if (report_metric_is_distinct($source, $metric)) {
        $set = [];
        foreach ($rows as $r) {
            if (!is_array($r) || !report_row_matches($r, $source, $filters)) continue;
            $k = report_distinct_key($r, $metric);
            if ($k !== '') $set[$k] = true;
        }
        return (float)count($set);
    }
    $agg = report_aggregate($rows, $source, $metric, 'day', $filters, 100000);
    return (float)$agg['total'];
}

/** 运行单个组件 → ProDeck block（schema 与 lib/ProDeck.php rh_validate_state 完全一致） */
function report_widget_block(array $w, int $days): array {
    $type = (string)$w['type'];
    if ($type === 'text') {
        return ['type' => 'text', 'title' => (string)($w['title'] ?? ''), 'md' => (string)($w['md'] ?? '')];
    }
    $source = (string)$w['source']; $metric = (string)$w['metric'];
    $mLabel = report_metrics($source)[$metric] ?? $metric;
    $dLabel = report_dimensions($source)[$w['dimension']] ?? (string)$w['dimension'];
    $money = in_array($metric, ['revenue', 'pipeline_value'], true);
    $title = (string)($w['title'] ?? '') !== '' ? (string)$w['title'] : $mLabel . ($type === 'kpi' ? '' : ' · 按' . $dLabel);
    $filters = (array)($w['filters'] ?? []);

    if ($type === 'kpi') {
        $cur = report_metric_total($source, $metric, $filters, $days);
        $prev = report_metric_total($source, $metric, $filters, $days, $days);
        $blk = ['type' => 'kpi', 'label' => $title . "（近{$days}天）", 'value' => $money ? '¥' . number_format($cur, 2) : (int)round($cur)];
        $d = report_pct_delta($cur, $prev);
        if ($d !== null) $blk['delta'] = $d;
        return $blk;
    }

    $res = report_aggregate(report_fetch_rows($source, $days), $source, $metric, (string)$w['dimension'], $filters, $type === 'trend' ? 400 : (int)$w['limit']);
    if ($type === 'trend') {
        $byDay = [];
        foreach ($res['rows'] as $r) $byDay[(string)$r['label']] = (float)$r['value'];
        $data = [];
        for ($i = $days - 1; $i >= 0; $i--) {
            $day = date('Y-m-d', time() - $i * 86400);
            $data[] = ['label' => substr($day, 5), 'value' => $byDay[$day] ?? 0];
        }
        return ['type' => 'chart', 'title' => $title, 'kind' => 'columns', 'data' => $data];
    }
    if ($type === 'table') {
        $total = (float)$res['total'] ?: 1.0;
        $rows = [];
        foreach ($res['rows'] as $r) {
            $v = (float)$r['value'];
            $rows[] = [(string)$r['label'], $money ? '¥' . number_format($v, 2) : (string)(int)round($v), round($v / $total * 100, 1) . '%'];
        }
        return ['type' => 'table', 'title' => $title, 'columns' => [$dLabel, $mLabel, '占比'], 'rows' => $rows];
    }
    $data = array_map(static fn(array $r): array => ['label' => (string)$r['label'], 'value' => (float)$r['value']], $res['rows']);
    return ['type' => 'chart', 'title' => $title, 'kind' => 'bars', 'data' => $data];
}

/** 报表 → ProDeck state（{title, updated, blocks}） */
function report_board_state(array $report): array {
    $days = max(1, min(365, (int)($report['days'] ?? ($report['spec']['days'] ?? 30))));
    $blocks = [];
    foreach (report_widgets_of($report) as $w) $blocks[] = report_widget_block($w, $days);
    if (!empty($report['desc'])) array_unshift($blocks, ['type' => 'text', 'md' => (string)$report['desc']]);
    return ['title' => (string)($report['name'] ?? '自定义报表'), 'updated' => date('Y-m-d'), 'blocks' => $blocks];
}

/** ProDeck slug：inflow-rpt-<id>（满足 rh_slug_ok） */
function report_prodeck_slug(array $report): string {
    if (!empty($report['prodeck_slug'])) return (string)$report['prodeck_slug'];
    $id = strtolower(preg_replace('/[^a-z0-9-]/i', '-', (string)($report['id'] ?? '')) ?? '');
    $id = preg_replace('/^rpt-/', '', trim($id, '-')) ?? $id;
    return substr('inflow-rpt-' . $id, 0, 78);
}

/**
 * 发布报表到 ProDeck（动态项目，不可变版本 + 批注 + 分享，/r/<slug> 访问）。
 * 同一报表重复发布 = 同一项目递增版本。
 */
function report_publish_prodeck(string $id, string $operator = 'admin', string $visibility = 'members'): array {
    $report = report_find($id);
    if (!$report) return ['ok' => false, 'error' => '报表不存在'];
    require_once __DIR__ . '/InFlowProDeckBridge.php';
    $slug = report_prodeck_slug($report);
    $ens = inflow_prodeck_ensure_deck($slug, 'inFlow 报表 · ' . (string)$report['name'], '由 inFlow 自定义报表一键发布的 ProDeck 驾驶舱，支持历史版本、批注与分享。', 'inflow,report,custom', $operator, $visibility);
    if (empty($ens['ok'])) return $ens;
    $state = report_board_state($report);
    $saved = rh_save_state($slug, $state, 'inFlow 自定义报表同步：' . date('Y-m-d H:i'), $operator);
    if (empty($saved['ok'])) return $saved;
    if (empty($report['prodeck_slug'])) {
        $list = report_saved();
        foreach ($list as &$x) if (($x['id'] ?? '') === $id) { $x['prodeck_slug'] = $slug; $x['published_at'] = date('Y-m-d H:i:s'); }
        unset($x);
        json_write(report_saved_file(), $list);
    }
    return ['ok' => true, 'slug' => $slug, 'url' => '/r/' . $slug, 'version' => (int)($saved['version'] ?? 1), 'blocks_count' => count($state['blocks'])];
}
