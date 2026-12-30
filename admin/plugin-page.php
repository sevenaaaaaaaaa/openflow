<?php
/**
 * 插件设置页宿主 — /plugin-admin/{插件ID}
 *
 * 插件用 PluginSystem::register_admin_page() 注册渲染回调，
 * 这里提供后台外壳（登录保护 + 侧栏 + 标题），回调只管内容。
 */
require_once __DIR__ . '/config.php';
require_login();
$canPluginCenter = has_any_perm(['plugins', 'ecoflow', 'settings']);
$__pluginTargetCan = static function (string $url): bool {
    $path = (string)(parse_url($url, PHP_URL_PATH) ?? '');
    if ($path === '' || $path === '/') return true;
    $map = [
        '/content-hub'  => admin_workspace_perms('content-hub'),
        '/landing-pages'=> ['landing', 'conversion', 'pages'],
        '/automation'   => admin_workspace_perms('automation'),
        '/insights'     => admin_workspace_perms('insights'),
        '/ecoflow'      => admin_workspace_perms('ecoflow'),
        '/studio'       => admin_workspace_perms('studio'),
    ];
    foreach ($map as $prefix => $perms) {
        if ($path === $prefix || str_starts_with($path, $prefix . '/')) return has_any_perm($perms);
    }
    return true;
};

$pluginId = preg_replace('/[^a-z0-9_-]/i', '', (string)($_GET['plugin'] ?? $_GET['id'] ?? ''));
PluginSystem::load_plugins();
$plugins = PluginSystem::get_plugins();
$meta = $plugins[$pluginId] ?? null;
$sidebarKey = ($meta && !empty($meta['enabled'])) ? ('plugin-' . $pluginId) : 'plugins';
require_once dirname(__DIR__) . '/includes/admin-nav.php';
$mergedTarget = admin_nav_merged_workbenches()[$pluginId] ?? null;

admin_header(($meta['name'] ?? $pluginId ?: '插件') . ' · 模块配置与诊断');
?>
<div class="admin-layout">
  <?php admin_sidebar($sidebarKey); ?>
  <div class="main of-plugin-main">
    <?php if ($meta && !empty($meta['enabled']) && is_array($mergedTarget)): ?>
    <div class="of-flow-banner" style="margin-bottom:16px">
      <span class="of-flow-banner-tag">模块配置与诊断</span>
      <span class="of-flow-banner-title">日常经营已原生融入 <strong><?=htmlspecialchars($mergedTarget['label'])?></strong>（<?=htmlspecialchars($mergedTarget['area'])?>），本页专注密钥、权限与诊断。</span>
      <div class="of-flow-banner-links">
        <?php if ($__pluginTargetCan((string)$mergedTarget['url'])): ?><a class="btn btn-primary btn-sm" href="<?=htmlspecialchars($mergedTarget['url'])?>">打开原生工作台 →</a><?php endif; ?>
        <?php if ($canPluginCenter): ?><a class="btn btn-ghost btn-sm" href="/manage-plugins">插件中心</a><?php endif; ?>
      </div>
    </div>
    <?php endif; ?>
    <?php if (!$meta): ?>
    <div class="card"><h2>模块不存在</h2><p class="hint">该插件未安装。 <?php if ($canPluginCenter): ?><a href="/manage-plugins">返回能力与插件中心 →</a><?php endif; ?></p></div>
    <?php elseif (empty($meta['enabled'])): ?>
    <div class="card"><h2><?=htmlspecialchars((string)($meta['name'] ?? $pluginId))?> 已关闭</h2><p class="hint">请先在「能力与插件中心」开启此模块后再访问。 <?php if ($canPluginCenter): ?><a href="/manage-plugins">前往开启 →</a><?php endif; ?></p></div>
    <?php elseif (!PluginSystem::render_admin_page($pluginId)): ?>
    <div class="card">
      <h2><?=htmlspecialchars($meta['name'] ?? $pluginId)?></h2>
      <p class="hint"><?=htmlspecialchars($meta['description'] ?? '')?></p>
      <p class="hint">该插件没有注册设置页。版本 <?=htmlspecialchars($meta['version'] ?? '?')?> · 作者 <?=htmlspecialchars($meta['author'] ?? '?')?></p>
    </div>
    <?php endif; ?>
  </div>
</div>
<?php admin_footer(); ?>
