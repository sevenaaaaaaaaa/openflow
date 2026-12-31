<?php
declare(strict_types=1);
/**
 * 二期 · 内容矩阵引用约定契约测试：任务卡按 (type,id) 引用任意内容对象
 *
 *   php tests/mflow_content_object_ref_test.php
 *
 * 验：类型登记表、对象解析（各形态 + 未知类型/未知 id）、任务落库与 hydrate、
 *     article 旧字段兼容、未知类型拒绝、CPT 复合键、幂等更新。
 */

$tmp = sys_get_temp_dir() . '/of-mflow-objref-' . getmypid() . '-' . bin2hex(random_bytes(3));
@mkdir($tmp . '/articles', 0777, true);
@mkdir($tmp . '/cpt/entries', 0777, true);

file_put_contents($tmp . '/articles/index.json', json_encode([[
    'id' => 'art_1', 'title' => '一篇测试文章', 'slug' => 'test-article',
    'content' => '# hi', 'status' => 'published', 'category' => 'growth', 'lang' => 'zh',
    'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s'),
]], JSON_UNESCAPED_UNICODE));

// id 作键的两种
file_put_contents($tmp . '/slide-decks.json', json_encode([
    'deck_1' => ['id' => 'deck_1', 'topic' => '增长复盘', 'title' => '增长复盘 2026', 'slides' => [['t' => 'a']]],
], JSON_UNESCAPED_UNICODE));
file_put_contents($tmp . '/scripts.json', json_encode([
    'script_1' => ['id' => 'script_1', 'topic' => '口播选题', 'duration' => '60s', 'data' => []],
], JSON_UNESCAPED_UNICODE));

// 数组列表的几种
file_put_contents($tmp . '/downloads.json', json_encode([
    ['id' => 'dl_1', 'title' => '增长手册 PDF', 'status' => 'draft'],
], JSON_UNESCAPED_UNICODE));
file_put_contents($tmp . '/podcasts.json', json_encode([
    ['id' => 'pod_1', 'title' => '第 1 期播客', 'type' => 'video', 'status' => 'published'],
], JSON_UNESCAPED_UNICODE));
file_put_contents($tmp . '/topics.json', json_encode([
    ['id' => 'topic_1', 'title' => 'AI 增长专题', 'status' => 'published'],
], JSON_UNESCAPED_UNICODE));
file_put_contents($tmp . '/dam.json', json_encode([
    ['id' => 'da_1', 'title' => '品牌片头视频', 'assetType' => 'video'],
], JSON_UNESCAPED_UNICODE));
file_put_contents($tmp . '/cpt/entries/case.json', json_encode([
    ['id' => 'cpt_1', 'title' => '客户案例 A', 'status' => 'published', 'updated_at' => date('Y-m-d H:i:s')],
], JSON_UNESCAPED_UNICODE));

putenv('OF_DATA_DIR=' . $tmp);
putenv('OF_UPLOAD_DIR=' . $tmp . '/uploads');
$_SERVER['HTTP_HOST'] = 'localhost';
$_SERVER['REQUEST_URI'] = '/t';

$pass = 0; $fail = 0;
function check(string $name, bool $ok, string $detail = ''): void {
    global $pass, $fail;
    if ($ok) { $pass++; echo "  ✓ {$name}\n"; }
    else { $fail++; echo "  ✗ {$name}" . ($detail !== '' ? " — {$detail}" : '') . "\n"; }
}

require_once __DIR__ . '/../admin/config.php';
require_once __DIR__ . '/../lib/MFlowFactory.php';
require_once __DIR__ . '/../lib/CptSystem.php';
require_once __DIR__ . '/../lib/PublishAdapters.php';
require_once __DIR__ . '/../lib/SocialPublisher.php';

echo "二期 · 内容矩阵 (type,id) 引用约定契约测试\n";

// ── 1. 类型登记表 ──
echo "\n── 1. 类型登记表 ──\n";
$types = mflow_object_types();
check('登记 11 种内容对象', count($types) === 11, (string)count($types));
check('只有真有状态字段的类型登记 status_vocab',
    array_keys(array_filter($types, static fn(array $t): bool => isset($t['status_vocab']))) === ['article', 'download', 'podcast', 'topic']);

// ── 2. 对象解析 ──
echo "\n── 2. 对象解析 ──\n";
$deck = mflow_object_resolve('deck', 'deck_1');
check('幻灯片解析出标题与放映地址', is_array($deck) && $deck['title'] === '增长复盘 2026' && $deck['url'] === '/deck/deck_1');
$script = mflow_object_resolve('script', 'script_1');
check('口播脚本用 topic 作标题', is_array($script) && $script['title'] === '口播选题');
$dl = mflow_object_resolve('download', 'dl_1');
check('下载资料带状态', is_array($dl) && $dl['status'] === 'draft');
$pod = mflow_object_resolve('podcast', 'pod_1');
check('播客（视频型）可解析', is_array($pod) && $pod['title'] === '第 1 期播客' && $pod['status'] === 'published');
$topic = mflow_object_resolve('topic', 'topic_1');
check('专题可解析', is_array($topic) && $topic['title'] === 'AI 增长专题');
$asset = mflow_object_resolve('asset', 'da_1');
check('素材（视频资产）可解析', is_array($asset) && $asset['title'] === '品牌片头视频');
$art = mflow_object_resolve('article', 'art_1');
check('文章解析出前台地址与编辑地址', is_array($art) && $art['url'] === '/article/test-article' && $art['edit_url'] === '/article-edit?id=art_1');
$cpt = mflow_object_resolve('cpt', 'case:cpt_1');
check('CPT 复合键 type:id 可解析', is_array($cpt) && $cpt['title'] === '客户案例 A');

check('未知类型返回 null', mflow_object_resolve('video', 'x') === null);
check('未知 id 返回 null', mflow_object_resolve('deck', 'nope') === null);
check('空 id 返回 null', mflow_object_resolve('deck', '') === null);
check('CPT 复合键格式不对返回 null', mflow_object_resolve('cpt', 'no_colon') === null);

// ── 3. 任务落库与 hydrate ──
echo "\n── 3. 任务落库与 hydrate ──\n";
$t1 = mflow_task_upsert(['title' => '默认文章任务', 'article_id' => 'art_1', 'source' => 'test']);
check('默认 content_type=article 且 object_id 回落到 article_id',
    !empty($t1['ok']) && ($t1['task']['content_type'] ?? '') === 'article' && ($t1['task']['object_id'] ?? '') === 'art_1');
$obj1 = mflow_task_object($t1['task']);
check('任务对象可解析回文章', is_array($obj1) && $obj1['type'] === 'article' && $obj1['title'] === '一篇测试文章');

$t2 = mflow_task_upsert(['title' => '视频类任务', 'content_type' => 'podcast', 'object_id' => 'pod_1', 'source' => 'test']);
check('视频（播客视频）任务落库', !empty($t2['ok']) && ($t2['task']['content_type'] ?? '') === 'podcast' && ($t2['task']['object_id'] ?? '') === 'pod_1');
$obj2 = mflow_task_object($t2['task']);
check('任务对象解析到播客视频', is_array($obj2) && $obj2['type'] === 'podcast');

$t3 = mflow_task_upsert(['title' => '幻灯片任务', 'content_type' => 'deck', 'object_id' => 'deck_1', 'source' => 'test']);
check('幻灯片任务落库', !empty($t3['ok']) && ($t3['task']['content_type'] ?? '') === 'deck');

$bad = mflow_task_upsert(['title' => '未知类型', 'content_type' => 'video', 'object_id' => 'x', 'source' => 'test']);
check('未知 content_type 被拒绝', empty($bad['ok']) && str_contains((string)($bad['error'] ?? ''), 'unknown_content_type'));

$t4 = mflow_task_upsert(['title' => '对象已不存在', 'content_type' => 'deck', 'object_id' => 'deck_gone', 'source' => 'test']);
check('对象不存在时任务仍可落库但解析为 null', !empty($t4['ok']) && mflow_task_object($t4['task']) === null);

// ── 4. 幂等：同 id 更新不新增 ──
echo "\n── 4. 幂等 ──\n";
$again = mflow_task_upsert(['id' => (string)$t2['task']['id'], 'title' => '视频类任务（改标题）', 'content_type' => 'podcast', 'object_id' => 'pod_1']);
$all = mflow_task_list(['project_id' => '*'], 100);
check('同 id 更新不新增任务', !empty($again['ok']) && ($again['task']['title'] ?? '') === '视频类任务（改标题）' && count($all) === 4, 'count=' . count($all));

// ── 5. 完成态按类型回写 ──
echo "\n── 5. 完成态按类型回写 ──\n";
$tDl = mflow_task_upsert(['title' => '下载资料任务', 'content_type' => 'download', 'object_id' => 'dl_1', 'stage' => 'queued', 'source' => 'test']);
$mv = mflow_task_move((string)$tDl['task']['id'], ['stage' => 'published'], 'admin');
check('下载资料回写为 published',
    !empty($mv['ok']) && ($mv['object_synced']['written'] ?? false) === true
    && (string)(mflow_object_resolve('download', 'dl_1')['status'] ?? '') === 'published');

$mv2 = mflow_task_move((string)$tDl['task']['id'], ['stage' => 'writing'], 'admin');
check('已发布对象不会被降级回草稿',
    ($mv2['object_synced']['reason'] ?? '') === 'keep_published'
    && (string)(mflow_object_resolve('download', 'dl_1')['status'] ?? '') === 'published');

$tPod = mflow_task_upsert(['title' => '播客任务', 'content_type' => 'podcast', 'object_id' => 'pod_1', 'source' => 'test']);
$mv3 = mflow_task_move((string)$tPod['task']['id'], ['stage' => 'published'], 'admin');
check('状态已一致时不重复写', ($mv3['object_synced']['reason'] ?? '') === 'unchanged');

$tDeck2 = mflow_task_upsert(['title' => '幻灯片回写任务', 'content_type' => 'deck', 'object_id' => 'deck_1', 'source' => 'test']);
$mv4 = mflow_task_move((string)$tDeck2['task']['id'], ['stage' => 'published'], 'admin');
check('无 status 字段的类型不回写', ($mv4['object_synced']['reason'] ?? '') === 'no_status_field');

$tGone = mflow_task_upsert(['title' => '对象已删', 'content_type' => 'topic', 'object_id' => 'topic_gone', 'source' => 'test']);
$mv5 = mflow_task_move((string)$tGone['task']['id'], ['stage' => 'published'], 'admin');
check('对象不存在时回写安全跳过', ($mv5['object_synced']['reason'] ?? '') === 'object_not_found');

$mv6 = mflow_task_move((string)$tDl['task']['id'], ['stage' => 'published'], 'mcp:agent');
check('外部 Agent 仍被发布闸门拦住', empty($mv6['ok']) && ($mv6['error'] ?? '') === 'publish_gate_human_only');

// ── 6. 分发链路按类型 ──
echo "\n── 6. 分发链路按类型 ──\n";
$item = mflow_publish_item('deck', 'deck_1');
check('幻灯片规整成分发条目', is_array($item) && $item['title'] === '增长复盘 2026' && $item['url'] === '/deck/deck_1' && $item['content_type'] === 'deck');
$podItem = mflow_publish_item('podcast', 'pod_1');
check('视频型播客带「视频」标签', is_array($podItem) && in_array('视频', (array)$podItem['tags'], true));
$artItem = mflow_publish_item('article', 'art_1');
check('文章条目保留 slug 与规范地址', is_array($artItem) && $artItem['url'] === '/article/test-article' && ($artItem['slug'] ?? '') === 'test-article');
check('对象不存在时不产出条目', mflow_publish_item('deck', 'nope') === null);

check('pub_article_url 尊重对象地址', str_ends_with(pub_article_url(['url' => '/deck/deck_1']), '/deck/deck_1'));
check('pub_article_url 绝对地址原样返回', pub_article_url(['url' => 'https://x.test/a']) === 'https://x.test/a');
check('pub_article_url 无地址时回落文章', str_contains(pub_article_url(['slug' => 's1']), '/article/s1'));

$var = SocialPublisher::variantFor($item, 'xiaohongshu');
check('平台文案用对象地址而非 /article/', str_contains((string)$var['url'], '/deck/deck_1') && !str_contains((string)$var['url'], '/article/'));

$varObj = SocialPublisher::variantForObject('deck', 'deck_1', 'douyin');
check('按对象取抖音文案', is_array($varObj) && str_contains((string)($varObj['url'] ?? ''), '/deck/deck_1'));

$pubObj = SocialPublisher::publishObject('deck', 'deck_1', 'douyin');
check('按对象发布走手动平台并带文案', is_array($pubObj) && !empty($pubObj['manual']) && ($pubObj['content_type'] ?? '') === 'deck');
check('对象不存在时发布安全失败', (SocialPublisher::publishObject('deck', 'nope', 'douyin')['ok'] ?? true) === false);

// ── 7. 分发矩阵接入内容矩阵 ──
echo "\n── 7. 分发矩阵接入内容矩阵 ──\n";
check('视频号 / 抖音 / B站 已在分发渠道表内',
    isset(MFLOW_DIST_CHANNELS['video'], MFLOW_DIST_CHANNELS['douyin'], MFLOW_DIST_CHANNELS['bilibili']));
check('渠道 → 平台映射覆盖视频三平台',
    mflow_dist_platform('video') === 'video' && mflow_dist_platform('douyin') === 'douyin' && mflow_dist_platform('bilibili') === 'bilibili');
check('x → twitter、newsletter → email 只做映射不改名',
    mflow_dist_platform('x') === 'twitter' && mflow_dist_platform('newsletter') === 'email');
check('官网专栏无直发平台，返回空串', mflow_dist_platform('blog') === '');

// 任务 → 分发记录：对象引用从任务继承
$dInherit = mflow_distribution_upsert([
    'task_id' => (string)$t2['task']['id'], 'channel' => 'douyin',
    'audience_segment' => 'all', 'headline' => '视频版标题', 'status' => 'ready',
], 'user:editor1');
$dRow = $dInherit['distribution'] ?? [];
check('分发记录从所属任务继承 (type,id)',
    !empty($dInherit['ok']) && ($dRow['content_type'] ?? '') === 'podcast' && ($dRow['object_id'] ?? '') === 'pod_1');

$dObj = mflow_distribution_object($dRow);
check('分发记录能解析回内容对象', is_array($dObj) && $dObj['title'] === '第 1 期播客');

$dVar = mflow_distribution_variant($dRow);
check('分发记录取到抖音平台文案', is_array($dVar) && ($dVar['platform'] ?? '') === 'douyin' && ($dVar['content_type'] ?? '') === 'podcast');
check('人工定制的标题优先于自动改写', is_array($dVar) && ($dVar['title'] ?? '') === '视频版标题');
check('平台文案带归因 UTM 与渠道键', is_array($dVar) && ($dVar['utm_campaign'] ?? '') !== '' && ($dVar['channel'] ?? '') === 'douyin');

// 显式指定对象：分发记录可独立于任务
$dExplicit = mflow_distribution_upsert([
    'channel' => 'video', 'content_type' => 'deck', 'object_id' => 'deck_1',
    'audience_segment' => 'all', 'status' => 'planned',
], 'user:editor1');
$dExpRow = $dExplicit['distribution'] ?? [];
check('显式 (type,id) 的分发记录落库',
    !empty($dExplicit['ok']) && ($dExpRow['content_type'] ?? '') === 'deck' && ($dExpRow['object_id'] ?? '') === 'deck_1');
$dExpVar = mflow_distribution_variant($dExpRow);
check('视频号文案用幻灯片地址而非 /article/',
    is_array($dExpVar) && str_contains((string)($dExpVar['url'] ?? ''), '/deck/deck_1'));
check('视频平台文案给出标题长度提示', is_array($dExpVar) && ($dExpVar['video_hint'] ?? '') !== '');

// 对象不存在 / 渠道无直发平台：不编文案
$dGone = mflow_distribution_upsert([
    'channel' => 'douyin', 'content_type' => 'deck', 'object_id' => 'deck_gone', 'status' => 'planned',
], 'user:editor1');
check('对象不存在时不产出文案', mflow_distribution_variant($dGone['distribution'] ?? []) === null);
$dBlog = mflow_distribution_upsert([
    'channel' => 'blog', 'content_type' => 'deck', 'object_id' => 'deck_1', 'status' => 'planned',
], 'user:editor1');
check('官网专栏无直发平台时不产出文案', mflow_distribution_variant($dBlog['distribution'] ?? []) === null);

// 未知类型被拒；发布闸门仍然拦住外部 Agent
$dBadType = mflow_distribution_upsert(['channel' => 'douyin', 'content_type' => 'video', 'object_id' => 'x'], 'user:editor1');
check('分发记录拒绝未知 content_type',
    empty($dBadType['ok']) && str_contains((string)($dBadType['error'] ?? ''), 'unknown_content_type'));
$dGate = mflow_distribution_upsert([
    'channel' => 'douyin', 'content_type' => 'deck', 'object_id' => 'deck_1', 'status' => 'published',
], 'mcp:agent');
check('外部 Agent 仍不能直接标 published', empty($dGate['ok']) && ($dGate['error'] ?? '') === 'publish_gate_human_only');

// 按 (type,id) 过滤分发清单
$deckDists = mflow_distribution_list(['content_type' => 'deck', 'project_id' => '*'], 100);
check('分发清单可按 content_type 过滤',
    count($deckDists) >= 2 && count(array_filter($deckDists, static fn(array $r): bool => ($r['content_type'] ?? '') !== 'deck')) === 0);

echo "\n结果：" . $pass . " 通过，" . $fail . " 失败\n";
exit($fail > 0 ? 1 : 0);
