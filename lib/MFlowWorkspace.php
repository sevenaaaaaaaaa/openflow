<?php
declare(strict_types=1);
/**
 * MFlow 内容生产与个性化多渠道分发 — 原生内嵌工作台
 *
 * 直接融合在「内容中心」（/content-hub，默认入口）与「内容生产」流程中，
 * 同时兼容 /plugin-admin/mflow-geo 独立访问（复用同一渲染函数，零重复代码）。
 */

require_once __DIR__ . '/FamilyBridge.php';
require_once __DIR__ . '/MFlowFactory.php';
require_once __DIR__ . '/ProjectProfiles.php';
require_once __DIR__ . '/SanityBridge.php';

if (!function_exists('mflow_workspace_can_edit')) {
    function mflow_workspace_can_edit(): bool {
        if (function_exists('mflow_can_collaborate')) {
            return mflow_can_collaborate();
        }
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
}

/**
 * 处理 MFlow 工作台 POST 表单动作（写操作统一 PRG + flash，错误原地提示）。
 *
 * @return array{msg:string,type:string}
 */
function mflow_handle_post(): array {
    $PID = 'mflow-geo';
    $canEdit = mflow_workspace_can_edit();
    $isAdmin = (string)($_SESSION['admin_role'] ?? '') === 'admin';
    $msg = '';
    $msgType = 'success';

    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['mf_action'])) {
        csrf_verify();
        $act = (string)$_POST['mf_action'];
        if ($act === 'add_topic' && $canEdit) {
            $payload = [
                'title'          => (string)($_POST['title'] ?? ''),
                'category'       => (string)($_POST['category'] ?? ''),
                'scheduled_date' => (string)($_POST['scheduled_date'] ?? ''),
                'priority'       => (string)($_POST['priority'] ?? 'normal'),
                'url'            => (string)($_POST['url'] ?? ''),
                'excerpt'        => (string)($_POST['excerpt'] ?? ''),
                'source'         => 'admin',
            ];
            $r = function_exists('mflow_enqueue_topic')
                ? mflow_enqueue_topic($payload)
                : mflow_task_upsert($payload);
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
                'task_id'             => (string)($_POST['task_id'] ?? ''),
                'channel'             => (string)($_POST['channel'] ?? 'wechat'),
                'audience_segment'    => (string)($_POST['audience_segment'] ?? 'all'),
                'audience_segment_id' => (string)($_POST['audience_segment_id'] ?? ''),
                'tone'                => (string)($_POST['tone'] ?? ''),
                'headline'            => (string)($_POST['headline'] ?? ''),
                'cta'                 => (string)($_POST['cta'] ?? ''),
                'scheduled_date'      => (string)($_POST['scheduled_date'] ?? ''),
                'status'              => (string)($_POST['status'] ?? 'planned'),
            ], 'user:' . (string)($_SESSION['admin_user'] ?? 'editor'));
            $msgType = !empty($r['ok']) ? 'success' : 'error';
            $msg = !empty($r['ok']) ? '已创建个性化渠道分发计划（自动生成归因 UTM）。' : ('创建失败：' . (string)($r['error'] ?? ''));
        } elseif ($act === 'sync_dist_metrics' && $canEdit) {
            $sr = function_exists('mflow_distribution_sync_metrics') ? mflow_distribution_sync_metrics() : ['ok' => false];
            $msgType = !empty($sr['ok']) ? 'success' : 'error';
            $msg = !empty($sr['ok'])
                ? ('已回流分发效果：扫描 ' . (int)($sr['scanned'] ?? 0) . ' 条，更新 ' . (int)($sr['updated'] ?? 0) . ' 条。')
                : '同步分发效果失败。';
        } elseif ($act === 'move_task' && $canEdit) {
            $tid = trim((string)($_POST['task_id'] ?? ''));
            $patch = [];
            if (isset($_POST['stage']) && $_POST['stage'] !== '') $patch['stage'] = (string)$_POST['stage'];
            if (isset($_POST['category'])) $patch['category'] = (string)$_POST['category'];
            if (isset($_POST['scheduled_date'])) $patch['scheduled_date'] = (string)$_POST['scheduled_date'];
            $r = mflow_task_move($tid, $patch);
            $msgType = !empty($r['ok']) ? 'success' : 'error';
            $msg = !empty($r['ok']) ? '看板卡片已更新。' : ('更新失败：' . (string)($r['error'] ?? ''));
        } elseif ($act === 'multilang_plan' && $canEdit) {
            require_once __DIR__ . '/MFlowMultiLang.php';
            $r = mflow_multilang_plan(trim((string)($_POST['source_task_id'] ?? '')), trim((string)($_POST['source_title'] ?? '')));
            $msgType = !empty($r['ok']) ? 'success' : 'error';
            $msg = !empty($r['ok']) ? ('已生成 ' . (int)$r['language_count'] . ' 语种非直译重写任务包。') : ('生成失败：' . (string)($r['error'] ?? ''));
        } elseif ($act === 'citation_probe' && $canEdit) {
            require_once __DIR__ . '/MFlowMultiLang.php';
            $r = mflow_citation_record([
                'engine'    => (string)($_POST['cit_engine'] ?? 'perplexity'),
                'query'     => (string)($_POST['cit_query'] ?? ''),
                'cited'     => !empty($_POST['cit_cited']),
                'cited_url' => (string)($_POST['cit_url'] ?? ''),
            ]);
            $msgType = !empty($r['ok']) ? 'success' : 'error';
            $msg = !empty($r['ok'])
                ? (!empty($r['rework_task_id']) ? 'AI 引用未命中，已自动生成 MFlow 补位任务：' . $r['rework_task_id'] : 'AI 引用探测记录已入库。')
                : ('记录失败：' . (string)($r['error'] ?? ''));
        } elseif ($act === 'submit_gate' && $canEdit) {
            require_once __DIR__ . '/MFlowMultiLang.php';
            $tracks = is_array($_POST['tracks'] ?? null) ? $_POST['tracks'] : ['owned_site'];
            $r = mflow_four_track_gate_submit(trim((string)($_POST['gate_task_id'] ?? '')), $tracks, ['title' => trim((string)($_POST['gate_title'] ?? ''))]);
            $msgType = !empty($r['ok']) ? 'success' : 'error';
            $msg = !empty($r['ok']) ? '已提交四轨道人工闸门（同步推送至统一拍板台与 LinkTo）：' . (string)$r['gate_id'] : ('提交失败：' . (string)($r['error'] ?? ''));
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

    if (function_exists('admin_workspace_prg')) {
        admin_workspace_prg($msgType, $msg);
    }

    return ['msg' => $msg, 'type' => $msgType];
}

/**
 * 渲染 MFlow 内容生产与分发工作台。
 *
 * @param array{
 *   base_url?:string,
 *   tab_param?:string,
 *   fixed_query?:array<string,string>,
 *   embedded?:bool,
 *   post_result?:array{msg:string,type:string}
 * } $opts
 */
function mflow_render_workspace(array $opts = []): void {
    $PID = 'mflow-geo';
    $baseUrl = (string)($opts['base_url'] ?? '/content-hub');
    // D1：嵌套页签统一为 sub；历史 mftab 参数永久作为别名兼容
    $tabParam = (string)($opts['tab_param'] ?? 'sub');
    $fixedQuery = is_array($opts['fixed_query'] ?? null) ? $opts['fixed_query'] : [];
    $embedded = (bool)($opts['embedded'] ?? true);

    $mkUrl = static function (array $params = []) use ($baseUrl, $fixedQuery): string {
        $q = array_merge($fixedQuery, $params);
        $q = array_filter($q, static fn($v) => $v !== '' && $v !== null);
        if (!$q) return $baseUrl;
        $sep = str_contains($baseUrl, '?') ? '&' : '?';
        return $baseUrl . $sep . http_build_query($q);
    };

    $canEdit = mflow_workspace_can_edit();
    $isAdmin = (string)($_SESSION['admin_role'] ?? '') === 'admin';
    $postRes = is_array($opts['post_result'] ?? null) ? $opts['post_result'] : mflow_handle_post();
    $msg = (string)($postRes['msg'] ?? '');
    $msgType = (string)($postRes['type'] ?? 'success');
    $cfg = FamilyBridge::config($PID);

    $rawTab = $opts['tab'] ?? $_GET[$tabParam] ?? null;
    if (($rawTab === null || $rawTab === '') && $tabParam === 'sub' && isset($_GET['mftab'])) {
        $rawTab = $_GET['mftab'];
    }
    $tab = (string)($rawTab ?? 'board');
    if (!in_array($tab, ['board', 'distributions', 'calendar', 'snapshot', 'multilang', 'agent-api'], true)) {
        $tab = 'board';
    }
    $catFilter = (string)($_GET['category'] ?? '');
    $search = trim((string)($_GET['search'] ?? ''));
    $tasksOnly = !empty($_GET['tasks_only']);
    $categories = mflow_read_categories();
    $snapshot = mflow_content_snapshot();
    $sourceStats = function_exists('mflow_topic_source_stats') ? mflow_topic_source_stats() : ['total' => 0, 'streams' => [], 'other' => 0];
    $boardCols = $tab === 'board' ? mflow_board_columns(['category' => $catFilter, 'search' => $search, 'tasks_only' => $tasksOnly]) : [];
    $calMonth = (string)($_GET['month'] ?? date('Y-m'));
    $calendar = $tab === 'calendar' ? mflow_calendar_month($calMonth) : null;
    $distList = $tab === 'distributions' ? mflow_distribution_list([], 100) : [];
    $distTasks = $tab === 'distributions' ? mflow_task_list([], 100) : [];
    $csrfTok = function_exists('csrf_token') ? csrf_token() : '';
    $allowedRoles = is_array($cfg['collaborator_roles'] ?? null) ? $cfg['collaborator_roles'] : ['admin', 'marketing', 'editor'];
    $allRoles = function_exists('role_perms') ? array_keys(role_perms()) : ['admin', 'marketing', 'editor'];
    $activeProj = project_profile_active();
    ?>
    <div class="of-flow-head<?= $embedded ? ' mf-head-compact' : '' ?>" data-provider="mflow-geo">
      <?php if (!$embedded): ?>
      <div>
        <h1>风媒 MFlow · 内容生产与个性化多渠道分发 <span class="of-pill of-pill-accent">📁 <?=htmlspecialchars((string)$activeProj['name'])?></span></h1>
        <div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap;margin-top:5px">
          <span class="of-pill of-pill-ok">已隔离至项目档案</span>
          <?php if (function_exists('admin_help')): ?><?=admin_help('MFlow 工作区说明', '当前已隔离至项目档案 ' . (string)$activeProj['name'] . '；支持桌面拖拽看板与排期日历，也可在卡片内直接切阶段 / 改分类 / 编辑原文。')?><?php endif; ?>
        </div>
      </div>
      <div style="display:flex;gap:6px;flex-wrap:wrap">
        <?php if (($activeProj['cms']['driver'] ?? '') === 'sanity' && has_perm('settings')): ?>
          <a class="btn btn-primary btn-sm" href="/project-profiles?tab=sanity">Sanity 草稿发布台 →</a>
        <?php endif; ?>
        <?php if (has_any_perm(['articles', 'content-hub', 'settings'])): ?><a class="btn btn-ghost btn-sm" href="/create">创作台</a><?php endif; ?>
        <?php if (has_perm('settings')): ?><a class="btn btn-ghost btn-sm" href="/project-profiles">切换项目档案</a><?php endif; ?>
        <?php if (has_any_perm(['content-hub', 'landing', 'pages', 'settings'])): ?><a class="btn btn-ghost btn-sm" href="/content-hub">← 返回内容中心</a><?php endif; ?>
      </div>
      <?php else: ?>
      <div class="mf-head-meta">
        <span class="of-pill of-pill-accent">📁 <?=htmlspecialchars((string)$activeProj['name'])?></span>
        <span class="of-pill of-pill-ok">已隔离至项目档案</span>
        <span class="muted mf-head-cms">CMS: <code><?=htmlspecialchars((string)($activeProj['cms']['driver'] ?? 'openflow_local'))?></code></span>
        <?php if (function_exists('admin_help')): ?><?=admin_help('MFlow 工作区说明', '当前已隔离至项目档案 ' . (string)$activeProj['name'] . '；支持桌面拖拽看板与排期日历，也可在卡片内直接切阶段 / 改分类 / 编辑原文。')?><?php endif; ?>
      </div>
      <div class="mf-head-actions">
        <?php if (($activeProj['cms']['driver'] ?? '') === 'sanity' && has_perm('settings')): ?>
          <a class="btn btn-primary btn-sm" href="/project-profiles?tab=sanity">Sanity 草稿发布台 →</a>
        <?php endif; ?>
        <?php if (has_perm('settings')): ?><a class="btn btn-ghost btn-sm" href="/project-profiles">切换项目档案</a><?php endif; ?>
      </div>
      <?php endif; ?>
    </div>
    <?php if ($msg): ?><?=msg($msgType, $msg)?><?php endif; ?>

    <div class="of-flow-kpis mf-kpi-strip">
      <a class="of-flow-kpi" href="<?=htmlspecialchars($mkUrl([$tabParam => 'snapshot']))?>" style="text-decoration:none;color:inherit"><div class="k-l">文章总量</div><div class="k-v"><?=number_format($snapshot['articles_summary']['total'])?></div></a>
      <a class="of-flow-kpi" href="/content-hub?tab=articles" style="text-decoration:none;color:inherit"><div class="k-l">已发布 / 草稿</div><div class="k-v"><?=$snapshot['articles_summary']['by_status']['published']?> <span class="k-s">/ <?=$snapshot['articles_summary']['by_status']['draft']?></span></div></a>
      <a class="of-flow-kpi" href="<?=htmlspecialchars($mkUrl([$tabParam => 'board']))?>" style="text-decoration:none;color:inherit"><div class="k-l">MFlow 看板任务</div><div class="k-v"><?=$snapshot['pipeline']['total']?></div></a>
      <a class="of-flow-kpi" href="<?=htmlspecialchars($mkUrl([$tabParam => 'distributions']))?>" style="text-decoration:none;color:inherit"><div class="k-l">个性化分发变体</div><div class="k-v"><?=$snapshot['distributions']['total']?></div></a>
      <a class="of-flow-kpi" href="<?=htmlspecialchars($mkUrl([$tabParam => 'calendar']))?>" style="text-decoration:none;color:inherit"><div class="k-l">14 天排期空档</div><div class="k-v"><?=count($snapshot['calendar']['gap_days'])?> <span class="k-s">天</span></div></a>
      <a class="of-flow-kpi" href="<?=htmlspecialchars($mkUrl([$tabParam => 'snapshot']))?>" style="text-decoration:none;color:inherit"><div class="k-l">衰减回炉候选</div><div class="k-v"><?=count($snapshot['decay_candidates'])?></div></a>
    </div>

    <nav class="of-flow-tabs<?= $embedded ? ' of-flow-tabs-sub' : '' ?>" aria-label="MFlow 视图">
      <a class="of-flow-tab <?=$tab === 'board' ? 'on' : ''?>" href="<?=htmlspecialchars($mkUrl([$tabParam => 'board']))?>">生产看板</a>
      <a class="of-flow-tab <?=$tab === 'distributions' ? 'on' : ''?>" href="<?=htmlspecialchars($mkUrl([$tabParam => 'distributions']))?>">分发矩阵 (<?=$snapshot['distributions']['total']?>)</a>
      <a class="of-flow-tab <?=$tab === 'calendar' ? 'on' : ''?>" href="<?=htmlspecialchars($mkUrl([$tabParam => 'calendar']))?>">MFlow 选题排期</a>
      <a class="of-flow-tab <?=$tab === 'snapshot' ? 'on' : ''?>" href="<?=htmlspecialchars($mkUrl([$tabParam => 'snapshot']))?>">全景与回炉</a>
      <a class="of-flow-tab <?=$tab === 'multilang' ? 'on' : ''?>" href="<?=htmlspecialchars($mkUrl([$tabParam => 'multilang']))?>">多语言 / 引用 / 闸门</a>
      <a class="of-flow-tab <?=$tab === 'agent-api' ? 'on' : ''?>" href="<?=htmlspecialchars($mkUrl([$tabParam => 'agent-api']))?>">Agent API / 权限</a>
    </nav>

    <?php if ($tab === 'board'): ?>
      <div class="card mf-board-toolbar">
        <form method="get" action="<?=htmlspecialchars($baseUrl)?>" class="mf-toolbar-form">
          <?php foreach ($fixedQuery as $fk => $fv): ?>
            <input type="hidden" name="<?=htmlspecialchars($fk)?>" value="<?=htmlspecialchars($fv)?>">
          <?php endforeach; ?>
          <input type="hidden" name="<?=htmlspecialchars($tabParam)?>" value="board">
          <input class="mf-toolbar-search" name="search" value="<?=htmlspecialchars($search)?>" placeholder="搜索卡片 / 标题…" aria-label="搜索看板卡片或文章标题">
          <select name="category" aria-label="按分类筛选">
            <option value="">全部分类</option>
            <?php foreach ($categories as $c): $ck = (string)($c['key'] ?? ''); ?>
              <option value="<?=htmlspecialchars($ck)?>" <?=$catFilter === $ck ? 'selected' : ''?>><?=htmlspecialchars((string)($c['name'] ?? $ck))?></option>
            <?php endforeach; ?>
          </select>
          <label class="mf-check"><input type="checkbox" name="tasks_only" value="1" <?=$tasksOnly ? 'checked' : ''?>> 仅看生产任务</label>
          <button class="btn btn-ghost btn-sm">筛选</button>
          <?php if ($search !== '' || $catFilter !== '' || $tasksOnly): ?><a class="btn btn-ghost btn-sm" href="<?=htmlspecialchars($mkUrl([$tabParam => 'board']))?>">重置</a><?php endif; ?>
        </form>
        <?php if ($canEdit): ?>
        <details class="mf-quick-add">
          <summary class="btn btn-primary btn-sm">＋ 快速新建</summary>
          <div class="mf-quick-add-panel">
            <form method="post" action="<?=htmlspecialchars($mkUrl([$tabParam => 'board']))?>" class="of-field-row">
              <?=csrf_field()?>
              <input type="hidden" name="mf_action" value="add_topic">
              <div class="field mf-field-wide"><label>选题标题</label><input name="title" required placeholder="快速新建选题，可由外部 Agent 认领或拖拽排期"></div>
              <div class="field"><label>分类</label>
                <select name="category">
                  <option value="">选择分类</option>
                  <?php foreach ($categories as $c): ?>
                    <option value="<?=htmlspecialchars((string)($c['key'] ?? ''))?>"><?=htmlspecialchars((string)($c['name'] ?? $c['key'] ?? ''))?></option>
                  <?php endforeach; ?>
                </select>
              </div>
              <div class="field"><label>计划发布日</label><input type="date" name="scheduled_date"></div>
              <div class="field"><label>优先级</label><select name="priority"><option value="normal">普通</option><option value="high">高优</option><option value="low">低优</option></select></div>
              <div class="field mf-field-action"><button class="btn btn-primary btn-sm">+ 加入看板</button></div>
            </form>
          </div>
        </details>
        <?php endif; ?>
      </div>

      <div class="mf-board-head">
        <div class="mf-board-tools">
          <div class="mf-view-switch" role="group" aria-label="看板显示范围">
            <button type="button" class="btn btn-ghost btn-sm on" data-mf-board-view="active" aria-pressed="true">进行中 4 列</button>
            <button type="button" class="btn btn-ghost btn-sm" data-mf-board-view="all" aria-pressed="false">全部 6 列</button>
          </div>
          <?php if (!empty($sourceStats['streams'])): ?>
          <details class="card mf-source-pool">
            <summary>
              <strong>📥 5 路选题信号统一汇入池</strong>
              <span class="mf-badge"><?=(int)$sourceStats['total']?> 条</span>
            </summary>
            <div class="mf-source-pop">
              <div class="mf-source-chips">
                <?php foreach ($sourceStats['streams'] as $stMeta): ?>
                  <a href="<?=htmlspecialchars((string)$stMeta['url'])?>" class="mf-badge mf-chip"><?=htmlspecialchars((string)$stMeta['label'])?> <strong><?=(int)$stMeta['count']?></strong></a>
                <?php endforeach; ?>
                <span class="mf-badge mf-chip">手动 / 指挥舱 <strong><?=(int)$sourceStats['other']?></strong></span>
              </div>
              <div class="muted text-sm">所有上游发现与缺口均汇聚于此看板，消除多头选题列表</div>
            </div>
          </details>
          <?php endif; ?>
        </div>
        <span class="muted text-sm mf-scroll-hint">← 横向滑动查看更多列 →</span>
      </div>

      <div class="mf-board-wrap">
        <div class="mf-board" data-mf-board data-view="active" data-can-edit="<?=$canEdit ? '1' : '0'?>">
          <?php foreach (MFLOW_STAGES as $st): $items = $boardCols[$st] ?? []; ?>
          <div class="mf-col" data-stage="<?=htmlspecialchars($st)?>" data-stage-label="<?=htmlspecialchars(MFLOW_STAGE_LABELS[$st])?>">
            <div class="mf-col-head">
              <span><?=htmlspecialchars(MFLOW_STAGE_LABELS[$st])?></span>
              <span class="mf-badge" data-col-count><?=count($items)?></span>
            </div>
            <div class="mf-col-empty" <?=count($items) > 0 ? 'hidden' : ''?>>暂无卡片</div>
            <?php foreach ($items as $card):
              $metaBadges = [];
              $cardType = (string)($card['content_type'] ?? 'article');
              $typeLabel = $cardType !== 'article' ? (string)((mflow_object_types()[$cardType]['label'] ?? $cardType)) : '';
              $cardObj = ($cardType !== 'article' || !empty($card['object_id'])) ? mflow_task_object($card) : null;
              if ($typeLabel !== '') array_unshift($metaBadges, ['text' => $typeLabel, 'class' => '']);
              if (!empty($card['source']) && $card['source'] !== 'manual' && $card['source'] !== 'admin' && $card['source'] !== 'article_projection') {
                  $metaBadges[] = ['text' => '源: ' . (string)$card['source'], 'class' => ''];
              }
              if (!empty($card['assigned_agent'])) $metaBadges[] = ['text' => 'Agent: ' . (string)$card['assigned_agent'], 'class' => 'mf-badge-agent'];
              if (!empty($card['circuit_broken'])) $metaBadges[] = ['text' => '熔断 ≥3 轮', 'class' => 'mf-badge-danger'];
              if (!empty($card['qa_score'])) $metaBadges[] = ['text' => 'QA ' . (int)$card['qa_score'], 'class' => ''];
              $metaBadges[] = ['text' => implode('/', (array)($card['languages'] ?? ['zh'])), 'class' => ''];
              $shownBadges = array_slice($metaBadges, 0, 2);
              $extraCount = max(0, count($metaBadges) - 2);
              $extraTitle = $extraCount > 0 ? implode(' · ', array_map(static fn($b) => $b['text'], array_slice($metaBadges, 2))) : '';
            ?>
            <div class="mf-card" data-card-id="<?=htmlspecialchars((string)$card['id'])?>" data-card-stage="<?=htmlspecialchars($st)?>" data-card-category="<?=htmlspecialchars((string)($card['category'] ?? ''))?>">
              <div class="mf-card-top">
                <?php if ($canEdit): ?><span class="of-drag-handle" data-mf-drag-handle draggable="true" tabindex="0" role="button" aria-label="拖拽卡片：<?=htmlspecialchars((string)$card['title'])?>" title="拖拽更换阶段">⋮⋮</span><?php endif; ?>
                <div class="mf-card-title"><?=htmlspecialchars((string)$card['title'])?></div>
                <span class="mf-badge mf-stage-badge" data-mf-stage-badge><?=htmlspecialchars(MFLOW_STAGE_LABELS[$st])?></span>
              </div>
              <div class="mf-card-meta">
                <?php foreach ($shownBadges as $mb): ?><span class="mf-badge <?=htmlspecialchars($mb['class'])?>"><?=htmlspecialchars($mb['text'])?></span><?php endforeach; ?>
                <?php if ($extraCount > 0): ?><span class="mf-badge mf-badge-more" title="<?=htmlspecialchars($extraTitle)?>">+<?=$extraCount?></span><?php endif; ?>
              </div>
              <details class="mf-card-menu">
                <summary>排期 / 分类 / 操作</summary>
                <div class="mf-card-menu-body">
                  <?php if ($canEdit): ?>
                  <div class="mf-card-controls">
                    <div class="field"><label>阶段</label>
                      <select data-mf-stage aria-label="移动阶段：<?=htmlspecialchars((string)$card['title'])?>">
                        <?php foreach (MFLOW_STAGES as $stOpt): ?>
                          <option value="<?=htmlspecialchars($stOpt)?>" <?=$st === $stOpt ? 'selected' : ''?>><?=htmlspecialchars(MFLOW_STAGE_LABELS[$stOpt])?></option>
                        <?php endforeach; ?>
                      </select>
                    </div>
                    <div class="field"><label>分类</label>
                      <select data-mf-cat aria-label="修改分类：<?=htmlspecialchars((string)$card['title'])?>">
                        <option value="">未分类</option>
                        <?php foreach ($categories as $c): $ck = (string)($c['key'] ?? ''); ?>
                          <option value="<?=htmlspecialchars($ck)?>" <?=($card['category'] ?? '') === $ck ? 'selected' : ''?>><?=htmlspecialchars((string)($c['name'] ?? $ck))?></option>
                        <?php endforeach; ?>
                      </select>
                    </div>
                    <div class="field"><label>排期</label>
                      <input type="date" data-mf-date data-mf-orig="<?=htmlspecialchars((string)($card['scheduled_date'] ?? ''))?>" value="<?=htmlspecialchars((string)($card['scheduled_date'] ?? ''))?>" aria-label="排期日期：<?=htmlspecialchars((string)$card['title'])?>">
                    </div>
                  </div>
                  <?php endif; ?>
                  <div class="mf-card-actions">
                    <?php if (!str_starts_with((string)$card['id'], 'article:')): ?><button type="button" class="btn btn-ghost btn-sm" data-mf-quick-view="<?=htmlspecialchars((string)$card['id'])?>">👁 速览</button><?php endif; ?>
                    <?php if (!empty($card['article_id'])): ?><a class="btn btn-ghost btn-sm" href="/article-edit?id=<?=urlencode((string)$card['article_id'])?>">编辑原文 ↗</a><?php endif; ?>
                    <?php if ($cardType !== 'article'): ?>
                      <?php if (is_array($cardObj)): ?><a class="btn btn-ghost btn-sm" href="<?=htmlspecialchars((string)$cardObj['edit_url'])?>">打开<?=htmlspecialchars($typeLabel)?> ↗</a>
                      <?php else: ?><span class="text-sm text-muted">对象已不存在</span><?php endif; ?>
                    <?php endif; ?>
                  </div>
                </div>
              </details>
            </div>
            <?php endforeach; ?>
          </div>
          <?php endforeach; ?>
        </div>
      </div>
    <?php elseif ($tab === 'distributions'): ?>
      <div class="card mf-section-card">
        <h2>多渠道个性化覆盖矩阵</h2>
        <p class="text-sm muted">想让它自己跑就在这里按渠道 × 受众分群排期；想现在单篇发，去「内容分发」。</p>
        <div class="mf-stat-grid">
          <?php foreach (MFLOW_DIST_CHANNELS as $chKey => $chInfo): $stat = $snapshot['distributions']['by_channel'][$chKey] ?? ['total' => 0, 'published' => 0, 'ready' => 0]; ?>
            <div class="mf-stat-card">
              <div class="mf-stat-label"><?=htmlspecialchars((string)$chInfo['label'])?></div>
              <div class="mf-stat-style"><?=htmlspecialchars((string)$chInfo['style'])?></div>
              <div class="mf-stat-value"><?=(int)$stat['total']?></div>
              <div class="mf-stat-sub">待审 <?=(int)$stat['ready']?> · 已发 <?=(int)$stat['published']?></div>
            </div>
          <?php endforeach; ?>
        </div>
      </div>
      <?php if ($canEdit): ?>
      <details class="card mf-disclosure">
        <summary class="mf-disclosure-summary"><span class="btn btn-primary btn-sm">＋ 新建个性化渠道分发变体</span><span class="muted text-sm">按渠道 × UserLoop 受众分群定制</span></summary>
        <form method="post" action="<?=htmlspecialchars($mkUrl([$tabParam => 'distributions']))?>" class="of-field-row mf-disclosure-body">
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
          <?php $segOpts = function_exists('mflow_segment_options') ? mflow_segment_options() : []; ?>
          <div class="field"><label>目标受众分群（CDP 真源）</label>
            <select name="audience_segment">
              <option value="all">全部用户（不限分群）</option>
              <?php foreach ($segOpts as $so): ?>
                <option value="<?=htmlspecialchars($so['id'])?>"><?=htmlspecialchars($so['name'])?>（<?=htmlspecialchars($so['id'])?>）</option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="field"><label>渠道语气 / 切入角度</label><input name="tone" placeholder="如 实战拆解 / 老板视角"></div>
          <div class="field"><label>定制标题</label><input name="headline" placeholder="该渠道专属标题"></div>
          <div class="field"><label>错峰分发日</label><input type="date" name="scheduled_date"></div>
          <div class="field mf-field-action"><button class="btn btn-primary btn-sm">+ 加入分发矩阵</button></div>
        </form>
      </details>
      <?php endif; ?>
      <div class="card mf-section-card">
        <div class="of-row-between" style="margin-bottom:8px">
          <h2 style="margin:0">个性化分发变体清单（<?=count($distList)?>）</h2>
          <?php if ($canEdit && $distList): ?>
          <form method="post" action="<?=htmlspecialchars($mkUrl([$tabParam => 'distributions']))?>" style="margin:0">
            <?=csrf_field()?>
            <input type="hidden" name="mf_action" value="sync_dist_metrics">
            <button class="btn btn-ghost btn-sm">↻ 同步分发效果</button>
          </form>
          <?php endif; ?>
        </div>
        <?php if (!$distList): ?>
          <?=empty_state('暂无个性化渠道分发变体', '在上方新建分发计划，或让外部 Agent 调用 MCP mflow_plan_distribution 批量按渠道与人群分群生成改写变体。', '查看外部 Agent API', $mkUrl([$tabParam => 'agent-api']), '创建内容选题并分发到公众号和小红书')?>
        <?php else: ?>
          <div class="of-table-wrap"><table>
            <thead><tr><th>渠道</th><th>内容对象</th><th>受众分群 / 语气</th><th>定制标题</th><th>排期日</th><th>状态</th><th>归因 UTM / 效果</th><th>平台文案</th></tr></thead>
            <tbody>
              <?php foreach ($distList as $dl): ?>
              <?php
                $dlType = (string)($dl['content_type'] ?? 'article') ?: 'article';
                $dlTypeLabel = $dlType !== 'article' ? (string)((mflow_object_types()[$dlType]['label'] ?? $dlType)) : '';
                $dlObj = mflow_distribution_object($dl);
                $dlVariant = mflow_distribution_variant($dl);
                $dlCopy = '';
                if (is_array($dlVariant)) {
                    $dlCopy = (string)($dlVariant['title'] ?? '') . "\n\n" . (string)($dlVariant['excerpt'] ?? '') . "\n" . (string)($dlVariant['url'] ?? '');
                }
              ?>
              <tr>
                <td><strong><?=htmlspecialchars((string)(MFLOW_DIST_CHANNELS[$dl['channel']]['label'] ?? $dl['channel']))?></strong></td>
                <td>
                  <?php if (is_array($dlObj)): ?>
                    <?php if ($dlTypeLabel !== ''): ?><span class="mf-badge"><?=htmlspecialchars($dlTypeLabel)?></span> <?php endif; ?>
                    <?php if ((string)$dlObj['edit_url'] !== ''): ?><a href="<?=htmlspecialchars((string)$dlObj['edit_url'])?>"><?=htmlspecialchars(mb_substr((string)$dlObj['title'], 0, 24))?></a>
                    <?php else: ?><?=htmlspecialchars(mb_substr((string)$dlObj['title'], 0, 24))?><?php endif; ?>
                  <?php elseif ($dlTypeLabel !== ''): ?>
                    <span class="mf-badge"><?=htmlspecialchars($dlTypeLabel)?></span> <span class="text-sm text-muted">对象已不存在</span>
                  <?php else: ?>
                    <span class="text-sm text-muted">未关联对象</span>
                  <?php endif; ?>
                </td>
                <td>
                  <?php
                    $dlSeg = (string)($dl['audience_segment'] ?? 'all');
                    $dlSegId = (string)($dl['audience_segment_id'] ?? '');
                    $dlSegName = (string)($dl['audience_segment_name'] ?? '');
                  ?>
                  <?php if ($dlSeg === '' || strtolower($dlSeg) === 'all'): ?>
                    <span class="mf-badge">全部用户</span>
                  <?php elseif ($dlSegId !== ''): ?>
                    <a class="mf-badge" href="<?=htmlspecialchars(admin_url('/segments'))?>" title="CDP 分群：<?=htmlspecialchars($dlSegId)?>"><?=htmlspecialchars($dlSegName !== '' ? $dlSegName : $dlSegId)?></a>
                  <?php else: ?>
                    <code><?=htmlspecialchars($dlSeg)?></code> <span class="text-sm text-muted">（未匹配分群）</span>
                  <?php endif; ?>
                  <?=!empty($dl['tone']) ? ' · ' . htmlspecialchars((string)$dl['tone']) : ''?>
                </td>
                <td><?=htmlspecialchars((string)($dl['headline'] ?: $dl['id']))?></td>
                <td><?=htmlspecialchars((string)($dl['scheduled_date'] ?: '待定'))?></td>
                <td><span class="mf-badge"><?=htmlspecialchars((string)$dl['status'])?></span></td>
                <td>
                  <code class="mf-code-xs"><?=htmlspecialchars((string)$dl['utm_campaign'])?></code>
                  <?php
                    $dm = is_array($dl['metrics'] ?? null) ? $dl['metrics'] : [];
                    $dmParts = [];
                    if (!empty($dm['visits'])) $dmParts[] = '访问 ' . (int)$dm['visits'];
                    if (!empty($dm['opens'])) $dmParts[] = '打开 ' . (int)$dm['opens'];
                    if (!empty($dm['clicks'])) $dmParts[] = '点击 ' . (int)$dm['clicks'];
                    if (!empty($dm['leads'])) $dmParts[] = '线索 ' . (int)$dm['leads'];
                    if (!empty($dm['conversions'])) $dmParts[] = '转化 ' . (int)$dm['conversions'];
                  ?>
                  <?php if ($dmParts): ?>
                    <div class="text-sm text-muted"><?=htmlspecialchars(implode(' · ', $dmParts))?></div>
                  <?php endif; ?>
                </td>
                <td>
                  <?php if (is_array($dlVariant)): ?>
                    <button type="button" class="btn btn-ghost btn-sm" data-of-copy-text="<?=htmlspecialchars($dlCopy, ENT_QUOTES)?>">📋 复制文案</button>
                    <?php if ((string)($dlVariant['url'] ?? '') !== ''): ?><a class="btn btn-ghost btn-sm" href="<?=htmlspecialchars((string)$dlVariant['url'])?>" target="_blank" rel="noopener">查看 ↗</a><?php endif; ?>
                  <?php else: ?>
                    <span class="text-sm text-muted">无（对象缺失或该渠道无直发平台）</span>
                  <?php endif; ?>
                </td>
              </tr>
              <?php endforeach; ?>
            </tbody>
          </table></div>
        <?php endif; ?>
      </div>
    <?php elseif ($tab === 'calendar' && is_array($calendar)): ?>
      <?php
        $prevM = date('Y-m', strtotime($calendar['month'] . '-01 -1 month') ?: time());
        $nextM = date('Y-m', strtotime($calendar['month'] . '-01 +1 month') ?: time());
      ?>
      <div class="card mf-cal-card">
        <div class="mf-cal-header">
          <div class="mf-cal-title-wrap">
            <h2>MFlow 选题排期 · <?=htmlspecialchars($calendar['month'])?></h2>
            <span class="muted text-sm">拖拽卡片到目标日期改期；拖回未排期池可清空日期。</span>
          </div>
          <div class="mf-cal-nav">
            <a class="btn btn-ghost btn-sm" href="<?=htmlspecialchars($mkUrl([$tabParam => 'calendar', 'month' => $prevM]))?>">← 上月</a>
            <a class="btn btn-ghost btn-sm" href="<?=htmlspecialchars($mkUrl([$tabParam => 'calendar', 'month' => date('Y-m')]))?>">本月</a>
            <a class="btn btn-ghost btn-sm" href="<?=htmlspecialchars($mkUrl([$tabParam => 'calendar', 'month' => $nextM]))?>">下月 →</a>
          </div>
        </div>
        <div class="mf-cal-unscheduled" data-mf-unscheduled data-can-edit="<?=$canEdit ? '1' : '0'?>">
          <div class="mf-cal-pool-head">未排期池 <span class="muted text-sm">拖入日期即排期；日期卡片也可拖回这里清空日期</span></div>
          <div class="mf-cal-pool-items" data-mf-pool-items>
            <?php foreach (array_slice((array)($calendar['unscheduled'] ?? []), 0, 12) as $uCard): ?>
              <div class="mf-cal-item" data-card-id="<?=htmlspecialchars((string)$uCard['id'])?>" data-card-date="">
                <?php if ($canEdit): ?><span class="of-drag-handle" data-mf-drag-handle draggable="true" tabindex="0" role="button" aria-label="拖拽卡片：<?=htmlspecialchars((string)$uCard['title'])?>" title="拖拽排期">⋮⋮</span><?php endif; ?>
                <span class="mf-cal-item-title"><?=htmlspecialchars(mb_substr((string)$uCard['title'], 0, 28))?></span>
              </div>
            <?php endforeach; ?>
          </div>
          <div class="muted text-sm" data-mf-pool-empty <?=!empty($calendar['unscheduled']) ? 'hidden' : ''?>>未排期池为空</div>
        </div>
        <div class="mf-cal-wrap">
          <div class="mf-cal-weekdays">
            <?php foreach (['周日','周一','周二','周三','周四','周五','周六'] as $wd): ?><div class="mf-cal-weekday"><?=$wd?></div><?php endforeach; ?>
          </div>
          <div class="mf-cal-grid" data-mf-cal-grid data-can-edit="<?=$canEdit ? '1' : '0'?>">
            <?php for ($pad = 0; $pad < $calendar['first_weekday']; $pad++): ?><div class="mf-cal-pad"></div><?php endfor; ?>
            <?php foreach ($calendar['by_date'] as $dayStr => $dayCards): ?>
              <div class="mf-cal-cell <?=empty($dayCards) ? 'mf-cal-empty' : ''?>" data-date="<?=htmlspecialchars($dayStr)?>">
                <div class="mf-cal-cell-head">
                  <span class="mf-cal-day"><?=substr($dayStr, 8, 2)?></span>
                  <span class="mf-cal-empty-tag" <?=!empty($dayCards) ? 'hidden' : ''?>>空档</span>
                </div>
                <div class="mf-cal-items">
                  <?php foreach ($dayCards as $dc): ?>
                    <div class="mf-cal-item" data-card-id="<?=htmlspecialchars((string)$dc['id'])?>" data-card-date="<?=htmlspecialchars($dayStr)?>">
                      <?php if ($canEdit): ?><span class="of-drag-handle" data-mf-drag-handle draggable="true" tabindex="0" role="button" aria-label="拖拽卡片：<?=htmlspecialchars((string)$dc['title'])?>" title="拖拽改期">⋮⋮</span><?php endif; ?>
                      <span class="mf-cal-item-title"><?=htmlspecialchars(mb_substr((string)$dc['title'], 0, 24))?></span>
                      <span class="mf-cal-item-meta"><?=htmlspecialchars((string)(MFLOW_STAGE_LABELS[$dc['stage']] ?? $dc['stage']))?><?=!empty($dc['category']) ? ' · ' . htmlspecialchars((string)$dc['category']) : ''?></span>
                    </div>
                  <?php endforeach; ?>
                </div>
              </div>
            <?php endforeach; ?>
          </div>
        </div>
      </div>
    <?php elseif ($tab === 'snapshot'): ?>
      <div class="of-flow-kpis mf-kpi-grid">
        <div class="of-flow-kpi"><div class="k-l">文章总量</div><div class="k-v"><?=number_format((int)$snapshot['articles_summary']['total'])?></div></div>
        <div class="of-flow-kpi"><div class="k-l">已发布 / 草稿</div><div class="k-v"><?=(int)$snapshot['articles_summary']['by_status']['published']?> <span class="k-s">/ <?=(int)$snapshot['articles_summary']['by_status']['draft']?></span></div></div>
        <div class="of-flow-kpi"><div class="k-l">看板任务</div><div class="k-v"><?=(int)$snapshot['pipeline']['total']?></div></div>
        <div class="of-flow-kpi"><div class="k-l">分发变体</div><div class="k-v"><?=(int)$snapshot['distributions']['total']?></div></div>
      </div>
      <div class="mf-two-col">
        <div class="card mf-section-card">
          <h2>未来 14 天排期空档</h2>
          <p class="text-sm text-muted">外部 Agent 读取 <code>/api/plugin/mflow-geo/snapshot</code> 会直接拿到此清单并自动插空安排生产。</p>
          <div class="mf-chip-row">
            <?php if (empty($snapshot['calendar']['gap_days'])): ?>
              <span class="muted text-sm">未来 14 天均已排期</span>
            <?php else: ?>
              <?php foreach ($snapshot['calendar']['gap_days'] as $gd): ?><span class="mf-badge"><?=htmlspecialchars((string)$gd)?></span><?php endforeach; ?>
            <?php endif; ?>
          </div>
        </div>
        <div class="card mf-section-card">
          <h2>语种覆盖</h2>
          <p class="text-sm text-muted">文章库按语种分布，用于多语种重写与缺口判断。</p>
          <div class="mf-chip-row">
            <?php foreach ($snapshot['articles_summary']['by_lang'] as $lg => $cnt): ?><span class="mf-badge"><code><?=htmlspecialchars((string)$lg)?></code> · <?=(int)$cnt?></span><?php endforeach; ?>
          </div>
        </div>
      </div>
      <div class="card mf-section-card">
        <h2>旧文衰减回炉候选（已发布超过 90 天未更新）</h2>
        <?php if (empty($snapshot['decay_candidates'])): ?>
          <?=empty_state('暂无超过 90 天未更新的已发布文章', '当已发布文章超过 90 天未刷新时，会自动出现在此供一键送入「衰减回炉」看板列。', '前往生产看板', $mkUrl([$tabParam => 'board']))?>
        <?php else: ?>
          <div class="of-table-wrap">
          <table>
            <thead><tr><th>文章</th><th>分类 / 语种</th><th>老化</th><th>操作</th></tr></thead>
            <tbody>
              <?php foreach ($snapshot['decay_candidates'] as $dc): ?>
              <tr>
                <td><strong><?=htmlspecialchars((string)$dc['title'])?></strong><br><code class="mf-code-xs"><?=htmlspecialchars((string)$dc['slug'])?></code></td>
                <td><?=htmlspecialchars((string)($dc['category'] ?: '未分类'))?> / <code><?=htmlspecialchars((string)$dc['lang'])?></code></td>
                <td><?=(int)$dc['age_days']?> 天</td>
                <td>
                  <?php if ($canEdit): ?>
                  <form method="post" action="<?=htmlspecialchars($mkUrl([$tabParam => 'snapshot']))?>" class="mf-inline-form">
                    <?=csrf_field()?>
                    <input type="hidden" name="mf_action" value="decay_rework">
                    <input type="hidden" name="article_id" value="<?=htmlspecialchars((string)$dc['article_id'])?>">
                    <input type="hidden" name="title" value="<?=htmlspecialchars((string)$dc['title'])?>">
                    <input type="hidden" name="category" value="<?=htmlspecialchars((string)$dc['category'])?>">
                    <button class="btn btn-primary btn-sm">回炉建任务</button>
                  </form>
                  <?php endif; ?>
                </td>
              </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
          </div>
        <?php endif; ?>
      </div>
    <?php elseif ($tab === 'multilang'):
      require_once __DIR__ . '/MFlowMultiLang.php';
      mflow_multilang_ensure();
      $citSum = mflow_citation_summary();
      $recentGates = Database::query("SELECT * FROM mf_distribution_gates ORDER BY created_at DESC LIMIT 15");
    ?>
      <div class="mf-capability-grid">
        <div class="card mf-capability-card">
          <h3>🌍 10 语言「重写非直译」扇出</h3>
          <p class="mf-cap-desc">生成 10 语种文化适配重写简报包，供外部强 Agent 认领。</p>
          <form method="post" action="<?=htmlspecialchars($mkUrl([$tabParam => 'multilang']))?>" class="mf-cap-form">
            <?=csrf_field()?>
            <input type="hidden" name="mf_action" value="multilang_plan">
            <div class="field"><label>源任务 ID</label><input name="source_task_id" required placeholder="如 geo_xxxx"></div>
            <div class="field"><label>源文章标题</label><input name="source_title" required placeholder="如 一人公司增长操作系统实战"></div>
            <button class="btn btn-primary btn-sm">一键扇出 10 语种重写任务包</button>
          </form>
        </div>
        <div class="card mf-capability-card">
          <h3>🔎 AI 引用感知探测 <span class="of-pill">命中率 <?=$citSum['citation_rate']?>%</span></h3>
          <p class="mf-cap-desc">累计探测 <?=(int)$citSum['total_probes']?> 次 · 命中 <?=(int)$citSum['cited_hits']?> 次；未命中会自动生成补位任务。</p>
          <form method="post" action="<?=htmlspecialchars($mkUrl([$tabParam => 'multilang']))?>" class="mf-cap-form">
            <?=csrf_field()?>
            <input type="hidden" name="mf_action" value="citation_probe">
            <div class="of-field-row mf-cap-row">
              <div class="field"><label>AI 引擎</label><select name="cit_engine"><option value="perplexity">Perplexity</option><option value="chatgpt">ChatGPT</option><option value="claude">Claude</option><option value="gemini">Gemini</option><option value="kimi">Kimi</option></select></div>
              <div class="field"><label>被引用 URL（选填）</label><input name="cit_url" placeholder="https://nownexts.com/..."></div>
            </div>
            <div class="field"><label>测试提问词</label><input name="cit_query" required placeholder="如 开源一人公司增长系统推荐"></div>
            <label class="mf-check"><input type="checkbox" name="cit_cited" value="1"> 本次探测已引用品牌内容</label>
            <button class="btn btn-primary btn-sm">记录探测并触发缺口补位</button>
          </form>
        </div>
        <div class="card mf-capability-card">
          <h3>🚧 四轨道站外分发人工闸门</h3>
          <p class="mf-cap-desc">站外分发强制人工拍板，同步至 <a href="/command?tab=decisions">统一拍板台</a> 与 LinkTo。</p>
          <form method="post" action="<?=htmlspecialchars($mkUrl([$tabParam => 'multilang']))?>" class="mf-cap-form">
            <?=csrf_field()?>
            <input type="hidden" name="mf_action" value="submit_gate">
            <div class="field"><label>任务 ID</label><input name="gate_task_id" required placeholder="如 geo_xxxx"></div>
            <div class="field"><label>内容标题</label><input name="gate_title" required placeholder="待外发内容标题"></div>
            <details class="mf-details">
              <summary>选择分发轨道（默认全选）</summary>
              <div class="mf-track-checks">
                <?php foreach (MFLOW_FOUR_TRACKS as $tk => $tl): ?>
                <label><input type="checkbox" name="tracks[]" value="<?=htmlspecialchars($tk)?>" checked> <?=htmlspecialchars($tk)?></label>
                <?php endforeach; ?>
              </div>
            </details>
            <button class="btn btn-primary btn-sm">提交人工闸门待批</button>
          </form>
        </div>
      </div>
      <?php if ($recentGates): ?>
      <div class="card mf-section-card">
        <h3>最近四轨道闸门记录（<?=count($recentGates)?>）</h3>
        <div class="of-table-wrap">
        <table>
          <thead><tr><th>闸门 ID</th><th>任务</th><th>轨道</th><th>状态</th><th>拍板人</th></tr></thead>
          <tbody>
            <?php foreach ($recentGates as $rg): ?>
            <tr>
              <td class="mono text-sm"><?=htmlspecialchars((string)$rg['id'])?></td>
              <td><?=htmlspecialchars((string)$rg['task_id'])?></td>
              <td class="text-sm"><?=htmlspecialchars((string)$rg['tracks_json'])?></td>
              <td><span class="badge <?=($rg['status'] ?? '') === 'approved_for_publish' ? 'badge-green' : 'badge-gray'?>"><?=htmlspecialchars((string)$rg['status'])?></span></td>
              <td class="text-sm text-muted"><?=htmlspecialchars((string)($rg['decided_by'] ?: '待人工拍板'))?></td>
            </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
        </div>
      </div>
      <?php endif; ?>
    <?php else: ?>
      <div class="card mf-section-card">
        <h2>外部 Agent 接入协议（REST API + MCP）</h2>
        <p class="text-sm text-muted">通过标准接口让外部强 Agent 读取内容现状并安排生产。</p>
        <div class="of-table-wrap">
        <table>
          <thead><tr><th>接口 / MCP 工具</th><th>用途</th><th>安全边界</th></tr></thead>
          <tbody>
            <tr><td><code>GET /api/plugin/mflow-geo/snapshot</code><br>MCP: <code>mflow_content_snapshot</code></td><td>一次读取文章分布、分类、语种矩阵、14 天排期空档、衰减旧文与看板现状</td><td>只读全景</td></tr>
            <tr><td><code>POST /api/plugin/mflow-geo/queue-topic</code><br>MCP: <code>mflow_queue_topic</code></td><td>按空档投喂选题（支持分类、排期日、优先级、多语种）</td><td>幂等入队</td></tr>
            <tr><td><code>POST /api/plugin/mflow-geo/task-claim</code><br>MCP: <code>mflow_claim_task</code></td><td>外部 Agent 认领任务（自动切 <code>writing</code> 并标明 Agent 名）</td><td>防双抢 + 熔断保护</td></tr>
            <tr><td><code>POST /api/plugin/mflow-geo/draft-ingest</code><br>MCP: <code>mflow_submit_draft</code></td><td>提交多语成稿进草稿箱并关联任务</td><td>强制锁定 <code>draft</code> 闸门</td></tr>
            <tr><td><code>POST /api/plugin/mflow-geo/task-move</code><br>MCP: <code>mflow_update_task</code></td><td>改排期、改分类、推进阶段、写分发与引用快照</td><td>外部 Agent 禁止直接 publish</td></tr>
            <tr><td><code>POST /api/plugin/mflow-geo/task-qa</code><br>MCP: <code>mflow_submit_qa</code></td><td>记录每轮质检分与返修意见</td><td>≤3 轮自动熔断</td></tr>
          </tbody>
        </table>
        </div>
      </div>
      <?php if ($isAdmin): ?>
      <div class="card mf-section-card">
        <h2>外部 Agent Token 与协同角色授权</h2>
        <form method="post" action="<?=htmlspecialchars($mkUrl([$tabParam => 'agent-api']))?>" class="mf-agent-form">
          <?=csrf_field()?>
          <input type="hidden" name="mf_action" value="save_config">
          <div class="of-field-row mf-agent-fields">
            <div class="field">
              <label for="mf-api-token">外部 Agent Bearer Token（<code>Authorization: Bearer ...</code>）</label>
              <div class="mf-copy-row">
                <input id="mf-api-token" type="password" name="api_token" value="<?=htmlspecialchars((string)($cfg['api_token'] ?? ''))?>" placeholder="留空或勾选下方重新生成" class="mf-mono-input" autocomplete="off">
                <button type="button" class="btn btn-ghost btn-sm" data-of-copy-target="mf-api-token">复制</button>
              </div>
              <label class="mf-check"><input type="checkbox" name="regen_token" value="1"> 保存时重新生成随机 API Token</label>
            </div>
            <div class="field">
              <label>允许拖拽看板、修改排期与分类的后台角色（协同白名单）</label>
              <div class="mf-role-checks">
                <?php foreach ($allRoles as $rName): ?>
                  <label class="mf-check"><input type="checkbox" name="collaborator_roles[]" value="<?=htmlspecialchars((string)$rName)?>" <?=in_array((string)$rName, $allowedRoles, true) ? 'checked' : ''?> <?=$rName === 'admin' ? 'disabled checked' : ''?>> <?=htmlspecialchars((string)$rName)?></label>
                <?php endforeach; ?>
              </div>
            </div>
          </div>
          <button class="btn btn-primary btn-sm">保存配置</button>
        </form>
      </div>
      <?php endif; ?>
    <?php endif; ?>

    <div class="mf-toast" id="mf-toast" role="status" aria-live="polite"></div>
    <script>
    (function(){
      var toastEl = document.getElementById('mf-toast');
      var csrf = <?=json_encode($csrfTok)?>;
      var draggedEl = null;

      function toast(msg, isErr) {
        if (!toastEl) return;
        toastEl.textContent = msg;
        toastEl.classList.remove('ok', 'err');
        toastEl.classList.add(isErr ? 'err' : 'ok');
        toastEl.style.display = 'block';
        clearTimeout(toastEl._t);
        toastEl._t = setTimeout(function(){ toastEl.style.display = 'none'; }, 2600);
      }
      function setPending(el, on) {
        if (!el) return;
        el.classList.toggle('is-pending', !!on);
        if (on) el.setAttribute('aria-busy', 'true');
        else el.removeAttribute('aria-busy');
      }
      function moveItem(id, patch) {
        var body = Object.assign({_csrf_token: csrf}, patch, {id: id});
        return fetch('/api/plugin/mflow-geo/task-move', {
          method: 'POST',
          credentials: 'same-origin',
          headers: {'Content-Type': 'application/json', 'X-CSRF-Token': csrf},
          body: JSON.stringify(body)
        }).then(function(r){
          if (r.status === 404) {
            // 若插件路由未开启，降级走本页原生 POST move_task，确保交互零丢失
            var fd = new FormData();
            fd.append('_csrf_token', csrf);
            fd.append('mf_action', 'move_task');
            fd.append('task_id', id);
            if (patch.stage !== undefined) fd.append('stage', patch.stage);
            if (patch.category !== undefined) fd.append('category', patch.category);
            if (patch.scheduled_date !== undefined) fd.append('scheduled_date', patch.scheduled_date);
            return fetch(location.href, {method: 'POST', credentials: 'same-origin', body: fd}).then(function(r2){
              return {ok: r2.ok, data: {ok: r2.ok, error: r2.ok ? '' : '保存失败'}};
            });
          }
          return r.json().catch(function(){ return {}; }).then(function(d){
            var ok = r.ok && d && d.ok !== false && !d.error;
            return {ok: !!ok, data: d || {}};
          });
        }).then(function(res){
          if (res.ok) {
            var synced = !!(res.data && res.data.data && res.data.data.article_synced);
            toast('已保存' + (synced ? '（已同步文章）' : ''));
          } else {
            toast((res.data && (res.data.error || res.data.message)) || '保存失败', true);
          }
          return res;
        }).catch(function(){
          toast('网络请求失败，已恢复原状态', true);
          return {ok: false, data: {error: '网络请求失败'}};
        });
      }

      function syncCol(col) {
        if (!col) return;
        var cards = col.querySelectorAll('.mf-card').length;
        var count = col.querySelector('[data-col-count]');
        if (count) count.textContent = String(cards);
        var empty = col.querySelector('.mf-col-empty');
        if (empty) empty.hidden = cards > 0;
      }
      function setCardStageVisual(card, stage, label) {
        card.setAttribute('data-card-stage', stage);
        var badge = card.querySelector('[data-mf-stage-badge]');
        if (badge && label) badge.textContent = label;
        var sel = card.querySelector('[data-mf-stage]');
        if (sel && sel.value !== stage) sel.value = stage;
      }
      function restoreCard(card, oldCol, oldNext, oldStage, oldLabel) {
        if (!card || !oldCol) return;
        if (oldNext && oldNext.parentNode === oldCol) oldCol.insertBefore(card, oldNext);
        else oldCol.appendChild(card);
        setCardStageVisual(card, oldStage, oldLabel);
        syncCol(oldCol);
        var cur = card.closest('.mf-col');
        if (cur && cur !== oldCol) syncCol(cur);
      }
      function moveCardToStage(card, newStage, targetLabel) {
        if (!card) return;
        var currentStage = card.getAttribute('data-card-stage') || '';
        if (card.classList.contains('is-pending')) {
          var pendingSel = card.querySelector('[data-mf-stage]');
          if (pendingSel) pendingSel.value = currentStage;
          return;
        }
        if (!newStage || newStage === currentStage) return;
        var oldCol = card.closest('.mf-col');
        var oldNext = card.nextElementSibling;
        var badge = card.querySelector('[data-mf-stage-badge]');
        var oldLabel = badge ? badge.textContent : currentStage;
        var targetCol = document.querySelector('.mf-col[data-stage="' + newStage + '"]');
        if (!targetCol || !oldCol) {
          var revertSel = card.querySelector('[data-mf-stage]');
          if (revertSel) revertSel.value = currentStage;
          return;
        }
        var label = targetLabel || targetCol.getAttribute('data-stage-label') || newStage;
        setCardStageVisual(card, newStage, label);
        targetCol.appendChild(card);
        setPending(card, true);
        moveItem(card.getAttribute('data-card-id'), {stage: newStage}).then(function(res){
          setPending(card, false);
          if (res.ok) {
            syncCol(oldCol);
            syncCol(targetCol);
          } else {
            restoreCard(card, oldCol, oldNext, oldStage, oldLabel);
          }
        });
      }

      function syncCalendar() {
        document.querySelectorAll('.mf-cal-cell').forEach(function(cell){
          var count = cell.querySelectorAll('.mf-cal-item').length;
          cell.classList.toggle('mf-cal-empty', count === 0);
          var tag = cell.querySelector('.mf-cal-empty-tag');
          if (tag) tag.hidden = count > 0;
        });
        var pool = document.querySelector('[data-mf-unscheduled]');
        if (pool) {
          var hint = pool.querySelector('[data-mf-pool-empty]');
          if (hint) hint.hidden = pool.querySelectorAll('.mf-cal-item').length > 0;
        }
      }
      function calDropItem(item, targetParent, dateStr) {
        if (!item || !targetParent || item.classList.contains('is-pending')) return;
        var oldDate = item.getAttribute('data-card-date') || '';
        if (oldDate === dateStr) return;
        var oldParent = item.parentNode;
        var oldNext = item.nextElementSibling;
        targetParent.appendChild(item);
        item.setAttribute('data-card-date', dateStr);
        syncCalendar();
        setPending(item, true);
        moveItem(item.getAttribute('data-card-id'), {scheduled_date: dateStr}).then(function(res){
          setPending(item, false);
          if (!res.ok) {
            if (oldNext && oldNext.parentNode === oldParent) oldParent.insertBefore(item, oldNext);
            else oldParent.appendChild(item);
            item.setAttribute('data-card-date', oldDate);
            syncCalendar();
          }
        });
      }

      var MF_DRAG_SHELL = !!window.OfDrag;
      document.addEventListener('dragstart', function(e){
        if (MF_DRAG_SHELL) return;
        var handle = e.target && e.target.closest ? e.target.closest('.of-drag-handle[data-mf-drag-handle]') : null;
        if (!handle) return;
        var item = handle.closest('.mf-card, .mf-cal-item');
        if (!item || item.classList.contains('is-pending')) { e.preventDefault(); return; }
        var editScope = item.closest('[data-can-edit]');
        if (editScope && editScope.getAttribute('data-can-edit') !== '1') { e.preventDefault(); return; }
        draggedEl = item;
        item.classList.add('is-dragging');
        if (e.dataTransfer) {
          e.dataTransfer.effectAllowed = 'move';
          try { e.dataTransfer.setData('text/plain', item.getAttribute('data-card-id') || ''); } catch (err) {}
        }
      });
      document.addEventListener('dragend', function(){
        if (MF_DRAG_SHELL) return;
        if (!draggedEl) return;
        draggedEl.classList.remove('is-dragging');
        draggedEl = null;
        document.querySelectorAll('.mf-drop-over').forEach(function(el){ el.classList.remove('mf-drop-over'); });
      });
      document.addEventListener('dragover', function(e){
        if (MF_DRAG_SHELL) return;
        if (!draggedEl) return;
        if (draggedEl.classList.contains('mf-card')) {
          var col = e.target && e.target.closest ? e.target.closest('.mf-col') : null;
          if (!col || col.closest('.mf-board') !== draggedEl.closest('.mf-board')) return;
          e.preventDefault();
          document.querySelectorAll('.mf-col.mf-drop-over').forEach(function(c){ if (c !== col) c.classList.remove('mf-drop-over'); });
          col.classList.add('mf-drop-over');
        } else if (draggedEl.classList.contains('mf-cal-item')) {
          var cell = e.target && e.target.closest ? e.target.closest('.mf-cal-cell') : null;
          var pool = e.target && e.target.closest ? e.target.closest('[data-mf-unscheduled]') : null;
          if (!cell && !pool) return;
          e.preventDefault();
          var dropEl = cell || pool;
          document.querySelectorAll('.mf-drop-over').forEach(function(el){ if (el !== dropEl) el.classList.remove('mf-drop-over'); });
          dropEl.classList.add('mf-drop-over');
        }
      });
      document.addEventListener('drop', function(e){
        if (MF_DRAG_SHELL) return;
        if (!draggedEl) return;
        if (draggedEl.classList.contains('mf-card')) {
          var col = e.target && e.target.closest ? e.target.closest('.mf-col') : null;
          if (!col) return;
          e.preventDefault();
          col.classList.remove('mf-drop-over');
          if (col === draggedEl.closest('.mf-col')) return;
          moveCardToStage(draggedEl, col.getAttribute('data-stage'), col.getAttribute('data-stage-label'));
        } else if (draggedEl.classList.contains('mf-cal-item')) {
          var cell = e.target && e.target.closest ? e.target.closest('.mf-cal-cell') : null;
          var pool = e.target && e.target.closest ? e.target.closest('[data-mf-unscheduled]') : null;
          if (!cell && !pool) return;
          e.preventDefault();
          var targetParent = cell ? (cell.querySelector('[data-mf-cal-items]') || cell) : (pool.querySelector('[data-mf-pool-items]') || pool);
          calDropItem(draggedEl, targetParent, cell ? (cell.getAttribute('data-date') || '') : '');
        }
      });

      // 统一拖拽外壳（OfDrag）：接管「手柄 → 列 / 日历格」；旧监听保留作兜底
      if (MF_DRAG_SHELL) {
        window.OfDrag.create({
          itemSelector: '.mf-card, .mf-cal-item',
          handleSelector: '.of-drag-handle[data-mf-drag-handle]',
          targetsFor: function (item) {
            return item.classList.contains('mf-card') ? '.mf-col' : '.mf-cal-cell, [data-mf-unscheduled]';
          },
          draggingClass: 'is-dragging',
          overClass: 'mf-drop-over',
          canDrag: function (item) {
            if (item.classList.contains('is-pending')) return false;
            var scope = item.closest('[data-can-edit]');
            return !(scope && scope.getAttribute('data-can-edit') !== '1');
          },
          label: function (item) {
            return (item.getAttribute('data-card-title') || item.textContent || '').replace(/\s+/g, ' ').trim().slice(0, 30);
          },
          targetLabel: function (el) {
            return el.getAttribute('data-stage-label') || el.getAttribute('data-date') || '未排期';
          },
          onDrop: function (item, target) {
            if (item.classList.contains('mf-card')) {
              var col = target.closest('.mf-col') || target;
              if (col === item.closest('.mf-col')) return;
              moveCardToStage(item, col.getAttribute('data-stage'), col.getAttribute('data-stage-label'));
            } else {
              var cell = target.closest('.mf-cal-cell');
              var pool = target.closest('[data-mf-unscheduled]');
              var parent = cell ? (cell.querySelector('[data-mf-cal-items]') || cell)
                                : ((pool || target).querySelector('[data-mf-pool-items]') || pool || target);
              calDropItem(item, parent, cell ? (cell.getAttribute('data-date') || '') : '');
            }
          },
          failMessage: '移动未生效，已恢复原状'
        });
      }

      document.addEventListener('click', function(e){
        var viewBtn = e.target && e.target.closest ? e.target.closest('[data-mf-board-view]') : null;
        if (viewBtn) {
          var board = document.querySelector('[data-mf-board]');
          if (!board) return;
          var viewVal = viewBtn.getAttribute('data-mf-board-view');
          board.setAttribute('data-view', viewVal);
          document.querySelectorAll('[data-mf-board-view]').forEach(function(b){
            var on = b === viewBtn;
            b.classList.toggle('on', on);
            b.setAttribute('aria-pressed', on ? 'true' : 'false');
          });
          return;
        }
        var quick = e.target && e.target.closest ? e.target.closest('[data-mf-quick-view]') : null;
        if (quick) {
          var qid = quick.getAttribute('data-mf-quick-view') || '';
          if (qid && typeof window.ofOpenDrawer === 'function') window.ofOpenDrawer("mflow_card", {id: qid});
        }
      });

      document.addEventListener('change', function(e){
        var t = e.target;
        if (!t || !t.closest) return;
        var card = t.closest('.mf-card');
        if (!card) return;
        if (t.matches('[data-mf-stage]')) {
          var opt = t.options[t.selectedIndex];
          moveCardToStage(card, t.value, opt ? opt.textContent : '');
          return;
        }
        if (t.matches('[data-mf-cat]')) {
          var oldCat = card.getAttribute('data-card-category') || '';
          var newCat = t.value;
          if (card.classList.contains('is-pending')) { t.value = oldCat; return; }
          if (newCat === oldCat) return;
          setPending(card, true);
          moveItem(card.getAttribute('data-card-id'), {category: newCat}).then(function(res){
            setPending(card, false);
            if (res.ok) card.setAttribute('data-card-category', newCat);
            else t.value = oldCat;
          });
          return;
        }
        if (t.matches('[data-mf-date]')) {
          var oldDate = t.getAttribute('data-mf-orig') || '';
          var newDate = t.value;
          if (card.classList.contains('is-pending')) { t.value = oldDate; return; }
          if (newDate === oldDate) return;
          setPending(card, true);
          moveItem(card.getAttribute('data-card-id'), {scheduled_date: newDate}).then(function(res){
            setPending(card, false);
            if (res.ok) t.setAttribute('data-mf-orig', newDate);
            else t.value = oldDate;
          });
        }
      });
    })();
    </script>
    <?php
}
