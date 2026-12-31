<?php
declare(strict_types=1);
/**
 * ProDeck 驾驶舱 block 的后台同构渲染器（服务端 HTML）。
 *
 * inFlow Glance 与自定义报表都以 ProDeck dynamic state（{title, updated, blocks}）为唯一数据形态：
 * 后台看到的 = 发布到 ProDeck（/r/<slug>）后看到的。block schema 见 lib/ProDeck.php rh_validate_state()，
 * 视觉语言对齐 p.php / assets/prodeck-app.js（KPI 网格 · 卡片 · 条形/柱状图 · 表格 · 清单 · 看板），
 * 颜色走后台主题变量，明暗主题自适应。
 */

if (!function_exists('pdx_esc')) {

function pdx_esc(mixed $v): string {
    return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
}

function pdx_num(mixed $v): string {
    if (is_int($v)) return number_format($v);
    if (is_float($v)) return fmod($v, 1.0) === 0.0 ? number_format($v) : number_format($v, 2);
    return pdx_esc($v);
}

/** 极简安全 Markdown（标题 / 列表 / 引用 / 粗体 / 行内代码），先转义再替换 */
function pdx_md(string $md): string {
    $out = [];
    $inList = false;
    foreach (preg_split('/\r?\n/', $md) ?: [] as $line) {
        $t = rtrim($line);
        $inline = static function (string $s): string {
            $s = pdx_esc($s);
            $s = preg_replace('/\*\*(.+?)\*\*/u', '<b>$1</b>', $s) ?? $s;
            return preg_replace('/`([^`]+)`/u', '<code>$1</code>', $s) ?? $s;
        };
        if (preg_match('/^\s*[-*]\s+(.*)$/u', $t, $m)) {
            if (!$inList) { $out[] = '<ul>'; $inList = true; }
            $out[] = '<li>' . $inline($m[1]) . '</li>';
            continue;
        }
        if ($inList) { $out[] = '</ul>'; $inList = false; }
        if ($t === '') continue;
        if (preg_match('/^(#{1,4})\s+(.*)$/u', $t, $m)) {
            $lv = min(4, strlen($m[1]) + 1);
            $out[] = "<h{$lv}>" . $inline($m[2]) . "</h{$lv}>";
        } elseif (str_starts_with($t, '>')) {
            $out[] = '<blockquote>' . $inline(ltrim(substr($t, 1))) . '</blockquote>';
        } else {
            $out[] = '<p>' . $inline($t) . '</p>';
        }
    }
    if ($inList) $out[] = '</ul>';
    return implode('', $out);
}

/** 样式（每页只输出一次） */
function pdx_styles(): string {
    static $done = false;
    if ($done) return '';
    $done = true;
    return <<<'CSS'
<style>
.pdx{--pdx-up:#16a34a;--pdx-down:#dc2626}
.pdx-kpi-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(170px,1fr));gap:12px;margin-bottom:14px}
.pdx-card{background:var(--surface);border:1px solid var(--border);border-radius:12px;padding:16px;margin-bottom:14px;min-width:0}
.pdx-kpi-label{font-size:12.5px;color:var(--muted)}
.pdx-kpi-val{font-size:26px;font-weight:800;margin-top:4px;font-variant-numeric:tabular-nums;letter-spacing:-.01em}
.pdx-kpi-delta{font-size:12.5px;margin-top:4px;font-variant-numeric:tabular-nums}
.pdx-kpi-delta.up{color:var(--pdx-up)}.pdx-kpi-delta.down{color:var(--pdx-down)}.pdx-kpi-delta.flat{color:var(--muted)}
.pdx-blk-title{font-weight:650;font-size:14.5px;margin-bottom:10px;display:flex;align-items:center;justify-content:space-between;gap:8px}
.pdx-bar-row{display:grid;grid-template-columns:minmax(80px,140px) 1fr 80px;gap:10px;align-items:center;margin-bottom:8px;font-size:13px}
.pdx-bar-label{overflow:hidden;text-overflow:ellipsis;white-space:nowrap;color:var(--muted)}
.pdx-bar-track{height:10px;border-radius:999px;background:var(--hover,#f1f5f9);overflow:hidden}
.pdx-bar-fill{height:100%;background:var(--accent);border-radius:999px}
.pdx-bar-val{text-align:right;font-variant-numeric:tabular-nums}
.pdx-cols{display:flex;align-items:flex-end;gap:4px;height:140px;padding-top:14px}
.pdx-col{flex:1;min-width:0;display:flex;flex-direction:column;align-items:center;justify-content:flex-end;gap:3px;height:100%}
.pdx-col i{display:block;width:100%;max-width:28px;background:var(--accent);border-radius:4px 4px 2px 2px;min-height:2px;opacity:.85}
.pdx-col:hover i{opacity:1}
.pdx-col b{font-size:10px;font-weight:500;color:var(--muted);font-variant-numeric:tabular-nums}
.pdx-col span{font-size:9.5px;color:var(--faint,var(--muted));white-space:nowrap}
.pdx-table{width:100%;border-collapse:collapse;font-size:13.5px}
.pdx-table th,.pdx-table td{padding:8px 10px;border-bottom:1px solid var(--border);text-align:left}
.pdx-table th{color:var(--muted);font-weight:600}
.pdx-text h2,.pdx-text h3,.pdx-text h4,.pdx-text h5{margin:10px 0 6px;font-size:14.5px}
.pdx-text p,.pdx-text li,.pdx-text blockquote{font-size:13.5px;line-height:1.7;margin:4px 0}
.pdx-text ul{margin:4px 0;padding-left:20px}
.pdx-text blockquote{color:var(--muted);border-left:3px solid var(--border);padding-left:10px;margin-left:0}
.pdx-chk{display:flex;gap:8px;align-items:flex-start;font-size:13.5px;padding:7px 9px;border:1px solid var(--border);border-radius:8px;margin-bottom:6px}
.pdx-chk.done span{text-decoration:line-through;color:var(--muted)}
.pdx-board{display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:12px}
.pdx-bcol{background:var(--surface-2,var(--hover));border:1px solid var(--border);border-radius:10px;padding:10px;display:flex;flex-direction:column;gap:8px}
.pdx-bcol-h{font-size:13px;font-weight:700;color:var(--muted);display:flex;justify-content:space-between}
.pdx-bcard{background:var(--surface);border:1px solid var(--border);border-radius:8px;padding:9px;font-size:13px}
.pdx-empty{color:var(--muted);font-size:13px;padding:10px 0}
.pdx-grid2{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:0 14px}
@media(max-width:900px){.pdx-grid2{grid-template-columns:1fr}}
</style>
CSS;
}

/** 单个非 KPI block → HTML */
function pdx_block_html(array $b): string {
    $type = (string)($b['type'] ?? '');
    $title = (string)($b['title'] ?? '');
    $head = $title !== '' ? '<div class="pdx-blk-title"><span>' . pdx_esc($title) . '</span></div>' : '';
    switch ($type) {
        case 'text':
            return '<div class="pdx-card pdx-text">' . $head . pdx_md((string)($b['md'] ?? '')) . '</div>';
        case 'table':
            $cols = (array)($b['columns'] ?? []);
            $rows = (array)($b['rows'] ?? []);
            $h = '<thead><tr>' . implode('', array_map(static fn($c) => '<th>' . pdx_esc($c) . '</th>', $cols)) . '</tr></thead><tbody>';
            foreach ($rows as $r) {
                $h .= '<tr>' . implode('', array_map(static fn($c) => '<td>' . pdx_num($c) . '</td>', (array)$r)) . '</tr>';
            }
            if (!$rows) $h .= '<tr><td colspan="' . max(1, count($cols)) . '" class="pdx-empty">暂无数据</td></tr>';
            return '<div class="pdx-card">' . $head . '<div style="overflow-x:auto"><table class="pdx-table">' . $h . '</tbody></table></div></div>';
        case 'chart':
            $data = array_values(array_filter((array)($b['data'] ?? []), 'is_array'));
            $max = 1.0;
            foreach ($data as $d) $max = max($max, (float)($d['value'] ?? 0));
            if (!$data) return '<div class="pdx-card">' . $head . '<div class="pdx-empty">暂无数据</div></div>';
            if (($b['kind'] ?? 'bars') === 'columns') {
                $n = count($data);
                $h = '<div class="pdx-cols">';
                foreach ($data as $i => $d) {
                    $v = (float)($d['value'] ?? 0);
                    $showLbl = $n <= 16 || $i % (int)ceil($n / 12) === 0 || $i === $n - 1;
                    $h .= '<div class="pdx-col" title="' . pdx_esc($d['label'] ?? '') . '：' . pdx_num($d['value'] ?? 0) . '">'
                        . ($n <= 16 ? '<b>' . pdx_num($d['value'] ?? 0) . '</b>' : '')
                        . '<i style="height:' . max(2, (int)round($v / $max * 100)) . '%"></i>'
                        . '<span>' . ($showLbl ? pdx_esc($d['label'] ?? '') : '&nbsp;') . '</span></div>';
                }
                return '<div class="pdx-card">' . $head . $h . '</div></div>';
            }
            $h = '';
            foreach ($data as $d) {
                $v = (float)($d['value'] ?? 0);
                $h .= '<div class="pdx-bar-row"><span class="pdx-bar-label" title="' . pdx_esc($d['label'] ?? '') . '">' . pdx_esc($d['label'] ?? '') . '</span>'
                    . '<div class="pdx-bar-track"><div class="pdx-bar-fill" style="width:' . max(2, (int)round($v / $max * 100)) . '%"></div></div>'
                    . '<span class="pdx-bar-val">' . pdx_num($d['value'] ?? 0) . '</span></div>';
            }
            return '<div class="pdx-card">' . $head . $h . '</div>';
        case 'checklist':
            $items = (array)($b['items'] ?? []);
            $done = count(array_filter($items, static fn($i) => is_array($i) && !empty($i['done'])));
            $h = '<div class="pdx-blk-title"><span>' . pdx_esc($title ?: '待办') . '</span><span class="text-sm text-muted">' . $done . '/' . count($items) . '</span></div>';
            foreach ($items as $it) {
                if (!is_array($it)) continue;
                $h .= '<div class="pdx-chk' . (!empty($it['done']) ? ' done' : '') . '"><span>' . (!empty($it['done']) ? '☑' : '☐') . '</span><span>' . pdx_esc($it['text'] ?? '') . '</span></div>';
            }
            return '<div class="pdx-card">' . $h . '</div>';
        case 'board':
            $h = '<div class="pdx-board">';
            foreach ((array)($b['columns'] ?? []) as $col) {
                $cards = array_filter((array)($b['cards'] ?? []), static fn($c) => is_array($c) && ($c['column'] ?? '') === $col);
                $h .= '<div class="pdx-bcol"><div class="pdx-bcol-h">' . pdx_esc($col) . '<span>' . count($cards) . '</span></div>';
                foreach ($cards as $c) $h .= '<div class="pdx-bcard">' . pdx_esc($c['title'] ?? '') . '</div>';
                if (!$cards) $h .= '<div class="pdx-empty">暂无</div>';
                $h .= '</div>';
            }
            return '<div class="pdx-card">' . $head . $h . '</div></div>';
    }
    return '';
}

/**
 * blocks → HTML。相邻 KPI 自动并成一行网格（与 ProDeck flushKpis 一致）。
 * $opts['pair']=true 时，相邻的两个图表/表格并排两列（驾驶舱布局，窄屏自动单列）。
 */
function pdx_render_blocks(array $blocks, array $opts = []): string {
    $pair = !empty($opts['pair']);
    // 先分段：连续 KPI → 一个网格段；其余块按「独占一行」或「两两并排」成段
    $segments = [];
    $kpis = [];
    $pairBuf = [];
    foreach ($blocks as $b) {
        if (!is_array($b)) continue;
        $isKpi = ($b['type'] ?? '') === 'kpi';
        if (!$isKpi && $kpis) { $segments[] = '<div class="pdx-kpi-grid">' . implode('', $kpis) . '</div>'; $kpis = []; }
        if ($isKpi) {
            if ($pairBuf) { $segments[] = implode('', $pairBuf); $pairBuf = []; }
            $kpis[] = pdx_kpi_html($b);
            continue;
        }
        $one = pdx_block_html($b);
        $wide = in_array($b['type'] ?? '', ['text', 'board'], true) || (($b['kind'] ?? '') === 'columns') || !empty($b['wide']);
        if (!$pair || $wide) {
            if ($pairBuf) { $segments[] = implode('', $pairBuf); $pairBuf = []; }
            $segments[] = $one;
            continue;
        }
        $pairBuf[] = $one;
        if (count($pairBuf) === 2) { $segments[] = '<div class="pdx-grid2">' . implode('', $pairBuf) . '</div>'; $pairBuf = []; }
    }
    if ($kpis) $segments[] = '<div class="pdx-kpi-grid">' . implode('', $kpis) . '</div>';
    if ($pairBuf) $segments[] = implode('', $pairBuf);
    return pdx_styles() . '<div class="pdx">' . implode('', $segments) . '</div>';
}

/** KPI 卡（delta 为上期环比 %，无 delta 时可带 hint 说明） */
function pdx_kpi_html(array $b): string {
    $delta = '';
    if (isset($b['delta']) && is_numeric($b['delta'])) {
        $d = (float)$b['delta'];
        $cls = $d > 0 ? 'up' : ($d < 0 ? 'down' : 'flat');
        $delta = '<div class="pdx-kpi-delta ' . $cls . '">' . ($d > 0 ? '▲ +' : ($d < 0 ? '▼ ' : '')) . rtrim(rtrim(number_format($d, 1), '0'), '.') . '% <span style="color:var(--muted)">环比</span></div>';
    } elseif (!empty($b['hint'])) {
        $delta = '<div class="pdx-kpi-delta flat">' . pdx_esc($b['hint']) . '</div>';
    }
    return '<div class="pdx-card pdx-kpi"><div class="pdx-kpi-label">' . pdx_esc($b['label'] ?? '') . '</div><div class="pdx-kpi-val">' . pdx_num($b['value'] ?? '') . '</div>' . $delta . '</div>';
}

}
