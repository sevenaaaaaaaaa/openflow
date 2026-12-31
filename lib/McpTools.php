<?php
declare(strict_types=1);
/**
 * MCP 工具注册表（单一来源）
 *
 * 【为什么单独抽出来】MCP server（mcp-server.php）与对外「开发者」页面必须用同一份定义：
 * 否则文档会漂移——页面上列的工具与真实可调用的工具不一致，是最容易骗到人的一类错误。
 */
function mcp_tools(): array
{
    return [
    [
        'name' => 'articles_list',
        'description' => '列出文章（支持 category/status 过滤）',
        'inputSchema' => ['type'=>'object','properties'=>['category'=>['type'=>'string'],'status'=>['type'=>'string']]],
    ],
    [
        'name' => 'article_get',
        'description' => '获取单篇文章详情',
        'inputSchema' => ['type'=>'object','properties'=>['id'=>['type'=>'string']],'required'=>['id']],
    ],
    [
        'name' => 'article_create',
        'description' => '创建文章',
        'inputSchema' => ['type'=>'object','properties'=>['title'=>['type'=>'string'],'content'=>['type'=>'string'],'category'=>['type'=>'string'],'status'=>['type'=>'string']],'required'=>['title','content']],
    ],
    [
        'name' => 'article_publish',
        'description' => '发布文章',
        'inputSchema' => ['type'=>'object','properties'=>['id'=>['type'=>'string']],'required'=>['id']],
    ],
    [
        'name' => 'members_list',
        'description' => '列出会员',
        'inputSchema' => ['type'=>'object','properties'=>[]],
    ],
    [
        'name' => 'leads_count',
        'description' => '统计表单线索',
        'inputSchema' => ['type'=>'object','properties'=>[]],
    ],
    [
        'name' => 'orders_revenue',
        'description' => '统计订单收入',
        'inputSchema' => ['type'=>'object','properties'=>[]],
    ],
    [
        'name' => 'search',
        'description' => '全局搜索文章/课程/页面',
        'inputSchema' => ['type'=>'object','properties'=>['q'=>['type'=>'string']],'required'=>['q']],
    ],
    [
        'name' => 'sentiment_scan',
        'description' => '舆情采集指定主题',
        'inputSchema' => ['type'=>'object','properties'=>['topicId'=>['type'=>'string']],'required'=>['topicId']],
    ],
    [
        'name' => 'sentiment_topics',
        'description' => '列出舆情监控主题',
        'inputSchema' => ['type'=>'object','properties'=>[]],
    ],
    [
        'name' => 'skills_list',
        'description' => '列出生态市场中可用的技能（Skill）',
        'inputSchema' => ['type'=>'object','properties'=>['type'=>['type'=>'string']]],
    ],
    [
        'name' => 'skill_execute',
        'description' => '执行一个技能（Skill）：prompt 返回提示词，tool 返回数据',
        'inputSchema' => ['type'=>'object','properties'=>['id'=>['type'=>'string'],'params'=>['type'=>'object']],'required'=>['id']],
    ],
    [
        'name' => 'contributions_list',
        'description' => '列出社区参与者贡献的、已开放为可调用能力的内容与工具（OIA 贡献三通）',
        'inputSchema' => ['type'=>'object','properties'=>['limit'=>['type'=>'integer']]],
    ],
    [
        'name' => 'contributions_recommend',
        'description' => '按兴趣标签推荐社区贡献物（平台分发：把对的东西送到对的人面前）',
        'inputSchema' => ['type'=>'object','properties'=>['interests'=>['type'=>'array','items'=>['type'=>'string']],'limit'=>['type'=>'integer']]],
    ],
    // ── 增长 OS 对外：整台增长引擎成为可被外部 Agent 调用的工具 ──
    [
        'name' => 'growth_next_best_action',
        'description' => '增长大脑：给出"现在最该动的人 + 下一最佳动作 + 理由"（读画像与成交真相，只提议不执行）',
        'inputSchema' => ['type'=>'object','properties'=>['limit'=>['type'=>'integer']]],
    ],
    [
        'name' => 'growth_goal_status',
        'description' => '当前增长目标与进度（指标/目标值/已完成/领先或落后）',
        'inputSchema' => ['type'=>'object','properties'=>[]],
    ],
    [
        'name' => 'growth_conversion_truth',
        'description' => '成交真相：哪个来源/分群真的转化成收入（按收入排，不是访问量）',
        'inputSchema' => ['type'=>'object','properties'=>[]],
    ],
    [
        'name' => 'growth_ask_data',
        'description' => '用一句自然语言问站点数据，基于已算好的真实指标作答（不编造）',
        'inputSchema' => ['type'=>'object','properties'=>['question'=>['type'=>'string']],'required'=>['question']],
    ],
    // ── 动作类工具（线B：agent 可执行） ──
    ['name'=>'flow_run', 'description'=>'触发一个流程事件（flow_handle），驱动自动化/画布',
     'inputSchema'=>['type'=>'object','properties'=>['event'=>['type'=>'string'],'context'=>['type'=>'object']],'required'=>['event']]],
    ['name'=>'automation_run', 'description'=>'按触发器手动运行一条自动化流程',
     'inputSchema'=>['type'=>'object','properties'=>['trigger'=>['type'=>'string'],'context'=>['type'=>'object']],'required'=>['trigger']]],
    ['name'=>'cdp_add_tag', 'description'=>'给 CDP 用户画像打一个标签',
     'inputSchema'=>['type'=>'object','properties'=>['visitor_id'=>['type'=>'string'],'tag'=>['type'=>'string']],'required'=>['visitor_id','tag']]],
    ['name'=>'email_send', 'description'=>'发送一封邮件（走已配置邮件渠道）',
     'inputSchema'=>['type'=>'object','properties'=>['email'=>['type'=>'string'],'subject'=>['type'=>'string'],'content'=>['type'=>'string']],'required'=>['email']]],
    ['name'=>'lead_create', 'description'=>'创建一条 CRM 线索（lead）',
     'inputSchema'=>['type'=>'object','properties'=>['email'=>['type'=>'string'],'name'=>['type'=>'string']],'required'=>['email']]],
    // ── P3 九类统一业务对象与跨产品 AI 目标编排 ──
    ['name'=>'objects_catalog', 'description'=>'获取 OpenFlow 九类统一业务对象（Person/Asset/Campaign/Page/Journey/Order/Entitlement/Insight/Action）的权威写主、引用关系与全域计数快照',
     'inputSchema'=>['type'=>'object','properties'=>['include_overview'=>['type'=>'boolean']]]],
    ['name'=>'objects_query', 'description'=>'按统一对象类型查询业务对象（支持 q 搜索、status 状态与 person 邮箱过滤）',
     'inputSchema'=>['type'=>'object','required'=>['type'],'properties'=>['type'=>['type'=>'string'],'q'=>['type'=>'string'],'status'=>['type'=>'string'],'person'=>['type'=>'string'],'limit'=>['type'=>'integer']]]],
    ['name'=>'person_360', 'description'=>'查询单个客户（Person）的完整 360° 跨模块图谱：画像、线索、PayFlow 订单、统一订阅、学院学籍、旅程、AI 提案与完整时间线',
     'inputSchema'=>['type'=>'object','required'=>['id'],'properties'=>['id'=>['type'=>'string']]]],
    ['name'=>'goal_orchestrate', 'description'=>'按业务目标编排跨 TIPS 家族能力执行计划（默认 dry_run 只读规划；materialize_actions=true 时仅写入待审批 Action 提案与选题草稿）',
     'inputSchema'=>['type'=>'object','required'=>['goal'],'properties'=>['goal'=>['type'=>'string'],'keyword'=>['type'=>'string'],'target_revenue'=>['type'=>'number'],'product_slug'=>['type'=>'string'],'course_slug'=>['type'=>'string'],'materialize_actions'=>['type'=>'boolean']]]],
    ['name'=>'seo_report_list', 'description'=>'列出历史 SEO 周报/月报强制环比报告摘要列表',
     'inputSchema'=>['type'=>'object','properties'=>['period_type'=>['type'=>'string','description'=>'weekly 或 monthly'],'limit'=>['type'=>'integer']]]],
    ['name'=>'seo_report_generate', 'description'=>'按 RULES-10 标准生成 SEO 周报或月报（强制环比、不等长窗口日均值、三段式洞察，可选自动将衰减页推入 MFlow decay_rework）',
     'inputSchema'=>['type'=>'object','properties'=>['period_type'=>['type'=>'string','description'=>'weekly 或 monthly'],'anchor_date'=>['type'=>'string','description'=>'YYYY-MM-DD'],'enqueue_decay'=>['type'=>'boolean']]]],
    // ── V2 本地强 Agent 赋能：能力画布 + 统一拍板提案 + Offer/Campaign + EcoFlow 生态 ──
    ['name'=>'decisions_pending', 'description'=>'查询统一拍板台（DecisionDesk）当前所有待人工审批的提案、草稿、四轨道闸门与异常核账',
     'inputSchema'=>['type'=>'object','properties'=>['kind'=>['type'=>'string','description'=>'all|ai_decision|mflow_gate|draft_article|payflow_exception|inflow_verify'],'limit'=>['type'=>'integer']]]],
    ['name'=>'proposal_submit', 'description'=>'【安全写操作】本地强 Agent 提交可执行业务提案到 OpenFlow 统一拍板台（人拍板后才触发真实发券/发信/发布，绝不越权执行）',
     'inputSchema'=>['type'=>'object','required'=>['action_type','subject'],'properties'=>['action_type'=>['type'=>'string','description'=>'issue_coupon|send_email|publish_article|grant_offer|invite_partner|add_tag'],'target_email'=>['type'=>'string'],'subject'=>['type'=>'string'],'body'=>['type'=>'string'],'coupon_code'=>['type'=>'string'],'coupon_value'=>['type'=>'number'],'offer_slug'=>['type'=>'string'],'tag'=>['type'=>'string']]]],
    ['name'=>'canvas_plan_intent', 'description'=>'调用 V1 意图画布引擎：输入自然语言业务需求，返回推荐的后台能力节点链与备选扩展能力池',
     'inputSchema'=>['type'=>'object','required'=>['intent'],'properties'=>['intent'=>['type'=>'string'],'scope'=>['type'=>'string','description'=>'studio|touch|insight|personalize|sales']]]],
    ['name'=>'canvas_execute_node', 'description'=>'在 V1 能力画布中执行单个后台真实能力节点（如创建落地页模板、生成埋点代码、写入 MFlow 选题、建 Offer 等）',
     'inputSchema'=>['type'=>'object','required'=>['node_id'],'properties'=>['node_id'=>['type'=>'string'],'params'=>['type'=>'object']]]],
    ['name'=>'canvas_save_flow', 'description'=>'将画布节点链保存为编排记录（进入 CanvasSystem/FlowWorkspace；只是能力链记录，不会自动运行），可选 mode=loop 另存 Loop 定义',
     'inputSchema'=>['type'=>'object','required'=>['node_ids'],'properties'=>['name'=>['type'=>'string'],'intent'=>['type'=>'string'],'node_ids'=>['type'=>'array','items'=>['type'=>'string']],'mode'=>['type'=>'string','description'=>'flow 或 loop']]]],
    ['name'=>'knowledge_search', 'description'=>'检索公司知识库（语义优先，回落关键词），返回可引用的条目与片段；写稿/改稿前先查知识库，写作链路（编辑器 AI、创作台）也会自动引用',
     'inputSchema'=>['type'=>'object','required'=>['query'],'properties'=>['query'=>['type'=>'string','description'=>'检索问题或主题'],'limit'=>['type'=>'integer','description'=>'返回条数 1-10，默认 5']]]],
    ['name'=>'offers_list', 'description'=>'列出 OpenFlow 全品类 Offer 商品权益包（含售价、品类、分佣比例与嵌入购买代码）',
     'inputSchema'=>['type'=>'object','properties'=>['limit'=>['type'=>'integer']]]],
    ['name'=>'campaigns_list', 'description'=>'列出当前所有统一增长战役（Campaign）及其目标营收与实时状态',
     'inputSchema'=>['type'=>'object','properties'=>['limit'=>['type'=>'integer']]]],
    ['name'=>'ecoflow_blueprint', 'description'=>'获取 EcoFlow Studio + TIPS 五阶段 16 个开放插件槽位蓝图、官方标杆插件与已上架生态插件目录',
     'inputSchema'=>['type'=>'object','properties'=>[]]],
    // ── V3 Agent 原生生态（免官方适配自搓/GitHub 适配 + 官方评测打分与使用建议） ──
    ['name'=>'ecosystem_introspect', 'description'=>'【V3 生态内省】读取当前 OpenFlow 后台 16 个 TIPS 槽位、9 类统一对象、44 个魔块、权限白名单与 Manifest v4 模板，供本地 Agent 现场自搓插件或 Skill',
     'inputSchema'=>['type'=>'object','properties'=>[]]],
    ['name'=>'ecosystem_github_bootstrap', 'description'=>'【V3 GitHub 免官方适配】输入任意 GitHub 仓库/Skill/脚本 URL，生成标准化官方引导适配提示词 + 初步官方评测打分与 TIPS 落位建议',
     'inputSchema'=>['type'=>'object','required'=>['github_url'],'properties'=>['github_url'=>['type'=>'string'],'goal'=>['type'=>'string'],'tips_area'=>['type'=>'string'],'slot'=>['type'=>'string'],'license'=>['type'=>'string']]]],
    ['name'=>'ecosystem_evaluate', 'description'=>'【V3 官方评测打分】对任意插件/Skill 清单执行四维自动化评估（安全35/契约30/协同20/合规15），返回 0-100 分、A+~Risk 等级与 TIPS 使用建议',
     'inputSchema'=>['type'=>'object','required'=>['name'],'properties'=>['slug'=>['type'=>'string'],'name'=>['type'=>'string'],'description'=>['type'=>'string'],'runtime'=>['type'=>'string'],'tips_area'=>['type'=>'string'],'slot'=>['type'=>'string'],'source_url'=>['type'=>'string'],'license'=>['type'=>'string'],'permissions'=>['type'=>'array','items'=>['type'=>'string']],'surfaces'=>['type'=>'array','items'=>['type'=>'string']]]]],
    ['name'=>'ecosystem_install_local', 'description'=>'【V3 自有后台直装】本地 Agent 将自搓或从 GitHub 适配的声明式插件/Skill 直接安装到当前用户自有 OpenFlow 后台（private_installed，零改核心 PHP，经高危权限闸门校验）',
     'inputSchema'=>['type'=>'object','required'=>['name'],'properties'=>['slug'=>['type'=>'string'],'name'=>['type'=>'string'],'description'=>['type'=>'string'],'kind'=>['type'=>'string','description'=>'skill 或 plugin'],'runtime'=>['type'=>'string'],'source_url'=>['type'=>'string'],'tips_area'=>['type'=>'string'],'slot'=>['type'=>'string'],'license'=>['type'=>'string'],'permissions'=>['type'=>'array','items'=>['type'=>'string']],'surfaces'=>['type'=>'array','items'=>['type'=>'string']],'prompt_content'=>['type'=>'string']]]],
    // ── UserLoop 增长 Loop：洞察自动汇总 → 快速建 Loop → 跑一轮 → 回验反哺 → 放量自转 ──
    ['name'=>'userloop_insights', 'description'=>'【UserLoop 增长 Loop】读取自动汇总到 UserLoop 的洞察（CDP 结论 / inFlow 分群 / 标签特征 / Loop 回验反馈），每条含人群、建议动作、验证目标与窗口；把 insight_id 交给 userloop_create_loop 可一键建 Loop',
     'inputSchema'=>['type'=>'object','properties'=>['kind'=>['type'=>'string','description'=>'all|cdp|segment|tag|loop'],'limit'=>['type'=>'integer'],'refresh'=>['type'=>'boolean','description'=>'true 时强制重新汇总 CDP/分群/标签洞察']]]],
    ['name'=>'userloop_loops', 'description'=>'【UserLoop 增长 Loop】查看增长 Loop 列表、累计触达/转化/有效率，或传 loop_id 查看单个 Loop 的每轮执行与回验详情',
     'inputSchema'=>['type'=>'object','properties'=>['loop_id'=>['type'=>'string'],'status'=>['type'=>'string','description'=>'active|paused|archived'],'limit'=>['type'=>'integer']]]],
    ['name'=>'userloop_create_loop', 'description'=>'【UserLoop 增长 Loop】用洞察/自然语言人群/分群/标签快速创建增长 Loop：洞察进来 → 跑一圈动作 → 新数据回验 → 有效放量。传 insight_id 可复用洞察的人群/动作/目标；也可显式传 audience + action；run_now=true 创建后立刻跑第一轮',
     'inputSchema'=>['type'=>'object','properties'=>['insight_id'=>['type'=>'string'],'name'=>['type'=>'string'],'audience'=>['type'=>'object','description'=>'{"type":"segment|tag|lifecycle|dormant|active|active_unpurchased|new|purchased|unpurchased|nl|all", ...}；也可传字符串当自然语言筛选'],'audience_query'=>['type'=>'string','description'=>'自然语言人群描述（等同 audience.type=nl）'],'action'=>['type'=>'object','description'=>'{"type":"send_email|send_coupon|add_tag|notify", ...}'],'goal_event'=>['type'=>'string','description'=>'purchase|form_submit|activation|page_view|signup 或自定义事件名'],'window_days'=>['type'=>'integer'],'auto_scale'=>['type'=>'boolean','description'=>'回验有效后心跳自动触达新流入人群放量下一轮'],'run_now'=>['type'=>'boolean','description'=>'创建后立刻跑第一轮'],'max_rounds'=>['type'=>'integer'],'holdout_pct'=>['type'=>'integer','description'=>'增量对照：每轮留出该比例（0-50）的人不触达，回验时用触达组 vs 对照组判定；0 = 关闭']]]],
    ['name'=>'userloop_loop_action', 'description'=>'【UserLoop 增长 Loop】操作已有 Loop：run=跑下一轮（自动只触达此前未触达的新流入人群）、verify=立即回验（可传 round_id，或回验该 Loop 全部待回验轮次）、scale=放量跑下一轮（可传 audience 扩大筛选）、pause/resume/archive=启停归档',
     'inputSchema'=>['type'=>'object','required'=>['loop_id','action'],'properties'=>['loop_id'=>['type'=>'string'],'action'=>['type'=>'string','description'=>'run|verify|scale|pause|resume|archive'],'round_id'=>['type'=>'string'],'audience'=>['type'=>'object']]]],
];
}

/** 工具名 → 说明（给文档/校验用） */
function mcp_tool_names(): array
{
    $out = [];
    foreach (mcp_tools() as $t) {
        $n = (string) ($t['name'] ?? '');
        if ($n !== '') $out[$n] = (string) ($t['description'] ?? '');
    }
    return $out;
}
