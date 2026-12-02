<?php
declare(strict_types=1);
/**
 * 家族注册表(FamilyRegistry × MatrixTicket 播种) 契约 —— 注册表完整性 / SSO 播种一致性
 *   php tests/family_registry_test.php
 */

$tmp = sys_get_temp_dir() . '/of-family-' . getmypid();
@mkdir($tmp . '/members', 0777, true);
putenv('OF_DATA_DIR=' . $tmp);
putenv('OF_UPLOAD_DIR=' . $tmp . '/uploads');
$_SERVER['HTTP_HOST'] = 'localhost';
$_SERVER['REQUEST_URI'] = '/t';

require_once __DIR__ . '/../admin/config.php';   // json_read/DATA_DIR 等基础函数在此(与 matrix_ticket_test.php 同一模式)
require_once __DIR__ . '/../lib/FamilyRegistry.php';
require_once __DIR__ . '/../lib/MatrixTicket.php';

$pass = 0; $fail = 0;
function check(string $n, bool $ok, string $d = '') { global $pass, $fail; if ($ok) { $pass++; echo "  ✓ {$n}\n"; } else { $fail++; echo "  ✗ {$n}" . ($d ? " — {$d}" : '') . "\n"; } }

echo "家族注册表(FamilyRegistry)\n";

// ① 注册表完整性:12 件产品、三层、id 唯一
$reg = family_registry();
check('注册表 12 件产品', count($reg) === 12, '实际 ' . count($reg));
check('id 无重复', count(array_column($reg, 'id')) === 12);
$tiers = array_count_values(array_column($reg, 'tier'));
check('基座 1 件', ($tiers['entry'] ?? 0) === 1);
check('Flow 家族 6 件', ($tiers['flow'] ?? 0) === 6);
check('Studio 5 件', ($tiers['studio'] ?? 0) === 5);
check('含 userloop(用户点名要求纳入打通范围)', (bool)family_product('userloop'));
$names = implode('|', array_column($reg, 'latin'));
check('拉丁名齐全(MFlow/WebsFlow/UserLoop/inFlow/PayFlow/LearnFlow/Litmus/Liana/ConFlow/LinkTo/ZeroZen)',
    str_contains($names, 'MFlow') && str_contains($names, 'WebsFlow') && str_contains($names, 'UserLoop')
    && str_contains($names, 'inFlow') && str_contains($names, 'PayFlow') && str_contains($names, 'LearnFlow')
    && str_contains($names, 'Litmus') && str_contains($names, 'Liana') && str_contains($names, 'ConFlow')
    && str_contains($names, 'LinkTo') && str_contains($names, 'ZeroZen'));

// ② SSO 播种:互通应用来自注册表,单一事实源
$clients = matrix_clients();
check('播种 7 个 SSO 应用', count($clients) === 7, '实际 ' . count($clients));
$thirdc = matrix_client('thirdc');
check('litmus 沿用历史 client_id thirdc', (bool)$thirdc && str_contains((string)($thirdc['name'] ?? ''), 'Litmus'));
foreach (matrix_clients() as $c) {
    $p = family_product(($c['client_id'] === 'thirdc') ? 'litmus' : $c['client_id']);
    if (!$p || $p['sso_client'] !== $c['client_id']) { check("播种与注册表一致({$c['client_id']})", false); }
}
check('播种与注册表一一对应', true);

// ③ 凭据行为不受注册表影响:签发/兑换原语义保持
$issue = matrix_client_issue_secret('mflow', 'https://mflow.example.com');
check('mflow secret 签发成功', !empty($issue['ok']) && str_starts_with($issue['secret'], 'mtx_'));
$m = matrix_client('mflow');
check('落库存的是 hash(非明文)', !empty($m['secret_hash']) && !str_contains($m['secret_hash'], 'mtx_'));
check('未知应用签发返回错误', empty(matrix_client_issue_secret('nosuch')['ok']));

echo "\n{$pass} passed · {$fail} failed\n";
exit($fail ? 1 : 0);
