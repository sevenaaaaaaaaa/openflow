<?php
/**
 * 触级 UserLoop · 增长 Loop 中心（自动化流程 / 触达渠道 / 旧工具收进「更多工具」）
 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/../lib/AutomationSystem.php';
require_once __DIR__ . '/../lib/UserLoopWorkspace.php';
require_once __DIR__ . '/../lib/UserLoopInsights.php';
require_once __DIR__ . '/../lib/UserLoopEngine.php';
require_login();
require_workspace('automation');

$auAllowed = ['loop', 'flows', 'journey', 'loops', 'scoring', 'approvals', 'identities', 'ab', 'archive', 'cro', 'channels', 'omnichannel', 'config'];
$auCoreTabs = ['loop', 'flows', 'journey', 'loops', 'scoring', 'approvals', 'identities', 'ab', 'archive', 'cro', 'config'];
$auChannelTabs = ['channels', 'omnichannel'];
$auCanCore = has_perm('settings') || has_perm('automation');
$auCanChannels = has_perm('settings') || has_any_perm(['automation', 'email', 'wechat-mp', 'forms', 'social']);
$auTabAllowed = static function (string $tk) use ($auCoreTabs, $auChannelTabs, $auCanCore, $auCanChannels): bool {
    if (in_array($tk, $auChannelTabs, true)) return $auCanChannels;
    return in_array($tk, $auCoreTabs, true) && $auCanCore;
};
$auTab = (string)($_GET['tab'] ?? 'loop');
if (!in_array($auTab, $auAllowed, true)) $auTab = 'loop';
if (isset($_GET['edit'])) $auTab = 'flows';
if ($auTab === 'omnichannel') $auTab = 'channels';
if (!$auTabAllowed($auTab)) {
    $auTab = $auCanCore ? 'loop' : ($auCanChannels ? 'channels' : 'loop');
}

$ulPostRes = userloop_handle_post();
$ulKpi = userloop_kpi_summary();

$aiDraft = null;

// ── 增长 Loop 中心：表单动作（CSRF + PRG）──
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['ulo_action'])) {
    csrf_verify();
    if (!$auCanCore) require_any_perm(['automation', 'settings'], 'automation');
    $uloAct = (string)$_POST['ulo_action'];
    $uloOperator = (string)($_SESSION['admin_user'] ?? 'admin');
    if ($uloOperator === '') $uloOperator = 'admin';
    $back = '/automation';

    if ($uloAct === 'refresh_insights') {
        $fresh = ulo_insights_refresh(true);
        $total = count(ulo_insights_all(true, false));
        flash('success', '已重新汇总洞察：' . count($fresh) . ' 条基础洞察，共 ' . $total . ' 条（含 Loop 回验）');
        header('Location: ' . $back . '#insights');
        exit;
    }

    if ($uloAct === 'ai_draft') {
        $aiDraft = ulo_draft_from_text(trim((string)($_POST['ulo_prompt'] ?? '')), $uloOperator);
        $auTab = 'loop';
    } elseif ($uloAct === 'quick_loop') {
        $insightId = trim((string)($_POST['insight_id'] ?? ''));
        $created = ulo_loop_create([
            'insight_id' => $insightId,
            'source'     => 'insight',
            'auto_scale' => !empty($_POST['auto_scale']),
        ], $uloOperator);
        if (empty($created['ok'])) {
            flash('error', '建 Loop 失败：' . (string)($created['error'] ?? 'unknown'));
            header('Location: ' . $back . '#insights');
            exit;
        }
        $loopId = (string)($created['loop']['id'] ?? '');
        $run = ulo_loop_run_round($loopId, ['operator' => $uloOperator]);
        if (!empty($run['ok'])) {
            $round = (array)($run['round'] ?? []);
            flash('success', '已用洞察创建 Loop 并跑完第 1 轮：触达 ' . (int)($round['touched_count'] ?? 0) . ' 人，进入回验倒计时');
        } else {
            flash('warning', 'Loop 已创建，但第一轮未执行：' . (string)($run['message'] ?? $run['error'] ?? ''));
        }
        header('Location: ' . $back . '#loops');
        exit;
    } elseif ($uloAct === 'create_loop') {
        $audType = (string)($_POST['audience_type'] ?? 'all');
        $insightId = trim((string)($_POST['insight_id'] ?? ''));
        $source = trim((string)($_POST['source'] ?? 'manual'));
        if (!in_array($source, ['manual', 'ai', 'mcp', 'insight'], true)) $source = 'manual';
        $audience = [];
        if ($audType === 'insight') {
            if ($insightId === '') {
                flash('error', '请选择一条洞察，或改用其他人群类型');
                header('Location: ' . $back . '#create-loop');
                exit;
            }
            $source = 'insight';
        } else {
            $audience = match ($audType) {
                'tag'                => ['type' => 'tag', 'tag' => trim((string)($_POST['audience_tag'] ?? ''))],
                'segment'            => ['type' => 'segment', 'id' => trim((string)($_POST['audience_segment_id'] ?? ''))],
                'lifecycle'          => ['type' => 'lifecycle', 'stage' => trim((string)($_POST['audience_stage'] ?? ''))],
                'dormant'            => ['type' => 'dormant', 'days' => (int)($_POST['audience_days'] ?? 30)],
                'active'             => ['type' => 'active', 'days' => (int)($_POST['audience_days'] ?? 14)],
                'active_unpurchased' => ['type' => 'active_unpurchased', 'days' => (int)($_POST['audience_days'] ?? 14)],
                'new'                => ['type' => 'new', 'days' => (int)($_POST['audience_days'] ?? 7)],
                'nl'                 => ['type' => 'nl', 'query' => trim((string)($_POST['audience_query'] ?? ''))],
                'purchased', 'unpurchased', 'all' => ['type' => $audType],
                default              => ['type' => 'all'],
            };
        }
        $actionType = (string)($_POST['action_type'] ?? 'send_email');
        $subject = trim((string)($_POST['action_subject'] ?? ''));
        $body = trim((string)($_POST['action_body'] ?? ''));
        $action = match ($actionType) {
            'send_coupon' => [
                'type'    => 'send_coupon',
                'kind'    => (string)($_POST['coupon_kind'] ?? 'percent') === 'fixed' ? 'fixed' : 'percent',
                'value'   => (float)($_POST['coupon_value'] ?? 10),
                'subject' => $subject,
                'body'    => $body,
            ],
            'add_tag' => ['type' => 'add_tag', 'tag' => trim((string)($_POST['action_tag'] ?? ''))],
            'notify'  => ['type' => 'notify', 'title' => $subject !== '' ? $subject : 'UserLoop 提醒', 'body' => $body],
            default   => ['type' => 'send_email', 'subject' => $subject, 'body' => $body],
        };
        $created = ulo_loop_create([
            'insight_id'  => $audType === 'insight' ? $insightId : '',
            'name'        => trim((string)($_POST['loop_name'] ?? '')),
            'source'      => $source,
            'audience'    => $audience,
            'action'      => $action,
            'goal_event'  => trim((string)($_POST['goal_event'] ?? 'purchase')),
            'window_days' => (int)($_POST['window_days'] ?? 7),
            'auto_scale'  => !empty($_POST['auto_scale']),
            'max_rounds'  => (int)($_POST['max_rounds'] ?? 5),
        ], $uloOperator);
        if (empty($created['ok'])) {
            flash('error', '创建 Loop 失败：' . (string)($created['error'] ?? 'unknown'));
            header('Location: ' . $back . '#create-loop');
            exit;
        }
        $loopId = (string)($created['loop']['id'] ?? '');
        if (!empty($_POST['run_now'])) {
            $run = ulo_loop_run_round($loopId, ['operator' => $uloOperator]);
            if (!empty($run['ok'])) {
                $round = (array)($run['round'] ?? []);
                flash('success', 'Loop 已创建并跑完第 1 轮：触达 ' . (int)($round['touched_count'] ?? 0) . ' 人，进入回验倒计时');
            } else {
                flash('warning', 'Loop 已创建，但第一轮未执行：' . (string)($run['message'] ?? $run['error'] ?? ''));
            }
        } else {
            flash('success', 'Loop 已创建（人群约 ' . (int)($created['audience_preview'] ?? 0) . ' 人），点「跑一轮」开始');
        }
        header('Location: ' . $back . '#loops');
        exit;
    } elseif (in_array($uloAct, ['run_round', 'scale_loop', 'verify_round', 'toggle_loop', 'archive_loop'], true)) {
        $loopId = trim((string)($_POST['loop_id'] ?? ''));
        $roundId = trim((string)($_POST['round_id'] ?? ''));
        $res = ['ok' => false, 'error' => 'loop_not_found', 'message' => 'Loop 不存在'];
        if ($uloAct === 'run_round') {
            $res = ulo_loop_run_round($loopId, ['operator' => $uloOperator]);
        } elseif ($uloAct === 'scale_loop') {
            $res = ulo_loop_scale($loopId, ['operator' => $uloOperator]);
        } elseif ($uloAct === 'verify_round') {
            $round = ulo_loop_round($roundId);
            if (!$round || ($loopId !== '' && (string)$round['loop_id'] !== $loopId)) {
                $res = ['ok' => false, 'error' => 'round_not_found', 'message' => '回验轮次不存在'];
            } else {
                $res = ulo_loop_verify($roundId, null, true);
            }
        } elseif ($uloAct === 'toggle_loop') {
            $lp = ulo_loop_get($loopId);
            if ($lp) {
                $res = ['ok' => ulo_loop_set_status($loopId, ($lp['status'] ?? '') === 'active' ? 'paused' : 'active')];
            }
        } elseif ($uloAct === 'archive_loop') {
            $res = ['ok' => ulo_loop_set_status($loopId, 'archived')];
        }
        if (!empty($res['ok'])) {
            if ($uloAct === 'run_round' || $uloAct === 'scale_loop') {
                $touched = (int)($res['round']['touched_count'] ?? 0);
                flash('success', ($uloAct === 'scale_loop' ? '已放量跑出新一轮' : '已跑一轮') . '：触达 ' . $touched . ' 人，等待回验');
            } elseif ($uloAct === 'verify_round') {
                $v = (string)($res['verdict'] ?? ($res['round']['status'] ?? ''));
                $map = ['effective' => '有效', 'ineffective' => '未达预期', 'verifying' => '仍在验证中', 'failed' => '失败'];
                $note = (string)($res['note'] ?? '');
                flash($v === 'effective' ? 'success' : 'warning', '回验结果：' . ($map[$v] ?? $v) . ($note !== '' ? ' — ' . $note : ''));
            } else {
                flash('success', 'Loop 状态已更新');
            }
        } else {
            flash('error', (string)($res['message'] ?? $res['error'] ?? '操作失败'));
        }
        header('Location: ' . $back . '#loops');
        exit;
    }
}

$flows = automation_get();
$forms = json_read(DATA_DIR . '/forms/index.json');
$message = '';

// 保存流程
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save'])) {
    csrf_verify();
    if (!$auCanCore) require_any_perm(['automation', 'settings'], 'automation');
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
    header('Location: /automation?tab=flows');
    exit;
}

// 删除/切换
if (isset($_GET['delete'])) {
    if (!$auCanCore) require_any_perm(['automation', 'settings'], 'automation');
    $flows = array_values(array_filter($flows, fn($f) => $f['id'] !== $_GET['delete']));
    automation_save($flows);
    flash('success', '流程已删除');
    header('Location: /automation?tab=flows');
    exit;
}
if (isset($_GET['toggle'])) {
    if (!$auCanCore) require_any_perm(['automation', 'settings'], 'automation');
    foreach ($flows as &$f) if ($f['id'] === $_GET['toggle']) $f['enabled'] = !($f['enabled'] ?? false);
    unset($f);
    automation_save($flows);
    header('Location: /automation?tab=flows');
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
    if (!$auCanCore) require_any_perm(['automation', 'settings'], 'automation');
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

// ── 增长 Loop 中心数据 ──
$uloInsights = [];
$uloStats = ['total' => 0, 'active' => 0, 'paused' => 0, 'touched' => 0, 'converted' => 0, 'effective_rounds' => 0, 'ineffective_rounds' => 0, 'verifying_rounds' => 0, 'total_rounds' => 0];
$uloLoops = [];
$uloRoundsByLoop = [];
$uloStoreUpdated = 0;
$uloSegments = [];
$uloTagOptions = [];
$uloPrefill = null;

if ($auTab === 'loop') {
    $uloInsights = ulo_insights_all(true, true);
    $uloStore = ulo_store_read();
    $uloStoreUpdated = (int)($uloStore['updated_at'] ?? 0);
    $uloStats = ulo_loop_stats();
    $uloLoops = ulo_loop_list(null, 50);
    foreach ($uloLoops as $lp) {
        $uloRoundsByLoop[(string)$lp['id']] = ulo_loop_rounds((string)$lp['id'], 5);
    }
    $uloSegments = ulo_segments();
    $tagCounts = [];
    foreach ($uloInsights as $ins) {
        if (($ins['kind'] ?? '') === 'tag' && !empty($ins['audience']['tag'])) {
            $tagCounts[(string)$ins['audience']['tag']] = true;
        }
    }
    $uloTagOptions = array_keys($tagCounts);

    $fromInsightId = trim((string)($_GET['from'] ?? ''));
    if ($fromInsightId !== '') {
        $fi = ulo_insight_by_id($fromInsightId);
        if ($fi) {
            $fa = (array)($fi['audience'] ?? []);
            $fact = (array)($fi['action'] ?? []);
            $uloPrefill = [
                'insight_id'          => (string)$fi['id'],
                'insight_title'       => (string)($fi['title'] ?? ''),
                'name'                => (string)($fi['title'] ?? ''),
                'audience_type'       => 'insight',
                'audience_tag'        => (string)($fa['tag'] ?? ''),
                'audience_segment_id' => (string)($fa['id'] ?? ''),
                'audience_stage'      => (string)($fa['stage'] ?? ''),
                'audience_days'       => (int)($fa['days'] ?? 30),
                'audience_query'      => (string)($fa['query'] ?? ''),
                'action_type'         => (string)($fact['type'] ?? 'send_email'),
                'action_subject'      => (string)($fact['subject'] ?? ($fact['title'] ?? '')),
                'action_body'         => (string)($fact['body'] ?? ''),
                'coupon_kind'         => (string)($fact['kind'] ?? 'percent'),
                'coupon_value'        => (float)($fact['value'] ?? 10),
                'action_tag'          => (string)($fact['tag'] ?? ''),
                'goal_event'          => (string)($fi['goal_event'] ?? 'purchase'),
                'window_days'         => (int)($fi['window_days'] ?? 7),
                'auto_scale'          => 1,
                'max_rounds'          => 5,
                'source'              => 'insight',
                'explanation'         => '来自洞察「' . (string)($fi['title'] ?? '') . '」，可直接创建或在下方向微调动作文案。',
                'audience_label'      => (string)($fi['audience_label'] ?? ''),
                'action_label'        => (string)($fi['action_label'] ?? ''),
            ];
        }
    }
    if (is_array($aiDraft) && !empty($aiDraft['ok']) && is_array($aiDraft['draft'] ?? null)) {
        $d = $aiDraft['draft'];
        $da = ulo_normalize_audience((array)($d['audience'] ?? []));
        if ($da === []) $da = ['type' => 'all'];
        $dact = ulo_normalize_action((array)($d['action'] ?? []));
        if ($dact === []) $dact = ['type' => 'send_email'];
        $dtype = (string)($da['type'] ?? 'all');
        $uloPrefill = [
            'insight_id'          => '',
            'insight_title'       => '',
            'name'                => (string)($d['name'] ?? ''),
            'audience_type'       => in_array($dtype, ['all','tag','segment','lifecycle','dormant','active','active_unpurchased','new','purchased','unpurchased','nl'], true) ? $dtype : 'all',
            'audience_tag'        => (string)($da['tag'] ?? ''),
            'audience_segment_id' => (string)($da['id'] ?? ''),
            'audience_stage'      => (string)($da['stage'] ?? ''),
            'audience_days'       => (int)($da['days'] ?? 30),
            'audience_query'      => (string)($da['query'] ?? ''),
            'action_type'         => (string)($dact['type'] ?? 'send_email'),
            'action_subject'      => (string)($dact['subject'] ?? ($dact['title'] ?? '')),
            'action_body'         => (string)($dact['body'] ?? ''),
            'coupon_kind'         => (string)($dact['kind'] ?? 'percent'),
            'coupon_value'        => (float)($dact['value'] ?? 10),
            'action_tag'          => (string)($dact['tag'] ?? ''),
            'goal_event'          => (string)($d['goal_event'] ?? 'purchase'),
            'window_days'         => (int)($d['window_days'] ?? 7),
            'auto_scale'          => 1,
            'max_rounds'          => 5,
            'source'              => (string)($d['source'] ?? 'rules') === 'ai' ? 'ai' : 'manual',
            'explanation'         => (string)($aiDraft['explanation'] ?? ''),
            'audience_label'      => ulo_audience_label($da),
            'action_label'        => ulo_action_label($dact),
        ];
    }
}

$pf = array_merge([
    'insight_id'          => '',
    'insight_title'       => '',
    'name'                => '',
    'audience_type'       => 'all',
    'audience_tag'        => '',
    'audience_segment_id' => '',
    'audience_stage'      => 'active',
    'audience_days'       => 30,
    'audience_query'      => '',
    'action_type'         => 'send_email',
    'action_subject'      => '',
    'action_body'         => '',
    'coupon_kind'         => 'percent',
    'coupon_value'        => 10,
    'action_tag'          => '',
    'goal_event'          => 'purchase',
    'window_days'         => 7,
    'auto_scale'          => 1,
    'max_rounds'          => 5,
    'source'              => 'manual',
    'explanation'         => '',
    'audience_label'      => '',
    'action_label'        => '',
], is_array($uloPrefill) ? $uloPrefill : []);
if (!in_array((string)$pf['audience_type'], ['all','tag','segment','lifecycle','dormant','active','active_unpurchased','new','purchased','unpurchased','nl','insight'], true)) {
    $pf['audience_type'] = 'all';
}
if (!in_array((string)$pf['action_type'], ['send_email','send_coupon','add_tag','notify'], true)) {
    $pf['action_type'] = 'send_email';
}
if (!in_array((string)$pf['goal_event'], ['purchase','form_submit','activation','page_view','signup'], true)) {
    $pf['goal_event'] = 'purchase';
}

$insBaseCount = 0;
$insCdpCount = 0;
$insSegCount = 0;
$insTagCount = 0;
$insLoopCount = 0;
foreach ($uloInsights as $ins) {
    $k = (string)($ins['kind'] ?? '');
    if ($k === 'loop') $insLoopCount++;
    else {
        $insBaseCount++;
        if ($k === 'cdp') $insCdpCount++;
        elseif ($k === 'segment') $insSegCount++;
        elseif ($k === 'tag') $insTagCount++;
    }
}
$kindLabels = ['cdp' => 'CDP 结论', 'segment' => 'inFlow 分群', 'tag' => 'inFlow 标签', 'loop' => 'Loop 回验'];
$sevLabels = ['high' => '高优先', 'medium' => '中优先', 'low' => '低优先'];
$loopStatusLabels = ['active' => '运行中', 'paused' => '已暂停', 'archived' => '已归档'];
$sourceLabels = ['insight' => '来自洞察', 'ai' => 'AI 创建', 'mcp' => 'MCP 创建', 'manual' => '手动创建'];
$audienceOptions = [
    'all'                => '全部已建档用户',
    'tag'                => '标签包含…',
    'segment'            => '属于分群…',
    'lifecycle'          => '生命周期阶段…',
    'dormant'            => '沉睡 ≥ N 天',
    'active'             => '近 N 天活跃',
    'active_unpurchased' => '近 N 天活跃但未付费',
    'new'                => '近 N 天新用户',
    'purchased'          => '已付费用户',
    'unpurchased'        => '未付费用户',
    'nl'                 => '自然语言筛选…',
];
$stageOptions = ['new' => '新用户 (new)', 'active' => '活跃用户 (active)', 'dormant' => '沉睡用户 (dormant)', 'at_risk' => '流失风险 (at_risk)', 'churned' => '已流失 (churned)'];
$goalOptions = ['purchase' => '成交（付费订单）', 'form_submit' => '表单提交', 'activation' => '激活', 'page_view' => '访问回访', 'signup' => '注册'];
$daysAudTypes = ['dormant', 'active', 'active_unpurchased', 'new'];

admin_header('触级 UserLoop · 增长 Loop 中心');
?>
<style>
.ulc-sec-head{display:flex;align-items:flex-end;justify-content:space-between;gap:10px;flex-wrap:wrap;margin:22px 0 10px;scroll-margin-top:16px}
.ulc-sec-head h2{margin:0;font-size:17px}
.ulc-sec-head .sub{margin:3px 0 0;font-size:12.5px;color:var(--muted)}
.ulc-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(300px,1fr));gap:12px}
.ulc-ins{border:1px solid var(--border);border-radius:14px;padding:14px;background:var(--surface-strong);display:flex;flex-direction:column;gap:8px}
.ulc-badges{display:flex;gap:6px;flex-wrap:wrap;align-items:center}
.ulc-badge{font-size:11px;padding:2px 8px;border-radius:99px;background:var(--hover);color:var(--muted);font-weight:600}
.ulc-badge.k-cdp{background:var(--accent-soft);color:var(--accent)}
.ulc-badge.k-segment{background:var(--ok-soft);color:var(--ok)}
.ulc-badge.k-tag{background:var(--warn-soft);color:var(--warn)}
.ulc-badge.k-loop{background:var(--accent-soft);color:var(--accent)}
.ulc-badge.sev-high{background:var(--danger-soft);color:var(--danger)}
.ulc-badge.sev-medium{background:var(--warn-soft);color:var(--warn)}
.ulc-ins h3{font-size:14px;margin:0;line-height:1.45}
.ulc-ins p{font-size:12.5px;color:var(--muted);line-height:1.65;margin:0}
.ulc-chips{display:flex;gap:6px;flex-wrap:wrap}
.ulc-chip{font-size:11px;background:var(--surface);border:1px solid var(--border);border-radius:8px;padding:2px 7px;color:var(--muted)}
.ulc-chip b{color:var(--fg);font-weight:600}
.ulc-flow{font-size:12px;color:var(--muted);background:var(--hover);border-radius:10px;padding:8px 10px;line-height:1.65}
.ulc-flow b{color:var(--fg);font-weight:600}
.ulc-ins-foot{display:flex;gap:8px;align-items:center;margin-top:auto;flex-wrap:wrap}
.ulc-loop{border:1px solid var(--border);border-radius:16px;background:var(--surface-strong);padding:16px;margin-bottom:14px}
.ulc-loop-head{display:flex;align-items:flex-start;justify-content:space-between;gap:12px;flex-wrap:wrap}
.ulc-loop h3{font-size:16px;margin:0}
.ulc-loop-meta{display:flex;flex-wrap:wrap;gap:6px 18px;font-size:12.5px;color:var(--muted);margin:10px 0}
.ulc-loop-meta b{color:var(--fg);font-weight:600}
.ulc-rounds{width:100%;border-collapse:collapse;font-size:12.5px;margin-top:8px}
.ulc-rounds th{text-align:left;font-size:11px;color:var(--faint);font-weight:600;padding:6px 8px;border-bottom:1px solid var(--border)}
.ulc-rounds td{padding:7px 8px;border-bottom:1px solid var(--border);vertical-align:middle}
.ulc-actions{display:flex;gap:6px;flex-wrap:wrap;margin-top:10px}
.ulc-actions form{margin:0}
.ulc-create{display:grid;grid-template-columns:minmax(0,1.1fr) minmax(0,1fr);gap:18px;align-items:start}
@media(max-width:960px){.ulc-create{grid-template-columns:1fr}}
.ulc-f{display:flex;flex-direction:column;gap:5px;font-size:12.5px;font-weight:600;margin-bottom:10px;min-width:0}
.ulc-f em{font-style:normal;font-weight:400;color:var(--faint);font-size:11.5px}
.ulc-f input,.ulc-f select,.ulc-f textarea{width:100%;height:36px;padding:0 10px;border:1px solid var(--border);border-radius:9px;font-size:13px;background:var(--surface);color:var(--fg);font-weight:400}
.ulc-f textarea{height:auto;padding:8px 10px;line-height:1.6;resize:vertical}
.ulc-row{display:grid;grid-template-columns:1fr 1fr;gap:10px}
.ulc-cond{display:none}
.ulc-pill{display:inline-flex;align-items:center;gap:4px;font-size:11.5px;padding:2px 8px;border-radius:99px;border:1px solid var(--border);background:var(--surface);color:var(--muted)}
.ulc-ok{color:var(--ok)} .ulc-bad{color:var(--danger)} .ulc-warn{color:var(--warn)}
.ulc-more{position:relative;margin:0 0 2px auto;flex:0 0 auto}
.ulc-more summary{cursor:pointer;list-style:none;font-size:12px;color:var(--muted);padding:6px 10px;border:1px solid var(--border);border-radius:99px;background:var(--surface);white-space:nowrap}
.ulc-more.on summary{color:var(--accent);border-color:var(--accent);background:var(--accent-soft)}
.ulc-more summary::-webkit-details-marker{display:none}
.ulc-more-menu{position:absolute;right:0;top:calc(100% + 6px);z-index:30;background:var(--surface-strong);border:1px solid var(--border);border-radius:12px;padding:8px;min-width:210px;box-shadow:var(--shadow-sm);display:flex;flex-direction:column;gap:2px}
.ulc-more-menu a{padding:7px 10px;border-radius:8px;font-size:12.5px;color:var(--fg);text-decoration:none;white-space:nowrap}
.ulc-more-menu a:hover{background:var(--hover)}
.ulc-more-menu a.on{color:var(--accent);font-weight:700;background:var(--accent-soft)}
.ulc-ai-box{background:var(--surface);border:1px solid var(--border);border-radius:14px;padding:12px 14px;margin-bottom:14px}
.ulc-mcp{font-family:var(--font-mono);font-size:11.5px;background:var(--hover);padding:8px 10px;border-radius:8px;color:var(--muted);overflow:auto;white-space:pre-wrap;word-break:break-word;line-height:1.7}
.ulc-tabs-row{display:flex;align-items:center;gap:8px;margin:0 0 16px;border-bottom:1px solid var(--border);flex-wrap:wrap}
.ulc-tabs-row .of-flow-tabs{margin:0;border-bottom:0;flex:1;min-width:0}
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
    <?php
    $refreshForm = '<form method="post" action="/automation">' . csrf_field()
        . '<input type="hidden" name="ulo_action" value="refresh_insights">'
        . '<button type="submit">↻ 刷新洞察</button></form>';
    echo admin_page_head([
        'title' => '触级 UserLoop · 增长 Loop 中心',
        'tag' => 'UserLoop',
        'tagline' => '洞察进来，Loop 跑起来，成交回验。',
        'help' => ['title' => 'UserLoop 增长 Loop', 'text' => 'CDP 结论、inFlow 分群与标签自动汇总成洞察 → 快速起 Loop 跑一圈动作 → 用真实成交回验 → 有效就放量，让 Loop 自己转起来。'],
        'actions' => array_values(array_filter([
            $auCanCore ? ['label' => '新建规则流程', 'href' => '/automation?edit=new', 'class' => 'btn btn-primary btn-sm'] : null,
        ])),
        'more' => $auCanCore ? [
            ['html' => $refreshForm],
        ] : [],
    ]);
    ?>

    <?php $auMoreTools = ['journey', 'loops', 'scoring', 'cro', 'identities', 'ab', 'archive', 'config']; $auMoreActive = in_array($auTab, $auMoreTools, true); ?>
    <div class="ulc-tabs-row">
      <?php
      $auNavTabs = [];
      if ($auCanCore) {
          $auNavTabs[] = ['label' => 'Loop 中心', 'href' => '/automation', 'on' => $auTab === 'loop'];
          $auNavTabs[] = ['label' => '自动化流程 (' . count($flows) . ')', 'href' => '/automation?tab=flows', 'on' => $auTab === 'flows'];
      }
      if ($auCanChannels) {
          $auNavTabs[] = ['label' => '触达渠道', 'href' => '/automation?tab=channels', 'on' => $auTab === 'channels'];
      }
      echo admin_tab_nav($auNavTabs, ['provider' => 'userloop-engine', 'aria' => '触级 UserLoop 功能']);
      ?>
      <?php if ($auCanCore): ?>
      <details class="ulc-more<?= $auMoreActive ? ' on' : '' ?>"<?= $auMoreActive ? ' open' : '' ?>>
        <summary>更多工具 ▾</summary>
        <div class="ulc-more-menu">
          <a href="/automation?tab=journey"<?=$auTab === 'journey' ? ' class="on" aria-current="page"' : ''?>>UserLoop 旧版 · 8 阶段旅程</a>
          <a href="/automation?tab=loops"<?=$auTab === 'loops' ? ' class="on" aria-current="page"' : ''?>>UserLoop 旧版 · Loop 验证态机 (<?=(int)$ulKpi['loop_stats']['total']?>)</a>
          <a href="/automation?tab=scoring"<?=$auTab === 'scoring' ? ' class="on" aria-current="page"' : ''?>>Churn / LTV / STO 评分</a>
          <a href="/automation?tab=cro"<?=$auTab === 'cro' ? ' class="on" aria-current="page"' : ''?>>活动与动态 CRO</a>
          <a href="/automation?tab=identities"<?=$auTab === 'identities' ? ' class="on" aria-current="page"' : ''?>>实名台账</a>
          <a href="/automation?tab=ab"<?=$auTab === 'ab' ? ' class="on" aria-current="page"' : ''?>>UserLoop 实验 A/B z 检验</a>
          <a href="/automation?tab=archive"<?=$auTab === 'archive' ? ' class="on" aria-current="page"' : ''?>>原报文归档</a>
          <a href="/automation?tab=config"<?=$auTab === 'config' ? ' class="on" aria-current="page"' : ''?>>桥接配置</a>
          <?php if (admin_workspace_can('insights')): ?><a href="/cdp">CDP 数据中台 →</a><?php endif; ?>
        </div>
      </details>
      <?php endif; ?>
    </div>

    <?php require_once dirname(__DIR__) . '/includes/intent-canvas-widget.php'; render_intent_canvas_widget(['scope' => 'personalize']); ?>

    <?php if ($auTab === 'approvals'): ?>
      <?= admin_canonical_notice(
          '历史兼容视图',
          'AI 风险审批已收口到统一拍板台；本页保留 UserLoop 原始审批记录查询与人工处置。',
          '/command?tab=decisions',
          '前往统一拍板台',
          has_any_perm(['brain', 'settings']) ? '/action-approvals' : '',
          has_any_perm(['brain', 'settings']) ? '行动审批审计' : ''
      ) ?>
    <?php endif; ?>

    <?php if ($auTab === 'loop'): ?>
      <div class="of-flow-kpis" style="margin-bottom:4px">
        <a class="of-flow-kpi" href="#insights" style="text-decoration:none;color:inherit">
          <div class="k-l">自动汇总洞察</div>
          <div class="k-v"><?=number_format(count($uloInsights))?> <span class="k-s">CDP <?=$insCdpCount?> · 分群 <?=$insSegCount?> · 标签 <?=$insTagCount?> · 回验 <?=$insLoopCount?></span></div>
        </a>
        <a class="of-flow-kpi" href="#loops" style="text-decoration:none;color:inherit">
          <div class="k-l">运行中 Loop</div>
          <div class="k-v"><?=(int)$uloStats['active']?> <span class="k-s">共 <?=(int)$uloStats['total']?> 条</span></div>
        </a>
        <a class="of-flow-kpi" href="#loops" style="text-decoration:none;color:inherit">
          <div class="k-l">累计触达</div>
          <div class="k-v"><?=number_format((int)$uloStats['touched'])?> <span class="k-s">转化 <?=number_format((int)$uloStats['converted'])?> 人</span></div>
        </a>
        <a class="of-flow-kpi" href="#loops" style="text-decoration:none;color:inherit">
          <div class="k-l">回验有效 / 无效</div>
          <div class="k-v"><?=(int)$uloStats['effective_rounds']?> <span class="k-s">· <?=(int)$uloStats['ineffective_rounds']?> 无效 · <?=(int)$uloStats['verifying_rounds']?> 验证中</span></div>
        </a>
      </div>

      <div class="ulc-journey" role="navigation" aria-label="Loop 增长四步">
        <a class="ulc-journey-step" href="#insights"><i>1</i><b>洞察进来</b><span><?=number_format(count($uloInsights))?> 条</span></a>
        <a class="ulc-journey-step" href="#create-loop"><i>2</i><b>起 Loop</b><span>共 <?=(int)$uloStats['total']?> 条</span></a>
        <a class="ulc-journey-step" href="#loops"><i>3</i><b>成交回验</b><span>转化 <?=number_format((int)$uloStats['converted'])?></span></a>
        <button type="button" class="ulc-journey-step" data-of-agent-open data-agent-intent="把验证有效的 Loop 放量，并回验下一轮成交"><i>4</i><b>放量</b><span><span class="ulc-dot<?=(int)$uloStats['effective_rounds'] > 0 ? ' on' : ''?>"></span> 有效 <?=(int)$uloStats['effective_rounds']?> 轮</span></button>
      </div>

      <?php if (is_array($aiDraft) && empty($aiDraft['ok'])): ?>
        <div class="card" style="margin-bottom:14px;border-color:var(--danger)">
          <strong style="color:var(--danger)">AI 草稿生成失败：</strong><?=h((string)($aiDraft['error'] ?? '请检查输入'))?>
        </div>
      <?php endif; ?>

      <div class="card" id="create-loop" style="scroll-margin-top:16px;margin-bottom:16px">
        <div class="ulc-sec-head" style="margin:0 0 10px">
          <div>
            <div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap">
              <h2>快速创建 Loop</h2>
              <?=admin_help('Loop 与 Flow 的区别', 'Flow 只执行固定流程；Loop 会带着洞察跑一圈动作，用新数据回验，再反哺下一轮放量。')?>
            </div>
            <p class="sub">一句话建 Loop，跑一轮再按成交回验。</p>
          </div>
        </div>

        <div class="ulc-create">
          <div>
            <form method="post" action="/automation#create-loop" class="ulc-ai-box">
              <?=csrf_field()?>
              <input type="hidden" name="ulo_action" value="ai_draft">
              <label class="ulc-f" style="margin:0">
                <span>✨ 一句话建 Loop <em>例：给 30 天没来的沉睡用户发 10% 优惠券，7 天内看成交</em></span>
                <textarea name="ulo_prompt" rows="3" placeholder="用一句大白话说清：找谁 · 做什么 · 几天内看什么结果"><?=h((string)($_POST['ulo_prompt'] ?? ''))?></textarea>
              </label>
              <div style="display:flex;gap:8px;align-items:center;margin-top:8px;flex-wrap:wrap">
                <button type="submit" class="btn btn-primary btn-sm">AI 解析成草稿</button>
                <span class="hint" style="font-size:11.5px" title="有 AI 用 AI，没配置也能按关键词与自然语言分群规则解析；生成后填进右侧表单可微调。">没配置 AI 也能按关键词解析，生成后可微调。</span>
              </div>
            </form>

            <div class="ulc-ai-box" style="background:var(--hover)">
              <div style="display:flex;justify-content:space-between;gap:8px;flex-wrap:wrap;align-items:center">
                <strong style="font-size:13px">🤖 也可以让 AI 助手通过 MCP 建 Loop</strong>
                <span class="hint" style="font-size:11.5px">已暴露 4 个工具，Local Agent Connect 直接调用</span>
              </div>
              <div class="ulc-mcp" style="margin-top:8px">userloop_insights → 读自动汇总洞察（CDP / 分群 / 标签 / Loop 回验）
userloop_create_loop { insight_id | audience_query, action, goal_event, window_days, run_now:true } → 建 Loop 并跑第一轮
userloop_loop_action { loop_id, action:"verify" | "scale" | "run" } → 回验 / 放量 / 再跑一轮
userloop_loops { loop_id } → 看每轮触达、转化率与基线</div>
            </div>
          </div>

          <div class="card" style="margin:0;padding:16px;background:var(--surface)">
            <?php if ((string)$pf['explanation'] !== ''): ?>
              <div style="font-size:12.5px;line-height:1.65;background:var(--accent-soft);color:var(--accent);border-radius:10px;padding:8px 10px;margin-bottom:12px">
                <b>草稿已填入：</b><?=h((string)$pf['explanation'])?>
                <?php if ((string)$pf['audience_label'] !== '' || (string)$pf['action_label'] !== ''): ?>
                  <div style="margin-top:4px;color:var(--muted)">人群：<b><?=h((string)$pf['audience_label'])?></b> · 动作：<b><?=h((string)$pf['action_label'])?></b></div>
                <?php endif; ?>
              </div>
            <?php endif; ?>
            <form method="post" action="/automation#loops">
              <?=csrf_field()?>
              <input type="hidden" name="ulo_action" value="create_loop">
              <input type="hidden" name="source" value="<?=h((string)$pf['source'])?>">
              <input type="hidden" name="insight_id" value="<?=h((string)$pf['insight_id'])?>">

              <label class="ulc-f">
                <span>Loop 名称 <em>留空自动按人群命名</em></span>
                <input type="text" name="loop_name" value="<?=h((string)$pf['name'])?>" placeholder="如：沉睡用户 10% 券召回">
              </label>

              <label class="ulc-f">
                <span>1. 找谁（人群）</span>
                <select name="audience_type" id="uloAudType" onchange="uloSyncAud()">
                  <?php if ((string)$pf['audience_type'] === 'insight' && (string)$pf['insight_id'] !== ''): ?>
                    <option value="insight" selected>使用洞察「<?=h(mb_substr((string)$pf['insight_title'], 0, 26))?>」的人群</option>
                  <?php endif; ?>
                  <?php foreach ($audienceOptions as $k => $lbl): ?>
                    <option value="<?=h($k)?>" <?=(string)$pf['audience_type'] === $k ? 'selected' : ''?>><?=h($lbl)?></option>
                  <?php endforeach; ?>
                </select>
              </label>

              <label class="ulc-f ulc-cond" data-aud="tag">
                <span>标签 <em>画像上已有该标签的用户</em></span>
                <input type="text" name="audience_tag" value="<?=h((string)$pf['audience_tag'])?>" list="uloTagList" placeholder="如：新线索">
                <datalist id="uloTagList">
                  <?php foreach ($uloTagOptions as $tg): ?><option value="<?=h($tg)?>"></option><?php endforeach; ?>
                </datalist>
              </label>

              <label class="ulc-f ulc-cond" data-aud="segment">
                <span>分群 <em>来自 inFlow 分群引擎</em></span>
                <select name="audience_segment_id">
                  <option value="">请选择分群…</option>
                  <?php foreach ($uloSegments as $sg): $sgId = (string)($sg['id'] ?? ''); $sgName = (string)($sg['name'] ?? $sgId); ?>
                    <option value="<?=h($sgId)?>" <?=(string)$pf['audience_segment_id'] === $sgId ? 'selected' : ''?>><?=h($sgName)?></option>
                  <?php endforeach; ?>
                </select>
              </label>

              <label class="ulc-f ulc-cond" data-aud="lifecycle">
                <span>生命周期阶段</span>
                <select name="audience_stage">
                  <?php foreach ($stageOptions as $k => $lbl): ?>
                    <option value="<?=h($k)?>" <?=(string)$pf['audience_stage'] === $k ? 'selected' : ''?>><?=h($lbl)?></option>
                  <?php endforeach; ?>
                </select>
              </label>

              <label class="ulc-f ulc-cond" data-aud="days">
                <span>时间窗口 <em>天</em></span>
                <input type="number" name="audience_days" value="<?=(int)$pf['audience_days']?>" min="1" max="365">
              </label>

              <label class="ulc-f ulc-cond" data-aud="nl">
                <span>自然语言筛选 <em>如：30 天内活跃且未付费</em></span>
                <input type="text" name="audience_query" value="<?=h((string)$pf['audience_query'])?>" placeholder="用一句话描述筛选条件">
              </label>
              <p class="hint ulc-cond" data-aud="insight" style="margin:-4px 0 10px">将复用该洞察给出的人群与验证目标；动作文案可在下方修改，也可改用其他人群类型重新筛选。</p>

              <label class="ulc-f">
                <span>2. 做什么（动作）</span>
                <select name="action_type" id="uloActType" onchange="uloSyncAct()">
                  <option value="send_email" <?=(string)$pf['action_type'] === 'send_email' ? 'selected' : ''?>>发邮件</option>
                  <option value="send_coupon" <?=(string)$pf['action_type'] === 'send_coupon' ? 'selected' : ''?>>发优惠券</option>
                  <option value="add_tag" <?=(string)$pf['action_type'] === 'add_tag' ? 'selected' : ''?>>打标签</option>
                  <option value="notify" <?=(string)$pf['action_type'] === 'notify' ? 'selected' : ''?>>通知管理员</option>
                </select>
              </label>

              <label class="ulc-f" data-act="send_email send_coupon notify">
                <span>邮件主题 / 通知标题</span>
                <input type="text" name="action_subject" value="<?=h((string)$pf['action_subject'])?>" placeholder="如：好久不见，送你一张 9 折券">
              </label>
              <label class="ulc-f" data-act="send_email send_coupon notify">
                <span>正文 <em>支持 {name} {email}</em></span>
                <textarea name="action_body" rows="3" placeholder="写清楚为什么找他、给什么、下一步做什么"><?=h((string)$pf['action_body'])?></textarea>
              </label>
              <div class="ulc-row ulc-cond" data-act="send_coupon">
                <label class="ulc-f" style="margin-bottom:10px">
                  <span>券类型</span>
                  <select name="coupon_kind">
                    <option value="percent" <?=(string)$pf['coupon_kind'] === 'percent' ? 'selected' : ''?>>折扣 %</option>
                    <option value="fixed" <?=(string)$pf['coupon_kind'] === 'fixed' ? 'selected' : ''?>>立减 ¥</option>
                  </select>
                </label>
                <label class="ulc-f" style="margin-bottom:10px">
                  <span>面值</span>
                  <input type="number" name="coupon_value" step="0.01" value="<?=h((string)$pf['coupon_value'])?>" min="0">
                </label>
              </div>
              <label class="ulc-f ulc-cond" data-act="add_tag">
                <span>标签名</span>
                <input type="text" name="action_tag" value="<?=h((string)$pf['action_tag'])?>" placeholder="如：沉睡召回-券10">
              </label>

              <div class="ulc-row">
                <label class="ulc-f">
                  <span>3. 回验目标</span>
                  <select name="goal_event">
                    <?php foreach ($goalOptions as $k => $lbl): ?>
                      <option value="<?=h($k)?>" <?=(string)$pf['goal_event'] === $k ? 'selected' : ''?>><?=h($lbl)?></option>
                    <?php endforeach; ?>
                  </select>
                </label>
                <label class="ulc-f">
                  <span>回验窗口 <em>天</em></span>
                  <input type="number" name="window_days" value="<?=(int)$pf['window_days']?>" min="1" max="90">
                </label>
              </div>
              <div style="display:flex;align-items:center;gap:14px;flex-wrap:wrap;margin:2px 0 12px;font-size:12.5px;color:var(--muted)">
                <label style="display:inline-flex;align-items:center;gap:6px;cursor:pointer">
                  <input type="checkbox" name="auto_scale" value="1" <?=!empty($pf['auto_scale']) ? 'checked' : ''?> style="width:15px;height:15px"> 回验有效后自动放量（最多
                </label>
                <input type="number" name="max_rounds" value="<?=(int)$pf['max_rounds']?>" min="1" max="20" style="width:64px;height:30px;border:1px solid var(--border);border-radius:8px;background:var(--surface);color:var(--fg);padding:0 8px;font-size:12.5px"> 轮）
              </div>
              <div style="display:flex;gap:8px;flex-wrap:wrap">
                <button type="submit" name="run_now" value="1" class="btn btn-primary btn-sm">创建并跑第一轮</button>
                <button type="submit" class="btn btn-ghost btn-sm">仅创建</button>
                <?php if ((string)$pf['insight_id'] !== ''): ?>
                  <a href="/automation" class="btn btn-ghost btn-sm">清空</a>
                <?php endif; ?>
              </div>
              <p class="hint" style="margin:8px 0 0;font-size:11.5px">创建后每轮只触达未触达过的新用户；回验结果会自动写回洞察区。</p>
            </form>
          </div>
        </div>
      </div>

      <div class="ulc-sec-head" id="insights">
        <div>
          <h2>自动汇总洞察（<?=count($uloInsights)?>）</h2>
          <p class="sub" title="来源：CDP 结论 · inFlow 分群与标签 · Loop 回验。自动汇总，无需手动配置；每 15 分钟自动刷新。">自动汇总 · <?=$uloStoreUpdated > 0 ? '上次更新 ' . h(date('m-d H:i', $uloStoreUpdated)) : '尚未生成'?></p>
        </div>
        <form method="post" action="/automation#insights" style="margin:0">
          <?=csrf_field()?>
          <input type="hidden" name="ulo_action" value="refresh_insights">
          <button type="submit" class="btn btn-ghost btn-sm">↻ 刷新</button>
        </form>
      </div>

      <?php if (empty($uloInsights)): ?>
        <div class="card">
          <?=empty_state('暂时没有可汇总的洞察', '等 CDP 数据同步后会自动生成，或直接起一条 Loop。', '去创建 Loop', '#create-loop', '访客提交表单后自动发送欢迎邮件并跟进')?>
        </div>
      <?php else: ?>
        <div class="ulc-grid">
          <?php foreach ($uloInsights as $ins): $ik = (string)($ins['kind'] ?? 'cdp'); $sev = (string)($ins['severity'] ?? 'medium'); ?>
          <div class="ulc-ins" id="ins-<?=h((string)($ins['id'] ?? ''))?>">
            <div class="ulc-badges">
              <span class="ulc-badge k-<?=h($ik)?>"><?=h($kindLabels[$ik] ?? $ik)?></span>
              <span class="ulc-badge sev-<?=h($sev)?>"><?=h($sevLabels[$sev] ?? $sev)?></span>
              <span class="ulc-badge"><?=h((string)($ins['source'] ?? ''))?></span>
            </div>
            <h3><?=h((string)($ins['title'] ?? ''))?></h3>
            <p><?=h((string)($ins['conclusion'] ?? ''))?></p>
            <?php if (!empty($ins['evidence'])): ?>
              <div class="ulc-chips">
                <?php foreach ((array)$ins['evidence'] as $ev): if (!is_array($ev)) continue; ?>
                  <span class="ulc-chip"><b><?=h((string)($ev['label'] ?? ''))?></b> <?=h((string)($ev['value'] ?? ''))?></span>
                <?php endforeach; ?>
              </div>
            <?php endif; ?>
            <?php if (!empty($ins['audience']) && !empty($ins['action'])): ?>
              <div class="ulc-flow">
                人群：<b><?=h((string)($ins['audience_label'] ?? ''))?></b> → 动作：<b><?=h((string)($ins['action_label'] ?? ''))?></b> → 目标：<b><?=h((string)($ins['goal_label'] ?? ''))?></b>（<?=(int)($ins['window_days'] ?? 7)?> 天）
              </div>
            <?php endif; ?>
            <div class="ulc-ins-foot">
              <?php if (!empty($ins['audience']) && !empty($ins['action'])): ?>
                <form method="post" action="/automation#loops" style="display:inline-flex;gap:6px;align-items:center;flex-wrap:wrap;margin:0">
                  <?=csrf_field()?>
                  <input type="hidden" name="ulo_action" value="quick_loop">
                  <input type="hidden" name="insight_id" value="<?=h((string)($ins['id'] ?? ''))?>">
                  <label style="display:inline-flex;align-items:center;gap:4px;font-size:11.5px;color:var(--muted);cursor:pointer">
                    <input type="checkbox" name="auto_scale" value="1" checked style="width:14px;height:14px"> 有效自动放量
                  </label>
                  <button type="submit" class="btn btn-primary btn-sm">一键起 Loop（跑一轮）</button>
                </form>
                <a class="btn btn-ghost btn-sm" href="/automation?from=<?=urlencode((string)($ins['id'] ?? ''))?>#create-loop">微调后再建</a>
              <?php endif; ?>
            </div>
          </div>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>

      <div class="ulc-sec-head" id="loops">
        <div>
          <h2>我的增长 Loop（<?=(int)$uloStats['active']?> 运行中 / <?=(int)$uloStats['total']?> 条）</h2>
          <p class="sub" title="每轮只找新用户；回验用真实付费订单 / 行为事件对比基线；有效且开启自动放量的 Loop 会由心跳自动跑下一轮。">每轮只找新用户，真实成交 / 行为回验。</p>
        </div>
        <a href="#create-loop" class="btn btn-ghost btn-sm">↑ 新建 Loop</a>
      </div>

      <?php if (empty($uloLoops)): ?>
        <div class="card">
          <?=empty_state('还没有 Loop', '从上方洞察点「一键起 Loop」，或让 Agent 帮你起第一条。', '新建 Loop', '#create-loop', '访客提交表单后自动发送欢迎邮件并跟进')?>
        </div>
      <?php else: ?>
        <?php foreach ($uloLoops as $lp): $lid = (string)$lp['id']; $rounds = $uloRoundsByLoop[$lid] ?? []; $lstatus = (string)($lp['status'] ?? 'active'); ?>
        <div class="ulc-loop" id="loop-<?=h($lid)?>">
          <div class="ulc-loop-head">
            <div style="min-width:0">
              <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap">
                <h3><?=h((string)($lp['name'] ?? ''))?></h3>
                <span class="badge <?=$lstatus === 'active' ? 'badge-green' : 'badge-gray'?>"><?=h($loopStatusLabels[$lstatus] ?? $lstatus)?></span>
                <span class="ulc-pill"><?=h($sourceLabels[(string)($lp['source'] ?? 'manual')] ?? (string)($lp['source'] ?? ''))?></span>
                <?php if (!empty($lp['auto_scale'])): ?>
                  <span class="ulc-pill">自动放量 <?=(int)($lp['scale_count'] ?? 0)?>/<?=(int)($lp['max_rounds'] ?? 5)?></span>
                <?php endif; ?>
                <?php if (!empty($lp['insight_title'])): ?>
                  <span class="ulc-pill">洞察：<?=h(mb_substr((string)$lp['insight_title'], 0, 24))?></span>
                <?php endif; ?>
              </div>
              <div class="ulc-loop-meta">
                <span>人群：<b><?=h(ulo_audience_label((array)($lp['audience'] ?? [])))?></b></span>
                <span>动作：<b><?=h(ulo_action_label((array)($lp['action'] ?? [])))?></b></span>
                <span>验证：<b><?=h(ulo_goal_label((string)($lp['goal_event'] ?? 'purchase')))?></b> · <?=(int)($lp['window_days'] ?? 7)?> 天内</span>
                <span>累计触达 <b><?=(int)($lp['touched_total'] ?? 0)?></b> · 转化 <b><?=(int)($lp['converted_total'] ?? 0)?></b> · 有效 <b><?=(int)($lp['effective_rounds'] ?? 0)?></b> / 无效 <b><?=(int)($lp['ineffective_rounds'] ?? 0)?></b></span>
              </div>
            </div>
            <div class="ulc-actions" style="margin-top:0">
              <?php if ($lstatus === 'active'): ?>
                <form method="post" action="/automation#loops" style="margin:0">
                  <?=csrf_field()?>
                  <input type="hidden" name="ulo_action" value="run_round">
                  <input type="hidden" name="loop_id" value="<?=h($lid)?>">
                  <button type="submit" class="btn btn-primary btn-sm">跑一轮</button>
                </form>
                <?php if (!empty($lp['auto_scale'])): ?>
                  <form method="post" action="/automation#loops" style="margin:0">
                    <?=csrf_field()?>
                    <input type="hidden" name="ulo_action" value="scale_loop">
                    <input type="hidden" name="loop_id" value="<?=h($lid)?>">
                    <button type="submit" class="btn btn-ghost btn-sm">放量跑新一轮</button>
                  </form>
                <?php endif; ?>
              <?php endif; ?>
              <?php if ($lstatus !== 'archived'): ?>
                <form method="post" action="/automation#loops" style="margin:0">
                  <?=csrf_field()?>
                  <input type="hidden" name="ulo_action" value="toggle_loop">
                  <input type="hidden" name="loop_id" value="<?=h($lid)?>">
                  <button type="submit" class="btn btn-ghost btn-sm"><?=$lstatus === 'active' ? '暂停' : '恢复'?></button>
                </form>
                <form method="post" action="/automation#loops" style="margin:0" data-confirm="归档这条 Loop？归档后不再运行，可在列表中保留历史。">
                  <?=csrf_field()?>
                  <input type="hidden" name="ulo_action" value="archive_loop">
                  <input type="hidden" name="loop_id" value="<?=h($lid)?>">
                  <button type="submit" class="btn btn-ghost btn-sm">归档</button>
                </form>
              <?php endif; ?>
            </div>
          </div>

          <?php if (!empty($rounds)): ?>
            <div style="overflow-x:auto">
              <table class="ulc-rounds">
                <thead><tr><th>轮次</th><th>状态</th><th>触达</th><th>转化</th><th>转化率 / 基线</th><th>开始 → 回验到期</th><th></th></tr></thead>
                <tbody>
                  <?php foreach ($rounds as $r): $rst = (string)$r['status']; $stMap = ['verifying' => ['验证中', 'ulc-warn'], 'effective' => ['有效', 'ulc-ok'], 'ineffective' => ['未达预期', 'ulc-bad'], 'failed' => ['失败', 'ulc-bad']]; $sm = $stMap[$rst] ?? [$rst, '']; ?>
                  <tr>
                    <td><b>#<?=(int)$r['round_no']?></b></td>
                    <td><span class="<?=$sm[1]?>" style="font-weight:700"><?=h($sm[0])?></span></td>
                    <td><?=(int)$r['touched_count']?> / <?=(int)$r['audience_count']?><?php if ((int)$r['failed_count'] > 0): ?><span class="hint"> · 失败 <?=(int)$r['failed_count']?></span><?php endif; ?></td>
                    <td><?=(int)$r['converted_count']?> 人<?php if ((float)$r['revenue'] > 0): ?> <span class="hint">¥<?=number_format((float)$r['revenue'], 2)?></span><?php endif; ?></td>
                    <td><?=number_format((float)$r['rate'] * 100, 1)?>% <span class="hint">/ 基线 <?=number_format((float)$r['baseline_rate'] * 100, 1)?>%</span></td>
                    <td class="text-xs text-muted">
                      <?=h(substr((string)($r['started_at'] ?? ''), 0, 16))?> → <?=h(substr((string)($r['verify_due_at'] ?? ''), 0, 16))?>
                      <?php if (!empty($r['note'])): ?><br><?=h((string)$r['note'])?><?php endif; ?>
                    </td>
                    <td style="white-space:nowrap">
                      <?php if ($rst === 'verifying'): ?>
                        <form method="post" action="/automation#loops" style="margin:0">
                          <?=csrf_field()?>
                          <input type="hidden" name="ulo_action" value="verify_round">
                          <input type="hidden" name="loop_id" value="<?=h($lid)?>">
                          <input type="hidden" name="round_id" value="<?=h((string)$r['id'])?>">
                          <button type="submit" class="btn btn-ghost btn-sm">立即验证</button>
                        </form>
                      <?php endif; ?>
                    </td>
                  </tr>
                  <?php endforeach; ?>
                </tbody>
              </table>
            </div>
          <?php else: ?>
            <p class="hint" style="margin:8px 0 0">还没有跑过。点「跑一轮」开始第 1 轮触达；验证期满或点「立即验证」用真实数据回验。</p>
          <?php endif; ?>
        </div>
        <?php endforeach; ?>
      <?php endif; ?>

    <?php else: ?>
      <?php if (in_array($auTab, ['identities', 'ab', 'archive', 'config'], true)): ?>
      <?= admin_tab_nav([
        ['label' => '实名台账 (' . number_format((int)($ulKpi['id_stats']['identified_users'] ?? 0)) . ')', 'href' => '/automation?tab=identities', 'on' => $auTab === 'identities'],
        ['label' => 'A/B z 检验', 'href' => '/automation?tab=ab', 'on' => $auTab === 'ab'],
        ['label' => '原报文归档', 'href' => '/automation?tab=archive', 'on' => $auTab === 'archive'],
        ['label' => '桥接配置', 'href' => '/automation?tab=config', 'on' => $auTab === 'config'],
      ], ['class' => 'of-flow-tabs-sub', 'aria' => 'UserLoop 细分工具']) ?>
      <?php endif; ?>

      <?php if ($auTab === 'cro'): ?>
        <div class="card">
          <h2 style="margin:0 0 4px">🎯 活动、动态个性化引擎与画布编排</h2>
          <p class="text-sm text-muted" style="margin:0 0 14px" title="将个性化活动、Dynamic Engine 实时千人千面内容、可视化画布流程与 MA 融合同步全部收口在触级 UserLoop。">个性化活动、动态内容、画布流程与 MA 同步。</p>
          <div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(230px,1fr));gap:10px">
            <a class="card" style="padding:14px;text-decoration:none;color:inherit;margin:0;background:var(--surface-2)" href="/campaigns"><strong>🎪 活动 / CRO</strong><div class="text-xs text-muted" style="margin-top:4px">限时活动编排、人群定向弹窗与转化率优化</div></a>
            <a class="card" style="padding:14px;text-decoration:none;color:inherit;margin:0;background:var(--surface-2)" href="/dynamic-content"><strong>✨ Dynamic Engine</strong><div class="text-xs text-muted" style="margin-top:4px">根据用户标签、生命周期与 UTM 实时替换页面内容块</div></a>
            <?php if (has_any_perm(['canvas', 'flow', 'settings'])): ?><a class="card" style="padding:14px;text-decoration:none;color:inherit;margin:0;background:var(--surface-2)" href="/canvas"><strong>🔄 画布流程编排</strong><div class="text-xs text-muted" style="margin-top:4px">可视化多分支、A/B 分流、延时与人工审批闸门</div></a><?php endif; ?>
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
              <p class="text-sm text-muted" style="margin:6px 0 0" title="LinkTo 以官方生态插件形态接入 UserLoop 个性化触达与 Studio 审批流：承接 AI 邮件起草 / 外联入队、CRM 邮件互动回流、内容带签名预览与移动端一键批准发布。">承接 AI 邮件起草、CRM 回流与移动端批准。</p>
            </div>
            <div style="display:flex;gap:8px;flex-wrap:wrap">
              <a class="btn btn-primary btn-sm" href="/plugin-admin/connector-linkto">打开 LinkTo 插件台</a>
              <?php if (admin_workspace_can('ecoflow')): ?><a class="btn btn-ghost btn-sm" href="/ecoflow?tab=ecosystem">EcoFlow 插件生态 →</a><?php endif; ?>
            </div>
          </div>
        </div>

        <div class="card" style="margin-bottom:16px">
          <h3 style="margin:0 0 12px">✉️ 邮件与短信触达矩阵</h3>
          <div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(230px,1fr));gap:10px">
            <a class="card" style="padding:14px;text-decoration:none;color:inherit;margin:0;background:var(--surface-2)" href="/email"><strong>✉️ 邮件群发与 SMTP</strong><div class="text-xs text-muted" style="margin-top:4px">邮件活动发送、模板管理与发信通道配置</div></a>
            <a class="card" style="padding:14px;text-decoration:none;color:inherit;margin:0;background:var(--surface-2)" href="/newsletter-editor"><strong>📰 Newsletter 编辑器</strong><div class="text-xs text-muted" style="margin-top:4px">Revue 式长文排版、预览与定时投递</div></a>
            <a class="card" style="padding:14px;text-decoration:none;color:inherit;margin:0;background:var(--surface-2)" href="/email-deliverability"><strong>🛡️ 送达率中心</strong><div class="text-xs text-muted" style="margin-top:4px">SPF/DKIM/DMARC 体检、抑制名单、退信监控与收入归因</div></a>
            <a class="card" style="padding:14px;text-decoration:none;color:inherit;margin:0;background:var(--surface-2)" href="/sms"><strong>📱 短信触达</strong><div class="text-xs text-muted" style="margin-top:4px">验证码与关键节点短信通知通道</div></a>
          </div>
        </div>

        <div class="card">
          <h2 style="margin:0 0 4px">🌐 微信生态 · 表单线索 · 二维码与社媒全渠道</h2>
          <p class="text-sm text-muted" style="margin:0 0 14px" title="UserLoop 统一编排微信生态、留资表单、扫码获客与社媒私域触点。">微信、表单、扫码与社媒私域触点。</p>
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
        <a class="of-flow-kpi" href="/command?tab=decisions" style="text-decoration:none;color:inherit"><div class="k-l">AI 中风险待审批</div><div class="k-v"><?=$ulKpi['pending_decisions']?></div></a>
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
          <a href="/automation?tab=flows" class="btn btn-ghost">取消</a></div>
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
    <?php endif; ?>
  </div>
</div>
<script>
function uloSyncAud() {
  var sel = document.getElementById('uloAudType');
  if (!sel) return;
  var v = sel.value;
  var days = <?=json_encode($daysAudTypes)?>;
  var match = days.indexOf(v) >= 0 ? 'days' : v;
  document.querySelectorAll('[data-aud]').forEach(function (el) {
    var keys = (el.getAttribute('data-aud') || '').split(/\s+/);
    el.classList.toggle('on', keys.indexOf(match) >= 0);
    if (keys.indexOf(match) >= 0) el.style.display = (el.classList.contains('ulc-row') ? 'grid' : 'flex');
    else el.style.display = 'none';
  });
}
function uloSyncAct() {
  var sel = document.getElementById('uloActType');
  if (!sel) return;
  var v = sel.value;
  document.querySelectorAll('[data-act]').forEach(function (el) {
    var keys = (el.getAttribute('data-act') || '').split(/\s+/);
    var on = keys.indexOf(v) >= 0;
    if (on) {
      el.style.display = el.classList.contains('ulc-row') ? 'grid' : 'flex';
    } else {
      el.style.display = 'none';
    }
  });
}
document.addEventListener('DOMContentLoaded', function () { uloSyncAud(); uloSyncAct(); });
uloSyncAud(); uloSyncAct();
document.addEventListener('click', function (e) {
  var m = document.querySelector('details.ulc-more[open]');
  if (m && !m.contains(e.target)) m.removeAttribute('open');
});
function triggerChange(sel) {
  var v = sel.value;
  document.getElementById('formSelBox').style.display = v === 'form_submit' ? 'block' : 'none';
  document.getElementById('npsBox').style.display = v === 'nps_submit' ? 'block' : 'none';
  var behavList = <?=json_encode($behavList)?>;
  var isBehav = behavList.indexOf(v) >= 0;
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
