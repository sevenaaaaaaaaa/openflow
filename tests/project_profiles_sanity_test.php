<?php
declare(strict_types=1);
/**
 * 多项目档案完全隔离（纯产品默认 default + 动态创建多项目）+ Sanity 草稿发布桥契约测试
 *   php tests/project_profiles_sanity_test.php
 */

$tmp = sys_get_temp_dir() . '/of-proj-sanity-' . getmypid();
@mkdir($tmp . '/db', 0777, true);
@mkdir($tmp . '/articles', 0777, true);
file_put_contents($tmp . '/articles/index.json', json_encode([
    ['id' => 'art_local_1', 'title' => '主站本地文章', 'status' => 'draft', 'created_at' => date('Y-m-d H:i:s')],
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

echo "多项目档案完全隔离 + Sanity 草稿发布契约测试\n";

// ── 1. 干净默认初始化 + 动态创建独立项目 + 物理配置隔离 ──
echo "\n── 1. 默认单站点初始化与多项目隔离 ──\n";
$list0 = project_profile_list();
$ids0 = array_column($list0, 'id');
check('全新开源安装仅初始化干净的 default 档案（零硬编码私有项目）',
    $ids0 === ['default']);
check('默认初始化自动为 default 注入 6 篇标准内容规范（含 overview 共 7 篇）',
    project_doc_get('default', 'iron-rules') !== null
    && project_doc_get('default', 'creation-storylines') !== null
    && project_doc_get('default', 'quality-gates') !== null
    && count(project_doc_list('default')) >= 7);

$seedAgain = project_profile_seed_playbooks('default', false);
check('project_profile_seed_playbooks 幂等执行不覆盖已存在文档',
    !empty($seedAgain['ok']) && count((array)($seedAgain['created'] ?? [])) === 0 && count((array)($seedAgain['skipped'] ?? [])) === 6);

// 运行时新建两个基于 Sanity 的隔离项目
$cAcme = project_profile_create(['id' => 'acme-global', 'name' => 'Acme Global', 'domain' => 'https://acme.example.com', 'cms_driver' => 'sanity', 'languages' => ['en', 'ja']]);
$cBeta = project_profile_create(['id' => 'beta-studio', 'name' => 'Beta Studio', 'domain' => 'https://beta.example.com', 'cms_driver' => 'sanity', 'languages' => ['en', 'ko']]);
check('运行时可自由创建独立 Sanity 项目档案', !empty($cAcme['ok']) && !empty($cBeta['ok']));

project_profile_save('acme-global', [
    'cms' => [
        'driver'                => 'sanity',
        'project_id'            => 'p1234567',
        'dataset'               => 'production',
        'token'                 => 'sk_acme_secret_token',
        'forbidden_project_ids' => ['forbid99'],
    ],
]);
// 再次保存但 token 留空 → 必须保留原密钥
project_profile_save('acme-global', ['tagline' => 'Acme Updated', 'cms' => ['token' => '']]);
$ac = project_profile_get('acme-global');
$bt = project_profile_get('beta-studio');
$df = project_profile_get('default');
check('Sanity 凭据保存成功且留空不覆盖原密钥', ($ac['cms']['project_id'] ?? '') === 'p1234567' && ($ac['cms']['token'] ?? '') === 'sk_acme_secret_token');
check('项目配置严格物理隔离（Acme 密钥绝不串入 Beta 或 default）',
    ($bt['cms']['token'] ?? '') === '' && ($bt['cms']['project_id'] ?? '') === '' && ($df['cms']['driver'] ?? '') === 'openflow_local');

project_doc_save('acme-global', 'brand-voice', "# Acme Global Brand Voice\n\nConcise & verified.");
check('项目文档库完全隔离',
    project_doc_get('acme-global', 'brand-voice') !== null && project_doc_get('beta-studio', 'brand-voice') === null);

// ── 2. 切换档案 = 切换内容队列与看板隔离 ──
echo "\n── 2. 切换档案驱动 MFlow 内容队列与分发矩阵隔离 ──\n";
project_profile_switch('acme-global');
check('project_profile_switch 切换全局活动项目为 acme-global', project_profile_active_id() === 'acme-global');

$tAc = mflow_task_upsert(['title' => 'Acme EN Guide', 'category' => 'ai', 'languages' => ['en', 'ja']]);
mflow_distribution_upsert(['task_id' => $tAc['task']['id'], 'channel' => 'x', 'audience_segment' => 'creators', 'headline' => 'Acme Thread'], 'mcp:agent');
$colsAc = mflow_board_columns();
check('Sanity 项目看板仅见自身任务，不混入 default 本地文章',
    count($colsAc['queued']) === 1 && count($colsAc['qa_review']) === 0);

project_profile_switch('beta-studio');
check('切换到 beta-studio 后任务列表与分发矩阵完全隔离（0 串扰）',
    count(mflow_task_list()) === 0 && mflow_distribution_matrix()['total'] === 0);

project_profile_switch('default');
$colsDf = mflow_board_columns();
check('切回 default 后正常投影本地文章且不混入其它项目任务',
    count($colsDf['queued']) === 0 && count($colsDf['qa_review']) === 1);

// ── 3. Sanity CMS 草稿写入 + 人工原子发布 + 门禁 + 防串库 ──
echo "\n── 3. Sanity CMS 草稿写入、原子发布与防串库 ──\n";
$sanityCfg = (array)$ac['cms'];
$seenMutations = [];
$mockHttp = function (string $method, string $url, array $headers, ?string $body) use (&$seenMutations): array {
    if ($method === 'GET' && str_contains($url, '/data/query/')) {
        if (str_contains(urldecode($url), '*[_id == $id][0]')) {
            if (str_contains(urldecode($url), 'drafts.post-01')) {
                return ['status' => 200, 'body' => json_encode(['result' => ['_id' => 'drafts.post-01', '_type' => 'blog', '_rev' => 'r1', 'title' => 'Acme Draft']])];
            }
            return ['status' => 200, 'body' => json_encode(['result' => ['_id' => 'post-01', '_type' => 'blog', '_rev' => 'r2', 'title' => 'Acme Live']])];
        }
        return ['status' => 200, 'body' => json_encode(['result' => [
            ['_id' => 'drafts.post-01', '_type' => 'blog', 'title' => 'Acme Draft', 'slug' => 'acme-draft', 'language' => 'en', '_updatedAt' => '2026-12-11T00:00:00Z'],
            ['_id' => 'post-02', '_type' => 'compositePage', 'title' => 'Acme Live', 'slug' => 'acme-live', 'language' => 'ja', '_updatedAt' => '2026-12-10T00:00:00Z'],
        ]])];
    }
    $decoded = json_decode((string)$body, true);
    $seenMutations[] = $decoded['mutations'] ?? [];
    return ['status' => 200, 'body' => json_encode(['transactionId' => 'tx_sanity_999'])];
};

$sList = sanity_list_documents($sanityCfg, [], $mockHttp);
check('sanity_list_documents 正确识别草稿 drafts.* 与正式文档',
    !empty($sList['ok']) && $sList['count'] === 2 && $sList['documents'][0]['is_draft'] === true && $sList['documents'][1]['is_draft'] === false);

$sDraft = sanity_create_or_replace_draft($sanityCfg, ['_id' => 'post-01', '_type' => 'blog', 'title' => 'Acme Draft', 'slug' => 'acme-draft'], $mockHttp);
check('sanity_create_or_replace_draft 强制写入 drafts. 前缀（严守人工发布闸门）',
    !empty($sDraft['ok']) && $sDraft['draft_id'] === 'drafts.post-01' && ($seenMutations[0][0]['createOrReplace']['_id'] ?? '') === 'drafts.post-01');

$sPub = sanity_publish_draft($sanityCfg, 'drafts.post-01', $mockHttp);
check('sanity_publish_draft 原子事务发布正式文档、删除草稿并双写 releaseDate + publishedAt',
    !empty($sPub['ok'])
    && $sPub['published_id'] === 'post-01'
    && ($seenMutations[1][0]['createOrReplace']['_id'] ?? '') === 'post-01'
    && !empty($seenMutations[1][0]['createOrReplace']['releaseDate'])
    && !empty($seenMutations[1][0]['createOrReplace']['publishedAt'])
    && ($seenMutations[1][1]['delete']['id'] ?? '') === 'drafts.post-01');

$sPubGated = sanity_publish_draft($sanityCfg, 'drafts.post-01', $mockHttp, ['enforce_gate' => true]);
check('sanity_publish_draft(enforce_gate=true) 拦截缺失正文与 SEO 的空壳草稿',
    empty($sPubGated['ok']) && ($sPubGated['status'] ?? 0) === 422 && !empty($sPubGated['gate']['blocks']));

$tgFail = sanity_publish_target_guard(['project_id' => 'forbid99'], 'p1234567');
$tgPass = sanity_publish_target_guard(['project_id' => 'p1234567'], 'p1234567');
check('sanity_publish_target_guard 精准拦截跨项目串库写入',
    empty($tgFail['ok']) && !empty($tgPass['ok']));

$guardBlocked = sanity_http([
    'project_id'            => 'forbid99',
    'dataset'               => 'production',
    'token'                 => 'tok',
    'forbidden_project_ids' => ['forbid99'],
], 'GET', '/data/query/production?query=1', null, $mockHttp);
check('Target Guard 严格拦截命中 forbidden_project_ids 的跨库调用（403）',
    empty($guardBlocked['ok']) && ($guardBlocked['status'] ?? 0) === 403 && str_contains((string)($guardBlocked['error'] ?? ''), 'target_guard_forbidden_project'));

$longBody = str_repeat('When we tested 12 ecommerce ad scripts on our studio workflow, shot 4 kept product consistency and exported 9:16 MP4 clips in 15 minutes. ', 50);
$goodBlog = [
    '_type'       => 'blog',
    'language'    => 'en',
    'slug'        => 'script-to-9x16-video-workflow',
    'title'       => 'Cut 9:16 Ad Video Turnaround From 2 Days to 15 Minutes',
    'h1'          => 'How Ecommerce Teams Turn One Script Into Three 9:16 Ad Cuts',
    'seo'         => [
        'title'       => 'Cut 9:16 Ad Video Turnaround From 2 Days to 15 Minutes',
        'description' => 'Learn how to lock product consistency across shots and export 9:16, 16:9, and 1:1 MP4 ad variants in 15 minutes.',
    ],
    'releaseDate' => '2026-12-14T08:00:00Z',
    'publishedAt' => '2026-12-14T08:00:00Z',
    'body'        => [
        ['_type' => 'block', '_key' => 'b1', 'style' => 'h2', 'children' => [['_type' => 'span', '_key' => 's1', 'text' => 'Why Single-Clip Prompting Fails']]],
        ['_type' => 'block', '_key' => 'b2', 'style' => 'normal', 'children' => [['_type' => 'span', '_key' => 's2', 'text' => $longBody]]],
    ],
];
$gOk = sanity_gate_document($goodBlog);
check('sanity_gate_document 对合规 Blog 放行 (ok=true, blocks=0)', !empty($gOk['ok']) && empty($gOk['blocks']));

$badBlog = $goodBlog;
$badBlog['h1'] = $badBlog['title'];
$badBlog['body'] = 'Unlock seamless game-changer workflows [TODO]';
$gBad = sanity_gate_document($badBlog);
$gBadStr = implode('|', (array)$gBad['blocks']);
check('sanity_gate_document 拦截裸 Markdown + A6 同题 + Anti-Slop + 占位符',
    empty($gBad['ok'])
    && str_contains($gBadStr, 'PT_BODY')
    && str_contains($gBadStr, 'A6_TITLE_H1')
    && str_contains($gBadStr, 'ANTI_SLOP_EN')
    && str_contains($gBadStr, 'PLACEHOLDER'));

$sUnpub = sanity_unpublish($sanityCfg, 'post-01', $mockHttp);
check('sanity_unpublish 原子事务撤回为 drafts.post-01',
    !empty($sUnpub['ok']) && $sUnpub['draft_id'] === 'drafts.post-01');

// ── 4. 6 个 MCP 工具注册校验 ──
echo "\n── 4. MCP 工具注册校验 ──\n";
$tools = PluginSystem::mcp_tools();
foreach (['project_list_profiles', 'project_read_docs', 'project_seed_playbooks', 'mflow_sanity_list_drafts', 'mflow_sanity_save_draft', 'mflow_sanity_gate_check'] as $tn) {
    check("MCP Hub 已注册 {$tn}", isset($tools[$tn]['cb']));
}
$mcpDocs = ($tools['project_read_docs']['cb'])(['project_id' => 'acme-global', 'doc_slug' => 'brand-voice']);
check('MCP project_read_docs 可精准读取隔离项目文档', str_contains((string)($mcpDocs['doc']['content'] ?? ''), 'Acme Global Brand Voice'));
$mcpGate = ($tools['mflow_sanity_gate_check']['cb'])(['project_id' => 'acme-global', 'doc' => $goodBlog]);
check('MCP mflow_sanity_gate_check 可对内联文档执行门禁校验并返回 ok=true', !empty($mcpGate['ok']));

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
