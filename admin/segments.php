<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/../lib/CrmSystem.php';
require_once __DIR__ . '/../lib/CdpSystem.php';
require_login();
require_any_perm(['segments', 'insights', 'settings'], 'segments');

// ─── 分群 → CRM 批量建线索（A3）───
$importMsg = ''; $importErr = ''; $importStat = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'to_crm') {
    csrf_verify();
    if (!has_perm('crm')) {
        $importErr = '没有 CRM 权限，无法导入线索';
    } else {
        $stat = crm_leads_from_segment((string)($_POST['segment_id'] ?? ''), [
            'owner'           => trim($_POST['owner'] ?? ''),
            'stage'           => $_POST['stage'] ?? 'new',
            'update_existing' => !empty($_POST['update_existing']),
            'dry_run'         => !empty($_POST['dry_run']),
        ]);
        if (!empty($stat['error'])) {
            $importErr = (string)$stat['error'];
        } else {
            $importStat = $stat;
            $prefix = !empty($_POST['dry_run']) ? '试运行（未写入）：' : '';
            $importMsg = $prefix . "分群「{$stat['segment']}」命中 {$stat['matched']} 人，"
                       . "新建 {$stat['created']} 条线索，补齐 {$stat['updated']} 条，"
                       . "跳过已存在 {$stat['skipped']} 条，无有效邮箱 {$stat['no_email']} 人。";
            if (empty($_POST['dry_run']) && $stat['created'] > 0 && class_exists('AuditLog')) {
                try { AuditLog::log("分群导入 CRM：{$stat['segment']} 新建 {$stat['created']} 条", 'crm', $stat); }
                catch (Exception $e) {}
            }
        }
    }
}

// ─── 数据：真源 = CDP 分群；旧版规则分群只在真有历史数据时才显示 ───
$cdpSegs = class_exists('CdpSystem') ? CdpSystem::allSegments() : [];
$agentSegs = array_values(array_filter($cdpSegs, static fn($s) => is_array($s) && ($s['source'] ?? '') === 'agent_nl'));
$legacySegs = class_exists('SegmentEngine') ? SegmentEngine::getSegments() : [];
$legacyExists = !empty($legacySegs);
$templates = $legacyExists && class_exists('SegmentEngine') ? SegmentEngine::templates() : [];

// 人数：CDP 计数要扫全量画像，只在显式「重新评估」时算，并写缓存
$countCacheFile = DATA_DIR . '/cdp/segment-counts.json';
$countCache = is_file($countCacheFile) ? json_read($countCacheFile) : [];
if (!is_array($countCache)) $countCache = [];
$evaluating = isset($_GET['eval']);
if ($evaluating) {
    $countCache = [];
    foreach ($cdpSegs as $s) {
        $sid = (string)($s['id'] ?? '');
        if ($sid === '') continue;
        $countCache[$sid] = [
            'count' => CdpSystem::countSegment((array)($s['rules'] ?? [])),
            'at'    => date('Y-m-d H:i:s'),
        ];
    }
    json_write($countCacheFile, $countCache);
}
$evaluatedTotal = 0;
foreach ($cdpSegs as $s) {
    $sid = (string)($s['id'] ?? '');
    if ($sid !== '' && isset($countCache[$sid]['count'])) $evaluatedTotal += (int)$countCache[$sid]['count'];
}

/** CDP 规则的可读写法（type/field/operator/value，事件规则另有 event/window） */
function seg_rule_label(array $r): string {
    $type = (string)($r['type'] ?? 'property');
    $labels = [
        'property' => '属性', 'event' => '事件', 'summary' => '汇总', 'lifecycle' => '生命周期',
        'tag' => '标签', 'last_seen' => '最近活跃', 'first_seen' => '首次访问',
    ];
    $field = (string)($r['field'] ?? '');
    if ($type === 'event') $field = (string)($r['event'] ?? $field);
    $op = (string)($r['operator'] ?? 'eq');
    $val = $r['value'] ?? '';
    if (is_array($val)) $val = implode(',', array_map('strval', $val));
    $out = trim(($labels[$type] ?? $type) . ' ' . $field . ' ' . $op . ' ' . (string)$val);
    if ($type === 'event' && !empty($r['window'])) $out .= '（' . (int)$r['window'] . ' 天内）';
    return $out;
}

admin_header('用户分群');
?>
<style>
.sg-kpis{display:grid;grid-template-columns:repeat(4,1fr);gap:14px;margin-bottom:22px}
.sg-kpi{padding:16px 18px;background:var(--surface);border-radius:14px;border:1px solid var(--border)}
.sg-kpi .n{font-size:26px;font-weight:800;letter-spacing:-.02em;font-family:var(--font-mono)}
.sg-kpi .l{color:var(--muted);font-size:12.5px;margin-top:2px}
.sg-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(320px,1fr));gap:14px;margin-bottom:26px}
.sg-card{background:var(--surface);border-radius:14px;border:1px solid var(--border);overflow:hidden;display:flex;flex-direction:column}
.sg-card .bar{height:5px}
.sg-card .bd{padding:16px 18px;display:flex;flex-direction:column;gap:10px;flex:1}
.sg-card .hd{display:flex;align-items:flex-start;gap:10px}
.sg-card h3{margin:0;font-size:15px;font-weight:800;letter-spacing:-.01em}
.sg-card .desc{margin:2px 0 0;font-size:12.5px;color:var(--muted)}
.sg-card .cnt{margin-left:auto;font-family:var(--font-mono);font-size:20px;font-weight:800;color:var(--accent);flex:0 0 auto}
.sg-card .cnt small{font-size:11px;color:var(--faint);font-weight:500;margin-left:2px}
.sg-rules{display:flex;flex-wrap:wrap;gap:4px;align-items:center}
.sg-rule{padding:3px 9px;background:var(--hover);border-radius:7px;font-size:12px;font-family:var(--font-mono)}
.sg-op{font-size:11px;color:var(--faint);font-weight:700;letter-spacing:.06em}
.sg-meta{display:flex;justify-content:space-between;font-size:11.5px;color:var(--faint);margin-top:auto}
.sg-acts{display:flex;gap:6px;padding-top:6px;border-top:1px solid var(--border-soft)}
.sg-tpl{display:grid;grid-template-columns:repeat(auto-fill,minmax(280px,1fr));gap:10px}
.sg-tpl-it{padding:14px 16px;background:var(--surface-strong);border-radius:12px;border:1px solid var(--border);display:flex;flex-direction:column;gap:6px}
.sg-tpl-it .nm{display:flex;align-items:center;gap:8px;font-weight:700;font-size:13.5px}
.sg-tpl-it .dot{width:10px;height:10px;border-radius:50%}
.sg-tpl-it p{margin:0;font-size:12.5px;color:var(--muted);flex:1}
.sg-modal{display:none;position:fixed;inset:0;background:oklch(12% 0 0/.42);-webkit-backdrop-filter:blur(6px);backdrop-filter:blur(6px);z-index:1000;align-items:center;justify-content:center;padding:20px}
.sg-modal .box{background:var(--surface-strong);border:1px solid var(--border);border-radius:var(--r-lg);box-shadow:var(--shadow);padding:24px 26px;width:560px;max-width:100%;max-height:90vh;overflow-y:auto}
.sg-modal h3{margin:0 0 4px;font-size:17px;font-weight:800}
.sg-modal .lead{margin:0 0 16px;font-size:13px;color:var(--muted);line-height:1.6}
.sg-modal .field label{font-size:12.5px}
.sg-modal input,.sg-modal select{width:100%;height:38px;padding:0 12px;border-radius:10px;border:1px solid var(--border);background:var(--surface);color:var(--fg);font-size:13.5px}
.sg-check{display:flex;gap:8px;align-items:center;font-size:13px;color:var(--muted);margin-bottom:8px;cursor:pointer}
.sg-check input[type=checkbox]{width:16px;height:16px;margin:0}
</style>
<div class="admin-layout">
  <?php admin_sidebar('segments'); ?>
  <div class="main">
    <?= admin_page_head([
        'title' => '用户分群',
        'tag' => '分群主入口 · 真源 CDP',
        'tagline' => '按行为与属性把用户分成可触达的群',
        'help' => ['title' => '用户分群', 'text' => '分群真源在 CDP（data/cdp/segments.json）。本页与「CDP 分群管理」「inFlow 人群与标签」读的是同一份数据；新建与编辑规则在 CDP 里做（支持深规则与 Agent 一句话圈人），本页负责查看、评估人数、导入 CRM 与建自动化。'],
        'actions' => [
            ['html' => '<a href="?eval" class="btn btn-ghost btn-sm" title="按规则重新计算每个分群的人数（会扫全量画像，可能需要几秒到几十秒）">重新评估人数</a>'],
            ['label' => '去 CDP 新建 / 编辑分群', 'href' => '/cdp?tab=segments', 'class' => 'btn btn-primary btn-sm'],
        ],
    ]) ?>

    <?php if ($importMsg): ?><?=msg('success', $importMsg)?><?php endif; ?>
    <?php if ($importErr): ?><?=msg('error', $importErr)?><?php endif; ?>

    <div class="sg-kpis">
      <div class="sg-kpi"><div class="n" style="color:var(--accent)"><?=count($cdpSegs)?></div><div class="l">CDP 分群总数</div></div>
      <div class="sg-kpi"><div class="n" style="color:var(--ok)"><?=count($agentSegs)?></div><div class="l">Agent 定制</div></div>
      <div class="sg-kpi"><div class="n" style="color:var(--warn)"><?=$evaluatedTotal?></div><div class="l">已评估覆盖人数</div></div>
      <div class="sg-kpi"><div class="n" style="color:var(--muted)"><?=count(array_filter($countCache, static fn($c) => isset($c['at'])))?></div><div class="l">已评估分群</div></div>
    </div>

    <h2 style="font-size:15px;margin:0 0 10px">CDP 分群（真源）</h2>
    <?php if ($cdpSegs): ?>
      <div class="sg-grid">
        <?php foreach ($cdpSegs as $seg): $sid = (string)($seg['id'] ?? ''); $cached = $countCache[$sid] ?? null; ?>
          <div class="sg-card">
            <div class="bar" style="background:<?=h((string)($seg['color'] ?? 'var(--accent)'))?>"></div>
            <div class="bd">
              <div class="hd">
                <div>
                  <h3><?=h((string)($seg['name'] ?? $sid))?><?php if (($seg['source'] ?? '') === 'agent_nl'): ?> <span class="text-sm text-muted">🧭 Agent</span><?php endif; ?></h3>
                  <p class="desc"><?=h((string)($seg['description'] ?? '暂无描述'))?></p>
                </div>
                <span class="cnt"><?= $cached !== null ? (int)$cached['count'] : '—' ?><small>人</small></span>
              </div>
              <div class="sg-rules">
                <?php $first = true; foreach ((array)($seg['rules'] ?? []) as $rule): if (!$first): ?><span class="sg-op"><?=strtoupper((string)($seg['operator'] ?? 'and'))?></span><?php endif; $first = false; ?>
                  <span class="sg-rule"><?=h(seg_rule_label((array)$rule))?></span>
                <?php endforeach; if (empty($seg['rules'])): ?><span class="text-muted" style="font-size:12px">无规则</span><?php endif; ?>
              </div>
              <div class="sg-meta">
                <span><?= $cached !== null ? '评估于 ' . h(substr((string)$cached['at'], 0, 16)) : '未评估（点右上角「重新评估人数」）' ?></span>
                <span><?=h(substr((string)($seg['updated_at'] ?? $seg['created_at'] ?? ''), 0, 16))?></span>
              </div>
              <div class="sg-acts">
                <?php if (has_perm('crm')): ?><button type="button" onclick="openToCrm('<?=h($sid)?>', '<?=h(addslashes((string)($seg['name'] ?? $sid)))?>', <?= $cached !== null ? (int)$cached['count'] : 0 ?>)" class="btn btn-ghost btn-sm">导入 CRM</button><?php endif; ?>
                <a href="/automation?edit=new" class="btn btn-ghost btn-sm" title="以「进入分群」为触发器新建自动化">建自动化</a>
                <a href="/cdp?tab=segments" class="btn btn-ghost btn-sm" style="margin-left:auto">去 CDP 编辑 →</a>
              </div>
            </div>
          </div>
        <?php endforeach; ?>
      </div>
    <?php else: ?>
      <div class="of-empty" style="margin:0 0 26px;padding:34px">CDP 里还没有分群。去「CDP 分群管理」用深规则新建，或在任意 Agent 画布里用「一句话圈人」生成。</div>
    <?php endif; ?>

    <?php if ($legacyExists): ?>
      <h2 style="font-size:15px;margin:0 0 6px">旧版规则分群（历史遗留 · 独立存储）</h2>
      <p class="text-sm text-muted" style="margin:0 0 10px">这批分群来自旧版规则引擎（data/segments.json），与 CDP 真源不互通。本页不再新建旧版分群；建议在 CDP 重建后停用。</p>
      <?php $ops = ['eq'=>'=','neq'=>'≠','gt'=>'>','gte'=>'≥','lt'=>'<','lte'=>'≤','contains'=>'包含','in'=>'∈','not_in'=>'∉','between'=>'介于']; ?>
      <div class="sg-grid">
        <?php foreach ($legacySegs as $seg): ?>
          <div class="sg-card">
            <div class="bar" style="background:<?=h((string)($seg['color'] ?? 'var(--accent)'))?>"></div>
            <div class="bd">
              <div class="hd">
                <div><h3><?=h((string)($seg['name'] ?? ''))?></h3><p class="desc"><?=h((string)($seg['description'] ?? '暂无描述'))?></p></div>
                <span class="cnt"><?=(int)($seg['member_count'] ?? 0)?><small>人</small></span>
              </div>
              <div class="sg-rules">
                <?php $first = true; foreach ((array)($seg['rules'] ?? []) as $rule): if (!$first): ?><span class="sg-op"><?=strtoupper((string)($seg['operator'] ?? 'and'))?></span><?php endif; $first = false; ?>
                  <span class="sg-rule"><?=h((string)($rule['field'] ?? ''))?> <?=h($ops[$rule['operator'] ?? 'eq'] ?? (string)$rule['operator'])?> <?=h(is_array($rule['value'] ?? null) ? implode(',', $rule['value']) : (string)($rule['value'] ?? ''))?></span>
                <?php endforeach; if (empty($seg['rules'])): ?><span class="text-muted" style="font-size:12px">无规则 · 匹配所有用户</span><?php endif; ?>
              </div>
              <div class="sg-meta"><span><?=!empty($seg['auto_update']) ? '自动更新' : '手动评估'?></span><span><?=!empty($seg['last_evaluated']) ? '上次评估 ' . h(substr((string)$seg['last_evaluated'], 0, 16)) : '未评估'?></span></div>
              <div class="sg-acts">
                <?php if (has_perm('crm')): ?><button type="button" onclick="openToCrm('<?=h((string)$seg['id'])?>', '<?=h(addslashes((string)($seg['name'] ?? '')))?>', <?=(int)($seg['member_count'] ?? 0)?>)" class="btn btn-ghost btn-sm">导入 CRM</button><?php endif; ?>
                <button type="button" onclick="deleteLegacySegment('<?=h((string)$seg['id'])?>')" class="btn btn-ghost btn-sm" style="margin-left:auto;color:var(--danger)">删除</button>
              </div>
            </div>
          </div>
        <?php endforeach; ?>
      </div>

      <?php if ($templates): ?>
        <div class="card">
          <h2 style="font-size:15px">旧版预设模板 <span class="hint" style="font-weight:400;font-size:12px;color:var(--faint)">· 会写入旧版存储，建议改用 CDP 新建</span></h2>
          <div class="sg-tpl">
            <?php foreach ($templates as $tpl): ?>
              <div class="sg-tpl-it">
                <div class="nm"><span class="dot" style="background:<?=h((string)($tpl['color'] ?? 'var(--accent)'))?>"></span><?=h((string)($tpl['name'] ?? ''))?></div>
                <p><?=h((string)($tpl['description'] ?? ''))?></p>
                <div class="sg-rules"><?php foreach ((array)($tpl['rules'] ?? []) as $rule): ?><span class="sg-rule"><?=h((string)($rule['field'] ?? ''))?> <?=h($ops[$rule['operator'] ?? 'eq'] ?? (string)$rule['operator'])?> <?=h(is_array($rule['value'] ?? null) ? implode(',', $rule['value']) : (string)($rule['value'] ?? ''))?></span><?php endforeach; ?></div>
                <div><button type="button" onclick="createLegacyFromTemplate(<?=htmlspecialchars(json_encode($tpl), ENT_QUOTES)?>)" class="btn btn-ghost btn-sm">仍然使用（写入旧版）</button></div>
              </div>
            <?php endforeach; ?>
          </div>
        </div>
      <?php endif; ?>
    <?php endif; ?>
  </div>
</div>

<!-- 分群 → CRM -->
<div id="toCrmModal" class="sg-modal" onclick="if(event.target===this)this.style.display='none'">
  <form method="post" class="box">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="to_crm">
    <input type="hidden" name="segment_id" id="crmSegId">
    <h3>导入 CRM</h3>
    <p class="lead">分群 <b id="crmSegName" style="color:var(--fg)"></b>，约 <b id="crmSegCount"></b> 人。已存在的线索默认跳过，不会覆盖销售填过的内容；没有有效邮箱的画像会被略过。</p>
    <div class="field"><label>初始阶段</label>
      <select name="stage">
        <?php foreach (crm_stages() as $k => $v): ?><option value="<?=h($k)?>"><?=h(is_array($v) ? ($v['label'] ?? $k) : $v)?></option><?php endforeach; ?>
      </select>
    </div>
    <div class="field"><label>负责人 <span class="hint">· 可留空</span></label><input type="text" name="owner" placeholder="销售同学的名字"></div>
    <label class="sg-check"><input type="checkbox" name="update_existing" value="1"> 已存在的线索补齐空字段（姓名 / 电话 / 公司 / 来源）</label>
    <label class="sg-check"><input type="checkbox" name="dry_run" value="1" checked> 先试运行：只看会导入多少，不写入</label>
    <div class="acts" style="display:flex;gap:8px;justify-content:flex-end;margin-top:18px">
      <button type="button" onclick="document.getElementById('toCrmModal').style.display='none'" class="btn btn-ghost">取消</button>
      <button type="submit" class="btn btn-primary">开始导入</button>
    </div>
  </form>
</div>

<script>
function openToCrm(id, name, count) {
  document.getElementById('crmSegId').value = id;
  document.getElementById('crmSegName').textContent = name;
  document.getElementById('crmSegCount').textContent = count;
  document.getElementById('toCrmModal').style.display = 'flex';
}
function createLegacyFromTemplate(tpl) {
  fetch('../api/segment-manage.php', { method: 'POST', headers: {'Content-Type': 'application/json', 'X-CSRF-Token': '<?=csrf_token()?>'},
    body: JSON.stringify({action: 'create', name: tpl.name, description: tpl.description, color: tpl.color, rules: tpl.rules, operator: tpl.operator, auto_update: true})
  }).then(r => r.json()).then(d => { if (d.ok) location.reload(); else ofAlert(d.error || '创建失败', 'error'); });
}
async function deleteLegacySegment(id) {
  if (!await ofConfirm({title:'删除旧版分群', message:'旧版分群规则和人数统计会被删除；引用它的自动化不会再触发。', okText:'删除'})) return;
  fetch('../api/segment-manage.php', {method: 'POST', headers: {'Content-Type': 'application/x-www-form-urlencoded'}, body: 'action=delete&id=' + id + '&csrf_token=<?=csrf_token()?>'}).then(r => r.json()).then(d => { if (d.ok) location.reload(); else ofAlert(d.error || '删除失败', 'error'); });
}
</script>
<?php admin_footer(); ?>
