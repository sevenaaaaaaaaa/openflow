<?php
declare(strict_types=1);
/**
 * 风媒 MFlow · 原生内容工厂（Platform v3 · Batch 1 整合版）
 *
 * 架构定调（已拍板）：
 *  1. 放弃内置弱 Agent 自造轮子 → 向任意强外部 Agent（Claude Code / Codex / Cursor / MCP 客户端）
 *     开放全量标准 REST API + 7 个 MCP 工具：读内容全景（文章/语种/分类/14天排期空档/衰减旧文）、
 *     认领选题、回填多语草稿（强制锁定 draft 人工发布闸门）与质检（≤3 轮熔断）。
 *  2. 后台 `/plugin-admin/mflow-geo` 全原生提供 Trello 拖拽看板 + 发布排期日历拖拽改日期 + 分类即改即存，
 *     双向同步 SQLite `mf_tasks` 与 OpenFlow 真实文章，并支持把拖拽改排期/分类权限开放给指定协同角色。
 */
if (!class_exists('PluginSystem')) return;

require_once __DIR__ . '/../../lib/FamilyBridge.php';
require_once __DIR__ . '/../../lib/EventBus.php';
require_once __DIR__ . '/../../lib/CapabilityProvider.php';
require_once __DIR__ . '/../../lib/MFlowFactory.php';
require_once __DIR__ . '/../../lib/ProjectProfiles.php';
require_once __DIR__ . '/../../lib/SanityBridge.php';

$PID = 'mflow-geo';

/** @deprecated 兼容旧读取方，权威生产队列已收编至 SQLite mf_tasks */
function mflow_topics_file(): string {
    return DATA_DIR . '/plugins/mflow-geo/topic-queue.json';
}

// 启动时一次性幂等收编旧 topic-queue.json 进 SQLite mf_tasks
try {
    mflow_migrate_legacy_topics(mflow_topics_file());
} catch (\Throwable $e) {}

/**
 * 校验当前登录用户是否具备 MFlow 看板/日历拖拽协同权限
 */
function mflow_can_collaborate(): bool {
    if (!function_exists('is_logged_in') || !is_logged_in()) return false;
    $role = (string)($_SESSION['admin_role'] ?? '');
    if ($role === 'admin') return true;
    $cfg = FamilyBridge::config('mflow-geo');
    $allowedRoles = is_array($cfg['collaborator_roles'] ?? null)
        ? array_map('strval', $cfg['collaborator_roles'])
        : ['admin', 'marketing', 'editor'];
    if ($role !== '' && in_array($role, $allowedRoles, true)) return true;
    return function_exists('has_perm') && (has_perm('articles') || has_perm('tasks'));
}

/**
 * 幂等入队一条 GEO 选题（SQLite mf_tasks 为唯一真源 + 兼容镜像 topic-queue.json）
 *
 * @param array<string,mixed> $in
 * @return array{ok:bool,deduped?:bool,topic?:array<string,mixed>,error?:string}
 */
function mflow_enqueue_topic(array $in): array {
    $res = mflow_task_upsert(array_merge($in, [
        'excerpt' => (string)($in['excerpt'] ?? $in['summary'] ?? ''),
    ]));
    if (empty($res['ok']) || empty($res['task'])) {
        return ['ok' => false, 'error' => (string)($res['error'] ?? '入队失败')];
    }
    $task = $res['task'];
    $deduped = !empty($res['deduped']);

    // 过渡兼容镜像：写回 topic-queue.json 供旧脚本/契约测试读取
    $rec = [
        'id'             => (string)$task['id'],
        'title'          => (string)$task['title'],
        'url'            => (string)$task['url'],
        'excerpt'        => (string)$task['excerpt'],
        'source'         => (string)$task['source'],
        'source_id'      => (string)$task['source_id'],
        'languages'      => (array)$task['languages'],
        'category'       => (string)$task['category'],
        'scheduled_date' => (string)$task['scheduled_date'],
        'priority'       => (string)$task['priority'],
        'status'         => (string)$task['stage'],
        'created_at'     => (string)$task['created_at'],
    ];
    try {
        json_update(mflow_topics_file(), function (array $list) use ($rec): array {
            foreach ($list as $i => $item) {
                if (is_array($item) && (string)($item['id'] ?? '') === $rec['id']) {
                    $list[$i] = array_merge($item, $rec);
                    return $list;
                }
            }
            array_unshift($list, $rec);
            return array_slice($list, 0, 300);
        });
    } catch (\Throwable $e) {}

    if (!$deduped) {
        EventBus::publish('geo.topic.queued', $rec, 'plugin:mflow-geo', 'mflow_topic:' . $rec['id']);
    }

    return ['ok' => true, 'deduped' => $deduped, 'topic' => $rec];
}

/**
 * 接收外部 Agent / MFlow 产出的多语草稿写入 OpenFlow 草稿箱并触发 LinkTo 审批
 *
 * @param array<string,mixed> $in
 * @return array{ok:bool,article_id?:string,status?:string,task_id?:string,error?:string}
 */
function mflow_ingest_draft(array $in): array {
    $title = trim((string)($in['title'] ?? ''));
    $content = (string)($in['content'] ?? '');
    if ($title === '' || trim($content) === '') {
        return ['ok' => false, 'error' => '需要提供 title 与 content'];
    }
    $lang = preg_replace('/[^a-z0-9_-]/i', '', strtolower((string)($in['lang'] ?? 'zh')));
    if (!is_string($lang) || $lang === '') $lang = 'zh';
    $topicId = trim((string)($in['topic_id'] ?? $in['task_id'] ?? ''));
    $qaScore = max(0, min(100, (int)($in['qa_score'] ?? 0)));
    $category = trim((string)($in['category'] ?? ''));
    $schedDate = trim((string)($in['scheduled_date'] ?? ''));

    $articleId = 'art_mf_' . substr(hash('sha256', ($topicId !== '' ? $topicId : $title) . ':' . $lang), 0, 10);
    $slugBase = preg_replace('/[^a-z0-9-]+/i', '-', strtolower((string)($in['slug'] ?? ('geo-' . $lang . '-' . substr($articleId, 7)))));
    $slug = trim((string)$slugBase, '-') ?: ('geo-' . substr($articleId, 7));

    // 硬边界：所有外部 Agent / GEO 产出入库状态一律锁定 draft，必须经人工或 LinkTo 审批后才发布
    $art = [
        'id'         => $articleId,
        'title'      => $title,
        'slug'       => $slug,
        'content'    => $content,
        'status'     => 'draft',
        'source'     => 'mflow-geo',
        'lang'       => $lang,
        'category'   => $category,
        'topic_id'   => $topicId,
        'qa_score'   => $qaScore,
        'tags'       => array_values(array_unique(array_merge(['GEO', 'MFlow', $lang], is_array($in['tags'] ?? null) ? $in['tags'] : []))),
        'created_at' => date('Y-m-d H:i:s'),
        'updated_at' => date('Y-m-d H:i:s'),
    ];
    if ($schedDate !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $schedDate)) {
        $art['publish_at'] = $schedDate . ' 09:00:00';
    }

    json_update(DATA_DIR . '/articles/index.json', function (array $arts) use ($art): array {
        foreach ($arts as $i => $a) {
            if (is_array($a) && (string)($a['id'] ?? '') === $art['id']) {
                $prevStatus = (string)($a['status'] ?? 'draft');
                $arts[$i] = array_merge($a, $art, ['status' => $prevStatus === 'published' ? 'published' : 'draft']);
                return $arts;
            }
        }
        array_unshift($arts, $art);
        return $arts;
    });

    // 同步推进 SQLite mf_tasks（关联 article_id 并推进至 qa_review）
    if ($topicId !== '') {
        $existingTask = mflow_task_get($topicId);
        if ($existingTask) {
            $patch = ['article_id' => $articleId, 'stage' => 'qa_review'];
            if ($category !== '') $patch['category'] = $category;
            if ($schedDate !== '') $patch['scheduled_date'] = $schedDate;
            mflow_task_move($topicId, $patch, 'agent:draft-ingest');
            if ($qaScore > 0) {
                Database::execute("UPDATE mf_tasks SET qa_score = ? WHERE id = ?", [$qaScore, $topicId]);
            }
        }
        // 兼容镜像回写
        try {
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
        } catch (\Throwable $e) {}
    } else {
        // 无 topic_id 时也自动建一条看板任务，方便运营在看板/日历上拖拽排期
        $created = mflow_task_upsert([
            'title'          => $title,
            'stage'          => 'qa_review',
            'category'       => $category,
            'scheduled_date' => $schedDate,
            'languages'      => [$lang],
            'article_id'     => $articleId,
            'qa_score'       => $qaScore,
            'source'         => 'external_agent',
            'source_id'      => $articleId,
        ]);
        $topicId = (string)($created['task']['id'] ?? '');
    }

    EventBus::publish('content.draft.created', [
        'article_id' => $articleId,
        'task_id'    => $topicId,
        'title'      => $title,
        'content'    => $content,
        'lang'       => $lang,
        'qa_score'   => $qaScore,
        'source'     => 'mflow-geo',
    ], 'plugin:mflow-geo', 'mf_draft:' . $articleId);

    return ['ok' => true, 'article_id' => $articleId, 'task_id' => $topicId, 'status' => 'draft'];
}

// ── 侧边栏挂载：已原生融合进「内容中心 / 内容生产」（不再单独列为「扩展能力」）──
PluginSystem::register_admin_menu([
    'id'          => $PID,
    'label'       => '风媒内容与分发',
    'href'        => '/content-hub?tab=mflow',
    'area'        => 'touch',
    'group'       => '内容生产',
    'badge'       => 'Flow',
    'merged_into' => 'content-hub',
    'sort'        => 30,
]);

// ── 接管 geo_content 能力槽（priority=50）──
CapabilityProvider::register('geo_content', $PID, function (string $action, array $payload) use ($PID): array {
    $cfg = FamilyBridge::config($PID);
    if ($action === 'queue_topic') return mflow_enqueue_topic($payload);
    if ($action === 'list_topics') return ['ok' => true, 'data' => mflow_task_list($payload)];
    if ($action === 'ingest_draft') return mflow_ingest_draft($payload);
    if ($action === 'snapshot') return mflow_content_snapshot($payload);
    if ($action === 'task_move') return mflow_task_move((string)($payload['id'] ?? ''), $payload, (string)($payload['actor'] ?? 'agent:capability'));
    if ($action === 'health') {
        $h = FamilyBridge::health($PID, ['health' => '/health', 'default_upstream' => (string)($cfg['upstream'] ?? '')]);
        if (!$h['ok']) return ['fallback' => true, 'error' => $h['detail']];
        return ['ok' => true, 'data' => $h];
    }
    return ['ok' => false, 'error' => '未知 geo_content 动作: ' . $action];
}, 50);

// ── EventBus 订阅：零真剪藏 + inFlow 高优洞察自动喂料进看板选题池 ──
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

// ── 统一鉴权：区分「后台授权协作者」与「Bearer 外部 Agent」──
// 后台会话调用写接口同样必须带 CSRF Token；Bearer 外部 Agent 不受影响。
function mflow_auth_deny(): PluginApiResponse {
    if (($GLOBALS['mflow_auth_error'] ?? '') === 'csrf') {
        return PluginApiResponse::error('CSRF 验证失败，请刷新页面重试。', 403);
    }
    return PluginApiResponse::error('鉴权失败', 401);
}
$mflowResolveActor = static function () use ($PID): ?string {
    $GLOBALS['mflow_auth_error'] = '';
    $cfg = FamilyBridge::config($PID);
    $tok = (string)($cfg['api_token'] ?? $cfg['secret'] ?? '');
    $hdr = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? '');
    $bearer = str_starts_with($hdr, 'Bearer ') ? trim(substr($hdr, 7)) : '';
    if ($tok !== '' && $bearer !== '' && hash_equals($tok, $bearer)) {
        $agentName = preg_replace('/[^a-z0-9_.:-]/i', '', (string)($_SERVER['HTTP_X_AGENT_NAME'] ?? 'external'));
        return 'agent:' . ($agentName !== '' ? $agentName : 'external');
    }
    if (mflow_can_collaborate()) {
        $method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        if (!in_array($method, ['GET', 'HEAD', 'OPTIONS'], true) && !PluginSystem::csrf_request_valid()) {
            $GLOBALS['mflow_auth_error'] = 'csrf';
            return null;
        }
        return 'user:' . (string)($_SESSION['admin_user'] ?? 'editor');
    }
    return null;
};

// ── 开放外部 Agent 与看板拖拽的 REST API 端点 ──
PluginSystem::register_api_route($PID, 'GET', 'health', function () use ($PID) {
    return PluginApiResponse::json(FamilyBridge::health($PID, ['health' => '/health'], true));
}, ['auth' => 'admin']);

PluginSystem::register_api_route($PID, 'GET', 'snapshot', function () use ($mflowResolveActor) {
    if ($mflowResolveActor() === null) return mflow_auth_deny();
    return PluginApiResponse::json(mflow_content_snapshot([
        'decay_days'   => (int)($_GET['decay_days'] ?? 90),
        'gap_days'     => (int)($_GET['gap_days'] ?? 14),
        'recent_limit' => (int)($_GET['recent_limit'] ?? 30),
    ]));
}, ['auth' => 'none']);

PluginSystem::register_api_route($PID, 'GET', 'tasks', function () use ($mflowResolveActor) {
    if ($mflowResolveActor() === null) return mflow_auth_deny();
    $tasks = mflow_task_list([
        'stage'          => (string)($_GET['stage'] ?? ''),
        'category'       => (string)($_GET['category'] ?? ''),
        'assigned_agent' => (string)($_GET['assigned_agent'] ?? ''),
        'search'         => (string)($_GET['search'] ?? ''),
    ], (int)($_GET['limit'] ?? 200));
    return PluginApiResponse::json(['count' => count($tasks), 'tasks' => $tasks]);
}, ['auth' => 'none']);

PluginSystem::register_api_route($PID, 'POST', 'queue-topic', function (array $req) use ($mflowResolveActor) {
    if ($mflowResolveActor() === null) return mflow_auth_deny();
    $r = mflow_enqueue_topic((array)($req['body'] ?? []));
    return !empty($r['ok']) ? PluginApiResponse::json($r) : PluginApiResponse::error((string)($r['error'] ?? '入队失败'), 422);
}, ['auth' => 'none']);

PluginSystem::register_api_route($PID, 'POST', 'task-move', function (array $req) use ($mflowResolveActor) {
    $actor = $mflowResolveActor();
    if ($actor === null) return mflow_auth_deny();
    $d = (array)($req['body'] ?? []);
    $id = trim((string)($d['id'] ?? ''));
    if ($id === '') return PluginApiResponse::error('缺少任务或文章 id', 422);
    $r = mflow_task_move($id, $d, $actor);
    if (empty($r['ok'])) {
        $code = ($r['error'] ?? '') === 'publish_gate_human_only' ? 403 : 422;
        return PluginApiResponse::error((string)($r['error'] ?? '更新失败'), $code);
    }
    return PluginApiResponse::json($r);
}, ['auth' => 'none']);

PluginSystem::register_api_route($PID, 'POST', 'task-claim', function (array $req) use ($mflowResolveActor) {
    $actor = $mflowResolveActor();
    if ($actor === null) return mflow_auth_deny();
    $d = (array)($req['body'] ?? []);
    $id = trim((string)($d['id'] ?? ''));
    $agent = trim((string)($d['agent'] ?? $actor));
    $r = mflow_agent_claim_task($id, $agent, !empty($d['force']));
    return !empty($r['ok']) ? PluginApiResponse::json($r) : PluginApiResponse::error((string)($r['error'] ?? '认领失败'), 409);
}, ['auth' => 'none']);

PluginSystem::register_api_route($PID, 'POST', 'task-qa', function (array $req) use ($mflowResolveActor) {
    if ($mflowResolveActor() === null) return mflow_auth_deny();
    $d = (array)($req['body'] ?? []);
    $id = trim((string)($d['id'] ?? ''));
    if ($id === '') return PluginApiResponse::error('缺少任务 id', 422);
    $r = mflow_submit_qa($id, (int)($d['score'] ?? 0), (string)($d['notes'] ?? ''), !empty($d['passed']));
    return !empty($r['ok']) ? PluginApiResponse::json($r) : PluginApiResponse::error((string)($r['error'] ?? '质检记录失败'), 422);
}, ['auth' => 'none']);

PluginSystem::register_api_route($PID, 'POST', 'draft-ingest', function (array $req) use ($mflowResolveActor) {
    if ($mflowResolveActor() === null) return mflow_auth_deny();
    $r = mflow_ingest_draft((array)($req['body'] ?? []));
    return !empty($r['ok']) ? PluginApiResponse::json($r) : PluginApiResponse::error((string)($r['error'] ?? '导入草稿失败'), 422);
}, ['auth' => 'none']);

PluginSystem::register_api_route($PID, 'GET', 'distributions', function () use ($mflowResolveActor) {
    if ($mflowResolveActor() === null) return mflow_auth_deny();
    $list = mflow_distribution_list([
        'task_id'          => (string)($_GET['task_id'] ?? ''),
        'channel'          => (string)($_GET['channel'] ?? ''),
        'audience_segment' => (string)($_GET['audience_segment'] ?? ''),
        'status'           => (string)($_GET['status'] ?? ''),
    ], (int)($_GET['limit'] ?? 100));
    return PluginApiResponse::json(['count' => count($list), 'matrix' => mflow_distribution_matrix((string)($_GET['task_id'] ?? '')), 'distributions' => $list]);
}, ['auth' => 'none']);

PluginSystem::register_api_route($PID, 'POST', 'distribution-upsert', function (array $req) use ($mflowResolveActor) {
    $actor = $mflowResolveActor();
    if ($actor === null) return mflow_auth_deny();
    $r = mflow_distribution_upsert((array)($req['body'] ?? []), $actor);
    if (empty($r['ok'])) {
        $code = ($r['error'] ?? '') === 'publish_gate_human_only' ? 403 : 422;
        return PluginApiResponse::error((string)($r['error'] ?? '保存分发变体失败'), $code);
    }
    return PluginApiResponse::json($r);
}, ['auth' => 'none']);

// ── 7 个 MCP 工具：向外部强 Agent（Claude Code / Codex / Cursor）完整开放内容生产编排 ──
PluginSystem::register_mcp_tool(
    $PID,
    'mflow_content_snapshot',
    '读取 OpenFlow 内容全景（文章数与分类/语种分布、Trello 看板各列统计、未来 14 天排期空档、衰减旧文候选）供外部 Agent 制定生产计划',
    [
        'type'       => 'object',
        'properties' => [
            'decay_days'   => ['type' => 'integer', 'description' => '旧文衰减判定天数（默认 90）'],
            'gap_days'     => ['type' => 'integer', 'description' => '排期空档扫描天数（默认 14）'],
            'recent_limit' => ['type' => 'integer', 'description' => '最近文章摘要条数（默认 30）'],
        ],
    ],
    fn(array $args): array => mflow_content_snapshot($args)
);

PluginSystem::register_mcp_tool(
    $PID,
    'mflow_queue_topic',
    '向风媒 MFlow 内容工厂看板投喂一条新选题（支持指定分类、排期日期、优先级与多语种如 zh/en/ja）',
    [
        'type'       => 'object',
        'required'   => ['title'],
        'properties' => [
            'title'          => ['type' => 'string', 'description' => '选题标题'],
            'category'       => ['type' => 'string', 'description' => '可选：OpenFlow 文章分类 key'],
            'scheduled_date' => ['type' => 'string', 'description' => '可选：目标排期日期 YYYY-MM-DD'],
            'priority'       => ['type' => 'string', 'description' => 'high / normal / low'],
            'url'            => ['type' => 'string', 'description' => '可选：参考来源链接'],
            'excerpt'        => ['type' => 'string', 'description' => '可选：背景摘要'],
            'languages'      => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => '目标语言数组，默认 ["zh","en"]'],
        ],
    ],
    fn(array $args): array => mflow_enqueue_topic(array_merge($args, ['source' => 'mcp']))
);

PluginSystem::register_mcp_tool(
    $PID,
    'mflow_list_tasks',
    '按看板列（queued/writing/qa_review/scheduled/published/decay_rework）、分类或认领 Agent 查询内容生产任务',
    [
        'type'       => 'object',
        'properties' => [
            'stage'          => ['type' => 'string'],
            'category'       => ['type' => 'string'],
            'assigned_agent' => ['type' => 'string'],
            'search'         => ['type' => 'string'],
            'limit'          => ['type' => 'integer'],
        ],
    ],
    fn(array $args): array => ['tasks' => mflow_task_list($args, (int)($args['limit'] ?? 50))]
);

PluginSystem::register_mcp_tool(
    $PID,
    'mflow_claim_task',
    '外部 Agent 认领一条选题或衰减回炉任务（状态自动推进至 writing 并标记负责人）',
    [
        'type'       => 'object',
        'required'   => ['id', 'agent'],
        'properties' => [
            'id'    => ['type' => 'string', 'description' => '任务 ID'],
            'agent' => ['type' => 'string', 'description' => '外部 Agent 标识，如 claude-code / codex'],
            'force' => ['type' => 'boolean'],
        ],
    ],
    fn(array $args): array => mflow_agent_claim_task((string)($args['id'] ?? ''), (string)($args['agent'] ?? 'mcp'), !empty($args['force']))
);

PluginSystem::register_mcp_tool(
    $PID,
    'mflow_update_task',
    '更新任务或文章的看板阶段、排期日期、分类、分发轨道或 AI 引用快照（外部 Agent 不可直接发布，须守人工发布闸门）',
    [
        'type'       => 'object',
        'required'   => ['id'],
        'properties' => [
            'id'             => ['type' => 'string', 'description' => '任务 ID 或 article:{article_id}'],
            'stage'          => ['type' => 'string'],
            'category'       => ['type' => 'string'],
            'scheduled_date' => ['type' => 'string', 'description' => 'YYYY-MM-DD'],
            'priority'       => ['type' => 'string'],
            'distribution'   => ['type' => 'object'],
            'citation'       => ['type' => 'object'],
        ],
    ],
    fn(array $args): array => mflow_task_move((string)($args['id'] ?? ''), $args, 'mcp:agent')
);

PluginSystem::register_mcp_tool(
    $PID,
    'mflow_submit_draft',
    '外部 Agent 提交多语成稿至 OpenFlow 草稿箱（强制锁定 draft，自动关联任务推入 qa_review 并触发 LinkTo 审批）',
    [
        'type'       => 'object',
        'required'   => ['title', 'content'],
        'properties' => [
            'topic_id'       => ['type' => 'string'],
            'title'          => ['type' => 'string'],
            'content'        => ['type' => 'string'],
            'lang'           => ['type' => 'string'],
            'category'       => ['type' => 'string'],
            'scheduled_date' => ['type' => 'string'],
            'qa_score'       => ['type' => 'integer'],
        ],
    ],
    fn(array $args): array => mflow_ingest_draft($args)
);

PluginSystem::register_mcp_tool(
    $PID,
    'mflow_submit_qa',
    '提交一轮内容质检分与意见（≤3 轮熔断：第 3 轮仍未通过自动熔断交由人工处理）',
    [
        'type'       => 'object',
        'required'   => ['id', 'score'],
        'properties' => [
            'id'     => ['type' => 'string'],
            'score'  => ['type' => 'integer'],
            'notes'  => ['type' => 'string'],
            'passed' => ['type' => 'boolean'],
        ],
    ],
    fn(array $args): array => mflow_submit_qa((string)($args['id'] ?? ''), (int)($args['score'] ?? 0), (string)($args['notes'] ?? ''), !empty($args['passed']))
);

PluginSystem::register_mcp_tool(
    $PID,
    'mflow_plan_distribution',
    '为内容任务按渠道（wechat/xiaohongshu/zhihu/x/linkedin/newsletter/blog/video/douyin/bilibili）与 UserLoop 受众分群规划或提交个性化改写变体、语气、CTA、UTM 与错峰排期；内容对象按 (content_type, object_id) 引用，省略时继承所属任务的对象',
    [
        'type'       => 'object',
        'required'   => ['channel'],
        'properties' => [
            'task_id'          => ['type' => 'string'],
            'article_id'       => ['type' => 'string'],
            'content_type'     => ['type' => 'string', 'description' => '内容对象类型：article / page / deck / script / download / podcast / topic / course / asset / live / cpt；省略则继承所属任务'],
            'object_id'        => ['type' => 'string', 'description' => '内容对象 id（cpt 用 "type:id" 复合键）；省略则继承所属任务'],
            'channel'          => ['type' => 'string', 'description' => 'wechat / xiaohongshu / zhihu / x / linkedin / newsletter / blog / video / douyin / bilibili'],
            'audience_segment'    => ['type' => 'string', 'description' => '目标人群分群（CDP 分群 id 或名称，全部用户传 all）'],
            'audience_segment_id' => ['type' => 'string', 'description' => 'CDP 分群 id（真源，可选；传入时自动回填关联）'],
            'tone'             => ['type' => 'string', 'description' => '渠道语气/切入角度'],
            'lang'             => ['type' => 'string'],
            'headline'         => ['type' => 'string'],
            'adapted_copy'     => ['type' => 'string'],
            'cta'              => ['type' => 'string'],
            'scheduled_date'   => ['type' => 'string', 'description' => 'YYYY-MM-DD 错峰分发日期'],
            'status'           => ['type' => 'string', 'description' => 'planned / ready / scheduled（外部 Agent 不可直接标 published）'],
        ],
    ],
    fn(array $args): array => mflow_distribution_upsert($args, 'mcp:agent')
);

PluginSystem::register_mcp_tool(
    $PID,
    'mflow_list_distributions',
    '查询多渠道个性化分发覆盖矩阵与各受众分群变体清单（识别缺失渠道/人群缺口）',
    [
        'type'       => 'object',
        'properties' => [
            'task_id'          => ['type' => 'string'],
            'channel'          => ['type' => 'string'],
            'audience_segment'    => ['type' => 'string'],
            'audience_segment_id' => ['type' => 'string'],
            'status'           => ['type' => 'string'],
            'content_type'     => ['type' => 'string'],
            'object_id'        => ['type' => 'string'],
            'project_id'       => ['type' => 'string'],
        ],
    ],
    fn(array $args): array => [
        'matrix'        => mflow_distribution_matrix((string)($args['task_id'] ?? ''), isset($args['project_id']) ? (string)$args['project_id'] : null),
        'distributions' => mflow_distribution_list($args, 100),
    ]
);

PluginSystem::register_mcp_tool(
    $PID,
    'mflow_record_distribution_metrics',
    '回写单条分发记录的真实效果指标（visits / opens / clicks / leads / conversions / impressions / reads / likes / shares / revenue）或触发站内 UTM 效果聚合同步',
    [
        'type'       => 'object',
        'properties' => [
            'id'          => ['type' => 'string', 'description' => '分发记录 id（省略且 sync=true 时全量按 UTM 同步）'],
            'sync'        => ['type' => 'boolean', 'description' => '是否按 utm_campaign 聚合站内 events 与 mail_stats 回写'],
            'visits'      => ['type' => 'integer'],
            'opens'       => ['type' => 'integer'],
            'clicks'      => ['type' => 'integer'],
            'leads'       => ['type' => 'integer'],
            'conversions' => ['type' => 'integer'],
            'impressions' => ['type' => 'integer'],
            'reads'       => ['type' => 'integer'],
            'likes'       => ['type' => 'integer'],
            'shares'      => ['type' => 'integer'],
            'revenue'     => ['type' => 'number'],
        ],
    ],
    function (array $args): array {
        $id = trim((string)($args['id'] ?? ''));
        if (!empty($args['sync'])) {
            return mflow_distribution_sync_metrics($id);
        }
        return mflow_distribution_record_metrics($id, $args);
    }
);

PluginSystem::register_mcp_tool(
    $PID,
    'project_list_profiles',
    '列出 OpenFlow 中全部独立隔离的项目档案及当前活动项目',
    ['type' => 'object', 'properties' => []],
    fn(): array => ['active_project_id' => project_profile_active_id(), 'profiles' => project_profile_list()]
);

PluginSystem::register_mcp_tool(
    $PID,
    'project_read_docs',
    '读取指定项目档案的隔离文档库（品牌语调、内容规范、SOP）供外部 Agent 按项目规范生产',
    [
        'type'       => 'object',
        'properties' => [
            'project_id' => ['type' => 'string', 'description' => '项目 ID，默认当前活动项目'],
            'doc_slug'   => ['type' => 'string', 'description' => '可选：指定文档 slug；不传返回文档清单'],
        ],
    ],
    function (array $args): array {
        $pid = project_profile_active_id(isset($args['project_id']) ? (string)$args['project_id'] : null);
        $slug = trim((string)($args['doc_slug'] ?? ''));
        if ($slug !== '') {
            return ['project_id' => $pid, 'doc' => project_doc_get($pid, $slug)];
        }
        return ['project_id' => $pid, 'docs' => project_doc_list($pid)];
    }
);

PluginSystem::register_mcp_tool(
    $PID,
    'mflow_sanity_list_drafts',
    '读取指定项目档案在 Sanity CMS 中的实时草稿与已发布文档清单',
    [
        'type'       => 'object',
        'properties' => [
            'project_id'  => ['type' => 'string'],
            'doc_type'    => ['type' => 'string'],
            'drafts_only' => ['type' => 'boolean'],
            'limit'       => ['type' => 'integer'],
        ],
    ],
    function (array $args): array {
        $prof = project_profile_active(isset($args['project_id']) ? (string)$args['project_id'] : null);
        if (($prof['cms']['driver'] ?? '') !== 'sanity') {
            return ['ok' => false, 'error' => 'project_not_using_sanity', 'project_id' => $prof['id']];
        }
        return sanity_list_documents((array)$prof['cms'], $args);
    }
);

PluginSystem::register_mcp_tool(
    $PID,
    'mflow_sanity_save_draft',
    '外部 Agent 向指定 Sanity 项目写入或更新 drafts.* 草稿（严守人工发布闸门，不可直接发布）',
    [
        'type'       => 'object',
        'required'   => ['title'],
        'properties' => [
            'project_id' => ['type' => 'string'],
            '_id'        => ['type' => 'string'],
            '_type'      => ['type' => 'string'],
            'title'      => ['type' => 'string'],
            'slug'       => ['type' => 'string'],
            'language'   => ['type' => 'string'],
            'excerpt'    => ['type' => 'string'],
        ],
    ],
    function (array $args): array {
        $prof = project_profile_active(isset($args['project_id']) ? (string)$args['project_id'] : null);
        if (($prof['cms']['driver'] ?? '') !== 'sanity') {
            return ['ok' => false, 'error' => 'project_not_using_sanity', 'project_id' => $prof['id']];
        }
        unset($args['project_id']);
        return sanity_create_or_replace_draft((array)$prof['cms'], $args);
    }
);

PluginSystem::register_mcp_tool(
    $PID,
    'mflow_sanity_gate_check',
    '对指定 Sanity 草稿 ID 或内联文档执行 MFlow L1 发布内容门禁体检（thin/skeleton/TDK/A6/Anti-Slop/多语/结构契约）',
    [
        'type'       => 'object',
        'properties' => [
            'project_id' => ['type' => 'string'],
            'draft_id'   => ['type' => 'string'],
            'doc'        => ['type' => 'object'],
        ],
    ],
    function (array $args): array {
        $pid = project_profile_active_id(isset($args['project_id']) ? (string)$args['project_id'] : null);
        if (is_array($args['doc'] ?? null)) {
            $gate = sanity_gate_document((array)$args['doc']);
            return ['ok' => $gate['ok'], 'project_id' => $pid, 'gate' => $gate];
        }
        $prof = project_profile_active($pid);
        if (($prof['cms']['driver'] ?? '') !== 'sanity') {
            return ['ok' => false, 'error' => 'project_not_using_sanity', 'project_id' => $pid];
        }
        $rawId = trim((string)($args['draft_id'] ?? ''));
        if ($rawId === '') return ['ok' => false, 'error' => 'missing_draft_id_or_doc'];
        $draftId = str_starts_with($rawId, 'drafts.') ? $rawId : ('drafts.' . $rawId);
        $q = sanity_query((array)$prof['cms'], '*[_id == $id][0]', ['id' => $draftId]);
        if (empty($q['ok'])) return $q;
        if (!is_array($q['result'] ?? null)) return ['ok' => false, 'error' => 'draft_not_found', 'draft_id' => $draftId];
        $gate = sanity_gate_document((array)$q['result']);
        return ['ok' => $gate['ok'], 'project_id' => $pid, 'draft_id' => $draftId, 'gate' => $gate];
    }
);

PluginSystem::register_mcp_tool(
    $PID,
    'project_seed_playbooks',
    '为指定项目档案幂等注入 MFlow 标准 6 篇内容规范文档（红线/故事线/Blog/Features/QA/Anti-Bugs），默认不覆盖已编辑文档',
    [
        'type'       => 'object',
        'properties' => [
            'project_id' => ['type' => 'string'],
            'overwrite'  => ['type' => 'boolean'],
        ],
    ],
    function (array $args): array {
        $pid = project_profile_active_id(isset($args['project_id']) ? (string)$args['project_id'] : null);
        return project_profile_seed_playbooks($pid, !empty($args['overwrite']));
    }
);

PluginSystem::register_mcp_tool(
    $PID,
    'mflow_multilang_plan',
    '将一篇内容任务扇出为最多 10 种语言的「重写非直译」本地化任务包（含每语种文化适配简报）',
    [
        'type'       => 'object',
        'required'   => ['source_task_id', 'title'],
        'properties' => [
            'source_task_id' => ['type' => 'string'],
            'title'          => ['type' => 'string'],
            'languages'      => ['type' => 'array'],
        ],
    ],
    function (array $args): array {
        require_once __DIR__ . '/../../lib/MFlowMultiLang.php';
        return mflow_multilang_plan((string)($args['source_task_id'] ?? ''), (string)($args['title'] ?? ''), (array)($args['languages'] ?? []));
    }
);

PluginSystem::register_mcp_tool(
    $PID,
    'mflow_citation_probe',
    '记录 AI 引用感知探测结果（Perplexity/ChatGPT/Claude/Gemini/Kimi），未命中时自动生成 MFlow 补位任务',
    [
        'type'       => 'object',
        'required'   => ['engine', 'query'],
        'properties' => [
            'engine'          => ['type' => 'string'],
            'query'           => ['type' => 'string'],
            'cited'           => ['type' => 'boolean'],
            'cited_url'       => ['type' => 'string'],
            'competitor_urls' => ['type' => 'array'],
        ],
    ],
    function (array $args): array {
        require_once __DIR__ . '/../../lib/MFlowMultiLang.php';
        return mflow_citation_record($args);
    }
);

PluginSystem::register_mcp_tool(
    $PID,
    'mflow_distribution_gate',
    '提交或审批 MFlow 四轨道站外分发人工闸门（owned_site/social_cn/social_global/newsletter_community）',
    [
        'type'       => 'object',
        'required'   => ['action'],
        'properties' => [
            'action'   => ['type' => 'string', 'description' => 'submit / approve / reject'],
            'task_id'  => ['type' => 'string'],
            'tracks'   => ['type' => 'array'],
            'gate_id'  => ['type' => 'string'],
            'operator' => ['type' => 'string'],
            'note'     => ['type' => 'string'],
        ],
    ],
    function (array $args): array {
        require_once __DIR__ . '/../../lib/MFlowMultiLang.php';
        $act = (string)($args['action'] ?? 'submit');
        if ($act === 'approve' || $act === 'reject') {
            return mflow_four_track_gate_decide((string)($args['gate_id'] ?? ''), $act, (string)($args['operator'] ?? 'mcp'), (string)($args['note'] ?? ''));
        }
        return mflow_four_track_gate_submit((string)($args['task_id'] ?? ''), (array)($args['tracks'] ?? []), $args);
    }
);

// ── 插件配置与诊断页（日常内容生产已原生融合至 /content-hub，此处默认进入 API 与协同配置页）──
PluginSystem::register_admin_page($PID, function () use ($PID): void {
    require_once __DIR__ . '/../../lib/MFlowWorkspace.php';
    mflow_render_workspace([
        'base_url'  => '/plugin-admin/' . $PID,
        'tab_param' => 'tab',
        'tab'       => isset($_GET['tab']) ? (string)$_GET['tab'] : 'agent-api',
        'embedded'  => false,
    ]);
});
