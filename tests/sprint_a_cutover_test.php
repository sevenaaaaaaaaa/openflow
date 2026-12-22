<?php
declare(strict_types=1);
/**
 * Sprint A 业务主链路切流 + 统一 AI Gateway 契约测试
 *   php tests/sprint_a_cutover_test.php
 *
 * 覆盖：
 *  1. Billing 能力槽切流：CartSystem::cart_checkout() 优先走 PayFlow checkout、未配置自动温和回退、ledger 供 admin/orders.php 展示
 *  2. Courses 能力槽切流：LearnFlow 自动开课/结业/撤权同步驱动 course-player.php 学籍解锁判断
 *  3. Landing 能力槽切流：WebsFlow 同步落地页透出给 admin/landing-pages.php 合并管理
 *  4. Legacy UserLoop 平滑退役：userloop-tracker/bridge 默认关闭且标 deprecated，userloop-engine 幂等迁移旧配置
 *  5. 统一 AI Gateway（lib/AiGateway.php + api/ai-proxy.php）：
 *       - ApiPolicy 登记为 token 档
 *       - 匿名拒绝(401)、关闭插件拒绝(403)、插件 Bearer Token 放行、ForwardAuth 签名头放行
 *       - OpenAI 兼容 chat.completion 响应格式 + 按 (tenant_id, plugin_id) 记账到 ai-proxy-usage.json 与 AiBudget
 *       - 插件级日调用次数熔断返回 429 rate_limit_error
 *       - models 接口脱敏，绝不泄露 api_key
 */

$tmp = sys_get_temp_dir() . '/of-sa-cutover-' . getmypid();
@mkdir($tmp . '/uploads', 0777, true);
@mkdir($tmp . '/members', 0777, true);
@mkdir($tmp . '/courses', 0777, true);
@mkdir($tmp . '/shop', 0777, true);
@mkdir($tmp . '/plugins/userloop-tracker', 0777, true);
@mkdir($tmp . '/plugins/userloop-bridge', 0777, true);

// 提前写入旧 UserLoop 配置文件，用于验证启动时平滑自动迁移
file_put_contents($tmp . '/plugins/userloop-tracker/config.json', json_encode([
    'userloop_url'   => 'https://ul.example.com',
    'api_token'      => 'legacy_ul_tok_99',
    'forward_events' => true,
]));
file_put_contents($tmp . '/plugins/userloop-bridge/config.json', json_encode([
    'bridge_token' => 'legacy_bridge_tok_88',
]));

// 开启测试所需的 Platform v3 插件（保持 conflow-bridge 关闭以测试 403 拦截）
file_put_contents($tmp . '/plugins.json', json_encode([
    'enabled' => [
        'payflow-commerce'  => true,
        'websflow-builder'  => true,
        'learnflow-academy' => true,
        'userloop-engine'   => true,
        'mflow-geo'         => true,
        'conflow-bridge'    => false,
    ],
]));

putenv('OF_DATA_DIR=' . $tmp);
putenv('OF_UPLOAD_DIR=' . $tmp . '/uploads');
$_SERVER['HTTP_HOST'] = 'localhost';
$_SERVER['REQUEST_URI'] = '/t';

require_once __DIR__ . '/../admin/config.php';
require_once __DIR__ . '/../lib/EventBus.php';
require_once __DIR__ . '/../lib/CapabilityProvider.php';
require_once __DIR__ . '/../lib/FamilyBridge.php';
require_once __DIR__ . '/../lib/CartSystem.php';
require_once __DIR__ . '/../lib/ApiPolicy.php';
require_once __DIR__ . '/../lib/AiGateway.php';

$pass = 0; $fail = 0;
function check(string $name, bool $ok, string $detail = ''): void {
    global $pass, $fail;
    if ($ok) { $pass++; echo "  ✓ {$name}\n"; }
    else { $fail++; echo "  ✗ {$name}" . ($detail !== '' ? " — {$detail}" : '') . "\n"; }
}

echo "Sprint A 业务主链路切流与统一 AI Gateway 契约\n";

// ── 1. Billing 能力槽切流 ──
echo "\n── 1. Billing 能力槽切流（CartSystem + PayFlow + Orders）──\n";
$fb = CapabilityProvider::dispatch('billing', 'checkout', ['order_id' => 'ord_fb', 'amount' => 99]);
check('PayFlow 未配地址时 billing checkout 自动温和回退', !empty($fb['fallback']) || empty($fb['ok']));

FamilyBridge::saveConfig('payflow-commerce', [
    'public_url'     => 'https://pay.example.com',
    'webhook_secret' => 'pf_cutover_sec',
    'sku_level_map'  => ['ai-camp' => 'vip'],
]);
cart_clear();
json_write(DATA_DIR . '/courses/index.json', [['id' => 'ai-camp']]);
json_write(DATA_DIR . '/shop/settings.json', ['course_prices' => ['ai-camp' => 299]]);
cart_add('ai-camp', 'course', 'AI 增长实战营', 299.0, 1);
$co = cart_checkout('mem_cut_1');
check('cart_checkout 自动切流至 PayFlow 收银台', !empty($co['ok'])
    && ($co['provider'] ?? '') === 'payflow-commerce'
    && str_starts_with((string)($co['pay_url'] ?? ''), 'https://pay.example.com/checkout?'));

$whBody = (string)json_encode([
    'type'            => 'order.paid',
    'idempotency_key' => 'pf_cut_001',
    'subject'         => ['email' => 'student@example.com'],
    'data'            => ['order_no' => 'ORD-CUT-01', 'product_slug' => 'ai-camp', 'amount' => 299],
]);
FamilyBridge::saveConfig('learnflow-academy', ['sku_course_map' => ['ai-camp' => 'ai-growth-camp']]);
$whRes = payflow_handle_webhook($whBody, hash_hmac('sha256', $whBody, 'pf_cutover_sec'), 'pf_cutover_sec');
$ledgerRes = CapabilityProvider::dispatch('billing', 'ledger', ['limit' => 10]);
check('billing ledger 能力槽返回 PayFlow 同步交易（供 admin/orders.php 展示）',
    !empty($whRes['ok']) && !empty($ledgerRes['ok']) && count((array)($ledgerRes['data'] ?? [])) === 1);

// ── 2. Courses 能力槽切流 ──
echo "\n── 2. Courses 能力槽切流（LearnFlow 学籍 → course-player.php）──\n";
$enrStatus = CapabilityProvider::dispatch('courses', 'status', ['email' => 'student@example.com']);
check('PayFlow 成交后 courses 能力槽返回 active 学籍',
    !empty($enrStatus['ok']) && ($enrStatus['data'][0]['course_slug'] ?? '') === 'ai-growth-camp'
    && ($enrStatus['data'][0]['status'] ?? '') === 'active');

$cpSrc = (string)file_get_contents(__DIR__ . '/../course-player.php');
check('course-player.php 已接入 CapabilityProvider courses 学籍鉴权',
    str_contains($cpSrc, "CapabilityProvider::dispatch('courses', 'status'"));

// ── 3. Landing 能力槽切流 ──
echo "\n── 3. Landing 能力槽切流（WebsFlow → admin/landing-pages.php）──\n";
$wfSync = CapabilityProvider::dispatch('landing', 'sync', [
    'slug'       => 'spring-campaign',
    'title'      => '春季获客落地页',
    'hosted_url' => 'https://example.com/lp/spring',
    'template'   => 'hero-v2',
]);
$wfList = CapabilityProvider::dispatch('landing', 'list', []);
check('landing 能力槽同步并返回 WebsFlow 页面清单',
    !empty($wfSync['ok']) && !empty($wfList['ok']) && ($wfList['data'][0]['slug'] ?? '') === 'spring-campaign');

$lpAdminSrc = (string)file_get_contents(__DIR__ . '/../admin/landing-pages.php');
check('admin/landing-pages.php 合并展示外部 landing 能力槽页面',
    str_contains($lpAdminSrc, "CapabilityProvider::dispatch('landing', 'list'"));

// ── 4. Legacy UserLoop 退役与平滑配置迁移 ──
echo "\n── 4. Legacy UserLoop 平滑退役与配置自动迁移 ──\n";
$oldTrackerMeta = json_decode((string)file_get_contents(__DIR__ . '/../plugins/userloop-tracker/plugin.json'), true);
$oldBridgeMeta  = json_decode((string)file_get_contents(__DIR__ . '/../plugins/userloop-bridge/plugin.json'), true);
check('userloop-tracker 已标记废弃且默认关闭', empty($oldTrackerMeta['enabled_by_default']) && !empty($oldTrackerMeta['deprecated']));
check('userloop-bridge 已标记废弃且默认关闭', empty($oldBridgeMeta['enabled_by_default']) && !empty($oldBridgeMeta['deprecated']));

$ulCfg = FamilyBridge::config('userloop-engine');
check('userloop-engine 启动时自动平滑迁移旧版 upstream 与 api_token',
    ($ulCfg['upstream'] ?? '') === 'https://ul.example.com'
    && ($ulCfg['api_token'] ?? '') === 'legacy_ul_tok_99');
check('userloop-engine 启动时自动平滑迁移旧版 bridge_token',
    ($ulCfg['bridge_token'] ?? '') === 'legacy_bridge_tok_88'
    && !empty($ulCfg['migrated_from_legacy']));
$migAgain = userloop_migrate_legacy_config();
check('二次迁移保持幂等（不重复覆盖）', empty($migAgain['migrated']));

// ── 5. 统一 AI Gateway（AiGateway + api/ai-proxy.php）──
echo "\n── 5. 统一 AI Gateway（鉴权 / OpenAI 契约 / 按租户+插件记账 / 熔断）──\n";
$policy = api_policy_defaults();
check('ApiPolicy 已将 ai-proxy 登记为 token 档', ($policy['ai-proxy']['tier'] ?? '') === 'token');

$anonAuth = AiGateway::authenticate([]);
check('匿名请求被 AI Gateway 严格 401 拒绝', empty($anonAuth['ok']) && ($anonAuth['status'] ?? 0) === 401);

FamilyBridge::saveConfig('mflow-geo', ['api_token' => 'mf_gw_secret_123']);
$disabledAuth = AiGateway::authenticate([
    'HTTP_AUTHORIZATION'       => 'Bearer ' . FamilyBridge::internalAuthSecret(),
    'HTTP_X_OPENFLOW_PLUGIN_ID'=> 'conflow-bridge',
]);
check('已关闭插件请求被 AI Gateway 403 拒绝', empty($disabledAuth['ok']) && ($disabledAuth['status'] ?? 0) === 403);

$plugAuth = AiGateway::authenticate([
    'HTTP_AUTHORIZATION'        => 'Bearer mf_gw_secret_123',
    'HTTP_X_OPENFLOW_PLUGIN_ID' => 'mflow-geo',
    'HTTP_X_OPENFLOW_TENANT'    => 'acme',
]);
check('已启用插件凭合法 Bearer Token 鉴权通过',
    !empty($plugAuth['ok']) && ($plugAuth['auth_mode'] ?? '') === 'plugin_token'
    && ($plugAuth['tenant_id'] ?? '') === 'acme' && ($plugAuth['plugin_id'] ?? '') === 'mflow-geo');

$faHeaders = FamilyBridge::buildActorHeaders(['actor_type' => 'admin', 'id' => 'admin:1', 'role' => 'admin', 'tenant' => 'beta']);
$faServer = ['HTTP_X_OPENFLOW_PLUGIN_ID' => 'mflow-geo'];
foreach ($faHeaders as $k => $v) {
    $faServer['HTTP_' . strtoupper(str_replace('-', '_', $k))] = $v;
}
$faAuth = AiGateway::authenticate($faServer);
check('ForwardAuth 签名头鉴权通过并透传租户 beta',
    !empty($faAuth['ok']) && ($faAuth['auth_mode'] ?? '') === 'forward_auth' && ($faAuth['tenant_id'] ?? '') === 'beta');

// 配置单价以便校验成本估算
ai_price_save('gpt-4o-mini', 1.0, 2.0);
$mockTransport = static function (string $sys, string $usr, array $opts): array {
    return [
        'ok'         => true,
        'text'       => 'GEO 摘要完成：' . $usr,
        'in_tokens'  => 120,
        'out_tokens' => 80,
    ];
};
$chatRes = AiGateway::chatCompletions([
    'model'    => 'gpt-4o-mini',
    'messages' => [
        ['role' => 'system', 'content' => '你是 GEO 编辑助手'],
        ['role' => 'user', 'content' => '生成标题'],
    ],
], $plugAuth, $mockTransport);

check('chatCompletions 返回 200 标准 OpenAI chat.completion 结构',
    $chatRes['status'] === 200
    && ($chatRes['body']['object'] ?? '') === 'chat.completion'
    && str_contains((string)($chatRes['body']['choices'][0]['message']['content'] ?? ''), 'GEO 摘要完成')
    && (int)($chatRes['body']['usage']['total_tokens'] ?? 0) === 200
    && ($chatRes['body']['x_openflow']['feature'] ?? '') === 'plugin:mflow-geo@acme');

$bucket = AiGateway::usageBucket(date('Y-m-d'), 'acme', 'mflow-geo');
check('按 (tenant_id=acme, plugin_id=mflow-geo) 准确记账调用与 Token',
    (int)($bucket['calls'] ?? 0) === 1 && (int)($bucket['tokens'] ?? 0) === 200 && (float)($bucket['cost'] ?? 0) > 0);

// 写入插件级日调用上限 = 1，验证第二次调用被 429 熔断
$settings = json_read(DATA_DIR . '/settings.json');
$settings['ai_budget']['plugins']['mflow-geo'] = ['daily_call_cap' => 1];
json_write(DATA_DIR . '/settings.json', $settings);
$cappedRes = AiGateway::chatCompletions([
    'model'    => 'gpt-4o-mini',
    'messages' => [['role' => 'user', 'content' => '第二次调用应被拦截']],
], $plugAuth, $mockTransport);
check('超过插件日调用上限自动返回 429 rate_limit_error 熔断',
    $cappedRes['status'] === 429 && ($cappedRes['body']['error']['code'] ?? '') === 'plugin_call_cap');

// 模型列表脱敏检查
json_write(DATA_DIR . '/ai-config.json', [
    'default_provider' => 'openai',
    'providers' => [
        ['id' => 'openai', 'enabled' => true, 'api_key' => 'sk-super-secret-never-leak', 'model' => 'gpt-4o-mini'],
    ],
]);
$modelsJson = (string)json_encode(AiGateway::listModels());
check('listModels 列出可用模型且绝不泄露 api_key',
    str_contains($modelsJson, 'gpt-4o-mini') && !str_contains($modelsJson, 'sk-super-secret'));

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
