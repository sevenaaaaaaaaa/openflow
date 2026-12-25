<?php
/**
 * CDP 行为追踪 API
 */
require_once __DIR__ . '/../admin/config.php';
require_once __DIR__ . '/../lib/CdpSystem.php';
require_once __DIR__ . '/../lib/EventIdentity.php';
require_once __DIR__ . '/../lib/TrafficFilter.php';

header('Content-Type: application/json; charset=utf-8');
cors_headers();
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }

$action = $_GET['action'] ?? $_POST['action'] ?? '';

switch ($action) {
    case 'track':
        $event = $_POST['event'] ?? '';
        $data = json_decode($_POST['data'] ?? '{}', true) ?: [];
        $visitorId = $_POST['visitor_id'] ?? '';
        $eventId = event_identity($data + $_POST);

        if (empty($event)) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => '缺少事件名']);
            exit;
        }

        // 流量分流护栏：爬虫/无头采集（如 meta-webindexer）严禁写入 events 与 cdp_profiles
        $__traffic = traffic_classify((string)($data['ua'] ?? ''));
        if ($__traffic['channel'] !== 'human') {
            if ($event === 'page_view' && class_exists('Database')) {
                try {
                    Database::insert('events_bot', [
                        'event' => 'page_view', 'label' => '', 'variant' => '',
                        'page' => mb_substr((string)($data['url_path'] ?? ($data['page'] ?? '/')), 0, 200),
                        'uid' => mb_substr((string)$visitorId, 0, 64),
                        'member_id' => '', 'member_email' => '', 'props' => '{}',
                        'ip' => (string)($_SERVER['REMOTE_ADDR'] ?? ''),
                        'message_id' => $eventId, 'created_at' => date('Y-m-d H:i:s'),
                        'channel' => $__traffic['channel'],
                        'ua' => mb_substr((string)$__traffic['ua'], 0, 250),
                    ]);
                } catch (\Throwable $e) {}
            }
            echo json_encode(['ok' => true, 'filtered' => $__traffic['channel']]);
            break;
        }

        CdpSystem::track($event, $data + ['_event_id'=>$eventId], $visitorId);

        // 触发营销自动化（行为事件 → MA 流程）
        $triggerEvents = ['page_view', 'article_view', 'element_click', 'download', 'purchase', 'course_complete', 'course_start', 'course_enroll', 'lesson_complete', 'role_selected', 'tool_use', 'user_register', 'user_login', 'form_submit'];
        if (in_array($event, $triggerEvents, true)) {
            try {
                require_once __DIR__ . '/../lib/FlowSystem.php';
                flow_handle($event, [
                    'uid' => $visitorId,
                    'member_id' => $data['member_id'] ?? ($_SESSION['member_id'] ?? ''),
                    'email' => $data['email'] ?? ($_SESSION['member_email'] ?? ''),
                    'label' => $data['label'] ?? $event,
                    'page' => $data['url_path'] ?? '',
                    'props' => $data,
                    'event_id' => $eventId,
                ]);
            } catch (Exception $e) {}
        }

        echo json_encode(['ok' => true]);
        break;

    case 'track_batch':
        $events = json_decode($_POST['events'] ?? '[]', true) ?: [];
        $firstUa = '';
        foreach ($events as $ev) {
            if (is_array($ev) && !empty($ev['properties']['ua'])) { $firstUa = (string)$ev['properties']['ua']; break; }
            if (is_array($ev) && !empty($ev['data']['ua'])) { $firstUa = (string)$ev['data']['ua']; break; }
        }
        $__traffic = traffic_classify($firstUa);
        if ($__traffic['channel'] !== 'human') {
            echo json_encode(['ok' => true, 'count' => 0, 'filtered' => $__traffic['channel']]);
            break;
        }
        $count = CdpSystem::trackBatch($events);
        echo json_encode(['ok' => true, 'count' => $count]);
        break;

    case 'profile':
        $visitorId = $_GET['visitor_id'] ?? '';
        $profile = $visitorId ? CdpSystem::getProfile($visitorId) : null;
        if ($profile) {
            echo json_encode(['ok' => true, 'profile' => $profile], JSON_UNESCAPED_UNICODE);
        } else {
            http_response_code(404);
            echo json_encode(['ok' => false, 'error' => '用户不存在']);
        }
        break;

    case 'stats':
        $days = (int)($_GET['days'] ?? 7);
        $stats = CdpSystem::getEventStats($days);
        $topEvents = CdpSystem::getTopEvents();
        echo json_encode([
            'ok' => true,
            'stats' => $stats,
            'top_events' => $topEvents,
        ], JSON_UNESCAPED_UNICODE);
        break;

    case 'funnel':
        require_once __DIR__ . '/../lib/FunnelDefinition.php';
        $steps = json_decode($_GET['steps'] ?? '[]', true) ?: funnel_steps();
        $days = (int)($_GET['days'] ?? 30);
        $funnel = CdpSystem::getFunnel($steps, $days);
        echo json_encode(['ok' => true, 'funnel' => $funnel], JSON_UNESCAPED_UNICODE);
        break;

    case 'live_audience': {
        // 实时人群看板：在线/今日新增/近7日活跃 + 各分群实时人数
        $profiles = CdpSystem::allProfiles();
        $now = time();
        $online = 0; $newToday = 0; $active7 = 0;
        $counts = [];
        foreach ($profiles as $p) {
            $seen = strtotime((string)($p['last_seen'] ?? '2000-01-01'));
            if ($seen > $now - 300) $online++;
            if (substr((string)($p['created_at'] ?? ''), 0, 10) === date('Y-m-d')) $newToday++;
            if ($seen > $now - 7 * 86400) $active7++;
            foreach (array_keys((array)($p['segment_memberships'] ?? [])) as $sid) $counts[$sid] = ($counts[$sid] ?? 0) + 1;
        }
        $list = [];
        foreach (CdpSystem::allSegments() as $s) {
            $id = (string)($s['id'] ?? '');
            $list[] = ['id' => $id, 'name' => (string)($s['name'] ?? ''), 'count' => (int)($counts[$id] ?? 0)];
        }
        usort($list, fn($a, $b) => $b['count'] <=> $a['count']);
        echo json_encode(['ok' => true, 'online' => $online, 'new_today' => $newToday, 'active_7d' => $active7,
            'total' => count($profiles), 'segments' => $list, 'ts' => date('H:i:s')], JSON_UNESCAPED_UNICODE);
        break;
    }

    default:
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => '未知操作']);
}
