<?php
/**
 * 已合并：全量导出并入「数据导出」中心（/data-export）。
 * 保留本文件仅为兼容旧链接/书签，301 跳转。批D3（2026-09-10）去重。
 */
require_once __DIR__ . '/config.php';
require_login();
require_any_perm(['export', 'ingest', 'content-hub', 'settings'], 'export');
header('Location: /data-export', true, 301);
exit;
