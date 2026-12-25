<?php
declare(strict_types=1);
/**
 * Litmus 全链路深度打通契约测试：
 *  1. 多项目知识库双向同步（ProjectProfiles profiles/{pid}/docs/*.md）
 *  2. 三类画布互通（增长编排画布 + WebsFlow 页面画布 + MFlow 看板画布 + canvas_snapshot 回流）
 *  3. ProDeck 动态项目打通（Litmus 推文档生成版本化 ProDeck 项目 + 拉取 ProDeck 摘要）
 *  4. Litmus ↔ LinkTo 邮件管道流转（出站带 [OF-PIPE:<token>] → 邮件回复「批准」真发布草稿并进倒计时 + 入站 [PRODECK:slug] / [MFLOW] 自动分流）
 */

$tmp = sys_get_temp_dir() . '/of_lm_pd_ep_' . bin2hex(random_bytes(4));
@mkdir($tmp . '/articles', 0777, true);
@mkdir($tmp . '/knowledge', 0777, true);
@mkdir($tmp . '/profiles', 0777, true);
file_put_contents($tmp . '/plugins.json', json_encode([
    'enabled' => [
        'connector-linkto' => true,
        'connector-litmus' => true,
        'mflow-geo'        => true,
        'userloop-engine'  => true,
    ],
], JSON_UNESCAPED_UNICODE));

putenv('OF_DATA_DIR=' . $tmp);
putenv('OF_UPLOAD_DIR=' . $tmp . '/uploads');
$_SERVER['HTTP_HOST'] = 'nownexts.com';
$_SERVER['REQUEST_URI'] = '/command';
$_SESSION['admin_login'] = true;
$_SESSION['admin_user'] = 'boss';
$_SESSION['admin_role'] = 'admin';

require_once __DIR__ . '/../admin/config.php';
restore_exception_handler();
require_once __DIR__ . '/../lib/Database.php';
require_once __DIR__ . '/../lib/ProjectProfiles.php';
require_once __DIR__ . '/../lib/ProDeck.php';
require_once __DIR__ . '/../lib/WebsFlowStudio.php';
require_once __DIR__ . '/../lib/OfferCampaignBackbone.php';
require_once __DIR__ . '/../lib/MFlowFactory.php';
require_once __DIR__ . '/../lib/EmailPipeRelay.php';
require_once __DIR__ . '/../lib/ActionExecutor.php';

Database::reset($tmp . '/openflow.db');
rh_ensure();
wf_studio_ensure();
of_backbone_ensure();
mflow_factory_ensure();
email_pipe_ensure();
ae_ensure();
PluginSystem::load_plugins();

$pass = 0;
$fail = 0;
$assert = static function (bool $cond, string $msg) use (&$pass, &$fail): void {
    if ($cond) {
        $pass++;
        echo "  [PASS] {$msg}\n";
    } else {
        $fail++;
        echo "  [FAIL] {$msg}\n";
    }
};

echo "=== Litmus Multi-Project KB + 3 Canvases + ProDeck + LinkTo Email Pipe Test ===\n";

// ── 1. 多项目知识库打通 ──
project_profile_create(['id' => 'alpha-ai', 'name' => 'Alpha AI 独立项目', 'domain' => 'https://alpha.example']);
$pNote = litmus_push_note([
    'note_id'    => 'alpha_positioning',
    'project_id' => 'alpha-ai',
    'title'      => 'Alpha AI 产品定位与核心卖点',
    'content'    => '面向独立开发者的自动化增长工具箱。',
    'intent'     => 'note',
]);
$assert(!empty($pNote['ok']) && !empty($pNote['project_doc_file']), 'Litmus 推送带 project_id 的笔记自动写入项目独立知识库 docs/*.md');
$assert(is_file(project_profile_docs_dir('alpha-ai') . '/' . $pNote['project_doc_file']), '项目目录 profiles/alpha-ai/docs/ 下真实落盘 Markdown 文档');

// ── 2. 三类画布互通（WebsFlow 页面画布 + MFlow 看板画布）──
of_offer_save(['slug' => 'alpha-pro', 'title' => 'Alpha Pro 年卡', 'category' => 'membership', 'price' => 499.0]);
$wfPush = litmus_push_note([
    'note_id'    => 'alpha_lp_outline',
    'project_id' => 'alpha-ai',
    'title'      => 'Alpha AI 旗舰落地页',
    'content'    => '三分钟启动一人公司增长全闭环。',
    'intent'     => 'websflow_canvas',
    'page_slug'  => 'alpha-flagship',
    'offer_slug' => 'alpha-pro',
]);
$assert(!empty($wfPush['ok']) && ($wfPush['websflow_slug'] ?? '') === 'alpha-flagship', 'Litmus intent=websflow_canvas 自动生成魔块 WebsFlow 落地页草稿');
$wfHtml = wf_render_page_html(wf_get_page('alpha-flagship') ?? [], [], true);
$assert(str_contains($wfHtml, 'data-offer="alpha-pro"') && str_contains($wfHtml, 'Alpha AI 旗舰落地页'), 'Litmus 发射的 WebsFlow 页面画布自动绑定 Offer 收银台');

$mfPush = litmus_push_note([
    'note_id'    => 'alpha_content_plan',
    'project_id' => 'alpha-ai',
    'title'      => 'Alpha 内容矩阵计划',
    'content'    => '围绕核心痛点拆解两篇深度长文。',
    'intent'     => 'mflow_canvas',
    'topics'     => [
        ['title' => '为什么一人公司需要统一增长画布', 'excerpt' => '痛点拆解'],
        ['title' => 'Alpha AI 30 天实战增长复盘', 'excerpt' => '案例实证'],
    ],
]);
$assert(!empty($mfPush['ok']) && !empty($mfPush['mflow_task_id']), 'Litmus intent=mflow_canvas 批量将思考大纲发射进 MFlow 看板画布');
$alphaTasks = mflow_task_list(['project_id' => 'alpha-ai']);
$assert(count($alphaTasks) === 2, 'MFlow 看板在项目 alpha-ai 下精确落盘 2 张内容卡片');

// ── 3. Litmus ↔ ProDeck 动态项目打通 ──
$pdPush = litmus_push_note([
    'note_id'      => 'q1_deck_brief',
    'project_id'   => 'alpha-ai',
    'prodeck_slug' => 'q1-launch-deck',
    'title'        => 'Q1 发布复盘与交付手册',
    'content'      => '包含核心里程碑、风险清单与客户演示脚本。',
    'intent'       => 'prodeck_doc',
]);
$assert(!empty($pdPush['ok']) && ($pdPush['prodeck_slug'] ?? '') === 'q1-launch-deck', 'Litmus intent=prodeck_doc 自动创建并同步版本化 ProDeck 动态项目');
$pdState = rh_get_state('q1-launch-deck');
$assert(is_array($pdState) && str_contains((string)json_encode($pdState, JSON_UNESCAPED_UNICODE), 'Q1 发布复盘与交付手册'), 'ProDeck state.json 中真实包含 Litmus 同步的文档区块');

// 验证 Litmus 拉取包完整回流：projects[] + project_doc + prodeck_project + canvas_snapshot
$bundle = litmus_pull_bundle('', true, '');
$kinds = array_unique(array_column((array)$bundle['items'], 'kind'));
$assert(!empty($bundle['projects']) && in_array('project_doc', $kinds, true) && in_array('prodeck_project', $kinds, true) && in_array('canvas_snapshot', $kinds, true), 'Litmus 拉取包完整汇聚多项目文档、ProDeck 项目与三类画布快照');

// ── 4. Litmus ↔ LinkTo 邮件管道流转（内容 + 审批回复驱动真执行 + 入站分流）──
$relayPush = litmus_push_note([
    'note_id'         => 'email_draft_01',
    'project_id'      => 'alpha-ai',
    'title'           => '邮件管道测试长文：增长 OS 实战',
    'content'         => '<p>这是一篇从 Litmus 经由邮件管道流转给 LinkTo 审阅发布的文章。</p>',
    'create_draft'    => true,
    'relay_via_email' => true,
    'to_email'        => 'boss@linkto.local',
]);
$tok = (string)($relayPush['email_pipe_token'] ?? '');
$artId = (string)($relayPush['article_id'] ?? '');
$assert(!empty($relayPush['ok']) && $tok !== '' && $artId !== '', 'Litmus 推送草稿并开启邮件管道，生成追踪码 [OF-PIPE:' . $tok . ']');

// 模拟老板直接在邮件/LinkTo 里回复「批准发布」→ 驱动文章真发布 + 进入 ActionExecutor 验证倒计时
$reply = email_pipe_ingest([
    'from'    => 'boss@linkto.local',
    'subject' => "Re: [OF-PIPE:{$tok}] [Litmus→LinkTo] 邮件管道测试长文",
    'body'    => "批准\n排版很好，立刻发布。",
]);
$assert(!empty($reply['ok']) && ($reply['routed']['route'] ?? '') === 'decision_desk' && ($reply['routed']['verb'] ?? '') === 'approve', '邮件回复「批准」命中 [OF-PIPE] 线程并走 DecisionDesk 单主干批准');

$arts = json_read($tmp . '/articles/index.json');
$artPublished = false;
foreach ($arts as $a) {
    if (($a['id'] ?? '') === $artId && ($a['status'] ?? '') === 'published') $artPublished = true;
}
$assert($artPublished, '邮件管道回复批准后，文章真实切为 published（绝非假闭环）');
$assert(count(ae_list('', 10)) >= 1, '邮件管道批准同时触发 ActionExecutor 写入验证倒计时');

// 模拟新入站邮件直接分流至 ProDeck 与 MFlow
$inPd = email_pipe_ingest([
    'from'    => 'pm@linkto.local',
    'subject' => '[PRODECK:q1-launch-deck] 补充客户演示 FAQ',
    'body'    => '新增 3 条高频客户问答。',
]);
$assert(!empty($inPd['ok']) && ($inPd['routed']['route'] ?? '') === 'prodeck_doc', '入站邮件 [PRODECK:slug] 自动追加版本区块到 ProDeck 项目');

$inMf = email_pipe_ingest([
    'from'    => 'editor@linkto.local',
    'subject' => '[MFLOW] [PROJ:alpha-ai] 邮件直投选题：AI 邮件流转最佳实践',
    'body'    => '拆解如何用邮件管道串联本地知识与云端发布。',
]);
$assert(!empty($inMf['ok']) && ($inMf['routed']['route'] ?? '') === 'mflow_topic', '入站邮件 [MFLOW] [PROJ:alpha-ai] 自动入池对应项目 MFlow 看板');

// 清理临时目录
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmp, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
foreach ($it as $f) { $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname()); }
@rmdir($tmp);

echo "\nPassed: {$pass}, Failed: {$fail}\n";
exit($fail > 0 ? 1 : 0);
