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
$seoCenterTab = null;
$seoCenterAllowed = [];
$seoPost = ['msg' => '', 'type' => 'success', 'report' => null];
if ($tab === 'seo') {
    require_once dirname(__DIR__) . '/lib/MFlowSeoSignals.php';
    // 复用 SEO 中心的 tab 定义与权限表，但不在本页重复渲染它的外壳和二级栏
    $GLOBALS['__seo_center_tabs_only'] = true;
    include __DIR__ . '/seo-center.php';
    unset($GLOBALS['__seo_center_tabs_only']);
    foreach (seo_center_tabs() as $seoCk => $seoCt) {
        if (!function_exists('has_perm') || has_perm($seoCt[2])) $seoCenterAllowed[$seoCk] = $seoCt;
    }
    $seoSub = (string)($_GET['sub'] ?? 'tools');
    $seoCenterTab = mflow_seo_center_tab_for_sub($seoSub);
    if (!isset(mflow_seo_subs()[$seoSub])) { $seoSub = 'tools'; $seoCenterTab = null; }
    if ($seoCenterTab !== null && !isset($seoCenterAllowed[$seoCenterTab])) { $seoSub = 'tools'; $seoCenterTab = null; }
    // Google OAuth 回调必须在 admin_header() 输出前处理（回调仍登记在 /seo-center?tab=console，GET 会 302 到这里并保留参数）
    if ($seoCenterTab === 'console' && (isset($_GET['google_callback']) || isset($_GET['google_disconnect']))) {
        require_once dirname(__DIR__) . '/lib/SeoConsole.php';
        require_perm('settings');
        seo_console_handle_google_actions();
    }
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
    <?=admin_page_head([
        'title' => '风媒 MFlow',
        'tag' => '触达 Touch · 全量内容引擎',
        'tagline' => '选题、创作、分发与 SEO，一个内容工作台。',
        'help' => ['title' => 'MFlow 内容中心', 'text' => '内容生产看板、内容库、内容日历、内容结构、素材库 DAM、SEO/GEO 与数据进出（含官方 ConFlow × Litmus 插件）统一归口。'],
        'actions' => [
            ['label' => '✍️ 写文章', 'href' => '/article-edit', 'class' => 'btn btn-primary btn-sm'],
            ['label' => '🎬 创作台', 'href' => '/create', 'class' => 'btn btn-ghost btn-sm'],
        ],
        'more' => [
            ['label' => '🧩 扩展内容插件', 'href' => '/ecoflow?tab=ecosystem'],
        ],
    ]) ?>

    <?php
    $hubTabs = [];
    foreach ($topDomains as $dk => $dl) {
        $hubTabs[] = ['label' => $dl, 'href' => '/content-hub?tab=' . urlencode($dk), 'on' => $dk === $activeDomain];
    }
    echo admin_tab_nav($hubTabs, [
        'id'    => 'hubTabs',
        'aria'  => '风媒 MFlow 功能域',
        'extra' => '<div class="hub-actions" id="hubActions"></div>',
    ]);
    ?>

    <?php require_once dirname(__DIR__) . '/includes/intent-canvas-widget.php'; render_intent_canvas_widget(['scope' => 'touch']); ?>

    <?php if ($hubMsg !== ''): ?><?=msg($hubMsgType, $hubMsg)?><?php endif; ?>

    <?php if ($activeDomain === 'articles' && count($allowedLegacy) > 1): ?>
    <?php
    $legacyTabItems = [];
    foreach ($allowedLegacy as $lk => $lt) {
        $legacyTabItems[] = ['label' => (string)$lt[0], 'href' => '/content-hub?tab=' . urlencode((string)$lk), 'on' => $tab === $lk];
    }
    echo admin_tab_nav($legacyTabItems, ['class' => 'of-flow-tabs-sub', 'aria' => '内容库视图']);
    ?>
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
        $calQuickLinks = [
            ['/create',        '🎬 创作台'],
            ['/trend-radar',   '🔥 热点雷达'],
            ['/product-scout', '🔎 产品发现'],
            ['/tasks',         '📋 生产任务'],
            ['/publish',       '🚀 内容分发'],
            ['/channels',      '📡 分发渠道'],
        ];
        $calMoreLinks = [
            ['/help-center',   '📖 帮助中心'],
            ['/version-diff',  '🔀 版本对比'],
            ['/collaborators', '🤝 外部协作'],
        ];
        ?>
        <div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap;margin-bottom:12px">
          <?php foreach ($calQuickLinks as [$u, $t]): ?>
            <a class="btn btn-ghost btn-sm" href="<?=htmlspecialchars($u)?>"><?=htmlspecialchars($t)?></a>
          <?php endforeach; ?>
          <details style="position:relative">
            <summary class="btn btn-ghost btn-sm" style="list-style:none">更多工具</summary>
            <div style="position:absolute;right:0;top:100%;margin-top:4px;z-index:30;background:var(--surface-strong);border:1px solid var(--border);border-radius:10px;padding:6px;min-width:160px;box-shadow:var(--shadow)">
              <?php foreach ($calMoreLinks as [$u, $t]): ?>
                <a href="<?=htmlspecialchars($u)?>" style="display:block;padding:7px 10px;border-radius:7px;text-decoration:none;color:inherit;font-size:12.5px"><?=htmlspecialchars($t)?></a>
              <?php endforeach; ?>
            </div>
          </details>
        </div>
        <div id="hubCalendar" class="hub-native">
          <?php if (!function_exists('has_perm') || has_perm('settings')): ?>
            <?php (static function (): void { include __DIR__ . '/content-calendar.php'; })(); ?>
          <?php else: ?>
            <?=empty_state('需要设置权限', '内容日历仅对拥有设置权限的管理员开放。', '返回生产看板', '/content-hub?tab=mflow')?>
          <?php endif; ?>
        </div>

      <?php elseif ($tab === 'structure'): ?>
        <?php
        $structurePrimary = [
            ['/categories?type=article', '📂 分类管理',       '文章、下载、课程统一分类树'],
            ['/manage-topics',           '🏷️ 专题聚合',       '系列专题策划与内容归组'],
            ['/manage-authors',          '✍️ 作者管理',       '主理人、特约作者与专栏署名'],
            ['/cpt',                     '🧱 自定义内容类型', '案例库、工具库等结构化模型'],
            ['/content-i18n',            '🌍 内容多语言',     '多语种版本映射与翻译同步'],
            ['/table-views',             '📊 多维表格视图',   '表格 / 看板 / 日历 / 甘特多视图'],
        ];
        $structureGovernance = [
            ['/community-config',        '🏠 社区与展示配置', '站点频道、精选布局与展示开关'],
            ['/featured',                '⭐ 推荐位与广告',   '首页推荐位、站内投放与广告位'],
            ['/community-mod',           '💬 社区与评论治理', '帖子、评论审核与风控举报'],
            ['/approvals',               '✅ 内容与资质审核', '外部投稿审核与审核规则配置'],
        ];
        ?>
        <div class="card of-entry-panel" style="margin-bottom:12px">
          <div class="of-entry-head">
            <h2>🗂️ 内容结构、多语言与社区治理</h2>
            <?=admin_help('内容治理说明', '统一维护站点的分类、专题、作者、自定义内容类型（CPT）、多维视图、多语言翻译及站内推荐/社区审核。')?>
          </div>
          <div class="of-entry-grid">
            <?php foreach ($structurePrimary as [$u, $t, $d]): ?>
            <a class="of-entry-card" href="<?=htmlspecialchars($u)?>" title="<?=htmlspecialchars($t . ' · ' . $d)?>"><strong><?=htmlspecialchars($t)?></strong><span><?=htmlspecialchars($d)?></span></a>
            <?php endforeach; ?>
          </div>
          <details class="of-entry-more">
            <summary>展示与社区治理（<?=count($structureGovernance)?>）</summary>
            <div class="of-entry-links">
              <?php foreach ($structureGovernance as [$u, $t, $d]): ?>
              <a class="btn btn-ghost btn-sm" href="<?=htmlspecialchars($u)?>" title="<?=htmlspecialchars($t . ' · ' . $d)?>"><?=htmlspecialchars($t)?></a>
              <?php endforeach; ?>
            </div>
          </details>
        </div>

      <?php elseif ($tab === 'assets'): ?>
        <div class="card of-entry-panel">
          <div class="of-entry-head">
            <h2>🖼️ 素材库 DAM</h2>
            <?=admin_help('素材库说明', '全站图片、音视频、品牌素材与免费正版图库统一收纳进风媒 MFlow 素材底座。')?>
          </div>
          <div class="mf-hub-grid">
            <a class="mf-hub-card" href="/dam" title="数字资产库 DAM · 品牌素材分类、标签检索、R2/CDN 同步与复用统计"><strong>💎 数字资产库 DAM</strong><span>分类、标签检索、R2/CDN 同步与复用</span></a>
            <a class="mf-hub-card" href="/media" title="多媒体上传与管理 · 本地与对象存储媒体文件批量管理"><strong>📁 多媒体上传与管理</strong><span>本地与对象存储媒体批量管理</span></a>
            <a class="mf-hub-card" href="/stock-photos" title="免费正版图库 · 一键搜图、配封面与自动归档入库"><strong>📷 免费正版图库</strong><span>搜图、配封面与自动归档入库</span></a>
          </div>
        </div>

      <?php elseif ($tab === 'seo'): ?>
        <?php
        $seoReportCount = count(seo_report_list('', 100));
        require_once dirname(__DIR__) . '/lib/InFlowWorkspace.php';
        $seoIfMetrics = inflow_cdp_metrics();
        $seoCounts = ['reports' => $seoReportCount, 'feed' => $seoIfMetrics['insights'], 'verify' => $seoIfMetrics['pending_verifs']];
        ?>
        <?php
        $seoTabItems = [];
        foreach (mflow_seo_subs() as $sk => $sl) {
            $skCenterTab = mflow_seo_center_tab_for_sub($sk);
            if ($skCenterTab !== null && !isset($seoCenterAllowed[$skCenterTab])) continue;
            $seoTabItems[] = ['label' => (string)$sl . (isset($seoCounts[$sk]) ? ' (' . (int)$seoCounts[$sk] . ')' : ''), 'href' => mflow_seo_url($sk), 'on' => $seoSub === $sk];
        }
        echo admin_tab_nav($seoTabItems, ['class' => 'of-flow-tabs-sub', 'aria' => 'SEO 与 GEO 视图']);
        ?>
        <p class="text-sm text-muted" style="margin:-8px 0 14px" title="报告环比、衰减页、情报与验证状态自动同步到 inFlow Glance">环比 / 情报 / 验证自动同步到 <a href="/insights?tab=glance">inFlow Glance</a></p>
        <?php if ($seoPost['msg'] !== ''): ?><?=msg($seoPost['type'], $seoPost['msg'])?><?php endif; ?>

        <?php if ($seoSub === 'reports'): ?>
          <?php mflow_seo_render_reports($seoPost['report']); ?>
        <?php elseif ($seoSub === 'feed' || $seoSub === 'verify'): ?>
          <?php inflow_render_workspace(['base_url' => '/content-hub', 'fixed_query' => ['tab' => 'seo'], 'sub_param' => 'sub', 'sub' => $seoSub, 'embedded' => true, 'render_tabs' => false]); ?>
        <?php elseif ($seoCenterTab !== null && isset($seoCenterAllowed[$seoCenterTab])): ?>
          <div class="seo-tab-body hub-native">
            <?php
            $seoChildFile = __DIR__ . '/' . $seoCenterAllowed[$seoCenterTab][1];
            if (is_file($seoChildFile)) {
                include $seoChildFile;
            } else {
                echo msg('error', '子页面缺失：' . htmlspecialchars($seoCenterAllowed[$seoCenterTab][1]));
            }
            ?>
          </div>
        <?php else: ?>
        <div class="card of-entry-panel">
          <div class="of-entry-head">
            <h2>🔍 SEO 与 GEO 增长引擎</h2>
            <?=admin_help('SEO / GEO 说明', '覆盖搜索引擎优化、大模型引用监控（GEO）、舆情监测以及用户问卷与 NPS 反馈采集。')?>
          </div>
          <div class="mf-hub-grid">
            <?php foreach ([
                ['/geo',                         '🤖 GEO 话题监控',    '追踪 AI 搜索引用与话题表现'],
                ['/content-hub?tab=mflow&mftab=multilang', '🌐 10 语言 & AI 引用缺口', '多语种重写与 AI 引用缺口建稿'],
                ['/sentiment',                   '💬 舆情监测',        '全网品牌口碑与竞品讨论热度'],
                ['/manage-survey',               '📝 问卷调研',        '调研表单设计与回收统计'],
                ['/manage-nps',                  '⭐ NPS 口碑评分',    '净推荐值采集与裂变推广联动'],
                [mflow_seo_url('reports'),       '📈 SEO 环比周/月报', '强制环比报告与衰减页回炉'],
                [mflow_seo_url('feed'),          '📡 外部情报流',      '外部趋势 / 竞品 / AI 引用情报'],
                [mflow_seo_url('verify'),        '⏱️ 14 天效果验证',   '动作上线后 14 天回看效果'],
            ] as [$u, $t, $d]): ?>
            <a class="mf-hub-card" href="<?=htmlspecialchars($u)?>" title="<?=htmlspecialchars($t . ' · ' . $d)?>"><strong><?=htmlspecialchars($t)?></strong><span><?=htmlspecialchars($d)?></span></a>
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
                <?=admin_help('ConFlow 插件说明', 'ConFlow 作为 Litmus 知识 OS 的官方内容加工引擎，以标准插件形态挂在风媒 MFlow 内：支持导入（视频 / Litmus Markdown / 幻灯片 → MFlow 看板与草稿箱）与导出（MFlow 文章 → Litmus 标准 Frontmatter Markdown 包）。')?>
                <span class="badge <?=$conflowEnabled ? 'badge-green' : 'badge-gray'?>"><?=$conflowEnabled ? '已启用 · 挂载 MFlow' : '未启用（可在插件中心开启）'?></span>
              </div>
              <p class="text-sm text-muted" style="margin:6px 0 0">Litmus 知识 OS 官方内容插件</p>
            </div>
            <div style="display:flex;gap:8px;flex-wrap:wrap">
              <a class="btn btn-primary btn-sm" href="/plugin-admin/conflow-bridge">打开 ConFlow 插件控制台</a>
              <a class="btn btn-ghost btn-sm" href="/ecoflow?tab=ecosystem">查看 EcoFlow 插件生态 →</a>
            </div>
          </div>

          <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(280px,1fr));gap:12px">
            <div style="padding:14px;border:1px solid var(--border);border-radius:10px;background:var(--surface-2)">
              <div style="font-weight:700;margin-bottom:6px">⬇️ 导入至 MFlow（来自 Litmus / ConFlow）</div>
              <div class="text-xs text-muted" style="margin-bottom:10px" title="自动入草稿箱、/deck 幻灯片库与 MFlow 质检列">已导入 <b><?=count($cfImports)?></b> 条内容产物</div>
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
            <a class="mf-hub-card" href="/ingest" title="外部导入 Ingest · 批量导入 Markdown / RSS / URL / Notion / 第三方文章"><strong>📥 外部导入（Ingest）</strong><span>批量导入 Markdown / RSS / URL / Notion</span></a>
            <a class="mf-hub-card" href="/data-export" title="数据导出 · 整站文章、页面、SEO 与结构化 JSON/Markdown 备份导出"><strong>📤 数据导出</strong><span>文章、页面、SEO 与结构化备份导出</span></a>
            <a class="mf-hub-card" href="/migrate" title="数据迁移 · 从 WordPress / Ghost / Hexo / Typecho 一键迁入 OpenFlow"><strong>🚚 数据迁移</strong><span>从 WordPress / Ghost / Hexo 等一键迁入</span></a>
          </div>
        </div>
      <?php endif; ?>
    </div>
  </div>
</div>

<style>
.hub-actions{margin-left:auto;display:flex;gap:8px;padding:6px 0;align-items:center}
.hub-actions:empty{display:none}
.mf-hub-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(200px,1fr));gap:8px}
.mf-hub-card{display:flex;flex-direction:column;gap:3px;padding:10px 12px;border:1px solid var(--border);border-radius:10px;background:var(--surface-2);text-decoration:none;color:inherit;transition:.15s}
.mf-hub-card:hover{border-color:var(--accent);background:var(--surface)}
.mf-hub-card strong{font-size:var(--fs-md);line-height:1.4}
.mf-hub-card span{font-size:var(--fs-sm);color:var(--muted);line-height:1.45;display:-webkit-box;-webkit-line-clamp:1;-webkit-box-orient:vertical;overflow:hidden}
@media(max-width:840px){#hubTabs{flex-wrap:wrap}#hubTabs .hub-actions{margin-left:0;width:100%;flex-wrap:wrap;padding:0 0 4px}}
.hub-tab-body > h1:first-child{display:none}
.hub-tab-body > .flex > h1{display:none}
.hub-tab-body .seo-tab-body > h1:first-child{display:none}
.hub-sub{font-size:13px;color:var(--muted);margin:-6px 0 14px}
.hub-tab-body .of-subtabs{margin-top:0}
</style>
<script>
(function(){var dst=document.getElementById('hubActions'),body=document.querySelector('.hub-tab-body');if(!dst||!body)return;
 if(body.querySelector('.hub-native'))return;
 var h1=body.querySelector('h1');if(!h1)return;var head=h1.closest('.flex, .v-head, .page-head')||h1.parentElement;
 var btns=head.querySelectorAll('a.btn, button.btn, .lst-actions > *');if(btns.length){var grp=head.querySelector('.lst-actions, .ml-auto, .flex.gap-2');
   var src=(grp&&grp.querySelectorAll('.btn').length===btns.length)?grp:null;
   if(src){while(src.firstChild)dst.appendChild(src.firstChild);} else btns.forEach(function(b){dst.appendChild(b);});}
 var sub=head.querySelector('p, .v-sub');
 if(sub&&sub.textContent.trim()){var d=document.createElement('p');d.className='hub-sub';d.textContent=sub.textContent.trim();body.insertBefore(d,body.firstChild);}
 head.style.display='none';})();
</script>
<?php admin_footer(); ?>
