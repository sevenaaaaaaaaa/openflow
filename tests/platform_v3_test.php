<?php
declare(strict_types=1);
/**
 * OpenFlow Platform v3 底座契约测试（覆盖 B1–B5 排雷 + 跨语言插件系统 + EventBus + CapabilityProvider + FamilyBridge）
 *   php tests/platform_v3_test.php
 *
 * 严格使用临时目录 OF_DATA_DIR / OF_PLUGINS_DIR，零污染仓库 data/ 与 plugins/。
 */

$tmp = sys_get_temp_dir() . '/of-plat-v3-' . getmypid();
$mockPlugins = $tmp . '/plugins';
@mkdir($tmp . '/members', 0777, true);
@mkdir($mockPlugins . '/mock-websflow', 0777, true);
@mkdir($mockPlugins . '/mock-litmus', 0777, true);
@mkdir($mockPlugins . '/mock-legacy', 0777, true);

putenv('OF_DATA_DIR=' . $tmp);
putenv('OF_UPLOAD_DIR=' . $tmp . '/uploads');
putenv('OF_PLUGINS_DIR=' . $mockPlugins);
$_SERVER['HTTP_HOST'] = 'localhost';
$_SERVER['REQUEST_URI'] = '/t';

require_once __DIR__ . '/../admin/config.php';
require_once __DIR__ . '/../lib/MatrixTicket.php';
require_once __DIR__ . '/../lib/EventBus.php';
require_once __DIR__ . '/../lib/CapabilityProvider.php';
require_once __DIR__ . '/../lib/FamilyBridge.php';
require_once __DIR__ . '/../lib/PluginSystem.php';

$pass = 0; $fail = 0;
function check(string $name, bool $ok, string $detail = ''): void {
    global $pass, $fail;
    if ($ok) { $pass++; echo "  ✓ {$name}\n"; }
    else { $fail++; echo "  ✗ {$name}" . ($detail !== '' ? " — {$detail}" : '') . "\n"; }
}

echo "OpenFlow Platform v3 底座契约\n";

// ── 1. B3：json_write 原子写 + json_update 并发锁原语 ──
echo "\n── 1. B3 原子 JSON 写与串行更新 ──\n";
$jf = $tmp . '/atomic.json';
check('json_write 原子落盘成功', json_write($jf, ['count' => 1, 'label' => '中文测试']));
check('无残留临时文件', empty(glob($jf . '.tmp.*')));
check('json_read 读回一致', (json_read($jf)['count'] ?? 0) === 1);
$upd = json_update($jf, function (array $cur): array {
    $cur['count'] = (int)($cur['count'] ?? 0) + 10;
    return $cur;
});
check('json_update 读改写生效', !empty($upd['ok']) && ($upd['data']['count'] ?? 0) === 11);
check('磁盘数据同步更新', (json_read($jf)['count'] ?? 0) === 11);

// ── 2. B1：统一主体（admin + member 均可走 MatrixTicket SSO 与 ForwardAuth 签名）──
echo "\n── 2. B1 统一主体与 ForwardAuth 签名 ──\n";
$_SESSION['admin_login'] = true;
$_SESSION['admin_user'] = 'seveno';
$_SESSION['admin_role'] = 'admin';
$adminActor = matrix_current_actor();
check('后台管理员解析为 admin 主体', ($adminActor['actor_type'] ?? '') === 'admin' && ($adminActor['id'] ?? '') === 'admin:seveno');

$issue = matrix_client_issue_secret('mflow', 'https://mflow.example.com');
$enter = matrix_enter('mflow', '/console');
check('管理员可直接签发 MatrixTicket', !empty($enter['ok']) && str_contains((string)($enter['redirect'] ?? ''), 'ticket=mkt_'));
parse_str((string)parse_url((string)($enter['redirect'] ?? ''), PHP_URL_QUERY), $q);
$red = matrix_redeem((string)($q['ticket'] ?? ''), 'mflow', (string)$issue['secret']);
check('兑换保留 actor_type=admin 与 role=admin', !empty($red['ok']) && ($red['user']['actor_type'] ?? '') === 'admin' && ($red['user']['role'] ?? '') === 'admin');

$signed = FamilyBridge::buildActorHeaders($adminActor, 'test_gw_secret');
check('ForwardAuth 签名头校验通过', FamilyBridge::verifyActorHeaders($signed, 'test_gw_secret'));
$tampered = $signed;
$tampered['X-OpenFlow-Role'] = 'guest';
check('篡改角色头签名校验拒绝', !FamilyBridge::verifyActorHeaders($tampered, 'test_gw_secret'));

// ── 3. Platform v3 插件清单（三运行时 + TIPS 区域挂载 + 内置开关）──
echo "\n── 3. Platform v3 插件加载、TIPS 挂载与启停 ──\n";
file_put_contents($mockPlugins . '/mock-websflow/openflow-plugin.json', json_encode([
    'schema_version'     => 3,
    'id'                 => 'mock-websflow',
    'name'               => '魔块 WebsFlow',
    'version'            => '4.42.0',
    'category'           => 'flow',
    'runtime'            => 'service',
    'enabled_by_default' => true,
    'mount'              => [
        'area'  => 'touch',
        'group' => '页面与落地页',
        'label' => '魔块工场',
        'subs'  => [
            ['id' => 'editor', 'label' => '编辑器', 'ui' => 'embedded', 'path' => '/svc/websflow/editor'],
        ],
    ],
    'service'            => ['health' => '/api/health', 'default_upstream' => 'http://127.0.0.1:3001'],
    'events'             => ['subscribes' => ['commerce.*'], 'webhook_path' => '/api/openflow/events'],
    'permissions'        => ['menu', 'page', 'events.sub', 'api'],
], JSON_UNESCAPED_UNICODE));

file_put_contents($mockPlugins . '/mock-litmus/openflow-plugin.json', json_encode([
    'schema_version'     => 3,
    'id'                 => 'mock-litmus',
    'name'               => '鹿蕊连接器',
    'version'            => '1.0.0',
    'category'           => 'studio',
    'runtime'            => 'client',
    'enabled_by_default' => false,
    'mount'              => ['area' => 'studio', 'label' => '鹿蕊关联'],
    'permissions'        => ['menu', 'page', 'api'],
], JSON_UNESCAPED_UNICODE));

// 老式 v2 php-inproc 插件兼容性测试
file_put_contents($mockPlugins . '/mock-legacy/plugin.json', json_encode([
    'id' => 'mock-legacy', 'name' => '传统插件', 'version' => '1.0.0', 'enabled_by_default' => true, 'permissions' => ['menu'],
], JSON_UNESCAPED_UNICODE));
file_put_contents($mockPlugins . '/mock-legacy/plugin.php', "<?php\nPluginSystem::register_admin_menu(['id'=>'mock-legacy','label'=>'传统菜单']);\n");

EventBus::reset();
PluginSystem::reset_for_test();
PluginSystem::load_plugins();

$allPlugs = PluginSystem::get_plugins();
check('发现全部 3 类插件（service/client/php-inproc）', count($allPlugs) === 3, '实际 ' . count($allPlugs));
check('service 插件无需 plugin.php 自动挂入 touch 区', count(PluginSystem::get_admin_menus_for_area('touch')) === 1);
check('未启用的 client 插件不挂载菜单', count(PluginSystem::get_admin_menus_for_area('studio')) === 0);
check('老式 v2 插件保留在底部默认区', count(PluginSystem::get_admin_menus_for_area(null)) === 1);
check('内置插件支持直接 toggle_plugin 开启', PluginSystem::toggle_plugin('mock-litmus', true));
check('开启后 is_enabled 返回 true', PluginSystem::is_enabled('mock-litmus'));
check('关闭 mock-websflow 成功', PluginSystem::toggle_plugin('mock-websflow', false));

// 重载验证：关闭后彻底消失，开启后自动挂载
EventBus::reset();
PluginSystem::reset_for_test();
PluginSystem::load_plugins();
check('重载后关闭的 Flow 插件从 touch 区彻底消失', count(PluginSystem::get_admin_menus_for_area('touch')) === 0);
check('重载后开启的 Studio 插件挂入 studio 区', count(PluginSystem::get_admin_menus_for_area('studio')) === 1);

// 重新打开 mock-websflow 测 EventBus 远端订阅
PluginSystem::toggle_plugin('mock-websflow', true);
EventBus::reset();
PluginSystem::reset_for_test();
PluginSystem::load_plugins();

// ── 4. B5：EventBus CloudEvents 幂等、通配订阅、异步 Outbox 与死信重试 ──
echo "\n── 4. B5 EventBus 发布/幂等/重试/死信 ──\n";
$localHit = 0;
EventBus::subscribe('commerce.*', function (array $env) use (&$localHit): void {
    if (($env['specversion'] ?? '') === '1.0') $localHit++;
}, 'test-local');

$pub1 = EventBus::publish('commerce.order.paid', ['order_id' => 'ord_1', 'amount' => 9900], 'plugin:payflow', 'idem_ord_1');
check('事件发布成功且命中本地+远端订阅', !empty($pub1['ok']) && $pub1['local_ran'] === 1 && $pub1['queued'] === 1 && $localHit === 1);

$pubDup = EventBus::publish('commerce.order.paid', ['order_id' => 'ord_1'], 'plugin:payflow', 'idem_ord_1');
check('同 idempotency_key 自动去重不重复投递', !empty($pubDup['deduped']) && $pubDup['queued'] === 0 && $localHit === 1);

$dr1 = EventBus::drain(10, fn(array $job): array => ['ok' => true, 'status' => 200]);
check('Worker drain 成功投递并清空 Outbox', $dr1['delivered'] === 1 && $dr1['remaining'] === 0);

// 测试失败重试 → 3 次进入死信队列
EventBus::publish('commerce.refunded', ['order_id' => 'ord_2'], 'plugin:payflow', 'idem_ord_2');
$failDispatcher = fn(array $job): array => ['ok' => false, 'status' => 502, 'error' => 'upstream down'];
$d1 = EventBus::drain(10, $failDispatcher);
check('首次失败进入重试', $d1['retried'] === 1 && $d1['dead'] === 0);
// 强行将 next_try_at 调回过去以测后续重试与死信
for ($r = 0; $r < 2; $r++) {
    json_update(EventBus::outboxFile(), function (array $q): array {
        foreach ($q as $i => $j) $q[$i]['next_try_at'] = time() - 1;
        return $q;
    });
    $dLast = EventBus::drain(10, $failDispatcher);
}
check('3 次失败后转入死信队列', ($dLast['dead'] ?? 0) === 1 && EventBus::stats()['dead_letter_count'] === 1);

// ── 5. CapabilityProvider 接管与优雅降级 ──
echo "\n── 5. CapabilityProvider 接管与优雅降级 ──\n";
CapabilityProvider::reset();
CapabilityProvider::register('billing', 'native', fn(string $act, array $p) => ['ok' => true, 'data' => ['via' => 'native', 'act' => $act]], 10);
CapabilityProvider::register('billing', 'payflow-commerce', fn(string $act, array $p) => $act === 'fail_me' ? ['fallback' => true, 'error' => 'offline'] : ['ok' => true, 'data' => ['via' => 'payflow']], 50);

$r1 = CapabilityProvider::dispatch('billing', 'checkout', ['sku' => 'pro']);
check('高优先级插件自动接管能力槽', !empty($r1['ok']) && $r1['provider'] === 'payflow-commerce' && !$r1['degraded']);
$r2 = CapabilityProvider::dispatch('billing', 'fail_me', []);
check('插件要求降级时无损回退原生实现', !empty($r2['ok']) && $r2['provider'] === 'native' && $r2['degraded']);
CapabilityProvider::unregisterProvider('payflow-commerce');
$r3 = CapabilityProvider::dispatch('billing', 'checkout', []);
check('注销插件后自动回到原生默认', !empty($r3['ok']) && $r3['provider'] === 'native');

// ── 6. Client 桌面连接器一次性配对码与 PAT Token 鉴权 ──
echo "\n── 6. Client 连接器配对与 PAT 鉴权 ──\n";
$pair = FamilyBridge::issuePairingCode('connector-litmus', $adminActor, ['kb.read', 'admin.link'], 60, 'litmus');
check('签发配对码与 litmus:// 深链', !empty($pair['ok']) && str_starts_with($pair['code'], 'ofp_') && str_starts_with($pair['deep_link'], 'litmus://connect?'));
$redeemed = FamilyBridge::redeemPairingCode('connector-litmus', $pair['code'], 'MacBook Pro');
check('配对码成功兑换持久 PAT Token', !empty($redeemed['ok']) && str_starts_with((string)($redeemed['token'] ?? ''), 'ofc_'));
check('同配对码防重放拒绝', empty(FamilyBridge::redeemPairingCode('connector-litmus', $pair['code'])['ok']));
check('PAT Token 正确 scope 校验通过', FamilyBridge::verifyClientToken('connector-litmus', (string)$redeemed['token'], 'kb.read') !== null);
check('PAT Token 越权 scope 校验拒绝', FamilyBridge::verifyClientToken('connector-litmus', (string)$redeemed['token'], 'billing.write') === null);

// ── 7. Health 探针缓存与离线降级 ──
echo "\n── 7. Service 健康探针缓存与离线不抛错 ──\n";
$probeCalls = 0;
$h1 = FamilyBridge::health('mock-websflow', ['default_upstream' => 'http://127.0.0.1:3001'], true, function () use (&$probeCalls): array {
    $probeCalls++;
    return ['ok' => false, 'status' => 0, 'error' => 'connection refused'];
});
$h2 = FamilyBridge::health('mock-websflow', ['default_upstream' => 'http://127.0.0.1:3001'], false, function () use (&$probeCalls): array {
    $probeCalls++;
    return ['ok' => true, 'status' => 200];
});
check('离线返回 unreachable 不抛异常', !$h1['ok'] && $h1['status'] === 'unreachable');
check('60 秒内命中缓存不重复探测', $probeCalls === 1 && $h2['status'] === 'unreachable');

// 清理临时目录
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmp, RecursiveDirectoryIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
foreach ($it as $f) { $f->isDir() ? @rmdir($f->getRealPath()) : @unlink($f->getRealPath()); }
@rmdir($tmp);

echo "\n{$pass} passed · {$fail} failed\n";
exit($fail ? 1 : 0);
