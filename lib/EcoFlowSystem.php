<?php
declare(strict_types=1);
/**
 * EcoFlow 生态与商业中枢引擎（lib/EcoFlowSystem.php）
 *
 * 定位：位于「销售 Sales」阶段的统一商业与生态操作系统，囊括：
 *   1. PayFlow 统一交易变现（收款 / 订阅 / Offer / 商城 / 分佣）
 *   2. LearnFlow 林下学院与活动交付（课程 / 训练营 / 活动 / 直播 / 1v1 咨询）
 *   3. CRM 客户与商机管理（线索 / 企业客户 / 客户 360° / 收款链接）
 *   4. EcoFlow 开放插件生态：
 *      - TIPS + Studio 全阶段 16 个标准化插件槽位蓝图
 *      - 两大官方标杆示范插件（MFlow 内置 ConFlow × Litmus 导入导出插件；UserLoop/Studio 内置 LinkTo 邮件与审批插件）
 *      - AI Agent 自适应工具导入与上架引擎（支持 GitHub / OpenAPI / MCP / Webhook / AI 供应商自动解析生成 v3 清单）
 *      - 免费 / 付费商业化双轨（付费插件自动联动 OfferCampaignBackbone + PayFlow 计费与开发者分成）
 *      - 生态合作伙伴定向邀请机制（邀请分发工具、发布工具、Agent 工具、MCP 工具、AI 供应商入驻）
 */

require_once __DIR__ . '/Database.php';
require_once __DIR__ . '/AdapterIntake.php';
require_once __DIR__ . '/OfferCampaignBackbone.php';

function ecoflow_query_one(string $sql, array $params = []): ?array {
    $rows = Database::query($sql, $params);
    return isset($rows[0]) && is_array($rows[0]) ? $rows[0] : null;
}

function ecoflow_ensure(): void {
    static $readyFor = '';
    $dbKey = defined('DATA_DIR') ? DATA_DIR : __DIR__;
    if ($readyFor === $dbKey) return;
    Database::execute("CREATE TABLE IF NOT EXISTS of_ecoflow_plugins (
        id TEXT PRIMARY KEY,
        slug TEXT UNIQUE NOT NULL,
        name TEXT NOT NULL,
        description TEXT DEFAULT '',
        tool_kind TEXT DEFAULT 'distribution',
        tips_area TEXT DEFAULT 'touch',
        slot TEXT DEFAULT 'publish_channel',
        source_url TEXT DEFAULT '',
        source_type TEXT DEFAULT 'github',
        pricing_mode TEXT DEFAULT 'free',
        price REAL DEFAULT 0,
        billing_days INTEGER DEFAULT 30,
        revenue_share_pct REAL DEFAULT 70,
        offer_id TEXT DEFAULT '',
        offer_slug TEXT DEFAULT '',
        status TEXT DEFAULT 'published',
        vendor_name TEXT DEFAULT '',
        is_official INTEGER DEFAULT 0,
        manifest_json TEXT DEFAULT '{}',
        surfaces_json TEXT DEFAULT '[]',
        permissions_json TEXT DEFAULT '[]',
        installs INTEGER DEFAULT 0,
        created_at TEXT DEFAULT CURRENT_TIMESTAMP,
        updated_at TEXT DEFAULT CURRENT_TIMESTAMP
    )");
    Database::execute("CREATE TABLE IF NOT EXISTS of_ecoflow_invites (
        id TEXT PRIMARY KEY,
        code TEXT UNIQUE NOT NULL,
        partner_name TEXT NOT NULL,
        tool_kind TEXT DEFAULT 'distribution',
        target_area TEXT DEFAULT 'touch',
        target_slot TEXT DEFAULT 'publish_channel',
        revenue_share_pct REAL DEFAULT 70,
        note TEXT DEFAULT '',
        status TEXT DEFAULT 'open',
        redeemed_plugin_id TEXT DEFAULT '',
        created_by TEXT DEFAULT 'admin',
        created_at TEXT DEFAULT CURRENT_TIMESTAMP,
        redeemed_at TEXT DEFAULT ''
    )");
    $readyFor = $dbKey;
}

/**
 * 生态工具品类字典（覆盖分发/发布/Agent/MCP/AI 供应商/邮件 CRM/支付/数据情报）
 *
 * @return array<string,array{label:string,icon:string,area:string,slot:string,surfaces:list<string>,desc:string}>
 */
function ecoflow_tool_kinds(): array {
    return [
        'distribution' => [
            'label'    => '内容分发工具',
            'icon'     => '🚀',
            'area'     => 'touch',
            'slot'     => 'publish_channel',
            'surfaces' => ['publish', 'api_route', 'hook'],
            'desc'     => '微信公众号、小红书、知乎、X、LinkedIn、Medium 等多平台自动分发工具',
        ],
        'publish' => [
            'label'    => '内容发布与同步工具',
            'icon'     => '📝',
            'area'     => 'touch',
            'slot'     => 'content_io',
            'surfaces' => ['ingest', 'publish', 'api_route'],
            'desc'     => 'Markdown 知识库、视频成章、CMS 迁移与双向内容导入导出工具（官方示范：ConFlow × Litmus）',
        ],
        'agent' => [
            'label'    => 'AI Agent 编排工具',
            'icon'     => '🤖',
            'area'     => 'studio',
            'slot'     => 'agent_runtime',
            'surfaces' => ['api_route', 'mcp_tool', 'hook'],
            'desc'     => '多 Agent 协作框架、工作流自动化、数字员工与受控执行器',
        ],
        'mcp' => [
            'label'    => 'MCP 工具服务',
            'icon'     => '🔌',
            'area'     => 'studio',
            'slot'     => 'mcp_tool',
            'surfaces' => ['mcp_tool', 'api_route'],
            'desc'     => '标准 Model Context Protocol Server，接入后即刻暴露给 OpenFlow Studio Agent 与对话指挥舱',
        ],
        'ai_provider' => [
            'label'    => 'AI 模型供应商',
            'icon'     => '🧠',
            'area'     => 'studio',
            'slot'     => 'ai_provider',
            'surfaces' => ['api_route'],
            'desc'     => 'LLM、多模态生图/音视频、向量检索与推理网关供应商（OpenAI/Claude/Gemini/DeepSeek/本地模型）',
        ],
        'email_crm' => [
            'label'    => '邮件与外联触达工具',
            'icon'     => '✉️',
            'area'     => 'personalize',
            'slot'     => 'email_outreach',
            'surfaces' => ['publish', 'hook', 'api_route'],
            'desc'     => '智能邮件工作台、EDM 服务商、私域通知与审批客户端（官方示范：LinkTo）',
        ],
        'data_intel' => [
            'label'    => '数据连接与情报源',
            'icon'     => '📡',
            'area'     => 'insight',
            'slot'     => 'intel_source',
            'surfaces' => ['ingest', 'schedule', 'api_route'],
            'desc'     => '舆情监控、竞品追踪、SEO/GEO 数据源、BI 导出与埋点连接器',
        ],
        'payment' => [
            'label'    => '收款与商业履约工具',
            'icon'     => '💳',
            'area'     => 'sales',
            'slot'     => 'payment_gateway',
            'surfaces' => ['api_route', 'hook'],
            'desc'     => 'Stripe / 支付宝 / 微信 / 跨境支付、发票财税、物流与外部 CRM 同步',
        ],
    ];
}

/**
 * TIPS + Studio 全阶段标准化插件槽位蓝图（16 个槽位）
 *
 * @return array<string,array{label:string,short:string,slots:list<array{id:string,label:string,official:string,accepts:string}>}>
 */
function ecoflow_tips_slot_blueprint(): array {
    return [
        'studio' => [
            'label' => 'Studio · 驾驶舱与编排层',
            'short' => 'Studio',
            'slots' => [
                ['id' => 'ai_provider',     'label' => 'AI 模型供应商',     'official' => 'OpenFlow AiCenter',       'accepts' => 'AI 供应商 · 模型路由 · 图像/音视频模型'],
                ['id' => 'mcp_tool',        'label' => 'MCP 工具扩展槽',    'official' => 'OpenFlow MCP Hub',        'accepts' => 'MCP Server · 外部能力工具'],
                ['id' => 'agent_runtime',   'label' => 'Agent 运行时/岗位', 'official' => 'OpenFlow Loop Runtime',   'accepts' => '第三方 Agent 框架 · 专职数字员工'],
                ['id' => 'notify_approval', 'label' => '通知预览与审批终端', 'official' => 'LinkTo 插件（官方示范）',  'accepts' => '桌面/移动通知与一键拍板工具'],
            ],
        ],
        'touch' => [
            'label' => 'T · 触达（风媒 MFlow & 魔块 WebsFlow）',
            'short' => '触达',
            'slots' => [
                ['id' => 'content_io',      'label' => '内容双向导入/导出',  'official' => 'ConFlow × Litmus（官方示范）', 'accepts' => '知识库同步 · 视频成章 · 文档转换'],
                ['id' => 'publish_channel', 'label' => '多平台内容分发渠道', 'official' => 'MFlow 四轨道分发',        'accepts' => '公众号 · 小红书 · X · 知乎 · Medium 等分发工具'],
                ['id' => 'web_clip',        'label' => '灵感采集与剪藏入库', 'official' => 'ZeroZen 连接器',          'accepts' => '浏览器剪藏 · RSS · 热点采集工具'],
                ['id' => 'landing_widget',  'label' => '魔块落地页转化组件', 'official' => 'WebsFlow 44 区块',        'accepts' => 'H5 互动组件 · 预约日历 · 表单/弹窗插件'],
            ],
        ],
        'insight' => [
            'label' => 'I · 洞察（洞澜 inFlow）',
            'short' => '洞察',
            'slots' => [
                ['id' => 'data_connector',  'label' => '数据源与埋点连接器', 'official' => 'inFlow CDP 入站',         'accepts' => 'GA4 · PostHog · Segment · 数据库同步'],
                ['id' => 'intel_source',    'label' => '外部情报与舆情源',   'official' => 'inFlow 外部情报流',       'accepts' => '竞品监控 · SEO/GEO 排名 · 社媒舆情'],
                ['id' => 'bi_export',       'label' => '报表与 BI 导出',    'official' => 'ProDeck 交互战报',        'accepts' => '飞书多维表格 · Notion · 数据仓库导出'],
            ],
        ],
        'personalize' => [
            'label' => 'P · 个性化（触级 UserLoop）',
            'short' => '个性化',
            'slots' => [
                ['id' => 'email_outreach',    'label' => '邮件与外联工作台', 'official' => 'LinkTo 邮件插件（官方示范）', 'accepts' => 'SMTP · Resend · Postmark · AI 邮件助手'],
                ['id' => 'messaging_channel', 'label' => '即时消息与私域通道', 'official' => '企微 / 公众号原生通道',     'accepts' => '飞书 · 钉钉 · Slack · Telegram · WhatsApp'],
                ['id' => 'audience_sync',     'label' => '人群激活与广告回传', 'official' => 'UserLoop CAPI 同步',       'accepts' => 'Meta CAPI · Google Ads · 巨量引擎回传'],
            ],
        ],
        'sales' => [
            'label' => 'S · 销售与生态（EcoFlow）',
            'short' => 'EcoFlow',
            'slots' => [
                ['id' => 'payment_gateway', 'label' => '支付与订阅通道',   'official' => 'PayFlow 四通道',   'accepts' => 'Stripe · 支付宝 · 微信 · PayPal · Crypto'],
                ['id' => 'crm_sync',        'label' => 'CRM 与履约扩展',  'official' => 'EcoFlow CRM & LearnFlow', 'accepts' => '外部 CRM · 客服工单 · 发票 · 直播交付'],
            ],
        ],
    ];
}

/**
 * 两大官方标杆示范插件（供 MFlow / UserLoop / EcoFlow 一致呈现）
 *
 * @return list<array<string,mixed>>
 */
function ecoflow_official_showcases(): array {
    $cfOn = class_exists('PluginSystem') && PluginSystem::is_enabled('conflow-bridge');
    $ltOn = class_exists('PluginSystem') && PluginSystem::is_enabled('connector-linkto');
    return [
        [
            'id'           => 'conflow-bridge',
            'name'         => '成章 ConFlow · Litmus 双向导入/导出插件',
            'role'         => '官方标杆示范 #1（MFlow 内容插件）',
            'area'         => 'touch',
            'area_label'   => '触达 · 风媒 MFlow',
            'slot'         => 'content_io',
            'pricing'      => '官方免费示范',
            'enabled'      => $cfOn,
            'description'  => '作为 Litmus 知识 OS 的内容加工引擎，以标准插件形态挂在风媒 MFlow 内：支持视频/Markdown 导入 MFlow 看板与幻灯片库，也支持将 MFlow 文章一键导出为 Litmus 标准 Frontmatter Markdown。',
            'workbench_url'=> '/content-hub?tab=io',
            'config_url'   => '/plugin-admin/conflow-bridge',
        ],
        [
            'id'           => 'connector-linkto',
            'name'         => '林可兔 LinkTo · 邮件外联与审批通知插件',
            'role'         => '官方标杆示范 #2（UserLoop / Studio 插件）',
            'area'         => 'personalize',
            'area_label'   => '个性化 UserLoop & Studio 审批',
            'slot'         => 'email_outreach',
            'pricing'      => '官方免费示范',
            'enabled'      => $ltOn,
            'description'  => '承接邮件起草/外联入队、CRM 邮件互动摘要回流，以及全站内容带签名预览与移动端一键批准发布确认，示范跨阶段通知与邮件触达插件标准。',
            'workbench_url'=> '/automation?tab=channels',
            'config_url'   => '/plugin-admin/connector-linkto',
        ],
    ];
}

/**
 * 根据工具名称/描述/URL 自动推断品类与 TIPS 槽位（供 AI Agent 自适应导入使用）
 *
 * @return array{tool_kind:string,tips_area:string,slot:string,surfaces:list<string>,source_type:string}
 */
function ecoflow_infer_tool_classification(string $name, string $desc, string $sourceUrl = '', string $explicitKind = ''): array {
    $kinds = ecoflow_tool_kinds();
    $haystack = strtolower($name . ' ' . $desc . ' ' . $sourceUrl);

    $sourceType = 'custom';
    if (preg_match('#github\.com|^[a-z0-9_.-]+/[a-z0-9_.-]+$#i', trim($sourceUrl))) {
        $sourceType = 'github';
    } elseif (str_contains($haystack, 'mcp') || str_contains($haystack, 'model-context-protocol')) {
        $sourceType = 'mcp_manifest';
    } elseif (str_contains($haystack, 'openapi') || str_contains($haystack, 'swagger')) {
        $sourceType = 'openapi';
    } elseif (str_starts_with(strtolower(trim($sourceUrl)), 'http')) {
        $sourceType = 'webhook_api';
    }

    if ($explicitKind !== '' && isset($kinds[$explicitKind])) {
        $k = $kinds[$explicitKind];
        return [
            'tool_kind'   => $explicitKind,
            'tips_area'   => $k['area'],
            'slot'        => $k['slot'],
            'surfaces'    => $k['surfaces'],
            'source_type' => $sourceType,
        ];
    }

    $rules = [
        'mcp'          => ['mcp', 'model context protocol', 'mcp-server', 'fastmcp'],
        'ai_provider'  => ['openai', 'anthropic', 'claude', 'gemini', 'deepseek', 'llm', 'ollama', 'openrouter', 'model provider', '模型', '供应商'],
        'agent'        => ['agent', 'autogen', 'crewai', 'langgraph', 'dify', 'coze', 'n8n', 'workflow', '智能体', '编排'],
        'email_crm'    => ['email', 'mail', 'smtp', 'resend', 'postmark', 'sendgrid', 'linkto', 'newsletter', '邮件', '外联'],
        'payment'      => ['stripe', 'paypal', 'alipay', 'wechatpay', 'billing', 'payment', 'invoice', '收款', '支付', '结算'],
        'data_intel'   => ['analytics', 'posthog', 'segment', 'ga4', 'crawler', 'monitor', 'intel', '情报', '埋点', '舆情'],
        'publish'      => ['litmus', 'obsidian', 'notion', 'markdown', 'conflow', 'import', 'export', '导入', '导出', '发布'],
        'distribution' => ['wechat', 'xiaohongshu', 'zhihu', 'twitter', 'linkedin', 'medium', 'ghost', 'distribute', '分发', '同步'],
    ];

    $picked = 'distribution';
    foreach ($rules as $kindKey => $kws) {
        foreach ($kws as $kw) {
            if (adapter_kw_hit($haystack, $kw)) {
                $picked = $kindKey;
                break 2;
            }
        }
    }

    $k = $kinds[$picked];
    return [
        'tool_kind'   => $picked,
        'tips_area'   => $k['area'],
        'slot'        => $k['slot'],
        'surfaces'    => $k['surfaces'],
        'source_type' => $sourceType,
    ];
}

/**
 * AI Agent 自适应导入并上架生态插件（支持免费 / 付费买断 / 付费订阅，自动联动 PayFlow Offer）
 *
 * @param array<string,mixed> $in
 * @return array{ok:bool,plugin?:array<string,mixed>,offer?:array<string,mixed>,error?:string}
 */
function ecoflow_ai_adapt_tool(array $in): array {
    ecoflow_ensure();
    $sourceUrl = trim((string)($in['source_url'] ?? ''));
    $rawName = trim((string)($in['name'] ?? ''));
    $desc = trim((string)($in['description'] ?? ''));
    $vendor = trim((string)($in['vendor_name'] ?? 'EcoFlow 生态伙伴'));

    // 若未填名称但给了 GitHub/URL，从源地址自动提取
    if ($rawName === '' && $sourceUrl !== '') {
        $parsed = adapter_parse_source($sourceUrl);
        if (!empty($parsed['ok'])) {
            $rawName = ucfirst((string)$parsed['repo']);
        } else {
            $host = (string)(parse_url($sourceUrl, PHP_URL_HOST) ?: '');
            $rawName = $host !== '' ? $host : 'External Tool';
        }
    }
    if ($rawName === '') {
        return ['ok' => false, 'error' => '请至少提供工具名称或来源地址（GitHub / OpenAPI / MCP / URL）'];
    }

    $slugBase = trim((string)($in['slug'] ?? ''));
    if ($slugBase === '') {
        $parsed = $sourceUrl !== '' ? adapter_parse_source($sourceUrl) : ['ok' => false];
        $seed = !empty($parsed['ok']) ? (string)$parsed['repo'] : $rawName;
        $slugBase = preg_replace('/[^a-z0-9-]+/', '-', strtolower($seed)) ?? '';
        $slugBase = trim($slugBase, '-');
        if ($slugBase === '') $slugBase = 'eco-' . substr(bin2hex(random_bytes(4)), 0, 8);
    }
    $slug = 'eco-' . preg_replace('/^eco-/', '', strtolower(preg_replace('/[^a-z0-9-]/i', '-', $slugBase) ?? $slugBase));

    $cls = ecoflow_infer_tool_classification($rawName, $desc, $sourceUrl, trim((string)($in['tool_kind'] ?? '')));
    $tipsArea = in_array((string)($in['tips_area'] ?? ''), ['studio', 'touch', 'insight', 'personalize', 'sales'], true)
        ? (string)$in['tips_area']
        : $cls['tips_area'];
    $slot = trim((string)($in['slot'] ?? '')) ?: $cls['slot'];
    $surfaces = $cls['surfaces'];

    // 最小化权限自动推导
    $perms = ['config', 'log', 'menu', 'page'];
    foreach ($surfaces as $sf) {
        foreach (ADAPTER_SURFACE_PERMISSIONS[$sf] ?? [] as $pm) {
            $perms[] = $pm;
        }
    }
    $perms = array_values(array_unique($perms));

    // 定价模式（免费 / 付费买断 / 付费订阅）
    $pricingMode = in_array((string)($in['pricing_mode'] ?? 'free'), ['free', 'one_time', 'subscription'], true)
        ? (string)$in['pricing_mode']
        : 'free';
    $price = $pricingMode === 'free' ? 0.0 : max(0.0, round((float)($in['price'] ?? 0), 2));
    if ($price <= 0.0) $pricingMode = 'free';
    $billingDays = max(7, (int)($in['billing_days'] ?? 30));
    $revShare = max(10.0, min(95.0, (float)($in['revenue_share_pct'] ?? 70.0)));
    $rawStatus = (string)($in['status'] ?? 'published');
    $status = in_array($rawStatus, ['published', 'private_installed', 'pending_review', 'draft', 'disabled'], true)
        ? $rawStatus
        : 'published';

    // 自动编译标准 Platform v3 openflow-plugin.json 声明式清单
    $manifest = [
        'schema_version'     => 3,
        'id'                 => $slug,
        'name'               => $rawName,
        'version'            => '1.0.0',
        'author'             => $vendor,
        'description'        => $desc !== '' ? $desc : ("由 EcoFlow AI Agent 自适应接入的 {$rawName} 生态插件"),
        'category'           => 'community',
        'runtime'            => $cls['source_type'] === 'mcp_manifest' ? 'service' : 'service',
        'adapter'            => true,
        'enabled_by_default' => false,
        'mount'              => [
            'area'  => $tipsArea,
            'group' => 'EcoFlow 生态插件',
            'label' => $rawName,
            'badge' => $pricingMode === 'free' ? 'Free' : 'Pro',
            'sort'  => 60,
        ],
        'provides'           => [$slot],
        'surfaces'           => $surfaces,
        'permissions'        => $perms,
        'source'             => [
            'url'  => $sourceUrl,
            'type' => $cls['source_type'],
        ],
        'commerce'           => [
            'pricing_mode'      => $pricingMode,
            'price'             => $price,
            'currency'          => 'CNY',
            'billing_days'      => $billingDays,
            'revenue_share_pct' => $revShare,
        ],
    ];

    // 付费插件自动联动全品类 Offer（PayFlow 收银 + 分佣结算）
    $offerId = '';
    $offerSlug = '';
    $offerRecord = null;
    if ($pricingMode !== 'free' && $price > 0) {
        $offerSlug = 'plugin-' . $slug;
        $offerRes = of_offer_save([
            'slug'            => $offerSlug,
            'title'           => '生态插件：' . $rawName,
            'subtitle'        => mb_substr($manifest['description'], 0, 120),
            'category'        => 'digital',
            'price'           => $price,
            'billing_mode'    => $pricingMode === 'subscription' ? 'subscription' : 'one_time',
            'billing_days'    => $billingDays,
            'commission_rate' => round((100.0 - $revShare) / 100.0, 4),
            'status'          => $status === 'published' ? 'active' : 'draft',
            'entitlements'    => [
                ['type' => 'digital', 'target' => 'plugin:' . $slug, 'label' => $rawName . ' 插件授权'],
            ],
        ]);
        if (!empty($offerRes['ok']) && is_array($offerRes['offer'] ?? null)) {
            $offerRecord = $offerRes['offer'];
            $offerId = (string)($offerRecord['id'] ?? '');
            $offerSlug = (string)($offerRecord['slug'] ?? $offerSlug);
        }
    }

    $existing = ecoflow_query_one('SELECT * FROM of_ecoflow_plugins WHERE slug = ?', [$slug]);
    $id = is_array($existing) && !empty($existing['id'])
        ? (string)$existing['id']
        : ('efp_' . substr(bin2hex(random_bytes(6)), 0, 12));
    $now = date('Y-m-d H:i:s');

    if ($existing) {
        Database::execute(
            'UPDATE of_ecoflow_plugins SET name=?, description=?, tool_kind=?, tips_area=?, slot=?, source_url=?, source_type=?, pricing_mode=?, price=?, billing_days=?, revenue_share_pct=?, offer_id=?, offer_slug=?, status=?, vendor_name=?, manifest_json=?, surfaces_json=?, permissions_json=?, updated_at=? WHERE id=?',
            [
                $rawName, $manifest['description'], $cls['tool_kind'], $tipsArea, $slot, $sourceUrl,
                $cls['source_type'], $pricingMode, $price, $billingDays, $revShare, $offerId, $offerSlug,
                $status, $vendor,
                json_encode($manifest, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                json_encode($surfaces, JSON_UNESCAPED_UNICODE),
                json_encode($perms, JSON_UNESCAPED_UNICODE),
                $now, $id,
            ]
        );
    } else {
        Database::execute(
            'INSERT INTO of_ecoflow_plugins (id, slug, name, description, tool_kind, tips_area, slot, source_url, source_type, pricing_mode, price, billing_days, revenue_share_pct, offer_id, offer_slug, status, vendor_name, is_official, manifest_json, surfaces_json, permissions_json, installs, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
            [
                $id, $slug, $rawName, $manifest['description'], $cls['tool_kind'], $tipsArea, $slot, $sourceUrl,
                $cls['source_type'], $pricingMode, $price, $billingDays, $revShare, $offerId, $offerSlug,
                $status, $vendor, !empty($in['is_official']) ? 1 : 0,
                json_encode($manifest, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                json_encode($surfaces, JSON_UNESCAPED_UNICODE),
                json_encode($perms, JSON_UNESCAPED_UNICODE),
                0, $now, $now,
            ]
        );
    }

    // 同步定价至市场目录（如有 MarketplaceSystem）
    if (is_file(__DIR__ . '/MarketplaceSystem.php') && function_exists('mkt_set_price') && $price > 0) {
        try {
            mkt_set_price('plugin', $slug, $price, 'CNY', $pricingMode === 'subscription' ? 'month' : '');
        } catch (\Throwable $e) {}
    }

    $saved = ecoflow_plugin_get($slug);
    return [
        'ok'     => true,
        'plugin' => $saved ?: [],
        'offer'  => $offerRecord,
    ];
}

function ecoflow_plugin_decode(?array $row): ?array {
    if (!$row) return null;
    $row['price'] = (float)($row['price'] ?? 0);
    $row['billing_days'] = (int)($row['billing_days'] ?? 30);
    $row['revenue_share_pct'] = (float)($row['revenue_share_pct'] ?? 70);
    $row['installs'] = (int)($row['installs'] ?? 0);
    $row['is_official'] = !empty($row['is_official']);
    $row['manifest'] = json_decode((string)($row['manifest_json'] ?? '{}'), true) ?: [];
    $row['surfaces'] = json_decode((string)($row['surfaces_json'] ?? '[]'), true) ?: [];
    $row['permissions'] = json_decode((string)($row['permissions_json'] ?? '[]'), true) ?: [];
    return $row;
}

function ecoflow_plugin_get(string $slugOrId): ?array {
    ecoflow_ensure();
    $row = ecoflow_query_one('SELECT * FROM of_ecoflow_plugins WHERE slug = ? OR id = ? LIMIT 1', [$slugOrId, $slugOrId]);
    return ecoflow_plugin_decode($row);
}

/**
 * @param array{area?:string,status?:string,pricing_mode?:string,tool_kind?:string} $filters
 * @return list<array<string,mixed>>
 */
function ecoflow_plugin_list(array $filters = [], int $limit = 100): array {
    ecoflow_ensure();
    $where = [];
    $params = [];
    if (!empty($filters['area'])) { $where[] = 'tips_area = ?'; $params[] = (string)$filters['area']; }
    if (!empty($filters['status'])) { $where[] = 'status = ?'; $params[] = (string)$filters['status']; }
    if (!empty($filters['pricing_mode'])) { $where[] = 'pricing_mode = ?'; $params[] = (string)$filters['pricing_mode']; }
    if (!empty($filters['tool_kind'])) { $where[] = 'tool_kind = ?'; $params[] = (string)$filters['tool_kind']; }
    $sql = 'SELECT * FROM of_ecoflow_plugins' . ($where ? (' WHERE ' . implode(' AND ', $where)) : '') . ' ORDER BY updated_at DESC LIMIT ' . max(1, min(500, $limit));
    $rows = Database::query($sql, $params);
    $out = [];
    foreach ($rows as $r) {
        $d = ecoflow_plugin_decode($r);
        if ($d) $out[] = $d;
    }
    return $out;
}

function ecoflow_plugin_set_status(string $idOrSlug, string $status): array {
    ecoflow_ensure();
    if (!in_array($status, ['published', 'private_installed', 'pending_review', 'draft', 'disabled'], true)) {
        return ['ok' => false, 'error' => '非法状态'];
    }
    $p = ecoflow_plugin_get($idOrSlug);
    if (!$p) return ['ok' => false, 'error' => '未找到插件'];
    Database::execute('UPDATE of_ecoflow_plugins SET status = ?, updated_at = ? WHERE id = ?', [$status, date('Y-m-d H:i:s'), $p['id']]);
    return ['ok' => true, 'plugin' => ecoflow_plugin_get((string)$p['id'])];
}

/**
 * 创建生态合作伙伴入驻邀请函（定向邀请分发/发布/Agent/MCP/AI 供应商）
 *
 * @return array{ok:bool,invite?:array<string,mixed>,invite_url?:string,error?:string}
 */
function ecoflow_create_invite(array $in): array {
    ecoflow_ensure();
    $partner = trim((string)($in['partner_name'] ?? ''));
    if ($partner === '') return ['ok' => false, 'error' => '请填写受邀工具或团队名称'];
    $kinds = ecoflow_tool_kinds();
    $kind = isset($kinds[(string)($in['tool_kind'] ?? '')]) ? (string)$in['tool_kind'] : 'distribution';
    $area = (string)($in['target_area'] ?? $kinds[$kind]['area']);
    $slot = (string)($in['target_slot'] ?? $kinds[$kind]['slot']);
    $share = max(10.0, min(95.0, (float)($in['revenue_share_pct'] ?? 70.0)));
    $id = 'efi_' . substr(bin2hex(random_bytes(5)), 0, 10);
    $code = 'ECO-' . strtoupper(substr(bin2hex(random_bytes(4)), 0, 8));
    $now = date('Y-m-d H:i:s');
    Database::execute(
        'INSERT INTO of_ecoflow_invites (id, code, partner_name, tool_kind, target_area, target_slot, revenue_share_pct, note, status, created_by, created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?)',
        [$id, $code, $partner, $kind, $area, $slot, $share, trim((string)($in['note'] ?? '')), 'open', (string)($in['created_by'] ?? 'admin'), $now]
    );
    $site = function_exists('site_config_get') ? rtrim((string)site_config_get('site_url', ''), '/') : '';
    $invite = ecoflow_query_one('SELECT * FROM of_ecoflow_invites WHERE id = ?', [$id]);
    return [
        'ok'         => true,
        'invite'     => $invite ?: [],
        'invite_url' => ($site !== '' ? $site : '') . '/developers?eco_invite=' . urlencode($code) . '#submit',
    ];
}

/** @return list<array<string,mixed>> */
function ecoflow_list_invites(int $limit = 50): array {
    ecoflow_ensure();
    return Database::query('SELECT * FROM of_ecoflow_invites ORDER BY created_at DESC LIMIT ' . max(1, min(200, $limit)));
}

/**
 * 合作伙伴凭邀请码自助提交工具 → 自动 AI 自适应生成待审插件清单
 *
 * @return array{ok:bool,plugin?:array<string,mixed>,invite?:array<string,mixed>,error?:string}
 */
function ecoflow_redeem_invite(string $code, array $toolInput): array {
    ecoflow_ensure();
    $code = strtoupper(trim($code));
    if ($code === '') return ['ok' => false, 'error' => '缺少邀请码'];
    $inv = ecoflow_query_one('SELECT * FROM of_ecoflow_invites WHERE code = ? LIMIT 1', [$code]);
    if (!$inv) return ['ok' => false, 'error' => '邀请码不存在'];
    if (($inv['status'] ?? '') !== 'open') return ['ok' => false, 'error' => '该邀请码已被使用或已失效'];

    $res = ecoflow_ai_adapt_tool(array_merge([
        'vendor_name'       => (string)$inv['partner_name'],
        'tool_kind'         => (string)$inv['tool_kind'],
        'tips_area'         => (string)$inv['target_area'],
        'slot'              => (string)$inv['target_slot'],
        'revenue_share_pct' => (float)$inv['revenue_share_pct'],
        'status'            => 'pending_review',
    ], $toolInput, ['status' => 'pending_review']));

    if (empty($res['ok'])) return $res;
    $pid = (string)($res['plugin']['id'] ?? '');
    Database::execute(
        'UPDATE of_ecoflow_invites SET status = ?, redeemed_plugin_id = ?, redeemed_at = ? WHERE id = ?',
        ['redeemed', $pid, date('Y-m-d H:i:s'), (string)$inv['id']]
    );
    return ['ok' => true, 'plugin' => $res['plugin'], 'invite' => ecoflow_query_one('SELECT * FROM of_ecoflow_invites WHERE id = ?', [(string)$inv['id']])];
}

/**
 * 聚合 EcoFlow 四大核心板块实时指标（PayFlow + LearnFlow + CRM + EcoFlow 插件生态）
 *
 * @return array<string,mixed>
 */
function ecoflow_overview_metrics(): array {
    ecoflow_ensure();
    $courses = function_exists('json_read') ? (json_read(DATA_DIR . '/courses/index.json') ?? []) : [];
    $events = function_exists('json_read') ? (json_read(DATA_DIR . '/events/index.json') ?? []) : [];
    $leads = function_exists('get_leads') ? get_leads() : [];
    $offers = function_exists('of_offer_list') ? of_offer_list([], 200) : [];
    $ecoPlugins = ecoflow_plugin_list([], 200);
    $freeEco = count(array_filter($ecoPlugins, static fn(array $p): bool => ($p['pricing_mode'] ?? 'free') === 'free'));
    $paidEco = count($ecoPlugins) - $freeEco;
    $openInvites = count(array_filter(ecoflow_list_invites(200), static fn(array $i): bool => ($i['status'] ?? '') === 'open'));
    $bundledPlugins = class_exists('PluginSystem') ? count(PluginSystem::get_plugins()) : 0;

    $rev = ['total_revenue' => 0.0, 'paid_orders' => 0, 'pending_withdrawals' => 0];
    if (is_file(__DIR__ . '/PayFlowWorkspace.php')) {
        require_once __DIR__ . '/PayFlowWorkspace.php';
        if (function_exists('pf_revenue_summary')) {
            try { $rev = array_merge($rev, (array)pf_revenue_summary()); } catch (\Throwable $e) {}
        }
    }

    return [
        'payflow' => [
            'revenue'             => (float)($rev['total_revenue'] ?? ($rev['net_revenue'] ?? 0)),
            'paid_orders'         => (int)($rev['paid_orders'] ?? 0),
            'offers'              => count($offers),
            'pending_withdrawals' => (int)($rev['pending_withdrawals'] ?? 0),
        ],
        'learnflow' => [
            'courses' => count($courses),
            'events'  => count($events),
        ],
        'crm' => [
            'leads' => count($leads),
        ],
        'ecosystem' => [
            'bundled_plugins' => $bundledPlugins,
            'adapted_plugins' => count($ecoPlugins),
            'free_plugins'    => $freeEco,
            'paid_plugins'    => $paidEco,
            'open_invites'    => $openInvites,
        ],
    ];
}
