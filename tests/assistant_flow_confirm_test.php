<?php
declare(strict_types=1);
/**
 * 三期 3 · 「不允许草率上线」契约测试：建自动化必须确认 + 默认停用 + 有管理入口
 *
 *   php tests/assistant_flow_confirm_test.php
 *
 * 验：copilot_create_flow 一律默认停用；小助手聊天路径只给「确认创建」提案、不直接落库；
 *     confirm_flow 端点要求 POST + CSRF；非法流程仍被白名单拒绝。
 */

$tmp = sys_get_temp_dir() . '/of-flowconfirm-' . getmypid() . '-' . bin2hex(random_bytes(3));
@mkdir($tmp, 0777, true);
putenv('OF_DATA_DIR=' . $tmp);
putenv('OF_UPLOAD_DIR=' . $tmp . '/uploads');
$_SERVER['HTTP_HOST'] = 'localhost';
$_SERVER['REQUEST_METHOD'] = 'GET';

$pass = 0; $fail = 0;
function ok(bool $cond, string $label): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  [PASS] {$label}\n"; }
    else { $fail++; echo "  [FAIL] {$label}\n"; }
}

require_once __DIR__ . '/../admin/config.php';
require_once __DIR__ . '/../lib/CopilotActions.php';

echo "=== 建流程必须确认 + 默认停用 ===\n";

// ── 1. 落库一律默认停用 ──
$created = copilot_create_flow([
    'name'    => '新用户欢迎邮件',
    'trigger' => 'member_register',
    'steps'   => [['action' => 'send_email', 'subject' => '欢迎', 'content' => '你好 {name}']],
]);
ok(!empty($created['ok']), '合法流程可创建');
ok(($created['flow']['enabled'] ?? true) === false, '创建后默认停用（不允许草率上线）');
$flows = automation_get();
$found = null;
foreach ($flows as $f) if (($f['id'] ?? '') === ($created['flow_id'] ?? '')) $found = $f;
ok(is_array($found) && ($found['enabled'] ?? true) === false, '落库记录也是停用状态');
ok(($found['source'] ?? '') === 'copilot', '来源标记为 copilot');

// ── 2. 白名单仍然生效 ──
$bad = copilot_create_flow(['name' => '越权', 'trigger' => 'purchase', 'steps' => [['action' => 'rm_rf', 'path' => '/']]]);
ok(empty($bad['ok']), '非法动作仍被白名单拒绝');

// ── 3. 聊天路径不直接落库 ──
$api = (string)file_get_contents(__DIR__ . '/../api/assistant.php');
ok(str_contains($api, "'confirm_flow'") && str_contains($api, "kind'    => 'confirm_flow'"), '聊天路径只给「确认创建」提案');
ok(!str_contains($api, 'copilot_create_flow($parsedFlow)'), '聊天路径不再直接建流程');
ok(str_contains($api, "action=confirm_flow") || str_contains($api, "=== 'confirm_flow'"), '提供显式确认端点');
ok(str_contains($api, 'csrf_verify()'), '确认端点校验 CSRF');
ok(str_contains($api, "需要 POST 请求"), '确认端点要求 POST');
ok(str_contains($api, "'manage_url' => '/automation?tab=flows'"), '创建后给出可管理入口');

// ── 4. 前端必须弹确认 ──
$cfg = (string)file_get_contents(__DIR__ . '/../admin/config.php');
ok(str_contains($cfg, 'fcConfirmFlow') && str_contains($cfg, 'data-fc-confirm'), '前端渲染确认按钮');
ok(str_contains($cfg, 'window.ofConfirm'), '点击后弹确认框');
ok(str_contains($cfg, 'data-fc-canvas') && str_contains($cfg, 'ofAgentOpen'), '同一句话可改走画布一步步做');

// ── 5. 编排记录 → 自动化草稿：只转事件语义节点，其余拒绝并说明 ──
require_once __DIR__ . '/../lib/IntentCanvas.php';
$draft = ic_automation_draft(['userloop_email'], ['userloop_email' => ['subject' => '欢迎', 'body' => '你好 {name}']]);
ok(!empty($draft['ok']) && count((array)($draft['flow']['steps'] ?? [])) === 1, '邮件节点可转成自动化步骤');
ok(($draft['flow']['steps'][0]['action'] ?? '') === 'send_email' && ($draft['flow']['steps'][0]['subject'] ?? '') === '欢迎', '转换保留配置的标题与正文');
ok(($draft['flow']['trigger'] ?? '') === 'form_submit', '触发器默认 form_submit（可到管理入口里改）');

$draft2 = ic_automation_draft(['userloop_wechat'], ['userloop_wechat' => ['tag' => '私域新客']]);
ok(!empty($draft2['ok']) && count((array)($draft2['flow']['steps'] ?? [])) === 2, '微信节点转成打标签 + 通知两步');

$bad = ic_automation_draft(['mflow_draft', 'websflow_landing']);
ok(empty($bad['ok']) && ($bad['error'] ?? '') === 'unsupported_nodes', '一次性管理动作节点被拒绝转换');
ok(in_array('创建内容选题 / 草稿', (array)($bad['unsupported'] ?? []), true), '拒绝时说明是哪些节点');

ok((ic_automation_draft([])['error'] ?? '') === 'no_steps', '空节点链返回 no_steps');
ok((ic_automation_draft(['nope'])['error'] ?? '') === 'unsupported_nodes', '未知节点 id 也被拒绝');

$api2 = (string)file_get_contents(__DIR__ . '/../api/intent-canvas.php');
ok(str_contains($api2, "'automation_draft'") && str_contains($api2, 'need_confirm'), '转换端点要求显式确认');

echo "\n结果：" . $pass . " 通过，" . $fail . " 失败\n";
exit($fail > 0 ? 1 : 0);
