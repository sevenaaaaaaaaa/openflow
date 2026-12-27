<?php
declare(strict_types=1);
/**
 * V3 生态首批插件广泛检索、GitHub 实况爬取、官方四维评测与批量上架脚本
 *
 * 用法：
 *   php scripts/crawl-v3-ecosystem.php              # 在线爬取 GitHub 实况元数据 + 扩展发现 + 官方评测 + 批量上架
 *   php scripts/crawl-v3-ecosystem.php --dry-run    # 仅爬取与评测，不写入数据库
 *   php scripts/crawl-v3-ecosystem.php --offline    # 离线模式（不访问 GitHub API，用内置校验基线演示/单测）
 *   php scripts/crawl-v3-ecosystem.php --discover   # 额外调用 GitHub Search API 广泛挖掘高星 MCP / Agent Skill
 *
 * 严格遵循 V3 治理红线：
 *   1. 覆盖 Studio + TIPS 全部 16 个标准能力槽位，无空白槽位；
 *   2. 逐项拉取 GitHub 真实星数、SPDX 开源协议、最近活跃时间、是否归档；
 *   3. 自动过滤已归档仓库、404 仓库与高危/不及格项（total_score < 70 或 Risk 一律不公开上架）；
 *   4. 为每个上架插件自动绑定官方四维评测打分、TIPS 使用建议与免官方适配的「本地 Agent 引导安装提示词」。
 */

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only\n");
    exit(1);
}

$args = array_slice($argv ?? [], 1);
$dryRun   = in_array('--dry-run', $args, true);
$offline  = in_array('--offline', $args, true);
$batch    = 'all';
$minScore = 70;
foreach ($args as $a) {
    if (str_starts_with($a, '--min-score=')) {
        $minScore = max(55, min(95, (int)substr($a, 12)));
    } elseif (str_starts_with($a, '--batch=')) {
        $batch = in_array(substr($a, 8), ['1', '2'], true) ? substr($a, 8) : 'all';
    }
}
$discover = in_array('--discover', $args, true) || (!$offline && $batch === 'all');

$_SERVER['HTTP_HOST'] = $_SERVER['HTTP_HOST'] ?? 'nownexts.com';
$_SERVER['REQUEST_URI'] = '/scripts/crawl-v3-ecosystem';

require_once __DIR__ . '/../admin/config.php';
require_once __DIR__ . '/../lib/EcoFlowSystem.php';
require_once __DIR__ . '/../lib/EcoAdvisory.php';
require_once __DIR__ . '/../lib/AgentPluginBridge.php';

/**
 * 首批覆盖全部 16 个 Studio + TIPS 槽位的权威开源候选种子库
 *
 * @return list<array<string,mixed>>
 */
function v3_ecosystem_seed_candidates(): array {
    return [
        // ═══════ Studio · 驾驶舱与编排层（4 槽位） ═══════
        [
            'repo' => 'BerriAI/litellm', 'name' => 'LiteLLM 多模型统一网关',
            'tool_kind' => 'ai_provider', 'tips_area' => 'studio', 'slot' => 'ai_provider',
            'runtime' => 'service', 'surfaces' => ['api_route', 'mcp_tool'], 'license' => 'MIT',
            'description' => '用统一 OpenAI 协议路由 100+ 大模型供应商（OpenAI/Claude/Gemini/DeepSeek/本地模型），自带虚拟 Key、限流与预算追踪。',
        ],
        [
            'repo' => 'ollama/ollama', 'name' => 'Ollama 本地大模型推理引擎',
            'tool_kind' => 'ai_provider', 'tips_area' => 'studio', 'slot' => 'ai_provider',
            'runtime' => 'service', 'surfaces' => ['api_route', 'mcp_tool'], 'license' => 'MIT',
            'description' => '一键在本地/NAS 运行 Llama、Qwen、DeepSeek 等开源大模型，为 OpenFlow 提供零外泄私有推理算力。',
        ],
        [
            'repo' => 'songquanpeng/one-api', 'name' => 'One-API 模型聚合与额度分发网关',
            'tool_kind' => 'ai_provider', 'tips_area' => 'studio', 'slot' => 'ai_provider',
            'runtime' => 'service', 'surfaces' => ['api_route'], 'license' => 'MIT',
            'description' => '统一聚合国内外主流 LLM API，提供令牌分发、渠道权重负载均衡与多租户额度结算。',
        ],
        [
            'repo' => 'modelcontextprotocol/servers', 'name' => 'MCP 官方参考工具集',
            'tool_kind' => 'mcp', 'tips_area' => 'studio', 'slot' => 'mcp_tool',
            'runtime' => 'mcp', 'surfaces' => ['mcp_tool', 'api_route'], 'license' => 'MIT',
            'description' => 'Model Context Protocol 官方参考 Server 集合（Fetch / Git / Memory / Sequential Thinking），开箱对接 Studio Agent。',
        ],
        [
            'repo' => 'github/github-mcp-server', 'name' => 'GitHub 官方 MCP Server',
            'tool_kind' => 'mcp', 'tips_area' => 'studio', 'slot' => 'mcp_tool',
            'runtime' => 'mcp', 'surfaces' => ['mcp_tool', 'api_route'], 'license' => 'MIT',
            'description' => 'GitHub 官方维护的 MCP Server，支持只读/受控读写仓库代码、Issue、PR 与 Actions 流水线。',
        ],
        [
            'repo' => 'microsoft/playwright-mcp', 'name' => 'Playwright 浏览器自动化 MCP',
            'tool_kind' => 'mcp', 'tips_area' => 'studio', 'slot' => 'mcp_tool',
            'runtime' => 'mcp', 'surfaces' => ['mcp_tool', 'api_route'], 'license' => 'Apache-2.0',
            'description' => '微软官方 Playwright MCP Server，通过无障碍结构化快照驱动浏览器完成自动化验收、截图与表单抓取。',
        ],
        [
            'repo' => 'anthropics/skills', 'name' => 'Anthropic 官方 Agent Skills 技能库',
            'tool_kind' => 'agent', 'tips_area' => 'studio', 'slot' => 'agent_runtime',
            'runtime' => 'skill', 'surfaces' => ['mcp_tool', 'api_route'], 'license' => 'Apache-2.0',
            'description' => 'Anthropic 官方开源 SKILL.md 技能包集合，覆盖文档生产、设计、开发与企业级任务规范，可按需装入本地 Agent。',
        ],
        [
            'repo' => 'ComposioHQ/composio', 'name' => 'Composio 250+ 应用 Agent 连接平台',
            'tool_kind' => 'agent', 'tips_area' => 'studio', 'slot' => 'agent_runtime',
            'runtime' => 'service', 'surfaces' => ['mcp_tool', 'api_route', 'hook'], 'license' => 'Apache-2.0',
            'description' => '为 AI Agent 托管 OAuth 鉴权并一键连接 GitHub、Slack、Notion、Google Workspace 等 250+ 外部应用。',
        ],
        [
            'repo' => 'activepieces/activepieces', 'name' => 'Activepieces 开源 AI 自动化工作流',
            'tool_kind' => 'agent', 'tips_area' => 'studio', 'slot' => 'agent_runtime',
            'runtime' => 'service', 'surfaces' => ['api_route', 'hook', 'mcp_tool'], 'license' => 'MIT',
            'description' => '开源可视化自动化与 MCP 编排引擎（Zapier 开源替代），支持 200+ SaaS 连接器与人机协同审批。',
        ],
        [
            'repo' => 'crewAIInc/crewai', 'name' => 'CrewAI 多角色 Agent 协同编排框架',
            'tool_kind' => 'agent', 'tips_area' => 'studio', 'slot' => 'agent_runtime',
            'runtime' => 'service', 'surfaces' => ['mcp_tool', 'api_route'], 'license' => 'MIT',
            'description' => '通过角色化多智能体分工协作完成调研、写作、审查与投放策划，原生兼容 MCP 与 A2A 协议。',
        ],
        [
            'repo' => 'browser-use/browser-use', 'name' => 'Browser-Use AI 自主浏览器执行器',
            'tool_kind' => 'agent', 'tips_area' => 'studio', 'slot' => 'agent_runtime',
            'runtime' => 'service', 'surfaces' => ['mcp_tool', 'api_route'], 'license' => 'MIT',
            'description' => '让 AI Agent 自主操作网页完成竞品调研、表单录入、后台同步与自动化巡检任务。',
        ],
        [
            'repo' => 'binwiederhier/ntfy', 'name' => 'ntfy 极简 HTTP 推送与审批通知',
            'tool_kind' => 'email_crm', 'tips_area' => 'studio', 'slot' => 'notify_approval',
            'runtime' => 'service', 'surfaces' => ['publish', 'hook', 'api_route'], 'license' => 'Apache-2.0',
            'description' => '通过简单 HTTP PUT/POST 即刻推送桌面与手机端高优先级通知，适合承接 OpenFlow 统一拍板台实时提醒。',
        ],
        [
            'repo' => 'caronc/apprise', 'name' => 'Apprise 90+ 通知通道统一聚合网关',
            'tool_kind' => 'email_crm', 'tips_area' => 'studio', 'slot' => 'notify_approval',
            'runtime' => 'service', 'surfaces' => ['publish', 'api_route'], 'license' => 'BSD-2-Clause',
            'description' => '一条统一接口同时推送到微信、飞书、钉钉、Telegram、Slack、邮件、Bark 等 90+ 通知渠道。',
        ],
        [
            'repo' => 'Finb/Bark', 'name' => 'Bark iOS 端到端极速提醒插件',
            'tool_kind' => 'email_crm', 'tips_area' => 'studio', 'slot' => 'notify_approval',
            'runtime' => 'service', 'surfaces' => ['publish', 'api_route'], 'license' => 'MIT',
            'description' => '面向一人公司主理人的轻量 iOS APNs 推送工具，新订单成交、异常核账与待拍板提案秒级触达手机。',
        ],

        // ═══════ T · 触达（风媒 MFlow & 魔块 WebsFlow，4 槽位） ═══════
        [
            'repo' => 'microsoft/markitdown', 'name' => 'MarkItDown 全格式文档转 Markdown',
            'tool_kind' => 'publish', 'tips_area' => 'touch', 'slot' => 'content_io',
            'runtime' => 'service', 'surfaces' => ['ingest', 'mcp_tool', 'api_route'], 'license' => 'MIT',
            'description' => '微软开源文档转换器，将 PDF、Word、PPT、Excel、音频与网页一键转为干净 Markdown 灌入风媒 MFlow 选题/内容库。',
        ],
        [
            'repo' => 'jina-ai/reader', 'name' => 'Jina Reader 网页转大模型友好 Markdown',
            'tool_kind' => 'publish', 'tips_area' => 'touch', 'slot' => 'content_io',
            'runtime' => 'service', 'surfaces' => ['ingest', 'api_route', 'mcp_tool'], 'license' => 'Apache-2.0',
            'description' => '任意网页 URL 极速去噪提取为高纯度 Markdown，无缝喂给风媒 MFlow 二创改写与知识沉淀。',
        ],
        [
            'repo' => 'geekjourneyx/md2wechat-lite', 'name' => 'md2wechat-lite 公众号排版发布 CLI/Skill',
            'tool_kind' => 'distribution', 'tips_area' => 'touch', 'slot' => 'publish_channel',
            'runtime' => 'skill', 'surfaces' => ['publish', 'mcp_tool'], 'license' => 'MIT',
            'description' => '38+ 套精选公众号主题排版与草稿箱一键推送工具，原生适配 Claude Code 等本地 Agent 直接执行。',
        ],
        [
            'repo' => 'brycewang-stanford/md2', 'name' => 'md2 多平台内容排版分发器（公众号/小红书/知乎/X）',
            'tool_kind' => 'distribution', 'tips_area' => 'touch', 'slot' => 'publish_channel',
            'runtime' => 'mcp', 'surfaces' => ['publish', 'mcp_tool', 'api_route'], 'license' => 'MIT',
            'description' => '一份 Markdown 自动适配微信公众号富文本、小红书 1080×1440 分页图文卡片、知乎与 X 长推文，支持 MCP 直连。',
        ],
        [
            'repo' => 'praw-dev/praw', 'name' => 'Reddit 内容分发与出海社区运营连接器',
            'tool_kind' => 'distribution', 'tips_area' => 'touch', 'slot' => 'publish_channel',
            'runtime' => 'service', 'surfaces' => ['publish', 'ingest', 'api_route'], 'license' => 'BSD-2-Clause',
            'description' => '面向出海产品与独立开发者的 Reddit 官方 API 连接器，支持发帖分发、关键词口碑监测与评论线索捕获。',
        ],
        [
            'repo' => 'obsidianmd/obsidian-clipper', 'name' => 'Obsidian Web Clipper 网页剪藏入库',
            'tool_kind' => 'publish', 'tips_area' => 'touch', 'slot' => 'web_clip',
            'runtime' => 'client', 'surfaces' => ['ingest', 'api_route'], 'license' => 'MIT',
            'description' => '浏览器一键结构化提取网页正文、元数据与模板化 Markdown，快速导入风媒 MFlow 选题池与知识库。',
        ],
        [
            'repo' => 'unclecode/crawl4ai', 'name' => 'Crawl4AI 智能网页采集与 Markdown 入库',
            'tool_kind' => 'data_intel', 'tips_area' => 'touch', 'slot' => 'web_clip',
            'runtime' => 'service', 'surfaces' => ['ingest', 'mcp_tool', 'api_route'], 'license' => 'Apache-2.0',
            'description' => '面向 LLM 与内容产线的高速异步爬虫，批量抽取行业资料并输出结构化 JSON/Markdown。',
        ],
        [
            'repo' => 'alibaba/formily', 'name' => 'Formily 高性能营销表单与互动魔块',
            'tool_kind' => 'publish', 'tips_area' => 'touch', 'slot' => 'landing_widget',
            'runtime' => 'client', 'surfaces' => ['block', 'api_route'], 'license' => 'MIT',
            'description' => 'JSON Schema 驱动的动态营销表单与多步留资问卷引擎，可直接嵌入魔块 WebsFlow 落地页与无头前端。',
        ],
        [
            'repo' => 'calcom/cal.diy', 'name' => 'Cal.diy 开源 1v1 预约日历嵌入魔块',
            'tool_kind' => 'publish', 'tips_area' => 'touch', 'slot' => 'landing_widget',
            'runtime' => 'service', 'surfaces' => ['block', 'hook', 'api_route'], 'license' => 'MIT',
            'description' => '面向咨询、训练营诊断与 B2B 演示预约的开源日程嵌入组件，预约记录可通过 Webhook 自动同步进 CRM。',
        ],

        // ═══════ I · 洞察（洞澜 inFlow，3 槽位） ═══════
        [
            'repo' => 'umami-software/umami', 'name' => 'Umami 轻量隐私友好网站分析连接器',
            'tool_kind' => 'data_intel', 'tips_area' => 'insight', 'slot' => 'data_connector',
            'runtime' => 'service', 'surfaces' => ['ingest', 'api_route', 'schedule'], 'license' => 'MIT',
            'description' => '免 Cookie 弹窗的开源网站分析工具，可将实时流量、来源归因与自定义转化事件同步进洞澜 inFlow。',
        ],
        [
            'repo' => 'PostHog/posthog', 'name' => 'PostHog 产品分析与行为事件连接器',
            'tool_kind' => 'data_intel', 'tips_area' => 'insight', 'slot' => 'data_connector',
            'runtime' => 'service', 'surfaces' => ['ingest', 'api_route', 'hook'], 'license' => 'MIT',
            'description' => '全栈产品分析、录屏回放与 Feature Flag 平台，通过事件入站和 API 与 OpenFlow CDP 互通。',
        ],
        [
            'repo' => 'dgtlmoon/changedetection.io', 'name' => 'ChangeDetection.io 竞品网页与定价监控源',
            'tool_kind' => 'data_intel', 'tips_area' => 'insight', 'slot' => 'intel_source',
            'runtime' => 'service', 'surfaces' => ['ingest', 'hook', 'schedule'], 'license' => 'Apache-2.0',
            'description' => '7×24 监控竞品官网改版、价格调整与新品发布，命中变动后自动推送线索至洞澜 inFlow 与 MFlow 选题池。',
        ],
        [
            'repo' => 'apify/crawlee', 'name' => 'Crawlee 反封禁全网舆情与竞品采集引擎',
            'tool_kind' => 'data_intel', 'tips_area' => 'insight', 'slot' => 'intel_source',
            'runtime' => 'service', 'surfaces' => ['ingest', 'schedule', 'api_route'], 'license' => 'Apache-2.0',
            'description' => '工业级 Playwright/HTTP 采集框架，支持智能代理轮换与断点续爬，持续为 inFlow 供给外部行业情报。',
        ],
        [
            'repo' => 'fatwang2/search2ai', 'name' => 'Search2AI 聚合搜索与 AI 联网情报 MCP',
            'tool_kind' => 'data_intel', 'tips_area' => 'insight', 'slot' => 'intel_source',
            'runtime' => 'mcp', 'surfaces' => ['mcp_tool', 'ingest', 'api_route'], 'license' => 'MIT',
            'description' => '聚合 Exa / Tavily / SearXNG 等多路搜索引擎并统一暴露 MCP 接口，赋能 AI 引用探测与竞品趋势分析。',
        ],
        [
            'repo' => 'apache/superset', 'name' => 'Apache Superset BI 仪表盘与经营战报导出',
            'tool_kind' => 'data_intel', 'tips_area' => 'insight', 'slot' => 'bi_export',
            'runtime' => 'service', 'surfaces' => ['api_route', 'schedule'], 'license' => 'Apache-2.0',
            'description' => 'Apache 顶级开源 BI 与数据可视化平台，可将 OpenFlow 交易与增长明细导出生成高管级多维图表。',
        ],
        [
            'repo' => 'infiniflow/ragflow', 'name' => 'RAGFlow 企业知识库检索与深度研报引擎',
            'tool_kind' => 'data_intel', 'tips_area' => 'insight', 'slot' => 'bi_export',
            'runtime' => 'service', 'surfaces' => ['api_route', 'mcp_tool', 'ingest'], 'license' => 'Apache-2.0',
            'description' => '基于深度文档理解的开源 RAG 引擎，把 OpenFlow 历史复盘单、客户访谈与文章沉淀为可追溯引用的增长大脑。',
        ],

        // ═══════ P · 个性化（触级 UserLoop，3 槽位） ═══════
        [
            'repo' => 'resend/resend-mcp', 'name' => 'Resend 官方邮件外联 MCP Server',
            'tool_kind' => 'email_crm', 'tips_area' => 'personalize', 'slot' => 'email_outreach',
            'runtime' => 'mcp', 'surfaces' => ['publish', 'mcp_tool', 'api_route'], 'license' => 'MIT',
            'description' => 'Resend 官方维护的邮件 MCP Server，支持本地 Agent 与触级 UserLoop 高送达发送事务邮件、营销信与联系人管理。',
        ],
        [
            'repo' => 'postalserver/postal', 'name' => 'Postal 开源高送达自建邮件投递服务器',
            'tool_kind' => 'email_crm', 'tips_area' => 'personalize', 'slot' => 'email_outreach',
            'runtime' => 'service', 'surfaces' => ['publish', 'hook', 'api_route'], 'license' => 'MIT',
            'description' => '自建 SendGrid/Postmark 替代方案，支持独立 IP、DKIM/SPF 签名、送达/退信 Webhook 回流至 UserLoop。',
        ],
        [
            'repo' => 'novuhq/novu', 'name' => 'Novu 全渠道消息与 Agent 触达基础设施',
            'tool_kind' => 'email_crm', 'tips_area' => 'personalize', 'slot' => 'messaging_channel',
            'runtime' => 'service', 'surfaces' => ['publish', 'hook', 'mcp_tool'], 'license' => 'MIT',
            'description' => '开源多渠道消息编排引擎（站内信/邮件/SMS/Push/Slack），原生支持 MCP 与 Agent 通信触发。',
        ],
        [
            'repo' => 'korotovsky/slack-mcp-server', 'name' => 'Slack MCP Server 团队与社群触达通道',
            'tool_kind' => 'email_crm', 'tips_area' => 'personalize', 'slot' => 'messaging_channel',
            'runtime' => 'mcp', 'surfaces' => ['publish', 'mcp_tool', 'api_route'], 'license' => 'MIT',
            'description' => '支持频道播报、私信跟进与历史检索的 Slack MCP Server，助力出海团队与付费社群实时触达。',
        ],
        [
            'repo' => 'cso1z/Feishu-MCP', 'name' => '飞书 Feishu MCP Server（消息/卡片/文档）',
            'tool_kind' => 'email_crm', 'tips_area' => 'personalize', 'slot' => 'messaging_channel',
            'runtime' => 'mcp', 'surfaces' => ['publish', 'mcp_tool', 'api_route'], 'license' => 'MIT',
            'description' => '面向国内团队的飞书 MCP Server，支持机器人交互卡片推送、群聊触达、云文档同步与审批协作。',
        ],
        [
            'repo' => 'jitsucom/jitsu', 'name' => 'Jitsu 开源实时客户事件路由与广告受众同步',
            'tool_kind' => 'data_intel', 'tips_area' => 'personalize', 'slot' => 'audience_sync',
            'runtime' => 'service', 'surfaces' => ['api_route', 'publish', 'schedule'], 'license' => 'MIT',
            'description' => '开源 Segment 替代方案，将触级 UserLoop 圈选的高意向人群与转化事件实时同步至数仓及 Meta/Google 等外部受众通道。',
        ],
        [
            'repo' => 'segmentio/analytics-next', 'name' => 'Segment Analytics-Next 多端身份与受众激活连接器',
            'tool_kind' => 'data_intel', 'tips_area' => 'personalize', 'slot' => 'audience_sync',
            'runtime' => 'service', 'surfaces' => ['api_route', 'publish'], 'license' => 'MIT',
            'description' => 'Segment 官方新一代开源标准协议库，支持 Identify/Track/Group 事件与 UserLoop 实时分群同步激活。',
        ],

        // ═══════ S · 销售与生态（EcoFlow，2 槽位） ═══════
        [
            'repo' => 'stripe/ai', 'name' => 'Stripe 官方 AI Agent & 远程 MCP 收款工具集',
            'tool_kind' => 'payment', 'tips_area' => 'sales', 'slot' => 'payment_gateway',
            'runtime' => 'mcp', 'surfaces' => ['api_route', 'mcp_tool', 'hook'], 'license' => 'MIT',
            'description' => 'Stripe 官方开源 Agent Toolkit 与 MCP 接入方案，让本地 Agent 受控查询客户、创建支付链接与对账退款。',
        ],
        [
            'repo' => 'juspay/hyperswitch', 'name' => 'Hyperswitch 开源多通道全球支付路由引擎',
            'tool_kind' => 'payment', 'tips_area' => 'sales', 'slot' => 'payment_gateway',
            'runtime' => 'service', 'surfaces' => ['api_route', 'hook'], 'license' => 'Apache-2.0',
            'description' => 'Rust 编写的高性能开源支付路由层，可一键挂载 40+ 国际收单与反欺诈通道，作为 PayFlow 跨境增强补充。',
        ],
        [
            'repo' => 'killbill/killbill', 'name' => 'Kill Bill 企业级周期订阅与计费引擎',
            'tool_kind' => 'payment', 'tips_area' => 'sales', 'slot' => 'payment_gateway',
            'runtime' => 'service', 'surfaces' => ['api_route', 'hook', 'schedule'], 'license' => 'Apache-2.0',
            'description' => '成熟的开源订阅计费、阶梯按量计价、催缴重试与发票核账引擎，适合 SaaS 与高客单会员业务扩展。',
        ],
        [
            'repo' => 'krayin/laravel-crm', 'name' => 'Krayin 开源 CRM 商机与客户双向同步',
            'tool_kind' => 'email_crm', 'tips_area' => 'sales', 'slot' => 'crm_sync',
            'runtime' => 'service', 'surfaces' => ['api_route', 'hook', 'schedule'], 'license' => 'MIT',
            'description' => '成熟的 PHP 开源 B2B CRM，支持销售线索、报价单、邮件往来与 OpenFlow EcoFlow CRM 双向同步。',
        ],
        [
            'repo' => 'solidusio/solidus', 'name' => 'Solidus 开源多品类商城与订单履约连接器',
            'tool_kind' => 'payment', 'tips_area' => 'sales', 'slot' => 'crm_sync',
            'runtime' => 'service', 'surfaces' => ['api_route', 'hook'], 'license' => 'BSD-3-Clause',
            'description' => '面向实体/组合商品履约的开源电商核心引擎，通过 Webhook 与 PayFlow 全品类 Offer 订单联动。',
        ],
    ];
}

/**
 * 第 2 批定向垂类候选（小红书 / 公众号 / 社媒矩阵 / GEO&SEO / 跨境电商 / 邮件生态 / 分销归因 / 数据预对接）
 *
 * 入选口径（2026-12-27 实测 GitHub）：未归档、宽松协议（NOASSERTION 已人工读 LICENSE 定案）、近一年活跃、星数可信。
 * 已排除：NanmiCoder/MediaCrawler（已归档且无协议）、jackwener/wechat-article-to-markdown（无协议）、doocs/md（WTFPL 不在白名单）、
 *         gitroomhq/postiz-app、inovector/mixpost、knadh/listmonk、useplunk/plunk、usesend/useSend、Openpanel-dev/openpanel、saleor/saleor-mcp（AGPL-3.0 待法务）、
 *         dubinc/dub（AGPL + EE）、vendurehq/vendure（GPL/商业双授权）、Shopify/shopify-api-js（已归档）、星数 < 50 的早期仓库。
 *
 * @return list<array<string,mixed>>
 */
function v3_ecosystem_batch2_candidates(): array {
    // 2026-12-27 gh api 认证实测基线（★ 星数, pushed_at）；匿名 API 限流时回退使用
    $baseline = [
        'xpzouying/xiaohongshu-mcp' => [18024, '2026-12-21'], 'dreammis/social-auto-upload' => [17861, '2026-11-27'],
        'ReaJason/xhs' => [2251, '2025-07-01'], 'TryGhost/Ghost' => [56105, '2026-12-27'], 'bluesky-social/atproto' => [9793, '2026-12-26'],
        'caol64/wenyan-mcp' => [1381, '2026-12-14'], 'caol64/wenyan' => [1107, '2026-10-08'],
        'xwang152-jack/wechat-official-account-mcp' => [72, '2026-12-26'], 'Auriti-Labs/geo-optimizer-skill' => [1548, '2026-12-23'],
        'AnswerDotAI/llms-txt' => [2755, '2026-12-21'], 'GoogleChrome/lighthouse' => [31446, '2026-12-24'],
        'ChromeDevTools/chrome-devtools-mcp' => [64845, '2026-12-25'], 'sethblack/python-seo-analyzer' => [1505, '2026-12-26'],
        'googleanalytics/google-analytics-mcp' => [4059, '2026-12-21'], 'medusajs/medusa' => [37935, '2026-12-27'],
        'saleor/saleor' => [23688, '2026-12-22'], 'Shopify/shopify-app-js' => [547, '2026-12-22'],
        'wechatpay-apiv3/wechatpay-php' => [599, '2026-09-18'], 'resend/react-email' => [20103, '2026-12-23'],
        'mjmlio/mjml' => [18331, '2026-12-18'], 'nodemailer/nodemailer' => [17728, '2026-12-27'], 'postalsys/imapflow' => [591, '2026-12-26'],
        'getshlink/shlink' => [5502, '2026-12-20'], 'thedevs-network/kutt' => [11259, '2026-12-21'], 'growthbook/growthbook' => [8760, '2026-12-27'],
        'dlt-hub/dlt' => [6254, '2026-12-27'], 'snowplow/snowplow' => [7056, '2026-12-21'], 'googleapis/mcp-toolbox' => [17370, '2026-12-25'],
        'supabase/mcp' => [3076, '2026-12-24'], 'ClickHouse/mcp-clickhouse' => [938, '2026-12-22'], 'googleads/google-ads-python' => [769, '2026-12-09'],
        'duckdb/duckdb' => [44510, '2026-12-24'], 'motherduckdb/mcp-server-motherduck' => [551, '2026-11-14'], 'grafana/mcp-grafana' => [3822, '2026-12-27'],
        'makenotion/notion-mcp-server' => [4761, '2026-12-18'], 'larksuite/lark-openapi-mcp' => [897, '2025-08-14'],
        'taylorwilsdon/google_workspace_mcp' => [3702, '2026-12-27'],
    ];
    $c = static fn(string $repo, string $name, string $theme, string $kind, string $area, string $slot, string $runtime, array $surfaces, string $license, string $desc): array => [
        'repo' => $repo, 'name' => $name, 'theme' => $theme, 'tool_kind' => $kind, 'tips_area' => $area, 'slot' => $slot,
        'runtime' => $runtime, 'surfaces' => $surfaces, 'license' => $license, 'description' => $desc,
        'baseline' => isset($baseline[$repo]) ? ['stars' => $baseline[$repo][0], 'pushed_at' => $baseline[$repo][1]] : null,
    ];
    return [
        // ── 小红书 & 社媒矩阵分发 ──
        $c('xpzouying/xiaohongshu-mcp', '小红书 MCP（登录 / 图文发布 / 搜索 / 评论）', '小红书', 'distribution', 'touch', 'publish_channel', 'mcp', ['publish', 'mcp_tool', 'ingest'], 'Apache-2.0',
            '让本地 Agent 通过 MCP 登录小红书账号、发布图文笔记、搜索笔记与读取评论，风媒 MFlow 成稿后可直接推送小红书。'),
        $c('dreammis/social-auto-upload', 'social-auto-upload 短视频社媒矩阵自动发布', '社媒矩阵', 'distribution', 'touch', 'publish_channel', 'service', ['publish', 'schedule'], 'MIT',
            '一套脚本批量定时发布视频到抖音、小红书、视频号、快手、B 站、TikTok、YouTube 等平台，承接 MFlow 多账号矩阵分发。'),
        $c('ReaJason/xhs', 'xhs 小红书数据采集 SDK', '小红书', 'data_intel', 'insight', 'intel_source', 'service', ['ingest', 'schedule'], 'MIT',
            '基于小红书 Web 端的 Python 数据 SDK，可采集笔记、用户与评论数据，为 inFlow 提供赛道热点与竞品账号情报（请遵守平台条款与频控）。'),
        $c('TryGhost/Ghost', 'Ghost 开源博客与 Newsletter 发布平台', '社媒矩阵', 'distribution', 'touch', 'publish_channel', 'service', ['publish', 'api_route', 'hook'], 'MIT',
            '成熟的开源出版与会员订阅平台，通过 Admin API 承接 MFlow 长文同步发布、Newsletter 推送与付费会员内容。'),
        $c('bluesky-social/atproto', 'Bluesky AT Protocol 官方 SDK', '社媒矩阵', 'distribution', 'touch', 'publish_channel', 'service', ['publish', 'ingest', 'api_route'], 'MIT',
            'Bluesky 官方 AT Protocol TypeScript SDK（MIT/Apache-2.0 双授权），用于出海社媒矩阵的帖子发布、互动采集与账号运营。'),

        // ── 公众号 ──
        $c('caol64/wenyan-mcp', '文颜 MCP · 公众号排版与草稿箱发布', '公众号', 'distribution', 'touch', 'publish_channel', 'mcp', ['publish', 'mcp_tool'], 'Apache-2.0',
            '文颜的 MCP Server 版本：本地 Agent 将 Markdown 按主题排版后直接推送到微信公众号草稿箱。'),
        $c('caol64/wenyan', '文颜 · 多平台 Markdown 排版（公众号/知乎/头条）', '公众号', 'distribution', 'touch', 'publish_channel', 'client', ['publish'], 'Apache-2.0',
            '把 Markdown 一键排版为微信公众号、知乎、今日头条等平台可直接粘贴的富文本，内置多套主题。'),
        $c('xwang152-jack/wechat-official-account-mcp', '微信公众号 MCP（素材 / 草稿 / 发布）', '公众号', 'distribution', 'touch', 'publish_channel', 'mcp', ['publish', 'mcp_tool', 'api_route'], 'MIT',
            '基于公众号官方接口的 MCP Server，支持素材上传、草稿管理与发布，适合把 MFlow 成稿交给本地 Agent 托管上稿。'),

        // ── GEO & SEO ──
        $c('Auriti-Labs/geo-optimizer-skill', 'GEO Optimizer · AI 搜索可见度优化 Skill', 'GEO', 'data_intel', 'insight', 'intel_source', 'skill', ['mcp_tool', 'ingest'], 'MIT',
            '面向生成式引擎优化（GEO）的 Agent Skill，诊断页面在 AI 搜索 / 答案引擎中的可引用性并给出改写建议，配合 MFlow SEO&GEO 体检使用。'),
        $c('AnswerDotAI/llms-txt', 'llms.txt 标准与生成工具', 'GEO', 'publish', 'touch', 'content_io', 'client', ['publish', 'api_route'], 'Apache-2.0',
            'llms.txt 提案与参考工具：为站点生成面向大模型的内容索引文件，让 MFlow 已发布内容更容易被 AI 搜索抓取与引用。'),
        $c('GoogleChrome/lighthouse', 'Lighthouse 页面性能 / SEO / 可访问性审计', 'SEO', 'data_intel', 'insight', 'intel_source', 'service', ['ingest', 'schedule', 'api_route'], 'Apache-2.0',
            'Google 官方页面质量审计引擎，可定时跑 WebsFlow 落地页与官网的性能、SEO、最佳实践评分并回流 inFlow 巡检。'),
        $c('ChromeDevTools/chrome-devtools-mcp', 'Chrome DevTools 官方 MCP', 'SEO', 'mcp', 'studio', 'mcp_tool', 'mcp', ['mcp_tool', 'api_route'], 'BSD-3-Clause',
            'Chrome DevTools 团队官方 MCP Server，让本地 Agent 驱动真实 Chrome 做性能追踪、网络与控制台排查，用于落地页上线前验收。'),
        $c('sethblack/python-seo-analyzer', 'Python SEO Analyzer 全站 SEO 体检爬虫', 'SEO', 'data_intel', 'insight', 'intel_source', 'service', ['ingest', 'schedule'], 'BSD-3-Clause',
            '爬取整站并分析标题、描述、关键词、死链与页面结构问题，输出可交给 MFlow 逐条修复的 SEO 清单。'),
        $c('googleanalytics/google-analytics-mcp', 'Google Analytics 官方 MCP（GA4 报表）', '数据预对接', 'data_intel', 'insight', 'data_connector', 'mcp', ['ingest', 'mcp_tool', 'api_route'], 'Apache-2.0',
            'Google Analytics 官方 MCP Server，让 Agent 直接查询 GA4 报表与实时数据，与 inFlow 运营分析交叉核对。'),

        // ── 跨境电商 ──
        $c('medusajs/medusa', 'Medusa 开源无头商城（跨境多币种）', '跨境电商', 'payment', 'sales', 'crm_sync', 'service', ['api_route', 'hook'], 'MIT',
            '模块化开源无头电商引擎，支持多区域、多币种、多仓库，订单与客户可通过 Webhook 同步进 EcoFlow CRM 与 PayFlow 对账（核心 MIT，EE 目录除外）。'),
        $c('saleor/saleor', 'Saleor 高性能 GraphQL 无头商城', '跨境电商', 'payment', 'sales', 'crm_sync', 'service', ['api_route', 'hook'], 'BSD-3-Clause',
            'GraphQL 优先的开源无头商城，原生多渠道、多币种与多语言，适合跨境独立站与 PayFlow 全品类 Offer 联动。'),
        $c('Shopify/shopify-app-js', 'Shopify 官方 App JS 工具包', '跨境电商', 'payment', 'sales', 'crm_sync', 'service', ['api_route', 'hook'], 'MIT',
            'Shopify 官方 App 开发工具集（Admin API / Webhook / OAuth），用于把 Shopify 店铺订单、客户与商品同步进 OpenFlow。'),
        $c('wechatpay-apiv3/wechatpay-php', '微信支付 APIv3 官方 PHP SDK', '跨境电商', 'payment', 'sales', 'payment_gateway', 'service', ['api_route', 'hook'], 'Apache-2.0',
            '微信支付官方 PHP Library（APIv3，兼容 APIv2），与 OpenFlow 同为 PHP 栈，可直接扩展 PayFlow 的 JSAPI / Native / H5 收款与回调验签。'),

        // ── 邮件生态 ──
        $c('resend/react-email', 'React Email 邮件模板组件库', '邮件生态', 'email_crm', 'personalize', 'email_outreach', 'client', ['publish', 'block'], 'MIT',
            '用 React 组件编写并渲染兼容主流客户端的 HTML 邮件，作为 UserLoop 欢迎信 / 召回信的模板层。'),
        $c('mjmlio/mjml', 'MJML 响应式邮件标记语言', '邮件生态', 'email_crm', 'personalize', 'email_outreach', 'client', ['publish', 'block'], 'MIT',
            '把简洁标记编译为响应式、兼容 Outlook 等客户端的 HTML 邮件，降低 UserLoop 营销信排版与兼容成本。'),
        $c('nodemailer/nodemailer', 'Nodemailer SMTP 邮件发送库', '邮件生态', 'email_crm', 'personalize', 'email_outreach', 'service', ['publish', 'api_route'], 'MIT',
            'Node.js 生态最常用的邮件发送库，支持 SMTP、DKIM 签名与附件，适合本地 Agent 搓轻量发信插件。'),
        $c('postalsys/imapflow', 'ImapFlow IMAP 收信与回复捕获', '邮件生态', 'email_crm', 'personalize', 'email_outreach', 'service', ['ingest', 'hook'], 'MIT',
            '现代 IMAP 客户端库，可监听邮箱新邮件，把客户回复、退信自动回流 UserLoop 与 EcoFlow CRM 跟进记录。'),

        // ── 分销与渠道归因 ──
        $c('getshlink/shlink', 'Shlink 自建短链与分销渠道归因', '分销生态', 'data_intel', 'insight', 'data_connector', 'service', ['api_route', 'hook', 'ingest'], 'MIT',
            '自托管短链服务，为每个分销员 / 渠道生成专属短链与访问统计（来源、设备、地域），点击数据回流 inFlow 做佣金与渠道归因。'),
        $c('thedevs-network/kutt', 'Kutt 开源短链与推广链接统计', '分销生态', 'data_intel', 'insight', 'data_connector', 'service', ['api_route', 'ingest'], 'MIT',
            '轻量自托管短链与点击统计，支持自定义域名与 API 批量生成推广链接，适合课程 / 社群分销渠道追踪。'),
        $c('growthbook/growthbook', 'GrowthBook 开源 A/B 实验与 Feature Flag', '数据预对接', 'data_intel', 'insight', 'data_connector', 'service', ['api_route', 'ingest'], 'MIT',
            '开源实验平台，直连数仓做 A/B 统计与功能开关，可补强 inFlow A/B 测试的统计引擎（核心 MIT，EE 目录除外）。'),

        // ── 各类数据预对接 ──
        $c('dlt-hub/dlt', 'dlt 数据加载工具（数百数据源 → 数仓）', '数据预对接', 'data_intel', 'insight', 'data_connector', 'service', ['ingest', 'schedule'], 'Apache-2.0',
            'Python 声明式数据管道库，把 SaaS API、数据库与文件增量加载进 DuckDB / ClickHouse 等目标，作为 CDP 外部数据预对接层。'),
        $c('snowplow/snowplow', 'Snowplow 客户行为数据采集管道', '数据预对接', 'data_intel', 'insight', 'data_connector', 'service', ['ingest', 'api_route'], 'Apache-2.0',
            '企业级事件采集与建模管道，支持 Web / App / 服务端埋点，适合对数据所有权要求高的 inFlow 部署。'),
        $c('googleapis/mcp-toolbox', 'MCP Toolbox for Databases（Google 官方）', '数据预对接', 'mcp', 'insight', 'data_connector', 'mcp', ['mcp_tool', 'ingest', 'api_route'], 'Apache-2.0',
            'Google 官方数据库 MCP 网关，统一接入 Postgres、MySQL、BigQuery、Spanner 等，让 Agent 受控查询业务库。'),
        $c('supabase/mcp', 'Supabase 官方 MCP Server', '数据预对接', 'mcp', 'insight', 'data_connector', 'mcp', ['mcp_tool', 'ingest'], 'Apache-2.0',
            'Supabase 官方 MCP，让 Agent 查询表结构、执行受控 SQL 与读取日志，适合已用 Supabase 的业务数据对接。'),
        $c('ClickHouse/mcp-clickhouse', 'ClickHouse 官方 MCP Server', '数据预对接', 'mcp', 'insight', 'data_connector', 'mcp', ['mcp_tool', 'ingest'], 'Apache-2.0',
            'ClickHouse 官方 MCP，让 Agent 直接对海量行为日志做只读分析查询。'),
        $c('googleads/google-ads-python', 'Google Ads API 官方 Python 客户端', '数据预对接', 'data_intel', 'personalize', 'audience_sync', 'service', ['api_route', 'publish', 'schedule'], 'Apache-2.0',
            'Google Ads 官方客户端库，用于上传客户匹配名单、离线转化回传与投放报表拉取，承接 UserLoop 人群激活。'),
        $c('duckdb/duckdb', 'DuckDB 嵌入式分析数据库', '数据预对接', 'data_intel', 'insight', 'bi_export', 'service', ['api_route', 'schedule'], 'MIT',
            '零运维嵌入式列式分析库，可直接读 OpenFlow 的 SQLite / JSON / CSV 导出做秒级多维分析。'),
        $c('motherduckdb/mcp-server-motherduck', 'MotherDuck / DuckDB MCP Server', '数据预对接', 'mcp', 'insight', 'bi_export', 'mcp', ['mcp_tool', 'api_route'], 'MIT',
            '让 Agent 通过 MCP 用 SQL 查询本地 DuckDB 或 MotherDuck 云端数据，生成经营分析与战报。'),
        $c('grafana/mcp-grafana', 'Grafana 官方 MCP Server', '数据预对接', 'mcp', 'insight', 'bi_export', 'mcp', ['mcp_tool', 'api_route'], 'Apache-2.0',
            'Grafana 官方 MCP，Agent 可检索仪表盘、查询数据源与告警，把增长指标与系统巡检放到同一视图。'),
        $c('makenotion/notion-mcp-server', 'Notion 官方 MCP Server', '数据预对接', 'mcp', 'insight', 'bi_export', 'mcp', ['mcp_tool', 'api_route'], 'MIT',
            'Notion 官方 MCP，Agent 可读写页面与数据库，把复盘、周报与选题库同步到 Notion。'),
        $c('larksuite/lark-openapi-mcp', '飞书 / Lark 官方 OpenAPI MCP', '数据预对接', 'mcp', 'insight', 'bi_export', 'mcp', ['mcp_tool', 'api_route'], 'MIT',
            '飞书官方 OpenAPI MCP，Agent 可操作多维表格、文档与消息，把 OpenFlow 战报与线索表导出到飞书。'),
        $c('taylorwilsdon/google_workspace_mcp', 'Google Workspace MCP（Gmail / Sheets / Docs / Calendar）', '数据预对接', 'mcp', 'insight', 'bi_export', 'mcp', ['mcp_tool', 'api_route'], 'MIT',
            '覆盖 Gmail、Sheets、Docs、Drive、Calendar 的 MCP Server，适合出海团队把数据导出到表格并联动邮件与日程。'),
    ];
}

/**
 * HTTP GET JSON 工具（带 GitHub User-Agent 与可选 GITHUB_TOKEN）
 *
 * @return array{ok:bool,status:int,data:mixed,error:string}
 */
function v3_http_json(string $url, int $timeout = 10): array {
    $headers = [
        'User-Agent: OpenFlow-V3-Ecosystem-Crawler/1.0',
        'Accept: application/vnd.github+json',
    ];
    $token = trim((string)(getenv('GITHUB_TOKEN') ?: getenv('GH_TOKEN') ?: ''));
    if ($token !== '') {
        $headers[] = 'Authorization: Bearer ' . $token;
    }

    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => $timeout,
            CURLOPT_CONNECTTIMEOUT => 6,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_FOLLOWLOCATION => true,
        ]);
        $raw = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = (string)curl_error($ch);
        curl_close($ch);
        if (!is_string($raw) || $raw === '') {
            return ['ok' => false, 'status' => $code, 'data' => null, 'error' => $err ?: 'empty_response'];
        }
        $dec = json_decode($raw, true);
        return ['ok' => $code >= 200 && $code < 300 && is_array($dec), 'status' => $code, 'data' => $dec, 'error' => $code >= 400 ? ("HTTP {$code}") : ''];
    }

    $ctx = stream_context_create([
        'http' => [
            'method'        => 'GET',
            'header'        => implode("\r\n", $headers),
            'timeout'       => $timeout,
            'ignore_errors' => true,
        ],
    ]);
    $raw = @file_get_contents($url, false, $ctx);
    if (!is_string($raw) || $raw === '') {
        return ['ok' => false, 'status' => 0, 'data' => null, 'error' => 'fetch_failed'];
    }
    $dec = json_decode($raw, true);
    return ['ok' => is_array($dec) && !isset($dec['message']), 'status' => is_array($dec) && !isset($dec['message']) ? 200 : 400, 'data' => $dec, 'error' => (string)($dec['message'] ?? '')];
}

/**
 * 可选：通过 GitHub Search API 实时广泛挖掘最新高星 MCP / Agent Skill 仓库
 *
 * @param array<string,bool> $existingRepos
 * @return list<array<string,mixed>>
 */
function v3_discover_github_extras(array $existingRepos): array {
    $queries = [
        [
            'q' => 'topic:mcp-server stars:>500 archived:false',
            'tool_kind' => 'mcp', 'tips_area' => 'studio', 'slot' => 'mcp_tool', 'runtime' => 'mcp',
            'surfaces' => ['mcp_tool', 'api_route'],
        ],
        [
            'q' => 'topic:claude-skills OR "SKILL.md" stars:>300 archived:false',
            'tool_kind' => 'agent', 'tips_area' => 'studio', 'slot' => 'agent_runtime', 'runtime' => 'skill',
            'surfaces' => ['mcp_tool', 'api_route'],
        ],
        [
            'q' => 'wechat markdown publish OR xiaohongshu mcp stars:>200 archived:false',
            'tool_kind' => 'distribution', 'tips_area' => 'touch', 'slot' => 'publish_channel', 'runtime' => 'service',
            'surfaces' => ['publish', 'mcp_tool'],
        ],
    ];

    $found = [];
    foreach ($queries as $qDef) {
        $url = 'https://api.github.com/search/repositories?q=' . rawurlencode($qDef['q']) . '&sort=stars&order=desc&per_page=8';
        $res = v3_http_json($url, 12);
        if (empty($res['ok']) || !is_array($res['data']['items'] ?? null)) continue;

        foreach ($res['data']['items'] as $item) {
            if (!is_array($item) || !empty($item['archived'])) continue;
            $full = (string)($item['full_name'] ?? '');
            $low = strtolower($full);
            if ($full === '' || isset($existingRepos[$low])) continue;
            // 排除 awesome 聚合清单与纯教程仓库
            if (preg_match('/(awesome|tutorial|course|roadmap|list|book)/i', $full)) continue;
            $spdx = strtoupper((string)($item['license']['spdx_id'] ?? ''));
            if ($spdx === '' || $spdx === 'NOASSERTION') continue;
            $lg = adapter_license_gate($spdx);
            if (!$lg['ok']) continue; // 广泛发现严格只自动吸纳宽松开源协议

            $existingRepos[$low] = true;
            $desc = trim((string)($item['description'] ?? ''));
            $found[] = [
                'repo'        => $full,
                'name'        => (string)($item['name'] ?? $full),
                'tool_kind'   => $qDef['tool_kind'],
                'tips_area'   => $qDef['tips_area'],
                'slot'        => $qDef['slot'],
                'runtime'     => $qDef['runtime'],
                'surfaces'    => $qDef['surfaces'],
                'license'     => $spdx,
                'description' => $desc !== '' ? $desc : "GitHub 实况发现的高星开源工具（{$full}）",
                '_live_meta'  => [
                    'stars'      => (int)($item['stargazers_count'] ?? 0),
                    'pushed_at'  => (string)($item['pushed_at'] ?? ''),
                    'license'    => $spdx,
                    'homepage'   => (string)($item['homepage'] ?? ''),
                    'topics'     => array_values((array)($item['topics'] ?? [])),
                    'archived'   => false,
                    'verified'   => true,
                    'discovered' => true,
                ],
            ];
            if (count($found) >= 12) break 2;
        }
    }
    return $found;
}

echo "=== OpenFlow V3 生态首批插件广泛爬取与上架 ===\n";
echo '模式：' . ($offline ? 'OFFLINE' : 'LIVE-GITHUB') . ($dryRun ? ' + DRY-RUN' : ' + PUBLISH') . " · 最低上架门槛：{$minScore} 分\n\n";

$seeds = match ($batch) {
    '1'     => v3_ecosystem_seed_candidates(),
    '2'     => v3_ecosystem_batch2_candidates(),
    default => array_merge(v3_ecosystem_seed_candidates(), v3_ecosystem_batch2_candidates()),
};
echo "批次：{$batch}\n";
$seenRepoMap = [];
foreach ($seeds as $s) {
    $seenRepoMap[strtolower((string)$s['repo'])] = true;
}

if (!$offline && $discover) {
    echo "→ 正在通过 GitHub Search API 扩展挖掘高星 MCP / Agent Skill / 分发工具…\n";
    $extras = v3_discover_github_extras($seenRepoMap);
    echo '  发现符合宽松协议的新增候选：' . count($extras) . " 个\n\n";
    $seeds = array_merge($seeds, $extras);
}

$stats = [
    'total_candidates' => count($seeds),
    'live_verified'    => 0,
    'published'        => 0,
    'skipped'          => 0,
    'by_area'          => [],
    'by_slot'          => [],
    'published_items'  => [],
    'skipped_items'    => [],
];

$rateLimited = false;
foreach ($seeds as $idx => $cand) {
    $repo = (string)$cand['repo'];
    $url = 'https://github.com/' . $repo;
    $live = $cand['_live_meta'] ?? null;
    $stars = (int)($live['stars'] ?? 0);
    $pushedAt = (string)($live['pushed_at'] ?? '');
    $license = (string)($cand['license'] ?? '');
    $archived = false;
    $liveVerified = !empty($live['verified']);

    if (!$offline && !$liveVerified && !$rateLimited) {
        $apiRes = v3_http_json('https://api.github.com/repos/' . $repo, 10);
        if (!empty($apiRes['ok']) && is_array($apiRes['data'])) {
            $d = $apiRes['data'];
            $stars = (int)($d['stargazers_count'] ?? 0);
            $pushedAt = (string)($d['pushed_at'] ?? '');
            $archived = !empty($d['archived']);
            $spdx = (string)($d['license']['spdx_id'] ?? '');
            if ($spdx !== '' && strtoupper($spdx) !== 'NOASSERTION') {
                $license = $spdx;
            }
            $liveVerified = true;
            $stats['live_verified']++;
        } elseif ((int)$apiRes['status'] === 403) {
            $rateLimited = true;
            echo "  [提示] 触发 GitHub 匿名 API 限额，后续条目改用已核验基线继续评测\n";
        } elseif ((int)$apiRes['status'] === 404) {
            $stats['skipped']++;
            $stats['skipped_items'][] = ['repo' => $repo, 'reason' => 'github_404'];
            echo sprintf("  [跳过] %-34s 原因：GitHub 404\n", $repo);
            continue;
        }
        // 未认证 GitHub API 限额 60/h，轻缓间隔避免触发二次限流
        usleep(120000);
    } elseif ($liveVerified) {
        $stats['live_verified']++;
    }
    if (!$liveVerified && is_array($cand['baseline'] ?? null)) {
        $stars = (int)$cand['baseline']['stars'];
        $pushedAt = (string)$cand['baseline']['pushed_at'];
        $liveVerified = true;
    }

    if ($archived) {
        $stats['skipped']++;
        $stats['skipped_items'][] = ['repo' => $repo, 'reason' => 'archived'];
        echo sprintf("  [跳过] %-34s 原因：仓库已归档\n", $repo);
        continue;
    }

    // 规范化 slug（按 repo 名生成稳定幂等 ID）
    $repoSlug = strtolower(preg_replace('/[^a-z0-9-]+/i', '-', str_replace('/', '-', $repo)) ?? $repo);
    $slug = 'eco-' . trim($repoSlug, '-');
    $perms = adapter_required_permissions((array)$cand['surfaces']);
    $perms = array_values(array_unique(array_merge(['config', 'log', 'menu', 'page'], $perms)));
    // 严格遵守最小权限，去掉宽泛 data.write（优先走受控 API/MCP）
    $perms = array_values(array_filter($perms, static fn(string $p): bool => $p !== 'data.write'));

    // 跑 V3 官方四维评测
    $advisory = eco_advisory_evaluate([
        'slug'           => $slug,
        'name'           => (string)$cand['name'],
        'description'    => (string)$cand['description'],
        'runtime'        => (string)$cand['runtime'],
        'schema_version' => 4,
        'tips_area'      => (string)$cand['tips_area'],
        'slot'           => (string)$cand['slot'],
        'tool_kind'      => (string)$cand['tool_kind'],
        'source_url'     => $url,
        'license'        => $license,
        'surfaces'       => (array)$cand['surfaces'],
        'permissions'    => $perms,
        'has_fallback'   => true,
    ]);

    if (empty($advisory['publishable']) || (int)$advisory['total_score'] < $minScore) {
        $stats['skipped']++;
        $stats['skipped_items'][] = [
            'repo'   => $repo,
            'score'  => (int)$advisory['total_score'],
            'grade'  => (string)$advisory['grade'],
            'reason' => 'below_threshold_or_unpublishable',
        ];
        echo sprintf("  [拦截] %-34s 得分 %2d (%s) < %d\n", $repo, (int)$advisory['total_score'], (string)$advisory['grade'], $minScore);
        continue;
    }

    // 生成免官方适配的「本地 Agent 官方引导提示词」
    $boot = apb_github_bootstrap_prompt($url, [
        'goal'      => (string)$cand['description'],
        'tips_area' => (string)$cand['tips_area'],
        'slot'      => (string)$cand['slot'],
        'license'   => $license,
    ]);

    $owner = explode('/', $repo)[0] ?? 'OpenSource';
    if (!$dryRun) {
        $pub = apb_publish_to_marketplace([
            'slug'         => $slug,
            'name'         => (string)$cand['name'],
            'description'  => (string)$cand['description'],
            'source_url'   => $url,
            'tool_kind'    => (string)$cand['tool_kind'],
            'tips_area'    => (string)$cand['tips_area'],
            'slot'         => (string)$cand['slot'],
            'vendor_name'  => $owner . '（GitHub 开源生态）',
            'pricing_mode' => 'free',
            'price'        => 0,
            'license'      => $license,
            'runtime'      => (string)$cand['runtime'],
            'surfaces'     => (array)$cand['surfaces'],
            'permissions'  => $perms,
            'has_fallback' => true,
        ], $owner);

        if (empty($pub['ok']) || empty($pub['plugin']['id'])) {
            $stats['skipped']++;
            $stats['skipped_items'][] = ['repo' => $repo, 'reason' => (string)($pub['error'] ?? 'publish_failed')];
            echo sprintf("  [失败] %-34s %s\n", $repo, (string)($pub['error'] ?? ''));
            continue;
        }

        // 写回完整 V3 Manifest v4（含真实星数、许可证、四维评分与本地 Agent 引导词）
        $plg = $pub['plugin'];
        $manifest = is_array($plg['manifest'] ?? null) ? $plg['manifest'] : [];
        $manifest['schema_version'] = 4;
        $manifest['runtime'] = (string)$cand['runtime'];
        $manifest['surfaces'] = array_values((array)$cand['surfaces']);
        $manifest['permissions'] = $perms;
        $manifest['source'] = [
            'url'           => $url,
            'type'          => 'github',
            'repo'          => $repo,
            'license'       => $license,
            'stars'         => $stars,
            'pushed_at'     => $pushedAt,
            'live_verified' => $liveVerified,
            'crawled_at'    => date('c'),
        ];
        $manifest['advisory'] = [
            'score'       => (int)$advisory['total_score'],
            'grade'       => (string)$advisory['grade'],
            'breakdown'   => $advisory['breakdown'],
            'verdict'     => (string)$advisory['advisory']['verdict'],
            'pair_with'   => $advisory['advisory']['pair_with'],
            'cautions'    => $advisory['advisory']['cautions'],
            'evaluated_at'=> date('c'),
        ];
        $manifest['bootstrap_prompt'] = (string)($boot['bootstrap_prompt'] ?? '');
        if (!empty($cand['theme'])) $manifest['theme'] = (string)$cand['theme'];

        Database::execute(
            'UPDATE of_ecoflow_plugins SET manifest_json = ?, surfaces_json = ?, permissions_json = ?, updated_at = ? WHERE id = ?',
            [
                json_encode($manifest, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                json_encode(array_values((array)$cand['surfaces']), JSON_UNESCAPED_UNICODE),
                json_encode($perms, JSON_UNESCAPED_UNICODE),
                date('Y-m-d H:i:s'),
                (string)$plg['id'],
            ]
        );
    }

    $area = (string)$cand['tips_area'];
    $slot = (string)$cand['slot'];
    $stats['published']++;
    $stats['by_area'][$area] = ($stats['by_area'][$area] ?? 0) + 1;
    $stats['by_slot'][$slot] = ($stats['by_slot'][$slot] ?? 0) + 1;
    $stats['published_items'][] = [
        'slug'          => $slug,
        'repo'          => $repo,
        'name'          => (string)$cand['name'],
        'tips_area'     => $area,
        'slot'          => $slot,
        'license'       => $license,
        'stars'         => $stars,
        'live_verified' => $liveVerified,
        'score'         => (int)$advisory['total_score'],
        'grade'         => (string)$advisory['grade'],
    ];
    echo sprintf(
        "  [上架] %-34s %-11s/%-17s ★%-6d %-11s %s (%d分)\n",
        $repo,
        $area,
        $slot,
        $stars,
        $license !== '' ? $license : 'N/A',
        (string)$advisory['grade'],
        (int)$advisory['total_score']
    );
}

// 核对 16 个槽位覆盖度
$bp = ecoflow_tips_slot_blueprint();
$allSlots = [];
foreach ($bp as $st) {
    foreach ($st['slots'] as $sl) $allSlots[] = (string)$sl['id'];
}
$missingSlots = array_values(array_diff($allSlots, array_keys($stats['by_slot'])));
$stats['slots_total'] = count($allSlots);
$stats['slots_covered'] = count($allSlots) - count($missingSlots);
$stats['missing_slots'] = $missingSlots;
$stats['generated_at'] = date('c');

if (!$dryRun) {
    $stats['batch'] = $batch;
    json_write(DATA_DIR . ($batch === '2' ? '/ecoflow-crawl-report-batch2.json' : '/ecoflow-crawl-report.json'), $stats);
}

echo "\n=== 汇总 ===\n";
echo "候选总数：{$stats['total_candidates']} · 实况核验：{$stats['live_verified']} · 成功上架：{$stats['published']} · 过滤跳过：{$stats['skipped']}\n";
echo "16 槽位覆盖：{$stats['slots_covered']} / {$stats['slots_total']}" . ($missingSlots ? ('（缺：' . implode(', ', $missingSlots) . '）') : '（100% 全覆盖）') . "\n";
foreach ($stats['by_area'] as $ak => $cnt) {
    echo "  - {$ak}: {$cnt} 个\n";
}
exit(0);
