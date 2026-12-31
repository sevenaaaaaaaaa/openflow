<?php
/**
 * 邮件打开/点击统计端点
 * 打开：返回 1x1 透明 gif
 * 点击：302 跳转到目标 URL
 */
require_once __DIR__ . '/../admin/config.php';
require_once __DIR__ . '/../lib/MailCampaign.php';

$campaign = trim($_GET['c'] ?? 'newsletter');
$emailId = trim($_GET['e'] ?? '');
$type = $_GET['t'] ?? 'open';

if ($campaign !== '' && $emailId !== '') {
    try {
        $evType = $type === 'click' ? 'click' : 'open';
        $targetUrl = $evType === 'click' ? urldecode((string)($_GET['u'] ?? '')) : '';
        mailc_record_engagement($campaign, $emailId, $evType, $targetUrl);
    } catch (Throwable $e) {}
}

if ($type === 'click') {
    // 邮件归因：点击时打上活动标记，下单成交时归因到该邮件活动
    if ($campaign !== '') {
        setcookie('fc_mail_c', $campaign, time() + 86400 * 30, '/');
        $_COOKIE['fc_mail_c'] = $campaign;
    }
    $url = $_GET['u'] ?? '/';
    $decoded = urldecode($url);
    if (preg_match('#^https?://#i', $decoded)) {
        header('Location: ' . $decoded, true, 302);
        exit;
    }
    header('Location: /');
    exit;
}

// 打开：返回 1x1 gif
header('Content-Type: image/gif');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
// 43 字节透明 1x1 gif
echo base64_decode('R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7');
exit;
