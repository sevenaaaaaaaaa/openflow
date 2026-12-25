<?php
require_once dirname(__DIR__) . '/lib/AdminInventory.php';
/**
 * 后台导航 —— 唯一数据源（v2，2026-09-03）
 *
 * v1 把 148 条扁平链接整成 7 个区（概览/内容/社区/增长/数据/商业/系统）。区是齐了，
 * 但两件事做坏了：① 产品框架 TIPS + AI 在后台完全消失，对外讲的词和对内找功能的词对不上；
 * ② 区里仍旧是平铺——「数据」区一口气 27 条、「系统」33 条，比改之前更难扫。
 *
 * v2：
 *   置顶（4）      工作台 · 经营驾驶舱 · 内容日历 · 自我进化 —— 永远在最上面，不属于任何区
 *   区（6）        触达 Touch / 洞察 Insight / 个性化 Personalize / 销售 Sales / AI 引擎 / 系统
 *   聚合入口（52） 相邻功能合成一个入口，点进去顶部出现子 tab 条在兄弟页之间真跳转
 *
 * 数据结构：区 area → 组 group → 条目 item。条目要么是单页，要么带 subs（一簇兄弟页，
 * 第一条是默认落点）。侧栏只显示条目，subs 由 admin_nav_cluster_bar() 渲染成页内 tab 条。
 *
 *   admin_nav_tree()                 → 全部区（已按权限过滤）
 *   admin_nav_pinned()               → 置顶条目（已按权限过滤）
 *   admin_nav_locate($current)       → ['area','item','sub','label','areaLabel','subs']
 *   admin_nav_render($current)       → 输出 .sidebar
 *   admin_nav_cluster_bar($current)  → 输出当前簇的子 tab 条 HTML（不足 2 个兄弟则返回 ''）
 *
 * perm：字符串 = 需要该权限；数组 = 任一权限即可；null = 不限。
 */

const ADMIN_NAV_ALIAS = [
    // 编辑 / 详情 / 历史页 → 所属条目
    'article-edit' => 'content-hub', 'revisions' => 'content-hub', 'collaborators' => 'content-hub', 'articles' => 'content-hub', 'pages-list' => 'content-hub', 'downloads' => 'content-hub', 'download-edit' => 'content-hub',
    'podcasts' => 'content-hub', 'page-categories' => 'content-hub', 'tags' => 'content-hub', 'page-builder' => 'pages', 'page-editor-config' => 'pages',
    'course-edit' => 'courses', 'course-students' => 'courses', 'customer-detail' => 'crm', 'profile-detail' => 'profiling', 'user-profile' => 'profiling', 'crm-lead-detail' => 'crm', 'person' => 'crm',
    'abtests-stats' => 'abtests', 'sentiment-report' => 'sentiment', 'survey-agent' => 'survey', 'survey-org' => 'survey',
    'brain' => 'studio', 'decision-trace' => 'studio', 'ai-config' => 'studio', 'ai-usage' => 'studio', 'knowledge' => 'studio', 'driver' => 'deck', 'action-approvals' => 'deck', 'demo-growth' => 'deck', 'flow' => 'deck', 'safefix' => 'deck', 'evolution' => 'deck', 'workspace' => 'deck',
    'media-upload' => 'media', 'export' => 'data-export', 'export-all' => 'data-export', 'onboarding' => 'deck', 'debug' => 'devops',
    'notion-sync' => 'data-sync', 'languages' => 'settings', 'storage' => 'health-check', 'activity' => 'audit-log', 'page-usage' => 'audit-log', 'footer-links' => 'site-builder',
    'mail-settings' => 'email', 'email-deliverability' => 'email', 'connections' => 'settings', 'payment-settings' => 'shop-settings', 'seo' => 'seo-center', 'seo-tools' => 'seo-center', 'seo-batch' => 'seo-center',
    'seo-console' => 'seo-center', 'redirects' => 'seo-center', 'structured-data' => 'seo-center', 'structured' => 'seo-center', 'bot-insights' => 'seo-center', 'landing' => 'landing-pages',
    'image-seo' => 'seo-center', 'index' => 'deck', 'plugin-page' => 'plugins',
    // 已原生融合的六大工作台：旧 /plugin-admin/* 直达也高亮对应原生入口
    'plugin-mflow-geo' => 'content-hub', 'plugin-websflow-builder' => 'landing-pages', 'plugin-learnflow-academy' => 'courses', 'plugin-insight-flow' => 'insights', 'plugin-userloop-engine' => 'automation', 'plugin-payflow-commerce' => 'commerce',
];

/**
 * 六大已融合家族引擎 → 对应原生 TIPS 日常工作台唯一真源（P2：插件页只负责配置/密钥/诊断）
 *
 * @return array<string,array{url:string,label:string,area:string}>
 */
function admin_nav_merged_workbenches(): array {
    return [
        'mflow-geo'         => ['url' => '/content-hub?tab=mflow',        'label' => '内容中心 · 风媒 MFlow',        'area' => '触达 Touch'],
        'websflow-builder'  => ['url' => '/landing-pages',                'label' => '落地页工场 · 魔块 WebsFlow',   'area' => '触达 Touch'],
        'learnflow-academy' => ['url' => '/manage-courses?tab=enrollments','label' => '学院与训练营 · 林下学院',       'area' => '触达 Touch'],
        'insight-flow'      => ['url' => '/insights?tab=feed',            'label' => '洞察中心 · 洞澜 inFlow',       'area' => '洞察 Insight'],
        'userloop-engine'   => ['url' => '/automation?tab=journey',       'label' => '营销自动化 · 触级 UserLoop',    'area' => '个性化 Personalize'],
        'payflow-commerce'  => ['url' => '/commerce?tab=finance',         'label' => '统一交易中心 · 芭乐 Pay',       'area' => '销售 Sales'],
    ];
}

function admin_nav_icons(): array {
    return [
        'home'   => '<rect x="3" y="3" width="7" height="7" rx="1"/><rect x="14" y="3" width="7" height="7" rx="1"/><rect x="3" y="14" width="7" height="7" rx="1"/><rect x="14" y="14" width="7" height="7" rx="1"/>',
        'gauge'  => '<path d="M22 7 13.5 15.5 8.5 10.5 2 17"/><path d="M16 7h6v6"/>',
        'cal'    => '<rect x="3" y="4" width="18" height="18" rx="2"/><path d="M16 2v4M8 2v4M3 10h18"/><path d="m9 16 2 2 4-4"/>',
        'eve'    => '<path d="M12 3v3M12 18v3M4.2 4.2l2.1 2.1M17.7 17.7l2.1 2.1M3 12h3M18 12h3M4.2 19.8l2.1-2.1M17.7 6.3l2.1-2.1"/><circle cx="12" cy="12" r="4"/>',
        // 区图标：沿用产品页 TIPS 四力的图形语言
        'touch'  => '<path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/>',
        'insight'=> '<path d="M22 7 13.5 15.5 8.5 10.5 2 17"/><path d="M16 7h6v6"/>',
        'person' => '<circle cx="12" cy="12" r="9"/><circle cx="12" cy="12" r="5"/><circle cx="12" cy="12" r="1.4" fill="currentColor"/>',
        'sales'  => '<path d="M6 2 3 6v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2V6l-3-4z"/><path d="M3 6h18"/><path d="M16 10a4 4 0 0 1-8 0"/>',
        'ai'     => '<path d="m12 3 1.8 4.9L18.7 9.7l-4.9 1.8L12 16.4l-1.8-4.9L5.3 9.7l4.9-1.8L12 3Z"/><path d="M18.5 15.5l.9 2.1 2.1.9-2.1.9-.9 2.1-.9-2.1-2.1-.9 2.1-.9.9-2.1Z"/>',
        'gear'   => '<circle cx="12" cy="12" r="3"/><path d="M12 2v3M12 19v3M2 12h3M19 12h3M4.9 4.9l2.1 2.1M17 17l2.1 2.1M4.9 19.1 7 17M17 7l2.1-2.1"/>',
    ];
}

/** 置顶：跨区常用入口，永远显示在侧栏最上面。2 个聚合入口，各自带子 tab 条。 */
function admin_nav_pinned(): array {
    static $pins = null;
    if ($pins !== null) return $pins;
    $I = admin_nav_icons();
    $all = [
        [
            'id' => 'command', 'label' => '增长指挥舱', 'tag' => '主入口', 'icon' => $I['ai'], 'href' => '/command',
        ],
        [
            'id' => 'today', 'label' => '今日主线', 'tag' => '执行', 'icon' => $I['home'], 'href' => '/today',
        ],
        [
            'id' => 'deck', 'label' => '运营总览', 'tag' => '指标', 'icon' => $I['gauge'], 'href' => '/workspace',
            'subs' => [
                ['id' => 'deck',            'label' => '工作台脉搏',  'href' => '/workspace'],
                ['id' => 'dashboard',       'label' => '经营驾驶舱',   'href' => '/dashboard'],
                ['id' => 'evolution',       'label' => '系统体检',     'href' => '/evolution'],
                ['id' => 'driver',          'label' => '规则增长引擎', 'href' => '/driver'],
                ['id' => 'action-approvals','label' => '行动审批审计', 'href' => '/action-approvals'],
                ['id' => 'demo-growth',     'label' => 'Demo 陪跑',   'href' => '/demo-growth'],
                ['id' => 'health-check',    'label' => '上线体检',     'href' => '/health-check'],
                ['id' => 'provision',       'label' => '自动装配',     'href' => '/provision'],
            ],
        ],
        [
            'id' => 'content-calendar', 'label' => '内容日历', 'tag' => '排期', 'perm' => 'tasks', 'icon' => $I['cal'],
        ],
        [
            'id' => 'studio', 'label' => 'Studio 模式', 'tag' => '编排', 'icon' => $I['ai'],
            'subs' => [
                ['id' => 'studio',          'label' => 'OpenFlow Studio', 'href' => '/studio'],
                ['id' => 'prodeck',         'label' => 'ProDeck 项目空间', 'href' => '/prodeck', 'perm' => 'prodeck', 'hint' => '静态包 · 协作动态项目'],
                ['id' => 'flow-workspace',  'label' => 'Flow 工作台',     'href' => '/flow-workspace'],
                ['id' => 'loop-workspace',  'label' => 'Loop 工作台',     'href' => '/loop-workspace'],
                ['id' => 'brain',           'label' => '增长大脑',        'href' => '/brain'],
                ['id' => 'agent',           'label' => 'Agent 运行时',    'href' => '/agent'],
                ['id' => 'agent-posts',     'label' => 'AI 岗位',          'href' => '/agent-posts', 'hint' => '常驻数字员工 · 每日交班'],
                ['id' => 'ai-config',       'label' => '模型与 AI',      'href' => '/ai-config'],
                ['id' => 'knowledge',       'label' => '知识库',          'href' => '/knowledge'],
            ],
        ],
    ];
    $pins = [];
    foreach ($all as $p) {
        if (!admin_nav_allowed($p['perm'] ?? null)) continue;
        $p['href'] = $p['href'] ?? admin_route_for((string)$p['id']);
        $pins[] = $p;
    }
    return $pins;
}

function admin_nav_allowed($perm): bool {
    if ($perm === null || $perm === '') return true;
    foreach ((array)$perm as $p) if (has_perm($p)) return true;
    return false;
}

function admin_nav_tree(): array {
    static $tree = null;
    if ($tree !== null) return $tree;
    return $tree = admin_nav_build(true);
}

/**
 * 构建导航树。$includeSystem=false 时剔除「系统」区(顶栏齿轮已覆盖,见 admin_nav_system_area)。
 */
function admin_nav_build(bool $includeSystem): array {
    $I = admin_nav_icons();
    $all = [
        ['id' => 'touch', 'label' => '触达 Touch', 'short' => '触达', 'icon' => $I['touch'], 'desc' => '内容 · 社区 · 学院：对外的每一个触点', 'groups' => [
            ['label' => '内容', 'items' => [
                ['id' => 'content-hub', 'label' => '内容中心 · MFlow', 'perm' => 'pages', 'hint' => '风媒 MFlow · 文章 · 页面 · 下载 · 播客'],
                ['label' => '内容生产', 'hint' => '风媒 MFlow 看板 · 任务 · 日历 · 分发', 'subs' => [
                    ['id' => 'create', 'label' => '创作台', 'perm' => 'articles', 'hint' => '专栏 · 脚本 · 幻灯片'],
                    ['id' => 'mflow-board', 'href' => '/content-hub?tab=mflow', 'label' => '风媒 MFlow 看板', 'perm' => 'articles', 'hint' => 'Trello 看板 · 多渠道分发'],
                    ['id' => 'tasks', 'label' => '生产任务', 'perm' => 'tasks'],
                    ['id' => 'product-scout', 'label' => '产品发现', 'perm' => 'articles', 'hint' => '每日 Loop'],
                    ['id' => 'trend-radar', 'label' => '热点雷达', 'perm' => 'settings', 'hint' => '多源热点 → 选题'],
                    ['id' => 'content-calendar', 'label' => '内容日历', 'perm' => 'tasks'],
                    ['id' => 'help-center', 'label' => '帮助中心', 'perm' => 'articles', 'hint' => '指南 · 分类'],
                    ['id' => 'publish', 'label' => '内容分发', 'perm' => 'tasks'],
                    ['id' => 'channels', 'label' => '分发渠道', 'perm' => 'channels'],
                    ['id' => 'version-diff', 'label' => '版本对比', 'perm' => 'version-diff'],
                    ['id' => 'collaborators', 'label' => '外部协作', 'perm' => 'articles'],
                ]],
                ['label' => '页面与落地页', 'hint' => '魔块 WebsFlow · 站点页 · 转化件', 'subs' => [
                    ['id' => 'landing-pages', 'label' => '魔块 WebsFlow · 落地页', 'perm' => ['landing', 'conversion']],
                    ['id' => 'pages', 'href' => '/pages?page=index', 'label' => '站点页面编辑', 'perm' => 'pages'],
                    ['id' => 'cluster', 'label' => 'Cluster 管理', 'perm' => 'pages'],
                    ['id' => 'modules', 'label' => '模块工厂', 'perm' => ['pages', 'settings'], 'hint' => '可视化定义新模块'],
                    ['id' => 'page-modules', 'label' => '落地页模块', 'perm' => ['landing', 'conversion']],
                    ['id' => 'block-templates', 'label' => '组合模板', 'perm' => ['landing', 'conversion'], 'hint' => '成套区块一次插入'],
                    ['id' => 'conversion', 'label' => '转化组件', 'perm' => ['landing', 'conversion']],
                    ['id' => 'conversion-goals', 'label' => '转化目标', 'perm' => ['landing', 'conversion'], 'hint' => '目标事件+作用域+价值'],
                ]],
                ['label' => '内容结构', 'hint' => '分类 · 专题 · 作者', 'subs' => [
                    ['id' => 'categories', 'href' => '/categories?type=article', 'label' => '分类', 'perm' => ['community-config', 'articles']],
                    ['id' => 'topics', 'label' => '专题', 'perm' => 'topics'],
                    ['id' => 'authors', 'label' => '作者', 'perm' => 'authors'],
                    ['id' => 'cpt', 'label' => '自定义内容类型', 'perm' => 'cpt'],
                    ['id' => 'table-views', 'label' => '多维表格视图', 'perm' => 'cpt', 'hint' => '表格 · 看板 · 日历 · 甘特'],
                    ['id' => 'content-i18n', 'label' => '内容多语言', 'perm' => 'articles'],
                    ['id' => 'community-config', 'label' => '学院首页配置', 'perm' => ['community-config', 'articles']],
                ]],
                ['label' => '数据进出', 'hint' => '导入 · 导出 · 迁移', 'subs' => [
                    ['id' => 'ingest', 'label' => '外部导入', 'perm' => 'ingest'],
                    ['id' => 'data-export', 'label' => '数据导出', 'perm' => 'export'],
                    ['id' => 'migrate', 'label' => '数据迁移', 'perm' => 'settings'],
                ]],
                ['label' => '素材库', 'hint' => '资产 · 多媒体 · 图库', 'subs' => [
                    ['id' => 'dam', 'label' => '数字资产', 'perm' => ['dam', 'media']],
                    ['id' => 'media', 'label' => '多媒体', 'perm' => ['dam', 'media']],
                    ['id' => 'stock-photos', 'label' => '免费图库', 'perm' => ['dam', 'media']],
                ]],
                ['label' => '推荐位与广告', 'hint' => '站内推荐 · 投放', 'subs' => [
                    ['id' => 'featured', 'label' => '推荐位', 'perm' => 'featured'],
                    ['id' => 'promos', 'label' => '站内投放', 'perm' => 'promos'],
                    ['id' => 'ads', 'label' => '广告位', 'perm' => 'settings'],
                    ['id' => 'ad-campaigns', 'label' => '投放管理', 'perm' => 'settings'],
                ]],
            ]],
            ['label' => '社区与学院', 'items' => [
                ['label' => '社区管理', 'hint' => '帖子 · 评论 · 风控', 'subs' => [
                    ['id' => 'community-mod', 'label' => '社区管理', 'perm' => 'community-mod'],
                    ['id' => 'comments', 'label' => '评论 / 点评', 'perm' => ['community-mod', 'moderation']],
                    ['id' => 'moderation', 'label' => '风控中心', 'perm' => 'moderation'],
                    ['id' => 'reports', 'label' => '举报', 'perm' => 'moderation'],
                    ['id' => 'bookmarks', 'label' => '收藏', 'perm' => 'bookmarks'],
                    ['id' => 'follows', 'label' => '关注', 'perm' => 'follows'],
                ]],
                ['label' => '学院与活动', 'hint' => '林下学院 LearnFlow · 课程 · 训练营 · 活动', 'subs' => [
                    ['id' => 'courses', 'label' => '林下学院 LearnFlow', 'perm' => 'courses', 'hint' => '课程 · 训练营 · 学籍'],
                    ['id' => 'events', 'label' => '活动', 'perm' => 'events'],
                    ['id' => 'live', 'label' => '直播', 'perm' => 'live'],
                    ['id' => 'consultation', 'label' => '1v1 咨询', 'perm' => 'consultation'],
                    ['id' => 'navigation', 'label' => '增长导航', 'perm' => 'navigation'],
                ]],
                ['label' => '审核中心', 'hint' => '投稿 · 讲师 · 规则', 'subs' => [
                    ['id' => 'approvals', 'label' => '内容与资质审核', 'perm' => 'approvals'],
                    ['id' => 'reviews', 'label' => '内容审核', 'perm' => 'reviews'],
                    ['id' => 'review-settings', 'label' => '审核规则', 'perm' => 'reviews'],
                ]],
            ]],
            ['label' => 'SEO 与 GEO', 'items' => [
                ['id' => 'seo-center', 'label' => 'SEO 中心', 'perm' => ['seo', 'seo-tools', 'redirects'], 'hint' => '页面 · 工具 · 重定向'],
                ['label' => '舆情与 GEO', 'hint' => '口碑 · 话题监控', 'subs' => [
                    ['id' => 'sentiment', 'label' => '舆情监测', 'perm' => 'sentiment'],
                    ['id' => 'geo', 'label' => 'GEO 话题监控', 'perm' => 'geo'],
                ]],
                ['label' => '问卷与 NPS', 'hint' => '问卷 · 统计 · NPS', 'subs' => [
                    ['id' => 'survey', 'label' => '问卷调研', 'perm' => 'survey'],
                    ['id' => 'survey-stats', 'label' => '问卷统计', 'perm' => 'survey'],
                    ['id' => 'nps', 'label' => 'NPS', 'perm' => 'nps'],
                ]],
            ]],
        ]],
        ['id' => 'insight', 'label' => '洞察 Insight', 'short' => '洞察', 'icon' => $I['insight'], 'desc' => 'CDP · inFlow 洞察 · 分析：以客户数据为底座看清发生了什么', 'groups' => [
            ['label' => 'CDP 与洞察', 'items' => [
                ['label' => 'CDP 数据中台', 'hint' => '客户数据 · inFlow 洞察 · 事件字典 · 频控', 'subs' => [
                    ['id' => 'cdp', 'label' => 'CDP 数据中台', 'perm' => 'cdp'],
                    ['id' => 'event-dictionary', 'label' => '事件字典', 'perm' => 'cdp'],
                    ['id' => 'frequency-cap', 'label' => '触达频控', 'perm' => 'cdp'],
                ]],
                ['label' => '洞察中心 · inFlow', 'hint' => 'CDP 洞察 · 外部情报 · 14 天验证 · 问数据', 'subs' => [
                    ['id' => 'insights', 'label' => '洞察中心 · inFlow', 'perm' => 'insights'],
                    ['id' => 'ask-data', 'label' => '问数据', 'perm' => 'insights'],
                    ['id' => 'profiling', 'label' => '用户画像', 'perm' => 'profiling'],
                ]],
                ['label' => '运营分析', 'hint' => '实时 · 路径 · 传播 · 订阅', 'subs' => [
                    ['id' => 'analytics', 'label' => '运营分析', 'perm' => 'analytics'],
                    ['id' => 'reports', 'label' => '自定义报表', 'perm' => 'analytics', 'hint' => '维度×指标×筛选+下钻'],
                    ['id' => 'tag-rules', 'label' => '标签管理', 'perm' => 'segments', 'hint' => '自动打标规则'],
                    ['id' => 'ma-platforms', 'label' => '广告平台对接', 'perm' => 'cdp', 'hint' => 'CAPI回传'],
                    ['id' => 'realtime', 'label' => '实时数据', 'perm' => 'analytics'],
                    ['id' => 'path-analysis', 'label' => '路径分析', 'perm' => 'analytics'],
                    ['id' => 'share-kols', 'label' => '分享传播', 'perm' => 'analytics'],
                    ['id' => 'report-subscribe', 'label' => '报表订阅', 'perm' => 'cdp'],
                ]],
                ['label' => '增长归因', 'hint' => '单触点 · 多触点', 'subs' => [
                    ['id' => 'attribution', 'label' => '增长归因', 'perm' => 'analytics'],
                    ['id' => 'attribution-model', 'label' => '多触点归因', 'perm' => 'analytics'],
                ]],
                ['id' => 'abtests', 'label' => 'A/B 测试', 'perm' => 'abtests'],
            ]],
            ['label' => '埋点与巡检', 'items' => [
                ['label' => '埋点与接入', 'hint' => '埋点 · 脚本 · 连接器', 'subs' => [
                    ['id' => 'tracking', 'label' => '埋点', 'perm' => 'tracking'],
                    ['id' => 'click-tracking', 'label' => '圈选埋点', 'perm' => 'tracking'],
                    ['id' => 'scripts', 'label' => '脚本', 'perm' => 'scripts'],
                    ['id' => 'data-connector', 'label' => '数据连接器', 'perm' => 'cdp'],
                    ['id' => 'inbound', 'label' => '入站接收', 'perm' => 'cdp'],
                    ['id' => 'data-sync', 'label' => '外部连接', 'perm' => 'cdp'],
                ]],
                ['label' => '行为与巡检', 'hint' => '热力图 · 回放 · 漏斗', 'subs' => [
                    ['id' => 'heatmap', 'label' => '点击热力图', 'perm' => 'cdp'],
                    ['id' => 'session-replay', 'label' => '会话回放', 'perm' => 'cdp'],
                    ['id' => 'funnel-guard', 'label' => '漏斗巡检', 'perm' => 'cdp'],
                ]],
            ]],
            ['label' => '人群', 'items' => [
                ['id' => 'segments', 'label' => '用户分群', 'perm' => 'segments'],
                ['id' => 'audience-live', 'label' => '实时人群', 'perm' => 'cdp', 'hint' => '在线/新增/分群实时人数'],
                ['id' => 'destinations', 'label' => '人群激活', 'perm' => 'segments'],
                ['id' => 'tag-rules', 'label' => '标签体系', 'perm' => 'segments'],
            ]],
         ]],
         ['id' => 'personalize', 'label' => '个性化 Personalize', 'short' => '个性化', 'icon' => $I['person'], 'desc' => '触级 UserLoop · AI 旅程 · 自动化 · 分群 · 触达：对的人看对的东西', 'groups' => [
            ['label' => '自动化与 AI 旅程', 'items' => [
                ['label' => '营销自动化 · UserLoop', 'hint' => '触级 UserLoop · 规则流 · AI 旅程 · Loop 态机', 'subs' => [
                    ['id' => 'automation', 'label' => '营销自动化 · UserLoop', 'perm' => 'automation'],
                    ['id' => 'userloop-journey', 'href' => '/automation?tab=journey', 'label' => '触级 UserLoop 旅程', 'perm' => 'automation', 'hint' => '8 阶段断点 · Loop 态机 · STO'],
                    ['id' => 'ops-stats', 'label' => '运行与 Token 统计', 'perm' => 'automation', 'hint' => '正在跑的任务 · 每日/每小时 token · 管理员简报'],
                    ['id' => 'canvas', 'label' => '画布流程', 'perm' => 'canvas'],
                    ['id' => 'ma-sync', 'label' => 'MA 融合同步', 'perm' => 'ma-sync'],
                ]],
                ['label' => '活动与 CRO', 'hint' => '活动 · 动态内容', 'subs' => [
                    ['id' => 'campaigns', 'label' => '活动 / CRO', 'perm' => 'campaigns'],
                    ['id' => 'dynamic-content', 'label' => 'Dynamic Engine', 'perm' => 'settings'],
                ]],
            ]],
            ['label' => '触达渠道', 'items' => [
                ['label' => '邮件与短信', 'hint' => 'EDM · SMTP · 短信', 'subs' => [
                    ['id' => 'email', 'label' => '邮件', 'perm' => 'email'],
                    ['id' => 'newsletter-editor', 'label' => 'Newsletter 编辑器', 'perm' => 'email', 'hint' => 'Revue 式排版·预览·定时'],
                    ['id' => 'email-deliverability', 'label' => '送达率中心', 'perm' => 'email', 'hint' => 'SPF/DKIM/DMARC · 抑制名单 · 退信投诉率 · 收入归因'],
                    ['id' => 'sms', 'label' => '短信', 'perm' => 'sms'],
                ]],
                ['label' => '表单与提交', 'hint' => '表单 · 提交记录', 'subs' => [
                    ['id' => 'forms', 'label' => '表单', 'perm' => 'forms'],
                    ['id' => 'submissions', 'label' => '提交记录', 'perm' => 'submissions'],
                ]],
                ['label' => '二维码与 UTM', 'hint' => '扫码 · 链接参数', 'subs' => [
                    ['id' => 'qr', 'label' => '二维码', 'perm' => 'qr'],
                    ['id' => 'utm-builder', 'label' => 'UTM 生成器', 'perm' => 'utm-builder'],
                ]],
                ['label' => '微信生态', 'hint' => '公众号 · 群发 · 企微', 'subs' => [
                    ['id' => 'wechat-mp', 'label' => '公众号', 'perm' => 'wechat-mp'],
                    ['id' => 'wechat-send', 'label' => '群发 & 私信', 'perm' => 'wechat-mp'],
                    ['id' => 'wechat-tags', 'label' => '服务号标签', 'perm' => 'wechat-mp'],
                    ['id' => 'wechat-messages', 'label' => '客服 / 模板消息', 'perm' => 'wechat-mp'],
                    ['id' => 'wecom', 'label' => '企业微信', 'perm' => 'wechat-mp'],
                ]],
                ['id' => 'social', 'label' => '社交媒体', 'perm' => 'social'],
            ]],
        ]],
        ['id' => 'sales', 'label' => '销售 Sales', 'short' => '销售', 'icon' => $I['sales'], 'desc' => '线索 · 订单 · 商城：把增长换成收入', 'groups' => [
            ['label' => '客户', 'items' => [
                ['label' => 'CRM 线索', 'hint' => '线索 · 公海 · 企业客户', 'subs' => [
                    ['id' => 'crm', 'label' => 'CRM 线索', 'perm' => 'crm'],
                    ['id' => 'orgs', 'label' => '企业客户', 'perm' => 'crm'],
                ]],
                ['label' => '收款与激活', 'hint' => '收款链接 · 激活码', 'subs' => [
                    ['id' => 'quotes', 'label' => '收款链接', 'perm' => 'quotes'],
                    ['id' => 'activation', 'label' => '激活码', 'perm' => 'shop-settings'],
                ]],
            ]],
            ['label' => '交易', 'items' => [
                ['label' => '统一交易中心 · PayFlow', 'hint' => '财务看板 · 四通道订单 · 异常核账 · 数字商品', 'subs' => [
                    ['id' => 'commerce', 'label' => '统一交易中心', 'perm' => 'commerce'],
                    ['id' => 'commerce-finance', 'href' => '/commerce?tab=finance', 'label' => '财务看板', 'perm' => 'commerce'],
                    ['id' => 'commerce-exceptions', 'href' => '/commerce?tab=exceptions', 'label' => '异常订单中心', 'perm' => 'commerce'],
                    ['id' => 'orders', 'label' => '订单与退款', 'perm' => 'shop-settings'],
                    ['id' => 'refunds', 'label' => '退款售后', 'perm' => 'commerce'],
                ]],
                ['label' => '商城', 'hint' => '商品 · 优惠券 · 设置', 'subs' => [
                    ['id' => 'mall', 'label' => '商城', 'perm' => 'shop-settings'],
                    ['id' => 'catalog', 'label' => '商品目录', 'perm' => 'commerce'],
                    ['id' => 'coupons', 'label' => '优惠券', 'perm' => 'commerce'],
                    ['id' => 'shop-settings', 'label' => '商城设置', 'perm' => 'shop-settings'],
                ]],
                ['label' => '会员与订阅', 'hint' => '等级 · 统一付费订阅', 'subs' => [
                    ['id' => 'membership', 'label' => '会员体系', 'perm' => 'membership'],
                    ['id' => 'subscription', 'label' => '付费订阅', 'perm' => 'subscription'],
                ]],
                ['label' => '分销与结算', 'hint' => '分销 · 分成 · API 分佣', 'subs' => [
                    ['id' => 'distribution', 'label' => '分销', 'perm' => 'shop-settings'],
                    ['id' => 'commission', 'label' => '分成与结算', 'perm' => 'commerce'],
                    ['id' => 'api-affiliate', 'label' => 'API 分佣', 'perm' => 'settings'],
                ]],
                ['id' => 'ecom-reports', 'label' => '电商报表', 'perm' => 'commerce'],
            ]],
            ['label' => '生态', 'items' => [
                ['label' => '生态市场', 'hint' => '市场 · 开发者 · 文档', 'subs' => [
                    ['id' => 'marketplace', 'label' => '生态市场', 'perm' => 'marketplace'],
                    ['id' => 'developers', 'label' => '开发者审核', 'perm' => 'marketplace'],
                    ['id' => 'pets', 'label' => '桌宠审核', 'perm' => 'marketplace'],
                    ['id' => 'dev-docs', 'label' => '开发者文档', 'perm' => 'marketplace'],
                ]],
                ['id' => 'platform-ops', 'label' => '平台运营', 'perm' => 'commerce'],
             ]],
        ]],
        ['id' => 'system', 'label' => '系统', 'short' => '系统', 'icon' => $I['gear'], 'desc' => '设置 · 用户 · 运维', 'groups' => [
            ['label' => '站点与安全', 'items' => [
                ['id' => 'settings', 'label' => '系统设置', 'perm' => 'settings'],
                ['id' => 'project-profiles', 'label' => '项目档案', 'perm' => 'settings', 'hint' => '多项目完全隔离配置与文档'],
                ['id' => 'site-builder', 'label' => '站点结构', 'perm' => 'site-builder'],
                ['id' => 'nav-editor', 'label' => '顶栏导航', 'perm' => 'site-builder'],
                ['id' => 'themes', 'label' => '主题', 'perm' => 'themes'],
                ['id' => 'plugins', 'label' => '插件', 'perm' => 'plugins'],
                ['id' => 'ecosystem', 'label' => '生态适配', 'perm' => 'plugins'],
                ['id' => 'users', 'label' => '后台用户', 'perm' => 'users'],
                ['id' => 'roles', 'label' => '角色与权限', 'perm' => 'users'],
                ['id' => 'security', 'label' => '账号安全（2FA）', 'perm' => ['themes', 'plugins', 'users', 'settings']],
                ['id' => 'api-permissions', 'label' => 'API 权限矩阵', 'perm' => ['themes', 'plugins', 'users', 'settings']],
            ]],
            ['label' => '接口与集成', 'items' => [
                ['id' => 'connections', 'label' => '连接', 'perm' => 'settings'],
                ['id' => 'matrix', 'label' => '矩阵互通', 'perm' => 'settings', 'hint' => '兄弟产品账号互通'],
                ['id' => 'api-keys', 'label' => 'API Key', 'perm' => 'settings'],
                ['id' => 'webhooks', 'label' => 'Webhook', 'perm' => 'settings'],
                ['id' => 'api-docs', 'label' => 'API 文档', 'perm' => 'settings'],
                ['id' => 'api-batch', 'label' => '批量接口', 'perm' => 'articles'],
                ['id' => 'notify-channels', 'label' => '通知渠道', 'perm' => 'notify-channels'],
                ['id' => 'messages', 'label' => '站内信', 'perm' => 'messages'],
                ['id' => 'inbox', 'label' => '统一收件箱', 'perm' => 'messages'],
                ['id' => 'consent', 'label' => '同意与数据保留', 'perm' => 'settings'],
                ['id' => 'audit-log', 'label' => '审计日志', 'perm' => 'settings'],
            ]],
            ['label' => '运维', 'items' => [
                ['id' => 'devops', 'label' => '运维工具', 'perm' => 'settings'],
                ['id' => 'health-check', 'label' => '健康检测', 'perm' => 'settings'],
                ['id' => 'backup', 'label' => '备份', 'perm' => 'settings'],
                ['id' => 'cloudflare', 'label' => 'Cloudflare', 'perm' => 'settings'],
                ['id' => 'sdk-versions', 'label' => 'SDK 版本', 'perm' => 'settings'],
                ['id' => 'footer-links', 'label' => '页脚链接', 'perm' => 'settings'],
            ]],
        ]],
    ];
    // 归一化 + 权限过滤：sub → item → group → area，空的整层去掉
    $tree = [];
    foreach ($all as $area) {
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
                    $it['id']   = $subs[0]['id'];      // 簇 id = 默认落点
                    $it['href'] = $subs[0]['href'];
                } else {
                    if (!admin_nav_allowed($it['perm'] ?? null)) continue;
                    $it['href'] = $it['href'] ?? admin_route_for((string)$it['id']);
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

/** 系统区导航(顶栏齿轮面板数据源):与侧栏旧 system 区同源 */
function admin_nav_system_area(): array {
    foreach (admin_nav_build(true) as $a) if (($a['id'] ?? '') === 'system') return $a;
    return ['id' => 'system', 'label' => '系统', 'groups' => []];
}

/** 当前页 id（含别名 / 簇内兄弟页）→ 所在区、条目、簇内位置 */
function admin_nav_locate(string $current, string $script = ''): array {
    $tree = admin_nav_tree();
    $miss = ['area' => 'touch', 'item' => null, 'sub' => null, 'pinned' => false, 'label' => '', 'areaLabel' => '', 'subs' => [], 'clusterLabel' => ''];
    $find = function (string $id) use ($tree): ?array {
        if ($id === '') return null;
        if (isset(ADMIN_NAV_ALIAS[$id])) $id = ADMIN_NAV_ALIAS[$id];
        // 置顶条目也能定位（工作台 / 驾驶舱 / 日历 / 进化）
        foreach ($tree as $area) foreach ($area['groups'] as $g) foreach ($g['items'] as $it) {
            if ($it['id'] === $id) {
                return ['area' => $area['id'], 'item' => $it['id'], 'sub' => $id, 'pinned' => false, 'label' => $it['subs'] ? ($it['subs'][0]['label'] ?? $it['label']) : $it['label'],
                        'areaLabel' => $area['label'], 'subs' => $it['subs'], 'clusterLabel' => $it['label']];
            }
            foreach ($it['subs'] as $s) if ($s['id'] === $id) {
                return ['area' => $area['id'], 'item' => $it['id'], 'sub' => $id, 'pinned' => false, 'label' => $s['label'],
                        'areaLabel' => $area['label'], 'subs' => $it['subs'], 'clusterLabel' => $it['label']];
            }
        }
        return null;
    };
    // 1) 若为插件宿主页且指定了已融合原生入口的 plugin-* id，优先按 current 定位
    if ($script === '') $script = basename((string)($_SERVER['SCRIPT_FILENAME'] ?? ''), '.php');
    $tab = isset($_GET['tab']) ? preg_replace('/[^a-z0-9_-]/i', '', (string)$_GET['tab']) : '';
    if ($script === 'plugin-page' && str_starts_with($current, 'plugin-') && ($hit = $find($current))) return $hit;
    if ($script !== '') {
        if ($tab !== '' && ($hit = $find($script . '-' . $tab))) return $hit;   // crm?tab=raw → crm-raw
        if ($hit = $find($script)) return $hit;
    }
    // 2) 页面显式传的 id
    if ($hit = $find($current)) return $hit;
    // 3) 置顶页（工作台 / 驾驶舱不属于任何区）；别名先归一，index.php → workspace
    foreach ([$script, $current] as $cand) {
        if ($cand === '') continue;
        $id = ADMIN_NAV_ALIAS[$cand] ?? $cand;
        foreach (admin_nav_pinned() as $p) {
            $subs = $p['subs'] ?? [];
            $subIds = array_column($subs, 'id');
            $isSub = in_array($id, $subIds, true);
            // 匹配聚合入口本身，或聚合入口的任一子页
            if ($p['id'] === $id || $isSub) {
                $sub = $isSub ? $id : $p['id'];
                return ['area' => 'touch', 'item' => null, 'sub' => $sub, 'pinned' => true, 'label' => $p['label'],
                        'areaLabel' => '', 'subs' => $subs, 'clusterLabel' => $p['label']];
            }
        }
    }
    return $miss;
}

/**
 * 当前簇的子 tab 条。兄弟页 ≥ 2 才输出；点击是真跳转（各子页仍可单独收藏 / 直达）。
 * 由 admin_wrap_body() 注入到 .main 的开头，所以 90 多个页面一个都不用改。
 */
function admin_nav_cluster_bar(string $current = '', string $script = ''): string {
    if (!function_exists('has_perm')) return '';
    $loc = admin_nav_locate($current, $script);
    if (count($loc['subs']) < 2) return '';
    $h = '<nav class="of-ctabs" aria-label="' . htmlspecialchars(__a($loc['clusterLabel'])) . ' 内的功能">';
    // 簇名和某个子页同名时（运营分析 › 运营分析）不再重复一遍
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
 * 统一收口提示条（Step 3 减法降噪）：
 * 明确标注当前页为「专项视图 / 历史兼容工具」，把日常唯一主入口收口至目标工作台，
 * 不删历史路由、不破契约，同时彻底消除多头入口困惑。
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

/** 渲染侧栏：置顶 + 区 rail（6 个）+ 当前区的条目；其它区折叠，点击展开（不记忆） */
function admin_nav_render(string $current, string $script = ''): void {
    $tree = admin_nav_tree();
    $loc = admin_nav_locate($current, $script);
    // 「系统」区页面(settings/users/plugins…):侧栏不渲染系统区,就近回落到 Studio 区展示,
    // 顶栏齿轮面板才是这些页的导航入口;data-area 同步改,避免顶栏高亮悬空。
    if (($loc['area'] ?? '') === 'system') {
        $loc['area'] = 'studio';
        $loc['areaLabel'] = '系统 · 用顶栏齿轮管理';
    }
    $pins = admin_nav_pinned();
    $svg = fn(string $p) => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . $p . '</svg>';
    ?>
<nav class="sidebar" id="sidebar" aria-label="后台导航" data-area="<?=htmlspecialchars($loc['area'])?>">
  <?php /* 一级导航(触达/洞察/个性化/销售/Studio)在顶栏 main-tabs;侧栏只渲染当前区的功能明细,不再有竖排区切换条 */ ?>
  <div class="sb-panels">
    <div class="sb-area-title" id="sbAreaTitle" style="display:flex;align-items:center;justify-content:space-between;gap:6px;flex-wrap:wrap">
      <span><?=htmlspecialchars(__a(($loc['areaLabel'] ?? '') ?: '触达 Touch'))?></span>
      <div id="sbModeBar" style="display:inline-flex;gap:2px;background:var(--surface-2);border:1px solid var(--border);border-radius:99px;padding:2px" role="group" aria-label="后台工作模式切换">
        <button type="button" id="sbFocusToggle" data-mode="boss" title="老板专注视图（默认 5 入口）" style="border:0;background:transparent;color:var(--text-2);font-size:10.5px;padding:2px 7px;border-radius:99px;cursor:pointer;font-weight:600">老板</button>
        <button type="button" data-mode="ops" title="运营生产视图（8 个高频入口）" style="border:0;background:transparent;color:var(--text-2);font-size:10.5px;padding:2px 7px;border-radius:99px;cursor:pointer;font-weight:600">运营</button>
        <button type="button" data-mode="full" title="专家全量视图（展开全部 TIPS 模块）" style="border:0;background:transparent;color:var(--text-2);font-size:10.5px;padding:2px 7px;border-radius:99px;cursor:pointer;font-weight:600">全量</button>
      </div>
    </div>
    <div id="sbFocusBox" style="display:none;margin-bottom:10px" data-current="<?=htmlspecialchars($current)?>">
      <div class="sb-group">老板专注视图（5 入口 · 默认首页）</div>
      <?php foreach ([
          ['id' => 'command',     'href' => '/command',     'label' => '🎯 增长指挥舱',   'hint' => '唯一首页 · 目标/战役/拍板'],
          ['id' => 'today',       'href' => '/today',       'label' => '📋 今日主线',     'hint' => '每日待办与 Teams+ 协作'],
          ['id' => 'content-hub', 'href' => '/content-hub', 'label' => '✍️ 内容与页面',   'hint' => 'MFlow 统一选题 · 魔块 · 学院'],
          ['id' => 'canvas',      'href' => '/canvas',      'label' => '👥 客户与画布',   'hint' => '画布编排 · CDP · 旅程'],
          ['id' => 'commerce',    'href' => '/commerce',    'label' => '💰 交易与营收',   'hint' => '财务 · 订单 · 订阅 · 核账'],
      ] as $__fi): $fAct = ($current === $__fi['id']); ?>
      <a href="<?=htmlspecialchars($__fi['href'])?>" class="sb-link<?=$fAct ? ' active' : ''?>"><span><?=htmlspecialchars($__fi['label'])?></span><small><?=htmlspecialchars($__fi['hint'])?></small></a>
      <?php endforeach; ?>
      <div style="margin-top:8px;padding:6px 8px;border-radius:8px;background:var(--surface-2);font-size:11px;color:var(--text-2);display:flex;justify-content:space-between;align-items:center">
        <span>按 ⌘K 可直达全部模块</span>
        <button type="button" onclick="window.__ofSetWorkMode&&window.__ofSetWorkMode('full')" style="border:0;background:none;color:var(--accent);font-size:11px;cursor:pointer;padding:0;font-weight:600">展开全量</button>
      </div>
    </div>
    <div id="sbOpsBox" style="display:none;margin-bottom:10px">
      <div class="sb-group">运营生产视图（8 入口）</div>
      <?php foreach ([
          ['id' => 'command',       'href' => '/command',       'label' => '🎯 增长指挥舱',     'hint' => '战役战报 · 拍板 · 飞轮'],
          ['id' => 'today',         'href' => '/today',         'label' => '📋 今日主线',       'hint' => '个人主线与团队协作'],
          ['id' => 'content-hub',   'href' => '/content-hub',   'label' => '✍️ 内容中心 · MFlow','hint' => '5 路选题 · 看板 · 多渠道'],
          ['id' => 'landing-pages', 'href' => '/landing-pages', 'label' => '🧱 魔块 WebsFlow',  'hint' => '44 区块落地页与转化'],
          ['id' => 'insights',      'href' => '/insights',      'label' => '📡 洞察中心 · inFlow','hint' => '情报 · SEO 环比 · 14 天验证'],
          ['id' => 'canvas',        'href' => '/canvas',        'label' => '🔄 增长画布',       'hint' => '可视化分支 · A/B · 自动化'],
          ['id' => 'courses',       'href' => '/manage-courses','label' => '🎓 林下学院',       'hint' => '课程 · 训练营 · 学籍'],
          ['id' => 'commerce',      'href' => '/commerce',      'label' => '💰 交易与客户',     'hint' => 'PayFlow · CRM · 360°'],
      ] as $__oi): $oAct = ($current === $__oi['id']); ?>
      <a href="<?=htmlspecialchars($__oi['href'])?>" class="sb-link<?=$oAct ? ' active' : ''?>"><span><?=htmlspecialchars($__oi['label'])?></span><small><?=htmlspecialchars($__oi['hint'])?></small></a>
      <?php endforeach; ?>
    </div>
    <div id="sbSpecialistBar" style="display:none;margin-bottom:8px;padding:6px 10px;border-radius:8px;border:1px solid var(--border);background:var(--surface-2);font-size:11px;color:var(--text-2);align-items:center;justify-content:space-between;gap:6px">
      <span>当前为专项模块，已临时展开</span>
      <button type="button" onclick="window.__ofSetWorkMode&&window.__ofSetWorkMode('boss')" style="border:0;background:none;color:var(--accent);font-size:11px;cursor:pointer;padding:0;font-weight:700">回专注</button>
    </div>
    <script>
    (function(){
      var bar=document.getElementById('sbModeBar'),bossBox=document.getElementById('sbFocusBox'),opsBox=document.getElementById('sbOpsBox'),specBar=document.getElementById('sbSpecialistBar'),sb=document.getElementById('sidebar');
      if(!bar||!bossBox||!opsBox||!sb)return;
      var curPage=bossBox.getAttribute('data-current')||'';
      var bossPages={'command':1,'today':1,'content-hub':1,'canvas':1,'automation':1,'commerce':1,'person':1,'landing-pages':1,'insights':1,'courses':1,'':1};
      var opsPages={'command':1,'today':1,'content-hub':1,'landing-pages':1,'insights':1,'canvas':1,'automation':1,'courses':1,'commerce':1,'crm':1,'person':1,'':1};
      function getStored(){
        var m=localStorage.getItem('of_work_mode');
        if(m==='boss'||m==='ops'||m==='full')return m;
        var legacy=localStorage.getItem('of_focus_mode');
        if(legacy==='0')return 'full';
        return 'boss'; // 默认进入老板专注模式，降低首次进入后台的认知噪音
      }
      function apply(mode){
        var effective=mode, autoExpanded=false;
        if(mode==='boss'&&curPage&&!bossPages[curPage]){ effective='full'; autoExpanded=true; }
        if(mode==='ops'&&curPage&&!opsPages[curPage]){ effective='full'; autoExpanded=true; }
        bossBox.style.display=effective==='boss'?'block':'none';
        opsBox.style.display=effective==='ops'?'block':'none';
        if(specBar)specBar.style.display=autoExpanded?'flex':'none';
        var hideFull=(effective==='boss'||effective==='ops');
        sb.querySelectorAll('.sb-pins,.sb-panel,.sb-panel-h,.sb-recent').forEach(function(n){n.style.display=hideFull?'none':'';});
        bar.querySelectorAll('button[data-mode]').forEach(function(b){
          var on=b.getAttribute('data-mode')===mode;
          b.style.background=on?'var(--accent)':'transparent';
          b.style.color=on?'var(--on-accent,#fff)':'var(--text-2)';
        });
      }
      window.__ofSetWorkMode=function(mode){
        localStorage.setItem('of_work_mode',mode);
        localStorage.setItem('of_focus_mode',mode==='boss'?'1':'0');
        apply(mode);
      };
      apply(getStored());
      bar.querySelectorAll('button[data-mode]').forEach(function(b){
        b.addEventListener('click',function(){ window.__ofSetWorkMode(b.getAttribute('data-mode')||'boss'); });
      });
    })();
    </script>
    <?php if ($pins): ?>
    <div class="sb-pins">
      <?php foreach ($pins as $p): $act = $loc['sub'] === $p['id'] || in_array($loc['sub'], array_column($p['subs'] ?? [], 'id')); ?>
      <a href="<?=htmlspecialchars($p['href'])?>" class="sb-pin<?=$act ? ' active' : ''?>"<?=$act ? ' aria-current="page"' : ''?>><?=$svg($p['icon'])?><span><?=htmlspecialchars(__a($p['label']))?></span><span class="tag"><?=htmlspecialchars(__a($p['tag']))?></span></a>
      <?php endforeach; ?>
    </div>
    <?php endif; ?>
    <?php foreach ($tree as $area): if (($area['id'] ?? '') === 'system') continue; $on = $area['id'] === $loc['area']; ?>
    <div class="sb-panel<?=$on ? ' on' : ''?>" data-area="<?=$area['id']?>" role="tabpanel">
      <?php foreach ($area['groups'] as $g): ?>
      <?php if ($g['label'] !== ''): ?><div class="sb-group"><?=htmlspecialchars(__a($g['label']))?></div><?php endif; ?>
      <?php foreach ($g['items'] as $it): $act = $on && $it['id'] === $loc['item']; ?>
      <a href="<?=htmlspecialchars($it['href'])?>" class="sb-link<?=$act ? ' active' : ''?>" data-nav="<?=htmlspecialchars($it['id'])?>"<?=$act ? ' aria-current="page"' : ''?>><span><?=htmlspecialchars(__a($it['label']))?><?php if (count($it['subs']) > 1): ?><i class="sb-n"><?=count($it['subs'])?></i><?php endif; ?></span><?php if (!empty($it['hint'])): ?><small><?=htmlspecialchars(__a($it['hint']))?></small><?php endif; ?></a>
      <?php endforeach; endforeach; ?>
      <?php
      // Platform v3：未融合进原生主导航的扩展插件才在底部「扩展能力」展示；
      // 已通过 merged_into 融入内容中心 / 魔块 WebsFlow 落地页 / 学院与活动的能力不再单独重复展示。
      $__areaPlugs = (class_exists('PluginSystem') && method_exists('PluginSystem', 'get_admin_menus_for_area'))
          ? array_values(array_filter(
              PluginSystem::get_admin_menus_for_area((string)$area['id']),
              static fn(array $m): bool => empty($m['merged_into'])
          ))
          : [];
      if ($__areaPlugs): ?>
      <div class="sb-group"><?=htmlspecialchars(__a('扩展能力'))?></div>
      <?php foreach ($__areaPlugs as $__ap): $apAct = ($current === 'plugin-' . $__ap['id']); ?>
      <a href="<?=htmlspecialchars($__ap['href'])?>" class="sb-link<?=$apAct ? ' active' : ''?>" data-nav="plugin-<?=htmlspecialchars($__ap['id'])?>"<?=$apAct ? ' aria-current="page"' : ''?>><span><?=htmlspecialchars(__a($__ap['label']))?><?php if (!empty($__ap['badge'])): ?><i class="sb-n"><?=htmlspecialchars($__ap['badge'])?></i><?php endif; ?></span><?php if (!empty($__ap['group'])): ?><small><?=htmlspecialchars(__a($__ap['group']))?></small><?php endif; ?></a>
      <?php endforeach; endif; ?>
    </div>
    <?php endforeach; ?>
    <div class="sb-panel-h" style="margin-top:14px"><?=htmlspecialchars(__a('最近打开'))?></div>
    <div id="sbRecent" class="sb-recent" data-current="<?=htmlspecialchars($current)?>" data-current-label="<?=htmlspecialchars($loc['label'])?>"></div>
    <?php
    // 未指定 TIPS area 的传统插件继续留在侧栏底部「插件」区（零破坏向后兼容）
    $__plugMenus = class_exists('PluginSystem')
        ? (method_exists('PluginSystem', 'get_admin_menus_for_area')
            ? PluginSystem::get_admin_menus_for_area(null)
            : (method_exists('PluginSystem', 'get_admin_menus') ? PluginSystem::get_admin_menus() : []))
        : [];
    $__plugRaw = '';
    if (class_exists('PluginSystem')) { ob_start(); PluginSystem::do_action('admin_sidebar_menu', $current); $__plugRaw = trim((string)ob_get_clean()); }
    if ($__plugMenus || $__plugRaw !== ''): ?>
    <div class="sb-panel-h" style="margin-top:14px"><?=htmlspecialchars(__a('插件'))?></div>
    <?php foreach ($__plugMenus as $__pm): $pmAct = ($current === 'plugin-' . $__pm['id']); ?>
    <a href="<?=htmlspecialchars($__pm['href'])?>" class="sb-link<?=$pmAct ? ' active' : ''?>"<?=$pmAct ? ' aria-current="page"' : ''?>><span><?=htmlspecialchars($__pm['label'])?></span></a>
    <?php endforeach; ?>
    <?php if ($__plugRaw !== ''): ?><div class="sb-plugins"><?=$__plugRaw?></div><?php endif; ?>
    <?php endif; ?>
  </div>
</nav>
<?php
}
