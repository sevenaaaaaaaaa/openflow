<?php
declare(strict_types=1);
/**
 * 零真 ZeroZen 连接器（Platform v3 · runtime: client）
 *
 * 唯一聚焦场景：网页剪藏打通 OpenFlow 来源库（文章素材 source_material / 选题灵感 topic_idea / 增长导航 nav_candidate）。
 */
if (!class_exists('PluginSystem')) return;

require_once __DIR__ . '/../../lib/FamilyBridge.php';
require_once __DIR__ . '/../../lib/MatrixTicket.php';
require_once __DIR__ . '/../../lib/EventBus.php';
require_once __DIR__ . '/../../lib/CapabilityProvider.php';

$PID = 'connector-zerozen';

function zerozen_clips_file(): string {
    return DATA_DIR . '/plugins/connector-zerozen/clips.json';
}

function zerozen_nav_candidates_file(): string {
    return DATA_DIR . '/plugins/connector-zerozen/nav-candidates.json';
}

function zerozen_save_clip(array $in, string $by = 'ZeroZen'): array {
    $url = trim((string)($in['url'] ?? ''));
    $title = trim((string)($in['title'] ?? ''));
    if ($url === '' || !preg_match('#^https?://#i', $url)) {
        return ['ok' => false, 'error' => '需要合法的 http(s) URL'];
    }
    $target = (string)($in['target'] ?? 'source_material');
    if (!in_array($target, ['source_material', 'topic_idea', 'nav_candidate'], true)) {
        $target = 'source_material';
    }
    $excerpt = mb_substr(trim((string)($in['excerpt'] ?? '')), 0, 4000);
    $tags = array_values(array_filter(array_map('trim', (array)($in['tags'] ?? []))));
    $personRef = trim((string)($in['person_ref'] ?? ''));
    $clipId = 'clip_' . substr(hash('sha256', $url . '|' . $target), 0, 12);

    $record = [
        'id'         => $clipId,
        'url'        => $url,
        'title'      => $title !== '' ? $title : $url,
        'excerpt'    => $excerpt,
        'tags'       => $tags,
        'target'     => $target,
        'person_ref' => $personRef,
        'clipped_by' => $by,
        'created_at' => date('c'),
    ];

    $deduped = false;
    json_update(zerozen_clips_file(), function (array $list) use ($record, &$deduped): array {
        foreach ($list as $i => $item) {
            if (is_array($item) && (string)($item['id'] ?? '') === $record['id']) {
                $list[$i] = array_merge($item, $record);
                $deduped = true;
                return $list;
            }
        }
        array_unshift($list, $record);
        return array_slice($list, 0, 500);
    });

    $mflowTaskId = '';
    $navQueued = false;

    // 若为知识/素材来源，同步写入 OpenFlow 知识库
    if ($target === 'source_material') {
        require_once __DIR__ . '/../../lib/KnowledgeSystem.php';
        if (function_exists('knowledge_upsert')) {
            knowledge_upsert([
                'source'    => 'zerozen_clip',
                'source_id' => $clipId,
                'title'     => $record['title'],
                'content'   => "来源：{$url}\n\n{$excerpt}",
                'tags'      => array_values(array_unique(array_merge(['剪藏'], $tags))),
            ]);
        }
    } elseif ($target === 'topic_idea') {
        // P4：选题灵感直通 MFlow 内容生产看板（幂等）
        $mfLib = __DIR__ . '/../../lib/MFlowFactory.php';
        if (is_file($mfLib)) {
            require_once $mfLib;
            if (function_exists('mflow_task_upsert')) {
                $mt = mflow_task_upsert([
                    'title'     => $record['title'],
                    'stage'     => 'queued',
                    'priority'  => 'normal',
                    'source'    => 'zerozen_clip',
                    'source_id' => $clipId,
                    'url'       => $url,
                    'excerpt'   => mb_substr($excerpt, 0, 500),
                ]);
                if (!empty($mt['ok'])) {
                    $mflowTaskId = (string)($mt['task']['id'] ?? ($mt['id'] ?? ''));
                }
            }
        }
    } elseif ($target === 'nav_candidate') {
        // P4：增长导航候选项落入结构化待审队列
        $navRec = [
            'id'         => $clipId,
            'title'      => $record['title'],
            'url'        => $url,
            'summary'    => mb_substr($excerpt, 0, 300),
            'tags'       => $tags,
            'status'     => 'pending_review',
            'clipped_by' => $by,
            'created_at' => $record['created_at'],
        ];
        json_update(zerozen_nav_candidates_file(), function (array $list) use ($navRec): array {
            foreach ($list as $i => $row) {
                if (is_array($row) && (string)($row['id'] ?? '') === $navRec['id']) {
                    $list[$i] = array_merge($row, $navRec);
                    return $list;
                }
            }
            array_unshift($list, $navRec);
            return array_slice($list, 0, 300);
        });
        $navQueued = true;
    }

    // 发布标准事件，供 MFlow / inFlow / LinkTo 订阅消费
    EventBus::publish('clip.captured', array_merge($record, ['mflow_task_id' => $mflowTaskId]), 'plugin:connector-zerozen', $clipId . ':' . date('YmdH'));

    return [
        'ok'            => true,
        'deduped'       => $deduped,
        'clip'          => $record,
        'mflow_task_id' => $mflowTaskId,
        'nav_queued'    => $navQueued,
    ];
}

PluginSystem::register_admin_menu([
    'id'    => $PID,
    'label' => '零真网页剪藏',
    'area'  => 'touch',
    'group' => '内容生产',
    'badge' => 'Studio',
    'sort'  => 45,
]);

CapabilityProvider::register('web_clip', $PID, function (string $action, array $payload): array {
    if ($action === 'capture') return zerozen_save_clip($payload);
    return ['ok' => false, 'error' => '不支持的动作'];
}, 50);

PluginSystem::register_api_route($PID, 'POST', 'pair/redeem', function (array $req) use ($PID) {
    $res = FamilyBridge::redeemPairingCode($PID, trim((string)($req['body']['code'] ?? '')), trim((string)($req['body']['device'] ?? 'ZeroZen Extension')));
    if (empty($res['ok'])) return PluginApiResponse::error((string)($res['error'] ?? '配对失败'), 401);
    return PluginApiResponse::json($res);
}, ['auth' => 'none']);

// 剪藏入站 API（Write-Only Token：clip.write）
PluginSystem::register_api_route($PID, 'POST', 'clip', function (array $req) use ($PID) {
    $auth = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? '');
    $pat = str_starts_with($auth, 'Bearer ') ? trim(substr($auth, 7)) : '';
    $tok = FamilyBridge::verifyClientToken($PID, $pat, 'clip.write');
    if (!$tok) return PluginApiResponse::error('无效的零真剪藏凭据', 401);

    $r = zerozen_save_clip((array)($req['body'] ?? []), (string)($tok['device'] ?? 'ZeroZen'));
    if (empty($r['ok'])) return PluginApiResponse::error((string)($r['error'] ?? '剪藏失败'), 422);
    return PluginApiResponse::json($r);
}, ['auth' => 'none']);

PluginSystem::register_api_route($PID, 'GET', 'clips', function (array $req) {
    $target = trim((string)($req['query']['target'] ?? ''));
    $limit = max(1, min(100, (int)($req['query']['limit'] ?? 30)));
    $list = json_read(zerozen_clips_file());
    if ($target !== '') {
        $list = array_values(array_filter($list, fn($x) => is_array($x) && (string)($x['target'] ?? '') === $target));
    }
    return PluginApiResponse::json([
        'items'          => array_slice($list, 0, $limit),
        'total'          => count($list),
        'nav_candidates' => count(json_read(zerozen_nav_candidates_file())),
    ]);
}, ['auth' => 'admin']);

PluginSystem::register_mcp_tool(
    $PID,
    'zerozen_list_clips',
    '列出零真 ZeroZen 浏览器剪藏进 OpenFlow 的素材、选题灵感与增长导航候选记录',
    ['type' => 'object', 'properties' => [
        'target' => ['type' => 'string', 'description' => 'source_material / topic_idea / nav_candidate'],
        'limit'  => ['type' => 'integer'],
    ]],
    function (array $args): array {
        $target = trim((string)($args['target'] ?? ''));
        $limit = max(1, min(100, (int)($args['limit'] ?? 20)));
        $list = json_read(zerozen_clips_file());
        if ($target !== '') {
            $list = array_values(array_filter($list, fn($x) => is_array($x) && (string)($x['target'] ?? '') === $target));
        }
        return ['items' => array_slice($list, 0, $limit), 'total' => count($list)];
    }
);

PluginSystem::register_admin_page($PID, function () use ($PID): void {
    $paired = null;
    $msg = '';
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        csrf_verify();
        $act = (string)($_POST['act'] ?? '');
        if ($act === 'issue_pair') {
            $actor = matrix_current_actor() ?? ['actor_type' => 'admin', 'id' => 'admin', 'role' => 'admin'];
            $paired = FamilyBridge::issuePairingCode($PID, $actor, ['clip.write'], 60, 'zerozen');
            $msg = '已生成 60 秒零真剪藏配对码（仅授予 clip.write 权限）。';
        }
    }
    $clips = json_read(zerozen_clips_file());
    $tLabels = ['source_material' => '素材/知识库', 'topic_idea' => '选题灵感', 'nav_candidate' => '增长导航待审'];
    ?>
    <h1>零真 ZeroZen · 网页剪藏来源库</h1>
    <p class="sub">把浏览器里看到的文章、灵感与好工具一键剪藏回 OpenFlow，自动沉淀进知识库并广播 <code>clip.captured</code> 事件。</p>
    <?php if ($msg): ?><?=msg('success', $msg)?><?php endif; ?>

    <div class="card">
      <h2>1. 绑定零真浏览器扩展（仅写权限 clip.write）</h2>
      <form method="post"><?=csrf_field()?><input type="hidden" name="act" value="issue_pair"><button class="btn btn-primary">生成 60 秒配对码</button></form>
      <?php if ($paired): ?>
      <div style="margin-top:12px;padding:12px;border:1px solid var(--accent);border-radius:10px;background:var(--surface-2)">
        <div class="mono" style="font-weight:700;user-select:all"><?=htmlspecialchars($paired['code'])?></div>
        <div class="text-sm text-muted" style="margin-top:4px">剪藏接口：<code>POST /api/plugin/connector-zerozen/clip</code></div>
      </div>
      <?php endif; ?>
    </div>

    <div class="card">
      <h2>2. 最近剪藏来源（<?=count($clips)?>）</h2>
      <?php if (!$clips): ?>
      <?=empty_state('还没有剪藏记录', '在零真浏览器扩展中绑定上方配对码后，任意网页均可一键剪藏进 OpenFlow 来源库。', '生成配对码', '/plugin-admin/connector-zerozen')?>
      <?php else: ?>
      <table>
        <thead><tr><th>归类</th><th>标题与摘录</th><th>来源</th><th>时间</th></tr></thead>
        <tbody>
          <?php foreach (array_slice($clips, 0, 30) as $c): ?>
          <tr>
            <td><span class="badge badge-gray"><?=htmlspecialchars($tLabels[$c['target'] ?? ''] ?? (string)($c['target'] ?? ''))?></span></td>
            <td><strong><?=htmlspecialchars((string)($c['title'] ?? ''))?></strong><div class="text-sm text-muted"><?=htmlspecialchars(mb_substr((string)($c['excerpt'] ?? ''), 0, 140))?></div></td>
            <td><a href="<?=htmlspecialchars((string)($c['url'] ?? ''))?>" target="_blank" rel="noopener">原链接 ↗</a></td>
            <td class="text-sm text-muted"><?=htmlspecialchars((string)($c['created_at'] ?? ''))?></td>
          </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
      <?php endif; ?>
    </div>
    <?php
});
