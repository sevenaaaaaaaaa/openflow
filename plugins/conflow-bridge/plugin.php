<?php
declare(strict_types=1);
/**
 * 成章 ConFlow 桥接插件 v1.0（Platform v3 加固版）
 *
 * 升级要点：
 *  1. 补齐 POST 表单 csrf_verify() 安全防护，并修复旧版 return ob_get_clean() 未输出页面的 bug
 *  2. 挂入 触达 Touch → 内容生产，接管 video_content 能力槽
 *  3. 新增 import-result 端点：将 ConFlow 生成的幻灯片直接导入 data/slide-decks.json（/deck/{id} 放映），
 *     将生成的文章写入草稿并广播 content.draft.created（自动联动 LinkTo 通知预览）
 */
if (!class_exists('PluginSystem')) return;

require_once __DIR__ . '/../../lib/EventBus.php';
require_once __DIR__ . '/../../lib/CapabilityProvider.php';
require_once __DIR__ . '/../../lib/FamilyBridge.php';

if (!defined('CONFLOW_BRIDGE_CFG')) {
    define('CONFLOW_BRIDGE_CFG', DATA_DIR . '/plugins/conflow-bridge/config.json');
}

function conflow_bridge_cfg(): array {
    $file = DATA_DIR . '/plugins/conflow-bridge/config.json';
    return is_file($file) ? json_read($file) : [];
}

function conflow_bridge_api(string $method, string $path, ?array $body = null): array {
    $cfg = conflow_bridge_cfg();
    if (empty($cfg['server']) || empty($cfg['token'])) {
        return ['ok' => false, 'error' => '未配置 ConFlow 服务器地址或 Token'];
    }
    return FamilyBridge::request('conflow-bridge', $method, $path, $body, [
        'base_url' => (string)$cfg['server'],
        'token'    => (string)$cfg['token'],
        'timeout'  => 15,
    ]);
}

/** 将 ConFlow 产物（文章 + 幻灯片）原生导入 OpenFlow 幻灯片库（/deck/{id}）与文章草稿箱 */
function conflow_import_output(array $in): array {
    $title = trim((string)($in['title'] ?? ''));
    if ($title === '') return ['ok' => false, 'error' => '缺少 title'];
    $slides = is_array($in['slides'] ?? null) ? $in['slides'] : [];
    $deckId = '';

    if ($slides) {
        $deckId = 'cf_' . substr(hash('sha256', (string)($in['video_id'] ?? $title)), 0, 10);
        $deck = [
            'id'         => $deckId,
            'title'      => $title,
            'topic'      => 'ConFlow 成章',
            'subtitle'   => (string)($in['subtitle'] ?? ''),
            'theme'      => (string)($in['theme'] ?? 'magazine'),
            'slides'     => array_values($slides),
            'created_at' => date('Y-m-d H:i:s'),
        ];
        json_update(DATA_DIR . '/slide-decks.json', function (array $decks) use ($deckId, $deck): array {
            $decks[$deckId] = $deck;
            return $decks;
        });
    }

    $articleId = '';
    if (!empty($in['content'])) {
        $articleId = 'art_cf_' . substr(hash('sha256', (string)($in['video_id'] ?? $title)), 0, 10);
        $art = [
            'id'         => $articleId,
            'title'      => $title,
            'slug'       => 'cf-' . substr($articleId, 7),
            'content'    => (string)$in['content'],
            'status'     => 'draft',
            'source'     => 'conflow',
            'deck_id'    => $deckId,
            'tags'       => ['ConFlow', '视频成章'],
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ];
        json_update(DATA_DIR . '/articles/index.json', function (array $arts) use ($art): array {
            foreach ($arts as $i => $a) {
                if (is_array($a) && (string)($a['id'] ?? '') === $art['id']) {
                    $arts[$i] = array_merge($a, $art);
                    return $arts;
                }
            }
            array_unshift($arts, $art);
            return $arts;
        });
        EventBus::publish('content.draft.created', [
            'article_id' => $articleId,
            'title'      => $title,
            'content'    => (string)$in['content'],
            'deck_id'    => $deckId,
        ], 'plugin:conflow-bridge', 'cf_draft:' . $articleId);
    }

    return [
        'ok'         => true,
        'deck_id'    => $deckId,
        'deck_url'   => $deckId !== '' ? ('/deck/' . $deckId) : '',
        'article_id' => $articleId,
    ];
}

PluginSystem::register_admin_menu([
    'id'    => 'conflow-bridge',
    'label' => '成章视频加工',
    'area'  => 'touch',
    'group' => '内容生产',
    'badge' => 'Flow',
    'sort'  => 40,
]);

CapabilityProvider::register('video_content', 'conflow-bridge', function (string $action, array $payload): array {
    if ($action === 'import') return conflow_import_output($payload);
    if ($action === 'submit') return conflow_bridge_api('POST', '/api/jobs', $payload);
    return ['ok' => false, 'error' => '未知 video_content 动作: ' . $action];
}, 50);

PluginSystem::register_admin_page('conflow-bridge', function (): void {
    $msg = '';
    $cfgFile = DATA_DIR . '/plugins/conflow-bridge/config.json';
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        csrf_verify();
        if (isset($_POST['conflow_server'])) {
            json_write($cfgFile, [
                'server'      => rtrim(trim((string)$_POST['conflow_server']), '/'),
                'token'       => trim((string)($_POST['conflow_token'] ?? '')),
                'doc_type'    => in_array($_POST['conflow_doc_type'] ?? '', ['auto', 'tutorial', 'science', 'commentary', 'other'], true) ? $_POST['conflow_doc_type'] : 'auto',
                'language'    => preg_match('/^[a-z]{2}$/', (string)($_POST['conflow_language'] ?? '')) ? $_POST['conflow_language'] : 'zh',
                'want_script' => !empty($_POST['conflow_script']),
            ]);
            $msg = 'ConFlow 配置已保存。';
        } elseif (!empty($_POST['conflow_url'])) {
            $cfg = conflow_bridge_cfg();
            $r = conflow_bridge_api('POST', '/api/jobs', [
                'url'      => trim((string)$_POST['conflow_url']),
                'doc_type' => $cfg['doc_type'] ?? 'auto',
                'language' => $cfg['language'] ?? 'zh',
                'script'   => !empty($cfg['want_script']),
            ]);
            $msg = ($r['ok'] && !empty($r['data']['id']))
                ? '任务已提交：' . (string)$r['data']['id']
                : '提交失败：' . (string)($r['error'] ?? '未知错误');
        }
    }

    $cfg = conflow_bridge_cfg();
    $jobs = !empty($cfg['server']) ? (array)(conflow_bridge_api('GET', '/api/jobs')['data'] ?? []) : [];
    ?>
    <h1>成章 ConFlow · 视频转文章与幻灯片</h1>
    <p class="sub">贴一条视频链接，自动拆解为结构化文章草稿（联动 LinkTo 审批）与可放映幻灯片（直通 <code>/deck/{id}</code>）。</p>
    <?php if ($msg): ?><?=msg('success', $msg)?><?php endif; ?>

    <div class="card">
      <h2>1. 引擎配置（支持独立 V2HTML 或 Litmus 加工地址）</h2>
      <form method="post">
        <?=csrf_field()?>
        <div class="field"><label>服务器地址</label><input name="conflow_server" value="<?=htmlspecialchars((string)($cfg['server'] ?? ''))?>" placeholder="http://127.0.0.1:8500 或 https://nownexts.com/VTH"></div>
        <div class="field"><label>API Token（CONFLOW_TOKEN）</label><input name="conflow_token" type="password" value="<?=htmlspecialchars((string)($cfg['token'] ?? ''))?>"></div>
        <div class="field"><label>默认文体</label>
          <select name="conflow_doc_type">
            <?php foreach (['auto' => '自动判定', 'tutorial' => '教程', 'science' => '科普', 'commentary' => '评论', 'other' => '其他'] as $v => $l): ?>
            <option value="<?=$v?>" <?=($cfg['doc_type'] ?? '') === $v ? 'selected' : ''?>><?=$l?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="field"><label>产出语言</label>
          <select name="conflow_language">
            <?php foreach (['zh' => '中文', 'en' => 'English', 'ja' => '日本語'] as $v => $l): ?>
            <option value="<?=$v?>" <?=($cfg['language'] ?? 'zh') === $v ? 'selected' : ''?>><?=$l?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <label style="display:block;margin:10px 0"><input type="checkbox" name="conflow_script" <?=!empty($cfg['want_script']) ? 'checked' : ''?>> 追加 45–90s 口播脚本</label>
        <button class="btn btn-primary">保存配置</button>
      </form>
    </div>

    <div class="card">
      <h2>2. 提交视频加工任务</h2>
      <form method="post" class="flex gap-4">
        <?=csrf_field()?>
        <input name="conflow_url" style="flex:1" placeholder="https://www.youtube.com/watch?v=xxxx" required>
        <button class="btn btn-primary">提交加工</button>
      </form>
    </div>

    <div class="card">
      <h2>3. 最近任务（<?=count($jobs)?>）</h2>
      <?php if (!$jobs): ?>
      <?=empty_state('暂无加工任务', '保存上方服务器地址与 Token 后，提交任意视频链接即可生成文章与幻灯片。', '打开幻灯片创作台', '/create?tab=slides')?>
      <?php else: ?>
      <table>
        <thead><tr><th>状态</th><th>标题</th><th>文体</th><th>语言</th><th>产物</th></tr></thead>
        <tbody>
          <?php foreach ($jobs as $j): ?>
          <tr>
            <td><?=htmlspecialchars((string)($j['status'] ?? ''))?></td>
            <td><?=htmlspecialchars(mb_substr((string)($j['title'] ?? $j['url'] ?? ''), 0, 44))?></td>
            <td><?=htmlspecialchars((string)($j['doc_type'] ?? ''))?></td>
            <td><?=htmlspecialchars((string)($j['language'] ?? 'zh'))?></td>
            <td><?php if (($j['status'] ?? '') === 'done' && !empty($j['video_id'])): ?>
              <a href="<?=htmlspecialchars((string)($cfg['server'] ?? '') . '/output/' . $j['video_id'] . '/slides.html')?>" target="_blank" rel="noopener">幻灯片 ↗</a>
            <?php endif; ?></td>
          </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
      <?php endif; ?>
    </div>
    <?php
});

// ── API 端点 ──
PluginSystem::register_api_route('conflow-bridge', 'GET', 'health', function () {
    $r = conflow_bridge_api('GET', '/api/health');
    return PluginApiResponse::json([
        'ok'         => $r['ok'],
        'configured' => !empty(conflow_bridge_cfg()['server']),
        'llm'        => is_array($r['data'] ?? null) ? ($r['data']['llm_configured'] ?? null) : null,
    ]);
}, ['auth' => 'admin']);

PluginSystem::register_api_route('conflow-bridge', 'POST', 'submit', function (array $req) {
    $input = (array)($req['body'] ?? []);
    $r = conflow_bridge_api('POST', '/api/jobs', [
        'url'      => (string)($input['url'] ?? ''),
        'doc_type' => (string)($input['doc_type'] ?? (conflow_bridge_cfg()['doc_type'] ?? 'auto')),
        'language' => (string)($input['language'] ?? (conflow_bridge_cfg()['language'] ?? 'zh')),
        'script'   => !empty($input['script']),
    ]);
    return PluginApiResponse::json($r);
}, ['auth' => 'admin']);

PluginSystem::register_api_route('conflow-bridge', 'POST', 'import-result', function (array $req) {
    $cfg = conflow_bridge_cfg();
    $authed = function_exists('is_logged_in') && is_logged_in();
    if (!$authed) {
        $tok = (string)($cfg['token'] ?? '');
        $hdr = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? '');
        $bearer = str_starts_with($hdr, 'Bearer ') ? trim(substr($hdr, 7)) : '';
        if ($tok === '' || !hash_equals($tok, $bearer)) {
            return PluginApiResponse::error('鉴权失败', 401);
        }
    }
    $r = conflow_import_output((array)($req['body'] ?? []));
    if (empty($r['ok'])) return PluginApiResponse::error((string)($r['error'] ?? '导入失败'), 422);
    return PluginApiResponse::json($r);
}, ['auth' => 'none']);

PluginSystem::register_api_route('conflow-bridge', 'GET', 'jobs', function () {
    return PluginApiResponse::json(conflow_bridge_api('GET', '/api/jobs')['data'] ?? []);
}, ['auth' => 'admin']);
