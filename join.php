<?php
declare(strict_types=1);
/**
 * 邀请开通页（V5 · 公开页）
 *
 * 外部受邀者打开 /join.php?code=INV-OPC-XXXX：
 *   邀请码预览 → 填写称呼/邮箱/密码 → 30 秒创建隔离工作空间 → 装配人群包与演示数据 → 自动登录进入首胜引导。
 * 注意：先定义 OF_MAIN_DATA，保证即便当前浏览器已有其它 workspace 会话，也始终从主数据目录读取邀请码。
 */
define('OF_MAIN_DATA', true);
require_once __DIR__ . '/admin/config.php';
require_once __DIR__ . '/lib/InviteWorkspace.php';

$code = invite_normalize_code((string)($_GET['code'] ?? $_POST['code'] ?? ''));
$preview = $code !== ''
    ? invite_public_preview($code)
    : ['ok' => false, 'message' => '缺少邀请码，请通过邀请链接中的完整地址访问。'];

$error = '';
$form = [
    'name'           => trim((string)($_POST['name'] ?? '')),
    'email'          => trim((string)($_POST['email'] ?? '')),
    'workspace_name' => trim((string)($_POST['workspace_name'] ?? '')),
];

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    csrf_verify();
    if (empty($preview['ok'])) {
        $error = (string)($preview['message'] ?? '邀请码不可用');
    } else {
        $password = (string)($_POST['password'] ?? '');
        if ($form['name'] === '' || $form['email'] === '') {
            $error = '请填写你的称呼与邮箱。';
        } elseif (!filter_var($form['email'], FILTER_VALIDATE_EMAIL)) {
            $error = '邮箱格式不正确，请检查后重试。';
        } elseif (strlen($password) < 8) {
            $error = '密码至少需要 8 位。';
        } else {
            try {
                $res = invite_redeem($code, [
                    'name'           => $form['name'],
                    'email'          => $form['email'],
                    'password'       => $password,
                    'workspace_name' => $form['workspace_name'],
                ]);
            } catch (\Throwable $e) {
                $res = ['ok' => false, 'error' => 'server_error'];
            }
            if (!empty($res['ok'])) {
                $ws = is_array($res['workspace'] ?? null) ? $res['workspace'] : [];
                $wsId = (string)($ws['id'] ?? '');
                if (session_status() === PHP_SESSION_ACTIVE) session_regenerate_id(true);
                $_SESSION['admin_login'] = true;
                $_SESSION['admin_user'] = (string)($ws['owner_username'] ?? strtolower($form['email']));
                $_SESSION['admin_role'] = 'admin';
                $_SESSION['admin_name'] = (string)($ws['owner_name'] ?? $form['name']);
                $_SESSION['of_workspace_id'] = $wsId;
                $_SESSION['of_workspace_token'] = (string)($res['access_token'] ?? '');
                if (function_exists('workspace_touch')) workspace_touch($wsId);
                if (function_exists('audit')) {
                    try { audit('受邀开通工作空间', 'workspace', ['workspace_id' => $wsId, 'invite_code' => $code, 'persona' => (string)($ws['persona_pack'] ?? '')]); } catch (\Throwable $e) {}
                }
                setcookie('of_dev', '1', time() + 86400 * 30, '/', '', !empty($_SERVER['HTTPS']), false);
                header('Location: ' . (string)($res['redirect'] ?? '/onboarding?welcome=1'));
                exit;
            }
            $errorMap = [
                'invite_revoked'    => '该邀请码已被撤销。',
                'invite_expired'    => '该邀请码已过期，请联系邀请人重新生成。',
                'invite_exhausted'  => '该邀请码的使用次数已用完。',
                'invite_unavailable'=> '该邀请码当前不可用。',
                'invalid_invite_code' => '邀请码不存在，请核对后重试。',
                'missing_name_or_email' => '请填写你的称呼与邮箱。',
                'invalid_email'     => '邮箱格式不正确。',
                'password_too_short'=> '密码至少需要 8 位。',
                'unknown_persona_pack' => '邀请码绑定的人群包不存在，请联系邀请人。',
            ];
            $error = $errorMap[(string)($res['error'] ?? '')] ?? '开通失败，请稍后重试或联系邀请人。';
        }
    }
}

$siteName = '';
try {
    $st = json_read(OF_BASE_DATA_DIR . '/settings.json');
    $siteName = trim((string)($st['site_name'] ?? ''));
} catch (\Throwable $e) {}
if ($siteName === '') $siteName = 'OpenFlow';
?><!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>受邀开通 · <?=h($siteName)?></title>
<meta name="robots" content="noindex,nofollow">
<style>
*{box-sizing:border-box}
body{margin:0;font-family:-apple-system,BlinkMacSystemFont,"PingFang SC","Segoe UI",system-ui,sans-serif;background:#f4f3e9;color:#1a1625;line-height:1.6}
.j-wrap{min-height:100vh;display:grid;place-items:center;padding:28px 16px}
.j-card{width:100%;max-width:760px;background:#fff;border:1px solid #e6e2d6;border-radius:22px;box-shadow:0 24px 60px -24px rgba(30,25,50,.25);padding:30px 32px}
.j-brand{display:flex;align-items:center;gap:10px;margin-bottom:18px}
.j-logo{width:38px;height:38px;border-radius:11px;background:#1e1e1e;color:#ddff0e;display:grid;place-items:center;font-weight:800;font-size:18px}
.j-brand-name{font-weight:700;font-size:15px}
.j-brand-sub{font-size:12px;color:#6b6580}
.j-title{margin:0 0 6px;font-size:26px;line-height:1.3;letter-spacing:-.01em}
.j-sub{margin:0 0 18px;color:#6b6580;font-size:14px}
.j-badge{display:inline-flex;align-items:center;gap:6px;padding:3px 10px;border-radius:999px;background:#eef2ff;color:#3b47a8;font-size:12px;font-weight:600}
.j-pack{background:#f7f6f0;border:1px solid #e6e2d6;border-radius:16px;padding:16px 18px;margin-bottom:18px}
.j-pack-head{display:flex;align-items:flex-start;gap:10px;margin-bottom:8px}
.j-emoji{font-size:30px;line-height:1}
.j-pack-name{font-weight:800;font-size:17px}
.j-pack-desc{color:#6b6580;font-size:13px;margin:0 0 10px}
.j-steps{display:grid;grid-template-columns:repeat(auto-fit,minmax(210px,1fr));gap:8px;margin:0;padding:0;list-style:none}
.j-step{background:#fff;border:1px solid #e6e2d6;border-radius:11px;padding:9px 11px;font-size:12.5px}
.j-step b{display:block;font-size:13px;margin-bottom:2px}
.j-step span{color:#6b6580}
.j-meta{display:flex;flex-wrap:wrap;gap:8px;margin-top:10px;font-size:12px;color:#6b6580}
.j-form{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:12px}
.j-field{display:flex;flex-direction:column;gap:5px}
.j-field-full{grid-column:1/-1}
.j-label{font-size:12.5px;font-weight:600;color:#3a3650}
.j-input{padding:10px 12px;border:1px solid #d9d4c6;border-radius:10px;font-size:14px;background:#fff;color:#1a1625;outline:none}
.j-input:focus{border-color:#3b47a8;box-shadow:0 0 0 3px rgba(59,71,168,.12)}
.j-hint{font-size:11.5px;color:#7b758e}
.j-btn{grid-column:1/-1;display:inline-flex;justify-content:center;align-items:center;gap:8px;padding:12px 18px;border:none;border-radius:12px;background:#1e1e1e;color:#ddff0e;font-size:15px;font-weight:800;cursor:pointer}
.j-btn:hover{opacity:.92}
.j-err{grid-column:1/-1;padding:10px 12px;border-radius:10px;background:#fdecec;border:1px solid #f3b4b4;color:#a12121;font-size:13px}
.j-note{grid-column:1/-1;font-size:12px;color:#7b758e;margin-top:2px}
.j-foot{margin-top:18px;padding-top:14px;border-top:1px solid #ece8dc;display:flex;justify-content:space-between;gap:10px;flex-wrap:wrap;font-size:12px;color:#7b758e}
.j-link{color:#3b47a8;text-decoration:none;font-weight:600}
.j-empty{text-align:center;padding:16px 4px 6px}
.j-empty-icon{font-size:42px;margin-bottom:8px}
@media (max-width:640px){.j-card{padding:22px 18px}.j-form{grid-template-columns:1fr}.j-title{font-size:22px}}
</style>
</head>
<body>
<div class="j-wrap">
  <div class="j-card">
    <div class="j-brand">
      <div class="j-logo">OF</div>
      <div>
        <div class="j-brand-name"><?=h($siteName)?> · 邀请开通</div>
        <div class="j-brand-sub">30 秒创建独立工作空间 · 自动装配人群包与演示数据</div>
      </div>
    </div>

    <?php if (empty($preview['ok'])): ?>
      <div class="j-empty">
        <div class="j-empty-icon">🔒</div>
        <h1 class="j-title">邀请链接不可用</h1>
        <p class="j-sub"><?=h((string)($preview['message'] ?? '邀请码不存在或已失效，请联系邀请人重新生成。'))?></p>
        <p class="j-sub"><a class="j-link" href="/login">已有账号？去登录 →</a></p>
      </div>
    <?php else: ?>
      <span class="j-badge">🎟 邀请码 <?=h((string)$preview['code'])?></span>
      <h1 class="j-title" style="margin-top:12px"><?=h((string)$preview['persona_emoji'])?> 加入「<?=h((string)$preview['persona_name'])?>」</h1>
      <p class="j-sub"><?=h((string)$preview['persona_tagline'])?></p>

      <div class="j-pack">
        <div class="j-pack-head">
          <div class="j-emoji"><?=h((string)$preview['persona_emoji'])?></div>
          <div>
            <div class="j-pack-name"><?=h((string)$preview['persona_name'])?></div>
            <div class="j-pack-desc"><?=h((string)$preview['summary'])?></div>
          </div>
        </div>
        <ul class="j-steps">
          <?php foreach ((array)$preview['first_win'] as $fw): if (!is_array($fw)) continue; ?>
          <li class="j-step">
            <b><?=h((string)($fw['label'] ?? ''))?></b>
            <span><?=h((string)($fw['hint'] ?? ''))?></span>
          </li>
          <?php endforeach; ?>
        </ul>
        <div class="j-meta">
          <span>✨ 开通即送你：独立数据目录 + 3 篇演示内容 + 1 个落地页 + 2 条演示线索</span>
          <?php if (!empty($preview['remaining_uses'])): ?><span>剩余名额 <?=(int)$preview['remaining_uses']?></span><?php endif; ?>
          <?php if (!empty($preview['workspace_days'])): ?><span>独立空间有效期 <?=(int)$preview['workspace_days']?> 天（可后台续期）</span><?php endif; ?>
        </div>
      </div>

      <form class="j-form" method="post" action="/join.php?code=<?=rawurlencode($code)?>">
        <?=csrf_field()?>
        <input type="hidden" name="code" value="<?=h($code)?>">
        <?php if ($error !== ''): ?><div class="j-err"><?=h($error)?></div><?php endif; ?>
        <div class="j-field">
          <label class="j-label" for="jName">你的称呼</label>
          <input class="j-input" id="jName" name="name" type="text" required maxlength="40" value="<?=h($form['name'])?>" placeholder="如：林一">
        </div>
        <div class="j-field">
          <label class="j-label" for="jEmail">登录邮箱</label>
          <input class="j-input" id="jEmail" name="email" type="email" required maxlength="120" value="<?=h($form['email'])?>" placeholder="you@company.com">
        </div>
        <div class="j-field j-field-full">
          <label class="j-label" for="jWs">工作空间名称（可选）</label>
          <input class="j-input" id="jWs" name="workspace_name" type="text" maxlength="60" value="<?=h($form['workspace_name'])?>" placeholder="不填则默认「你的称呼 的工作空间」">
        </div>
        <div class="j-field j-field-full">
          <label class="j-label" for="jPwd">设置登录密码</label>
          <input class="j-input" id="jPwd" name="password" type="password" required minlength="8" autocomplete="new-password" placeholder="至少 8 位">
          <span class="j-hint">密码只保存在你的隔离工作空间内；之后可在 /login 用邮箱 + 密码登录。</span>
        </div>
        <button class="j-btn" type="submit">30 秒开通我的工作空间 →</button>
        <div class="j-note">开通后将自动登录并进入「5 分钟首胜」引导；你的数据与其它客户完全隔离，独立配额。</div>
      </form>
    <?php endif; ?>

    <div class="j-foot">
      <span>© <?=date('Y')?> <?=h($siteName)?> · 开务 OpenFlow</span>
      <span><a class="j-link" href="/login">已有账号登录 →</a></span>
    </div>
  </div>
</div>
</body>
</html>
