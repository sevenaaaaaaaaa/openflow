<?php
declare(strict_types=1);
/**
 * /partner —— 推广伙伴业绩与提现申请页（PayFlow Batch 3 商业收口原生前台）
 */
require_once __DIR__ . '/admin/config.php';
require_once __DIR__ . '/lib/PayFlowCommerce.php';

$partnerCode = preg_replace('/[^a-z0-9_-]/i', '', trim((string)($_GET['code'] ?? $_POST['partner_code'] ?? '')));
$msg = trim((string)($_GET['ok'] ?? ''));
$err = trim((string)($_GET['err'] ?? ''));

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $partnerCode !== '') {
    csrf_verify();
    $amt = (float)($_POST['amount'] ?? 0);
    $acc = trim((string)($_POST['payout_account'] ?? ''));
    $email = trim((string)($_POST['partner_email'] ?? ''));
    $r = pf_withdrawal_request($partnerCode, $amt, $acc, $email);
    if (!empty($r['ok'])) {
        header('Location: /partner?code=' . urlencode($partnerCode) . '&ok=' . urlencode('提现申请已提交（单号 ' . (string)$r['withdrawal_id'] . '），待管理员审核打款。'));
        exit;
    }
    header('Location: /partner?code=' . urlencode($partnerCode) . '&err=' . urlencode('申请失败：' . (string)($r['error'] ?? '余额不足或参数有误')));
    exit;
}

$summary = $partnerCode !== '' ? pf_partner_summary($partnerCode) : null;
$host = (string)($_SERVER['HTTP_HOST'] ?? 'nownexts.com');
$refLink = $partnerCode !== '' ? ('https://' . $host . '/?ref=' . urlencode($partnerCode)) : '';
?>
<!doctype html>
<html lang="zh-CN">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <title>推广伙伴业绩中心 | OpenFlow</title>
  <style>
    body{margin:0;font-family:system-ui,-apple-system,sans-serif;background:#f7f6f1;color:#111827;line-height:1.6}
    .wrap{max-width:960px;margin:0 auto;padding:36px 20px}
    .card{background:#fff;border:1px solid #e5e7eb;border-radius:14px;padding:22px;margin-bottom:16px}
    .kpis{display:grid;grid-template-columns:repeat(auto-fit,minmax(160px,1fr));gap:12px;margin-bottom:16px}
    .kpi{background:#fff;border:1px solid #e5e7eb;border-radius:12px;padding:16px}
    .kpi .lab{font-size:12px;color:#6b7280}.kpi .val{font-size:24px;font-weight:800;margin-top:4px}
    input,button{padding:10px 14px;border-radius:10px;border:1px solid #d1d5db;font-size:14px}
    button{background:#111827;color:#ddff0e;border:0;font-weight:700;cursor:pointer}
    table{width:100%;border-collapse:collapse;font-size:13px}
    th,td{padding:10px 8px;border-bottom:1px solid #eee;text-align:left}
    .ok{background:#ecfdf5;border:1px solid #a7f3d0;color:#065f46;padding:12px;border-radius:10px;margin-bottom:14px}
    .err{background:#fef2f2;border:1px solid #fecaca;color:#991b1b;padding:12px;border-radius:10px;margin-bottom:14px}
  </style>
</head>
<body>
<div class="wrap">
  <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:8px">
    <h1 style="margin:0">推广伙伴业绩中心 <code>/partner</code></h1>
    <a href="/" style="font-size:13px;color:#4b5563;text-decoration:none">← 返回首页</a>
  </div>
  <?php if ($msg): ?><div class="ok"><?=htmlspecialchars($msg)?></div><?php endif; ?>
  <?php if ($err): ?><div class="err"><?=htmlspecialchars($err)?></div><?php endif; ?>

  <div class="card">
    <form method="get" style="display:flex;gap:8px;flex-wrap:wrap">
      <input name="code" value="<?=htmlspecialchars($partnerCode)?>" placeholder="输入你的推广伙伴码（如 partner_alice）" required style="flex:1;min-width:220px">
      <button type="submit">查询业绩</button>
    </form>
    <?php if ($refLink !== ''): ?>
      <p style="margin:12px 0 0;font-size:13px;color:#4b5563">专属推广链接：<code><?=htmlspecialchars($refLink)?></code></p>
    <?php endif; ?>
  </div>

  <?php if (is_array($summary)): ?>
    <div class="kpis">
      <div class="kpi"><div class="lab">推荐成交单数</div><div class="val"><?=$summary['orders_count']?></div></div>
      <div class="kpi"><div class="lab">带来 GMV</div><div class="val">¥<?=number_format((float)$summary['total_gmv'], 2)?></div></div>
      <div class="kpi"><div class="lab">冻结中佣金（保护期）</div><div class="val">¥<?=number_format((float)$summary['frozen'], 2)?></div></div>
      <div class="kpi"><div class="lab">当前可提现</div><div class="val">¥<?=number_format((float)$summary['withdrawable'], 2)?></div></div>
      <div class="kpi"><div class="lab">累计已提现</div><div class="val">¥<?=number_format((float)$summary['withdrawn'], 2)?></div></div>
    </div>

    <div class="card">
      <h2 style="margin-top:0">发起提现申请</h2>
      <form method="post" style="display:flex;gap:8px;flex-wrap:wrap">
        <?=csrf_field()?>
        <input type="hidden" name="partner_code" value="<?=htmlspecialchars($partnerCode)?>">
        <input type="number" step="0.01" name="amount" placeholder="提现金额" max="<?=$summary['withdrawable']?>" required>
        <input name="payout_account" placeholder="支付宝 / 银行卡收款账号" required style="flex:1;min-width:200px">
        <input type="email" name="partner_email" placeholder="联系邮箱（可选）">
        <button type="submit">提交申请</button>
      </form>
    </div>

    <div class="card">
      <h2 style="margin-top:0">佣金明细</h2>
      <?php if (empty($summary['commissions'])): ?>
        <p style="color:#6b7280">暂无推广成交记录。</p>
      <?php else: ?>
        <table>
          <thead><tr><th>订单号</th><th>订单额</th><th>佣金</th><th>状态</th><th>解冻日期</th></tr></thead>
          <tbody>
            <?php foreach ($summary['commissions'] as $c): ?>
            <tr>
              <td><code><?=htmlspecialchars((string)$c['order_no'])?></code></td>
              <td>¥<?=number_format((float)$c['order_amount'], 2)?></td>
              <td>¥<?=number_format((float)$c['commission_amount'], 2)?></td>
              <td><strong><?=htmlspecialchars((string)$c['status'])?></strong></td>
              <td><?=htmlspecialchars(substr((string)$c['freeze_until'], 0, 10))?></td>
            </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      <?php endif; ?>
    </div>
  <?php endif; ?>
</div>
</body>
</html>
