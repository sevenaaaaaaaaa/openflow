<?php
declare(strict_types=1);
/**
 * 课程进度回填验收（DataConnector::syncCourses）
 *
 * 之前这里按「扁平行数组」遍历 progress_all()，而它实际是
 * member_id => course_id => lesson_id => state，于是回填永远跑不到任何学员
 * （静默失效）：「课程学习者 / 活跃学员」标签与课程属性一直回填不上。
 */

$tmpData = sys_get_temp_dir() . '/of-dc-courses-' . bin2hex(random_bytes(4));
foreach (['cdp', 'courses', 'members', 'cache'] as $d) {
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
require_once dirname(__DIR__) . '/lib/DataConnector.php';

$pass = 0;
$fail = 0;
function ok(bool $cond, string $label): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  [PASS] {$label}\n"; }
    else       { $fail++; echo "  [FAIL] {$label}\n"; }
}

echo "=== 课程进度回填（DataConnector::syncCourses）===\n";

json_write(DATA_DIR . '/courses/index.json', [[
    'id' => 'c1', 'slug' => 'c1', 'title' => '回填测试课', 'status' => 'published',
    'chapters' => [['lessons' => [['id' => 'l1'], ['id' => 'l2']]]],
]]);
json_write(DATA_DIR . '/members/index.json', [['id' => 'm1', 'email' => 'dc@example.test', 'name' => '学员']]);
json_write(DATA_DIR . '/cdp/identity.json', [
    'identities' => ['member:m1' => 'usr_1'],
    'profile'    => ['usr_1' => ['tags' => [], 'properties' => []]],
]);

try {
    // 真实学习记录：l1 完成、l2 只播放到一半
    progress_set('m1', 'c1', 'l1', ['done' => true]);
    progress_set('m1', 'c1', 'l2', ['done' => false, 'position' => 30, 'duration' => 120]);

    $r = DataConnector::syncCourses();
    ok((int)($r['count'] ?? 0) === 1, '回填到 1 位学员（之前恒为 0）');
    ok((int)($r['members'] ?? 0) === 1, '识别出 1 位有学习记录的学员');

    $g = json_read(DATA_DIR . '/cdp/identity.json');
    $p = $g['profile']['usr_1'] ?? [];
    ok((int)($p['properties']['courses_enrolled'] ?? 0) === 1, 'courses_enrolled = 1');
    ok((int)($p['properties']['courses_completed'] ?? 0) === 1, 'courses_completed = 1（按已完成课时数）');
    ok(in_array('课程学习者', (array)($p['tags'] ?? []), true), '打了「课程学习者」标签');
    ok(in_array('活跃学员', (array)($p['tags'] ?? []), true), '打了「活跃学员」标签');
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
