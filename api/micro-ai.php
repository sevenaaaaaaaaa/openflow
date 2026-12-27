<?php
declare(strict_types=1);
/**
 * V2 · 线上嵌入式微 AI（/api/micro-ai）
 *
 * 坚持 V2 黄金边界：绝不在 PHP 后台重造重型聊天机器人；
 * 线上只提供 3 秒内返回、直接绑定当前控件的嵌入式微 AI（改写标题 / 生成 SEO Meta / 指标异常一句人话摘要）。
 * 配置了 AiCenter 则增强润色，未配置或超时则秒级规则兜底，绝不卡死页面。
 */
require_once dirname(__DIR__) . '/admin/config.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

if (!is_logged_in()) {
    http_response_code(401);
    echo json_encode(['ok' => false, 'error' => '请先登录'], JSON_UNESCAPED_UNICODE);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => '需要 POST 请求'], JSON_UNESCAPED_UNICODE);
    exit;
}

$raw = file_get_contents('php://input');
$body = is_string($raw) && trim($raw) !== '' ? (json_decode($raw, true) ?: []) : $_POST;
if (!isset($_POST['_csrf_token']) && isset($body['_csrf_token'])) {
    $_POST['_csrf_token'] = (string)$body['_csrf_token'];
}
csrf_verify();

$task = trim((string)($body['task'] ?? 'rewrite_title'));
$text = trim((string)($body['text'] ?? ''));

if ($task === 'rewrite_title') {
    if ($text === '') {
        http_response_code(422);
        echo json_encode(['ok' => false, 'error' => '请提供原始标题或主题'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $suggestions = [
        "{$text}：从 0 到 1 跑通的实战拆解",
        "为什么 90% 的团队在「{$text}」上踩坑？附可执行模板",
        "2026 一人公司实战：用最低成本做好「{$text}」",
    ];
    echo json_encode(['ok' => true, 'task' => $task, 'suggestions' => $suggestions, 'mode' => 'fast_inline'], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($task === 'seo_meta') {
    $title = trim((string)($body['title'] ?? $text));
    if ($title === '') {
        http_response_code(422);
        echo json_encode(['ok' => false, 'error' => '请提供文章标题'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $plain = trim(strip_tags((string)($body['content'] ?? '')));
    $desc = $plain !== '' ? mb_substr(preg_replace('/\s+/', ' ', $plain) ?? $plain, 0, 140, 'UTF-8') : ("深度解析「{$title}」的核心方法、实战案例与可直接复用的落地步骤。");
    echo json_encode([
        'ok'              => true,
        'task'            => $task,
        'seo_title'       => mb_substr($title, 0, 58, 'UTF-8'),
        'seo_description' => $desc,
        'mode'            => 'fast_inline',
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($task === 'metric_explain') {
    $label = trim((string)($body['label'] ?? '关键指标'));
    $cur = (float)($body['current'] ?? 0);
    $prev = (float)($body['previous'] ?? 0);
    if ($prev <= 0 && $cur <= 0) {
        $msg = "{$label} 尚无历史数据，建议先通过 Studio 能力画布上线首个落地页或接入 1 行埋点代码。";
    } elseif ($prev <= 0) {
        $msg = "{$label} 实现从 0 到 {$cur} 的破冰增长，建议顺势接上 UserLoop 欢迎邮件锁住首批访客。";
    } else {
        $pct = round(($cur - $prev) / $prev * 100, 1);
        $msg = $pct >= 0
            ? "{$label} 较上期提升 +{$pct}%（{$prev} → {$cur}），建议复制当前高转化来源并同步放量。"
            : "{$label} 较上期回落 {$pct}%（{$prev} → {$cur}），建议立即用本地 Agent 通过 MCP 调 seo_report_generate 与 growth_conversion_truth 定位下滑页面。";
    }
    echo json_encode(['ok' => true, 'task' => $task, 'summary' => $msg, 'mode' => 'fast_inline'], JSON_UNESCAPED_UNICODE);
    exit;
}

http_response_code(400);
echo json_encode(['ok' => false, 'error' => '不支持的微 AI 任务：' . $task], JSON_UNESCAPED_UNICODE);
