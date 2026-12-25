<?php
/**
 * 营销洞察看板 — 表单/调研/NPS 数据汇总与趋势
 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/nps-lib.php';
require_once dirname(__DIR__) . '/lib/InFlowWorkspace.php';
require_once dirname(__DIR__) . '/lib/SeoReportSystem.php';
require_once dirname(__DIR__) . '/lib/InFlowProDeckBridge.php';
require_login();
require_perm('settings');

$insTab = (string)($_GET['tab'] ?? 'overview');
if (!in_array($insTab, ['overview', 'seo_reports', 'feed', 'verify', 'console', 'config'], true)) {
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

$seoReportsList = seo_report_list('', 30);
$activeSeoReport = null;
if ($insTab === 'seo_reports') {
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['seo_act'])) {
        csrf_verify();
        $sAct = (string)$_POST['seo_act'];
        if ($sAct === 'generate_weekly' || $sAct === 'generate_monthly') {
            $pType = $sAct === 'generate_monthly' ? 'monthly' : 'weekly';
            $anchor = trim((string)($_POST['anchor_date'] ?? ''));
            $enq = !empty($_POST['enqueue_decay']);
            $gen = seo_report_generate($pType, ['anchor_date' => $anchor, 'enqueue_decay' => $enq]);
            if (!empty($gen['ok'])) {
                $activeSeoReport = $gen['report'];
                $ifPostMsg = '已生成 ' . (string)$activeSeoReport['title'] . '（RULES-10 强制环比校验通过）。';
                $seoReportsList = seo_report_list('', 30);
            } else {
                $ifPostType = 'error';
                $ifPostMsg = '生成失败：' . (string)($gen['error'] ?? '未知错误');
            }
        } elseif ($sAct === 'enqueue_decay' && !empty($_POST['report_id'])) {
            $loaded = seo_report_get((string)$_POST['report_id']);
            if ($loaded && !empty($loaded['decay_pages'])) {
                $enq = seo_report_enqueue_decay_tasks((array)$loaded['decay_pages'], (string)($loaded['period_key'] ?? date('Y-m')));
                $activeSeoReport = $loaded;
                $ifPostMsg = '已将 ' . count($enq) . ' 个衰减页面推入 MFlow decay_rework 改稿队列。';
            }
        } elseif ($sAct === 'publish_prodeck') {
            $rid = trim((string)($_POST['report_id'] ?? ''));
            $op = (string)(current_admin()['username'] ?? 'admin');
            $pdRes = inflow_publish_seo_report_to_prodeck($rid, $op);
            if (!empty($pdRes['ok'])) {
                $ifPostMsg = '已发布至 ProDeck 交互式报表（v' . (int)$pdRes['version'] . '）：' . (string)$pdRes['url'] . '（支持历史版本对比、团队批注与分享）。';
                if ($rid !== '') $activeSeoReport = seo_report_get($rid);
            } else {
                $ifPostType = 'error';
                $ifPostMsg = '同步 ProDeck 失败：' . (string)($pdRes['error'] ?? '未知错误');
            }
        } elseif ($sAct === 'publish_insights_prodeck') {
            $op = (string)(current_admin()['username'] ?? 'admin');
            $pdRes = inflow_publish_insights_digest_to_prodeck($op);
            if (!empty($pdRes['ok'])) {
                $ifPostMsg = '已将 inFlow 情报与 14 天验证看板同步至 ProDeck（v' . (int)$pdRes['version'] . '）：' . (string)$pdRes['url'];
            } else {
                $ifPostType = 'error';
                $ifPostMsg = '同步失败：' . (string)($pdRes['error'] ?? '未知错误');
            }
        }
    }
    if ($activeSeoReport === null) {
        $reqId = trim((string)($_GET['report_id'] ?? ''));
        if ($reqId !== '') $activeSeoReport = seo_report_get($reqId);
        elseif (!empty($seoReportsList[0]['id'])) $activeSeoReport = seo_report_get((string)$seoReportsList[0]['id']);
    }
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
      <a class="of-flow-tab <?=$insTab === 'seo_reports' ? 'on' : ''?>" href="/insights?tab=seo_reports">SEO 环比周/月报 (<?=count($seoReportsList)?>)</a>
      <a class="of-flow-tab <?=$insTab === 'feed' ? 'on' : ''?>" href="/insights?tab=feed">inFlow 外部情报 (<?=$ifMetrics['insights']?>)</a>
      <a class="of-flow-tab <?=$insTab === 'verify' ? 'on' : ''?>" href="/insights?tab=verify">14 天验证队列 (<?=$ifMetrics['pending_verifs']?>)</a>
      <a class="of-flow-tab <?=$insTab === 'console' ? 'on' : ''?>" href="/insights?tab=console">inFlow 控制台</a>
      <a class="of-flow-tab <?=$insTab === 'config' ? 'on' : ''?>" href="/insights?tab=config">CDP × inFlow 通道</a>
    </nav>

    <?php if ($ifPostMsg): ?><?=msg($ifPostType, $ifPostMsg)?><?php endif; ?>

    <?php if ($insTab === 'seo_reports'): ?>
      <div class="card" style="margin-bottom:16px">
        <div style="display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap">
          <div>
            <h2 style="margin:0 0 4px">SEO 周报 / 月报强制环比中心（RULES-10）</h2>
            <p class="text-sm text-muted" style="margin:0">所有维度强制输出上期 vs 本期绝对变化、百分比及不等长窗口日均值，每节自动产出「问题 / 根源 / 缓解」三段洞察，并支持衰减页一键回流 MFlow 改稿。</p>
          </div>
          <div style="display:flex;gap:8px;flex-wrap:wrap">
            <form method="post" style="display:inline-flex;gap:6px;align-items:center">
              <?=csrf_field()?>
              <input type="hidden" name="seo_act" value="generate_weekly">
              <button class="btn btn-primary btn-sm">生成本周 SEO 环比周报</button>
            </form>
            <form method="post" style="display:inline-flex;gap:6px;align-items:center">
              <?=csrf_field()?>
              <input type="hidden" name="seo_act" value="generate_monthly">
              <button class="btn btn-ghost btn-sm">生成本月 SEO 环比月报</button>
            </form>
            <form method="post" style="display:inline-flex;gap:6px;align-items:center">
              <?=csrf_field()?>
              <input type="hidden" name="seo_act" value="publish_insights_prodeck">
              <button class="btn btn-ghost btn-sm">📊 同步情报看板到 ProDeck</button>
            </form>
          </div>
        </div>
      </div>

      <?php if ($activeSeoReport): $w = (array)($activeSeoReport['window'] ?? []); ?>
        <div class="card" style="margin-bottom:16px">
          <div style="display:flex;align-items:center;justify-content:space-between;gap:10px;flex-wrap:wrap;margin-bottom:12px">
            <div>
              <h3 style="margin:0"><?=htmlspecialchars((string)$activeSeoReport['title'])?></h3>
              <div class="text-sm text-muted">
                本期 <code><?=htmlspecialchars((string)($w['current_start'] ?? ''))?></code>～<code><?=htmlspecialchars((string)($w['current_end'] ?? ''))?></code>（<?=(int)($w['current_days'] ?? 0)?>天）
                vs 上期 <code><?=htmlspecialchars((string)($w['prev_start'] ?? ''))?></code>～<code><?=htmlspecialchars((string)($w['prev_end'] ?? ''))?></code>（<?=(int)($w['prev_days'] ?? 0)?>天）
                <?php if (!empty($w['unequal_window'])): ?><span class="badge badge-gray">已启用日均值口径</span><?php endif; ?>
              </div>
            </div>
            <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center">
              <form method="post" style="margin:0">
                <?=csrf_field()?>
                <input type="hidden" name="seo_act" value="publish_prodeck">
                <input type="hidden" name="report_id" value="<?=htmlspecialchars((string)$activeSeoReport['id'])?>">
                <button class="btn btn-primary btn-sm">📊 发布为 ProDeck 交互式报表</button>
              </form>
              <?php $pdSlug = 'inflow-seo-' . (strtolower((string)($activeSeoReport['period_type'] ?? 'weekly')) === 'monthly' ? 'monthly' : 'weekly'); ?>
              <?php if (rh_project($pdSlug)): ?>
                <a class="btn btn-ghost btn-sm" href="/r/<?=htmlspecialchars($pdSlug)?>" target="_blank">打开 ProDeck 报表 ↗</a>
              <?php endif; ?>
              <?php if (!empty($activeSeoReport['decay_pages'])): ?>
              <form method="post" style="margin:0">
                <?=csrf_field()?>
                <input type="hidden" name="seo_act" value="enqueue_decay">
                <input type="hidden" name="report_id" value="<?=htmlspecialchars((string)$activeSeoReport['id'])?>">
                <button class="btn btn-ghost btn-sm">将 <?=count($activeSeoReport['decay_pages'])?> 个衰减页推入 MFlow 回炉</button>
              </form>
              <?php endif; ?>
            </div>
          </div>

          <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(175px,1fr));gap:10px;margin-bottom:16px">
            <?php foreach ((array)($activeSeoReport['core_metrics'] ?? []) as $m):
              $tr = (string)($m['trend'] ?? 'flat');
              $col = $tr === 'up' || $tr === 'new' ? 'var(--ok)' : ($tr === 'down' ? '#dc2626' : 'var(--text-3)');
            ?>
            <div class="metric-card" style="padding:14px">
              <div class="lab"><?=htmlspecialchars((string)$m['label'])?></div>
              <div class="val" style="font-size:22px"><?=htmlspecialchars(seo_report_fmt_num((float)$m['current']) . (string)$m['unit'])?></div>
              <div class="text-sm" style="color:<?=$col?>;margin-top:4px"><?=htmlspecialchars((string)$m['display_mom'])?></div>
              <div class="text-sm text-muted">上期：<?=htmlspecialchars(seo_report_fmt_num((float)$m['previous']) . (string)$m['unit'])?></div>
            </div>
            <?php endforeach; ?>
          </div>

          <?php foreach ((array)($activeSeoReport['sections'] ?? []) as $sec): $ins = (array)($sec['insight'] ?? []); ?>
          <div style="padding:12px 14px;border:1px solid var(--border);border-radius:10px;margin-bottom:10px;background:var(--surface-2)">
            <strong><?=htmlspecialchars((string)($sec['title'] ?? ''))?></strong>
            <div class="text-sm" style="margin-top:6px">💡 <b>问题</b>：<?=htmlspecialchars((string)($ins['problem'] ?? ''))?></div>
            <div class="text-sm" style="margin-top:3px">🔍 <b>根源</b>：<?=htmlspecialchars((string)($ins['root_cause'] ?? ''))?></div>
            <div class="text-sm" style="margin-top:3px">🛠 <b>缓解</b>：<?=htmlspecialchars((string)($ins['mitigation'] ?? ''))?></div>
          </div>
          <?php endforeach; ?>

          <?php if (!empty($activeSeoReport['markdown'])): ?>
          <details style="margin-top:12px">
            <summary class="text-sm" style="cursor:pointer;color:var(--accent)">查看 / 复制完整 Markdown 报告原文</summary>
            <pre style="margin-top:8px;padding:12px;border-radius:8px;background:var(--surface-2);overflow:auto;max-height:360px;font-size:12px"><?=htmlspecialchars((string)$activeSeoReport['markdown'])?></pre>
          </details>
          <?php endif; ?>
        </div>
      <?php else: ?>
        <div class="card" style="margin-bottom:16px">
          <?=empty_state('尚未生成 SEO 环比报告', '点击上方「生成本周 SEO 环比周报」或「生成本月 SEO 环比月报」，系统将基于真实流量、内容、线索与营收数据产出符合 RULES-10 的强制环比报告。', '返回洞察总览', '/insights?tab=overview')?>
        </div>
      <?php endif; ?>

      <?php if ($seoReportsList): ?>
      <div class="card">
        <h3 style="margin-top:0">历史周报 / 月报归档（<?=count($seoReportsList)?>）</h3>
        <table>
          <thead><tr><th>类型</th><th>标题与周期</th><th>PV 环比</th><th>自然搜索环比</th><th>衰减页</th><th>操作</th></tr></thead>
          <tbody>
            <?php foreach ($seoReportsList as $sr): ?>
            <tr>
              <td><span class="badge badge-gray"><?=($sr['period_type'] ?? '') === 'monthly' ? '月报' : '周报'?></span></td>
              <td><strong><?=htmlspecialchars((string)($sr['title'] ?? ''))?></strong><div class="text-sm text-muted"><?=htmlspecialchars((string)($sr['current_start'] ?? ''))?> ～ <?=htmlspecialchars((string)($sr['current_end'] ?? ''))?></div></td>
              <td class="text-sm"><?=htmlspecialchars((string)($sr['headline_mom']['pageviews'] ?? '—'))?></td>
              <td class="text-sm"><?=htmlspecialchars((string)($sr['headline_mom']['organic_visits'] ?? '—'))?></td>
              <td><?=(int)($sr['decay_count'] ?? 0)?></td>
              <td><a class="btn btn-ghost btn-sm" href="/insights?tab=seo_reports&amp;report_id=<?=urlencode((string)($sr['id'] ?? ''))?>">查看</a></td>
            </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <?php endif; ?>

    <?php elseif ($insTab !== 'overview'): ?>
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
