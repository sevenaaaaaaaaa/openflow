<?php
declare(strict_types=1);
/**
 * AgentPluginBridge — V3 Agent 原生生态桥接引擎
 *
 * 彻底解耦「生态繁荣」与「官方人工适配」：
 *   通路 A（本地 Agent 自搓插件 / Skill）：
 *     - apb_introspect()：把当前 OpenFlow 后台全部 16 个 TIPS 槽位、9 类统一对象、44 个魔块、权限白名单与安装端点暴露成机器可读蓝图；
 *     - apb_install_local()：本地 Claude Code / Codex / Cursor 搓好一个 Skill 或声明式插件后，一键直装到用户自己的后台（private_installed），零改核心 PHP、可随时启停或回滚；
 *     - apb_publish_to_marketplace()：经官方 EcoAdvisory 评测通过（≥55分且无高危权限）后，一键发布到 EcoFlow 生态市场（免费或自动挂载 PayFlow Offer 收费分成）。
 *
 *   通路 B（GitHub 任意 Skill / 脚本 / 工具 + 官方基础引导提示词，免官方适配）：
 *     - apb_github_bootstrap_prompt()：用户或原作者只需粘贴任意 GitHub 链接 → 立即产出标准化「官方引导适配提示词」+ 初步官方评测打分与避坑建议 → 交给用户本地 Agent 自动读取仓库、按契约完成适配并装入当前 OpenFlow 后台。
 */

require_once __DIR__ . '/EcoFlowSystem.php';
require_once __DIR__ . '/EcoAdvisory.php';
require_once __DIR__ . '/CapabilityProvider.php';
require_once __DIR__ . '/AdapterIntake.php';

if (!function_exists('apb_introspect')) {

    /**
     * 后台能力内省蓝图（供本地强 Agent 读懂当前 OpenFlow 后台，现场自搓插件或 Skill）
     *
     * @return array<string,mixed>
     */
    function apb_introspect(string $siteUrl = ''): array {
        if ($siteUrl === '' && function_exists('site_config_get')) {
            $siteUrl = rtrim((string)site_config_get('site_url', ''), '/');
        }
        if ($siteUrl === '') {
            $siteUrl = 'https://your-openflow-site.com';
        }

        $objects = [];
        if (is_file(__DIR__ . '/UnifiedObjects.php')) {
            require_once __DIR__ . '/UnifiedObjects.php';
            if (function_exists('uo_catalog')) {
                foreach (uo_catalog(false) as $k => $v) {
                    $objects[] = [
                        'type'   => $k,
                        'label'  => (string)($v['label'] ?? $k),
                        'owner'  => (string)($v['owner'] ?? ''),
                        'stage'  => (string)($v['stage'] ?? ''),
                    ];
                }
            }
        }

        $blockGroups = [];
        $blockCount = 0;
        if (is_file(__DIR__ . '/WebsFlowStudio.php')) {
            require_once __DIR__ . '/WebsFlowStudio.php';
            if (function_exists('wf_block_catalog')) {
                $cat = wf_block_catalog();
                $blockCount = count($cat);
                foreach ($cat as $bt => $bm) {
                    $g = (string)($bm['group'] ?? '其他');
                    $blockGroups[$g] = ($blockGroups[$g] ?? 0) + 1;
                }
            }
        }

        $allowedPerms = ['config', 'log', 'menu', 'page', 'hooks', 'api', 'http', 'schedule', 'block', 'data.write', 'notify', 'mcp'];

        $manifestTemplate = [
            'schema_version' => 4,
            'id'             => 'eco-my-custom-tool',
            'name'           => '我的自研增长能力',
            'version'        => '1.0.0',
            'kind'           => 'skill', // skill | plugin
            'runtime'        => 'declarative', // declarative | skill | service | mcp
            'description'    => '一句话说明这个插件/Skill 解决什么业务问题',
            'tips_area'      => 'touch', // studio | touch | insight | personalize | sales
            'slot'           => 'publish_channel',
            'surfaces'       => ['mcp_tool', 'api_route'],
            'permissions'    => ['config', 'log', 'mcp'],
            'license'        => 'MIT',
            'source_url'     => 'local://agent-authored',
            'fallback'       => '调用失败时降级为草稿记录，不阻塞主流程',
            'skill'          => [
                'type'    => 'prompt', // prompt | workflow | tool
                'content' => '针对 {{topic}} 输出结构化增长执行方案…',
                'steps'   => [],
            ],
        ];

        $localPrompt = <<<PROMPT
你现在连接着我的 OpenFlow 后台（{$siteUrl}）。请帮我基于 OpenFlow 现有后台能力，直接搓一个可运行、可回滚的自定义插件或 Skill，并安装到我的后台中：

【第 1 步：读取后台能力蓝图】
调用 MCP 工具 `ecosystem_introspect`（或 `GET {$siteUrl}/api/v1/ecosystem/introspect`），确认当前站点支持的 16 个 TIPS 插件槽位、9 类统一业务对象与最小权限白名单。

【第 2 步：设计最小权限声明式清单（Manifest v4）】
- 严禁申请 shell / exec / fs.write / db.raw 等高危权限，严禁硬编码任何密钥；
- 优先使用 `runtime: "skill"` / `"declarative"` / `"service"`；
- 明确标注 `tips_area`（studio/touch/insight/personalize/sales）、`slot`、`fallback` 降级策略与 `license`（如 MIT）。

【第 3 步：官方自动评测自检】
先调用 MCP 工具 `ecosystem_evaluate`（或 `POST {$siteUrl}/api/v1/ecosystem/evaluate`）跑官方评测打分，确保总分 ≥ 75 且无 fail 告警。

【第 4 步：安装到我自己的后台（或上架市场）】
- 仅自己后台使用：调用 `ecosystem_install_local`（或 `POST {$siteUrl}/api/v1/ecosystem/install`），状态为 `private_installed`，绝不影响核心代码；
- 准备分享/售卖：确认无误后再调用 `POST {$siteUrl}/api/v1/ecosystem/publish`（支持免费或付费 PayFlow Offer）。

【我的具体业务需求】
（在此替换成你要做的功能，例如：每天把高意向线索整理成飞书日报并生成跟进邮件草稿）
PROMPT;

        return [
            'platform_version'        => '3.2',
            'manifest_schema_version' => 4,
            'supported_manifests'     => [2, 3, 4],
            'headless_schema_version' => '1.0',
            'site_url'                => $siteUrl,
            'endpoints'               => [
                'mcp'              => $siteUrl . '/mcp-server.php',
                'introspect'       => $siteUrl . '/api/v1/ecosystem/introspect',
                'bootstrap_prompt' => $siteUrl . '/api/v1/ecosystem/bootstrap_prompt',
                'evaluate'         => $siteUrl . '/api/v1/ecosystem/evaluate',
                'install_local'    => $siteUrl . '/api/v1/ecosystem/install',
                'publish_market'   => $siteUrl . '/api/v1/ecosystem/publish',
                'headless_site'    => $siteUrl . '/api/v1/headless/site',
                'headless_pages'   => $siteUrl . '/api/v1/headless/pages',
                'headless_content' => $siteUrl . '/api/v1/headless/content',
                'headless_commerce'=> $siteUrl . '/api/v1/headless/commerce',
            ],
            'tips_blueprint'          => ecoflow_tips_slot_blueprint(),
            'capability_slots'        => CapabilityProvider::SLOTS,
            'unified_objects'         => $objects,
            'websflow_blocks'         => ['total' => $blockCount, 'groups' => $blockGroups],
            'surfaces'                => ADAPTER_SURFACES,
            'allowed_permissions'     => $allowedPerms,
            'forbidden_permissions'   => ECO_DANGEROUS_PERMS,
            'manifest_v4_template'    => $manifestTemplate,
            'local_authoring_prompt'  => $localPrompt,
        ];
    }

    /**
     * 通路 A：本地 Agent 自搓或适配完成后，一键安装到用户自己的 OpenFlow 后台（private_installed）
     *
     * @param array<string,mixed> $in
     * @return array<string,mixed>
     */
    function apb_install_local(array $in, string $operator = 'local_agent'): array {
        ecoflow_ensure();
        $name = trim((string)($in['name'] ?? ($in['title'] ?? '')));
        $sourceUrl = trim((string)($in['source_url'] ?? 'local://agent-authored'));
        $desc = trim((string)($in['description'] ?? ''));
        if ($name === '' && $sourceUrl !== '' && !str_starts_with($sourceUrl, 'local://')) {
            $parsed = adapter_parse_source($sourceUrl);
            if (!empty($parsed['ok'])) $name = ucfirst((string)$parsed['repo']);
        }
        if ($name === '') {
            return ['ok' => false, 'error' => '请至少提供插件/Skill 名称（name）'];
        }

        $rawKind = (string)($in['kind'] ?? 'plugin');
        $kind = in_array($rawKind, ['plugin', 'skill'], true) ? $rawKind : 'plugin';
        $runtime = trim((string)($in['runtime'] ?? ($kind === 'skill' ? 'skill' : 'declarative')));
        $license = trim((string)($in['license'] ?? (str_starts_with($sourceUrl, 'local://') ? 'MIT' : '')));
        $customPerms = is_array($in['permissions'] ?? null) ? $in['permissions'] : [];
        $customSurfaces = is_array($in['surfaces'] ?? null) ? $in['surfaces'] : ($kind === 'skill' ? ['mcp_tool', 'api_route'] : ['api_route', 'mcp_tool']);
        $fallback = trim((string)($in['fallback'] ?? '执行异常时自动降级记录草稿并通知管理员，不影响主流程'));

        // 先跑官方评测闸门（拦截高危权限与明文密钥）
        $advisory = eco_advisory_evaluate([
            'slug'           => (string)($in['slug'] ?? ''),
            'name'           => $name,
            'description'    => $desc !== '' ? $desc : "由本地 Agent 为当前站点自建的 {$name}",
            'runtime'        => $runtime,
            'schema_version' => 4,
            'tips_area'      => (string)($in['tips_area'] ?? ''),
            'slot'           => (string)($in['slot'] ?? ''),
            'tool_kind'      => (string)($in['tool_kind'] ?? ''),
            'source_url'     => $sourceUrl,
            'source_type'    => str_starts_with($sourceUrl, 'local://') ? 'agent_local' : 'github',
            'license'        => $license,
            'permissions'    => $customPerms ?: ['config', 'log', 'mcp'],
            'surfaces'       => $customSurfaces,
            'has_fallback'   => $fallback !== '',
            'manifest'       => $in,
        ]);

        // 拦截高危权限（即使私有安装也默认拒绝 shell/exec/db.raw 等危险权限）
        foreach ($advisory['checks'] as $chk) {
            if (($chk['status'] ?? '') === 'fail' && in_array($chk['key'] ?? '', ['no_dangerous_perms', 'secret_hygiene'], true)) {
                return [
                    'ok'       => false,
                    'error'    => '安全闸门拦截：' . (string)$chk['detail'],
                    'advisory' => $advisory,
                ];
            }
        }

        // 写入 EcoFlow 插件注册表（私有安装态 private_installed，默认免费、不对外公开）
        $adaptRes = ecoflow_ai_adapt_tool([
            'slug'         => (string)($in['slug'] ?? ''),
            'name'         => $name,
            'description'  => $desc !== '' ? $desc : "由本地 Agent 安装的自定义能力：{$name}",
            'source_url'   => $sourceUrl,
            'tool_kind'    => (string)($in['tool_kind'] ?? ''),
            'tips_area'    => (string)($in['tips_area'] ?? $advisory['advisory']['recommended_tips_area']),
            'slot'         => (string)($in['slot'] ?? $advisory['advisory']['recommended_slot']),
            'vendor_name'  => trim((string)($in['vendor_name'] ?? $operator)),
            'pricing_mode' => 'free',
            'price'        => 0,
            'status'       => 'private_installed',
        ]);
        if (empty($adaptRes['ok']) || empty($adaptRes['plugin'])) {
            return ['ok' => false, 'error' => (string)($adaptRes['error'] ?? '写入本地生态注册表失败'), 'advisory' => $advisory];
        }

        $plugin = $adaptRes['plugin'];
        // 把 Manifest v4 增强元数据 + 官方评测分持久化进 manifest_json
        $manifest = is_array($plugin['manifest'] ?? null) ? $plugin['manifest'] : [];
        $manifest['schema_version'] = 4;
        $manifest['kind'] = $kind;
        $manifest['runtime'] = $runtime;
        $manifest['scope'] = 'private';
        $manifest['installed_by'] = $operator;
        $manifest['fallback'] = $fallback;
        if ($license !== '') $manifest['source']['license'] = $license;
        if (!empty($customSurfaces)) $manifest['surfaces'] = array_values(array_unique($customSurfaces));
        if (!empty($customPerms)) $manifest['permissions'] = array_values(array_unique($customPerms));
        $manifest['advisory'] = [
            'score' => $advisory['total_score'],
            'grade' => $advisory['grade'],
            'verdict' => $advisory['advisory']['verdict'],
            'evaluated_at' => date('c'),
        ];

        $skillId = '';
        // 若是 Skill 或提供了 prompt/steps，则同步写入 SkillSystem，立即可在后台与 Agent 中复用执行
        $skillPayload = is_array($in['skill'] ?? null) ? $in['skill'] : [];
        $promptContent = trim((string)($skillPayload['content'] ?? ($in['prompt_content'] ?? '')));
        $workflowSteps = is_array($skillPayload['steps'] ?? ($in['steps'] ?? null)) ? ($skillPayload['steps'] ?? $in['steps']) : [];
        if ($kind === 'skill' || $promptContent !== '' || !empty($workflowSteps)) {
            if (is_file(__DIR__ . '/SkillSystem.php')) {
                require_once __DIR__ . '/SkillSystem.php';
                $skillId = 'skill_' . preg_replace('/[^a-z0-9_-]/i', '_', (string)$plugin['slug']);
                $skillType = !empty($workflowSteps) ? 'workflow' : (string)($skillPayload['type'] ?? 'prompt');
                if (!in_array($skillType, ['prompt', 'workflow', 'tool'], true)) $skillType = 'prompt';
                skill_publish([
                    'id'          => $skillId,
                    'type'        => $skillType,
                    'title'       => $name,
                    'description' => (string)$plugin['description'],
                    'author'      => $operator,
                    'author_type' => 'user',
                    'tags'        => ['agent-local', (string)$plugin['tips_area'], (string)$plugin['slot']],
                    'content'     => $promptContent !== '' ? $promptContent : ("使用 {$name} 完成 " . (string)$plugin['tips_area'] . " 阶段任务。"),
                    'steps'       => $workflowSteps,
                    'status'      => !empty($in['enable_skill_now']) ? 'published' : 'draft',
                    'source'      => $sourceUrl,
                ]);
                $manifest['skill_id'] = $skillId;
            }
        }

        Database::execute(
            'UPDATE of_ecoflow_plugins SET manifest_json = ?, surfaces_json = ?, permissions_json = ?, source_type = ?, updated_at = ? WHERE id = ?',
            [
                json_encode($manifest, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                json_encode($manifest['surfaces'] ?? $plugin['surfaces'], JSON_UNESCAPED_UNICODE),
                json_encode($manifest['permissions'] ?? $plugin['permissions'], JSON_UNESCAPED_UNICODE),
                str_starts_with($sourceUrl, 'local://') ? 'agent_local' : (string)($plugin['source_type'] ?? 'github'),
                date('Y-m-d H:i:s'),
                (string)$plugin['id'],
            ]
        );

        return [
            'ok'       => true,
            'plugin'   => ecoflow_plugin_get((string)$plugin['id']),
            'skill_id' => $skillId,
            'advisory' => $advisory,
        ];
    }

    /**
     * 通路 A（进阶）：经官方评测通过后，将插件/Skill 公开发布到 EcoFlow 生态市场（支持免费或付费 Offer）
     *
     * @param array<string,mixed> $in
     * @return array<string,mixed>
     */
    function apb_publish_to_marketplace(array $in, string $operator = 'developer'): array {
        $existingSlug = trim((string)($in['slug'] ?? ($in['plugin_id'] ?? '')));
        $existing = $existingSlug !== '' ? ecoflow_plugin_get($existingSlug) : null;

        $payload = array_merge($existing ?: [], $in);
        $advisory = eco_advisory_evaluate($payload);
        if (empty($advisory['publishable'])) {
            return [
                'ok'       => false,
                'error'    => '官方评测未达公开上架门槛（当前 ' . $advisory['total_score'] . ' 分 / ' . $advisory['grade'] . '）：请先解决高风险项',
                'advisory' => $advisory,
            ];
        }

        $res = ecoflow_ai_adapt_tool([
            'slug'              => (string)($payload['slug'] ?? ''),
            'name'              => (string)($payload['name'] ?? ''),
            'description'       => (string)($payload['description'] ?? ''),
            'source_url'        => (string)($payload['source_url'] ?? 'local://agent-authored'),
            'tool_kind'         => (string)($payload['tool_kind'] ?? ''),
            'tips_area'         => (string)($payload['tips_area'] ?? $advisory['advisory']['recommended_tips_area']),
            'slot'              => (string)($payload['slot'] ?? $advisory['advisory']['recommended_slot']),
            'vendor_name'       => trim((string)($payload['vendor_name'] ?? $operator)),
            'pricing_mode'      => (string)($payload['pricing_mode'] ?? 'free'),
            'price'             => (float)($payload['price'] ?? 0),
            'billing_days'      => (int)($payload['billing_days'] ?? 30),
            'revenue_share_pct' => (float)($payload['revenue_share_pct'] ?? 70),
            'status'            => !empty($in['require_review']) ? 'pending_review' : 'published',
        ]);
        if (empty($res['ok'])) return array_merge($res, ['advisory' => $advisory]);

        $plugin = $res['plugin'];
        $manifest = is_array($plugin['manifest'] ?? null) ? $plugin['manifest'] : [];
        $manifest['schema_version'] = 4;
        $manifest['scope'] = 'marketplace';
        if (!empty($payload['license'])) $manifest['source']['license'] = (string)$payload['license'];
        $manifest['advisory'] = [
            'score'        => $advisory['total_score'],
            'grade'        => $advisory['grade'],
            'verdict'      => $advisory['advisory']['verdict'],
            'evaluated_at' => date('c'),
        ];
        Database::execute(
            'UPDATE of_ecoflow_plugins SET manifest_json = ?, updated_at = ? WHERE id = ?',
            [json_encode($manifest, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), date('Y-m-d H:i:s'), (string)$plugin['id']]
        );

        return [
            'ok'       => true,
            'plugin'   => ecoflow_plugin_get((string)$plugin['id']),
            'offer'    => $res['offer'] ?? null,
            'advisory' => $advisory,
        ];
    }

    /**
     * 通路 B：GitHub 任意 Skill / 脚本 / 工具 → 生成标准化「官方引导适配提示词」（免官方手工适配）
     *
     * @param array<string,mixed> $opts
     * @return array<string,mixed>
     */
    function apb_github_bootstrap_prompt(string $githubUrl, array $opts = []): array {
        $parsed = adapter_parse_source($githubUrl);
        if (empty($parsed['ok'])) {
            return ['ok' => false, 'error' => '无法解析仓库地址：' . (string)($parsed['error'] ?? '请提供合法的 GitHub URL 或 owner/repo')];
        }

        $siteUrl = trim((string)($opts['site_url'] ?? ''));
        if ($siteUrl === '' && function_exists('site_config_get')) {
            $siteUrl = rtrim((string)site_config_get('site_url', ''), '/');
        }
        if ($siteUrl === '') $siteUrl = 'https://your-openflow-site.com';

        $goal = trim((string)($opts['goal'] ?? ''));
        $repoName = (string)$parsed['repo'];
        $cls = ecoflow_infer_tool_classification($repoName, $goal, (string)$parsed['url'], (string)($opts['tool_kind'] ?? ''));
        $targetArea = trim((string)($opts['tips_area'] ?? '')) ?: $cls['tips_area'];
        $targetSlot = trim((string)($opts['slot'] ?? '')) ?: $cls['slot'];
        $licenseHint = trim((string)($opts['license'] ?? ''));

        $prelim = eco_advisory_evaluate([
            'slug'           => 'eco-' . strtolower(preg_replace('/[^a-z0-9-]+/i', '-', $repoName) ?? $repoName),
            'name'           => $repoName,
            'description'    => $goal !== '' ? $goal : ("从 GitHub ({$parsed['slug']}) 引入的外部能力，目标槽位 {$targetArea}/{$targetSlot}"),
            'runtime'        => 'service',
            'schema_version' => 4,
            'tips_area'      => $targetArea,
            'slot'           => $targetSlot,
            'source_url'     => (string)$parsed['url'],
            'license'        => $licenseHint,
            'surfaces'       => $cls['surfaces'],
            'permissions'    => adapter_required_permissions($cls['surfaces']),
            'has_fallback'   => true,
        ]);

        $goalLine = $goal !== '' ? "我的业务意图：{$goal}\n" : '';
        $prompt = <<<PROMPT
请帮我把 GitHub 仓库 `{$parsed['url']}`（{$parsed['slug']}）直接适配并安装到我的 OpenFlow 后台，**无需等待 OpenFlow 官方手工适配**。

{$goalLine}目标 OpenFlow 站点：{$siteUrl}
推荐落位：TIPS 阶段 `{$targetArea}` · 能力槽 `{$targetSlot}`（可根据仓库真实能力微调）

请按以下 5 步执行：
1. **读取上游仓库**：检查 `{$parsed['url']}` 的 `README.md`、`LICENSE`、Skill/SKILL.md、CLI/API/MCP 定义，确认它的真实输入输出与开源许可证。
2. **内省我的 OpenFlow 后台**：调用 OpenFlow MCP `ecosystem_introspect`（或 `GET {$siteUrl}/api/v1/ecosystem/introspect`），拿到当前后台的 16 个标准槽位与权限白名单。
3. **编译声明式适配层**：
   - 若上游本身是 Skill / Prompt / 工作流，直接封装为 `kind: "skill"`（`runtime: "skill"`）；
   - 若上游是外部工具 / API / MCP Server，封装为 `kind: "plugin"`（`runtime: "service"` 或 `"mcp"`），不要直接往 OpenFlow 核心 PHP 目录塞未审计代码；
   - 严格遵守最小权限，绝不申请 `shell` / `exec` / `fs.write` / `db.raw`，绝不硬编码任何 Token/密钥，并写出失败降级策略（`fallback`）。
4. **跑官方自动评测与打分**：调用 `ecosystem_evaluate`（或 `POST {$siteUrl}/api/v1/ecosystem/evaluate`），核对四维得分（安全/契约/协同/合规）与 TIPS 使用建议；如有 warn/fail 先修复。
5. **一键装入我的后台**：调用 `ecosystem_install_local`（或 `POST {$siteUrl}/api/v1/ecosystem/install`）安装为私有可用插件/Skill；若我希望分享或售卖给其他 OpenFlow 用户，再向我确认后调用 `POST {$siteUrl}/api/v1/ecosystem/publish`。

完成后，请把：1) 官方评测总分与等级、2) 在我后台的使用入口与推荐搭配的 TIPS 模块、3) 后续如要配置密钥需要填哪些项，简洁汇报给我。
PROMPT;

        return [
            'ok'                   => true,
            'source'               => $parsed,
            'inferred'             => [
                'tool_kind'   => $cls['tool_kind'],
                'tips_area'   => $targetArea,
                'slot'        => $targetSlot,
                'surfaces'    => $cls['surfaces'],
                'permissions' => adapter_required_permissions($cls['surfaces']),
            ],
            'preliminary_advisory' => $prelim,
            'bootstrap_prompt'     => $prompt,
        ];
    }
}
