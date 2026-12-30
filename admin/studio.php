<?php
/**
 * OpenFlow Studio —— 默认超级驾驶舱 & 增长操作系统中枢（/studio）
 *
 * 将原分散的「今日主线 + 增长指挥舱 + 运营总览 + OpenFlow Studio 编排台」
 * 融合为一屏超级驾驶舱：
 *   1. 全站实时经营脉搏 KPI（访客环比 / 线索 / 营收 / 订阅 / 待拍板 / 活跃战役与 Offer）
 *   2. 今日主线 Top 3 优先行动（支持一键直达或进入 Teams+ 协作）
 *   3. 老板统一拍板快审（原地批准 → ActionExecutor 真实执行 + 验证倒计时）
 *   4. 一句话目标快速编排直通车 + 五大核心产品矩阵（MFlow / WebsFlow / inFlow / UserLoop / EcoFlow）
 *   5. OpenFlow Studio 编排与 AI 运行时底座（画布 / Flow / Loop / 增长大脑 / Agent / 模型 / 知识库）
 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/../lib/Database.php';
require_once __DIR__ . '/../lib/DashboardSystem.php';
require_once __DIR__ . '/../lib/Mainline.php';
require_once __DIR__ . '/../lib/DecisionDesk.php';
require_once __DIR__ . '/../lib/OfferCampaignBackbone.php';
require_once __DIR__ . '/../lib/AutomationSystem.php';
require_once __DIR__ . '/../lib/CanvasSystem.php';
require_once __DIR__ . '/../lib/FlowWorkspace.php';
require_once __DIR__ . '/../lib/LoopLifecycle.php';
require_once __DIR__ . '/../lib/BlockSchema.php';
require_once __DIR__ . '/../lib/AgentConnect.php';
require_login();
require_workspace('studio');

$operator = (string)($_SESSION['admin_user'] ?? 'admin');
$studioMsg = '';
$studioMsgType = 'success';

// 支持在超级驾驶舱原地拍板审批
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && isset($_POST['studio_act'])) {
    csrf_verify();
    $sAct = (string)$_POST['studio_act'];
    if ($sAct === 'quick_decide') {
        $r = dd_decide(
            (string)($_POST['dd_kind'] ?? ''),
            (string)($_POST['dd_id'] ?? ''),
            (string)($_POST['dd_decision'] ?? ''),
            $operator,
            trim((string)($_POST['dd_note'] ?? ''))
        );
        $studioMsgType = !empty($r['ok']) ? 'success' : 'error';
        if (!empty($r['ok'])) {
            $exe = is_array($r['execution'] ?? null) ? $r['execution'] : null;
            $studioMsg = $exe
                ? ('已拍板并真实执行：[' . (string)$exe['action_label'] . ']（' . (string)$exe['id'] . '），自动进入 ' . (int)$exe['verify_window_days'] . ' 天验证倒计时。')
                : ('已处理决策：状态更新为 ' . (string)($r['status'] ?? 'done') . '（已落审计日志）。');
        } else {
            $studioMsg = '处理失败：' . (string)($r['error'] ?? '未知错误');
        }
    } elseif ($sAct === 'ml_quick') {
        $mlId = preg_replace('/[^a-z0-9:._-]/i', '', (string)($_POST['ml_id'] ?? ''));
        $mlOp = ((string)($_POST['ml_op'] ?? 'done')) === 'done' ? 'done' : 'snoozed';
        if ($mlId !== '') {
            mainline_log($mlId, $mlOp, ['title' => mb_substr((string)($_POST['ml_title'] ?? ''), 0, 120), 'source' => (string)($_POST['ml_source'] ?? '')]);
            $studioMsg = $mlOp === 'done' ? '已标记该主线行动为完成。' : '已将该主线行动推迟至稍后处理。';
        }
    }
}

// 1. 经营脉搏 KPI
$kpis = [];
try { $kpis = dash_kpis(); } catch (\Throwable $e) {
    $kpis = ['uv' => 0, 'prev_uv' => 0, 'pv' => 0, 'today_uv' => 0, 'leads' => 0, 'prev_leads' => 0, 'orders' => 0, 'paid_orders' => 0, 'revenue' => 0, 'revenue_30d' => 0, 'prev_revenue_30d' => 0, 'members' => 0, 'active_subscribers' => 0];
}
$kpiDelta = static function (float $cur, float $prev): array {
    if ($prev <= 0) return ['cls' => $cur > 0 ? 'up' : 'flat', 'label' => $cur > 0 ? '▲ 新增' : '—'];
    $pct = (int)round(($cur - $prev) / $prev * 100);
    $cls = $pct > 0 ? 'up' : ($pct < 0 ? 'down' : 'flat');
    return ['cls' => $cls, 'label' => ($pct > 0 ? '▲ +' : ($pct < 0 ? '▼ ' : '＝ ')) . $pct . '%'];
};
$dUv = $kpiDelta((float)($kpis['uv'] ?? 0), (float)($kpis['prev_uv'] ?? 0));
$dRev = $kpiDelta((float)($kpis['revenue_30d'] ?? 0), (float)($kpis['prev_revenue_30d'] ?? 0));
$dLead = $kpiDelta((float)($kpis['leads'] ?? 0), (float)($kpis['prev_leads'] ?? 0));
$settings = json_read(DATA_DIR . '/settings.json');
$revTarget = (float)($settings['monthly_revenue_target'] ?? 0);
$revProgress = $revTarget > 0 ? min(100, (int)round(((float)($kpis['revenue_30d'] ?? 0)) / $revTarget * 100)) : 0;

// 2. 今日主线 Top 3
$mainlineAll = [];
$mainlineSum = ['total' => 0, 'now' => 0, 'today' => 0, 'week' => 0, 'est_min' => 0];
try {
    $mainlineAll = mainline_items();
    $mainlineSum = mainline_summary($mainlineAll);
} catch (\Throwable $e) {}
$mainlineTop3 = array_slice($mainlineAll, 0, 3);

// 3. 统一拍板台快审
$inbox = ['total' => 0, 'items' => [], 'counts' => []];
try { $inbox = dd_inbox(['kind' => 'all', 'limit' => 20]); } catch (\Throwable $e) {}
$topDecisions = array_slice((array)($inbox['items'] ?? []), 0, 4);

// 4. 战役 & Offer 计数
$offersCount = 0; $campaignsCount = 0;
try {
    $offersCount = count(of_offer_list([], 100));
    $campaignsCount = count(of_campaign_list([], 100));
} catch (\Throwable $e) {}

// 5. Studio 编排与运行时数据
$canvasFlows = canvas_get();
$autoStats = function_exists('automation_flows_stats') ? automation_flows_stats() : [];
$flowWs = function_exists('flow_workspace_current') ? flow_workspace_current() : [];
$flowDefs = $flowWs['definitions'] ?? [];
$loopDefs = array_values((array)(function_exists('loop_lifecycle_read') ? loop_lifecycle_read()['definitions'] : []));
$modules = function_exists('blockschema_all') ? blockschema_all() : [];
$canvasCount = is_array($canvasFlows) ? count($canvasFlows) : 0;
$enabledCanvas = is_array($canvasFlows) ? count(array_filter($canvasFlows, fn($f) => !empty($f['enabled']))) : 0;

// 6. 五大引擎计数速览
$articleCount = count(get_articles());
$wfPagesCount = is_file(dirname(__DIR__) . '/lib/WebsFlowStudio.php')
    ? (require_once dirname(__DIR__) . '/lib/WebsFlowStudio.php') && function_exists('wf_list_pages') ? count(wf_list_pages(200)) : 0
    : 0;
$courseCount = count(json_read(DATA_DIR . '/courses/index.json') ?? []);
$pluginList = class_exists('PluginSystem') ? PluginSystem::get_plugins() : [];
$enabledPlugins = count(array_filter($pluginList, static fn(array $p): bool => !empty($p['enabled'])));
$acTokens = ac_list_agent_tokens();
$acToolCount = count(mcp_tools());
$acAuditRecent = ac_recent_mcp_audit(5);

admin_header('OpenFlow Studio · 超级驾驶舱');
?>
<style>
.st-hero{background:linear-gradient(135deg,color-mix(in oklch,var(--accent) 13%,var(--surface)),var(--surface));border:1px solid color-mix(in oklch,var(--accent) 28%,var(--border));border-radius:16px;padding:18px 20px;margin-bottom:16px}
.st-split{display:grid;grid-template-columns:1.1fr 1fr;gap:14px;margin-bottom:16px}
@media(max-width:980px){.st-split{grid-template-columns:1fr}}
.st-engine-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(195px,1fr));gap:10px;margin-bottom:16px}
.st-engine{display:flex;flex-direction:column;gap:5px;padding:14px 16px;border:1px solid var(--border);border-radius:13px;background:var(--surface);text-decoration:none;color:inherit;transition:.15s}
.st-engine:hover{border-color:var(--accent);transform:translateY(-1px)}
.st-engine .tag{font-size:10.5px;font-weight:700;color:var(--accent);letter-spacing:.03em;text-transform:uppercase}
.st-engine .nm{font-weight:800;font-size:14.5px}
.st-engine .ds{font-size:12px;color:var(--muted);line-height:1.45}
.st-studio-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(210px,1fr));gap:12px;margin:14px 0 18px}
.st-studio-card{padding:15px 16px;text-decoration:none;color:inherit;border:1px solid var(--border);border-radius:12px;background:var(--surface);transition:.15s;display:flex;flex-direction:column;gap:4px}
.st-studio-card:hover{border-color:var(--accent)}
.st-delta{font-size:11px;font-weight:700;font-family:var(--font-mono);margin-top:4px}
.st-delta.up{color:var(--ok)}
.st-delta.down{color:var(--danger)}
.st-delta.flat{color:var(--faint)}
</style>
<div class="admin-layout"><?php admin_sidebar('studio'); ?><div class="main">
  <?php
  $studioHeadActions = '<button type="button" class="btn btn-s btn-sm" id="installBtn" onclick="ofInstall()" style="display:none">📲 安装到桌面</button>'
      . '<button type="button" class="btn btn-ghost btn-sm" onclick="window.ofOpenAgentConnect&&window.ofOpenAgentConnect()">🔌 连接本地 Agent（' . $acToolCount . ' MCP）</button>';
  echo admin_page_head([
      'title' => 'OpenFlow Studio',
      'tag' => '超级驾驶舱',
      'tagline' => '默认经营总控：今日主线 × 目标 × 五大引擎。',
      'help' => ['title' => 'Studio 驾驶舱', 'text' => '默认经营总控与编排中枢 · 今日主线 × 目标指挥 × 经营脉搏 × 五大引擎（MFlow / WebsFlow / inFlow / UserLoop / EcoFlow）。'],
      'actions' => [
          ['html' => $studioHeadActions],
          ['label' => '🎯 发起新战役', 'href' => '/command', 'class' => 'btn btn-primary btn-sm'],
      ],
      'more' => [
          ['label' => '🧩 EcoFlow 插件生态 (' . $enabledPlugins . ')', 'href' => '/ecoflow?tab=ecosystem'],
      ],
  ]);
  ?>

  <?php if ($studioMsg !== ''): ?><?=msg($studioMsgType, $studioMsg)?><?php endif; ?>

  <!-- V2：线上决策 × 本地强 Agent（MCP）协同条 -->
  <div style="display:flex;align-items:center;justify-content:space-between;gap:10px;flex-wrap:wrap;padding:10px 14px;margin-bottom:14px;border-radius:12px;border:1px solid var(--border);background:var(--surface)">
    <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;font-size:12.5px">
      <span class="badge badge-green">MCP 赋能本地 Agent</span>
      <span>已暴露 <strong><?=$acToolCount?></strong> 个授权 MCP 工具 · 已签发 <strong><?=count($acTokens)?></strong> 个令牌 · 近期外部调用 <strong><?=count($acAuditRecent)?></strong> 次</span>
      <?=admin_help('本地 Agent 协同', '重活交给 Claude Code / Cursor / Codex，高风险动作自动进拍板台由你确认。')?>
    </div>
    <div style="display:flex;gap:6px;flex-wrap:wrap">
      <button type="button" class="btn btn-ghost btn-sm" onclick="fcFocusSearch()">⌘K 搜对象</button>
    </div>
  </div>

  <!-- 1. Studio 核心：Agent 需求入口 → 可执行能力画布 → 备选能力池 → 一键保存为编排记录 / Loop 定义 -->
  <?php
  require_once dirname(__DIR__) . '/includes/intent-canvas-widget.php';
  render_intent_canvas_widget(['scope' => 'studio', 'expanded' => true]);
  ?>

  <?php
  // D4：驾驶舱快捷卡片与真实守卫/侧栏可见性一致，无权入口降级为只读卡片，避免点入 403
  $stOpen = static function (string $class, string $href, array $perms): string {
      $attrs = $class === 'kpi' ? ' style="text-decoration:none;color:inherit"' : '';
      return has_any_perm($perms)
          ? '<a class="' . $class . '" href="' . htmlspecialchars($href, ENT_QUOTES) . '"' . $attrs . '>'
          : '<div class="' . $class . '"' . $attrs . '>';
  };
  ?>
  <!-- 2. 全站实时经营脉搏 KPI（融合原运营总览核心指标） -->
  <div class="kpi-grid" style="margin-bottom:16px">
    <?=$stOpen('kpi', '/dashboard', ['dashboard', 'settings'])?>
      <div class="k-label">近 30 天访客</div>
      <div class="k-val mono"><?=number_format((int)($kpis['uv'] ?? 0))?></div>
      <div class="k-sub">今日 <?=(int)($kpis['today_uv'] ?? 0)?> · PV <?=number_format((int)($kpis['pv'] ?? 0))?></div>
      <div class="st-delta <?=$dUv['cls']?>"><?=$dUv['label']?> vs 上期</div>
    <?=has_any_perm(['dashboard', 'settings']) ? '</a>' : '</div>'?>
    <?=$stOpen('kpi', '/crm', ['crm', 'leads', 'settings'])?>
      <div class="k-label">累计线索 / 会员</div>
      <div class="k-val mono"><?=number_format((int)($kpis['leads'] ?? 0))?></div>
      <div class="k-sub">注册会员 <?=(int)($kpis['members'] ?? 0)?> · 订阅 <?=(int)($kpis['active_subscribers'] ?? 0)?></div>
      <div class="st-delta <?=$dLead['cls']?>"><?=$dLead['label']?> vs 上期</div>
    <?=has_any_perm(['crm', 'leads', 'settings']) ? '</a>' : '</div>'?>
    <?=$stOpen('kpi', '/commerce?tab=finance', ['commerce', 'settings'])?>
      <div class="k-label">累计营收 / 30 天</div>
      <div class="k-val mono" style="color:var(--ok)">¥<?=number_format((float)($kpis['revenue'] ?? 0), 0)?></div>
      <div class="k-sub">近 30 天 ¥<?=number_format((float)($kpis['revenue_30d'] ?? 0), 0)?><?=$revTarget > 0 ? " · 目标 {$revProgress}%" : ''?></div>
      <div class="st-delta <?=$dRev['cls']?>"><?=$dRev['label']?> vs 上期</div>
    <?=has_any_perm(['commerce', 'settings']) ? '</a>' : '</div>'?>
    <?=$stOpen('kpi', '/command?tab=decisions', [])?>
      <div class="k-label">待拍板决策</div>
      <div class="k-val mono" style="color:<?=(int)$inbox['total'] > 0 ? 'var(--accent)' : 'var(--ok)'?>"><?=(int)$inbox['total']?></div>
      <div class="k-sub">统一拍板台 · 批完即真实执行</div>
    <?=has_any_perm([]) ? '</a>' : '</div>'?>
    <?=$stOpen('kpi', '/command?tab=campaigns', [])?>
      <div class="k-label">战役 / 全品类 Offer</div>
      <div class="k-val mono"><?=$campaignsCount?> / <?=$offersCount?></div>
      <div class="k-sub">目标编排 · 跨 TIPS 归因闭环</div>
    <?=has_any_perm([]) ? '</a>' : '</div>'?>
    <?=$stOpen('kpi', '/canvas', ['canvas', 'settings'])?>
      <div class="k-label">画布 / Flow / Loop</div>
      <div class="k-val mono"><?=$enabledCanvas?>/<?=$canvasCount?></div>
      <div class="k-sub">Flow <?=count($flowDefs)?> · Loop <?=count($loopDefs)?> · 自动化 <?=count($autoStats)?></div>
    <?=has_any_perm(['canvas', 'settings']) ? '</a>' : '</div>'?>
  </div>

  <!-- 3. 今日主线 Top 3 × 统一拍板快审 -->
  <div class="st-split">
    <div class="panel">
      <div class="p-head">
        <h3>📋 今日主线 Top 3</h3>
        <span class="p-sub mono">立即 <?=(int)$mainlineSum['now']?> · 今日 <?=(int)$mainlineSum['today']?> · 约 <?=(int)$mainlineSum['est_min']?>m</span>
        <a class="btn btn-ghost btn-sm" href="/today" style="margin-left:auto">全部主线 & Teams+ →</a>
      </div>
      <div class="p-body">
        <?php if (empty($mainlineTop3)): ?>
          <div class="of-empty" style="border:0;padding:18px 0">🎉 今日主线已清零，无紧急阻塞项。</div>
        <?php else: foreach ($mainlineTop3 as $ml): ?>
          <div class="todo-row" style="align-items:flex-start;gap:10px">
            <span class="t-b">
              <span class="t-t">
                <span class="badge badge-gray" style="margin-right:4px"><?=htmlspecialchars((string)($ml['icon'] ?? '•') . ' ' . (string)($ml['source'] ?? '主线'))?></span>
                <?=htmlspecialchars((string)($ml['title'] ?? ''))?>
              </span>
              <?php if (!empty($ml['why'])): ?><span class="t-d"><?=htmlspecialchars((string)$ml['why'])?></span><?php endif; ?>
            </span>
            <span style="display:flex;gap:5px;flex-wrap:wrap;flex-shrink:0">
              <?php if (!empty($ml['action_url'])): ?>
                <a class="btn btn-ghost btn-sm" href="<?=htmlspecialchars((string)$ml['action_url'])?>"><?=htmlspecialchars((string)($ml['action_label'] ?? '去处理'))?></a>
              <?php endif; ?>
              <?php if (!empty($ml['id'])): ?>
              <form method="post" style="display:inline;margin:0">
                <?=csrf_field()?>
                <input type="hidden" name="studio_act" value="ml_quick">
                <input type="hidden" name="ml_id" value="<?=htmlspecialchars((string)$ml['id'])?>">
                <input type="hidden" name="ml_title" value="<?=htmlspecialchars((string)($ml['title'] ?? ''))?>">
                <input type="hidden" name="ml_source" value="<?=htmlspecialchars((string)($ml['source'] ?? ''))?>">
                <input type="hidden" name="ml_op" value="done">
                <button type="submit" class="btn btn-primary btn-sm" title="标记完成">✓</button>
              </form>
              <?php endif; ?>
            </span>
          </div>
        <?php endforeach; endif; ?>
      </div>
    </div>

    <div class="panel">
      <div class="p-head">
        <h3>⚡ 统一拍板快审</h3>
        <span class="p-sub mono">待处理 <?=(int)$inbox['total']?></span>
        <a class="btn btn-ghost btn-sm" href="/command?tab=decisions" style="margin-left:auto">进入完整拍板台 →</a>
      </div>
      <div class="p-body">
        <?php if (empty($topDecisions)): ?>
          <div class="of-empty" style="border:0;padding:18px 0">✅ 当前无待拍板决策，所有提案已清零。</div>
        <?php else: foreach ($topDecisions as $dd): ?>
          <div class="todo-row" style="align-items:flex-start;gap:10px">
            <span class="t-b">
              <span class="t-t">
                <span class="badge badge-gray" style="margin-right:4px"><?=htmlspecialchars((string)($dd['kind_label'] ?? $dd['kind'] ?? ''))?></span>
                <?=htmlspecialchars((string)($dd['title'] ?? ''))?>
              </span>
              <?php if (!empty($dd['summary'])): ?><span class="t-d"><?=htmlspecialchars(mb_substr((string)$dd['summary'], 0, 90))?></span><?php endif; ?>
            </span>
            <span style="display:flex;gap:5px;flex-shrink:0">
              <button type="button" class="btn btn-ghost btn-sm" onclick="window.ofOpenDrawer&&window.ofOpenDrawer('decision',{dd_kind:<?=htmlspecialchars(json_encode((string)($dd['kind'] ?? '')), ENT_QUOTES)?>,id:<?=htmlspecialchars(json_encode((string)($dd['id'] ?? '')), ENT_QUOTES)?>})">详情</button>
              <form method="post" style="display:inline;margin:0">
                <?=csrf_field()?>
                <input type="hidden" name="studio_act" value="quick_decide">
                <input type="hidden" name="dd_kind" value="<?=htmlspecialchars((string)($dd['kind'] ?? ''))?>">
                <input type="hidden" name="dd_id" value="<?=htmlspecialchars((string)($dd['id'] ?? ''))?>">
                <input type="hidden" name="dd_decision" value="approve">
                <button type="submit" class="btn btn-primary btn-sm">✓ 批准</button>
              </form>
              <form method="post" style="display:inline;margin:0">
                <?=csrf_field()?>
                <input type="hidden" name="studio_act" value="quick_decide">
                <input type="hidden" name="dd_kind" value="<?=htmlspecialchars((string)($dd['kind'] ?? ''))?>">
                <input type="hidden" name="dd_id" value="<?=htmlspecialchars((string)($dd['id'] ?? ''))?>">
                <input type="hidden" name="dd_decision" value="reject">
                <button type="submit" class="btn btn-ghost btn-sm">✕</button>
              </form>
            </span>
          </div>
        <?php endforeach; endif; ?>
      </div>
    </div>
  </div>

  <!-- 4. TIPS × EcoFlow 五大核心引擎直达 -->
  <div style="font-size:12px;font-weight:700;color:var(--faint);letter-spacing:.05em;text-transform:uppercase;margin:6px 0 8px">TIPS × EcoFlow 五大核心引擎</div>
  <div class="st-engine-grid">
    <?=$stOpen('st-engine', '/content-hub', admin_workspace_perms('content-hub'))?>
      <span class="tag">T · 触达</span>
      <span class="nm">✍️ 风媒 MFlow</span>
      <span class="ds">内容生产看板 · 日历 · 素材 · SEO/GEO · ConFlow 插件（<?=$articleCount?> 篇文章）</span>
    <?=has_any_perm(admin_workspace_perms('content-hub')) ? '</a>' : '</div>'?>
    <?=$stOpen('st-engine', '/landing-pages', ['landing', 'conversion', 'pages'])?>
      <span class="tag">T · 触达</span>
      <span class="nm">🧱 魔块 WebsFlow</span>
      <span class="ds">44 区块工场 · 13 套模板 · 转化组件 · H5 管理（<?=$wfPagesCount?> 个落地页）</span>
    <?=has_any_perm(['landing', 'conversion', 'pages']) ? '</a>' : '</div>'?>
    <?=$stOpen('st-engine', '/insights', admin_workspace_perms('insights'))?>
      <span class="tag">I · 洞察</span>
      <span class="nm">📡 洞澜 inFlow</span>
      <span class="ds">Glance 经营总览 · 洞察（CDP/归因/人群/A/B）· 自定义报表 · 埋点</span>
    <?=has_any_perm(admin_workspace_perms('insights')) ? '</a>' : '</div>'?>
    <?=$stOpen('st-engine', '/automation', admin_workspace_perms('automation'))?>
      <span class="tag">P · 个性化</span>
      <span class="nm">🔄 触级 UserLoop</span>
      <span class="ds">8 阶段旅程 · Loop 验证态机 · 动态 CRO · 全渠道触达与 LinkTo</span>
    <?=has_any_perm(admin_workspace_perms('automation')) ? '</a>' : '</div>'?>
    <?=$stOpen('st-engine', '/ecoflow', admin_workspace_perms('ecoflow'))?>
      <span class="tag">S · 销售与生态</span>
      <span class="nm">🌐 生态 EcoFlow</span>
      <span class="ds">PayFlow 交易 · LearnFlow 学院（<?=$courseCount?> 门课）· CRM · AI 自适应插件市场</span>
    <?=has_any_perm(admin_workspace_perms('ecoflow')) ? '</a>' : '</div>'?>
  </div>

  <!-- 5. OpenFlow Studio 编排与 AI 底座入口（集中收纳于此，不再挤占顶部导航栏） -->
  <div style="display:flex;align-items:center;justify-content:space-between;margin:14px 0 6px;flex-wrap:wrap;gap:8px">
    <div style="font-size:12px;font-weight:700;color:var(--faint);letter-spacing:.05em;text-transform:uppercase">OpenFlow Studio 编排与 AI 运行时底座</div>
    <span class="text-xs text-muted">Flow / Loop / 增长大脑 / Agent / 模型与知识库统一收纳于驾驶舱，保持顶部导航极简</span>
  </div>
  <div class="st-studio-grid">
    <?=$stOpen('st-studio-card', '/canvas', ['canvas', 'settings'])?><div style="font-size:20px">🔄</div><div style="font-weight:800">画布编排</div><div class="text-xs text-muted">真流程图 · A/B 分流 · 灰度 · 审批闸门</div><?=has_any_perm(['canvas', 'settings']) ? '</a>' : '</div>'?>
    <?=$stOpen('st-studio-card', '/flow-workspace', ['flow', 'canvas', 'settings'])?><div style="font-size:20px">🌊</div><div style="font-weight:800">Flow 工作台</div><div class="text-xs text-muted">确定性流程 · 定义/运行/结果（<?=count($flowDefs)?> 条）</div><?=has_any_perm(['flow', 'canvas', 'settings']) ? '</a>' : '</div>'?>
    <?=$stOpen('st-studio-card', '/loop-workspace', ['dashboard'])?><div style="font-size:20px">🔁</div><div style="font-weight:800">Loop 工作台</div><div class="text-xs text-muted">TIPS Agent 沙盘 · 受控运行时（<?=count($loopDefs)?> 条）</div><?=has_any_perm(['dashboard']) ? '</a>' : '</div>'?>
    <?=$stOpen('st-studio-card', '/brain', ['brain'])?><div style="font-size:20px">🧬</div><div style="font-weight:800">增长大脑</div><div class="text-xs text-muted">NBA 提议器 · 目标加权 · 自治策略</div><?=has_any_perm(['brain']) ? '</a>' : '</div>'?>
    <?=$stOpen('st-studio-card', '/agent', ['studio', 'settings'])?><div style="font-size:20px">🤖</div><div style="font-weight:800">Agent 运行时</div><div class="text-xs text-muted">受控执行 · MCP 工具编排 · 权限护栏</div><?=has_any_perm(['studio', 'settings']) ? '</a>' : '</div>'?>
    <?=$stOpen('st-studio-card', '/agent-posts', ['studio', 'settings'])?><div style="font-size:20px">🧑‍💻</div><div style="font-weight:800">AI 岗位</div><div class="text-xs text-muted">常驻数字员工 · 每日自动交班</div><?=has_any_perm(['studio', 'settings']) ? '</a>' : '</div>'?>
    <?=$stOpen('st-studio-card', '/modules', ['pages'])?><div style="font-size:20px">🧩</div><div style="font-weight:800">模块工厂</div><div class="text-xs text-muted">自定义区块与可视化组件（<?=count($modules)?> 个）</div><?=has_any_perm(['pages']) ? '</a>' : '</div>'?>
    <?=$stOpen('st-studio-card', '/ai-config', ['ai-config', 'settings'])?><div style="font-size:20px">⚙️</div><div style="font-weight:800">模型与 AI 成本</div><div class="text-xs text-muted">多模型供应商 · 额度闸门 · <span style="color:var(--accent)">AI 用量</span></div><?=has_any_perm(['ai-config', 'settings']) ? '</a>' : '</div>'?>
    <?=$stOpen('st-studio-card', '/knowledge', ['knowledge', 'settings'])?><div style="font-size:20px">📚</div><div style="font-weight:800">知识库 & 决策轨道</div><div class="text-xs text-muted">站内知识沉淀 · Agent 决策可解释证据链</div><?=has_any_perm(['knowledge', 'settings']) ? '</a>' : '</div>'?>
    <?=$stOpen('st-studio-card', '/evolution', ['evolution', 'settings'])?><div style="font-size:20px">🩺</div><div style="font-weight:800">系统体检 & 审计</div><div class="text-xs text-muted">上线体检 · 规则飞轮 · 行动审批审计</div><?=has_any_perm(['evolution', 'settings']) ? '</a>' : '</div>'?>
  </div>

  <!-- 6. 运行态速览 -->
  <div class="st-split">
    <div class="panel">
      <div class="p-head"><h3>画布流程</h3><span class="p-sub mono"><?=$enabledCanvas?> 运行中 / 共 <?=$canvasCount?></span></div>
      <div class="p-body">
        <?php if (!$canvasFlows): ?><div class="of-empty" style="border:0">还没有画布流程。<?php if (has_any_perm(['canvas', 'settings'])): ?><a href="/canvas">新建第一条</a><?php endif; ?></div>
        <?php else: foreach (array_slice($canvasFlows, 0, 5) as $f): $eds = is_array($f['nodes'] ?? null) ? count($f['nodes']) : 0; ?>
        <div class="todo-row" style="cursor:pointer" onclick="window.ofOpenDrawer&&window.ofOpenDrawer('flow',{id:<?=htmlspecialchars(json_encode((string)($f['id'] ?? '')), ENT_QUOTES)?>})"><span class="t-b"><span class="t-t"><?=htmlspecialchars($f['name'] ?? $f['id'])?></span><span class="t-d"><?=$eds?> 节点 · <?=is_array($f['edges'] ?? null) ? count($f['edges']) : 0?> 连线 · 点击抽屉预览</span></span><span class="st <?=!empty($f['enabled'])?'st-ok':'st-faint'?>"><?=!empty($f['enabled'])?'运行中':'已停'?></span></div>
        <?php endforeach; endif; ?>
      </div>
    </div>
    <div class="panel">
      <div class="p-head"><h3>自动化流程漏斗</h3><span class="p-sub mono">进入 · 触达 · 转化</span></div>
      <div class="p-body">
        <?php if (!$autoStats): ?><div class="of-empty" style="border:0">暂无自动化流程洞察。<?php if (admin_workspace_can('automation')): ?><a href="/automation">进入 UserLoop</a><?php endif; ?></div>
        <?php else: foreach (array_slice($autoStats, 0, 5) as $s): ?>
        <div class="todo-row"><span class="t-b"><span class="t-t"><?=htmlspecialchars($s['name'])?></span><span class="t-d">进入 <?=$s['entered']?> · 触达 <?=$s['sent']?></span></span><span class="st st-ok"><?=$s['conversion']?>% 转化</span></div>
        <?php endforeach; endif; ?>
      </div>
    </div>
  </div>
</div></div>
<?php admin_footer(); ?>
<script>
var ofDeferred = null;
window.addEventListener('beforeinstallprompt', function(e) { e.preventDefault(); ofDeferred = e; document.getElementById('installBtn').style.display = 'inline-block'; });
function ofInstall() {
  if (ofDeferred) { ofDeferred.prompt(); ofDeferred.userChoice.then(function() { ofDeferred = null; document.getElementById('installBtn').style.display = 'none'; }); }
  else {
    var b = document.getElementById('installBtn');
    if (b) b.textContent = '用浏览器菜单「添加到主屏幕 / 安装应用」';
    setTimeout(function(){ if (b) { b.textContent = '📲 安装到桌面'; } }, 4000);
  }
}
if (window.matchMedia('(display-mode: standalone)').matches) { var b = document.getElementById('installBtn'); if (b) b.style.display = 'none'; }
</script>
