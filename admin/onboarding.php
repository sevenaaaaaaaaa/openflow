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

$onboardFile = DATA_DIR . '/onboarding.json';
$onboard = json_read($onboardFile);

// 完成引导 → 直达 Studio 超级驾驶舱
if (isset($_GET['done'])) {
    $onboard['completed'] = true;
    $onboard['completed_at'] = date('Y-m-d H:i:s');
    json_write($onboardFile, $onboard);
    header('Location: /studio');
    exit;
}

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

admin_header('欢迎使用 OpenFlow Studio');
?>
<style>@media(max-width:768px){.ob-head{flex-direction:column;align-items:flex-start!important}}</style>
<div class="admin-layout">
  <?php admin_sidebar('onboarding'); ?>
  <div class="main">
    <div class="ob-head" style="display:flex;align-items:flex-end;justify-content:space-between;gap:12px;flex-wrap:wrap;margin-bottom:14px">
      <div>
        <h1 style="margin:0 0 4px">欢迎来到 OpenFlow Studio</h1>
        <p class="sub" style="margin:0">不用先研究全部菜单——直接说出你今天最想完成的一件事，在下方画布执行基础动作并保存为你的第一条 Flow；需要更进阶的配置随时进上方 TIPS 入口。</p>
      </div>
      <a class="btn btn-primary btn-sm" href="/onboarding?done=1">完成引导，进入 Studio 驾驶舱 →</a>
    </div>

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
