<?php
declare(strict_types=1);
/**
 * OpenFlow V1 · Intent-to-Canvas API（/api/intent-canvas）
 *
 *   GET  /api/intent-canvas?action=catalog               → 获取全部 14 个可执行后台能力节点目录
 *   POST /api/intent-canvas?action=plan                  → 自然语言需求 → 编排主画布节点链 + 下方备选能力池
 *   POST /api/intent-canvas?action=execute               → 在画布内原地执行某个节点的基础后台动作
 *   POST /api/intent-canvas?action=save_flow             → 将画布保存为编排记录（CanvasSystem/FlowWorkspace，不会自动运行）或 Loop 定义
 */
require_once dirname(__DIR__) . '/admin/config.php';
require_once dirname(__DIR__) . '/lib/IntentCanvas.php';

header('Content-Type: application/json; charset=utf-8');

if (!is_logged_in()) {
    http_response_code(401);
    echo json_encode(['ok' => false, 'error' => '请先登录后台'], JSON_UNESCAPED_UNICODE);
    exit;
}

$action = (string)($_GET['action'] ?? $_POST['action'] ?? 'catalog');
$method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$operator = (string)($_SESSION['admin_user'] ?? 'admin');

$readBody = static function (): array {
    $raw = file_get_contents('php://input');
    if (is_string($raw) && trim($raw) !== '') {
        $j = json_decode($raw, true);
        if (is_array($j)) return $j;
    }
    return is_array($_POST) ? $_POST : [];
};

if ($action === 'catalog') {
    $scope = (string)($_GET['scope'] ?? 'studio');
    echo json_encode([
        'ok'            => true,
        'catalog'       => array_values(ic_node_catalog()),
        'quick_intents' => ic_quick_intents($scope),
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

if ($action === 'plan') {
    $intent = trim((string)($body['intent'] ?? ''));
    $scope = trim((string)($body['scope'] ?? 'studio'));
    $res = ic_plan_from_intent($intent, $scope);
    echo json_encode($res, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($action === 'execute') {
    $nodeId = trim((string)($body['node_id'] ?? ''));
    $params = is_array($body['params'] ?? null) ? $body['params'] : [];
    $res = ic_execute_node($nodeId, $params, $operator);
    http_response_code(!empty($res['ok']) ? 200 : 422);
    echo json_encode($res, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($action === 'automation_draft') {
    // 编排记录 → 自动化草稿：必须显式确认，落库默认停用，创建后给出管理入口
    if (empty($body['confirm'])) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'need_confirm'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $nodeIds = is_array($body['node_ids'] ?? null) ? $body['node_ids'] : [];
    $configs = is_array($body['configs'] ?? null) ? $body['configs'] : [];
    $draft = ic_automation_draft($nodeIds, $configs, (string)($body['trigger'] ?? 'form_submit'));
    if (empty($draft['ok'])) {
        http_response_code(422);
        echo json_encode($draft, JSON_UNESCAPED_UNICODE);
        exit;
    }
    require_once __DIR__ . '/../lib/CopilotActions.php';
    $created = copilot_create_flow($draft['flow']);
    if (empty($created['ok'])) {
        http_response_code(422);
        echo json_encode(['ok' => false, 'error' => (string)($created['error'] ?? 'create_failed')], JSON_UNESCAPED_UNICODE);
        exit;
    }
    echo json_encode([
        'ok'         => true,
        'flow_id'    => (string)($created['flow_id'] ?? ''),
        'name'       => (string)($created['flow']['name'] ?? ''),
        'enabled'    => !empty($created['flow']['enabled']),
        'manage_url' => '/automation?tab=flows',
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($action === 'save_flow') {
    $res = ic_save_as_flow($body, $operator);
    http_response_code(!empty($res['ok']) ? 200 : 422);
    echo json_encode($res, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

http_response_code(400);
echo json_encode(['ok' => false, 'error' => '未知 action: ' . $action], JSON_UNESCAPED_UNICODE);
