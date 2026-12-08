<?php
declare(strict_types=1);
/**
 * Milestone 2 旗舰插件全链路契约测试（6 个真实插件 × 三类运行时 × 跨插件 EventBus 联动）
 *   php tests/milestone2_plugins_test.php
 *
 * 覆盖：
 *  1. 6 个新插件全部被 PluginSystem v3 发现，且默认关闭（零侵入）
 *  2. 一键开启全部 6 个插件 → 精准挂载到对应 TIPS 区域（touch/sales/studio）
 *  3. PayFlow Webhook（HMAC 验签 + 会员升级 + 幂等去重 + 退款撤权 + 触发 LinkTo 成交播报 + MCP 查权益）
 *  4. WebsFlow（页面同步入库 + 能力槽接管 + MCP 查询 + 微前端宿主容器渲染）
 *  5. Litmus（配对码深链 + PAT 兑换与校验）
 *  6. LinkTo（EventBus 草稿事件自动入队 + 带签名预览校验 + 批准发布真正把文章改为 published）
 *  7. Liana（OpenFlow 知识库 + 文章 + 术语单向只读导出 + ETag）
 *  8. ZeroZen（网页剪藏入知识库 + 去重 + 广播 clip.captured 事件）
 */

$tmp = sys_get_temp_dir() . '/of-m2-' . getmypid();
@mkdir($tmp . '/members', 0777, true);
@mkdir($tmp . '/articles', 0777, true);
@mkdir($tmp . '/knowledge', 0777, true);

putenv('OF_DATA_DIR=' . $tmp);
putenv('OF_UPLOAD_DIR=' . $tmp . '/uploads');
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

$m2Ids = [
    'connector-litmus',
    'connector-linkto',
    'connector-liana',
    'connector-zerozen',
    'payflow-commerce',
    'websflow-builder',
];

echo "Milestone 2 旗舰插件全链路契约\n";

// ── 1. 默认发现且默认关闭（零侵入）──
echo "\n── 1. 发现与默认关闭 ──\n";
EventBus::reset();
CapabilityProvider::reset();
PluginSystem::reset_for_test();
PluginSystem::load_plugins();

$all = PluginSystem::get_plugins();
foreach ($m2Ids as $id) {
    check("已发现 {$id} 且默认关闭", isset($all[$id]) && empty($all[$id]['enabled']));
}

// ── 2. 全部开启并按 TIPS 区挂载 ──
echo "\n── 2. 开启后按 TIPS 区精准挂载 ──\n";
foreach ($m2Ids as $id) {
    PluginSystem::toggle_plugin($id, true);
}
EventBus::reset();
CapabilityProvider::reset();
PluginSystem::reset_for_test();
PluginSystem::load_plugins();

$salesMenus  = array_column(PluginSystem::get_admin_menus_for_area('sales'), 'id');
$touchMenus  = array_column(PluginSystem::get_admin_menus_for_area('touch'), 'id');
$studioMenus = array_column(PluginSystem::get_admin_menus_for_area('studio'), 'id');
check('payflow-commerce 挂入 sales 区', in_array('payflow-commerce', $salesMenus, true));
check('websflow-builder 与 connector-zerozen 挂入 touch 区', in_array('websflow-builder', $touchMenus, true) && in_array('connector-zerozen', $touchMenus, true));
check('Litmus/LinkTo/Liana 挂入 studio 区', in_array('connector-litmus', $studioMenus, true) && in_array('connector-linkto', $studioMenus, true) && in_array('connector-liana', $studioMenus, true));

// 准备测试数据：1 个会员 + 1 篇草稿文章 + 1 篇已发布文章 + 1 篇知识库文档
json_write($tmp . '/members/index.json', [
    ['id' => 'mem_1', 'email' => 'buyer@example.com', 'name' => '测试买家', 'level' => 'free', 'status' => 'active'],
]);
json_write($tmp . '/articles/index.json', [
    ['id' => 'art_draft_1', 'title' => '待审测试文章', 'content' => '<p>正文内容</p>', 'status' => 'draft', 'tags' => ['GEO'], 'created_at' => '2026-12-07 10:00:00', 'updated_at' => '2026-12-07 10:00:00'],
    ['id' => 'art_pub_1', 'title' => '已发布增长指南', 'content' => '<p>OpenFlow 增长系统实战</p>', 'seo_desc' => '一人公司增长实践', 'status' => 'published', 'tags' => ['TIPS'], 'created_at' => '2026-12-07 09:00:00', 'updated_at' => '2026-12-07 09:00:00'],
]);
json_write($tmp . '/knowledge/index.json', [
    ['id' => 'kb_1', 'title' => 'TIPS 方法论', 'content' => 'Touch Insight Personalize Sell 四力闭环', 'tags' => ['方法论'], 'updated_at' => '2026-12-07 11:00:00'],
]);

// ── 3. PayFlow 商业收款 + 会员权益状态机 + 跨插件触发 LinkTo 播报 + MCP ──
echo "\n── 3. PayFlow Webhook + 权益升级/撤权 + LinkTo 联动 + MCP ──\n";
FamilyBridge::saveConfig('payflow-commerce', [
    'upstream'       => 'http://127.0.0.1:8787',
    'webhook_secret' => 'pf_sec_test',
    'sku_level_map'  => ['openflow_solo' => 'solo'],
]);
$paidPayload = json_encode([
    'id'              => 'evt_pf_1',
    'type'            => 'order.paid',
    'idempotency_key' => 'order.paid:ORD20261208:1',
    'subject'         => ['email' => 'buyer@example.com'],
    'data'            => ['order_no' => 'ORD20261208', 'product_slug' => 'openflow_solo', 'amount' => 99],
], JSON_UNESCAPED_UNICODE);

$badRes = payflow_handle_webhook($paidPayload, 'bad_signature', 'pf_sec_test');
check('PayFlow 错误 HMAC 签名被拒绝 401', !$badRes['ok'] && $badRes['status'] === 401);

$goodSig = hash_hmac('sha256', $paidPayload, 'pf_sec_test');
$okRes = payflow_handle_webhook($paidPayload, $goodSig, 'pf_sec_test', 'order.paid', 'order.paid:ORD20261208:1');
check('PayFlow 正确 HMAC 处理成功并升级为 solo', !empty($okRes['ok']) && ($okRes['entitlement']['level'] ?? '') === 'solo' && !empty($okRes['entitlement']['active']));

$dupRes = payflow_handle_webhook($paidPayload, $goodSig, 'pf_sec_test', 'order.paid', 'order.paid:ORD20261208:1');
check('PayFlow 相同幂等键自动去重', !empty($dupRes['ok']) && !empty($dupRes['deduped']));

$memAfter = json_read($tmp . '/members/index.json');
check('OpenFlow 本地会员等级同步升级为 solo', ($memAfter[0]['level'] ?? '') === 'solo');

// 跨插件 EventBus 联动：PayFlow order.paid 自动驱动 LinkTo 生成成交通知！
$linktoItems = json_read(linkto_queue_file());
check('PayFlow 成交经 EventBus 自动写入 LinkTo 通知队列', count($linktoItems) >= 1 && str_contains((string)($linktoItems[0]['title'] ?? ''), 'ORD20261208'));

// MCP 工具核验付费权益
$mcpTools = PluginSystem::mcp_tools();
check('PayFlow 已向 MCP 注册 payflow_entitlement_check', isset($mcpTools['payflow_entitlement_check']));
$mcpOut = call_user_func($mcpTools['payflow_entitlement_check']['cb'], ['email' => 'buyer@example.com']);
check('MCP 工具返回 active=true & level=solo', !empty($mcpOut['active']) && ($mcpOut['level'] ?? '') === 'solo');

// 退款撤权回落 free
$refPayload = json_encode([
    'id'              => 'evt_pf_2',
    'type'            => 'order.refunded',
    'idempotency_key' => 'order.refunded:ORD20261208:1',
    'subject'         => ['email' => 'buyer@example.com'],
    'data'            => ['order_no' => 'ORD20261208', 'product_slug' => 'openflow_solo', 'amount' => 99],
], JSON_UNESCAPED_UNICODE);
$refRes = payflow_handle_webhook($refPayload, hash_hmac('sha256', $refPayload, 'pf_sec_test'), 'pf_sec_test');
$memRefund = json_read($tmp . '/members/index.json');
check('退款自动撤权并降级会员为 free', !empty($refRes['ok']) && ($memRefund[0]['level'] ?? '') === 'free');

// ── 4. WebsFlow 落地页同步 + 能力槽 + MCP + 微前端宿主容器 ──
echo "\n── 4. WebsFlow 落地页同步 + 能力槽 + MCP + 微前端 ──\n";
$wfSync = CapabilityProvider::dispatch('landing', 'sync', [
    'slug'       => 'summer-launch',
    'title'      => '夏季投放落地页',
    'hosted_url' => 'https://nownexts.com/webflow/p/abc',
    'template'   => 'saas-hero',
    'html'       => '<!doctype html><html><body><h1>Launch</h1></body></html>',
]);
check('CapabilityProvider landing 由 websflow-builder 接管', !empty($wfSync['ok']) && $wfSync['provider'] === 'websflow-builder');
check('单文件 HTML 落盘成功', is_file($tmp . '/plugins/websflow-builder/html/summer-launch.html'));
check('WebsFlow 已注册 MCP 工具 websflow_list_pages', isset($mcpTools['websflow_list_pages']));
$wfList = call_user_func($mcpTools['websflow_list_pages']['cb'], []);
check('MCP websflow_list_pages 返回已同步页面', count($wfList['pages'] ?? []) === 1 && ($wfList['pages'][0]['slug'] ?? '') === 'summer-launch');
$embedHtml = FamilyBridge::renderEmbeddedHost('websflow-builder', '/svc/websflow/', ['title' => 'WebsFlow']);
check('微前端宿主容器含 openflow-bridge.js 与 iframe', str_contains($embedHtml, 'openflow-bridge.js') && str_contains($embedHtml, 'of-frame-websflow-builder'));

// ── 5. Litmus 快速关联（配对码 + PAT）──
echo "\n── 5. Litmus 快速关联 ──\n";
$adminActor = ['actor_type' => 'admin', 'id' => 'admin:seveno', 'role' => 'admin'];
$litPair = FamilyBridge::issuePairingCode('connector-litmus', $adminActor, ['admin.link', 'kb.read'], 60, 'litmus');
$litRed = FamilyBridge::redeemPairingCode('connector-litmus', $litPair['code'], 'MacBook Pro');
check('Litmus 配对码与深链签发并兑换 PAT 成功', !empty($litRed['ok']) && str_starts_with($litPair['deep_link'], 'litmus://connect?'));
check('Litmus PAT 通过 admin.link 鉴权', FamilyBridge::verifyClientToken('connector-litmus', (string)$litRed['token'], 'admin.link') !== null);

// ── 6. LinkTo 草稿预览 + 一键批准发布真改文章状态 ──
echo "\n── 6. LinkTo 通知预览与一键发布确认 ──\n";
EventBus::publish('content.draft.created', [
    'article_id' => 'art_draft_1',
    'title'      => '待审测试文章',
    'content'    => '<p>草稿全文预览</p>',
], 'openflow');
$ltQueue = json_read(linkto_queue_file());
$draftNotice = $ltQueue[0] ?? [];
check('草稿事件自动写入 LinkTo 待发布队列', ($draftNotice['kind'] ?? '') === 'publish_approval' && ($draftNotice['target_id'] ?? '') === 'art_draft_1');
check('生成带签名的 preview_url', str_contains((string)($draftNotice['preview_url'] ?? ''), 'sig='));

// 模拟 LinkTo 批准发布：配对拿 PAT → 调用插件 API action 路由
$ltPair = FamilyBridge::issuePairingCode('connector-linkto', $adminActor, ['notify.read', 'publish.approve'], 60, 'linkto');
$ltRed = FamilyBridge::redeemPairingCode('connector-linkto', $ltPair['code'], 'LinkTo Desktop');
$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . (string)$ltRed['token'];
$_POST = ['id' => (string)$draftNotice['id'], 'decision' => 'approve_publish'];
ob_start();
$dispatched = PluginSystem::dispatch_api_route('connector-linkto', 'POST', 'action');
$actionOut = json_decode((string)ob_get_clean(), true);
unset($_SERVER['HTTP_AUTHORIZATION'], $_POST);
check('LinkTo action API 路由分发并批准成功', $dispatched && !empty($actionOut['ok']) && !empty($actionOut['data']['published_article']));
$artsAfter = json_read($tmp . '/articles/index.json');
check('目标文章在 articles/index.json 中已真实变为 published', ($artsAfter[0]['status'] ?? '') === 'published');

// ── 7. Liana 把 OpenFlow 作为只读知识库 ──
echo "\n── 7. Liana OpenFlow 知识库同步 ──\n";
$kbRes = CapabilityProvider::dispatch('knowledge_sync', 'export', []);
$bundle = $kbRes['data'] ?? [];
check('Liana 知识包导出成功且标记单向只读', !empty($kbRes['ok']) && ($bundle['direction'] ?? '') === 'openflow_to_liana_readonly');
check('包含 12 条家族术语词条', count($bundle['terms'] ?? []) === 12);
check('包含知识库文档与已发布文章片段', count($bundle['snippets'] ?? []) >= 2 && !empty($bundle['etag']));

// ── 8. ZeroZen 网页剪藏打通 OpenFlow 来源库 ──
echo "\n── 8. ZeroZen 网页剪藏入库与事件广播 ──\n";
$clipEvents = 0;
EventBus::subscribe('clip.captured', function () use (&$clipEvents): void { $clipEvents++; }, 'test-listener');
$clip1 = CapabilityProvider::dispatch('web_clip', 'capture', [
    'url'     => 'https://example.com/growth-article',
    'title'   => '一篇优质增长拆解',
    'excerpt' => '核心要点：单点突破 + 复利沉淀',
    'tags'    => ['增长', '案例'],
    'target'  => 'source_material',
]);
check('ZeroZen 网页剪藏成功入库并广播 clip.captured', !empty($clip1['ok']) && $clipEvents === 1);
$kbAfterClip = json_read($tmp . '/knowledge/index.json');
$foundClipInKb = false;
foreach ($kbAfterClip as $d) {
    if (is_array($d) && ($d['source'] ?? '') === 'zerozen_clip') $foundClipInKb = true;
}
check('source_material 剪藏已自动沉淀进 OpenFlow 知识库', $foundClipInKb);
$clip2 = zerozen_save_clip(['url' => 'https://example.com/growth-article', 'title' => '重复剪藏', 'target' => 'source_material']);
check('同一 URL 剪藏自动去重覆盖不产生重复记录', !empty($clip2['ok']) && !empty($clip2['deduped']));

// 清理临时目录
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmp, RecursiveDirectoryIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
foreach ($it as $f) { $f->isDir() ? @rmdir($f->getRealPath()) : @unlink($f->getRealPath()); }
@rmdir($tmp);

echo "\n{$pass} passed · {$fail} failed\n";
exit($fail ? 1 : 0);
