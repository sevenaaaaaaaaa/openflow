<?php
/**
 * 自定义报表 API（后台专用）
 *   POST action=run    {source,metric,dimension,days,filters[]}   运行
 *   POST action=drill  {spec..., value}                           下钻
 *   POST action=save   {id?,name,spec}                            保存
 *   POST action=delete {id}
 *   POST action=board  {name,desc,days,widgets[]}                  预览报表看板（ProDeck 同构 blocks）
 *   POST action=save   {id?,name,desc,days,widgets[]}              保存报表看板
 *   POST action=publish_prodeck {id}                               发布到 ProDeck（/r/inflow-rpt-*）
 */
require_once __DIR__ . '/../admin/config.php';
require_once __DIR__ . '/../lib/ReportEngine.php';
require_login();
require_perm('analytics');
header('Content-Type: application/json; charset=utf-8');
if ($_SERVER['REQUEST_METHOD'] === 'POST') csrf_verify();

$input = json_decode((string)file_get_contents('php://input'), true);
if (!is_array($input)) $input = $_POST;
$action = (string)($input['action'] ?? ($_GET['action'] ?? ''));

switch ($action) {
    case 'run':
        echo json_encode(['ok' => true] + report_run((array)($input['spec'] ?? $input)), JSON_UNESCAPED_UNICODE);
        break;
    case 'drill':
        echo json_encode(['ok' => true] + report_drill((array)($input['spec'] ?? $input), (string)($input['value'] ?? '')), JSON_UNESCAPED_UNICODE);
        break;
    case 'save':
        $payload = ['id' => $input['id'] ?? '', 'name' => $input['name'] ?? '', 'spec' => $input['spec'] ?? []];
        if (isset($input['widgets']) && is_array($input['widgets'])) {
            $payload += ['widgets' => $input['widgets'], 'days' => $input['days'] ?? 30, 'desc' => $input['desc'] ?? ''];
        }
        echo json_encode(report_save($payload), JSON_UNESCAPED_UNICODE);
        break;
    case 'board':
        // 预览：组件列表 → ProDeck 同构 blocks（不落盘）
        $board = ['name' => (string)($input['name'] ?? '未命名报表'), 'desc' => (string)($input['desc'] ?? ''), 'days' => (int)($input['days'] ?? 30), 'widgets' => (array)($input['widgets'] ?? [])];
        require_once __DIR__ . '/../includes/pd-blocks.php';
        $st = report_board_state($board);
        echo json_encode(['ok' => true, 'state' => $st, 'html' => pdx_render_blocks($st['blocks'], ['pair' => true])], JSON_UNESCAPED_UNICODE);
        break;
    case 'publish_prodeck':
        echo json_encode(report_publish_prodeck((string)($input['id'] ?? ''), (string)($_SESSION['admin_user'] ?? 'admin')), JSON_UNESCAPED_UNICODE);
        break;
    case 'delete':
        echo json_encode(['ok' => report_delete((string)($input['id'] ?? ''))], JSON_UNESCAPED_UNICODE);
        break;
    case 'meta':
        echo json_encode(['ok' => true, 'dimensions' => report_dimensions(), 'metrics' => report_metrics()], JSON_UNESCAPED_UNICODE);
        break;
    default:
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => '未知 action'], JSON_UNESCAPED_UNICODE);
}
