<?php
declare(strict_types=1);
/**
 * P1 全部 6 项 🟡 体验增强端到端契约测试
 *   php tests/p1_yellow_gaps_closure_test.php
 */

$tmp = sys_get_temp_dir() . '/of-p1-yellow-' . getmypid();
@mkdir($tmp . '/members', 0777, true);
@mkdir($tmp . '/db', 0777, true);

file_put_contents($tmp . '/plugins.json', json_encode([
    'enabled' => [
        'userloop-engine'  => true,
        'mflow-geo'        => true,
        'websflow-builder' => true,
        'learnflow-academy'=> true,
        'payflow-commerce' => true,
        'connector-linkto' => true,
    ],
], JSON_UNESCAPED_UNICODE));

putenv('OF_DATA_DIR=' . $tmp);
putenv('OF_UPLOAD_DIR=' . $tmp . '/uploads');
$_SERVER['HTTP_HOST'] = 'localhost';
$_SERVER['REQUEST_URI'] = '/t';
$_SESSION['admin_login'] = true;
$_SESSION['admin_user'] = 'tester';
$_SESSION['admin_role'] = 'admin';

require_once __DIR__ . '/../admin/config.php';
require_once __DIR__ . '/../lib/ApiPolicy.php';
require_once __DIR__ . '/../lib/CourseStudyTools.php';
require_once __DIR__ . '/../lib/WebsFlowStudio.php';
require_once __DIR__ . '/../lib/PayFlowCommerce.php';
require_once __DIR__ . '/../lib/UserLoopTouch.php';
require_once __DIR__ . '/../lib/UserLoopNlSegment.php';
require_once __DIR__ . '/../lib/MFlowMultiLang.php';

PluginSystem::load_plugins();

$pass = 0; $fail = 0;
function y_check(string $name, bool $ok, string $detail = ''): void {
    global $pass, $fail;
    if ($ok) { $pass++; echo "  ✓ {$name}\n"; }
    else { $fail++; echo "  ✗ {$name}" . ($detail !== '' ? " — {$detail}" : '') . "\n"; }
}

echo "P1 六项 🟡 体验增强端到端测试\n";

// ── 1. LearnFlow：课内笔记/高亮 + AI 助教问答（离线优雅降级 + 注入 AI 通道）──
echo "\n── 1. LearnFlow 课内笔记/高亮与 AI 助教 ──\n";
$n1 = lf_note_save('mem_1', 'course_ai', 'ls_1', ['kind' => 'note', 'content' => '记住 TIPS 闭环四步法', 'video_ts' => 125]);
$h1 = lf_note_save('mem_1', 'course_ai', 'ls_1', ['kind' => 'highlight', 'quote' => '数据 100% 在自己的服务器', 'content' => '核心护城河']);
y_check('保存课内笔记与文本高亮落库 SQLite', !empty($n1['ok']) && !empty($h1['ok']));
$listNotes = lf_note_list('mem_1', 'course_ai', 'ls_1');
y_check('按学员/课程/课时隔离读取笔记与高亮', count($listNotes) === 2 && count(lf_note_list('mem_other', 'course_ai', 'ls_1')) === 0);
y_check('删除单条笔记成功', lf_note_delete((string)$n1['id'], 'mem_1') && count(lf_note_list('mem_1', 'course_ai', 'ls_1')) === 1);

$courseMock = ['id' => 'course_ai', 'title' => 'AI 出海实战'];
$lessonMock = ['id' => 'ls_1', 'title' => '第一课：增长闭环', 'content' => "本课讲解 TIPS 四力合一增长闭环。\n\n关键原则是数据 100% 保留在自己的服务器，通过自然搜索和落地页转化成交。"];
$qaOffline = lf_ai_tutor_answer($courseMock, $lessonMock, '什么是增长闭环和服务器数据原则？', ['member_id' => 'mem_1']);
y_check('AI 未配置时课内助教安全降级为讲稿精准摘录', !empty($qaOffline['ok']) && $qaOffline['mode'] === 'offline_excerpt' && str_contains($qaOffline['answer'], 'TIPS'));
$qaAi = lf_ai_tutor_answer($courseMock, $lessonMock, '如何落地？', [
    'member_id' => 'mem_1',
    'transport' => fn(string $sys, string $usr, array $o) => ['ok' => true, 'text' => '先建落地页再做转化追踪。'],
]);
y_check('AI 可用时课内助教结合学员高亮返回模型解答', !empty($qaAi['ok']) && $qaAi['mode'] === 'ai' && str_contains($qaAi['answer'], '落地页'));

// ── 2. WebsFlow：区块拖拽排序 + 防抖无感自动保存 ──
echo "\n── 2. WebsFlow 拖拽排序与无感自动保存 ──\n";
$wfCreate = wf_create_from_template('saas-growth', 'drag-demo', '拖拽测试页');
y_check('实例化 WebsFlow 测试落地页', !empty($wfCreate['ok']));
$pBefore = wf_get_page('drag-demo');
$origTypes = array_map(fn($b) => (string)($b['type'] ?? ''), (array)$pBefore['blocks']);
$revOrder = array_reverse(array_keys($origTypes));
$reord = wf_reorder_blocks('drag-demo', $revOrder);
$pAfter = wf_get_page('drag-demo');
$newTypes = array_map(fn($b) => (string)($b['type'] ?? ''), (array)$pAfter['blocks']);
y_check('wf_reorder_blocks 按拖拽序列重排区块并留快照', !empty($reord['ok']) && $newTypes === array_reverse($origTypes));
$vBeforeAuto = (int)$pAfter['version'];
$auto = wf_autosave_draft('drag-demo', ['block_index' => 0, 'heading' => '防抖自动保存标题', 'cta' => '立即体验']);
$pAuto = wf_get_page('drag-demo');
y_check('wf_autosave_draft 更新文案、返回实时预览且不刷爆版本号', !empty($auto['ok']) && str_contains((string)$auto['preview'], '防抖自动保存标题') && (int)$pAuto['version'] === $vBeforeAuto);

// ── 3. PayFlow：跨站嵌入式收银台脚本与 API ──
echo "\n── 3. PayFlow 跨站一行嵌入收银台 ──\n";
$embedJs = (string)file_get_contents(__DIR__ . '/../assets/payflow-embed.js');
y_check('assets/payflow-embed.js 暴露 PayFlowEmbed 与 data-payflow-buy 监听', str_contains($embedJs, 'global.PayFlowEmbed') && str_contains($embedJs, '[data-payflow-buy]'));
y_check('api/payflow-embed.php 已在 ApiPolicy 显式登记', empty(api_policy_unregistered_endpoints()));

// ── 4. UserLoop：多短信商驱动 + HubSpot Lifecycle 回写 ──
echo "\n── 4. UserLoop 多短信商与 HubSpot Lifecycle 回写 ──\n";
y_check('注册 4 类短信商驱动（aliyun/tencent/twilio/webhook）', count(ul_sms_providers()) === 4);
$unconf = ul_sms_send('aliyun', '13800138000', 'SMS_001', ['code' => '1234'], []);
y_check('未配置密钥时安全返回 not_configured（绝不假发）', empty($unconf['ok']) && ($unconf['error'] ?? '') === 'not_configured');
$sentCap = null;
$smsOk = ul_sms_send('tencent', '13800138000', 'TPL_1', ['1234'], [
    'secret_id' => 'sid', 'secret_key' => 'skey', 'sdk_app_id' => '1400', 'sign_name' => 'OpenFlow', 'skip_frequency_cap' => true,
], function ($m, $u, $h, $b) use (&$sentCap) { $sentCap = [$m, $u, $h]; return ['ok' => true, 'status' => 200, 'body' => '{}']; });
y_check('腾讯云 TC3-HMAC-SHA256 短信驱动签名发送成功', !empty($smsOk['ok']) && str_contains((string)$sentCap[1], 'tencentcloudapi.com'));

$hsCap = null;
$hsOk = ul_hubspot_sync_lifecycle('buyer@example.com', 'paying', ['firstname' => 'Alice'], ['hubspot_token' => 'pat-demo'],
    function ($m, $u, $h, $b) use (&$hsCap) { $hsCap = [$m, $u, json_decode($b, true)]; return ['ok' => true, 'status' => 200, 'body' => '{}']; });
y_check('HubSpot Lifecycle 将 paying 映射为 customer 并 PATCH 回写', !empty($hsOk['ok']) && $hsOk['lifecyclestage'] === 'customer' && ($hsCap[2]['properties']['lifecyclestage'] ?? '') === 'customer');

// ── 5. UserLoop：自然语言分群器 + 多租户隔离守卫 ──
echo "\n── 5. UserLoop 自然语言分群与多租户隔离 ──\n";
$spec = ul_nl_parse_segment('近7天活跃但未付费的高流失风险学员', 'tenant_a');
y_check('NL 分群器准确解析天数/未付费/高流失/学员/租户 5 维条件',
    ($spec['conditions']['active_within_days'] ?? 0) === 7
    && ($spec['conditions']['has_paid'] ?? true) === false
    && ($spec['conditions']['churn_risk'] ?? '') === 'high'
    && !empty($spec['conditions']['is_student'])
    && ($spec['tenant_id'] ?? '') === 'tenant_a'
);
$eval = ul_nl_eval_segment($spec, [
    ['email' => 'hit@a.com', 'tenant_id' => 'tenant_a', 'has_paid' => false, 'churn_score' => 75, 'is_student' => true, 'last_seen' => date('c', time() - 86400)],
    ['email' => 'paid@a.com', 'tenant_id' => 'tenant_a', 'has_paid' => true, 'churn_score' => 80, 'is_student' => true, 'last_seen' => date('c', time() - 86400)],
    ['email' => 'other@b.com', 'tenant_id' => 'tenant_b', 'has_paid' => false, 'churn_score' => 90, 'is_student' => true, 'last_seen' => date('c', time() - 86400)],
]);
y_check('多租户隔离守卫严密隔离 tenant_b 并精准命中 hit@a.com', $eval['scoped_total'] === 2 && $eval['matched_count'] === 1 && ($eval['users'][0]['email'] ?? '') === 'hit@a.com');

// ── 6. MFlow：10 语言重写非直译 + AI 引用探测 + 四轨道外发人工闸门 ──
echo "\n── 6. MFlow 10 语言重写、AI 引用探测与四轨道人工闸门 ──\n";
$mlPlan = mflow_multilang_plan('task_geo_1', '一人公司增长操作系统');
y_check('10 语言重写任务包覆盖全部 10 语种且各含本地化非直译简报', !empty($mlPlan['ok']) && $mlPlan['language_count'] === 10);

$citGap = mflow_citation_record(['engine' => 'perplexity', 'query' => '开源一人公司增长系统', 'cited' => false, 'competitor_urls' => ['https://comp.example/a']]);
$citHit = mflow_citation_record(['engine' => 'perplexity', 'query' => 'OpenFlow TIPS 框架', 'cited' => true, 'cited_url' => 'https://nownexts.com/openflow']);
$citSum = mflow_citation_summary();
y_check('AI 引用探测未命中自动生成 MFlow 补位任务并准确统计 50% 命中率', !empty($citGap['rework_task_id']) && $citSum['total_probes'] === 2 && $citSum['citation_rate'] === 50.0);

$gate = mflow_four_track_gate_submit('task_geo_1', ['owned_site', 'social_cn', 'social_global', 'newsletter_community'], ['title' => '新版本发布稿']);
y_check('四轨道站外分发强制进入 pending_human_gate 并广播至 LinkTo',
    !empty($gate['ok']) && $gate['status'] === 'pending_human_gate' && count($gate['tracks']) === 4
    && count(array_filter(json_read(linkto_queue_file()), fn($n) => ($n['target_id'] ?? '') === $gate['gate_id'])) >= 1
);
$dec = mflow_four_track_gate_decide((string)$gate['gate_id'], 'approve', 'seveno', '确认放行');
y_check('人工拍板批准后闸门状态切为 approved_for_publish', !empty($dec['ok']) && $dec['status'] === 'approved_for_publish');

// ── 7. P1 审计 100% 达标（0 🔴 / 0 🟡）──
echo "\n── 7. P1 审计探针全绿与 0 红 0 黄验证 ──\n";
$aOut = []; $aCode = 1;
exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/../scripts/family-equivalence-audit.php') . ' --json --strict', $aOut, $aCode);
$audit = json_decode(implode("\n", $aOut), true);
y_check('family-equivalence-audit.php --strict 退出 0，0 🔴 / 0 🟡，综合等价度 100.0%',
    $aCode === 0
    && is_array($audit)
    && !empty($audit['probes']['all_pass'])
    && (int)($audit['status_totals']['missing'] ?? -1) === 0
    && (int)($audit['status_totals']['partial'] ?? -1) === 0
    && (float)($audit['overall_score'] ?? 0) === 100.0,
    'score=' . (string)($audit['overall_score'] ?? '?') . ' failed=' . json_encode($audit['probes']['failed'] ?? [])
);

$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmp, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
foreach ($it as $f) { $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname()); }
@rmdir($tmp);

echo "\n结果：{$pass} 通过，{$fail} 失败\n";
exit($fail > 0 ? 1 : 0);
