<?php
/**
 * 营销洞察看板 — 表单/调研/NPS 数据汇总与趋势
 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/nps-lib.php';
require_once dirname(__DIR__) . '/lib/InFlowWorkspace.php';
require_login();
require_perm('settings');

$insTab = (string)($_GET['tab'] ?? 'overview');
if (!in_array($insTab, ['overview', 'feed', 'verify', 'console', 'config'], true)) {
    $insTab = 'overview';
}
$ifMetrics = inflow_cdp_metrics();
$ifPreviewInsights = $insTab === 'overview' ? insight_store_list([], 5) : [];
$ifPostMsg = '';
$ifPostType = 'success';
if ($insTab === 'overview' && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['if_act'])) {
    $pr = inflow_handle_post();
    $ifPostMsg = $pr['msg'];
    $ifPostType = $pr['type'];
    $ifMetrics = inflow_cdp_metrics();
}

$submissions = json_read(DATA_DIR . '/submissions/index.json');
$forms = json_read(DATA_DIR . '/forms/index.json');
$surveys = json_read(DATA_DIR . '/survey/surveys.json');
$npsProjects = json_read(DATA_DIR . '/nps/projects.json');

// 表单类型映射
$formMap = [];
foreach ($forms as $f) $formMap[$f['id']] = $f['title'];

// 按天统计提交趋势（近14天）
$byDay = [];
foreach ($submissions as $s) {
    $day = substr($s['created_at'] ?? '', 0, 10);
    $byDay[$day] = ($byDay[$day] ?? 0) + 1;
}
krsort($byDay);
$trendDays = array_slice($byDay, 0, 14);

// 各表单提交分布
$byForm = [];
foreach ($submissions as $s) {
    $fid = $s['form_id'] ?? '';
    $byForm[$fid] = ($byForm[$fid] ?? 0) + 1;
}

// 表单类型分布（lead/download/newsletter）
$byType = ['lead'=>0,'download'=>0,'newsletter'=>0,'other'=>0];
foreach ($submissions as $s) {
    $t = $s['type'] ?? '';
    $byType[isset($byType[$t]) ? $t : 'other']++;
}

// NPS 汇总
$npsSummary = [];
foreach ($npsProjects as $p) {
    $resp = nps_get_responses($p['id']);
    $st = nps_compute($resp);
    $npsSummary[] = ['title'=>$p['title'], 'stats'=>$st, 'status'=>$p['status'] ?? 'active'];
}

// 调研回收汇总
$surveySummary = [];
foreach ($surveys as $s) {
    $resp = json_read(DATA_DIR . '/survey/responses/' . $s['id'] . '.json');
    $surveySummary[] = ['title'=>$s['title'], 'count'=>count($resp), 'status'=>$s['status'] ?? 'draft'];
}

$totalSubs = count($submissions);
$todaySubs = count(array_filter($submissions, fn($s) => substr($s['created_at'] ?? '',0,10) === date('Y-m-d')));

admin_header('洞察中心 · CDP 与 inFlow');
?>
<style>
.metric-card{background:var(--surface);border:1px solid var(--border);border-radius:14px;padding:20px}
.metric-card .val{font-size:28px;font-weight:800;margin-top:4px}
.metric-card .lab{font-size:12px;color:var(--text-3)}
.bar-row{display:flex;align-items:center;gap:10px;margin-bottom:8px}
.bar-row .lab{width:90px;font-size:13px;color:var(--text-2);overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.bar-row .bar{flex:1;height:20px;background:var(--surface-2);border-radius:6px;overflow:hidden}
.bar-row .bar i{display:block;height:100%;background:var(--accent);border-radius:6px}
</style>
<div class="admin-layout">
  <?php admin_sidebar('insights'); ?>
  <div class="main">
    <div style="display:flex;align-items:flex-end;justify-content:space-between;gap:12px;flex-wrap:wrap">
      <div>
        <h1 style="margin-bottom:4px">洞察中心 · CDP × inFlow</h1>
        <p class="sub" style="margin-bottom:10px">以 CDP 画像、行为事件与成交真相为底座，统一整合 AI 洞察、inFlow 外部情报、14 天效果验证与反馈数据</p>
      </div>
      <div style="display:flex;gap:8px;flex-wrap:wrap">
        <a class="btn btn-ghost btn-sm" href="/cdp">CDP 数据中台 →</a>
        <a class="btn btn-ghost btn-sm" href="/ask-data">问数据</a>
      </div>
    </div>

    <nav class="of-flow-tabs" data-provider="insight-flow">
      <a class="of-flow-tab <?=$insTab === 'overview' ? 'on' : ''?>" href="/insights?tab=overview">CDP × 洞察总览</a>
      <a class="of-flow-tab <?=$insTab === 'feed' ? 'on' : ''?>" href="/insights?tab=feed">inFlow 外部情报 (<?=$ifMetrics['insights']?>)</a>
      <a class="of-flow-tab <?=$insTab === 'verify' ? 'on' : ''?>" href="/insights?tab=verify">14 天验证队列 (<?=$ifMetrics['pending_verifs']?>)</a>
      <a class="of-flow-tab <?=$insTab === 'console' ? 'on' : ''?>" href="/insights?tab=console">inFlow 控制台</a>
      <a class="of-flow-tab <?=$insTab === 'config' ? 'on' : ''?>" href="/insights?tab=config">CDP × inFlow 通道</a>
    </nav>

    <?php if ($ifPostMsg): ?><?=msg($ifPostType, $ifPostMsg)?><?php endif; ?>

    <?php if ($insTab !== 'overview'): ?>
      <?php
      inflow_render_workspace([
          'base_url'    => '/insights',
          'sub_param'   => 'tab',
          'sub'         => $insTab,
          'embedded'    => true,
          'render_tabs' => false,
      ]);
      ?>
    <?php else: ?>

    <!-- 核心指标（CDP 底座 + 营销反馈 + inFlow 情报） -->
    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:12px;margin-bottom:20px">
      <div class="metric-card"><div class="lab">CDP 画像底座</div><div class="val" style="color:var(--accent)"><?=number_format($ifMetrics['profiles'])?></div></div>
      <div class="metric-card"><div class="lab">CDP 行为事件</div><div class="val"><?=number_format($ifMetrics['events'])?></div></div>
      <div class="metric-card"><div class="lab">inFlow 情报</div><div class="val"><?=$ifMetrics['insights']?></div></div>
      <div class="metric-card"><div class="lab">待 14 天验证</div><div class="val" style="color:var(--warn)"><?=$ifMetrics['pending_verifs']?></div></div>
      <div class="metric-card"><div class="lab">表单总提交</div><div class="val"><?=$totalSubs?></div></div>
      <div class="metric-card"><div class="lab">今日提交</div><div class="val" style="color:var(--ok)"><?=$todaySubs?></div></div>
      <div class="metric-card"><div class="lab">调研 / NPS</div><div class="val"><?=count($surveys)?> <span style="font-size:14px;color:var(--text-3)">/ <?=count($npsProjects)?></span></div></div>
    </div>

    <!-- inFlow 最新情报快报（直连 CDP 底座与 14 天验证闭环） -->
    <div class="card" style="margin-bottom:16px">
      <div style="display:flex;align-items:center;justify-content:space-between;gap:10px;flex-wrap:wrap;margin-bottom:10px">
        <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap">
          <h3 style="margin:0">🔭 inFlow 外部情报快报</h3>
          <span class="badge <?=$ifMetrics['outbound_ready'] ? 'badge-green' : 'badge-gray'?>"><?=$ifMetrics['outbound_ready'] ? 'CDP 出站已连通' : '本地 CDP 模式'?></span>
        </div>
        <div style="display:flex;gap:6px">
          <a class="btn btn-ghost btn-sm" href="/insights?tab=feed">全部情报 →</a>
          <a class="btn btn-ghost btn-sm" href="/insights?tab=config">通道配置</a>
        </div>
      </div>
      <?php if (!$ifPreviewInsights): ?>
        <div class="text-sm text-muted" style="padding:10px 4px">暂无外部情报缓存。前往「<a href="/insights?tab=config">CDP × inFlow 通道</a>」配置 HMAC 密钥后，CDP 行为/订单事件与外部趋势情报将自动双向闭环。</div>
      <?php else: ?>
        <table>
          <thead><tr><th>级别</th><th>洞察标题</th><th>推荐动作</th><th>操作</th></tr></thead>
          <tbody>
            <?php foreach ($ifPreviewInsights as $ins): ?>
            <tr>
              <td><span class="badge badge-gray"><?=htmlspecialchars((string)($ins['severity'] ?? 'info'))?></span></td>
              <td><strong><?=htmlspecialchars((string)($ins['title'] ?? $ins['insight_id'] ?? ''))?></strong></td>
              <td class="text-sm"><?=htmlspecialchars((string)($ins['recommended_action'] ?? '-'))?></td>
              <td>
                <form method="post" action="/insights?tab=overview" style="display:inline">
                  <?=csrf_field()?>
                  <input type="hidden" name="if_act" value="promote">
                  <input type="hidden" name="insight_id" value="<?=htmlspecialchars((string)($ins['insight_id'] ?? ''))?>">
                  <input type="hidden" name="title" value="<?=htmlspecialchars((string)($ins['title'] ?? ''))?>">
                  <input type="hidden" name="recommended_action" value="<?=htmlspecialchars((string)($ins['recommended_action'] ?? ''))?>">
                  <input type="hidden" name="severity" value="<?=htmlspecialchars((string)($ins['severity'] ?? 'high'))?>">
                  <button class="btn btn-primary btn-sm">推入 14 天验证</button>
                </form>
              </td>
            </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      <?php endif; ?>
    </div>

    <div class="card" style="margin-bottom:16px">
      <div class="p-head"><h3>🤖 AI 洞察</h3><span class="p-sub mono">AI · 解读表单/NPS/线索</span>
        <button type="button" class="btn btn-s btn-sm" onclick="ofInsLoad(true)" style="margin-left:auto">✨ 生成洞察</button></div>
      <div class="p-body" id="ofInsight" style="min-height:64px">
        <div class="text-sm text-muted" style="padding:14px;text-align:center">点击「✨ 生成洞察」，AI 解读表单提交、NPS 与线索获取的异常与建议。</div>
      </div>
    </div>

    <div style="display:grid;grid-template-columns:1fr 1fr;gap:20px" class="insight-grid">
      <!-- 提交趋势 -->
      <div class="card">
        <h2>📈 提交趋势（近 14 天）</h2>
        <?php if (empty($trendDays)): ?>
        <div class="empty" style="padding:32px"><?=empty_state('暂无数据', '数据来自埋点事件与订单，自动统计，无需手工导入。')?></div>
        <?php else: $max = max($trendDays) ?: 1; ?>
        <div style="display:flex;align-items:flex-end;gap:6px;height:120px">
          <?php foreach ($trendDays as $day => $cnt): ?>
          <div style="flex:1;display:flex;flex-direction:column;align-items:center;gap:3px">
            <span style="font-size:10px;color:var(--text-3)"><?=$cnt?></span>
            <div style="width:100%;height:<?=max(3, round($cnt/$max*100))?>px;background:<?=$cnt>0?'#2e6b4f':'#e5e3da'?>;border-radius:3px"></div>
            <span style="font-size:9px;color:var(--text-3)"><?=substr($day,5)?></span>
          </div>
          <?php endforeach; ?>
        </div>
        <?php endif; ?>
      </div>

      <!-- 表单类型分布 -->
      <div class="card">
        <h2>🧩 提交类型分布</h2>
        <?php $typeTotal = array_sum($byType); if ($typeTotal === 0): ?>
        <div class="empty" style="padding:32px"><?=empty_state('暂无数据', '数据来自埋点事件与订单，自动统计，无需手工导入。')?></div>
        <?php else: ?>
        <?php foreach ($byType as $t => $cnt): if ($cnt === 0) continue; $pct = round($cnt/$typeTotal*100); ?>
        <div class="bar-row">
          <div class="lab"><?=['lead'=>'预约线索','download'=>'资料下载','newsletter'=>'订阅','other'=>'其他'][$t]?></div>
          <div class="bar"><i style="width:<?=$pct?>%"></i></div>
          <span style="font-size:12px;color:var(--text-2);width:60px"><?=$cnt?> (<?=$pct?>%)</span>
        </div>
        <?php endforeach; ?>
        <?php endif; ?>
      </div>
    </div>

    <!-- 各表单提交 -->
    <div class="card">
      <h2>📋 各表单提交量</h2>
      <?php if (empty($byForm)): ?><div class="empty" style="padding:24px"><?=empty_state('暂无数据', '数据来自埋点事件与订单，自动统计，无需手工导入。')?></div>
      <?php else: $maxForm = max($byForm) ?: 1; ?>
      <?php foreach ($byForm as $fid => $cnt): ?>
      <div class="bar-row">
        <div class="lab"><?=htmlspecialchars($formMap[$fid] ?? $fid)?></div>
        <div class="bar"><i style="width:<?=round($cnt/$maxForm*100)?>%"></i></div>
        <span style="font-size:12px;color:var(--text-2);width:50px"><?=$cnt?></span>
      </div>
      <?php endforeach; ?>
      <?php endif; ?>
    </div>

    <!-- NPS 总览 -->
    <div class="card" style="padding:0;overflow:auto">
      <h2 style="padding:20px 20px 0">📈 NPS 项目总览</h2>
      <table>
        <thead><tr><th>项目</th><th>状态</th><th>回收</th><th>NPS</th><th>推荐者</th><th>被动者</th><th>贬损者</th></tr></thead>
        <tbody>
          <?php if (empty($npsSummary)): ?><tr><td colspan="7" class="empty"><?=empty_state('暂无数据', '数据来自埋点事件与订单，自动统计，无需手工导入。')?></td></tr><?php endif; ?>
          <?php foreach ($npsSummary as $n): ?>
          <tr>
            <td><strong><?=htmlspecialchars($n['title'])?></strong></td>
            <td><span class="badge <?=($n['status']??'')==='active'?'badge-green':'badge-gray'?>"><?=$n['status']??'active'?></span></td>
            <td><?=$n['stats']['total']?></td>
            <td><strong style="color:<?=$n['stats']['nps']!==null && $n['stats']['nps']>=0?'var(--ok)':'var(--danger)'?>"><?=$n['stats']['nps'] ?? '—'?></strong></td>
            <td><?=$n['stats']['promoters']?></td>
            <td><?=$n['stats']['passives']?></td>
            <td><?=$n['stats']['detractors']?></td>
          </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>

    <!-- 调研回收 -->
    <div class="card" style="padding:0;overflow:auto">
      <h2 style="padding:20px 20px 0">🗂️ 调研回收总览</h2>
      <table>
        <thead><tr><th>调研</th><th>状态</th><th>回收数</th><th>操作</th></tr></thead>
        <tbody>
          <?php if (empty($surveySummary)): ?><tr><td colspan="4" class="empty"><?=empty_state('暂无数据', '数据来自埋点事件与订单，自动统计，无需手工导入。')?></td></tr><?php endif; ?>
          <?php foreach ($surveySummary as $s): ?>
          <tr>
            <td><strong><?=htmlspecialchars($s['title'])?></strong></td>
            <td><span class="badge <?=(($s['status']??'')==='active') ? 'badge-green' : (($s['status']??'')==='closed' ? 'badge-yellow' : 'badge-gray')?>"><?=$s['status']??'draft'?></span></td>
            <td><?=$s['count']?></td>
            <td><a href="/survey-stats?survey=<?=urlencode($s['title']===$s['title']?'':'')?>" class="btn btn-ghost btn-sm" onclick="return false">—</a></td>
          </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <?php endif; ?>
  </div>
</div>
<style>@media(max-width:900px){.insight-grid{grid-template-columns:1fr!important}}</style>
<?php admin_footer(); ?>
<script>
// AI 解读营销洞察（表单/NPS/线索），复用 CdpInsight::generate
function ofInsLoad(force) {
  var box = document.getElementById('ofInsight'); if (!box) return;
  if (force) box.innerHTML = '<div class="text-sm text-muted" style="padding:20px;text-align:center">AI 正在解读营销数据…</div>';
  fetch('/api/cdp-insight.php?action=insights&days=30', {credentials:'include'})
    .then(function(r){ return r.json(); }).then(function(d){
      if (!d.ok) { box.innerHTML = '<div class="text-sm text-muted">解读失败</div>'; return; }
      var h = '';
      if (d.summary) h += '<div style="padding:12px 14px;background:var(--surface);border-radius:10px;margin-bottom:12px;font-size:13.5px;line-height:1.7">📌 ' + d.summary + '</div>';
      if (d.actions && d.actions.length) { h += '<div style="font-size:12px;font-weight:700;color:var(--accent);margin:10px 0 6px">🎯 建议</div>'; d.actions.forEach(function(a){ h += '<div style="display:flex;gap:8px;padding:8px 12px;background:var(--surface);border-radius:8px;margin-bottom:6px;font-size:13px"><span>→</span><div><strong>'+(a.title||'')+'</strong><div class="text-sm text-muted" style="font-size:12px">'+(a.detail||'')+'</div></div></div>'; }); }
      if (d.insights && d.insights.length) h += '<div style="font-size:12px;font-weight:700;color:var(--text-3);margin:10px 0 6px">✨ 洞察</div>' + d.insights.map(function(i){ return '<div style="font-size:13px;padding:8px 12px;background:var(--surface);border-radius:8px;margin-bottom:6px">💡 '+i.title+' — '+i.detail+'</div>'; }).join('');
      if (!h) h = '<div class="text-sm text-muted">暂无数据。</div>';
      box.innerHTML = h;
    }).catch(function(){ box.innerHTML = '<div class="text-sm text-muted">网络异常</div>'; });
}
</script>
