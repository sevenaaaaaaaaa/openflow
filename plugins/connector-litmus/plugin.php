<?php
declare(strict_types=1);
/**
 * 鹿蕊 Litmus 连接器（Platform v3 · runtime: client）
 *
 * 唯一聚焦场景：支持本地 Litmus 快速关联 OpenFlow 后台（60 秒配对码 / litmus:// 深链 → PAT Token）。
 */
if (!class_exists('PluginSystem')) return;

require_once __DIR__ . '/../../lib/FamilyBridge.php';
require_once __DIR__ . '/../../lib/MatrixTicket.php';
require_once __DIR__ . '/../../lib/EventBus.php';
require_once __DIR__ . '/../../lib/CapabilityProvider.php';

$PID = 'connector-litmus';

function litmus_sync_log_file(): string {
    return DATA_DIR . '/plugins/connector-litmus/sync-log.json';
}

function litmus_record_sync(string $direction, array $meta): void {
    $entry = array_merge([
        'id'        => 'lsync_' . bin2hex(random_bytes(6)),
        'direction' => $direction, // pull | push
        'at'        => date('c'),
    ], $meta);
    json_update(litmus_sync_log_file(), function (array $list) use ($entry): array {
        array_unshift($list, $entry);
        return array_slice($list, 0, 200);
    });
}

/** P4：用户授权的增量拉取包（OpenFlow 知识库 + 已发布文章 + 零真剪藏 → 本地鹿蕊 Litmus） */
function litmus_pull_bundle(string $since = '', bool $includeClips = true): array {
    $sinceTs = $since !== '' ? (strtotime($since) ?: 0) : 0;
    $items = [];

    foreach (json_read(DATA_DIR . '/knowledge/index.json') as $d) {
        if (!is_array($d)) continue;
        $upd = (string)($d['updated_at'] ?? ($d['created_at'] ?? ''));
        if ($sinceTs > 0 && $upd !== '' && (strtotime($upd) ?: 0) < $sinceTs) continue;
        $items[] = [
            'id'         => (string)($d['id'] ?? ''),
            'kind'       => 'knowledge',
            'source'     => (string)($d['source'] ?? 'openflow'),
            'title'      => (string)($d['title'] ?? ''),
            'content'    => (string)($d['content'] ?? ''),
            'tags'       => (array)($d['tags'] ?? []),
            'updated_at' => $upd,
        ];
    }

    foreach (json_read(DATA_DIR . '/articles/index.json') as $a) {
        if (!is_array($a) || ($a['status'] ?? '') !== 'published') continue;
        $upd = (string)($a['updated_at'] ?? ($a['created_at'] ?? ''));
        if ($sinceTs > 0 && $upd !== '' && (strtotime($upd) ?: 0) < $sinceTs) continue;
        $items[] = [
            'id'         => (string)($a['id'] ?? ''),
            'kind'       => 'article',
            'source'     => (string)($a['source'] ?? 'openflow'),
            'title'      => (string)($a['title'] ?? ''),
            'content'    => (string)($a['content'] ?? ($a['seo_desc'] ?? '')),
            'tags'       => (array)($a['tags'] ?? []),
            'updated_at' => $upd,
        ];
    }

    if ($includeClips) {
        $clipsFile = DATA_DIR . '/plugins/connector-zerozen/clips.json';
        if (is_file($clipsFile)) {
            foreach (json_read($clipsFile) as $c) {
                if (!is_array($c)) continue;
                $upd = (string)($c['created_at'] ?? '');
                if ($sinceTs > 0 && $upd !== '' && (strtotime($upd) ?: 0) < $sinceTs) continue;
                $items[] = [
                    'id'         => (string)($c['id'] ?? ''),
                    'kind'       => 'clip',
                    'source'     => 'zerozen',
                    'title'      => (string)($c['title'] ?? ''),
                    'content'    => trim("URL: " . (string)($c['url'] ?? '') . "\n\n" . (string)($c['excerpt'] ?? '')),
                    'tags'       => (array)($c['tags'] ?? []),
                    'updated_at' => $upd,
                ];
            }
        }
    }

    $items = array_slice($items, 0, 500);
    $etag = substr(hash('sha256', (string)json_encode($items, JSON_UNESCAPED_UNICODE)), 0, 16);
    return [
        'schema'       => 'litmus.sync.v1',
        'direction'    => 'openflow_to_litmus',
        'generated_at' => gmdate('Y-m-d\TH:i:s\Z'),
        'count'        => count($items),
        'etag'         => $etag,
        'items'        => $items,
    ];
}

/** P4：用户授权将本地鹿蕊 Markdown 笔记推送回 OpenFlow 知识库 / 草稿箱 / MFlow 内容看板 */
function litmus_push_note(array $in, string $device = 'Litmus Desktop'): array {
    $title = trim((string)($in['title'] ?? ''));
    $content = trim((string)($in['content'] ?? ''));
    if ($title === '' || $content === '') {
        return ['ok' => false, 'error' => '需要 title 与 content'];
    }
    $noteId = trim((string)($in['note_id'] ?? ''));
    if ($noteId === '') {
        $noteId = 'lm_' . substr(hash('sha256', $title), 0, 12);
    }
    $tags = array_values(array_unique(array_filter(array_map('trim', array_merge(['Litmus'], (array)($in['tags'] ?? []))))));

    $kbId = '';
    require_once __DIR__ . '/../../lib/KnowledgeSystem.php';
    if (function_exists('knowledge_upsert')) {
        $kbId = knowledge_upsert([
            'source'    => 'litmus_note',
            'source_id' => $noteId,
            'title'     => $title,
            'content'   => $content,
            'tags'      => $tags,
        ]);
    }

    $articleId = '';
    if (!empty($in['create_draft'])) {
        $articleId = 'art_lm_' . substr(hash('sha256', $noteId), 0, 10);
        $art = [
            'id'         => $articleId,
            'title'      => $title,
            'slug'       => 'lm-' . substr($articleId, 7),
            'content'    => $content,
            'status'     => 'draft',
            'source'     => 'litmus',
            'tags'       => $tags,
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ];
        json_update(DATA_DIR . '/articles/index.json', function (array $arts) use ($art): array {
            foreach ($arts as $i => $a) {
                if (is_array($a) && (string)($a['id'] ?? '') === $art['id']) {
                    $arts[$i] = array_merge($a, $art);
                    return $arts;
                }
            }
            array_unshift($arts, $art);
            return $arts;
        });
        EventBus::publish('content.draft.created', [
            'article_id' => $articleId,
            'title'      => $title,
            'content'    => $content,
            'source'     => 'litmus',
        ], 'plugin:connector-litmus', 'lm_draft:' . $articleId);
    }

    $mflowTaskId = '';
    if (!empty($in['enqueue_mflow'])) {
        $mfLib = __DIR__ . '/../../lib/MFlowFactory.php';
        if (is_file($mfLib)) {
            require_once $mfLib;
            if (function_exists('mflow_task_upsert')) {
                $mt = mflow_task_upsert([
                    'title'      => $title,
                    'stage'      => $articleId !== '' ? 'qa_review' : 'writing',
                    'priority'   => 'normal',
                    'source'     => 'litmus',
                    'source_id'  => $noteId,
                    'article_id' => $articleId,
                    'excerpt'    => mb_substr(strip_tags($content), 0, 400),
                ]);
                if (!empty($mt['ok'])) {
                    $mflowTaskId = (string)($mt['task']['id'] ?? ($mt['id'] ?? ''));
                }
            }
        }
    }

    litmus_record_sync('push', [
        'device'        => $device,
        'note_id'       => $noteId,
        'title'         => $title,
        'kb_id'         => $kbId,
        'article_id'    => $articleId,
        'mflow_task_id' => $mflowTaskId,
    ]);
    EventBus::publish('litmus.note.synced', [
        'note_id'       => $noteId,
        'title'         => $title,
        'kb_id'         => $kbId,
        'article_id'    => $articleId,
        'mflow_task_id' => $mflowTaskId,
    ], 'plugin:connector-litmus', 'lm_sync:' . $noteId . ':' . date('YmdH'));

    return [
        'ok'            => true,
        'note_id'       => $noteId,
        'kb_id'         => $kbId,
        'article_id'    => $articleId,
        'mflow_task_id' => $mflowTaskId,
    ];
}

PluginSystem::register_admin_menu([
    'id'    => $PID,
    'label' => '鹿蕊知识协同',
    'area'  => 'studio',
    'group' => '桌面连接器',
    'badge' => 'Studio',
    'sort'  => 20,
]);

CapabilityProvider::register('knowledge_sync', $PID, function (string $action, array $payload): array {
    if ($action === 'pull') return ['ok' => true, 'data' => litmus_pull_bundle((string)($payload['since'] ?? ''))];
    if ($action === 'push') return litmus_push_note($payload, (string)($payload['device'] ?? 'Litmus'));
    return ['fallback' => true, 'error' => '非鹿蕊知识动作: ' . $action];
}, 45);

// ① 桌面端拿 60 秒一次性配对码兑换持久 PAT Token
PluginSystem::register_api_route($PID, 'POST', 'pair/redeem', function (array $req) use ($PID) {
    $code = trim((string)($req['body']['code'] ?? ''));
    $device = trim((string)($req['body']['device'] ?? 'Litmus Desktop'));
    $res = FamilyBridge::redeemPairingCode($PID, $code, $device);
    if (empty($res['ok'])) {
        return PluginApiResponse::error((string)($res['error'] ?? '配对失败'), 401);
    }
    $siteUrl = function_exists('site_config_get') ? rtrim((string)site_config_get('site_url', ''), '/') : '';
    return PluginApiResponse::json([
        'token'      => $res['token'],
        'token_id'   => $res['token_id'] ?? '',
        'scopes'     => $res['scopes'] ?? [],
        'actor'      => $res['actor'] ?? [],
        'site_url'   => $siteUrl,
        'admin_url'  => $siteUrl . '/today',
        'api_base'   => $siteUrl . '/api',
        'mcp_url'    => $siteUrl . '/mcp-server.php',
    ]);
}, ['auth' => 'none']);

// ② 桌面端验活与拉取后台关联元数据（Bearer PAT 鉴权）
PluginSystem::register_api_route($PID, 'GET', 'status', function () use ($PID) {
    $auth = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? '');
    $pat = str_starts_with($auth, 'Bearer ') ? trim(substr($auth, 7)) : '';
    $tok = FamilyBridge::verifyClientToken($PID, $pat, 'admin.link');
    if (!$tok) return PluginApiResponse::error('无效或已撤销的 Litmus 凭据', 401);

    $siteUrl = function_exists('site_config_get') ? rtrim((string)site_config_get('site_url', ''), '/') : '';
    $siteName = function_exists('site_config_get') ? (string)site_config_get('site_name', 'OpenFlow') : 'OpenFlow';
    return PluginApiResponse::json([
        'connected' => true,
        'site_name' => $siteName,
        'site_url'  => $siteUrl,
        'admin_url' => $siteUrl . '/today',
        'device'    => $tok['device'] ?? 'Litmus',
        'actor'     => $tok['actor'] ?? [],
        'scopes'    => $tok['scopes'] ?? [],
    ]);
}, ['auth' => 'none']);

// ③ 授权双向知识协同：拉取 OpenFlow 素材/文章/剪藏（需 kb.read）
PluginSystem::register_api_route($PID, 'GET', 'knowledge/pull', function (array $req) use ($PID) {
    $auth = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? '');
    $pat = str_starts_with($auth, 'Bearer ') ? trim(substr($auth, 7)) : '';
    $tok = FamilyBridge::verifyClientToken($PID, $pat, 'kb.read');
    if (!$tok) return PluginApiResponse::error('缺少 kb.read 授权凭据', 401);

    $since = trim((string)($req['query']['since'] ?? ''));
    $bundle = litmus_pull_bundle($since, !isset($req['query']['clips']) || !empty($req['query']['clips']));
    litmus_record_sync('pull', [
        'device' => (string)($tok['device'] ?? 'Litmus'),
        'since'  => $since,
        'count'  => $bundle['count'],
        'etag'   => $bundle['etag'],
    ]);
    return PluginApiResponse::json($bundle);
}, ['auth' => 'none']);

// ④ 授权双向知识协同：推送本地鹿蕊笔记到 OpenFlow 知识库 / 草稿箱 / MFlow（需 content.draft）
PluginSystem::register_api_route($PID, 'POST', 'knowledge/push', function (array $req) use ($PID) {
    $auth = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? '');
    $pat = str_starts_with($auth, 'Bearer ') ? trim(substr($auth, 7)) : '';
    $tok = FamilyBridge::verifyClientToken($PID, $pat, 'content.draft');
    if (!$tok) return PluginApiResponse::error('缺少 content.draft 授权凭据', 401);

    $r = litmus_push_note((array)($req['body'] ?? []), (string)($tok['device'] ?? 'Litmus'));
    if (empty($r['ok'])) return PluginApiResponse::error((string)($r['error'] ?? '同步失败'), 422);
    return PluginApiResponse::json($r);
}, ['auth' => 'none']);

PluginSystem::register_mcp_tool(
    $PID,
    'litmus_sync_summary',
    '查看本地鹿蕊 Litmus 与 OpenFlow 之间的双向知识/草稿同步记录与开放素材计数',
    ['type' => 'object', 'properties' => ['limit' => ['type' => 'integer']]],
    function (array $args): array {
        $lim = max(1, min(50, (int)($args['limit'] ?? 20)));
        $bundle = litmus_pull_bundle();
        return [
            'available_pull_count' => $bundle['count'],
            'etag'                 => $bundle['etag'],
            'recent_syncs'         => array_slice(json_read(litmus_sync_log_file()), 0, $lim),
        ];
    }
);

// ③ 后台页：生成配对码 + 管理已关联设备
PluginSystem::register_admin_page($PID, function () use ($PID): void {
    $paired = null;
    $msg = '';
    $tokenFile = DATA_DIR . '/plugins/' . $PID . '/client-tokens.json';

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        csrf_verify();
        $act = (string)($_POST['act'] ?? '');
        if ($act === 'issue_pair') {
            $actor = matrix_current_actor() ?? ['actor_type' => 'admin', 'id' => 'admin', 'role' => 'admin'];
            $paired = FamilyBridge::issuePairingCode($PID, $actor, ['admin.link', 'kb.read', 'content.draft'], 60, 'litmus');
            $msg = '已生成 60 秒一次性配对码（请立即在鹿蕊 Litmus 中打开或粘贴）。';
        } elseif ($act === 'revoke' && !empty($_POST['token_id'])) {
            $tid = (string)$_POST['token_id'];
            json_update($tokenFile, function (array $list) use ($tid): array {
                foreach ($list as $i => $t) {
                    if (is_array($t) && (string)($t['id'] ?? '') === $tid) $list[$i]['revoked'] = true;
                }
                return $list;
            });
            $msg = '已撤销该设备的关联授权。';
        }
    }

    $tokens = array_values(array_filter(json_read($tokenFile), fn($t) => is_array($t) && empty($t['revoked'])));
    $syncLogs = array_slice(json_read(litmus_sync_log_file()), 0, 20);
    ?>
    <h1>鹿蕊 Litmus · 本地知识与内容双向协同</h1>
    <p class="sub">通过 60 秒配对码绑定后，支持用户授权的双向知识协同：拉取 OpenFlow 素材/文章/剪藏（<code>GET knowledge/pull</code>），并将本地 Markdown 笔记推送回 OpenFlow 知识库、草稿箱与 MFlow 看板（<code>POST knowledge/push</code>）。</p>
    <?php if ($msg): ?><?=msg('success', $msg)?><?php endif; ?>

    <div class="card">
      <h2>1. 一键生成关联配对码</h2>
      <form method="post">
        <?= csrf_field() ?>
        <input type="hidden" name="act" value="issue_pair">
        <button type="submit" class="btn btn-primary">生成 60 秒配对码</button>
      </form>
      <?php if ($paired): ?>
      <div style="margin-top:14px;padding:14px;border:1px solid var(--accent);border-radius:10px;background:var(--surface-2)">
        <div class="text-sm text-muted">配对码（60 秒内有效、用后即焚）：</div>
        <div class="mono" style="font-size:15px;font-weight:700;user-select:all;margin:6px 0"><?=htmlspecialchars($paired['code'])?></div>
        <?php if (!empty($paired['deep_link'])): ?>
        <div style="margin-top:8px">
          <a class="btn btn-primary btn-sm" href="<?=htmlspecialchars($paired['deep_link'])?>">在鹿蕊 Litmus 中打开关联 →</a>
        </div>
        <?php endif; ?>
      </div>
      <?php endif; ?>
    </div>

    <div class="card">
      <h2>2. 已关联的鹿蕊设备（<?=count($tokens)?>）</h2>
      <?php if (!$tokens): ?>
      <?=empty_state('尚未关联任何鹿蕊客户端', '点击上方「生成 60 秒配对码」，在鹿蕊客户端中一键关联当前 OpenFlow 后台。', '生成配对码', '/plugin-admin/connector-litmus')?>
      <?php else: ?>
      <table>
        <thead><tr><th>设备名称</th><th>关联账号</th><th>权限范围</th><th>绑定时间</th><th>操作</th></tr></thead>
        <tbody>
          <?php foreach ($tokens as $t): ?>
          <tr>
            <td><strong><?=htmlspecialchars((string)($t['device'] ?? 'Litmus'))?></strong></td>
            <td class="mono"><?=htmlspecialchars((string)($t['actor']['id'] ?? ''))?></td>
            <td class="mono text-sm"><?=htmlspecialchars(implode(', ', (array)($t['scopes'] ?? [])))?></td>
            <td class="text-sm text-muted"><?=htmlspecialchars((string)($t['created_at'] ?? ''))?></td>
            <td>
              <form method="post" style="display:inline" data-confirm="撤销该鹿蕊设备的关联授权？">
                <?= csrf_field() ?>
                <input type="hidden" name="act" value="revoke">
                <input type="hidden" name="token_id" value="<?=htmlspecialchars((string)($t['id'] ?? ''))?>">
                <button class="btn btn-danger btn-sm">撤销</button>
              </form>
            </td>
          </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
      <?php endif; ?>
    </div>

    <div class="card">
      <h2>3. 双向知识协同记录（<?=count($syncLogs)?>）</h2>
      <?php if (!$syncLogs): ?>
      <p class="text-sm text-muted">暂无同步记录。客户端可使用 <code>GET /api/plugin/connector-litmus/knowledge/pull</code>（<code>kb.read</code>）与 <code>POST /api/plugin/connector-litmus/knowledge/push</code>（<code>content.draft</code>）开展双向协同。</p>
      <?php else: ?>
      <table>
        <thead><tr><th>方向</th><th>设备</th><th>详情</th><th>时间</th></tr></thead>
        <tbody>
          <?php foreach ($syncLogs as $lg): ?>
          <tr>
            <td><span class="badge <?=($lg['direction'] ?? '') === 'push' ? 'badge-green' : 'badge-gray'?>"><?=($lg['direction'] ?? '') === 'push' ? 'Litmus → OpenFlow' : 'OpenFlow → Litmus'?></span></td>
            <td><?=htmlspecialchars((string)($lg['device'] ?? 'Litmus'))?></td>
            <td class="text-sm"><?=htmlspecialchars((string)($lg['title'] ?? ('拉取 ' . (int)($lg['count'] ?? 0) . ' 条 · ETag ' . (string)($lg['etag'] ?? ''))))?></td>
            <td class="text-sm text-muted"><?=htmlspecialchars((string)($lg['at'] ?? ''))?></td>
          </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
      <?php endif; ?>
    </div>
    <?php
});
