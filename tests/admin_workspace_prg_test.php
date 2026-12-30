<?php
declare(strict_types=1);
/**
 * D3 工作区 PRG + flash 统一契约测试
 *
 *   php tests/admin_workspace_prg_test.php
 *
 * 验证：
 *   1) admin/config.php 提供 admin_workspace_prg() / flash_extra()，成功 303 回原页、错误原地展示；
 *   2) 六大引擎工作区 + SEO 报告处理器写操作统一走 PRG + flash；
 *   3) 宿主页面在 admin_header() 之前完成工作区 POST 处理（MFlow / InFlow）；
 *   4) 富结果动作（模板创建 / 0.01 联调 / 水印签名 / ConFlow 导出）通过 flash extra 跨重定向保留；
 *   5) 落地页聚合页、交易中心商品、模块库等宿主写操作同样使用 flash + 303。
 */

$root = dirname(__DIR__);
$pass = 0;
$fail = 0;
$check = static function (bool $cond, string $msg): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  ✓ {$msg}\n"; }
    else { $fail++; echo "  ✗ {$msg}\n"; }
};

$read = static fn(string $rel): string => (string)file_get_contents($root . '/' . $rel);

$tmp = sys_get_temp_dir() . '/of-prg-test-' . bin2hex(random_bytes(4));
@mkdir($tmp . '/db', 0777, true);
putenv('OF_DATA_DIR=' . $tmp);
putenv('OF_UPLOAD_DIR=' . $tmp . '/uploads');
$_SERVER['HTTP_HOST'] = 'localhost';
$_SERVER['REQUEST_URI'] = '/t';
$_SERVER['REQUEST_METHOD'] = 'GET';
ob_start();
require_once $root . '/admin/config.php';
ob_end_clean();

echo "=== D3 工作区 PRG + flash 契约测试 ===\n\n── 1. 统一 PRG 助手 / flash extra ──\n";
$cfg = $read('admin/config.php');
$check(str_contains($cfg, 'function admin_workspace_prg(')
    && str_contains($cfg, "if (\$type === 'error' || \$message === '') return false;")
    && str_contains($cfg, "PHP_SAPI === 'cli'")
    && str_contains($cfg, "header('Location: ' . \$url, true, 303)"),
    'admin_workspace_prg：错误/空消息不重定向，成功 flash + 303 回当前页');
$check(str_contains($cfg, 'function flash_extra(')
    && str_contains($cfg, 'function flash(string $type, string $text, array $extra = []): void')
    && str_contains($cfg, "array_merge(['type' => \$type, 'text' => \$text], \$extra)"),
    'flash() 支持附带 extra payload，flash_extra() 只读读取');

$_SESSION = [];
$check(admin_workspace_prg('error', 'bad') === false && !isset($_SESSION['_flash']),
    '错误类型不做 PRG（交由页面原地 msg("error") 展示）');
$check(admin_workspace_prg('success', '') === false && !isset($_SESSION['_flash']),
    '空提示不做 PRG');
flash('success', '已保存', ['created_slug' => 'demo-lp', 'penny_result' => ['ok' => true]]);
$check(flash_extra('created_slug') === 'demo-lp'
    && (flash_extra('penny_result')['ok'] ?? false) === true
    && flash_extra('missing', 'fallback') === 'fallback',
    'flash extra 可携带富结果 payload 并支持默认值');
$_SESSION = [];

echo "\n── 2. 工作区写操作处理器统一走 PRG ──\n";
$handlers = [
    'lib/WebsFlowWorkspace.php' => 'WebsFlow',
    'lib/UserLoopWorkspace.php' => 'UserLoop',
    'lib/LearnFlowWorkspace.php' => 'LearnFlow',
    'lib/PayFlowWorkspace.php' => 'PayFlow',
    'lib/InFlowWorkspace.php' => 'InFlow',
    'lib/MFlowWorkspace.php' => 'MFlow',
    'lib/MFlowSeoSignals.php' => 'MFlow SEO',
];
foreach ($handlers as $rel => $label) {
    $src = $read($rel);
    $check(str_contains($src, 'admin_workspace_prg('), "{$label} 写操作调用 admin_workspace_prg()");
}

$wf = $read('lib/WebsFlowWorkspace.php');
$check(str_contains($wf, "flash_extra('created_slug'")
    && str_contains($wf, "['created_slug' => \$createdSlug]"),
    'WebsFlow 模板创建通过 flash extra 保留 created_slug 与进入编辑按钮');
$lf = $read('lib/LearnFlowWorkspace.php');
$check(str_contains($lf, "flash_extra('signed_demo'")
    && str_contains($lf, "['signed_demo' => \$signedDemo]"),
    'LearnFlow 水印签名通过 flash extra 保留 signed_demo');
$pf = $read('lib/PayFlowWorkspace.php');
$check(str_contains($pf, "flash_extra('penny_result'")
    && str_contains($pf, "flash_extra('live_intent'")
    && str_contains($pf, "\$extra['penny_result'] = \$pennyResult")
    && str_contains($pf, "\$extra['live_intent'] = \$liveIntent"),
    'PayFlow ¥0.01 联调 / 实付下单结果通过 flash extra 跨重定向保留');
$ifw = $read('lib/InFlowWorkspace.php');
$check(str_contains($ifw, "} elseif (\$act === 'promote'")
    && str_contains($ifw, "} elseif (\$act === 'verify'")
    && str_contains($ifw, "\$out = ['msg' => '已加入今日主线并启动 14 天效果验证窗口。'"),
    'InFlow 三个写分支互不覆盖（save_cfg / promote / verify 各自产出提示并 PRG）');
$mf = $read('lib/MFlowWorkspace.php');
$check(str_contains($mf, 'function mflow_handle_post(): array')
    && str_contains($mf, "\$opts['post_result']")
    && str_contains($mf, 'admin_workspace_prg('),
    'MFlow 抽出 mflow_handle_post() 并支持 post_result 注入');
$seo = $read('lib/MFlowSeoSignals.php');
$check(str_contains($seo, "q['report_id'] = \$targetReportId")
    && str_contains($seo, 'admin_workspace_prg('),
    'MFlow SEO 报告动作 PRG 后保留 report_id 选中态');

echo "\n── 3. 宿主页在 admin_header() 前处理工作区 POST ──\n";
$hub = $read('admin/content-hub.php');
$check(($p1 = strpos($hub, 'mflow_handle_post()')) !== false
    && ($p2 = strpos($hub, "admin_header('风媒")) !== false && $p1 < $p2
    && str_contains($hub, "'post_result' => \$mfPostRes"),
    'content-hub 在输出页头前执行 MFlow POST 并注入 post_result');
$check(($p1 = strpos($hub, 'inflow_handle_post()')) !== false
    && ($p2 = strpos($hub, "admin_header('风媒")) !== false && $p1 < $p2
    && str_contains($hub, "'post_result' => \$seoIfPostRes"),
    'content-hub SEO 情报/验证在输出页头前执行 InFlow POST 并注入 post_result');
$check(str_contains($hub, "flash_extra('conflow_export_result'")
    && str_contains($hub, "['conflow_export_result' => \$res]"),
    'content-hub ConFlow 导出结果通过 flash extra 保留');
$ins = $read('admin/insights.php');
$check(($p1 = strpos($ins, 'inflow_handle_post()')) !== false
    && ($p2 = strpos($ins, 'admin_header(')) !== false && $p1 < $p2
    && str_contains($ins, "'post_result' => \$ifPostRes"),
    'insights 在输出页头前执行 InFlow POST 并注入 post_result');
$cdp = $read('admin/cdp.php');
$check(($p1 = strpos($cdp, 'inflow_handle_post()')) !== false
    && ($p2 = strpos($cdp, 'admin_header(')) !== false && $p1 < $p2
    && str_contains($cdp, "'post_result' => \$ifPostRes"),
    'cdp?tab=inflow 在输出页头前执行 InFlow POST 并注入 post_result');

echo "\n── 4. 宿主页既有表单统一 flash + PRG ──\n";
$lp = $read('admin/landing-pages.php');
$check(str_contains($lp, "admin_workspace_prg('success', '聚合页已保存')")
    && str_contains($lp, "flash('success', '聚合页已删除')")
    && str_contains($lp, "header('Location: /landing-pages', true, 303)"),
    'landing-pages 聚合页保存/删除改用 flash + 303');
$comm = $read('admin/commerce.php');
$check(str_contains($comm, "admin_workspace_prg('success', \$message, [], '/commerce?tab=products')")
    && str_contains($comm, "flash('success', '库存已更新')")
    && str_contains($comm, "flash('success', '限时折扣已更新')")
    && str_contains($comm, "flash('success', '限时折扣已清除')")
    && str_contains($comm, "header('Location: /commerce?tab=products', true, 303)"),
    'commerce 商品发布/编辑/库存/促销/删除改用 flash + PRG');
$pm = $read('admin/page-modules.php');
$check(str_contains($pm, "admin_workspace_prg('success', \$message)"),
    'page-modules 保存/删除/切换改用 flash + PRG');

// cleanup
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmp, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
foreach ($it as $f) { $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname()); }
@rmdir($tmp);

echo "\n结果：{$pass} 通过，{$fail} 失败\n";
exit($fail === 0 ? 0 : 1);
