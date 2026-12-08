# 林下 Understory × OpenFlow 总控运营与研发手册（2026-12）

> **定位**：林下 Understory 品牌与 OpenFlow 产品矩阵的**总控操作手册**。
> 覆盖六件事：**整体与单品定位深挖** · **`nownexts.com` 全站页面分类与优化** · **GitHub 介绍与 README 统一规范** · **版本治理与多仓开发规范** · **12 件产品路线图** · **全站 Deck / PPT 资产场景规划**。
>
> **事实纪律**：一切数字、版本与现状均来自本地仓库代码、`php scripts/metrics.php`（2026-12-03 输出）与 GitHub 实时元数据核验，严格遵守 [`docs/FACTBASE-2026-11.md`](../FACTBASE-2026-11.md) 与 [`docs/GTM.md`](../GTM.md) §2 护栏（✅ 已核验 / ⚠️ 口径冲突 / ○ 缺口待拍板）。

---

## 导读：相对 2026-11-23 史实底座的 10 项最新校准（2026-12-03 核查）

在展开本手册前，先把 11-23 到 12-03 之间仓库与线上发生的新变化、以及本次深挖新发现的口径漂移一次对齐：

| # | 项目 | 旧口径 / 11-23 状态 | 2026-12-03 核验事实 | 处置 |
|---|---|---|---|---|
| 1 | **OpenFlow 战略定位深化** | 入口层 all-in-one | **入口基座 + 家族总控（Hub）**；`lib/FamilyRegistry.php` 已落地（12 件注册表接口层）；进入「收钱」商业化阶段 | 以 `FamilyRegistry` + `TASKS.md` 为准 |
| 2 | **支付与订阅底座** | OpenFlow 自带支付与续费 | 12-02 代码核查确认 OpenFlow 内置 `PaymentChannel` / `SubscriptionSystem` 不可用于生产收款，**已拍板全线并轨 PayFlow** | 不修 OpenFlow 伪代扣，统一走 PayFlow |
| 3 | **OpenFlow 核心指标** | 243 类库 / 170 测试 | **197 后台页 / 121 API / 23 MCP / 244 类库 / 171 测试 / 9 插件 / 80 前台页**（`metrics.php` 12-03） | 跑 `php scripts/metrics.php --sync` 同步 |
| 4 | **定价口径冲突 ⚠️** | `FACTBASE` 写「官网暂无价格表」 | `pricing.php` 与 `README.md` 已公开写明「个人版 ¥99/月、增长版 ¥299/月」；`TASKS.md` 标为「草案待校准」 | 需拍板最终价并统一 `pricing.php` / `README` / `FACTBASE` / `pitch/` |
| 5 | **README 署名证言冲突 ⚠️** | `FACTBASE` §3.3 写「无授权客户案例」 | `README.md` L208-215 出现「林之然，播客主理人」「沈亦舟，财税咨询」两条署名证言 | 核实是否真实授权；无授权则立即撤换为可核验自用证据 |
| 6 | **官方联系邮箱分裂 ⚠️** | 不统一 | `includes/site-footer.php` 写 `hello@openflow.dev`；`README.md` 写 `hello@nownexts.com` | 统一为单一邮箱（推荐 `hello@nownexts.com`） |
| 7 | **Studio 仓版本已前进** | Litmus 0.34.1（五模式） | **Litmus v0.36.0**（GitHub 描述写七模式）、**Liana v0.39.0**（292 项内核测试，README 徽章仍写 215）、**LinkTo v0.8.0**、**ZeroZen v0.9.4** | 更新 `FACTBASE`、README 徽章与官网产品页 |
| 8 | **旧品牌「芭乐派」与旧代号残留 ⚠️** | 宣称已清零 | `payflow/README.md`、`V2HTML/README.md` 仍写「芭乐派」；`zerozen/README.md` 仍写 `ThirdC/V2HTML/InputFlow`；`litmus` GitHub homepage 仍指 `nownexts.com/thirdc/` | 纳入第三章 P0 批量清零 |
| 9 | **GitHub 门面缺口 ⚠️** | 未系统审计 | Flow 家族 6 仓 + V2HTML 的 GitHub Release 全为 **0**；OpenFlow 3 个 Release 全为 **Draft**；5 仓缺根目录 `LICENSE`；10 仓缺 `homepageUrl` 与 `topics` | 纳入第三、四章 P0/P1 整改 |
| 10 | **品牌与个人 App 边界未切割 ⚠️** | `sevenaaaaaaaaa` 下共 19 公开仓 | 除 12 件林下商业矩阵外，还有 4 件个人效率桌面 App（SeeWow / Awake / Leapin / WanFlow）+ 3 件历史实验仓 | 见第一章 §1.2 资产边界切割 |

---

## 第一章：整体定位与产品矩阵深挖（一切工作的前提）

### 1.1 为什么林下 Understory × OpenFlow 能成立（底层定位模型）

市面上的增长软件（HubSpot、Marketo、Salesforce、GA4/神策、WordPress/Webflow、Segment）有一个共同的隐含前提：**假设客户有一支分工明确的市场、销售、数据、研发团队**，软件本质上是「多人协作工具」。

当一人公司（OPC）、创作者、超级个体或 3–5 人小组织把这些工具买齐，得到的不是一支团队，而是**五个等着人来喂、互相割裂的后台**。

> **终极定位一句话**：
> **别人的增长工具，默认你有一支团队。林下 Understory 做的，是给没有团队的人的那一套。**

#### 品牌与产品的双轨关系（严禁混用）

| 载体 | 正确署名 | 承担角色 | 对外语义 |
|---|---|---|---|
| **林下 Understory** | 主品牌 / 矩阵母品牌 | 增长方法论（TIPS）、社区、学院、课程、12 件产品生态 | 「讲怎么干、凝聚同类人、代表完整矩阵」 |
| **OpenFlow（开务）** | 开源底座 / 入口层产品 + **家族总控 Hub** | MIT 开源增长操作系统、账号真源（`MatrixTicket`）、家族注册表（`FamilyRegistry`） | 「让你今天就能跑起来的系统与代码底座」 |
| **Flow 家族（6 件）** | 独立进阶单品 | 按细分职能单点打穿，各自独立可用、单独收费 | 「不是 OpenFlow 的模块，而是按需变深的专业工具」 |
| **Studio 套件（5 件）** | 本地优先工作台与引流品 | 长在桌面与浏览器里的日常工具，未来打通全部 Flow | 「零门槛免费/开源引流面 + 矩阵的桌面入口」 |

#### 战略底座四支柱（对外可核验、不可动摇）

1. **TIPS 业务闭环**：Touch（触达）→ Insight（洞察）→ Personalize（个性化）→ Sell（成交）→ 真相回流 Insight。它既是站点导航与产品分层依据，也是 Agent 的推理边界。
2. **Flow（手动挡）× Loop（自动挡）双范式**：确定性 SOP（交易/交付/合规）走 Flow；探索性增长目标走受控 Loop（Goal + State + Skills + Harness + Policy + 人审闸门）。**挡位可换，方向盘永远在人手里。**
3. **四个硬承诺（不变量）**：
   - OpenFlow 核心永久 MIT 开源（可商用/二开/自托管）；
   - 数据 100% 在用户自己服务器（PHP + JSON/SQLite，无云端强制回传）；
   - 矩阵只走公开 API / HMAC / MCP 互通，**拔掉任何一件，其余照常运行**；
   - AI 不可用时核心业务照常跑（优雅降级，绝不白屏）。
4. **主动声明边界（建立技术圈信任）**：**不服务已有成熟市场团队与数据团队的中大型公司**；不做重型通用 BI / 多人复杂审批 ERP；不编造「提升 X%」「唯一/最强」与未授权 Logo 墙。

#### 2026-11-29 起的商业化定位演进（从「做产品」转向「收钱」）

- **OpenFlow 自身**：开源版做口碑与技术入口；商业变现走 **「服务立刻卖（1v1 诊断 / 陪跑实施）+ 云托管订阅（个人版 / 增长版）+ 私有化按需报价」**。
- **收款统一底座**：不再维护 OpenFlow 内置半成品支付/续费逻辑，全矩阵账单、订阅、续费重试与分销佣金**统一并轨 PayFlow**。
- **家族产品独立造血**：每件 Flow 产品深耕自己细分市场（优先开卖候选：WebsFlow + LearnFlow，inFlow 已有首个付费客户），OpenFlow 后台逐步承担「家族总控台（增强开关 + SSO 跳转）」角色。

---

### 1.2 GitHub 账号下全部仓库的资产边界切割（19 仓三分法）

目前 `sevenaaaaaaaaa` 账号下有 19 个公开仓库 + 1 个私有同步仓。如果不切割，外部开发者与客户点进 GitHub 主页会觉得「什么都做、定位发散」。必须明确**三层资产边界**：

| 资产池 | 包含仓库 | 定位与对外口径 | GitHub 治理动作 |
|---|---|---|---|
| **① 林下 Understory 商业增长矩阵（12 件）** | `openflow` / `mflow` `websflow` `userloop` `inflow` `payflow` `learnflow` / `litmus` `liana` `V2HTML(ConFlow)` `linkto` `zerozen` | **主战资产**。严格按三层定位展示在 `nownexts.com/product` 与 `openflow/README.md`，统一视觉、命名与 API 互通 | 全部补齐主页 URL、Topics、LICENSE、Release、统一 README 回链 |
| **② SevenO 个人效率 / 生活桌面 App 线（4 件）** | `SeeWow`（跨平台私人影院）、`awake`（macOS 高品质音乐播放器）、`Leapin`（macOS 网络网关）、`wanflow`（家庭照片整理台） | **创作者个人独立作品线**。与林下 B2B/OPC 增长业务无直接耦合，**不放进林下产品矩阵与企业 Pitch**，但体现创作者极客工程力 | 在 GitHub description 中去掉混淆命名，标注 `SevenO Indie App`，Profile README 单列「独立生活应用」分区 |
| **③ 历史实验 / Fork 归档仓（3 件）** | `NotionNext`、`best-knowledge`、`obdisian-flowershow` | 早期实验或外部 Fork，**永不计入矩阵** | 建议在 GitHub 设为 **Archive（归档）** 或私有，避免访客误判 |

---

### 1.3 林下 12 件产品逐件精准定位卡片

> 严格执行「人群独立 + 零母体依赖 + 数据模型级体量」原则（`PRODUCT-MATRIX.md` §6），每件产品不内耗、不互称「某产品模块」。

#### 第一层 · 入口基座 + 家族总控（1 件）

| 产品 | 精确一句话定位 | 核心 ICP | 切入痛点（Wedge） | 替代对象 / 竞品参照 | 商业化角色 | 与矩阵的关系 | 当前定位冲突 / 纠偏 |
|---|---|---|---|---|---|---|---|
| **开务 OpenFlow** (`openflow`) | 面向一人公司与小团队的开源增长操作系统（TIPS 四力 + Flow/Loop） | OPC、独立顾问、知识博主、2–5 人无专职增长小团队 | 买五个 SaaS 变成五份苦差；想要一套自己托管、数据在一处且 AI 能帮着干活的系统 | WordPress + HubSpot + 轻量 CRM + 课程站拼接方案 | **总入口 + 服务/托管订阅核心收入源** | 账号真源（`MatrixTicket`）与家族总控（`FamilyRegistry`）；独立跑通全链路，需要单点深度时平滑接 Flow | 需把「服务 + 托管定价」与 `FACTBASE` 对齐；不再把内置半成品支付当卖点（改走 PayFlow） |

#### 第二层 · 进阶层 Flow 家族（6 件）

| 产品 | 精确一句话定位 | 核心 ICP | 切入痛点（Wedge） | 替代对象 / 竞品参照 | 商业化角色 | 与 OpenFlow 互通点（规划/已通） | 当前定位冲突 / 纠偏 |
|---|---|---|---|---|---|---|---|
| **风媒 MFlow** (`mflow`) | 面向 GEO 时代的治理化内容生产与多平台分发引擎（信号 → 生产 → 质检 → 分发 → 回流） | 内容驱动型 SaaS、跨境独立站、多语言内容营销者、一人编辑部 | 人工日产 1–2 篇覆盖不了非品牌词；无治理 AI 批量写就是垃圾农场；需要让品牌进入 AI 回答引用 | Jasper / SurferSEO / 人工写手团队 | **高客单私有化 / 托管内容工厂** | 接收 inFlow 选题信号；接 OpenFlow 草稿箱与内容日历；发布回流 UserLoop 归因 | ⚠️ README 完全缺失林下品牌与矩阵回链；对外引用 8,200 篇须标注「内部计数」 |
| **魔块 WebsFlow** (`websflow`) | 面向投放的落地页工场：出页、上线、看数据、千人千面、放量当天闭环 | Meta / TikTok / Google 投手、DTC 卖家、活动运营 | 投流等不起研发排期；需要以小时计出单页、挂像素/UTM、按人群定向与 A/B 测转化 | Unbounce / Instapage / Framer 投放页 | **高频刚需 SaaS（优先开卖 P1：¥39/月、¥390/年）** | 转化表单直连 UserLoop / OpenFlow CRM；页面内嵌 PayFlow 一行收款 | ⚠️ **严重冲突**：GitHub 描述仍写「官网 / H5 / 线上 PPT / 互动故事」，与「只做投放落地页、不做全站官网」冲突，必须立刻改齐 |
| **触级 UserLoop** (`userloop`) | 独立的全域营销数据与 AI Native MA 中枢（自收数 → 身份合并 → 旅程断点 → 频控/STO 触达 → 验证） | 多平台运营团队、跨境品牌、代运营/代理商 | 外部 CDP 贵且与 MA 割裂；跨渠道群发骚扰拉高退订；想把行为数据直接转成带验证的自动触达 | Segment + Customer.io / Braze（轻量开源替代） | **中客单团队订阅 / 私有化数据引擎** | 汇聚 WebsFlow/OpenFlow/LearnFlow 事件；消费 inFlow 洞察；回流分群与画像 | 0.x 阶段，需提升线上实名识别率（当前 3.4%）；版本与 `pyproject.toml` 严重脱节 |
| **洞澜 inFlow** (`inflow`) | 外部情报驱动的增长决策站：每条洞察强制携带推荐动作，14 天窗口验证效果 | 品牌市场研究、增长策略师、内容策划、投研型团队 | 舆情/竞品工具只给报表不给动作；不知道「所以今天该干什么」，也无法复盘建议准不准 | Brandwatch / Meltwater / Semrush 情报（轻量自托管版） | **已跑通商业交付（首个付费客户），高毛利交付 + 未来自助版** | `plugins/insight-flow/` 双向打通 OpenFlow 选题库；调 MFlow 建稿；推 UserLoop 建 Loop | 严禁泄露首个付费客户名与金额；区分「12 实装源」与「40+ 选型清单」 |
| **芭乐 Pay PayFlow** (`payflow`) | 一行 `<script>` 嵌进任何页面的轻量商业变现引擎（收款 + 订阅重试 + 裂变分佣 + 自动发货） | 独立开发者、知识付费创作者、数字产品卖家、开源作者 | 只要「能收钱 + 自动发货 + 分销」，不想上整套重型电商或增长系统 | Gumroad / LemonSqueezy / Paddle（自托管零抽佣替代） | **全矩阵统一收款基础设施 + 独立开源引流/服务品** | 承接 OpenFlow / WebsFlow / LearnFlow 全部结账、续费、退款 Webhook；订单事件回流 UserLoop | ⚠️ 须诚实声明「支付宝/微信通道代码就绪但商户凭证待联调，生产当前跑通人工确认」；清理 README 里的「芭乐派」 |
| **林下学院 LearnFlow** (`learnflow`) | 讲师与训练营主理人的零依赖课程交付引擎（写课 → 上课进度 → 作业打卡 → 测验证书 → 训练营） | 讲师、教练、训练营主理人、垂直知识 IP | 卖完课后的「开营/催作业/防盗链/发证书/看漏斗」是最耗人的时间黑洞；不想交平台重佣 | 小鹅通 / Kajabi / Skool（自托管替代） | **优先开卖 P2（独立部署/托管 + R.B.E 自家标杆）** | 收款与撤权已与 PayFlow 联调；学习事件推 UserLoop 做召回；上新通知 MFlow | 自家 R.B.E 训练营是强证据；缺外部讲师可署名案例 |

#### 第三层 · 工作台层 Studio 套件（5 件）

| 产品 | 精确一句话定位 | 核心 ICP | 切入痛点（Wedge） | 许可协议 | 商业化角色 | 与矩阵的关系 | 当前定位冲突 / 纠偏 |
|---|---|---|---|---|---|---|---|
| **鹿蕊 Litmus** (`litmus`) | 本地优先的 AI Native 知识 OS：文件即真相，画布即界面，Agent 即同事（Rust 单二进制） | 知识工作者、研究者、开发者、OPC | 笔记软件把知识锁在黑盒数据库里，AI 读不到也产不出；想要 Markdown 真相 + 画布 + 双向 MCP | **AGPL-3.0**（⚠️ 必须与 MIT 分开说） | **桌面核心工作台 + 未来矩阵桌面总入口** | 已支持 Matrix SSO（`client_id=thirdc`）；吸收 ConFlow 加工能力；未来 Markdown 直供 OpenFlow 内容库 | ⚠️ GitHub homepage 仍指向 `/thirdc/`；描述「七模式」vs FACTBASE「五模式」需按 v0.36.0 实况统一 |
| **成章 ConFlow** (`V2HTML`) | 视频 ⇄ HTML 双向内容引擎：贴一条视频链接，产出结构化文章与可放映幻灯片 | 知识博主、研究/内容团队、教培 | 看完一小时好视频却没时间整理成图文和 PPT | MIT | **内容加工引擎（已并入 Litmus「加工」）** | 产物可推进 OpenFlow 草稿箱；主站产品页保留引流，运行入口归 Litmus | ⚠️ README 仍写「芭乐派」；主题数正文 30 vs 徽章 32；明确引擎归属与开发目录位置 |
| **松萝 Liana** (`liana`) | 隐私优先跨平台输入法：纯本地 Rust 引擎、零服务器、零遥测、局域网 P2P 同步 | 重隐私用户、开发者、高频文字创作者 | 商用输入法云端上传击键记录与广告弹窗 | **AGPL-3.0** | **极客口碑引流品 + 未来输入侧入口** | 松耦合独立运行；未来随手记经端到端同步沉淀入 Litmus | ⚠️ README 内核测试徽章仍写 215（实际 292）；诚实标注 iOS/Android 待真机验收、跨端传输 M3 未完成 |
| **林可兔 LinkTo** (`linkto`) | 本地优先的 AI 原生邮件工作台：智能分类降噪、摘要起草、Agent 记忆 | 邮件重度商务人士、独立顾问、出海创业者 | 每天收件箱混杂账单/客户/通知，云端 AI 邮件客户端隐私存疑且收费昂贵 | ⚠️ 缺 LICENSE 文件（需明确 MIT 或 AGPL） | **日常高频工具引流 + 未来 CRM 邮件入口** | 独立客户端；未来邮件往来与 OpenFlow CRM 联系人呼应 | ⚠️ GitHub 描述与 README 仍写「OpenFlow 家族邮件客户端」且缺矩阵回链，应改为「林下 Understory 产品矩阵」 |
| **零真 ZeroZen** (`zerozen`) | 跨浏览器广告与弹窗净化扩展：本地规则引擎 + 可选 AI 识别 + 媒体下载工具箱 | 所有桌面浏览器用户 | 网页广告/弹窗泛滥，主流拦截器商业化妥协 | MIT | **最宽漏斗免费引流品（诚实付费打赏）** | 零注册、零强制转化，代表矩阵「本地优先、诚实边界」的产品观 | ⚠️ README 定位段仍在写旧代号 `ThirdC/V2HTML/InputFlow`；加快 Chrome/Firefox/Safari 商店过审 |

---

### 1.4 客户组合打法（把「12 件」翻译成「5 种买法」）

对外沟通时，**不要一次塞给客户 12 个名字**，而是按客户当下痛点给出 5 套组合包：

1. **「先跑起来」一整套**：OpenFlow（开源自部署 / 云托管 ¥99 起）+ 1v1 增长诊断（¥199）
2. **「今天就要投流收钱」**：WebsFlow 落地页 + PayFlow 一行收款 + UserLoop 行为归因
3. **「一个人当编辑部」**：inFlow 外部情报 + MFlow 10 语 GEO 生产分发 + OpenFlow 官网沉淀
4. **「卖课与开训练营」**：LearnFlow 交付与训练营 + PayFlow 收款/分销 + MFlow 内容获客
5. **「桌面知识生产流」**：Litmus（内置 ConFlow 视频加工）+ Liana 输入 + LinkTo 邮件 → 一键供稿 OpenFlow

---

## 第二章：`nownexts.com` 主要页面梳理、分类与优化方案

经对 `router.php`、`sitemap.php`、根目录 80 个 PHP 页面、静态 HTML 页及 Apache Alias 挂载路径的全量盘点，`nownexts.com` 的全部页面分为 **8 大功能区**。

### 2.1 `nownexts.com` 全站页面分类总图

#### ① 品牌门面与商业转化区（营收核心漏斗）

| 路由 | 对应文件 | 核心职责（只回答一个问题） | 唯一主 CTA（规范） | 当前状态与问题 |
|---|---|---|---|---|
| `/` | `index.php` | 我是谁、能替无团队的你做哪一段 | `免费开始（开源）` / 底部预约诊断 | 骨架审计通过；需确认顶部导航收敛与角色入口 |
| `/pricing` | `pricing.php` | 开源免费与付费省时间怎么选 | 托管档 primary（当前跳 `/consultation`） | ⚠️ 需拍板最终定价；阶段 B 将「咨询开通」改为 PayFlow 自助结账 |
| `/enterprise` | `enterprise.php` | 组织/私有化交付怎么配合 | `申请方案` | 已有页面，缺公开报价区间与 SLA 框架说明 |
| `/consultation` | `consultation.php` | 30 分钟诊断与 1v1 陪跑带走什么 | `提交预约 →` | ⚠️ 静态扫描缺失显式 `<title>` / H1（依赖动态输出，需核查 SEO 元数据） |
| `/about` | `about.php` | 为什么做林下、操盘人背景与边界 | `看产品矩阵` / 开源入口 | H1 清晰，可补齐与 `FACTBASE` 一致的诚实边界链接 |
| `/lp/solo-growth.html` | `lp/solo-growth.html` | 移动端信息流投放承接（留手机号换手册） | 留资领取 | 已进 sitemap，需确认后台表单 `solo-growth-handbook` 已发布 |
| `/thank-you` | `thank-you.php` | 表单/咨询提交后的下一步承接 | — | 转化漏斗闭环页，可附 `/pitch/` 或快速开始入口 |

#### ② 产品矩阵与能力证明区（承接判断需求）

| 路由 | 对应文件 | 核心职责 | 当前状态与问题 |
|---|---|---|---|
| `/product` | `hub-products.php` | 三层十二件产品总览：我该从哪件开始 | 已统一 `understory_matrix_block()`；需核对是否仍残留「七件套」旧文案 |
| `/product/openflow` | `product.php` | OpenFlow 单品深度介绍 | 骨架审计通过；同步最新指标（197/121/23） |
| `/product/{slug}`（11 页） | `front-builder.php` (`builder-pages.json`) | `mflow` `webs-flow` `userloop` `inflow` `payflow` `learnflow` `litmus` `liana` `conflow` `linkto` `zerozen` | 后台可改；`/product/websflow` 保持 404；逐页清查是否残留旧别名/旧版本号；ConFlow 页明确标注「引擎已并入 Litmus」 |
| `/capability` | `hub-capabilities.php` | TIPS 四力 + 底座能力全景 | ⚠️ 静态检测 `<title>` 动态生成，需确认 SEO title 明确；与 `/capability/openflow` 分工清晰 |
| `/capability/openflow` & `/capability/{cap}`（7 页） | `capability.php` / `hub-capabilities.php` | `touch` / `insight` / `personality` / `sales` / `spine` / `engine` / `open` | 7 个能力二级页均在 sitemap 中 |
| `/changelog` | `changelog.php` | 公开迭代透明证明 | 需与 `CHANGELOG.md`（收口 2.6.0）保持同步 |

#### ③ 开发者与生态区（开源口碑与技术买家承接）

| 路由 | 对应文件 | 核心职责 | 当前状态与问题 |
|---|---|---|---|
| `/developers` | `developers.php` | 开放清单（MIT/API/MCP 23 工具/插件 SDK）+ 开源工具自助入驻 `#submit` | ⚠️ **未进顶部主导航**（仅在页脚与 sitemap），开发者找不到；缺对外版适配者指南与一键 API Key 闭环 |
| `/docs` | `docs.php` | 产品文档、使用指南、API 参考 | 需将 `docs/guides/`（快速开始/上线清单/排障/NAS/宝塔）突出放在首屏 |
| `/marketplace` | `marketplace.php` | Skill / 插件 / 主题 / 官方适配市场 | ⚠️ 静态扫描缺显式 `<title>`/H1；与 `/skill\|plugin\|theme\|pet/{id}`（`asset.php`）联动 |
| `/api/v1/docs` & `docs.json` | `api/v1/docs.php` | 机器可读 OpenAPI 文档 | 开发者核心证据 |
| `/mcp-server.php` | `mcp-server.php` | 23 个 MCP 工具服务端点 | 与 `lib/McpTools.php` 同源 |

#### ④ 学院、课程与 SEO 内容枢纽区（自然流量复利）

| 路由 | 对应文件 | 核心职责 | 备注 |
|---|---|---|---|
| `/academy` | `academy.php` | 学院总入口（文章/资料/播客/专题/工具聚合） | 顶部主导航项之一 |
| `/courses` & `/course/{slug}` | `courses.php` / `course-player.php` | New-1~4 基石课 + R.B.E 训练营与课程播放 | 与 LearnFlow 定位需明确边界：主站展示与导流，重交付走 LearnFlow |
| `/articles` & `/article/{slug}` | `articles.php` / `article.php` | 502+ 篇深度文章（含 7 语 hreflang） | SEO 核心自然流量池 |
| `/topics` & `/topic/{slug}` | `topics.php` | 按主题聚合的内容枢纽（Hub） | 已接入 sitemap |
| `/author/{name}` `/authors/{slug}` | `author.php` | 作者主页与 E-E-A-T 背书 | 强化 Seven 十年增长操盘背书 |
| `/downloads` & `/download/{slug}` | `downloads.php` / `download.php` | 白皮书、模板、清单下载（留资钩子） | 可承接 H5 与文章转化 |
| `/podcasts`、`/live`、`/events`、`/event/{slug}` | 对应 `.php` | 播客、直播间（含 `/live-overlay`）、线下/线上活动 | 音频与活动生态 |
| `/certificate/{no}` | `certificate.php` | 防伪结业证书核验页 | 学员口碑与社交传播凭证 |

#### ⑤ 免费工具、导航站与长尾获客区

| 路由 | 对应文件 | 核心职责 | 备注 |
|---|---|---|---|
| `/tools` | `tools.php` | 免费即用增长工具箱（SEO/Meta/LTV 计算等） | 高价值自然搜索入口 |
| `/utm-tool.html` | `utm-tool.html` | 独立静态 Ad URL / UTM 构建器 | 可从 `/tools` 与 WebsFlow 页交叉引流 |
| `/navigation` (+ `/compare` `/submit` `/{site}`) | `navigation*.php` / `nav-submit.php` | 增长/AI 导航站 + 多站对比 + 自助收录 | 长线 SEO 资产（GTM P3） |
| `/reviews`、`/search`、`/newsletter` | 对应 `.php` | 工具点评榜单、全站搜索、邮件订阅 | 留存与二次回访 |

#### ⑥ 社区、会员与交易服务区（应用内页）

| 路由 | 对应文件 | 核心职责 | 备注 |
|---|---|---|---|
| `/community` & `/community-post/{id}` | `community*.php` | 问答、交作业、晒增长数据 | 门派社区载体 |
| `/account` `/member` `/register` `/activate` `/messages` | `member.php` / `activate.php` / `messages.php` | 用户注册、个人中心、站内信 | 与 `MatrixTicket` SSO 联动 |
| `/shop` `/cart` `/pay` `/order-success` `/receipt` | 对应 `.php` | 站内商城与收据 | ⚠️ 交易收款正迁往 PayFlow，避免双套支付逻辑并行 |
| `/help` & `/help/{slug}` | `help.php` / `help-article.php` | 帮助中心 FAQ | 降低售后与部署咨询成本 |
| `/survey` `/nps` `/c/{t}` | `survey.php` / `nps.php` / `collab.php` | 问卷、NPS 调研、公开只读协作视图 | 运营工具页 |

#### ⑦ Deck / PPT、演示与报告交付区（详见第六章专项规划）

| 路由 | 对应文件 | 核心职责 | 收录策略 |
|---|---|---|---|
| `/pitch/` | `pitch/index.html` + PDF | 23 页旗舰客户方案 Deck | `noindex`（私发/提案用） |
| `/gtm-deck.html` | `gtm-deck.html` | 11 页品牌轻量介绍 Deck | `noindex`（破冰速览用） |
| `/gtm-onepager.html` | `gtm-onepager.html` | A4 可打印一页纸 | `noindex`（BD/线下用；⚠️ 3 个占位符待填） |
| `/decks/` | `sync-decks.sh` 生成 | 一人公司入门四课 PPT | `noindex`（内部预览/授课用） |
| `/deck/{id}` | `deck.php` (`slide-decks.json`) | AI 创作台生成的动态幻灯片 | 默认 `noindex`（可按场景开放） |
| `/r/{slug}` | `r.php` (`ReportHub`) | 四档鉴权报告中心 | 按项目鉴权（交付客户诊断报告） |
| `/b/{slug}`、`/s/{token}` | `front-builder.php` / `share.php` | 区块演示页（如 `/b/growth-os-tour`）、限时分享页 | 演示页可收录，分享页 `noindex` |

#### ⑧ 矩阵在线应用挂载 + 系统与遗留页治理

- **Apache Alias 挂载的矩阵在线应用**：`/mflow/`、`/webflow/`、`/userloop/`、`/inflow/`、`/payflow/`、`/learnflow/`、`/litmus/`、`/VTH/`（详见 `docs/DEPLOY-CONVENTIONS.md`；对外推荐客户用子域名，自用为便于管理与数据切割暂用路径别名）。
- **SEO / 机器协议页**：`/robots.txt`、`sitemap.xml`、`/llms.txt`（GEO 关键入口）、`/feed.xml`、`/404.php`、`/privacy.html`、`/terms.html`。
- **⚠️ 需清理或严格管控的遗留/内部页面**：
  - `capability.html`（静态旧版能力页，与 `capability.php` 重复，无 `noindex`）→ 建议 301 重定向至 `/capability` 或删除；
  - `openflow-console.html`（静态演示后台，无 `noindex`）→ 加 `noindex` 或并入 `/demo` 体系；
  - `seo-board.php`、`page-preview.php`、`content-preview.php`、`staging-banner.php`、`share-card.php`、`qr.php` → 确认全部具备鉴权或 `noindex`，防止内部预览页被搜索引擎抓进索引。

---

### 2.2 `nownexts.com` 网站结构优化方案（P0 / P1 / P2）

#### P0（立即修：止血、纠偏、收口导航）

1. **顶部主导航从 10 项收敛为 6 项 + 右侧动作区**（解决当前 `NAV_FALLBACK` 10 项过载、开发者入口隐身、产品矩阵缺失的问题）：
   - **产品**（Mega 菜单重写为「三层矩阵」：入口 OpenFlow / Flow 六件 / Studio 五件 + 底部直达 `/product`、`/capability`）
   - **解决方案 / 能力**（TIPS 四力、按身份进入：一人公司 / 开发者 / 讲师 / 投手、`/enterprise`）
   - **开发者**（直达 `/developers`：GitHub、API 文档、23 MCP 工具、插件生态 `/marketplace`、部署指南 `/docs`）
   - **学院**（Mega 菜单聚合：课程 `/courses`、文章 `/articles`、专题 `/topics`、工具箱 `/tools`、导航 `/navigation`、资料 `/downloads`）
   - **社区**（`/community` + 活动 `/events` + 帮助 `/help`）
   - **定价**（`/pricing`）
   - 右侧固定：`GitHub ⭐` 图标链 + 唯一主按钮 `免费开始`（或 `预约诊断`）。
   - 把 `活动`、`导航`、`帮助`、`关于` 从顶栏主级降到下拉或页脚，释放认知带宽。

2. **页脚清理与统一（`includes/site-footer.php`）**：
   - 统一联系邮箱：`hello@openflow.dev` → 统一为 `hello@nownexts.com`（与 README 一致）；
   - **移出 `noindex` 销售物料裸链**：`gtm-onepager.html` 与 `gtm-deck.html` 不宜直接暴露在公开页脚「资源」栏（既带 `noindex` 又有未填占位符），应改为放到 `/enterprise`、`/about` 或「合作资料包」入口；
   - 补齐法律合规底链：`隐私政策 (/privacy.html)`、`服务条款 (/terms.html)`（商业收款与企业客户必查）。

3. **清理历史静态重复页与元数据空缺**：
   - 处理 `capability.html`（301 → `/capability`）与 `openflow-console.html`（加 `noindex`）；
   - 补全 `consultation.php`、`marketplace.php`、`capability.php`、`academy.php`、`community.php`、`tools.php`、`docs.php` 的静态可核验 `<title>` 与 OpenGraph 标签；
   - 后台 `builder-pages` 巡检：清除 11 个 `/product/*` 页面里残留的「七件套」「芭乐派」「旧版本号」。

#### P1（2 周内：打通商业转化与开发者路径）

1. **首页与产品页增加「按身份进入」4 入口**（落实 `POSITIONING.md` §9）：一人公司 → `/product/openflow`；开发者 → `/developers`；内容/投放操盘手 → `/product/mflow` & `/product/webs-flow`；讲师/训练营 → `/product/learnflow`。
2. **定价页对接 PayFlow 真实结账**：确定 ¥99 / ¥299 最终价格后，把「咨询开通」升级为「14 天试用 / PayFlow 自助订阅」，同时在 `/consultation` 明确上架 1v1 诊断（¥199）与陪跑服务档。
3. **建立「产品页 → 在线体验 → GitHub Release」统一动线**：每件产品的产品页首屏只放 1 个主 CTA（Web 应用放「在线体验 / 免费开始」，桌面应用放「下载最新版」直连 GitHub `releases/latest`）。

#### P2（30–90 天：内容复利与体验棘轮）

1. 后台可用性继续按 `docs/USABILITY-DIAGNOSIS.md` 推进 S3（88 页窄屏兜底）与 19 个旧别名文件重构收敛；
2. 积累 `lib/PageUsage.php` 数据 2–4 周后，基于真实 PV 裁剪后台 197 页侧栏导航；
3. 每次改版强制执行门禁：`php scripts/storyline-audit.php`（ERROR=0）+ `php scripts/design-guard.php`（0 风险）+ `bash scripts/ci.sh --fast`。

---

## 第三章：GitHub 介绍、元数据与 README 统一优化方案

### 3.1 12 个林下矩阵仓 GitHub 现状体检（2026-12-03 实测）

| 仓库 | 当前版本号 | Git Tag | GitHub Release | LICENSE | Homepage | Topics | README 品牌/徽章问题 |
|---|---|---|---|---|---|---|---|
| `openflow` | `2.5.0` (Unreleased 较多) | `v2.1.1` ⚠️ | 3 个全 **Draft** ⚠️ | MIT ✅ | 空 ⚠️ | 10 个 ✅ | 两条署名证言与 FACTBASE 冲突 ⚠️；邮箱与页脚不一致 |
| `mflow` | `1.2.0` | `v1.1.0` ⚠️ | **0** ⚠️ | MIT ✅ | 空 ⚠️ | 空 ⚠️ | 无林下品牌、无矩阵回链 ⚠️；未标 8,200 为内部计数 |
| `websflow` | `4.42.0` | `v0.1.0` ⚠️ | **0** ⚠️ | MIT ✅ | 空 ⚠️ | 空 ⚠️ | **GitHub 描述与定位冲突**（写官网/PPT）⚠️；徽章 4.40.0 ⚠️；无林下品牌 |
| `userloop` | `0.6.2` (`pyproject` 0.1.0 ⚠️) | **无** ⚠️ | **0** ⚠️ | **无** ⚠️ | 空 ⚠️ | 空 ⚠️ | 徽章 0.6.1 ⚠️；无林下品牌 |
| `inflow` | `1.0.0` | `v1.0.0` ✅ | **0** ⚠️ | **无** ⚠️ | 空 ⚠️ | 空 ⚠️ | 缺 LICENSE 文件、无 Release、缺矩阵顶部统一横幅 |
| `payflow` | `1.0.7` | **无** ⚠️ | **0** ⚠️ | **无** ⚠️ | 空 ⚠️ | 空 ⚠️ | README 末尾仍写 **「芭乐派」** ⚠️；缺 LICENSE、无 Tag/Release |
| `learnflow` | `1.0.0` | **无** ⚠️ | **0** ⚠️ | **无** ⚠️ | 空 ⚠️ | 空 ⚠️ | 缺 LICENSE、无 CHANGELOG、无 Tag/Release、缺顶部横幅 |
| `litmus` | `0.36.0` | `v0.36.0` ✅ | Latest ✅ | Other ⚠️ | `/thirdc/` ⚠️ | 空 ⚠️ | Homepage 仍用旧代号 `/thirdc/` ⚠️；GitHub 描述缺矩阵尾缀；五/七模式需对齐 |
| `V2HTML` | 未设 VERSION | **无** ⚠️ | **0** ⚠️ | MIT ✅ | `/VTH/` ✅ | 空 ⚠️ | README 仍写 **「芭乐派」** ⚠️；主题数 30 vs 32 冲突 ⚠️ |
| `liana` | `0.39.0` | `v0.39.0` ✅ | Latest ✅ | AGPL-3.0 ✅ | 空 ⚠️ | 空 ⚠️ | GitHub 描述缺矩阵尾缀；测试徽章仍写 215（实际 292）⚠️ |
| `linkto` | `0.8.0` | `v0.8.0` ✅ | Latest ✅ | **无** ⚠️ | 空 ⚠️ | 空 ⚠️ | 描述与 README 写「OpenFlow 家族」而非「林下 Understory」⚠️；缺回链、缺 LICENSE |
| `zerozen` | `0.9.4` | `v0.9.4` ✅ | Latest ✅ | MIT ✅ | 空 ⚠️ | 7 个 ✅ | README 定位段仍写旧代号 `ThirdC/V2HTML/InputFlow` ⚠️；描述缺矩阵尾缀 |

---

### 3.2 12 个矩阵仓标准 GitHub Metadata 替换清单（可直接执行）

> 统一规则（对齐 `docs/NAMING.md` §3.6）：
> - Description 结构：`拉丁名（中文名）— 一句话精准定位 · 林下 Understory 产品矩阵`（严格不超过 160 字符）；
> - Homepage 统一指向 `nownexts.com` 对应官方产品页（不再留空、不再用旧代号）；
> - Topics 统一包含生态标签 `understory` + `openflow-matrix` + 领域/语言词（每仓 6–10 个）。

| 仓库 | 建议 GitHub Description | 建议 Homepage URL | 建议 Topics |
|---|---|---|---|
| `openflow` | `OpenFlow（开务）— 基于 TIPS 的开源增长操作系统（Flow + Loop），CMS/CDP/自动化/CRM/电商一体，PHP + SQLite 自托管 · 林下 Understory` | `https://nownexts.com` | `understory,openflow-matrix,ai-agent,cdp,cms,crm,geo,growth-os,marketing-automation,php,mcp` |
| `mflow` | `MFlow（风媒）— GEO 全自动内容生产与多平台分发引擎：信号监测 · 10 语重写 · 质检门禁 · 数据回流 · 林下 Understory 产品矩阵` | `https://nownexts.com/product/mflow` | `understory,openflow-matrix,geo,seo,content-marketing,ai-agent,python,mcp` |
| `websflow` | `WebsFlow（魔块）— 面向投放的落地页工场：44 模块 · 块级定向 · 埋点归因 · 单文件导出与托管，当天闭环 · 林下 Understory 产品矩阵` | `https://nownexts.com/product/webs-flow` | `understory,openflow-matrix,landing-page,performance-marketing,ab-testing,nodejs,mcp` |
| `userloop` | `UserLoop（触级）— 独立全域营销数据与 AI Native MA 中枢：自收数 · 身份合并 · 旅程断点 · 频控触达 · 验证闭环 · 林下 Understory 产品矩阵` | `https://nownexts.com/product/userloop` | `understory,openflow-matrix,cdp,marketing-automation,customer-journey,ai-agent,fastapi,python` |
| `inflow` | `inFlow（洞澜）— 外部情报驱动的增长决策站：多源舆情/竞品/趋势监测 · 强制推荐动作 · 14 天验证闭环 · 林下 Understory 产品矩阵` | `https://nownexts.com/product/inflow` | `understory,openflow-matrix,market-intelligence,competitive-analysis,growth-analytics,fastapi,python,mcp` |
| `payflow` | `PayFlow（芭乐 Pay）— 一行代码嵌入任何页面的商业变现引擎：收款 · 订阅重试 · 老带新裂变 · 佣金结算 · 自动发货 · 林下 Understory 产品矩阵` | `https://nownexts.com/product/payflow` | `understory,openflow-matrix,payments,subscriptions,affiliate,self-hosted,php` |
| `learnflow` | `LearnFlow（林下学院）— 讲师与训练营主理人的零依赖课程交付引擎：写课 · 进度 · 作业打卡 · 测验证书 · 零框架 PHP · 林下 Understory 产品矩阵` | `https://nownexts.com/product/learnflow` | `understory,openflow-matrix,lms,online-courses,cohort-based-course,self-hosted,php,mcp` |
| `litmus` | `Litmus（鹿蕊）— 本地优先 AI Native 知识 OS：文件即真相，画布即界面，Agent 即同事 · Rust 单二进制 · MCP 双向 · AGPL-3.0 · 林下 Understory 产品矩阵` | `https://nownexts.com/product/litmus` | `understory,openflow-matrix,knowledge-base,local-first,markdown,ai-native,mcp,rust,tauri` |
| `V2HTML` | `ConFlow（成章）引擎 — 视频 ⇄ HTML 双向内容引擎：YouTube → 结构化文章/可放映幻灯片（已并入 Litmus 加工）· 林下 Understory 产品矩阵` | `https://nownexts.com/product/conflow` | `understory,openflow-matrix,video-to-article,slides,html-presentation,fastapi,python` |
| `liana` | `Liana（松萝）— 隐私优先跨平台输入法：纯本地 Rust 内核 · 零服务器 · 零遥测 · 局域网 P2P 同步 · AGPL-3.0 · 林下 Understory 产品矩阵` | `https://nownexts.com/product/liana` | `understory,openflow-matrix,input-method,ime,privacy,local-first,p2p,rust,macos` |
| `linkto` | `LinkTo（林可兔）— 本地优先 AI 原生邮件工作台：智能分类降噪 · 摘要起草 · Agent 记忆 · 本地 SQLite · 林下 Understory 产品矩阵` | `https://nownexts.com/product/linkto` | `understory,openflow-matrix,email-client,ai-assistant,local-first,electron,react,sqlite` |
| `zerozen` | `ZeroZen（零真）— 跨浏览器广告与弹窗净化扩展：本地规则引擎 + 可选 AI 识别 + 媒体下载工具箱（Chrome/Firefox/Safari）· 林下 Understory 产品矩阵` | `https://nownexts.com/product/zerozen` | `understory,openflow-matrix,adblock,browser-extension,privacy,webextension,manifest-v3` |

> **附：4 个个人生活桌面 App 的 GitHub 区分建议**
> - `SeeWow` / `awake` / `Leapin` / `wanflow`：不加 `understory` / `openflow-matrix` 标签，统一使用 `indie-app` + 各自技术标签；在个人主页 Profile README（建议新建 `sevenaaaaaaaaa/sevenaaaaaaaaa` 仓库）中分为两大板块：**① 林下 Understory（开源增长操作系统与 12 件产品矩阵）** 与 **② 个人独立桌面作品（影院 / 音乐 / 网络 / 家庭相册）**。

#### 一键更新 GitHub Metadata 参考命令（审阅确认后在终端执行）

```bash
# 示例（先改最重要的几处冲突，其余照表补齐）
gh repo edit sevenaaaaaaaaa/openflow --homepage "https://nownexts.com" \
  --description "OpenFlow（开务）— 基于 TIPS 的开源增长操作系统（Flow + Loop），CMS/CDP/自动化/CRM/电商一体，PHP + SQLite 自托管 · 林下 Understory"
gh repo edit sevenaaaaaaaaa/websflow --homepage "https://nownexts.com/product/webs-flow" \
  --description "WebsFlow（魔块）— 面向投放的落地页工场：44 模块 · 块级定向 · 埋点归因 · 单文件导出与托管，当天闭环 · 林下 Understory 产品矩阵"
gh repo edit sevenaaaaaaaaa/litmus --homepage "https://nownexts.com/product/litmus" \
  --description "Litmus（鹿蕊）— 本地优先 AI Native 知识 OS：文件即真相，画布即界面，Agent 即同事 · Rust 单二进制 · MCP 双向 · AGPL-3.0 · 林下 Understory 产品矩阵"
gh repo edit sevenaaaaaaaaa/linkto --homepage "https://nownexts.com/product/linkto" \
  --description "LinkTo（林可兔）— 本地优先 AI 原生邮件工作台：智能分类降噪 · 摘要起草 · Agent 记忆 · 本地 SQLite · 林下 Understory 产品矩阵"
```

---

### 3.3 README 统一架构与修改清单

#### A. 正门仓 `openflow/README.md`（及 `README.en.md`）专项优化

`openflow/README.md` 已经是「林下 Understory 的 GitHub 正门」，当前结构很好，但有 **5 处必须立刻修**：

1. **撤换或核实署名证言（P0 合规红线）**：L208-215 的「林之然」「沈亦舟」与 `FACTBASE`「无授权客户案例」直接矛盾。若无真实书面授权，立即替换为**「可核验的真实运行证据」**（主站 `nownexts.com` 生产运行 + PayFlow 联调 + R.B.E 训练营 + 197 页 / 121 API / 23 MCP / 171 测试）。
2. **动态版本徽章防漂移**：把写死的 `version-2.5.0` 改为 GitHub Release 动态徽章 `https://img.shields.io/github/v/release/sevenaaaaaaaaa/openflow`（等 2.6.0 正式发版后自动永不漂移）。
3. **明示协议差异**：在「产品矩阵」下方与文末 License 段明确写清：**OpenFlow 及大部分 Flow 工具为 MIT；Litmus 与 Liana 为 AGPL-3.0**，避免社区质疑「宣称全开源但协议混写」。
4. **新增「开发者 3 分钟接入」折叠块**：给出 Claude / Cursor 接入 OpenFlow MCP Server 的配置片段与 `/developers`、`/api/v1/docs` 直达链；补上 `CONTRIBUTING.md` 入口。
5. **统一联系邮箱与英文版同步**：邮箱与官网页脚统一；`README.en.md` 同步上述 4 项修改（当前英文版容易滞后于中文版）。

#### B. 11 个矩阵子仓 README 标准 9 段模板

所有子仓（6 个 Flow + 5 个 Studio）README 必须包含以下统一骨架，消除「各写各的、互不认亲、徽章过期」：

```markdown
<!-- 1. 顶部品牌回链条（全矩阵逐字统一） -->
<p align="center">
  <sub>林下 Understory 产品矩阵（进阶层 / 工作台层） ·
  <a href="https://github.com/sevenaaaaaaaaa/openflow#产品矩阵">← 查看全部 12 件产品</a> ·
  <a href="https://nownexts.com/product/<slug>">官方产品页</a></sub>
</p>

<!-- 2. 标题 + 一句话（说用户处境，不堆术语） -->
# <Latin>（<中文名>）—— <一句话定位>

<!-- 3. 动态徽章（禁止手写死版本号与测试数！） -->
- GitHub Release 动态徽章（v/release）
- GitHub CI 状态徽章（actions/workflows/ci.yml/badge.svg）
- License 徽章（链向本仓根目录 LICENSE）
- 语言 / 平台徽章

<!-- 4. 真实界面截图（1-2 张核心界面，带图注） -->
<!-- 5. 解决什么问题 & 核心能力（只写已交付代码，带可核验文件/指标） -->
<!-- 6. 3 分钟快速开始（Docker / 单命令 / 下载 Release） -->
<!-- 7. 与林下产品矩阵的关系（严格套用 BRAND-VOICE §4 三句式：互补 / 零依赖 / 常见组合） -->
<!-- 8. 当前边界（诚实声明：区分 已实现 / 已接入 / 已使用 / 已验证） -->
<!-- 9. 路线图摘要（30/90 天）+ 文档索引 + License -->
```

#### C. 11 个子仓 README 立即清理脏点清单

- `payflow/README.md`：删除文末「芭乐派」→ 改为「林下 Understory」；补根目录 `LICENSE` 文件；顶部加回链条。
- `V2HTML/README.md`：删除文末「芭乐派」→ 改为「林下 Understory」；统一主题数（30 vs 32 查实代码后改一致）；顶部标明「引擎已并入 Litmus 加工」。
- `zerozen/README.md`：把定位说明里的 `ThirdC / V2HTML / InputFlow` 替换为官方名 `鹿蕊 Litmus / 成章 ConFlow / 松萝 Liana`。
- `websflow/README.md`：修复版本徽章 `4.40.0` → 改动态 Release 徽章；补林下顶部回链条。
- `userloop/README.md`：修复版本徽章 `0.6.1` → 改动态 Release 徽章；补根目录 `LICENSE`；同步 `pyproject.toml` 版本号为 `0.6.2`。
- `mflow/README.md`：补林下顶部回链条与矩阵关系段；8,200 篇口径加注「内部计数」。
- `linkto/README.md`：把「OpenFlow 家族」改为「林下 Understory 产品矩阵」；补矩阵回链条；补根目录 `LICENSE`。
- `inflow/README.md` & `learnflow/README.md`：补根目录 `LICENSE`；补顶部回链条；`learnflow` 补建 `CHANGELOG.md`。
- `liana/README.md`：更新内核测试数（215 → 292 或改 CI 徽章）；确认顶部回链条。
- `litmus/README.md`：核对「五模式 vs 七模式」并同步到 `FACTBASE` 与官网 `/product/litmus`。

---

## 第四章：GitHub 版本治理与多仓开发规范

### 4.1 现状病灶与统一版本治理体系（SemVer + Single Source of Truth）

当前 12 个矩阵仓存在明显的**「两极分化」**：Studio 桌面仓（Litmus / Liana / LinkTo）发版极快、CI 与 Release 完备；而 Web / Flow 服务端仓（OpenFlow + 6 个 Flow + V2HTML）**几乎没有正式 GitHub Release**，Tag 与 `VERSION` 严重脱节（如 OpenFlow `VERSION 2.5.0` 但 Tag 停在 `v2.1.1` 且 3 个 Release 全是 Draft；WebsFlow `VERSION 4.42.0` 但 Tag 停在 `v0.1.0`）。

#### 统一版本号规范（全矩阵 12 仓强制执行）

1. **单一版本真源（SSOT）**：
   - 每仓只维护 1 个版本真源：`VERSION`（PHP/Python/Node 仓）或 `Cargo.toml` / `package.json`（Rust/JS 仓）；
   - 若同时存在 `VERSION` 与 `pyproject.toml` / `package.json`（如 `userloop`），CI 必须校验二者**字节级一致**，不一致直接阻断合并。
2. **SemVer 语义与生命周期约定**：
   - `0.Y.Z`（演进期，如 UserLoop `0.6.x`、Litmus `0.36.x`、Liana `0.39.x`、LinkTo `0.8.x`、ZeroZen `0.9.x`）：允许受控迭代，次版本 `Y` 代表有用户感知的功能/体验里程碑，修订号 `Z` 代表缺陷修复；
   - `1.0.0+`（商用稳定线，如 OpenFlow `2.6.0`、MFlow `1.2.0`、inFlow `1.0.0`、PayFlow `1.0.7`、LearnFlow `1.0.0`、WebsFlow `4.42.0`）：**正式版为 `X.Y.0`，紧急热修才发 `X.Y.Z`**；公开 API 保证向后兼容（破坏性变更必须升 `X` 或开 `/api/v2/`）。
3. **Tag 与 Release 命名铁律**：
   - 统一主产物 Tag：`vX.Y.Z`（例如 `v2.6.0`），严禁裸数字或混用；
   - 同仓多端附加产物：`mobile-vX.Y.Z`（移动客户端）、`ios-vX.Y.Z`（iOS 专用）、`nightly`（滚动预发布，不写入 `CHANGELOG.md` 正式段落）；
   - **禁止长期滞留 Draft Release**：发版脚本打完 Tag 后必须走完检查并正式 Publish；Draft 超过 7 天未发即清理或补发。

#### 两类产品的标准发版流水线（Release SOP）

| 产品形态 | 适用仓库 | 发版频率建议 | 每次 Release 必须附带的交付物 | 验收门禁 |
|---|---|---|---|---|
| **Web / 服务端系统** | OpenFlow / MFlow / WebsFlow / UserLoop / inFlow / PayFlow / LearnFlow / V2HTML | 双周或按里程碑发 `X.Y.0`（热修随时 `X.Y.Z`） | ① 干净源码包 `.tar.gz`（不含 `.git/vendor/node_modules/data/uploads/.env/ops`）② `SHA256SUMS` ③ GHCR 多架构 Docker 镜像（`vX.Y.Z` + `latest`，OpenFlow 优先落地）④ `CHANGELOG.md` 对应变更段 | CI 全绿 + 冷启动首页/健康检查 200 + 升级回滚说明 |
| **桌面 / 移动 / 浏览器扩展** | Litmus / Liana / LinkTo / ZeroZen | 每周或按双周发正式版；每日自动构建进 `nightly` | ① 平台安装包（DMG / AppImage / MSI / IPA / APK / XPI / CRX-ZIP）② `SHA256SUMS` ③ `latest.json`（自更新源）④ iCloud 同步一份未签名 IPA + `.sha256` | 构建通过 + 内核测试全绿 + 至少 1 台真机/本地冒烟 |

---

### 4.2 多仓工程开发规范（供人与 AI 会话共同遵守）

#### 1. 分支与并行协作规范
- **单主干开发（`main`）**：所有生产部署与正式发版**只从 `main` 出发**。
- **并行改动必须用 `git worktree`**：严禁在同一工作目录来回切分支（避免多 AI 会话互相踩脏工作区）。
- **共享资源锁协议（`docs/DEPLOY-CONVENTIONS.md`）**：主站 `.htaccess`、`plugins/`、`data/cloudflare.json`、Apache vhost 与 Cloudflare Zone 属于多产品共享资源；同一时间只允许一个会话改动，改前必须人工确认并 `git diff` 核查。

#### 2. 提交与文档同步规范
- **Conventional Commits**：`<type>(<scope>): <中文或英文简述>`，常用 type：`feat` / `fix` / `docs` / `refactor` / `test` / `chore` / `ci`。
- **代码与事实同提交**：
  - 改动 OpenFlow 后台页数、API、MCP、类库或测试后，提交前必跑 `php scripts/metrics.php --sync`；
  - 改动对外页面文案前，先核对 `docs/GTM.md` §2 与 `docs/FACTBASE-2026-11.md`；
  - 新增/修改产品命名先查 `docs/NAMING.md`。
- **每仓必备 5 件套治理文件**：`README.md`、`LICENSE`、`VERSION`（或语言清单）、`CHANGELOG.md`、`CLAUDE.md`（给 AI 会话的架构与禁区交接书）+ 开源仓补 `CONTRIBUTING.md`。

#### 3. 「开发工具 vs 使用工具」绝对隔离铁律
- **产品代码**（`admin/` `api/` `lib/` `src/` `tests/` `docs/`）：进 GitHub 公开仓 + 同步 Web 根目录。
- **业务运营产物**（SEO 批处理脚本、客户导入导出 CSV、品牌内容批次、一次性修复脚本、本地 PPT 源文件）：**一律放 `ops/`**（已被 `.gitignore` 屏蔽，绝不进 GitHub），服务器侧只同步至 Web 根之外的 `/www/ops/<app>/`。
- 拿不准归哪类时，默认先放 `ops/`。

#### 4. 安全与公开面零泄露底线
- **全仓强制 `gitleaks` pre-commit hook**（12 仓已装，新 clone 后必须确认 `.git/hooks/pre-commit` 存在）。
- **公开面守卫脚本普及到全矩阵**：把 OpenFlow 的 `scripts/check-public-surface.sh`（拦截私网 IP、本机用户路径、CF Zone ID、R2 端点、私钥文件名）推广到其余 11 仓的 CI。
- **永不入库黑名单**：`.env`、`data/`、`uploads/`、`*.db`、`*.sqlite`、`*.jks`、`keystore.properties`、`data/cloudflare.json`、`data/config.json`、`ops/`。
- **服务器权限与部署安全**：
  - 唯一上线入口为 `bash deploy/sync.sh`（逐文件 `scp` + 双向 `md5` 断言 + 远端备份 + 自动清缓存/R2/CF Purge），**禁止对子目录前端资产使用 Apple `openrsync`**（存在静默不更新风险）；
  - 改前台 CSS/JS 必 bump `OF_SHELL_VER`，改后台 UI 必 bump `OF_ADMIN_UI_VER`，换图片必改 URL `?v=YYYYMMDD`；
  - 在服务器高权限跑脚本后，必须把 `data/` 目录属主交还 Web 运行用户。

#### 5. 多语言技术栈边界与 API 契约规范（防碎片化）
沿用并固化 `docs/TECH-STRATEGY.md`：
- **表现层 / 页面 / SEO / 轻量后台** → **PHP 8.3**（OpenFlow / PayFlow / LearnFlow，保持零重型依赖优势，不盲目重写）；
- **AI / 数据管道 / Agent / 爬虫 / 情报** → **Python 3.12 + FastAPI**（MFlow / inFlow / UserLoop / ConFlow）；
- **边缘层 / 强交互前端 / 落地页引擎** → **TypeScript / Node 22**（Cloudflare Workers / OpenFlow 前端外壳 / WebsFlow / LinkTo / ZeroZen）；
- **本地高性能桌面/系统内核** → **Rust (+ Tauri 2)**（仅限 Studio 客户端 Litmus / Liana，服务端不盲目上 Rust）。

**服务间通信四条铁律**：
1. 绝不共享数据库，所有互通走公开 HTTP API（`/api/v1/<service>/<action>`）或 MCP；
2. 统一响应体 `{ "ok": true, "data": ... }` / `{ "ok": false, "error": { "code", "message" } }`；
3. 写操作强制带 `idempotency_key`（幂等防重放），出站 Webhook 强制 HMAC-SHA256 签名 + 时间戳防重放；
4. 跨服务调用设 2–5 秒超时与**失败旁路**（任何一件产品宕机，不得拖垮另一件的主请求）。

#### 6. CI 最低质量门禁基线（每仓 `.github/workflows/ci.yml`）
目前仅 7 仓配置了 GitHub Actions，其余 5 仓（`mflow`、`websflow`、`userloop`、`learnflow`、`zerozen`）缺少 GitHub Actions CI。统一补齐最低 4 道门禁：
1. **安全扫描**：`gitleaks` + `check-public-surface`；
2. **版本一致性检查**：`VERSION` 与 manifest / `CHANGELOG.md` 一致；
3. **静态检查**：PHP 语法 + PHPStan / Python `ruff` / TS `tsc --noEmit` / Rust `cargo check`；
4. **核心测试**：单测 + 契约测试（OpenFlow 额外跑 `storyline-audit` + `design-guard` + `usability_ratchet_test` + `metrics --check`）。

---

## 第五章：12 件产品分阶段路线图（2026-12 ~ 2027-Q2）

> **编制纪律**：严格区分 **✅ 有代码/文档依据的确定路线** 与 **○ 需拍板前置项（未拍板前不对外当承诺）**。

### 5.1 全矩阵统筹节奏（三个 90 天波次）

- **Wave 1 · 商业化收口与门面归一（2026-12 ~ 2027-01，30–45 天）**：
  - 核心目标：**先收钱、齐版本、清脏点**。
  - 关键里程碑：服务立刻开卖；OpenFlow 收口发 `v2.6.0`（消灭 Draft）；Flow 6 仓全部补齐 LICENSE 与首个正式 Release；PayFlow 承接 OpenFlow / WebsFlow / LearnFlow 统一收款；GitHub 12 仓元数据与 README 纠偏清零；`nownexts.com` 顶栏与页脚收口。
- **Wave 2 · 托管闭环与家族互通（2027-02 ~ 2027-03，90 天）**：
  - 核心目标：**自助订阅跑通、单点变深、首批可署名案例沉淀**。
  - 关键里程碑：OpenFlow 云托管自助开通/续费/冻结闭环上线；OpenFlow 后台「家族总控台」UI 上线（基于 `FamilyRegistry`）；WebsFlow 与 LearnFlow 拿到外部真实付费与复盘案例；UserLoop 实名识别率突破与偏好中心上线；Litmus 深化与 OpenFlow 草稿供稿通道。
- **Wave 3 · 桌面打通与生态复利（2027-Q2，180 天）**：
  - 核心目标：**Studio 本地工作台反哺 Flow 矩阵 + 开发者与适配器生态起量**。
  - 关键里程碑：Litmus（内置 ConFlow）/ Liana / LinkTo 形成桌面工作流直连 OpenFlow；UserLoop / LinkTo / ZeroZen 冲击 `v1.0.0`；MFlow 开源内核 + Demo 品牌包；产出至少 3 篇带真实可核验数据的对外客户复盘。

---

### 5.2 逐件产品路线图

#### 1. 开务 OpenFlow（当前 `2.5.0` → 目标 `2.6.0` → `2.8.0` → `3.0.0`）
- **30 天（收口与服务开卖）** ✅：
  - 将 `CHANGELOG.md` Unreleased 收口发布 **`v2.6.0`**（含源码包、`SHA256SUMS`、GHCR `amd64/arm64` 镜像），清理旧 Draft Release；
  - 清理 `FACTBASE` 两处本机路径使 `check-public-surface.sh` 恢复 exit=0；
  - 服务轨上线（1v1 诊断 ¥199 + 陪跑服务 offer），经 PayFlow 跑通首单收款与交付复盘；
  - 补齐 `CONTRIBUTING.md`、对外版适配者指南、顶栏 `/developers` 入口。
- **90 天（托管订阅与家族总控）** ✅：
  - 落地 **PayFlow 合并接入方案**（下单嵌入 + HMAC Webhook + 租户权益状态机）；
  - 基于 `lib/DemoSpace.php` 通用化空间生命周期（14 天试用 / 云托管 / 90 天冻结回收）与 `Provisioner` 自动装配；
  - 修复 `AutomationSystem` / `CanvasSystem` 的 `delay` 穿透与 SMTP 回退，补通周报与续费提醒；
  - 基于 `lib/FamilyRegistry.php` 上线后台「家族总控台」（12 件增强开关 + MatrixTicket SSO 扩展权益字段）；
  - 后台窄屏兜底（S3）与「自我进化日志」可核验前后对比面板。
- **180 天（生态与可控 Loop 深化）** ✅/○：
  - 模板库（内容类型/看板/工作流 5 套一键模板）+ Notion/CSV 迁移向导 v1；
  - 积累 `PageUsage` 数据后按真实使用裁剪后台 197 页侧栏导航；
  - 开源适配市场（`/developers#submit`）常态化运营，迈向 `v3.0.0` 稳定 Loop 闭环。
- **待拍板 ○**：云托管最终定价校准、陪跑服务定价、托管云部署落点。

#### 2. 风媒 MFlow（当前 `1.2.0` → 目标 `1.3.0` → `2.0.0`）
- **30 天** ✅：补发 `v1.2.0` 正式 GitHub Release 与 GitHub Actions CI；推送本地领先的 5 个已保全提交；修复 README 品牌回链；530 篇 ready 稿过 UTM 加工恢复四轨道分发产能。
- **90 天** ✅：落地服务器独立私有实例部署；对接 `MatrixTicket` `/auth/matrix` SSO 兑换端；建立至少 1 组可对外公开的「AI 引用探测」观测样本与方法说明。
- **180 天** ✅：完成 **内核抽取（v2.0.0）** —— 将 `pipeline-state / router / hooks / governance / 知识固化循环` 打包为通用开源内容工厂内核 + Demo 品牌包，与私有品牌数据彻底解耦。

#### 3. 魔块 WebsFlow（当前 `4.42.0` → 商业验证期，**季度内冻结新平台特性**）
- **30 天** ✅：纠偏 GitHub 描述（去掉「官网/PPT」冲突）、修齐 Tag/Release（`v4.42.0`）与 README 徽章；跑通 **第一笔真实付费全链路**（注册 → 升级 → PayFlow 收款 → 权益 → 周报对账）；实测托管页 Lighthouse ≥ 90。
- **90 天** ✅：招募 10 个种子投手用户（目标周活 ≥ 6）；用真实用户把「注册 → 首发」中位时长打到 ≤ 10 分钟；案例墙引入外部真实落地页并沉淀来自 CDP 的可核验 CVR 案例；接入 `MatrixTicket` SSO。
- **180 天** ○：根据种子反馈决定是否开启团队协作档与高流量配额包；深化与 OpenFlow 转化目标/归因的双向联动。

#### 4. 触级 UserLoop（当前 `0.6.2` → `0.8.0` → `1.0.0`）
- **30 天** ✅：统一 `VERSION` / `pyproject.toml` / README 为 `0.6.2`；补根目录 `LICENSE`（MIT）、补首个 Release 与 CI；对接 `MatrixTicket` SSO。
- **90 天** ✅：攻克线上最大数据质量瓶颈——把匿名→实名识别率从当前 3.4% 显著拉升（打通全站留资、H5 与 PayFlow 订单自动 `identify`）；补齐终端用户 **偏好中心（B3）** 与 **跨触点记忆（B4）**；让 churn/propensity 模型在真实样本达标后自动激活。
- **180 天** ✅/○：落地 **对话式触达（B6，微信/WhatsApp AI 跟进，依赖外部凭据）**；补齐升级迁移脚本与稳定契约，发布 **`v1.0.0`**。

#### 5. 洞澜 inFlow（当前 `1.0.0` → `1.1.0` → `1.2.0`）
- **30 天** ✅：补根目录 `LICENSE`（MIT）与 `v1.0.0` 正式 Release；修复 3 个时序敏感单测（840/843 → 100% 绿灯）；在客户授权前提下沉淀脱敏版商业交付案例与 14 天验证命中率统计口径。
- **90 天** ✅：对接 `MatrixTicket` SSO；强化与 OpenFlow / MFlow / UserLoop 的「情报 → 选题 → 行动 → 验证」自动闭环；按客户刚需增量实装高频数据源插件。
- **180 天** ✅/○：接入广告平台直连拉取（Meta / Google Ads API）；推进 **R4 超级个体自助版**（自助注册 + PayFlow 套餐开通）。

#### 6. 芭乐 Pay PayFlow（当前 `1.0.7` → `1.1.0` → `1.2.0`）
- **30 天** ✅：补根目录 `LICENSE`（MIT）、清理 README「芭乐派」残留、补发 `v1.0.7` Release；完成 **支付宝 RSA2 + 微信 APIv3 真实商户凭证生产联调**（结束仅人工确认跑通的过渡期）。
- **90 天** ✅：作为全矩阵统一收款/订阅核心，承接 **OpenFlow 托管与服务、WebsFlow 订阅、LearnFlow 课程** 三条收款线；上线统一账单与 Webhook 交付监控台；对接 `MatrixTicket` SSO。
- **180 天** ○：支持**家族组合套餐（Family Bundle）**统一计费与多产品权益同步；视合规与商户资质推进订阅免密代扣与更多出海支付通道（如 Stripe 生产验证）。

#### 7. 林下学院 LearnFlow（当前 `1.0.0` → `1.1.0` → `1.2.0`）
- **30 天** ✅：补根目录 `LICENSE`（MIT）、建 `CHANGELOG.md`、补发 `v1.0.0` Release 与 GitHub Actions CI；完成自家 **R.B.E 第 4 期训练营全链路复盘**（沉淀可对外展示的数据与截图）。
- **90 天** ✅：作为优先开卖第二件产品，签下首批 1–3 名外部讲师/训练营客户并取得案例授权；与 PayFlow 打包成「独立讲师自托管交付包」一键部署镜像；对接 `MatrixTicket` SSO。
- **180 天** ○：补齐微信生态/小程序上架指南（客户自带资质）；深化 UserLoop 学习行为驱动的完课召回与复购自动化。

#### 8. 鹿蕊 Litmus（当前 `0.36.0` → `0.4x` → `1.0.0`）
- **30 天** ✅：修正 GitHub Homepage（去掉 `/thirdc/`）与 README/FACTBASE 的模式数口径（对齐 v0.36.0 实况）；保持双周正式版 + Nightly 节奏。
- **90 天** ✅：深化 **ConFlow 加工模块** 内置体验（视频一键入库转文章与幻灯片）；落地 **Agent 记忆入库** 与 **Views 声明式视图（表/看板/时间线/日历）**；打通「Litmus Markdown → OpenFlow 草稿箱」一键发布适配器。
- **180 天** ✅/○：冻结 OKF 开放知识格式与插件 ABI 规范（含 WASM 插件沙箱），推进 macOS / Web / CLI / iOS / Android 多端体验收敛，冲刺 **`v1.0.0`**。

#### 9. 成章 ConFlow（引擎仓 `V2HTML`）
- **30 天** ✅：清理 README「芭乐派」；核实并统一主题数（30 vs 32）；明确本地开发源目录（从迁移备份目录迁回规范 `~/Projects/` 工作区）；打 `v1.0.0` 引擎里程碑 Tag/Release。
- **90 天** ✅：主站 `/product/conflow` 全面对齐 A 方案（产品页保留用于 SEO 与引流，行动按钮统一导向 Litmus「加工」）；补齐产物直推 OpenFlow 草稿箱的端到端验收。
- **180 天** ○：随 Litmus 演进完成独立服务退场或保留纯 CLI/FastAPI 引擎仓角色（避免双套前端界面维护成本）。

#### 10. 松萝 Liana（当前 `0.39.0` → `0.4x` → `1.0.0`）
- **30 天** ✅：更新 README 内核测试徽章（215 → 292）；补齐 GitHub 主页与矩阵尾缀；完成 iOS / Android 真机验收闭环。
- **90 天** ✅：上线 **输入质量周报** 与 **「为什么是它」决策轨道可视化**；推进日语假名→汉字（M2）与 **QUIC/TLS 跨端 P2P 同步传输与配对 UI（M3）**。
- **180 天** ✅：打通「松萝随手记 → 端到端同步 → 鹿蕊 Litmus 知识库」作为矩阵输入侧常驻入口，迈向 `v1.0.0`。

#### 11. 林可兔 LinkTo（当前 `0.8.0` → `0.9.0` → `1.0.0`）
- **30 天** ✅：明确许可协议并补根目录 `LICENSE`；修正 GitHub 描述与 README（「OpenFlow 家族」→「林下 Understory 产品矩阵」+ 矩阵回链）；统一桌面版（`v0.8.x`）与移动版（`mobile-v0.8.x`）文档说明。
- **90 天** ✅：打磨邮件 Agent 记忆、待办/日历联动与移动端稳定性；完成好友内测（`FRIENDS-TESTING.md`）反馈闭环。
- **180 天** ○：打通 **邮件往来 ↔ OpenFlow CRM 联系人** 双向呼应接口，发布桌面正式版 **`v1.0.0`**。

#### 12. 零真 ZeroZen（当前 `0.9.4` → `1.0.0`）
- **30 天** ✅：修复 README 旧代号（`ThirdC/V2HTML/InputFlow`）；补 GitHub 主页、矩阵尾缀与 CI 自动测试（7,273 条规则回归）。
- **90 天** ✅：完成 **Chrome Web Store / Firefox Add-ons / Safari** 正式商店上架过审，消除手工加载门槛；发布 **`v1.0.0`**，承接全网免费流量与诚实付费支持。
- **180 天** ✅：维持规则订阅自动更新与浏览器新版本兼容维护（低维护、高口碑引流资产）。

> **附：4 件个人桌面 App（SeeWow `v1.22.0` / Awake `v0.9.56` / Leapin `v1.21.0` / WanFlow `v0.2.8`）节奏说明**
> 独立走 `~/Projects/bin/ship-app.sh` 发版，按个人兴致与用户反馈滚动迭代，**不与林下商业化 Wave 1/2 抢占核心交付带宽**。

---

## 第六章：`nownexts.com` 全站 Deck / PPT / 演示资产专项规划

目前 `nownexts.com` 上存在 **7 种不同来源、不同技术栈、不同受众的 Deck / PPT / 演示资产**。如果不做统一分层与场景规划，极易出现「销售拿错了旧 PPT、搜索引擎误抓了内部课件、不同 PPT 里数字打架」的问题。

### 6.1 全站 7 类 Deck / PPT 资产全景盘点

| 编号 | 资产名称 | 线上路径 / 源码位置 | 页数 / 形态 | 技术实现 | 现存问题 |
|---|---|---|---|---|---|
| **D1** | **旗舰客户方案 Pitch Deck** | `/pitch/`（`pitch/index.html` + `pitch/understory-pitch-2026-11.pdf`） | 23 页自包含 HTML + 1600×900 PDF | 编辑式纸感风格 + 本地字体 + **每页底部证据出处** + 窄屏转纵向阅读 | ① 尚未正式推送上线；② 打印 PDF 版式略偏上需目检；③ 无价格表与署名案例（等拍板） |
| **D2** | **品牌轻量介绍 Deck** | `/gtm-deck.html` | 11 页静态 HTML | 青皮/粉肉配色 + 键盘/触屏翻页 + `noindex` | ① 外链 Google Fonts（国内加载慢）；② 被直接挂在公开页脚「资源」栏；③ 与 `/pitch/` 定位边界未写明 |
| **D3** | **BD 一页纸（One-Pager）** | `/gtm-onepager.html` | 1 页 A4 可打印 HTML | 同 D2 视觉体系 + `noindex` | ⚠️ **页脚 3 个占位符 `{官网}` `{GitHub}` `{联系方式}` 仍未填写！** 却已挂在公开页脚 |
| **D4** | **一人公司入门四课 PPT** | `/decks/`（`lesson-1..4.html` + `all-in-one.html`） | 5 套直播教学幻灯片 | 由 `sync-decks.sh` 从 `ops/decks/` 同步并生成索引页 + `noindex` | ⚠️ `sync-decks.sh` 仍依赖已退役旧主机环境变量（`OF_LEGACY_HOST`），未迁至当前 NAS 部署链 |
| **D5** | **AI 创作台动态幻灯片** | `/deck/{id}`（后台 `/xmp/create?tab=slides`） | 无限套（存 `data/slide-decks.json`） | `deck.php` + `DeckThemes.php`（5 套预设主题 + `design.md` 品牌契约）+ `noindex` | 偏轻量观点/演讲，无证据页脚；适合快速出稿但不替代旗舰商务 Deck |
| **D6** | **ConFlow 视频转幻灯片** | `/VTH/output/<video_id>/slides.html` | 5 个真实视频产物样本（30 主题） | V2HTML Python 引擎自动生成（文章 + 幻灯片） | 主题数口径（30 vs 32）待统一；缺少集中展示索引页把好作品变成引流案例 |
| **D7** | **报告中心 & 课程配套 PPT** | `/r/{slug}`（`r.php`）+ 课程资料附件（`course-edit.php`） | 客户诊断报告 / 行业报告 / 课程附件 | `ReportHub` 四档鉴权（公开/登录/密码/指定用户）+ 版本化 | 非常适合作为付费诊断与陪跑交付的载体，目前尚未与咨询服务商品化绑定 |

---

### 6.2 七大核心使用场景规划（发什么、给谁看、怎么转化）

> **核心原则**：按 **「关系冷热 × 对话时长 × 转化目标」** 精确选件，绝不一套 23 页 PPT 打天下。

| 场景 | 目标受众 | 接触时长 | 唯一指定物料 | 分发渠道与操作方式 | 转化收口动作 |
|---|---|---|---|---|---|
| **S1 · 陌生破冰 / 社群自我介绍 / 播客嘉宾卡** | 个人创业者、社群群友、媒体/播客主 | 1–3 分钟 | **D2 `gtm-deck.html`（11 页）** 或 **D3 `gtm-onepager.html`（1 页）** | 微信直发链接（窄屏可读）或导出 A4 PDF/长图发群 | 引导进 `nownexts.com` 或 GitHub Star |
| **S2 · 正式客户提案 / 私有化 / 代理商合作** | 企业决策者、有预算的小团队负责人、潜在合作方 | 20–40 分钟 | **D1 `/pitch/`（23 页 HTML）+ `understory-pitch-2026-11.pdf`** | 会议投屏直接用 `/pitch/`（按 `F` 全屏，重点页深链 `/pitch/#17`）；会后发 PDF 留档供其内部传阅 | 预约 **30 分钟诊断（¥199 或商务评估）** |
| **S3 · 线下沙龙 / 展会 / 路演现场** | 现场听众（扫码带走） | 现场 15 分钟 + 课后 1 分钟 | 现场讲 **D1 精简版 / D4 `all-in-one.html`**；扫码带走 **D3 一页纸** | 大屏全屏放映，末页放二维码直达 `/lp/solo-growth.html` 或填好占位符的 `gtm-onepager.html` | 留手机号领资料 / 加微信进社群 |
| **S4 · 公开课直播 & R.B.E 训练营授课** | 付费学员 / 公开课报名者 | 60–90 分钟/课 | **D4 `/decks/lesson-1..4.html`** + **D7 课程配套资料** | 直播用 `/decks/` 全屏放映；课后资料走 LearnFlow 学员权限发放，不公开裸链 | 报名训练营 / 购买 OpenFlow 托管或陪跑 |
| **S5 · 付费 1v1 诊断与客户陪跑交付** | 付费客户（¥199 诊断 / 陪跑客户） | 交付复盘 30 分钟 + 长期沉淀 | **D7 `/r/{slug}`（带密码/登录鉴权的报告页）** + **D5 `/deck/{id}`** | 用创作台或静态 HTML 生成专属诊断 Deck，挂入 `/r/{slug}` 设访问密码交付客户 | 升级为年度陪跑 / 云托管 / 定制开发 |
| **S6 · 知识博主内容裂变 & GEO 作品展示** | 搜索引擎访客、AI 爬虫、内容创作者 | 3–5 分钟 | **D6 ConFlow 产物（`/VTH/output/*/slides.html`）** + **D5 `/deck/{id}` 公开精选** | 把高质量视频拆解出的文章发布到 `/articles`，在文章顶部嵌入「放映配套幻灯片」按钮 | 导流至 `/product/conflow` → Litmus「加工」 |
| **S7 · 信息流广告投放拉新** | 冷流量（抖音/小红书/微信广告） | 30 秒 | **严禁直接投 Deck！** 专用 `/lp/solo-growth.html`（移动端 H5） | 广告点击进 H5 留手机号 → 提交后跳转感谢页，可附 D3 一页纸或《一人公司增长手册》下载 | 留资入 OpenFlow CRM 自动触发后续培育 |

---

### 6.3 Deck / PPT 体系治理规范（5 条铁律）

1. **视觉与字体统一**：把 `gtm-deck.html` 与 `gtm-onepager.html` 里引用的 Google Fonts 替换为站内本地字体 `assets/fonts/`（与 `pitch/index.html` 一致），彻底消除国内网络字体卡顿。
2. **数据单一事实源**：所有商务 Deck（D1 / D2 / D3）**先改 `docs/FACTBASE-2026-11.md`，再改 Deck HTML，再重新导出 PDF**。每份商务 Deck 末页或页脚必须标注采集年月（如 `2026-12`），过期超过 60 天须复核一次。
3. **收录与曝光权限分级**：
   - `noindex, nofollow`（绝不进搜索）：D1 `/pitch/`、D2 `/gtm-deck.html`、D3 `/gtm-onepager.html`、D4 `/decks/`；
   - 鉴权访问（绝不公开裸露）：D7 客户诊断报告 `/r/{slug}`、付费课程 PPT；
   - 允许收录（SEO 案例资产）：精选脱敏后的 D6 ConFlow 公开演示作品（配完整文章正文与 JSON-LD）。
4. **立刻收口 3 个现存技术债**：
   - 填完 `gtm-onepager.html` 页脚的 `{官网}` `{GitHub}` `{联系方式}` 三个占位符；
   - 从 `includes/site-footer.php` 移除 `gtm-onepager.html` 和 `gtm-deck.html` 的公开页脚直链，改为在 `/enterprise` 与 `/about` 的「商务资料」区块按场景露出；
   - 升级 `sync-decks.sh`：将已退役的 `OF_LEGACY_HOST` 逻辑迁移为复用本机 `.env` 的 `OF_DEPLOY_*` 配置（与 `deploy/sync.sh` 同源）。
5. **命名与文件归档规则**：PDF 导出统一命名为 `<品牌>-<用途>-<YYYY-MM>.pdf`（如 `understory-pitch-2026-12.pdf`）；旧版 PDF 移入 `ops/archive/decks/`，不在 Web 根堆积多版本旧文件。

---

## 第七章：立即执行清单与待你拍板的 7 项决策

### 7.1 待你拍板的 7 项核心决策（拍板后即可逐项落地）

| # | 决策项 | 当前卡点 | 推荐选项 |
|---|---|---|---|
| **1** | **最终公开定价表** | `pricing.php` 与 `README.md` 已写 ¥99/¥299，但 `FACTBASE` 写「无价目表」、`TASKS.md` 标为「草案」 | **拍板是否锁定「开源 ¥0 / 个人托管 ¥99/月 / 增长托管 ¥299/月 / 私有化按需」+ 陪跑服务定价**，锁定后全站、README、Pitch 同步更新 |
| **2** | **`README.md` 两条署名证言处置** | 「林之然」「沈亦舟」未见授权记录，与 `FACTBASE` §3.3 冲突 | 若无书面授权，**立即撤换**为可核验自用证据；同时推进获取 **≥ 1 个可署名真实客户案例（含授权书）** |
| **3** | **统一联系邮箱** | 页脚写 `hello@openflow.dev`，README 写 `hello@nownexts.com` | **统一为 `hello@nownexts.com`**（与主域名一致，减少品牌割裂） |
| **4** | **对外效果口径** | 目前 0 个对外可引用效果指标 | 优先从 **inFlow 验证命中率** 或 **MFlow AI 引用探测** 中选 1 项，制定样本量与统计口径后对外 |
| **5** | **矩阵统一体验深度** | 架构已支持 `MatrixTicket` SSO，产品上未定是否统一计费与导航 | 推荐 **「账号统一（MatrixTicket）+ 计费统一（PayFlow）+ 后台家族开关（FamilyRegistry），各产品仍保持独立站点与零依赖」** |
| **6** | **4 个个人桌面 App 的品牌边界** | `SeeWow / Awake / Leapin / WanFlow` 与 12 件林下矩阵混在同账号下 | **明确切分为「林下商业增长矩阵（12 件）」与「SevenO 个人独立应用（4 件）」**，不在林下官网与商务 Pitch 中混入个人 App |
| **7** | **5 个仓库的开源许可协议确认** | `payflow / userloop / learnflow / inflow / linkto` 缺根目录 `LICENSE` 文件 | `payflow / userloop / learnflow / inflow` 统一补 **MIT**（与各自 README/pyproject 一致）；拍板 **`linkto` 用 MIT 还是 AGPL-3.0** |

---

### 7.2 分阶段执行总表（勾选推进）

#### 第一阶段 · P0 止血与口径归一（本周内可完成）
- [ ] **OpenFlow 仓库**：清理 `FACTBASE` 两处本机路径（恢复 `check-public-surface.sh` 通过）；更新 `FACTBASE` 补录 12-03 新核查项（Litmus 0.36 / Liana 0.39 / LinkTo 0.8 / PayFlow 并轨 / 证言与定价对齐）。
- [ ] **OpenFlow 官网**：填完 `gtm-onepager.html` 3 个占位符；统一页脚邮箱；移出页脚 `noindex` 物料裸链；处理 `capability.html` 重复页；推送 `/pitch/` 上线。
- [ ] **GitHub 12 仓元数据**：执行 `gh repo edit` 批量更新 Description（修正 WebsFlow/LinkTo/Litmus/Liana/ZeroZen）、Homepage URL（补齐 10 仓、清掉 `/thirdc/`）与 Topics；归档 3 个历史实验仓。
- [ ] **README 脏点清零**：`payflow` & `V2HTML` 去「芭乐派」；`zerozen` 去旧代号；`websflow`/`userloop`/`liana` 修徽章；`mflow`/`linkto` 补回链；处置 `openflow/README.md` 证言。
- [ ] **补齐 5 仓 LICENSE 文件** + 统一 `userloop/pyproject.toml` 版本号。

#### 第二阶段 · P1 版本正规化与门面升级（2 周内）
- [ ] **OpenFlow 发版 `v2.6.0`**：收口 Unreleased，发布正式 GitHub Release（含校验和），清理 3 个旧 Draft Release。
- [ ] **Flow 6 仓 + V2HTML 补齐首个正式 GitHub Release**：打齐准确 Tag，消除「0 Release」空白；为缺 CI 的 5 仓补齐最低基线 `.github/workflows/ci.yml`。
- [ ] **`nownexts.com` 导航重构**：顶栏 10 项收敛为 6 项（补进 `/developers` 与三层产品矩阵 Mega 菜单）；补全缺失 SEO `<title>` 的营销页；升级 `sync-decks.sh` 脱离旧主机配置。
- [ ] **服务开卖闭环**：上架 1v1 诊断与陪跑服务，经 PayFlow 跑通首单收款与 `/r/{slug}` 报告交付。

#### 第三阶段 · P2 商业化闭环与路线图推进（30–90 天）
- [ ] **PayFlow 真实商户通道联调**（支付宝 RSA2 + 微信 APIv3）+ **OpenFlow 托管订阅并轨**（空间生命周期 + Webhook 权益状态机）。
- [ ] **优先开卖家族两件**：WebsFlow 拿首笔真实付费与 10 个种子用户；LearnFlow 沉淀 R.B.E 复盘并签下首批外部讲师。
- [ ] **家族总控台落地**：OpenFlow 后台基于 `FamilyRegistry` 呈现 12 件增强开关，各 Flow 仓补齐 `/auth/matrix` SSO 兑换端。
- [ ] **桌面工作台协同**：Litmus（含 ConFlow 加工）打通 OpenFlow 草稿箱供稿通道，验证「桌面生产 → 增长系统发布 → 数据回流」完整闭环。

---

> **手册维护约定**：本手册存放于 `docs/handbook/UNDERSTORY-MASTER-HANDBOOK.md`。重大战略或版本里程碑变化时，优先更新 `docs/FACTBASE-2026-11.md`（或新月度史实底座）与 `docs/NAMING.md`，再同步刷新本手册对应章节。
