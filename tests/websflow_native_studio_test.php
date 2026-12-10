<?php
declare(strict_types=1);
/**
 * Batch 2 · WebsFlow 原生落地页工场契约测试
 *   php tests/websflow_native_studio_test.php
 */

$tmp = sys_get_temp_dir() . '/of-wf-studio-' . getmypid();
@mkdir($tmp . '/db', 0777, true);
file_put_contents($tmp . '/plugins.json', json_encode(['enabled' => ['websflow-builder' => true]], JSON_UNESCAPED_UNICODE));

putenv('OF_DATA_DIR=' . $tmp);
putenv('OF_UPLOAD_DIR=' . $tmp . '/uploads');
$_SERVER['HTTP_HOST'] = 'localhost';
$_SERVER['REQUEST_URI'] = '/t';

$pass = 0; $fail = 0;
function check(string $name, bool $ok, string $detail = ''): void {
    global $pass, $fail;
    if ($ok) { $pass++; echo "  ✓ {$name}\n"; }
    else { $fail++; echo "  ✗ {$name}" . ($detail !== '' ? " — {$detail}" : '') . "\n"; }
}

require_once __DIR__ . '/../admin/config.php';
require_once __DIR__ . '/../lib/WebsFlowStudio.php';
require_once __DIR__ . '/../lib/PluginSystem.php';

echo "Batch 2 · WebsFlow 原生落地页工场契约测试\n";

// ── 1. 44 成品区块 + 13 套场景模板 ──
echo "\n── 1. 区块目录与模板库 ──\n";
check('成品区块目录恰好包含 44 个标准区块', count(wf_block_catalog()) === 44, 'count=' . count(wf_block_catalog()));
check('场景模板库恰好包含 13 套模板', count(wf_templates()) === 13, 'count=' . count(wf_templates()));

// ── 2. 从模板一键实例化 + 版本快照与回滚 ──
echo "\n── 2. 实例化、快照与回滚 ──\n";
$c = wf_create_from_template('bootcamp-enroll', 'rbe-camp-2026', 'R.B.E 增长实战营报名页', ['status' => 'draft']);
check('从 bootcamp-enroll 模板实例化成功（v1，默认 10 区块）', !empty($c['ok']) && ($c['page']['version'] ?? 0) === 1 && count($c['page']['blocks'] ?? []) === 10);

$p1 = $c['page'];
$blocksV2 = $p1['blocks'];
$blocksV2[] = [
    'id'       => 'blk_vip_only',
    'type'     => 'coupon_callout',
    'label'    => '老客专属优惠条',
    'props'    => ['title' => '付费老客专属 8 折', 'cta' => '立即核销'],
    'audience' => ['stage' => 'paying', 'device' => 'mobile', 'hour_range' => '9-21'],
];
$u2 = wf_save_page(array_merge($p1, ['blocks' => $blocksV2, 'status' => 'published', 'note' => '加老客移动定向区块']));
check('保存生成 v2 快照且区块数变为 11', !empty($u2['ok']) && ($u2['page']['version'] ?? 0) === 2 && count($u2['page']['blocks'] ?? []) === 11);

$snaps = wf_list_snapshots((string)$p1['id']);
check('快照表保留完整 v1/v2 历史', count($snaps) === 2);

// ── 3. 区块级人群定向 + 单文件 HTML 导出 ──
echo "\n── 3. 区块级人群定向与单文件 HTML 导出 ──\n";
$htmlPayingMobile = wf_render_page_html($u2['page'], ['stage' => 'paying', 'device' => 'mobile', 'local_hour' => 14], true);
$htmlVisitorDesktop = wf_render_page_html($u2['page'], ['stage' => 'visitor', 'device' => 'desktop', 'local_hour' => 14], true);
check('付费老客+移动端可见定向优惠区块', str_contains($htmlPayingMobile, '付费老客专属 8 折'));
check('普通新访客+桌面端自动隐藏老客定向区块', !str_contains($htmlVisitorDesktop, '付费老客专属 8 折'));
check('单文件 HTML 内嵌 Meta / OG / JSON-LD 结构化数据',
    str_contains($htmlPayingMobile, 'property="og:title"') && str_contains($htmlPayingMobile, 'application/ld+json'));

// ── 4. 质检 + 交付包 + A/B z 检验联动 + 快照回滚 ──
echo "\n── 4. 故事线质检、交付包与回滚 ──\n";
$audit = wf_audit_page($u2['page']);
check('完整模板落地页质检 100 分通过', $audit['score'] === 100 && $audit['passed'] === true);

ul_ab_save_experiment(['id' => 'lp_rbe_ab', 'name' => 'RBE Hero A/B', 'min_samples' => 20, 'enabled' => true]);
for ($i = 0; $i < 25; $i++) {
    ul_ab_record_assignment('lp_rbe_ab', 'a' . $i, 'A');
    if ($i < 3) ul_ab_record_conversion('lp_rbe_ab', 'a' . $i);
    ul_ab_record_assignment('lp_rbe_ab', 'b' . $i, 'B');
    if ($i < 13) ul_ab_record_conversion('lp_rbe_ab', 'b' . $i);
}
wf_save_page(array_merge($u2['page'], ['ab_experiment_id' => 'lp_rbe_ab', 'note' => '绑定 A/B']));
$pack = wf_build_delivery_pack('rbe-camp-2026');
check('交付包整合单文件 HTML、质检报告、UTM 链接与 A/B 显著结论',
    !empty($pack['ok']) && $pack['html_bytes'] > 500 && ($pack['ab_test']['stats']['winner'] ?? '') === 'B');

$restored = wf_restore_snapshot('rbe-camp-2026', 1);
check('一键回滚到 v1 快照恢复 10 区块且版本号递增保留审计',
    !empty($restored['ok']) && count($restored['page']['blocks'] ?? []) === 10 && ($restored['page']['version'] ?? 0) === 4);

// ── 5. 公开免登路由（已发布 200 / 草稿 404）+ 6 个 MCP 工具 ──
echo "\n── 5. 公开路由契约与 MCP 工具 ──\n";
wf_create_from_template('ebook-magnet', 'draft-only-lp', '草稿页', ['status' => 'draft']);
$_GET['slug'] = 'draft-only-lp';
ob_start();
PluginSystem::dispatch_api_route('websflow-builder', 'GET', 'public');
$draftOut = json_decode((string)ob_get_clean(), true);
check('未发布草稿公开访问返回错误拦截（不泄露草稿）', empty($draftOut['ok']));

$_GET['slug'] = 'rbe-camp-2026';
ob_start();
PluginSystem::dispatch_api_route('websflow-builder', 'GET', 'public');
$pubHtml = (string)ob_get_clean();
unset($_GET['slug']);
check('已发布落地页免登公开返回完整 HTML 并累计曝光',
    str_contains($pubHtml, '<!doctype html>') && (wf_get_page('rbe-camp-2026')['views'] ?? 0) >= 1);

$tools = PluginSystem::mcp_tools();
foreach (['websflow_list_pages', 'websflow_create_from_template', 'websflow_update_blocks', 'websflow_audit_page', 'websflow_export_html', 'websflow_delivery_pack'] as $tn) {
    check("MCP Hub 已注册 {$tn}", isset($tools[$tn]['cb']));
}

// 清理
$rm = function (string $d) use (&$rm): void {
    if (!is_dir($d)) return;
    foreach (scandir($d) ?: [] as $f) {
        if ($f === '.' || $f === '..') continue;
        $p = $d . '/' . $f;
        is_dir($p) ? $rm($p) : @unlink($p);
    }
    @rmdir($d);
};
$rm($tmp);

echo "\n结果：{$pass} 通过，{$fail} 失败\n";
exit($fail > 0 ? 1 : 0);
