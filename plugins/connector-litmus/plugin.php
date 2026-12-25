<?php
declare(strict_types=1);
/**
 * 鹿蕊 Litmus 连接器（Platform v3 · runtime: client）
 *
 * 唯一聚焦场景：支持本地 Litmus 快速关联 OpenFlow 后台（60 秒配对码 / litmus:// 深链 → PAT Token）。
 */
if (!class_exists('PluginSystem')) return;

require_once __DIR__ . '/../../lib/FamilyBridge.php';
require_once __DIR__ . '/../../lib/MatrixTicket.php';
require_once __DIR__ . '/../../lib/EventBus.php';
require_once __DIR__ . '/../../lib/CapabilityProvider.php';

$PID = 'connector-litmus';

function litmus_sync_log_file(): string {
    return DATA_DIR . '/plugins/connector-litmus/sync-log.json';
}

function litmus_record_sync(string $direction, array $meta): void {
    $entry = array_merge([
        'id'        => 'lsync_' . bin2hex(random_bytes(6)),
        'direction' => $direction, // pull | push
        'at'        => date('c'),
    ], $meta);
    json_update(litmus_sync_log_file(), function (array $list) use ($entry): array {
        array_unshift($list, $entry);
        return array_slice($list, 0, 200);
    });
}

/** P4+v2：用户授权的增量拉取包（多项目知识库 + ProDeck 项目 + 三类画布快照 + 周报/有效打法 + 文章 + 零真剪藏 → 本地鹿蕊 Litmus） */
function litmus_pull_bundle(string $since = '', bool $includeClips = true, string $projectId = ''): array {
    $sinceTs = $since !== '' ? (strtotime($since) ?: 0) : 0;
    $projectFilter = trim($projectId);
    $items = [];
    $projectsMeta = [];

    // 0. 汇总全部项目目录（ProjectProfiles 多项目档案 + Teams+ 项目 + ProDeck 项目）+ 各项目独立 docs/*.md 知识库
    try {
        if (is_file(__DIR__ . '/../../lib/ProjectProfiles.php')) {
            require_once __DIR__ . '/../../lib/ProjectProfiles.php';
            foreach (project_profile_list() as $pf) {
                $pid = (string)($pf['id'] ?? '');
                if ($pid === '') continue;
                $projectsMeta[] = ['id' => $pid, 'kind' => 'profile', 'name' => (string)($pf['name'] ?? $pid), 'domain' => (string)($pf['domain'] ?? '')];
                if ($projectFilter !== '' && $projectFilter !== $pid) continue;
                $docsDir = project_profile_docs_dir($pid);
                if (is_dir($docsDir)) {
                    foreach ((glob($docsDir . '/*.md') ?: []) as $mdFile) {
                        $mtime = (int)@filemtime($mdFile);
                        if ($sinceTs > 0 && $mtime > 0 && $mtime < $sinceTs) continue;
                        $base = basename($mdFile);
                        $items[] = [
                            'id'         => 'pdoc_' . $pid . '_' . $base,
                            'kind'       => 'project_doc',
                            'project_id' => $pid,
                            'source'     => 'project_profile:' . $pid,
                            'title'      => '[' . (string)($pf['name'] ?? $pid) . '] ' . preg_replace('/\.md$/', '', $base),
                            'content'    => (string)@file_get_contents($mdFile),
                            'tags'       => ['project:' . $pid, 'ProjectDocs'],
                            'updated_at' => $mtime > 0 ? date('c', $mtime) : '',
                        ];
                    }
                }
            }
        }
    } catch (\Throwable $e) {}

    // 0b. ProDeck 项目目录与动态文档同步
    try {
        if (is_file(__DIR__ . '/../../lib/ProDeck.php')) {
            require_once __DIR__ . '/../../lib/ProDeck.php';
            foreach (rh_projects() as $pd) {
                $slug = (string)($pd['slug'] ?? '');
                if ($slug === '') continue;
                $projectsMeta[] = ['id' => $slug, 'kind' => 'prodeck', 'name' => (string)($pd['name'] ?? $slug), 'deck_kind' => (string)($pd['kind'] ?? 'static')];
                if ($projectFilter !== '' && $projectFilter !== $slug) continue;
                $body = (string)($pd['description'] ?? '');
                if (($pd['kind'] ?? '') === 'dynamic') {
                    $st = rh_get_state($slug);
                    if (is_array($st['blocks'] ?? null)) {
                        $parts = [];
                        foreach ($st['blocks'] as $b) {
                            if (is_array($b)) $parts[] = '## ' . (string)($b['title'] ?? $b['type'] ?? 'Block') . "\n" . (string)($b['md'] ?? ($b['body'] ?? ($b['text'] ?? '')));
                        }
                        if ($parts) $body = trim($body . "\n\n" . implode("\n\n", $parts));
                    }
                }
                $items[] = [
                    'id'         => 'prodeck_' . $slug,
                    'kind'       => 'prodeck_project',
                    'project_id' => $slug,
                    'source'     => 'prodeck',
                    'title'      => '[ProDeck] ' . (string)($pd['name'] ?? $slug),
                    'content'    => $body,
                    'tags'       => array_values(array_filter(array_merge(['ProDeck', 'project:' . $slug], explode(',', (string)($pd['tags'] ?? ''))))),
                    'updated_at' => (string)($pd['updated_at'] ?? ($pd['created_at'] ?? '')),
                ];
            }
        }
    } catch (\Throwable $e) {}

    // 0c. 三类云端画布快照（增长编排画布 / 魔块 WebsFlow 页面画布 / MFlow 生产看板）→ 供 Litmus 本地参考与二次迭代
    try {
        $canvasSummary = [];
        if (is_file(__DIR__ . '/../../lib/CanvasSystem.php')) {
            require_once __DIR__ . '/../../lib/CanvasSystem.php';
            foreach ((array)canvas_get() as $fl) {
                if (is_array($fl)) $canvasSummary[] = ['canvas' => 'growth_canvas', 'id' => (string)($fl['id'] ?? ''), 'title' => (string)($fl['name'] ?? ''), 'nodes' => count((array)($fl['nodes'] ?? [])), 'enabled' => !empty($fl['enabled'])];
            }
        }
        if (is_file(__DIR__ . '/../../lib/WebsFlowStudio.php')) {
            require_once __DIR__ . '/../../lib/WebsFlowStudio.php';
            foreach (wf_list_pages(30) as $wp) {
                $canvasSummary[] = ['canvas' => 'websflow_canvas', 'id' => (string)($wp['slug'] ?? ''), 'title' => (string)($wp['title'] ?? ''), 'blocks' => count((array)($wp['blocks'] ?? [])), 'status' => (string)($wp['status'] ?? 'draft')];
            }
        }
        if ($canvasSummary) {
            $items[] = [
                'id'         => 'canvas_snapshot_all',
                'kind'       => 'canvas_snapshot',
                'project_id' => $projectFilter,
                'source'     => 'openflow_canvases',
                'title'      => 'OpenFlow 云端多画布实时全景（' . count($canvasSummary) . ' 个画布）',
                'content'    => (string)json_encode($canvasSummary, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT),
                'tags'       => ['Canvas', 'OpenFlow'],
                'updated_at' => gmdate('Y-m-d\TH:i:s\Z'),
            ];
        }
    } catch (\Throwable $e) {}

    foreach (json_read(DATA_DIR . '/knowledge/index.json') as $d) {
        if (!is_array($d)) continue;
        $upd = (string)($d['updated_at'] ?? ($d['created_at'] ?? ''));
        if ($sinceTs > 0 && $upd !== '' && (strtotime($upd) ?: 0) < $sinceTs) continue;
        $items[] = [
            'id'         => (string)($d['id'] ?? ''),
            'kind'       => 'knowledge',
            'source'     => (string)($d['source'] ?? 'openflow'),
            'title'      => (string)($d['title'] ?? ''),
            'content'    => (string)($d['content'] ?? ''),
            'tags'       => (array)($d['tags'] ?? []),
            'updated_at' => $upd,
        ];
    }

    foreach (json_read(DATA_DIR . '/articles/index.json') as $a) {
        if (!is_array($a) || ($a['status'] ?? '') !== 'published') continue;
        $upd = (string)($a['updated_at'] ?? ($a['created_at'] ?? ''));
        if ($sinceTs > 0 && $upd !== '' && (strtotime($upd) ?: 0) < $sinceTs) continue;
        $items[] = [
            'id'         => (string)($a['id'] ?? ''),
            'kind'       => 'article',
            'source'     => (string)($a['source'] ?? 'openflow'),
            'title'      => (string)($a['title'] ?? ''),
            'content'    => (string)($a['content'] ?? ($a['seo_desc'] ?? '')),
            'tags'       => (array)($a['tags'] ?? []),
            'updated_at' => $upd,
        ];
    }

    if ($includeClips) {
        $clipsFile = DATA_DIR . '/plugins/connector-zerozen/clips.json';
        if (is_file($clipsFile)) {
            foreach (json_read($clipsFile) as $c) {
                if (!is_array($c)) continue;
                $upd = (string)($c['created_at'] ?? '');
                if ($sinceTs > 0 && $upd !== '' && (strtotime($upd) ?: 0) < $sinceTs) continue;
                $items[] = [
                    'id'         => (string)($c['id'] ?? ''),
                    'kind'       => 'clip',
                    'source'     => 'zerozen',
                    'title'      => (string)($c['title'] ?? ''),
                    'content'    => trim("URL: " . (string)($c['url'] ?? '') . "\n\n" . (string)($c['excerpt'] ?? '')),
                    'tags'       => (array)($c['tags'] ?? []),
                    'updated_at' => $upd,
                ];
            }
        }
    }

    // v2 经营真相回流：每周经营复盘单 + 已验证有效打法 Playbook + 高优外部情报 → 自动沉淀回本地鹿蕊知识库
    try {
        if (is_file(__DIR__ . '/../../lib/GrowthFlywheelLoop.php')) {
            require_once __DIR__ . '/../../lib/GrowthFlywheelLoop.php';
            foreach (flywheel_weekly_review_list(8) as $wr) {
                $upd = (string)($wr['updated_at'] ?? $wr['created_at'] ?? '');
                if ($sinceTs > 0 && $upd !== '' && (strtotime($upd) ?: 0) < $sinceTs) continue;
                $md = "# OpenFlow 经营周报 " . (string)$wr['week_key'] . "\n\n"
                    . "## 亮点\n- " . implode("\n- ", (array)($wr['highlights'] ?? [])) . "\n\n"
                    . "## 瓶颈诊断\n- " . implode("\n- ", (array)($wr['bottlenecks'] ?? [])) . "\n\n"
                    . "## 下周建议\n- " . implode("\n- ", array_map(static fn($r) => (string)($r['title'] ?? ''), (array)($wr['recommendations'] ?? [])));
                $items[] = [
                    'id'         => (string)$wr['id'],
                    'kind'       => 'weekly_review',
                    'source'     => 'growth_flywheel',
                    'title'      => 'OpenFlow 经营复盘周报 · ' . (string)$wr['week_key'],
                    'content'    => $md,
                    'tags'       => ['OpenFlow', '周报复盘', (string)$wr['week_key']],
                    'updated_at' => $upd,
                ];
            }
        }
    } catch (\Throwable $e) {}

    try {
        if (is_file(__DIR__ . '/../../lib/ActionExecutor.php')) {
            require_once __DIR__ . '/../../lib/ActionExecutor.php';
            foreach (ae_list('verified_win', 20) as $ex) {
                $upd = (string)($ex['verified_at'] ?? $ex['updated_at'] ?? '');
                if ($sinceTs > 0 && $upd !== '' && (strtotime($upd) ?: 0) < $sinceTs) continue;
                $items[] = [
                    'id'         => (string)$ex['id'],
                    'kind'       => 'verified_playbook',
                    'source'     => 'action_executor',
                    'title'      => '已验证有效打法：' . (string)$ex['title'],
                    'content'    => "动作类型：{$ex['action_label']}\n验证结论：" . (string)($ex['outcome']['summary'] ?? '') . "\n归因营收：¥" . number_format((float)($ex['outcome']['attributed_revenue'] ?? 0), 2),
                    'tags'       => ['Playbook', 'verified_win', (string)$ex['action_type']],
                    'updated_at' => $upd,
                ];
            }
        }
    } catch (\Throwable $e) {}

    $items = array_slice($items, 0, 500);
    $etag = substr(hash('sha256', (string)json_encode($items, JSON_UNESCAPED_UNICODE)), 0, 16);
    return [
        'schema'       => 'litmus.sync.v2',
        'direction'    => 'openflow_to_litmus',
        'project_id'   => $projectFilter,
        'projects'     => $projectsMeta,
        'generated_at' => gmdate('Y-m-d\TH:i:s\Z'),
        'count'        => count($items),
        'etag'         => $etag,
        'items'        => $items,
    ];
}

/** P4：用户授权将本地鹿蕊 Markdown 笔记推送回 OpenFlow 知识库 / 草稿箱 / MFlow 内容看板 */
function litmus_push_note(array $in, string $device = 'Litmus Desktop'): array {
    $title = trim((string)($in['title'] ?? ''));
    $content = trim((string)($in['content'] ?? ''));
    if ($title === '' || $content === '') {
        return ['ok' => false, 'error' => '需要 title 与 content'];
    }
    $noteId = trim((string)($in['note_id'] ?? ''));
    if ($noteId === '') {
        $noteId = 'lm_' . substr(hash('sha256', $title), 0, 12);
    }
    $tags = array_values(array_unique(array_filter(array_map('trim', array_merge(['Litmus'], (array)($in['tags'] ?? []))))));

    $kbId = '';
    require_once __DIR__ . '/../../lib/KnowledgeSystem.php';
    if (function_exists('knowledge_upsert')) {
        $kbId = knowledge_upsert([
            'source'    => 'litmus_note',
            'source_id' => $noteId,
            'title'     => $title,
            'content'   => $content,
            'tags'      => $tags,
        ]);
    }

    $articleId = '';
    if (!empty($in['create_draft'])) {
        $articleId = 'art_lm_' . substr(hash('sha256', $noteId), 0, 10);
        $art = [
            'id'         => $articleId,
            'title'      => $title,
            'slug'       => 'lm-' . substr($articleId, 7),
            'content'    => $content,
            'status'     => 'draft',
            'source'     => 'litmus',
            'tags'       => $tags,
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ];
        json_update(DATA_DIR . '/articles/index.json', function (array $arts) use ($art): array {
            foreach ($arts as $i => $a) {
                if (is_array($a) && (string)($a['id'] ?? '') === $art['id']) {
                    $arts[$i] = array_merge($a, $art);
                    return $arts;
                }
            }
            array_unshift($arts, $art);
            return $arts;
        });
        EventBus::publish('content.draft.created', [
            'article_id' => $articleId,
            'title'      => $title,
            'content'    => $content,
            'source'     => 'litmus',
        ], 'plugin:connector-litmus', 'lm_draft:' . $articleId);
    }

    $mflowTaskId = '';
    if (!empty($in['enqueue_mflow'])) {
        $mfLib = __DIR__ . '/../../lib/MFlowFactory.php';
        if (is_file($mfLib)) {
            require_once $mfLib;
            if (function_exists('mflow_task_upsert')) {
                $mt = mflow_task_upsert([
                    'title'      => $title,
                    'stage'      => $articleId !== '' ? 'qa_review' : 'writing',
                    'priority'   => 'normal',
                    'source'     => 'litmus',
                    'source_id'  => $noteId,
                    'article_id' => $articleId,
                    'excerpt'    => mb_substr(strip_tags($content), 0, 400),
                ]);
                if (!empty($mt['ok'])) {
                    $mflowTaskId = (string)($mt['task']['id'] ?? ($mt['id'] ?? ''));
                }
            }
        }
    }

    $intent = strtolower(trim((string)($in['intent'] ?? 'note')));
    $projectId = trim((string)($in['project_id'] ?? ''));
    $deepLink = 'litmus://note/' . rawurlencode($noteId);
    $offerId = '';
    $campaignId = '';
    $canvasId = '';
    $websflowSlug = '';
    $prodeckSlug = '';
    $projectDocFile = '';
    $emailPipeToken = '';

    // 同步写入指定项目档案的独立知识库（DATA_DIR/profiles/{project_id}/docs/）
    if ($projectId !== '' && is_file(__DIR__ . '/../../lib/EmailPipeRelay.php')) {
        try {
            require_once __DIR__ . '/../../lib/EmailPipeRelay.php';
            $projectDocFile = email_pipe_write_project_doc($projectId, $title, $content, $noteId);
        } catch (\Throwable $e) {}
    }

    // v2 意图发射：支持 Offer 草案 / 增长画布 / 魔块页面画布 / MFlow 看板画布 / ProDeck 项目文档
    if ($intent === 'offer_draft' && is_file(__DIR__ . '/../../lib/OfferCampaignBackbone.php')) {
        try {
            require_once __DIR__ . '/../../lib/OfferCampaignBackbone.php';
            $oRes = of_offer_save([
                'title'    => $title,
                'subtitle' => mb_substr(strip_tags($content), 0, 120),
                'category' => (string)($in['category'] ?? 'bundle'),
                'price'    => isset($in['price']) ? (float)$in['price'] : 0.0,
                'status'   => 'draft',
                'meta'     => ['litmus_note_id' => $noteId, 'litmus_deep_link' => $deepLink, 'project_id' => $projectId],
            ]);
            if (!empty($oRes['ok'])) $offerId = (string)($oRes['offer']['id'] ?? '');
        } catch (\Throwable $e) {}
    } elseif ($intent === 'websflow_canvas' && is_file(__DIR__ . '/../../lib/WebsFlowStudio.php')) {
        try {
            require_once __DIR__ . '/../../lib/WebsFlowStudio.php';
            $wfSlug = strtolower(trim((string)($in['page_slug'] ?? ('lm-' . substr(hash('sha256', $noteId), 0, 8)))));
            $tpl = trim((string)($in['template_id'] ?? 'saas-growth'));
            $created = wf_get_page($wfSlug) ?: wf_create_from_template($tpl, $wfSlug, $title)['page'] ?? null;
            if (is_array($created)) {
                $blocks = (array)($created['blocks'] ?? []);
                if (!empty($blocks[0]) && is_array($blocks[0])) {
                    $blocks[0]['props'] = array_merge((array)($blocks[0]['props'] ?? []), ['h1' => $title, 'sub' => mb_substr(strip_tags($content), 0, 140)]);
                }
                wf_save_page(array_merge($created, ['title' => $title, 'blocks' => $blocks, 'note' => 'Litmus 页面画布同步']));
                if (!empty($in['offer_slug'])) {
                    wf_bind_offer_checkout($wfSlug, (string)$in['offer_slug'], (string)($in['campaign_id'] ?? ''));
                }
                $websflowSlug = $wfSlug;
            }
        } catch (\Throwable $e) {}
    } elseif ($intent === 'mflow_canvas' && is_file(__DIR__ . '/../../lib/MFlowFactory.php')) {
        try {
            require_once __DIR__ . '/../../lib/MFlowFactory.php';
            $topics = is_array($in['topics'] ?? null) && $in['topics'] ? $in['topics'] : [['title' => $title, 'excerpt' => mb_substr(strip_tags($content), 0, 400)]];
            foreach ($topics as $ti => $tp) {
                $tTitle = is_array($tp) ? trim((string)($tp['title'] ?? '')) : trim((string)$tp);
                if ($tTitle === '') continue;
                $res = mflow_intake_topic_signal('litmus', [
                    'title'      => $tTitle,
                    'source_id'  => $noteId . ':' . $ti,
                    'project_id' => $projectId,
                    'excerpt'    => is_array($tp) ? (string)($tp['excerpt'] ?? '') : mb_substr(strip_tags($content), 0, 300),
                ]);
                if ($mflowTaskId === '' && !empty($res['ok'])) $mflowTaskId = (string)($res['task']['id'] ?? '');
            }
        } catch (\Throwable $e) {}
    } elseif ($intent === 'prodeck_doc' && is_file(__DIR__ . '/../../lib/EmailPipeRelay.php')) {
        try {
            require_once __DIR__ . '/../../lib/EmailPipeRelay.php';
            $pdSlug = trim((string)($in['prodeck_slug'] ?? ($projectId ?: ('lm-' . substr(hash('sha256', $noteId), 0, 8)))));
            $pdRes = email_pipe_write_prodeck($pdSlug, $title, $content, $device);
            if (!empty($pdRes['ok'])) $prodeckSlug = (string)($pdRes['slug'] ?? $pdSlug);
        } catch (\Throwable $e) {}
    } elseif ($intent === 'campaign_canvas') {
        try {
            if (is_file(__DIR__ . '/../../lib/OfferCampaignBackbone.php')) {
                require_once __DIR__ . '/../../lib/OfferCampaignBackbone.php';
                $cRes = of_campaign_save([
                    'title'          => $title,
                    'goal_text'      => mb_substr(strip_tags($content), 0, 300),
                    'status'         => 'draft',
                    'target_revenue' => isset($in['target_revenue']) ? (float)$in['target_revenue'] : 0.0,
                    'mflow_task_ids' => $mflowTaskId !== '' ? [$mflowTaskId] : [],
                ]);
                if (!empty($cRes['ok'])) $campaignId = (string)($cRes['campaign']['id'] ?? '');
            }
            if (!empty($in['nodes']) && is_array($in['nodes']) && is_file(__DIR__ . '/../../lib/CanvasSystem.php')) {
                require_once __DIR__ . '/../../lib/CanvasSystem.php';
                $flows = canvas_get();
                $canvasId = 'canvas_lm_' . substr(hash('sha256', $noteId), 0, 10);
                $nodes = array_values($in['nodes']);
                $edges = [];
                for ($i = 0; $i < count($nodes) - 1; $i++) {
                    $edges[] = ['from' => (string)($nodes[$i]['id'] ?? ('n' . $i)), 'to' => (string)($nodes[$i + 1]['id'] ?? ('n' . ($i + 1)))];
                }
                $flowRec = [
                    'id'          => $canvasId,
                    'name'        => '[Litmus画布] ' . $title,
                    'campaign_id' => $campaignId,
                    'nodes'       => $nodes,
                    'edges'       => $edges,
                    'enabled'     => false, // 安全默认值：本地发射进云端均为草稿待确认
                    'source'      => 'litmus',
                    'deep_link'   => $deepLink,
                    'updated_at'  => date('Y-m-d H:i:s'),
                ];
                $replaced = false;
                foreach ($flows as $i => $fl) {
                    if (is_array($fl) && (string)($fl['id'] ?? '') === $canvasId) { $flows[$i] = $flowRec; $replaced = true; break; }
                }
                if (!$replaced) $flows[] = $flowRec;
                canvas_save($flows);
            }
        } catch (\Throwable $e) {}
    }

    // 可选：通过邮件管道直接流转给 LinkTo 或指定收件人（支持邮件回复驱动后续流程）
    if ((!empty($in['relay_via_email']) || !empty($in['to_email'])) && is_file(__DIR__ . '/../../lib/EmailPipeRelay.php')) {
        try {
            require_once __DIR__ . '/../../lib/EmailPipeRelay.php';
            $epKind = $prodeckSlug !== '' ? 'prodeck_project' : ($articleId !== '' ? 'draft_article' : '');
            $epTarget = $prodeckSlug !== '' ? $prodeckSlug : $articleId;
            $ep = email_pipe_send([
                'to'          => (string)($in['to_email'] ?? 'linkto@pipe.local'),
                'from'        => 'litmus@pipe.local',
                'subject'     => '[Litmus→LinkTo] ' . $title,
                'body'        => mb_substr(strip_tags($content), 0, 1200),
                'intent'      => $intent,
                'project_id'  => $projectId,
                'target_kind' => $epKind,
                'target_id'   => $epTarget,
            ]);
            if (!empty($ep['ok'])) $emailPipeToken = (string)($ep['pipe_token'] ?? '');
        } catch (\Throwable $e) {}
    }

    litmus_record_sync('push', [
        'device'           => $device,
        'note_id'          => $noteId,
        'intent'           => $intent,
        'project_id'       => $projectId,
        'title'            => $title,
        'kb_id'            => $kbId,
        'project_doc_file' => $projectDocFile,
        'article_id'       => $articleId,
        'mflow_task_id'    => $mflowTaskId,
        'offer_id'         => $offerId,
        'campaign_id'      => $campaignId,
        'canvas_id'        => $canvasId,
        'websflow_slug'    => $websflowSlug,
        'prodeck_slug'     => $prodeckSlug,
        'email_pipe_token' => $emailPipeToken,
    ]);
    EventBus::publish('litmus.note.synced', [
        'note_id'          => $noteId,
        'intent'           => $intent,
        'project_id'       => $projectId,
        'title'            => $title,
        'kb_id'            => $kbId,
        'article_id'       => $articleId,
        'mflow_task_id'    => $mflowTaskId,
        'offer_id'         => $offerId,
        'campaign_id'      => $campaignId,
        'canvas_id'        => $canvasId,
        'websflow_slug'    => $websflowSlug,
        'prodeck_slug'     => $prodeckSlug,
        'email_pipe_token' => $emailPipeToken,
        'litmus_deep_link' => $deepLink,
    ], 'plugin:connector-litmus', 'lm_sync:' . $noteId . ':' . date('YmdH'));

    return [
        'ok'               => true,
        'note_id'          => $noteId,
        'intent'           => $intent,
        'project_id'       => $projectId,
        'kb_id'            => $kbId,
        'project_doc_file' => $projectDocFile,
        'article_id'       => $articleId,
        'mflow_task_id'    => $mflowTaskId,
        'offer_id'         => $offerId,
        'campaign_id'      => $campaignId,
        'canvas_id'        => $canvasId,
        'websflow_slug'    => $websflowSlug,
        'prodeck_slug'     => $prodeckSlug,
        'email_pipe_token' => $emailPipeToken,
        'litmus_deep_link' => $deepLink,
    ];
}

/**
 * Litmus 批量库管理器：统一检索与呈现 OpenFlow 三大内容库（文章库 / 知识库 / 页面库）
 *
 * @param array<string,mixed> $opts library(all|articles|knowledge|pages), status, project_id, q, limit, offset
 * @return array<string,mixed>
 */
function litmus_library_list(array $opts = []): array {
    $libFilter = strtolower(trim((string)($opts['library'] ?? 'all')));
    if (!in_array($libFilter, ['all', 'articles', 'knowledge', 'pages'], true)) {
        $libFilter = 'all';
    }
    $statusFilter  = strtolower(trim((string)($opts['status'] ?? '')));
    $projectFilter = trim((string)($opts['project_id'] ?? ''));
    $q             = mb_strtolower(trim((string)($opts['q'] ?? '')));
    $limit         = max(1, min(500, (int)($opts['limit'] ?? 100)));
    $offset        = max(0, (int)($opts['offset'] ?? 0));

    $allItems = [];
    $counts = ['articles' => 0, 'knowledge' => 0, 'pages' => 0];

    // 1. 文章库（全状态：published / draft / scheduled / archived）
    foreach (json_read(DATA_DIR . '/articles/index.json') as $a) {
        if (!is_array($a)) continue;
        $counts['articles']++;
        $slug = (string)($a['slug'] ?? ($a['id'] ?? ''));
        $allItems[] = [
            'id'           => (string)($a['id'] ?? ''),
            'library'      => 'articles',
            'title'        => (string)($a['title'] ?? ''),
            'slug'         => $slug,
            'status'       => (string)($a['status'] ?? 'draft'),
            'category'     => (string)($a['category'] ?? ''),
            'tags'         => is_array($a['tags'] ?? null) ? array_values($a['tags']) : [],
            'project_id'   => (string)($a['project_id'] ?? ''),
            'excerpt'      => (string)($a['excerpt'] ?? mb_substr(strip_tags((string)($a['content'] ?? '')), 0, 200)),
            'content'      => (string)($a['content'] ?? ''),
            'seo_title'    => (string)($a['seo_title'] ?? ''),
            'seo_desc'     => (string)($a['seo_desc'] ?? ''),
            'seo_keywords' => (string)($a['seo_keywords'] ?? ''),
            'cover'        => (string)($a['cover'] ?? ''),
            'source'       => (string)($a['source'] ?? 'openflow'),
            'url'          => $slug !== '' ? ('/article/' . $slug) : '',
            'updated_at'   => (string)($a['updated_at'] ?? ($a['created_at'] ?? '')),
        ];
    }

    // 2. 知识库（全局 RAG 知识库 + 各项目档案独立 docs/*.md）
    foreach (json_read(DATA_DIR . '/knowledge/index.json') as $k) {
        if (!is_array($k)) continue;
        $counts['knowledge']++;
        $allItems[] = [
            'id'         => (string)($k['id'] ?? ''),
            'library'    => 'knowledge',
            'title'      => (string)($k['title'] ?? ''),
            'slug'       => (string)($k['source_id'] ?? ($k['id'] ?? '')),
            'status'     => 'active',
            'category'   => (string)($k['category'] ?? 'general'),
            'tags'       => is_array($k['tags'] ?? null) ? array_values($k['tags']) : [],
            'project_id' => (string)($k['project_id'] ?? ''),
            'excerpt'    => mb_substr(strip_tags((string)($k['content'] ?? '')), 0, 200),
            'content'    => (string)($k['content'] ?? ''),
            'source'     => (string)($k['source'] ?? 'openflow'),
            'url'        => '/knowledge',
            'updated_at' => (string)($k['updated_at'] ?? ($k['created_at'] ?? '')),
        ];
    }
    try {
        if (is_file(__DIR__ . '/../../lib/ProjectProfiles.php')) {
            require_once __DIR__ . '/../../lib/ProjectProfiles.php';
            foreach (project_profile_list() as $pf) {
                $pid = (string)($pf['id'] ?? '');
                if ($pid === '') continue;
                $docsDir = project_profile_docs_dir($pid);
                if (!is_dir($docsDir)) continue;
                foreach ((glob($docsDir . '/*.md') ?: []) as $mdFile) {
                    $counts['knowledge']++;
                    $base = basename($mdFile);
                    $mtime = (int)@filemtime($mdFile);
                    $body = (string)@file_get_contents($mdFile);
                    $allItems[] = [
                        'id'         => 'pdoc_' . $pid . '_' . $base,
                        'library'    => 'knowledge',
                        'title'      => '[' . (string)($pf['name'] ?? $pid) . '] ' . preg_replace('/\.md$/', '', $base),
                        'slug'       => preg_replace('/\.md$/', '', $base),
                        'status'     => 'active',
                        'category'   => 'project_doc',
                        'tags'       => ['project:' . $pid, 'ProjectDocs'],
                        'project_id' => $pid,
                        'excerpt'    => mb_substr(strip_tags($body), 0, 200),
                        'content'    => $body,
                        'source'     => 'project_profile:' . $pid,
                        'url'        => '/projects?id=' . urlencode($pid),
                        'updated_at' => $mtime > 0 ? date('c', $mtime) : '',
                    ];
                }
            }
        }
    } catch (\Throwable $e) {}

    // 3. 页面库（WebsFlow 魔块页面 + 站点落地页/独立页）
    $seenPageSlugs = [];
    try {
        if (is_file(__DIR__ . '/../../lib/WebsFlowStudio.php')) {
            require_once __DIR__ . '/../../lib/WebsFlowStudio.php';
            foreach (wf_list_pages(200) as $wp) {
                $slug = (string)($wp['slug'] ?? '');
                if ($slug === '') continue;
                $seenPageSlugs[$slug] = true;
                $counts['pages']++;
                $seo = is_array($wp['seo'] ?? null) ? $wp['seo'] : [];
                $allItems[] = [
                    'id'          => (string)($wp['id'] ?? $slug),
                    'library'     => 'pages',
                    'title'       => (string)($wp['title'] ?? $slug),
                    'slug'        => $slug,
                    'status'      => (string)($wp['status'] ?? 'draft'),
                    'category'    => (string)($wp['template_id'] ?? 'websflow'),
                    'tags'        => ['WebsFlow', (string)($wp['template_id'] ?? 'custom')],
                    'project_id'  => '',
                    'excerpt'     => (string)($seo['desc'] ?? '') . '（' . count((array)($wp['blocks'] ?? [])) . ' 个区块）',
                    'seo_title'   => (string)($seo['title'] ?? ''),
                    'seo_desc'    => (string)($seo['desc'] ?? ''),
                    'blocks_count'=> count((array)($wp['blocks'] ?? [])),
                    'source'      => 'websflow',
                    'url'         => (string)($wp['hosted_url'] ?? ('/api/plugin/websflow-builder/public?slug=' . $slug)),
                    'updated_at'  => (string)($wp['updated_at'] ?? ($wp['created_at'] ?? '')),
                ];
            }
        }
    } catch (\Throwable $e) {}

    foreach (['landing-pages.json' => 'landing', 'site-pages.json' => 'site_page'] as $pFile => $pCat) {
        $full = DATA_DIR . '/' . $pFile;
        if (!is_file($full)) continue;
        foreach (json_read($full) as $lp) {
            if (!is_array($lp)) continue;
            $slug = (string)($lp['slug'] ?? ($lp['id'] ?? ''));
            if ($slug !== '' && isset($seenPageSlugs[$slug])) continue;
            if ($slug !== '') $seenPageSlugs[$slug] = true;
            $counts['pages']++;
            $allItems[] = [
                'id'         => (string)($lp['id'] ?? $slug),
                'library'    => 'pages',
                'title'      => (string)($lp['title'] ?? ($lp['name'] ?? $slug)),
                'slug'       => $slug,
                'status'     => (string)($lp['status'] ?? 'published'),
                'category'   => $pCat,
                'tags'       => [$pCat],
                'project_id' => '',
                'excerpt'    => (string)($lp['description'] ?? ($lp['seo_desc'] ?? '')),
                'seo_title'  => (string)($lp['seo_title'] ?? ''),
                'seo_desc'   => (string)($lp['seo_desc'] ?? ''),
                'source'     => $pCat,
                'url'        => $slug !== '' ? ('/' . ltrim($slug, '/')) : '',
                'updated_at' => (string)($lp['updated_at'] ?? ($lp['created_at'] ?? '')),
            ];
        }
    }

    $counts['total'] = $counts['articles'] + $counts['knowledge'] + $counts['pages'];

    $filtered = array_values(array_filter($allItems, function (array $it) use ($libFilter, $statusFilter, $projectFilter, $q): bool {
        if ($libFilter !== 'all' && $it['library'] !== $libFilter) return false;
        if ($statusFilter !== '' && strtolower((string)$it['status']) !== $statusFilter) return false;
        if ($projectFilter !== '' && (string)$it['project_id'] !== $projectFilter) return false;
        if ($q !== '') {
            $hay = mb_strtolower((string)$it['title'] . ' ' . (string)$it['slug'] . ' ' . (string)$it['excerpt'] . ' ' . implode(' ', (array)$it['tags']));
            if (!str_contains($hay, $q)) return false;
        }
        return true;
    }));

    usort($filtered, static fn(array $a, array $b): int => strcmp((string)$b['updated_at'], (string)$a['updated_at']));
    $matchedTotal = count($filtered);
    $sliced = array_slice($filtered, $offset, $limit);

    return [
        'ok'            => true,
        'schema'        => 'litmus.library.v1',
        'counts'        => $counts,
        'matched_total' => $matchedTotal,
        'offset'        => $offset,
        'limit'         => $limit,
        'items'         => $sliced,
    ];
}

/**
 * Litmus 发文客户端核心动作：一键发布 / 更新文章（带 content.publish 权限门控）
 *
 * @return array<string,mixed>
 */
function litmus_publish_article(array $in, string $device = 'Litmus Desktop', bool $canDirectPublish = true): array {
    $title   = trim((string)($in['title'] ?? ''));
    $content = trim((string)($in['content'] ?? ''));
    if ($title === '' || $content === '') {
        return ['ok' => false, 'error' => '发文需要非空 title 与 content'];
    }

    $requestedStatus = strtolower(trim((string)($in['status'] ?? 'published')));
    if (!in_array($requestedStatus, ['published', 'draft', 'scheduled', 'archived'], true)) {
        $requestedStatus = 'published';
    }

    $downgraded = false;
    $finalStatus = $requestedStatus;
    if ($requestedStatus === 'published' && !$canDirectPublish) {
        $finalStatus = 'draft';
        $downgraded = true;
    }

    $id = trim((string)($in['id'] ?? ''));
    $slug = strtolower(trim((string)($in['slug'] ?? '')));
    $slug = (string)preg_replace('/[^a-z0-9\-_]/', '-', $slug);
    $slug = trim((string)preg_replace('/-+/', '-', $slug), '-');
    if ($slug === '') {
        $slug = 'lm-' . substr(hash('sha256', ($id !== '' ? $id : $title) . '|' . date('Ymd')), 0, 10);
    }
    if ($id === '') {
        $id = 'art_lm_' . substr(hash('sha256', $slug), 0, 10);
    }

    $tags = $in['tags'] ?? [];
    if (is_string($tags)) {
        $tags = array_values(array_filter(array_map('trim', explode(',', $tags))));
    } elseif (is_array($tags)) {
        $tags = array_values(array_unique(array_filter(array_map('trim', $tags))));
    } else {
        $tags = [];
    }

    $now = date('Y-m-d H:i:s');
    $excerpt = trim((string)($in['excerpt'] ?? ''));
    if ($excerpt === '') {
        $excerpt = mb_substr(trim((string)preg_replace('/\s+/u', ' ', strip_tags($content))), 0, 180);
    }

    $savedArticle = null;
    $isUpdate = false;
    json_update(DATA_DIR . '/articles/index.json', function (array $arts) use (
        $id, $slug, $title, $content, $excerpt, $finalStatus, $tags, $in, $now, $device, &$savedArticle, &$isUpdate
    ): array {
        $patch = [
            'id'           => $id,
            'title'        => $title,
            'slug'         => $slug,
            'content'      => $content,
            'excerpt'      => $excerpt,
            'status'       => $finalStatus,
            'category'     => trim((string)($in['category'] ?? 'general')),
            'tags'         => $tags,
            'cover'        => trim((string)($in['cover'] ?? '')),
            'seo_title'    => trim((string)($in['seo_title'] ?? $title)),
            'seo_desc'     => trim((string)($in['seo_desc'] ?? $excerpt)),
            'seo_keywords' => trim((string)($in['seo_keywords'] ?? implode(',', $tags))),
            'project_id'   => trim((string)($in['project_id'] ?? '')),
            'publish_at'   => trim((string)($in['publish_at'] ?? ($finalStatus === 'published' ? $now : ''))),
            'source'       => 'litmus',
            'author'       => trim((string)($in['author'] ?? $device)),
            'updated_at'   => $now,
        ];
        foreach ($arts as $i => $a) {
            if (!is_array($a)) continue;
            if ((string)($a['id'] ?? '') === $id || (string)($a['slug'] ?? '') === $slug) {
                $isUpdate = true;
                $patch['id'] = (string)($a['id'] ?? $id);
                $patch['created_at'] = (string)($a['created_at'] ?? $now);
                $arts[$i] = array_merge($a, $patch);
                $savedArticle = $arts[$i];
                return $arts;
            }
        }
        $patch['created_at'] = $now;
        array_unshift($arts, $patch);
        $savedArticle = $patch;
        return $arts;
    });

    // 发布态自动回流站内 RAG 知识库，非发布态则撤出知识库
    try {
        require_once __DIR__ . '/../../lib/KnowledgeSystem.php';
        if (is_array($savedArticle) && function_exists('knowledge_ingest_article')) {
            knowledge_ingest_article($savedArticle);
        }
    } catch (\Throwable $e) {}

    $finalId = (string)($savedArticle['id'] ?? $id);
    if ($finalStatus === 'published') {
        EventBus::publish('content.published', [
            'article_id' => $finalId,
            'slug'       => $slug,
            'title'      => $title,
            'source'     => 'litmus',
            'device'     => $device,
            'url'        => '/article/' . $slug,
        ], 'plugin:connector-litmus', 'lm_pub:' . $finalId . ':' . date('YmdH'));
    } else {
        EventBus::publish('content.draft.created', [
            'article_id' => $finalId,
            'slug'       => $slug,
            'title'      => $title,
            'content'    => $content,
            'source'     => 'litmus',
            'downgraded' => $downgraded,
        ], 'plugin:connector-litmus', 'lm_draft:' . $finalId);
    }

    if (class_exists('AuditLog')) {
        try {
            AuditLog::record($finalStatus === 'published' ? 'litmus.article.publish' : 'litmus.article.draft', [
                'article_id' => $finalId,
                'slug'       => $slug,
                'title'      => $title,
                'device'     => $device,
                'status'     => $finalStatus,
            ]);
        } catch (\Throwable $e) {}
    }

    litmus_record_sync($finalStatus === 'published' ? 'publish' : 'push', [
        'device'     => $device,
        'article_id' => $finalId,
        'slug'       => $slug,
        'title'      => $title,
        'status'     => $finalStatus,
    ]);

    return [
        'ok'                  => true,
        'id'                  => $finalId,
        'slug'                => $slug,
        'status'              => $finalStatus,
        'is_update'           => $isUpdate,
        'downgraded_to_draft' => $downgraded,
        'url'                 => '/article/' . $slug,
        'article'             => $savedArticle ?? [],
    ];
}

/**
 * Litmus 三库批量管理工具（单次最多 100 条混合操作：发文 / 批量改状态标签 / 批量写知识库 / 批量管页面 / 安全归档）
 *
 * @param list<array<string,mixed>> $operations
 * @return array<string,mixed>
 */
function litmus_library_batch(array $operations, string $device = 'Litmus Desktop', bool $canDirectPublish = true): array {
    $ops = array_slice(array_values($operations), 0, 100);
    $results = [];
    $succeeded = 0;
    $failed = 0;

    foreach ($ops as $idx => $op) {
        if (!is_array($op)) {
            $failed++;
            $results[] = ['index' => $idx, 'ok' => false, 'error' => 'invalid_operation'];
            continue;
        }
        $kind = strtolower(trim((string)($op['op'] ?? '')));
        $res = ['ok' => false, 'error' => 'unsupported_op:' . $kind];

        if ($kind === 'upsert_article') {
            $res = litmus_publish_article($op, $device, $canDirectPublish);
        } elseif ($kind === 'batch_status') {
            $ids = array_values(array_filter(array_map('strval', (array)($op['ids'] ?? []))));
            $newStatus = isset($op['status']) ? strtolower(trim((string)$op['status'])) : '';
            if (!$ids) {
                $res = ['ok' => false, 'error' => 'missing_ids'];
            } elseif ($newStatus === 'published' && !$canDirectPublish) {
                $res = ['ok' => false, 'error' => 'missing_content_publish_scope'];
            } else {
                $updated = 0;
                $now = date('Y-m-d H:i:s');
                $touched = [];
                json_update(DATA_DIR . '/articles/index.json', function (array $arts) use ($ids, $newStatus, $op, $now, &$updated, &$touched): array {
                    $idSet = array_flip($ids);
                    foreach ($arts as $i => $a) {
                        if (!is_array($a)) continue;
                        $aid = (string)($a['id'] ?? '');
                        $aslug = (string)($a['slug'] ?? '');
                        if (!isset($idSet[$aid]) && !isset($idSet[$aslug])) continue;
                        if ($newStatus !== '' && in_array($newStatus, ['published', 'draft', 'scheduled', 'archived'], true)) {
                            $arts[$i]['status'] = $newStatus;
                        }
                        if (isset($op['category'])) {
                            $arts[$i]['category'] = trim((string)$op['category']);
                        }
                        if (isset($op['tags']) && is_array($op['tags'])) {
                            $arts[$i]['tags'] = array_values(array_unique(array_filter(array_map('trim', $op['tags']))));
                        } elseif (isset($op['add_tags']) && is_array($op['add_tags'])) {
                            $merged = array_merge((array)($arts[$i]['tags'] ?? []), $op['add_tags']);
                            $arts[$i]['tags'] = array_values(array_unique(array_filter(array_map('trim', $merged))));
                        }
                        $arts[$i]['updated_at'] = $now;
                        $touched[] = $arts[$i];
                        $updated++;
                    }
                    return $arts;
                });
                try {
                    require_once __DIR__ . '/../../lib/KnowledgeSystem.php';
                    if (function_exists('knowledge_ingest_article')) {
                        foreach ($touched as $ta) knowledge_ingest_article($ta);
                    }
                } catch (\Throwable $e) {}
                $res = ['ok' => true, 'updated' => $updated, 'status' => $newStatus];
            }
        } elseif ($kind === 'upsert_knowledge') {
            $kTitle = trim((string)($op['title'] ?? ''));
            $kContent = trim((string)($op['content'] ?? ''));
            if ($kTitle === '' || $kContent === '') {
                $res = ['ok' => false, 'error' => 'missing_knowledge_title_or_content'];
            } else {
                require_once __DIR__ . '/../../lib/KnowledgeSystem.php';
                $srcId = trim((string)($op['source_id'] ?? ('lm_kb_' . substr(hash('sha256', $kTitle), 0, 10))));
                $projId = trim((string)($op['project_id'] ?? ''));
                $tags = is_array($op['tags'] ?? null) ? array_values(array_unique(array_filter(array_map('trim', $op['tags'])))) : ['Litmus'];
                $kbId = knowledge_upsert([
                    'source'     => 'litmus_batch',
                    'source_id'  => $srcId,
                    'title'      => $kTitle,
                    'content'    => $kContent,
                    'category'   => trim((string)($op['category'] ?? 'general')),
                    'project_id' => $projId,
                    'tags'       => $tags,
                ]);
                $docFile = '';
                if ($projId !== '' && is_file(__DIR__ . '/../../lib/EmailPipeRelay.php')) {
                    try {
                        require_once __DIR__ . '/../../lib/EmailPipeRelay.php';
                        $docFile = email_pipe_write_project_doc($projId, $kTitle, $kContent, $srcId);
                    } catch (\Throwable $e) {}
                }
                $res = ['ok' => true, 'kb_id' => $kbId, 'project_id' => $projId, 'project_doc_file' => $docFile];
            }
        } elseif ($kind === 'upsert_page') {
            $slug = strtolower(trim((string)($op['slug'] ?? '')));
            $title = trim((string)($op['title'] ?? ''));
            if ($slug === '' || $title === '') {
                $res = ['ok' => false, 'error' => 'missing_page_slug_or_title'];
            } elseif (is_file(__DIR__ . '/../../lib/WebsFlowStudio.php')) {
                require_once __DIR__ . '/../../lib/WebsFlowStudio.php';
                $existing = wf_get_page($slug);
                $pageIn = [
                    'slug'        => $slug,
                    'title'       => $title,
                    'template_id' => trim((string)($op['template_id'] ?? ($existing['template_id'] ?? 'saas-growth'))),
                    'status'      => trim((string)($op['status'] ?? ($existing['status'] ?? 'draft'))),
                    'blocks'      => is_array($op['blocks'] ?? null) ? $op['blocks'] : ($existing['blocks'] ?? []),
                    'seo'         => is_array($op['seo'] ?? null) ? $op['seo'] : ($existing['seo'] ?? ['title' => $title, 'desc' => (string)($op['seo_desc'] ?? $title)]),
                    'note'        => 'Litmus 批量页面管理更新',
                ];
                if (!$existing && empty($pageIn['blocks'])) {
                    $tplRes = wf_create_from_template($pageIn['template_id'], $slug, $title);
                    if (!empty($tplRes['ok']) && is_array($tplRes['page'] ?? null)) {
                        $pageIn['blocks'] = (array)($tplRes['page']['blocks'] ?? []);
                    }
                }
                $saved = wf_save_page($pageIn);
                if (!empty($saved['ok']) && !empty($op['offer_slug']) && function_exists('wf_bind_offer_checkout')) {
                    wf_bind_offer_checkout($slug, (string)$op['offer_slug'], (string)($op['campaign_id'] ?? ''));
                }
                $res = !empty($saved['ok'])
                    ? ['ok' => true, 'slug' => $slug, 'status' => (string)($saved['page']['status'] ?? $pageIn['status']), 'version' => (int)($saved['page']['version'] ?? 1)]
                    : $saved;
            } else {
                $res = ['ok' => false, 'error' => 'websflow_unavailable'];
            }
        } elseif ($kind === 'archive_item') {
            $lib = strtolower(trim((string)($op['library'] ?? 'articles')));
            $targetId = trim((string)($op['id'] ?? ($op['slug'] ?? '')));
            if ($targetId === '') {
                $res = ['ok' => false, 'error' => 'missing_target_id'];
            } elseif ($lib === 'pages' && is_file(__DIR__ . '/../../lib/WebsFlowStudio.php')) {
                require_once __DIR__ . '/../../lib/WebsFlowStudio.php';
                $pg = wf_get_page($targetId);
                if (!$pg) {
                    $res = ['ok' => false, 'error' => 'page_not_found'];
                } else {
                    $saved = wf_save_page(array_merge($pg, ['status' => 'archived', 'note' => 'Litmus 安全归档']));
                    $res = ['ok' => !empty($saved['ok']), 'library' => 'pages', 'slug' => $targetId, 'status' => 'archived'];
                }
            } else {
                $archived = 0;
                json_update(DATA_DIR . '/articles/index.json', function (array $arts) use ($targetId, &$archived): array {
                    foreach ($arts as $i => $a) {
                        if (!is_array($a)) continue;
                        if ((string)($a['id'] ?? '') === $targetId || (string)($a['slug'] ?? '') === $targetId) {
                            $arts[$i]['status'] = 'archived';
                            $arts[$i]['updated_at'] = date('Y-m-d H:i:s');
                            $archived++;
                        }
                    }
                    return $arts;
                });
                $res = $archived > 0
                    ? ['ok' => true, 'library' => 'articles', 'id' => $targetId, 'status' => 'archived']
                    : ['ok' => false, 'error' => 'article_not_found'];
            }
        }

        if (!empty($res['ok'])) $succeeded++; else $failed++;
        $results[] = array_merge(['index' => $idx, 'op' => $kind], $res);
    }

    litmus_record_sync('batch', [
        'device'    => $device,
        'title'     => "三库批量操作 {$succeeded}/" . count($ops) . " 成功",
        'total'     => count($ops),
        'succeeded' => $succeeded,
        'failed'    => $failed,
    ]);

    return [
        'ok'        => $failed === 0,
        'total'     => count($ops),
        'succeeded' => $succeeded,
        'failed'    => $failed,
        'results'   => $results,
    ];
}

PluginSystem::register_admin_menu([
    'id'    => $PID,
    'label' => '鹿蕊知识协同',
    'area'  => 'studio',
    'group' => '桌面连接器',
    'badge' => 'Studio',
    'sort'  => 20,
]);

CapabilityProvider::register('knowledge_sync', $PID, function (string $action, array $payload): array {
    if ($action === 'pull') return ['ok' => true, 'data' => litmus_pull_bundle((string)($payload['since'] ?? ''))];
    if ($action === 'push') return litmus_push_note($payload, (string)($payload['device'] ?? 'Litmus'));
    return ['fallback' => true, 'error' => '非鹿蕊知识动作: ' . $action];
}, 45);

// ① 桌面端拿 60 秒一次性配对码兑换持久 PAT Token
PluginSystem::register_api_route($PID, 'POST', 'pair/redeem', function (array $req) use ($PID) {
    $code = trim((string)($req['body']['code'] ?? ''));
    $device = trim((string)($req['body']['device'] ?? 'Litmus Desktop'));
    $res = FamilyBridge::redeemPairingCode($PID, $code, $device);
    if (empty($res['ok'])) {
        return PluginApiResponse::error((string)($res['error'] ?? '配对失败'), 401);
    }
    $siteUrl = function_exists('site_config_get') ? rtrim((string)site_config_get('site_url', ''), '/') : '';
    return PluginApiResponse::json([
        'token'      => $res['token'],
        'token_id'   => $res['token_id'] ?? '',
        'scopes'     => $res['scopes'] ?? [],
        'actor'      => $res['actor'] ?? [],
        'site_url'   => $siteUrl,
        'admin_url'  => $siteUrl . '/command',
        'api_base'   => $siteUrl . '/api',
        'mcp_url'    => $siteUrl . '/mcp-server.php',
    ]);
}, ['auth' => 'none']);

// ② 桌面端验活与拉取后台关联元数据（Bearer PAT 鉴权）
PluginSystem::register_api_route($PID, 'GET', 'status', function () use ($PID) {
    $auth = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? '');
    $pat = str_starts_with($auth, 'Bearer ') ? trim(substr($auth, 7)) : '';
    $tok = FamilyBridge::verifyClientToken($PID, $pat, 'admin.link');
    if (!$tok) return PluginApiResponse::error('无效或已撤销的 Litmus 凭据', 401);

    $siteUrl = function_exists('site_config_get') ? rtrim((string)site_config_get('site_url', ''), '/') : '';
    $siteName = function_exists('site_config_get') ? (string)site_config_get('site_name', 'OpenFlow') : 'OpenFlow';
    return PluginApiResponse::json([
        'connected' => true,
        'site_name' => $siteName,
        'site_url'  => $siteUrl,
        'admin_url' => $siteUrl . '/command',
        'device'    => $tok['device'] ?? 'Litmus',
        'actor'     => $tok['actor'] ?? [],
        'scopes'    => $tok['scopes'] ?? [],
    ]);
}, ['auth' => 'none']);

// ③ 授权双向知识协同：拉取 OpenFlow 素材/文章/剪藏（需 kb.read）
PluginSystem::register_api_route($PID, 'GET', 'knowledge/pull', function (array $req) use ($PID) {
    $auth = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? '');
    $pat = str_starts_with($auth, 'Bearer ') ? trim(substr($auth, 7)) : '';
    $tok = FamilyBridge::verifyClientToken($PID, $pat, 'kb.read');
    if (!$tok) return PluginApiResponse::error('缺少 kb.read 授权凭据', 401);

    $since = trim((string)($req['query']['since'] ?? ''));
    $projId = trim((string)($req['query']['project_id'] ?? ''));
    $bundle = litmus_pull_bundle($since, !isset($req['query']['clips']) || !empty($req['query']['clips']), $projId);
    litmus_record_sync('pull', [
        'device' => (string)($tok['device'] ?? 'Litmus'),
        'since'  => $since,
        'count'  => $bundle['count'],
        'etag'   => $bundle['etag'],
    ]);
    return PluginApiResponse::json($bundle);
}, ['auth' => 'none']);

// ④ 授权双向知识协同：推送本地鹿蕊笔记到 OpenFlow 知识库 / 草稿箱 / MFlow（需 content.draft）
PluginSystem::register_api_route($PID, 'POST', 'knowledge/push', function (array $req) use ($PID) {
    $auth = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? '');
    $pat = str_starts_with($auth, 'Bearer ') ? trim(substr($auth, 7)) : '';
    $tok = FamilyBridge::verifyClientToken($PID, $pat, 'content.draft');
    if (!$tok) return PluginApiResponse::error('缺少 content.draft 授权凭据', 401);

    $r = litmus_push_note((array)($req['body'] ?? []), (string)($tok['device'] ?? 'Litmus'));
    if (empty($r['ok'])) return PluginApiResponse::error((string)($r['error'] ?? '同步失败'), 422);
    return PluginApiResponse::json($r);
}, ['auth' => 'none']);

// ⑤ Litmus 三库统一管理列表：文章库 / 知识库 / 页面库分页检索（需 kb.read）
PluginSystem::register_api_route($PID, 'GET', 'library/list', function (array $req) use ($PID) {
    $auth = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? '');
    $pat = str_starts_with($auth, 'Bearer ') ? trim(substr($auth, 7)) : '';
    $tok = FamilyBridge::verifyClientToken($PID, $pat, 'kb.read');
    if (!$tok) return PluginApiResponse::error('缺少 kb.read 授权凭据', 401);

    $q = (array)($req['query'] ?? []);
    return PluginApiResponse::json(litmus_library_list([
        'library'    => (string)($q['library'] ?? 'all'),
        'status'     => (string)($q['status'] ?? ''),
        'project_id' => (string)($q['project_id'] ?? ''),
        'q'          => (string)($q['q'] ?? ''),
        'limit'      => (int)($q['limit'] ?? 100),
        'offset'     => (int)($q['offset'] ?? 0),
    ]));
}, ['auth' => 'none']);

// ⑥ Litmus 发文客户端入口：一键直发文章（有 content.publish 直接发布；仅 content.draft 则安全存草稿待审）
PluginSystem::register_api_route($PID, 'POST', 'articles/publish', function (array $req) use ($PID) {
    $auth = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? '');
    $pat = str_starts_with($auth, 'Bearer ') ? trim(substr($auth, 7)) : '';
    $pubTok = FamilyBridge::verifyClientToken($PID, $pat, 'content.publish');
    $tok = $pubTok ?: FamilyBridge::verifyClientToken($PID, $pat, 'content.draft');
    if (!$tok) return PluginApiResponse::error('缺少 content.publish 或 content.draft 授权凭据', 401);

    $r = litmus_publish_article((array)($req['body'] ?? []), (string)($tok['device'] ?? 'Litmus'), $pubTok !== null);
    if (empty($r['ok'])) return PluginApiResponse::error((string)($r['error'] ?? '发文失败'), 422);
    return PluginApiResponse::json($r);
}, ['auth' => 'none']);

// ⑦ Litmus 三库批量管理：单次批量操作文章库 / 知识库 / 页面库（需 library.manage 或 content.draft）
PluginSystem::register_api_route($PID, 'POST', 'library/batch', function (array $req) use ($PID) {
    $auth = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? '');
    $pat = str_starts_with($auth, 'Bearer ') ? trim(substr($auth, 7)) : '';
    $tok = FamilyBridge::verifyClientToken($PID, $pat, 'library.manage')
        ?: FamilyBridge::verifyClientToken($PID, $pat, 'content.draft');
    if (!$tok) return PluginApiResponse::error('缺少 library.manage 授权凭据', 401);

    $canPub = FamilyBridge::verifyClientToken($PID, $pat, 'content.publish') !== null;
    $ops = (array)($req['body']['operations'] ?? []);
    if (!$ops) return PluginApiResponse::error('operations 不能为空数组', 422);

    $r = litmus_library_batch($ops, (string)($tok['device'] ?? 'Litmus'), $canPub);
    return PluginApiResponse::json($r);
}, ['auth' => 'none']);

PluginSystem::register_mcp_tool(
    $PID,
    'litmus_batch_library',
    '通过 Litmus 三库批量管理引擎查询或批量操作 OpenFlow 的文章库、知识库（含项目文档）与页面库',
    [
        'type' => 'object',
        'properties' => [
            'mode'       => ['type' => 'string', 'description' => 'list | publish | batch'],
            'library'    => ['type' => 'string', 'description' => 'all | articles | knowledge | pages'],
            'q'          => ['type' => 'string'],
            'article'    => ['type' => 'object'],
            'operations' => ['type' => 'array'],
        ],
    ],
    function (array $args): array {
        $mode = strtolower(trim((string)($args['mode'] ?? 'list')));
        if ($mode === 'publish' && is_array($args['article'] ?? null)) {
            return litmus_publish_article($args['article'], 'MCP/Litmus', true);
        }
        if ($mode === 'batch' && is_array($args['operations'] ?? null)) {
            return litmus_library_batch($args['operations'], 'MCP/Litmus', true);
        }
        return litmus_library_list([
            'library' => (string)($args['library'] ?? 'all'),
            'q'       => (string)($args['q'] ?? ''),
            'limit'   => 50,
        ]);
    }
);

PluginSystem::register_mcp_tool(
    $PID,
    'litmus_sync_summary',
    '查看本地鹿蕊 Litmus 与 OpenFlow 之间的双向知识/草稿同步记录与开放素材计数',
    ['type' => 'object', 'properties' => ['limit' => ['type' => 'integer']]],
    function (array $args): array {
        $lim = max(1, min(50, (int)($args['limit'] ?? 20)));
        $bundle = litmus_pull_bundle();
        return [
            'available_pull_count' => $bundle['count'],
            'etag'                 => $bundle['etag'],
            'recent_syncs'         => array_slice(json_read(litmus_sync_log_file()), 0, $lim),
        ];
    }
);

// ③ 后台页：生成配对码 + 管理已关联设备
PluginSystem::register_admin_page($PID, function () use ($PID): void {
    $paired = null;
    $msg = '';
    $tokenFile = DATA_DIR . '/plugins/' . $PID . '/client-tokens.json';

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        csrf_verify();
        $act = (string)($_POST['act'] ?? '');
        if ($act === 'issue_pair') {
            $actor = matrix_current_actor() ?? ['actor_type' => 'admin', 'id' => 'admin', 'role' => 'admin'];
            $paired = FamilyBridge::issuePairingCode($PID, $actor, ['admin.link', 'kb.read', 'content.draft', 'content.publish', 'library.manage'], 60, 'litmus');
            $msg = '已生成 60 秒一次性配对码（含三库批量管理与一键发文权限，请立即在鹿蕊 Litmus 中打开或粘贴）。';
        } elseif ($act === 'revoke' && !empty($_POST['token_id'])) {
            $tid = (string)$_POST['token_id'];
            json_update($tokenFile, function (array $list) use ($tid): array {
                foreach ($list as $i => $t) {
                    if (is_array($t) && (string)($t['id'] ?? '') === $tid) $list[$i]['revoked'] = true;
                }
                return $list;
            });
            $msg = '已撤销该设备的关联授权。';
        }
    }

    $tokens = array_values(array_filter(json_read($tokenFile), fn($t) => is_array($t) && empty($t['revoked'])));
    $syncLogs = array_slice(json_read(litmus_sync_log_file()), 0, 20);
    ?>
    <h1>鹿蕊 Litmus · 桌面发文客户端与三库批量管理中心</h1>
    <p class="sub">通过 60 秒配对码绑定后，Litmus 即可作为 OpenFlow 的本地桌面客户端：统一浏览与批量管理<strong>文章库 / 知识库（含项目文档） / 页面库</strong>（<code>GET library/list</code>、<code>POST library/batch</code>），并支持<strong>一键发文上线</strong>（<code>POST articles/publish</code>）及画布/ProDeck/邮件管道双向协同。</p>
    <?php if ($msg): ?><?=msg('success', $msg)?><?php endif; ?>

    <div class="card">
      <h2>1. 一键生成关联配对码</h2>
      <form method="post">
        <?= csrf_field() ?>
        <input type="hidden" name="act" value="issue_pair">
        <button type="submit" class="btn btn-primary">生成 60 秒配对码</button>
      </form>
      <?php if ($paired): ?>
      <div style="margin-top:14px;padding:14px;border:1px solid var(--accent);border-radius:10px;background:var(--surface-2)">
        <div class="text-sm text-muted">配对码（60 秒内有效、用后即焚）：</div>
        <div class="mono" style="font-size:15px;font-weight:700;user-select:all;margin:6px 0"><?=htmlspecialchars($paired['code'])?></div>
        <?php if (!empty($paired['deep_link'])): ?>
        <div style="margin-top:8px">
          <a class="btn btn-primary btn-sm" href="<?=htmlspecialchars($paired['deep_link'])?>">在鹿蕊 Litmus 中打开关联 →</a>
        </div>
        <?php endif; ?>
      </div>
      <?php endif; ?>
    </div>

    <div class="card">
      <h2>2. 已关联的鹿蕊设备（<?=count($tokens)?>）</h2>
      <?php if (!$tokens): ?>
      <?=empty_state('尚未关联任何鹿蕊客户端', '点击上方「生成 60 秒配对码」，在鹿蕊客户端中一键关联当前 OpenFlow 后台。', '生成配对码', '/plugin-admin/connector-litmus')?>
      <?php else: ?>
      <table>
        <thead><tr><th>设备名称</th><th>关联账号</th><th>权限范围</th><th>绑定时间</th><th>操作</th></tr></thead>
        <tbody>
          <?php foreach ($tokens as $t): ?>
          <tr>
            <td><strong><?=htmlspecialchars((string)($t['device'] ?? 'Litmus'))?></strong></td>
            <td class="mono"><?=htmlspecialchars((string)($t['actor']['id'] ?? ''))?></td>
            <td class="mono text-sm"><?=htmlspecialchars(implode(', ', (array)($t['scopes'] ?? [])))?></td>
            <td class="text-sm text-muted"><?=htmlspecialchars((string)($t['created_at'] ?? ''))?></td>
            <td>
              <form method="post" style="display:inline" data-confirm="撤销该鹿蕊设备的关联授权？">
                <?= csrf_field() ?>
                <input type="hidden" name="act" value="revoke">
                <input type="hidden" name="token_id" value="<?=htmlspecialchars((string)($t['id'] ?? ''))?>">
                <button class="btn btn-danger btn-sm">撤销</button>
              </form>
            </td>
          </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
      <?php endif; ?>
    </div>

    <div class="card">
      <h2>3. 双向知识协同记录（<?=count($syncLogs)?>）</h2>
      <?php if (!$syncLogs): ?>
      <p class="text-sm text-muted">暂无同步记录。客户端可使用 <code>GET /api/plugin/connector-litmus/knowledge/pull</code>（<code>kb.read</code>）与 <code>POST /api/plugin/connector-litmus/knowledge/push</code>（<code>content.draft</code>）开展双向协同。</p>
      <?php else: ?>
      <table>
        <thead><tr><th>方向</th><th>设备</th><th>详情</th><th>时间</th></tr></thead>
        <tbody>
          <?php foreach ($syncLogs as $lg): ?>
          <tr>
            <td><span class="badge <?=($lg['direction'] ?? '') === 'push' ? 'badge-green' : 'badge-gray'?>"><?=($lg['direction'] ?? '') === 'push' ? 'Litmus → OpenFlow' : 'OpenFlow → Litmus'?></span></td>
            <td><?=htmlspecialchars((string)($lg['device'] ?? 'Litmus'))?></td>
            <td class="text-sm"><?=htmlspecialchars((string)($lg['title'] ?? ('拉取 ' . (int)($lg['count'] ?? 0) . ' 条 · ETag ' . (string)($lg['etag'] ?? ''))))?></td>
            <td class="text-sm text-muted"><?=htmlspecialchars((string)($lg['at'] ?? ''))?></td>
          </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
      <?php endif; ?>
    </div>
    <?php
});
