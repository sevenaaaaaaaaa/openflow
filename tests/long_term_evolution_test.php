<?php
declare(strict_types=1);
/**
 * Platform v3 长期演进契约测试（隔离临时 OF_DATA_DIR，零污染仓库）
 *
 * 覆盖：
 *  1. EventBus Redis Streams 驱动（RESP2 编码 + Mock Streams XADD/XGROUP/XREADGROUP/XACK）+ 故障自动降级 File Outbox + 死信重放
 *  2. Database 插件隔离库（pluginConn / pluginKvSet / Get / Delete）与 MigrationRunner 幂等版本化迁移
 *  3. ForwardAuth 双活密钥轮换（FamilyBridge::rotateAuthSecret + PHP/Python/TS 跨语言互验）
 *  4. `/api/v1/platform/*` 统一 ApiEnvelope 契约端点（公开 contracts + 鉴权 capabilities/plugins/events/storage）与 OpenAPI 3.1
 *  5. Manifest v2 → v3 平滑迁移（PluginScaffolder::migrateV2ToV3）+ 脚手架 `/svc/` 防撞车 + v2 弃用提示
 *  6. ApiPolicy 新增未登记端点阻断校验 + CLI `bin/of`（migrate / events / auth）端到端验证
 */

$root = dirname(__DIR__);
$tmp = sys_get_temp_dir() . '/of-lte-' . getmypid();
@mkdir($tmp . '/uploads', 0777, true);
putenv('OF_DATA_DIR=' . $tmp);
putenv('OF_UPLOAD_DIR=' . $tmp . '/uploads');
putenv('OF_REDIS_URL=');
putenv('OF_GATEWAY_SECRET=');
putenv('OF_GATEWAY_SECRET_PREV=');
$_SERVER['HTTP_HOST'] = 'localhost';
$_SERVER['REQUEST_URI'] = '/test-lte';

require_once $root . '/admin/config.php';
require_once $root . '/lib/ApiDocs.php';
require_once $root . '/lib/ApiEnvelope.php';
require_once $root . '/lib/ApiPolicy.php';
require_once $root . '/lib/CapabilityProvider.php';
require_once $root . '/lib/Database.php';
require_once $root . '/lib/EventBus.php';
require_once $root . '/lib/FamilyBridge.php';
require_once $root . '/lib/MigrationRunner.php';
require_once $root . '/lib/PluginScaffolder.php';
require_once $root . '/lib/PluginSystem.php';
require_once $root . '/lib/RedisClient.php';

$pass = 0;
$fail = 0;
function ok(string $name, bool $cond, string $detail = ''): void
{
    global $pass, $fail;
    if ($cond) {
        $pass++;
        echo "  ✓ {$name}\n";
    } else {
        $fail++;
        echo "  ✗ {$name}" . ($detail !== '' ? "  → {$detail}" : '') . "\n";
    }
}

echo "\n── 1. EventBus Redis Streams 双驱动 + 自动降级 + 死信重放 ──\n";
$respEncoded = RedisClient::encodeResp(['PING', 'hello']);
ok('RESP2 编码正确', $respEncoded === "*2\r\n\$4\r\nPING\r\n\$5\r\nhello\r\n", json_encode($respEncoded));

// 默认无 OF_REDIS_URL → file_outbox
EventBus::reset();
RedisClient::setMockTransport(null);
ok('默认零配置走 file_outbox', EventBus::driver() === 'file_outbox');

// 注入内存 Redis Streams Mock
$mockStream = [];
$mockAcked = [];
$mockSeq = 1;
$mockFailNextXadd = false;
RedisClient::setMockTransport(function (array $args) use (&$mockStream, &$mockAcked, &$mockSeq, &$mockFailNextXadd) {
    $cmd = strtoupper((string)($args[0] ?? ''));
    if ($cmd === 'XADD') {
        if ($mockFailNextXadd) {
            $mockFailNextXadd = false;
            throw new \RuntimeException('simulated redis outage');
        }
        // XADD <key> MAXLEN ~ <n> * k1 v1 k2 v2 ...
        $starIdx = array_search('*', $args, true);
        $kv = array_slice($args, $starIdx + 1);
        $sid = '1700000000000-' . ($mockSeq++);
        $mockStream[$sid] = $kv;
        return $sid;
    }
    if ($cmd === 'XGROUP') {
        return 'OK';
    }
    if ($cmd === 'XLEN') {
        return count($mockStream);
    }
    if ($cmd === 'XREADGROUP') {
        $entries = [];
        foreach ($mockStream as $sid => $kv) {
            if (!isset($mockAcked[$sid])) {
                $entries[] = [$sid, $kv];
            }
        }
        return $entries === [] ? [] : [[EventBus::streamKey(), $entries]];
    }
    if ($cmd === 'XACK') {
        foreach (array_slice($args, 3) as $sid) {
            $mockAcked[(string)$sid] = true;
        }
        return count($args) - 3;
    }
    return 'OK';
});

putenv('OF_REDIS_URL=redis://127.0.0.1:6379/0');
EventBus::reset();
ok('配置 OF_REDIS_URL 后自动切换 redis_streams', EventBus::driver() === 'redis_streams');

EventBus::subscribeRemote('demo-svc', 'commerce.*', 'http://demo.local/events', 'sec123');
$pub = EventBus::publish('commerce.order.paid', ['order_no' => 'ORD-LTE-1'], 'test');
ok('publish 走 redis_streams 写入 XADD', $pub['driver'] === 'redis_streams' && $pub['queued'] === 1 && count($mockStream) === 1);

$st = EventBus::stats();
ok('EventBus::stats 汇报 redis_streams 与 stream_len', $st['driver'] === 'redis_streams' && $st['redis_stream_len'] === 1);

$deliveredIds = [];
$dr = EventBus::drain(10, function (array $job) use (&$deliveredIds): array {
    $deliveredIds[] = $job['envelope']['data']['order_no'] ?? '';
    return ['ok' => true, 'status' => 200];
});
ok('drain 从 Redis Streams 消费并 XACK', $dr['delivered'] === 1 && $deliveredIds === ['ORD-LTE-1'] && count($mockAcked) === 1);

// 模拟 Redis 瞬断 → 无损退回 File Outbox
$mockFailNextXadd = true;
$pubFallback = EventBus::publish('commerce.order.refunded', ['order_no' => 'ORD-FB-1'], 'test');
ok('Redis 故障时自动降级到 file_outbox 不丢事件', $pubFallback['driver'] === 'file_outbox' && count(json_read(EventBus::outboxFile())) === 1);

// 验证连续失败进入 DLQ 后可一键重放
putenv('OF_REDIS_URL=');
RedisClient::setMockTransport(null);
EventBus::reset();
for ($attempt = 0; $attempt < 3; $attempt++) {
    // 把 next_try_at 调回过去以立即触发下次重试
    json_update(EventBus::outboxFile(), function (array $q): array {
        foreach ($q as &$j) $j['next_try_at'] = time() - 10;
        return $q;
    });
    EventBus::drain(10, fn(): array => ['ok' => false, 'status' => 502, 'error' => 'upstream down']);
}
$dlq = EventBus::deadLetters();
ok('失败 3 次后进入死信队列', count($dlq) === 1 && ($dlq[0]['envelope']['data']['order_no'] ?? '') === 'ORD-FB-1');

$rep = EventBus::replayDeadLetters();
ok('replayDeadLetters 将死信重新入队并清空 DLQ', $rep['replayed'] === 1 && $rep['remaining_dlq'] === 0);
$dr2 = EventBus::drain(10, fn(): array => ['ok' => true, 'status' => 200]);
ok('重放后的事件成功投递', $dr2['delivered'] === 1);

echo "\n── 2. Database 插件隔离存储 & MigrationRunner 幂等迁移 ──\n";
Database::reset();
ok('默认数据库驱动为 sqlite', Database::driver() === 'sqlite');
ok('pluginSchema 规范化命名正确', Database::pluginSchema('payflow-commerce') === 'plugin_payflow_commerce');

Database::pluginKvSet('payflow-commerce', 'plan_cache', ['pro' => 99, 'active' => true]);
$kvVal = Database::pluginKvGet('payflow-commerce', 'plan_cache');
ok('插件隔离 KV 读写正常', is_array($kvVal) && ($kvVal['pro'] ?? 0) === 99);
ok('插件隔离 SQLite 文件落于独立目录', is_file($tmp . '/plugins/payflow-commerce/plugin.db'));
ok('另一插件无法读取 payflow-commerce 隔离数据', Database::pluginKvGet('mflow-geo', 'plan_cache', 'missing') === 'missing');
ok('插件 KV 删除正常', Database::pluginKvDelete('payflow-commerce', 'plan_cache') === true && Database::pluginKvGet('payflow-commerce', 'plan_cache') === null);

MigrationRunner::reset();
MigrationRunner::register('20261209_900_test_plugin_table', 'plugin:demo', '测试自定义迁移', function (PDO $db): void {
    $db->exec('CREATE TABLE IF NOT EXISTS test_lte_mig (id TEXT PRIMARY KEY, val TEXT)');
});
$mStatusBefore = MigrationRunner::status();
ok('迁移前存在待执行版本', count($mStatusBefore['pending']) >= 4);
$mDry = MigrationRunner::up(null, true);
ok('dry-run 返回待执行清单且不落表', $mDry['ok'] === true && $mDry['dry_run'] === true && count($mDry['ran']) >= 4);
ok('dry-run 后 pending 数量不变', count(MigrationRunner::status()['pending']) === count($mStatusBefore['pending']));

$mRun1 = MigrationRunner::up();
ok('首次 migrate up 全部成功', $mRun1['ok'] === true && count($mRun1['ran']) >= 4);
$mRun2 = MigrationRunner::up();
ok('二次 migrate up 完全幂等（0 新增）', $mRun2['ok'] === true && $mRun2['ran'] === [] && $mRun2['skipped'] >= 4);

echo "\n── 3. ForwardAuth 双活密钥零停机轮换 ──\n";
$k1 = FamilyBridge::internalAuthSecret();
$hdrsOld = FamilyBridge::buildActorHeaders([
    'actor_type'  => 'admin',
    'id'          => 'admin:rotate',
    'email'       => 'rot@openflow.local',
    'role'        => 'admin',
    'tenant'      => 'default',
    'permissions' => ['plugins'],
]);
$rot = FamilyBridge::rotateAuthSecret();
$k2 = FamilyBridge::internalAuthSecret();
ok('密钥轮换生成全新主密钥并保留 prev', $rot['ok'] === true && $rot['has_prev'] === true && $k1 !== $k2 && count(FamilyBridge::internalAuthSecrets()) === 2);
ok('轮换后旧密钥签发的 ForwardAuth 头依然验签通过（双活过渡期）', FamilyBridge::verifyActorHeaders($hdrsOld));
$hdrsNew = FamilyBridge::buildActorHeaders(['actor_type' => 'admin', 'id' => 'admin:rotate', 'role' => 'admin']);
ok('轮换后新密钥签发的 ForwardAuth 头验签通过', FamilyBridge::verifyActorHeaders($hdrsNew));
ok('伪造签名仍被拒绝', !FamilyBridge::verifyActorHeaders(array_merge($hdrsNew, ['X-OpenFlow-Signature' => 'sha256=deadbeef'])));

echo "\n── 4. ApiEnvelope 与 /api/v1/platform/* HTTP 契约测试 ──\n";
$envOk = ApiEnvelope::ok(['hello' => 'world']);
ok('ApiEnvelope::ok 结构完整', $envOk['ok'] === true && $envOk['error'] === null && $envOk['meta']['api_version'] === '1.0' && str_starts_with((string)$envOk['meta']['request_id'], 'req_'));
$envErr = ApiEnvelope::error('bad_req', '参数错误', ['field' => 'id']);
ok('ApiEnvelope::error 结构完整', $envErr['ok'] === false && $envErr['data'] === null && $envErr['error']['code'] === 'bad_req');

$oa = ApiDocs::generate();
ok('OpenAPI 升级至 3.1.0 并包含 ApiEnvelope 与 /api/v1/platform/contracts', ($oa['openapi'] ?? '') === '3.1.0' && isset($oa['components']['schemas']['ApiEnvelope']) && isset($oa['paths']['/api/v1/platform/contracts']));

// 起本地 php -S 测真实 HTTP 路由
$port = 8900 + (getmypid() % 800);
$desc = [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']];
$srv = @proc_open(
    [PHP_BINARY, '-S', '127.0.0.1:' . $port, $root . '/router.php'],
    $desc,
    $pipes,
    $root,
    array_merge($_ENV, [
        'OF_DATA_DIR'            => $tmp,
        'OF_UPLOAD_DIR'          => $tmp . '/uploads',
        'OF_GATEWAY_SECRET'      => $k2,
        'OF_GATEWAY_SECRET_PREV' => $k1,
    ])
);
$httpReady = false;
if (is_resource($srv)) {
    for ($i = 0; $i < 40; $i++) {
        $c = @fsockopen('127.0.0.1', $port, $e1, $e2, 0.2);
        if ($c) { fclose($c); $httpReady = true; break; }
        usleep(100000);
    }
}
if ($httpReady) {
    $httpGet = function (string $path, array $headers = []) use ($port): array {
        $hdrLines = [];
        foreach ($headers as $hk => $hv) $hdrLines[] = "{$hk}: {$hv}";
        $ctx = stream_context_create(['http' => [
            'ignore_errors' => true,
            'timeout'       => 5,
            'header'        => implode("\r\n", $hdrLines),
        ]]);
        $body = (string)@file_get_contents("http://127.0.0.1:{$port}{$path}", false, $ctx);
        $code = 0;
        $apiVer = '';
        foreach ($http_response_header ?? [] as $h) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $h, $m)) $code = (int)$m[1];
            if (stripos($h, 'X-OpenFlow-API-Version:') === 0) $apiVer = trim(substr($h, 23));
        }
        return ['code' => $code, 'api_version' => $apiVer, 'json' => json_decode($body, true), 'body' => $body];
    };

    $rContracts = $httpGet('/api/v1/platform/contracts');
    ok('GET /api/v1/platform/contracts 匿名返回 200 + 标准信封', $rContracts['code'] === 200 && $rContracts['api_version'] === '1.0' && !empty($rContracts['json']['ok']) && ($rContracts['json']['data']['dual_secret_rotation'] ?? false) === true);

    $rUnauth = $httpGet('/api/v1/platform/plugins');
    ok('GET /api/v1/platform/plugins 未登录严格 401 fail-closed', $rUnauth['code'] === 401 && ($rUnauth['json']['ok'] ?? true) === false && ($rUnauth['json']['error']['code'] ?? '') === 'unauthorized');

    // 用轮换前的旧密钥签发的 ForwardAuth 头访问 → 双活通过！
    $rDualAuth = $httpGet('/api/v1/platform/plugins', $hdrsOld);
    ok('GET /api/v1/platform/plugins 用轮换旧密钥 ForwardAuth 头返回 200', $rDualAuth['code'] === 200 && !empty($rDualAuth['json']['ok']) && ($rDualAuth['json']['data']['total'] ?? 0) >= 11);

    $rCaps = $httpGet('/api/v1/platform/capabilities', $hdrsNew);
    ok('GET /api/v1/platform/capabilities 返回全部标准能力槽（含 content_io 与 email_outreach）', $rCaps['code'] === 200 && count($rCaps['json']['data']['slots'] ?? []) === count(CapabilityProvider::SLOTS) && count($rCaps['json']['data']['slots'] ?? []) >= 12);

    $rEv = $httpGet('/api/v1/platform/events', $hdrsNew);
    ok('GET /api/v1/platform/events 返回驱动与队列状态', $rEv['code'] === 200 && ($rEv['json']['data']['driver'] ?? '') === 'file_outbox');

    $rStore = $httpGet('/api/v1/platform/storage', $hdrsNew);
    ok('GET /api/v1/platform/storage 返回存储驱动与迁移状态', $rStore['code'] === 200 && ($rStore['json']['data']['driver'] ?? '') === 'sqlite');

    $r404 = $httpGet('/api/v1/platform/nonexistent', $hdrsNew);
    ok('GET /api/v1/platform/nonexistent 返回 404 标准错误信封', $r404['code'] === 404 && ($r404['json']['error']['code'] ?? '') === 'not_found');

    proc_terminate($srv);
    proc_close($srv);
} else {
    ok('本地 HTTP 服务器启动成功', false, '无法绑定端口 ' . $port);
}

echo "\n── 5. 脚手架 /svc/ 修复 + Manifest v2→v3 平滑迁移 + 弃用提示 ──\n";
$scafBase = $tmp . '/scaf-plugins';
@mkdir($scafBase, 0777, true);
$scafPy = PluginScaffolder::scaffold('demo-svc-py', ['runtime' => 'service', 'lang' => 'python', 'base_dir' => $scafBase]);
$scafManifest = json_decode((string)file_get_contents($scafBase . '/demo-svc-py/openflow-plugin.json'), true);
ok('Python Service 脚手架生成 /svc/ 路径（不再生成 /p/）', ($scafManifest['mount']['subs'][0]['path'] ?? '') === '/svc/demo-svc-py/');
ok('Python Service 脚手架通过 validate 0 错误', PluginScaffolder::validate($scafBase . '/demo-svc-py')['ok'] === true);

// 注入违规 /p/ 路径应被 validate 拦截
$badDir = $scafBase . '/bad-prefix';
@mkdir($badDir, 0777, true);
$badManifest = $scafManifest;
$badManifest['id'] = 'bad-prefix';
$badManifest['mount']['subs'][0]['path'] = '/p/bad-prefix/';
file_put_contents($badDir . '/openflow-plugin.json', json_encode($badManifest));
$badVal = PluginScaffolder::validate($badDir);
ok('validate 拦截 /p/ 服务前缀防与 ProDeck 撞车', $badVal['ok'] === false && str_contains(implode(' ', $badVal['errors']), '/svc/'));

// v2 → v3 平滑迁移
$legacyDir = $scafBase . '/legacy-v2';
@mkdir($legacyDir, 0777, true);
file_put_contents($legacyDir . '/plugin.json', json_encode([
    'id'          => 'legacy-v2',
    'name'        => 'Legacy V2 Plugin',
    'version'     => '1.2.3',
    'description' => '旧版插件',
]));
file_put_contents($legacyDir . '/plugin.php', "<?php\ndeclare(strict_types=1);\nPluginSystem::register_api_route('legacy-v2', 'GET', 'ping', fn() => ['ok' => true]);\n");

// 未迁移前由 PluginSystem 读取时应带 deprecation_notice
putenv('OF_PLUGINS_DIR=' . $scafBase);
PluginSystem::reset_for_test();
PluginSystem::load_plugins();
$legacyMeta = PluginSystem::get_plugins()['legacy-v2'] ?? [];
ok('v2 插件自动附加 12 个月弃用过渡提示', ($legacyMeta['schema_version'] ?? 0) === 2 && str_contains((string)($legacyMeta['deprecation_notice'] ?? ''), 'bin/of plugin migrate'));
putenv('OF_PLUGINS_DIR=');
PluginSystem::reset_for_test();

$migDry = PluginScaffolder::migrateV2ToV3($legacyDir, true);
ok('v2→v3 迁移 dry-run 不写入文件且推导 api 权限', $migDry['ok'] === true && !is_file($legacyDir . '/openflow-plugin.json') && in_array('api', $migDry['manifest']['permissions'] ?? [], true));

$migReal = PluginScaffolder::migrateV2ToV3($legacyDir, false);
ok('v2→v3 正式迁移生成合法 v3 清单并保留旧 plugin.json', $migReal['ok'] === true && is_file($legacyDir . '/openflow-plugin.json') && is_file($legacyDir . '/plugin.json') && PluginScaffolder::validate($legacyDir)['ok'] === true);

echo "\n── 6. ApiPolicy 登记守卫 + CLI 端到端 ──\n";
ok('主仓全部 api/*.php 均已显式登记在 ApiPolicy', api_policy_unregistered_endpoints($root . '/api') === []);
$fakeApiDir = $tmp . '/fake-api';
@mkdir($fakeApiDir, 0777, true);
file_put_contents($fakeApiDir . '/rogue-unreviewed.php', "<?php\n");
ok('新建未登记 api/*.php 会被 api_policy_unregistered_endpoints 捕获', api_policy_unregistered_endpoints($fakeApiDir) === ['rogue-unreviewed']);

$runCli = function (string $args) use ($root, $tmp): array {
    $cmd = 'OF_DATA_DIR=' . escapeshellarg($tmp) . ' OF_UPLOAD_DIR=' . escapeshellarg($tmp . '/uploads')
        . ' ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/bin/of') . ' ' . $args . ' 2>&1';
    $out = (string)@shell_exec($cmd);
    return ['raw' => $out, 'json' => json_decode($out, true)];
};
$cliMig = $runCli('migrate status');
ok('CLI `bin/of migrate status` 输出有效 JSON', !empty($cliMig['json']['ok']) && ($cliMig['json']['driver'] ?? '') === 'sqlite');
$cliEv = $runCli('events stats');
ok('CLI `bin/of events stats` 输出有效 JSON', !empty($cliEv['json']['ok']) && ($cliEv['json']['driver'] ?? '') === 'file_outbox');
$cliAuth = $runCli('auth status');
ok('CLI `bin/of auth status` 汇报双活密钥已激活', !empty($cliAuth['json']['ok']) && ($cliAuth['json']['dual_secret_active'] ?? false) === true);

echo "\n";
echo $fail === 0 ? "✅ 长期演进契约测试全部通过（{$pass}）\n" : "❌ 失败 {$fail} / 通过 {$pass}\n";
exec('rm -rf ' . escapeshellarg($tmp));
exit($fail === 0 ? 0 : 1);
