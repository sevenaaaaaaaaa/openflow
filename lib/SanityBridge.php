<?php
declare(strict_types=1);
/**
 * SanityBridge —— Sanity CMS 原生内容队列与草稿发布桥（按项目档案严格隔离凭据）
 *
 * 面向 Lovart Global / Moodio 等基于 Sanity CMS 的独立项目档案：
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
            curl_close($ch);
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
            . "{_id,_type,_updatedAt,publishedAt,language,lang,title,\"slug\":slug.current}";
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
                'published_at' => (string)($row['publishedAt'] ?? ''),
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
     *
     * @param array<string,mixed> $cfg
     * @return array<string,mixed>
     */
    function sanity_publish_draft(array $cfg, string $draftOrBaseId, ?callable $httpClient = null): array {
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

        // 2. 去掉系统修订字段并换为正式 _id，原子事务 createOrReplace 正式文档 + delete 草稿
        $liveDoc = $draftDoc;
        $liveDoc['_id'] = $baseId;
        unset($liveDoc['_rev'], $liveDoc['_createdAt'], $liveDoc['_updatedAt']);
        if (empty($liveDoc['publishedAt'])) {
            $liveDoc['publishedAt'] = gmdate('Y-m-d\TH:i:s\Z');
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
            'transaction_id' => (string)($mut['data']['transactionId'] ?? ''),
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
