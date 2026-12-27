# 后台顶级入口基础交互调研与统一报告

> 2026-12-28 · 调研范围：后台顶栏五大入口（Studio / 触达 Touch / 洞察 Insight / 个性化 Personalize / 销售 EcoFlow）及其顶级工作台与二级工作区。
> 本文先给现状矩阵与问题清单，再列「本次已统一」与「需要产品拍板后再统一」两部分。

## 一、现状矩阵（调研结论）

| 入口 / 页面 | 默认页签 | 页签 URL 参数 | 主标签实现 | 二级导航 | 提交反馈 | 权限守卫 |
|---|---|---|---|---|---|---|
| Studio `/studio` | 驾驶舱（无页内 tab） | — | 框架注入 `.of-ctabs`（簇内兄弟页 pill） | — | 内联 | `settings` |
| 增长指挥舱 `/command` | `goal` | `tab` | `.of-flow-tabs`（现统一走 helper） | 无（但另有 `.of-ctabs`） | 内联 `msg()`，无 PRG | 仅 `require_login()` |
| 触达 / MFlow `/content-hub` | `mflow` | 主 `tab`；MFlow 嵌套 `mftab`；SEO `sub` | 原私有 `.hub-tabs` → 现统一 | MFlow 嵌套原同为 `.of-flow-tabs` → 现二级；内容库/SEO 原为按钮组 → 现二级 | 内联 `msg()`，无 PRG | 仅 `require_login()` |
| 触达 / WebsFlow `/landing-pages` | `studio`（POST 保存时变 `aggregate`） | 主 `view`（`sub` 兼容）→ 现兼容 `tab` | `.of-flow-tabs`（现 helper） | 无 | 内联 `msg()`，保存无 PRG / 删除有跳转 | `landing` |
| 洞察 / inFlow `/insights` | `glance` | `tab`（旧 cdp/analytics 等别名） | `.of-flow-tabs`（现 helper） | 洞察内锚点 `.if-chips`；通道子视图 `.if-chips` | 内联 `msg()`，无 PRG | `settings` |
| 个性化 / UserLoop `/automation` | `loop` | `tab`（`omnichannel` 别名） | `.ulc-tabs-row` + `.of-flow-tabs`（现 helper） | 9 个旧工具收在 `<details>更多工具`；部分旧工具内部另有按钮组 | `flash()` + PRG（16 处 flash / 11 处跳转），另有 1 处内联 | `settings` |
| 销售 / EcoFlow `/ecoflow` | `overview` | `tab` | `.of-flow-tabs`（现 helper） | payflow/learnflow/crm 三个 tab 对应其他顶级页面入口 | 内联 `msg()`，无 PRG | 复合权限（commerce/marketplace/crm/courses/plugins，兜底 `settings`） |
| PayFlow `/commerce` | `finance`（未启用插件时 `products`） | `tab` | `.of-flow-tabs`（现 helper）+ 注入 `.of-ctabs` | — | 部分跳转 + 内联混用 | `settings` |
| LearnFlow `/manage-courses` | `catalog` | `tab` | `.of-flow-tabs`（现 helper）+ 注入 `.of-ctabs` | — | `flash()` + PRG | `courses` |
| CRM `/crm` | `pipeline` | `tab` | 旧 `.tabs` → 现 `.of-flow-tabs`（helper）+ 注入 `.of-ctabs` | — | `flash()` + PRG | `leads` |
| SEO 中心 `/seo-center` | `tools` | `tab` | 私有 `.seo-tabs` → 现统一 helper + 注入 `.of-ctabs` | — | 内联/子页各自 | 子页权限过滤 |

调研方法：读取页面源码 + 用已登录管理员会话渲染各顶级入口 HTML，统计 `.of-flow-tabs` / `.of-ctabs` / `.tabs` / `.hub-tabs` / `.seo-tabs` 等导航条与 PHP 告警（全部入口均能正常渲染，无 Fatal/Warning）。

## 二、主要不一致点（按影响排序）

### P0：直接造成「每个入口一套逻辑」的差异

1. **页签组件四套并存**：`admin/content-hub.php` 私有 `.hub-tabs` + 内联 CSS/JS；`admin/crm.php` 旧 `.tabs`；`admin/seo-center.php` 私有 `.seo-tabs`；其余引擎用 `.of-flow-tabs`。视觉、选中态、横向滚动、`aria-current` 行为不一致。
2. **层级语义不统一**：content-hub 顶部域标签 + 内部 MFlow 页签都是同款下划线 tab，出现「双层同款页签」；而脚本/商务/学院/CRM/SEO 中心常见「顶部 `.of-ctabs` 胶囊（簇内兄弟页）+ 下方页内 `.of-flow-tabs`」。
3. **URL 状态参数碎片化**：多数用 `?tab=`，WebsFlow 用 `?view=`（并兼容 `sub`），MFlow 嵌套用 `mftab`，SEO 子视图用 `sub`，Glance 周期用 `days`；`admin_nav_locate()` 原本只读 `tab`，`?view=` 入口定位不到对应子项，「最近打开」名称也不随页签变化。
4. **隐藏工具的当前态丢失**：`/automation` 的 9 个旧工具收在 `<details>更多工具`，从旧链接进入（如 `?tab=scoring`）时，顶部三个主 tab 都不高亮，「更多工具」也不展开/不高亮，用户不知道自己在哪。
5. **提交与反馈两套机制**：UserLoop / CRM / LearnFlow 用 `flash() + 302`（右下角 toast）；content-hub / landing-pages / insights / ecoflow / command / 各 workspace 多为内联 `msg()` 不跳转（刷新会重复提交，landing-pages 保存后还会把默认视图切到 `aggregate`）。Commerce 部分跳转部分内联。
6. **权限守卫口径不一**：content-hub 与 command 仅 `require_login()`；其余顶级入口分别要求 `settings` / `landing` / `courses` / `leads` / 复合权限；侧栏子项可见权限又用 `pages` / `articles` / `tasks` / `dam` 等，非超管角色看到的入口与实际能否打开可能不一致。

### P1：影响一致感但需要产品决策

7. **页内形态混用**：MFlow 域内是真实看板/工作区，但 content-hub 的 calendar / structure / assets / seo(tools) 是卡片目录，点击跳到独立页面；insights「洞察」同时有锚点 chips + 卡片网格 + 内嵌通道控制台。
8. **更多工具的暴露策略不同**：automation 隐藏 9 个旧工具，其他入口把全部页签铺开；insights 用 `.if-chips` 锚点过滤；内容中心用卡组。
9. **头部 Hero 结构不齐**：五大引擎普遍有 `h1 + .of-flow-banner-tag + .sub + 右侧动作`，command 没有 banner tag（h1 还带 emoji），studio/crm 等也各有样式；`.of-flow-head` 只被 workspace 使用。
10. **EcoFlow 页签与顶级入口重复**：`/ecoflow?tab=payflow|learnflow|crm` 是概览，但同主题又分别有 `/commerce`、`/manage-courses`、`/crm` 顶级入口与侧栏项，入口心智有重叠。
11. **编辑/详情交互不统一**：部分动作走右侧抽屉（`api/context-drawer.php` + 速览按钮），大量 CRUD 仍是页内表单/跳独立页；属于 Roadmap 里的长期统一项。

### P2：架构/安全层待定

12. **权限模型**：顶级工作台需要统一权限键与「只读/可编辑」边界，涉及角色权限数据与既有链接。
13. **URL 规范迁移**：若统一改 `?tab=`，需同步导航树、IntentCanvas deep_url、CommandPalette、MCP/文档、旧书签兼容（301 或参数别名）。

## 三、本次已实施（低风险、可回归）

1. **统一页签组件 `admin_tab_nav()`**：`admin/config.php:870`，输出统一 `.of-flow-tabs` / `.of-flow-tab`、当前项 `.on + aria-current="page"`、支持 `id` / `data-provider` / `aria-label` / `extra` 插槽，文案与链接默认转义。已迁移：
   - `admin/content-hub.php`（主域页签、内容库子视图、SEO 子视图）
   - `admin/landing-pages.php`、`admin/insights.php`、`admin/ecoflow.php`、`admin/command.php`、`admin/commerce.php`、`admin/courses.php`、`admin/automation.php`、`admin/crm.php`、`admin/seo-center.php`
   - 移除 content-hub 私有 `.hub-tabs`、SEO 中心私有 `.seo-tabs`、CRM 旧 `.tabs` 的主导航用法。
2. **确立三层导航语义并补样式**：
   - `.of-ctabs`：框架注入的簇内兄弟页胶囊条（保持现状，保证兄弟页可达）；
   - `.of-flow-tabs`：页内一级主标签；
   - `.of-flow-tabs-sub`：嵌套中心页里的二级标签（`assets/admin-ui.css:402`，使用现有字阶 `--fs-md`），MFlow 嵌入时自动附加（`lib/MFlowWorkspace.php:213`），content-hub 的 MFlow / 内容库 / SEO 子视图已统一。
3. **landing-pages 兼容 `?tab=`**：`admin/landing-pages.php:122` 接受 `view → tab → sub`，原有 `?view=` 链接、能力画布 deep link、导航树均不受影响（规范参数切换留给产品拍板）。
4. **automation 隐藏工具可见性修复**：`admin/automation.php:603-610` 当处于 `journey/loops/scoring/approvals/cro/identities/ab/archive/config` 时自动展开「更多工具」，当前项高亮，触发器高亮；旧工具内 4 个细分子页签改为统一二级页签。
5. **导航定位与历史别名补齐**：`includes/admin-nav.php` 的 `ADMIN_NAV_ALIAS` 新增 30+ 条 `content-hub-*` / `landing-pages-*` / `ecoflow-*` / `command-*` / `automation-*` / `insights-*` 映射；`admin_nav_locate()` 在 landing-pages 下同时读取 `view`/`sub`。侧栏簇高亮与「最近打开」名称现在与页内页签一致。
6. **后台资源版本 bump**：`OF_ADMIN_UI_VER` `20261211a → 20261228a`。
7. **回归测试**：新增 `tests/admin_entry_unification_test.php`（27 项），覆盖 helper 输出、10 个顶级页面使用统一组件、二级页签降级、31 组 tab/view 导航定位、landing-pages 参数别名、automation 当前态；文档指标已用 `php scripts/metrics.php --sync` 同步（219 → 220）。

## 四、本次未做 / 需要你拍板后统一改

| 编号 | 事项 | 为什么没直接改 | 可选方案与建议 |
|---|---|---|---|
| D1 | 统一 URL 参数为 `?tab=`（含把 MFlow 的 `mftab`、SEO 的 `sub` 收编/规范化） | 会动导航树、IntentCanvas、CommandPalette、MCP、文档与历史书签，需兼容策略 | 推荐：顶级页签统一 `tab`，`view`/`sub` 永久保留为别名（页面内透明兼容，不做 301 免得丢参数）；嵌套参数可保留 `mftab` 或改 `sub`，建议先在 landing-pages 观察 `tab` 别名的使用数据 |
| D2 | 是否保留「集群胶囊 `.of-ctabs` + 页内 tab」双层导航（command / commerce / courses / crm / seo-center） | 删掉任一层都会改变兄弟页可达路径与导航信息架构 | 推荐：保留现状三层语义（本次已统一视觉与层级）；若想彻底单层，下一步把 `.of-ctabs` 的兄弟入口并入侧栏展开或合并进页内主标签 |
| D3 | 统一提交反馈：PRG + 全局 toast vs 内联 `msg()` | 需逐页改 POST 处理（workspace 的 `*_handle_post`、landing-pages、insights、ecoflow、command、commerce），并同步测试断言 | 推荐：所有写操作 POST 后 PRG + `flash()` toast；校验错误保留内联 `msg('error')`；landing-pages 保存后固定回当前 `view`，不再切 `aggregate` |
| D4 | 统一顶级入口权限守卫与侧栏可见权限 | 涉及角色权限数据、既有非超管流程；content-hub/command 目前只要求登录 | 推荐：为五大入口各定一个工作台权限键（如 `content-hub` / `insights` / `automation` / `ecoflow` / `studio`），侧栏子项可见性复用同一个键，再逐角色验收 |
| D5 | content-hub 域内「工作台 vs 卡片目录」统一 | 是信息架构取舍，涉及把 calendar/structure/assets 等子页迁到域内还是保持跳转 | 推荐：高频域（MFlow、内容库、SEO）保持真实工作台；低频域保留目录卡片但统一为同一卡片组件/标题层级 |
| D6 | automation「更多工具」是否继续隐藏 9 个旧工具 | 是否暴露旧工具属产品策略 | 推荐：当前先保留折叠 + 当前态自动展开（本次已做）；若使用率低可进一步把其中 Loop 验证态机/审批提为二级页签 |
| D7 | 统一 Hero 头部组件 `admin_page_head()` | 视觉统一但涉及所有顶级页源码与既有文案/按钮布局 | 推荐：新增 helper，为 command/studio/crm 等补齐 `of-flow-banner-tag` + 副标题 + 右侧动作区，分两批迁移 |
| D8 | EcoFlow 页签与 PayFlow/LearnFlow/CRM 顶级入口重复 | 需要决定 EcoFlow 是「总览中枢」还是「第二套入口」 | 推荐：保留概览 tab 但明确为摘要 + 跳转卡片，导航树中不再与顶级入口争夺高亮 |
| D9 | 抽屉 vs 页内编辑（`context-drawer` / 右侧抽屉）统一 | 属长期交互重构（Roadmap 已有规划），改动面大 | 推荐：从列表页「速览」和高频详情开始统一挂 `ofOpenDrawer`，逐步替换独立详情页与长表单 |

## 五、验证记录（2026-12-28）

- `php tests/admin_entry_unification_test.php`：27 通过，0 失败
- `php tests/admin_contract_test.php`：1239 通过，0 失败
- `php tests/render_smoke_test.php`：86 个页面全部通过
- `php tests/contract_suite.php`：首次 219 通过 / 1 失败（仅 `metrics_contract_test` 指出文档测试数 219 应为 220）；执行 `php scripts/metrics.php --sync` 同步文档后，全量复跑 **220 passed · 0 failed**
- `php scripts/design-guard.php --all`：83 文件，0 风险
- `php scripts/storyline-audit.php`：ERROR 0 · WARN 1（既有 topics.php 重复首屏 warning）
- `php scripts/check-platform-contracts.php`：0 错误（1 条既有 prodeck 保留独立工作台提示）
- `php scripts/check-frontend-sync.php`：15 项全部一致
- `vendor/bin/phpstan analyse --memory-limit=1G`：存量 52 项既有报错（含 `includes/admin-nav.php` 既有 method_exists 等），本次改动未新增

> 本轮所有改动未提交、未推送、未部署；工作区同时保留此前 V1/V2 查漏补缺的未提交修改。
