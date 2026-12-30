<?php
declare(strict_types=1);
/**
 * Flow 家族与定制版控制中心（V4）
 *
 * 契约先行 · 双态同契约（Embedded Lite ↔ Standalone Pro）· Release Train 兼容矩阵
 *  - Flow 包：安装 / 升级 / 原生与 Pro 驱动热切换 / 契约试跑 / 全量体检
 *  - 定制版：editions/<name>/ 零侵入骨架创建 / 激活 / 校验 / 构建（dist/editions）
 *  - 本地开发：bin/of dev 计划生成器与沙箱预置（演示数据 / 可选 Docker Profile / 热重载）
 *  - 契约：7 大 Flow 能力 / 事件注册表 / 兼容矩阵 / 前端版本同步
 */
require_once __DIR__ . '/config.php';
require_login();
require_any_perm(['plugins', 'ecoflow', 'settings'], 'plugins');

require_once __DIR__ . '/../lib/PluginSystem.php';
require_once __DIR__ . '/../lib/FamilyBridge.php';
require_once __DIR__ . '/../lib/CapabilityProvider.php';
require_once __DIR__ . '/../lib/FlowPackRuntime.php';
require_once __DIR__ . '/../lib/EditionOverlay.php';
require_once __DIR__ . '/../lib/DevEnvironment.php';

$tab = (string)($_GET['tab'] ?? 'packs');
if (!in_array($tab, ['packs', 'editions', 'dev', 'contracts'], true)) $tab = 'packs';

// ── POST 交互动作（全部 CSRF + PRG）──
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $act = (string)($_POST['act'] ?? '');
    $redirectTab = in_array((string)($_POST['tab'] ?? ''), ['packs', 'editions', 'dev', 'contracts'], true)
        ? (string)$_POST['tab'] : $tab;
    try {
        if ($act === 'pack_install') {
            $id = trim((string)($_POST['pack'] ?? ''));
            $r = flow_pack_install($id);
            flash(!empty($r['ok']) ? 'success' : 'error', (string)($r['message'] ?? $r['error'] ?? '操作失败'));
            $redirectTab = 'packs';
        } elseif ($act === 'pack_upgrade') {
            $id = trim((string)($_POST['pack'] ?? ''));
            $r = flow_pack_upgrade($id);
            flash(!empty($r['ok']) ? 'success' : 'error', (string)($r['message'] ?? $r['error'] ?? '升级失败'));
            $redirectTab = 'packs';
        } elseif ($act === 'pack_driver') {
            $id = trim((string)($_POST['pack'] ?? ''));
            $c = flow_pack_contract($id);
            if ($c === null) throw new RuntimeException('未找到 Flow 契约：' . $id);
            $mode = (string)($_POST['mode'] ?? 'native') === 'remote' ? 'remote' : 'native';
            $pluginId = trim((string)($c['plugin_id'] ?? ''));
            $runtime = (string)($c['drivers']['remote']['runtime'] ?? 'service');
            if ($pluginId === '') {
                flash('warning', '该 Flow 没有可插拔 Pro 插件（保持 Embedded Lite 原生驱动）');
            } else {
                $upstream = rtrim(trim((string)($_POST['upstream'] ?? '')), '/');
                if ($upstream !== '' && !preg_match('#^https?://#i', $upstream)) {
                    throw new RuntimeException('服务端点必须以 http:// 或 https:// 开头');
                }
                if ($upstream !== '') {
                    $cfg = FamilyBridge::config($pluginId);
                    $cfg['upstream'] = $upstream;
                    FamilyBridge::saveConfig($pluginId, $cfg);
                }
                if ($mode === 'remote') {
                    $effective = $upstream !== '' ? $upstream : (string)($c['drivers']['remote']['default_upstream'] ?? '');
                    $status = flow_pack_driver_status($id);
                    if ($runtime === 'service' && $effective === '') {
                        throw new RuntimeException('Pro 服务模式必须填写服务端点（upstream）');
                    }
                    PluginSystem::toggle_plugin($pluginId, true);
                    flash('success', "已为 {$id} 启用 Standalone Pro 驱动（{$pluginId}）" . ($effective !== '' ? " · 端点 {$effective}" : ' · 进程内插件'));
                } else {
                    PluginSystem::toggle_plugin($pluginId, false);
                    flash('success', "已切换 {$id} 为 Embedded Lite 原生驱动（{$pluginId} 已关闭）");
                }
            }
            $redirectTab = 'packs';
        } elseif ($act === 'pack_probe') {
            $id = trim((string)($_POST['pack'] ?? ''));
            $r = flow_pack_dispatch($id, 'overview');
            if (!empty($r['ok'])) {
                $data = json_encode($r['data'] ?? null, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                if (!is_string($data)) $data = '';
                if (strlen($data) > 240) $data = substr($data, 0, 240) . '…';
                flash('success', "契约试跑 {$id} · {$r['driver']}/{$r['provider']}" . (!empty($r['degraded']) ? '（已自动降级）' : '') . ' → ' . $data);
            } else {
                flash('error', "契约试跑 {$id} 失败：" . (string)($r['error'] ?? '未知错误'));
            }
            $redirectTab = 'packs';
        } elseif ($act === 'pack_doctor') {
            $r = flow_pack_doctor();
            $_SESSION['_ff_doctor'] = $r;
            $msg = !empty($r['ok'])
                ? 'Flow 家族体检通过：' . count($r['checks']) . ' 项检查' . ($r['warnings'] !== [] ? '，' . count($r['warnings']) . ' 条提示' : '')
                : 'Flow 家族体检失败：' . implode('；', array_slice($r['errors'], 0, 2));
            flash(!empty($r['ok']) ? 'success' : 'error', $msg);
            $redirectTab = 'packs';
        } elseif ($act === 'edition_create') {
            $id = strtolower(trim((string)($_POST['id'] ?? '')));
            $opts = [];
            foreach (['name', 'version', 'description', 'site_name', 'company_name', 'site_slogan', 'site_url', 'email', 'phone', 'beian'] as $k) {
                $v = trim((string)($_POST[$k] ?? ''));
                if ($v !== '') $opts[$k] = $v;
            }
            $r = edition_scaffold($id, $opts);
            flash(!empty($r['ok']) ? 'success' : 'error', !empty($r['ok']) ? ('已创建定制版骨架：' . $r['id'] . ' → ' . $r['dir']) : (string)($r['error'] ?? '创建失败'));
            $redirectTab = 'editions';
        } elseif ($act === 'edition_activate') {
            $r = edition_activate((string)($_POST['edition'] ?? ''));
            flash(!empty($r['ok']) ? 'success' : 'error', (string)($r['message'] ?? $r['error'] ?? '激活失败'));
            $redirectTab = 'editions';
        } elseif ($act === 'edition_deactivate') {
            $r = edition_deactivate();
            flash(!empty($r['ok']) ? 'success' : 'error', (string)($r['message'] ?? $r['error'] ?? '停用失败'));
            $redirectTab = 'editions';
        } elseif ($act === 'edition_validate') {
            $id = (string)($_POST['edition'] ?? '');
            $r = edition_validate($id);
            $warn = $r['warnings'] !== [] ? ' · 提示：' . implode('；', $r['warnings']) : '';
            flash(!empty($r['ok']) ? 'success' : 'error', !empty($r['ok']) ? "定制版 {$id} 校验通过{$warn}" : ("定制版 {$id} 校验失败：" . implode('；', $r['errors'])));
            $redirectTab = 'editions';
        } elseif ($act === 'edition_build') {
            $id = (string)($_POST['edition'] ?? '');
            $r = edition_build($id);
            if (!empty($r['ok'])) {
                $_SESSION['_ff_build'] = ['id' => $id, 'out' => (string)$r['out'], 'files' => (int)$r['files'], 'manifest' => (string)$r['manifest']];
                flash('success', '已构建 ' . $r['id'] . ' v' . $r['version'] . ' → ' . $r['out'] . '（' . $r['files'] . ' 个文件）');
            } else {
                flash('error', (string)($r['error'] ?? '构建失败'));
            }
            $redirectTab = 'editions';
        } elseif ($act === 'validate_contracts') {
            $r = flow_pack_validate_all();
            $_SESSION['_ff_validate'] = $r;
            flash(!empty($r['ok']) ? 'success' : 'error', !empty($r['ok']) ? ('契约校验通过：' . $r['checked'] . ' 项 / ' . $r['events'] . ' 个事件') : ('契约校验失败：' . implode('；', array_slice($r['errors'], 0, 3))));
            $redirectTab = 'contracts';
        } elseif ($act === 'dev_seed') {
            $opts = [
                'host' => (string)($_POST['host'] ?? '127.0.0.1'),
                'port' => (string)($_POST['port'] ?? '8080'),
                'sandbox' => (string)($_POST['sandbox'] ?? '.of-dev'),
                'profile' => (string)($_POST['profile'] ?? ''),
                'with_docker' => (string)($_POST['docker'] ?? '0') === '1',
                'watch' => (string)($_POST['watch'] ?? '1') === '1',
            ];
            $plan = of_dev_plan($opts);
            if (empty($plan['ok'])) {
                flash('error', 'dev 计划校验失败：' . implode('；', $plan['errors']));
            } else {
                $prep = of_dev_prepare($plan);
                if (empty($prep['ok'])) {
                    flash('error', (string)($prep['error'] ?? '沙箱创建失败'));
                } else {
                    $seed = of_dev_seed($plan, false);
                    $_SESSION['_ff_dev_result'] = ['plan' => $plan, 'seed' => $seed];
                    flash(!empty($seed['ok']) ? 'success' : 'error', !empty($seed['ok'])
                        ? ('沙箱已就绪并预置演示数据：' . $plan['sandbox'])
                        : ('沙箱已创建，但演示数据失败：' . (string)($seed['error'] ?? '')));
                }
            }
            $redirectTab = 'dev';
        } else {
            flash('warning', '未知操作：' . $act);
        }
    } catch (\Throwable $e) {
        flash('error', $e->getMessage());
    }
    header('Location: /flow-family?tab=' . rawurlencode($redirectTab));
    exit;
}

// 让 CapabilityProvider 在本请求中也能看到 7 大 Flow 的原生提供者
flow_pack_register_native_providers();

$matrix = flow_pack_matrix();
$packs = $matrix['packs'];
$summary = $matrix['summary'];
$frontendSync = $matrix['frontend'];
$eventsRegistry = $matrix['events']['items'];
$releaseTrain = $matrix['compatibility'];
$editions = edition_list();
$activeEdition = edition_active_id();
$validateAll = flow_pack_validate_all();
$doctorResult = $_SESSION['_ff_doctor'] ?? null;
unset($_SESSION['_ff_doctor']);
$validateResult = $_SESSION['_ff_validate'] ?? null;
unset($_SESSION['_ff_validate']);
$lastBuild = $_SESSION['_ff_build'] ?? null;
unset($_SESSION['_ff_build']);
$devResult = $_SESSION['_ff_dev_result'] ?? null;
unset($_SESSION['_ff_dev_result']);

$areaLabels = [
    'touch'       => '触达 Touch',
    'insight'     => '洞察 Insight',
    'personalize' => '个性化 Personalize',
    'sales'       => '销售 Sales',
    'studio'      => 'Studio',
    'system'      => '系统',
];
$installBadges = [
    'not_installed'     => ['badge-gray', '未安装'],
    'installed'         => ['badge-green', '已安装'],
    'upgrade_available' => ['badge-yellow', '可升级'],
    'installed_ahead'   => ['badge-blue', '领先 Release Train'],
];

// 本地 dev 计划（GET 表单驱动）
$devForm = [
    'host'    => trim((string)($_GET['host'] ?? '127.0.0.1')),
    'port'    => trim((string)($_GET['port'] ?? '8080')),
    'sandbox' => trim((string)($_GET['sandbox'] ?? '.of-dev')),
    'profile' => trim((string)($_GET['profile'] ?? '')),
];
$devOpts = $devForm;
$devOpts['with_docker'] = isset($_GET['docker']) && (string)$_GET['docker'] === '1';
if (isset($_GET['watch'])) $devOpts['watch'] = (string)$_GET['watch'] === '1';
$devPlan = of_dev_plan($devOpts);

admin_header('Flow 家族与定制版');
?>
<style>
.ff-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(330px,1fr));gap:14px}
.ff-card{border:1px solid var(--border);border-radius:12px;background:var(--surface);padding:16px;display:flex;flex-direction:column;gap:10px}
.ff-card-head{display:flex;justify-content:space-between;gap:8px;align-items:flex-start}
.ff-card-title{font-size:15px;font-weight:700;line-height:1.4}
.ff-sub{font-size:12px;color:var(--muted);line-height:1.7}
.ff-layer{background:var(--surface-2);border:1px solid var(--border);border-radius:9px;padding:10px 12px;font-size:12px;line-height:1.7}
.ff-layer strong{font-size:12.5px}
.ff-row{display:flex;gap:6px;align-items:center;flex-wrap:wrap}
.ff-chips{display:flex;flex-wrap:wrap;gap:5px}
.ff-chip{display:inline-block;padding:2px 8px;border-radius:999px;background:var(--surface-2);border:1px solid var(--border);font-size:11.5px;color:var(--muted)}
.ff-chip-ev{font-family:ui-monospace,SFMono-Regular,Menlo,monospace;font-size:11px;color:var(--fg)}
.ff-form-inline{display:flex;gap:6px;align-items:center;flex-wrap:wrap}
.ff-form-inline input[type=text],.ff-form-inline select{min-width:0;flex:1;padding:6px 8px;font-size:12px}
.ff-code{display:flex;gap:8px;align-items:flex-start;flex-wrap:wrap;background:var(--surface-2);border:1px solid var(--border);border-radius:9px;padding:10px 12px;margin-top:8px}
.ff-code code{flex:1;min-width:220px;font-size:12px;word-break:break-all;white-space:pre-wrap;line-height:1.65}
.ff-details{margin-top:4px}
.ff-details summary{cursor:pointer;font-size:12px;color:var(--muted)}
.ff-check-list{display:grid;grid-template-columns:repeat(auto-fill,minmax(280px,1fr));gap:8px}
.ff-check{display:flex;gap:8px;align-items:flex-start;padding:9px 11px;border:1px solid var(--border);border-radius:9px;background:var(--surface-2);font-size:12.5px;line-height:1.55}
.ff-check-ok{color:var(--ok, #16a34a);font-weight:700}
.ff-check-bad{color:var(--danger, #dc2626);font-weight:700}
.ff-alert{padding:10px 12px;border-radius:9px;border:1px solid var(--border);background:var(--surface-2);font-size:12.5px;line-height:1.65;margin-bottom:10px}
.ff-pre{background:var(--surface-2);border:1px solid var(--border);border-radius:9px;padding:10px 12px;font-size:12px;overflow:auto;max-height:260px;white-space:pre-wrap;word-break:break-word;margin-top:8px}
.ff-brand-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(200px,1fr));gap:8px}
.ff-table-wrap{overflow-x:auto}
</style>
<div class="admin-layout">
  <?php admin_sidebar('flow-family'); ?>
  <div class="main">
    <div style="display:flex;justify-content:space-between;align-items:flex-end;gap:12px;flex-wrap:wrap">
      <div>
        <h1>Flow 家族与定制版 <span class="badge badge-gray">V4</span></h1>
        <p class="sub">契约先行 · 双态同契约（Embedded Lite ↔ Standalone Pro）· Release Train 兼容矩阵 · 零侵入定制版 · 本地全栈 dev</p>
      </div>
      <div style="display:flex;gap:8px;flex-wrap:wrap">
        <a href="/manage-plugins" class="btn btn-ghost btn-sm">插件中心</a>
        <a href="/settings" class="btn btn-ghost btn-sm">系统设置</a>
      </div>
    </div>

    <div class="stats" style="grid-template-columns:repeat(5,1fr)">
      <div class="stat-card"><div class="num"><?=count($packs)?></div><div class="label">Flow 契约包</div></div>
      <div class="stat-card"><div class="num"><?=(int)$summary['valid']?>/<?=(int)$summary['total']?></div><div class="label">契约校验通过</div></div>
      <div class="stat-card"><div class="num"><?=(int)$summary['remote_active']?></div><div class="label">Standalone Pro 接管</div></div>
      <div class="stat-card"><div class="num"><?=(int)$summary['installed']?></div><div class="label">已安装 Flow 包</div></div>
      <div class="stat-card"><div class="num"><?=$activeEdition !== '' ? h($activeEdition) : '—'?></div><div class="label">激活定制版</div></div>
    </div>

    <div class="of-flow-tabs" style="margin:14px 0">
      <a class="of-flow-tab<?=$tab === 'packs' ? ' on' : ''?>" href="/flow-family?tab=packs">🧩 7 大 Flow 包</a>
      <a class="of-flow-tab<?=$tab === 'editions' ? ' on' : ''?>" href="/flow-family?tab=editions">🎨 定制版 Overlay</a>
      <a class="of-flow-tab<?=$tab === 'dev' ? ' on' : ''?>" href="/flow-family?tab=dev">🛠 本地全栈 dev</a>
      <a class="of-flow-tab<?=$tab === 'contracts' ? ' on' : ''?>" href="/flow-family?tab=contracts">📜 契约 / 事件 / 前端同步</a>
    </div>

    <?php if (is_array($doctorResult)): ?>
    <div class="card">
      <div class="ff-row" style="justify-content:space-between;margin-bottom:10px">
        <h2 style="margin:0">🩺 最近一次 Flow 家族体检 <span class="badge <?=!empty($doctorResult['ok']) ? 'badge-green' : 'badge-red'?>"><?=!empty($doctorResult['ok']) ? '通过' : '失败'?></span></h2>
        <span class="ff-sub"><?=h((string)($doctorResult['checked_at'] ?? ''))?></span>
      </div>
      <div class="ff-check-list">
        <?php foreach (($doctorResult['checks'] ?? []) as $c): ?>
        <div class="ff-check">
          <span class="<?=!empty($c['ok']) ? 'ff-check-ok' : 'ff-check-bad'?>"><?=!empty($c['ok']) ? '✓' : '✗'?></span>
          <div><strong><?=h((string)($c['label'] ?? ''))?></strong><?php if ((string)($c['detail'] ?? '') !== ''): ?><div class="ff-sub"><?=h((string)$c['detail'])?></div><?php endif; ?></div>
        </div>
        <?php endforeach; ?>
      </div>
      <?php if (!empty($doctorResult['warnings'])): ?>
      <div class="ff-alert" style="margin-top:10px">💡 提示：<?=h(implode('；', (array)$doctorResult['warnings']))?></div>
      <?php endif; ?>
      <?php if (!empty($doctorResult['errors'])): ?>
      <div class="ff-alert" style="margin-top:10px;color:var(--danger,#dc2626)">✗ 错误：<?=h(implode('；', (array)$doctorResult['errors']))?></div>
      <?php endif; ?>
    </div>
    <?php endif; ?>

    <?php if ($tab === 'packs'): ?>
      <div class="card">
        <div class="ff-row" style="justify-content:space-between">
          <div>
            <h2 style="margin:0">🧩 7 大 Flow 产品包 <span class="badge badge-gray">Release Train <?=h((string)($releaseTrain['release_train'] ?? ''))?></span></h2>
            <p class="hint" style="margin-top:4px">每个 Flow 由同一份契约驱动：UI Shell 工作台 + Embedded Lite 原生驱动（零依赖）+ Standalone Pro 服务驱动（启用插件后热接管，失败自动降级）。</p>
          </div>
          <form method="post" style="display:inline">
            <?=csrf_field()?>
            <input type="hidden" name="tab" value="packs">
            <button type="submit" name="act" value="pack_doctor" class="btn btn-primary btn-sm">🩺 一键全量体检</button>
          </form>
        </div>
      </div>

      <div class="ff-grid">
        <?php foreach ($packs as $p):
          $d = $p['driver'];
          $pluginId = (string)($p['plugin_id'] ?? '');
          $remote = is_array($p['drivers']['remote'] ?? null) ? $p['drivers']['remote'] : [];
          $native = is_array($p['drivers']['native'] ?? null) ? $p['drivers']['native'] : [];
          $statusMeta = $installBadges[(string)$p['install_status']] ?? ['badge-gray', '未安装'];
          $areaLabel = $areaLabels[(string)($p['area'] ?? '')] ?? (string)($p['area'] ?? '');
          $installCfg = $pluginId !== '' ? FamilyBridge::config($pluginId) : [];
          $upstreamVal = (string)($installCfg['upstream'] ?? '');
          $remoteDefault = (string)($remote['default_upstream'] ?? '');
          $activeDriver = (string)($d['active'] ?? 'native');
          $hasPlugin = $pluginId !== '' && is_dir(__DIR__ . '/../plugins/' . $pluginId);
        ?>
        <div class="ff-card">
          <div class="ff-card-head">
            <div>
              <div class="ff-card-title"><?=h((string)$p['latin'])?> · <?=h((string)$p['name'])?></div>
              <div class="ff-sub"><?=h((string)$p['description'])?></div>
            </div>
            <div style="text-align:right;white-space:nowrap">
              <span class="badge badge-blue">v<?=h((string)$p['version'])?></span>
              <span class="badge <?=$statusMeta[0]?>"><?=$statusMeta[1]?><?=($p['installed_version'] !== '' ? ' ' . h((string)$p['installed_version']) : '')?></span>
              <span class="badge <?=!empty($p['valid']) ? 'badge-green' : 'badge-red'?>"><?=!empty($p['valid']) ? '契约 OK' : '契约异常'?></span>
            </div>
          </div>

          <div class="ff-row">
            <span class="ff-chip"><?=h($areaLabel)?></span>
            <?php if ((string)($p['capability_slot'] ?? '') !== ''): ?>
            <span class="ff-chip">能力槽 <code><?=h((string)$p['capability_slot'])?></code></span>
            <?php endif; ?>
            <?php if (admin_path_can_open((string)$p['entry'])): ?><a class="btn btn-ghost btn-sm" href="<?=h((string)$p['entry'])?>">打开工作台 →</a><?php endif; ?>
          </div>

          <div class="ff-layer">
            <strong>① UI Shell</strong>
            <div class="ff-sub"><code><?=h((string)($p['ui']['shell'] ?? ''))?></code> → <code><?=h((string)($p['ui']['renderer'] ?? ''))?></code> · 宿主 <code><?=h((string)($p['ui']['host'] ?? ''))?></code></div>
          </div>

          <div class="ff-layer">
            <div class="ff-row" style="justify-content:space-between">
              <strong>② Embedded Lite · Native Driver</strong>
              <span class="badge <?=!empty($d['native_available']) ? 'badge-green' : 'badge-red'?>">探针 <?=(int)($d['native_probe_passed'] ?? 0)?>/<?=(int)($d['native_probe_total'] ?? 0)?></span>
            </div>
            <div class="ff-sub" style="margin-top:4px"><code><?=h((string)($native['file'] ?? ''))?></code> · priority <?=(int)($native['priority'] ?? 10)?></div>
            <details class="ff-details">
              <summary>查看探针符号</summary>
              <div class="ff-chips" style="margin-top:6px">
                <?php foreach (($d['native_probes'] ?? []) as $pr): ?>
                <span class="ff-chip ff-chip-ev" title="<?=h((string)$pr['file'])?>"><?=!empty($pr['ok']) ? '✓' : '✗'?> <?=h((string)$pr['symbol'])?></span>
                <?php endforeach; ?>
              </div>
            </details>
          </div>

          <div class="ff-layer">
            <div class="ff-row" style="justify-content:space-between">
              <strong>③ Standalone Pro · Remote Service Driver</strong>
              <span class="badge <?=$activeDriver === 'remote' ? 'badge-green' : 'badge-gray'?>"><?=$activeDriver === 'remote' ? '已接管' : (!empty($remote['optional']) ? '原生 / 可选' : '原生降级')?></span>
            </div>
            <?php if ($pluginId !== ''): ?>
            <div class="ff-sub" style="margin-top:4px">
              插件 <code><?=h($pluginId)?></code> · <?=h((string)($remote['runtime'] ?? 'service'))?>
              <?php if ((string)($remote['compose_profile'] ?? '') !== ''): ?> · compose profile <code><?=h((string)$remote['compose_profile'])?></code><?php endif; ?>
              · 当前端点 <code><?=h($d['remote_upstream'] !== '' ? (string)$d['remote_upstream'] : '未配置')?></code>
              · 状态：<strong><?=h((string)$d['mode_label'])?></strong>
            </div>
            <form method="post" class="ff-form-inline" style="margin-top:8px">
              <?=csrf_field()?>
              <input type="hidden" name="tab" value="packs">
              <input type="hidden" name="act" value="pack_driver">
              <input type="hidden" name="pack" value="<?=h((string)$p['id'])?>">
              <select name="mode" aria-label="驱动模式">
                <option value="native" <?=$activeDriver === 'native' ? 'selected' : ''?>>Lite 原生</option>
                <option value="remote" <?=$activeDriver === 'remote' ? 'selected' : ''?>>Pro 接管</option>
              </select>
              <input type="text" name="upstream" value="<?=h($upstreamVal)?>" placeholder="<?=h($remoteDefault !== '' ? $remoteDefault : 'https://flow.example.com')?>" aria-label="服务端点">
              <button type="submit" class="btn btn-ghost btn-sm">保存驱动</button>
            </form>
            <?php else: ?>
            <div class="ff-sub" style="margin-top:4px">该 Flow 为纯原生内嵌工作台，远程 Pro 通道已预留（<code><?=h((string)($remote['mode'] ?? 'external'))?></code>），当前固定走 Lite 原生驱动。</div>
            <?php endif; ?>
          </div>

          <details class="ff-details">
            <summary>能力与事件（<?=count((array)$p['capabilities'])?> 能力 · <?=count((array)($p['events']['publishes'] ?? []))?> 发布 / <?=count((array)($p['events']['subscribes'] ?? []))?> 订阅）</summary>
            <div class="ff-chips" style="margin-top:6px">
              <?php foreach ((array)$p['capabilities'] as $cap): ?><span class="ff-chip"><?=h((string)$cap)?></span><?php endforeach; ?>
            </div>
            <div class="ff-chips" style="margin-top:6px">
              <?php foreach ((array)($p['events']['publishes'] ?? []) as $ev): ?><span class="ff-chip ff-chip-ev">↑ <?=h((string)$ev)?></span><?php endforeach; ?>
              <?php foreach ((array)($p['events']['subscribes'] ?? []) as $ev): ?><span class="ff-chip ff-chip-ev">↓ <?=h((string)$ev)?></span><?php endforeach; ?>
            </div>
          </details>

          <?php if (!empty($p['validation_errors'])): ?>
          <div class="ff-alert" style="color:var(--danger,#dc2626);margin-bottom:0">✗ <?=h(implode('；', (array)$p['validation_errors']))?></div>
          <?php endif; ?>

          <div class="ff-row" style="margin-top:auto;padding-top:4px">
            <form method="post" style="display:inline">
              <?=csrf_field()?>
              <input type="hidden" name="tab" value="packs">
              <input type="hidden" name="pack" value="<?=h((string)$p['id'])?>">
              <?php if ((string)$p['install_status'] === 'not_installed'): ?>
              <button type="submit" name="act" value="pack_install" class="btn btn-primary btn-sm">安装 Flow 包</button>
              <?php elseif ((string)$p['install_status'] === 'upgrade_available'): ?>
              <button type="submit" name="act" value="pack_upgrade" class="btn btn-primary btn-sm">升级至 v<?=h((string)$p['version'])?></button>
              <?php else: ?>
              <button type="submit" name="act" value="pack_install" class="btn btn-ghost btn-sm">重新登记</button>
              <?php endif; ?>
            </form>
            <form method="post" style="display:inline">
              <?=csrf_field()?>
              <input type="hidden" name="tab" value="packs">
              <input type="hidden" name="pack" value="<?=h((string)$p['id'])?>">
              <button type="submit" name="act" value="pack_probe" class="btn btn-ghost btn-sm">试跑契约</button>
            </form>
            <?php if ($hasPlugin): ?>
            <a href="/plugin-admin/<?=urlencode($pluginId)?>" class="btn btn-ghost btn-sm">插件配置</a>
            <?php endif; ?>
          </div>
        </div>
        <?php endforeach; ?>
      </div>

    <?php elseif ($tab === 'editions'): ?>
      <div class="card">
        <h2>🎨 零侵入定制版（editions/&lt;name&gt;/）</h2>
        <p class="hint">严禁 fork 修改 Core 文件：品牌配置、私有主题、私有插件、菜单裁剪、预置模板与迁移脚本全部落在 <code>editions/&lt;name&gt;/</code>，Kernel 升级后一键重新构建即可跟随。</p>
        <div class="ff-row" style="margin-top:8px">
          <span class="ff-chip">目录：<code><?=h(edition_root_dir())?></code></span>
          <span class="ff-chip">当前激活：<strong><?=$activeEdition !== '' ? h($activeEdition) : '无（Core 默认）'?></strong></span>
          <?php if ($activeEdition !== ''): ?>
          <form method="post" style="display:inline">
            <?=csrf_field()?>
            <input type="hidden" name="tab" value="editions">
            <button type="submit" name="act" value="edition_deactivate" class="btn btn-ghost btn-sm">停用定制版</button>
          </form>
          <?php endif; ?>
        </div>
      </div>

      <?php if (is_array($lastBuild)): ?>
      <div class="card">
        <h2>📦 最近一次构建产物</h2>
        <div class="ff-sub">定制版 <strong><?=h((string)$lastBuild['id'])?></strong> · <?=(int)$lastBuild['files']?> 个文件 · 输出目录 <code><?=h((string)$lastBuild['out'])?></code></div>
        <div class="ff-sub">Lock 清单：<code><?=h((string)$lastBuild['manifest'])?></code></div>
      </div>
      <?php endif; ?>

      <div class="card">
        <h2>➕ 新建定制版骨架</h2>
        <form method="post">
          <?=csrf_field()?>
          <input type="hidden" name="tab" value="editions">
          <input type="hidden" name="act" value="edition_create">
          <div class="field-row">
            <div class="field"><label>定制版 ID <span class="hint">小写字母开头，如 acme</span></label><input type="text" name="id" placeholder="acme" required pattern="[a-z][a-z0-9-]{1,30}"></div>
            <div class="field"><label>显示名称</label><input type="text" name="name" placeholder="Acme 增长版"></div>
            <div class="field"><label>版本</label><input type="text" name="version" value="1.0.0" placeholder="1.0.0"></div>
          </div>
          <div class="field-row">
            <div class="field"><label>品牌站点名 <span class="hint">site_name</span></label><input type="text" name="site_name" placeholder="Acme 增长台"></div>
            <div class="field"><label>公司名 <span class="hint">company_name</span></label><input type="text" name="company_name" placeholder="Acme Inc."></div>
            <div class="field"><label>标语 <span class="hint">site_slogan</span></label><input type="text" name="site_slogan" placeholder="让增长自己转起来"></div>
          </div>
          <div class="field"><label>描述</label><input type="text" name="description" placeholder="可选：定制版用途说明"></div>
          <button type="submit" class="btn btn-primary">创建零侵入骨架</button>
        </form>
      </div>

      <div class="card">
        <h2>📋 已登记定制版（<?=count($editions)?>）</h2>
        <?php if ($editions === []): ?>
        <?=empty_state('还没有定制版', '用上方表单或 php bin/of edition create <id> --name="..." 创建第一个零侵入定制版。')?>
        <?php else: ?>
        <div class="ff-table-wrap">
          <table>
            <thead><tr><th>定制版</th><th>品牌覆盖</th><th>主题 / 插件 / 模板</th><th>菜单裁剪</th><th>状态</th><th>操作</th></tr></thead>
            <tbody>
              <?php foreach ($editions as $e): ?>
              <tr>
                <td>
                  <strong><?=h((string)$e['name'])?></strong>
                  <div class="ff-sub"><code><?=h((string)$e['id'])?></code> · v<?=h((string)$e['version'])?> · core_api <?=h((string)$e['core_api'])?></div>
                  <?php if ((string)$e['description'] !== ''): ?><div class="ff-sub"><?=h((string)$e['description'])?></div><?php endif; ?>
                </td>
                <td>
                  <?php if ((array)$e['brand'] === []): ?>
                  <span class="ff-sub">未覆盖品牌字段</span>
                  <?php else: ?>
                  <details class="ff-details" open><summary><?=count((array)$e['brand'])?> 个品牌字段</summary>
                    <div class="ff-sub" style="margin-top:4px">
                      <?php foreach ((array)$e['brand'] as $bk => $bv): ?>
                      <div><code><?=h((string)$bk)?></code> = <?=h((string)$bv)?></div>
                      <?php endforeach; ?>
                    </div>
                  </details>
                  <?php endif; ?>
                </td>
                <td class="ff-sub">
                  主题：<code><?=h((string)($e['theme']['config']['extends'] ?? 'default'))?></code><br>
                  私有插件：<?=!empty($e['plugins']) ? h(implode(', ', (array)$e['plugins'])) : '无'?><br>
                  模板：<?=!empty($e['templates']) ? h(implode(', ', (array)$e['templates'])) : '无'?> · 迁移：<?=count((array)$e['migrations'])?>
                </td>
                <td class="ff-sub">
                  隐藏：<?=!empty($e['menu']['hide']) ? h(implode(', ', (array)$e['menu']['hide'])) : '无'?><br>
                  重命名：<?=!empty($e['menu']['rename']) ? h((string)json_encode($e['menu']['rename'], JSON_UNESCAPED_UNICODE)) : '无'?>
                </td>
                <td>
                  <?php if (!empty($e['active'])): ?><span class="badge badge-green">已激活</span><?php else: ?><span class="badge badge-gray">未激活</span><?php endif; ?>
                  <span class="badge <?=!empty($e['valid']) ? 'badge-green' : 'badge-red'?>"><?=!empty($e['valid']) ? '校验通过' : '校验失败'?></span>
                  <?php if (!empty($e['errors'])): ?><div class="ff-sub" style="color:var(--danger,#dc2626);margin-top:4px"><?=h(implode('；', (array)$e['errors']))?></div><?php endif; ?>
                  <?php if (!empty($e['warnings'])): ?><div class="ff-sub" style="margin-top:4px">提示：<?=h(implode('；', (array)$e['warnings']))?></div><?php endif; ?>
                </td>
                <td style="white-space:nowrap">
                  <form method="post" style="display:inline">
                    <?=csrf_field()?>
                    <input type="hidden" name="tab" value="editions">
                    <input type="hidden" name="edition" value="<?=h((string)$e['id'])?>">
                    <button type="submit" name="act" value="edition_validate" class="btn btn-ghost btn-sm">校验</button>
                  </form>
                  <form method="post" style="display:inline">
                    <?=csrf_field()?>
                    <input type="hidden" name="tab" value="editions">
                    <input type="hidden" name="edition" value="<?=h((string)$e['id'])?>">
                    <button type="submit" name="act" value="edition_build" class="btn btn-ghost btn-sm">构建</button>
                  </form>
                  <?php if (empty($e['active'])): ?>
                  <form method="post" style="display:inline">
                    <?=csrf_field()?>
                    <input type="hidden" name="tab" value="editions">
                    <input type="hidden" name="edition" value="<?=h((string)$e['id'])?>">
                    <button type="submit" name="act" value="edition_activate" class="btn btn-primary btn-sm" data-confirm="激活定制版 <?=h((string)$e['id'])?> 将覆盖默认品牌与菜单裁剪（settings.json 显式设置仍优先）？">激活</button>
                  </form>
                  <?php endif; ?>
                </td>
              </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
        <?php endif; ?>
      </div>

    <?php elseif ($tab === 'dev'): ?>
      <div class="card">
        <h2>🛠 本地全栈一键启动 <code>bin/of dev</code></h2>
        <p class="hint">隔离 SQLite / JSON 沙箱（默认 <code>.of-dev/</code>，不污染仓库 data/）+ 演示数据 + 本地 PHP Server + 可选只拉起某一个外部 Flow 服务 + 前端热重载。</p>
        <form method="get" action="/flow-family">
          <input type="hidden" name="tab" value="dev">
          <div class="field-row">
            <div class="field"><label>Host</label><input type="text" name="host" value="<?=h($devForm['host'])?>" placeholder="127.0.0.1"></div>
            <div class="field"><label>Port</label><input type="text" name="port" value="<?=h($devForm['port'])?>" placeholder="8080"></div>
            <div class="field"><label>沙箱目录</label><input type="text" name="sandbox" value="<?=h($devForm['sandbox'])?>" placeholder=".of-dev"></div>
          </div>
          <div class="field-row">
            <div class="field">
              <label>Docker Compose Profile <span class="hint">按需只拉起一个外部 Flow 服务</span></label>
              <select name="profile">
                <option value="">不启动 Docker</option>
                <?php foreach (($devPlan['profiles'] ?? []) as $pf => $pfDesc): ?>
                <option value="<?=h((string)$pf)?>" <?=$devForm['profile'] === $pf ? 'selected' : ''?>><?=h((string)$pf)?> · <?=h((string)$pfDesc)?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="field">
              <label>选项</label>
              <input type="hidden" name="watch" value="0">
              <label style="display:inline-flex;align-items:center;gap:6px;margin-right:14px;font-weight:400"><input type="checkbox" name="watch" value="1" <?=($devOpts['watch'] ?? true) ? 'checked' : ''?>> 前端热重载</label>
              <input type="hidden" name="docker" value="0">
              <label style="display:inline-flex;align-items:center;gap:6px;font-weight:400"><input type="checkbox" name="docker" value="1" <?=!empty($devOpts['with_docker']) ? 'checked' : ''?>> 同时执行 docker compose up</label>
            </div>
          </div>
          <button type="submit" class="btn btn-ghost">刷新 dev 计划</button>
        </form>

        <?php if (!empty($devPlan['errors'])): ?>
        <div class="ff-alert" style="margin-top:10px;color:var(--danger,#dc2626)">✗ <?=h(implode('；', (array)$devPlan['errors']))?></div>
        <?php endif; ?>

        <div class="ff-check-list" style="margin-top:12px">
          <?php foreach (['php' => 'PHP ≥ 8.1', 'router' => 'router.php', 'demo_script' => '演示数据脚本', 'node_modules' => 'node_modules（热重载）', 'docker' => 'Docker CLI', 'contracts_ok' => 'Flow 契约校验', 'frontend_ok' => '前端版本同步'] as $ck => $cl): ?>
          <div class="ff-check">
            <span class="<?=!empty($devPlan['checks'][$ck]) ? 'ff-check-ok' : 'ff-check-bad'?>"><?=!empty($devPlan['checks'][$ck]) ? '✓' : '✗'?></span>
            <div><strong><?=h($cl)?></strong><?php if ($ck === 'php'): ?><div class="ff-sub">当前 <?=h((string)$devPlan['checks']['php_version'])?></div><?php endif; ?></div>
          </div>
          <?php endforeach; ?>
        </div>

        <div class="ff-code">
          <code id="ff-dev-server"><?=h((string)$devPlan['server_command'])?></code>
          <button type="button" class="btn btn-ghost btn-sm ff-copy" data-copy="ff-dev-server">复制启动命令</button>
        </div>
        <div class="ff-code">
          <code id="ff-dev-seed"><?=h((string)$devPlan['seed_command'])?></code>
          <button type="button" class="btn btn-ghost btn-sm ff-copy" data-copy="ff-dev-seed">复制预置命令</button>
        </div>
        <div class="ff-code">
          <code id="ff-dev-watch"><?=h((string)$devPlan['watch_command'])?></code>
          <button type="button" class="btn btn-ghost btn-sm ff-copy" data-copy="ff-dev-watch">复制热重载命令</button>
        </div>
        <?php if ((string)$devPlan['profile'] !== ''): ?>
        <div class="ff-code">
          <code id="ff-dev-docker"><?=h((string)$devPlan['docker_command'])?></code>
          <button type="button" class="btn btn-ghost btn-sm ff-copy" data-copy="ff-dev-docker">复制 Docker 命令</button>
        </div>
        <?php endif; ?>

        <div class="ff-row" style="margin-top:12px">
          <form method="post" style="display:inline">
            <?=csrf_field()?>
            <input type="hidden" name="tab" value="dev">
            <input type="hidden" name="host" value="<?=h($devForm['host'])?>">
            <input type="hidden" name="port" value="<?=h($devForm['port'])?>">
            <input type="hidden" name="sandbox" value="<?=h($devForm['sandbox'])?>">
            <input type="hidden" name="profile" value="<?=h($devForm['profile'])?>">
            <input type="hidden" name="docker" value="<?=!empty($devOpts['with_docker']) ? '1' : '0'?>">
            <input type="hidden" name="watch" value="<?=($devOpts['watch'] ?? true) ? '1' : '0'?>">
            <button type="submit" name="act" value="dev_seed" class="btn btn-primary btn-sm">创建沙箱并预置演示数据</button>
          </form>
          <span class="ff-sub">本地终端运行 <code>php bin/of dev --port=<?=h($devForm['port'])?><?=($devForm['profile'] !== '' ? ' --profile=' . h($devForm['profile']) : '')?></code> 即可拉起全栈。</span>
        </div>

        <?php if (is_array($devResult)): ?>
        <div style="margin-top:12px">
          <strong>最近一次沙箱预置</strong>
          <div class="ff-sub">沙箱：<code><?=h((string)($devResult['plan']['sandbox'] ?? ''))?></code> · 数据目录：<code><?=h((string)($devResult['plan']['data_dir'] ?? ''))?></code></div>
          <?php if (!empty($devResult['seed']['output'])): ?>
          <pre class="ff-pre"><?=h((string)$devResult['seed']['output'])?></pre>
          <?php endif; ?>
        </div>
        <?php endif; ?>

        <details class="ff-details" style="margin-top:12px">
          <summary>查看执行步骤</summary>
          <ol class="ff-sub" style="margin:8px 0 0 18px">
            <?php foreach ((array)$devPlan['steps'] as $step): ?><li><?=h((string)$step)?></li><?php endforeach; ?>
          </ol>
        </details>
      </div>

    <?php else: ?>
      <?php if (is_array($validateResult)): ?>
      <div class="card">
        <h2>最近一次契约校验 <span class="badge <?=!empty($validateResult['ok']) ? 'badge-green' : 'badge-red'?>"><?=!empty($validateResult['ok']) ? '通过' : '失败'?></span></h2>
        <div class="ff-sub">检查 <?=(int)$validateResult['checked']?> 项 · 登记事件 <?=(int)$validateResult['events']?> 个</div>
        <?php if (!empty($validateResult['warnings'])): ?><div class="ff-alert" style="margin-top:8px">提示：<?=h(implode('；', (array)$validateResult['warnings']))?></div><?php endif; ?>
        <?php if (!empty($validateResult['errors'])): ?><div class="ff-alert" style="margin-top:8px;color:var(--danger,#dc2626)">错误：<?=h(implode('；', (array)$validateResult['errors']))?></div><?php endif; ?>
      </div>
      <?php endif; ?>

      <div class="card">
        <div class="ff-row" style="justify-content:space-between">
          <div>
            <h2 style="margin:0">🔄 前端版本同步 <span class="badge <?=!empty($frontendSync['ok']) ? 'badge-green' : 'badge-red'?>"><?=!empty($frontendSync['ok']) ? '一致' : '不一致'?></span></h2>
            <p class="hint" style="margin-top:4px">站点设置与 Headless API 暴露 <code>schema_version</code> / <code>frontend_compat</code>；前端构建与 CI 自动核对兼容矩阵。</p>
          </div>
          <form method="post" style="display:inline">
            <?=csrf_field()?>
            <input type="hidden" name="tab" value="contracts">
            <button type="submit" name="act" value="validate_contracts" class="btn btn-primary btn-sm">校验全部契约</button>
          </form>
        </div>
        <div class="ff-row" style="margin-top:8px">
          <span class="ff-chip">schema_version <strong><?=h((string)$frontendSync['schema_version'])?></strong></span>
          <span class="ff-chip">frontend_compat <strong><?=h((string)$frontendSync['frontend_compat'])?></strong></span>
          <span class="ff-chip">expected schema <strong><?=h((string)$frontendSync['expected_schema_version'])?></strong></span>
          <span class="ff-chip">expected compat <strong><?=h((string)$frontendSync['expected_compat'])?></strong></span>
        </div>
        <div class="ff-check-list" style="margin-top:10px">
          <?php foreach ((array)$frontendSync['checks'] as $ck): ?>
          <div class="ff-check">
            <span class="<?=!empty($ck['ok']) ? 'ff-check-ok' : 'ff-check-bad'?>"><?=!empty($ck['ok']) ? '✓' : '✗'?></span>
            <div><strong><?=h((string)$ck['label'])?></strong><?php if ((string)$ck['detail'] !== ''): ?><div class="ff-sub"><?=h((string)$ck['detail'])?></div><?php endif; ?></div>
          </div>
          <?php endforeach; ?>
        </div>
      </div>

      <div class="card">
        <h2>🚂 Release Train 兼容矩阵 <span class="badge badge-gray"><?=h((string)($releaseTrain['release_train'] ?? ''))?></span></h2>
        <div class="ff-row" style="margin-bottom:10px">
          <span class="ff-chip">Kernel v<?=h(edition_kernel_version())?></span>
          <span class="ff-chip">core_api v<?=h(flow_pack_core_api_version())?> · <?=h((string)($releaseTrain['core']['api_compat'] ?? ''))?></span>
          <span class="ff-chip"><?=count((array)($releaseTrain['packs'] ?? []))?> 个 Flow 包</span>
        </div>
        <div class="ff-table-wrap">
          <table>
            <thead><tr><th>Flow</th><th>版本</th><th>core_api</th><th>能力槽</th><th>插件</th><th>落位</th><th>契约文件</th></tr></thead>
            <tbody>
              <?php foreach ((array)($releaseTrain['packs'] ?? []) as $rid => $rp): ?>
              <tr>
                <td><strong><?=h((string)($rp['latin'] ?? $rid))?></strong> <span class="ff-sub"><?=h((string)($rp['name'] ?? ''))?></span></td>
                <td><code>v<?=h((string)($rp['version'] ?? ''))?></code></td>
                <td><code><?=h((string)($rp['core_api'] ?? ''))?></code></td>
                <td><?=(string)($rp['capability_slot'] ?? '') !== '' ? '<code>' . h((string)$rp['capability_slot']) . '</code>' : '<span class="ff-sub">独立工作台</span>'?></td>
                <td><?=(string)($rp['plugin_id'] ?? '') !== '' ? '<code>' . h((string)$rp['plugin_id']) . '</code>' : '—'?></td>
                <td><?=h((string)($areaLabels[(string)($rp['area'] ?? '')] ?? ($rp['area'] ?? '')))?></td>
                <td><code>contracts/<?=h((string)($rp['contract'] ?? ''))?></code></td>
              </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      </div>

      <div class="card">
        <h2>🧱 7 大 Flow 契约明细</h2>
        <div class="ff-grid">
          <?php foreach ($packs as $p): ?>
          <div class="ff-card">
            <div class="ff-card-head">
              <div class="ff-card-title"><?=h((string)$p['latin'])?> · v<?=h((string)$p['version'])?></div>
              <span class="badge <?=!empty($p['valid']) ? 'badge-green' : 'badge-red'?>"><?=!empty($p['valid']) ? 'OK' : '异常'?></span>
            </div>
            <div class="ff-sub">core_api <code><?=h((string)$p['core_api'])?></code> · <?=h((string)($areaLabels[(string)$p['area']] ?? $p['area']))?> · entry <code><?=h((string)$p['entry'])?></code></div>
            <div class="ff-chips">
              <?php foreach ((array)$p['capabilities'] as $cap): ?><span class="ff-chip"><?=h((string)$cap)?></span><?php endforeach; ?>
            </div>
            <div class="ff-chips">
              <?php foreach ((array)($p['events']['publishes'] ?? []) as $ev): ?><span class="ff-chip ff-chip-ev">↑ <?=h((string)$ev)?></span><?php endforeach; ?>
              <?php foreach ((array)($p['events']['subscribes'] ?? []) as $ev): ?><span class="ff-chip ff-chip-ev">↓ <?=h((string)$ev)?></span><?php endforeach; ?>
            </div>
            <div class="ff-sub">
              MCP 工具 <?=count((array)$p['mcp_tools'])?> 个<?=!empty($p['mcp_tools']) ? '：' . h(implode(', ', array_slice((array)$p['mcp_tools'], 0, 6))) . (count((array)$p['mcp_tools']) > 6 ? ' …' : '') : ''?>
            </div>
          </div>
          <?php endforeach; ?>
        </div>
      </div>

      <div class="card">
        <h2>📡 事件注册表 <span class="badge badge-gray"><?=count($eventsRegistry)?> 个标准事件</span></h2>
        <p class="hint" style="margin-bottom:10px">CloudEvents 1.0 兼容；Flow 契约只能引用此处登记的事件，破坏性改负载须提升 version。</p>
        <div class="ff-table-wrap">
          <table>
            <thead><tr><th>事件</th><th>Owner</th><th>版本</th><th>最小负载字段</th><th>说明</th></tr></thead>
            <tbody>
              <?php foreach ($eventsRegistry as $evName => $evDef): ?>
              <tr>
                <td><code><?=h((string)$evName)?></code></td>
                <td><span class="ff-chip"><?=h((string)($evDef['owner'] ?? ''))?></span></td>
                <td><code><?=h((string)($evDef['version'] ?? ''))?></code></td>
                <td><?php foreach ((array)($evDef['required'] ?? []) as $req): ?><span class="ff-chip ff-chip-ev"><?=h((string)$req)?></span> <?php endforeach; ?></td>
                <td class="ff-sub"><?=h((string)($evDef['description'] ?? ''))?></td>
              </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      </div>

      <div class="card">
        <h2>✅ 全量契约校验结果</h2>
        <div class="ff-sub">当前：<?=!empty($validateAll['ok']) ? '通过' : '存在 ' . count((array)$validateAll['errors']) . ' 个错误'?> · 检查 <?=(int)$validateAll['checked']?> 项 · 事件 <?=(int)$validateAll['events']?> 个</div>
        <?php if (!empty($validateAll['errors'])): ?>
        <div class="ff-alert" style="margin-top:8px;color:var(--danger,#dc2626)"><?=h(implode('；', (array)$validateAll['errors']))?></div>
        <?php endif; ?>
        <div class="ff-sub" style="margin-top:6px">契约真源：<code>contracts/compatibility.json</code> · <code>contracts/events.json</code> · <code>contracts/flows/*.json</code>（详见 <code>contracts/README.md</code>）</div>
      </div>
    <?php endif; ?>
  </div>
</div>
<script>
(function () {
  function copyText(text) {
    if (navigator.clipboard && navigator.clipboard.writeText) {
      return navigator.clipboard.writeText(text);
    }
    return new Promise(function (resolve, reject) {
      var ta = document.createElement('textarea');
      ta.value = text;
      ta.style.position = 'fixed';
      ta.style.opacity = '0';
      document.body.appendChild(ta);
      ta.select();
      try { document.execCommand('copy'); resolve(); } catch (e) { reject(e); }
      ta.remove();
    });
  }
  document.querySelectorAll('.ff-copy').forEach(function (btn) {
    btn.addEventListener('click', function () {
      var targetId = btn.getAttribute('data-copy');
      var el = document.getElementById(targetId);
      if (!el) return;
      var original = btn.textContent;
      copyText(el.textContent || '').then(function () {
        btn.textContent = '已复制 ✓';
        setTimeout(function () { btn.textContent = original; }, 1600);
      }).catch(function () {
        btn.textContent = '复制失败';
        setTimeout(function () { btn.textContent = original; }, 1600);
      });
    });
  });
})();
</script>
<?php admin_footer(); ?>
