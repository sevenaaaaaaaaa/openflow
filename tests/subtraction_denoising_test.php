<?php
declare(strict_types=1);
/**
 * Step 3 减法降噪契约测试（逻辑断层 ① & ⑤）
 *
 * 验证：
 *  1. 7 个总控入口收敛：/command 成为登录默认首页，内置今日主线 Top 3，且 6 个专项总控页均带统一收口提示条。
 *  2. 5 路选题统一进 MFlow 选题池：inFlow / 热点雷达 / 产品发现 / ZeroZen / SEO&AI缺口
 *     全部通过 mflow_intake_topic_signal() 幂等写入 mf_tasks，且统计口径准确。
 *  3. 页面与任务多头入口治理：page-builder.php 明确导流至魔块 WebsFlow (/landing-pages)；
 *     tasks.php 明确双轨边界并支持幂等迁入 Teams+ ProjectSystem。
 */

$tmpDir = sys_get_temp_dir() . '/of_sub_denoise_' . bin2hex(random_bytes(4));
@mkdir($tmpDir . '/articles', 0755, true);
@mkdir($tmpDir . '/projects', 0755, true);
putenv('OF_DATA_DIR=' . $tmpDir);
putenv('OF_UPLOAD_DIR=' . $tmpDir . '/uploads');
$_SERVER['HTTP_HOST'] = 'localhost';
$_SERVER['REQUEST_URI'] = '/command';

require_once __DIR__ . '/../admin/config.php';
require_once __DIR__ . '/../includes/admin-nav.php';
require_once __DIR__ . '/../lib/Database.php';
require_once __DIR__ . '/../lib/MFlowFactory.php';
require_once __DIR__ . '/../lib/TrendRadar.php';
require_once __DIR__ . '/../lib/ProductScout.php';
require_once __DIR__ . '/../lib/ProjectSystem.php';

$pass = 0;
$fail = 0;
$assert = static function (bool $cond, string $msg) use (&$pass, &$fail): void {
    if ($cond) {
        $pass++;
        echo "  [PASS] {$msg}\n";
    } else {
        $fail++;
        echo "  [FAIL] {$msg}\n";
    }
};

echo "=== Step 3 Subtraction & Denoising Contract Test ===\n";

// 1. 7 个总控入口收敛至 Studio 超级驾驶舱 (/studio)
$loginSrc = (string)file_get_contents(__DIR__ . '/../admin/login.php');
$assert(str_contains($loginSrc, "empty(\$ob['completed']) ? '/onboarding' : '/studio'"), 'admin/login.php 默认登录后首页已定死为 Studio 超级驾驶舱 (/studio)');

$cmdSrc = (string)file_get_contents(__DIR__ . '/../admin/command.php');
$assert(str_contains($cmdSrc, 'Mainline.php') && str_contains($cmdSrc, '今日主线 Top 3'), 'admin/command.php 已内嵌今日主线 Top 3 优先行动条');

$cockpits = [
    'admin/index.php'            => '/studio',
    'admin/workspace.php'        => '/studio',
    'admin/dashboard.php'        => '/studio',
    'admin/brain.php'            => '/studio',
    'admin/driver.php'           => '/studio',
    'admin/action-approvals.php' => '/command?tab=decisions',
];
foreach ($cockpits as $file => $expectedTarget) {
    $src = (string)file_get_contents(__DIR__ . '/../' . $file);
    $assert(
        str_contains($src, 'admin_canonical_notice(') && str_contains($src, $expectedTarget),
        "{$file} 已挂载统一收口提示条 → {$expectedTarget}"
    );
}

$navSrc = (string)file_get_contents(__DIR__ . '/../includes/admin-nav.php');
$assert(str_contains($navSrc, 'function admin_canonical_notice('), 'includes/admin-nav.php 提供统一 admin_canonical_notice() 辅助函数');
$assert(str_contains($navSrc, "'id' => 'studio', 'label' => 'Studio 驾驶舱'") && admin_nav_pinned() === [], 'Studio 驾驶舱首置且左侧不再重复堆叠置顶项');

// 2. 5 路选题统一进 MFlow 选题池（隔离 SQLite）
$dbPath = $tmpDir . '/openflow.db';
Database::reset($dbPath);
mflow_factory_ensure();

$r1 = mflow_intake_topic_signal('inflow', ['title' => 'AI Agent 落地路径深度分析', 'source_id' => 'inf_001']);
$r1Dup = mflow_intake_topic_signal('inflow', ['title' => 'AI Agent 落地路径深度分析', 'source_id' => 'inf_001']);
$assert(!empty($r1['ok']) && empty($r1['deduped']) && !empty($r1Dup['deduped']), '① inFlow 情报信号可幂等写入 MFlow 选题池');

$r2 = trend_promote('Claude Code 与 Codex 协同开发范式', '一人公司视角', 'HN 热榜第一');
$assert(!empty($r2['ok']) && !empty($r2['mflow_task_id']), '② TrendRadar trend_promote() 同步写入 MFlow 选题池与 GEO');

$r3 = ProductScout::enqueueToMFlow([
    'key'         => 'gh:acme/agent-kit',
    'name'        => 'acme/agent-kit',
    'url'         => 'https://github.com/acme/agent-kit',
    'description' => 'Open source agent toolkit',
    'stars'       => 820,
]);
$assert(!empty($r3['ok']) && ($r3['source'] ?? '') === 'product_scout' && ($r3['task']['priority'] ?? '') === 'high', '③ ProductScout::enqueueToMFlow() 同步写入 MFlow 选题池');

$r4 = mflow_intake_topic_signal('zerozen', ['title' => 'SaaS 定价页心理学剪藏', 'source_id' => 'zz_009']);
$assert(!empty($r4['ok']) && ($r4['source'] ?? '') === 'zerozen_clip', '④ ZeroZen 剪藏规范化并写入 MFlow 选题池');

$r5 = mflow_intake_topic_signal('seo_report', ['title' => '[SEO缺口] OpenFlow 对比评测补位', 'source_id' => 'seo_gap_2026w52']);
$assert(!empty($r5['ok']) && ($r5['source'] ?? '') === 'seo_report', '⑤ SEO/AI引用缺口写入 MFlow 选题池');

$stats = mflow_topic_source_stats();
$assert((int)$stats['total'] === 5, 'MFlow 统一选题池总计精确为 5 条（含 5 路各 1 条）');
foreach (['inflow', 'trend_radar', 'product_scout', 'zerozen_clip', 'seo_gap'] as $streamKey) {
    $assert((int)($stats['streams'][$streamKey]['count'] ?? 0) === 1, "5 路选题统计 {$streamKey} = 1");
}

$wsSrc = (string)file_get_contents(__DIR__ . '/../lib/MFlowWorkspace.php');
$assert(str_contains($wsSrc, '5 路选题信号统一汇入池'), 'MFlowWorkspace 看板顶部已展示 5 路选题信号汇入统计条');

// 3. 页面与任务多头入口治理
$pbSrc = (string)file_get_contents(__DIR__ . '/../admin/page-builder.php');
$assert(str_contains($pbSrc, 'admin_canonical_notice(') && str_contains($pbSrc, '/landing-pages'), 'admin/page-builder.php 已清晰导流新建落地页至魔块 WebsFlow (/landing-pages)');

$tasksSrc = (string)file_get_contents(__DIR__ . '/../admin/tasks.php');
$assert(str_contains($tasksSrc, 'admin_canonical_notice(') && str_contains($tasksSrc, '/today?view=team') && str_contains($tasksSrc, '/content-hub?tab=mflow'), 'admin/tasks.php 已清晰界定内容产线 vs Teams+ 业务协作双轨边界');
$assert(!str_contains($tasksSrc, "'tasks.php'"), 'admin/tasks.php 已清除相对路径 tasks.php 链接');

// 幂等迁移历史 tasks.json → ProjectSystem
$legacyTasksFile = $tmpDir . '/tasks.json';
json_write($legacyTasksFile, [
    ['id' => 't1', 'title' => '联系首批训练营讲师', 'status' => 'pending', 'priority' => 'high', 'assignee' => 'admin', 'due_date' => '2026-12-30', 'description' => '确认课纲'],
    ['id' => 't2', 'title' => '整理 Q4 客户回访表', 'status' => 'in_progress', 'priority' => 'medium', 'assignee' => 'admin', 'due_date' => '2026-12-31', 'description' => ''],
    ['id' => 't3', 'title' => '已完成旧任务', 'status' => 'done', 'priority' => 'low', 'assignee' => 'admin', 'due_date' => '2026-12-01', 'description' => ''],
]);
$m1 = ps_migrate_legacy_tasks($legacyTasksFile);
$assert(!empty($m1['ok']) && (int)$m1['migrated'] === 2 && (int)$m1['skipped'] === 1, 'ps_migrate_legacy_tasks() 首次迁移 2 条未完成待办、跳过 1 条已完成');
$m2 = ps_migrate_legacy_tasks($legacyTasksFile);
$assert(!empty($m2['ok']) && (int)$m2['migrated'] === 0 && (int)$m2['skipped'] === 3, 'ps_migrate_legacy_tasks() 重复调用 100% 幂等（0 重复创建）');
$psTasks = ps_tasks('legacy_tasks_inbox');
$assert(count($psTasks) === 2, 'Teams+ 收口项目 legacy_tasks_inbox 内精确存在 2 条任务');

// 清理临时目录
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmpDir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
foreach ($it as $f) { $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname()); }
@rmdir($tmpDir);

echo "\nPassed: {$pass}, Failed: {$fail}\n";
exit($fail > 0 ? 1 : 0);
