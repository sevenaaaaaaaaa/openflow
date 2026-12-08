# OpenFlow 平台化演进与 11 仓生态插件化总方案（v2 · 2026-12-07）

> **战略定调（2026-12-07 拍板升级）**：
> 1. **OpenFlow 重新成为唯一核心主入口**，Flow 家族（PayFlow / WebsFlow / UserLoop / inFlow / MFlow / LearnFlow / ConFlow）的核心能力全部回归 OpenFlow 后台，以**可自由选配、可开启、可关闭的插件/模块**形式运行；各子仓仍保留独立仓库与独立对外提供的能力。
> 2. **把自家 11 个异构产品插件化，作为 OpenFlow 迈向「开放生态平台」的旗舰级实战试金石**：**不再以「纯 PHP + SQLite 零外部依赖」作为架构天花板**，而是主动推进 OpenFlow 技术方案迭代升级——引入统一网关、跨语言插件运行时、微前端 App Bridge、标准化事件总线、统一 AI/MCP 中枢与容器化选配编排，让 PHP / Python / TypeScript / Go / Rust 开发者都能无障碍为 OpenFlow 开发生态插件。
> 3. **Studio 4 件桌面连接器极度聚焦**，只做最刚需的 4 个单点闭环：
>    - **Litmus（鹿蕊）**：快速关联 OpenFlow 后台；
>    - **LinkTo（林可兔）**：承接 OpenFlow 的通知、内容预览与发布确认；
>    - **Liana（松萝）**：把 OpenFlow 作为输入法的本地同步知识库；
>    - **ZeroZen（零真）**：网页剪藏打通 OpenFlow 选题/素材/导航来源。

---

## 一、为什么要做「技术方案升维」：从 PHP 单体到开放插件平台

现有 OpenFlow 拥有扎实的业务底盘（197 后台页 / 121 API / 23 MCP / 171 测试 / `PluginSystem v2`），但如果只靠「`require_once plugin.php` + 手工 `curl` 调外部服务」，会撞上四堵生态死墙：

| 死墙 | 传统 PHP 插件模式的局限 | OpenFlow Platform v3 升级解法 |
|---|---|---|
| **1. 语言墙** | 只能写 PHP；全网 95% 的 AI Agent、数据与现代前端开发者写 Python / TypeScript / Go / Rust | **语言无关插件协议（`openflow-plugin.json`）**：原生支持 `php-inproc`（同进程）、`service`（任意语言 HTTP/容器服务）、`client`（桌面/浏览器连接器）三类运行时 |
| **2. 体验与鉴权墙** | 每个外部产品一套登录、一套主题、一套后台 URL，用户像在 6 个网站间跳来跳去 | **统一网关（ForwardAuth）+ 微前端外壳（App Bridge SDK）**：网关统一注入用户/租户/角色头（插件零行代码免登）；前端通过 `openflow-bridge.js` 共享主题、导航、弹窗与全屏切换 |
| **3. 协作与扩展墙** | 插件之间同步 `curl` 互调，耦合脆、不支持长耗时任务、易拖垮主站 | **标准事件总线（CloudEvents + 异步队列）+ 统一 MCP Hub + 统一 AI Gateway**：发布/订阅解耦、失败重试、所有插件共用 OpenFlow 的模型 Key 与预算熔断、Agent 可跨全生态调 MCP |
| **4. 选配与运维墙** | 开启一个 Python/Node 插件要手改 `.htaccess`、`systemd`、`.env`、端口和密钥 | **插件运行时管理 + Docker Compose Profiles（一键选配）**：后台一键启停 + `docker compose --profile` 声明式启停，默认极简、按需扩容 |

> **渐进演进纪律（绝不推倒重写）**：保留现有 OpenFlow 全部 PHP 业务代码与测试资产零回归，通过「外围加网关 + 内核升级插件协议/事件总线 + 前端加 App Bridge」平滑进化为现代开放平台。

---

## 二、OpenFlow Platform v3 五大核心技术底座设计

```text
                         ┌───────────────────────────────────────┐
                         │   统一边缘与反向代理网关 (Caddy / Nginx) │
                         │   • 统一 TLS / 路由 / ForwardAuth 鉴权  │
                         │   • 自动注入 X-OpenFlow-User/Tenant/Role│
                         └──────────────────┬────────────────────┘
               ┌────────────────────────────┼────────────────────────────┐
               ▼                            ▼                            ▼
┌─────────────────────────────┐ ┌───────────────────────┐ ┌───────────────────────────┐
│ OpenFlow 核心内核 & 后台壳   │ │  跨语言 Service 插件   │ │  聚焦 Client 桌面连接器    │
│ (PHP 8.3 + App Bridge Shell)│ │  (/p/{id}/* 自动路由)  │ │  (PAT / 配对码 / Webhook)  │
│ • TIPS 导航动态挂载          │ │ • WebsFlow (Node/JS)  │ │ • Litmus  快速关联后台     │
│ • 能力与插件中心 (一键开关)  │ │ • UserLoop (Python)   │ │ • LinkTo  通知/预览/发布   │
│ • 原生 PHP 插件 (PayFlow /  │ │ • inFlow   (Python)   │ │ • Liana   OpenFlow 知识库  │
│   LearnFlow)                │ │ • MFlow    (Python)   │ │ • ZeroZen 网页剪藏入库     │
│ • Schema UI / Embedded UI   │ │ • ConFlow  (Python)   │ │ • 未来任意第三方桌面/扩展  │
│ • 统一 MCP Hub & AI Gateway │ │ • 未来任意第三方容器   │ │                           │
└──────────────┬──────────────┘ └───────────┬───────────┘ └─────────────┬─────────────┘
               └────────────────────────────┼───────────────────────────┘
                                            ▼
             ┌──────────────────────────────────────────────────────────┐
             │        共享平台总线与存储演进层 (Platform Runtime Layer)    │
             │ • Event Bus (CloudEvents 异步队列 + 幂等 + 重试 + 死信)     │
             │ • 数据库：支持 PostgreSQL (生态完整版/插件独立 Schema)      │
             │          + 保留 SQLite (轻量开发/单机兼容)                 │
             │ • 缓存与队列：Redis (可选，无 Redis 时自动退化为 DB 队列)   │
             │ • 编排层：Docker Compose Profiles / Plugin Runtime Manager │
             └──────────────────────────────────────────────────────────┘
```

### 支柱 1：统一网关与无感鉴权（Gateway + ForwardAuth）
- 用 **Caddy（首选，零配置自动 HTTPS + 原生 `forward_auth`）** 或 Nginx 替代脆弱的手工 Apache `.htaccess` + `Alias` 拼接。
- 路由规范：
  - `/`、`/api/*`、`/plugin-admin/*` → OpenFlow 核心；
  - `/svc/{plugin_id}/*` → 自动反代至已启用的 `service` 型插件（与 ProDeck 项目空间 `/p/{slug}` 彻底隔离）；
  - 网关对 `/svc/{plugin_id}/*` 先调 OpenFlow `/api/internal-auth.php`（ForwardAuth），校验通过后自动透传标准头：
    `X-OpenFlow-User-Id`、`X-OpenFlow-User-Email`、`X-OpenFlow-Role`、`X-OpenFlow-Tenant`、`X-OpenFlow-Permissions`、`X-OpenFlow-Signature`。
- **生态价值**：任何外部开发者写 FastAPI / Express / Go / Rust 插件，**零行登录代码**即刻融入 OpenFlow 账号与多租户体系；独立部署时只需关掉 ForwardAuth 模式即可切回自带登录！

### 支柱 2：跨语言插件清单规范（`openflow-plugin.json` v3）
全生态统一一份声明式 Manifest，同时兼容老版 `plugin.json`：

```json
{
  "schema_version": 3,
  "id": "websflow",
  "name": "魔块 WebsFlow · 落地页工场",
  "version": "4.42.0",
  "category": "flow",
  "runtime": "service",
  "mount": {
    "area": "touch",
    "group": "页面与落地页",
    "label": "魔块落地页工场",
    "subs": [
      { "id": "editor", "label": "可视化编辑器", "ui": "embedded", "path": "/svc/websflow/editor" },
      { "id": "templates", "label": "场景模板", "ui": "embedded", "path": "/svc/websflow/templates" },
      { "id": "analytics", "label": "投放数据", "ui": "schema", "endpoint": "/svc/websflow/api/openflow/stats" }
    ]
  },
  "service": {
    "health": "/api/health",
    "default_upstream": "http://websflow:3001",
    "compose_profile": "websflow",
    "auth_mode": "forward_auth"
  },
  "provides": ["landing.builder", "landing.hosting", "landing.ab_test"],
  "events": {
    "subscribes": ["commerce.order.paid"],
    "publishes": ["landing.page.published", "landing.form.submitted"]
  },
  "mcp": {
    "transport": "http",
    "endpoint": "/svc/websflow/mcp"
  },
  "ai_gateway": { "use_platform_proxy": true },
  "permissions": ["menu", "page", "api", "events.pub", "events.sub", "mcp", "ai.proxy", "slot"]
}
```

### 支柱 3：微前端后台外壳与 App Bridge SDK（`openflow-bridge.js`）
彻底解决「插件 UI 风格打架与跳转割裂」：
- **Level 1 · 原生 / Schema UI**：轻量插件返回 JSON Schema（卡片/表格/配置表单/审批按钮），由 OpenFlow 后台原生组件渲染（0 前端开发成本）。
- **Level 2 · Embedded App（微前端嵌入 + `openflow-bridge.js`）**：重交互插件（WebsFlow 画布、MFlow 批次车间、UserLoop 旅程画布、inFlow 情报台）以自己最擅长的框架（React / Vue / 原生 JS）开发，嵌在 OpenFlow 后台工作区，通过 `openflow-bridge.js` 双向通信：
  - 下发 OpenFlow 当前 `theme`（light/dark）与 CSS Design Tokens；
  - 统一调用宿主 Toast、确认弹窗、侧栏跳转、全屏展开与命令面板（⌘K）；
  - 当插件独立运行（Standalone）时，`openflow-bridge.js` 自动静默降级为独立外壳！

### 支柱 4：标准化事件总线 + 统一 AI / MCP 中枢 + 可升级数据层
- **OpenFlow Event Bus（CloudEvents 1.0 格式）**：
  - 所有域事件统一结构 `{ id, source, type, time, tenant_id, idempotency_key, data }`；
  - 底层双驱动：有 Redis 时走 **Redis Streams**（毫秒级消费 + 消费组重试 + 死信队列）；无 Redis 时退化为 **DB Outbox + Cron Worker**，保障开箱即用与平滑扩容；
  - **统一 AI Gateway（`/api/ai-proxy/v1/*`，OpenAI 兼容接口）**：所有插件共用 OpenFlow 配置的 LLM Provider、模型路由与 `AiBudget` 用量记账，不再在 7 个产品里配 7 遍 Key。
  - **统一 MCP Hub（`mcp-server.php` 升级聚合网关）**：开启哪个插件，它的 MCP 工具就自动聚合进 OpenFlow 统一 MCP 端点（加命名空间前缀如 `mflow.*`、`inflow.*`、`userloop.*`、`payflow.*`），供 Loop Agent 与外部 Claude/Cursor 一站式编排！
- **数据层升级路径**：
  - 保持现有 SQLite/JSON 完全可用；同时引入 **PostgreSQL 驱动适配器**（Docker Compose 生态版默认配 PostgreSQL + Redis），让多插件高并发写入、全文检索与向量存储（`pgvector`）不再受 SQLite 写锁限制。每个插件使用独立 Schema（`plugin_payflow`、`plugin_userloop` 等），保持数据主权清晰隔离。

### 支柱 5：插件生命周期与一键选配中心（Capability & Plugin Hub）
- 升级 `admin/plugins.php` 为 **「OpenFlow 能力与生态中心」**，打通内置插件 + Flow 家族 + Studio 连接器 + 外部社区插件的统一视图：
  - 一键开启/关闭（实时更新 TIPS 侧栏、事件订阅、MCP 聚合、前台插槽与网关上游状态）；
  - 自动检测插件运行态（`已就绪` / `容器未启动·附一键启动命令` / `独立远程已连` / `已降级`）；
  - 配套 `docker-compose.yml` Profiles：默认一键启动核心版，按需 `--profile payflow --profile websflow` 或 `--profile full` 拉起完整生态栈。

---

## 三、全量盘点：7 个 Flow 引擎 + 4 个聚焦 Studio 连接器消化矩阵

### 3.1 Flow 家族核心能力回归方案（7 件）

| 产品 | 运行时类型 | 后台落位（TIPS 区） | UI 承载方式 | 核心消化内容（与 OpenFlow 原生重叠怎么处置） | 独立提供兼容方案 |
|---|---|---|---|---|---|
| **PayFlow** 芭乐 Pay | `php-inproc`（支持直连远程实例双模） | **销售 Sales → 收款与订阅** | Level 1 原生后台页 + 前台 `checkout.js` 插槽 | **全面接管交易与订阅内核**：正式替换 OpenFlow 已损坏的 `PaymentChannel` / `SubscriptionSystem`；承接一次性收款、订阅续费重试、退款、优惠券、分销佣金与自动发货；通过 `commerce.*` 事件同步会员/租户/课程权益 | 保持零 OpenFlow 依赖的独立 PHP 仓，外部开发者仍可单独部署 |
| **WebsFlow** 魔块 | `service`（Node 22 + 零依赖 JS 画布） | **触达 Touch → 页面与落地页** | Level 2 Embedded 画布（+ Level 3 全屏编辑） | **升级取代简陋落地页编辑体验**：44 模块/13 模板编辑器直接嵌进 OpenFlow 后台，支持保存到 OpenFlow 站点或走 WebsFlow `/p/:token` 独立托管；内嵌 PayFlow 收款与统一埋点；转化事件发 `landing.form.submitted` | 独立 Node 仓加装 `openflow-bridge.js` 探测 + ForwardAuth 兼容，独立版不受影响 |
| **UserLoop** 触级 | `service`（Python FastAPI，合并现有 2 插件） | **个性化 Personalize → AI 旅程与触达** + **洞察 → CDP** | Level 1 审批/分群卡 + Level 2 旅程/预测面板 | **升级接管高级 CDP 与 AI MA**：替代有 `delay` 穿透与 SMTP 断口的 `AutomationSystem`/`CanvasSystem`；承接 8 阶段旅程、跨渠道全局频控、STO、Next Best Channel、自然语言分群、churn/LTV 预测与 AI 决策审批；发信通道经 EventBus/Bridge 复用 OpenFlow 邮件/企微与 LinkTo | 已具备 `USERLOOP_PREFIX` 与多租户中间件，仅增 ForwardAuth 适配与 `openflow-plugin.json` |
| **inFlow** 洞澜 | `service`（Python FastAPI，升级现有 `insight-flow`） | **洞察 Insight → 外部情报** + **今日主线信号** | Level 1 洞察卡 & 今日主线注入 + Level 2 情报台 | **强互补零冲突**：补足 OpenFlow 缺少的「外部世界情报」；12 源采集/竞品/舆情产出带推荐动作的洞察，推入 `InsightStore` 与 `/today`；动作执行结果通过 `action.completed` 事件回传 inFlow 做 14 天命中率验证 | 已有 `INSFLOW_BASE_PATH` 与 OpenAPI，补 ForwardAuth + CloudEvents 适配即可双栖 |
| **MFlow** 风媒 | `service`（Python 管线 + Console） | **触达 Touch → 内容生产 & GEO** | Level 1 批次/审批/报告原生页 + Level 2 车间视图 | **专业 GEO 批量产线**：OpenFlow 原生创作台留给单篇精写；开启 MFlow 解锁 22 源舆情触发、10 语重写、3 轮质检门禁、四轨道分发与 AI 引用探测；草稿通过 `content.draft.created` 落入 OpenFlow 内容库，发布闸门直连 **LinkTo** 通知审批 | 抽离通用内核 + 补 `openflow-plugin.json`，独立私有实例运行方式不变 |
| **LearnFlow** 林下学院 | `php-inproc` / `service`（PHP 8.3） | **触达 Touch → 学院与活动 → 课程与训练营** | Level 1/2 原生后台融合页 | **深度接管课程与训练营交付**：OpenFlow 原生仅保留轻量课程展示；开启 LearnFlow 获得开营节奏、作业双点评、每日打卡、划线笔记、测验、防盗水印、风险学员预警与 42 个工具；收款订阅统一走 PayFlow 事件 | 保持零框架独立 PHP 仓，讲师仍可单独部署 |
| **ConFlow** 成章 (`V2HTML`) | `service`（Python FastAPI，升级 `conflow-bridge`） | **触达 Touch → 内容生产 → 视频成章** | Level 1 原生提交与任务进度页（补 CSRF） | **视频上游内容供给**：贴链接转文章 + 30 主题幻灯片，文章入 OpenFlow 草稿箱、幻灯片入 `/deck/{id}`；支持路由到独立 V2HTML 或 Litmus「加工」引擎 | 独立引擎仓与 Litmus 内置「加工」并行保留 |

---

### 3.2 Studio 4 件桌面连接器「精准聚焦」方案（不做大而全）

每一件只打透**一个极高价值、零冗余的闭环场景**，全部基于 `runtime: "client"` 标准协议：

| 桌面产品 | 插件 ID | 唯一聚焦场景 | OpenFlow 侧提供的精准能力（端点与后台页） | 桌面端侧的最小配合 |
|---|---|---|---|---|
| **Litmus（鹿蕊）** | `connector-litmus` | **快速关联 OpenFlow 后台** | ① 后台「Studio 连接 → 鹿蕊」生成 **60 秒一次性配对码 / 深度链接**（`litmus://connect?site=...&code=...`）；② 兑换绑定 PAT Token + `MatrixTicket` SSO 凭据；③ 在 OpenFlow 后台一键查看已绑定的 Litmus 设备/工作区状态并支持随时撤销授权 | Litmus 解析 `litmus://connect` 协议或粘贴配对码，一键完成站点关联与后台直连 |
| **LinkTo（林可兔）** | `connector-linkto` | **承接 OpenFlow 的通知、预览与发布确认** | ① 把 LinkTo 注册为 OpenFlow **一等通知与审批通道**（接管文章待发预览、MFlow/ConFlow 成稿审阅、inFlow 高危洞察、PayFlow 成交/退款告警、Loop 动作审批）；② 推送带 **签名前台预览链接 + 一次性安全动作回调（批准发布 / 退回草稿 / 忽略）** 的结构化消息；③ 暴露 `POST /api/plugin/connector-linkto/action` 接收 LinkTo 内一键点击确认并记录审计日志 | LinkTo 展示 OpenFlow 通知卡片，内置安全预览与「批准发布 / 退回」动作按钮（或走邮件快捷动作） |
| **Liana（松萝）** | `connector-liana` | **把 OpenFlow 作为输入法的本地知识库** | ① 后台配置勾选要开放给松萝的知识范围（产品术语表 / 知识库文档 / 精选文章标题与金句 / FAQ 片段）；② 提供只读增量同步端点 `GET /api/plugin/connector-liana/kb-sync?since=...`（带 PAT 鉴权与 ETag），输出轻量 JSON/词库包；③ **严格单向拉取**：仅 OpenFlow → 本地 Liana，绝不收集用户打字记录 | Liana 本地定时/手动拉取该知识包，建入本地离线索引，打字时实现个人/品牌知识即时补全与联想 |
| **ZeroZen（零真）** | `connector-zerozen` | **网页剪藏打通 OpenFlow 来源库** | ① 后台签发剪藏专用 Write-Only Token；② 提供 `POST /api/plugin/connector-zerozen/clip` 统一入站端点，支持 3 种目标落点：`source_material`（文章参考来源/素材库）、`topic_idea`（选题灵感池，可触发 EventBus 喂给 MFlow/inFlow）、`nav_candidate`（增长导航 `/navigation` 待审收录）；③ 后台查看近期剪藏来源并一键转文章/转导航 | ZeroZen 扩展新增「剪藏到 OpenFlow」右键/弹窗动作（默认关闭，用户配置站点与 Token 后生效，零遥测） |

---

## 四、演进路线图（三阶段落地，稳扎稳打打造生态标杆）

### Milestone 1 · OpenFlow Platform v3 底座升级（预计 1 周）
**目标**：完成 OpenFlow 从「老式 PHP 单体」到「跨语言开放插件平台」的核心基建跃迁，**现有功能 100% 兼容零回归**。
1. **插件协议与核心类升级**：
   - `lib/PluginSystem.php`：兼容 v2 `plugin.json` 并原生支持 v3 `openflow-plugin.json`（`category` / `runtime` / `mount.area` / `mount.subs` / `service` / `events` / `mcp`）；
   - `lib/EventBus.php`（新增）：CloudEvents 标准信封 + 订阅分发 + DB Outbox 异步重试（为 Redis Streams 留标准 Driver 接口）；
   - `lib/FamilyBridge.php`（新增）：统一 Service 插件上游反代/代理、ForwardAuth 校验端点 `/api/internal/auth-check`、健康检查缓存、AI Gateway 代理 `/api/ai-proxy/v1/*`；
   - `lib/CapabilityProvider.php`（新增）：6 大业务域能力接管与降级注册表；
   - `lib/McpTools.php` & `mcp-server.php`：支持自动聚合已启用插件注册的本地/远程 MCP 工具。
2. **微前端后台外壳与能力中心**：
   - `assets/openflow-bridge.js`（新增）：轻量宿主 ↔ 嵌入插件通信 SDK（主题同步、高度自适应、Toast/Dialog、路由同步、全屏切换）；
   - `includes/admin-nav.php`：支持插件按 TIPS `area` 与多标签 `subs` 动态挂载/卸载；
   - `admin/plugins.php`：升级为 **「OpenFlow 能力与生态中心」**（分栏展示 Flow 引擎 / Studio 连接器 / 生态插件，支持一键开关、健康灯、配置抽屉、配对码/Token 管理）。
3. **网关与容器选配骨架**：
   - 新增 `deploy/Caddyfile.platform`（ForwardAuth + `/p/{id}/*` 动态路由范本）与升级版 `docker-compose.yml`（支持 Profiles 按需编排 + 可选 Postgres/Redis 服务）。
4. **全套契约测试**：`tests/platform_v3_test.php` 守住菜单挂载/禁用清零、ForwardAuth 签名、EventBus 投递、MCP 聚合与引擎离线旁路降级。

### Milestone 2 · 三类运行时标杆插件贯通（预计 2 周）
**目标**：每个运行时跑通最关键的旗舰插件，验证架构闭环并直接服务商业化与高频体验。
1. **`php-inproc` 标杆 · `plugins/payflow-commerce/`**：全面接管 OpenFlow 收款/订阅/退款/分佣与权益 Webhook，跑通服务与托管真钱闭环。
2. **`service` + 微前端画布标杆 · `plugins/websflow-builder/`**：通过网关 ForwardAuth + `openflow-bridge.js` 将 WebsFlow 落地页工场完整嵌入 OpenFlow 后台，并接入 `landing.*` 事件总线。
3. **`client` 4 大聚焦连接器一次收口**：
   - `plugins/connector-litmus/`（一键配对码快速关联 OpenFlow 后台）
   - `plugins/connector-linkto/`（OpenFlow 通知 + 预览 + 一键发布确认闭环）
   - `plugins/connector-liana/`（OpenFlow 知识库增量导出给松萝输入法）
   - `plugins/connector-zerozen/`（网页剪藏直通 OpenFlow 选题/素材/导航来源库）

### Milestone 3 · 重型 Python AI 引擎全面收编 + 生态对外开放（预计 3 周）
**目标**：用 Milestone 2 验证成熟的 `service` 模板，把剩余 5 个核心 Flow 全部收进 OpenFlow 后台，并向外部开发者开源插件规范与 SDK。
1. **`plugins/insight-flow/` v2.0**（inFlow 外部情报 + 今日主线注入 + 14 天验证回流）；
2. **`plugins/userloop-engine/`**（整合现有 2 插件，接管全域 CDP/旅程/频控/AI 审批，打通全站实名识别）；
3. **`plugins/mflow-geo/`**（GEO 批量产线 + 质检门禁 + 发布闸门直连 LinkTo）；
4. **`plugins/learnflow-academy/`**（课程/训练营深度交付 + PayFlow 联动）& **`plugins/conflow-bridge/` v1.0**（补 CSRF + 联动 `/deck/{id}`）；
5. **对外生态工具包**：发布 `docs/PLUGIN-PLATFORM-RFC.md` + Python / TypeScript / PHP 三语言最小插件脚手架模板，并在 `nownexts.com/developers` 上线开放插件平台入口。

---

## 五、前置架构排雷：制约未来生态发展的 8 大卡点（代码级实测）

在正式写 Platform v3 第一行代码之前，对 OpenFlow 主仓做了全量代码级体检，挖出 **8 个如果不提前解除、后面生态一铺开就会集中引爆的结构性卡点**（分「🔴 P0 必须随 Milestone 1 同步解除」与「🟡 P1 随 Milestone 2–3 逐步清零」两档）：

### 🔴 P0 · 架构级硬卡点（5 项，不先解后面必返工）

| # | 卡点名称 | 代码级硬证据 | 未来生态后果 | 解除方案（低成本高回报） |
|---|---|---|---|---|
| **B1** | **账号体系分裂：管理员与会员两张皮** | `admin_user`（`data/users.json`，12 处 lib 引用）与 `member_current()`（`MemberSystem`，10 处 lib 引用）完全独立；**`lib/MatrixTicket.php:69` 只认 `member_current()`** | **管理员登进 OpenFlow 后台，无法免密进入 MFlow / WebsFlow / UserLoop / inFlow 插件控制台！** 外部插件不知道该认 admin 还是 member | 在 `api/internal-auth.php`（ForwardAuth）与 `MatrixTicket` 建立 **统一主体信封（Unified Principal）**：同时识别 `admin` 与 `member`，透传标准头 `X-OpenFlow-Actor-Type (admin\|member\|service)` + `Actor-Id` + `Role` + `Permissions` |
| **B2** | **上帝启动文件 + 零命名空间污染** | `admin/config.php` 高达 **2,501 行、每次请求无条件执行 106 次 `require_once`**；`lib/` 下 **245 个 PHP 文件中 0 个使用 `namespace`**，全在全局命名空间 | ① 每次前台/API/插件请求都背 2,500 行启动开销；② 一接入 PayFlow / LearnFlow 或第三方 PHP 插件，极易触发 **全局函数/类名碰撞 Fatal Error** | ① 制定硬规则：**从 Platform v3 起，所有新增核心类与插件强制使用 PSR-4 `OpenFlow\Platform\*` / `OpenFlow\Plugins\{Id}\*` 命名空间**（Composer autoload 已就位）；② 将 `admin/config.php` 中的重型子系统改为 **按需懒加载**（先不动老函数签名保证零破坏） |
| **B3** | **JSON 无锁非原子写 + 缺 Schema 迁移机制** | 全仓 `json_read` **894 处**、`json_write` **573 处**；**`admin/config.php:721` 的 `json_write()` 既无 `LOCK_EX` 也无原子 `tmp + rename`**；无统一数据库/配置升级迁移器 | 多插件、Webhook、Cron 与后台并发写入时，会直接**写穿/截断 JSON 文件导致数据静默归零**；升级大版本时缺幂等迁移脚本 | ① 立刻把 `json_write()` 升级为 **临时文件写入 + `fsync`/`LOCK_EX` + 原子 `rename`**，并新增 `json_update($path, callable)`（`flock` 读-改-写串行化）；② 生态完整版引入 **PostgreSQL + 独立插件 Schema** 与 `bin/of migrate` 版本化迁移表；③ 业务核心表逐步按域建 Repository（如 `OrderRepo`、`InsightRepo`），不搞重型 ORM |
| **B4** | **安全模型倒挂：同进程插件无沙箱 + 核心 API 默认 fail-open** | ① `PluginSystem` 对 PHP 插件直接 `require_once`，`permissions` 仅在 SDK 层软检查，恶意/有 bug 的第三方 PHP 插件可直接读 `data/users.json` 或 `exec()`；② `ApiPolicy.php` 新增 `api/*.php` 默认 `public`（123 个 API 中 57 个无显式鉴权关键词），与插件 API 默认 `admin`（fail-closed）相反 | 一旦向外部开发者开放生态市场，任意第三方 PHP 插件等于拿到服务器最高权限；新加 API 容易忘记加鉴权变成裸奔接口（历史已挖出 3 个免费刷钱 AI 接口） | ① **确立生态安全铁律**：第三方生态插件**默认强制走 `runtime: "service"` 容器/进程隔离**（只给最小 Scope Token + ForwardAuth，物理碰不到主站文件系统），`php-inproc` 仅限官方签名/审核模块；② `ApiPolicy` 升级为 **新建端点强制登记（未登记即在 CI 红灯阻断）** |
| **B5** | **无真后台异步队列 + 三套手工镜像路由表** | ① 所有定时/事件靠每分钟一次 HTTP 请求 `/api/cron.php`（受 Web 超时限制、无并发锁、无死信重试，`AutomationSystem` 已有 `delay` 穿透缺陷）；② 路由同时手工维护 `.htaccess` + `router.php` + `deploy/nginx.site.conf` 三份 | 接上 6 个 Flow + LinkTo 通知 + EventBus 后，1 分钟 HTTP Cron 必然超时阻塞；每加一个插件路径改三份路由配置必然漂移 | ① 平台层引入 **常驻轻量 Worker（`bin/of worker` / Docker `worker` 服务 + Redis Streams，无 Redis 时退化 DB Outbox 锁抢占）** 承载 `EventBus`、Webhook 重试与长任务；② 生产与 Docker 统一引入 **Caddy 网关单源路由**，消除手工拼 `.htaccess` Alias |

### 🟡 P1 · 生态与规模化卡点（3 项，随 Milestone 2–3 同步清零）

| # | 卡点名称 | 代码级硬证据 | 解除方案 |
|---|---|---|---|
| **B6** | **公开 API 碎片化 + 无版本契约** | 123 个 `api/*.php` 多数无 `/v1/` 前缀，返回结构、错误码、鉴权方式各异；`api/v1/docs.json` 覆盖率低 | 冻结老 `api/*.php` 仅内部兼容；对外与插件生态**唯一承诺 `/api/v1/*` 标准契约**（统一 `{ok, data, error, meta}` + OpenAPI 3.1 自动生成 + 弃用周期承诺） |
| **B7** | **多租户上下文透传与按租户算账断层** | `OF_MULTI_TENANT`（细胞式多租户）已在 OpenFlow 落地，但子引擎各自租户标识不一；`AiBudget` 尚未按租户维度切账 | ForwardAuth 与 EventBus 强制携带 `X-OpenFlow-Tenant`；AI Proxy 按 `(tenant_id, plugin_id)` 记账与限额，确保未来云托管 SaaS + 多插件计费一步到位 |
| **B8** | **工程卫生与外部开发者体验债** | ① 部分测试直写仓库 `data/` 导致连跑第二遍失败（`PRODUCT-DEBT.md`）；② `phpstan-baseline.neon` 积压 **239 条**历史告警；③ 缺 `CONTRIBUTING.md`、缺多语言插件脚手架、88 个后台页缺窄屏兜底、异地备份 `OffsiteBackup` 未实测 | ① 给测试套件强制注入临时 `OF_DATA_DIR`（零污染仓库）；② Milestone 1 即建立 `openflow-plugin-sdk`（PHP/Python/TS 模板）与 `CONTRIBUTING.md`；③ PHPStan baseline 设为棘轮（只降不升），同步补齐异地备份演练与 `admin-ui.css` 全局窄屏兜底 |

---

## 六、Milestone 1 开工报批清单（含 P0 排雷，确认即刻动手）

按照仓库协作规范，Milestone 1（Platform v3 底座 + 解除 B1–B5 排雷）改动清单如下：

| 类型 | 文件路径 | 职责说明（对应解除卡点） |
|---|---|---|
| **修改** | `admin/config.php` | 仅做精准加固：`json_write()` 改原子 `tmp + LOCK_EX + rename`、新增 `json_update()` 并发锁原语（**解 B3**） |
| **修改** | `lib/MatrixTicket.php` | 扩展支持统一主体（`admin` + `member` 均可签票免登进入子引擎后台）（**解 B1**） |
| **修改** | `lib/PluginSystem.php` | 升级支持 v3 `openflow-plugin.json`（三运行时 + `category` + TIPS `area`/`subs`）+ 安全分级标识（**解 B4**） |
| **新增** | `lib/EventBus.php` | CloudEvents 标准事件总线（发布/订阅/幂等/重试/死信，支持 DB Outbox 与 Redis 双驱动）（**解 B5**） |
| **新增** | `lib/FamilyBridge.php` | Service 插件通信、健康探测、统一 AI Proxy 与 MCP 聚合辅助（带 PSR-4 命名空间范例）（**解 B2/B5**） |
| **新增** | `lib/CapabilityProvider.php` | 业务域能力提供者注册与优雅降级路由 |
| **新增** | `api/internal-auth.php` | 供 Caddy/Nginx ForwardAuth 校验统一主体（admin/member）并签发 `X-OpenFlow-*` 头（**解 B1/B4**） |
| **新增** | `bin/of-worker.php` | 轻量后台常驻事件消费 Worker（可挂 Docker/systemd，替代 1 分钟 HTTP Cron 硬扛异步）（**解 B5**） |
| **新增** | `assets/openflow-bridge.js` | 微前端嵌入容器通信 SDK（主题同步 / 全屏 / Toast / 路由） |
| **修改** | `includes/admin-nav.php` | 支持按 TIPS `area` 渲染已启用插件菜单与子 Tab（保持既有导航与测试兼容） |
| **修改** | `admin/plugins.php` | 升级为「OpenFlow 能力与生态中心」（Flow / Studio / 生态三区 + 启停 + 健康态） |
| **新增** | `deploy/Caddyfile.platform` | 跨语言插件统一网关配置（ForwardAuth + `/p/{id}/*`）（**解 B5**） |
| **新增** | `tests/platform_v3_test.php` | 全量契约测试（使用隔离临时 `OF_DATA_DIR`，零污染仓库，覆盖 B1–B5 与老插件回归）（**解 B8**） |
