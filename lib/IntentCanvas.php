<?php
declare(strict_types=1);
/**
 * OpenFlow V1 · Intent-to-Canvas 核心引擎（lib/IntentCanvas.php）
 *
 * 核心范式（Studio 模式的真正意义）：
 *   用户描述一句具体需求（不管来自 Studio 全局还是五大 TIPS 入口）
 *   → AI/规则引擎直接在下方画布编排出当前后台真实的「可执行能力节点链」
 *   → 画布下方同时呈现「备选扩展能力池」（随时一键 ＋ 挂上画布）
 *   → 用户直接在画布节点里完成基础配置并执行真实后台动作
 *   → 一键「保存为编排记录」（CanvasSystem + FlowWorkspace，不会自动运行）或「另存为 Loop 定义」（LoopLifecycle）
 *   → 需要更传统/更进阶的能力时，任意节点一键直达对应 TIPS 完整工作台精调。
 */

require_once __DIR__ . '/CanvasSystem.php';
require_once __DIR__ . '/LoopLifecycle.php';
require_once __DIR__ . '/AuditLog.php';

/**
 * 全后台 14 个真实可执行能力节点注册表（与 TIPS 五大引擎 1:1 对齐）
 *
 * @return array<string,array<string,mixed>>
 */
function ic_node_catalog(): array {
    return [
        // ── T · 触达（风媒 MFlow）──
        'mflow_draft' => [
            'id'        => 'mflow_draft',
            'area'      => 'touch',
            'engine'    => '风媒 MFlow',
            'icon'      => '✍️',
            'title'     => '创建内容选题 / 草稿',
            'summary'   => '将选题或首篇内容送入风媒 MFlow 生产看板，支持排期、质检与 AI 续写',
            'deep_url'  => '/content-hub?tab=mflow',
            'deep_label'=> '进 MFlow 完整看板',
            'canvas_type' => 'publish_content',
            'keywords'  => ['写文章', '文章', '内容', '博客', '选题', '草稿', '文案', '创作', 'mflow', 'article', 'blog', 'content'],
            'fields'    => [
                ['name' => 'title', 'label' => '内容标题 / 选题', 'type' => 'text', 'placeholder' => '例如：2026 一人公司 AI 获客实战指南', 'required' => true],
                ['name' => 'category', 'label' => '栏目 / 标签', 'type' => 'text', 'placeholder' => '例如：增长实战', 'default' => '增长实战'],
                ['name' => 'excerpt', 'label' => '核心要点（选填）', 'type' => 'textarea', 'placeholder' => '写 1-2 句你想表达的核心观点'],
            ],
        ],
        'mflow_distribute' => [
            'id'        => 'mflow_distribute',
            'area'      => 'touch',
            'engine'    => '风媒 MFlow',
            'icon'      => '🚀',
            'title'     => '多平台内容分发',
            'summary'   => '为公众号 / 小红书 / 知乎 / X / LinkedIn 生成对应语调的分发任务并入队',
            'deep_url'  => '/content-hub?tab=mflow&sub=distributions',
            'deep_label'=> '进 MFlow 分发中心',
            'canvas_type' => 'publish_content',
            'keywords'  => ['分发', '多平台', '公众号', '小红书', '知乎', '推特', '社媒', '同步', '发布', 'distribute', 'social'],
            'fields'    => [
                ['name' => 'title', 'label' => '待分发主题', 'type' => 'text', 'placeholder' => '例如：产品上线首周复盘', 'required' => true],
                ['name' => 'channel', 'label' => '首选分发渠道', 'type' => 'select', 'options' => [
                    'wechat' => '微信公众号', 'xiaohongshu' => '小红书', 'zhihu' => '知乎', 'twitter' => 'X / Twitter', 'linkedin' => 'LinkedIn',
                ], 'default' => 'wechat'],
                ['name' => 'tone', 'label' => '表达风格', 'type' => 'text', 'placeholder' => '例如：专业干货 / 轻松口语', 'default' => '专业干货'],
            ],
        ],
        'mflow_seo_geo' => [
            'id'        => 'mflow_seo_geo',
            'area'      => 'touch',
            'engine'    => '风媒 MFlow',
            'icon'      => '🔎',
            'title'     => 'SEO 与 GEO AI 引用监测',
            'summary'   => '生成 RULES-10 强制环比 SEO 报告，并自动沉淀 GEO 核心监测词与改稿任务',
            'deep_url'  => '/content-hub?tab=seo',
            'deep_label'=> '进 SEO 与 GEO 中心',
            'canvas_type' => 'notify',
            'keywords'  => ['seo', 'geo', '搜索', '排名', '收录', '引用', '自然流量', '关键词', '出海', '多语言'],
            'fields'    => [
                ['name' => 'keyword', 'label' => '核心品牌 / 行业词', 'type' => 'text', 'placeholder' => '例如：AI 营销自动化', 'required' => true],
                ['name' => 'period', 'label' => '报告周期', 'type' => 'select', 'options' => ['weekly' => '本周环比周报', 'monthly' => '本月环比月报'], 'default' => 'weekly'],
            ],
        ],

        // ── T · 触达（魔块 WebsFlow）──
        'websflow_landing' => [
            'id'        => 'websflow_landing',
            'area'      => 'touch',
            'engine'    => '魔块 WebsFlow',
            'icon'      => '🧱',
            'title'     => '创建落地页 / H5',
            'summary'   => '从魔块 WebsFlow 成品模板一键生成高转化落地页，立刻拿到可分享预览链接',
            'deep_url'  => '/landing-pages?tab=studio',
            'deep_label'=> '进 WebsFlow 三栏工场',
            'canvas_type' => 'publish_content',
            'keywords'  => ['落地页', '活动页', 'h5', '投放', '专题页', '推广页', '获客页', 'landing', 'websflow'],
            'fields'    => [
                ['name' => 'title', 'label' => '落地页标题', 'type' => 'text', 'placeholder' => '例如：2026 春季增长训练营报名页', 'required' => true],
                ['name' => 'slug', 'label' => '页面路径 Slug（英文字母）', 'type' => 'text', 'placeholder' => '例如：spring-camp-2026'],
                ['name' => 'template_id', 'label' => '场景模板', 'type' => 'select', 'options' => [
                    'saas-growth' => 'SaaS 产品获客页', 'course-launch' => '课程 / 训练营招生页', 'lead-magnet' => '领资料留资页', 'event-reg' => '活动 / 直播报名页',
                ], 'default' => 'saas-growth'],
            ],
        ],
        'websflow_website' => [
            'id'        => 'websflow_website',
            'area'      => 'touch',
            'engine'    => '魔块 WebsFlow',
            'icon'      => '🏠',
            'title'     => '搭建品牌官网首页',
            'summary'   => '快速初始化品牌名称、定位标语与官网展示页，即刻完成独立站基础搭建',
            'deep_url'  => '/landing-pages?tab=site',
            'deep_label'=> '进站点页面编辑',
            'canvas_type' => 'publish_content',
            'keywords'  => ['网站', '官网', '建站', '搭建', '独立站', '主页', '品牌站', 'website', 'site'],
            'fields'    => [
                ['name' => 'site_name', 'label' => '网站 / 品牌名称', 'type' => 'text', 'placeholder' => '例如：星河增长实验室', 'required' => true],
                ['name' => 'tagline', 'label' => '一句话品牌定位', 'type' => 'text', 'placeholder' => '例如：帮小团队用 AI 跑通获客到成交'],
            ],
        ],
        'websflow_conversion' => [
            'id'        => 'websflow_conversion',
            'area'      => 'touch',
            'engine'    => '魔块 WebsFlow',
            'icon'      => '🧲',
            'title'     => '创建留资表单 / 转化组件',
            'summary'   => '生成一个可嵌入任意页面的留资/预约/领资料表单，提交后自动进线索库',
            'deep_url'  => '/landing-pages?tab=conversion',
            'deep_label'=> '进转化组件与目标',
            'canvas_type' => 'trigger',
            'keywords'  => ['表单', '留资', '线索收集', '预约', '弹窗', '转化', '收集', 'form', 'lead', 'conversion'],
            'fields'    => [
                ['name' => 'title', 'label' => '表单 / 组件名称', 'type' => 'text', 'placeholder' => '例如：领取《AI 获客手册》表单', 'required' => true],
                ['name' => 'type', 'label' => '转化类型', 'type' => 'select', 'options' => ['lead' => '咨询 / 预约线索', 'download' => '领资料下载', 'newsletter' => '邮件订阅'], 'default' => 'lead'],
            ],
        ],

        // ── I · 洞察（洞澜 inFlow）──
        'inflow_tracking' => [
            'id'        => 'inflow_tracking',
            'area'      => 'insight',
            'engine'    => '洞澜 inFlow',
            'icon'      => '📡',
            'title'     => '接入网站数据监测与埋点',
            'summary'   => '生成 1 行全站统计与行为埋点脚本，并实时检测当前站点是否已收到数据心跳',
            'deep_url'  => '/insights?tab=tracking',
            'deep_label'=> '进 inFlow 埋点与接入',
            'canvas_type' => 'trigger',
            'keywords'  => ['数据', '监测', '统计', '埋点', '分析', '归因', '流量', '访客', '热力图', 'cdp', 'inflow', 'analytics', 'track'],
            'fields'    => [
                ['name' => 'domain', 'label' => '要监测的网站域名（选填）', 'type' => 'text', 'placeholder' => '例如：example.com'],
            ],
        ],
        'inflow_segment' => [
            'id'        => 'inflow_segment',
            'area'      => 'insight',
            'engine'    => '洞澜 inFlow',
            'icon'      => '👥',
            'title'     => '一句话圈定目标人群',
            'summary'   => '用自然语言从 CDP 实时筛出目标客户群，直接供下游邮件/发券/广告使用',
            'deep_url'  => '/insights?tab=insight#audience',
            'deep_label'=> '进人群与标签体系',
            'canvas_type' => 'condition',
            'keywords'  => ['人群', '分群', '圈人', '画像', '标签', '活跃', '未付费', 'segment', 'audience'],
            'fields'    => [
                ['name' => 'query', 'label' => '自然语言人群条件', 'type' => 'text', 'placeholder' => '例如：近 7 天活跃未付费访客', 'default' => '近 7 天活跃未付费访客', 'required' => true],
            ],
        ],
        'inflow_ab_test' => [
            'id'        => 'inflow_ab_test',
            'area'      => 'insight',
            'engine'    => '洞澜 inFlow',
            'icon'      => '🧪',
            'title'     => '创建 A/B 转化对比实验',
            'summary'   => '对比两版标题、价格或 CTA 的真实转化率，自动做统计学显著性检验',
            'deep_url'  => '/insights?tab=insight#ab',
            'deep_label'=> '进 A/B 实验平台',
            'canvas_type' => 'split',
            'keywords'  => ['ab', 'a/b', '实验', '对比', '测试', '优化转化'],
            'fields'    => [
                ['name' => 'name', 'label' => '实验名称', 'type' => 'text', 'placeholder' => '例如：落地页首屏主标题 A/B 测试', 'required' => true],
                ['name' => 'metric', 'label' => '核心胜出指标', 'type' => 'select', 'options' => ['form_submit' => '表单留资率', 'purchase' => '付费成交率', 'click' => 'CTA 点击率'], 'default' => 'form_submit'],
            ],
        ],

        // ── P · 个性化（触级 UserLoop）──
        'userloop_email' => [
            'id'        => 'userloop_email',
            'area'      => 'personalize',
            'engine'    => '触级 UserLoop',
            'icon'      => '✉️',
            'title'     => '配置欢迎邮件 / 自动触达',
            'summary'   => '一键生成“提交表单/注册/购买 → 自动发送欢迎邮件并打标签”的自动化规则流',
            'deep_url'  => '/automation?tab=channels',
            'deep_label'=> '进 UserLoop 邮件与 LinkTo',
            'canvas_type' => 'send_email',
            'keywords'  => ['邮件', 'edm', 'newsletter', '发信', '欢迎信', '自动回复', '培育', '触达', '召回', '自动化', 'email', 'mail', 'userloop'],
            'fields'    => [
                ['name' => 'name', 'label' => '邮件流程名称', 'type' => 'text', 'placeholder' => '例如：新线索自动欢迎邮件', 'required' => true],
                ['name' => 'trigger', 'label' => '触发时机', 'type' => 'select', 'options' => ['form_submit' => '表单提交后', 'member_register' => '注册会员后', 'purchase' => '购买成交后'], 'default' => 'form_submit'],
                ['name' => 'subject', 'label' => '邮件主题', 'type' => 'text', 'placeholder' => '例如：欢迎！你的专属资料已备好', 'default' => '欢迎加入！这是为你准备的入门资料'],
            ],
        ],
        'userloop_wechat' => [
            'id'        => 'userloop_wechat',
            'area'      => 'personalize',
            'engine'    => '触级 UserLoop',
            'icon'      => '💬',
            'title'     => '微信 / 企微私域跟进',
            'summary'   => '配置新线索进入后自动企微提醒/服务号打标，承接国内私域转化',
            'deep_url'  => '/automation?tab=channels',
            'deep_label'=> '进触达渠道（微信/企微）',
            'canvas_type' => 'tag',
            'keywords'  => ['微信', '企微', '企业微信', '私域', '社群', '模板消息', 'wechat', 'wecom'],
            'fields'    => [
                ['name' => 'name', 'label' => '跟进流程名称', 'type' => 'text', 'placeholder' => '例如：企微新客承接与打标', 'required' => true],
                ['name' => 'tag', 'label' => '自动打上的客户标签', 'type' => 'text', 'placeholder' => '例如：私域高意向', 'default' => '私域新客'],
            ],
        ],

        // ── S · 销售与生态（EcoFlow）──
        'ecoflow_offer' => [
            'id'        => 'ecoflow_offer',
            'area'      => 'sales',
            'engine'    => '生态 EcoFlow · PayFlow',
            'icon'      => '💰',
            'title'     => '创建收款 Offer / 卖课变现',
            'summary'   => '一处定义课程、会员、咨询或数字商品价格与权益，立刻生成 1 行嵌入式购买按钮',
            'deep_url'  => '/commerce',
            'deep_label'=> '进 PayFlow 统一交易中心',
            'canvas_type' => 'notify',
            'keywords'  => ['收款', '变现', '卖课', '课程', '会员', '订阅', '商品', '付费', '成交', '订单', 'offer', 'pay', 'payflow', 'learnflow', '训练营'],
            'fields'    => [
                ['name' => 'title', 'label' => '商品 / 课程 / 会员名称', 'type' => 'text', 'placeholder' => '例如：年度会员权益包', 'required' => true],
                ['name' => 'price', 'label' => '售价 ¥', 'type' => 'number', 'placeholder' => '299', 'default' => '199'],
                ['name' => 'category', 'label' => '品类', 'type' => 'select', 'options' => ['digital' => '数字商品 / 资料', 'course' => '课程 / 训练营', 'membership' => '会员订阅', 'consultation' => '1v1 咨询', 'bundle' => '组合权益包'], 'default' => 'digital'],
            ],
        ],
        'ecoflow_crm' => [
            'id'        => 'ecoflow_crm',
            'area'      => 'sales',
            'engine'    => '生态 EcoFlow · CRM',
            'icon'      => '🤝',
            'title'     => '录入与跟进 CRM 客户线索',
            'summary'   => '将高意向客户录入 EcoFlow CRM 线索公海并自动串联客户 360° 全景档案',
            'deep_url'  => '/crm',
            'deep_label'=> '进 EcoFlow CRM 线索',
            'canvas_type' => 'stage',
            'keywords'  => ['crm', '线索', '商机', '销售', '客户', '报价', '大客户', '跟进', '公海'],
            'fields'    => [
                ['name' => 'name', 'label' => '客户姓名 / 公司', 'type' => 'text', 'placeholder' => '例如：张明（星云科技）', 'required' => true],
                ['name' => 'contact', 'label' => '邮箱 / 手机号 / 微信', 'type' => 'text', 'placeholder' => '例如：ming@company.com', 'required' => true],
                ['name' => 'note', 'label' => '需求备注', 'type' => 'text', 'placeholder' => '例如：咨询年度团队版'],
            ],
        ],
        'ecoflow_plugin' => [
            'id'        => 'ecoflow_plugin',
            'area'      => 'sales',
            'engine'    => '生态 EcoFlow · 插件生态',
            'icon'      => '🧩',
            'title'     => '接入外部工具 / AI 插件',
            'summary'   => '输入 GitHub / API / MCP 工具地址，AI 自动适配生成 v3 插件清单并挂载到对应环节',
            'deep_url'  => '/ecoflow?tab=ecosystem',
            'deep_label'=> '进 EcoFlow 插件生态',
            'canvas_type' => 'connection',
            'keywords'  => ['插件', '工具', 'mcp', '生态', 'github', '扩展', '集成', '接入', 'plugin', 'ecoflow'],
            'fields'    => [
                ['name' => 'name', 'label' => '外部工具名称', 'type' => 'text', 'placeholder' => '例如：飞书多维表格同步器', 'required' => true],
                ['name' => 'source_url', 'label' => 'GitHub 或 API 地址', 'type' => 'text', 'placeholder' => 'https://github.com/org/repo'],
            ],
        ],
    ];
}

/**
 * 各入口 Agent 画布展示配置（短标题 / 占位提示，控制在 16 字以内）。
 * 快捷意图统一留在 ic_quick_intents()，页面不再各自写长标题。
 *
 * @return array{title:string,placeholder:string}
 */
function ic_scope_config(string $scope = 'studio', string $page = ''): array {
    $map = [
        'studio' => [
            'title' => 'Agent 能力画布',
            'placeholder' => '描述你的业务需求，例如：做落地页收集潜客并自动发欢迎邮件…',
        ],
        'touch' => [
            'title' => '内容与触达 Agent',
            'placeholder' => '描述内容 / 分发 / SEO 或落地页需求…',
        ],
        'insight' => [
            'title' => '洞察 Agent',
            'placeholder' => '描述要监测的数据、分群或 A/B 实验…',
        ],
        'personalize' => [
            'title' => '自动化 Agent',
            'placeholder' => '描述要做的邮件 / 私域 / 自动触达…',
        ],
        'sales' => [
            'title' => '交易 Agent',
            'placeholder' => '描述收款 / 卖课 / CRM 或插件需求…',
        ],
    ];
    $pageMap = [
        'landing-pages' => [
            'title' => '落地页 Agent',
            'placeholder' => '描述要建的落地页、官网或表单…',
        ],
    ];
    $cfg = $pageMap[$page] ?? ($map[$scope] ?? $map['studio']);
    $cfg['title'] = mb_substr((string)$cfg['title'], 0, 16, 'UTF-8');
    return $cfg;
}

/**
 * 全局与各 TIPS 入口的快捷需求示例（一键填入即刻生成画布）
 *
 * @return list<array{label:string,intent:string}>
 */
function ic_quick_intents(string $scope = 'studio', string $page = ''): array {
    if ($scope === 'touch' && $page === 'landing-pages') {
        return [
            ['label' => '🧱 5 分钟出投放落地页', 'intent' => '用模板创建一个投放落地页并挂上留资表单'],
            ['label' => '🏠 搭建品牌官网首页', 'intent' => '快速搭建品牌官网并接上数据统计'],
            ['label' => '✍️ 写文章并多平台分发', 'intent' => '创建内容选题并分发到公众号和小红书'],
            ['label' => '🔎 做 SEO & GEO 搜索获客', 'intent' => '跑一次 SEO 和 GEO 引用体检并生成优化选题'],
        ];
    }
    $map = [
        'studio' => [
            ['label' => '🧱 做落地页获客 + 自动发欢迎邮件', 'intent' => '我想做一个落地页收集潜客，访客填完表后自动发一封欢迎邮件，并监测转化数据'],
            ['label' => '✍️ 多平台内容分发 + SEO/GEO', 'intent' => '我要写文章并分发到公众号和小红书，同时做 SEO 和 GEO 搜索排名监测'],
            ['label' => '📡 给现有网站加数据监测', 'intent' => '我只想先给现有官网接入访客数据监测和埋点，再圈出高意向未付费人群'],
            ['label' => '🏠 搭品牌官网 + 卖课/会员收款', 'intent' => '我要搭一个品牌官网，放上我的课程和会员 Offer 收款按钮开始变现'],
            ['label' => '✉️ 邮件培育 + CRM 线索跟进', 'intent' => '我要收集咨询线索进 CRM，并配置邮件自动化持续培育促进成交'],
        ],
        'touch' => [
            ['label' => '✍️ 写文章并多平台分发', 'intent' => '创建内容选题并分发到公众号和小红书'],
            ['label' => '🔎 做 SEO & GEO 搜索获客', 'intent' => '跑一次 SEO 和 GEO 引用体检并生成优化选题'],
            ['label' => '🧱 5 分钟出投放落地页', 'intent' => '用模板创建一个投放落地页并挂上留资表单'],
            ['label' => '🏠 搭建品牌官网首页', 'intent' => '快速搭建品牌官网并接上数据统计'],
        ],
        'insight' => [
            ['label' => '📡 接入全站统计与埋点', 'intent' => '给现有网站接入数据监测埋点并实时查看访客'],
            ['label' => '👥 一句话圈人 + 邮件转化', 'intent' => '圈出近 7 天活跃未付费访客并用邮件自动召回'],
            ['label' => '🧪 做落地页 A/B 测试', 'intent' => '对投放落地页发起 A/B 转化对比实验'],
        ],
        'personalize' => [
            ['label' => '✉️ 表单留资自动发欢迎信', 'intent' => '访客提交表单后自动发送欢迎邮件并跟进'],
            ['label' => '💬 微信/企微私域承接', 'intent' => '新线索进入后用企微和标签进行私域跟进'],
            ['label' => '👥 圈定人群定向发邮件', 'intent' => '先圈出活跃未付费人群，再配置邮件自动化转化'],
        ],
        'sales' => [
            ['label' => '💰 建商品 Offer 立刻开卖', 'intent' => '创建一个课程或会员 Offer 生成收款按钮，配落地页售卖'],
            ['label' => '🤝 录入并跟进 CRM 线索', 'intent' => '录入高意向客户进 CRM 并配置自动邮件跟进'],
            ['label' => '🧩 接入外部生态工具插件', 'intent' => '用 AI 自适应导入一个外部 GitHub 或 MCP 工具插件'],
        ],
    ];
    return $map[$scope] ?? $map['studio'];
}

/**
 * 意图 → 可执行能力画布编排（返回主画布节点链 + 下方备选扩展节点池）
 *
 * @return array<string,mixed>
 */
function ic_plan_from_intent(string $intent, string $scopeArea = ''): array {
    $catalog = ic_node_catalog();
    $cleanIntent = trim($intent);
    $lower = mb_strtolower($cleanIntent, 'UTF-8');

    $scores = [];
    foreach ($catalog as $id => $node) {
        $score = 0;
        foreach ((array)$node['keywords'] as $kw) {
            if ($kw !== '' && mb_stripos($lower, (string)$kw, 0, 'UTF-8') !== false) {
                $score += mb_strlen((string)$kw, 'UTF-8') >= 3 ? 12 : 8;
            }
        }
        if ($scopeArea !== '' && $scopeArea !== 'studio' && $node['area'] === $scopeArea) {
            $score += 2;
        }
        $scores[$id] = $score;
    }

    // 按命中分排序，选出高相关节点；若描述泛化则按场景给出默认闭环起手链
    arsort($scores);
    $picked = [];
    foreach ($scores as $id => $sc) {
        if ($sc >= 8 && count($picked) < 4) {
            $picked[] = $id;
        }
    }

    if (!$picked) {
        $defaultsByScope = [
            'touch'       => ['mflow_draft', 'mflow_distribute', 'websflow_landing'],
            'insight'     => ['inflow_tracking', 'inflow_segment', 'inflow_ab_test'],
            'personalize' => ['userloop_email', 'inflow_segment', 'userloop_wechat'],
            'sales'       => ['ecoflow_offer', 'ecoflow_crm', 'websflow_landing'],
        ];
        $picked = $defaultsByScope[$scopeArea] ?? ['websflow_landing', 'websflow_conversion', 'inflow_tracking', 'userloop_email'];
    } elseif (count($picked) === 1) {
        // 单点需求自动补齐 1 个最紧邻的上/下游协同节点，形成最小可跑通路径
        $companion = [
            'websflow_landing'    => 'websflow_conversion',
            'websflow_website'    => 'inflow_tracking',
            'websflow_conversion' => 'userloop_email',
            'mflow_draft'         => 'mflow_distribute',
            'mflow_distribute'    => 'mflow_seo_geo',
            'mflow_seo_geo'       => 'mflow_draft',
            'inflow_tracking'     => 'inflow_segment',
            'inflow_segment'      => 'userloop_email',
            'inflow_ab_test'      => 'websflow_landing',
            'userloop_email'      => 'websflow_conversion',
            'userloop_wechat'     => 'ecoflow_crm',
            'ecoflow_offer'       => 'websflow_landing',
            'ecoflow_crm'         => 'userloop_email',
            'ecoflow_plugin'      => 'mflow_distribute',
        ];
        $nextId = $companion[$picked[0]] ?? 'inflow_tracking';
        if (isset($catalog[$nextId]) && !in_array($nextId, $picked, true)) {
            $picked[] = $nextId;
        }
    }

    // 按自然业务顺序 T → I → P → S 排布画布上的节点
    $areaRank = ['touch' => 1, 'insight' => 2, 'personalize' => 3, 'sales' => 4];
    usort($picked, static function (string $a, string $b) use ($catalog, $areaRank): int {
        $ra = $areaRank[$catalog[$a]['area']] ?? 9;
        $rb = $areaRank[$catalog[$b]['area']] ?? 9;
        if ($ra !== $rb) return $ra <=> $rb;
        return array_search($a, array_keys($catalog), true) <=> array_search($b, array_keys($catalog), true);
    });

    $canvasNodes = [];
    foreach ($picked as $idx => $nid) {
        $n = $catalog[$nid];
        $n['step'] = $idx + 1;
        $canvasNodes[] = $n;
    }

    // 画布下方的备选扩展能力池：其余全部节点按相关性降序排列
    $optionalNodes = [];
    foreach ($scores as $nid => $sc) {
        if (in_array($nid, $picked, true)) continue;
        $optionalNodes[] = $catalog[$nid];
    }

    $flowName = $cleanIntent !== ''
        ? ('Flow · ' . mb_substr(preg_replace('/\s+/', ' ', $cleanIntent) ?? $cleanIntent, 0, 24, 'UTF-8'))
        : ('Flow · ' . ($canvasNodes[0]['title'] ?? '快捷增长流'));

    $titles = array_map(static fn(array $n): string => (string)$n['title'], $canvasNodes);
    return [
        'ok'             => true,
        'intent'         => $cleanIntent,
        'flow_name'      => $flowName,
        'summary'        => '已排好 ' . count($canvasNodes) . ' 个节点：' . implode(' → ', $titles),
        'canvas_nodes'   => $canvasNodes,
        'optional_nodes' => $optionalNodes,
    ];
}

/**
 * 在画布内原地执行某个能力节点的基础动作（调用真实 OpenFlow 后端逻辑）
 *
 * @param array<string,mixed> $params
 * @return array<string,mixed>
 */
function ic_execute_node(string $nodeId, array $params, string $operator = 'admin'): array {
    $catalog = ic_node_catalog();
    if (!isset($catalog[$nodeId])) {
        return ['ok' => false, 'error' => '未知能力节点：' . $nodeId];
    }
    $node = $catalog[$nodeId];
    $siteUrl = function_exists('site_config_get') ? rtrim((string)site_config_get('site_url', ''), '/') : '';
    if ($siteUrl === '' && !empty($_SERVER['HTTP_HOST'])) {
        $siteUrl = 'https://' . (string)$_SERVER['HTTP_HOST'];
    }

    switch ($nodeId) {
        case 'mflow_draft': {
            require_once __DIR__ . '/MFlowFactory.php';
            $title = trim((string)($params['title'] ?? ''));
            if ($title === '') return ['ok' => false, 'error' => '请填写内容标题 / 选题'];
            $r = mflow_task_upsert([
                'title'    => $title,
                'category' => trim((string)($params['category'] ?? '增长实战')),
                'excerpt'  => trim((string)($params['excerpt'] ?? '')),
                'stage'    => 'backlog',
                'source'   => 'studio_canvas',
            ]);
            if (empty($r['ok'])) return ['ok' => false, 'error' => (string)($r['error'] ?? '写入 MFlow 失败')];
            $tid = (string)($r['task']['id'] ?? ($r['id'] ?? ''));
            return [
                'ok' => true, 'node_id' => $nodeId,
                'summary' => "已将「{$title}」送入风媒 MFlow 生产看板（编号 {$tid}）。",
                'artifact_label' => '去 MFlow 看板查看与精调', 'artifact_url' => '/content-hub?tab=mflow',
                'data' => ['task_id' => $tid],
            ];
        }

        case 'mflow_distribute': {
            require_once __DIR__ . '/MFlowFactory.php';
            $title = trim((string)($params['title'] ?? ''));
            if ($title === '') return ['ok' => false, 'error' => '请填写待分发主题'];
            $ch = trim((string)($params['channel'] ?? 'wechat')) ?: 'wechat';
            $t = mflow_task_upsert(['title' => $title, 'stage' => 'writing', 'source' => 'studio_canvas']);
            $tid = (string)($t['task']['id'] ?? ($t['id'] ?? ''));
            $d = mflow_distribution_upsert([
                'task_id' => $tid,
                'channel' => $ch,
                'audience_segment' => 'all',
                'tone'    => trim((string)($params['tone'] ?? '专业干货')),
            ]);
            return [
                'ok' => true, 'node_id' => $nodeId,
                'summary' => "已为「{$title}」创建 {$ch} 渠道分发任务，进入 MFlow 分发队列。",
                'artifact_label' => '去 MFlow 查看分发队列', 'artifact_url' => '/content-hub?tab=mflow&sub=distributions',
                'data' => ['task_id' => $tid, 'dist' => $d['item'] ?? $d],
            ];
        }

        case 'mflow_seo_geo': {
            require_once __DIR__ . '/SeoReportSystem.php';
            require_once __DIR__ . '/MFlowFactory.php';
            $kw = trim((string)($params['keyword'] ?? ''));
            if ($kw === '') return ['ok' => false, 'error' => '请填写核心品牌 / 行业词'];
            $period = ((string)($params['period'] ?? 'weekly')) === 'monthly' ? 'monthly' : 'weekly';
            $gen = seo_report_generate($period, ['enqueue_decay' => false]);
            mflow_intake_topic_signal('seo_report', ['title' => "[SEO/GEO] {$kw} 权威对比与指南", 'source_id' => 'canvas_seo:' . substr(md5($kw), 0, 8)]);
            $repTitle = (string)($gen['report']['title'] ?? 'SEO 环比报告');
            return [
                'ok' => true, 'node_id' => $nodeId,
                'summary' => "已生成「{$repTitle}」，并将「{$kw}」GEO 补位选题送入 MFlow 看板。",
                'artifact_label' => '查看 SEO 环比报告', 'artifact_url' => '/content-hub?tab=seo&sub=reports',
                'data' => ['report_id' => (string)($gen['report']['id'] ?? '')],
            ];
        }

        case 'websflow_landing': {
            require_once __DIR__ . '/WebsFlowStudio.php';
            $title = trim((string)($params['title'] ?? ''));
            if ($title === '') return ['ok' => false, 'error' => '请填写落地页标题'];
            $tpl = trim((string)($params['template_id'] ?? 'saas-growth')) ?: 'saas-growth';
            $slug = trim((string)($params['slug'] ?? ''));
            if ($slug === '') $slug = 'lp-' . date('mdHi') . '-' . substr(bin2hex(random_bytes(2)), 0, 4);
            $r = wf_create_from_template($tpl, $slug, $title, ['status' => 'published']);
            if (empty($r['ok'])) return ['ok' => false, 'error' => (string)($r['error'] ?? '创建落地页失败')];
            $pSlug = (string)($r['page']['slug'] ?? $slug);
            return [
                'ok' => true, 'node_id' => $nodeId,
                'summary' => "魔块落地页「{$title}」已创建并发布（模板：{$tpl}）。",
                'artifact_label' => "打开魔块工场编辑 / 预览 ({$pSlug})",
                'artifact_url' => '/landing-pages?tab=studio&slug=' . urlencode($pSlug),
                'snippet' => ($siteUrl !== '' ? $siteUrl : '') . '/landing.php?wf=' . urlencode($pSlug),
                'data' => ['slug' => $pSlug],
            ];
        }

        case 'websflow_website': {
            $name = trim((string)($params['site_name'] ?? ''));
            if ($name === '') return ['ok' => false, 'error' => '请填写网站 / 品牌名称'];
            $tagline = trim((string)($params['tagline'] ?? ''));
            $settingsFile = DATA_DIR . '/settings.json';
            $s = json_read($settingsFile);
            if (!is_array($s)) $s = [];
            $s['site_name'] = $name;
            if ($tagline !== '') $s['site_tagline'] = $tagline;
            json_write($settingsFile, $s);
            return [
                'ok' => true, 'node_id' => $nodeId,
                'summary' => "品牌官网基础信息已保存：「{$name}」" . ($tagline !== '' ? "（{$tagline}）" : '') . '，可直接进入站点页精调布局。',
                'artifact_label' => '去编辑站点首页区块', 'artifact_url' => '/pages?page=index',
                'data' => ['site_name' => $name],
            ];
        }

        case 'websflow_conversion': {
            $title = trim((string)($params['title'] ?? ''));
            if ($title === '') return ['ok' => false, 'error' => '请填写表单 / 组件名称'];
            $type = in_array((string)($params['type'] ?? 'lead'), ['lead', 'download', 'newsletter'], true) ? (string)$params['type'] : 'lead';
            $formsFile = DATA_DIR . '/forms/index.json';
            @mkdir(dirname($formsFile), 0755, true);
            $forms = json_read($formsFile);
            if (!is_array($forms)) $forms = [];
            $fid = 'frm_' . date('YmdHis') . '_' . substr(bin2hex(random_bytes(2)), 0, 4);
            $forms[] = [
                'id' => $fid, 'slug' => $fid, 'title' => $title, 'type' => $type,
                'fields' => [['name' => 'name', 'label' => '姓名', 'required' => true], ['name' => 'email', 'label' => '邮箱', 'required' => true]],
                'status' => 'active', 'created_at' => date('Y-m-d H:i:s'),
            ];
            json_write($formsFile, $forms);
            return [
                'ok' => true, 'node_id' => $nodeId,
                'summary' => "已创建留资表单「{$title}」（ID: {$fid}），用户提交后将自动进入 CRM 与触发器。",
                'artifact_label' => '去管理表单与转化组件', 'artifact_url' => '/forms',
                'snippet' => '<div data-openflow-form="' . $fid . '"></div>',
                'data' => ['form_id' => $fid],
            ];
        }

        case 'inflow_tracking': {
            $domain = trim((string)($params['domain'] ?? ''));
            $hostBase = $siteUrl !== '' ? $siteUrl : 'https://your-openflow-domain.com';
            $snippet = '<script defer src="' . $hostBase . '/assets/track.js" data-api="' . $hostBase . '/api/track.php"' . ($domain !== '' ? ' data-site="' . htmlspecialchars($domain, ENT_QUOTES) . '"' : '') . '></script>';
            $recentCount = 0;
            try {
                require_once __DIR__ . '/EventStore.php';
                if (function_exists('events_count_recent')) {
                    $recentCount = (int)events_count_recent(86400);
                }
            } catch (\Throwable $e) {}
            return [
                'ok' => true, 'node_id' => $nodeId,
                'summary' => '已生成 1 行全站数据监测埋点代码，复制贴入目标网站 <head> 即可实时接收访问与转化事件' . ($recentCount > 0 ? "（近 24 小时已收到 {$recentCount} 条事件心跳）。" : '。'),
                'artifact_label' => '进入 inFlow 埋点与接入', 'artifact_url' => '/insights?tab=tracking',
                'snippet' => $snippet,
                'data' => ['recent_events_24h' => $recentCount],
            ];
        }

        case 'inflow_segment': {
            require_once __DIR__ . '/UserLoopNlSegment.php';
            $q = trim((string)($params['query'] ?? ''));
            if ($q === '') return ['ok' => false, 'error' => '请输入自然语言人群描述'];
            $spec = ul_nl_parse_segment($q);
            $eval = ul_nl_eval_segment($spec);
            $cnt = (int)($eval['matched_count'] ?? count((array)($eval['matches'] ?? [])));

            // Agent 定制分群落库（真源 = CDP 分群）；无法无损表达的条件拒绝落库并说明，不做静默降级
            $persist = ['ok' => false, 'error' => 'cdp_unavailable'];
            if (!class_exists('CdpSystem')) require_once __DIR__ . '/CdpSystem.php';
            if (class_exists('CdpSystem')) {
                $persist = CdpSystem::createSegmentFromNl($q, 'canvas:' . $operator);
            }

            if (!empty($persist['ok'])) {
                $seg = (array)($persist['segment'] ?? []);
                $n = (int)($persist['count'] ?? 0);
                return [
                    'ok' => true, 'node_id' => $nodeId,
                    'summary' => "已按「{$q}」创建可复用分群「" . (string)($seg['name'] ?? '') . "」，CDP 命中 {$n} 人。",
                    'artifact_label' => '去 CDP 分群查看', 'artifact_url' => '/cdp?tab=segments',
                    'data' => [
                        'segment_id' => (string)($seg['id'] ?? ''),
                        'matched'    => $n,
                        'spec'       => $spec,
                        'deduped'    => !empty($persist['deduped']),
                    ],
                ];
            }

            return [
                'ok' => true, 'node_id' => $nodeId,
                'summary' => "已按「{$q}」实时解析，当前命中 {$cnt} 位客户；但没有落库："
                    . (string)($persist['message'] ?? $persist['error'] ?? '未知原因'),
                'artifact_label' => '查看命中名单', 'artifact_url' => '/command?tab=audience&nl_q=' . urlencode($q),
                'data' => [
                    'matched'       => $cnt,
                    'spec'          => $spec,
                    'persist_error' => (string)($persist['error'] ?? ''),
                    'unmapped'      => (array)($persist['unmapped'] ?? []),
                ],
            ];
        }

        case 'inflow_ab_test': {
            require_once __DIR__ . '/UserLoopNative.php';
            $name = trim((string)($params['name'] ?? ''));
            if ($name === '') return ['ok' => false, 'error' => '请填写实验名称'];
            $metric = trim((string)($params['metric'] ?? 'form_submit')) ?: 'form_submit';
            $exp = ul_ab_save_experiment([
                'name' => $name, 'metric' => $metric, 'status' => 'running',
                'variant_a' => 'A 对照版', 'variant_b' => 'B 实验版',
            ]);
            return [
                'ok' => true, 'node_id' => $nodeId,
                'summary' => "A/B 对比实验「{$name}」已创建（胜出指标：{$metric}）。",
                'artifact_label' => '查看 A/B 实验统计', 'artifact_url' => '/automation?tab=ab',
                'data' => ['experiment' => $exp],
            ];
        }

        case 'userloop_email': {
            require_once __DIR__ . '/AutomationSystem.php';
            $name = trim((string)($params['name'] ?? ''));
            if ($name === '') return ['ok' => false, 'error' => '请填写邮件流程名称'];
            $trigger = trim((string)($params['trigger'] ?? 'form_submit')) ?: 'form_submit';
            $subject = trim((string)($params['subject'] ?? '欢迎加入！'));
            $flows = automation_get();
            $fid = 'flow_' . date('YmdHis') . '_' . substr(bin2hex(random_bytes(3)), 0, 6);
            $flows[] = [
                'id' => $fid, 'name' => $name, 'trigger' => $trigger, 'enabled' => false,
                'steps' => [
                    ['action' => 'send_email', 'subject' => $subject, 'content' => "你好 {name}，\n\n感谢关注！这是为你准备的资料与下一步指引，直接回复本邮件即可联系我们。"],
                    ['action' => 'add_tag', 'tag' => '画布新客'],
                ],
                'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s'),
            ];
            automation_save($flows);
            return [
                'ok' => true, 'node_id' => $nodeId,
                'summary' => "已创建邮件自动化流「{$name}」（安全默认停用，点击右侧链接确认文案即可一键开启）。",
                'artifact_label' => '去 UserLoop 编辑并启用', 'artifact_url' => '/automation?edit=' . urlencode($fid),
                'data' => ['flow_id' => $fid],
            ];
        }

        case 'userloop_wechat': {
            require_once __DIR__ . '/AutomationSystem.php';
            $name = trim((string)($params['name'] ?? ''));
            if ($name === '') return ['ok' => false, 'error' => '请填写跟进流程名称'];
            $tag = trim((string)($params['tag'] ?? '私域新客')) ?: '私域新客';
            $flows = automation_get();
            $fid = 'flow_' . date('YmdHis') . '_' . substr(bin2hex(random_bytes(3)), 0, 6);
            $flows[] = [
                'id' => $fid, 'name' => $name, 'trigger' => 'form_submit', 'enabled' => false,
                'steps' => [
                    ['action' => 'add_tag', 'tag' => $tag],
                    ['action' => 'notify', 'title' => '私域新客提醒', 'content' => "新线索已自动打标「{$tag}」，请通过企微及时承接。", 'link' => '/crm'],
                ],
                'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s'),
            ];
            automation_save($flows);
            return [
                'ok' => true, 'node_id' => $nodeId,
                'summary' => "已创建微信/企微私域跟进流「{$name}」（自动打标：{$tag}）。",
                'artifact_label' => '去配置触达渠道（微信/企微）', 'artifact_url' => '/automation?tab=channels',
                'data' => ['flow_id' => $fid],
            ];
        }

        case 'ecoflow_offer': {
            require_once __DIR__ . '/OfferCampaignBackbone.php';
            $title = trim((string)($params['title'] ?? ''));
            if ($title === '') return ['ok' => false, 'error' => '请填写商品 / 课程 / 会员名称'];
            $price = max(0.0, (float)($params['price'] ?? 199));
            $cat = trim((string)($params['category'] ?? 'digital')) ?: 'digital';
            $r = of_offer_save([
                'title' => $title, 'category' => $cat, 'price' => $price,
                'billing_mode' => $cat === 'membership' ? 'subscription' : 'one_time',
                'status' => 'active',
            ]);
            if (empty($r['ok'])) return ['ok' => false, 'error' => (string)($r['error'] ?? '创建 Offer 失败')];
            $slug = (string)($r['offer']['slug'] ?? '');
            $btn = '<button data-payflow-buy data-offer="' . htmlspecialchars($slug, ENT_QUOTES) . '">立即购买 ¥' . number_format($price, 2) . '</button>';
            return [
                'ok' => true, 'node_id' => $nodeId,
                'summary' => "全品类 Offer「{$title}」（¥" . number_format($price, 2) . "）已上线，复制下方按钮即可在任意页面直接收款。",
                'artifact_label' => '去管理 Offer 与收银台', 'artifact_url' => '/command?tab=campaigns',
                'snippet' => $btn,
                'data' => ['offer_id' => (string)($r['offer']['id'] ?? ''), 'offer_slug' => $slug],
            ];
        }

        case 'ecoflow_crm': {
            $name = trim((string)($params['name'] ?? ''));
            $contact = trim((string)($params['contact'] ?? ''));
            if ($name === '' || $contact === '') return ['ok' => false, 'error' => '请填写客户姓名与联系方式'];
            $note = trim((string)($params['note'] ?? '来自 Studio 能力画布录入'));
            $lead = [
                '姓名' => $name, '联系方式' => $contact, '备注' => $note,
                '来源' => 'studio_canvas', '时间' => date('Y-m-d H:i:s'),
            ];
            if (function_exists('save_lead')) {
                save_lead($lead);
            } else {
                $lf = DATA_DIR . '/leads.json';
                $list = json_read($lf);
                if (!is_array($list)) $list = [];
                array_unshift($list, $lead);
                json_write($lf, $list);
            }
            return [
                'ok' => true, 'node_id' => $nodeId,
                'summary' => "已将客户「{$name}（{$contact}）」录入 EcoFlow CRM 线索公海。",
                'artifact_label' => '进入 CRM 线索与客户 360°', 'artifact_url' => '/crm',
                'data' => ['name' => $name, 'contact' => $contact],
            ];
        }

        case 'ecoflow_plugin': {
            require_once __DIR__ . '/EcoFlowSystem.php';
            $name = trim((string)($params['name'] ?? ''));
            $url = trim((string)($params['source_url'] ?? ''));
            if ($name === '' && $url === '') return ['ok' => false, 'error' => '请填写工具名称或地址'];
            $r = ecoflow_ai_adapt_tool([
                'name' => $name, 'source_url' => $url, 'vendor_name' => $operator,
                'pricing_mode' => 'free', 'status' => 'published',
            ]);
            if (empty($r['ok'])) return ['ok' => false, 'error' => (string)($r['error'] ?? '插件适配失败')];
            $p = (array)$r['plugin'];
            return [
                'ok' => true, 'node_id' => $nodeId,
                'summary' => "已自适应生成插件「{$p['name']}」（落位：{$p['tips_area']} / {$p['slot']}）并上架 EcoFlow 插件目录。",
                'artifact_label' => '去 EcoFlow 插件生态查看', 'artifact_url' => '/ecoflow?tab=ecosystem',
                'data' => ['plugin_slug' => (string)($p['slug'] ?? '')],
            ];
        }
    }

    return ['ok' => false, 'error' => '节点暂未实现执行器'];
}

/**
 * 将当前画布保存为真正的 Flow（写入 CanvasSystem，自动投影至 FlowWorkspace）
 * 并可选升级为持续运行的 Loop（写入 LoopLifecycle，自动呈现于 LoopWorkspace）。
 *
 * @param array<string,mixed> $in
 * @return array<string,mixed>
 */
/**
 * 编排记录 → 自动化草稿（显式转换，需确认；落库一律默认停用）。
 *
 * 只有「事件触发后对客户做动作」语义的节点才可转换；其余节点是一次性管理动作
 * （建落地页、圈人群、建 Offer…），转成自动化会失真，直接拒绝并说明。
 *
 * @return array{ok:bool,error?:string,unsupported?:list<string>,flow?:array<string,mixed>}
 */
function ic_automation_draft(array $nodeIds, array $configs = [], string $trigger = 'form_submit'): array {
    $catalog = ic_node_catalog();
    $steps = [];
    $unsupported = [];
    foreach ($nodeIds as $nid) {
        $nid = (string)$nid;
        if (!isset($catalog[$nid])) { $unsupported[] = $nid; continue; }
        $cfg = is_array($configs[$nid] ?? null) ? $configs[$nid] : [];
        if ($nid === 'userloop_email') {
            $steps[] = [
                'action'  => 'send_email',
                'subject' => (string)($cfg['subject'] ?? '欢迎加入'),
                'content' => (string)($cfg['body'] ?? "你好 {name}，\n\n感谢关注，这是为你准备的资料。"),
            ];
        } elseif ($nid === 'userloop_wechat') {
            $steps[] = ['action' => 'add_tag', 'tag' => (string)($cfg['tag'] ?? '私域新客')];
            $steps[] = ['action' => 'notify', 'title' => '私域新客提醒', 'link' => '/crm'];
        } else {
            $unsupported[] = (string)($catalog[$nid]['title'] ?? $nid);
        }
    }
    if ($unsupported) {
        return ['ok' => false, 'error' => 'unsupported_nodes', 'unsupported' => array_values(array_unique($unsupported))];
    }
    if (!$steps) return ['ok' => false, 'error' => 'no_steps'];

    $trigger = trim($trigger) !== '' ? trim($trigger) : 'form_submit';
    return ['ok' => true, 'flow' => [
        'name'    => '画布草稿 · ' . date('m-d H:i'),
        'trigger' => $trigger,
        'steps'   => $steps,
    ]];
}

function ic_save_as_flow(array $in, string $operator = 'admin'): array {
    $catalog = ic_node_catalog();
    $name = trim((string)($in['name'] ?? ''));
    $intent = trim((string)($in['intent'] ?? ''));
    $nodeIds = array_values(array_filter(array_map('strval', (array)($in['node_ids'] ?? [])), static fn(string $id): bool => isset($catalog[$id])));
    if (!$nodeIds) {
        return ['ok' => false, 'error' => '画布至少需要 1 个能力节点才能保存为编排记录'];
    }
    if ($name === '') {
        $name = '编排记录 · ' . ($catalog[$nodeIds[0]]['title'] ?? date('m-d H:i'));
    }
    $configs = is_array($in['configs'] ?? null) ? $in['configs'] : [];
    $mode = ((string)($in['mode'] ?? 'flow')) === 'loop' ? 'loop' : 'flow';

    $canvasId = 'cflow_' . date('YmdHis') . '_' . substr(bin2hex(random_bytes(3)), 0, 6);
    $nodes = [
        ['id' => 'n_trigger', 'type' => 'trigger', 'label' => '需求入口：' . ($intent !== '' ? mb_substr($intent, 0, 28, 'UTF-8') : $name), 'x' => 60, 'y' => 120],
    ];
    $edges = [];
    $prev = 'n_trigger';
    foreach ($nodeIds as $i => $nid) {
        $spec = $catalog[$nid];
        $cid = 'n_' . ($i + 1) . '_' . $nid;
        $nodes[] = [
            'id'           => $cid,
            'type'         => (string)($spec['canvas_type'] ?? 'notify'),
            'capability_id'=> $nid,
            'area'         => (string)$spec['area'],
            'engine'       => (string)$spec['engine'],
            'label'        => (string)$spec['title'],
            'deep_url'     => (string)$spec['deep_url'],
            'config'       => is_array($configs[$nid] ?? null) ? $configs[$nid] : [],
            'x'            => 260 + $i * 220,
            'y'            => 120,
        ];
        $edges[] = ['from' => $prev, 'to' => $cid];
        $prev = $cid;
    }

    $flowRecord = [
        'id'               => $canvasId,
        'name'             => $name,
        'intent'           => $intent,
        'mode'             => $mode,
        'capability_nodes' => $nodeIds,
        'nodes'            => $nodes,
        'edges'            => $edges,
        'enabled'          => true,
        'created_by'       => $operator,
        'created_at'       => date('Y-m-d H:i:s'),
        'updated_at'       => date('Y-m-d H:i:s'),
    ];

    $all = canvas_get();
    if (!is_array($all)) $all = [];
    array_unshift($all, $flowRecord);
    canvas_save($all);

    $loopDef = null;
    if ($mode === 'loop') {
        $loopRes = loop_lifecycle_definition_save([
            'id'                => 'loop_' . substr($canvasId, 6),
            'tenant_id'         => 'default',
            'goal_id'           => $canvasId,
            'status'            => 'active',
            'tips_stages'       => ['Touch', 'Insight', 'Personalize', 'Sell'],
            'allowed_flow_ids'  => [$canvasId],
            'allowed_skill_ids' => $nodeIds,
            'policy_id'         => 'studio_canvas_default',
            'budgets'           => ['max_iterations' => 10, 'max_actions_per_day' => 20],
            'stop_conditions'   => ['max_days' => 14, 'stop_on_goal_met' => true],
            'created_at'        => date('c'),
        ]);
        if (!empty($loopRes['ok'])) {
            $loopDef = $loopRes['definition'] ?? null;
        }
    }

    $auditDetails = ['flow_id' => $canvasId, 'mode' => $mode, 'nodes' => $nodeIds];
    try {
        audit('保存意图画布编排记录', 'flow', $auditDetails);
    } catch (\Throwable $e) {}

    return [
        'ok'           => true,
        'flow_id'      => $canvasId,
        'flow'         => $flowRecord,
        'loop'         => $loopDef,
        // 编排记录只保存能力链，不会自动运行；转成自动化必须走正式确认（见 admin 自动化流程）
        'kind'         => 'playbook',
        'auto_run'     => false,
        'notice'       => '编排记录已保存，不会自动运行；要让它自己跑，请在「自动化流程」里确认创建并启用。',
        'canvas_url'   => '/canvas',
        'flow_url'     => '/flow-workspace?id=' . urlencode($canvasId),
        'loop_url'     => $loopDef ? '/loop-workspace' : '',
    ];
}
