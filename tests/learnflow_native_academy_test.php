<?php
declare(strict_types=1);
/**
 * Batch 2 · LearnFlow 原生学院与训练营契约测试
 *   php tests/learnflow_native_academy_test.php
 */

$tmp = sys_get_temp_dir() . '/of-lf-academy-' . getmypid();
@mkdir($tmp . '/db', 0777, true);
@mkdir($tmp . '/courses', 0777, true);
@mkdir($tmp . '/plugins/learnflow-academy', 0777, true);

// 预置旧版影子 enrollments.json 验证自动收编进 SQLite
file_put_contents($tmp . '/plugins/learnflow-academy/enrollments.json', json_encode([
    'old@example.com::rbe-camp' => [
        'key'         => 'old@example.com::rbe-camp',
        'email'       => 'old@example.com',
        'course_slug' => 'rbe-camp',
        'status'      => 'active',
        'progress'    => 35,
        'enrolled_at' => '2026-10-01T00:00:00Z',
        'updated_at'  => '2026-10-02T00:00:00Z',
    ],
], JSON_UNESCAPED_UNICODE));

file_put_contents($tmp . '/plugins.json', json_encode(['enabled' => ['learnflow-academy' => true]], JSON_UNESCAPED_UNICODE));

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
require_once __DIR__ . '/../lib/LearnFlowAcademy.php';
require_once __DIR__ . '/../lib/PluginSystem.php';

echo "Batch 2 · LearnFlow 原生学院与训练营契约测试\n";

// ── 1. 影子学籍收编进 SQLite 真源 ──
echo "\n── 1. SQLite 学籍唯一真源与影子收编 ──\n";
$migList = lf_enrollment_list('old@example.com');
check('启动时自动收编旧 enrollments.json 进 SQLite lf_enrollments',
    count($migList) === 1 && ($migList[0]['progress'] ?? 0) === 35);

// ── 2. 训练营开营 + 打卡 + 讲师/同学双点评 ──
echo "\n── 2. 训练营节奏与作业双点评 ──\n";
$camp = lf_camp_save([
    'title'       => 'R.B.E 增长实战营 第 3 期',
    'course_slug' => 'rbe-camp',
    'start_date'  => '2026-12-10',
    'end_date'    => '2026-12-24',
    'daily_tasks' => ['Day 1: 诊断增长漏斗', 'Day 2: 搭建落地页与埋点', 'Day 3: 跑通首个 Loop'],
]);
$campId = (string)($camp['camp']['id'] ?? '');
check('创建训练营并保存 3 天每日任务', !empty($camp['ok']) && count($camp['camp']['daily_tasks'] ?? []) === 3);

$ck = lf_checkin_submit($campId, 'stu1@example.com', 1, '已完成 CDP 事件与 8 阶段诊断报告');
check('学员提交 Day 1 作业打卡成功', !empty($ck['ok']) && (int)($ck['checkin']['day_no'] ?? 0) === 1);

$revInst = lf_checkin_review($campId, 'stu1@example.com', 1, 'instructor', '拆解很到位，建议补充归因口径', 95);
$revPeer = lf_checkin_review($campId, 'stu1@example.com', 1, 'peer', '同学视角：漏斗图非常清晰，学到了！');
check('作业双点评（讲师评分 95 + 同学互评）完整落库',
    !empty($revInst['ok']) && !empty($revPeer['ok'])
    && (int)($revPeer['checkin']['score'] ?? 0) === 95
    && str_contains((string)($revPeer['checkin']['instructor_review'] ?? ''), '拆解很到位')
    && str_contains((string)($revPeer['checkin']['peer_review'] ?? ''), '同学视角'));

// ── 3. 结业测验自动判分 → 自动颁发可校验防伪证书 ──
echo "\n── 3. 测验与防伪证书闭环 ──\n";
$qz = lf_quiz_save([
    'course_slug' => 'rbe-camp',
    'title'       => 'R.B.E 结业测验',
    'is_final'    => true,
    'pass_score'  => 60,
    'questions'   => [
        ['q' => 'TIPS 的 I 代表什么？', 'options' => ['Insight', 'Index'], 'answer' => '0'],
        ['q' => '双比例 z 检验用于什么？', 'options' => ['A/B 显著性', '密码哈希'], 'answer' => '0'],
    ],
]);
$quizId = (string)($qz['quiz_id'] ?? '');
check('创建结业测验成功', !empty($qz['ok']) && $quizId !== '');

$failTry = lf_quiz_submit($quizId, 'stu1@example.com', ['1', '1'], '学员一');
check('答错未达及格线不颁发证书', !empty($failTry['ok']) && $failTry['passed'] === false && $failTry['certificate_no'] === '');

$passTry = lf_quiz_submit($quizId, 'stu1@example.com', ['0', '0'], '学员一');
$certNo = (string)($passTry['certificate_no'] ?? '');
check('结业测验满分通过并自动颁发防伪证书', !empty($passTry['ok']) && $passTry['score'] === 100 && $passTry['passed'] === true && $certNo !== '');
check('防伪证书通过 CertificateSystem::cert_verify 真伪校验', cert_verify($certNo) === true);

// ── 4. 防盗水印与 HMAC-SHA256 签名限时 URL ──
echo "\n── 4. 防盗水印与签名限时 URL ──\n";
$signed = lf_sign_media_url('/uploads/courses/rbe-day1.m3u8', 'stu1@example.com', 1800, 'lf_media_secret');
check('生成带学员邮箱水印的签名 URL', str_contains($signed['url'], 'wm=stu1%40example.com') && str_contains($signed['url'], 'sig='));
check('有效期内正确签名核验通过',
    lf_verify_media_signature('/uploads/courses/rbe-day1.m3u8', $signed['watermark'], $signed['expires_at'], $signed['signature'], time(), 'lf_media_secret') === true);
check('篡改水印邮箱或过期时间戳核验失败',
    lf_verify_media_signature('/uploads/courses/rbe-day1.m3u8', 'hacker@evil.com', $signed['expires_at'], $signed['signature'], time(), 'lf_media_secret') === false
    && lf_verify_media_signature('/uploads/courses/rbe-day1.m3u8', $signed['watermark'], $signed['expires_at'], $signed['signature'], $signed['expires_at'] + 10, 'lf_media_secret') === false);

// ── 5. 每日自我体检 → 风险停滞学员 → 护栏提案 + CSV 导出 + 6 个 MCP 工具 ──
echo "\n── 5. 每日自我体检、CSV 导出与 MCP 工具 ──\n";
// old@example.com 的 updated_at 是今天导入的，手工调早 7 天模拟停滞学员
Database::execute("UPDATE lf_enrollments SET updated_at = ? WHERE email = ?", [date('c', time() - 7 * 86400), 'old@example.com']);
$hc = lf_daily_health_check(3);
check('每日体检准确检出停滞 ≥3 天的风险学员并给出护栏提案',
    count($hc['risk_students']) === 1
    && ($hc['risk_students'][0]['email'] ?? '') === 'old@example.com'
    && ($hc['proposals'][0]['decision'] ?? '') === 'auto_approved');

$csv = lf_export_enrollments_csv();
check('CSV 导出含 UTF-8 BOM、表头与证书编号', str_starts_with($csv, "\xEF\xBB\xBFemail,course_slug") && str_contains($csv, $certNo));

$tools = PluginSystem::mcp_tools();
foreach (['learnflow_enrollment_status', 'learnflow_camp_overview', 'learnflow_risk_students', 'learnflow_grade_homework', 'learnflow_submit_quiz', 'learnflow_sign_media'] as $tn) {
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
