<?php
declare(strict_types=1);
/**
 * Platform v3 ForwardAuth 内部鉴权端点 — /api/internal-auth.php
 *
 * 供 Caddy (`forward_auth`) 或 Nginx (`auth_request`) 在反代 `/p/{plugin_id}/*` 前调用：
 *  1. 解析统一主体（后台管理员 admin_user > 前台会员 member_current）
 *  2. 校验角色要求（默认 require=admin；可通过 ?require=any|member|admin 或 X-OpenFlow-Require 覆盖）
 *  3. 若传入 ?plugin={id}（或 X-OpenFlow-Plugin 头），校验该插件当前已开启（禁用即 403）
 *  4. 校验通过返回 200 + 经 HMAC-SHA256 签名的 X-OpenFlow-* 身份头，网关 copy_headers 透传给下游多语言 Service 插件
 */
require_once __DIR__ . '/../admin/config.php';
require_once __DIR__ . '/../lib/MatrixTicket.php';
require_once __DIR__ . '/../lib/FamilyBridge.php';
require_once __DIR__ . '/../lib/PluginSystem.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, no-store, max-age=0');

$require = strtolower(trim((string)($_GET['require'] ?? $_SERVER['HTTP_X_OPENFLOW_REQUIRE'] ?? 'admin')));
if (!in_array($require, ['admin', 'member', 'any'], true)) {
    $require = 'admin';
}

$pluginId = preg_replace('/[^a-z0-9_-]/i', '', (string)($_GET['plugin'] ?? $_SERVER['HTTP_X_OPENFLOW_PLUGIN'] ?? ''));
if ($pluginId !== '') {
    PluginSystem::load_plugins();
    if (!PluginSystem::is_enabled($pluginId)) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'error' => '插件未启用', 'plugin' => $pluginId], JSON_UNESCAPED_UNICODE);
        exit;
    }
}

$actor = matrix_current_actor();
if (!$actor) {
    http_response_code(401);
    echo json_encode(['ok' => false, 'error' => '未登录'], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($require === 'admin' && ($actor['actor_type'] ?? '') !== 'admin') {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => '需要管理员权限'], JSON_UNESCAPED_UNICODE);
    exit;
}

$signedHeaders = FamilyBridge::buildActorHeaders($actor);
foreach ($signedHeaders as $name => $value) {
    header($name . ': ' . $value);
}

http_response_code(200);
echo json_encode([
    'ok'         => true,
    'actor_type' => $actor['actor_type'],
    'actor_id'   => $actor['id'],
    'role'       => $actor['role'],
    'tenant'     => $actor['tenant'],
], JSON_UNESCAPED_UNICODE);
