<?php
declare(strict_types=1);

namespace OpenFlow\Plugins\HelloClientConnector;

/**
 * OpenFlow Platform v3 `client` 桌面/浏览器连接器官方模板
 *
 * 闭环流程：
 *  1. 管理员在后台点击「生成 60 秒配对码」→ 签发 ofp_* 一次性短码与 myclient://connect 深链
 *  2. 桌面/扩展客户端调用 POST /api/plugin/hello-client-connector/pair/redeem 兑换持久 PAT (ofc_*)
 *  3. 客户端携带 Authorization: Bearer ofc_* 调用业务端点，服务端按最小 scope 鉴权并广播 EventBus 事件
 */

if (!\class_exists('PluginSystem')) {
    return;
}

$ofRoot = \defined('ROOT_DIR')
    ? ROOT_DIR
    : \dirname((string)(new \ReflectionClass(\PluginSystem::class))->getFileName(), 2);

require_once $ofRoot . '/lib/FamilyBridge.php';
require_once $ofRoot . '/lib/MatrixTicket.php';
require_once $ofRoot . '/lib/EventBus.php';

const PLUGIN_ID = 'hello-client-connector';
const URI_SCHEME = 'myclient';

function bearer_token(): string
{
    $hdr = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? '');
    return \str_starts_with($hdr, 'Bearer ') ? \trim(\substr($hdr, 7)) : '';
}

function items_file(): string
{
    return DATA_DIR . '/plugins/' . PLUGIN_ID . '/items.json';
}

\PluginSystem::register_admin_menu([
    'id'    => PLUGIN_ID,
    'label' => 'Client 连接器示例',
    'area'  => 'studio',
    'group' => '桌面连接器',
    'badge' => 'Studio',
    'sort'  => 95,
]);

// ① 配对码兑换 PAT Token（公开端点，但凭 60 秒一次性配对码原子核销防重放）
\PluginSystem::register_api_route(PLUGIN_ID, 'POST', 'pair/redeem', static function (array $req): \PluginApiResponse {
    $body = \is_array($req['body'] ?? null) ? $req['body'] : [];
    $code = \trim((string)($body['code'] ?? ''));
    $device = \trim((string)($body['device'] ?? 'Desktop Client'));
    $res = \FamilyBridge::redeemPairingCode(PLUGIN_ID, $code, $device);
    if (empty($res['ok'])) {
        return \PluginApiResponse::error((string)($res['error'] ?? '配对失败'), 401);
    }
    return \PluginApiResponse::json($res);
}, ['auth' => 'none']);

// ② 业务入站端点（要求 PAT 具备 item.write 权限）
\PluginSystem::register_api_route(PLUGIN_ID, 'POST', 'sync', static function (array $req): \PluginApiResponse {
    $tok = \FamilyBridge::verifyClientToken(PLUGIN_ID, bearer_token(), 'item.write');
    if ($tok === null) {
        return \PluginApiResponse::error('无效或权限不足的客户端 Token', 401);
    }
    $body = \is_array($req['body'] ?? null) ? $req['body'] : [];
    $title = \trim((string)($body['title'] ?? ''));
    if ($title === '') {
        return \PluginApiResponse::error('缺少 title 字段', 422);
    }
    $record = [
        'id'         => 'item_' . \bin2hex(\random_bytes(6)),
        'title'      => \mb_substr($title, 0, 140),
        'device'     => (string)($tok['device'] ?? 'Client'),
        'created_at' => \date('c'),
    ];
    if (\function_exists('json_update')) {
        \json_update(items_file(), static function (array $list) use ($record): array {
            \array_unshift($list, $record);
            return \array_slice($list, 0, 200);
        });
    }
    \EventBus::publish('connector.item.synced', $record, 'plugin:' . PLUGIN_ID, 'sync:' . $record['id']);
    return \PluginApiResponse::json(['ok' => true, 'item' => $record], 201);
}, ['auth' => 'none']);

// ③ 后台页：签发 60 秒配对码 + 查看已入站条目
\PluginSystem::register_admin_page(PLUGIN_ID, static function (): void {
    $paired = null;
    $notice = '';
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
        if (\function_exists('csrf_verify')) {
            \csrf_verify();
        }
        if ((string)($_POST['act'] ?? '') === 'issue_pair') {
            $actor = \function_exists('matrix_current_actor') ? \matrix_current_actor() : null;
            $actor = $actor ?? ['actor_type' => 'admin', 'id' => 'admin', 'role' => 'admin'];
            $paired = \FamilyBridge::issuePairingCode(PLUGIN_ID, $actor, ['item.write', 'status.read'], 60, URI_SCHEME);
            $notice = '已生成 60 秒一次性配对码。';
        }
    }
    $items = \function_exists('json_read') ? \json_read(items_file()) : [];
    echo '<h1>Hello Client Connector（桌面/扩展连接器模板）</h1>';
    if ($notice !== '' && \function_exists('msg')) {
        echo \msg('success', $notice);
    }
    echo '<div class="card"><h2>1. 签发一次性配对码</h2><form method="post">';
    if (\function_exists('csrf_field')) {
        echo \csrf_field();
    }
    echo '<input type="hidden" name="act" value="issue_pair"><button class="btn btn-primary">生成 60 秒配对码</button></form>';
    if (\is_array($paired)) {
        echo '<p class="mono" style="margin-top:10px">' . \htmlspecialchars((string)$paired['code'], ENT_QUOTES, 'UTF-8') . '</p>';
    }
    echo '</div>';
    echo '<div class="card"><h2>2. 最近同步条目（' . \count(\is_array($items) ? $items : []) . '）</h2><ul>';
    foreach (\array_slice(\is_array($items) ? $items : [], 0, 20) as $it) {
        if (!\is_array($it)) {
            continue;
        }
        echo '<li>' . \htmlspecialchars((string)($it['title'] ?? ''), ENT_QUOTES, 'UTF-8') . '</li>';
    }
    echo '</ul></div>';
});
