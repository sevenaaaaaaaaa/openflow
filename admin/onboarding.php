<?php
/**
 * 首次上手引导（V1 · Studio 意图→能力画布冷启动）
 *
 * 不再用僵化的 4 步配置表卡住用户：直接让用户说出自己当前最想做的 1 件事，
 * 在下方画布上一步步跑通基础动作并保存为第一条 Flow，随时可进入完整 Studio 或任意 TIPS 入口。
 */
require_once __DIR__ . '/config.php';
require_once dirname(__DIR__) . '/includes/intent-canvas-widget.php';
require_login();

$wsId = function_exists('workspace_current_id') ? workspace_current_id() : '';
$onboardFile = DATA_DIR . '/onboarding.json';
$onboard = json_read($onboardFile);

// 完成引导 → 直达 Studio 超级驾驶舱（V5：工作空间会话同步记录首产出 + 漏斗 first_output）
if (isset($_GET['done'])) {
    $nowIso = date('c');
    $onboard['completed'] = true;
    $onboard['completed_at'] = date('Y-m-d H:i:s');
    if (empty($onboard['first_win_done_at'])) $onboard['first_win_done_at'] = $nowIso;
    if ($wsId !== '') {
        $onboard['workspace_id'] = $wsId;
        if (!empty($onboard['first_win_steps']) && is_array($onboard['first_win_steps'])) {
            foreach ($onboard['first_win_steps'] as &$ofStep) {
                if (is_array($ofStep)) $ofStep['done'] = true;
            }
            unset($ofStep);
        }
    }
    json_write($onboardFile, $onboard);
    if ($wsId !== '') {
        try {
            $wsNow = workspace_get($wsId);
            if (is_array($wsNow) && empty($wsNow['first_output_at'])) {
                workspace_update($wsId, ['first_output_at' => $nowIso]);
            }
            if (!function_exists('launch_telemetry_track')) require_once dirname(__DIR__) . '/lib/LaunchTelemetry.php';
            launch_telemetry_track($wsId, 'first_output', ['source' => 'onboarding', 'first_win' => true]);
        } catch (\Throwable $e) {}
    }
    header('Location: /studio');
    exit;
}

// V5 邀请开通信封：人群包首胜步骤 / 演示数据 / 配额提示
$ofPack = null;
$ofDemo = [];
$ofWs = null;
$ofPackId = (string)($onboard['persona_pack'] ?? '');
if ($ofPackId !== '') {
    require_once dirname(__DIR__) . '/lib/PersonaPacks.php';
    $ofPack = persona_pack_get($ofPackId);
}
if ($wsId !== '') {
    $ofWs = workspace_get($wsId);
    $ofDemo = json_read(DATA_DIR . '/launch/demo.json');
}
$ofWelcome = isset($_GET['welcome']);

$settings = json_read(DATA_DIR . '/settings.json');
$payReady = false; $mailReady = false;
try {
    foreach (json_read(DATA_DIR . '/payment-channels.json') as $k => $v) {
        if ($k !== '_default' && !empty($v['enabled'])) { $payReady = true; break; }
    }
} catch (\Throwable $e) {}
try {
    foreach (json_read(DATA_DIR . '/mail-channels.json') as $k => $v) {
        if ($k !== '_default' && !empty($v['enabled'])) { $mailReady = true; break; }
    }
} catch (\Throwable $e) {}
$aiCfg = json_read(DATA_DIR . '/ai-config.json');
$aiReady = false;
foreach (($aiCfg['providers'] ?? []) as $p) {
    if (!empty($p['enabled']) && !empty($p['api_key'])) { $aiReady = true; break; }
}

$checks = [
    ['label' => '站点信息', 'done' => !empty($settings['site_name']), 'url' => '/settings'],
    ['label' => 'AI 模型',  'done' => $aiReady,                       'url' => '/ai-config'],
    ['label' => '邮件/支付','done' => $payReady || $mailReady,        'url' => '/commerce'],
    ['label' => '首篇内容', 'done' => count(get_articles()) > 0,      'url' => '/content-hub'],
];

$ofTitle = $ofPack ? ('欢迎启动「' . (string)$ofPack['name'] . '」5 分钟首胜') : '欢迎来到 OpenFlow Studio';
$ofSub = $ofPack
    ? ('已为你装配独立工作空间与演示数据：' . (string)$ofPack['tagline'] . '。照下面 5 分钟首胜步骤跑通第一条真实闭环；需要更进阶的配置随时进上方 TIPS 入口。')
    : '不用先研究全部菜单——直接说出你今天最想完成的一件事，在下方画布执行基础动作并保存为你的第一条 Flow；需要更进阶的配置随时进上方 TIPS 入口。';
admin_header($ofTitle);
?>
<style>
@media(max-width:768px){.ob-head{flex-direction:column;align-items:flex-start!important}}
.ob-pack{display:grid;grid-template-columns:repeat(auto-fit,minmax(230px,1fr));gap:10px}
.ob-step{display:block;padding:12px 14px;border:1px solid var(--border);border-radius:12px;background:var(--surface-2);text-decoration:none;color:inherit}
.ob-step:hover{border-color:var(--accent)}
.ob-step b{display:block;font-size:var(--fs-lg);margin-bottom:4px}
.ob-step span{display:block;font-size:var(--fs-md);color:var(--muted);line-height:1.55}
.ob-journey{display:flex;flex-wrap:wrap;gap:8px}
.ob-chip{display:inline-flex;align-items:center;gap:6px;padding:6px 10px;border-radius:999px;background:var(--surface);border:1px solid var(--border);font-size:var(--fs-md);color:inherit;text-decoration:none}
.ob-banner{display:flex;gap:12px;align-items:flex-start;flex-wrap:wrap;padding:12px 16px;border-radius:14px;border:1px solid var(--accent);background:var(--accent-soft);margin-bottom:14px}
</style>
<div class="admin-layout">
  <?php admin_sidebar('onboarding'); ?>
  <div class="main">
    <div class="ob-head" style="display:flex;align-items:flex-end;justify-content:space-between;gap:12px;flex-wrap:wrap;margin-bottom:14px">
      <div>
        <h1 style="margin:0 0 4px"><?=htmlspecialchars($ofTitle)?></h1>
        <p class="sub" style="margin:0"><?=htmlspecialchars($ofSub)?></p>
      </div>
      <a class="btn btn-primary btn-sm" href="/onboarding?done=1">完成引导，进入 Studio 驾驶舱 →</a>
    </div>

    <?php if ($ofWelcome && $wsId !== ''): ?>
    <div class="ob-banner">
      <div style="flex:1;min-width:220px">
        <strong>🎉 独立工作空间已就绪</strong>
        <div class="sub" style="margin-top:4px">数据目录与配额完全隔离，演示数据已标注 <code>is_demo</code>，不会进入你的真实经营漏斗。按要求跑完首胜步骤后，可在后台把演示内容替换为真实内容。</div>
      </div>
      <a class="btn btn-ghost btn-sm" href="/studio">跳过引导，先去 Studio →</a>
    </div>
    <?php endif; ?>

    <?php if ($ofPack): ?>
    <div class="card" style="margin-bottom:14px">
      <div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap;margin-bottom:10px">
        <span style="font-size:24px"><?=htmlspecialchars((string)$ofPack['emoji'])?></span>
        <div style="flex:1;min-width:200px">
          <strong style="font-size:var(--fs-xl)"><?=htmlspecialchars((string)$ofPack['name'])?></strong>
          <div class="sub" style="margin-top:2px"><?=htmlspecialchars((string)$ofPack['persona'])?> · <?=htmlspecialchars((string)$ofPack['summary'])?></div>
        </div>
        <?php if ($wsId !== ''): ?><span class="badge badge-green">独立工作空间</span><?php endif; ?>
        <?php if (!empty($onboard['invite_code'])): ?><span class="badge badge-gray">邀请码 <?=htmlspecialchars((string)$onboard['invite_code'])?></span><?php endif; ?>
      </div>
      <div class="sub" style="margin-bottom:10px">典型痛点：<?=htmlspecialchars((string)$ofPack['pain'])?></div>
      <div class="ob-pack">
        <?php foreach ((array)$ofPack['first_win'] as $ofI => $ofStep):
            if (!is_array($ofStep)) continue;
            $ofHref = (string)($ofStep['href'] ?? '/studio');
            $ofDone = is_array($onboard['first_win_steps'][$ofI] ?? null) ? !empty($onboard['first_win_steps'][$ofI]['done']) : false;
        ?>
        <a class="ob-step" href="<?=htmlspecialchars($ofHref)?>">
          <b><?=htmlspecialchars((string)($ofStep['label'] ?? ('步骤 ' . ($ofI + 1))))?> <?php if ($ofDone): ?><span class="badge badge-green">✓</span><?php endif; ?></b>
          <span><?=htmlspecialchars((string)($ofStep['hint'] ?? ''))?> →</span>
        </a>
        <?php endforeach; ?>
      </div>
      <div style="margin-top:12px">
        <div class="sub" style="margin-bottom:6px"><strong>完整商用闭环（Golden Journey）</strong></div>
        <div class="ob-journey">
          <?php foreach ((array)$ofPack['golden_journey'] as $ofJ): if (!is_array($ofJ)) continue; ?>
          <a class="ob-chip" href="<?=htmlspecialchars((string)($ofJ['route'] ?? '/studio'))?>">
            <b><?=htmlspecialchars((string)($ofJ['step'] ?? ''))?>.</b> <?=htmlspecialchars((string)($ofJ['title'] ?? ''))?>
            <span class="badge badge-gray"><?=htmlspecialchars((string)($ofJ['contract'] ?? ''))?></span>
          </a>
          <?php endforeach; ?>
        </div>
      </div>
      <div class="sub" style="margin-top:12px;line-height:1.8">
        已预置演示数据：<?= (int)($ofDemo['articles'] ?? 0) ?> 篇文章 · <?= (int)($ofDemo['leads'] ?? 0) ?> 条演示线索 · 1 个演示落地页<?= !empty($ofDemo['landing_page']['slug']) ? ('（' . htmlspecialchars((string)$ofDemo['landing_page']['slug']) . '）') : '' ?> · 1 笔演示订单（均不进入真实漏斗）。
        <?php if (is_array($ofWs) && !empty($ofWs['quota'])): ?>
        独立配额：<?= (int)($ofWs['quota']['articles'] ?? 0) ?> 文章 / <?= (int)($ofWs['quota']['landing_pages'] ?? 0) ?> 落地页 / <?= (int)($ofWs['quota']['contacts'] ?? 0) ?> 线索 / <?= (int)($ofWs['quota']['orders'] ?? 0) ?> 订单。
        <?php endif; ?>
      </div>
    </div>
    <?php endif; ?>

    <?php render_intent_canvas_widget([
        'scope'    => 'studio',
        'expanded' => true,
        'title'    => '✨ 告诉 Agent 你今天要干的第一件事（做落地页 / 建站 / 分发 / SEO / 邮件 / 数据监测 / 收款）',
    ]); ?>

    <div class="card">
      <div style="display:flex;align-items:center;justify-content:space-between;gap:10px;flex-wrap:wrap;margin-bottom:10px">
        <strong>⚙️ 可选基础环境体检（非阻塞，随时补齐）</strong>
        <a class="btn btn-ghost btn-sm" href="/onboarding?done=1">跳过并进入 Studio →</a>
      </div>
      <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(180px,1fr));gap:10px">
        <?php foreach ($checks as $ck): ?>
        <a href="<?=htmlspecialchars($ck['url'])?>" style="display:flex;justify-content:space-between;align-items:center;padding:11px 14px;border:1px solid var(--border);border-radius:10px;background:var(--surface-2);text-decoration:none;color:inherit">
          <span style="font-weight:700;font-size:13.5px"><?=htmlspecialchars($ck['label'])?></span>
          <span class="badge <?=$ck['done'] ? 'badge-green' : 'badge-gray'?>"><?=$ck['done'] ? '✓ 已就绪' : '去配置 →'?></span>
        </a>
        <?php endforeach; ?>
      </div>
    </div>
  </div>
</div>
<?php admin_footer(); ?>
