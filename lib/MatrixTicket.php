<?php
/**
 * MatrixTicket — 林下 Understory 产品矩阵账号互通 v1
 *
 * 模型:OpenFlow 是矩阵的**账号真源(SSO Hub)**,兄弟产品(MFlow/inFlow/UserLoop/PayFlow/LearnFlow)
 * 各自在后台登记一个 client_secret;用户在 OpenFlow 登录后,点「进入 XX」时本站签发一张
 * **一次性短票(60 秒)**,兄弟产品后端拿票 + 自己的 secret 来兑换 → 拿到用户身份 → 建立自己的会话。
 *
 * 为什么是「短票兑换」而不是直接传 JWT:
 *   - 票只在 URL 出现一次、60 秒内有效、用后即焚 —— 泄露窗口最小;
 *   - 兑换必须带 client_secret,只有后端能做,浏览器/日志拿不到持久凭据;
 *   - 兄弟产品自持会话,OpenFlow 不需要为它们维持在线状态(拔掉任何一个,其他产品不受影响)。
 *
 * 端点:
 *   GET /api/matrix.php?action=enter&app=mflow&next=/dashboard  → 签票并 302 到产品入口(需本站登录)
 *   POST /api/matrix.php?action=redeem { ticket, client_id }    → 兑换身份(需 client_secret 头)
 *
 * 凭据存储:data/matrix/clients.json  [{client_id, name, secret_hash, redirect_base, created_at}]
 */
require_once __DIR__ . '/MemberSystem.php';
require_once __DIR__ . '/FamilyRegistry.php';

function matrix_clients_file(): string { return DATA_DIR . '/matrix/clients.json'; }
function matrix_tickets_file(): string { return DATA_DIR . '/matrix/tickets.json'; }

/** 已登记的矩阵应用(空则按 FamilyRegistry 播种全部支持 SSO 的家族产品,secret 为空=未启用) */
function matrix_clients(): array {
    $d = json_read(matrix_clients_file());
    if (!is_array($d) || !$d) {
        $d = [];
        foreach (family_registry() as $p) {
            if (($p['entry'] ?? '') !== 'sso' || empty($p['sso_client'])) continue;
            $d[] = ['client_id' => $p['sso_client'], 'name' => $p['zh'] . ' ' . $p['latin'], 'secret_hash' => '', 'redirect_base' => '', 'created_at' => date('Y-m-d H:i:s')];
        }
        matrix_clients_save($d);
    }
    return $d;
}

function matrix_clients_save(array $clients): bool {
    $dir = dirname(matrix_clients_file());
    if (!is_dir($dir)) mkdir($dir, 0755, true);
    return json_write(matrix_clients_file(), array_values($clients));
}

function matrix_client(string $clientId): ?array {
    foreach (matrix_clients() as $c) if (($c['client_id'] ?? '') === $clientId) return $c;
    return null;
}

/** 后台操作:为某应用生成/轮换 secret(只回显一次,落库存 hash) */
function matrix_client_issue_secret(string $clientId, string $redirectBase = ''): array {
    $clients = matrix_clients();
    $secret = 'mtx_' . bin2hex(random_bytes(24));
    $found = false;
    foreach ($clients as $i => $c) if (($c['client_id'] ?? '') === $clientId) {
        $clients[$i]['secret_hash'] = password_hash($secret, PASSWORD_DEFAULT);
        if ($redirectBase !== '') $clients[$i]['redirect_base'] = rtrim($redirectBase, '/');
        $found = true;
        break;
    }
    if (!$found) return ['ok' => false, 'error' => '未知应用: ' . $clientId];
    matrix_clients_save($clients);
    return ['ok' => true, 'secret' => $secret];   // 明文只出现这一次
}

/**
 * 统一主体解析（解 B1：admin_user 与 member_current 账号分裂）。
 * 优先级：后台管理员会话 > 前台会员会话。
 *
 * @return array{actor_type:string,id:string,email:string,name:string,role:string,level:string,tenant:string,permissions:array}|null
 */
function matrix_current_actor(): ?array {
    $tenant = defined('OF_TENANT_ID') && (string)OF_TENANT_ID !== '' ? (string)OF_TENANT_ID : 'default';

    if (function_exists('is_logged_in') && is_logged_in()) {
        $username = (string)($_SESSION['admin_user'] ?? 'admin');
        $role = (string)($_SESSION['admin_role'] ?? 'admin');
        $perms = function_exists('role_perms') ? (array)(role_perms()[$role] ?? []) : [];
        // 尽量从 users.json 取真实邮箱与展示名
        $email = '';
        $displayName = $username;
        if (function_exists('json_read') && defined('DATA_DIR')) {
            $users = json_read(DATA_DIR . '/users.json');
            foreach ($users as $u) {
                if (is_array($u) && (string)($u['username'] ?? '') === $username) {
                    $email = (string)($u['email'] ?? '');
                    $displayName = (string)($u['name'] ?? $username);
                    break;
                }
            }
        }
        return [
            'actor_type'  => 'admin',
            'id'          => 'admin:' . $username,
            'email'       => $email !== '' ? $email : ($username . '@openflow.local'),
            'name'        => $displayName,
            'role'        => $role,
            'level'       => 'admin',
            'tenant'      => $tenant,
            'permissions' => $perms,
        ];
    }

    if (function_exists('member_current')) {
        $member = member_current();
        if (is_array($member) && !empty($member['id'])) {
            return [
                'actor_type'  => 'member',
                'id'          => (string)$member['id'],
                'email'       => (string)($member['email'] ?? ''),
                'name'        => (string)($member['name'] ?? ''),
                'role'        => 'member',
                'level'       => (string)($member['level'] ?? 'free'),
                'tenant'      => $tenant,
                'permissions' => [],
            ];
        }
    }

    return null;
}

/** 用户点「进入 XX」:签发一次性短票,返回带票跳转 URL（兼容后台管理员与前台会员） */
function matrix_enter(string $clientId, string $next = '', ?array $actorOverride = null): array {
    $actor = $actorOverride ?? matrix_current_actor();
    if (!$actor) return ['ok' => false, 'error' => '请先登录 OpenFlow'];
    $c = matrix_client($clientId);
    if (!$c) return ['ok' => false, 'error' => '未知应用'];
    if (empty($c['secret_hash']) || empty($c['redirect_base'])) return ['ok' => false, 'error' => '该应用尚未启用互通(缺 secret 或回跳地址)'];

    $ticket = 'mkt_' . bin2hex(random_bytes(20));
    $dir = dirname(matrix_tickets_file());
    if (!is_dir($dir)) mkdir($dir, 0755, true);

    $record = [
        'ticket'      => hash('sha256', $ticket),          // 落库存的是哈希,文件泄露也换不走
        'client_id'   => $clientId,
        'actor_type'  => (string)($actor['actor_type'] ?? 'member'),
        'member_id'   => (string)($actor['id'] ?? ''),
        'email'       => (string)($actor['email'] ?? ''),
        'name'        => (string)($actor['name'] ?? ''),
        'role'        => (string)($actor['role'] ?? 'member'),
        'level'       => (string)($actor['level'] ?? 'free'),
        'tenant'      => (string)($actor['tenant'] ?? 'default'),
        'permissions' => (array)($actor['permissions'] ?? []),
        'exp'         => time() + 60,
        'used'        => false,
        'created_at'  => date('Y-m-d H:i:s'),
    ];

    if (function_exists('json_update')) {
        json_update(matrix_tickets_file(), function (array $tickets) use ($record): array {
            $tickets = array_values(array_filter($tickets, fn($t) => is_array($t) && (int)($t['exp'] ?? 0) > time()));
            $tickets[] = $record;
            return array_slice($tickets, -200);
        });
    } else {
        $tickets = json_read(matrix_tickets_file());
        if (!is_array($tickets)) $tickets = [];
        $tickets = array_values(array_filter($tickets, fn($t) => is_array($t) && (int)($t['exp'] ?? 0) > time()));
        $tickets[] = $record;
        json_write(matrix_tickets_file(), array_slice($tickets, -200));
    }

    $nextPath = $next !== '' ? $next : '/';
    return ['ok' => true, 'redirect' => $c['redirect_base'] . '/auth/matrix?ticket=' . urlencode($ticket) . '&next=' . urlencode($nextPath)];
}

/** 兄弟产品后端兑换:POST ticket + client_id + Header X-Client-Secret → 用户身份(用后即焚) */
function matrix_redeem(string $ticket, string $clientId, string $clientSecret): array {
    if ($ticket === '' || $clientId === '' || $clientSecret === '') return ['ok' => false, 'error' => '参数不全'];
    $c = matrix_client($clientId);
    if (!$c || empty($c['secret_hash'])) return ['ok' => false, 'error' => '未知应用或未启用'];
    if (!password_verify($clientSecret, $c['secret_hash'])) return ['ok' => false, 'error' => 'client_secret 校验失败'];

    $hash = hash('sha256', $ticket);
    $result = ['ok' => false, 'error' => '票据不存在'];

    $consume = function (array $tickets) use ($hash, $clientId, &$result): array {
        foreach ($tickets as $i => $t) {
            if (!is_array($t)) continue;
            if (($t['ticket'] ?? '') !== $hash || ($t['client_id'] ?? '') !== $clientId) continue;
            if (!empty($t['used'])) {
                $result = ['ok' => false, 'error' => '票据已被使用'];
                return $tickets;
            }
            if ((int)($t['exp'] ?? 0) < time()) {
                $result = ['ok' => false, 'error' => '票据已过期'];
                return $tickets;
            }
            $tickets[$i]['used'] = true;
            $tickets[$i]['used_at'] = date('Y-m-d H:i:s');
            $result = ['ok' => true, 'user' => [
                'id'          => (string)($t['member_id'] ?? ''),
                'email'       => (string)($t['email'] ?? ''),
                'name'        => (string)($t['name'] ?? ''),
                'level'       => (string)($t['level'] ?? 'free'),
                'actor_type'  => (string)($t['actor_type'] ?? 'member'),
                'role'        => (string)($t['role'] ?? 'member'),
                'tenant'      => (string)($t['tenant'] ?? 'default'),
                'permissions' => (array)($t['permissions'] ?? []),
                'iss'         => 'openflow',
                'iat'         => time(),
            ]];
            return array_slice($tickets, -200);
        }
        return $tickets;
    };

    if (function_exists('json_update')) {
        json_update(matrix_tickets_file(), $consume);
    } else {
        $tickets = json_read(matrix_tickets_file());
        if (!is_array($tickets)) return ['ok' => false, 'error' => '票据不存在'];
        $nextTickets = $consume($tickets);
        if (!empty($result['ok'])) json_write(matrix_tickets_file(), $nextTickets);
    }
    return $result;
}
