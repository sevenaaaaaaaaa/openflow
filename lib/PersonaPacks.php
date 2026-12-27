<?php
declare(strict_types=1);
/**
 * PersonaPacks —— V5 五类目标人群启动包（Persona Pack）注册表与工作空间装配器
 *
 * 每类人群都有：真实痛点、必通商用闭环、5 分钟首胜步骤、独立配额、演示数据种子与可直达的工作台入口。
 * 本文件只负责定义与向隔离 workspace 的 tenant 目录装配数据；邀请/租户生命周期在 InviteWorkspace / WorkspaceTenancy。
 */

require_once __DIR__ . '/WorkspaceTenancy.php';

if (!function_exists('persona_pack_ids')) {

    /** @return list<string> */
    function persona_pack_ids(): array
    {
        return ['opc', 'creator', 'b2b', 'global', 'smb'];
    }

    /**
     * 5 类人群包完整定义（唯一真源）
     *
     * @return array<string,array<string,mixed>>
     */
    function persona_pack_defs(): array
    {
        $baseQuota = [
            'articles'      => 60,
            'landing_pages' => 12,
            'contacts'      => 1000,
            'mcp_tokens'    => 5,
            'members'       => 200,
            'orders'        => 100,
            'storage_mb'    => 512,
        ];

        $packs = [];

        // ① OPC 一人公司包
        $packs['opc'] = [
            'id'       => 'opc',
            'code'     => 'OPC',
            'emoji'    => '🧑‍💻',
            'name'     => 'OPC 一人公司包',
            'persona'  => '个人公司（OPC）',
            'tagline'  => '一个人 + AI Agent，把内容、落地页、收款与复购跑成一条闭环',
            'pain'     => '一个人身兼写手、销售、客服、财务，没精力折腾复杂工具',
            'summary'  => 'Studio 驾驶舱 + MFlow + WebsFlow + PayFlow + 结业/复购裂变',
            'flows'    => ['mflow', 'websflow', 'payflow', 'learnflow', 'inflow', 'prodeck'],
            'modules'  => [
                ['label' => 'Studio 驾驶舱',    'href' => '/studio',           'hint' => '今日主线 / 超级驾驶舱'],
                ['label' => 'MFlow 内容工厂',   'href' => '/content-hub',      'hint' => '3 篇文章 + 排期'],
                ['label' => 'WebsFlow 落地页',  'href' => '/landing-pages',    'hint' => '卖品页一键成稿'],
                ['label' => 'PayFlow 收款',     'href' => '/commerce',         'hint' => '1 行收银按钮 + 自动交付'],
                ['label' => '结业与复购裂变',   'href' => '/distribution',     'hint' => '老客复购 / 分销码'],
            ],
            'first_win' => [
                ['key' => 'content',  'label' => '1. 本地 Agent 经 MCP 写 3 篇内容', 'href' => '/content-hub',  'hint' => '用 MCP article_create 连续产出 3 篇草稿，再在 MFlow 一键发布'],
                ['key' => 'landing',  'label' => '2. 一键生成卖品落地页',            'href' => '/landing-pages','hint' => '选 saas-growth 模板，把产品卖点与评价区块补上'],
                ['key' => 'checkout', 'label' => '3. 挂 1 行收银按钮收款',           'href' => '/commerce',     'hint' => 'PayFlow 创建商品并绑定 1 行收银按钮 / 收款链接'],
                ['key' => 'deliver',  'label' => '4. 自动交付权益并发送欢迎邮件',     'href' => '/automation',   'hint' => '订单支付事件自动触发权益开通 + 欢迎邮件'],
                ['key' => 'review',   'label' => '5. 满 7 天看周复盘单',             'href' => '/insights?tab=reports', 'hint' => '在 inFlow / ProDeck 核对内容-访客-订单漏斗'],
            ],
            'golden_journey' => [
                ['step' => 1, 'key' => 'mcp_write_3_articles', 'title' => '本地 Agent 经 MCP 写 3 篇内容',    'route' => '/content-hub',  'contract' => 'mflow'],
                ['step' => 2, 'key' => 'landing_page',         'title' => '一键生成卖品落地页',             'route' => '/landing-pages','contract' => 'websflow'],
                ['step' => 3, 'key' => 'one_line_checkout',    'title' => '挂 1 行收银按钮收款',            'route' => '/commerce',     'contract' => 'payflow'],
                ['step' => 4, 'key' => 'entitlement_email',    'title' => '自动交付权益与发欢迎邮件',       'route' => '/automation',   'contract' => 'payflow'],
                ['step' => 5, 'key' => 'weekly_review',        'title' => '满 7 天看周复盘单',              'route' => '/insights?tab=reports', 'contract' => 'inflow'],
            ],
            'quota' => array_merge($baseQuota, ['articles' => 80, 'landing_pages' => 15, 'contacts' => 1500, 'members' => 300]),
            'settings' => [
                'locale'              => 'zh-CN',
                'timezone'            => 'Asia/Shanghai',
                'currency'            => 'CNY',
                'multilang_enabled'   => false,
                'multilang_default'   => 'zh-CN',
                'multilang_languages' => 'zh-CN,en',
                'theme'               => 'default',
            ],
            'integrations' => ['mcp', 'smtp', 'payment_cn'],
            'demo' => [
                'articles' => [
                    ['title' => '一个人开公司，先跑通哪条增长闭环？', 'slug' => 'opc-first-loop', 'lang' => 'zh-CN', 'category' => '创业方法', 'excerpt' => '用 TIPS 把内容、落地页、收款与复购串成一条最小可跑闭环。'],
                    ['title' => '把 3 篇文章变成一张会收钱的卖品页', 'slug' => 'opc-content-to-checkout', 'lang' => 'zh-CN', 'category' => '实战拆解', 'excerpt' => '从 MFlow 产出到 WebsFlow 卖品页，再到 PayFlow 收银按钮的完整路径。'],
                    ['title' => '一人公司的 7 天周复盘模板', 'slug' => 'opc-weekly-review', 'lang' => 'zh-CN', 'category' => '增长复盘', 'excerpt' => '每周只看四个数：内容产出、访客、线索、首单。'],
                ],
                'landing_page' => ['slug' => 'opc-starter', 'title' => 'OPC 一人公司启动包', 'template' => 'saas-growth', 'headline' => '一个人也能跑通增长闭环', 'sub' => '内容 → 落地页 → 收款 → 自动交付，一次搭好', 'cta' => '立即领取启动包'],
                'product' => ['slug' => 'opc-starter-kit', 'name' => 'OPC 增长启动包', 'price' => 299, 'currency' => 'CNY', 'delivery' => 'license'],
                'leads' => [
                    ['name' => '演示线索 · 林', 'email' => 'demo-lead-1@example.test', 'source' => 'demo-landing', 'utm_campaign' => 'opc-demo', 'score' => 62],
                    ['name' => '演示线索 · 周', 'email' => 'demo-lead-2@example.test', 'source' => 'demo-landing', 'utm_campaign' => 'opc-demo', 'score' => 78],
                ],
                'order' => ['order_no' => 'DEMO-OPC-001', 'email' => 'demo-buyer@example.test', 'product_slug' => 'opc-starter-kit', 'amount' => 299, 'currency' => 'CNY', 'status' => 'paid', 'channel' => 'manual'],
            ],
        ];

        // ② 达人变现（Creator）
        $packs['creator'] = [
            'id'       => 'creator',
            'code'     => 'CREATOR',
            'emoji'    => '🎬',
            'name'     => '达人变现包',
            'persona'  => '达人 / 创作者',
            'tagline'  => '个人主页 + 学院 + 会员/咨询 + 分佣，让粉丝资产沉淀在自己手里',
            'pain'     => '粉丝散在各平台、缺私域沉淀，卖课/资料/咨询/社群要拼 5 个工具',
            'summary'  => '魔块个人主页/H5 + LearnFlow 学院 + PayFlow 会员/订阅/咨询 + /partner 分佣',
            'flows'    => ['websflow', 'learnflow', 'payflow', 'userloop', 'mflow', 'inflow'],
            'modules'  => [
                ['label' => '个人主页 / H5',   'href' => '/landing-pages',      'hint' => '聚合主页 + 领资料页'],
                ['label' => 'LearnFlow 学院',  'href' => '/manage-courses',     'hint' => '课程 / 训练营 / 1v1 咨询'],
                ['label' => '会员与订阅',      'href' => '/membership',         'hint' => '付费专栏 / 会员订阅'],
                ['label' => '粉丝沉淀 UserLoop','href' => '/automation',        'hint' => '留资自动进培育旅程'],
                ['label' => '分销与佣金',      'href' => '/distribution',       'hint' => '老学员自动生成分销码'],
            ],
            'first_win' => [
                ['key' => 'homepage',  'label' => '1. 搭建达人聚合主页与领资料页', 'href' => '/landing-pages', 'hint' => '一个主页聚合课程/咨询/资料入口，领资料页留邮箱'],
                ['key' => 'userloop',  'label' => '2. 粉丝留资自动沉淀进 UserLoop', 'href' => '/automation',    'hint' => '表单提交后自动进 CDP 分群并触发欢迎序列'],
                ['key' => 'sell',      'label' => '3. 售卖课程 / 1v1 咨询 / 付费专栏', 'href' => '/manage-courses', 'hint' => '在 LearnFlow 与 PayFlow 上架三类商品'],
                ['key' => 'referral',  'label' => '4. 老学员自动生成分销码带新赚佣金', 'href' => '/distribution', 'hint' => '支付成功后按 ref_code 记录冻结佣金，学员可查 /partner'],
            ],
            'golden_journey' => [
                ['step' => 1, 'key' => 'creator_homepage',      'title' => '搭建达人聚合主页与领资料页', 'route' => '/landing-pages',  'contract' => 'websflow'],
                ['step' => 2, 'key' => 'lead_to_userloop',      'title' => '粉丝留资沉淀进 UserLoop',   'route' => '/automation',     'contract' => 'userloop'],
                ['step' => 3, 'key' => 'sell_course_consult',   'title' => '售卖课程 / 1v1 咨询 / 付费专栏', 'route' => '/manage-courses', 'contract' => 'learnflow'],
                ['step' => 4, 'key' => 'student_referral',      'title' => '老学员分销码带新赚佣金',    'route' => '/distribution',   'contract' => 'payflow'],
            ],
            'quota' => array_merge($baseQuota, ['articles' => 50, 'landing_pages' => 20, 'contacts' => 5000, 'members' => 2000, 'orders' => 500]),
            'settings' => [
                'locale'              => 'zh-CN',
                'timezone'            => 'Asia/Shanghai',
                'currency'            => 'CNY',
                'multilang_enabled'   => false,
                'multilang_default'   => 'zh-CN',
                'multilang_languages' => 'zh-CN,en',
                'theme'               => 'default',
            ],
            'integrations' => ['mcp', 'smtp', 'payment_cn', 'partner'],
            'demo' => [
                'articles' => [
                    ['title' => '把粉丝从平台搬回自己主页的 3 个动作', 'slug' => 'creator-own-homepage', 'lang' => 'zh-CN', 'category' => '达人运营', 'excerpt' => '先给一个不可拒绝的领资料理由，再用主页承接课程与咨询。'],
                    ['title' => '一套内容如何同时卖课、咨询和专栏', 'slug' => 'creator-three-offers', 'lang' => 'zh-CN', 'category' => '产品设计', 'excerpt' => '低客单资料、中客单课程、高客单 1v1 的组合方式。'],
                    ['title' => '老学员分销：让口碑变成可追踪的佣金', 'slug' => 'creator-referral', 'lang' => 'zh-CN', 'category' => '增长复盘', 'excerpt' => '每个学员一个分销码，成交自动记录并冻结结算。'],
                ],
                'landing_page' => ['slug' => 'creator-hub', 'title' => '达人个人主页 · 演示', 'template' => 'course-sales', 'headline' => '关注我，领取这份实战资料包', 'sub' => '课程 · 1v1 咨询 · 付费专栏，一次聚合', 'cta' => '免费领取资料'],
                'product' => ['slug' => 'creator-course-demo', 'name' => '达人实战课 · 演示', 'price' => 199, 'currency' => 'CNY', 'delivery' => 'course'],
                'course' => ['slug' => 'creator-launch-camp', 'title' => '7 天达人变现训练营', 'lessons' => 7, 'price' => 199],
                'leads' => [
                    ['name' => '演示粉丝 · 小夏', 'email' => 'demo-fan-1@example.test', 'source' => 'creator-hub', 'utm_campaign' => 'creator-demo', 'score' => 55],
                    ['name' => '演示粉丝 · 阿哲', 'email' => 'demo-fan-2@example.test', 'source' => 'creator-hub', 'utm_campaign' => 'creator-demo', 'score' => 81],
                ],
                'order' => ['order_no' => 'DEMO-CREATOR-001', 'email' => 'demo-student@example.test', 'product_slug' => 'creator-course-demo', 'amount' => 199, 'currency' => 'CNY', 'status' => 'paid', 'channel' => 'manual', 'ref_code' => 'CREATOR-DEMO'],
            ],
        ];

        // ③ 商业化公司（B2B / SaaS）
        $packs['b2b'] = [
            'id'       => 'b2b',
            'code'     => 'B2B',
            'emoji'    => '🏢',
            'name'     => '商业增长包',
            'persona'  => 'B2B / SaaS 商业化公司',
            'tagline'  => '投放页 → 归因/A/B → 线索公海打分 → 客户 360 报价 → 成单回传 CAPI',
            'pain'     => '线索分散、市场与销售扯皮、投放不知道哪个渠道真成单',
            'summary'  => 'WebsFlow 投放页 + inFlow 归因/A/B + UserLoop 培育 + EcoFlow CRM/报价单',
            'flows'    => ['websflow', 'inflow', 'userloop', 'payflow', 'mflow', 'prodeck'],
            'modules'  => [
                ['label' => 'WebsFlow 投放页',   'href' => '/landing-pages',      'hint' => 'UTM 落地页 + 表单留资'],
                ['label' => 'inFlow 归因 / A/B', 'href' => '/insights?tab=insight', 'hint' => '多触点归因 + 实验'],
                ['label' => 'UserLoop 线索培育', 'href' => '/automation',         'hint' => '按阶段自动培育'],
                ['label' => 'EcoFlow CRM',       'href' => '/crm',                'hint' => '线索公海 + 打分'],
                ['label' => '客户 360 与报价',   'href' => '/person',             'hint' => '定制报价链接 / 收款链接'],
            ],
            'first_win' => [
                ['key' => 'landing',  'label' => '1. 投放带 UTM 参数的落地页',      'href' => '/landing-pages', 'hint' => '每个渠道一条 UTM，表单提交自动带来源'],
                ['key' => 'crm',      'label' => '2. 访客留资自动进 CRM 公海并打分', 'href' => '/crm',           'hint' => '按漏斗阶段与行为自动评分、分配销售'],
                ['key' => 'quote',    'label' => '3. 客户 360° 查看路径并发送报价链接', 'href' => '/person',      'hint' => '把这条报价链接发给客户，带到期时间与收款'],
                ['key' => 'attribution', 'label' => '4. 成单回传 CAPI 与多触点归因', 'href' => '/insights?tab=insight', 'hint' => '支付成功回传广告转化 API，渠道 ROI 可核验'],
            ],
            'golden_journey' => [
                ['step' => 1, 'key' => 'utm_landing',           'title' => '投放带 UTM 落地页',                    'route' => '/landing-pages', 'contract' => 'websflow'],
                ['step' => 2, 'key' => 'crm_lead_score',        'title' => '访客留资自动进 CRM 公海并打分',        'route' => '/crm',           'contract' => 'inflow'],
                ['step' => 3, 'key' => 'customer_360_quote',    'title' => '销售看客户 360° 与路径发定制报价链接', 'route' => '/person',        'contract' => 'userloop'],
                ['step' => 4, 'key' => 'win_capi_attribution',  'title' => '成单回传广告 CAPI 与多触点归因',       'route' => '/insights?tab=insight', 'contract' => 'inflow'],
            ],
            'quota' => array_merge($baseQuota, ['articles' => 120, 'landing_pages' => 40, 'contacts' => 10000, 'members' => 1000, 'orders' => 1000, 'storage_mb' => 2048]),
            'settings' => [
                'locale'              => 'zh-CN',
                'timezone'            => 'Asia/Shanghai',
                'currency'            => 'CNY',
                'multilang_enabled'   => false,
                'multilang_default'   => 'zh-CN',
                'multilang_languages' => 'zh-CN,en',
                'theme'               => 'default',
            ],
            'integrations' => ['mcp', 'smtp', 'crm', 'capi', 'payment_cn'],
            'demo' => [
                'articles' => [
                    ['title' => 'B2B 投放页如何做到线索可归因', 'slug' => 'b2b-utm-landing', 'lang' => 'zh-CN', 'category' => 'B2B 增长', 'excerpt' => '从 UTM 到 CRM 公海到报价链接的一条可核验路径。'],
                    ['title' => '销售和市场不再扯皮：一张客户 360° 路径图', 'slug' => 'b2b-customer-360', 'lang' => 'zh-CN', 'category' => '销售运营', 'excerpt' => '把内容触点、表单、邮件、报价和成交放在同一条时间线上。'],
                    ['title' => '成单后回传 CAPI：让投放模型学会找对客户', 'slug' => 'b2b-capi-loop', 'lang' => 'zh-CN', 'category' => '归因与投放', 'excerpt' => '支付成功事件回传广告平台，多触点归因反哺预算分配。'],
                ],
                'landing_page' => ['slug' => 'b2b-demo-utm', 'title' => 'B2B 增长方案 · 演示投放页', 'template' => 'lead-magnet', 'headline' => '把每一条线索变成可追踪的商机', 'sub' => '落地页 → CRM → 报价 → 归因，一个后台跑通', 'cta' => '预约演示'],
                'product' => ['slug' => 'b2b-growth-plan', 'name' => '商业增长年度方案', 'price' => 19800, 'currency' => 'CNY', 'delivery' => 'service'],
                'leads' => [
                    ['name' => '演示客户 · 某 SaaS A', 'email' => 'demo-b2b-1@example.test', 'source' => 'google-ads', 'utm_campaign' => 'b2b-q4', 'score' => 74],
                    ['name' => '演示客户 · 某 SaaS B', 'email' => 'demo-b2b-2@example.test', 'source' => 'linkedin', 'utm_campaign' => 'b2b-q4', 'score' => 88],
                ],
                'order' => ['order_no' => 'DEMO-B2B-001', 'email' => 'demo-b2b-buyer@example.test', 'product_slug' => 'b2b-growth-plan', 'amount' => 19800, 'currency' => 'CNY', 'status' => 'paid', 'channel' => 'manual', 'campaign_id' => 'b2b-q4', 'utm_source' => 'google-ads'],
            ],
        ];

        // ④ 出海公司（Global）
        $packs['global'] = [
            'id'       => 'global',
            'code'     => 'GLOBAL',
            'emoji'    => '🌍',
            'name'     => '出海增长包',
            'persona'  => '出海公司（Global）',
            'tagline'  => '10 语种内容 + GEO AI 引用优化 + 合规同意 + Stripe/加密收款 + 高送达邮件',
            'pain'     => '多语种内容成本高、海外合规（GDPR/退订/SPF-DKIM）、Stripe/PayPal 国际收款',
            'summary'  => 'MFlow 10 语言 + GEO AI 引用优化 + 英文/日文前端主题 + Stripe/Crypto + 邮件送达率护栏',
            'flows'    => ['mflow', 'websflow', 'payflow', 'userloop', 'inflow', 'learnflow'],
            'modules'  => [
                ['label' => 'MFlow 多语种内容',   'href' => '/content-i18n',          'hint' => '10 语种重写与发布'],
                ['label' => 'GEO AI 引用优化',    'href' => '/geo',                   'hint' => '监控海外 AI 搜索引用缺口'],
                ['label' => '主题与多语言',       'href' => '/languages',             'hint' => '英文 / 日文主题与语言包'],
                ['label' => 'PayFlow 国际收款',   'href' => '/commerce',              'hint' => 'Stripe / PayPal / USDT'],
                ['label' => '邮件送达率护栏',     'href' => '/email-deliverability',  'hint' => 'SPF / DKIM / DMARC + 退订'],
                ['label' => '隐私同意与 GDPR',    'href' => '/consent',               'hint' => 'Cookie Consent + 数据保留'],
            ],
            'first_win' => [
                ['key' => 'i18n',     'label' => '1. 一键 10 语种本地化重写并发布', 'href' => '/content-i18n',         'hint' => '挑选 1 篇英文主稿，扩展成 10 语种内容'],
                ['key' => 'geo',      'label' => '2. 监控海外 AI 搜索引用缺口',     'href' => '/geo',                  'hint' => '看 AI 引用缺口与被引用页面，补可引用结构'],
                ['key' => 'consent',  'label' => '3. 国际合规 Cookie Consent + 英文落地页', 'href' => '/consent',      'hint' => '开启 explicit 同意门 + 英文落地页'],
                ['key' => 'payments', 'label' => '4. Stripe 订阅收款与 Resend/SMTP 高送达触达', 'href' => '/commerce', 'hint' => '配置 Stripe/Crypto 订阅 + SPF/DKIM 发信'],
            ],
            'golden_journey' => [
                ['step' => 1, 'key' => 'multilingual_publish',    'title' => '一键 10 语种本地化重写发布',       'route' => '/content-i18n',         'contract' => 'mflow'],
                ['step' => 2, 'key' => 'geo_citation_gap',        'title' => '监控海外 AI 搜索引用缺口',         'route' => '/geo',                  'contract' => 'mflow'],
                ['step' => 3, 'key' => 'gdpr_consent_landing',    'title' => '国际合规 Consent + 英文落地页',    'route' => '/consent',              'contract' => 'websflow'],
                ['step' => 4, 'key' => 'stripe_subscription_email', 'title' => 'Stripe 订阅收款与 Resend/SMTP 触达', 'route' => '/commerce',          'contract' => 'payflow'],
            ],
            'quota' => array_merge($baseQuota, ['articles' => 200, 'landing_pages' => 40, 'contacts' => 10000, 'members' => 2000, 'orders' => 1000, 'storage_mb' => 2048]),
            'settings' => [
                'locale'              => 'en',
                'timezone'            => 'UTC',
                'currency'            => 'USD',
                'multilang_enabled'   => true,
                'multilang_default'   => 'en',
                'multilang_languages' => 'en,ja,ko,zh-CN,zh-TW,es,pt,fr,de,ru',
                'theme'               => 'default',
                'consent'             => ['mode' => 'explicit', 'retention_days' => 365, 'banner_text' => 'We use cookies to improve content and experience.'],
            ],
            'integrations' => ['mcp', 'smtp', 'stripe', 'crypto', 'gdpr', 'geo'],
            'demo' => [
                'articles' => [
                    ['title' => 'How solo founders run a full growth loop with AI agents', 'slug' => 'global-growth-loop-en', 'lang' => 'en', 'category' => 'Global Growth', 'excerpt' => 'A practical playbook from content to checkout across 10 languages.'],
                    ['title' => '現地語で届ける：10言語コンテンツ運用の始め方', 'slug' => 'global-growth-loop-ja', 'lang' => 'ja', 'category' => 'グローバル成長', 'excerpt' => '多言語のリライトと公開をひとつの流れに。'],
                    ['title' => 'GEO: getting cited by AI search in overseas markets', 'slug' => 'global-geo-citation-en', 'lang' => 'en', 'category' => 'GEO', 'excerpt' => 'Structure pages so answer engines can quote you with confidence.'],
                ],
                'landing_page' => ['slug' => 'global-demo-en', 'title' => 'Global Growth Pack · Demo', 'template' => 'saas-growth', 'headline' => 'Launch in 10 languages with compliant checkout', 'sub' => 'Localize, publish, consent, subscribe — from one workspace', 'cta' => 'Start free trial'],
                'product' => ['slug' => 'global-growth-subscription', 'name' => 'Global Growth Monthly', 'price' => 49, 'currency' => 'USD', 'delivery' => 'subscription', 'interval_days' => 30],
                'leads' => [
                    ['name' => 'Demo Lead · Ava', 'email' => 'demo-global-1@example.test', 'source' => 'google-global', 'utm_campaign' => 'global-demo', 'score' => 71],
                    ['name' => 'Demo Lead · Ken', 'email' => 'demo-global-2@example.test', 'source' => 'ai-citation', 'utm_campaign' => 'global-demo', 'score' => 86],
                ],
                'order' => ['order_no' => 'DEMO-GLOBAL-001', 'email' => 'demo-global-buyer@example.test', 'product_slug' => 'global-growth-subscription', 'amount' => 49, 'currency' => 'USD', 'status' => 'paid', 'channel' => 'stripe', 'interval_days' => 30],
            ],
        ];

        // ⑤ 国内小型公司（SMB）
        $packs['smb'] = [
            'id'       => 'smb',
            'code'     => 'SMB',
            'emoji'    => '🏪',
            'name'     => '国内小微增长包',
            'persona'  => '国内小型公司（SMB）',
            'tagline'  => '微信生态活码引流 + 支付宝/微信收款 + 国内加速 + 中文行业落地页模板',
            'pain'     => '需要微信生态（公众号/企微）、支付宝/微信收款、国内访问速度、上手门槛低',
            'summary'  => '微信生态通道 + 支付宝/微信收款 + 国内 CDN/R2 静态加速 + 中文行业落地页模板',
            'flows'    => ['websflow', 'mflow', 'userloop', 'payflow', 'inflow'],
            'modules'  => [
                ['label' => '公众号 / 企微活码',   'href' => '/wechat-mp',          'hint' => '活码引流 + 扫码留资'],
                ['label' => '微信模板消息 / 企微', 'href' => '/wechat-messages',    'hint' => '模板消息与企微跟进'],
                ['label' => '支付宝 / 微信收款',   'href' => '/payment-settings',   'hint' => '买断或会员订阅'],
                ['label' => '国内 CDN / R2 加速',  'href' => '/cloudflare',         'hint' => '静态资源加速与缓存'],
                ['label' => '中文行业落地页模板',  'href' => '/landing-pages',      'hint' => '教育 / 门店 / 服务行业模板'],
                ['label' => '营收与复购看板',      'href' => '/ecom-reports',       'hint' => '一屏看营收与复购'],
            ],
            'first_win' => [
                ['key' => 'wechat_qr',  'label' => '1. 公众号/企微活码引流 + 扫码留资', 'href' => '/wechat-mp',       'hint' => '生成带渠道参数的活码与留资表单'],
                ['key' => 'followup',   'label' => '2. 微信模板消息 / 企微跟进',       'href' => '/wechat-messages', 'hint' => '扫码后自动打招呼、发资料、邀约到店'],
                ['key' => 'payment',    'label' => '3. 支付宝 / 微信支付买断或会员订阅', 'href' => '/payment-settings','hint' => '配置支付宝/微信商户，生成 1 行收款码'],
                ['key' => 'dashboard',  'label' => '4. 后台一屏看营收与复购',           'href' => '/ecom-reports',    'hint' => '按日/周查看营收、复购与沉默客户'],
            ],
            'golden_journey' => [
                ['step' => 1, 'key' => 'wechat_qr_lead',       'title' => '公众号/企微活码引流 + 扫码留资', 'route' => '/wechat-mp',       'contract' => 'websflow'],
                ['step' => 2, 'key' => 'wecom_followup',       'title' => '微信模板消息/企微跟进',          'route' => '/wechat-messages', 'contract' => 'userloop'],
                ['step' => 3, 'key' => 'cn_payment',           'title' => '支付宝/微信支付买断或会员订阅',  'route' => '/payment-settings','contract' => 'payflow'],
                ['step' => 4, 'key' => 'revenue_repurchase',   'title' => '后台一屏看营收与复购',           'route' => '/ecom-reports',    'contract' => 'inflow'],
            ],
            'quota' => array_merge($baseQuota, ['articles' => 50, 'landing_pages' => 15, 'contacts' => 3000, 'members' => 1000, 'orders' => 500]),
            'settings' => [
                'locale'              => 'zh-CN',
                'timezone'            => 'Asia/Shanghai',
                'currency'            => 'CNY',
                'multilang_enabled'   => false,
                'multilang_default'   => 'zh-CN',
                'multilang_languages' => 'zh-CN',
                'theme'               => 'default',
            ],
            'integrations' => ['smtp', 'wechat_mp', 'wecom', 'payment_cn', 'r2'],
            'demo' => [
                'articles' => [
                    ['title' => '门店活码引流：扫码 3 步留资到企微', 'slug' => 'smb-wechat-qr-lead', 'lang' => 'zh-CN', 'category' => '微信运营', 'excerpt' => '把店内/朋友圈流量沉到自己的客户池。'],
                    ['title' => '小微商家如何用一套系统收会员费', 'slug' => 'smb-membership', 'lang' => 'zh-CN', 'category' => '会员复购', 'excerpt' => '支付宝/微信收款与会员到期提醒一体配置。'],
                    ['title' => '每周只看 3 个数：营收、复购、沉默客户', 'slug' => 'smb-revenue-dashboard', 'lang' => 'zh-CN', 'category' => '经营看板', 'excerpt' => '用复购看板找到最该回访的那批人。'],
                ],
                'landing_page' => ['slug' => 'smb-demo-store', 'title' => '本地门店活动页 · 演示', 'template' => 'service-booking', 'headline' => '扫码领到店福利，加企微预约', 'sub' => '活码留资 → 企微跟进 → 支付宝/微信收款', 'cta' => '扫码预约'],
                'product' => ['slug' => 'smb-membership-card', 'name' => '门店会员季卡', 'price' => 399, 'currency' => 'CNY', 'delivery' => 'membership'],
                'leads' => [
                    ['name' => '演示到店客 · 王女士', 'email' => 'demo-smb-1@example.test', 'source' => 'wechat-qr', 'utm_campaign' => 'smb-demo', 'score' => 66],
                    ['name' => '演示到店客 · 李先生', 'email' => 'demo-smb-2@example.test', 'source' => 'wechat-qr', 'utm_campaign' => 'smb-demo', 'score' => 79],
                ],
                'order' => ['order_no' => 'DEMO-SMB-001', 'email' => 'demo-smb-buyer@example.test', 'product_slug' => 'smb-membership-card', 'amount' => 399, 'currency' => 'CNY', 'status' => 'paid', 'channel' => 'alipay_rsa2'],
            ],
        ];

        return $packs;
    }

    /** @return array<string,mixed>|null */
    function persona_pack_get(string $idOrCode): ?array
    {
        $key = strtolower(trim($idOrCode));
        $defs = persona_pack_defs();
        if (isset($defs[$key])) return $defs[$key];
        foreach ($defs as $id => $p) {
            if (strtoupper((string)$p['code']) === strtoupper(trim($idOrCode))) return $p;
        }
        return null;
    }

    /** @return array<int,array<string,mixed>> 5 类人群包公开摘要（无敏感数据） */
    function persona_packs_summary(): array
    {
        $out = [];
        foreach (persona_pack_defs() as $p) {
            $out[] = [
                'id'             => $p['id'],
                'code'           => $p['code'],
                'emoji'          => $p['emoji'],
                'name'           => $p['name'],
                'persona'        => $p['persona'],
                'tagline'        => $p['tagline'],
                'pain'           => $p['pain'],
                'summary'        => $p['summary'],
                'flows'          => $p['flows'],
                'modules'        => $p['modules'],
                'first_win'      => $p['first_win'],
                'golden_journey' => $p['golden_journey'],
                'quota'          => $p['quota'],
            ];
        }
        return $out;
    }

    /**
     * 将人群包 + 演示数据装配进隔离 workspace 的 tenant 目录
     *
     * @param array<string,mixed> $workspace
     * @return array{ok:bool,persona?:string,counts?:array<string,int>,files?:list<string>,error?:string}
     */
    function persona_pack_seed_tenant(string $workspaceId, string $packId, array $workspace, string $tenantDir): array
    {
        $pack = persona_pack_get($packId);
        if ($pack === null) return ['ok' => false, 'error' => 'unknown_persona_pack'];
        $tenantDir = rtrim($tenantDir, '/');
        foreach (['articles', 'launch', 'shop', 'profiles', 'uploads', 'db', 'lang'] as $sub) {
            @mkdir($tenantDir . '/' . $sub, 0750, true);
        }
        $now = date('c');
        $nowSql = date('Y-m-d H:i:s');
        $name = trim((string)($workspace['name'] ?? '')) ?: ($pack['name'] . ' 工作空间');
        $files = [];

        // 1) settings.json：人群包偏好 + 工作空间标识（显式已有值优先，仅补缺）
        $settingsFile = $tenantDir . '/settings.json';
        $settings = json_read($settingsFile);
        $settings = array_merge((array)$pack['settings'], $settings);
        $settings['site_name'] = $settings['site_name'] ?? $name;
        $settings['site_url'] = $settings['site_url'] ?? '';
        $settings['workspace_id'] = $workspaceId;
        $settings['persona_pack'] = $pack['id'];
        $settings['persona_name'] = $pack['name'];
        json_write($settingsFile, $settings);
        $files[] = 'settings.json';

        // 2) onboarding.json：首胜步骤 + 闭环剧本（供 onboarding 页与引导使用）
        $steps = [];
        foreach ((array)$pack['first_win'] as $i => $step) {
            $steps[] = array_merge($step, ['order' => $i + 1, 'done' => false]);
        }
        $onboarding = [
            'completed'          => false,
            'completed_at'       => '',
            'first_win_done_at'  => '',
            'workspace_id'       => $workspaceId,
            'persona_pack'       => $pack['id'],
            'persona_name'       => $pack['name'],
            'invite_code'        => (string)($workspace['invite_code'] ?? ''),
            'first_win_steps'    => $steps,
            'golden_journey'     => $pack['golden_journey'],
            'started_at'         => date('Y-m-d H:i:s'),
            'demo_seeded_at'     => $now,
        ];
        json_write($tenantDir . '/onboarding.json', $onboarding);
        $files[] = 'onboarding.json';

        // 3) articles/index.json：3 篇演示文章
        $articles = [];
        foreach ((array)($pack['demo']['articles'] ?? []) as $i => $a) {
            $slug = (string)($a['slug'] ?? ('demo-' . $pack['id'] . '-' . ($i + 1)));
            $ts = date('Y-m-d H:i:s', time() - (count((array)$pack['demo']['articles']) - $i) * 3600);
            $articles[] = [
                'id'           => 'demo-' . $pack['id'] . '-' . ($i + 1),
                'title'        => (string)($a['title'] ?? ('演示文章 ' . ($i + 1))),
                'slug'         => $slug,
                'excerpt'      => (string)($a['excerpt'] ?? ''),
                'content'      => "## " . (string)($a['title'] ?? '演示文章') . "\n\n" . (string)($a['excerpt'] ?? '') . "\n\n这是为「{$pack['name']}」预置的演示内容，可直接在 MFlow 中编辑或替换为你的第一条真实内容。\n",
                'status'       => 'published',
                'category'     => (string)($a['category'] ?? '增长实战'),
                'lang'         => (string)($a['lang'] ?? 'zh-CN'),
                'tags'         => [$pack['id'], '演示'],
                'author'       => (string)($workspace['owner_name'] ?? 'OpenFlow'),
                'cover'        => '',
                'is_demo'      => true,
                'created_at'   => $ts,
                'updated_at'   => $ts,
                'published_at' => $ts,
            ];
        }
        json_write($tenantDir . '/articles/index.json', $articles);
        $files[] = 'articles/index.json';

        // 4) leads.csv：演示线索（带 is_demo 标记，不进入真实漏斗统计）
        $leads = (array)($pack['demo']['leads'] ?? []);
        $fh = @fopen($tenantDir . '/leads.csv', 'w');
        if ($fh) {
            fputcsv($fh, ['name', 'email', 'phone', 'source', 'utm_campaign', 'score', 'created_at', 'is_demo']);
            foreach ($leads as $l) {
                fputcsv($fh, [
                    (string)($l['name'] ?? '演示线索'),
                    (string)($l['email'] ?? ''),
                    '',
                    (string)($l['source'] ?? 'demo'),
                    (string)($l['utm_campaign'] ?? ''),
                    (int)($l['score'] ?? 0),
                    $nowSql,
                    '1',
                ]);
            }
            fclose($fh);
            $files[] = 'leads.csv';
        }

        // 5) 演示落地页正式写入 tenant 独立 SQLite（WebsFlow 页面真实可见）
        $lp = (array)($pack['demo']['landing_page'] ?? []);
        $wfInserted = false;
        if (!empty($lp['slug'])) {
            try {
                $dbFile = $tenantDir . '/db/openflow.db';
                $pdo = new PDO('sqlite:' . $dbFile);
                $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
                $pdo->exec('PRAGMA journal_mode=WAL; PRAGMA busy_timeout=5000;');
                $pdo->exec("CREATE TABLE IF NOT EXISTS wf_pages (
                    id TEXT PRIMARY KEY, slug TEXT NOT NULL UNIQUE, title TEXT NOT NULL DEFAULT '',
                    template_id TEXT NOT NULL DEFAULT '', status TEXT NOT NULL DEFAULT 'draft',
                    hosted_url TEXT NOT NULL DEFAULT '', blocks_json TEXT NOT NULL DEFAULT '[]',
                    seo_json TEXT NOT NULL DEFAULT '{}', ab_experiment_id TEXT NOT NULL DEFAULT '',
                    views INTEGER NOT NULL DEFAULT 0, conversions INTEGER NOT NULL DEFAULT 0,
                    version INTEGER NOT NULL DEFAULT 1, created_at TEXT NOT NULL DEFAULT '', updated_at TEXT NOT NULL DEFAULT ''
                )");
                $pdo->exec("CREATE TABLE IF NOT EXISTS wf_snapshots (
                    id INTEGER PRIMARY KEY AUTOINCREMENT, page_id TEXT NOT NULL, version INTEGER NOT NULL,
                    note TEXT NOT NULL DEFAULT '', blocks_json TEXT NOT NULL DEFAULT '[]',
                    seo_json TEXT NOT NULL DEFAULT '{}', created_at TEXT NOT NULL DEFAULT ''
                )");
                $slug = preg_replace('/[^a-z0-9_-]+/i', '-', strtolower((string)$lp['slug'])) ?: ('demo-' . $pack['id']);
                $headline = (string)($lp['headline'] ?? $lp['title'] ?? $name);
                $sub = (string)($lp['sub'] ?? $pack['tagline']);
                $cta = (string)($lp['cta'] ?? '立即开始');
                $blocks = [
                    ['id' => 'blk_1_hero_split', 'type' => 'hero_split', 'label' => '双栏首屏 Hero', 'props' => ['h1' => $headline, 'sub' => $sub, 'cta' => $cta, 'cta_url' => '#lead-form'], 'audience' => []],
                    ['id' => 'blk_2_workflow_steps', 'type' => 'workflow_steps', 'label' => '四步落地流程', 'props' => ['title' => '从流量到收款的可执行路径', 'items' => array_map(static fn(array $s): string => (string)($s['title'] ?? ''), (array)$pack['golden_journey'])], 'audience' => []],
                    ['id' => 'blk_3_lead_form', 'type' => 'lead_form', 'label' => '留资表单', 'props' => ['title' => '领取演示资料 / 预约沟通', 'cta' => $cta], 'audience' => []],
                ];
                $seo = ['title' => (string)($lp['title'] ?? $name), 'desc' => $sub, 'og_image' => ''];
                $pageId = 'wfp_demo_' . $pack['id'];
                $pdo->prepare('INSERT OR REPLACE INTO wf_pages (id,slug,title,template_id,status,hosted_url,blocks_json,seo_json,ab_experiment_id,views,conversions,version,created_at,updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
                    ->execute([$pageId, $slug, (string)($lp['title'] ?? $name), (string)($lp['template'] ?? 'saas-growth'), 'published', '/api/plugin/websflow-builder/public?slug=' . $slug, json_encode($blocks, JSON_UNESCAPED_UNICODE), json_encode($seo, JSON_UNESCAPED_UNICODE), '', 0, 0, 1, $now, $now]);
                $pdo->prepare('INSERT INTO wf_snapshots (page_id,version,note,blocks_json,seo_json,created_at) VALUES (?,?,?,?,?,?)')
                    ->execute([$pageId, 1, 'persona demo seed', json_encode($blocks, JSON_UNESCAPED_UNICODE), json_encode($seo, JSON_UNESCAPED_UNICODE), $now]);
                $wfInserted = true;
                $files[] = 'db/openflow.db';
            } catch (\Throwable $e) {
                // 演示页写入失败不影响工作空间创建，元数据仍保留在 demo.json
            }
        }

        // 6) launch/demo.json：演示数据集元信息（所有演示数据统一标 is_demo / production_data=false）
        $product = (array)($pack['demo']['product'] ?? []);
        $order = (array)($pack['demo']['order'] ?? []);
        $demoMeta = [
            'dataset'         => 'demo',
            'production_data' => false,
            'workspace_id'    => $workspaceId,
            'persona_pack'    => $pack['id'],
            'persona_name'    => $pack['name'],
            'seeded_at'       => $now,
            'cards'           => [
                'persona'      => $pack['persona'],
                'tagline'      => $pack['tagline'],
                'summary'      => $pack['summary'],
                'golden_journey' => $pack['golden_journey'],
            ],
            'articles'        => count($articles),
            'landing_page'    => array_merge($lp, ['page_id' => $wfInserted ? ('wfp_demo_' . $pack['id']) : '', 'seeded' => $wfInserted]),
            'product'         => $product,
            'course'          => (array)($pack['demo']['course'] ?? []),
            'leads'           => count($leads),
            'order'           => $order,
            'files'           => $files,
        ];
        json_write($tenantDir . '/launch/demo.json', $demoMeta);
        $files[] = 'launch/demo.json';

        // 7) 演示订单仅作为 demo 数据留存（is_demo=true，不进入真实营收/漏斗）
        if ($order !== []) {
            $orders = json_read($tenantDir . '/shop/orders.json');
            $orders[$order['order_no'] ?? 'DEMO-ORDER'] = array_merge($order, [
                'id'         => (string)($order['order_no'] ?? 'DEMO-ORDER'),
                'is_demo'    => true,
                'created_at' => $now,
                'paid_at'    => $now,
            ]);
            json_write($tenantDir . '/shop/orders.json', $orders);
            $files[] = 'shop/orders.json';
        }

        // 8) 人群包剧本 Markdown（供项目档案与 Agent 共读）
        $md = "# {$pack['name']} 启动剧本\n\n> {$pack['tagline']}\n\n## 典型痛点\n{$pack['pain']}\n\n## 商用闭环\n";
        foreach ((array)$pack['golden_journey'] as $g) {
            $md .= ($g['step'] ?? '') . ". **" . ($g['title'] ?? '') . "** → `" . ($g['route'] ?? '') . "`\n";
        }
        $md .= "\n## 5 分钟首胜\n";
        foreach ((array)$pack['first_win'] as $s) {
            $md .= "- " . ($s['label'] ?? '') . "：{$s['hint']}\n";
        }
        file_put_contents($tenantDir . '/launch/persona-playbook.md', $md, LOCK_EX);
        $files[] = 'launch/persona-playbook.md';

        return [
            'ok'      => true,
            'persona' => $pack['id'],
            'counts'  => [
                'articles' => count($articles),
                'landing_pages' => $wfInserted ? 1 : 0,
                'leads'    => count($leads),
                'orders'   => $order !== [] ? 1 : 0,
            ],
            'files'   => $files,
        ];
    }
}
