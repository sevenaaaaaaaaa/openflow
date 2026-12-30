<?php
require_once dirname(__DIR__) . '/lib/AdminInventory.php';
/**
 * 后台导航 —— 唯一数据源（v3，Studio 首置 + 五大核心产品矩阵 + EcoFlow 生态）
 *
 * 顶栏一级导航（固定顺序）：
 *   Studio（默认首置驾驶舱） · 触达 Touch · 洞察 Insight · 个性化 Personalize · 销售 Sales（EcoFlow）
 *
 * 左侧导航彻底去重（不再重复置顶 增长指挥舱 / 今日主线 / 运营总览 / 内容日历 / Studio 模式）：
 *   - Studio   ：超级驾驶舱（内置合并顶栏：超级驾驶舱 · 战役与指挥 · 统一拍板台 · 今日主线 · 经营总览 · ProDeck）+ 编排/AI 底座
 *   - 触达     ：风媒 MFlow（全量内容生产/日历/结构/素材/SEO&GEO/数据进出 + ConFlow 插件） · 魔块 WebsFlow（全量落地页/站点/转化/H5）
 *   - 洞察     ：洞澜 inFlow（内核 CDP：Glance 总览 · 洞察[CDP/分析归因/人群标签/AB] · 自定义报表→ProDeck · 埋点与接入；SEO 环比/情报验证归 MFlow）
 *   - 个性化   ：触级 UserLoop（全量自动化/AI 旅程/Loop 态机/CRO/邮件与全渠道触达 + LinkTo 插件）
 *   - 销售     ：EcoFlow 生态与商业中枢（含 PayFlow 交易 + LearnFlow 学院与活动 + CRM 客户商机 + 生态市场与 AI 自适应插件入驻）
 */

const ADMIN_NAV_ALIAS = [
    // ── Studio 超级驾驶舱 & 编排底座 ──
    'index'            => 'studio',
    'onboarding'       => 'studio',
    'demo-growth'      => 'evolution',
    'health-check'     => 'evolution',
    'provision'        => 'evolution',
    'flow'             => 'flow-workspace',
    'safefix'          => 'evolution',
    'teams'            => 'today',
    'command-goal'      => 'command',
    'command-campaigns' => 'command',
    'command-decisions' => 'command',
    'command-flywheel'  => 'command',
    'command-audience'  => 'command',

    // ── 触达 Touch · 顶级工作台页内 tab / view → 对应导航子项（侧栏定位与「最近打开」名称一致） ──
    'content-hub-mflow'     => 'content-hub',
    'content-hub-articles'  => 'content-library',
    'content-hub-pages'     => 'content-library',
    'content-hub-downloads' => 'content-library',
    'content-hub-podcasts'  => 'content-library',
    'content-hub-calendar'  => 'content-calendar',
    'content-hub-structure' => 'content-structure',
    'content-hub-assets'    => 'dam',
    'content-hub-seo'       => 'seo-center',
    'content-hub-io'        => 'ingest',
    'landing-pages-studio'     => 'landing-pages',
    'landing-pages-templates'  => 'landing-pages',
    'landing-pages-synced'     => 'websflow-h5',
    'landing-pages-conversion' => 'pages',
    'landing-pages-site'       => 'pages',
    'landing-pages-ab'         => 'websflow-ab',
    'landing-pages-aggregate'  => 'pages',
    'landing-pages-config'     => 'landing-pages',

    // ── 触达 Touch · 风媒 MFlow（全量内容/日历/结构/素材/SEO&GEO/数据进出） ──
    'article-edit'     => 'content-library',
    'revisions'        => 'content-library',
    'articles'         => 'content-library',
    'pages-list'       => 'content-library',
    'downloads'        => 'content-library',
    'download-edit'    => 'content-library',
    'podcasts'         => 'content-library',
    'create'           => 'content-calendar',
    'tasks'            => 'content-calendar',
    'product-scout'    => 'content-calendar',
    'trend-radar'      => 'content-calendar',
    'help-center'      => 'content-calendar',
    'publish'          => 'content-calendar',
    'channels'         => 'content-calendar',
    'version-diff'     => 'content-calendar',
    'collaborators'    => 'content-calendar',
    'categories'       => 'content-structure',
    'page-categories'  => 'content-structure',
    'tags'             => 'content-structure',
    'topics'           => 'content-structure',
    'authors'          => 'content-structure',
    'cpt'              => 'content-structure',
    'table-views'      => 'content-structure',
    'content-i18n'     => 'content-structure',
    'community-config' => 'content-structure',
    'featured'         => 'content-hub',
    'promos'           => 'content-hub',
    'ads'              => 'content-hub',
    'ad-campaigns'     => 'content-hub',
    'community-mod'    => 'content-hub',
    'comments'         => 'content-hub',
    'moderation'       => 'content-hub',
    'reports'          => 'inflow-reports',
    'bookmarks'        => 'content-hub',
    'follows'          => 'content-hub',
    'approvals'        => 'content-hub',
    'reviews'          => 'content-hub',
    'review-settings'  => 'content-hub',
    'media'            => 'dam',
    'media-upload'     => 'dam',
    'stock-photos'     => 'dam',
    'data-export'      => 'ingest',
    'export'           => 'ingest',
    'export-all'       => 'ingest',
    'migrate'          => 'ingest',
    'seo'              => 'seo-center',
    'seo-tools'        => 'seo-center',
    'seo-batch'        => 'seo-center',
    'seo-console'      => 'seo-center',
    'redirects'        => 'seo-center',
    'structured-data'  => 'seo-center',
    'structured'       => 'seo-center',
    'bot-insights'     => 'seo-center',
    'image-seo'        => 'seo-center',
    'sentiment'        => 'seo-center',
    'sentiment-report' => 'seo-center',
    'geo'              => 'seo-center',
    'survey'           => 'seo-center',
    'survey-agent'     => 'seo-center',
    'survey-org'       => 'seo-center',
    'survey-stats'     => 'seo-center',
    'nps'              => 'seo-center',

    // ── 触达 Touch · 魔块 WebsFlow（落地页/站点/模块/转化组件/H5） ──
    'landing'            => 'landing-pages',
    'page-builder'       => 'pages',
    'page-editor-config' => 'pages',
    'cluster'            => 'pages',
    'modules'            => 'pages',
    'page-modules'       => 'pages',
    'block-templates'    => 'pages',
    'conversion-goals'   => 'pages',
    'conversion'         => 'pages',

    // ── 洞察 Insight · 洞澜 inFlow（Glance · 洞察[CDP/分析归因/人群标签/AB] · 自定义报表 · 埋点与接入） ──
    'insights-glance'   => 'insights',
    'insights-overview' => 'insights',
    'insights-insight'  => 'analytics',
    'insights-analytics' => 'analytics',
    'insights-cdp'      => 'analytics',
    'insights-abtests'  => 'analytics',
    'insights-audience' => 'analytics',
    'insights-config'   => 'analytics',
    'insights-console'  => 'analytics',
    'insights-reports'  => 'inflow-reports',
    'insights-tracking' => 'tracking',
    'cdp'               => 'analytics',
    'abtests'           => 'analytics',
    'segments'          => 'analytics',
    'event-dictionary'  => 'analytics',
    'frequency-cap'     => 'analytics',
    'ask-data'          => 'insights',
    'profiling'         => 'analytics',
    'profile-detail'    => 'analytics',
    'user-profile'      => 'analytics',
    'ma-platforms'      => 'analytics',
    'realtime'          => 'analytics',
    'path-analysis'     => 'analytics',
    'share-kols'        => 'analytics',
    'report-subscribe'  => 'analytics',
    'attribution'       => 'analytics',
    'attribution-model' => 'analytics',
    'abtests-stats'     => 'analytics',
    'click-tracking'    => 'tracking',
    'scripts'           => 'tracking',
    'data-connector'    => 'tracking',
    'inbound'           => 'tracking',
    'data-sync'         => 'tracking',
    'notion-sync'       => 'tracking',
    'heatmap'           => 'tracking',
    'session-replay'    => 'tracking',
    'funnel-guard'      => 'tracking',
    'audience-live'     => 'analytics',
    'destinations'      => 'analytics',
    'tag-rules'         => 'analytics',

    // ── 个性化 Personalize · 触级 UserLoop（Loop 中心 / 自动化流程 / 触达渠道） ──
    'automation-journey'    => 'automation',
    'automation-loops'      => 'automation',
    'automation-scoring'    => 'automation',
    'automation-approvals'  => 'automation',
    'automation-cro'        => 'automation',
    'automation-identities' => 'automation',
    'automation-ab'         => 'automation',
    'automation-archive'    => 'automation',
    'automation-config'     => 'automation',
    'automation-omnichannel' => 'automation-channels',
    'ops-stats'            => 'automation',
    'ma-sync'              => 'automation',
    'campaigns'            => 'automation',
    'dynamic-content'      => 'automation',
    'email'                => 'automation-channels',
    'newsletter-editor'    => 'automation-channels',
    'email-deliverability' => 'automation-channels',
    'mail-settings'        => 'automation-channels',
    'sms'                  => 'automation-channels',
    'wechat-mp'            => 'automation-channels',
    'forms'                => 'automation-channels',
    'submissions'          => 'automation-channels',
    'qr'                   => 'automation-channels',
    'utm-builder'          => 'automation-channels',
    'wechat-send'          => 'automation-channels',
    'wechat-tags'          => 'automation-channels',
    'wechat-messages'      => 'automation-channels',
    'wecom'                => 'automation-channels',
    'social'               => 'automation-channels',

    // ── 销售与生态 Sales · EcoFlow（PayFlow + LearnFlow + CRM + 生态市场） ──
    'ecoflow-overview'  => 'ecoflow',
    'ecoflow-ecosystem' => 'ecoflow-eco',
    'ecoflow-payflow'   => 'commerce',
    'ecoflow-learnflow' => 'courses',
    'ecoflow-crm'       => 'crm',
    'course-edit'      => 'courses',
    'course-students'  => 'courses',
    'customer-detail'  => 'crm',
    'crm-lead-detail'  => 'crm',
    'refunds'          => 'commerce',
    'catalog'          => 'commerce',
    'coupons'          => 'commerce',
    'shop-settings'    => 'commerce',
    'payment-settings' => 'commerce',
    'subscription'     => 'commerce',
    'commission'       => 'commerce',
    'api-affiliate'    => 'commerce',
    'orders'           => 'commerce',
    'mall'             => 'commerce',
    'membership'       => 'commerce',
    'distribution'     => 'commerce',
    'ecom-reports'     => 'commerce',
    'developers'       => 'marketplace',
    'pets'             => 'marketplace',
    'dev-docs'         => 'marketplace',

    // ── 系统设置（顶栏齿轮面板） ──
    'languages'       => 'settings',
    'storage'         => 'devops',
    'activity'        => 'audit-log',
    'page-usage'      => 'audit-log',
    'footer-links'    => 'site-builder',
    'debug'           => 'devops',
    'plugin-page'     => 'plugins',

    // ── 已原生融合的家族引擎（旧 /plugin-admin/* 直达也高亮对应原生工作台） ──
    'plugin-mflow-geo'         => 'content-hub',
    'plugin-websflow-builder'  => 'landing-pages',
    'plugin-insight-flow'      => 'insights',
    'plugin-userloop-engine'   => 'automation',
    'plugin-payflow-commerce'  => 'commerce',
    'plugin-learnflow-academy' => 'courses',
    'plugin-conflow-bridge'    => 'ingest',
    'plugin-connector-linkto'  => 'automation-channels',
];

/**
 * 六大已融合家族引擎 → 对应原生 TIPS/EcoFlow 日常工作台唯一真源
 *
 * @return array<string,array{url:string,label:string,area:string}>
 */
function admin_nav_merged_workbenches(): array {
    return [
        'mflow-geo'         => ['url' => '/content-hub?tab=mflow',         'label' => '风媒 MFlow · 内容中心',       'area' => '触达 Touch'],
        'websflow-builder'  => ['url' => '/landing-pages',                 'label' => '魔块 WebsFlow · 落地页工场',  'area' => '触达 Touch'],
        'insight-flow'      => ['url' => '/insights?tab=glance',           'label' => '洞澜 inFlow · Glance',      'area' => '洞察 Insight'],
        'userloop-engine'   => ['url' => '/automation',                    'label' => '触级 UserLoop · 增长 Loop 中心', 'area' => '个性化 Personalize'],
        'payflow-commerce'  => ['url' => '/commerce?tab=finance',          'label' => '芭乐 Pay · PayFlow 交易',     'area' => '销售 EcoFlow'],
        'learnflow-academy' => ['url' => '/manage-courses?tab=enrollments','label' => '林下学院 · LearnFlow',        'area' => '销售 EcoFlow'],
    ];
}

function admin_nav_icons(): array {
    return [
        'home'    => '<rect x="3" y="3" width="7" height="7" rx="1"/><rect x="14" y="3" width="7" height="7" rx="1"/><rect x="3" y="14" width="7" height="7" rx="1"/><rect x="14" y="14" width="7" height="7" rx="1"/>',
        'gauge'   => '<path d="M22 7 13.5 15.5 8.5 10.5 2 17"/><path d="M16 7h6v6"/>',
        'cal'     => '<rect x="3" y="4" width="18" height="18" rx="2"/><path d="M16 2v4M8 2v4M3 10h18"/><path d="m9 16 2 2 4-4"/>',
        'eve'     => '<path d="M12 3v3M12 18v3M4.2 4.2l2.1 2.1M17.7 17.7l2.1 2.1M3 12h3M18 12h3M4.2 19.8l2.1-2.1M17.7 6.3l2.1-2.1"/><circle cx="12" cy="12" r="4"/>',
        'touch'   => '<path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/>',
        'insight' => '<path d="M22 7 13.5 15.5 8.5 10.5 2 17"/><path d="M16 7h6v6"/>',
        'person'  => '<circle cx="12" cy="12" r="9"/><circle cx="12" cy="12" r="5"/><circle cx="12" cy="12" r="1.4" fill="currentColor"/>',
        'sales'   => '<path d="M6 2 3 6v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2V6l-3-4z"/><path d="M3 6h18"/><path d="M16 10a4 4 0 0 1-8 0"/>',
        'ai'      => '<path d="m12 3 1.8 4.9L18.7 9.7l-4.9 1.8L12 16.4l-1.8-4.9L5.3 9.7l4.9-1.8L12 3Z"/><path d="M18.5 15.5l.9 2.1 2.1.9-2.1.9-.9 2.1-.9-2.1-2.1-.9 2.1-.9.9-2.1Z"/>',
        'gear'    => '<circle cx="12" cy="12" r="3"/><path d="M12 2v3M12 19v3M2 12h3M19 12h3M4.9 4.9l2.1 2.1M17.7 17.7l2.1 2.1M4.9 19.1 7 17M17 7l2.1-2.1"/>',
    ];
}

/**
 * 左侧置顶区已清零（v3 减法重塑）：
 * 原 增长指挥舱 / 今日主线 / 运营总览 / Studio 模式 全部整合进 Studio 内部顶部导航；
 * 原 内容日历 收归 触达 · 风媒 MFlow 内部。保留空数组返回以兼容契约调用方。
 */
function admin_nav_pinned(): array {
    return [];
}

function admin_nav_allowed($perm): bool {
    if ($perm === null || $perm === '') return true;
    foreach ((array)$perm as $p) if (has_perm($p)) return true;
    return false;
}

function admin_nav_tree(): array {
    static $tree = null;
    if ($tree !== null) return $tree;
    $tree = admin_nav_build(true);
    if (function_exists('edition_overlay_nav')) {
        $tree = edition_overlay_nav($tree);
    }
    return $tree;
}

/**
 * 构建导航树：Studio 首置 + TIPS 四力全量产品整合 + 系统区（顶栏齿轮面板）。
 */
function admin_nav_build(bool $includeSystem): array {
    $I = admin_nav_icons();
    $all = [
        // ════════ 0. Studio（默认首置入口 · 超级驾驶舱与编排中枢） ════════
        ['id' => 'studio', 'label' => 'Studio 驾驶舱', 'short' => 'Studio', 'icon' => $I['ai'], 'desc' => '超级驾驶舱 · 目标战役 · 统一拍板 · 今日主线 · 编排底座', 'groups' => [
            ['label' => '驾驶舱 · Cockpit', 'items' => [
                ['label' => '超级驾驶舱', 'hint' => '今日主线 · 目标指挥 · 经营总览 · 编排入口', 'subs' => [
                    ['id' => 'studio',            'label' => '🚀 超级驾驶舱',   'href' => '/studio', 'perm' => ['studio', 'settings']],
                    ['id' => 'command',           'label' => '🎯 战役与指挥',   'href' => '/command'],
                    ['id' => 'today',             'label' => '📋 今日主线',     'href' => '/today'],
                    ['id' => 'dashboard',         'label' => '📊 经营总览',     'href' => '/dashboard', 'perm' => ['dashboard', 'settings']],
                    ['id' => 'prodeck',           'label' => '📐 ProDeck 项目', 'href' => '/prodeck', 'perm' => 'prodeck'],
                ]],
            ]],
            ['label' => '编排与 AI 底座', 'items' => [
                ['label' => '流程与编排底座', 'hint' => '画布 · Flow · Loop · 增长大脑 · 体检', 'subs' => [
                    ['id' => 'canvas',           'label' => '画布编排',     'href' => '/canvas',           'perm' => ['canvas', 'settings']],
                    ['id' => 'flow-workspace',   'label' => 'Flow 工作台',  'href' => '/flow-workspace',   'perm' => ['flow', 'canvas', 'settings']],
                    ['id' => 'loop-workspace',   'label' => 'Loop 工作台',  'href' => '/loop-workspace',   'perm' => 'dashboard'],
                    ['id' => 'brain',            'label' => '增长大脑',     'href' => '/brain',            'perm' => 'brain'],
                    ['id' => 'driver',           'label' => '规则增长引擎', 'href' => '/driver',           'perm' => 'flow'],
                    ['id' => 'evolution',        'label' => '系统体检',     'href' => '/evolution',        'perm' => ['evolution', 'settings']],
                    ['id' => 'action-approvals', 'label' => '行动审批审计', 'href' => '/action-approvals', 'perm' => 'brain'],
                    ['id' => 'workspace',        'label' => '工作台脉搏',   'href' => '/workspace'],
                ]],
                ['label' => 'AI 与数字员工', 'hint' => 'Agent 运行时 · AI 岗位 · 模型 · 知识库', 'subs' => [
                    ['id' => 'agent',          'label' => 'Agent 运行时', 'href' => '/agent',          'perm' => ['studio', 'settings']],
                    ['id' => 'agent-posts',    'label' => 'AI 岗位',      'href' => '/agent-posts',    'perm' => ['studio', 'settings']],
                    ['id' => 'ai-config',      'label' => '模型与 AI',    'href' => '/ai-config',      'perm' => ['ai-config', 'settings']],
                    ['id' => 'ai-usage',       'label' => 'AI 用量',      'href' => '/ai-usage',       'perm' => ['ai-config', 'settings']],
                    ['id' => 'knowledge',      'label' => '知识库',       'href' => '/knowledge',      'perm' => ['knowledge', 'settings']],
                    ['id' => 'decision-trace', 'label' => '决策轨道',     'href' => '/decision-trace', 'perm' => 'brain'],
                ]],
            ]],
        ]],

        // ════════ 1. 触达 Touch（仅保留 2 大旗舰引擎：风媒 MFlow + 魔块 WebsFlow） ════════
        ['id' => 'touch', 'label' => '触达 Touch', 'short' => '触达', 'icon' => $I['touch'], 'desc' => '风媒 MFlow（全量内容产线） · 魔块 WebsFlow（全量落地页与转化）', 'groups' => [
            ['label' => '触达引擎 · Touch', 'items' => [
                ['label' => '风媒 MFlow', 'hint' => '内容生产 · 日历 · 结构 · 素材库 · SEO/GEO · 数据进出 · ConFlow', 'subs' => [
                    ['id' => 'content-hub',       'label' => '生产看板 · MFlow',   'href' => '/content-hub?tab=mflow',     'perm' => ['content-hub', 'pages', 'articles']],
                    ['id' => 'content-library',   'label' => '内容库',             'href' => '/content-hub?tab=articles',  'perm' => ['content-hub', 'articles']],
                    ['id' => 'content-calendar',  'label' => '内容日历与创作',      'href' => '/content-hub?tab=calendar',  'perm' => ['content-hub', 'tasks']],
                    ['id' => 'content-structure', 'label' => '结构与多语言',        'href' => '/content-hub?tab=structure', 'perm' => ['content-hub', 'community-config', 'articles']],
                    ['id' => 'dam',               'label' => '素材库 DAM',         'href' => '/content-hub?tab=assets',    'perm' => ['content-hub', 'dam', 'media']],
                    ['id' => 'seo-center',        'label' => 'SEO 与 GEO',         'href' => '/content-hub?tab=seo',       'perm' => ['content-hub', 'seo', 'seo-tools', 'redirects']],
                    ['id' => 'ingest',            'label' => '数据进出 · ConFlow', 'href' => '/content-hub?tab=io',        'perm' => ['content-hub', 'ingest']],
                ]],
                ['label' => '魔块 WebsFlow', 'hint' => '落地页工场 · 站点与转化 · H5 · A/B', 'subs' => [
                    ['id' => 'landing-pages', 'label' => '魔块工场 · WebsFlow', 'href' => '/landing-pages?tab=studio', 'perm' => ['landing', 'conversion']],
                    ['id' => 'websflow-h5',   'label' => '落地页与 H5',         'href' => '/landing-pages?tab=synced', 'perm' => ['landing', 'conversion']],
                    ['id' => 'pages',         'label' => '站点与转化',           'href' => '/landing-pages?tab=site',   'perm' => ['pages', 'landing', 'conversion']],
                    ['id' => 'websflow-ab',   'label' => 'A/B 与聚合页',        'href' => '/landing-pages?tab=ab',     'perm' => ['landing', 'conversion']],
                ]],
            ]],
        ]],

        // ════════ 2. 洞察 Insight（洞澜 inFlow 全量整合呈现） ════════
        ['id' => 'insight', 'label' => '洞察 Insight', 'short' => '洞察', 'icon' => $I['insight'], 'desc' => '洞澜 inFlow（内核 CDP）：Glance · 洞察（CDP/分析归因/人群标签/A/B）· 自定义报表 · 埋点与接入', 'groups' => [
            ['label' => '洞察引擎 · inFlow', 'items' => [
                ['label' => '洞澜 inFlow', 'hint' => 'Glance · 洞察（CDP/归因/人群/A/B）· 自定义报表 · 埋点', 'subs' => [
                    ['id' => 'insights',       'label' => 'Glance',     'href' => '/insights?tab=glance',   'perm' => 'insights'],
                    ['id' => 'analytics',      'label' => '洞察',       'href' => '/insights?tab=insight',  'perm' => ['analytics', 'cdp', 'segments', 'abtests']],
                    ['id' => 'inflow-reports', 'label' => '自定义报表', 'href' => '/insights?tab=reports',  'perm' => 'analytics'],
                    ['id' => 'tracking',       'label' => '埋点与接入', 'href' => '/insights?tab=tracking', 'perm' => 'tracking'],
                ]],
            ]],
        ]],

        // ════════ 3. 个性化 Personalize（触级 UserLoop：Loop 中心 · 自动化流程 · 触达渠道） ════════
        ['id' => 'personalize', 'label' => '个性化 Personalize', 'short' => '个性化', 'icon' => $I['person'], 'desc' => '触级 UserLoop：洞察自动汇总 → 快速建增长 Loop → 自动化流程与全渠道触达', 'groups' => [
            ['label' => '个性化引擎 · UserLoop', 'items' => [
                ['label' => '触级 UserLoop', 'hint' => 'Loop 中心 · 自动化流程 · 触达渠道', 'subs' => [
                    ['id' => 'automation',          'label' => 'Loop 中心',   'href' => '/automation',              'perm' => 'automation'],
                    ['id' => 'automation-flows',    'label' => '自动化流程',  'href' => '/automation?tab=flows',    'perm' => 'automation'],
                    ['id' => 'automation-channels', 'label' => '触达渠道',    'href' => '/automation?tab=channels', 'perm' => ['automation', 'email', 'wechat-mp', 'forms', 'social']],
                ]],
            ]],
        ]],

        // ════════ 4. 销售 Sales（EcoFlow 生态商业中枢 = PayFlow + LearnFlow + CRM + 生态市场与 AI 插件入驻） ════════
        ['id' => 'sales', 'label' => '销售与生态 EcoFlow', 'short' => '销售', 'icon' => $I['sales'], 'desc' => 'EcoFlow：PayFlow 交易 · LearnFlow 学院活动 · CRM 商机 · 生态市场与 AI 插件入驻', 'groups' => [
            ['label' => 'EcoFlow 生态与商业', 'items' => [
                ['label' => 'EcoFlow 生态中枢', 'hint' => '商业总览 · TIPS 插件生态 · AI 自适应上架 · 生态市场', 'subs' => [
                    ['id' => 'ecoflow',      'label' => '🌐 EcoFlow 总览',     'href' => '/ecoflow?tab=overview',    'perm' => ['ecoflow', 'commerce', 'marketplace', 'crm', 'courses', 'plugins', 'events', 'live', 'consultation', 'leads', 'quotes', 'shop-settings', 'navigation', 'settings']],
                    ['id' => 'ecoflow-eco',  'label' => '🧩 插件生态 & AI 入驻', 'href' => '/ecoflow?tab=ecosystem',   'perm' => ['ecoflow', 'plugins', 'settings']],
                    ['id' => 'marketplace',  'label' => '🏪 生态市场',          'href' => '/manage-marketplace', 'perm' => 'marketplace'],
                    ['id' => 'ecosystem',    'label' => '🤖 生态适配审核',      'href' => '/ecosystem',          'perm' => ['plugins', 'ecoflow', 'settings']],
                    ['id' => 'platform-ops', 'label' => '🏛️ 平台运营',          'href' => '/platform-ops',       'perm' => 'commerce'],
                ]],
                ['label' => '芭乐 Pay · PayFlow', 'hint' => '统一交易中心：财务 · 订单退款 · 商城 · 会员 · 分销 · 报表', 'subs' => [
                    ['id' => 'commerce',     'label' => '统一交易中心', 'href' => '/commerce',     'perm' => ['commerce', 'settings']],
                ]],
                ['label' => '林下学院 · LearnFlow', 'hint' => '课程 · 训练营 · 学籍 · 活动 · 直播 · 1v1 咨询', 'subs' => [
                    ['id' => 'courses',      'label' => '林下学院 LearnFlow', 'href' => '/manage-courses',      'perm' => 'courses'],
                    ['id' => 'events',       'label' => '活动管理',           'href' => '/manage-events',       'perm' => 'events'],
                    ['id' => 'live',         'label' => '直播中心',           'href' => '/manage-live',         'perm' => 'live'],
                    ['id' => 'consultation', 'label' => '1v1 咨询',           'href' => '/manage-consultation', 'perm' => 'consultation'],
                    ['id' => 'navigation',   'label' => '增长导航',           'href' => '/manage-navigation',   'perm' => 'navigation'],
                ]],
                ['label' => 'CRM 客户与商机', 'hint' => '线索公海 · 企业客户 · 客户 360° · 收款链接 · 激活码', 'subs' => [
                    ['id' => 'crm',        'label' => 'CRM 线索',   'href' => '/crm',        'perm' => 'crm'],
                    ['id' => 'orgs',       'label' => '企业客户',   'href' => '/orgs',       'perm' => 'crm'],
                    ['id' => 'person',     'label' => '客户 360°',  'href' => '/person',     'perm' => 'crm'],
                    ['id' => 'quotes',     'label' => '收款链接',   'href' => '/quotes',     'perm' => 'quotes'],
                    ['id' => 'activation', 'label' => '激活码',     'href' => '/activation', 'perm' => 'shop-settings'],
                ]],
            ]],
        ]],

        // ════════ 5. 系统设置（仅在顶栏齿轮面板展开） ════════
        ['id' => 'system', 'label' => '系统', 'short' => '系统', 'icon' => $I['gear'], 'desc' => '设置 · 用户 · 运维', 'groups' => [
            ['label' => '站点与安全', 'items' => [
                ['id' => 'settings',         'label' => '系统设置',       'perm' => 'settings'],
                ['id' => 'project-profiles', 'label' => '项目档案',       'perm' => 'settings', 'hint' => '多项目完全隔离配置与文档'],
                ['id' => 'site-builder',     'label' => '站点结构',       'perm' => 'site-builder'],
                ['id' => 'nav-editor',       'label' => '顶栏导航',       'perm' => 'site-builder'],
                ['id' => 'themes',           'label' => '主题',           'perm' => 'themes'],
                ['id' => 'plugins',          'label' => '插件中心',       'perm' => 'plugins'],
                ['id' => 'flow-family',      'label' => 'Flow 家族与定制版', 'perm' => 'plugins'],
                ['id' => 'launch-center',    'label' => '公测与落地中心', 'perm' => 'settings', 'hint' => '5 类人群包 · 邀请开通 · 双环境体检 · 激活漏斗周报'],
                ['id' => 'users',            'label' => '后台用户',       'perm' => 'users'],
                ['id' => 'roles',            'label' => '角色与权限',     'perm' => 'users'],
                ['id' => 'security',         'label' => '账号安全（2FA）', 'perm' => ['security', 'themes', 'plugins', 'users', 'settings']],
                ['id' => 'api-permissions',  'label' => 'API 权限矩阵',   'perm' => 'security'],
            ]],
            ['label' => '接口与集成', 'items' => [
                ['id' => 'connections',     'label' => '连接',           'perm' => 'settings'],
                ['id' => 'matrix',          'label' => '矩阵互通',       'perm' => 'settings', 'hint' => '兄弟产品账号互通'],
                ['id' => 'api-keys',        'label' => 'API Key',        'perm' => 'settings'],
                ['id' => 'webhooks',        'label' => 'Webhook',        'perm' => 'settings'],
                ['id' => 'api-docs',        'label' => 'API 文档',       'perm' => 'settings'],
                ['id' => 'api-batch',       'label' => '批量接口',       'perm' => 'articles'],
                ['id' => 'notify-channels', 'label' => '通知渠道',       'perm' => 'notify-channels'],
                ['id' => 'messages',        'label' => '站内信',         'perm' => 'messages'],
                ['id' => 'inbox',           'label' => '统一收件箱',     'perm' => 'messages'],
                ['id' => 'consent',         'label' => '同意与数据保留', 'perm' => 'settings'],
                ['id' => 'audit-log',       'label' => '审计日志',       'perm' => 'settings'],
            ]],
            ['label' => '运维', 'items' => [
                ['id' => 'devops',       'label' => '运维工具', 'perm' => 'settings'],
                ['id' => 'backup',       'label' => '备份',     'perm' => 'settings'],
                ['id' => 'cloudflare',   'label' => 'Cloudflare', 'perm' => 'settings'],
                ['id' => 'sdk-versions', 'label' => 'SDK 版本', 'perm' => 'settings'],
            ]],
        ]],
    ];

    $tree = [];
    foreach ($all as $area) {
        if (!$includeSystem && $area['id'] === 'system') continue;
        $groups = [];
        foreach ($area['groups'] as $g) {
            $items = [];
            foreach ($g['items'] as $it) {
                if (isset($it['subs'])) {
                    $subs = [];
                    foreach ($it['subs'] as $s) {
                        if (!admin_nav_allowed($s['perm'] ?? null)) continue;
                        $s['href'] = $s['href'] ?? admin_route_for((string)$s['id']);
                        $subs[] = $s;
                    }
                    if (!$subs) continue;
                    $it['subs'] = $subs;
                    $it['id']   = $subs[0]['id'];
                    $it['href'] = $subs[0]['href'];
                } else {
                    if (!admin_nav_allowed($it['perm'])) continue;
                    $it['href'] = admin_route_for((string)$it['id']);
                    $it['subs'] = [];
                }
                $items[] = $it;
            }
            if ($items) { $g['items'] = $items; $groups[] = $g; }
        }
        if ($groups) { $area['groups'] = $groups; $tree[] = $area; }
    }
    return $tree;
}

/** 系统区导航（顶栏齿轮面板数据源） */
function admin_nav_system_area(): array {
    foreach (admin_nav_build(true) as $a) if (($a['id'] ?? '') === 'system') return $a;
    return ['id' => 'system', 'label' => '系统', 'groups' => []];
}

/** 当前页 id（含别名 / 簇内兄弟页）→ 所在区、条目、簇内位置 */
function admin_nav_locate(string $current, string $script = ''): array {
    $tree = admin_nav_tree();
    $miss = ['area' => 'studio', 'item' => null, 'sub' => null, 'pinned' => false, 'label' => '', 'areaLabel' => 'Studio 驾驶舱', 'subs' => [], 'clusterLabel' => ''];
    $find = function (string $id) use ($tree): ?array {
        if ($id === '') return null;
        if (isset(ADMIN_NAV_ALIAS[$id])) $id = ADMIN_NAV_ALIAS[$id];
        foreach ($tree as $area) foreach ($area['groups'] as $g) foreach ($g['items'] as $it) {
            if ($it['id'] === $id) {
                return [
                    'area'         => $area['id'],
                    'item'         => $it['id'],
                    'sub'          => $id,
                    'pinned'       => false,
                    'label'        => $it['subs'] ? ($it['subs'][0]['label'] ?? $it['label']) : $it['label'],
                    'areaLabel'    => $area['label'],
                    'subs'         => $it['subs'],
                    'clusterLabel' => $it['label'],
                ];
            }
            foreach ($it['subs'] as $s) if ($s['id'] === $id) {
                return [
                    'area'         => $area['id'],
                    'item'         => $it['id'],
                    'sub'          => $id,
                    'pinned'       => false,
                    'label'        => $s['label'],
                    'areaLabel'    => $area['label'],
                    'subs'         => $it['subs'],
                    'clusterLabel' => $it['label'],
                ];
            }
        }
        return null;
    };

    if ($script === '') $script = basename((string)($_SERVER['SCRIPT_FILENAME'] ?? ''), '.php');
    // 顶级工作台的页内切换参数不完全统一（多数 ?tab=，WebsFlow 历史 ?view=/?sub=）：
    // 定位时一并读取，保证侧栏定位 / 「最近打开」名称与当前页内页签一致。
    $rawTab = $_GET['tab'] ?? '';
    if ($rawTab === '' && $script === 'landing-pages') $rawTab = $_GET['view'] ?? $_GET['sub'] ?? '';
    $tab = preg_replace('/[^a-z0-9_-]/i', '', (string)$rawTab);
    if ($script === 'plugin-page' && str_starts_with($current, 'plugin-') && ($hit = $find($current))) return $hit;
    if ($script !== '') {
        if ($tab !== '' && ($hit = $find($script . '-' . $tab))) return $hit;
        if ($hit = $find($script)) return $hit;
    }
    if ($hit = $find($current)) return $hit;
    return $miss;
}

/**
 * 当前簇的内部顶部导航条（of-ctabs）。
 * - 统一多页签主工作台本身已渲染自带主标签栏（content-hub / landing-pages / insights / automation / ecoflow），
 *   跳过重复渲染，避免出现“双层顶部导航”；
 * - Studio 驾驶舱（studio / command / today / dashboard / prodeck）与各专项子页统一注入简洁单层顶部导航。
 */
function admin_nav_cluster_bar(string $current = '', string $script = ''): string {
    if (!function_exists('has_perm')) return '';
    if ($script === '') $script = basename((string)($_SERVER['SCRIPT_FILENAME'] ?? ''), '.php');
    // 五大产品主工作台自带页内完整域标签，避免出现双层顶栏
    if (in_array($script, ['content-hub', 'landing-pages', 'insights', 'automation', 'ecoflow'], true)) {
        return '';
    }
    $loc = admin_nav_locate($current, $script);
    if (count($loc['subs']) < 2) return '';
    $h = '<nav class="of-ctabs" aria-label="' . htmlspecialchars(__a($loc['clusterLabel'])) . ' 内的功能">';
    $dup = false;
    foreach ($loc['subs'] as $s) if (($s['label'] ?? '') === $loc['clusterLabel']) $dup = true;
    if (!$dup) $h .= '<span class="of-ctabs-h">' . htmlspecialchars(__a($loc['clusterLabel'])) . '</span>';
    foreach ($loc['subs'] as $s) {
        $on = $s['id'] === $loc['sub'];
        $h .= '<a class="of-ctab' . ($on ? ' on' : '') . '" href="' . htmlspecialchars($s['href']) . '"'
            . ($on ? ' aria-current="page"' : '') . '>' . htmlspecialchars(__a($s['label'])) . '</a>';
    }
    return $h . '</nav>';
}

/**
 * 统一收口提示条：
 * 明确标注当前页为「专项视图 / 历史兼容工具」，把日常主入口收口至目标工作台，
 * 不删历史路由、不破契约，同时消除多头入口困惑。
 */
function admin_canonical_notice(
    string $badge,
    string $desc,
    string $targetUrl,
    string $targetLabel,
    string $secondaryUrl = '',
    string $secondaryLabel = ''
): string {
    $sec = ($secondaryUrl !== '' && $secondaryLabel !== '')
        ? '<a class="btn btn-ghost btn-sm" href="' . htmlspecialchars($secondaryUrl) . '">' . htmlspecialchars($secondaryLabel) . '</a>'
        : '';
    return '<div class="of-canonical-banner" style="display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;padding:10px 14px;margin-bottom:14px;border-radius:12px;border:1px solid color-mix(in oklch,var(--accent) 28%,var(--border));background:color-mix(in oklch,var(--accent) 6%,var(--surface))">'
        . '<div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;flex:1;min-width:220px">'
        . '<span class="badge" style="background:color-mix(in oklch,var(--accent) 16%,transparent);color:var(--accent);font-weight:700">' . htmlspecialchars($badge) . '</span>'
        . '<span class="text-sm text-muted">' . htmlspecialchars($desc) . '</span>'
        . '</div>'
        . '<div style="display:flex;gap:6px;flex-wrap:wrap;align-items:center">'
        . $sec
        . '<a class="btn btn-primary btn-sm" href="' . htmlspecialchars($targetUrl) . '">' . htmlspecialchars($targetLabel) . ' →</a>'
        . '</div></div>';
}

/** 渲染极简侧栏：当前区的核心产品入口（1–4 项）+ 可选「全引擎速览」切换 */
function admin_nav_render(string $current, string $script = ''): void {
    $tree = admin_nav_tree();
    $loc = admin_nav_locate($current, $script);
    if (($loc['area'] ?? '') === 'system') {
        $loc['area'] = 'studio';
        $loc['areaLabel'] = '系统 · 顶栏齿轮管理';
    }
    ?>
<nav class="sidebar" id="sidebar" aria-label="后台导航" data-area="<?=htmlspecialchars($loc['area'])?>">
  <div class="sb-panels">
    <div class="sb-area-title" id="sbAreaTitle" style="display:flex;align-items:center;justify-content:space-between;gap:6px;flex-wrap:wrap">
      <span id="sbAreaName"><?=htmlspecialchars(__a(($loc['areaLabel'] ?? '') ?: 'Studio 驾驶舱'))?></span>
      <div id="sbModeBar" style="display:inline-flex;gap:2px;background:var(--surface-2);border:1px solid var(--border);border-radius:99px;padding:2px" role="group" aria-label="侧栏视图切换">
        <button type="button" data-mode="area" title="当前分区精简视图（默认）" style="border:0;background:transparent;color:var(--text-2);font-size:10.5px;padding:2px 7px;border-radius:99px;cursor:pointer;font-weight:600">当前区</button>
        <button type="button" id="sbFocusToggle" data-mode="matrix" title="Studio + 五大引擎全景速览" style="border:0;background:transparent;color:var(--text-2);font-size:10.5px;padding:2px 7px;border-radius:99px;cursor:pointer;font-weight:600">全引擎</button>
      </div>
    </div>

    <div id="sbMatrixBox" style="display:none;margin-bottom:10px" data-current="<?=htmlspecialchars($current)?>">
      <div class="sb-group">Studio + TIPS 五大引擎</div>
      <?php foreach ([
          ['id' => 'studio',        'href' => '/studio',        'label' => '🚀 OpenFlow Studio', 'hint' => '默认驾驶舱 · 指挥 · 拍板 · 主线', 'perm' => ['studio', 'settings']],
          ['id' => 'content-hub',   'href' => '/content-hub',   'label' => '✍️ 风媒 MFlow',       'hint' => '触达 · 全量内容/日历/SEO/ConFlow', 'perm' => ['content-hub', 'pages', 'articles', 'tasks', 'community-config', 'dam', 'media', 'seo', 'seo-tools', 'redirects', 'ingest', 'downloads', 'podcasts', 'settings']],
          ['id' => 'landing-pages', 'href' => '/landing-pages', 'label' => '🧱 魔块 WebsFlow',    'hint' => '触达 · 落地页/转化组件/H5', 'perm' => ['landing', 'conversion', 'pages']],
          ['id' => 'insights',      'href' => '/insights',      'label' => '📡 洞澜 inFlow',      'hint' => '洞察 · Glance/CDP/归因/报表', 'perm' => ['insights', 'analytics', 'cdp', 'segments', 'abtests', 'tracking', 'settings']],
          ['id' => 'automation',    'href' => '/automation',    'label' => '🔄 触级 UserLoop',    'hint' => '个性化 · 旅程/自动化/LinkTo 触达', 'perm' => ['automation', 'email', 'wechat-mp', 'forms', 'social', 'settings']],
          ['id' => 'ecoflow',       'href' => '/ecoflow',       'label' => '🌐 生态 EcoFlow',     'hint' => '销售 · PayFlow/LearnFlow/CRM/市场', 'perm' => ['ecoflow', 'commerce', 'marketplace', 'crm', 'courses', 'plugins', 'events', 'live', 'consultation', 'leads', 'quotes', 'shop-settings', 'navigation', 'settings']],
      ] as $__mi):
          if (!admin_nav_allowed($__mi['perm'])) continue;
          $mAct = ($loc['item'] === $__mi['id']);
      ?>
      <a href="<?=htmlspecialchars($__mi['href'])?>" class="sb-link<?=$mAct ? ' active' : ''?>"><span><?=htmlspecialchars($__mi['label'])?></span><small><?=htmlspecialchars($__mi['hint'])?></small></a>
      <?php endforeach; ?>
      <div style="margin-top:8px;padding:6px 8px;border-radius:8px;background:var(--surface-2);font-size:11px;color:var(--text-2);display:flex;justify-content:space-between;align-items:center">
        <span>按 ⌘K 直达任意子模块</span>
        <button type="button" onclick="window.__ofSetWorkMode&&window.__ofSetWorkMode('area')" style="border:0;background:none;color:var(--accent);font-size:11px;cursor:pointer;padding:0;font-weight:600">回当前区</button>
      </div>
    </div>

    <script>
    (function(){
      var bar=document.getElementById('sbModeBar'),matrixBox=document.getElementById('sbMatrixBox'),sb=document.getElementById('sidebar');
      if(!bar||!matrixBox||!sb)return;
      function getStored(){
        var m=localStorage.getItem('of_sb_view');
        return (m==='matrix'||m==='area')?m:'area';
      }
      function apply(mode){
        var showMatrix=(mode==='matrix');
        matrixBox.style.display=showMatrix?'block':'none';
        sb.querySelectorAll('.sb-panel,.sb-panel-h,.sb-recent').forEach(function(n){n.style.display=showMatrix?'none':'';});
        bar.querySelectorAll('button[data-mode]').forEach(function(b){
          var on=b.getAttribute('data-mode')===mode;
          b.style.background=on?'var(--accent)':'transparent';
          b.style.color=on?'var(--on-accent,#fff)':'var(--text-2)';
        });
      }
      window.__ofSetWorkMode=function(mode){
        var m=(mode==='matrix')?'matrix':'area';
        try{localStorage.setItem('of_sb_view',m);}catch(e){}
        apply(m);
      };
      apply(getStored());
      bar.querySelectorAll('button[data-mode]').forEach(function(b){
        b.addEventListener('click',function(){ window.__ofSetWorkMode(b.getAttribute('data-mode')||'area'); });
      });
    })();
    </script>

    <?php foreach ($tree as $area): if (($area['id'] ?? '') === 'system') continue; $on = $area['id'] === $loc['area']; ?>
    <div class="sb-panel<?=$on ? ' on' : ''?>" data-area="<?=$area['id']?>" role="tabpanel">
      <?php foreach ($area['groups'] as $g): ?>
      <?php if ($g['label'] !== ''): ?><div class="sb-group"><?=htmlspecialchars(__a($g['label']))?></div><?php endif; ?>
      <?php foreach ($g['items'] as $it): $act = $on && $it['id'] === $loc['item']; ?>
      <a href="<?=htmlspecialchars($it['href'])?>" class="sb-link<?=$act ? ' active' : ''?>" data-nav="<?=htmlspecialchars($it['id'])?>"<?=$act ? ' aria-current="page"' : ''?>><span><?=htmlspecialchars(__a($it['label']))?><?php if (count($it['subs']) > 1): ?><i class="sb-n"><?=count($it['subs'])?></i><?php endif; ?></span><?php if (!empty($it['hint'])): ?><small><?=htmlspecialchars(__a($it['hint']))?></small><?php endif; ?></a>
      <?php endforeach; endforeach; ?>
      <?php
      $__areaPlugs = (class_exists('PluginSystem') && method_exists('PluginSystem', 'get_admin_menus_for_area'))
          ? array_values(array_filter(
              PluginSystem::get_admin_menus_for_area((string)$area['id']),
              static fn(array $m): bool => empty($m['merged_into'])
          ))
          : [];
      if ($__areaPlugs): ?>
      <div class="sb-group"><?=htmlspecialchars(__a('生态插件'))?></div>
      <?php foreach ($__areaPlugs as $__ap): $apAct = ($current === 'plugin-' . $__ap['id']); ?>
      <a href="<?=htmlspecialchars($__ap['href'])?>" class="sb-link<?=$apAct ? ' active' : ''?>" data-nav="plugin-<?=htmlspecialchars($__ap['id'])?>"<?=$apAct ? ' aria-current="page"' : ''?>><span><?=htmlspecialchars(__a($__ap['label']))?><?php if (!empty($__ap['badge'])): ?><i class="sb-n"><?=htmlspecialchars($__ap['badge'])?></i><?php endif; ?></span><?php if (!empty($__ap['group'])): ?><small><?=htmlspecialchars(__a($__ap['group']))?></small><?php endif; ?></a>
      <?php endforeach; endif; ?>
    </div>
    <?php endforeach; ?>

    <div class="sb-panel-h" style="margin-top:14px"><?=htmlspecialchars(__a('最近打开'))?></div>
    <div id="sbRecent" class="sb-recent" data-current="<?=htmlspecialchars($current)?>" data-current-label="<?=htmlspecialchars($loc['label'])?>"></div>

    <?php
    $__plugMenus = class_exists('PluginSystem')
        ? (method_exists('PluginSystem', 'get_admin_menus_for_area')
            ? PluginSystem::get_admin_menus_for_area(null)
            : (method_exists('PluginSystem', 'get_admin_menus') ? PluginSystem::get_admin_menus() : []))
        : [];
    $__plugRaw = '';
    if (class_exists('PluginSystem')) { ob_start(); PluginSystem::do_action('admin_sidebar_menu', $current); $__plugRaw = trim((string)ob_get_clean()); }
    if ($__plugMenus || $__plugRaw !== ''): ?>
    <div class="sb-panel-h" style="margin-top:14px"><?=htmlspecialchars(__a('扩展插件'))?></div>
    <?php foreach ($__plugMenus as $__pm): $pmAct = ($current === 'plugin-' . $__pm['id']); ?>
    <a href="<?=htmlspecialchars($__pm['href'])?>" class="sb-link<?=$pmAct ? ' active' : ''?>"<?=$pmAct ? ' aria-current="page"' : ''?>><span><?=htmlspecialchars(__a($__pm['label']))?></span></a>
    <?php endforeach; ?>
    <?php if ($__plugRaw !== ''): ?><div class="sb-plugins"><?=$__plugRaw?></div><?php endif; ?>
    <?php endif; ?>
  </div>
</nav>
<?php
}
