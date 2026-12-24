<?php
declare(strict_types=1);
/**
 * 松萝 Liana 连接器（Platform v3 · runtime: client）
 *
 * 唯一聚焦场景：支持松萝把 OpenFlow 作为离线同步知识库（单向只读：OpenFlow → 本地 Liana，绝不收集击键）。
 */
if (!class_exists('PluginSystem')) return;

require_once __DIR__ . '/../../lib/FamilyBridge.php';
require_once __DIR__ . '/../../lib/MatrixTicket.php';
require_once __DIR__ . '/../../lib/CapabilityProvider.php';

$PID = 'connector-liana';

function liana_build_kb_bundle(array $cfg, string $since = ''): array {
    $includeKb    = !isset($cfg['include_kb']) || !empty($cfg['include_kb']);
    $includeArts  = !isset($cfg['include_articles']) || !empty($cfg['include_articles']);
    $includeTerms = !isset($cfg['include_terms']) || !empty($cfg['include_terms']);

    $sinceTs = $since !== '' ? (strtotime($since) ?: 0) : 0;
    $terms = [];
    $seenWords = [];
    $snippets = [];

    if ($includeTerms) {
        require_once __DIR__ . '/../../lib/FamilyRegistry.php';
        foreach (family_registry() as $fp) {
            $w = (string)$fp['latin'];
            $seenWords[strtolower($w)] = true;
            $terms[] = ['word' => $w, 'alias' => (string)$fp['zh'], 'hint' => (string)$fp['tagline']];
        }
        // P4：支持自定义品牌词库与产品术语包（格式：每行「术语|别名|提示」）
        foreach ((array)($cfg['custom_terms'] ?? []) as $ct) {
            if (!is_array($ct) || trim((string)($ct['word'] ?? '')) === '') continue;
            $w = trim((string)$ct['word']);
            $k = strtolower($w);
            if (isset($seenWords[$k])) continue;
            $seenWords[$k] = true;
            $terms[] = [
                'word'  => $w,
                'alias' => trim((string)($ct['alias'] ?? '')),
                'hint'  => trim((string)($ct['hint'] ?? '')),
            ];
        }
    }

    if ($includeKb) {
        $kbDocs = json_read(DATA_DIR . '/knowledge/index.json');
        foreach ($kbDocs as $d) {
            if (!is_array($d)) continue;
            $upd = (string)($d['updated_at'] ?? $d['created_at'] ?? '');
            if ($sinceTs > 0 && $upd !== '' && (strtotime($upd) ?: 0) < $sinceTs) continue;
            $snippets[] = [
                'id'         => (string)($d['id'] ?? ''),
                'source'     => 'knowledge',
                'title'      => (string)($d['title'] ?? ''),
                'content'    => mb_substr(strip_tags((string)($d['content'] ?? '')), 0, 800),
                'tags'       => (array)($d['tags'] ?? []),
                'updated_at' => $upd,
            ];
        }
    }

    if ($includeArts) {
        $arts = json_read(DATA_DIR . '/articles/index.json');
        foreach ($arts as $a) {
            if (!is_array($a) || ($a['status'] ?? '') !== 'published') continue;
            $upd = (string)($a['updated_at'] ?? $a['created_at'] ?? '');
            if ($sinceTs > 0 && $upd !== '' && (strtotime($upd) ?: 0) < $sinceTs) continue;
            $snippets[] = [
                'id'         => (string)($a['id'] ?? ''),
                'source'     => 'article',
                'title'      => (string)($a['title'] ?? ''),
                'content'    => mb_substr(strip_tags((string)($a['seo_desc'] ?? ($a['content'] ?? ''))), 0, 400),
                'tags'       => (array)($a['tags'] ?? []),
                'updated_at' => $upd,
            ];
        }
    }

    $payload = [
        'schema'       => 'liana.kb.v1',
        'direction'    => 'openflow_to_liana_readonly',
        'privacy'      => 'no_keystroke_upload',
        'generated_at' => gmdate('Y-m-d\TH:i:s\Z'),
        'terms'        => $terms,
        'snippets'     => array_slice($snippets, 0, 500),
    ];
    $payload['etag'] = substr(hash('sha256', (string)json_encode([$terms, $snippets], JSON_UNESCAPED_UNICODE)), 0, 16);
    return $payload;
}

function liana_parse_custom_terms_text(string $text): array {
    $out = [];
    foreach (preg_split('/\r?\n/', trim($text)) ?: [] as $line) {
        $line = trim($line);
        if ($line === '') continue;
        $parts = array_map('trim', explode('|', $line, 3));
        if ($parts[0] === '') continue;
        $out[] = [
            'word'  => $parts[0],
            'alias' => $parts[1] ?? '',
            'hint'  => $parts[2] ?? '',
        ];
    }
    return $out;
}

PluginSystem::register_admin_menu([
    'id'    => $PID,
    'label' => '松萝知识库同步',
    'area'  => 'studio',
    'group' => '桌面连接器',
    'badge' => 'Studio',
    'sort'  => 22,
]);

CapabilityProvider::register('knowledge_sync', $PID, function (string $action, array $payload) use ($PID): array {
    if ($action === 'export') {
        $bundle = liana_build_kb_bundle(FamilyBridge::config($PID), (string)($payload['since'] ?? ''));
        return ['ok' => true, 'data' => $bundle];
    }
    return ['ok' => false, 'error' => '不支持的动作'];
}, 50);

PluginSystem::register_api_route($PID, 'POST', 'pair/redeem', function (array $req) use ($PID) {
    $res = FamilyBridge::redeemPairingCode($PID, trim((string)($req['body']['code'] ?? '')), trim((string)($req['body']['device'] ?? 'Liana IME')));
    if (empty($res['ok'])) return PluginApiResponse::error((string)($res['error'] ?? '配对失败'), 401);
    return PluginApiResponse::json($res);
}, ['auth' => 'none']);

// 只读增量同步端点：GET /api/plugin/connector-liana/kb-sync?since=...&etag=...
PluginSystem::register_api_route($PID, 'GET', 'kb-sync', function (array $req) use ($PID) {
    $auth = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? '');
    $pat = str_starts_with($auth, 'Bearer ') ? trim(substr($auth, 7)) : '';
    if (!FamilyBridge::verifyClientToken($PID, $pat, 'kb.read')) {
        return PluginApiResponse::error('无效的松萝只读凭据', 401);
    }
    $since = trim((string)($req['query']['since'] ?? ''));
    $bundle = liana_build_kb_bundle(FamilyBridge::config($PID), $since);
    $clientEtag = trim((string)($req['query']['etag'] ?? ($_SERVER['HTTP_IF_NONE_MATCH'] ?? '')), "\" \t");
    if ($clientEtag !== '' && hash_equals((string)$bundle['etag'], $clientEtag)) {
        return PluginApiResponse::json([
            'schema'       => $bundle['schema'],
            'direction'    => 'openflow_to_liana_readonly',
            'privacy'      => 'no_keystroke_upload',
            'not_modified' => true,
            'etag'         => $bundle['etag'],
        ]);
    }
    return PluginApiResponse::json($bundle);
}, ['auth' => 'none']);

// 显式隐私护栏：严禁任何写入或上传用户输入行为
PluginSystem::register_api_route($PID, 'POST', 'kb-sync', function () {
    return PluginApiResponse::error('松萝仅支持 OpenFlow → 本地单向只读同步，严禁上传用户输入或击键行为', 405);
}, ['auth' => 'none']);

PluginSystem::register_mcp_tool(
    $PID,
    'liana_kb_bundle',
    '只读预览同步给松萝 Liana 本地输入法的品牌词库、术语包与开放知识摘要（严守零击键上传边界）',
    ['type' => 'object', 'properties' => ['since' => ['type' => 'string']]],
    function (array $args) use ($PID): array {
        $b = liana_build_kb_bundle(FamilyBridge::config($PID), trim((string)($args['since'] ?? '')));
        return [
            'direction'     => $b['direction'],
            'privacy'       => $b['privacy'],
            'etag'          => $b['etag'],
            'term_count'    => count($b['terms']),
            'snippet_count' => count($b['snippets']),
            'terms'         => array_slice($b['terms'], 0, 50),
        ];
    }
);

PluginSystem::register_admin_page($PID, function () use ($PID): void {
    $cfg = FamilyBridge::config($PID);
    $paired = null;
    $msg = '';
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        csrf_verify();
        $act = (string)($_POST['act'] ?? '');
        if ($act === 'save_cfg') {
            $cfg = [
                'include_terms'    => !empty($_POST['include_terms']),
                'include_kb'       => !empty($_POST['include_kb']),
                'include_articles' => !empty($_POST['include_articles']),
                'custom_terms'     => liana_parse_custom_terms_text((string)($_POST['custom_terms_text'] ?? '')),
            ];
            FamilyBridge::saveConfig($PID, $cfg);
            $msg = '知识库与品牌词库同步范围已保存。';
        } elseif ($act === 'issue_pair') {
            $actor = matrix_current_actor() ?? ['actor_type' => 'admin', 'id' => 'admin', 'role' => 'admin'];
            $paired = FamilyBridge::issuePairingCode($PID, $actor, ['kb.read'], 60, 'liana');
            $msg = '已生成 60 秒只读配对码（仅授予 kb.read 权限）。';
        }
    }
    $preview = liana_build_kb_bundle($cfg);
    $customLines = array_map(
        fn(array $t) => implode('|', array_filter([(string)($t['word'] ?? ''), (string)($t['alias'] ?? ''), (string)($t['hint'] ?? '')], fn($v) => $v !== '')),
        array_filter((array)($cfg['custom_terms'] ?? []), 'is_array')
    );
    ?>
    <h1>松萝 Liana · OpenFlow 知识库同步</h1>
    <p class="sub">把 OpenFlow 沉淀的知识库、术语与文章摘要单向同步到本地松萝输入法，打字时本地联想；严守零击键上传原则。</p>
    <?php if ($msg): ?><?=msg('success', $msg)?><?php endif; ?>

    <div class="stats" style="grid-template-columns:repeat(3,1fr)">
      <div class="stat-card"><div class="num"><?=count($preview['terms'])?></div><div class="label">开放术语词条</div></div>
      <div class="stat-card"><div class="num"><?=count($preview['snippets'])?></div><div class="label">开放知识片段</div></div>
      <div class="stat-card"><div class="num" style="font-size:18px"><?=htmlspecialchars($preview['etag'])?></div><div class="label">当前包 ETag</div></div>
    </div>

    <div class="card">
      <h2>1. 勾选开放给松萝的知识范围</h2>
      <form method="post">
        <?= csrf_field() ?>
        <input type="hidden" name="act" value="save_cfg">
        <label style="display:block;margin:8px 0"><input type="checkbox" name="include_terms" <?=(!isset($cfg['include_terms']) || !empty($cfg['include_terms'])) ? 'checked' : ''?>> 品牌术语与家族产品名</label>
        <label style="display:block;margin:8px 0"><input type="checkbox" name="include_kb" <?=(!isset($cfg['include_kb']) || !empty($cfg['include_kb'])) ? 'checked' : ''?>> OpenFlow 知识库文档</label>
        <label style="display:block;margin:8px 0"><input type="checkbox" name="include_articles" <?=(!isset($cfg['include_articles']) || !empty($cfg['include_articles'])) ? 'checked' : ''?>> 已发布文章标题与摘要</label>
        <div class="field" style="margin-top:12px">
          <label>自定义品牌词库与产品术语（每行一条：<code>术语|中文别名|联想提示</code>）</label>
          <textarea name="custom_terms_text" rows="4" placeholder="TIPS|增长方法论|Touch-Insight-Personalize-Sell"><?=htmlspecialchars(implode("\n", $customLines))?></textarea>
        </div>
        <p style="margin-top:12px"><button class="btn btn-primary">保存范围</button></p>
      </form>
    </div>

    <div class="card">
      <h2>2. 绑定本地松萝（仅只读权限 kb.read）</h2>
      <form method="post"><?=csrf_field()?><input type="hidden" name="act" value="issue_pair"><button class="btn btn-ghost">生成 60 秒只读配对码</button></form>
      <?php if ($paired): ?>
      <div style="margin-top:12px;padding:12px;border:1px solid var(--accent);border-radius:10px;background:var(--surface-2)">
        <div class="mono" style="font-weight:700;user-select:all"><?=htmlspecialchars($paired['code'])?></div>
        <div class="text-sm text-muted" style="margin-top:4px">同步端点：<code>GET /api/plugin/connector-liana/kb-sync</code></div>
      </div>
      <?php endif; ?>
    </div>
    <?php
});
