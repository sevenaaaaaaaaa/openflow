<?php
declare(strict_types=1);

namespace OpenFlow\Plugins\HelloPhpInproc;

/**
 * OpenFlow Platform v3 `php-inproc` 插件官方模板
 *
 * 工程纪律：
 *  1. 强制 declare(strict_types=1) 与独立命名空间，绝不污染全局函数/类名（解 B2）
 *  2. 写盘使用 json_write() / json_update()，保证并发安全与原子写入（解 B3）
 *  3. 后台写操作强制 csrf_verify()，HTML 输出强制 htmlspecialchars()
 *  4. 第三方开发者优先选用 service/client 运行时；php-inproc 仅限审核通过的同进程模块
 */

if (!\class_exists('PluginSystem')) {
    return;
}

$ofRoot = \defined('ROOT_DIR')
    ? ROOT_DIR
    : \dirname((string)(new \ReflectionClass(\PluginSystem::class))->getFileName(), 2);

require_once $ofRoot . '/lib/EventBus.php';
require_once $ofRoot . '/lib/FamilyBridge.php';

const PLUGIN_ID = 'hello-php-inproc';

function notes_file(): string
{
    return DATA_DIR . '/plugins/' . PLUGIN_ID . '/notes.json';
}

/** @return list<array<string,mixed>> */
function list_notes(): array
{
    $rows = \function_exists('json_read') ? \json_read(notes_file()) : [];
    return \is_array($rows) ? $rows : [];
}

/** @return array{ok:bool,note?:array<string,mixed>,error?:string} */
function add_note(string $title, string $source = 'manual'): array
{
    $title = \trim($title);
    if ($title === '') {
        return ['ok' => false, 'error' => '标题不能为空'];
    }
    $note = [
        'id'         => 'note_' . \bin2hex(\random_bytes(6)),
        'title'      => \mb_substr($title, 0, 140),
        'source'     => $source,
        'created_at' => \date('c'),
    ];
    if (\function_exists('json_update')) {
        \json_update(notes_file(), static function (array $list) use ($note): array {
            \array_unshift($list, $note);
            return \array_slice($list, 0, 100);
        });
    }
    \EventBus::publish('hello.ping.sent', $note, 'plugin:' . PLUGIN_ID, 'hello:' . $note['id']);
    return ['ok' => true, 'note' => $note];
}

// 1) 挂载至 TIPS 导航区（insight）
\PluginSystem::register_admin_menu([
    'id'    => PLUGIN_ID,
    'label' => 'PHP 同进程示例',
    'area'  => 'insight',
    'group' => '生态扩展',
    'badge' => 'PHP',
    'sort'  => 90,
]);

// 2) 订阅 EventBus 域事件（异常隔离，不影响主流程）
\EventBus::subscribe('content.draft.created', static function (array $envelope): void {
    $data = \is_array($envelope['data'] ?? null) ? $envelope['data'] : [];
    $title = \trim((string)($data['title'] ?? ''));
    if ($title !== '') {
        add_note('收到新草稿：' . $title, 'event:content.draft.created');
    }
}, PLUGIN_ID);

// 3) 注册插件 API 路由（默认 auth=admin，fail-closed）
\PluginSystem::register_api_route(PLUGIN_ID, 'GET', 'notes', static function (): \PluginApiResponse {
    return \PluginApiResponse::json(['notes' => list_notes()]);
}, ['auth' => 'admin']);

\PluginSystem::register_api_route(PLUGIN_ID, 'POST', 'notes', static function (array $req): \PluginApiResponse {
    $body = \is_array($req['body'] ?? null) ? $req['body'] : [];
    $res = add_note((string)($body['title'] ?? ''), 'api');
    if (empty($res['ok'])) {
        return \PluginApiResponse::error((string)($res['error'] ?? '写入失败'), 422);
    }
    return \PluginApiResponse::json($res, 201);
}, ['auth' => 'admin']);

// 4) 注册 MCP 工具（自动聚合进 mcp-server.php）
\PluginSystem::register_mcp_tool(
    PLUGIN_ID,
    'hello_inproc_notes',
    '读取 hello-php-inproc 插件记录的最近笔记清单',
    ['type' => 'object', 'properties' => []],
    static fn(): array => ['count' => \count(list_notes()), 'notes' => list_notes()]
);

// 5) 注册后台管理页（/plugin-admin/hello-php-inproc，自带登录保护与外壳）
\PluginSystem::register_admin_page(PLUGIN_ID, static function (): void {
    $notice = '';
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
        if (\function_exists('csrf_verify')) {
            \csrf_verify();
        }
        $r = add_note((string)($_POST['title'] ?? ''), 'admin');
        $notice = !empty($r['ok']) ? '已保存记录并发布 hello.ping.sent 事件。' : (string)($r['error'] ?? '保存失败');
    }
    $notes = list_notes();
    echo '<h1>Hello PHP Inproc（Platform v3 模板）</h1>';
    echo '<p class="sub">示范命名空间隔离、原子 JSON 更新、EventBus 事件联动与 MCP 工具聚合。</p>';
    if ($notice !== '' && \function_exists('msg')) {
        echo \msg('success', $notice);
    }
    echo '<div class="card"><h2>新增一条记录</h2><form method="post">';
    if (\function_exists('csrf_field')) {
        echo \csrf_field();
    }
    echo '<div class="field"><label>标题</label><input name="title" required placeholder="输入测试内容"></div>';
    echo '<button class="btn btn-primary">保存并广播事件</button></form></div>';
    echo '<div class="card"><h2>最近记录（' . \count($notes) . '）</h2><ul>';
    foreach (\array_slice($notes, 0, 20) as $n) {
        $t = \htmlspecialchars((string)($n['title'] ?? ''), ENT_QUOTES, 'UTF-8');
        $s = \htmlspecialchars((string)($n['source'] ?? ''), ENT_QUOTES, 'UTF-8');
        echo '<li><strong>' . $t . '</strong> <span class="text-sm text-muted">(' . $s . ')</span></li>';
    }
    echo '</ul></div>';
});
