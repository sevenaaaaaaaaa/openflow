<?php
declare(strict_types=1);
/**
 * 能力与生态中心（OpenFlow Platform v3 Hub）
 *
 * 统一管理三类能力模块：
 *  1. Flow 家族引擎与 Studio 桌面连接器（可选配、一键启停、按 TIPS 区域挂载）
 *  2. 全部已注册模块（内置 + 外部安装，彻底解决旧版看不到内置插件的问题）
 *  3. GitHub / ZIP 生态插件发现、安装、回滚与卸载
 */
require_once __DIR__ . '/config.php';
require_login();
require_any_perm(['plugins', 'ecoflow', 'settings'], 'plugins');

require_once __DIR__ . '/../lib/PluginSystem.php';
require_once __DIR__ . '/../lib/FamilyRegistry.php';
require_once __DIR__ . '/../lib/CapabilityProvider.php';
require_once __DIR__ . '/../lib/EventBus.php';
require_once __DIR__ . '/../lib/FamilyBridge.php';

PluginSystem::load_plugins();

$message = '';
$registeredPlugins = PluginSystem::get_plugins();
$registry = json_read(PluginSystem::registry_file());

// Install —— 安装即执行第三方代码，必须校验 CSRF
if (isset($_POST['install'])) {
    csrf_verify();
    $source = trim((string)($_POST['source'] ?? ''));
    if ($source !== '') {
        $result = PluginSystem::install_plugin($source);
        $message = !empty($result['ok']) ? "✅ 插件已安装: {$result['name']}" : "❌ {$result['error']}";
    }
}

// Uninstall —— 仅允许卸载外部安装插件，保护内置核心模块
if (isset($_GET['uninstall'])) {
    csrf_verify();
    $uid = (string)$_GET['uninstall'];
    if (isset($registry['installed'][$uid]) && PluginSystem::uninstall_plugin($uid)) {
        $message = '插件已卸载';
    }
    header('Location: /manage-plugins');
    exit;
}

// Rollback —— 回滚到上一个备份版本（敏感操作，csrf）
if (isset($_GET['rollback'])) {
    csrf_verify();
    $r = PluginSystem::rollback_plugin((string)$_GET['rollback']);
    $message = !empty($r['ok']) ? '✅ 已回滚到上一个备份版本' : ('❌ 回滚失败：' . ($r['error'] ?? '未知'));
}

// Toggle —— 启用/禁用（支持全部内置与外部插件，带 CSRF）
if (isset($_GET['toggle'])) {
    csrf_verify();
    $tid = preg_replace('/[^a-z0-9_-]/i', '', (string)$_GET['toggle']);
    $curEnabled = PluginSystem::is_enabled($tid);
    PluginSystem::toggle_plugin($tid, !$curEnabled);
    header('Location: /manage-plugins');
    exit;
}

// Discover from GitHub
$discovered = [];
if (isset($_GET['discover'])) {
    $ch = curl_init('https://api.github.com/search/repositories?q=topic:openflow-plugin&sort=updated&per_page=20');
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_USERAGENT => 'OpenFlow-CMS', CURLOPT_TIMEOUT => 15]);
    $resp = curl_exec($ch);
    $http = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($http === 200 && is_string($resp)) {
        $data = json_decode($resp, true);
        foreach ($data['items'] ?? [] as $repo) {
            $discovered[] = [
                'full_name'   => $repo['full_name'],
                'name'        => $repo['name'],
                'description' => $repo['description'] ?? '',
                'stars'       => $repo['stargazers_count'] ?? 0,
                'url'         => $repo['html_url'],
                'updated_at'  => $repo['updated_at'] ?? '',
            ];
        }
    }
}

$enabledCount = count(array_filter($registeredPlugins, fn(array $p) => !empty($p['enabled'])));
$busStats = EventBus::stats();
$capStatus = CapabilityProvider::status();
$areaLabels = [
    'touch'       => '触达 Touch',
    'insight'     => '洞察 Insight',
    'personalize' => '个性化 Personalize',
    'sales'       => '销售 Sales',
    'studio'      => 'Studio 模式',
    'system'      => '系统',
    ''            => '侧栏插件区',
];
$catLabels = [
    'core_module' => '核心模块',
    'flow'        => 'Flow 引擎',
    'studio'      => 'Studio 连接器',
    'community'   => '生态插件',
];

admin_header('能力与插件中心');
?>
<div class="admin-layout">
  <?php admin_sidebar('plugins'); ?>
  <div class="main">
    <div style="display:flex;justify-content:space-between;align-items:flex-end;gap:12px;flex-wrap:wrap">
      <div>
        <h1>能力与插件中心</h1>
        <p class="sub">OpenFlow Platform v3 · 按需选配 Flow 引擎、Studio 桌面连接器与跨语言生态插件，禁用即无损降级</p>
      </div>
      <div style="display:flex;gap:8px">
        <?php if (has_perm('settings')): ?><a href="/matrix" class="btn btn-ghost btn-sm">账号互通 / SSO</a><?php endif; ?>
        <a href="?discover=1" class="btn btn-ghost btn-sm">发现 GitHub 生态插件</a>
      </div>
    </div>
    <?php if ($message): ?><?=msg(str_starts_with($message, '✅') ? 'success' : 'error', $message)?><?php endif; ?>

    <div class="stats" style="grid-template-columns:repeat(4,1fr)">
      <div class="stat-card"><div class="num"><?=count($registeredPlugins)?></div><div class="label">已发现模块</div></div>
      <div class="stat-card"><div class="num"><?=$enabledCount?></div><div class="label">已启用</div></div>
      <div class="stat-card"><div class="num"><?=$busStats['local_subscribers'] + $busStats['remote_subscribers']?></div><div class="label">事件订阅数</div></div>
      <div class="stat-card"><div class="num"><?=$busStats['outbox_pending']?> / <?=$busStats['dead_letter_count']?></div><div class="label">待投递 / 死信</div></div>
    </div>

    <!-- 能力槽归属总览 -->
    <div class="card">
      <h2>🧩 核心能力槽（原生降级 vs 选配增强）</h2>
      <p class="hint" style="margin-bottom:12px">开启对应 Flow / Studio 插件后自动接管并挂入 TIPS 侧栏；关闭后自动回落 OpenFlow 原生实现。</p>
      <div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(240px,1fr));gap:10px">
        <?php foreach ($capStatus as $c): $isNative = $c['active'] === 'native'; ?>
        <div style="padding:12px 14px;border:1px solid var(--border);border-radius:10px;background:var(--surface-2)">
          <div style="display:flex;justify-content:space-between;align-items:center;gap:6px">
            <strong style="font-size:13.5px"><?=htmlspecialchars($c['label'])?></strong>
            <span class="badge <?=$isNative ? 'badge-gray' : 'badge-green'?>"><?=$isNative ? '原生默认' : htmlspecialchars($c['active'])?></span>
          </div>
          <div class="text-sm text-muted" style="margin-top:6px">落位：<?=htmlspecialchars($areaLabels[$c['area']] ?? $c['area'])?> · 推荐：<code><?=htmlspecialchars($c['recommended'])?></code></div>
        </div>
        <?php endforeach; ?>
      </div>
    </div>

    <!-- 全部已注册模块（内置 + 外部统一启停） -->
    <div class="card">
      <h2>🔌 已注册模块（内置 + 生态）</h2>
      <?php if (!$registeredPlugins): ?>
      <?=empty_state('暂无可用模块', '从 GitHub 安装一个生态插件，或将插件放入 plugins/ 目录。', '发现 GitHub 插件', '/manage-plugins?discover=1')?>
      <?php else: ?>
      <table>
        <thead><tr><th>模块</th><th>分类 / 运行时</th><th>挂载落位</th><th>状态</th><th>操作</th></tr></thead>
        <tbody>
          <?php foreach ($registeredPlugins as $pid => $p):
            $isOn = !empty($p['enabled']);
            $isBundled = !empty($p['bundled']);
            $cat = (string)($p['category'] ?? 'community');
            $rt = (string)($p['runtime'] ?? 'php-inproc');
            $area = (string)($p['mount']['area'] ?? '');
          ?>
          <tr>
            <td>
              <strong><?=htmlspecialchars((string)($p['name'] ?? $pid))?></strong>
              <span class="text-sm text-muted">v<?=htmlspecialchars((string)($p['version'] ?? '1.0'))?></span>
              <br><code style="font-size:11px"><?=htmlspecialchars($pid)?></code>
              <?php if (!empty($p['description'])): ?>
              <div class="text-sm text-muted" style="margin-top:2px;max-width:420px"><?=htmlspecialchars((string)$p['description'])?></div>
              <?php endif; ?>
            </td>
            <td>
              <span class="badge badge-gray"><?=htmlspecialchars($catLabels[$cat] ?? $cat)?></span>
              <br><code style="font-size:11px"><?=htmlspecialchars($rt)?></code>
            </td>
            <td class="text-sm text-muted"><?=htmlspecialchars($areaLabels[$area] ?? $area)?></td>
            <td><span class="badge <?=$isOn ? 'badge-green' : 'badge-gray'?>"><?=$isOn ? '已开启' : '已关闭'?></span></td>
            <td style="white-space:nowrap">
              <a href="?toggle=<?=urlencode($pid)?>&csrf_token=<?=urlencode(csrf_token())?>" class="btn <?=$isOn ? 'btn-ghost' : 'btn-primary'?> btn-sm"><?=$isOn ? '关闭' : '开启'?></a>
              <?php if ($isOn):
                $mergedWb = function_exists('admin_nav_merged_workbenches') ? (admin_nav_merged_workbenches()[$pid] ?? null) : null;
                $wbUrl = is_array($mergedWb) ? (string)($mergedWb['url'] ?? '') : '';
                $wbCan = true;
                if (str_starts_with($wbUrl, '/content-hub')) $wbCan = admin_workspace_can('content-hub');
                elseif (str_starts_with($wbUrl, '/landing-pages')) $wbCan = has_any_perm(['landing', 'conversion', 'pages']);
                elseif (str_starts_with($wbUrl, '/insights')) $wbCan = admin_workspace_can('insights');
                elseif (str_starts_with($wbUrl, '/automation')) $wbCan = admin_workspace_can('automation');
                elseif (str_starts_with($wbUrl, '/commerce')) $wbCan = has_any_perm(['commerce', 'ecoflow', 'settings']);
                elseif (str_starts_with($wbUrl, '/manage-courses')) $wbCan = has_any_perm(['courses', 'ecoflow', 'settings']);
              ?>
                <?php if ($mergedWb && $wbCan): ?>
                <a href="<?=htmlspecialchars($mergedWb['url'])?>" class="btn btn-primary btn-sm">打开工作台</a>
                <?php endif; ?>
                <a href="/plugin-admin/<?=urlencode($pid)?>" class="btn btn-ghost btn-sm"><?=$mergedWb ? '配置与诊断' : '配置'?></a>
              <?php endif; ?>
              <?php $backs = PluginSystem::plugin_backups($pid); if ($backs): ?>
              <a href="?rollback=<?=urlencode($pid)?>&csrf_token=<?=urlencode(csrf_token())?>" class="btn btn-ghost btn-sm" data-confirm="回滚到上一个备份版本？">回滚 (<?=count($backs)?>)</a>
              <?php endif; ?>
              <?php if (!$isBundled): ?>
              <a href="?uninstall=<?=urlencode($pid)?>&csrf_token=<?=urlencode(csrf_token())?>" class="btn btn-danger btn-sm" data-confirm="确认卸载?">卸载</a>
              <?php endif; ?>
            </td>
          </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
      <?php endif; ?>
    </div>

    <!-- 安装外部生态插件 -->
    <div class="card">
      <h2>📦 安装生态插件</h2>
      <form method="post" class="flex gap-4 items-end">
        <?= csrf_field() ?>
        <div class="field" style="margin-bottom:0;flex:1">
          <label>GitHub 地址 <span class="hint">支持 user/repo 或 ZIP URL（支持 v2 plugin.json 与 v3 openflow-plugin.json）</span></label>
          <input type="text" name="source" placeholder="username/openflow-plugin-name" required>
        </div>
        <button type="submit" name="install" class="btn btn-primary">安装</button>
      </form>
    </div>

    <?php if (!empty($discovered)): ?>
    <div class="card">
      <h2>🔍 GitHub 发现 (topic: openflow-plugin)</h2>
      <div style="display:grid;gap:8px">
        <?php foreach ($discovered as $repo): ?>
        <div style="display:flex;align-items:center;gap:12px;padding:12px;background:var(--surface-2);border-radius:8px">
          <div style="flex:1">
            <strong><a href="<?=htmlspecialchars($repo['url'])?>" target="_blank" rel="noopener" style="color:var(--accent)"><?=htmlspecialchars($repo['full_name'])?></a></strong>
            <p class="text-sm text-muted"><?=htmlspecialchars($repo['description'])?></p>
          </div>
          <span class="text-sm text-muted">⭐ <?=$repo['stars']?></span>
          <form method="post" data-confirm="从 GitHub 安装 <?=htmlspecialchars($repo['full_name'], ENT_QUOTES)?>？安装后需手动开启。">
            <?= csrf_field() ?>
            <input type="hidden" name="source" value="<?=htmlspecialchars($repo['full_name'])?>">
            <button type="submit" name="install" value="1" class="btn btn-ghost btn-sm">安装</button>
          </form>
        </div>
        <?php endforeach; ?>
      </div>
    </div>
    <?php endif; ?>

    <!-- Platform v3 插件开发速查 -->
    <div class="card">
      <h2>📖 跨语言插件规范（Platform v3）</h2>
      <p class="text-sm text-muted">支持 <code>php-inproc</code>（PHP 同进程）、<code>service</code>（Python/Node/Go/Rust HTTP 服务）与 <code>client</code>（桌面/浏览器连接器）三类运行时：</p>
      <div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(260px,1fr));gap:12px;margin-top:12px">
        <div style="padding:14px;background:var(--surface-2);border-radius:10px">
          <strong>1. openflow-plugin.json（v3）</strong>
          <pre style="font-size:11.5px;margin-top:6px;background:#1e1e1e;color:#fff;padding:10px;border-radius:6px;overflow:auto">{
  "schema_version": 3,
  "id": "my-service",
  "runtime": "service",
  "category": "flow",
  "mount": { "area": "touch", "label": "我的引擎" },
  "events": { "subscribes": ["content.*"] }
}</pre>
        </div>
        <div style="padding:14px;background:var(--surface-2);border-radius:10px">
          <strong>2. ForwardAuth 零登录接入</strong>
          <div style="font-size:12px;margin-top:6px;line-height:1.8">
            经网关访问 <code>/p/{id}/*</code> 自动校验登录并注入：<br>
            <code>X-OpenFlow-Actor-Type</code> (admin/member)<br>
            <code>X-OpenFlow-Actor-Id</code> / <code>Role</code> / <code>Tenant</code><br>
            <code>X-OpenFlow-Signature</code> (HMAC-SHA256)
          </div>
        </div>
        <div style="padding:14px;background:var(--surface-2);border-radius:10px">
          <strong>3. 统一事件总线 & 微前端桥</strong>
          <div style="font-size:12px;margin-top:6px;line-height:1.8">
            CloudEvents 异步投递：<code>EventBus::publish()</code><br>
            后台异步 Worker：<code>php bin/of-worker.php --daemon</code><br>
            前端主题与全屏同步：<code>/assets/openflow-bridge.js</code>
          </div>
        </div>
      </div>
    </div>
  </div>
</div>
<?php admin_footer(); ?>
