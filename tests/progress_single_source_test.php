<?php
declare(strict_types=1);
/**
 * 一期 18 契约：学习进度单一真源（课时级行记录）
 *   1. 精确标记 / 取消任意一课，不强制顺序
 *   2. 播放位置更新不改完成度，也不会把已完成的课改回未完成
 *   3. 显式取消才允许回退百分比；测验 / 后台完课不会被学习写入反向覆盖
 *   4. 百分比汇总写回 lf_enrollments（完课自动 completed）；无学籍不凭空建学籍
 *   5. 旧 progress.json 一次性迁移（只补不覆盖），之后不再被写入
 *   6. progress_all() 形状与旧接口一致
 */

$tmpData = sys_get_temp_dir() . '/of_progress_single_' . bin2hex(random_bytes(4));
foreach (['courses', 'members', 'cache', 'growth'] as $d) {
    @mkdir($tmpData . '/' . $d, 0755, true);
}
define('DATA_DIR', $tmpData);
define('SITE_ROOT', dirname(__DIR__));
$_SERVER['HTTP_HOST'] = 'example.test';
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';

require_once dirname(__DIR__) . '/admin/config.php';
restore_exception_handler();
Database::reset();
Database::migrate();
require_once dirname(__DIR__) . '/lib/ProgressSystem.php';
require_once dirname(__DIR__) . '/lib/LearnFlowAcademy.php';

$pass = 0;
$fail = 0;
function ok(bool $cond, string $label): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  [PASS] {$label}\n"; }
    else       { $fail++; echo "  [FAIL] {$label}\n"; }
}

echo "=== 一期 18：学习进度单一真源（lf_lesson_progress 行级记录）===\n";

$course = [
    'id'     => 'c_unify',
    'slug'   => 'unify-course',
    'title'  => '归一测试课',
    'status' => 'published',
    'chapters' => [[
        'lessons' => [
            ['id' => 'l1', 'title' => '第 1 课'],
            ['id' => 'l2', 'title' => '第 2 课'],
            ['id' => 'l3', 'title' => '第 3 课'],
            ['id' => 'l4', 'title' => '第 4 课'],
        ],
    ]],
];
json_write(DATA_DIR . '/courses/index.json', [$course]);
json_write(DATA_DIR . '/members/index.json', [
    ['id' => 'm1', 'email' => 'p18@example.test', 'name' => '有学籍学员'],
    ['id' => 'm2', 'email' => 'p18_free@example.test', 'name' => '无学籍学员'],
    ['id' => 'm3', 'email' => 'p18_legacy@example.test', 'name' => '旧数据学员'],
]);

// 旧 JSON：只作为一次性迁移输入
$legacy = ['m3' => ['c_unify' => [
    'l1' => ['done' => true,  'position' => 0,  'duration' => 0,   'last_at' => '2026-01-01 10:00:00'],
    'l2' => ['done' => false, 'position' => 30, 'duration' => 120, 'last_at' => '2026-01-01 10:05:00'],
]]];
json_write(DATA_DIR . '/courses/progress.json', $legacy);
$legacySnapshot = (string)file_get_contents(DATA_DIR . '/courses/progress.json');

try {
    lf_enrollment_upsert('p18@example.test', 'unify-course', 'active', ['progress' => 0]);

    // ── 1. 精确标记，不强制顺序 ──
    progress_done('m1', 'c_unify', 'l3');
    $pg = progress_get('m1', 'c_unify');
    ok(!empty($pg['l3']['done']), '标记第 3 课完成');
    ok(empty($pg['l1']['done']) && empty($pg['l2']['done']) && empty($pg['l4']['done']), '其它课时不受影响（不强制顺序）');
    $sum = progress_summary('m1', 'c_unify', $course);
    ok((int)$sum['done'] === 1 && (int)$sum['percent'] === 25, '完成 1/4 → 25%');

    progress_done('m1', 'c_unify', 'l1');
    $sum2 = progress_summary('m1', 'c_unify', $course);
    ok((int)$sum2['done'] === 2 && (int)$sum2['percent'] === 50, '跳课学习：完成 2/4 → 50%');
    ok(empty(progress_get('m1', 'c_unify')['l2']['done']), '中间未学的第 2 课仍为未完成');

    // ── 2. 播放位置不改完成度 ──
    progress_set('m1', 'c_unify', 'l2', ['done' => false, 'position' => 30, 'duration' => 120]);
    $pg2 = progress_get('m1', 'c_unify');
    ok((int)$pg2['l2']['position'] === 30 && (int)$pg2['l2']['duration'] === 120, '播放缓存写入');
    ok(empty($pg2['l2']['done']), '播放中的课时不算完成');
    ok((int)progress_summary('m1', 'c_unify', $course)['percent'] === 50, '播放更新不改百分比');

    progress_set('m1', 'c_unify', 'l3', ['done' => false, 'position' => 10, 'duration' => 90]);
    ok(!empty(progress_get('m1', 'c_unify')['l3']['done']), '播放更新不会把已完成的课改回未完成');

    // ── 3. 显式取消才回退 ──
    progress_undone('m1', 'c_unify', 'l3');
    ok(empty(progress_get('m1', 'c_unify')['l3']['done']), '显式取消第 3 课');
    $row = lfp_enrollment_row('p18@example.test', 'c_unify');
    ok((int)($row['progress'] ?? -1) === 25, '取消后百分比汇总回写为 25%');

    // ── 4. 完课保护：测验 / 后台完课不被学习写入反向覆盖 ──
    lf_enrollment_upsert('p18@example.test', 'unify-course', 'completed', ['progress' => 100]);
    progress_set('m1', 'c_unify', 'l2', ['done' => false, 'position' => 45, 'duration' => 120]);
    $row2 = lfp_enrollment_row('p18@example.test', 'c_unify');
    ok((int)($row2['progress'] ?? -1) === 100 && (string)($row2['status'] ?? '') === 'completed', '后台/测验完课不被播放写入反向覆盖');
    progress_undone('m1', 'c_unify', 'l1');
    $row3 = lfp_enrollment_row('p18@example.test', 'c_unify');
    ok((int)($row3['progress'] ?? -1) === 0 && (string)($row3['status'] ?? '') === 'active', '显式取消才允许回退（0% / active）');

    // ── 5. 全部完成 → 100% + completed ──
    foreach (['l1', 'l2', 'l3', 'l4'] as $lid) progress_done('m1', 'c_unify', $lid);
    $row4 = lfp_enrollment_row('p18@example.test', 'c_unify');
    ok((int)($row4['progress'] ?? -1) === 100 && (string)($row4['status'] ?? '') === 'completed', '全部完成 → 100% 且学籍转 completed');
    ok((int)progress_summary('m1', 'c_unify', $course)['percent'] === 100, 'summary 百分比 = 100');

    // ── 6. 无学籍学员：能记课时，不建学籍 ──
    progress_done('m2', 'c_unify', 'l2');
    ok(!empty(progress_get('m2', 'c_unify')['l2']['done']), '无学籍学员也能记录课时进度');
    ok(lf_enrollment_list('p18_free@example.test', '', 50) === [], '无学籍学员不会被凭空建学籍');

    // ── 7. 旧 JSON 一次性迁移 ──
    $m3 = progress_get('m3', 'c_unify');
    ok(!empty($m3['l1']['done']) && (int)($m3['l2']['position'] ?? 0) === 30, '旧 JSON 课时记录已迁移进新表');
    ok(is_file(DATA_DIR . '/courses/.progress-migrated.json'), '迁移标记文件已写入');
    ok((string)file_get_contents(DATA_DIR . '/courses/progress.json') === $legacySnapshot, '旧 JSON 文件未被改写（单一写路径）');
    $before = count(lfp_all());
    progress_get('m3', 'c_unify');
    ok(count(lfp_all()) === $before, '重复读取不会重复迁移');

    // ── 8. progress_all() 形状兼容 ──
    $all = progress_all();
    ok(isset($all['m1']['c_unify']['l1']['done']) && array_key_exists('last_at', $all['m1']['c_unify']['l1']), 'progress_all() 保持 member → course → lesson 形状');
    ok(!empty($all['m3']['c_unify']['l1']['done']), '迁移数据出现在聚合视图里');
} finally {
    $rm = static function (string $d) use (&$rm): void {
        if (!is_dir($d)) return;
        foreach (scandir($d) ?: [] as $f) {
            if ($f === '.' || $f === '..') continue;
            $p = $d . '/' . $f;
            is_dir($p) ? $rm($p) : @unlink($p);
        }
        @rmdir($d);
    };
    $rm($tmpData);
}

echo "\n结果：{$pass} 通过，{$fail} 失败\n";
exit($fail > 0 ? 1 : 0);
