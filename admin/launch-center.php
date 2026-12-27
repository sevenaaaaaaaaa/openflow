<?php
declare(strict_types=1);
/**
 * 公测与落地中心（V5）
 *
 * 5 类人群包 · 邀请码开通隔离工作空间 · 双环境（国内/出海）上线体检 · 激活漏斗与周报
 */
require_once __DIR__ . '/config.php';
require_login();
require_perm('settings');

require_once __DIR__ . '/../lib/PersonaPacks.php';
require_once __DIR__ . '/../lib/InviteWorkspace.php';
require_once __DIR__ . '/../lib/LaunchPreflight.php';
require_once __DIR__ . '/../lib/LaunchTelemetry.php';

// 隔离工作空间会话内禁止访问全局公测中心（避免看到主数据与其它租户）
if ((function_exists('workspace_current_id') ? workspace_current_id() : '') !== '') {
    http_response_code(403);
    admin_header('无权访问');
    echo '<div class="admin-layout">';
    admin_sidebar('launch-center');
    echo '<div class="main"><div class="card"><h1>无权访问</h1><p class="sub">公测与落地中心仅主站管理员可用，隔离工作空间内不可见其它租户数据。</p><a class="btn btn-primary btn-sm" href="/studio">返回 Studio</a></div></div></div>';
    admin_footer();
    exit;
}

$tabs = [
    'personas'  => '🎭 5 类人群包',
    'invites'   => '🎟 邀请与工作空间',
    'preflight' => '🩺 双环境体检',
    'funnel'    => '📈 激活漏斗与周报',
];
$tab = (string)($_GET['tab'] ?? 'personas');
if (!isset($tabs[$tab])) $tab = 'personas';

// ── POST 交互（CSRF + PRG）──
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $act = (string)($_POST['act'] ?? '');
    $backTab = in_array((string)($_POST['tab'] ?? ''), array_keys($tabs), true) ? (string)$_POST['tab'] : $tab;
    try {
        if ($act === 'invite_create') {
            $r = invite_create([
                'persona_pack' => (string)($_POST['persona_pack'] ?? ''),
                'label'        => (string)($_POST['label'] ?? ''),
                'email'        => (string)($_POST['email'] ?? ''),
                'max_uses'     => (int)($_POST['max_uses'] ?? 1),
                'expires_days' => (int)($_POST['expires_days'] ?? 14),
                'workspace_days' => (int)($_POST['workspace_days'] ?? 30),
                'created_by'   => (string)($_SESSION['admin_user'] ?? 'admin'),
            ]);
            if (!empty($r['ok'])) {
                $_SESSION['_launch_created_invite'] = [
                    'code' => (string)($r['invite']['code'] ?? ''),
                    'link' => (string)($r['link'] ?? ''),
                    'email' => (string)($r['invite']['email'] ?? ''),
                    'persona_name' => (string)($r['invite']['persona_name'] ?? ''),
                    'workspace_days' => (int)($r['invite']['workspace_days'] ?? 30),
                ];
                flash('success', '已生成邀请码：' . (string)($r['invite']['code'] ?? ''));
            } else {
                $errMap = ['unknown_persona_pack' => '人群包不存在', 'invalid_email' => '收件邮箱格式不正确', 'code_collision' => '邀请码生成冲突，请重试'];
                flash('error', $errMap[(string)($r['error'] ?? '')] ?? ('生成失败：' . (string)($r['error'] ?? 'unknown')));
            }
            $backTab = 'invites';
        } elseif ($act === 'invite_revoke') {
            $r = invite_revoke((string)($_POST['code'] ?? ''));
            flash(!empty($r['ok']) ? 'success' : 'error', !empty($r['ok']) ? '邀请码已撤销，外部链接立即失效' : '撤销失败：邀请码不存在');
            $backTab = 'invites';
        } elseif ($act === 'invite_send_email') {
            $r = invite_send_email((string)($_POST['code'] ?? ''), ['actor' => (string)($_SESSION['admin_user'] ?? 'admin')]);
            if (!empty($r['ok'])) {
                $mode = (string)($r['delivery_mode'] ?? 'outbox_queued');
                $msg = $mode === 'mail_sent'
                    ? '邀请邮件已发送至 ' . (string)($r['to'] ?? '')
                    : '未配置 SMTP，邀请邮件已加入发件队列（发件箱）→ ' . (string)($r['to'] ?? '');
                flash('success', $msg);
            } else {
                $errMap = [
                    'invalid_invite_code' => '邀请码不存在',
                    'invite_revoked' => '已撤销的邀请码不能发送邮件',
                    'invite_used' => '邀请码已用完，不能发送邮件',
                    'invite_expired' => '邀请码已过期，不能发送邮件',
                    'missing_invite_email' => '该邀请码未绑定收件邮箱，请重新生成并填写邮箱',
                ];
                flash('error', $errMap[(string)($r['error'] ?? '')] ?? ('发送失败：' . (string)($r['error'] ?? 'unknown')));
            }
            $backTab = 'invites';
        } elseif ($act === 'workspace_suspend') {
            $id = workspace_safe_id((string)($_POST['workspace_id'] ?? ''));
            $r = workspace_set_status($id, 'suspended');
            if (!empty($r['ok'])) workspace_audit_log('workspace_manual_suspend', $id, [], (string)($_SESSION['admin_user'] ?? 'admin'));
            flash(!empty($r['ok']) ? 'success' : 'error', !empty($r['ok']) ? '已暂停工作空间，其会话与配额立即冻结' : '暂停失败');
            $backTab = 'invites';
        } elseif ($act === 'workspace_resume') {
            $id = workspace_safe_id((string)($_POST['workspace_id'] ?? ''));
            $r = workspace_set_status($id, 'active');
            if (!empty($r['ok'])) workspace_audit_log('workspace_manual_resume', $id, [], (string)($_SESSION['admin_user'] ?? 'admin'));
            flash(!empty($r['ok']) ? 'success' : 'error', !empty($r['ok']) ? '已恢复工作空间' : '恢复失败');
            $backTab = 'invites';
        } elseif ($act === 'workspace_renew') {
            $id = workspace_safe_id((string)($_POST['workspace_id'] ?? ''));
            $days = max(0, min(3650, (int)($_POST['days'] ?? 30)));
            $r = workspace_renew($id, $days, (string)($_SESSION['admin_user'] ?? 'admin'));
            if (!empty($r['ok'])) {
                $exp = (string)($r['expires_at'] ?? '');
                flash('success', $days <= 0 ? '已取消到期时间，工作空间永久有效' : ('已续期 ' . $days . ' 天，有效期至 ' . $exp));
            } else {
                $errMap = ['workspace_not_found' => '工作空间不存在', 'workspace_update_failed' => '续期写入失败'];
                flash('error', $errMap[(string)($r['error'] ?? '')] ?? ('续期失败：' . (string)($r['error'] ?? 'unknown')));
            }
            $backTab = 'invites';
        } elseif ($act === 'workspace_archive') {
            $id = workspace_safe_id((string)($_POST['workspace_id'] ?? ''));
            $r = workspace_archive($id, (string)($_SESSION['admin_user'] ?? 'admin'));
            if (!empty($r['ok'])) {
                flash('success', '已归档并移除工作空间，快照：' . (string)($r['archive_name'] ?? ''));
            } else {
                $errMap = [
                    'workspace_not_found' => '工作空间不存在',
                    'workspace_dir_missing' => '工作空间目录不存在',
                    'archive_failed' => '归档打包失败，工作空间未删除',
                    'archive_dir_create_failed' => '无法创建归档目录',
                ];
                flash('error', $errMap[(string)($r['error'] ?? '')] ?? ('归档失败：' . (string)($r['error'] ?? 'unknown')));
            }
            $backTab = 'invites';
        } elseif ($act === 'preflight_run') {
            $env = (string)($_POST['env'] ?? 'cn');
            if (!in_array($env, ['cn', 'global', 'all'], true)) $env = 'cn';
            $run = launch_preflight_run($env);
            launch_preflight_save_last($run);
            $sum = $run['summary'] ?? ['green' => 0, 'yellow' => 0, 'red' => 0, 'total' => 0];
            flash(!empty($run['ok']) ? 'success' : 'warning', sprintf('体检完成：绿灯 %d · 黄灯 %d · 红灯 %d', (int)($sum['green'] ?? 0), (int)($sum['yellow'] ?? 0), (int)($sum['red'] ?? 0)));
            header('Location: /launch-center?tab=preflight&env=' . rawurlencode($env));
            exit;
        } elseif ($act === 'funnel_report') {
            $rep = launch_weekly_report();
            $sum = $rep['report']['summary'] ?? [];
            flash('success', '已生成周报：' . (string)($rep['id'] ?? '') . '（激活 ' . (int)($sum['activated'] ?? 0) . ' → 首单 ' . (int)($sum['first_order'] ?? 0) . '）');
            $backTab = 'funnel';
        } else {
            flash('error', '未知操作');
        }
    } catch (\Throwable $e) {
        flash('error', '操作失败：' . $e->getMessage());
    }
    header('Location: /launch-center?tab=' . rawurlencode($backTab));
    exit;
}

$stats = invite_stats();
$invites = invite_list();
$workspaces = workspace_list();
$packs = persona_packs_summary();
$funnel = launch_telemetry_funnel();
$reports = launch_telemetry_reports(12);
$auditRecent = workspace_audit_recent(12);
$auditLabels = [
    'invite_create' => '生成邀请码',
    'invite_revoke' => '撤销邀请码',
    'invite_send_email' => '发送邀请邮件',
    'invite_redeem' => '兑换邀请码 / 开通空间',
    'workspace_renew' => '工作空间续期',
    'workspace_archive' => '归档并移除工作空间',
    'workspace_expire_suspend' => '到期自动暂停',
    'workspace_manual_suspend' => '人工暂停',
    'workspace_manual_resume' => '人工恢复',
];
$createdInvite = is_array($_SESSION['_launch_created_invite'] ?? null) ? $_SESSION['_launch_created_invite'] : null;
unset($_SESSION['_launch_created_invite']);

$pfEnv = (string)($_GET['env'] ?? 'cn');
if (!in_array($pfEnv, ['cn', 'global', 'all'], true)) $pfEnv = 'cn';
$pfLast = launch_preflight_last($pfEnv);

$reportView = '';
$reportMd = '';
$reportId = (string)($_GET['report'] ?? '');
if ($tab === 'funnel' && $reportId !== '' && preg_match('/^weekly-[a-z0-9-]+$/i', $reportId)) {
    $mdFile = invite_launch_dir() . '/reports/' . $reportId . '.md';
    if (is_file($mdFile)) {
        $reportView = $reportId;
        $reportMd = (string)@file_get_contents($mdFile);
    }
}

$statusBadge = static function (string $status): array {
    return match ($status) {
        'active' => ['badge-green', '有效'],
        'used', 'exhausted' => ['badge-gray', '已用完'],
        'expired' => ['badge-yellow', '已过期'],
        'revoked' => ['badge-red', '已撤销'],
        'suspended' => ['badge-yellow', '已暂停'],
        'expired' => ['badge-yellow', '已到期'],
        'archived' => ['badge-gray', '已归档'],
        default => ['badge-gray', $status],
    };
};

admin_header('公测与落地中心');
?>
<style>
.lc-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(340px,1fr));gap:14px}
.lc-card{border:1px solid var(--border);border-radius:14px;background:var(--surface);padding:16px;display:flex;flex-direction:column;gap:10px}
.lc-chip{display:inline-flex;align-items:center;gap:4px;padding:2px 8px;border-radius:999px;background:var(--surface-2);border:1px solid var(--border);font-size:11.5px;color:var(--muted);text-decoration:none}
.lc-sub{font-size:12px;color:var(--muted);line-height:1.7}
.lc-list{margin:0;padding-left:18px;font-size:12px;line-height:1.75}
.lc-table-wrap{overflow-x:auto}
.lc-table-wrap table{width:100%;border-collapse:collapse;font-size:12.5px}
.lc-table-wrap th,.lc-table-wrap td{padding:8px 10px;border-bottom:1px solid var(--border);text-align:left;vertical-align:top}
.lc-table-wrap th{font-size:11.5px;color:var(--muted);white-space:nowrap}
.lc-code{font-family:ui-monospace,SFMono-Regular,Menlo,monospace;font-size:12px;word-break:break-all}
.lc-form-row{display:flex;gap:8px;flex-wrap:wrap;align-items:flex-end}
.lc-form-row label{display:flex;flex-direction:column;gap:4px;font-size:11.5px;color:var(--muted)}
.lc-form-row input,.lc-form-row select{padding:6px 8px;border:1px solid var(--border);border-radius:8px;background:var(--surface);color:var(--fg);font-size:12.5px;min-width:120px}
.lc-created{display:flex;gap:10px;flex-wrap:wrap;align-items:center;padding:12px 14px;border-radius:12px;border:1px solid var(--accent);background:var(--accent-soft);margin-bottom:12px}
.lc-created code{flex:1;min-width:220px;word-break:break-all}
.lc-stages{display:grid;grid-template-columns:repeat(auto-fit,minmax(170px,1fr));gap:10px}
.lc-stage{border:1px solid var(--border);border-radius:12px;background:var(--surface);padding:12px}
.lc-stage-num{font-size:24px;font-weight:800;line-height:1.2}
.lc-bar{height:6px;border-radius:999px;background:var(--surface-2);overflow:hidden;margin:6px 0}
.lc-bar i{display:block;height:100%;background:var(--accent)}
.lc-checks{display:grid;grid-template-columns:repeat(auto-fill,minmax(320px,1fr));gap:10px}
.lc-check{border:1px solid var(--border);border-radius:12px;background:var(--surface);padding:12px 14px}
.lc-check-red{border-color:var(--danger)}
.lc-check-yellow{border-color:var(--warn)}
.lc-fix{margin-top:8px;padding:10px 12px;border-radius:10px;background:var(--surface-2);font-size:12px;line-height:1.7}
.lc-fix ol{margin:4px 0 8px;padding-left:18px}
.lc-md{background:var(--surface-2);border:1px solid var(--border);border-radius:12px;padding:14px;white-space:pre-wrap;font-size:12.5px;line-height:1.75;overflow:auto;max-height:520px}
</style>
<div class="admin-layout">
  <?php admin_sidebar('launch-center'); ?>
  <div class="main">
    <div style="display:flex;justify-content:space-between;align-items:flex-end;gap:12px;flex-wrap:wrap">
      <div>
        <h1>公测与落地中心 <span class="badge badge-gray">V5</span></h1>
        <p class="sub">5 类人群包商用闭环 · 邀请码 30 秒开通隔离工作空间 · 国内/出海双环境体检 · 激活漏斗周报（Dogfooding 自家 inFlow）</p>
      </div>
      <div style="display:flex;gap:8px;flex-wrap:wrap">
        <a class="btn btn-ghost btn-sm" href="/project-profiles">项目档案</a>
        <a class="btn btn-ghost btn-sm" href="/settings">系统设置</a>
      </div>
    </div>

    <div class="stats" style="grid-template-columns:repeat(5,1fr)">
      <div class="stat-card"><div class="num"><?=(int)$stats['invites_active']?></div><div class="label">可用邀请码</div></div>
      <div class="stat-card"><div class="num"><?=(int)$stats['invites_total']?></div><div class="label">累计邀请码</div></div>
      <div class="stat-card"><div class="num"><?=(int)$stats['workspaces_active']?></div><div class="label">活跃工作空间</div></div>
      <div class="stat-card"><div class="num"><?=(int)($funnel['stages'][1]['count'] ?? 0)?></div><div class="label">产生首产出</div></div>
      <div class="stat-card"><div class="num"><?=(int)($funnel['stages'][4]['count'] ?? 0)?></div><div class="label">产生首笔订单</div></div>
    </div>

    <div class="of-flow-tabs" style="margin:14px 0">
      <?php foreach ($tabs as $tid => $tlabel): ?>
      <a class="of-flow-tab<?=$tab === $tid ? ' on' : ''?>" href="/launch-center?tab=<?=rawurlencode($tid)?>"><?=h($tlabel)?></a>
      <?php endforeach; ?>
    </div>

    <?php if ($tab === 'personas'): ?>
      <div class="lc-grid">
        <?php foreach ($packs as $p):
          $pid = (string)$p['id'];
          $wsCount = (int)($stats['by_persona'][$pid] ?? 0);
        ?>
        <div class="lc-card">
          <div style="display:flex;align-items:flex-start;gap:10px">
            <span style="font-size:28px;line-height:1"><?=h((string)$p['emoji'])?></span>
            <div style="flex:1">
              <div style="font-size:15px;font-weight:700"><?=h((string)$p['name'])?> <span class="lc-chip"><?=h((string)$p['code'])?></span></div>
              <div class="lc-sub"><?=h((string)$p['persona'])?> · <?=h((string)$p['summary'])?></div>
            </div>
          </div>
          <div class="lc-sub">🎯 <?=h((string)$p['tagline'])?><br>😣 痛点：<?=h((string)$p['pain'])?></div>
          <div>
            <div class="lc-sub" style="font-weight:700;color:var(--fg)">5 分钟首胜</div>
            <ol class="lc-list">
              <?php foreach ((array)$p['first_win'] as $fw): if (!is_array($fw)) continue; ?>
              <li><a href="<?=h((string)($fw['href'] ?? '/studio'))?>" style="color:inherit"><?=h((string)($fw['label'] ?? ''))?></a> <span class="lc-sub">— <?=h((string)($fw['hint'] ?? ''))?></span></li>
              <?php endforeach; ?>
            </ol>
          </div>
          <div>
            <div class="lc-sub" style="font-weight:700;color:var(--fg)">商用闭环 Golden Journey</div>
            <div style="display:flex;flex-wrap:wrap;gap:5px;margin-top:4px">
              <?php foreach ((array)$p['golden_journey'] as $gj): if (!is_array($gj)) continue; ?>
              <a class="lc-chip" href="<?=h((string)($gj['route'] ?? '/studio'))?>" title="<?=h((string)($gj['title'] ?? ''))?>">
                <b><?=h((string)($gj['step'] ?? ''))?>.</b> <?=h((string)($gj['title'] ?? ''))?>
              </a>
              <?php endforeach; ?>
            </div>
          </div>
          <div class="lc-sub">
            配额：<?= (int)($p['quota']['articles'] ?? 0) ?> 文章 · <?= (int)($p['quota']['landing_pages'] ?? 0) ?> 落地页 · <?= (int)($p['quota']['contacts'] ?? 0) ?> 线索 · <?= (int)($p['quota']['orders'] ?? 0) ?> 订单
            · 已开通 <strong><?=$wsCount?></strong> 个工作空间
          </div>
          <form method="post" class="lc-form-row" style="margin-top:auto">
            <?=csrf_field()?>
            <input type="hidden" name="act" value="invite_create">
            <input type="hidden" name="tab" value="personas">
            <input type="hidden" name="persona_pack" value="<?=h($pid)?>">
            <input type="hidden" name="workspace_days" value="30">
            <label>备注（可选）<input type="text" name="label" placeholder="如：小红书达人 · 阿夏"></label>
            <label>次数
              <select name="max_uses">
                <option value="1">1 次（单人）</option>
                <option value="3">3 次</option>
                <option value="10">10 次</option>
              </select>
            </label>
            <button type="submit" class="btn btn-primary btn-sm">生成邀请码 →</button>
          </form>
        </div>
        <?php endforeach; ?>
      </div>

    <?php elseif ($tab === 'invites'): ?>
      <?php if ($createdInvite !== null): ?>
      <div class="lc-created">
        <div style="flex:1;min-width:260px">
          <strong>🎟 邀请码已生成：<?=h((string)($createdInvite['code'] ?? ''))?>（<?=h((string)($createdInvite['persona_name'] ?? ''))?>）</strong>
          <div class="lc-sub" style="margin-top:4px">开通后独立空间有效期：<?=(int)($createdInvite['workspace_days'] ?? 30) > 0 ? ((int)($createdInvite['workspace_days'] ?? 30) . ' 天（可后台续期）') : '永久'?><?php if (!empty($createdInvite['email'])): ?> · 绑定邮箱 <?=h((string)$createdInvite['email'])?><?php endif; ?></div>
          <div style="margin-top:6px"><code class="lc-code" id="lcCreatedLink"><?=h((string)($createdInvite['link'] ?? ''))?></code></div>
        </div>
        <button type="button" class="btn btn-primary btn-sm" onclick="lcCopy('lcCreatedLink', this)">复制邀请链接</button>
        <?php if (!empty($createdInvite['email']) && !empty($createdInvite['code'])): ?>
        <form method="post" style="display:inline">
          <?=csrf_field()?>
          <input type="hidden" name="act" value="invite_send_email">
          <input type="hidden" name="tab" value="invites">
          <input type="hidden" name="code" value="<?=h((string)$createdInvite['code'])?>">
          <button type="submit" class="btn btn-ghost btn-sm">✉ 发送邀请邮件</button>
        </form>
        <?php endif; ?>
      </div>
      <?php endif; ?>

      <div class="card">
        <h2 style="margin:0 0 10px">生成新邀请码</h2>
        <form method="post" class="lc-form-row">
          <?=csrf_field()?>
          <input type="hidden" name="act" value="invite_create">
          <input type="hidden" name="tab" value="invites">
          <label>人群包
            <select name="persona_pack">
              <?php foreach ($packs as $p): ?>
              <option value="<?=h((string)$p['id'])?>"><?=h((string)$p['emoji'] . ' ' . $p['name'])?></option>
              <?php endforeach; ?>
            </select>
          </label>
          <label>备注/称呼<input type="text" name="label" placeholder="如：OPC 种子用户 · 老王"></label>
          <label>绑定邮箱（可选）<input type="email" name="email" placeholder="name@company.com"></label>
          <label>可用次数
            <select name="max_uses">
              <option value="1">1</option>
              <option value="3">3</option>
              <option value="10">10</option>
              <option value="50">50</option>
            </select>
          </label>
          <label>邀请链接有效期（天）
            <select name="expires_days">
              <option value="7">7 天</option>
              <option value="14" selected>14 天</option>
              <option value="30">30 天</option>
              <option value="0">永久</option>
            </select>
          </label>
          <label>开通后空间有效期（天）
            <select name="workspace_days">
              <option value="14">14 天</option>
              <option value="30" selected>30 天（默认）</option>
              <option value="90">90 天</option>
              <option value="365">365 天</option>
              <option value="0">永久</option>
            </select>
          </label>
          <button type="submit" class="btn btn-primary btn-sm">生成邀请码</button>
        </form>
      </div>

      <div class="card" style="margin-top:14px">
        <h2 style="margin:0 0 10px">邀请码列表 <span class="badge badge-gray"><?=count($invites)?></span></h2>
        <?php if ($invites === []): ?>
          <p class="sub">还没有邀请码——在上方选择一个人群包生成第一枚，把 `/join.php?code=...` 链接发给受邀者即可 30 秒开通。</p>
        <?php else: ?>
        <div class="lc-table-wrap">
          <table>
            <thead><tr><th>邀请码</th><th>人群包</th><th>备注 / 邮箱</th><th>状态</th><th>已用</th><th>链接有效期</th><th>空间有效期</th><th>邀请链接</th><th>操作</th></tr></thead>
            <tbody>
            <?php foreach ($invites as $inv):
              $code = (string)($inv['code'] ?? '');
              $st = (string)($inv['status_effective'] ?? 'active');
              [$sbClass, $sbLabel] = $statusBadge($st);
              $link = (string)($inv['link'] ?? '');
            ?>
              <tr>
                <td><span class="lc-code"><?=h($code)?></span></td>
                <td><?=h((string)($inv['persona_name'] ?? $inv['persona_pack'] ?? ''))?></td>
                <td><?=h((string)($inv['label'] ?? ''))?><div class="lc-sub"><?=h((string)($inv['email'] ?? ''))?></div>
                  <?php if (!empty($inv['email_sent_at'])): ?><div class="lc-sub">✉ 已发送 <?=(int)($inv['email_sent_count'] ?? 1)?> 次 · <?=h((string)($inv['email_last_sent_at'] ?? $inv['email_sent_at']))?><br><?=h((string)($inv['email_status'] ?? ''))?></div><?php endif; ?>
                </td>
                <td><span class="badge <?=$sbClass?>"><?=$sbLabel?></span></td>
                <td><?=(int)($inv['used_count'] ?? 0)?> / <?=(int)($inv['max_uses'] ?? 1)?></td>
                <td><?=h((string)($inv['expires_at'] ?? '') ?: '永久')?></td>
                <td><?=(int)($inv['workspace_days'] ?? 0) > 0 ? ((int)($inv['workspace_days'] ?? 0) . ' 天') : '永久'?></td>
                <td><span class="lc-code" id="lcLink-<?=h($code)?>"><?=h($link)?></span></td>
                <td style="white-space:nowrap">
                  <button type="button" class="btn btn-ghost btn-sm" onclick="lcCopy('lcLink-<?=h($code)?>', this)">复制链接</button>
                  <?php if ($st === 'active' && !empty($inv['email'])): ?>
                  <form method="post" style="display:inline">
                    <?=csrf_field()?>
                    <input type="hidden" name="act" value="invite_send_email">
                    <input type="hidden" name="tab" value="invites">
                    <input type="hidden" name="code" value="<?=h($code)?>">
                    <button type="submit" class="btn btn-primary btn-sm"><?=!empty($inv['email_sent_at']) ? '重发邀请邮件' : '发送邀请邮件'?></button>
                  </form>
                  <?php endif; ?>
                  <?php if ($st !== 'revoked'): ?>
                  <form method="post" style="display:inline" data-confirm="撤销后该邀请码的外部链接将立即失效，确认撤销？">
                    <?=csrf_field()?>
                    <input type="hidden" name="act" value="invite_revoke">
                    <input type="hidden" name="tab" value="invites">
                    <input type="hidden" name="code" value="<?=h($code)?>">
                    <button type="submit" class="btn btn-danger btn-sm">撤销</button>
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

      <div class="card" style="margin-top:14px">
        <h2 style="margin:0 0 10px">已开通的隔离工作空间 <span class="badge badge-gray"><?=count($workspaces)?></span></h2>
        <?php if ($workspaces === []): ?>
          <p class="sub">暂无工作空间。邀请码被兑换后，这里会出现独立 tenant、配额用量与最近活跃时间。</p>
        <?php else: ?>
        <div class="lc-table-wrap">
          <table>
            <thead><tr><th>工作空间</th><th>主人</th><th>人群包</th><th>状态</th><th>配额用量</th><th>有效期与时间线</th><th>操作</th></tr></thead>
            <tbody>
            <?php foreach ($workspaces as $w):
              $wid = (string)($w['id'] ?? '');
              $rawSt = (string)($w['status'] ?? 'active');
              $wEff = workspace_effective_status($w);
              $wMeta = is_array($w['meta'] ?? null) ? $w['meta'] : [];
              [$wbClass, $wbLabel] = $statusBadge($wEff);
              if ($wEff === 'suspended' && (($wMeta['suspend_reason'] ?? '') === 'expired')) {
                  $wbLabel = '已到期暂停';
              } elseif ($wEff === 'suspended') {
                  $wbLabel = '已暂停';
              }
              $usage = is_array($w['usage'] ?? null) ? $w['usage'] : [];
              $quota = is_array($w['quota'] ?? null) ? $w['quota'] : [];
              $wExp = trim((string)($w['expires_at'] ?? ''));
            ?>
              <tr>
                <td><strong><?=h((string)($w['name'] ?? ''))?></strong><div class="lc-code lc-sub"><?=h($wid)?></div><?php if (!empty($w['invite_code'])): ?><div class="lc-sub">邀请码 <?=h((string)$w['invite_code'])?></div><?php endif; ?></td>
                <td><?=h((string)($w['owner_name'] ?? ''))?><div class="lc-sub"><?=h((string)($w['owner_username'] ?? ''))?></div></td>
                <td><?=h((string)($w['persona_name'] ?? $w['persona_pack'] ?? ''))?></td>
                <td><span class="badge <?=$wbClass?>"><?=$wbLabel?></span></td>
                <td class="lc-sub">文章 <?=(int)($usage['articles'] ?? 0)?>/<?=(int)($quota['articles'] ?? 0)?><br>落地页 <?=(int)($usage['landing_pages'] ?? 0)?>/<?=(int)($quota['landing_pages'] ?? 0)?><br>订单 <?=(int)($usage['orders'] ?? 0)?>/<?=(int)($quota['orders'] ?? 0)?><br>MCP <?=(int)($usage['mcp_tokens'] ?? 0)?>/<?=(int)($quota['mcp_tokens'] ?? 0)?></td>
                <td class="lc-sub">到期 <?=h($wExp !== '' ? $wExp : '永久')?><br>开通 <?=h((string)($w['activated_at'] ?? $w['created_at'] ?? ''))?><br>首产出 <?=h((string)($w['first_output_at'] ?? '') ?: '—')?><br>最近活跃 <?=h((string)($w['last_seen_at'] ?? '') ?: '—')?></td>
                <td style="white-space:nowrap">
                  <?php foreach ([30 => '+30 天', 90 => '+90 天', 0 => '永久'] as $rdays => $rlabel): ?>
                  <form method="post" style="display:inline">
                    <?=csrf_field()?>
                    <input type="hidden" name="act" value="workspace_renew">
                    <input type="hidden" name="tab" value="invites">
                    <input type="hidden" name="workspace_id" value="<?=h($wid)?>">
                    <input type="hidden" name="days" value="<?=(int)$rdays?>">
                    <button type="submit" class="btn btn-ghost btn-sm" title="续期（到期暂停的工作空间续期后自动恢复）"><?=h($rlabel)?></button>
                  </form>
                  <?php endforeach; ?>
                  <?php if ($rawSt === 'active' && $wEff === 'active'): ?>
                  <form method="post" style="display:inline" data-confirm="暂停后该工作空间将立即无法访问，确认暂停？">
                    <?=csrf_field()?>
                    <input type="hidden" name="act" value="workspace_suspend">
                    <input type="hidden" name="tab" value="invites">
                    <input type="hidden" name="workspace_id" value="<?=h($wid)?>">
                    <button type="submit" class="btn btn-danger btn-sm">暂停</button>
                  </form>
                  <?php elseif ($rawSt === 'suspended' && ($wMeta['suspend_reason'] ?? '') !== 'expired'): ?>
                  <form method="post" style="display:inline">
                    <?=csrf_field()?>
                    <input type="hidden" name="act" value="workspace_resume">
                    <input type="hidden" name="tab" value="invites">
                    <input type="hidden" name="workspace_id" value="<?=h($wid)?>">
                    <button type="submit" class="btn btn-primary btn-sm">恢复</button>
                  </form>
                  <?php endif; ?>
                  <form method="post" style="display:inline" data-confirm="归档会生成 tar.gz 快照并移除该工作空间的租户目录，之后用户将无法登录，确认归档？">
                    <?=csrf_field()?>
                    <input type="hidden" name="act" value="workspace_archive">
                    <input type="hidden" name="tab" value="invites">
                    <input type="hidden" name="workspace_id" value="<?=h($wid)?>">
                    <button type="submit" class="btn btn-danger btn-sm">归档</button>
                  </form>
                </td>
              </tr>
            <?php endforeach; ?>
            </tbody>
          </table>
        </div>
        <?php endif; ?>
      </div>

      <div class="card" style="margin-top:14px">
        <h2 style="margin:0 0 10px">操作审计与自动生命周期 <span class="badge badge-gray">最近 <?=count($auditRecent)?> 条</span></h2>
        <p class="sub" style="margin:0 0 10px">到期自动暂停（可续期恢复）→ 宽限 7 天后自动归档并移除租户目录；由 <code>api/cron.php</code> 每日巡检执行，也可手动运行 <code>php bin/of invite sweep</code>；周报同样由 cron 每周自动生成。归档快照保存在主数据目录 <code>launch/archives/</code>。</p>
        <?php if ($auditRecent === []): ?>
          <p class="sub">暂无审计记录。生成邀请码、发送邮件、兑换、暂停、续期、归档等操作都会记录在这里（0600 权限，最多保留 500 条）。</p>
        <?php else: ?>
        <div class="lc-table-wrap">
          <table>
            <thead><tr><th>时间</th><th>操作</th><th>对象</th><th>操作人</th><th>详情</th></tr></thead>
            <tbody>
            <?php foreach ($auditRecent as $ae):
              $aMeta = is_array($ae['meta'] ?? null) ? $ae['meta'] : [];
              $aAct = (string)($ae['action'] ?? '');
              $aTarget = (string)($ae['workspace_id'] ?? '');
              if ($aTarget === '' && !empty($aMeta['code'])) $aTarget = '邀请码 ' . (string)$aMeta['code'];
              $aMetaText = [];
              foreach ($aMeta as $mk => $mv) {
                  if (is_scalar($mv) && (string)$mv !== '') $aMetaText[] = $mk . '=' . (string)$mv;
              }
            ?>
              <tr>
                <td class="lc-sub" style="white-space:nowrap"><?=h((string)($ae['at'] ?? ''))?></td>
                <td><span class="badge badge-gray"><?=h($auditLabels[$aAct] ?? $aAct)?></span></td>
                <td class="lc-code"><?=h($aTarget !== '' ? $aTarget : '—')?></td>
                <td class="lc-sub"><?=h((string)($ae['actor'] ?? 'admin'))?></td>
                <td class="lc-sub"><?=h(implode(' · ', $aMetaText))?></td>
              </tr>
            <?php endforeach; ?>
            </tbody>
          </table>
        </div>
        <?php endif; ?>
      </div>

    <?php elseif ($tab === 'preflight'): ?>
      <div class="card">
        <div style="display:flex;justify-content:space-between;gap:10px;flex-wrap:wrap;align-items:center">
          <div>
            <h2 style="margin:0">双环境上线体检</h2>
            <p class="sub" style="margin-top:4px">自动核对域名 HTTPS、SMTP 与 SPF/DKIM/DMARC、地区收款通道、合规开关（国内 ICP 备案 / 出海 GDPR Consent + 一键退订）；每项红灯都附一步修复指南。</p>
          </div>
          <form method="post" style="display:inline">
            <?=csrf_field()?>
            <input type="hidden" name="act" value="preflight_run">
            <input type="hidden" name="env" value="<?=h($pfEnv)?>">
            <button type="submit" class="btn btn-primary btn-sm">🩺 运行<?=$pfEnv === 'cn' ? '国内' : ($pfEnv === 'global' ? '出海' : '双环境')?>体检</button>
          </form>
        </div>
        <div style="display:flex;gap:8px;flex-wrap:wrap;margin-top:12px">
          <a class="btn btn-sm <?=$pfEnv === 'cn' ? 'btn-primary' : 'btn-ghost'?>" href="/launch-center?tab=preflight&env=cn">🇨🇳 国内环境（备案 / 微信 / 支付宝）</a>
          <a class="btn btn-sm <?=$pfEnv === 'global' ? 'btn-primary' : 'btn-ghost'?>" href="/launch-center?tab=preflight&env=global">🌍 出海环境（GDPR / Stripe / 国际邮件）</a>
          <a class="btn btn-sm <?=$pfEnv === 'all' ? 'btn-primary' : 'btn-ghost'?>" href="/launch-center?tab=preflight&env=all">🧭 双环境一起看</a>
        </div>
      </div>

      <?php if (!is_array($pfLast) || $pfLast === []): ?>
        <div class="card" style="margin-top:14px">
          <h3 style="margin:0 0 6px">尚未运行<?=$pfEnv === 'cn' ? '国内' : ($pfEnv === 'global' ? '出海' : '双环境')?>体检</h3>
          <p class="sub" style="margin:0">点击上方「运行体检」按钮，系统会读取当前站点 / 邮件 / 支付 / 合规配置并逐项给出红黄绿灯与修复步骤。</p>
        </div>
      <?php else: ?>
        <?php
        $renderChecks = static function (array $run): void {
            $sum = is_array($run['summary'] ?? null) ? $run['summary'] : ['green' => 0, 'yellow' => 0, 'red' => 0, 'total' => 0];
            ?>
            <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;margin-bottom:10px">
              <span class="badge badge-green">绿灯 <?=(int)($sum['green'] ?? 0)?></span>
              <span class="badge badge-yellow">黄灯 <?=(int)($sum['yellow'] ?? 0)?></span>
              <span class="badge badge-red">红灯 <?=(int)($sum['red'] ?? 0)?></span>
              <span class="lc-sub">体检时间：<?=h((string)($run['checked_at'] ?? ''))?></span>
            </div>
            <div class="lc-checks">
              <?php foreach ((array)($run['checks'] ?? []) as $ck): if (!is_array($ck)) continue;
                $st = (string)($ck['status'] ?? 'red');
                $icon = $st === 'green' ? '✓' : ($st === 'yellow' ? '!' : '✗');
                $bClass = $st === 'green' ? 'badge-green' : ($st === 'yellow' ? 'badge-yellow' : 'badge-red');
              ?>
              <div class="lc-check lc-check-<?=h($st)?>">
                <div style="display:flex;justify-content:space-between;gap:8px;align-items:flex-start">
                  <strong><?=h((string)($ck['label'] ?? ''))?></strong>
                  <span class="badge <?=$bClass?>"><?=$icon?> <?=$st === 'green' ? '通过' : ($st === 'yellow' ? '待完善' : '需修复')?></span>
                </div>
                <div class="lc-sub" style="margin-top:4px"><?=h((string)($ck['detail'] ?? ''))?></div>
                <?php if (is_array($ck['fix'] ?? null)): $fx = $ck['fix']; ?>
                <div class="lc-fix">
                  <strong>🛠 <?=h((string)($fx['title'] ?? '一步修复'))?></strong>
                  <ol>
                    <?php foreach ((array)($fx['steps'] ?? []) as $step): ?>
                    <li><?=h((string)$step)?></li>
                    <?php endforeach; ?>
                  </ol>
                  <?php if (!empty($fx['href'])): ?>
                  <a class="btn btn-primary btn-sm" href="<?=h((string)$fx['href'])?>"><?=h((string)($fx['action'] ?? '去修复'))?> →</a>
                  <?php endif; ?>
                </div>
                <?php endif; ?>
              </div>
              <?php endforeach; ?>
            </div>
            <?php
        };
        if ($pfEnv === 'all' && is_array($pfLast['envs'] ?? null)) {
            foreach ($pfLast['envs'] as $ek => $er) {
                if (!is_array($er)) continue;
                echo '<div class="card" style="margin-top:14px"><h3 style="margin:0 0 8px">' . ($ek === 'cn' ? '🇨🇳 国内环境' : '🌍 出海环境') . '</h3>';
                $renderChecks($er);
                echo '</div>';
            }
        } else {
            echo '<div class="card" style="margin-top:14px"><h3 style="margin:0 0 8px">' . h((string)($pfLast['label'] ?? '体检结果')) . '</h3>';
            $renderChecks($pfLast);
            echo '</div>';
        }
        ?>
      <?php endif; ?>

    <?php elseif ($tab === 'funnel'): ?>
      <div class="card">
        <div style="display:flex;justify-content:space-between;gap:10px;flex-wrap:wrap;align-items:center">
          <div>
            <h2 style="margin:0">受邀用户激活漏斗</h2>
            <p class="sub" style="margin-top:4px">注册激活 → 5 分钟首个产出 → 接通外部 Agent/MCP → 产生真实访客/线索 → 产生首笔订单 → D7/D30 留存。演示数据（is_demo）已排除，事件同步写入 inFlow events 表。</p>
          </div>
          <form method="post" style="display:inline">
            <?=csrf_field()?>
            <input type="hidden" name="act" value="funnel_report">
            <input type="hidden" name="tab" value="funnel">
            <button type="submit" class="btn btn-primary btn-sm">🧾 生成本周周报</button>
          </form>
        </div>
      </div>

      <div class="lc-stages" style="margin-top:14px">
        <?php foreach ((array)$funnel['stages'] as $s):
          $ratePct = max(0, min(100, ((float)$s['rate']) * 100));
        ?>
        <div class="lc-stage">
          <div class="lc-sub"><?=h((string)$s['label'])?></div>
          <div class="lc-stage-num"><?=(int)$s['count']?></div>
          <div class="lc-bar"><i style="width:<?=number_format($ratePct, 1, '.', '')?>%"></i></div>
          <div class="lc-sub">转化 <?=number_format($ratePct, 1)?>%<?php if (!empty($s['eligible']) && in_array($s['id'], ['retained_d7', 'retained_d30'], true)): ?>（可评估 <?=(int)$s['eligible']?>）<?php endif; ?></div>
          <?php if (!empty($s['dropoff']) && $s['id'] !== 'activated'): ?>
          <div class="lc-sub" style="color:var(--danger)">流失 <?=(int)$s['dropoff']?>（<?=number_format(((float)$s['dropoff_rate']) * 100, 1)?>%）</div>
          <?php endif; ?>
        </div>
        <?php endforeach; ?>
      </div>

      <?php if (!empty($funnel['dropoffs'])): ?>
      <div class="card" style="margin-top:14px">
        <h3 style="margin:0 0 8px">🔎 流失诊断与下一步优化</h3>
        <?php foreach ((array)$funnel['dropoffs'] as $d): if (!is_array($d)) continue; ?>
        <div class="lc-fix" style="margin-top:8px">
          <strong><?=h((string)($d['label'] ?? ''))?></strong> 流失 <strong><?=(int)($d['count'] ?? 0)?></strong> 个（<?=number_format(((float)($d['rate'] ?? 0)) * 100, 1)?>%）
          <div class="lc-sub" style="margin-top:4px"><?=h((string)($d['action'] ?? ''))?></div>
        </div>
        <?php endforeach; ?>
      </div>
      <?php endif; ?>

      <div class="card" style="margin-top:14px">
        <h3 style="margin:0 0 8px">按人群包拆分</h3>
        <?php if (empty($funnel['personas'])): ?>
          <p class="sub">暂无工作空间数据。</p>
        <?php else: ?>
        <div class="lc-table-wrap">
          <table>
            <thead><tr><th>人群包</th><th>总数</th><th>激活</th><th>首产出</th><th>接 Agent</th><th>访客/线索</th><th>首单</th><th>D7</th><th>D30</th></tr></thead>
            <tbody>
            <?php foreach ((array)$funnel['personas'] as $pack => $c):
              $packInfo = persona_pack_get((string)$pack);
              $packName = is_array($packInfo) ? ((string)($packInfo['emoji'] ?? '') . ' ' . (string)($packInfo['name'] ?? $pack)) : (string)$pack;
            ?>
              <tr>
                <td><?=h($packName)?></td>
                <td><?=(int)($c['total'] ?? 0)?></td>
                <td><?=(int)($c['activated'] ?? 0)?></td>
                <td><?=(int)($c['first_output'] ?? 0)?></td>
                <td><?=(int)($c['agent_connected'] ?? 0)?></td>
                <td><?=(int)($c['audience_or_lead'] ?? 0)?></td>
                <td><?=(int)($c['first_order'] ?? 0)?></td>
                <td><?=(int)($c['retained_d7'] ?? 0)?></td>
                <td><?=(int)($c['retained_d30'] ?? 0)?></td>
              </tr>
            <?php endforeach; ?>
            </tbody>
          </table>
        </div>
        <?php endif; ?>
      </div>

      <div class="card" style="margin-top:14px">
        <h3 style="margin:0 0 8px">工作空间漏斗明细 <span class="badge badge-gray"><?=count((array)$funnel['workspaces'])?></span></h3>
        <?php if (empty($funnel['workspaces'])): ?>
          <p class="sub">还没有受邀工作空间。去「邀请与工作空间」生成邀请码，或使用 `bin/of invite create` 生成。</p>
        <?php else: ?>
        <div class="lc-table-wrap">
          <table>
            <thead><tr><th>工作空间</th><th>人群包</th><th>已完成阶段</th><th>下一步卡点</th><th>配额</th></tr></thead>
            <tbody>
            <?php foreach ((array)$funnel['workspaces'] as $w):
              if (!is_array($w)) continue;
              $stageDefs = launch_telemetry_stages();
              $doneKeys = is_array($w['stage_keys'] ?? null) ? $w['stage_keys'] : [];
            ?>
              <tr>
                <td><strong><?=h((string)($w['name'] ?? ''))?></strong><div class="lc-sub"><?=h((string)($w['owner_name'] ?? ''))?></div></td>
                <td><?=h((string)($w['persona_name'] ?? $w['persona_pack'] ?? ''))?></td>
                <td>
                  <?php if ($doneKeys === []): ?><span class="lc-sub">—</span><?php else: foreach ($doneKeys as $dk): ?>
                  <span class="badge badge-green" style="margin:1px"><?=h((string)($stageDefs[$dk]['short'] ?? $dk))?></span>
                  <?php endforeach; endif; ?>
                </td>
                <td><?php $ns = (string)($w['next_stage'] ?? ''); ?>
                  <?php if ($ns !== ''): ?><span class="badge badge-yellow"><?=h((string)($stageDefs[$ns]['label'] ?? $ns))?></span><div class="lc-sub" style="margin-top:4px"><?=h((string)($w['next_action'] ?? ''))?></div>
                  <?php else: ?><span class="badge badge-green">已闭环</span><?php endif; ?>
                </td>
                <td class="lc-sub">文章 <?=(int)($w['usage']['articles'] ?? 0)?>/<?=(int)($w['quota']['articles'] ?? 0)?><br>落地页 <?=(int)($w['usage']['landing_pages'] ?? 0)?>/<?=(int)($w['quota']['landing_pages'] ?? 0)?></td>
              </tr>
            <?php endforeach; ?>
            </tbody>
          </table>
        </div>
        <?php endif; ?>
      </div>

      <div class="card" style="margin-top:14px">
        <h3 style="margin:0 0 8px">历史周报 <span class="badge badge-gray"><?=count($reports)?></span></h3>
        <?php if ($reports === []): ?>
          <p class="sub">点击上方「生成本周周报」生成第一份公测激活漏斗周报（落盘 JSON + Markdown，含流失环节与优先优化建议）。</p>
        <?php else: ?>
          <div class="lc-table-wrap">
            <table>
              <thead><tr><th>周报</th><th>生成时间</th><th>激活 / 首产出 / 首单</th><th>首要流失</th><th>查看</th></tr></thead>
              <tbody>
              <?php foreach ($reports as $rp):
                $rs = is_array($rp['summary'] ?? null) ? $rp['summary'] : [];
              ?>
                <tr>
                  <td><strong><?=h((string)($rp['id'] ?? ''))?></strong></td>
                  <td class="lc-sub"><?=h((string)($rp['generated_at'] ?? ''))?></td>
                  <td><?=(int)($rs['activated'] ?? 0)?> / <?=(int)($rs['first_output'] ?? 0)?> / <?=(int)($rs['first_order'] ?? 0)?></td>
                  <td><?=h((string)($rs['top_dropoff'] ?? '—'))?></td>
                  <td><a class="btn btn-ghost btn-sm" href="/launch-center?tab=funnel&report=<?=rawurlencode((string)($rp['id'] ?? ''))?>">查看 Markdown</a></td>
                </tr>
              <?php endforeach; ?>
              </tbody>
            </table>
          </div>
          <?php if ($reportMd !== ''): ?>
          <div style="margin-top:12px">
            <div style="display:flex;justify-content:space-between;align-items:center;gap:8px;margin-bottom:6px">
              <strong><?=h($reportView)?></strong>
              <a class="btn btn-ghost btn-sm" href="/launch-center?tab=funnel">收起</a>
            </div>
            <div class="lc-md"><?=h($reportMd)?></div>
          </div>
          <?php endif; ?>
        <?php endif; ?>
      </div>
    <?php endif; ?>
  </div>
</div>
<script>
function lcCopy(id, btn) {
  var el = document.getElementById(id);
  if (!el) return;
  var text = (el.textContent || '').trim();
  function done() {
    var old = btn.textContent;
    btn.textContent = '✓ 已复制';
    setTimeout(function () { btn.textContent = old; }, 1600);
    if (window.fcToast) window.fcToast('邀请链接已复制', 'success');
  }
  if (navigator.clipboard && navigator.clipboard.writeText) {
    navigator.clipboard.writeText(text).then(done, function () {
      var ta = document.createElement('textarea');
      ta.value = text; document.body.appendChild(ta); ta.select();
      try { document.execCommand('copy'); } catch (e) {}
      document.body.removeChild(ta); done();
    });
  } else {
    var ta = document.createElement('textarea');
    ta.value = text; document.body.appendChild(ta); ta.select();
    try { document.execCommand('copy'); } catch (e) {}
    document.body.removeChild(ta); done();
  }
}
</script>
<?php admin_footer(); ?>
