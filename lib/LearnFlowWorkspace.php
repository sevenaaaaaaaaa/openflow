<?php
declare(strict_types=1);
/**
 * 林下学院训练营与学籍（LearnFlow） — 原生内嵌工作台
 *
 * 直接融合在「学院与活动」（/manage-courses 与 /manage-events）中，
 * 同时兼容 /plugin-admin/learnflow-academy 独立访问（复用同一渲染函数，零重复代码）。
 */

require_once __DIR__ . '/FamilyBridge.php';
require_once __DIR__ . '/LearnFlowAcademy.php';

/**
 * 处理林下学院训练营/学籍 POST 表单动作。
 *
 * @return array{msg:string,type:string,signed_demo:?array<string,mixed>}
 */
function learnflow_handle_post(): array {
    $PID = 'learnflow-academy';
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !isset($_POST['lf_action'])) {
        return ['msg' => '', 'type' => 'success', 'signed_demo' => null];
    }
    csrf_verify();
    $act = (string)$_POST['lf_action'];
    $msg = '';
    $msgType = 'success';
    $signedDemo = null;

    if ($act === 'save_config') {
        $rawMap = trim((string)($_POST['sku_course_map'] ?? ''));
        $map = [];
        foreach (preg_split('/\r?\n/', $rawMap) ?: [] as $line) {
            if (!str_contains($line, '=')) continue;
            [$k, $v] = array_map('trim', explode('=', $line, 2));
            if ($k !== '' && $v !== '') $map[$k] = $v;
        }
        $cfg = [
            'upstream'       => rtrim(trim((string)($_POST['upstream'] ?? '')), '/'),
            'secret'         => trim((string)($_POST['secret'] ?? '')),
            'sku_course_map' => $map,
        ];
        FamilyBridge::saveConfig($PID, $cfg);
        $msg = '林下学院配置与 SKU 映射已保存。';
    } elseif ($act === 'manual_enroll') {
        $email = (string)($_POST['email'] ?? '');
        $courseSlug = (string)($_POST['course_slug'] ?? '');
        $r = function_exists('learnflow_upsert_enrollment')
            ? learnflow_upsert_enrollment($email, $courseSlug, 'active', ['source' => 'admin:manual'])
            : lf_enrollment_upsert($email, $courseSlug, 'active', ['source' => 'admin:manual']);
        $msgType = !empty($r['ok']) ? 'success' : 'error';
        $msg = !empty($r['ok']) ? '已手工开课入学。' : ('开课失败：' . (string)($r['error'] ?? ''));
    } elseif ($act === 'create_camp') {
        $tasks = array_values(array_filter(array_map('trim', preg_split('/\r?\n/', (string)($_POST['daily_tasks'] ?? '')) ?: [])));
        $r = lf_camp_save([
            'title'       => (string)($_POST['title'] ?? ''),
            'course_slug' => (string)($_POST['course_slug'] ?? ''),
            'start_date'  => (string)($_POST['start_date'] ?? date('Y-m-d')),
            'end_date'    => (string)($_POST['end_date'] ?? ''),
            'daily_tasks' => $tasks,
        ]);
        $msgType = !empty($r['ok']) ? 'success' : 'error';
        $msg = !empty($r['ok']) ? '已创建训练营班期。' : ('创建失败：' . (string)($r['error'] ?? ''));
    } elseif ($act === 'review_checkin') {
        $r = lf_checkin_review(
            (string)($_POST['camp_id'] ?? ''),
            (string)($_POST['email'] ?? ''),
            (int)($_POST['day_no'] ?? 1),
            (string)($_POST['role'] ?? 'instructor'),
            (string)($_POST['comment'] ?? ''),
            ($_POST['score'] ?? '') !== '' ? (int)$_POST['score'] : null
        );
        $msgType = !empty($r['ok']) ? 'success' : 'error';
        $msg = !empty($r['ok']) ? '已记录双点评。' : ('点评失败：' . (string)($r['error'] ?? ''));
    } elseif ($act === 'submit_checkin') {
        $r = lf_checkin_submit(
            trim((string)($_POST['camp_id'] ?? '')),
            trim((string)($_POST['email'] ?? '')),
            max(1, (int)($_POST['day_no'] ?? 1)),
            trim((string)($_POST['content'] ?? ''))
        );
        $msgType = !empty($r['ok']) ? 'success' : 'error';
        $msg = !empty($r['ok']) ? '已登记学员打卡记录。' : ('打卡登记失败：' . (string)($r['error'] ?? ''));
    } elseif ($act === 'save_quiz') {
        $rawQs = preg_split('/\r?\n/', trim((string)($_POST['questions_text'] ?? ''))) ?: [];
        $questions = [];
        foreach ($rawQs as $line) {
            $line = trim($line);
            if ($line === '') continue;
            $parts = array_map('trim', explode('|', $line));
            if (count($parts) < 3) continue;
            $opts = array_values(array_filter(array_map('trim', explode(';', $parts[1])), static fn($x) => $x !== ''));
            if (!$opts) continue;
            $questions[] = ['q' => $parts[0], 'options' => $opts, 'answer' => (string)$parts[2]];
        }
        $r = lf_quiz_save([
            'course_slug' => trim((string)($_POST['course_slug'] ?? '')),
            'title'       => trim((string)($_POST['title'] ?? '')),
            'pass_score'  => (int)($_POST['pass_score'] ?? 60),
            'is_final'    => !empty($_POST['is_final']),
            'questions'   => $questions,
        ]);
        $msgType = !empty($r['ok']) ? 'success' : 'error';
        $msg = !empty($r['ok']) ? ('测验已保存：' . (string)$r['quiz_id']) : ('保存测验失败：' . (string)($r['error'] ?? ''));
    } elseif ($act === 'sign_media') {
        $signedDemo = lf_sign_media_url((string)($_POST['media_path'] ?? '/uploads/lesson.m3u8'), (string)($_POST['email'] ?? 'student@example.com'), (int)($_POST['ttl'] ?? 3600));
        $msg = '已生成带学员水印的防盗签名链接。';
    }

    if (function_exists('admin_workspace_prg')) {
        admin_workspace_prg($msgType, $msg, is_array($signedDemo) ? ['signed_demo' => $signedDemo] : []);
    }

    return ['msg' => $msg, 'type' => $msgType, 'signed_demo' => $signedDemo];
}

/**
 * 渲染林下学院 LearnFlow 训练营与学籍工作台。
 *
 * @param array{
 *   base_url?:string,
 *   tab_param?:string,
 *   tab?:string,
 *   embedded?:bool,
 *   render_tabs?:bool,
 *   post_result?:array{msg:string,type:string,signed_demo:?array<string,mixed>}
 * } $opts
 */
function learnflow_render_workspace(array $opts = []): void {
    $PID = 'learnflow-academy';
    $baseUrl = (string)($opts['base_url'] ?? '/manage-courses');
    $tabParam = (string)($opts['tab_param'] ?? 'tab');
    $embedded = (bool)($opts['embedded'] ?? true);
    $renderTabs = (bool)($opts['render_tabs'] ?? !$embedded);

    $mkUrl = static function (array $params = []) use ($baseUrl): string {
        $q = array_filter($params, static fn($v) => $v !== '' && $v !== null);
        if (!$q) return $baseUrl;
        $sep = str_contains($baseUrl, '?') ? '&' : '?';
        return $baseUrl . $sep . http_build_query($q);
    };

    $postRes = isset($opts['post_result']) && is_array($opts['post_result'])
        ? $opts['post_result']
        : learnflow_handle_post();
    $msg = (string)($postRes['msg'] ?? '');
    $msgType = (string)($postRes['type'] ?? 'success');
    $signedDemoRaw = $postRes['signed_demo'] ?? (function_exists('flash_extra') ? flash_extra('signed_demo') : null);
    $signedDemo = is_array($signedDemoRaw) ? $signedDemoRaw : null;

    $cfg = FamilyBridge::config($PID);
    $tab = (string)($opts['tab'] ?? $_GET[$tabParam] ?? 'enrollments');
    if (!in_array($tab, ['enrollments', 'camps', 'health', 'media', 'config'], true)) {
        $tab = 'enrollments';
    }
    $enrollments = lf_enrollment_list('', '', 200);
    $camps = lf_camp_list();
    $checkins = $tab === 'camps' ? lf_checkin_list('', 50) : [];
    $quizzes = ($tab === 'camps' && function_exists('lf_quiz_list')) ? lf_quiz_list('', 50) : [];
    $quizAttempts = ($tab === 'camps' && function_exists('lf_quiz_attempts_list')) ? lf_quiz_attempts_list('', 50) : [];
    $health = lf_daily_health_check(3);
    $skuLines = [];
    foreach ((array)($cfg['sku_course_map'] ?? []) as $k => $v) $skuLines[] = $k . '=' . $v;
    ?>
    <?php if (!$embedded): ?>
    <div class="of-flow-head" data-provider="learnflow-academy">
      <div>
        <h1>林下学院 LearnFlow · 原生课程与训练营</h1>
        <p class="sub">学籍唯一真源收编至 OpenFlow SQLite：PayFlow 成交自动开课/退款撤权、训练营打卡双点评、测验自动出防伪证书、防盗水印签名与每日自我体检。</p>
      </div>
      <div style="display:flex;gap:6px;flex-wrap:wrap">
        <a class="btn btn-ghost btn-sm" href="/manage-events">活动管理</a>
        <a class="btn btn-ghost btn-sm" href="/manage-courses">← 返回课程管理</a>
      </div>
    </div>
    <?php endif; ?>

    <?php if ($msg): ?><?=msg($msgType, $msg)?><?php endif; ?>

    <div class="of-flow-kpis" data-provider="learnflow-academy">
      <a class="of-flow-kpi" href="<?=htmlspecialchars($mkUrl([$tabParam => 'enrollments']))?>" style="text-decoration:none;color:inherit"><div class="k-l">LearnFlow 在读学籍</div><div class="k-v"><?=$health['total_active']?></div></a>
      <a class="of-flow-kpi" href="<?=htmlspecialchars($mkUrl([$tabParam => 'enrollments']))?>" style="text-decoration:none;color:inherit"><div class="k-l">已结业 / 完课率</div><div class="k-v"><?=$health['completed']?> <span class="k-s">· <?=$health['completion_rate']?>%</span></div></a>
      <a class="of-flow-kpi" href="<?=htmlspecialchars($mkUrl([$tabParam => 'camps']))?>" style="text-decoration:none;color:inherit"><div class="k-l">训练营班期</div><div class="k-v"><?=count($camps)?></div></a>
      <a class="of-flow-kpi" href="<?=htmlspecialchars($mkUrl([$tabParam => 'health']))?>" style="text-decoration:none;color:inherit"><div class="k-l">风险停滞学员</div><div class="k-v"><?=count($health['risk_students'])?></div></a>
    </div>

    <?php if ($renderTabs): ?>
    <nav class="of-flow-tabs">
      <a class="of-flow-tab <?=$tab === 'enrollments' ? 'on' : ''?>" href="<?=htmlspecialchars($mkUrl([$tabParam => 'enrollments']))?>">学籍与导出 (<?=count($enrollments)?>)</a>
      <a class="of-flow-tab <?=$tab === 'camps' ? 'on' : ''?>" href="<?=htmlspecialchars($mkUrl([$tabParam => 'camps']))?>">训练营与双点评 (<?=count($camps)?>)</a>
      <a class="of-flow-tab <?=$tab === 'health' ? 'on' : ''?>" href="<?=htmlspecialchars($mkUrl([$tabParam => 'health']))?>">每日体检与风险学员 (<?=count($health['risk_students'])?>)</a>
      <a class="of-flow-tab <?=$tab === 'media' ? 'on' : ''?>" href="<?=htmlspecialchars($mkUrl([$tabParam => 'media']))?>">防盗水印签名</a>
      <a class="of-flow-tab <?=$tab === 'config' ? 'on' : ''?>" href="<?=htmlspecialchars($mkUrl([$tabParam => 'config']))?>">SKU 映射与配置</a>
    </nav>
    <?php endif; ?>

    <?php if ($tab === 'camps'): ?>
      <div class="card mb-4">
        <div style="display:flex;justify-content:space-between;align-items:center;gap:8px;flex-wrap:wrap;margin-bottom:10px">
          <h2 style="margin:0">开营与每日任务编排</h2>
          <a class="btn btn-ghost btn-sm" href="/manage-events">联动活动 / 线下工作坊 →</a>
        </div>
        <form method="post" action="<?=htmlspecialchars($mkUrl([$tabParam => 'camps']))?>" style="display:grid;gap:8px">
          <?=csrf_field()?>
          <input type="hidden" name="lf_action" value="create_camp">
          <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(170px,1fr));gap:8px">
            <input name="title" placeholder="训练营名称（如：增长实战营 第 3 期）" required>
            <input name="course_slug" placeholder="关联课程 slug（如 growth-camp）" required>
            <input type="date" name="start_date" value="<?=date('Y-m-d')?>">
            <input type="date" name="end_date" value="<?=date('Y-m-d', strtotime('+14 days'))?>">
          </div>
          <textarea name="daily_tasks" rows="3" placeholder="每日任务（每行一天，如 Day 1: 完成站点 CDP 诊断）"></textarea>
          <button class="btn btn-primary btn-sm" style="width:fit-content">创建 / 更新训练营</button>
        </form>
      </div>
      <?php if ($camps): ?>
      <div class="card mb-4">
        <h2>已开办训练营班期（<?=count($camps)?>）</h2>
        <table>
          <thead><tr><th>训练营名称</th><th>关联课程</th><th>周期</th><th>每日任务数</th></tr></thead>
          <tbody>
            <?php foreach ($camps as $cp): ?>
            <tr>
              <td><strong><?=htmlspecialchars((string)($cp['title'] ?? ''))?></strong></td>
              <td><code><?=htmlspecialchars((string)($cp['course_slug'] ?? ''))?></code></td>
              <td><?=htmlspecialchars((string)($cp['start_date'] ?? ''))?> ~ <?=htmlspecialchars((string)($cp['end_date'] ?? ''))?></td>
              <td><?=count((array)($cp['daily_tasks'] ?? []))?> 天</td>
            </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <?php endif; ?>
      <div class="card mb-4">
        <h2>林下学院 LearnFlow · 作业打卡与双点评（讲师点评 + 同学互评）</h2>
        <details style="margin-bottom:10px">
          <summary class="btn btn-ghost btn-sm" style="cursor:pointer;list-style:none">+ 后台补录学员打卡</summary>
          <form method="post" action="<?=htmlspecialchars($mkUrl([$tabParam => 'camps']))?>" style="display:grid;gap:8px;margin-top:8px">
            <?=csrf_field()?>
            <input type="hidden" name="lf_action" value="submit_checkin">
            <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(160px,1fr));gap:8px">
              <select name="camp_id" required>
                <option value="">选择训练营…</option>
                <?php foreach ($camps as $cp): ?>
                  <option value="<?=htmlspecialchars((string)($cp['id'] ?? ''))?>"><?=htmlspecialchars((string)($cp['title'] ?? ''))?></option>
                <?php endforeach; ?>
              </select>
              <input type="email" name="email" placeholder="学员邮箱" required>
              <input type="number" name="day_no" min="1" value="1" placeholder="Day 编号">
            </div>
            <textarea name="content" rows="2" placeholder="打卡内容 / 作业链接" required></textarea>
            <button class="btn btn-primary btn-sm" style="width:fit-content">记录打卡</button>
          </form>
        </details>
        <?php if (!$checkins): ?>
          <?=empty_state('暂无打卡作业', '学员提交训练营每日任务后将展示于此，支持讲师打分与同学互评双点评。', '查看课程目录', '/manage-courses')?>
        <?php else: ?>
          <div class="of-flow-table-wrap"><table>
            <thead><tr><th>学员</th><th>Day</th><th>作业摘要</th><th>讲师点评 / 分数</th><th>同学互评</th><th>操作</th></tr></thead>
            <tbody>
              <?php foreach ($checkins as $ck): ?>
              <tr>
                <td><?=htmlspecialchars((string)$ck['email'])?></td>
                <td>Day <?=(int)$ck['day_no']?></td>
                <td><?=htmlspecialchars(mb_substr((string)$ck['content'], 0, 80))?></td>
                <td><?=htmlspecialchars((string)($ck['instructor_review'] ?: '待点评'))?> (<?=(int)$ck['score']?>)</td>
                <td><?=htmlspecialchars((string)($ck['peer_review'] ?: '待互评'))?></td>
                <td>
                  <details>
                    <summary class="btn btn-ghost btn-sm" style="cursor:pointer;list-style:none">双点评</summary>
                    <form method="post" action="<?=htmlspecialchars($mkUrl([$tabParam => 'camps']))?>" style="display:grid;gap:6px;margin-top:6px;min-width:220px">
                      <?=csrf_field()?>
                      <input type="hidden" name="lf_action" value="review_checkin">
                      <input type="hidden" name="camp_id" value="<?=htmlspecialchars((string)($ck['camp_id'] ?? ''))?>">
                      <input type="hidden" name="email" value="<?=htmlspecialchars((string)$ck['email'])?>">
                      <input type="hidden" name="day_no" value="<?=(int)$ck['day_no']?>">
                      <select name="role">
                        <option value="instructor">讲师点评</option>
                        <option value="peer">同学互评</option>
                      </select>
                      <input type="number" name="score" min="0" max="100" value="<?=(int)($ck['score'] ?: 90)?>" placeholder="分数 (0-100)">
                      <input name="comment" placeholder="输入点评反馈…" required>
                      <button class="btn btn-primary btn-sm">提交点评</button>
                    </form>
                  </details>
                </td>
              </tr>
              <?php endforeach; ?>
            </tbody>
          </table></div>
        <?php endif; ?>
      </div>
      <div class="card">
        <h2>章节测验与结业测验管理（及格自动触发防伪证书，<?=count($quizzes)?>）</h2>
        <form method="post" action="<?=htmlspecialchars($mkUrl([$tabParam => 'camps']))?>" style="display:grid;gap:8px;margin-bottom:14px">
          <?=csrf_field()?>
          <input type="hidden" name="lf_action" value="save_quiz">
          <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(160px,1fr));gap:8px">
            <input name="course_slug" placeholder="关联课程 slug（如 growth-camp）" required>
            <input name="title" placeholder="测验名称（如：结业综合测验）" required>
            <input type="number" name="pass_score" min="1" max="100" value="60" placeholder="及格分 (1-100)">
            <label style="display:flex;align-items:center;gap:6px;font-size:13px"><input type="checkbox" name="is_final" value="1"> 结业测验（及格自动出证）</label>
          </div>
          <textarea name="questions_text" rows="3" placeholder="每行一题：题干 | 选项0;选项1;选项2 | 正确选项索引（如 0）" required></textarea>
          <button class="btn btn-primary btn-sm" style="width:fit-content">保存测验</button>
        </form>
        <?php if ($quizzes): ?>
          <table class="mb-4">
            <thead><tr><th>测验名称</th><th>课程</th><th>类型</th><th>及格线</th><th>题数</th></tr></thead>
            <tbody>
              <?php foreach ($quizzes as $qz): ?>
              <tr>
                <td><strong><?=htmlspecialchars((string)$qz['title'])?></strong></td>
                <td><code><?=htmlspecialchars((string)$qz['course_slug'])?></code></td>
                <td><span class="badge <?=!empty($qz['is_final']) ? 'badge-green' : 'badge-gray'?>"><?=!empty($qz['is_final']) ? '结业测验' : '章节测验'?></span></td>
                <td><?=(int)$qz['pass_score']?> 分</td>
                <td><?=count((array)($qz['questions'] ?? []))?> 题</td>
              </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        <?php endif; ?>
        <?php if ($quizAttempts): ?>
          <h3 style="margin:10px 0 6px;font-size:14px">最近作答记录（<?=count($quizAttempts)?>）</h3>
          <table>
            <thead><tr><th>测验 ID</th><th>学员</th><th>分数</th><th>结果</th><th>提交时间</th></tr></thead>
            <tbody>
              <?php foreach ($quizAttempts as $qa): ?>
              <tr>
                <td><code><?=htmlspecialchars((string)$qa['quiz_id'])?></code></td>
                <td><?=htmlspecialchars((string)$qa['email'])?></td>
                <td><?=(int)$qa['score']?> 分</td>
                <td><span class="badge <?=!empty($qa['passed']) ? 'badge-green' : 'badge-gray'?>"><?=!empty($qa['passed']) ? '通过' : '未通过'?></span></td>
                <td class="text-sm text-muted"><?=htmlspecialchars(substr((string)$qa['created_at'], 0, 19))?></td>
              </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        <?php endif; ?>
      </div>
    <?php elseif ($tab === 'health'): ?>
      <div class="card">
        <h2>每日自我体检 · 风险停滞学员与护栏提案（<?=count($health['risk_students'])?>）</h2>
        <?php if (empty($health['risk_students'])): ?>
          <?=empty_state('当前无风险停滞学员', '所有在读学员均保持活跃进度或已顺利结业。', '查看学籍列表', $mkUrl([$tabParam => 'enrollments']))?>
        <?php else: ?>
          <table>
            <thead><tr><th>学员</th><th>课程</th><th>进度</th><th>停滞原因</th><th>AI 护栏决策</th></tr></thead>
            <tbody>
              <?php foreach ($health['risk_students'] as $i => $rs): $prop = $health['proposals'][$i] ?? []; ?>
              <tr>
                <td><?=htmlspecialchars((string)$rs['email'])?></td>
                <td><code><?=htmlspecialchars((string)$rs['course_slug'])?></code></td>
                <td><?=(int)$rs['progress']?>%</td>
                <td><?=htmlspecialchars((string)$rs['reason'])?></td>
                <td><strong><?=htmlspecialchars((string)($prop['decision'] ?? 'pending'))?></strong> (<?=htmlspecialchars((string)($prop['risk'] ?? 'low'))?>)</td>
              </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        <?php endif; ?>
      </div>
    <?php elseif ($tab === 'media'): ?>
      <div class="card">
        <h2>防盗水印与限时签名 URL（HMAC-SHA256）</h2>
        <form method="post" action="<?=htmlspecialchars($mkUrl([$tabParam => 'media']))?>" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(180px,1fr));gap:8px;align-items:end">
          <?=csrf_field()?>
          <input type="hidden" name="lf_action" value="sign_media">
          <div class="field"><label>媒体路径（HLS / 视频 / PDF）</label><input name="media_path" value="/uploads/courses/demo.m3u8"></div>
          <div class="field"><label>学员邮箱水印</label><input name="email" value="learner@example.com"></div>
          <div class="field"><label>有效期（秒）</label><input type="number" name="ttl" value="3600"></div>
          <button class="btn btn-primary btn-sm">生成签名链接</button>
        </form>
        <?php if (is_array($signedDemo)): ?>
          <div style="margin-top:12px;padding:10px;border:1px solid var(--border);border-radius:10px;word-break:break-all;font-size:12px">
            <strong>签名 URL：</strong><code><?=htmlspecialchars((string)$signedDemo['url'])?></code>
          </div>
        <?php endif; ?>
      </div>
    <?php elseif ($tab === 'config'): ?>
      <div class="card">
        <h2>PayFlow SKU → 课程自动开课映射与密钥</h2>
        <form method="post" action="<?=htmlspecialchars($mkUrl([$tabParam => 'config']))?>">
          <?=csrf_field()?>
          <input type="hidden" name="lf_action" value="save_config">
          <div class="field"><label>SKU → 课程 Slug 映射（每行一条 <code>sku=course-slug</code>）</label><textarea name="sku_course_map" rows="5" placeholder="ai-bootcamp=course-ai-growth"><?=htmlspecialchars(implode("\n", $skuLines))?></textarea></div>
          <div class="field"><label>Webhook / API 共享密钥</label><input type="password" name="secret" value="<?=htmlspecialchars((string)($cfg['secret'] ?? ''))?>"></div>
          <div class="field"><label>可选外部上游地址（纯原生运行留空）</label><input name="upstream" value="<?=htmlspecialchars((string)($cfg['upstream'] ?? ''))?>" placeholder="留空表示纯 OpenFlow 原生运行"></div>
          <button class="btn btn-primary">保存配置</button>
        </form>
      </div>
    <?php else: ?>
      <div class="card mb-4">
        <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px">
          <form method="post" action="<?=htmlspecialchars($mkUrl([$tabParam => 'enrollments']))?>" style="display:flex;gap:8px;flex-wrap:wrap">
            <?=csrf_field()?>
            <input type="hidden" name="lf_action" value="manual_enroll">
            <input type="email" name="email" placeholder="学员邮箱" required>
            <input name="course_slug" placeholder="课程 slug" required>
            <button class="btn btn-primary btn-sm">+ 手工开课</button>
          </form>
          <a class="btn btn-ghost btn-sm" href="/api/plugin/learnflow-academy/export-csv">导出学籍 CSV ↘</a>
        </div>
      </div>
      <div class="card">
        <h2>学籍台账（SQLite 唯一真源 · <?=count($enrollments)?>）</h2>
        <?php if (!$enrollments): ?>
          <?=empty_state('暂无学籍记录', '开启 PayFlow 后用户下单将按 SKU 自动开课，或直接在上方手工开课。', '配置 SKU 映射', $mkUrl([$tabParam => 'config']))?>
        <?php else: ?>
          <div class="of-flow-table-wrap"><table>
            <thead><tr><th>学员邮箱</th><th>课程</th><th>状态</th><th>进度</th><th>防伪证书</th><th>更新时间</th></tr></thead>
            <tbody>
              <?php foreach ($enrollments as $row): ?>
              <tr>
                <td><?=htmlspecialchars((string)$row['email'])?></td>
                <td><code><?=htmlspecialchars((string)$row['course_slug'])?></code></td>
                <td><strong><?=htmlspecialchars((string)$row['status'])?></strong></td>
                <td><?=(int)$row['progress']?>%</td>
                <td><?=!empty($row['certificate_no']) ? '<a href="/certificate/' . urlencode((string)$row['certificate_no']) . '" target="_blank"><code>' . htmlspecialchars((string)$row['certificate_no']) . '</code></a>' : '—'?></td>
                <td><?=htmlspecialchars(substr((string)$row['updated_at'], 0, 19))?></td>
              </tr>
              <?php endforeach; ?>
            </tbody>
          </table></div>
        <?php endif; ?>
      </div>
    <?php endif; ?>
    <?php
}
