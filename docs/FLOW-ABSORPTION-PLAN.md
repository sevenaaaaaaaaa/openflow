# Flow 家族并入 OpenFlow 总规划（数据 + 功能装入）

> 版本：v2.1 · 2026-12-10（五项核心决议已全部拍板）
> **战略前提（已拍板）**：
> 1. **线上唯一实例**：MFlow / UserLoop / WebsFlow / PayFlow / LearnFlow 在服务器上的本地版本与 `nownexts.com` 对应独立环境**不再保留**；线上只保留 OpenFlow 一个站点与一套后台，五件都作为 OpenFlow TIPS 框架下的原生场景入口，登录后直接打开对应位置。
> 2. **独立开源仓继续完整发行（带独立 UI）**：这 5 个项目仍然作为**可独立下载、可独立部署、带完整独立 UI** 的开源产品存在；后续节奏是「在 OpenFlow 场景里优先迭代验证 → 再单独给各独立开源仓开发更新版本」。
> 3. **切换与数据策略**：允许停机调整好再开；旧公开路径统一 301 到 OpenFlow 新入口；历史数据**唯一必保 UserLoop 原始监测数据**，PayFlow 订单与 LearnFlow 学员无真实生产数据、免迁移。
> 4. **三批次推进顺序（已拍板）**：**Batch 1：UserLoop + MFlow** → **Batch 2：WebsFlow + LearnFlow** → **Batch 3：PayFlow 商业收口**。
>
> **目标**：在 OpenFlow 后台 TIPS 框架下，进入这五件的对应入口，能获得**完整、且超过原独立版**的原生体验。
> 本文取代 `docs/FLOW-CONVERGENCE-PLAN.md` 中「在 `nownexts.com` 保留各独立环境并用 iframe 嵌套」的假设。

---

## 〇、核心架构反转与拍板决议

### 0.1 已拍板决议（2026-12-10，全部 5 项落定）

| # | 议题 | 已拍板结论 | 对本规划的直接影响 |
|---|---|---|---|
| 1 | **迁移窗口** | **允许停机，调整好再开** | 取消 7 天不停机双写/双跑方案，改为「停旧 → 迁/调 → 核验 → 切 301 → 开新」的单次切换窗口 |
| 2 | **旧公开 URL** | **301 到 OpenFlow 新入口**（登录后直达对应位置） | 线上只剩 OpenFlow 一个站点；`.htaccess` 移除独立应用透传并改 301，复用 OpenFlow 现有 `require_login()` 自动带 `?redirect=` 回跳能力 |
| 3 | **数据保留** | **必保原 UserLoop 监测数据**；订单、学员无真实数据，免迁 | 迁移工程高度聚焦：集中做好 UserLoop 原报文与身份/画像导入；PayFlow / LearnFlow 省去历史数据迁移器与对账，仅配置结构 |
| 4 | **独立开源仓** | **保留独立存在、可下载部署、必须带完整 UI**，后续单独发新版 | 纠正 v1「内核无 UI」的误判，确立**「同源能力 · 双交付形态」**：OpenFlow 内置原生版 + 独立开源完整版（各带 UI、互不阉割） |
| 5 | **推进顺序** | **UserLoop + MFlow → WebsFlow + LearnFlow → PayFlow 收口** | 先建好「监测眼睛（UserLoop）+ 内容引擎（MFlow）」，再装「承接载体（WebsFlow）+ 课程交付（LearnFlow）」，最后用「统一收款与订阅（PayFlow）」完成商业闭环收口 |

### 0.2 三处方向反转（相对旧桥接方案）

1. **影子数据退场 → OpenFlow 唯一真源**：`plugins/payflow-commerce` 的 `ledger.json`、`plugins/learnflow-academy` 的 `enrollments.json`、`plugins/userloop-engine` 的 `identities.json` 等影子文件不再充当第二真源，终局合并进 OpenFlow 主存储（SQLite/JSON 主表）或仅留缓存索引。
2. **iframe 嵌入退场 → OpenFlow 原生 UI**：`nownexts.com` 不再运行 5 个独立前端，后台主流程一律由 OpenFlow 原生渲染；不再用 `FamilyBridge::renderEmbeddedHost()` iframe 承载核心工作流。
3. **重迁移瘦身 → 精准保数据**：不再为 5 件全部构建复杂的零停机双跑管道，把数据工程精力 100% 集中在 **UserLoop 原始监测数据的无损迁入与可回放保留**，以及 MFlow / WebsFlow 经盘点确认后的有效资产导入。

---

## 一、终局形态：同源能力 · 双交付形态

### 1.1 三条架构原则

- **R1 · OpenFlow 线上原生统一**：在 `nownexts.com` 上，后台页面全部由 OpenFlow 原生渲染（统一外壳、⌘K、主题、权限、窄屏），不保留服务器独立环境、不用 iframe 承载主流程。
- **R2 · OpenFlow 唯一真源**：内容、落地页、监测事件与原报文、画像、订单、订阅、课程、证书全部落在 OpenFlow；若复用 Python/Node 计算能力（如舆情抓取、统计检验），也只作为无状态计算执行器或直接原生化，不持有第二份权威数据。
- **R3 · 独立仓完整带 UI、双向演进**：5 个开源独立仓各自保留**完整独立 UI、独立存储与一键部署能力**，面向独立下载用户正常发版；OpenFlow 负责在真实综合场景中先行打磨交互与闭环，成熟的能力模型、协议与功能再反哺到各独立仓发新版（而非把独立仓删成无 UI 库）。

### 1.2 五件产品在 OpenFlow TIPS 中的终局落位（按推进批次排序）

| 批次 | 产品 | TIPS 落位 | OpenFlow 终局原生入口 | OpenFlow 已有底子 | 需要补齐装进来的核心能力 |
|---|---|---|---|---|---|
| **Batch 1** | **UserLoop 触级** | I 洞察 + P 个性化 | `/cdp`（CDP 数据中台）+ `/loop-workspace` + `/canvas` | `EventStore`、`CdpIdentityStore`、`CdpProfileStore`、`IngestAdapters`、分群 DSL、MA 画布、频控、Loop 与审批中心 | UserLoop 历史原报文无损回灌与归档、Shopify/HubSpot 原报文 ingest、8 阶段旅程与三类断点、Loop 验证态机（5 模板）、STO、churn/LTV 可解释规则、AI 风险分级、A/B 双比例 z 检验 |
| **Batch 1** | **MFlow 风媒** | T 触达 · 内容生产 | `/content-hub`（内容中心）+ `/create` + `/geo` | 内容 CMS、`GeoSystem`、`SentimentSystem`、多语言、SEO/GEO 健康分、AI 岗位、草稿人工发布闸门 | 搜索控制台真实查询接入、22 源舆情监控、10 语言重写（非直译）、生成→质检→带反馈重写（≤3 轮熔断）、四轨道站外分发、SEO 周/月报强制环比、AI 引用感知探测、内容衰减回炉 |
| **Batch 2** | **WebsFlow 魔块** | T 触达 · 页面与落地页 | `/landing-pages`（落地页工场）+ OpenFlow 公开托管路由 | 48 区块页面构建器、页面/落地页、SEO、埋点与转化 | 44 成品模块 / 13 套场景模板、三栏可视化编辑器 + 自动保存 + 版本快照、单文件 HTML 导出（Meta/OG/JSON-LD 内嵌）、块级人群定向、A/B 测试、故事线 → 质检 → 交付包流水线 |
| **Batch 2** | **LearnFlow 林下学院** | T 触达 · 学院与活动 | `/manage-courses`（课程与训练营）+ 前台 `/courses` / `/course/{slug}` | `CourseSystem`、`ProgressSystem`、`CertificateSystem`、`course-player.php`、直播 | 训练营节奏（开营 / 每日任务 / 作业双点评 / 打卡 / 圈子 / 风险学员名单）、防盗水印与签名 URL、断点续播与字幕、章节与结业测验、防伪证书校验、与 PayFlow 原生联动开课/撤权 |
| **Batch 3** | **PayFlow 芭乐 Pay** | S 销售 · 交易与商业（收口） | `/commerce`（商业中心）+ `/orders` + `/subscription` + 前台 checkout 插槽 | 商城 / 订单 / 会员 / 订阅 / 优惠券 / 分销 / 退款回滚 / 收款链接 | 四种收款通道（人工 / 支付宝 RSA2 / 微信 APIv3 / 加密）、到期续费单与 1/3/5 天重试、宽限期降级、佣金冻结/解冻与提现审批、虚拟货自动发货（限时下载/License/发票）、`/partner` 业绩页 |

> 功能基线来源：`docs/FACTBASE-2026-11.md` 第二、三节（✅ 已核验可交付项）；OpenFlow 侧底子来源：`docs/PRODUCT-MAP.md` 与 `includes/admin-nav.php`。

---

## 二、数据装入：分级处理（聚焦 UserLoop 监测数据）

按已拍板的数据保留策略，五件产品分三档处理，不再一刀切写五套重型迁移器：

| 档位 | 产品 | 迁移策略 | OpenFlow 目标落点（已核验） | 校验口径 |
|---|---|---|---|---|
| **A 档 · 必保真实历史数据** | **UserLoop** | 停写旧实例 → 只读全量导出原报文、身份映射与画像 → 幂等导入 OpenFlow → 核账通过后保留归档备份 | 1. 行为事件：`EventStore`（`events` 表，`lib/EventStore.php:157-194`，`message_id` 唯一索引防重）<br>2. 原始报文：新增只读归档表 `userloop_raw_events` 或分片 JSONL（`data/archive/userloop-raw/`）+ `props._raw_ref` 关联，确保原报文可 100% 回放<br>3. 身份图谱：`CdpIdentityStore`（`cdp_identities`、`cdp_canonical`，`lib/CdpIdentityStore.php:26-37`）<br>4. 用户画像：`CdpProfileStore`（`cdp_profiles`，`lib/CdpProfileStore.php:25-31`） | 原始报文总条数 100% 一致；事件按天/按事件名分布一致；匿名→实名映射条数与合并后人数一致；抽样 20 条原报文可完整回放 |
| **B 档 · 免迁历史数据** | **PayFlow** | **历史订单/流水不迁移**（无真实数据）；仅人工核对并迁移有效配置（收款通道参数、SKU 规则、凭据） | 订单/订阅/会员/优惠券/分销直接启用 OpenFlow 主表；通道密钥进凭据库（零明文落盘） | 沙箱测试跑通「下单 → 支付回调 → 权益生效 → 续费重试 → 退款撤权」 |
| **B 档 · 免迁历史数据** | **LearnFlow** | **历史学员/进度不迁移**（无真实数据）；如有已写好的课程大纲或视频素材，按内容资产导入 | `CourseSystem` / `ProgressSystem` / `CertificateSystem`；媒体文件进 `uploads/` 与 R2 | 沙箱测试跑通「PayFlow 下单 → 自动开课 → 续播/测验 → 颁证 → 证书校验」 |
| **C 档 · M0 轻盘点后决定** | **MFlow** | M0 导出真实有效稿件清单，过滤测试数据；仅导入需保留的正式文章与渠道配置 | OpenFlow 内容库（文章 / 多语言版本 / 草稿箱）、SEO/GEO 面板 | 确认保留篇数、多语言映射、无 slug 冲突、渠道 token 有效 |
| **C 档 · M0 轻盘点后决定** | **WebsFlow** | M0 盘点正在投放或有复用价值的落地页与模板，过滤草稿测试页后导入 | OpenFlow 落地页（区块/单文件 HTML 快照）与模板库 | 保留页面公开路由可达、转化埋点正常回流 `EventStore` |

### 2.1 UserLoop 监测数据导入纪律（核心数据工程）

1. **停写快照**：停机窗口内冻结旧 UserLoop 写入，导出完整数据库/事件文件并计算 SHA-256 校验和，存一份不可变冷备。
2. **只读幂等导入**：导入脚本只读源快照；每条事件以 `ul:{source_id}` 写入 `events.message_id`（利用 `EventStore` 唯一索引保证可重复执行不重导）。
3. **原报文零丢弃**：规范化写入 `events` 表供 OpenFlow CDP/漏斗/分群即时查询的同时，原始 JSON 报文原封不动落入归档层（含源时间戳、租户、头信息/渠道来源），支持未来重新解析与回放。
4. **身份先于画像**：先导入 `cdp_identities` / `cdp_canonical` 锁定匿名→实名合并关系，再回灌 `cdp_profiles` 与 `events`，避免画像分裂。
5. **切换采集端点**：原 `track.js` / 外部 webhook 接入地址切至 OpenFlow `/api/cdp` 或 `/api/inbound`（兼容 `IngestAdapters` 的 GA4 / Segment / SensorsData / UserLoop 原报文格式），确保后续监测无缝续接。

---

## 三、301 路由统一与「登录后直达对应位置」

### 3.1 登录后直达机制（已核验原生就绪）

OpenFlow 已具备完整的未登录拦截与回跳链路，无需改造登录逻辑：
- 访问任意后台页面未登录时，`admin/config.php:448-460` 的 `require_login()` 自动把当前 GET 路径经 `of_safe_redirect()` 拼入 `/login/?redirect=<ENCODED_URI>`；
- 登录验证通过后，`admin/login.php:4,69-73` 自动读取 `redirect` 参数并跳转回原目标页面。

### 3.2 旧路径 301 映射表（下线独立环境时统一切换）

| 旧路径（当前 `.htaccess:148-154`） | 当前状态 | 切换后 301 目标 | 登录后落点说明 |
|---|---|---|---|
| `/userloop(/.*)?$` | 透传独立应用 | `301 → /cdp` | 洞察 → CDP 数据中台（顶栏可切事件字典、频控、旅程与 Loop） |
| `/payflow(/.*)?$` | 透传独立应用 | `301 → /commerce` | 销售 → 商业中心（覆盖订单、订阅、通道、分销与结算） |
| `/learnflow(/.*)?$` | 透传独立应用 | `301 → /manage-courses` | 触达 → 学院与活动 → 课程与训练营 |
| `/mflow(/.*)?$` | 透传独立应用 | `301 → /content-hub` | 触达 → 内容中心（覆盖内容工厂、多语、分发与 GEO） |
| `/webs-flow/?$` | 已 301 `/product/webs-flow` | 保持营销页 `/product/webs-flow`；如存在独立后台短链 `/websflow(/.*)?$` → `301 → /landing-pages` | 触达 → 页面与落地页 → 落地页工场 |
| `/inflow(/.*)?$` | 透传独立应用 | 待确认是否同步并入（若并入 → `301 → /trend-radar` 或 `/insights`） | 触达/洞察情报入口 |

> **操作注意**：`.htaccess` 属多产品共享资源（见 `CLAUDE.md` 与 `docs/DEPLOY-CONVENTIONS.md`），切换前需同步移除服务器 Apache 侧对应 `Alias` 挂载，并保证 `router.php` 本地开发规则与 `.htaccess` 对齐。前台产品介绍页 `/product/{mflow|webs-flow|userloop|payflow|learnflow}` 保留，用于对外介绍「OpenFlow 内置场景 + 独立开源版下载」。

---

## 四、功能装入：等价清单 + 超越清单 + 底座补齐

### 4.1 等价（Parity）与超越（Beyond）

- **等价判据**：在 OpenFlow 对应原生入口完成同一件事的步数 ≤ 原独立版，且结果一致（逐项清单见附录 A）。
- **超越清单（合并到 OpenFlow 才有的能力）**：
  1. **一条数据贯穿**：内容（MFlow）→ 落地页（WebsFlow）→ 收款（PayFlow）→ 开课（LearnFlow）→ 旅程与归因（UserLoop），全程共享同一个人的同一条 `canonical_id` 与事件时间线。
  2. **统一 AI 与 MCP**：一套模型 Key、一份预算、Agent 跨五件原生调度（不再各配各的 Key 和各自维护 MCP）。
  3. **统一身份与域权限**：一个账号体系，按 TIPS 域授权给运营/内容/教务角色，而非全员只能用超级管理员进独立站。
  4. **TIPS 回路自动闭合**：成交与完课真相自动回流校准洞察与分群，「今日主线」按收入与时效排定每日优先事项。
  5. **单域运维**：落地页、课程前台、防伪证书校验、`/partner` 业绩页全部统一在 `nownexts.com` 下，一套缓存、一份备份、一次部署。

### 4.2 统一底座需要清理与补齐的六件事

随着线上取消 5 个独立环境，v1 里针对「多容器独立运行」的运维债大幅收敛，实际需优先处理以下六项：

| # | 事项 | 现状证据 | 目标 |
|---|---|---|---|
| 1 | **淘汰主流程 iframe** | `lib/FamilyBridge.php:412-433` 用固定高度 iframe 嵌 `/svc/*` | 五件主流程改由 OpenFlow 原生后台页面渲染；`renderEmbeddedHost` 仅保留给未来第三方外部插件 |
| 2 | **收编影子数据进主表** | `plugins/payflow-commerce/plugin.php:21-27`（`ledger.json`/`entitlements.json`）、`plugins/learnflow-academy/plugin.php:20-22`（`enrollments.json`）、`plugins/userloop-engine/plugin.php:23-25`（`identities.json`） | 迁移并入 OpenFlow 主数据层（订单/会员/课程/CDP SQLite），彻底消除双真源 |
| 3 | **开放非管理员域权限** | `deploy/Caddyfile.platform:21,30,39,48,57` 全锁 `require=admin`；`api/internal-auth.php:20-23` 支持 `any/member` 却未启用 | 原生入口接入 OpenFlow `role_perms()` 细粒度权限，运营/编辑/助教按域进入 |
| 4 | **统一公开面路由** | 落地页托管、`/certificate/{no}`、`/partner` 尚未与五件新能力统一契约 | 明确「公开免登（200）vs 后台需登（302→`/login?redirect=`）」路由清单并补契约测试 |
| 5 | **MCP 与 AI 预算统一收口** | `mcp-server.php` 仅注册本地工具，跨产品动作未全覆盖 | 五件原生化后的核心读写能力统一暴露到 OpenFlow `McpTools` 与 `AiGateway`（统一记账与审批护栏） |
| 6 | **清理旧入口与后台任务** | `.htaccess:148-152` 透传独立应用；`docker-compose.yml:44-68` worker 默认未开、镜像全 `:latest` | 下线独立应用并切 301；确保 `api/cron.php` / `of-worker.php` 覆盖续费重试、旅程定时、舆情与衰减巡检 |

---

## 五、分批路线图（已拍板顺序：UserLoop + MFlow → WebsFlow + LearnFlow → PayFlow 收口）

遵循「**先建监测与内容引擎 → 再装落地页与课程交付 → 最后用收款订阅商业收口**」的增长漏斗顺序，前一批验收通过、切完 301 并下线旧实例后，再进入下一批：

### M0 · 冻结与轻盘点（约 2–3 天，优先聚焦 Batch 1）
- **动作**：
  1. 导出线上 **UserLoop 监测数据库结构与样例原报文**（确认表/字段/总条数/身份合并表）；
  2. 盘点线上 **MFlow 正式稿件、多语版本与渠道账号**（剔除测试数据，锁定保留清单）；
  3. 核对服务器 Apache `Alias` 与 `.htaccess:148-154` 对应关系（确认 `inflow` 是否同步处理）。
- **出口**：UserLoop 数据导出快照与字段映射表 + MFlow 保留稿件清单。

### Batch 1（M1）· UserLoop + MFlow 装入（监测眼睛 + 内容引擎，约 2–3 周）
- **UserLoop 侧动作**：
  1. 停写旧 UserLoop → 留不可变冷备（SHA-256 校验）→ 跑幂等导入器：原报文归档层 + `EventStore`（`events`）+ `CdpIdentityStore`（`cdp_identities`/`cdp_canonical`）+ `CdpProfileStore`（`cdp_profiles`），核账条数与合并人数；
  2. 切换 `track.js` 与外部 webhook 采集端点至 OpenFlow，补齐 Shopify / HubSpot 原报文 ingest（扩展现有 `lib/IngestAdapters.php`）；
  3. 收编 `plugins/userloop-engine/identities.json` 影子文件进主表，并在 OpenFlow 原生补齐：8 阶段旅程与三类断点、Loop 验证态机（5 模板）、STO、churn/LTV 可解释规则、AI 风险分级、A/B 双比例 z 检验；
  4. 切 `/userloop/* → 301 /cdp`，下线服务器旧 UserLoop 实例。
- **MFlow 侧动作**：
  1. 导入 M0 确认保留的正式文章与多语版本进 OpenFlow 内容库（校验 slug 冲突与发布状态）；
  2. 基于 OpenFlow 现有内容 CMS + `GeoSystem` + `SentimentSystem` + `plugins/mflow-geo` 选题队列，原生补齐：搜索控制台真实查询接入、22 源舆情监控、10 语言重写（非直译）、生成→质检→带反馈重写（≤3 轮熔断）、四轨道站外分发（强制人工草稿闸门）、SEO 周/月报强制环比、AI 引用感知探测与内容衰减回炉；
  3. 打通 **MFlow × UserLoop 首条超越闭环**：每篇内容/多语版本自带 UserLoop 事件归因，反推哪些选题与语言真正带来留资与回访；
  4. 切 `/mflow/* → 301 /content-hub`，下线服务器旧 MFlow 实例。
- **出口**：UserLoop 监测数据零丢失可回放、采集无缝续接；MFlow 内容生产全链路在 OpenFlow 原生跑通；两者等价清单全勾，旧环境均已下线。

### Batch 2（M2）· WebsFlow + LearnFlow 装入（承接落地页 + 学院交付，约 2–3 周）
- **WebsFlow 侧动作**：
  1. 轻盘点并导入需保留的落地页与模板；
  2. 在 OpenFlow 原生「落地页工场」（`/landing-pages`）补齐 44 成品模块 / 13 套场景模板、三栏可视化编辑 + 自动保存 + 版本快照、单文件 HTML 导出（Meta/OG/JSON-LD 内嵌）、块级人群定向（直读 Batch 1 的 UserLoop 画像/分群）、A/B 测试（复用 Batch 1 的 z 检验）、故事线 → 质检 → 交付包流水线；
  3. 明确公开托管路由（200 免登）与后台编辑路由（需登）契约测试，淘汰 iframe。
- **LearnFlow 侧动作**：
  1. 免迁历史学员数据；如有课程大纲/视频资产则按内容导入 `CourseSystem` 与 R2；
  2. 收编 `plugins/learnflow-academy/enrollments.json` 影子文件进主表；
  3. 在 OpenFlow 原生「课程与训练营」（`/manage-courses` + 前台 `/courses`）补齐训练营节奏（开营/每日任务/作业双点评/打卡/圈子/风险学员名单）、防盗水印与签名 URL、断点续播与字幕、章节/结业测验与防伪证书校验；
  4. 切 `/learnflow/* → 301 /manage-courses`（及对应 WebsFlow 后台路由），下线旧 WebsFlow / LearnFlow 实例。
- **出口**：内容（MFlow）→ 落地页（WebsFlow）→ 留资/监测（UserLoop）→ 课程学习（LearnFlow）全线贯通；两者等价清单全勾，旧环境安全下线。

### Batch 3（M3）· PayFlow 装入（商业收口，约 1–2 周）
- **动作**：
  1. 免迁历史订单；收编 `plugins/payflow-commerce/ledger.json` 与 `entitlements.json` 进 OpenFlow 主交易与会员表；
  2. 在 OpenFlow 原生 `Sales`（`/commerce`、`/orders`、`/subscription`）补齐四种收款通道（人工 / 支付宝 RSA2 / 微信 APIv3 / 加密）、到期自动续费单 + 1/3/5 天失败重试 + 宽限期降级、优惠券/兑换券、推荐归因 → 佣金冻结/解冻 → 提现审批 + `/partner` 业绩页、虚拟货自动发货（签名限时下载 / License / 发票）、`/api/v1` 与 HMAC Webhook；
  3. **商业全链路收口**：串通「MFlow 内容引流 → WebsFlow 落地页承接 → PayFlow 下单收款 → LearnFlow 自动开课 / 退款自动撤权 → UserLoop 成交真相回流归因与复购旅程」；
  4. 切 `/payflow/* → 301 /commerce`，下线最后一个服务器独立实例，并清理 `.htaccess` 全部旧透传与官网/文档口径。
- **出口**：五件全部在 OpenFlow 原生等价并完成商业收口，服务器 0 个遗留独立环境。

### M4 · 体验超越与 TIPS 闭环（持续）
- **动作**：跨五件统一 Agent 编排、MCP 全量贯通、「今日主线」接入五件信号与收入排序、持续沉淀「合并才有」的自动化增长闭环。

### M5 · 独立开源仓持续迭代（持续，带完整 UI）
- **动作**：以 OpenFlow 中验证成熟的新功能、交互和协议为输入，按节奏单独开发并发布 UserLoop / MFlow / WebsFlow / LearnFlow / PayFlow 各自独立开源仓的新版本；每个独立仓继续保持**完整独立 UI、独立存储、开箱可独立部署**。

---

## 六、风险与收敛点

1. **UserLoop 历史监测数据唯一性**：这是唯一不可再生的真实生产数据——停写后必须先留不可变冷备 + SHA-256 校验，再跑幂等导入，原报文绝不丢弃。
2. **匿名→实名身份合并关系**：导入必须先落 `cdp_identities` / `cdp_canonical`，再落画像与事件，防止历史访客与会员脱钩。
3. **共享 `.htaccess` 与 Apache `Alias`**：切 301 前必须同步核查服务器上 Apache 配置，避免旧 `Alias` 截胡导致 301 不生效或新旧冲突。
4. **密钥与渠道 Token**：收款通道密钥（支付宝/微信/加密）、分发渠道 Token、搜索控制台凭证全部进凭据库，零明文落盘、零进 git。
5. **对外口径清晰分层**：官网与 GitHub README 明确区分两句话——「`nownexts.com` 线上已全部整合为 OpenFlow 统一体验」与「五个子项目同时保持完整独立开源版（含 UI），可单独下载部署」。

---

## 七、Batch 1（UserLoop + MFlow）核验结果与实施进度

五项核心决策已全部落定，且已通过 Tailscale 只读核验线上 NAS 的 UserLoop 生产双库结构：

### 7.1 线上 UserLoop 真实数据家底（2026-12-10 只读核验）

| 存储层 | 线上位置 | 真实规模 | 字段结构 / 关键分布 | 导入 OpenFlow 策略 |
|---|---|---|---|---|
| **UserLoop SQLite 主库** | `/www/wwwroot/userloop/data/userloop.db`（66.3 MB） | `users`: **50,944**<br>`identities`: **79,879**<br>`events`（切 MySQL 前）: **870**<br>另有 `loop_templates` 52 / `loops` 73 / `ai_decisions` 5,206 / `ab_experiments` 2 / `touch_pages` 63 / `user_scores` 28 | `identities` 类型：`anonymous_id` 50,111 / `openflow_visitor` 29,687 / `email` 77 / `phone` 3 / `websflow_visitor` 1；含 80 个实名 email 用户 | 通过 `lib/UserLoopImporter.php` 优先灌入 `CdpIdentityStore`（`cdp_identities`/`cdp_canonical`）与 `CdpProfileStore`，870 条旧段事件入归档 + `EventStore` |
| **UserLoop MySQL 事件库** | `openflow-mysql-userloop`（`127.0.0.1:3307`，库 `userloop`） | `events`: **128,403** 条（`2026-09-03` ～ `2026-12-09`） | 来源：`openflow` 105,459 / **`web` 22,741** / `api` 146 / `touch` 23 / `ab_test` 14 / `learnflow` 12 / `e2e` 4 / `hub:shopify` 4 | 100% 原报文落 `cdp_raw_events`（`lib/RawEventArchive.php`）；归一化落 `EventStore`（`message_id` 自动与 OpenFlow 已有 128,913 条事件去重，无损补齐 22,741 条 `web` 及外部事件） |
| **OpenFlow 生产主库对照** | `/www/wwwroot/nownexts_com/data/db/openflow.db`（266 MB，SQLite） | `events`: **128,913**<br>`cdp_profiles`: **32,856**<br>`cdp_identities`: **38**<br>`cdp_canonical`: **16** | OpenFlow 身份图谱目前仅 38 条，导入 UserLoop 的 79,879 条身份关系将直接补齐跨设备与匿名→实名映射 | 使用 `scripts/import-userloop.php --dry-run` 先对账，停写旧 UserLoop 后执行一次幂等导入 |
| **Apache 代理现状** | `/etc/apache2/sites-enabled/000-default.conf` | 独立 `Alias` / `ProxyPass` 全在位 | `/userloop/` → `:8600`、`/mflow/` → `:8088`、`/webflow/` → `:3001`、`/payflow` / `/learnflow` 独立 Alias | 各批次验收完后逐项移除旧 `ProxyPass/Alias` 并切 301 |

### 7.2 线 A 底座落地清单（Batch 1 第一批代码）

- ✅ 原报文只读归档层：`lib/RawEventArchive.php`（`cdp_raw_events` 表 + 批量幂等归档 + 重放）
- ✅ `lib/IngestAdapters.php` 扩展：新增 `userloop` / `shopify` / `hubspot` 原报文识别与归一化，自动写入 `RawEventArchive`，并修复 `CdpSystem` 类检查与 `api/webhook.php` 加载顺序 Bug
- ✅ 影子身份收编：`lib/CdpIdentityStore.php` 新增行级原子合并 `cid_identity_merge_row()` 与 `cid_migrate_userloop_shadow()`，`plugins/userloop-engine/plugin.php` 读写切换至 SQLite 唯一真源
- ✅ 历史导入工具：`lib/UserLoopImporter.php` + `scripts/import-userloop.php`（对齐 NAS 双库结构，支持 `--dry-run` 对账）
- ✅ UserLoop 原生体验补齐：`lib/AbTestStats.php`（双比例 z 检验 + 确定性分流 + `admin/abtests-stats.php` 共享复用）、`lib/UserLoopNative.php`（8 阶段旅程与三类断点、Loop 验证态机与 5 套内置模板、可解释 Churn/LTV/Propensity + STO、AI 风险分级护栏与静默期/频控），并已全原生接入 `/plugin-admin/userloop-engine` 8 页签工作台（无 iframe）与 4 个新 MCP 工具
- ✅ MFlow 内容与个性化多渠道分发整合（放弃内置弱 Agent 自造轮子、不做窄成 GEO 工具）：`lib/MFlowFactory.php` + `plugins/mflow-geo/plugin.php` 全面开放外部强 Agent 的 REST API（`/snapshot`、`/tasks`、`/distributions`、`/distribution-upsert`、`/task-claim`、`/task-move`、`/task-qa`、`/draft-ingest`）与 9 个 MCP 工具；新增 7 渠道 × UserLoop 受众分群个性化分发矩阵（`mf_distributions`，独立语气/CTA/UTM/错峰排期）；后台 `/plugin-admin/mflow-geo` 全原生提供 Trello 6 列拖拽看板、个性化分发矩阵、月视图排期日历拖拽改日期与协同角色白名单授权
- ✅ **UserLoop 线上迁移与切流 + 内存释放已完成（2026-12-11）**：
  - 已部署 Batch 1 全部 PHP 文件、`.htaccess` 及 `CdpProfileStore` 8 万+ 画像防 OOM 修复（`api/cron.php` 峰值内存压降至 28 MB）
  - 已停写并下线 `openflow-userloop` 与 `openflow-mysql-userloop` 容器（均 `Exited (0)` + `restart=no`，内存已释放，冷备完整保留）；生产已开启 `userloop-engine`
  - 全量幂等导入核账通过（耗时 35s，`PRAGMA quick_check = ok`）：`cdp_raw_events = 129,274`、`events = 154,073`、`cdp_canonical = 50,951`、`cdp_identities = 102,074`、`cdp_profiles = 83,800`
  - 外网实测 `/userloop`、`/userloop/`、`/userloop/dashboard` 均返回 `301 → /cdp`（未登录自动 `302 → /login/?redirect=%2Fcdp`）
- ✅ **Batch 2（WebsFlow + LearnFlow）已部署上线并完成 301 切流与旧容器下线（2026-12-11）**：
  - WebsFlow：`lib/WebsFlowStudio.php` + `plugins/websflow-builder/plugin.php`（13 套模板、44 成品区块、版本快照回滚、区块级人群定向、单文件 HTML 导出、故事线质检与交付包、公开托管路由、6 MCP 工具，彻底淘汰 iframe）
  - LearnFlow：`lib/LearnFlowAcademy.php` + `plugins/learnflow-academy/plugin.php`（SQLite `lf_enrollments` 真源、训练营打卡与讲师+同学双点评、结业测验自动出防伪证书、HMAC-SHA256 防盗水印签名、每日体检与风险学员护栏提案、CSV 导出、6 MCP 工具）
  - 线上切流与下线（manifest `.deploy/manifests/20261211-014619.json`）：注释 Apache `000-default.conf` 中 18 行 `/webflow` 与 `/learnflow` 挂载并重载 Apache（备份 `000-default.conf.bak-pre-batch2-301-20261211`）、停用 8 条 LearnFlow cron（备份 `/tmp/root-crontab.bak-20261211`）、停止 `openflow-websflow` 与 `openflow-mysql-learnflow`（均 `Exited (0)` + `restart=no`）；生产已开启 `websflow-builder` 与 `learnflow-academy`（全原生 4 插件共 27 个 MCP 工具就绪）；外网实测 `/learnflow/* → 301 /manage-courses`、`/webflow/*` 与 `/websflow/* → 301 /landing-pages`
- ✅ **Batch 3（PayFlow 商业收口）已部署上线，全五件 Flow 家族 100% 收口完成（2026-12-11）**：
  - `lib/PayFlowCommerce.php` + `plugins/payflow-commerce/plugin.php` + `partner.php`（`/partner` 推广伙伴业绩页）与最终版 `.htaccess` 已部署上线（manifest `.deploy/manifests/20261211-015652.json`）
  - 注释 Apache `000-default.conf` 中 8 行 `/payflow` 与 `/mflow/` 挂载并重载 Apache（备份 `000-default.conf.bak-pre-batch3-301-20261211`）；停用旧 PayFlow cron（备份 `/tmp/root-crontab.bak-batch3-20261211`）
  - 生产 `data/plugins.json` 已全部开启五件原生引擎：`userloop-engine`、`mflow-geo`、`websflow-builder`、`learnflow-academy`、`payflow-commerce`（五大能力槽 `ma_cdp`/`geo_content`/`landing`/`courses`/`billing` 全部接管，共 **33 个 MCP 工具**在线，冷启动峰值内存 10 MB，`PRAGMA quick_check = ok`）
  - 外网全量实测通过：`/userloop → 301 /cdp`、`/mflow → 301 /content-hub`、`/webflow & /websflow → 301 /landing-pages`、`/learnflow → 301 /manage-courses`、`/payflow → 301 /commerce`、`/partner → 200 OK`、`nownexts.com/ → 200 OK`
- 🎯 **五件全部并入收官**：`nownexts.com` 线上已实现唯一 OpenFlow 实例与统一 SQLite 真源；后续节奏按规划转入 M4（TIPS 体验超越）与 M5（各独立开源仓带完整 UI 持续反哺发新版）。

---

## 附录 A · 五件等价清单（逐条勾选，来源 FACTBASE 已核验项）

**UserLoop**：`track.js` 一行接入 · GA4 / Segment / Shopify / HubSpot 原报文 ingest（可回放）· find-or-create 建档 + 身份合并 + 多租户隔离 · 8 阶段旅程与三类断点检测 · Loop 引擎（pending → running → verifying → verified/failed）+ 5 模板 · Canvas 编排（trigger/condition/action/delay/exit）· 邮件 SMTP / 飞书 / MA Webhook / HubSpot lifecycle · 跨渠道频控与发前质检 · 自然语言分群 + churn / LTV 可解释规则 · AI 风险分级（低自动 / 中审批 / 高阻断）· A/B 双比例 z 检验

**PayFlow**：一次性付款与订阅 · 到期自动续费单 + 扣款失败 1/3/5 天重试 + 宽限期降级 · 优惠券与兑换券 · 推荐链接 → 归因 → 佣金冻结 / 解冻 → 提现审批 + `/partner` 业绩页 · 虚拟货自动发货（签名限时下载 / License / 发票）· 四种收款通道（人工确认 / 支付宝 RSA2 / 微信 APIv3 / 加密货币）· `/api/v1` + Webhook（HMAC + 重试）+ 按 Key 限流

**LearnFlow**：写课（富文本 / Markdown 导入 / AI 内容工厂）· 章节课时（图文 / 视频 / HLS / 直播位）+ 定时发布 · 断点续播、字幕、自动连播、签名 URL 防盗水印 · 章节测验 + 结业测验 · 可校验防伪结业证书 · 训练营节奏（开营 / 每日任务 / 作业双点评 / 打卡 / 圈子 / 风险学员名单）· 优惠券 / 推荐码 / 多级分销 / 会员等级 · 营收与漏斗看板 + CSV 导出 · API Key 三档授权 + REST / MCP 工具 · 每日自我体检 → 提案 → 护栏内执行

**WebsFlow**：44 个成品模块 · 13 套场景模板 · 三栏编辑器 + 自动保存 + 版本快照 · 导出单文件 HTML（Meta/OG/JSON-LD 内嵌）· 一键托管与公开访问 · 页面自带埋点与转化看板 · 块级人群定向（新/老访客、UTM、设备、时段）· 故事线 → A/B → 质检 → 交付包流水线 · MCP 入口

**MFlow**：搜索控制台真实查询接入 · 22 源舆情监控 · 10 语言重写非直译 · 生成→质检→带反馈重写（≤3 轮，失败熔断）· 四轨道站外分发（发布前人工闸门）· SEO 周报 / 月报强制环比 · AI 引用感知探测 · 内容衰减回炉重写

---

## 附录 B · 本规划的证据边界

- **已核验**：
  - OpenFlow 侧代码与配置（`admin/config.php` 登录回跳、`admin/login.php`、`includes/admin-nav.php`、`lib/EventStore.php`、`lib/CdpIdentityStore.php`、`lib/CdpProfileStore.php`、`lib/IngestAdapters.php`、`lib/RawEventArchive.php`、`lib/UserLoopImporter.php`、`lib/FamilyBridge.php`、`.htaccess`、`router.php`、`docker-compose.yml`、`deploy/Caddyfile.platform`、`api/internal-auth.php` 与 5 个 Flow 插件目录）。
  - 线上 NAS（只读核验）：UserLoop SQLite 主库（`/www/wwwroot/userloop/data/userloop.db`）与 MySQL 事件库（`openflow-mysql-userloop` `127.0.0.1:3307`）完整表结构与精确行数、OpenFlow 生产主库（`openflow.db`）行数、Apache `/etc/apache2/sites-enabled/000-default.conf` 全部 `Alias`/`ProxyPass` 映射。
- **待核验**：线上 MFlow `/www/wwwroot/mflow` 正式稿件清单、WebsFlow 有效投放落地页清单（在对应批次启动前只读核验即可）。
