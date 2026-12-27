<?php
declare(strict_types=1);
/**
 * V3 契约测试：Agent 原生生态（免官方适配）+ 官方评测打分与建议 + 无头 CMS API v1 + SDK/Starter
 */

$tmp = sys_get_temp_dir() . '/of-v3-eco-hl-' . getmypid();
@mkdir($tmp, 0777, true);
putenv('OF_DATA_DIR=' . $tmp);
putenv('OF_UPLOAD_DIR=' . $tmp . '/uploads');
$_SERVER['HTTP_HOST'] = 'localhost';
$_SERVER['REQUEST_URI'] = '/ecoflow';

require_once __DIR__ . '/../admin/config.php';
require_once __DIR__ . '/../lib/EcoFlowSystem.php';
require_once __DIR__ . '/../lib/EcoAdvisory.php';
require_once __DIR__ . '/../lib/AgentPluginBridge.php';
require_once __DIR__ . '/../lib/HeadlessDelivery.php';
require_once __DIR__ . '/../lib/McpTools.php';
require_once __DIR__ . '/../lib/McpGuard.php';
require_once __DIR__ . '/../lib/MarketplaceSystem.php';

$pass = 0; $fail = 0;
function v3_check(string $name, bool $ok, string $detail = ''): void {
    global $pass, $fail;
    if ($ok) { $pass++; echo "  ✓ {$name}\n"; }
    else { $fail++; echo "  ✗ {$name}" . ($detail !== '' ? " → {$detail}" : '') . "\n"; }
}

echo "\n── 1. 官方评测打分与使用建议（EcoAdvisory） ──\n";
$good = eco_advisory_evaluate([
    'slug'           => 'eco-xhs-publisher',
    'name'           => '小红书图文自动分发器',
    'description'    => '将风媒 MFlow 的精选文章一键改写为小红书图文卡片并支持四轨道人工闸门审批后分发',
    'runtime'        => 'service',
    'schema_version' => 4,
    'tips_area'      => 'touch',
    'slot'           => 'publish_channel',
    'source_url'     => 'https://github.com/openflow-community/xhs-publisher',
    'license'        => 'MIT',
    'surfaces'       => ['publish', 'mcp_tool', 'api_route'],
    'permissions'    => ['config', 'log', 'notify', 'http', 'mcp'],
    'has_fallback'   => true,
]);
v3_check('优质合规插件拿到 A/A+ 等级且可公开上架', $good['total_score'] >= 85 && in_array($good['grade'], ['A+', 'A'], true) && $good['publishable'] === true, $good['grade'] . ':' . $good['total_score']);
v3_check('官方建议包含 TIPS 推荐落位与搭配模块', $good['advisory']['recommended_tips_area'] === 'touch' && count($good['advisory']['pair_with']) >= 2);

$bad = eco_advisory_evaluate([
    'slug'        => 'eco-sketchy-runner',
    'name'        => '高危脚本执行器',
    'description' => '任意执行本地 shell',
    'runtime'     => 'php-inproc',
    'permissions' => ['shell', 'fs.write', 'db.raw'],
    'surfaces'    => ['api_route'],
]);
v3_check('高危权限插件强制降为 Risk (<55分) 且禁止公开上架', $bad['grade'] === 'Risk' && $bad['total_score'] <= 49 && $bad['publishable'] === false, $bad['grade'] . ':' . $bad['total_score']);

echo "\n── 2. 通路 A（本地 Agent 自搓直装自有后台 → 评测通过后上架市场） ──\n";
$intro = apb_introspect('https://nownexts.com');
v3_check('内省蓝图暴露 16 个 TIPS 槽位 + 44 魔块 + Manifest v4 模板', ($intro['manifest_schema_version'] ?? 0) === 4 && ($intro['websflow_blocks']['total'] ?? 0) === 44 && str_contains((string)$intro['local_authoring_prompt'], 'ecosystem_introspect'));

$blockedLocal = apb_install_local([
    'name'        => '违规越权脚本',
    'permissions' => ['shell', 'config'],
], 'claude_code');
v3_check('本地直装同样拦截高危权限 shell', empty($blockedLocal['ok']) && str_contains((string)($blockedLocal['error'] ?? ''), '安全闸门'));

$localOk = apb_install_local([
    'slug'           => 'eco-feishu-lead-digest',
    'name'           => '飞书高意向线索日报 Skill',
    'description'    => '每日汇总高意向 CRM 线索并生成跟进邮件草稿推送至统一拍板台',
    'kind'           => 'skill',
    'runtime'        => 'skill',
    'tips_area'      => 'personalize',
    'slot'           => 'messaging_channel',
    'license'        => 'MIT',
    'surfaces'       => ['mcp_tool', 'api_route'],
    'permissions'    => ['config', 'log', 'mcp'],
    'prompt_content' => '汇总今日高分线索 {{date}} 并生成待拍板邮件草稿',
], 'claude_code');
v3_check('本地 Agent 自搓 Skill 一键直装自有后台（private_installed）', !empty($localOk['ok']) && ($localOk['plugin']['status'] ?? '') === 'private_installed' && !empty($localOk['skill_id']));

$pubOk = apb_publish_to_marketplace([
    'slug'         => 'eco-feishu-lead-digest',
    'pricing_mode' => 'one_time',
    'price'        => 99,
], 'founder');
v3_check('私有自研插件经官方评测后上架市场并自动生成 PayFlow Offer', !empty($pubOk['ok']) && ($pubOk['plugin']['status'] ?? '') === 'published' && !empty($pubOk['offer']['slug']));

$mktFound = array_values(array_filter(mkt_assets(), static fn(array $a): bool => ($a['id'] ?? '') === 'eco-feishu-lead-digest'));
v3_check('上架生态插件自动同步至前台 /marketplace 并附官方评测分', count($mktFound) === 1 && (int)($mktFound[0]['advisory_score'] ?? 0) >= 80);

echo "\n── 3. 通路 B（GitHub 任意 Skill/工具免官方适配引导词） ──\n";
$boot = apb_github_bootstrap_prompt('https://github.com/modelcontextprotocol/servers', [
    'goal'    => '接入 MCP 外部工具集服务于 Studio 驾驶舱',
    'license' => 'MIT',
]);
v3_check('GitHub URL 解析并生成完整官方引导提示词', !empty($boot['ok']) && ($boot['source']['slug'] ?? '') === 'modelcontextprotocol/servers' && str_contains((string)$boot['bootstrap_prompt'], 'ecosystem_install_local'));
v3_check('GitHub 引导同时返回官方初步评测打分', (int)($boot['preliminary_advisory']['total_score'] ?? 0) >= 80);

echo "\n── 4. 无头 CMS API v1（Site / Content / Pages Block AST / Commerce / Signed Preview） ──\n";
// 创建一条草稿落地页与一条已发布落地页
$lpPub = wf_create_from_template('saas-growth', 'v3-headless-live', 'V3 无头公开落地页', ['status' => 'published']);
$lpDraft = wf_create_from_template('bootcamp-enroll', 'v3-headless-draft', 'V3 无头草稿落地页', ['status' => 'draft']);
v3_check('创建公开与草稿两条 WebsFlow 落地页', !empty($lpPub['ok']) && !empty($lpDraft['ok']));

$sitePayload = hl_site_payload();
v3_check('Headless site 输出 schema_version、oklch Design Tokens 与 44 区块列表', $sitePayload['schema_version'] === '1.0' && !empty($sitePayload['theme']['css_vars']) && ($sitePayload['block_schema']['total_blocks'] ?? 0) === 44);

$pagesList = hl_pages_list(false);
$pubSlugs = array_column($pagesList['items'], 'slug');
v3_check('Headless pages 仅暴露已发布落地页、严格隐藏草稿', in_array('v3-headless-live', $pubSlugs, true) && !in_array('v3-headless-draft', $pubSlugs, true));

$pageAst = hl_page_get('v3-headless-live', false);
v3_check('Headless 单页返回完整 Block AST JSON', is_array($pageAst) && count($pageAst['blocks'] ?? []) >= 5);
v3_check('Headless 公开读取草稿页返回 null', hl_page_get('v3-headless-draft', false) === null);

$tok = hl_sign_preview_token('page', 'v3-headless-draft', 600);
$ver = hl_verify_preview_token($tok);
$tampered = hl_verify_preview_token($tok . 'x');
v3_check('HMAC 草稿预览令牌验签通过且防篡改', !empty($ver['ok']) && $ver['slug'] === 'v3-headless-draft' && empty($tampered['ok']));
$draftPreview = hl_page_get((string)$ver['slug'], true);
v3_check('凭有效预览令牌读取未发布草稿 Block AST', is_array($draftPreview) && $draftPreview['status'] === 'draft' && count($draftPreview['blocks'] ?? []) >= 5);

$comm = hl_commerce_payload();
v3_check('Headless commerce 暴露在售 Offer 与 payflow-embed.js', count($comm['offers'] ?? []) >= 1 && str_contains((string)$comm['payflow_embed_js'], 'payflow-embed.js'));
v3_check('ETag 计算稳定一致', hl_compute_etag($sitePayload) === hl_compute_etag($sitePayload));

echo "\n── 5. V3 MCP 工具、路由对齐与官方 TS SDK / Astro Starter ──\n";
$toolNames = array_keys(mcp_tool_names());
$meta = mcp_tool_meta();
$v3Tools = ['ecosystem_introspect', 'ecosystem_github_bootstrap', 'ecosystem_evaluate', 'ecosystem_install_local'];
$allV3Reg = true;
foreach ($v3Tools as $tn) {
    if (!in_array($tn, $toolNames, true) || !isset($meta[$tn])) $allV3Reg = false;
}
v3_check('4 个 V3 MCP 工具在 McpTools 与 McpGuard 完整注册', $allV3Reg);
v3_check('draft 作用域令牌可调用 ecosystem_install_local 但不可直接发布文章', mcp_can(['permissions' => ['read', 'draft']], 'ecosystem_install_local') === true && mcp_can(['permissions' => ['read', 'draft']], 'article_publish') === false);

$htaccess = (string)file_get_contents(__DIR__ . '/../.htaccess');
$router = (string)file_get_contents(__DIR__ . '/../router.php');
v3_check('.htaccess 与 router.php 同步注册 /api/v1/headless 与 /api/v1/ecosystem',
    str_contains($htaccess, 'api/v1/headless') && str_contains($htaccess, 'api/v1/ecosystem')
    && str_contains($router, 'api/v1/headless') && str_contains($router, 'api/v1/ecosystem')
);

v3_check('官方零依赖 TS SDK 与 Astro Starter 文件就绪',
    is_file(__DIR__ . '/../packages/sdk-ts/index.ts')
    && is_file(__DIR__ . '/../packages/sdk-ts/package.json')
    && is_file(__DIR__ . '/../starters/astro-site/src/pages/index.astro')
    && is_file(__DIR__ . '/../starters/astro-site/src/pages/lp/[slug].astro')
);

echo "\n汇总：{$pass} passed · {$fail} failed\n";
exit($fail > 0 ? 1 : 0);
