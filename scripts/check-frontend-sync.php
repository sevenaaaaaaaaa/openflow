#!/usr/bin/env php
<?php
declare(strict_types=1);
/**
 * 前端版本同步门禁（V4 契约矩阵）
 *
 * 校验：
 *  - contracts/compatibility.json 的 schema_version / frontend.compat 与 Core 暴露值一致；
 *  - lib/HeadlessDelivery.php 的 HL_SCHEMA_VERSION / HL_FRONTEND_COMPAT 与兼容矩阵一致；
 *  - PHP 主题 / Astro 站点 / TS SDK 三个前端 kit 版本与兼容矩阵一致；
 *  - Astro 站点与 TS SDK 中的 checkFrontendSync 断言与当前主版本一致；
 *  - site_config() 暴露 schema_version / frontend_compat。
 *
 * 用法：
 *   php scripts/check-frontend-sync.php           # 人类可读
 *   php scripts/check-frontend-sync.php --json    # JSON
 * 退出码：0 通过 / 1 失败
 */

$root = dirname(__DIR__);
$tmp = sys_get_temp_dir() . '/of-frontend-sync-' . getmypid();
@mkdir($tmp, 0777, true);
putenv('OF_DATA_DIR=' . $tmp);
putenv('OF_UPLOAD_DIR=' . $tmp . '/uploads');
$_SERVER['HTTP_HOST'] = 'ci.local';
$_SERVER['REQUEST_URI'] = '/ci';

// 走与线上一致的引导（admin/config.php 会加载 SiteConfig / HeadlessDelivery / 插件系统）
require_once $root . '/admin/config.php';
require_once $root . '/lib/FlowPackRuntime.php';

$res = flow_pack_frontend_sync_check();
$json = in_array('--json', $argv ?? [], true);

if ($json) {
    echo json_encode($res, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
} else {
    echo "前端版本同步检查：schema_version={$res['schema_version']} frontend_compat={$res['frontend_compat']}\n";
    foreach ($res['checks'] as $c) {
        echo '  ' . (!empty($c['ok']) ? '✓' : '✗') . " {$c['label']}" . (($c['detail'] ?? '') !== '' ? " — {$c['detail']}" : '') . "\n";
    }
    if ($res['ok']) {
        echo "✓ 全部一致（" . count($res['checks']) . " 项检查）\n";
    } else {
        echo "✗ 不一致：\n";
        foreach ($res['errors'] as $e) echo "  - {$e}\n";
    }
}
@array_map('unlink', glob($tmp . '/*') ?: []);
@rmdir($tmp . '/uploads');
@rmdir($tmp);
exit(!empty($res['ok']) ? 0 : 1);
