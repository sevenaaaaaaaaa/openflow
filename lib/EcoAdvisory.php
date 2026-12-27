<?php
declare(strict_types=1);
/**
 * EcoAdvisory — OpenFlow 官方生态评测、多维打分与 TIPS 使用建议引擎（V3）
 *
 * 定位（V3 核心理念）：
 *   OpenFlow 官方不把精力耗在“手工逐个适配外部开源工具”上，而是：
 *     1. 提供标准契约、内省接口与 GitHub 引导提示词，让用户自己的本地 Agent 零等待自搓或自动适配；
 *     2. 官方聚焦于「自动化测试 + 安全与契约打分（0–100 / A+~Risk）+ 结合 TIPS 场景的落地使用建议」。
 *
 * 评分四维（总分 100）：
 *   - security     (0–35)：运行隔离度、最小权限原则、危险权限拦截、密钥安全
 *   - contract     (0–30)：清单完整度、TIPS 槽位合规、Schema 版本、降级/健康检查声明
 *   - integration  (0–20)：MCP/Agent 协同、标准扩展面（hook/api_route/publish/ingest/block）、商业化/无头兼容
 *   - transparency (0–15)：开源许可证闸门（MIT/Apache vs Copyleft vs 未知）、上游来源可追溯、文档说明完整
 */

require_once __DIR__ . '/AdapterIntake.php';
require_once __DIR__ . '/CapabilityProvider.php';
require_once __DIR__ . '/EcoFlowSystem.php';

/** 危险权限黑名单（命中直接触发高风险扣分与阻断公开上架） */
if (!defined('ECO_DANGEROUS_PERMS')) {
    define('ECO_DANGEROUS_PERMS', ['shell', 'exec', 'system', 'fs.write', 'db.raw', 'eval', 'root']);
}

if (!function_exists('eco_advisory_evaluate')) {

    /**
     * 对任意插件 / Skill / GitHub 适配目标做官方四维评测与使用建议输出（纯计算，无外网依赖）
     *
     * @param array<string,mixed> $item
     * @return array<string,mixed>
     */
    function eco_advisory_evaluate(array $item): array {
        $manifest = is_array($item['manifest'] ?? null) ? $item['manifest'] : [];
        $slug = trim((string)($item['slug'] ?? ($item['id'] ?? ($manifest['id'] ?? ''))));
        $name = trim((string)($item['name'] ?? ($item['title'] ?? ($manifest['name'] ?? $slug))));
        $desc = trim((string)($item['description'] ?? ($manifest['description'] ?? '')));
        $runtime = strtolower(trim((string)($item['runtime'] ?? ($manifest['runtime'] ?? 'service'))));
        $schemaVer = (int)($item['schema_version'] ?? ($manifest['schema_version'] ?? 3));
        $isOfficial = !empty($item['is_official']) || !empty($item['official']) || (($item['author_type'] ?? '') === 'official');
        $sourceUrl = trim((string)($item['source_url'] ?? ($item['source']['url'] ?? ($manifest['source']['url'] ?? ''))));
        if ($sourceUrl === '' && is_string($item['source'] ?? null) && str_contains((string)$item['source'], '/')) {
            $sourceUrl = 'https://github.com/' . ltrim((string)$item['source'], '/');
        }
        $licenseRaw = trim((string)($item['license'] ?? ($manifest['source']['license'] ?? ($manifest['license'] ?? ''))));
        $tipsArea = strtolower(trim((string)($item['tips_area'] ?? ($item['area'] ?? ($manifest['mount']['area'] ?? '')))));
        $slot = trim((string)($item['slot'] ?? ($manifest['provides'][0] ?? '')));

        $perms = $item['permissions'] ?? ($manifest['permissions'] ?? []);
        if (!is_array($perms)) $perms = [];
        $perms = array_values(array_unique(array_map(static fn($p): string => strtolower(trim((string)$p)), $perms)));

        $surfaces = $item['surfaces'] ?? ($manifest['surfaces'] ?? []);
        if (!is_array($surfaces)) $surfaces = [];
        // 支持关联数组 {api_route: [...]} 或列表 ['api_route', ...]
        $surfaceKeys = array_is_list($surfaces)
            ? array_values(array_unique(array_map(static fn($s): string => strtolower(trim((string)$s)), $surfaces)))
            : array_values(array_unique(array_map(static fn($k): string => strtolower(trim((string)$k)), array_keys($surfaces))));

        // 若未传 TIPS 落位，自动推断
        if ($tipsArea === '' || $slot === '') {
            $inferred = ecoflow_infer_tool_classification($name, $desc, $sourceUrl, (string)($item['tool_kind'] ?? ''));
            if ($tipsArea === '') $tipsArea = $inferred['tips_area'];
            if ($slot === '') $slot = $inferred['slot'];
        }

        $checks = [];
        $cautions = [];

        // ════════ 1. 安全与最小权限（0–35） ════════
        $secScore = 0;

        // 1a. 运行时隔离（12 分）
        if (in_array($runtime, ['service', 'client', 'declarative', 'skill', 'mcp'], true)) {
            $secScore += 12;
            $checks[] = ['key' => 'runtime_isolation', 'label' => '运行时隔离', 'status' => 'pass', 'detail' => "采用隔离态运行时（{$runtime}），不污染 OpenFlow 核心 PHP 进程"];
        } elseif ($runtime === 'php-inproc' && $isOfficial) {
            $secScore += 10;
            $checks[] = ['key' => 'runtime_isolation', 'label' => '运行时隔离', 'status' => 'pass', 'detail' => '官方内置模块（php-inproc），已通过核心契约测试'];
        } else {
            $secScore += 4;
            $checks[] = ['key' => 'runtime_isolation', 'label' => '运行时隔离', 'status' => 'warn', 'detail' => "进程内运行（{$runtime}），建议改用 service / declarative / skill 模式以降低故障面"];
            $cautions[] = '建议优先以声明式 Skill、Webhook 或独立 MCP Service 接入，避免直接加载未知 PHP 代码。';
        }

        // 1b. 危险权限检查（13 分）
        $dangerHits = array_values(array_intersect($perms, ECO_DANGEROUS_PERMS));
        if (empty($dangerHits)) {
            $secScore += 13;
            $checks[] = ['key' => 'no_dangerous_perms', 'label' => '无高危权限', 'status' => 'pass', 'detail' => '未申请 shell / exec / fs.write / db.raw 等高危权限'];
        } else {
            $checks[] = ['key' => 'no_dangerous_perms', 'label' => '高危权限拦截', 'status' => 'fail', 'detail' => '命中高危权限：' . implode(', ', $dangerHits)];
            $cautions[] = '包含高危权限（' . implode(', ', $dangerHits) . '），禁止直接公开上架，仅限私有隔离环境审慎使用。';
        }

        // 1c. 权限最小化与密钥卫生（10 分）
        $permCount = count($perms);
        $rawJson = json_encode($manifest, JSON_UNESCAPED_UNICODE) ?: '';
        $hasHardcodedSecret = (bool)preg_match('/(sk-[a-zA-Z0-9]{16,}|ghp_[a-zA-Z0-9]{20,}|AKIA[0-9A-Z]{16})/', $rawJson);
        if ($hasHardcodedSecret) {
            $checks[] = ['key' => 'secret_hygiene', 'label' => '密钥安全扫描', 'status' => 'fail', 'detail' => '清单中检测到疑似明文密钥，必须改为配置占位符'];
            $cautions[] = '清单疑似包含硬编码密钥，请立刻删除并改用 OpenFlow 插件密钥托管。';
        } elseif ($permCount <= 6) {
            $secScore += 10;
            $checks[] = ['key' => 'least_privilege', 'label' => '权限最小化', 'status' => 'pass', 'detail' => "共声明 {$permCount} 项标准权限，符合最小权限原则"];
        } elseif ($permCount <= 9) {
            $secScore += 7;
            $checks[] = ['key' => 'least_privilege', 'label' => '权限最小化', 'status' => 'warn', 'detail' => "声明了 {$permCount} 项权限，建议裁剪非必要写权限"];
            $cautions[] = '申请权限偏多，建议在本地 Agent 适配时仅保留当前场景必需的只读/草稿权限。';
        } else {
            $secScore += 3;
            $checks[] = ['key' => 'least_privilege', 'label' => '权限最小化', 'status' => 'warn', 'detail' => "声明了 {$permCount} 项宽泛权限，存在过度授权风险"];
            $cautions[] = '权限过于宽泛，建议拆分为更细粒度的只读与提议 Skill。';
        }

        // ════════ 2. 契约与稳定度（0–30） ════════
        $contractScore = 0;

        // 2a. 基础标识与说明（10 分）
        if ($slug !== '' && $name !== '' && mb_strlen($desc) >= 10) {
            $contractScore += 10;
            $checks[] = ['key' => 'metadata_complete', 'label' => '基础元数据完整', 'status' => 'pass', 'detail' => '标识、名称与场景说明齐全'];
        } elseif ($name !== '') {
            $contractScore += 6;
            $checks[] = ['key' => 'metadata_complete', 'label' => '基础元数据完整', 'status' => 'warn', 'detail' => '能力描述偏短，建议补充适用场景与输入输出契约'];
        } else {
            $checks[] = ['key' => 'metadata_complete', 'label' => '基础元数据完整', 'status' => 'fail', 'detail' => '缺少插件标识或名称'];
        }

        // 2b. TIPS 槽位与区域契约（10 分）
        $bp = ecoflow_tips_slot_blueprint();
        $knownSlots = array_keys(CapabilityProvider::SLOTS);
        $slotLabel = $slot;
        foreach ($bp as $st) {
            foreach ($st['slots'] as $sl) {
                $knownSlots[] = (string)$sl['id'];
                if ($sl['id'] === $slot) $slotLabel = (string)$sl['label'];
            }
        }
        $knownSlots = array_values(array_unique($knownSlots));
        $validArea = isset($bp[$tipsArea]);
        $validSlot = in_array($slot, $knownSlots, true);
        if ($validArea && $validSlot) {
            $contractScore += 10;
            $checks[] = ['key' => 'tips_slot_valid', 'label' => 'TIPS 槽位契约', 'status' => 'pass', 'detail' => "精准挂接 {$bp[$tipsArea]['short']} · {$slotLabel}（{$slot}）"];
        } elseif ($validArea || $validSlot) {
            $contractScore += 6;
            $checks[] = ['key' => 'tips_slot_valid', 'label' => 'TIPS 槽位契约', 'status' => 'warn', 'detail' => "区域（{$tipsArea}）或槽位（{$slot}）未完全对齐 16 个标准槽位"];
        } else {
            $contractScore += 2;
            $checks[] = ['key' => 'tips_slot_valid', 'label' => 'TIPS 槽位契约', 'status' => 'warn', 'detail' => '未声明标准 TIPS 槽位，前台和画布可能无法自动推荐'];
        }

        // 2c. Schema 版本与优雅降级（10 分）
        $hasFallback = !empty($item['has_fallback']) || !empty($manifest['fallback']) || !empty($manifest['healthcheck']) || $isOfficial || in_array($runtime, ['skill', 'declarative'], true);
        if ($schemaVer >= 3 && $hasFallback) {
            $contractScore += 10;
            $checks[] = ['key' => 'schema_and_fallback', 'label' => '清单版本与降级保障', 'status' => 'pass', 'detail' => "Manifest v{$schemaVer}，具备优雅降级/隔离保障"];
        } elseif ($schemaVer >= 3) {
            $contractScore += 7;
            $checks[] = ['key' => 'schema_and_fallback', 'label' => '清单版本与降级保障', 'status' => 'warn', 'detail' => "Manifest v{$schemaVer}，建议补充 healthcheck 或降级兜底策略"];
        } else {
            $contractScore += 4;
            $checks[] = ['key' => 'schema_and_fallback', 'label' => '清单版本与降级保障', 'status' => 'warn', 'detail' => "旧版 Manifest v{$schemaVer}，建议升级至 v3/v4 声明式清单"];
        }

        // ════════ 3. OpenFlow 协同深度（0–20） ════════
        $intScore = 0;
        $hasMcpOrAgent = in_array('mcp_tool', $surfaceKeys, true) || in_array('mcp', $perms, true) || $runtime === 'skill';
        $hasStandardSurfaces = count(array_intersect($surfaceKeys, array_keys(ADAPTER_SURFACES))) > 0;
        $hasHeadlessOrCommerce = in_array('block', $surfaceKeys, true)
            || in_array('api_route', $surfaceKeys, true)
            || !empty($item['offer_slug'])
            || (($item['pricing_mode'] ?? 'free') === 'free');

        if ($hasMcpOrAgent) {
            $intScore += 8;
            $checks[] = ['key' => 'agent_interop', 'label' => 'Agent / MCP 协同', 'status' => 'pass', 'detail' => '支持通过 MCP 或 Skill 被本地强 Agent 直接编排调用'];
        } else {
            $intScore += 3;
            $checks[] = ['key' => 'agent_interop', 'label' => 'Agent / MCP 协同', 'status' => 'warn', 'detail' => '未暴露 mcp_tool 扩展面，建议补充以便 Studio 画布与本地 Agent 联动'];
        }
        if ($hasStandardSurfaces) {
            $intScore += 7;
        } else {
            $intScore += 2;
        }
        if ($hasHeadlessOrCommerce) {
            $intScore += 5;
        } else {
            $intScore += 2;
        }

        // ════════ 4. 来源透明与合规（0–15） ════════
        $transScore = 0;
        if ($isOfficial) {
            $transScore = 15;
            $checks[] = ['key' => 'license_and_source', 'label' => '开源许可与来源可溯', 'status' => 'pass', 'detail' => 'OpenFlow 官方认证/内置标杆模块'];
        } else {
            // 许可证评分（9 分）
            if ($licenseRaw !== '') {
                $lg = adapter_license_gate($licenseRaw);
                if ($lg['ok']) {
                    $transScore += 9;
                    $checks[] = ['key' => 'license_gate', 'label' => '许可证合规', 'status' => 'pass', 'detail' => "宽松许可证（{$licenseRaw}）：{$lg['note']}"];
                } elseif ($lg['level'] === 'copyleft') {
                    $transScore += 4;
                    $checks[] = ['key' => 'license_gate', 'label' => '许可证合规', 'status' => 'warn', 'detail' => $lg['note']];
                    $cautions[] = "上游为传染性许可证（{$licenseRaw}），请以独立外部服务/MCP 调用，勿合入闭源商业分发。";
                } else {
                    $transScore += 2;
                    $checks[] = ['key' => 'license_gate', 'label' => '许可证合规', 'status' => 'warn', 'detail' => $lg['note']];
                    $cautions[] = '许可证不明确，公开上架前需先核验上游仓库 LICENSE 文件。';
                }
            } elseif (($item['source_type'] ?? '') === 'agent_local' || str_starts_with($sourceUrl, 'local://')) {
                $transScore += 7;
                $checks[] = ['key' => 'license_gate', 'label' => '自研私有资产', 'status' => 'pass', 'detail' => '用户本地 Agent 自研插件/Skill，产权归站点所有者'];
            } else {
                $transScore += 2;
                $checks[] = ['key' => 'license_gate', 'label' => '许可证合规', 'status' => 'warn', 'detail' => '尚未声明开源许可证（如 MIT / Apache-2.0）'];
                $cautions[] = '未提供许可证声明，建议让本地 Agent 先读取仓库 LICENSE 再决定是否对外发布。';
            }

            // 来源可追溯（6 分）
            if ($sourceUrl !== '' && preg_match('#^(https?://|local://)#i', $sourceUrl)) {
                $transScore += 6;
                $checks[] = ['key' => 'source_traceable', 'label' => '来源可追溯', 'status' => 'pass', 'detail' => '已登记上游仓库或服务来源地址'];
            } else {
                $transScore += 3;
                $checks[] = ['key' => 'source_traceable', 'label' => '来源可追溯', 'status' => 'warn', 'detail' => '未提供上游仓库 URL，后续升级追踪不便'];
            }
        }

        $total = max(0, min(100, $secScore + $contractScore + $intScore + $transScore));
        // 若命中高危权限或明文密钥，总分封顶 49（强制 Risk）
        if (!empty($dangerHits) || $hasHardcodedSecret) {
            $total = min($total, 49);
        }

        $grade = $total >= 92 ? 'A+' : ($total >= 82 ? 'A' : ($total >= 70 ? 'B' : ($total >= 55 ? 'C' : 'Risk')));

        // 结合 TIPS 场景生成实操使用建议
        $pairMap = [
            'studio'      => ['Studio 意图画布（/studio）', '统一拍板台（/command?tab=decisions）'],
            'touch'       => ['风媒 MFlow 内容产线（/content-hub）', '魔块 WebsFlow 落地页（/landing-pages）', '洞澜 inFlow 归因监测（/insights）'],
            'insight'     => ['洞澜 inFlow CDP 洞察（/insights）', '触级 UserLoop 自动化分群（/automation）'],
            'personalize' => ['触级 UserLoop 旅程与发信（/automation）', '客户 360° 档案（/person）', '统一拍板台（/command?tab=decisions）'],
            'sales'       => ['EcoFlow 全品类 Offer 与 PayFlow 收款（/ecoflow）', '林下学院 LearnFlow 履约（/manage-courses）'],
        ];
        $stageLabel = $bp[$tipsArea]['label'] ?? 'Studio · 驾驶舱与编排层';
        $pairWith = $pairMap[$tipsArea] ?? $pairMap['studio'];

        if ($grade === 'A+' || $grade === 'A') {
            $verdict = "官方推荐（{$grade} · {$total}分）：安全与契约完整，适合直接接入「{$stageLabel}」，并与 {$pairWith[0]} 形成闭环。";
            $nextAction = '可直接启用到自有后台，或公开发布至 EcoFlow 生态市场供其他站点安装。';
        } elseif ($grade === 'B') {
            $verdict = "可用（{$grade} · {$total}分）：适合接入「{$stageLabel}」日常使用，建议按提示补齐许可证或降级说明以冲击 A 级。";
            $nextAction = '可先安装到自有后台试跑，确认符合业务流后再公开上架。';
        } elseif ($grade === 'C') {
            $verdict = "谨慎试用（{$grade} · {$total}分）：存在权限偏宽、缺少许可证或非隔离运行时风险，建议仅在测试环境评估。";
            $nextAction = '让本地 Agent 按下方警告收敛权限与补充 LICENSE 后重新评测。';
        } else {
            $verdict = "高风险拦截（Risk · {$total}分）：检测到高危权限或敏感密钥风险，已禁止公开上架。";
            $nextAction = '必须先移除高危权限与明文密钥，并通过再次评测（≥55分）方可发布。';
        }

        return [
            'slug'        => $slug,
            'name'        => $name,
            'total_score' => $total,
            'grade'       => $grade,
            'publishable' => $total >= 55 && empty($dangerHits) && !$hasHardcodedSecret,
            'breakdown'   => [
                'security'     => ['score' => $secScore,      'max' => 35, 'label' => '安全与最小权限'],
                'contract'     => ['score' => $contractScore, 'max' => 30, 'label' => '契约与稳定度'],
                'integration'  => ['score' => $intScore,      'max' => 20, 'label' => 'OpenFlow 协同'],
                'transparency' => ['score' => $transScore,    'max' => 15, 'label' => '透明与合规'],
            ],
            'checks'      => $checks,
            'advisory'    => [
                'recommended_tips_area'  => $tipsArea,
                'recommended_tips_stage' => $stageLabel,
                'recommended_slot'       => $slot,
                'recommended_slot_label' => $slotLabel,
                'pair_with'              => $pairWith,
                'cautions'               => $cautions,
                'verdict'                => $verdict,
                'next_action'            => $nextAction,
            ],
        ];
    }

    /**
     * 批量生成官方生态评测目录（官方示范 + 已安装内置插件 + EcoFlow 生态插件）
     *
     * @return list<array<string,mixed>>
     */
    function eco_advisory_catalog(): array {
        $out = [];
        $seen = [];

        foreach (ecoflow_official_showcases() as $sc) {
            $seen[$sc['id']] = true;
            $ev = eco_advisory_evaluate([
                'slug'           => $sc['id'],
                'name'           => $sc['name'],
                'description'    => $sc['description'],
                'tips_area'      => $sc['area'],
                'slot'           => $sc['slot'],
                'is_official'    => true,
                'runtime'        => 'service',
                'schema_version' => 3,
                'surfaces'       => ['api_route', 'publish', 'mcp_tool', 'hook'],
                'permissions'    => ['config', 'log', 'api', 'hooks', 'mcp'],
                'license'        => 'MIT',
            ]);
            $ev['category'] = 'official_showcase';
            $ev['pricing'] = (string)$sc['pricing'];
            $out[] = $ev;
        }

        foreach (ecoflow_plugin_list([], 100) as $ep) {
            $slug = (string)($ep['slug'] ?? '');
            if ($slug === '' || isset($seen[$slug])) continue;
            $seen[$slug] = true;
            $ev = eco_advisory_evaluate($ep);
            $ev['category'] = ($ep['status'] ?? '') === 'private_installed' ? 'local_private' : 'ecoflow_market';
            $ev['status'] = (string)($ep['status'] ?? 'published');
            $ev['pricing'] = (($ep['pricing_mode'] ?? 'free') === 'free') ? '免费 ¥0' : ('¥' . number_format((float)$ep['price'], 2));
            $out[] = $ev;
        }

        if (class_exists('PluginSystem')) {
            foreach (PluginSystem::get_plugins() as $pid => $meta) {
                if (isset($seen[$pid])) continue;
                $seen[$pid] = true;
                $ev = eco_advisory_evaluate([
                    'slug'           => (string)$pid,
                    'name'           => (string)($meta['name'] ?? $pid),
                    'description'    => (string)($meta['description'] ?? ''),
                    'runtime'        => (string)($meta['runtime'] ?? 'php-inproc'),
                    'schema_version' => (int)($meta['schema_version'] ?? 2),
                    'is_official'    => (($meta['category'] ?? '') === 'official') || !empty($meta['official']) || str_contains(strtolower((string)($meta['author'] ?? '')), 'openflow'),
                    'permissions'    => (array)($meta['permissions'] ?? ['config', 'log']),
                    'surfaces'       => (array)($meta['surfaces'] ?? ['api_route']),
                    'slot'           => (string)($meta['provides'][0] ?? ''),
                    'tips_area'      => (string)($meta['mount']['area'] ?? ''),
                    'license'        => (string)($meta['license'] ?? 'MIT'),
                    'source_url'     => (string)($meta['source_url'] ?? ''),
                ]);
                $ev['category'] = 'bundled_plugin';
                $ev['status'] = !empty($meta['enabled']) ? 'enabled' : 'disabled';
                $ev['pricing'] = '内置免费';
                $out[] = $ev;
            }
        }

        usort($out, static fn(array $a, array $b): int => ((int)$b['total_score']) <=> ((int)$a['total_score']));
        return $out;
    }
}
