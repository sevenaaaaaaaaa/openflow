<?php
declare(strict_types=1);
/**
 * Milestone 4 第三方开发者 Platform v3 SDK、跨语言签名互验与 CLI 脚手架契约测试
 *   php tests/milestone4_sdk_test.php
 *
 * 严格使用临时目录 OF_DATA_DIR / OF_PLUGINS_DIR，零污染仓库 data/ 与 plugins/。
 */

$ROOT = dirname(__DIR__);
$tmp = sys_get_temp_dir() . '/of-m4-' . getmypid();
$tmpPlugins = $tmp . '/plugins';
@mkdir($tmpPlugins, 0777, true);

putenv('OF_DATA_DIR=' . $tmp);
putenv('OF_UPLOAD_DIR=' . $tmp . '/uploads');
putenv('OF_PLUGINS_DIR=' . $tmpPlugins);
$_SERVER['HTTP_HOST'] = 'localhost';
$_SERVER['REQUEST_URI'] = '/t';

require_once $ROOT . '/admin/config.php';
require_once $ROOT . '/lib/FamilyBridge.php';
require_once $ROOT . '/lib/EventBus.php';
require_once $ROOT . '/lib/PluginSystem.php';
require_once $ROOT . '/lib/PluginScaffolder.php';

$pass = 0;
$fail = 0;
function check(string $name, bool $ok, string $detail = ''): void
{
    global $pass, $fail;
    if ($ok) {
        $pass++;
        echo "  ✓ {$name}\n";
    } else {
        $fail++;
        echo "  ✗ {$name}" . ($detail !== '' ? " — {$detail}" : '') . "\n";
    }
}

echo "Milestone 4 Platform v3 SDK 文档、多语言模板与跨语言互验契约\n";

// ── 1. 文档与 JSON Schema 完备性 ──
echo "\n── 1. 文档与 JSON Schema 完备性 ──\n";
$requiredDocs = [
    'docs/PLUGIN-PLATFORM-RFC.md',
    'docs/PLUGIN-DEV.md',
    'CONTRIBUTING.md',
    'sdk/README.md',
    'sdk/schema/openflow-plugin.v3.schema.json',
    'sdk/python/openflow_sdk.py',
    'sdk/python/template_service/server.py',
    'sdk/python/template_service/openflow-plugin.json',
    'sdk/typescript/openflow-sdk.ts',
    'sdk/typescript/template-service/server.ts',
    'sdk/typescript/template-service/openflow-plugin.json',
    'sdk/php/template-inproc/plugin.php',
    'sdk/php/template-inproc/openflow-plugin.json',
    'sdk/php/template-client/plugin.php',
    'sdk/php/template-client/openflow-plugin.json',
];
foreach ($requiredDocs as $rel) {
    check("存在交付文件 {$rel}", is_file($ROOT . '/' . $rel));
}

$schema = json_decode((string)file_get_contents($ROOT . '/sdk/schema/openflow-plugin.v3.schema.json'), true);
check('v3 JSON Schema 解析合法且包含 21 项权限白名单',
    is_array($schema) && count((array)($schema['properties']['permissions']['items']['enum'] ?? [])) === 21);

// ── 2. 仓内全部现有 v3 插件通过 PluginScaffolder::validate() ──
echo "\n── 2. 仓内现有 Platform v3 插件全量合规校验 ──\n";
$realV3Dirs = [];
foreach (glob($ROOT . '/plugins/*', GLOB_ONLYDIR) ?: [] as $dir) {
    if (is_file($dir . '/openflow-plugin.json')) {
        $realV3Dirs[] = $dir;
    }
}
check('仓内存在 >= 11 个 Platform v3 插件', count($realV3Dirs) >= 11, '实际 ' . count($realV3Dirs));
foreach ($realV3Dirs as $dir) {
    $res = PluginScaffolder::validate($dir);
    check('现有插件合规：' . basename($dir), !empty($res['ok']), implode('；', $res['errors']));
}

// ── 3. CLI 脚手架（4 种组合）+ 清单校验器正反测试 ──
echo "\n── 3. bin/of plugin new / validate 四种运行时脚手架 ──\n";
$scaffolds = [
    ['id' => 'demo-py-svc',   'args' => '--runtime=service --lang=python --area=insight'],
    ['id' => 'demo-ts-svc',   'args' => '--runtime=service --lang=ts --area=touch'],
    ['id' => 'demo-cli-conn', 'args' => '--runtime=client --area=studio'],
    ['id' => 'demo-php-mod',  'args' => '--runtime=php-inproc --area=sales'],
];
foreach ($scaffolds as $s) {
    $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($ROOT . '/bin/of')
        . ' plugin new ' . escapeshellarg($s['id']) . ' ' . $s['args']
        . ' --dir=' . escapeshellarg($tmpPlugins) . ' --json 2>&1';
    $out = (string)shell_exec($cmd);
    $json = json_decode($out, true);
    check("CLI 生成 {$s['id']} 成功", is_array($json) && !empty($json['ok']) && is_dir($tmpPlugins . '/' . $s['id']), $out);

    $vCmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($ROOT . '/bin/of')
        . ' plugin validate ' . escapeshellarg($tmpPlugins . '/' . $s['id']) . ' --json 2>&1';
    $vOut = (string)shell_exec($vCmd);
    $vJson = json_decode($vOut, true);
    check("CLI 校验 {$s['id']} 零错误", is_array($vJson) && !empty($vJson['ok']), $vOut);
}

// 反例校验：坏清单必须被 validate 拒绝
$badDir = $tmp . '/bad-plugin';
@mkdir($badDir, 0777, true);
file_put_contents($badDir . '/openflow-plugin.json', json_encode([
    'schema_version' => 3,
    'id'             => 'wrong-name',
    'name'           => '',
    'version'        => 'not-semver',
    'runtime'        => 'php-inproc',
    'permissions'    => ['unknown.perm'],
]));
$badRes = PluginScaffolder::validate($badDir);
check('非法清单被 validate 拦截并列出多条错误', empty($badRes['ok']) && count($badRes['errors']) >= 4);

// ── 4. 脚手架生成的插件在 PluginSystem v3 中真实冷启动加载与禁用清零 ──
echo "\n── 4. 脚手架插件真实加载、事件联动与禁用清零 ──\n";
EventBus::reset();
PluginSystem::reset_for_test();
PluginSystem::load_plugins();

$loaded = PluginSystem::get_plugins();
check('隔离目录发现全部 4 个脚手架插件', count($loaded) === 4, '实际 ' . count($loaded));
foreach (['demo-py-svc', 'demo-ts-svc', 'demo-cli-conn', 'demo-php-mod'] as $pid) {
    check("{$pid} 默认关闭（零侵入）", empty($loaded[$pid]['enabled']));
}

// 启用全部 4 个并重载
foreach (['demo-py-svc', 'demo-ts-svc', 'demo-cli-conn', 'demo-php-mod'] as $pid) {
    PluginSystem::toggle_plugin($pid, true);
}
EventBus::reset();
PluginSystem::reset_for_test();
PluginSystem::load_plugins();

check('demo-py-svc 自动挂入 insight 区', in_array('demo-py-svc', array_column(PluginSystem::get_admin_menus_for_area('insight'), 'id'), true));
check('demo-ts-svc 自动挂入 touch 区', in_array('demo-ts-svc', array_column(PluginSystem::get_admin_menus_for_area('touch'), 'id'), true));
check('demo-cli-conn 挂入 studio 区', in_array('demo-cli-conn', array_column(PluginSystem::get_admin_menus_for_area('studio'), 'id'), true));
check('demo-php-mod 挂入 sales 区并注册 MCP 工具',
    in_array('demo-php-mod', array_column(PluginSystem::get_admin_menus_for_area('sales'), 'id'), true)
    && isset(PluginSystem::mcp_tools()['demo_php_mod_notes']));

// 验证 demo-php-mod 监听 content.draft.created 写入笔记，并可通过 MCP 读出
EventBus::publish('content.draft.created', ['title' => 'M4 跨插件测试草稿'], 'test:m4');
$mcpRes = call_user_func(PluginSystem::mcp_tools()['demo_php_mod_notes']['cb'], []);
check('脚手架 php-inproc 插件响应 EventBus 并通过 MCP 返回记录', ($mcpRes['count'] ?? 0) >= 1);

// 验证 demo-cli-conn 配对码兑换 PAT
$pair = FamilyBridge::issuePairingCode('demo-cli-conn', ['actor_type' => 'admin', 'id' => 'admin:test', 'role' => 'admin'], ['item.write'], 60, 'democliconn');
$redeem = FamilyBridge::redeemPairingCode('demo-cli-conn', $pair['code'], 'M4 Test Device');
check('脚手架 client 连接器配对兑换 PAT 成功', !empty($redeem['ok']) && FamilyBridge::verifyClientToken('demo-cli-conn', (string)$redeem['token'], 'item.write') !== null);

// ── 5. 真实跨语言加密签名互验（PHP 签发 → Python & TypeScript 验证）──
echo "\n── 5. 跨语言加密互验（PHP ↔ Python ↔ TypeScript）──\n";
$gwSecret = 'm4_cross_lang_gw_secret';
$whSecret = 'm4_cross_lang_wh_secret';
$actor = [
    'actor_type'  => 'admin',
    'id'          => 'admin:seveno',
    'email'       => 'seveno@example.com',
    'role'        => 'admin',
    'tenant'      => 'tenant_m4',
    'permissions' => ['articles', 'plugins'],
];
$phpActorHeaders = FamilyBridge::buildActorHeaders($actor, $gwSecret);
$whTs = (string)time();
$whBody = (string)json_encode([
    'specversion'     => '1.0',
    'id'              => 'evt_m4_interop',
    'source'          => 'openflow',
    'type'            => 'commerce.order.paid',
    'time'            => gmdate('Y-m-d\TH:i:s\Z'),
    'tenant_id'       => 'tenant_m4',
    'idempotency_key' => 'idem_m4_1',
    'data'            => ['order_no' => 'ORD-M4', 'amount' => 199],
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
$phpWhHeaders = [
    'X-OpenFlow-Timestamp' => $whTs,
    'X-OpenFlow-Signature' => 'sha256=' . hash_hmac('sha256', $whTs . '.' . $whBody, $whSecret),
];

$vectorFile = $tmp . '/vectors.json';
file_put_contents($vectorFile, json_encode([
    'gw_secret'     => $gwSecret,
    'wh_secret'     => $whSecret,
    'actor_headers' => $phpActorHeaders,
    'wh_headers'    => $phpWhHeaders,
    'wh_body'       => $whBody,
], JSON_UNESCAPED_UNICODE));

// 5a. Python 验证 PHP 产出的 ForwardAuth 与 EventBus 签名
$pyCode = <<<'PY'
import json, sys
sys.path.insert(0, sys.argv[1])
from openflow_sdk import verify_actor_headers, verify_webhook_signature, parse_cloud_event
v = json.load(open(sys.argv[2], encoding="utf-8"))
actor = verify_actor_headers(v["actor_headers"], v["gw_secret"])
tampered = dict(v["actor_headers"]); tampered["X-OpenFlow-Role"] = "guest"
bad_actor = verify_actor_headers(tampered, v["gw_secret"])
wh_ok = verify_webhook_signature(v["wh_headers"], v["wh_body"], v["wh_secret"])
wh_bad = verify_webhook_signature(v["wh_headers"], v["wh_body"] + "!", v["wh_secret"])
ev = parse_cloud_event(v["wh_body"])
print(json.dumps({
    "actor_ok": actor is not None and actor.actor_id == "admin:seveno" and actor.tenant == "tenant_m4",
    "tamper_rejected": bad_actor is None,
    "wh_ok": wh_ok,
    "wh_tamper_rejected": not wh_bad,
    "ev_ok": ev.type == "commerce.order.paid" and ev.data.get("order_no") == "ORD-M4",
}))
PY;
$pyOut = (string)shell_exec('python3 -c ' . escapeshellarg($pyCode) . ' ' . escapeshellarg($ROOT . '/sdk/python') . ' ' . escapeshellarg($vectorFile) . ' 2>&1');
$pyRes = json_decode($pyOut, true);
check('Python SDK 验签 PHP 产出的 ForwardAuth 头通过且拒绝篡改',
    is_array($pyRes) && !empty($pyRes['actor_ok']) && !empty($pyRes['tamper_rejected']), $pyOut);
check('Python SDK 验签 PHP 产出的 EventBus Webhook 并解析 CloudEvent',
    is_array($pyRes) && !empty($pyRes['wh_ok']) && !empty($pyRes['wh_tamper_rejected']) && !empty($pyRes['ev_ok']), $pyOut);

// 运行 Python SDK 自带 unittest
exec('python3 -m unittest ' . escapeshellarg($ROOT . '/sdk/python/test_openflow_sdk.py') . ' 2>&1', $pyUnitOut, $pyUnitCode);
check('Python SDK 单元测试全部通过', $pyUnitCode === 0, implode(' | ', array_slice($pyUnitOut, -3)));

// 5b. TypeScript / Node >= 22 验证 PHP 产出的 ForwardAuth 与 EventBus 签名
$nodeVer = trim((string)shell_exec('node -v 2>/dev/null'));
if (preg_match('/^v(\d+)\./', $nodeVer, $nm) && (int)$nm[1] >= 22) {
    $tsScript = $tmp . '/verify_interop.ts';
    $sdkPath = $ROOT . '/sdk/typescript/openflow-sdk.ts';
    file_put_contents($tsScript, <<<TS
import { readFileSync } from 'node:fs';
import { verifyActorHeaders, verifyWebhookSignature, parseCloudEvent } from '{$sdkPath}';
const v = JSON.parse(readFileSync(process.argv[2], 'utf8'));
const actor = verifyActorHeaders(v.actor_headers, v.gw_secret);
const badActor = verifyActorHeaders({ ...v.actor_headers, 'X-OpenFlow-Role': 'guest' }, v.gw_secret);
const whOk = verifyWebhookSignature(v.wh_headers, v.wh_body, v.wh_secret);
const whBad = verifyWebhookSignature(v.wh_headers, v.wh_body + '!', v.wh_secret);
const ev = parseCloudEvent<{ order_no: string }>(v.wh_body);
console.log(JSON.stringify({
  actor_ok: Boolean(actor && actor.actorId === 'admin:seveno' && actor.tenant === 'tenant_m4'),
  tamper_rejected: badActor === null,
  wh_ok: whOk,
  wh_tamper_rejected: !whBad,
  ev_ok: ev.type === 'commerce.order.paid' && ev.data.order_no === 'ORD-M4',
}));
TS);
    $tsOut = (string)shell_exec('node ' . escapeshellarg($tsScript) . ' ' . escapeshellarg($vectorFile) . ' 2>&1');
    $tsRes = json_decode($tsOut, true);
    check('TypeScript SDK 验签 PHP 产出的 ForwardAuth 头通过且拒绝篡改',
        is_array($tsRes) && !empty($tsRes['actor_ok']) && !empty($tsRes['tamper_rejected']), $tsOut);
    check('TypeScript SDK 验签 PHP 产出的 EventBus Webhook 并解析 CloudEvent',
        is_array($tsRes) && !empty($tsRes['wh_ok']) && !empty($tsRes['wh_tamper_rejected']) && !empty($tsRes['ev_ok']), $tsOut);

    exec('node --test ' . escapeshellarg($ROOT . '/sdk/typescript/openflow-sdk.test.ts') . ' 2>&1', $tsUnitOut, $tsUnitCode);
    check('TypeScript SDK 单元测试（node --test）全部通过', $tsUnitCode === 0, implode(' | ', array_slice($tsUnitOut, -3)));
}

// 清理临时目录
$rm = function (string $d) use (&$rm): void {
    if (!is_dir($d)) return;
    foreach (scandir($d) ?: [] as $f) {
        if ($f === '.' || $f === '..') continue;
        $p = $d . '/' . $f;
        is_dir($p) ? $rm($p) : @unlink($p);
    }
    @rmdir($d);
};
$rm($tmp);

echo "\n结果：{$pass} 通过，{$fail} 失败\n";
exit($fail > 0 ? 1 : 0);
