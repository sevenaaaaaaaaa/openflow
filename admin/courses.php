<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/../lib/CourseSystem.php';
require_login();
require_perm('courses');

$coursesFile = DATA_DIR . '/courses/index.json';
$courses = json_read($coursesFile);

// 批量操作（发布 / 转草稿 / 删除）
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['bulk_action'])) {
    csrf_verify();
    $ids = array_map('strval', (array)($_POST['ids'] ?? []));
    $act = (string)$_POST['bulk_action'];
    $n = 0;
    if ($act === 'delete') {
        $courses = array_values(array_filter($courses, fn($c) => !in_array((string)($c['id'] ?? ''), $ids, true)));
        $n = count($ids);
    } elseif (in_array($act, ['publish', 'draft'], true)) {
        $status = $act === 'publish' ? 'published' : 'draft';
        foreach ($courses as &$c) if (in_array((string)($c['id'] ?? ''), $ids, true)) { $c['status'] = $status; $c['updated_at'] = date('Y-m-d H:i:s'); $n++; }
        unset($c);
    }
    json_write($coursesFile, $courses);
    flash('success', "已批量处理 {$n} 门课程");
    header('Location: /manage-courses');
    exit;
}

if (isset($_GET['delete'])) {
    $courses = array_values(array_filter($courses, fn($c) => $c['id'] !== $_GET['delete']));
    json_write($coursesFile, $courses);
    flash('success', '课程已删除');
    header('Location: /manage-courses');
    exit;
}

// 课程审核（开发者/讲师提交的待审核课程）
if (isset($_GET['approve']) || isset($_GET['reject'])) {
    $cid = $_GET['approve'] ?? $_GET['reject'];
    foreach ($courses as &$c) {
        if ($c['id'] === $cid) {
            if (isset($_GET['approve'])) { $c['status'] = 'published'; $c['reviewed_at'] = date('Y-m-d H:i:s'); flash('success', "课程「{$c['title']}」已通过上架"); }
            else { $c['status'] = 'rejected'; $c['reviewed_at'] = date('Y-m-d H:i:s'); flash('error', "课程「{$c['title']}」已拒绝"); }
            break;
        }
    }
    unset($c);
    json_write($coursesFile, $courses);
    header('Location: /manage-courses');
    exit;
}

// 导出 CSV
if (isset($_GET['export'])) {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="courses-' . date('Ymd') . '.csv"');
    echo "\xEF\xBB\xBF";
    $fp = fopen('php://output', 'w');
    fputcsv($fp, ['title', 'type', 'status', 'description', 'category']);
    foreach ($courses as $c) {
        fputcsv($fp, [$c['title'] ?? '', $c['type'] ?? '课程', $c['status'] ?? 'draft', $c['description'] ?? '', $c['category'] ?? '']);
    }
    fclose($fp);
    exit;
}

// 导入 CSV
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_FILES['import_csv'])) {
    csrf_verify();
    $file = $_FILES['import_csv'];
    if ($file['error'] === UPLOAD_ERR_OK && ($ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION))) === 'csv') {
        $imported = 0; $skipped = 0;
        if (($fp = fopen($file['tmp_name'], 'r')) !== false) {
            $header = fgetcsv($fp);
            while (($row = fgetcsv($fp)) !== false) {
                $data = array_combine($header, array_pad($row, count($header), ''));
                $title = trim($data['title'] ?? '');
                if (empty($title)) { $skipped++; continue; }
                // 去重
                $dup = false;
                foreach ($courses as $c) if (($c['title'] ?? '') === $title) { $dup = true; break; }
                if ($dup) { $skipped++; continue; }
                $courses[] = [
                    'id' => 'course_' . date('Ymd_His') . '_' . substr(bin2hex(random_bytes(4)), 0, 8),
                    'title' => $title,
                    'slug' => preg_replace('/[^a-z0-9\x{4e00}-\x{9fff}-]/u', '-', $title),
                    'type' => $data['type'] ?? '课程',
                    'status' => $data['status'] ?? 'draft',
                    'description' => $data['description'] ?? '',
                    'category' => $data['category'] ?? '',
                    'chapters' => [],
                    'created_at' => date('Y-m-d H:i:s'),
                    'updated_at' => date('Y-m-d H:i:s'),
                ];
                $imported++;
            }
            fclose($fp);
            json_write($coursesFile, $courses);
            flash('success', "导入完成：新增 {$imported} 门，跳过 {$skipped} 门（空/重复）");
        } else {
            flash('error', '无法读取 CSV 文件');
        }
    } else {
        flash('error', '请上传 CSV 文件');
    }
    header('Location: /manage-courses');
    exit;
}

require_once dirname(__DIR__) . '/lib/LearnFlowWorkspace.php';
$lfPostRes = learnflow_handle_post();
$courseTab = (string)($_GET['tab'] ?? 'catalog');
if (!in_array($courseTab, ['catalog', 'camps', 'enrollments', 'health', 'media', 'config'], true)) {
    $courseTab = 'catalog';
}
$lfCampsCount = count(lf_camp_list());
$lfEnrollCount = count(lf_enrollment_list('', '', 200));

admin_header('林下学院 LearnFlow · 课程与训练营');
?>
<div class="admin-layout">
  <?php admin_sidebar('courses'); ?>
  <div class="main">
    <div class="flex items-center gap-4 mb-4" style="flex-wrap:wrap">
      <div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap">
        <h1 style="margin-bottom:0">林下学院 LearnFlow · 课程与训练营</h1>
        <span class="of-flow-banner-tag">LearnFlow</span>
      </div>
      <div style="margin-left:auto;display:flex;gap:8px;flex-wrap:wrap">
        <?php if ($courseTab === 'catalog'): ?>
        <form method="post" enctype="multipart/form-data" style="display:flex;gap:8px;align-items:center">
          <?= csrf_field() ?>
          <label class="btn btn-ghost btn-sm" style="cursor:pointer;margin-bottom:0">📥 导入 CSV<input type="file" name="import_csv" accept=".csv" style="display:none" onchange="this.form.submit()"></label>
        </form>
        <a href="?export=1" class="btn btn-ghost btn-sm">📤 导出 CSV</a>
        <a href="/course-edit" class="btn btn-primary btn-sm">创建课程</a>
        <?php else: ?>
        <a href="/manage-events" class="btn btn-ghost btn-sm">活动管理 →</a>
        <a href="/course-edit" class="btn btn-primary btn-sm">创建课程</a>
        <?php endif; ?>
      </div>
    </div>
    <p class="sub">林下学院 LearnFlow 课程目录、训练营班期与双点评、学籍台账、每日体检与防盗水印签名，统一融合在「学院与活动」中 · <?=count($courses)?> 门课程 · <?=$lfCampsCount?> 个训练营</p>

    <nav class="of-flow-tabs" data-provider="learnflow-academy">
      <a class="of-flow-tab <?=$courseTab === 'catalog' ? 'on' : ''?>" href="/manage-courses?tab=catalog">课程目录 (<?=count($courses)?>)</a>
      <a class="of-flow-tab <?=$courseTab === 'camps' ? 'on' : ''?>" href="/manage-courses?tab=camps">LearnFlow 训练营与双点评 (<?=$lfCampsCount?>)</a>
      <a class="of-flow-tab <?=$courseTab === 'enrollments' ? 'on' : ''?>" href="/manage-courses?tab=enrollments">学籍台账 (<?=$lfEnrollCount?>)</a>
      <a class="of-flow-tab <?=$courseTab === 'health' ? 'on' : ''?>" href="/manage-courses?tab=health">每日体检与风险学员</a>
      <a class="of-flow-tab <?=$courseTab === 'media' ? 'on' : ''?>" href="/manage-courses?tab=media">防盗水印签名</a>
      <a class="of-flow-tab <?=$courseTab === 'config' ? 'on' : ''?>" href="/manage-courses?tab=config">SKU 映射与配置</a>
    </nav>

    <?php if ($courseTab !== 'catalog'): ?>
      <?php
      learnflow_render_workspace([
          'base_url'    => '/manage-courses',
          'tab_param'   => 'tab',
          'tab'         => $courseTab,
          'embedded'    => true,
          'render_tabs' => false,
          'post_result' => $lfPostRes,
      ]);
      ?>
    <?php else: ?>

    <?php
    // 筛选
    $typeFilter = $_GET['type'] ?? '';
    $statusFilter = $_GET['status'] ?? '';
    $catFilter = $_GET['cat'] ?? '';
    $display = $courses;
    if ($typeFilter) $display = array_values(array_filter($display, fn($c) => ($c['type'] ?? '') === $typeFilter));
    if ($statusFilter) $display = array_values(array_filter($display, fn($c) => ($c['status'] ?? '') === $statusFilter));
    if ($catFilter) $display = array_values(array_filter($display, fn($c) => ($c['category'] ?? '') === $catFilter));
    $totalStudents = array_sum(array_map(fn($c) => (int)($c['students'] ?? 0), $courses));
    $publishedCount = count(array_filter($courses, fn($c) => ($c['status'] ?? '') === 'published'));
    $courseCats = get_categories('course');
    ?>
    <!-- 统计卡 -->
    <?php $cAgg = course_analytics_all(); $cRev = array_sum(array_column($cAgg, 'revenue')); $cAvgComp = count($cAgg) ? round(array_sum(array_column($cAgg, 'completion_rate')) / count($cAgg), 1) : 0; ?>
    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(140px,1fr));gap:12px;margin-bottom:16px">
      <div class="card" style="text-align:center;padding:14px"><div style="font-size:22px;font-weight:700"><?=count($courses)?></div><div class="text-sm text-muted" style="font-size:11px">总课程</div></div>
      <div class="card" style="text-align:center;padding:14px"><div style="font-size:22px;font-weight:700;color:var(--ok)"><?=$publishedCount?></div><div class="text-sm text-muted" style="font-size:11px">已发布</div></div>
      <div class="card" style="text-align:center;padding:14px"><div style="font-size:22px;font-weight:700"><?=$totalStudents?></div><div class="text-sm text-muted" style="font-size:11px">累计学员</div></div>
      <div class="card" style="text-align:center;padding:14px"><div style="font-size:22px;font-weight:700;color:var(--accent)">¥<?=number_format($cRev, 0)?></div><div class="text-sm text-muted" style="font-size:11px">累计营收</div></div>
      <div class="card" style="text-align:center;padding:14px"><div style="font-size:22px;font-weight:700"><?=$cAvgComp?>%</div><div class="text-sm text-muted" style="font-size:11px">平均完课率</div></div>
    </div>

    <!-- 筛选 -->
    <div class="flex gap-2 mb-4" style="flex-wrap:wrap">
      <a href="/manage-courses" class="btn btn-sm <?=!$typeFilter&&!$statusFilter?'btn-primary':'btn-ghost'?>">全部</a>
      <?php foreach (array_keys(course_types()) as $t): ?>
      <a href="?type=<?=urlencode($t)?><?=$statusFilter?'&status='.$statusFilter:''?>" class="btn btn-sm <?=$typeFilter===$t?'btn-primary':'btn-ghost'?>"><?=htmlspecialchars(course_type_label($t))?></a>
      <?php endforeach; ?>
      <span style="width:10px"></span>
      <a href="?status=published<?=$typeFilter?'&type='.$typeFilter:''?><?=$catFilter?'&cat='.$catFilter:''?>" class="btn btn-sm <?=$statusFilter==='published'?'btn-primary':'btn-ghost'?>">已发布</a>
      <a href="?status=pending<?=$typeFilter?'&type='.$typeFilter:''?><?=$catFilter?'&cat='.$catFilter:''?>" class="btn btn-sm <?=$statusFilter==='pending'?'btn-primary':'btn-ghost'?>">待审核</a>
      <a href="?status=draft<?=$typeFilter?'&type='.$typeFilter:''?><?=$catFilter?'&cat='.$catFilter:''?>" class="btn btn-sm <?=$statusFilter==='draft'?'btn-primary':'btn-ghost'?>">草稿</a>
      <?php if (!empty($courseCats)): ?>
      <span style="width:10px"></span>
      <?php foreach ($courseCats as $c): ?>
      <a href="?cat=<?=urlencode($c['key'])?><?=$typeFilter?'&type='.$typeFilter:''?><?=$statusFilter?'&status='.$statusFilter:''?>" class="btn btn-sm <?=$catFilter===$c['key']?'btn-primary':'btn-ghost'?>"><?=htmlspecialchars($c['name'])?></a>
      <?php endforeach; ?>
      <?php endif; ?>
    </div>

    <div class="card" style="padding:0;overflow:auto">
      <?php if (empty($display)): ?>
      <div class="empty">
        <div style="font-size:48px;margin-bottom:12px">📚</div>
        <p>暂无课程</p>
        <a href="/course-edit" class="btn btn-primary" style="margin-top:12px">创建第一门课程</a>
      </div>
      <?php else: ?>
      <form method="post" id="bulkForm" data-confirm="确认对选中的课程执行批量操作？">
      <div style="display:flex;gap:8px;align-items:center;padding:10px 14px;border-bottom:1px solid var(--border-soft,var(--border));flex-wrap:wrap">
        <?= csrf_field() ?>
        <span class="text-sm text-muted">批量：</span>
        <button class="btn btn-ghost btn-sm" name="bulk_action" value="publish">发布</button>
        <button class="btn btn-ghost btn-sm" name="bulk_action" value="draft">转草稿</button>
        <button class="btn btn-danger btn-sm" name="bulk_action" value="delete">删除</button>
        <span class="text-sm text-muted" style="margin-left:auto">共 <?=count($display)?> 门</span>
      </div>
      <table>
        <thead><tr><th style="width:28px"><input type="checkbox" onclick="document.querySelectorAll('.crow').forEach(function(c){c.checked=this.checked}.bind(this))"></th><th>课程名称</th><th>类型</th><th>价格</th><th>讲师</th><th>难度</th><th>学员</th><th>状态</th><th>操作</th></tr></thead>
        <tbody>
          <?php foreach ($display as $c): ?>
          <tr>
            <td><input type="checkbox" class="crow" name="ids[]" value="<?=htmlspecialchars($c['id'])?>"></td>
            <td style="max-width:220px"><strong><?=htmlspecialchars($c['title'])?></strong>
              <?php if (!empty($c['tags'])): ?><div class="text-sm text-muted" style="font-size:11px"><?=htmlspecialchars(implode('、', array_slice($c['tags'],0,3)))?></div><?php endif; ?>
            </td>
            <td><span class="badge badge-gray"><?=htmlspecialchars($c['type'] ?? '课程')?></span></td>
            <td><strong><?=!empty($c['price']) && $c['price']>0 ? '¥'.number_format($c['price']) : '免费'?></strong></td>
            <td class="text-sm text-muted"><?=htmlspecialchars($c['instructor'] ?? '') ?: '—'?></td>
            <td class="text-sm text-muted"><?=['beginner'=>'入门','intermediate'=>'进阶','advanced'=>'高级'][$c['difficulty'] ?? 'beginner']?></td>
            <td><?=$c['students'] ?? 0?></td>
            <td><span class="badge <?=($c['status']??'draft')==='published'?'badge-green':(($c['status']??'')==='pending'?'badge-yellow':(($c['status']??'')==='rejected'?'badge-red':'badge-gray'))?>"><?=['published'=>'已发布','pending'=>'待审核','rejected'=>'已拒绝','draft'=>'草稿'][$c['status']??'draft']?></span></td>
            <td style="white-space:nowrap">
              <?php if (($c['status'] ?? '') === 'pending'): ?>
              <a href="/manage-courses?approve=<?=urlencode($c['id'])?>" class="btn btn-success btn-sm">通过上架</a>
              <a href="/manage-courses?reject=<?=urlencode($c['id'])?>" class="btn btn-danger btn-sm" data-confirm="确认拒绝该课程?">拒绝</a>
              <?php endif; ?>
              <a href="/course-edit?id=<?=urlencode($c['id'])?>" class="btn btn-ghost btn-sm">编辑</a><a href="/content-preview.php?type=course&id=<?=urlencode($c['id'])?>" class="btn btn-ghost btn-sm" target="_blank">👁</a><a href="/course-students?course=<?=urlencode($c['id'])?>" class="btn btn-ghost btn-sm">学员</a><a href="/manage-courses?delete=<?=urlencode($c['id'])?>" class="btn btn-danger btn-sm" data-confirm="确认删除?">删除</a>
            </td>
          </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
      </form>
      <?php endif; ?>
    </div>

    <div class="card">
      <h2>课程体系规划</h2>
      <div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(220px,1fr));gap:12px">
        <div style="padding:16px;background:var(--surface-2);border-radius:12px"><strong>📖 单课</strong><p class="text-sm text-muted">独立课程，包含多个课时</p></div>
        <div style="padding:16px;background:var(--surface-2);border-radius:12px"><strong>📦 专栏</strong><p class="text-sm text-muted">多门课打包，统一售卖/学习</p></div>
        <div style="padding:16px;background:var(--surface-2);border-radius:12px"><strong>🎯 认证课</strong><p class="text-sm text-muted">完成后颁发证书</p></div>
        <div style="padding:16px;background:var(--surface-2);border-radius:12px"><strong>📊 系列课</strong><p class="text-sm text-muted">按主题编排的学习路径</p></div>
      </div>
    </div>
    <?php endif; ?>
  </div>
</div>
<?php admin_footer(); ?>
