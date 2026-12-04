<?php
declare(strict_types=1);
/**
 * 托管项目 REST API：/api/hosted
 *
 * 鉴权：后台登录会话（含 CSRF）或 X-API-Key（与 OpenFlow 环境变量 API_KEY 一致）
 *   GET  /api/hosted                      → 列表
 *   GET  /api/hosted?slug=...             → 详情（dynamic 同时返回 state）
 *   POST /api/hosted?action=create        → {slug, name, kind?, visibility?, description?, tags?}
 *   POST /api/hosted?action=upload        → multipart: slug + zip 或 files[]
 *   POST /api/hosted?action=state         → {slug, state, note?}
 *   POST /api/hosted?action=delete        → {slug}
 */
require_once __DIR__ . '/../admin/config.php';
require_once __DIR__ . '/../lib/ReportHub.php';

header('Content-Type: application/json; charset=utf-8');

$apiKeyEnv = (string)(getenv('API_KEY') ?: '');
$hdrKey = (string)($_SERVER['HTTP_X_API_KEY'] ?? '');
$byApiKey = ($apiKeyEnv !== '' && $hdrKey !== '' && hash_equals($apiKeyEnv, $hdrKey));

if (!$byApiKey) {
    if (empty($_SESSION['admin_login'])) {
        http_response_code(401);
        echo json_encode(['ok' => false, 'error' => '需要登录或有效的 X-API-Key'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    if (!has_perm('settings')) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'error' => '权限不足'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
        csrf_verify();
    }
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$actor = $byApiKey ? 'api' : (string)($_SESSION['admin_user'] ?? 'admin');

if ($method === 'GET') {
    $slug = strtolower(trim((string)($_GET['slug'] ?? '')));
    if ($slug !== '') {
        $p = rh_project($slug);
        if (!$p) {
            http_response_code(404);
            echo json_encode(['ok' => false, 'error' => '项目不存在'], JSON_UNESCAPED_UNICODE);
            exit;
        }
        $p['active_version'] = rh_active_version((int)$p['id']);
        $p['versions'] = rh_versions((int)$p['id']);
        if (($p['kind'] ?? 'static') === 'dynamic') {
            $p['state'] = rh_get_state($slug);
        }
        echo json_encode(['ok' => true, 'project' => $p], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $items = rh_projects();
    foreach ($items as &$it) {
        $it['active_version'] = rh_active_version((int)$it['id']);
    }
    echo json_encode(['ok' => true, 'count' => count($items), 'items' => $items], JSON_UNESCAPED_UNICODE);
    exit;
}

$rawBody = (string)file_get_contents('php://input');
$jsonBody = json_decode($rawBody, true);
$input = is_array($jsonBody) ? $jsonBody : $_POST;
$action = (string)($_GET['action'] ?? ($input['action'] ?? ''));

switch ($action) {
    case 'create': {
        $r = rh_create_project(
            (string)($input['slug'] ?? ''),
            (string)($input['name'] ?? ''),
            (string)($input['description'] ?? ($input['note'] ?? '')),
            (string)($input['visibility'] ?? 'members'),
            $actor,
            (string)($input['kind'] ?? 'static'),
            is_array($input['tags'] ?? null) ? implode(',', $input['tags']) : (string)($input['tags'] ?? '')
        );
        if (!$r['ok']) http_response_code((int)($r['status'] ?? 400));
        echo json_encode($r, JSON_UNESCAPED_UNICODE);
        break;
    }
    case 'upload': {
        $slug = strtolower(trim((string)($_POST['slug'] ?? ($_GET['slug'] ?? ''))));
        $note = trim((string)($_POST['note'] ?? 'API 上传'));
        if (!empty($_FILES['zip']['tmp_name']) && is_uploaded_file($_FILES['zip']['tmp_name'])) {
            $r = rh_publish_zip($slug, (string)$_FILES['zip']['tmp_name'], $note, $actor);
        } elseif (!empty($_FILES['files']['name'])) {
            $names = (array)$_FILES['files']['name'];
            $tmps = (array)$_FILES['files']['tmp_name'];
            $errs = (array)$_FILES['files']['error'];
            $batch = [];
            foreach ($names as $i => $fname) {
                if (($errs[$i] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK && is_uploaded_file((string)$tmps[$i])) {
                    $batch[] = ['name' => (string)$fname, 'tmp_name' => (string)$tmps[$i]];
                }
            }
            $r = rh_publish_static_files($slug, $batch, $note, $actor);
        } else {
            $r = ['ok' => false, 'status' => 400, 'error' => '请上传 zip 或 files[]'];
        }
        if (!$r['ok']) http_response_code((int)($r['status'] ?? 400));
        echo json_encode($r, JSON_UNESCAPED_UNICODE);
        break;
    }
    case 'state': {
        $slug = strtolower(trim((string)($input['slug'] ?? ($_GET['slug'] ?? ''))));
        $state = $input['state'] ?? null;
        $note = trim((string)($input['note'] ?? 'API 更新状态'));
        $r = rh_save_state($slug, $state, $note, $actor);
        if (!$r['ok']) http_response_code((int)($r['status'] ?? 400));
        echo json_encode($r, JSON_UNESCAPED_UNICODE);
        break;
    }
    case 'delete': {
        $slug = strtolower(trim((string)($input['slug'] ?? ($_GET['slug'] ?? ''))));
        $ok = rh_delete_project($slug);
        if (!$ok) http_response_code(404);
        echo json_encode(['ok' => $ok, 'slug' => $slug], JSON_UNESCAPED_UNICODE);
        break;
    }
    default:
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => '未知 action（支持 create/upload/state/delete）'], JSON_UNESCAPED_UNICODE);
}
