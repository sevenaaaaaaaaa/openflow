<?php
declare(strict_types=1);
/**
 * 统一 AI Gateway（OpenAI 兼容入口）
 *
 * 端点：
 *   POST /api/ai-proxy.php                     Chat Completions（OpenAI 兼容请求/响应）
 *   GET  /api/ai-proxy.php?action=models       列出已配置模型（脱敏，不含 Key）
 *   GET  /api/ai-proxy.php?action=usage        按 (tenant_id, plugin_id) 查询用量台账
 *
 * 鉴权（Fail-Closed）：
 *   1. Caddy ForwardAuth 签名头（X-OpenFlow-*）
 *   2. Service 插件 Bearer Token + X-OpenFlow-Plugin-Id（校验插件开启与权限）
 *   3. 已登录管理员会话
 */
require_once __DIR__ . '/../admin/config.php';
require_once __DIR__ . '/../lib/AiGateway.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
if (function_exists('cors_headers')) cors_headers();

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

$auth = AiGateway::authenticate($_SERVER);
if (empty($auth['ok'])) {
    $status = (int)$auth['status'];
    http_response_code($status);
    echo json_encode([
        'error' => [
            'message' => (string)($auth['error'] ?? '未授权'),
            'type'    => $status === 403 ? 'permission_error' : 'authentication_error',
        ],
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

$method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$action = strtolower(trim((string)($_GET['action'] ?? '')));

if ($method === 'GET') {
    if ($action === 'models') {
        echo json_encode(AiGateway::listModels(), JSON_UNESCAPED_UNICODE);
        exit;
    }
    if ($action === 'usage') {
        $isAdmin = ($auth['role'] ?? '') === 'admin';
        $tenantFilter = $isAdmin ? (string)($_GET['tenant_id'] ?? '') : (string)($auth['tenant_id'] ?? 'default');
        $pluginFilter = $isAdmin ? (string)($_GET['plugin_id'] ?? '') : (string)($auth['plugin_id'] ?? '');
        echo json_encode([
            'ok'    => true,
            'usage' => AiGateway::listUsage($tenantFilter, $pluginFilter),
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }
    echo json_encode([
        'ok'        => true,
        'gateway'   => 'openflow-ai-proxy',
        'protocol'  => 'openai-chat-completions',
        'tenant_id' => $auth['tenant_id'] ?? 'default',
        'plugin_id' => $auth['plugin_id'] ?? '',
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($method !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => ['message' => '仅支持 GET / POST', 'type' => 'invalid_request_error']], JSON_UNESCAPED_UNICODE);
    exit;
}

$raw = (string)file_get_contents('php://input');
$input = json_decode($raw, true);
if (!is_array($input)) {
    http_response_code(400);
    echo json_encode(['error' => ['message' => '无效的 JSON 请求体', 'type' => 'invalid_request_error']], JSON_UNESCAPED_UNICODE);
    exit;
}

$res = AiGateway::chatCompletions($input, $auth);
http_response_code((int)$res['status']);
echo json_encode($res['body'], JSON_UNESCAPED_UNICODE);
