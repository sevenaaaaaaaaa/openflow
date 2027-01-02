<?php
declare(strict_types=1);
/**
 * 分群单一真源验收（/segments 不再是空壳）
 *
 *   php tests/segments_single_source_test.php
 *
 * 1. 没有旧版数据时：页面主列表读 CDP 真源，不再出现「旧版规则分群」空壳
 * 2. 有旧版数据时：旧版区块才出现，并标注「历史遗留 · 独立存储」
 * 3. 人数评估写缓存（不每次进页面扫全量画像）
 * 4. 页面不再提供「新建旧版分群」（新建入口指向 CDP）
 */

$pass = 0;
$fail = 0;
function ok(bool $cond, string $label): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  [PASS] {$label}\n"; }
    else       { $fail++; echo "  [FAIL] {$label}\n"; }
}
function render_page(string $dataDir, string $page, string $query = ''): string {
    $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/render_page_helper.php');
    $env = 'OF_TEST_DATA_DIR=' . escapeshellarg($dataDir) . ' OF_TEST_PAGE=' . escapeshellarg($page) . ' OF_TEST_QUERY=' . escapeshellarg($query);
    return (string)shell_exec($env . ' ' . $cmd . ' 2>&1');
}
function mk_data_dir(): string {
    $dir = sys_get_temp_dir() . '/of-seg-' . bin2hex(random_bytes(4));
    foreach (['cdp', 'cache', 'members', 'crm', 'courses'] as $d) @mkdir($dir . '/' . $d, 0755, true);
    return $dir;
}
function rm_dir(string $d): void {
    $rm = static function (string $p) use (&$rm): void {
        if (!is_dir($p)) return;
        foreach (scandir($p) ?: [] as $f) {
            if ($f === '.' || $f === '..') continue;
            $q = $p . '/' . $f;
            is_dir($q) ? $rm($q) : @unlink($q);
        }
        @rmdir($p);
    };
    $rm($d);
}

echo "=== 分群单一真源（/segments）===\n";

$dirs = [];
try {
    // ── 1. 只有 CDP 分群、没有旧版数据 ──
    $d1 = mk_data_dir(); $dirs[] = $d1;
    file_put_contents($d1 . '/cdp/segments.json', json_encode([
        ['id' => 'seg_a', 'name' => '高意向线索', 'description' => '来自 CDP', 'rules' => [['type' => 'tag', 'field' => 'tag', 'operator' => 'eq', 'value' => '高意向']], 'operator' => 'and', 'created_at' => '2026-01-01 00:00:00'],
        ['id' => 'seg_b', 'name' => 'Agent 圈的人', 'source' => 'agent_nl', 'rules' => [['type' => 'summary', 'field' => 'purchase_count', 'operator' => 'gte', 'value' => 1]], 'created_at' => '2026-01-02 00:00:00'],
    ], JSON_UNESCAPED_UNICODE));
    $html = render_page($d1, 'segments');
    ok(str_contains($html, '高意向线索') && str_contains($html, 'Agent 圈的人'), '主列表读 CDP 真源（两个分群都在）');
    ok(str_contains($html, '分群主入口'), '页面标注自己是主入口');
    ok(str_contains($html, '/cdp?tab=segments'), '新建/编辑入口指向 CDP');
    ok(!str_contains($html, '旧版规则分群'), '没有旧版数据时不再出现旧版区块（空壳消失）');
    ok(!str_contains($html, '还没有分群。从下面的预设模板'), '不再出现旧版空状态文案');
    ok(str_contains($html, '🧭 Agent'), 'Agent 定制分群有标记');

    // ── 2. 人数评估写缓存 ──
    $html2 = render_page($d1, 'segments', 'eval=1');
    ok(is_file($d1 . '/cdp/segment-counts.json'), '「重新评估人数」写入缓存文件');
    $cache = json_decode((string)file_get_contents($d1 . '/cdp/segment-counts.json'), true) ?: [];
    ok(isset($cache['seg_a']['count']) && isset($cache['seg_b']['count']), '缓存按分群 id 记录人数');
    ok(str_contains($html2, '评估于'), '页面显示评估时间');

    // ── 3. 有旧版数据时：旧版区块出现并标注历史遗留 ──
    $d2 = mk_data_dir(); $dirs[] = $d2;
    file_put_contents($d2 . '/cdp/segments.json', json_encode([
        ['id' => 'seg_c', 'name' => 'CDP 分群', 'rules' => [], 'created_at' => '2026-01-01 00:00:00'],
    ], JSON_UNESCAPED_UNICODE));
    file_put_contents($d2 . '/segments.json', json_encode([
        ['id' => 'old_1', 'name' => '旧版分群', 'description' => '历史', 'color' => '#6366f1', 'rules' => [['field' => 'total_spent', 'operator' => 'gt', 'value' => 100]], 'operator' => 'and', 'member_count' => 12, 'auto_update' => true, 'last_evaluated' => '2026-01-01 10:00:00'],
    ], JSON_UNESCAPED_UNICODE));
    $html3 = render_page($d2, 'segments');
    ok(str_contains($html3, '旧版规则分群') && str_contains($html3, '历史遗留'), '有旧版数据时旧版区块出现并标注历史遗留');
    ok(str_contains($html3, '旧版分群'), '旧版分群仍可见（不删数据、不删入口）');
    ok(str_contains($html3, 'CDP 分群'), 'CDP 主列表仍在');

    // ── 4. 页面不再新建旧版分群 ──
    $src = (string)file_get_contents(dirname(__DIR__) . '/admin/segments.php');
    ok(!str_contains($src, 'openAdd(') && !str_contains($src, 'addModal'), '页面不再提供「新建旧版分群」弹窗');
    ok(str_contains($src, "CdpSystem::allSegments()"), '主列表数据来自 CdpSystem');
    ok(str_contains($src, 'countSegment'), '人数评估走 CdpSystem::countSegment');
} finally {
    foreach ($dirs as $d) rm_dir($d);
}

echo "\n结果：{$pass} 通过，{$fail} 失败\n";
exit($fail > 0 ? 1 : 0);
