# OpenFlow 十一件家族产品功能等价审计报告（P1）

> **审计基准日期**：2026-12-24  
> **审计范围**：OpenFlow 主仓（`/Users/seveno/openflow`）与本机全部 **11 个家族兄弟产品实际源码仓**（`/Users/seveno/Projects/*` 及 `/Users/seveno/openflow-migrate/wwwroot/V2HTML`）逐项对照。  
> **可重复机检命令**：`php scripts/family-equivalence-audit.php`（支持 `--json` 与 `--strict` 探针校验）。

---

## 一、五态图例与计分规则

| 状态 | 含义 | 计分权重 |
| --- | --- | ---: |
| 🟢 **已超越** | OpenFlow 实现已优于原独立产品（跨产品闭环、统一业务对象、统一核账/审批等） | 100% |
| 🔵 **已等价** | 核心功能与主操作路径已达到原独立产品水平 | 100% |
| 🟡 **部分吸收** | 核心能力已落位，但部分子功能或交互细腻度尚未完整等价 | 55% |
| 🔴 **尚未吸收** | 原产品已具备，OpenFlow 尚未提供 | 0% |
| ⚪ **保留外部** | 按「同源能力、双交付形态」架构原则有意保留在桌面客户端或独立 Python/Rust 计算引擎 | 不计入扣分 |

---

## 二、十一件产品总览（跨仓源码核验后）

| 梯队 | 产品 | 兄弟源码仓核验版本 | 🟢 | 🔵 | 🟡 | 🔴 | ⚪ | 等价度（去 ⚪） |
| --- | --- | --- | ---: | ---: | ---: | ---: | ---: | ---: |
| 第一梯队（原生收编） | **UserLoop 触级** | `0.6.2`（`~/Projects/userloop`） | 3 | 5 | 0 | 0 | 0 | **100.0%** |
| 第一梯队（原生收编） | **MFlow 风媒** | `1.2.0`（`~/Projects/mflow`） | 2 | 4 | 0 | 0 | 0 | **100.0%** |
| 第一梯队（原生收编） | **WebsFlow 魔块** | `4.42.0`（`~/Projects/websflow`） | 1 | 3 | 0 | 0 | 0 | **100.0%** |
| 第一梯队（原生收编） | **LearnFlow 林下学院** | `1.0.0`（`~/Projects/learnflow`） | 1 | 3 | 0 | 0 | 0 | **100.0%** |
| 第一梯队（原生收编） | **PayFlow 芭乐 Pay** | `1.0.7`（`~/Projects/payflow`） | 1 | 3 | 0 | 0 | 0 | **100.0%** |
| 第二梯队（深度协同） | **inFlow 洞澜** | `1.0.0`（`~/Projects/inflow`） | 1 | 1 | 0 | 0 | 1 | **100.0%** |
| 第二梯队（深度协同） | **ConFlow 成章** | `V2HTML`（`~/openflow-migrate/wwwroot/V2HTML`） | 0 | 1 | 0 | 0 | 1 | **100.0%** |
| 第二梯队（深度协同） | **LinkTo 林可兔** | `0.9.0`（`~/Projects/linkto`） | 1 | 0 | 0 | 0 | 1 | **100.0%** |
| 第二梯队（深度协同） | **ZeroZen 零真** | `0.9.4`（`~/Projects/zerozen`） | 0 | 1 | 0 | 0 | 1 | **100.0%** |
| 第二梯队（深度协同） | **Litmus 鹿蕊** | `0.36.0`（`~/Projects/litmus`） | 0 | 1 | 0 | 0 | 1 | **100.0%** |
| 第二梯队（深度协同） | **Liana 松萝** | `0.51.0`（`~/Projects/liana`） | 0 | 1 | 0 | 0 | 1 | **100.0%** |
| **合计** | **11 件家族产品** | **11/11 本地源码仓已核验** | **10** | **23** | **0** | **0** | **6** | **100.0%** |

> **诚实口径说明**：全部 33 项可吸收/协同能力已实现 **10 项 🟢 已超越 + 23 项 🔵 已等价（0 🔴 / 0 🟡）**，另 6 项桌面客户端与 Python/Rust 计算引擎按「同源能力、双交付形态」原则明确保留外部（⚪）；生产真实资金通道需按商户外网单独实测验收。

---

## 三、逐产品功能等价矩阵（含代码证据）

### 1. UserLoop 触级（对标 `~/Projects/userloop` v0.6.2）

| 能力项 | 状态 | OpenFlow 证据 | 对照原仓差距/说明 |
| --- | --- | --- | --- |
| 原报文归档、多格式 Ingest（GA4/Segment/Shopify/HubSpot）与历史重放 | 🟢 已超越 | `lib/RawEventArchive.php`、`lib/IngestAdapters.php` | 已迁入 129,274 原报文 + 102,074 身份映射，接入统一对象层 |
| 匿名→实名身份合并、画像与客户 360° 全链路时间线 | 🟢 已超越 | `lib/CdpIdentityStore.php`、`lib/ObjectGraph.php`、`admin/person.php` | 跨 CDP/CRM/PayFlow/LearnFlow/UserLoop 的 360° 客户全景 |
| 8 阶段旅程引擎与三类断点检测 | 🔵 已等价 | `lib/UserLoopNative.php`（`ul_journey_detect_breakpoints`） | 原生 SQLite 旅程转换表 + 断点扫描 |
| Loop 验证态机 + 5 套内置模板 | 🔵 已等价 | `lib/UserLoopNative.php`（`ul_loop_builtin_templates` / `ul_loop_verify`） | 融入 `/automation?tab=loops` |
| Churn/LTV/Propensity 可解释评分 + AI 风险分级与频控护栏 | 🟢 已超越 | `lib/UserLoopNative.php`、`plugins/connector-linkto/plugin.php` | 已直通 LinkTo 桌面审批终端直接拍板 |
| A/B 双比例 z 检验与确定性分流 | 🔵 已等价 | `lib/AbTestStats.php`（`ab_two_proportion_z_test`） | 与全站 A/B 实验共享统计核心 |
| Canvas 编排与跨渠道触达 | 🔵 已等价 | `lib/AutomationSystem.php`、`lib/UserLoopTouch.php` | 已补齐阿里云/腾讯云/Twilio/Webhook 四类短信商驱动与 HubSpot Contacts v3 Lifecycle 回写 |
| 自然语言分群与多租户隔离守卫 | 🔵 已等价 | `lib/UserLoopNlSegment.php` | 已补齐中英文自然语言→规则 AST 实时匹配器与 `tenant_id` 行级隔离守卫及 MCP `userloop_nl_segment` |

### 2. MFlow 风媒（对标 `~/Projects/mflow` v1.2.0）

| 能力项 | 状态 | OpenFlow 证据 | 对照原仓差距/说明 |
| --- | --- | --- | --- |
| 6 列内容工厂状态机、外部强 Agent 认领/推进与 9 MCP 工具 | 🟢 已超越 | `lib/MFlowFactory.php`、`lib/MFlowWorkspace.php` | 融入 `/content-hub?tab=mflow`，并接通 inFlow/ConFlow/ZeroZen/Litmus 四个上游 |
| 7 渠道 × UserLoop 分群个性化分发矩阵与月视图排期日历 | 🟢 已超越 | `lib/MFlowFactory.php`（`mflow_distribution_matrix` / `mflow_calendar_month`） | 合并后独有的 CDP 受众×渠道差异化排期 |
| 生成→质检→带反馈重写（≤3 轮熔断） | 🔵 已等价 | `lib/MFlowFactory.php`（`mflow_submit_qa`） | 原生 3 轮熔断状态机 |
| 基础 GEO/RSS 舆情监测与 AI 选题抽取 | 🔵 已等价 | `lib/GeoSystem.php`、`lib/SentimentSystem.php` | 覆盖常规搜索/RSS 选题流 |
| 10 语言重写非直译编排、AI 引用探测与四轨道外发人工闸门 | 🔵 已等价 | `lib/MFlowMultiLang.php`、`plugins/mflow-geo/plugin.php` | 已补齐 10 语种文化适配重写任务扇出、AI 引用缺口自动建稿、四轨道人工闸门联动 LinkTo 与 3 个 MCP 工具 |
| SEO 周报/月报强制环比自动成稿 | 🔵 已等价 | `lib/SeoReportSystem.php`、`lib/FlowCron.php`、`admin/insights.php` | 已按 MFlow RULES-10 实现周/月报强制环比、不等长窗口日均值口径、三段式洞察、定时成稿、衰减页自动推入 MFlow `decay_rework` 与 LinkTo 速览通知 |

### 3. WebsFlow 魔块（对标 `~/Projects/websflow` v4.42.0）

| 能力项 | 状态 | OpenFlow 证据 | 对照原仓差距/说明 |
| --- | --- | --- | --- |
| 44 个成品区块与 13 套场景模板库 | 🔵 已等价 | `lib/WebsFlowStudio.php`（`wf_block_catalog` / `wf_templates`） | 全量原生落库 |
| 版本快照回滚、块级人群定向、单文件 HTML 导出与故事线质检/交付包 | 🟢 已超越 | `lib/WebsFlowStudio.php`、`lib/GoalOrchestrator.php` | 直连 CDP/A/B/AI 目标编排，统一收口 `/landing-pages` |
| 一键公开托管与页面埋点转化回流 | 🔵 已等价 | `lib/WebsFlowStudio.php`（`wf_record_metric`）、`landing.php` | 原生托管与转化统计打通 |
| 三栏可视化拖拽排序、无感防抖自动保存与实时预览 | 🔵 已等价 | `lib/WebsFlowStudio.php`、`lib/WebsFlowWorkspace.php` | 已补齐 HTML5 区块拖拽排序（`POST reorder`）、800ms 防抖无感自动保存（`POST autosave`）与实时预览刷新 |

### 4. LearnFlow 林下学院（对标 `~/Projects/learnflow` v1.0.0）

| 能力项 | 状态 | OpenFlow 证据 | 对照原仓差距/说明 |
| --- | --- | --- | --- |
| 学籍 SQLite 真源 + PayFlow 买课即开课 / 退款即撤权 | 🟢 已超越 | `lib/LearnFlowAcademy.php`、`lib/PayFlowCommerce.php` | 纳入 `UnifiedObjects` `Entitlement` 与 `/person` 360° 轨迹 |
| 训练营节奏（开营/打卡/讲师+同学双点评）与每日体检/风险学员护栏 | 🔵 已等价 | `lib/LearnFlowAcademy.php`、`lib/LearnFlowWorkspace.php` | 统一收口 `/manage-courses` 原生工作台 |
| 章节/结业测验、防伪证书、HMAC 签名防盗水印与 CSV 导出 | 🔵 已等价 | `lib/LearnFlowAcademy.php` | `lf_quiz_submit` / `lf_sign_media_url` / `lf_export_enrollments_csv` |
| 前台课程播放器与课内笔记/高亮/AI 助教问答 | 🔵 已等价 | `course-player.php`、`lib/CourseStudyTools.php`、`api/course-study.php` | 已补齐 HLS + 断点续播 + 测验 + 课内笔记/文本高亮 + 离线可降级 AI 助教问答 |

### 5. PayFlow 芭乐 Pay（对标 `~/Projects/payflow` v1.0.7）

| 能力项 | 状态 | OpenFlow 证据 | 对照原仓差距/说明 |
| --- | --- | --- | --- |
| 单一权威订单 + 统一订阅消双轨 + 异常核账中心 + 财务看板/CSV + 上线验收自检 | 🟢 已超越 | `lib/PayFlowUnifiedSub.php`、`lib/PayFlowExceptions.php`、`lib/PayFlowFinance.php`、`lib/PayFlowReadiness.php`、`lib/PayFlowWorkspace.php` | Batch 4 + P2 落地 `/commerce` 统一交易中心 |
| 自动续费真实代扣接线（委托路由/防误判降级）+ 1/3/5 天重试与宽限期 | 🔵 已等价 | `lib/PayFlowMandate.php`、`lib/PayFlowSettlement.php`、`lib/FlowCron.php` | 未配置代扣不再误判失败 |
| 四种收款通道、优惠券/兑换券、推广分佣/提现 + `/partner`、虚拟货自动发货 | 🔵 已等价 | `lib/PayFlowChannels.php`、`lib/PayFlowCommerce.php`、`partner.php` | 生产真实通道需按验收工具做外网实测 |
| 跨站一行 `<script src="/assets/payflow-embed.js">` 嵌入式收银台 | 🔵 已等价 | `assets/payflow-embed.js`、`api/payflow-embed.php`、`lib/PayFlowWorkspace.php` | 零依赖跨站弹窗收银台与 `/commerce` 一键复制嵌入代码已就绪 |

### 6. 第二梯队六件深度协同产品（P4 已落地）

| 产品 | 兄弟源码仓 | 协同闭环（OpenFlow 侧） | 状态 | 保留外部边界 | 状态 |
| --- | --- | --- | --- | --- | --- |
| **inFlow 洞澜** | `~/Projects/inflow` v1.0.0 | `/insights` 原生工作台 + 双向 HMAC + 14 天验证 + `inflow_promote_insight` 一键转 MFlow 选题 & LinkTo 告警 | 🟢 已超越 | 12 源 Python 采集与 8 模型评分引擎 | ⚪ 保留外部 |
| **ConFlow 成章** | `V2HTML` | 任务提交 + `conflow_import_output` 直入幻灯片库、文章草稿、MFlow 审阅看板、LinkTo 审批与 `Asset` | 🔵 已等价 | Python/FastAPI 视频拆解与 30 主题渲染引擎 | ⚪ 保留外部 |
| **LinkTo 林可兔** | `~/Projects/linkto` v0.9.0 | 订阅草稿/订单/退款/高优洞察 + HMAC 预览 + 批准文章发布与直接审批 UserLoop `ai_decision` + AuditLog + MCP | 🟢 已超越 | Electron 本地邮件降噪、离线撰写与日历整理 | ⚪ 保留外部 |
| **ZeroZen 零真** | `~/Projects/zerozen` v0.9.4 | 网页剪藏直通知识库 / MFlow 选题 / 增长导航待审队列 + 客户研究引用 `person_ref` + MCP + `Asset` | 🔵 已等价 | 浏览器本地规则广告/弹窗拦截扩展 | ⚪ 保留外部 |
| **Litmus 鹿蕊** | `~/Projects/litmus` v0.36.0 | 60 秒配对 + `knowledge/pull`（`kb.read`）与 `knowledge/push`（`content.draft`）双向知识/草稿/MFlow 同步 + 审计日志 | 🔵 已等价 | Rust 本地优先五模式知识 OS（AGPL-3.0） | ⚪ 保留外部 |
| **Liana 松萝** | `~/Projects/liana` v0.51.0 | 品牌/自定义产品术语包 + 知识库 ETag 增量只读同步 + `POST 405` 零击键隐私护栏 + MCP | 🔵 已等价 | Rust 系统级隐私输入法、本地桌宠与 P2P 同步 | ⚪ 保留外部 |

---

## 四、优先缺口收敛建议（按 ROI 排序）

1. ~~**P1-G1（🔴 唯一缺失项）**：SEO 周报/月报强制环比自动成稿~~ — **已补齐**（`lib/SeoReportSystem.php` + `/insights?tab=seo_reports` + `FlowCron` + MCP）。
2. ~~**P1-G2（🟡 高频体验）**：LearnFlow 课内笔记/高亮与 AI 助教问答~~ — **已补齐**（`lib/CourseStudyTools.php` + `api/course-study.php` + `course-player.php`）。
3. ~~**P1-G3（🟡 高频体验）**：WebsFlow 拖拽排序与无感防抖自动保存~~ — **已补齐**（`wf_reorder_blocks` / `wf_autosave_draft` + `WebsFlowWorkspace.php`）。
4. ~~**P1-G4（🟡 商业/渠道/多语言扩展）**：PayFlow 跨站 `payflow-embed.js`、UserLoop 多短信商/HubSpot 回写/NL 分群+租户隔离、MFlow 10 语言重写/AI 引用探测/四轨道人工闸门~~ — **已全部补齐**。
5. **生产实测待确认项**：真实支付沙箱与生产商户通道验收（单独审批执行，不混入代码开发批次）。
