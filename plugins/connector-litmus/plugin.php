<?php
declare(strict_types=1);
/**
 * 鹿蕊 Litmus 连接器（Platform v3 · runtime: client）
 *
 * 唯一聚焦场景：支持本地 Litmus 快速关联 OpenFlow 后台（60 秒配对码 / litmus:// 深链 → PAT Token）。
 */
if (!class_exists('PluginSystem')) return;

require_once __DIR__ . '/../../lib/FamilyBridge.php';
require_once __DIR__ . '/../../lib/MatrixTicket.php';

$PID = 'connector-litmus';

PluginSystem::register_admin_menu([
    'id'    => $PID,
    'label' => '鹿蕊快速关联',
    'area'  => 'studio',
    'group' => '桌面连接器',
    'badge' => 'Studio',
    'sort'  => 20,
]);

// ① 桌面端拿 60 秒一次性配对码兑换持久 PAT Token
PluginSystem::register_api_route($PID, 'POST', 'pair/redeem', function (array $req) use ($PID) {
    $code = trim((string)($req['body']['code'] ?? ''));
    $device = trim((string)($req['body']['device'] ?? 'Litmus Desktop'));
    $res = FamilyBridge::redeemPairingCode($PID, $code, $device);
    if (empty($res['ok'])) {
        return PluginApiResponse::error((string)($res['error'] ?? '配对失败'), 401);
    }
    $siteUrl = function_exists('site_config_get') ? rtrim((string)site_config_get('site_url', ''), '/') : '';
    return PluginApiResponse::json([
        'token'      => $res['token'],
        'token_id'   => $res['token_id'] ?? '',
        'scopes'     => $res['scopes'] ?? [],
        'actor'      => $res['actor'] ?? [],
        'site_url'   => $siteUrl,
        'admin_url'  => $siteUrl . '/today',
        'api_base'   => $siteUrl . '/api',
        'mcp_url'    => $siteUrl . '/mcp-server.php',
    ]);
}, ['auth' => 'none']);

// ② 桌面端验活与拉取后台关联元数据（Bearer PAT 鉴权）
PluginSystem::register_api_route($PID, 'GET', 'status', function () use ($PID) {
    $auth = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? '');
    $pat = str_starts_with($auth, 'Bearer ') ? trim(substr($auth, 7)) : '';
    $tok = FamilyBridge::verifyClientToken($PID, $pat, 'admin.link');
    if (!$tok) return PluginApiResponse::error('无效或已撤销的 Litmus 凭据', 401);

    $siteUrl = function_exists('site_config_get') ? rtrim((string)site_config_get('site_url', ''), '/') : '';
    $siteName = function_exists('site_config_get') ? (string)site_config_get('site_name', 'OpenFlow') : 'OpenFlow';
    return PluginApiResponse::json([
        'connected' => true,
        'site_name' => $siteName,
        'site_url'  => $siteUrl,
        'admin_url' => $siteUrl . '/today',
        'device'    => $tok['device'] ?? 'Litmus',
        'actor'     => $tok['actor'] ?? [],
        'scopes'    => $tok['scopes'] ?? [],
    ]);
}, ['auth' => 'none']);

// ③ 后台页：生成配对码 + 管理已关联设备
PluginSystem::register_admin_page($PID, function () use ($PID): void {
    $paired = null;
    $msg = '';
    $tokenFile = DATA_DIR . '/plugins/' . $PID . '/client-tokens.json';

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        csrf_verify();
        $act = (string)($_POST['act'] ?? '');
        if ($act === 'issue_pair') {
            $actor = matrix_current_actor() ?? ['actor_type' => 'admin', 'id' => 'admin', 'role' => 'admin'];
            $paired = FamilyBridge::issuePairingCode($PID, $actor, ['admin.link', 'kb.read', 'content.draft'], 60, 'litmus');
            $msg = '已生成 60 秒一次性配对码（请立即在鹿蕊 Litmus 中打开或粘贴）。';
        } elseif ($act === 'revoke' && !empty($_POST['token_id'])) {
            $tid = (string)$_POST['token_id'];
            json_update($tokenFile, function (array $list) use ($tid): array {
                foreach ($list as $i => $t) {
                    if (is_array($t) && (string)($t['id'] ?? '') === $tid) $list[$i]['revoked'] = true;
                }
                return $list;
            });
            $msg = '已撤销该设备的关联授权。';
        }
    }

    $tokens = array_values(array_filter(json_read($tokenFile), fn($t) => is_array($t) && empty($t['revoked'])));
    ?>
    <h1>鹿蕊 Litmus · 快速关联 OpenFlow 后台</h1>
    <p class="sub">通过 60 秒一次性配对码或 <code>litmus://</code> 深链，将本地鹿蕊一键绑定到当前 OpenFlow 后台，无需手填密钥。</p>
    <?php if ($msg): ?><?=msg('success', $msg)?><?php endif; ?>

    <div class="card">
      <h2>1. 一键生成关联配对码</h2>
      <form method="post">
        <?= csrf_field() ?>
        <input type="hidden" name="act" value="issue_pair">
        <button type="submit" class="btn btn-primary">生成 60 秒配对码</button>
      </form>
      <?php if ($paired): ?>
      <div style="margin-top:14px;padding:14px;border:1px solid var(--accent);border-radius:10px;background:var(--surface-2)">
        <div class="text-sm text-muted">配对码（60 秒内有效、用后即焚）：</div>
        <div class="mono" style="font-size:15px;font-weight:700;user-select:all;margin:6px 0"><?=htmlspecialchars($paired['code'])?></div>
        <?php if (!empty($paired['deep_link'])): ?>
        <div style="margin-top:8px">
          <a class="btn btn-primary btn-sm" href="<?=htmlspecialchars($paired['deep_link'])?>">在鹿蕊 Litmus 中打开关联 →</a>
        </div>
        <?php endif; ?>
      </div>
      <?php endif; ?>
    </div>

    <div class="card">
      <h2>2. 已关联的鹿蕊设备（<?=count($tokens)?>）</h2>
      <?php if (!$tokens): ?>
      <?=empty_state('尚未关联任何鹿蕊客户端', '点击上方「生成 60 秒配对码」，在鹿蕊客户端中一键关联当前 OpenFlow 后台。', '生成配对码', '/plugin-admin/connector-litmus')?>
      <?php else: ?>
      <table>
        <thead><tr><th>设备名称</th><th>关联账号</th><th>权限范围</th><th>绑定时间</th><th>操作</th></tr></thead>
        <tbody>
          <?php foreach ($tokens as $t): ?>
          <tr>
            <td><strong><?=htmlspecialchars((string)($t['device'] ?? 'Litmus'))?></strong></td>
            <td class="mono"><?=htmlspecialchars((string)($t['actor']['id'] ?? ''))?></td>
            <td class="mono text-sm"><?=htmlspecialchars(implode(', ', (array)($t['scopes'] ?? [])))?></td>
            <td class="text-sm text-muted"><?=htmlspecialchars((string)($t['created_at'] ?? ''))?></td>
            <td>
              <form method="post" style="display:inline" data-confirm="撤销该鹿蕊设备的关联授权？">
                <?= csrf_field() ?>
                <input type="hidden" name="act" value="revoke">
                <input type="hidden" name="token_id" value="<?=htmlspecialchars((string)($t['id'] ?? ''))?>">
                <button class="btn btn-danger btn-sm">撤销</button>
              </form>
            </td>
          </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
      <?php endif; ?>
    </div>
    <?php
});
