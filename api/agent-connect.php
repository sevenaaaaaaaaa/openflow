<?php
declare(strict_types=1);
/**
 * V2 · 连接本地强 Agent（MCP & API）控制接口（/api/agent-connect）
 *
 *   GET  /api/agent-connect?action=status  → 作用域预设 + 已签发令牌 + 最近 MCP 审计流 + 分工矩阵 + 总工具数
 *   POST /api/agent-connect?action=issue   → 签发新的 Scoped Agent Token 并返回 Claude/Cursor/Codex/HTTP 即用配置
 *   POST /api/agent-connect?action=revoke  → 吊销/删除指定令牌
 */
require_once dirname(__DIR__) . '/admin/config.php';
require_once dirname(__DIR__) . '/lib/AgentConnect.php';
require_once dirname(__DIR__) . '/lib/DecisionDesk.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

if (!is_logged_in()) {
    http_response_code(401);
    echo json_encode(['ok' => false, 'error' => '请先登录后台'], JSON_UNESCAPED_UNICODE);
    exit;
}

$action = (string)($_GET['action'] ?? $_POST['action'] ?? 'status');
$method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));

$readBody = static function (): array {
    $raw = file_get_contents('php://input');
    if (is_string($raw) && trim($raw) !== '') {
        $j = json_decode($raw, true);
        if (is_array($j)) return $j;
    }
    return is_array($_POST) ? $_POST : [];
};

if ($action === 'status') {
    $inbox = ['total' => 0];
    try { $inbox = dd_inbox(['limit' => 20]); } catch (\Throwable $e) {}
    echo json_encode([
        'ok'               => true,
        'site_url'         => ac_site_url(),
        'mcp_endpoint'     => rtrim(ac_site_url(), '/') . '/mcp-server.php',
        'total_mcp_tools'  => count(mcp_tools()),
        'pending_decisions'=> (int)($inbox['total'] ?? 0),
        'presets'          => array_values(ac_scope_presets()),
        'boundary_matrix'  => ac_boundary_matrix(),
        'tokens'           => ac_list_agent_tokens(),
        'recent_audit'     => ac_recent_mcp_audit(12),
        'sample_configs'   => ac_client_configs(''),
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($method !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => '需要 POST 请求'], JSON_UNESCAPED_UNICODE);
    exit;
}

$body = $readBody();
if (!isset($_POST['_csrf_token']) && isset($body['_csrf_token'])) {
    $_POST['_csrf_token'] = (string)$body['_csrf_token'];
}
csrf_verify();

if ($action === 'issue') {
    $res = ac_issue_agent_token(
        trim((string)($body['name'] ?? '')),
        trim((string)($body['preset'] ?? 'ops_proposer')),
        max(0, min(365, (int)($body['expire_days'] ?? 90)))
    );
    echo json_encode($res, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($action === 'revoke') {
    $kid = trim((string)($body['key_id'] ?? ''));
    if ($kid === '') {
        http_response_code(422);
        echo json_encode(['ok' => false, 'error' => '缺少 key_id'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $ok = ApiKeyAuth::delete($kid);
    echo json_encode(['ok' => $ok, 'key_id' => $kid], JSON_UNESCAPED_UNICODE);
    exit;
}

http_response_code(400);
echo json_encode(['ok' => false, 'error' => '未知 action: ' . $action], JSON_UNESCAPED_UNICODE);
