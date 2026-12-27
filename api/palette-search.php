<?php
declare(strict_types=1);
/**
 * V2 · ⌘K 全局实时业务对象搜索（/api/palette-search）
 *
 * 打破「纯文字菜单导航」：在 ⌘K 输入任意关键词，实时检索文章、魔块落地页、
 * 全品类 Offer、增长战役、MFlow 内容任务、CRM 线索与 Studio Canvas Flow，
 * 选中直接右侧抽屉原位打开！
 */
require_once dirname(__DIR__) . '/admin/config.php';
require_once dirname(__DIR__) . '/lib/CanvasSystem.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

if (!is_logged_in()) {
    http_response_code(401);
    echo json_encode(['ok' => false, 'error' => '请先登录'], JSON_UNESCAPED_UNICODE);
    exit;
}

$q = trim((string)($_GET['q'] ?? ''));
$ql = mb_strtolower($q, 'UTF-8');
$limit = max(4, min(30, (int)($_GET['limit'] ?? 16)));
$match = static function (string $haystack) use ($ql): bool {
    if ($ql === '') return true;
    return mb_stripos($haystack, $ql, 0, 'UTF-8') !== false;
};

$items = [];

// 1. Studio Canvas Flows
try {
    foreach (array_slice((array)canvas_get(), 0, 20) as $f) {
        if (!is_array($f) || empty($f['id'])) continue;
        $label = (string)($f['name'] ?? $f['id']);
        if (!$match($label . ' ' . (string)($f['intent'] ?? ''))) continue;
        $items[] = [
            'section'     => '🔄 Flow 画布',
            'icon'        => '🔄',
            'label'       => $label,
            'sub'         => count((array)($f['nodes'] ?? [])) . ' 节点 · ' . (!empty($f['enabled']) ? '运行中' : '已停'),
            'url'         => '/flow-workspace?id=' . urlencode((string)$f['id']),
            'drawer_kind' => 'flow',
            'drawer_id'   => (string)$f['id'],
        ];
    }
} catch (\Throwable $e) {}

// 2. 魔块 WebsFlow 落地页
try {
    if (is_file(dirname(__DIR__) . '/lib/WebsFlowStudio.php')) {
        require_once dirname(__DIR__) . '/lib/WebsFlowStudio.php';
        foreach (wf_list_pages(40) as $p) {
            $label = (string)($p['title'] ?? $p['slug'] ?? '');
            $slug = (string)($p['slug'] ?? '');
            if ($slug === '' || !$match($label . ' ' . $slug)) continue;
            $items[] = [
                'section'     => '🧱 魔块落地页',
                'icon'        => '🧱',
                'label'       => $label,
                'sub'         => '/' . $slug . ' · ' . (string)($p['status'] ?? 'draft'),
                'url'         => '/landing-pages?view=studio&slug=' . urlencode($slug),
                'drawer_kind' => 'landing_page',
                'drawer_id'   => $slug,
            ];
        }
    }
} catch (\Throwable $e) {}

// 3. 全品类 Offer
try {
    require_once dirname(__DIR__) . '/lib/OfferCampaignBackbone.php';
    foreach (of_offer_list([], 30) as $o) {
        $label = (string)($o['title'] ?? $o['slug'] ?? '');
        $slug = (string)($o['slug'] ?? '');
        if ($slug === '' || !$match($label . ' ' . $slug . ' ' . (string)($o['category'] ?? ''))) continue;
        $items[] = [
            'section'     => '💰 全品类 Offer',
            'icon'        => '💰',
            'label'       => $label,
            'sub'         => '¥' . number_format((float)($o['price'] ?? 0), 2) . ' · ' . $slug,
            'url'         => '/command?tab=campaigns',
            'drawer_kind' => 'offer',
            'drawer_id'   => $slug,
        ];
    }
} catch (\Throwable $e) {}

// 4. 统一增长战役（Offer + MFlow + 落地页 + 分群）
try {
    foreach (of_campaign_list([], 30) as $c) {
        if (!is_array($c) || empty($c['id'])) continue;
        $label = (string)($c['title'] ?? $c['slug'] ?? $c['id']);
        $slug = (string)($c['slug'] ?? $c['id']);
        if (!$match($label . ' ' . $slug . ' ' . (string)($c['utm_campaign'] ?? ''))) continue;
        $target = (float)($c['target_revenue'] ?? 0);
        $items[] = [
            'section'     => '🚀 增长战役',
            'icon'        => '🚀',
            'label'       => $label,
            'sub'         => (string)($c['status'] ?? 'active') . ($target > 0 ? (' · 目标 ¥' . number_format($target, 0)) : '') . ' · ' . $slug,
            'url'         => '/command?tab=campaigns',
            'drawer_kind' => 'campaign',
            'drawer_id'   => (string)$c['id'],
        ];
    }
} catch (\Throwable $e) {}

// 5. MFlow 内容生产任务
try {
    if (is_file(dirname(__DIR__) . '/lib/MFlowFactory.php')) {
        require_once dirname(__DIR__) . '/lib/MFlowFactory.php';
        foreach (mflow_task_list(['project_id' => '*'], 40) as $t) {
            if (!is_array($t) || empty($t['id'])) continue;
            $label = (string)($t['title'] ?? $t['id']);
            if (!$match($label . ' ' . (string)($t['excerpt'] ?? '') . ' ' . (string)($t['id'] ?? ''))) continue;
            $stage = (string)($t['stage'] ?? 'queued');
            $items[] = [
                'section'     => '📋 MFlow 内容任务',
                'icon'        => '📋',
                'label'       => $label,
                'sub'         => (string)(MFLOW_STAGE_LABELS[$stage] ?? $stage) . ' · ' . (string)($t['priority'] ?? 'normal'),
                'url'         => '/content-hub?tab=mflow',
                'drawer_kind' => 'mflow_card',
                'drawer_id'   => (string)$t['id'],
            ];
        }
    }
} catch (\Throwable $e) {}

// 6. 文章
try {
    foreach (array_slice(get_articles(), 0, 40) as $a) {
        $title = (string)($a['title'] ?? '');
        $aid = (string)($a['id'] ?? '');
        if ($title === '' || !$match($title . ' ' . (string)($a['slug'] ?? ''))) continue;
        $items[] = [
            'section' => '✍️ 文章内容',
            'icon'    => '✍️',
            'label'   => $title,
            'sub'     => (string)($a['status'] ?? 'draft'),
            'url'     => '/article-edit?id=' . urlencode($aid),
        ];
    }
} catch (\Throwable $e) {}

// 7. CRM 线索 / 客户 360°
try {
    foreach (array_slice(get_leads(), 0, 30) as $l) {
        $name = (string)($l['姓名'] ?? ($l['name'] ?? ''));
        $contact = (string)($l['联系方式'] ?? ($l['email'] ?? ''));
        if (($name === '' && $contact === '') || !$match($name . ' ' . $contact)) continue;
        $items[] = [
            'section'     => '👤 客户 360°',
            'icon'        => '👤',
            'label'       => $name !== '' ? $name : $contact,
            'sub'         => $contact,
            'url'         => '/person?id=' . urlencode($contact !== '' ? $contact : $name),
            'drawer_kind' => 'person',
            'drawer_id'   => $contact !== '' ? $contact : $name,
        ];
    }
} catch (\Throwable $e) {}

echo json_encode([
    'ok'    => true,
    'q'     => $q,
    'items' => array_slice($items, 0, $limit),
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
