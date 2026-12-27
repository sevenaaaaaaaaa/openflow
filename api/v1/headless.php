<?php
declare(strict_types=1);
/**
 * Headless CMS Delivery API v1 (`/api/v1/headless/*`)
 *
 * 严格遵循 ApiEnvelope 统一信封 `{ok, data, error, meta}`，附加 `schema_version`、`frontend_compat`、`etag`：
 *   - GET /api/v1/headless/site       公开：站点信息、导航、ThemeSystem oklch Design Tokens、Block Schema 契约
 *   - GET /api/v1/headless/content    公开：已发布文章列表（或 `?slug=...` 单篇详情含 Markdown/HTML）
 *   - GET /api/v1/headless/pages      公开：已发布 WebsFlow 落地页列表（或 `?slug=...` 单页完整 Block AST JSON）
 *   - GET /api/v1/headless/commerce   公开：在售全品类 Offer、课程目录与 payflow-embed.js 地址
 *   - GET /api/v1/headless/preview    鉴权：凭 HMAC 签名 `?token=...`（或管理员会话 `?kind=page&slug=...`）安全预览未发布草稿
 */

require_once __DIR__ . '/../../admin/config.php';
require_once __DIR__ . '/../../lib/ApiEnvelope.php';
require_once __DIR__ . '/../../lib/HeadlessDelivery.php';

if (!headers_sent()) {
    header('Access-Control-Allow-Origin: *');
    header('Access-Control-Allow-Methods: GET, OPTIONS');
    header('Access-Control-Allow-Headers: Content-Type, Authorization, X-API-Key, If-None-Match');
}
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

/** 通用 ETag + 304 发送器 */
function of_v1_headless_emit(array $data, int $maxAge = 60, bool $noStore = false): void {
    $etag = hl_compute_etag($data);
    if (!$noStore) {
        $inm = trim((string)($_SERVER['HTTP_IF_NONE_MATCH'] ?? ''));
        if ($inm !== '' && ($inm === $etag || $inm === 'W/' . $etag)) {
            if (!headers_sent()) {
                header('ETag: ' . $etag);
                header('Cache-Control: public, max-age=' . $maxAge . ', stale-while-revalidate=120');
                http_response_code(304);
            }
            exit;
        }
    }
    if (!headers_sent()) {
        header('ETag: ' . $etag);
        header('X-OpenFlow-Headless-Schema: ' . hl_schema_version());
        header('X-OpenFlow-Frontend-Compat: ' . hl_frontend_compat());
        if ($noStore) {
            header('Cache-Control: private, no-store, max-age=0');
        } else {
            header('Cache-Control: public, max-age=' . $maxAge . ', stale-while-revalidate=120');
        }
    }
    ApiEnvelope::sendOk($data, 200, [
        'schema_version'  => hl_schema_version(),
        'frontend_compat' => hl_frontend_compat(),
        'etag'            => $etag,
    ]);
}

$resource = strtolower(trim((string)($_GET['resource'] ?? 'site')));
if ($resource === '') $resource = 'site';

switch ($resource) {
    case 'site':
        of_v1_headless_emit(hl_site_payload(), 120);
        break;

    case 'content':
        $slug = trim((string)($_GET['slug'] ?? ''));
        if ($slug !== '') {
            $art = hl_content_get($slug, false);
            if (!$art) {
                ApiEnvelope::sendError('not_found', '文章不存在或尚未发布', 404);
                exit;
            }
            of_v1_headless_emit(['article' => $art], 60);
        } else {
            $res = hl_content_list([
                'category' => (string)($_GET['category'] ?? ''),
                'tag'      => (string)($_GET['tag'] ?? ''),
                'q'        => (string)($_GET['q'] ?? ''),
                'limit'    => (int)($_GET['limit'] ?? 20),
                'offset'   => (int)($_GET['offset'] ?? 0),
            ]);
            of_v1_headless_emit($res, 60);
        }
        break;

    case 'pages':
        $slug = trim((string)($_GET['slug'] ?? ''));
        if ($slug !== '') {
            $page = hl_page_get($slug, false);
            if (!$page) {
                ApiEnvelope::sendError('not_found', '落地页不存在或尚未发布', 404);
                exit;
            }
            of_v1_headless_emit(['page' => $page], 60);
        } else {
            of_v1_headless_emit(hl_pages_list(false, (int)($_GET['limit'] ?? 50)), 60);
        }
        break;

    case 'commerce':
        of_v1_headless_emit(hl_commerce_payload(), 60);
        break;

    case 'preview':
        $token = trim((string)($_GET['token'] ?? ''));
        $kind = '';
        $slug = '';
        if ($token !== '') {
            $vr = hl_verify_preview_token($token);
            if (empty($vr['ok'])) {
                ApiEnvelope::sendError('invalid_preview_token', (string)($vr['error'] ?? '预览令牌无效'), 401);
                exit;
            }
            $kind = (string)$vr['kind'];
            $slug = (string)$vr['slug'];
        } elseif (function_exists('is_logged_in') && is_logged_in()) {
            $kind = in_array((string)($_GET['kind'] ?? 'page'), ['article', 'page'], true) ? (string)$_GET['kind'] : 'page';
            $slug = trim((string)($_GET['slug'] ?? ''));
        } else {
            ApiEnvelope::sendError('unauthorized', '草稿预览需要有效的签名 token 或管理员会话', 401);
            exit;
        }

        if ($slug === '') {
            ApiEnvelope::sendError('bad_request', '缺少预览 slug', 400);
            exit;
        }
        if ($kind === 'article') {
            $art = hl_content_get($slug, true);
            if (!$art) { ApiEnvelope::sendError('not_found', '待预览文章不存在', 404); exit; }
            of_v1_headless_emit(['preview' => true, 'kind' => 'article', 'article' => $art], 0, true);
        } else {
            $page = hl_page_get($slug, true);
            if (!$page) { ApiEnvelope::sendError('not_found', '待预览落地页不存在', 404); exit; }
            of_v1_headless_emit(['preview' => true, 'kind' => 'page', 'page' => $page], 0, true);
        }
        break;

    default:
        ApiEnvelope::sendError(
            'not_found',
            "未知的 Headless 资源：{$resource}（可选：site / content / pages / commerce / preview）",
            404
        );
        break;
}
