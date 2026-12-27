<?php
declare(strict_types=1);
/**
 * MFlowFactory —— MFlow 原生内容工厂核心引擎（Batch 1 · 开放外部 Agent + 可视化看板/日历）
 *
 * 设计理念（已拍板）：
 *   1. 放弃在服务端自造弱 Agent 轮子，改为向任意强外部 Agent（Claude Code / Codex / Cursor / MCP 客户端）
 *      开放全量标准读写接口：读取内容全景（文章现状、语种覆盖、分类分布、14 天排期空档、衰减旧文）、
 *      认领任务、回填草稿与质检结论（强制人工发布闸门 + ≤3 轮质检熔断）。
 *   2. 在 OpenFlow 后台提供直观可拖拽的 Trello 生产看板与发布排期日历，并开放细粒度协同权限给指定角色，
 *      拖拽改状态、改排期或改分类时实时双向同步 SQLite `mf_tasks` 与 OpenFlow 真实文章（`save_article`）。
 */

require_once __DIR__ . '/Database.php';
require_once __DIR__ . '/ProjectProfiles.php';

if (!defined('MFLOW_STAGES')) {
    define('MFLOW_STAGES', [
        'queued',        // 选题池
        'writing',       // 外部 Agent 写作中
        'qa_review',     // 质检 / 返修
        'scheduled',     // 待发布排期
        'published',     // 已发布
        'decay_rework',  // 衰减回炉
    ]);
}

if (!defined('MFLOW_STAGE_LABELS')) {
    define('MFLOW_STAGE_LABELS', [
        'queued'       => '选题池',
        'writing'      => 'Agent 写作中',
        'qa_review'    => '质检返修',
        'scheduled'    => '待发布排期',
        'published'    => '已发布',
        'decay_rework' => '衰减回炉',
    ]);
}

if (!defined('MFLOW_DIST_CHANNELS')) {
    define('MFLOW_DIST_CHANNELS', [
        'blog'        => ['label' => '官网专栏', 'style' => '结构化长文 · SEO/GEO 兼顾'],
        'wechat'      => ['label' => '微信公众号', 'style' => '深度故事 + 排版节奏 + 资料钩子'],
        'xiaohongshu' => ['label' => '小红书', 'style' => '痛点金句标题 + 清单分段 + 标签'],
        'zhihu'       => ['label' => '知乎', 'style' => '专业问答视角 + 一手证据论点'],
        'x'           => ['label' => 'X / Twitter', 'style' => '观点 Thread 串推 + 短句钩子'],
        'linkedin'    => ['label' => 'LinkedIn', 'style' => 'B2B 决策者视角 + 复盘洞察'],
        'newsletter'  => ['label' => '邮件简报', 'style' => '按 UserLoop 人群分群定制正文与 CTA'],
    ]);
}

if (!defined('MFLOW_DIST_STATUSES')) {
    define('MFLOW_DIST_STATUSES', ['planned', 'ready', 'scheduled', 'published']);
}

if (!function_exists('mflow_factory_ensure')) {

    /**
     * 确保 mf_tasks 表与索引存在（按 PDO 实例缓存，支持多库隔离测试）
     */
    function mflow_factory_ensure(): void {
        static $readyConnId = 0;
        $conn = Database::conn();
        $cid = spl_object_id($conn);
        if ($readyConnId === $cid) return;

        $conn->exec("CREATE TABLE IF NOT EXISTS mf_tasks (
            id                TEXT PRIMARY KEY,
            project_id        TEXT NOT NULL DEFAULT 'nownexts',
            title             TEXT NOT NULL DEFAULT '',
            stage             TEXT NOT NULL DEFAULT 'queued',
            category          TEXT NOT NULL DEFAULT '',
            scheduled_date    TEXT NOT NULL DEFAULT '',
            priority          TEXT NOT NULL DEFAULT 'normal',
            languages_json    TEXT NOT NULL DEFAULT '[\"zh\",\"en\"]',
            article_id        TEXT NOT NULL DEFAULT '',
            assigned_agent    TEXT NOT NULL DEFAULT '',
            qa_rounds         INTEGER NOT NULL DEFAULT 0,
            qa_score          INTEGER NOT NULL DEFAULT 0,
            qa_notes          TEXT NOT NULL DEFAULT '',
            circuit_broken    INTEGER NOT NULL DEFAULT 0,
            source            TEXT NOT NULL DEFAULT 'manual',
            source_id         TEXT NOT NULL DEFAULT '',
            source_url        TEXT NOT NULL DEFAULT '',
            excerpt           TEXT NOT NULL DEFAULT '',
            distribution_json TEXT NOT NULL DEFAULT '{}',
            citation_json     TEXT NOT NULL DEFAULT '{}',
            sort_order        INTEGER NOT NULL DEFAULT 0,
            created_at        TEXT NOT NULL DEFAULT '',
            updated_at        TEXT NOT NULL DEFAULT ''
        )");
        $conn->exec("CREATE INDEX IF NOT EXISTS idx_mf_tasks_stage ON mf_tasks(stage, sort_order, updated_at)");
        $conn->exec("CREATE INDEX IF NOT EXISTS idx_mf_tasks_sched ON mf_tasks(scheduled_date)");
        $conn->exec("CREATE INDEX IF NOT EXISTS idx_mf_tasks_art ON mf_tasks(article_id)");

        $conn->exec("CREATE TABLE IF NOT EXISTS mf_distributions (
            id               TEXT PRIMARY KEY,
            project_id       TEXT NOT NULL DEFAULT 'nownexts',
            task_id          TEXT NOT NULL DEFAULT '',
            article_id       TEXT NOT NULL DEFAULT '',
            channel          TEXT NOT NULL DEFAULT 'blog',
            audience_segment TEXT NOT NULL DEFAULT 'all',
            tone             TEXT NOT NULL DEFAULT '',
            lang             TEXT NOT NULL DEFAULT 'zh',
            headline         TEXT NOT NULL DEFAULT '',
            adapted_copy     TEXT NOT NULL DEFAULT '',
            cta              TEXT NOT NULL DEFAULT '',
            utm_campaign     TEXT NOT NULL DEFAULT '',
            status           TEXT NOT NULL DEFAULT 'planned',
            scheduled_date   TEXT NOT NULL DEFAULT '',
            published_url    TEXT NOT NULL DEFAULT '',
            metrics_json     TEXT NOT NULL DEFAULT '{}',
            created_at       TEXT NOT NULL DEFAULT '',
            updated_at       TEXT NOT NULL DEFAULT ''
        )");
        $conn->exec("CREATE INDEX IF NOT EXISTS idx_mf_dist_task ON mf_distributions(task_id, channel)");
        $conn->exec("CREATE INDEX IF NOT EXISTS idx_mf_dist_sched ON mf_distributions(scheduled_date, status)");
        // 兼容老库平滑补齐 project_id 列与索引
        try { $conn->exec("ALTER TABLE mf_tasks ADD COLUMN project_id TEXT NOT NULL DEFAULT 'nownexts'"); } catch (\Throwable $e) {}
        try { $conn->exec("ALTER TABLE mf_distributions ADD COLUMN project_id TEXT NOT NULL DEFAULT 'nownexts'"); } catch (\Throwable $e) {}
        $conn->exec("CREATE INDEX IF NOT EXISTS idx_mf_tasks_proj ON mf_tasks(project_id, stage)");
        $conn->exec("CREATE INDEX IF NOT EXISTS idx_mf_dist_proj ON mf_distributions(project_id, channel)");
        $readyConnId = $cid;
    }

    /**
     * 规范化 mf_tasks 行输出（展开 JSON 字段）
     *
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    function mflow_task_hydrate(array $row): array {
        $langs = json_decode((string)($row['languages_json'] ?? '["zh","en"]'), true);
        $dist = json_decode((string)($row['distribution_json'] ?? '{}'), true);
        $cite = json_decode((string)($row['citation_json'] ?? '{}'), true);
        return [
            'id'             => (string)($row['id'] ?? ''),
            'project_id'     => (string)($row['project_id'] ?? 'nownexts'),
            'title'          => (string)($row['title'] ?? ''),
            'stage'          => (string)($row['stage'] ?? 'queued'),
            'category'       => (string)($row['category'] ?? ''),
            'scheduled_date' => (string)($row['scheduled_date'] ?? ''),
            'priority'       => (string)($row['priority'] ?? 'normal'),
            'languages'      => is_array($langs) ? array_values($langs) : ['zh', 'en'],
            'article_id'     => (string)($row['article_id'] ?? ''),
            'assigned_agent' => (string)($row['assigned_agent'] ?? ''),
            'qa_rounds'      => (int)($row['qa_rounds'] ?? 0),
            'qa_score'       => (int)($row['qa_score'] ?? 0),
            'qa_notes'       => (string)($row['qa_notes'] ?? ''),
            'circuit_broken' => !empty($row['circuit_broken']),
            'source'         => (string)($row['source'] ?? 'manual'),
            'source_id'      => (string)($row['source_id'] ?? ''),
            'url'            => (string)($row['source_url'] ?? ''),
            'excerpt'        => (string)($row['excerpt'] ?? ''),
            'distribution'   => is_array($dist) ? $dist : [],
            'citation'       => is_array($cite) ? $cite : [],
            'sort_order'     => (int)($row['sort_order'] ?? 0),
            'created_at'     => (string)($row['created_at'] ?? ''),
            'updated_at'     => (string)($row['updated_at'] ?? ''),
        ];
    }

    /**
     * 安全读取 OpenFlow 文章列表（优先走轻量缓存索引 get_articles_list，省内存 8× 且毫秒级）
     *
     * @return list<array<string,mixed>>
     */
    function mflow_read_articles(): array {
        if (function_exists('get_articles_list')) {
            return array_values(array_filter(get_articles_list(), 'is_array'));
        }
        if (function_exists('get_articles')) {
            return array_values(array_filter(get_articles(), 'is_array'));
        }
        $file = DATA_DIR . '/articles/index.json';
        if (!is_file($file)) return [];
        $raw = json_decode((string)file_get_contents($file), true);
        return is_array($raw) ? array_values(array_filter($raw, 'is_array')) : [];
    }

    /**
     * 安全读取 OpenFlow 文章分类列表
     *
     * @return list<array<string,mixed>>
     */
    function mflow_read_categories(): array {
        if (function_exists('get_categories')) {
            return array_values(array_filter(get_categories('article'), 'is_array'));
        }
        $file = DATA_DIR . '/categories.json';
        if (!is_file($file)) return [];
        $raw = json_decode((string)file_get_contents($file), true);
        $list = is_array($raw['article'] ?? null) ? $raw['article'] : [];
        return array_values(array_filter($list, 'is_array'));
    }

    /**
     * 幂等创建或更新一条 MFlow 内容生产任务
     *
     * @param array<string,mixed> $in
     * @return array{ok:bool,deduped?:bool,task?:array<string,mixed>,error?:string}
     */
    function mflow_task_upsert(array $in): array {
        mflow_factory_ensure();
        $title = trim((string)($in['title'] ?? ''));
        if ($title === '') return ['ok' => false, 'error' => '缺少任务标题 title'];

        $source = trim((string)($in['source'] ?? 'manual')) ?: 'manual';
        $sourceId = trim((string)($in['source_id'] ?? ''));
        $projectId = project_profile_safe_id((string)($in['project_id'] ?? '')) ?: project_profile_active_id();
        $id = trim((string)($in['id'] ?? ''));
        if ($id === '') {
            $id = 'geo_' . substr(hash('sha256', $projectId . ':' . ($sourceId !== '' ? $source . ':' . $sourceId : $title)), 0, 12);
        }

        $existingRows = Database::query("SELECT * FROM mf_tasks WHERE id = ? LIMIT 1", [$id]);
        $deduped = !empty($existingRows);
        $prev = $deduped ? mflow_task_hydrate($existingRows[0]) : [];

        $stage = trim((string)($in['stage'] ?? ($prev['stage'] ?? 'queued')));
        if (!in_array($stage, MFLOW_STAGES, true)) $stage = 'queued';

        $priority = strtolower(trim((string)($in['priority'] ?? ($prev['priority'] ?? 'normal'))));
        if (!in_array($priority, ['high', 'normal', 'low'], true)) $priority = 'normal';

        $sched = trim((string)($in['scheduled_date'] ?? ($prev['scheduled_date'] ?? '')));
        if ($sched !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $sched)) {
            $ts = strtotime($sched);
            $sched = $ts ? date('Y-m-d', $ts) : '';
        }

        $langs = is_array($in['languages'] ?? null) && $in['languages']
            ? array_values(array_unique(array_map('strval', $in['languages'])))
            : (is_array($prev['languages'] ?? null) ? $prev['languages'] : ['zh', 'en']);

        $category = array_key_exists('category', $in) ? trim((string)$in['category']) : (string)($prev['category'] ?? '');
        $articleId = array_key_exists('article_id', $in) ? trim((string)$in['article_id']) : (string)($prev['article_id'] ?? '');
        $agent = array_key_exists('assigned_agent', $in) ? trim((string)$in['assigned_agent']) : (string)($prev['assigned_agent'] ?? '');
        $qaRounds = isset($in['qa_rounds']) ? max(0, (int)$in['qa_rounds']) : (int)($prev['qa_rounds'] ?? 0);
        $qaScore = isset($in['qa_score']) ? max(0, min(100, (int)$in['qa_score'])) : (int)($prev['qa_score'] ?? 0);
        $qaNotes = array_key_exists('qa_notes', $in) ? (string)$in['qa_notes'] : (string)($prev['qa_notes'] ?? '');
        $circuitBroken = isset($in['circuit_broken'])
            ? (bool)$in['circuit_broken']
            : (!empty($prev['circuit_broken']) || ($qaRounds >= 3 && $qaScore < 80));
        $url = array_key_exists('url', $in) ? trim((string)$in['url']) : (string)($prev['url'] ?? '');
        $excerpt = array_key_exists('excerpt', $in)
            ? mb_substr(trim((string)$in['excerpt']), 0, 600)
            : (string)($prev['excerpt'] ?? '');
        $dist = is_array($in['distribution'] ?? null) ? $in['distribution'] : (is_array($prev['distribution'] ?? null) ? $prev['distribution'] : []);
        $cite = is_array($in['citation'] ?? null) ? $in['citation'] : (is_array($prev['citation'] ?? null) ? $prev['citation'] : []);
        $sortOrder = isset($in['sort_order']) ? (int)$in['sort_order'] : (int)($prev['sort_order'] ?? 0);
        $now = date('c');
        $createdAt = (string)($prev['created_at'] ?? '') ?: $now;

        Database::execute(
            "INSERT OR REPLACE INTO mf_tasks
             (id, project_id, title, stage, category, scheduled_date, priority, languages_json, article_id, assigned_agent,
              qa_rounds, qa_score, qa_notes, circuit_broken, source, source_id, source_url, excerpt,
              distribution_json, citation_json, sort_order, created_at, updated_at)
             VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)",
            [
                $id, $projectId, $title, $stage, $category, $sched, $priority,
                json_encode($langs, JSON_UNESCAPED_UNICODE),
                $articleId, $agent, $qaRounds, $qaScore, $qaNotes, $circuitBroken ? 1 : 0,
                $source, $sourceId, $url, $excerpt,
                json_encode($dist, JSON_UNESCAPED_UNICODE),
                json_encode($cite, JSON_UNESCAPED_UNICODE),
                $sortOrder, $createdAt, $now,
            ]
        );

        $saved = mflow_task_get($id);
        return ['ok' => true, 'deduped' => $deduped, 'task' => $saved ?? []];
    }

    /**
     * 按 ID 读取单条任务
     *
     * @return array<string,mixed>|null
     */
    function mflow_task_get(string $id): ?array {
        mflow_factory_ensure();
        $rows = Database::query("SELECT * FROM mf_tasks WHERE id = ? LIMIT 1", [$id]);
        return $rows ? mflow_task_hydrate($rows[0]) : null;
    }

    /**
     * 查询任务列表（支持按 stage / category / assigned_agent / search 筛选）
     *
     * @param array<string,mixed> $filters
     * @return list<array<string,mixed>>
     */
    function mflow_task_list(array $filters = [], int $limit = 200): array {
        mflow_factory_ensure();
        $limit = max(1, min(1000, $limit));
        $where = [];
        $params = [];
        $projFilter = array_key_exists('project_id', $filters)
            ? trim((string)$filters['project_id'])
            : project_profile_active_id();
        if ($projFilter !== '' && $projFilter !== '*') {
            $where[] = 'project_id = ?';
            $params[] = $projFilter;
        }
        if (!empty($filters['stage']) && in_array((string)$filters['stage'], MFLOW_STAGES, true)) {
            $where[] = 'stage = ?';
            $params[] = (string)$filters['stage'];
        }
        if (isset($filters['category']) && $filters['category'] !== '') {
            $where[] = 'category = ?';
            $params[] = (string)$filters['category'];
        }
        if (!empty($filters['assigned_agent'])) {
            $where[] = 'assigned_agent = ?';
            $params[] = (string)$filters['assigned_agent'];
        }
        if (!empty($filters['search'])) {
            $where[] = '(title LIKE ? OR excerpt LIKE ? OR id LIKE ?)';
            $q = '%' . (string)$filters['search'] . '%';
            $params[] = $q;
            $params[] = $q;
            $params[] = $q;
        }
        $sql = "SELECT * FROM mf_tasks";
        if ($where) $sql .= " WHERE " . implode(' AND ', $where);
        $sql .= " ORDER BY sort_order ASC, updated_at DESC LIMIT {$limit}";
        $rows = Database::query($sql, $params);
        return array_map('mflow_task_hydrate', $rows);
    }

    /**
     * 拖拽/变更任务或文章的阶段、排期、分类、负责人、分发与引用状态，
     * 并自动双向同步回 OpenFlow 真实文章（save_article）。
     *
     * 硬闸门：外部 Agent（actor 以 agent: / mcp: 开头）禁止直接将任务或文章推到 published。
     *
     * @param array<string,mixed> $patch
     * @return array<string,mixed>
     */
    function mflow_task_move(string $taskOrArticleId, array $patch, string $actor = 'admin'): array {
        mflow_factory_ensure();
        $isExternalAgent = str_starts_with($actor, 'agent:') || str_starts_with($actor, 'mcp:');

        // 1. 禁止外部 Agent 绕过人工发布闸门
        if ($isExternalAgent && (($patch['stage'] ?? '') === 'published' || ($patch['status'] ?? '') === 'published')) {
            return ['ok' => false, 'error' => 'publish_gate_human_only'];
        }

        // 2. 支持直接拖拽未建任务的 OpenFlow 文章（前缀 "article:{id}"）
        if (str_starts_with($taskOrArticleId, 'article:')) {
            $artId = substr($taskOrArticleId, 8);
            $art = function_exists('get_article') ? get_article($artId) : null;
            if (!$art) return ['ok' => false, 'error' => 'article_not_found'];

            // 查是否已有对应 mf_tasks，否则自动建一条关联任务
            $existing = Database::query("SELECT id FROM mf_tasks WHERE article_id = ? LIMIT 1", [$artId]);
            if ($existing) {
                $taskOrArticleId = (string)$existing[0]['id'];
            } else {
                $artStatus = (string)($art['status'] ?? 'draft');
                $initStage = $artStatus === 'published' ? 'published' : ($artStatus === 'scheduled' ? 'scheduled' : 'qa_review');
                $created = mflow_task_upsert([
                    'id'             => 'artlink_' . substr(hash('sha256', $artId), 0, 10),
                    'title'          => (string)($art['title'] ?? $artId),
                    'stage'          => $initStage,
                    'category'       => (string)($art['category'] ?? ''),
                    'scheduled_date' => substr((string)($art['publish_at'] ?? $art['created_at'] ?? ''), 0, 10),
                    'article_id'     => $artId,
                    'source'         => 'openflow_article',
                    'source_id'      => $artId,
                ]);
                if (empty($created['ok'])) return $created;
                $taskOrArticleId = (string)$created['task']['id'];
            }
        }

        $task = mflow_task_get($taskOrArticleId);
        if (!$task) return ['ok' => false, 'error' => 'task_not_found'];

        $sets = [];
        $params = [];
        $nextStage = (string)$task['stage'];
        $nextCategory = (string)$task['category'];
        $nextSched = (string)$task['scheduled_date'];

        if (isset($patch['stage'])) {
            $st = trim((string)$patch['stage']);
            if (!in_array($st, MFLOW_STAGES, true)) {
                return ['ok' => false, 'error' => 'invalid_stage:' . $st];
            }
            $nextStage = $st;
            $sets[] = 'stage = ?';
            $params[] = $st;
        }
        if (array_key_exists('category', $patch)) {
            $nextCategory = trim((string)$patch['category']);
            $sets[] = 'category = ?';
            $params[] = $nextCategory;
        }
        if (array_key_exists('scheduled_date', $patch)) {
            $rawDate = trim((string)$patch['scheduled_date']);
            if ($rawDate === '') {
                $nextSched = '';
            } elseif (preg_match('/^\d{4}-\d{2}-\d{2}$/', $rawDate)) {
                $nextSched = $rawDate;
            } else {
                $ts = strtotime($rawDate);
                if (!$ts) return ['ok' => false, 'error' => 'invalid_scheduled_date'];
                $nextSched = date('Y-m-d', $ts);
            }
            $sets[] = 'scheduled_date = ?';
            $params[] = $nextSched;
        }
        if (isset($patch['priority']) && in_array((string)$patch['priority'], ['high', 'normal', 'low'], true)) {
            $sets[] = 'priority = ?';
            $params[] = (string)$patch['priority'];
        }
        if (array_key_exists('assigned_agent', $patch)) {
            $sets[] = 'assigned_agent = ?';
            $params[] = trim((string)$patch['assigned_agent']);
        }
        if (isset($patch['sort_order'])) {
            $sets[] = 'sort_order = ?';
            $params[] = (int)$patch['sort_order'];
        }
        if (array_key_exists('article_id', $patch)) {
            $sets[] = 'article_id = ?';
            $params[] = trim((string)$patch['article_id']);
            $task['article_id'] = trim((string)$patch['article_id']);
        }
        if (is_array($patch['distribution'] ?? null)) {
            $mergedDist = array_merge((array)$task['distribution'], $patch['distribution']);
            $sets[] = 'distribution_json = ?';
            $params[] = json_encode($mergedDist, JSON_UNESCAPED_UNICODE);
        }
        if (is_array($patch['citation'] ?? null)) {
            $mergedCite = array_merge((array)$task['citation'], $patch['citation']);
            $sets[] = 'citation_json = ?';
            $params[] = json_encode($mergedCite, JSON_UNESCAPED_UNICODE);
        }
        if (isset($patch['title']) && trim((string)$patch['title']) !== '') {
            $sets[] = 'title = ?';
            $params[] = trim((string)$patch['title']);
        }

        $now = date('c');
        $sets[] = 'updated_at = ?';
        $params[] = $now;
        $params[] = $taskOrArticleId;

        Database::execute("UPDATE mf_tasks SET " . implode(', ', $sets) . " WHERE id = ?", $params);

        // 3. 双向同步回 OpenFlow 真实文章（分类 / 排期 / 状态）
        $articleSynced = false;
        $linkedArtId = (string)($task['article_id'] ?? '');
        if ($linkedArtId !== '' && function_exists('get_article') && function_exists('save_article')) {
            $art = get_article($linkedArtId);
            if (is_array($art)) {
                $artUpdate = ['updated_at' => date('Y-m-d H:i:s')];
                if (array_key_exists('category', $patch)) {
                    $artUpdate['category'] = $nextCategory;
                }
                if (array_key_exists('scheduled_date', $patch)) {
                    $artUpdate['publish_at'] = $nextSched !== '' ? ($nextSched . ' 09:00:00') : '';
                }
                if (isset($patch['stage'])) {
                    if ($nextStage === 'published' && !$isExternalAgent) {
                        $artUpdate['status'] = 'published';
                    } elseif ($nextStage === 'scheduled') {
                        $artUpdate['status'] = 'scheduled';
                        if (empty($art['publish_at']) && $nextSched !== '') {
                            $artUpdate['publish_at'] = $nextSched . ' 09:00:00';
                        }
                    } elseif (in_array($nextStage, ['queued', 'writing', 'qa_review'], true) && ($art['status'] ?? '') !== 'published') {
                        $artUpdate['status'] = 'draft';
                    }
                }
                $articleSynced = save_article($linkedArtId, $artUpdate);
            }
        }

        return [
            'ok'             => true,
            'task'           => mflow_task_get($taskOrArticleId),
            'article_synced' => $articleSynced,
        ];
    }

    /**
     * 外部 Agent 认领选题任务（queued / decay_rework → writing）
     *
     * @return array<string,mixed>
     */
    function mflow_agent_claim_task(string $taskId, string $agentName, bool $force = false): array {
        $task = mflow_task_get($taskId);
        if (!$task) return ['ok' => false, 'error' => 'task_not_found'];
        $agentName = trim($agentName);
        if ($agentName === '') return ['ok' => false, 'error' => 'missing_agent_name'];

        if (!$force && !empty($task['assigned_agent']) && $task['assigned_agent'] !== $agentName && $task['stage'] === 'writing') {
            return ['ok' => false, 'error' => 'already_claimed_by:' . $task['assigned_agent']];
        }
        if (!empty($task['circuit_broken']) && !$force) {
            return ['ok' => false, 'error' => 'circuit_broken_requires_human_review'];
        }

        return mflow_task_move($taskId, [
            'stage'          => 'writing',
            'assigned_agent' => $agentName,
        ], 'agent:' . $agentName);
    }

    /**
     * 提交一轮质检结果（≤3 轮熔断：第 3 轮仍未通过则触发 circuit_broken=1，停止自动返修交由人工接管）
     *
     * @return array<string,mixed>
     */
    function mflow_submit_qa(string $taskId, int $score, string $notes = '', bool $passed = false): array {
        $task = mflow_task_get($taskId);
        if (!$task) return ['ok' => false, 'error' => 'task_not_found'];

        $score = max(0, min(100, $score));
        $rounds = (int)$task['qa_rounds'] + 1;
        $circuitBroken = !$passed && $rounds >= 3;
        $nextStage = $passed ? 'scheduled' : 'qa_review';
        $now = date('c');

        Database::execute(
            "UPDATE mf_tasks SET qa_rounds = ?, qa_score = ?, qa_notes = ?, circuit_broken = ?, stage = ?, updated_at = ? WHERE id = ?",
            [$rounds, $score, $notes, $circuitBroken ? 1 : 0, $nextStage, $now, $taskId]
        );

        return [
            'ok'             => true,
            'task_id'        => $taskId,
            'qa_rounds'      => $rounds,
            'qa_score'       => $score,
            'passed'         => $passed,
            'circuit_broken' => $circuitBroken,
            'stage'          => $nextStage,
            'task'           => mflow_task_get($taskId),
        ];
    }

    /**
     * 生成给外部强 Agent 读取的「内容全景快照」（单次 API / MCP 调用掌握全局）
     *
     * @param array<string,mixed> $opts  decay_days(int=90), gap_days(int=14), recent_limit(int=30)
     * @return array<string,mixed>
     */
    function mflow_content_snapshot(array $opts = []): array {
        mflow_factory_ensure();
        $decayDays = max(14, (int)($opts['decay_days'] ?? 90));
        $gapWindowDays = max(3, min(60, (int)($opts['gap_days'] ?? 14)));
        $recentLimit = max(5, min(100, (int)($opts['recent_limit'] ?? 30)));
        $nowTs = isset($opts['now_ts']) ? (int)$opts['now_ts'] : time();
        $projectId = project_profile_safe_id((string)($opts['project_id'] ?? '')) ?: project_profile_active_id();
        $profile = project_profile_get($projectId) ?? project_profile_active();
        $isLocalCms = (($profile['cms']['driver'] ?? 'openflow_local') === 'openflow_local');

        $articles = $isLocalCms ? mflow_read_articles() : [];
        $categories = mflow_read_categories();
        $tasks = mflow_task_list(['project_id' => $projectId], 500);

        $byStatus = ['published' => 0, 'draft' => 0, 'scheduled' => 0, 'other' => 0];
        $byCategory = [];
        $byLang = [];
        $scheduledCountByDay = [];
        $decayCandidates = [];
        $decayCutoffTs = $nowTs - $decayDays * 86400;

        foreach ($articles as $a) {
            $st = (string)($a['status'] ?? 'draft');
            if (isset($byStatus[$st])) $byStatus[$st]++;
            else $byStatus['other']++;

            $cat = trim((string)($a['category'] ?? '')) ?: '_uncategorized';
            $byCategory[$cat] = ($byCategory[$cat] ?? 0) + 1;

            $lang = trim((string)($a['lang'] ?? 'zh')) ?: 'zh';
            $byLang[$lang] = ($byLang[$lang] ?? 0) + 1;

            $pubDate = substr((string)($a['publish_at'] ?? ''), 0, 10);
            if ($pubDate !== '') {
                $scheduledCountByDay[$pubDate] = ($scheduledCountByDay[$pubDate] ?? 0) + 1;
            }

            if ($st === 'published') {
                $refDate = (string)($a['updated_at'] ?? $a['created_at'] ?? '');
                $refTs = $refDate !== '' ? (strtotime($refDate) ?: 0) : 0;
                if ($refTs > 0 && $refTs <= $decayCutoffTs) {
                    $decayCandidates[] = [
                        'article_id' => (string)($a['id'] ?? ''),
                        'title'      => (string)($a['title'] ?? ''),
                        'slug'       => (string)($a['slug'] ?? ''),
                        'category'   => (string)($a['category'] ?? ''),
                        'lang'       => $lang,
                        'updated_at' => $refDate,
                        'age_days'   => (int)floor(($nowTs - $refTs) / 86400),
                    ];
                }
            }
        }

        // 按老化天数降序
        usort($decayCandidates, fn(array $x, array $y): int => $y['age_days'] <=> $x['age_days']);

        $pipelineByStage = array_fill_keys(MFLOW_STAGES, 0);
        $circuitBrokenCount = 0;
        foreach ($tasks as $t) {
            $st = (string)$t['stage'];
            $pipelineByStage[$st] = ($pipelineByStage[$st] ?? 0) + 1;
            if (!empty($t['circuit_broken'])) $circuitBrokenCount++;
            $sd = (string)($t['scheduled_date'] ?? '');
            if ($sd !== '') {
                $scheduledCountByDay[$sd] = ($scheduledCountByDay[$sd] ?? 0) + 1;
            }
        }

        // 计算未来 N 天排期空档，供外部 Agent 智能插空排期
        $calendarDays = [];
        $gapDays = [];
        for ($i = 0; $i < $gapWindowDays; $i++) {
            $d = date('Y-m-d', $nowTs + $i * 86400);
            $cnt = $scheduledCountByDay[$d] ?? 0;
            $calendarDays[$d] = $cnt;
            if ($cnt === 0) $gapDays[] = $d;
        }

        // 最近文章摘要（精简字段，省外部 Agent token）
        usort($articles, fn(array $x, array $y): int => strcmp((string)($y['updated_at'] ?? $y['created_at'] ?? ''), (string)($x['updated_at'] ?? $x['created_at'] ?? '')));
        $recentArticles = [];
        foreach (array_slice($articles, 0, $recentLimit) as $a) {
            $recentArticles[] = [
                'id'         => (string)($a['id'] ?? ''),
                'title'      => (string)($a['title'] ?? ''),
                'slug'       => (string)($a['slug'] ?? ''),
                'status'     => (string)($a['status'] ?? 'draft'),
                'category'   => (string)($a['category'] ?? ''),
                'lang'       => (string)($a['lang'] ?? 'zh'),
                'publish_at' => (string)($a['publish_at'] ?? ''),
                'updated_at' => (string)($a['updated_at'] ?? $a['created_at'] ?? ''),
            ];
        }

        return [
            'ok'               => true,
            'project_id'       => $projectId,
            'project_name'     => (string)($profile['name'] ?? $projectId),
            'cms_driver'       => (string)($profile['cms']['driver'] ?? 'openflow_local'),
            'generated_at'     => gmdate('Y-m-d\TH:i:s\Z', $nowTs),
            'articles_summary' => [
                'total'       => count($articles),
                'by_status'   => $byStatus,
                'by_category' => $byCategory,
                'by_lang'     => $byLang,
            ],
            'categories'       => $categories,
            'pipeline'         => [
                'total'          => count($tasks),
                'by_stage'       => $pipelineByStage,
                'circuit_broken' => $circuitBrokenCount,
                'tasks'          => array_slice($tasks, 0, 80),
            ],
            'calendar'         => [
                'window_days' => $gapWindowDays,
                'by_day'      => $calendarDays,
                'gap_days'    => $gapDays,
            ],
            'distributions'    => mflow_distribution_matrix('', $projectId),
            'decay_candidates' => array_slice($decayCandidates, 0, 30),
            'recent_articles'  => $recentArticles,
        ];
    }

    /**
     * 创建或更新一条个性化多渠道分发变体（支持按渠道、受众分群、语气、语种与错峰排期定制）
     * 外部 Agent 允许提交 planned/ready/scheduled，严禁绕过人工发布闸门直接标 published。
     *
     * @param array<string,mixed> $in
     * @return array<string,mixed>
     */
    function mflow_distribution_upsert(array $in, string $actor = 'admin'): array {
        mflow_factory_ensure();
        $isExternalAgent = str_starts_with($actor, 'agent:') || str_starts_with($actor, 'mcp:');

        $taskId = trim((string)($in['task_id'] ?? ''));
        $articleId = trim((string)($in['article_id'] ?? ''));
        $projectId = project_profile_safe_id((string)($in['project_id'] ?? '')) ?: project_profile_active_id();
        $channel = strtolower(trim((string)($in['channel'] ?? 'blog')));
        if (!isset(MFLOW_DIST_CHANNELS[$channel])) $channel = 'blog';
        $segment = trim((string)($in['audience_segment'] ?? 'all')) ?: 'all';
        $lang = strtolower(trim((string)($in['lang'] ?? 'zh'))) ?: 'zh';

        $id = trim((string)($in['id'] ?? ''));
        if ($id === '') {
            $seed = $projectId . '|' . ($taskId !== '' ? $taskId : ($articleId !== '' ? $articleId : (string)($in['headline'] ?? 'dist')))
                . '|' . $channel . '|' . $segment . '|' . $lang;
            $id = 'dist_' . substr(hash('sha256', $seed), 0, 12);
        }

        $prevRows = Database::query("SELECT * FROM mf_distributions WHERE id = ? LIMIT 1", [$id]);
        $prev = $prevRows ? $prevRows[0] : [];

        $status = strtolower(trim((string)($in['status'] ?? ($prev['status'] ?? 'planned'))));
        if (!in_array($status, MFLOW_DIST_STATUSES, true)) $status = 'planned';
        if ($isExternalAgent && $status === 'published') {
            return ['ok' => false, 'error' => 'publish_gate_human_only'];
        }

        $sched = array_key_exists('scheduled_date', $in)
            ? trim((string)$in['scheduled_date'])
            : (string)($prev['scheduled_date'] ?? '');
        if ($sched !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $sched)) {
            $ts = strtotime($sched);
            $sched = $ts ? date('Y-m-d', $ts) : '';
        }

        $tone = array_key_exists('tone', $in) ? trim((string)$in['tone']) : (string)($prev['tone'] ?? '');
        $headline = array_key_exists('headline', $in) ? trim((string)$in['headline']) : (string)($prev['headline'] ?? '');
        $copy = array_key_exists('adapted_copy', $in) ? (string)$in['adapted_copy'] : (string)($prev['adapted_copy'] ?? '');
        $cta = array_key_exists('cta', $in) ? trim((string)$in['cta']) : (string)($prev['cta'] ?? '');
        $utm = trim((string)($in['utm_campaign'] ?? ($prev['utm_campaign'] ?? '')));
        if ($utm === '') {
            $utm = 'mf_' . $channel . '_' . preg_replace('/[^a-z0-9_-]/i', '', $segment) . '_' . substr($id, 5, 6);
        }
        $pubUrl = array_key_exists('published_url', $in) ? trim((string)$in['published_url']) : (string)($prev['published_url'] ?? '');
        $prevMetrics = json_decode((string)($prev['metrics_json'] ?? '{}'), true);
        if (!is_array($prevMetrics)) $prevMetrics = [];
        $metrics = is_array($in['metrics'] ?? null) ? array_merge($prevMetrics, $in['metrics']) : $prevMetrics;

        $now = date('c');
        $createdAt = (string)($prev['created_at'] ?? '') ?: $now;

        Database::execute(
            "INSERT OR REPLACE INTO mf_distributions
             (id, project_id, task_id, article_id, channel, audience_segment, tone, lang, headline, adapted_copy, cta,
              utm_campaign, status, scheduled_date, published_url, metrics_json, created_at, updated_at)
             VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)",
            [
                $id, $projectId, $taskId, $articleId, $channel, $segment, $tone, $lang, $headline, $copy, $cta,
                $utm, $status, $sched, $pubUrl,
                json_encode($metrics, JSON_UNESCAPED_UNICODE),
                $createdAt, $now,
            ]
        );

        // 顺带同步到所属任务的 distribution 摘要
        if ($taskId !== '' && mflow_task_get($taskId) !== null) {
            mflow_task_move($taskId, ['distribution' => [$channel . ':' . $segment => $status]], $actor);
        }

        $saved = Database::query("SELECT * FROM mf_distributions WHERE id = ? LIMIT 1", [$id]);
        $row = $saved ? $saved[0] : [];
        if ($row) $row['metrics'] = json_decode((string)($row['metrics_json'] ?? '{}'), true) ?: [];
        return ['ok' => true, 'distribution' => $row];
    }

    /**
     * 查询个性化分发变体列表
     *
     * @param array<string,mixed> $filters
     * @return list<array<string,mixed>>
     */
    function mflow_distribution_list(array $filters = [], int $limit = 100): array {
        mflow_factory_ensure();
        $limit = max(1, min(500, $limit));
        $where = [];
        $params = [];
        $projFilter = array_key_exists('project_id', $filters)
            ? trim((string)$filters['project_id'])
            : project_profile_active_id();
        if ($projFilter !== '' && $projFilter !== '*') {
            $where[] = 'project_id = ?';
            $params[] = $projFilter;
        }
        foreach (['task_id', 'article_id', 'channel', 'audience_segment', 'status', 'scheduled_date'] as $col) {
            if (!empty($filters[$col])) {
                $where[] = "{$col} = ?";
                $params[] = (string)$filters[$col];
            }
        }
        $sql = "SELECT * FROM mf_distributions";
        if ($where) $sql .= " WHERE " . implode(' AND ', $where);
        $sql .= " ORDER BY updated_at DESC LIMIT {$limit}";
        $rows = Database::query($sql, $params);
        foreach ($rows as &$r) {
            $r['metrics'] = json_decode((string)($r['metrics_json'] ?? '{}'), true) ?: [];
        }
        unset($r);
        return $rows;
    }

    /**
     * 统计个性化多渠道分发覆盖矩阵（按渠道 + 受众分群 + 状态汇总，供外部 Agent 识别分发缺口）
     *
     * @return array<string,mixed>
     */
    function mflow_distribution_matrix(string $taskId = '', ?string $projectId = null): array {
        mflow_factory_ensure();
        $f = [];
        if ($taskId !== '') $f['task_id'] = $taskId;
        if ($projectId !== null) $f['project_id'] = $projectId;
        $rows = mflow_distribution_list($f, 500);
        $byChannel = [];
        foreach (array_keys(MFLOW_DIST_CHANNELS) as $ch) {
            $byChannel[$ch] = ['planned' => 0, 'ready' => 0, 'scheduled' => 0, 'published' => 0, 'total' => 0];
        }
        $bySegment = [];
        foreach ($rows as $r) {
            $ch = (string)($r['channel'] ?? 'blog');
            $st = (string)($r['status'] ?? 'planned');
            $seg = (string)($r['audience_segment'] ?? 'all');
            if (!isset($byChannel[$ch])) $byChannel[$ch] = ['planned' => 0, 'ready' => 0, 'scheduled' => 0, 'published' => 0, 'total' => 0];
            if (isset($byChannel[$ch][$st])) $byChannel[$ch][$st]++;
            $byChannel[$ch]['total']++;
            $bySegment[$seg] = ($bySegment[$seg] ?? 0) + 1;
        }
        return [
            'total'      => count($rows),
            'channels'   => MFLOW_DIST_CHANNELS,
            'by_channel' => $byChannel,
            'by_segment' => $bySegment,
        ];
    }

    /**
     * 组装 Trello 看板数据（合并 mf_tasks 与最近未关联的 OpenFlow 草稿/定时文章）
     *
     * @param array<string,mixed> $filters
     * @return array<string,list<array<string,mixed>>>
     */
    function mflow_board_columns(array $filters = []): array {
        $tasks = mflow_task_list($filters, 300);
        $cols = array_fill_keys(MFLOW_STAGES, []);
        $linkedArtIds = [];

        foreach ($tasks as $t) {
            $st = (string)$t['stage'];
            if (!isset($cols[$st])) $st = 'queued';
            $cols[$st][] = $t;
            if (!empty($t['article_id'])) $linkedArtIds[$t['article_id']] = true;
        }

        // 仅当当前项目使用本地 OpenFlow CMS 时才投影本地文章，避免本地文章串入外部 CMS 项目看板
        $projId = project_profile_safe_id((string)($filters['project_id'] ?? '')) ?: project_profile_active_id();
        $projProf = project_profile_get($projId) ?? project_profile_active();
        if (!empty($filters['tasks_only']) || (($projProf['cms']['driver'] ?? 'openflow_local') !== 'openflow_local')) return $cols;
        $catFilter = (string)($filters['category'] ?? '');
        $search = strtolower(trim((string)($filters['search'] ?? '')));
        $articles = mflow_read_articles();
        usort($articles, fn(array $x, array $y): int => strcmp((string)($y['updated_at'] ?? $y['created_at'] ?? ''), (string)($x['updated_at'] ?? $x['created_at'] ?? '')));
        $projectedPerCol = [];
        foreach ($articles as $a) {
            $aid = (string)($a['id'] ?? '');
            if ($aid === '' || isset($linkedArtIds[$aid])) continue;
            $cat = (string)($a['category'] ?? '');
            if ($catFilter !== '' && $cat !== $catFilter) continue;
            $title = (string)($a['title'] ?? '');
            if ($search !== '' && !str_contains(strtolower($title), $search)) continue;

            $st = (string)($a['status'] ?? 'draft');
            $col = $st === 'published' ? 'published' : ($st === 'scheduled' ? 'scheduled' : 'qa_review');
            if (($projectedPerCol[$col] ?? 0) >= 12) continue;
            $projectedPerCol[$col] = ($projectedPerCol[$col] ?? 0) + 1;
            $cols[$col][] = [
                'id'             => 'article:' . $aid,
                'title'          => $title,
                'stage'          => $col,
                'category'       => $cat,
                'scheduled_date' => substr((string)($a['publish_at'] ?? $a['created_at'] ?? ''), 0, 10),
                'priority'       => 'normal',
                'languages'      => [(string)($a['lang'] ?? 'zh')],
                'article_id'     => $aid,
                'assigned_agent' => '',
                'qa_rounds'      => 0,
                'qa_score'       => (int)($a['qa_score'] ?? 0),
                'circuit_broken' => false,
                'source'         => 'openflow_article',
                'is_article'     => true,
            ];
        }

        return $cols;
    }

    /**
     * 组装按月排期日历数据（日期 → 卡片数组）
     *
     * @return array{month:string,days_in_month:int,first_weekday:int,by_date:array<string,list<array<string,mixed>>>,unscheduled:list<array<string,mixed>>}
     */
    function mflow_calendar_month(string $month = ''): array {
        if (!preg_match('/^\d{4}-\d{2}$/', $month)) {
            $month = date('Y-m');
        }
        $firstTs = strtotime($month . '-01') ?: time();
        $daysInMonth = (int)date('t', $firstTs);
        $firstWeekday = (int)date('w', $firstTs); // 0=周日 .. 6=周六

        $byDate = [];
        for ($d = 1; $d <= $daysInMonth; $d++) {
            $byDate[sprintf('%s-%02d', $month, $d)] = [];
        }
        $unscheduled = [];

        $cols = mflow_board_columns([]);
        foreach ($cols as $items) {
            foreach ($items as $item) {
                $sd = (string)($item['scheduled_date'] ?? '');
                if ($sd !== '' && isset($byDate[$sd])) {
                    $byDate[$sd][] = $item;
                } elseif ($sd === '' && ($item['stage'] ?? '') !== 'published') {
                    $unscheduled[] = $item;
                }
            }
        }

        return [
            'month'         => $month,
            'days_in_month' => $daysInMonth,
            'first_weekday' => $firstWeekday,
            'by_date'       => $byDate,
            'unscheduled'   => array_slice($unscheduled, 0, 30),
        ];
    }

    /**
     * 一次性幂等收编旧版 topic-queue.json 到 SQLite mf_tasks
     *
     * @return array{migrated:bool,count:int}
     */
    function mflow_migrate_legacy_topics(string $legacyFile): array {
        mflow_factory_ensure();
        $marker = dirname($legacyFile) . '/.mf_topics_migrated';
        if (is_file($marker) || !is_file($legacyFile)) {
            return ['migrated' => false, 'count' => 0];
        }
        $list = json_decode((string)@file_get_contents($legacyFile), true);
        if (!is_array($list) || !$list) {
            return ['migrated' => false, 'count' => 0];
        }
        $count = 0;
        foreach ($list as $t) {
            if (!is_array($t) || empty($t['title'])) continue;
            $oldStatus = (string)($t['status'] ?? 'queued');
            $stage = match ($oldStatus) {
                'processing' => 'writing',
                'drafted'    => 'qa_review',
                'published'  => 'published',
                default      => 'queued',
            };
            $r = mflow_task_upsert(array_merge($t, ['stage' => $stage]));
            if (!empty($r['ok'])) $count++;
        }
        @mkdir(dirname($marker), 0755, true);
        @file_put_contents($marker, json_encode(['migrated_at' => date('c'), 'count' => $count]));
        return ['migrated' => true, 'count' => $count];
    }

    /**
     * 5 路选题信号统一汇入目录（Step 3 减法降噪：消除多头选题池）
     *
     * @return array<string,array{label:string,url:string,sources:list<string>}>
     */
    function mflow_topic_source_catalog(): array {
        return [
            'inflow' => [
                'label'   => '洞澜 inFlow 情报',
                'url'     => '/content-hub?tab=seo&sub=feed',
                'sources' => ['inflow', 'inflow_insight', 'insight'],
            ],
            'trend_radar' => [
                'label'   => '热点雷达',
                'url'     => '/trend-radar',
                'sources' => ['trend_radar', 'radar'],
            ],
            'product_scout' => [
                'label'   => '产品发现 Loop',
                'url'     => '/product-scout',
                'sources' => ['product_scout', 'scout'],
            ],
            'zerozen_clip' => [
                'label'   => '零真 ZeroZen 剪藏',
                'url'     => '/content-hub?tab=mflow',
                'sources' => ['zerozen_clip', 'zerozen'],
            ],
            'seo_gap' => [
                'label'   => 'SEO 衰减 / AI 引用缺口',
                'url'     => '/content-hub?tab=seo&sub=reports',
                'sources' => ['seo_report', 'ai_citation_gap', 'decay_audit'],
            ],
        ];
    }

    /**
     * 规范化信号来源名 → 统一写入 MFlow 选题池（幂等去重）
     *
     * @param array<string,mixed> $payload
     * @return array{ok:bool,source?:string,deduped?:bool,task?:array<string,mixed>,error?:string}
     */
    function mflow_intake_topic_signal(string $source, array $payload): array {
        $alias = [
            'radar'          => 'trend_radar',
            'scout'          => 'product_scout',
            'zerozen'        => 'zerozen_clip',
            'inflow_insight' => 'inflow',
            'insight'        => 'inflow',
        ];
        $norm = strtolower(trim($source));
        if ($norm === '') $norm = 'manual';
        $norm = $alias[$norm] ?? $norm;

        $title = trim((string)($payload['title'] ?? ($payload['topic'] ?? '')));
        if ($title === '') {
            return ['ok' => false, 'error' => '缺少选题标题 title'];
        }
        $sourceId = trim((string)($payload['source_id'] ?? ''));
        if ($sourceId === '') {
            $sourceId = $norm . ':' . substr(hash('sha256', mb_strtolower($title)), 0, 12);
        }
        $stage = trim((string)($payload['stage'] ?? 'queued'));
        if (!in_array($stage, MFLOW_STAGES, true)) $stage = 'queued';

        $excerpt = trim((string)($payload['excerpt'] ?? ''));
        if ($excerpt === '') {
            $parts = array_filter([
                trim((string)($payload['angle'] ?? '')),
                trim((string)($payload['why'] ?? '')),
                trim((string)($payload['summary'] ?? '')),
            ]);
            $excerpt = implode(' · ', $parts);
        }

        $res = mflow_task_upsert(array_merge($payload, [
            'title'     => mb_substr($title, 0, 140),
            'source'    => $norm,
            'source_id' => $sourceId,
            'stage'     => $stage,
            'excerpt'   => $excerpt,
        ]));
        if (!empty($res['ok'])) {
            $res['source'] = $norm;
        }
        return $res;
    }

    /**
     * 统计 5 路选题信号在统一 MFlow 选题池中的实时汇入分布
     *
     * @return array{total:int,streams:array<string,array{key:string,label:string,url:string,count:int}>,other:int}
     */
    function mflow_topic_source_stats(string $projectId = ''): array {
        mflow_factory_ensure();
        $proj = $projectId !== '' ? $projectId : project_profile_active_id();
        $where = ($proj !== '' && $proj !== '*') ? ' WHERE project_id = ?' : '';
        $params = ($proj !== '' && $proj !== '*') ? [$proj] : [];
        $rows = Database::query("SELECT source, COUNT(*) AS cnt FROM mf_tasks{$where} GROUP BY source", $params);
        $raw = [];
        $total = 0;
        foreach ($rows as $r) {
            $src = strtolower(trim((string)($r['source'] ?? 'manual')));
            $cnt = (int)($r['cnt'] ?? 0);
            $raw[$src] = ($raw[$src] ?? 0) + $cnt;
            $total += $cnt;
        }
        $catalog = mflow_topic_source_catalog();
        $streams = [];
        $mapped = 0;
        foreach ($catalog as $key => $meta) {
            $c = 0;
            foreach ($meta['sources'] as $s) {
                $c += (int)($raw[$s] ?? 0);
            }
            $mapped += $c;
            $streams[$key] = [
                'key'   => $key,
                'label' => $meta['label'],
                'url'   => $meta['url'],
                'count' => $c,
            ];
        }
        return [
            'total'   => $total,
            'streams' => $streams,
            'other'   => max(0, $total - $mapped),
        ];
    }
}
