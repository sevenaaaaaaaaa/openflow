<?php
declare(strict_types=1);
/**
 * V5 公测落地扩展能力契约测试
 *
 * 覆盖（基于 DEMO-ACCESS / TASKS 阶段 A / ROADMAP 既有规划继续补齐）：
 *   - 工作空间生命周期：开通有效期 workspace_days / 到期校验失效 / 续期 / 手动暂停 / 归档 tar.gz / 到期巡检（宽限 7 天）
 *   - 邀请邮件：内容预览 / 透明投递入发件箱 / 重发统计 / 缺失邮箱与撤销错误
 *   - 操作审计：邀请、兑换、续期、到期暂停、归档等落盘 0600
 *   - 周报自动生成：无工作空间跳过 / 每周幂等 / 跨周再生成
 *   - 体检可选增强项：微信生态与 R2/CDN 黄灯不阻断、缺参提示不泄露密钥
 *   - 支付成功欢迎/交付邮件：真实订单入发件箱、演示订单跳过
 *   - CLI：bin/of invite list / create / send / renew / audit / report
 */
require_once __DIR__ . '/persona_e2e_helpers.php';

$boot = e2e_boot('ext');
$root = $boot['root'];
$data = $boot['data'];
$upload = $boot['upload'];
require_once $root . '/lib/LaunchPreflight.php';
require_once $root . '/lib/PayFlowCommerce.php';
echo "=== V5 公测落地扩展能力契约测试 ===\n";

/* ───────────────────────── 1. 自动周报（无工作空间先跳过） ───────────────────────── */
$autoEmpty = launch_weekly_report_auto(time());
e2e_ok(!empty($autoEmpty['ok']) && !empty($autoEmpty['skipped']) && ($autoEmpty['reason'] ?? '') === 'no_workspaces', '无工作空间时自动周报跳过（no_workspaces）');
e2e_ok(!is_file(invite_launch_dir() . '/reports/.auto-week'), '跳过时不写自动周报标记');

/* ───────────────────────── 2. 邀请有效期与邀请邮件 ───────────────────────── */
$inv7 = invite_create(['persona_pack' => 'opc', 'label' => '7d Ext', 'email' => 'owner7@ext.test', 'workspace_days' => 7, 'created_by' => 'tester']);
$code7 = (string)($inv7['invite']['code'] ?? '');
e2e_ok(!empty($inv7['ok']) && (int)($inv7['invite']['workspace_days'] ?? 0) === 7, '邀请码可设置开通后空间有效期 workspace_days=7');
$prev7 = invite_public_preview($code7);
e2e_ok(($prev7['workspace_days'] ?? -1) === 7, '公开加入页预览展示工作空间有效期 7 天');

$invDef = invite_create(['persona_pack' => 'creator', 'email' => 'default@ext.test']);
e2e_ok((int)($invDef['invite']['workspace_days'] ?? 0) === 30, '新建邀请码默认开通后 30 天有效期');
$invForever = invite_create(['persona_pack' => 'smb', 'workspace_days' => 0]);
e2e_ok(array_key_exists('workspace_days', (array)($invForever['invite'] ?? [])) && (int)($invForever['invite']['workspace_days'] ?? -1) === 0 && (invite_public_preview((string)($invForever['invite']['code'] ?? ''))['workspace_days'] ?? -1) === 0, 'workspace_days=0 表示永久有效');

$mailPrev = invite_email_preview($code7);
e2e_ok(!empty($mailPrev['ok']) && ($mailPrev['to'] ?? '') === 'owner7@ext.test' && str_contains((string)($mailPrev['subject'] ?? ''), 'OPC') && str_contains((string)($mailPrev['html'] ?? ''), '/join.php?code=' . rawurlencode($code7)) && str_contains((string)($mailPrev['text'] ?? ''), '7 天'), '邀请邮件预览含收件人 / 主题 / 开通链接 / 7 天空间有效期');

$sendNoEmail = invite_create(['persona_pack' => 'b2b', 'label' => 'No email']);
$sendNoEmailRes = invite_send_email((string)($sendNoEmail['invite']['code'] ?? ''));
e2e_ok(empty($sendNoEmailRes['ok']) && ($sendNoEmailRes['error'] ?? '') === 'missing_invite_email', '未绑定邮箱的邀请码发送邮件返回 missing_invite_email');
$revokedInv = invite_create(['persona_pack' => 'b2b', 'email' => 'revoked@ext.test']);
$revokedCode = (string)($revokedInv['invite']['code'] ?? '');
invite_revoke($revokedCode);
$sendRevoked = invite_send_email($revokedCode);
e2e_ok(empty($sendRevoked['ok']) && ($sendRevoked['error'] ?? '') === 'invite_revoked', '已撤销邀请码发送邮件返回 invite_revoked');
$sendMissing = invite_send_email('INV-OPC-NOPE');
e2e_ok(empty($sendMissing['ok']) && ($sendMissing['error'] ?? '') === 'invalid_invite_code', '不存在的邀请码发送邮件返回 invalid_invite_code');

$sent1 = invite_send_email($code7, ['actor' => 'tester']);
$invAfterSend = invite_get($code7);
$outboxFile = $data . '/mail-outbox.json';
$outbox = json_read($outboxFile);
$outInvite = null;
foreach ($outbox as $ob) {
    if (is_array($ob) && ($ob['meta']['type'] ?? '') === 'invite' && ($ob['meta']['invite_code'] ?? '') === $code7) { $outInvite = $ob; break; }
}
e2e_ok(!empty($sent1['ok']) && ($sent1['to'] ?? '') === 'owner7@ext.test' && ($sent1['delivery_mode'] ?? '') === 'outbox_queued' && is_array($outInvite) && str_contains((string)($outInvite['subject'] ?? ''), 'OPC'), '邀请邮件经透明投递写入发件箱 mail-outbox.json');
e2e_ok(($invAfterSend['email_status'] ?? '') === 'outbox_queued' && (int)($invAfterSend['email_sent_count'] ?? 0) === 1 && !empty($invAfterSend['email_sent_at']) && !empty($invAfterSend['email_last_sent_at']), '邀请记录写回 email_status / 发送次数 / 首次与最近发送时间');

$captured = [];
$sent2 = invite_send_email($code7, [
    'actor' => 'tester',
    'deliver' => static function (string $to, string $subject, string $html) use (&$captured): bool {
        $captured = ['to' => $to, 'subject' => $subject, 'html' => $html];
        return true;
    },
]);
$invAfterResend = invite_get($code7);
e2e_ok(!empty($sent2['ok']) && ($sent2['delivery_mode'] ?? '') === 'mail_sent' && !empty($sent2['delivered']) && ($captured['to'] ?? '') === 'owner7@ext.test' && str_contains((string)($captured['html'] ?? ''), '/join.php?code='), '可注入投递器重发邀请邮件（真实发送模式 mail_sent）');
e2e_ok((int)($invAfterResend['email_sent_count'] ?? 0) === 2 && ($invAfterResend['email_status'] ?? '') === 'mail_sent' && !empty($invAfterResend['email_sent_at']), '重发后累计发送次数 +1 且状态更新');

/* ───────────────────────── 3. 工作空间到期 / 续期 / 手动暂停 / 审计 ───────────────────────── */
$password7 = 'ExtOwner#2026';
$redeem7 = invite_redeem($code7, ['name' => 'Ext Owner', 'email' => 'owner7@ext.test', 'password' => $password7, 'workspace_name' => 'Ext 7d Space']);
$wsId = (string)($redeem7['workspace']['id'] ?? '');
$wsToken = (string)($redeem7['access_token'] ?? '');
$wsManifest = workspace_get($wsId);
$expTs = strtotime((string)($wsManifest['expires_at'] ?? ''));
e2e_ok(!empty($redeem7['ok']) && $wsId !== '' && $expTs > time() + 6 * 86400 && $expTs < time() + 8 * 86400 && ($wsManifest['plan'] ?? '') === 'invite_beta', '兑换按邀请码 workspace_days 设置到期时间（7 天）与 plan');
$summary7 = workspace_public_summary((array)$wsManifest);
e2e_ok(($summary7['status_effective'] ?? '') === 'active' && ($summary7['expires_at'] ?? '') === (string)($wsManifest['expires_at'] ?? ''), '公开摘要返回有效状态与到期时间');

$expiredPatch = workspace_update($wsId, ['expires_at' => date('c', time() - 3600)]);
$wsExpired = workspace_get($wsId);
$permAfterUpdate = substr(sprintf('%o', (int)@fileperms(workspace_manifest_file($wsId))), -3);
e2e_ok(!empty($expiredPatch['ok']) && workspace_effective_status((array)$wsExpired) === 'expired' && (workspace_public_summary((array)$wsExpired)['status_effective'] ?? '') === 'expired', '到期时间早于当前时间时有效状态为 expired');
e2e_ok($permAfterUpdate === '600', '更新到期时间后 workspace.json 权限仍为 0600');
e2e_ok(workspace_bootstrap_lookup($wsId, $wsToken) === null && workspace_validate_session($wsId, $wsToken) === null, '到期工作空间的启动校验与会话校验均失效');
e2e_ok(workspace_authenticate_owner('owner7@ext.test', $password7) === null, '到期工作空间主人无法登录');
$quotaCanExp = workspace_quota_can($wsId, 'articles');
$quotaConsumeExp = workspace_quota_consume($wsId, 'articles');
e2e_ok(($quotaCanExp['error'] ?? '') === 'workspace_expired' && ($quotaConsumeExp['error'] ?? '') === 'workspace_expired' && (int)(workspace_get($wsId)['usage']['articles'] ?? -1) === 0, '到期工作空间配额查询与占用均返回 workspace_expired 且不扣减额度');

$renewed = workspace_renew($wsId, 30, 'tester');
$wsRenewed = workspace_get($wsId);
$renewTs = strtotime((string)($wsRenewed['expires_at'] ?? ''));
e2e_ok(!empty($renewed['ok']) && workspace_effective_status((array)$wsRenewed) === 'active' && $renewTs > time() + 29 * 86400, '续期 30 天后恢复有效并顺延到期时间');
e2e_ok(workspace_bootstrap_lookup($wsId, $wsToken) !== null && workspace_validate_session($wsId, $wsToken) !== null && workspace_authenticate_owner('owner7@ext.test', $password7) !== null, '续期后会话校验与主人登录恢复');
e2e_ok(!empty(workspace_quota_consume($wsId, 'articles')['ok']) && (int)(workspace_get($wsId)['usage']['articles'] ?? 0) === 1, '续期后配额占用恢复可用');

$renewPermanent = workspace_renew($wsId, 0, 'tester');
e2e_ok(!empty($renewPermanent['ok']) && (string)(workspace_get($wsId)['expires_at'] ?? 'x') === '', '续期 days<=0 清除到期时间（永久有效）');

$manualSusp = workspace_set_status($wsId, 'suspended');
$wsSusp = workspace_get($wsId);
e2e_ok(!empty($manualSusp['ok']) && workspace_effective_status((array)$wsSusp) === 'suspended' && ($wsSusp['meta']['suspend_reason'] ?? '') === 'manual', '人工暂停标记 suspend_reason=manual');
e2e_ok((workspace_quota_can($wsId, 'articles')['error'] ?? '') === 'workspace_inactive', '暂停工作空间配额返回 workspace_inactive');
$renewManual = workspace_renew($wsId, 30, 'tester');
e2e_ok(!empty($renewManual['ok']) && (string)(workspace_get($wsId)['status'] ?? '') === 'suspended', '人工暂停的工作空间续期不会擅自恢复为 active');
workspace_set_status($wsId, 'active');
e2e_ok(workspace_effective_status((array)workspace_get($wsId)) === 'active', '人工恢复 active 后有效状态恢复');

$auditFile = workspace_base_data_dir() . '/launch/workspace-audit.json';
$audit = workspace_audit_recent(50);
$auditActions = array_column($audit, 'action');
$auditPerm = is_file($auditFile) ? substr(sprintf('%o', (int)@fileperms($auditFile)), -3) : '';
e2e_ok(in_array('invite_create', $auditActions, true) && in_array('invite_redeem', $auditActions, true) && in_array('invite_send_email', $auditActions, true) && in_array('invite_revoke', $auditActions, true) && in_array('workspace_renew', $auditActions, true), '审计日志记录邀请生成 / 邮件发送 / 撤销 / 兑换 / 续期');
e2e_ok($auditPerm === '600' && str_contains(implode(' ', $auditActions), 'workspace_renew'), '审计日志权限 0600 且可检索');
$renewEntry = null;
foreach ($audit as $ae) {
    if (($ae['action'] ?? '') === 'workspace_renew' && ($ae['workspace_id'] ?? '') === $wsId && ($ae['actor'] ?? '') === 'tester') { $renewEntry = $ae; break; }
}
e2e_ok(is_array($renewEntry) && (int)($renewEntry['meta']['days'] ?? -1) === 30, '审计条目携带操作者与续期天数');

/* ───────────────────────── 4. 到期巡检（暂停 → 宽限 7 天 → 归档） ───────────────────────── */
$mkSweepWs = static function (string $slug, string $expiresAt): string {
    $res = workspace_create([
        'name' => 'Sweep ' . $slug,
        'slug' => $slug,
        'owner_email' => $slug . '@sweep.test',
        'owner_name' => 'Sweep Owner',
        'owner_username' => $slug . '@sweep.test',
        'owner_password_hash' => 'not-used-in-sweep',
        'persona_pack' => 'opc',
        'expires_at' => $expiresAt,
    ]);
    $tdir = (string)($res['tenant_dir'] ?? '');
    if ($tdir !== '') @file_put_contents($tdir . '/probe.txt', 'sweep-probe');
    return (string)($res['workspace']['id'] ?? '');
};
$wsSoon = $mkSweepWs('sweep-soon', date('c', time() - 60));
$wsOld = $mkSweepWs('sweep-old', date('c', time() - 10 * 86400));
$wsNoArch = $mkSweepWs('sweep-noarch', date('c', time() - 10 * 86400));
$wsManual = $mkSweepWs('sweep-manual', date('c', time() - 10 * 86400));
$wsLive = $mkSweepWs('sweep-live', date('c', time() + 30 * 86400));
workspace_set_status($wsManual, 'suspended');

$sweepNoArchive = workspace_sweep_lifecycle(time(), 7, false);
e2e_ok(!empty($wsSoon) && in_array($wsSoon, (array)($sweepNoArchive['suspended'] ?? []), true) && in_array($wsOld, (array)($sweepNoArchive['suspended'] ?? []), true) && in_array($wsNoArch, (array)($sweepNoArchive['suspended'] ?? []), true) && (array)($sweepNoArchive['archived'] ?? []) === [], 'autoArchive=false 时到期巡检只暂停到期工作空间、不归档');
$wsSoonAfter = workspace_get($wsSoon);
e2e_ok(workspace_effective_status((array)$wsSoonAfter) === 'suspended' && ($wsSoonAfter['meta']['suspend_reason'] ?? '') === 'expired' && ($wsSoonAfter['status'] ?? '') === 'suspended', '到期工作空间被暂停并标记 suspend_reason=expired');
e2e_ok(is_dir(workspace_dir($wsSoon)) && is_dir(workspace_dir($wsOld)), '暂停阶段保留工作空间目录以便续期');

$wsOld2 = $mkSweepWs('sweep-old2', date('c', time() - 10 * 86400));
$sweepArchive = workspace_sweep_lifecycle(time(), 7, true);
$archivedIds = (array)($sweepArchive['archived'] ?? []);
e2e_ok(in_array($wsOld, $archivedIds, true) && in_array($wsOld2, $archivedIds, true) && in_array($wsNoArch, $archivedIds, true), '超过 7 天宽限期的工作空间（含已到期暂停与仍 active 的过期空间）自动归档');
e2e_ok(workspace_get($wsOld) === null && !is_dir(workspace_dir($wsOld)) && workspace_get($wsOld2) === null && !is_dir(workspace_dir($wsOld2)), '归档后移除租户目录与清单，无法再访问');
e2e_ok(workspace_get($wsSoon) !== null && is_dir(workspace_dir($wsSoon)), '仍在宽限期内的到期工作空间保持暂停可续期，不被归档');
e2e_ok((string)(workspace_get($wsManual)['status'] ?? '') === 'suspended' && is_dir(workspace_dir($wsManual)), '人工暂停的工作空间不会被巡检自动归档');
e2e_ok((string)(workspace_get($wsLive)['status'] ?? '') === 'active' && workspace_effective_status((array)workspace_get($wsLive)) === 'active', '未到期工作空间不受巡检影响');

$archives = glob(workspace_base_data_dir() . '/launch/archives/ws-sweep-old-*.tar.gz') ?: [];
$archiveFile = (string)($archives[0] ?? '');
$archiveEntries = 0;
if ($archiveFile !== '' && class_exists('PharData')) {
    try { $archiveEntries = (new PharData($archiveFile))->count(); } catch (\Throwable $e) { $archiveEntries = -1; }
}
e2e_ok($archiveFile !== '' && is_file($archiveFile) && (int)@filesize($archiveFile) > 0 && $archiveEntries > 0, '归档生成可读的 tar.gz 快照（含工作空间清单与 tenant 文件）');
$sweepAudit = workspace_audit_recent(100);
$hasArchiveAudit = false;
$hasExpireAudit = false;
foreach ($sweepAudit as $ae) {
    if (($ae['action'] ?? '') === 'workspace_archive' && ($ae['workspace_id'] ?? '') === $wsOld) $hasArchiveAudit = true;
    if (($ae['action'] ?? '') === 'workspace_expire_suspend' && ($ae['workspace_id'] ?? '') === $wsSoon) $hasExpireAudit = true;
}
e2e_ok($hasExpireAudit && $hasArchiveAudit, '到期暂停与自动归档均写入审计日志');

$directWs = $mkSweepWs('sweep-direct', date('c', time() + 5 * 86400));
$directArch = workspace_archive($directWs, 'tester');
e2e_ok(!empty($directArch['ok']) && !empty($directArch['archive_name']) && str_contains((string)$directArch['archive_name'], $directWs) && is_file((string)($directArch['archive'] ?? '')) && workspace_get($directWs) === null, 'workspace_archive 直接归档成功并返回快照文件名');

/* ───────────────────────── 5. 自动周报（有工作空间后生成 / 幂等 / 跨周） ───────────────────────── */
$auto1 = launch_weekly_report_auto(time());
$marker = invite_launch_dir() . '/reports/.auto-week';
$markerWeek = date('o-\WW', time());
e2e_ok(!empty($auto1['ok']) && empty($auto1['skipped']) && str_starts_with((string)($auto1['id'] ?? ''), 'weekly-') && str_ends_with((string)($auto1['id'] ?? ''), '-auto') && is_file((string)($auto1['files']['json'] ?? '')) && is_file((string)($auto1['files']['md'] ?? '')), '有工作空间后自动生成周报 JSON + Markdown（*-auto）');
$markerPerm = is_file($marker) ? substr(sprintf('%o', (int)@fileperms($marker)), -3) : '';
e2e_ok(is_file($marker) && trim((string)@file_get_contents($marker)) === $markerWeek && $markerPerm === '600', '自动周报写入当前 ISO 周幂等标记（0600）');
$auto2 = launch_weekly_report_auto(time());
e2e_ok(!empty($auto2['ok']) && !empty($auto2['skipped']) && ($auto2['reason'] ?? '') === 'already_generated_this_week', '同周重复调用自动周报跳过（already_generated_this_week）');
$nextWeekTs = time() + 8 * 86400;
$auto3 = launch_weekly_report_auto($nextWeekTs);
e2e_ok(!empty($auto3['ok']) && empty($auto3['skipped']) && ($auto3['week'] ?? '') === date('o-\WW', $nextWeekTs) && trim((string)@file_get_contents($marker)) === date('o-\WW', $nextWeekTs), '跨周后自动生成新一周周报并刷新标记');

/* ───────────────────────── 6. 体检：微信生态 / R2 CDN 可选增强项 ───────────────────────── */
$greenMail = ['_default' => 'smtp', 'smtp' => ['enabled' => true, 'params' => ['host' => 'smtp.resend.com', 'port' => 587, 'from' => 'hello@nownexts.com', 'user' => 'resend']]];
$dnsOk = ['domain' => 'nownexts.com', 'spf' => 'ok', 'dkim' => 'ok', 'dmarc' => 'ok', 'mx' => 'ok'];
$cnPay = [
    'alipay' => ['enabled' => true, 'app_id' => 'ali-app', 'private_key' => 'ali-pk', 'public_key' => 'ali-pub'],
    'wechat' => ['enabled' => true, 'mch_id' => 'wx-mch', 'api_key' => 'wx-key', 'app_id' => 'wx-app'],
];
$pfOpts = [
    'settings' => ['site_url' => 'https://ext.nownexts.com', 'beian' => '沪ICP备87654321号'],
    'mail_channels' => $greenMail,
    'dns_auth' => $dnsOk,
    'payment_channels' => $cnPay,
];
$pfPartial = launch_preflight_run('cn', $pfOpts + [
    'wechat' => ['mp' => ['appid' => 'wx-partial-app', 'secret' => 'wx-partial-secret'], 'wecom' => ['corp_id' => 'ww-only']],
    'media_mirror' => ['enabled' => true, 'endpoint' => 'https://acct.r2.cloudflarestorage.com', 'bucket' => 'bucket-only', 'access_key' => 'ak-only'],
]);
$pfPartialMap = [];
foreach ((array)($pfPartial['checks'] ?? []) as $c) $pfPartialMap[(string)$c['id']] = $c;
$r2Detail = (string)($pfPartialMap['cdn_r2']['detail'] ?? '');
e2e_ok(!empty($pfPartial['ok']) && (int)($pfPartial['summary']['red'] ?? -1) === 0 && ($pfPartialMap['wechat_ecosystem']['status'] ?? '') === 'yellow' && str_contains((string)($pfPartialMap['wechat_ecosystem']['detail'] ?? ''), '部分配置'), '微信生态缺项为黄灯并提示部分配置（不阻断上线）');
e2e_ok(($pfPartialMap['cdn_r2']['status'] ?? '') === 'yellow' && str_contains($r2Detail, 'secret_key') && !str_contains($r2Detail, 'ak-only'), 'R2/CDN 缺项为黄灯并指出缺失字段（不泄露密钥值）');
e2e_ok(($pfPartialMap['wechat_ecosystem']['fix']['href'] ?? '') === '/wechat-mp' && ($pfPartialMap['cdn_r2']['fix']['href'] ?? '') === '/storage', '新增体检项附带后台修复入口');

/* ───────────────────────── 7. PayFlow 支付成功欢迎/交付邮件 ───────────────────────── */
$wDemo = pf_send_purchase_welcome(['order_no' => 'DEMO-EXT-1', 'email' => 'demo@ext.test', 'product_slug' => 'x', 'amount' => 1]);
$wBad = pf_send_purchase_welcome(['order_no' => 'REAL-EXT-1', 'email' => 'not-an-email', 'product_slug' => 'x', 'amount' => 1]);
e2e_ok(($wDemo['error'] ?? '') === 'demo_or_missing_order' && ($wBad['error'] ?? '') === 'invalid_email', '演示订单与非法邮箱不会发送欢迎邮件');
$wGood = pf_send_purchase_welcome([
    'order_no' => 'REAL-EXT-2',
    'email' => 'buyer@ext.test',
    'product_slug' => 'opc-starter-kit',
    'amount' => 99.5,
    'currency' => 'cny',
], [], ['license_key' => 'LIC-EXT-2', 'download_url' => '/download/ext-2'], 'pro');
$outbox2 = json_read($outboxFile);
$foundW = null;
foreach ($outbox2 as $ob) {
    if (is_array($ob) && ($ob['meta']['type'] ?? '') === 'payflow_welcome' && ($ob['meta']['order_no'] ?? '') === 'REAL-EXT-2') { $foundW = $ob; break; }
}
$demoInOutbox = false;
foreach ($outbox2 as $ob) {
    if (is_array($ob) && ($ob['meta']['order_no'] ?? '') === 'DEMO-EXT-1') $demoInOutbox = true;
}
e2e_ok(!empty($wGood['ok']) && ($wGood['to'] ?? '') === 'buyer@ext.test' && is_array($foundW) && ($foundW['meta']['product_slug'] ?? '') === 'opc-starter-kit' && str_contains((string)($foundW['subject'] ?? ''), 'REAL-EXT-2') && !$demoInOutbox, '真实订单欢迎邮件入发件箱（含订单号与商品），演示订单不入队');

/* ───────────────────────── 8. CLI：bin/of invite ───────────────────────── */
$cli = static function (string $args) use ($root, $data, $upload): array {
    $cmd = 'OF_DATA_DIR=' . escapeshellarg($data) . ' OF_UPLOAD_DIR=' . escapeshellarg($upload)
        . ' ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/bin/of') . ' ' . $args . ' 2>&1';
    $raw = (string)@shell_exec($cmd);
    $decoded = json_decode(trim($raw), true);
    return ['raw' => $raw, 'json' => is_array($decoded) ? $decoded : null];
};
$cliList = $cli('invite list --json');
$cliCodes = array_column((array)($cliList['json']['invites'] ?? []), 'code');
e2e_ok(!empty($cliList['json']['ok']) && in_array($code7, $cliCodes, true), 'CLI bin/of invite list --json 列出邀请码');
$cliCreate = $cli('invite create --persona=smb --email=cli@ext.test --label="CLI Partner" --workspace-days=14 --max-uses=2 --json');
$cliCode = (string)($cliCreate['json']['invite']['code'] ?? '');
$cliInv = invite_get($cliCode);
e2e_ok(!empty($cliCreate['json']['ok']) && str_starts_with($cliCode, 'INV-SMB-') && is_array($cliInv) && ($cliInv['email'] ?? '') === 'cli@ext.test' && (int)($cliInv['workspace_days'] ?? 0) === 14 && (int)($cliInv['max_uses'] ?? 0) === 2, 'CLI invite create 生成带人群包 / 邮箱 / 空间有效期 / 次数的邀请码');
$cliSend = $cli('invite send ' . escapeshellarg($cliCode) . ' --json');
$cliInvAfter = invite_get($cliCode);
e2e_ok(!empty($cliSend['json']['ok']) && ($cliSend['json']['delivery_mode'] ?? '') === 'outbox_queued' && (int)($cliInvAfter['email_sent_count'] ?? 0) === 1, 'CLI invite send 投递邀请邮件并更新发送记录');
$cliRenewWs = $mkSweepWs('cli-renew', date('c', time() - 3600));
$cliRenew = $cli('invite renew ' . escapeshellarg($cliRenewWs) . ' 15 --json');
$cliRenewed = workspace_get($cliRenewWs);
e2e_ok(!empty($cliRenew['json']['ok']) && workspace_effective_status((array)$cliRenewed) === 'active' && strtotime((string)($cliRenewed['expires_at'] ?? '')) > time() + 14 * 86400, 'CLI invite renew 续期并恢复过期工作空间');
$cliAudit = $cli('invite audit --limit=5 --json');
e2e_ok(!empty($cliAudit['json']['ok']) && count((array)($cliAudit['json']['entries'] ?? [])) > 0, 'CLI invite audit --json 返回最近审计记录');
$cliReport = $cli('invite report --json');
$cliReport2 = $cli('invite report --json');
e2e_ok(!empty($cliReport['json']['ok']) && empty($cliReport['json']['skipped']) && str_ends_with((string)($cliReport['json']['id'] ?? ''), '-auto') && !empty($cliReport2['json']['ok']) && !empty($cliReport2['json']['skipped']) && ($cliReport2['json']['reason'] ?? '') === 'already_generated_this_week', 'CLI invite report 生成当周周报且再次调用幂等跳过');

$pass = (int)($GLOBALS['e2e_pass'] ?? 0);
$fail = (int)($GLOBALS['e2e_fail'] ?? 0);
e2e_rrmdir($boot['tmp']);
echo "\nPassed: {$pass}, Failed: {$fail}\n";
exit($fail > 0 ? 1 : 0);
