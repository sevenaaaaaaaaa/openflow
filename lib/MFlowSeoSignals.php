<?php
declare(strict_types=1);
/**
 * 风媒 MFlow · SEO 与 GEO 附带能力：SEO 强制环比周/月报（RULES-10）+ 外部情报流 + 14 天效果验证
 *
 * 这些是 MFlow 内容 SEO/GEO 的配套需求，原先在 inFlow 单独开了「SEO 环比 · 情报与验证」入口，现收归
 * /content-hub?tab=seo&sub=reports|feed|verify。inFlow 不再另设入口，只在 Glance 里消费同步过来的信号
 * （glance_mflow_signals()：最新报告环比 / 衰减页 / 情报数 / 验证中数）。
 */

require_once __DIR__ . '/SeoReportSystem.php';
require_once __DIR__ . '/InFlowProDeckBridge.php';

if (!function_exists('mflow_seo_subs')) {

    /**
     * SEO 中心 tab => content-hub?tab=seo 的二级视图 key 映射。
     * 旧入口 /seo-center?tab=xxx 会 302 到对应 sub；SEO 中心内部仍以原 tab key 组织子页。
     */
    function mflow_seo_center_map(): array {
        return [
            'pages'      => 'center',
            'tools'      => 'audit',
            'batch'      => 'batch',
            'console'    => 'console',
            'structured' => 'structured',
            'images'     => 'images',
            'redirects'  => 'redirects',
            'bots'       => 'bots',
        ];
    }

    function mflow_seo_center_sub_for_tab(string $centerTab): string {
        $map = mflow_seo_center_map();
        return $map[$centerTab] ?? 'center';
    }

    function mflow_seo_center_tab_for_sub(string $sub): ?string {
        static $flip = null;
        if ($flip === null) $flip = array_flip(mflow_seo_center_map());
        return $flip[$sub] ?? null;
    }

    /** SEO 与 GEO 页签下的二级视图（含原 SEO 中心 8 个子页，收口到同一入口） */
    function mflow_seo_subs(): array {
        return [
            'tools'      => 'SEO / GEO 工具',
            'center'     => '页面 SEO',
            'audit'      => 'SEO 工具',
            'batch'      => '批量策略',
            'console'    => '站长工具',
            'structured' => '结构化数据',
            'images'     => '图片 SEO',
            'redirects'  => '301 重定向',
            'bots'       => '爬虫洞察',
            'reports'    => 'SEO 环比周/月报',
            'feed'       => '外部情报流',
            'verify'     => '14 天效果验证',
        ];
    }

    function mflow_seo_url(string $sub, array $extra = []): string {
        return '/content-hub?' . http_build_query(array_merge(['tab' => 'seo', 'sub' => $sub], $extra));
    }

    /**
     * 处理 SEO 报告相关 POST（生成周/月报、衰减页回炉、发布 ProDeck）。
     *
     * @return array{msg:string,type:string,report:?array}
     */
    function mflow_seo_handle_post(): array {
        $out = ['msg' => '', 'type' => 'success', 'report' => null];
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST' || !isset($_POST['seo_act'])) return $out;
        csrf_verify();
        $act = (string)$_POST['seo_act'];
        $op = (string)($_SESSION['admin_user'] ?? 'admin');
        $targetReportId = '';
        if ($act === 'generate_weekly' || $act === 'generate_monthly') {
            $gen = seo_report_generate($act === 'generate_monthly' ? 'monthly' : 'weekly', [
                'anchor_date'   => trim((string)($_POST['anchor_date'] ?? '')),
                'enqueue_decay' => !empty($_POST['enqueue_decay']),
            ]);
            if (!empty($gen['ok'])) {
                $out['report'] = $gen['report'];
                $targetReportId = (string)($gen['report']['id'] ?? '');
                $out['msg'] = '已生成 ' . (string)$gen['report']['title'] . '（RULES-10 强制环比校验通过），已同步到 inFlow Glance。';
            } else {
                $out['type'] = 'error';
                $out['msg'] = '生成失败：' . (string)($gen['error'] ?? '未知错误');
            }
        } elseif ($act === 'enqueue_decay' && !empty($_POST['report_id'])) {
            $loaded = seo_report_get((string)$_POST['report_id']);
            if ($loaded && !empty($loaded['decay_pages'])) {
                $enq = seo_report_enqueue_decay_tasks((array)$loaded['decay_pages'], (string)($loaded['period_key'] ?? date('Y-m')));
                $out['report'] = $loaded;
                $targetReportId = (string)$_POST['report_id'];
                $out['msg'] = '已将 ' . count($enq) . ' 个衰减页面推入 MFlow decay_rework 改稿队列。';
            }
        } elseif ($act === 'publish_prodeck') {
            $rid = trim((string)($_POST['report_id'] ?? ''));
            $pd = inflow_publish_seo_report_to_prodeck($rid, $op);
            if (!empty($pd['ok'])) {
                $out['msg'] = '已发布至 ProDeck 交互式报表（v' . (int)$pd['version'] . '）：' . (string)$pd['url'] . '（支持历史版本对比、团队批注与分享）。';
                if ($rid !== '') {
                    $out['report'] = seo_report_get($rid);
                    $targetReportId = $rid;
                }
            } else {
                $out['type'] = 'error';
                $out['msg'] = '同步 ProDeck 失败：' . (string)($pd['error'] ?? '未知错误');
            }
        } elseif ($act === 'publish_insights_prodeck') {
            $pd = inflow_publish_insights_digest_to_prodeck($op);
            if (!empty($pd['ok'])) {
                $out['msg'] = '已将情报与 14 天验证看板同步至 ProDeck（v' . (int)$pd['version'] . '）：' . (string)$pd['url'];
            } else {
                $out['type'] = 'error';
                $out['msg'] = '同步失败：' . (string)($pd['error'] ?? '未知错误');
            }
        }
        if (function_exists('admin_workspace_prg')) {
            $prgUrl = null;
            if ($out['type'] !== 'error' && $out['msg'] !== '' && $targetReportId !== '') {
                $path = parse_url((string)($_SERVER['REQUEST_URI'] ?? '/content-hub'), PHP_URL_PATH);
                $path = is_string($path) && $path !== '' ? $path : '/content-hub';
                $q = $_GET;
                $q['tab'] = 'seo';
                $q['sub'] = 'reports';
                $q['report_id'] = $targetReportId;
                $prgUrl = $path . '?' . http_build_query($q);
            }
            admin_workspace_prg($out['type'], $out['msg'], [], $prgUrl);
        }
        return $out;
    }

    /** SEO 环比报告视图 */
    function mflow_seo_render_reports(?array $active = null): void {
        $list = seo_report_list('', 30);
        if ($active === null) {
            $reqId = trim((string)($_GET['report_id'] ?? ''));
            if ($reqId !== '') $active = seo_report_get($reqId);
            elseif (!empty($list[0]['id'])) $active = seo_report_get((string)$list[0]['id']);
        }
        ?>
      <div class="card" style="margin-bottom:16px">
        <div style="display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap">
          <div>
            <h2 style="margin:0 0 4px">SEO 周报 / 月报强制环比（RULES-10）</h2>
            <p class="text-sm text-muted" style="margin:0">所有维度强制输出上期 vs 本期绝对变化、百分比及不等长窗口日均值，每节产出「问题 / 根源 / 缓解」三段洞察；衰减页一键回流 MFlow 改稿。最新报告自动同步到 <?php if (function_exists('admin_workspace_can') && admin_workspace_can('insights')): ?><a href="/insights?tab=glance">inFlow Glance</a><?php else: ?>inFlow Glance<?php endif; ?>。</p>
          </div>
          <div style="display:flex;gap:8px;flex-wrap:wrap">
            <?php foreach ([['generate_weekly', '生成本周 SEO 环比周报', 'btn-primary'], ['generate_monthly', '生成本月 SEO 环比月报', 'btn-ghost'], ['publish_insights_prodeck', '📊 同步情报看板到 ProDeck', 'btn-ghost']] as [$act, $label, $cls]): ?>
            <form method="post" action="<?=htmlspecialchars(mflow_seo_url('reports'))?>" style="display:inline-flex;margin:0">
              <?=csrf_field()?><input type="hidden" name="seo_act" value="<?=$act?>">
              <button class="btn <?=$cls?> btn-sm"><?=htmlspecialchars($label)?></button>
            </form>
            <?php endforeach; ?>
          </div>
        </div>
      </div>

      <?php if ($active): $w = (array)($active['window'] ?? []); $rid = (string)$active['id']; ?>
        <div class="card" style="margin-bottom:16px">
          <div style="display:flex;align-items:center;justify-content:space-between;gap:10px;flex-wrap:wrap;margin-bottom:12px">
            <div>
              <h3 style="margin:0"><?=htmlspecialchars((string)$active['title'])?></h3>
              <div class="text-sm text-muted">
                本期 <code><?=htmlspecialchars((string)($w['current_start'] ?? ''))?></code>～<code><?=htmlspecialchars((string)($w['current_end'] ?? ''))?></code>（<?=(int)($w['current_days'] ?? 0)?>天）
                vs 上期 <code><?=htmlspecialchars((string)($w['prev_start'] ?? ''))?></code>～<code><?=htmlspecialchars((string)($w['prev_end'] ?? ''))?></code>（<?=(int)($w['prev_days'] ?? 0)?>天）
                <?php if (!empty($w['unequal_window'])): ?><span class="badge badge-gray">已启用日均值口径</span><?php endif; ?>
              </div>
            </div>
            <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center">
              <form method="post" action="<?=htmlspecialchars(mflow_seo_url('reports'))?>" style="margin:0">
                <?=csrf_field()?><input type="hidden" name="seo_act" value="publish_prodeck"><input type="hidden" name="report_id" value="<?=htmlspecialchars($rid)?>">
                <button class="btn btn-primary btn-sm">📊 发布为 ProDeck 交互式报表</button>
              </form>
              <?php $pdSlug = 'inflow-seo-' . (strtolower((string)($active['period_type'] ?? 'weekly')) === 'monthly' ? 'monthly' : 'weekly'); ?>
              <?php if (rh_project($pdSlug)): ?><a class="btn btn-ghost btn-sm" href="/r/<?=htmlspecialchars($pdSlug)?>" target="_blank">打开 ProDeck 报表 ↗</a><?php endif; ?>
              <?php if (!empty($active['decay_pages'])): ?>
              <form method="post" action="<?=htmlspecialchars(mflow_seo_url('reports'))?>" style="margin:0">
                <?=csrf_field()?><input type="hidden" name="seo_act" value="enqueue_decay"><input type="hidden" name="report_id" value="<?=htmlspecialchars($rid)?>">
                <button class="btn btn-ghost btn-sm">将 <?=count($active['decay_pages'])?> 个衰减页推入 MFlow 回炉</button>
              </form>
              <?php endif; ?>
            </div>
          </div>

          <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(175px,1fr));gap:10px;margin-bottom:16px">
            <?php foreach ((array)($active['core_metrics'] ?? []) as $m):
              $tr = (string)($m['trend'] ?? 'flat');
              $col = $tr === 'up' || $tr === 'new' ? 'var(--ok)' : ($tr === 'down' ? 'var(--danger)' : 'var(--muted)');
            ?>
            <div class="card" style="padding:14px;margin:0">
              <div class="text-sm text-muted"><?=htmlspecialchars((string)$m['label'])?></div>
              <div style="font-size:22px;font-weight:800;margin-top:4px"><?=htmlspecialchars(seo_report_fmt_num((float)$m['current']) . (string)$m['unit'])?></div>
              <div class="text-sm" style="color:<?=$col?>;margin-top:4px"><?=htmlspecialchars((string)$m['display_mom'])?></div>
              <div class="text-sm text-muted">上期：<?=htmlspecialchars(seo_report_fmt_num((float)$m['previous']) . (string)$m['unit'])?></div>
            </div>
            <?php endforeach; ?>
          </div>

          <?php foreach ((array)($active['sections'] ?? []) as $sec): $ins = (array)($sec['insight'] ?? []); ?>
          <div style="padding:12px 14px;border:1px solid var(--border);border-radius:10px;margin-bottom:10px;background:var(--surface-2)">
            <strong><?=htmlspecialchars((string)($sec['title'] ?? ''))?></strong>
            <div class="text-sm" style="margin-top:6px">💡 <b>问题</b>：<?=htmlspecialchars((string)($ins['problem'] ?? ''))?></div>
            <div class="text-sm" style="margin-top:3px">🔍 <b>根源</b>：<?=htmlspecialchars((string)($ins['root_cause'] ?? ''))?></div>
            <div class="text-sm" style="margin-top:3px">🛠 <b>缓解</b>：<?=htmlspecialchars((string)($ins['mitigation'] ?? ''))?></div>
          </div>
          <?php endforeach; ?>

          <?php if (!empty($active['markdown'])): ?>
          <details style="margin-top:12px">
            <summary class="text-sm" style="cursor:pointer;color:var(--accent)">查看 / 复制完整 Markdown 报告原文</summary>
            <pre style="margin-top:8px;padding:12px;border-radius:8px;background:var(--surface-2);overflow:auto;max-height:360px;font-size:12px"><?=htmlspecialchars((string)$active['markdown'])?></pre>
          </details>
          <?php endif; ?>
        </div>
      <?php else: ?>
        <div class="card" style="margin-bottom:16px">
          <?=empty_state('尚未生成 SEO 环比报告', '点击上方「生成本周 SEO 环比周报」或「生成本月 SEO 环比月报」，系统将基于真实流量、内容、线索与营收数据产出符合 RULES-10 的强制环比报告。')?>
        </div>
      <?php endif; ?>

      <?php if ($list): ?>
      <div class="card">
        <h3 style="margin-top:0">历史周报 / 月报归档（<?=count($list)?>）</h3>
        <table>
          <thead><tr><th>类型</th><th>标题与周期</th><th>PV 环比</th><th>自然搜索环比</th><th>衰减页</th><th>操作</th></tr></thead>
          <tbody>
            <?php foreach ($list as $sr): ?>
            <tr>
              <td><span class="badge badge-gray"><?=($sr['period_type'] ?? '') === 'monthly' ? '月报' : '周报'?></span></td>
              <td><strong><?=htmlspecialchars((string)($sr['title'] ?? ''))?></strong><div class="text-sm text-muted"><?=htmlspecialchars((string)($sr['current_start'] ?? ''))?> ～ <?=htmlspecialchars((string)($sr['current_end'] ?? ''))?></div></td>
              <td class="text-sm"><?=htmlspecialchars((string)($sr['headline_mom']['pageviews'] ?? '—'))?></td>
              <td class="text-sm"><?=htmlspecialchars((string)($sr['headline_mom']['organic_visits'] ?? '—'))?></td>
              <td><?=(int)($sr['decay_count'] ?? 0)?></td>
              <td><a class="btn btn-ghost btn-sm" href="<?=htmlspecialchars(mflow_seo_url('reports', ['report_id' => (string)($sr['id'] ?? '')]))?>">查看</a></td>
            </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <?php endif; ?>
        <?php
    }
}
