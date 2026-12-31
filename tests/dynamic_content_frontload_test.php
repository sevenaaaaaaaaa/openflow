<?php
declare(strict_types=1);
/**
 * 第三期 · 动态内容与个性化 CTA 前台加载点契约测试
 *
 *   php tests/dynamic_content_frontload_test.php
 *
 * 验：无启用规则且未开 CTA 时零输出；有规则时内联匹配结果并加载脚本；
 *     规则按页面与画像条件过滤；add_class / change_bg 现在带取值；
 *     曝光回报接口存在。
 */

$tmp = sys_get_temp_dir() . '/of-dynfront-' . getmypid() . '-' . bin2hex(random_bytes(3));
@mkdir($tmp, 0777, true);
putenv('OF_DATA_DIR=' . $tmp);
putenv('OF_UPLOAD_DIR=' . $tmp . '/uploads');
$_SERVER['HTTP_HOST'] = 'localhost';
$_SERVER['SCRIPT_NAME'] = '/index.php';
$_SERVER['QUERY_STRING'] = '';

$pass = 0; $fail = 0;
function check(string $n, bool $ok, string $d = ''): void {
    global $pass, $fail;
    if ($ok) { $pass++; echo "  ✓ {$n}\n"; }
    else { $fail++; echo "  ✗ {$n}" . ($d !== '' ? " — {$d}" : '') . "\n"; }
}

require_once __DIR__ . '/../admin/config.php';
require_once __DIR__ . '/../lib/DynamicContent.php';
require_once __DIR__ . '/../includes/dynamic-content.php';

echo "第三期 · 动态内容前台加载点契约测试\n";

// ── 1. 零开销：没有启用规则、未开 CTA ──
echo "\n── 1. 零开销 ──\n";
ob_start(); of_dynamic_content(); $out0 = (string)ob_get_clean();
check('无规则未开 CTA 时不输出任何东西', trim($out0) === '', $out0);

DynamicContent::create([
    'name' => '停用规则', 'target_type' => 'global', 'enabled' => 0,
    'action_type' => ['show_card'], 'action_selector' => ['.x'],
]);
ob_start(); of_dynamic_content(); $out1 = (string)ob_get_clean();
check('只有停用规则时仍不输出', trim($out1) === '', $out1);

// ── 2. 有启用规则：内联 + 加载脚本 ──
echo "\n── 2. 内联与脚本 ──\n";
DynamicContent::create([
    'name' => '访客横幅', 'target_type' => 'global', 'enabled' => 1,
    'action_type' => ['show_card'], 'action_selector' => ['.dc-guest-cta'],
]);
ob_start(); of_dynamic_content(); $out2 = (string)ob_get_clean();
check('输出规则 JSON 容器', str_contains($out2, 'id="of-dynamic-rules"'));
check('输出加载脚本', str_contains($out2, '/assets/dynamic-content.js'));
check('未开 CTA 时不渲染 CTA 容器', !str_contains($out2, 'data-of-cta'));
$json = [];
if (preg_match('/id="of-dynamic-rules"[^>]*>(.*?)<\/script>/s', $out2, $m)) $json = json_decode($m[1], true);
check('内联的是已匹配规则', is_array($json) && count($json) === 1 && ($json[0]['name'] ?? '') === '访客横幅', json_encode($json));

// ── 3. 页面与条件过滤 ──
echo "\n── 3. 页面与条件过滤 ──\n";
DynamicContent::create([
    'name' => '仅商品页', 'target_type' => 'page', 'target_page' => 'product', 'enabled' => 1,
    'action_type' => ['hide_card'], 'action_selector' => ['.only-product'],
]);
DynamicContent::create([
    'name' => '仅会员', 'target_type' => 'global', 'enabled' => 1,
    'cond_param' => ['is_member'], 'cond_operator' => ['equals'], 'cond_value' => ['1'],
    'action_type' => ['show_card'], 'action_selector' => ['.dc-member'],
]);
ob_start(); of_dynamic_content(); $out3 = (string)ob_get_clean();
$json3 = [];
if (preg_match('/id="of-dynamic-rules"[^>]*>(.*?)<\/script>/s', $out3, $m)) $json3 = json_decode($m[1], true);
$names = array_map(static fn(array $r): string => (string)($r['name'] ?? ''), is_array($json3) ? $json3 : []);
check('当前页不是 product → 页面规则被过滤', !in_array('仅商品页', $names, true), json_encode($names));
check('访客非会员 → 会员规则被过滤', !in_array('仅会员', $names, true), json_encode($names));
check('全局规则仍然命中', in_array('访客横幅', $names, true), json_encode($names));

// ── 4. add_class / change_bg 带取值 ──
echo "\n── 4. 动作取值 ──\n";
$rule = DynamicContent::create([
    'name' => '样式规则', 'target_type' => 'global', 'enabled' => 1,
    'action_type' => ['add_class', 'change_bg'], 'action_selector' => ['.a', '.b'],
    'action_replace' => ['is-vip', '#f5f3e9'],
]);
$acts = (array)($rule['actions'] ?? []);
check('add_class 带类名', ($acts[0]['type'] ?? '') === 'add_class' && ($acts[0]['value'] ?? '') === 'is-vip', json_encode($acts));
check('change_bg 带颜色', ($acts[1]['type'] ?? '') === 'change_bg' && ($acts[1]['value'] ?? '') === '#f5f3e9', json_encode($acts));

// ── 5. 内联 CTA 容器 ──
echo "\n── 5. 个性化 CTA ──\n";
json_write($tmp . '/conversion.json', ['inline_cta' => ['enabled' => true]]);
ob_start(); of_dynamic_content(); $out5 = (string)ob_get_clean();
check('开启内联 CTA 后渲染容器', str_contains($out5, 'data-of-cta'));

// ── 6. 曝光回报接口 ──
echo "\n── 6. 曝光接口 ──\n";
$api = (string)file_get_contents(__DIR__ . '/../api/dynamic-content.php');
check('API 提供批量曝光回报', str_contains($api, "case 'impression'") && str_contains($api, 'trackImpression'));

echo "\n结果：" . $pass . " 通过，" . $fail . " 失败\n";
exit($fail > 0 ? 1 : 0);
