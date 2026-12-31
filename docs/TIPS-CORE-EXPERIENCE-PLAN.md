# TIPS 核心体验复盘与迭代规划（v5）

> 日期：2026-12-30 · 状态：**只读调研 + 规划，未改动任何业务代码，未提交、未部署**
> 方法：11 个只读调研子任务（MFlow / inFlow / UserLoop / 跨引擎 / 内容矩阵 / Sales 侧 / chat 入口 /
> 流程形态 / 内容对象 / 入门路径 / 术语负担）+ 主线程逐条抽查核验；事实结论均带 `path:line` 证据。

> **v4 修订说明（按 2026-12-30 第三轮「继续理解」的结果）**
> 1. **撤回「给画布 Flow 补 `trigger` 字段让它能跑」这条建议**——那不是缺一个字段，是两种东西被塞进了同一个容器
>    （详见 2.6）。硬补只会把假流程变成**第四种真流程**，让用户更困惑。
> 2. 新增四块理解：**流程形态盘点（2.6）**、**内容对象与统一引用（2.7）**、**新人第一分钟与术语负担（2.8）**、
>    **小助手的三个具体问题（2.9）**。
> 3. 「一句话建流程」的落点统一到**已经真能跑的自动化形态**；画布的定位改为**编排 + 一次性执行**，
>    不再假装它是自动流程。
> 4. 硬约束不变：不跳出 OpenFlow 框架、不彻底改变现有交互与 TIPS/Agent 模式、减法是降门槛不是删功能。

> **v5 修订说明（2026-12-30 拍板确认，8 项全部确认，第一期无阻塞决策）**
> 1. **先修数字再谈体验**：确认接受——第一期先让触达 / 洞察 / 闸门不再报假成功，
>    触达数与洞察数短期变小是预期结果，不是退步。
> 2. **画布保存的东西**：改称**「编排记录」**并写明**不会自动运行**；
>    要把编排记录变成自动化，必须走**正式确认 + 可管理入口**（默认停用、确认后落库、
>    落库后可在列表查看 / 启停 / 删除），**不允许草率上线**。
> 3. **内容对象引用约定**：采用 CPT 的 **\`(type,id)\`** 复合键范式。
> 4. **事件命名**：**只加别名映射、不重命名**，避免不断引入不确定因素。

---

## 0. 硬约束（不变）

- **不跳出 OpenFlow 框架**：不新建独立产品 / 前端 / 站点 / 账号体系；不引入需要用户重新学习的新对象。
  所有改动落在现有壳层与统一组件内（`admin_page_head` / `admin_tab_nav` / `empty_state` / `admin_help` /
  抽屉 / IntentCanvas / 统一拍板台）。
- **不改现有交互与 TIPS / Agent 模式**：四力结构、五个顶级入口、地址、权限键、IntentCanvas 画布、拍板台机制全部不动。
- **减法 = 降门槛，不是删功能**：不删功能、不删入口、不改地址；做主次分明、数据同源、阅读减负、术语统一。
- **不新建重能力**：视频转码 / 剪辑 / AI 生成这类重能力不自己造，走外部引擎与本地 Agent。
- **不造第四种流程**（v4 新增）：已有 7 种流程形态，不再新增；要"能跑的流程"就落到已经能跑的那一种。

---

## 1. 一页结论

**现状诊断**：各引擎按「功能域」建成，环节之间用**字段**相连而不是**流程**相连；
最关键的一环——**效果回流**——几乎没有写入方。

**本轮最重要的三条理解**：

1. **「流程」这个词今天指 7 种东西，只有 3 种真能跑**；动作库有 5 套且互不通用；形态之间没有任何转换。
   你要的「一句话建一个能跑的流程」，落点应该统一到**已经真能跑的自动化形态**（后台小助手已经在做），
   而不是去修画布那条只存不跑的路径。
2. **内容矩阵的门槛不在 MFlow，在对象层**：13 种内容对象没有统一引用，6 组是"两套存储"，
   完成态回写与分发链路**只认文章**。任务卡缺 `content_type` 只是表象。
3. **降门槛的第一刀是"少问用户、少让用户选"**：同一件事（发一封欢迎邮件）今天有 **6 条路径**、
   交付物分三类、默认启停还不一样；术语基本没有解释；新人进 Studio 看到的是"今日主线已清零"。

**排期**：三期，约 22–28 人日，全部在现有框架内。**开工状态**：8 项待拍板已全部确认（见 §7），第一期无阻塞决策。

| 期 | 目标 | 关键结果 |
|---|---|---|
| 一 | 让数字是真的 + 统一"建流程"落点 + 修小助手 + 修死链与续跑 | 触达/洞察/闸门不报假成功；一句话建的流程真能跑；两套日历共用一套拖拽；PayFlow 成交进账本 |
| 二 | 接闭环 + 内容对象统一引用 | 任务卡能承载视频/脚本/幻灯片/课程；知识库进写作链路；结果回到洞察 |
| 三 | Agent 建流程做深 + 个性化真差异 | chat → 分析 → 可运行流程 → 线上/本地深化全程不断；个性化有对照结论 |

---

## 2. 复盘

### 2.1 MFlow：内容矩阵（多形态 × 多生产方式）

**内容形态现状**：文章 / 页面 / 专题 / 下载 / 课程 / 自定义类型 / **口播脚本 / 幻灯片 deck** 真实可用；
播客只有元数据壳；**视频站内零生产**（无 `lib/*Video*` / `admin/*video*` / `api/*video*`），
只以四种寄生形式存在（上传素材、播客 `type=video`、课程课时 URL、外部直播 HLS）；
视频号/抖音/B站的适配器**只生成文字文案**（`lib/PublishAdapters.php:60-62`）。

**生产方式 9 种**：人工写 · 创作台 AI（专栏/口播脚本/幻灯片）· 编辑器内 AI · AI 岗位 AgentPost（只存草稿）·
外部 Agent / MCP（MFlow 17 个 MCP + 8 个 REST，强制人工发布闸门）· 导入（只落文章草稿）·
**ConFlow 导入再生成** · 模板/种子 · 5 路选题信号。

**知识库真相**：语义检索与引用上下文都有（`lib/KnowledgeSystem.php:104,198,234`），但真实引用只有 4 处
（后台小助手、前台站点 Agent、GEO 生成、Provisioner）；文章编辑器 AI、创作台、一键复用**都不引用**；
MCP 工具表里**没有 knowledge 工具**。

**任务卡的载体缺口**：`mf_tasks` 没有 `content_type`，只有 `article_id`；状态推进只回写文章；
分发渠道固定 7 个文字平台；多语言扇出只产文章。

### 2.2 inFlow（CDP / 洞察）

- 本地 `CdpInsight::generate` **只写缓存**，不写 `insights` 表 → 本地数据产不出洞察卡（`lib/CdpInsight.php:53-105`）。
- promote 只建 MFlow 选题 + 验证项，**UI 没有 `create_action`**（`lib/InFlowWorkspace.php:245-252`）。
- 验证到期**无自动结算**；ProDeck digest **读错路径**（读 `data/inflow/`，实际写 `data/plugins/insight-flow/`）。
- **分群三套并存**：`data/cdp/segments.json`、`data/segments.json`、NL 圈人实时算不落库。
- 事件字典校验只挂 `/api/track.php`，前端 SDK 走的 `/api/cdp.php` 无校验。

### 2.3 UserLoop（个性化触达）

- **唯一真自转的闭环**：Growth Loop（洞察 → 建 Loop → 逐人执行 → 到期回验 → 有效自动放量，15 分钟心跳）。
- **四个失真**：投递恒返回 `delivered=true`（SMTP 未配只落 outbox）；`notify` 只发一条管理员通知却把全体计为已触达；
  无打开/点击采集；护栏（频控 / 抑制名单 / AutonomyGuard）**没接这条路径**（能力存在，接在旧路径上）。
- 个性化只是 `{name}/{email}/{tag}` 模板替换；`AiPersonalize` 默认关闭且无前台调用；`DynamicContent` 无前台加载器。
- 旧审批页批准只改状态，统一拍板台批准才执行。

### 2.4 销售侧：EcoFlow / PayFlow / LearnFlow / CRM

**已经通的**：Offer → 收银 → 自动履约全链路（权益、虚拟货、佣金冻结、课程开课、退款对称撤权）、
11 张 `pf_*` 表、三种支付通道、异常扫描、订阅 1/3/5 天重试、提现人工审批、
LearnFlow 成交自动开课 / 退款自动撤权、CRM 报价单 → `/pay` → 交付跟踪。

**断点**：

| 断点 | 说明 |
|---|---|
| **成交不进真相账本（最严重）** | PayFlow 订单只发 EventBus，不调 `flow_handle('purchase')`；只有旧 `ShopSystem` 与 CRM `won` 会写 CDP LTV 与 `conversions.json` |
| 订单两套 | `pf_orders` 与 `shop/orders.json` 并存，报价单走后者、不进履约、没有权益 |
| 佣金两套 | `/commission` 与 `pf_commissions` 并存 |
| 学习进度两源 | `courses/progress.json` 与 `lf_enrollments.progress` 不同源 |
| 交付缺口 | 实体商品只标 `pending_shipment`，无发货流程；测验 / 打卡没有后台入口 |
| 退款与订阅联动 | 未找到证据 |

### 2.5 跨引擎：闭环到底转不转

| 链路 | 状态 |
|---|---|
| inFlow 洞察 → MFlow 选题 | 半接通（仅外部洞察，需人工 promote / MCP） |
| inFlow 分群 → UserLoop 人群 | 已接通 |
| MFlow 内容 → WebsFlow / UserLoop 素材 | 未接 |
| MFlow 分发 → 人群 | 未接（`audience_segment` 是自由文本） |
| UserLoop 触达效果 → inFlow | 半接通（只写本地 store） |
| **PayFlow 成交 → CDP LTV / 真相账本** | **未接** |
| 产物 → 拍板台 → 执行 | 已接通（含 canvas_gate 续跑） |

### 2.6 「流程」这个词：7 种形态，只有 3 种真能跑（v4 新增）

| 形态 | 存储 | 能不能跑 | 动作数 |
|---|---|---|---|
| 自动化流程 | `data/automation.json` | ✅ 真跑，cron 续跑 delay | 15 |
| 画布流程（手工画的） | `data/canvas-flows.json` | ✅ 真跑，有审批闸门续跑 | 15 |
| Growth Loop | `ul_growth_loops` | ✅ 真跑，15 分钟心跳 | **4** |
| 旧 UserLoop 验证态机 | `ul_loops` | ❌ 只核验不执行，5 个固定模板 | 0 |
| Loop 工作台 / LoopLifecycle | `loops/registry.json` | ❌ 只存定义，页面自己写着 `NO EXECUTOR` | — |
| Flow 家族 / FlowPack | `contracts/flows/*.json` | ❌ 产品包契约，不是用户流程 | — |
| Skill workflow | `skills/index.json` | ❌ 执行只返回 `status=defined` | — |

**没有统一动作库**：自动化 15 种、画布 15 种、Growth Loop 4 种、ActionExecutor 7 种、Copilot 白名单 12 种。
企微 / 公众号 / 站内信 / 积分 / 发布内容**只有自动化能做**；A/B 分流 / 审批闸门 / Offer 履约 / MFlow 入队 /
裂变邀请**只有画布能做**。形态之间**没有任何转换**，只有一条暗道：画布的 `userloop_email/wechat` 节点
会直接往 `automation.json` 追加一条停用流程（`lib/IntentCanvas.php:651,676`）。

**事件命名不统一**：注册同时存在 `user_register` / `member_register` / `register` / `user_registered` 四个名字；
购买有 `purchase` / `course_buy`；订阅有 `subscribe` / `newsletter_subscribed`。
界面暴露的触发器是自动化 15 个、画布 3 个、Copilot 24 个。

**画布存出来的东西为什么跑不了（四层缺口）**：

1. trigger 节点没有 `trigger` 字段，`canvas_trigger` 要求相等 → 永不匹配（`lib/IntentCanvas.php:795`、`lib/CanvasSystem.php:388`）。
2. 节点参数放在嵌套 `config`，CanvasSystem 读的是顶层 `subject/content/tag/stage` → 读不到。
3. `publish_content` 在 `canvas_walk` 里没有分支（14 个节点里 4 个用它）；`trigger` 当动作类型是空转（2 个用它）。
4. Loop 分支没有执行器。

**但真正的原因是语义错配**：CanvasSystem 的每个动作都是「对某个客户做动作」（读 `$context['email']`），
而意图画布的 14 个节点是「管理员现在做一件事」。把后者存进前者，本身就是两种东西——
**14 个节点里没有一个能正确执行**，补字段救不了。

**顺带一个真 bug**：画布的 `delay` 写 `flow_id='canvas'` 进自动化队列，cron 去 `automation.json` 找同 id 找不到，
只记一句"流程不存在"——**画布流程的延时永远续不上**（`lib/CanvasSystem.php:368`、`lib/AutomationSystem.php:554`）。

### 2.7 内容对象：13 种，没有统一引用，6 组是"两套"（v4 新增）

- **id 形态各异**：`article_` / `lp_` / `wfp_` / `deck_` / `script_` / `dl_` / `pod_` / `course_` / `cpt_` / `da_` / `live_` / `topic_` / `mdl_`。
- **两套甚至三套**：落地页三套（`builder-pages.json` / `wf_pages` / 旧 `landing-pages.json`）、模块两套
  （`block-types.json` / `page-modules.json`）、幻灯片两套（`slide-decks` / ProDeck `rh_projects`）、
  专题两套（`topics.json` / `geo/topics.json`）、**"脚本"最危险——口播脚本与全站埋点脚本共用 `data/scripts.json`**。
- **统一层全是只读投影**：`UnifiedObjects` 9 类（内容只覆盖 Asset 的 5 个子类，下载声明了但查询没实现）、
  `ObjectGraph` 只管人、`UnifiedCatalog` 只管商品、`DomainContract` 不含内容类型。
  抽屉支持 11 类，**不含文章 / deck / 下载 / 课程 / 播客 / 脚本**。
- **没有通用解析器**：只有 `get_article` / `course_find` / `cpt_entry` / `live_room` / `wf_get_page` 可复用；
  deck、下载、播客、脚本、专题、模块、素材**连解析函数都没有**。
- **完成态回写只对文章**；**分发链路也只认文章**（`admin/publish.php` 只列已发布文章，
  适配器固定拼 `/article/{slug}`，无按类型分支）。
- ConFlow 明明把 `deck_id` 放进了事件载荷，任务表却不存（`plugins/conflow-bridge/plugin.php:96-119`）。
- 现成的两种范式可以复用：抽屉的 `kind+id`、CPT 的 `(type,id)`。

### 2.8 新人第一分钟与术语负担（v4 新增）

- 登录后进 `/onboarding`，但**没有人群包时没有"5 分钟首胜"步骤**（只在邀请开通时写入人群包）；
  进 Studio 后 KPI 全 0、今日主线写着"🎉 今日主线已清零，无紧急阻塞项"——**新人看到的是"没事可做"**。
- **"发一封欢迎邮件"今天有 6 条路径**：画布快捷意图、Loop 中心一句话建 Loop、自动化模板（默认停用）、
  手工新建流程、小助手（默认启用、需 AI）、人群包步骤。交付物分三类，默认启停不一样。
- **术语基本没人解释**：TIPS、Flow、Loop、画布、意图、Offer、闸门、回炉、衰减、洞察卡、任务卡、选题信号——
  要么只在 `title` 悬浮里，要么只在代码注释里。`admin_help()` 全后台只有 6 个文件在用，
  `admin_page_head()` 12/221 页；帮助中心数据文件不存在；`docs/guides/first-run.md` 后台零引用。
- **同名不同物**：Loop 4 种、Flow 5 种、Campaign 多种、轨道 2 种；**同物不同名 10 组**
  （/flow、/dashboard、/command、/action-approvals、/canvas、/campaigns、分群、Offer、/automation、mflow）。
- 概念数量粗算：内容 7–8 个、洞察 6–7 个、触达 9–10 个、成交 6–7 个。
- `docs/NAMING.md` 只管 12 个产品名，业务概念没有命名真源，后台无任何引用。
- 空态 CTA 指向已标为"历史兼容"的 `/page-builder`。

### 2.9 小助手（无门槛入口）的三个具体问题（v4 新增）

1. **数据问答是死的**：`copilot_quick_data` 的结果拼到 `systemPrompt` 上，但 `AiCenter::chat()` 在它之前已经调用完
   ——算出来的数据根本没进模型（`api/assistant.php` 中调用顺序）。
2. **建流程没有确认**：只要一句话里同时含"欢迎"和"邮件"，`copilot_parse_flow` 就直接建一条**已启用**的流程；
   用户问"怎么发欢迎邮件？"也会被建一条。
3. **跳转按钮指向旧地址**：返回 `admin/articles.php` 这类原始路径，绕过了前三期统一的 canonical 入口；
   其中 **`admin/wechat.php` 根本不存在**，点了是 404。

### 2.10 八条共同病根

1. **「流程」有 7 种、动作库 5 套、无转换**——用户想建"一个流程"时无处下手。
2. **画布存的是假流程**（语义错配，不是缺字段）。
3. **内容矩阵只有一种载体**：13 种对象无统一引用，完成态与分发只认文章。
4. **知识库不在写作链路上**：有能力，没接线。
5. **环节之间用字段相连**：`audience_segment` 文本、`metrics_json` 无人写、`mf_multilang_jobs` 无人读、`of_campaign_bind` 无人调。
6. **效果回流缺失**：分发效果、触达打开点击、验证到期结算、PayFlow 成交都没有写入方。
7. **门槛来自"让用户选"**：同一件事 6 条路径，每条都要用户先懂 Flow / Loop / 画布的区别。
8. **核心资产默认关闭 / 路径写错**：`mflow-geo` 默认关、digest 读错路径、成交不进账本、画布 delay 续不上。

> **诚实边界**：本地开发库各表**全为 0 行**（与 `docs/TASKS.md` 一致），线上 `data/plugins.json` 不在仓库内。
> 线上真实使用率与插件启用状态列为第一期第 0 步（线上只读确认）。

---

## 3. 核心体验定义（在现有框架内）

### 3.0 统一入口范式：**无门槛 chat → Agent 帮你分析并创建流程 → 线上轻操作 / 本地 MCP 做深**

```text
  一句话（无门槛，不需要先懂概念、不需要先选模块）
        ↓
  Agent 分析：这件事该做成什么形态、拆成哪几步、需要哪些现有能力
        ↓
  创建一个**真能跑**的流程（落点统一到已能跑的自动化形态），不是一份说明文字
        ↓
  线上：预览、审批、状态、验收        本地：MCP 深度创作、批量、跨表分析
```

| 承诺 | 含义 | 现状 |
|---|---|---|
| 入口无门槛 | 后台小助手一句话就能开始 | ✅ 已有（但有三个问题，见 2.9） |
| Agent 真编排 | 解析靠 AI + 白名单 | 小助手 ✅（LLM + 模板回退）；画布 ❌（纯关键词） |
| 建出来能跑 | 落点统一到已经能跑的形态 | 小助手 ✅（AutomationSystem）；画布 ❌（语义错配）；Loop ❌（无执行器） |
| 线上本地分工 | 线上管预览/审批/验收，本地 MCP 管深度与批量 | ✅ 已有 45 工具 + 4 档令牌 + 审计流 |

**画布的定位（已确认）**：画布是**编排 + 一次性执行**（逐节点执行、结果落到各自模块），**不是自动流程**。
保存下来的东西叫**「编排记录」**，界面必须写明它**不会自动运行**；
要变成自动化必须走**正式确认 + 可管理入口**，不允许草率上线。**不补 `trigger` 硬造第四种流程。**

### 3.1 MFlow：**内容矩阵——一个需求进来，Agent 帮你判断该做成什么形态、怎么生产**

| 承诺 | 含义 | 现状 |
|---|---|---|
| 形态可选 | 长文 / 口播脚本 / 幻灯片 / 视频转写 / 课程 / 下载 / 多平台变体，都是任务卡的一等形态 | 缺：任务卡只认文章；底层是 13 种对象无统一引用 |
| 生产方式可选 | 人工 / 站内 AI / 外部引擎（ConFlow）/ 本地 MCP / 导入再生成 | 已有 9 种，但产物都只落文章 |
| 知识库在写作时可用 | 写作与生成时能引用知识库并带出处 | 缺：写作链路不引用 |
| 效果有回音 | 每个形态都能回答"它带来了什么" | 缺：`metrics_json` 无写入方 |

**不改什么**：6 阶段状态机、看板拖拽、6 个子页签、内容中心 7 个域、地址与权限全部不动。
**不新建什么**：视频转码 / 剪辑 / AI 生成不自己造——走外部引擎与本地 Agent。

### 3.2 inFlow：**把数据变成一个可执行的决定**（洞察卡 + Agent 定制分群）

洞察会落库 · 分群由 Agent 定制（数据真源在 CDP）· 洞察能变动作 · 到期自动验证。

### 3.3 UserLoop：**让对的人收到对的东西，并且能证明它比群发有效**

投递是真的 · 打开点击是真的 · 内容是真的不同 · 对照是真的。

### 3.4 销售侧：**把一个 Offer 卖出去、交付到位，并让结果回到洞察**

卖得出（已通）· 交付准（缺）· 账目清（缺，各两套）· 结果回（缺，最严重）。

### 3.5 TIPS 四力分工（**说明，不是新模型**）

洞察负责判断与验证 · 触达有两种动作形态（MFlow 内容 / UserLoop 消息）·
销售提供成交与交付信号 · **结果回流是当前最缺的一环**。

---

## 4. 三期迭代规划

### 第一期 · 让数字是真的 + 统一"建流程"落点 + 修小助手与死链（6–8 人日）

**第 0 步（线上只读确认）** ✅ **已完成（2026-12-31 通过 Tailscale 只读查询 `agent@nas`）**：
- **插件启用状态**（`data/plugins.json`）：已启用 5 个核心引擎（`userloop-engine` / `mflow-geo` / `websflow-builder` / `learnflow-academy` / `payflow-commerce`）；未启用 `binwiederhier-ntfy`、`example-plugin`；`insight-flow`、`conflow-bridge` 等在代码目录内未在 `enabled` 显式打开。
- **各表真实行数**（`data/db/openflow.db`，580 MB）：
  - **高活数据**：`cdp_profiles` 132,639、`cdp_raw_events` 129,005、`cdp_identities` 101,732、`events_bot` 76,419、`events` 59,845、`cdp_canonical` 50,857、`ai_usage` 17,062、`cdp_customers` 4,486、`articles/index.json` 4,838、`geo/topics.json` 6,951、`rh_views` 709、`rh_versions` 120、`rh_projects` 26、`of_ecoflow_plugins` 79。
  - **三引擎与销售表**：`mf_tasks` 16（10 `decay_rework` + 6 `qa_review`）、`mf_distributions` 0；`insights` 12（全部 `cdp-local` / `new`，证明第一期本地洞察落库在线上已跑出真实数据）；`ul_loops` 1、`ul_growth_loops` 0、`of_action_executions` 0；`pf_orders` 3（均为 0.01 元测试单且已退款）、`orders` 1（demo）；`lf_enrollments` / `lf_quizzes` / `lf_checkins` 均为 0。
  - **五组重叠存储现状**：`builder-pages.json` **15 页全部 published**（含全线产品/首页落地页），`wf_pages` 仅 1 条 `draft`、`landing-pages.json` 0 条 → **落地页当前真实生产流量在 `builder-pages.json`，切勿草率下线或强行迁移**；`scripts.json` 仅 1 条埋点脚本（无口播混写）；`slide-decks.json` / `page-modules.json` / `dam.json` 均为空或不存在；`topics.json` 14 条 vs `geo/topics.json` 6,951 条。
- **`page-usage` 页面打开量**（2026-10-07 至 2026-12-29，16 个有记录日，仅用户 `Seven`，共 53 个页面、累计 267 PV）：
  - Top 入口：`workspace` 25、`prodeck` 20、`plugin-page` 20、`automation` 20、`insights` 19、`studio` 17、`content-hub` 12、`dashboard` 11、`command` 11、`today` 7、`inflow-reports` 7、`cdp` 7、`ecoflow` 7、`create` 5、`landing-pages` 5、`content-calendar` 4。
  - 零访问入口（观察期内 0 PV）：`publish`、`segments`、`canvas`、`page-builder`、`page-modules`、`scripts`、`quotes`、`commission`、`dynamic-content`、`onboarding`、`action-approvals` 等——说明当前高频使用已自然集中在 Studio / TIPS 顶栏工作台与 ProDeck。

**A. 统一"一句话建流程"的落点（本轮最高优先，v4 重写）**

1. **不补 `trigger`**（撤回 v3 建议）。画布保存的东西改称**「编排记录」**，页头与按钮写明**不会自动运行**。
   要把编排记录变成自动化，必须走**正式确认**：默认停用 → 确认后落库 → 落库后有可管理入口
   （列表可查看 / 启停 / 删除），不允许草率上线。
2. 小助手与画布连通：一句话既可以建**能跑的自动化流程**，也可以生成**编排节点链**供逐节点执行，
   由用户选"要它自己跑"还是"我要一步步做"——不再让用户先懂 Flow / Loop / 画布的区别。
   选"要它自己跑"时同样走 B6 的**正式确认 + 默认停用 + 可管理入口**，不允许直接落库即启用。
3. 修画布 `delay` 续跑 bug（`flow_id='canvas'` 导致 cron 找不到流程）。
4. 事件命名**只加别名映射、不重命名**（注册 / 购买 / 订阅三组），已确认；
   并把各形态 UI 暴露的触发器收敛到一份清单。

**B. 修小助手（无门槛入口的质量）**

5. 修数据问答注入顺序 bug（结果必须在 `AiCenter::chat()` 之前进 `systemPrompt`）。
6. 建流程改为**先给确认再落库**，默认停用，且落库后有可管理入口（列表可查看 / 启停 / 删除）
   ——现在关键词命中就直接建一条**已启用**流程，既无确认也无管理入口。
7. 跳转按钮改用 canonical 入口；删掉指向不存在文件（`admin/wechat.php`）的死链。

**C. 数字真实性（不改交互）**

8. `ae_deliver_message` 不再无条件 `delivered=true`；`outbox_queued` 不计触达。
9. `notify` 不计为触达，改为独立「已通知管理员」计数。
10. 四轨道闸门批准后真正创建分发/发布动作。
11. `CdpInsight::generate` 写入 `insights` 表。
12. 修 ProDeck digest 路径（`data/inflow/` → `data/plugins/insight-flow/`）。
13. Growth Loop 执行路径接入**现有** `FrequencyCap` + `EmailDeliverability`。
14. MFlow 分发 `audience_segment` 从自由文本改为分群引用。
15. 最小打开/点击采集（邮件 + 站内信已读）。

**D. 销售侧断点**

16. **PayFlow 订单补 `flow_handle('purchase')`**，成交进 CDP LTV 与 `conversions.json`。
17. 报价单订单与 `pf_orders` 归一（至少让报价单成交也进履约与权益）。
18. 学习进度两源归一。

**E. 统一拖拽交互（按你的口径：日历的价值是交互，不是数据）**

19. 把 MFlow 排期的 handle + 失败回滚，与内容日历的跨类型 chip 拖拽，抽成**一个可复用拖拽排期组件**；
    两个入口都保留，都用同一套交互。

**F. 阅读减负（只用现有组件）**

20. 三引擎与销售侧页头用 `admin_page_head()` 写清定位，细节进 `admin_help()`。
21. 重复入口主次化 + 同源：分群三入口、报表两入口、inFlow 通道三入口、佣金两套、订单两套——
    全部保留，标明主入口，读同一数据源。
22. 同一件事多路径时，在入口处标明"想让它自己跑 / 想自己一步步做"，不再要求用户先选形态。

**第一期验收**
- 一句话建的流程真能跑（自动化形态有契约测试）；画布不再产生"看起来能跑其实不跑"的记录；
- 小助手三个问题各一条回归测试（数据进模型、建流程需确认、无死链）；
- 三个「假成功」路径（outbox / notify / 闸门空转）各一条回归测试；
- PayFlow 成交后 CDP LTV 与 `conversions.json` 有写入断言；
- 两套日历共用同一拖拽组件（断言同一份 JS/CSS 资源）。

### 第二期 · 接闭环 + 内容对象统一引用（8–10 人日）

**进度**：第 1–9 项全部已完成（含一期遗留 B6 / A4 / C10 / C14 / C15），等待全量验收后提交与同步 NAS。

1. ~~**内容对象引用约定**~~ ✅ **已完成**：任务卡加 `content_type` + `object_id`（`article` 兼容旧 `article_id`），
   并补一个 **`(type,id)`** 复合键解析器（与 `lib/CptSystem.php:16,138,241` 一致），
   **向后兼容、不改状态机、不改页签**；视频 / 脚本 / 幻灯片 / 课程 / 下载都能成为一等任务。
   落地：`mflow_object_types()` 登记 11 种类型、`mflow_object_resolve()` 解析、`mflow_task_object()` 反查；
   未知类型落库即拒（`unknown_content_type`），对象不存在时解析返回 `null`、界面显示「对象已不存在」而不是拿旧标题假装有。
2. ~~**完成态回写按类型**~~ ✅ **已完成**：`mflow_object_sync_stage()` 只回写「对象自身真有 status 字段」的类型
   （article 走既有 `save_article` 通道，其余走 JSON 存储），已发布对象**不会**被降级回草稿，外部 Agent 仍被发布闸门拦住。
3. ~~**分发链路按类型分支**~~ ✅ **已完成**：
   - `pub_article_url()` / `SocialPublisher::variantFor()` 尊重对象自带规范地址，不再硬拼 `/article/{slug}`；
   - `SocialPublisher::publishObject()` / `variantForObject()` 按 `(type,id)` 发布任意对象；webhook 载荷附带 `content_type` / `object_id`；
   - 视频号 / 抖音 / B站纳入 `MFLOW_DIST_CHANNELS`，`variantFor` 补三平台改写规则（标题≤30 字、简介≤80 字、外链放评论区）；
   - 分发记录加 `content_type` / `object_id`（可显式指定，省略则从所属任务继承），`mflow_distribution_object()` / `mflow_distribution_variant()` 取对象与平台文案；
   - `mflow_dist_platform()` 只做「渠道 → 平台」映射（`x`→`twitter`、`newsletter`→`email`、`blog` 无直发平台），**两侧都不重命名**；
   - 人工在分发记录上定制的 `headline` / `adapted_copy` 优先于自动改写；对象缺失或渠道无直发平台时**不编文案**。
   - 遗留：`admin/publish.php` 的发布表单仍只列已发布文章（按类型列对象的入口未做），分发效果回流已在第 6 项完成。
4. ~~**知识库进写作链路**~~ ✅ **已完成**：编辑器 AI、创作台（大纲/成文/脚本/幻灯片）、MCP `knowledge_search` 均接入知识库检索并返回出处（`tests/knowledge_writing_chain_test.php` 17 项全绿）。
5. ~~**两套存储的收敛评估**~~ ✅ **已完成（评估 + 防覆盖拆分，不删旧存储）**：见下方「二期 5 · 五组存储重叠收敛评估表」；其中唯一存在互相覆盖风险的「口播脚本 vs 全站埋点脚本共用 `data/scripts.json`」已将口播脚本新写入独立至 `data/video-scripts.json` 并兼容读取历史文件。
6. ~~**闭环回流 + 洞察卡双按钮**~~ ✅ **已完成**：
   - `mflow_distribution_sync_metrics()`（按 `utm_campaign` 从 `events` / `mail_stats` 聚合）+ `mflow_distribution_record_metrics()`（外部平台回传与 MCP `mflow_record_distribution_metrics`）成为 `metrics_json` 写入方并接入 `FlowCron`；
   - `ulo_write_feedback_insight()` 同步把 UserLoop 回验结论写入 `insights` 表（`source=userloop`）；
   - 洞察卡同一行新增「建选题」「建触达」两个按钮，分别真实落库 MFlow 任务与 UserLoop Loop 并挂入 14 天验证。
7. ~~**Agent 定制分群**~~ ✅ **已完成**：NL 圈人仅落库可无损表达的 CDP 条件（其余拒绝并说明），三入口同源 CDP 真源（`tests/agent_segment_persist_test.php` 20 项全绿）；MFlow 分发受众同步改为 CDP 分群引用（C14，`tests/mflow_segment_ref_test.php` 16 项全绿）。
8. ~~**验证项到期自动结算**~~ ✅ **已完成**：`inflow_settle_due_verifications()` 核对下游 UserLoop / ActionExecutor / MFlow 发布+分发效果证据，自动结算到期验证项并接入 `FlowCron`（`tests/feedback_loop_and_settlement_test.php` 17 项全绿）。
9. ~~**销售侧交付补齐**~~ ✅ **已完成**：实体商品发货状态机（`pending_shipment → packed → shipped → delivered / cancelled`，含物流单号校验与 PayFlow 工作台 UI）、LearnFlow 测验与打卡后台管理入口、退款与订阅自动联动取消（`tests/sales_fulfillment_gaps_test.php` 20 项全绿）。

#### 二期 5 · 五组存储重叠收敛评估表（不删旧存储，先标主次与消险）

| 重叠组 | 现有存储 | 主真源 | 兼容/历史源 | 评估结论 |
|---|---|---|---|---|
| **脚本共用文件（最高风险）** | `data/scripts.json`（埋点脚本数组 + 口播脚本对象混写） | 埋点：`data/scripts.json`；口播：`data/video-scripts.json`（已独立） | `data/scripts.json` 历史口播条目（只读兼容） | **已消除互相覆盖**：口播新写 `video-scripts.json`，`admin/scripts.php` 过滤非埋点条目，`admin/create.php` 与 `MFlowFactory` 双读兼容 |
| **落地页三套** | `wf_pages`（WebsFlow SQLite）、`data/builder-pages.json`、`data/landing-pages.json` | `wf_pages`（WebsFlow `/landing-pages` 主工作台） | `builder-pages.json` / `landing-pages.json`（只读投影与兼容编辑） | **暂不合并**：`UnifiedObjects` 与 `MFlowFactory` 均已兼容解析；保持 `wf_pages` 主入口标注，待线上用量确认后再决定迁移 |
| **模块两套** | `data/block-types.json`（Schema 定义）、`data/page-modules.json`（实例库） | 两者分工不同（Schema vs 实例），`BlockRegistry` 已统一读取 | 无冗余写入 | **不合并**：语义上是「类型定义」与「可复用实例」，保持清晰边界即可 |
| **幻灯片两套** | `data/slide-decks.json`（创作台轻量化 Deck）、ProDeck `rh_projects`（交互式报告） | 轻量化放映：`slide-decks.json`；交互数据报告：`rh_projects` | 各自承担不同渲染协议（`/deck` vs ProDeck iframe） | **不合并**：数据结构与交互能力不同，通过 `mflow_object_resolve('deck', ...)` 统一纳入内容矩阵引用 |
| **专题两套** | `data/topics.json`（站内内容专题）、`data/geo/topics.json`（GEO 引用追踪主题） | 站内聚合：`data/topics.json`；GEO 信号：`data/geo/topics.json` | 前者面向读者聚合，后者面向 AI 搜索引擎追踪 | **不合并**：用途正交，仅在文档与后台提示中明确各自定位，避免混用 |

**第二期验收**：一个洞察 → 一个动作 → 一个结果 → 回到洞察，全程无人工搬数据；
一条视频类任务能走完 MFlow 全流程。

### 第三期 · Agent 建流程做深 + 个性化真差异（8–10 人日）

1. **动作库对照与收敛**（不新建第五套）：先出一张"哪套形态支持哪些动作"的对照表，
   再评估是否把公共动作下沉到 `ActionExecutor` 单主干。
2. 形态转换（画布编排 → 自动化、Growth Loop → 自动化）按需评估，不做全量互转。
3. chat → 分析 → 可运行流程全程不断；节点从"建一条记录"扩展到"跑完一个环节"，高风险仍走拍板台。
4. **个性化内容真的不同**：复用现有 `ul_ab_experiments` 与 MFlow 分发变体。
5. **增量对照**：复用 Growth Loop 基线对比 + A/B，不新建实验产品。
6. 现有 `DynamicContent` / `AiPersonalize` 前台加载点接上。

**第三期验收**：一句话能建出可运行流程并看到结果；一条 Loop 的个性化效果有对照结论。

### 第三期 1 · 动作库对照表（2026-12-31 实测，不新建第五套）

> 目的：让用户和 Agent 知道"这件事在哪个形态能做"，而不是再抽象一层。

| 能力 | 自动化流程 | 画布流程 | Growth Loop | ActionExecutor | 小助手白名单 |
|---|---|---|---|---|---|
| 发邮件 | ✅ `send_email` | ✅ `send_email` | ✅ `send_email` | ✅ `send_message` | ✅ |
| 打标签 | ✅ `add_tag` | ✅ `tag` | ✅ `add_tag` | ✅ `add_tag` | ✅ |
| 发券 | ✅ `send_coupon` | ✅ `issue_coupon` | ✅ `send_coupon` | ✅ `issue_coupon` | ✅ |
| 通知 | ✅ `notify` | ✅ `notify` | ✅ `notify` | ❌ | ✅ |
| 延迟 | ✅ `delay` | ✅ `delay` | ❌ | ❌ | ✅ |
| 站内信 | ✅ `inbox` | ❌ | ❌ | ❌ | ✅ |
| 积分 / 加分 | ✅ `award_points` | ✅ `score` | ❌ | ❌ | ✅ |
| 企微 / 公众号 | ✅ `send_wecom` / `send_wechat` | ❌ | ❌ | ❌ | ❌ |
| 连接动作 | ✅ `connection_action` | ✅ `connection` | ❌ | ❌ | ❌ |
| 更新线索 / 改阶段 | ✅ `update_lead` | ✅ `stage` | ❌ | ❌ | ✅ |
| 建任务 | ✅ `create_task` | ❌ | ❌ | ❌ | ✅ |
| 加 / 移出分群 | ✅ `add_segment` / `remove_segment` | ❌ | ❌ | ❌ | ✅ |
| 发布内容 | ✅ `publish_content` | ✅ `mflow_enqueue` | ❌ | ✅ `publish_content` | ✅ |
| Webhook | ❌ | ✅ `webhook` | ❌ | ❌ | ❌ |
| 条件分支 | ❌ | ✅ `condition` | ❌ | ❌ | ❌ |
| A/B 分流 | ❌ | ✅ `split` | ❌ | ❌ | ❌ |
| 审批闸门 | ❌ | ✅ `approval_gate` | ❌ | ❌ | ❌ |
| Offer 履约 / 开课 | ❌ | ✅ `grant_offer` | ❌ | ✅ `grant_offer` | ❌ |
| 裂变伙伴 | ❌ | ✅ `partner_invite` | ❌ | ✅ `activate_partner` | ❌ |
| 核账结案 | ❌ | ❌ | ❌ | ✅ `close_case` | ❌ |

**四套形态都有的公共动作只有 4 个**：发邮件 / 打标签 / 发券 / 通知；其中 ActionExecutor 已覆盖前三个。

**评估结论：现在不把公共动作下沉到 ActionExecutor 单主干。**
1. 三套执行语义不同——自动化的 `delay` 续流、画布的 `walk` + 审批闸门断点续跑、Loop 的轮次回验与放量；
   强行统一要同时改三条已验证路径，风险大于收益。
2. 公共动作只有 4 个，ActionExecutor 已覆盖 3 个，缺的只是"通知"。
3. 真正缺的不是再抽象一层，而是这张对照表本身——它已经能回答"这件事该去哪个形态做"。

**明确不做**：不新建第五套动作库；不为"统一"把自动化 / 画布的执行路径改写成走 ActionExecutor。

### 第三期 2 · 形态转换评估（不做全量互转）

| 转换方向 | 结论 | 理由 |
|---|---|---|
| 画布编排记录 → 自动化 | **不做自动转换**；只提供"生成自动化草稿（默认停用 + 需人工确认 + 可管理入口）"这一个显式入口 | 编排记录的节点是"管理员现在做一件事"，自动化是"事件触发对某个客户做动作"，语义不同；触发器必须由人指定 |
| Growth Loop → 自动化 | **不做** | Loop 的轮次回验、增量对照、自动放量在自动化里没有对应物，转过去等于丢能力 |
| 自动化 → 画布 / Loop | **不做** | 自动化已能跑，转成只存不跑的记录是倒退 |

---

## 5. 减法清单（降低理解负担，一个功能都不删）

| 动作 | 做法 | 现有组件 |
|---|---|---|
| 少让用户选 | 同一件事多路径时，入口只问"要它自己跑 / 我自己一步步做" | `admin_page_head` + 现有画布/小助手 |
| 入口主次化 | 同一件事多个入口时标明主入口，其余标「也在此处」 | `admin_page_head` + `admin_help` |
| 数据同源 | 多个入口读同一数据源 | 内部接线 |
| 长说明收进气泡 | 页头长段落 → ≤24 字 tagline + `?` | `admin_help()` |
| 交互统一 | 同一类动作（拖拽排期）共用一个组件 | 抽公共组件，不改入口 |
| 术语统一 | 同一概念在各处叫同一个名字；先补业务概念命名真源 | 文案 + `docs/NAMING.md` 扩展 |

---

## 6. 明确不做（这三期）

- **不删功能、不删入口、不改地址、不改 TIPS 结构、不改 Agent 画布与拍板台模式**。
- **不造第四种流程**；**不把画布硬改成自动流程**（撤回补 `trigger` 的做法）。
- **不重命名已有事件**（只加别名映射），避免不断引入不确定因素。
- **不允许草率上线**：任何"编排记录 → 自动化"的转化都必须有正式确认与可管理入口。
- 不新建产品方向、不新建运行时、不新建用户要学的新对象；**不新建第五套动作库**。
- **不自己造视频生产重能力**（转码 / 剪辑 / 字幕 / AI 生成）——走外部引擎与本地 Agent。
- 不新增分析页签 / 渠道入口 / 内容类型。
- **移出这三期**：把 Campaign 做成面向用户的概念、`LoopRuntime` 生产运行器、任何独立前端 / 站点形态。
- 不在拿到线上使用数据前裁剪导航。

---

## 7. 已确认口径（2026-12-30 拍板，8 项全部确认）

| # | 事项 | 结论 |
|---|---|---|
| 1 | 每个入口指认一条主任务流 | **已撤回**（改为统一入口范式：chat → Agent 建流程 → 线上/本地深化） |
| 2 | 分群 | 数据真源在 **CDP**；**分群方案由 Agent 基于当前数据与产品理解定制生成**。落库形式在第二期实施时定（NL 圈人落库为可复用分群） |
| 3 | 日历 | 要的是**统一的拖拽排期交互**，不是数据同源；两套日历共用一个可复用拖拽组件，两个入口都保留 |
| 4 | 触达成功口径 | **回验用打开或点击**，送达只作投递健康度 |
| 5 | 第一期顺序 | **确认：先修数字再谈体验**——触达数、洞察数短期变小是预期结果 |
| 6 | 画布保存的东西 | 改称**「编排记录」**并写明**不会自动运行**；要变成自动化必须走**正式确认 + 可管理入口**（默认停用 → 确认后落库 → 列表可查看/启停/删除），**不允许草率上线** |
| 7 | 内容对象引用约定 | 采用 **CPT 的 `(type,id)`** 复合键范式 |
| 8 | 事件命名 | **只加别名映射、不重命名**，避免不断引入不确定因素 |

**开工状态**：8 项口径全部确认，第 0 步线上只读确认已完成；B6 / A4 / C10 / C14 / C15 与二期 1–9、三期 1–6 已落地并通过全量契约（238/0），一期剩余 D/E/F 段（16–22）待定。

---

## 8. 验收口径

```bash
php tests/contract_suite.php          # 全量契约
php tests/render_smoke_test.php       # 渲染冒烟
php scripts/design-guard.php --all    # 设计护栏
php scripts/metrics.php --check       # 文档数字一致
```

新增（第一期）：一句话建的流程可运行契约 · 小助手三条回归 · 三个「假成功」回归 ·
PayFlow 成交入账断言 · 拖拽组件共用断言 · 画布不再产生不可运行记录。

---

## 9. 证据附录（关键 path:line）

**入口范式与流程形态**
- 小助手建可运行流程：`api/assistant.php:145-151`、`lib/CopilotActions.php:98,134,199-214`
- 画布四层缺口：`lib/IntentCanvas.php:795`（缺 trigger）、`lib/CanvasSystem.php:388`（触发条件）、
  `lib/CanvasSystem.php:47-99`（`canvas_walk` 支持类型）、`lib/CanvasSystem.php:165,194,208,352`（读顶层参数）
- 画布节点类型取值：`lib/IntentCanvas.php:36,53,72,90,109,125,143,158,173,191,208,226,243,260`
- 画布 delay 续跑 bug：`lib/CanvasSystem.php:368`、`lib/AutomationSystem.php:554`、`api/cron.php:66`
- 形态与动作：`lib/AutomationSystem.php:214`、`lib/CanvasSystem.php:106`、`lib/UserLoopEngine.php:200`、
  `lib/ActionExecutor.php:24`、`lib/CopilotActions.php:27`
- 无执行器：`lib/LoopLifecycle.php:3`、`admin/loop-workspace.php:39`、`lib/SkillSystem.php:138`
- 事件命名：`lib/EventDictionary.php:54`、`api/member.php:109-113`、`lib/FlowSystem.php:38-63`

**内容对象**
- 任务卡无 `content_type`：`lib/MFlowFactory.php:66-115`；状态推进只回写文章：`lib/MFlowFactory.php:339-482`
- 统一层只读：`lib/UnifiedObjects.php:27,149,203-225`、`lib/ObjectGraph.php:8,19`、`lib/UnifiedCatalog.php:9-48`、
  `lib/DomainContract.php:15`
- 抽屉类型表：`api/context-drawer.php:71,148,219,259,297,333,366,413,450,516,586`
- 分发只认文章：`admin/publish.php:11-23`、`lib/SocialPublisher.php:37-40,116`、`lib/PublishAdapters.php:79,116-119`
- ConFlow deck_id 丢失：`plugins/conflow-bridge/plugin.php:96-119`
- 脚本共用文件：`api/create.php:95` vs `admin/scripts.php:9,34`

**入门与术语**
- 登录落点：`admin/login.php:20-23`、`admin/index.php:31-34`、`admin/config.php:526-535`
- onboarding 无人群包无首胜步骤：`admin/onboarding.php:50-54,137-147`
- Studio 空实例：`admin/studio.php:193,239`
- 解释机制覆盖：`admin_help()` 6 文件、`admin_page_head()` 12/221 页；`data/help-center.json` 不存在
- 命名真源：`docs/NAMING.md:17-32`

**小助手**
- 数据问答注入顺序：`api/assistant.php`（`AiCenter::chat()` 在 `copilot_quick_data` 之前）
- 无确认建流程：`api/assistant.php:145-149` + `lib/CopilotActions.php:138-141,199-214`
- 按钮指向旧路径与死链：`api/assistant.php:182`（`'admin/' . $file`）、`admin/config.php:2659`；`admin/wechat.php` 不存在

**inFlow / UserLoop**：`lib/CdpInsight.php:53-105`、`lib/InFlowWorkspace.php:245-252`、
`lib/InFlowProDeckBridge.php:409`、`lib/ActionExecutor.php:112-166`、`lib/UserLoopEngine.php:701-721`、
`lib/FlowCron.php:251-263`

**销售侧**：`lib/PayFlowCommerce.php:656-735,795-826,717`、`lib/ShopSystem.php:402`、`lib/FlowSystem.php:166-180`、
`lib/GrowthSignal.php:112-158`、`lib/QuoteSystem.php:73-75`、`admin/commission.php:21`、
`lib/ProgressSystem.php:9`、`lib/LearnFlowAcademy.php:34`、`lib/OfferCampaignBackbone.php:428-433`
