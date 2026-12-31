<?php
declare(strict_types=1);
/**
 * 可复用 V1 组件：Agent 需求入口 → 可执行能力画布 → 底部备选功能池 → 一键保存 Flow/Loop
 *
 * 用法：
 *   require_once dirname(__DIR__) . '/includes/intent-canvas-widget.php';
 *   render_intent_canvas_widget(['scope' => 'studio', 'expanded' => true]);          // 完整画布
 *   render_intent_canvas_widget(['scope' => 'touch']);                               // 默认紧凑启动条
 *   render_intent_canvas_widget(['scope' => 'touch', 'page' => 'landing-pages']);    // 页面感知快捷意图
 *   render_intent_canvas_widget(['scope' => 'studio', 'mode' => 'inline']);          // 内嵌兼容模式
 *
 * 样式在 assets/admin-ui.css（.icw-*），交互在 assets/admin-ui.js（window.__ofInitIntentCanvas /
 * window.ofAgentOpen），本文件只输出结构与 JSON 初始化数据。
 */
require_once dirname(__DIR__) . '/lib/IntentCanvas.php';

function render_intent_canvas_widget(array $opts = []): void {
    $scope = (string)($opts['scope'] ?? 'studio');
    $page = (string)($opts['page'] ?? '');
    $mode = (string)($opts['mode'] ?? '');
    if (!in_array($mode, ['compact', 'expanded', 'inline'], true)) {
        $mode = (array_key_exists('expanded', $opts) ? (bool)$opts['expanded'] : $scope === 'studio')
            ? 'expanded'
            : 'compact';
    }
    $expanded = $mode === 'inline' ? true : (array_key_exists('expanded', $opts) ? (bool)$opts['expanded'] : $mode !== 'compact');
    $display = ic_scope_config($scope, $page);
    $title = trim((string)($opts['title'] ?? $display['title']));
    if ($title === '') $title = $display['title'];
    $title = mb_substr($title, 0, 16, 'UTF-8');
    $placeholder = trim((string)($opts['placeholder'] ?? $display['placeholder']));
    if ($placeholder === '') $placeholder = $display['placeholder'];
    $defaultIntent = (string)($opts['default_intent'] ?? '');
    $uidBase = 'icw_' . preg_replace('/[^a-z0-9_]/i', '', $scope) . ($page !== '' ? '_' . preg_replace('/[^a-z0-9_]/i', '', $page) : '');
    static $seq = 0;
    $uid = $uidBase . (++$seq > 1 ? '_' . $seq : '');
    $quickIntents = ic_quick_intents($scope, $page);
    $initialPlan = ic_plan_from_intent($defaultIntent, $scope);
    $allCatalog = array_values(ic_node_catalog());
    $csrf = function_exists('csrf_token') ? csrf_token() : '';
    $isCompact = $mode === 'compact';
    $modeClass = $isCompact ? 'icw-compact' : ($mode === 'inline' ? 'icw-inline' : 'icw-expanded');
    ?>
<section class="icw-shell <?=htmlspecialchars($modeClass)?>" id="<?=htmlspecialchars($uid)?>" data-scope="<?=htmlspecialchars($scope)?>" data-mode="<?=htmlspecialchars($mode)?>" data-expanded="<?=$expanded ? '1' : '0'?>" aria-label="<?=htmlspecialchars($title)?>">
  <div class="icw-top">
    <?php if ($isCompact): ?>
    <div class="icw-compact-bar">
      <span class="icw-badge">Agent</span>
      <form class="icw-form icw-form-inline" data-icw-form>
        <label class="icw-sr" for="<?=htmlspecialchars($uid)?>-input"><?=htmlspecialchars($title)?>需求</label>
        <input id="<?=htmlspecialchars($uid)?>-input" type="text" class="icw-input" data-icw-input value="<?=htmlspecialchars($defaultIntent)?>" placeholder="<?=htmlspecialchars($placeholder)?>" aria-label="<?=htmlspecialchars($title)?>需求">
        <button type="submit" class="btn btn-primary btn-sm" data-icw-plan-btn>生成画布</button>
      </form>
      <button type="button" class="btn btn-ghost btn-sm icw-toggle-btn" data-icw-toggle aria-expanded="<?=$expanded ? 'true' : 'false'?>" aria-controls="<?=htmlspecialchars($uid)?>-workspace"><?=$expanded ? '收起 ▴' : '展开 ▾'?></button>
    </div>
    <?php else: ?>
    <div class="icw-head">
      <div class="icw-head-main">
        <span class="icw-badge">Agent</span>
        <strong class="icw-title"><?=htmlspecialchars($title)?></strong>
      </div>
      <?php if ($mode === 'expanded' && !$expanded): ?>
      <button type="button" class="btn btn-ghost btn-sm icw-toggle-btn" data-icw-toggle aria-expanded="false" aria-controls="<?=htmlspecialchars($uid)?>-workspace">展开 ▾</button>
      <?php endif; ?>
    </div>
    <form class="icw-form" data-icw-form>
      <label class="icw-sr" for="<?=htmlspecialchars($uid)?>-input"><?=htmlspecialchars($title)?>需求</label>
      <input id="<?=htmlspecialchars($uid)?>-input" type="text" class="icw-input" data-icw-input value="<?=htmlspecialchars($defaultIntent)?>" placeholder="<?=htmlspecialchars($placeholder)?>" aria-label="<?=htmlspecialchars($title)?>需求">
      <button type="submit" class="btn btn-primary btn-sm" data-icw-plan-btn>生成画布</button>
    </form>
    <?php endif; ?>
    <div class="icw-chips" aria-label="快捷需求">
      <?php foreach ($quickIntents as $qi): ?>
      <button type="button" class="icw-chip" data-icw-chip="<?=htmlspecialchars((string)$qi['intent'])?>"><?=htmlspecialchars((string)$qi['label'])?></button>
      <?php endforeach; ?>
    </div>
  </div>

  <div class="icw-workspace" id="<?=htmlspecialchars($uid)?>-workspace" data-icw-workspace tabindex="-1" role="region" aria-label="<?=htmlspecialchars($title)?>工作区"<?=$isCompact && !$expanded ? ' hidden' : ''?>>
    <div class="icw-bar">
      <div class="icw-summary" data-icw-summary role="status" aria-live="polite"><?=htmlspecialchars((string)($initialPlan['summary'] ?? ''))?></div>
      <div class="icw-save-row">
        <label class="icw-sr" for="<?=htmlspecialchars($uid)?>-flowname">编排记录名称</label>
        <input id="<?=htmlspecialchars($uid)?>-flowname" type="text" class="icw-flow-name" data-icw-flow-name value="<?=htmlspecialchars((string)($initialPlan['flow_name'] ?? '编排记录'))?>" placeholder="为这条编排记录命名">
        <button type="button" class="btn btn-primary btn-sm" data-icw-save="flow">保存为编排记录</button>
        <button type="button" class="btn btn-ghost btn-sm" data-icw-save="loop">另存为 Loop 定义</button>
        <button type="button" class="btn btn-ghost btn-sm" data-icw-automation title="把这条能力链转成自动化草稿（默认停用，需确认后启用）；只有事件触发语义的动作能转">生成自动化草稿</button>
      </div>
      <p class="text-sm text-muted" style="margin:6px 0 0">编排记录只保存这条能力链，<strong>不会自动运行</strong>；要让它自己跑，请在「自动化流程」里确认创建并启用。</p>
    </div>

    <div class="icw-notice" data-icw-notice role="status" aria-live="polite" hidden></div>

    <!-- 主画布：真实后台能力节点链 -->
    <div class="icw-canvas-wrap">
      <div class="icw-canvas-head">
        <span class="icw-canvas-label">① 工作流</span>
        <span class="icw-hint" title="点击节点在画布内配置并执行，完成后可继续下一节点或保存为编排记录">?</span>
      </div>
      <div class="icw-track" data-icw-track></div>
    </div>

    <!-- 当前选中节点的基础操作区（原地执行 + 进传统后台精调） -->
    <div class="icw-inspector" data-icw-inspector hidden></div>

    <!-- 底部备选功能池：其余后台真实能力，点 ＋ 即刻挂上画布 -->
    <div class="icw-dock">
      <div class="icw-dock-head">
        <span class="icw-canvas-label">② 备选能力池</span>
        <div class="icw-dock-filters" data-icw-filters>
          <button type="button" class="icw-flt on" data-area="all">全部</button>
          <button type="button" class="icw-flt" data-area="touch">触达</button>
          <button type="button" class="icw-flt" data-area="insight">洞察</button>
          <button type="button" class="icw-flt" data-area="personalize">个性化</button>
          <button type="button" class="icw-flt" data-area="sales">销售 EcoFlow</button>
        </div>
      </div>
      <div class="icw-dock-grid" data-icw-dock></div>
    </div>
  </div>
</section>
<script type="application/json" data-icw-init="<?=htmlspecialchars($uid)?>"><?=json_encode([
    'csrf'    => $csrf,
    'catalog' => $allCatalog,
    'plan'    => $initialPlan,
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT)?></script>
<?php
}
