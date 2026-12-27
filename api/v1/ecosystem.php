<?php
declare(strict_types=1);
/**
 * Agent-Native Ecosystem API v1 (`/api/v1/ecosystem/*`)
 *
 * 严格遵循 ApiEnvelope `{ok, data, error, meta}`，服务于 V3 两大开放生态通路与官方评测打分：
 *   - GET  /api/v1/ecosystem/catalog          公开只读：官方评测打分后的生态目录与使用建议
 *   - GET  /api/v1/ecosystem/introspect       鉴权(read+)：机器可读后台能力蓝图（供本地 Agent 自搓插件/Skill）
 *   - POST /api/v1/ecosystem/bootstrap_prompt 鉴权(read+)：输入任意 GitHub URL → 生成免官方适配的官方引导提示词 + 初步评测
 *   - POST /api/v1/ecosystem/evaluate         鉴权(read+)：运行官方四维评测打分（0-100 / A+~Risk）+ TIPS 使用建议
 *   - POST /api/v1/ecosystem/install          鉴权(draft/write/admin)：本地 Agent 将自搓/适配的插件或 Skill 装入自有后台
 *   - POST /api/v1/ecosystem/publish          鉴权(write/admin)：经官方评测闸门通过后上架到 EcoFlow 生态市场（免费/付费）
 */

require_once __DIR__ . '/../../admin/config.php';
require_once __DIR__ . '/../../lib/ApiEnvelope.php';
require_once __DIR__ . '/../../lib/ApiKeyAuth.php';
require_once __DIR__ . '/../../lib/FamilyBridge.php';
require_once __DIR__ . '/../../lib/AgentPluginBridge.php';

if (!headers_sent()) {
    header('Access-Control-Allow-Origin: *');
    header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
    header('Access-Control-Allow-Headers: Content-Type, Authorization, X-API-Key');
}
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

/**
 * 鉴权：支持管理员会话 / ForwardAuth 管理员头 / FamilyBridge 内网密钥 / ApiKeyAuth（含细粒度作用域）
 *
 * @return array{ok:bool,actor:string,permissions:list<string>}
 */
function of_v1_ecosystem_auth(array $server): array {
    if (function_exists('is_logged_in') && is_logged_in()) {
        return ['ok' => true, 'actor' => (string)($_SESSION['admin_user'] ?? 'admin'), 'permissions' => ['admin', 'read', 'draft', 'propose', 'write']];
    }

    // ForwardAuth 管理员身份头
    $norm = [];
    foreach ($server as $k => $v) {
        if (!is_scalar($v)) continue;
        $lk = strtolower((string)$k);
        if (str_starts_with($lk, 'http_x_openflow_')) {
            $norm[str_replace('_', '-', substr($lk, 5))] = (string)$v;
        } elseif (str_starts_with($lk, 'x-openflow-')) {
            $norm[$lk] = (string)$v;
        }
    }
    if ($norm && FamilyBridge::verifyActorHeaders($norm) && (($norm['x-openflow-actor-type'] ?? '') === 'admin')) {
        return ['ok' => true, 'actor' => (string)($norm['x-openflow-actor-id'] ?? 'admin'), 'permissions' => ['admin', 'read', 'draft', 'propose', 'write']];
    }

    // 平台内网 Bearer 密钥
    $auth = (string)($server['HTTP_AUTHORIZATION'] ?? '');
    if (str_starts_with($auth, 'Bearer ')) {
        $tok = trim(substr($auth, 7));
        if ($tok !== '') {
            foreach (FamilyBridge::internalAuthSecrets() as $sec) {
                if (hash_equals($sec, $tok)) {
                    return ['ok' => true, 'actor' => 'platform_gateway', 'permissions' => ['admin', 'read', 'draft', 'propose', 'write']];
                }
            }
        }
    }

    // 正式 Scoped API Key（V2 连接本地强 Agent 签发的令牌直接可用！）
    try {
        $k = ApiKeyAuth::authenticate();
        if (is_array($k)) {
            return [
                'ok'          => true,
                'actor'       => 'agent:' . (string)($k['name'] ?? 'api_key'),
                'permissions' => array_values((array)($k['permissions'] ?? ['read'])),
            ];
        }
    } catch (\Throwable $e) {}

    return ['ok' => false, 'actor' => '', 'permissions' => []];
}

function of_v1_ecosystem_has_any_perm(array $perms, array $accepted): bool {
    if (in_array('admin', $perms, true)) return true;
    foreach ($accepted as $need) {
        if (in_array($need, $perms, true)) return true;
    }
    return false;
}

function of_v1_ecosystem_body(): array {
    $raw = file_get_contents('php://input');
    $json = is_string($raw) && trim($raw) !== '' ? json_decode($raw, true) : null;
    if (is_array($json)) return $json;
    return is_array($_POST) ? $_POST : [];
}

$resource = strtolower(trim((string)($_GET['resource'] ?? 'catalog')));
if ($resource === '') $resource = 'catalog';

// 1. 公开只读官方评测目录
if ($resource === 'catalog') {
    $items = eco_advisory_catalog();
    ApiEnvelope::sendOk([
        'total'   => count($items),
        'items'   => $items,
        'scoring' => [
            'max'        => 100,
            'dimensions' => ['security (35)', 'contract (30)', 'integration (20)', 'transparency (15)'],
            'grades'     => ['A+ (>=92)', 'A (>=82)', 'B (>=70)', 'C (>=55)', 'Risk (<55 blocked)'],
        ],
    ]);
    exit;
}

// 其余接口需要至少 read 鉴权（fail-closed）
$auth = of_v1_ecosystem_auth($_SERVER);
if (empty($auth['ok'])) {
    ApiEnvelope::sendError('unauthorized', '需要管理员会话或有效的 Scoped API Key（Authorization: Bearer <key>）', 401);
    exit;
}

$perms = $auth['permissions'];
$body = of_v1_ecosystem_body();

switch ($resource) {
    case 'introspect':
        if (!of_v1_ecosystem_has_any_perm($perms, ['read', 'draft', 'propose', 'write'])) {
            ApiEnvelope::sendError('forbidden', '缺少 read 权限', 403);
            exit;
        }
        ApiEnvelope::sendOk(apb_introspect());
        break;

    case 'bootstrap_prompt':
        if (!of_v1_ecosystem_has_any_perm($perms, ['read', 'draft', 'propose', 'write'])) {
            ApiEnvelope::sendError('forbidden', '缺少 read 权限', 403);
            exit;
        }
        $url = trim((string)($body['github_url'] ?? ($body['url'] ?? ($_GET['url'] ?? ''))));
        $res = apb_github_bootstrap_prompt($url, [
            'goal'      => (string)($body['goal'] ?? ($_GET['goal'] ?? '')),
            'tips_area' => (string)($body['tips_area'] ?? ''),
            'slot'      => (string)($body['slot'] ?? ''),
            'license'   => (string)($body['license'] ?? ''),
        ]);
        if (empty($res['ok'])) {
            ApiEnvelope::sendError('bad_request', (string)($res['error'] ?? '无法解析来源'), 400);
            exit;
        }
        ApiEnvelope::sendOk($res);
        break;

    case 'evaluate':
        if (!of_v1_ecosystem_has_any_perm($perms, ['read', 'draft', 'propose', 'write'])) {
            ApiEnvelope::sendError('forbidden', '缺少 read 权限', 403);
            exit;
        }
        if (empty($body)) {
            ApiEnvelope::sendError('bad_request', '请提交待评测插件/Skill 的 JSON 清单或描述字段', 400);
            exit;
        }
        ApiEnvelope::sendOk(eco_advisory_evaluate($body));
        break;

    case 'install':
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
            ApiEnvelope::sendError('method_not_allowed', '请使用 POST 提交安装清单', 405);
            exit;
        }
        if (!of_v1_ecosystem_has_any_perm($perms, ['draft', 'write'])) {
            ApiEnvelope::sendError('forbidden', '本地安装需要 draft / write / admin 权限', 403);
            exit;
        }
        $res = apb_install_local($body, $auth['actor']);
        if (empty($res['ok'])) {
            ApiEnvelope::sendError('install_rejected', (string)($res['error'] ?? '安装失败'), 422, ['advisory' => $res['advisory'] ?? null]);
            exit;
        }
        ApiEnvelope::sendOk($res, 201);
        break;

    case 'publish':
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
            ApiEnvelope::sendError('method_not_allowed', '请使用 POST 提交上架清单', 405);
            exit;
        }
        if (!of_v1_ecosystem_has_any_perm($perms, ['write'])) {
            ApiEnvelope::sendError('forbidden', '公开发布到生态市场需要 write 或 admin 权限', 403);
            exit;
        }
        $res = apb_publish_to_marketplace($body, $auth['actor']);
        if (empty($res['ok'])) {
            ApiEnvelope::sendError('publish_rejected', (string)($res['error'] ?? '发布未通过官方评测闸门'), 422, ['advisory' => $res['advisory'] ?? null]);
            exit;
        }
        ApiEnvelope::sendOk($res, 201);
        break;

    default:
        ApiEnvelope::sendError(
            'not_found',
            "未知的生态资源：{$resource}（可选：catalog / introspect / bootstrap_prompt / evaluate / install / publish）",
            404
        );
        break;
}
