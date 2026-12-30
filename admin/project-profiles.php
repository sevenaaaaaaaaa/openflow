<?php
declare(strict_types=1);
/**
 * 项目档案中心（系统设置 · /project-profiles）
 *
 * 每个项目拥有完全隔离的运行时目录（data/profiles/{project_id}/，gitignored）：
 *   - 切换档案 = 切换当前全局项目上下文（Session + Cookie）
 *   - 独立项目文档库（品牌规范 / 定位手册 / 写作 SOP，向人与外部强 Agent 开放）
 *   - 独立 CMS 配置与凭据（OpenFlow 本地 CMS 或 Sanity CMS 隔离 Token，0600 落盘）
 *   - 当项目启用 Sanity CMS 时，直接在后台统一管理内容队列、推草稿与人工一键发布
 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/../lib/ProjectProfiles.php';
require_once __DIR__ . '/../lib/SanityBridge.php';
require_once __DIR__ . '/../lib/MFlowFactory.php';
require_login();
require_perm('settings');

// 顶栏快速切换项目（GET ?switch={project_id}&back=/content-hub?tab=mflow）
if (isset($_GET['switch']) && is_string($_GET['switch']) && $_GET['switch'] !== '') {
    $sw = project_profile_switch($_GET['switch']);
    if (!empty($sw['ok'])) {
        flash('success', '已切换当前项目档案为：' . (string)($sw['profile']['name'] ?? $sw['project_id']));
    }
    $back = of_safe_redirect((string)($_GET['back'] ?? ''));
    header('Location: ' . ($back !== '' ? $back : '/project-profiles'));
    exit;
}

$activeId = project_profile_active_id();
$msg = '';
$msgType = 'success';
$sanityTestRes = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $act = (string)($_POST['pp_action'] ?? '');

    if ($act === 'switch_project') {
        $sw = project_profile_switch((string)($_POST['project_id'] ?? 'nownexts'));
        if (!empty($sw['ok'])) {
            flash('success', '已切换项目档案：' . (string)($sw['profile']['name'] ?? $sw['project_id']));
            $back = of_safe_redirect((string)($_POST['back'] ?? ''));
            header('Location: ' . ($back !== '' ? $back : '/project-profiles'));
            exit;
        }
        $msgType = 'error';
        $msg = '切换失败：项目不存在。';
    } elseif ($act === 'create_project') {
        $langs = array_values(array_filter(array_map('trim', explode(',', (string)($_POST['languages'] ?? 'zh,en')))));
        $r = project_profile_create([
            'id'         => (string)($_POST['id'] ?? ''),
            'name'       => (string)($_POST['name'] ?? ''),
            'tagline'    => (string)($_POST['tagline'] ?? ''),
            'domain'     => (string)($_POST['domain'] ?? ''),
            'cms_driver' => (string)($_POST['cms_driver'] ?? 'openflow_local'),
            'languages'  => $langs ?: ['zh', 'en'],
        ]);
        if (!empty($r['ok'])) {
            project_profile_switch((string)$r['profile']['id']);
            flash('success', '已创建并切换到新项目档案：' . (string)$r['profile']['name']);
            header('Location: /project-profiles?tab=config');
            exit;
        }
        $msgType = 'error';
        $msg = '创建失败：' . (string)($r['error'] ?? 'unknown');
    } elseif ($act === 'save_config') {
        $r = project_profile_save($activeId, [
            'name'        => (string)($_POST['name'] ?? ''),
            'tagline'     => (string)($_POST['tagline'] ?? ''),
            'domain'      => (string)($_POST['domain'] ?? ''),
            'languages'   => (string)($_POST['languages'] ?? ''),
            'brand_voice' => (string)($_POST['brand_voice'] ?? ''),
            'cms'         => [
                'driver'      => (string)($_POST['cms_driver'] ?? 'openflow_local'),
                'project_id'  => (string)($_POST['sanity_project_id'] ?? ''),
                'dataset'     => (string)($_POST['sanity_dataset'] ?? 'production'),
                'api_version' => (string)($_POST['sanity_api_version'] ?? '2025-01-01'),
                'token'       => (string)($_POST['sanity_token'] ?? ''),
                'doc_types'             => (string)($_POST['sanity_doc_types'] ?? 'blog,compositePage'),
                'studio_url'            => (string)($_POST['sanity_studio_url'] ?? ''),
                'forbidden_project_ids' => (string)($_POST['sanity_forbidden_ids'] ?? ''),
            ],
            'analytics'   => [
                'ga4_id'   => trim((string)($_POST['ga4_id'] ?? '')),
                'gsc_site' => trim((string)($_POST['gsc_site'] ?? '')),
            ],
            'webhooks'    => [
                'notify_url' => trim((string)($_POST['webhook_url'] ?? '')),
                'secret'     => trim((string)($_POST['webhook_secret'] ?? '')),
            ],
        ]);
        $msgType = !empty($r['ok']) ? 'success' : 'error';
        $msg = !empty($r['ok']) ? '当前项目独立配置已隔离保存（0600 凭据保护，留空密钥保持原值）。' : ('保存失败：' . (string)($r['error'] ?? ''));
    } elseif ($act === 'save_doc') {
        $docSlug = trim((string)($_POST['doc_slug'] ?? ''));
        $docBody = (string)($_POST['doc_content'] ?? '');
        $r = project_doc_save($activeId, $docSlug, $docBody);
        $msgType = !empty($r['ok']) ? 'success' : 'error';
        $msg = !empty($r['ok']) ? '项目文档已保存：' . (string)$r['slug'] . '.md' : ('保存文档失败：' . (string)($r['error'] ?? ''));
    } elseif ($act === 'seed_playbooks') {
        $r = project_profile_seed_playbooks($activeId, false);
        $msgType = !empty($r['ok']) ? 'success' : 'error';
        $msg = !empty($r['ok'])
            ? sprintf('已为项目 %s 注入标准规范包：新增 %d 篇，保留已有 %d 篇。', $activeId, count((array)($r['created'] ?? [])), count((array)($r['skipped'] ?? [])))
            : ('注入规范包失败：' . (string)($r['error'] ?? ''));
    } elseif ($act === 'test_sanity') {
        $prof = project_profile_active();
        $sanityTestRes = sanity_verify_connection((array)($prof['cms'] ?? []));
        $msgType = !empty($sanityTestRes['ok']) ? 'success' : 'error';
        $msg = !empty($sanityTestRes['ok'])
            ? sprintf('Sanity 连通正常：文档 %d 篇，草稿 %d 篇。', (int)($sanityTestRes['counts']['total'] ?? 0), (int)($sanityTestRes['counts']['drafts'] ?? 0))
            : ('Sanity 连通失败：' . (string)($sanityTestRes['error'] ?? '请检查 project_id / dataset / token'));
    } elseif ($act === 'sanity_create_draft') {
        $prof = project_profile_active();
        $r = sanity_create_or_replace_draft((array)($prof['cms'] ?? []), [
            '_type'    => trim((string)($_POST['doc_type'] ?? 'blog')) ?: 'blog',
            'title'    => trim((string)($_POST['title'] ?? '')),
            'slug'     => trim((string)($_POST['slug'] ?? '')),
            'language' => trim((string)($_POST['language'] ?? 'en')),
            'excerpt'  => trim((string)($_POST['excerpt'] ?? '')),
        ]);
        $msgType = !empty($r['ok']) ? 'success' : 'error';
        $msg = !empty($r['ok']) ? '已写入 Sanity 草稿：' . (string)$r['draft_id'] : ('推草稿失败：' . (string)($r['error'] ?? ''));
    } elseif ($act === 'sanity_gate_check') {
        $prof = project_profile_active();
        $did = trim((string)($_POST['draft_id'] ?? ''));
        $q = sanity_query((array)($prof['cms'] ?? []), '*[_id == $id][0]', ['id' => $did]);
        if (!empty($q['ok']) && is_array($q['result'] ?? null)) {
            $g = sanity_gate_document((array)$q['result']);
            $msgType = !empty($g['ok']) ? 'success' : 'error';
            $msg = !empty($g['ok'])
                ? sprintf('门禁体检通过 (%s · weq=%d · warnings=%d)', $did, (int)($g['metrics']['weq'] ?? 0), count((array)$g['warnings']))
                : ('门禁体检拦截 (' . $did . ')：' . implode('；', (array)$g['blocks']));
        } else {
            $msgType = 'error';
            $msg = '拉取草稿失败：' . (string)($q['error'] ?? '草稿不存在');
        }
    } elseif ($act === 'sanity_publish') {
        $prof = project_profile_active();
        $r = sanity_publish_draft((array)($prof['cms'] ?? []), trim((string)($_POST['draft_id'] ?? '')), null, [
            'enforce_gate' => empty($_POST['skip_gate']),
            'skip_gate'    => !empty($_POST['skip_gate']),
        ]);
        $msgType = !empty($r['ok']) ? 'success' : 'error';
        $msg = !empty($r['ok']) ? '已人工审批发布到 Sanity 正式文档：' . (string)$r['published_id'] : ('发布失败：' . (string)($r['error'] ?? ''));
    } elseif ($act === 'sanity_unpublish') {
        $prof = project_profile_active();
        $r = sanity_unpublish((array)($prof['cms'] ?? []), trim((string)($_POST['doc_id'] ?? '')));
        $msgType = !empty($r['ok']) ? 'success' : 'error';
        $msg = !empty($r['ok']) ? '已将 Sanity 文档撤回为草稿：' . (string)$r['draft_id'] : ('撤回失败：' . (string)($r['error'] ?? ''));
    }
}

$active = project_profile_active();
$activeId = (string)$active['id'];
$profiles = project_profile_list();
$tab = (string)($_GET['tab'] ?? 'overview');
$docs = project_doc_list($activeId);
$editDocSlug = trim((string)($_GET['doc'] ?? ($docs[0]['slug'] ?? 'overview')));
$activeDoc = $editDocSlug !== '' ? project_doc_get($activeId, $editDocSlug) : null;
$projTasks = mflow_task_list(['project_id' => $activeId], 100);
$isSanity = (($active['cms']['driver'] ?? '') === 'sanity');
$sanityDocs = [];
$sanityErr = '';
if ($tab === 'sanity' && $isSanity && !empty($active['cms']['project_id'])) {
    $sRes = sanity_list_documents((array)$active['cms'], ['limit' => 50]);
    if (!empty($sRes['ok'])) $sanityDocs = (array)($sRes['documents'] ?? []);
    else $sanityErr = (string)($sRes['error'] ?? '');
}

admin_header('项目档案 · ' . (string)$active['name']);
?>
<div class="admin-layout">
  <?php admin_sidebar('project-profiles'); ?>
  <div class="main of-plugin-main">
    <div class="of-flow-head">
      <div>
        <h1>项目档案中心 <span class="of-pill of-pill-accent">当前：<?=htmlspecialchars((string)$active['name'])?></span></h1>
        <p class="sub">每个项目拥有完全隔离的配置、凭据、项目文档与内容队列（全部落盘于运行时目录 <code>data/profiles/</code>，不进代码仓库）；切换档案即切换项目。</p>
      </div>
      <div style="display:flex;gap:8px;flex-wrap:wrap">
        <a class="btn btn-primary btn-sm" href="/content-hub?tab=mflow&amp;sub=board">打开该项目内容看板 →</a>
      </div>
    </div>

    <?php if ($msg): ?><?=msg($msgType, $msg)?><?php endif; ?>

    <div class="of-flow-kpis">
      <div class="of-flow-kpi"><div class="k-l">已建项目档案</div><div class="k-v"><?=count($profiles)?></div></div>
      <div class="of-flow-kpi"><div class="k-l">当前项目 CMS</div><div class="k-v" style="font-size:18px"><?=htmlspecialchars((string)($active['cms']['driver'] ?? 'openflow_local'))?></div></div>
      <div class="of-flow-kpi"><div class="k-l">本项目内容队列</div><div class="k-v"><?=count($projTasks)?></div></div>
      <div class="of-flow-kpi"><div class="k-l">本项目文档数</div><div class="k-v"><?=count($docs)?></div></div>
    </div>

    <nav class="of-flow-tabs">
      <a class="of-flow-tab <?=$tab === 'overview' ? 'on' : ''?>" href="/project-profiles?tab=overview">项目切换与档案 (<?=count($profiles)?>)</a>
      <a class="of-flow-tab <?=$tab === 'docs' ? 'on' : ''?>" href="/project-profiles?tab=docs">项目文档库 (<?=count($docs)?>)</a>
      <a class="of-flow-tab <?=$tab === 'config' ? 'on' : ''?>" href="/project-profiles?tab=config">独立隔离配置</a>
      <?php if ($isSanity): ?>
      <a class="of-flow-tab <?=$tab === 'sanity' ? 'on' : ''?>" href="/project-profiles?tab=sanity">Sanity 草稿与发布台</a>
      <?php endif; ?>
    </nav>

    <?php if ($tab === 'docs'): ?>
      <div style="display:grid;grid-template-columns:240px minmax(0,1fr);gap:14px;align-items:start" class="wf-studio-grid">
        <div class="card">
          <h3><?=htmlspecialchars((string)$active['name'])?> 文档列表</h3>
          <div style="display:grid;gap:6px;margin:10px 0">
            <?php foreach ($docs as $d): ?>
              <a class="btn <?=$d['slug'] === $editDocSlug ? 'btn-primary' : 'btn-ghost'?> btn-sm" style="justify-content:flex-start" href="/project-profiles?tab=docs&doc=<?=urlencode($d['slug'])?>">📄 <?=htmlspecialchars($d['title'])?></a>
            <?php endforeach; ?>
          </div>
          <form method="get" style="display:grid;gap:6px;margin-top:12px;padding-top:10px;border-top:1px solid var(--border)">
            <input type="hidden" name="tab" value="docs">
            <input name="doc" placeholder="新建文档 slug（如 brand-voice）" required>
            <button class="btn btn-ghost btn-sm">+ 打开/新建文档</button>
          </form>
          <form method="post" style="margin-top:8px">
            <?=csrf_field()?>
            <input type="hidden" name="pp_action" value="seed_playbooks">
            <button class="btn btn-ghost btn-sm" style="width:100%">注入 MFlow 标准规范包 (6篇)</button>
          </form>
        </div>
        <div class="card">
          <h2>编辑文档：<code><?=htmlspecialchars($editDocSlug)?>.md</code>（项目 <code><?=htmlspecialchars($activeId)?></code> 隔离空间）</h2>
          <form method="post" style="display:grid;gap:10px;margin-top:10px">
            <?=csrf_field()?>
            <input type="hidden" name="pp_action" value="save_doc">
            <input type="hidden" name="doc_slug" value="<?=htmlspecialchars($editDocSlug)?>">
            <textarea name="doc_content" rows="16" style="font-family:var(--font-mono);font-size:13px" placeholder="# 标题&#10;&#10;在这里编写该项目专属的品牌规范、内容策略、渠道 SOP（外部 Agent 可通过 MCP project_read_docs 直接读取）…"><?=htmlspecialchars((string)($activeDoc['content'] ?? "# {$editDocSlug}\n\n"))?></textarea>
            <button class="btn btn-primary" style="width:fit-content">保存项目文档</button>
          </form>
        </div>
      </div>
    <?php elseif ($tab === 'config'): ?>
      <div class="card mb-4">
        <h2>项目独立配置：<?=htmlspecialchars((string)$active['name'])?>（<code>data/profiles/<?=htmlspecialchars($activeId)?>/config.json</code>）</h2>
        <p class="sub">此处所有域名、CMS 凭据、分析 ID 与 Webhook 密钥仅归属当前项目，与其它项目完全物理隔离。</p>
        <form method="post" style="display:grid;gap:12px;margin-top:12px">
          <?=csrf_field()?>
          <input type="hidden" name="pp_action" value="save_config">
          <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:10px">
            <div class="field"><label>项目名称</label><input name="name" value="<?=htmlspecialchars((string)$active['name'])?>" required></div>
            <div class="field"><label>站点域名</label><input name="domain" value="<?=htmlspecialchars((string)($active['domain'] ?? ''))?>" placeholder="https://example.com"></div>
            <div class="field"><label>目标语种（逗号分隔）</label><input name="languages" value="<?=htmlspecialchars(implode(',', (array)($active['languages'] ?? ['zh','en'])))?>"></div>
            <div class="field"><label>CMS 驱动</label>
              <select name="cms_driver">
                <option value="openflow_local" <?=($active['cms']['driver'] ?? '') === 'openflow_local' ? 'selected' : ''?>>OpenFlow 本地文章库</option>
                <option value="sanity" <?=($active['cms']['driver'] ?? '') === 'sanity' ? 'selected' : ''?>>Sanity CMS（支持草稿与一键发布）</option>
              </select>
            </div>
          </div>
          <div class="field"><label>一句话定位</label><input name="tagline" value="<?=htmlspecialchars((string)($active['tagline'] ?? ''))?>"></div>
          <div class="field"><label>品牌语调与内容要求</label><textarea name="brand_voice" rows="2"><?=htmlspecialchars((string)($active['brand_voice'] ?? ''))?></textarea></div>

          <fieldset style="border:1px solid var(--border);border-radius:12px;padding:12px">
            <legend style="font-weight:700;padding:0 6px">Sanity CMS 隔离凭据 <?=!empty($active['cms']['token']) ? '<span class="of-pill of-pill-ok">已配置 Token</span>' : ''?></legend>
            <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(170px,1fr));gap:8px">
              <div class="field"><label>Sanity Project ID</label><input name="sanity_project_id" value="<?=htmlspecialchars((string)($active['cms']['project_id'] ?? ''))?>" placeholder="如 8 位项目 ID"></div>
              <div class="field"><label>Dataset</label><input name="sanity_dataset" value="<?=htmlspecialchars((string)($active['cms']['dataset'] ?? 'production'))?>"></div>
              <div class="field"><label>API Version</label><input name="sanity_api_version" value="<?=htmlspecialchars((string)($active['cms']['api_version'] ?? '2025-01-01'))?>"></div>
              <div class="field"><label>文档类型（逗号分隔）</label><input name="sanity_doc_types" value="<?=htmlspecialchars(implode(',', (array)($active['cms']['doc_types'] ?? ['blog','news','compositePage'])))?>"></div>
            </div>
            <div class="field"><label>Sanity API Token（带读写权限，留空保持原密钥不变）</label><input type="password" name="sanity_token" placeholder="留空表示不修改已保存 Token"></div>
            <div class="field"><label>Sanity Studio URL（可选）</label><input name="sanity_studio_url" value="<?=htmlspecialchars((string)($active['cms']['studio_url'] ?? ''))?>" placeholder="https://studio.example.com"></div>
            <div class="field"><label>禁止写入的 Sanity Project ID（防串库护栏，逗号分隔）</label><input name="sanity_forbidden_ids" value="<?=htmlspecialchars(implode(',', (array)($active['cms']['forbidden_project_ids'] ?? [])))?>" placeholder="填写其它项目 ID 防止误写"></div>
          </fieldset>

          <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:10px">
            <div class="field"><label>GA4 Measurement ID</label><input name="ga4_id" value="<?=htmlspecialchars((string)($active['analytics']['ga4_id'] ?? ''))?>"></div>
            <div class="field"><label>GSC Site URL</label><input name="gsc_site" value="<?=htmlspecialchars((string)($active['analytics']['gsc_site'] ?? ''))?>"></div>
            <div class="field"><label>独立通知 Webhook URL</label><input name="webhook_url" value="<?=htmlspecialchars((string)($active['webhooks']['notify_url'] ?? ''))?>"></div>
            <div class="field"><label>Webhook Secret（留空不改）</label><input type="password" name="webhook_secret" placeholder="留空不改"></div>
          </div>

          <div style="display:flex;gap:8px;flex-wrap:wrap">
            <button class="btn btn-primary">保存当前项目隔离配置</button>
            <?php if ($isSanity): ?>
              <button class="btn btn-ghost" type="submit" name="pp_action" value="test_sanity">测试 Sanity 连通性</button>
            <?php endif; ?>
          </div>
        </form>
      </div>
    <?php elseif ($tab === 'sanity' && $isSanity): ?>
      <div class="card mb-4">
        <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px">
          <div>
            <h2 style="margin:0">Sanity 草稿推送与人工审批发布台 · <?=htmlspecialchars((string)$active['name'])?></h2>
            <p class="sub">Project ID: <code><?=htmlspecialchars((string)($active['cms']['project_id'] ?: '未配置'))?></code> · Dataset: <code><?=htmlspecialchars((string)($active['cms']['dataset'] ?? 'production'))?></code></p>
          </div>
          <form method="post"><?=csrf_field()?><input type="hidden" name="pp_action" value="test_sanity"><button class="btn btn-ghost btn-sm">检查连通性</button></form>
        </div>
        <?php if (empty($active['cms']['project_id'])): ?>
          <?=empty_state('尚未填写该项目 Sanity Project ID 与 Token', '先在「独立隔离配置」中填入当前项目的 Sanity Project ID 与 API Token，保存后即可实时管理草稿与一键发布。', '前往配置 Sanity 凭据', '/project-profiles?tab=config')?>
        <?php else: ?>
          <form method="post" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(160px,1fr));gap:8px;margin-top:12px;align-items:end">
            <?=csrf_field()?>
            <input type="hidden" name="pp_action" value="sanity_create_draft">
            <div class="field"><label>文档类型</label>
              <select name="doc_type">
                <?php foreach ((array)($active['cms']['doc_types'] ?? ['blog','news','compositePage']) as $dt): ?>
                  <option value="<?=htmlspecialchars((string)$dt)?>"><?=htmlspecialchars((string)$dt)?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="field"><label>标题</label><input name="title" placeholder="文章/页面标题" required></div>
            <div class="field"><label>Slug</label><input name="slug" placeholder="url-slug" required></div>
            <div class="field"><label>语种</label><input name="language" value="<?=htmlspecialchars((string)($active['languages'][0] ?? 'en'))?>"></div>
            <button class="btn btn-primary btn-sm">+ 推为 Sanity 草稿</button>
          </form>
        <?php endif; ?>
      </div>

      <?php if ($sanityErr !== ''): ?><?=msg('error', '拉取 Sanity 列表失败：' . $sanityErr)?><?php endif; ?>

      <div class="card">
        <h2>Sanity 实时草稿与文档列表（<?=count($sanityDocs)?>）</h2>
        <?php if (!$sanityDocs): ?>
          <?=empty_state('暂无拉取到的 Sanity 文档', '配置好 Project ID 与 Token 后，这里会实时列出该项目的 drafts.* 草稿与已发布文档，支持一键审批发布或撤回。', '检查独立配置', '/project-profiles?tab=config')?>
        <?php else: ?>
          <table>
            <thead><tr><th>状态</th><th>类型 / 语种</th><th>标题 / Slug</th><th>更新时间</th><th>人工发布闸门</th></tr></thead>
            <tbody>
              <?php foreach ($sanityDocs as $sd): ?>
              <tr>
                <td><span class="of-pill <?=$sd['is_draft'] ? 'of-pill-warn' : 'of-pill-ok'?>"><?=$sd['is_draft'] ? '草稿 drafts' : '已发布'?></span></td>
                <td><code><?=htmlspecialchars($sd['type'])?></code><?=!empty($sd['lang']) ? ' · ' . htmlspecialchars($sd['lang']) : ''?></td>
                <td><strong><?=htmlspecialchars($sd['title'])?></strong><br><code style="font-size:11px"><?=htmlspecialchars($sd['slug'] ?: $sd['id'])?></code></td>
                <td><?=htmlspecialchars(substr($sd['updated_at'], 0, 19))?></td>
                <td>
                  <?php if ($sd['is_draft']): ?>
                    <form method="post" style="display:inline"><?=csrf_field()?><input type="hidden" name="pp_action" value="sanity_gate_check"><input type="hidden" name="draft_id" value="<?=htmlspecialchars($sd['id'])?>"><button class="btn btn-ghost btn-sm">门禁体检</button></form>
                    <form method="post" style="display:inline"><?=csrf_field()?><input type="hidden" name="pp_action" value="sanity_publish"><input type="hidden" name="draft_id" value="<?=htmlspecialchars($sd['id'])?>"><button class="btn btn-primary btn-sm">过门禁发布</button></form>
                  <?php else: ?>
                    <form method="post" style="display:inline"><?=csrf_field()?><input type="hidden" name="pp_action" value="sanity_unpublish"><input type="hidden" name="doc_id" value="<?=htmlspecialchars($sd['id'])?>"><button class="btn btn-ghost btn-sm">撤回草稿</button></form>
                  <?php endif; ?>
                </td>
              </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        <?php endif; ?>
      </div>
    <?php else: ?>
      <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(270px,1fr));gap:14px;margin-bottom:18px">
        <?php foreach ($profiles as $pr): $isCur = $pr['id'] === $activeId; ?>
        <div class="card" style="<?=$isCur ? 'border-color:var(--accent);box-shadow:0 0 0 2px var(--accent-soft)' : ''?>">
          <div style="display:flex;justify-content:space-between;align-items:center;gap:8px;margin-bottom:6px">
            <strong style="font-size:16px"><?=htmlspecialchars((string)$pr['name'])?></strong>
            <span class="of-pill <?=$isCur ? 'of-pill-accent' : ''?>"><?=$isCur ? '当前活动' : htmlspecialchars((string)$pr['id'])?></span>
          </div>
          <p class="muted" style="font-size:12.5px;margin-bottom:10px"><?=htmlspecialchars((string)($pr['tagline'] ?: $pr['domain']))?></p>
          <div style="display:flex;gap:6px;flex-wrap:wrap;margin-bottom:12px">
            <span class="of-pill">CMS: <?=htmlspecialchars((string)$pr['cms_driver'])?></span>
            <span class="of-pill">文档: <?=(int)$pr['docs_count']?></span>
            <span class="of-pill <?=!empty($pr['cms_ready']) ? 'of-pill-ok' : 'of-pill-warn'?>"><?=!empty($pr['cms_ready']) ? '凭据就绪' : '待配凭据'?></span>
          </div>
          <div style="display:flex;gap:6px;flex-wrap:wrap">
            <?php if (!$isCur): ?>
              <form method="post" style="display:inline"><?=csrf_field()?><input type="hidden" name="pp_action" value="switch_project"><input type="hidden" name="project_id" value="<?=htmlspecialchars((string)$pr['id'])?>"><button class="btn btn-primary btn-sm">切换到此项目</button></form>
            <?php else: ?>
              <a class="btn btn-primary btn-sm" href="/project-profiles?tab=config">管理隔离配置</a>
              <a class="btn btn-ghost btn-sm" href="/project-profiles?tab=docs">项目文档</a>
              <?php if ($pr['cms_driver'] === 'sanity'): ?><a class="btn btn-ghost btn-sm" href="/project-profiles?tab=sanity">Sanity 发布台</a><?php endif; ?>
            <?php endif; ?>
          </div>
        </div>
        <?php endforeach; ?>
      </div>

      <div class="card">
        <h2>+ 新建完全隔离的项目档案</h2>
        <form method="post" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(160px,1fr));gap:8px;align-items:end;margin-top:10px">
          <?=csrf_field()?>
          <input type="hidden" name="pp_action" value="create_project">
          <div class="field"><label>项目 ID（slug）</label><input name="id" placeholder="如 libtv" required></div>
          <div class="field"><label>项目名称</label><input name="name" placeholder="如 LibTV" required></div>
          <div class="field"><label>域名</label><input name="domain" placeholder="https://example.com"></div>
          <div class="field"><label>CMS 驱动</label><select name="cms_driver"><option value="openflow_local">OpenFlow 本地</option><option value="sanity">Sanity CMS</option></select></div>
          <div class="field"><label>目标语种</label><input name="languages" value="en,zh"></div>
          <button class="btn btn-primary btn-sm">创建并切换</button>
        </form>
      </div>
    <?php endif; ?>
  </div>
</div>
<?php admin_footer(); ?>
