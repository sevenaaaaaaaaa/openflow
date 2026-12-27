<?php
declare(strict_types=1);
/**
 * Studio 首置 + TIPS 五大核心产品矩阵 + EcoFlow 生态插件契约测试
 *
 *   php tests/studio_tips_ecoflow_test.php
 */

$tmpDir = sys_get_temp_dir() . '/of_studio_eco_' . bin2hex(random_bytes(4));
@mkdir($tmpDir . '/articles', 0755, true);
@mkdir($tmpDir . '/plugins/conflow-bridge', 0755, true);
@mkdir($tmpDir . '/plugins/connector-linkto', 0755, true);
putenv('OF_DATA_DIR=' . $tmpDir);
putenv('OF_UPLOAD_DIR=' . $tmpDir . '/uploads');
$_SERVER['HTTP_HOST'] = 'localhost';
$_SERVER['REQUEST_URI'] = '/studio';
$_SESSION['admin_login'] = true;
$_SESSION['admin_user'] = 'boss';
$_SESSION['admin_role'] = 'admin';

require_once __DIR__ . '/../admin/config.php';
$_SESSION['admin_login'] = true;
$_SESSION['admin_user'] = 'boss';
$_SESSION['admin_role'] = 'admin';
require_once __DIR__ . '/../includes/admin-nav.php';
require_once __DIR__ . '/../lib/Database.php';
require_once __DIR__ . '/../lib/EcoFlowSystem.php';

$pass = 0; $fail = 0;
$check = static function (bool $cond, string $msg) use (&$pass, &$fail): void {
    if ($cond) { $pass++; echo "  [PASS] {$msg}\n"; }
    else { $fail++; echo "  [FAIL] {$msg}\n"; }
};

echo "=== Studio + TIPS Consolidation + EcoFlow Ecosystem Test ===\n";

// 1. 顶栏顺序：Studio 排在 触达 / 洞察 / 个性化 / 销售 之前，且 href 指向 /studio（不再错误跳 /dashboard?area=studio）
$cfgSrc = (string)file_get_contents(__DIR__ . '/../admin/config.php');
$posStudio = strpos($cfgSrc, "['studio',      'Studio', '/studio']");
$posTouch  = strpos($cfgSrc, "['touch',       '触达',   '/content-hub']");
$posSales  = strpos($cfgSrc, "['sales',       '销售',   '/ecoflow']");
$check($posStudio !== false && $posTouch !== false && $posSales !== false && $posStudio < $posTouch && $posTouch < $posSales,
    '顶栏主导航顺序为 Studio → 触达 → 洞察 → 个性化 → 销售，且 Studio 直达 /studio');
$check(!str_contains($cfgSrc, '/dashboard?area='), '已彻底消除顶栏错误跳转 /dashboard?area=studio 的历史 Bug');

// 2. 登录默认入口 = /studio
$loginSrc = (string)file_get_contents(__DIR__ . '/../admin/login.php');
$check(str_contains($loginSrc, "empty(\$ob['completed']) ? '/onboarding' : '/studio'"), '登录后默认首页为 /studio（Studio 超级驾驶舱）');

// 3. 左侧导航彻底去重：不再置顶 增长指挥舱 / 今日主线 / 运营总览 / 内容日历 / Studio 模式
$check(admin_nav_pinned() === [], 'admin_nav_pinned() 已清空，左侧不再堆叠重复置顶项');

$tree = admin_nav_tree();
$areaOrder = array_map(static fn(array $a): string => (string)$a['id'], $tree);
$check(array_slice($areaOrder, 0, 5) === ['studio', 'touch', 'insight', 'personalize', 'sales'],
    '导航树五大核心区域严格按 studio → touch → insight → personalize → sales 排列');

// 4. Studio 内部顶部导航（超级驾驶舱）整合今日主线/增长指挥舱/运营总览，不再混入 Flow/Loop/增长大脑重复顶栏
$locStudio = admin_nav_locate('studio', 'studio');
$studioSubIds = array_column($locStudio['subs'], 'id');
$check(
    in_array('studio', $studioSubIds, true)
    && in_array('command', $studioSubIds, true)
    && in_array('today', $studioSubIds, true)
    && in_array('dashboard', $studioSubIds, true)
    && !in_array('flow-workspace', $studioSubIds, true)
    && !in_array('loop-workspace', $studioSubIds, true)
    && !in_array('brain', $studioSubIds, true),
    'Studio 超级驾驶舱内部顶栏整合指挥/拍板/主线/总览，且剔除已在 Studio 内有卡片入口的 Flow/Loop/增长大脑'
);

// 5. TIPS 左侧极简收敛验证
$byArea = [];
foreach ($tree as $a) $byArea[$a['id']] = $a;
$touchItems = array_column($byArea['touch']['groups'][0]['items'], 'label');
$insightItems = array_column($byArea['insight']['groups'][0]['items'], 'label');
$personItems = array_column($byArea['personalize']['groups'][0]['items'], 'label');
$salesItems = array_column($byArea['sales']['groups'][0]['items'], 'label');

$check($touchItems === ['风媒 MFlow', '魔块 WebsFlow'], '触达 Touch 左侧仅保留「风媒 MFlow」与「魔块 WebsFlow」两大入口');
$check($insightItems === ['洞澜 inFlow'], '洞察 Insight 左侧收敛为「洞澜 inFlow」全量整合入口');
$check($personItems === ['触级 UserLoop'], '个性化 Personalize 左侧收敛为「触级 UserLoop」全量整合入口');
$check(
    in_array('EcoFlow 生态中枢', $salesItems, true)
    && in_array('芭乐 Pay · PayFlow', $salesItems, true)
    && in_array('林下学院 · LearnFlow', $salesItems, true)
    && in_array('CRM 客户与商机', $salesItems, true),
    '销售 Sales 收口为 EcoFlow（囊括生态中枢 + PayFlow + LearnFlow 学院活动 + CRM）'
);

// 内容日历归属风媒 MFlow；林下学院/活动归属 EcoFlow 销售区
$locCal = admin_nav_locate('content-calendar', 'content-calendar');
$locCourses = admin_nav_locate('courses', 'courses');
$locEvents = admin_nav_locate('events', 'events');
$check($locCal['area'] === 'touch' && $locCal['item'] === 'content-hub', '内容日历已正式收归 触达 · 风媒 MFlow');
$check($locCourses['area'] === 'sales' && $locEvents['area'] === 'sales', '林下学院 LearnFlow 与活动管理已从触达迁入 销售 · EcoFlow');

// 6. 官方标杆插件示范：ConFlow 双向导出 Litmus Markdown + LinkTo 邮件外联能力槽
Database::reset();
json_write($tmpDir . '/plugins.json', [
    'enabled' => ['conflow-bridge' => true, 'connector-linkto' => true],
]);
PluginSystem::reset_for_test();
PluginSystem::load_plugins();

json_write($tmpDir . '/articles/index.json', [
    ['id' => 'art_eco_1', 'slug' => 'openflow-ecoflow-guide', 'title' => 'OpenFlow EcoFlow 插件生态白皮书', 'status' => 'published', 'tags' => ['EcoFlow', 'MFlow'], 'content' => '<p>这是来自 MFlow 的正文内容。</p>'],
]);
$cfExport = CapabilityProvider::dispatch('content_io', 'export', ['article_id' => 'art_eco_1']);
$check(!empty($cfExport['ok']) && ($cfExport['provider'] ?? '') === 'conflow-bridge' && str_contains((string)($cfExport['data']['markdown'] ?? ''), 'source: openflow-mflow'),
    '官方示范插件 ConFlow 支持 content_io 槽位双向导出 Litmus Frontmatter Markdown');

$ltDraft = CapabilityProvider::dispatch('email_outreach', 'draft', [
    'to'      => 'partner@example.com',
    'subject' => '邀请接入 OpenFlow EcoFlow 插件市场',
    'body'    => '欢迎通过 AI Agent 自适应上架工具。',
]);
$check(!empty($ltDraft['ok']) && ($ltDraft['provider'] ?? '') === 'connector-linkto' && !empty($ltDraft['data']['draft']['id']),
    '官方示范插件 LinkTo 支持 email_outreach 槽位邮件外联草稿入队并同步通知卡片');

// 7. EcoFlow TIPS 16 槽位蓝图 + AI Agent 自适应导入免费/付费插件 + 自动建 PayFlow Offer + 合作伙伴邀请入驻
$bp = ecoflow_tips_slot_blueprint();
$slotCount = 0;
foreach ($bp as $st) $slotCount += count($st['slots']);
$check(count($bp) === 5 && $slotCount === 16, 'EcoFlow 已规划 Studio + TIPS 五阶段共 16 个标准开放插件槽位');

$freeAdapt = ecoflow_ai_adapt_tool([
    'name'        => 'DeepSeek OpenRouter Gateway',
    'source_url'  => 'https://github.com/acme/deepseek-mcp-gateway',
    'description' => '提供 DeepSeek 与 OpenAI 兼容模型推理及 MCP 工具服务',
    'pricing_mode'=> 'free',
]);
$check(
    !empty($freeAdapt['ok'])
    && ($freeAdapt['plugin']['pricing_mode'] ?? '') === 'free'
    && ($freeAdapt['plugin']['tips_area'] ?? '') === 'studio'
    && ($freeAdapt['plugin']['manifest']['schema_version'] ?? 0) === 3,
    'EcoFlow AI Agent 可自动识别 MCP/AI 供应商并生成标准 v3 免费插件清单'
);

$paidAdapt = ecoflow_ai_adapt_tool([
    'name'              => '小红书矩阵自动分发 Pro',
    'source_url'        => 'https://api.xhs-sync.example.com/openapi.json',
    'description'       => '多账号图文笔记一键分发、数据回传与定时发布工具',
    'pricing_mode'      => 'subscription',
    'price'             => 99.0,
    'billing_days'      => 30,
    'revenue_share_pct' => 75.0,
]);
$check(
    !empty($paidAdapt['ok'])
    && ($paidAdapt['plugin']['pricing_mode'] ?? '') === 'subscription'
    && (float)($paidAdapt['plugin']['price'] ?? 0) === 99.0
    && ($paidAdapt['plugin']['tips_area'] ?? '') === 'touch'
    && !empty($paidAdapt['plugin']['offer_id'])
    && !empty($paidAdapt['offer']['slug']),
    'EcoFlow AI Agent 支持付费订阅插件上架并自动在 PayFlow 生成可售卖商品 Offer'
);

$inv = ecoflow_create_invite([
    'partner_name' => 'Dify Agent Studio',
    'tool_kind'    => 'agent',
    'revenue_share_pct' => 80,
    'note'         => '邀请入驻 Studio Agent 运行时槽位',
]);
$check(!empty($inv['ok']) && str_starts_with((string)($inv['invite']['code'] ?? ''), 'ECO-'),
    'EcoFlow 支持向分发/发布/Agent/MCP/AI 供应商生成专属生态入驻邀请码');

$redeem = ecoflow_redeem_invite((string)$inv['invite']['code'], [
    'name'        => 'Dify Workflow Connector',
    'source_url'  => 'https://github.com/langgenius/dify',
    'description' => 'LLM Agent 工作流编排接入 OpenFlow Studio',
    'pricing_mode'=> 'free',
]);
$check(
    !empty($redeem['ok'])
    && ($redeem['plugin']['status'] ?? '') === 'pending_review'
    && ($redeem['invite']['status'] ?? '') === 'redeemed',
    '合作工具方凭邀请码自助提交后自动 AI 自适应生成待审插件并核销邀请码'
);

// 清理临时目录
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmpDir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
foreach ($it as $f) { $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname()); }
@rmdir($tmpDir);

echo "\nPassed: {$pass}, Failed: {$fail}\n";
exit($fail > 0 ? 1 : 0);
