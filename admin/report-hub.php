<?php
/**
 * 兼容旧入口 /xmp/report-hub —— 已升级为 ProDeck（/xmp/prodeck）
 */
$slug = trim((string)($_GET['slug'] ?? ''));
$to = '/xmp/prodeck' . ($slug !== '' ? '?slug=' . rawurlencode($slug) : '');
header('Location: ' . $to, true, 302);
exit;
