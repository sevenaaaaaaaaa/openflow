<?php
declare(strict_types=1);
/**
 * WebsFlowStudio —— 魔块 WebsFlow 原生落地页工场引擎（Batch 2）
 *
 * 在 OpenFlow SQLite 上原生实现 WebsFlow 完整闭环（彻底淘汰 iframe）：
 *   1. SQLite 主存储（wf_pages + wf_snapshots）：落地页唯一真源 + 版本快照一键回滚
 *   2. 13 套场景模板库 + 44 个成品区块目录（支持一键实例化与区块增删排序）
 *   3. 区块级人群定向（新/老访客、登录态、UTM、设备、时段、UserLoop 8 阶段/分群）
 *   4. 故事线 → 质检（QA 评分与问题项）→ 交付包（单文件 HTML 内嵌 Meta/OG/JSON-LD + CDP 埋点 + A/B z 检验）
 *   5. 公开托管渲染（已发布 200 / 草稿 404），转化表单直入 EventBus 与 UserLoop CDP
 */

require_once __DIR__ . '/Database.php';
require_once __DIR__ . '/BlockTargeting.php';
require_once __DIR__ . '/AbTestStats.php';

if (!function_exists('wf_studio_ensure')) {

    /**
     * 确保 wf_pages 与 wf_snapshots 表存在（按 PDO 实例缓存）
     */
    function wf_studio_ensure(): void {
        static $readyConnId = 0;
        $conn = Database::conn();
        $cid = spl_object_id($conn);
        if ($readyConnId === $cid) return;

        $conn->exec("CREATE TABLE IF NOT EXISTS wf_pages (
            id               TEXT PRIMARY KEY,
            slug             TEXT NOT NULL UNIQUE,
            title            TEXT NOT NULL DEFAULT '',
            template_id      TEXT NOT NULL DEFAULT '',
            status           TEXT NOT NULL DEFAULT 'draft',
            hosted_url       TEXT NOT NULL DEFAULT '',
            blocks_json      TEXT NOT NULL DEFAULT '[]',
            seo_json         TEXT NOT NULL DEFAULT '{}',
            ab_experiment_id TEXT NOT NULL DEFAULT '',
            views            INTEGER NOT NULL DEFAULT 0,
            conversions      INTEGER NOT NULL DEFAULT 0,
            version          INTEGER NOT NULL DEFAULT 1,
            created_at       TEXT NOT NULL DEFAULT '',
            updated_at       TEXT NOT NULL DEFAULT ''
        )");
        $conn->exec("CREATE INDEX IF NOT EXISTS idx_wf_pages_status ON wf_pages(status, updated_at)");

        $conn->exec("CREATE TABLE IF NOT EXISTS wf_snapshots (
            id          INTEGER PRIMARY KEY AUTOINCREMENT,
            page_id     TEXT NOT NULL,
            version     INTEGER NOT NULL,
            note        TEXT NOT NULL DEFAULT '',
            blocks_json TEXT NOT NULL DEFAULT '[]',
            seo_json    TEXT NOT NULL DEFAULT '{}',
            created_at  TEXT NOT NULL DEFAULT ''
        )");
        $conn->exec("CREATE INDEX IF NOT EXISTS idx_wf_snap_page ON wf_snapshots(page_id, version)");
        $readyConnId = $cid;
    }

    /**
     * 44 个标准成品区块目录
     *
     * @return array<string,array{label:string,group:string,defaults:array<string,mixed>}>
     */
    function wf_block_catalog(): array {
        return [
            // 首屏 Hero (6)
            'hero_split'       => ['label' => '双栏首屏 Hero',     'group' => '首屏', 'defaults' => ['h1' => '用一套系统跑通增长全闭环', 'sub' => '触达 · 洞察 · 个性化 · 销售一体化', 'cta' => '立即免费开始', 'cta_url' => '#lead-form']],
            'hero_centered'    => ['label' => '居中聚焦 Hero',     'group' => '首屏', 'defaults' => ['h1' => '重新定义一人公司增长方式', 'sub' => '无需拼接 10 个 SaaS', 'cta' => '预约演示', 'cta_url' => '#lead-form']],
            'hero_video'       => ['label' => '视频演示 Hero',     'group' => '首屏', 'defaults' => ['h1' => '3 分钟看懂核心工作流', 'sub' => '真实生产环境录屏', 'cta' => '立即试用', 'cta_url' => '#lead-form']],
            'hero_countdown'   => ['label' => '倒计时活动 Hero',   'group' => '首屏', 'defaults' => ['h1' => '限时早鸟名额开放', 'sub' => '含 1v1 诊断与全套模板', 'cta' => '锁定席位', 'cta_url' => '#lead-form']],
            'hero_ebook'       => ['label' => '白皮书领资料 Hero', 'group' => '首屏', 'defaults' => ['h1' => '2026 增长实战白皮书', 'sub' => '免费获取 PDF 与检查清单', 'cta' => '免费下载', 'cta_url' => '#lead-form']],
            'hero_minimal'     => ['label' => '极简宣言 Hero',     'group' => '首屏', 'defaults' => ['h1' => '少即是多，聚焦结果', 'sub' => '面向高频交付的轻量入口', 'cta' => '立刻体验', 'cta_url' => '#lead-form']],
            // 痛点与价值 (8)
            'pain_cards'       => ['label' => '三栏痛点卡片',       'group' => '价值', 'defaults' => ['title' => '为什么传统方案总卡壳', 'items' => ['工具割裂数据不通', '内容产出无法归因', '获客与成交断层']]],
            'before_after'     => ['label' => '改造前后对比',       'group' => '价值', 'defaults' => ['title' => '上线前后效率对比', 'items' => ['之前：手工导表拼接', '现在：一条数据贯穿 TIPS']]],
            'feature_grid'     => ['label' => '核心能力四宫格',     'group' => '价值', 'defaults' => ['title' => '核心能力', 'items' => ['可视化编排', '人群定向', 'A/B z 检验', '一键导出']]],
            'bento_matrix'     => ['label' => 'Bento 能力矩阵',     'group' => '价值', 'defaults' => ['title' => '模块化能力拼图', 'items' => ['内容工厂', '落地页工场', 'CDP 洞察', '收款开课']]],
            'workflow_steps'   => ['label' => '四步落地流程',       'group' => '价值', 'defaults' => ['title' => '4 步即可上线', 'items' => ['选模板', '配区块与定向', '质检打分', '一键托管']]],
            'metric_strip'     => ['label' => '关键数字指标条',     'group' => '价值', 'defaults' => ['title' => '可核验交付口径', 'items' => ['44 个成品模块', '13 套场景模板', '0 外部依赖']]],
            'comparison_table' => ['label' => '方案横向对比表',     'group' => '价值', 'defaults' => ['title' => '为什么选择原生一体化', 'items' => ['独立部署 vs 原生融合']]],
            'architecture_map' => ['label' => '架构链路图块',       'group' => '价值', 'defaults' => ['title' => '数据与业务同源', 'items' => ['Touch → Insight → Personalize → Sales']]],
            // 社会证明与信任 (8)
            'logo_wall'        => ['label' => '生态/工具标志墙',    'group' => '信任', 'defaults' => ['title' => '兼容主流生态协议', 'items' => ['MCP', 'CloudEvents', 'GA4', 'Shopify']]],
            'testimonials'     => ['label' => '客户评价卡片',       'group' => '信任', 'defaults' => ['title' => '真实使用者反馈', 'items' => ['上线当天完成首笔闭环转化']]],
            'case_study'       => ['label' => '深度案例拆解',       'group' => '信任', 'defaults' => ['title' => '标杆落地案例', 'items' => ['30 天搭建完整增长操作系统']]],
            'instructor_bio'   => ['label' => '主理人/讲师介绍',    'group' => '信任', 'defaults' => ['title' => '关于主理人', 'items' => ['一线实战派 · 持续交付']]],
            'trust_badges'     => ['label' => '安全与合规徽章',     'group' => '信任', 'defaults' => ['title' => '数据主权与安全承诺', 'items' => ['私有化部署', '零明文密钥', '随时导出']]],
            'media_mentions'   => ['label' => '社区与媒体报道',     'group' => '信任', 'defaults' => ['title' => '开源社区讨论', 'items' => ['GitHub 开源可审计']]],
            'stats_counter'    => ['label' => '动态数据里程碑',     'group' => '信任', 'defaults' => ['title' => '累计交付', 'items' => ['100% 开源可控']]],
            'guarantee_box'    => ['label' => '零风险保障框',       'group' => '信任', 'defaults' => ['title' => '清晰边界承诺', 'items' => ['支持 7 天冷静期与完整导出']]],
            // 产品与课程展示 (8)
            'syllabus_outline' => ['label' => '训练营课程大纲',     'group' => '展示', 'defaults' => ['title' => '课程大纲与实战任务', 'items' => ['Day 1 诊断', 'Day 2 搭建', 'Day 3 交付']]],
            'pricing_tiers'    => ['label' => '三档定价方案表',     'group' => '展示', 'defaults' => ['title' => '透明方案选择', 'items' => ['开源自部署 ¥0', '专业陪跑', '团队定制']]],
            'deliverables'     => ['label' => '交付物清单块',       'group' => '展示', 'defaults' => ['title' => '你将直接带走', 'items' => ['完整源码', '运行模板', '检查清单']]],
            'screenshot_tabs'  => ['label' => '多标签界面预览',     'group' => '展示', 'defaults' => ['title' => '核心界面一览', 'items' => ['看板视图', '日历视图', '数据视图']]],
            'video_showcase'   => ['label' => '产品实操视频块',     'group' => '展示', 'defaults' => ['title' => '实操演示', 'items' => ['完整跑通一个增长闭环']]],
            'interactive_demo' => ['label' => '交互体验嵌入块',     'group' => '展示', 'defaults' => ['title' => '在线体验', 'items' => ['免注册查看沙盘']]],
            'changelog_cards'  => ['label' => '版本演进时间轴',     'group' => '展示', 'defaults' => ['title' => '持续迭代记录', 'items' => ['Batch 1 UserLoop+MFlow', 'Batch 2 WebsFlow+LearnFlow']]],
            'resource_bundle'  => ['label' => '资料与工具包展示',   'group' => '展示', 'defaults' => ['title' => '附赠实战工具包', 'items' => ['提示词库', 'SOP 模板']]],
            // 转化与互动 (8)
            'lead_form'        => ['label' => '线索留资表单',       'group' => '转化', 'defaults' => ['title' => '立即获取方案 / 预约 30 分钟诊断', 'cta' => '提交并获取', 'fields' => ['email', 'name', 'note']]],
            'cta_banner'       => ['label' => '通栏行动召唤条',     'group' => '转化', 'defaults' => ['title' => '准备好把散落工具收口为一了吗？', 'cta' => '马上开始', 'cta_url' => '#lead-form']],
            'sticky_cta'       => ['label' => '底部悬浮转化条',     'group' => '转化', 'defaults' => ['title' => '限时开放体验', 'cta' => '立即申请', 'cta_url' => '#lead-form']],
            'faq_accordion'    => ['label' => '常见问题 FAQ',       'group' => '转化', 'defaults' => ['title' => '常见问题解答', 'items' => ['支持私有化部署吗？支持。', '需要 MySQL 吗？默认零依赖 SQLite。']]],
            'booking_slot'     => ['label' => '1v1 预约时段块',     'group' => '转化', 'defaults' => ['title' => '选择你的诊断时段', 'cta' => '确认预约', 'cta_url' => '#lead-form']],
            'coupon_callout'   => ['label' => '老客专属优惠条',     'group' => '转化', 'defaults' => ['title' => '回访老客专属权益码', 'cta' => '立即核销', 'cta_url' => '#lead-form']],
            'waitlist_box'     => ['label' => '候补名单收集框',     'group' => '转化', 'defaults' => ['title' => '加入新版本优先体验名单', 'cta' => '加入名单', 'cta_url' => '#lead-form']],
            'referral_card'    => ['label' => '推荐裂变激励卡',     'group' => '转化', 'defaults' => ['title' => '推荐好友双方各得奖励', 'cta' => '生成推荐链接', 'cta_url' => '#lead-form']],
            // 导航与页脚 (6)
            'top_nav'          => ['label' => '精简顶栏导航',       'group' => '结构', 'defaults' => ['brand' => 'OpenFlow', 'links' => ['功能', '方案', 'FAQ']]],
            'announcement_bar' => ['label' => '顶部公告横幅',       'group' => '结构', 'defaults' => ['text' => 'OpenFlow Batch 2 全原生落地页工场已上线']],
            'section_divider'  => ['label' => '故事线过渡分隔',     'group' => '结构', 'defaults' => ['text' => '接下来看看如何落地']],
            'speaker_agenda'   => ['label' => '活动议程表',         'group' => '结构', 'defaults' => ['title' => '议程安排', 'items' => ['19:30 开场', '20:00 实操拆解', '20:45 答疑']]],
            'contact_strip'    => ['label' => '多渠道联系条',       'group' => '结构', 'defaults' => ['title' => '直接联系我们', 'items' => ['邮件 / 微信 / GitHub']]],
            'footer_clean'     => ['label' => '极简版权页脚',       'group' => '结构', 'defaults' => ['text' => '© 2026 Understory · Powered by OpenFlow']],
        ];
    }

    /**
     * 13 套场景模板库
     *
     * @return array<string,array{id:string,name:string,scenario:string,blocks:list<string>}>
     */
    function wf_templates(): array {
        return [
            'saas-growth'    => ['id' => 'saas-growth',    'name' => 'SaaS 增长主落地页',   'scenario' => '软件获客',   'blocks' => ['announcement_bar', 'hero_split', 'pain_cards', 'feature_grid', 'testimonials', 'pricing_tiers', 'faq_accordion', 'lead_form', 'footer_clean']],
            'bootcamp-enroll'=> ['id' => 'bootcamp-enroll','name' => '训练营招生转化页',     'scenario' => '学院招生',   'blocks' => ['hero_countdown', 'pain_cards', 'syllabus_outline', 'instructor_bio', 'deliverables', 'testimonials', 'pricing_tiers', 'faq_accordion', 'lead_form', 'footer_clean']],
            'product-launch' => ['id' => 'product-launch', 'name' => '新品发布引爆页',       'scenario' => '版本发布',   'blocks' => ['hero_video', 'metric_strip', 'bento_matrix', 'before_after', 'changelog_cards', 'cta_banner', 'lead_form', 'footer_clean']],
            'ebook-magnet'   => ['id' => 'ebook-magnet',   'name' => '白皮书/资料留资页',    'scenario' => '线索磁铁',   'blocks' => ['hero_ebook', 'deliverables', 'trust_badges', 'lead_form', 'footer_clean']],
            'webinar-event'  => ['id' => 'webinar-event',  'name' => '直播/活动报名页',      'scenario' => '活动报名',   'blocks' => ['hero_countdown', 'speaker_agenda', 'instructor_bio', 'lead_form', 'faq_accordion', 'footer_clean']],
            'consult-1v1'    => ['id' => 'consult-1v1',    'name' => '1v1 诊断咨询预约页',   'scenario' => '高客单咨询', 'blocks' => ['hero_centered', 'case_study', 'workflow_steps', 'booking_slot', 'lead_form', 'footer_clean']],
            'tool-compare'   => ['id' => 'tool-compare',   'name' => '竞品对比 SEO 转化页',  'scenario' => '搜索承接',   'blocks' => ['hero_centered', 'comparison_table', 'before_after', 'testimonials', 'cta_banner', 'lead_form', 'footer_clean']],
            'open-source'    => ['id' => 'open-source',    'name' => '开源项目官方介绍页',   'scenario' => '开发者增长', 'blocks' => ['hero_split', 'architecture_map', 'feature_grid', 'media_mentions', 'faq_accordion', 'cta_banner', 'footer_clean']],
            'ecom-flagship'  => ['id' => 'ecom-flagship',  'name' => '单品爆款转化页',       'scenario' => '商品销售',   'blocks' => ['hero_split', 'metric_strip', 'testimonials', 'guarantee_box', 'pricing_tiers', 'lead_form', 'footer_clean']],
            'brand-story'    => ['id' => 'brand-story',    'name' => '品牌理念与方法论页',   'scenario' => '品牌心智',   'blocks' => ['hero_minimal', 'before_after', 'architecture_map', 'case_study', 'contact_strip', 'footer_clean']],
            'pricing-hub'    => ['id' => 'pricing-hub',    'name' => '透明定价与套餐页',     'scenario' => '成交转化',   'blocks' => ['hero_centered', 'pricing_tiers', 'comparison_table', 'guarantee_box', 'faq_accordion', 'lead_form', 'footer_clean']],
            'case-showcase'  => ['id' => 'case-showcase',  'name' => '客户案例见证合集页',   'scenario' => '信任加速',   'blocks' => ['hero_centered', 'metric_strip', 'case_study', 'testimonials', 'cta_banner', 'lead_form', 'footer_clean']],
            'h5-referral'    => ['id' => 'h5-referral',    'name' => 'H5 裂变活动页',        'scenario' => '社交传播',   'blocks' => ['hero_countdown', 'coupon_callout', 'referral_card', 'lead_form', 'footer_clean']],
        ];
    }

    /**
     * 规范化读取单页对象
     *
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    function wf_hydrate_page(array $row): array {
        $blocks = json_decode((string)($row['blocks_json'] ?? '[]'), true);
        $seo = json_decode((string)($row['seo_json'] ?? '{}'), true);
        return [
            'id'               => (string)($row['id'] ?? ''),
            'slug'             => (string)($row['slug'] ?? ''),
            'title'            => (string)($row['title'] ?? ''),
            'template_id'      => (string)($row['template_id'] ?? ''),
            'status'           => (string)($row['status'] ?? 'draft'),
            'hosted_url'       => (string)($row['hosted_url'] ?? ''),
            'blocks'           => is_array($blocks) ? array_values($blocks) : [],
            'seo'              => is_array($seo) ? $seo : [],
            'ab_experiment_id' => (string)($row['ab_experiment_id'] ?? ''),
            'views'            => (int)($row['views'] ?? 0),
            'conversions'      => (int)($row['conversions'] ?? 0),
            'version'          => (int)($row['version'] ?? 1),
            'created_at'       => (string)($row['created_at'] ?? ''),
            'updated_at'       => (string)($row['updated_at'] ?? ''),
        ];
    }

    /**
     * 基于场景模板一键实例化一个可编辑落地页（自动写首版快照）
     *
     * @param array<string,mixed> $in
     * @return array{ok:bool,page?:array<string,mixed>,error?:string}
     */
    function wf_create_from_template(string $templateId, string $slug, string $title, array $in = []): array {
        wf_studio_ensure();
        $tpls = wf_templates();
        $tpl = $tpls[$templateId] ?? $tpls['saas-growth'];
        $catalog = wf_block_catalog();

        $cleanSlug = trim((string)preg_replace('/[^a-z0-9_-]+/i', '-', strtolower(trim($slug))), '-');
        $title = trim($title);
        if ($cleanSlug === '' || $title === '') {
            return ['ok' => false, 'error' => '需要合法的 slug 与 title'];
        }

        $blocks = [];
        foreach ($tpl['blocks'] as $idx => $bType) {
            $meta = $catalog[$bType] ?? ['label' => $bType, 'defaults' => []];
            $blocks[] = [
                'id'       => 'blk_' . ($idx + 1) . '_' . $bType,
                'type'     => $bType,
                'label'    => $meta['label'],
                'props'    => $meta['defaults'],
                'audience' => [],
            ];
        }

        $seo = array_merge([
            'title'    => $title,
            'desc'     => trim((string)($in['desc'] ?? ($title . ' — OpenFlow 原生落地页'))),
            'og_image' => trim((string)($in['og_image'] ?? '')),
        ], is_array($in['seo'] ?? null) ? $in['seo'] : []);

        return wf_save_page([
            'slug'        => $cleanSlug,
            'title'       => $title,
            'template_id' => $tpl['id'],
            'status'      => (string)($in['status'] ?? 'draft'),
            'blocks'      => is_array($in['blocks'] ?? null) ? $in['blocks'] : $blocks,
            'seo'         => $seo,
            'note'        => '从模板 ' . $tpl['id'] . ' 创建',
        ]);
    }

    /**
     * 保存落地页并自动生成版本快照（支持按 slug 幂等更新）
     *
     * @param array<string,mixed> $in
     * @return array{ok:bool,page?:array<string,mixed>,error?:string}
     */
    function wf_save_page(array $in): array {
        wf_studio_ensure();
        $slug = trim((string)preg_replace('/[^a-z0-9_-]+/i', '-', strtolower(trim((string)($in['slug'] ?? '')))), '-');
        $title = trim((string)($in['title'] ?? ''));
        if ($slug === '' || $title === '') {
            return ['ok' => false, 'error' => '需要提供 slug 与 title'];
        }

        $existingRows = Database::query("SELECT * FROM wf_pages WHERE slug = ? LIMIT 1", [$slug]);
        $prev = $existingRows ? wf_hydrate_page($existingRows[0]) : null;
        $now = date('c');

        $id = $prev ? (string)$prev['id'] : ('wfp_' . substr(hash('sha256', $slug . '|' . microtime(true)), 0, 10));
        $version = $prev ? ((int)$prev['version'] + 1) : 1;
        $status = in_array((string)($in['status'] ?? ($prev['status'] ?? 'draft')), ['draft', 'published'], true)
            ? (string)($in['status'] ?? ($prev['status'] ?? 'draft'))
            : 'draft';
        $templateId = (string)($in['template_id'] ?? ($prev['template_id'] ?? 'custom'));
        $hostedUrl = trim((string)($in['hosted_url'] ?? ($prev['hosted_url'] ?? ('/api/plugin/websflow-builder/public?slug=' . $slug))));
        $blocks = is_array($in['blocks'] ?? null) ? array_values($in['blocks']) : ($prev['blocks'] ?? []);
        $seo = is_array($in['seo'] ?? null) ? $in['seo'] : ($prev['seo'] ?? ['title' => $title, 'desc' => $title]);
        $abExpId = array_key_exists('ab_experiment_id', $in) ? trim((string)$in['ab_experiment_id']) : (string)($prev['ab_experiment_id'] ?? '');
        $views = $prev ? (int)$prev['views'] : 0;
        $conversions = $prev ? (int)$prev['conversions'] : 0;
        $createdAt = $prev ? (string)$prev['created_at'] : $now;

        $blocksJson = json_encode($blocks, JSON_UNESCAPED_UNICODE) ?: '[]';
        $seoJson = json_encode($seo, JSON_UNESCAPED_UNICODE) ?: '{}';

        // V5 工作空间独立配额：新建落地页占用 landing_pages 配额（编辑已有页面不重复扣减）
        $ofWsId = function_exists('workspace_current_id') ? workspace_current_id() : '';
        $ofQuotaConsumed = false;
        if ($prev === null && $ofWsId !== '' && function_exists('workspace_quota_consume')) {
            $ofQ = workspace_quota_consume(null, 'landing_pages', 1);
            if (empty($ofQ['ok'])) {
                return ['ok' => false, 'error' => 'quota_exceeded', 'resource' => 'landing_pages', 'quota' => $ofQ];
            }
            $ofQuotaConsumed = true;
        }

        try {
            Database::execute(
                "INSERT OR REPLACE INTO wf_pages
                 (id, slug, title, template_id, status, hosted_url, blocks_json, seo_json, ab_experiment_id, views, conversions, version, created_at, updated_at)
                 VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)",
                [$id, $slug, $title, $templateId, $status, $hostedUrl, $blocksJson, $seoJson, $abExpId, $views, $conversions, $version, $createdAt, $now]
            );

            Database::execute(
                "INSERT INTO wf_snapshots (page_id, version, note, blocks_json, seo_json, created_at) VALUES (?,?,?,?,?,?)",
                [$id, $version, trim((string)($in['note'] ?? ('v' . $version))), $blocksJson, $seoJson, $now]
            );
        } catch (\Throwable $e) {
            if ($ofQuotaConsumed && function_exists('workspace_quota_release')) {
                workspace_quota_release(null, 'landing_pages', 1);
            }
            throw $e;
        }

        // V5 公测漏斗：工作空间首次发布真实落地页 → first_output
        $justPublished = $status === 'published' && (!$prev || (string)($prev['status'] ?? '') !== 'published');
        if ($justPublished && !str_starts_with($id, 'wfp_demo_') && $ofWsId !== '') {
            try {
                if (!function_exists('launch_telemetry_track')) require_once __DIR__ . '/LaunchTelemetry.php';
                launch_telemetry_track($ofWsId, 'first_output', [
                    'source' => 'landing_page',
                    'page_id' => $id,
                    'slug' => $slug,
                ]);
            } catch (\Throwable $e) {}
        }

        return ['ok' => true, 'page' => wf_get_page($slug) ?? []];
    }

    /** @return array<string,mixed>|null */
    function wf_get_page(string $slug): ?array {
        wf_studio_ensure();
        $rows = Database::query("SELECT * FROM wf_pages WHERE slug = ? LIMIT 1", [$slug]);
        return $rows ? wf_hydrate_page($rows[0]) : null;
    }

    /** @return list<array<string,mixed>> */
    function wf_list_pages(int $limit = 100): array {
        wf_studio_ensure();
        $limit = max(1, min(500, $limit));
        $rows = Database::query("SELECT * FROM wf_pages ORDER BY updated_at DESC LIMIT {$limit}");
        return array_map('wf_hydrate_page', $rows);
    }

    /** @return list<array<string,mixed>> */
    function wf_list_snapshots(string $pageId, int $limit = 20): array {
        wf_studio_ensure();
        $limit = max(1, min(100, $limit));
        return Database::query("SELECT id, page_id, version, note, created_at FROM wf_snapshots WHERE page_id = ? ORDER BY version DESC LIMIT {$limit}", [$pageId]);
    }

    /**
     * 一键回滚到指定历史版本快照（回滚本身也会记一条新版本，绝不丢历史）
     *
     * @return array<string,mixed>
     */
    function wf_restore_snapshot(string $slug, int $targetVersion): array {
        $page = wf_get_page($slug);
        if (!$page) return ['ok' => false, 'error' => 'page_not_found'];
        $snaps = Database::query(
            "SELECT * FROM wf_snapshots WHERE page_id = ? AND version = ? LIMIT 1",
            [$page['id'], $targetVersion]
        );
        if (!$snaps) return ['ok' => false, 'error' => 'snapshot_not_found'];
        $snap = $snaps[0];
        $blocks = json_decode((string)$snap['blocks_json'], true);
        $seo = json_decode((string)$snap['seo_json'], true);
        return wf_save_page([
            'slug'        => $slug,
            'title'       => $page['title'],
            'template_id' => $page['template_id'],
            'status'      => $page['status'],
            'blocks'      => is_array($blocks) ? $blocks : [],
            'seo'         => is_array($seo) ? $seo : [],
            'note'        => '回滚自 v' . $targetVersion,
        ]);
    }

    /**
     * 扩展区块级人群定向判定（在 BlockTargeting 基础上增加 device、hour_range 与 UserLoop stage）
     *
     * @param array<string,mixed> $block
     * @param array<string,mixed> $ctx
     */
    function wf_block_visible(array $block, array $ctx): bool {
        if (!blocktarget_visible($block, $ctx)) return false;
        $a = is_array($block['audience'] ?? null) ? $block['audience'] : [];
        if (!$a) return true;

        $device = strtolower(trim((string)($a['device'] ?? 'any')));
        if ($device !== '' && $device !== 'any' && strtolower((string)($ctx['device'] ?? 'desktop')) !== $device) {
            return false;
        }
        $stage = strtolower(trim((string)($a['stage'] ?? '')));
        if ($stage !== '' && strtolower((string)($ctx['stage'] ?? 'visitor')) !== $stage) {
            return false;
        }
        if (!empty($a['hour_range']) && preg_match('/^(\d{1,2})-(\d{1,2})$/', (string)$a['hour_range'], $m)) {
            $h = isset($ctx['local_hour']) ? (int)$ctx['local_hour'] : (int)date('G');
            $s = (int)$m[1];
            $e = (int)$m[2];
            $inRange = $s <= $e ? ($h >= $s && $h <= $e) : ($h >= $s || $h <= $e);
            if (!$inRange) return false;
        }
        return true;
    }

    /**
     * 渲染自包含单文件 HTML（内嵌 Meta / OG / JSON-LD 结构化数据 + 区块级人群定向过滤 + CDP 转化埋点）
     *
     * @param array<string,mixed> $page
     * @param array<string,mixed> $ctx
     */
    function wf_render_page_html(array $page, array $ctx = [], bool $standalone = true): string {
        $seo = is_array($page['seo'] ?? null) ? $page['seo'] : [];
        $title = (string)($seo['title'] ?? ($page['title'] ?? 'OpenFlow Landing'));
        $desc = (string)($seo['desc'] ?? $title);
        $ogImg = (string)($seo['og_image'] ?? '');
        $slug = (string)($page['slug'] ?? 'landing');

        $visibleBlocks = [];
        foreach ((array)($page['blocks'] ?? []) as $blk) {
            if (!is_array($blk)) continue;
            if (wf_block_visible($blk, $ctx)) $visibleBlocks[] = $blk;
        }

        $jsonLd = [
            '@context'    => 'https://schema.org',
            '@type'       => 'WebPage',
            'name'        => $title,
            'description' => $desc,
            'identifier'  => $slug,
        ];

        $sectionsHtml = '';
        $needsPayflowEmbed = false;
        foreach ($visibleBlocks as $blk) {
            $type = htmlspecialchars((string)($blk['type'] ?? 'section'), ENT_QUOTES, 'UTF-8');
            $props = is_array($blk['props'] ?? null) ? $blk['props'] : [];
            $h1 = htmlspecialchars((string)($props['h1'] ?? ''), ENT_QUOTES, 'UTF-8');
            $heading = htmlspecialchars((string)($props['title'] ?? ''), ENT_QUOTES, 'UTF-8');
            $sub = htmlspecialchars((string)($props['sub'] ?? ($props['text'] ?? '')), ENT_QUOTES, 'UTF-8');
            $cta = htmlspecialchars((string)($props['cta'] ?? ''), ENT_QUOTES, 'UTF-8');
            $ctaUrl = htmlspecialchars((string)($props['cta_url'] ?? '#lead-form'), ENT_QUOTES, 'UTF-8');
            $offerSlug = trim((string)($props['offer_slug'] ?? ($props['offer_id'] ?? '')));
            $campaignId = trim((string)($props['campaign_id'] ?? ($seo['campaign_id'] ?? '')));

            $body = '';
            if ($h1 !== '') $body .= "<h1>{$h1}</h1>";
            elseif ($heading !== '') $body .= "<h2>{$heading}</h2>";
            if ($sub !== '') $body .= "<p class=\"sub\">{$sub}</p>";

            if (is_array($props['items'] ?? null) && $props['items']) {
                $body .= '<div class="wf-grid">';
                foreach ($props['items'] as $it) {
                    $body .= '<div class="wf-item">' . htmlspecialchars((string)$it, ENT_QUOTES, 'UTF-8') . '</div>';
                }
                $body .= '</div>';
            }

            if ($offerSlug !== '') {
                // 原生全品类 Offer 嵌入式收银台按钮（自动走服务端 Offer 定价 + 跨页归因）
                $needsPayflowEmbed = true;
                $offerPrice = '';
                $offerTitle = $heading ?: $offerSlug;
                if (is_file(__DIR__ . '/OfferCampaignBackbone.php')) {
                    try {
                        require_once __DIR__ . '/OfferCampaignBackbone.php';
                        $ofObj = of_offer_get($offerSlug);
                        if ($ofObj) {
                            $offerPrice = number_format((float)$ofObj['price'], 2, '.', '');
                            $offerTitle = (string)$ofObj['title'];
                        }
                    } catch (\Throwable $e) {}
                }
                $btnText = $cta !== '' ? $cta : ('立即购买' . ($offerPrice !== '' ? (' · ¥' . $offerPrice) : ''));
                $body .= '<button type="button" class="wf-btn" data-payflow-buy'
                    . ' data-offer="' . htmlspecialchars($offerSlug, ENT_QUOTES, 'UTF-8') . '"'
                    . ($campaignId !== '' ? (' data-campaign="' . htmlspecialchars($campaignId, ENT_QUOTES, 'UTF-8') . '"') : '')
                    . ($offerPrice !== '' ? (' data-price="' . htmlspecialchars($offerPrice, ENT_QUOTES, 'UTF-8') . '"') : '')
                    . ' data-title="' . htmlspecialchars($offerTitle, ENT_QUOTES, 'UTF-8') . '">'
                    . htmlspecialchars($btnText, ENT_QUOTES, 'UTF-8') . '</button>';
            } elseif ($type === 'lead_form') {
                $body .= '<form id="lead-form" class="wf-form" method="post" action="/api/plugin/websflow-builder/lead-hook">'
                    . '<input type="hidden" name="slug" value="' . htmlspecialchars($slug, ENT_QUOTES, 'UTF-8') . '">'
                    . '<input type="email" name="email" placeholder="你的工作邮箱" required>'
                    . '<input type="text" name="name" placeholder="你的称呼">'
                    . '<button type="submit">' . ($cta ?: '提交') . '</button>'
                    . '</form>';
            } elseif ($cta !== '') {
                $body .= '<a class="wf-btn" href="' . $ctaUrl . '">' . $cta . '</a>';
            }

            $sectionsHtml .= "<section class=\"wf-sec wf-{$type}\" data-block=\"{$type}\"><div class=\"wf-wrap\">{$body}</div></section>\n";
        }

        $tEsc = htmlspecialchars($title, ENT_QUOTES, 'UTF-8');
        $dEsc = htmlspecialchars($desc, ENT_QUOTES, 'UTF-8');
        $ogTag = $ogImg !== '' ? '<meta property="og:image" content="' . htmlspecialchars($ogImg, ENT_QUOTES, 'UTF-8') . '">' : '';
        $ldJson = json_encode($jsonLd, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return "<!doctype html>\n<html lang=\"zh-CN\"><head>\n"
            . "<meta charset=\"utf-8\">\n"
            . "<meta name=\"viewport\" content=\"width=device-width,initial-scale=1\">\n"
            . "<title>{$tEsc}</title>\n"
            . "<meta name=\"description\" content=\"{$dEsc}\">\n"
            . "<meta property=\"og:title\" content=\"{$tEsc}\">\n"
            . "<meta property=\"og:description\" content=\"{$dEsc}\">\n"
            . $ogTag . "\n"
            . "<script type=\"application/ld+json\">{$ldJson}</script>\n"
            . "<style>body{margin:0;font-family:system-ui,-apple-system,sans-serif;color:#111827;background:#fafaf8;line-height:1.65}"
            . ".wf-sec{padding:52px 20px;border-bottom:1px solid #e5e7eb}.wf-wrap{max-width:960px;margin:0 auto}"
            . "h1{font-size:clamp(28px,4vw,44px);line-height:1.18;margin:0 0 12px}h2{font-size:26px;margin:0 0 12px}.sub{color:#4b5563;font-size:17px}"
            . ".wf-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(210px,1fr));gap:14px;margin-top:18px}"
            . ".wf-item{background:#fff;border:1px solid #e5e7eb;border-radius:12px;padding:16px}"
            . ".wf-btn,button{display:inline-block;margin-top:16px;padding:12px 22px;border-radius:999px;background:#111827;color:#ddff0e;text-decoration:none;font-weight:700;border:0;cursor:pointer}"
            . ".wf-form{display:grid;gap:10px;max-width:420px;margin-top:16px}.wf-form input{padding:11px 14px;border:1px solid #d1d5db;border-radius:10px;font-size:15px}</style>\n"
            . "</head><body>\n{$sectionsHtml}"
            . ($standalone ? "<script>window.__WF_SLUG=" . json_encode($slug) . ";</script>\n" : '')
            . ($needsPayflowEmbed ? "<script src=\"/assets/payflow-embed.js\"></script>\n" : '')
            . "</body></html>";
    }

    /**
     * 一键为魔块 WebsFlow 落地页的定价/CTA 区块绑定全品类 Offer 收银台与 Campaign 战役归因
     *
     * @return array{ok:bool,slug?:string,offer_slug?:string,campaign_id?:string,error?:string}
     */
    function wf_bind_offer_checkout(string $slug, string $offerIdOrSlug, string $campaignId = '', string $ctaLabel = ''): array {
        $page = wf_get_page($slug);
        if (!$page) return ['ok' => false, 'error' => 'page_not_found'];
        $offerSlug = trim($offerIdOrSlug);
        if ($offerSlug === '') return ['ok' => false, 'error' => 'missing_offer'];

        $blocks = (array)($page['blocks'] ?? []);
        $bound = false;
        foreach ($blocks as &$b) {
            if (!is_array($b)) continue;
            if (in_array((string)($b['type'] ?? ''), ['pricing_tiers', 'cta_banner', 'coupon_callout'], true)) {
                $b['props'] = is_array($b['props'] ?? null) ? $b['props'] : [];
                $b['props']['offer_slug'] = $offerSlug;
                if ($campaignId !== '') $b['props']['campaign_id'] = $campaignId;
                if ($ctaLabel !== '') $b['props']['cta'] = $ctaLabel;
                $bound = true;
                break;
            }
        }
        unset($b);
        if (!$bound) {
            $blocks[] = [
                'id'    => 'blk_offer_' . substr(hash('sha256', $offerSlug), 0, 6),
                'type'  => 'cta_banner',
                'props' => array_filter([
                    'title'       => '立即开通全套权益',
                    'offer_slug'  => $offerSlug,
                    'campaign_id' => $campaignId,
                    'cta'         => $ctaLabel ?: '立即购买',
                ]),
            ];
        }
        $seo = is_array($page['seo'] ?? null) ? $page['seo'] : [];
        if ($campaignId !== '') $seo['campaign_id'] = $campaignId;
        $saved = wf_save_page(array_merge($page, ['blocks' => $blocks, 'seo' => $seo, 'note' => '绑定 Offer 收银台: ' . $offerSlug]));
        return !empty($saved['ok'])
            ? ['ok' => true, 'slug' => $slug, 'offer_slug' => $offerSlug, 'campaign_id' => $campaignId]
            : ['ok' => false, 'error' => (string)($saved['error'] ?? 'save_failed')];
    }

    /**
     * 落地页故事线与上线前质检（0-100 分 + 逐项核验清单）
     *
     * @param array<string,mixed> $page
     * @return array{score:int,passed:bool,checks:list<array{id:string,ok:bool,detail:string}>}
     */
    function wf_audit_page(array $page): array {
        $blocks = (array)($page['blocks'] ?? []);
        $types = array_map(fn($b): string => is_array($b) ? (string)($b['type'] ?? '') : '', $blocks);
        $seo = is_array($page['seo'] ?? null) ? $page['seo'] : [];

        $hasHero = false;
        foreach ($types as $t) {
            if (str_starts_with($t, 'hero_')) { $hasHero = true; break; }
        }
        $hasProof = (bool)array_intersect($types, ['testimonials', 'case_study', 'metric_strip', 'trust_badges', 'logo_wall']);
        $hasConversion = (bool)array_intersect($types, ['lead_form', 'cta_banner', 'booking_slot', 'pricing_tiers', 'waitlist_box']);
        $hasSeo = trim((string)($seo['title'] ?? '')) !== '' && trim((string)($seo['desc'] ?? '')) !== '';
        $hasEnoughBlocks = count($blocks) >= 3;

        $checks = [
            ['id' => 'hero',       'ok' => $hasHero,         'detail' => $hasHero ? '包含首屏 Hero 与主标题' : '缺少首屏 Hero 区块'],
            ['id' => 'proof',      'ok' => $hasProof,        'detail' => $hasProof ? '包含信任背书/案例/指标证据' : '建议补充评价、案例或指标条提升可信度'],
            ['id' => 'conversion', 'ok' => $hasConversion,   'detail' => $hasConversion ? '包含明确转化动作或留资表单' : '缺少转化出口（lead_form / cta_banner / pricing）'],
            ['id' => 'seo',        'ok' => $hasSeo,          'detail' => $hasSeo ? 'Meta Title / Description 完整' : '请补齐 SEO Title 与 Description'],
            ['id' => 'structure',  'ok' => $hasEnoughBlocks, 'detail' => $hasEnoughBlocks ? '故事线结构完整（≥3 区块）' : '区块数量过少（<3）'],
        ];

        $passedCnt = count(array_filter($checks, fn(array $c): bool => $c['ok']));
        $score = (int)round($passedCnt / count($checks) * 100);
        return ['score' => $score, 'passed' => $score >= 80, 'checks' => $checks];
    }

    /**
     * 交付包流水线：输出单文件 HTML + 质检报告 + UTM 链接 + 绑定 A/B 双比例 z 检验结果
     *
     * @return array<string,mixed>
     */
    function wf_build_delivery_pack(string $slug): array {
        $page = wf_get_page($slug);
        if (!$page) return ['ok' => false, 'error' => 'page_not_found'];
        $html = wf_render_page_html($page, [], true);
        $audit = wf_audit_page($page);
        $ab = !empty($page['ab_experiment_id']) ? ul_ab_evaluate((string)$page['ab_experiment_id']) : null;

        return [
            'ok'         => true,
            'slug'       => $slug,
            'version'    => $page['version'],
            'html_bytes' => strlen($html),
            'html'       => $html,
            'audit'      => $audit,
            'ab_test'    => $ab,
            'utm_links'  => [
                'wechat'      => $page['hosted_url'] . '&utm_source=wechat&utm_campaign=' . $slug,
                'xiaohongshu' => $page['hosted_url'] . '&utm_source=xiaohongshu&utm_campaign=' . $slug,
                'x'           => $page['hosted_url'] . '&utm_source=x&utm_campaign=' . $slug,
            ],
        ];
    }

    /**
     * 统计曝光 / 转化（供公开托管页与表单回流调用）
     */
    function wf_record_metric(string $slug, string $field = 'views'): void {
        if (!in_array($field, ['views', 'conversions'], true)) return;
        wf_studio_ensure();
        Database::execute("UPDATE wf_pages SET {$field} = {$field} + 1 WHERE slug = ?", [$slug]);
    }

    /**
     * P1-G3：按拖拽顺序重排落地页区块（自动留存版本快照）
     *
     * @param list<int> $order 原区块下标的新排列顺序
     * @return array<string,mixed>
     */
    function wf_reorder_blocks(string $slug, array $order): array {
        $page = wf_get_page($slug);
        if (!$page) return ['ok' => false, 'error' => 'page_not_found'];
        $blocks = array_values((array)($page['blocks'] ?? []));
        $cnt = count($blocks);
        if ($cnt === 0) return ['ok' => true, 'page' => $page];

        $reordered = [];
        $used = [];
        foreach ($order as $idx) {
            $i = (int)$idx;
            if ($i >= 0 && $i < $cnt && !isset($used[$i])) {
                $reordered[] = $blocks[$i];
                $used[$i] = true;
            }
        }
        // 保底追加任何未出现在 order 中的区块，避免误删
        for ($i = 0; $i < $cnt; $i++) {
            if (!isset($used[$i])) $reordered[] = $blocks[$i];
        }
        return wf_save_page(array_merge($page, ['blocks' => $reordered, 'note' => '拖拽重排区块顺序']));
    }

    /**
     * P1-G3：无感自动保存防抖落盘（轻量覆盖单区块文案，不制造碎片版本快照）
     *
     * @param array<string,mixed> $patch block_index(int), heading(string), sub(string), cta(string)
     * @return array<string,mixed>
     */
    function wf_autosave_draft(string $slug, array $patch): array {
        $page = wf_get_page($slug);
        if (!$page) return ['ok' => false, 'error' => 'page_not_found'];
        $idx = (int)($patch['block_index'] ?? -1);
        $blocks = array_values((array)($page['blocks'] ?? []));
        if (!isset($blocks[$idx]) || !is_array($blocks[$idx])) {
            return ['ok' => false, 'error' => 'invalid_block_index'];
        }
        $props = is_array($blocks[$idx]['props'] ?? null) ? $blocks[$idx]['props'] : [];
        if (array_key_exists('heading', $patch)) {
            $h = trim((string)$patch['heading']);
            if (array_key_exists('h1', $props)) $props['h1'] = $h; else $props['title'] = $h;
        }
        if (array_key_exists('sub', $patch)) {
            $s = trim((string)$patch['sub']);
            if (array_key_exists('sub', $props)) $props['sub'] = $s; else $props['text'] = $s;
        }
        if (array_key_exists('cta', $patch)) {
            $props['cta'] = trim((string)$patch['cta']);
        }
        $blocks[$idx]['props'] = $props;
        $now = gmdate('Y-m-d\TH:i:s\Z');
        Database::execute(
            "UPDATE wf_pages SET blocks_json = ?, updated_at = ? WHERE slug = ?",
            [json_encode($blocks, JSON_UNESCAPED_UNICODE), $now, $slug]
        );
        return [
            'ok'       => true,
            'slug'     => $slug,
            'saved_at' => $now,
            'preview'  => wf_render_page_html(array_merge($page, ['blocks' => $blocks]), [], true),
        ];
    }
}
