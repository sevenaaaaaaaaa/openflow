# 后台交互打磨三期排期计划

> 2026-12-28 · 依据：`docs/ADMIN-ENTRY-UNIFICATION-REPORT.md` 的调研结论与 D1–D9 建议，以及本轮对五大入口、MFlow / WebsFlow 工作区的二次代码核对。
> 原则：**小批次、可独立回滚、旧路由不失效、每批都有可验证的完成标准**；不一次性重写 MFlow / WebsFlow，先把入口理顺、把 Agent 入口和文案负担降下来、把最丑和最容易丢数据的交互修到能用。

---

## 0. 排期总览

| 期 | 目标 | 批次 | 预估 | 建议节奏 |
|---|---|---|---:|---|
| 第一期 | 去掉冗余重复入口，合并进同类更顺的入口 | 1A–1F | 4.5 人日 | 第 1 周（12/29 起，遇 1/1 假期顺延） |
| 第二期 | 统一 TIPS 顶级入口的 Agent 体验，拆解大面积文字 | 2A–2E | 4.5 人日 | 第 2 周 |
| 第三期 | WebsFlow / MFlow 重交互页面：先修排版与 bug，做到能用、清爽 | 3A–3E | 6.5–7 人日 | 第 3–4 周 |

**总计约 15.5–16 人日（3–3.5 周）**。以下人日为有效开发时间，含对应测试与回归，不含等待拍板与部署时间。

### 每批固定完成标准（DoD）

- [ ] 改动文件通过 `php -l`；新增/修改的契约测试通过
- [ ] `php tests/admin_contract_test.php` 通过
- [ ] `php tests/render_smoke_test.php` 通过（86 个页面）
- [ ] `php tests/admin_entry_unification_test.php` 通过
- [ ] 全量 `php tests/contract_suite.php` 通过；若新增测试导致总数变化，执行 `php scripts/metrics.php --sync`
- [ ] 动到 `assets/admin-ui.css` / `admin-ui.js` / 新增静态资源时，bump `OF_ADMIN_UI_VER`（`admin/config.php`）
- [ ] 动到文案/布局时跑 `php scripts/design-guard.php --all`；动到页面结构时看 `php scripts/storyline-audit.php`
- [ ] 旧 URL 仍可打开或 302 到 canonical 地址；导航定位 `admin_nav_locate()` 不丢当前态
- [ ] 每批保持独立可回滚；提交、推送、部署按你的指令执行，不自动部署

### 开工前默认采用的口径（对应报告 D1–D9）

| 决策 | 本计划默认口径 |
|---|---|
| D1 URL 参数 | 本期不做全站 `?tab=` 大迁移；各大工作台维持现有 canonical 参数（多数 `tab`，WebsFlow 保留 `view` 并兼容 `tab`/`sub`，MFlow 嵌套 `mftab`，SEO `sub`），只收编旧路由 |
| D2 双层导航 | 保留 `.of-ctabs`（簇内兄弟页）+ `.of-flow-tabs`（页内主标签）；**只删两层里重复出现的同一入口** |
| D3 提交反馈 | 本期只修「保存后跳错视图」和 WebsFlow/MFlow 的自动保存；全站 PRG 大扫除不放进三期 |
| D5 卡片目录 | 保留低频域卡片目录（structure/assets 等），但归入唯一入口；第二阶段做卡片瘦身 |
| D6 更多工具 | 保留 `<details>更多工具` 的折叠方式；只收编与其他入口明确重叠的项，不重新铺开 9 个旧工具 |
| D7 Hero 组件 | 第二阶段新增统一页头 helper，按批迁移 |
| D8 EcoFlow | 收敛为「总览 + 插件生态」两个页签，交易/学院/CRM 用总览 KPI 卡直达各自工作台 |
| D4 权限模型 / D9 抽屉统一 | 不在三期范围；记入第四期候选 |

---

## 第一期：去重与合并入口（4.5 人日）

**目标**：每个能力只有一个日常入口；旧入口保留路由兼容，但不再和主入口争夺导航、首屏和用户注意力。

### P1-1 EcoFlow 收成「总览 + 插件生态」两个页签（0.5 人日）

- **现状**：`admin/ecoflow.php` 5 个页签，其中 `payflow / learnflow / crm`（约 178–180 行）只是链接目录，内容分别指向 `/commerce`、`/manage-courses`、`/crm`（523–580 行），与侧栏顶级入口和总览 KPI 卡重复。
- **改法**：
  - 页签保留 `overview`、`ecosystem` 两个；总览 KPI 卡继续直达 `/commerce?tab=finance`、`/manage-courses`、`/crm`。
  - 删除 523–580 行三段目录重复块。
  - Get 访问 `/ecoflow?tab=payflow|learnflow|crm` 时 302 到 `/commerce`、`/manage-courses`、`/crm`；保留 `ADMIN_NAV_ALIAS` 的 `ecoflow-*` 映射，确保旧链接和「最近打开」能定位。
- **文件**：`admin/ecoflow.php`、`includes/admin-nav.php`、相关测试
- **验收**：
  - EcoFlow 只渲染 2 个主标签；旧三个 tab 链接落到真实工作台，不出现 404 或空白页
  - 从 `/ecoflow` 点 KPI 卡进入对应工作台后，侧栏高亮正确

### P1-2 PayFlow 五个旧页收编进 `/commerce`（1 人日）

- **现状**：侧栏 PayFlow 组有 5 个兄弟入口 `/orders`、`/mall`、`/membership`、`/distribution`、`/ecom-reports`（`includes/admin-nav.php:393-398`），而 `/commerce` 自身已有 8 个页签（`admin/commerce.php:154`）。浏览器上会同时出现 `.of-ctabs` 胶囊条与页内页签两套 PayFlow 导航。
- **改法**（先比对数据源，再决定 302 还是嵌入，不动业务逻辑）：
  - 侧栏 PayFlow 只保留「统一交易中心」一个入口，指向 `/commerce`；`/commerce` 页签成为唯一二级导航。
  - 逐项映射：
    | 旧入口 | 映射到 `/commerce?tab=` | 说明 |
    |---|---|---|
    | `/orders` | `orders`（若退款/旧账条目不同，并入 `orders` 内分组） | `orders.php` 展示的 PayFlow 同步交易与四通道订单同源时直接 302 |
    | `/mall` | `mall`（新增页签嵌入原商城功能；若已完全被 `products` 覆盖则 302 到 `products`） | 不同源则用 `OF_EMBED` 嵌入，不删功能 |
    | `/membership` | `membership`（嵌入；与 `subscriptions` 重叠部分合并展示） | 会员等级/权益与订阅重试分开叫清楚 |
    | `/distribution` | `commissions`（或嵌入为 `distribution` 页签） | 分销与佣金提现本来就在 commissions 页签 |
    | `/ecom-reports` | `reports`（或嵌入 finance 的报表区） | 只保留一个经营报表入口 |
  - 每个旧页面顶部处理 GET 302 到 `/commerce?tab=...`（保留 `?` 上可传递的查询参数）；POST 请求不重定向，避免破坏表单提交。
  - 被收编的旧页面保留文件，必要时用 `OF_EMBED` 嵌入；`admin_nav_cluster_bar()` 因只剩 1 个 sub 自动不渲染，消除双层导航。
- **文件**：`admin/commerce.php`、`admin/orders.php`、`admin/mall.php`、`admin/membership.php`、`admin/distribution.php`、`admin/ecom-reports.php`、`includes/admin-nav.php`
- **验收**：
  - 侧栏 PayFlow 只出现一个主入口；`/commerce` 顶部不再同时出现 `.of-ctabs` 和页内 tab 两套导航
  - 五个旧 URL 打开后进入对应页签；`/commerce` 每个页签可保存/返回，不出现「保存后跳回 finance」的错位
  - 更新 `ADMIN_NAV_ALIAS`（如 `refunds/catalog/coupons/shop-settings/payment-settings/subscription/commission`）指向新的定位，旧链接高亮正确

### P1-3 WebsFlow / 落地页入口收敛（1 人日）

- **现状**：`/landing-pages` 有 8 个主标签（`admin/landing-pages.php:146`），但侧栏只有 5 个子项；页头还有 `/conversion`、`/pages?page=index` 两个重复按钮；`view=conversion` 与 `view=site` 都是卡片目录，点进去又跳 `/conversion`、`/conversion-goals`、`/page-modules`、`/pages`、`/cluster`、`/modules`、`/block-templates` 等独立页。另有 bug：`$defaultView` 在检测到 `$_POST['save']` 时强制变成 `aggregate`（122 行附近），保存后视图跳走。
- **改法**：
  - 主标签从 8 个收敛为 6 个：`魔块三栏工场(studio)`、`模板库(templates)`、`落地页与 H5(synced)`、`站点与转化(site)`、`A/B(ab)`、`配置(config)`。
  - 把 `view=conversion` 的内容并入 `view=site`（页内分「站点页面 / 模块工厂 / 转化组件 / 转化目标」两组卡片）；`?view=conversion` 仍可访问并自动高亮 `site`（或 302 到 `view=site#conversion`）。
  - `aggregate` 从主标签移除，保留 `?view=aggregate` 兼容路由（并从 `site` 卡片区放一个「旧文章聚合页」入口）；删除主标签里的这一项。
  - 修复 `$defaultView`：只有 `$_GET['edit']` 时才用 `aggregate`，`$_POST['save']` 不再改变视图；保存后回到当前 `view`（优先 PRG 302，退一步保留原视图渲染）。这是本批唯一顺手修的提交跳转 bug。
  - 页头右侧只保留真实新动作（如「＋ 新建落地页」），删除与页签重复的 `/conversion`、`/pages?page=index` 按钮。
  - 侧栏子项同步收敛为：魔块工场（studio）/ 落地页与 H5（synced）/ 站点与转化（site，含 conversion 旧 alias）/ A/B（ab）；`templates`、`config` 继续在主标签内。独立编辑器页面保留，但只在 `site` 卡片中出现，并可用 `admin_canonical_notice()` 提示返回工场。
- **文件**：`admin/landing-pages.php`、`lib/WebsFlowWorkspace.php`、`includes/admin-nav.php`、`tests/admin_entry_unification_test.php`（扩展断言）
- **验收**：
  - 8 个旧 `view` 值都能打开或回到对应新视图，旧链接不 404
  - 保存任一视图的表单后停留在当前视图，不再跳 `aggregate`
  - `/landing-pages` 页头不再出现重复的转化/站点按钮；侧栏与主标签当前态一致

### P1-4 MFlow 内容中心：日历与 SEO 只留一个主入口（1 人日）

- **现状**：
  - 主标签 `content-hub?tab=calendar` 实际是 10 张卡片的目录，再跳 `/content-calendar`；MFlow 内又有 `mftab=calendar` 排期日历；导航「内容日历与创作」落在目录页。
  - `content-hub?tab=seo&sub=tools` 的卡片里有 `/seo-center`，而 `/seo-center` 又是自带页签的独立工作台；导航 `seo-center` 却指向 `content-hub?tab=seo`，同一能力两个入口。
- **改法**：
  - **日历**：`content-hub?tab=calendar` 直接变成真实工作台（嵌入/复用 `admin/content-calendar.php` 的日历与文章/活动/下载数据），上方放一行工具入口（创作台、热点雷达、产品发现、生产任务、内容分发、分发渠道），去掉 10 张卡片的目录首屏；MFlow 内的 `mftab=calendar` 保留但改名为「MFlow 选题排期」，明确它和内容发布日历的分工；`/content-calendar` 保留旧路由兼容（302 到 `/content-hub?tab=calendar` 或继续独立可访问）。
  - **SEO**：以 `/content-hub?tab=seo` 为唯一主入口，把原 `seo-center` 的页签内容嵌入为 `sub=center|audit|redirects|...`（映射按 `seo-center.php` 现有 tab 确定）；`/seo-center?tab=x` 302 到 `/content-hub?tab=seo&sub=y`；从 `tools` 卡片中移除重复的 `/seo-center` 卡，保留 GEO、舆情、问卷、NPS 等独立工具卡。
  - **结构与素材**：保持卡片目录，不删低频工具；把卡片统一成紧凑的同一卡片组件（本批只去重和统一入口，文案瘦身在第二阶段）。
  - 更新 `content-hub-calendar` / `content-hub-seo` / `seo-center` 的 `ADMIN_NAV_ALIAS` 与导航定位。
- **文件**：`admin/content-hub.php`、`admin/content-calendar.php`、`admin/seo-center.php`、`includes/admin-nav.php`
- **验收**：
  - 点击「内容日历与创作」「SEO 与 GEO」都直接进入真实工作台，不是目录中转页
  - `/content-calendar`、`/seo-center`、`/seo-center?tab=...` 旧链接可打开并定位到对应子视图
  - 导航高亮、页面主标签高亮、面包屑/最近打开名称一致

### P1-5 Studio / Command / UserLoop 的重复导航项清理（0.5 人日）

- **现状**：
  - Studio 簇的 `.of-ctabs` 包含 `command-decisions`（`includes/admin-nav.php:309`，`/command?tab=decisions`），而 `/command` 页内又有「统一拍板台」主 tab（`admin/command.php:229`），同一入口出现两次；`/command` 页头的「今日主线」按钮也与簇内 `today` 胶囊重复。
  - `/studio` 顶部同时有「连接本地 Agent」按钮和 MCP 协同条里的「1-Click 接入配置」两个按钮，打开的是同一动作。
  - `/automation` 的「更多工具」9 项中，`approvals`、`ab` 等与 Studio 审批 / 洞察 A/B 存在同名概念交叉。
- **改法**：
  - 从 Studio 簇的子项中移除 `command-decisions`（保留 `ADMIN_NAV_ALIAS['command-decisions'] => 'command'`）；`/command` 页头删除与簇内重复的「今日主线」按钮，保留 `/person`、`/commerce` 这类真正跨区动作。
  - `/studio` 的 MCP 两个接入按钮合并为一个（保留 hero 的「连接本地 Agent」或协同条里的一个，不重复）；协同条只保留状态摘要。
  - 逐项核对 `/automation` 的 9 个旧工具：`ab` 若与洞察 A/B / 落地页 A/B 同源，则只保留跳转或由洞察页链接过来；`approvals` 若只是查看审计，加 `admin_canonical_notice()` 指向 `/action-approvals` 或 `/command?tab=decisions`，不复制第二个审批台；`journey`/`loops` 收成 Loop 中心的二级视图或保留在更多工具但明确标注「UserLoop 旧版视图」；其余确实独立的项继续留在 `<details>更多工具`。
- **文件**：`includes/admin-nav.php`、`admin/command.php`、`admin/studio.php`、`admin/automation.php`
- **验收**：
  - `/command` 上不再出现两处「统一拍板台」；旧 `command-decisions` 链接仍能定位
  - Studio 顶部不再有两个打开同一连接弹窗的按钮
  - automation「更多工具」数量下降但不丢失可访问功能；直接访问 `?tab=scoring` 等仍自动展开并高亮（既有测试不能破）

### P1-6 入口去重回归测试与收口（0.5 人日）

- **改法**：
  - 扩展 `tests/admin_entry_unification_test.php` 或新增 `tests/admin_entry_dedup_test.php`，覆盖：
    - EcoFlow 仅 2 个 tab，旧三个 tab 的 302 目标正确
    - PayFlow 侧栏仅保留 canonical commerce 入口；旧 5 个 URL 映射/302 正确；commerce 页不含 `.of-ctabs`
    - landing-pages 主 tab 列表不含 `conversion`/`aggregate`；保存不跳 `aggregate`
    - content-hub calendar/seo 不再渲染中转目录；seo-center 旧 tab 映射正确
    - Studio 簇 sub 不含 `command-decisions`；automation 隐藏工具仍有当前态
  - 全量跑验证门禁，修正受影响的老测试（如 `admin_contract_test.php`、`v1_intent_canvas_test.php` 的文本断言）。
- **验收**：`php tests/contract_suite.php` 全绿；新增测试随 `scripts/metrics.php --sync` 更新文档计数。

### 第一期完成时用户能感知的变化

- 侧栏和顶部不再同时冒出「PayFlow 五个旧页」「EcoFlow 三个链接页」「WebsFlow 两个转化/站点入口」「SEO 两套入口」。
- 点击「内容日历」「SEO」「转化组件」「PayFlow 订单」等，都直接进入真实工作台。
- 旧书签/历史链接不失效。

---

## 第二期：统一 Agent 入口与文字瘦身（4.5 人日）

**目标**：所有 TIPS 顶级入口的 Agent 能力画布长得一样、位置一样、交互一样；首屏大面积说明文字改成入口、快捷动作、画布节点、折叠帮助，减少阅读负担。

### P2-1 重构 Agent 能力画布组件：紧凑启动条 + 可展开画布（1 人日）

- **现状**：`includes/intent-canvas-widget.php` 是一个全尺寸卡片；5 个页面传入 30–45 字的长标题，未展开时仍占整行高度并显示长标题、完整输入框、全部快捷词；内联 `<style>`/`<script>` 重复输出到每个页面（通过 `$GLOBALS` 打补丁只渲染一次）；切换按钮没有 `aria-expanded`，输入框无 label。
- **改法**：
  - 在 `lib/IntentCanvas.php` 增加按 scope 的展示配置（短标题/占位提示/快捷 intent 已在 `ic_quick_intents()` 中，保持复用），页面不再各写长 title。
  - 组件支持两种形态：
    - `compact`（TIPS 五页默认）：一条紧凑启动条（Agent 徽标 + 短占位提示 + 主按钮「生成画布」+「展开」），**默认只显示一行**；点击展开后再显示快捷 chips 与画布工作区；提交/点快捷 chip 后自动展开画布。
    - `expanded`（Studio 首页、Onboarding）：保留完整画布；Onboarding 用 `inline` 兼容模式。
  - 去掉长标题默认文案；`title` 参数保留兼容但不再让各页面传长句（可只作为可选的短标题覆盖）。
  - 画布内文案再压一层：把「执行的是真实 OpenFlow 后台能力…」等解释改成节点内状态或 `?` 提示；底部能力池只在展开后出现。
  - 把组件的静态 CSS/JS 从 `includes/intent-canvas-widget.php` 迁到 `assets/admin-ui.css` / `assets/admin-ui.js`（bump `OF_ADMIN_UI_VER`），页面只输出初始化 JSON；补 `aria-expanded`、`aria-controls`、`role=status`、Esc 收起、展开后聚焦工作区。
  - 可选快捷键：`⌘/Ctrl+J` 聚焦当前页 Agent 输入（与 `⌘K` 命令面板不冲突）。
- **文件**：`includes/intent-canvas-widget.php`、`lib/IntentCanvas.php`、`assets/admin-ui.css`、`assets/admin-ui.js`、`admin/config.php`（版本号）
- **验收**：
  - 展开前后 DOM/交互与 `api/intent-canvas.php` 的 plan / execute / save 全流程仍正常（`v1_intent_canvas_test.php` 全绿）
  - compact 模式收起时高度约为一行；键盘可操作；无内联长段落

### P2-2 所有 TIPS 顶级入口统一挂载位置与调用方式（0.5 人日）

- **现状**：5 个 TIPS 页面分别用长标题调用组件（`content-hub.php:115`、`landing-pages.php:157`、`insights.php:111`、`automation.php:627`、`ecoflow.php:183`），其中 scope 有重复（content-hub 与 landing-pages 都用 `touch`），标题各自强调不同卖点；挂载位置基本都在主 tab 之后，但展开/收起默认值不一致。
- **改法**：
  - 统一挂载位置：**页内主标签下方、正文/二级标签上方**；五页统一 `render_intent_canvas_widget(['scope' => '...'])`（不传长 title，默认 compact）。
  - 统一 scope 与文案：`touch` 给 content-hub，`websflow` 或维持 `touch` 但由页面感知模式区分 quick intents（可在配置中加 `page` 参数，或把 `landing-pages` 用 `touch` 但首条快捷词为落地页相关）；`insight`、`personalize`、`sales` 保持。Studio 继续 `scope=studio, expanded=true`；Onboarding 保持展开。
  - 不在页面内重复放第二个 Agent 入口（检查页头按钮、空状态、MCP 条等，若已有「问 AI」类按钮，统一指向同一组件的输入框/展开动作）。
  - 补 `tests/admin_agent_entry_test.php`：断言 7 个页面仍挂载组件、TIPS 五页默认 compact、页面不传超过 16 字的 title、位置在主 tab 之后。
- **验收**：
  - 从五个顶级入口进入，Agent 启动条位置、外观、展开方式一致；页面源码不再出现「✨ 风媒 MFlow · Agent 能力画布：描述你的…」这类长标题
  - 点快捷 chip、输入需求生成画布、执行节点、保存 Flow/Loop 在两个以上 scope 下回归通过

### P2-3 Hero 与大面积文字瘦身（1.5 人日）

- **现状**：各页头 `.sub` 是 30–60 字说明句，页面内还有成段流程解释、卡片每张带长描述。典型：
  - `content-hub.php` 页头「内容生产看板、内容库、内容日历、内容结构、素材库 DAM、SEO/GEO 与数据进出（含官方 ConFlow × Litmus 插件）统一归口」
  - `landing-pages.php`「13 套场景模板 · 44 成品区块 · 单文件 H5 导出 · 转化组件与转化目标 · 站点基础页与模块工厂统一在这里管理」
  - `insights.php`「Glance 一屏看经营 · 洞察（CDP / 分析归因 / 人群标签 / A/B）· 自定义报表一键发布 ProDeck · 埋点与接入」
  - `automation.php:591`「CDP 结论、inFlow 分群与标签自动汇总成洞察 → 快速起 Loop 跑一圈动作 → 用真实成交回验 → 有效就放量，让 Loop 自己转起来。」
  - `command.php:220`「不再在 11 个工具之间切来切去——围绕「目标、拍板、客户与结果」在一屏组织整套 TIPS 家族能力。」
  - `studio.php` MCP 条「（重活交给 Claude Code / Cursor / Codex，高风险动作自动进拍板台由你确认）」
  - `insights.php` 的 4 个 section 各带一段 30–45 字描述，卡片各带一行说明；`automation.php` 的 4 步流程 `.ulc-step` 每步都有长句。
- **改法**：
  - 新增统一页头 helper `admin_page_head()`（或 `admin_hero()`，放 `admin/config.php`）：输出 `h1 + banner tag + 一句话 tagline + 右侧动作 + 可选 ? 帮助 popover`。先迁 5 个 TIPS 页 + Studio + Command；CRM 等后续复用。
  - 制定首屏文案预算并逐页改写：
    - tagline ≤ 约 24 个中文字符（桌面一行），不写「统一在这里管理」「不再…」等解释句；详细说明收进 `?` 帮助或画布展开区。
    - 卡片标题 ≤ 16 字，卡片说明 ≤ 24 字或首屏不显示（hover/展开显示）；不使用整段描述。
    - 页面首屏最多一个引导性的帮助入口，不出现连续两段流程说明。
  - 具体示例：
    | 位置 | 改为（建议） |
    |---|---|
    | content-hub tagline | 选题、创作、分发与 SEO，一个内容工作台。 |
    | landing-pages tagline | 落地页、站点与转化组件的一站式工场。 |
    | insights tagline | 一屏看经营，再下钻洞察、人群与实验。 |
    | automation tagline | 洞察进来，Loop 跑起来，成交回验。 |
    | ecoflow tagline | 交易、学院、CRM 与插件生态。 |
    | command tagline | 目标、拍板、客户与结果，一屏指挥。 |
  - `insights.php` 四个 section 的说明改短或移到 `?`；卡片描述缩成单行并可截断；`automation.php` 的 4 步长句改成短标签 + 计数 + 点击跳转（见 P2-4）；`studio.php` MCP 条的括号解释改成帮助图标。
  - 新增通用帮助 popover 组件（`of-help`：button + 可复用 popover，支持 focus/Esc 关闭，深浅色用现有 token）；若已有组件则复用，不新造第二套 tooltip。
  - 验收前留存关键页 before/after 截图或 DOM 快照，确认首屏信息密度下降但所有入口可达。
- **文件**：`admin/config.php`、`assets/admin-ui.css`、`assets/admin-ui.js`、`admin/content-hub.php`、`admin/landing-pages.php`、`admin/insights.php`、`admin/automation.php`、`admin/ecoflow.php`、`admin/command.php`、`admin/studio.php`
- **验收**：
  - 首屏不再出现 30 字以上连续说明段落；新页面全部使用统一页头 helper
  - 删除的说明信息仍能在 `?` 帮助、画布或对应工具页找到，不丢功能线索
  - `design-guard.php --all` 通过；`storyline-audit.php` 无新增错误

### P2-4 用交互拆解说明：快捷动作、步骤条、预填画布（1 人日）

- **改法**：
  - 把「要怎么做」的静态说明改成可点击入口：
    - **自动化 4 步流程**：`.ulc-step` 改为一行可点击步骤条（洞察进来 / 起 Loop / 成交回验 / 放量），每步带当前数量或状态，点击进入对应区或预填 Agent 输入，不再显示整段说明。
    - **TIPS 页头动作**：每页最多保留 2 个主动作；其余低频动作收进「更多」下拉或卡片/文字链接。
    - **空状态**：为「还没有数据/页面/流程」的空状态加一个「让 Agent 帮我做」按钮，点击聚焦并展开当前页 Agent 启动条、预填对应 scope 的首条 intent（复用 `data-icw-input` / JS 接口，不新增网络请求）。
    - **卡片/说明**：内容中心 structure、assets、seo 等卡片目录只保留图标 + 标题 + 一句短说明，说明过长用 `title` / `?`；点击整卡可进入。Insights 的 section 说明改成辅助信息，卡片标题即入口。
    - **MFlow / WebsFlow 页面内说明条**：本批只处理顶部说明型长句（如 MFlow「当前已隔离至项目档案…；支持桌面拖拽看板…」改为状态徽标 + `?`），布局与拖拽交互留给第三期，避免两期冲突。
  - 给 Agent 组件加一个统一的页面内触发 API（例如 `window.ofAgentOpen({intent})`），供页头按钮、空状态、步骤条调用。
- **验收**：
  - 页面上不再有纯解释性的 3 行以上段落；每个被删的说明都有对应的可点击入口或帮助 popover
  - 点击空状态「让 Agent 帮我做」能展开当前页画布并带入预填需求；提交后能生成节点
  - 首屏 CTA 数量受控（不超过 4 个主按钮级别操作）

### P2-5 第二期回归与文案审查（0.5 人日）

- 跑完整质量门禁：`php tests/contract_suite.php`、`php scripts/design-guard.php --all`、`php scripts/storyline-audit.php`、`php tests/render_smoke_test.php`。
- 新增 `tests/admin_agent_entry_test.php`（若 P2-2 未建）并断言长标题已从页面移除。
- 走查 7 个页面的 Agent 流程（展开/收起/生成/执行/保存）与键盘导航；记录未完成的视觉细节到第四期候选，不在一期里堆重构。

---

## 第三期：WebsFlow / MFlow 重交互页面「先能用、再顺手」（6.5–7 人日）

**目标**：不追求一步到位的丝滑拖拽与复杂实时协同，先把当前丑陋布局和会丢数据/卡住的 bug 修掉，建立共享的布局与交互原语，让两个重工作台达到「看得清、点得动、保存得住、失败能恢复」。

### P3-1 共享工作区样式原语 + WebsFlow 工场排版重做（1.5 人日）

- **现状**（`lib/WebsFlowWorkspace.php:207-335`、`assets/admin-ui.css:447-463`）：
  - 三栏 `260px / minmax(0,1fr) / 290px` 把编辑区压得很窄；插入区块表单 5 个字段常驻左栏；中间区块卡片塞着表单和操作按钮，右边预览默认 `display:none`，点「实时预览」才在列表上方展开固定 460px iframe。
  - 大量内联 style 和 `onclick`；块添加/编辑/预览切换逻辑混在 HTML 里。
- **改法**：
  - 在 `assets/admin-ui.css` 定义共享原语（供 WebsFlow、MFlow 和后续工作台复用）：`.of-workspace`、`.of-workspace-rail`、`.of-workspace-main`、`.of-workspace-preview`、`.of-workspace-toolbar`、`.of-drag-handle`、`.of-save-status`、`.of-table-wrap`、`.of-field-row`；全部使用 tokens，适配深浅色。
  - WebsFlow 桌面布局改为**两栏**：
    - 左栏（约 380–420px）：顶部页面切换/版本/保存状态；「＋ 添加区块」按钮（点开才显示分组目录与定向字段，高级定向收进 `<details>`）；下方可排序区块列表，选中项原地展开编辑表单（标题/副标题/CTA），其余折叠为单行摘要。
    - 右栏（自适应）：**实时预览 sticky 且默认可见**，高度随视口（最小约 520px），顶部提供桌面/手机切换、全屏、刷新状态；≤1100px 时预览收为可展开抽屉或移到列表下方，不挤坏编辑区。
  - 区块操作：拖拽只在左栏的 `⋮⋮` handle 上触发；同时保留 ↑/↓ 按钮和删除确认，作为键盘/触屏替代。
  - 把预览切换、设备宽度切换等内联 `onclick` 改为事件委托绑定；预览 iframe 保持 sandbox，不引入外部脚本。
- **验收**：
  - 1440px 桌面：左编辑、右预览同时完整可见，首屏无需滚动即可看到至少一个区块的编辑与对应预览
  - 390px 移动：编辑区单列不横向溢出；预览可展开/收起；排序按钮仍可用
  - 预览默认可见；点击设备切换只改预览宽度，不整页刷新

### P3-2 WebsFlow 交互 bug 修复（1.5 人日）

- **已确认的 bug / 风险**（`lib/WebsFlowWorkspace.php:268-322`、`plugins/websflow-builder/plugin.php:201-215`）：
  1. **自动保存共用一个 `var timer`**：在 800ms 内编辑两个区块，前一个区块的保存会被 `clearTimeout` 取消，内容丢失。
  2. **排序保存后 `location.reload()`**：整页闪烁、滚动位置丢失、正在编辑的输入被刷新；排序失败只改状态文字，DOM 不回滚。
  3. **整卡 `draggable="true"` 包裹输入框**：拖选文字/点输入框容易误触发拖拽。
  4. **自动保存/排序 fetch 未显式带 CSRF**：依赖全局 fetch 补头；而 WebsFlow 的 `reorder`/`autosave` 路由声明 `auth=admin`，目前分发层只检查登录未校验 CSRF（`lib/PluginSystem.php:610`）。MFlow `task-move` 走 `mflowResolveActor()` 也存在会话 cookie 调用时的同类风险。
  5. 预览只在手动打开后显示；编辑表单有独立的保存按钮和自动保存两套路径，状态不一致时用户不知道是否保存成功。
- **改法**：
  - 自动保存改为**按区块独立的防抖队列**（Map/队列），同一区块只保留最后一次修改，不同区块并行不互相取消；`blur`/`change`/`pagehide` 时 flush；请求体带 `_csrf_token`；状态显示「未保存 / 保存中 / 已保存 / 保存失败」。
  - 排序：拖拽只改 DOM 顺序；drop 后发请求，失败时**按原顺序回滚 DOM** 并显示错误；成功不 `reload()`，直接用响应中的预览 HTML 更新 iframe，保留滚动位置与焦点。后端 `reorder` 响应补充 `preview`（或新增轻量预览接口）。
  - 给每个区块卡片加专用拖拽 handle；输入获得焦点/正在输入时不启动拖拽。
  - CSRF 收口：后台会话态写请求统一校验 CSRF（`PluginSystem::dispatch_api_route()` 对 `auth=admin` 的非 GET 请求执行 `csrf_verify()`；对 `auth=none` 但允许管理员会话的 `task-move` 等接口，在会话调用分支校验 CSRF，Bearer 外部 Agent 不受影响）。前端 fetch 显式带 `_csrf_token` / `X-CSRF-Token`。
  - 区块编辑表单的「保存」按钮触发同一保存队列并给出明确成功/失败反馈（或改为与自动保存一致的状态条），避免双重提交导致整页刷新。
  - 预览 iframe 更新失败时保留旧预览并提示，不白屏。
- **验收**：
  - 连续快速修改区块 A、B、C 的标题/副标题，等待后三个都落盘；刷新页面内容不丢
  - 拖拽排序成功后不闪页；模拟接口失败后顺序恢复原样并提示
  - 已登录管理员从非本站页面伪造 POST 调 WebsFlow/MFlow 写接口被 CSRF 拒绝；外部 Bearer Agent 调用不受影响
  - 用键盘 Tab 可以在表单与上下移动按钮间完成操作

### P3-3 MFlow 看板与日历：排版清爽 + 拖拽可恢复（1.5 人日）

- **现状**（`lib/MFlowWorkspace.php:213-315, 380-428, 568-685`、`assets/admin-ui.css:417-443`）：
  - 看板 6 列每列最小 235px，总宽约 1470px，常见桌面下横向滚动且列内控件挤压；卡片整卡 `draggable` 包住 3 个内联控件（阶段、分类、日期 select/input）；拖拽或改阶段先移动 DOM，失败不回滚；移动端 84vw 一列但卡片操作多。
  - 「5 路选题信号汇入池」卡片和筛选/新建表单常驻，首屏文字多。
  - 日历单元格靠拖拽改期，失败不回滚；拖回未排期池没有入口；月份头部与格子样式偏挤。
  - `moveItem` 降级路径 `fd.append('csrf_token', ...)` 使用了错误字段名（后台 `csrf_verify()` 认 `_csrf_token` 或 `X-CSRF-Token` 头），降级 POST 会校验失败。
  - `mf-toast` 用硬编码颜色 `#b91c1c/#111827`，深浅色下都不跟随主题。
- **改法**：
  - 看板顶部收成一条 sticky 工具栏：搜索、分类、仅看任务、快速新建；「5 路来源」压成可展开的来源 chips/统计，不再占一整张卡片。
  - 卡片重排：
    - 顶部：拖拽 handle + 标题 + 阶段/状态徽标；元信息最多显示 2 个徽标 +「+N」，其余在速览抽屉/提示中显示。
    - 底部操作区收进一个「排期/分类」折叠区或 `⋯` 菜单（含阶段选择、分类、日期、速览、编辑原文）；拖拽仍可改阶段，但控件不再挤在 235px 列宽里。
    - 列宽改为约 240–280px 固定列 + 横向滚动阴影/滚动条提示；提供「全部 / 进行中（前 4 阶段）」切换，默认可用状态清爽；空列显示一行空态而非大块空白。
  - 拖拽与内联改动的写操作：先保留 DOM 快照，服务器成功后再更新计数；失败回滚 DOM/控件值并 `toast` 错误；请求进行中给卡片 pending 状态，避免重复提交。
  - `moveItem` 降级 FormData 字段改为 `_csrf_token`；`mf-toast` 改回主题 token 类（`.mf-toast.ok/.err`）。
  - 日历：头部月份导航与标题同一行；星期栏 sticky；单元格高度统一、日期与空档标识清晰；拖入/拖出均支持（未排期池可作为 drop 目标清空日期），失败回滚；移动端保持横向滚动并显示当前月。
  - 键盘/无障碍：卡片菜单可 Tab 操作，拖拽 handle 有 `aria-label`，保留阶段 select 作为非拖拽路径。
- **验收**：
  - 1440px 下看板看得到完整列头与滚动提示；卡片不再因内联控件挤压变形；切换「进行中」不丢失筛选条件
  - 拖拽成功时列计数正确；模拟失败时卡片回到原列/原日期，toast 使用主题色
  - 日历跨月拖拽改期成功；失败回滚；`csrf_token` 错误字段名从代码中消失
  - 无 JS 报错（浏览器控制台）

### P3-4 MFlow 其余页签排版与可读性清理（1 人日）

- **范围**：`distributions`、`snapshot`、`multilang`、`agent-api` 四个页签（`lib/MFlowWorkspace.php:316-567`）。
- **改法**（只做清爽/可用，不重写业务）：
  - `distributions`：渠道覆盖矩阵卡片统一为一套紧凑统计卡；「新建变体」表单默认折叠成按钮/可展开面板（避免一进页就是长表单）；变体清单用统一 `.of-table-wrap`，字段宽度与空状态统一。
  - `snapshot`：顶部文章/排期摘要用 KPI 小卡 + 两列表格；空档日期与语种覆盖用一行 chips；衰减候选表格列精简，主操作为「回炉建任务」。
  - `multilang`：三块能力拆成并列卡片，说明句缩成一行，表单/按钮对齐；长简报用 `<details>` 或限高滚动区。
  - `agent-api`：接口表放进横向滚动容器；Token 表单字段两列排布；长提示词/密钥用等宽 + 复制按钮（复用现有 clipboard 模式），不在首屏铺长段落。
  - 统一空状态、按钮尺寸、卡片间距与移动端断点；清理该页签内与新建共享原语重复的内联样式。
- **验收**：
  - 四个页签在 1440 / 1024 / 390px 下无横向溢出（除明确可滚动的表格/矩阵）
  - 不出现整页常驻的长表单和 3 行以上说明段落；操作入口与之前一致

### P3-5 第三期回归测试与浏览器走查（1 人日）

- **新增回归测试**（`tests/admin_workspace_interaction_test.php` 或并入现有测试）：
  - WebsFlow：不再有跨表单共享 `var timer`；自动保存/排序请求带 `_csrf_token` 或 CSRF 头；排序成功路径不调用 `location.reload()`；区块拖拽只在 handle 上；预览默认可见。
  - MFlow：降级 FormData 字段为 `_csrf_token`；`.mf-toast` 不再硬编码十六进制颜色；看板卡片有拖拽 handle 与可访问的阶段菜单。
  - 插件 API：后台会话态 `auth=admin` 写请求缺 CSRF 时被拒绝；Bearer 外部 Agent 仍通过原有契约测试。
- **运行门禁**：同上 DoD 全量项 + `vendor/bin/phpstan analyse --memory-limit=1G` 不新增错误。
- **浏览器走查矩阵**（本地 `php -S 127.0.0.1:8080 router.php`，登录管理员）：
  - 页面：`/content-hub?tab=mflow&mftab=board`、`...&mftab=calendar`、`/content-hub?tab=mflow&mftab=distributions`、`/landing-pages?view=studio`、`/landing-pages?view=templates`、`/landing-pages?view=synced`
  - 尺寸：1440 桌面 / 1024 平板 / 390 移动；浅色 + 深色
  - 操作：新建区块、编辑多个区块、拖拽排序（成功 + 模拟失败）、看板拖列（成功 + 模拟失败）、日历改期、切换预览设备、刷新后数据保留
- **验收**：控制台无 JS 错误；关键交互失败可恢复；完成后形成一份简短验收记录（截图/问题清单）供第四期继续。

### 第三期完成时用户能感知的变化

- WebsFlow 打开就能看到左侧区块编辑、右侧实时预览，排序不再整页刷新，连续改多个区块不会丢保存。
- MFlow 看板列宽与卡片布局不再挤，拖拽失败会回到原位，日历改期更稳；各页签不再满屏长段落和大表单。
- 后台写接口在管理员会话下补上 CSRF 校验，外部 Agent Bearer 调用保持兼容。

---

## 第四期候选（本轮明确不做，避免范围膨胀）

- 全站 PRG + flash 反馈统一（D3 的完整版）；权限模型与入口可见性统一（D4）；抽屉替代页内编辑（D9）；全站 URL 参数单一化（D1）。
- MFlow / WebsFlow 的深度体验：虚拟滚动长列表、拖拽动画与自动滚动、实时协同/在线状态、预览与编辑区双向高亮定位、复杂画布节点缩放穿梭。
- Insights / EcoFlow 等非重交互工作台的卡片与图表细修（本轮只做文案瘦身与入口收编）。

---

## 附：关键文件索引

| 主题 | 文件 |
|---|---|
| 入口与导航 | `includes/admin-nav.php`、`admin/config.php`（`admin_tab_nav()`、`OF_ADMIN_UI_VER`） |
| 顶级工作台 | `admin/content-hub.php`、`admin/landing-pages.php`、`admin/insights.php`、`admin/automation.php`、`admin/ecoflow.php`、`admin/commerce.php`、`admin/command.php`、`admin/studio.php` |
| Agent 能力画布 | `includes/intent-canvas-widget.php`、`lib/IntentCanvas.php`、`assets/admin-ui.css`、`assets/admin-ui.js` |
| WebsFlow | `lib/WebsFlowWorkspace.php`、`lib/WebsFlowStudio.php`、`plugins/websflow-builder/plugin.php` |
| MFlow | `lib/MFlowWorkspace.php`、`lib/MFlowFactory.php`、`plugins/mflow-geo/plugin.php` |
| 接口鉴权/CSRF | `lib/PluginSystem.php`、`api/plugin.php` |
| 测试 | `tests/admin_entry_unification_test.php`、`tests/admin_contract_test.php`、`tests/render_smoke_test.php`、`tests/v1_intent_canvas_test.php`、`tests/contract_suite.php` |

---

## 第四期实施记录（D1 / D4 / D9）

> 2026-12-28 · 在第三期交互与空间布局收口后，单独处理涉及导航 / 权限 / 整体交互模型的三项：D1 URL 参数规范化、D4 工作台权限模型与入口可见性、D9 上下文抽屉与列表速览。未改动后台 CSS/JS 静态资源，`OF_ADMIN_UI_VER` 保持不变。

### D1 · canonical URL 参数

- 顶级工作台统一 `?tab=`：`content-hub`、`landing-pages`、`insights`、`automation`、`ecoflow` 及其旧直达页；`landing-pages` 以 `tab` 为 canonical，同时兼容历史 `view` / `sub`（不 301/302，旧链接继续 200）。
- MFlow 嵌套页签统一 `?sub=`；历史 `mftab` 继续识别并归一化，页面输出链接一律 `sub=`。
- SEO 中心（`content-hub?tab=seo&sub=…`）、CRM/课程/交易中心等页头与导航输出链接统一使用 canonical 参数；`tests/render_smoke_test.php` 与 `tests/admin_phase4_navigation_permissions_drawer_test.php` 覆盖 canonical + legacy 双入口。

### D4 · 工作台权限键、守卫与入口可见性

- `admin/config.php` 新增统一权限助手：`has_any_perm()` / `require_any_perm()` / `of_workspace_access_map()` / `admin_workspace_perms()` / `admin_workspace_can()` / `require_workspace()` / `admin_default_home_path()` / `admin_path_can_open()`。
  - 五个工作台键：`studio`、`content-hub`、`insights`、`automation`、`ecoflow`；每个工作台兼容原细粒度权限（如 `articles`、`cdp`、`crm`、`events`）和 `settings`，旧角色配置无需迁移即可继续进入对应工作台。
  - 登录落地按角色实际可访问工作台顺序回退（`/studio` → `/content-hub` → `/landing-pages` → `/insights` → `/automation` → `/ecoflow` → `/prodeck` → `/workspace`），不再出现登录即 403。
- 顶栏、侧栏导航树、全引擎矩阵、设置齿轮、项目档案选择器、快速新建菜单均按权限过滤；无权限入口不再渲染成死链。
- 90+ 后台子页守卫对齐工作台/父页权限（内容中心、洞察、自动化、EcoFlow、Studio/大脑等）；`comments` / `moderation` / `nav-editor` 等补齐兼容权限；`attribution` / `share-kols` 内联守卫改为 `has_any_perm()`；`/audit-log` 自身子 tab 权限口径修正为 `settings`。
- 各工作台内页头动作、卡片、空态 CTA、跨工作台链接按目标页权限过滤（含 MFlow / WebsFlow / InFlow / UserLoop 嵌入头、`command` 指挥台、`content-hub` 各域、`landing-pages`、`ecoflow` 生态区、`plugin-page` 横幅、`flow-family` 工作台入口、使用分析页链接等）。
- 自动巡检：对 10 个窄权限自定义角色（仅 articles / landing / content-hub / automation / insights / ecoflow / analytics / crm / tasks / settings）做深度 3 的页面抓取，除故意用种子路径验证的 403 边界外，站内链接零死链。

### D9 · 上下文抽屉与列表速览

- `admin/config.php` 注入全局抽屉壳（`#ofDrawerBackdrop` / `#ofDrawerPanel`）与 `window.ofOpenDrawer(kind, params)` / `window.ofCloseDrawer`；全局委托 `[data-of-drawer]` + `data-of-drawer-id`，无需各页写 JS。
- 新增 `admin_drawer_trigger(kind, id, label, class)` 输出标准触发器；CRM 线索/客户、MFlow 看板卡、WebsFlow 落地页、模块库、指挥台决策等列表已接入速览。
- `api/context-drawer.php` 支持 `person` / `decision` / `execution` / `mflow_card` / `landing_page` / `offer` / `campaign` / `flow` / `lead` / `customer` / `module`，返回统一区块并提供 canonical 完整页链接；`tests/admin_phase4_navigation_permissions_drawer_test.php` 覆盖触发器、API 运行时与未知对象降级。

### 验证

- `php tests/contract_suite.php` 全量契约测试通过；`php tests/admin_phase4_navigation_permissions_drawer_test.php`、`php tests/render_smoke_test.php`、`php tests/admin_entry_dedup_test.php`、`php tests/event_system_test.php`、`php tests/usability_ratchet_test.php`、`php tests/empty_state_contract_test.php`、`php tests/metrics_contract_test.php` 等定向测试通过。
- `bash scripts/ci.sh --fast`：225 个 `tests/*_test.php` 全部通过，Platform v3、前端版本同步、故事线审计与设计护栏通过；PHPStan 存量 52 条错误与 HEAD 基线一致（未新增，本机基线文件与当前 PHPStan 版本存在漂移，非本期引入）。
