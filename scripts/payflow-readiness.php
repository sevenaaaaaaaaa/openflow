#!/usr/bin/env php
<?php
declare(strict_types=1);
/**
 * PayFlow 商户配置检查与上线验收 CLI 工具（Batch 4）
 *
 * 用法：
 *   php scripts/payflow-readiness.php            # 输出人类可读验收报告（无 fail 返回 0）
 *   php scripts/payflow-readiness.php --json     # 输出结构化 JSON（便于 CI / 运维集成）
 *   php scripts/payflow-readiness.php --strict   # 含 warn 也返回非 0（要求全绿 GO）
 *   php scripts/payflow-readiness.php --no-scan  # 只读当前异常工单，不触发异常扫描写入
 *
 * 安全说明：本工具只执行配置检查与内存加密自检，绝不发起真实扣款、退款或生产部署。
 */

$root = dirname(__DIR__);
require_once $root . '/admin/config.php';
require_once $root . '/lib/PayFlowReadiness.php';

$argvList = $argv ?? [];
$asJson = in_array('--json', $argvList, true);
$strict = in_array('--strict', $argvList, true);
$noScan = in_array('--no-scan', $argvList, true);

$report = pf_readiness_check([
    'scan_exceptions' => !$noScan,
    'root_dir'        => $root,
]);

if ($asJson) {
    echo json_encode($report, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . "\n";
} else {
    echo pf_readiness_format_cli($report);
}

$ok = $strict ? ($report['grade'] === 'go') : !empty($report['ready']);
exit($ok ? 0 : 1);
