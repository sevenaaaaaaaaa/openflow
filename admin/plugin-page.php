<?php
/**
 * 插件设置页宿主 — /plugin-admin/{插件ID}
 *
 * 插件用 PluginSystem::register_admin_page() 注册渲染回调，
 * 这里提供后台外壳（登录保护 + 侧栏 + 标题），回调只管内容。
 */
require_once __DIR__ . '/config.php';
require_login();

$pluginId = preg_replace('/[^a-z0-9_-]/i', '', (string)($_GET['plugin'] ?? $_GET['id'] ?? ''));
PluginSystem::load_plugins();
$plugins = PluginSystem::get_plugins();
$meta = $plugins[$pluginId] ?? null;
$sidebarKey = ($meta && !empty($meta['enabled'])) ? ('plugin-' . $pluginId) : 'plugins';

admin_header(($meta['name'] ?? $pluginId ?: '插件') . ' · 能力模块');
?>
<div class="admin-layout">
  <?php admin_sidebar($sidebarKey); ?>
  <div class="main of-plugin-main">
    <?php if (!$meta): ?>
    <div class="card"><h2>模块不存在</h2><p class="hint">该插件未安装。 <a href="/manage-plugins">返回能力与插件中心 →</a></p></div>
    <?php elseif (empty($meta['enabled'])): ?>
    <div class="card"><h2><?=htmlspecialchars((string)($meta['name'] ?? $pluginId))?> 已关闭</h2><p class="hint">请先在「能力与插件中心」开启此模块后再访问。 <a href="/manage-plugins">前往开启 →</a></p></div>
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
