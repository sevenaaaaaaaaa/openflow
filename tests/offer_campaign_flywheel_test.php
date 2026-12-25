<?php
declare(strict_types=1);
/**
 * Step 1 + Step 4 全链路综合变现与增长飞轮契约测试
 *
 * 验证：
 *  1. 全品类 Offer（综合组合包 / 数字产品 / 会员订阅 / 咨询 / 社群 / 课程）统一建档与多态自动履约 + 退款对称撤权
 *  2. Campaign 统一战役脊梁（绑定 Offer + MFlow + 落地页 + 分群）与单战役实时漏斗/P&L 战报
 *  3. 口碑裂变飞轮：结业学员 + NPS≥9 + 任意品类复购/高客单买家 → 自动进统一拍板台 → 批准生成 /partner 裂变链接 → 新单自动按 Offer 分佣
 *  4. 每周经营复盘单（强制环比 + 自动下周建议）+ 一键落盘到 MFlow / 拍板台 + FlowCron 定时调度
 *  5. GoalOrchestrator 编排自动落盘真实 Campaign 战役 + /command 5 页签完整性
 */

$tmpDir = sys_get_temp_dir() . '/of_offer_flywheel_' . bin2hex(random_bytes(4));
@mkdir($tmpDir . '/articles', 0755, true);
putenv('OF_DATA_DIR=' . $tmpDir);
putenv('OF_UPLOAD_DIR=' . $tmpDir . '/uploads');
$_SERVER['HTTP_HOST'] = 'nownexts.com';
$_SERVER['REQUEST_URI'] = '/command';

require_once __DIR__ . '/../admin/config.php';
restore_exception_handler();
require_once __DIR__ . '/../lib/Database.php';
require_once __DIR__ . '/../lib/MFlowFactory.php';
require_once __DIR__ . '/../lib/OfferCampaignBackbone.php';
require_once __DIR__ . '/../lib/GrowthFlywheelLoop.php';
require_once __DIR__ . '/../lib/PayFlowCommerce.php';
require_once __DIR__ . '/../lib/LearnFlowAcademy.php';
require_once __DIR__ . '/../lib/DecisionDesk.php';
require_once __DIR__ . '/../lib/GoalOrchestrator.php';
require_once __DIR__ . '/../lib/FlowCron.php';

Database::reset($tmpDir . '/openflow.db');
pf_commerce_ensure();
of_backbone_ensure();
flywheel_ensure();
lf_academy_ensure();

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

echo "=== Step 1 + Step 4: Offer + Campaign + Partner Flywheel + Weekly Review ===\n";

// 1. 创建全品类综合权益组合包 Offer（同时含会员 + 数字模板包 + 1v1 咨询 + 课程）
$bundleRes = of_offer_save([
    'slug'            => 'growth-os-pro-bundle',
    'title'           => '增长 OS 全栈权益包（会员+模板+咨询+训练营）',
    'category'        => 'bundle',
    'price'           => 999.00,
    'billing_mode'    => 'subscription',
    'billing_days'    => 365,
    'commission_rate' => 0.25,
    'freeze_days'     => 14,
    'entitlements'    => [
        ['type' => 'membership', 'target' => 'vip', 'level' => 'vip', 'days' => 365],
        ['type' => 'digital_download', 'target' => 'growth-templates-v3'],
        ['type' => 'consultation', 'target' => '1v1-strategy', 'sessions' => 2],
        ['type' => 'course', 'target' => 'ai-growth-camp'],
    ],
]);
$assert(!empty($bundleRes['ok']) && count($bundleRes['offer']['entitlements'] ?? []) === 4, '成功创建 4 维多态综合权益包 Offer');
$bundleId = (string)$bundleRes['offer']['id'];

// 再建一个纯非课程的数字产品 Offer，验证综合变现能力
$digitalRes = of_offer_save([
    'slug'            => 'notion-ai-kit',
    'title'           => '独立开发者 AI 自动化模板包',
    'category'        => 'digital',
    'price'           => 399.00,
    'commission_rate' => 0.30,
]);
$assert(!empty($digitalRes['ok']) && ($digitalRes['offer']['entitlements'][0]['type'] ?? '') === 'digital_download', '纯数字产品 Offer 自动补齐 digital_download 权益');

// 2. 创建统一 Campaign 战役并绑定 Offer + MFlow 任务 + 落地页
$mfTask = mflow_intake_topic_signal('inflow', ['title' => '综合变现组合包发布软文', 'source_id' => 'camp_art_1']);
$campRes = of_campaign_save([
    'slug'             => 'q1-monetize-sprint',
    'title'            => 'Q1 综合变现冲刺战役',
    'goal_text'        => '推广增长 OS 全栈权益包与数字模板包，目标净收入 10000 元',
    'offer_ids'        => [$bundleId, (string)$digitalRes['offer']['id']],
    'mflow_task_ids'   => [(string)($mfTask['task']['id'] ?? '')],
    'landing_page_ids' => ['lp-q1-sprint'],
    'target_revenue'   => 10000.0,
]);
$assert(!empty($campRes['ok']), '成功创建统一 Campaign 战役脊梁');
$campId = (string)$campRes['campaign']['id'];

// 3. 通过 Offer 统一收款下单（带推广伙伴 ref_code）→ 自动全品类履约 + 继承 25% 佣金
$ord1 = of_offer_checkout_order($bundleId, 'buyer1@example.com', [
    'campaign_id' => $campId,
    'ref_code'    => 'partner_seed_01',
    'auto_paid'   => true,
]);
$assert(!empty($ord1['ok']) && ($ord1['order']['status'] ?? '') === 'paid', 'Offer 统一收款成交成功并写入 offer_id 与 campaign_id');
$assert(count((array)($ord1['offer_grants'] ?? [])) === 4, '支付成交后 4 项多态权益（会员/数字/咨询/课程）全部自动履约');
$assert(abs((float)($ord1['commission']['commission_amount'] ?? 0) - 249.75) < 0.01, '推广佣金自动按 Offer 的 25% 比例精确计提 (¥249.75)');

$lfEnr = Database::query("SELECT * FROM lf_enrollments WHERE email = ? AND course_slug = ?", ['buyer1@example.com', 'ai-growth-camp']);
$assert(!empty($lfEnr) && ($lfEnr[0]['status'] ?? '') === 'active', '组合包中的 course 权益自动触发 LearnFlow 开课');

$pfEnt = pf_entitlement_get('buyer1@example.com');
$assert(!empty($pfEnt['active']) && ($pfEnt['level'] ?? '') === 'vip', '组合包中的 membership 权益自动升级为 VIP');

// 4. 第二笔订单成交后退款 → 验证多态权益对称撤权 + 佣金回扣
$ord2 = of_offer_checkout_order($bundleId, 'refund_user@example.com', [
    'campaign_id' => $campId,
    'ref_code'    => 'partner_seed_01',
    'auto_paid'   => true,
]);
$ord2No = (string)$ord2['order']['order_no'];
$refRes = pf_order_refund($ord2No, '测试退款撤权');
$assert(!empty($refRes['ok']), '测试订单退款成功');
$activeGrantsAfterRefund = of_offer_grants_list(['order_no' => $ord2No, 'status' => 'active']);
$revokedGrantsAfterRefund = of_offer_grants_list(['order_no' => $ord2No, 'status' => 'revoked']);
$assert(count($activeGrantsAfterRefund) === 0 && count($revokedGrantsAfterRefund) === 4, '退款后该订单全部 4 项多态权益均对称撤销 (revoked)');

// 5. 验证单战役实时漏斗与 P&L 战报（1 成交 + 1 退款 → 净收入 ¥999）
$sb = of_campaign_scoreboard($campId);
$assert(!empty($sb['ok']) && (int)$sb['funnel']['paid_orders'] === 1 && (int)$sb['funnel']['refunded_orders'] === 1, '战役战报准确区分 1 笔已付 + 1 笔退款');
$assert(abs((float)$sb['finance']['net_revenue'] - 999.00) < 0.01, '战役净收入精确为 ¥999.00（不含退款）');
$assert((int)$sb['funnel']['active_grants'] === 4 && (int)$sb['funnel']['partner_orders'] === 1, '战役战报实时统计 4 项有效权益与 1 笔伙伴裂变单');

// 6. 第 4 步飞轮 A：高满意客户（非课程数字产品高客单买家 + NPS=10 推荐者 + 结业学员）→ 自动进统一拍板台
$ordDig = of_offer_checkout_order('notion-ai-kit', 'digital_vip@example.com', ['campaign_id' => $campId, 'auto_paid' => true]);
$assert(!empty($ordDig['ok']), '非课程数字产品 Offer 成交成功 (¥399)');

Database::execute("UPDATE lf_enrollments SET status='completed', progress=100, certificate_no='CERT-2026-001' WHERE email='buyer1@example.com'");
json_write($tmpDir . '/nps.json', ['responses' => [
    ['email' => 'promoter@example.com', 'score' => 10, 'comment' => '非常好用！'],
    ['email' => 'detractor@example.com', 'score' => 4, 'comment' => '一般'],
]]);

$scan = flywheel_scan_partner_candidates();
$assert(!empty($scan['ok']) && (int)$scan['created'] === 3, '裂变飞轮同时捕获 3 类高信任客户（结业学员 + 非课程高客单买家 + NPS≥9 推荐者）');
$scanAgain = flywheel_scan_partner_candidates();
$assert((int)$scanAgain['created'] === 0, '重复扫描裂变候选 100% 幂等（0 重复邀请）');

// 统一拍板台应立即可见这 3 条裂变邀请
$inbox = dd_inbox(['kind' => 'partner_invite']);
$assert((int)$inbox['counts']['partner_invite'] === 3, '统一拍板台自动聚合 3 条待拍板裂变伙伴邀请');

// 拍板批准 digital_vip@example.com 成为 /partner 伙伴 → 用其推广码成交新单 → /partner 业绩自动到账
$vipInv = array_values(array_filter(flywheel_partner_invites_list(), static fn($x) => $x['email'] === 'digital_vip@example.com'))[0] ?? null;
$assert($vipInv !== null && abs((float)$vipInv['commission_rate'] - 0.30) < 0.001, '数字产品买家裂变邀请自动继承该 Offer 的 30% 分佣比例');
$dec = dd_decide('partner_invite', (string)$vipInv['id'], 'approve', 'boss');
$assert(!empty($dec['ok']) && ($dec['status'] ?? '') === 'sent', '在统一拍板台一键批准裂变邀请成功');

$refOrder = of_offer_checkout_order('notion-ai-kit', 'new_friend@example.com', [
    'campaign_id' => $campId,
    'ref_code'    => (string)$vipInv['partner_code'],
    'auto_paid'   => true,
]);
$partnerSum = pf_partner_summary((string)$vipInv['partner_code']);
$assert((int)$partnerSum['orders_count'] === 1 && abs((float)$partnerSum['frozen'] - 119.70) < 0.01, '裂变新伙伴带来首单成交，/partner 业绩中心自动计提 30% 佣金 (¥119.70)');

// 7. 第 4 步飞轮 B：每周经营复盘单（强制环比 + 自动下周建议 + 一键落盘）
$rev = flywheel_generate_weekly_review();
$assert(!empty($rev['ok']) && count($rev['review']['recommendations'] ?? []) >= 1, '每周经营复盘单生成成功并输出结构化下周行动建议');
$assert((int)($rev['review']['metrics']['paid_orders_cur'] ?? 0) === 3, '周报准确汇总本周 3 笔净成交单');
$firstRecId = (string)$rev['review']['recommendations'][0]['id'];
$applied = flywheel_apply_weekly_recommendation((string)$rev['review']['id'], $firstRecId, 'boss');
$assert(!empty($applied['ok']), '周报下周建议一键落盘成功');
$revAfter = flywheel_weekly_review_get((string)$rev['review']['id']);
$assert(!empty($revAfter['recommendations'][0]['materialized']), '落盘后周报建议自动标记 materialized=true');

// 8. GoalOrchestrator 落盘同步生成真实 Campaign + FlowCron 集成 + /command 5 页签检查
$orch = uo_orchestrate_goal('下个月推广数字工具包冲刺 5 万元', ['product_slug' => 'notion-ai-kit', 'materialize_actions' => true]);
$assert(!empty($orch['ok']) && !empty($orch['materialized']['campaign_id']), 'GoalOrchestrator 落盘时自动生成真实 Campaign 战役记录并绑定 Offer');

$cronRes = flow_cron_run(['force' => true]);
$assert(($cronRes['growth_flywheel']['status'] ?? '') === 'done', 'FlowCron 第 7 项任务 growth_flywheel 自动运行成功');

$cmdSrc = (string)file_get_contents(__DIR__ . '/../admin/command.php');
$assert(str_contains($cmdSrc, "tab=campaigns") && str_contains($cmdSrc, "tab=flywheel") && str_contains($cmdSrc, '全品类 Offer'), '/command 增长指挥舱已完整挂载战役与全品类 Offer + 裂变飞轮与周报复盘工作台');

// 清理临时目录
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmpDir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
foreach ($it as $f) { $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname()); }
@rmdir($tmpDir);

echo "\nPassed: {$pass}, Failed: {$fail}\n";
exit($fail > 0 ? 1 : 0);
