# OpenFlow 商业化演进总蓝图：从内测基座到可规模应用产品的 5 个大版本（V1 → V5）

> **核心命题**：OpenFlow 当前已拥有极厚的基础设施（199 个后台页 · 130 个 API · 293 个核心库 · 206 项全绿契约测试），但**“能力全”不等于“用得起来”**。  
> 本文档是一份面向创始人与后续工程迭代的**可执行 5 版本演进宪法**：通过 V1→V5 五次结构性大迭代，把 OpenFlow 从“只有创始人勉强能懂的融合内测后台”，演进为 **OPC（一人公司）、达人、小创业公司、出海/国内商业团队与大公司增长部门** 拿来就能跑通业务闭环的商业化增长操作系统。

---

## 全局演进总览

```mermaid
flowchart LR
    V1["V1 · 意图→能力画布→Flow/Loop\n全局与五大入口首置 Agent 需求框\nAI编排后台节点+底部备选池+画布直执+存Flow"]
    V2["V2 · 交互与 Agent 范式深化\n画布驱动替代纯文字导航\n线上轻操作 × MCP赋能本地强Agent"]
    V3["V3 · Agent 原生插件生态与前后端解耦\n本地Agent自搓/GitHub免官方适配安装\n官方评测打分建议 + Headless与前端同步"]
    V4["V4 · 家族共生与版本治理\nCore × 7大Flow × 前端 × 定制版\n契约锁 + 本地一键开发态"]
    V5["V5 · 外部邀请与5类人群商用\nOPC/达人/商业/出海/国内小微\n双合规 + 场景包 + 留存验收"]
    V1 --> V2 --> V3 --> V4 --> V5
```

| 版本 | 核心要解决的根本矛盾 | 用户体感跃迁 | 退出验收硬指标（Exit Criteria） |
|---|---|---|---|
| **V1** | 用户带着一个具体需求进来，在 199 页传统菜单里找不到傻瓜路径；Studio 与 Flow/Loop 尚未成为真正的日常起手工作台 | “不管从 Studio 还是任意大入口进来，直接说出需求 → 下方画布立刻摆出对应后台能力节点 + 底部备选功能池 → 在画布上直接做完基础动作并保存为一个 Flow/Loop；需要精调再进传统后台” | 全局 Studio 与五大 TIPS 入口均首置「Agent 需求 → 能力画布」；画布节点可直接执行真实后台动作并一键保存为 `Canvas/Flow/Loop`；传统 TIPS 入口 100% 完整保留 |
| **V2** | 纯文字导航堆叠、工作流断点多、内置聊天框式 Agent 弱鸡又鸡肋 | “后台像画布与操作台，重活交给我的 Claude/Codex/Cursor 通过 MCP 干，我在后台只看结果与点拍板” | 核心高频任务点击步数下降 ≥ 60%；本地 Agent 通过 1 条命令接入全部业务 MCP 工具与审批闸门 |
| **V3** | 生态靠官方一个个手工适配永远做不起来；连创始人自己都用不顺插件；75+ PHP 前台页与后台耦合导致前后端无法同步更新 | “我用自己的本地 Agent 调接口就能搓出插件/Skill 装进自己后台，或把 GitHub 上任意工具配官方提示词让 Agent 自己装好；官方帮我做安全测试、打分和用法建议；前后端按统一契约同步升级” | 本地 Agent 凭自省接口+提示词 ≤ 3 分钟完成自制或 GitHub Skill 安装到个人后台；官方评测打分卡自动出分；Headless API v1 + 官方前端模板跑通全站 |
| **V4** | 本地开发割裂；7 大 Flow 在 OpenFlow 内外“两份代码”极易分叉；客户定制版难维护 | “OpenFlow 内核、7 大 Flow、前端套件、商业定制版按统一契约各自独立迭代，合体与单卖零冲突” | 单命令 `bin/of dev` 启动全栈；7 大 Flow 以独立版本包接入且通过兼容性契约矩阵 |
| **V5** | 停留在内测自嗨，无法承接外部真实邀请用户的差异化业务与合规诉求 | “收到邀请码后选对自己的行业/出海或国内场景，15 分钟跑通获客→转化→收款→复购真闭环” | 5 类真实目标人群各跑通 1 条端到端商用验收剧本；外部受邀用户 D7 留存/核心动作完成率可观测 |

---

## V1：意图 → 可执行能力画布 → 保存为 Flow / Loop（Studio 模式的真正意义）

### 1. 产品哲学与核心洞察
- **为什么传统后台上手难**：用户是带着一句具体业务需求进来的（“我要做落地页收集潜客”“我要给官网接统计监测”“我要做 SEO 和多平台分发”“我要发邮件培育线索”），而不是为了研究 199 个菜单的归属。
- **Studio 的本质不是又一个仪表盘**：**Studio（画布 + Flow / Loop）才是新一代主交互，传统 TIPS 后台是高级精调与专业配置入口**（当前两者并行是过渡期，绝不删除或隐藏 TIPS，用户需要更传统/更进阶的能力时随时一键进对应入口修改）。
- **AI 不应只输出一段“建议文案”**：用户描述需求后，AI 应该直接在下方**画布**上把当前 OpenFlow 真实的后台能力编排成**可执行节点链**，并在画布下方列出**备选扩展功能池**——用户直接在画布上完成基础配置与基础动作，一键**保存为一个可复用的 Flow（或升级为持续运行的 Loop）**！

### 2. 核心交互架构：三段式「Agent 需求 → 可执行画布 → 备选能力池」

```mermaid
flowchart TB
    Input["① 顶部 Agent 需求入口（全局 Studio + 五大 TIPS 大入口均首置）\n一句话描述需求（如：做落地页收集线索并自动发欢迎邮件）"]
    Input --> Canvas

    subgraph Canvas["② 可执行能力画布（实时编排当前后台真实能力节点）"]
        N1["节点 1 · 魔块 WebsFlow\n选模板建落地页 → [画布内直接执行 ✅ 拿预览链接]"]
        N2["节点 2 · 洞澜 inFlow\n生成 1 行埋点代码 → [画布内复制 & 测心跳 ✅]"]
        N3["节点 3 · 触级 UserLoop\n配欢迎邮件/自动化 → [画布内一键启用 ✅]"]
        N1 --> N2 --> N3
    end

    Canvas --> Save["💾 保存为 Flow（写入 CanvasSystem / FlowWorkspace）\n🔁 升级为持续 Loop（写入 LoopLifecycle）"]
    Canvas -.->|"需要进阶精调"| Deep["↗ 任一节点一键直达传统 TIPS 完整工作台精调"]

    subgraph Dock["③ 画布下方 · 备选扩展能力池（按相关性排序，点 ＋ 即挂上画布）"]
        D1["＋ 风媒 MFlow：多平台分发引流"]
        D2["＋ 洞澜 inFlow：A/B 测试与归因"]
        D3["＋ 生态 EcoFlow：挂 PayFlow Offer 收银台"]
        D4["＋ 生态 EcoFlow：接入 CRM 线索公海"]
    end
    Dock -->|"一键 ＋ 加入画布"| Canvas
```

### 3. 本仓核心落地清单
- 新增 `lib/IntentCanvas.php`：全后台 14 个真实可执行能力节点注册表 + 意图画布编排器 + 画布内原地执行器 + 一键固化为 Flow/Loop（写入 `CanvasSystem` / `FlowWorkspace` / `LoopLifecycle`）。
- 新增 `api/intent-canvas.php`（登记 `ApiPolicy` 为 `admin`）：提供 `plan` / `execute` / `save_flow` / `catalog` 完整异步能力。
- 新增 `includes/intent-canvas-widget.php`：全局完整版嵌入 `admin/studio.php`，分区快捷版嵌入五大 TIPS 主入口（`content-hub`、`landing-pages`、`insights`、`automation`、`ecoflow`），并打通 `admin/onboarding.php` 直入 Studio 意图画布。

### 4. 明确不做（V1 红线）
- ❌ 绝不删除、隐藏或破坏任何现有 TIPS 传统入口（两者并行，用户进阶精调随时进传统页）；
- ❌ 绝不做只吐一段废话建议的假 AI 聊天框——必须产出可操作的真实后台节点并能直接执行、保存为 Flow。

---

## V2：交互范式革命与 AI / Agent 外化（解决“不好用 + 不重造弱 Agent”）

### 1. 现状诊断（交互卡点与 Agent 定位错位）
- **交互病根**：目前后台仍是传统 ERP 式的“左侧文字树 + 顶部文字 Tab + 表单列表 + 保存刷新”，页面之间需要人工来回复制 slug / URL / 分群名，视觉层次弱、纯文字导航密度过高。
- **Agent 误区**：在 Claude Code / Codex / Cursor / Antigravity / OpenClaw 已经具备极强本地推理、长上下文、文件系统与多步工具调用能力的今天，在 PHP Web 后台里自己硬撸一个通用对话式 Agent 聊天框，**既贵、体验又远不如用户本地 Agent，还会把架构拖成难以维护的泥潭**。

### 2. 核心设计：重新划定「线上交互」与「本地强 Agent（MCP/API）」的黄金边界

```mermaid
flowchart TB
    subgraph Local["用户侧 · 本地强 Agent（Claude Code / Codex / Cursor / Antigravity / OpenClaw）"]
        LA["复杂研究 · 批量写稿/改版 · 跨表分析 · 代码/模板定制 · 多步增长编排"]
    end

    subgraph Bridge["标准化契约桥（OpenFlow MCP Server + CLI bin/of + OpenAPI v1）"]
        M1["1-Click MCP 配置生成\n(Cursor/Claude/Codex 一键复制)"]
        M2["作用域令牌 Scoped Token\n(只读 / 草稿 / 待审提案，绝不裸奔群发)"]
        M3["结构化 Action Proposal\n(所有高风险写操作统一进拍板台)"]
    end

    subgraph Web["OpenFlow Web 后台（极简可视化决策与操作台）"]
        W1["可视化工作流画布与看板\n(拖拽 / 实时预览 / 右侧抽屉原位编辑)"]
        W2["统一拍板台 & 变更对比 Diff\n(人只做审批、复核与最后确认)"]
        W3["线上轻 AI 微能力\n(行内改写 / 标题建议 / 异常一句解读)"]
    end

    LA <--> Bridge
    Bridge <--> Web
```

- **明确的 AI / Agent 能力分层红线**：
  | 能力类型 | 放哪里 | 原因与形态 |
  | --- | --- | --- |
  | **深度创作、竞品深挖、批量改稿、数据交叉归因、多步战役策划、插件/模板代码生成** | **外部本地强 Agent（通过 MCP / CLI / API）** | 复用用户已付费的顶级模型与本地上下文，不重复造轮子；OpenFlow 暴露结构化 MCP Tools + MCP Prompts（增长剧本） |
  | **审批拍板、内容/落地页视觉预览、草稿 Diff 对比、状态机流转、定时执行、效果回流** | **OpenFlow 线上 Web 控制台** | 人类需要可视化的“验收台”和“刹车闸门”；所有外部 Agent 提交的高风险动作必须落为 `Proposal` 进统一拍板台 |
  | **行内润色、SEO Meta 补全、表单字段自动填、指标异常一句人话摘要** | **线上嵌入式微 AI（Inline Micro-AI）** | 延迟 < 3s、无对话历史包袱、直接绑定当前控件，不需要单独聊天窗口 |

- **四大交互范式升级（消灭纯文字导航与工作流断点）**：
  1. **对象中心 + 右侧滑出抽屉（Object-Centric Drawer）**：在任何列表/看板点击文章、落地页、客户、订单、战役、提案，都在当前页右侧抽屉原位编辑/审批/预览，不再反复整页跳走丢失上下文。
  2. **跨模块上下文直通（Zero-Copy Workflow）**：
     - 在 inFlow 圈好人群 → 直接点「发邮件 / 建定向落地页 / 发优惠券」（自动带入分群 ID，不再手工抄条件）；
     - 在 MFlow 写完文章 → 直接点「绑定 Offer 按钮 & 一键生成推广落地页」；
     - 在 WebsFlow 做好页面 → 直接勾选绑定 Offer + 转化目标 + 实时埋点校验。
  3. **可视化组件替代纯文字清单**：卡片预览缩略图（落地页/文章/模板/素材）、状态泳道看板、漏斗可视化进度条、键盘优先命令面板（`⌘K` 既搜页面也直接搜客户/文章/Offer 并执行动作）。
  4. **Agent 连接中心（Connect Your Agent）**：在 Studio 顶栏提供 1-Click「连接本地 Agent」面板——一键签发带权限作用域的 Token（如 `draft_only` / `analyst_readonly` / `ops_propose`）、一键复制 Claude Code / Cursor / Codex / OpenClaw 的 MCP JSON 配置，并实时显示“当前哪些外部 Agent 正在操作你的 OpenFlow、提交了哪些待审提案（审计时间线）”。

### 3. 本仓核心落地清单
- 升级 `mcp-server.php` 与 `lib/McpTools.php`：补齐全部 9 类统一对象 + Offer/Campaign + DecisionDesk 提案提交 + EcoFlow 插件管理的完整 MCP Tool & Prompt 套件，支持远程 Streamable HTTP / Bearer Scoped Token。
- 新增「Agent 连接与监控面板」（挂载 Studio 顶栏）：一键签发 Scoped Token、生成主流 AI IDE/CLI 客户端配置片段、展示外部 Agent 操作审计流。
- 将核心高频页面（Studio 驾驶舱、MFlow 看板、WebsFlow 工场、UserLoop 旅程、EcoFlow 交易）的次级操作全部迁移到统一右侧抽屉与 inline 异步交互（`assets/admin-ui.js` 引入轻量状态驱动渲染层，逐步按 `TECH-STRATEGY.md` 用 TypeScript 构建重交互组件）。

---

## V3：Agent 原生插件生态（免官方适配也能用）+ 无头 CMS 与前端同步

### 1. 现状诊断（为什么旧插件模式做不起来，且前后端无法同步更新）
- **旧插件生态的死胡同**：过去试图靠官方一个个去手工适配第三方工具、要求开发者按传统 WordPress 模式写完整 PHP 插件包，结果供给速度等于官方手速，连创始人自己都觉得装、配、改太麻烦。
- **Agent 时代的真实解法**：用户手里已经有极强的本地 Agent（Claude Code / Codex / Cursor / Antigravity / OpenClaw）。**插件生态不该再假设“必须等官方适配好才能用”**——OpenFlow 只需要把**底层接口、自省元数据、安装通道和基础适配提示词**给到位，让用户用本地 Agent 随时搓一个插件/Skill，或者直接把 GitHub 上任意开源 Skill / 脚本 / 能力喂给自己的 Agent 自动适配安装到后台使用！
- **官方真正高价值的定位**：不再做“适配苦力”，而是专注做 **① 稳定底座（基础 MCP + 扩展接口 + 无头 CMS API v1 + 官方前端同步方案）**、**② 自动化安全/兼容测试**、**③ 客观生态打分卡**、**④ 场景化使用建议**。
- **前后端割裂根源**：根目录 75+ 个 `*.php` 前台文件直接耦合后台内部实现，缺少统一 Headless API v1 与版本化前端区块契约，导致前后端无法同步迭代。

### 2. 核心设计：两条 Agent 自助生态通路 + 官方评测打分体系 + 无头/前端同步架构

```mermaid
flowchart TB
    subgraph Path1["通路 A：本地 Agent 自搓插件 / Skill"]
        A1["用户本地 Agent 调自省接口\nGET /api/v1/ecosystem/introspect\n（获取当前后台对象/槽位/Hook/权限）"] --> A2["本地 Agent 生成插件或 Skill\n一键安装到「我的后台」私用\n或提交上架「EcoFlow 生态市场」"]
    end

    subgraph Path2["通路 B：GitHub 任意 Skill / 脚本 / 能力零官方适配安装"]
        B1["贴入任意 GitHub 仓库 / Skill / 脚本 URL\n（原作者或用户自己均可）"] --> B2["OpenFlow 自动生成\n「标准化适配提示词 Bootstrap Prompt」\n（内嵌站点 MCP / 接口规范 / 安全边界）"] --> B3["用户本地 Agent 读取 GitHub 源码\n自动适配安装并跑通自测\n（官方无需提前适配即可直接用！）"]
    end

    subgraph Official["OpenFlow 官方生态服务层（不做适配苦力，做裁判与赋能）"]
        O1["🧪 自动化沙箱测试\n（语法/权限最小化/CSRF/旁路降级/性能）"]
        O2["⭐ 生态客观打分卡\n（安全分 · 稳定分 · 实测口碑 · 兼容版本）"]
        O3["🧭 场景化使用建议\n（适合 TIPS 哪一环 · 组合建议 · 风险提示）"]
    end

    subgraph Headless["无头 CMS & 双模前端同步"]
        H1["Headless Delivery API v1\n/api/v1/content · /pages · /commerce · /preview · /webhooks"]
        H2["模式 A：官方内置 PHP 主题 + 官方 Astro/Next 前端套件（共享 Block Schema & Tokens）"]
        H3["模式 B：企业自有前端 / 小程序 / App 纯无头接入（@openflow/sdk）"]
    end

    Path1 --> Official
    Path2 --> Official
    Official --> Headless
```

- **1. 通路 A · 本地 Agent 自搓插件 / Skill 并一键上架（个人后台 + 生态后台双通道）**：
  - **后台能力自省接口（Introspection API & MCP Tool）**：`GET /api/v1/ecosystem/introspect` 返回当前站点全部可用能力槽、事件主题、数据对象 Schema、前台区块槽位与最小权限表，让本地 Agent 无需翻源码即可精准写出合规插件或 Skill。
  - **双目标一键安装/上架**：本地 Agent 写完后调用 `POST /api/v1/ecosystem/install`（安装到「我的后台」立即可用，支持本地沙箱试跑与一键回滚）或 `POST /api/v1/ecosystem/publish`（打包提交至「EcoFlow 生态市场」，支持免费开源或联动 PayFlow 付费售卖）。
- **2. 通路 B · GitHub 任意 Skill / 脚本 / 能力 + 官方基础提示词 → 免官方适配直接用**：
  - 用户或原作者在 EcoFlow 后台/前台输入任意 GitHub URL（一个 Skill、一段 Python/Node/PHP 脚本、一个 CLI 工具或 MCP Server）；
  - OpenFlow 自动读取其基础元数据，并**一键生成一段「官方基础适配提示词（Bootstrap Adapter Prompt）」**（自动拼装：当前站点 MCP 地址/Scoped Token、目标 TIPS 槽位契约、安全禁区、以及安装后必须通过的自检命令）；
  - 用户把这段提示词交给自己的本地 Agent，Agent 自主拉取 GitHub 能力并适配接入 OpenFlow 后台——**即使官方从未适配过该工具，用户照样 3 分钟用起来**！
- **3. 官方角色重构：测试、打分与使用建议（Trust & Advisory Engine）**：
  - 无论官方插件、社区插件还是用户/Agent 自行从 GitHub 适配安装的能力，统一进入官方 **评测与建议引擎**：
    - **自动测试报告**：静态安全扫描、权限越界检测、API/Hook 旁路隔离测试、升级兼容性检查；
    - **多维打分卡（0–100）**：安全性、稳定性、易用度、真实用户留存与好评率；
    - **使用建议卡**：明确标注「推荐挂在 TIPS 哪个环节」「建议搭配哪些 OpenFlow 能力（如 ConFlow+MFlow、LinkTo+UserLoop）」「哪些权限需要人工审批注意」。
- **4. 无头 CMS + 前后端同步更新解决方案**：
  - **标准 Headless Delivery API v1（`api/v1/`）**：补齐 `content`（文章/专题/分类/CPT/多语言）、`pages`（WebsFlow 魔块 JSON AST + 站点结构/导航）、`commerce`（Offer/课程/会员/结账/订单）、`preview`（带签名的草稿实时预览 Token）与增量 `webhooks`（`content.published` / `page.updated` / `theme.changed`）。
  - **官方双模前端方案**：同时提供「内置 PHP 轻量主题（零 Node 依赖，30 分钟上线）」与「官方 Astro / Next.js Headless Starter Kit + `@openflow/sdk` + `@openflow/blocks`」，二者消费同一份 **Block Schema JSON + Design Tokens**，通过 Webhook 与版本锁彻底解决前后端无法同步更新的问题。

### 3. 本仓核心落地清单
- 新增 `api/v1/ecosystem.php` 与 `lib/AgentPluginBridge.php`：实现后台能力自省（`introspect`）、本地 Agent 一键安装到自有后台（`install`）、提交生态市场（`publish`）、以及「GitHub URL → 官方基础适配提示词生成（`bootstrap_prompt`）」。
- 新增 `lib/EcoAdvisory.php`：实现生态插件/Skill 的自动化安全与契约评测、多维打分卡与 TIPS 场景使用建议生成，并接入 `admin/ecoflow.php`、`admin/plugins.php`、`marketplace.php`、`developers.php`。
- 在 `api/v1/` 建设完整 Headless Delivery API（`content.php`, `pages.php`, `commerce.php`, `site.php`, `webhooks.php`），配套轻量 TS SDK（`packages/sdk-ts/`）与官方 Headless 前端样板（`starters/astro-site/`）。

---

## V4：本地开发体验、定制版本与 7 大 Flow 家族共生架构（解决“怎么长期演进不炸库”）

### 1. 现状诊断（当前最隐蔽、最致命的架构债）
- 目前 **MFlow、WebsFlow、UserLoop、inFlow、ProDeck、LearnFlow、PayFlow** 与 **OpenFlow** 存在严重的“双体分叉风险”：
  - 外部有独立仓库（Python/TS/PHP），OpenFlow 内部又有 `lib/*Workspace.php` + `lib/*Native.php` 的内嵌实现；
  - 随着功能迭代，今天改了 OpenFlow 里的 MFlow，明天外部 MFlow 仓库没同步；或者给某商业客户定制了前端/功能，下次 OpenFlow 主版本升级直接把定制全冲掉；
  - 本地开发缺乏一键环境，跨服务联调靠手工配端口和 `.env`。

### 2. 核心设计：内核 + 可插拔产品包 + 版本覆盖层（Core / Flow Packs / Editions）

```mermaid
flowchart TB
    subgraph Kernel["1. OpenFlow Kernel（稳定内核 · SemVer 严格兼容）"]
        K1["统一身份与权限 · 九类对象模型 · EventBus · CapabilityProvider · ApiEnvelope · Headless API v1"]
    end

    subgraph Packs["2. 7 大 Flow 产品包（独立版本化 · 统一契约驱动）"]
        P1["MFlow Pack"]
        P2["WebsFlow Pack"]
        P3["inFlow Pack"]
        P4["UserLoop Pack"]
        P5["PayFlow Pack"]
        P6["LearnFlow Pack"]
        P7["ProDeck Pack"]
    end

    subgraph Runtime["双态共生运行模式（同一套契约，零代码复制）"]
        R1["单机内嵌态（Lite / OPC）\nPHP 原生轻量驱动直接实现契约\n零 Docker / 单机 5 分钟部署"]
        R2["专业增强态（Pro / 独立部署）\n同款外部 Flow 独立服务（Python/TS）\n通过 Contract API 无缝接管同一能力槽"]
    end

    subgraph Layers["3. 前端套件 & 商业定制覆盖层（永不修改 Core 源码）"]
        L1["Frontend Kits（官方 PHP 主题 / Astro / Next.js，按版本锁绑定 API v1）"]
        L2["Edition Overlays（editions/<customer>/：品牌配置 + 私有插件 + 私有主题 + 迁移脚本）"]
    end

    Kernel --> Packs
    Packs --> Runtime
    Kernel --> Layers
```

- **彻底解决 7 大 Flow 与 OpenFlow 的共生法则（3 条铁律）**：
  1. **契约先行（Contract-First）**：每个 Flow（MFlow / WebsFlow / UserLoop / inFlow / ProDeck / LearnFlow / PayFlow）只由一份标准化的 **Domain Contract（OpenAPI + Event Schema + UI Slot）** 定义；OpenFlow 主仓只依赖契约，绝不直接耦合外部服务内部表结构。
  2. **双态同契约（Embedded Lite ↔ Standalone Pro）**：
     - **OpenFlow 内部**保留轻量零依赖的 **Native Driver**（让 OPC / 小团队一台 PHP 机器开箱即用全部 7 大能力）；
     - **7 大独立产品仓库**作为 **Pro Service Driver** 实现同一份契约，当用户需要重度能力（如高并发 Python 爬虫/大流量 CDP/独立桌面端）时，填入服务端点即可通过 `CapabilityProvider` 零停机热接管——**合体时是一个后台，拆卖时是 7 个独立产品，升级互不扯皮！**
  3. **Release Train 与兼容矩阵（`compatibility.json`）**：建立 `openflow-core` 版本与 7 大 Flow 包、官方前端套件之间的显式版本锁（`core_api: ">=1.0 <2.0"`），任何破坏性变更必须在 CI 契约测试（Contract Matrix）红灯拦截。
- **彻底解决本地开发与生态定制版维护**：
  - **一键本地开发态（`bin/of dev`）**：单命令拉起本地 PHP Server + SQLite 隔离沙箱 + 预置演示数据 + 可选 Docker Compose Profile（按需只拉起某一个外部 Flow 服务）+ 实时前端热重载。
  - **零侵入定制版机制（`editions/` 目录规范）**：未来给某大客户或垂直行业做定制版时，**严禁 fork 改 Core 文件**；所有定制全部落在 `editions/<name>/`（自定义主题、专属插件、菜单裁剪策略、预置模板与品牌包），Core 升级时定制版一键平滑跟随升级。

### 3. 本仓核心落地清单
- 定义 `contracts/` 目录（7 大 Flow 的标准能力接口、事件 Schema、兼容矩阵 `compatibility.json`），将现有 `lib/*Workspace.php` 明确分层为 `UI Shell` + `Native Driver` + `Remote Service Driver`。
- 升级 `bin/of` CLI：新增 `bin/of dev`（本地全栈一键启动）、`bin/of pack install|upgrade|doctor`（Flow 包与插件包版本管理）、`bin/of edition create|build`（零侵入定制版打包与同步升级）。
- 建立前端版本同步机制：在站点设置与 Headless API 中暴露 `schema_version` / `frontend_compat`，前端构建与 CI 自动校验前后端契约一致性。

---

## V5：外部邀请公测与 5 类真实人群商用落地（解决“推给外部真能用起来”）

### 1. 目标人群矩阵：5 类人群的真实业务闭环与产品打包

| 目标人群 | 典型痛点 | 预置启动包（Persona Pack） | 核心必通闭环（商用验收剧本） |
| --- | --- | --- | --- |
| **① 个人公司（OPC）** | 一个人身兼写手、销售、客服、财务，没精力折腾复杂工具 | **OPC 一人公司包**：Studio 驾驶舱 + MFlow + WebsFlow + PayFlow + 结业/复购裂变 | 用本地 Agent 经 MCP 写 3 篇内容 → 一键生成卖品落地页 → 挂 1 行收银按钮收款 → 自动交付权益与发欢迎邮件 → 满 7 天看周复盘单 |
| **② 达人变现（Creator）** | 粉丝散在各平台、缺私域沉淀、卖课/资料/咨询/社群拼凑 5 个工具 | **达人变现包**：魔块个人主页/H5 + LearnFlow 学院 + PayFlow 会员/订阅/咨询 + `/partner` 分佣 | 搭建达人聚合主页与领资料页 → 粉丝留资沉淀进 UserLoop → 售卖课程/1v1 咨询/付费专栏 → 老学员自动生成分销码带新赚佣金 |
| **③ 商业化公司（B2B / SaaS）** | 线索分散、市场与销售扯皮、投放不知道哪个渠道真成单 | **商业增长包**：WebsFlow 投放页 + inFlow 归因/A/B + UserLoop 培育 + EcoFlow CRM/报价单 | 投放带 UTM 落地页 → 访客留资自动进 CRM 公海并打分 → 销售看客户 360° 与路径发定制报价链接 → 成单回传广告 CAPI 与多触点归因 |
| **④ 出海公司（Global）** | 多语种内容成本高、海外合规（GDPR/退订/SPF-DKIM）、Stripe/PayPal 国际收款 | **出海增长包**：MFlow 10 语言 + GEO AI 引用优化 + 英文/日文前端主题 + Stripe/Crypto + 邮件送达率护栏 | 一键 10 语种本地化重写发布 → 监控海外 AI 搜索引用缺口 → 国际合规 Cookie Consent + 英文落地页 → Stripe 订阅收款与 Resend/SMTP 高送达率触达 |
| **⑤ 国内小型公司（SMB）** | 需要微信生态（公众号/企微）、支付宝/微信收款、国内访问速度、上手门槛低 | **国内小微增长包**：微信生态通道 + 支付宝/微信收款 + 国内 CDN/R2 静态加速 + 中文行业落地页模板 | 公众号/企微活码引流 + 扫码留资 → 微信模板消息/企微跟进 → 支付宝/微信支付买断或会员订阅 → 后台一屏看营收与复购 |

### 2. 外部邀请公测必备基础设施
- **邀请制自助开通流水线（Invite-to-Workspace）**：
  - 后台一键生成带**人群模板包预设**的邀请码（如 `INV-OPC-XXXX`、`INV-GLOBAL-XXXX`）；
  - 外部受邀用户打开邀请链接 → 30 秒创建自己的隔离工作空间（基于已有的 `ProjectProfiles` 升级为完整多租户/独立空间隔离 + 独立配额与安全边界）→ 自动装配对应人群包与演示数据 → 立刻进入 V1 的 5 分钟首胜引导。
- **双环境基础设施一键体检（国内 / 出海 Preflight）**：
  - 自动检测域名 HTTPS、SMTP/SPF/DKIM 邮件送达、对应地区支付通道（国内：微信/支付宝；出海：Stripe/PayPal/USDT）、隐私合规开关（国内备案信息 / 出海 GDPR 同意条与一键退订），红灯项给出一步修复指南。
- **商业化可观测性与留存漏斗（Dogfooding & Telemetry）**：
  - 用 OpenFlow 自己的 inFlow 追踪外部受邀用户的 **激活漏斗**：`注册激活 → 5 分钟首个产出 → 接通外部 Agent/MCP → 产生真实访客/线索 → 产生首笔订单 → D7/D30 留存`，每一处流失卡点直接生成周报反哺下一轮优化。
- **5 份端到端自动化验收剧本（E2E Golden Journeys）**：
  - 为上述 5 类人群各建立 1 个可重复执行的端到端契约测试（`tests/persona_opc_e2e_test.php` 等），确保每次发版前 5 类商用场景 100% 不退化。

---

## 建议的执行节奏与防失控护栏

1. **严格串行收口，一版验完再开下一版**：绝不同时铺开 V1～V5 五条战线——**V1 没让陌生人 5 分钟跑出结果之前，不碰 V3/V4 重构**。
2. **每版必须由创始人“扮演真实外部用户”走一遍盲测**：从零新建一个空白项目档案，不看源码、不靠记忆，只按界面指引走完该版验收剧本，卡住的地方立刻列为 P0 修掉才算过关。
3. **坚持“能复用不重造、边界用契约说话”**：V2 坚决用 MCP 借力外部强 Agent；V3/V4 坚决不推倒重写 199 个 PHP 页面，而是以 Headless API v1 + Contract Matrix 渐进演进。

---

## 下一步立即可启动：**V1（基于 TIPS 原框架的零门槛上手优化）**

如果修正后的 V1 → V5 蓝图完全对齐你的判断，下一步我们就按修正后的原则直接落地 **V1**：
1. **严格不动 TIPS 结构**，新增 `lib/QuickstartGuide.php`（8 类单点需求到现有 TIPS 工作台的直达映射 + 轻量 3 步首胜检测 + `T → I → P → S` 产出后自然下一步建议）；
2. 优化重构 `admin/onboarding.php`（清掉旧相对链接与硬门槛，改为按 TIPS 单点一键直达起手，并保留非阻塞基础体检）；
3. 在 5 大现有主工作台（`content-hub` / `landing-pages` / `insights` / `automation` / `ecoflow`）补齐轻量可关闭的首步引导条与产出后自然衔接条，并配齐契约测试。
