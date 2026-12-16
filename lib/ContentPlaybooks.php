<?php
declare(strict_types=1);
/**
 * ContentPlaybooks —— MFlow（2026-10~12）内容生产标准规范包生成器
 *
 * 为任意 OpenFlow 项目档案（默认站点或自定义隔离项目）
 * 幂等生成 6 份隔离文档写入 `DATA_DIR/profiles/{project_id}/docs/*.md`：
 *   1. iron-rules           全局红线（Sanity 安全 / 目标防串库 / 双日期 / RULES-70 / RULES-80）
 *   2. creation-storylines  页面故事线总纲（本体 vs 模块两层抽象 / 变体族 / 6 维治理）
 *   3. blog-writer-sop      Blog 唯一父入口 SOP（意图 / 去重 / Anti-AI v4 / Multi-Turn / A6）
 *   4. features-writer-sop  Features 落地页唯一父入口 SOP（四层决策 / 七要素 / 55-60 痛点标题）
 *   5. quality-gates        三层质量门禁 L1/L2/L3 + Anti-Slop 12 项 + 禁用词库 + ≤3 轮熔断
 *   6. anti-bugs            Anti-Bugs 事故登记与机器防线反写表
 */

if (!function_exists('content_playbooks_catalog')) {

    /**
     * 按项目档案参数化生成 6 份标准内容规范 Markdown
     *
     * @param array<string,mixed> $profile
     * @return array<string,string>  slug => markdown
     */
    function content_playbooks_catalog(array $profile): array {
        $id     = (string)($profile['id'] ?? 'project');
        $name   = (string)($profile['name'] ?? $id);
        $domain = (string)($profile['domain'] ?? '');
        $driver = (string)($profile['cms']['driver'] ?? 'openflow_local');
        $pid    = (string)($profile['cms']['project_id'] ?? '');
        $ds     = (string)($profile['cms']['dataset'] ?? 'production');
        $langs  = implode(', ', array_map('strval', (array)($profile['languages'] ?? ['en', 'zh'])));
        $voice  = (string)($profile['brand_voice'] ?? '务实、具体、可核验，拒绝空泛 AI 套话。');
        $types  = implode(', ', array_map('strval', (array)($profile['cms']['doc_types'] ?? ['blog', 'compositePage'])));

        $cmsLine = $driver === 'sanity'
            ? "Sanity CMS（`project_id`: `" . ($pid !== '' ? $pid : '待配置') . "` · `dataset`: `{$ds}` · `doc_types`: `{$types}`）"
            : "OpenFlow 本地文章库（`driver: openflow_local`）";

        return [
            'iron-rules' => <<<MD
# {$name} · 全局内容与发布红线（Iron Rules）

> 继承自 MFlow 2026-10~12 生产铁律（RULES-00 / RULES-20 / RULES-70 / RULES-80），项目档案：`{$id}`。

## 1. CMS 与目标隔离铁律
- **当前 CMS**：{$cmsLine}
- **Publish Target Guard**：写入前必须核对目标 `project_id` 与当前项目档案一致，严禁跨项目串写。
- **严禁破坏性操作**：禁止 `sanity deploy`、禁止改 `schemaTypes/`、禁止 `--replace` 全量覆盖、禁止批量删除 production 文档；异常页面**修复优先于删除**。
- **双写发布时间**：任何 Blog / 落地页写入或发布时，**必须同时设置 `releaseDate` 与 `publishedAt`**（列表排序认 `releaseDate`，SEO/Sitemap 认 `publishedAt`）。
- **人工发布闸门**：外部 Agent 仅可写入 `drafts.*` 草稿或将任务标记为 `status: ready`，正式上线必须经人工审批。

## 2. 数量预算与防注水铁律（RULES-70）
- **落地页（Features）**：正文 600–1,200 词 · H2 4–7 个 · FAQ 3–5 条 · 数据点 ≥5。
- **Blog**：常规深度稿 1,800–3,500 词；Pillar 长文 6,000–9,000 词（长文必须走 Multi-Turn 状态机，单次输出 ≤3,000 词）。
- **防注水 6 禁令**：禁止同义反复、禁止“综上所述”式复述、禁止模板过渡词堆砌、禁止连续 2 个列表块、单段 ≤300 字符、**宁短不水（删减优先于扩写）**。
- **零幻觉**：产品参数、定价、客户案例、竞品对比必须有依据；无法核验一律标 `[待考证]`。

## 3. 多语言铁律（RULES-80）
- **目标语种**：`{$langs}`
- 多语言是**按目标市场原生重写**，不是逐句机翻；品牌名与官方术语全篇统一。
- 跨语言字数当量不得低于主语种 60%；严禁英文壳子、跨语种版本行泄漏或日文残留简体字形。
MD,

            'creation-storylines' => <<<MD
# {$name} · 页面故事线总纲（Storylines SSOT）

> 继承自 MFlow 两层抽象（本体职责 vs 组件 `_type`）与 6 维统一治理。

## 1. 两个层级（别混用）
- **本体（Section Role）**：页面一段区块的叙事职责（产品语言，如首屏 / 能力网格 / 步骤流程 / 对比 / 证言 / FAQ / 收口 CTA）。
- **模块（Component `_type`）**：CMS 与前端注册表的具体组件（工程语言，如 `hero`、`bento-grid`、`feature-tabs`、`step-flow`、`faq`、`cta-band`）。
- **铁律**：变体族内可替换，跨族增删必须先修改故事线定义本身；`faq` 永远位于底部 CTA 之前（收口序 O1）。

## 2. 故事线治理的 6 个维度
选定一条命名故事线后，以下 6 维全部以该故事线为准，禁止在 Skill 里各写一套：
1. **文案目标**（Hero 四件套 + 七要素）
2. **模块序列**（`sections` / `blocks[]` 顺序）
3. **受众与意图**（Persona × Search Intent）
4. **配图与媒体范围**（必填 `alt`，禁止编造素材 URL）
5. **CRO 与按钮语气**（trial / compare / showcase / trust）
6. **质检基线**（L1 注册表 + 故事线顺序强校验）

## 3. 推荐 4 条 Features 命名故事线
| 故事线 ID | 适用意图 | 推荐区块序列 |
|---|---|---|
| `features-core` | 核心功能搜索转化 | `hero → bento-grid → feature-tabs → step-flow → testimonial → faq → cta-band` |
| `features-workflow` | 多步骤工作流实操 | `hero → step-flow → feature-tabs → media-gallery → rich-text → faq → cta-band` |
| `features-vs-competitor` | 竞品对比与替代决策 | `hero → comparison-table → bento-grid → testimonial → faq → cta-band` |
| `features-showcase` | 视觉案例 / 投放承接 | `hero → logo-cloud → media-gallery → bento-grid → related-cards → faq → cta-band` |
MD,

            'blog-writer-sop' => <<<MD
# {$name} · Blog 创作唯一父入口 SOP

> 站点：{$domain} · 品牌声线：{$voice}

## 1. 唯一父入口治理
- 所有博客写作请求统一走单一父入口；分类子指南只定义该类别结构骨架，不得各自复制发布与质检制度。
- 动笔前先宣布 5 行路由头：`Content type` / `CMS category` / `Funnel` / `Framework` / `Language & Track`。

## 2. 六步串行生产链
1. **意图对齐与双层去重**：工具交易词交 Features 页，信息/教程/对比词走 Blog；检查线上与本地是否已有同 slug，排名 4–20 旧文优先翻新。
2. **Angle Engine + Outline**：长文（≥3,000 词）首轮强制只出大纲（含一句话立场 spine、3 个反方误区、≥5 个数据点、H2 字数预算、决策矩阵、产品真实操作角色）。
3. **Anti-AI Writing Rules v4**：
   - 禁开头统计句、禁 `Part 1/2/3`、禁 `There are three reasons...`、禁三明治段落、禁三列竞品对比表当主结构。
   - 必含 4 件套：首人称真实视角 + ≥1 个踩坑/局限段 + 工具搭配场景 + ≥1 条可引用金句。
4. **A6 标题与正文倒推 TDK**：先写正文再倒推 TDK；**强制 `title ≠ H1`**；EN `title` ≤60（CJK ≤30），`seo.description` 70–155 字符。
5. **结构化落盘**：Portable Text 正文数组（禁裸 Markdown 字符串），双写 `releaseDate` + `publishedAt`，封面必带 `alt`。
6. **L1 门禁 → `status: ready`（STOP）**：调用 `mflow_sanity_gate_check` 或本地门禁脚本，**BLOCK = 0** 后写入 `drafts.*` 等待人工审批。
MD,

            'features-writer-sop' => <<<MD
# {$name} · Features 落地页唯一父入口 SOP

> 承继 MFlow `landing-writer` 四层决策模型与 2026-11 痛点标题标准。

## 1. 意图路由前置
- **工具/交易意图** → Features 页（必须提供清晰试用入口）。
- **竞品对比/替代** → 对比故事线页（客观可核验，禁主观打分）。
- **教程/信息意图** → 转 Blog，不用落地页硬接 `how to`。
- **一词一主页**：同主词不重复建可收录页；投放变体页设 `noIndex: true`。

## 2. 四层决策
1. **PAGE-BRIEF**：锁定 slug（kebab-case）、Persona、输入→输出、语种、收录策略。
2. **选命名故事线**：从 `creation-storylines` 选唯一 ID，严禁绕开故事线自由拼模块。
3. **七要素 + 强证明**：每页落齐 Buyer / Input / Output / Edit path / Proof / CTA / FAQ；Hero 四件套（主语+输入+输出+降风险）；每页 ≥1 类强证明（样片/步骤/格式与版权说明/对比/边界，仅 Logo 墙不算强证明）。
4. **按钮语气**：按流量阶段匹配（搜索试用重消除风险，对比页重并排验证，案例页重结果速度）。

## 3. 痛点标题与 TDK 倒推
- 先写完整区块正文，再提取 TDK，禁止字符硬截断。
- 英文落地页标题建议 **55–60 字符**（CJK ≤30），三结构择一：① 失败/痛点直述 ② 反常识纠正 ③ 数字+场景；禁止「主题: 承诺」模板模具。
MD,

            'quality-gates' => <<<MD
# {$name} · 三层质量门禁与 Anti-Slop 红线（QA）

> 对应 OpenFlow `SanityBridge::sanity_gate_document()` 与 MCP 工具 `mflow_sanity_gate_check`。

## 1. 三层门禁
- **L1 静态发布门禁（必须 BLOCK=0）**：
  1. Thin / Skeleton 拦截（Blog 词当量低于语种地板，或 `H2 ≥ 12 && weq < 2000`）
  2. TDK 校验（`title` / `seo.title` ≤60 EN / ≤30 CJK，`seo.description` 70–160，Blog 强制 `title ≠ H1`）
  3. 占位符与泄漏拦截（`[TODO]`、`TBD`、`lorem ipsum`、`{{`、`IMAGE PLACEHOLDER`、`📋`、`section_xx`、跨语种版本行）
  4. Anti-Slop 禁用词与脚本扩写模板句拦截
  5. 语种脚本对齐（`zh`/`zh-TW`、`ja`、`ko`、`ru`）
  6. 结构契约校验（Portable Text `body[0]._type`、原生 `blocks[]` `_type`/`_key`、封面 `alt`、双日期 `releaseDate`+`publishedAt`）
- **L2 发布后验证**：写入 Sanity 后立即核验正式文档日期、封面、正文与 SEO 字段完整。
- **L3 深度审计与返修熔断**：每段回答「谁读 / 为何现在 / 读完改变什么 / 下一步」；同一任务质检打回 **最多 3 轮**，超 3 轮触发熔断交人工决策。

## 2. 禁用词速查
- **EN**：`unlock`, `revolutionize`, `game-changer`, `leverage`, `streamline`, `empower`, `seamless`, `seamlessly`, `delve`, `testament`, `unprecedented`, `cutting-edge`, `the future of`, `pave the way`, `tapestry`, `beacon`
- **ZH**：`赋能`, `闭环`, `抓手`, `链路`, `生态位`, `底层逻辑`, `方法论`, `心智`, `对齐`, `颗粒度`, `打法`, `痛点`, `破局`, `颠覆性`, `前沿`
MD,

            'anti-bugs' => <<<MD
# {$name} · Anti-Bugs 事故登记与反写表

> 每次上线冒烟或线上巡检发现新缺陷，必须登记于此并将校验逻辑反写进发布门禁。

| 编号 | 常见事故 | 机器防线 |
|---|---|---|
| AB-01 | 跨项目误写 Sanity 数据集 | Publish Target Guard 强校验 `project_id` |
| AB-02 | 新发文章列表排序错乱 / 无日期 | 发布时强制双写 `releaseDate` + `publishedAt` |
| AB-03 | Blog `body` 写进裸 Markdown 字符串 | L1 门禁检查 `body[0]._type != null` |
| AB-04 | 骨架空壳稿或超短稿误发上线 | L1 门禁拦截 `thin` 与 `skeleton(H2>=12, weq<2000)` |
| AB-05 | 占位符 / 草稿符号泄漏到线上 | L1 正则全扫描 `[TODO]` / `IMAGE PLACEHOLDER` / `📋` |
| AB-06 | 多语言版本出现英文壳子或语种混杂 | L1 语种脚本对齐校验 + 跨语种版本行拦截 |
| AB-07 | 落地页区块未注册或顺序漂移 | `blocks[]` 注册表 + 故事线变体族顺序校验 |
MD,
        ];
    }
}
