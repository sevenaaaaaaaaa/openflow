<?php
declare(strict_types=1);
/**
 * ProDeck 前台协作与交互 API：/api/prodeck
 *
 * 供 /p/{slug}（及 /r/{slug}）项目页直接调用，支撑：
 *  - GET  action=sync              拉取最新版本、评论、表单提交、动态状态（准实时同步）
 *  - POST action=comment           发表评论/批注（commenter+）
 *  - POST action=comment_resolve   解决/重开评论（commenter+）
 *  - POST action=checklist_toggle  勾选/取消动态待办项（commenter+）
 *  - POST action=board_move        看板卡片状态流转（editor+）
 *  - POST action=board_add         看板新增卡片（editor+）
 *  - POST action=form_submit       交互表单提交（所有有访问权限者）
 *  - POST action=state_save        前台编辑模式保存状态（editor+，带乐观锁 expected_version）
 *  - POST action=collab_add        添加/更新协作者角色（owner）
 *  - POST action=collab_rm         移除协作者（owner）
 */
require_once __DIR__ . '/../admin/config.php';
require_once __DIR__ . '/../lib/ProDeck.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, no-store');
header('X-Robots-Tag: noindex, nofollow, noarchive, nosnippet, noimageindex, noai, noimageai');
header('CDN-Cache-Control: no-store');
header('Cloudflare-CDN-Cache-Control: no-store');
if (pd_is_crawler_ua((string)($_SERVER['HTTP_USER_AGENT'] ?? ''))) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => '禁止爬虫访问'], JSON_UNESCAPED_UNICODE);
    exit;
}

$rawBody = (string)file_get_contents('php://input');
$jsonBody = json_decode($rawBody, true);
$input = is_array($jsonBody) ? $jsonBody : $_POST;

$action = (string)($_GET['action'] ?? ($input['action'] ?? 'sync'));
$slug = strtolower(trim((string)($_GET['slug'] ?? ($input['slug'] ?? ''))));
$token = (string)($_GET['t'] ?? ($input['t'] ?? ''));

$requireManageCsrf = static function (): void {
    if (!pd_can_manage()) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'error' => '需要 ProDeck 编辑管理权限'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $tok = (string)($_POST['_csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    if ($tok === '' || empty($_SESSION['csrf_token']) || !hash_equals((string)$_SESSION['csrf_token'], $tok)) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'error' => 'CSRF 校验失败，请刷新页面后重试'], JSON_UNESCAPED_UNICODE);
        exit;
    }
};

// ── 目录与新建项目（无需预先存在 $slug）──
// 浏览权限与编辑权限分离：未登录访客可读取公开浏览项目清单（只读），编辑/管理操作必须登录且具备权限
if ($action === 'list') {
    $isAuthed = is_logged_in() || !empty($_SESSION['member_id']);
    $actor = is_logged_in()
        ? (string)($_SESSION['admin_user'] ?? 'admin')
        : (!empty($_SESSION['member_id'])
            ? (string)($_SESSION['member_name'] ?? ($_SESSION['member_email'] ?? ('成员#' . $_SESSION['member_id'])))
            : '访客');
    $canManage = pd_can_manage();
    echo json_encode([
        'ok' => true,
        'logged_in' => $isAuthed,
        'actor' => $actor,
        'can_manage' => $canManage,
        'is_admin' => is_logged_in() && (($_SESSION['admin_role'] ?? '') === 'admin'),
        'total_bytes' => $canManage ? rh_total_bytes() : null,
        'projects' => pd_accessible_projects(),
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($action === 'project_create') {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        http_response_code(405);
        echo json_encode(['ok' => false, 'error' => '仅支持 POST'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $requireManageCsrf();
    $res = rh_create_project(
        $slug,
        trim((string)($input['name'] ?? '')),
        trim((string)($input['description'] ?? '')),
        (string)($input['visibility'] ?? 'public'),
        (string)($_SESSION['admin_user'] ?? 'admin'),
        (string)($input['kind'] ?? 'dynamic'),
        trim((string)($input['tags'] ?? '')),
        (string)($input['template'] ?? 'default')
    );
    if (!$res['ok']) http_response_code((int)($res['status'] ?? 400));
    echo json_encode($res, JSON_UNESCAPED_UNICODE);
    exit;
}

$project = $slug !== '' ? rh_project($slug) : null;
if (!$project) {
    http_response_code(404);
    echo json_encode(['ok' => false, 'error' => '项目不存在'], JSON_UNESCAPED_UNICODE);
    exit;
}

$share = rh_share_valid($token);
$ctx = pd_resolve_actor($project, $share);
if (!$ctx['allowed']) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => '无权访问该项目'], JSON_UNESCAPED_UNICODE);
    exit;
}

$pid = (int)$project['id'];
$role = $ctx['role'];
$actor = $ctx['actor'];
$rank = pd_role_rank($role);

// ── 单项目详情（供 /p 前台管理抽屉加载版本与分享链接）──
if ($action === 'detail') {
    if (!pd_can_manage()) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'error' => '需要 ProDeck 编辑管理权限'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $isSuper = (($_SESSION['admin_role'] ?? '') === 'admin');
    $shares = array_map(static fn(array $s): array => [
        'id' => (int)$s['id'],
        'token' => (string)$s['token'],
        'url' => of_abs_url('/p/' . $slug . '?t=' . $s['token']),
        'note' => (string)($s['note'] ?? ''),
        'expires_at' => (string)($s['expires_at'] ?? ''),
        'created_at' => (string)($s['created_at'] ?? ''),
    ], array_slice(rh_shares($pid), 0, 10));
    $versions = array_map(static fn(array $v): array => [
        'version' => (int)$v['version'],
        'note' => (string)($v['note'] ?? ''),
        'entry' => (string)($v['entry'] ?? ''),
        'file_count' => (int)($v['file_count'] ?? 0),
        'bytes' => (int)($v['bytes'] ?? 0),
        'status' => (string)($v['status'] ?? ''),
        'created_by' => (string)($v['created_by'] ?? ''),
        'created_at' => (string)($v['created_at'] ?? ''),
    ], rh_versions($pid));
    $collabs = array_map(static function (array $c) use ($isSuper): array {
        $row = ['display_name' => (string)($c['display_name'] ?: $c['identity']), 'role' => (string)$c['role']];
        if ($isSuper) $row['identity'] = (string)$c['identity'];
        return $row;
    }, pd_collaborators($pid));
    echo json_encode([
        'ok' => true,
        'project' => [
            'id' => $pid,
            'slug' => $slug,
            'name' => (string)$project['name'],
            'description' => (string)($project['description'] ?? ''),
            'kind' => (string)($project['kind'] ?: 'static'),
            'tags' => (string)($project['tags'] ?? ''),
            'visibility' => (string)$project['visibility'],
            'updated_at' => (string)($project['updated_at'] ?? ''),
        ],
        'versions' => $versions,
        'shares' => $shares,
        'collaborators' => $collabs,
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

$needRank = static function (int $minRank, string $msg) use ($rank): void {
    if ($rank < $minRank) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'error' => $msg], JSON_UNESCAPED_UNICODE);
        exit;
    }
};

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET' || $action === 'sync') {
    $act = rh_active_version($pid);
    $canSeeCollab = is_logged_in() || !empty($_SESSION['member_id']) || $share !== null;
    $comments = $canSeeCollab ? pd_comments($pid) : [];
    // 数据隔离：匿名访客不返回他人提交的表单明细，且协作者列表脱敏隐藏邮箱/内部标识
    $records = $rank >= 2 ? pd_records($pid, '', 100) : [];
    $collabsSafe = $canSeeCollab ? array_map(static function (array $c) use ($rank): array {
        $row = ['display_name' => (string)($c['display_name'] ?: $c['identity']), 'role' => (string)$c['role']];
        if ($rank >= 4) $row['identity'] = (string)$c['identity'];
        return $row;
    }, pd_collaborators($pid)) : [];
    $out = [
        'ok' => true,
        'project' => [
            'id' => $pid,
            'slug' => $project['slug'],
            'name' => $project['name'],
            'kind' => $project['kind'] ?: 'static',
            'updated_at' => $project['updated_at'],
        ],
        'me' => ['actor' => $actor, 'role' => $role],
        'version' => (int)($act['version'] ?? 0),
        'updated_by' => (string)($act['created_by'] ?? ''),
        'versions' => $rank >= 3 ? array_map(fn($v) => [
            'version' => (int)$v['version'],
            'note' => (string)$v['note'],
            'status' => (string)$v['status'],
            'created_by' => (string)$v['created_by'],
            'created_at' => (string)$v['created_at'],
        ], rh_versions($pid)) : [],
        'comments' => $comments,
        'records' => $records,
        'collaborators' => $collabsSafe,
    ];
    if (($project['kind'] ?? 'static') === 'dynamic') {
        $out['state'] = rh_get_state($slug);
    }
    echo json_encode($out, JSON_UNESCAPED_UNICODE);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => '仅支持 GET/POST'], JSON_UNESCAPED_UNICODE);
    exit;
}

switch ($action) {
    case 'comment': {
        $needRank(2, '当前角色为只读，无法发表评论');
        $act = rh_active_version($pid);
        $res = pd_add_comment(
            $pid,
            (int)($act['version'] ?? 0),
            $actor,
            $role,
            (string)($input['body'] ?? ''),
            (string)($input['anchor'] ?? '')
        );
        if (!$res['ok']) http_response_code(400);
        echo json_encode($res, JSON_UNESCAPED_UNICODE);
        break;
    }
    case 'comment_resolve': {
        $needRank(2, '当前角色无法操作评论状态');
        $res = pd_toggle_comment($pid, (int)($input['comment_id'] ?? 0), $actor);
        if (!$res['ok']) http_response_code((int)($res['status'] ?? 400));
        echo json_encode($res, JSON_UNESCAPED_UNICODE);
        break;
    }
    case 'form_submit': {
        $blockId = (string)($input['block_id'] ?? '');
        $payload = is_array($input['payload'] ?? null) ? $input['payload'] : [];
        $authorName = trim((string)($input['author'] ?? '')) ?: $actor;
        $res = pd_add_record($pid, $blockId, $authorName, $payload);
        if (!$res['ok']) http_response_code(400);
        echo json_encode($res, JSON_UNESCAPED_UNICODE);
        break;
    }
    case 'checklist_toggle': {
        $needRank(2, '当前角色为只读，无法勾选待办');
        $state = rh_get_state($slug);
        if (!$state) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => '非动态项目'], JSON_UNESCAPED_UNICODE);
            break;
        }
        $blockIdx = (int)($input['block_index'] ?? -1);
        $itemIdx = (int)($input['item_index'] ?? -1);
        if (!isset($state['blocks'][$blockIdx]['items'][$itemIdx]) || ($state['blocks'][$blockIdx]['type'] ?? '') !== 'checklist') {
            http_response_code(404);
            echo json_encode(['ok' => false, 'error' => '待办项不存在'], JSON_UNESCAPED_UNICODE);
            break;
        }
        $cur = !empty($state['blocks'][$blockIdx]['items'][$itemIdx]['done']);
        $state['blocks'][$blockIdx]['items'][$itemIdx]['done'] = !$cur;
        $state['blocks'][$blockIdx]['items'][$itemIdx]['done_by'] = !$cur ? $actor : '';
        $state['blocks'][$blockIdx]['items'][$itemIdx]['done_at'] = !$cur ? date('Y-m-d H:i') : '';
        $res = rh_save_state($slug, $state, $actor . (!$cur ? ' 完成待办' : ' 取消待办'), $actor);
        if (!$res['ok']) http_response_code((int)($res['status'] ?? 400));
        echo json_encode($res, JSON_UNESCAPED_UNICODE);
        break;
    }
    case 'board_move': {
        $needRank(3, '需要编辑权限才能移动看板卡片');
        $state = rh_get_state($slug);
        $bIdx = (int)($input['block_index'] ?? -1);
        $cIdx = (int)($input['card_index'] ?? -1);
        $toCol = trim((string)($input['to_column'] ?? ''));
        if (!$state || !isset($state['blocks'][$bIdx]['cards'][$cIdx]) || ($state['blocks'][$bIdx]['type'] ?? '') !== 'board') {
            http_response_code(404);
            echo json_encode(['ok' => false, 'error' => '卡片不存在'], JSON_UNESCAPED_UNICODE);
            break;
        }
        if (!in_array($toCol, (array)($state['blocks'][$bIdx]['columns'] ?? []), true)) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => '目标列不存在'], JSON_UNESCAPED_UNICODE);
            break;
        }
        $state['blocks'][$bIdx]['cards'][$cIdx]['column'] = $toCol;
        $res = rh_save_state($slug, $state, $actor . ' 移动卡片到 ' . $toCol, $actor);
        if (!$res['ok']) http_response_code((int)($res['status'] ?? 400));
        echo json_encode($res, JSON_UNESCAPED_UNICODE);
        break;
    }
    case 'board_add': {
        $needRank(3, '需要编辑权限才能新增看板卡片');
        $state = rh_get_state($slug);
        $bIdx = (int)($input['block_index'] ?? -1);
        $title = trim((string)($input['title'] ?? ''));
        $col = trim((string)($input['column'] ?? ''));
        $tag = trim((string)($input['tag'] ?? ''));
        if (!$state || ($state['blocks'][$bIdx]['type'] ?? '') !== 'board' || $title === '') {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => '参数无效'], JSON_UNESCAPED_UNICODE);
            break;
        }
        $cols = (array)($state['blocks'][$bIdx]['columns'] ?? []);
        if (!in_array($col, $cols, true)) $col = (string)($cols[0] ?? '待办');
        $state['blocks'][$bIdx]['cards'][] = [
            'id' => 'c_' . bin2hex(random_bytes(3)),
            'title' => mb_substr($title, 0, 120),
            'column' => $col,
            'assignee' => $actor,
            'tag' => mb_substr($tag, 0, 24),
        ];
        $res = rh_save_state($slug, $state, $actor . ' 新增卡片：' . mb_substr($title, 0, 30), $actor);
        if (!$res['ok']) http_response_code((int)($res['status'] ?? 400));
        echo json_encode($res, JSON_UNESCAPED_UNICODE);
        break;
    }
    case 'state_save': {
        $needRank(3, '需要编辑权限才能保存项目内容');
        $expectedVer = (int)($input['expected_version'] ?? 0);
        $note = trim((string)($input['note'] ?? ($actor . ' 在线编辑')));
        $res = rh_save_state($slug, $input['state'] ?? null, $note, $actor, $expectedVer);
        if (!$res['ok']) http_response_code((int)($res['status'] ?? 400));
        echo json_encode($res, JSON_UNESCAPED_UNICODE);
        break;
    }
    case 'collab_add': {
        $needRank(4, '仅项目所有者可管理协作者');
        $res = pd_set_collaborator(
            $pid,
            (string)($input['identity'] ?? ''),
            (string)($input['display_name'] ?? ''),
            (string)($input['role'] ?? 'commenter')
        );
        if (!$res['ok']) http_response_code(400);
        echo json_encode($res + ['collaborators' => pd_collaborators($pid)], JSON_UNESCAPED_UNICODE);
        break;
    }
    case 'collab_rm': {
        $needRank(4, '仅项目所有者可移除协作者');
        pd_remove_collaborator($pid, (string)($input['identity'] ?? ''));
        echo json_encode(['ok' => true, 'collaborators' => pd_collaborators($pid)], JSON_UNESCAPED_UNICODE);
        break;
    }
    case 'project_update': {
        $requireManageCsrf();
        $res = rh_update_project(
            $slug,
            trim((string)($input['name'] ?? $project['name'])),
            trim((string)($input['description'] ?? ($project['description'] ?? ''))),
            trim((string)($input['tags'] ?? ($project['tags'] ?? '')))
        );
        if ($res['ok'] && isset($input['visibility']) && (string)$input['visibility'] !== '') {
            $visOk = rh_set_visibility($pid, (string)$input['visibility'], (string)($input['password'] ?? ''));
            if (!$visOk) $res = ['ok' => false, 'error' => '可见性参数无效'];
        }
        if (!$res['ok']) http_response_code(400);
        echo json_encode($res, JSON_UNESCAPED_UNICODE);
        break;
    }
    case 'project_publish': {
        $requireManageCsrf();
        $note = trim((string)($_POST['note'] ?? ''));
        $by = (string)($_SESSION['admin_user'] ?? $actor);
        if (!empty($_FILES['zip']['tmp_name']) && is_uploaded_file((string)$_FILES['zip']['tmp_name'])) {
            $res = rh_publish_zip($slug, (string)$_FILES['zip']['tmp_name'], $note, $by);
        } elseif (!empty($_FILES['files']['name'][0])) {
            $batch = [];
            $names = (array)$_FILES['files']['name'];
            $tmps = (array)$_FILES['files']['tmp_name'];
            $errs = (array)$_FILES['files']['error'];
            foreach ($names as $i => $fname) {
                if (($errs[$i] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK && is_uploaded_file((string)$tmps[$i])) {
                    $batch[] = ['name' => (string)$fname, 'tmp_name' => (string)$tmps[$i]];
                }
            }
            $res = rh_publish_static_files($slug, $batch, $note, $by);
        } else {
            $res = ['ok' => false, 'status' => 400, 'error' => '请选择要上传的 ZIP 项目包或静态文件'];
        }
        if (!$res['ok']) http_response_code((int)($res['status'] ?? 400));
        echo json_encode($res, JSON_UNESCAPED_UNICODE);
        break;
    }
    case 'project_activate': {
        $requireManageCsrf();
        $ver = (int)($input['version'] ?? 0);
        if ($ver > 0 && rh_activate($pid, $ver)) {
            echo json_encode(['ok' => true, 'version' => $ver], JSON_UNESCAPED_UNICODE);
        } else {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => '版本切换失败'], JSON_UNESCAPED_UNICODE);
        }
        break;
    }
    case 'share_create': {
        $requireManageCsrf();
        $t = rh_make_share($slug, trim((string)($input['note'] ?? '')));
        if ($t !== '') {
            echo json_encode([
                'ok' => true,
                'token' => $t,
                'url' => of_abs_url('/p/' . $slug . '?t=' . $t),
            ], JSON_UNESCAPED_UNICODE);
        } else {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => '生成分享链接失败'], JSON_UNESCAPED_UNICODE);
        }
        break;
    }
    default:
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => '未知 action'], JSON_UNESCAPED_UNICODE);
}
