<?php
declare(strict_types=1);
/**
 * HeadlessDelivery — V3 无头 CMS 交付引擎与官方前端同步协议（lib/HeadlessDelivery.php）
 *
 * 彻底解决「前后端无法同步更新」的痛点：
 *   1. 单一真源（Single Source of Truth）：内置 PHP 前台与外部 Next.js / Astro / React 前端共享同一套
 *      文章内容、WebsFlow 44 区块 AST JSON、ThemeSystem oklch Design Tokens 与 PayFlow Offer 商业目录；
 *   2. 版本锁与兼容检查（schema_version + frontend_compat）：前端构建/启动时自动核对契约版本，防止悄悄漂移；
 *   3. 条件缓存（ETag / 304）+ Webhook 失效事件（article.published / page.published / offer.updated / theme.changed）；
 *   4. HMAC 签名草稿预览令牌（hl_sign_preview_token / hl_verify_preview_token）：外部前端可安全预览未发布草稿。
 */

require_once __DIR__ . '/ThemeSystem.php';
require_once __DIR__ . '/WebsFlowStudio.php';
require_once __DIR__ . '/OfferCampaignBackbone.php';
require_once __DIR__ . '/Markdown.php';
require_once __DIR__ . '/FlowPackRuntime.php';

if (!defined('HL_SCHEMA_VERSION')) {
    define('HL_SCHEMA_VERSION', '1.0');
    define('HL_FRONTEND_COMPAT', '>=1.0 <2.0');
}

if (!function_exists('hl_schema_version')) {

    function hl_schema_version(): string { return HL_SCHEMA_VERSION; }
    function hl_frontend_compat(): string { return HL_FRONTEND_COMPAT; }

    function hl_secret(): string {
        $s = function_exists('json_read') ? (json_read(DATA_DIR . '/settings.json') ?? []) : [];
        $sec = trim((string)($s['install_secret'] ?? ''));
        return $sec !== '' ? $sec : 'openflow-headless-fallback';
    }

    function hl_site_url(): string {
        $u = function_exists('site_config_get') ? rtrim((string)site_config_get('site_url', ''), '/') : '';
        return $u !== '' ? $u : 'https://nownexts.com';
    }

    /**
     * 生成稳定强 ETag（用于 If-None-Match 304 协商）
     */
    function hl_compute_etag(mixed $payload): string {
        $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '';
        return '"' . substr(hash('sha256', HL_SCHEMA_VERSION . '|' . $json), 0, 24) . '"';
    }

    /**
     * 站点元数据 + Design Tokens + Block Schema 契约版本（/api/v1/headless/site）
     *
     * @return array<string,mixed>
     */
    function hl_site_payload(): array {
        $siteUrl = hl_site_url();
        $siteName = function_exists('site_config_get') ? (string)site_config_get('site_name', 'OpenFlow') : 'OpenFlow';
        $tagline = function_exists('site_config_get') ? (string)site_config_get('tagline', '') : '';
        $themeId = ThemeSystem::activeId();
        $theme = ThemeSystem::get($themeId) ?? ThemeSystem::get('default') ?? [];
        $blockCatalog = wf_block_catalog();

        return [
            'schema_version'  => HL_SCHEMA_VERSION,
            'frontend_compat' => HL_FRONTEND_COMPAT,
            'site'            => [
                'name'    => $siteName,
                'url'     => $siteUrl,
                'tagline' => $tagline,
                'locale'  => 'zh-CN',
            ],
            'navigation'      => [
                ['label' => '首页',   'href' => '/'],
                ['label' => '文章',   'href' => '/articles'],
                ['label' => '课程',   'href' => '/courses'],
                ['label' => '生态市场', 'href' => '/marketplace'],
            ],
            'theme'           => [
                'active_id' => $themeId,
                'name'      => (string)($theme['name'] ?? $themeId),
                'tokens'    => [
                    'light'  => (array)($theme['light'] ?? []),
                    'dark'   => (array)($theme['dark'] ?? []),
                    'layout' => (array)($theme['layout'] ?? []),
                ],
                'css_vars'  => ThemeSystem::cssFor($themeId),
            ],
            'block_schema'    => [
                'version'      => '2026.1',
                'total_blocks' => count($blockCatalog),
                'types'        => array_keys($blockCatalog),
            ],
            'sync'            => [
                'webhook_events' => ['article.published', 'article.updated', 'page.published', 'offer.updated', 'theme.changed'],
                'sdk_package'    => '@openflow/sdk',
                'starter_kit'    => 'starters/astro-site',
                'endpoints'      => [
                    'site'     => $siteUrl . '/api/v1/headless/site',
                    'content'  => $siteUrl . '/api/v1/headless/content',
                    'pages'    => $siteUrl . '/api/v1/headless/pages',
                    'commerce' => $siteUrl . '/api/v1/headless/commerce',
                    'preview'  => $siteUrl . '/api/v1/headless/preview',
                ],
            ],
            'contract'        => flow_pack_public_manifest(),
        ];
    }

    /**
     * 规范化单篇文章对象
     *
     * @param array<string,mixed> $a
     * @return array<string,mixed>
     */
    function hl_normalize_article(array $a, bool $includeBody = false): array {
        $slug = (string)($a['slug'] ?? ($a['id'] ?? ''));
        $body = (string)($a['content'] ?? ($a['body'] ?? ''));
        $out = [
            'slug'         => $slug,
            'title'        => (string)($a['title'] ?? ''),
            'summary'      => (string)($a['summary'] ?? ($a['excerpt'] ?? mb_substr(strip_tags($body), 0, 160))),
            'category'     => (string)($a['category'] ?? ''),
            'tags'         => array_values(array_filter((array)($a['tags'] ?? []), 'is_string')),
            'author'       => (string)($a['author'] ?? 'OpenFlow'),
            'cover'        => (string)($a['cover'] ?? ($a['image'] ?? '')),
            'status'       => (string)($a['status'] ?? 'published'),
            'published_at' => (string)($a['date'] ?? ($a['published_at'] ?? ($a['created_at'] ?? ''))),
            'updated_at'   => (string)($a['updated_at'] ?? ($a['date'] ?? '')),
            'url'          => '/article/' . rawurlencode($slug),
            'seo'          => [
                'title'       => (string)($a['seo_title'] ?? ($a['title'] ?? '')),
                'description' => (string)($a['seo_desc'] ?? ($a['summary'] ?? '')),
            ],
        ];
        if ($includeBody) {
            $out['body_markdown'] = $body;
            $out['body_html'] = class_exists('Markdown') ? Markdown::toHtml($body) : nl2br(htmlspecialchars($body));
        }
        return $out;
    }

    /**
     * 已发布文章列表（支持 category / tag / q / limit / offset）
     *
     * @param array<string,mixed> $filters
     * @return array<string,mixed>
     */
    function hl_content_list(array $filters = []): array {
        $all = function_exists('get_articles') ? get_articles() : [];
        $allowDraft = !empty($filters['allow_draft']);
        $cat = strtolower(trim((string)($filters['category'] ?? '')));
        $tag = strtolower(trim((string)($filters['tag'] ?? '')));
        $q = strtolower(trim((string)($filters['q'] ?? '')));
        $limit = max(1, min(100, (int)($filters['limit'] ?? 20)));
        $offset = max(0, (int)($filters['offset'] ?? 0));

        $filtered = [];
        foreach ($all as $a) {
            if (!is_array($a)) continue;
            $st = strtolower((string)($a['status'] ?? 'published'));
            if (!$allowDraft && $st !== '' && $st !== 'published') continue;
            if ($cat !== '' && strtolower((string)($a['category'] ?? '')) !== $cat) continue;
            if ($tag !== '') {
                $tags = array_map('strtolower', array_filter((array)($a['tags'] ?? []), 'is_string'));
                if (!in_array($tag, $tags, true)) continue;
            }
            if ($q !== '') {
                $hay = strtolower((string)($a['title'] ?? '') . ' ' . (string)($a['summary'] ?? '') . ' ' . (string)($a['slug'] ?? ''));
                if (!str_contains($hay, $q)) continue;
            }
            $filtered[] = hl_normalize_article($a, false);
        }

        $total = count($filtered);
        $slice = array_slice($filtered, $offset, $limit);
        return [
            'schema_version' => HL_SCHEMA_VERSION,
            'total'          => $total,
            'limit'          => $limit,
            'offset'         => $offset,
            'items'          => array_values($slice),
        ];
    }

    /**
     * 读取单篇文章详情（含 Markdown 与渲染后 HTML）
     *
     * @return array<string,mixed>|null
     */
    function hl_content_get(string $slug, bool $allowDraft = false): ?array {
        $slug = trim($slug);
        if ($slug === '') return null;
        $all = function_exists('get_articles') ? get_articles() : [];
        foreach ($all as $a) {
            if (!is_array($a)) continue;
            if ((string)($a['slug'] ?? ($a['id'] ?? '')) !== $slug) continue;
            $st = strtolower((string)($a['status'] ?? 'published'));
            if (!$allowDraft && $st !== '' && $st !== 'published') return null;
            return hl_normalize_article($a, true);
        }
        return null;
    }

    /**
     * 规范化 WebsFlow 落地页 Block AST JSON（无头前端按块类型直接渲染）
     *
     * @param array<string,mixed> $p
     * @return array<string,mixed>
     */
    function hl_normalize_page(array $p, bool $includeBlocks = true): array {
        $siteUrl = hl_site_url();
        $out = [
            'id'           => (string)($p['id'] ?? ''),
            'slug'         => (string)($p['slug'] ?? ''),
            'title'        => (string)($p['title'] ?? ''),
            'template_id'  => (string)($p['template_id'] ?? ''),
            'status'       => (string)($p['status'] ?? 'draft'),
            'version'      => (int)($p['version'] ?? 1),
            'seo'          => (array)($p['seo'] ?? []),
            'blocks_count' => count((array)($p['blocks'] ?? [])),
            'updated_at'   => (string)($p['updated_at'] ?? ''),
            'embed_js'     => $siteUrl . '/assets/payflow-embed.js',
        ];
        if ($includeBlocks) {
            $out['blocks'] = array_values((array)($p['blocks'] ?? []));
        }
        return $out;
    }

    /**
     * WebsFlow 落地页列表
     *
     * @return array<string,mixed>
     */
    function hl_pages_list(bool $includeDraft = false, int $limit = 50): array {
        $pages = wf_list_pages($limit);
        $items = [];
        foreach ($pages as $p) {
            if (!$includeDraft && ($p['status'] ?? 'draft') !== 'published') continue;
            $items[] = hl_normalize_page($p, false);
        }
        return [
            'schema_version' => HL_SCHEMA_VERSION,
            'total'          => count($items),
            'items'          => $items,
        ];
    }

    /**
     * 单页 WebsFlow Block AST JSON
     *
     * @return array<string,mixed>|null
     */
    function hl_page_get(string $slug, bool $allowDraft = false): ?array {
        $p = wf_get_page(trim($slug));
        if (!$p) return null;
        if (!$allowDraft && ($p['status'] ?? 'draft') !== 'published') return null;
        return hl_normalize_page($p, true);
    }

    /**
     * 商业与 Offer 目录（供无头前端渲染商品卡与内嵌 PayFlow 收银按钮）
     *
     * @return array<string,mixed>
     */
    function hl_commerce_payload(): array {
        $siteUrl = hl_site_url();
        $offers = of_offer_list(['status' => 'active'], 100);
        $cleanOffers = [];
        foreach ($offers as $o) {
            $cleanOffers[] = [
                'id'           => (string)($o['id'] ?? ''),
                'slug'         => (string)($o['slug'] ?? ''),
                'title'        => (string)($o['title'] ?? ''),
                'subtitle'     => (string)($o['subtitle'] ?? ''),
                'category'     => (string)($o['category'] ?? 'digital'),
                'price'        => (float)($o['price'] ?? 0),
                'currency'     => (string)($o['currency'] ?? 'CNY'),
                'billing_mode' => (string)($o['billing_mode'] ?? 'one_time'),
                'billing_days' => (int)($o['billing_days'] ?? 30),
                'entitlements' => (array)($o['entitlements'] ?? []),
                'embed_html'   => '<button data-payflow-buy data-offer="' . htmlspecialchars((string)($o['slug'] ?? ''), ENT_QUOTES) . '">立即购买 ¥' . number_format((float)($o['price'] ?? 0), 2) . '</button>',
            ];
        }

        $coursesRaw = function_exists('json_read') ? (json_read(DATA_DIR . '/courses/index.json') ?? []) : [];
        $courses = [];
        foreach ($coursesRaw as $c) {
            if (!is_array($c)) continue;
            if (($c['status'] ?? 'published') !== 'published') continue;
            $courses[] = [
                'slug'  => (string)($c['slug'] ?? ($c['id'] ?? '')),
                'title' => (string)($c['title'] ?? ''),
                'price' => (float)($c['price'] ?? 0),
                'cover' => (string)($c['cover'] ?? ''),
            ];
        }

        return [
            'schema_version'   => HL_SCHEMA_VERSION,
            'offers'           => $cleanOffers,
            'courses'          => $courses,
            'payflow_embed_js' => $siteUrl . '/assets/payflow-embed.js',
            'checkout_api'     => $siteUrl . '/api/payflow-embed.php',
        ];
    }

    /**
     * 签发带过期时间的 HMAC 草稿预览令牌（用于 Next.js / Astro 无头前端预览未发布内容）
     */
    function hl_sign_preview_token(string $kind, string $slug, int $ttlSeconds = 900): string {
        $kind = in_array($kind, ['article', 'page'], true) ? $kind : 'page';
        $payload = [
            'kind' => $kind,
            'slug' => trim($slug),
            'exp'  => time() + max(60, min(86400, $ttlSeconds)),
        ];
        $b64 = rtrim(strtr(base64_encode((string)json_encode($payload, JSON_UNESCAPED_SLASHES)), '+/', '-_'), '=');
        $sig = hash_hmac('sha256', $b64, hl_secret());
        return $b64 . '.' . substr($sig, 0, 32);
    }

    /**
     * 校验 HMAC 草稿预览令牌
     *
     * @return array{ok:bool,kind?:string,slug?:string,exp?:int,error?:string}
     */
    function hl_verify_preview_token(string $token): array {
        $token = trim($token);
        $parts = explode('.', $token, 2);
        if (count($parts) !== 2 || $parts[0] === '' || $parts[1] === '') {
            return ['ok' => false, 'error' => '预览令牌格式无效'];
        }
        [$b64, $sig] = $parts;
        $expected = substr(hash_hmac('sha256', $b64, hl_secret()), 0, 32);
        if (!hash_equals($expected, $sig)) {
            return ['ok' => false, 'error' => '预览令牌签名校验失败'];
        }
        $pad = strlen($b64) % 4;
        if ($pad > 0) $b64 .= str_repeat('=', 4 - $pad);
        $decoded = json_decode((string)base64_decode(strtr($b64, '-_', '+/'), true), true);
        if (!is_array($decoded) || empty($decoded['slug']) || empty($decoded['kind'])) {
            return ['ok' => false, 'error' => '预览令牌载荷损坏'];
        }
        if ((int)($decoded['exp'] ?? 0) < time()) {
            return ['ok' => false, 'error' => '预览令牌已过期，请重新签发'];
        }
        return [
            'ok'   => true,
            'kind' => (string)$decoded['kind'],
            'slug' => (string)$decoded['slug'],
            'exp'  => (int)$decoded['exp'],
        ];
    }
}
