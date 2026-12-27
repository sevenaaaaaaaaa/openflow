<?php
/**
 * 风媒 MFlow · 触达内容全量工作台（/content-hub）
 *
 * 将原分散在左侧的「内容中心 / 内容生产 / 内容日历 / 内容结构 / 素材库 / SEO 与 GEO / 数据进出」
 * 全量收口为风媒 MFlow 单一入口，并内置官方标杆插件「成章 ConFlow（Litmus 双向导入/导出）」。
 */
require_once __DIR__ . '/config.php';
require_login();

/** 经典内容库子页映射（继续保留 OF_EMBED 零重复渲染，兼容所有旧链接 ?tab=articles|pages|downloads|podcasts） */
function content_hub_tabs(): array {
    return [
        'articles'  => ['文章',     'articles.php',   'articles'],
        'pages'     => ['页面',     'pages-list.php', 'settings'],
        'downloads' => ['下载',     'downloads.php',  'downloads'],
        'podcasts'  => ['播客视频', 'podcasts.php',   'settings'],
    ];
}

$legacySubTabs = content_hub_tabs();
$allowedLegacy = [];
foreach ($legacySubTabs as $k => $t) {
    if (!function_exists('has_perm') || has_perm($t[2])) $allowedLegacy[$k] = $t;
}

// 顶层 7 大域标签（全量承载风媒 MFlow 所有能力）
$topDomains = [
    'mflow'     => '生产看板 · MFlow',
    'articles'  => '内容库',
    'calendar'  => '内容日历与创作',
    'structure' => '结构与多语言',
    'assets'    => '素材库 DAM',
    'seo'       => 'SEO 与 GEO',
    'io'        => '数据进出 · ConFlow',
];

$tab = (string)($_GET['tab'] ?? 'mflow');
$isLegacyLibraryTab = isset($allowedLegacy[$tab]);
if (!$isLegacyLibraryTab && !isset($topDomains[$tab])) {
    $tab = 'mflow';
}
$activeDomain = $isLegacyLibraryTab ? 'articles' : $tab;

define('OF_EMBED', 1);

// SEO 与 GEO 附带能力（SEO 环比报告 / 外部情报 / 14 天验证）—— 原 inFlow 单独入口收归此处，信号同步给 inFlow Glance
$seoSub = 'tools';
$seoPost = ['msg' => '', 'type' => 'success', 'report' => null];
if ($tab === 'seo') {
    require_once dirname(__DIR__) . '/lib/MFlowSeoSignals.php';
    $seoSub = (string)($_GET['sub'] ?? 'tools');
    if (!isset(mflow_seo_subs()[$seoSub])) $seoSub = 'tools';
    $seoPost = mflow_seo_handle_post();
}

$conflowEnabled = class_exists('PluginSystem') && PluginSystem::is_enabled('conflow-bridge');
$conflowExportResult = null;
$hubMsg = '';
$hubMsgType = 'success';

// 支持在「数据进出 · ConFlow」页签直接一键导出文章为 Litmus Markdown 包
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && isset($_POST['mflow_io_act'])) {
    csrf_verify();
    $ioAct = (string)$_POST['mflow_io_act'];
    if ($ioAct === 'conflow_export') {
        $aid = trim((string)($_POST['article_id'] ?? ''));
        $cfPlugin = dirname(__DIR__) . '/plugins/conflow-bridge/plugin.php';
        if (is_file($cfPlugin)) require_once $cfPlugin;
        if (function_exists('conflow_export_article_to_litmus')) {
            $res = conflow_export_article_to_litmus($aid);
            $conflowExportResult = $res;
            $hubMsgType = !empty($res['ok']) ? 'success' : 'error';
            $hubMsg = !empty($res['ok'])
                ? '已通过 ConFlow 插件导出为 Litmus 标准 Markdown 包：' . (string)($res['filename'] ?? '')
                : ('导出失败：' . (string)($res['error'] ?? '未找到文章'));
        }
        $tab = 'io';
        $activeDomain = 'io';
    }
}

admin_header('风媒 MFlow · 内容全量中心');
?>
<div class="admin-layout">
  <?php admin_sidebar('content-hub'); ?>
  <div class="main">
    <div style="display:flex;align-items:flex-end;justify-content:space-between;gap:12px;flex-wrap:wrap">
      <div>
        <div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap">
          <h1 style="margin-bottom:0">风媒 MFlow</h1>
          <span class="of-flow-banner-tag">触达 Touch · 全量内容引擎</span>
        </div>
        <p class="sub" style="margin-top:4px">内容生产看板、内容库、内容日历、内容结构、素材库 DAM、SEO/GEO 与数据进出（含官方 ConFlow × Litmus 插件）统一归口</p>
      </div>
      <div style="display:flex;gap:8px;flex-wrap:wrap">
        <a class="btn btn-primary btn-sm" href="/article-edit">✍️ 写文章</a>
        <a class="btn btn-ghost btn-sm" href="/create">🎬 创作台</a>
        <a class="btn btn-ghost btn-sm" href="/ecoflow?tab=ecosystem">🧩 扩展内容插件</a>
      </div>
    </div>

    <div class="hub-tabs" id="hubTabs">
      <?php foreach ($topDomains as $dk => $dl): ?>
        <a class="hub-tab<?= $dk === $activeDomain ? ' on' : '' ?>" href="/content-hub?tab=<?=urlencode($dk)?>"><?=htmlspecialchars($dl)?></a>
      <?php endforeach; ?>
      <div class="hub-actions" id="hubActions"></div>
    </div>

    <?php require_once dirname(__DIR__) . '/includes/intent-canvas-widget.php'; render_intent_canvas_widget(['scope' => 'touch', 'expanded' => false, 'title' => '✨ 风媒 MFlow · Agent 能力画布：描述你的内容/分发/SEO 需求，画布直执并保存为 Flow']); ?>

    <?php if ($hubMsg !== ''): ?><?=msg($hubMsgType, $hubMsg)?><?php endif; ?>

    <?php if ($activeDomain === 'articles' && count($allowedLegacy) > 1): ?>
    <div style="display:flex;gap:6px;flex-wrap:wrap;margin:-8px 0 14px">
      <?php foreach ($allowedLegacy as $lk => $lt): ?>
        <a class="btn <?=$tab === $lk ? 'btn-primary' : 'btn-ghost'?> btn-sm" href="/content-hub?tab=<?=urlencode($lk)?>"><?=htmlspecialchars($lt[0])?></a>
      <?php endforeach; ?>
    </div>
    <?php endif; ?>

    <div class="hub-tab-body">
      <?php if ($tab === 'mflow'): ?>
        <?php
        require_once dirname(__DIR__) . '/lib/MFlowWorkspace.php';
        mflow_render_workspace([
            'base_url'    => '/content-hub',
            'tab_param'   => 'mftab',
            'fixed_query' => ['tab' => 'mflow'],
            'embedded'    => true,
        ]);
        ?>

      <?php elseif ($isLegacyLibraryTab): ?>
        <?php
        $file = __DIR__ . '/' . $allowedLegacy[$tab][1];
        if (is_file($file)) {
            include $file;
        } else {
            echo msg('error', '子页面缺失：' . htmlspecialchars($allowedLegacy[$tab][1]));
        }
        ?>

      <?php elseif ($tab === 'calendar'): ?>
        <?php
        require_once dirname(__DIR__) . '/lib/MFlowFactory.php';
        $allArts = get_articles();
        $scheduledArts = array_values(array_filter($allArts, static fn($a) => !empty($a['publish_at']) || ($a['status'] ?? '') === 'published'));
        usort($scheduledArts, static fn($a, $b) => strcmp((string)(($b['publish_at'] ?? '') ?: ($b['created_at'] ?? '')), (string)(($a['publish_at'] ?? '') ?: ($a['created_at'] ?? ''))));
        $mfScheduled = function_exists('mflow_task_list') ? mflow_task_list([], 20) : [];
        ?>
        <div class="card" style="margin-bottom:16px">
          <div style="display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;margin-bottom:12px">
            <div>
              <h2 style="margin:0 0 4px">📅 内容日历与生产矩阵</h2>
              <p class="text-sm text-muted" style="margin:0">内容日历已正式归入风媒 MFlow：同一工作台统筹排期、创作台、热点雷达、产品发现与多渠道分发。</p>
            </div>
            <a class="btn btn-primary btn-sm" href="/content-calendar">打开完整拖拽日历视图 →</a>
          </div>
          <div class="mf-hub-grid">
            <?php foreach ([
                ['/content-calendar', '📅 内容日历（拖拽排期）', '按月/周排布文章、定时发布与活动时间线'],
                ['/create',           '🎬 创作台',               '专栏长文 · 视频脚本 · 演示幻灯片'],
                ['/trend-radar',      '🔥 热点雷达',             '多源热点抓取 → 一键汇入 MFlow 选题池'],
                ['/product-scout',    '🔎 产品发现',             '每日开源/商业产品追踪 → MFlow 选题池'],
                ['/tasks',            '📋 生产任务',             '内容产线任务清单与 Teams+ 协同边界'],
                ['/publish',          '🚀 内容分发',             '一键同步多平台发布记录与状态'],
                ['/channels',         '📡 分发渠道',             '配置微信公众号 / 知乎 / 小红书 / 掘金 / X 等通道'],
                ['/help-center',      '📖 帮助中心',             '产品指南、FAQ 与分类文档'],
                ['/version-diff',     '🔀 版本对比',             '文章历史版本差异审阅与回滚'],
                ['/collaborators',    '🤝 外部协作',             '邀请外部作者/审核人参与 MFlow 供稿'],
            ] as [$u, $t, $d]): ?>
            <a class="mf-hub-card" href="<?=htmlspecialchars($u)?>"><strong><?=htmlspecialchars($t)?></strong><span><?=htmlspecialchars($d)?></span></a>
            <?php endforeach; ?>
          </div>
        </div>

        <div class="card">
          <h3 style="margin:0 0 10px">近期排期与已发内容（最近 10 条）</h3>
          <?php if (empty($scheduledArts) && empty($mfScheduled)): ?>
            <?=empty_state('暂无排期记录', '可以在内容日历中拖拽排期，或直接写一篇新文章加入风媒 MFlow 产线。', '✍️ 写第一篇文章', '/article-edit')?>
          <?php else: ?>
            <table>
              <thead><tr><th>标题</th><th>来源 / 阶段</th><th>计划 / 发布时间</th><th>状态</th><th>操作</th></tr></thead>
              <tbody>
                <?php foreach (array_slice($scheduledArts, 0, 8) as $sa): ?>
                <tr>
                  <td><strong><?=htmlspecialchars((string)($sa['title'] ?? ''))?></strong></td>
                  <td><span class="badge badge-gray">文章</span></td>
                  <td class="mono text-sm"><?=htmlspecialchars(substr((string)(($sa['publish_at'] ?? '') ?: ($sa['created_at'] ?? '')), 0, 16))?></td>
                  <td><span class="badge <?=($sa['status'] ?? '') === 'published' ? 'badge-green' : 'badge-yellow'?>"><?=htmlspecialchars((string)($sa['status'] ?? 'draft'))?></span></td>
                  <td><a class="btn btn-ghost btn-sm" href="/article-edit?id=<?=urlencode((string)($sa['id'] ?? ''))?>">编辑</a></td>
                </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          <?php endif; ?>
        </div>

      <?php elseif ($tab === 'structure'): ?>
        <div class="card" style="margin-bottom:16px">
          <h2 style="margin:0 0 4px">🗂️ 内容结构、多语言与社区治理</h2>
          <p class="text-sm text-muted" style="margin:0 0 14px">统一维护站点的分类、专题、作者、自定义内容类型（CPT）、多维视图、多语言翻译及站内推荐/社区审核。</p>
          <div class="mf-hub-grid">
            <?php foreach ([
                ['/categories?type=article', '📂 分类管理',       '文章、下载、课程统一分类树'],
                ['/manage-topics',           '🏷️ 专题聚合',       '系列专题策划与内容归组'],
                ['/manage-authors',          '✍️ 作者管理',       '主理人、特约作者与专栏署名'],
                ['/cpt',                     '🧱 自定义内容类型', '扩展案例库、工具库、模板库等结构化模型'],
                ['/table-views',             '📊 多维表格视图',   '表格 · 看板 · 日历 · 甘特图多视图切换'],
                ['/content-i18n',            '🌍 内容多语言',     '多语种版本映射与翻译同步'],
                ['/community-config',        '🏠 社区与展示配置', '站点频道、精选布局与展示开关'],
                ['/featured',                '⭐ 推荐位与广告',   '首页推荐位 · 站内投放 · 广告位管理'],
                ['/community-mod',           '💬 社区与评论治理', '帖子管理 · 评论审核 · 风控与举报'],
                ['/approvals',               '✅ 内容与资质审核', '外部投稿审核与审核规则配置'],
            ] as [$u, $t, $d]): ?>
            <a class="mf-hub-card" href="<?=htmlspecialchars($u)?>"><strong><?=htmlspecialchars($t)?></strong><span><?=htmlspecialchars($d)?></span></a>
            <?php endforeach; ?>
          </div>
        </div>

      <?php elseif ($tab === 'assets'): ?>
        <div class="card">
          <h2 style="margin:0 0 4px">🖼️ 素材库 DAM</h2>
          <p class="text-sm text-muted" style="margin:0 0 14px">全站图片、音视频、品牌素材与免费正版图库统一收纳进风媒 MFlow 素材底座。</p>
          <div class="mf-hub-grid">
            <a class="mf-hub-card" href="/dam"><strong>💎 数字资产库 DAM</strong><span>品牌素材分类、标签检索、R2/CDN 同步与复用统计</span></a>
            <a class="mf-hub-card" href="/media"><strong>📁 多媒体上传与管理</strong><span>本地与对象存储媒体文件批量管理</span></a>
            <a class="mf-hub-card" href="/stock-photos"><strong>📷 免费正版图库</strong><span>一键搜图、配封面与自动归档入库</span></a>
          </div>
        </div>

      <?php elseif ($tab === 'seo'): ?>
        <?php
        $seoReportCount = count(seo_report_list('', 100));
        require_once dirname(__DIR__) . '/lib/InFlowWorkspace.php';
        $seoIfMetrics = inflow_cdp_metrics();
        $seoCounts = ['reports' => $seoReportCount, 'feed' => $seoIfMetrics['insights'], 'verify' => $seoIfMetrics['pending_verifs']];
        ?>
        <div style="display:flex;gap:6px;flex-wrap:wrap;align-items:center;margin:0 0 14px">
          <?php foreach (mflow_seo_subs() as $sk => $sl): ?>
          <a class="btn <?=$seoSub === $sk ? 'btn-primary' : 'btn-ghost'?> btn-sm" href="<?=htmlspecialchars(mflow_seo_url($sk))?>"><?=htmlspecialchars($sl)?><?=isset($seoCounts[$sk]) ? ' (' . (int)$seoCounts[$sk] . ')' : ''?></a>
          <?php endforeach; ?>
          <span class="text-sm text-muted" style="margin-left:auto">报告环比、衰减页、情报与验证状态自动同步到 <a href="/insights?tab=glance">inFlow Glance</a></span>
        </div>
        <?php if ($seoPost['msg'] !== ''): ?><?=msg($seoPost['type'], $seoPost['msg'])?><?php endif; ?>

        <?php if ($seoSub === 'reports'): ?>
          <?php mflow_seo_render_reports($seoPost['report']); ?>
        <?php elseif ($seoSub === 'feed' || $seoSub === 'verify'): ?>
          <?php inflow_render_workspace(['base_url' => '/content-hub', 'fixed_query' => ['tab' => 'seo'], 'sub_param' => 'sub', 'sub' => $seoSub, 'embedded' => true, 'render_tabs' => false]); ?>
        <?php else: ?>
        <div class="card">
          <h2 style="margin:0 0 4px">🔍 SEO 与 GEO 增长引擎</h2>
          <p class="text-sm text-muted" style="margin:0 0 14px">覆盖搜索引擎优化、大模型引用监控（GEO）、舆情监测以及用户问卷与 NPS 反馈采集。</p>
          <div class="mf-hub-grid">
            <?php foreach ([
                ['/seo-center',                  '🔎 SEO 中心',        '站点 SEO 体检 · 批量优化 · 重定向 · 结构化数据 · 爬虫洞察'],
                ['/geo',                         '🤖 GEO 话题监控',    '追踪 ChatGPT / Perplexity / 豆包 等 AI 搜索引用表现'],
                ['/content-hub?tab=mflow&mftab=global', '🌐 10 语言 & AI 引用缺口', 'MFlow 原生多语种重写与 AI 引用缺口自动建稿'],
                ['/sentiment',                   '💬 舆情监测',        '全网品牌口碑与竞品讨论热度跟踪'],
                ['/manage-survey',               '📝 问卷调研',        '调研表单设计与回收统计（/survey-stats）'],
                ['/manage-nps',                  '⭐ NPS 口碑评分',    '净推荐值采集，联动裂变飞轮自动邀请推广伙伴'],
                [mflow_seo_url('reports'),       '📈 SEO 环比周/月报', 'RULES-10 强制环比报告，衰减页自动回炉 MFlow'],
                [mflow_seo_url('feed'),          '📡 外部情报流',      '外部趋势 / 竞品 / AI 引用情报，一键推入主线'],
                [mflow_seo_url('verify'),        '⏱️ 14 天效果验证',   '情报动作上线后 14 天回看是否有效并回流 CDP'],
            ] as [$u, $t, $d]): ?>
            <a class="mf-hub-card" href="<?=htmlspecialchars($u)?>"><strong><?=htmlspecialchars($t)?></strong><span><?=htmlspecialchars($d)?></span></a>
            <?php endforeach; ?>
          </div>
        </div>
        <?php endif; ?>

      <?php elseif ($tab === 'io'): ?>
        <?php
        $recentArts = array_slice(get_articles(), 0, 20);
        $cfImports = is_file(DATA_DIR . '/plugins/conflow-bridge/imports.json')
            ? json_read(DATA_DIR . '/plugins/conflow-bridge/imports.json')
            : [];
        ?>
        <!-- 官方标杆插件示范：成章 ConFlow（Litmus 双向内容导入/导出插件） -->
        <div class="card" style="margin-bottom:16px;border-left:4px solid var(--accent)">
          <div style="display:flex;align-items:flex-start;justify-content:space-between;gap:12px;flex-wrap:wrap;margin-bottom:12px">
            <div>
              <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap">
                <h2 style="margin:0">🧩 官方示范插件 · 成章 ConFlow（Litmus 内容导入/导出）</h2>
                <span class="badge <?=$conflowEnabled ? 'badge-green' : 'badge-gray'?>"><?=$conflowEnabled ? '已启用 · 挂载 MFlow' : '未启用（可在插件中心开启）'?></span>
              </div>
              <p class="text-sm text-muted" style="margin:6px 0 0">ConFlow 作为 Litmus 知识 OS 的官方内容加工引擎，以标准插件形态挂在风媒 MFlow 内：支持<b>导入</b>（视频/Litmus Markdown/幻灯片 → MFlow 看板与草稿箱）与<b>导出</b>（MFlow 文章 → Litmus 标准 Frontmatter Markdown 包）。</p>
            </div>
            <div style="display:flex;gap:8px;flex-wrap:wrap">
              <a class="btn btn-primary btn-sm" href="/plugin-admin/conflow-bridge">打开 ConFlow 插件控制台</a>
              <a class="btn btn-ghost btn-sm" href="/ecoflow?tab=ecosystem">查看 EcoFlow 插件生态 →</a>
            </div>
          </div>

          <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(280px,1fr));gap:12px">
            <div style="padding:14px;border:1px solid var(--border);border-radius:10px;background:var(--surface-2)">
              <div style="font-weight:700;margin-bottom:6px">⬇️ 导入至 MFlow（来自 Litmus / ConFlow）</div>
              <div class="text-xs text-muted" style="margin-bottom:10px">已累计通过 ConFlow 导入 <b><?=count($cfImports)?></b> 条内容产物（自动入草稿箱、/deck 幻灯片库与 MFlow 质检列）。</div>
              <a class="btn btn-ghost btn-sm" href="/plugin-admin/conflow-bridge">提交视频或 Litmus 导入任务 →</a>
            </div>
            <div style="padding:14px;border:1px solid var(--border);border-radius:10px;background:var(--surface-2)">
              <div style="font-weight:700;margin-bottom:6px">⬆️ 导出至 Litmus（MFlow → Markdown 知识库）</div>
              <form method="post" style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;margin:0">
                <?=csrf_field()?>
                <input type="hidden" name="mflow_io_act" value="conflow_export">
                <select name="article_id" style="flex:1;min-width:160px;height:34px;padding:0 8px;border:1px solid var(--border);border-radius:8px;background:var(--surface);color:var(--fg)">
                  <?php if (empty($recentArts)): ?><option value="">暂无文章可导出</option><?php endif; ?>
                  <?php foreach ($recentArts as $ra): ?>
                  <option value="<?=htmlspecialchars((string)($ra['id'] ?? ''))?>"><?=htmlspecialchars((string)($ra['title'] ?? $ra['id'] ?? ''))?></option>
                  <?php endforeach; ?>
                </select>
                <button type="submit" class="btn btn-primary btn-sm" <?=empty($recentArts) ? 'disabled' : ''?>>导出 Litmus 包</button>
              </form>
              <?php if (is_array($conflowExportResult) && !empty($conflowExportResult['ok'])): ?>
              <details open style="margin-top:10px">
                <summary class="text-xs" style="cursor:pointer;font-weight:700;color:var(--accent)">查看导出的 Litmus Markdown（<?=htmlspecialchars((string)$conflowExportResult['filename'])?>）</summary>
                <pre style="max-height:180px;overflow:auto;font-size:11px;background:var(--surface);padding:8px;border-radius:8px;border:1px solid var(--border);margin-top:6px"><?=htmlspecialchars((string)($conflowExportResult['markdown'] ?? ''))?></pre>
              </details>
              <?php endif; ?>
            </div>
          </div>
        </div>

        <div class="card">
          <h3 style="margin:0 0 10px">🔄 通用数据进出与迁移工具</h3>
          <div class="mf-hub-grid">
            <a class="mf-hub-card" href="/ingest"><strong>📥 外部导入（Ingest）</strong><span>批量导入 Markdown / RSS / URL / Notion / 第三方文章</span></a>
            <a class="mf-hub-card" href="/data-export"><strong>📤 数据导出</strong><span>整站文章、页面、SEO 与结构化 JSON/Markdown 备份导出</span></a>
            <a class="mf-hub-card" href="/migrate"><strong>🚚 数据迁移</strong><span>从 WordPress / Ghost / Hexo / Typecho 一键迁入 OpenFlow</span></a>
          </div>
        </div>
      <?php endif; ?>
    </div>
  </div>
</div>

<style>
.hub-tabs{display:flex;align-items:flex-end;gap:2px;margin:10px 0 18px;border-bottom:1px solid var(--border);overflow-x:auto}
.hub-tab{padding:10px 14px;font-size:13.5px;font-weight:600;color:var(--muted);text-decoration:none;border-bottom:2px solid transparent;margin-bottom:-1px;transition:.15s;border-radius:8px 8px 0 0;white-space:nowrap}
.hub-tab:hover{color:var(--fg);background:var(--hover)}
.hub-tab.on{color:var(--accent);border-bottom-color:var(--accent)}
.hub-actions{margin-left:auto;display:flex;gap:8px;padding-bottom:8px}
.hub-actions:empty{display:none}
.mf-hub-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(230px,1fr));gap:10px}
.mf-hub-card{display:flex;flex-direction:column;gap:4px;padding:13px 15px;border:1px solid var(--border);border-radius:11px;background:var(--surface-2);text-decoration:none;color:inherit;transition:.15s}
.mf-hub-card:hover{border-color:var(--accent);background:var(--surface)}
.mf-hub-card strong{font-size:13.5px}
.mf-hub-card span{font-size:12px;color:var(--muted);line-height:1.45}
@media(max-width:840px){.hub-tabs{flex-wrap:wrap}.hub-actions{margin-left:0;width:100%;flex-wrap:wrap;padding:8px 0}}
.hub-tab-body > h1:first-child{display:none}
.hub-tab-body > .flex > h1{display:none}
.hub-sub{font-size:13px;color:var(--muted);margin:-6px 0 14px}
.hub-tab-body .of-subtabs{margin-top:0}
</style>
<script>
(function(){var dst=document.getElementById('hubActions'),body=document.querySelector('.hub-tab-body');if(!dst||!body)return;
 var h1=body.querySelector('h1');if(!h1)return;var head=h1.closest('.flex, .v-head, .page-head')||h1.parentElement;
 var btns=head.querySelectorAll('a.btn, button.btn, .lst-actions > *');if(btns.length){var grp=head.querySelector('.lst-actions, .ml-auto, .flex.gap-2');
   var src=(grp&&grp.querySelectorAll('.btn').length===btns.length)?grp:null;
   if(src){while(src.firstChild)dst.appendChild(src.firstChild);} else btns.forEach(function(b){dst.appendChild(b);});}
 var sub=head.querySelector('p, .v-sub');
 if(sub&&sub.textContent.trim()){var d=document.createElement('p');d.className='hub-sub';d.textContent=sub.textContent.trim();body.insertBefore(d,body.firstChild);}
 head.style.display='none';})();
</script>
<?php admin_footer(); ?>
