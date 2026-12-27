<?php
declare(strict_types=1);
/**
 * Platform v3 Contract-First API (`/api/v1/platform/*`)
 *
 * 严格遵循 ApiEnvelope 统一信封 `{ok, data, error, meta}`：
 *  - GET /api/v1/platform/contracts     公开：返回三层版本契约与协议协商元数据
 *  - GET /api/v1/platform/capabilities  管理：返回 CapabilityProvider 全部能力槽与当前接管状态
 *  - GET /api/v1/platform/plugins       管理：返回已安装插件清单（含 schema_version、runtime、弃用提示）
 *  - GET /api/v1/platform/events        管理：返回 EventBus 驱动、订阅与死信队列状态
 *  - GET /api/v1/platform/storage       管理：返回 Database 驱动（sqlite/pgsql）与版本化迁移状态
 *  - GET /api/v1/platform/flow-packs    管理：返回 V4 7 大 Flow 契约矩阵、双态驱动与前端同步状态
 */

require_once __DIR__ . '/../../admin/config.php';
require_once __DIR__ . '/../../lib/ApiEnvelope.php';
require_once __DIR__ . '/../../lib/CapabilityProvider.php';
require_once __DIR__ . '/../../lib/Database.php';
require_once __DIR__ . '/../../lib/EventBus.php';
require_once __DIR__ . '/../../lib/FamilyBridge.php';
require_once __DIR__ . '/../../lib/FlowPackRuntime.php';
require_once __DIR__ . '/../../lib/MigrationRunner.php';
require_once __DIR__ . '/../../lib/PluginSystem.php';

if (function_exists('cors_headers')) {
    cors_headers();
}

/** 校验管理员会话 / ForwardAuth 管理员头 / 双活网关 Bearer 密钥 */
function of_v1_platform_is_authorized(array $server): bool
{
    if (function_exists('is_logged_in') && is_logged_in()) {
        return true;
    }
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
        return true;
    }
    $auth = (string)($server['HTTP_AUTHORIZATION'] ?? '');
    if (str_starts_with($auth, 'Bearer ')) {
        $tok = trim(substr($auth, 7));
        if ($tok !== '') {
            foreach (FamilyBridge::internalAuthSecrets() as $sec) {
                if (hash_equals($sec, $tok)) {
                    return true;
                }
            }
        }
    }
    return false;
}

$resource = strtolower(trim((string)($_GET['resource'] ?? 'contracts')));
if ($resource === '') {
    $resource = 'contracts';
}

// 1. 公开契约协商端点（仅返回无敏感信息的版本与协议规格）
if ($resource === 'contracts') {
    $flowManifest = flow_pack_public_manifest();
    $frontendSync = flow_pack_frontend_manifest();
    ApiEnvelope::sendOk([
        'platform_version'          => '3.1',
        'openflow_version'          => function_exists('of_version') ? of_version() : 'unknown',
        'api_version'               => ApiEnvelope::API_VERSION,
        'api_contract_prefix'       => '/api/v1/',
        'manifest_schema_version'   => 3,
        'manifest_supported'        => [2, 3],
        'v2_deprecation_window'     => '12 months / 2 major versions',
        'cloudevents_specversion'   => '1.0',
        'bridge_protocol'           => 'openflow.bridge.v1',
        'service_gateway_prefix'    => '/svc/{plugin_id}/*',
        'admin_plugin_prefix'       => '/plugin-admin/{plugin_id}',
        'dual_secret_rotation'      => true,
        'runtimes'                  => ['service', 'client', 'php-inproc'],
        'capability_slots'          => array_keys(CapabilityProvider::SLOTS),
        'storage_drivers'           => ['sqlite', 'pgsql'],
        'queue_drivers'             => ['file_outbox', 'redis_streams'],
        // V4：契约先行 / Flow 包 Release Train / 前端版本同步
        'core_api'                  => flow_pack_core_api_version(),
        'flow_contract_schema'      => '1.0',
        'release_train'             => (string)($flowManifest['release_train'] ?? ''),
        'flow_packs'                => $flowManifest['packs'] ?? [],
        'events_schema_version'     => (string)($flowManifest['events']['schema_version'] ?? ''),
        'frontend_schema_version'   => $frontendSync['schema_version'],
        'frontend_compat'           => $frontendSync['frontend_compat'],
        'frontend_kits'             => $frontendSync['kits'],
    ]);
    exit;
}

// 其余管理观测端点严格 fail-closed
if (!of_v1_platform_is_authorized($_SERVER)) {
    ApiEnvelope::sendError(
        'unauthorized',
        '需要管理员会话、已验签的 ForwardAuth 管理员身份头或有效的平台网关 Bearer 密钥',
        401
    );
    exit;
}

PluginSystem::load_plugins();

switch ($resource) {
    case 'capabilities':
        ApiEnvelope::sendOk(['slots' => array_values(CapabilityProvider::status())]);
        break;

    case 'plugins':
        $items = [];
        foreach (PluginSystem::get_plugins() as $pid => $meta) {
            $items[] = [
                'id'                 => $pid,
                'name'               => (string)($meta['name'] ?? $pid),
                'version'            => (string)($meta['version'] ?? ''),
                'schema_version'     => (int)($meta['schema_version'] ?? 2),
                'runtime'            => (string)($meta['runtime'] ?? 'php-inproc'),
                'category'           => (string)($meta['category'] ?? 'community'),
                'enabled'            => !empty($meta['enabled']),
                'provides'           => array_values((array)($meta['provides'] ?? [])),
                'deprecation_notice' => (string)($meta['deprecation_notice'] ?? ''),
            ];
        }
        ApiEnvelope::sendOk(['total' => count($items), 'plugins' => $items]);
        break;

    case 'events':
        ApiEnvelope::sendOk(EventBus::stats());
        break;

    case 'storage':
        ApiEnvelope::sendOk([
            'driver'             => Database::driver(),
            'plugin_isolation'   => Database::isPgsql() ? 'postgres_schema:plugin_{id}' : 'sqlite_per_plugin:data/plugins/{id}/plugin.db',
            'migrations'         => MigrationRunner::status(),
        ]);
        break;

    case 'flow-packs':
        ApiEnvelope::sendOk(flow_pack_matrix());
        break;

    default:
        ApiEnvelope::sendError(
            'not_found',
            "未知的平台资源：{$resource}（可选：contracts / capabilities / plugins / events / storage / flow-packs）",
            404
        );
        break;
}
