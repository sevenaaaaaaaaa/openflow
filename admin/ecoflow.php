<?php
declare(strict_types=1);
/**
 * EcoFlow 生态与商业中枢（/ecoflow）
 *
 * 销售 Sales 阶段的统一商业与生态操作系统：
 *   - 囊括 PayFlow 统一交易 + LearnFlow 学院与活动 + CRM 客户与商机 + 生态市场与平台运营
 *   - 呈现 TIPS 全阶段 16 槽位开放插件蓝图 + 官方示范插件（ConFlow / LinkTo）
 *   - 内置 AI Agent 自适应工具导入与上架引擎（支持免费 / 付费买断 / 订阅定价并自动联动 PayFlow Offer）
 *   - 支持定向邀请分发工具、发布工具、Agent 工具、MCP 工具、AI 供应商入驻成为生态插件
 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/../lib/EcoFlowSystem.php';
require_once __DIR__ . '/../lib/EcoAdvisory.php';
require_once __DIR__ . '/../lib/AgentPluginBridge.php';
require_once __DIR__ . '/../lib/HeadlessDelivery.php';
require_login();
if (!has_perm('commerce') && !has_perm('marketplace') && !has_perm('crm') && !has_perm('courses') && !has_perm('plugins')) {
    require_perm('settings');
}

$tab = (string)($_GET['tab'] ?? 'overview');
if (!in_array($tab, ['overview', 'ecosystem', 'payflow', 'learnflow', 'crm'], true)) {
    $tab = 'overview';
}

$operator = (string)($_SESSION['admin_user'] ?? 'admin');
$ecoMsg = '';
$ecoMsgType = 'success';
$lastAdapted = null;
$lastInvite = null;
$lastGithubBoot = null;
$lastPreviewToken = '';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && isset($_POST['ef_act'])) {
    csrf_verify();
    $act = (string)$_POST['ef_act'];
    if ($act === 'github_bootstrap') {
        $tab = 'ecosystem';
        $ghRes = apb_github_bootstrap_prompt(trim((string)($_POST['github_url'] ?? '')), [
            'goal'      => trim((string)($_POST['github_goal'] ?? '')),
            'tips_area' => trim((string)($_POST['github_area'] ?? '')),
            'license'   => trim((string)($_POST['github_license'] ?? '')),
        ]);
        if (!empty($ghRes['ok'])) {
            $lastGithubBoot = $ghRes;
            $sc = (int)($ghRes['preliminary_advisory']['total_score'] ?? 0);
            $gr = (string)($ghRes['preliminary_advisory']['grade'] ?? 'B');
            $ecoMsg = "已生成免官方适配的「官方引导提示词」与初步评测（{$gr} · {$sc} 分），复制后发给你本地的 Claude Code / Codex / Cursor 即可自动完成适配与安装。";
        } else {
            $ecoMsgType = 'error';
            $ecoMsg = '生成 GitHub 引导词失败：' . (string)($ghRes['error'] ?? '');
        }
    } elseif ($act === 'publish_private') {
        $tab = 'ecosystem';
        $r = apb_publish_to_marketplace(['slug' => trim((string)($_POST['plugin_slug'] ?? ''))], $operator);
        if (!empty($r['ok'])) {
            $ecoMsg = '已通过官方评测闸门并公开上架到 EcoFlow 生态市场！';
        } else {
            $ecoMsgType = 'error';
            $ecoMsg = (string)($r['error'] ?? '上架未通过官方评测闸门');
        }
    } elseif ($act === 'mint_preview_token') {
        $tab = 'overview';
        $pKind = in_array((string)($_POST['preview_kind'] ?? 'page'), ['article', 'page'], true) ? (string)$_POST['preview_kind'] : 'page';
        $pSlug = trim((string)($_POST['preview_slug'] ?? ''));
        if ($pSlug === '') {
            $ecoMsgType = 'error';
            $ecoMsg = '请填写要生成草稿预览令牌的文章或落地页 slug。';
        } else {
            $lastPreviewToken = hl_sign_preview_token($pKind, $pSlug, 1800);
            $ecoMsg = "已签发 30 分钟有效的 HMAC 草稿预览令牌（{$pKind}: {$pSlug}），外部 Astro/Next.js 前端可安全预览。";
        }
    } elseif ($act === 'adapt_tool') {
        $tab = 'ecosystem';
        $r = ecoflow_ai_adapt_tool([
            'name'              => trim((string)($_POST['tool_name'] ?? '')),
            'source_url'        => trim((string)($_POST['source_url'] ?? '')),
            'description'       => trim((string)($_POST['description'] ?? '')),
            'tool_kind'         => trim((string)($_POST['tool_kind'] ?? '')),
            'tips_area'         => trim((string)($_POST['tips_area'] ?? '')),
            'vendor_name'       => trim((string)($_POST['vendor_name'] ?? $operator)),
            'pricing_mode'      => trim((string)($_POST['pricing_mode'] ?? 'free')),
            'price'             => (float)($_POST['price'] ?? 0),
            'billing_days'      => (int)($_POST['billing_days'] ?? 30),
            'revenue_share_pct' => (float)($_POST['revenue_share_pct'] ?? 70),
            'status'            => !empty($_POST['publish_now']) ? 'published' : 'pending_review',
        ]);
        if (!empty($r['ok'])) {
            $lastAdapted = $r['plugin'];
            $pMode = (string)($lastAdapted['pricing_mode'] ?? 'free');
            $ecoMsg = 'AI Agent 已自适应解析并生成标准 v3 插件清单「' . (string)$lastAdapted['name'] . '」（落位 ' . (string)$lastAdapted['tips_area'] . ' / ' . (string)$lastAdapted['slot'] . '）'
                . ($pMode !== 'free' ? ('，并已自动联动 PayFlow Offer（¥' . number_format((float)$lastAdapted['price'], 2) . '）') : '（免费上架）') . '。';
        } else {
            $ecoMsgType = 'error';
            $ecoMsg = '自适应导入失败：' . (string)($r['error'] ?? '未知错误');
        }
    } elseif ($act === 'set_status') {
        $tab = 'ecosystem';
        $r = ecoflow_plugin_set_status((string)($_POST['plugin_id'] ?? ''), (string)($_POST['next_status'] ?? 'published'));
        $ecoMsgType = !empty($r['ok']) ? 'success' : 'error';
        $ecoMsg = !empty($r['ok']) ? '生态插件状态已更新。' : ('更新失败：' . (string)($r['error'] ?? ''));
    } elseif ($act === 'create_invite') {
        $tab = 'ecosystem';
        $r = ecoflow_create_invite([
            'partner_name'      => trim((string)($_POST['partner_name'] ?? '')),
            'tool_kind'         => trim((string)($_POST['invite_kind'] ?? 'distribution')),
            'revenue_share_pct' => (float)($_POST['invite_share'] ?? 70),
            'note'              => trim((string)($_POST['invite_note'] ?? '')),
            'created_by'        => $operator,
        ]);
        if (!empty($r['ok'])) {
            $lastInvite = $r;
            $ecoMsg = '已生成生态入驻邀请码：' . (string)($r['invite']['code'] ?? '') . '，可直接发送给合作工具方自助入驻。';
        } else {
            $ecoMsgType = 'error';
            $ecoMsg = '生成邀请失败：' . (string)($r['error'] ?? '');
        }
    }
}

$metrics = ecoflow_overview_metrics();
$blueprint = ecoflow_tips_slot_blueprint();
$showcases = ecoflow_official_showcases();
$toolKinds = ecoflow_tool_kinds();
$ecoPlugins = ecoflow_plugin_list([], 100);
$invites = ecoflow_list_invites(30);
$apbIntrospect = apb_introspect();
$hlSite = hl_site_payload();
$ecoAdvisories = [];
foreach ($ecoPlugins as $epItem) {
    $ecoAdvisories[(string)$epItem['id']] = eco_advisory_evaluate($epItem);
}

$areaLabels = [
    'studio'      => 'Studio 驾驶舱',
    'touch'       => '触达 · MFlow / WebsFlow',
    'insight'     => '洞察 · inFlow',
    'personalize' => '个性化 · UserLoop',
    'sales'       => '销售 · EcoFlow',
];

admin_header('EcoFlow · 商业与插件生态中枢');
?>
<style>
.ef-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(230px,1fr));gap:12px}
.ef-card{display:flex;flex-direction:column;gap:5px;padding:15px 16px;border:1px solid var(--border);border-radius:12px;background:var(--surface-2);text-decoration:none;color:inherit;transition:.15s}
.ef-card:hover{border-color:var(--accent);background:var(--surface)}
.ef-slot-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(260px,1fr));gap:12px}
.ef-slot-stage{border:1px solid var(--border);border-radius:13px;padding:14px 16px;background:var(--surface)}
.ef-slot-row{padding:8px 0;border-top:1px dashed var(--border);font-size:12.5px}
.ef-slot-row:first-of-type{border-top:0}
.ef-v3-split{display:grid;grid-template-columns:repeat(auto-fit,minmax(320px,1fr));gap:14px;margin-bottom:16px}
.ef-prompt-box{max-height:190px;overflow:auto;font-size:11.5px;line-height:1.65;background:var(--surface-2);padding:10px 12px;border-radius:10px;border:1px solid var(--border);white-space:pre-wrap;word-break:break-word;margin:8px 0}
@media (max-width:780px){.ef-v3-split{grid-template-columns:1fr}.ef-slot-grid{grid-template-columns:1fr}}
</style>
<div class="admin-layout">
  <?php admin_sidebar('ecoflow'); ?>
  <div class="main">
    <div style="display:flex;align-items:flex-end;justify-content:space-between;gap:12px;flex-wrap:wrap;margin-bottom:8px">
      <div>
        <div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap">
          <h1 style="margin:0">EcoFlow 商业与生态中枢</h1>
          <span class="of-flow-banner-tag">销售 Sales · PayFlow × LearnFlow × CRM × 开放生态</span>
        </div>
        <p class="sub" style="margin:4px 0 0">统一整合 PayFlow 交易、LearnFlow 林下学院与活动、CRM 客户商机，以及 TIPS 全阶段 AI 自适应插件市场</p>
      </div>
      <div style="display:flex;gap:8px;flex-wrap:wrap">
        <a class="btn btn-ghost btn-sm" href="/manage-marketplace">🏪 生态市场管理</a>
        <a class="btn btn-ghost btn-sm" href="/ecosystem">🤖 开源适配审核</a>
        <a class="btn btn-primary btn-sm" href="/ecoflow?tab=ecosystem">✨ AI 自适应上架插件</a>
      </div>
    </div>

    <nav class="of-flow-tabs">
      <a class="of-flow-tab <?=$tab === 'overview' ? 'on' : ''?>" href="/ecoflow?tab=overview">🌐 商业与生态总览</a>
      <a class="of-flow-tab <?=$tab === 'ecosystem' ? 'on' : ''?>" href="/ecoflow?tab=ecosystem">🧩 插件生态 & AI 入驻 (<?=count($ecoPlugins)?>)</a>
      <a class="of-flow-tab <?=$tab === 'payflow' ? 'on' : ''?>" href="/ecoflow?tab=payflow">💰 PayFlow 交易</a>
      <a class="of-flow-tab <?=$tab === 'learnflow' ? 'on' : ''?>" href="/ecoflow?tab=learnflow">🎓 LearnFlow 学院与活动</a>
      <a class="of-flow-tab <?=$tab === 'crm' ? 'on' : ''?>" href="/ecoflow?tab=crm">🤝 CRM 客户与商机</a>
    </nav>

    <?php require_once dirname(__DIR__) . '/includes/intent-canvas-widget.php'; render_intent_canvas_widget(['scope' => 'sales', 'expanded' => false, 'title' => '✨ 生态 EcoFlow · Agent 能力画布：描述你的收款/卖课/CRM/插件需求，画布直执并保存为 Flow']); ?>

    <?php if ($ecoMsg !== ''): ?><?=msg($ecoMsgType, $ecoMsg)?><?php endif; ?>

    <!-- 四大支柱实时 KPI -->
    <div class="kpi-grid" style="margin-bottom:16px">
      <a class="kpi" href="/commerce?tab=finance" style="text-decoration:none;color:inherit">
        <div class="k-label">PayFlow 交易 / Offer</div>
        <div class="k-val mono" style="color:var(--ok)">¥<?=number_format((float)$metrics['payflow']['revenue'], 0)?></div>
        <div class="k-sub">已付订单 <?=(int)$metrics['payflow']['paid_orders']?> · 全品类 Offer <?=(int)$metrics['payflow']['offers']?></div>
      </a>
      <a class="kpi" href="/manage-courses" style="text-decoration:none;color:inherit">
        <div class="k-label">LearnFlow 学院与活动</div>
        <div class="k-val mono"><?=(int)$metrics['learnflow']['courses']?> 门课</div>
        <div class="k-sub">活动 <?=(int)$metrics['learnflow']['events']?> · 含直播与 1v1 咨询</div>
      </a>
      <a class="kpi" href="/crm" style="text-decoration:none;color:inherit">
        <div class="k-label">CRM 客户与线索</div>
        <div class="k-val mono"><?=(int)$metrics['crm']['leads']?></div>
        <div class="k-sub">线索公海 · 企业客户 · 客户 360°</div>
      </a>
      <a class="kpi" href="/ecoflow?tab=ecosystem" style="text-decoration:none;color:inherit">
        <div class="k-label">EcoFlow 插件生态</div>
        <div class="k-val mono"><?=(int)$metrics['ecosystem']['bundled_plugins'] + (int)$metrics['ecosystem']['adapted_plugins']?></div>
        <div class="k-sub">免费 <?=(int)$metrics['ecosystem']['free_plugins']?> · 付费 <?=(int)$metrics['ecosystem']['paid_plugins']?> · 待入驻邀请 <?=(int)$metrics['ecosystem']['open_invites']?></div>
      </a>
    </div>

    <?php if ($tab === 'overview'): ?>
      <!-- 两大官方标杆示范插件 -->
      <div class="card" style="margin-bottom:16px">
        <div style="display:flex;align-items:center;justify-content:space-between;gap:10px;flex-wrap:wrap;margin-bottom:12px">
          <div>
            <h2 style="margin:0 0 4px">🏆 OpenFlow 官方插件生态标杆示范</h2>
            <p class="text-sm text-muted" style="margin:0">以 ConFlow（MFlow 内容导入导出）与 LinkTo（UserLoop 邮件与审批）作为官方范本，定义第三方工具入驻标准。</p>
          </div>
          <a class="btn btn-ghost btn-sm" href="/manage-plugins">管理全部内置模块 →</a>
        </div>
        <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(320px,1fr));gap:12px">
          <?php foreach ($showcases as $sc): ?>
          <div style="border:1px solid var(--border);border-radius:12px;padding:15px 16px;background:var(--surface-2);display:flex;flex-direction:column;gap:8px">
            <div style="display:flex;align-items:center;justify-content:space-between;gap:8px;flex-wrap:wrap">
              <span class="badge badge-gray"><?=htmlspecialchars((string)$sc['role'])?></span>
              <span class="badge <?=!empty($sc['enabled']) ? 'badge-green' : 'badge-gray'?>"><?=!empty($sc['enabled']) ? '已启用' : '可选启'?></span>
            </div>
            <div style="font-weight:800;font-size:15px"><?=htmlspecialchars((string)$sc['name'])?></div>
            <div class="text-xs text-muted">落位：<b><?=htmlspecialchars((string)$sc['area_label'])?></b> · 槽位：<code><?=htmlspecialchars((string)$sc['slot'])?></code> · <?=htmlspecialchars((string)$sc['pricing'])?></div>
            <div class="text-sm text-muted" style="flex:1"><?=htmlspecialchars((string)$sc['description'])?></div>
            <div style="display:flex;gap:8px;flex-wrap:wrap">
              <a class="btn btn-primary btn-sm" href="<?=htmlspecialchars((string)$sc['workbench_url'])?>">进入工作台 →</a>
              <a class="btn btn-ghost btn-sm" href="<?=htmlspecialchars((string)$sc['config_url'])?>">插件配置</a>
            </div>
          </div>
          <?php endforeach; ?>
        </div>
      </div>

      <!-- V3 无头 CMS & 官方前端双模同步状态卡 -->
      <div class="card" style="margin-bottom:16px">
        <div style="display:flex;align-items:center;justify-content:space-between;gap:10px;flex-wrap:wrap;margin-bottom:10px">
          <div>
            <h2 style="margin:0 0 4px">⚡ 无头 CMS API v1 & 官方前端双模同步</h2>
            <p class="text-sm text-muted" style="margin:0">内置 PHP 前台与外部 Astro / Next.js 前端共享同一套内容、WebsFlow 44 区块 AST JSON、oklch 主题变量与 PayFlow 收银，杜绝前后端脱节。</p>
          </div>
          <span class="badge badge-green mono">Headless Schema v<?=htmlspecialchars((string)$hlSite['schema_version'])?> · 兼容 <?=htmlspecialchars((string)$hlSite['frontend_compat'])?></span>
        </div>
        <div class="ef-grid" style="margin-bottom:12px">
          <a class="ef-card" href="/api/v1/headless/site" target="_blank" rel="noopener"><strong>🌐 /api/v1/headless/site</strong><span class="text-xs text-muted">站点配置 + 当前激活主题（<?=htmlspecialchars((string)$hlSite['theme']['active_id'])?>）oklch Design Tokens + 44 区块 Schema</span></a>
          <a class="ef-card" href="/api/v1/headless/content" target="_blank" rel="noopener"><strong>📝 /api/v1/headless/content</strong><span class="text-xs text-muted">MFlow 已发布文章列表与详情（Markdown + HTML + ETag 304）</span></a>
          <a class="ef-card" href="/api/v1/headless/pages" target="_blank" rel="noopener"><strong>🧱 /api/v1/headless/pages</strong><span class="text-xs text-muted">WebsFlow 落地页结构化 Block AST JSON，外部前端按块直渲</span></a>
          <a class="ef-card" href="/api/v1/headless/commerce" target="_blank" rel="noopener"><strong>💳 /api/v1/headless/commerce</strong><span class="text-xs text-muted">全品类 Offer、课程目录与一行 <code>payflow-embed.js</code> 收银按钮</span></a>
        </div>
        <div style="display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;padding-top:10px;border-top:1px dashed var(--border)">
          <div class="text-xs text-muted">官方配套：<code>packages/sdk-ts</code>（<code>@openflow/sdk</code> 零依赖 TS SDK） · <code>starters/astro-site</code>（官方 Astro 无头样板）</div>
          <form method="post" style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;margin:0">
            <?=csrf_field()?>
            <input type="hidden" name="ef_act" value="mint_preview_token">
            <select name="preview_kind" style="height:32px;padding:0 8px;border-radius:8px;border:1px solid var(--border);background:var(--surface)">
              <option value="page">落地页草稿</option>
              <option value="article">文章草稿</option>
            </select>
            <input name="preview_slug" placeholder="输入 slug 签发预览令牌" style="height:32px;padding:0 10px;border-radius:8px;border:1px solid var(--border);background:var(--surface);min-width:170px">
            <button type="submit" class="btn btn-ghost btn-sm">🔐 签发草稿预览 Token</button>
          </form>
        </div>
        <?php if ($lastPreviewToken !== ''): ?>
        <div style="margin-top:10px;padding:10px 12px;border-radius:10px;background:var(--surface-2);border:1px solid var(--border);font-size:12px;word-break:break-all">
          预览接口：<code>/api/v1/headless/preview?token=<?=htmlspecialchars($lastPreviewToken)?></code>
        </div>
        <?php endif; ?>
      </div>

      <!-- TIPS 全阶段 16 槽位开放生态蓝图 -->
      <div class="card">
        <div style="display:flex;align-items:center;justify-content:space-between;gap:10px;flex-wrap:wrap;margin-bottom:12px">
          <div>
            <h2 style="margin:0 0 4px">🗺️ TIPS × Studio 全阶段插件槽位蓝图（16 个标准槽位）</h2>
            <p class="text-sm text-muted" style="margin:0">任何分发工具、发布工具、Agent 工具、MCP 工具、AI 供应商均可按此蓝图通过 AI Agent 自适应导入并免费或付费上架。</p>
          </div>
          <a class="btn btn-primary btn-sm" href="/ecoflow?tab=ecosystem">✨ 立即自适应导入工具 →</a>
        </div>
        <div class="ef-slot-grid">
          <?php foreach ($blueprint as $stageKey => $stage): ?>
          <div class="ef-slot-stage">
            <div style="font-weight:800;margin-bottom:8px"><?=htmlspecialchars((string)$stage['label'])?></div>
            <?php foreach ($stage['slots'] as $sl): ?>
            <div class="ef-slot-row">
              <div style="display:flex;justify-content:space-between;gap:6px;align-items:center">
                <strong><?=htmlspecialchars((string)$sl['label'])?></strong>
                <code style="font-size:11px"><?=htmlspecialchars((string)$sl['id'])?></code>
              </div>
              <div class="text-xs text-muted" style="margin-top:2px">官方基准：<?=htmlspecialchars((string)$sl['official'])?></div>
              <div class="text-xs" style="color:var(--accent);margin-top:2px">可接入：<?=htmlspecialchars((string)$sl['accepts'])?></div>
            </div>
            <?php endforeach; ?>
          </div>
          <?php endforeach; ?>
        </div>
      </div>

    <?php elseif ($tab === 'ecosystem'): ?>
      <!-- V3 双通路 Agent 原生生态（免官方适配 + 官方评测打分与使用建议） -->
      <div class="ef-v3-split">
        <!-- 通路 A：本地 Agent 自搓插件 / Skill -->
        <div class="card">
          <div style="display:flex;align-items:center;justify-content:space-between;gap:8px;flex-wrap:wrap;margin-bottom:6px">
            <h2 style="margin:0;font-size:16px">🛠️ 通路 A：本地 Agent 自搓插件 / Skill</h2>
            <span class="badge badge-green">自有后台直装 · 零改核心</span>
          </div>
          <p class="text-xs text-muted" style="margin:0 0 8px">不用等官方开发。把下方提示词发给已连接本站点 MCP 的 Claude Code / Codex / Cursor，它会自动调用 <code>ecosystem_introspect</code> 读懂后台 16 个槽位，现场搓出 Skill 或声明式插件并装入你的后台，满意后再一键上架市场。</p>
          <pre id="ef-local-author-prompt" class="ef-prompt-box"><?=htmlspecialchars((string)$apbIntrospect['local_authoring_prompt'])?></pre>
          <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center">
            <button type="button" class="btn btn-primary btn-sm" onclick="navigator.clipboard.writeText(document.getElementById('ef-local-author-prompt').textContent);this.textContent='✓ 已复制自搓提示词'">📋 复制本地 Agent 自搓提示词</button>
            <a class="btn btn-ghost btn-sm" href="/api/v1/ecosystem/catalog" target="_blank" rel="noopener">📊 官方评测目录 JSON</a>
          </div>
        </div>

        <!-- 通路 B：GitHub 任意 Skill / 脚本免官方适配 -->
        <div class="card">
          <div style="display:flex;align-items:center;justify-content:space-between;gap:8px;flex-wrap:wrap;margin-bottom:6px">
            <h2 style="margin:0;font-size:16px">🐙 通路 B：GitHub 任意 Skill / 工具免官方适配</h2>
            <span class="badge badge-gray">官方提供评测 + 打分 + 建议</span>
          </div>
          <p class="text-xs text-muted" style="margin:0 0 10px">粘贴任意 GitHub 仓库/Skill/脚本链接，OpenFlow 立即产出标准「官方引导适配提示词」与初步安全/契约评分。发给你本地的 Agent 即可自动适配安装，无需官方逐个手工适配。</p>
          <form method="post">
            <?=csrf_field()?>
            <input type="hidden" name="ef_act" value="github_bootstrap">
            <div class="field" style="margin-bottom:8px"><label>GitHub 仓库 / Skill 链接 *</label><input name="github_url" required placeholder="https://github.com/owner/repo 或 owner/repo" value="<?=htmlspecialchars((string)($lastGithubBoot['source']['url'] ?? ''))?>"></div>
            <div style="display:grid;grid-template-columns:1fr 120px;gap:8px">
              <div class="field" style="margin-bottom:8px"><label>业务用途（可选，帮官方更准匹配 TIPS 槽位）</label><input name="github_goal" placeholder="如：把小红书热帖同步进 MFlow 选题池"></div>
              <div class="field" style="margin-bottom:8px"><label>许可证（可选）</label><input name="github_license" placeholder="MIT"></div>
            </div>
            <button type="submit" class="btn btn-primary btn-sm">⚡ 生成引导提示词 + 官方初步打分</button>
          </form>

          <?php if (is_array($lastGithubBoot)): $pa = (array)($lastGithubBoot['preliminary_advisory'] ?? []); ?>
          <div style="margin-top:10px;padding:10px 12px;border-radius:10px;border:1px solid var(--border);background:var(--surface-2)">
            <div style="display:flex;align-items:center;justify-content:space-between;gap:8px;flex-wrap:wrap">
              <strong>官方初步评测：<?=htmlspecialchars((string)($pa['grade'] ?? 'B'))?>（<?=(int)($pa['total_score'] ?? 0)?> / 100）</strong>
              <span class="text-xs mono">推荐落位：<?=htmlspecialchars((string)($lastGithubBoot['inferred']['tips_area'] ?? ''))?> / <?=htmlspecialchars((string)($lastGithubBoot['inferred']['slot'] ?? ''))?></span>
            </div>
            <div class="text-xs text-muted" style="margin-top:4px"><?=htmlspecialchars((string)($pa['advisory']['verdict'] ?? ''))?></div>
            <pre id="ef-gh-boot-prompt" class="ef-prompt-box"><?=htmlspecialchars((string)($lastGithubBoot['bootstrap_prompt'] ?? ''))?></pre>
            <button type="button" class="btn btn-ghost btn-sm" onclick="navigator.clipboard.writeText(document.getElementById('ef-gh-boot-prompt').textContent);this.textContent='✓ 已复制 GitHub 引导词'">📋 复制给本地 Agent 执行安装</button>
          </div>
          <?php endif; ?>
        </div>
      </div>

      <!-- 1. AI Agent 自适应导入与上架（支持免费 / 付费商业化） -->
      <div class="card" id="ef-adapt-form" style="margin-bottom:16px">
        <h2 style="margin:0 0 4px">✨ AI Agent 自适应工具导入与上架（免费 / 付费插件）</h2>
        <p class="text-sm text-muted" style="margin:0 0 14px">输入外部工具的 GitHub 仓库、OpenAPI 地址、MCP Server 或官网链接，AI Agent 自动识别品类与 TIPS 槽位、编译 <code>openflow-plugin.json</code> v3 清单；若设定付费定价，系统自动在 PayFlow 生成可售卖商品 Offer 与开发者分成规则。</p>
        <form method="post">
          <?=csrf_field()?>
          <input type="hidden" name="ef_act" value="adapt_tool">
          <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(210px,1fr));gap:10px">
            <div class="field"><label>工具名称 *</label><input name="tool_name" required placeholder="如：小红书多号分发器 / Stripe MCP / DeepSeek 网关"></div>
            <div class="field"><label>来源地址（GitHub / OpenAPI / MCP / URL）</label><input name="source_url" placeholder="https://github.com/org/repo 或 https://api.tool.com/openapi.json"></div>
            <div class="field"><label>工具品类（留空由 AI 自动推断）</label>
              <select name="tool_kind">
                <option value="">✨ AI Agent 自动识别</option>
                <?php foreach ($toolKinds as $tk => $tv): ?>
                <option value="<?=htmlspecialchars($tk)?>"><?=htmlspecialchars($tv['icon'] . ' ' . $tv['label'])?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="field"><label>提供方 / 开发者名称</label><input name="vendor_name" value="<?=htmlspecialchars($operator)?>" placeholder="团队或开发者名称"></div>
          </div>
          <div class="field"><label>能力说明（AI 据此匹配 TIPS 落位与最小权限集）</label><textarea name="description" rows="2" placeholder="描述该工具支持的核心动作、API/MCP 能力及适用的营销/运营场景…"></textarea></div>
          <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(160px,1fr));gap:10px">
            <div class="field"><label>商业化定价模式</label>
              <select name="pricing_mode">
                <option value="free">免费开源（¥0）</option>
                <option value="one_time">付费买断（自动建 PayFlow Offer）</option>
                <option value="subscription">周期订阅（自动建 PayFlow 订阅 Offer）</option>
              </select>
            </div>
            <div class="field"><label>售价 ¥（免费填 0）</label><input type="number" step="0.01" min="0" name="price" value="0"></div>
            <div class="field"><label>订阅周期（天）</label><input type="number" min="7" name="billing_days" value="30"></div>
            <div class="field"><label>开发者分成比例 %</label><input type="number" min="10" max="95" name="revenue_share_pct" value="70"></div>
          </div>
          <div style="display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;margin-top:8px">
            <label style="font-size:13px"><input type="checkbox" name="publish_now" value="1" checked> 解析通过后直接上架至 EcoFlow 生态市场</label>
            <button type="submit" class="btn btn-primary">✨ 运行 AI 自适应导入并上架</button>
          </div>
        </form>

        <?php if (is_array($lastAdapted)): ?>
        <details open style="margin-top:14px">
          <summary style="cursor:pointer;font-weight:700;color:var(--accent)">查看 AI 自动生成的 openflow-plugin.json v3 清单（<?=htmlspecialchars((string)$lastAdapted['slug'])?>）</summary>
          <pre style="max-height:220px;overflow:auto;font-size:11.5px;background:var(--surface-2);padding:10px;border-radius:10px;border:1px solid var(--border);margin-top:8px"><?=htmlspecialchars((string)json_encode($lastAdapted['manifest'] ?? [], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES))?></pre>
        </details>
        <?php endif; ?>
      </div>

      <!-- 2. 定向邀请外部生态工具入驻（分发 / 发布 / Agent / MCP / AI 供应商） -->
      <div class="card" style="margin-bottom:16px">
        <h2 style="margin:0 0 4px">💌 邀请外部工具入驻成为 EcoFlow 生态插件</h2>
        <p class="text-sm text-muted" style="margin:0 0 12px">向现有分发工具、发布工具、Agent 工具、MCP 工具、AI 供应商发出专属入驻邀请码；对方凭码调用 <code>POST /api/ecoflow?action=invite_redeem</code> 即可自动完成 AI 适配并进入上架审核。</p>
        <form method="post" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(175px,1fr));gap:10px;align-items:end">
          <?=csrf_field()?>
          <input type="hidden" name="ef_act" value="create_invite">
          <div class="field" style="margin:0"><label>受邀工具 / 厂商名称 *</label><input name="partner_name" required placeholder="如：Dify / 飞书多维表格 / DeepSeek"></div>
          <div class="field" style="margin:0"><label>生态角色</label>
            <select name="invite_kind">
              <?php foreach ($toolKinds as $tk => $tv): ?>
              <option value="<?=htmlspecialchars($tk)?>"><?=htmlspecialchars($tv['icon'] . ' ' . $tv['label'])?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="field" style="margin:0"><label>开发者分成 %</label><input type="number" name="invite_share" value="70" min="10" max="95"></div>
          <div class="field" style="margin:0"><label>合作说明</label><input name="invite_note" placeholder="如：优先推荐至触达 MFlow 槽位"></div>
          <div><button type="submit" class="btn btn-primary" style="width:100%">生成入驻邀请码</button></div>
        </form>

        <?php if (is_array($lastInvite) && !empty($lastInvite['invite']['code'])): ?>
        <div style="margin-top:12px;padding:10px 14px;border-radius:10px;background:var(--surface-2);border:1px solid var(--border);font-size:13px">
          邀请码：<code style="font-weight:800"><?=htmlspecialchars((string)$lastInvite['invite']['code'])?></code>
          · 自助入驻链接：<code><?=htmlspecialchars((string)$lastInvite['invite_url'])?></code>
        </div>
        <?php endif; ?>

        <?php if (!empty($invites)): ?>
        <div style="margin-top:14px;overflow:auto">
          <table>
            <thead><tr><th>邀请码</th><th>受邀伙伴</th><th>品类 / 槽位</th><th>分成</th><th>状态</th><th>创建时间</th></tr></thead>
            <tbody>
              <?php foreach (array_slice($invites, 0, 12) as $inv): ?>
              <tr>
                <td class="mono"><strong><?=htmlspecialchars((string)$inv['code'])?></strong></td>
                <td><?=htmlspecialchars((string)$inv['partner_name'])?></td>
                <td class="text-sm"><?=htmlspecialchars(($toolKinds[$inv['tool_kind']]['label'] ?? (string)$inv['tool_kind']) . ' · ' . (string)$inv['target_slot'])?></td>
                <td class="mono"><?=(int)$inv['revenue_share_pct']?>%</td>
                <td><span class="badge <?=($inv['status'] ?? '') === 'redeemed' ? 'badge-green' : 'badge-gray'?>"><?=($inv['status'] ?? '') === 'redeemed' ? '已入驻' : '待入驻'?></span></td>
                <td class="mono text-xs text-muted"><?=htmlspecialchars(substr((string)$inv['created_at'], 0, 16))?></td>
              </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
        <?php endif; ?>
      </div>

      <!-- 3. 已适配生态插件列表 -->
      <div class="card">
        <h2 style="margin:0 0 10px">📦 EcoFlow 自适应生态插件目录（<?=count($ecoPlugins)?>）</h2>
        <?php if (empty($ecoPlugins)): ?>
          <?=empty_state('还没有自适应导入的生态插件', '在上方输入任意分发工具、发布工具、Agent/MCP 工具或 AI 供应商链接，AI Agent 将自动生成标准 v3 插件清单并支持免费或付费上架。', '✨ 立即导入首个工具', '#ef-adapt-form')?>
        <?php else: ?>
        <div style="overflow:auto">
          <table>
            <thead><tr><th>插件</th><th>品类 / TIPS 槽位</th><th>官方评测打分与建议</th><th>定价 & PayFlow Offer</th><th>状态</th><th>操作</th></tr></thead>
            <tbody>
              <?php foreach ($ecoPlugins as $ep):
                $adv = $ecoAdvisories[(string)$ep['id']] ?? eco_advisory_evaluate($ep);
                $advGrade = (string)($adv['grade'] ?? 'B');
                $advScore = (int)($adv['total_score'] ?? 0);
                $advBadge = in_array($advGrade, ['A+', 'A'], true) ? 'badge-green' : ($advGrade === 'Risk' ? 'badge-red' : 'badge-yellow');
              ?>
              <tr>
                <td>
                  <strong><?=htmlspecialchars((string)$ep['name'])?></strong>
                  <div class="text-xs text-muted mono">
                    <?=htmlspecialchars((string)$ep['slug'])?> · <?=htmlspecialchars((string)$ep['vendor_name'])?>
                    <?php if (!empty($ep['manifest']['source']['stars'])): ?> · ★<?=number_format((int)$ep['manifest']['source']['stars'])?><?php endif; ?>
                    <?php if (!empty($ep['manifest']['source']['license'])): ?> · <?=htmlspecialchars((string)$ep['manifest']['source']['license'])?><?php endif; ?>
                  </div>
                  <div class="text-xs text-muted"><?=htmlspecialchars(mb_substr((string)$ep['description'], 0, 72))?></div>
                  <?php if (!empty($ep['source_url']) && str_starts_with((string)$ep['source_url'], 'http')): ?>
                  <div class="text-xs" style="margin-top:3px">
                    <a href="<?=htmlspecialchars((string)$ep['source_url'])?>" target="_blank" rel="noopener" style="color:var(--accent)">GitHub 仓库 ↗</a>
                    · <a href="/marketplace?view=plugin&id=<?=urlencode((string)$ep['slug'])?>" target="_blank" rel="noopener" style="color:var(--accent)">市场详情与 Agent 引导词 ↗</a>
                  </div>
                  <?php endif; ?>
                </td>
                <td class="text-sm">
                  <span class="badge badge-gray"><?=htmlspecialchars($toolKinds[$ep['tool_kind']]['label'] ?? (string)$ep['tool_kind'])?></span>
                  <div class="text-xs text-muted" style="margin-top:3px"><?=htmlspecialchars($areaLabels[$ep['tips_area']] ?? (string)$ep['tips_area'])?> · <code><?=htmlspecialchars((string)$ep['slot'])?></code></div>
                </td>
                <td class="text-sm" style="max-width:260px">
                  <span class="badge <?=$advBadge?>"><?=htmlspecialchars($advGrade)?> · <?=$advScore?>/100</span>
                  <div class="text-xs text-muted" style="margin-top:3px"><?=htmlspecialchars(mb_substr((string)($adv['advisory']['verdict'] ?? ''), 0, 68))?></div>
                </td>
                <td class="text-sm">
                  <?php if (($ep['pricing_mode'] ?? 'free') === 'free'): ?>
                    <span class="badge badge-green">免费 ¥0</span>
                  <?php else: ?>
                    <strong>¥<?=number_format((float)$ep['price'], 2)?></strong>
                    <span class="text-xs text-muted"><?=($ep['pricing_mode'] ?? '') === 'subscription' ? ('/' . (int)$ep['billing_days'] . '天') : '买断'?></span>
                    <?php if (!empty($ep['offer_slug'])): ?><div class="text-xs mono text-muted">Offer: <?=htmlspecialchars((string)$ep['offer_slug'])?></div><?php endif; ?>
                  <?php endif; ?>
                </td>
                <td><span class="badge <?=($ep['status'] ?? '') === 'published' ? 'badge-green' : (($ep['status'] ?? '') === 'private_installed' ? 'badge-gray' : 'badge-yellow')?>"><?=($ep['status'] ?? '') === 'private_installed' ? '自有后台已装' : htmlspecialchars((string)$ep['status'])?></span></td>
                <td style="white-space:nowrap">
                  <?php if (($ep['status'] ?? '') === 'private_installed'): ?>
                  <form method="post" style="display:inline;margin:0">
                    <?=csrf_field()?>
                    <input type="hidden" name="ef_act" value="publish_private">
                    <input type="hidden" name="plugin_slug" value="<?=htmlspecialchars((string)$ep['slug'])?>">
                    <button type="submit" class="btn btn-primary btn-sm">上架市场</button>
                  </form>
                  <?php else: ?>
                  <form method="post" style="display:inline;margin:0">
                    <?=csrf_field()?>
                    <input type="hidden" name="ef_act" value="set_status">
                    <input type="hidden" name="plugin_id" value="<?=htmlspecialchars((string)$ep['id'])?>">
                    <input type="hidden" name="next_status" value="<?=($ep['status'] ?? '') === 'published' ? 'disabled' : 'published'?>">
                    <button type="submit" class="btn btn-ghost btn-sm"><?=($ep['status'] ?? '') === 'published' ? '下架' : '上架'?></button>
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

    <?php elseif ($tab === 'payflow'): ?>
      <div class="card">
        <div style="display:flex;align-items:center;justify-content:space-between;gap:10px;flex-wrap:wrap;margin-bottom:12px">
          <div>
            <h2 style="margin:0 0 4px">💰 芭乐 Pay · PayFlow 统一交易与商业变现</h2>
            <p class="text-sm text-muted" style="margin:0">四通道自动收款、全品类 Offer 权益包、订阅自动重试、分销结算与财务核账。</p>
          </div>
          <a class="btn btn-primary btn-sm" href="/commerce">进入 PayFlow 统一交易中心 →</a>
        </div>
        <div class="ef-grid">
          <a class="ef-card" href="/commerce?tab=finance"><strong>📊 财务看板</strong><span class="text-xs text-muted">全渠道营收、净收入、退款与提现统计</span></a>
          <a class="ef-card" href="/commerce?tab=orders"><strong>🧾 四通道订单</strong><span class="text-xs text-muted">支付宝 / 微信 / Stripe / USDT / 人工收款统一订单</span></a>
          <a class="ef-card" href="/commerce?tab=exceptions"><strong>🚨 异常订单核账</strong><span class="text-xs text-muted">掉单补发、差额预警与人工闭环核销</span></a>
          <a class="ef-card" href="/commerce?tab=subscriptions"><strong>🔁 统一订阅与重试</strong><span class="text-xs text-muted">自动续费周期、宽限期提醒与扣款重试</span></a>
          <a class="ef-card" href="/mall"><strong>🛍️ 商城与商品目录</strong><span class="text-xs text-muted">数字商品、API 套餐、优惠券与商城设置</span></a>
          <a class="ef-card" href="/membership"><strong>👑 会员体系与订阅</strong><span class="text-xs text-muted">会员等级权益与订阅状态管理</span></a>
          <a class="ef-card" href="/distribution"><strong>🤝 分销与佣金结算</strong><span class="text-xs text-muted">裂变伙伴 /partner 推广返佣、结算与 API 分佣</span></a>
          <a class="ef-card" href="/ecom-reports"><strong>📈 电商经营报表</strong><span class="text-xs text-muted">商品转化、复购率与客单价趋势报表</span></a>
        </div>
      </div>

    <?php elseif ($tab === 'learnflow'): ?>
      <div class="card">
        <div style="display:flex;align-items:center;justify-content:space-between;gap:10px;flex-wrap:wrap;margin-bottom:12px">
          <div>
            <h2 style="margin:0 0 4px">🎓 林下学院 · LearnFlow 课程与活动交付</h2>
            <p class="text-sm text-muted" style="margin:0">原触达阶段的「学院与活动」已完整归入 EcoFlow 商业交付体系，与 PayFlow 自动开课/退款撤权、结业裂变深度联动。</p>
          </div>
          <a class="btn btn-primary btn-sm" href="/manage-courses">进入林下学院 LearnFlow →</a>
        </div>
        <div class="ef-grid">
          <a class="ef-card" href="/manage-courses"><strong>📚 课程与训练营</strong><span class="text-xs text-muted">课程目录、章节内容、训练营排期与结业证书</span></a>
          <a class="ef-card" href="/manage-courses?tab=enrollments"><strong>🎓 学员学籍与进度</strong><span class="text-xs text-muted">购买自动开课、学习健康度监测与结业自动转推广伙伴</span></a>
          <a class="ef-card" href="/manage-events"><strong>🗓️ 线上/线下活动</strong><span class="text-xs text-muted">沙龙、工作坊、训练营公开课报名与签到</span></a>
          <a class="ef-card" href="/manage-live"><strong>📡 直播中心</strong><span class="text-xs text-muted">直播排期、推流管理与回放沉淀</span></a>
          <a class="ef-card" href="/manage-consultation"><strong>💬 1v1 付费咨询</strong><span class="text-xs text-muted">专家时段预约、咨询履约与复购转化</span></a>
          <a class="ef-card" href="/manage-navigation"><strong>🧭 增长导航</strong><span class="text-xs text-muted">面向学员与访客的精选工具/资源导航目录</span></a>
        </div>
      </div>

    <?php elseif ($tab === 'crm'): ?>
      <div class="card">
        <div style="display:flex;align-items:center;justify-content:space-between;gap:10px;flex-wrap:wrap;margin-bottom:12px">
          <div>
            <h2 style="margin:0 0 4px">🤝 EcoFlow CRM · 客户与商机全生命周期</h2>
            <p class="text-sm text-muted" style="margin:0">承接超越 PayFlow 与 LearnFlow 范畴的线索公海、B2B 企业客户、客户 360° 全景档案、收款链接与激活码交付。</p>
          </div>
          <a class="btn btn-primary btn-sm" href="/crm">进入 CRM 线索管理 →</a>
        </div>
        <div class="ef-grid">
          <a class="ef-card" href="/crm"><strong>📋 CRM 线索与公海</strong><span class="text-xs text-muted">线索评分、阶段跟进、销售分配与成交转化</span></a>
          <a class="ef-card" href="/orgs"><strong>🏢 企业客户（B2B 组织）</strong><span class="text-xs text-muted">大客户档案、联系人关联与团购/企业版跟进</span></a>
          <a class="ef-card" href="/person"><strong>🪪 客户 360° 档案</strong><span class="text-xs text-muted">一屏看全画像、全品类 Offer 权益、/partner 业绩与拍板执行记录</span></a>
          <a class="ef-card" href="/quotes"><strong>🔗 收款链接与报价单</strong><span class="text-xs text-muted">定制化报价单与一键直付收款链接</span></a>
          <a class="ef-card" href="/activation"><strong>🔑 激活码与兑换发放</strong><span class="text-xs text-muted">批量生成课程/会员/软件 License 兑换码</span></a>
        </div>
      </div>
    <?php endif; ?>
  </div>
</div>
<?php admin_footer(); ?>
