<?php
/**
 * 增长指挥舱 — /command（Innovation Wave 1）
 *
 * 超越「11 件工具拼装」的统一 OS 体验：
 *   1. 🎯 目标指挥舱：输入一句话业务目标 → 自动编排跨 TIPS 10 步协同作战图 → 一键落盘为待审提案
 *   2. ⚡ 统一拍板台：一屏批完 AI 触达提案、MFlow 四轨道外发闸门、待发草稿、PayFlow 异常核账与 inFlow 14 天验证
 *   3. 🔍 一句话圈人 & 九类对象全景：自然语言实时圈人（直达 /person 360°）+ 九类统一业务对象全局穿透检索
 */
require_once __DIR__ . '/config.php';
require_once dirname(__DIR__) . '/lib/GoalOrchestrator.php';
require_once dirname(__DIR__) . '/lib/DecisionDesk.php';
require_once dirname(__DIR__) . '/lib/UnifiedObjects.php';
require_once dirname(__DIR__) . '/lib/UserLoopNlSegment.php';
require_once dirname(__DIR__) . '/lib/Mainline.php';
require_once dirname(__DIR__) . '/lib/OfferCampaignBackbone.php';
require_once dirname(__DIR__) . '/lib/GrowthFlywheelLoop.php';
require_once dirname(__DIR__) . '/lib/ActionExecutor.php';
require_login();

// D4：指挥舱跨工作台链接按目标页真实守卫权限过滤，避免只读/窄角色点入 403
$__cmdUrlCan = static function (string $url): bool {
    $path = (string)(parse_url($url, PHP_URL_PATH) ?? '');
    if ($path === '' || $path === '/') return true;
    $map = [
        '/landing-pages'  => ['landing', 'conversion', 'pages'],
        '/content-hub'    => admin_workspace_perms('content-hub'),
        '/article-edit'   => ['articles', 'content-hub', 'settings'],
        '/create'         => ['articles', 'content-hub', 'settings'],
        '/publish'        => ['articles', 'content-hub', 'settings'],
        '/tasks'          => ['tasks', 'content-hub', 'settings'],
        '/today'          => ['tasks', 'content-hub', 'settings'],
        '/channels'       => ['channels', 'content-hub', 'settings'],
        '/trend-radar'    => ['tasks', 'articles', 'content-hub', 'settings'],
        '/pages'          => ['pages', 'content-hub', 'settings'],
        '/modules'        => ['pages', 'content-hub', 'settings'],
        '/block-templates'=> ['pages', 'content-hub', 'settings'],
        '/page-builder'   => ['pages', 'content-hub', 'settings'],
        '/page-modules'   => ['landing', 'pages', 'conversion', 'settings'],
        '/cluster'        => ['landing', 'pages', 'content-hub', 'settings'],
        '/conversion'     => ['conversion', 'landing', 'pages', 'settings'],
        '/conversion-goals' => ['conversion', 'landing', 'pages', 'settings'],
        '/automation'     => admin_workspace_perms('automation'),
        '/insights'       => admin_workspace_perms('insights'),
        '/ecoflow'        => admin_workspace_perms('ecoflow'),
        '/person'         => ['crm', 'leads', 'settings'],
        '/crm'            => ['crm', 'leads', 'settings'],
        '/customer-detail'=> ['crm', 'leads', 'settings'],
        '/crm-lead-detail'=> ['crm', 'leads', 'settings'],
        '/orgs'           => ['crm', 'leads', 'settings'],
        '/quotes'         => ['quotes', 'ecoflow', 'settings'],
        '/leads'          => ['leads', 'crm', 'ecoflow', 'settings'],
        '/commerce'       => ['commerce', 'settings'],
        '/manage-courses' => ['courses', 'ecoflow', 'settings'],
        '/courses'        => ['courses', 'ecoflow', 'settings'],
        '/studio'         => admin_workspace_perms('studio'),
        '/agent'          => ['studio', 'settings'],
        '/agent-posts'    => ['studio', 'settings'],
        '/ai-config'      => ['ai-config', 'settings'],
        '/driver'         => ['flow', 'canvas', 'settings'],
        '/flow'           => ['flow', 'canvas', 'settings'],
        '/canvas'         => ['flow', 'canvas', 'settings'],
        '/campaigns'      => ['campaigns', 'automation', 'settings'],
        '/dashboard'      => ['dashboard', 'settings'],
        '/approvals'      => ['approvals', 'content-hub', 'settings'],
        '/command'        => true,
    ];
    foreach ($map as $prefix => $perms) {
        if ($path !== $prefix && !str_starts_with($path, $prefix . '/')) continue;
        if ($perms === true) return true;
        return has_any_perm((array)$perms);
    }
    return true;
};

$cmdTab = (string)($_GET['tab'] ?? 'goal');
if (!in_array($cmdTab, ['goal', 'campaigns', 'decisions', 'flywheel', 'audience'], true)) {
    $cmdTab = 'goal';
}

$cmdMsg = '';
$cmdMsgType = 'success';
$planResult = null;
$nlQuery = trim((string)($_GET['nl_q'] ?? ($_POST['nl_q'] ?? '')));
$nlResult = null;
$objType = trim((string)($_GET['obj_type'] ?? 'Person'));
$objQ = trim((string)($_GET['obj_q'] ?? ''));
$operator = (string)($_SESSION['admin_user'] ?? 'admin');

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['cmd_act'])) {
    csrf_verify();
    $act = (string)$_POST['cmd_act'];
    if ($act === 'orchestrate') {
        $cmdTab = 'goal';
        $goalText = trim((string)($_POST['goal_text'] ?? ''));
        $materialize = !empty($_POST['materialize_actions']);
        $planResult = uo_orchestrate_goal($goalText, [
            'keyword'             => trim((string)($_POST['keyword'] ?? '')),
            'target_revenue'      => is_numeric($_POST['target_revenue'] ?? '') ? (float)$_POST['target_revenue'] : null,
            'product_slug'        => trim((string)($_POST['product_slug'] ?? '')),
            'course_slug'         => trim((string)($_POST['course_slug'] ?? '')),
            'materialize_actions' => $materialize,
            'operator'            => $operator,
        ]);
        if (empty($planResult['ok'])) {
            $cmdMsgType = 'error';
            $cmdMsg = '编排失败：' . (string)($planResult['error'] ?? '请输入明确业务目标');
        } else {
            $matCount = count((array)($planResult['materialized'] ?? []));
            $cmdMsg = $materialize
                ? "已完成目标推演并将 {$matCount} 项行动落盘为待审提案/选题，可切至「统一拍板台」一屏确认。"
                : '已生成跨 TIPS 协同作战计划（只读推演，未写入任何业务动作）。';
        }
    } elseif ($act === 'decide') {
        $cmdTab = 'decisions';
        $r = dd_decide(
            (string)($_POST['dd_kind'] ?? ''),
            (string)($_POST['dd_id'] ?? ''),
            (string)($_POST['dd_decision'] ?? ''),
            $operator,
            trim((string)($_POST['dd_note'] ?? ''))
        );
        $cmdMsgType = !empty($r['ok']) ? 'success' : 'error';
        if (!empty($r['ok'])) {
            $exe = is_array($r['execution'] ?? null) ? $r['execution'] : null;
            $cmdMsg = $exe
                ? ('已拍板并触发真实执行：[' . (string)$exe['action_label'] . '] 编号 ' . (string)$exe['id'] . '，已自动进入 ' . (int)$exe['verify_window_days'] . ' 天效果验证倒计时。')
                : ('已处理决策：状态更新为 ' . (string)($r['status'] ?? 'done') . '（已写入审计日志）。');
        } else {
            $cmdMsg = '处理失败：' . (string)($r['error'] ?? '未知错误');
        }
    } elseif ($act === 'verify_executions') {
        $cmdTab = 'decisions';
        $vr = ae_verify_due(null, !empty($_POST['force_all']));
        $cmdMsg = '效果回流核验完成：扫描 ' . (int)$vr['checked'] . ' 条 · ✅ 验证有效 ' . (int)$vr['wins'] . ' · ⚪ 平盘 ' . (int)$vr['flat'] . ' · ⏱️ 仍在倒计时 ' . (int)$vr['still_verifying'] . '。';
    } elseif ($act === 'propose_action') {
        $cmdTab = 'decisions';
        require_once dirname(__DIR__) . '/lib/UserLoopNative.php';
        $pType = trim((string)($_POST['prop_action_type'] ?? 'issue_coupon'));
        $pEmail = strtolower(trim((string)($_POST['prop_target'] ?? '')));
        $propPayload = [
            'canonical_id'  => $pEmail ?: 'segment:target',
            'email'         => $pEmail,
            'stage'         => 'consideration',
            'action_type'   => $pType,
            'channel'       => 'email',
            'audience_size' => 1,
            'subject'       => trim((string)($_POST['prop_subject'] ?? '')),
            'body'          => trim((string)($_POST['prop_body'] ?? '')),
            'coupon_code'   => strtoupper(trim((string)($_POST['prop_coupon_code'] ?? ''))),
            'coupon_value'  => is_numeric($_POST['prop_coupon_value'] ?? '') ? (float)$_POST['prop_coupon_value'] : 15.0,
            'offer_slug'    => trim((string)($_POST['prop_offer_slug'] ?? '')),
            'course_slug'   => trim((string)($_POST['prop_course_slug'] ?? '')),
            'tag'           => trim((string)($_POST['prop_tag'] ?? '')),
        ];
        $sr = ul_decision_submit($propPayload, ['local_hour' => 10, 'skip_frequency_cap' => true, 'force_approval' => true]);
        $cmdMsgType = !empty($sr['ok']) ? 'success' : 'error';
        $cmdMsg = !empty($sr['ok'])
            ? ('已提交可执行动作提案（' . (string)($sr['decision_id'] ?? '') . '），点击下方「✓ 批准执行」即真实落盘并启动验证倒计时。')
            : ('提交提案失败：' . (string)($sr['error'] ?? '未知错误'));
    } elseif ($act === 'nl_segment') {
        $cmdTab = 'audience';
        if ($nlQuery !== '') {
            $spec = ul_nl_parse_segment($nlQuery, trim((string)($_POST['tenant_id'] ?? '')));
            $nlResult = ul_nl_eval_segment($spec);
        }
    } elseif ($act === 'save_offer') {
        $cmdTab = 'campaigns';
        $ents = [];
        $entTypes = is_array($_POST['ent_types'] ?? null) ? $_POST['ent_types'] : [];
        $entTargets = is_array($_POST['ent_targets'] ?? null) ? $_POST['ent_targets'] : [];
        foreach ($entTypes as $i => $et) {
            $et = trim((string)$et);
            $tg = trim((string)($entTargets[$i] ?? ''));
            if ($et !== '' && $tg !== '') {
                $ents[] = ['type' => $et, 'target' => $tg];
            }
        }
        $r = of_offer_save([
            'title'           => trim((string)($_POST['offer_title'] ?? '')),
            'slug'            => trim((string)($_POST['offer_slug'] ?? '')),
            'subtitle'        => trim((string)($_POST['offer_subtitle'] ?? '')),
            'category'        => trim((string)($_POST['offer_category'] ?? 'bundle')),
            'price'           => (float)($_POST['offer_price'] ?? 0),
            'billing_mode'    => trim((string)($_POST['offer_billing_mode'] ?? 'one_time')),
            'billing_days'    => (int)($_POST['offer_billing_days'] ?? 30),
            'commission_rate' => max(0.0, min(0.8, ((float)($_POST['offer_commission_pct'] ?? 20)) / 100.0)),
            'entitlements'    => $ents,
        ]);
        $cmdMsgType = !empty($r['ok']) ? 'success' : 'error';
        $cmdMsg = !empty($r['ok'])
            ? ('Offer 权益包已保存：' . (string)($r['offer']['title'] ?? '') . '（' . count((array)($r['offer']['entitlements'] ?? [])) . ' 项多态权益，下单自动履约）。')
            : ('保存 Offer 失败：' . (string)($r['error'] ?? '未知错误'));
    } elseif ($act === 'save_campaign') {
        $cmdTab = 'campaigns';
        $r = of_campaign_save([
            'title'            => trim((string)($_POST['camp_title'] ?? '')),
            'slug'             => trim((string)($_POST['camp_slug'] ?? '')),
            'goal_text'        => trim((string)($_POST['camp_goal'] ?? '')),
            'offer_ids'        => is_array($_POST['camp_offer_ids'] ?? null) ? $_POST['camp_offer_ids'] : [],
            'segment_query'    => trim((string)($_POST['camp_segment'] ?? '')),
            'target_revenue'   => (float)($_POST['camp_target_revenue'] ?? 0),
            'landing_page_ids' => trim((string)($_POST['camp_pages'] ?? '')),
            'owner'            => $operator,
        ]);
        $cmdMsgType = !empty($r['ok']) ? 'success' : 'error';
        $cmdMsg = !empty($r['ok'])
            ? ('统一增长战役已上线：' . (string)($r['campaign']['title'] ?? '') . '（实时 P&L 战报已激活）。')
            : ('创建战役失败：' . (string)($r['error'] ?? '未知错误'));
    } elseif ($act === 'scan_partners') {
        $cmdTab = 'flywheel';
        $r = flywheel_scan_partner_candidates();
        $cmdMsg = '裂变扫描完成：命中 ' . (int)$r['scanned'] . ' 位高信任客户，新增 ' . (int)$r['created'] . ' 条待拍板邀请（已同步至统一拍板台）。';
    } elseif ($act === 'generate_weekly_review') {
        $cmdTab = 'flywheel';
        $r = flywheel_generate_weekly_review();
        $cmdMsg = '本周经营复盘单（' . (string)($r['review']['week_key'] ?? '') . '）已生成，输出 ' . count((array)($r['review']['recommendations'] ?? [])) . ' 条下周行动建议。';
    } elseif ($act === 'apply_weekly_rec') {
        $cmdTab = 'flywheel';
        $r = flywheel_apply_weekly_recommendation((string)($_POST['review_id'] ?? ''), (string)($_POST['rec_id'] ?? ''), $operator);
        $cmdMsgType = !empty($r['ok']) ? 'success' : 'error';
        $cmdMsg = !empty($r['ok'])
            ? ('已将该条周报建议一键落盘（类型：' . (string)($r['action_type'] ?? '') . '）。')
            : ('落盘失败：' . (string)($r['error'] ?? '未知错误'));
    } elseif ($act === 'publish_weekly_prodeck') {
        $cmdTab = 'flywheel';
        require_once dirname(__DIR__) . '/lib/InFlowProDeckBridge.php';
        $r = inflow_publish_weekly_review_to_prodeck(trim((string)($_POST['review_id'] ?? '')), $operator);
        $cmdMsgType = !empty($r['ok']) ? 'success' : 'error';
        $cmdMsg = !empty($r['ok'])
            ? ('已将本周经营复盘单发布至 ProDeck 交互战报（v' . (int)$r['version'] . '）：' . (string)$r['url'])
            : ('发布 ProDeck 失败：' . (string)($r['error'] ?? '未知错误'));
    }
}

if ($cmdTab === 'audience' && $nlResult === null && $nlQuery !== '') {
    $nlResult = ul_nl_eval_segment(ul_nl_parse_segment($nlQuery));
}

$ddKind = (string)($_GET['dd_kind'] ?? 'all');
$inbox = dd_inbox(['kind' => $ddKind, 'limit' => 80]);
$uoOverview = uo_overview();
$uoCatalog = uo_catalog();
$uoRows = $cmdTab === 'audience' ? uo_query($objType, ['q' => $objQ, 'limit' => 30]) : null;
$offersList = $cmdTab === 'campaigns' ? of_offer_list([], 60) : [];
$campaignsList = $cmdTab === 'campaigns' ? of_campaign_list([], 40) : [];
$partnerInvites = $cmdTab === 'flywheel' ? flywheel_partner_invites_list('', 60) : [];
$weeklyReviews = $cmdTab === 'flywheel' ? flywheel_weekly_review_list(8) : [];
$aeExecutions = $cmdTab === 'decisions' ? ae_list('', 40) : [];
$aeSummary = $cmdTab === 'decisions' ? ae_outcome_summary(14) : ['total' => 0, 'verifying' => 0, 'wins' => 0, 'flat' => 0, 'attributed_orders' => 0, 'attributed_revenue' => 0.0];
$mainlineAll = [];
$mainlineSum = ['total' => 0, 'now' => 0, 'today' => 0, 'week' => 0, 'est_min' => 0, 'top' => null];
try {
    $mainlineAll = mainline_items();
    $mainlineSum = mainline_summary($mainlineAll);
} catch (\Throwable $e) {}
$mainlineTop3 = array_slice($mainlineAll, 0, 3);

admin_header('增长指挥舱 · Command OS');
?>
<style>
.cmd-hero{background:linear-gradient(135deg,color-mix(in oklch,var(--accent) 12%,var(--surface)),var(--surface));border:1px solid color-mix(in oklch,var(--accent) 30%,var(--border));border-radius:16px;padding:20px 22px;margin-bottom:16px}
.cmd-step{display:flex;gap:12px;align-items:flex-start;padding:12px 14px;border:1px solid var(--border);border-radius:12px;background:var(--surface);margin-bottom:8px}
.cmd-num{width:26px;height:26px;border-radius:99px;background:var(--accent);color:var(--on-accent,#fff);display:grid;place-items:center;font-weight:800;font-size:12px;flex:0 0 auto}
.cmd-dd-card{border:1px solid var(--border);border-radius:12px;padding:14px 16px;background:var(--surface);margin-bottom:10px;display:flex;justify-content:space-between;gap:14px;align-items:center;flex-wrap:wrap}
.cmd-chip{display:inline-flex;align-items:center;padding:4px 10px;border-radius:99px;font-size:12px;background:var(--surface-2);border:1px solid var(--border);cursor:pointer;text-decoration:none;color:var(--fg)}
.cmd-chip:hover{border-color:var(--accent);color:var(--accent)}
</style>
<div class="admin-layout">
  <?php admin_sidebar('command'); ?>
  <div class="main">
    <?=admin_page_head([
        'title' => '🎯 OpenFlow 增长指挥舱',
        'tag' => 'TIPS 指挥中枢',
        'tagline' => '目标、拍板、客户与结果，一屏指挥。',
        'help' => ['title' => '增长指挥舱', 'text' => '不再在 11 个工具之间切来切去——围绕「目标、拍板、客户与结果」在一屏组织整套 TIPS 家族能力。'],
        'actions' => array_values(array_filter([
            has_any_perm(['crm', 'leads', 'settings']) ? ['label' => '客户 360°', 'href' => '/person', 'class' => 'btn btn-ghost btn-sm'] : null,
            has_any_perm(['commerce', 'settings']) ? ['label' => '统一交易', 'href' => '/commerce', 'class' => 'btn btn-ghost btn-sm'] : null,
        ])),
    ]) ?>

    <?= admin_tab_nav([
      ['label' => '🎯 目标指挥舱（跨 TIPS 编排）', 'href' => '/command?tab=goal', 'on' => $cmdTab === 'goal'],
      ['label' => '🚀 战役与全品类 Offer', 'href' => '/command?tab=campaigns', 'on' => $cmdTab === 'campaigns'],
      ['label' => '⚡ 统一拍板台 (' . (int)$inbox['total'] . ')', 'href' => '/command?tab=decisions', 'on' => $cmdTab === 'decisions'],
      ['label' => '🔁 裂变飞轮 & 周报复盘', 'href' => '/command?tab=flywheel', 'on' => $cmdTab === 'flywheel'],
      ['label' => '🔍 一句话圈人 & 对象全景', 'href' => '/command?tab=audience', 'on' => $cmdTab === 'audience'],
    ], ['aria' => '增长指挥舱功能']) ?>

    <?php if ($cmdMsg): ?><?=msg($cmdMsgType, $cmdMsg)?><?php endif; ?>

    <?php if ($cmdTab === 'goal'): ?>
      <div class="card" style="margin-bottom:14px;padding:14px 16px">
        <div style="display:flex;align-items:center;justify-content:space-between;gap:10px;flex-wrap:wrap;margin-bottom:10px">
          <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap">
            <strong>📋 今日主线 Top 3 优先行动</strong>
            <span class="badge badge-gray">立即 <?=(int)$mainlineSum['now']?> · 今日 <?=(int)$mainlineSum['today']?> · 待拍板 <?=(int)$inbox['total']?></span>
            <span class="text-sm text-muted">约 <?=(int)$mainlineSum['est_min']?> 分钟可清零</span>
          </div>
          <div style="display:flex;gap:6px;flex-wrap:wrap">
            <a class="btn btn-ghost btn-sm" href="/command?tab=decisions">去拍板 (<?=(int)$inbox['total']?>)</a>
            <?php if ($__cmdUrlCan('/today')): ?><a class="btn btn-ghost btn-sm" href="/today">完整主线与团队协作 →</a><?php endif; ?>
          </div>
        </div>
        <?php if (empty($mainlineTop3)): ?>
          <div class="text-sm text-muted">🎉 今日主线暂无阻塞项，可直接发起增长目标。</div>
        <?php else: ?>
          <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(240px,1fr));gap:10px">
            <?php foreach ($mainlineTop3 as $ml): ?>
            <div style="border:1px solid var(--border);border-radius:10px;padding:10px 12px;background:var(--surface-2);display:flex;flex-direction:column;gap:6px">
              <div style="display:flex;align-items:center;justify-content:space-between;gap:6px">
                <span class="badge badge-gray"><?=htmlspecialchars((string)($ml['icon'] ?? '•') . ' ' . (string)($ml['source'] ?? '主线'))?></span>
                <span class="text-xs text-muted"><?=($ml['lane'] ?? '') === 'now' ? '立即处理' : '今日推进'?></span>
              </div>
              <div style="font-weight:700;font-size:13.5px"><?=htmlspecialchars((string)($ml['title'] ?? ''))?></div>
              <?php if (!empty($ml['why'])): ?><div class="text-xs text-muted" style="flex:1"><?=htmlspecialchars((string)$ml['why'])?></div><?php endif; ?>
              <?php if (!empty($ml['action_url']) && $__cmdUrlCan((string)$ml['action_url'])): ?>
                <div><a class="btn btn-ghost btn-sm" href="<?=htmlspecialchars((string)$ml['action_url'])?>"><?=htmlspecialchars((string)($ml['action_label'] ?? '去处理'))?> →</a></div>
              <?php endif; ?>
            </div>
            <?php endforeach; ?>
          </div>
        <?php endif; ?>
      </div>

      <div class="cmd-hero">
        <h2 style="margin:0 0 6px;font-size:18px">输入一句业务目标，自动组织全部 11 件家族能力</h2>
        <p class="text-sm text-muted" style="margin:0 0 14px" title="系统实时读取当前情报、内容资产、落地页、分群、交易与课程基线，输出可执行作战图；勾选「落盘待审提案」后所有外发动作均自动进入统一拍板台，绝不越权执行。">读取全站基线输出作战图；外发动作先入拍板台。</p>
        <form method="post">
          <?=csrf_field()?>
          <input type="hidden" name="cmd_act" value="orchestrate">
          <div class="field">
            <label>业务目标（自然语言描述）</label>
            <textarea name="goal_text" rows="2" required placeholder="例如：把最近关注 AI 出海的潜在客户转化为下个月训练营付费学员，目标营收 10 万元"><?=htmlspecialchars((string)($_POST['goal_text'] ?? '把最近关注 AI 出海的潜在客户转化为下个月训练营付费学员，目标营收 10 万元'))?></textarea>
          </div>
          <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(160px,1fr));gap:10px">
            <div class="field"><label>主题关键词（选填）</label><input name="keyword" value="<?=htmlspecialchars((string)($_POST['keyword'] ?? 'AI 出海'))?>" placeholder="如 AI 出海"></div>
            <div class="field"><label>目标营收 ¥（选填）</label><input name="target_revenue" type="number" step="100" value="<?=htmlspecialchars((string)($_POST['target_revenue'] ?? '100000'))?>"></div>
            <div class="field"><label>关联商品 SKU（选填）</label><input name="product_slug" value="<?=htmlspecialchars((string)($_POST['product_slug'] ?? ''))?>" placeholder="如 ai-camp-2026"></div>
            <div class="field"><label>关联课程 Slug（选填）</label><input name="course_slug" value="<?=htmlspecialchars((string)($_POST['course_slug'] ?? ''))?>" placeholder="如 ai-outbound"></div>
          </div>
          <div style="display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;margin-top:10px">
            <label style="font-size:13px"><input type="checkbox" name="materialize_actions" value="1"> 同时将选题与触达提案落盘至 MFlow 看板与「统一拍板台」（安全待审，不直接群发）</label>
            <button class="btn btn-primary">生成跨 TIPS 协同作战图 →</button>
          </div>
        </form>
      </div>

      <?php if (is_array($planResult) && !empty($planResult['ok'])): ?>
      <div class="card">
        <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px;margin-bottom:14px">
          <div>
            <h2 style="margin:0">作战计划：<?=htmlspecialchars((string)($planResult['goal'] ?? ''))?></h2>
            <div class="text-sm text-muted">编排编号：<code><?=htmlspecialchars((string)($planResult['plan_id'] ?? ''))?></code> · 覆盖 <?=count((array)($planResult['steps'] ?? []))?> 个跨产品协同环节</div>
          </div>
          <a class="btn btn-primary btn-sm" href="/command?tab=decisions">前往统一拍板台 (<?=(int)$inbox['total']?>) →</a>
        </div>

        <?php foreach ((array)($planResult['steps'] ?? []) as $i => $st): ?>
        <div class="cmd-step">
          <div class="cmd-num"><?=$i + 1?></div>
          <div style="flex:1;min-width:0">
            <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap">
              <strong><?=htmlspecialchars((string)($st['title'] ?? ($st['step'] ?? '')))?></strong>
              <span class="badge badge-gray"><?=htmlspecialchars((string)($st['domain'] ?? ($st['area'] ?? 'TIPS')))?></span>
              <?php if (!empty($st['product'])): ?><code style="font-size:11px"><?=htmlspecialchars((string)$st['product'])?></code><?php endif; ?>
              <?php if (!empty($st['object_type'])): ?><span class="badge badge-gray">对象: <?=htmlspecialchars((string)$st['object_type'])?></span><?php endif; ?>
            </div>
            <div class="text-sm text-muted" style="margin-top:4px"><?=htmlspecialchars((string)($st['action'] ?? ($st['summary'] ?? '')))?></div>
          </div>
          <?php if (!empty($st['admin_url']) && $__cmdUrlCan((string)$st['admin_url'])): ?>
            <a class="btn btn-ghost btn-sm" href="<?=htmlspecialchars((string)$st['admin_url'])?>">直达 →</a>
          <?php endif; ?>
        </div>
        <?php endforeach; ?>
      </div>
      <?php else: ?>
      <div class="card">
        <h3 style="margin-top:0">当前全域九类业务对象实时基线</h3>
        <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(145px,1fr));gap:10px">
          <?php foreach ($uoCatalog as $type => $meta): $cnt = (int)($uoOverview['counts'][$type] ?? 0); ?>
          <a href="/command?tab=audience&amp;obj_type=<?=urlencode($type)?>" style="text-decoration:none;color:inherit;padding:12px 14px;border:1px solid var(--border);border-radius:12px;background:var(--surface-2)">
            <div class="text-sm text-muted"><?=htmlspecialchars($type)?></div>
            <div style="font-size:22px;font-weight:800;margin:2px 0"><?=number_format($cnt)?></div>
            <div class="text-sm text-muted" style="font-size:11px"><?=htmlspecialchars(mb_substr((string)$meta['label'], 0, 14))?></div>
          </a>
          <?php endforeach; ?>
        </div>
      </div>
      <?php endif; ?>

    <?php elseif ($cmdTab === 'campaigns'): ?>
      <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(340px,1fr));gap:14px;margin-bottom:16px">
        <div class="card">
          <h2 style="margin-top:0">🎁 新建 / 更新全品类 Offer（商品权益包）</h2>
          <p class="text-sm text-muted" title="不限于卖课：一个 Offer 可自由组合「课程 + 会员订阅 + 数字产品/License + 1v1 咨询 + 社群圈子 + 实体履约」，支付成功自动全部履约、退款自动对称撤权。">课程、会员、数字产品与咨询自由组合履约。</p>
          <form method="post">
            <?=csrf_field()?>
            <input type="hidden" name="cmd_act" value="save_offer">
            <div style="display:grid;grid-template-columns:1fr 1fr;gap:8px">
              <div class="field"><label>Offer 名称</label><input name="offer_title" required placeholder="如：AI 增长全栈会员 + 工具模板包"></div>
              <div class="field"><label>Slug（唯一标识）</label><input name="offer_slug" placeholder="如 ai-growth-pro-bundle"></div>
              <div class="field"><label>主品类</label><select name="offer_category">
                <?php foreach (OF_OFFER_CATEGORIES as $ck => $cl): ?>
                  <option value="<?=htmlspecialchars($ck)?>"><?=htmlspecialchars($cl)?></option>
                <?php endforeach; ?>
              </select></div>
              <div class="field"><label>定价（¥）</label><input name="offer_price" type="number" step="0.01" value="499" required></div>
              <div class="field"><label>计费方式</label><select name="offer_billing_mode"><option value="one_time">一次性买断</option><option value="subscription">周期订阅</option></select></div>
              <div class="field"><label>推广伙伴分佣（%）</label><input name="offer_commission_pct" type="number" min="0" max="80" value="20"></div>
            </div>
            <div class="field"><label>权益项 1（类型 + 目标标识）</label>
              <div style="display:grid;grid-template-columns:1fr 1.4fr;gap:8px">
                <select name="ent_types[]"><?php foreach (OF_ENTITLEMENT_TYPES as $ek => $el): ?><option value="<?=htmlspecialchars($ek)?>"><?=htmlspecialchars($el)?></option><?php endforeach; ?></select>
                <input name="ent_targets[]" placeholder="如 vip / template-kit-v2 / ai-outbound">
              </div>
            </div>
            <div class="field"><label>权益项 2（选填 · 组合包叠加）</label>
              <div style="display:grid;grid-template-columns:1fr 1.4fr;gap:8px">
                <select name="ent_types[]"><option value="">— 不叠加 —</option><?php foreach (OF_ENTITLEMENT_TYPES as $ek => $el): ?><option value="<?=htmlspecialchars($ek)?>"><?=htmlspecialchars($el)?></option><?php endforeach; ?></select>
                <input name="ent_targets[]" placeholder="如 1v1-strategy / founder-circle">
              </div>
            </div>
            <button class="btn btn-primary btn-sm">保存全品类 Offer →</button>
          </form>
        </div>

        <div class="card">
          <h2 style="margin-top:0">🚀 发起统一增长战役（Campaign）</h2>
          <p class="text-sm text-muted" title="将「内容选题 + 落地页 + 圈人分群 + Offer 权益包 + 成交佣金」挂在同一场战役下，自动计算单战役漏斗与净收入达成率。">选题、落地页、分群、Offer 与佣金同场归因。</p>
          <form method="post">
            <?=csrf_field()?>
            <input type="hidden" name="cmd_act" value="save_campaign">
            <div style="display:grid;grid-template-columns:1fr 1fr;gap:8px">
              <div class="field"><label>战役名称</label><input name="camp_title" required placeholder="如：Q1 综合变现组合包冲刺"></div>
              <div class="field"><label>目标净收入（¥）</label><input name="camp_target_revenue" type="number" step="100" value="50000"></div>
            </div>
            <div class="field"><label>战役目标说明</label><input name="camp_goal" placeholder="面向一人公司与独立开发者推广会员+模板+咨询组合包"></div>
            <div class="field"><label>绑定 Offer 权益包（可多选）</label>
              <?php if (empty($offersList)): ?>
                <div class="text-xs text-muted">请先在左侧创建一个 Offer 商品权益包。</div>
              <?php else: ?>
                <div style="display:flex;gap:8px;flex-wrap:wrap">
                  <?php foreach ($offersList as $of): ?>
                    <label style="font-size:12.5px;border:1px solid var(--border);padding:4px 10px;border-radius:8px;cursor:pointer">
                      <input type="checkbox" name="camp_offer_ids[]" value="<?=htmlspecialchars((string)$of['id'])?>"> <?=htmlspecialchars((string)$of['title'])?> (¥<?=number_format((float)$of['price'], 0)?>)
                    </label>
                  <?php endforeach; ?>
                </div>
              <?php endif; ?>
            </div>
            <div class="field"><label>目标人群自然语言分群（UserLoop）</label><input name="camp_segment" placeholder="如：近7天活跃但未付费用户"></div>
            <div class="field"><label>关联落地页 Slug（逗号分隔，选填）</label><input name="camp_pages" placeholder="如 ai-growth-2026"></div>
            <button class="btn btn-primary btn-sm">创建并激活战役战报 →</button>
          </form>
        </div>
      </div>

      <div class="card" style="margin-bottom:16px">
        <h2 style="margin-top:0">📊 战役实时漏斗与 P&L 战报（<?=count($campaignsList)?>）</h2>
        <?php if (empty($campaignsList)): ?>
          <div class="text-sm text-muted">暂无统一战役。在上方发起一场战役，或通过「目标指挥舱」勾选落盘即可自动生成实时战报。</div>
        <?php else: ?>
          <?php foreach ($campaignsList as $cp): $sb = of_campaign_scoreboard((string)$cp['id']); $fn = $sb['funnel'] ?? []; $fi = $sb['finance'] ?? []; ?>
          <div style="border:1px solid var(--border);border-radius:12px;padding:14px 16px;margin-bottom:10px;background:var(--surface-2)">
            <div style="display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap;margin-bottom:8px">
              <div>
                <strong><?=htmlspecialchars((string)$cp['title'])?></strong>
                <span class="badge badge-gray"><?=htmlspecialchars((string)$cp['status'])?></span>
                <code style="font-size:11px">utm=<?=htmlspecialchars((string)$cp['utm_campaign'])?></code>
              </div>
              <div style="font-weight:800;color:var(--accent)">净收入 ¥<?=number_format((float)($fi['net_revenue'] ?? 0), 2)?> / 目标 ¥<?=number_format((float)($fi['target_revenue'] ?? 0), 0)?>（<?=number_format((float)($fi['progress_pct'] ?? 0), 1)?>%）</div>
            </div>
            <div style="display:flex;gap:12px;flex-wrap:wrap;font-size:12.5px;margin-bottom:8px">
              <span>关联 Offer：<b><?=count((array)($sb['offers'] ?? []))?></b></span>
              <span>MFlow 选题：<b><?=(int)($fn['mflow_tasks'] ?? 0)?></b></span>
              <span>命中人群：<b><?=(int)($fn['audience_matched'] ?? 0)?></b></span>
              <span>已付订单：<b><?=(int)($fn['paid_orders'] ?? 0)?></b></span>
              <span>伙伴裂变单：<b><?=(int)($fn['partner_orders'] ?? 0)?></b></span>
              <span>已发权益：<b><?=(int)($fn['active_grants'] ?? 0)?></b></span>
              <span>推广佣金：<b>¥<?=number_format((float)($fi['partner_commission'] ?? 0), 2)?></b></span>
            </div>
            <div style="display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap">
              <div class="text-xs text-muted">诊断：<?=htmlspecialchars(implode(' · ', (array)($sb['diagnosis'] ?? [])))?></div>
              <?php $campFirstOffer = !empty($sb['offers'][0]['slug']) ? (string)$sb['offers'][0]['slug'] : ''; $campPromoUrl = '/?utm_campaign=' . rawurlencode((string)$cp['utm_campaign']) . ($campFirstOffer !== '' ? ('&offer=' . rawurlencode($campFirstOffer)) : ''); ?>
              <button type="button" class="btn btn-ghost btn-sm" onclick="ofCopyText(location.origin + <?=htmlspecialchars(json_encode($campPromoUrl, JSON_UNESCAPED_UNICODE), ENT_QUOTES)?>, this)">📋 复制战役归因链接</button>
            </div>
          </div>
          <?php endforeach; ?>
        <?php endif; ?>
      </div>

      <div class="card">
        <h2 style="margin-top:0">🎁 全品类 Offer 商品权益包目录（<?=count($offersList)?>）</h2>
        <p class="text-xs text-muted" style="margin:-4px 0 10px">支持一行嵌入任意文章、魔块 WebsFlow 落地页或站外网站：先引入 <code>&lt;script src="/assets/payflow-embed.js"&gt;&lt;/script&gt;</code>，再粘贴下方购买按钮即可自动走服务端权威定价、全品类履约与跨页 <code>?ref= / ?utm_campaign=</code> 归因。</p>
        <?php if (empty($offersList)): ?>
          <div class="text-sm text-muted">尚无 Offer 权益包。</div>
        <?php else: ?>
          <table>
            <thead><tr><th>Offer 名称 / Slug</th><th>主品类</th><th>定价 / 模式</th><th>自动履约权益</th><th>分佣比例</th><th>嵌入收银台</th></tr></thead>
            <tbody>
              <?php foreach ($offersList as $of):
                $btnSnippet = '<button data-payflow-buy data-offer="' . htmlspecialchars((string)$of['slug'], ENT_QUOTES) . '" data-price="' . number_format((float)$of['price'], 2, '.', '') . '" data-title="' . htmlspecialchars((string)$of['title'], ENT_QUOTES) . '">立即购买</button>';
              ?>
              <tr>
                <td><strong><?=htmlspecialchars((string)$of['title'])?></strong><br><code class="text-xs"><?=htmlspecialchars((string)$of['slug'])?></code></td>
                <td><span class="badge badge-gray"><?=htmlspecialchars(OF_OFFER_CATEGORIES[$of['category']] ?? (string)$of['category'])?></span></td>
                <td class="mono">¥<?=number_format((float)$of['price'], 2)?> · <?=($of['billing_mode'] ?? '') === 'subscription' ? '订阅' : '一次性'?></td>
                <td class="text-xs"><?php foreach ((array)$of['entitlements'] as $en): ?><span class="badge badge-gray"><?=htmlspecialchars((string)($en['type'] ?? '') . ':' . (string)($en['target'] ?? ''))?></span> <?php endforeach; ?></td>
                <td class="mono"><?=round((float)$of['commission_rate'] * 100, 1)?>%</td>
                <td><button type="button" class="btn btn-ghost btn-sm" onclick='ofCopyText(<?=json_encode($btnSnippet, JSON_UNESCAPED_UNICODE | JSON_HEX_APOS | JSON_HEX_QUOT)?>, this)'>📋 复制购买按钮</button></td>
              </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        <?php endif; ?>
      </div>
      <script>
      function ofCopyText(txt, btn){
        var done = function(){ var old = btn.textContent; btn.textContent = '✓ 已复制'; setTimeout(function(){ btn.textContent = old; }, 1600); };
        if (navigator.clipboard && navigator.clipboard.writeText) { navigator.clipboard.writeText(txt).then(done).catch(done); }
        else { var ta = document.createElement('textarea'); ta.value = txt; document.body.appendChild(ta); ta.select(); try{document.execCommand('copy');}catch(e){} ta.remove(); done(); }
      }
      </script>

    <?php elseif ($cmdTab === 'decisions'): ?>
      <div style="display:flex;gap:8px;flex-wrap:wrap;margin-bottom:14px">
        <?php
        $ddFilters = [
            'all'               => '全部待拍板 (' . (int)$inbox['total'] . ')',
            'canvas_gate'       => '画布审批闸门 (' . (int)($inbox['counts']['canvas_gate'] ?? 0) . ')',
            'partner_invite'    => '裂变伙伴邀请 (' . (int)($inbox['counts']['partner_invite'] ?? 0) . ')',
            'ai_decision'       => 'AI 触达决策 (' . (int)$inbox['counts']['ai_decision'] . ')',
            'mflow_gate'        => 'MFlow 四轨道闸门 (' . (int)$inbox['counts']['mflow_gate'] . ')',
            'draft_article'     => '待发布草稿 (' . (int)$inbox['counts']['draft_article'] . ')',
            'payflow_exception' => 'PayFlow 异常核账 (' . (int)$inbox['counts']['payflow_exception'] . ')',
            'inflow_verify'     => 'inFlow 14 天验证 (' . (int)$inbox['counts']['inflow_verify'] . ')',
        ];
        foreach ($ddFilters as $fk => $fl):
        ?>
        <a class="cmd-chip" style="<?=$ddKind === $fk ? 'border-color:var(--accent);color:var(--accent);font-weight:700' : ''?>" href="/command?tab=decisions&amp;dd_kind=<?=urlencode($fk)?>"><?=htmlspecialchars($fl)?></a>
        <?php endforeach; ?>
      </div>

      <?php if (empty($inbox['items'])): ?>
        <div class="card"><?=empty_state('所有待拍板事项已清零', '目前没有待审批的 AI 提案、外发闸门、草稿、异常核账或 14 天验证项。你可以去「目标指挥舱」发起下一场增长战役。', '前往目标指挥舱', '/command?tab=goal')?></div>
      <?php else: ?>
        <?php foreach ($inbox['items'] as $it):
          $rk = strtolower((string)($it['risk'] ?? 'medium'));
          $rkCls = in_array($rk, ['high', 'critical'], true) ? 'badge-red' : ($rk === 'low' ? 'badge-green' : 'badge-gray');
        ?>
        <div class="cmd-dd-card">
          <div style="flex:1;min-width:240px">
            <div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap;margin-bottom:4px">
              <span class="badge <?=$rkCls?>"><?=htmlspecialchars((string)$it['kind_label'])?></span>
              <span class="badge badge-gray"><?=htmlspecialchars((string)$it['source'])?></span>
              <span class="text-sm text-muted"><?=htmlspecialchars(substr((string)$it['created_at'], 0, 16))?></span>
            </div>
            <strong><?=htmlspecialchars((string)$it['title'])?></strong>
            <div class="text-sm text-muted" style="margin-top:3px"><?=htmlspecialchars((string)$it['summary'])?></div>
          </div>
          <div style="display:flex;gap:6px;align-items:center;flex-wrap:wrap">
            <button type="button" class="btn btn-ghost btn-sm" onclick='window.ofOpenDrawer&&window.ofOpenDrawer("decision",{dd_kind:<?=json_encode((string)$it['kind'])?>,id:<?=json_encode((string)$it['id'])?>})'>👁 抽屉速览</button>
            <?php if (!empty($it['link']) && $__cmdUrlCan((string)$it['link'])): ?><a class="btn btn-ghost btn-sm" href="<?=htmlspecialchars((string)$it['link'])?>">原页</a><?php endif; ?>
            <form method="post" style="display:inline">
              <?=csrf_field()?>
              <input type="hidden" name="cmd_act" value="decide">
              <input type="hidden" name="dd_kind" value="<?=htmlspecialchars((string)$it['kind'])?>">
              <input type="hidden" name="dd_id" value="<?=htmlspecialchars((string)$it['id'])?>">
              <input type="hidden" name="dd_decision" value="approve">
              <button class="btn btn-primary btn-sm">✓ <?=htmlspecialchars((string)$it['approve_label'])?></button>
            </form>
            <form method="post" style="display:inline">
              <?=csrf_field()?>
              <input type="hidden" name="cmd_act" value="decide">
              <input type="hidden" name="dd_kind" value="<?=htmlspecialchars((string)$it['kind'])?>">
              <input type="hidden" name="dd_id" value="<?=htmlspecialchars((string)$it['id'])?>">
              <input type="hidden" name="dd_decision" value="reject">
              <button class="btn btn-ghost btn-sm">✕ <?=htmlspecialchars((string)$it['reject_label'])?></button>
            </form>
          </div>
        </div>
        <?php endforeach; ?>
      <?php endif; ?>

      <div class="card" style="margin-top:16px">
        <div style="display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap;margin-bottom:12px">
          <div>
            <h2 style="margin:0">⏱️ 真闭环执行与效果验证倒计时（单主干 ActionExecutor）</h2>
            <p class="text-sm text-muted" style="margin:4px 0 0" title="每次拍板批准都会真实执行（发券 / 发信 / 发布 / 开课与 Offer 履约 / 伙伴激活 / 打标）并自动进入验证倒计时，结果回流至每周经营复盘单。">批准即真实执行并进入验证倒计时。</p>
          </div>
          <form method="post" style="margin:0">
            <?=csrf_field()?>
            <input type="hidden" name="cmd_act" value="verify_executions">
            <button class="btn btn-primary btn-sm">▶ 立即核验效果回流</button>
          </form>
        </div>
        <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(140px,1fr));gap:10px;margin-bottom:14px">
          <div style="padding:10px 12px;border:1px solid var(--border);border-radius:10px;background:var(--surface-2)"><div class="text-xs text-muted">14 天已执行</div><div style="font-size:20px;font-weight:800"><?=(int)$aeSummary['total']?></div></div>
          <div style="padding:10px 12px;border:1px solid var(--border);border-radius:10px;background:var(--surface-2)"><div class="text-xs text-muted">验证倒计时中</div><div style="font-size:20px;font-weight:800"><?=(int)$aeSummary['verifying']?></div></div>
          <div style="padding:10px 12px;border:1px solid var(--border);border-radius:10px;background:var(--surface-2)"><div class="text-xs text-muted">✅ 验证有效</div><div style="font-size:20px;font-weight:800;color:var(--ok,#16a34a)"><?=(int)$aeSummary['wins']?></div></div>
          <div style="padding:10px 12px;border:1px solid var(--border);border-radius:10px;background:var(--surface-2)"><div class="text-xs text-muted">归因成交 / 营收</div><div style="font-size:20px;font-weight:800"><?=(int)$aeSummary['attributed_orders']?> 单 · ¥<?=number_format((float)$aeSummary['attributed_revenue'], 0)?></div></div>
        </div>

        <?php if (empty($aeExecutions)): ?>
          <div class="text-sm text-muted">暂无执行记录，批准任意提案后自动出现。</div>
        <?php else: ?>
          <table>
            <thead><tr><th>动作类型 / 标题</th><th>目标</th><th>真实执行产物</th><th>验证状态 / 倒计时</th><th>回流结果</th></tr></thead>
            <tbody>
              <?php foreach ($aeExecutions as $ex):
                $st = (string)$ex['status'];
                $stBadge = $st === 'verified_win' ? 'badge-green' : ($st === 'failed' ? 'badge-red' : 'badge-gray');
                $stText = match ($st) {
                    'verified_win'  => '✅ 验证有效',
                    'verified_flat' => '⚪ 到期平盘',
                    'failed'        => '✕ 执行失败',
                    default         => '⏱️ 剩 ' . (int)$ex['remaining_hours'] . ' 小时',
                };
                $det = (array)$ex['execution'];
                $artifact = (string)($det['coupon_code'] ?? ($det['partner_code'] ?? ($det['order_no'] ?? ($det['course_slug'] ?? ($det['delivery_mode'] ?? ($det['tag'] ?? '已落盘'))))));
              ?>
              <tr>
                <td><span class="badge badge-gray"><?=htmlspecialchars((string)$ex['action_label'])?></span> <a href="javascript:void(0)" onclick='window.ofOpenDrawer&&window.ofOpenDrawer("execution",{id:<?=json_encode((string)$ex['id'])?>})' style="color:inherit;text-decoration:none;font-weight:700"><?=htmlspecialchars((string)$ex['title'])?> 👁</a></td>
                <td class="mono text-xs"><?=htmlspecialchars((string)($ex['target_ref'] ?: '—'))?></td>
                <td class="mono text-xs"><?=htmlspecialchars($artifact)?></td>
                <td><span class="badge <?=$stBadge?>"><?=htmlspecialchars($stText)?></span></td>
                <td class="text-xs text-muted"><?=htmlspecialchars((string)($ex['outcome']['summary'] ?? '等待业务结果回流'))?></td>
              </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        <?php endif; ?>

        <details style="margin-top:14px;border:1px dashed var(--border);border-radius:10px;padding:10px 14px">
          <summary style="cursor:pointer;font-weight:700;font-size:13px">➕ 发起可执行动作提案（走统一「提案 → 拍板 → 真实执行 → 验证倒计时」单主干）</summary>
          <form method="post" style="margin-top:10px;display:grid;grid-template-columns:repeat(auto-fit,minmax(180px,1fr));gap:8px;align-items:end">
            <?=csrf_field()?>
            <input type="hidden" name="cmd_act" value="propose_action">
            <div class="field"><label>动作类型</label><select name="prop_action_type">
              <option value="issue_coupon">真实发券 (issue_coupon)</option>
              <option value="send_message">真实发信 (send_message)</option>
              <option value="grant_offer">开课 / Offer 履约 (grant_offer)</option>
              <option value="add_tag">CDP 打标 (add_tag)</option>
            </select></div>
            <div class="field"><label>目标邮箱 / 客户 ID</label><input name="prop_target" required placeholder="user@example.com"></div>
            <div class="field"><label>主题 / 说明</label><input name="prop_subject" required placeholder="如：定向 85 折唤醒券"></div>
            <div class="field"><label>券码 / Offer / 课程 / 标签（按类型选填）</label><input name="prop_coupon_code" placeholder="如 VIP85（留空自动生成）"></div>
            <div class="field"><label>关联 Offer Slug（选填）</label><input name="prop_offer_slug" placeholder="如 growth-os-pro-bundle"></div>
            <div class="field"><button class="btn btn-primary btn-sm">提交至拍板台 →</button></div>
          </form>
        </details>
      </div>

    <?php elseif ($cmdTab === 'flywheel'): ?>
      <div class="card" style="margin-bottom:16px">
        <div style="display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap;margin-bottom:12px">
          <div>
            <h2 style="margin:0">🔁 口碑裂变飞轮：高满意买家 / 结业学员 → <code>/partner</code></h2>
            <p class="text-sm text-muted" style="margin:4px 0 0" title="自动识别全品类高复购、高客单、NPS≥9 与结业学员，生成专属分佣链接并进入统一拍板台，批准即开启零广告费裂变。">识别高信任客户，批准后生成专属分佣链接。</p>
          </div>
          <form method="post" style="margin:0">
            <?=csrf_field()?>
            <input type="hidden" name="cmd_act" value="scan_partners">
            <button class="btn btn-primary btn-sm">▶ 立即扫描高信任客户候选</button>
          </form>
        </div>
        <?php if (empty($partnerInvites)): ?>
          <div class="text-sm text-muted">尚未扫描到裂变伙伴候选。点击右上角按钮扫描全站高满意与复购客户。</div>
        <?php else: ?>
          <table>
            <thead><tr><th>客户邮箱</th><th>触发信号</th><th>推广码 / 佣金</th><th>状态</th><th>操作</th></tr></thead>
            <tbody>
              <?php foreach ($partnerInvites as $pi): ?>
              <tr>
                <td class="mono"><a href="javascript:void(0)" onclick='window.ofOpenDrawer&&window.ofOpenDrawer("person",{id:<?=json_encode((string)$pi['email'])?>})' style="color:var(--accent);text-decoration:none"><?=htmlspecialchars((string)$pi['email'])?> 👁</a></td>
                <td><span class="badge badge-gray"><?=htmlspecialchars((string)$pi['trigger_reason'])?></span></td>
                <td class="mono"><?=htmlspecialchars((string)$pi['partner_code'])?> · <?=round((float)$pi['commission_rate'] * 100, 1)?>%<br><a class="text-xs" href="<?=htmlspecialchars((string)$pi['partner_url'])?>">查看 /partner 业绩页 ↗</a></td>
                <td><span class="badge <?=($pi['status'] ?? '') === 'sent' ? 'badge-green' : 'badge-gray'?>"><?=htmlspecialchars((string)$pi['status'])?></span></td>
                <td>
                  <?php if (($pi['status'] ?? '') === 'pending_approval'): ?>
                    <form method="post" style="display:inline">
                      <?=csrf_field()?>
                      <input type="hidden" name="cmd_act" value="decide">
                      <input type="hidden" name="dd_kind" value="partner_invite">
                      <input type="hidden" name="dd_id" value="<?=htmlspecialchars((string)$pi['id'])?>">
                      <input type="hidden" name="dd_decision" value="approve">
                      <button class="btn btn-primary btn-sm">✓ 批准邀请</button>
                    </form>
                  <?php else: ?>
                    <code class="text-xs"><?=htmlspecialchars((string)$pi['referral_url'])?></code>
                  <?php endif; ?>
                </td>
              </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        <?php endif; ?>
      </div>

      <div class="card">
        <div style="display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap;margin-bottom:12px">
          <div>
            <h2 style="margin:0">📈 每周经营复盘单（强制环比 + 自动下周行动建议）</h2>
            <p class="text-sm text-muted" style="margin:4px 0 0" title="每周一由 FlowCron 自动汇总全站净收入、退款、战役达成、MFlow 产能与裂变表现，每条下周建议均可一键落盘。">FlowCron 每周汇总净收入与产能，建议可一键落盘。</p>
          </div>
          <div style="display:flex;gap:8px;flex-wrap:wrap">
            <form method="post" style="margin:0">
              <?=csrf_field()?>
              <input type="hidden" name="cmd_act" value="generate_weekly_review">
              <button class="btn btn-primary btn-sm">▶ 立即生成/刷新本周经营复盘单</button>
            </form>
            <form method="post" style="margin:0">
              <?=csrf_field()?>
              <input type="hidden" name="cmd_act" value="publish_weekly_prodeck">
              <input type="hidden" name="review_id" value="<?=htmlspecialchars((string)($weeklyReviews[0]['id'] ?? ''))?>">
              <button class="btn btn-ghost btn-sm">📊 发布到 ProDeck 交互战报</button>
            </form>
            <a class="btn btn-ghost btn-sm" href="/r/inflow-weekly-exec" target="_blank">打开 ProDeck 战报 ↗</a>
          </div>
        </div>
        <?php if (empty($weeklyReviews)): ?>
          <div class="text-sm text-muted">尚未生成每周经营复盘单。点击右上角按钮立即生成本周首份复盘与下周建议。</div>
        <?php else: $wr = $weeklyReviews[0]; $wm = $wr['metrics']; ?>
          <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(145px,1fr));gap:10px;margin-bottom:14px">
            <div style="padding:12px;border:1px solid var(--border);border-radius:10px;background:var(--surface-2)"><div class="text-xs text-muted">本周净收入</div><div style="font-size:20px;font-weight:800">¥<?=number_format((float)($wm['net_revenue_cur'] ?? 0), 2)?></div><div class="text-xs text-muted">环比 <?=($wm['net_revenue_wow_pct'] ?? 0) >= 0 ? '+' : ''?><?=number_format((float)($wm['net_revenue_wow_pct'] ?? 0), 1)?>%</div></div>
            <div style="padding:12px;border:1px solid var(--border);border-radius:10px;background:var(--surface-2)"><div class="text-xs text-muted">本周成交单</div><div style="font-size:20px;font-weight:800"><?=(int)($wm['paid_orders_cur'] ?? 0)?></div><div class="text-xs text-muted">上周 <?=(int)($wm['paid_orders_prev'] ?? 0)?> 单</div></div>
            <div style="padding:12px;border:1px solid var(--border);border-radius:10px;background:var(--surface-2)"><div class="text-xs text-muted">裂变贡献 GMV</div><div style="font-size:20px;font-weight:800">¥<?=number_format((float)($wm['partner_gmv_cur'] ?? 0), 2)?></div><div class="text-xs text-muted"><?=(int)($wm['partner_orders_cur'] ?? 0)?> 笔裂变单</div></div>
            <div style="padding:12px;border:1px solid var(--border);border-radius:10px;background:var(--surface-2)"><div class="text-xs text-muted">MFlow 排队选题</div><div style="font-size:20px;font-weight:800"><?=(int)($wm['mflow_queued'] ?? 0)?></div><div class="text-xs text-muted">已发布 <?=(int)($wm['mflow_published'] ?? 0)?> 篇</div></div>
          </div>
          <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(260px,1fr));gap:12px;margin-bottom:14px">
            <div style="padding:12px;border:1px solid var(--border);border-radius:10px">
              <strong>✨ 本周亮点（<?=htmlspecialchars((string)$wr['week_key'])?>）</strong>
              <ul style="margin:6px 0 0;padding-left:18px;font-size:13px"><?php foreach ((array)$wr['highlights'] as $h): ?><li><?=htmlspecialchars((string)$h)?></li><?php endforeach; ?></ul>
            </div>
            <div style="padding:12px;border:1px solid var(--border);border-radius:10px">
              <strong>⚠️ 瓶颈诊断</strong>
              <ul style="margin:6px 0 0;padding-left:18px;font-size:13px"><?php foreach ((array)($wr['bottlenecks'] ?: ['暂无明显短板']) as $b): ?><li><?=htmlspecialchars((string)$b)?></li><?php endforeach; ?></ul>
            </div>
          </div>
          <strong>🧭 下周可执行行动建议（一键落盘）</strong>
          <div style="margin-top:8px">
            <?php foreach ((array)$wr['recommendations'] as $rc): ?>
            <div class="cmd-dd-card">
              <div style="flex:1;min-width:240px">
                <div style="display:flex;gap:6px;align-items:center;margin-bottom:4px">
                  <span class="badge badge-gray"><?=htmlspecialchars((string)($rc['category'] ?? '增长'))?></span>
                  <?php if (!empty($rc['materialized'])): ?><span class="badge badge-green">✓ 已落盘</span><?php endif; ?>
                </div>
                <strong><?=htmlspecialchars((string)($rc['title'] ?? ''))?></strong>
                <div class="text-xs text-muted" style="margin-top:3px">依据：<?=htmlspecialchars((string)($rc['why'] ?? ''))?> · 预期：<?=htmlspecialchars((string)($rc['expected_impact'] ?? ''))?></div>
              </div>
              <?php if (empty($rc['materialized'])): ?>
                <form method="post" style="margin:0">
                  <?=csrf_field()?>
                  <input type="hidden" name="cmd_act" value="apply_weekly_rec">
                  <input type="hidden" name="review_id" value="<?=htmlspecialchars((string)$wr['id'])?>">
                  <input type="hidden" name="rec_id" value="<?=htmlspecialchars((string)$rc['id'])?>">
                  <button class="btn btn-primary btn-sm">一键落盘执行 →</button>
                </form>
              <?php endif; ?>
            </div>
            <?php endforeach; ?>
          </div>
        <?php endif; ?>
      </div>

    <?php else: /* audience & objects */ ?>
      <div class="card" style="margin-bottom:16px">
        <h2 style="margin-top:0">🔍 一句话自然语言圈人（UserLoop NL 分群 + 租户隔离）</h2>
        <form method="post" style="display:flex;gap:8px;flex-wrap:wrap;margin-bottom:10px">
          <?=csrf_field()?>
          <input type="hidden" name="cmd_act" value="nl_segment">
          <input name="nl_q" style="flex:1;min-width:240px" value="<?=htmlspecialchars($nlQuery)?>" placeholder="输入一句话，如：近7天活跃但未付费的高流失风险学员">
          <button class="btn btn-primary">实时解析并圈人</button>
        </form>
        <div style="display:flex;gap:6px;flex-wrap:wrap;margin-bottom:12px">
          <?php foreach (['近7天活跃未付费学员', '已付费 VIP 客户', '高流失风险用户', '评分大于70的未付费客户'] as $preset): ?>
          <a class="cmd-chip" href="/command?tab=audience&amp;nl_q=<?=urlencode($preset)?>"><?=htmlspecialchars($preset)?></a>
          <?php endforeach; ?>
        </div>

        <?php if (is_array($nlResult)): ?>
        <div style="padding:12px 14px;border-radius:10px;background:var(--surface-2);border:1px solid var(--border)">
          <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px">
            <strong>解析规则：<?=htmlspecialchars((string)($nlResult['explanation'] ?? ''))?></strong>
            <span class="badge badge-green">命中 <?=(int)($nlResult['matched_count'] ?? 0)?> / <?=(int)($nlResult['scoped_total'] ?? 0)?> 人</span>
          </div>
          <?php if (!empty($nlResult['users'])): ?>
          <table style="margin-top:10px">
            <thead><tr><th>客户邮箱</th><th>等级</th><th>付费</th><th>学员</th><th>操作</th></tr></thead>
            <tbody>
              <?php foreach (array_slice((array)$nlResult['users'], 0, 20) as $u): ?>
              <tr>
                <td class="mono"><?=htmlspecialchars((string)($u['email'] ?? ''))?></td>
                <td><?=htmlspecialchars((string)($u['level'] ?? 'free'))?></td>
                <td><?=!empty($u['has_paid']) ? '✓ 已付费' : '未付费'?></td>
                <td><?=!empty($u['is_student']) ? '✓ 学员' : '—'?></td>
                <td>
                  <button type="button" class="btn btn-ghost btn-sm" onclick='window.ofOpenDrawer&&window.ofOpenDrawer("person",{id:<?=json_encode((string)($u['email'] ?? ''))?>})'>👁 360° 抽屉</button>
                  <?php if (has_any_perm(['crm', 'leads', 'settings'])): ?><a class="btn btn-ghost btn-sm" href="/person?id=<?=urlencode((string)($u['email'] ?? ''))?>">整页 →</a><?php endif; ?>
                </td>
              </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
          <?php endif; ?>
        </div>
        <?php endif; ?>
      </div>

      <div class="card">
        <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px;margin-bottom:12px">
          <h2 style="margin:0">🧩 九类统一业务对象浏览器</h2>
          <form method="get" style="display:flex;gap:6px;flex-wrap:wrap">
            <input type="hidden" name="tab" value="audience">
            <select name="obj_type">
              <?php foreach ($uoCatalog as $tp => $mt): ?>
              <option value="<?=htmlspecialchars($tp)?>" <?=$objType === $tp ? 'selected' : ''?>><?=htmlspecialchars($tp)?> (<?=(int)($uoOverview['counts'][$tp] ?? 0)?>)</option>
              <?php endforeach; ?>
            </select>
            <input name="obj_q" value="<?=htmlspecialchars($objQ)?>" placeholder="关键词过滤…">
            <button class="btn btn-ghost btn-sm">查询</button>
          </form>
        </div>
        <?php
        // D4：对象浏览器「打开 →」链接按目标页真实守卫权限过滤，避免只读角色点入 403
        $__uoUrlCan = $__cmdUrlCan;
        $uoItems = (array)($uoRows['items'] ?? []); ?>
        <?php if (!$uoItems): ?>
          <p class="text-sm text-muted">当前对象类型暂无匹配记录。</p>
        <?php else: ?>
          <table>
            <thead><tr><th>ID</th><th>标题</th><th>状态</th><th>权威写主</th><th>操作</th></tr></thead>
            <tbody>
              <?php foreach ($uoItems as $row): ?>
              <tr>
                <td class="mono text-sm"><?=htmlspecialchars((string)($row['id'] ?? ''))?></td>
                <td><strong><?=htmlspecialchars((string)($row['title'] ?? ''))?></strong><?php if (!empty($row['person_ref'])): ?> <span class="text-sm text-muted">(<?=htmlspecialchars((string)$row['person_ref'])?>)</span><?php endif; ?></td>
                <td><span class="badge badge-gray"><?=htmlspecialchars((string)($row['status'] ?? ''))?></span></td>
                <td class="text-sm text-muted"><?=htmlspecialchars((string)($row['owner'] ?? ''))?></td>
                <td><?php $__rowUrl = (string)($row['url'] ?? ''); if ($__rowUrl !== '' && $__uoUrlCan($__rowUrl)): ?><a class="btn btn-ghost btn-sm" href="<?=htmlspecialchars($__rowUrl)?>">打开 →</a><?php endif; ?></td>
              </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        <?php endif; ?>
      </div>
    <?php endif; ?>
  </div>
</div>
<?php admin_footer(); ?>
