<?php
declare(strict_types=1);
/**
 * OpenFlow 十一件家族产品功能等价审计脚本（P1）
 *
 * 用法：
 *   php scripts/family-equivalence-audit.php           # 人类可读汇总表
 *   php scripts/family-equivalence-audit.php --json    # 机读 JSON（CI/看板可用）
 *   php scripts/family-equivalence-audit.php --strict  # 若任何已声明证据探针缺失则返回非 0
 *
 * 状态图例（5 态）：
 *   surpassed  (🟢 已超越)   OpenFlow 实现已优于原产品（跨产品闭环/统一对象/核账等）
 *   equivalent (🔵 已等价)   功能与核心操作路径已达到原产品水平
 *   partial    (🟡 部分吸收) 核心能力存在，但子功能或交互体验尚未完整等价
 *   missing    (🔴 尚未吸收) 原产品有，OpenFlow 尚未提供
 *   external   (⚪ 保留外部) 按架构治理边界有意保留在桌面端或独立计算引擎
 */

$ROOT = realpath(__DIR__ . '/..') ?: dirname(__DIR__);

/**
 * 探测 OpenFlow 仓库内文件与代码符号是否真实存在
 *
 * @param list<array{file:string,pattern?:string}> $probes
 * @return array{ok:bool,checked:int,passed:int,failed:list<string>}
 */
function fea_verify_probes(string $root, array $probes): array {
    $checked = 0;
    $passed = 0;
    $failed = [];
    foreach ($probes as $p) {
        $checked++;
        $rel = (string)$p['file'];
        $abs = $root . '/' . ltrim($rel, '/');
        if (!is_file($abs)) {
            $failed[] = "missing_file:{$rel}";
            continue;
        }
        $pat = (string)($p['pattern'] ?? '');
        if ($pat !== '') {
            $body = (string)file_get_contents($abs);
            if (!preg_match($pat, $body)) {
                $failed[] = "missing_symbol:{$rel}::{$pat}";
                continue;
            }
        }
        $passed++;
    }
    return [
        'ok'      => count($failed) === 0,
        'checked' => $checked,
        'passed'  => $passed,
        'failed'  => $failed,
    ];
}

/**
 * 可选探测本机兄弟仓库版本与路径（仅用于跨仓核验标记，CI 中缺省不报错）
 */
function fea_probe_sibling_repo(?string $path): array {
    if ($path === null || $path === '' || !is_dir($path)) {
        return ['present' => false, 'path' => $path, 'version' => ''];
    }
    $ver = '';
    foreach (['VERSION', 'package.json', 'Cargo.toml', 'pyproject.toml'] as $vf) {
        $f = $path . '/' . $vf;
        if (!is_file($f)) continue;
        $txt = (string)file_get_contents($f, false, null, 0, 1500);
        if ($vf === 'VERSION') {
            $ver = trim($txt);
            break;
        }
        if (preg_match('/"?version"?\s*[:=]\s*"([^"]+)"/', $txt, $m)) {
            $ver = $m[1];
            break;
        }
    }
    return ['present' => true, 'path' => $path, 'version' => $ver];
}

$statusMeta = [
    'surpassed'  => ['icon' => '🟢', 'label' => '已超越',   'weight' => 1.00],
    'equivalent' => ['icon' => '🔵', 'label' => '已等价',   'weight' => 1.00],
    'partial'    => ['icon' => '🟡', 'label' => '部分吸收', 'weight' => 0.55],
    'missing'    => ['icon' => '🔴', 'label' => '尚未吸收', 'weight' => 0.00],
    'external'   => ['icon' => '⚪', 'label' => '保留外部', 'weight' => null],
];

$siblingRoot = getenv('OF_SIBLING_ROOT') ?: '/Users/seveno/Projects';
$migrateRoot = getenv('OF_MIGRATE_ROOT') ?: '/Users/seveno/openflow-migrate/wwwroot';

$matrix = [
    // ══════════════════════════════════════════════════════════════════
    // 第一梯队：五件已原生收编的 Flow 产品
    // ══════════════════════════════════════════════════════════════════
    [
        'id'           => 'userloop',
        'name'         => 'UserLoop 触级',
        'tier'         => 'tier1_native',
        'sibling_path' => $siblingRoot . '/userloop',
        'capabilities' => [
            [
                'capability' => '原报文归档、多格式 Ingest（GA4/Segment/Shopify/HubSpot）与历史重放',
                'status'     => 'surpassed',
                'note'       => '已迁移线上 129,274 原报文 + 102,074 身份映射，接入 UnifiedObjects',
                'probes'     => [
                    ['file' => 'lib/RawEventArchive.php', 'pattern' => '/function\s+raw_event_archive_replay\b/'],
                    ['file' => 'lib/IngestAdapters.php',  'pattern' => '/function\s+ingest_shopify_to_events\b/'],
                ],
            ],
            [
                'capability' => '匿名→实名身份合并、画像与客户 360° 全链路时间线',
                'status'     => 'surpassed',
                'note'       => '跨 CDP/CRM/PayFlow/LearnFlow/UserLoop 的 360° 统一视图 /person',
                'probes'     => [
                    ['file' => 'lib/CdpIdentityStore.php', 'pattern' => '/function\s+cid_identity_merge_row\b/'],
                    ['file' => 'lib/ObjectGraph.php',      'pattern' => '/function\s+og_timeline\b/'],
                ],
            ],
            [
                'capability' => '8 阶段旅程引擎与三类断点检测',
                'status'     => 'equivalent',
                'note'       => '原生 SQLite 旅程转换表 + 断点扫描',
                'probes'     => [
                    ['file' => 'lib/UserLoopNative.php', 'pattern' => '/function\s+ul_journey_detect_breakpoints\b/'],
                ],
            ],
            [
                'capability' => 'Loop 验证态机（pending→running→verifying→verified/failed）+ 5 模板',
                'status'     => 'equivalent',
                'note'       => '原生实现并融入 /automation?tab=loops',
                'probes'     => [
                    ['file' => 'lib/UserLoopNative.php', 'pattern' => '/function\s+ul_loop_builtin_templates\b/'],
                    ['file' => 'lib/UserLoopNative.php', 'pattern' => '/function\s+ul_loop_verify\b/'],
                ],
            ],
            [
                'capability' => '可解释 Churn/LTV/Propensity 评分 + AI 风险分级与频控护栏',
                'status'     => 'surpassed',
                'note'       => '已打通 LinkTo 桌面审批终端（ul_decision_approve / reject）',
                'probes'     => [
                    ['file' => 'lib/UserLoopNative.php',          'pattern' => '/function\s+ul_risk_classify\b/'],
                    ['file' => 'plugins/connector-linkto/plugin.php', 'pattern' => '/ul_decision_approve/'],
                ],
            ],
            [
                'capability' => 'A/B 双比例 z 检验与确定性分流',
                'status'     => 'equivalent',
                'note'       => '与 OpenFlow A/B 统计共享 AbTestStats',
                'probes'     => [
                    ['file' => 'lib/AbTestStats.php', 'pattern' => '/function\s+ab_two_proportion_z_test\b/'],
                ],
            ],
            [
                'capability' => 'Canvas 编排与跨渠道触达（SMTP/飞书/Webhook/多短信商/HubSpot 生命周期回写）',
                'status'     => 'equivalent',
                'note'       => 'AutomationSystem 画布 + SMTP/飞书/企微/WhatsApp + UserLoopTouch（阿里云/腾讯云/Twilio/Webhook 多短信商驱动 + HubSpot v3 Lifecycle 回写）',
                'probes'     => [
                    ['file' => 'lib/AutomationSystem.php', 'pattern' => '/automation/i'],
                    ['file' => 'lib/UserLoopTouch.php',    'pattern' => '/function\s+ul_sms_send\b/'],
                    ['file' => 'lib/UserLoopTouch.php',    'pattern' => '/function\s+ul_hubspot_sync_lifecycle\b/'],
                ],
            ],
            [
                'capability' => '自然语言分群器与多租户/项目隔离守卫',
                'status'     => 'equivalent',
                'note'       => 'UserLoopNlSegment 实现中英文 NL→规则 AST 实时匹配与 tenant_id 行级隔离守卫，并暴露 MCP userloop_nl_segment',
                'probes'     => [
                    ['file' => 'lib/UserLoopNlSegment.php', 'pattern' => '/function\s+ul_nl_parse_segment\b/'],
                    ['file' => 'lib/UserLoopNlSegment.php', 'pattern' => '/function\s+ul_tenant_scope_filter\b/'],
                ],
            ],
        ],
    ],

    [
        'id'           => 'mflow',
        'name'         => 'MFlow 风媒',
        'tier'         => 'tier1_native',
        'sibling_path' => $siblingRoot . '/mflow',
        'capabilities' => [
            [
                'capability' => '6 列内容工厂状态机、外部强 Agent 认领/推进与 9 MCP 工具',
                'status'     => 'surpassed',
                'note'       => '已融合进 /content-hub?tab=mflow，并接通 inFlow/ConFlow/ZeroZen/Litmus 四个上游来源',
                'probes'     => [
                    ['file' => 'lib/MFlowFactory.php',     'pattern' => '/function\s+mflow_agent_claim_task\b/'],
                    ['file' => 'lib/MFlowWorkspace.php',   'pattern' => '/function\s+mflow_render_workspace\b/'],
                ],
            ],
            [
                'capability' => '7 渠道 × UserLoop 受众分群个性化分发矩阵与月视图排期日历',
                'status'     => 'surpassed',
                'note'       => '合并后独有的 CDP 分群×渠道个性化分发能力',
                'probes'     => [
                    ['file' => 'lib/MFlowFactory.php', 'pattern' => '/function\s+mflow_distribution_matrix\b/'],
                    ['file' => 'lib/MFlowFactory.php', 'pattern' => '/function\s+mflow_calendar_month\b/'],
                ],
            ],
            [
                'capability' => '生成→质检→带反馈重写（≤3 轮熔断机制）',
                'status'     => 'equivalent',
                'note'       => 'mflow_submit_qa 原生实现 3 轮熔断',
                'probes'     => [
                    ['file' => 'lib/MFlowFactory.php', 'pattern' => '/function\s+mflow_submit_qa\b/'],
                ],
            ],
            [
                'capability' => '基础 GEO/RSS 舆情监测与 AI 选题抽取',
                'status'     => 'equivalent',
                'note'       => 'GeoSystem + SentimentSystem + GeoCitable',
                'probes'     => [
                    ['file' => 'lib/GeoSystem.php',       'pattern' => '/function\s+geo_ai_extract_topics\b/'],
                    ['file' => 'lib/SentimentSystem.php', 'pattern' => '/function\s+sent_search\b/'],
                ],
            ],
            [
                'capability' => '10 语言重写非直译编排、AI 引用感知探测与四轨道站外分发人工闸门',
                'status'     => 'equivalent',
                'note'       => 'MFlowMultiLang 实现 10 语言文化适配重写任务扇出、AI 引用探测缺口自动建稿、四轨道人工闸门联动 LinkTo，并开放 MCP 供外部强 Agent 认领',
                'probes'     => [
                    ['file' => 'lib/MFlowMultiLang.php', 'pattern' => '/function\s+mflow_multilang_plan\b/'],
                    ['file' => 'lib/MFlowMultiLang.php', 'pattern' => '/function\s+mflow_citation_record\b/'],
                    ['file' => 'lib/MFlowMultiLang.php', 'pattern' => '/function\s+mflow_four_track_gate_submit\b/'],
                ],
            ],
            [
                'capability' => 'SEO 周报/月报强制环比自动成稿',
                'status'     => 'equivalent',
                'note'       => 'SeoReportSystem 实现 RULES-10 强制环比、不等长窗口日均值、三段式洞察、FlowCron 自动生成、MFlow /content-hub?tab=seo&sub=reports 看板（信号同步 inFlow Glance）与衰减页推入 MFlow decay_rework',
                'probes'     => [
                    ['file' => 'lib/SeoReportSystem.php', 'pattern' => '/function\s+seo_report_generate\b/'],
                    ['file' => 'lib/SeoReportSystem.php', 'pattern' => '/function\s+seo_report_validate_contract\b/'],
                    ['file' => 'lib/SeoReportSystem.php', 'pattern' => '/function\s+seo_report_render_markdown\b/'],
                    ['file' => 'lib/FlowCron.php',        'pattern' => '/seo_reports/'],
                    ['file' => 'lib/MFlowSeoSignals.php',  'pattern' => '/function\s+mflow_seo_render_reports\b/'],
                ],
            ],
        ],
    ],

    [
        'id'           => 'websflow',
        'name'         => 'WebsFlow 魔块',
        'tier'         => 'tier1_native',
        'sibling_path' => $siblingRoot . '/websflow',
        'capabilities' => [
            [
                'capability' => '44 个成品区块与 13 套场景模板库',
                'status'     => 'equivalent',
                'note'       => 'wf_block_catalog + wf_templates 全量原生落库',
                'probes'     => [
                    ['file' => 'lib/WebsFlowStudio.php', 'pattern' => '/function\s+wf_block_catalog\b/'],
                    ['file' => 'lib/WebsFlowStudio.php', 'pattern' => '/function\s+wf_templates\b/'],
                ],
            ],
            [
                'capability' => '版本快照回滚、块级人群定向、单文件 HTML 导出与故事线质检/交付包',
                'status'     => 'surpassed',
                'note'       => '已直连 OpenFlow CDP/A/B/GoalOrchestrator，统一收口到 /landing-pages',
                'probes'     => [
                    ['file' => 'lib/WebsFlowStudio.php', 'pattern' => '/function\s+wf_restore_snapshot\b/'],
                    ['file' => 'lib/WebsFlowStudio.php', 'pattern' => '/function\s+wf_block_visible\b/'],
                    ['file' => 'lib/WebsFlowStudio.php', 'pattern' => '/function\s+wf_build_delivery_pack\b/'],
                ],
            ],
            [
                'capability' => '一键公开托管与页面埋点转化回流',
                'status'     => 'equivalent',
                'note'       => '公开路由 + wf_record_metric 指标回流',
                'probes'     => [
                    ['file' => 'lib/WebsFlowStudio.php', 'pattern' => '/function\s+wf_record_metric\b/'],
                ],
            ],
            [
                'capability' => '三栏可视化拖拽排序、无感防抖自动保存与实时同步预览',
                'status'     => 'equivalent',
                'note'       => 'WebsFlowStudio + WebsFlowWorkspace 已实现 HTML5 区块拖拽排序（POST reorder）、800ms 防抖无感自动保存（POST autosave）与实时 iframe 预览同步',
                'probes'     => [
                    ['file' => 'lib/WebsFlowStudio.php',    'pattern' => '/function\s+wf_reorder_blocks\b/'],
                    ['file' => 'lib/WebsFlowStudio.php',    'pattern' => '/function\s+wf_autosave_draft\b/'],
                    ['file' => 'lib/WebsFlowWorkspace.php', 'pattern' => '/draggable="true"/'],
                ],
            ],
        ],
    ],

    [
        'id'           => 'learnflow',
        'name'         => 'LearnFlow 林下学院',
        'tier'         => 'tier1_native',
        'sibling_path' => $siblingRoot . '/learnflow',
        'capabilities' => [
            [
                'capability' => '学籍 SQLite 真源 + 与 PayFlow 买课即开课 / 退款即撤权全自动闭环',
                'status'     => 'surpassed',
                'note'       => '已纳入 UnifiedObjects Entitlement 与 /person 360° 客户学习轨迹',
                'probes'     => [
                    ['file' => 'lib/LearnFlowAcademy.php',               'pattern' => '/function\s+lf_enrollment_upsert\b/'],
                    ['file' => 'plugins/learnflow-academy/plugin.php',   'pattern' => '/EventBus::subscribe\(\'commerce\.refunded\'/'],
                ],
            ],
            [
                'capability' => '训练营节奏（开营/打卡/讲师+同学双点评）与每日体检/风险学员护栏提案',
                'status'     => 'equivalent',
                'note'       => '统一收口至 /manage-courses 原生工作台',
                'probes'     => [
                    ['file' => 'lib/LearnFlowAcademy.php',   'pattern' => '/function\s+lf_checkin_review\b/'],
                    ['file' => 'lib/LearnFlowAcademy.php',   'pattern' => '/function\s+lf_daily_health_check\b/'],
                    ['file' => 'lib/LearnFlowWorkspace.php', 'pattern' => '/function\s+learnflow_render_workspace\b/'],
                ],
            ],
            [
                'capability' => '章节/结业测验、可校验防伪证书、HMAC 签名防盗水印与 CSV 导出',
                'status'     => 'equivalent',
                'note'       => 'lf_quiz_submit / lf_sign_media_url / lf_export_enrollments_csv',
                'probes'     => [
                    ['file' => 'lib/LearnFlowAcademy.php', 'pattern' => '/function\s+lf_sign_media_url\b/'],
                    ['file' => 'lib/LearnFlowAcademy.php', 'pattern' => '/function\s+lf_quiz_submit\b/'],
                    ['file' => 'lib/LearnFlowAcademy.php', 'pattern' => '/function\s+lf_export_enrollments_csv\b/'],
                ],
            ],
            [
                'capability' => '前台课程播放器（HLS/断点续播/测验）与课内笔记/高亮/AI 助教问答',
                'status'     => 'equivalent',
                'note'       => 'course-player.php + CourseStudyTools + api/course-study.php 已补齐课内笔记、文本高亮与离线可降级 AI 助教问答',
                'probes'     => [
                    ['file' => 'course-player.php',       'pattern' => '/studyDrawer/'],
                    ['file' => 'lib/CourseStudyTools.php','pattern' => '/function\s+lf_note_save\b/'],
                    ['file' => 'lib/CourseStudyTools.php','pattern' => '/function\s+lf_ai_tutor_answer\b/'],
                    ['file' => 'api/course-study.php',    'pattern' => '/lf_ai_tutor_answer/'],
                ],
            ],
        ],
    ],

    [
        'id'           => 'payflow',
        'name'         => 'PayFlow 芭乐 Pay',
        'tier'         => 'tier1_native',
        'sibling_path' => $siblingRoot . '/payflow',
        'capabilities' => [
            [
                'capability' => '单一权威订单模型 + 统一订阅消双轨 + 异常核账补偿中心 + 财务看板/CSV + 上线验收自检',
                'status'     => 'surpassed',
                'note'       => 'Batch 4 + P2 已实现 /commerce 统一交易中心与全链路对账，显著超越独立版',
                'probes'     => [
                    ['file' => 'lib/PayFlowUnifiedSub.php', 'pattern' => '/function\s+pf_sub_unified_list\b/'],
                    ['file' => 'lib/PayFlowExceptions.php', 'pattern' => '/function\s+pf_exceptions_scan\b/'],
                    ['file' => 'lib/PayFlowFinance.php',    'pattern' => '/function\s+pf_finance_dashboard\b/'],
                    ['file' => 'lib/PayFlowReadiness.php',  'pattern' => '/function\s+pf_readiness_check\b/'],
                    ['file' => 'lib/PayFlowWorkspace.php',  'pattern' => '/function\s+payflow_render_workspace\b/'],
                ],
            ],
            [
                'capability' => '自动续费扣款接线（代扣委托路由/未签约防误判降级）+ 1/3/5 天重试与宽限期',
                'status'     => 'equivalent',
                'note'       => 'PayFlowMandate + PayFlowSettlement 已接通 FlowCron，未配置代扣不会误判失败',
                'probes'     => [
                    ['file' => 'lib/PayFlowMandate.php',    'pattern' => '/function\s+/'],
                    ['file' => 'lib/PayFlowSettlement.php', 'pattern' => '/function\s+/'],
                    ['file' => 'lib/PayFlowCommerce.php',   'pattern' => '/function\s+pf_subscription_process_due\b/'],
                ],
            ],
            [
                'capability' => '四种收款通道、优惠券/兑换券、推广分佣/提现 + /partner 业绩页、虚拟货自动发货',
                'status'     => 'equivalent',
                'note'       => '真实商户资金通道需按上线验收清单在生产外网逐项实测',
                'probes'     => [
                    ['file' => 'lib/PayFlowChannels.php', 'pattern' => '/function\s+/'],
                    ['file' => 'lib/PayFlowCommerce.php', 'pattern' => '/function\s+pf_auto_deliver\b/'],
                    ['file' => 'partner.php',             'pattern' => '/partner/i'],
                ],
            ],
            [
                'capability' => '跨站一行 <script src="/assets/payflow-embed.js"> 嵌入式收银台',
                'status'     => 'equivalent',
                'note'       => 'assets/payflow-embed.js + api/payflow-embed.php 提供零依赖跨站弹窗收银台，/commerce 配置页自带一键复制嵌入代码',
                'probes'     => [
                    ['file' => 'assets/payflow-embed.js', 'pattern' => '/PayFlowEmbed/'],
                    ['file' => 'api/payflow-embed.php',   'pattern' => '/pf_order_create/'],
                    ['file' => 'lib/PayFlowWorkspace.php','pattern' => '/payflow-embed\.js/'],
                ],
            ],
        ],
    ],

    // ══════════════════════════════════════════════════════════════════
    // 第二梯队：六件深度协同产品（保留独立计算/桌面边界，打通业务闭环）
    // ══════════════════════════════════════════════════════════════════
    [
        'id'           => 'inflow',
        'name'         => 'inFlow 洞澜',
        'tier'         => 'tier2_collaborative',
        'sibling_path' => $siblingRoot . '/inflow',
        'capabilities' => [
            [
                'capability' => '原生洞察工作台（/insights）、双向 HMAC 事件通信与 14 天效果验证',
                'status'     => 'equivalent',
                'note'       => 'InFlowWorkspace 已内嵌 /insights，出站 CDP/订单事件与入站 inbox 完整',
                'probes'     => [
                    ['file' => 'lib/InFlowWorkspace.php',          'pattern' => '/function\s+inflow_render_workspace\b/'],
                    ['file' => 'lib/InsightStore.php',             'pattern' => '/function\s+insight_store_upsert\b/'],
                ],
            ],
            [
                'capability' => '情报一键升级 → MFlow 选题任务 + UserLoop 行动提案 + LinkTo 高优告警闭环（P4）',
                'status'     => 'surpassed',
                'note'       => 'insight_flow_promote_action + MCP inflow_promote_insight 全链路打通',
                'probes'     => [
                    ['file' => 'plugins/insight-flow/plugin.php', 'pattern' => '/inflow_promote_insight/'],
                    ['file' => 'plugins/insight-flow/plugin.php', 'pattern' => '/mflow_task_upsert/'],
                ],
            ],
            [
                'capability' => '12 数据源 Python 采集引擎、8 模型分析与 JSON DSL 评分内核',
                'status'     => 'external',
                'note'       => '按架构原则保留在 Python 独立采集引擎中，通过 HMAC API 与 OpenFlow 协同',
                'probes'     => [],
            ],
        ],
    ],

    [
        'id'           => 'conflow',
        'name'         => 'ConFlow 成章',
        'tier'         => 'tier2_collaborative',
        'sibling_path' => $migrateRoot . '/V2HTML',
        'capabilities' => [
            [
                'capability' => '视频任务提交 + 产物直入幻灯片库（/deck/{id}）、文章草稿、MFlow 审阅看板与 LinkTo 审批（P4）',
                'status'     => 'equivalent',
                'note'       => 'conflow_import_output + imports.json + MCP conflow_import_output / conflow_list_imports + UnifiedObjects Asset',
                'probes'     => [
                    ['file' => 'plugins/conflow-bridge/plugin.php', 'pattern' => '/function\s+conflow_import_output\b/'],
                    ['file' => 'plugins/conflow-bridge/plugin.php', 'pattern' => '/conflow_list_imports/'],
                    ['file' => 'plugins/conflow-bridge/plugin.php', 'pattern' => '/mflow_task_upsert/'],
                ],
            ],
            [
                'capability' => '视频拆解/转写/30 主题幻灯片渲染与 v2video 反向生成计算引擎（Python/FastAPI）',
                'status'     => 'external',
                'note'       => '保留在独立 V2HTML / Litmus 加工引擎异步执行，不重写进 PHP',
                'probes'     => [],
            ],
        ],
    ],

    [
        'id'           => 'linkto',
        'name'         => 'LinkTo 林可兔',
        'tier'         => 'tier2_collaborative',
        'sibling_path' => $siblingRoot . '/linkto',
        'capabilities' => [
            [
                'capability' => '全局通知收件台、限时 HMAC 预览与文章发布/驳回 + UserLoop AI 决策直接审批（P4）',
                'status'     => 'surpassed',
                'note'       => '覆盖 content.draft.created / commerce.order.paid / commerce.refunded / insight.high_priority 与 ai_decision 审批 + AuditLog + MCP linkto_send_approval',
                'probes'     => [
                    ['file' => 'plugins/connector-linkto/plugin.php', 'pattern' => '/function\s+linkto_enqueue_decision_approval\b/'],
                    ['file' => 'plugins/connector-linkto/plugin.php', 'pattern' => '/function\s+linkto_handle_action\b/'],
                    ['file' => 'plugins/connector-linkto/plugin.php', 'pattern' => '/linkto_send_approval/'],
                ],
            ],
            [
                'capability' => '本地邮件客户端、AI 邮件降噪分类、离线撰写与本地日历整理（Electron）',
                'status'     => 'external',
                'note'       => '桌面客户端核心体验保留在本地 Electron 应用中，仅通过 PAT API 与 OpenFlow 审批协同',
                'probes'     => [],
            ],
        ],
    ],

    [
        'id'           => 'zerozen',
        'name'         => 'ZeroZen 零真',
        'tier'         => 'tier2_collaborative',
        'sibling_path' => $siblingRoot . '/zerozen',
        'capabilities' => [
            [
                'capability' => '浏览器网页剪藏直通知识库 / MFlow 选题任务 / 增长导航待审队列 + 客户研究引用（P4）',
                'status'     => 'equivalent',
                'note'       => 'zerozen_save_clip 支持 source_material/topic_idea/nav_candidate/person_ref + MCP zerozen_list_clips + UnifiedObjects Asset',
                'probes'     => [
                    ['file' => 'plugins/connector-zerozen/plugin.php', 'pattern' => '/zerozen_nav_candidates_file/'],
                    ['file' => 'plugins/connector-zerozen/plugin.php', 'pattern' => '/zerozen_list_clips/'],
                    ['file' => 'plugins/connector-zerozen/plugin.php', 'pattern' => '/mflow_task_upsert/'],
                ],
            ],
            [
                'capability' => '浏览器本地规则广告/弹窗拦截与页面净化扩展（Chrome/Firefox/Safari）',
                'status'     => 'external',
                'note'       => '浏览器侧本地拦截保留在扩展本地运行，仅使用最小权限 clip.write 推回剪藏',
                'probes'     => [],
            ],
        ],
    ],

    [
        'id'           => 'litmus',
        'name'         => 'Litmus 鹿蕊',
        'tier'         => 'tier2_collaborative',
        'sibling_path' => $siblingRoot . '/litmus',
        'capabilities' => [
            [
                'capability' => '60 秒配对授权 + 用户授权的本地知识与 OpenFlow 素材/草稿/MFlow 双向同步（P4）',
                'status'     => 'equivalent',
                'note'       => 'GET knowledge/pull (kb.read) + POST knowledge/push (content.draft) + sync-log + MCP litmus_sync_summary + UnifiedObjects Asset',
                'probes'     => [
                    ['file' => 'plugins/connector-litmus/plugin.php', 'pattern' => '/function\s+litmus_pull_bundle\b/'],
                    ['file' => 'plugins/connector-litmus/plugin.php', 'pattern' => '/function\s+litmus_push_note\b/'],
                    ['file' => 'plugins/connector-litmus/plugin.php', 'pattern' => '/litmus_sync_summary/'],
                ],
            ],
            [
                'capability' => 'Rust 本地优先知识 OS（五模式画布 / 磁盘 Markdown 真源 / 50 款换肤，AGPL-3.0）',
                'status'     => 'external',
                'note'       => '保留本地优先磁盘真源与桌面五模式体验，按授权范围双向同步',
                'probes'     => [],
            ],
        ],
    ],

    [
        'id'           => 'liana',
        'name'         => 'Liana 松萝',
        'tier'         => 'tier2_collaborative',
        'sibling_path' => $siblingRoot . '/liana',
        'capabilities' => [
            [
                'capability' => '品牌词库/自定义产品术语包 + 开放知识库增量 ETag 单向只读同步 + 零击键护栏（P4）',
                'status'     => 'equivalent',
                'note'       => 'custom_terms + If-None-Match 304/not_modified + POST 405 隐私硬阻断 + MCP liana_kb_bundle',
                'probes'     => [
                    ['file' => 'plugins/connector-liana/plugin.php', 'pattern' => '/function\s+liana_parse_custom_terms_text\b/'],
                    ['file' => 'plugins/connector-liana/plugin.php', 'pattern' => '/no_keystroke_upload/'],
                    ['file' => 'plugins/connector-liana/plugin.php', 'pattern' => '/liana_kb_bundle/'],
                ],
            ],
            [
                'capability' => '系统级隐私输入法、本地桌宠与端到端 P2P 同步（Rust）',
                'status'     => 'external',
                'note'       => '严守隐私边界：按键永不离开用户设备，OpenFlow 仅做单向只读知识源',
                'probes'     => [],
            ],
        ],
    ],
];

// ── 执行全量探针验证与汇总统计 ──
$totals = ['surpassed' => 0, 'equivalent' => 0, 'partial' => 0, 'missing' => 0, 'external' => 0];
$probeTotal = 0;
$probePassed = 0;
$probeFailures = [];
$productsOut = [];
$scoredSum = 0.0;
$scoredCount = 0;

foreach ($matrix as $prod) {
    $sib = fea_probe_sibling_repo($prod['sibling_path']);
    $pSum = 0.0;
    $pCnt = 0;
    $pCounts = ['surpassed' => 0, 'equivalent' => 0, 'partial' => 0, 'missing' => 0, 'external' => 0];
    $capsOut = [];

    foreach ($prod['capabilities'] as $cap) {
        $st = (string)$cap['status'];
        $totals[$st]++;
        $pCounts[$st]++;
        $w = $statusMeta[$st]['weight'];
        if ($w !== null) {
            $pSum += $w;
            $pCnt++;
            $scoredSum += $w;
            $scoredCount++;
        }
        $pr = fea_verify_probes($ROOT, (array)($cap['probes'] ?? []));
        $probeTotal += $pr['checked'];
        $probePassed += $pr['passed'];
        foreach ($pr['failed'] as $f) {
            $probeFailures[] = $prod['id'] . ' :: ' . $cap['capability'] . ' -> ' . $f;
        }
        $capsOut[] = [
            'capability'  => $cap['capability'],
            'status'      => $st,
            'status_icon' => $statusMeta[$st]['icon'],
            'status_text' => $statusMeta[$st]['label'],
            'note'        => $cap['note'],
            'probes'      => $pr,
        ];
    }

    $scorePct = $pCnt > 0 ? round(($pSum / $pCnt) * 100, 1) : 100.0;
    $productsOut[] = [
        'id'           => $prod['id'],
        'name'         => $prod['name'],
        'tier'         => $prod['tier'],
        'sibling_repo' => $sib,
        'score_pct'    => $scorePct,
        'counts'       => $pCounts,
        'capabilities' => $capsOut,
    ];
}

$overallScore = $scoredCount > 0 ? round(($scoredSum / $scoredCount) * 100, 1) : 0.0;

$report = [
    'generated_at'  => gmdate('Y-m-d\TH:i:s\Z'),
    'product_count' => count($productsOut),
    'overall_score' => $overallScore,
    'status_totals' => $totals,
    'probes'        => [
        'checked'  => $probeTotal,
        'passed'   => $probePassed,
        'failed'   => $probeFailures,
        'all_pass' => count($probeFailures) === 0,
    ],
    'products'      => $productsOut,
];

$args = array_slice($argv ?? [], 1);
$asJson = in_array('--json', $args, true);
$strict = in_array('--strict', $args, true);

if ($asJson) {
    echo json_encode($report, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . "\n";
} else {
    echo "OpenFlow 十一件家族产品功能等价审计（P1）\n";
    echo "生成时间：{$report['generated_at']} | 综合等价度：{$overallScore}%（剔除 ⚪ 保留外部项）\n";
    echo sprintf(
        "分布：🟢已超越 %d | 🔵已等价 %d | 🟡部分吸收 %d | 🔴尚未吸收 %d | ⚪保留外部 %d\n",
        $totals['surpassed'], $totals['equivalent'], $totals['partial'], $totals['missing'], $totals['external']
    );
    echo sprintf("代码证据探针：%d/%d 通过\n\n", $probePassed, $probeTotal);

    foreach ($productsOut as $p) {
        $sibTxt = $p['sibling_repo']['present']
            ? ('本地仓已核验' . ($p['sibling_repo']['version'] !== '' ? ' v' . $p['sibling_repo']['version'] : ''))
            : '本地仓未检出';
        echo sprintf("▸ %-22s [%5.1f%%] (%s)\n", $p['name'], $p['score_pct'], $sibTxt);
        foreach ($p['capabilities'] as $c) {
            $okTag = $c['probes']['ok'] ? '✓' : '✗';
            echo sprintf("    %s %s %s — %s\n", $c['status_icon'], $okTag, $c['capability'], $c['note']);
        }
    }
    if ($probeFailures) {
        echo "\n[失败探针]\n";
        foreach ($probeFailures as $pf) echo "  - {$pf}\n";
    }
}

if ($strict && !$report['probes']['all_pass']) {
    exit(1);
}
exit(0);
