<?php
declare(strict_types=1);
/**
 * SanityBridge —— Sanity CMS 原生内容队列与草稿发布桥（按项目档案严格隔离凭据）
 *
 * 面向基于 Sanity CMS 的独立项目档案：
 *   1. sanity_query()                   执行 GROQ 查询（支持 previewDrafts / published 视角）
 *   2. sanity_list_documents()          拉取项目下 blog / news / compositePage 的草稿与已发布列表
 *   3. sanity_create_or_replace_draft() 写入或更新 `drafts.{id}` 草稿（严守人工发布闸门）
 *   4. sanity_publish_draft()           人工审批一键发布（原子事务：createOrReplace 正式文档 + delete 草稿）
 *   5. sanity_unpublish()               一键将已发布文档撤回为 `drafts.{id}`
 *   6. sanity_verify_connection()       1 键校验 Sanity projectId / dataset / token 连通性
 *
 * 所有网络调用支持注入 `$httpClient` 回调便于纯离线单测。
 */

if (!function_exists('sanity_api_base')) {

    /** @param array<string,mixed> $cfg */
    function sanity_api_base(array $cfg): string {
        $projectId = preg_replace('/[^a-z0-9-]/i', '', trim((string)($cfg['project_id'] ?? '')));
        $apiVer = trim((string)($cfg['api_version'] ?? '2025-01-01')) ?: '2025-01-01';
        if (!str_starts_with($apiVer, 'v')) $apiVer = 'v' . $apiVer;
        return "https://{$projectId}.api.sanity.io/{$apiVer}";
    }

    /**
     * 底层 Sanity HTTP 请求（支持注入 $httpClient 便于离线单测）
     *
     * @param array<string,mixed> $cfg
     * @param array<string,mixed>|null $jsonBody
     * @param callable|null $httpClient  fn(string $method, string $url, array $headers, ?string $body): array{status:int,body:string,error?:string}
     * @return array{ok:bool,status:int,data?:array<string,mixed>,error?:string}
     */
    function sanity_http(array $cfg, string $method, string $path, ?array $jsonBody = null, ?callable $httpClient = null): array {
        $projectId = trim((string)($cfg['project_id'] ?? ''));
        $token = trim((string)($cfg['token'] ?? ''));
        if ($projectId === '') return ['ok' => false, 'status' => 400, 'error' => 'Sanity project_id 未配置'];

        // 防串库硬护栏：拒绝命中 forbidden_project_ids 的跨项目读写操作
        $forbidden = is_array($cfg['forbidden_project_ids'] ?? null)
            ? array_map(static fn($x): string => strtolower(trim((string)$x)), $cfg['forbidden_project_ids'])
            : [];
        if ($forbidden && in_array(strtolower($projectId), $forbidden, true)) {
            return ['ok' => false, 'status' => 403, 'error' => 'target_guard_forbidden_project:' . $projectId];
        }

        $url = sanity_api_base($cfg) . $path;
        $headers = ['Accept: application/json'];
        if ($token !== '') $headers[] = 'Authorization: Bearer ' . $token;
        $rawBody = null;
        if ($jsonBody !== null) {
            $headers[] = 'Content-Type: application/json';
            $rawBody = json_encode($jsonBody, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}';
        }

        if ($httpClient !== null) {
            $resp = $httpClient(strtoupper($method), $url, $headers, $rawBody);
            $code = (int)($resp['status'] ?? 0);
            $raw = (string)($resp['body'] ?? '');
            $err = (string)($resp['error'] ?? '');
        } else {
            $ch = curl_init($url);
            $opts = [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT        => 20,
                CURLOPT_HTTPHEADER     => $headers,
                CURLOPT_CUSTOMREQUEST  => strtoupper($method),
            ];
            if ($rawBody !== null) $opts[CURLOPT_POSTFIELDS] = $rawBody;
            curl_setopt_array($ch, $opts);
            $res = curl_exec($ch);
            $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $err = curl_error($ch);
            unset($ch);
            $raw = is_string($res) ? $res : '';
        }

        if ($raw === '' && $err !== '') {
            return ['ok' => false, 'status' => $code, 'error' => 'Sanity 请求失败: ' . $err];
        }
        $decoded = json_decode($raw, true);
        if ($code < 200 || $code >= 300) {
            $msg = is_array($decoded) ? (string)($decoded['error']['description'] ?? $decoded['message'] ?? $raw) : $raw;
            return ['ok' => false, 'status' => $code, 'error' => mb_substr($msg, 0, 240)];
        }
        return ['ok' => true, 'status' => $code, 'data' => is_array($decoded) ? $decoded : []];
    }

    /**
     * 执行 GROQ 查询
     *
     * @param array<string,mixed> $cfg
     * @param array<string,mixed> $params
     * @return array<string,mixed>
     */
    function sanity_query(array $cfg, string $groq, array $params = [], string $perspective = 'raw', ?callable $httpClient = null): array {
        $dataset = preg_replace('/[^a-z0-9_-]/i', '', trim((string)($cfg['dataset'] ?? 'production'))) ?: 'production';
        $qs = ['query' => $groq];
        if ($perspective !== '' && $perspective !== 'raw') {
            $qs['perspective'] = $perspective;
        }
        foreach ($params as $k => $v) {
            $qs['$' . ltrim((string)$k, '$')] = json_encode($v, JSON_UNESCAPED_UNICODE);
        }
        $res = sanity_http($cfg, 'GET', "/data/query/{$dataset}?" . http_build_query($qs), null, $httpClient);
        if (empty($res['ok'])) return $res;
        return ['ok' => true, 'status' => $res['status'], 'result' => $res['data']['result'] ?? null];
    }

    /**
     * 拉取当前项目 Sanity 文档清单（同时识别草稿 `drafts.*` 与正式已发布文档）
     *
     * @param array<string,mixed> $cfg
     * @param array<string,mixed> $opts  doc_type(string), drafts_only(bool), limit(int=50)
     * @return array<string,mixed>
     */
    function sanity_list_documents(array $cfg, array $opts = [], ?callable $httpClient = null): array {
        $types = is_array($cfg['doc_types'] ?? null) && $cfg['doc_types']
            ? array_values(array_map('strval', $cfg['doc_types']))
            : ['blog', 'news', 'compositePage'];
        $onlyType = trim((string)($opts['doc_type'] ?? ''));
        if ($onlyType !== '') $types = [$onlyType];

        $typeClause = '_type in ' . json_encode($types);
        $draftClause = !empty($opts['drafts_only']) ? ' && _id in path("drafts.**")' : '';
        $limit = max(1, min(200, (int)($opts['limit'] ?? 50)));

        $groq = "*[{$typeClause}{$draftClause}] | order(_updatedAt desc)[0...{$limit}]"
            . "{_id,_type,_updatedAt,publishedAt,releaseDate,language,lang,\"title\":coalesce(title,localized.en.title,localized.ja.title,localized.ko.title),\"slug\":slug.current}";
        $res = sanity_query($cfg, $groq, [], 'raw', $httpClient);
        if (empty($res['ok'])) return $res;

        $docs = [];
        foreach ((array)($res['result'] ?? []) as $row) {
            if (!is_array($row)) continue;
            $id = (string)($row['_id'] ?? '');
            $isDraft = str_starts_with($id, 'drafts.');
            $docs[] = [
                'id'           => $id,
                'base_id'      => $isDraft ? substr($id, 7) : $id,
                'type'         => (string)($row['_type'] ?? ''),
                'title'        => (string)($row['title'] ?? $id),
                'slug'         => (string)($row['slug'] ?? ''),
                'lang'         => (string)($row['language'] ?? $row['lang'] ?? ''),
                'is_draft'     => $isDraft,
                'updated_at'   => (string)($row['_updatedAt'] ?? ''),
                'published_at' => (string)($row['releaseDate'] ?? $row['publishedAt'] ?? ''),
            ];
        }
        return ['ok' => true, 'count' => count($docs), 'documents' => $docs];
    }

    /**
     * 写入或更新 Sanity 草稿文档（强制 `drafts.` 前缀，严守人工发布闸门）
     *
     * @param array<string,mixed> $cfg
     * @param array<string,mixed> $doc
     * @return array<string,mixed>
     */
    function sanity_create_or_replace_draft(array $cfg, array $doc, ?callable $httpClient = null): array {
        if (trim((string)($cfg['token'] ?? '')) === '') {
            return ['ok' => false, 'status' => 401, 'error' => 'Sanity 写入需要配置带写权限的 API Token'];
        }
        $dataset = preg_replace('/[^a-z0-9_-]/i', '', trim((string)($cfg['dataset'] ?? 'production'))) ?: 'production';
        $rawId = trim((string)($doc['_id'] ?? $doc['id'] ?? ''));
        if ($rawId === '') {
            $rawId = 'of-' . substr(bin2hex(random_bytes(8)), 0, 14);
        }
        $baseId = str_starts_with($rawId, 'drafts.') ? substr($rawId, 7) : $rawId;
        $draftId = 'drafts.' . preg_replace('/[^a-zA-Z0-9._-]/', '-', $baseId);

        $payload = $doc;
        unset($payload['id']);
        $payload['_id'] = $draftId;
        if (empty($payload['_type'])) {
            $types = is_array($cfg['doc_types'] ?? null) && $cfg['doc_types'] ? $cfg['doc_types'] : ['blog'];
            $payload['_type'] = (string)$types[0];
        }
        if (isset($payload['slug']) && is_string($payload['slug'])) {
            $payload['slug'] = ['_type' => 'slug', 'current' => trim($payload['slug'], '/')];
        }

        $res = sanity_http($cfg, 'POST', "/data/mutate/{$dataset}", [
            'mutations' => [['createOrReplace' => $payload]],
        ], $httpClient);
        if (empty($res['ok'])) return $res;

        return [
            'ok'             => true,
            'draft_id'       => $draftId,
            'base_id'        => $baseId,
            'transaction_id' => (string)($res['data']['transactionId'] ?? ''),
        ];
    }

    /**
     * 人工审批发布：将 `drafts.{id}` 原子发布为正式文档 `{id}` 并删除草稿
     * 自动双写 `releaseDate` + `publishedAt`，支持开启 MFlow 发布内容门禁（`enforce_gate => true`）。
     *
     * @param array<string,mixed> $cfg
     * @param array<string,mixed> $opts  enforce_gate(bool), skip_gate(bool), expected_project_id(string)
     * @return array<string,mixed>
     */
    function sanity_publish_draft(array $cfg, string $draftOrBaseId, ?callable $httpClient = null, array $opts = []): array {
        if (!empty($opts['expected_project_id'])) {
            $tg = sanity_publish_target_guard($cfg, (string)$opts['expected_project_id']);
            if (empty($tg['ok'])) return $tg;
        }
        if (trim((string)($cfg['token'] ?? '')) === '') {
            return ['ok' => false, 'status' => 401, 'error' => 'Sanity 发布需要配置写权限 API Token'];
        }
        $dataset = preg_replace('/[^a-z0-9_-]/i', '', trim((string)($cfg['dataset'] ?? 'production'))) ?: 'production';
        $baseId = str_starts_with($draftOrBaseId, 'drafts.') ? substr($draftOrBaseId, 7) : trim($draftOrBaseId);
        if ($baseId === '') return ['ok' => false, 'status' => 400, 'error' => '缺少草稿文档 ID'];
        $draftId = 'drafts.' . $baseId;

        // 1. 读取完整草稿文档
        $q = sanity_query($cfg, '*[_id == $id][0]', ['id' => $draftId], 'raw', $httpClient);
        if (empty($q['ok'])) return $q;
        $draftDoc = $q['result'] ?? null;
        if (!is_array($draftDoc)) {
            return ['ok' => false, 'status' => 404, 'error' => 'Sanity 草稿不存在: ' . $draftId];
        }

        // 2. 去掉系统修订字段并换为正式 _id，强制双写 publishedAt + releaseDate
        $liveDoc = $draftDoc;
        $liveDoc['_id'] = $baseId;
        unset($liveDoc['_rev'], $liveDoc['_createdAt'], $liveDoc['_updatedAt']);
        $nowIso = gmdate('Y-m-d\TH:i:s\Z');
        if (empty($liveDoc['publishedAt']) && !empty($liveDoc['releaseDate'])) {
            $liveDoc['publishedAt'] = (string)$liveDoc['releaseDate'];
        } elseif (empty($liveDoc['publishedAt'])) {
            $liveDoc['publishedAt'] = $nowIso;
        }
        if (empty($liveDoc['releaseDate'])) {
            $liveDoc['releaseDate'] = (string)$liveDoc['publishedAt'];
        }

        // 3. 可选发布内容门禁（MFlow publish_content_gate 吸收版）
        $gate = null;
        if (!empty($opts['enforce_gate']) && empty($opts['skip_gate'])) {
            $gate = sanity_gate_document($liveDoc, $opts);
            if (empty($gate['ok'])) {
                return [
                    'ok'     => false,
                    'status' => 422,
                    'error'  => '发布内容门禁拦截：' . implode('; ', (array)$gate['blocks']),
                    'gate'   => $gate,
                ];
            }
        }

        $mut = sanity_http($cfg, 'POST', "/data/mutate/{$dataset}", [
            'mutations' => [
                ['createOrReplace' => $liveDoc],
                ['delete' => ['id' => $draftId]],
            ],
        ], $httpClient);
        if (empty($mut['ok'])) return $mut;

        return [
            'ok'             => true,
            'published_id'   => $baseId,
            'deleted_draft'  => $draftId,
            'published_at'   => (string)$liveDoc['publishedAt'],
            'release_date'   => (string)$liveDoc['releaseDate'],
            'gate'           => $gate,
            'transaction_id' => (string)($mut['data']['transactionId'] ?? ''),
        ];
    }

    /**
     * Publish Target Guard —— 防止把一个项目的内容误写入另一个 Sanity Project ID
     *
     * @param array<string,mixed> $cfg
     * @return array{ok:bool,status:int,error?:string}
     */
    function sanity_publish_target_guard(array $cfg, string $expectedProjectId): array {
        $actual = trim((string)($cfg['project_id'] ?? ''));
        $expect = trim($expectedProjectId);
        if ($expect === '' || $actual === '') {
            return ['ok' => false, 'status' => 400, 'error' => 'TARGET_GUARD: Sanity project_id 缺失'];
        }
        if ($actual !== $expect) {
            return ['ok' => false, 'status' => 403, 'error' => "TARGET_GUARD: 目标项目不匹配（actual={$actual}, expected={$expect}）"];
        }
        return ['ok' => true, 'status' => 200];
    }

    /**
     * 抽取 Portable Text / blocks[] 文本用于门禁字数与 Anti-Slop 检测
     *
     * @param mixed $node
     */
    function sanity_gate_extract_text(mixed $node): string {
        if (is_string($node)) return $node;
        if (!is_array($node)) return '';
        $parts = [];
        foreach ($node as $k => $v) {
            if (is_string($k) && in_array($k, ['_id', '_type', '_key', '_ref', 'assetId', 'href', 'slug', 'releaseDate', 'publishedAt', 'storyline'], true)) {
                continue;
            }
            $s = sanity_gate_extract_text($v);
            if ($s !== '') $parts[] = $s;
        }
        return implode("\n", $parts);
    }

    /**
     * 计算多语词当量（对齐 MFlow publish_content_gate._weq）
     */
    function sanity_gate_word_equiv(string $text): int {
        $latin = preg_match_all("/[A-Za-z0-9']+/", $text);
        $cyr   = preg_match_all('/[А-Яа-яЁё]+/u', $text);
        $cjk   = preg_match_all('/[\x{4e00}-\x{9fff}\x{3040}-\x{30ff}\x{ac00}-\x{d7af}]/u', $text);
        return (int)$latin + (int)$cyr + (int)floor(((int)$cjk) / 1.7);
    }

    /**
     * MFlow 发布内容门禁（L1 · 原生 PHP 实现，承继 MFlow 2026-12-09 publish_content_gate.py）
     *
     * 检查项：thin / skeleton / TDK / A6(title!=h1) / slug / 占位与泄漏 / Anti-Slop /
     * 语种脚本对齐 / Portable Text 或原生 blocks[] 结构 / 双日期与封面 alt。
     *
     * @param array<string,mixed> $doc
     * @param array<string,mixed> $opts  min_words(int), require_cover_alt(bool), forbid_body_json(bool)
     * @return array{ok:bool,kind:string,blocks:list<string>,warnings:list<string>,metrics:array<string,mixed>}
     */
    function sanity_gate_document(array $doc, array $opts = []): array {
        $blocks = [];
        $warnings = [];

        $docType = strtolower(trim((string)($doc['_type'] ?? '')));
        $pageType = strtolower(trim((string)($doc['pageType'] ?? '')));
        $kind = ($pageType === 'feature' || in_array($docType, ['landingpage', 'compositepage', 'feature'], true) || isset($doc['blocks']))
            ? 'feature'
            : 'blog';

        $lang = trim((string)($doc['language'] ?? $doc['lang'] ?? 'en')) ?: 'en';
        $title = trim((string)($doc['title'] ?? ''));
        $h1 = trim((string)($doc['h1'] ?? ''));
        $seo = is_array($doc['seo'] ?? null) ? $doc['seo'] : [];
        $seoTitle = trim((string)($seo['title'] ?? ''));
        $seoDesc = trim((string)($seo['description'] ?? ''));
        $rawSlug = $doc['slug'] ?? '';
        $slug = is_array($rawSlug) ? trim((string)($rawSlug['current'] ?? '')) : trim((string)$rawSlug);

        // 1. Slug
        if ($slug !== '' && !preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $slug)) {
            $blocks[] = "SEO_SLUG: slug 必须为 kebab-case ({$slug})";
        }

        // 2. TDK + A6
        $isCjk = in_array($lang, ['zh', 'zh-TW', 'ja', 'ko'], true);
        $titleCap = $isCjk ? 30 : 60;
        if ($title === '') {
            $blocks[] = 'TDK_TITLE: title 缺失';
        } elseif (mb_strlen($title) > $titleCap) {
            $blocks[] = 'TDK_TITLE: title 超上限 (' . mb_strlen($title) . ">{$titleCap})";
        }
        if ($seoTitle === '') {
            $blocks[] = 'TDK_SEO_TITLE: seo.title 缺失';
        } elseif (mb_strlen($seoTitle) > $titleCap) {
            $blocks[] = 'TDK_SEO_TITLE: seo.title 超上限 (' . mb_strlen($seoTitle) . ">{$titleCap})";
        }
        if ($seoDesc === '') {
            $blocks[] = 'TDK_SEO_DESC: seo.description 缺失';
        } elseif (mb_strlen($seoDesc) < 70) {
            $blocks[] = 'TDK_SEO_DESC: seo.description 过短 (' . mb_strlen($seoDesc) . '<70)';
        } elseif (mb_strlen($seoDesc) > 160) {
            $blocks[] = 'TDK_SEO_DESC: seo.description 超上限 (' . mb_strlen($seoDesc) . '>160)';
        }
        if ($kind === 'blog' && $h1 !== '' && $title !== '' && mb_strtolower($h1) === mb_strtolower($title)) {
            $blocks[] = 'A6_TITLE_H1: Blog title 与 h1 完全相同（必须差异化）';
        }

        // 3. 语种脚本对齐
        if (in_array($lang, ['zh', 'zh-TW'], true) && $title !== '' && !preg_match('/[\x{4e00}-\x{9fff}]/u', $title)) {
            $blocks[] = 'LANG_TITLE: 中文标题未含汉字';
        }
        if ($lang === 'ja' && $title !== '' && !preg_match('/[\x{3040}-\x{30ff}\x{4e00}-\x{9fff}]/u', $title)) {
            $blocks[] = 'LANG_TITLE: 日语标题未含日文字符';
        }
        if ($lang === 'ko' && $title !== '' && !preg_match('/[\x{ac00}-\x{d7af}]/u', $title)) {
            $blocks[] = 'LANG_TITLE: 韩语标题未含谚文';
        }
        if ($lang === 'ru' && $title !== '' && !preg_match('/[А-Яа-яЁё]/u', $title)) {
            $blocks[] = 'LANG_TITLE: 俄语标题未含西里尔字母';
        }

        // 4. 结构与正文抽取
        $bodyText = '';
        $h2Count = 0;
        if ($kind === 'feature') {
            if (!empty($opts['forbid_body_json']) && array_key_exists('bodyJson', $doc)) {
                $blocks[] = 'SCHEMA_LEGACY: 禁止使用旧版 bodyJson 字符串，请改用原生 blocks[]';
            }
            if (isset($doc['blocks'])) {
                if (!is_array($doc['blocks']) || !$doc['blocks']) {
                    $blocks[] = 'BLOCKS_EMPTY: blocks[] 必须为非空数组';
                } else {
                    foreach ($doc['blocks'] as $idx => $blk) {
                        if (!is_array($blk) || trim((string)($blk['_type'] ?? '')) === '') {
                            $blocks[] = "BLOCKS_TYPE: blocks[{$idx}] 缺少 _type";
                        }
                    }
                    $bodyText = sanity_gate_extract_text($doc['blocks']);
                }
            } elseif (isset($doc['bodyJson']) && is_string($doc['bodyJson'])) {
                $decoded = json_decode($doc['bodyJson'], true);
                if (!is_array($decoded) || !$decoded) {
                    $blocks[] = 'BODYJSON_INVALID: bodyJson 非合法非空 JSON 数组';
                } else {
                    $bodyText = sanity_gate_extract_text($decoded);
                }
            } else {
                $blocks[] = 'FEATURE_EMPTY: 落地页缺少 blocks[] 或 bodyJson 内容';
            }
        } else {
            $body = $doc['body'] ?? null;
            if (is_string($body)) {
                $blocks[] = 'PT_BODY: Blog body 不能为裸 Markdown 字符串，必须是 Portable Text 数组';
                $bodyText = $body;
            } elseif (is_array($body) && $body) {
                $first = $body[0] ?? null;
                if (!is_array($first) || trim((string)($first['_type'] ?? '')) === '') {
                    $blocks[] = 'PT_BODY: Blog body[0] 缺少 _type';
                }
                foreach ($body as $b) {
                    if (is_array($b) && ($b['style'] ?? '') === 'h2') $h2Count++;
                }
                $bodyText = sanity_gate_extract_text($body);
            } else {
                $blocks[] = 'PT_BODY: Blog 缺少正文 body';
            }
        }

        // 5. Thin & Skeleton
        $weq = sanity_gate_word_equiv($bodyText);
        if ($kind === 'blog') {
            $thinMap = ['en' => 950, 'es' => 950, 'fr' => 950, 'de' => 950, 'pt' => 950, 'it' => 950, 'ru' => 900, 'ja' => 950, 'ko' => 900, 'zh' => 700, 'zh-TW' => 700];
            $thr = isset($opts['min_words']) ? max(0, (int)$opts['min_words']) : ($thinMap[$lang] ?? 950);
            if ($weq < $thr) {
                $blocks[] = "THIN_BLOG: 词当量不足 (weq={$weq}<{$thr})";
            }
            if ($h2Count >= 12 && $weq < 2000) {
                $blocks[] = "SKELETON: 疑似空壳大纲 (h2={$h2Count}, weq={$weq}<2000)";
            }
        } elseif ($weq < 120) {
            $warnings[] = "THIN_FEATURE: 落地页总文案偏少 (weq={$weq})";
        }

        // 6. 占位符 / 泄漏 / Anti-Slop
        $fullText = implode("\n", [$title, $h1, $seoTitle, $seoDesc, $bodyText]);
        if (preg_match('/\[TODO\]|\bTODO\b|\bTBD\b|lorem ipsum|\{\{|IMAGE PLACEHOLDER|\[REAL SCREENSHOT REQUIRED\]|section_[a-z]{2}\b/i', $fullText)) {
            $blocks[] = 'PLACEHOLDER: 检测到占位符或草稿标记';
        }
        if (str_contains($fullText, '📋')) {
            $blocks[] = 'LEAK_MARKER: 检测到 📋 符号残留';
        }
        if ($lang !== 'en' && str_contains($fullText, 'Originally published in')) {
            $blocks[] = 'LEAK_LANG: 非英文文档残留英文版本行';
        }
        if ($lang !== 'zh' && str_contains($fullText, '本文最初发布于')) {
            $blocks[] = 'LEAK_LANG: 非中文文档残留中文版本行';
        }
        if (preg_match('/\b(unlock(?:ing|ed)?|revolutioniz\w*|game[- ]changer|seamless(?:ly)?|delve[ds]?|unprecedented|cutting[- ]edge|leverage[ds]?|empower\w*|tapestry|beacon|in today\'?s fast[- ]paced|the future of|pave the way)\b/i', $fullText, $m)) {
            $blocks[] = 'ANTI_SLOP_EN: 命中禁用词 ' . $m[0];
        }
        if (preg_match('/(赋能|闭环|抓手|生态位|底层逻辑|破局|颠覆性)/u', $fullText, $mZh)) {
            $blocks[] = 'ANTI_SLOP_ZH: 命中禁用词 ' . $mZh[0];
        }
        foreach ([
            'The structured approach described here replaces guesswork with a repeatable process',
            'Teams that follow this approach report',
            'Scaling production workflows successfully requires',
            'production-grade workflow pipeline',
        ] as $tpl) {
            if (stripos($fullText, $tpl) !== false) {
                $blocks[] = 'TPL_DRIFT: 命中脚本扩写模板句';
                break;
            }
        }

        // 7. 封面与双日期提示
        if (empty($doc['releaseDate']) || empty($doc['publishedAt'])) {
            $warnings[] = 'DATE_DUAL: 建议同时设置 releaseDate 与 publishedAt（发布时会自动补齐）';
        }
        $cover = $doc['coverImage'] ?? $doc['cover'] ?? null;
        if (!empty($opts['require_cover_alt']) && (!is_array($cover) || trim((string)($cover['alt'] ?? '')) === '')) {
            $blocks[] = 'MEDIA_ALT: 缺少 coverImage 或 alt 为空';
        }

        return [
            'ok'       => empty($blocks),
            'kind'     => $kind,
            'blocks'   => $blocks,
            'warnings' => $warnings,
            'metrics'  => ['lang' => $lang, 'slug' => $slug, 'weq' => $weq, 'h2' => $h2Count],
        ];
    }

    /**
     * 将已发布 Sanity 文档撤回为草稿（原子事务：createOrReplace drafts.{id} + delete {id}）
     *
     * @param array<string,mixed> $cfg
     * @return array<string,mixed>
     */
    function sanity_unpublish(array $cfg, string $docId, ?callable $httpClient = null): array {
        if (trim((string)($cfg['token'] ?? '')) === '') {
            return ['ok' => false, 'status' => 401, 'error' => 'Sanity 撤回需要配置写权限 API Token'];
        }
        $dataset = preg_replace('/[^a-z0-9_-]/i', '', trim((string)($cfg['dataset'] ?? 'production'))) ?: 'production';
        $baseId = str_starts_with($docId, 'drafts.') ? substr($docId, 7) : trim($docId);
        if ($baseId === '') return ['ok' => false, 'status' => 400, 'error' => '缺少文档 ID'];

        $q = sanity_query($cfg, '*[_id == $id][0]', ['id' => $baseId], 'raw', $httpClient);
        if (empty($q['ok'])) return $q;
        $liveDoc = $q['result'] ?? null;
        if (!is_array($liveDoc)) return ['ok' => false, 'status' => 404, 'error' => 'Sanity 已发布文档不存在: ' . $baseId];

        $draftDoc = $liveDoc;
        $draftDoc['_id'] = 'drafts.' . $baseId;
        unset($draftDoc['_rev'], $draftDoc['_createdAt'], $draftDoc['_updatedAt']);

        $mut = sanity_http($cfg, 'POST', "/data/mutate/{$dataset}", [
            'mutations' => [
                ['createOrReplace' => $draftDoc],
                ['delete' => ['id' => $baseId]],
            ],
        ], $httpClient);
        if (empty($mut['ok'])) return $mut;

        return ['ok' => true, 'draft_id' => 'drafts.' . $baseId, 'transaction_id' => (string)($mut['data']['transactionId'] ?? '')];
    }

    /**
     * 1 键连通性测试（统计当前 dataset 文档数与草稿数）
     *
     * @param array<string,mixed> $cfg
     * @return array<string,mixed>
     */
    function sanity_verify_connection(array $cfg, ?callable $httpClient = null): array {
        $types = is_array($cfg['doc_types'] ?? null) && $cfg['doc_types'] ? $cfg['doc_types'] : ['blog', 'news', 'compositePage'];
        $tJson = json_encode(array_values($types));
        $groq = '{"total":count(*[_type in ' . $tJson . ']),"drafts":count(*[_type in ' . $tJson . ' && _id in path("drafts.**")])}';
        $res = sanity_query($cfg, $groq, [], 'raw', $httpClient);
        if (empty($res['ok'])) return $res;
        return ['ok' => true, 'counts' => is_array($res['result'] ?? null) ? $res['result'] : []];
    }
}
