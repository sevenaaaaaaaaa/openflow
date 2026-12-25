<?php
declare(strict_types=1);
/**
 * EmailPipeRelay —— Litmus ↔ OpenFlow ↔ LinkTo 邮件管道内容与流程流转引擎
 *
 * 定位：让内容（笔记/草稿/ProDeck 文档/选题）与流程（拍板审批/画布续跑/项目评论）可以通过标准邮件管道双向流转：
 *   1. 出站（email_pipe_send）：签发带唯一追踪码 [OF-PIPE:<token>] 的结构化邮件（经 MailChannel SMTP 或透明 outbox），
 *      同步投递到 LinkTo 收件箱，邮件内附带可直接回复的指令（APPROVE / REJECT / COMMENT）。
 *   2. 入站（email_pipe_ingest）：解析来自 LinkTo / Litmus / 邮件 Webhook 的回复或新邮件：
 *      - 命中 [OF-PIPE:<token>] 回复：识别 APPROVE/批准 或 REJECT/驳回 → 直调 DecisionDesk::dd_decide()
 *        触发 ActionExecutor 真实执行 / 画布断点续跑，或回写 ProDeck 项目批注！
 *      - 新入站邮件（按主题标签 [PRODECK:slug] / [MFLOW] / [LITMUS] / [PROJ:id] / [CANVAS]）：
 *        自动分流至对应项目知识库、ProDeck 动态项目、MFlow 选题池或增长画布！
 */

require_once __DIR__ . '/Database.php';

if (!function_exists('email_pipe_ensure')) {

    function email_pipe_ensure(): void {
        static $readyConnId = 0;
        $conn = Database::conn();
        $cid = spl_object_id($conn);
        if ($readyConnId === $cid) return;

        $conn->exec("CREATE TABLE IF NOT EXISTS of_email_pipe_messages (
            id            TEXT PRIMARY KEY,
            pipe_token    TEXT NOT NULL DEFAULT '',
            direction     TEXT NOT NULL DEFAULT 'outbound',
            from_addr     TEXT NOT NULL DEFAULT '',
            to_addr       TEXT NOT NULL DEFAULT '',
            subject       TEXT NOT NULL DEFAULT '',
            body          TEXT NOT NULL DEFAULT '',
            intent        TEXT NOT NULL DEFAULT 'relay',
            project_id    TEXT NOT NULL DEFAULT '',
            target_kind   TEXT NOT NULL DEFAULT '',
            target_id     TEXT NOT NULL DEFAULT '',
            delivery_mode TEXT NOT NULL DEFAULT 'outbox_queued',
            status        TEXT NOT NULL DEFAULT 'sent',
            result_json   TEXT NOT NULL DEFAULT '{}',
            created_at    TEXT NOT NULL DEFAULT '',
            updated_at    TEXT NOT NULL DEFAULT ''
        )");
        $conn->exec("CREATE INDEX IF NOT EXISTS idx_of_ep_token ON of_email_pipe_messages(pipe_token, direction)");
        $conn->exec("CREATE INDEX IF NOT EXISTS idx_of_ep_proj ON of_email_pipe_messages(project_id, created_at)");
        $readyConnId = $cid;
    }

    /** @return array<string,mixed> */
    function email_pipe_hydrate(array $r): array {
        return [
            'id'            => (string)($r['id'] ?? ''),
            'pipe_token'    => (string)($r['pipe_token'] ?? ''),
            'direction'     => (string)($r['direction'] ?? 'outbound'),
            'from_addr'     => (string)($r['from_addr'] ?? ''),
            'to_addr'       => (string)($r['to_addr'] ?? ''),
            'subject'       => (string)($r['subject'] ?? ''),
            'body'          => (string)($r['body'] ?? ''),
            'intent'        => (string)($r['intent'] ?? ''),
            'project_id'    => (string)($r['project_id'] ?? ''),
            'target_kind'   => (string)($r['target_kind'] ?? ''),
            'target_id'     => (string)($r['target_id'] ?? ''),
            'delivery_mode' => (string)($r['delivery_mode'] ?? ''),
            'status'        => (string)($r['status'] ?? ''),
            'result'        => json_decode((string)($r['result_json'] ?? '{}'), true) ?: [],
            'created_at'    => (string)($r['created_at'] ?? ''),
            'updated_at'    => (string)($r['updated_at'] ?? ''),
        ];
    }

    /**
     * 出站邮件管道：把内容或流程节点封装为可回复的 [OF-PIPE:<token>] 邮件并同步镜像到 LinkTo
     *
     * @param array<string,mixed> $in to, subject, body, intent, project_id, target_kind, target_id, from
     * @return array<string,mixed>
     */
    function email_pipe_send(array $in): array {
        email_pipe_ensure();
        $to = strtolower(trim((string)($in['to'] ?? ($in['to_addr'] ?? ''))));
        $rawSubject = trim((string)($in['subject'] ?? 'OpenFlow 邮件管道通知'));
        $body = trim((string)($in['body'] ?? ''));
        if ($rawSubject === '' && $body === '') {
            return ['ok' => false, 'error' => '缺少邮件主题或正文'];
        }

        $token = trim((string)($in['pipe_token'] ?? '')) ?: ('OFPIPE-' . strtoupper(substr(bin2hex(random_bytes(4)), 0, 8)));
        $subject = str_contains($rawSubject, '[OF-PIPE:') ? $rawSubject : ("[OF-PIPE:{$token}] " . $rawSubject);
        $intent = trim((string)($in['intent'] ?? 'relay')) ?: 'relay';
        $projectId = trim((string)($in['project_id'] ?? ''));
        $targetKind = trim((string)($in['target_kind'] ?? ''));
        $targetId = trim((string)($in['target_id'] ?? ''));
        $from = trim((string)($in['from'] ?? 'openflow@pipe.local'));

        $footer = "\n\n---\n[OpenFlow 邮件管道 · 追踪码 {$token}]"
            . ($projectId !== '' ? " · 项目: {$projectId}" : '')
            . "\n直接回复本邮件首行写「APPROVE / 批准」或「REJECT / 驳回」即可驱动流程继续流转。";
        $fullBody = $body . $footer;

        require_once __DIR__ . '/ActionExecutor.php';
        $deliv = ae_deliver_message($to ?: 'linkto@pipe.local', $subject, $fullBody, [
            'pipe_token'  => $token,
            'intent'      => $intent,
            'project_id'  => $projectId,
            'target_kind' => $targetKind,
            'target_id'   => $targetId,
        ]);

        // 同步镜像到 LinkTo 收件箱（若已启用 LinkTo）
        if (function_exists('linkto_enqueue_notice')) {
            try {
                linkto_enqueue_notice([
                    'kind'        => $targetKind !== '' ? $targetKind : 'email_pipe',
                    'title'       => $subject,
                    'summary'     => mb_substr(strip_tags($body), 0, 200),
                    'target_type' => $targetKind,
                    'target_id'   => $targetId,
                ]);
            } catch (\Throwable $e) {}
        }

        $id = 'ep_' . substr(hash('sha256', $token . '|out|' . microtime(true)), 0, 12);
        $now = gmdate('Y-m-d\TH:i:s\Z');
        Database::execute(
            "INSERT INTO of_email_pipe_messages
             (id, pipe_token, direction, from_addr, to_addr, subject, body, intent, project_id, target_kind, target_id, delivery_mode, status, result_json, created_at, updated_at)
             VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)",
            [
                $id, $token, 'outbound', $from, $to, $subject, $fullBody, $intent, $projectId,
                $targetKind, $targetId, (string)($deliv['delivery_mode'] ?? 'outbox_queued'), 'sent',
                json_encode($deliv, JSON_UNESCAPED_UNICODE), $now, $now,
            ]
        );

        return ['ok' => true, 'message' => email_pipe_get($id) ?? [], 'pipe_token' => $token, 'delivery' => $deliv];
    }

    /**
     * 入站邮件管道：解析回复指令（APPROVE/REJECT/批注）或新内容邮件，自动驱动 OpenFlow 流程与多项目存储
     *
     * @param array<string,mixed> $in from, to, subject, body, intent, project_id
     * @return array<string,mixed>
     */
    function email_pipe_ingest(array $in): array {
        email_pipe_ensure();
        $from = strtolower(trim((string)($in['from'] ?? ($in['from_addr'] ?? 'user@linkto.local'))));
        $to = strtolower(trim((string)($in['to'] ?? ($in['to_addr'] ?? 'pipe@openflow.local'))));
        $subject = trim((string)($in['subject'] ?? ''));
        $body = trim((string)($in['body'] ?? ''));
        if ($subject === '' && $body === '') {
            return ['ok' => false, 'error' => '入站邮件缺少主题与正文'];
        }

        $now = gmdate('Y-m-d\TH:i:s\Z');
        $explicitProject = trim((string)($in['project_id'] ?? ''));
        $projectId = $explicitProject;
        if ($projectId === '' && preg_match('/\[PROJ:([a-zA-Z0-9_-]+)\]/i', $subject, $pm)) {
            $projectId = strtolower(trim($pm[1]));
        }

        $token = '';
        if (preg_match('/\[OF-PIPE:([A-Z0-9_-]+)\]/i', $subject . "\n" . $body, $tm)) {
            $token = strtoupper(trim($tm[1]));
        }

        $routed = ['route' => 'knowledge', 'detail' => []];
        $intent = strtolower(trim((string)($in['intent'] ?? '')));
        $targetKind = '';
        $targetId = '';

        // ── A. 回复已有邮件管道线程 [OF-PIPE:<token>] ──
        if ($token !== '') {
            $parentRows = Database::query("SELECT * FROM of_email_pipe_messages WHERE pipe_token = ? AND direction = 'outbound' ORDER BY created_at DESC LIMIT 1", [$token]);
            if ($parentRows) {
                $parent = $parentRows[0];
                $targetKind = (string)$parent['target_kind'];
                $targetId = (string)$parent['target_id'];
                if ($projectId === '') $projectId = (string)$parent['project_id'];
                $firstLine = mb_strtolower(trim(explode("\n", $body)[0] ?? $body));
                $verb = '';
                if (preg_match('/^(approve|ok|yes|批准|同意|通过|放行)\b/u', $firstLine) || str_contains($firstLine, '批准') || str_contains($firstLine, 'approve')) {
                    $verb = 'approve';
                } elseif (preg_match('/^(reject|no|deny|驳回|拒绝|终止)\b/u', $firstLine) || str_contains($firstLine, '驳回') || str_contains($firstLine, 'reject')) {
                    $verb = 'reject';
                }

                $ddKinds = ['ai_decision', 'mflow_gate', 'draft_article', 'payflow_exception', 'inflow_verify', 'partner_invite', 'canvas_gate'];
                if ($verb !== '' && $targetId !== '' && in_array($targetKind, $ddKinds, true)) {
                    require_once __DIR__ . '/DecisionDesk.php';
                    $ddRes = dd_decide($targetKind, $targetId, $verb, 'email_pipe:' . $from, mb_substr($body, 0, 200));
                    $intent = 'approval_reply';
                    $routed = ['route' => 'decision_desk', 'verb' => $verb, 'detail' => $ddRes];
                    Database::execute("UPDATE of_email_pipe_messages SET status = 'replied', updated_at = ? WHERE id = ?", [$now, (string)$parent['id']]);
                } elseif ($targetKind === 'prodeck_project' && $targetId !== '' && is_file(__DIR__ . '/ProDeck.php')) {
                    require_once __DIR__ . '/ProDeck.php';
                    $proj = rh_project($targetId);
                    if ($proj) {
                        $cRes = pd_add_comment((int)$proj['id'], 0, $from, 'editor', $body, 'email_pipe:' . $token);
                        $intent = 'prodeck_comment';
                        $routed = ['route' => 'prodeck_comment', 'detail' => $cRes];
                    }
                }
            }
        }

        // ── B. 新入站内容 / 流程邮件（无匹配回复线程时按主题标签或 intent 分流）──
        if ($routed['route'] === 'knowledge') {
            $cleanTitle = trim((string)preg_replace('/\[(OF-PIPE|PRODECK|MFLOW|TOPIC|LITMUS|KB|PROJ|CANVAS)(:[^\]]+)?\]/i', '', $subject));
            if ($cleanTitle === '') $cleanTitle = mb_substr(strip_tags($body), 0, 60) ?: '邮件管道入站内容';

            if ($intent === 'prodeck_doc' || preg_match('/\[PRODECK:([a-z0-9._-]+)\]/i', $subject, $pdk)) {
                $slug = isset($pdk[1]) ? strtolower(trim($pdk[1])) : strtolower(trim((string)($in['prodeck_slug'] ?? 'email-pipe-deck')));
                $intent = 'prodeck_doc';
                $targetKind = 'prodeck_project';
                $targetId = $slug;
                $routed = ['route' => 'prodeck_doc', 'detail' => email_pipe_write_prodeck($slug, $cleanTitle, $body, $from)];
            } elseif ($intent === 'mflow_topic' || preg_match('/\[(MFLOW|TOPIC)\]/i', $subject)) {
                require_once __DIR__ . '/MFlowFactory.php';
                $intent = 'mflow_topic';
                $res = mflow_intake_topic_signal('email_pipe', [
                    'title'      => $cleanTitle,
                    'excerpt'    => mb_substr(strip_tags($body), 0, 500),
                    'project_id' => $projectId,
                    'priority'   => 'high',
                ]);
                $targetKind = 'mflow_task';
                $targetId = (string)($res['task']['id'] ?? '');
                $routed = ['route' => 'mflow_topic', 'detail' => $res];
            } elseif ($intent === 'canvas' || preg_match('/\[CANVAS\]/i', $subject)) {
                require_once __DIR__ . '/CanvasSystem.php';
                $intent = 'canvas';
                canvas_trigger('email_pipe', ['email' => $from, 'title' => $cleanTitle, 'summary' => $body, 'project_id' => $projectId]);
                $routed = ['route' => 'canvas_triggered', 'detail' => ['trigger' => 'email_pipe']];
            } else {
                // 默认：写入知识库 + 若带 project_id 则同步写入项目独立知识库 docs/*.md（Litmus 下次拉取直接同步）
                $intent = $intent ?: 'litmus_kb';
                $kbId = '';
                if (is_file(__DIR__ . '/KnowledgeSystem.php')) {
                    require_once __DIR__ . '/KnowledgeSystem.php';
                    if (function_exists('knowledge_upsert')) {
                        $kbId = knowledge_upsert([
                            'source'    => 'email_pipe',
                            'source_id' => 'ep_' . substr(hash('sha256', $cleanTitle . '|' . $projectId), 0, 12),
                            'title'     => $cleanTitle,
                            'content'   => $body,
                            'tags'      => array_values(array_filter(['EmailPipe', $projectId !== '' ? ('project:' . $projectId) : ''])),
                        ]);
                    }
                }
                $projDocPath = '';
                if ($projectId !== '' && is_file(__DIR__ . '/ProjectProfiles.php')) {
                    require_once __DIR__ . '/ProjectProfiles.php';
                    $projDocPath = email_pipe_write_project_doc($projectId, $cleanTitle, $body);
                }
                $targetKind = 'knowledge';
                $targetId = $kbId ?: $projDocPath;
                $routed = ['route' => 'project_knowledge', 'detail' => ['kb_id' => $kbId, 'project_id' => $projectId, 'doc_path' => $projDocPath]];
            }
        }

        $id = 'ep_' . substr(hash('sha256', $from . '|' . $subject . '|' . microtime(true)), 0, 12);
        Database::execute(
            "INSERT INTO of_email_pipe_messages
             (id, pipe_token, direction, from_addr, to_addr, subject, body, intent, project_id, target_kind, target_id, delivery_mode, status, result_json, created_at, updated_at)
             VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)",
            [
                $id, $token, 'inbound', $from, $to, $subject, $body, $intent, $projectId,
                $targetKind, $targetId, 'inbound_processed', 'processed',
                json_encode($routed, JSON_UNESCAPED_UNICODE), $now, $now,
            ]
        );

        if (class_exists('EventBus')) {
            EventBus::publish('email_pipe.processed', [
                'id'         => $id,
                'pipe_token' => $token,
                'intent'     => $intent,
                'route'      => (string)($routed['route'] ?? ''),
                'project_id' => $projectId,
            ], 'core:email-pipe');
        }

        return ['ok' => true, 'message' => email_pipe_get($id) ?? [], 'routed' => $routed];
    }

    /** 将 Markdown 内容安全写入某项目档案的独立文档库 DATA_DIR/profiles/{project_id}/docs/ */
    function email_pipe_write_project_doc(string $projectId, string $title, string $content, string $docSlug = ''): string {
        require_once __DIR__ . '/ProjectProfiles.php';
        $safeProj = project_profile_safe_id($projectId);
        if ($safeProj === '') return '';
        $dir = project_profile_docs_dir($safeProj);
        if (!is_dir($dir)) @mkdir($dir, 0755, true);
        $slug = $docSlug !== '' ? preg_replace('/[^a-z0-9_-]+/', '-', strtolower($docSlug)) : ('note-' . substr(hash('sha256', $title), 0, 8));
        $slug = trim((string)$slug, '-_') ?: ('note-' . substr(bin2hex(random_bytes(3)), 0, 6));
        $file = $dir . '/' . $slug . '.md';
        $md = "# {$title}\n\n" . trim($content) . "\n";
        @file_put_contents($file, $md, LOCK_EX);
        return $slug . '.md';
    }

    /** 将内容写入/追加到 ProDeck dynamic 项目（不存在则自动新建 dynamic 项目，自动生成不可变版本） */
    function email_pipe_write_prodeck(string $slug, string $title, string $content, string $author = 'Litmus'): array {
        require_once __DIR__ . '/ProDeck.php';
        $slug = strtolower(trim((string)preg_replace('/[^a-z0-9._-]+/', '-', $slug), '-'));
        if (strlen($slug) < 2) $slug = 'pd-' . substr(hash('sha256', $title), 0, 8);
        $proj = rh_project($slug);
        if (!$proj) {
            $cr = rh_create_project($slug, $title, mb_substr(strip_tags($content), 0, 180), 'members', $author, 'dynamic', 'litmus,synced', 'default');
            if (empty($cr['ok'])) return $cr;
            $proj = $cr['project'];
        }
        $kind = (string)($proj['kind'] ?? 'static');
        if ($kind === 'dynamic') {
            $state = rh_get_state($slug) ?: rh_default_dynamic_state((string)$proj['name']);
            $blocks = is_array($state['blocks'] ?? null) ? $state['blocks'] : [];
            $blkId = 'lm_' . substr(hash('sha256', $title), 0, 8);
            $newBlock = ['id' => $blkId, 'type' => 'text', 'title' => $title, 'md' => $content];
            $replaced = false;
            foreach ($blocks as $i => $b) {
                if (is_array($b) && (string)($b['id'] ?? '') === $blkId) { $blocks[$i] = $newBlock; $replaced = true; break; }
            }
            if (!$replaced) $blocks[] = $newBlock;
            $state['blocks'] = $blocks;
            $saved = rh_save_state($slug, $state, '同步文档：' . $title, $author);
            return array_merge($saved, ['slug' => $slug, 'project_id' => (int)$proj['id'], 'block_id' => $blkId]);
        }
        // 非 dynamic 项目（static/archive）以批注形式挂载
        $cm = pd_add_comment((int)$proj['id'], 0, $author, 'editor', "【{$title}】\n" . $content, 'litmus_sync');
        return array_merge($cm, ['slug' => $slug, 'project_id' => (int)$proj['id'], 'mode' => 'comment']);
    }

    /** @return array<string,mixed>|null */
    function email_pipe_get(string $id): ?array {
        email_pipe_ensure();
        $rows = Database::query("SELECT * FROM of_email_pipe_messages WHERE id = ? LIMIT 1", [$id]);
        return $rows ? email_pipe_hydrate($rows[0]) : null;
    }

    /** @return list<array<string,mixed>> */
    function email_pipe_list(string $direction = '', int $limit = 50): array {
        email_pipe_ensure();
        $where = $direction !== '' ? ' WHERE direction = ?' : '';
        $params = $direction !== '' ? [$direction] : [];
        $rows = Database::query("SELECT * FROM of_email_pipe_messages{$where} ORDER BY created_at DESC LIMIT " . max(1, min(200, $limit)), $params);
        return array_map('email_pipe_hydrate', $rows);
    }
}
