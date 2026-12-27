<?php
/**
 * 运营分析（转化漏斗 / RFM 分层 / 流失预警与挽回）已并入 inFlow Glance（/insights?tab=glance），
 * 这里只保留旧路由的 302，避免书签与站内链接失效。
 */
require_once __DIR__ . '/config.php';
require_login();
header('Location: /insights?tab=glance', true, 302);
exit;
