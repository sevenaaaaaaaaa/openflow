<?php
/**
 * 线索管理已合并至 CRM 线索（admin/crm.php?tab=raw）
 * 本文件保留作跳转兼容
 */
require_once __DIR__ . '/config.php';
require_login();
require_any_perm(['leads', 'crm', 'ecoflow', 'settings'], 'leads');
header('Location: /crm?tab=raw');
exit;
