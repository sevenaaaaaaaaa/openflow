# OpenFlow × MFlow 内容生产规范与发布门禁（吸收落地文档）

> 版本：v1.0 · 2026-12-14  
> 来源：吸收 MFlow 2026-10~12 最新生产体系（多品牌配置分离、`RULES-00/20/30/70/80`、`blog-writer` / `landing-writer` 唯一父入口、`section_registry` + `storylines` 强校验、2026-12-09 `publish_content_gate`）并原生接入 OpenFlow 项目档案与 Sanity 发布桥。

---

## 一、核心落地模块

| 模块 | 文件 | 职责 |
|---|---|---|
| **多项目完全隔离档案** | `lib/ProjectProfiles.php` | 按项目独占 `data/profiles/{id}/` 隔离目录：独立 `config.json`（0600 凭据隔离）+ 独立 `docs/*.md`（运行时自由新建，零私有配置硬编码） |
| **标准规范包生成器** | `lib/ContentPlaybooks.php` | 幂等生成 6 份规范文档（`iron-rules` / `creation-storylines` / `blog-writer-sop` / `features-writer-sop` / `quality-gates` / `anti-bugs`），供人与外部强 Agent 共读 |
| **Sanity 发布桥与内容门禁** | `lib/SanityBridge.php` | 提供 `sanity_gate_document()`（L1 发布门禁）、`sanity_publish_target_guard()`（防串库）与 `sanity_publish_draft()`（自动双写 `releaseDate`+`publishedAt` + 门禁阻断） |
| **后台与 MCP 开放接口** | `admin/project-profiles.php`<br>`plugins/mflow-geo/plugin.php` | 后台一键注入标准规范包、草稿门禁体检与受门禁保护的人工审批发布；新增 MCP 工具 `project_seed_playbooks` 与 `mflow_sanity_gate_check` |

---

## 二、Sanity 发布内容门禁（`sanity_gate_document`）

每次在 `/project-profiles?tab=sanity` 点击「门禁体检」或「审批发布」，或外部 Agent 调用 MCP `mflow_sanity_gate_check` 时，执行以下检查（命中任一 `blocks` 项即阻断）：

1. **Thin / Skeleton**：Blog 词当量低于语种地板（EN/JA `<950`、KO `<900`、ZH `<700`）或骨架空壳（`H2 ≥ 12 && weq < 2000`）。
2. **TDK 与 A6 标题门禁**：`title`、`seo.title` 缺失或超长（EN `>60` / CJK `>30`）；`seo.description` 缺失或超出 `70–160` 字符；Blog 的 `title` 与正文 `h1` 完全相同。
3. **Slug 与结构契约**：`slug` 非 kebab-case；Blog `body` 为裸 Markdown 字符串（缺 Portable Text `_type`）；原生 `blocks[]` 存在缺失 `_type` 的区块。
4. **占位符与跨语种泄漏**：`[TODO]`、`TBD`、`lorem ipsum`、`{{`、`IMAGE PLACEHOLDER`、`📋`、`section_xx`、跨语种版本行。
5. **Anti-Slop 禁用词与模板句黑名单**：英文/中文高频 AI 套话与脚本扩写模板句。
6. **语种脚本对齐**：`zh`/`zh-TW` 需含汉字、`ja` 需含假名/汉字、`ko` 需含谚文、`ru` 需含西里尔字母。
7. **日期双写保障**：`sanity_publish_draft()` 发布正式文档时自动保证 `releaseDate` 与 `publishedAt` 同步存在，杜绝前端列表排序失效。

---

## 三、外部 Agent 标准协同流（MCP）

1. `project_list_profiles` → 确认目标项目 ID。
2. `project_seed_playbooks`（首次）→ 为该项目注入 6 份标准规范文档。
3. `project_read_docs` → 读取 `iron-rules`、`creation-storylines`、`blog-writer-sop` / `features-writer-sop`、`quality-gates`。
4. 创作草稿并调用 `mflow_sanity_gate_check` → 确认 `ok: true`（BLOCK = 0；返修 ≤3 轮熔断）。
5. `mflow_sanity_save_draft` → 写入 `drafts.*` 草稿，由人工在 OpenFlow `/project-profiles?tab=sanity` 审批发布。
