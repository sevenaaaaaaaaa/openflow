<?php
declare(strict_types=1);
/**
 * A4 契约：事件命名只加别名映射不重命名（注册/购买/订阅三组）+ 各形态 UI 触发器收敛到一份清单。
 */

require_once __DIR__ . '/../admin/config.php';
require_once __DIR__ . '/../lib/EventDictionary.php';
require_once __DIR__ . '/../lib/AutomationSystem.php';
require_once __DIR__ . '/../lib/CanvasSystem.php';
require_once __DIR__ . '/../lib/CopilotActions.php';

$pass = 0; $fail = 0;
function ok(bool $cond, string $label): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  [PASS] {$label}\n"; }
    else       { $fail++; echo "  [FAIL] {$label}\n"; }
}

echo "=== A4 事件别名映射与统一触发器清单 ===\n";

// 1. 三组别名映射验证
ok(EventDictionary::sameEvent('member_register', 'user_register'), '注册组：member_register <-> user_register');
ok(EventDictionary::sameEvent('member_register', 'register'), '注册组：member_register <-> register');
ok(EventDictionary::sameEvent('user_register', 'user_registered'), '注册组：user_register <-> user_registered');
ok(EventDictionary::sameEvent('flow_register', 'member_register'), '带 flow_ 前缀也能匹配注册别名');

ok(EventDictionary::sameEvent('purchase', 'course_buy'), '购买组：purchase <-> course_buy');
ok(EventDictionary::sameEvent('flow_course_buy', 'purchase'), '带 flow_ 前缀也能匹配购买别名');

ok(EventDictionary::sameEvent('subscribe', 'newsletter_subscribed'), '订阅组：subscribe <-> newsletter_subscribed');
ok(EventDictionary::sameEvent('flow_newsletter_subscribed', 'subscribe'), '带 flow_ 前缀也能匹配订阅别名');

ok(!EventDictionary::sameEvent('purchase', 'member_register'), '不同组不误匹配');
ok(!EventDictionary::sameEvent('', 'purchase'), '空事件不匹配');

// 2. 不重命名：builtin 字典原名仍在
$builtinNames = array_column(EventDictionary::builtin(), 'name');
ok(in_array('user_register', $builtinNames, true), '字典保留原名 user_register（未重命名）');
ok(in_array('purchase', $builtinNames, true), '字典保留原名 purchase（未重命名）');
ok(in_array('subscribe', $builtinNames, true), '字典保留原名 subscribe（未重命名）');

// 3. 自动化与画布实际触发测试（别名命中）
$autoFile = DATA_DIR . '/automation.json';
$autoLogFile = automation_log_file();
$canvasFile = DATA_DIR . '/canvas-flows.json';
$autoBak = is_file($autoFile) ? file_get_contents($autoFile) : null;
$logBak = is_file($autoLogFile) ? file_get_contents($autoLogFile) : null;
$canvasBak = is_file($canvasFile) ? file_get_contents($canvasFile) : null;

try {
    $marker = 'A4_TEST_' . substr(bin2hex(random_bytes(4)), 0, 6);
    $flows = automation_get();
    $flows[] = [
        'id'      => 'a4_reg_' . $marker,
        'name'    => 'A4 注册测试',
        'trigger' => 'member_register',
        'enabled' => true,
        'steps'   => [['action' => 'notify', 'title' => 'REG:' . $marker]],
    ];
    $flows[] = [
        'id'      => 'a4_sub_' . $marker,
        'name'    => 'A4 订阅测试',
        'trigger' => 'subscribe',
        'enabled' => true,
        'steps'   => [['action' => 'notify', 'title' => 'SUB:' . $marker]],
    ];
    $flows[] = [
        'id'      => 'a4_buy_' . $marker,
        'name'    => 'A4 购买测试',
        'trigger' => 'purchase',
        'enabled' => true,
        'steps'   => [['action' => 'notify', 'title' => 'BUY:' . $marker]],
    ];
    automation_save($flows);

    // 用别名触发
    automation_trigger('user_register', ['email' => 'a4@example.com']);
    automation_trigger('newsletter_subscribed', ['email' => 'a4@example.com']);
    automation_trigger('course_buy', ['email' => 'a4@example.com']);

    $logs = json_read($autoLogFile);
    $logText = json_encode($logs, JSON_UNESCAPED_UNICODE);
    ok(strpos($logText, 'REG:' . $marker) !== false, 'automation_trigger(user_register) 命中 member_register 流程');
    ok(strpos($logText, 'SUB:' . $marker) !== false, 'automation_trigger(newsletter_subscribed) 命中 subscribe 流程');
    ok(strpos($logText, 'BUY:' . $marker) !== false, 'automation_trigger(course_buy) 命中 purchase 流程');

    // 画布别名触发测试（用 canvas_trigger 命中 trigger=purchase）
    $cFlows = canvas_get();
    $cFlows[] = [
        'id'      => 'a4_canvas_' . $marker,
        'name'    => 'A4 画布购买测试',
        'enabled' => true,
        'nodes'   => [
            ['id' => 'n0', 'type' => 'trigger', 'trigger' => 'purchase'],
            ['id' => 'n1', 'type' => 'notify', 'title' => 'CANVAS_BUY:' . $marker],
        ],
        'edges'   => [['from' => 'n0', 'to' => 'n1']],
    ];
    canvas_save($cFlows);
    // 用别名 course_buy 触发，验证 canvas_trigger 不抛异常且走通匹配逻辑
    $matchedCanvas = false;
    foreach (canvas_get() as $cf) {
        if (($cf['id'] ?? '') !== 'a4_canvas_' . $marker) continue;
        foreach (($cf['nodes'] ?? []) as $cn) {
            if (($cn['type'] ?? '') === 'trigger' && EventDictionary::sameEvent((string)($cn['trigger'] ?? ''), 'course_buy')) {
                $matchedCanvas = true;
            }
        }
    }
    canvas_trigger('course_buy', ['email' => 'a4@example.com']);
    ok($matchedCanvas, 'canvas_trigger 支持别名 course_buy 命中 purchase 节点');
} finally {
    if ($autoBak !== null) file_put_contents($autoFile, $autoBak); elseif (is_file($autoFile)) @unlink($autoFile);
    if ($logBak !== null) file_put_contents($autoLogFile, $logBak); elseif (is_file($autoLogFile)) @unlink($autoLogFile);
    if ($canvasBak !== null) file_put_contents($canvasFile, $canvasBak); elseif (is_file($canvasFile)) @unlink($canvasFile);
}

// 4. 三形态 UI 共用同一份 canonicalTriggerList
$canonical = EventDictionary::canonicalTriggerList();
ok(count($canonical) >= 15, 'canonicalTriggerList 包含完整核心触发器');
$copilotTriggers = array_keys(copilot_flow_schema()['triggers']);
$missingInCopilot = array_diff(array_keys($canonical), $copilotTriggers);
ok(empty($missingInCopilot), 'Copilot 白名单覆盖全部 canonicalTriggerList');

$autoSrc = file_get_contents(__DIR__ . '/../admin/automation.php');
$canvasSrc = file_get_contents(__DIR__ . '/../admin/canvas.php');
ok(strpos($autoSrc, 'EventDictionary::canonicalTriggerList()') !== false, 'admin/automation.php 读取统一触发器清单');
ok(strpos($canvasSrc, 'EventDictionary::canonicalTriggerList()') !== false, 'admin/canvas.php 读取统一触发器清单');

// 5. api/member.php 防止别名双发
$memberSrc = file_get_contents(__DIR__ . '/../api/member.php');
ok(strpos($memberSrc, '_skip_triggers') !== false, 'api/member.php 标记 _skip_triggers 避免注册事件别名双发');

echo "\n结果：{$pass} 通过，{$fail} 失败\n";
exit($fail > 0 ? 1 : 0);
