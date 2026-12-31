<?php
/**
 * 全局 AI 小助手 API — 多轮对话（后台专用）
 * POST /api/assistant.php
 * Body: { "message": "用户消息", "session": "可选会话ID" }
 *
 * 【鉴权】这个端点原来完全没有身份校验，而它做三件只有后台该做的事：
 *   ① 调 AI（每次都花站长的钱）
 *   ② 把**公司知识库**内容注入上下文再回答——等于对匿名访客开放内部资料
 *   ③ 识别意图后**真的创建自动化流程**（copilot_create_flow）
 * 也就是说，匿名请求既能烧钱、又能读内部知识库、还能往站点里写流程。
 * 现在：必须登录后台；并统一走 AiCenter（记账 + 额度闸门 + 分档超时）。
 */
require_once __DIR__ . '/../admin/config.php';
require_once __DIR__ . '/../lib/KnowledgeSystem.php';
require_once __DIR__ . '/../lib/SkillSystem.php';
require_once __DIR__ . '/../lib/AiCenter.php';
require_once __DIR__ . '/../lib/RateLimiter.php';

header('Content-Type: application/json; charset=utf-8');

require_login();
try {
    RateLimiter::throttle('assistant:' . md5((string)($_SESSION['admin_user'] ?? 'anon')), 60, 600);
} catch (\Throwable $e) {}

$input = json_decode(file_get_contents('php://input'), true);
if (!$input) $input = $_POST;

// 重置会话（清空该用户的对话历史）
if (($_GET['action'] ?? '') === 'reset' || ($input['action'] ?? '') === 'reset') {
    $sessionKey = 'assistant_' . ($_SESSION['admin_user'] ?? session_id());
    $history = json_read(DATA_DIR . '/assistant-sessions.json');
    unset($history[$sessionKey]);
    json_write(DATA_DIR . '/assistant-sessions.json', $history);
    echo json_encode(['ok' => true, 'reset' => true]);
    exit;
}

// ─── 确认创建自动化流程（不允许草率上线）：必须显式确认 + CSRF，落库一律默认停用 ───
if (($_GET['action'] ?? ($input['action'] ?? '')) === 'confirm_flow') {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        http_response_code(405);
        echo json_encode(['ok' => false, 'error' => '需要 POST 请求'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    if (function_exists('csrf_verify')) {
        if (!isset($_POST['_csrf_token']) && isset($input['_csrf_token'])) $_POST['_csrf_token'] = (string)$input['_csrf_token'];
        csrf_verify();
    }
    require_once __DIR__ . '/../lib/CopilotActions.php';
    $flowIn = is_array($input['flow'] ?? null) ? $input['flow'] : [];
    $created = copilot_create_flow($flowIn);
    if (empty($created['ok'])) {
        http_response_code(422);
        echo json_encode(['ok' => false, 'error' => (string)($created['error'] ?? 'create_failed')], JSON_UNESCAPED_UNICODE);
        exit;
    }
    echo json_encode([
        'ok'         => true,
        'flow_id'    => (string)($created['flow_id'] ?? ''),
        'name'       => (string)($created['flow']['name'] ?? ''),
        'enabled'    => !empty($created['flow']['enabled']),
        'manage_url' => '/automation?tab=flows',
        'message'    => '流程已创建（默认停用）。确认内容后到自动化流程里启用。',
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

$message = trim($input['message'] ?? '');
if (empty($message)) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => '消息不能为空']);
    exit;
}

$ai = json_read(DATA_DIR . '/ai-config.json');
if (!AiCenter::isConfigured()) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => '请先在「AI Agent 配置」中启用一个供应商并填写 API Key'], JSON_UNESCAPED_UNICODE);
    exit;
}
$temperature = $ai['temperature'] ?? 0.7;
$sessionKey = 'assistant_' . ($_SESSION['admin_user'] ?? session_id());

// 读取会话历史（最近 8 轮）
$history = json_read(DATA_DIR . '/assistant-sessions.json');
$conv = $history[$sessionKey] ?? [];
$conv[] = ['role' => 'user', 'content' => mb_substr($message, 0, 4000)];
$conv = array_slice($conv, -16); // 最多保留 16 条（8 轮）

$systemPrompt = <<<PROMPT
你是一个嵌入在 OpenFlow 网站后台的 AI 助手，名字叫「小助手」，形象亲切可爱（二次元风格）。
你的职责是帮助运营人员使用这个后台系统，回答关于后台功能、操作步骤、内容建议等问题。

后台主要功能（供你参考回答）：
- 内容：页面管理、文章管理（分类/标签/批量导入）、专题、活动、课程、资料下载、聚合页、媒体管理、免费图库（Pexels/Unsplash/Pixabay 素材搜索）
- SEO 与技术：页面 SEO、SEO 工具、批量 SEO 策略、301 重定向、结构化数据、健康检测
- 营销：WeChat 微信、线索管理、表单管理、提交记录、Campaign、分发渠道、社交媒体、转化组件、邮件、短信、二维码、UTM 生成器
- 系统：系统设置、运维工具、插件管理、主题管理、AI Agent、操作日志、数据导出、权限管理
- 前端：/article/slug 文章详情、/community 增长社区、/academy 内容学院

回答要求：
1. 用中文、简洁、条理清晰回复，可用 emoji 让语气友好
2. 涉及操作步骤时给出具体菜单路径（如「营销 → 表单管理」）
 3. 不要编造不存在的功能；不确定时建议用户查看对应页面
 4. 如果用户询问内容创作（写标题/摘要/文案），直接给出可用的成品
PROMPT;

// 生态市场技能：告诉 AI 有哪些可复用的 Skill 可推荐
$publishedSkills = array_values(array_filter(skills_all(), fn($s) => ($s['status'] ?? '') === 'published'));
if ($publishedSkills) {
    $skillLines = [];
    foreach ($publishedSkills as $s) $skillLines[] = '- ' . ($s['title'] ?? '') . '（' . ($s['type'] ?? '') . '）：' . mb_substr($s['description'] ?? '', 0, 50);
    $systemPrompt .= "\n\n【生态市场可用技能，可推荐给用户使用】\n" . implode("\n", $skillLines) . "\n用户可在 /marketplace.php 安装技能。";
}

// 技能自动匹配：根据用户消息识别意图，执行相关 tool 技能，注入结果
$skillExecuted = null;
if ($publishedSkills) {
    foreach ($publishedSkills as $s) {
        if (($s['type'] ?? '') !== 'tool') continue;
        $kws = array_merge($s['tags'] ?? [], ['数据', '运营', '统计']);
        $hit = false;
        foreach ($kws as $k) {
            if ($k !== '' && mb_strpos(mb_strtolower($message), mb_strtolower($k)) !== false) { $hit = true; break; }
        }
        if ($hit) {
            $r = skill_execute($s['id'], ['q' => $message]);
            if ($r['ok'] && ($r['type'] ?? '') === 'tool') {
                $skillExecuted = ['id' => $s['id'], 'title' => $s['title'], 'data' => $r['data']];
                $systemPrompt .= "\n\n【已执行技能「{$s['title']}」，结果供回答参考】\n" . json_encode($r['data'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            }
            break;
        }
    }
}

// RAG：注入知识库相关内容（语义检索 + 引用溯源）
$kbCited = knowledge_build_context_cited($message, 3);
if ($kbCited['context']) {
    $systemPrompt .= "\n\n【公司知识库参考】\n" . $kbCited['context'];
}

// ─── Copilot 数据问答：结果必须在调用模型之前注入 systemPrompt ───
// （此前拼在 AiCenter::chat() 之后，算了也用不上，等于数据问答是死的）
require_once __DIR__ . '/../lib/CopilotActions.php';
$quickData = copilot_quick_data($message);
if ($quickData) {
    $systemPrompt .= "\n\n【数据查询结果】\n" . ($quickData['data'] ?? '');
}

// 统一走 AiCenter：记账 + 额度闸门 + 分档超时（后台交互档）。
// 多轮上文用 history 传，最后一条 user 消息单独给。
$hist = array_slice($conv, 0, -1);
$r = AiCenter::chat($systemPrompt, mb_substr($message, 0, 4000), [
    'max_tokens'  => 2000,
    'temperature' => $temperature,
    'history'     => $hist,
    'feature'     => 'assistant',
    'tier'        => 'admin',
]);
if (empty($r['ok'])) {
    echo json_encode(['ok' => false, 'error' => $r['error'] ?? 'AI 请求失败'], JSON_UNESCAPED_UNICODE);
    exit;
}
$reply = (string)($r['text'] ?? '');

if ($reply !== '') {
    $conv[] = ['role' => 'assistant', 'content' => mb_substr($reply, 0, 4000)];
    $conv = array_slice($conv, -16);
    $history[$sessionKey] = $conv;
    json_write(DATA_DIR . '/assistant-sessions.json', $history);
}

// 意图识别 → 返回可执行的快捷操作（AI 助手聊天里的「去执行」按钮）
$actions = [];
$m = mb_strtolower($message);

// ─── Copilot 动作：自然语言 → 创建自动化流程（数据问答已在调用模型前注入）───
// 建自动化流程：只给「确认创建」提案，不直接落库（不允许草率上线）
$parsedFlow = copilot_parse_flow($message);
if ($parsedFlow) {
    $stepNames = array_map(static fn($s): string => (string)($s['action'] ?? ''), (array)($parsedFlow['steps'] ?? []));
    $actions[] = [
        'kind'    => 'confirm_flow',
        'icon'    => '🤖',
        'label'   => '确认创建自动化：「' . (string)($parsedFlow['name'] ?? '未命名') . '」（默认停用）',
        'flow'    => $parsedFlow,
        'summary' => '触发：' . (string)($parsedFlow['trigger'] ?? '') . '；动作：' . implode(' → ', $stepNames),
    ];
    // 同一句话也可以走画布一步步做（编排记录，不会自动运行）
    $actions[] = ['kind' => 'agent_canvas', 'icon' => '🧭', 'label' => '用画布一步步做', 'intent' => $message];
}
// 快捷入口一律给规范地址：不再输出 admin/*.php 原始路径（绕过统一入口，且 admin/wechat.php 根本不存在＝死链）
$want = [
    // [关键词, 按钮文案, 规范地址, 图标, 允许的权限键（与目标页守卫保持一致）]
    [['发文章', '文章'], '文章管理', '/content-hub?tab=articles', '📝', ['articles', 'content-hub']],
    [['写文章', '写一篇', '怎么写'], '写新文章', '/article-edit', '✍️', ['articles', 'content-hub']],
    [['导入', '搬运', '迁移'], '批量导入', '/api-batch', '📦', ['articles', 'content-hub']],
    [['课程', '课'], '课程管理', '/manage-courses', '🎓', ['courses']],
    [['线索', 'leads'], '线索管理', '/crm?tab=raw', '👥', ['crm', 'leads']],
    [['知识库', '知识'], '知识库', '/knowledge', '📚', ['knowledge', 'settings']],
    [['专题'], '专题管理', '/manage-topics', '📚', ['articles', 'content-hub']],
    [['表单'], '表单管理', '/forms', '📋', ['forms']],
    [['问卷', '调研'], '问卷管理', '/manage-survey', '📋', ['survey']],
    [['微信', '公众号'], '公众号设置', '/wechat-mp', '💬', ['wechat-mp', 'automation', 'settings']],
    [['seo', 'seo 标题', '搜索'], 'SEO 设置', '/content-hub?tab=seo', '🔍', ['seo', 'seo-tools', 'content-hub']],
    [['健康', '检测', '体检'], '健康检测', '/health-check', '🩺', ['settings']],
    [['图库', '素材搜索'], '免费图库', '/stock-photos', '🌄', ['media', 'content-hub']],
    [['素材', '图片', '上传'], '素材库', '/content-hub?tab=assets', '🖼️', ['media', 'dam', 'content-hub']],
    [['通知', '推送', '企微', '飞书'], '通知渠道', '/notify-channels', '📡', ['settings']],
    [['邮箱', '邮件'], '邮件营销', '/email', '📧', ['settings', 'email']],
    [['短信'], '短信营销', '/sms', '💬', ['sms']],
];
foreach ($want as [$kws, $label, $url, $icon, $perms]) {
    foreach ($kws as $k) {
        if (mb_strpos($m, $k) !== false) {
            if (has_any_perm($perms)) {
                $actions[] = ['label' => $label, 'url' => $url, 'icon' => $icon];
            }
            break;
        }
    }
}
$actions = array_slice(array_unique(array_map('json_encode', $actions), SORT_STRING), 0, 3);
$actions = array_map('json_decode', $actions);

echo json_encode(['ok' => true, 'reply' => $reply, 'actions' => $actions, 'sources' => $kbCited['sources'] ?? [], 'skill' => $skillExecuted], JSON_UNESCAPED_UNICODE);
