<?php
/**
 * 落地页模块列表 — 可复用模块库
 * 前端页面由各种模块/区块组成，这里集中管理模块：新建、复用、编辑、启用/停用
 */
require_once __DIR__ . '/config.php';
require_login();
require_any_perm(['landing', 'pages', 'conversion', 'settings'], 'landing');

$modulesFile = DATA_DIR . '/page-modules.json';
$modules = json_read($modulesFile);

// 与构建器、前台渲染器共用同一份类型表（module 是引用类型，模块库自身不该再嵌套引用）
require_once __DIR__ . '/../lib/BlockRegistry.php';
$blockTypes = array_diff_key(block_types(), ['module' => 1]);

$message = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $action = $_POST['action'] ?? '';
    if ($action === 'save') {
        $id = $_POST['id'] ?? '';
        $data = [
            'name' => trim($_POST['name'] ?? ''),
            'type' => $_POST['type'] ?? 'text',
            'description' => trim($_POST['description'] ?? ''),
            'block' => [
                'type' => $_POST['type'] ?? 'text',
                'title' => $_POST['block_title'] ?? '',
                'subtitle' => $_POST['block_subtitle'] ?? '',
                'content' => $_POST['block_content'] ?? '',
                'image' => $_POST['block_image'] ?? '',
                'button_text' => $_POST['block_button_text'] ?? '',
                'button_url' => $_POST['block_button_url'] ?? '',
                'bg_color' => $_POST['block_bg_color'] ?? '',
            ],
            'enabled' => isset($_POST['enabled']),
            'updated_at' => date('Y-m-d H:i:s'),
        ];
        if (empty($id)) {
            $data['id'] = 'mdl_' . substr(bin2hex(random_bytes(6)), 0, 12);
            $data['created_at'] = date('Y-m-d H:i:s');
            $modules[] = $data;
        } else {
            foreach ($modules as &$m) { if ($m['id'] === $id) { $m = array_merge($m, $data); break; } }
        }
        json_write($modulesFile, $modules);
        $message = '模块已保存';
    }
    if ($action === 'delete') {
        $modules = array_values(array_filter($modules, fn($m) => $m['id'] !== ($_POST['id'] ?? '')));
        json_write($modulesFile, $modules);
        $message = '模块已删除';
    }
    if ($action === 'toggle') {
        foreach ($modules as &$m) {
            if ($m['id'] === ($_POST['id'] ?? '')) { $m['enabled'] = !($m['enabled'] ?? false); break; }
        }
        json_write($modulesFile, $modules);
        $message = '模块状态已更新';
    }
    $modules = json_read($modulesFile);
    if ($message !== '' && function_exists('admin_workspace_prg')) {
        admin_workspace_prg('success', $message);
    }
}

$editModule = null;
if (isset($_GET['edit'])) {
    foreach ($modules as $m) { if ($m['id'] === $_GET['edit']) { $editModule = $m; break; } }
}

admin_header('落地页模块');
?>
<div class="admin-layout">
  <?php admin_sidebar('page-modules'); ?>
  <div class="main">
    <?=admin_page_head([
        'title' => '落地页模块库',
        'tag' => '触达 Touch · 可复用区块',
        'tagline' => '模块化管理前端页面组件 · 可复用到任意落地页 · 共 ' . count($blockTypes) . ' 种区块类型',
        'actions' => array_values(array_filter([
            has_any_perm(['pages', 'content-hub', 'settings']) ? ['label' => '模块工厂', 'href' => '/modules', 'class' => 'btn btn-ghost btn-sm'] : null,
            ['html' => '<button type="button" class="btn btn-primary btn-sm" onclick="document.getElementById(\'addModal\').style.display=\'flex\'">＋ 新建模块</button>'],
        ])),
    ]) ?>
    <?php if ($message): ?><?=msg('success', $message)?><?php endif; ?>

    <!-- 统计卡片（紧凑条） -->
    <div class="of-flow-kpis mf-kpi-strip">
      <div class="of-flow-kpi"><div class="k-l">模块总数</div><div class="k-v"><?=count($modules)?></div></div>
      <div class="of-flow-kpi"><div class="k-l">启用中</div><div class="k-v" style="color:var(--ok)"><?=count(array_filter($modules, fn($m) => $m['enabled'] ?? false))?></div></div>
      <div class="of-flow-kpi"><div class="k-l">区块类型</div><div class="k-v" style="color:var(--warn)"><?=count($blockTypes)?></div></div>
      <div class="of-flow-kpi"><div class="k-l">落地页</div><div class="k-v" style="color:var(--accent)"><?=count(get_landing_pages())?></div></div>
    </div>

    <!-- 模块类型速查（默认折叠，避免 47 个徽标占据首屏） -->
    <details class="card pm-types">
      <summary>📦 可用区块类型（<?=count($blockTypes)?>）</summary>
      <div class="pm-types-grid">
        <?php foreach ($blockTypes as $bt => $bl): ?>
        <span class="badge badge-gray"><?=$bl?></span>
        <?php endforeach; ?>
      </div>
    </details>

    <!-- 模块列表 -->
    <div class="card of-table-wrap" style="padding:0;margin-bottom:12px">
      <table>
        <thead><tr><th>模块</th><th>类型</th><th>描述</th><th>状态</th><th>使用中</th><th>操作</th></tr></thead>
        <tbody>
          <?php if (empty($modules)): ?><tr><td colspan="6" class="empty"><?=empty_state('暂无模块','可复用模块是页面搭建的积木；先建一个再在构建器里引用。','创建模块','#add')?></td></tr><?php endif; ?>
          <?php foreach ($modules as $m):
            $typeLabel = $blockTypes[$m['type']] ?? $m['type'];
            $usageCount = count(array_filter(get_landing_pages(), function($lp) use ($m) {
                return isset($lp['modules']) && in_array($m['id'], $lp['modules']);
            }));
          ?>
          <tr>
            <td>
              <strong><?=htmlspecialchars($m['name'])?></strong>
              <div class="text-sm text-muted"><?=htmlspecialchars(substr($m['block']['title'] ?? '', 0, 40) ?: '')?></div>
            </td>
            <td><span class="badge badge-gray"><?=htmlspecialchars($typeLabel)?></span></td>
            <td class="text-sm text-muted"><?=htmlspecialchars(mb_substr($m['description'] ?? '', 0, 40))?></td>
            <td>
              <button class="btn btn-ghost btn-sm" onclick="toggleModule('<?=htmlspecialchars($m['id'])?>')"><?=($m['enabled'] ?? false) ? '<span style="color:var(--ok)">● 启用</span>' : '<span style="color:var(--text-3)">○ 停用</span>'?></button>
            </td>
            <td><span class="badge badge-gray"><?=$usageCount?> 页</span></td>
            <td style="white-space:nowrap">
              <?=admin_drawer_trigger('module', (string)$m['id'])?>
              <?php if (has_any_perm(['pages', 'content-hub', 'settings'])): ?><a href="/page-builder?module=<?=urlencode($m['id'])?>" class="btn btn-ghost btn-sm">➕ 应用到页面</a><?php endif; ?>
              <a href="?edit=<?=urlencode($m['id'])?>" class="btn btn-ghost btn-sm">✏️</a>
              <button class="btn btn-ghost btn-sm" style="color:var(--danger)" onclick="deleteModule('<?=htmlspecialchars($m['id'])?>')">🗑</button>
            </td>
          </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>

    <!-- 模块预览 / 使用说明（折叠） -->
    <details class="card pm-help">
      <summary>🔌 在落地页中使用模块</summary>
      <div class="pm-help-body">
        <p>1. 在「落地页构建器」中新建或编辑页面</p>
        <p>2. 点击「+ 从模块库插入」，选择已创建的模块</p>
        <p>3. 模块的内容会自动带入页面区块，可再微调</p>
        <p style="color:var(--muted)">当前版本：模块库用于统一管理可复用区块。应用按钮会跳转构建器并预填模块参数。</p>
      </div>
    </details>
  </div>
</div>

<!-- 新建/编辑模块弹窗 -->
<div id="addModal" style="display:none;position:fixed;inset:0;background:rgba(0,0,0,.5);z-index:1000;align-items:center;justify-content:center">
  <div style="background:var(--surface);border-radius:16px;padding:28px;width:560px;max-width:92vw;max-height:90vh;overflow-y:auto">
    <h3 style="margin:0 0 20px"><?=$editModule?'编辑模块':'新建模块'?></h3>
    <form method="post" id="add">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="save">
      <input type="hidden" name="id" value="<?=htmlspecialchars($editModule['id'] ?? '')?>">
      <div class="field-row">
        <div class="field"><label>模块名称</label><input type="text" name="name" required value="<?=htmlspecialchars($editModule['name'] ?? '')?>" placeholder="如：首页 Hero"></div>
        <div class="field"><label>区块类型</label><select name="type"><?php foreach ($blockTypes as $bt=>$bl): ?><option value="<?=$bt?>" <?=($editModule['type']??'')===$bt?'selected':''?>><?=$bl?></option><?php endforeach; ?></select></div>
      </div>
      <div class="field"><label>描述</label><input type="text" name="description" value="<?=htmlspecialchars($editModule['description'] ?? '')?>" placeholder="这个模块用来做什么"></div>
      <div class="field"><label>标题</label><input type="text" name="block_title" value="<?=htmlspecialchars($editModule['block']['title'] ?? '')?>"></div>
      <div class="field"><label>副标题</label><input type="text" name="block_subtitle" value="<?=htmlspecialchars($editModule['block']['subtitle'] ?? '')?>"></div>
      <div class="field"><label>内容</label><textarea name="block_content" rows="3"><?=htmlspecialchars($editModule['block']['content'] ?? '')?></textarea></div>
      <div class="field-row">
        <div class="field"><label>按钮文案</label><input type="text" name="block_button_text" value="<?=htmlspecialchars($editModule['block']['button_text'] ?? '')?>"></div>
        <div class="field"><label>按钮链接</label><input type="text" name="block_button_url" value="<?=htmlspecialchars($editModule['block']['button_url'] ?? '')?>"></div>
      </div>
      <div class="field-row">
        <div class="field"><label>背景色</label><input type="text" name="block_bg_color" value="<?=htmlspecialchars($editModule['block']['bg_color'] ?? '')?>" placeholder="#f5f5f5"></div>
        <div class="field"><label style="display:flex;align-items:center;gap:8px;cursor:pointer"><input type="checkbox" name="enabled" value="1" <?=($editModule['enabled'] ?? true)?'checked':''?> style="width:18px;height:18px">启用模块</label></div>
      </div>
      <div style="display:flex;gap:10px;justify-content:flex-end;margin-top:16px">
        <button type="button" class="btn btn-ghost" onclick="document.getElementById('addModal').style.display='none'">取消</button>
        <button type="submit" class="btn btn-primary">保存模块</button>
      </div>
    </form>
  </div>
</div>

<script>
<?php if ($editModule): ?>document.getElementById('addModal').style.display='flex';<?php endif; ?>
async function deleteModule(id) {
  if (!await ofConfirm('确定删除模块？')) return;
  var fd = new FormData();
  fd.append('action', 'delete');
  fd.append('id', id);
  fetch('page-modules.php', {method: 'POST', body: fd, headers: {'X-CSRF-Token': '<?=csrf_token()?>'}}).then(function(){ location.reload(); });
}
function toggleModule(id) {
  var fd = new FormData();
  fd.append('action', 'toggle');
  fd.append('id', id);
  fetch('page-modules.php', {method: 'POST', body: fd, headers: {'X-CSRF-Token': '<?=csrf_token()?>'}}).then(function(){ location.reload(); });
}
</script>
<?php admin_footer(); ?>
