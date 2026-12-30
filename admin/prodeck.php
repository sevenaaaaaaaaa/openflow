<?php
/**
 * ProDeck（Project Deck）— 综合项目托管、精细化角色管理、设备绑定与受限分享控制台
 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/../lib/ProDeck.php';
require_login();
require_perm('prodeck');

$msg = '';
$err = '';
$isSuper = pd_is_super_admin();
$activeSlug = strtolower(trim((string)($_GET['slug'] ?? '')));
$activeTab = $activeSlug !== '' ? 'projects' : strtolower(trim((string)($_GET['tab'] ?? 'projects')));
if (!$isSuper && $activeTab !== 'projects') $activeTab = 'projects';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $act = (string)($_POST['act'] ?? '');
    $postSlug = strtolower(trim((string)($_POST['slug'] ?? '')));
    $me = (string)($_SESSION['admin_user'] ?? 'admin');
    try {
        if ($act === 'create') {
            $r = rh_create_project(
                $postSlug,
                trim((string)($_POST['name'] ?? '')),
                trim((string)($_POST['description'] ?? '')),
                (string)($_POST['visibility'] ?? 'public'),
                $me,
                (string)($_POST['kind'] ?? 'static'),
                trim((string)($_POST['tags'] ?? '')),
                (string)($_POST['template'] ?? 'default')
            );
            if ($r['ok']) {
                header('Location: /prodeck?slug=' . rawurlencode($postSlug) . '&msg=created');
                exit;
            }
            $err = (string)($r['error'] ?? '创建失败');
        } elseif ($act === 'publish') {
            $activeSlug = $postSlug;
            $note = trim((string)($_POST['note'] ?? ''));
            $src = trim((string)($_POST['src'] ?? ''));
            if (!empty($_FILES['zip']['tmp_name']) && is_uploaded_file($_FILES['zip']['tmp_name'])) {
                $r = rh_publish_zip($postSlug, (string)$_FILES['zip']['tmp_name'], $note, $me);
            } elseif (!empty($_FILES['files']['name'][0])) {
                $batch = [];
                $names = (array)$_FILES['files']['name'];
                $tmps = (array)$_FILES['files']['tmp_name'];
                $errs = (array)$_FILES['files']['error'];
                foreach ($names as $i => $fname) {
                    if (($errs[$i] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK && is_uploaded_file((string)$tmps[$i])) {
                        $batch[] = ['name' => (string)$fname, 'tmp_name' => (string)$tmps[$i]];
                    }
                }
                $r = rh_publish_static_files($postSlug, $batch, $note, $me);
            } elseif ($src !== '') {
                $r = rh_publish($postSlug, $src, $note, $me);
            } else {
                $r = ['ok' => false, 'error' => '请上传 ZIP、静态文件或填写服务器目录路径'];
            }
            if ($r['ok']) {
                $msg = "已发布 v{$r['version']}（{$r['files']} 个文件，" . number_format(((int)$r['bytes']) / 1024, 1) . ' KB）';
            } else {
                $err = (string)($r['error'] ?? '发布失败');
            }
        } elseif ($act === 'collab_add') {
            $activeSlug = $postSlug;
            $p = rh_project($postSlug);
            if ($p) {
                $r = pd_set_collaborator(
                    (int)$p['id'],
                    (string)($_POST['identity'] ?? ''),
                    (string)($_POST['display_name'] ?? ''),
                    (string)($_POST['role'] ?? 'observer')
                );
                if ($r['ok']) $msg = '协作者角色已更新';
                else $err = (string)($r['error'] ?? '添加失败');
            }
        } elseif ($act === 'collab_rm') {
            $activeSlug = $postSlug;
            $p = rh_project($postSlug);
            if ($p) {
                pd_remove_collaborator((int)$p['id'], (string)($_POST['identity'] ?? ''));
                $msg = '已移除协作者';
            }
        } elseif ($act === 'rename') {
            $activeSlug = $postSlug;
            $r = rh_update_project(
                $postSlug,
                trim((string)($_POST['name'] ?? '')),
                trim((string)($_POST['description'] ?? '')),
                trim((string)($_POST['tags'] ?? ''))
            );
            if ($r['ok']) $msg = '项目信息已更新';
            else $err = (string)($r['error'] ?? '更新失败');
        } elseif ($act === 'activate') {
            $activeSlug = $postSlug;
            $p = rh_project($postSlug);
            if ($p && rh_activate((int)$p['id'], (int)($_POST['version'] ?? 0))) $msg = '已切换生效版本';
            else $err = '切换失败';
        } elseif ($act === 'visibility') {
            $activeSlug = $postSlug;
            $p = rh_project($postSlug);
            if ($p && rh_set_visibility((int)$p['id'], (string)($_POST['visibility'] ?? 'members'), (string)($_POST['password'] ?? ''))) $msg = '访问门槛已更新';
            else $err = '更新失败';
        } elseif ($act === 'protection') {
            $activeSlug = $postSlug;
            $p = rh_project($postSlug);
            if (!$isSuper) {
                $err = '仅超级管理员可修改内容防护策略';
            } elseif ($p) {
                rh_set_protection((int)$p['id'], [
                    'no_export' => !empty($_POST['no_export']),
                    'no_print' => !empty($_POST['no_print']),
                    'no_copy' => !empty($_POST['no_copy']),
                    'anti_scrape' => !empty($_POST['anti_scrape']),
                    'bind_page_device' => !empty($_POST['bind_page_device']),
                    'watermark' => !empty($_POST['watermark']),
                    'restrict_observers' => !empty($_POST['restrict_observers']),
                    'max_keep_versions' => (int)($_POST['max_keep_versions'] ?? 0),
                    'watermark_text' => (string)($_POST['watermark_text'] ?? ''),
                ]);
                $msg = '项目安全与防泄漏策略已保存';
            }
        } elseif ($act === 'share') {
            $activeSlug = $postSlug;
            $expPreset = (string)($_POST['exp_preset'] ?? '');
            $expiresAt = '';
            if ($expPreset === 'custom') {
                $expiresAt = str_replace('T', ' ', trim((string)($_POST['exp_custom'] ?? '')));
            } elseif (is_numeric($expPreset) && (int)$expPreset > 0) {
                $expiresAt = date('Y-m-d H:i:s', time() + (int)$expPreset * 3600);
            }
            $r = rh_make_share_ex($postSlug, [
                'note' => trim((string)($_POST['share_note'] ?? '')),
                'version_mode' => (string)($_POST['version_mode'] ?? 'latest'),
                'pinned_version' => (int)($_POST['pinned_version'] ?? 0),
                'expires_at' => $expiresAt,
                'max_views' => (int)($_POST['max_views'] ?? 0),
                'max_devices' => (int)($_POST['max_devices'] ?? 0),
                'revoke_on_device_mismatch' => !empty($_POST['revoke_on_device_mismatch']),
                'require_login' => !empty($_POST['require_login']),
                'passcode' => (string)($_POST['share_passcode'] ?? ''),
                'allowed_role' => (string)($_POST['allowed_role'] ?? 'viewer'),
                'allow_export' => !empty($_POST['share_no_export']) ? -1 : 1,
                'allow_print' => !empty($_POST['share_no_print']) ? -1 : 1,
                'allow_copy' => !empty($_POST['share_no_copy']) ? -1 : 1,
                'watermark_enabled' => !empty($_POST['share_watermark']),
                'watermark_text' => (string)($_POST['share_wm_text'] ?? ''),
                'created_by' => $me,
            ]);
            if (!empty($r['ok'])) {
                $msg = '受限分享链接已生成：' . of_abs_url('/p/' . $postSlug . '?t=' . $r['token']);
            } else {
                $err = (string)($r['error'] ?? '生成失败');
            }
        } elseif ($act === 'share_revoke') {
            $activeSlug = $postSlug;
            $p = rh_project($postSlug);
            if ($p && rh_revoke_share((int)$p['id'], (int)($_POST['share_id'] ?? 0), '由 ' . $me . ' 手动吊销')) {
                $msg = '分享链接已吊销';
            } else {
                $err = '吊销失败';
            }
        } elseif ($act === 'delete') {
            if (!$isSuper) {
                $err = '仅超级管理员可删除项目';
            } elseif (rh_delete_project($postSlug)) {
                header('Location: /prodeck?msg=deleted');
                exit;
            } else {
                $err = '删除失败';
            }
        } elseif ($isSuper && $act === 'device_reset') {
            $activeTab = 'accounts';
            $tu = trim((string)($_POST['username'] ?? ''));
            if (pd_device_reset($tu, $me)) $msg = "已重置 {$tu} 的设备绑定并恢复登录权限（下次登录将重新记录设备与浏览器）";
            else $err = '重置失败';
        } elseif ($isSuper && $act === 'device_revoke') {
            $activeTab = 'accounts';
            $tu = trim((string)($_POST['username'] ?? ''));
            if (pd_device_revoke($tu, trim((string)($_POST['reason'] ?? '')), $me)) $msg = "已立即销毁 {$tu} 的登录权限并踢出在线会话";
            else $err = '操作失败';
        } elseif ($isSuper && $act === 'device_lock_toggle') {
            $activeTab = 'accounts';
            $tu = trim((string)($_POST['username'] ?? ''));
            $en = !empty($_POST['enabled']);
            if (pd_device_set_lock($tu, $en, $me)) $msg = "已将 {$tu} 的设备绑定锁设为：" . ($en ? '开启' : '关闭');
            else $err = '超级管理员不可修改设备锁';
        } elseif ($isSuper && $act === 'observer_create') {
            $activeTab = 'accounts';
            $tu = trim((string)($_POST['username'] ?? ''));
            $users = get_users();
            if ($tu === '' || !preg_match('/^[A-Za-z0-9._-]{2,40}$/', $tu)) {
                $err = '用户名格式无效（仅允许 2–40 位字母/数字/点/下划线/短横线）';
            } elseif (isset($users[$tu])) {
                $err = "账号 {$tu} 已存在";
            } else {
                $custom = of_custom_roles();
                if (!isset($custom['prodeck_observer'])) {
                    $custom['prodeck_observer'] = [
                        'label' => 'ProDeck 观察员（高密只读/设备绑定）',
                        'perms' => ['prodeck_observe'],
                        'updated_at' => date('Y-m-d H:i:s'),
                    ];
                    json_write(DATA_DIR . '/roles.json', $custom);
                }
                $pw = trim((string)($_POST['password'] ?? '')) ?: pd_generate_strong_password(18);
                $dname = trim((string)($_POST['display_name'] ?? '')) ?: ('观察员 · ' . $tu);
                $users[$tu] = [
                    'password_hash' => password_hash($pw, PASSWORD_DEFAULT),
                    'role' => 'prodeck_observer',
                    'name' => $dname,
                    'email' => '',
                    'device_lock' => true,
                ];
                save_users($users);
                pd_device_ensure_record($tu, true);
                foreach ((array)($_POST['assign_slugs'] ?? []) as $as) {
                    $pr = rh_project(strtolower(trim((string)$as)));
                    if ($pr) pd_set_collaborator((int)$pr['id'], $tu, $dname, 'observer');
                }
                pd_log_security_event('observer_account_created', 'info', $tu, '', 0, "超级管理员 {$me} 创建了观察员账号");
                $msg = "已创建观察员账号 {$tu}，18 位随机密码（仅展示一次，请妥善保存）：{$pw}";
            }
        } elseif ($isSuper && $act === 'observer_reset_pw') {
            $activeTab = 'accounts';
            $tu = trim((string)($_POST['username'] ?? ''));
            $users = get_users();
            if (isset($users[$tu]) && ($users[$tu]['role'] ?? '') !== 'admin') {
                $pw = pd_generate_strong_password(18);
                $users[$tu]['password_hash'] = password_hash($pw, PASSWORD_DEFAULT);
                save_users($users);
                pd_log_security_event('account_password_reset', 'info', $tu, '', 0, "超级管理员 {$me} 重置了 18 位随机密码");
                $msg = "已为 {$tu} 重置 18 位随机密码（仅展示一次）：{$pw}";
            } else {
                $err = '目标账号无效或不可在此重置超级管理员密码';
            }
        }
    } catch (Throwable $e) {
        $err = $e->getMessage();
    }
}

if ($msg === '' && !empty($_GET['msg'])) {
    $msg = match ((string)$_GET['msg']) {
        'created' => '项目已创建。静态项目可上传文件/ZIP，动态项目可直接在下方预览区进入「编辑模式」协作。',
        'deleted' => '项目已软删并移入 _trash/。',
        default => '',
    };
}

$projects = rh_projects();
$totalBytes = rh_total_bytes();
$quotaMb = (int)round(RH_QUOTA_BYTES / (1024 * 1024));
$detail = $activeSlug !== '' ? rh_project($activeSlug) : null;

admin_header($detail ? ('ProDeck · ' . (string)$detail['name']) : 'ProDeck 项目空间');
?>
<style>
.pdx-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(300px,1fr));gap:14px}
.pdx-card{display:flex;flex-direction:column;gap:8px}
.pdx-split{display:grid;grid-template-columns:1fr 410px;gap:16px;align-items:start}
@media (max-width:1120px){.pdx-split{grid-template-columns:1fr}}
.pdx-frame{width:100%;height:76vh;min-height:580px;border:1px solid var(--border);border-radius:10px;background:#fff}
.pdx-chips,.pdx-tabs{display:flex;gap:8px;flex-wrap:wrap;margin-bottom:14px;align-items:center}
.pdx-chip,.pdx-tab{padding:6px 13px;border:1px solid var(--border);border-radius:999px;background:var(--surface);color:var(--fg);font-size:12.5px;cursor:pointer;text-decoration:none}
.pdx-chip.on,.pdx-tab.on{background:var(--accent);color:#fff;border-color:var(--accent)}
.pdx-sec-tag{background:#fef2f2;color:#991b1b;border:1px solid #fecaca}
.pdx-ok-tag{background:#ecfdf5;color:#065f46;border:1px solid #a7f3d0}
.pdx-chk-grid{display:grid;grid-template-columns:1fr 1fr;gap:6px;font-size:12.5px}
.pdx-chk-grid label{display:flex;gap:6px;align-items:center;cursor:pointer}
.pdx-matrix th,.pdx-matrix td{text-align:center;font-size:12.5px;padding:7px 8px}
.pdx-matrix td:first-child,.pdx-matrix th:first-child{text-align:left}
</style>

<div class="page-head" style="display:flex;justify-content:space-between;align-items:flex-end;gap:12px;flex-wrap:wrap">
  <div>
    <h1><?= $detail ? htmlspecialchars((string)$detail['name']) : 'ProDeck · 项目展示、角色权限与安全控制台' ?></h1>
    <p class="text-muted">
      <?php if ($detail): ?>
        <code>/p/<?= htmlspecialchars((string)$detail['slug']) ?></code>
        · 类型 <span class="badge"><?= htmlspecialchars((string)($detail['kind'] ?: 'static')) ?></span>
        · 门槛 <span class="badge"><?= htmlspecialchars((string)$detail['visibility']) ?></span>
      <?php else: ?>
        已用 <?= number_format($totalBytes / (1024 * 1024), 2) ?> MB / <?= number_format($quotaMb) ?> MB · 当前身份：<b><?= htmlspecialchars((string)($_SESSION['admin_user'] ?? '')) ?></b>（<?= $isSuper ? '超级管理员 · 全维度权限' : '协作编辑' ?>）
      <?php endif; ?>
    </p>
  </div>
  <div style="display:flex;gap:8px;flex-wrap:wrap">
    <a class="btn btn-sm" href="/p" target="_blank" rel="noopener">前台项目目录 /p ↗</a>
    <?php if ($detail): ?>
      <a class="btn btn-primary btn-sm" href="<?= htmlspecialchars(rtrim(SITE_URL, '/')) ?>/p/<?= htmlspecialchars((string)$detail['slug']) ?>" target="_blank" rel="noopener">打开协作空间 ↗</a>
      <a class="btn btn-sm" href="/prodeck">← 返回全部项目</a>
    <?php endif; ?>
  </div>
</div>

<?php if (!$detail && $isSuper): ?>
<div class="pdx-tabs">
  <a class="pdx-tab <?= $activeTab === 'projects' ? 'on' : '' ?>" href="/prodeck?tab=projects">📦 项目空间（<?= count($projects) ?>）</a>
  <a class="pdx-tab <?= $activeTab === 'roles' ? 'on' : '' ?>" href="/prodeck?tab=roles">🛡 角色与多维权限矩阵</a>
  <a class="pdx-tab <?= $activeTab === 'accounts' ? 'on' : '' ?>" href="/prodeck?tab=accounts">🔐 账号与设备绑定管理</a>
  <a class="pdx-tab <?= $activeTab === 'audit' ? 'on' : '' ?>" href="/prodeck?tab=audit">📋 安全审计日志</a>
</div>
<?php endif; ?>

<?php if ($msg): ?><div style="margin-bottom:14px;padding:10px 14px;border-radius:10px;background:#ecfdf5;color:#065f46;border:1px solid #a7f3d0;word-break:break-all"><?= htmlspecialchars($msg) ?></div><?php endif; ?>
<?php if ($err): ?><div style="margin-bottom:14px;padding:10px 14px;border-radius:10px;background:#fef2f2;color:#991b1b;border:1px solid #fecaca"><?= htmlspecialchars($err) ?></div><?php endif; ?>

<?php if ($detail):
    $pid = (int)$detail['id'];
    $vs = rh_versions($pid);
    $act = rh_active_version($pid);
    $kind = (string)($detail['kind'] ?: 'static');
    $slug = (string)$detail['slug'];
    $collabs = pd_collaborators($pid);
    $prot = pd_project_protection($detail);
    $shares = rh_shares_enriched($pid, $slug, 30);
    $pinnedCounts = rh_version_pinned_share_counts($pid);
    $openCmts = count(pd_comments($pid, 'open'));
    $recCount = count(pd_records($pid, '', 200));
?>
<div class="pdx-split">
  <div class="card" style="padding:10px">
    <?php if ($act || $kind === 'dynamic'): ?>
      <iframe class="pdx-frame" src="/p/<?= htmlspecialchars($slug) ?>" title="<?= htmlspecialchars((string)$detail['name']) ?>"></iframe>
      <div class="text-muted text-sm" style="margin-top:8px;display:flex;justify-content:space-between;flex-wrap:wrap;gap:8px">
        <span>待处理评论：<b><?= $openCmts ?></b> · 表单提交：<b><?= $recCount ?></b> · 协作者/观察员：<b><?= count($collabs) ?></b> · 分享链接：<b><?= count($shares) ?></b></span>
      </div>
    <?php else: ?>
      <div style="padding:56px 20px;text-align:center;color:var(--muted)">尚未发布内容，请在右侧上传 ZIP 压缩包或静态文件。</div>
    <?php endif; ?>
  </div>

  <div style="display:flex;flex-direction:column;gap:14px">
    <!-- 1. 高级分享设置 -->
    <div class="card">
      <h3 style="margin-top:0">受限分享设置（版本 / 过期 / 次数 / 设备锁）</h3>
      <form method="post" style="display:grid;gap:8px">
        <?= csrf_field() ?>
        <input type="hidden" name="act" value="share">
        <input type="hidden" name="slug" value="<?= htmlspecialchars($slug) ?>">
        <div class="field"><label>备注</label><input name="share_note" placeholder="如：发给合作方审阅"></div>
        <div style="display:grid;grid-template-columns:1fr 1fr;gap:8px">
          <div class="field"><label>版本范围</label>
            <select name="version_mode" id="admShareVm" onchange="document.getElementById('admSharePin').style.display=this.value==='pinned'?'':'none'">
              <option value="latest">始终最新版本</option>
              <option value="pinned">锁定指定版本</option>
            </select>
          </div>
          <div class="field" id="admSharePin" style="display:none"><label>锁定版本</label>
            <select name="pinned_version" id="admSharePinSel">
              <?php foreach ($vs as $v): ?>
              <option value="<?= (int)$v['version'] ?>">v<?= (int)$v['version'] ?><?= $v['status']==='active' ? ' (最新)' : '' ?></option>
              <?php endforeach; ?>
            </select>
          </div>
        </div>
        <div style="display:grid;grid-template-columns:1fr 1fr;gap:8px">
          <div class="field"><label>过期时间</label>
            <select name="exp_preset" onchange="document.getElementById('admShareExpC').style.display=this.value==='custom'?'':'none'">
              <option value="">永不过期</option>
              <option value="1">1 小时</option>
              <option value="24">24 小时</option>
              <option value="168">7 天</option>
              <option value="720">30 天</option>
              <option value="custom">自定义</option>
            </select>
          </div>
          <div class="field" id="admShareExpC" style="display:none"><label>自定义过期</label><input type="datetime-local" name="exp_custom"></div>
        </div>
        <div style="display:grid;grid-template-columns:1fr 1fr;gap:8px">
          <div class="field"><label>最大浏览次数（0=不限）</label><input type="number" min="0" name="max_views" value="0"></div>
          <div class="field"><label>最大绑定设备数（1=单设备锁）</label><input type="number" min="0" name="max_devices" value="1"></div>
        </div>
        <div style="display:grid;grid-template-columns:1fr 1fr;gap:8px">
          <div class="field"><label>访问角色</label>
            <select name="allowed_role">
              <option value="observer">观察员（高密只读）</option>
              <option value="viewer" selected>查看者（只读）</option>
              <option value="commenter">协作者（可评论）</option>
            </select>
          </div>
          <div class="field"><label>独立口令（可选）</label><input type="password" name="share_passcode" placeholder="留空不设"></div>
        </div>
        <div class="pdx-chk-grid">
          <label><input type="checkbox" name="revoke_on_device_mismatch" value="1" checked> 跨设备立即吊销</label>
          <label><input type="checkbox" name="require_login" value="1"> 要求登录账号</label>
          <label><input type="checkbox" name="share_no_export" value="1" checked> 禁导出 PDF/HTML/PNG</label>
          <label><input type="checkbox" name="share_no_print" value="1" checked> 禁打印</label>
          <label><input type="checkbox" name="share_no_copy" value="1" checked> 禁复制/抓取</label>
          <label><input type="checkbox" name="share_watermark" value="1" checked> 动态水印</label>
        </div>
        <button class="btn btn-primary btn-sm">生成受限分享链接</button>
      </form>

      <?php if ($shares): ?>
      <div style="margin-top:12px;display:flex;flex-direction:column;gap:8px;font-size:12px">
        <?php foreach (array_slice($shares, 0, 12) as $s): ?>
        <div style="padding:8px;border:1px solid var(--border);border-radius:8px;display:flex;flex-direction:column;gap:4px">
          <div style="display:flex;gap:5px;flex-wrap:wrap;align-items:center">
            <span class="badge <?= $s['status']==='active'?'pdx-ok-tag':'pdx-sec-tag' ?>"><?= htmlspecialchars($s['status']) ?></span>
            <span class="badge"><?= $s['version_mode']==='pinned' ? ('锁定 v'.$s['pinned_version']) : '始终最新' ?></span>
            <span class="badge">浏览 <?= $s['view_count'] ?>/<?= $s['max_views'] ?: '∞' ?></span>
            <span class="badge">设备 <?= count($s['bound_devices']) ?>/<?= $s['max_devices'] ?: '∞' ?></span>
            <?php if ($s['expires_at']): ?><span class="badge">止 <?= htmlspecialchars(substr($s['expires_at'], 0, 16)) ?></span><?php endif; ?>
          </div>
          <code style="word-break:break-all">/p/<?= htmlspecialchars($slug) ?>?t=<?= htmlspecialchars($s['token']) ?></code>
          <?php if ($s['note']): ?><div class="text-muted">备注：<?= htmlspecialchars($s['note']) ?></div><?php endif; ?>
          <?php if ($s['bound_devices']): ?>
          <div class="text-muted">绑定设备：<?= htmlspecialchars(implode('；', array_map(fn($d) => $d['device_name'] . ' · ' . $d['browser_name'], $s['bound_devices']))) ?></div>
          <?php endif; ?>
          <?php if ($s['revoked_reason']): ?><div style="color:#dc2626">失效原因：<?= htmlspecialchars($s['revoked_reason']) ?></div><?php endif; ?>
          <?php if ($s['status'] === 'active'): ?>
          <form method="post" style="margin-top:2px">
            <?= csrf_field() ?>
            <input type="hidden" name="act" value="share_revoke">
            <input type="hidden" name="slug" value="<?= htmlspecialchars($slug) ?>">
            <input type="hidden" name="share_id" value="<?= (int)$s['id'] ?>">
            <button class="btn btn-sm" style="color:#dc2626">吊销此链接</button>
          </form>
          <?php endif; ?>
        </div>
        <?php endforeach; ?>
      </div>
      <?php endif; ?>
    </div>

    <!-- 2. 项目级安全与防泄漏策略 -->
    <?php if ($isSuper): ?>
    <div class="card">
      <h3 style="margin-top:0">项目安全与防泄漏策略</h3>
      <form method="post" style="display:grid;gap:8px">
        <?= csrf_field() ?>
        <input type="hidden" name="act" value="protection">
        <input type="hidden" name="slug" value="<?= htmlspecialchars($slug) ?>">
        <div class="pdx-chk-grid">
          <label><input type="checkbox" name="no_export" value="1" <?= !empty($prot['no_export']) ? 'checked' : '' ?>> 禁导出 PDF/HTML/PNG</label>
          <label><input type="checkbox" name="no_print" value="1" <?= !empty($prot['no_print']) ? 'checked' : '' ?>> 禁止打印</label>
          <label><input type="checkbox" name="no_copy" value="1" <?= !empty($prot['no_copy']) ? 'checked' : '' ?>> 禁止复制与右键</label>
          <label><input type="checkbox" name="anti_scrape" value="1" <?= !empty($prot['anti_scrape']) ? 'checked' : '' ?>> 禁止爬虫与抓取</label>
          <label><input type="checkbox" name="bind_page_device" value="1" <?= !empty($prot['bind_page_device']) ? 'checked' : '' ?>> 随机参数跨设备失效</label>
          <label><input type="checkbox" name="watermark" value="1" <?= !empty($prot['watermark']) ? 'checked' : '' ?>> 强制动态水印</label>
          <label><input type="checkbox" name="restrict_observers" value="1" <?= !empty($prot['restrict_observers']) ? 'checked' : '' ?>> 仅显式授权可看</label>
        </div>
        <div style="display:grid;grid-template-columns:1fr 1fr;gap:8px">
          <div class="field"><label>版本保留上限（0=不限）</label><input type="number" min="0" max="365" name="max_keep_versions" value="<?= (int)($prot['max_keep_versions'] ?? 0) ?>"></div>
          <div class="field"><label>水印文案（留空自动）</label><input name="watermark_text" value="<?= htmlspecialchars((string)($prot['watermark_text'] ?? '')) ?>"></div>
        </div>
        <button class="btn btn-sm">保存安全策略</button>
      </form>
    </div>
    <?php endif; ?>

    <!-- 3. 协作者与观察员角色 -->
    <div class="card">
      <h3 style="margin-top:0">项目成员与角色</h3>
      <form method="post" style="display:grid;gap:8px;margin-bottom:10px">
        <?= csrf_field() ?>
        <input type="hidden" name="act" value="collab_add">
        <input type="hidden" name="slug" value="<?= htmlspecialchars($slug) ?>">
        <div class="field"><label>成员用户名 / 邮箱</label><input name="identity" placeholder="如：Mo1Z 或 user@example.com" required></div>
        <div class="field"><label>显示名称（可选）</label><input name="display_name" placeholder="观察员 Mo1Z"></div>
        <div class="field"><label>项目角色</label>
          <select name="role">
            <option value="observer">observer（观察员 · 严禁编辑/导出/打印/抓取）</option>
            <option value="viewer">viewer（只读查看者）</option>
            <option value="commenter">commenter（可评论批注 / 待办 / 填表）</option>
            <option value="editor">editor（可在线编辑 / 发版）</option>
            <option value="owner">owner（项目管理员）</option>
          </select>
        </div>
        <button class="btn btn-sm">添加 / 更新成员</button>
      </form>
      <?php if ($collabs): ?>
      <div style="display:flex;flex-direction:column;gap:6px;font-size:12.5px">
        <?php foreach ($collabs as $c): ?>
        <div style="display:flex;justify-content:space-between;align-items:center;gap:8px;padding:6px 8px;border:1px solid var(--border);border-radius:8px">
          <div><b><?= htmlspecialchars((string)($c['display_name'] ?: $c['identity'])) ?></b> <code><?= htmlspecialchars((string)$c['identity']) ?></code> <span class="badge <?= $c['role']==='observer'?'pdx-sec-tag':'' ?>"><?= htmlspecialchars((string)$c['role']) ?></span></div>
          <form method="post" style="display:inline">
            <?= csrf_field() ?>
            <input type="hidden" name="act" value="collab_rm">
            <input type="hidden" name="slug" value="<?= htmlspecialchars($slug) ?>">
            <input type="hidden" name="identity" value="<?= htmlspecialchars((string)$c['identity']) ?>">
            <button class="btn btn-sm" style="color:#dc2626">移除</button>
          </form>
        </div>
        <?php endforeach; ?>
      </div>
      <?php endif; ?>
    </div>

    <!-- 4. 访问门槛 / 发布 / 项目信息 -->
    <div class="card">
      <h3 style="margin-top:0">浏览门槛与项目信息</h3>
      <form method="post" style="display:grid;gap:8px;margin-bottom:12px">
        <?= csrf_field() ?>
        <input type="hidden" name="act" value="visibility">
        <input type="hidden" name="slug" value="<?= htmlspecialchars($slug) ?>">
        <div class="field"><label>浏览权限</label>
          <select name="visibility">
            <?php foreach (['public' => 'public（免登录公开浏览）', 'members' => 'members（需账号密码登录）', 'link' => 'link（凭分享链接）', 'password' => 'password（统一访问口令）'] as $vk => $vl): ?>
            <option value="<?= $vk ?>" <?= $detail['visibility'] === $vk ? 'selected' : '' ?>><?= $vl ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="field"><label>访问口令（仅口令模式，留空不改）</label><input name="password" type="password" placeholder="新口令"></div>
        <button class="btn btn-sm">保存门槛</button>
      </form>
      <form method="post" style="display:grid;gap:8px">
        <?= csrf_field() ?>
        <input type="hidden" name="act" value="rename">
        <input type="hidden" name="slug" value="<?= htmlspecialchars($slug) ?>">
        <div class="field"><label>名称</label><input name="name" value="<?= htmlspecialchars((string)$detail['name']) ?>" required></div>
        <div class="field"><label>标签</label><input name="tags" value="<?= htmlspecialchars((string)($detail['tags'] ?? '')) ?>"></div>
        <div class="field"><label>简介</label><input name="description" value="<?= htmlspecialchars((string)($detail['description'] ?? '')) ?>"></div>
        <button class="btn btn-sm">保存信息</button>
      </form>
      <?php if ($isSuper): ?>
      <form method="post" style="margin-top:12px;padding-top:12px;border-top:1px solid var(--border)">
        <?= csrf_field() ?>
        <input type="hidden" name="act" value="delete">
        <input type="hidden" name="slug" value="<?= htmlspecialchars($slug) ?>">
        <button type="button" class="btn btn-sm" style="color:#dc2626"
                onclick="var b=this;if(b.dataset.armed){b.form.submit();}else{b.dataset.armed='1';b.textContent='再次点击确认软删';setTimeout(function(){delete b.dataset.armed;b.textContent='软删除项目';},4000);}">软删除项目</button>
      </form>
      <?php endif; ?>
    </div>

    <?php if ($kind !== 'dynamic'): ?>
    <div class="card">
      <h3 style="margin-top:0">发布新版本</h3>
      <form method="post" enctype="multipart/form-data" style="display:grid;gap:8px">
        <?= csrf_field() ?>
        <input type="hidden" name="act" value="publish">
        <input type="hidden" name="slug" value="<?= htmlspecialchars($slug) ?>">
        <div class="field"><label>上传 ZIP 项目包（≤50 MB）</label><input type="file" name="zip" accept=".zip"></div>
        <div class="field"><label>或上传静态文件</label><input type="file" name="files[]" multiple></div>
        <div class="field"><label>或服务器目录路径</label><input name="src" placeholder="/www/ops/openflow/project"></div>
        <div class="field"><label>版本说明</label><input name="note" placeholder="更新说明"></div>
        <button class="btn btn-primary btn-sm">发布新版本</button>
      </form>
    </div>
    <?php endif; ?>
  </div>
</div>

<?php if ($vs): ?>
<div class="card" style="margin-top:16px">
  <h3 style="margin-top:0">版本历史（共 <?= count($vs) ?> 个版本）</h3>
  <table>
    <thead><tr><th>版本</th><th>入口</th><th>说明</th><th>文件</th><th>大小</th><th>分享锁定</th><th>操作人</th><th>状态</th><th>时间</th><th>操作</th></tr></thead>
    <tbody>
      <?php foreach ($vs as $v): $vn = (int)$v['version']; ?>
      <tr>
        <td><b>v<?= $vn ?></b></td>
        <td class="text-sm"><code><?= htmlspecialchars((string)$v['entry']) ?></code></td>
        <td class="text-sm"><?= htmlspecialchars((string)$v['note']) ?></td>
        <td class="text-sm"><?= (int)$v['file_count'] ?></td>
        <td class="text-sm"><?= number_format(((int)$v['bytes']) / 1024, 1) ?> KB</td>
        <td class="text-sm"><?= !empty($pinnedCounts[$vn]) ? ('<span class="badge pdx-ok-tag">' . $pinnedCounts[$vn] . ' 条锁定</span>') : '<span class="text-muted">—</span>' ?></td>
        <td class="text-sm"><?= htmlspecialchars((string)$v['created_by']) ?></td>
        <td><span class="badge <?= $v['status']==='active'?'pdx-ok-tag':'' ?>"><?= htmlspecialchars((string)$v['status']) ?></span></td>
        <td class="text-sm text-muted"><?= htmlspecialchars((string)$v['created_at']) ?></td>
        <td style="white-space:nowrap">
          <a class="btn btn-sm" href="/p/<?= htmlspecialchars($slug) ?>/v<?= $vn ?>" target="_blank">预览</a>
          <button type="button" class="btn btn-sm" onclick="var vm=document.getElementById('admShareVm'),ps=document.getElementById('admSharePinSel'),pw=document.getElementById('admSharePin');if(vm){vm.value='pinned';pw.style.display='';ps.value='<?= $vn ?>';vm.scrollIntoView({behavior:'smooth'});}">锁定分享</button>
          <?php if ($v['status'] !== 'active'): ?>
          <form method="post" style="display:inline">
            <?= csrf_field() ?>
            <input type="hidden" name="act" value="activate">
            <input type="hidden" name="slug" value="<?= htmlspecialchars($slug) ?>">
            <input type="hidden" name="version" value="<?= $vn ?>">
            <button class="btn btn-sm">回滚到此版</button>
          </form>
          <?php endif; ?>
        </td>
      </tr>
      <?php endforeach; ?>
    </tbody>
  </table>
</div>
<?php endif; ?>

<?php elseif ($activeTab === 'roles' && $isSuper):
    $matrix = pd_role_matrix();
    $caps = pd_capability_labels();
    $roleOrder = ['super_admin', 'owner', 'editor', 'commenter', 'viewer', 'observer'];
?>
<div class="card" style="margin-bottom:16px">
  <h2 style="margin-top:0">ProDeck 多维度角色权限矩阵</h2>
  <p class="text-muted text-sm">超级管理员（<b>Seven</b> / <code>admin</code>）恒定拥有全部维度的最高权限且不可降级；观察员（<code>prodeck_observer</code>，如 Mo1Z~Mo4Y）严格只读、禁止编辑/导出/打印/抓取，并强制首次登录绑定设备与浏览器。</p>
  <div style="overflow-x:auto">
    <table class="pdx-matrix" style="width:100%">
      <thead>
        <tr>
          <th>权限维度</th>
          <?php foreach ($roleOrder as $rk): ?>
          <th><?= htmlspecialchars($matrix[$rk]['label']) ?><br><code style="font-weight:400"><?= htmlspecialchars($rk) ?></code></th>
          <?php endforeach; ?>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($caps as $ck => $ci): ?>
        <tr>
          <td><span class="badge"><?= htmlspecialchars($ci['group']) ?></span> <?= htmlspecialchars($ci['label']) ?></td>
          <?php foreach ($roleOrder as $rk): $yes = !empty($matrix[$rk]['caps'][$ck]); ?>
          <td><?= $yes ? '<span style="color:#16a34a;font-weight:700">✓</span>' : '<span style="color:#cbd5e1">—</span>' ?></td>
          <?php endforeach; ?>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>

<?php elseif ($activeTab === 'accounts' && $isSuper):
    $users = get_users();
    $bindings = [];
    foreach (pd_device_bindings_all() as $b) $bindings[(string)$b['username']] = $b;
    $projByUser = [];
    foreach ($projects as $p) {
        foreach (pd_collaborators((int)$p['id']) as $c) {
            $projByUser[(string)$c['identity']][] = (string)$p['slug'] . '(' . (string)$c['role'] . ')';
        }
    }
?>
<div class="card" style="margin-bottom:16px">
  <h2 style="margin-top:0">新建观察员账号（自动 18 位强随机密码 + 设备首次登录绑定）</h2>
  <form method="post" style="display:grid;gap:10px">
    <?= csrf_field() ?>
    <input type="hidden" name="act" value="observer_create">
    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(180px,1fr));gap:10px">
      <div class="field"><label>用户名</label><input name="username" placeholder="如：Mo5K" required></div>
      <div class="field"><label>显示名称</label><input name="display_name" placeholder="观察员 · Mo5K"></div>
      <div class="field"><label>密码（留空自动生成 18 位随机）</label><input name="password" placeholder="留空自动生成 18 位随机密码"></div>
    </div>
    <div class="field">
      <label>授权可观察的项目</label>
      <div style="display:flex;gap:10px;flex-wrap:wrap">
        <?php foreach ($projects as $p): ?>
        <label style="font-size:12.5px;display:inline-flex;gap:4px;align-items:center"><input type="checkbox" name="assign_slugs[]" value="<?= htmlspecialchars((string)$p['slug']) ?>"> <?= htmlspecialchars((string)$p['name']) ?> (<code><?= htmlspecialchars((string)$p['slug']) ?></code>)</label>
        <?php endforeach; ?>
      </div>
    </div>
    <div><button class="btn btn-primary btn-sm">创建观察员并生成密码</button></div>
  </form>
</div>

<div class="card">
  <h2 style="margin-top:0">账号角色与设备绑定状态</h2>
  <div style="overflow-x:auto">
    <table style="width:100%;font-size:12.5px">
      <thead><tr><th>账号</th><th>ProDeck 角色</th><th>设备绑定锁</th><th>绑定状态</th><th>已绑设备 / 浏览器</th><th>首次登录 / 最近活跃</th><th>授权项目</th><th>操作</th></tr></thead>
      <tbody>
        <?php foreach ($users as $uk => $uv):
            $role = (string)($uv['role'] ?? '');
            $isAdm = ($role === 'admin');
            $b = $bindings[$uk] ?? null;
            $locked = !$isAdm && (!empty($uv['device_lock']) || $role === 'prodeck_observer' || !empty($b['device_lock_enabled']));
            $st = $isAdm ? 'exempt' : (string)($b['status'] ?? ($locked ? 'pending' : 'unlocked'));
            $stBadge = match ($st) {
                'exempt' => '<span class="badge pdx-ok-tag">超管豁免</span>',
                'active' => '<span class="badge pdx-ok-tag">已绑定正常</span>',
                'revoked' => '<span class="badge pdx-sec-tag">已销毁（换设备）</span>',
                'pending' => '<span class="badge">待首次登录</span>',
                default => '<span class="badge">未启用</span>',
            };
        ?>
        <tr>
          <td><b><?= htmlspecialchars($uk) ?></b><br><span class="text-muted"><?= htmlspecialchars((string)($uv['name'] ?? '')) ?></span></td>
          <td><span class="badge <?= $isAdm ? 'pdx-ok-tag' : ($role==='prodeck_observer' ? 'pdx-sec-tag' : '') ?>"><?= htmlspecialchars(role_label($role)) ?></span></td>
          <td><?= $isAdm ? '豁免' : ($locked ? '🔒 已开启' : '未开启') ?></td>
          <td>
            <?= $stBadge ?>
            <?php if ($st === 'revoked' && !empty($b['revoked_reason'])): ?>
            <div style="color:#dc2626;font-size:11.5px;margin-top:3px;max-width:260px"><?= htmlspecialchars((string)$b['revoked_reason']) ?></div>
            <?php endif; ?>
          </td>
          <td>
            <?php if (!empty($b['device_name']) || !empty($b['browser_name'])): ?>
              <div><?= htmlspecialchars((string)$b['device_name']) ?></div>
              <div class="text-muted"><?= htmlspecialchars((string)$b['browser_name']) ?> · <?= htmlspecialchars((string)($b['first_ip'] ?? '')) ?></div>
            <?php else: ?>
              <span class="text-muted">尚未绑定</span>
            <?php endif; ?>
          </td>
          <td class="text-muted">
            <?= !empty($b['first_login_at']) ? htmlspecialchars((string)$b['first_login_at']) : '—' ?><br>
            <?= !empty($b['last_seen_at']) ? htmlspecialchars((string)$b['last_seen_at']) : '' ?>
          </td>
          <td><?= $isAdm ? '<span class="text-muted">全部项目（全维度）</span>' : htmlspecialchars(implode(', ', $projByUser[$uk] ?? []) ?: '—') ?></td>
          <td style="white-space:nowrap">
            <?php if (!$isAdm): ?>
            <form method="post" style="display:inline">
              <?= csrf_field() ?>
              <input type="hidden" name="act" value="device_reset">
              <input type="hidden" name="username" value="<?= htmlspecialchars($uk) ?>">
              <button class="btn btn-sm">重置设备并恢复</button>
            </form>
            <form method="post" style="display:inline">
              <?= csrf_field() ?>
              <input type="hidden" name="act" value="device_revoke">
              <input type="hidden" name="username" value="<?= htmlspecialchars($uk) ?>">
              <button class="btn btn-sm" style="color:#dc2626">销毁权限</button>
            </form>
            <form method="post" style="display:inline">
              <?= csrf_field() ?>
              <input type="hidden" name="act" value="observer_reset_pw">
              <input type="hidden" name="username" value="<?= htmlspecialchars($uk) ?>">
              <button class="btn btn-sm">重置18位密码</button>
            </form>
            <?php endif; ?>
          </td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>

<?php elseif ($activeTab === 'audit' && $isSuper):
    $events = pd_security_events(120);
?>
<div class="card">
  <h2 style="margin-top:0">安全审计日志（最近 <?= count($events) ?> 条）</h2>
  <div style="overflow-x:auto">
    <table style="width:100%;font-size:12.5px">
      <thead><tr><th>时间</th><th>级别</th><th>事件</th><th>账号</th><th>项目</th><th>设备 / 浏览器</th><th>IP</th><th>详情</th></tr></thead>
      <tbody>
        <?php foreach ($events as $ev): ?>
        <tr>
          <td class="text-muted" style="white-space:nowrap"><?= htmlspecialchars((string)$ev['created_at']) ?></td>
          <td><span class="badge <?= $ev['severity']==='critical'?'pdx-sec-tag':($ev['severity']==='warning'?'':'pdx-ok-tag') ?>"><?= htmlspecialchars((string)$ev['severity']) ?></span></td>
          <td><code><?= htmlspecialchars((string)$ev['event_type']) ?></code></td>
          <td><?= htmlspecialchars((string)$ev['username']) ?></td>
          <td><?= htmlspecialchars((string)$ev['project_slug']) ?></td>
          <td><?= htmlspecialchars((string)$ev['device_name']) ?> · <?= htmlspecialchars((string)$ev['browser_name']) ?></td>
          <td><code><?= htmlspecialchars((string)$ev['ip']) ?></code></td>
          <td><?= htmlspecialchars((string)$ev['detail']) ?></td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>

<?php else: ?>
<div class="card" style="margin-bottom:18px">
  <h2 style="margin-top:0">新建 ProDeck 项目</h2>
  <form method="post" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(170px,1fr));gap:10px;align-items:end">
    <?= csrf_field() ?>
    <input type="hidden" name="act" value="create">
    <div class="field"><label>Slug（URL 标识）</label><input name="slug" placeholder="moodio-global-2026-11" required></div>
    <div class="field"><label>项目名称</label><input name="name" placeholder="项目名称" required></div>
    <div class="field"><label>项目类型</label>
      <select name="kind" id="pdCreateKind" onchange="document.getElementById('pdTplBox').style.display=this.value==='dynamic'?'':'none'">
        <option value="dynamic">dynamic（可交互 / 多人协作动态项目）</option>
        <option value="static">static（静态 HTML / 多文件）</option>
        <option value="archive">archive（ZIP 项目压缩包）</option>
      </select>
    </div>
    <div class="field" id="pdTplBox"><label>动态项目模板</label>
      <select name="template">
        <option value="default">综合协作页（KPI + 待办 + 图表）</option>
        <option value="kanban">项目推进看板（看板 + 上线清单）</option>
        <option value="intake">需求 / 反馈收集表单</option>
      </select>
    </div>
    <div class="field"><label>浏览权限</label>
      <select name="visibility">
        <option value="public" selected>public（免登录浏览，编辑需登录）</option>
        <option value="members">members（仅登录可见）</option>
        <option value="link">link（凭分享链接）</option>
        <option value="password">password（口令）</option>
      </select>
    </div>
    <div class="field"><label>标签（可选）</label><input name="tags" placeholder="协作, 看板, 驾驶舱"></div>
    <div><button class="btn btn-primary">创建项目</button></div>
  </form>
</div>

<div class="pdx-chips">
  <button type="button" class="pdx-chip on" data-k="" onclick="pdFilterKind(this)">全部（<?= count($projects) ?>）</button>
  <button type="button" class="pdx-chip" data-k="dynamic" onclick="pdFilterKind(this)">协作动态项目</button>
  <button type="button" class="pdx-chip" data-k="static" onclick="pdFilterKind(this)">静态文件</button>
  <button type="button" class="pdx-chip" data-k="archive" onclick="pdFilterKind(this)">ZIP 项目包</button>
  <input id="pdSearch" type="search" placeholder="搜索项目名 / 标签…" oninput="pdApplyFilter()" style="margin-left:auto;min-width:200px">
</div>

<?php if (!$projects): ?>
<?= empty_state('还没有 ProDeck 项目', '创建一个协作动态项目，或上传静态 HTML / ZIP 包。', '立即创建', '#pdCreate') ?>
<?php else: ?>
<div class="pdx-grid" id="pdGrid">
  <?php foreach ($projects as $p):
      $pid = (int)$p['id'];
      $act = rh_active_version($pid);
      $slug = (string)$p['slug'];
      $k = (string)($p['kind'] ?: 'static');
      $openC = count(pd_comments($pid, 'open'));
      $prot = pd_project_protection($p);
  ?>
  <div class="card pdx-card" data-kind="<?= htmlspecialchars($k) ?>"
       data-text="<?= htmlspecialchars(strtolower((string)$p['name'] . ' ' . $slug . ' ' . ($p['tags'] ?? '') . ' ' . ($p['description'] ?? ''))) ?>">
    <div style="display:flex;gap:6px;flex-wrap:wrap">
      <span class="badge"><?= htmlspecialchars($k) ?></span>
      <span class="badge"><?= htmlspecialchars((string)$p['visibility']) ?></span>
      <?php if ($act): ?><span class="badge">v<?= (int)$act['version'] ?></span><?php endif; ?>
      <?php if (!empty($prot['no_export']) || !empty($prot['bind_page_device'])): ?><span class="badge pdx-sec-tag">🔒 高密防泄漏</span><?php endif; ?>
      <?php if ($openC > 0): ?><span class="badge" style="background:#fee2e2;color:#b91c1c"><?= $openC ?> 条评论</span><?php endif; ?>
    </div>
    <h3 style="margin:2px 0 0"><?= htmlspecialchars((string)$p['name']) ?></h3>
    <div class="text-muted text-sm">
      <code>/p/<?= htmlspecialchars($slug) ?></code>
      <?php if ($act): ?> · <?= (int)$act['file_count'] ?> 文件 · <?= number_format(((int)$act['bytes']) / 1024, 1) ?> KB<?php endif; ?>
    </div>
    <?php if (!empty($p['description'])): ?>
    <div class="text-sm text-muted"><?= htmlspecialchars((string)$p['description']) ?></div>
    <?php endif; ?>
    <div style="margin-top:auto;padding-top:8px;display:flex;gap:8px;border-top:1px solid var(--border)">
      <a class="btn btn-sm btn-primary" href="/prodeck?slug=<?= rawurlencode($slug) ?>">管理 / 分享 / 版本</a>
      <a class="btn btn-sm" href="<?= htmlspecialchars(rtrim(SITE_URL, '/')) ?>/p/<?= htmlspecialchars($slug) ?>" target="_blank" rel="noopener">打开协作空间 ↗</a>
    </div>
  </div>
  <?php endforeach; ?>
</div>
<?php endif; ?>

<script>
var _pdKind = '';
function pdFilterKind(btn){
  document.querySelectorAll('.pdx-chip').forEach(function(b){ b.classList.remove('on'); });
  btn.classList.add('on');
  _pdKind = btn.getAttribute('data-k') || '';
  pdApplyFilter();
}
function pdApplyFilter(){
  var q = (document.getElementById('pdSearch').value || '').trim().toLowerCase();
  document.querySelectorAll('#pdGrid .pdx-card').forEach(function(c){
    var okK = !_pdKind || c.getAttribute('data-kind') === _pdKind;
    var okQ = !q || (c.getAttribute('data-text') || '').indexOf(q) !== -1;
    c.style.display = (okK && okQ) ? '' : 'none';
  });
}
</script>
<?php endif; ?>

<?php admin_footer(); ?>
