#!/usr/bin/env php
<?php
declare(strict_types=1);
/**
 * OpenFlow Platform v3 兼容棘轮与安全门禁（挂入 scripts/ci.sh）
 *
 * 每次 PR / CI 自动校验 4 条长期不变量：
 *  1. 全部 Platform v3 插件清单（plugins/*\/openflow-plugin.json）必须 0 错误通过 PluginScaffolder::validate()；
 *  2. 全部 `api/*.php` 必须显式登记在 `ApiPolicy`（解 B4，杜绝新增未审核的 fail-open 接口）；
 *  3. 路由表（.htaccess / router.php / deploy/Caddyfile.platform）无 `/plugin/` 后台碰撞与 `/p/` 服务前缀回归；
 *  4. 跨语言 SDK（PHP ↔ Python ↔ TypeScript）双活密钥轮换 ForwardAuth 签名协议一致。
 */

$root = dirname(__DIR__);
$tmp = sys_get_temp_dir() . '/of-contract-' . getmypid();
@mkdir($tmp, 0777, true);
putenv('OF_DATA_DIR=' . $tmp);
putenv('OF_UPLOAD_DIR=' . $tmp . '/uploads');
$_SERVER['HTTP_HOST'] = 'ci.local';
$_SERVER['REQUEST_URI'] = '/ci';

require_once $root . '/admin/config.php';
require_once $root . '/lib/ApiPolicy.php';
require_once $root . '/lib/FamilyBridge.php';
require_once $root . '/lib/PluginScaffolder.php';
require_once $root . '/lib/FlowPackRuntime.php';

$errors = [];
$warnings = [];
$checkedPlugins = 0;

// ── 1. 全量 v3 插件清单校验 ──
foreach (glob($root . '/plugins/*/openflow-plugin.json') ?: [] as $manifestFile) {
    $dir = dirname($manifestFile);
    $pid = basename($dir);
    $res = PluginScaffolder::validate($dir);
    $checkedPlugins++;
    if (empty($res['ok'])) {
        $errors[] = "[plugin:{$pid}] " . implode('；', $res['errors']);
    }
    foreach ($res['warnings'] as $w) {
        $warnings[] = "[plugin:{$pid}] {$w}";
    }
}

// ── 2. ApiPolicy 新增端点强制登记守卫（解 B4） ──
$unregistered = api_policy_unregistered_endpoints($root . '/api');
if ($unregistered !== []) {
    $errors[] = '[api-policy] 发现未在 lib/ApiPolicy.php 登记的新建端点：' . implode(', ', $unregistered)
        . '（请先确定权限档位并登记到 api_policy_defaults() 或 api_policy_public_allowlist()）';
}

// ── 3. 核心路由不变量防回归 ──
$htaccess = (string)@file_get_contents($root . '/.htaccess');
$router = (string)@file_get_contents($root . '/router.php');
$caddy = (string)@file_get_contents($root . '/deploy/Caddyfile.platform');

if (!str_contains($htaccess, 'api/v1/platform.php')) {
    $errors[] = '[routing] .htaccess 缺少 /api/v1/platform 路由规则';
}
if (!str_contains($router, 'api/v1/platform.php')) {
    $errors[] = '[routing] router.php 缺少 /api/v1/platform 路由规则';
}
if (!str_contains($caddy, '/svc/')) {
    $errors[] = '[routing] deploy/Caddyfile.platform 必须使用 /svc/{id}/* 前缀（不得与 ProDeck /p/ 撞车）';
}
if (preg_match('#handle\s+/p/#', $caddy)) {
    $errors[] = '[routing] deploy/Caddyfile.platform 检测到回归的 /p/ 服务路由，请改用 /svc/';
}

// ── 4. 跨语言 SDK 双活密钥轮换互验（PHP 签发 → Python/TS 验签）──
$secNew = 'ofgw_ci_primary_' . bin2hex(random_bytes(8));
$secOld = 'ofgw_ci_prev_' . bin2hex(random_bytes(8));
$headersFromOld = FamilyBridge::buildActorHeaders([
    'actor_type'  => 'admin',
    'id'          => 'admin:ci',
    'email'       => 'ci@openflow.local',
    'role'        => 'admin',
    'tenant'      => 'tenant_ci',
    'permissions' => ['plugins', 'settings'],
], $secOld);

if (!FamilyBridge::verifyActorHeaders($headersFromOld, [$secNew, $secOld])) {
    $errors[] = '[sdk:php] 双活密钥轮换验签失败（旧密钥签发的头未被 [new, old] 列表放行）';
}

// Python 互验
$pyBin = trim((string)@shell_exec('command -v python3 2>/dev/null'));
if ($pyBin !== '') {
    $pyCode = 'import json, sys; sys.path.insert(0, sys.argv[1]); import openflow_sdk as s; '
        . 'hdrs = json.loads(sys.argv[2]); '
        . 'actor = s.verify_actor_headers(hdrs, sys.argv[3], prev_secret=sys.argv[4]); '
        . 'assert actor is not None and actor.actor_id == "admin:ci" and actor.tenant == "tenant_ci", "py dual-secret failed"; '
        . 'print("OK")';
    $cmd = escapeshellarg($pyBin) . ' -c ' . escapeshellarg($pyCode)
        . ' ' . escapeshellarg($root . '/sdk/python')
        . ' ' . escapeshellarg((string)json_encode($headersFromOld))
        . ' ' . escapeshellarg($secNew)
        . ' ' . escapeshellarg($secOld) . ' 2>&1';
    $out = trim((string)@shell_exec($cmd));
    if ($out !== 'OK') {
        $errors[] = "[sdk:python] 双活密钥跨语言互验失败：{$out}";
    }
}

// Node / TypeScript 互验（Node >= 22 原生跑 .ts）
$nodeBin = trim((string)@shell_exec('command -v node 2>/dev/null'));
if ($nodeBin !== '') {
    $nodeMajor = (int)trim((string)@shell_exec(escapeshellarg($nodeBin) . ' -p "process.versions.node.split(\".\")[0]" 2>/dev/null'));
    if ($nodeMajor >= 22) {
        $tsPath = $root . '/sdk/typescript/openflow-sdk.ts';
        $jsCode = "import { verifyActorHeaders } from 'file://{$tsPath}';"
            . 'const hdrs = JSON.parse(process.argv[1]);'
            . 'const a = verifyActorHeaders(hdrs, process.argv[2], { prevSecret: process.argv[3] });'
            . 'if (!a || a.actorId !== "admin:ci" || a.tenant !== "tenant_ci") { console.error("ts dual-secret failed"); process.exit(1); }'
            . 'console.log("OK");';
        $cmd = escapeshellarg($nodeBin) . ' --input-type=module -e ' . escapeshellarg($jsCode)
            . ' ' . escapeshellarg((string)json_encode($headersFromOld))
            . ' ' . escapeshellarg($secNew)
            . ' ' . escapeshellarg($secOld) . ' 2>&1';
        $out = trim((string)@shell_exec($cmd));
        if (!str_ends_with($out, 'OK')) {
            $errors[] = "[sdk:ts] 双活密钥跨语言互验失败：{$out}";
        }
    }
}

// ── 5. V4 Flow 家族契约矩阵 + 前端版本同步（破坏性变更拦截）──
$flowAll = flow_pack_validate_all();
foreach ($flowAll['errors'] as $fe) {
    $errors[] = '[flow-contract] ' . $fe;
}
foreach ($flowAll['warnings'] as $fw) {
    $warnings[] = '[flow-contract] ' . $fw;
}
$frontendSync = flow_pack_frontend_sync_check();
foreach ($frontendSync['errors'] as $fe) {
    $errors[] = '[frontend-sync] ' . $fe;
}

exec('rm -rf ' . escapeshellarg($tmp));

echo "Platform v3 契约门禁：已校验 {$checkedPlugins} 个 v3 插件 · 全部 api/*.php 权限登记 · 路由不变量 · 跨语言双活验签 · V4 Flow 契约矩阵（{$flowAll['checked']} 项 / {$flowAll['events']} 事件）· 前端版本同步（" . count($frontendSync['checks']) . " 项）\n";
if ($warnings !== []) {
    echo "警告 (" . count($warnings) . ")：\n";
    foreach ($warnings as $w) echo "  ! {$w}\n";
}
if ($errors !== []) {
    echo "失败 (" . count($errors) . ")：\n";
    foreach ($errors as $e) echo "  ✗ {$e}\n";
    exit(1);
}
echo "✓ 0 错误\n";
exit(0);
