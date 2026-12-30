<?php
declare(strict_types=1);
/**
 * 触级 UserLoop · AI 旅程、Loop 态机、可解释评分与实名台账 — 原生内嵌工作台
 *
 * 深度融合在「个性化 Personalize → 营销自动化」（/automation），
 * 同时兼容 /plugin-admin/userloop-engine 独立访问（复用同一渲染器，零重复代码）。
 */

require_once __DIR__ . '/FamilyBridge.php';
require_once __DIR__ . '/RawEventArchive.php';
require_once __DIR__ . '/CdpIdentityStore.php';
require_once __DIR__ . '/AbTestStats.php';
require_once __DIR__ . '/UserLoopNative.php';

/**
 * 处理 UserLoop 工作台 POST 表单动作。
 *
 * @return array{msg:string,type:string,ab_calc:?array<string,mixed>}
 */
function userloop_handle_post(): array {
    $PID = 'userloop-engine';
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !isset($_POST['ul_action'])) {
        return ['msg' => '', 'type' => 'success', 'ab_calc' => null];
    }
    csrf_verify();
    $act = (string)$_POST['ul_action'];
    $operator = (string)($_SESSION['admin_user'] ?? 'admin');
    $msg = '';
    $msgType = 'success';
    $abCalcResult = null;

    if ($act === 'save_config') {
        $cfg = [
            'upstream'       => rtrim(trim((string)($_POST['upstream'] ?? '')), '/'),
            'public_url'     => rtrim(trim((string)($_POST['public_url'] ?? '')), '/'),
            'embed_url'      => trim((string)($_POST['embed_url'] ?? '/svc/userloop/')),
            'api_token'      => trim((string)($_POST['api_token'] ?? '')),
            'bridge_token'   => trim((string)($_POST['bridge_token'] ?? '')),
            'forward_events' => !empty($_POST['forward_events']),
            'inject_tracker' => !empty($_POST['inject_tracker']),
        ];
        FamilyBridge::saveConfig($PID, $cfg);
        $msg = '触级 UserLoop 引擎配置已保存。';
    } elseif ($act === 'trigger_loop') {
        $cid = trim((string)($_POST['canonical_id'] ?? ''));
        $tplId = trim((string)($_POST['template_id'] ?? ''));
        $r = ul_loop_trigger($cid, $tplId, ['operator' => $operator]);
        if (!empty($r['ok'])) {
            $msg = '已创建 Loop 实例 ' . $r['loop_id'] . '（状态：pending）。';
        } else {
            $msgType = 'error';
            $msg = '触发失败：' . (string)($r['error'] ?? 'unknown');
        }
    } elseif ($act === 'advance_loop') {
        $loopId = trim((string)($_POST['loop_id'] ?? ''));
        $nextSt = trim((string)($_POST['next_status'] ?? ''));
        $r = ul_loop_transition($loopId, $nextSt);
        if (!empty($r['ok'])) {
            $msg = "Loop {$loopId} 已推进至 {$nextSt}。";
        } else {
            $msgType = 'error';
            $msg = '状态推进被拒绝：' . (string)($r['error'] ?? 'unknown');
        }
    } elseif ($act === 'recompute_scores') {
        $realUsers = cid_canonical_search('', true, 200);
        $recentUsers = cid_canonical_list(50);
        $byId = [];
        foreach (array_merge($realUsers, $recentUsers) as $u) {
            $cid = (string)($u['canonical_id'] ?? '');
            if ($cid !== '') $byId[$cid] = $u;
        }
        $n = 0;
        foreach ($byId as $cid => $u) {
            ul_score_save($cid, ul_score_user($u));
            $n++;
        }
        $msg = "已按可解释规则刷新 {$n} 位用户（含全部实名用户）的 Churn / LTV / Propensity / STO 评分。";
    } elseif ($act === 'approve_decision') {
        $r = ul_decision_approve(trim((string)($_POST['decision_id'] ?? '')), $operator, trim((string)($_POST['note'] ?? '')));
        $msgType = !empty($r['ok']) ? 'success' : 'error';
        $msg = !empty($r['ok']) ? '已批准该中风险决策。' : ('审批失败：' . (string)($r['error'] ?? 'unknown'));
    } elseif ($act === 'reject_decision') {
        $r = ul_decision_reject(trim((string)($_POST['decision_id'] ?? '')), $operator, trim((string)($_POST['note'] ?? '')));
        $msgType = !empty($r['ok']) ? 'success' : 'error';
        $msg = !empty($r['ok']) ? '已驳回该决策提案。' : ('驳回失败：' . (string)($r['error'] ?? 'unknown'));
    } elseif ($act === 'ab_ztest_calc') {
        $abCalcResult = ab_two_proportion_z_test(
            (int)($_POST['n_a'] ?? 0),
            (int)($_POST['c_a'] ?? 0),
            (int)($_POST['n_b'] ?? 0),
            (int)($_POST['c_b'] ?? 0),
            (float)($_POST['confidence'] ?? 0.95),
            (int)($_POST['min_samples'] ?? 20)
        );
    } elseif ($act === 'ab_create') {
        $name = trim((string)($_POST['exp_name'] ?? ''));
        if ($name !== '') {
            $savedExp = ul_ab_save_experiment([
                'name'        => $name,
                'channel'     => trim((string)($_POST['channel'] ?? 'web')),
                'goal_event'  => trim((string)($_POST['goal_event'] ?? 'conversion')),
                'min_samples' => max(5, (int)($_POST['min_samples'] ?? 20)),
                'confidence'  => (float)($_POST['confidence'] ?? 0.95),
                'enabled'     => true,
            ]);
            $msg = '已新建实验：' . $savedExp['id'];
        }
    }

    if ($abCalcResult === null && function_exists('admin_workspace_prg')) {
        admin_workspace_prg($msgType, $msg);
    }

    return ['msg' => $msg, 'type' => $msgType, 'ab_calc' => $abCalcResult];
}

/**
 * 汇总 UserLoop 核心 KPI（供自动化页与 UserLoop 工作台共用）。
 *
 * @return array{
 *   id_stats:array<string,mixed>,
 *   raw_stats:array<string,mixed>,
 *   loop_stats:array<string,mixed>,
 *   pending_decisions:int,
 *   ab_count:int
 * }
 */
function userloop_kpi_summary(): array {
    return [
        'id_stats'          => cid_stats(),
        'raw_stats'         => raw_event_archive_stats(),
        'loop_stats'        => ul_loop_stats(),
        'pending_decisions' => count(ul_decision_list('pending_approval', 50)),
        'ab_count'          => count(ul_ab_list_experiments()),
    ];
}

/**
 * 渲染触级 UserLoop AI 旅程与个性化工作台。
 *
 * @param array{
 *   base_url?:string,
 *   tab_param?:string,
 *   tab?:string,
 *   embedded?:bool,
 *   render_tabs?:bool,
 *   render_kpis?:bool,
 *   post_result?:array{msg:string,type:string,ab_calc:?array<string,mixed>}
 * } $opts
 */
function userloop_render_workspace(array $opts = []): void {
    $PID = 'userloop-engine';
    $baseUrl = (string)($opts['base_url'] ?? '/automation');
    $tabParam = (string)($opts['tab_param'] ?? 'tab');
    $embedded = (bool)($opts['embedded'] ?? true);
    $renderTabs = (bool)($opts['render_tabs'] ?? !$embedded);
    $renderKpis = (bool)($opts['render_kpis'] ?? true);

    $mkUrl = static function (array $params = []) use ($baseUrl): string {
        $q = array_filter($params, static fn($v) => $v !== '' && $v !== null);
        if (!$q) return $baseUrl;
        $sep = str_contains($baseUrl, '?') ? '&' : '?';
        return $baseUrl . $sep . http_build_query($q);
    };

    $postRes = isset($opts['post_result']) && is_array($opts['post_result'])
        ? $opts['post_result']
        : userloop_handle_post();
    $msg = (string)($postRes['msg'] ?? '');
    $msgType = (string)($postRes['type'] ?? 'success');
    $abCalcResult = is_array($postRes['ab_calc'] ?? null) ? $postRes['ab_calc'] : null;

    $cfg = FamilyBridge::config($PID);
    $tab = (string)($opts['tab'] ?? $_GET[$tabParam] ?? 'journey');
    if (!in_array($tab, ['identities', 'journey', 'loops', 'scoring', 'approvals', 'ab', 'archive', 'config'], true)) {
        $tab = 'journey';
    }
    $idQuery = trim((string)($_GET['q'] ?? ''));
    $showAllIds = !empty($_GET['all']);
    $idStats = cid_stats();
    $rawStats = raw_event_archive_stats();
    $loopStats = ul_loop_stats();
    $pendingDecisions = ul_decision_list('pending_approval', 50);
    $abList = ul_ab_list_experiments();
    $identities = $tab === 'identities' ? cid_canonical_search($idQuery, !$showAllIds && $idQuery === '', 100) : [];
    $journey = $tab === 'journey' ? ul_journey_detect_breakpoints(cid_canonical_search('', true, 500) ?: cid_canonical_list(500)) : null;
    $loops = $tab === 'loops' ? ul_loop_list(null, 50) : [];
    $scores = $tab === 'scoring' ? ul_score_list(100) : [];
    $decisions = $tab === 'approvals' ? ul_decision_list(null, 50) : [];
    $rawRows = $tab === 'archive' ? raw_event_archive_list([], 50) : [];
    $templates = ul_loop_builtin_templates();
    ?>
    <?php if (!$embedded): ?>
    <div class="of-flow-head" data-provider="userloop-engine">
      <div>
        <h1>触级 UserLoop · AI 旅程与个性化引擎</h1>
        <p class="sub">8 阶段旅程断点、Loop 验证态机（5 模板）、可解释 Churn/LTV/STO、AI 风险分级护栏、A/B 双比例 z 检验与原报文归档均在 OpenFlow SQLite 原生运行。</p>
      </div>
      <div style="display:flex;gap:6px;flex-wrap:wrap">
        <?php if (function_exists('admin_workspace_can') && admin_workspace_can('automation')): ?><a class="btn btn-ghost btn-sm" href="/automation">营销自动化 →</a><?php endif; ?>
        <?php if (function_exists('admin_workspace_can') && admin_workspace_can('insights')): ?><a class="btn btn-ghost btn-sm" href="/cdp">CDP 数据中台</a><?php endif; ?>
      </div>
    </div>
    <?php endif; ?>

    <?php if ($msg): ?><?=msg($msgType, $msg)?><?php endif; ?>

    <?php if ($renderKpis): ?>
    <div class="of-flow-kpis" data-provider="userloop-engine">
      <a class="of-flow-kpi" href="<?=htmlspecialchars($mkUrl([$tabParam => 'identities', 'all' => '1']))?>" style="text-decoration:none;color:inherit"><div class="k-l">UserLoop 主身份</div><div class="k-v"><?=number_format($idStats['canonical_profiles'])?></div></a>
      <a class="of-flow-kpi" href="<?=htmlspecialchars($mkUrl([$tabParam => 'identities']))?>" style="text-decoration:none;color:inherit"><div class="k-l">实名客户</div><div class="k-v"><?=number_format((int)($idStats['identified_users'] ?? 0))?></div></a>
      <a class="of-flow-kpi" href="<?=htmlspecialchars($mkUrl([$tabParam => 'journey']))?>" style="text-decoration:none;color:inherit"><div class="k-l">身份图谱映射</div><div class="k-v"><?=number_format($idStats['known_identities'])?></div></a>
      <a class="of-flow-kpi" href="<?=htmlspecialchars($mkUrl([$tabParam => 'archive']))?>" style="text-decoration:none;color:inherit"><div class="k-l">原报文归档</div><div class="k-v"><?=number_format($rawStats['total'])?></div></a>
      <a class="of-flow-kpi" href="<?=htmlspecialchars($mkUrl([$tabParam => 'loops']))?>" style="text-decoration:none;color:inherit"><div class="k-l">Loop 实例 / 有效率</div><div class="k-v"><?=$loopStats['total']?> <span class="k-s">· <?=$loopStats['verified_rate']?>%</span></div></a>
      <a class="of-flow-kpi" href="<?=htmlspecialchars($mkUrl([$tabParam => 'approvals']))?>" style="text-decoration:none;color:inherit"><div class="k-l">中风险待批 / A/B</div><div class="k-v"><?=count($pendingDecisions)?> <span class="k-s">/ <?=count($abList)?></span></div></a>
    </div>
    <?php endif; ?>

    <?php if ($renderTabs): ?>
    <nav class="of-flow-tabs">
      <a class="of-flow-tab <?=$tab === 'journey' ? 'on' : ''?>" href="<?=htmlspecialchars($mkUrl([$tabParam => 'journey']))?>">8 阶段旅程与断点</a>
      <a class="of-flow-tab <?=$tab === 'loops' ? 'on' : ''?>" href="<?=htmlspecialchars($mkUrl([$tabParam => 'loops']))?>">Loop 验证态机 (<?=$loopStats['total']?>)</a>
      <a class="of-flow-tab <?=$tab === 'scoring' ? 'on' : ''?>" href="<?=htmlspecialchars($mkUrl([$tabParam => 'scoring']))?>">Churn / LTV / STO</a>
      <a class="of-flow-tab <?=$tab === 'approvals' ? 'on' : ''?>" href="<?=htmlspecialchars($mkUrl([$tabParam => 'approvals']))?>">AI 风险审批 (<?=count($pendingDecisions)?>)</a>
      <a class="of-flow-tab <?=$tab === 'identities' ? 'on' : ''?>" href="<?=htmlspecialchars($mkUrl([$tabParam => 'identities']))?>">实名台账 (<?=number_format((int)($idStats['identified_users'] ?? 0))?>)</a>
      <a class="of-flow-tab <?=$tab === 'ab' ? 'on' : ''?>" href="<?=htmlspecialchars($mkUrl([$tabParam => 'ab']))?>">A/B z 检验</a>
      <a class="of-flow-tab <?=$tab === 'archive' ? 'on' : ''?>" href="<?=htmlspecialchars($mkUrl([$tabParam => 'archive']))?>">原报文归档 (<?=number_format($rawStats['total'])?>)</a>
      <a class="of-flow-tab <?=$tab === 'config' ? 'on' : ''?>" href="<?=htmlspecialchars($mkUrl([$tabParam => 'config']))?>">桥接配置</a>
    </nav>
    <?php endif; ?>

    <?php if ($tab === 'journey' && is_array($journey)): ?>
      <div class="card mb-4">
        <h2>8 阶段旅程分布（扫描最近 <?=$journey['total_users']?> 位主身份）</h2>
        <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(110px,1fr));gap:8px;margin-top:10px">
          <?php foreach (UL_JOURNEY_STAGES as $st): ?>
            <div style="padding:10px;border:1px solid var(--border);border-radius:10px;text-align:center">
              <div class="muted" style="font-size:12px"><?=htmlspecialchars($st)?></div>
              <div style="font-size:20px;font-weight:700"><?=(int)($journey['by_stage'][$st] ?? 0)?></div>
            </div>
          <?php endforeach; ?>
        </div>
      </div>
      <div class="card">
        <h2>三类断点检测（停滞 <?=$journey['by_type']['inactivity']?> · 漏斗流失 <?=$journey['by_type']['funnel_drop']?> · 沉默衰退 <?=$journey['by_type']['silence_decay']?>）</h2>
        <?php if (empty($journey['breakpoints'])): ?>
          <?=empty_state('当前未检测到高优旅程断点', '随着用户事件持续进入，系统会自动识别注册未激活、加购未付与沉默流失断点，并支持一键触发 Loop。', '查看实名台账', $mkUrl([$tabParam => 'identities']))?>
        <?php else: ?>
          <div class="of-flow-table-wrap"><table>
            <thead><tr><th>用户</th><th>当前阶段</th><th>断点类型</th><th>原因</th><th>建议模板</th><th>操作</th></tr></thead>
            <tbody>
              <?php foreach (array_slice($journey['breakpoints'], 0, 50) as $bp): ?>
              <tr>
                <td><code><?=htmlspecialchars((string)($bp['email'] ?: $bp['canonical_id']))?></code></td>
                <td><?=htmlspecialchars((string)$bp['stage'])?></td>
                <td><strong><?=htmlspecialchars((string)$bp['breakpoint_type'])?></strong> (<?=htmlspecialchars((string)$bp['severity'])?>)</td>
                <td><?=htmlspecialchars((string)$bp['reason'])?></td>
                <td><code><?=htmlspecialchars((string)$bp['suggested_template_id'])?></code></td>
                <td>
                  <form method="post" action="<?=htmlspecialchars($mkUrl([$tabParam => 'journey']))?>" style="display:inline">
                    <?=csrf_field()?>
                    <input type="hidden" name="ul_action" value="trigger_loop">
                    <input type="hidden" name="canonical_id" value="<?=htmlspecialchars((string)$bp['canonical_id'])?>">
                    <input type="hidden" name="template_id" value="<?=htmlspecialchars((string)$bp['suggested_template_id'])?>">
                    <button class="btn btn-primary btn-sm">触发 Loop</button>
                  </form>
                </td>
              </tr>
              <?php endforeach; ?>
            </tbody>
          </table></div>
        <?php endif; ?>
      </div>
    <?php elseif ($tab === 'loops'): ?>
      <div class="card mb-4">
        <h2>5 套内置增长 Loop 模板</h2>
        <table>
          <thead><tr><th>模板 ID</th><th>名称</th><th>目标事件</th><th>风险档</th><th>验证窗口 / 冷却期</th><th>说明</th></tr></thead>
          <tbody>
            <?php foreach ($templates as $tpl): ?>
            <tr>
              <td><code><?=htmlspecialchars((string)$tpl['id'])?></code></td>
              <td><?=htmlspecialchars((string)$tpl['name'])?></td>
              <td><code><?=htmlspecialchars((string)$tpl['goal_event'])?></code></td>
              <td><?=htmlspecialchars((string)$tpl['risk'])?></td>
              <td><?=(int)$tpl['verify_window_hours']?>h / <?=(int)$tpl['cooldown_hours']?>h</td>
              <td><?=htmlspecialchars((string)$tpl['description'])?></td>
            </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <div class="card">
        <h2>Loop 验证态机实例（pending → running → verifying → verified / failed）</h2>
        <?php if (!$loops): ?>
          <?=empty_state('暂无运行中的 Loop 实例', '在「8 阶段旅程与断点」检测到断点后可一键触发，或由自动化事件流自动触发。', '前往旅程断点', $mkUrl([$tabParam => 'journey']), '访客提交表单后自动发送欢迎邮件并跟进')?>
        <?php else: ?>
          <table>
            <thead><tr><th>Loop ID</th><th>模板</th><th>主身份</th><th>状态</th><th>目标事件</th><th>验证截止</th><th>操作</th></tr></thead>
            <tbody>
              <?php foreach ($loops as $lp): ?>
              <tr>
                <td><code><?=htmlspecialchars((string)$lp['id'])?></code></td>
                <td><code><?=htmlspecialchars((string)$lp['template_id'])?></code></td>
                <td><code><?=htmlspecialchars((string)$lp['canonical_id'])?></code></td>
                <td><strong><?=htmlspecialchars((string)$lp['status'])?></strong></td>
                <td><code><?=htmlspecialchars((string)$lp['goal_event'])?></code></td>
                <td><?=htmlspecialchars(substr((string)$lp['verify_before'], 0, 19))?></td>
                <td>
                  <?php if ($lp['status'] === 'pending'): ?>
                    <form method="post" action="<?=htmlspecialchars($mkUrl([$tabParam => 'loops']))?>" style="display:inline"><?=csrf_field()?><input type="hidden" name="ul_action" value="advance_loop"><input type="hidden" name="loop_id" value="<?=htmlspecialchars((string)$lp['id'])?>"><input type="hidden" name="next_status" value="running"><button class="btn btn-primary btn-sm">启动</button></form>
                  <?php elseif ($lp['status'] === 'running'): ?>
                    <form method="post" action="<?=htmlspecialchars($mkUrl([$tabParam => 'loops']))?>" style="display:inline"><?=csrf_field()?><input type="hidden" name="ul_action" value="advance_loop"><input type="hidden" name="loop_id" value="<?=htmlspecialchars((string)$lp['id'])?>"><input type="hidden" name="next_status" value="verifying"><button class="btn btn-primary btn-sm">进入验证</button></form>
                  <?php else: ?>
                    <span class="muted">—</span>
                  <?php endif; ?>
                </td>
              </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        <?php endif; ?>
      </div>
    <?php elseif ($tab === 'scoring'): ?>
      <div class="card">
        <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:12px">
          <h2 style="margin:0">可解释 Churn / LTV / Propensity / STO 评分榜</h2>
          <form method="post" action="<?=htmlspecialchars($mkUrl([$tabParam => 'scoring']))?>"><?=csrf_field()?><input type="hidden" name="ul_action" value="recompute_scores"><button class="btn btn-primary btn-sm">刷新全部评分</button></form>
        </div>
        <?php if (!$scores): ?>
          <?=empty_state('暂无评分记录', '点击右上角「刷新全部评分」立即基于 SQLite 身份档案生成可解释流失风险与最佳触达时段（STO）。', '查看实名台账', $mkUrl([$tabParam => 'identities']))?>
        <?php else: ?>
          <table>
            <thead><tr><th>主身份</th><th>分层</th><th>流失风险</th><th>LTV 分</th><th>意向分</th><th>STO 最佳时段</th><th>可解释依据</th></tr></thead>
            <tbody>
              <?php foreach ($scores as $sc): ?>
              <tr>
                <td><code><?=htmlspecialchars((string)$sc['canonical_id'])?></code></td>
                <td><strong><?=htmlspecialchars((string)$sc['tier'])?></strong></td>
                <td><?=number_format((float)$sc['churn'] * 100, 1)?>%</td>
                <td><?=number_format((float)$sc['ltv'] * 100, 1)?>%</td>
                <td><?=number_format((float)$sc['propensity'] * 100, 1)?>%</td>
                <td><?=$sc['best_hour'] !== null ? sprintf('%02d:00', (int)$sc['best_hour']) : '默认白天'?></td>
                <td style="font-size:12px"><?=htmlspecialchars(implode('；', array_slice((array)($sc['reasons']['churn'] ?? []), 0, 2)))?></td>
              </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        <?php endif; ?>
      </div>
    <?php elseif ($tab === 'approvals'): ?>
      <div class="card">
        <h2>AI 风险分级审批台（low 自动放行 · medium 人工审批 · high 自动阻断）</h2>
        <?php if (!$decisions): ?>
          <?=empty_state('暂无 AI 风险决策记录', '当 AI 增长引擎或 MCP 提交触达/激励提案时，低风险自动执行，中风险落此人工审批，高风险自动阻断并留痕。', '前往 Loop 验证态机', $mkUrl([$tabParam => 'loops']))?>
        <?php else: ?>
          <table>
            <thead><tr><th>决策 ID</th><th>动作 / 渠道</th><th>风险</th><th>状态</th><th>护栏原因</th><th>操作</th></tr></thead>
            <tbody>
              <?php foreach ($decisions as $dc): ?>
              <tr>
                <td><code><?=htmlspecialchars((string)$dc['id'])?></code></td>
                <td><?=htmlspecialchars((string)$dc['action_type'])?> / <?=htmlspecialchars((string)$dc['channel'])?></td>
                <td><strong><?=htmlspecialchars((string)$dc['risk'])?></strong></td>
                <td><?=htmlspecialchars((string)$dc['status'])?></td>
                <td style="font-size:12px"><?=htmlspecialchars(implode('；', (array)($dc['reasons'] ?? [])))?></td>
                <td>
                  <?php if ($dc['status'] === 'pending_approval'): ?>
                    <form method="post" action="<?=htmlspecialchars($mkUrl([$tabParam => 'approvals']))?>" style="display:inline"><?=csrf_field()?><input type="hidden" name="ul_action" value="approve_decision"><input type="hidden" name="decision_id" value="<?=htmlspecialchars((string)$dc['id'])?>"><button class="btn btn-primary btn-sm">批准</button></form>
                    <form method="post" action="<?=htmlspecialchars($mkUrl([$tabParam => 'approvals']))?>" style="display:inline"><?=csrf_field()?><input type="hidden" name="ul_action" value="reject_decision"><input type="hidden" name="decision_id" value="<?=htmlspecialchars((string)$dc['id'])?>"><button class="btn btn-ghost btn-sm">驳回</button></form>
                  <?php else: ?>
                    <span class="muted"><?=htmlspecialchars((string)($dc['operator'] ?: '自动护栏'))?></span>
                  <?php endif; ?>
                </td>
              </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        <?php endif; ?>
      </div>
    <?php elseif ($tab === 'ab'): ?>
      <div class="card mb-4">
        <h2>双比例 z 检验即时计算器</h2>
        <form method="post" action="<?=htmlspecialchars($mkUrl([$tabParam => 'ab']))?>" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(130px,1fr));gap:10px;align-items:end">
          <?=csrf_field()?>
          <input type="hidden" name="ul_action" value="ab_ztest_calc">
          <div class="field"><label>对照组 A 样本</label><input type="number" name="n_a" value="<?=htmlspecialchars((string)($_POST['n_a'] ?? '200'))?>"></div>
          <div class="field"><label>对照组 A 转化</label><input type="number" name="c_a" value="<?=htmlspecialchars((string)($_POST['c_a'] ?? '24'))?>"></div>
          <div class="field"><label>实验组 B 样本</label><input type="number" name="n_b" value="<?=htmlspecialchars((string)($_POST['n_b'] ?? '200'))?>"></div>
          <div class="field"><label>实验组 B 转化</label><input type="number" name="c_b" value="<?=htmlspecialchars((string)($_POST['c_b'] ?? '42'))?>"></div>
          <div class="field"><label>置信水平</label><input type="text" name="confidence" value="<?=htmlspecialchars((string)($_POST['confidence'] ?? '0.95'))?>"></div>
          <button class="btn btn-primary">计算 z 检验</button>
        </form>
        <?php if (is_array($abCalcResult)): ?>
          <div style="margin-top:12px;padding:12px;border:1px solid var(--border);border-radius:10px">
            <strong><?=htmlspecialchars((string)$abCalcResult['summary'])?></strong>
            <div class="muted" style="margin-top:6px;font-size:13px">
              A 转化率 <?=$abCalcResult['rate_a']?>% · B 转化率 <?=$abCalcResult['rate_b']?>% · z=<?=$abCalcResult['z_score'] ?? '-'?> · p=<?=$abCalcResult['p_value'] ?? '-'?>
              <?php if (is_array($abCalcResult['ci'])): ?> · 差值区间 [<?=$abCalcResult['ci'][0]?>%, <?=$abCalcResult['ci'][1]?>%]<?php endif; ?>
              <?php if ($abCalcResult['required_sample_per_arm']): ?> · 建议每组样本 ≥ <?=$abCalcResult['required_sample_per_arm']?><?php endif; ?>
            </div>
          </div>
        <?php endif; ?>
      </div>
      <div class="card">
        <h2>UserLoop 原生实验清单（<?=count($abList)?>）</h2>
        <form method="post" action="<?=htmlspecialchars($mkUrl([$tabParam => 'ab']))?>" style="display:flex;gap:8px;flex-wrap:wrap;margin-bottom:12px">
          <?=csrf_field()?>
          <input type="hidden" name="ul_action" value="ab_create">
          <input name="exp_name" placeholder="新建实验名称（如：欢迎邮件 CTA 紧迫感）" style="min-width:240px">
          <input name="channel" value="email" placeholder="渠道" style="width:100px">
          <input name="goal_event" value="activation" placeholder="目标事件" style="width:120px">
          <button class="btn btn-primary btn-sm">新建实验</button>
        </form>
        <?php if ($abList): ?>
          <table>
            <thead><tr><th>实验</th><th>渠道 / 目标</th><th>A (转化/样本)</th><th>B (转化/样本)</th><th>z / p</th><th>结论</th></tr></thead>
            <tbody>
              <?php foreach ($abList as $item): $ex = $item['experiment']; $st = $item['stats']; ?>
              <tr>
                <td><strong><?=htmlspecialchars((string)$ex['name'])?></strong><br><code style="font-size:11px"><?=htmlspecialchars((string)$ex['id'])?></code></td>
                <td><?=htmlspecialchars((string)$ex['channel'])?> / <code><?=htmlspecialchars((string)$ex['goal_event'])?></code></td>
                <td><?=$st['c_a']?> / <?=$st['n_a']?> (<?=$st['rate_a']?>%)</td>
                <td><?=$st['c_b']?> / <?=$st['n_b']?> (<?=$st['rate_b']?>%)</td>
                <td><?=$st['z_score'] ?? '-'?> / <?=$st['p_value'] ?? '-'?></td>
                <td><?=htmlspecialchars((string)$st['summary'])?></td>
              </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        <?php endif; ?>
      </div>
    <?php elseif ($tab === 'archive'): ?>
      <div class="card">
        <h2>原报文只读归档（<code>cdp_raw_events</code>）</h2>
        <?php if ($rawStats['by_source']): ?>
          <p class="sub">来源分布：<?php foreach ($rawStats['by_source'] as $src => $cnt): ?><code><?=htmlspecialchars($src)?>: <?=number_format($cnt)?></code> <?php endforeach; ?></p>
        <?php endif; ?>
        <?php if (!$rawRows): ?>
          <?php $__ulCanCdp = function_exists('admin_workspace_can') && admin_workspace_can('insights'); ?>
          <?=empty_state('暂无原报文归档', '通过 /api/webhook 或 scripts/import-userloop.php 接入多源事件后，原始 JSON 会自动只读归档于此。', $__ulCanCdp ? '查看 CDP 数据中台' : '', $__ulCanCdp ? '/cdp' : '')?>
        <?php else: ?>
          <table>
            <thead><tr><th>归档键</th><th>来源</th><th>事件</th><th>Distinct ID</th><th>原始时间</th></tr></thead>
            <tbody>
              <?php foreach ($rawRows as $rr): ?>
              <tr>
                <td><code><?=htmlspecialchars(mb_substr((string)($rr['archive_key'] ?? ''), 0, 48))?></code></td>
                <td><?=htmlspecialchars((string)($rr['source'] ?? ''))?></td>
                <td><?=htmlspecialchars((string)($rr['event_name'] ?? ''))?></td>
                <td><code><?=htmlspecialchars((string)($rr['distinct_id'] ?? ''))?></code></td>
                <td><?=htmlspecialchars(substr((string)($rr['received_at'] ?? ''), 0, 19))?></td>
              </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        <?php endif; ?>
      </div>
    <?php elseif ($tab === 'config'): ?>
      <div class="card">
        <h2>UserLoop 过渡桥接配置（可选，留空即纯 OpenFlow 原生运行）</h2>
        <form method="post" action="<?=htmlspecialchars($mkUrl([$tabParam => 'config']))?>">
          <?=csrf_field()?>
          <input type="hidden" name="ul_action" value="save_config">
          <div class="field"><label>外部上游地址（旧实例下线后留空）</label><input name="upstream" value="<?=htmlspecialchars((string)($cfg['upstream'] ?? ''))?>" placeholder="留空表示纯原生运行"></div>
          <div class="field"><label>公开访问地址（仅用于旧 track.js 过渡）</label><input name="public_url" value="<?=htmlspecialchars((string)($cfg['public_url'] ?? ''))?>" placeholder=""></div>
          <div class="field"><label>UserLoop API Token（X-UserLoop-Token）</label><input type="password" name="api_token" value="<?=htmlspecialchars((string)($cfg['api_token'] ?? ''))?>"></div>
          <div class="field"><label>触达桥接密钥（X-UserLoop-Bridge）</label><input type="password" name="bridge_token" value="<?=htmlspecialchars((string)($cfg['bridge_token'] ?? ''))?>"></div>
          <label style="display:block;margin:8px 0"><input type="checkbox" name="forward_events" <?=!empty($cfg['forward_events']) ? 'checked' : ''?>> 启用 CDP 事件与实名档案旁路推送至外部 UserLoop</label>
          <label style="display:block;margin:8px 0"><input type="checkbox" name="inject_tracker" <?=!empty($cfg['inject_tracker']) ? 'checked' : ''?>> 在前台页面注入外部 UserLoop <code>track.js</code></label>
          <button class="btn btn-primary">保存配置</button>
        </form>
      </div>
    <?php else: ?>
      <div class="card">
        <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px;margin-bottom:12px">
          <h2 style="margin:0">自动实名归因台账（实名 <?=number_format((int)($idStats['identified_users'] ?? 0))?> / 总主身份 <?=number_format($idStats['canonical_profiles'])?>）</h2>
          <form method="get" action="<?=htmlspecialchars($baseUrl)?>" style="display:flex;gap:6px;align-items:center;flex-wrap:wrap">
            <input type="hidden" name="<?=htmlspecialchars($tabParam)?>" value="identities">
            <input name="q" value="<?=htmlspecialchars($idQuery)?>" placeholder="搜邮箱 / 手机 / distinct_id" style="min-width:200px">
            <button class="btn btn-primary btn-sm">搜索</button>
            <?php if (!$showAllIds && $idQuery === ''): ?>
              <a class="btn btn-ghost btn-sm" href="<?=htmlspecialchars($mkUrl([$tabParam => 'identities', 'all' => '1']))?>">看全部访客</a>
            <?php else: ?>
              <a class="btn btn-ghost btn-sm" href="<?=htmlspecialchars($mkUrl([$tabParam => 'identities']))?>">仅看实名</a>
            <?php endif; ?>
          </form>
        </div>
        <?php if (!$identities): ?>
          <?=empty_state('暂无匹配档案', '可切换到「看全部访客」查看匿名流量，或等待成交/留资事件自动沉淀实名档案。', '查看全部访客', $mkUrl([$tabParam => 'identities', 'all' => '1']))?>
        <?php else: ?>
          <div class="of-flow-table-wrap"><table>
            <thead><tr><th>邮箱 / 手机号 / 主键</th><th>Distinct ID</th><th>阶段</th><th>来源链路</th><th>次数</th><th>更新时间</th></tr></thead>
            <tbody>
              <?php foreach ($identities as $row): ?>
              <tr>
                <td><?=htmlspecialchars((string)(($row['email'] ?? '') ?: ($row['phone'] ?? '') ?: ($row['key'] ?? $row['canonical_id'] ?? '')))?></td>
                <td><code><?=htmlspecialchars((string)($row['distinct_id'] ?? ''))?></code></td>
                <td><?=htmlspecialchars((string)($row['stage'] ?? 'visitor'))?></td>
                <td><?=htmlspecialchars(implode(', ', (array)($row['sources'] ?? [])))?></td>
                <td><?=(int)($row['event_count'] ?? 1)?></td>
                <td><?=htmlspecialchars(substr((string)($row['updated_at'] ?? ''), 0, 19))?></td>
              </tr>
              <?php endforeach; ?>
            </tbody>
          </table></div>
        <?php endif; ?>
      </div>
    <?php endif; ?>
    <?php
}
