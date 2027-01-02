<?php
declare(strict_types=1);
/**
 * 内容对象发布验收（发布页按 (type,id) 选对象）
 *
 *   php tests/publish_objects_test.php
 *
 * 1. mflow_object_list 能按类型列出对象（各存储形态、未知类型、去重、limit）
 * 2. 定时发布支持内容对象（content_type/object_id），队列执行走 publishObject
 * 3. 旧的按文章排队的任务仍然可用（兼容）
 */

$tmpData = sys_get_temp_dir() . '/of-pub-objects-' . bin2hex(random_bytes(4));
foreach (['articles', 'cache', 'growth'] as $d) {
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
require_once dirname(__DIR__) . '/lib/MFlowFactory.php';
require_once dirname(__DIR__) . '/lib/SocialPublisher.php';

$pass = 0;
$fail = 0;
function ok(bool $cond, string $label): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  [PASS] {$label}\n"; }
    else       { $fail++; echo "  [FAIL] {$label}\n"; }
}

echo "=== 内容对象发布（按 (type,id)）===\n";

json_write(DATA_DIR . '/articles/index.json', [
    ['id' => 'a1', 'title' => '已发布文章', 'status' => 'published', 'slug' => 'hello'],
    ['id' => 'a2', 'title' => '草稿文章',   'status' => 'draft',     'slug' => 'draft'],
]);
// 数组列表形态
json_write(DATA_DIR . '/downloads.json', [
    ['id' => 'd1', 'title' => '资料一', 'status' => 'published'],
    ['id' => 'd2', 'title' => '资料二', 'status' => 'draft'],
]);
// 「id 作键」形态
json_write(DATA_DIR . '/topics.json', [
    't1' => ['title' => '专题一', 'status' => 'published'],
    't2' => ['title' => '专题二', 'status' => 'published'],
]);
json_write(DATA_DIR . '/slide-decks.json', [
    ['id' => 'k1', 'topic' => '幻灯片一'],
]);

try {
    // ── 1. 按类型列举 ──
    $arts = mflow_object_list('article');
    ok(count($arts) === 2, '文章列出 2 条（含草稿，由页面按状态筛）');
    ok(($arts[0]['type'] ?? '') === 'article' && ($arts[0]['id'] ?? '') !== '', '每条都带 type / id');
    ok(($arts[0]['title'] ?? '') !== '' && ($arts[0]['status'] ?? '') !== '', '每条都带标题与状态');

    $dl = mflow_object_list('download');
    ok(count($dl) === 2 && ($dl[0]['id'] ?? '') === 'd1', '下载资料（数组列表形态）列出 2 条');

    $tp = mflow_object_list('topic');
    ok(count($tp) === 2, '专题（id 作键形态）列出 2 条');
    ok(($tp[0]['id'] ?? '') === 't1' && ($tp[0]['title'] ?? '') === '专题一', 'id 作键形态能取到 id 与标题');

    $dk = mflow_object_list('deck');
    ok(count($dk) === 1 && ($dk[0]['title'] ?? '') === '幻灯片一', '幻灯片标题回落到 topic 字段');

    ok(mflow_object_list('不存在的类型') === [], '未知类型返回空数组');
    ok(count(mflow_object_list('download', 1)) === 1, 'limit 生效');

    // 去重：同一 id 出现两次只留一条
    json_write(DATA_DIR . '/podcasts.json', [
        ['id' => 'p1', 'title' => '播客一'],
        ['id' => 'p1', 'title' => '播客一（重复）'],
    ]);
    ok(count(mflow_object_list('podcast')) === 1, '同 id 重复只留一条');

    // ── 2. 定时发布支持内容对象 ──
    $task = SocialPublisher::scheduleObject('download', 'd1', ['zhihu'], '2030-01-01 10:00');
    ok(($task['content_type'] ?? '') === 'download' && ($task['object_id'] ?? '') === 'd1', '队列任务带 content_type / object_id');
    ok(($task['article_id'] ?? 'x') === '', '非文章对象的 article_id 留空（不冒充文章）');
    ok(($task['title'] ?? '') === '资料一', '任务标题取自对象解析');

    // 到点执行：对象不存在时给出明确原因，且不触网
    $missing = SocialPublisher::scheduleObject('download', 'no-such-id', ['zhihu'], '2000-01-01 10:00');
    $done = SocialPublisher::processQueue();
    ok(!in_array($missing['id'], $done, true), '失败的对象任务不会标记完成（进入重试）');
    $queue = json_read(DATA_DIR . '/publish-queue.json');
    $sent = null;
    foreach ($queue as $q) if (($q['id'] ?? '') === $missing['id']) $sent = $q;
    ok(($sent['status'] ?? '') === 'pending' && !empty($sent['next_retry_at']), '失败任务进入退避重试');
    ok((int)($sent['attempts'] ?? 0) === 1, '已尝试 1 次');
    $msg = (string)($sent['results']['zhihu']['message'] ?? '');
    ok(str_contains($msg, '内容对象不存在'), '对象不存在时给出明确原因（不是「文章不存在」）');

    // 第 3 次失败后不再重试，标记 sent
    foreach ($queue as &$q) {
        if (($q['id'] ?? '') === $missing['id']) { $q['attempts'] = 2; $q['next_retry_at'] = 0; }
    }
    unset($q);
    json_write(DATA_DIR . '/publish-queue.json', $queue);
    $done3 = SocialPublisher::processQueue();
    ok(in_array($missing['id'], $done3, true), '第 3 次失败后标记完成、不再重试');

    // ── 3. 兼容：旧的按文章排队仍可用 ──
    $legacy = SocialPublisher::schedule(['id' => 'no-such-article', 'title' => '旧任务'], ['zhihu'], '2000-01-01 10:00');
    SocialPublisher::processQueue();
    $queue2 = json_read(DATA_DIR . '/publish-queue.json');
    $legacySent = null;
    foreach ($queue2 as $q) if (($q['id'] ?? '') === $legacy['id']) $legacySent = $q;
    ok(($legacySent['status'] ?? '') === 'pending' && (int)($legacySent['attempts'] ?? 0) === 1, '旧文章任务仍会被处理（失败进入重试）');
    ok(str_contains((string)($legacySent['results']['zhihu']['message'] ?? ''), '文章不存在'), '旧任务仍走文章分支');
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
