<?php
declare(strict_types=1);
/**
 * C15 契约：最小打开/点击采集（邮件像素+链接包装+mail_stats+CDP事件，以及站内信已读采集）。
 */

require_once __DIR__ . '/../admin/config.php';
require_once __DIR__ . '/../lib/MailCampaign.php';
require_once __DIR__ . '/../lib/ActionExecutor.php';
require_once __DIR__ . '/../lib/MessageSystem.php';
require_once __DIR__ . '/../lib/EventDictionary.php';

$pass = 0; $fail = 0;
function ok(bool $cond, string $label): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  [PASS] {$label}\n"; }
    else       { $fail++; echo "  [FAIL] {$label}\n"; }
}

echo "=== C15 最小打开/点击与站内信已读采集 ===\n";

// 注入测试投递器捕获实际发出的邮件正文
$capturedBody = '';
function of_mail_deliver(string $to, string $subject, string $body): bool {
    global $capturedBody;
    $capturedBody = $body;
    return true;
}

$inboxFile = inbox_file();
$inboxBak = is_file($inboxFile) ? file_get_contents($inboxFile) : null;
$outboxFile = DATA_DIR . '/mail-outbox.json';
$outboxBak = is_file($outboxFile) ? file_get_contents($outboxFile) : null;
$campId = 'c15_test_' . substr(bin2hex(random_bytes(4)), 0, 6);
$testEmail = 'c15_user@example.com';

try {
    // 1. 事件字典登记 email_open / email_click / inbox_read
    $dictNames = array_column(EventDictionary::builtin(), 'name');
    ok(in_array('email_open', $dictNames, true), '事件字典包含 email_open');
    ok(in_array('email_click', $dictNames, true), '事件字典包含 email_click');
    ok(in_array('inbox_read', $dictNames, true), '事件字典包含 inbox_read');

    // 2. ae_deliver_message 带 track_campaign 时自动注入像素与链接包装
    $res = ae_deliver_message(
        $testEmail,
        'C15 测试邮件',
        '<p>点击查看：<a href="https://example.com/offer">立即了解</a></p>',
        ['track_campaign' => $campId]
    );
    ok(!empty($res['delivered']), '测试邮件投递成功');
    ok(($res['track_campaign'] ?? '') === $campId, '返回 track_campaign');
    ok(($res['email_id'] ?? '') === mailc_pixel_id($testEmail), '返回脱敏 email_id');
    ok(strpos($capturedBody, 'mail-track.php') !== false, '发出正文包含 mail-track.php 追踪链接');
    ok(strpos($capturedBody, 't=click') !== false, '外部链接已包装点击追踪');
    ok(strpos($capturedBody, 't=open') !== false && strpos($capturedBody, '<img') !== false, '正文注入 1x1 打开追踪像素');

    // 3. mailc_record_engagement 记录打开与点击并写入 mail_stats + CDP 事件流
    mailc_record_engagement($campId, (string)$res['email_id'], 'open');
    mailc_record_engagement($campId, (string)$res['email_id'], 'click', 'https://example.com/offer');

    $stats = mailc_campaign_stats($campId, 2);
    ok((int)($stats['opens'] ?? 0) === 1, 'mail_stats 准确记录打开人数=1');
    ok((int)($stats['clicks'] ?? 0) === 1, 'mail_stats 准确记录点击人数=1');

    // 检查 CDP 事件流里收到 email_open / email_click
    $evts = CdpSystem::allEvents(50);
    $hasOpenEvt = false;
    $hasClickEvt = false;
    foreach ($evts as $e) {
        if (($e['event'] ?? '') === 'email_open' && (($e['properties']['campaign'] ?? '') === $campId)) $hasOpenEvt = true;
        if (($e['event'] ?? '') === 'email_click' && (($e['properties']['campaign'] ?? '') === $campId)) $hasClickEvt = true;
    }
    ok($hasOpenEvt, 'CDP 事件流记录 email_open');
    ok($hasClickEvt, 'CDP 事件流记录 email_click');

    // 4. 站内信已读采集：从未读→已读时记录 inbox_read；重复标记已读不重复上报
    $memberId = 'mem_c15_' . substr(bin2hex(random_bytes(3)), 0, 6);
    $msg = inbox_send($memberId, 'C15 站内信测试', '内容', ['type' => 'marketing']);
    $msgId = (string)$msg['id'];
    ok(inbox_unread(['id' => $memberId]) >= 1, '新发站内信为未读');

    inbox_mark_read(['id' => $memberId], $msgId);
    $evtsAfter1 = CdpSystem::allEvents(50);
    $readCount1 = 0;
    foreach ($evtsAfter1 as $e) {
        if (($e['event'] ?? '') === 'inbox_read' && (($e['properties']['msg_id'] ?? '') === $msgId)) $readCount1++;
    }
    ok($readCount1 === 1, '首次标记已读写入 1 条 inbox_read 事件');

    // 再次标记已读，不应重复写入
    inbox_mark_read(['id' => $memberId], $msgId);
    $evtsAfter2 = CdpSystem::allEvents(50);
    $readCount2 = 0;
    foreach ($evtsAfter2 as $e) {
        if (($e['event'] ?? '') === 'inbox_read' && (($e['properties']['msg_id'] ?? '') === $msgId)) $readCount2++;
    }
    ok($readCount2 === 1, '重复标记已读不重复写入 inbox_read 事件');

    // 5. inbox_read_stats 统计正确
    $rs = inbox_read_stats('marketing');
    ok((int)$rs['total'] >= 1 && (int)$rs['read'] >= 1, 'inbox_read_stats 准确返回已读数与总数');
} finally {
    try { Database::execute("DELETE FROM mail_stats WHERE campaign = ?", [$campId]); } catch (\Throwable $e) {}
    if ($inboxBak !== null) file_put_contents($inboxFile, $inboxBak); elseif (is_file($inboxFile)) @unlink($inboxFile);
    if ($outboxBak !== null) file_put_contents($outboxFile, $outboxBak); elseif (is_file($outboxFile)) @unlink($outboxFile);
}

echo "\n结果：{$pass} 通过，{$fail} 失败\n";
exit($fail > 0 ? 1 : 0);
