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

// ── 侧边栏挂载：触达 Touch → 内容生产 ──
PluginSystem::register_admin_menu([
    'id'    => $PID,
    'label' => '风媒内容与分发',
    'area'  => 'touch',
    'group' => '内容生产',
    'badge' => 'Flow',
    'sort'  => 30,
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
$mflowResolveActor = static function () use ($PID): ?string {
    if (mflow_can_collaborate()) {
        return 'user:' . (string)($_SESSION['admin_user'] ?? 'editor');
    }
    $cfg = FamilyBridge::config($PID);
    $tok = (string)($cfg['api_token'] ?? $cfg['secret'] ?? '');
    if ($tok === '') return null;
    $hdr = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? '');
    $bearer = str_starts_with($hdr, 'Bearer ') ? trim(substr($hdr, 7)) : '';
    if ($bearer !== '' && hash_equals($tok, $bearer)) {
        $agentName = preg_replace('/[^a-z0-9_.:-]/i', '', (string)($_SERVER['HTTP_X_AGENT_NAME'] ?? 'external'));
        return 'agent:' . ($agentName !== '' ? $agentName : 'external');
    }
    return null;
};

// ── 开放外部 Agent 与看板拖拽的 REST API 端点 ──
PluginSystem::register_api_route($PID, 'GET', 'health', function () use ($PID) {
    return PluginApiResponse::json(FamilyBridge::health($PID, ['health' => '/health'], true));
}, ['auth' => 'admin']);

PluginSystem::register_api_route($PID, 'GET', 'snapshot', function () use ($mflowResolveActor) {
    if ($mflowResolveActor() === null) return PluginApiResponse::error('鉴权失败', 401);
    return PluginApiResponse::json(mflow_content_snapshot([
        'decay_days'   => (int)($_GET['decay_days'] ?? 90),
        'gap_days'     => (int)($_GET['gap_days'] ?? 14),
        'recent_limit' => (int)($_GET['recent_limit'] ?? 30),
    ]));
}, ['auth' => 'none']);

PluginSystem::register_api_route($PID, 'GET', 'tasks', function () use ($mflowResolveActor) {
    if ($mflowResolveActor() === null) return PluginApiResponse::error('鉴权失败', 401);
    $tasks = mflow_task_list([
        'stage'          => (string)($_GET['stage'] ?? ''),
        'category'       => (string)($_GET['category'] ?? ''),
        'assigned_agent' => (string)($_GET['assigned_agent'] ?? ''),
        'search'         => (string)($_GET['search'] ?? ''),
    ], (int)($_GET['limit'] ?? 200));
    return PluginApiResponse::json(['count' => count($tasks), 'tasks' => $tasks]);
}, ['auth' => 'none']);

PluginSystem::register_api_route($PID, 'POST', 'queue-topic', function (array $req) use ($mflowResolveActor) {
    if ($mflowResolveActor() === null) return PluginApiResponse::error('鉴权失败', 401);
    $r = mflow_enqueue_topic((array)($req['body'] ?? []));
    return !empty($r['ok']) ? PluginApiResponse::json($r) : PluginApiResponse::error((string)($r['error'] ?? '入队失败'), 422);
}, ['auth' => 'none']);

PluginSystem::register_api_route($PID, 'POST', 'task-move', function (array $req) use ($mflowResolveActor) {
    $actor = $mflowResolveActor();
    if ($actor === null) return PluginApiResponse::error('鉴权失败', 401);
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
    if ($actor === null) return PluginApiResponse::error('鉴权失败', 401);
    $d = (array)($req['body'] ?? []);
    $id = trim((string)($d['id'] ?? ''));
    $agent = trim((string)($d['agent'] ?? $actor));
    $r = mflow_agent_claim_task($id, $agent, !empty($d['force']));
    return !empty($r['ok']) ? PluginApiResponse::json($r) : PluginApiResponse::error((string)($r['error'] ?? '认领失败'), 409);
}, ['auth' => 'none']);

PluginSystem::register_api_route($PID, 'POST', 'task-qa', function (array $req) use ($mflowResolveActor) {
    if ($mflowResolveActor() === null) return PluginApiResponse::error('鉴权失败', 401);
    $d = (array)($req['body'] ?? []);
    $id = trim((string)($d['id'] ?? ''));
    if ($id === '') return PluginApiResponse::error('缺少任务 id', 422);
    $r = mflow_submit_qa($id, (int)($d['score'] ?? 0), (string)($d['notes'] ?? ''), !empty($d['passed']));
    return !empty($r['ok']) ? PluginApiResponse::json($r) : PluginApiResponse::error((string)($r['error'] ?? '质检记录失败'), 422);
}, ['auth' => 'none']);

PluginSystem::register_api_route($PID, 'POST', 'draft-ingest', function (array $req) use ($mflowResolveActor) {
    if ($mflowResolveActor() === null) return PluginApiResponse::error('鉴权失败', 401);
    $r = mflow_ingest_draft((array)($req['body'] ?? []));
    return !empty($r['ok']) ? PluginApiResponse::json($r) : PluginApiResponse::error((string)($r['error'] ?? '导入草稿失败'), 422);
}, ['auth' => 'none']);

PluginSystem::register_api_route($PID, 'GET', 'distributions', function () use ($mflowResolveActor) {
    if ($mflowResolveActor() === null) return PluginApiResponse::error('鉴权失败', 401);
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
    if ($actor === null) return PluginApiResponse::error('鉴权失败', 401);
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
    '为内容任务按渠道（wechat/xiaohongshu/zhihu/x/linkedin/newsletter/blog）与 UserLoop 受众分群规划或提交个性化改写变体、语气、CTA、UTM 与错峰排期',
    [
        'type'       => 'object',
        'required'   => ['channel'],
        'properties' => [
            'task_id'          => ['type' => 'string'],
            'article_id'       => ['type' => 'string'],
            'channel'          => ['type' => 'string', 'description' => 'wechat / xiaohongshu / zhihu / x / linkedin / newsletter / blog'],
            'audience_segment' => ['type' => 'string', 'description' => '目标人群分群，如 all / paying_users / churn_risk / opc_founders'],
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
            'audience_segment' => ['type' => 'string'],
            'status'           => ['type' => 'string'],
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
    'project_list_profiles',
    '列出 OpenFlow 中全部独立隔离的项目档案（nownexts / lovart / moodio 等）及当前活动项目',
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
            'project_id' => ['type' => 'string', 'description' => '项目 ID（如 lovart / moodio / nownexts），默认当前活动项目'],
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
    '读取指定项目档案（如 lovart）在 Sanity CMS 中的实时草稿与已发布文档清单',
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
    '外部 Agent 向指定 Sanity 项目（如 lovart）写入或更新 drafts.* 草稿（严守人工发布闸门，不可直接发布）',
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

// ── 后台全原生可视化内容工厂（Trello 拖拽看板 + 发布日历拖拽改排期 + 内容全景与衰减回炉 + 外部 Agent API/协同权限）──
PluginSystem::register_admin_page($PID, function () use ($PID): void {
    $canEdit = mflow_can_collaborate();
    $isAdmin = (string)($_SESSION['admin_role'] ?? '') === 'admin';
    $cfg = FamilyBridge::config($PID);
    $msg = '';
    $msgType = 'success';

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        csrf_verify();
        $act = (string)($_POST['mf_action'] ?? $_POST['action'] ?? 'save_config');
        if ($act === 'add_topic' && $canEdit) {
            $r = mflow_enqueue_topic([
                'title'          => (string)($_POST['title'] ?? ''),
                'category'       => (string)($_POST['category'] ?? ''),
                'scheduled_date' => (string)($_POST['scheduled_date'] ?? ''),
                'priority'       => (string)($_POST['priority'] ?? 'normal'),
                'url'            => (string)($_POST['url'] ?? ''),
                'excerpt'        => (string)($_POST['excerpt'] ?? ''),
                'source'         => 'admin',
            ]);
            $msgType = !empty($r['ok']) ? 'success' : 'error';
            $msg = !empty($r['ok']) ? '选题已加入生产看板。' : ('入队失败：' . (string)($r['error'] ?? ''));
        } elseif ($act === 'decay_rework' && $canEdit) {
            $aid = trim((string)($_POST['article_id'] ?? ''));
            $title = trim((string)($_POST['title'] ?? ''));
            $cat = trim((string)($_POST['category'] ?? ''));
            $r = mflow_task_upsert([
                'title'      => '[回炉] ' . $title,
                'stage'      => 'decay_rework',
                'category'   => $cat,
                'article_id' => $aid,
                'priority'   => 'high',
                'source'     => 'decay_audit',
                'source_id'  => 'decay:' . $aid,
            ]);
            $msg = !empty($r['ok']) ? '已送入「衰减回炉」看板列，外部 Agent 可直接认领重写。' : '创建回炉任务失败。';
        } elseif ($act === 'add_dist' && $canEdit) {
            $r = mflow_distribution_upsert([
                'task_id'          => (string)($_POST['task_id'] ?? ''),
                'channel'          => (string)($_POST['channel'] ?? 'wechat'),
                'audience_segment' => (string)($_POST['audience_segment'] ?? 'all'),
                'tone'             => (string)($_POST['tone'] ?? ''),
                'headline'         => (string)($_POST['headline'] ?? ''),
                'cta'              => (string)($_POST['cta'] ?? ''),
                'scheduled_date'   => (string)($_POST['scheduled_date'] ?? ''),
                'status'           => (string)($_POST['status'] ?? 'planned'),
            ], 'user:' . (string)($_SESSION['admin_user'] ?? 'editor'));
            $msgType = !empty($r['ok']) ? 'success' : 'error';
            $msg = !empty($r['ok']) ? '已创建个性化渠道分发计划（自动生成归因 UTM）。' : ('创建失败：' . (string)($r['error'] ?? ''));
        } elseif ($act === 'save_config' && $isAdmin) {
            $roles = is_array($_POST['collaborator_roles'] ?? null)
                ? array_values(array_unique(array_merge(['admin'], array_map('strval', $_POST['collaborator_roles']))))
                : ['admin'];
            $tok = trim((string)($_POST['api_token'] ?? ''));
            if (!empty($_POST['regen_token'])) {
                $tok = 'mf_' . bin2hex(random_bytes(20));
            }
            $cfg = [
                'api_token'          => $tok,
                'collaborator_roles' => $roles,
                'upstream'           => rtrim(trim((string)($_POST['upstream'] ?? '')), '/'),
            ];
            FamilyBridge::saveConfig($PID, $cfg);
            $msg = '内容工厂配置与协同权限已保存。';
        }
    }

    $tab = (string)($_GET['tab'] ?? 'board');
    $catFilter = (string)($_GET['category'] ?? '');
    $search = trim((string)($_GET['search'] ?? ''));
    $tasksOnly = !empty($_GET['tasks_only']);
    $categories = mflow_read_categories();
    $snapshot = mflow_content_snapshot();
    $boardCols = $tab === 'board' ? mflow_board_columns(['category' => $catFilter, 'search' => $search, 'tasks_only' => $tasksOnly]) : [];
    $calMonth = (string)($_GET['month'] ?? date('Y-m'));
    $calendar = $tab === 'calendar' ? mflow_calendar_month($calMonth) : null;
    $distList = $tab === 'distributions' ? mflow_distribution_list([], 100) : [];
    $distTasks = $tab === 'distributions' ? mflow_task_list([], 100) : [];
    $csrfTok = function_exists('csrf_token') ? csrf_token() : '';
    $allowedRoles = is_array($cfg['collaborator_roles'] ?? null) ? $cfg['collaborator_roles'] : ['admin', 'marketing', 'editor'];
    $allRoles = function_exists('role_perms') ? array_keys(role_perms()) : ['admin', 'marketing', 'editor'];
    ?>
    <?php $activeProj = project_profile_active(); ?>
    <div class="of-flow-head">
      <div>
        <h1>风媒 MFlow · 内容生产与个性化多渠道分发 <span class="of-pill of-pill-accent">📁 <?=htmlspecialchars((string)$activeProj['name'])?></span></h1>
        <p class="sub">当前已隔离至项目档案 <strong><?=htmlspecialchars((string)$activeProj['name'])?></strong>（CMS: <code><?=htmlspecialchars((string)($activeProj['cms']['driver'] ?? 'openflow_local'))?></code>）；切换顶栏项目即可无缝切换 Lovart Global / Moodio / nownexts.com 内容队列。</p>
      </div>
      <div style="display:flex;gap:6px;flex-wrap:wrap">
        <?php if (($activeProj['cms']['driver'] ?? '') === 'sanity'): ?>
          <a class="btn btn-primary btn-sm" href="/project-profiles?tab=sanity">Sanity 草稿发布台 →</a>
        <?php endif; ?>
        <a class="btn btn-ghost btn-sm" href="/project-profiles">切换项目档案</a>
        <a class="btn btn-ghost btn-sm" href="/content-hub">← 返回内容中心</a>
      </div>
    </div>
    <?php if ($msg): ?><?=msg($msgType, $msg)?><?php endif; ?>

    <div class="of-flow-kpis">
      <div class="of-flow-kpi"><div class="k-l">文章总量</div><div class="k-v"><?=number_format($snapshot['articles_summary']['total'])?></div></div>
      <div class="of-flow-kpi"><div class="k-l">已发布 / 草稿</div><div class="k-v"><?=$snapshot['articles_summary']['by_status']['published']?> <span class="k-s">/ <?=$snapshot['articles_summary']['by_status']['draft']?></span></div></div>
      <div class="of-flow-kpi"><div class="k-l">看板任务</div><div class="k-v"><?=$snapshot['pipeline']['total']?></div></div>
      <div class="of-flow-kpi"><div class="k-l">个性化分发变体</div><div class="k-v"><?=$snapshot['distributions']['total']?></div></div>
      <div class="of-flow-kpi"><div class="k-l">14 天排期空档</div><div class="k-v"><?=count($snapshot['calendar']['gap_days'])?> <span class="k-s">天</span></div></div>
      <div class="of-flow-kpi"><div class="k-l">衰减回炉候选</div><div class="k-v"><?=count($snapshot['decay_candidates'])?></div></div>
    </div>

    <nav class="of-flow-tabs">
      <a class="of-flow-tab <?=$tab === 'board' ? 'on' : ''?>" href="/plugin-admin/<?=$PID?>?tab=board">Trello 生产看板</a>
      <a class="of-flow-tab <?=$tab === 'distributions' ? 'on' : ''?>" href="/plugin-admin/<?=$PID?>?tab=distributions">个性化分发矩阵 (<?=$snapshot['distributions']['total']?>)</a>
      <a class="of-flow-tab <?=$tab === 'calendar' ? 'on' : ''?>" href="/plugin-admin/<?=$PID?>?tab=calendar">发布排期日历（拖拽）</a>
      <a class="of-flow-tab <?=$tab === 'snapshot' ? 'on' : ''?>" href="/plugin-admin/<?=$PID?>?tab=snapshot">内容全景与衰减回炉</a>
      <a class="of-flow-tab <?=$tab === 'agent-api' ? 'on' : ''?>" href="/plugin-admin/<?=$PID?>?tab=agent-api">外部 Agent API / MCP 与权限</a>
    </nav>

    <?php if ($tab === 'board'): ?>
      <?php if ($canEdit): ?>
      <div class="card mb-4">
        <form method="post" style="display:flex;gap:8px;flex-wrap:wrap;align-items:center">
          <?=csrf_field()?>
          <input type="hidden" name="mf_action" value="add_topic">
          <input name="title" placeholder="快速新建选题（可直接由外部 Agent 认领或拖拽排期）" required style="flex:1;min-width:220px">
          <select name="category">
            <option value="">选择分类</option>
            <?php foreach ($categories as $c): ?>
              <option value="<?=htmlspecialchars((string)($c['key'] ?? ''))?>"><?=htmlspecialchars((string)($c['name'] ?? $c['key'] ?? ''))?></option>
            <?php endforeach; ?>
          </select>
          <input type="date" name="scheduled_date" title="计划发布日">
          <select name="priority"><option value="normal">普通</option><option value="high">高优</option><option value="low">低优</option></select>
          <button class="btn btn-primary btn-sm">+ 加入看板</button>
        </form>
      </div>
      <?php endif; ?>

      <div class="card mb-4">
        <form method="get" style="display:flex;gap:8px;flex-wrap:wrap;align-items:center">
          <input type="hidden" name="tab" value="board">
          <input name="search" value="<?=htmlspecialchars($search)?>" placeholder="筛选看板卡片 / 文章标题…" style="min-width:190px">
          <select name="category">
            <option value="">全部分类</option>
            <?php foreach ($categories as $c): $ck = (string)($c['key'] ?? ''); ?>
              <option value="<?=htmlspecialchars($ck)?>" <?=$catFilter === $ck ? 'selected' : ''?>><?=htmlspecialchars((string)($c['name'] ?? $ck))?></option>
            <?php endforeach; ?>
          </select>
          <label style="font-size:13px"><input type="checkbox" name="tasks_only" value="1" <?=$tasksOnly ? 'checked' : ''?>> 仅看生产任务（隐藏历史文章投影）</label>
          <button class="btn btn-ghost btn-sm">筛选</button>
          <?php if ($search !== '' || $catFilter !== '' || $tasksOnly): ?><a class="btn btn-ghost btn-sm" href="/plugin-admin/<?=$PID?>?tab=board">重置</a><?php endif; ?>
        </form>
      </div>

      <div class="mf-board" data-can-edit="<?=$canEdit ? '1' : '0'?>">
        <?php foreach (MFLOW_STAGES as $st): $items = $boardCols[$st] ?? []; ?>
        <div class="mf-col" data-stage="<?=htmlspecialchars($st)?>">
          <div class="mf-col-head">
            <span><?=htmlspecialchars(MFLOW_STAGE_LABELS[$st])?></span>
            <span class="mf-badge" data-col-count><?=count($items)?></span>
          </div>
          <?php foreach ($items as $card): ?>
          <div class="mf-card" draggable="<?=$canEdit ? 'true' : 'false'?>" data-card-id="<?=htmlspecialchars((string)$card['id'])?>">
            <div class="mf-card-title"><?=htmlspecialchars((string)$card['title'])?></div>
            <div class="mf-card-meta">
              <?php if (!empty($card['assigned_agent'])): ?><span class="mf-badge mf-badge-agent">Agent: <?=htmlspecialchars((string)$card['assigned_agent'])?></span><?php endif; ?>
              <?php if (!empty($card['circuit_broken'])): ?><span class="mf-badge mf-badge-danger">熔断 ≥3 轮</span><?php endif; ?>
              <?php if (!empty($card['qa_score'])): ?><span class="mf-badge">QA <?=(int)$card['qa_score']?></span><?php endif; ?>
              <span class="mf-badge"><?=htmlspecialchars(implode('/', (array)($card['languages'] ?? ['zh'])))?></span>
            </div>
            <?php if ($canEdit): ?>
            <div class="mf-inline">
              <select class="mf-cat-sel" data-card-id="<?=htmlspecialchars((string)$card['id'])?>" aria-label="修改分类">
                <option value="">未分类</option>
                <?php foreach ($categories as $c): $ck = (string)($c['key'] ?? ''); ?>
                  <option value="<?=htmlspecialchars($ck)?>" <?=($card['category'] ?? '') === $ck ? 'selected' : ''?>><?=htmlspecialchars((string)($c['name'] ?? $ck))?></option>
                <?php endforeach; ?>
              </select>
              <input type="date" class="mf-date-inp" data-card-id="<?=htmlspecialchars((string)$card['id'])?>" value="<?=htmlspecialchars((string)($card['scheduled_date'] ?? ''))?>" aria-label="排期日期">
            </div>
            <?php endif; ?>
          </div>
          <?php endforeach; ?>
        </div>
        <?php endforeach; ?>
      </div>
    <?php elseif ($tab === 'distributions'): ?>
      <div class="card mb-4">
        <h2>多渠道个性化覆盖矩阵（一稿按渠道 × UserLoop 受众分群定制）</h2>
        <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:8px;margin-top:10px">
          <?php foreach (MFLOW_DIST_CHANNELS as $chKey => $chInfo): $stat = $snapshot['distributions']['by_channel'][$chKey] ?? ['total' => 0, 'published' => 0, 'ready' => 0]; ?>
            <div style="padding:10px;border:1px solid var(--border);border-radius:10px">
              <div style="font-weight:700;font-size:13px"><?=htmlspecialchars((string)$chInfo['label'])?></div>
              <div class="muted" style="font-size:11px;margin:2px 0 6px"><?=htmlspecialchars((string)$chInfo['style'])?></div>
              <div style="font-size:16px;font-weight:700"><?=(int)$stat['total']?> <span class="muted" style="font-size:11px;font-weight:400">待审 <?=(int)$stat['ready']?> · 已发 <?=(int)$stat['published']?></span></div>
            </div>
          <?php endforeach; ?>
        </div>
      </div>
      <?php if ($canEdit): ?>
      <div class="card mb-4">
        <h2>新建个性化渠道分发变体</h2>
        <form method="post" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(160px,1fr));gap:8px;align-items:end">
          <?=csrf_field()?>
          <input type="hidden" name="mf_action" value="add_dist">
          <div class="field"><label>关联看板任务</label>
            <select name="task_id">
              <option value="">不限 / 独立分发</option>
              <?php foreach ($distTasks as $dt): ?>
                <option value="<?=htmlspecialchars((string)$dt['id'])?>"><?=htmlspecialchars(mb_substr((string)$dt['title'], 0, 26))?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="field"><label>分发渠道</label>
            <select name="channel">
              <?php foreach (MFLOW_DIST_CHANNELS as $chKey => $chInfo): ?>
                <option value="<?=htmlspecialchars((string)$chKey)?>"><?=htmlspecialchars((string)$chInfo['label'])?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="field"><label>目标受众分群（UserLoop）</label><input name="audience_segment" value="all" placeholder="如 paying_users / opc_founders"></div>
          <div class="field"><label>渠道语气 / 切入角度</label><input name="tone" placeholder="如 实战拆解 / 老板视角"></div>
          <div class="field"><label>定制标题</label><input name="headline" placeholder="该渠道专属标题"></div>
          <div class="field"><label>错峰分发日</label><input type="date" name="scheduled_date"></div>
          <button class="btn btn-primary btn-sm">+ 加入分发矩阵</button>
        </form>
      </div>
      <?php endif; ?>
      <div class="card">
        <h2>个性化分发变体清单（<?=count($distList)?>）</h2>
        <?php if (!$distList): ?>
          <?=empty_state('暂无个性化渠道分发变体', '在上方新建分发计划，或让外部 Agent 调用 MCP mflow_plan_distribution 批量按渠道与人群分群生成改写变体。', '查看外部 Agent API', '/plugin-admin/' . $PID . '?tab=agent-api')?>
        <?php else: ?>
          <table>
            <thead><tr><th>渠道</th><th>受众分群 / 语气</th><th>定制标题</th><th>排期日</th><th>状态</th><th>归因 UTM</th></tr></thead>
            <tbody>
              <?php foreach ($distList as $dl): ?>
              <tr>
                <td><strong><?=htmlspecialchars((string)(MFLOW_DIST_CHANNELS[$dl['channel']]['label'] ?? $dl['channel']))?></strong></td>
                <td><code><?=htmlspecialchars((string)$dl['audience_segment'])?></code><?=!empty($dl['tone']) ? ' · ' . htmlspecialchars((string)$dl['tone']) : ''?></td>
                <td><?=htmlspecialchars((string)($dl['headline'] ?: $dl['id']))?></td>
                <td><?=htmlspecialchars((string)($dl['scheduled_date'] ?: '待定'))?></td>
                <td><span class="mf-badge"><?=htmlspecialchars((string)$dl['status'])?></span></td>
                <td><code style="font-size:11px"><?=htmlspecialchars((string)$dl['utm_campaign'])?></code></td>
              </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        <?php endif; ?>
      </div>
    <?php elseif ($tab === 'calendar' && is_array($calendar)): ?>
      <?php
        $prevM = date('Y-m', strtotime($calendar['month'] . '-01 -1 month') ?: time());
        $nextM = date('Y-m', strtotime($calendar['month'] . '-01 +1 month') ?: time());
      ?>
      <div class="card mb-4">
        <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:12px">
          <h2 style="margin:0">发布排期日历 · <?=htmlspecialchars($calendar['month'])?>（直接拖拽卡片到目标日期即改排期）</h2>
          <div class="flex gap-2">
            <a class="btn btn-ghost btn-sm" href="/plugin-admin/<?=$PID?>?tab=calendar&month=<?=$prevM?>">← 上月</a>
            <a class="btn btn-ghost btn-sm" href="/plugin-admin/<?=$PID?>?tab=calendar&month=<?=date('Y-m')?>">本月</a>
            <a class="btn btn-ghost btn-sm" href="/plugin-admin/<?=$PID?>?tab=calendar&month=<?=$nextM?>">下月 →</a>
          </div>
        </div>
        <?php if (!empty($calendar['unscheduled'])): ?>
        <div style="margin-bottom:12px;padding:10px;border:1px dashed var(--border);border-radius:10px">
          <div class="muted" style="font-size:12px;margin-bottom:6px">未排期池（拖进下方任意日期即排期）：</div>
          <div style="display:flex;gap:8px;flex-wrap:wrap">
            <?php foreach (array_slice($calendar['unscheduled'], 0, 12) as $uCard): ?>
              <div class="mf-cal-item" draggable="<?=$canEdit ? 'true' : 'false'?>" data-card-id="<?=htmlspecialchars((string)$uCard['id'])?>">
                <?=htmlspecialchars(mb_substr((string)$uCard['title'], 0, 28))?>
              </div>
            <?php endforeach; ?>
          </div>
        </div>
        <?php endif; ?>
        <div class="mf-cal-wrap"><div class="mf-cal-grid" data-can-edit="<?=$canEdit ? '1' : '0'?>">
          <?php foreach (['周日','周一','周二','周三','周四','周五','周六'] as $wd): ?>
            <div style="font-weight:700;font-size:12px;text-align:center;padding:4px"><?=$wd?></div>
          <?php endforeach; ?>
          <?php for ($pad = 0; $pad < $calendar['first_weekday']; $pad++): ?><div></div><?php endfor; ?>
          <?php foreach ($calendar['by_date'] as $dayStr => $dayCards): ?>
            <div class="mf-cal-cell <?=empty($dayCards) ? 'mf-cal-empty' : ''?>" data-date="<?=htmlspecialchars($dayStr)?>">
              <div style="font-size:12px;font-weight:700;display:flex;justify-content:space-between">
                <span><?=substr($dayStr, 8, 2)?></span>
                <?php if (empty($dayCards)): ?><span class="muted" style="font-size:10px">空档</span><?php endif; ?>
              </div>
              <?php foreach ($dayCards as $dc): ?>
                <div class="mf-cal-item" draggable="<?=$canEdit ? 'true' : 'false'?>" data-card-id="<?=htmlspecialchars((string)$dc['id'])?>">
                  <div style="font-weight:600"><?=htmlspecialchars(mb_substr((string)$dc['title'], 0, 24))?></div>
                  <div class="muted" style="font-size:10px"><?=htmlspecialchars((string)(MFLOW_STAGE_LABELS[$dc['stage']] ?? $dc['stage']))?><?=!empty($dc['category']) ? ' · ' . htmlspecialchars((string)$dc['category']) : ''?></div>
                </div>
              <?php endforeach; ?>
            </div>
          <?php endforeach; ?>
        </div></div>
      </div>
    <?php elseif ($tab === 'snapshot'): ?>
      <div class="card mb-4">
        <h2>内容分布与未来 14 天排期空档</h2>
        <p class="sub">空档日期（外部 Agent 读取 <code>/api/plugin/mflow-geo/snapshot</code> 会直接拿到此清单并自动插空安排生产）：</p>
        <div style="display:flex;gap:6px;flex-wrap:wrap;margin-bottom:12px">
          <?php foreach ($snapshot['calendar']['gap_days'] as $gd): ?>
            <span class="mf-badge"><?=htmlspecialchars($gd)?></span>
          <?php endforeach; ?>
        </div>
        <p class="sub">语种覆盖：<?php foreach ($snapshot['articles_summary']['by_lang'] as $lg => $cnt): ?><code><?=htmlspecialchars($lg)?>: <?=$cnt?></code> <?php endforeach; ?></p>
      </div>
      <div class="card">
        <h2>旧文衰减回炉候选（已发布超过 90 天未更新）</h2>
        <?php if (empty($snapshot['decay_candidates'])): ?>
          <?=empty_state('暂无超过 90 天未更新的已发布文章', '当已发布文章超过 90 天未刷新时，会自动出现在此供一键送入「衰减回炉」看板列。', '前往生产看板', '/plugin-admin/' . $PID . '?tab=board')?>
        <?php else: ?>
          <table>
            <thead><tr><th>文章</th><th>分类 / 语种</th><th>老化天数</th><th>操作</th></tr></thead>
            <tbody>
              <?php foreach ($snapshot['decay_candidates'] as $dc): ?>
              <tr>
                <td><strong><?=htmlspecialchars((string)$dc['title'])?></strong><br><code style="font-size:11px"><?=htmlspecialchars((string)$dc['slug'])?></code></td>
                <td><?=htmlspecialchars((string)($dc['category'] ?: '未分类'))?> / <code><?=htmlspecialchars((string)$dc['lang'])?></code></td>
                <td><?=(int)$dc['age_days']?> 天</td>
                <td>
                  <?php if ($canEdit): ?>
                  <form method="post" style="display:inline">
                    <?=csrf_field()?>
                    <input type="hidden" name="mf_action" value="decay_rework">
                    <input type="hidden" name="article_id" value="<?=htmlspecialchars((string)$dc['article_id'])?>">
                    <input type="hidden" name="title" value="<?=htmlspecialchars((string)$dc['title'])?>">
                    <input type="hidden" name="category" value="<?=htmlspecialchars((string)$dc['category'])?>">
                    <button class="btn btn-primary btn-sm">送入回炉看板</button>
                  </form>
                  <?php endif; ?>
                </td>
              </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        <?php endif; ?>
      </div>
    <?php else: ?>
      <div class="card mb-4">
        <h2>外部 Agent 接入协议（REST API + MCP）</h2>
        <p class="sub">推荐让本地或云端强 Agent（Claude Code / Codex / Cursor / OpenClaw）通过以下标准接口读取内容现状并安排生产，不再依赖脆弱的内置模型循环：</p>
        <table>
          <thead><tr><th>接口 / MCP 工具</th><th>用途</th><th>安全边界</th></tr></thead>
          <tbody>
            <tr><td><code>GET /api/plugin/mflow-geo/snapshot</code><br>MCP: <code>mflow_content_snapshot</code></td><td>一次读取全部文章分布、分类、语种矩阵、14 天排期空档、衰减旧文与看板现状</td><td>只读全景</td></tr>
            <tr><td><code>POST /api/plugin/mflow-geo/queue-topic</code><br>MCP: <code>mflow_queue_topic</code></td><td>按空档投喂选题（支持分类、排期日、优先级、多语种）</td><td>幂等入队</td></tr>
            <tr><td><code>POST /api/plugin/mflow-geo/task-claim</code><br>MCP: <code>mflow_claim_task</code></td><td>外部 Agent 认领任务（自动切 <code>writing</code> 并标明 Agent 名）</td><td>防双抢 + 熔断保护</td></tr>
            <tr><td><code>POST /api/plugin/mflow-geo/draft-ingest</code><br>MCP: <code>mflow_submit_draft</code></td><td>提交多语成稿进草稿箱并关联任务</td><td>强制锁定 <code>draft</code> 闸门</td></tr>
            <tr><td><code>POST /api/plugin/mflow-geo/task-move</code><br>MCP: <code>mflow_update_task</code></td><td>改排期、改分类、推进阶段、写分发与引用快照</td><td>外部 Agent 禁止直接 publish</td></tr>
            <tr><td><code>POST /api/plugin/mflow-geo/task-qa</code><br>MCP: <code>mflow_submit_qa</code></td><td>记录每轮质检分与返修意见</td><td>≤3 轮自动熔断</td></tr>
          </tbody>
        </table>
      </div>
      <?php if ($isAdmin): ?>
      <div class="card">
        <h2>外部 Agent Token 与协同角色授权</h2>
        <form method="post">
          <?=csrf_field()?>
          <input type="hidden" name="mf_action" value="save_config">
          <div class="field"><label>外部 Agent Bearer Token（<code>Authorization: Bearer ...</code>）</label><input type="password" name="api_token" value="<?=htmlspecialchars((string)($cfg['api_token'] ?? ''))?>" placeholder="留空或勾选下方重新生成"></div>
          <label style="display:block;margin:8px 0"><input type="checkbox" name="regen_token" value="1"> 保存时重新生成随机 API Token</label>
          <div class="field" style="margin-top:12px">
            <label>允许拖拽看板、修改排期与分类的后台角色（协同白名单）：</label>
            <div style="display:flex;gap:12px;flex-wrap:wrap;margin-top:6px">
              <?php foreach ($allRoles as $rName): ?>
                <label><input type="checkbox" name="collaborator_roles[]" value="<?=htmlspecialchars((string)$rName)?>" <?=in_array((string)$rName, $allowedRoles, true) ? 'checked' : ''?> <?=$rName === 'admin' ? 'disabled checked' : ''?>> <?=htmlspecialchars((string)$rName)?></label>
              <?php endforeach; ?>
            </div>
          </div>
          <button class="btn btn-primary" style="margin-top:12px">保存配置</button>
        </form>
      </div>
      <?php endif; ?>
    <?php endif; ?>

    <div class="mf-toast" id="mf-toast"></div>
    <script>
    (function(){
      var toastEl = document.getElementById('mf-toast');
      function toast(msg, isErr) {
        if (!toastEl) return;
        toastEl.textContent = msg;
        toastEl.style.background = isErr ? '#b91c1c' : '#111827';
        toastEl.style.display = 'block';
        clearTimeout(toastEl._t);
        toastEl._t = setTimeout(function(){ toastEl.style.display = 'none'; }, 2400);
      }
      function moveItem(id, patch, onOk) {
        patch.id = id;
        fetch('/api/plugin/mflow-geo/task-move', {
          method: 'POST',
          headers: {'Content-Type': 'application/json', 'X-CSRF-Token': <?=json_encode($csrfTok)?>},
          body: JSON.stringify(patch)
        }).then(function(r){ return r.json(); }).then(function(d){
          if (d && d.ok) {
            toast('已保存' + (d.data && d.data.article_synced ? '（已同步文章）' : ''));
            if (onOk) onOk(d);
          } else {
            toast((d && (d.error || d.message)) || '保存失败', true);
          }
        }).catch(function(){ toast('网络请求失败', true); });
      }
      var dragged = null;
      document.addEventListener('dragstart', function(e){
        var card = e.target && e.target.closest ? e.target.closest('[data-card-id]') : null;
        if (!card || card.getAttribute('draggable') !== 'true') return;
        dragged = card;
        e.dataTransfer.effectAllowed = 'move';
        e.dataTransfer.setData('text/plain', card.getAttribute('data-card-id') || '');
      });
      // Trello 看板列拖放
      document.querySelectorAll('.mf-col').forEach(function(col){
        col.addEventListener('dragover', function(e){ e.preventDefault(); col.classList.add('mf-drop-over'); });
        col.addEventListener('dragleave', function(){ col.classList.remove('mf-drop-over'); });
        col.addEventListener('drop', function(e){
          e.preventDefault(); col.classList.remove('mf-drop-over');
          if (!dragged) return;
          var id = dragged.getAttribute('data-card-id');
          var stage = col.getAttribute('data-stage');
          var oldCol = dragged.closest('.mf-col');
          col.appendChild(dragged);
          moveItem(id, {stage: stage}, function(){
            [oldCol, col].forEach(function(c){
              if (!c) return;
              var b = c.querySelector('[data-col-count]');
              if (b) b.textContent = String(c.querySelectorAll('.mf-card').length);
            });
          });
        });
      });
      // 发布日历单元格拖放
      document.querySelectorAll('.mf-cal-cell').forEach(function(cell){
        cell.addEventListener('dragover', function(e){ e.preventDefault(); cell.classList.add('mf-drop-over'); });
        cell.addEventListener('dragleave', function(){ cell.classList.remove('mf-drop-over'); });
        cell.addEventListener('drop', function(e){
          e.preventDefault(); cell.classList.remove('mf-drop-over');
          if (!dragged) return;
          var id = dragged.getAttribute('data-card-id');
          var dt = cell.getAttribute('data-date');
          cell.appendChild(dragged);
          cell.classList.remove('mf-cal-empty');
          moveItem(id, {scheduled_date: dt});
        });
      });
      // 卡片内联修改分类 & 排期
      document.querySelectorAll('.mf-cat-sel').forEach(function(sel){
        sel.addEventListener('change', function(){
          moveItem(sel.getAttribute('data-card-id'), {category: sel.value});
        });
      });
      document.querySelectorAll('.mf-date-inp').forEach(function(inp){
        inp.addEventListener('change', function(){
          moveItem(inp.getAttribute('data-card-id'), {scheduled_date: inp.value});
        });
      });
    })();
    </script>
    <?php
});
