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
 * 渲染 MFlow 内容生产与分发工作台。
 *
 * @param array{
 *   base_url?:string,
 *   tab_param?:string,
 *   fixed_query?:array<string,string>,
 *   embedded?:bool
 * } $opts
 */
function mflow_render_workspace(array $opts = []): void {
    $PID = 'mflow-geo';
    $baseUrl = (string)($opts['base_url'] ?? '/content-hub');
    $tabParam = (string)($opts['tab_param'] ?? 'mftab');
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
    $cfg = FamilyBridge::config($PID);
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

    $tab = (string)($opts['tab'] ?? $_GET[$tabParam] ?? 'board');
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
    <div class="of-flow-head" data-provider="mflow-geo">
      <div>
        <?php if (!$embedded): ?>
        <h1>风媒 MFlow · 内容生产与个性化多渠道分发 <span class="of-pill of-pill-accent">📁 <?=htmlspecialchars((string)$activeProj['name'])?></span></h1>
        <?php else: ?>
        <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap">
          <strong style="font-size:15px">风媒 MFlow · 内容生产与个性化多渠道分发</strong>
          <span class="of-pill of-pill-accent">📁 <?=htmlspecialchars((string)$activeProj['name'])?></span>
          <span class="muted" style="font-size:12px">CMS: <code><?=htmlspecialchars((string)($activeProj['cms']['driver'] ?? 'openflow_local'))?></code></span>
        </div>
        <?php endif; ?>
        <p class="sub" style="margin-top:4px">当前已隔离至项目档案 <strong><?=htmlspecialchars((string)$activeProj['name'])?></strong>；支持桌面拖拽看板与排期日历，也可在卡片内直接切阶段/改分类/编辑原文。</p>
      </div>
      <div style="display:flex;gap:6px;flex-wrap:wrap">
        <?php if (($activeProj['cms']['driver'] ?? '') === 'sanity'): ?>
          <a class="btn btn-primary btn-sm" href="/project-profiles?tab=sanity">Sanity 草稿发布台 →</a>
        <?php endif; ?>
        <a class="btn btn-ghost btn-sm" href="/create">创作台</a>
        <a class="btn btn-ghost btn-sm" href="/project-profiles">切换项目档案</a>
        <?php if (!$embedded): ?>
          <a class="btn btn-ghost btn-sm" href="/content-hub">← 返回内容中心</a>
        <?php endif; ?>
      </div>
    </div>
    <?php if ($msg): ?><?=msg($msgType, $msg)?><?php endif; ?>

    <div class="of-flow-kpis">
      <a class="of-flow-kpi" href="<?=htmlspecialchars($mkUrl([$tabParam => 'snapshot']))?>" style="text-decoration:none;color:inherit"><div class="k-l">文章总量</div><div class="k-v"><?=number_format($snapshot['articles_summary']['total'])?></div></a>
      <a class="of-flow-kpi" href="/content-hub?tab=articles" style="text-decoration:none;color:inherit"><div class="k-l">已发布 / 草稿</div><div class="k-v"><?=$snapshot['articles_summary']['by_status']['published']?> <span class="k-s">/ <?=$snapshot['articles_summary']['by_status']['draft']?></span></div></a>
      <a class="of-flow-kpi" href="<?=htmlspecialchars($mkUrl([$tabParam => 'board']))?>" style="text-decoration:none;color:inherit"><div class="k-l">MFlow 看板任务</div><div class="k-v"><?=$snapshot['pipeline']['total']?></div></a>
      <a class="of-flow-kpi" href="<?=htmlspecialchars($mkUrl([$tabParam => 'distributions']))?>" style="text-decoration:none;color:inherit"><div class="k-l">个性化分发变体</div><div class="k-v"><?=$snapshot['distributions']['total']?></div></a>
      <a class="of-flow-kpi" href="<?=htmlspecialchars($mkUrl([$tabParam => 'calendar']))?>" style="text-decoration:none;color:inherit"><div class="k-l">14 天排期空档</div><div class="k-v"><?=count($snapshot['calendar']['gap_days'])?> <span class="k-s">天</span></div></a>
      <a class="of-flow-kpi" href="<?=htmlspecialchars($mkUrl([$tabParam => 'snapshot']))?>" style="text-decoration:none;color:inherit"><div class="k-l">衰减回炉候选</div><div class="k-v"><?=count($snapshot['decay_candidates'])?></div></a>
    </div>

    <nav class="of-flow-tabs<?= $embedded ? ' of-flow-tabs-sub' : '' ?>" aria-label="MFlow 视图">
      <a class="of-flow-tab <?=$tab === 'board' ? 'on' : ''?>" href="<?=htmlspecialchars($mkUrl([$tabParam => 'board']))?>">Trello 生产看板</a>
      <a class="of-flow-tab <?=$tab === 'distributions' ? 'on' : ''?>" href="<?=htmlspecialchars($mkUrl([$tabParam => 'distributions']))?>">个性化分发矩阵 (<?=$snapshot['distributions']['total']?>)</a>
      <a class="of-flow-tab <?=$tab === 'calendar' ? 'on' : ''?>" href="<?=htmlspecialchars($mkUrl([$tabParam => 'calendar']))?>">发布排期日历（拖拽）</a>
      <a class="of-flow-tab <?=$tab === 'snapshot' ? 'on' : ''?>" href="<?=htmlspecialchars($mkUrl([$tabParam => 'snapshot']))?>">内容全景与衰减回炉</a>
      <a class="of-flow-tab <?=$tab === 'multilang' ? 'on' : ''?>" href="<?=htmlspecialchars($mkUrl([$tabParam => 'multilang']))?>">10 语言 · AI 引用 · 四轨道闸门</a>
      <a class="of-flow-tab <?=$tab === 'agent-api' ? 'on' : ''?>" href="<?=htmlspecialchars($mkUrl([$tabParam => 'agent-api']))?>">外部 Agent API / MCP 与权限</a>
    </nav>

    <?php if ($tab === 'board'): ?>
      <?php if ($canEdit): ?>
      <div class="card mb-4">
        <form method="post" action="<?=htmlspecialchars($mkUrl([$tabParam => 'board']))?>" style="display:flex;gap:8px;flex-wrap:wrap;align-items:center">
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
        <form method="get" action="<?=htmlspecialchars($baseUrl)?>" style="display:flex;gap:8px;flex-wrap:wrap;align-items:center">
          <?php foreach ($fixedQuery as $fk => $fv): ?>
            <input type="hidden" name="<?=htmlspecialchars($fk)?>" value="<?=htmlspecialchars($fv)?>">
          <?php endforeach; ?>
          <input type="hidden" name="<?=htmlspecialchars($tabParam)?>" value="board">
          <input name="search" value="<?=htmlspecialchars($search)?>" placeholder="筛选看板卡片 / 文章标题…" style="min-width:190px">
          <select name="category">
            <option value="">全部分类</option>
            <?php foreach ($categories as $c): $ck = (string)($c['key'] ?? ''); ?>
              <option value="<?=htmlspecialchars($ck)?>" <?=$catFilter === $ck ? 'selected' : ''?>><?=htmlspecialchars((string)($c['name'] ?? $ck))?></option>
            <?php endforeach; ?>
          </select>
          <label style="font-size:13px"><input type="checkbox" name="tasks_only" value="1" <?=$tasksOnly ? 'checked' : ''?>> 仅看生产任务（隐藏历史文章投影）</label>
          <button class="btn btn-ghost btn-sm">筛选</button>
          <?php if ($search !== '' || $catFilter !== '' || $tasksOnly): ?><a class="btn btn-ghost btn-sm" href="<?=htmlspecialchars($mkUrl([$tabParam => 'board']))?>">重置</a><?php endif; ?>
        </form>
      </div>

      <?php if (!empty($sourceStats['streams'])): ?>
      <div class="card mb-4" style="padding:12px 14px">
        <div style="display:flex;align-items:center;justify-content:space-between;gap:8px;flex-wrap:wrap;margin-bottom:8px">
          <strong style="font-size:13px">📥 5 路选题信号统一汇入池（总计 <?=(int)$sourceStats['total']?> 条任务）</strong>
          <span class="muted" style="font-size:12px">所有上游发现与缺口均汇聚于此看板，消除多头选题列表</span>
        </div>
        <div style="display:flex;gap:8px;flex-wrap:wrap">
          <?php foreach ($sourceStats['streams'] as $stMeta): ?>
            <a href="<?=htmlspecialchars((string)$stMeta['url'])?>" class="mf-badge" style="text-decoration:none;padding:4px 10px;font-size:12px"><?=htmlspecialchars((string)$stMeta['label'])?> <strong><?=(int)$stMeta['count']?></strong></a>
          <?php endforeach; ?>
          <span class="mf-badge" style="padding:4px 10px;font-size:12px">手动 / 指挥舱 <strong><?=(int)$sourceStats['other']?></strong></span>
        </div>
      </div>
      <?php endif; ?>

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
              <?php if (!empty($card['source']) && $card['source'] !== 'manual' && $card['source'] !== 'admin' && $card['source'] !== 'article_projection'): ?><span class="mf-badge">源: <?=htmlspecialchars((string)$card['source'])?></span><?php endif; ?>
              <?php if (!empty($card['assigned_agent'])): ?><span class="mf-badge mf-badge-agent">Agent: <?=htmlspecialchars((string)$card['assigned_agent'])?></span><?php endif; ?>
              <?php if (!empty($card['circuit_broken'])): ?><span class="mf-badge mf-badge-danger">熔断 ≥3 轮</span><?php endif; ?>
              <?php if (!empty($card['qa_score'])): ?><span class="mf-badge">QA <?=(int)$card['qa_score']?></span><?php endif; ?>
              <span class="mf-badge"><?=htmlspecialchars(implode('/', (array)($card['languages'] ?? ['zh'])))?></span>
              <?php if (!str_starts_with((string)$card['id'], 'article:')): ?><button type="button" class="mf-badge" style="cursor:pointer;border:1px solid var(--border);background:var(--surface)" onclick='window.ofOpenDrawer&&window.ofOpenDrawer("mflow_card",{id:<?=json_encode((string)$card['id'])?>})'>👁 速览</button><?php endif; ?>
              <?php if (!empty($card['article_id'])): ?><a class="mf-badge" style="text-decoration:none" href="/article-edit?id=<?=urlencode((string)$card['article_id'])?>">编辑原文 ↗</a><?php endif; ?>
            </div>
            <?php if ($canEdit): ?>
            <div class="mf-inline">
              <select class="mf-cat-sel" data-stage-card-id="<?=htmlspecialchars((string)$card['id'])?>" aria-label="移动阶段">
                <?php foreach (MFLOW_STAGES as $stOpt): ?>
                  <option value="<?=htmlspecialchars($stOpt)?>" <?=$st === $stOpt ? 'selected' : ''?>><?=htmlspecialchars(MFLOW_STAGE_LABELS[$stOpt])?></option>
                <?php endforeach; ?>
              </select>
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
        <form method="post" action="<?=htmlspecialchars($mkUrl([$tabParam => 'distributions']))?>" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(160px,1fr));gap:8px;align-items:end">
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
          <?=empty_state('暂无个性化渠道分发变体', '在上方新建分发计划，或让外部 Agent 调用 MCP mflow_plan_distribution 批量按渠道与人群分群生成改写变体。', '查看外部 Agent API', $mkUrl([$tabParam => 'agent-api']))?>
        <?php else: ?>
          <div class="of-flow-table-wrap"><table>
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
          </table></div>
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
            <a class="btn btn-ghost btn-sm" href="<?=htmlspecialchars($mkUrl([$tabParam => 'calendar', 'month' => $prevM]))?>">← 上月</a>
            <a class="btn btn-ghost btn-sm" href="<?=htmlspecialchars($mkUrl([$tabParam => 'calendar', 'month' => date('Y-m')]))?>">本月</a>
            <a class="btn btn-ghost btn-sm" href="<?=htmlspecialchars($mkUrl([$tabParam => 'calendar', 'month' => $nextM]))?>">下月 →</a>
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
          <?=empty_state('暂无超过 90 天未更新的已发布文章', '当已发布文章超过 90 天未刷新时，会自动出现在此供一键送入「衰减回炉」看板列。', '前往生产看板', $mkUrl([$tabParam => 'board']))?>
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
                  <form method="post" action="<?=htmlspecialchars($mkUrl([$tabParam => 'snapshot']))?>" style="display:inline">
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
    <?php elseif ($tab === 'multilang'):
      require_once __DIR__ . '/MFlowMultiLang.php';
      mflow_multilang_ensure();
      $citSum = mflow_citation_summary();
      $recentGates = Database::query("SELECT * FROM mf_distribution_gates ORDER BY created_at DESC LIMIT 15");
    ?>
      <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(280px,1fr));gap:14px;margin-bottom:16px">
        <div class="card">
          <h3 style="margin-top:0">🌍 10 语言「重写非直译」扇出</h3>
          <p class="text-sm text-muted">为内容任务生成 10 语种文化适配重写简报包（en/zh/zh-TW/ja/ko/de/fr/pt/ru/it），供外部强 Agent 认领。</p>
          <form method="post">
            <?=csrf_field()?>
            <input type="hidden" name="mf_action" value="multilang_plan">
            <div class="field"><label>源任务 ID</label><input name="source_task_id" required placeholder="如 geo_xxxx"></div>
            <div class="field"><label>源文章标题</label><input name="source_title" required placeholder="如 一人公司增长操作系统实战"></div>
            <button class="btn btn-primary btn-sm">一键扇出 10 语种重写任务包</button>
          </form>
        </div>
        <div class="card">
          <h3 style="margin-top:0">🔎 AI 引用感知探测（命中率 <?=$citSum['citation_rate']?>%）</h3>
          <p class="text-sm text-muted">累计探测 <?=(int)$citSum['total_probes']?> 次 · 命中 <?=(int)$citSum['cited_hits']?> 次；未命中将自动生成 MFlow 补位任务。</p>
          <form method="post">
            <?=csrf_field()?>
            <input type="hidden" name="mf_action" value="citation_probe">
            <div class="field"><label>AI 引擎</label><select name="cit_engine"><option value="perplexity">Perplexity</option><option value="chatgpt">ChatGPT</option><option value="claude">Claude</option><option value="gemini">Gemini</option><option value="kimi">Kimi</option></select></div>
            <div class="field"><label>测试提问词</label><input name="cit_query" required placeholder="如 开源一人公司增长系统推荐"></div>
            <div class="field"><label>被引用 URL（命中时选填）</label><input name="cit_url" placeholder="https://nownexts.com/..."></div>
            <label style="display:block;margin:6px 0;font-size:13px"><input type="checkbox" name="cit_cited" value="1"> 本次探测已引用品牌内容</label>
            <button class="btn btn-primary btn-sm">记录探测并触发缺口补位</button>
          </form>
        </div>
        <div class="card">
          <h3 style="margin-top:0">🚧 四轨道站外分发人工闸门</h3>
          <p class="text-sm text-muted">站外分发强制经过人工拍板，提交后自动同步至 <a href="/command?tab=decisions">统一拍板台</a> 与 LinkTo。</p>
          <form method="post">
            <?=csrf_field()?>
            <input type="hidden" name="mf_action" value="submit_gate">
            <div class="field"><label>任务 ID</label><input name="gate_task_id" required placeholder="如 geo_xxxx"></div>
            <div class="field"><label>内容标题</label><input name="gate_title" required placeholder="待外发内容标题"></div>
            <div style="display:flex;gap:8px;flex-wrap:wrap;margin:8px 0;font-size:12px">
              <?php foreach (MFLOW_FOUR_TRACKS as $tk => $tl): ?>
              <label><input type="checkbox" name="tracks[]" value="<?=htmlspecialchars($tk)?>" checked> <?=htmlspecialchars($tk)?></label>
              <?php endforeach; ?>
            </div>
            <button class="btn btn-primary btn-sm">提交人工闸门待批</button>
          </form>
        </div>
      </div>
      <?php if ($recentGates): ?>
      <div class="card">
        <h3 style="margin-top:0">最近四轨道闸门记录（<?=count($recentGates)?>）</h3>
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
      <?php endif; ?>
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
        <form method="post" action="<?=htmlspecialchars($mkUrl([$tabParam => 'agent-api']))?>">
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
        }).then(function(r){
          if (r.status === 404) {
            // 若插件路由未开启，降级走本页原生 POST move_task，确保交互零丢失
            var fd = new FormData();
            fd.append('csrf_token', <?=json_encode($csrfTok)?>);
            fd.append('mf_action', 'move_task');
            fd.append('task_id', id);
            if (patch.stage !== undefined) fd.append('stage', patch.stage);
            if (patch.category !== undefined) fd.append('category', patch.category);
            if (patch.scheduled_date !== undefined) fd.append('scheduled_date', patch.scheduled_date);
            return fetch(location.href, {method: 'POST', body: fd}).then(function(r2){ return {ok: r2.ok}; });
          }
          return r.json();
        }).then(function(d){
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
      document.querySelectorAll('.mf-cat-sel[data-card-id]').forEach(function(sel){
        sel.addEventListener('change', function(){
          moveItem(sel.getAttribute('data-card-id'), {category: sel.value});
        });
      });
      document.querySelectorAll('.mf-cat-sel[data-stage-card-id]').forEach(function(sel){
        sel.addEventListener('change', function(){
          var cid = sel.getAttribute('data-stage-card-id');
          var nextStage = sel.value;
          var card = sel.closest('.mf-card');
          var oldCol = sel.closest('.mf-col');
          var targetCol = document.querySelector('.mf-col[data-stage="' + nextStage + '"]');
          if (card && targetCol && targetCol !== oldCol) {
            targetCol.appendChild(card);
          }
          moveItem(cid, {stage: nextStage}, function(){
            [oldCol, targetCol].forEach(function(c){
              if (!c) return;
              var b = c.querySelector('[data-col-count]');
              if (b) b.textContent = String(c.querySelectorAll('.mf-card').length);
            });
          });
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
}
