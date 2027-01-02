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
        'video'       => ['label' => '视频号', 'style' => '标题≤30 字 · 简介≤80 字 · 外链放评论区'],
        'douyin'      => ['label' => '抖音', 'style' => '前 3 秒钩子 · 短句口播 · 话题标签'],
        'bilibili'    => ['label' => 'B站', 'style' => '简介分区导语 + 章节时间轴 + 资料链接'],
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
            content_type      TEXT NOT NULL DEFAULT 'article',
            object_id         TEXT NOT NULL DEFAULT '',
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
            audience_segment_id TEXT NOT NULL DEFAULT '',
            status           TEXT NOT NULL DEFAULT 'planned',
            scheduled_date   TEXT NOT NULL DEFAULT '',
            published_url    TEXT NOT NULL DEFAULT '',
            metrics_json     TEXT NOT NULL DEFAULT '{}',
            content_type     TEXT NOT NULL DEFAULT 'article',
            object_id        TEXT NOT NULL DEFAULT '',
            created_at       TEXT NOT NULL DEFAULT '',
            updated_at       TEXT NOT NULL DEFAULT ''
        )");
        $conn->exec("CREATE INDEX IF NOT EXISTS idx_mf_dist_task ON mf_distributions(task_id, channel)");
        $conn->exec("CREATE INDEX IF NOT EXISTS idx_mf_dist_sched ON mf_distributions(scheduled_date, status)");
        // 兼容老库平滑补齐 project_id 列与索引
        try { $conn->exec("ALTER TABLE mf_tasks ADD COLUMN project_id TEXT NOT NULL DEFAULT 'nownexts'"); } catch (\Throwable $e) {}
        try { $conn->exec("ALTER TABLE mf_distributions ADD COLUMN project_id TEXT NOT NULL DEFAULT 'nownexts'"); } catch (\Throwable $e) {}
        // 内容矩阵：任务不再只认文章，按 (type,id) 引用任意内容对象（与 CPT 的复合键一致）
        try { $conn->exec("ALTER TABLE mf_tasks ADD COLUMN content_type TEXT NOT NULL DEFAULT 'article'"); } catch (\Throwable $e) {}
        try { $conn->exec("ALTER TABLE mf_tasks ADD COLUMN object_id TEXT NOT NULL DEFAULT ''"); } catch (\Throwable $e) {}
        // 分发人群改为真实分群引用（真源 = CDP 分群）
        try { $conn->exec("ALTER TABLE mf_distributions ADD COLUMN audience_segment_id TEXT NOT NULL DEFAULT ''"); } catch (\Throwable $e) {}
        try { $conn->exec("ALTER TABLE mf_distributions ADD COLUMN content_type TEXT NOT NULL DEFAULT 'article'"); } catch (\Throwable $e) {}
        try { $conn->exec("ALTER TABLE mf_distributions ADD COLUMN object_id TEXT NOT NULL DEFAULT ''"); } catch (\Throwable $e) {}
        $conn->exec("CREATE INDEX IF NOT EXISTS idx_mf_tasks_proj ON mf_tasks(project_id, stage)");
        $conn->exec("CREATE INDEX IF NOT EXISTS idx_mf_dist_proj ON mf_distributions(project_id, channel)");
        $readyConnId = $cid;
    }

    /**
     * 内容对象类型登记表：任务卡按 (type,id) 引用内容对象。
     * status_vocab 只登记「对象自身真的有这个状态字段」的类型，回写时才会动它。
     *
     * @return array<string,array{label:string,status_vocab?:list<string>}>
     */
    function mflow_object_types(): array {
        return [
            'article'  => ['label' => '文章',     'status_vocab' => ['draft', 'scheduled', 'published']],
            'page'     => ['label' => '落地页'],
            'deck'     => ['label' => '幻灯片'],
            'script'   => ['label' => '口播脚本'],
            'download' => ['label' => '下载资料', 'status_vocab' => ['draft', 'published']],
            'podcast'  => ['label' => '播客',     'status_vocab' => ['draft', 'published']],
            'topic'    => ['label' => '专题',     'status_vocab' => ['draft', 'published']],
            'course'   => ['label' => '课程'],
            'asset'    => ['label' => '素材'],
            'live'     => ['label' => '直播'],
            'cpt'      => ['label' => '自定义内容'],
        ];
    }

    /** 在 JSON 存储里按 id 找一条记录（兼容「id 作键」与「数组列表」两种写法） */
    function mflow_object_find_in_json(string $file, string $id): ?array {
        if (!function_exists('json_read')) return null;
        $data = json_read($file);
        if (!is_array($data)) return null;
        if (isset($data[$id]) && is_array($data[$id])) return $data[$id];
        foreach ($data as $row) {
            if (is_array($row) && (string)($row['id'] ?? '') === $id) return $row;
        }
        return null;
    }

    /**
     * 解析一个内容对象：返回标题 / 状态 / 前台地址 / 后台编辑地址。
     * 找不到对象时返回 null（调用方据此显示「对象已不存在」而不是假装有）。
     *
     * @return array{type:string,id:string,title:string,status:string,url:string,edit_url:string}|null
     */
    function mflow_object_resolve(string $type, string $id): ?array {
        $type = strtolower(trim($type));
        $id = trim($id);
        if ($type === '' || $id === '') return null;

        $row = null; $title = ''; $status = ''; $url = ''; $editUrl = '';
        switch ($type) {
            case 'article':
                $row = function_exists('get_article') ? get_article($id) : null;
                if (!is_array($row)) return null;
                $title = (string)($row['title'] ?? $id);
                $status = (string)($row['status'] ?? 'draft');
                $slug = (string)($row['slug'] ?? '');
                $url = $slug !== '' ? '/article/' . $slug : '';
                $editUrl = '/article-edit?id=' . urlencode($id);
                break;
            case 'page':
                $row = function_exists('wf_get_page') ? wf_get_page($id) : null;
                if (!is_array($row) && function_exists('builder_page_get')) $row = builder_page_get($id);
                if (!is_array($row)) return null;
                $title = (string)($row['title'] ?? $row['name'] ?? $id);
                $status = (string)($row['status'] ?? '');
                $slug = (string)($row['slug'] ?? $id);
                $url = '/landing.php?wf=' . urlencode($slug);
                $editUrl = '/landing-pages?tab=studio&slug=' . urlencode($slug);
                break;
            case 'deck':
                $row = mflow_object_find_in_json(DATA_DIR . '/slide-decks.json', $id);
                if (!is_array($row)) return null;
                $title = (string)($row['title'] ?? $row['topic'] ?? $id);
                $url = '/deck/' . $id;
                $editUrl = '/create';
                break;
            case 'script':
                $row = mflow_object_find_in_json(DATA_DIR . '/video-scripts.json', $id)
                    ?? mflow_object_find_in_json(DATA_DIR . '/scripts.json', $id);
                if (!is_array($row)) return null;
                $title = (string)($row['topic'] ?? $row['title'] ?? $id);
                $editUrl = '/create';
                break;
            case 'download':
                $row = mflow_object_find_in_json(DATA_DIR . '/downloads.json', $id);
                if (!is_array($row)) return null;
                $title = (string)($row['title'] ?? $id);
                $status = (string)($row['status'] ?? '');
                $editUrl = '/content-hub?tab=downloads';
                break;
            case 'podcast':
                $row = mflow_object_find_in_json(DATA_DIR . '/podcasts.json', $id);
                if (!is_array($row)) return null;
                $title = (string)($row['title'] ?? $id);
                $status = (string)($row['status'] ?? '');
                $editUrl = '/content-hub?tab=podcasts';
                break;
            case 'topic':
                $row = mflow_object_find_in_json(DATA_DIR . '/topics.json', $id);
                if (!is_array($row)) return null;
                $title = (string)($row['title'] ?? $row['name'] ?? $id);
                $status = (string)($row['status'] ?? '');
                $editUrl = '/manage-topics';
                break;
            case 'course':
                $row = function_exists('course_find') ? course_find($id) : null;
                if (!is_array($row)) return null;
                $title = (string)($row['title'] ?? $row['name'] ?? $id);
                $editUrl = '/manage-courses';
                break;
            case 'asset':
                $row = mflow_object_find_in_json(DATA_DIR . '/dam.json', $id);
                if (!is_array($row)) return null;
                $title = (string)($row['title'] ?? $row['name'] ?? $row['filename'] ?? $id);
                $editUrl = '/content-hub?tab=assets';
                break;
            case 'live':
                $row = function_exists('live_room') ? live_room($id) : null;
                if (!is_array($row)) return null;
                $title = (string)($row['title'] ?? $row['name'] ?? $id);
                $editUrl = '/manage-live';
                break;
            case 'cpt':
                // object_id 形如 "type:id"（CPT 自身就是复合键）
                $parts = explode(':', $id, 2);
                if (count($parts) !== 2 || $parts[0] === '' || $parts[1] === '') return null;
                $row = function_exists('cpt_entry') ? cpt_entry($parts[0], $parts[1]) : null;
                if (!is_array($row)) return null;
                $title = (string)($row['title'] ?? $row['name'] ?? $id);
                $status = (string)($row['status'] ?? '');
                $editUrl = '/cpt?type=' . urlencode($parts[0]);
                break;
            default:
                return null;
        }

        return [
            'type'     => $type,
            'id'       => $id,
            'title'    => $title,
            'status'   => $status,
            'url'      => $url,
            'edit_url' => $editUrl,
        ];
    }

    /** 在 JSON 存储里按 id 写回 status（保留原有「id 作键 / 数组列表」结构） */
    function mflow_object_write_status(string $file, string $id, string $status): bool {
        if (!function_exists('json_read') || !function_exists('json_write')) return false;
        $data = json_read($file);
        if (!is_array($data)) return false;
        $hit = false;
        if (isset($data[$id]) && is_array($data[$id])) {
            $data[$id]['status'] = $status;
            $hit = true;
        } else {
            foreach ($data as $i => $row) {
                if (is_array($row) && (string)($row['id'] ?? '') === $id) {
                    $data[$i]['status'] = $status;
                    $hit = true;
                    break;
                }
            }
        }
        if (!$hit) return false;
        return (bool)json_write($file, $data);
    }

    /**
     * 按类型回写完成态：只动「对象自身真有 status 字段」的类型（article 走既有 save_article 通道）。
     * 不把已发布对象降级回草稿；外部 Agent 不能推到 published（由 mflow_task_move 的闸门拦）。
     *
     * @return array{written:bool,reason:string,status?:string}
     */
    function mflow_object_sync_stage(string $type, string $id, string $stage): array {
        $types = mflow_object_types();
        $vocab = $types[$type]['status_vocab'] ?? null;
        if ($type === 'article' || !is_array($vocab)) return ['written' => false, 'reason' => 'no_status_field'];

        $target = $stage === 'published'
            ? 'published'
            : (($stage === 'scheduled' && in_array('scheduled', $vocab, true)) ? 'scheduled' : 'draft');

        $file = [
            'download' => DATA_DIR . '/downloads.json',
            'podcast'  => DATA_DIR . '/podcasts.json',
            'topic'    => DATA_DIR . '/topics.json',
        ][$type] ?? '';
        if ($file === '') return ['written' => false, 'reason' => 'no_store'];

        $row = mflow_object_find_in_json($file, $id);
        if (!is_array($row)) return ['written' => false, 'reason' => 'object_not_found'];

        $cur = (string)($row['status'] ?? '');
        if ($cur === $target) return ['written' => false, 'reason' => 'unchanged', 'status' => $target];
        if ($cur === 'published' && $target !== 'published') return ['written' => false, 'reason' => 'keep_published', 'status' => $cur];

        $ok = mflow_object_write_status($file, $id, $target);
        return ['written' => $ok, 'status' => $target, 'reason' => $ok ? 'ok' : 'write_failed'];
    }

    /**
     * 读取 CDP 分群选项列表（真源），供分发矩阵下拉框与名称反查使用。
     *
     * @return list<array{id:string,name:string}>
     */
    function mflow_segment_options(): array {
        if (!class_exists('CdpSystem')) {
            $lib = __DIR__ . '/CdpSystem.php';
            if (is_file($lib)) require_once $lib;
        }
        if (!class_exists('CdpSystem')) return [];
        $out = [];
        try {
            foreach (CdpSystem::allSegments() as $s) {
                if (!is_array($s)) continue;
                $id = trim((string)($s['id'] ?? ''));
                if ($id === '') continue;
                $out[] = ['id' => $id, 'name' => trim((string)($s['name'] ?? '')) ?: $id];
            }
        } catch (\Throwable $e) {}
        return $out;
    }

    /**
     * 按 CDP 分群 id 返回展示名称；找不到返回空串。
     */
    function mflow_segment_name(string $segmentId): string {
        $sid = trim($segmentId);
        if ($sid === '') return '';
        foreach (mflow_segment_options() as $opt) {
            if (strcasecmp($opt['id'], $sid) === 0) return $opt['name'];
        }
        return '';
    }

    /**
     * 把人群值解析成 CDP 分群 id（真源）；解析不到返回空串。
     * 兼容历史自由文本：既按 id 匹配，也按分群名匹配。
     */
    function mflow_resolve_segment_id(string $value): string {
        $v = trim($value);
        if ($v === '' || strtolower($v) === 'all') return '';
        foreach (mflow_segment_options() as $opt) {
            if (strcasecmp($opt['id'], $v) === 0) return $opt['id'];
            if (strcasecmp($opt['name'], $v) === 0) return $opt['id'];
        }
        return '';
    }

    /**
     * 把一个内容对象规整成分发器认的「文章形状」数组（title/excerpt/url/tags + content_type/object_id）。
     * 分发链路据此对文章以外的形态也能生成各平台文案与正确链接（不再硬拼 /article/{slug}）。
     *
     * @return array<string,mixed>|null 对象不存在时返回 null
     */
    function mflow_publish_item(string $type, string $id): ?array {
        $obj = mflow_object_resolve($type, $id);
        if (!is_array($obj)) return null;

        $excerpt = '';
        $tags = [];
        $extra = [];
        switch ($type) {
            case 'article':
                $art = function_exists('get_article') ? get_article($id) : null;
                if (is_array($art)) {
                    $excerpt = (string)($art['excerpt'] ?? '');
                    if ($excerpt === '') $excerpt = mb_substr(trim(strip_tags((string)($art['content'] ?? ''))), 0, 200);
                    $tags = array_values((array)($art['tags'] ?? []));
                    $extra = ['slug' => (string)($art['slug'] ?? ''), 'content' => (string)($art['content'] ?? '')];
                }
                break;
            case 'deck':
                $row = mflow_object_find_in_json(DATA_DIR . '/slide-decks.json', $id);
                if (is_array($row)) {
                    $sub = trim((string)($row['subtitle'] ?? ''));
                    $excerpt = $sub !== '' ? $sub : ('共 ' . count((array)($row['slides'] ?? [])) . ' 页幻灯片');
                }
                break;
            case 'script':
                $row = mflow_object_find_in_json(DATA_DIR . '/video-scripts.json', $id)
                    ?? mflow_object_find_in_json(DATA_DIR . '/scripts.json', $id);
                if (is_array($row)) {
                    $d = (array)($row['data'] ?? []);
                    $excerpt = trim((string)($d['hook'] ?? $d['caption'] ?? ''));
                }
                break;
            case 'podcast':
                $row = mflow_object_find_in_json(DATA_DIR . '/podcasts.json', $id);
                if (is_array($row)) {
                    $excerpt = trim((string)($row['description'] ?? $row['summary'] ?? ''));
                    if ((string)($row['type'] ?? '') === 'video') $tags[] = '视频';
                }
                break;
            case 'download':
                $row = mflow_object_find_in_json(DATA_DIR . '/downloads.json', $id);
                if (is_array($row)) $excerpt = trim((string)($row['description'] ?? ''));
                break;
            case 'asset':
                $row = mflow_object_find_in_json(DATA_DIR . '/dam.json', $id);
                if (is_array($row)) $excerpt = trim((string)($row['description'] ?? $row['note'] ?? ''));
                break;
            default:
                $excerpt = '';
        }

        return array_merge([
            'id'           => $id,
            'title'        => $obj['title'],
            'excerpt'      => $excerpt,
            'tags'         => $tags,
            'url'          => $obj['url'],
            'content_type' => $type,
            'object_id'    => $id,
        ], $extra);
    }

    /** 任务 → 它指向的内容对象（article 兼容旧字段 article_id） */
    function mflow_task_object(array $task): ?array {
        $type = (string)($task['content_type'] ?? 'article');
        $id = (string)($task['object_id'] ?? '');
        if ($id === '' && $type === 'article') $id = (string)($task['article_id'] ?? '');
        if ($id === '') return null;
        return mflow_object_resolve($type, $id);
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
            'content_type'   => (string)($row['content_type'] ?? 'article') ?: 'article',
            'object_id'      => (string)($row['object_id'] ?? ''),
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

        // 内容矩阵：任务指向哪种内容对象（(type,id) 引用约定）
        $contentType = strtolower(trim((string)($in['content_type'] ?? ($prev['content_type'] ?? 'article')))) ?: 'article';
        if (!array_key_exists($contentType, mflow_object_types())) {
            return ['ok' => false, 'error' => 'unknown_content_type:' . $contentType];
        }
        $objectId = array_key_exists('object_id', $in) ? trim((string)$in['object_id']) : (string)($prev['object_id'] ?? '');
        if ($objectId === '' && $contentType === 'article') $objectId = $articleId;

        $now = date('c');
        $createdAt = (string)($prev['created_at'] ?? '') ?: $now;

        Database::execute(
            "INSERT OR REPLACE INTO mf_tasks
             (id, project_id, title, stage, category, scheduled_date, priority, languages_json, article_id, assigned_agent,
              qa_rounds, qa_score, qa_notes, circuit_broken, source, source_id, source_url, excerpt,
              distribution_json, citation_json, sort_order, content_type, object_id, created_at, updated_at)
             VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)",
            [
                $id, $projectId, $title, $stage, $category, $sched, $priority,
                json_encode($langs, JSON_UNESCAPED_UNICODE),
                $articleId, $agent, $qaRounds, $qaScore, $qaNotes, $circuitBroken ? 1 : 0,
                $source, $sourceId, $url, $excerpt,
                json_encode($dist, JSON_UNESCAPED_UNICODE),
                json_encode($cite, JSON_UNESCAPED_UNICODE),
                $sortOrder, $contentType, $objectId, $createdAt, $now,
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

        // 4. 非文章内容对象按类型回写完成态（只动真有 status 字段的类型）
        $objectSynced = ['written' => false, 'reason' => 'not_applicable'];
        $taskType = (string)($task['content_type'] ?? 'article');
        $taskObjId = (string)($task['object_id'] ?? '');
        if ($taskType !== 'article' && $taskObjId !== '' && isset($patch['stage'])) {
            $objectSynced = mflow_object_sync_stage($taskType, $taskObjId, $nextStage);
        }

        return [
            'ok'             => true,
            'task'           => mflow_task_get($taskOrArticleId),
            'article_synced' => $articleSynced,
            'object_synced'  => $objectSynced,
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
        $inSegId = trim((string)($in['audience_segment_id'] ?? ''));
        $segment = trim((string)($in['audience_segment'] ?? '')) ?: ($inSegId !== '' ? $inSegId : 'all');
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

        // 内容矩阵：分发对象按 (type,id) 引用；显式传了就用传的，否则从所属任务继承
        $distType = strtolower(trim((string)($in['content_type'] ?? ($prev['content_type'] ?? ''))));
        $distObjId = trim((string)($in['object_id'] ?? ($prev['object_id'] ?? '')));
        if ($distType === '' || $distObjId === '') {
            $linkedTask = $taskId !== '' ? mflow_task_get($taskId) : null;
            if (is_array($linkedTask)) {
                if ($distType === '') $distType = (string)($linkedTask['content_type'] ?? 'article') ?: 'article';
                if ($distObjId === '') {
                    $distObjId = (string)($linkedTask['object_id'] ?? '');
                    if ($distObjId === '' && $distType === 'article') $distObjId = (string)($linkedTask['article_id'] ?? '');
                }
            }
        }
        if ($distType === '') $distType = 'article';
        if (!array_key_exists($distType, mflow_object_types())) {
            return ['ok' => false, 'error' => 'unknown_content_type:' . $distType];
        }
        if ($distObjId === '' && $distType === 'article') $distObjId = $articleId;

        $segmentId = mflow_resolve_segment_id($inSegId !== '' ? $inSegId : $segment);
        if ($segmentId !== '' && strtolower($segment) === 'all') {
            $segment = $segmentId;
        }

        $now = date('c');
        $createdAt = (string)($prev['created_at'] ?? '') ?: $now;

        Database::execute(
            "INSERT OR REPLACE INTO mf_distributions
             (id, project_id, task_id, article_id, channel, audience_segment, audience_segment_id, tone, lang, headline, adapted_copy, cta,
              utm_campaign, status, scheduled_date, published_url, metrics_json, content_type, object_id, created_at, updated_at)
             VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)",
            [
                $id, $projectId, $taskId, $articleId, $channel, $segment, $segmentId, $tone, $lang, $headline, $copy, $cta,
                $utm, $status, $sched, $pubUrl,
                json_encode($metrics, JSON_UNESCAPED_UNICODE),
                $distType, $distObjId,
                $createdAt, $now,
            ]
        );

        // 顺带同步到所属任务的 distribution 摘要
        if ($taskId !== '' && mflow_task_get($taskId) !== null) {
            mflow_task_move($taskId, ['distribution' => [$channel . ':' . $segment => $status]], $actor);
        }

        $saved = Database::query("SELECT * FROM mf_distributions WHERE id = ? LIMIT 1", [$id]);
        $row = $saved ? $saved[0] : [];
        if ($row) {
            $row['metrics'] = json_decode((string)($row['metrics_json'] ?? '{}'), true) ?: [];
            $row['audience_segment_id'] = (string)($row['audience_segment_id'] ?? '');
            $segVal = strtolower(trim((string)($row['audience_segment'] ?? 'all')));
            $row['audience_resolved'] = ($segVal === '' || $segVal === 'all') ? true : ($row['audience_segment_id'] !== '');
            $row['audience_segment_name'] = $row['audience_segment_id'] !== '' ? mflow_segment_name($row['audience_segment_id']) : '';
        }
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
        foreach (['task_id', 'article_id', 'channel', 'audience_segment', 'audience_segment_id', 'status', 'scheduled_date', 'content_type', 'object_id'] as $col) {
            if (!empty($filters[$col])) {
                $where[] = "{$col} = ?";
                $params[] = (string)$filters[$col];
            }
        }
        $sql = "SELECT * FROM mf_distributions";
        if ($where) $sql .= " WHERE " . implode(' AND ', $where);
        $sql .= " ORDER BY updated_at DESC LIMIT {$limit}";
        $rows = Database::query($sql, $params);
        $segNames = [];
        foreach (mflow_segment_options() as $opt) {
            $segNames[strtolower($opt['id'])] = $opt['name'];
        }
        foreach ($rows as &$r) {
            $r['metrics'] = json_decode((string)($r['metrics_json'] ?? '{}'), true) ?: [];
            $r['content_type'] = (string)($r['content_type'] ?? 'article') ?: 'article';
            $r['object_id'] = (string)($r['object_id'] ?? '');
            $r['audience_segment_id'] = (string)($r['audience_segment_id'] ?? '');
            $segVal = strtolower(trim((string)($r['audience_segment'] ?? 'all')));
            $r['audience_resolved'] = ($segVal === '' || $segVal === 'all') ? true : ($r['audience_segment_id'] !== '');
            $r['audience_segment_name'] = $r['audience_segment_id'] !== '' ? ($segNames[strtolower($r['audience_segment_id'])] ?? $r['audience_segment_id']) : '';
        }
        unset($r);
        return $rows;
    }

    /**
     * 内容矩阵：一条分发记录指向的内容对象（article 兼容旧字段 article_id）。
     * 对象不存在时返回 null——界面据此显示「对象已不存在」而不是拿旧标题假装有。
     *
     * @return array{type:string,id:string,title:string,status:string,url:string,edit_url:string}|null
     */
    function mflow_distribution_object(array $dist): ?array {
        $type = (string)($dist['content_type'] ?? 'article') ?: 'article';
        $id = trim((string)($dist['object_id'] ?? ''));
        if ($id === '' && $type === 'article') $id = trim((string)($dist['article_id'] ?? ''));
        if ($id === '') return null;
        return mflow_object_resolve($type, $id);
    }

    /**
     * 内容矩阵：按分发记录的渠道取「按平台改写好的文案」。
     * 分发记录今天只存了人工写的 headline/adapted_copy，没有平台原生文案；
     * 这里统一走 SocialPublisher 的改写规则，对象不存在时返回 null（不编文案）。
     *
     * @return array<string,mixed>|null
     */
    function mflow_distribution_variant(array $dist): ?array {
        $type = (string)($dist['content_type'] ?? 'article') ?: 'article';
        $id = trim((string)($dist['object_id'] ?? ''));
        if ($id === '' && $type === 'article') $id = trim((string)($dist['article_id'] ?? ''));
        if ($id === '') return null;

        $channel = strtolower(trim((string)($dist['channel'] ?? '')));
        $platform = mflow_dist_platform($channel);
        if ($platform === '') return null;

        $item = mflow_publish_item($type, $id);
        if (!is_array($item)) return null;
        if (!class_exists('SocialPublisher')) require_once __DIR__ . '/SocialPublisher.php';
        $var = SocialPublisher::variantFor($item, $platform);
        if (!is_array($var)) return null;

        // 分发记录上人工定制的标题 / 正文优先于自动改写（人工拍板过的不被覆盖）
        $headline = trim((string)($dist['headline'] ?? ''));
        if ($headline !== '') $var['title'] = $headline;
        $copy = trim((string)($dist['adapted_copy'] ?? ''));
        if ($copy !== '') $var['excerpt'] = $copy;
        $var['cta'] = (string)($dist['cta'] ?? '');
        $var['utm_campaign'] = (string)($dist['utm_campaign'] ?? '');
        $var['content_type'] = $type;
        $var['object_id'] = $id;
        $var['channel'] = $channel;
        $var['platform'] = $platform;
        return $var;
    }

    /**
     * 分发渠道 → 发布平台键（MFLOW_DIST_CHANNELS 与 SocialPublisher::platforms 的对照）。
     * 两侧命名不完全一致（x/twitter、newsletter/email、blog 无直发平台），这里只做映射、不重命名任何一侧。
     *
     * @return string 未知渠道返回空串
     */
    function mflow_dist_platform(string $channel): string {
        $channel = strtolower(trim($channel));
        $map = [
            'wechat'      => 'wechat',
            'xiaohongshu' => 'xiaohongshu',
            'zhihu'       => 'zhihu',
            'x'           => 'twitter',
            'linkedin'    => 'linkedin',
            'newsletter'  => 'email',
            'video'       => 'video',
            'douyin'      => 'douyin',
            'bilibili'    => 'bilibili',
        ];
        return $map[$channel] ?? '';
    }

    /**
     * 写入/合并单条分发记录的真实效果指标（metrics_json 写入方：外部平台回传、MCP 或内部回流均可调用）。
     *
     * @param array<string,mixed> $metrics visits / clicks / opens / leads / conversions / impressions / likes / shares / revenue 等
     * @return array<string,mixed>
     */
    function mflow_distribution_record_metrics(string $distId, array $metrics): array {
        mflow_factory_ensure();
        $distId = trim($distId);
        if ($distId === '') return ['ok' => false, 'error' => 'missing_dist_id'];
        $rows = Database::query("SELECT * FROM mf_distributions WHERE id = ? LIMIT 1", [$distId]);
        if (!$rows) return ['ok' => false, 'error' => 'distribution_not_found'];
        $prev = json_decode((string)($rows[0]['metrics_json'] ?? '{}'), true);
        if (!is_array($prev)) $prev = [];
        $allowed = ['visits', 'clicks', 'opens', 'leads', 'conversions', 'impressions', 'reads', 'likes', 'shares', 'comments', 'revenue'];
        foreach ($allowed as $k) {
            if (array_key_exists($k, $metrics) && is_numeric($metrics[$k])) {
                $prev[$k] = $k === 'revenue' ? round(max(0.0, (float)$metrics[$k]), 2) : max(0, (int)$metrics[$k]);
            }
        }
        $prev['updated_at'] = gmdate('Y-m-d\TH:i:s\Z');
        $now = date('c');
        Database::execute(
            "UPDATE mf_distributions SET metrics_json = ?, updated_at = ? WHERE id = ?",
            [json_encode($prev, JSON_UNESCAPED_UNICODE), $now, $distId]
        );
        return ['ok' => true, 'id' => $distId, 'metrics' => $prev];
    }

    /**
     * 分发效果回流：按每条分发记录的 utm_campaign 从站内 events 表与 mail_stats 表真实聚合效果，写回 metrics_json。
     *
     * @return array{ok:bool,scanned:int,updated:int,items:list<array<string,mixed>>}
     */
    function mflow_distribution_sync_metrics(string $distId = '', ?string $projectId = null): array {
        mflow_factory_ensure();
        $where = [];
        $params = [];
        if ($distId !== '') {
            $where[] = 'id = ?';
            $params[] = $distId;
        } elseif ($projectId !== null && $projectId !== '' && $projectId !== '*') {
            $where[] = 'project_id = ?';
            $params[] = $projectId;
        }
        $sql = "SELECT id, channel, utm_campaign, metrics_json FROM mf_distributions";
        if ($where) $sql .= " WHERE " . implode(' AND ', $where);
        $sql .= " ORDER BY updated_at DESC LIMIT 300";
        $rows = Database::query($sql, $params);
        if (!$rows) return ['ok' => true, 'scanned' => 0, 'updated' => 0, 'items' => []];

        // 检查 events / mail_stats 表是否存在
        $hasEvents = false;
        $hasMailStats = false;
        try {
            $t1 = Database::query("SELECT name FROM sqlite_master WHERE type='table' AND name='events' LIMIT 1");
            $hasEvents = !empty($t1);
            $t2 = Database::query("SELECT name FROM sqlite_master WHERE type='table' AND name='mail_stats' LIMIT 1");
            $hasMailStats = !empty($t2);
        } catch (\Throwable $e) {}

        $updated = 0;
        $items = [];
        foreach ($rows as $r) {
            $utm = trim((string)($r['utm_campaign'] ?? ''));
            if ($utm === '') continue;
            $prev = json_decode((string)($r['metrics_json'] ?? '{}'), true);
            if (!is_array($prev)) $prev = [];

            $visits = 0; $clicks = 0; $leads = 0; $conversions = 0; $opens = 0;
            if ($hasEvents) {
                try {
                    $evRows = Database::query(
                        "SELECT event, props FROM events WHERE props LIKE ? ORDER BY id DESC LIMIT 2000",
                        ['%' . $utm . '%']
                    );
                    foreach ($evRows as $er) {
                        $props = json_decode((string)($er['props'] ?? '{}'), true);
                        if (!is_array($props)) continue;
                        if ((string)($props['utm_campaign'] ?? '') !== $utm) continue;
                        $evName = (string)($er['event'] ?? '');
                        if (in_array($evName, ['page_view', 'utm_landing', 'article_view'], true)) $visits++;
                        elseif (in_array($evName, ['element_click', 'outbound_click', 'email_click'], true)) $clicks++;
                        elseif (in_array($evName, ['form_submit', 'lead_created'], true)) $leads++;
                        elseif (in_array($evName, ['purchase', 'course_buy'], true)) $conversions++;
                        elseif ($evName === 'email_open') $opens++;
                    }
                } catch (\Throwable $e) {}
            }
            if ($hasMailStats) {
                try {
                    $msRows = Database::query(
                        "SELECT SUM(CASE WHEN open_count > 0 THEN 1 ELSE 0 END) AS o,
                                SUM(CASE WHEN click_count > 0 THEN 1 ELSE 0 END) AS c
                         FROM mail_stats WHERE campaign = ?",
                        [$utm]
                    );
                    if (!empty($msRows[0])) {
                        $opens = max($opens, (int)($msRows[0]['o'] ?? 0));
                        $clicks = max($clicks, (int)($msRows[0]['c'] ?? 0));
                    }
                } catch (\Throwable $e) {}
            }

            // 保留已手工/外部回传的更大值，同时用站内真实聚合补齐
            $merged = $prev;
            if ($visits > 0 || !isset($merged['visits'])) $merged['visits'] = max((int)($prev['visits'] ?? 0), $visits);
            if ($clicks > 0 || !isset($merged['clicks'])) $merged['clicks'] = max((int)($prev['clicks'] ?? 0), $clicks);
            if ($opens > 0 || !isset($merged['opens'])) $merged['opens'] = max((int)($prev['opens'] ?? 0), $opens);
            if ($leads > 0 || !isset($merged['leads'])) $merged['leads'] = max((int)($prev['leads'] ?? 0), $leads);
            if ($conversions > 0 || !isset($merged['conversions'])) $merged['conversions'] = max((int)($prev['conversions'] ?? 0), $conversions);
            $merged['synced_at'] = gmdate('Y-m-d\TH:i:s\Z');

            $changed = ($merged['visits'] ?? 0) !== ($prev['visits'] ?? null)
                || ($merged['clicks'] ?? 0) !== ($prev['clicks'] ?? null)
                || ($merged['opens'] ?? 0) !== ($prev['opens'] ?? null)
                || ($merged['leads'] ?? 0) !== ($prev['leads'] ?? null)
                || ($merged['conversions'] ?? 0) !== ($prev['conversions'] ?? null);

            if ($changed || empty($prev['synced_at'])) {
                Database::execute(
                    "UPDATE mf_distributions SET metrics_json = ?, updated_at = ? WHERE id = ?",
                    [json_encode($merged, JSON_UNESCAPED_UNICODE), date('c'), (string)$r['id']]
                );
                $updated++;
            }
            $items[] = ['id' => (string)$r['id'], 'utm_campaign' => $utm, 'metrics' => $merged];
        }
        return ['ok' => true, 'scanned' => count($rows), 'updated' => $updated, 'items' => $items];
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
if (!function_exists('mflow_object_list')) {
    /**
     * 列举某类型的内容对象（发布页按 (type,id) 选对象用）。
     * 只返回能解析出 id 与标题的对象；存储缺失或类型未知时返回空数组。
     *
     * @return list<array{type:string,id:string,title:string,status:string,url:string,edit_url:string}>
     */
    function mflow_object_list(string $type, int $limit = 200): array {
        $type = strtolower(trim($type));
        $limit = max(1, min(1000, $limit));
        $rows = [];
        $push = static function (string $id, string $title, string $status = '', string $url = '', string $editUrl = '') use (&$rows, $type): void {
            $id = trim($id);
            if ($id === '') return;
            $rows[] = [
                'type' => $type, 'id' => $id, 'title' => $title !== '' ? $title : $id,
                'status' => $status, 'url' => $url, 'edit_url' => $editUrl,
            ];
        };
        $jsonRows = static function (string $file): array {
            if (!function_exists('json_read')) return [];
            $d = json_read($file);
            if (!is_array($d)) return [];
            $out = [];
            foreach ($d as $k => $row) {
                if (!is_array($row)) continue;
                if (!isset($row['id']) && is_string($k)) $row['id'] = $k;   // 兼容「id 作键」
                $out[] = $row;
            }
            return $out;
        };

        switch ($type) {
            case 'article':
                foreach (function_exists('get_articles') ? (array)get_articles() : [] as $a) {
                    if (!is_array($a)) continue;
                    $id = (string)($a['id'] ?? '');
                    $slug = (string)($a['slug'] ?? '');
                    $push($id, (string)($a['title'] ?? ''), (string)($a['status'] ?? ''),
                        $slug !== '' ? '/article/' . $slug : '', '/article-edit?id=' . rawurlencode($id));
                }
                break;
            case 'page':
                foreach (function_exists('wf_list_pages') ? (array)wf_list_pages($limit) : [] as $p) {
                    if (!is_array($p)) continue;
                    $slug = (string)($p['slug'] ?? $p['id'] ?? '');
                    $push((string)($p['id'] ?? $slug), (string)($p['title'] ?? $p['name'] ?? ''), (string)($p['status'] ?? ''),
                        $slug !== '' ? '/landing.php?wf=' . rawurlencode($slug) : '', '/landing-pages?tab=studio&slug=' . rawurlencode($slug));
                }
                foreach (function_exists('builder_pages_all') ? (array)builder_pages_all() : [] as $p) {
                    if (!is_array($p)) continue;
                    $slug = (string)($p['slug'] ?? $p['id'] ?? '');
                    $push((string)($p['id'] ?? $slug), (string)($p['title'] ?? $p['name'] ?? ''), (string)($p['status'] ?? ''),
                        $slug !== '' ? '/landing.php?wf=' . rawurlencode($slug) : '', '/landing-pages?tab=studio&slug=' . rawurlencode($slug));
                }
                break;
            case 'deck':
                foreach ($jsonRows(DATA_DIR . '/slide-decks.json') as $r) {
                    $id = (string)($r['id'] ?? '');
                    $push($id, (string)($r['title'] ?? $r['topic'] ?? ''), (string)($r['status'] ?? ''), '/deck/' . $id, '/create');
                }
                break;
            case 'script':
                foreach (array_merge($jsonRows(DATA_DIR . '/video-scripts.json'), $jsonRows(DATA_DIR . '/scripts.json')) as $r) {
                    $push((string)($r['id'] ?? ''), (string)($r['topic'] ?? $r['title'] ?? ''), (string)($r['status'] ?? ''), '', '/create');
                }
                break;
            case 'download':
                foreach ($jsonRows(DATA_DIR . '/downloads.json') as $r) {
                    $push((string)($r['id'] ?? ''), (string)($r['title'] ?? ''), (string)($r['status'] ?? ''), '', '/content-hub?tab=downloads');
                }
                break;
            case 'podcast':
                foreach ($jsonRows(DATA_DIR . '/podcasts.json') as $r) {
                    $push((string)($r['id'] ?? ''), (string)($r['title'] ?? ''), (string)($r['status'] ?? ''), '', '/content-hub?tab=podcasts');
                }
                break;
            case 'topic':
                foreach ($jsonRows(DATA_DIR . '/topics.json') as $r) {
                    $push((string)($r['id'] ?? ''), (string)($r['title'] ?? $r['name'] ?? ''), (string)($r['status'] ?? ''), '', '/manage-topics');
                }
                break;
            case 'course':
                foreach ($jsonRows(DATA_DIR . '/courses/index.json') as $r) {
                    $push((string)($r['id'] ?? ''), (string)($r['title'] ?? $r['name'] ?? ''), (string)($r['status'] ?? ''), '', '/manage-courses');
                }
                break;
            case 'asset':
                foreach ($jsonRows(DATA_DIR . '/dam.json') as $r) {
                    $push((string)($r['id'] ?? ''), (string)($r['title'] ?? $r['name'] ?? $r['filename'] ?? ''), (string)($r['status'] ?? ''), '', '/content-hub?tab=assets');
                }
                break;
            case 'live':
                foreach (function_exists('live_rooms') ? (array)live_rooms() : [] as $r) {
                    if (!is_array($r)) continue;
                    $push((string)($r['id'] ?? ''), (string)($r['title'] ?? $r['name'] ?? ''), (string)($r['status'] ?? ''), '', '/manage-live');
                }
                break;
            case 'cpt':
                foreach (function_exists('cpt_types') ? (array)cpt_types() : [] as $t) {
                    $slug = is_array($t) ? (string)($t['slug'] ?? '') : (string)$t;
                    if ($slug === '' || !function_exists('cpt_entries')) continue;
                    foreach ((array)cpt_entries($slug) as $r) {
                        if (!is_array($r)) continue;
                        $push($slug . ':' . (string)($r['id'] ?? ''), (string)($r['title'] ?? $r['name'] ?? ''), (string)($r['status'] ?? ''), '', '/cpt?type=' . rawurlencode($slug));
                    }
                }
                break;
            default:
                return [];
        }

        $seen = [];
        $out = [];
        foreach ($rows as $r) {
            if (isset($seen[$r['id']])) continue;
            $seen[$r['id']] = true;
            $out[] = $r;
            if (count($out) >= $limit) break;
        }
        return $out;
    }
}
