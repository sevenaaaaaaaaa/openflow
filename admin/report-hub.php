<?php
/**
 * 兼容旧入口 /report-hub —— 已升级为 ProDeck（/prodeck）
 */
$slug = trim((string)($_GET['slug'] ?? ''));
$to = '/prodeck' . ($slug !== '' ? '?slug=' . rawurlencode($slug) : '');
header('Location: ' . $to, true, 302);
exit;
