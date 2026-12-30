<?php
declare(strict_types=1);
/**
 * ProDeck 前台协作、分享策略、安全治理与角色管理 API：/api/prodeck
 *
 * 支撑：
 *  - GET  action=list / detail / sync / admin_governance
 *  - POST action=project_create / project_update / project_publish / project_activate / protection_update
 *  - POST action=share_create / share_revoke
 *  - POST action=comment / comment_resolve / checklist_toggle / board_move / board_add / form_submit / state_save
 *  - POST action=collab_add / collab_rm
 *  - POST action=device_reset / device_revoke / device_lock_toggle / account_create_observer / account_reset_password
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

if (is_logged_in()) {
    $devAlive = pd_enforce_active_device_session();
    if (empty($devAlive['ok'])) {
        http_response_code(401);
        echo json_encode(['ok' => false, 'revoked' => true, 'error' => (string)($devAlive['error'] ?? '登录权限已销毁')], JSON_UNESCAPED_UNICODE);
        exit;
    }
}

$rawBody = (string)file_get_contents('php://input');
$jsonBody = json_decode($rawBody, true);
$input = is_array($jsonBody) ? $jsonBody : $_POST;

$action = (string)($_GET['action'] ?? ($input['action'] ?? 'sync'));
$slug = strtolower(trim((string)($_GET['slug'] ?? ($input['slug'] ?? ''))));
$token = (string)($_GET['t'] ?? ($input['t'] ?? ''));

$requireCsrf = static function (): void {
    $tok = (string)($_POST['_csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    if ($tok === '' || empty($_SESSION['csrf_token']) || !hash_equals((string)$_SESSION['csrf_token'], $tok)) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'error' => 'CSRF 校验失败，请刷新页面后重试'], JSON_UNESCAPED_UNICODE);
        exit;
    }
};
$requireManageCsrf = static function () use ($requireCsrf): void {
    if (!pd_can_manage() || pd_is_observer_account()) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'error' => '需要 ProDeck 编辑管理权限'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $requireCsrf();
};
$requireSuperCsrf = static function () use ($requireCsrf): void {
    if (!pd_is_super_admin()) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'error' => '仅超级管理员可执行此操作'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $requireCsrf();
};

// ── 目录与全局治理（无需预先存在 $slug）──
if ($action === 'list') {
    $isAuthed = is_logged_in() || !empty($_SESSION['member_id']);
    $actor = is_logged_in()
        ? (string)($_SESSION['admin_user'] ?? 'admin')
        : (!empty($_SESSION['member_id'])
            ? (string)($_SESSION['member_name'] ?? ($_SESSION['member_email'] ?? ('成员#' . $_SESSION['member_id'])))
            : '访客');
    $canManage = pd_can_manage() && !pd_is_observer_account();
    echo json_encode([
        'ok' => true,
        'logged_in' => $isAuthed,
        'actor' => $actor,
        'can_manage' => $canManage,
        'is_admin' => pd_is_super_admin(),
        'is_observer' => is_logged_in() && pd_is_observer_account(),
        'total_bytes' => $canManage ? rh_total_bytes() : null,
        'quota_bytes' => RH_QUOTA_BYTES,
        'projects' => pd_accessible_projects(),
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($action === 'admin_governance') {
    if (!pd_is_super_admin()) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'error' => '仅超级管理员可查看角色与安全治理数据'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $users = get_users();
    $bindings = [];
    foreach (pd_device_bindings_all() as $b) {
        $bindings[(string)$b['username']] = $b;
    }
    $projByUser = [];
    foreach (rh_projects() as $p) {
        foreach (pd_collaborators((int)$p['id']) as $c) {
            $projByUser[(string)$c['identity']][] = [
                'slug' => (string)$p['slug'],
                'name' => (string)$p['name'],
                'role' => (string)$c['role'],
            ];
        }
    }
    $accounts = [];
    foreach ($users as $uk => $uv) {
        $b = $bindings[$uk] ?? null;
        $role = (string)($uv['role'] ?? '');
        $accounts[] = [
            'username' => $uk,
            'name' => (string)($uv['name'] ?? $uk),
            'role' => $role,
            'role_label' => role_label($role),
            'prodeck_role' => $role === 'admin' ? 'super_admin' : ($role === 'prodeck_observer' ? 'observer' : (in_array('prodeck', role_perms()[$role] ?? [], true) ? 'editor' : 'viewer')),
            'device_lock_enabled' => $role === 'admin' ? false : (!empty($uv['device_lock']) || $role === 'prodeck_observer' || !empty($b['device_lock_enabled'])),
            'binding' => $b,
            'assigned_projects' => $projByUser[$uk] ?? [],
        ];
    }
    echo json_encode([
        'ok' => true,
        'role_matrix' => pd_role_matrix(),
        'capabilities' => pd_capability_labels(),
        'accounts' => $accounts,
        'events' => pd_security_events(60),
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

if (in_array($action, ['device_reset', 'device_revoke', 'device_lock_toggle', 'account_create_observer', 'account_reset_password'], true)) {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        http_response_code(405);
        echo json_encode(['ok' => false, 'error' => '仅支持 POST'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $requireSuperCsrf();
    $me = (string)($_SESSION['admin_user'] ?? 'Seven');
    $targetUser = trim((string)($input['username'] ?? ''));

    if ($action === 'device_reset') {
        $ok = pd_device_reset($targetUser, $me);
        echo json_encode(['ok' => $ok, 'error' => $ok ? '' : '重置失败'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    if ($action === 'device_revoke') {
        $ok = pd_device_revoke($targetUser, (string)($input['reason'] ?? ''), $me);
        echo json_encode(['ok' => $ok, 'error' => $ok ? '' : '销毁失败'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    if ($action === 'device_lock_toggle') {
        $ok = pd_device_set_lock($targetUser, !empty($input['enabled']), $me);
        echo json_encode(['ok' => $ok, 'error' => $ok ? '' : '超级管理员不可开启设备锁或用户无效'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    if ($action === 'account_create_observer') {
        if ($targetUser === '' || !preg_match('/^[A-Za-z0-9._-]{2,40}$/', $targetUser)) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => '用户名仅允许 2–40 位字母/数字/点/下划线/短横线'], JSON_UNESCAPED_UNICODE);
            exit;
        }
        $users = get_users();
        if (isset($users[$targetUser])) {
            http_response_code(409);
            echo json_encode(['ok' => false, 'error' => '用户名已存在：' . $targetUser], JSON_UNESCAPED_UNICODE);
            exit;
        }
        // 确保 prodeck_observer 角色存在
        $custom = of_custom_roles();
        if (!isset($custom['prodeck_observer'])) {
            $custom['prodeck_observer'] = [
                'label' => 'ProDeck 观察员（高密只读/设备绑定）',
                'perms' => ['prodeck_observe'],
                'updated_at' => date('Y-m-d H:i:s'),
            ];
            json_write(DATA_DIR . '/roles.json', $custom);
        }
        $pw = trim((string)($input['password'] ?? ''));
        if ($pw === '') $pw = pd_generate_strong_password(18);
        $displayName = trim((string)($input['name'] ?? '')) ?: ('观察员 · ' . $targetUser);
        $users[$targetUser] = [
            'password_hash' => password_hash($pw, PASSWORD_DEFAULT),
            'role' => 'prodeck_observer',
            'name' => $displayName,
            'email' => '',
            'device_lock' => true,
        ];
        save_users($users);
        pd_device_ensure_record($targetUser, true);
        foreach ((array)($input['project_slugs'] ?? []) as $pslug) {
            $pr = rh_project(strtolower(trim((string)$pslug)));
            if ($pr) pd_set_collaborator((int)$pr['id'], $targetUser, $displayName, 'observer');
        }
        pd_log_security_event('observer_account_created', 'info', $targetUser, '', 0, '超级管理员 ' . $me . ' 创建了观察员账号');
        echo json_encode(['ok' => true, 'username' => $targetUser, 'password' => $pw], JSON_UNESCAPED_UNICODE);
        exit;
    }
    if ($action === 'account_reset_password') {
        $users = get_users();
        if (!isset($users[$targetUser]) || ($users[$targetUser]['role'] ?? '') === 'admin') {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => '目标账号不存在或不可在此重置超管密码'], JSON_UNESCAPED_UNICODE);
            exit;
        }
        $pw = pd_generate_strong_password(18);
        $users[$targetUser]['password_hash'] = password_hash($pw, PASSWORD_DEFAULT);
        save_users($users);
        pd_log_security_event('account_password_reset', 'info', $targetUser, '', 0, '超级管理员 ' . $me . ' 重置了 18 位随机密码');
        echo json_encode(['ok' => true, 'username' => $targetUser, 'password' => $pw], JSON_UNESCAPED_UNICODE);
        exit;
    }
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

$pid = (int)$project['id'];
$share = null;
if ($token !== '') {
    $se = rh_evaluate_share($token, $pid, false, $slug);
    if (!empty($se['ok']) && !empty($se['share'])) $share = $se['share'];
}
$ctx = pd_resolve_actor($project, $share);
if (!$ctx['allowed']) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => '无权访问该项目'], JSON_UNESCAPED_UNICODE);
    exit;
}

$role = $ctx['role'];
$actor = $ctx['actor'];
$rank = pd_role_rank($role);
$isObserver = !empty($ctx['is_observer']);

// ── 单项目详情（供 /p 前台管理抽屉加载版本历史、增强分享链接、内容防护策略与协作者）──
if ($action === 'detail') {
    if (!pd_can_manage() || $isObserver) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'error' => '需要 ProDeck 编辑管理权限'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $isSuper = pd_is_super_admin();
    $pinnedCounts = rh_version_pinned_share_counts($pid);
    $shares = rh_shares_enriched($pid, $slug, 30);
    $versions = array_map(static fn(array $v): array => [
        'version' => (int)$v['version'],
        'note' => (string)($v['note'] ?? ''),
        'entry' => (string)($v['entry'] ?? ''),
        'file_count' => (int)($v['file_count'] ?? 0),
        'bytes' => (int)($v['bytes'] ?? 0),
        'status' => (string)($v['status'] ?? ''),
        'pinned_shares' => (int)($pinnedCounts[(int)$v['version']] ?? 0),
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
            'protection' => pd_project_protection($project),
        ],
        'versions' => $versions,
        'shares' => $shares,
        'collaborators' => $collabs,
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

$needRank = static function (int $minRank, string $msg) use ($rank, $isObserver): void {
    if ($isObserver || $rank < $minRank) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'error' => $isObserver ? '观察员为严格只读角色，无权执行此操作' : $msg], JSON_UNESCAPED_UNICODE);
        exit;
    }
};

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET' || $action === 'sync') {
    $act = rh_active_version($pid);
    $canSeeCollab = !$isObserver && (is_logged_in() || !empty($_SESSION['member_id']) || $share !== null);
    $comments = $canSeeCollab ? pd_comments($pid) : [];
    $records = (!$isObserver && $rank >= 2) ? pd_records($pid, '', 100) : [];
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
        'me' => ['actor' => $actor, 'role' => $role, 'prodeck_role' => $ctx['prodeck_role'], 'is_observer' => $isObserver],
        'version' => (int)($act['version'] ?? 0),
        'updated_by' => (string)($act['created_by'] ?? ''),
        'versions' => (!$isObserver && $rank >= 3) ? array_map(fn($v) => [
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
        if ($isObserver) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'error' => '观察员角色禁止提交表单'], JSON_UNESCAPED_UNICODE);
            break;
        }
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
        $needRank(4, '仅项目所有者或超级管理员可管理协作者');
        $requireCsrf();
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
        $needRank(4, '仅项目所有者或超级管理员可移除协作者');
        $requireCsrf();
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
    case 'protection_update': {
        $needRank(4, '仅超级管理员或项目管理员可配置内容防护策略');
        $requireCsrf();
        $ok = rh_set_protection($pid, is_array($input['protection'] ?? null) ? $input['protection'] : $input);
        echo json_encode(['ok' => $ok, 'protection' => pd_project_protection(rh_project($slug) ?: $project)], JSON_UNESCAPED_UNICODE);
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
        $res = rh_make_share_ex($slug, [
            'note' => (string)($input['note'] ?? ''),
            'version_mode' => (string)($input['version_mode'] ?? 'latest'),
            'pinned_version' => (int)($input['pinned_version'] ?? 0),
            'expires_at' => (string)($input['expires_at'] ?? ''),
            'max_views' => (int)($input['max_views'] ?? 0),
            'max_devices' => (int)($input['max_devices'] ?? 0),
            'revoke_on_device_mismatch' => !empty($input['revoke_on_device_mismatch']),
            'require_login' => !empty($input['require_login']),
            'passcode' => (string)($input['passcode'] ?? ''),
            'allowed_role' => (string)($input['allowed_role'] ?? 'viewer'),
            'allow_export' => $input['allow_export'] ?? 0,
            'allow_print' => $input['allow_print'] ?? 0,
            'allow_copy' => $input['allow_copy'] ?? 0,
            'watermark_enabled' => !empty($input['watermark_enabled']),
            'watermark_text' => (string)($input['watermark_text'] ?? ''),
            'created_by' => (string)($_SESSION['admin_user'] ?? $actor),
        ]);
        if (!empty($res['ok'])) {
            echo json_encode([
                'ok' => true,
                'id' => (int)$res['id'],
                'token' => (string)$res['token'],
                'url' => of_abs_url('/p/' . $slug . '?t=' . $res['token']),
            ], JSON_UNESCAPED_UNICODE);
        } else {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => (string)($res['error'] ?? '生成分享链接失败')], JSON_UNESCAPED_UNICODE);
        }
        break;
    }
    case 'share_revoke': {
        $requireManageCsrf();
        $sid = (int)($input['share_id'] ?? 0);
        $ok = $sid > 0 && rh_revoke_share($pid, $sid, (string)($input['reason'] ?? ''));
        if (!$ok) http_response_code(400);
        echo json_encode(['ok' => $ok, 'error' => $ok ? '' : '吊销失败'], JSON_UNESCAPED_UNICODE);
        break;
    }
    default:
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => '未知 action'], JSON_UNESCAPED_UNICODE);
}
