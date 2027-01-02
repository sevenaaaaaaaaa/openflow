<?php
declare(strict_types=1);
/**
 * Phase 2 后台 Agent 入口体验统一契约测试（P2-1 ~ P2-5）
 *
 *   php tests/admin_agent_entry_test.php
 *
 * 覆盖：
 *   1) Agent 画布组件静态化：CSS/JS 出仓、JSON 初始化、紧凑/展开/内联三模式、无障碍属性；
 *   2) 7 个入口页统一使用 admin_page_head()、短 tagline、无长 title、widget 位于主 tab 之后；
 *   3) admin_help 帮助气泡 + empty_state 第 5 参数「让 Agent 帮我做」+ ofAgentOpen API；
 *   4) 自动化四步大卡片改为一行可点击步骤条 + 文案瘦身（洞察/自动化/MFlow/WebsFlow/Command）。
 */

$root = dirname(__DIR__);
$tmpDir = sys_get_temp_dir() . '/of_admin_agent_entry_' . bin2hex(random_bytes(4));
@mkdir($tmpDir . '/db', 0755, true);
putenv('OF_DATA_DIR=' . $tmpDir);
putenv('OF_UPLOAD_DIR=' . $tmpDir . '/uploads');
$_SERVER['HTTP_HOST'] = 'localhost';
$_SERVER['REQUEST_URI'] = '/studio';
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['SCRIPT_FILENAME'] = $root . '/admin/studio.php';

ob_start();
require_once $root . '/admin/config.php';
require_once $root . '/lib/IntentCanvas.php';
require_once $root . '/includes/intent-canvas-widget.php';
ob_end_clean();
$_SESSION['admin_login'] = true;
$_SESSION['admin_user'] = 'boss';
$_SESSION['admin_role'] = 'admin';

$pass = 0;
$fail = 0;
$check = static function (bool $cond, string $msg): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  [PASS] {$msg}\n"; }
    else { $fail++; echo "  [FAIL] {$msg}\n"; }
};

echo "=== Phase 2 Agent 入口体验统一契约测试 ===\n";

// ── 1. P2-1 组件配置 / 静态资源 / 三种模式 ──
echo "\n── 1. Agent 画布组件静态化与模式 ──\n";
$cfgStudio = ic_scope_config('studio');
$cfgTouch = ic_scope_config('touch');
$cfgLanding = ic_scope_config('touch', 'landing-pages');
$cfgInsight = ic_scope_config('insight');
$cfgPersonalize = ic_scope_config('personalize');
$cfgSales = ic_scope_config('sales');
$cfgTitles = [$cfgStudio['title'], $cfgTouch['title'], $cfgLanding['title'], $cfgInsight['title'], $cfgPersonalize['title'], $cfgSales['title']];
$tooLongTitles = array_values(array_filter($cfgTitles, static fn(string $t): bool => $t === '' || mb_strlen($t, 'UTF-8') > 16));
$check($tooLongTitles === [], '所有 scope/page 短标题 ≤16 字（' . implode(' / ', $cfgTitles) . '）');
$check(array_filter([$cfgStudio['placeholder'], $cfgTouch['placeholder'], $cfgLanding['placeholder'], $cfgInsight['placeholder'], $cfgPersonalize['placeholder'], $cfgSales['placeholder']], static fn($p) => trim((string)$p) === '') === [],
    '所有 scope/page 都有短占位提示');
$check(mb_strpos((string)ic_quick_intents('touch', 'landing-pages')[0]['label'], '落地页') !== false
    && mb_strpos((string)ic_quick_intents('touch', 'landing-pages')[0]['intent'], '落地页') !== false,
    'landing-pages 的 page 参数让第一条快捷意图聚焦落地页');
$check(mb_strpos((string)ic_quick_intents('touch')[0]['intent'], '内容选题') !== false,
    'touch 默认快捷意图仍以内容选题/分发为主（不破坏其它 touch 入口）');

$compactHtml = '';
ob_start();
render_intent_canvas_widget(['scope' => 'touch']);
$compactHtml = (string)ob_get_clean();
$studioHtml = '';
ob_start();
render_intent_canvas_widget(['scope' => 'studio', 'expanded' => true]);
$studioHtml = (string)ob_get_clean();
$inlineHtml = '';
ob_start();
render_intent_canvas_widget(['scope' => 'studio', 'mode' => 'inline']);
$inlineHtml = (string)ob_get_clean();

$check(str_contains($compactHtml, 'data-mode="compact"') && str_contains($compactHtml, 'data-expanded="0"') && str_contains($compactHtml, 'icw-compact'),
    'TIPS 页面默认渲染 compact 紧凑模式且初始收起（data-expanded="0"）');
$check(str_contains($compactHtml, 'data-icw-toggle') && str_contains($compactHtml, 'aria-expanded="false"') && str_contains($compactHtml, 'aria-controls="'),
    '紧凑模式带「展开」按钮及 aria-expanded / aria-controls');
$check(str_contains($compactHtml, 'data-icw-workspace') && preg_match('/data-icw-workspace[^>]*\bhidden\b/', $compactHtml) === 1,
    '紧凑模式收起时画布工作区默认 hidden');
$check(str_contains($compactHtml, 'role="region"') && str_contains($compactHtml, 'data-icw-summary role="status" aria-live="polite"'),
    '工作区 region + summary role=status 可访问性标记齐全');
$check(!str_contains($compactHtml, 'Agent 能力画布：') && !str_contains($compactHtml, '画布直执并保存为 Flow'),
    'compact 组件不再输出旧版超长标题');
$check(str_contains($studioHtml, 'data-mode="expanded"') && str_contains($studioHtml, 'data-expanded="1"') && !preg_match('/data-icw-workspace[^>]*\bhidden\b/', $studioHtml),
    'Studio 首页保持 expanded 完整画布模式且工作区展开');
$check(str_contains($inlineHtml, 'data-mode="inline"') && str_contains($inlineHtml, 'data-expanded="1"'),
    'Onboarding 使用 inline 兼容模式且展开');
$check(!str_contains($compactHtml, '<style') && !str_contains($studioHtml, '<style') && !str_contains($inlineHtml, '<style'),
    '组件输出不再内联 <style>（已迁入 assets/admin-ui.css）');
$check(substr_count($compactHtml, '<script') === 1 && str_contains($compactHtml, '<script type="application/json" data-icw-init="'),
    '组件只输出 1 段 application/json 初始化数据，不再内联可执行 <script>');
$jsonOk = false;
if (preg_match('#<script type="application/json" data-icw-init="[^"]+">(.*?)</script>#s', $compactHtml, $jm)) {
    $initData = json_decode($jm[1], true);
    $jsonOk = is_array($initData) && isset($initData['plan']['canvas_nodes']) && is_array($initData['catalog']) && count($initData['catalog']) === 14 && !empty($initData['csrf']);
}
$check($jsonOk, 'JSON 初始化数据含 csrf / 14 节点目录 / 初始 plan（画布可继续编排执行保存）');

$longTitleHtml = '';
ob_start();
render_intent_canvas_widget(['scope' => 'studio', 'title' => '这是一个明显超过十六个字符的旧版超长标题应该被截断']);
$longTitleHtml = (string)ob_get_clean();
$check(!str_contains($longTitleHtml, '这是一个明显超过十六个字符的旧版超长标题应该被截断'),
    '组件对旧版超长 title 参数做 16 字截断兜底，不再原样输出');

$widgetSrc = (string)file_get_contents($root . '/includes/intent-canvas-widget.php');
$check(!str_contains($widgetSrc, '<style') && !str_contains($widgetSrc, 'window.__ofInitIntentCanvas = function'),
    'includes/intent-canvas-widget.php 已移除内联样式与脚本逻辑');
$css = (string)file_get_contents($root . '/assets/admin-ui.css');
$js = (string)file_get_contents($root . '/assets/admin-ui.js');
$check(str_contains($css, '.icw-shell') && str_contains($css, '.icw-compact') && str_contains($css, '.icw-workspace') && str_contains($css, '.of-page-head') && str_contains($css, '.of-help-pop') && str_contains($css, '.ulc-journey'),
    'assets/admin-ui.css 定义画布/页头/帮助气泡/步骤条静态样式');
$check(str_contains($js, 'window.__ofInitIntentCanvas') && str_contains($js, 'window.ofAgentOpen') && str_contains($js, 'data-of-agent-open')
    && str_contains($js, 'data-icw-init') && str_contains($js, "e.key === 'Escape'") && str_contains($js, 'metaKey') && str_contains($js, "toLowerCase() !== 'j'"),
    'assets/admin-ui.js 提供画布初始化、ofAgentOpen、data-of-agent-open 委托、Esc 收起与 ⌘/Ctrl+J');
$cfgSrc = (string)file_get_contents($root . '/admin/config.php');
// 版本号只校验「已定义且格式正确」，不钉死具体值（每次 bump 都会变）
$check(str_contains($cfgSrc, 'function admin_page_head(') && str_contains($cfgSrc, 'function admin_help(')
    && preg_match("/OF_ADMIN_UI_VER',\s*'\d{8}[a-z]?'/", $cfgSrc) === 1,
    'admin/config.php 提供 admin_page_head / admin_help 且 OF_ADMIN_UI_VER 已定义（日期版本号）');

// ── 2. P2-2 / P2-3 七大入口页统一挂载、页头与短文案 ──
echo "\n── 2. 七个入口页统一页头 / Agent 挂载 / 短文案 ──\n";
$pageSpecs = [
    'content-hub' => ['scope' => 'touch', 'tagline' => '选题、创作、分发与 SEO，一个内容工作台。'],
    'landing-pages' => ['scope' => 'touch', 'page' => 'landing-pages', 'tagline' => '落地页、站点与转化组件的一站式工场。'],
    'insights' => ['scope' => 'insight', 'tagline' => '一屏看经营，再下钻洞察、人群与实验。'],
    'automation' => ['scope' => 'personalize', 'tagline' => '洞察进来，Loop 跑起来，成交回验。'],
    'ecoflow' => ['scope' => 'sales', 'tagline' => '交易、学院、CRM 与插件生态。'],
    'command' => ['tagline' => '目标、拍板、客户与结果，一屏指挥。'],
    'studio' => ['tagline' => '默认经营总控：今日主线 × 目标 × 五大引擎。'],
];
foreach ($pageSpecs as $page => $spec) {
    $src = (string)file_get_contents($root . '/admin/' . $page . '.php');
    $check(str_contains($src, 'admin_page_head(['), "{$page} 使用统一 admin_page_head() 页头");
    $check(str_contains($src, $spec['tagline']), "{$page} 使用短 tagline（≤24 字）");
    $check(mb_strlen($spec['tagline'], 'UTF-8') <= 24, "{$page} tagline 字数 ≤24");
    if ($page !== 'command') {
        $check(str_contains($src, 'render_intent_canvas_widget('), "{$page} 仍挂载 Agent 能力画布");
        $check(!preg_match("/render_intent_canvas_widget\\([^)]*'title'\\s*=>/s", $src), "{$page} 不再向画布组件传长 title");
        $tabsPos = strpos($src, 'admin_tab_nav(');
        $widgetPos = strpos($src, 'render_intent_canvas_widget(');
        if ($page !== 'studio') {
            $check($tabsPos !== false && $widgetPos !== false && $widgetPos > $tabsPos,
                "{$page} Agent 画布挂载在页内主 tab 之后");
        }
    }
    if (isset($spec['scope'])) {
        $needle = "'scope' => '" . $spec['scope'] . "'";
        $check(str_contains($src, $needle), "{$page} 画布使用 scope=" . $spec['scope']);
        if (isset($spec['page'])) {
            $check(str_contains($src, "'page' => '" . $spec['page'] . "'"), "{$page} 画布传 page 参数启用页面感知快捷意图");
        }
    }
    $check(!str_contains($src, 'Agent 能力画布：描述'), "{$page} 已清除旧版超长 Agent 标题");
}
$studioSrc = (string)file_get_contents($root . '/admin/studio.php');
$check(str_contains($studioSrc, "render_intent_canvas_widget(['scope' => 'studio', 'expanded' => true])"),
    'Studio 画布保持 scope=studio + expanded=true 完整模式');
$onboardingSrc = (string)file_get_contents($root . '/admin/onboarding.php');
$check(str_contains($onboardingSrc, "render_intent_canvas_widget(['scope' => 'studio', 'mode' => 'inline'])")
    && !str_contains($onboardingSrc, '告诉 Agent 你今天要干的第一件事'),
    'Onboarding 改用 inline 兼容模式并移除旧长标题');

// 帮助气泡 & 空态 Agent 按钮运行时输出
$helpHtml = admin_help('帮助标题', '帮助正文 <b>x</b>');
$check(str_contains($helpHtml, 'class="of-help"') && str_contains($helpHtml, 'data-of-help') && str_contains($helpHtml, 'aria-expanded="false"')
    && str_contains($helpHtml, 'aria-controls="ofHelp') && str_contains($helpHtml, 'hidden') && !str_contains($helpHtml, '<b>x</b>'),
    'admin_help 输出可访问帮助气泡并转义正文');
$headHtml = admin_page_head([
    'title' => '测试 <h1>',
    'tag' => '标签',
    'tagline' => '一句短说明',
    'help' => ['title' => '说明', 'text' => '详情'],
    'actions' => [['label' => '主操作', 'href' => '/studio', 'class' => 'btn btn-primary btn-sm']],
    'more' => [['label' => '次级操作', 'href' => '/command']],
]);
$check(str_contains($headHtml, 'class="of-page-head"') && str_contains($headHtml, '<h1>测试 &lt;h1&gt;</h1>')
    && str_contains($headHtml, 'of-flow-banner-tag') && str_contains($headHtml, 'of-page-head-tagline')
    && str_contains($headHtml, 'href="/studio"') && str_contains($headHtml, 'of-menu-list') && str_contains($headHtml, '次级操作'),
    'admin_page_head 渲染 h1/tag/tagline/help/actions/更多菜单并转义标题');
$emptyAgent = empty_state('暂无', '说明', '去新建', '/automation', '访客提交表单后自动发送欢迎邮件并跟进');
$check(str_contains($emptyAgent, 'class="empty-actions"') && str_contains($emptyAgent, 'data-of-agent-open')
    && str_contains($emptyAgent, 'data-agent-intent="访客提交表单后自动发送欢迎邮件并跟进"'),
    'empty_state 第 5 参数输出「让 Agent 帮我做」按钮与预填意图');
$landingSrc = (string)file_get_contents($root . '/admin/landing-pages.php');
$autoSrc = (string)file_get_contents($root . '/admin/automation.php');
$ecoflowSrc = (string)file_get_contents($root . '/admin/ecoflow.php');
$check(str_contains($landingSrc, "'用模板创建一个投放落地页并挂上留资表单'")
    && str_contains($autoSrc, "'访客提交表单后自动发送欢迎邮件并跟进'")
    && str_contains($ecoflowSrc, "'用 AI 自适应导入一个外部 GitHub 或 MCP 工具插件'"),
    'Landing / Automation / EcoFlow 的关键空态接入第 5 参数 Agent 预填意图');

// ── 3. P2-4 交互拆解：步骤条 / 文案瘦身 / 帮助气泡 ──
echo "\n── 3. 交互拆解与文案瘦身 ──\n";
$check(str_contains($autoSrc, 'class="ulc-journey"') && str_contains($autoSrc, '洞察进来') && str_contains($autoSrc, '起 Loop')
    && str_contains($autoSrc, '成交回验') && str_contains($autoSrc, '放量')
    && !str_contains($autoSrc, 'class="ulc-steps"') && !str_contains($autoSrc, '洞察自动进来'),
    'Automation 旧四张长说明卡片改为一行可点击步骤条（洞察进来 / 起 Loop / 成交回验 / 放量）');
$check(str_contains($autoSrc, 'data-of-agent-open') && str_contains($autoSrc, 'uloStats')
    && str_contains($autoSrc, 'ulc-journey-step'),
    'Automation 步骤条带当前计数/状态，放量步骤可预填 Agent');
$insightsSrc = (string)file_get_contents($root . '/admin/insights.php');
$check(str_contains($insightsSrc, '$sectionShort') && str_contains($insightsSrc, 'title="<?=htmlspecialchars($sd)?>"')
    && str_contains($insightsSrc, '.if-hub-card span{font-size:12px;color:var(--muted);line-height:1.45;display:-webkit-box;-webkit-line-clamp:1'),
    'Insights 四分区描述收短、详情转 hover title，卡片描述限一行截断');
$check(!str_contains($insightsSrc, '所有 KPI 均与上一等长周期环比</span>')
    && !str_contains($insightsSrc, 'AI 解读近 30 天 CDP 行为、线索与成交中的异常，并给出可执行建议。</div>')
    && !str_contains($insightsSrc, '组件 = ProDeck 驾驶舱 block</b><br>'),
    'Insights 首屏/报表区旧长说明已收短或移入 title');
$check(!str_contains($ecoflowSrc, '统一整合 PayFlow 交易、LearnFlow 林下学院与活动、CRM 客户商机，以及 TIPS 全阶段 AI 自适应插件市场</p>')
    && !str_contains($ecoflowSrc, '任何分发工具、发布工具、Agent 工具、MCP 工具、AI 供应商均可按此蓝图通过 AI Agent 自适应导入并免费或付费上架。</p>')
    && !str_contains($ecoflowSrc, '输入外部工具的 GitHub 仓库、OpenAPI 地址、MCP Server 或官网链接，AI Agent 自动识别品类与 TIPS 槽位、编译 <code>openflow-plugin.json</code> v3 清单；若设定付费定价，系统自动在 PayFlow 生成可售卖商品 Offer 与开发者分成规则。</p>'),
    'EcoFlow 顶部与生态/导入区旧长说明段落已收短（详情保留在 help/title）');
$cmdSrc = (string)file_get_contents($root . '/admin/command.php');
$check(str_contains($cmdSrc, "'tagline' => '目标、拍板、客户与结果，一屏指挥。'")
    && !str_contains($cmdSrc, '不再在 11 个工具之间切来切去——围绕「目标、拍板、客户与结果」在一屏组织整套 TIPS 家族能力。</p>')
    && !str_contains($cmdSrc, '系统实时读取当前情报、内容资产、落地页、分群、交易与课程基线，输出可执行作战图；勾选「落盘待审提案」后所有外发动作均自动进入统一拍板台，绝不越权执行。</p>'),
    'Command 顶部与目标编排区旧长说明已收短');
$mflowSrc = (string)file_get_contents($root . '/lib/MFlowWorkspace.php');
$wflowSrc = (string)file_get_contents($root . '/lib/WebsFlowWorkspace.php');
$check(!str_contains($mflowSrc, '<p class="sub" style="margin-top:4px">当前已隔离至项目档案')
    && str_contains($mflowSrc, "admin_help('MFlow 工作区说明'") && str_contains($mflowSrc, '已隔离至项目档案'),
    'MFlow 顶部长说明改为状态徽标 + ? 帮助');
$check(!str_contains($wflowSrc, '<p class="sub">13 套场景模板 · 44 个成品区块 · 实时预览')
    && str_contains($wflowSrc, "admin_help('WebsFlow 说明'") && str_contains($wflowSrc, 'of-pill'),
    'WebsFlow 顶部长说明改为状态徽标 + ? 帮助');
$check(str_contains($studioSrc, "admin_help('本地 Agent 协同'")
    && !str_contains($studioSrc, '（重活交给 Claude Code / Cursor / Codex，高风险动作自动进拍板台由你确认）</span>'),
    'Studio MCP 协同条括号长说明改为 ? 帮助气泡');
$hubSrc = (string)file_get_contents($root . '/admin/content-hub.php');
$adminCssForCards = (string)file_get_contents($root . '/assets/admin-ui.css');
$check(str_contains($hubSrc, "admin_help('ConFlow 插件说明'")
    && str_contains($hubSrc, 'of-entry-card')
    && !str_contains($hubSrc, 'mf-hub-card')
    && !str_contains($hubSrc, '.mf-hub-')
    && str_contains($adminCssForCards, '.of-entry-card span{')
    && str_contains($adminCssForCards, '-webkit-line-clamp:1')
    && !str_contains($hubSrc, 'ConFlow 作为 Litmus 知识 OS 的官方内容加工引擎，以标准插件形态挂在风媒 MFlow 内：支持<b>导入</b>'),
    'Content-hub 卡片目录/插件长说明收短并支持一行截断（D5 已合并至共享 .of-entry-card）');

// D7：CRM / 课程 / 交易中心页头迁移至 admin_page_head
foreach ([
    'crm' => ["'title' => 'CRM 线索'", "'tag' => '销售 Sales · 线索与商机'"],
    'courses' => ["'title' => '林下学院 LearnFlow · 课程与训练营'", "'tag' => 'LearnFlow'"],
    'commerce' => ["'title' => '统一交易中心'", "'tag' => \$pfEnabled ? '芭乐 Pay · PayFlow' : ''"],
] as $page => [$titleNeedle, $tagNeedle]) {
    $src = (string)file_get_contents($root . '/admin/' . $page . '.php');
    $check(str_contains($src, 'admin_page_head([')
        && str_contains($src, $titleNeedle)
        && str_contains($src, $tagNeedle)
        && !str_contains($src, '<h1')
        && !str_contains($src, 'of-flow-banner-tag'),
        "{$page} 使用统一 admin_page_head() 页头（D7）");
}

// 清理临时目录
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmpDir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
foreach ($it as $f) { $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname()); }
@rmdir($tmpDir);

echo "\nPassed: {$pass}, Failed: {$fail}\n";
exit($fail > 0 ? 1 : 0);
