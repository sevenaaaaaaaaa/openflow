<?php
declare(strict_types=1);
/**
 * 风媒 MFlow · GEO 内容工厂插件 v1.0（Platform v3 · runtime: service）
 *
 * 核心闭环：
 *  1. 订阅 EventBus 的 clip.captured（零真剪藏）与 insight.high_priority（inFlow 高优洞察），自动沉淀进 GEO 选题队列
 *  2. 提供 draft-ingest 端点：把 MFlow 三轮质检通过的多语文章写入 OpenFlow articles/index.json（强制 status=draft，绝不绕过人工发布闸门），
 *     并广播 content.draft.created 触发 LinkTo 签名预览与一键审批发布
 *  3. 接管 geo_content 能力槽（priority=50），挂入 触达 Touch → 内容生产，支持内嵌 MFlow 车间画布
 *  4. 注册 MCP 工具 mflow_queue_topic，允许 Agent 直接向 GEO 产线投喂选题
 */
if (!class_exists('PluginSystem')) return;

require_once __DIR__ . '/../../lib/FamilyBridge.php';
require_once __DIR__ . '/../../lib/EventBus.php';
require_once __DIR__ . '/../../lib/CapabilityProvider.php';

$PID = 'mflow-geo';

function mflow_topics_file(): string {
    return DATA_DIR . '/plugins/mflow-geo/topic-queue.json';
}

/**
 * 幂等入队一条 GEO 选题
 *
 * @return array{ok:bool,deduped?:bool,topic?:array<string,mixed>,error?:string}
 */
function mflow_enqueue_topic(array $in): array {
    $title = trim((string)($in['title'] ?? ''));
    if ($title === '') return ['ok' => false, 'error' => '缺少选题 title'];
    $source = trim((string)($in['source'] ?? 'manual'));
    $sourceId = trim((string)($in['source_id'] ?? ''));
    $topicId = 'geo_' . substr(hash('sha256', ($sourceId !== '' ? $source . ':' . $sourceId : $title)), 0, 12);

    $rec = [
        'id'         => $topicId,
        'title'      => $title,
        'url'        => trim((string)($in['url'] ?? '')),
        'excerpt'    => mb_substr(trim((string)($in['excerpt'] ?? $in['summary'] ?? '')), 0, 600),
        'source'     => $source,
        'source_id'  => $sourceId,
        'languages'  => is_array($in['languages'] ?? null) ? array_values($in['languages']) : ['zh', 'en'],
        'priority'   => trim((string)($in['priority'] ?? 'normal')),
        'status'     => 'queued',   // queued | processing | drafted | archived
        'created_at' => date('c'),
    ];

    $deduped = false;
    json_update(mflow_topics_file(), function (array $list) use ($rec, &$deduped): array {
        foreach ($list as $i => $item) {
            if (is_array($item) && (string)($item['id'] ?? '') === $rec['id']) {
                $deduped = true;
                return $list;
            }
        }
        array_unshift($list, $rec);
        return array_slice($list, 0, 300);
    });

    if (!$deduped) {
        EventBus::publish('geo.topic.queued', $rec, 'plugin:mflow-geo', 'mflow_topic:' . $topicId);
    }

    return ['ok' => true, 'deduped' => $deduped, 'topic' => $rec];
}

/**
 * 接收 MFlow 产出的多语草稿写入 OpenFlow 草稿箱并触发 LinkTo 审批
 *
 * @return array{ok:bool,article_id?:string,status?:string,error?:string}
 */
function mflow_ingest_draft(array $in): array {
    $title = trim((string)($in['title'] ?? ''));
    $content = (string)($in['content'] ?? '');
    if ($title === '' || trim($content) === '') {
        return ['ok' => false, 'error' => '需要提供 title 与 content'];
    }
    $lang = preg_replace('/[^a-z0-9_-]/i', '', strtolower((string)($in['lang'] ?? 'zh')));
    if ($lang === '') $lang = 'zh';
    $topicId = trim((string)($in['topic_id'] ?? ''));
    $qaScore = (int)($in['qa_score'] ?? 0);

    $articleId = 'art_mf_' . substr(hash('sha256', ($topicId !== '' ? $topicId : $title) . ':' . $lang), 0, 10);
    $slugBase = preg_replace('/[^a-z0-9-]+/i', '-', strtolower((string)($in['slug'] ?? ('geo-' . $lang . '-' . substr($articleId, 7)))));
    $slug = trim((string)$slugBase, '-') ?: ('geo-' . substr($articleId, 7));

    // 硬边界：所有 GEO 产出入库状态一律锁定 draft，必须经人工或 LinkTo 审批后才发布
    $art = [
        'id'         => $articleId,
        'title'      => $title,
        'slug'       => $slug,
        'content'    => $content,
        'status'     => 'draft',
        'source'     => 'mflow-geo',
        'lang'       => $lang,
        'topic_id'   => $topicId,
        'qa_score'   => $qaScore,
        'tags'       => array_values(array_unique(array_merge(['GEO', 'MFlow', $lang], is_array($in['tags'] ?? null) ? $in['tags'] : []))),
        'created_at' => date('Y-m-d H:i:s'),
        'updated_at' => date('Y-m-d H:i:s'),
    ];

    json_update(DATA_DIR . '/articles/index.json', function (array $arts) use ($art): array {
        foreach ($arts as $i => $a) {
            if (is_array($a) && (string)($a['id'] ?? '') === $art['id']) {
                // 不覆盖已发布文章的 published 状态，仅更新草稿
                $prevStatus = (string)($a['status'] ?? 'draft');
                $arts[$i] = array_merge($a, $art, ['status' => $prevStatus === 'published' ? 'published' : 'draft']);
                return $arts;
            }
        }
        array_unshift($arts, $art);
        return $arts;
    });

    // 若关联了选题，回写选题状态为 drafted
    if ($topicId !== '') {
        json_update(mflow_topics_file(), function (array $list) use ($topicId, $articleId): array {
            foreach ($list as $i => $item) {
                if (is_array($item) && (string)($item['id'] ?? '') === $topicId) {
                    $list[$i]['status'] = 'drafted';
                    $list[$i]['article_id'] = $articleId;
                    break;
                }
            }
            return $list;
        });
    }

    EventBus::publish('content.draft.created', [
        'article_id' => $articleId,
        'title'      => $title,
        'content'    => $content,
        'lang'       => $lang,
        'qa_score'   => $qaScore,
        'source'     => 'mflow-geo',
    ], 'plugin:mflow-geo', 'mf_draft:' . $articleId);

    return ['ok' => true, 'article_id' => $articleId, 'status' => 'draft'];
}

// ── 侧边栏挂载：触达 Touch → 内容生产 ──
PluginSystem::register_admin_menu([
    'id'    => $PID,
    'label' => '风媒 GEO 工厂',
    'area'  => 'touch',
    'group' => '内容生产',
    'badge' => 'Flow',
    'sort'  => 30,
]);

// ── 接管 geo_content 能力槽（priority=50）──
CapabilityProvider::register('geo_content', $PID, function (string $action, array $payload) use ($PID): array {
    $cfg = FamilyBridge::config($PID);
    if ($action === 'queue_topic') return mflow_enqueue_topic($payload);
    if ($action === 'list_topics') return ['ok' => true, 'data' => json_read(mflow_topics_file())];
    if ($action === 'ingest_draft') return mflow_ingest_draft($payload);
    if ($action === 'health') {
        $h = FamilyBridge::health($PID, ['health' => '/health', 'default_upstream' => (string)($cfg['upstream'] ?? '')]);
        if (!$h['ok']) return ['fallback' => true, 'error' => $h['detail']];
        return ['ok' => true, 'data' => $h];
    }
    return ['ok' => false, 'error' => '未知 geo_content 动作: ' . $action];
}, 50);

// ── EventBus 订阅：零真剪藏 + inFlow 高优洞察自动喂料 ──
EventBus::subscribe('clip.captured', function (array $ev): void {
    $d = is_array($ev['data'] ?? null) ? $ev['data'] : [];
    if (!empty($d['title'])) {
        mflow_enqueue_topic([
            'title'     => (string)$d['title'],
            'url'       => (string)($d['url'] ?? ''),
            'excerpt'   => (string)($d['excerpt'] ?? ''),
            'source'    => 'zerozen_clip',
            'source_id' => (string)($d['id'] ?? ''),
            'priority'  => 'normal',
        ]);
    }
}, 'mflow-geo');

EventBus::subscribe('insight.high_priority', function (array $ev): void {
    $d = is_array($ev['data'] ?? null) ? $ev['data'] : [];
    if (!empty($d['title'])) {
        mflow_enqueue_topic([
            'title'     => (string)$d['title'],
            'excerpt'   => (string)($d['recommended_action'] ?? ''),
            'source'    => 'inflow_insight',
            'source_id' => (string)($d['insight_id'] ?? $d['action_id'] ?? ''),
            'priority'  => (string)($d['severity'] ?? 'high'),
        ]);
    }
}, 'mflow-geo');

// ── 鉴权助手：后台登录或 Bearer MFLOW_API_TOKEN ──
$mflowAuth = static function () use ($PID): bool {
    if (function_exists('is_logged_in') && is_logged_in()) return true;
    $cfg = FamilyBridge::config($PID);
    $tok = (string)($cfg['api_token'] ?? $cfg['secret'] ?? '');
    if ($tok === '') return false;
    $hdr = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? '');
    $bearer = str_starts_with($hdr, 'Bearer ') ? trim(substr($hdr, 7)) : '';
    return $bearer !== '' && hash_equals($tok, $bearer);
};

// ── API 端点 ──
PluginSystem::register_api_route($PID, 'GET', 'health', function () use ($PID) {
    return PluginApiResponse::json(FamilyBridge::health($PID, ['health' => '/health'], true));
}, ['auth' => 'admin']);

PluginSystem::register_api_route($PID, 'POST', 'queue-topic', function (array $req) use ($mflowAuth) {
    if (!$mflowAuth()) return PluginApiResponse::error('鉴权失败', 401);
    $r = mflow_enqueue_topic((array)($req['body'] ?? []));
    return !empty($r['ok']) ? PluginApiResponse::json($r) : PluginApiResponse::error((string)($r['error'] ?? '入队失败'), 422);
}, ['auth' => 'none']);

PluginSystem::register_api_route($PID, 'POST', 'draft-ingest', function (array $req) use ($mflowAuth) {
    if (!$mflowAuth()) return PluginApiResponse::error('鉴权失败', 401);
    $r = mflow_ingest_draft((array)($req['body'] ?? []));
    return !empty($r['ok']) ? PluginApiResponse::json($r) : PluginApiResponse::error((string)($r['error'] ?? '导入草稿失败'), 422);
}, ['auth' => 'none']);

// ── MCP 工具：向 GEO 产线投喂选题 ──
PluginSystem::register_mcp_tool(
    $PID,
    'mflow_queue_topic',
    '向风媒 MFlow GEO 内容工厂投喂一条新选题（支持指定输出语种，如 zh/en/ja）',
    [
        'type'       => 'object',
        'required'   => ['title'],
        'properties' => [
            'title'     => ['type' => 'string', 'description' => '选题标题'],
            'url'       => ['type' => 'string', 'description' => '可选：参考来源链接'],
            'excerpt'   => ['type' => 'string', 'description' => '可选：背景摘要'],
            'languages' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => '目标语言数组，默认 ["zh","en"]'],
        ],
    ],
    fn(array $args): array => mflow_enqueue_topic(array_merge($args, ['source' => 'mcp']))
);

// ── 后台三页签管理壳 ──
PluginSystem::register_admin_page($PID, function () use ($PID): void {
    $cfg = FamilyBridge::config($PID);
    $msg = '';
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        csrf_verify();
        $act = (string)($_POST['action'] ?? 'save_config');
        if ($act === 'add_topic') {
            $r = mflow_enqueue_topic([
                'title'   => (string)($_POST['title'] ?? ''),
                'url'     => (string)($_POST['url'] ?? ''),
                'excerpt' => (string)($_POST['excerpt'] ?? ''),
                'source'  => 'admin',
            ]);
            $msg = !empty($r['ok']) ? '选题已加入 GEO 产线队列。' : ('入队失败：' . (string)($r['error'] ?? ''));
        } else {
            $cfg = [
                'upstream'  => rtrim(trim((string)($_POST['upstream'] ?? '')), '/'),
                'embed_url' => trim((string)($_POST['embed_url'] ?? '/p/mflow/')),
                'api_token' => trim((string)($_POST['api_token'] ?? '')),
            ];
            FamilyBridge::saveConfig($PID, $cfg);
            $msg = '风媒 MFlow 配置已保存。';
        }
    }

    $tab = (string)($_GET['tab'] ?? 'topics');
    $topics = json_read(mflow_topics_file());
    $health = FamilyBridge::health($PID, ['health' => '/health']);
    $embedUrl = (string)($cfg['embed_url'] ?? '/p/mflow/');
    ?>
    <h1>风媒 MFlow · GEO 内容工厂</h1>
    <p class="sub">接管 <code>geo_content</code> 能力槽：自动汇集零真剪藏与 inFlow 洞察为选题，多语成稿一律先入草稿箱并经 <strong>LinkTo</strong> 人工审批后发布。</p>
    <?php if ($msg): ?><?=msg('success', $msg)?><?php endif; ?>

    <div class="flex gap-2 mb-4">
      <a class="btn <?=$tab === 'topics' ? 'btn-primary' : 'btn-ghost'?>" href="/admin/plugin-page?id=<?=$PID?>&tab=topics">选题与审批闸门 (<?=count($topics)?>)</a>
      <a class="btn <?=$tab === 'workshop' ? 'btn-primary' : 'btn-ghost'?>" href="/admin/plugin-page?id=<?=$PID?>&tab=workshop">GEO 产线车间</a>
      <a class="btn <?=$tab === 'config' ? 'btn-primary' : 'btn-ghost'?>" href="/admin/plugin-page?id=<?=$PID?>&tab=config">引擎配置（<?=$health['ok'] ? '在线' : '待连接'?>）</a>
    </div>

    <?php if ($tab === 'workshop'): ?>
      <?=FamilyBridge::renderEmbeddedHost($PID, $embedUrl, ['height' => '740px', 'title' => '风媒 MFlow 产线车间'])?>
    <?php elseif ($tab === 'config'): ?>
      <div class="card">
        <h2>MFlow Sidecar 配置</h2>
        <form method="post">
          <?=csrf_field()?>
          <input type="hidden" name="action" value="save_config">
          <div class="field"><label>上游服务地址</label><input name="upstream" value="<?=htmlspecialchars((string)($cfg['upstream'] ?? ''))?>" placeholder="http://127.0.0.1:8088"></div>
          <div class="field"><label>后台内嵌路径（Caddy 网关）</label><input name="embed_url" value="<?=htmlspecialchars($embedUrl)?>" placeholder="/p/mflow/"></div>
          <div class="field"><label>API Token（MFLOW_API_TOKEN）</label><input type="password" name="api_token" value="<?=htmlspecialchars((string)($cfg['api_token'] ?? ''))?>"></div>
          <button class="btn btn-primary">保存配置</button>
        </form>
      </div>
    <?php else: ?>
      <div class="card">
        <h2>手动投喂 GEO 选题</h2>
        <form method="post">
          <?=csrf_field()?>
          <input type="hidden" name="action" value="add_topic">
          <div class="field"><label>选题标题</label><input name="title" required placeholder="例如：2026 独立站 GEO 实体优化实操清单"></div>
          <div class="field"><label>参考链接（可选）</label><input name="url" placeholder="https://..."></div>
          <div class="field"><label>摘要要点（可选）</label><textarea name="excerpt" rows="2"></textarea></div>
          <button class="btn btn-primary">加入选题队列</button>
        </form>
      </div>

      <div class="card">
        <h2>待生产 / 已入稿选题队列（<?=count($topics)?>）</h2>
        <?php if (!$topics): ?>
          <?=empty_state('暂无 GEO 选题', '开启零真网页剪藏或 inFlow 情报推送后，新素材会自动进入此处排队，也可在上方手动录入。', '前往配置 MFlow 引擎', '/admin/plugin-page?id=' . $PID . '&tab=config')?>
        <?php else: ?>
          <table>
            <thead><tr><th>状态</th><th>选题标题</th><th>来源</th><th>语种</th><th>入队时间</th></tr></thead>
            <tbody>
              <?php foreach (array_slice($topics, 0, 100) as $t): ?>
              <tr>
                <td><span class="badge"><?=htmlspecialchars((string)($t['status'] ?? 'queued'))?></span></td>
                <td><?=htmlspecialchars((string)($t['title'] ?? ''))?></td>
                <td><?=htmlspecialchars((string)($t['source'] ?? ''))?></td>
                <td><?=htmlspecialchars(implode(',', (array)($t['languages'] ?? ['zh'])))?></td>
                <td><?=htmlspecialchars(substr((string)($t['created_at'] ?? ''), 0, 19))?></td>
              </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        <?php endif; ?>
      </div>
    <?php endif; ?>
    <?php
});
