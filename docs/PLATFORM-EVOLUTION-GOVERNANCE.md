# OpenFlow Platform v3+ 长期演进与治理规范

> **定位升级**：OpenFlow（开务）不再是「越塞越胖的 PHP 单体营销建站工具」，而是 **AI 时代的开放增长操作系统内核（Growth OS Kernel）**——默认单容器零依赖开箱即跑（PHP + SQLite + File Outbox），同时通过 Platform v3 协议底座与 Docker Compose Profiles 按需叠加 PostgreSQL / Redis / 官方 Flow 引擎 / Studio 桌面连接器 / 第三方多语言插件。

---

## 一、三层能力消化与准入边界（L0 / L1 / L2）

> **核心消化铁律**：凡是「关闭它后 OpenFlow 依然能作为完整网站与增长基座运行」的新能力，一律**不进核心**，做成独立插件接能力槽；只有「至少 3 个插件共享的基础设施原语」，才允许下沉进 L0 内核。

| 层级 | 定位 | 准入标准 | 硬性边界与约束 |
|---|---|---|---|
| **L0 · OpenFlow Kernel（冻结瘦身）** | 全生态最小公约数 | 统一主体/多租户/RBAC、TIPS 导航外壳、内容与资产真源、`PluginSystem`、`EventBus`、`CapabilityProvider`、`FamilyBridge`、`AiGateway`、`McpTools`、`Database`/`MigrationRunner`、`ApiEnvelope` | 严禁往 `admin/config.php` 或全局命名空间塞垂直业务；新增类必须 `declare(strict_types=1)` 并具备隔离契约测试 |
| **L1 · Official First-Party Plugins（官方插件层）** | 垂直域重交互 / 专业引擎 | 交易收款、落地页画布、全域 CDP/MA、外部情报、多语 GEO 产线、学院训练营、视频成章、桌面单点连接器 | 必须通过 `openflow-plugin.json` v3 + `CapabilityProvider` + `EventBus` 接入；严格遵守「禁用即清零」「独立存储（`plugin_{id}`）」「独立运行可降级」 |
| **L2 · Community & Third-Party Ecosystem（社区生态层）** | 外部开发者与行业适配器 | 垂直行业工具、SaaS 连接器、自定义 Agent | 默认强制走 `runtime: "service"`（进程/容器隔离）或 `runtime: "client"`（最小 Scope PAT）；`enabled_by_default: false`；必须通过五道上架闸门 |

---

## 二、官方插件长期矩阵（现有 11 件 + 下一批 L1 规划）

### 2.1 已落地的 11 件官方 Platform v3 插件

| TIPS 域 | 插件 ID | 运行时 | 接管能力槽 | 长期演进重点 |
|---|---|---|---|---|
| **销售 Sales** | `payflow-commerce` | `php-inproc` / `service` | `billing` | 多租户 SaaS 订阅计费、自动重试、优惠券与分佣中心 |
| **触达 Touch** | `websflow-builder` | `service` (Node) | `landing` | 全站高转化画布编辑器、A/B 托管与表单留资回流 |
| **触达 Touch** | `mflow-geo` | `service` (Python) | `geo_content` | 统一 AI Gateway、批次调度与 AI 引用归因看板 |
| **触达 Touch** | `learnflow-academy` | `php-inproc` / `service` | `courses` | 训练营打卡、作业双点评、防盗水印与 PayFlow 变现闭环 |
| **触达 Touch** | `conflow-bridge` | `service` (Python) | `video_content` | 异步任务进度轮询、重试与 `/deck/{id}` 统一预览 |
| **洞察 Insight** | `insight-flow` | `service` (Python) | `intelligence` | 14 天验证命中率回流打分，驱动 `/today` 主线排序 |
| **个性化 Personalize** | `userloop-engine` | `service` (Python) | `ma_cdp` | 彻底替代旧 `userloop-tracker/bridge` 与老 `AutomationSystem` |
| **桌面协同 Studio** | `connector-litmus` | `client` | — | 60s 配对码快速关联后台（守住单点边界不臃肿） |
| **桌面协同 Studio** | `connector-linkto` | `client` | `notify_approval` | 站内通知、签名前台预览与一键发布审批 |
| **桌面协同 Studio** | `connector-liana` | `client` | `knowledge_sync` | 单向增量同步知识包给本地输入法（零打字遥测） |
| **桌面协同 Studio** | `connector-zerozen` | `client` | `web_clip` | 网页剪藏入素材库 / 选题池 / 增长导航待审池 |

### 2.2 规划中的下一批 L1 官方插件（逐步为现有单体瘦身）

| 拟定插件 ID | 归属域 | 运行时 | 职责边界 |
|---|---|---|---|
| `connector-feishu-wecom` | Studio / 触达 | `service` | 把飞书/企业微信审批、Bot 双向对话与告警从核心剥离为可插拔连接器 |
| `warehouse-sync` | 洞察 Insight | `service` | 面向外部 BI / PostgreSQL / DuckDB / R2 的增量数仓同步 |
| `ads-bridge` | 触达 Touch | `service` | 多平台广告投放回传（Meta / Google / 巨量 / 腾讯）与归因闭环 |
| `loop-agent-pack` | 个性化 Personalize | `service` | 官方多 Agent 技能包集合，统一走 `AiGateway` 与 `McpTools` |
| `tob-portal` | 销售 Sales | `php-inproc` / `service` | 将重型 B2B 客户门户与 ProDeck 企业协作高级功能模块化 |

---

## 三、三层显式版本契约（3–5 年平滑演进铁律）

任何跨版本演进都必须遵守 **Contract-First Versioning**，并由 `/api/v1/platform/contracts` 对外实时声明：

1. **Manifest 版本契约 (`schema_version`)**
   - 当前标准：`openflow-plugin.json` (`schema_version: 3`)；
   - 双代兼容：`PluginSystem` 同时加载 `v2` (`plugin.json`) 与 `v3`，对 `v2` 自动附加 `deprecation_notice` 提示（承诺至少 **12 个月 / 2 个大版本**过渡期）；
   - 平滑迁移命令：`php bin/of plugin migrate plugins/<id> [--dry-run]`（自动生成 v3 清单并保留旧文件以便回滚）。
   - 未来引入 `v4` 时仅通过新增可选字段扩展，绝不静默破坏 v3 插件。
2. **HTTP API 契约 (`/api/v1/*`)**
   - 历史散落的 `api/*.php` 冻结为**内部兼容层**，不再作为生态对外稳定契约；
   - 对外与插件生态**只承诺 `/api/v1/*`**，统一使用 `ApiEnvelope` 信封 `{ok, data, error, meta}`（含 `X-OpenFlow-API-Version: 1.0` 与 `X-Request-Id`），并在 `/api/v1/docs.json` 自动生成 OpenAPI 3.1.0 规范；
   - v1 仅允许向后兼容的增字段（Additive-only）；破坏性变更必须升 `/api/v2/*` 并通过 `Deprecation` + `Sunset` 响应头给出 12 个月弃用窗口。
3. **CloudEvents 1.0 事件总线契约 (`EventBus`)**
   - 事件命名统一 `{domain}.{entity}.{past_verb}`（如 `commerce.order.paid`）；
   - 载荷遵循「只增可选字段、不删不改既有字段类型」；结构大改时发布新事件类型（如 `commerce.order.paid.v2`）并保持双发过渡期。

---

## 四、协议协商、双活密钥轮换与双模基础设施降级

### 4.1 ForwardAuth 双活密钥零停机轮换

PHP 核心（`lib/FamilyBridge.php`）、Python SDK（`sdk/python/openflow_sdk.py`）与 TypeScript SDK（`sdk/typescript/openflow-sdk.ts`）均已支持主密钥 + 上一代密钥双活验签：

1. **本地单机 / Docker 卷模式**：执行 `php bin/of auth rotate-secret`（原 `data/platform-auth.key` 自动转存为 `data/platform-auth.prev.key`，新密钥立即生效，过渡期内新旧签名均可通过验签）；
2. **环境变量 / 容器编排模式**：
   - 第一步：将旧密钥写入 `OF_GATEWAY_SECRET_PREV`，新密钥写入 `OF_GATEWAY_SECRET`，滚动重启网关与各 Service 插件；
   - 第二步：全部下游完成刷新后清空 `OF_GATEWAY_SECRET_PREV`。
3. 检查当前状态：`php bin/of auth status`。

### 4.2 数据层与队列层「可插拔加速、无它必降级」

| 基础设施 | 单机默认态（零外部依赖） | 扩展增强态（Docker Profiles） | 管理与运维命令 |
|---|---|---|---|
| **数据库** | SQLite（`data/db/openflow.db`，WAL 模式）；插件隔离库 `data/plugins/{id}/plugin.db` | PostgreSQL（`OF_DB_DRIVER=pgsql` + `--profile postgres`）；插件自动隔离至独立 Schema `plugin_{id}` | `php bin/of migrate status`<br>`php bin/of migrate up` |
| **异步事件队列** | File Outbox（`data/event-bus/outbox.json`，`flock` 原子写） | Redis Streams（配置 `OF_REDIS_URL` + `--profile queue`，`XADD`/`XREADGROUP`/`XACK`，故障时无损退回 Outbox） | `php bin/of events stats`<br>`php bin/of events drain`<br>`php bin/of events dlq`<br>`php bin/of events replay` |
| **边缘网关** | 内置 `router.php` / Apache `.htaccess` | Caddy ForwardAuth 统一网关（`--profile gateway`，`/svc/{id}/*` 与 ProDeck `/p/{slug}` 彻底隔离） | `docker compose --profile gateway up -d` |

> **插件数据主权红线**：所有插件必须通过 `Database::pluginConn($pluginId)` / `Database::pluginKvSet/Get()` 或平台 API 存取数据，严禁绕过接口直接篡改宿主 `data/*.json` 或 `openflow.db`。

---

## 五、CI 兼容棘轮与自动化护栏

`scripts/ci.sh` 已内置全链路回归防线（特别是 `0.9/5` 阶段 `scripts/check-platform-contracts.php`），每次提交自动拦截 4 类退化：

1. **全量插件清单校验**：`plugins/*/openflow-plugin.json` 必须 0 错误通过 `PluginScaffolder::validate()`，拦截非法权限、缺失健康检查及已禁用的 `/p/` 服务前缀；
2. **ApiPolicy 新增端点强制登记（解 B4）**：凡新增 `api/*.php` 而未在 `lib/ApiPolicy.php` 显式定级（`api_policy_defaults()` 或 `api_policy_public_allowlist()`），CI 直接红灯阻断；
3. **路由不变量防回归**：自动核验 `.htaccess`、`router.php`、`deploy/Caddyfile.platform` 中的 `/api/v1/platform`、`/plugin-admin/`、`/svc/` 规则未被破坏；
4. **跨语言双活签名互验**：PHP 签发旧密钥 ForwardAuth 头，实时调用 Python SDK 与 TypeScript SDK 验证 `[primary, prev]` 双活验签完全一致。
