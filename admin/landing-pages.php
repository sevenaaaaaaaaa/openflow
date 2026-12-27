<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/../lib/ConversionGoal.php';
require_login();
require_perm('landing');

$pages = get_landing_pages();
$allTags = get_tags();
$publishedArticles = array_values(array_filter(get_articles(), fn($a) => ($a['status'] ?? '') === 'published'));
$allGoals = function_exists('cg_all') ? cg_all() : [];

$message = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && !isset($_POST['wf_action'])) {
    csrf_verify();
    if (isset($_POST['save'])) {
        $id = $_POST['id'] ?? '';
        $data = [
            'title' => $_POST['title'] ?? '',
            'slug' => $_POST['slug'] ?? '',
            'description' => $_POST['description'] ?? '',
            'seo_title' => $_POST['seo_title'] ?? '',
            'seo_desc' => $_POST['seo_desc'] ?? '',
            'status' => $_POST['status'] ?? 'draft',
            'aggregate_mode' => $_POST['aggregate_mode'] ?? 'tag',
            'aggregate_tags' => array_filter(explode(',', $_POST['aggregate_tags'] ?? '')),
            'aggregate_category' => trim($_POST['aggregate_category'] ?? ''),
            'aggregate_author' => trim($_POST['aggregate_author'] ?? ''),
            'max_articles' => max(1, (int)($_POST['max_articles'] ?? 20)),
            'layout' => $_POST['layout'] ?? 'grid',
            'show_description' => isset($_POST['show_description']),
            'sort_by' => $_POST['sort_by'] ?? 'newest',
            'goal_id' => trim((string)($_POST['goal_id'] ?? '')),
            'cta_title' => trim((string)($_POST['cta_title'] ?? '')),
            'cta_text' => trim((string)($_POST['cta_text'] ?? '')),
            'cta_button' => trim((string)($_POST['cta_button'] ?? '')),
            'cta_url' => trim((string)($_POST['cta_url'] ?? '')),
            'updated_at' => date('Y-m-d H:i:s'),
        ];
        if (empty($data['slug'])) $data['slug'] = preg_replace('/[^a-z0-9\x{4e00}-\x{9fff}-]/u', '-', $data['title']);

        if (empty($id)) {
            $data['id'] = 'landing_' . substr(bin2hex(random_bytes(6)), 0, 12);
            $data['created_at'] = date('Y-m-d H:i:s');
            $pages[] = $data;
        } else {
            foreach ($pages as &$p) { if ($p['id'] === $id) { $p = array_merge($p, $data); break; } }
        }
        save_landing_pages($pages);
        $message = '聚合页已保存';
    }
    if (isset($_POST['delete'])) {
        $pages = array_values(array_filter($pages, fn($p) => $p['id'] !== $_POST['delete']));
        save_landing_pages($pages);
        $message = '聚合页已删除';
        header('Location: /landing-pages');
        exit;
    }
    $pages = get_landing_pages();
}

$editPage = null;
if (isset($_GET['edit'])) {
    foreach ($pages as $p) { if ($p['id'] === $_GET['edit']) { $editPage = $p; break; } }
}

// Preview aggregated articles
$previewArticles = [];
$aggregateCounts = []; // 供列表统计
if ($editPage) {
    $previewArticles = aggregate_match($publishedArticles, $editPage);
}
foreach ($pages as $p) {
    $aggregateCounts[$p['id']] = count(aggregate_match($publishedArticles, $p));
}

function aggregate_match($articles, $p) {
    $mode = $p['aggregate_mode'] ?? 'tag';
    $out = [];
    foreach ($articles as $a) {
        $hit = false;
        if ($mode === 'all') $hit = true;
        elseif ($mode === 'tag') {
            foreach (($p['aggregate_tags'] ?? []) as $t) {
                if (in_array($t, $a['tags'] ?? [])) { $hit = true; break; }
            }
        } elseif ($mode === 'category') {
            $cat = trim(strtolower($p['aggregate_category'] ?? ''));
            if ($cat && strtolower($a['category'] ?? '') === $cat) $hit = true;
            elseif ($cat && in_array($cat, array_map('strtolower', $a['tags'] ?? []))) $hit = true;
        } elseif ($mode === 'author') {
            $author = trim(strtolower($p['aggregate_author'] ?? ''));
            if ($author && strtolower($a['author'] ?? '') === $author) $hit = true;
            elseif ($author && stripos($a['author_name'] ?? '', $author) !== false) $hit = true;
        }
        if ($hit) $out[] = $a;
    }
    $sortBy = $p['sort_by'] ?? 'newest';
    if ($sortBy === 'popular') {
        usort($out, fn($x, $y) => (($y['views'] ?? 0) <=> ($x['views'] ?? 0)));
    }
    return array_slice($out, 0, $p['max_articles'] ?? 20);
}

$typeLabels = ['lead' => '预约', 'download' => '下载', 'newsletter' => '订阅'];
$modeLabels = ['tag' => '🏷️ 按标签', 'category' => '📂 按分类', 'author' => '✍️ 按作者', 'all' => '📰 全站文章'];

// Platform v3 landing 能力槽（如魔块 WebsFlow 已开启，合并展示其同步落地页）
$landingSlot = class_exists('CapabilityProvider') ? CapabilityProvider::active('landing') : null;
$landingProvider = is_array($landingSlot) ? (string)($landingSlot['provider'] ?? '') : '';
$externalLandings = [];
if ($landingProvider !== '' && $landingProvider !== 'native' && class_exists('CapabilityProvider')) {
    $lr = CapabilityProvider::dispatch('landing', 'list', []);
    if (!empty($lr['ok']) && is_array($lr['data'] ?? null)) $externalLandings = $lr['data'];
}

// 魔块 WebsFlow 已原生融合为「页面与落地页」默认主工作台
require_once dirname(__DIR__) . '/lib/WebsFlowWorkspace.php';
$wfPostRes = websflow_handle_post();
$wfPagesCount = count(wf_list_pages(200));
$defaultView = (isset($_GET['edit']) || isset($_POST['save'])) ? 'aggregate' : 'studio';
$view = (string)($_GET['view'] ?? $_GET['sub'] ?? $defaultView);
if (!in_array($view, ['studio', 'templates', 'synced', 'conversion', 'site', 'ab', 'aggregate', 'config'], true)) {
    $view = $defaultView;
}

admin_header('魔块 WebsFlow · 落地页、转化组件与 H5 工场');
?>
<div class="admin-layout">
  <?php admin_sidebar('landing'); ?>
  <div class="main">
    <div style="display:flex;align-items:flex-end;justify-content:space-between;gap:12px;flex-wrap:wrap">
      <div>
        <div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap">
          <h1 style="margin-bottom:4px">魔块 WebsFlow</h1>
          <span class="of-flow-banner-tag">触达 Touch · 落地页 / 转化组件 / H5 全量工场</span>
        </div>
        <p class="sub" style="margin-bottom:10px">13 套场景模板 · 44 成品区块 · 单文件 H5 导出 · 转化组件与转化目标 · 站点基础页与模块工厂统一在这里管理</p>
      </div>
      <div style="display:flex;gap:8px;flex-wrap:wrap">
        <a class="btn btn-ghost btn-sm" href="/conversion">🎯 转化组件</a>
        <a class="btn btn-ghost btn-sm" href="/pages?page=index">站点基础页 →</a>
      </div>
    </div>

    <nav class="of-flow-tabs" data-provider="websflow-builder">
      <a class="of-flow-tab <?=$view === 'studio' ? 'on' : ''?>" href="/landing-pages?view=studio">魔块三栏工场</a>
      <a class="of-flow-tab <?=$view === 'templates' ? 'on' : ''?>" href="/landing-pages?view=templates">13 套模板库</a>
      <a class="of-flow-tab <?=$view === 'synced' ? 'on' : ''?>" href="/landing-pages?view=synced">落地页与 H5 (<?=$wfPagesCount?>)</a>
      <a class="of-flow-tab <?=$view === 'conversion' ? 'on' : ''?>" href="/landing-pages?view=conversion">转化组件与目标 (<?=count($allGoals)?>)</a>
      <a class="of-flow-tab <?=$view === 'site' ? 'on' : ''?>" href="/landing-pages?view=site">站点与模块工厂</a>
      <a class="of-flow-tab <?=$view === 'ab' ? 'on' : ''?>" href="/landing-pages?view=ab">A/B z 检验</a>
      <a class="of-flow-tab <?=$view === 'aggregate' ? 'on' : ''?>" href="/landing-pages?view=aggregate">文章聚合页 (<?=count($pages)?>)</a>
      <a class="of-flow-tab <?=$view === 'config' ? 'on' : ''?>" href="/landing-pages?view=config">密钥与配置</a>
    </nav>

    <?php require_once dirname(__DIR__) . '/includes/intent-canvas-widget.php'; render_intent_canvas_widget(['scope' => 'touch', 'expanded' => false, 'title' => '✨ 魔块 WebsFlow · Agent 能力画布：描述你要建的落地页/官网/表单，画布直执并串联后续转化']); ?>

    <?php if ($message): ?><?=msg('success', $message)?><?php endif; ?>

    <?php if ($view === 'conversion'): ?>
      <div class="card" style="margin-bottom:16px">
        <div style="display:flex;align-items:center;justify-content:space-between;gap:10px;flex-wrap:wrap;margin-bottom:12px">
          <div>
            <h2 style="margin:0 0 4px">🎯 魔块 WebsFlow · 转化组件与转化目标</h2>
            <p class="text-sm text-muted" style="margin:0">统一管理弹窗、吸底条、嵌入式表单/收银台 CTA、落地页专属模块以及转化目标价值定义。</p>
          </div>
          <div style="display:flex;gap:8px;flex-wrap:wrap">
            <a class="btn btn-primary btn-sm" href="/conversion">管理转化组件 →</a>
            <a class="btn btn-ghost btn-sm" href="/conversion-goals">管理转化目标 →</a>
          </div>
        </div>
        <div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(230px,1fr));gap:10px">
          <a class="card" style="padding:14px;text-decoration:none;color:inherit;margin:0;background:var(--surface-2)" href="/conversion"><strong>🧲 转化组件库</strong><div class="text-xs text-muted" style="margin-top:4px">全站浮条、退场弹窗、内嵌领资料/预约/Offer 购买卡片</div></a>
          <a class="card" style="padding:14px;text-decoration:none;color:inherit;margin:0;background:var(--surface-2)" href="/conversion-goals"><strong>🏆 转化目标定义（<?=count($allGoals)?>）</strong><div class="text-xs text-muted" style="margin-top:4px">绑定事件、页面作用域与单次转化价值，直接联动归因与 A/B</div></a>
          <a class="card" style="padding:14px;text-decoration:none;color:inherit;margin:0;background:var(--surface-2)" href="/page-modules"><strong>🧩 落地页专属模块</strong><div class="text-xs text-muted" style="margin-top:4px">配置落地页可复用转化区块与数据字段</div></a>
          <a class="card" style="padding:14px;text-decoration:none;color:inherit;margin:0;background:var(--surface-2)" href="/command?tab=campaigns"><strong>💳 全品类 Offer 收银台绑定</strong><div class="text-xs text-muted" style="margin-top:4px">把任意 Offer 商品权益包一键嵌入落地页按钮直接成交</div></a>
        </div>
      </div>

      <?php if (!empty($allGoals)): ?>
      <div class="card">
        <h3 style="margin:0 0 10px">已配置的转化目标（<?=count($allGoals)?>）</h3>
        <table>
          <thead><tr><th>目标名称</th><th>事件</th><th>单次价值</th><th>状态</th></tr></thead>
          <tbody>
            <?php foreach (array_slice($allGoals, 0, 15) as $g): ?>
            <tr>
              <td><strong><?=htmlspecialchars((string)($g['name'] ?? $g['title'] ?? $g['id'] ?? ''))?></strong></td>
              <td class="mono text-sm"><?=htmlspecialchars((string)($g['event'] ?? $g['type'] ?? '—'))?></td>
              <td class="mono">¥<?=number_format((float)($g['value'] ?? 0), 2)?></td>
              <td><span class="badge <?=!empty($g['enabled']) || ($g['status'] ?? 'active') === 'active' ? 'badge-green' : 'badge-gray'?>"><?=htmlspecialchars((string)($g['status'] ?? (!empty($g['enabled']) ? 'active' : 'paused')))?></span></td>
            </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <?php endif; ?>

    <?php elseif ($view === 'site'): ?>
      <div class="card">
        <h2 style="margin:0 0 4px">🏗️ 站点页面、Cluster、模块工厂与 H5 资产</h2>
        <p class="text-sm text-muted" style="margin:0 0 14px">所有页面建造能力已统一归口至魔块 WebsFlow：支持可视化站点页、主题 Cluster、自定义模块定义、组合模板与单文件 H5 导出。</p>
        <div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(230px,1fr));gap:10px">
          <a class="card" style="padding:14px;text-decoration:none;color:inherit;margin:0;background:var(--surface-2)" href="/pages?page=index"><strong>🏠 站点页面编辑</strong><div class="text-xs text-muted" style="margin-top:4px">编辑首页、关于页、产品页等全站基础页面区块</div></a>
          <a class="card" style="padding:14px;text-decoration:none;color:inherit;margin:0;background:var(--surface-2)" href="/cluster"><strong>🕸️ Cluster 支柱页管理</strong><div class="text-xs text-muted" style="margin-top:4px">SEO 支柱页 × 子话题集群拓扑构建</div></a>
          <a class="card" style="padding:14px;text-decoration:none;color:inherit;margin:0;background:var(--surface-2)" href="/modules"><strong>🧩 模块工厂</strong><div class="text-xs text-muted" style="margin-top:4px">可视化定义新模块 Schema、样式与渲染代码</div></a>
          <a class="card" style="padding:14px;text-decoration:none;color:inherit;margin:0;background:var(--surface-2)" href="/block-templates"><strong>📦 组合模板</strong><div class="text-xs text-muted" style="margin-top:4px">成套多区块组合保存与一键复用</div></a>
          <a class="card" style="padding:14px;text-decoration:none;color:inherit;margin:0;background:var(--surface-2)" href="/landing-pages?view=synced"><strong>📱 H5 单文件导出与托管</strong><div class="text-xs text-muted" style="margin-top:4px">移动端适配 H5 落地页实时预览与单文件 HTML 导出</div></a>
          <a class="card" style="padding:14px;text-decoration:none;color:inherit;margin:0;background:var(--surface-2)" href="/page-builder"><strong>🕰️ 历史页面构建器（兼容）</strong><div class="text-xs text-muted" style="margin-top:4px">维护早期旧版构建器存量页面</div></a>
        </div>
      </div>

    <?php elseif ($view !== 'aggregate'): ?>
      <?php
      websflow_render_workspace([
          'base_url'    => '/landing-pages',
          'sub_param'   => 'view',
          'sub'         => $view,
          'embedded'    => true,
          'render_tabs' => false,
          'post_result' => $wfPostRes,
      ]);
      ?>
    <?php else: ?>

    <?php if ($landingProvider !== '' && $landingProvider !== 'native' && !empty($externalLandings)): ?>
    <div class="card" style="margin-bottom:16px">
      <div style="display:flex;align-items:center;justify-content:space-between;gap:12px;margin-bottom:10px">
        <div>
          <span class="badge badge-green">魔块 WebsFlow</span>
          <strong style="margin-left:6px">已同步魔块 WebsFlow 落地页（<?=htmlspecialchars($landingProvider)?> · <?=count($externalLandings)?>）</strong>
        </div>
        <a href="/landing-pages?view=studio" class="btn btn-primary btn-sm">前往魔块 WebsFlow 工场 →</a>
      </div>
      <table>
        <thead><tr><th>Slug</th><th>标题</th><th>模板</th><th>托管地址</th><th>同步时间</th></tr></thead>
        <tbody>
          <?php foreach (array_slice($externalLandings, 0, 50) as $ep): ?>
          <tr>
            <td class="mono"><?=htmlspecialchars((string)($ep['slug'] ?? ''))?></td>
            <td><strong><?=htmlspecialchars((string)($ep['title'] ?? ''))?></strong></td>
            <td class="text-sm text-muted"><?=htmlspecialchars((string)($ep['template'] ?? '-'))?></td>
            <td><?php if (!empty($ep['hosted_url'])): ?><a href="<?=htmlspecialchars((string)$ep['hosted_url'])?>" target="_blank" rel="noopener">访问 ↗</a><?php else: ?>-<?php endif; ?></td>
            <td class="text-sm text-muted"><?=htmlspecialchars(substr((string)($ep['synced_at'] ?? ''), 0, 19))?></td>
          </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <?php endif; ?>

    <div class="card" style="padding:0;overflow:auto">
      <table>
        <thead><tr><th>标题</th><th>URL</th><th>聚合方式</th><th>匹配文章</th><th>状态</th><th>操作</th></tr></thead>
        <tbody>
          <?php if (empty($pages)): ?><tr><td colspan="6"><?=empty_state('还没有聚合页', '聚合页把同一主题的内容、工具、表单收在一页里，适合做导航页与转化页。', '用页面构建器建一个', '/page-builder')?></td></tr><?php endif; ?>
          <?php foreach ($pages as $p):
            $matchCount = $aggregateCounts[$p['id']] ?? 0;
            $pmode = $p['aggregate_mode'] ?? 'tag';
          ?>
          <tr>
            <td><strong><?=htmlspecialchars($p['title'])?></strong></td>
            <td><code>/<?=htmlspecialchars($p['slug'])?></code></td>
            <td>
              <?php if ($pmode === 'all'): ?><span class="badge badge-gray">📰 全站</span>
              <?php elseif ($pmode === 'category'): ?><span class="badge badge-gray">📂 <?=htmlspecialchars($p['aggregate_category'] ?? '')?></span>
              <?php elseif ($pmode === 'author'): ?><span class="badge badge-gray">✍️ <?=htmlspecialchars($p['aggregate_author'] ?? '')?></span>
              <?php else: ?>
                <?php foreach (($p['aggregate_tags'] ?? []) as $t): ?><span class="badge badge-gray"><?=htmlspecialchars($t)?></span> <?php endforeach; if (empty($p['aggregate_tags'])): ?><span class="text-sm text-muted">未设置</span><?php endif; ?>
              <?php endif; ?>
            </td>
            <td><strong><?=$matchCount?></strong> 篇</td>
            <td><span class="badge <?=($p['status']??'draft')==='published'?'badge-green':'badge-yellow'?>"><?=$p['status']??'draft'?></span></td>
            <td><a href="?edit=<?=urlencode($p['id'])?>" class="btn btn-ghost btn-sm">编辑</a><a href="/content-preview.php?type=landing&id=<?=urlencode($p['id'])?>" class="btn btn-ghost btn-sm" target="_blank">👁</a>
              <form method="post" style="display:inline" data-confirm="删除落地页「<?=htmlspecialchars($p['title'] ?? '',ENT_QUOTES)?>」？">
                <?= csrf_field() ?>
                <button type="submit" name="delete" value="<?=htmlspecialchars($p['id'])?>" class="btn btn-ghost btn-sm" style="color:var(--danger)">删除</button>
              </form>
            </td>
          </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>

    <div class="card">
      <h2><?=$editPage?'编辑聚合页':'新建聚合页'?></h2>
      <form method="post">
        <?= csrf_field() ?>
        <input type="hidden" name="save" value="1">
        <input type="hidden" name="id" value="<?=htmlspecialchars($editPage['id']??'')?>">
        <div class="field-row">
          <div class="field"><label>页面标题</label><input type="text" name="title" value="<?=htmlspecialchars($editPage['title']??'')?>" required></div>
          <div class="field"><label>Slug</label><input type="text" name="slug" value="<?=htmlspecialchars($editPage['slug']??'')?>" placeholder="auto-generated"></div>
        </div>
        <div class="field-row">
          <div class="field"><label>SEO 标题</label><input type="text" name="seo_title" value="<?=htmlspecialchars($editPage['seo_title']??'')?>"></div>
          <div class="field"><label>状态</label><select name="status"><option value="draft" <?=($editPage['status']??'')==='draft'?'selected':''?>>草稿</option><option value="published" <?=($editPage['status']??'')==='published'?'selected':''?>>已发布</option></select></div>
        </div>
        <div class="field"><label>描述</label><textarea name="description" rows="2"><?=htmlspecialchars($editPage['description']??'')?></textarea></div>
        <div class="field"><label>SEO 描述</label><textarea name="seo_desc" rows="2"><?=htmlspecialchars($editPage['seo_desc']??'')?></textarea></div>

        <!-- Aggregation -->
        <div class="card" style="margin:16px 0;padding:16px;background:var(--surface-2)">
          <h2>🔀 聚合方式</h2>
          <p class="text-sm text-muted mb-4">选择聚合依据，拥有对应属性的文章会自动出现在此聚合页</p>
          <div class="field">
            <label>聚合模式</label>
            <div style="display:flex;gap:10px;flex-wrap:wrap">
              <?php foreach ($modeLabels as $mk => $ml): ?>
              <label style="display:flex;align-items:center;gap:6px;cursor:pointer;padding:8px 14px;border:1.5px solid var(--border);border-radius:10px;font-size:13px;<?=($editPage['aggregate_mode']??'tag')===$mk?'background:var(--accent);border-color:var(--accent)':''?>">
                <input type="radio" name="aggregate_mode" value="<?=$mk?>" <?=($editPage['aggregate_mode']??'tag')===$mk?'checked':''?> style="width:16px;height:16px" onchange="this.closest('label').style.background='var(--accent)';document.querySelectorAll('label:has(input[name=aggregate_mode])').forEach(function(l){if(l!==this.closest('label'))l.style.background=''},this)"> <?=$ml?>
              </label>
              <?php endforeach; ?>
            </div>
          </div>

          <div id="aggTagFields" style="<?=($editPage['aggregate_mode']??'tag')==='tag'?'':'display:none'?>">
            <div class="field" style="margin-top:12px"><label>聚合标签 <span class="hint">· 逗号分隔，或点击下方标签添加</span></label>
              <input type="text" name="aggregate_tags" id="aggTags" value="<?=htmlspecialchars(implode(',', $editPage['aggregate_tags'] ?? []))?>" placeholder="标签1, 标签2">
            </div>
            <div style="display:flex;flex-wrap:wrap;gap:6px;margin-top:8px">
              <?php foreach ($allTags as $t): ?>
              <span class="tag-item" style="cursor:pointer;background:<?=in_array($t, $editPage['aggregate_tags']??[]) ? 'var(--accent)' : 'var(--surface)'?>"
                    onclick="toggleTag('<?=htmlspecialchars($t, ENT_QUOTES)?>', this)"><?=htmlspecialchars($t)?></span>
              <?php endforeach; ?>
            </div>
          </div>

          <div id="aggCategoryFields" class="field-row" style="margin-top:12px;<?=($editPage['aggregate_mode']??'tag')==='category'?'':'display:none'?>">
            <div class="field"><label>分类 Key <span class="hint">· 如 growth / seo</span></label><input type="text" name="aggregate_category" value="<?=htmlspecialchars($editPage['aggregate_category']??'')?>" placeholder="growth"></div>
          </div>

          <div id="aggAuthorFields" class="field-row" style="margin-top:12px;<?=($editPage['aggregate_mode']??'tag')==='author'?'':'display:none'?>">
            <div class="field"><label>作者 <span class="hint">· 作者名或邮箱</span></label><input type="text" name="aggregate_author" value="<?=htmlspecialchars($editPage['aggregate_author']??'')?>" placeholder="张三"></div>
          </div>

          <div class="field-row" style="margin-top:12px">
            <div class="field"><label>最大显示文章数</label><input type="number" name="max_articles" value="<?=htmlspecialchars($editPage['max_articles'] ?? 20)?>" min="1" max="100"></div>
            <div class="field"><label>布局</label><select name="layout"><option value="grid" <?=($editPage['layout']??'grid')==='grid'?'selected':''?>>网格</option><option value="list" <?=($editPage['layout']??'')==='list'?'selected':''?>>列表</option></select></div>
          </div>
          <div class="field-row" style="margin-top:12px">
            <div class="field"><label>排序</label><select name="sort_by"><option value="newest" <?=($editPage['sort_by']??'newest')==='newest'?'selected':''?>>最新发布</option><option value="popular" <?=($editPage['sort_by']??'')==='popular'?'selected':''?>>最受欢迎（按浏览）</option></select></div>
            <div class="field"><label style="display:flex;align-items:center;gap:8px;cursor:pointer"><input type="checkbox" name="show_description" value="1" <?=($editPage['show_description']??true)?'checked':''?> style="width:18px;height:18px">显示文章摘要</label></div>
          </div>

          <div style="margin-top:16px;padding-top:14px;border-top:1px solid var(--border-soft,var(--border))">
            <div style="font-weight:700;font-size:13px;margin-bottom:8px">🎯 转化目标与 CTA</div>
            <div class="field-row">
              <div class="field"><label>绑定转化目标 <span class="hint">· 点击 CTA 计入该目标</span></label>
                <select name="goal_id"><option value="">不绑定</option><?php foreach ($allGoals as $g): ?><option value="<?=htmlspecialchars($g['id'])?>" <?=($editPage['goal_id']??'')===$g['id']?'selected':''?>><?=htmlspecialchars($g['name'])?></option><?php endforeach; ?></select>
              </div>
              <div class="field"><label>按钮文案</label><input type="text" name="cta_button" value="<?=htmlspecialchars($editPage['cta_button']??'')?>" placeholder="如 预约免费诊断"></div>
            </div>
            <div class="field"><label>CTA 链接</label><input type="text" name="cta_url" value="<?=htmlspecialchars($editPage['cta_url']??'')?>" placeholder="https://... 或 /form/xxx"></div>
            <div class="field-row">
              <div class="field"><label>标题</label><input type="text" name="cta_title" value="<?=htmlspecialchars($editPage['cta_title']??'')?>" placeholder="留空用默认"></div>
              <div class="field"><label>说明</label><input type="text" name="cta_text" value="<?=htmlspecialchars($editPage['cta_text']??'')?>" placeholder="一句话价值主张"></div>
            </div>
          </div>
        </div>

        <!-- Preview matching articles -->
        <?php if ($editPage): ?>
        <div class="card" style="padding:16px;background:var(--surface)">
          <h2>📋 匹配预览 (<?=count($previewArticles)?> 篇)</h2>
          <?php if (empty($previewArticles)): ?>
          <p class="text-sm text-muted">所选标签暂无匹配的已发布文章</p>
          <?php else: ?>
          <div style="display:grid;gap:6px">
            <?php foreach ($previewArticles as $a): ?>
            <div style="display:flex;align-items:center;gap:8px;padding:8px 12px;background:var(--surface-2);border-radius:8px;font-size:13px">
              <span>📄</span>
              <span style="flex:1"><strong><?=htmlspecialchars($a['title'])?></strong></span>
              <span class="text-sm text-muted"><?=implode(', ', array_slice($a['tags']??[], 0, 3))?></span>
            </div>
            <?php endforeach; ?>
          </div>
          <?php endif; ?>
        </div>
        <?php endif; ?>

        <div class="flex gap-4">
          <button type="submit" class="btn btn-primary">保存聚合页</button>
          <a href="/landing-pages?view=aggregate" class="btn btn-ghost">取消</a>
        </div>
      </form>
    </div>
    <?php endif; ?>
  </div>
</div>

<script>
function toggleTag(tag, el) {
  var input = document.getElementById('aggTags');
  var tags = input.value.split(',').map(function(s){return s.trim()}).filter(Boolean);
  var idx = tags.indexOf(tag);
  if (idx >= 0) { tags.splice(idx, 1); el.style.background = ''; }
  else { tags.push(tag); el.style.background = '#38bdf8'; }
  input.value = tags.join(', ');
}
document.querySelectorAll('input[name=aggregate_mode]').forEach(function(r) {
  r.addEventListener('change', function() {
    var m = this.value;
    document.getElementById('aggTagFields').style.display = m === 'tag' ? '' : 'none';
    var cf = document.getElementById('aggCategoryFields');
    cf.style.display = m === 'category' ? '' : 'none';
    var af = document.getElementById('aggAuthorFields');
    af.style.display = m === 'author' ? '' : 'none';
  });
});
</script>
<?php admin_footer(); ?>
