<p align="center">
  <a href="https://nownexts.com">
    <img src="docs/readme/banner.png" alt="林下 Understory · OpenFlow —— 你不缺怎么做，你缺该做什么" width="100%">
  </a>
</p>

<h1 align="center">OpenFlow（开务）· 林下 Understory 开放增长操作系统</h1>

<p align="center">
  <b>别人的增长工具，默认你有一支团队。林下 Understory 做的，是给没有团队的人的那一套。</b><br>
  一套 <b>MIT 开源、AI 原生、支持多语言插件扩展</b>的增长操作系统内核——它自己盯信号、出草稿、算归因、排主线；你只做判断，不做事。
</p>

<p align="center">
  <a href="https://nownexts.com"><strong>访问官网（线上实机）</strong></a> ·
  <a href="#快速开始"><strong>5 分钟部署</strong></a> ·
  <a href="#tips四个字母把-200-个菜单压成一条越跑越准的增长回路"><strong>TIPS 核心框架</strong></a> ·
  <a href="#真实界面眼见为实">界面预览</a> ·
  <a href="#platform-v3-技术架构面向工程师">Platform v3 架构</a> ·
  <a href="#愿景开源初心与路线图">愿景与路线图</a> ·
  <a href="#产品矩阵">12 件开源产品家族</a> ·
  <a href="README.en.md"><strong>English</strong></a>
</p>

<p align="center">
  <a href="https://nownexts.com"><img src="https://img.shields.io/badge/Live_Site-nownexts.com-3E6B4A?style=flat-square" alt="官网"></a>
  <a href="LICENSE"><img src="https://img.shields.io/badge/License-MIT-2563eb?style=flat-square" alt="License: MIT"></a>
  <a href="CHANGELOG.md"><img src="https://img.shields.io/badge/OpenFlow-v2.5_%2B_Platform_v3.1-7c5cff?style=flat-square" alt="Version"></a>
  <a href="docs/PLUGIN-PLATFORM-RFC.md"><img src="https://img.shields.io/badge/SDK-PHP_%7C_Python_%7C_TypeScript-0f766e?style=flat-square" alt="Polyglot SDK"></a>
  <a href="api/v1/docs.php"><img src="https://img.shields.io/badge/OpenAPI-3.1.0-1d4ed8?style=flat-square" alt="OpenAPI 3.1.0"></a>
  <a href="docs/MCP-SETUP.md"><img src="https://img.shields.io/badge/MCP-23_Tools-b45309?style=flat-square" alt="23 MCP Tools"></a>
  <a href="scripts/ci.sh"><img src="https://img.shields.io/badge/Contract_Tests-181_Suites-15803d?style=flat-square" alt="181 Contract Test Suites"></a>
</p>

<p align="center"><sub>Seven · 十年增长操盘实战沉淀 · 核心能力永久 MIT 开源 · 全部 Flow 家族坚持开源 · 数据 100% 留在你自己的服务器</sub></p>

---

### 30 秒找到你想看的内容

| 你的角色 | 你最关心的问题 | 直达入口 |
|---|---|---|
| **一人公司 / 主理人 / 最终用户** | 装上之后每天怎么用？零代码能不能跑通内容到成交？ | [真实界面预览](#真实界面眼见为实) · [5 分钟快速开始](#快速开始) · [开源与托管方案](#开源与商业化方案) |
| **产品经理 / 增长操盘手** | TIPS 闭环怎么落地？AI 自动执行和人工审批的边界在哪？ | [为什么是 OpenFlow](#为什么是-openflow别人卖你五个后台我们交给你一支会交班的队伍) · [TIPS 核心框架与 Flow 落位](#tips四个字母把-200-个菜单压成一条越跑越准的增长回路) · [能力边界](#适合谁与诚实边界) |
| **程序员 / 架构师 / 插件开发者** | 架构是否过时？如何用 Python / TS / Go / Rust 扩展？工程质量如何？ | [Platform v3 架构](#platform-v3-技术架构面向工程师) · [30 秒写插件](#30-秒开发一个跨语言插件) · [开源生态与路线图](#愿景开源初心与路线图) |

---

## 为什么是 OpenFlow：别人卖你五个后台，我们交给你一支会交班的队伍

<img src="docs/readme/why-openflow-hero.jpg" alt="左边是五个各自为战的后台与缠在一起的线，右边是同一个人对着一条已经排好的今日主线" width="100%">

> **一句话定位：** OpenFlow 把**内容、用户数据、自动化触达、收款交付**装进同一个内核——它自己盯信号、出草稿、算归因、排主线，AI 岗位每天交班；你只做判断，发布、群发、调价、收款永远等你拍板。

市面上的主流增长工具，本质都是**多人协作软件**——CRM 默认你有销售，MA 默认你有市场部，BI 默认你有数据分析师，CMS 默认你有开发和设计。一个人的公司把这五样买齐，得到的不是一支团队，而是**五个等着人来喂数据的后台**。

> **一人公司与小团队缺的从来不是工具，是人。** AI 让「没有人」第一次不等于「做不了」。

| 对比维度 | 传统拼装方案（5 个 SaaS 各自为战） | OpenFlow + 林下生态 |
|---|---|---|
| **数据归属与成本** | 客户名单散落 5 家云厂商，按席位/联系人数层层加价 | **数据 100% 留在你自己的服务器**；核心 MIT 永久开源，零按人头税 |
| **日常工作方式** | 每天在 5 个后台间复制粘贴、手工对账 | 打开**「今日主线」**，钱与时效优先排好，草稿与待办直接等你拍板 |
| **AI 参与深度** | 在输入框旁挂一个聊天按钮，产出仍需手工搬运 | **AI 岗位每日交班 + 23 个 MCP 工具 + 统一 AI 网关预算熔断**，原生融入全站数据 |
| **扩展与成长上限** | 换工具 = 推倒重写 + 迁移地狱 | **单容器零依赖起步**，长大后一键按 `docker compose --profile` 叠加 Redis / PostgreSQL 与 11 个官方跨语言引擎 |

**三条可立刻进代码核验的承诺：**

1. **你的网站认得出每一个访客**：内置实时 CDP 画像与匿名 → 实名自动归并，看清谁来过几次、看过什么、哪篇内容真正带来成交。
2. **AI 替你干脏活，方向盘永远在你手里**：AI 岗位按你设的周期盯热点、出选题、写草稿，但**发布、群发、调价、收款全部过人工审批闸门**（`AutonomyGuard` + `ActionApprovalView`）；即使不配任何模型 Key，整套系统也能优雅降级运行。
3. **整个网站都能被 Agent 直接调用**：不止后台有 AI，内置 **<!--m:mcp_tools-->23<!--/m--> 个 MCP 工具**与 **<!--m:api_endpoints-->126<!--/m--> 个 API 端点**（OpenAPI 3.1），Claude / Cursor / 自研 Agent 可直接读写内容、查线索、看营收。

---

## 三大核心特性：使用即创造 · 插件即系统 · 交互即进化

OpenFlow 与整个 Flow 家族不是交付给你一套「写死的功能说明书」，而是一套会随着你的业务、代码与日常交互不断长成新形态的开放系统：

<table>
  <tr>
    <td width="33.3%" valign="top">
      <h3>01 · 使用即创造</h3>
      <img src="docs/readme/trait-use-to-create.jpg" alt="使用即创造插画：用着用着，系统长成专属形态" width="100%">
      <b>用着用着，它就成了世界上独一无二的新系统</b><br><br>
      从你注册并开始使用的第一天起，你的业务习惯、与专属 Agent 的每一次对话、对知识库/字段结构/功能与插件的持续调教，都在把 OpenFlow 塑造成贴合你业务的专属系统——不再千人一面，也不再削足适履。<br><br>
      <sub><b>可核验机制</b>：自定义内容类型与 5 种视图 · 48 种展示区块 · 私有知识库 · 可编排 AI 岗位与工作流</sub>
    </td>
    <td width="33.3%" valign="top">
      <h3>02 · 插件即系统</h3>
      <img src="docs/readme/trait-plugin-as-system.jpg" alt="插件即系统插画：模块插上内核即可运转，拔掉一个其余照常运行" width="100%">
      <b>哪怕只写一款基础插件，整套系统都会围绕它运转</b><br><br>
      得益于 OpenFlow 的开源架构与 Platform v3 协议，你不需要从零造轮子。只要决定开发哪怕一款很轻量的插件，后台菜单、权限鉴权、能力槽、AI 网关、事件总线与 MCP 工具都会自然围绕你的插件串联成一套完整运行的垂直系统。<br><br>
      <sub><b>可核验机制</b>：<code>openflow-plugin.json</code> v3 · <code>CapabilityProvider</code> 10 大能力槽 · <code>EventBus</code> · <code>openflow-bridge.js</code></sub>
    </td>
    <td width="33.3%" valign="top">
      <h3>03 · 交互即进化</h3>
      <img src="docs/readme/trait-interact-to-evolve.jpg" alt="交互即进化插画：你的每次拍板回流，系统越用越准" width="100%">
      <b>越用越懂你，围绕使用者持续自我迭代</b><br><br>
      只要你愿意持续使用、接入真实业务，并调用内置或本地 Agent 协作，系统会自动记录能力短板、操作误区与高频痛点，定期产出清晰可核验的迭代建议——所有改动仍由你拍板，实现围绕使用者的可控自我进化。<br><br>
      <sub><b>可核验机制</b>：<code>SelfEvolve</code> 全站体检 · <code>DecisionTrace</code> 决策轨迹回流 · <code>GrowthLearning</code> · 人工审批闸门</sub>
    </td>
  </tr>
</table>

---

## TIPS：四个字母，把 200 个菜单压成一条越跑越准的增长回路

很多增长软件让你记 200 个菜单名，最后谁也记不住业务主线。**林下 Understory 把整套操作系统压成四个字母——TIPS。**

不管你做独立产品、知识课程、咨询服务还是品牌独立站，任何能长期复利的增长本质上只有四件事连成一条活回路：**先被看见（Touch），再看懂信号（Insight），再对不同的人说对的话（Personalize），最后把信任变成收入（Sales）——并让每一笔真实成交反过来校准洞察。**

> **记住 TIPS，就记住了 OpenFlow 的全部架构：**
> 后台顶栏导航就是 `触达 · 洞察 · 个性化 · 销售 · Studio`；OpenFlow 核心自带四力开箱即用的原生能力，而**整个 Flow 家族的所有开源产品，也都按 TIPS 四象限精准落位进 OpenFlow 的能力槽**——保留各自的 Flow 产品名与独立仓库，你在后台一键开启即可按需变深，拔掉任何一个其余照常运行。

<img src="docs/readme/tips-loop.jpg" alt="TIPS 增长回路关系图：T 触达 → I 洞察 → P 个性化 → S 销售，再由成交真相回流校准洞察" width="100%">

<sub>回路四步各自由 OpenFlow 原生能力开箱即跑，Flow 家族引擎按象限插拔变深——逐象限落位见下表。</sub>

### TIPS 四力全景 × Flow 家族在系统中的真实落位

<img src="docs/readme/tips-flow-mapping.jpg" alt="TIPS 四象限场景图：把真实产品界面抽象成线框，放进触达、洞察、个性化、销售四个场景" width="100%">

<sub>四个象限里的界面线框，取自 OpenFlow 真实后台截图（内容中心 / CDP / Studio / 经营驾驶舱）并做了抽象简化。</sub>

| TIPS 象限 | 它回答的核心问题 | OpenFlow 原生自带（开箱即跑） | 落入该象限的 Flow 家族引擎（保留产品名 · 一键插拔变深） |
|---|---|---|---|
| **T · 触达 Touch** | 怎么在搜索、AI 问答、社媒与投放里持续被对的人看见？ | 官网与多语言内容中心、48 种区块页面构建器、SEO/GEO 健康分、基础课程与活动 | **风媒 MFlow**（多语 GEO 批量产线与三轮质检分发）<br>**魔块 WebsFlow**（投放级高转化落地页工场与 A/B 托管）<br>**林下学院 LearnFlow**（课程、训练营打卡、作业点评与证书交付）<br>**成章 ConFlow**（视频一键转图文与 30 主题幻灯片）<br><sub>桌面协同：**零真 ZeroZen**（网页剪藏直通素材与选题池）</sub> |
| **I · 洞察 Insight** | 几百个指标里，哪几条信号真正决定今天先干什么？ | 实时 CDP 事件流与画像、经营驾驶舱、UTM/渠道归因、对话式 BI、`SelfEvolve` 全站体检 | **洞澜 inFlow**（外部世界趋势、舆情与竞品雷达，产出带 14 天验证闭环的行动情报）<br>**触级 UserLoop**（跨平台全域用户数据中枢、匿名→实名身份合并与预测指标） |
| **P · 个性化 Personalize** | 怎么在恰当的时机，对不同阶段的人说出打动他的话？ | 动态人群分群、可视化自动化画布、AI 岗位每日交班、受控 Loop 建议与审批中心 | **触级 UserLoop**（8 阶段生命周期旅程、跨渠道全局频控、STO 最佳发送时机与 AI 触达决策）<br><sub>桌面协同：**林可兔 LinkTo**（关键通知、签名前台预览与一键发布审批）· **松萝 Liana**（知识库词条本地同步）</sub> |
| **S · 销售 Sales** | 怎么把注意力与信任，稳定沉淀成可复利、可归因的收入？ | CRM 线索管道、基础订单与收据、48 小时未跟进预警、ProDeck 客户协作门户 | **芭乐 Pay · PayFlow**（统一收款、订阅续费重试、退款撤权、优惠券与老带新分佣结算）<br>**林下学院 LearnFlow**（支付即自动开课、退款自动撤权的知识变现闭环） |

> **两种运转挡位，把 TIPS 变成每天可执行的动作：**
> - **确定性路径走 Flow**：欢迎序列、购后开课、定时分发、退款撤权——已验证的方法一次编排，每天稳定执行；
> - **探索性路径走受控 Loop**：没把握的增长假设，由只读的 `LoopRuntime` 提出 `ActionProposal`，经 `ActionApprovalView` 人工拍板后执行，并全程沉淀 `DecisionTrace`。**挡位可以换，方向盘永远在你手里。**

### 主要场景能力：一个人缺的不是工具，是六个岗位

<img src="docs/readme/six-roles.jpg" alt="一个人握着方向盘站在中间，周围六个岗位由 AI 助手值守" width="100%">

TIPS 讲的是系统怎么组织；这一节讲的是**人**缺什么。

一个扛着整家公司的人，卡点从来不是「少一个功能」——他缺的是市场部、销售、分析师、客服和运维。2026 年 5 月 AMD 上海 AI 开发者日上，李开复把这种角色称为 **DRI（直接责任人）**：一个人对某个跨职能结果端到端负责，周围是研究、执行、合规、监控的 Agent 集群，他自己负责编排、关键决策和最终输出；同年 8 月的 HICOOL 2026 全球创业者峰会上，他把这种公司形态称为 **一人公司（OPC）——AI 负责执行，人负责判断**。

OpenFlow 正是按这个角色设计的：把缺的岗位做成系统里的**场景能力**，每种能力对应一个卡点，并且都能在代码里找到落点。

**① 持续被看见** —— 卡在「不知道该做什么，写了也没人看」
外部信号自己进来，草稿备好等你改，产线自带质检与分发；你从「改」开始，不从「想」开始。
<sub>AI 岗位每日交班 · `GrowthEngine` · **MFlow** 三轮质检 · **WebsFlow** A/B 托管 · **ConFlow** 视频转图文 · **ZeroZen** 剪藏进选题池</sub>

**② 看清真相** —— 卡在「不知道钱从哪来」
匿名访客到实名客户是同一条记录，归因直接落到订单，而不是停在报表里。
<sub>实时 CDP 事件流与画像 · 匿名→实名自动归并 · UTM/渠道归因 · 对话式 BI · **inFlow** 14 天验证闭环</sub>

**③ 对人说对话** —— 卡在「不知道该对谁说什么」
每个分群都对应一个可执行动作；没把握的动作由 AI 提议、你拍板。
<sub>动态分群 · 自动化画布 · **UserLoop** 8 阶段旅程 / 全局频控 / STO · `LoopRuntime` + `ActionApprovalView`</sub>

**④ 把信任变成钱** —— 卡在「收钱与交付全靠手工」
收款链接发出去，线索自动推进；支付即开课，退款自动撤权。
<sub>CRM 线索管道 · 48 小时未跟进预警 · 收款链接 · **PayFlow** 订阅重试与退款撤权 · **LearnFlow** 支付即开课</sub>

**⑤ 把执行交出去** —— 卡在「每天重复同一批动作」
已验证的方法编排一次、每天执行；没把握的假设只提建议、全程留痕。
<sub>Flow 画布 · `AutonomyGuard` · `ActionProposal` · `DecisionTrace`</sub>

**⑥ 一个人也敢放手** —— 卡在「怕出事、怕被平台绑死」
高风险写操作必须人工确认；数据留在你自己的服务器；单容器起步，按需叠加。
<sub>审批中心 · 自托管 · `docker compose --profile` · 逐文件 md5 部署与回滚</sub>

> 这六种能力不是六个产品，而是共用一套数据——同一个人从匿名访问到成交是同一条记录。**能力单独存在只是「能用」，交叉起来才产生复利。**

### 场景交叉后的四个核心场景

<img src="docs/readme/four-scenarios.jpg" alt="四个核心场景拼图：拿到第一笔可归因的收入、让来过的人别白来、一个人长成一支队伍、让公司自己转起来" width="100%">

把上面六种能力，按一个人真实的四个卡点交叉——**商业化、扩大规模、提高转化、打造商业闭环**——得到 OpenFlow 真正要解决的四个核心场景。它们不按行业分，也不按产品分，只按「这个人此刻卡在哪一步」分。

每个场景都用同一把尺子回答：能不能**更现代**（不靠堆人头）、**更优雅**（不靠手工搬运）、**更直接**（少一层中间环节）、**更低成本**（不按席位与联系人加价）——并且每一条都能在代码里核验。

**① 从 0 到第一笔可归因的收入（商业化）**
他卡在：东西做出来了没人知道；偶尔有人来，也说不清是不是内容带来的。
以前只能：先攒钱投放或招人，或在五个后台之间手工拼；钱到账时说不清来源。
现在这样：一条链路跑完——信号进来 → 草稿备好 → 落地页承接 → 收款链接成交，每一笔都归因到具体内容与渠道；成本从「按席位 / 按人头」变成「一台自己的服务器」。
<sub>交叉到的能力：持续被看见 × 看清真相 × 把信任变成钱</sub>

**② 来过的人别白来（提高转化）**
他卡在：流量有了，大部分人看完就走；不知道谁在犹豫、犹豫什么。
以前只能：靠群发和猜——要么不敢发，要么发错人、伤客户。
现在这样：谁看过什么、卡在哪一步都看得见；分群即动作，旅程按阶段推进，全局频控保证不打扰，试探动作由你拍板。
<sub>交叉到的能力：看清真相 × 对人说对话 × 把执行交出去</sub>

**③ 一个人长成一支队伍（扩大规模）**
他卡在：成交一多，交付、续费、退款、答疑全压在一个人身上，规模上不去。
以前只能：加人（贵）、外包（不可控）、硬扛（先崩）。
现在这样：已验证的动作编排成 Flow 每天稳定执行；交付与权益交给系统（支付即开课、退款即撤权）；不确定的增长交给受控 Loop——**规模扩大不再等于人头增加**。
<sub>交叉到的能力：把执行交出去 × 把信任变成钱 × 对人说对话</sub>

**④ 让公司自己转起来（打造商业闭环）**
他卡在：忙完一天不知道明天该干什么；数据散在各处从不回流；系统不会因为昨天的事变聪明。
以前只能：靠周报、靠记忆、靠直觉；或请顾问做一次诊断，然后回到原样。
现在这样：每一笔真实成交回流校准洞察；系统自己体检并列出改进清单等你确认；「今日主线」按钱与时效排好明天要拍板的事，你的每次拍板又记成决策轨迹，反过来影响排序。
<sub>交叉到的能力：看清真相 × 把执行交出去 × 一个人也敢放手</sub>

> **四个场景共用一条回路：成交 → 真相 → 明天的动作。** 这也是「人做判断、AI 执行」与「AI 不能担责」在系统里的落点：AI 负责执行，Flow 负责确定性，Loop 负责试探，**判断与担责永远留在你手里**。

<details>
<summary>出处与口径（可自行核验）</summary>

- **DRI（直接责任人）**——一个人对跨职能结果端到端负责，人类负责编排、关键决策与最终输出：李开复在 2026-05-19 AMD 上海 AI 开发者日与苏姿丰的炉边对话，[每日经济新闻](https://www.nbd.com.cn/fangchan/articles/4399986/) · [齐鲁晚报](https://www.ql1d.com/general/27641469.html)
- **一人公司（OPC）**——AI 负责执行、人负责判断；**骆驼公司**——闭环周期短、易启动、生命力强：李开复在 2026-08-26 HICOOL 2026 全球创业者峰会，[中国新闻网](https://www.chinanews.com.cn/cj/2026/08-27/10685225.shtml)
- DRI 是「微型 CEO」、「AI 再聪明、再能干，也不能担责」：2026-08《经济观察报》专访，[新浪财经转载](https://finance.sina.com.cn/cj/2026-08-12/doc-ininaezi3531815.shtml)
- 本节只描述机制与可核验落点，不承诺任何效果百分比；AI 产出均为草稿与建议，高风险写操作（发布、群发、调价、退款）必须人工确认。

</details>

---

## 真实界面：眼见为实

有了 **TIPS** 这张地图，再来看真实后台你会一眼看懂——全站 <!--m:admin_pages-->197<!--/m--> 个页面采用统一的暖纸编辑部设计系统（`assets/tokens.css` + `admin-ui.css`）、全局 `⌘K` 命令面板与 TIPS 顶栏导航，复杂能力按场景折叠，打开就能直接上手。

<table>
  <tr>
    <td width="50%">
      <img src="docs/screenshots/01-today.png" alt="今日主线 —— 全站信号收成一条行动队列" width="100%">
      <br>
      <b>① 今日主线 <code>TIPS 全局入口</code>：打开电脑，今天先做什么已经排好</b><br>
      <sub>全站线索、逾期任务、每日晨会简报与 AI 判断收成一条行动脊柱——先处理钱与时效，再推进今日目标。</sub>
    </td>
    <td width="50%">
      <img src="docs/screenshots/05-agent-posts.png" alt="AI 岗位 —— 有 KPI 与工具白名单的数字员工" width="100%">
      <br>
      <b>② AI 岗位 <code>T · P 协同</code>：不是一次性对话，是每天交班的数字员工</b><br>
      <sub>给每个 AI 岗位设工具白名单、节奏与目标（如每周 3 篇待审草稿），草稿永远待审，连续不达标自动降级为「仅建议」。</sub>
    </td>
  </tr>
  <tr>
    <td width="50%">
      <img src="docs/screenshots/02-dashboard.png" alt="经营驾驶舱 —— 访客、线索、订单与收入一屏看清" width="100%">
      <br>
      <b>③ 经营驾驶舱 <code>I · S 闭环</code>：哪个来源真的带来成交，一眼看清</b><br>
      <sub>近 30 天访客、CRM 线索、已支付订单、收入趋势、UTM 来源归因与 AI 异常解读汇聚在同一张经营面板。</sub>
    </td>
    <td width="50%">
      <img src="docs/screenshots/03-cdp.png" alt="CDP 数据中台 —— 实时画像、留存、RFM 与行为漏斗" width="100%">
      <br>
      <b>④ CDP 数据中台 <code>I · 洞察</code>：认出每一个访客，自动发现转化漏点</b><br>
      <sub>内置行为追踪、用户画像、留存/RFM/路径/漏斗分析与实时分群；开启 <b>UserLoop</b> 插件后更可升级全域 AI 旅程。</sub>
    </td>
  </tr>
  <tr>
    <td width="50%">
      <img src="docs/screenshots/07-studio.png" alt="OpenFlow Studio —— 画布、Flow、Loop 与审批中心统一编排台" width="100%">
      <br>
      <b>⑤ OpenFlow Studio <code>P · 编排中枢</code>：画布、Flow、Loop 与审批中心合一</b><br>
      <sub>把可视化流程画布、确定性 Flow、受控 AI Loop、行动审批中心、决策轨迹与广告回传收在同一入口，操作可回溯、可撤销。</sub>
    </td>
    <td width="50%">
      <img src="docs/screenshots/06-content-hub.png" alt="内容中心 —— 文章、页面、下载资料与播客统一管理" width="100%">
      <br>
      <b>⑥ 内容中心 <code>T · 触达</code>：文章、落地页、下载资料与播客一处管完</b><br>
      <sub>支持批量导入、SEO/GEO 健康分、48 区块构建器与 11 种界面语言，无缝承接 <b>MFlow</b> / <b>ConFlow</b> / <b>ZeroZen</b> 的内容供料。</sub>
    </td>
  </tr>
</table>

<details>
<summary><b>展开查看：OpenFlow 替你干活的一天（按时间线）</b></summary>

| 时段 | OpenFlow 在后台替你做什么 | 你需要做什么 |
|---|---|---|
| **你还没起床** | 按你设定的周期采集行业热点（含 `inFlow` 外部情报），生成优先级选题与待审草稿 | 什么都不用做 |
| **你打开电脑** | 「今日主线」已把 48 小时未跟进的高意向线索、逾期任务、AI 晨会摘要排在最上方 | 花 10 分钟审核草稿、拍板发布与跟进 |
| **你在忙交付** | 自动识别回访老客并展示相关内容；表单留资自动入 CRM 并触发欢迎流 | 专注服务客户与打磨产品 |
| **你下班之后** | `SelfEvolve` 自动巡检全站 404、慢页面、空模块与异常日志，输出可核验改进清单 | 安心休息 |
| **每周复盘** | 汇总「哪篇文章 / 哪个渠道真正带来订单与收入」，回流校准下一周 TIPS 策略 | 做战略判断，而不是做 Excel 搬运工 |

</details>

---

## Platform v3 技术架构（面向工程师）

很多人一看到 PHP 会本能地问：「这技术栈会不会过时？AI 和现代前端怎么接？并发上来了 SQLite 扛得住吗？」

**我们的工程答案非常务实——不堆砌重型框架，也不用单语言锁死生态：**
OpenFlow 用 **零依赖的 PHP 8.1+ / SQLite** 守住 L0 内核的「30 秒单容器可运行」极简门槛，同时在 **Platform v3** 上完成了彻底的现代平台化升级——引入统一网关、多语言插件运行时、双活密钥轮换、CloudEvents 异步总线、双模存储与微前端桥接。

```mermaid
flowchart TB
    subgraph Edge["统一边缘网关（可选 Caddy ForwardAuth / Nginx / 内置 router.php）"]
        GW["统一 TLS · 路由隔离<br/>/api/v1/* → 核心契约 | /plugin-admin/{id} → 后台 | /svc/{id}/* → 跨语言服务 | /p/{slug} → ProDeck"]
        FA["ForwardAuth (/api/internal-auth.php)<br/>统一主体 Admin/Member · HMAC-SHA256 · 双活密钥轮换 (SECRET + SECRET_PREV)"]
    end

    subgraph Kernel["L0 · OpenFlow Growth OS Kernel（PHP 8.1+ · strict_types · 冻结瘦身）"]
        Core["TIPS 导航壳 · 内容/知识真源 · CDP · 权限 RBAC · ApiPolicy Fail-Closed"]
        Bridge["微前端壳 openflow-bridge.js<br/>主题 Token 同步 · 高度自适应 · Toast · 路由"]
        Cap["CapabilityProvider（10 大能力槽）<br/>高优先级接管 · 离线自动降级 native"]
        AI["统一 AI Gateway (/api/ai-proxy.php)<br/>OpenAI 兼容 · 按 (tenant, plugin) 预算熔断"]
        MCP["统一 MCP Hub (mcp-server.php)<br/>23 核心工具 + 动态聚合已启用插件工具"]
    end

    subgraph Plugins["L1 官方 11 件 & L2 社区插件（三种隔离运行时 · 禁用即清零）"]
        SVC["<b>runtime: service</b>（默认进程/容器隔离）<br/>Python / TypeScript / Go / Rust<br/>WebsFlow · MFlow · UserLoop · inFlow · ConFlow"]
        CLI["<b>runtime: client</b>（60s 一次性配对码 → 最小 Scope PAT）<br/>桌面应用与浏览器扩展<br/>Litmus · LinkTo · Liana · ZeroZen"]
        PHP["<b>runtime: php-inproc</b>（官方审签同进程模块）<br/>PayFlow · LearnFlow"]
    end

    subgraph Infra["可插拔加速基础设施（无它必降级 · 零外部依赖起步）"]
        BUS["EventBus（CloudEvents 1.0）<br/>默认 File Outbox (flock 原子写) ⇄ 配置 OF_REDIS_URL 自动切 Redis Streams + DLQ 重放"]
        DB["Database + MigrationRunner<br/>默认 SQLite WAL (插件独立 plugin.db) ⇄ OF_DB_DRIVER=pgsql 自动切 PostgreSQL (独立 Schema plugin_{id})"]
    end

    Edge --> Kernel
    FA -. "X-OpenFlow-Actor/Tenant/Signature" .-> SVC
    Kernel <--> Plugins
    Kernel --> Infra
    Plugins --> Infra
```

### 工程师会关心的 6 项硬指标与工程护栏

| 工程维度 | 真实实现与可核验证据 | 代码 / 规范落点 |
|---|---|---|
| **代码体量与模块化** | <!--m:admin_pages-->197<!--/m--> 后台页 · <!--m:api_endpoints-->126<!--/m--> API 端点 · <!--m:lib_files-->265<!--/m--> 核心类 · <!--m:mcp_tools-->23<!--/m--> MCP 工具 · <!--m:plugins-->18<!--/m--> 仓库插件 | `php scripts/metrics.php` |
| **三层显式版本契约** | Manifest v3（向下兼容 v2 并提供 12 个月过渡期与自动迁移）、`/api/v1/*` 标准 `ApiEnvelope`（OpenAPI 3.1.0）、CloudEvents 1.0 只增字段契约 | [ApiEnvelope.php](lib/ApiEnvelope.php) · `/api/v1/platform/contracts` |
| **安全默认 Fail-Closed** | 第三方插件强制容器隔离；新建 `api/*.php` 未在 `ApiPolicy` 显式定级直接阻断 CI；后台写操作全量 CSRF；ForwardAuth 支持 `OF_GATEWAY_SECRET_PREV` 零停机密钥轮换 | [ApiPolicy.php](lib/ApiPolicy.php) · [FamilyBridge.php](lib/FamilyBridge.php) |
| **数据安全与双模扩容** | `json_write` 采用 `tmp + LOCK_EX + rename` 原子写防写穿；插件通过 `Database::pluginConn()` 严格隔离存储；配置 `OF_REDIS_URL` / `OF_DB_DRIVER=pgsql` 平滑扩容 | [Database.php](lib/Database.php) · [EventBus.php](lib/EventBus.php) · [MigrationRunner.php](lib/MigrationRunner.php) |
| **自动化质量棘轮** | <!--m:php_tests-->189<!--/m--> 套隔离临时 `OF_DATA_DIR` 契约测试 · PHPStan Level 5 · `strict_types=1` 覆盖率棘轮 · `ruff` · 故事线/设计护栏 · `gitleaks` 零泄露扫描 | [ci.sh](scripts/ci.sh) · [check-platform-contracts.php](scripts/check-platform-contracts.php) |
| **跨语言 SDK 零依赖** | 官方提供纯标准库 Python / TypeScript / PHP 插件 SDK 与脚手架，CI 每次自动执行三语言 ForwardAuth 与 HMAC 互验 | [sdk/README.md](sdk/README.md) · [PLUGIN-PLATFORM-RFC.md](docs/PLUGIN-PLATFORM-RFC.md) |

### 30 秒开发一个跨语言插件

不需要写一行 PHP，用你最顺手的 Python 或 TypeScript 就能把工具或 AI Agent 接入 OpenFlow 后台菜单、权限体系、AI 网关与事件总线：

```bash
# 1. 生成 Platform v3 跨语言插件骨架（支持 --lang=python | ts | php，或 --runtime=client）
php bin/of plugin new my-growth-agent --runtime=service --lang=python --area=insight

# 2. 按 RFC-003 规范自动校验清单、权限、能力槽与路由防撞车（0 错误即可接入）
php bin/of plugin validate plugins/my-growth-agent

# 3. 平台日常运维 CLI（全部支持 --json 输出，Agent 友好）
php bin/of migrate up                   # 幂等执行数据库版本化迁移（SQLite / PostgreSQL）
php bin/of events stats                 # 查看 EventBus 驱动（file_outbox / redis_streams）与死信队列
php bin/of auth rotate-secret           # 零停机双活轮换 ForwardAuth 内部网关密钥
php bin/of plugin migrate plugins/old   # 将旧版 v2 plugin.json 一键平滑升级为 v3
```

---

## 快速开始

> **先体验再决定**：[nownexts.com](https://nownexts.com) 本身就运行在 OpenFlow 上，你可以直接体验真实前台、能力地图与开发者中心。

### 方式一：Docker 单容器极速启动（推荐 · 零外部依赖）

```bash
git clone https://github.com/sevenaaaaaaaaa/openflow.git && cd openflow
docker compose up -d
# 访问 http://127.0.0.1:8080/setup-wizard.php 完成 1 分钟初始化
```

### 方式二：按需叠加平台基础设施与 Flow 生态（Docker Compose Profiles）

随着业务增长，无需迁移数据，一行命令按需叠加异步 Worker、Caddy ForwardAuth 网关、Redis Streams、PostgreSQL 或任意 Flow 家族引擎：

```bash
# 叠加常驻事件 Worker + Caddy 网关 + Redis Streams + PostgreSQL
docker compose --profile worker --profile gateway --profile queue --profile postgres up -d

# 或一键拉起包含 Flow 家族 Sidecar 的完整生态栈
docker compose --profile flow-all up -d
```

### 方式三：本机 10 秒零依赖预览（仅需 PHP 8.1+，无需 MySQL / Redis / Node）

```bash
php -S 127.0.0.1:8080 router.php
```

- 完整部署方案选型（Docker / Apache / Nginx / NAS / 宝塔与 1Panel）：[部署指南索引](docs/guides/README.md)
- 从零到上线验收：[快速开始](docs/guides/quickstart.md) · [上线五项验收清单](docs/guides/go-live-checklist.md) · [部署总指南](docs/DEPLOYMENT.md)

---

## 开源与商业化方案

### 为什么我们要推进 OpenFlow 的商业化？

我们想把话说在明处：

1. **我们坚持对 OpenFlow 核心及全部 Flow 家族产品保持开源。** 你随时可以免费克隆、私有部署、二次开发，数据与代码永远在你手里。
2. **OpenFlow 的商业化，不是为了给开源功能上锁，而是为了给整个开源家族与社区插件建立可持续的「生存与孵化空间」。**
   单靠个人用爱发电，开源工具很难走过三年。我们通过 OpenFlow 提供省心的云托管、企业私有化交付、专属集成与生态服务获得健康现金流，反哺整个 Flow 家族的长期迭代，同时也让外部开发者基于 Platform v3 打造的开源/商业插件能够直接触达真实付费用户，形成正向循环。
3. **欢迎所有开发者共建生态**：无论你写 Python、TypeScript、Go、Rust 还是 PHP，都可以用 30 秒脚手架把自己的垂直工具或 AI Agent 接入 OpenFlow，或通过 [nownexts.com/developers](https://nownexts.com/developers) 提交开源项目自动适配上架。

| 方案 | 价格 | 你买到的是什么 | 适合谁 |
|---|---|---|---|
| **开源自部署（MIT）** | **¥0 · 永久** | 完整开源核心能力 + Platform v3 插件底座 + MCP/OpenAPI + 自带模型 Key | 开发者、技术型一人公司、强数据合规团队 |
| **云托管 · 个人版** | **¥99 / 月**（年付 ¥990） | 零运维开箱即用 + 自动备份/HTTPS + 含基础模型额度 + 随时全量导出数据 | 专注业务与内容、不想碰服务器的超级个体 |
| **云托管 · 增长版** | **¥299 / 月**（年付 ¥2,990） | 多席位 RBAC 协作 + 更高额度 + 优先支持 + 官方 Flow 引擎快捷开通 | 2–5 人精干增长团队与工作室 |
| **企业私有化 / 定制** | **按需报价** | 私有集群部署（PG + Redis + Caddy 网关）+ 专属插件/企业系统集成 | 有合规审计与定制集成要求的组织 |

> 付费买的是**省下你的运维时间与托管服务**，不是靠阉割开源版逼你升级。完整对比见 [nownexts.com/pricing](https://nownexts.com/pricing) · [预约 30 分钟诊断](https://nownexts.com/consultation)。

---

## 愿景、开源初心与路线图

### 理念与愿景

**林下（Understory）**，是森林树冠之下不起眼、却托举整片森林生命力的那一层。一人公司、独立创作者、开源开发者与小团队也是如此。

我们的愿景很朴素：**让没有庞大团队的人，今天就能用上一套开放、模块化、由 AI 协力运转且完全属于自己的增长操作系统。**
OpenFlow 守住「极简、稳定、开放」的 L0 内核纪律——未来凡是「关掉它系统依然完整」的新垂直能力，一律做成独立开源插件与社区共建，绝不把核心做成封闭臃肿的商业黑盒（详见 [平台长期演进与治理规范](docs/PLATFORM-EVOLUTION-GOVERNANCE.md)）。

### 公开路线图（诚实区分「已验证落地」与「下一步」）

| 阶段 | 状态 | 核心里程碑 |
|---|---|---|
| **v2.5 · 行动脊柱与 TIPS 闭环** | ✅ 已落地 | 今日主线、AI 岗位交班、统一「人」对象 CDP、对话式 BI、48 区块构建器、课程/直播/活动打通、<!--m:mcp_tools-->23<!--/m--> 个 MCP 工具 |
| **Platform v3.0–3.1 · 开放插件平台底座** | ✅ 已落地 | 三类运行时（`service`/`client`/`php-inproc`）、11 件官方家族插件协议贯通、统一 AI Gateway、Redis Streams / PostgreSQL 双模适配、插件独立存储、ForwardAuth 双活轮换、`/api/v1/*` 契约信封、Python/TS/PHP SDK 与 CI 契约棘轮 |
| **Phase Next · 极致上手与插件瘦身** | 🚧 推进中 | 首登 3 步零摩擦向导与行业场景模板库；将企微/飞书审批与 Bot（`connector-feishu-wecom`）、数仓导出（`warehouse-sync`）、广告归因回传（`ads-bridge`）模块化为官方 L1 插件；公开 MCP 接入示例与互动文档 |
| **Phase Horizon · 开发者生态与智能协同** | 🔭 规划中 | 官方多 Agent 技能包（`loop-agent-pack`）与 B2B 客户门户插件（`tob-portal`）；社区插件市场孵化与创作者分润机制；PostgreSQL `pgvector` 原生知识检索；Studio 桌面套件与全线 Flow 引擎的本地-云端无缝联动 |

---

## 适合谁与诚实边界

主动说出边界，比含糊其辞更能赢得信任。

| 最适合使用 OpenFlow 的人 | 坦诚说，暂时不适合的场景 |
|---|---|
| 一个人或 2–5 人运营的公司、个人品牌、咨询与知识工作室 | 已有成熟市场部 + 数据团队的中大型企业（对你们属于重复建设） |
| 靠内容、GEO/SEO、课程、数字产品或专业服务获客的团队 | 需要超重型多级跨部门 ERP/审批流的传统集团 |
| 重视数据主权、希望用 AI 与开源生态长期复利的开发者与创业者 | 追求纯艺术级像素动画定制的品牌展示型官网 |

**我们坚持的工程诚实边界：**
- **AI 产出皆为草稿与建议**：高风险写操作（发布、群发、调价、退款）必须人工确认。
- **区分为「已实现 / 已验证」与「演进方向」**：`SelfEvolve` 自动体检并产出可核验改进清单，不会未经授权私自改你的代码；没有真实客户授权数据前，绝不编造「提升 X%」的营销口径。
- **生产部署建议**：Serverless 平台仅适合静态演示，生产环境请使用 Docker 或标准 Linux/NAS 服务器部署。

---

## 产品矩阵

**林下 Understory 三层十二件开源产品家族**——每件都是独立产品，能单独安装、单独见效；彼此通过公开 API 与 OpenFlow Platform v3 互通，**拔掉任何一个，其余照常运行**。

> 命名口径见 [docs/NAMING.md](docs/NAMING.md)：中文名是品牌名，代码/仓库与技术文档使用拉丁名。我们坚持对 Flow 家族全部产品保持开源，欢迎给感兴趣的单品点 Star、提 PR 或独立部署使用。

### 第一层 · 入口层：开放增长操作系统内核

| 产品 | 技术栈 | 一句话定位 | 适合谁 | 直达入口 |
|---|---|---|---|---|
| **开务 OpenFlow** | `PHP 8` · `SQLite / PG` · `Platform v3` | 内容、CDP、自动化触达、交易变现与多语言插件生态合一的增长操作系统内核 | 想一套配齐并作为矩阵中枢的一人公司、小团队与开发者 | [产品页](https://nownexts.com/product/openflow) · [GitHub](https://github.com/sevenaaaaaaaaa/openflow) · [快速开始](#快速开始) |

### 第二层 · 进阶层：开源 Flow 家族（单点更深 · 坚持开源 · 独立可用）

| 产品 | 技术栈 | 一句话定位 | 适合谁 | 直达入口 |
|---|---|---|---|---|
| **风媒 MFlow** | `Python` | AI 多语内容生产、三轮质检门禁与多平台分发引擎；不换 CMS，不锁模型 | 内容创作者、GEO 运营、电商卖家 | [产品页](https://nownexts.com/product/mflow) · [GitHub](https://github.com/sevenaaaaaaaaa/mflow) · [在线体验](https://nownexts.com/mflow/) |
| **魔块 WebsFlow** | `Node / JS` | 面向投放的高转化落地页工场：可视化出页、上线、看数据、放量当天闭环 | 广告投手、活动运营、独立站卖家 | [产品页](https://nownexts.com/product/webs-flow) · [GitHub](https://github.com/sevenaaaaaaaaa/websflow) · [在线体验](https://nownexts.com/webflow/) |
| **触级 UserLoop** | `Python` | 独立全域营销数据中枢：埋点、实名合并、动态分群与旅程触达，对接任意 MA | 多平台运营团队、代理商 | [产品页](https://nownexts.com/product/userloop) · [GitHub](https://github.com/sevenaaaaaaaaa/userloop) |
| **洞澜 inFlow** | `Python` | 替你盯外部世界的情报增长站：趋势、舆情、竞品监控，每日输出可执行情报 | 品牌方、内容策划、市场研究 | [产品页](https://nownexts.com/product/inflow) · [GitHub](https://github.com/sevenaaaaaaaaa/inflow) |
| **芭乐 Pay · PayFlow** | `PHP 8` | 一行代码嵌进任何页面：统一收款、订阅续费、优惠券与老带新分佣结算 | 创作者、独立开发者、SaaS 主理人 | [产品页](https://nownexts.com/product/payflow) · [GitHub](https://github.com/sevenaaaaaaaaa/payflow) |
| **林下学院 LearnFlow** | `PHP 8` | 课程与训练营交付工作台：开营节奏、进度打卡、作业测验与证书一处管完 | 讲师、教练、训练营主理人 | [产品页](https://nownexts.com/product/learnflow) · [GitHub](https://github.com/sevenaaaaaaaaa/learnflow) |

### 第三层 · 工作台层：Studio 桌面套件（本地优先 · 隐私可控 · 与家族打通）

| 产品 | 技术栈 | 一句话定位 | 适合谁 | 直达入口 |
|---|---|---|---|---|
| **鹿蕊 Litmus** | `Rust` | AI 原生本地知识 OS：人随手记、AI 帮你建，知识永远是磁盘上的普通 Markdown | 知识工作者、开发者、研究者 | [产品页](https://nownexts.com/product/litmus) · [GitHub](https://github.com/sevenaaaaaaaaa/litmus) · [下载](https://github.com/sevenaaaaaaaaa/litmus/releases/latest) |
| **松萝 Liana** | `Rust` | 隐私优先跨平台输入法：按键永不离开设备，零遥测，支持同步个人知识库词条 | 重隐私人群、重度文字效率用户 | [产品页](https://nownexts.com/product/liana) · [GitHub](https://github.com/sevenaaaaaaaaa/liana) · [下载](https://github.com/sevenaaaaaaaaa/liana/releases/latest) |
| **成章 ConFlow** | `Python` | 视频转可发布文章与 30 套主题可放映幻灯片（引擎已同步并入 Litmus「加工」） | 知识博主、内容团队、教育者 | [产品页](https://nownexts.com/product/conflow) · [Litmus 内打开](https://nownexts.com/litmus/) · [引擎仓库](https://github.com/sevenaaaaaaaaa/V2HTML) |
| **林可兔 LinkTo** | `Desktop` | 本地数据 AI 邮件与通知审批工作台：降噪分类、摘要起草、一键确认发布 | 邮件重度用户、商务与运营负责人 | [产品页](https://nownexts.com/product/linkto) · [GitHub](https://github.com/sevenaaaaaaaaa/linkto) · [下载](https://github.com/sevenaaaaaaaaa/linkto/releases/latest) |
| **零真 ZeroZen** | `Browser Ext` | 跨浏览器广告净化与网页剪藏扩展：本地规则拦截，一键剪藏素材直通知识/选题库 | 所有浏览器用户、内容搜集者 | [产品页](https://nownexts.com/product/zerozen) · [GitHub](https://github.com/sevenaaaaaaaaa/zerozen) · [下载](https://github.com/sevenaaaaaaaaa/zerozen/releases/latest) |

### 常见组合：按你的当下需求直接起步

| 你的当下场景 | 推荐组合（零前置依赖） |
|---|---|
| 想要一整套增长底座，数据与账号全在一处 | **OpenFlow**（单容器起步，按需开启其他插件） |
| 只缺收款 / 只缺投放落地页 / 只缺行业情报 | 直接单用 **PayFlow** / **WebsFlow** / **inFlow** |
| 广告投放 → 高转化承接 → 收款 → 数据沉淀 | **WebsFlow** + **PayFlow** + **UserLoop** |
| 一个人运转专业编辑部与多语 GEO 矩阵 | **inFlow** + **MFlow** + **UserLoop** + **ZeroZen** |
| 卖课、开训练营、沉淀私域社群与复购 | **LearnFlow** + **PayFlow** + **OpenFlow** |

> **从 OpenFlow 开始，因为门槛最低；在 Flow 里变深，因为单点更强；用 Studio 工作，因为整个生态终将长在每个人的桌面上。** 三层全景见 [nownexts.com/product](https://nownexts.com/product)。

---

## 常见问题

<details>
<summary><b>不懂代码能用吗？</b></summary>

可以。内容发布、落地页搭建、CDP 画像、自动化触达、收款与课程交付全部支持可视化操作；同时为工程师完整保留 OpenAPI 3.1、Webhook、23 个 MCP 工具、CLI 与多语言插件 SDK。
</details>

<details>
<summary><b>可以只用某一件产品，而不装 OpenFlow 吗？</b></summary>

完全可以。12 件产品都是独立仓库、独立可用，不强制先装任何母体系统；未来需要统一账号、数据与 AI 预算时，可通过标准公开 API 平滑并入。
</details>

<details>
<summary><b>AI 模型要额外收费吗？不配模型能跑吗？</b></summary>

开源版接入你自己的模型 Key（支持主流 OpenAI 兼容接口），费用直接付给模型厂商，并内置 `AiBudget` 按租户/插件预算熔断；云托管版含月度额度。不配置任何模型也可以正常建站、收线索、跑自动化与交易，只是不自动写稿。
</details>

<details>
<summary><b>数据存在哪里？如何避免厂商锁定？</b></summary>

自部署时，全部代码与数据 100% 落在你自己的服务器（SQLite / JSON 或你自管的 PostgreSQL），无任何云端回传，打包 `./data` 与 `./uploads` 即可完成全量备份迁移；云托管版同样支持随时全量导出。
</details>

<details>
<summary><b>如何参与贡献或发布自己的插件？</b></summary>

阅读 [CONTRIBUTING.md](CONTRIBUTING.md) 与 [RFC-003 Platform v3 规范](docs/PLUGIN-PLATFORM-RFC.md)，运行 `php bin/of plugin new` 即可在 30 秒内生成 Python / TypeScript / PHP 插件骨架。你也可以直接在 [nownexts.com/developers](https://nownexts.com/developers) 提交你的开源仓库参与生态共建。
</details>

---

## 文档导航与社区共建

<details>
<summary><b>展开完整文档索引（架构 / 部署 / 插件开发 / 治理规范）</b></summary>

- **快速上手与部署**：[使用指南](docs/USAGE-GUIDE.md) · [部署总指南](docs/DEPLOYMENT.md) · [多环境部署索引](docs/guides/README.md) · [功能总附录](docs/APPENDIX-FEATURES.md)
- **平台架构与插件开发**：[Platform v3 协议规范 (RFC-003)](docs/PLUGIN-PLATFORM-RFC.md) · [长期演进与治理规范](docs/PLATFORM-EVOLUTION-GOVERNANCE.md) · [多语言 SDK 手册](sdk/README.md) · [插件开发指南](docs/PLUGIN-DEV.md) · [MCP 接入指南](docs/MCP-SETUP.md)
- **产品理念与贡献**：[产品北极星](docs/VISION.md) · [功能地图](docs/PRODUCT-MAP.md) · [贡献指南](CONTRIBUTING.md) · [变更日志](CHANGELOG.md)

</details>

- **官网与社区**：[nownexts.com](https://nownexts.com) · [增长社区](https://nownexts.com/community) · [林下学院](https://nownexts.com/academy) · [开发者中心](https://nownexts.com/developers)
- **问题反馈与交流**：[GitHub Issues](https://github.com/sevenaaaaaaaaa/openflow/issues) · [GitHub Discussions](https://github.com/sevenaaaaaaaaa/openflow/discussions) · `hello@nownexts.com`
- **开源协议**：OpenFlow 以 [MIT License](LICENSE) 开源；家族其他产品的开源协议详见各自仓库。

<p align="center">
  如果这个项目或林下家族的某件开源工具帮到了你，欢迎点一颗 ⭐ <b>Star</b> 支持我们与更多生态开发者同行。<br>
  <sub>林下 Understory 出品 · <a href="https://nownexts.com">nownexts.com</a></sub>
</p>
