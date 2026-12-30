<?php
/**
 * 洞澜 inFlow · 洞察 Insight 主工作台（/insights）—— 内核是 CDP
 *
 *   Glance      ：一屏经营总览（原「洞察总览」+「运营分析」合并升级：KPI 环比 · 趋势 · 漏斗 · 渠道 · RFM · 异常信号 · 流失挽回）
 *   洞察        ：CDP 数据中台 + 分析与归因 + 人群与标签 + A/B 测试（原 CDP / 运营分析与归因 / A/B / 人群标签 四个入口合一）
 *   自定义报表  ：多组件报表看板，组件 1:1 对应 ProDeck 驾驶舱 block，一键发布到 ProDeck
 *   埋点与接入  ：SDK / 圈选埋点 / 数据连接器 / 热力图 / 回放 / 漏斗巡检
 *
 * 「SEO 环比 · 情报与验证」属于风媒 MFlow 的 SEO/GEO 附带需求，已迁至 /content-hub?tab=seo，
 * 这里只在 Glance 中消费其同步信号；旧链接自动 302 到新位置。
 */
require_once __DIR__ . '/config.php';
require_once dirname(__DIR__) . '/lib/InFlowWorkspace.php';
require_once dirname(__DIR__) . '/lib/InsightGlance.php';
require_once dirname(__DIR__) . '/lib/ReportEngine.php';
require_once dirname(__DIR__) . '/lib/ProDeck.php';
require_once dirname(__DIR__) . '/includes/pd-blocks.php';
require_login();
require_workspace('insights');

// 旧页签 → 新位置（不丢任何书签 / 站内链接）
$insTab = (string)($_GET['tab'] ?? 'glance');
$mflowMoved = ['seo_reports' => 'reports', 'feed' => 'feed', 'verify' => 'verify'];
if (isset($mflowMoved[$insTab])) {
    $q = ['tab' => 'seo', 'sub' => $mflowMoved[$insTab]];
    if (!empty($_GET['report_id'])) $q['report_id'] = (string)$_GET['report_id'];
    header('Location: /content-hub?' . http_build_query($q), true, 302);
    exit;
}
$legacyTabs = ['overview' => 'glance', 'analytics' => 'insight', 'cdp' => 'insight', 'abtests' => 'insight', 'audience' => 'insight'];
$legacyAnchor = ['cdp' => 'cdp', 'analytics' => 'analysis', 'abtests' => 'ab', 'audience' => 'audience'][$insTab] ?? '';
$insTab = $legacyTabs[$insTab] ?? $insTab;
$tabs = ['glance' => 'Glance', 'insight' => '洞察', 'reports' => '自定义报表', 'tracking' => '埋点与接入'];
$channelTabs = ['console', 'config'];   // CDP × inFlow 通道（属于 CDP 底座，归在「洞察」下）

// 统一页签权限（D4）：顶部可见页签 = 可访问页签；无权或不存在的页签回退到首个可用页签
$insTabPerms = [
    'glance'  => ['insights'],
    'insight' => ['analytics', 'cdp', 'segments', 'abtests'],
    'reports' => ['analytics'],
    'tracking' => ['tracking'],
    'config'  => ['analytics', 'cdp', 'segments', 'abtests'],
    'console' => ['analytics', 'cdp', 'segments', 'abtests'],
];
$insCanTab = static function (string $tk) use ($insTabPerms): bool {
    return has_perm('settings') || has_any_perm($insTabPerms[$tk] ?? []);
};
$allowedTabs = [];
foreach ($tabs as $tk => $tl) if ($insCanTab($tk)) $allowedTabs[$tk] = $tl;
if (in_array($insTab, $channelTabs, true)) {
    if (!$insCanTab($insTab)) $insTab = (string)(array_key_first($allowedTabs) ?? 'glance');
} elseif (!isset($allowedTabs[$insTab])) {
    $insTab = (string)(array_key_first($allowedTabs) ?? 'glance');
}
$navTab = in_array($insTab, $channelTabs, true) ? 'insight' : $insTab;

$msgText = '';
$msgType = 'success';
$days = glance_days($_GET['days'] ?? 7);
$op = (string)($_SESSION['admin_user'] ?? 'admin');

if ($insTab === 'glance' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    if (isset($_POST['winback'])) {
        if (!function_exists('analytics_send_winback')) require_once dirname(__DIR__) . '/lib/AnalyticsSystem.php';
        $res = analytics_send_winback((string)$_POST['winback']);
        [$msgType, $msgText] = !empty($res['ok']) ? ['success', '挽回邮件已发送'] : ['error', '发送失败：' . ($res['error'] ?? '未知错误')];
    } elseif (($_POST['glance_act'] ?? '') === 'publish_prodeck') {
        $pd = glance_publish_prodeck($days, $op);
        [$msgType, $msgText] = !empty($pd['ok'])
            ? ['success', '已发布到 ProDeck（v' . (int)$pd['version'] . '）：' . $pd['url'] . ' —— 可批注、回溯历史版本、分享给团队']
            : ['error', '发布失败：' . ($pd['error'] ?? '未知错误')];
    }
    if ($msgType !== 'error' && $msgText !== '' && function_exists('admin_workspace_prg')) {
        admin_workspace_prg($msgType, $msgText);
    }
}

$ifPostRes = null;
if (in_array($insTab, $channelTabs, true) && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $ifPostRes = inflow_handle_post();
}

$ifMetrics = inflow_cdp_metrics();
$glance = $insTab === 'glance' ? glance_build($days) : null;

admin_header('洞澜 inFlow · ' . $tabs[$navTab]);
?>
<style>
.if-hub-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(220px,1fr));gap:10px;margin-top:12px}
.if-hub-card{display:flex;flex-direction:column;gap:4px;padding:13px 14px;border:1px solid var(--border);border-radius:11px;background:var(--surface-2);text-decoration:none;color:inherit;transition:.15s}
.if-hub-card:hover{border-color:var(--accent);background:var(--surface)}
.if-hub-card strong{font-size:13.5px}
.if-hub-card span{font-size:12px;color:var(--muted);line-height:1.45;display:-webkit-box;-webkit-line-clamp:1;-webkit-box-orient:vertical;overflow:hidden}
.if-sec{scroll-margin-top:80px}
.if-sec-h{display:flex;align-items:flex-end;justify-content:space-between;gap:10px;flex-wrap:wrap}
.if-sec-h h2{margin:0 0 4px}
.if-chips{display:flex;gap:6px;flex-wrap:wrap;align-items:center}
.if-chip{padding:5px 12px;border:1px solid var(--border);border-radius:999px;font-size:12.5px;text-decoration:none;color:var(--fg);background:var(--surface)}
.if-chip.on{background:var(--accent);border-color:var(--accent);color:var(--on-accent,#fff)}
.if-toolbar{display:flex;align-items:center;justify-content:space-between;gap:10px;flex-wrap:wrap;margin:0 0 14px}
.rp-shell{display:grid;grid-template-columns:240px minmax(0,1fr);gap:16px;align-items:start}
@media(max-width:980px){.rp-shell{grid-template-columns:1fr}}
.rp-w{border:1px solid var(--border);border-radius:10px;padding:10px;margin-bottom:8px;background:var(--surface-2)}
.rp-w-row{display:flex;gap:6px;flex-wrap:wrap;align-items:center}
.rp-w-row select,.rp-w-row input{padding:6px 8px;border:1px solid var(--border);border-radius:8px;background:var(--surface);color:var(--fg);font-size:12.5px}
.rp-w textarea{width:100%;min-height:64px;margin-top:6px;padding:8px;border:1px solid var(--border);border-radius:8px;background:var(--surface);color:var(--fg);font-size:12.5px;font-family:inherit}
.rp-type{font-size:11px;font-weight:700;padding:2px 8px;border-radius:99px;background:var(--accent-soft);color:var(--accent)}
.rp-saved a{display:block;padding:7px 8px;border-radius:8px;text-decoration:none;color:inherit;font-size:13px}
.rp-saved a:hover,.rp-saved a.on{background:var(--hover)}
</style>
<div class="admin-layout">
  <?php admin_sidebar('insights'); ?>
  <div class="main">
    <?=admin_page_head([
        'title' => '洞澜 inFlow',
        'tag' => '洞察 Insight · 内核 CDP',
        'tagline' => '一屏看经营，再下钻洞察、人群与实验。',
        'help' => ['title' => 'inFlow 洞察中心', 'text' => 'Glance 一屏看经营 · 洞察（CDP / 分析归因 / 人群标签 / A/B）· 自定义报表一键发布 ProDeck · 埋点与接入。'],
        'actions' => array_values(array_filter([
            has_any_perm(['insights', 'analytics', 'cdp', 'segments', 'abtests', 'tracking', 'settings']) ? ['label' => '🤖 问数据', 'href' => '/ask-data', 'class' => 'btn btn-ghost btn-sm'] : null,
            has_perm('prodeck') ? ['label' => '📐 ProDeck', 'href' => '/prodeck', 'class' => 'btn btn-ghost btn-sm'] : null,
        ])),
    ]) ?>

    <?php
    $insTabItems = [];
    foreach ($allowedTabs as $tk => $tl) {
        $insTabItems[] = ['label' => (string)$tl, 'href' => '/insights?tab=' . $tk, 'on' => $navTab === $tk];
    }
    echo admin_tab_nav($insTabItems, ['provider' => 'insight-flow', 'aria' => '洞澜 inFlow 功能']);
    ?>

    <?php require_once dirname(__DIR__) . '/includes/intent-canvas-widget.php'; render_intent_canvas_widget(['scope' => 'insight']); ?>

    <?php if ($msgText !== ''): ?><?=msg($msgType, $msgText)?><?php endif; ?>

<?php if ($insTab === 'glance'): $sig = $glance['signals']; $glanceDeck = rh_project('inflow-glance'); ?>
    <div class="if-toolbar">
      <div class="if-chips">
        <?php foreach (glance_periods() as $pd => $pl): ?>
        <a class="if-chip<?=$pd === $days ? ' on' : ''?>" href="/insights?tab=glance&amp;days=<?=$pd?>"><?=htmlspecialchars($pl)?></a>
        <?php endforeach; ?>
        <span class="text-sm text-muted" title="所有 KPI 均与上一等长周期环比">环比上期</span>
      </div>
      <div style="display:flex;gap:6px;flex-wrap:wrap">
        <form method="post" action="/insights?tab=glance&amp;days=<?=$days?>" style="margin:0"><?=csrf_field()?><input type="hidden" name="glance_act" value="publish_prodeck"><button class="btn btn-primary btn-sm">📊 发布 Glance 到 ProDeck</button></form>
        <?php if ($glanceDeck): ?><a class="btn btn-ghost btn-sm" href="/r/inflow-glance" target="_blank">打开 ProDeck 驾驶舱 ↗</a><?php endif; ?>
        <?php if (isset($allowedTabs['reports'])): ?><a class="btn btn-ghost btn-sm" href="/insights?tab=reports">＋ 自定义报表</a><?php endif; ?>
      </div>
    </div>

    <?=pdx_render_blocks($glance['state']['blocks'], ['pair' => true])?>

    <?php $canSeeMflow = admin_workspace_can('content-hub'); ?>
    <div class="pdx-grid2">
      <div class="card">
        <div class="if-sec-h"><h3 style="margin:0">🔗 风媒 MFlow · SEO / GEO 同步信号</h3><?php if ($canSeeMflow): ?><a class="btn btn-ghost btn-sm" href="<?=htmlspecialchars($sig['url'])?>">去 MFlow 处理 →</a><?php endif; ?></div>
        <?php if ($sig['seo']): ?>
        <div class="text-sm" style="margin-top:10px;line-height:1.8">
          <div><b><?=htmlspecialchars($sig['seo']['title'])?></b> <span class="text-muted"><?=htmlspecialchars($sig['seo']['period'])?></span></div>
          <div>PV 环比 <b><?=htmlspecialchars($sig['seo']['pageviews_mom'])?></b> · 自然搜索环比 <b><?=htmlspecialchars($sig['seo']['organic_mom'])?></b> · 衰减页 <b><?=(int)$sig['seo']['decay']?></b></div>
          <?php if ($canSeeMflow): ?><div><a href="<?=htmlspecialchars($sig['seo']['url'])?>">查看完整报告</a></div><?php endif; ?>
        </div>
        <?php else: ?>
        <p class="text-sm text-muted" style="margin:10px 0 0" title="MFlow 尚未生成 SEO 环比报告；生成后最新环比与衰减页会自动出现在这里。">MFlow 尚未生成 SEO 环比报告。</p>
        <?php endif; ?>
        <?php if ($canSeeMflow): ?>
        <div style="display:flex;gap:8px;flex-wrap:wrap;margin-top:12px">
          <a class="btn btn-ghost btn-sm" href="/content-hub?tab=seo&amp;sub=feed">📡 外部情报 <?=(int)$sig['intel']?></a>
          <a class="btn btn-ghost btn-sm" href="/content-hub?tab=seo&amp;sub=verify">⏱️ 14 天验证中 <?=(int)$sig['pending_verify']?></a>
        </div>
        <?php endif; ?>
      </div>
      <div class="card">
        <div class="if-sec-h"><h3 style="margin:0">🤖 AI 解读</h3><button type="button" class="btn btn-s btn-sm" onclick="ofInsLoad(true)">✨ 生成洞察</button></div>
        <div id="ofInsight" style="min-height:64px;margin-top:10px"><div class="text-sm text-muted" title="AI 解读近 30 天 CDP 行为、线索与成交中的异常，并给出可执行建议。">解读近 30 天 CDP 异常，给出可执行建议。</div></div>
      </div>
    </div>

    <div class="card" style="padding:0;overflow:auto">
      <div class="if-sec-h" style="padding:16px 18px 0"><h3 style="margin:0">🚨 流失挽回（<?=count($glance['at_risk'])?> 位可挽回会员）</h3><span class="text-sm text-muted">7–30 天未互动但有消费记录</span></div>
      <table>
        <thead><tr><th>会员</th><th>邮箱</th><th>未互动</th><th>累计消费</th><th></th></tr></thead>
        <tbody>
          <?php if (!$glance['at_risk']): ?><tr><td colspan="5" class="text-muted">当前没有需要挽回的会员 🎉</td></tr><?php endif; ?>
          <?php foreach (array_slice($glance['at_risk'], 0, 12) as $m): ?>
          <tr>
            <td><strong><?=htmlspecialchars((string)($m['name'] ?: '—'))?></strong></td>
            <td class="text-sm text-muted"><?=htmlspecialchars((string)$m['email'])?></td>
            <td><span class="badge <?=(int)$m['r'] >= 21 ? 'badge-red' : 'badge-yellow'?>"><?=(int)$m['r']?> 天</span></td>
            <td>¥<?=number_format((float)$m['m'], 2)?></td>
            <td><form method="post" action="/insights?tab=glance&amp;days=<?=$days?>" style="margin:0" data-confirm="给 <?=htmlspecialchars((string)$m['email'])?> 发一封挽回邮件？"><?=csrf_field()?><button type="submit" name="winback" value="<?=htmlspecialchars((string)($m['id'] ?? $m['email']))?>" class="btn btn-ghost btn-sm">发挽回邮件</button></form></td>
          </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>

<?php elseif ($navTab === 'insight'):
    // D4：洞察分区卡片与子页守卫一致，当前角色无权访问的入口不展示，避免点入 403
    $insLinkPerms = [
        '/cdp' => ['cdp', 'leads', 'analytics', 'settings'],
        '/profiling' => ['profiling', 'cdp', 'analytics', 'settings'],
        '/event-dictionary' => ['cdp', 'analytics', 'settings'],
        '/frequency-cap' => ['cdp', 'analytics', 'settings'],
        '/ask-data' => ['insights', 'analytics', 'cdp', 'segments', 'abtests', 'tracking', 'settings'],
        '/insights?tab=config' => ['analytics', 'cdp', 'segments', 'abtests', 'settings'],
        '/realtime' => ['analytics', 'settings'],
        '/path-analysis' => ['analytics', 'settings'],
        '/attribution' => ['analytics', 'dashboard', 'settings'],
        '/attribution-model' => ['analytics', 'settings'],
        '/share-kols' => ['analytics', 'dashboard', 'settings'],
        '/ma-platforms' => ['cdp', 'settings'],
        '/reports' => ['analytics', 'settings'],
        '/report-subscribe' => ['analytics', 'settings'],
        '/insights?tab=reports' => ['analytics', 'settings'],
        '/segments' => ['segments', 'settings'],
        '/command?tab=audience' => [],
        '/audience-live' => ['cdp', 'settings'],
        '/tag-rules' => ['segments', 'settings'],
        '/destinations' => ['segments', 'settings'],
        '/abtests' => ['abtests', 'analytics', 'settings'],
        '/landing-pages?tab=ab' => ['landing', 'conversion', 'pages', 'settings'],
        '/automation?tab=ab' => ['automation', 'settings'],
    ];
    $insLinkCan = static function (string $url) use ($insLinkPerms): bool {
        if (!isset($insLinkPerms[$url])) return true;
        $perms = $insLinkPerms[$url];
        return !$perms || has_any_perm($perms);
    };
    $secLabelFor = ['cdp' => '🗄️ CDP 数据中台', 'analysis' => '📈 分析与归因', 'audience' => '👥 人群与标签', 'ab' => '🧪 A/B 测试'];
    $sectionShort = [
        'cdp' => '客户画像、身份合并与 CDP 通道。',
        'analysis' => '实时访客、归因与自定义报表。',
        'audience' => '规则分群、标签与人群激活。',
        'ab' => '分流实验、显著性与胜出版本放量。',
    ];
    $sections = [
        'cdp' => ['🗄️ CDP 数据中台', '统一客户画像、跨端身份合并、标准事件字典、触达频控，以及与 inFlow 情报服务的双向通道。', '/cdp', '进入 CDP 中台', [
            ['/cdp', '🗄️ CDP 中台', '全域事件流、客户档案（' . number_format((int)$ifMetrics['profiles']) . '）与身份合并'],
            ['/profiling', '👤 用户画像', '群体属性分布、活跃度与生命周期分层'],
            ['/event-dictionary', '📖 事件字典', '标准事件 Schema、属性校验与命名规范'],
            ['/frequency-cap', '🚦 触达频控', '按渠道设置日/周触达上限，防过度营销'],
            ['/ask-data', '🤖 问数据', '一句话向 CDP 与订单库提问，输出图表结论'],
            ['/insights?tab=config', '🔌 CDP × inFlow 通道', 'HMAC 双向通道：事件/订单出站，情报与验证回写'],
        ]],
        'analysis' => ['📈 分析与归因', '实时访客、路径、多触点归因、分享裂变与广告回传；结果可沉淀为自定义报表并发布到 ProDeck。', '/insights?tab=reports', '新建自定义报表', [
            ['/realtime', '⚡ 实时数据', '在线访客、实时来源与活跃页面'],
            ['/path-analysis', '🔀 路径分析', '站内流转桑基图与流失节点'],
            ['/attribution', '🎯 增长归因', 'UTM / 渠道 / 内容 首次与末次成交归因'],
            ['/attribution-model', '🧮 多触点归因模型', '线性 / 时间衰减 / U 型 / 数据驱动对比'],
            ['/share-kols', '📣 分享传播与 KOL', '社媒分享链路与核心传播节点'],
            ['/ma-platforms', '📤 广告平台回传', 'Meta CAPI / Google Ads / 巨量 服务端回传'],
            ['/reports', '🔎 单指标探索 · 下钻', '任意维度 × 指标快速探索，逐行下钻原始记录'],
            ['/report-subscribe', '📬 报表订阅', '定时把经营与归因报表推送给管理层'],
        ]],
        'audience' => ['👥 人群与标签', '规则分群、一句话圈人、实时人群、自动打标与人群激活（推送到 UserLoop / 广告 / 企微）。', '/segments', '管理分群', [
            ['/segments', '🎯 用户分群', '按行为、属性、订单与学习进度动态圈人'],
            ['/command?tab=audience', '🔍 一句话圈人', '自然语言描述 → 自动生成分群规则'],
            ['/audience-live', '⚡ 实时人群', '在线人数、今日新增与分群实时变化'],
            ['/tag-rules', '🏷️ 标签体系', '自动化规则打标与生命周期标签治理'],
            ['/destinations', '🚀 人群激活', '分群推送到 UserLoop、广告平台与企微'],
        ]],
        'ab' => ['🧪 A/B 测试', '受控分流、两比例 z 检验显著性与胜出版本放量；落地页与触达文案实验统一在这里看结果。', '/abtests', '进入实验管理', [
            ['/abtests', '🧪 实验与分流', '页面 / 文案 / 定价 / 转化实验'],
            ['/landing-pages?tab=ab', '🧱 落地页 A/B', '魔块 WebsFlow 落地页变体胜率检验'],
            ['/automation?tab=ab', '🔄 触达文案 A/B', 'UserLoop 邮件与自动化分流检验'],
        ]],
    ];
    $sections = array_filter($sections, static function (array $__sec) use ($insLinkCan): bool {
        if ($insLinkCan((string)$__sec[2])) return true;
        foreach (($__sec[4] ?? []) as $__card) if ($insLinkCan((string)$__card[0])) return true;
        return false;
    });
?>
    <div class="if-toolbar">
      <div class="if-chips">
        <?php foreach ($secLabelFor as $__sid => $__sl): if (!isset($sections[$__sid])) continue; ?>
        <a class="if-chip" href="#<?=$__sid?>"><?=$__sl?></a>
        <?php endforeach; ?>
      </div>
      <span class="text-sm text-muted">CDP 画像 <b><?=number_format((int)$ifMetrics['profiles'])?></b> · 行为事件 <b><?=number_format((int)$ifMetrics['events'])?></b> · <?=$ifMetrics['outbound_ready'] ? 'inFlow 出站已连通' : '本地 CDP 模式'?></span>
    </div>

    <?php if (in_array($insTab, $channelTabs, true)): ?>
    <div class="card if-sec" id="channel">
      <div class="if-sec-h" style="margin-bottom:10px"><h2>🔌 CDP × inFlow 通道</h2>
        <div class="if-chips"><a class="if-chip<?=$insTab === 'config' ? ' on' : ''?>" href="/insights?tab=config">通道配置</a><a class="if-chip<?=$insTab === 'console' ? ' on' : ''?>" href="/insights?tab=console">inFlow 控制台</a></div>
      </div>
      <?php inflow_render_workspace(['base_url' => '/insights', 'sub_param' => 'tab', 'sub' => $insTab, 'embedded' => true, 'render_tabs' => false, 'post_result' => $ifPostRes]); ?>
    </div>
    <?php endif; ?>

    <?php foreach ($sections as $sid => [$st, $sd, $su, $sl, $cards]): ?>
    <div class="card if-sec" id="<?=$sid?>">
      <div class="if-sec-h">
        <div><h2><?=htmlspecialchars($st)?></h2><p class="text-sm text-muted" style="margin:0" title="<?=htmlspecialchars($sd)?>"><?=htmlspecialchars($sectionShort[$sid])?></p></div>
        <?php if ($insLinkCan((string)$su)): ?><a class="btn btn-primary btn-sm" href="<?=htmlspecialchars($su)?>"><?=htmlspecialchars($sl)?> →</a><?php endif; ?>
      </div>
      <div class="if-hub-grid">
        <?php foreach ($cards as [$cu, $ct, $cd]): if (!$insLinkCan((string)$cu)) continue; ?>
        <a class="if-hub-card" href="<?=htmlspecialchars($cu)?>" title="<?=htmlspecialchars($ct . ' · ' . $cd)?>"><strong><?=htmlspecialchars($ct)?></strong><span><?=htmlspecialchars($cd)?></span></a>
        <?php endforeach; ?>
      </div>
    </div>
    <?php endforeach; ?>
    <?php if ($legacyAnchor !== ''): ?><script>document.addEventListener('DOMContentLoaded',function(){var el=document.getElementById(<?=json_encode($legacyAnchor)?>);if(el)el.scrollIntoView();});</script><?php endif; ?>

<?php elseif ($insTab === 'reports'):
    $saved = report_saved();
    $curId = (string)($_GET['id'] ?? '');
    $cur = $curId !== '' ? report_find($curId) : null;
    $boot = $cur ? ['id' => $cur['id'], 'name' => $cur['name'], 'desc' => (string)($cur['desc'] ?? ''), 'days' => (int)($cur['days'] ?? ($cur['spec']['days'] ?? 30)), 'widgets' => report_widgets_of($cur), 'prodeck' => !empty($cur['prodeck_slug']) ? '/r/' . $cur['prodeck_slug'] : ''] : null;
?>
    <div class="rp-shell">
      <div>
        <div class="card rp-saved">
          <div class="if-sec-h" style="margin-bottom:6px"><h3 style="margin:0;font-size:14px">我的报表（<?=count($saved)?>）</h3><a class="btn btn-ghost btn-xs" href="/insights?tab=reports">＋ 新建</a></div>
          <?php if (!$saved): ?><div class="text-sm text-muted">还没有报表，右侧选一个模板开始，或 <button type="button" class="btn btn-ghost btn-xs" data-of-agent-open data-agent-intent="圈出近 7 天活跃未付费访客并用邮件自动召回">让 Agent 帮我做</button></div><?php endif; ?>
          <?php foreach ($saved as $r): ?>
          <a href="/insights?tab=reports&amp;id=<?=urlencode((string)$r['id'])?>" class="<?=$curId === $r['id'] ? 'on' : ''?>"><?=htmlspecialchars((string)$r['name'])?><?php if (!empty($r['prodeck_slug'])): ?> <span class="badge badge-blue" style="font-size:10px">ProDeck</span><?php endif; ?></a>
          <?php endforeach; ?>
        </div>
        <div class="card text-sm text-muted" style="line-height:1.6">
          <b style="color:var(--fg)">组件 = ProDeck 驾驶舱 block</b> · 5 类组件，预览即发布效果
          <span class="icw-hint" title="KPI（含上期环比）· 条形图 · 每日趋势 · 明细表 · 文本结论。发布后在 ProDeck 可批注、回溯版本、分享。">?</span>
        </div>
      </div>
      <div>
        <div class="card">
          <div class="rp-w-row" style="margin-bottom:8px">
            <input id="rpName" placeholder="报表名称（如：每周经营周报）" style="flex:1;min-width:200px;font-size:14px;font-weight:600">
            <select id="rpDays"><?php foreach ([7, 14, 30, 90, 180, 365] as $d): ?><option value="<?=$d?>">近 <?=$d?> 天</option><?php endforeach; ?></select>
          </div>
          <input id="rpDesc" placeholder="一句话说明（可选，会作为报表开头的说明文本）" style="width:100%;padding:7px 9px;border:1px solid var(--border);border-radius:8px;background:var(--surface);color:var(--fg);font-size:12.5px;margin-bottom:10px">
          <div class="rp-w-row" style="margin-bottom:10px">
            <span class="text-sm text-muted">模板：</span>
            <button class="btn btn-ghost btn-xs" onclick="rpTpl('weekly')">经营周报</button>
            <button class="btn btn-ghost btn-xs" onclick="rpTpl('channel')">渠道与归因</button>
            <button class="btn btn-ghost btn-xs" onclick="rpTpl('content')">内容表现</button>
            <button class="btn btn-ghost btn-xs" onclick="rpTpl('sales')">销售与线索</button>
          </div>
          <div id="rpWidgets"></div>
          <div class="rp-w-row" style="margin-top:6px">
            <span class="text-sm text-muted">添加组件：</span>
            <button class="btn btn-ghost btn-xs" onclick="rpAdd('kpi')">＋ KPI</button>
            <button class="btn btn-ghost btn-xs" onclick="rpAdd('chart')">＋ 条形图</button>
            <button class="btn btn-ghost btn-xs" onclick="rpAdd('trend')">＋ 每日趋势</button>
            <button class="btn btn-ghost btn-xs" onclick="rpAdd('table')">＋ 明细表</button>
            <button class="btn btn-ghost btn-xs" onclick="rpAdd('text')">＋ 文本结论</button>
          </div>
          <div class="rp-w-row" style="margin-top:12px;padding-top:12px;border-top:1px solid var(--border)">
            <button class="btn btn-ghost btn-sm" onclick="rpPreview()">👁 预览</button>
            <button class="btn btn-p btn-sm" onclick="rpSave()">💾 保存</button>
            <button class="btn btn-primary btn-sm" id="rpPubBtn" onclick="rpPublish()">📊 发布到 ProDeck</button>
            <a class="btn btn-ghost btn-sm" id="rpDeckLink" target="_blank" style="display:none">打开 ProDeck ↗</a>
            <button class="btn btn-ghost btn-sm" id="rpDelBtn" style="display:none;color:var(--danger);margin-left:auto" onclick="rpDelete()">删除</button>
            <span class="text-sm text-muted" id="rpMsg"></span>
          </div>
        </div>
        <div id="rpPreview"><div class="card text-sm text-muted">点「预览」查看发布到 ProDeck 后的效果。</div></div>
      </div>
    </div>
<script>
const RP_CSRF = <?=json_encode(csrf_token())?>;
const RP_META = <?=json_encode(['dimensions' => report_dimensions(), 'metrics' => report_metrics()], JSON_UNESCAPED_UNICODE)?>;
const RP_TYPES = {kpi:'KPI',chart:'条形图',trend:'每日趋势',table:'明细表',text:'文本结论'};
const RP_SRC = {events:'行为事件',orders:'订单',leads:'线索'};
let RP = <?=json_encode($boot ?: ['id' => '', 'name' => '', 'desc' => '', 'days' => 30, 'widgets' => [], 'prodeck' => ''], JSON_UNESCAPED_UNICODE)?>;
const RP_TPL = {
  weekly: {name:'每周经营周报', days:7, widgets:[
    {type:'kpi',source:'events',metric:'users',title:'访客'},{type:'kpi',source:'leads',metric:'leads',title:'新线索'},
    {type:'kpi',source:'orders',metric:'orders',title:'订单'},{type:'kpi',source:'orders',metric:'revenue',title:'成交额'},
    {type:'trend',source:'events',metric:'users',title:'每日访客'},{type:'trend',source:'orders',metric:'revenue',title:'每日成交额'},
    {type:'chart',source:'events',metric:'users',dimension:'utm_source',title:'访客来源'},{type:'table',source:'orders',metric:'revenue',dimension:'course',title:'商品成交'},
    {type:'text',title:'本周结论',md:'- 亮点：\n- 问题：\n- 下周动作：'}]},
  channel: {name:'渠道与归因', days:30, widgets:[
    {type:'kpi',source:'events',metric:'users',title:'访客'},{type:'kpi',source:'events',metric:'sessions',title:'会话'},
    {type:'chart',source:'events',metric:'users',dimension:'utm_source',title:'UTM 来源'},{type:'chart',source:'events',metric:'users',dimension:'utm_campaign',title:'UTM 活动'},
    {type:'table',source:'events',metric:'users',dimension:'utm_medium',title:'UTM 媒介明细'},{type:'chart',source:'orders',metric:'revenue',dimension:'source',title:'订单来源成交额'}]},
  content: {name:'内容表现', days:30, widgets:[
    {type:'kpi',source:'events',metric:'events',title:'页面浏览',filters:[{field:'event',op:'eq',value:'page_view'}]},
    {type:'trend',source:'events',metric:'users',title:'每日访客'},
    {type:'table',source:'events',metric:'users',dimension:'page',title:'页面访客 Top',limit:15},
    {type:'chart',source:'events',metric:'events',dimension:'device',title:'设备分布'}]},
  sales: {name:'销售与线索', days:30, widgets:[
    {type:'kpi',source:'leads',metric:'leads',title:'线索'},{type:'kpi',source:'leads',metric:'pipeline_value',title:'管道金额'},
    {type:'kpi',source:'orders',metric:'buyers',title:'成交人数'},{type:'chart',source:'leads',metric:'leads',dimension:'stage',title:'线索阶段'},
    {type:'chart',source:'leads',metric:'leads',dimension:'source',title:'线索来源'},{type:'table',source:'leads',metric:'pipeline_value',dimension:'owner',title:'负责人管道'}]}
};
function rpEsc(s){ return String(s==null?'':s).replace(/[&<>"]/g,function(c){return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c];}); }
function rpOpts(map, cur){ return Object.entries(map).map(([k,v])=>'<option value="'+k+'"'+(k===cur?' selected':'')+'>'+rpEsc(v)+'</option>').join(''); }
function rpMsg(t){ document.getElementById('rpMsg').textContent = t||''; }
function rpRender(){
  document.getElementById('rpName').value = RP.name||'';
  document.getElementById('rpDesc').value = RP.desc||'';
  document.getElementById('rpDays').value = String(RP.days||30);
  const box = document.getElementById('rpWidgets');
  if (!RP.widgets.length) { box.innerHTML = '<div class="text-sm text-muted" style="padding:10px 0">还没有组件：选一个模板，或从下方添加。</div>'; }
  else box.innerHTML = RP.widgets.map(function(w,i){
    let h = '<div class="rp-w"><div class="rp-w-row"><span class="rp-type">'+RP_TYPES[w.type]+'</span>'
      + '<input data-i="'+i+'" data-k="title" value="'+rpEsc(w.title||'')+'" placeholder="标题（可选）" style="flex:1;min-width:140px">';
    if (w.type !== 'text') {
      const src = w.source||'events';
      h += '<select data-i="'+i+'" data-k="source">'+rpOpts(RP_SRC, src)+'</select>'
        + '<select data-i="'+i+'" data-k="metric">'+rpOpts(RP_META.metrics[src]||{}, w.metric)+'</select>';
      if (w.type === 'chart' || w.type === 'table') h += '<span class="text-sm text-muted">按</span><select data-i="'+i+'" data-k="dimension">'+rpOpts(RP_META.dimensions[src]||{}, w.dimension)+'</select>'
        + '<input data-i="'+i+'" data-k="limit" type="number" min="3" max="30" value="'+(w.limit||10)+'" title="显示条数" style="width:60px">';
    }
    h += '<button class="btn btn-ghost btn-xs" onclick="rpMove('+i+',-1)" title="上移">↑</button><button class="btn btn-ghost btn-xs" onclick="rpMove('+i+',1)" title="下移">↓</button>'
      + '<button class="btn btn-ghost btn-xs" style="color:var(--danger)" onclick="rpDel('+i+')">✕</button></div>';
    if (w.type === 'text') h += '<textarea data-i="'+i+'" data-k="md" placeholder="支持 ## 标题、- 列表、**粗体**">'+rpEsc(w.md||'')+'</textarea>';
    else {
      const f = (w.filters||[])[0]||{};
      const dims = RP_META.dimensions[w.source||'events']||{};
      h += '<div class="rp-w-row" style="margin-top:6px"><span class="text-sm text-muted">筛选</span><select data-i="'+i+'" data-f="field"><option value="">不筛选</option>'+rpOpts(dims, f.field)+'</select>'
        + '<select data-i="'+i+'" data-f="op">'+rpOpts({eq:'等于',neq:'不等于',contains:'包含',in:'属于(逗号分隔)'}, f.op||'eq')+'</select>'
        + '<input data-i="'+i+'" data-f="value" value="'+rpEsc(f.value||'')+'" placeholder="值" style="flex:1;min-width:100px"></div>';
    }
    return h + '</div>';
  }).join('');
  box.querySelectorAll('[data-k]').forEach(function(el){ el.addEventListener('change', function(){
    const w = RP.widgets[+el.dataset.i], k = el.dataset.k;
    w[k] = k === 'limit' ? +el.value : el.value;
    if (k === 'source') { w.metric = Object.keys(RP_META.metrics[w.source])[0]; w.dimension = Object.keys(RP_META.dimensions[w.source])[0]; w.filters = []; rpRender(); }
  }); });
  box.querySelectorAll('[data-f]').forEach(function(el){ el.addEventListener('change', function(){
    const w = RP.widgets[+el.dataset.i]; const f = Object.assign({op:'eq'}, (w.filters||[])[0]||{}); f[el.dataset.f] = el.value;
    w.filters = f.field && f.value ? [f] : (f.field || f.value ? [f] : []);
  }); });
  const link = document.getElementById('rpDeckLink');
  link.style.display = RP.prodeck ? '' : 'none'; if (RP.prodeck) link.href = RP.prodeck;
  document.getElementById('rpDelBtn').style.display = RP.id ? '' : 'none';
}
function rpSync(){ RP.name = document.getElementById('rpName').value.trim(); RP.desc = document.getElementById('rpDesc').value.trim(); RP.days = +document.getElementById('rpDays').value; }
function rpAdd(t){ rpSync(); const w = {type:t,title:''}; if (t==='text') w.md=''; else { w.source='events'; w.metric='users'; w.dimension= t==='trend'?'day':'page'; w.limit=10; w.filters=[]; } RP.widgets.push(w); rpRender(); }
function rpDel(i){ rpSync(); RP.widgets.splice(i,1); rpRender(); }
function rpMove(i,d){ rpSync(); const j=i+d; if (j<0||j>=RP.widgets.length) return; const t=RP.widgets[i]; RP.widgets[i]=RP.widgets[j]; RP.widgets[j]=t; rpRender(); }
function rpTpl(k){ const t = JSON.parse(JSON.stringify(RP_TPL[k])); RP.name = RP.name || t.name; RP.days = t.days; RP.widgets = t.widgets; rpRender(); rpPreview(); }
async function rpPost(p){ return (await fetch('/api/reports.php',{method:'POST',headers:{'Content-Type':'application/json','X-CSRF-Token':RP_CSRF},body:JSON.stringify(p)})).json(); }
async function rpPreview(){
  rpSync(); if (!RP.widgets.length) { rpMsg('先添加组件'); return; }
  rpMsg('计算中…');
  const r = await rpPost({action:'board', name:RP.name||'未命名报表', desc:RP.desc, days:RP.days, widgets:RP.widgets});
  rpMsg(r.ok ? '' : (r.error||'预览失败'));
  if (r.ok) document.getElementById('rpPreview').innerHTML = '<div class="card" style="background:transparent;border-style:dashed"><h2 style="margin:0 0 12px">'+rpEsc(r.state.title)+'</h2>'+r.html+'</div>';
}
async function rpSave(){
  rpSync(); if (!RP.name) { rpMsg('先填报表名称'); return null; } if (!RP.widgets.length) { rpMsg('先添加组件'); return null; }
  const r = await rpPost({action:'save', id:RP.id, name:RP.name, desc:RP.desc, days:RP.days, widgets:RP.widgets});
  if (!r.ok) { rpMsg(r.error||'保存失败'); return null; }
  const fresh = !RP.id; RP.id = r.report.id; rpMsg('已保存');
  if (fresh) history.replaceState(null,'','/insights?tab=reports&id='+encodeURIComponent(RP.id));
  rpRender(); rpPreview(); return r.report;
}
async function rpPublish(){
  const saved = await rpSave(); if (!saved) return;
  const b = document.getElementById('rpPubBtn'); b.disabled = true; rpMsg('发布中…');
  const r = await rpPost({action:'publish_prodeck', id:RP.id}); b.disabled = false;
  if (!r.ok) { rpMsg(r.error||'发布失败'); return; }
  RP.prodeck = r.url; rpRender(); rpMsg('已发布到 ProDeck v'+r.version+'（'+r.url+'）');
}
async function rpDelete(){
  const ok = await ofConfirm({message:'删除该报表？（已发布的 ProDeck 项目保留）', danger:true, okText:'删除'});
  if (!ok) return; const r = await rpPost({action:'delete', id:RP.id}); if (r.ok) location.href='/insights?tab=reports';
}
document.addEventListener('DOMContentLoaded', function(){ rpRender(); if (RP.widgets.length) rpPreview(); });
</script>

<?php else: ?>
    <div class="card">
      <div class="if-sec-h">
        <div><h2>📡 埋点与接入</h2><p class="text-sm text-muted" style="margin:0" title="CDP 的数据入口：一行 SDK、圈选埋点、第三方脚本、连接器与 Webhook，以及热力图、会话回放与漏斗巡检。">SDK、圈选埋点、连接器与回放巡检。</p></div>
        <a class="btn btn-primary btn-sm" href="/tracking">进入埋点配置 →</a>
      </div>
      <div class="if-hub-grid">
        <?php foreach ([
            ['/tracking', '📍 埋点与 SDK 接入', '一行脚本安装、事件调试与健康状态'],
            ['/click-tracking', '👆 可视化圈选埋点', '免写代码圈选按钮与关键转化元素'],
            ['/manage-scripts', '📜 第三方脚本管理', '统一注入分析 / 像素脚本'],
            ['/data-connector', '🔌 数据连接器', '拉取与同步外部 SaaS / 数据库事件'],
            ['/inbound', '📥 入站 Webhook', '接收任意外部系统实时业务事件'],
            ['/data-sync', '🔄 外部连接与同步', 'Notion 等外部知识 / 数据源同步'],
            ['/heatmap', '🔥 点击热力图', '点击热区与滚动深度可视化'],
            ['/session-replay', '🎬 会话回放', '真实访客操作录屏回放，定位卡点'],
            ['/funnel-guard', '🛡️ 漏斗巡检', '关键注册 / 下单漏斗跌落自动预警'],
        ] as [$cu, $ct, $cd]): ?>
        <a class="if-hub-card" href="<?=htmlspecialchars($cu)?>" title="<?=htmlspecialchars($ct . ' · ' . $cd)?>"><strong><?=htmlspecialchars($ct)?></strong><span><?=htmlspecialchars($cd)?></span></a>
        <?php endforeach; ?>
      </div>
    </div>
<?php endif; ?>
  </div>
</div>
<?php admin_footer(); ?>
<script>
// AI 解读（复用 CdpInsight::generate）
function ofInsLoad(force) {
  var box = document.getElementById('ofInsight'); if (!box) return;
  if (force) box.innerHTML = '<div class="text-sm text-muted" style="padding:12px 0">AI 正在解读…</div>';
  fetch('/api/cdp-insight.php?action=insights&days=30', {credentials:'include'})
    .then(function(r){ return r.json(); }).then(function(d){
      if (!d.ok) { box.innerHTML = '<div class="text-sm text-muted">解读失败</div>'; return; }
      var esc = function(s){ return String(s==null?'':s).replace(/[&<>"]/g,function(c){return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c];}); };
      var h = '';
      if (d.summary) h += '<div style="padding:10px 12px;background:var(--surface-2);border-radius:10px;margin-bottom:10px;font-size:13.5px;line-height:1.7">📌 ' + esc(d.summary) + '</div>';
      (d.actions||[]).forEach(function(a){ h += '<div style="padding:7px 10px;background:var(--surface-2);border-radius:8px;margin-bottom:6px;font-size:13px">→ <strong>'+esc(a.title)+'</strong><div class="text-sm text-muted">'+esc(a.detail)+'</div></div>'; });
      (d.insights||[]).forEach(function(i){ h += '<div style="font-size:13px;padding:7px 10px;background:var(--surface-2);border-radius:8px;margin-bottom:6px">💡 '+esc(i.title)+' — '+esc(i.detail)+'</div>'; });
      box.innerHTML = h || '<div class="text-sm text-muted">暂无数据。</div>';
    }).catch(function(){ box.innerHTML = '<div class="text-sm text-muted">网络异常</div>'; });
}
</script>
