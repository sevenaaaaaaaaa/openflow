<?php
/**
 * 营销自动化 — 流程编排（触发 → 动作）
 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/../lib/AutomationSystem.php';
require_once __DIR__ . '/../lib/UserLoopWorkspace.php';
require_login();
require_perm('settings');

$auTab = isset($_GET['edit']) ? 'flows' : (string)($_GET['tab'] ?? 'flows');
if (!in_array($auTab, ['flows', 'journey', 'loops', 'scoring', 'approvals', 'identities', 'ab', 'archive', 'cro', 'channels', 'omnichannel', 'config'], true)) {
    $auTab = 'flows';
}
$ulPostRes = userloop_handle_post();
$ulKpi = userloop_kpi_summary();

$flows = automation_get();
$forms = json_read(DATA_DIR . '/forms/index.json');
$message = '';

// 保存流程
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save'])) {
    csrf_verify();
    $id = $_POST['id'] ?? '';
    $steps = [];
    foreach (($_POST['step_action'] ?? []) as $i => $sa) {
        if (empty($sa)) continue;
        $params = json_decode((string)($_POST['step_params'][$i] ?? ''), true);
        $params = is_array($params) ? $params : [];
        $step = [
            'action' => $sa,
            'subject' => $_POST['step_subject'][$i] ?? '',
            'content' => $_POST['step_content'][$i] ?? '',
            'mautic_email_id' => $_POST['step_mail_id'][$i] ?? '',
            'delay_minutes' => (int)($_POST['step_delay'][$i] ?? 60),
            'title' => $_POST['step_title'][$i] ?? '',
            'link' => $_POST['step_link'][$i] ?? '',
            'tag' => $_POST['step_tag'][$i] ?? '',
            'points' => (int)($_POST['step_points'][$i] ?? 0),
            'coupon_name' => $_POST['step_coupon_name'][$i] ?? '',
            'coupon_type' => $_POST['step_coupon_type'][$i] ?? 'fixed',
            'coupon_value' => (float)($_POST['step_coupon_value'][$i] ?? 0),
            'coupon_min' => (float)($_POST['step_coupon_min'][$i] ?? 0),
            'action_id' => preg_replace('/[^a-z0-9_]/', '', (string)($_POST['step_action_id'][$i] ?? '')),
            'params' => $params,
        ];
        $steps[] = array_merge($step, $params);   // 参数摊平到步骤顶层，执行器直接读
    }
    $data = [
        'name' => trim($_POST['name'] ?? ''),
        'trigger' => $_POST['trigger'] ?? 'form_submit',
        'trigger_type' => $_POST['trigger_type'] ?? 'all',
        'form_slug' => $_POST['form_slug'] ?? '',
        'nps_threshold' => (int)($_POST['nps_threshold'] ?? 7),
        'match_field' => trim($_POST['match_field'] ?? ''),
        'match_value' => trim($_POST['match_value'] ?? ''),
        'match_props' => trim($_POST['match_props'] ?? ''),
        'steps' => $steps,
        'enabled' => isset($_POST['enabled']),
        'updated_at' => date('Y-m-d H:i:s'),
    ];
    if (empty($id)) {
        $data['id'] = 'flow_' . date('YmdHis') . '_' . substr(bin2hex(random_bytes(4)), 0, 6);
        $data['created_at'] = date('Y-m-d H:i:s');
        $flows[] = $data;
    } else {
        foreach ($flows as &$f) if ($f['id'] === $id) { $f = array_merge($f, $data); break; }
        unset($f);
    }
    automation_save($flows);
    flash('success', '自动化流程已保存');
    header('Location: /automation');
    exit;
}

// 删除/切换
if (isset($_GET['delete'])) {
    $flows = array_values(array_filter($flows, fn($f) => $f['id'] !== $_GET['delete']));
    automation_save($flows);
    flash('success', '流程已删除');
    header('Location: /automation');
    exit;
}
if (isset($_GET['toggle'])) {
    foreach ($flows as &$f) if ($f['id'] === $_GET['toggle']) $f['enabled'] = !($f['enabled'] ?? false);
    unset($f);
    automation_save($flows);
    header('Location: /automation');
    exit;
}

// ── 常用预设模板：一键创建（默认停用，进编辑器确认后再启用）──
$FLOW_PRESETS = [
    'welcome_lead' => ['icon' => '👋', 'name' => '新线索欢迎序列', 'desc' => '表单提交 → 立即欢迎邮件 → 打标签加分 → 2 天后跟进干货',
        'flow' => ['name' => '新线索欢迎序列', 'trigger' => 'form_submit', 'steps' => [
            ['action' => 'send_email', 'subject' => '欢迎！你的资料已备好', 'content' => "你好 {name}，\n\n感谢提交。我是 OpenFlow 主理人，这封邮件确认已收到你的信息。\n\n先看这三篇最受欢迎的内容：\n1. [入门指南]\n2. [案例拆解]\n3. [工具清单]\n\n有任何问题直接回复本邮件。"],
            ['action' => 'add_tag', 'tag' => '新线索'],
            ['action' => 'award_points', 'points' => 10],
            ['action' => 'delay', 'delay_minutes' => 2880],
            ['action' => 'send_email', 'subject' => '一个很多人踩过的坑', 'content' => "你好 {name}，\n\n两天过去了，分享一个我们观察到的最常见误区……\n\n（在这里写你的洞察，结尾放一个问题引导回复）"],
        ]]],
    'member_welcome' => ['icon' => '🎉', 'name' => '新会员欢迎', 'desc' => '注册会员 → 欢迎站内信+邮件 → 打标签 → 引导完善资料',
        'flow' => ['name' => '新会员欢迎', 'trigger' => 'member_register', 'steps' => [
            ['action' => 'send_email', 'subject' => '欢迎加入！先完成这三件事', 'content' => "欢迎加入 {name}！\n\n① 完善资料，让推荐更准\n② 逛逛学院，挑一门入门课\n③ 加入社区，介绍你自己\n\n开始探索吧。"],
            ['action' => 'inbox', 'title' => '欢迎加入 🎉', 'content' => '先完善资料，再去学院挑一门入门课。', 'link' => '/account'],
            ['action' => 'add_tag', 'tag' => '新会员'],
        ]]],
    'after_purchase' => ['icon' => '💝', 'name' => '购买后关怀', 'desc' => '支付成功 → 交付确认邮件 → 打标「已购」→ 7 天后回访要评价',
        'flow' => ['name' => '购买后关怀', 'trigger' => 'purchase', 'steps' => [
            ['action' => 'send_email', 'subject' => '订单确认与交付说明', 'content' => "感谢购买 {name}！\n\n你的订单已确认。交付内容请到这里查看：会员中心 → 我的订单。\n\n使用中遇到任何问题，直接回复本邮件。"],
            ['action' => 'add_tag', 'tag' => '已购客户'],
            ['action' => 'delay', 'delay_minutes' => 10080],
            ['action' => 'send_email', 'subject' => '用了一周，感觉如何？', 'content' => "你好 {name}，\n\n一周了，东西用得上吗？\n\n如果方便，回复一句你的使用感受——好评或吐槽都欢迎，我们都会认真读。"],
        ]]],
    'course_graduate' => ['icon' => '🎓', 'name' => '课程结业进阶', 'desc' => '学完课程 → 祝贺邮件+进阶推荐 → 打标「结业学员」',
        'flow' => ['name' => '课程结业进阶', 'trigger' => 'course_complete', 'steps' => [
            ['action' => 'send_email', 'subject' => '恭喜结业！下一步学什么', 'content' => "恭喜 {name} 完成课程！\n\n结业不是终点。推荐你接着看：\n→ [进阶课程]\n→ [实战案例库]\n\n保持节奏。"],
            ['action' => 'add_tag', 'tag' => '结业学员'],
            ['action' => 'award_points', 'points' => 50],
        ]]],
    'nps_save' => ['icon' => '🚨', 'name' => 'NPS 贬损挽回', 'desc' => 'NPS ≤6 分 → 立即通知你 → 自动发安抚邮件',
        'flow' => ['name' => 'NPS 贬损挽回', 'trigger' => 'nps_submit', 'nps_threshold' => 6, 'steps' => [
            ['action' => 'notify', 'title' => 'NPS 低分预警', 'content' => '有用户打出贬损分，请尽快人工跟进。', 'link' => '/crm'],
            ['action' => 'send_email', 'subject' => '抱歉让你失望了', 'content' => "你好 {name}，\n\n看到你的反馈，很抱歉体验没达到预期。\n\n我是主理人，想亲自了解一下哪里出了问题——直接回复这封邮件即可，我会认真看并跟进。"],
        ]]],
    'download_nurture' => ['icon' => '📥', 'name' => '资料下载培育', 'desc' => '下载资料 → 打标签 → 2 天后推送相关内容 → 加分',
        'flow' => ['name' => '资料下载培育', 'trigger' => 'download', 'steps' => [
            ['action' => 'add_tag', 'tag' => '资料下载'],
            ['action' => 'delay', 'delay_minutes' => 2880],
            ['action' => 'send_email', 'subject' => '那份资料，配上这篇一起看', 'content' => "你好 {name}，\n\n前几天你下载了我们的资料。这篇深度文章是它的最佳搭档：\n\n→ [相关文章链接]\n\n希望对你有帮助。"],
            ['action' => 'award_points', 'points' => 5],
        ]]],
];
if (isset($_GET['preset']) && isset($FLOW_PRESETS[$_GET['preset']])) {
    csrf_verify();
    $p = $FLOW_PRESETS[$_GET['preset']]['flow'];
    $p['id'] = 'flow_' . date('YmdHis') . '_' . substr(bin2hex(random_bytes(4)), 0, 6);
    $p['enabled'] = false;
    $p['created_at'] = $p['updated_at'] = date('Y-m-d H:i:s');
    $flows[] = $p;
    automation_save($flows);
    flash('success', '已从模板创建「' . $p['name'] . '」，默认停用——确认内容后手动启用');
    header('Location: /automation?edit=' . urlencode($p['id']));
    exit;
}

$edit = null;
if (isset($_GET['edit'])) {
    if ($_GET['edit'] === 'new') {
        $edit = ['id' => '', 'name' => '', 'trigger' => 'form_submit', 'form_slug' => '', 'nps_threshold' => 0, 'steps' => [], 'enabled' => false];
    } else {
        foreach ($flows as $f) if ($f['id'] === $_GET['edit']) { $edit = $f; break; }
    }
}

$log = array_reverse(json_read(automation_log_file()));
$triggerLabels = ['form_submit'=>'表单提交','member_register'=>'用户注册','nps_submit'=>'NPS 评分','page_view'=>'页面访问','article_view'=>'文章浏览','element_click'=>'元素点击','download'=>'资料下载','purchase'=>'购买成功','course_complete'=>'课程学完','course_enroll'=>'课程报名','lesson_complete'=>'完成课时','role_selected'=>'选择角色','tool_use'=>'使用工具','segment_enter'=>'进入分群','segment_exit'=>'退出分群'];
$behavList = ['page_view','article_view','element_click','download','purchase','course_complete','course_enroll','lesson_complete','role_selected','tool_use','segment_enter','segment_exit'];

admin_header('触级 UserLoop · 营销自动化与 AI 旅程');
?>
<style>
.au-h3{font-size:14px;font-weight:800;margin:18px 0 10px;display:flex;align-items:center;gap:8px}
.au-h3 .hint{font-weight:400;color:var(--faint);font-size:12px}
.au-steps{display:flex;flex-direction:column;gap:10px;margin-bottom:12px}
.au-step{border:1px solid var(--border);border-radius:14px;background:var(--surface-strong);overflow:hidden}
.au-step-head{display:flex;align-items:center;gap:10px;padding:10px 12px;background:var(--hover)}
.au-n{width:22px;height:22px;border-radius:50%;background:var(--fg);color:var(--bg);font-family:var(--font-mono);font-size:11px;font-weight:700;display:grid;place-items:center;flex:0 0 auto}
.au-act{height:34px;padding:0 28px 0 10px;border:1px solid var(--border);border-radius:9px;font-size:13px;font-weight:700;background:var(--surface);color:var(--fg);width:auto}
.au-step-sum{flex:1;min-width:0;font-size:12.5px;color:var(--muted);overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.au-step-tools{display:flex;gap:2px}
.au-step-tools .ib.danger:hover{color:var(--danger);background:var(--danger-soft,var(--hover))}
.au-fields{display:grid;grid-template-columns:1fr 1fr;gap:10px 14px;padding:12px 14px 14px}
.au-f{display:none;flex-direction:column;gap:5px;font-size:12.5px;font-weight:600;min-width:0}
.au-f > span:first-child{display:flex;gap:6px;align-items:baseline}
.au-f em{font-style:normal;font-weight:400;color:var(--faint);font-size:11.5px}
.au-f input,.au-f select,.au-f textarea{width:100%;height:36px;padding:0 10px;border:1px solid var(--border);border-radius:9px;font-size:13px;background:var(--surface);color:var(--fg)}
.au-f textarea{height:auto;padding:8px 10px;line-height:1.6;resize:vertical}
.au-f.wide{grid-column:1/-1}
.au-inline{display:flex;align-items:center;gap:8px}
.au-inline input{width:120px}
.au-step[data-action="send_email"] [data-f="subject"],.au-step[data-action="send_email"] [data-f="content"],.au-step[data-action="send_email"] [data-f="mail_id"],
.au-step[data-action="delay"] [data-f="delay"],
.au-step[data-action="notify"] [data-f="title"],.au-step[data-action="notify"] [data-f="content"],.au-step[data-action="notify"] [data-f="link"],
.au-step[data-action="inbox"] [data-f="title"],.au-step[data-action="inbox"] [data-f="content"],.au-step[data-action="inbox"] [data-f="link"],
.au-step[data-action="add_tag"] [data-f="tag"],
.au-step[data-action="award_points"] [data-f="points"],
.au-step[data-action="send_coupon"] [data-f^="coupon_"]{display:flex}
.au-step[data-action="update_lead"] [data-f="params"],.au-step[data-action="create_task"] [data-f="params"],.au-step[data-action="add_segment"] [data-f="params"],.au-step[data-action="remove_segment"] [data-f="params"],.au-step[data-action="publish_content"] [data-f="params"]{display:flex}
.au-step[data-action="send_wecom"] [data-f="content"],[data-action="send_wecom"] [data-f="mode"],[data-action="send_wecom"] [data-f="title"],[data-action="send_wecom"] [data-f="url"]{display:flex}
.au-step[data-action="send_wechat"] [data-f="content"],[data-action="send_wechat"] [data-f="mode"],[data-action="send_wechat"] [data-f="template_id"],[data-action="send_wechat"] [data-f="tag_id"],[data-action="send_wechat"] [data-f="title"],[data-action="send_wechat"] [data-f="url"]{display:flex}
@media(max-width:840px){.au-fields{grid-template-columns:1fr}}
</style>
<div class="admin-layout">
  <?php admin_sidebar('automation'); ?>
  <div class="main">
    <div style="display:flex;align-items:flex-end;justify-content:space-between;gap:12px;flex-wrap:wrap">
      <div>
        <div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap">
          <h1 style="margin-bottom:4px">触级 UserLoop · 营销自动化与 AI 旅程</h1>
          <span class="of-flow-banner-tag">UserLoop</span>
        </div>
        <p class="sub" style="margin-bottom:10px">触发器规则流与触级 UserLoop 8 阶段旅程断点、Loop 验证态机、可解释 Churn/LTV/STO、AI 风险审批深度融合</p>
      </div>
      <div style="display:flex;gap:8px;flex-wrap:wrap">
        <a href="/cdp" class="btn btn-ghost btn-sm">CDP 数据中台 →</a>
        <a href="/automation?edit=new" class="btn btn-primary btn-sm">新建规则流程</a>
      </div>
    </div>

    <nav class="of-flow-tabs" data-provider="userloop-engine">
      <a class="of-flow-tab <?=$auTab === 'flows' ? 'on' : ''?>" href="/automation?tab=flows">自动化流程 (<?=count($flows)?>)</a>
      <a class="of-flow-tab <?=$auTab === 'journey' ? 'on' : ''?>" href="/automation?tab=journey">8 阶段旅程</a>
      <a class="of-flow-tab <?=$auTab === 'loops' ? 'on' : ''?>" href="/automation?tab=loops">Loop 验证态机 (<?=(int)$ulKpi['loop_stats']['total']?>)</a>
      <a class="of-flow-tab <?=$auTab === 'scoring' ? 'on' : ''?>" href="/automation?tab=scoring">Churn/LTV/STO</a>
      <a class="of-flow-tab <?=$auTab === 'approvals' ? 'on' : ''?>" href="/automation?tab=approvals">AI 风险审批 (<?=$ulKpi['pending_decisions']?>)</a>
      <a class="of-flow-tab <?=$auTab === 'cro' ? 'on' : ''?>" href="/automation?tab=cro">活动与动态 CRO</a>
      <a class="of-flow-tab <?=$auTab === 'channels' ? 'on' : ''?>" href="/automation?tab=channels">邮件 · LinkTo 插件</a>
      <a class="of-flow-tab <?=$auTab === 'omnichannel' ? 'on' : ''?>" href="/automation?tab=omnichannel">微信 · 表单 · 社媒</a>
      <a class="of-flow-tab <?=in_array($auTab, ['identities', 'ab', 'archive', 'config'], true) ? 'on' : ''?>" href="/automation?tab=identities">实名 · A/B · 配置</a>
    </nav>

    <?php require_once dirname(__DIR__) . '/includes/intent-canvas-widget.php'; render_intent_canvas_widget(['scope' => 'personalize', 'expanded' => false, 'title' => '✨ 触级 UserLoop · Agent 能力画布：说出你要做的邮件/私域/自动触达，画布直执并保存为 Flow']); ?>

    <?php if (in_array($auTab, ['identities', 'ab', 'archive', 'config'], true)): ?>
    <div style="display:flex;gap:6px;flex-wrap:wrap;margin:-4px 0 14px">
      <a class="btn <?=$auTab === 'identities' ? 'btn-primary' : 'btn-ghost'?> btn-sm" href="/automation?tab=identities">实名台账 (<?=number_format((int)($ulKpi['id_stats']['identified_users'] ?? 0))?>)</a>
      <a class="btn <?=$auTab === 'ab' ? 'btn-primary' : 'btn-ghost'?> btn-sm" href="/automation?tab=ab">A/B z 检验</a>
      <a class="btn <?=$auTab === 'archive' ? 'btn-primary' : 'btn-ghost'?> btn-sm" href="/automation?tab=archive">原报文归档</a>
      <a class="btn <?=$auTab === 'config' ? 'btn-primary' : 'btn-ghost'?> btn-sm" href="/automation?tab=config">桥接配置</a>
    </div>
    <?php endif; ?>

    <?php if ($auTab === 'cro'): ?>
      <div class="card">
        <h2 style="margin:0 0 4px">🎯 活动、动态个性化引擎与画布编排</h2>
        <p class="text-sm text-muted" style="margin:0 0 14px">将个性化活动、Dynamic Engine 实时千人千面内容、可视化画布流程与 MA 融合同步全部收口在触级 UserLoop。</p>
        <div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(230px,1fr));gap:10px">
          <a class="card" style="padding:14px;text-decoration:none;color:inherit;margin:0;background:var(--surface-2)" href="/campaigns"><strong>🎪 活动 / CRO</strong><div class="text-xs text-muted" style="margin-top:4px">限时活动编排、人群定向弹窗与转化率优化</div></a>
          <a class="card" style="padding:14px;text-decoration:none;color:inherit;margin:0;background:var(--surface-2)" href="/dynamic-content"><strong>✨ Dynamic Engine</strong><div class="text-xs text-muted" style="margin-top:4px">根据用户标签、生命周期与 UTM 实时替换页面内容块</div></a>
          <a class="card" style="padding:14px;text-decoration:none;color:inherit;margin:0;background:var(--surface-2)" href="/canvas"><strong>🔄 画布流程编排</strong><div class="text-xs text-muted" style="margin-top:4px">可视化多分支、A/B 分流、延时与人工审批闸门</div></a>
          <a class="card" style="padding:14px;text-decoration:none;color:inherit;margin:0;background:var(--surface-2)" href="/ma-sync"><strong>🔗 MA 融合同步</strong><div class="text-xs text-muted" style="margin-top:4px">与外部营销自动化平台双向同步分群与触发状态</div></a>
          <a class="card" style="padding:14px;text-decoration:none;color:inherit;margin:0;background:var(--surface-2)" href="/ops-stats"><strong>⚡ 运行与 Token 统计</strong><div class="text-xs text-muted" style="margin-top:4px">实时队列任务、AI 消耗与每日运行健康简报</div></a>
        </div>
      </div>

    <?php elseif ($auTab === 'channels'): ?>
      <?php $linktoOn = class_exists('PluginSystem') && PluginSystem::is_enabled('connector-linkto'); ?>
      <!-- 官方标杆插件示范：林可兔 LinkTo（邮件与通知审批插件） -->
      <div class="card" style="margin-bottom:16px;border-left:4px solid var(--accent)">
        <div style="display:flex;align-items:flex-start;justify-content:space-between;gap:12px;flex-wrap:wrap">
          <div>
            <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap">
              <h2 style="margin:0">🧩 官方示范插件 · 林可兔 LinkTo（邮件外联与审批工作台）</h2>
              <span class="badge <?=$linktoOn ? 'badge-green' : 'badge-gray'?>"><?=$linktoOn ? '已启用 · email_outreach & notify_approval' : '未启用（可在插件中心开启）'?></span>
            </div>
            <p class="text-sm text-muted" style="margin:6px 0 0">LinkTo 以官方生态插件形态接入 UserLoop 个性化触达与 Studio 审批流：承接 AI 邮件起草/外联入队、CRM 邮件互动回流、内容带签名预览与移动端一键批准发布。</p>
          </div>
          <div style="display:flex;gap:8px;flex-wrap:wrap">
            <a class="btn btn-primary btn-sm" href="/plugin-admin/connector-linkto">打开 LinkTo 插件台</a>
            <a class="btn btn-ghost btn-sm" href="/ecoflow?tab=ecosystem">EcoFlow 插件生态 →</a>
          </div>
        </div>
      </div>

      <div class="card">
        <h3 style="margin:0 0 12px">✉️ 邮件与短信触达矩阵</h3>
        <div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(230px,1fr));gap:10px">
          <a class="card" style="padding:14px;text-decoration:none;color:inherit;margin:0;background:var(--surface-2)" href="/email"><strong>✉️ 邮件群发与 SMTP</strong><div class="text-xs text-muted" style="margin-top:4px">邮件活动发送、模板管理与发信通道配置</div></a>
          <a class="card" style="padding:14px;text-decoration:none;color:inherit;margin:0;background:var(--surface-2)" href="/newsletter-editor"><strong>📰 Newsletter 编辑器</strong><div class="text-xs text-muted" style="margin-top:4px">Revue 式长文排版、预览与定时投递</div></a>
          <a class="card" style="padding:14px;text-decoration:none;color:inherit;margin:0;background:var(--surface-2)" href="/email-deliverability"><strong>🛡️ 送达率中心</strong><div class="text-xs text-muted" style="margin-top:4px">SPF/DKIM/DMARC 体检、抑制名单、退信监控与收入归因</div></a>
          <a class="card" style="padding:14px;text-decoration:none;color:inherit;margin:0;background:var(--surface-2)" href="/sms"><strong>📱 短信触达</strong><div class="text-xs text-muted" style="margin-top:4px">验证码与关键节点短信通知通道</div></a>
        </div>
      </div>

    <?php elseif ($auTab === 'omnichannel'): ?>
      <div class="card">
        <h2 style="margin:0 0 4px">🌐 微信生态 · 表单线索 · 二维码与社媒全渠道</h2>
        <p class="text-sm text-muted" style="margin:0 0 14px">UserLoop 统一编排微信生态、留资表单、扫码获客与社媒私域触点。</p>
        <div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(230px,1fr));gap:10px">
          <a class="card" style="padding:14px;text-decoration:none;color:inherit;margin:0;background:var(--surface-2)" href="/wechat-mp"><strong>💬 微信公众号</strong><div class="text-xs text-muted" style="margin-top:4px">公众号绑定、菜单、自动回复与粉丝同步</div></a>
          <a class="card" style="padding:14px;text-decoration:none;color:inherit;margin:0;background:var(--surface-2)" href="/wechat-send"><strong>📢 群发 & 私信</strong><div class="text-xs text-muted" style="margin-top:4px">按分群定向群发图文与私信触达</div></a>
          <a class="card" style="padding:14px;text-decoration:none;color:inherit;margin:0;background:var(--surface-2)" href="/wechat-tags"><strong>🏷️ 服务号标签</strong><div class="text-xs text-muted" style="margin-top:4px">微信粉丝标签与 CDP 分群双向同步</div></a>
          <a class="card" style="padding:14px;text-decoration:none;color:inherit;margin:0;background:var(--surface-2)" href="/wechat-messages"><strong>🔔 客服 / 模板消息</strong><div class="text-xs text-muted" style="margin-top:4px">交易/开课/审核实时微信模板消息</div></a>
          <a class="card" style="padding:14px;text-decoration:none;color:inherit;margin:0;background:var(--surface-2)" href="/wecom"><strong>🏢 企业微信</strong><div class="text-xs text-muted" style="margin-top:4px">企微活码、客户群与销售自动跟进</div></a>
          <a class="card" style="padding:14px;text-decoration:none;color:inherit;margin:0;background:var(--surface-2)" href="/forms"><strong>📝 表单与提交记录</strong><div class="text-xs text-muted" style="margin-top:4px">留资预约表单构建与提交明细（/submissions）</div></a>
          <a class="card" style="padding:14px;text-decoration:none;color:inherit;margin:0;background:var(--surface-2)" href="/manage-qr"><strong>📱 二维码 & UTM 生成器</strong><div class="text-xs text-muted" style="margin-top:4px">带参渠道码与标准化 UTM 链接（/utm-builder）</div></a>
          <a class="card" style="padding:14px;text-decoration:none;color:inherit;margin:0;background:var(--surface-2)" href="/social"><strong>🌐 社交媒体账号</strong><div class="text-xs text-muted" style="margin-top:4px">多平台社媒授权与互动管理</div></a>
        </div>
      </div>

    <?php elseif ($auTab !== 'flows'): ?>
      <?php
      userloop_render_workspace([
          'base_url'    => '/automation',
          'tab_param'   => 'tab',
          'tab'         => $auTab,
          'embedded'    => true,
          'render_tabs' => false,
          'render_kpis' => true,
          'post_result' => $ulPostRes,
      ]);
      ?>
    <?php else: ?>

    <div class="of-flow-kpis" style="margin-bottom:16px">
      <a class="of-flow-kpi" href="/automation?tab=identities" style="text-decoration:none;color:inherit"><div class="k-l">实名客户 / 主身份</div><div class="k-v"><?=number_format((int)($ulKpi['id_stats']['identified_users'] ?? 0))?> <span class="k-s">/ <?=number_format((int)$ulKpi['id_stats']['canonical_profiles'])?></span></div></a>
      <a class="of-flow-kpi" href="/automation?tab=loops" style="text-decoration:none;color:inherit"><div class="k-l">Loop 态机 / 有效率</div><div class="k-v"><?=(int)$ulKpi['loop_stats']['total']?> <span class="k-s">· <?=$ulKpi['loop_stats']['verified_rate']?>%</span></div></a>
      <a class="of-flow-kpi" href="/automation?tab=approvals" style="text-decoration:none;color:inherit"><div class="k-l">AI 中风险待审批</div><div class="k-v"><?=$ulKpi['pending_decisions']?></div></a>
      <a class="of-flow-kpi" href="/automation?tab=archive" style="text-decoration:none;color:inherit"><div class="k-l">原报文归档</div><div class="k-v"><?=number_format((int)$ulKpi['raw_stats']['total'])?></div></a>
    </div>

    <?php if (function_exists('automation_flows_stats')): $allStats = automation_flows_stats(); ?>
    <div class="card" style="padding:16px;margin-bottom:16px">
      <h3 style="font-size:14px;font-weight:700;margin-bottom:10px">📊 流程漏斗洞察</h3>
      <table class="lst-table">
        <thead><tr><th>流程</th><th>触发</th><th>状态</th><th>进入</th><th>触达</th><th>各渠道</th><th>失败</th><th>转化</th></tr></thead>
        <tbody>
        <?php if (!$allStats): ?><tr><td colspan="8" class="empty">暂无流程。运行后这里显示每流程的进入/触达/转化漏斗。</td></tr>
        <?php else: foreach ($allStats as $s): ?>
          <tr>
            <td class="c-title"><div class="lst-item"><div class="lst-body"><div class="lst-title"><?=htmlspecialchars($s['name'])?></div><div class="lst-sub mono"><?=htmlspecialchars($s['id'])?></div></div></div></td>
            <td class="text-sm"><?=htmlspecialchars($s['trigger'] ?: '—')?></td>
            <td><span class="st <?=$s['status']==='enabled'?'st-ok':'st-faint'?>"><?=$s['status']==='enabled'?'启用':'停用'?></span></td>
            <td class="text-sm"><b><?=$s['entered']?></b></td>
            <td class="text-sm"><?=$s['sent']?></td>
            <td class="text-xs text-muted">邮<?=$s['channels']['email']?> 企微<?=$s['channels']['wecom']?> 公<?=$s['channels']['wechat']?> 券<?=$s['channels']['coupon']?></td>
            <td class="text-sm"><?=$s['failed']?></td>
            <td class="text-sm" style="color:var(--accent)"><?=$s['conversion']?>%</td>
          </tr>
        <?php endforeach; endif; ?>
        </tbody>
      </table>
      <p class="text-xs text-muted" style="margin-top:8px">基于自动化日志聚合；使用 {flow 变量} 或接入企微/公众号后各渠道触达会显示。</p>
    </div>
    <?php endif; ?>
    <?php if ($message): ?><?=msg('success', $message)?><?php endif; ?>

    <div class="flex items-center gap-4 mb-4">
      <h2 style="margin-bottom:0">自动化流程</h2>
      <a href="/automation?edit=new" class="btn btn-primary btn-sm ml-auto">新建流程</a>
    </div>

    <?php if ($edit): ?>
    <form method="post">
      <?= csrf_field() ?>
      <input type="hidden" name="id" value="<?=htmlspecialchars($edit['id'] ?? '')?>">
      <div class="card">
        <h2><?=empty($edit['id'])?'新建自动化流程':'编辑：'.htmlspecialchars($edit['name'])?></h2>
        <div class="field-row">
          <div class="field"><label>流程名称 <span class="hint">· 必填</span></label><input type="text" name="name" value="<?=htmlspecialchars($edit['name'] ?? '')?>" required placeholder="如：新线索欢迎邮件"></div>
          <div class="field"><label>启用</label><label style="display:flex;align-items:center;gap:6px;margin-top:8px;cursor:pointer"><input type="checkbox" name="enabled" value="1" <?=($edit['enabled']??false)?'checked':''?> style="width:16px;height:16px"> 启用此流程</label></div>
        </div>

        <h3 class="au-h3">触发器 <span class="hint">· 什么事发生时启动这条流程</span></h3>
        <div class="field-row">
          <div class="field"><label>触发类型</label><select name="trigger" onchange="triggerChange(this)">
            <option value="form_submit" <?=($edit['trigger']??'')==='form_submit'?'selected':''?>>表单提交</option>
            <option value="member_register" <?=($edit['trigger']??'')==='member_register'?'selected':''?>>用户注册</option>
            <option value="nps_submit" <?=($edit['trigger']??'')==='nps_submit'?'selected':''?>>NPS 评分</option>
            <option value="page_view" <?=($edit['trigger']??'')==='page_view'?'selected':''?>>页面访问</option>
            <option value="article_view" <?=($edit['trigger']??'')==='article_view'?'selected':''?>>文章浏览</option>
            <option value="element_click" <?=($edit['trigger']??'')==='element_click'?'selected':''?>>元素点击</option>
            <option value="download" <?=($edit['trigger']??'')==='download'?'selected':''?>>资料下载</option>
            <option value="purchase" <?=($edit['trigger']??'')==='purchase'?'selected':''?>>购买成功</option>
            <option value="course_complete" <?=($edit['trigger']??'')==='course_complete'?'selected':''?>>课程学完</option>
            <option value="course_enroll" <?=($edit['trigger']??'')==='course_enroll'?'selected':''?>>课程报名</option>
            <option value="lesson_complete" <?=($edit['trigger']??'')==='lesson_complete'?'selected':''?>>完成课时</option>
            <option value="role_selected" <?=($edit['trigger']??'')==='role_selected'?'selected':''?>>选择角色</option>
            <option value="tool_use" <?=($edit['trigger']??'')==='tool_use'?'selected':''?>>使用工具</option>
            <option value="segment_enter" <?=($edit['trigger']??'')==='segment_enter'?'selected':''?>>进入分群</option>
            <option value="segment_exit" <?=($edit['trigger']??'')==='segment_exit'?'selected':''?>>退出分群</option>
          </select></div>
          <div class="field" id="formSelBox" style="display:<?=($edit['trigger']??'')==='form_submit'?'block':'none'?>">
            <label>指定表单 <span class="hint">· 留空=全部</span></label>
            <select name="form_slug"><option value="">全部表单</option><?php foreach ($forms as $f): ?><option value="<?=htmlspecialchars($f['slug'])?>" <?=($edit['form_slug']??'')===$f['slug']?'selected':''?>><?=htmlspecialchars($f['title'])?></option><?php endforeach; ?></select>
          </div>
          <div class="field" id="npsBox" style="display:<?=($edit['trigger']??'')==='nps_submit'?'block':'none'?>">
            <label>评分阈值 <span class="hint">· 高于此分触发</span></label>
            <input type="number" name="nps_threshold" value="<?=htmlspecialchars($edit['nps_threshold'] ?? 7)?>" min="0" max="10">
          </div>
          <div class="field" id="behavMatchBox" style="display:<?=in_array($edit['trigger']??'', $behavList)?'block':'none'?>">
            <label>匹配字段 <span class="hint">· page/label/course_id/amount</span></label>
            <input type="text" name="match_field" value="<?=htmlspecialchars($edit['match_field'] ?? '')?>" placeholder="如 page / label" style="width:140px">
          </div>
          <div class="field" id="behavValBox" style="display:<?=in_array($edit['trigger']??'', $behavList)?'block':'none'?>">
            <label>匹配值 <span class="hint">· 留空=全部</span></label>
            <input type="text" name="match_value" value="<?=htmlspecialchars($edit['match_value'] ?? '')?>" placeholder="包含此值即触发" style="width:160px">
          </div>
          <div class="field" id="behavPropsBox" style="display:<?=in_array($edit['trigger']??'', $behavList)?'block':'none'?>">
            <label>属性条件 <span class="hint">· key=value,逗号分隔</span></label>
            <input type="text" name="match_props" value="<?=htmlspecialchars($edit['match_props'] ?? '')?>" placeholder="如 amount>100 或 plan=pro" style="width:180px">
          </div>
        </div>

        <h3 class="au-h3">动作步骤 <span class="hint">· 按顺序执行，每一步只填该动作需要的字段</span></h3>
        <div id="stepList" class="au-steps"></div>
        <script>var AU_STEPS = <?=json_encode(array_values($edit['steps'] ?? []), JSON_UNESCAPED_UNICODE|JSON_HEX_TAG|JSON_HEX_AMP)?>;</script>
        <button type="button" class="btn btn-ghost btn-sm" onclick="addStep()">+ 添加步骤</button>
        <div style="margin-top:12px"><button type="submit" name="save" class="btn btn-primary">保存流程</button>
        <a href="/automation" class="btn btn-ghost">取消</a></div>
      </div>
    </form>

    <?php else: ?>
    <!-- 常用预设模板 -->
    <div class="card" style="margin-bottom:16px">
      <h2 style="margin-bottom:4px">⚡ 常用模板</h2>
      <p class="hint" style="margin-bottom:14px">覆盖 80% 营销场景的成熟流程，一键创建后按你的文案微调即可。创建后默认停用，确认无误再启用。</p>
      <div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(260px,1fr));gap:12px">
        <?php foreach ($FLOW_PRESETS as $pid => $p): ?>
        <div style="border:1px solid var(--border);border-radius:14px;padding:14px 16px;background:var(--surface);transition:all .18s" onmouseover="this.style.borderColor='var(--accent)'" onmouseout="this.style.borderColor='var(--border)'">
          <div style="font-size:14px;font-weight:700;margin-bottom:5px"><?=$p['icon']?> <?=htmlspecialchars($p['name'])?></div>
          <div class="hint" style="font-size:12px;line-height:1.6;min-height:38px"><?=htmlspecialchars($p['desc'])?></div>
          <div style="display:flex;align-items:center;gap:8px;margin-top:10px">
            <span class="hint" style="font-size:11px"><?=count($p['flow']['steps'])?> 步</span>
            <a href="?preset=<?=$pid?>&csrf_token=<?=csrf_token()?>" class="btn btn-primary btn-sm" style="margin-left:auto" data-confirm="从模板创建「<?=htmlspecialchars($p['name'])?>」？">一键创建 →</a>
          </div>
        </div>
        <?php endforeach; ?>
      </div>
    </div>

    <div class="card" style="padding:0;overflow:auto">
      <table>
        <thead><tr><th>流程</th><th>触发器</th><th>步骤</th><th>状态</th><th class="actions">操作</th></tr></thead>
        <tbody>
          <?php if (empty($flows)): ?><tr><td colspan="5"><div class="of-empty" style="border:0;margin:0">还没有自动化流程。<a href="/automation?edit=new">新建第一条</a>：比如「表单提交 → 发欢迎邮件 → 3 天后再发一封」</div></td></tr><?php endif; ?>
          <?php foreach ($flows as $f): ?>
          <tr>
            <td><strong><?=htmlspecialchars($f['name'])?></strong></td>
            <td class="text-sm text-muted"><?=$triggerLabels[$f['trigger']] ?? $f['trigger']?></td>
            <td class="text-sm text-muted"><?php $__names=['send_email'=>'邮件','delay'=>'延迟','notify'=>'通知','inbox'=>'站内信','add_tag'=>'标签','award_points'=>'积分','send_coupon'=>'优惠券','send_wecom'=>'企业微信','send_wechat'=>'公众号','connection_action'=>'连接动作']; echo htmlspecialchars(implode(' → ', array_map(fn($st)=>$__names[$st['action']??'']??($st['action']??'?'), $f['steps'] ?? []))) ?: '—'; ?></td>
            <td><span class="badge <?=($f['enabled']??false)?'badge-green':'badge-gray'?>"><?=($f['enabled']??false)?'运行中':'已停用'?></span></td>
            <td style="white-space:nowrap">
              <a href="?toggle=<?=urlencode($f['id'])?>" class="btn btn-ghost btn-sm"><?=($f['enabled']??false)?'停用':'启用'?></a>
              <a href="/automation?edit=<?=urlencode($f['id'])?>" class="btn btn-ghost btn-sm">编辑</a>
              <a href="?delete=<?=urlencode($f['id'])?>" class="btn btn-danger btn-sm" data-confirm="确认删除?">删除</a>
            </td>
          </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>

    <!-- 运行日志 -->
    <div class="card" style="padding:0;overflow:auto;margin-top:16px">
      <h2 style="padding:20px 20px 0">运行日志</h2>
      <table>
        <thead><tr><th>时间</th><th>流程</th><th>级别</th><th>详情</th></tr></thead>
        <tbody>
          <?php if (empty($log)): ?><tr><td colspan="4" class="empty">暂无日志</td></tr><?php endif; ?>
          <?php foreach (array_slice($log,0,20) as $l): ?>
          <tr>
            <td class="text-sm text-muted"><?=htmlspecialchars($l['time']??'')?></td>
            <td class="text-sm text-muted"><?=htmlspecialchars($l['flow']??'')?></td>
            <td><span class="badge <?=(($l['level']??'')==='error') ? 'badge-red' : (($l['level']??'')==='info' ? 'badge-gray' : 'badge-green')?>"><?=htmlspecialchars($l['level']??'')?></span></td>
            <td class="text-sm"><?=htmlspecialchars($l['message']??'')?></td>
          </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <?php endif; ?>
    <?php endif; ?>
  </div>
</div>
<script>
function triggerChange(sel) {
  var v = sel.value;
  document.getElementById('formSelBox').style.display = v === 'form_submit' ? 'block' : 'none';
  document.getElementById('npsBox').style.display = v === 'nps_submit' ? 'block' : 'none';
  var isBehav = $behavList.indexOf(v) >= 0;
  var disp = isBehav ? 'block' : 'none';
  document.getElementById('behavMatchBox').style.display = disp;
  document.getElementById('behavValBox').style.display = disp;
  document.getElementById('behavPropsBox').style.display = disp;
}
var AU_ACTIONS = {
  send_email:   {label:'发送邮件', fields:['subject','content','mail_id']},
  delay:        {label:'延迟',     fields:['delay']},
  notify:       {label:'通知',     fields:['title','content','link']},
  inbox:        {label:'站内信',   fields:['title','content','link']},
  add_tag:      {label:'打标签',   fields:['tag']},
  award_points: {label:'加积分',   fields:['points']},
  send_coupon:  {label:'发优惠券', fields:['coupon_name','coupon_type','coupon_value','coupon_min']},
  send_wecom:   {label:'企业微信', fields:['content','title','url','mode']},
  send_wechat:  {label:'公众号/服务号', fields:['content','title','url','template_id','tag_id','mode']},
  connection_action: {label:'连接动作（外部服务）', fields:['action_id']},
  update_lead:  {label:'更新 CRM 线索', fields:['params']},
  create_task:  {label:'创建待办任务', fields:['params']},
  add_segment:  {label:'加入分群',     fields:['params']},
  remove_segment:{label:'移出分群',    fields:['params']},
  publish_content:{label:'发布内容',   fields:['params']},
};
// 开放能力：可用的连接动作（连接名 · 动作名）
var AU_CONN_ACTIONS = <?php require_once __DIR__ . '/../lib/ConnectionActions.php'; echo json_encode(action_options(), JSON_UNESCAPED_UNICODE); ?>;
function esc(t){return String(t==null?'':t).replace(/[&<>"]/g,function(c){return{'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c]})}
function stepHTML(st, i) {
  st = st || {}; var act = st.action || 'send_email';
  var opts = Object.keys(AU_ACTIONS).map(function(k){return '<option value="'+k+'"'+(k===act?' selected':'')+'>'+AU_ACTIONS[k].label+'</option>'}).join('');
  return '<div class="au-step" data-action="'+act+'">' +
    '<div class="au-step-head"><span class="au-n">'+(i+1)+'</span>' +
      '<select name="step_action[]" class="au-act" onchange="stepAction(this)">'+opts+'</select>' +
      '<span class="au-step-sum"></span>' +
      '<span class="au-step-tools"><button type="button" class="ib" title="上移" onclick="stepMove(this,-1)"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="m18 15-6-6-6 6"/></svg></button><button type="button" class="ib" title="下移" onclick="stepMove(this,1)"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="m6 9 6 6 6-6"/></svg></button><button type="button" class="ib danger" title="删除此步" onclick="this.closest(\'.au-step\').remove();stepRenumber()"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M18 6 6 18M6 6l12 12"/></svg></button></span>' +
    '</div>' +
    '<div class="au-fields">' +
      '<label class="au-f" data-f="subject"><span>邮件主题</span><input type="text" name="step_subject[]" value="'+esc(st.subject)+'" placeholder="如：欢迎加入 OpenFlow"></label>' +
      '<label class="au-f" data-f="mail_id"><span>Mautic 邮件 ID <em>可选，填了就发 Mautic 模板</em></span><input type="text" name="step_mail_id[]" value="'+esc(st.mautic_email_id)+'" placeholder="如 12"></label>' +
      '<label class="au-f" data-f="delay"><span>等待</span><span class="au-inline"><input type="number" name="step_delay[]" value="'+esc(st.delay_minutes==null?60:st.delay_minutes)+'" min="0"><em>分钟后执行下一步</em></span></label>' +
      '<label class="au-f" data-f="title"><span>标题</span><input type="text" name="step_title[]" value="'+esc(st.title)+'" placeholder="通知 / 站内信标题"></label>' +
      '<label class="au-f" data-f="link"><span>链接 <em>可选</em></span><input type="text" name="step_link[]" value="'+esc(st.link)+'" placeholder="https:// 或 /path"></label>' +
      '<label class="au-f wide" data-f="content"><span>内容 <em>支持 {name} {email} {company}；{recommend} 自动插入个性化推荐</em></span><textarea name="step_content[]" rows="3">'+esc(st.content)+'</textarea></label>' +
      '<label class="au-f" data-f="tag"><span>标签名</span><input type="text" name="step_tag[]" value="'+esc(st.tag)+'" placeholder="如 vip-candidate"></label>' +
      '<label class="au-f" data-f="points"><span>积分</span><span class="au-inline"><input type="number" name="step_points[]" value="'+esc(st.points==null?0:st.points)+'"><em>分</em></span></label>' +
      '<label class="au-f" data-f="coupon_name"><span>券名</span><input type="text" name="step_coupon_name[]" value="'+esc(st.coupon_name)+'" placeholder="如 新人立减 20"></label>' +
      '<label class="au-f" data-f="coupon_type"><span>类型</span><select name="step_coupon_type[]"><option value="fixed"'+((st.coupon_type||'fixed')==='fixed'?' selected':'')+'>满减 ¥</option><option value="percent"'+(st.coupon_type==='percent'?' selected':'')+'>折扣 %</option></select></label>' +
      '<label class="au-f" data-f="coupon_value"><span>面值</span><input type="number" name="step_coupon_value[]" value="'+esc(st.coupon_value==null?0:st.coupon_value)+'"></label>' +
      '<label class="au-f" data-f="coupon_min"><span>满额门槛</span><input type="number" name="step_coupon_min[]" value="'+esc(st.coupon_min==null?0:st.coupon_min)+'"></label>' +
      // 线A：企业微信 / 公众号 触达动作字段（复用已通 API）
      '<label class="au-f" data-f="mode"><span>触达方式</span><select name="step_mode[]">' +
        '<option value="text"'+((st.mode||'text')==='text'?' selected':'')+'>企业微信-文本</option>' +
        '<option value="news"'+(st.mode==='news'?' selected':'')+'>企业微信-图文</option>' +
        '<option value="textcard"'+(st.mode==='textcard'?' selected':'')+'>企业微信-文本卡片</option>' +
        '<option value="template"'+(st.mode==='template'?' selected':'')+'>公众号-模板消息</option>' +
        '<option value="kf"'+(st.mode==='kf'?' selected':'')+'>公众号-客服消息</option>' +
        '<option value="mass_tag"'+(st.mode==='mass_tag'?' selected':'')+'>公众号-按标签群发</option>' +
      '</select></label>' +
      '<label class="au-f" data-f="title"><span>标题<em>图文/卡片</em></span><input type="text" name="step_title[]" value="'+esc(st.title)+'"></label>' +
      '<label class="au-f" data-f="url"><span>链接 <em>可选</em></span><input type="text" name="step_url[]" value="'+esc(st.url)+'" placeholder="https:// 或 /path"></label>' +
      '<label class="au-f" data-f="template_id"><span>模板ID<em>公众号模板消息</em></span><input type="text" name="step_template_id[]" value="'+esc(st.template_id)+'" placeholder="TM/模板ID"></label>' +
      '<label class="au-f" data-f="tag_id"><span>标签ID<em>群发</em></span><input type="number" name="step_tag_id[]" value="'+esc(st.tag_id==null?0:st.tag_id)+'"></label>' +
      '<label class="au-f wide" data-f="content"><span>内容 <em>支持 {name} {email} 等变量</em></span><textarea name="step_content[]" rows="3">'+esc(st.content)+'</textarea></label>' +
      '<label class="au-f wide" data-f="action_id"><span>连接动作 <em>在「连接」里定义；事件字段会代入动作模板</em></span><select name="step_action_id[]">' +
        '<option value="">请选择…</option>' + Object.keys(AU_CONN_ACTIONS).map(function(k){ return '<option value="'+esc(k)+'"'+((st.action_id||'')===k?' selected':'')+'>'+esc(AU_CONN_ACTIONS[k])+'</option>'; }).join('') +
        (Object.keys(AU_CONN_ACTIONS).length ? '' : '<option value="" disabled>还没有启用的连接动作，先到「连接」里建一个</option>') +
      '</select></label>' +
      '<label class="au-f wide" data-f="params"><span>参数(JSON) <em>update_lead:{stage,value,owner,source,followup} · create_task:{title,assignee,priority} · add/remove_segment:{segment_id} · publish_content:{article_id}</em></span><textarea name="step_params[]" rows="2">'+esc(st.params?JSON.stringify(st.params):'')+'</textarea></label>' +
    '</div></div>';
}
function stepAction(sel) { var row = sel.closest('.au-step'); row.dataset.action = sel.value; stepSummary(row); }
function stepSummary(row) {
  var a = row.dataset.action, s = '';
  var v = function(n){ var el = row.querySelector('[name="'+n+'[]"]'); return el ? el.value : ''; };
  if (a === 'send_email') s = v('step_subject') || '（未填主题）';
  else if (a === 'delay') s = '等 ' + v('step_delay') + ' 分钟';
  else if (a === 'notify' || a === 'inbox') s = v('step_title') || '（未填标题）';
  else if (a === 'add_tag') s = v('step_tag') ? '#' + v('step_tag') : '（未填标签）';
  else if (a === 'award_points') s = '+' + v('step_points') + ' 分';
  else if (a === 'send_coupon') s = (v('step_coupon_name') || '券') + ' · ' + (v('step_coupon_type') === 'percent' ? v('step_coupon_value') + '%' : '¥' + v('step_coupon_value'));
  else if (a === 'connection_action') s = AU_CONN_ACTIONS[v('step_action_id')] || '未选择动作';
  else if (['update_lead', 'create_task', 'add_segment', 'remove_segment', 'publish_content'].indexOf(a) >= 0) s = (AU_ACTIONS[a] ? AU_ACTIONS[a].label : a) + (v('step_params') ? ' · ' + v('step_params').slice(0, 40) : '');
  row.querySelector('.au-step-sum').textContent = s;
}
function stepRenumber() { document.querySelectorAll('#stepList .au-step').forEach(function (r, i) { r.querySelector('.au-n').textContent = i + 1; }); }
function stepMove(btn, dir) { var r = btn.closest('.au-step'), p = r.parentNode; var t = dir < 0 ? r.previousElementSibling : r.nextElementSibling; if (!t) return; dir < 0 ? p.insertBefore(r, t) : p.insertBefore(t, r); stepRenumber(); }
function addStep(st) {
  var list = document.getElementById('stepList'), d = document.createElement('div');
  d.innerHTML = stepHTML(st, list.children.length); var row = d.firstChild; list.appendChild(row); stepSummary(row);
  if (!st) { row.querySelector('.au-act').focus(); row.scrollIntoView({ block: 'nearest', behavior: 'smooth' }); }
}
if (document.getElementById('stepList')) {
  (window.AU_STEPS || []).forEach(function (st) { addStep(st); });
  document.getElementById('stepList').addEventListener('input', function (e) { var r = e.target.closest('.au-step'); if (r) stepSummary(r); });
}
</script>
<?php admin_footer(); ?>
