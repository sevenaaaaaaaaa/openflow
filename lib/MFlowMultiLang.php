<?php
declare(strict_types=1);
/**
 * MFlowMultiLang —— 10 语言「重写非直译」编排 + AI 引用感知探测 + 四轨道外发人工闸门（P1-G4）
 *
 * 保持「OpenFlow 负责状态机、闸门与证据，重型多语言写作由外部强 Agent 认领」的治理架构：
 *   1. 10 语言本地化重写任务扇出（en/zh/zh-TW/ja/ko/de/fr/pt/ru/it），每语种带文化适配简报（非直译）
 *   2. AI 引用感知探测落库（mf_citations），发现品牌引用缺口自动触发 MFlow 改稿任务
 *   3. 四轨道站外分发人工闸门（owned_site / social_cn / social_global / newsletter_community），
 *      必须经人工拍板批准后才放行，并广播至 LinkTo 审批终端
 */

if (!defined('MFLOW_TEN_LANGUAGES')) {
    define('MFLOW_TEN_LANGUAGES', [
        'zh'    => ['label' => '简体中文',   'brief' => '面向中文读者重写：使用本土行业案例、人民币口径与微信/知乎阅读节奏，严禁翻译腔'],
        'zh-TW' => ['label' => '繁體中文',   'brief' => '面向繁中市場重寫：轉換為在地慣用語彙與港台商業案例，不直譯簡中術語'],
        'en'    => ['label' => 'English',    'brief' => 'Rewrite natively for global English readers: lead with bottom-line thesis, USD/SaaS benchmarks, concise scannable H2s'],
        'ja'    => ['label' => '日本語',     'brief' => '日本語読者向けに再構成：丁寧で論理的な導入・具体事例・比較表を重視し直訳を避ける'],
        'ko'    => ['label' => '한국어',     'brief' => '한국 독자 관점으로 재작성: 핵심 요약 선제시, 현지 트렌드 사례와 명확한 CTA 적용'],
        'de'    => ['label' => 'Deutsch',    'brief' => 'Für DACH-Leser neu strukturieren: Fakten, Datenschutz/DSGVO-Bezug und präzise Fachbegriffe'],
        'fr'    => ['label' => 'Français',   'brief' => 'Réécrire naturellement pour le public francophone : argumentation structurée et exemples locaux'],
        'pt'    => ['label' => 'Português',  'brief' => 'Reescrever para o público lusófono/Brasil com exemplos práticos e tom direto'],
        'ru'    => ['label' => 'Русский',    'brief' => 'Переписать естественно для русскоязычной аудитории с акцентом на технические детали и практику'],
        'it'    => ['label' => 'Italiano',   'brief' => 'Riscrivere in italiano naturale con casi concreti e struttura editoriale chiara'],
    ]);
}

if (!defined('MFLOW_FOUR_TRACKS')) {
    define('MFLOW_FOUR_TRACKS', [
        'owned_site'           => '自有站点与多语种博客',
        'social_cn'            => '中文社媒轨道（公众号/知乎/小红书/即刻）',
        'social_global'        => '国际社媒轨道（X/LinkedIn/Reddit/Medium）',
        'newsletter_community' => '邮件订阅与社群轨道（Newsletter/飞书/Discord）',
    ]);
}

if (!function_exists('mflow_multilang_ensure')) {

    function mflow_multilang_ensure(): void {
        static $readyConnId = null;
        require_once __DIR__ . '/Database.php';
        $conn = Database::conn();
        $cid = spl_object_id($conn);
        if ($readyConnId === $cid) return;

        $conn->exec("CREATE TABLE IF NOT EXISTS mf_multilang_jobs (
            id TEXT PRIMARY KEY,
            source_task_id TEXT NOT NULL,
            lang TEXT NOT NULL,
            title TEXT NOT NULL,
            rewrite_brief TEXT NOT NULL,
            status TEXT NOT NULL DEFAULT 'queued',
            output_article_id TEXT NOT NULL DEFAULT '',
            created_at TEXT NOT NULL,
            updated_at TEXT NOT NULL
        )");
        $conn->exec("CREATE UNIQUE INDEX IF NOT EXISTS idx_mf_ml_task_lang ON mf_multilang_jobs(source_task_id, lang)");

        $conn->exec("CREATE TABLE IF NOT EXISTS mf_citations (
            id TEXT PRIMARY KEY,
            engine TEXT NOT NULL,
            query TEXT NOT NULL,
            cited INTEGER NOT NULL DEFAULT 0,
            cited_url TEXT NOT NULL DEFAULT '',
            competitors_json TEXT NOT NULL DEFAULT '[]',
            rework_task_id TEXT NOT NULL DEFAULT '',
            probed_at TEXT NOT NULL
        )");
        $conn->exec("CREATE INDEX IF NOT EXISTS idx_mf_cit_engine ON mf_citations(engine, probed_at)");

        $conn->exec("CREATE TABLE IF NOT EXISTS mf_distribution_gates (
            id TEXT PRIMARY KEY,
            task_id TEXT NOT NULL,
            tracks_json TEXT NOT NULL,
            payload_json TEXT NOT NULL DEFAULT '{}',
            status TEXT NOT NULL DEFAULT 'pending_human_gate',
            decided_by TEXT NOT NULL DEFAULT '',
            decision_note TEXT NOT NULL DEFAULT '',
            created_at TEXT NOT NULL,
            updated_at TEXT NOT NULL
        )");
        try { $conn->exec("ALTER TABLE mf_distribution_gates ADD COLUMN result_json TEXT NOT NULL DEFAULT '{}'"); } catch (\Throwable $e) {}
        $readyConnId = $cid;
    }

    /**
     * 四轨道 → MFlow 分发渠道映射（C10：闸门批准后真正落库分发动作）。
     *
     * @return list<string>
     */
    function mflow_four_track_channels(string $track): array {
        $map = [
            'owned_site'           => ['blog'],
            'social_cn'            => ['wechat', 'zhihu', 'xiaohongshu'],
            'social_global'        => ['x', 'linkedin'],
            'newsletter_community' => ['newsletter'],
        ];
        return $map[$track] ?? [];
    }

    /** 将一条 MFlow 任务扇出为最多 10 种语言的「重写非直译」任务包（幂等） */
    function mflow_multilang_plan(string $sourceTaskId, string $sourceTitle, array $targetLangs = []): array {
        mflow_multilang_ensure();
        $sourceTaskId = trim($sourceTaskId);
        $sourceTitle = trim($sourceTitle);
        if ($sourceTaskId === '' || $sourceTitle === '') {
            return ['ok' => false, 'error' => '缺少 source_task_id 或 title'];
        }
        $langs = $targetLangs ? array_values(array_intersect($targetLangs, array_keys(MFLOW_TEN_LANGUAGES))) : array_keys(MFLOW_TEN_LANGUAGES);
        $now = gmdate('Y-m-d\TH:i:s\Z');
        $jobs = [];
        foreach ($langs as $lang) {
            $meta = MFLOW_TEN_LANGUAGES[$lang];
            $id = 'ml_' . substr(hash('sha256', $sourceTaskId . ':' . $lang), 0, 12);
            $exists = Database::query("SELECT id FROM mf_multilang_jobs WHERE id = ? LIMIT 1", [$id]);
            if (!$exists) {
                Database::execute(
                    "INSERT INTO mf_multilang_jobs (id, source_task_id, lang, title, rewrite_brief, status, output_article_id, created_at, updated_at)
                     VALUES (?,?,?,?,?,'queued','',?,?)",
                    [$id, $sourceTaskId, $lang, "[{$lang}] {$sourceTitle}", $meta['brief'], $now, $now]
                );
            }
            $jobs[] = ['id' => $id, 'lang' => $lang, 'label' => $meta['label'], 'brief' => $meta['brief'], 'status' => 'queued'];
        }
        return ['ok' => true, 'source_task_id' => $sourceTaskId, 'language_count' => count($jobs), 'jobs' => $jobs];
    }

    /** 记录一条 AI 引用感知探测结果；若未被引用且 auto_enqueue=true，自动生成 MFlow 补位选题 */
    function mflow_citation_record(array $in): array {
        mflow_multilang_ensure();
        $engine = strtolower(trim((string)($in['engine'] ?? 'perplexity')));
        $query  = trim((string)($in['query'] ?? ''));
        if ($query === '') return ['ok' => false, 'error' => '缺少探测查询词 query'];
        $cited = !empty($in['cited']) ? 1 : 0;
        $citedUrl = trim((string)($in['cited_url'] ?? ''));
        $competitors = array_values(array_filter(array_map('strval', (array)($in['competitor_urls'] ?? []))));
        $now = gmdate('Y-m-d\TH:i:s\Z');
        $id = 'cit_' . substr(bin2hex(random_bytes(8)), 0, 12);

        $reworkTaskId = '';
        if ($cited === 0 && (!isset($in['auto_enqueue']) || !empty($in['auto_enqueue']))) {
            $mfLib = __DIR__ . '/MFlowFactory.php';
            if (is_file($mfLib)) {
                require_once $mfLib;
                if (function_exists('mflow_task_upsert')) {
                    $mt = mflow_task_upsert([
                        'title'     => "[AI引用补位·{$engine}] {$query}",
                        'stage'     => 'queued',
                        'priority'  => 'high',
                        'source'    => 'ai_citation_gap',
                        'source_id' => $engine . ':' . substr(hash('sha256', $query), 0, 12),
                        'excerpt'   => 'AI 引用探测未命中品牌内容' . ($competitors ? ('，当前被引用竞品：' . implode(', ', array_slice($competitors, 0, 3))) : ''),
                    ]);
                    if (!empty($mt['ok'])) $reworkTaskId = (string)($mt['task']['id'] ?? ($mt['id'] ?? ''));
                }
            }
        }

        Database::execute(
            "INSERT INTO mf_citations (id, engine, query, cited, cited_url, competitors_json, rework_task_id, probed_at)
             VALUES (?,?,?,?,?,?,?,?)",
            [$id, $engine, $query, $cited, $citedUrl, json_encode($competitors, JSON_UNESCAPED_UNICODE), $reworkTaskId, $now]
        );
        return [
            'ok'             => true,
            'id'             => $id,
            'engine'         => $engine,
            'query'          => $query,
            'cited'          => (bool)$cited,
            'rework_task_id' => $reworkTaskId,
        ];
    }

    /** 汇总 AI 引用探测命中率 */
    function mflow_citation_summary(): array {
        mflow_multilang_ensure();
        $rows = Database::query("SELECT engine, COUNT(*) AS total, SUM(cited) AS hits FROM mf_citations GROUP BY engine");
        $total = 0; $hits = 0; $byEngine = [];
        foreach ($rows as $r) {
            $t = (int)$r['total']; $h = (int)$r['hits'];
            $total += $t; $hits += $h;
            $byEngine[(string)$r['engine']] = ['total' => $t, 'hits' => $h, 'rate_pct' => $t > 0 ? round($h / $t * 100, 1) : 0.0];
        }
        return [
            'total_probes' => $total,
            'cited_hits'   => $hits,
            'citation_rate'=> $total > 0 ? round($hits / $total * 100, 1) : 0.0,
            'by_engine'    => $byEngine,
        ];
    }

    /** 提交四轨道站外分发申请，强制进入人工闸门（pending_human_gate），绝不绕过人工确认直接外发 */
    function mflow_four_track_gate_submit(string $taskId, array $tracks, array $payload = []): array {
        mflow_multilang_ensure();
        $taskId = trim($taskId);
        $validTracks = array_values(array_intersect(array_map('strval', $tracks), array_keys(MFLOW_FOUR_TRACKS)));
        if ($taskId === '' || !$validTracks) {
            return ['ok' => false, 'error' => '缺少 task_id 或有效分发轨道'];
        }
        $id = 'gate_' . substr(bin2hex(random_bytes(8)), 0, 12);
        $now = gmdate('Y-m-d\TH:i:s\Z');
        Database::execute(
            "INSERT INTO mf_distribution_gates (id, task_id, tracks_json, payload_json, status, decided_by, decision_note, created_at, updated_at)
             VALUES (?,?,?,?,'pending_human_gate','','',?,?)",
            [$id, $taskId, json_encode($validTracks, JSON_UNESCAPED_UNICODE), json_encode($payload, JSON_UNESCAPED_UNICODE), $now, $now]
        );
        if (class_exists('EventBus')) {
            EventBus::publish('mflow.distribution.gate_pending', [
                'gate_id' => $id,
                'task_id' => $taskId,
                'tracks'  => $validTracks,
                'title'   => (string)($payload['title'] ?? $taskId),
            ], 'plugin:mflow-geo', 'mf_gate:' . $id);
        }
        return ['ok' => true, 'gate_id' => $id, 'status' => 'pending_human_gate', 'tracks' => $validTracks];
    }

    /** 人工拍板放行或驳回四轨道分发闸门（批准后真正创建分发计划并按需触发自有站点发布） */
    function mflow_four_track_gate_decide(string $gateId, string $decision, string $operator, string $note = ''): array {
        mflow_multilang_ensure();
        if (!in_array($decision, ['approve', 'reject'], true)) {
            return ['ok' => false, 'error' => 'decision 必须为 approve 或 reject'];
        }
        $rows = Database::query("SELECT * FROM mf_distribution_gates WHERE id = ? LIMIT 1", [$gateId]);
        if (!$rows) return ['ok' => false, 'error' => 'gate_not_found'];
        $gate = $rows[0];
        $nextStatus = $decision === 'approve' ? 'approved_for_publish' : 'rejected';
        $op = trim($operator) ?: 'admin';
        $now = gmdate('Y-m-d\TH:i:s\Z');

        $createdDistributions = [];
        $publishedOwnedSite = false;
        $errors = [];

        if ($decision === 'approve') {
            $mfLib = __DIR__ . '/MFlowFactory.php';
            if (is_file($mfLib)) require_once $mfLib;
            $tracks = json_decode((string)($gate['tracks_json'] ?? '[]'), true);
            if (!is_array($tracks)) $tracks = [];
            $payload = json_decode((string)($gate['payload_json'] ?? '{}'), true);
            if (!is_array($payload)) $payload = [];

            $taskId = trim((string)($gate['task_id'] ?? ''));
            $task = ($taskId !== '' && function_exists('mflow_task_get')) ? mflow_task_get($taskId) : null;
            $headline = trim((string)($payload['title'] ?? '')) ?: (is_array($task) ? (string)($task['title'] ?? '') : '');
            $segment = trim((string)($payload['audience_segment'] ?? 'all')) ?: 'all';
            $schedDate = trim((string)($payload['scheduled_date'] ?? ''));
            $distStatus = $schedDate !== '' ? 'scheduled' : 'ready';

            if (function_exists('mflow_distribution_upsert')) {
                $channels = [];
                foreach ($tracks as $tr) {
                    foreach (mflow_four_track_channels((string)$tr) as $ch) {
                        $channels[$ch] = true;
                    }
                }
                foreach (array_keys($channels) as $ch) {
                    $distIn = [
                        'task_id'          => $taskId,
                        'channel'          => $ch,
                        'audience_segment' => $segment,
                        'headline'         => $headline,
                        'scheduled_date'   => $schedDate,
                        'status'           => $distStatus,
                    ];
                    if (!empty($payload['content_type'])) $distIn['content_type'] = (string)$payload['content_type'];
                    if (!empty($payload['object_id'])) $distIn['object_id'] = (string)$payload['object_id'];
                    if (!empty($payload['article_id'])) $distIn['article_id'] = (string)$payload['article_id'];
                    $res = mflow_distribution_upsert($distIn, 'human:' . $op);
                    if (!empty($res['ok']) && !empty($res['distribution']['id'])) {
                        $createdDistributions[] = [
                            'id'      => (string)$res['distribution']['id'],
                            'channel' => $ch,
                            'status'  => (string)($res['distribution']['status'] ?? $distStatus),
                        ];
                    } else {
                        $errors[] = $ch . ':' . (string)($res['error'] ?? 'upsert_failed');
                    }
                }
            }

            // 若批准包含自有站点轨道且任务已关联内容对象，推进任务到 published（由 mflow_object_sync_stage 按类型回写）
            if (in_array('owned_site', $tracks, true) && is_array($task) && function_exists('mflow_task_move')) {
                $hasObj = trim((string)($task['object_id'] ?? '')) !== '' || trim((string)($task['article_id'] ?? '')) !== '';
                if ($hasObj && (string)($task['stage'] ?? '') !== 'published') {
                    $mv = mflow_task_move($taskId, ['stage' => 'published'], 'human:' . $op);
                    $publishedOwnedSite = !empty($mv['ok']);
                }
            }
        }

        $execResult = [
            'distribution_count'    => count($createdDistributions),
            'created_distributions' => $createdDistributions,
            'published_owned_site'  => $publishedOwnedSite,
            'errors'                => $errors,
        ];

        Database::execute(
            "UPDATE mf_distribution_gates SET status=?, decided_by=?, decision_note=?, result_json=?, updated_at=? WHERE id=?",
            [$nextStatus, $op, $note, json_encode($execResult, JSON_UNESCAPED_UNICODE), $now, $gateId]
        );

        if ($decision === 'approve' && class_exists('EventBus')) {
            EventBus::publish('mflow.distribution.gate_approved', [
                'gate_id'            => $gateId,
                'task_id'            => (string)($gate['task_id'] ?? ''),
                'decided_by'         => $op,
                'distribution_count' => count($createdDistributions),
            ], 'plugin:mflow-geo', 'mf_gate_approved:' . $gateId);
        }

        return [
            'ok'                    => true,
            'gate_id'               => $gateId,
            'status'                => $nextStatus,
            'decided_by'            => $op,
            'distribution_count'    => count($createdDistributions),
            'created_distributions' => $createdDistributions,
            'published_owned_site'  => $publishedOwnedSite,
        ];
    }
}
