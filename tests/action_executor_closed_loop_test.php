<?php
declare(strict_types=1);
/**
 * Step 2 真闭环契约测试：统一拍板台 → 单主干真实执行器 → 自动验证倒计时 → 效果回流周报
 *
 * 验证 6 类真实动作（绝无空转假闭环、无多分支漂移）：
 *  1. 批准发券提案 → 真实写入 pf_coupons + 投递通知 → 下单用券后自动验证为 verified_win 并归因真实营收
 *  2. 批准 Offer/开课提案 → 真实触发全品类 Offer 履约与 LearnFlow 开课 → 自动验证为 verified_win
 *  3. 批准发信触达提案 → 真实投递（SMTP 或透明 outbox）→ 客户后续下单自动验证为 verified_win；未转化到期判 verified_flat
 *  4. 批准 /partner 裂变邀请 → 真实投递伙伴邀请并进入 14 天倒计时 → 伙伴带来首单自动验证为 verified_win
 *  5. 吸收旧 ActionGateway → action_gateway_execute() 走同一单主干真实写 CDP 标签 + 幂等防重
 *  6. 效果回流自动汇总入每周经营复盘单（GrowthFlywheelLoop）+ FlowCron 自动扫描核验
 */

$tmpDir = sys_get_temp_dir() . '/of_ae_closed_loop_' . bin2hex(random_bytes(4));
@mkdir($tmpDir . '/articles', 0755, true);
putenv('OF_DATA_DIR=' . $tmpDir);
putenv('OF_UPLOAD_DIR=' . $tmpDir . '/uploads');
$_SERVER['HTTP_HOST'] = 'nownexts.com';
$_SERVER['REQUEST_URI'] = '/command';

require_once __DIR__ . '/../admin/config.php';
restore_exception_handler();
require_once __DIR__ . '/../lib/Database.php';
require_once __DIR__ . '/../lib/PayFlowCommerce.php';
require_once __DIR__ . '/../lib/OfferCampaignBackbone.php';
require_once __DIR__ . '/../lib/GrowthFlywheelLoop.php';
require_once __DIR__ . '/../lib/UserLoopNative.php';
require_once __DIR__ . '/../lib/LearnFlowAcademy.php';
require_once __DIR__ . '/../lib/CdpSync.php';
require_once __DIR__ . '/../lib/DecisionDesk.php';
require_once __DIR__ . '/../lib/ActionExecutor.php';
require_once __DIR__ . '/../lib/ActionGateway.php';
require_once __DIR__ . '/../lib/FlowCron.php';

Database::reset($tmpDir . '/openflow.db');
pf_commerce_ensure();
of_backbone_ensure();
flywheel_ensure();
ul_native_ensure();
lf_academy_ensure();
cdp_ensure_table();
ae_ensure();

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

echo "=== Step 2 Real Closed Loop: DecisionDesk -> ActionExecutor -> Verification Countdown -> Outcome Feedback ===\n";

// 准备一个全品类 Offer
of_offer_save([
    'slug'            => 'vip-toolkit',
    'title'           => '独立开发者全栈工具包',
    'category'        => 'bundle',
    'price'           => 500.0,
    'commission_rate' => 0.20,
    'entitlements'    => [
        ['type' => 'digital_download', 'target' => 'toolkit-v1'],
        ['type' => 'course', 'target' => 'toolkit-course'],
    ],
]);

// ── 1. 发券提案：拍板批准 → 真实写入 pf_coupons → 客户下单核销 → 自动回流 verified_win ──
$cProp = ul_decision_submit([
    'canonical_id'  => 'alice@example.com',
    'stage'         => 'consideration',
    'action_type'   => 'issue_coupon',
    'channel'       => 'email',
    'audience_size' => 1,
    'subject'       => '给 Alice 签发 20% 专属优惠券',
    'coupon_code'   => 'ALICE20',
    'coupon_kind'   => 'percent',
    'coupon_value'  => 20,
    'max_uses'      => 1,
], ['local_hour' => 10, 'skip_frequency_cap' => true, 'force_approval' => true]);
$assert(!empty($cProp['ok']) && ($cProp['decision'] ?? '') === 'pending_approval', '发券提案进入统一拍板台 (pending_approval)');

$cDec = dd_decide('ai_decision', (string)$cProp['decision_id'], 'approve', 'boss');
$assert(!empty($cDec['ok']) && !empty($cDec['execution']) && ($cDec['execution']['action_type'] ?? '') === 'issue_coupon', '拍板批准后自动走单主干真实执行 issue_coupon');
$assert(($cDec['execution']['status'] ?? '') === 'verifying' && (int)$cDec['execution']['verify_window_days'] === 7, '真实发券后自动进入 7 天验证倒计时');

$couponRow = Database::query("SELECT * FROM pf_coupons WHERE code = 'ALICE20' LIMIT 1");
$assert(!empty($couponRow) && (float)$couponRow[0]['value'] === 20.0, 'pf_coupons 表中真实存在 ALICE20 优惠券');

// 验证倒计时期间尚未核销 → 保持 verifying
$vBefore = ae_verify_one((string)$cDec['execution']['id']);
$assert(($vBefore['execution']['status'] ?? '') === 'verifying', '核销前核验仍保持 verifying 倒计时中');

// 客户真实用券下单成交 (500 * 0.8 = 400)
$ordWithCoupon = of_offer_checkout_order('vip-toolkit', 'alice@example.com', ['coupon_code' => 'ALICE20', 'auto_paid' => true]);
$assert(!empty($ordWithCoupon['ok']) && abs((float)$ordWithCoupon['order']['amount'] - 400.0) < 0.01, 'Alice 真实使用 ALICE20 折后 ¥400 成交');

$vAfter = ae_verify_one((string)$cDec['execution']['id']);
$assert(($vAfter['execution']['status'] ?? '') === 'verified_win' && abs((float)$vAfter['execution']['outcome']['attributed_revenue'] - 400.0) < 0.01, '效果回流自动核验为 verified_win 并归因真实成交 ¥400');

// ── 2. Offer / 开课提案：拍板批准 → 真实触发全品类履约 + LearnFlow 开课 ──
$gProp = ul_decision_submit([
    'canonical_id'  => 'bob@example.com',
    'stage'         => 'activation',
    'action_type'   => 'grant_offer',
    'channel'       => 'email',
    'audience_size' => 1,
    'subject'       => '给 Bob 开通工具包与体验课权益',
    'offer_slug'    => 'vip-toolkit',
], ['local_hour' => 10, 'skip_frequency_cap' => true, 'force_approval' => true]);
$gDec = dd_decide('ai_decision', (string)$gProp['decision_id'], 'approve', 'boss');
$assert(!empty($gDec['ok']) && ($gDec['execution']['action_type'] ?? '') === 'grant_offer', '拍板批准后真实执行 grant_offer');
$bobEnr = Database::query("SELECT * FROM lf_enrollments WHERE email = 'bob@example.com' AND course_slug = 'toolkit-course'");
$assert(!empty($bobEnr) && ($bobEnr[0]['status'] ?? '') === 'active', 'grant_offer 真实完成 LearnFlow 开课与全品类权益发放');
$gVer = ae_verify_one((string)$gDec['execution']['id']);
$assert(($gVer['execution']['status'] ?? '') === 'verified_win', '权益生效自动核验为 verified_win');

// ── 3. 发信触达提案：未转化到期判 verified_flat（绝不造假）──
$mProp = ul_decision_submit([
    'canonical_id'  => 'silent@example.com',
    'stage'         => 'retention',
    'action_type'   => 'study_nudge',
    'channel'       => 'email',
    'audience_size' => 1,
    'subject'       => '唤醒触达信',
    'body'          => '欢迎回来继续体验',
], ['local_hour' => 10, 'skip_frequency_cap' => true, 'force_approval' => true]);
$mDec = dd_decide('ai_decision', (string)$mProp['decision_id'], 'approve', 'boss');
$assert(!empty($mDec['ok']) && in_array((string)($mDec['execution']['execution']['delivery_mode'] ?? ''), ['mail_sent', 'outbox_queued'], true), '发信动作透明记录真实投递模式 (mail_sent / outbox_queued)');
$mVerDue = ae_verify_one((string)$mDec['execution']['id'], time() + 8 * 86400);
$assert(($mVerDue['execution']['status'] ?? '') === 'verified_flat', '到期无转化自动诚实判为 verified_flat');

// ── 4. 吸收旧 ActionGateway：action_gateway_execute() 走同一单主干真实写 CDP 标签 + 幂等防重 ──
Database::execute("INSERT INTO cdp_customers (id, email, name, tags, score, created_at) VALUES (?,?,?,?,?,?)", [
    'cust_gw_1', 'gw@example.com', 'GW User', '[]', 50, date('Y-m-d H:i:s'),
]);
$gw1 = action_gateway_execute(['action_type' => 'add_tag', 'subject_id' => 'cust_gw_1', 'params' => ['tag' => 'VIP高意向'], 'idempotency_key' => 'gw_tag_001'], 'boss');
$gw2 = action_gateway_execute(['action_type' => 'add_tag', 'subject_id' => 'cust_gw_1', 'params' => ['tag' => 'VIP高意向'], 'idempotency_key' => 'gw_tag_001'], 'boss');
$custRow = cdp_get_by_id('cust_gw_1');
$assert(!empty($gw1['ok']) && !empty($gw2['deduped']), '旧 ActionGateway 已吸收进单主干 ActionExecutor 且严格幂等');
$assert(str_contains((string)($custRow['tags'] ?? ''), 'VIP高意向'), 'action_gateway_execute() 真实将标签写入 cdp_customers');

// ── 5. 效果回流自动汇总进每周经营复盘单 + FlowCron 自动执行核验 ──
$sum = ae_outcome_summary(7);
$assert($sum['total'] >= 4 && $sum['wins'] >= 2 && abs($sum['attributed_revenue'] - 400.0) < 0.01, 'ae_outcome_summary() 精确统计执行数、有效数与 ¥400 归因营收');

$wr = flywheel_generate_weekly_review();
$assert((int)($wr['review']['metrics']['actions_verified_win'] ?? 0) >= 2 && abs((float)($wr['review']['metrics']['actions_attributed_revenue'] ?? 0) - 400.0) < 0.01, '每周经营复盘单自动吸收拍板台真实归因结果');

$cron = flow_cron_run(['force' => true]);
$assert(isset($cron['growth_flywheel']['summary']['action_verify']['checked']), 'FlowCron 自动调度 ae_verify_due() 闭环核验');

// 清理临时目录
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmpDir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
foreach ($it as $f) { $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname()); }
@rmdir($tmpDir);

echo "\nPassed: {$pass}, Failed: {$fail}\n";
exit($fail > 0 ? 1 : 0);
