<?php
declare(strict_types=1);
/**
 * ProDeck（Project Deck）—— OpenFlow 综合项目托管与协作展示引擎
 *
 * 支持三类项目：
 *  - static  ：单/多静态文件（HTML/CSS/JS/图片等，无入口自动生成目录页）
 *  - archive ：.zip 静态项目包（临时目录安全解压校验 → 原子 rename → 单一顶层目录自动提升）
 *  - dynamic ：可交互、可协作动态项目（kpi/text/table/chart/filter + checklist/form/board，带乐观锁）
 *
 * 通用协作层（全类型适用）：
 *  - 协作者角色：owner / editor / commenter / viewer（pd_collaborators）
 *  - 评论与批注：支持锚点、解决/重开（pd_comments）
 *  - 交互表单提交存储（pd_records）
 *  - 多版本不可变快照与一键回滚（rh_versions）
 *  - 四档访问控制：public / link / password / members（rh_projects + rh_shares）
 *
 * 向后兼容：保留全部 rh_* 函数签名与数据表，老数据与 /r/{slug} 链接无缝沿用。
 */

require_once __DIR__ . '/Database.php';

if (!defined('RH_ALLOWED_KINDS')) {
    define('RH_ALLOWED_KINDS', ['static', 'archive', 'dynamic']);
    define('RH_ALLOWED_EXTS', [
        'html', 'htm', 'css', 'js', 'mjs', 'json',
        'svg', 'png', 'jpg', 'jpeg', 'webp', 'gif',
        'woff2', 'ttf', 'csv', 'md', 'txt', 'pdf',
        'docx', 'xlsx', 'pptx',
    ]);
    define('RH_BLOCK_TYPES', ['kpi', 'text', 'table', 'chart', 'filter', 'checklist', 'form', 'board']);
    define('PD_ROLES', ['viewer', 'commenter', 'editor', 'owner']);

    define('RH_MAX_ZIP_BYTES', 50 * 1024 * 1024);          // 50 MB
    define('RH_MAX_UNZIP_BYTES', 200 * 1024 * 1024);       // 200 MB
    define('RH_MAX_SINGLE_FILE_BYTES', 50 * 1024 * 1024);  // 50 MB
    define('RH_MAX_FILE_COUNT', 2000);
    define('RH_QUOTA_BYTES', 1024 * 1024 * 1024);          // 1 GB
}

function rh_root(): string { return DATA_DIR . '/reports'; }

function rh_ensure(): void {
    static $done = false;
    if ($done) return;
    Database::execute("CREATE TABLE IF NOT EXISTS rh_projects (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        slug TEXT UNIQUE NOT NULL,
        name TEXT NOT NULL,
        description TEXT DEFAULT '',
        kind TEXT DEFAULT 'static',
        tags TEXT DEFAULT '',
        visibility TEXT DEFAULT 'public',
        password_hash TEXT DEFAULT '',
        owner TEXT DEFAULT '',
        deleted_at TEXT DEFAULT '',
        created_at TEXT DEFAULT '',
        updated_at TEXT DEFAULT ''
    )");
    $cols = [];
    foreach (Database::query("PRAGMA table_info(rh_projects)") as $col) {
        $cols[(string)($col['name'] ?? '')] = true;
    }
    if (!isset($cols['kind'])) Database::execute("ALTER TABLE rh_projects ADD COLUMN kind TEXT DEFAULT 'static'");
    if (!isset($cols['tags'])) Database::execute("ALTER TABLE rh_projects ADD COLUMN tags TEXT DEFAULT ''");
    if (!isset($cols['deleted_at'])) Database::execute("ALTER TABLE rh_projects ADD COLUMN deleted_at TEXT DEFAULT ''");

    Database::execute("CREATE TABLE IF NOT EXISTS rh_versions (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        project_id INTEGER NOT NULL,
        version INTEGER NOT NULL,
        note TEXT DEFAULT '',
        entry TEXT DEFAULT 'index.html',
        file_count INTEGER DEFAULT 0,
        bytes INTEGER DEFAULT 0,
        status TEXT DEFAULT 'archived',
        created_by TEXT DEFAULT '',
        created_at TEXT DEFAULT '',
        UNIQUE(project_id, version)
    )");
    Database::execute("CREATE TABLE IF NOT EXISTS rh_shares (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        project_id INTEGER NOT NULL,
        token TEXT UNIQUE NOT NULL,
        note TEXT DEFAULT '',
        expires_at TEXT DEFAULT '',
        created_at TEXT DEFAULT ''
    )");
    Database::execute("CREATE TABLE IF NOT EXISTS rh_views (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        project_id INTEGER NOT NULL,
        version INTEGER DEFAULT 0,
        path TEXT DEFAULT '',
        ip TEXT DEFAULT '',
        ua TEXT DEFAULT '',
        created_at TEXT DEFAULT ''
    )");

    // ── ProDeck 协作表 ──
    Database::execute("CREATE TABLE IF NOT EXISTS pd_collaborators (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        project_id INTEGER NOT NULL,
        identity TEXT NOT NULL,
        display_name TEXT DEFAULT '',
        role TEXT DEFAULT 'commenter',
        created_at TEXT DEFAULT '',
        UNIQUE(project_id, identity)
    )");
    Database::execute("CREATE TABLE IF NOT EXISTS pd_comments (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        project_id INTEGER NOT NULL,
        version INTEGER DEFAULT 0,
        author TEXT NOT NULL,
        author_role TEXT DEFAULT 'commenter',
        anchor TEXT DEFAULT '',
        body TEXT NOT NULL,
        status TEXT DEFAULT 'open',
        resolved_by TEXT DEFAULT '',
        created_at TEXT DEFAULT '',
        updated_at TEXT DEFAULT ''
    )");
    Database::execute("CREATE TABLE IF NOT EXISTS pd_records (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        project_id INTEGER NOT NULL,
        block_id TEXT NOT NULL,
        author TEXT DEFAULT '',
        payload_json TEXT NOT NULL,
        created_at TEXT DEFAULT ''
    )");

    Database::execute("CREATE INDEX IF NOT EXISTS idx_rh_versions ON rh_versions(project_id, version)");
    Database::execute("CREATE INDEX IF NOT EXISTS idx_pd_comments ON pd_comments(project_id, status, id)");
    Database::execute("CREATE INDEX IF NOT EXISTS idx_pd_records ON pd_records(project_id, block_id, id)");
    $done = true;
}

function rh_slug_ok(string $slug): bool {
    if ($slug === '' || $slug === '_trash' || $slug === 'trash' || str_contains($slug, '..')) {
        return false;
    }
    return (bool)preg_match('/^[a-z0-9][a-z0-9._-]{1,78}$/', $slug);
}

function rh_ext_allowed(string $filename): bool {
    $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
    return $ext !== '' && in_array($ext, RH_ALLOWED_EXTS, true);
}

/**
 * 识别主流搜索引擎 / AI 爬虫 UA（用于 ProDeck 项目页硬拦截）。
 * 注意：仅用于 /p、/r、/prodeck 等 ProDeck 路径，不影响主站 GEO 放行策略。
 */
function pd_is_crawler_ua(string $ua): bool {
    if ($ua === '') return false;
    return (bool)preg_match(
        '~(?:googlebot|bingbot|bingpreview|msnbot|adidxbot|baiduspider|yandex(?:bot|images)?|duckduckbot|duckassistbot|applebot|sogou|360spider|haosouspider|yisouspider|slurp|bytespider|petalbot|kimi(?:bot|search)|gptbot|oai-searchbot|chatgpt-user|claudebot|claude-searchbot|claude-user|anthropic-ai|perplexitybot|perplexity-user|google-extended|ccbot|cohere-ai|meta-externalagent|facebookexternalhit|amazonbot|diffbot|ai2bot|youbot|imagesiftbot|omgilibot|scrapy|semrushbot|ahrefsbot|mj12bot|dotbot|dataforseobot|blexbot|seznambot|zoominfobot|screaming frog|sitebulb|googleother|google-inspectiontool)~i',
        $ua
    );
}

function rh_normalize_rel(string $raw): ?string {
    $cleaned = trim(str_replace('\\', '/', $raw));
    if ($cleaned === '' || str_starts_with($cleaned, '/') || preg_match('/^[A-Za-z]:/', $cleaned)) {
        return null;
    }
    $parts = [];
    foreach (explode('/', $cleaned) as $seg) {
        if ($seg === '' || $seg === '.') continue;
        if ($seg === '..') return null;
        $parts[] = $seg;
    }
    return $parts ? implode('/', $parts) : null;
}

function rh_should_skip_entry(string $rel): bool {
    $parts = explode('/', $rel);
    foreach ($parts as $seg) {
        if ($seg === '__MACOSX') return true;
    }
    $base = end($parts);
    return $base === '.DS_Store' || $base === '' || $base === '.git';
}

function rh_rmtree(string $dir): void {
    if (!is_dir($dir)) return;
    $items = scandir($dir) ?: [];
    foreach ($items as $it) {
        if ($it === '.' || $it === '..') continue;
        $p = $dir . '/' . $it;
        if (is_link($p) || is_file($p)) @unlink($p);
        elseif (is_dir($p)) rh_rmtree($p);
    }
    @rmdir($dir);
}

function rh_total_bytes(): int {
    rh_ensure();
    $rows = Database::query(
        "SELECT COALESCE(SUM(v.bytes), 0) AS total
           FROM rh_versions v
           JOIN rh_projects p ON p.id = v.project_id
          WHERE COALESCE(p.deleted_at, '') = ''"
    );
    return (int)($rows[0]['total'] ?? 0);
}

function rh_write_dir_index(string $dir): void {
    $files = [];
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        if (!$f->isFile() || $f->isLink()) continue;
        $rel = ltrim(str_replace('\\', '/', substr($f->getPathname(), strlen($dir))), '/');
        if ($rel === 'index.html') continue;
        $files[] = $rel;
    }
    sort($files);
    $lis = '';
    foreach ($files as $rel) {
        $href = implode('/', array_map('rawurlencode', explode('/', $rel)));
        $esc = htmlspecialchars($rel, ENT_QUOTES, 'UTF-8');
        $lis .= '<li><a href="' . htmlspecialchars($href, ENT_QUOTES, 'UTF-8') . '">' . $esc . "</a></li>\n";
    }
    if ($lis === '') $lis = '<li>暂无文件</li>';
    $html = "<!doctype html>\n<html lang=\"zh-CN\"><head><meta charset=\"utf-8\"><title>文件目录</title>"
        . "<style>body{font-family:system-ui,-apple-system,sans-serif;max-width:720px;margin:32px auto;padding:0 16px;color:#1f2937}"
        . "h1{font-size:18px}ul{line-height:1.9;padding-left:20px}a{color:#2563eb;text-decoration:none}a:hover{text-decoration:underline}</style>"
        . "</head><body><h1>文件目录（" . count($files) . " 个文件）</h1><ul>\n{$lis}</ul></body></html>\n";
    file_put_contents($dir . '/index.html', $html);
}

function rh_detect_entry(string $dir, string $preferred = ''): string {
    if ($preferred !== '' && is_file($dir . '/' . $preferred)) return $preferred;
    foreach (['index.html', 'index.htm'] as $cand) {
        if (is_file($dir . '/' . $cand)) return $cand;
    }
    $htmls = [];
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        if (!$f->isFile() || $f->isLink()) continue;
        $ext = strtolower($f->getExtension());
        if ($ext === 'html' || $ext === 'htm') {
            $htmls[] = ltrim(str_replace('\\', '/', substr($f->getPathname(), strlen($dir))), '/');
        }
    }
    sort($htmls);
    if (count($htmls) === 1) return $htmls[0];
    rh_write_dir_index($dir);
    return 'index.html';
}

/** @return array{0:int,1:int} */
function rh_dir_stats(string $dir): array {
    if (!is_dir($dir)) return [0, 0];
    $count = 0; $bytes = 0;
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        if ($f->isFile() && !$f->isLink()) {
            $count++;
            $bytes += (int)$f->getSize();
        }
    }
    return [$count, $bytes];
}

/**
 * 动态项目预置模板（让新建即是一个可交互、可协作的应用）
 */
function pd_dynamic_template(string $template, string $title): array {
    $today = date('Y-m-d');
    $t = $title !== '' ? $title : '协作项目空间';
    return match ($template) {
        'kanban' => [
            'title' => $t,
            'updated' => $today,
            'blocks' => [
                ['type' => 'text', 'md' => '## 项目推进看板\n协作者可直接推进卡片状态或新增任务，并在右侧评论区讨论。'],
                [
                    'type' => 'board',
                    'id' => 'main-board',
                    'title' => '执行看板',
                    'columns' => ['待办', '进行中', '已完成'],
                    'cards' => [
                        ['id' => 'c1', 'title' => '确认项目目标与里程碑', 'column' => '已完成', 'tag' => '规划'],
                        ['id' => 'c2', 'title' => '整理核心数据与展示模块', 'column' => '进行中', 'tag' => '交付'],
                        ['id' => 'c3', 'title' => '邀请协作者评审并收集反馈', 'column' => '待办', 'tag' => '协作'],
                    ],
                ],
                [
                    'type' => 'checklist',
                    'id' => 'launch-check',
                    'title' => '上线检查清单',
                    'items' => [
                        ['id' => 'i1', 'text' => '核心指标与口径核对完成', 'done' => false],
                        ['id' => 'i2', 'text' => '权限与分享链接确认', 'done' => false],
                    ],
                ],
            ],
        ],
        'intake' => [
            'title' => $t,
            'updated' => $today,
            'blocks' => [
                ['type' => 'text', 'md' => '## 需求与反馈收集\n填写下方表单即可直接提交，记录会实时同步给所有协作者。'],
                [
                    'type' => 'form',
                    'id' => 'feedback-form',
                    'title' => '提交条目',
                    'submit_label' => '提交记录',
                    'fields' => [
                        ['name' => 'name', 'label' => '提交人 / 团队', 'kind' => 'text', 'required' => true],
                        ['name' => 'category', 'label' => '分类', 'kind' => 'select', 'options' => ['需求建议', '问题反馈', '数据修正', '其他'], 'required' => true],
                        ['name' => 'detail', 'label' => '详细说明', 'kind' => 'textarea', 'required' => true],
                    ],
                ],
            ],
        ],
        default => [
            'title' => $t,
            'updated' => $today,
            'blocks' => [
                ['type' => 'kpi', 'label' => '核心指标', 'value' => 1280, 'delta' => 12.4],
                ['type' => 'kpi', 'label' => '完成率', 'value' => '86%', 'delta' => 4.2],
                ['type' => 'text', 'md' => '点击右上角 **编辑模式** 可直接在页面内修改模块；协作者可勾选下方待办或在右侧抽屉发表批注。'],
                [
                    'type' => 'checklist',
                    'id' => 'todo-1',
                    'title' => '协作待办',
                    'items' => [
                        ['id' => 't1', 'text' => '核对本期核心数据', 'done' => true],
                        ['id' => 't2', 'text' => '补充团队结论与下一步动作', 'done' => false],
                    ],
                ],
                [
                    'type' => 'chart',
                    'title' => '渠道分布',
                    'kind' => 'bars',
                    'data' => [
                        ['label' => 'Direct', 'value' => 2087],
                        ['label' => 'Organic', 'value' => 1540],
                        ['label' => 'Referral', 'value' => 620],
                    ],
                ],
            ],
        ],
    };
}

function rh_default_dynamic_state(string $title): array {
    return pd_dynamic_template('default', $title);
}

/**
 * 校验 dynamic 项目的 state.json（支持 8 种 block）
 * @param mixed $state
 * @return array{ok:bool,status?:int,error?:string,state?:array<string,mixed>}
 */
function rh_validate_state(mixed $state): array {
    if (!is_array($state) || array_is_list($state)) {
        return ['ok' => false, 'status' => 422, 'error' => 'state 必须是 JSON 对象'];
    }
    $title = $state['title'] ?? null;
    if (!is_string($title) || trim($title) === '' || mb_strlen($title) > 200) {
        return ['ok' => false, 'status' => 422, 'error' => 'state.title 必须为 1–200 字的字符串'];
    }
    $updated = $state['updated'] ?? '';
    if ($updated !== null && !is_string($updated)) {
        return ['ok' => false, 'status' => 422, 'error' => 'state.updated 必须是字符串'];
    }
    $blocks = $state['blocks'] ?? null;
    if (!is_array($blocks) || !array_is_list($blocks) || count($blocks) > 200) {
        return ['ok' => false, 'status' => 422, 'error' => 'state.blocks 必须是长度 ≤200 的数组'];
    }

    foreach ($blocks as $i => $blk) {
        if (!is_array($blk) || array_is_list($blk)) {
            return ['ok' => false, 'status' => 422, 'error' => "blocks[{$i}] 必须是对象"];
        }
        $type = $blk['type'] ?? '';
        if (!is_string($type) || !in_array($type, RH_BLOCK_TYPES, true)) {
            return ['ok' => false, 'status' => 422, 'error' => "blocks[{$i}].type 不支持（允许：" . implode('/', RH_BLOCK_TYPES) . '）'];
        }
        if ($type === 'kpi') {
            if (!is_string($blk['label'] ?? null) || trim($blk['label']) === '') {
                return ['ok' => false, 'status' => 422, 'error' => "blocks[{$i}] (kpi) 缺少非空字符串 label"];
            }
            $v = $blk['value'] ?? null;
            if (!is_int($v) && !is_float($v) && !is_string($v)) {
                return ['ok' => false, 'status' => 422, 'error' => "blocks[{$i}] (kpi) value 必须是数字或字符串"];
            }
            if (isset($blk['delta']) && !is_int($blk['delta']) && !is_float($blk['delta'])) {
                return ['ok' => false, 'status' => 422, 'error' => "blocks[{$i}] (kpi) delta 必须是数字或 null"];
            }
        } elseif ($type === 'text') {
            if (!is_string($blk['md'] ?? null)) {
                return ['ok' => false, 'status' => 422, 'error' => "blocks[{$i}] (text) 缺少字符串 md"];
            }
        } elseif ($type === 'table') {
            $cols = $blk['columns'] ?? null;
            $rows = $blk['rows'] ?? null;
            if (!is_array($cols) || !array_is_list($cols) || array_filter($cols, fn($c) => !is_string($c))) {
                return ['ok' => false, 'status' => 422, 'error' => "blocks[{$i}] (table) columns 必须是字符串数组"];
            }
            if (!is_array($rows) || !array_is_list($rows) || array_filter($rows, fn($r) => !is_array($r))) {
                return ['ok' => false, 'status' => 422, 'error' => "blocks[{$i}] (table) rows 必须是二维数组"];
            }
        } elseif ($type === 'chart') {
            $kind = $blk['kind'] ?? 'bars';
            if (!is_string($kind) || trim($kind) === '') {
                return ['ok' => false, 'status' => 422, 'error' => "blocks[{$i}] (chart) kind 必须是非空字符串"];
            }
            $data = $blk['data'] ?? null;
            if (!is_array($data) || !array_is_list($data)) {
                return ['ok' => false, 'status' => 422, 'error' => "blocks[{$i}] (chart) data 必须是数组"];
            }
            foreach ($data as $j => $item) {
                if (!is_array($item) || !is_string($item['label'] ?? null)) {
                    return ['ok' => false, 'status' => 422, 'error' => "blocks[{$i}].data[{$j}] 缺少字符串 label"];
                }
                if (!is_int($item['value'] ?? null) && !is_float($item['value'] ?? null)) {
                    return ['ok' => false, 'status' => 422, 'error' => "blocks[{$i}].data[{$j}] value 必须是数字"];
                }
            }
        } elseif ($type === 'filter') {
            if (!is_string($blk['key'] ?? null) || trim($blk['key']) === '') {
                return ['ok' => false, 'status' => 422, 'error' => "blocks[{$i}] (filter) key 必须是非空字符串"];
            }
            $opts = $blk['options'] ?? null;
            if (!is_array($opts) || !array_is_list($opts) || array_filter($opts, fn($o) => !is_string($o))) {
                return ['ok' => false, 'status' => 422, 'error' => "blocks[{$i}] (filter) options 必须是字符串数组"];
            }
        } elseif ($type === 'checklist') {
            $items = $blk['items'] ?? null;
            if (!is_array($items) || !array_is_list($items)) {
                return ['ok' => false, 'status' => 422, 'error' => "blocks[{$i}] (checklist) items 必须是数组"];
            }
            foreach ($items as $j => $it) {
                if (!is_array($it) || !is_string($it['text'] ?? null)) {
                    return ['ok' => false, 'status' => 422, 'error' => "blocks[{$i}].items[{$j}] 缺少字符串 text"];
                }
            }
        } elseif ($type === 'form') {
            if (!is_string($blk['id'] ?? null) || trim($blk['id']) === '') {
                return ['ok' => false, 'status' => 422, 'error' => "blocks[{$i}] (form) 缺少非空 id"];
            }
            $fields = $blk['fields'] ?? null;
            if (!is_array($fields) || !array_is_list($fields) || !$fields) {
                return ['ok' => false, 'status' => 422, 'error' => "blocks[{$i}] (form) fields 必须是非空数组"];
            }
            foreach ($fields as $j => $fld) {
                if (!is_array($fld) || !is_string($fld['name'] ?? null) || trim($fld['name']) === '') {
                    return ['ok' => false, 'status' => 422, 'error' => "blocks[{$i}].fields[{$j}] 缺少字符串 name"];
                }
            }
        } elseif ($type === 'board') {
            $cols = $blk['columns'] ?? null;
            $cards = $blk['cards'] ?? null;
            if (!is_array($cols) || !array_is_list($cols) || !$cols || array_filter($cols, fn($c) => !is_string($c))) {
                return ['ok' => false, 'status' => 422, 'error' => "blocks[{$i}] (board) columns 必须是非空字符串数组"];
            }
            if (!is_array($cards) || !array_is_list($cards)) {
                return ['ok' => false, 'status' => 422, 'error' => "blocks[{$i}] (board) cards 必须是数组"];
            }
            foreach ($cards as $j => $card) {
                if (!is_array($card) || !is_string($card['title'] ?? null) || !is_string($card['column'] ?? null)) {
                    return ['ok' => false, 'status' => 422, 'error' => "blocks[{$i}].cards[{$j}] 缺少 title 或 column"];
                }
            }
        }
    }

    return [
        'ok' => true,
        'state' => [
            'title' => trim($title),
            'updated' => trim((string)$updated) !== '' ? trim((string)$updated) : date('Y-m-d'),
            'blocks' => $blocks,
        ],
    ];
}

function rh_projects(): array {
    rh_ensure();
    return Database::query("SELECT * FROM rh_projects WHERE COALESCE(deleted_at, '') = '' ORDER BY updated_at DESC");
}

function rh_project(string $slug): ?array {
    rh_ensure();
    $r = Database::query("SELECT * FROM rh_projects WHERE slug = ? AND COALESCE(deleted_at, '') = ''", [$slug]);
    return $r[0] ?? null;
}

function rh_create_project(
    string $slug,
    string $name,
    string $desc = '',
    string $visibility = 'public',
    string $owner = '',
    string $kind = 'static',
    string $tags = '',
    string $template = 'default'
): array {
    rh_ensure();
    $slug = strtolower(trim($slug));
    $name = trim($name);
    if (!rh_slug_ok($slug)) return ['ok' => false, 'error' => 'slug 仅允许小写字母/数字/点/下划线/短横线，2–79 位'];
    if ($name === '' || mb_strlen($name) > 120) return ['ok' => false, 'error' => '项目名称须为 1–120 字'];
    if (!in_array($kind, RH_ALLOWED_KINDS, true)) return ['ok' => false, 'error' => '不支持的项目类型：' . $kind];

    $existing = Database::query("SELECT id FROM rh_projects WHERE slug = ?", [$slug]);
    if ($existing) return ['ok' => false, 'error' => 'slug 已存在（含已软删记录，请更换 slug）'];

    $now = date('Y-m-d H:i:s');
    Database::insert('rh_projects', [
        'slug' => $slug,
        'name' => $name,
        'description' => trim($desc),
        'kind' => $kind,
        'tags' => trim($tags),
        'visibility' => in_array($visibility, ['public', 'link', 'password', 'members'], true) ? $visibility : 'public',
        'owner' => $owner,
        'deleted_at' => '',
        'created_at' => $now,
        'updated_at' => $now,
    ]);
    $project = rh_project($slug);
    if ($project && $owner !== '') {
        pd_set_collaborator((int)$project['id'], $owner, $owner, 'owner');
    }
    if ($kind === 'dynamic' && $project) {
        rh_save_state($slug, pd_dynamic_template($template, $name), '初始化动态协作项目', $owner);
    }
    return ['ok' => true, 'project' => $project];
}

function rh_update_project(string $slug, string $name, ?string $desc = null, ?string $tags = null): array {
    rh_ensure();
    $p = rh_project($slug);
    if (!$p) return ['ok' => false, 'error' => '项目不存在'];
    $name = trim($name);
    if ($name === '' || mb_strlen($name) > 120) return ['ok' => false, 'error' => '项目名称须为 1–120 字'];
    $newDesc = $desc !== null ? trim($desc) : (string)($p['description'] ?? '');
    $newTags = $tags !== null ? trim($tags) : (string)($p['tags'] ?? '');
    Database::execute(
        "UPDATE rh_projects SET name = ?, description = ?, tags = ?, updated_at = ? WHERE id = ?",
        [$name, $newDesc, $newTags, date('Y-m-d H:i:s'), (int)$p['id']]
    );
    return ['ok' => true, 'project' => rh_project($slug)];
}

function rh_delete_project(string $slug): bool {
    rh_ensure();
    $p = rh_project($slug);
    if (!$p) return false;
    $now = date('Y-m-d H:i:s');
    Database::execute("UPDATE rh_projects SET deleted_at = ?, updated_at = ? WHERE id = ?", [$now, $now, (int)$p['id']]);
    $srcDir = rh_root() . '/' . $slug;
    if (is_dir($srcDir)) {
        $trashRoot = rh_root() . '/_trash';
        if (!is_dir($trashRoot)) @mkdir($trashRoot, 0755, true);
        @rename($srcDir, $trashRoot . '/' . $slug . '-' . date('Ymd-His'));
    }
    return true;
}

function rh_commit_staged(array $project, string $stagedDir, string $note, string $by, string $preferredEntry = ''): array {
    $pid = (int)$project['id'];
    $slug = (string)$project['slug'];
    $next = (int)(Database::query("SELECT COALESCE(MAX(version),0) AS v FROM rh_versions WHERE project_id = ?", [$pid])[0]['v'] ?? 0) + 1;

    $entry = rh_detect_entry($stagedDir, $preferredEntry);
    [$count, $bytes] = rh_dir_stats($stagedDir);
    if ($count === 0) return ['ok' => false, 'error' => '没有可发布的文件'];
    if (rh_total_bytes() + $bytes > RH_QUOTA_BYTES) {
        return ['ok' => false, 'status' => 413, 'error' => '超出托管总配额（默认 1 GB），请先清理旧项目'];
    }

    $projRoot = rh_root() . '/' . $slug;
    if (!is_dir($projRoot) && !mkdir($projRoot, 0755, true)) return ['ok' => false, 'error' => '无法创建项目目录'];
    $dest = $projRoot . '/' . $next;
    if (!@rename($stagedDir, $dest)) return ['ok' => false, 'error' => '无法提交版本目录'];

    Database::execute("UPDATE rh_versions SET status = 'archived' WHERE project_id = ?", [$pid]);
    Database::insert('rh_versions', [
        'project_id' => $pid, 'version' => $next, 'note' => $note, 'entry' => $entry,
        'file_count' => $count, 'bytes' => $bytes, 'status' => 'active',
        'created_by' => $by, 'created_at' => date('Y-m-d H:i:s'),
    ]);
    Database::execute("UPDATE rh_projects SET updated_at = ? WHERE id = ?", [date('Y-m-d H:i:s'), $pid]);
    return ['ok' => true, 'version' => $next, 'files' => $count, 'bytes' => $bytes, 'entry' => $entry];
}

function rh_publish(string $slug, string $src, string $note = '', string $by = ''): array {
    rh_ensure();
    $p = rh_project($slug);
    if (!$p) return ['ok' => false, 'error' => '项目不存在'];
    if (($p['kind'] ?? 'static') === 'dynamic') return ['ok' => false, 'error' => 'dynamic 类型项目请使用状态编辑接口'];
    if ($src === '' || !file_exists($src)) return ['ok' => false, 'error' => '源路径不存在: ' . $src];

    $inbox = rh_root() . '/_staging';
    if (!is_dir($inbox)) mkdir($inbox, 0755, true);
    $tmp = $inbox . '/' . bin2hex(random_bytes(8));
    mkdir($tmp, 0755, true);

    $count = 0; $bytes = 0; $preferred = '';
    try {
        if (is_file($src)) {
            $base = basename($src);
            if (!rh_ext_allowed($base)) return ['ok' => false, 'error' => '不允许的文件类型：' . $base];
            $sz = (int)filesize($src);
            if ($sz > RH_MAX_SINGLE_FILE_BYTES) return ['ok' => false, 'status' => 413, 'error' => '单文件超过 50 MB 上限：' . $base];
            copy($src, $tmp . '/' . $base);
            if (in_array(strtolower(pathinfo($base, PATHINFO_EXTENSION)), ['html', 'htm'], true)) $preferred = $base;
        } else {
            $srcReal = realpath($src);
            if ($srcReal === false) return ['ok' => false, 'error' => '源目录不可读'];
            $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($srcReal, FilesystemIterator::SKIP_DOTS));
            foreach ($it as $f) {
                if ($f->isLink() || !$f->isFile()) continue;
                $relRaw = ltrim(str_replace('\\', '/', substr($f->getPathname(), strlen($srcReal))), '/');
                $rel = rh_normalize_rel($relRaw);
                if ($rel === null || rh_should_skip_entry($rel)) continue;
                if (!rh_ext_allowed($rel)) return ['ok' => false, 'error' => '目录包含不允许的文件类型：' . $rel];
                $count++;
                if ($count > RH_MAX_FILE_COUNT) return ['ok' => false, 'error' => '文件数超过 ' . RH_MAX_FILE_COUNT . ' 上限'];
                $sz = (int)$f->getSize();
                if ($sz > RH_MAX_SINGLE_FILE_BYTES) return ['ok' => false, 'status' => 413, 'error' => '单文件超过 50 MB 上限：' . $rel];
                $bytes += $sz;
                if ($bytes > RH_MAX_UNZIP_BYTES) return ['ok' => false, 'status' => 413, 'error' => '总大小超过 200 MB 上限'];
                $dst = $tmp . '/' . $rel;
                if (!is_dir(dirname($dst))) mkdir(dirname($dst), 0755, true);
                copy($f->getPathname(), $dst);
            }
        }
        return rh_commit_staged($p, $tmp, $note, $by, $preferred);
    } finally {
        if (is_dir($tmp)) rh_rmtree($tmp);
    }
}

function rh_publish_zip(string $slug, string $zipPath, string $note = '', string $by = ''): array {
    rh_ensure();
    $p = rh_project($slug);
    if (!$p) return ['ok' => false, 'error' => '项目不存在'];
    if (($p['kind'] ?? 'static') === 'dynamic') return ['ok' => false, 'error' => 'dynamic 类型项目不支持 zip 上传'];
    if (!is_file($zipPath)) return ['ok' => false, 'error' => 'zip 文件不存在'];
    $zipSize = (int)filesize($zipPath);
    if ($zipSize <= 0) return ['ok' => false, 'error' => 'zip 文件为空'];
    if ($zipSize > RH_MAX_ZIP_BYTES) return ['ok' => false, 'status' => 413, 'error' => 'zip 压缩包超过 50 MB 上限'];

    $zip = new ZipArchive();
    if ($zip->open($zipPath) !== true) return ['ok' => false, 'error' => '无效的 zip 文件'];
    $zipOpen = true;

    $inbox = rh_root() . '/_staging';
    if (!is_dir($inbox)) mkdir($inbox, 0755, true);
    $tmp = $inbox . '/' . bin2hex(random_bytes(8));
    mkdir($tmp, 0755, true);
    $tmpReal = realpath($tmp) ?: $tmp;

    try {
        $fileCount = 0; $totalBytes = 0;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stat = $zip->statIndex($i);
            if (!is_array($stat)) continue;
            $rawName = (string)($stat['name'] ?? '');
            if ($rawName === '') continue;

            if (str_starts_with($rawName, '/') || str_starts_with($rawName, '\\') || preg_match('/^[A-Za-z]:/', $rawName)) {
                return ['ok' => false, 'error' => '压缩包包含绝对路径：' . $rawName];
            }
            $opsys = 0; $attr = 0;
            if ($zip->getExternalAttributesIndex($i, $opsys, $attr)) {
                $mode = ($attr >> 16) & 0170000;
                if ($mode === 0120000) return ['ok' => false, 'error' => '压缩包禁止包含符号链接：' . $rawName];
                if (in_array($mode, [0020000, 0060000, 0010000, 0140000], true)) {
                    return ['ok' => false, 'error' => '压缩包禁止包含设备/特殊文件：' . $rawName];
                }
            }
            $isDir = str_ends_with($rawName, '/');
            $rel = rh_normalize_rel($rawName);
            if ($rel === null) return ['ok' => false, 'error' => '压缩包包含非法路径或穿越：' . $rawName];
            if (rh_should_skip_entry($rel) || $isDir) continue;
            if (!rh_ext_allowed($rel)) return ['ok' => false, 'error' => '压缩包包含不允许的文件类型：' . $rel];

            $fileCount++;
            if ($fileCount > RH_MAX_FILE_COUNT) return ['ok' => false, 'error' => '压缩包文件数超过 ' . RH_MAX_FILE_COUNT . ' 上限'];

            $dst = $tmpReal . '/' . $rel;
            $parent = dirname($dst);
            if (!is_dir($parent)) mkdir($parent, 0755, true);
            $parentReal = realpath($parent);
            if ($parentReal === false || ($parentReal !== $tmpReal && !str_starts_with($parentReal, $tmpReal . DIRECTORY_SEPARATOR))) {
                return ['ok' => false, 'error' => '路径穿越被拦截：' . $rawName];
            }

            $stream = $zip->getStream($rawName);
            if ($stream === false) return ['ok' => false, 'error' => '无法读取压缩包条目：' . $rawName];
            $out = fopen($dst, 'wb');
            if ($out === false) { fclose($stream); return ['ok' => false, 'error' => '无法写入临时文件：' . $rel]; }
            $written = 0;
            while (!feof($stream)) {
                $chunk = fread($stream, 65536);
                if ($chunk === false) break;
                $len = strlen($chunk);
                if ($len === 0) continue;
                $written += $len; $totalBytes += $len;
                if ($written > RH_MAX_SINGLE_FILE_BYTES) {
                    fclose($out); fclose($stream);
                    return ['ok' => false, 'status' => 413, 'error' => '单文件解压超过 50 MB 上限：' . $rel];
                }
                if ($totalBytes > RH_MAX_UNZIP_BYTES) {
                    fclose($out); fclose($stream);
                    return ['ok' => false, 'status' => 413, 'error' => '压缩包解压总大小超过 200 MB 上限'];
                }
                fwrite($out, $chunk);
            }
            fclose($out);
            fclose($stream);
        }
        $zip->close();
        $zipOpen = false;

        if ($fileCount === 0) return ['ok' => false, 'error' => '压缩包内没有可托管的有效文件'];
        $top = array_values(array_filter(scandir($tmpReal) ?: [], fn($x) => $x !== '.' && $x !== '..' && !str_starts_with($x, '.')));
        $staged = (count($top) === 1 && is_dir($tmpReal . '/' . $top[0])) ? $tmpReal . '/' . $top[0] : $tmpReal;
        return rh_commit_staged($p, $staged, $note, $by);
    } finally {
        if ($zipOpen) $zip->close();
        if (is_dir($tmp)) rh_rmtree($tmp);
    }
}

/** @param array<int,array{name:string,tmp_name?:string,content?:string}> $files */
function rh_publish_static_files(string $slug, array $files, string $note = '', string $by = ''): array {
    rh_ensure();
    $p = rh_project($slug);
    if (!$p) return ['ok' => false, 'error' => '项目不存在'];
    if (($p['kind'] ?? 'static') === 'dynamic') return ['ok' => false, 'error' => 'dynamic 类型项目请使用状态编辑接口'];
    if (!$files) return ['ok' => false, 'error' => '请至少上传一个文件'];

    $inbox = rh_root() . '/_staging';
    if (!is_dir($inbox)) mkdir($inbox, 0755, true);
    $tmp = $inbox . '/' . bin2hex(random_bytes(8));
    mkdir($tmp, 0755, true);
    $tmpReal = realpath($tmp) ?: $tmp;

    try {
        $count = 0; $totalBytes = 0; $singleHtml = '';
        foreach ($files as $f) {
            $rel = rh_normalize_rel((string)($f['name'] ?? ''));
            if ($rel === null) return ['ok' => false, 'error' => '非法文件名：' . (string)($f['name'] ?? '')];
            if (!rh_ext_allowed($rel)) return ['ok' => false, 'error' => '不允许的文件类型：' . $rel];
            $count++;
            if ($count > RH_MAX_FILE_COUNT) return ['ok' => false, 'error' => '文件总数超过 ' . RH_MAX_FILE_COUNT . ' 上限'];
            $dst = $tmpReal . '/' . $rel;
            if (!is_dir(dirname($dst))) mkdir(dirname($dst), 0755, true);
            if (isset($f['content'])) {
                $len = strlen((string)$f['content']);
                if ($len > RH_MAX_SINGLE_FILE_BYTES) return ['ok' => false, 'status' => 413, 'error' => '单文件超过 50 MB 上限：' . $rel];
                $totalBytes += $len;
                if ($totalBytes > RH_MAX_UNZIP_BYTES) return ['ok' => false, 'status' => 413, 'error' => '总大小超过 200 MB 上限'];
                file_put_contents($dst, (string)$f['content']);
            } elseif (!empty($f['tmp_name']) && is_file((string)$f['tmp_name'])) {
                $len = (int)filesize((string)$f['tmp_name']);
                if ($len > RH_MAX_SINGLE_FILE_BYTES) return ['ok' => false, 'status' => 413, 'error' => '单文件超过 50 MB 上限：' . $rel];
                $totalBytes += $len;
                if ($totalBytes > RH_MAX_UNZIP_BYTES) return ['ok' => false, 'status' => 413, 'error' => '总大小超过 200 MB 上限'];
                copy((string)$f['tmp_name'], $dst);
            } else {
                continue;
            }
            if (in_array(strtolower(pathinfo($rel, PATHINFO_EXTENSION)), ['html', 'htm'], true)) $singleHtml = $rel;
        }
        $preferred = ($count === 1 && $singleHtml !== '') ? $singleHtml : '';
        return rh_commit_staged($p, $tmpReal, $note, $by, $preferred);
    } finally {
        if (is_dir($tmp)) rh_rmtree($tmp);
    }
}

function rh_get_state(string $slug): ?array {
    rh_ensure();
    $p = rh_project($slug);
    if (!$p || ($p['kind'] ?? 'static') !== 'dynamic') return null;
    $act = rh_active_version((int)$p['id']);
    if ($act) {
        $file = rh_root() . '/' . $slug . '/' . (int)$act['version'] . '/state.json';
        if (is_file($file)) {
            $decoded = json_decode((string)file_get_contents($file), true);
            if (is_array($decoded)) return $decoded;
        }
    }
    return rh_default_dynamic_state((string)$p['name']);
}

/**
 * 保存动态项目状态（支持 expectedVersion 乐观锁防多人覆盖）
 */
function rh_save_state(string $slug, mixed $state, string $note = '更新状态', string $by = '', int $expectedVersion = 0): array {
    rh_ensure();
    $p = rh_project($slug);
    if (!$p) return ['ok' => false, 'status' => 404, 'error' => '项目不存在'];
    if (($p['kind'] ?? 'static') !== 'dynamic') return ['ok' => false, 'status' => 400, 'error' => '仅 dynamic 项目支持状态编辑'];

    $pid = (int)$p['id'];
    $act = rh_active_version($pid);
    $curVer = (int)($act['version'] ?? 0);
    if ($expectedVersion > 0 && $curVer !== $expectedVersion) {
        return [
            'ok' => false,
            'status' => 409,
            'error' => "版本冲突：当前最新为 v{$curVer}（你的基线是 v{$expectedVersion}），请先同步最新版本",
            'current_version' => $curVer,
        ];
    }

    $check = rh_validate_state($state);
    if (!$check['ok']) return $check;

    $clean = $check['state'];
    $json = json_encode($clean, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . "\n";
    $bytes = strlen($json);
    $next = (int)(Database::query("SELECT COALESCE(MAX(version),0) AS v FROM rh_versions WHERE project_id = ?", [$pid])[0]['v'] ?? 0) + 1;
    $dest = rh_root() . '/' . $slug . '/' . $next;
    if (!is_dir($dest) && !mkdir($dest, 0755, true)) return ['ok' => false, 'status' => 500, 'error' => '无法创建版本目录'];
    $tmpFile = $dest . '/state.json.tmp';
    file_put_contents($tmpFile, $json);
    rename($tmpFile, $dest . '/state.json');

    Database::execute("UPDATE rh_versions SET status = 'archived' WHERE project_id = ?", [$pid]);
    Database::insert('rh_versions', [
        'project_id' => $pid, 'version' => $next, 'note' => $note, 'entry' => 'state.json',
        'file_count' => 1, 'bytes' => $bytes, 'status' => 'active',
        'created_by' => $by, 'created_at' => date('Y-m-d H:i:s'),
    ]);
    Database::execute("UPDATE rh_projects SET updated_at = ? WHERE id = ?", [date('Y-m-d H:i:s'), $pid]);
    return ['ok' => true, 'version' => $next, 'state' => $clean];
}

// ═══════════════════════════════════════════════════════════════════════
// ProDeck 协作原语：角色 / 评论批注 / 表单提交 / 准实时快照
// ═══════════════════════════════════════════════════════════════════════

function pd_role_rank(string $role): int {
    return match ($role) {
        'owner' => 4,
        'editor' => 3,
        'commenter' => 2,
        'viewer' => 1,
        default => 0,
    };
}

function pd_collaborators(int $projectId): array {
    rh_ensure();
    return Database::query("SELECT * FROM pd_collaborators WHERE project_id = ? ORDER BY id ASC", [$projectId]);
}

function pd_set_collaborator(int $projectId, string $identity, string $displayName = '', string $role = 'commenter'): array {
    rh_ensure();
    $identity = trim($identity);
    if ($identity === '' || mb_strlen($identity) > 120) return ['ok' => false, 'error' => '协作者标识不能为空'];
    if (!in_array($role, PD_ROLES, true)) return ['ok' => false, 'error' => '非法角色'];
    $display = trim($displayName) !== '' ? trim($displayName) : $identity;
    $existing = Database::query("SELECT id FROM pd_collaborators WHERE project_id = ? AND identity = ?", [$projectId, $identity]);
    if ($existing) {
        Database::execute("UPDATE pd_collaborators SET display_name = ?, role = ? WHERE id = ?", [$display, $role, (int)$existing[0]['id']]);
    } else {
        Database::insert('pd_collaborators', [
            'project_id' => $projectId, 'identity' => $identity,
            'display_name' => $display, 'role' => $role, 'created_at' => date('Y-m-d H:i:s'),
        ]);
    }
    return ['ok' => true];
}

function pd_remove_collaborator(int $projectId, string $identity): bool {
    rh_ensure();
    Database::execute("DELETE FROM pd_collaborators WHERE project_id = ? AND identity = ?", [$projectId, trim($identity)]);
    return true;
}

/**
 * 当前登录会话是否具备 ProDeck 独立管理权限（可新建项目、改元信息、发版、建分享链接）
 */
function pd_can_manage(): bool {
    if (empty($_SESSION['admin_login'])) return false;
    if (($_SESSION['admin_role'] ?? '') === 'admin') return true;
    return function_exists('has_perm') && has_perm('prodeck');
}

/**
 * 当前账号是否为纯 ProDeck 协作成员（无其他后台模块权限，默认入口应直达 /p 前台目录）
 */
function pd_is_portal_only_user(): bool {
    if (empty($_SESSION['admin_login'])) return false;
    $role = (string)($_SESSION['admin_role'] ?? '');
    if ($role === 'admin' || $role === '') return false;
    if (!function_exists('role_perms')) return false;
    $perms = role_perms()[$role] ?? [];
    if (!in_array('prodeck', $perms, true)) return false;
    $extra = array_diff($perms, ['prodeck', 'security']);
    return $extra === [];
}

/**
 * 解析当前会话在指定项目中的协作角色与身份
 * @return array{allowed:bool,role:string,actor:string}
 */
function pd_resolve_actor(array $project, ?array $share = null): array {
    $isAdmin = !empty($_SESSION['admin_login']);
    $isMember = !empty($_SESSION['member_id']);
    $slug = (string)$project['slug'];
    $vis = (string)$project['visibility'];
    $unlocked = !empty($_SESSION['rh_unlock'][$slug]);

    if ($isAdmin) {
        $actor = (string)($_SESSION['admin_user'] ?? 'admin');
        $adminRole = (string)($_SESSION['admin_role'] ?? '');
        if ($adminRole === 'admin') {
            return ['allowed' => true, 'role' => 'owner', 'actor' => $actor];
        }
        // 检查项目级显式协作者角色
        $explicitRole = '';
        foreach (pd_collaborators((int)$project['id']) as $c) {
            if ((string)$c['identity'] === $actor) {
                $explicitRole = (string)$c['role'];
                break;
            }
        }
        // 具备 prodeck 独立权限：全项目至少具备 editor 编辑权（若显式授予 owner 则升级为 owner）
        if (function_exists('has_perm') && has_perm('prodeck')) {
            $role = $explicitRole === 'owner' ? 'owner' : 'editor';
            return ['allowed' => true, 'role' => $role, 'actor' => $actor];
        }
        if ($explicitRole !== '') {
            return ['allowed' => true, 'role' => $explicitRole, 'actor' => $actor];
        }
        $validShare = ($share !== null && (int)$share['project_id'] === (int)$project['id']);
        if ($vis === 'public' || $vis === 'members' || $validShare || ($vis === 'password' && $unlocked)) {
            return ['allowed' => true, 'role' => 'commenter', 'actor' => $actor];
        }
        return ['allowed' => false, 'role' => 'none', 'actor' => ''];
    }

    // 查显式协作者表（支持 member_email / member_name / member_id）
    $memberIdentities = array_filter([
        (string)($_SESSION['member_email'] ?? ''),
        (string)($_SESSION['member_name'] ?? ''),
        !empty($_SESSION['member_id']) ? ('member:' . $_SESSION['member_id']) : '',
    ]);
    if ($isMember && $memberIdentities) {
        foreach (pd_collaborators((int)$project['id']) as $c) {
            if (in_array((string)$c['identity'], $memberIdentities, true)) {
                return ['allowed' => true, 'role' => (string)$c['role'], 'actor' => (string)($c['display_name'] ?: $c['identity'])];
            }
        }
    }

    $validShare = ($share !== null && (int)$share['project_id'] === (int)$project['id']);
    $allowed = ($vis === 'public') || ($vis === 'members' && $isMember) || $validShare || ($vis === 'password' && $unlocked);
    if (!$allowed) {
        return ['allowed' => false, 'role' => 'none', 'actor' => ''];
    }

    if ($isMember) {
        $actor = (string)($_SESSION['member_name'] ?? ($_SESSION['member_email'] ?? ('成员#' . $_SESSION['member_id'])));
        return ['allowed' => true, 'role' => 'commenter', 'actor' => $actor];
    }
    return ['allowed' => true, 'role' => 'viewer', 'actor' => '访客'];
}

/**
 * 列出当前登录会话有权限访问的全部 ProDeck 项目（附带角色、最新版本与待处理评论数）
 * @return array<int,array<string,mixed>>
 */
function pd_accessible_projects(): array {
    rh_ensure();
    $canManage = pd_can_manage();
    $out = [];
    foreach (rh_projects() as $p) {
        $ctx = pd_resolve_actor($p, null);
        if (!$ctx['allowed']) continue;
        $pid = (int)$p['id'];
        $act = rh_active_version($pid);
        $openCmts = count(pd_comments($pid, 'open'));
        $rank = pd_role_rank($ctx['role']);
        $out[] = [
            'id' => $pid,
            'slug' => (string)$p['slug'],
            'name' => (string)$p['name'],
            'description' => (string)($p['description'] ?? ''),
            'kind' => (string)($p['kind'] ?: 'static'),
            'tags' => (string)($p['tags'] ?? ''),
            'visibility' => (string)$p['visibility'],
            'updated_at' => (string)($p['updated_at'] ?? ''),
            'version' => (int)($act['version'] ?? 0),
            'file_count' => (int)($act['file_count'] ?? 0),
            'bytes' => (int)($act['bytes'] ?? 0),
            'open_comments' => $openCmts,
            'role' => $ctx['role'],
            'can_edit' => $rank >= 3 || $canManage,
            'can_manage' => $canManage,
        ];
    }
    return $out;
}

function pd_comments(int $projectId, string $status = ''): array {
    rh_ensure();
    if ($status !== '' && in_array($status, ['open', 'resolved'], true)) {
        return Database::query("SELECT * FROM pd_comments WHERE project_id = ? AND status = ? ORDER BY id DESC LIMIT 200", [$projectId, $status]);
    }
    return Database::query("SELECT * FROM pd_comments WHERE project_id = ? ORDER BY id DESC LIMIT 200", [$projectId]);
}

function pd_add_comment(int $projectId, int $version, string $author, string $authorRole, string $body, string $anchor = ''): array {
    rh_ensure();
    $body = trim($body);
    if ($body === '' || mb_strlen($body) > 2000) return ['ok' => false, 'error' => '评论内容须为 1–2000 字'];
    $now = date('Y-m-d H:i:s');
    $id = Database::insert('pd_comments', [
        'project_id' => $projectId,
        'version' => $version,
        'author' => trim($author) ?: '协作者',
        'author_role' => $authorRole,
        'anchor' => mb_substr(trim($anchor), 0, 80),
        'body' => $body,
        'status' => 'open',
        'resolved_by' => '',
        'created_at' => $now,
        'updated_at' => $now,
    ]);
    Database::execute("UPDATE rh_projects SET updated_at = ? WHERE id = ?", [$now, $projectId]);
    $row = Database::query("SELECT * FROM pd_comments WHERE id = ?", [$id]);
    return ['ok' => true, 'comment' => $row[0] ?? null];
}

function pd_toggle_comment(int $projectId, int $commentId, string $actor): array {
    rh_ensure();
    $rows = Database::query("SELECT * FROM pd_comments WHERE id = ? AND project_id = ?", [$commentId, $projectId]);
    if (!$rows) return ['ok' => false, 'status' => 404, 'error' => '评论不存在'];
    $cur = (string)$rows[0]['status'];
    $next = $cur === 'resolved' ? 'open' : 'resolved';
    $resolvedBy = $next === 'resolved' ? $actor : '';
    $now = date('Y-m-d H:i:s');
    Database::execute("UPDATE pd_comments SET status = ?, resolved_by = ?, updated_at = ? WHERE id = ?", [$next, $resolvedBy, $now, $commentId]);
    Database::execute("UPDATE rh_projects SET updated_at = ? WHERE id = ?", [$now, $projectId]);
    return ['ok' => true, 'status' => $next, 'resolved_by' => $resolvedBy];
}

function pd_records(int $projectId, string $blockId = '', int $limit = 100): array {
    rh_ensure();
    $limit = max(1, min(500, $limit));
    if ($blockId !== '') {
        $rows = Database::query("SELECT * FROM pd_records WHERE project_id = ? AND block_id = ? ORDER BY id DESC LIMIT {$limit}", [$projectId, $blockId]);
    } else {
        $rows = Database::query("SELECT * FROM pd_records WHERE project_id = ? ORDER BY id DESC LIMIT {$limit}", [$projectId]);
    }
    foreach ($rows as &$r) {
        $r['payload'] = json_decode((string)$r['payload_json'], true) ?: [];
        unset($r['payload_json']);
    }
    return $rows;
}

function pd_add_record(int $projectId, string $blockId, string $author, array $payload): array {
    rh_ensure();
    $blockId = trim($blockId);
    if ($blockId === '' || mb_strlen($blockId) > 80) return ['ok' => false, 'error' => 'block_id 非法'];
    if (!$payload) return ['ok' => false, 'error' => '提交内容不能为空'];
    $now = date('Y-m-d H:i:s');
    $id = Database::insert('pd_records', [
        'project_id' => $projectId,
        'block_id' => $blockId,
        'author' => trim($author) ?: '访客',
        'payload_json' => json_encode($payload, JSON_UNESCAPED_UNICODE),
        'created_at' => $now,
    ]);
    Database::execute("UPDATE rh_projects SET updated_at = ? WHERE id = ?", [$now, $projectId]);
    return ['ok' => true, 'id' => $id, 'created_at' => $now];
}

function rh_versions(int $projectId): array {
    rh_ensure();
    return Database::query("SELECT * FROM rh_versions WHERE project_id = ? ORDER BY version DESC", [$projectId]);
}

function rh_active_version(int $projectId): ?array {
    rh_ensure();
    $r = Database::query("SELECT * FROM rh_versions WHERE project_id = ? AND status = 'active' ORDER BY version DESC LIMIT 1", [$projectId]);
    return $r[0] ?? null;
}

function rh_activate(int $projectId, int $version): bool {
    rh_ensure();
    $ok = Database::query("SELECT id FROM rh_versions WHERE project_id = ? AND version = ?", [$projectId, $version]);
    if (!$ok) return false;
    Database::execute("UPDATE rh_versions SET status = 'archived' WHERE project_id = ?", [$projectId]);
    Database::execute("UPDATE rh_versions SET status = 'active' WHERE project_id = ? AND version = ?", [$projectId, $version]);
    Database::execute("UPDATE rh_projects SET updated_at = ? WHERE id = ?", [date('Y-m-d H:i:s'), $projectId]);
    return true;
}

function rh_set_visibility(int $projectId, string $visibility, string $password = ''): bool {
    rh_ensure();
    if (!in_array($visibility, ['public', 'link', 'password', 'members'], true)) return false;
    $hash = $password !== '' ? password_hash($password, PASSWORD_DEFAULT) : '';
    Database::execute(
        "UPDATE rh_projects SET visibility = ?, password_hash = COALESCE(NULLIF(?,''), password_hash), updated_at = ? WHERE id = ?",
        [$visibility, $hash, date('Y-m-d H:i:s'), $projectId]
    );
    return true;
}

function rh_make_share(string $slug, string $note = '', string $expires = ''): string {
    rh_ensure();
    $p = rh_project($slug);
    if (!$p) return '';
    $token = bin2hex(random_bytes(16));
    Database::insert('rh_shares', [
        'project_id' => (int)$p['id'], 'token' => $token, 'note' => $note,
        'expires_at' => $expires, 'created_at' => date('Y-m-d H:i:s'),
    ]);
    return $token;
}

function rh_shares(int $projectId): array {
    rh_ensure();
    return Database::query("SELECT * FROM rh_shares WHERE project_id = ? ORDER BY id DESC", [$projectId]);
}

function rh_share_valid(string $token): ?array {
    if ($token === '') return null;
    rh_ensure();
    $r = Database::query("SELECT * FROM rh_shares WHERE token = ?", [$token]);
    if (!$r) return null;
    $s = $r[0];
    if (!empty($s['expires_at']) && strtotime((string)$s['expires_at']) < time()) return null;
    return $s;
}

function rh_log_view(int $projectId, int $version, string $path): void {
    try {
        rh_ensure();
        Database::insert('rh_views', [
            'project_id' => $projectId, 'version' => $version, 'path' => $path,
            'ip' => $_SERVER['REMOTE_ADDR'] ?? '', 'ua' => substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 200),
            'created_at' => date('Y-m-d H:i:s'),
        ]);
    } catch (\Throwable $e) {}
}

function rh_mime(string $path): string {
    $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
    return [
        'html' => 'text/html; charset=utf-8', 'htm' => 'text/html; charset=utf-8',
        'css' => 'text/css; charset=utf-8', 'js' => 'application/javascript; charset=utf-8',
        'mjs' => 'application/javascript; charset=utf-8',
        'json' => 'application/json; charset=utf-8', 'svg' => 'image/svg+xml',
        'png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg',
        'gif' => 'image/gif', 'webp' => 'image/webp', 'ico' => 'image/x-icon',
        'woff' => 'font/woff', 'woff2' => 'font/woff2', 'ttf' => 'font/ttf',
        'pdf' => 'application/pdf', 'txt' => 'text/plain; charset=utf-8',
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
        'md' => 'text/markdown; charset=utf-8',
        'csv' => 'text/csv; charset=utf-8', 'mp4' => 'video/mp4', 'webm' => 'video/webm',
    ][$ext] ?? 'application/octet-stream';
}
