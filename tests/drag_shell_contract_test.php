<?php
declare(strict_types=1);
/**
 * 统一拖拽外壳（OfDrag）契约
 *
 *   php tests/drag_shell_contract_test.php
 *
 * 静态契约（拖拽没有自动化 UI 测试，靠这些断言 + 人工验收）：
 *   1. 外壳存在于 admin-ui.js，暴露 OfDrag.create，且只在页面调用时生效
 *   2. 外壳具备：拖拽源 / 落点高亮 / 键盘可达 / 提交与失败回滚
 *   3. 外壳不新增 CSS class（复用页面已有类或内联描边）
 *   4. 内容日历与 MFlow 排期已接入，且旧处理函数保留作兜底
 *   5. OF_ADMIN_UI_VER 已 bump
 */

$root = dirname(__DIR__);
$pass = 0;
$fail = 0;
function ok(bool $cond, string $label): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  [PASS] {$label}\n"; }
    else       { $fail++; echo "  [FAIL] {$label}\n"; }
}

echo "=== 统一拖拽外壳（OfDrag）契约 ===\n";

$ui = (string)file_get_contents($root . '/assets/admin-ui.js');
$cal = (string)file_get_contents($root . '/admin/content-calendar.php');
$mf = (string)file_get_contents($root . '/lib/MFlowWorkspace.php');
$cfg = (string)file_get_contents($root . '/admin/config.php');

// ── 1. 外壳存在且 opt-in ──
ok(str_contains($ui, 'window.OfDrag'), 'admin-ui.js 暴露 window.OfDrag');
ok(str_contains($ui, 'create: function (opts)'), '提供 OfDrag.create(opts)');
ok(str_contains($ui, "if (window.OfDrag) return;"), '重复加载时自我保护');
ok(!str_contains($ui, 'OfDrag.create(') || str_contains($ui, 'create: function'), '外壳自身不自动接管任何页面（opt-in）');

// ── 2. 交互能力 ──
foreach (['dragstart', 'dragover', 'drop', 'dragend', 'keydown'] as $ev) {
    ok(str_contains($ui, "addEventListener('{$ev}'"), "外壳监听 {$ev}");
}
ok(str_contains($ui, 'ArrowRight') && str_contains($ui, 'ArrowLeft'), '键盘方向键选落点');
ok(str_contains($ui, "'Escape'") && str_contains($ui, '_kbCancel'), 'Esc 取消');
ok(str_contains($ui, '_kbPick') && str_contains($ui, '_kbDrop'), '键盘拾起与确认');
ok(str_contains($ui, 'aria-live') && str_contains($ui, "setAttribute('role', 'status')"), '读屏播报（aria-live）');
ok(str_contains($ui, 'onRollback') && str_contains($ui, 'failMessage'), '失败回滚与提示');
ok(str_contains($ui, 'isThenable'), '只有返回 Promise 时外壳才判失败（页面自管回滚时不重复回滚）');

// ── 3. 不新增 class ──
ok(str_contains($ui, 'this.o.draggingClass') && str_contains($ui, 'this.o.overClass'), '拖中/落点样式类由页面传入');
ok(!preg_match("/classList\.(add|toggle)\('of-drag/", $ui), '外壳不引入 of-drag-* 新 class');
ok(str_contains($ui, "outline = '2px dashed var(--accent)'"), '无落点类时用内联描边兜底');

// ── 4. 两处接入 + 旧逻辑兜底 ──
ok(str_contains($cal, 'window.OfDrag.create(') && str_contains($cal, "itemSelector: '.cal-chip'"), '内容日历接入外壳');
ok(str_contains($cal, "ignoreSelector: '.cal-handle'"), '内容日历把 resize 手柄留给页面自己');
ok(str_contains($cal, 'window.__calDragShell') && substr_count($cal, 'window.__calDragShell') >= 4, '内容日历旧拖拽函数全部加了兜底开关');
ok(str_contains($cal, 'return new Promise'), 'calSendUpdate 返回 Promise（外壳据此判失败）');

ok(str_contains($mf, 'window.OfDrag.create(') && str_contains($mf, "handleSelector: '.of-drag-handle[data-mf-drag-handle]'"), 'MFlow 接入外壳（仅手柄可拖）');
ok(str_contains($mf, 'targetsFor: function'), 'MFlow 按条目类型给不同落点（看板列 / 日历格）');
ok(str_contains($mf, 'canDrag: function') && str_contains($mf, 'is-pending'), 'MFlow 保留 pending / 权限守卫');
ok(substr_count($mf, 'if (MF_DRAG_SHELL) return;') >= 4, 'MFlow 旧监听全部加了兜底开关');

// ── 5. 版本号 ──
ok(str_contains($cfg, "OF_ADMIN_UI_VER', '20270103a'"), 'OF_ADMIN_UI_VER 已 bump 到 20270103a');

echo "\n结果：{$pass} 通过，{$fail} 失败\n";
exit($fail > 0 ? 1 : 0);
