<?php
declare(strict_types=1);
/**
 * EcoFlow 开放生态 API（/api/ecoflow）
 *
 *   GET  /api/ecoflow?action=blueprint      → 返回 TIPS + Studio 16 个开放插件槽位蓝图与官方示范插件
 *   GET  /api/ecoflow?action=catalog        → 返回已上架的免费 / 付费 EcoFlow 生态插件目录
 *   POST /api/ecoflow?action=adapt          →（管理员）AI Agent 自适应导入并生成 v3 插件清单 + PayFlow Offer
 *   POST /api/ecoflow?action=invite_redeem  →（合作方凭邀请码）分发/发布/Agent/MCP/AI 供应商自助入驻提交
 */
require_once dirname(__DIR__) . '/admin/config.php';
require_once dirname(__DIR__) . '/lib/EcoFlowSystem.php';

header('Content-Type: application/json; charset=utf-8');

$action = (string)($_GET['action'] ?? $_POST['action'] ?? 'blueprint');
$method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));

$readBody = static function (): array {
    $raw = file_get_contents('php://input');
    if (is_string($raw) && trim($raw) !== '') {
        $j = json_decode($raw, true);
        if (is_array($j)) return $j;
    }
    return is_array($_POST) ? $_POST : [];
};

if ($action === 'blueprint') {
    echo json_encode([
        'ok'         => true,
        'blueprint'  => ecoflow_tips_slot_blueprint(),
        'tool_kinds' => ecoflow_tool_kinds(),
        'showcases'  => ecoflow_official_showcases(),
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($action === 'catalog') {
    $filters = ['status' => 'published'];
    if (!empty($_GET['area'])) $filters['area'] = (string)$_GET['area'];
    if (!empty($_GET['pricing_mode'])) $filters['pricing_mode'] = (string)$_GET['pricing_mode'];
    if (!empty($_GET['tool_kind'])) $filters['tool_kind'] = (string)$_GET['tool_kind'];
    echo json_encode([
        'ok'       => true,
        'showcases'=> ecoflow_official_showcases(),
        'plugins'  => ecoflow_plugin_list($filters, 200),
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($action === 'adapt' && $method === 'POST') {
    if (!is_logged_in()) {
        http_response_code(401);
        echo json_encode(['ok' => false, 'error' => '需要管理员登录'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    csrf_verify();
    $body = $readBody();
    $res = ecoflow_ai_adapt_tool($body);
    http_response_code(!empty($res['ok']) ? 200 : 400);
    echo json_encode($res, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($action === 'invite_redeem' && $method === 'POST') {
    $body = $readBody();
    $code = trim((string)($body['invite_code'] ?? $body['code'] ?? ''));
    $res = ecoflow_redeem_invite($code, $body);
    http_response_code(!empty($res['ok']) ? 200 : 400);
    echo json_encode($res, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

http_response_code(400);
echo json_encode(['ok' => false, 'error' => '未知 action: ' . $action], JSON_UNESCAPED_UNICODE);
