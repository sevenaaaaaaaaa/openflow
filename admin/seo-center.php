<?php
/**
 * SEO 中心 — 把原先分散的 7 个 SEO 页面收进一个 tab 页
 *
 * 实现方式：各子页保留原文件与原逻辑，被本页 include 时通过 OF_EMBED
 * 常量跳过自己的 admin_header / sidebar / footer，只输出正文。
 * 好处是子页独立访问仍然可用（旧 URL 走 301 到这里对应 tab），
 * 业务逻辑一行没动，回滚成本极低。
 *
 * 注意：seo-functions.php 是共享函数库不是页面，不在合并范围内。
 */
require_once __DIR__ . '/config.php';
require_login();
require_once dirname(__DIR__) . '/lib/MFlowSeoSignals.php';

/** tab 定义：key => [标题, 子页文件, 所需权限] */
function seo_center_tabs(): array {
    return [
        'pages'      => ['页面 SEO',   'seo.php',             'seo'],
        'tools'      => ['工具',       'seo-tools.php',       'seo-tools'],
        'batch'      => ['批量策略',   'seo-batch.php',       'seo'],
        'console'    => ['站长工具',   'seo-console.php',     'seo-console'],
        'structured' => ['结构化数据', 'structured-data.php', 'structured'],
        'images'     => ['图片 SEO',   'image-seo.php',       'media'],
        'redirects'  => ['301 重定向', 'redirects.php',       'redirects'],
        'bots'       => ['爬虫洞察',   'bot-insights.php',    'settings'],
    ];
}

// 仅取 tab 定义（供 content-hub 引用），不执行页面逻辑
if (!empty($GLOBALS['__seo_center_tabs_only'])) return;

$tabs = seo_center_tabs();

// 旧独立入口统一 302 到风媒 MFlow · SEO 与 GEO 二级视图（保留 OAuth 回调等其它查询参数）
if (!defined('OF_EMBED') && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
    $rawTab = (string)($_GET['tab'] ?? 'pages');
    if (!isset($tabs[$rawTab])) $rawTab = 'pages';
    $canonicalSub = mflow_seo_center_sub_for_tab($rawTab);
    $q = $_GET;
    unset($q['tab']);
    header('Location: /content-hub?' . http_build_query(array_merge($q, ['tab' => 'seo', 'sub' => $canonicalSub])), true, 302);
    exit;
}

// 只保留当前管理员有权限的 tab
$allowed = [];
foreach ($tabs as $k => $t) {
    if (!function_exists('has_perm') || has_perm($t[2])) $allowed[$k] = $t;
}
if (!$allowed) { require_perm('seo'); }   // 一个都没有 → 走标准无权限提示

$tab = $_GET['tab'] ?? array_key_first($allowed);
if (!isset($allowed[$tab])) $tab = array_key_first($allowed);

// Google OAuth 回调必须在 admin_header() 输出前处理（内部要做 header 跳转）。
// 回调地址登记的是 /seo-center?tab=console&google_callback=1，会先进到这里。
if ($tab === 'console' && (isset($_GET['google_callback']) || isset($_GET['google_disconnect']))) {
    require_once __DIR__ . '/../lib/SeoConsole.php';
    require_perm('settings');
    seo_console_handle_google_actions(); // 跳转则 exit；失败信息回退到子页内展示
}

if (!defined('OF_EMBED')) define('OF_EMBED', 1);

admin_header('SEO 中心');
?>
<div class="admin-layout">
  <?php admin_sidebar('seo-center'); ?>
  <div class="main">
    <h1>SEO 中心</h1>
    <p class="sub">页面 SEO、工具、批量策略、站长工具、结构化数据、图片 SEO 与重定向，统一在这里管理</p>

    <?php
    $seoTabItems = [];
    foreach ($allowed as $k => $t) {
        $seoTabItems[] = ['label' => (string)$t[0], 'href' => mflow_seo_url(mflow_seo_center_sub_for_tab((string)$k)), 'on' => $k === $tab];
    }
    echo admin_tab_nav($seoTabItems, ['aria' => 'SEO 工具']);
    ?>

    <div class="seo-tab-body">
      <?php
      $file = __DIR__ . '/' . $allowed[$tab][1];
      if (is_file($file)) {
          include $file;
      } else {
          echo msg('error', '子页面缺失：' . htmlspecialchars($allowed[$tab][1]));
      }
      ?>
    </div>
  </div>
</div>

<style>
/* 子页正文里第一个 h1 与中心标题重复，隐藏之 */
.seo-tab-body > h1:first-child{display:none}
</style>
<?php admin_footer(); ?>
