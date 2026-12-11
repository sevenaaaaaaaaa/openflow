<?php
declare(strict_types=1);
/**
 * 项目档案完全隔离（nownexts / Lovart Global / Moodio）+ Sanity 草稿发布桥契约测试
 *   php tests/project_profiles_sanity_test.php
 */

$tmp = sys_get_temp_dir() . '/of-proj-sanity-' . getmypid();
@mkdir($tmp . '/db', 0777, true);
@mkdir($tmp . '/articles', 0777, true);
file_put_contents($tmp . '/articles/index.json', json_encode([
    ['id' => 'art_nn_1', 'title' => 'nownexts 本地文章', 'status' => 'draft', 'created_at' => date('Y-m-d H:i:s')],
], JSON_UNESCAPED_UNICODE));
file_put_contents($tmp . '/plugins.json', json_encode(['enabled' => ['mflow-geo' => true]], JSON_UNESCAPED_UNICODE));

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
require_once __DIR__ . '/../lib/ProjectProfiles.php';
require_once __DIR__ . '/../lib/SanityBridge.php';
require_once __DIR__ . '/../lib/MFlowFactory.php';
require_once __DIR__ . '/../lib/PluginSystem.php';

echo "多项目档案完全隔离 + Lovart Global Sanity 草稿发布契约测试\n";

// ── 1. 默认三大项目初始化与完全配置隔离 ──
echo "\n── 1. 三大默认项目与隔离配置 ──\n";
$list = project_profile_list();
$ids = array_column($list, 'id');
check('默认初始化 nownexts / lovart / moodio 三大独立项目档案',
    in_array('nownexts', $ids, true) && in_array('lovart', $ids, true) && in_array('moodio', $ids, true));

project_profile_save('lovart', [
    'cms' => ['driver' => 'sanity', 'project_id' => 'lv123456', 'dataset' => 'production', 'token' => 'sk_lovart_secret_token'],
]);
// 再次保存但 token 留空 → 必须保留原密钥
project_profile_save('lovart', ['tagline' => 'Lovart Overseas Updated', 'cms' => ['token' => '']]);
$lv = project_profile_get('lovart');
$md = project_profile_get('moodio');
$nn = project_profile_get('nownexts');
check('Lovart Sanity 凭据保存成功且留空不覆盖原密钥', ($lv['cms']['project_id'] ?? '') === 'lv123456' && ($lv['cms']['token'] ?? '') === 'sk_lovart_secret_token');
check('项目配置严格物理隔离（Lovart 密钥绝不串入 Moodio 或 nownexts）',
    ($md['cms']['token'] ?? '') === '' && ($md['cms']['project_id'] ?? '') === '' && ($nn['cms']['driver'] ?? '') === 'openflow_local');

// 项目独立文档库隔离
project_doc_save('lovart', 'brand-voice', "# Lovart Global Brand Voice\n\nGlobal design agent.");
check('Lovart 文档库保存成功且与 Moodio 完全隔离',
    project_doc_get('lovart', 'brand-voice') !== null && project_doc_get('moodio', 'brand-voice') === null);

// ── 2. 切换档案 = 切换内容队列与看板隔离 ──
echo "\n── 2. 切换档案驱动 MFlow 内容队列与分发矩阵隔离 ──\n";
project_profile_switch('lovart');
check('project_profile_switch 切换全局活动项目为 lovart', project_profile_active_id() === 'lovart');

$tLv = mflow_task_upsert(['title' => 'Lovart EN Hero Guide', 'category' => 'ai', 'languages' => ['en', 'ja']]);
mflow_distribution_upsert(['task_id' => $tLv['task']['id'], 'channel' => 'x', 'audience_segment' => 'global_creators', 'headline' => 'Lovart Thread'], 'mcp:agent');
$colsLv = mflow_board_columns();
check('Lovart 看板仅见 Lovart 任务，不混入 nownexts 本地文章',
    count($colsLv['queued']) === 1 && count($colsLv['qa_review']) === 0);

project_profile_switch('moodio');
check('切换到 Moodio 后任务列表与分发矩阵完全隔离（0 串扰）',
    count(mflow_task_list()) === 0 && mflow_distribution_matrix()['total'] === 0);

project_profile_switch('nownexts');
$colsNn = mflow_board_columns();
check('切回 nownexts 后正常投影本地文章且不混入 Lovart 任务',
    count($colsNn['queued']) === 0 && count($colsNn['qa_review']) === 1);

// ── 3. Sanity CMS 草稿写入 + 人工原子发布 + 撤回（离线模拟 HTTP 断言）──
echo "\n── 3. Sanity CMS 草稿写入、原子发布与撤回 ──\n";
$sanityCfg = (array)$lv['cms'];
$seenMutations = [];
$mockHttp = function (string $method, string $url, array $headers, ?string $body) use (&$seenMutations): array {
    if ($method === 'GET' && str_contains($url, '/data/query/')) {
        if (str_contains(urldecode($url), '*[_id == $id][0]')) {
            if (str_contains(urldecode($url), 'drafts.post-01')) {
                return ['status' => 200, 'body' => json_encode(['result' => ['_id' => 'drafts.post-01', '_type' => 'blog', '_rev' => 'r1', 'title' => 'Lovart Draft']])];
            }
            return ['status' => 200, 'body' => json_encode(['result' => ['_id' => 'post-01', '_type' => 'blog', '_rev' => 'r2', 'title' => 'Lovart Live']])];
        }
        return ['status' => 200, 'body' => json_encode(['result' => [
            ['_id' => 'drafts.post-01', '_type' => 'blog', 'title' => 'Lovart Draft', 'slug' => 'lovart-draft', 'language' => 'en', '_updatedAt' => '2026-12-11T00:00:00Z'],
            ['_id' => 'post-02', '_type' => 'compositePage', 'title' => 'Lovart Live', 'slug' => 'lovart-live', 'language' => 'ja', '_updatedAt' => '2026-12-10T00:00:00Z'],
        ]])];
    }
    $decoded = json_decode((string)$body, true);
    $seenMutations[] = $decoded['mutations'] ?? [];
    return ['status' => 200, 'body' => json_encode(['transactionId' => 'tx_sanity_999'])];
};

$sList = sanity_list_documents($sanityCfg, [], $mockHttp);
check('sanity_list_documents 正确识别草稿 drafts.* 与正式文档',
    !empty($sList['ok']) && $sList['count'] === 2 && $sList['documents'][0]['is_draft'] === true && $sList['documents'][1]['is_draft'] === false);

$sDraft = sanity_create_or_replace_draft($sanityCfg, ['_id' => 'post-01', '_type' => 'blog', 'title' => 'Lovart Draft', 'slug' => 'lovart-draft'], $mockHttp);
check('sanity_create_or_replace_draft 强制写入 drafts. 前缀（严守人工发布闸门）',
    !empty($sDraft['ok']) && $sDraft['draft_id'] === 'drafts.post-01' && ($seenMutations[0][0]['createOrReplace']['_id'] ?? '') === 'drafts.post-01');

$sPub = sanity_publish_draft($sanityCfg, 'drafts.post-01', $mockHttp);
check('sanity_publish_draft 原子事务发布正式文档并删除草稿',
    !empty($sPub['ok'])
    && $sPub['published_id'] === 'post-01'
    && ($seenMutations[1][0]['createOrReplace']['_id'] ?? '') === 'post-01'
    && ($seenMutations[1][1]['delete']['id'] ?? '') === 'drafts.post-01');

$sUnpub = sanity_unpublish($sanityCfg, 'post-01', $mockHttp);
check('sanity_unpublish 原子事务撤回为 drafts.post-01',
    !empty($sUnpub['ok']) && $sUnpub['draft_id'] === 'drafts.post-01');

// ── 4. 4 个新 MCP 工具注册校验 ──
echo "\n── 4. MCP 工具注册校验 ──\n";
$tools = PluginSystem::mcp_tools();
foreach (['project_list_profiles', 'project_read_docs', 'mflow_sanity_list_drafts', 'mflow_sanity_save_draft'] as $tn) {
    check("MCP Hub 已注册 {$tn}", isset($tools[$tn]['cb']));
}
$mcpDocs = ($tools['project_read_docs']['cb'])(['project_id' => 'lovart', 'doc_slug' => 'brand-voice']);
check('MCP project_read_docs 可精准读取 Lovart 隔离项目文档', str_contains((string)($mcpDocs['doc']['content'] ?? ''), 'Lovart Global Brand Voice'));

// 清理
$rm = function (string $d) use (&$rm): void {
    if (!is_dir($d)) return;
    foreach (scandir($d) ?: [] as $f) {
        if ($f === '.' || $f === '..') continue;
        $p = $d . '/' . $f;
        is_dir($p) ? $rm($p) : @unlink($p);
    }
    @rmdir($d);
};
$rm($tmp);

echo "\n结果：{$pass} 通过，{$fail} 失败\n";
exit($fail > 0 ? 1 : 0);
