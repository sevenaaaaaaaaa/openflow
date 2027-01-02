<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/../lib/PublishAdapters.php';
require_login();
require_any_perm(['articles', 'content-hub', 'settings'], 'articles');

$platforms = SocialPublisher::platforms();
require_once __DIR__ . '/../lib/MFlowFactory.php';

// 内容对象按 (type,id) 列：声明了状态字段的类型只列「已发布」，没有状态字段的类型全部可选
$objectTypes = function_exists('mflow_object_types') ? mflow_object_types() : ['article' => ['label' => '文章']];
$objectsByType = [];
foreach ($objectTypes as $otype => $ometa) {
    if (!function_exists('mflow_object_list')) break;
    $vocab = is_array($ometa['status_vocab'] ?? null) ? $ometa['status_vocab'] : [];
    $list = [];
    foreach (mflow_object_list((string)$otype, 100) as $o) {
        if ($vocab && (string)($o['status'] ?? '') !== 'published') continue;
        $list[] = $o;
    }
    if ($list) $objectsByType[(string)($ometa['label'] ?? $otype)] = $list;
}
$message = '';
$error = '';
$results = [];

// 发布文章
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['publish'])) {
    csrf_verify();
    $ref = trim((string)($_POST['object_ref'] ?? ''));
    [$otype, $oid] = array_pad(explode(':', $ref, 2), 2, '');
    $selPlatforms = $_POST['platforms'] ?? [];
    if ($otype === '' || $oid === '') { $error = '请选择要发布的内容对象'; }
    elseif (empty($selPlatforms)) { $error = '请选择发布平台'; }
    else {
        $results = [];
        foreach ($selPlatforms as $p) $results[$p] = SocialPublisher::publishObject($otype, $oid, (string)$p);
        $ok = count(array_filter($results, fn($r) => !empty($r['ok'])));
        $message = "已发布到 {$ok}/" . count($results) . " 个平台";
        $title = $oid;
        if (function_exists('mflow_object_resolve')) {
            $resolved = mflow_object_resolve($otype, $oid);
            if (is_array($resolved) && (string)($resolved['title'] ?? '') !== '') $title = (string)$resolved['title'];
        }
        // 记录到发布日志（保留 article_id 兼容旧报表）
        SocialPublisher::log([
            'content_type' => $otype,
            'object_id'    => $oid,
            'article_id'   => $otype === 'article' ? $oid : '',
            'title'        => $title,
            'platforms'    => $selPlatforms,
        ], $results);
    }
}

// 定时发布
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['schedule'])) {
    csrf_verify();
    $ref = trim((string)($_POST['object_ref'] ?? ''));
    [$otype, $oid] = array_pad(explode(':', $ref, 2), 2, '');
    $selPlatforms = $_POST['platforms'] ?? [];
    $sendAt = $_POST['send_at'] ?? '';
    if ($otype === '' || $oid === '' || empty($selPlatforms) || empty($sendAt)) { $error = '请完善发布信息'; }
    else {
        SocialPublisher::scheduleObject($otype, $oid, $selPlatforms, (string)$sendAt);
        $message = '定时发布已排入队列';
    }
}

// 取消定时
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['cancel'])) {
    csrf_verify();
    SocialPublisher::cancelTask($_POST['id'] ?? '');
    $message = '定时任务已取消';
}

$log = SocialPublisher::recentLog();
$queue = SocialPublisher::queue();

/* 单平台结果单元格：状态 pill + 原因 + 可点击链接（查看原文 / 复制文案+去发布） */
function pub_result_cell(string $p, array $r, array $platforms): string {
    $pname = $platforms[$p]['name'] ?? $p;
    $manual = !empty($r['manual']);
    $ok = !empty($r['ok']);
    $h = '<div style="display:flex;align-items:center;flex-wrap:wrap;gap:6px;padding:3px 0">';
    $h .= '<span class="pill ' . ($ok ? 'ok' : ($manual ? 'warn' : 'err')) . '" style="font-size:11px">' . ($ok ? '已发布' : ($manual ? '待手动' : '失败')) . '</span>';
    $h .= '<b style="font-size:12px">' . htmlspecialchars($pname) . '</b>';
    if (!$ok && !$manual && !empty($r['message'])) {
        $h .= '<span class="text-muted" style="font-size:11px">' . htmlspecialchars(mb_substr($r['message'], 0, 50)) . '</span>';
    }
    if ($ok && !empty($r['url'])) {
        $h .= '<a href="' . htmlspecialchars($r['url']) . '" target="_blank" rel="noopener" style="font-size:11.5px">查看原文 →</a>';
    }
    if ($manual) {
        if (!empty($r['variant'])) {
            $copy = ($r['variant']['title'] ?? '') . "\n\n" . ($r['variant']['excerpt'] ?? '') . "\n" . ($r['variant']['url'] ?? '');
            $h .= '<button type="button" class="btn btn-ghost btn-sm pub-copy" data-copy="' . htmlspecialchars($copy, ENT_QUOTES) . '" style="font-size:11px;padding:2px 10px">📋 复制文案</button>';
        }
        if (!empty($r['publish_url'])) {
            $h .= '<a href="' . htmlspecialchars($r['publish_url']) . '" target="_blank" rel="noopener" class="btn btn-ghost btn-sm" style="font-size:11px;padding:2px 10px;color:var(--accent)">去发布 →</a>';
        }
    }
    return $h . '</div>';
}

// 分发统计
$publishStats = [];
foreach ($log as $l) {
    foreach (($l['platforms'] ?? []) as $p) {
        $publishStats[$p] = ($publishStats[$p] ?? 0) + 1;
    }
}

admin_header('内容分发');
?>
<div class="admin-layout">
  <?php admin_sidebar('publish'); ?>
  <div class="main">
    <?php
    $pubHeadActions = [];
    if (has_any_perm(['tasks', 'content-hub', 'settings'])) {
        $pubHeadActions[] = ['label' => '内容日历', 'href' => '/content-calendar', 'class' => 'btn btn-ghost btn-sm'];
    }
    if (CloudflareApi::configured()) {
        $pubHeadActions[] = ['html' => '<a href="/cloudflare?purge=1&csrf_token=' . htmlspecialchars(csrf_token(), ENT_QUOTES) . '" class="btn btn-ghost btn-sm" data-confirm="发布后清理 Cloudflare 缓存？">☁️ 清缓存</a>'];
    }
    echo admin_page_head([
        'title' => '内容分发',
        'tag' => 'MFlow · 分发',
        'tagline' => '想现在发就单篇发；想让它自己跑就去分发矩阵排期',
        'help' => ['title' => '内容分发', 'text' => '本页是「我现在就发」：一键发布文章到多平台 · 平台内容变体 · 定时分发 · 分发记录。想让它自己跑（按渠道 × 受众分群批量排期），去 MFlow 分发矩阵。'],
        'actions' => $pubHeadActions,
    ]);
    ?>
    <?php if ($message): ?><?=msg('success', $message)?><?php endif; ?>
    <?php if ($error): ?><?=msg('error', $error)?><?php endif; ?>

    <!-- 发布结果明细（逐平台反馈 + 可点击链接） -->
    <?php if (!empty($results)): ?>
    <div class="card" style="margin-bottom:20px;border-left:3px solid var(--accent)">
      <h2 style="margin-bottom:8px">📋 本次发布明细</h2>
      <?php foreach ($results as $p => $r): ?>
      <?=pub_result_cell($p, $r, $platforms)?>
      <?php endforeach; ?>
      <?php if (count(array_filter($results, fn($r) => !empty($r['manual'])))): ?>
      <div class="msg msg-info" style="margin-top:10px;margin-bottom:0">带「待手动」的平台未开放 API：点「📋 复制文案」拿到按平台改写好的标题/摘要/链接，再点「去发布 →」跳到对应创作中心粘贴发布。</div>
      <?php endif; ?>
    </div>
    <?php endif; ?>

    <!-- 分发统计 -->
    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(130px,1fr));gap:14px;margin-bottom:20px">
      <div class="stat-card"><div class="num"><?=count($log)?></div><div class="label">累计发布</div></div>
      <div class="stat-card"><div class="num" style="color:var(--accent)"><?=count($queue)?></div><div class="label">待发布</div></div>
      <?php foreach ($platforms as $pk => $pv): if (($publishStats[$pk] ?? 0) > 0): ?>
      <div class="stat-card"><div class="num" style="color:var(--ok)"><?=$publishStats[$pk]?></div><div class="label"><?=$pv['name']?></div></div>
      <?php endif; endforeach; ?>
    </div>

    <!-- 平台适配器与凭据 -->
    <div class="card" style="margin-bottom:24px">
      <h2>🔌 平台适配器与凭据</h2>
      <p class="sub" style="margin-bottom:12px">有开放 API 的平台填好凭据即真发；**通用 Webhook** 可对接任意外部发布器（n8n/Make/自建）；无 API 的平台生成原生文案后手动发布。</p>
      <?php $adapters = pub_adapters(); foreach ($adapters as $aid => $ad): $cfg = pub_adapter_cfg($aid); $ready = pub_adapter_ready($aid); $isManual = ($ad['mode'] ?? '') === 'manual'; ?>
      <div style="border-bottom:1px solid var(--border-soft,var(--border));padding:10px 0">
        <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap">
          <b><?=htmlspecialchars($ad['name'])?></b>
          <span class="badge <?=$isManual ? 'badge-gray' : 'badge-green'?>"><?=$isManual ? '手动平台' : 'API 直发'?></span>
          <?php if (!$isManual): ?><span class="badge <?=$ready ? 'badge-green' : 'badge-yellow'?>"><?=$ready ? '已就绪' : '未配置'?></span><?php endif; ?>
        </div>
        <?php if (!empty($ad['fields'])): ?>
        <div class="field-row" data-ad="<?=htmlspecialchars($aid)?>" style="margin-top:8px;align-items:flex-end">
          <?php foreach ($ad['fields'] as $fk => $flabel): ?>
          <div class="field"><label style="font-size:12px"><?=htmlspecialchars($flabel)?></label><input class="inp sm" data-f="<?=htmlspecialchars($fk)?>" value="<?=htmlspecialchars((string)($cfg[$fk] ?? ''))?>" <?=(stripos($fk, 'token') !== false || stripos($fk, 'secret') !== false || stripos($fk, 'password') !== false || stripos($fk, 'key') !== false) ? 'type="password"' : ''?>></div>
          <?php endforeach; ?>
          <button class="btn btn-ghost btn-sm" onclick="paSave('<?=htmlspecialchars($aid)?>',this)">保存</button>
          <button class="btn btn-s btn-sm" onclick="paTest('<?=htmlspecialchars($aid)?>',this)">测试</button>
        </div>
        <?php endif; ?>
      </div>
      <?php endforeach; ?>
      <span class="note mono" id="paMsg" style="display:block;margin-top:10px"></span>
    </div>
<script>
const PA_CSRF = <?=json_encode(csrf_token())?>;
async function paPost(p){ return (await fetch('/api/publish-adapters.php',{method:'POST',headers:{'Content-Type':'application/json','X-CSRF-Token':PA_CSRF},body:JSON.stringify(p)})).json(); }
function paFields(id){ const box=document.querySelector('[data-ad="'+id+'"]'); const o={action:'save',id:id}; if(box) box.querySelectorAll('[data-f]').forEach(el=>o[el.getAttribute('data-f')]=el.value); return o; }
async function paSave(id, btn){ btn.disabled=true; const r=await paPost(paFields(id)); document.getElementById('paMsg').textContent = r.ok ? ('已保存'+(r.ready?'，已就绪':'，仍缺凭据')) : (r.error||'保存失败'); btn.disabled=false; if(r.ok) setTimeout(()=>location.reload(),500); }
async function paTest(id, btn){ btn.disabled=true; document.getElementById('paMsg').textContent='测试中…'; const r=await paPost({action:'test', id:id}); document.getElementById('paMsg').textContent = r.message || (r.ok?'成功':'失败'); btn.disabled=false; }
</script>

    <!-- 发布表单 -->
    <div class="card" style="margin-bottom:24px">
      <h2>🚀 发布内容对象</h2>
      <form method="post">
        <?= csrf_field() ?>
        <div class="field-row">
          <div class="field">
            <label>选择内容对象（按类型分组）</label>
            <select name="object_ref" required style="width:100%;padding:8px 12px;border:1.5px solid var(--border);border-radius:8px">
              <option value="">— 选择要发布的内容对象 —</option>
              <?php foreach ($objectsByType as $label => $list): ?>
              <optgroup label="<?=htmlspecialchars((string)$label)?>">
                <?php foreach ($list as $o): ?>
                <option value="<?=htmlspecialchars($o['type'] . ':' . $o['id'])?>"><?=htmlspecialchars($o['title'])?></option>
                <?php endforeach; ?>
              </optgroup>
              <?php endforeach; ?>
            </select>
          </div>
        </div>
        <div class="field">
          <label>发布平台</label>
          <div style="display:flex;flex-wrap:wrap;gap:10px">
            <?php foreach ($platforms as $pk => $pv): ?>
            <label style="display:flex;align-items:center;gap:6px;cursor:pointer;padding:8px 14px;border:1.5px solid var(--border);border-radius:10px;font-size:13px">
              <input type="checkbox" name="platforms[]" value="<?=$pk?>" style="width:16px;height:16px">
              <?=$pv['name']?><?=!empty($pv['variant'])?' <span style="color:var(--text-3);font-size:11px">·自动变体</span>':''?>
            </label>
            <?php endforeach; ?>
          </div>
        </div>
        <div class="flex gap-3" style="margin-top:12px">
          <button type="submit" name="publish" class="btn btn-primary" data-confirm="确认立即发布？">📤 立即发布</button>
          <div class="field" style="display:flex;align-items:center;gap:8px;margin:0">
            <input type="datetime-local" name="send_at" style="padding:8px 12px;border:1.5px solid var(--border);border-radius:8px">
            <button type="submit" name="schedule" class="btn btn-ghost">⏰ 定时发布</button>
          </div>
        </div>
      </form>
    </div>

    <!-- 平台说明 -->
    <div class="card" style="margin-bottom:24px;padding:16px">
      <h2 style="margin-bottom:12px">🔌 平台说明</h2>
      <table style="width:100%">
        <thead><tr><th>平台</th><th>发布方式</th><th>说明</th></tr></thead>
        <tbody>
          <tr><td><strong>微信公众号</strong></td><td>自动群发</td><td>需在「企业微信/公众号设置」配置 AppID/Secret；图文需先上传素材获取 media_id</td></tr>
          <tr><td><strong>邮件推送</strong></td><td>自动群发</td><td>推送给 newsletter 订阅者，需配置 SMTP</td></tr>
          <tr><td><strong>知乎/小红书/LinkedIn/X/Facebook/B站</strong></td><td>生成分享内容</td><td>自动按平台生成标题/摘要变体 + 链接，复制到对应平台手动发布</td></tr>
        </tbody>
      </table>
    </div>

    <!-- 定时队列 -->
    <?php if ($queue): ?>
    <div class="card" style="margin-bottom:24px;padding:0;overflow:auto">
      <div style="padding:14px 20px;background:var(--surface-2)"><h2 style="margin:0">⏰ 定时发布队列</h2></div>
      <table>
        <thead><tr><th>文章</th><th>平台</th><th>时间</th><th>状态</th><th>操作</th></tr></thead>
        <tbody>
        <?php foreach ($queue as $t): if (($t['status']??'')==='sent') continue; ?>
          <tr>
            <td class="text-sm"><?=htmlspecialchars($t['title'] ?? '')?></td>
            <td><?=implode(', ', array_map(fn($p)=>$platforms[$p]['name']??$p, $t['platforms'] ?? []))?></td>
            <td class="text-sm text-muted"><?=htmlspecialchars($t['send_at'] ?? '')?></td>
            <td><span class="badge badge-yellow">待发布</span></td>
            <td>
              <form method="post" style="display:inline">
                <?= csrf_field() ?>
                <input type="hidden" name="cancel" value="1">
                <input type="hidden" name="id" value="<?=htmlspecialchars($t['id'])?>">
                <button class="btn btn-ghost btn-sm" style="color:var(--danger)">取消</button>
              </form>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <?php endif; ?>

    <!-- 发布记录 -->
    <?php if ($log): ?>
    <div class="card" style="padding:0;overflow:auto">
      <div style="padding:14px 20px;background:var(--surface-2)"><h2 style="margin:0">🕘 发布记录</h2></div>
      <table>
        <thead><tr><th>时间</th><th>文章</th><th>平台</th><th>结果</th></tr></thead>
        <tbody>
        <?php foreach ($log as $l): ?>
          <tr>
            <td class="text-sm"><?=htmlspecialchars($l['time'] ?? '')?></td>
            <td class="text-sm"><?=htmlspecialchars($l['title'] ?? '')?></td>
            <td>
              <?php foreach ($l['platforms'] ?? [] as $p): ?>
              <span class="badge badge-gray" style="font-size:11px"><?=$platforms[$p]['name'] ?? $p?></span>
              <?php endforeach; ?>
            </td>
            <td>
              <?php foreach ($l['results'] ?? [] as $p => $r): ?>
              <?=pub_result_cell($p, is_array($r) ? $r : ['ok' => false, 'message' => ''], $platforms)?>
              <?php endforeach; ?>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <?php endif; ?>
  </div>
</div>
<script>
/* 复制平台文案：剪贴板 + 按钮反馈 */
document.addEventListener('click', function (e) {
  var btn = e.target.closest('.pub-copy');
  if (!btn) return;
  var text = btn.dataset.copy || '';
  function done() {
    var old = btn.textContent;
    btn.textContent = '✓ 已复制';
    btn.style.color = 'var(--ok)';
    setTimeout(function () { btn.textContent = old; btn.style.color = ''; }, 1800);
  }
  if (navigator.clipboard && navigator.clipboard.writeText) {
    navigator.clipboard.writeText(text).then(done).catch(function () { fallbackCopy(text, done); });
  } else fallbackCopy(text, done);
});
function fallbackCopy(text, done) {
  var ta = document.createElement('textarea');
  ta.value = text; ta.style.position = 'fixed'; ta.style.opacity = '0';
  document.body.appendChild(ta); ta.select();
  try { document.execCommand('copy'); done(); } catch (e) {}
  ta.remove();
}
</script>
<?php admin_footer(); ?>
